<?php
/************************************************************************
 * This file is part of EspoCRM.
 *
 * EspoCRM – Open Source CRM application.
 * Copyright (C) 2014-2026 EspoCRM, Inc.
 * Website: https://www.espocrm.com
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * The interactive user interfaces in modified source and object code versions
 * of this program must display Appropriate Legal Notices, as required under
 * Section 5 of the GNU Affero General Public License version 3.
 *
 * In accordance with Section 7(b) of the GNU Affero General Public License version 3,
 * these Appropriate Legal Notices must retain the display of the "EspoCRM" word.
 ************************************************************************/

namespace Espo\Tools\Import;

use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Exceptions\Restricted;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Currency\CalculatorUtil;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Duplicate\Finder as DuplicateFinder;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Attachment;
use Espo\Entities\ImportError;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Defs\Params\FieldParam;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Import\Jobs\RunIdle;
use Espo\ORM\Entity;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldValidation\Failure;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use JsonException;
use Espo\ORM\EntityManager;
use Espo\Entities\User;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportEntity as ImportEntityEntity;

use stdClass;
use DateTime;
use DateTimeZone;
use InvalidArgumentException;
use Exception;
use LogicException;
use PDOException;


class Import
{
    private const string DEFAULT_ACTION = Params::ACTION_CREATE;
    private const string DEFAULT_DECIMAL_MARK = '.';
    private const string DEFAULT_DATE_FORMAT = 'YYYY-MM-DD';
    private const string DEFAULT_TIME_FORMAT = 'HH:mm';

    public const string FILE_ROLE = 'Import File';

    /** @var string[] */
    private const array SYSTEM_RESTRICTED_ATTRIBUTE_LIST = [
        Attribute::DELETED,
        'deleteId',
        'versionNumber',
    ];

    /** @var string[] */
    private const array USER_RESTRICTED_ATTRIBUTE_LIST = [
        User::FIELD_PASSWORD,
        'passwordConfirm',
    ];

    /** @var string[] */
    private array $attributeList = [];
    private Params $params;

    private ?string $id = null;
    private ?string $attachmentId = null;
    private ?string $entityType = null;
    private ?LinkCheck $linkCheck = null;
    private ?FieldValidationManager $userFieldValidationManager = null;
    private ?DuplicateFinder $userDuplicateFinder = null;
    /** @var array<string, AssignmentChecker<Entity>> */
    private array $customAssignmentCheckerCache = [];
    /**
     * @var ?array{
     *   attributeByIndex: array<int, string>,
     *   attributeList: string[],
     *   baseQuery: ?Select,
     *   forbidden: bool,
     * }
     */
    private ?array $compiledUpdateByPlan = null;
    /** @var ?array{0: string, 1: string[], 2: mixed[]} */
    private ?array $compiledUpdateByKey = null;
    private bool $hasCompiledUpdateByPlan = false;
    /** @var ?array<string, true> */
    private ?array $editForbiddenAttributeMapCache = null;
    /** @var ?array{0: string, 1: string[]} */
    private ?array $cachedWritableAttrKey = null;
    /** @var string[] */
    private array $cachedWritableAttributeList = [];

    public function __construct(
        private AclManager $aclManager,
        private EntityManager $entityManager,
        private Metadata $metadata,
        private User $user,
        private FileStorageManager $fileStorageManager,
        private RecordServiceContainer $recordServiceContainer,
        private JobSchedulerFactory $jobSchedulerFactory,
        private Log $log,
        private FieldValidationManager $fieldValidationManager,
        private PhoneNumberSanitizer $phoneNumberSanitizer,
        private CurrencyConfig $currencyConfig,
        private SystemRestriction $systemRestriction,
        private AssignmentCheckerManager $assignmentCheckerManager,
        private AssignmentCheckerHelper $assignmentCheckerHelper,
        private InjectableFactory $injectableFactory,
        private SelectBuilderFactory $selectBuilderFactory,
    ) {
        $this->params = Params::create();
    }

    /**
     * Set a user. ACL restriction will be applied for that user.
     */
    public function setUser(User $user): self
    {
        $this->user = $user;
        $this->linkCheck = null;
        $this->userFieldValidationManager = null;
        $this->userDuplicateFinder = null;
        $this->customAssignmentCheckerCache = [];
        $this->resetRunCaches();

        return $this;
    }

    /**
     * Set an entity type.
     */
    public function setEntityType(string $entityType): self
    {
        $this->entityType = $entityType;
        $this->resetRunCaches();

        return $this;
    }

    /**
     * Set an attachment ID. CSV attachment should be uploaded before import.
     */
    public function setAttachmentId(string $attachmentId): self
    {
        $this->attachmentId = $attachmentId;

        return $this;
    }

    /**
     * Set an ID of import record. If an import record already exists.
     */
    public function setId(string $id): self
    {
        $this->id = $id;

        return $this;
    }

    /**
     * Set an attribute list to parse from CSV rows.
     *
     * @param string[] $attributeList
     */
    public function setAttributeList(array $attributeList): self
    {
        $this->attributeList = $attributeList;
        $this->resetRunCaches();

        return $this;
    }

    /**
     * Set import parameters.
     */
    public function setParams(Params $params): self
    {
        $this->params = $params;
        $this->resetRunCaches();

        return $this;
    }

    /**
     * @throws Error
     */
    private function validate(): void
    {
        if (!$this->entityType) {
            throw new Error("Entity type is not set.");
        }

        if (!$this->attachmentId) {
            throw new Error("Attachment ID is not set.");
        }

        $timezone = $this->params->getTimezone();

        if ($timezone !== null && $timezone !== '') {
            try {
                new DateTimeZone($timezone);
            } catch (Exception) {
                throw new Error("Invalid timezone.");
            }
        }
    }

    /**
     * Run import.
     *
     * @throws Error
     * @throws Forbidden
     */
    public function run(): Result
    {
        $this->validate();
        $this->resetRunCaches();

        $params = $this->params;

        $attributeList = $this->attributeList;

        $delimiter = $this->prepareDelimiter($params);
        $enclosure = $this->prepareEnclosure($params);

        if (strlen($delimiter) !== 1 || $delimiter === "\n" || $delimiter === "\r") {
            throw new Error('Invalid delimiter.');
        }

        if (strlen($enclosure) !== 1 || $enclosure === "\n" || $enclosure === "\r") {
            throw new Error('Invalid text qualifier.');
        }

        if ($delimiter === $enclosure) {
            throw new Error('Delimiter and text qualifier cannot be the same.');
        }

        $this->applyAcl($attributeList);

        assert(is_string($this->entityType));
        assert(is_string($this->attachmentId));

        $attachment = $this->getAttachment();

        $contents = $this->fileStorageManager->getContents($attachment);

        if ($contents === '') {
            throw new Error('Empty contents.');
        }

        $startFromIndex = null;

        if ($this->id) {
            $import = $this->entityManager->getRepositoryByClass(ImportEntity::class)->getById($this->id);

            if (!$import) {
                throw new Error('Could not find import record.');
            }

            if ($params->startFromLastIndex()) {
                $startFromIndex = $import->get('lastIndex');
            }

            $import->set(
                'status',
                $params->isIdleMode() ? ImportEntity::STATUS_PENDING : ImportEntity::STATUS_IN_PROCESS
            );
        } else {
            /** @var ImportEntity $import */
            $import = $this->entityManager->getNewEntity(ImportEntity::ENTITY_TYPE);

            $import->setMultiple([
                'entityType' => $this->entityType,
                'fileId' => $this->attachmentId,
            ]);

            $import->set('status', ImportEntity::STATUS_IN_PROCESS);

            if ($params->isManualMode()) {
                $params = $params->withIdleMode(false);

                $import->set('status', ImportEntity::STATUS_STANDBY);
            } else if ($params->isIdleMode()) {
                $import->set('status', ImportEntity::STATUS_PENDING);
            }

            $import->set('params', $params->getRaw());
            $import->set('attributeList', $attributeList);
        }

        $importSaveOptions = [];

        if ($import->isNew() && $this->user->hasId()) {
            $importSaveOptions[SaveOption::CREATED_BY_ID] = $this->user->getId();
        }

        $this->entityManager->saveEntity($import, $importSaveOptions);

        if (!$this->id && $params->isManualMode()) {
            return Result::create()
                ->withId($import->getId())
                ->withManualMode();
        }

        if ($params->isIdleMode()) {
            $this->jobSchedulerFactory
                ->create()
                ->setClassName(RunIdle::class)
                ->setData([
                    'entityType' => $this->entityType,
                    'params' => $params->withIdleMode(false)->getRaw(),
                    'attachmentId' => $this->attachmentId,
                    'importAttributeList' => $attributeList,
                    'importId' => $import->getId(),
                    'userId' => $this->user->getId(),
                    RunIdle::PARAM_USER_SCOPES => $this->user->getScopes(),
                ])
                ->schedule();

            return Result::create()->withId($import->getId());
        }

        $isFailed = false;

        $result = (object) [
            'importedIds' => [],
            'updatedIds' => [],
            'duplicateIds' => [],
            'errorIndexes' => [],
        ];

        try {
            $i = -1;

            $contentsPrepared = CsvRowReader::prepareContents($contents);

            $offset = 0;
            $contentsLength = strlen($contentsPrepared);

            $errorIndex = $params->headerRow() ? 1 : 0;

            if ($startFromIndex !== null) {
                $errorIndex += $this->entityManager
                    ->getRDBRepositoryByClass(ImportError::class)
                    ->where(['importId' => $import->getId()])
                    ->count();
            }

            while (
                ($row = CsvRowReader::readRow(
                    $contentsPrepared,
                    $offset,
                    $contentsLength,
                    $delimiter,
                    $enclosure
                )) !== null
            ) {
                $i++;

                if ($i == 0 && $params->headerRow()) {
                    continue;
                }

                if ($this->isEmptyRow($row)) {
                    continue;
                }

                if (!is_null($startFromIndex) && $i <= $startFromIndex) {
                    continue;
                }

                $rowResult = $this->importRow($attributeList, $row, $i, $import, $errorIndex);

                if (!$rowResult) {
                    continue;
                }

                $import->set('lastIndex', $i);

                $this->entityManager->saveEntity($import, [
                    SaveOption::SKIP_HOOKS => true,
                    SaveOption::SILENT => true,
                ]);

                if ($rowResult['isError'] ?? false) {
                    $result->errorIndexes[] = $i;

                    continue;
                }

                $entityId = $rowResult['id'] ?? null;

                if (!$entityId) {
                    throw new LogicException();
                }

                if ($rowResult['isImported'] ?? false) {
                    $result->importedIds[] = $entityId;
                }

                if ($rowResult['isUpdated'] ?? false) {
                    $result->updatedIds[] = $entityId;
                }

                if ($rowResult['isDuplicate'] ?? false) {
                    $result->duplicateIds[] = $entityId;
                }

                $this->entityManager->createEntity(ImportEntityEntity::ENTITY_TYPE, [
                    'entityType' => $this->entityType,
                    'entityId' => $entityId,
                    'importId' => $import->getId(),
                    'isImported' => $rowResult['isImported'] ?? false,
                    'isUpdated' => $rowResult['isUpdated'] ?? false,
                    'isDuplicate' => $rowResult['isDuplicate'] ?? false,
                ]);
            }
        } catch (Exception $e) {
            $this->log->error('Import: ' . $e->getMessage());

            $import->set('status', ImportEntity::STATUS_FAILED);

            $isFailed = true;
        }

        if (!$isFailed) {
            $import->set('status', ImportEntity::STATUS_COMPLETE);
        }

        $this->entityManager->saveEntity($import);

        return Result::create()
            ->withId($import->getId())
            ->withCountCreated(count($result->importedIds))
            ->withCountUpdated(count($result->updatedIds))
            ->withCountDuplicate(count($result->duplicateIds))
            ->withCountError(count($result->errorIndexes));
    }

    /**
     * @param string[] $attributeList
     * @param string[] $row
     * @throws Error
     * @return array{
     *   id?: string,
     *   isError?: boolean,
     *   isDuplicate?: boolean,
     *   isImported?: boolean,
     *   isUpdated?: boolean,
     * }|null
     */
    private function importRow(
        array $attributeList,
        array $row,
        int $index,
        ImportEntity $import,
        int &$errorIndex
    ): ?array {

        assert(is_string($this->entityType));

        $params = $this->params;

        $action = $params->getAction() ?? self::DEFAULT_ACTION;

        if (array_filter($attributeList, fn (string $it): bool => $it !== '') === []) {
            return null;
        }

        $updateByAttributeList = [];
        $whereClause = [];

        $recordService = $this->recordServiceContainer->get($this->entityType);

        if (
            $action === Params::ACTION_CREATE_AND_UPDATE ||
            $action === Params::ACTION_UPDATE
        ) {
            $plan = $this->getUpdateByPlan($attributeList, $params->getUpdateBy());

            if ($plan === null) {
                return null;
            }

            if ($plan['forbidden'] || $plan['baseQuery'] === null) {
                $this->createError(
                    ImportError::TYPE_NO_ACCESS,
                    index: $index,
                    row: $row,
                    import: $import,
                    errorIndex: $errorIndex,
                );

                return ['isError' => true];
            }

            $updateByAttributeList = $plan['attributeList'];

            $hasEmptyTypedLookup = false;

            foreach ($plan['attributeByIndex'] as $i => $attr) {
                if (!array_key_exists($i, $row)) {
                    $this->createError(
                        type: ImportError::TYPE_NOT_FOUND,
                        index: $index,
                        row: $row,
                        import: $import,
                        errorIndex: $errorIndex,
                    );

                    return ['isError' => true];
                }

                try {
                    $parsedLookupValue = $this->parseUpdateByLookupValue($attr, $row[$i]);

                    if ($parsedLookupValue === null) {
                        $hasEmptyTypedLookup = true;
                    }

                    $whereClause[$attr] = $parsedLookupValue;
                } catch (ValidationError $e) {
                    $this->createError(
                        type: ImportError::TYPE_VALIDATION,
                        index: $index,
                        row: $row,
                        import: $import,
                        errorIndex: $errorIndex,
                        failureList: [$e->getFailure()],
                    );

                    return ['isError' => true];
                }
            }

            $compiledBaseQuery = $plan['baseQuery'];

            if ($hasEmptyTypedLookup) {
                if ($action === Params::ACTION_CREATE_AND_UPDATE) {
                    $this->createError(
                        type: ImportError::TYPE_VALIDATION,
                        index: $index,
                        row: $row,
                        import: $import,
                        errorIndex: $errorIndex,
                    );

                    return ['isError' => true];
                }

                $entity = null;
            } elseif (
                in_array($action, [Params::ACTION_CREATE_AND_UPDATE, Params::ACTION_UPDATE], true) &&
                array_key_exists(Attribute::ID, $whereClause) &&
                is_string($whereClause[Attribute::ID]) &&
                trim($whereClause[Attribute::ID]) === ''
            ) {
                $entity = null;
            } else {
                try {
                    $entity = $this->entityManager
                        ->getRDBRepository($this->entityType)
                        ->clone($compiledBaseQuery)
                        ->where($whereClause)
                        ->findOne();
                } catch (PDOException $e) {
                    if (!$this->isDataPdoException($e)) {
                        throw $e;
                    }

                    $this->log->warning('Import updateBy lookup error: ' . $e->getMessage());

                    $this->createError(
                        type: ImportError::TYPE_VALIDATION,
                        index: $index,
                        row: $row,
                        import: $import,
                        errorIndex: $errorIndex,
                    );

                    return ['isError' => true];
                }
            }

            if ($entity && $compiledBaseQuery->getSelect() !== []) {
                $entity = $this->entityManager->getEntityById($this->entityType, $entity->getId());
            }

            if ($entity && !$this->aclManager->tryCheck($this->user, $entity, Table::ACTION_READ)) {
                $entity = null;
            }

            if (
                $entity &&
                !$this->aclManager->checkEntityEdit($this->user, $entity)
            ) {
                $this->createError(
                    ImportError::TYPE_NO_ACCESS,
                    index: $index,
                    row: $row,
                    import: $import,
                    errorIndex: $errorIndex,
                );

                return ['isError' => true];
            }

            if (!$entity && $action === Params::ACTION_UPDATE) {
                $this->createError(
                    type: ImportError::TYPE_NOT_FOUND,
                    index: $index,
                    row: $row,
                    import: $import,
                    errorIndex: $errorIndex,
                );

                return ['isError' => true];
            }

            if (!$entity) {
                $entity = $this->entityManager->getNewEntity($this->entityType);

                if (
                    array_key_exists(Attribute::ID, $whereClause) &&
                    is_string($whereClause[Attribute::ID]) &&
                    trim($whereClause[Attribute::ID]) !== '' &&
                    !isset($this->getEditForbiddenAttributeMap()[Attribute::ID])
                ) {
                    $entity->set(Attribute::ID, $whereClause[Attribute::ID]);
                }
            }
        } else {
            $entity = $this->entityManager->getNewEntity($this->entityType);
        }

        if (!$entity instanceof CoreEntity) {
            throw new Error("Only `Espo\Core\ORM\Entity` supported.");
        }

        $isNew = $entity->isNew();

        $failureList = [];

        $writableAttributeList = $this->getWritableAttributeList($attributeList);

        $defaultValues = $this->filterValuesMap($params->getDefaultValues());

        if (!$isNew) {
            $this->loadUpdatedLinkMultipleFields($entity, $writableAttributeList, $defaultValues);
        }

        $this->sanitizeDefaultValues($entity, $defaultValues, $failureList);

        $entity->setMultiple($defaultValues);

        // Values are not supposed to be sanitized with the field Sanitizer.
        $valueMap = $this->prepareRowValueMap($writableAttributeList, $row);

        foreach ($writableAttributeList as $i => $attribute) {
            if (
                empty($attribute) ||
                !array_key_exists($i, $row)
            ) {
                continue;
            }

            $value = $row[$i];

            try {
                $this->processRowItem($entity, $attribute, $value, $valueMap, $updateByAttributeList);
            } catch (ValidationError $e) {
                $failureList[] = $e->getFailure();
            }
        }

        try {
            $this->processAdditionalAccessCheck(
                entity: $entity,
                import: $import,
                row: $row,
                index: $index,
                errorIndex: $errorIndex,
            );
        } catch (Forbidden) {
            return ['isError' => true];
        }

        $defaultCurrency = $params->getCurrency() ?? $this->currencyConfig->getDefaultCurrency();

        $fieldsDefs = $this->metadata->get(['entityDefs', $entity->getEntityType(), 'fields']) ?? [];

        foreach ($fieldsDefs as $field => $defs) {
            $fieldType = $defs['type'] ?? null;

            if ($fieldType === FieldType::CURRENCY) {
                if ($entity->has($field) && !$entity->get($field . 'Currency')) {
                    $entity->set($field . 'Currency', $defaultCurrency);
                }
            }
        }

        $this->processForeignNames($writableAttributeList, $entity, $failureList);
        $this->processForeignFields($writableAttributeList, $entity, $failureList);
        $this->syncLinkMultipleIdsFromColumns($entity);

        if ($isNew) {
            $this->populateDefaultAssignment($entity);
        }

        try {
            $failureList = array_merge(
                $failureList,
                $this->getUserFieldValidationManager()->processAll($entity)
            );

            if ($failureList !== []) {
                $this->createError(
                    type: ImportError::TYPE_VALIDATION,
                    index: $index,
                    row: $row,
                    import: $import,
                    errorIndex: $errorIndex,
                    failureList: $failureList,
                );

                return ['isError' => true];
            }

            if ($isNew && !$this->aclManager->tryCheck($this->user, $entity, Table::ACTION_CREATE)) {
                $this->createError(
                    type: ImportError::TYPE_NO_ACCESS,
                    index: $index,
                    row: $row,
                    import: $import,
                    errorIndex: $errorIndex,
                );

                return ['isError' => true];
            }

            if (!$this->checkAssignment($entity)) {
                $this->createError(
                    type: ImportError::TYPE_NO_ACCESS,
                    index: $index,
                    row: $row,
                    import: $import,
                    errorIndex: $errorIndex,
                );

                return ['isError' => true];
            }

            try {
                $this->getLinkCheck()->processFields($entity);
                $this->checkNonRelationLinkFields($entity);
            } catch (Forbidden) {
                $this->createError(
                    type: ImportError::TYPE_NO_ACCESS,
                    index: $index,
                    row: $row,
                    import: $import,
                    errorIndex: $errorIndex,
                );

                return ['isError' => true];
            }

            $result = [];
            $isDuplicate = false;

            if ($isNew) {
                if (!$params->skipDuplicateChecking()) {
                    $isDuplicate = $this->checkIsDuplicateForUser($entity, $recordService);
                }
            }

            if ($entity->hasId()) {
                // A trade-off. Users with access to the Import scope are considered privileged.
                $this->entityManager
                    ->getRDBRepository($entity->getEntityType())
                    ->deleteFromDb($entity->getId(), true);
            }

            $saveOptions = [
                SaveOption::NO_STREAM => true,
                SaveOption::NO_NOTIFICATIONS => true,
                SaveOption::IMPORT => true,
                SaveOption::SILENT => $params->isSilentMode(),
            ];

            if ($this->user->hasId()) {
                if ($isNew || $this->hasChangedAttributes($entity)) {
                    $saveOptions[SaveOption::MODIFIED_BY_ID] = $this->user->getId();
                }

                if ($isNew && !$entity->has('createdById')) {
                    $saveOptions[SaveOption::CREATED_BY_ID] = $this->user->getId();
                }
            }

            $this->entityManager->saveEntity($entity, $saveOptions);

            $result['id'] = $entity->getId();

            if ($isNew) {
                $result['isImported'] = true;

                if ($isDuplicate) {
                    $result['isDuplicate'] = true;
                }
            } else {
                $result['isUpdated'] = true;
            }
        } catch (Exception $e) {
            $errorType = null;

            if ((int) $e->getCode() === 23000 && $e instanceof PDOException) {
                $errorType = ImportError::TYPE_INTEGRITY_CONSTRAINT_VIOLATION;
            }

            $msg = "Import: " . $e->getMessage();

            if (!$errorType && !$e->getMessage()) {
                $msg .= "; {$e->getFile()}, {$e->getLine()}";
            }

            $this->log->error($msg);

            $this->createError(
                type: $errorType,
                index: $index,
                row: $row,
                import: $import,
                errorIndex: $errorIndex,
            );

            return ['isError' => true];
        }

        return $result;
    }

    private function processForeignAttribute(CoreEntity $entity, string $attribute): void
    {
        $value = $entity->get($attribute);

        if ($value === null) {
            return;
        }

        $foreignAttribute = $entity->getAttributeParam($attribute, AttributeParam::FOREIGN);
        $relation = $entity->getAttributeParam($attribute, AttributeParam::RELATION);

        if (!$relation || !is_string($foreignAttribute) || $foreignAttribute === '') {
            return;
        }

        $idAttribute = $relation . 'Id';

        if (in_array($idAttribute, $this->getEditForbiddenAttributeList(), true)) {
            return;
        }

        if ($entity->isNew() && $entity->has($idAttribute)) {
            return;
        }

        if ($foreignAttribute === 'name' && $attribute !== $relation . 'Name') {
            return;
        }

        if (!$entity->isNew() && $entity->isAttributeChanged($idAttribute)) {
            return;
        }

        if (
            !$entity->isNew() &&
            $entity->has($idAttribute) &&
            !$entity->isAttributeChanged($attribute)
        ) {
            return;
        }

        if (!$entity->hasRelation($relation)) {
            return;
        }

        $relationType = $entity->getRelationType($relation);

        if ($relationType !== Entity::BELONGS_TO) {
            return;
        }

        $foreignEntityType = $entity->getRelationParam($relation, RelationParam::ENTITY);

        if (!$foreignEntityType) {
            return;
        }

        if (!$this->aclManager->tryCheck($this->user, $foreignEntityType, Table::ACTION_READ)) {
            return;
        }

        $foreignForbiddenAttributeList = $this->aclManager->getScopeForbiddenAttributeList(
            $this->user,
            $foreignEntityType,
            Table::ACTION_READ
        );

        if (in_array($foreignAttribute, $foreignForbiddenAttributeList, true)) {
            return;
        }

        $where = [$foreignAttribute => $value];

        if (
            $foreignAttribute === 'name' &&
            $this->getFieldType($foreignEntityType, $foreignAttribute) === FieldType::PERSON_NAME
        ) {
            if (!is_string($value)) {
                return;
            }

            $where = $this->parsePersonName($value, $this->params->getPersonNameFormat() ?? '');
        }

        foreach (array_keys($where) as $whereAttribute) {
            if (in_array($whereAttribute, $foreignForbiddenAttributeList, true)) {
                return;
            }
        }

        try {
            $query = $this->selectBuilderFactory
                ->create()
                ->forUser($this->user)
                ->from($foreignEntityType)
                ->withAccessControlFilter()
                ->build();
        } catch (Forbidden) {
            return;
        }

        try {
            $found = $this->entityManager
                ->getRDBRepository($foreignEntityType)
                ->clone($query)
                ->select([Attribute::ID])
                ->where($where)
                ->findOne();
        } catch (PDOException $e) {
            if (!$this->isDataPdoException($e)) {
                throw $e;
            }

            $this->log->warning('Import foreign lookup error: ' . $e->getMessage());

            throw ValidationError::create(
                new Failure($entity->getEntityType(), $attribute, 'valid')
            );
        }

        if (!$found) {
            return;
        }

        $fullFound = $this->entityManager->getEntityById($foreignEntityType, $found->getId());

        if (!$fullFound || !$this->aclManager->tryCheck($this->user, $fullFound, Table::ACTION_READ)) {
            return;
        }

        $entity->set($idAttribute, $found->getId());
    }

    /**
     * @param string[] $updateByAttributeList
     * @throws ValidationError
     */
    private function processRowItem(
        CoreEntity $entity,
        string $attribute,
        string $value,
        stdClass $valueMap,
        array $updateByAttributeList,
    ): void {

        assert(is_string($this->entityType));

        $params = $this->params;

        $action = $params->getAction() ?? self::DEFAULT_ACTION;

        if ($attribute === Attribute::ID) {
            if ($action === Params::ACTION_CREATE && trim($value) !== '') {
                $entity->set(Attribute::ID, $value);
            }

            return;
        }

        if (
            in_array($action, [Params::ACTION_CREATE_AND_UPDATE, Params::ACTION_UPDATE]) &&
            in_array($attribute, $updateByAttributeList) &&
            !$entity->isNew()
        ) {
            return;
        }

        if ($entity->hasAttribute($attribute)) {
            $attributeType = $entity->getAttributeType($attribute);

            if ($value !== '') {
                $type = $this->getFieldType($this->entityType, $attribute);

                if ($attribute === 'emailAddress' && $type === FieldType::EMAIL) {
                    $this->processFieldEmail($entity, $value);

                    return;
                }

                if ($attribute === 'phoneNumber' && $type === FieldType::PHONE) {
                    $this->processFieldPhone($params, $entity, $value);

                    return;
                }

                if ($type === FieldType::PERSON_NAME) {
                    $this->processFieldPersonName($params, $entity, $attribute, $value);

                    return;
                }
            }

            if ($entity->isNew() && $attributeType !== Entity::BOOL) {
                if ($value === '') {
                    return;
                }

                if (trim($value) === '') {
                    $fieldDefs = $this->entityManager
                        ->getDefs()
                        ->getEntity($entity->getEntityType())
                        ->tryGetField($attribute);

                    $isDecimalOrUrl = $fieldDefs && (
                        $fieldDefs->getType() === FieldType::URL ||
                        $fieldDefs->getType() === FieldType::DECIMAL ||
                        (
                            $fieldDefs->getType() === FieldType::CURRENCY &&
                            $fieldDefs->getParam(FieldParam::DECIMAL)
                        )
                    );

                    if (
                        $isDecimalOrUrl ||
                        in_array(
                            $attributeType,
                            [Entity::DATE, Entity::DATETIME, Entity::FLOAT, Entity::INT, Entity::JSON_OBJECT, Entity::JSON_ARRAY],
                            true
                        )
                    ) {
                        return;
                    }
                }
            }

            $entity->set($attribute, $this->parseValue($entity, $attribute, $value));

            return;
        }

        $toExit = $this->processFieldPhoneMulti($params, $entity, $attribute, $value, $valueMap);

        if ($toExit) {
            return;
        }

        $this->processFieldEmailMulti($entity, $attribute, $value, $valueMap);
    }

    /**
     * Normalize typed updateBy lookup values (date, datetime+timezone, float, decimal/currency,
     * int, bool) so locale-formatted CSV cells match persisted DB values and never trigger
     * uncaught dialect type errors on strict databases (e.g., PostgreSQL).
     *
     * @throws ValidationError
     */
    private function parseUpdateByLookupValue(string $attribute, mixed $rawValue): mixed
    {
        if (!is_string($rawValue) || $this->entityType === null) {
            return $rawValue;
        }

        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($this->entityType);

        $attrDefs = $entityDefs->tryGetAttribute($attribute);
        $attrType = $attrDefs?->getType();

        $fieldDefs = $entityDefs->tryGetField($attribute);
        $fieldType = $fieldDefs?->getType();

        $isTypedDecimal = (
            $fieldType === FieldType::CURRENCY &&
            $fieldDefs?->getParam(FieldParam::DECIMAL)
        ) || $fieldType === FieldType::DECIMAL;

        $isTypedScalar = in_array(
            $attrType,
            [
                Entity::DATE,
                Entity::DATETIME,
                Entity::FLOAT,
                Entity::INT,
                Entity::BOOL,
                Entity::JSON_OBJECT,
                Entity::JSON_ARRAY,
            ],
            true
        );

        if (!$isTypedDecimal && !$isTypedScalar) {
            $isUrl = $fieldType === FieldType::URL;

            if ($attribute !== Attribute::ID && ($rawValue === '' || ($isUrl && trim($rawValue) === ''))) {
                return null;
            }

            $lookupValue = $rawValue;

            if ($isUrl && $lookupValue !== '') {
                $lookupValue = self::encodeUrl($lookupValue);
            }

            if ($attrType === Entity::VARCHAR && $lookupValue !== '') {
                $maxLength = $attrDefs?->getParam(AttributeParam::LEN);

                if ($maxLength && is_numeric($maxLength)) {
                    $lookupValue = $this->truncateVarcharString($lookupValue, (int) $maxLength, $isUrl);
                }
            }

            return $lookupValue;
        }

        if (trim($rawValue) === '') {
            return null;
        }

        $lookupEntity = new CoreEntity(
            $this->entityType,
            [
                'attributes' => [
                    $attribute => ['type' => $attrType ?? Entity::VARCHAR],
                ],
            ],
            $this->entityManager
        );

        $parsed = $this->parseValue($lookupEntity, $attribute, $rawValue);

        if ($parsed !== null && ($attrType === Entity::JSON_OBJECT || $attrType === Entity::JSON_ARRAY)) {
            try {
                return json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw ValidationError::create(
                    new Failure($this->entityType, $attribute, 'valid')
                );
            }
        }

        return $parsed;
    }

    /**
     * @throws ValidationError
     */
    private function parseValue(CoreEntity $entity, string $attribute, string $value): mixed
    {
        $params = $this->params;

        /** @var non-empty-string $decimalMark */
        $decimalMark = $params->getDecimalMark() ?? self::DEFAULT_DECIMAL_MARK;

        $dateFormat = DateTimeUtil::convertFormatToSystem(
            $params->getDateFormat() ?? self::DEFAULT_DATE_FORMAT
        );

        $timeFormat = DateTimeUtil::convertFormatToSystem(
            $params->getTimeFormat() ?? self::DEFAULT_TIME_FORMAT
        );

        $rawTimezone = $params->getTimezone();
        $timezone = ($rawTimezone !== null && $rawTimezone !== '') ? $rawTimezone : 'UTC';

        $type = $entity->getAttributeType($attribute);

        if ($type !== Entity::BOOL && $value === '') {
            return null;
        }

        $fieldDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entity->getEntityType())
            ->tryGetField($attribute);

        $isDecimalField = $fieldDefs && (
            (
                $fieldDefs->getType() === FieldType::CURRENCY &&
                $fieldDefs->getParam(FieldParam::DECIMAL)
            ) ||
            $fieldDefs->getType() === FieldType::DECIMAL
        );

        $isUrlField = $fieldDefs && $fieldDefs->getType() === FieldType::URL;

        if (
            trim($value) === '' &&
            (
                $isDecimalField ||
                $isUrlField ||
                in_array(
                    $type,
                    [Entity::DATE, Entity::DATETIME, Entity::FLOAT, Entity::INT, Entity::JSON_OBJECT, Entity::JSON_ARRAY],
                    true
                )
            )
        ) {
            return null;
        }

        if ($fieldDefs) {
            $fieldType = $fieldDefs->getType();

            if ($isDecimalField) {
                $value = $this->transformDecimalString($decimalMark, $value);

                if ($value === null) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                return $value;
            }

            if ($fieldType === FieldType::URL) {
                $value = self::encodeUrl($value);
            }
        }

        switch ($type) {
            case Entity::DATE:
                $dt = DateTime::createFromFormat('!' . $dateFormat, $value, new DateTimeZone('UTC'));

                $errorData = DateTime::getLastErrors();

                if (!$dt || ($errorData && $errorData['warnings'] !== [])) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                return $dt->format(DateTimeUtil::SYSTEM_DATE_FORMAT);

            case Entity::DATETIME:
                try {
                    $timezone = new DateTimeZone($timezone);
                } catch (Exception) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                $dt = DateTime::createFromFormat('!' . $dateFormat . ' ' . $timeFormat, $value, $timezone);

                $errorData = DateTime::getLastErrors();

                if (!$dt || ($errorData && $errorData['warnings'] !== [])) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                // Reject non-existent DST spring-forward local times (PHP silently shifts them +1h with zero warnings).
                $utcWallClock = DateTime::createFromFormat(
                    '!' . $dateFormat . ' ' . $timeFormat,
                    $value,
                    new DateTimeZone('UTC')
                );

                if (
                    !$utcWallClock ||
                    (
                        $dt->getTimezone()->getName() === $timezone->getName() &&
                        $dt->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT) !==
                            $utcWallClock->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT)
                    )
                ) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                $dt->setTimezone(new DateTimeZone('UTC'));

                return $dt->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

            case Entity::FLOAT:
                $value = $this->transformFloatString($decimalMark, $value);

                if ($value === null) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                return floatval($value);

            case Entity::INT:
                $intValue = $this->transformIntString($decimalMark, $value);

                if ($intValue === null) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                return $intValue;

            case Entity::BOOL:
                $trimmedBool = trim($value);

                if ($trimmedBool !== '' && $trimmedBool !== '0' && strtolower($trimmedBool) !== 'false') {
                    return true;
                }

                return false;

            case Entity::JSON_OBJECT:
                try {
                    $decoded = Json::decode($value);
                } catch (JsonException) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                if (!$decoded instanceof stdClass) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                return $decoded;

            case Entity::JSON_ARRAY:
                $trimmed = trim($value);

                if ($trimmed[0] === '[') {
                    try {
                        $list = Json::decode($trimmed);
                    } catch (JsonException) {
                        throw ValidationError::create(
                            new Failure($entity->getEntityType(), $attribute, 'valid')
                        );
                    }

                    if (!is_array($list)) {
                        throw ValidationError::create(
                            new Failure($entity->getEntityType(), $attribute, 'valid')
                        );
                    }
                } else {
                    $list = array_map(fn ($it) => trim($it), explode(',', $value));
                }

                if ($fieldDefs?->getType() === FieldType::URL_MULTIPLE) {
                    $list = array_map(fn ($it) => is_string($it) ? self::encodeUrl($it) : $it, $list);
                }

                return $list;
        }

        return $this->prepareAttributeValue($entity, $attribute, $value, $fieldDefs?->getType() === FieldType::URL);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function prepareAttributeValue(CoreEntity $entity, string $attribute, $value, bool $isUrl = false)
    {
        if (
            is_string($value) &&
            $entity->getAttributeType($attribute) === $entity::VARCHAR
        ) {
            $maxLength = $entity->getAttributeParam($attribute, AttributeParam::LEN);

            if ($maxLength && is_numeric($maxLength)) {
                $value = $this->truncateVarcharString($value, (int) $maxLength, $isUrl);
            }
        }

        return $value;
    }

    private function truncateVarcharString(string $value, int $maxLength, bool $isUrl = false): string
    {
        if ($maxLength <= 0 || mb_strlen($value, 'UTF-8') <= $maxLength) {
            return $value;
        }

        $truncated = mb_substr($value, 0, $maxLength, 'UTF-8');

        if ($isUrl) {
            // Avoid bisecting a trailing %XX percent-escape sequence or multi-byte UTF-8 %XX run produced by encodeUrl(),
            // without disturbing intact legacy non-UTF-8 %XX escapes earlier in the URL.
            $truncated = (string) preg_replace('/%[0-9A-Fa-f]?\z/', '', $truncated);

            $remainder = substr($value, strlen($truncated));

            if (
                preg_match('/((?:%[0-9A-Fa-f]{2}){1,3})\z/', $truncated, $leftMatch) === 1 &&
                preg_match('/\A((?:%[0-9A-Fa-f]{2}){1,3})/', $remainder, $rightMatch) === 1
            ) {
                $leftBytes = rawurldecode($leftMatch[1]);
                $rightBytes = rawurldecode($rightMatch[1]);
                $leftLen = strlen($leftBytes);
                $rightLen = strlen($rightBytes);

                for ($drop = 1; $drop <= $leftLen; $drop++) {
                    $leadByte = ord($leftBytes[$leftLen - $drop]);

                    $expectedLen = match (true) {
                        $leadByte >= 0xC2 && $leadByte <= 0xDF => 2,
                        $leadByte >= 0xE0 && $leadByte <= 0xEF => 3,
                        $leadByte >= 0xF0 && $leadByte <= 0xF4 => 4,
                        default => 0,
                    };

                    if ($expectedLen === 0 || $drop >= $expectedLen) {
                        continue;
                    }

                    $needRight = $expectedLen - $drop;

                    if ($needRight > $rightLen) {
                        continue;
                    }

                    $candidate = substr($leftBytes, $leftLen - $drop) . substr($rightBytes, 0, $needRight);

                    if (mb_check_encoding($candidate, 'UTF-8')) {
                        $truncated = substr($truncated, 0, strlen($truncated) - ($drop * 3));

                        break;
                    }
                }
            }
        }

        return $truncated;
    }

    /**
     * @return array{
     *   firstName: ?string,
     *   lastName: ?string,
     *   middleName?: ?string,
     * }
     */
    private function parsePersonName(string $value, string $format): array
    {
        $firstName = null;
        $lastName = $value;

        switch ($format) {
            case 'f l':
                $pos = strpos($value, ' ');

                if ($pos) {
                    $firstName = trim(substr($value, 0, $pos));
                    $lastName = trim(substr($value, $pos + 1));
                }

                break;

            case 'l f':
                $pos = strpos($value, ' ');

                if ($pos) {
                    $lastName = trim(substr($value, 0, $pos));
                    $firstName = trim(substr($value, $pos + 1));
                }

                break;

            case 'l, f':
                $pos = strpos($value, ',');

                if ($pos) {
                    $lastName = trim(substr($value, 0, $pos));
                    $firstName = trim(substr($value, $pos + 1));
                }

                break;

            case 'f m l':
                $pos = strpos($value, ' ');

                if ($pos) {
                    $firstName = trim(substr($value, 0, $pos));
                    $lastName = trim(substr($value, $pos + 1));

                    $value = $lastName;

                    $pos = strpos($value, ' ');

                    if ($pos) {
                        $middleName = trim(substr($value, 0, $pos));
                        $lastName = trim(substr($value, $pos + 1));

                        return [
                            'firstName' => $firstName,
                            'middleName' => $middleName,
                            'lastName' => $lastName,
                        ];
                    }
                }

                break;

            case 'l f m':
                $pos = strpos($value, ' ');

                if ($pos) {
                    $lastName = trim(substr($value, 0, $pos));
                    $firstName = trim(substr($value, $pos + 1));

                    $value = $firstName;

                    $pos = strpos($value, ' ');

                    if ($pos) {
                        $firstName = trim(substr($value, 0, $pos));
                        $middleName = trim(substr($value, $pos + 1));

                        return [
                            'firstName' => $firstName,
                            'middleName' => $middleName,
                            'lastName' => $lastName,
                        ];
                    }
                }

                break;
        }

        return [
            'firstName' => $firstName,
            'lastName' => $lastName,
        ];
    }

    /**
     * @param string[] $row
     */
    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param ImportError::TYPE_*|null $type
     * @param string[] $row
     * @param Failure[] $failureList
     * @noinspection PhpDocSignatureInspection
     */
    private function createError(
        ?string $type,
        int $index,
        array $row,
        ImportEntity $import,
        int &$errorIndex,
        ?array $failureList = null,
    ): void {

        $validationFailures = null;

        if ($type === ImportError::TYPE_VALIDATION && $failureList !== null) {
            $validationFailures = [];

            foreach ($failureList as $failure) {
                $validationFailures[] = (object) [
                    'entityType' => $failure->getEntityType(),
                    'field' => $failure->getField(),
                    'type' => $failure->getType(),
                ];
            }
        }

        $this->entityManager->createEntity(ImportError::ENTITY_TYPE, [
            'type' => $type,
            'rowIndex' => $index,
            'exportRowIndex' => $errorIndex,
            'row' => $row,
            'importId' => $import->getId(),
            'validationFailures' => $validationFailures,
        ]);

        $errorIndex++;
    }

    private function formatPhoneNumber(string $value, Params $params): string
    {
        return $this->phoneNumberSanitizer->sanitize($value, $params->getPhoneNumberCountry());
    }

    private function checkIsDuplicateForUser(CoreEntity $entity, object $recordService): bool
    {
        if ($this->userDuplicateFinder === null) {
            $userAcl = $this->aclManager->createUserAcl($this->user);

            $binding = BindingContainerBuilder::create()
                ->bindInstance(User::class, $this->user)
                ->bindInstance(Acl::class, $userAcl)
                ->build();

            $this->userDuplicateFinder = $this->injectableFactory->createWithBinding(
                DuplicateFinder::class,
                $binding
            );
        }

        if (method_exists($recordService, 'getDuplicateWhereClause')) {
            /** @var ?array<mixed> $whereClause */
            $whereClause = $recordService->getDuplicateWhereClause($entity, (object) []);

            if (!$whereClause) {
                return false;
            }

            return $this->userDuplicateFinder->checkByWhere($entity, WhereClause::fromRaw($whereClause));
        }

        return $this->userDuplicateFinder->check($entity);
    }

    /**
     * @param non-empty-string $decimalMark
     */
    private function transformDecimalString(string $decimalMark, string $value): ?string
    {
        $normalized = $this->transformFloatString($decimalMark, $value);

        if ($normalized === null) {
            return null;
        }

        if (preg_match('/[eE]([+-]?\d+)\z/', $normalized, $m)) {
            $exp = (int) $m[1];

            if ($exp > 100 || $exp < -100) {
                return null;
            }
        }

        try {
            return CalculatorUtil::normalizeNumericString($normalized);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function transformIntString(string $decimalMark, string $value): ?int
    {
        if ($decimalMark === '' || preg_match('/[\r\n\0]/', $value)) {
            return null;
        }

        $trimmed = trim($value, " \t");

        if ($trimmed === '') {
            return null;
        }

        $thousandMark = $decimalMark === '.' ? ',' : '.';
        $escapedThousand = preg_quote($thousandMark, '/');

        if (preg_match('/\A[+-]?\d+\z/', $trimmed)) {
            $sign = '';
            $digits = $trimmed;

            if ($trimmed[0] === '+' || $trimmed[0] === '-') {
                $sign = $trimmed[0];
                $digits = substr($trimmed, 1);
            }

            $digits = ltrim($digits, '0');
            $canonical = $digits === '' ? '0' : ($sign === '-' ? '-' . $digits : $digits);
        } elseif (
            preg_match(
                '/\A[+-]?[1-9]\d{0,2}(?:(' . $escapedThousand . '| |\x{00A0}|\x{202F})\d{3})(?:\1\d{3})*\z/u',
                $trimmed,
                $m
            )
        ) {
            $canonical = str_replace($m[1], '', $trimmed);

            if ($canonical[0] === '+') {
                $canonical = substr($canonical, 1);
            }
        } else {
            return null;
        }

        $validated = filter_var($canonical, FILTER_VALIDATE_INT);

        return is_int($validated) ? $validated : null;
    }

    private function isDataPdoException(PDOException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;

        if (is_string($sqlState) && $sqlState !== '') {
            if (str_starts_with($sqlState, '22')) {
                return true;
            }

            // MariaDB/MySQL strict mode reports WARN_DATA_TRUNCATED (errno 1265) under SQLSTATE 01000.
            if ($sqlState === '01000') {
                return ($e->errorInfo[1] ?? null) === 1265;
            }

            // MariaDB/MySQL report certain data/charset truncation errors under HY000 with specific driver errnos.
            if ($sqlState === 'HY000') {
                $driverCode = $e->errorInfo[1] ?? null;

                return is_int($driverCode) && in_array($driverCode, [1264, 1265, 1267, 1292, 1366, 1406], true);
            }

            return false;
        }

        $code = (string) $e->getCode();

        if (str_starts_with($code, '22')) {
            return true;
        }

        return preg_match('/SQLSTATE\[22[0-9A-Z]{3}\]/i', $e->getMessage()) === 1;
    }

    private function transformFloatString(string $decimalMark, string $value): ?string
    {
        if ($decimalMark === '' || preg_match('/[\r\n\0]/', $value)) {
            return null;
        }

        $trimmed = trim($value, " \t");

        if ($trimmed === '') {
            return null;
        }

        $mantissaInput = $trimmed;
        $exponent = '';

        if (preg_match('/\A(.+?)([eE][+-]?\d+)\z/', $trimmed, $expMatch) === 1) {
            $mantissaInput = $expMatch[1];
            $exponent = $expMatch[2];
        }

        $parts = explode($decimalMark, $mantissaInput);

        if (count($parts) > 2) {
            return null;
        }

        $left = $parts[0];
        $right = $parts[1] ?? null;

        if ($right !== null && preg_match('/\A\d+\z/', $right) !== 1) {
            return null;
        }

        $sign = '';

        if ($left !== '' && ($left[0] === '-' || $left[0] === '+')) {
            $sign = $left[0] === '-' ? '-' : '';
            $left = substr($left, 1);
        }

        if ($left === '') {
            if ($right === null) {
                return null;
            }

            $leftDigits = '0';
        } elseif (preg_match('/\A\d+\z/', $left) === 1) {
            $leftDigits = $left;
        } else {
            if ($exponent !== '') {
                return null;
            }

            $thousandSep = $decimalMark === '.' ? ',' : '.';
            $groupPattern = '/\A[1-9]\d{0,2}(' . preg_quote($thousandSep, '/') . '| |\x{00A0}|\x{202F})\d{3}(?:\1\d{3})*\z/u';

            if (preg_match($groupPattern, $left) !== 1) {
                return null;
            }

            $leftDigits = str_replace([$thousandSep, ' ', "\u{00A0}", "\u{202F}"], '', $left);
        }

        $normalized = $right !== null
            ? $sign . $leftDigits . '.' . $right . $exponent
            : $sign . $leftDigits . $exponent;

        if (!is_finite((float) $normalized)) {
            return null;
        }

        return $normalized;
    }

    private function getFieldType(string $entityType, string $field): ?string
    {
        return $this->entityManager
            ->getDefs()
            ->getEntity($entityType)
            ->tryGetField($field)
            ?->getType();
    }

    /** @noinspection PhpSameParameterValueInspection */
    private function getFieldParam(string $entityType, string $field, string $param): mixed
    {
        return $this->entityManager
            ->getDefs()
            ->getEntity($entityType)
            ->tryGetField($field)
            ?->getParam($param);
    }

    /**
     * @param string[] $attributeList
     * @param string[] $row
     */
    private function prepareRowValueMap(array $attributeList, array $row): stdClass
    {
        $valueMap = (object) [];

        foreach ($attributeList as $i => $attribute) {
            if (empty($attribute)) {
                continue;
            }

            if (!array_key_exists($i, $row)) {
                continue;
            }

            $valueMap->$attribute = $row[$i];
        }

        return $valueMap;
    }

    /**
     * @param string[] $attributeList
     * @param CoreEntity $entity
     * @param Failure[] $failureList
     */
    private function processForeignNames(array $attributeList, CoreEntity $entity, array &$failureList): void
    {
        foreach ($attributeList as $attribute) {
            if (!$entity->hasAttribute($attribute)) {
                continue;
            }

            if (
                $entity->getAttributeType($attribute) === Entity::FOREIGN &&
                $entity->getAttributeParam($attribute, AttributeParam::FOREIGN) === Field::NAME
            ) {
                try {
                    $this->processForeignAttribute($entity, $attribute);
                } catch (ValidationError $e) {
                    $failureList[] = $e->getFailure();
                }
            }
        }
    }

    private static function encodeUrl(string $string): string
    {
        /** @noinspection RegExpRedundantEscape */
        $result = preg_replace_callback(
            "/[^-\._~:\/\?#\\[\\]@!\$&'\(\)\*\+,;=]+/",
            fn ($match) => rawurlencode($match[0]),
            $string
        );

        return $result ?? $string;
    }

    /**
     * @param string[] $attributeList
     * @param CoreEntity $entity
     * @param Failure[] $failureList
     */
    private function processForeignFields(array $attributeList, CoreEntity $entity, array &$failureList): void
    {
        foreach ($attributeList as $attribute) {
            if (!$entity->hasAttribute($attribute)) {
                continue;
            }

            assert($this->entityType !== null);

            if (
                $entity->getAttributeType($attribute) === Entity::FOREIGN &&
                $entity->getAttributeParam($attribute, AttributeParam::FOREIGN) !== Field::NAME &&
                $this->getFieldParam($this->entityType, $attribute, 'relateOnImport')
            ) {
                try {
                    $this->processForeignAttribute($entity, $attribute);
                } catch (ValidationError $e) {
                    $failureList[] = $e->getFailure();
                }
            }
        }
    }

    private function processFieldPersonName(
        Params $params,
        CoreEntity $entity,
        string $attribute,
        string $value,
    ): void {

        $firstNameAttribute = 'first' . ucfirst($attribute);
        $lastNameAttribute = 'last' . ucfirst($attribute);
        $middleNameAttribute = 'middle' . ucfirst($attribute);

        $forbiddenAttributeList = $this->getEditForbiddenAttributeList();

        $personNameData = $this->parsePersonName($value, $params->getPersonNameFormat() ?? '');

        if (
            !in_array($firstNameAttribute, $forbiddenAttributeList, true) &&
            !$entity->get($firstNameAttribute) &&
            isset($personNameData['firstName'])
        ) {
            $personNameData['firstName'] = $this->prepareAttributeValue(
                $entity,
                $firstNameAttribute,
                $personNameData['firstName']
            );

            $entity->set($firstNameAttribute, $personNameData['firstName']);
        }

        if (
            !in_array($lastNameAttribute, $forbiddenAttributeList, true) &&
            !$entity->get($lastNameAttribute)
        ) {
            $personNameData['lastName'] = $this->prepareAttributeValue(
                $entity,
                $lastNameAttribute,
                $personNameData['lastName']
            );

            $entity->set($lastNameAttribute, $personNameData['lastName']);
        }

        if (
            !in_array($middleNameAttribute, $forbiddenAttributeList, true) &&
            !$entity->get($middleNameAttribute) &&
            isset($personNameData['middleName'])
        ) {
            $personNameData['middleName'] = $this->prepareAttributeValue(
                $entity,
                $middleNameAttribute,
                $personNameData['middleName']
            );

            $entity->set($middleNameAttribute, $personNameData['middleName']);
        }
    }

    private function processFieldPhone(Params $params, CoreEntity $entity, string $value): void
    {
        $phoneNumberData = $entity->get('phoneNumberData');
        $phoneNumberData = $phoneNumberData ?? [];

        if (str_starts_with($value, "'+")) {
            $value = substr($value, 1);
        }

        $o = (object) [
            'phoneNumber' => $this->formatPhoneNumber($value, $params),
            'primary' => true,
        ];

        $phoneNumberData[] = $o;
        $entity->set('phoneNumberData', $phoneNumberData);
    }

    private function processFieldEmail(CoreEntity $entity, string $value): void
    {
        $emailAddressData = $entity->get('emailAddressData');
        $emailAddressData = $emailAddressData ?? [];

        $o = (object) [
            'emailAddress' => $value,
            'primary' => true,
        ];

        $emailAddressData[] = $o;

        $entity->set('emailAddressData', $emailAddressData);
    }

    private function processFieldPhoneMulti(
        Params $params,
        CoreEntity $entity,
        string $attribute,
        string $value,
        stdClass $valueMap,
    ): bool {

        assert(is_string($this->entityType));

        $forbiddenAttributeList = $this->getEditForbiddenAttributeList();

        if (
            in_array('phoneNumber', $forbiddenAttributeList, true) ||
            in_array('phoneNumberData', $forbiddenAttributeList, true)
        ) {
            return false;
        }

        $phoneFieldList = [];

        if (
            $entity->hasAttribute('phoneNumber') &&
            $entity->getAttributeParam('phoneNumber', 'fieldType') === FieldType::PHONE
        ) {
            $typeList = $this->metadata
                ->get(['entityDefs', $this->entityType, 'fields', 'phoneNumber', 'typeList']) ?? [];

            foreach ($typeList as $type) {
                $phoneFieldList[] = 'phoneNumber' . str_replace(' ', '_', ucfirst($type));
            }
        }

        if (in_array($attribute, $phoneFieldList) && !empty($value)) {
            $phoneNumberData = $entity->get('phoneNumberData');
            $isPrimary = false;

            if (empty($phoneNumberData)) {
                $phoneNumberData = [];

                if (empty($valueMap->phoneNumber)) {
                    $isPrimary = true;
                }
            }

            $type = str_replace('phoneNumber', '', $attribute);
            $type = str_replace('_', ' ', $type);

            if (str_starts_with($value, "'+")) {
                $value = substr($value, 1);
            }

            $phoneNumberData[] = (object) [
                'phoneNumber' => $this->formatPhoneNumber($value, $params),
                'type' => $type,
                'primary' => $isPrimary,
            ];

            $entity->set('phoneNumberData', $phoneNumberData);

            return true;
        }

        return false;
    }

    private function processFieldEmailMulti(
        CoreEntity $entity,
        string $attribute,
        string $value,
        stdClass $valueMap,
    ): void {

        $forbiddenAttributeList = $this->getEditForbiddenAttributeList();

        if (
            in_array('emailAddress', $forbiddenAttributeList, true) ||
            in_array('emailAddressData', $forbiddenAttributeList, true)
        ) {
            return;
        }

        if (
            $this->isSyntheticEmailMultiAttribute($attribute) &&
            $entity->hasAttribute('emailAddress') &&
            $entity->hasAttribute('emailAddressData') &&
            !empty($value)
        ) {
            $emailAddressData = $entity->get('emailAddressData');
            $isPrimary = false;

            if (empty($emailAddressData)) {
                $emailAddressData = [];

                if (empty($valueMap->emailAddress)) {
                    $isPrimary = true;
                }
            }

            $o = (object) [
                'emailAddress' => $value,
                'primary' => $isPrimary,
            ];

            $emailAddressData[] = $o;

            $entity->set('emailAddressData', $emailAddressData);
        }
    }

    /**
     * @param string[] $row
     * @throws Forbidden
     */
    private function processAdditionalAccessCheck(
        CoreEntity $entity,
        ImportEntity $import,
        $row,
        int $index,
        int &$errorIndex,
    ): void {

        $noAccess = false;

        if (
            $entity instanceof User &&
            (
                in_array($entity->getType(), [User::TYPE_SUPER_ADMIN, User::TYPE_SYSTEM], true) ||
                in_array($entity->getFetched(User::ATTR_TYPE), [User::TYPE_SUPER_ADMIN, User::TYPE_SYSTEM], true)
            )
        ) {
            $noAccess = true;
        }

        if (!$noAccess) {
            try {
                $this->systemRestriction->assertUpdate($entity);
            } catch (Restricted) {
                $noAccess = true;
            }
        }

        if (!$noAccess) {
            return;
        }

        $this->createError(
            type: ImportError::TYPE_NO_ACCESS,
            index: $index,
            row: $row,
            import: $import,
            errorIndex: $errorIndex,
        );

        throw new Forbidden();
    }

    private function populateDefaultAssignment(CoreEntity $entity): void
    {
        if ($this->user->isPortal() || $this->user->isApi()) {
            return;
        }

        $entityType = $entity->getEntityType();
        $assignmentPermission = $this->aclManager->getPermissionLevel($this->user, Permission::ASSIGNMENT);

        if ($this->assignmentCheckerHelper->hasAssignedUsersField($entityType)) {
            $assignedUsersIds = $entity->get(Field::ASSIGNED_USERS . 'Ids');

            if (
                (
                    $assignmentPermission === Table::LEVEL_NO ||
                    !$this->aclManager->checkField($this->user, $entityType, Field::ASSIGNED_USERS, Table::ACTION_EDIT)
                ) &&
                ($assignedUsersIds === null || $assignedUsersIds === [])
            ) {
                $entity->set(Field::ASSIGNED_USERS . 'Ids', [$this->user->getId()]);
            }
        } else if ($this->assignmentCheckerHelper->hasAssignedUserField($entityType)) {
            if (
                (
                    $assignmentPermission === Table::LEVEL_NO ||
                    !$this->aclManager->checkField($this->user, $entityType, Field::ASSIGNED_USER, Table::ACTION_EDIT)
                ) &&
                !$entity->get(Field::ASSIGNED_USER . 'Id') &&
                !$entity->get(Field::ASSIGNED_USER . 'Name')
            ) {
                $entity->set(Field::ASSIGNED_USER . 'Id', $this->user->getId());
            }
        }

        $defaultTeam = $this->user->getDefaultTeam();

        if (
            $defaultTeam &&
            $entity->hasLinkMultipleField(Field::TEAMS) &&
            in_array($defaultTeam->getId(), $this->user->getTeamIdList(), true)
        ) {
            $teamsIds = $entity->get(Field::TEAMS . 'Ids');

            if (
                ($teamsIds === null || $teamsIds === []) &&
                (
                    $assignmentPermission === Table::LEVEL_NO ||
                    !$this->aclManager->checkField($this->user, $entityType, Field::TEAMS, Table::ACTION_EDIT)
                )
            ) {
                $entity->setLinkMultipleIdList(Field::TEAMS, [$defaultTeam->getId()]);
            }
        }
    }

    private function checkAssignment(CoreEntity $entity): bool
    {
        $entityType = $entity->getEntityType();

        /** @var ?class-string<AssignmentChecker<Entity>> $className */
        $className = $this->metadata->get(['aclDefs', $entityType, 'assignmentCheckerClassName']);

        if (!$className) {
            return $this->assignmentCheckerManager->check($this->user, $entity);
        }

        if (!array_key_exists($entityType, $this->customAssignmentCheckerCache)) {
            $this->customAssignmentCheckerCache[$entityType] = $this->injectableFactory->createWithBinding(
                $className,
                BindingContainerBuilder::create()
                    ->bindInstance(Acl::class, $this->aclManager->createUserAcl($this->user))
                    ->bindInstance(User::class, $this->user)
                    ->build()
            );
        }

        return $this->customAssignmentCheckerCache[$entityType]->check($this->user, $entity);
    }

    /**
     * @param string[] $attributeList
     */
    private function loadUpdatedLinkMultipleFields(
        CoreEntity $entity,
        array $attributeList,
        stdClass $defaultValues,
    ): void {

        $candidateList = array_unique(array_merge(
            $attributeList,
            array_keys(get_object_vars($defaultValues)),
        ));

        foreach ($candidateList as $attribute) {
            if ($attribute === '') {
                continue;
            }

            $field = null;

            if (str_ends_with($attribute, 'Ids')) {
                $field = substr($attribute, 0, -3);
            } else if (str_ends_with($attribute, 'Columns')) {
                $field = substr($attribute, 0, -7);
            }

            if ($field === null || $field === '' || !$entity->hasLinkMultipleField($field)) {
                continue;
            }

            $idsAttribute = $field . 'Ids';

            if (!$entity->hasFetched($idsAttribute)) {
                $entity->loadLinkMultipleField($field);
            }
        }
    }

    private function syncLinkMultipleIdsFromColumns(CoreEntity $entity): void
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entity->getEntityType());

        foreach ($entityDefs->getFieldList() as $fieldDefs) {
            if ($fieldDefs->getType() !== FieldType::LINK_MULTIPLE) {
                continue;
            }

            $field = $fieldDefs->getName();
            $idsAttribute = $field . 'Ids';
            $columnsAttribute = $field . 'Columns';

            if (
                !$entityDefs->hasAttribute($idsAttribute) ||
                !$entityDefs->hasAttribute($columnsAttribute) ||
                !$entity->isAttributeChanged($columnsAttribute) ||
                $entity->isAttributeChanged($idsAttribute)
            ) {
                continue;
            }

            $columns = $entity->get($columnsAttribute);

            if (!$columns instanceof stdClass) {
                continue;
            }

            $columnIds = array_map(
                static fn (int|string $key): string => (string) $key,
                array_keys(get_object_vars($columns))
            );

            if ($columnIds === []) {
                continue;
            }

            $existingIds = $entity->getFetched($idsAttribute);
            $mergedIds = array_values(array_unique(array_merge(
                is_array($existingIds) ? $existingIds : [],
                $columnIds
            )));

            $entity->set($idsAttribute, $mergedIds);
        }
    }

    /**
     * @throws Forbidden
     */
    private function checkNonRelationLinkFields(CoreEntity $entity): void
    {
        $entityType = $entity->getEntityType();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        foreach ($entityDefs->getFieldList() as $fieldDefs) {
            if ($fieldDefs->getType() !== FieldType::LINK) {
                continue;
            }

            $fieldName = $fieldDefs->getName();

            if ($entityDefs->hasRelation($fieldName)) {
                continue;
            }

            $idAttribute = $fieldName . 'Id';

            if (!$entityDefs->hasAttribute($idAttribute) || !$entity->isAttributeChanged($idAttribute)) {
                continue;
            }

            $id = $entity->get($idAttribute);

            if ($id === null || $id === '') {
                continue;
            }

            if (!is_string($id)) {
                throw new Forbidden("Invalid link ID for '$fieldName'.");
            }

            if ($fieldDefs->getParam('importDisabled')) {
                throw new Forbidden("Field '$fieldName' is disabled for import.");
            }

            $foreignEntityType = $fieldDefs->getParam('entity');

            if (!is_string($foreignEntityType) || $foreignEntityType === '') {
                continue;
            }

            if (
                $fieldName === 'targetList' &&
                $entityDefs->hasRelation('targetLists') &&
                (
                    !$this->aclManager->checkField($this->user, $entityType, 'targetLists', Table::ACTION_EDIT) ||
                    !$this->aclManager->checkLink($this->user, $entityType, 'targetLists', Table::ACTION_EDIT)
                )
            ) {
                throw new Forbidden("No edit access to 'targetLists'.");
            }

            $foreignEntity = $this->entityManager->getEntityById($foreignEntityType, $id);

            if (!$foreignEntity || !$this->aclManager->tryCheck($this->user, $foreignEntity, Table::ACTION_READ)) {
                throw new Forbidden("No access to foreign record for '$fieldName'.");
            }
        }
    }

    private function isSyntheticEmailMultiAttribute(string $attribute): bool
    {
        return str_starts_with($attribute, 'emailAddress') &&
            $attribute !== 'emailAddress' &&
            is_numeric(substr($attribute, 12)) &&
            intval(substr($attribute, 12)) >= 2 &&
            intval(substr($attribute, 12)) <= 4;
    }

    /**
     * @return string[]
     */
    private function getSyntheticPhoneMultiAttributeList(string $entityType): array
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if (
            !$entityDefs->hasAttribute('phoneNumber') ||
            $entityDefs->getAttribute('phoneNumber')->getParam('fieldType') !== FieldType::PHONE
        ) {
            return [];
        }

        $typeList = $this->metadata->get(['entityDefs', $entityType, 'fields', 'phoneNumber', 'typeList']) ?? [];
        $list = [];

        foreach ($typeList as $type) {
            if (is_string($type)) {
                $list[] = 'phoneNumber' . str_replace(' ', '_', ucfirst($type));
            }
        }

        return $list;
    }

    /**
     * @param Failure[] $failureList
     */
    private function sanitizeDefaultValues(CoreEntity $entity, stdClass $values, array &$failureList): void
    {
        $stringRequiredTypes = [
            AttributeType::FOREIGN_ID,
            AttributeType::FOREIGN_TYPE,
            AttributeType::DATE,
            AttributeType::DATETIME,
        ];

        foreach (get_object_vars($values) as $attribute => $value) {
            if ($value === null || !$entity->hasAttribute($attribute)) {
                continue;
            }

            $type = $entity->getAttributeType($attribute);

            if (in_array($type, $stringRequiredTypes, true) && !is_string($value)) {
                unset($values->$attribute);

                $field = $attribute;

                if ($type === AttributeType::FOREIGN_ID && str_ends_with($attribute, 'Id')) {
                    $field = substr($attribute, 0, -2);
                } else if ($type === AttributeType::FOREIGN_TYPE && str_ends_with($attribute, 'Type')) {
                    $field = substr($attribute, 0, -4);
                }

                $failureList[] = new Failure($entity->getEntityType(), $field, 'valid');
            }
        }
    }

    private function getLinkCheck(): LinkCheck
    {
        if (!$this->linkCheck) {
            $this->linkCheck = $this->injectableFactory->createWithBinding(
                LinkCheck::class,
                BindingContainerBuilder::create()
                    ->bindInstance(Acl::class, $this->aclManager->createUserAcl($this->user))
                    ->bindInstance(User::class, $this->user)
                    ->build()
            );
        }

        return $this->linkCheck;
    }

    private function hasChangedAttributes(Entity $entity): bool
    {
        foreach ($entity->getAttributeList() as $attribute) {
            if ($entity->isAttributeChanged($attribute)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int|string, mixed> $attributeList
     * @param-out string[] $attributeList
     * @throws Forbidden
     */
    private function applyAcl(array &$attributeList): void
    {
        $entityType = $this->entityType ?? throw new LogicException();

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        $forbiddenAttributeList = $this->getEditForbiddenAttributeList();

        $emailForbidden =
            in_array('emailAddress', $forbiddenAttributeList, true) ||
            in_array('emailAddressData', $forbiddenAttributeList, true);

        $phoneForbidden =
            in_array('phoneNumber', $forbiddenAttributeList, true) ||
            in_array('phoneNumberData', $forbiddenAttributeList, true);

        $phoneMultiAttributeList = $phoneForbidden ?
            $this->getSyntheticPhoneMultiAttributeList($entityType) :
            [];

        $action = $this->params->getAction() ?? self::DEFAULT_ACTION;
        $isUpdateAction = in_array($action, [Params::ACTION_CREATE_AND_UPDATE, Params::ACTION_UPDATE], true);
        $updateByIndexMap = $isUpdateAction
            ? array_fill_keys(array_filter($this->params->getUpdateBy(), 'is_int'), true)
            : [];
        /** @var ?string[] $readForbiddenAttributeList */
        $readForbiddenAttributeList = null;

        /** @var string[] $sanitizedAttributeList */
        $sanitizedAttributeList = [];

        foreach ($attributeList as $k => $attribute) {
            if (!is_string($attribute)) {
                $sanitizedAttributeList[$k] = '';

                continue;
            }

            if (in_array($attribute, self::SYSTEM_RESTRICTED_ATTRIBUTE_LIST, true)) {
                $sanitizedAttributeList[$k] = '';

                continue;
            }

            if ($emailForbidden && $this->isSyntheticEmailMultiAttribute($attribute)) {
                $sanitizedAttributeList[$k] = '';

                continue;
            }

            if ($phoneForbidden && in_array($attribute, $phoneMultiAttributeList, true)) {
                $sanitizedAttributeList[$k] = '';

                continue;
            }

            if (!in_array($attribute, $forbiddenAttributeList, true)) {
                $sanitizedAttributeList[$k] = $attribute;

                continue;
            }

            $attributeDefs = $entityDefs->tryGetAttribute($attribute);

            if (
                $attributeDefs?->getType() === AttributeType::FOREIGN &&
                $entityDefs->tryGetField($attribute)?->getParam('relateOnImport') &&
                $this->aclManager->checkField($this->user, $entityType, $attribute)
            ) {
                $sanitizedAttributeList[$k] = $attribute;

                continue;
            }

            if (is_int($k) && isset($updateByIndexMap[$k])) {
                if ($readForbiddenAttributeList === null) {
                    $readForbiddenAttributeList = $this->aclManager->getScopeForbiddenAttributeList(
                        $this->user,
                        $entityType,
                        Table::ACTION_READ
                    );
                }

                if ($this->isValidUpdateByAttribute($attribute, $entityDefs, $readForbiddenAttributeList)) {
                    $sanitizedAttributeList[$k] = $attribute;

                    continue;
                }
            }

            $sanitizedAttributeList[$k] = '';
        }

        $attributeList = $sanitizedAttributeList;

        if ($entityType === User::ENTITY_TYPE) {
            $this->unsetUserAttributeList($attributeList);
        }

        if (!$this->aclManager->checkScope($this->user, ImportEntity::ENTITY_TYPE)) {
            throw new Forbidden("Import scope is forbidden.");
        }

        if (!$this->systemRestriction->checkEntityTypeWrite($entityType)) {
            throw new Forbidden("Import is restricted for '$entityType'.");
        }

        if (!$this->aclManager->checkScope($this->user, $entityType, Table::ACTION_CREATE)) {
            throw new Forbidden("Create is forbidden for '$entityType'.");
        }
    }

    private function getUserFieldValidationManager(): FieldValidationManager
    {
        if (!$this->userFieldValidationManager) {
            $this->userFieldValidationManager = $this->injectableFactory->createWithBinding(
                FieldValidationManager::class,
                BindingContainerBuilder::create()
                    ->bindInstance(User::class, $this->user)
                    ->bindInstance(Acl::class, $this->aclManager->createUserAcl($this->user))
                    ->build()
            );
        }

        return $this->userFieldValidationManager;
    }

    private function prepareDelimiter(Params $params): string
    {
        return CsvRowReader::resolveDelimiter($params);
    }

    private function prepareEnclosure(Params $params): string
    {
        return CsvRowReader::resolveEnclosure($params);
    }

    /**
     * @param string[] $attributeList
     */
    private function unsetUserAttributeList(array &$attributeList): void
    {
        foreach ($attributeList as $k => $attribute) {
            if (in_array($attribute, self::USER_RESTRICTED_ATTRIBUTE_LIST, true)) {
                $attributeList[$k] = '';
            }
        }
    }

    private function filterValuesMap(stdClass $values): stdClass
    {
        $forbiddenAttributeMap = $this->getEditForbiddenAttributeMap();

        $output = (object) [];

        foreach (get_object_vars($values) as $attribute => $value) {
            if (
                $attribute === Attribute::ID ||
                isset($forbiddenAttributeMap[$attribute])
            ) {
                continue;
            }

            $output->$attribute = $value;
        }

        return $output;
    }

    private function resetRunCaches(): void
    {
        $this->compiledUpdateByPlan = null;
        $this->compiledUpdateByKey = null;
        $this->hasCompiledUpdateByPlan = false;
        $this->editForbiddenAttributeMapCache = null;
        $this->cachedWritableAttrKey = null;
        $this->cachedWritableAttributeList = [];
    }

    /**
     * @return array<string, true>
     */
    private function getEditForbiddenAttributeMap(): array
    {
        if ($this->editForbiddenAttributeMapCache === null) {
            $this->editForbiddenAttributeMapCache = array_fill_keys(
                $this->getEditForbiddenAttributeList(),
                true
            );
        }

        return $this->editForbiddenAttributeMapCache;
    }

    /**
     * Strips edit-forbidden attributes (such as read-only updateBy lookup keys) before writing row values.
     *
     * @param string[] $attributeList
     * @return string[]
     */
    private function getWritableAttributeList(array $attributeList): array
    {
        $entityType = $this->entityType ?? throw new LogicException();
        $cacheKey = [$entityType, $attributeList];

        if ($this->cachedWritableAttrKey === $cacheKey) {
            return $this->cachedWritableAttributeList;
        }

        $forbiddenMap = $this->getEditForbiddenAttributeMap();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $writable = [];

        foreach ($attributeList as $k => $attribute) {
            if ($attribute === '' || !isset($forbiddenMap[$attribute])) {
                $writable[$k] = $attribute;

                continue;
            }

            $attributeDefs = $entityDefs->tryGetAttribute($attribute);

            if (
                $attributeDefs?->getType() === AttributeType::FOREIGN &&
                $entityDefs->tryGetField($attribute)?->getParam('relateOnImport') &&
                $this->aclManager->checkField($this->user, $entityType, $attribute)
            ) {
                $writable[$k] = $attribute;

                continue;
            }

            $writable[$k] = '';
        }

        $this->cachedWritableAttrKey = $cacheKey;
        $this->cachedWritableAttributeList = $writable;

        return $writable;
    }

    /**
     * Compiles and caches the validated updateBy lookup plan and ACL-scoped base query once per Import run.
     *
     * @param string[] $attributeList
     * @param mixed[] $updateBy
     * @return ?array{
     *   attributeByIndex: array<int, string>,
     *   attributeList: string[],
     *   baseQuery: ?Select,
     *   forbidden: bool,
     * }
     */
    private function getUpdateByPlan(array $attributeList, array $updateBy): ?array
    {
        $entityType = $this->entityType ?? throw new LogicException();
        $cacheKey = [$entityType, $attributeList, $updateBy];

        if ($this->hasCompiledUpdateByPlan && $this->compiledUpdateByKey === $cacheKey) {
            return $this->compiledUpdateByPlan;
        }

        if ($updateBy === []) {
            $this->compiledUpdateByKey = $cacheKey;
            $this->hasCompiledUpdateByPlan = true;
            $this->compiledUpdateByPlan = null;

            return null;
        }

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $readForbiddenAttributeList = $this->aclManager->getScopeForbiddenAttributeList(
            $this->user,
            $entityType,
            Table::ACTION_READ
        );

        /** @var array<int, string> $attributeByIndex */
        $attributeByIndex = [];
        /** @var string[] $updateByAttributeList */
        $updateByAttributeList = [];

        foreach ($updateBy as $i) {
            if (
                !is_int($i) ||
                !array_key_exists($i, $attributeList) ||
                !$this->isValidUpdateByAttribute(
                    $attributeList[$i],
                    $entityDefs,
                    $readForbiddenAttributeList
                )
            ) {
                $this->compiledUpdateByKey = $cacheKey;
                $this->hasCompiledUpdateByPlan = true;
                $this->compiledUpdateByPlan = null;

                return null;
            }

            $attributeByIndex[$i] = $attributeList[$i];
            $updateByAttributeList[] = $attributeList[$i];
        }

        try {
            $scopedBaseQuery = $this->selectBuilderFactory
                ->create()
                ->forUser($this->user)
                ->from($entityType)
                ->withAccessControlFilter()
                ->build();

            $queryBuilder = OrmSelectBuilder::create()->clone($scopedBaseQuery);
            $addedJoins = [];

            foreach ($updateByAttributeList as $updateByAttr) {
                $attrDefs = $entityDefs->getAttribute($updateByAttr);

                if ($attrDefs->getType() !== AttributeType::FOREIGN) {
                    continue;
                }

                /** @var string $relation */
                $relation = $attrDefs->getParam(AttributeParam::RELATION);
                $foreignEntityType = $entityDefs->getRelation($relation)->getForeignEntityType();

                if (!isset($addedJoins[$relation])) {
                    $addedJoins[$relation] = true;

                    if (!$this->hasJoinAlias($scopedBaseQuery, $relation)) {
                        $queryBuilder->leftJoin($relation);
                    }

                    if (!$this->hasAllReadLevel($foreignEntityType)) {
                        $foreignBaseQuery = $this->selectBuilderFactory
                            ->create()
                            ->forUser($this->user)
                            ->from($foreignEntityType)
                            ->withAccessControlFilter()
                            ->build();

                        $foreignIdSubSelect = OrmSelectBuilder::create()
                            ->clone($foreignBaseQuery)
                            ->select([Attribute::ID])
                            ->build();

                        $queryBuilder->where(
                            Cond::in(Expr::column($relation . '.id'), $foreignIdSubSelect)
                        );
                    }
                }
            }

            $compiledBaseQuery = $queryBuilder->build();
        } catch (Forbidden) {
            $this->compiledUpdateByKey = $cacheKey;
            $this->hasCompiledUpdateByPlan = true;
            $this->compiledUpdateByPlan = [
                'attributeByIndex' => $attributeByIndex,
                'attributeList' => $updateByAttributeList,
                'baseQuery' => null,
                'forbidden' => true,
            ];

            return $this->compiledUpdateByPlan;
        }

        $this->compiledUpdateByKey = $cacheKey;
        $this->hasCompiledUpdateByPlan = true;
        $this->compiledUpdateByPlan = [
            'attributeByIndex' => $attributeByIndex,
            'attributeList' => $updateByAttributeList,
            'baseQuery' => $compiledBaseQuery,
            'forbidden' => false,
        ];

        return $this->compiledUpdateByPlan;
    }

    /**
     * @return string[]
     */
    private function getEditForbiddenAttributeList(): array
    {
        $entityType = $this->entityType ?? throw new LogicException();

        $list = array_merge(
            $this->aclManager->getScopeForbiddenAttributeList($this->user, $entityType, Table::ACTION_EDIT),
            self::SYSTEM_RESTRICTED_ATTRIBUTE_LIST,
        );

        if ($entityType === User::ENTITY_TYPE) {
            $list = array_merge($list, self::USER_RESTRICTED_ATTRIBUTE_LIST);
        }

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        foreach ($entityDefs->getFieldList() as $fieldDefs) {
            if (
                $fieldDefs->getType() === FieldType::LINK &&
                $fieldDefs->getParam('importDisabled') &&
                !$entityDefs->hasRelation($fieldDefs->getName())
            ) {
                $list[] = $fieldDefs->getName() . 'Id';
                $list[] = $fieldDefs->getName() . 'Name';
            }
        }

        return $list;
    }

    /**
     * @param string[] $readForbiddenAttributeList
     */
    private function isValidUpdateByAttribute(
        string $attribute,
        EntityDefs $entityDefs,
        array $readForbiddenAttributeList,
    ): bool {
        if (
            $attribute === '' ||
            preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $attribute) !== 1 ||
            in_array(strtoupper($attribute), ['AND', 'OR', 'NOT', 'EXISTS'], true)
        ) {
            return false;
        }

        if (
            in_array($attribute, $readForbiddenAttributeList, true) ||
            in_array($attribute, self::SYSTEM_RESTRICTED_ATTRIBUTE_LIST, true)
        ) {
            return false;
        }

        if (
            $this->entityType === User::ENTITY_TYPE &&
            in_array($attribute, self::USER_RESTRICTED_ATTRIBUTE_LIST, true)
        ) {
            return false;
        }

        if (!$entityDefs->hasAttribute($attribute)) {
            return false;
        }

        $attributeDefs = $entityDefs->getAttribute($attribute);

        if (
            $attributeDefs->isNotStorable() &&
            $attributeDefs->getType() !== AttributeType::FOREIGN
        ) {
            $whereDef = $attributeDefs->getParam('where');

            if (!is_array($whereDef) || !array_key_exists('=', $whereDef)) {
                return false;
            }
        }

        if (
            $entityDefs->hasField($attribute) &&
            $entityDefs->getField($attribute)->getType() === FieldType::PERSON_NAME
        ) {
            $suffix = ucfirst($attribute);

            $componentAttrs = $attribute === 'name' ?
                ['firstName', 'lastName', 'middleName'] :
                ['first' . $suffix, 'last' . $suffix, 'middle' . $suffix];

            foreach ($componentAttrs as $componentAttr) {
                if (in_array($componentAttr, $readForbiddenAttributeList, true)) {
                    return false;
                }
            }
        }

        if ($attributeDefs->getType() === AttributeType::FOREIGN) {
            $relation = $attributeDefs->getParam(AttributeParam::RELATION);

            if (!is_string($relation) || !$entityDefs->hasRelation($relation)) {
                return false;
            }

            if (
                !$this->aclManager->checkLink($this->user, $this->entityType ?? '', $relation, Table::ACTION_READ) ||
                !$this->aclManager->checkField($this->user, $this->entityType ?? '', $relation, Table::ACTION_READ)
            ) {
                return false;
            }

            $relationDefs = $entityDefs->getRelation($relation);

            if (!$relationDefs->hasForeignEntityType()) {
                return false;
            }

            $foreignEntityType = $relationDefs->getForeignEntityType();

            if (!$this->aclManager->tryCheck($this->user, $foreignEntityType, Table::ACTION_READ)) {
                return false;
            }

            $foreignParam = $attributeDefs->getParam('foreign');
            $foreignAttrList = [];

            if (is_string($foreignParam) && $foreignParam !== '') {
                $foreignAttrList[] = $foreignParam;
            } else if (is_array($foreignParam)) {
                foreach ($foreignParam as $part) {
                    if (is_string($part) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $part) === 1) {
                        $foreignAttrList[] = $part;
                    }
                }
            }

            if ($foreignAttrList === []) {
                return false;
            }

            $foreignReadForbidden = $this->aclManager->getScopeForbiddenAttributeList(
                $this->user,
                $foreignEntityType,
                Table::ACTION_READ
            );

            foreach ($foreignAttrList as $foreignAttr) {
                if (in_array($foreignAttr, $foreignReadForbidden, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function hasJoinAlias(Select $query, string $alias): bool
    {
        foreach (array_merge($query->getJoins(), $query->getLeftJoins()) as $join) {
            $joinAlias = $join->getAlias() ?? (is_string($join->getTarget()) ? $join->getTarget() : null);

            if ($joinAlias === $alias) {
                return true;
            }
        }

        return false;
    }

    private function hasAllReadLevel(string $entityType): bool
    {
        try {
            return $this->aclManager->getLevel($this->user, $entityType, Table::ACTION_READ) === Table::LEVEL_ALL;
        } catch (NotImplemented) {
            return false;
        }
    }

    /**
     * @throws Error
     * @throws Forbidden
     */
    private function getAttachment(): Attachment
    {
        $id = $this->attachmentId ?? throw new LogicException();

        $attachment = $this->entityManager->getRepositoryByClass(Attachment::class)->getById($id);

        if (!$attachment) {
            throw new Error('Attachment not found.');
        }

        if ($attachment->getRole() !== self::FILE_ROLE) {
            throw new Error('Wrong attachment.');
        }

        if (
            !$this->user->isEffectiveAdmin() &&
            !$this->user->isSystem() &&
            $attachment->getCreatedBy()?->getId() !== $this->user->getId()
        ) {
            throw new Forbidden('No access to attachment.');
        }

        return $attachment;
    }
}
