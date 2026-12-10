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

use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\Job\JobSchedulerFactory;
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
use Espo\ORM\Query\UpdateBuilder;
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
    private const string DEFAULT_DELIMITER = ',';
    private const string DEFAULT_TEXT_QUALIFIER = '"';
    private const string DEFAULT_ACTION = Params::ACTION_CREATE;
    private const string DEFAULT_DECIMAL_MARK = '.';
    private const string DEFAULT_DATE_FORMAT = 'YYYY-MM-DD';
    private const string DEFAULT_TIME_FORMAT = 'HH:mm';
    private const int CHUNK_SIZE = 100;
    private const int FOREIGN_CACHE_MAX_SIZE = 10000;

    public const string FILE_ROLE = 'Import File';

    /** @var string[] */
    private array $attributeList = [];
    private Params $params;

    private ?string $id = null;
    private ?string $attachmentId = null;
    private ?string $entityType = null;

    /** @var array<string, array<string, ?string>> */
    private array $foreignIdCache = [];
    private int $foreignIdCacheSize = 0;
    /** @var array<string, array<string, ?string>> */
    private array $chunkForeignIdCache = [];
    private int $chunkForeignIdCacheSize = 0;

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

    ) {
        $this->params = Params::create();
    }

    /**
     * Set a user. ACL restriction will be applied for that user.
     */
    public function setUser(User $user): self
    {
        $this->user = $user;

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
        $enclosure = $params->getTextQualifier() ?? self::DEFAULT_TEXT_QUALIFIER;

        $this->applyAcl($attributeList);

        assert(is_string($this->entityType));
        assert(is_string($this->attachmentId));

        $attachment = $this->getAttachment();

        $contents = $this->fileStorageManager->getContents($attachment);

        if (!$contents) {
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

            $import->set('status', ImportEntity::STATUS_IN_PROCESS);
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

        $this->entityManager->saveEntity($import);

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
            $hasComplexDefaultValues = $hasDefaultValues && self::hasComplexProperty($filteredDefaultValues);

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

            $candidateAttributeList = array_values(array_unique([
                ...$attributeList,
                ...array_keys(get_object_vars($filteredDefaultValues)),
            ]));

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

            $contents = str_replace(["\r\n", "\r"], "\n", $contents);
            $contentsLength = strlen($contents);
            $offset = 0;

            $errorIndex = $params->headerRow() ? 1 : 0;

            /** @var list<array{int, string[]}> $chunk */
            $chunk = [];

            $flushChunk = function (array $chunkRows) use (
                $attributeList,
                $import,
                $filteredDefaultValues,
                $hasDefaultValues,
                $hasComplexDefaultValues,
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
                            $hasComplexDefaultValues,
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
                                    hasComplexDefaultValues: $hasComplexDefaultValues,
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
                $row = $this->readCsvRow($contents, $contentsLength, $offset, $delimiter, $enclosure)
            ) {
                $i++;

                if ($i == 0 && $params->headerRow()) {
                    continue;
                }

                if (count($row) == 1 && empty($row[0]) && count($attributeList) > 1) {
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
        bool $hasComplexDefaultValues,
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

        if (empty($attributeList)) {
            return null;
        }

        $updateByAttributeList = [];
        $whereClause = [];

        if (in_array($action, [Params::ACTION_CREATE_AND_UPDATE, Params::ACTION_UPDATE])) {
            $updateBy = $params->getUpdateBy();

            if (count($updateBy)) {
                foreach ($updateBy as $i) {
                    if (array_key_exists($i, $attributeList)) {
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

        try {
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
                    $hasComplexDefaultValues,
                    $defaultCurrency,
                    $currencyFieldList,
                    $recordService,
                    $foreignNameAttributeList,
                    $foreignRelateAttributeList,
                    $hasDeletedAttribute,
                    $hasEmailAddressField,
                    $hasPhoneNumberField,
                ): array {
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

                    if ($hasDefaultValues) {
                        $entity->setMultiple(
                            $hasComplexDefaultValues ?
                                ObjectUtil::clone($filteredDefaultValues) :
                                $filteredDefaultValues
                        );
                    }

                    $failureList = [];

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

                    $validationFailureList = array_merge(
                        $failureList,
                        $this->fieldValidationManager->processAll($entity)
                    );

                    if ($validationFailureList !== []) {
                        return [
                            'errorType' => ImportError::TYPE_VALIDATION,
                            'failureList' => $validationFailureList,
                        ];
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

                    $this->entityManager->saveEntity($entity, [
                        SaveOption::NO_STREAM => true,
                        SaveOption::NO_NOTIFICATIONS => true,
                        SaveOption::IMPORT => true,
                        SaveOption::SILENT => $params->isSilentMode(),
                    ]);

                    return [
                        'id' => $entity->getId(),
                        'isNew' => $isNew,
                        'isDuplicate' => $isDuplicate,
                    ];
                }
            );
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

    private static function hasComplexProperty(stdClass $values): bool
    {
        foreach (get_object_vars($values) as $value) {
            if (is_object($value) || is_array($value)) {
                return true;
            }
        }

        return false;
    }

    private function processForeignAttribute(CoreEntity $entity, string $attribute): void
    {
        $value = $entity->get($attribute);

        if ($value === null) {
            return;
        }

        $foreignAttribute = $entity->getAttributeParam($attribute, AttributeParam::FOREIGN);
        $relation = $entity->getAttributeParam($attribute, AttributeParam::RELATION);

        if (!$relation) {
            return;
        }

        $idAttribute = $relation . 'Id';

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

        $useCache =
            $this->params->isSilentMode() &&
            $foreignEntityType !== $this->entityType &&
            is_string($foreignAttribute) &&
            is_string($value);

        $bucketKey = $useCache ? $foreignEntityType . "\0" . $foreignAttribute : '';
        $valueKey = $useCache ? "\0" . $value : '';

        if ($useCache) {
            if (
                isset($this->chunkForeignIdCache[$bucketKey]) &&
                array_key_exists($valueKey, $this->chunkForeignIdCache[$bucketKey])
            ) {
                $cachedId = $this->chunkForeignIdCache[$bucketKey][$valueKey];

                if ($cachedId !== null) {
                    $entity->set($idAttribute, $cachedId);
                }

                return;
            }

            if (
                isset($this->foreignIdCache[$bucketKey]) &&
                array_key_exists($valueKey, $this->foreignIdCache[$bucketKey])
            ) {
                $cachedId = $this->foreignIdCache[$bucketKey][$valueKey];

                if ($cachedId !== null) {
                    $entity->set($idAttribute, $cachedId);
                }

                return;
            }
        }

        $where = [$foreignAttribute => $value];

        if (
            $foreignAttribute === 'name' &&
            $this->getFieldType($foreignEntityType, $foreignAttribute) === FieldType::PERSON_NAME
        ) {
            $where = $this->parsePersonName($value, $this->params->getPersonNameFormat() ?? '');
        }

        $found = $this->entityManager
            ->getRDBRepository($foreignEntityType)
            ->select([Attribute::ID, $foreignAttribute])
            ->where($where)
            ->findOne();

        $foundId = $found?->getId();

        if (
            $useCache &&
            ($this->foreignIdCacheSize + $this->chunkForeignIdCacheSize) < self::FOREIGN_CACHE_MAX_SIZE
        ) {
            $this->chunkForeignIdCache[$bucketKey][$valueKey] = $foundId;
            $this->chunkForeignIdCacheSize++;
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
        if ($entity->getAttributeType($attribute) === $entity::VARCHAR) {
            $maxLength = $entity->getAttributeParam($attribute, AttributeParam::LEN);

            if ($maxLength && mb_strlen($value) > $maxLength) {
                $value = substr($value, 0, $maxLength);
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
     * @return string[]
     */
    private function readCsvRow(
        string $string,
        int $length,
        int &$offset,
        string $separator = ';',
        string $enclosure = '"',
    ): array {
        /** @var array<int, string> $o */
        $o = [];

        $esc = false;
        $escEsc = false;
        $num = 0;

        $useFastPath = strlen($separator) === 1 && strlen($enclosure) === 1;
        $stopChars = $useFastPath ? ("\n" . $separator . $enclosure) : '';

        while ($offset < $length) {
            if ($useFastPath) {
                $span = strcspn($string, $esc ? $enclosure : $stopChars, $offset, $length - $offset);

                if ($span > 0) {
                    if (!array_key_exists($num, $o)) {
                        $o[$num] = '';
                    }

                    if ($escEsc) {
                        $o[$num] .= $enclosure;

                        $escEsc = false;
                    }

                    $o[$num] .= substr($string, $offset, $span);
                    $offset += $span;

                    continue;
                }
            }

            $s = $string[$offset];

            if ($s === "\n") {
                if ($esc) {
                    $o[$num] = ($o[$num] ?? '') . $s;
                } else {
                    $offset++;

                    break;
                }
            } else if ($s === $separator) {
                if ($esc) {
                    $o[$num] = ($o[$num] ?? '') . $s;
                } else {
                    $num++;

                    $escEsc = false;
                }
            } else if ($s === $enclosure) {
                if ($escEsc) {
                    $o[$num] = ($o[$num] ?? '') . $enclosure;
                }

                if ($esc) {
                    $esc = false;

                    $escEsc = true;
                } else {
                    $esc = true;

                    $escEsc = false;
                }
            } else {
                if (!array_key_exists($num, $o)) {
                    $o[$num] = '';
                }

                if ($escEsc) {
                    $o[$num] .= $enclosure;

                    $escEsc = false;
                }

                $o[$num] .= $s;
            }

            $offset++;
        }

        if ($o === []) {
            return [];
        }

        $maxKey = max(array_keys($o));

        for ($i = 0; $i < $maxKey; $i++) {
            if (!array_key_exists($i, $o)) {
                $o[$i] = '';
            }
        }

        ksort($o);

        return $o;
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

        $personNameData = $this->parsePersonName($value, $params->getPersonNameFormat() ?? '');

        if (!$entity->get($firstNameAttribute) && isset($personNameData['firstName'])) {
            $personNameData['firstName'] = $this->prepareAttributeValue(
                $entity,
                $firstNameAttribute,
                $personNameData['firstName']
            );

            $entity->set($firstNameAttribute, $personNameData['firstName']);
        }

        if (!$entity->get($lastNameAttribute)) {
            $personNameData['lastName'] = $this->prepareAttributeValue(
                $entity,
                $lastNameAttribute,
                $personNameData['lastName']
            );

            $entity->set($lastNameAttribute, $personNameData['lastName']);
        }

        if (!$entity->get($middleNameAttribute) && isset($personNameData['middleName'])) {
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

        if (
            str_starts_with($attribute, 'emailAddress') && $attribute !== 'emailAddress' &&
            $entity->hasAttribute('emailAddress') &&
            $entity->hasAttribute('emailAddressData') &&
            is_numeric(substr($attribute, 12)) &&
            intval(substr($attribute, 12)) >= 2 &&
            intval(substr($attribute, 12)) <= 4 &&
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
        return $entity instanceof User &&
            $entity->getType() === User::TYPE_SUPER_ADMIN;
    }

    /**
     * @param string[] $attributeList
     * @throws Forbidden
     */
    private function applyAcl(array &$attributeList): void
    {
        $entityType = $this->entityType ?? throw new LogicException();

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        $forbiddenAttributeList =
            $this->aclManager->getScopeForbiddenAttributeList($this->user, $entityType, Table::ACTION_EDIT);

        foreach ($attributeList as $k => $attribute) {
            if (!in_array($attribute, $forbiddenAttributeList)) {
                continue;
            }

            $attributeDefs = $entityDefs->tryGetAttribute($attribute);

            if (
                $attributeDefs?->getType() === AttributeType::FOREIGN &&
                $entityDefs->tryGetField($attribute)?->getParam('relateOnImport') &&
                $this->aclManager->checkField($this->user, $entityType, $attribute)
            ) {
                continue;
            }

            unset($attributeList[$k]);
        }

        if ($entityType === User::ENTITY_TYPE) {
            $this->unsetUserAttributeList($attributeList);
        }

        if (!$this->systemRestriction->checkEntityTypeWrite($entityType)) {
            throw new Forbidden("Import is restricted for '$entityType'.");
        }

        if (!$this->aclManager->checkScope($this->user, $entityType, Table::ACTION_CREATE)) {
            throw new Forbidden("Create is forbidden for '$entityType'.");
        }
    }

    private function prepareDelimiter(Params $params): string
    {
        return str_replace('\t', "\t", $params->getDelimiter() ?? self::DEFAULT_DELIMITER);
    }

    /**
     * @param string[] $attributeList
     */
    private function unsetUserAttributeList(array &$attributeList): void
    {
        $restrictedAttributes = [
            User::FIELD_PASSWORD,
        ];

        foreach ($restrictedAttributes as $attribute) {
            unset($attributeList[$attribute]);
        }
    }

    private function filterValuesMap(stdClass $values): stdClass
    {
        $forbiddenAttributeList = $this->getEditForbiddenAttributeList();

        $output = (object) [];

        foreach (get_object_vars($values) as $attribute => $value) {
            if (in_array($attribute, $forbiddenAttributeList)) {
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

        return $this->aclManager->getScopeForbiddenAttributeList($this->user, $entityType, Table::ACTION_EDIT);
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
