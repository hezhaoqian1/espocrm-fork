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
use Espo\Core\Acl\Exceptions\Restricted;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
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
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\Entities\User;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportEntity as ImportEntityEntity;

use stdClass;
use DateTime;
use DateTimeZone;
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
    private const int UPDATE_BY_FOREIGN_CANDIDATE_LIMIT = 100;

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
    /** @var array<string, AssignmentChecker<Entity>> */
    private array $customAssignmentCheckerCache = [];
    /** @var array<int, true> */
    private array $updateByOnlyIndices = [];
    /** @var array<string, true> */
    private array $updateByOnlyAttributeMap = [];
    private ?Select $cachedUpdateBySelectQuery = null;
    private ?string $cachedUpdateBySelectKey = null;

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
        $this->customAssignmentCheckerCache = [];
        $this->updateByOnlyIndices = [];
        $this->updateByOnlyAttributeMap = [];
        $this->cachedUpdateBySelectQuery = null;
        $this->cachedUpdateBySelectKey = null;

        return $this;
    }

    /**
     * Set an entity type.
     */
    public function setEntityType(string $entityType): self
    {
        $this->entityType = $entityType;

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

        return $this;
    }

    /**
     * Set import parameters.
     */
    public function setParams(Params $params): self
    {
        $this->params = $params;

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
        $hasForeignUpdateBy = false;

        if (in_array($action, [Params::ACTION_CREATE_AND_UPDATE, Params::ACTION_UPDATE], true)) {
            $updateBy = $params->getUpdateBy();
            $entityDefs = $this->entityManager->getDefs()->getEntity($this->entityType);

            if (count($updateBy)) {
                foreach ($updateBy as $i) {
                    if (
                        array_key_exists($i, $attributeList) &&
                        $attributeList[$i] !== '' &&
                        array_key_exists($i, $row)
                    ) {
                        $attr = $attributeList[$i];

                        if (
                            preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $attr) !== 1 ||
                            !$entityDefs->hasAttribute($attr)
                        ) {
                            continue;
                        }

                        $attrDefs = $entityDefs->getAttribute($attr);

                        if ($attrDefs->getType() === AttributeType::FOREIGN) {
                            $hasForeignUpdateBy = true;
                        }

                        try {
                            $parsedLookupValue = $this->parseUpdateByLookupValue($attrDefs, $attr, $row[$i], $params);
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

                        $updateByAttributeList[] = $attr;

                        $whereClause[$attr] = $parsedLookupValue;
                    }
                }
            }
        }

        $recordService = $this->recordServiceContainer->get($this->entityType);

        if (
            $action === Params::ACTION_CREATE_AND_UPDATE ||
            $action === Params::ACTION_UPDATE
        ) {
            if (!count($updateByAttributeList)) {
                return null;
            }

            $entity = null;

            try {
                $selectQuery = $this->getUpdateBySelectQuery($this->entityType);
                $queryBuilder = $this->entityManager
                    ->getRDBRepository($this->entityType)
                    ->clone($selectQuery)
                    ->where($whereClause);

                if ($hasForeignUpdateBy) {
                    $candidates = $queryBuilder
                        ->limit(0, self::UPDATE_BY_FOREIGN_CANDIDATE_LIMIT)
                        ->find();

                    foreach ($candidates as $candidate) {
                        if (
                            $this->aclManager->tryCheck($this->user, $candidate, Table::ACTION_READ) &&
                            $this->checkUpdateByForeignEntityAccess($candidate, $updateByAttributeList)
                        ) {
                            $entity = $candidate;

                            break;
                        }
                    }
                } else {
                    $candidate = $queryBuilder->findOne();

                    if (
                        $candidate &&
                        $this->aclManager->tryCheck($this->user, $candidate, Table::ACTION_READ) &&
                        $this->checkUpdateByForeignEntityAccess($candidate, $updateByAttributeList)
                    ) {
                        $entity = $candidate;
                    }
                }
            } catch (Forbidden) {
                $entity = null;
            } catch (PDOException $e) {
                $this->log->error("Import updateBy lookup: " . $e->getMessage());

                $this->createError(
                    type: str_starts_with((string) $e->getCode(), '23')
                        ? ImportError::TYPE_INTEGRITY_CONSTRAINT_VIOLATION
                        : null,
                    index: $index,
                    row: $row,
                    import: $import,
                    errorIndex: $errorIndex,
                );

                return ['isError' => true];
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
                    $this->canAssignExplicitId() &&
                    array_key_exists(Attribute::ID, $whereClause) &&
                    is_string($whereClause[Attribute::ID]) &&
                    $whereClause[Attribute::ID] !== ''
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

        $defaultValues = $this->filterValuesMap($params->getDefaultValues());

        $writableAttributeList = [];

        foreach ($attributeList as $i => $attribute) {
            if ($attribute !== '' && !isset($this->updateByOnlyIndices[$i])) {
                $writableAttributeList[$i] = $attribute;
            }
        }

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

        $this->processForeignNames($writableAttributeList, $entity);
        $this->processForeignFields($writableAttributeList, $entity);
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
                    $isDuplicate = $recordService->checkIsDuplicate($entity);
                }
            }

            if ($isNew && $entity->hasId() && $this->canAssignExplicitId()) {
                // Only privileged admins/system users may overwrite/purge soft-deleted IDs.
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

            if ($e instanceof PDOException && str_starts_with((string) $e->getCode(), '23')) {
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

        $found = $this->entityManager
            ->getRDBRepository($foreignEntityType)
            ->clone($query)
            ->select([Attribute::ID])
            ->where($where)
            ->findOne();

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

        if (isset($this->updateByOnlyAttributeMap[$attribute])) {
            return;
        }

        if ($attribute === Attribute::ID) {
            if ($action === Params::ACTION_CREATE && $value !== '' && $this->canAssignExplicitId()) {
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

            if ($value === '' && $attributeType !== Entity::BOOL && $entity->isNew()) {
                return;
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
     * @throws ValidationError
     */
    private function parseValue(CoreEntity $entity, string $attribute, string $value): mixed
    {
        $params = $this->params;

        $rawDecimalMark = $params->getDecimalMark();
        /** @var non-empty-string $decimalMark */
        $decimalMark = ($rawDecimalMark !== null && $rawDecimalMark !== '')
            ? $rawDecimalMark
            : self::DEFAULT_DECIMAL_MARK;

        $dateFormat = DateTimeUtil::convertFormatToSystem(
            $params->getDateFormat() ?? self::DEFAULT_DATE_FORMAT
        );

        $timeFormat = DateTimeUtil::convertFormatToSystem(
            $params->getTimeFormat() ?? self::DEFAULT_TIME_FORMAT
        );

        $timezone = $params->getTimezone() ?? 'UTC';

        $type = $entity->getAttributeType($attribute);

        if ($type !== Entity::BOOL && $value === '') {
            return null;
        }

        $fieldDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entity->getEntityType())
            ->tryGetField($attribute);

        if ($fieldDefs) {
            $fieldType = $fieldDefs->getType();

            if (
                $fieldType === FieldType::CURRENCY &&
                $fieldDefs->getParam(FieldParam::DECIMAL)
            ) {
                $value = $this->transformFloatString($decimalMark, $value);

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
                $dt = DateTime::createFromFormat($dateFormat, $value);

                $errorData = DateTime::getLastErrors();

                if (!$dt || ($errorData && $errorData['warnings'] !== [])) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                return $dt->format(DateTimeUtil::SYSTEM_DATE_FORMAT);

            case Entity::DATETIME:
                /** @noinspection PhpUnhandledExceptionInspection */
                $timezone = new DateTimeZone($timezone);

                $dt = DateTime::createFromFormat($dateFormat . ' ' . $timeFormat, $value, $timezone);

                $errorData = DateTime::getLastErrors();

                if (!$dt || ($errorData && $errorData['warnings'] !== [])) {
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

                $floatValue = floatval($value);

                if (!is_finite($floatValue)) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                return $floatValue;

            case Entity::INT:
                $intValue = $this->transformIntString($decimalMark, $value);

                if ($intValue === null) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                return $intValue;

            case Entity::BOOL:
                if ($value !== '0' && $value && strtolower($value) !== 'false') {
                    return true;
                }

                return false;

            case Entity::JSON_OBJECT:
                return Json::decode($value);

            case Entity::JSON_ARRAY:
                if (!strlen($value)) {
                    return [];
                }

                $list = $value[0] === '[' ?
                    Json::decode($value) :
                    array_map(fn ($it) => trim($it), explode(',', $value));

                if (is_array($list) && $fieldDefs?->getType() === FieldType::URL_MULTIPLE) {
                    $list = array_map(fn ($it) => is_string($it) ? self::encodeUrl($it) : $it, $list);
                }

                return $list;
        }

        return $this->prepareAttributeValue($entity, $attribute, $value);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function prepareAttributeValue(CoreEntity $entity, string $attribute, $value)
    {
        if (
            is_string($value) &&
            $entity->getAttributeType($attribute) === $entity::VARCHAR
        ) {
            $maxLength = $entity->getAttributeParam($attribute, AttributeParam::LEN);

            if ($maxLength && is_numeric($maxLength)) {
                $maxLength = (int) $maxLength;

                if ($maxLength > 0 && mb_strlen($value, 'UTF-8') > $maxLength) {
                    $value = mb_substr($value, 0, $maxLength, 'UTF-8');
                }
            }
        }

        return $value;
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

    /**
     * @param non-empty-string $decimalMark
     */
    private function transformFloatString(string $decimalMark, string $value): ?string
    {
        if (
            strlen($decimalMark) !== 1 ||
            ctype_digit($decimalMark) ||
            in_array($decimalMark, ['+', '-', ' '], true)
        ) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $parts = explode($decimalMark, $value);

        if (count($parts) > 2) {
            return null;
        }

        $left = $parts[0];
        $right = $parts[1] ?? null;

        $sign = '';

        if (str_starts_with($left, '-') || str_starts_with($left, '+')) {
            $sign = $left[0];
            $left = substr($left, 1);
        }

        $leftDigits = $this->normalizeGroupedIntegerPart($decimalMark, $left);

        if ($leftDigits === null) {
            return null;
        }

        if ($right !== null) {
            if (preg_match('/\A[0-9]+\z/', $right) !== 1) {
                return null;
            }

            return $sign . $leftDigits . '.' . $right;
        }

        return $sign . $leftDigits;
    }

    /**
     * @param non-empty-string $decimalMark
     */
    private function transformIntString(string $decimalMark, string $value): ?int
    {
        if (
            strlen($decimalMark) !== 1 ||
            ctype_digit($decimalMark) ||
            in_array($decimalMark, ['+', '-', ' '], true)
        ) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || str_contains($value, $decimalMark)) {
            return null;
        }

        $sign = '';

        if (str_starts_with($value, '-') || str_starts_with($value, '+')) {
            $sign = $value[0];
            $value = substr($value, 1);
        }

        $digits = $this->normalizeGroupedIntegerPart($decimalMark, $value);

        if ($digits === null) {
            return null;
        }

        $parsed = filter_var($sign . $digits, FILTER_VALIDATE_INT);

        return is_int($parsed) ? $parsed : null;
    }

    /**
     * Strictly parses either plain digits or 3-digit thousands-grouped digits using one consistent separator
     * (space, comma, dot, or apostrophe) that does not collide with the active decimal mark.
     *
     * @param non-empty-string $decimalMark
     */
    private function normalizeGroupedIntegerPart(string $decimalMark, string $raw): ?string
    {
        if ($raw === '') {
            return null;
        }

        if (preg_match('/\A[0-9]+\z/', $raw) === 1) {
            return $raw;
        }

        if (preg_match("/\\A[1-9][0-9]{0,2}([ ,.'])[0-9]{3}(?:\\1[0-9]{3})*\\z/", $raw, $matches) !== 1) {
            return null;
        }

        $separator = $matches[1];

        if ($separator === $decimalMark) {
            return null;
        }

        return str_replace($separator, '', $raw);
    }

    private function canAssignExplicitId(): bool
    {
        return (!$this->user->isPortal() && $this->aclManager->checkAdmin($this->user)) ||
            $this->user->isSystem();
    }

    /**
     * @throws Forbidden
     */
    private function getUpdateBySelectQuery(string $entityType): Select
    {
        $userId = $this->user->hasId() ? $this->user->getId() : '';
        $cacheKey = $entityType . ':' . $userId;

        if ($this->cachedUpdateBySelectQuery !== null && $this->cachedUpdateBySelectKey === $cacheKey) {
            return $this->cachedUpdateBySelectQuery;
        }

        $this->cachedUpdateBySelectQuery = $this->selectBuilderFactory
            ->create()
            ->forUser($this->user)
            ->from($entityType)
            ->withAccessControlFilter()
            ->build();
        $this->cachedUpdateBySelectKey = $cacheKey;

        return $this->cachedUpdateBySelectQuery;
    }

    /**
     * @throws ValidationError
     */
    private function parseUpdateByLookupValue(
        \Espo\ORM\Defs\AttributeDefs $attributeDefs,
        string $attribute,
        string $rawValue,
        Params $params,
    ): mixed {
        $type = $attributeDefs->getType();

        if ($type === AttributeType::INT) {
            $decimalMark = $params->getDecimalMark();

            if (!is_string($decimalMark) || $decimalMark === '') {
                $decimalMark = self::DEFAULT_DECIMAL_MARK;
            }

            $parsed = $this->transformIntString($decimalMark, $rawValue);

            if ($parsed === null) {
                throw ValidationError::create(
                    new Failure($this->entityType ?? '', $attribute, 'int')
                );
            }

            return $parsed;
        }

        if ($type === AttributeType::FLOAT) {
            $decimalMark = $params->getDecimalMark();

            if (!is_string($decimalMark) || $decimalMark === '') {
                $decimalMark = self::DEFAULT_DECIMAL_MARK;
            }

            $parsed = $this->transformFloatString($decimalMark, $rawValue);

            if ($parsed === null || !is_finite((float) $parsed)) {
                throw ValidationError::create(
                    new Failure($this->entityType ?? '', $attribute, 'float')
                );
            }

            return (float) $parsed;
        }

        return $rawValue;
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
     */
    private function processForeignNames(array $attributeList, CoreEntity $entity): void
    {
        foreach ($attributeList as $attribute) {
            if (!$entity->hasAttribute($attribute)) {
                continue;
            }

            if (
                $entity->getAttributeType($attribute) === Entity::FOREIGN &&
                $entity->getAttributeParam($attribute, AttributeParam::FOREIGN) === Field::NAME
            ) {
                $this->processForeignAttribute($entity, $attribute);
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
     */
    private function processForeignFields(array $attributeList, CoreEntity $entity): void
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
                $this->processForeignAttribute($entity, $attribute);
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

        $this->updateByOnlyIndices = [];
        $this->updateByOnlyAttributeMap = [];
        $this->cachedUpdateBySelectQuery = null;
        $this->cachedUpdateBySelectKey = null;

        $action = $this->params->getAction() ?? self::DEFAULT_ACTION;
        $isUpdateAction = in_array($action, [Params::ACTION_CREATE_AND_UPDATE, Params::ACTION_UPDATE], true);
        $updateBy = $isUpdateAction ? $this->params->getUpdateBy() : [];

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if ($isUpdateAction && $updateBy !== []) {
            $readForbiddenAttributeList = $this->aclManager->getScopeForbiddenAttributeList(
                $this->user,
                $entityType,
                Table::ACTION_READ
            );

            foreach ($updateBy as $updateByIndex) {
                if (!is_int($updateByIndex) || !array_key_exists($updateByIndex, $attributeList)) {
                    continue;
                }

                $rawAttr = $attributeList[$updateByIndex];

                if (!is_string($rawAttr) || $rawAttr === '') {
                    continue;
                }

                if (
                    in_array($rawAttr, self::SYSTEM_RESTRICTED_ATTRIBUTE_LIST, true) ||
                    ($entityType === User::ENTITY_TYPE && in_array($rawAttr, self::USER_RESTRICTED_ATTRIBUTE_LIST, true))
                ) {
                    continue;
                }

                $this->validateUpdateByAttribute($entityDefs, $entityType, $rawAttr, $readForbiddenAttributeList);
            }
        }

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

        /** @var string[] $sanitizedAttributeList */
        $sanitizedAttributeList = [];

        foreach ($attributeList as $k => $attribute) {
            if (!is_string($attribute) || $attribute === '') {
                $sanitizedAttributeList[$k] = '';

                continue;
            }

            if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $attribute) !== 1) {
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

            if (
                $isUpdateAction &&
                is_int($k) &&
                in_array($k, $updateBy, true) &&
                !($entityType === User::ENTITY_TYPE && in_array($attribute, self::USER_RESTRICTED_ATTRIBUTE_LIST, true))
            ) {
                $sanitizedAttributeList[$k] = $attribute;
                $this->updateByOnlyIndices[$k] = true;
                $this->updateByOnlyAttributeMap[$attribute] = true;

                continue;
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

        if ($isUpdateAction && !$this->aclManager->checkScope($this->user, $entityType, Table::ACTION_EDIT)) {
            throw new Forbidden("Edit is forbidden for '$entityType'.");
        }
    }

    /**
     * @param string[] $readForbiddenAttributeList
     * @throws Forbidden
     */
    private function validateUpdateByAttribute(
        EntityDefs $entityDefs,
        string $entityType,
        string $attribute,
        array $readForbiddenAttributeList,
    ): void {
        if (
            preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $attribute) !== 1 ||
            !$entityDefs->hasAttribute($attribute)
        ) {
            throw new Forbidden("Update-by attribute is not allowed.");
        }

        $attributeDefs = $entityDefs->getAttribute($attribute);

        $isQueryable =
            !$attributeDefs->isNotStorable() ||
            $attributeDefs->getType() === AttributeType::FOREIGN ||
            $attributeDefs->getParam('where') !== null;

        if (!$isQueryable) {
            throw new Forbidden("Update-by attribute '$attribute' is not queryable.");
        }

        if (in_array($attribute, $readForbiddenAttributeList, true)) {
            throw new Forbidden("No read access to update-by attribute '$attribute'.");
        }

        if ($attributeDefs->getType() === AttributeType::FOREIGN) {
            $relation = $attributeDefs->getParam(AttributeParam::RELATION);
            $foreign = $attributeDefs->getParam(AttributeParam::FOREIGN);

            if (!is_string($relation) || $relation === '' || !$entityDefs->hasRelation($relation)) {
                throw new Forbidden("Invalid foreign update-by attribute '$attribute'.");
            }

            $relationDefs = $entityDefs->getRelation($relation);

            if (!$relationDefs->hasForeignEntityType()) {
                throw new Forbidden("Invalid foreign update-by relation '$relation'.");
            }

            $foreignEntityType = $relationDefs->getForeignEntityType();
            $defs = $this->entityManager->getDefs();

            if (!$defs->hasEntity($foreignEntityType)) {
                throw new Forbidden("Invalid foreign update-by entity '$foreignEntityType'.");
            }

            if (
                !$this->aclManager->checkLink($this->user, $entityType, $relation, Table::ACTION_READ) ||
                !$this->aclManager->tryCheck($this->user, $foreignEntityType, Table::ACTION_READ)
            ) {
                throw new Forbidden("No read access to foreign update-by attribute '$attribute'.");
            }

            $foreignEntityDefs = $defs->getEntity($foreignEntityType);
            $foreignReadForbiddenList = $this->aclManager->getScopeForbiddenAttributeList(
                $this->user,
                $foreignEntityType,
                Table::ACTION_READ
            );

            $foreignAttrList = [];

            if (is_string($foreign) && $foreign !== '') {
                $foreignAttrList = [$foreign];
            } else if (is_array($foreign)) {
                foreach ($foreign as $part) {
                    if (is_string($part) && $foreignEntityDefs->hasAttribute($part)) {
                        $foreignAttrList[] = $part;
                    }
                }
            }

            if ($foreignAttrList === []) {
                throw new Forbidden("Invalid foreign update-by attribute '$attribute'.");
            }

            foreach ($foreignAttrList as $foreignAttr) {
                if (in_array($foreignAttr, $foreignReadForbiddenList, true)) {
                    throw new Forbidden("No read access to foreign update-by attribute '$attribute'.");
                }
            }
        }
    }

    /**
     * @param string[] $updateByAttributeList
     */
    private function checkUpdateByForeignEntityAccess(Entity $entity, array $updateByAttributeList): bool
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entity->getEntityType());

        foreach ($updateByAttributeList as $attribute) {
            $attributeDefs = $entityDefs->tryGetAttribute($attribute);

            if ($attributeDefs?->getType() !== AttributeType::FOREIGN) {
                continue;
            }

            $relation = $attributeDefs->getParam(AttributeParam::RELATION);

            if (!is_string($relation) || $relation === '' || !$entityDefs->hasRelation($relation)) {
                return false;
            }

            $relationDefs = $entityDefs->getRelation($relation);

            if (!$relationDefs->hasForeignEntityType()) {
                return false;
            }

            $foreignEntityType = $relationDefs->getForeignEntityType();
            $keyAttribute = $relationDefs->hasKey() ? $relationDefs->getKey() : $relation . 'Id';
            $foreignId = $entity->get($keyAttribute);

            if (!is_string($foreignId) || $foreignId === '') {
                return false;
            }

            $foreignEntity = $this->entityManager->getEntityById($foreignEntityType, $foreignId);

            if (!$foreignEntity || !$this->aclManager->tryCheck($this->user, $foreignEntity, Table::ACTION_READ)) {
                return false;
            }
        }

        return true;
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
        $forbiddenAttributeList = $this->getEditForbiddenAttributeList();

        $output = (object) [];

        foreach (get_object_vars($values) as $attribute => $value) {
            if (
                $attribute === Attribute::ID ||
                in_array($attribute, $forbiddenAttributeList, true)
            ) {
                continue;
            }

            $output->$attribute = $value;
        }

        return $output;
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
