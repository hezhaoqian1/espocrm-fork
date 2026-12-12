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
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\ObjectUtil;
use Espo\Entities\EmailAddress;
use Espo\Entities\PhoneNumber;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Query\DeleteBuilder;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Entities\User;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportEntity as ImportEntityEntity;

use stdClass;
use DateTime;
use DateTimeZone;
use Exception;
use LogicException;
use PDOException;
use ReflectionMethod;


class Import
{
    private const string DEFAULT_ACTION = Params::ACTION_CREATE;
    private const string DEFAULT_DECIMAL_MARK = '.';
    private const string DEFAULT_DATE_FORMAT = 'YYYY-MM-DD';
    private const string DEFAULT_TIME_FORMAT = 'HH:mm';
    private const int CHUNK_SIZE = 100;
    private const int FOREIGN_CACHE_MAX_SIZE = 10000;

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
    /** @var array<string, AssignmentChecker<Entity>> */
    private array $customAssignmentCheckerCache = [];

    /** @var array<string, array<string, string>> */
    private array $foreignIdCache = [];
    private int $foreignIdCacheSize = 0;
    /** @var array<string, array<string, string>> */
    private array $chunkForeignIdCache = [];
    private int $chunkForeignIdCacheSize = 0;
    /** @var array<string, array<string, string>> */
    private array $rowForeignIdCache = [];
    private bool $stagingRowForeignIdCache = false;
    /** @var array<string, bool> */
    private array $defaultDeleteFromDbCache = [];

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
        $this->foreignIdCache = [];
        $this->foreignIdCacheSize = 0;
        $this->chunkForeignIdCache = [];
        $this->chunkForeignIdCacheSize = 0;
        $this->rowForeignIdCache = [];
        $this->stagingRowForeignIdCache = false;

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

        $countCreated = 0;
        $countUpdated = 0;
        $countDuplicate = 0;
        $countError = 0;

        $this->foreignIdCache = [];
        $this->foreignIdCacheSize = 0;
        $this->chunkForeignIdCache = [];
        $this->chunkForeignIdCacheSize = 0;

        try {
            $filteredDefaultValues = $this->filterValuesMap($params->getDefaultValues());
            $hasDefaultValues = get_object_vars($filteredDefaultValues) !== [];

            $defaultCurrency = $params->getCurrency() ?? $this->currencyConfig->getDefaultCurrency();

            $currencyFieldList = [];
            /** @var array<string, array<string, mixed>> $fieldsDefs */
            $fieldsDefs = $this->metadata->get(['entityDefs', $this->entityType, 'fields']) ?? [];

            foreach ($fieldsDefs as $field => $defs) {
                if (($defs['type'] ?? null) === FieldType::CURRENCY) {
                    $currencyFieldList[] = $field;
                }
            }

            $recordService = $this->recordServiceContainer->get($this->entityType);

            $entityDefs = $this->entityManager->getDefs()->getEntity($this->entityType);

            $foreignNameAttributeList = [];
            $foreignRelateAttributeList = [];

            $candidateAttributeList = array_values(array_unique(array_filter(
                [
                    ...$attributeList,
                    ...array_keys(get_object_vars($filteredDefaultValues)),
                ],
                static fn (string $it): bool => $it !== '',
            )));

            foreach ($candidateAttributeList as $attribute) {
                $attributeDefs = $entityDefs->tryGetAttribute($attribute);

                if (!$attributeDefs || $attributeDefs->getType() !== Entity::FOREIGN) {
                    continue;
                }

                if ($attributeDefs->getParam(AttributeParam::FOREIGN) === Field::NAME) {
                    $foreignNameAttributeList[] = $attribute;
                } else if (
                    $entityDefs->tryGetField($attribute)?->getParam('relateOnImport') ||
                    (bool) ($fieldsDefs[$attribute]['relateOnImport'] ?? false)
                ) {
                    $foreignRelateAttributeList[] = $attribute;
                }
            }

            $hasDeletedAttribute = $entityDefs->hasAttribute(Attribute::DELETED);

            $hasEmailAddressField =
                (
                    $entityDefs->hasField('emailAddress') &&
                    $entityDefs->getField('emailAddress')->getType() === FieldType::EMAIL
                ) ||
                ($fieldsDefs['emailAddress']['type'] ?? null) === FieldType::EMAIL;

            $hasPhoneNumberField =
                (
                    $entityDefs->hasField('phoneNumber') &&
                    $entityDefs->getField('phoneNumber')->getType() === FieldType::PHONE
                ) ||
                ($fieldsDefs['phoneNumber']['type'] ?? null) === FieldType::PHONE;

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

            /** @var list<array{int, string[]}> $chunk */
            $chunk = [];

            $flushChunk = function (array $chunkRows) use (
                $attributeList,
                $import,
                $filteredDefaultValues,
                $hasDefaultValues,
                $defaultCurrency,
                $currencyFieldList,
                $recordService,
                $foreignNameAttributeList,
                $foreignRelateAttributeList,
                $hasDeletedAttribute,
                $hasEmailAddressField,
                $hasPhoneNumberField,
                &$errorIndex,
                &$countCreated,
                &$countUpdated,
                &$countDuplicate,
                &$countError,
            ): void {
                $this->chunkForeignIdCache = [];
                $this->chunkForeignIdCacheSize = 0;

                try {
                    /**
                     * @var array{
                     *   created: int,
                     *   updated: int,
                     *   duplicate: int,
                     *   error: int,
                     *   errorIndex: int,
                     *   lastIndex: ?int,
                     * } $summary
                     */
                    $summary = $this->entityManager->getTransactionManager()->run(
                        function () use (
                            $chunkRows,
                            $attributeList,
                            $import,
                            $filteredDefaultValues,
                            $hasDefaultValues,
                            $defaultCurrency,
                            $currencyFieldList,
                            $recordService,
                            $foreignNameAttributeList,
                            $foreignRelateAttributeList,
                            $hasDeletedAttribute,
                            $hasEmailAddressField,
                            $hasPhoneNumberField,
                            $errorIndex,
                        ): array {
                            $this->chunkForeignIdCache = [];
                            $this->chunkForeignIdCacheSize = 0;

                            $chunkCreated = 0;
                            $chunkUpdated = 0;
                            $chunkDuplicate = 0;
                            $chunkError = 0;
                            $chunkErrorIndex = $errorIndex;
                            $chunkLastIndex = null;

                            /** @var EntityCollection<Entity> $importEntityCollection */
                            $importEntityCollection = new EntityCollection([], ImportEntityEntity::ENTITY_TYPE);

                            foreach ($chunkRows as [$rowIndex, $rowData]) {
                                $rowResult = $this->importRow(
                                    attributeList: $attributeList,
                                    row: $rowData,
                                    index: $rowIndex,
                                    import: $import,
                                    errorIndex: $chunkErrorIndex,
                                    filteredDefaultValues: $filteredDefaultValues,
                                    hasDefaultValues: $hasDefaultValues,
                                    defaultCurrency: $defaultCurrency,
                                    currencyFieldList: $currencyFieldList,
                                    recordService: $recordService,
                                    foreignNameAttributeList: $foreignNameAttributeList,
                                    foreignRelateAttributeList: $foreignRelateAttributeList,
                                    hasDeletedAttribute: $hasDeletedAttribute,
                                    hasEmailAddressField: $hasEmailAddressField,
                                    hasPhoneNumberField: $hasPhoneNumberField,
                                );

                                if (!$rowResult) {
                                    continue;
                                }

                                $chunkLastIndex = $rowIndex;

                                if ($rowResult['isError'] ?? false) {
                                    $chunkError++;

                                    continue;
                                }

                                $entityId = $rowResult['id'] ?? null;

                                if (!$entityId) {
                                    throw new LogicException();
                                }

                                $isImported = $rowResult['isImported'] ?? false;
                                $isUpdated = $rowResult['isUpdated'] ?? false;
                                $isDuplicate = $rowResult['isDuplicate'] ?? false;

                                if ($isImported) {
                                    $chunkCreated++;
                                }

                                if ($isUpdated) {
                                    $chunkUpdated++;
                                }

                                if ($isDuplicate) {
                                    $chunkDuplicate++;
                                }

                                $importEntity = $this->entityManager->getNewEntity(ImportEntityEntity::ENTITY_TYPE);
                                $importEntityData = [
                                    'entityType' => $this->entityType,
                                    'entityId' => $entityId,
                                    'importId' => $import->getId(),
                                    'isImported' => $isImported,
                                    'isUpdated' => $isUpdated,
                                    'isDuplicate' => $isDuplicate,
                                ];

                                if ($importEntity->hasAttribute(Attribute::DELETED)) {
                                    $importEntityData[Attribute::DELETED] = false;
                                }

                                $importEntity->setMultiple($importEntityData);

                                $importEntityCollection[] = $importEntity;
                            }

                            if (count($importEntityCollection) > 0) {
                                $this->entityManager->getMapper()->massInsert($importEntityCollection);
                            }

                            if ($chunkLastIndex !== null) {
                                $updateQuery = UpdateBuilder::create()
                                    ->in(ImportEntity::ENTITY_TYPE)
                                    ->set(['lastIndex' => $chunkLastIndex])
                                    ->where([Attribute::ID => $import->getId()])
                                    ->build();

                                $this->entityManager->getQueryExecutor()->execute($updateQuery);
                            }

                            return [
                                'created' => $chunkCreated,
                                'updated' => $chunkUpdated,
                                'duplicate' => $chunkDuplicate,
                                'error' => $chunkError,
                                'errorIndex' => $chunkErrorIndex,
                                'lastIndex' => $chunkLastIndex,
                            ];
                        }
                    );

                    $this->mergeChunkForeignIdCache();
                } finally {
                    $this->chunkForeignIdCache = [];
                    $this->chunkForeignIdCacheSize = 0;
                }

                $countCreated += $summary['created'];
                $countUpdated += $summary['updated'];
                $countDuplicate += $summary['duplicate'];
                $countError += $summary['error'];
                $errorIndex = $summary['errorIndex'];

                if ($summary['lastIndex'] !== null) {
                    $import->set('lastIndex', $summary['lastIndex']);
                    $import->setFetched('lastIndex', $summary['lastIndex']);
                }
            };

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

                $chunk[] = [$i, $row];

                if (count($chunk) >= self::CHUNK_SIZE) {
                    $flushChunk($chunk);
                    $chunk = [];
                }
            }

            if ($chunk !== []) {
                $flushChunk($chunk);
            }
        } catch (Exception $e) {
            $this->log->error('Import: ' . $e->getMessage());

            $import->set('status', ImportEntity::STATUS_FAILED);

            $isFailed = true;
        } finally {
            $this->foreignIdCache = [];
            $this->foreignIdCacheSize = 0;
            $this->chunkForeignIdCache = [];
            $this->chunkForeignIdCacheSize = 0;
        }

        if (!$isFailed) {
            $import->set('status', ImportEntity::STATUS_COMPLETE);
        }

        $this->entityManager->saveEntity($import);

        return Result::create()
            ->withId($import->getId())
            ->withCountCreated($countCreated)
            ->withCountUpdated($countUpdated)
            ->withCountDuplicate($countDuplicate)
            ->withCountError($countError);
    }

    /**
     * @param string[] $attributeList
     * @param string[] $row
     * @param string[] $currencyFieldList
     * @param RecordService<Entity> $recordService
     * @param string[] $foreignNameAttributeList
     * @param string[] $foreignRelateAttributeList
     * @throws Error
     * @throws DeadlockException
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
        int &$errorIndex,
        stdClass $filteredDefaultValues,
        bool $hasDefaultValues,
        string $defaultCurrency,
        array $currencyFieldList,
        RecordService $recordService,
        array $foreignNameAttributeList,
        array $foreignRelateAttributeList,
        bool $hasDeletedAttribute,
        bool $hasEmailAddressField,
        bool $hasPhoneNumberField,
    ): ?array {

        assert(is_string($this->entityType));

        $params = $this->params;

        $action = $params->getAction() ?? self::DEFAULT_ACTION;

        if (array_filter($attributeList, fn (string $it): bool => $it !== '') === []) {
            return null;
        }

        $updateByAttributeList = [];
        $whereClause = [];

        if (in_array($action, [Params::ACTION_CREATE_AND_UPDATE, Params::ACTION_UPDATE])) {
            $updateBy = $params->getUpdateBy();

            if (count($updateBy)) {
                foreach ($updateBy as $i) {
                    if (
                        array_key_exists($i, $attributeList) &&
                        $attributeList[$i] !== '' &&
                        array_key_exists($i, $row)
                    ) {
                        $updateByAttributeList[] = $attributeList[$i];

                        $whereClause[$attributeList[$i]] = $row[$i];
                    }
                }
            }
        }

        if (
            (
                $action === Params::ACTION_CREATE_AND_UPDATE ||
                $action === Params::ACTION_UPDATE
            ) &&
            !count($updateByAttributeList)
        ) {
            return null;
        }

        // Values are not supposed to be sanitized with the field Sanitizer.
        $valueMap = $this->prepareRowValueMap($attributeList, $row);

        $entityType = $this->entityType;

        /** @var array<string, array<string, string>> $stagedRowForeignIdCache */
        $stagedRowForeignIdCache = [];

        try {
            $this->stagingRowForeignIdCache = true;
            $this->rowForeignIdCache = [];

            /**
             * @var array{
             *   unsupportedEntity?: bool,
             *   errorType?: ImportError::TYPE_*,
             *   failureList?: Failure[],
             *   id?: string,
             *   isNew?: bool,
             *   isDuplicate?: bool,
             * } $rowOutcome
             */
            $rowOutcome = $this->entityManager->getTransactionManager()->run(
                function () use (
                    $entityType,
                    $action,
                    $whereClause,
                    $updateByAttributeList,
                    $attributeList,
                    $row,
                    $valueMap,
                    $params,
                    $filteredDefaultValues,
                    $hasDefaultValues,
                    $defaultCurrency,
                    $currencyFieldList,
                    $recordService,
                    $foreignNameAttributeList,
                    $foreignRelateAttributeList,
                    $hasDeletedAttribute,
                    $hasEmailAddressField,
                    $hasPhoneNumberField,
                ): array {
                    $this->rowForeignIdCache = [];

                    if (
                        $action === Params::ACTION_CREATE_AND_UPDATE ||
                        $action === Params::ACTION_UPDATE
                    ) {
                        $entity = $this->entityManager
                            ->getRDBRepository($entityType)
                            ->where($whereClause)
                            ->findOne();

                        if (
                            $entity &&
                            !$this->aclManager->checkEntityEdit($this->user, $entity)
                        ) {
                            return ['errorType' => ImportError::TYPE_NO_ACCESS];
                        }

                        if (!$entity && $action === Params::ACTION_UPDATE) {
                            return ['errorType' => ImportError::TYPE_NOT_FOUND];
                        }

                        if (!$entity) {
                            $entity = $this->entityManager->getNewEntity($entityType);

                            if (array_key_exists(Attribute::ID, $whereClause)) {
                                $entity->set(Attribute::ID, $whereClause[Attribute::ID]);
                            }
                        }
                    } else {
                        $entity = $this->entityManager->getNewEntity($entityType);
                    }

                    if (!$entity instanceof CoreEntity) {
                        return ['unsupportedEntity' => true];
                    }

                    $isNew = $entity->isNew();

                    $failureList = [];

                    $defaultValues = $hasDefaultValues ?
                        ObjectUtil::clone($filteredDefaultValues) :
                        (object) [];

                    if (!$isNew) {
                        $this->loadUpdatedLinkMultipleFields($entity, $attributeList, $defaultValues);
                    }

                    if ($hasDefaultValues) {
                        $this->sanitizeDefaultValues($entity, $defaultValues, $failureList);
                        $entity->setMultiple($defaultValues);
                    }

                    foreach ($attributeList as $i => $attribute) {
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

                    if ($this->isAdditionalAccessDenied($entity)) {
                        return ['errorType' => ImportError::TYPE_NO_ACCESS];
                    }

                    foreach ($currencyFieldList as $field) {
                        if ($entity->has($field) && !$entity->get($field . 'Currency')) {
                            $entity->set($field . 'Currency', $defaultCurrency);
                        }
                    }

                    foreach ($foreignNameAttributeList as $attribute) {
                        $this->processForeignAttribute($entity, $attribute);
                    }

                    foreach ($foreignRelateAttributeList as $attribute) {
                        $this->processForeignAttribute($entity, $attribute);
                    }

                    $this->syncLinkMultipleIdsFromColumns($entity);

                    if ($isNew) {
                        $this->populateDefaultAssignment($entity);
                    }

                    $validationFailureList = array_merge(
                        $failureList,
                        $this->getUserFieldValidationManager()->processAll($entity)
                    );

                    if ($validationFailureList !== []) {
                        return [
                            'errorType' => ImportError::TYPE_VALIDATION,
                            'failureList' => $validationFailureList,
                        ];
                    }

                    if ($isNew && !$this->aclManager->tryCheck($this->user, $entity, Table::ACTION_CREATE)) {
                        return ['errorType' => ImportError::TYPE_NO_ACCESS];
                    }

                    if (!$this->checkAssignment($entity)) {
                        return ['errorType' => ImportError::TYPE_NO_ACCESS];
                    }

                    try {
                        $this->getLinkCheck()->processFields($entity);
                        $this->checkNonRelationLinkFields($entity);
                    } catch (Forbidden) {
                        return ['errorType' => ImportError::TYPE_NO_ACCESS];
                    }

                    $isDuplicate = false;

                    if ($isNew && !$params->skipDuplicateChecking()) {
                        $isDuplicate = $recordService->checkIsDuplicate($entity);
                    }

                    if ($isNew && $hasDeletedAttribute && $entity->hasId()) {
                        $this->deleteSoftDeletedRecord(
                            $entity->getEntityType(),
                            $entity->getId(),
                            $hasEmailAddressField,
                            $hasPhoneNumberField,
                        );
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

                    return [
                        'id' => $entity->getId(),
                        'isNew' => $isNew,
                        'isDuplicate' => $isDuplicate,
                    ];
                }
            );

            $stagedRowForeignIdCache = $this->rowForeignIdCache;
        } catch (DeadlockException $e) {
            throw $e;
        } catch (Exception $e) {
            if ($this->isTransactionFatalException($e)) {
                throw $e;
            }

            $errorType = null;

            if ($e instanceof PDOException) {
                $code = (string) $e->getCode();

                if ((int) $code === 23000 || (strlen($code) === 5 && str_starts_with($code, '23'))) {
                    $errorType = ImportError::TYPE_INTEGRITY_CONSTRAINT_VIOLATION;
                }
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
        } finally {
            $this->rowForeignIdCache = [];
            $this->stagingRowForeignIdCache = false;
        }

        if ($rowOutcome['unsupportedEntity'] ?? false) {
            throw new Error("Only `Espo\Core\ORM\Entity` supported.");
        }

        if (isset($rowOutcome['errorType'])) {
            $this->createError(
                type: $rowOutcome['errorType'],
                index: $index,
                row: $row,
                import: $import,
                errorIndex: $errorIndex,
                failureList: $rowOutcome['failureList'] ?? [],
            );

            return ['isError' => true];
        }

        if ($stagedRowForeignIdCache !== []) {
            $this->mergeRowForeignIdCacheIntoChunk($stagedRowForeignIdCache);
        }

        $result = [
            'id' => $rowOutcome['id'] ?? '',
        ];

        if ($rowOutcome['isNew'] ?? false) {
            $result['isImported'] = true;

            if ($rowOutcome['isDuplicate'] ?? false) {
                $result['isDuplicate'] = true;
            }
        } else {
            $result['isUpdated'] = true;
        }

        return $result;
    }

    private function isTransactionFatalException(Exception $e): bool
    {
        if (!$e instanceof PDOException) {
            return false;
        }

        $sqlState = isset($e->errorInfo[0]) ? (string) $e->errorInfo[0] : (string) $e->getCode();
        $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : null;

        if (
            $sqlState === '40001' ||
            $sqlState === '40P01' ||
            $sqlState === '25P02' ||
            str_starts_with($sqlState, '25') ||
            str_starts_with($sqlState, '08') ||
            str_starts_with($sqlState, '57')
        ) {
            return true;
        }

        if (
            $driverCode !== null &&
            in_array($driverCode, [1020, 1205, 1213, 1305, 2006, 2013], true)
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param array<string, array<string, string>> $stagedRowForeignIdCache
     */
    private function mergeRowForeignIdCacheIntoChunk(array $stagedRowForeignIdCache): void
    {
        foreach ($stagedRowForeignIdCache as $bucketKey => $entries) {
            foreach ($entries as $valueKey => $cachedId) {
                if (
                    isset($this->chunkForeignIdCache[$bucketKey]) &&
                    array_key_exists($valueKey, $this->chunkForeignIdCache[$bucketKey])
                ) {
                    $this->chunkForeignIdCache[$bucketKey][$valueKey] = $cachedId;

                    continue;
                }

                if (($this->foreignIdCacheSize + $this->chunkForeignIdCacheSize) >= self::FOREIGN_CACHE_MAX_SIZE) {
                    return;
                }

                $this->chunkForeignIdCache[$bucketKey][$valueKey] = $cachedId;
                $this->chunkForeignIdCacheSize++;
            }
        }
    }

    private function mergeChunkForeignIdCache(): void
    {
        foreach ($this->chunkForeignIdCache as $bucketKey => $entries) {
            foreach ($entries as $valueKey => $cachedId) {
                if (
                    isset($this->foreignIdCache[$bucketKey]) &&
                    array_key_exists($valueKey, $this->foreignIdCache[$bucketKey])
                ) {
                    $this->foreignIdCache[$bucketKey][$valueKey] = $cachedId;

                    continue;
                }

                if ($this->foreignIdCacheSize >= self::FOREIGN_CACHE_MAX_SIZE) {
                    return;
                }

                $this->foreignIdCache[$bucketKey][$valueKey] = $cachedId;
                $this->foreignIdCacheSize++;
            }
        }
    }

    private function deleteSoftDeletedRecord(
        string $entityType,
        string $id,
        bool $hasEmailAddressField,
        bool $hasPhoneNumberField,
    ): void {
        $repository = $this->entityManager->getRDBRepository($entityType);
        $repoClass = $repository::class;

        if (!array_key_exists($repoClass, $this->defaultDeleteFromDbCache)) {
            $this->defaultDeleteFromDbCache[$repoClass] = $this->usesDefaultDeleteFromDb($repository);
        }

        if (!$this->defaultDeleteFromDbCache[$repoClass]) {
            $softDeletedExists = false;

            if ($hasEmailAddressField || $hasPhoneNumberField) {
                $softDeletedExists = $repository
                    ->clone(
                        OrmSelectBuilder::create()
                            ->from($entityType)
                            ->select([Attribute::ID])
                            ->where([
                                Attribute::ID => $id,
                                Attribute::DELETED => true,
                            ])
                            ->withDeleted()
                            ->build()
                    )
                    ->findOne() !== null;
            }

            $repository->deleteFromDb($id, true);

            if (!$softDeletedExists) {
                return;
            }
        } else {
            // A trade-off. Users with access to the Import scope are considered privileged.
            $deleteQuery = DeleteBuilder::create()
                ->from($entityType)
                ->where([
                    Attribute::ID => $id,
                    Attribute::DELETED => true,
                ])
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($deleteQuery);

            if ($sth->rowCount() <= 0) {
                return;
            }
        }

        if ($hasEmailAddressField) {
            $deleteEmailQuery = DeleteBuilder::create()
                ->from(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
                ->where([
                    'entityId' => $id,
                    'entityType' => $entityType,
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($deleteEmailQuery);
        }

        if ($hasPhoneNumberField) {
            $deletePhoneQuery = DeleteBuilder::create()
                ->from(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
                ->where([
                    'entityId' => $id,
                    'entityType' => $entityType,
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($deletePhoneQuery);
        }
    }

    /**
     * @param RDBRepository<Entity> $repository
     */
    private function usesDefaultDeleteFromDb(RDBRepository $repository): bool
    {
        $deleteFromDbMethod = new ReflectionMethod($repository, 'deleteFromDb');
        $getMapperMethod = new ReflectionMethod($repository, 'getMapper');

        return $deleteFromDbMethod->getDeclaringClass()->getName() === RDBRepository::class &&
            $getMapperMethod->getDeclaringClass()->getName() === RDBRepository::class;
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

        $useCache =
            $this->params->isSilentMode() &&
            $foreignEntityType !== $this->entityType &&
            is_string($value);

        $bucketKey = $useCache ? $foreignEntityType . "\0" . $foreignAttribute : '';
        $valueKey = $useCache ? "\0" . $value : '';

        if ($useCache) {
            if (
                $this->stagingRowForeignIdCache &&
                isset($this->rowForeignIdCache[$bucketKey][$valueKey])
            ) {
                $entity->set($idAttribute, $this->rowForeignIdCache[$bucketKey][$valueKey]);

                return;
            }

            if (isset($this->chunkForeignIdCache[$bucketKey][$valueKey])) {
                $entity->set($idAttribute, $this->chunkForeignIdCache[$bucketKey][$valueKey]);

                return;
            }

            if (isset($this->foreignIdCache[$bucketKey][$valueKey])) {
                $entity->set($idAttribute, $this->foreignIdCache[$bucketKey][$valueKey]);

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

        $foundId = null;

        if ($found) {
            $fullFound = $this->entityManager->getEntityById($foreignEntityType, $found->getId());

            if ($fullFound && $this->aclManager->tryCheck($this->user, $fullFound, Table::ACTION_READ)) {
                $foundId = $found->getId();
            }
        }

        // Only cache positive resolutions (SaveOption::SILENT does not disable beforeSave/afterSave hooks,
        // which may create missing foreign records on earlier rows).
        if ($useCache && $foundId !== null) {
            if ($this->stagingRowForeignIdCache) {
                $this->rowForeignIdCache[$bucketKey][$valueKey] = $foundId;
            } elseif (($this->foreignIdCacheSize + $this->chunkForeignIdCacheSize) < self::FOREIGN_CACHE_MAX_SIZE) {
                $this->chunkForeignIdCache[$bucketKey][$valueKey] = $foundId;
                $this->chunkForeignIdCacheSize++;
            }
        }

        if ($foundId !== null) {
            $entity->set($idAttribute, $foundId);
        }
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
            if ($action === Params::ACTION_CREATE && $value !== '') {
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

        /** @var non-empty-string $decimalMark */
        $decimalMark = $params->getDecimalMark() ?? self::DEFAULT_DECIMAL_MARK;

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

                return floatval($value);

            case Entity::INT:
                $replaceList = [
                    ' ',
                    $decimalMark === '.' ? ',' : '.',
                ];

                $value = str_replace($replaceList, '', $value);

                if (str_contains($value, $decimalMark) || !is_numeric($value)) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

                return intval($value);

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
        $a = explode($decimalMark, $value);

        $left = $a[0];
        $right = $a[1] ?? null;

        $replaceList = [
            ' ',
            $decimalMark === '.' ? ',' : '.',
        ];

        $left = str_replace($replaceList, '', $left);

        if (!is_numeric($left)) {
            return null;
        }

        if ($right !== null) {
            return $left . '.' . $right;
        }

        return $left;
    }

    private function getFieldType(string $entityType, string $field): ?string
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        $type = $entityDefs->tryGetField($field)?->getType();

        if ($type !== null) {
            return $type;
        }

        $attrFieldType = $entityDefs->tryGetAttribute($field)?->getParam('fieldType');

        if (is_string($attrFieldType)) {
            return $attrFieldType;
        }

        $metaType = $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'type']);

        return is_string($metaType) ? $metaType : null;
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

    private function isAdditionalAccessDenied(CoreEntity $entity): bool
    {
        if (
            $entity instanceof User &&
            (
                in_array($entity->getType(), [User::TYPE_SUPER_ADMIN, User::TYPE_SYSTEM], true) ||
                in_array($entity->getFetched(User::ATTR_TYPE), [User::TYPE_SUPER_ADMIN, User::TYPE_SYSTEM], true)
            )
        ) {
            return true;
        }

        try {
            $this->systemRestriction->assertUpdate($entity);
        } catch (Restricted) {
            return true;
        }

        return false;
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
