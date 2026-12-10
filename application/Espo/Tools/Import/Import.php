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
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\Exceptions\Restricted;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Defs\AttributeParam as CoreAttributeParam;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Entities\Attachment;
use Espo\Entities\ImportError;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Defs\Params\FieldParam;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Import\Jobs\RunIdle;
use Espo\Tools\User\UserUtil;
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
use Espo\Entities\User;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportEntity as ImportEntityEntity;

use stdClass;
use DateTime;
use DateTimeZone;
use Exception;
use JsonException;
use LogicException;
use PDOException;
use Throwable;


class Import
{
    private const string DEFAULT_DELIMITER = ',';
    private const string DEFAULT_TEXT_QUALIFIER = '"';
    private const string DEFAULT_ACTION = Params::ACTION_CREATE;
    private const string DEFAULT_DECIMAL_MARK = '.';
    private const string DEFAULT_DATE_FORMAT = 'YYYY-MM-DD';
    private const string DEFAULT_TIME_FORMAT = 'HH:mm';

    public const string FILE_ROLE = 'Import File';

    /** @var string[] */
    private const array ALLOWED_ACTION_LIST = [
        Params::ACTION_CREATE,
        Params::ACTION_CREATE_AND_UPDATE,
        Params::ACTION_UPDATE,
    ];

    /** @var string[] */
    private const array ALWAYS_FORBIDDEN_SYSTEM_ATTRIBUTE_LIST = [
        Attribute::DELETED,
        'modifiedById',
        'modifiedByName',
        'modifiedAt',
        'versionNumber',
    ];

    /** @var string[] */
    private const array ADMIN_CREATE_ONLY_SYSTEM_ATTRIBUTE_LIST = [
        'createdById',
        'createdByName',
        'createdAt',
    ];

    /** @var string[] */
    private const array ADMIN_CREATE_ALLOWED_IMPORT_FIELDS = [
        'createdAt',
        'createdBy',
    ];

    /** @var string[] */
    private const array USER_RESTRICTED_ATTRIBUTE_LIST = [
        User::FIELD_PASSWORD,
        'passwordConfirm',
        User::FIELD_PASSWORD_VERSION,
        User::FIELD_API_KEY,
        User::FIELD_SECRET_KEY,
        User::FIELD_TOKEN,
        'authTokenId',
        User::ATTR_AUTH_LOG_RECORD_ID,
        User::FIELD_IP_ADDRESS,
        'isSuperAdmin',
    ];

    /** @var string[] */
    private const array IMPORT_FORBIDDEN_ENTITY_TYPE_LIST = [
        Attachment::ENTITY_TYPE,
        ImportEntity::ENTITY_TYPE,
    ];

    private const int LOOKUP_CACHE_MAX_SIZE = 1000;

    /** @var string[] */
    private array $attributeList = [];
    private Params $params;

    private ?string $id = null;
    private ?string $attachmentId = null;
    private ?string $entityType = null;
    private ?LinkCheck $linkCheck = null;

    /** @var array<int, bool> */
    private array $updateByOnlyIndices = [];
    /** @var array<string, string[]> */
    private array $effectiveForbiddenAttributeCache = [];
    /** @var array<string, string[]> */
    private array $importDisabledAttributeCache = [];
    /** @var array<string, string[]> */
    private array $readOnlyAfterCreateCache = [];
    /** @var array<string, string[]> */
    private array $forbiddenLinkCache = [];
    /** @var array<string, string[]> */
    private array $readForbiddenAttributeCache = [];
    /** @var array<string, bool> */
    private array $foreignEntityReadCache = [];
    /** @var array<string, ?CoreEntity> */
    private array $targetListEntityCache = [];
    /** @var array<string, bool> */
    private array $canShortCircuitForeignReadAllCache = [];
    private bool $pendingClearAllInternalAclCache = false;
    private bool $pendingClearAllPortalAclCache = false;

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
        private FieldUtil $fieldUtil,
        private AssignmentCheckerManager $assignmentCheckerManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private InjectableFactory $injectableFactory,
        private AclCacheClearer $aclCacheClearer,
        private Config $config,
        private UserUtil $userUtil,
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
        $this->effectiveForbiddenAttributeCache = [];
        $this->importDisabledAttributeCache = [];
        $this->forbiddenLinkCache = [];
        $this->readForbiddenAttributeCache = [];
        $this->foreignEntityReadCache = [];
        $this->targetListEntityCache = [];
        $this->canShortCircuitForeignReadAllCache = [];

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

        $action = $params->getAction() ?? self::DEFAULT_ACTION;
        $params = $params->withDefaultValues(
            $this->filterValuesMap(
                $params->getDefaultValues(),
                $action === Params::ACTION_UPDATE,
            )
        );
        $this->params = $params;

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

            if (
                !$this->isAdminOrSystem() &&
                !$this->aclManager->checkEntityRead($this->user, $import)
            ) {
                throw new Forbidden('No access to import record.');
            }

            if (
                $import->getTargetEntityType() &&
                $import->getTargetEntityType() !== $this->entityType
            ) {
                throw new Forbidden('Import entity type mismatch.');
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

            $rawParamsToStore = $params->getRaw();

            if ($this->user->getScopes() !== null) {
                $rawParamsToStore[RunIdle::PARAM_USER_SCOPES] = $this->user->getScopes();
            }

            $import->set('params', $rawParamsToStore);
            $import->set('attributeList', $attributeList);
        }

        $importSaveOptions = [
            SaveOption::MODIFIED_BY_ID => $this->user->getId(),
        ];

        if ($import->isNew()) {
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
        $this->pendingClearAllInternalAclCache = false;
        $this->pendingClearAllPortalAclCache = false;
        $this->resetRunLookupCaches();

        $result = (object) [
            'importedIds' => [],
            'updatedIds' => [],
            'duplicateIds' => [],
            'errorIndexes' => [],
        ];

        try {
            $i = -1;

            $contentsPrepared = str_replace(["\r\n", "\r"], "\n", $contents);

            $errorIndex = $params->headerRow() ? 1 : 0;

            while ($row = $this->readCsvString($contentsPrepared, $delimiter, $enclosure)) {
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

                $rowResult = $this->importRow($attributeList, $row, $i, $import, $errorIndex);

                if (!$rowResult) {
                    continue;
                }

                $import->set('lastIndex', $i);

                $this->entityManager->saveEntity($import, [
                    SaveOption::SKIP_HOOKS => true,
                    SaveOption::SILENT => true,
                    SaveOption::MODIFIED_BY_ID => $this->user->getId(),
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
        } catch (Throwable $e) {
            $this->log->error('Import: ' . $e->getMessage());

            $import->set('status', ImportEntity::STATUS_FAILED);

            $isFailed = true;
        } finally {
            $this->flushPendingAclCacheClears();
            $this->resetRunLookupCaches();
        }

        if (!$isFailed) {
            $import->set('status', ImportEntity::STATUS_COMPLETE);
        }

        $this->entityManager->saveEntity($import, [
            SaveOption::MODIFIED_BY_ID => $this->user->getId(),
        ]);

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

        if (array_filter($attributeList, fn ($attr) => $attr !== '') === []) {
            return null;
        }

        $updateByAttributeList = [];
        $whereClause = [];

        if (in_array($action, [Params::ACTION_CREATE_AND_UPDATE, Params::ACTION_UPDATE], true)) {
            $updateBy = $params->getUpdateBy();

            if (count($updateBy)) {
                foreach ($updateBy as $i) {
                    if (
                        !array_key_exists($i, $attributeList) ||
                        $attributeList[$i] === '' ||
                        !array_key_exists($i, $row)
                    ) {
                        $this->createError(
                            type: ImportError::TYPE_VALIDATION,
                            index: $index,
                            row: $row,
                            import: $import,
                            errorIndex: $errorIndex,
                        );

                        return ['isError' => true];
                    }

                    $updateByAttributeList[] = $attributeList[$i];
                    $whereClause[$attributeList[$i]] = $row[$i];
                }
            }
        }

        $recordService = $this->recordServiceContainer->get($this->entityType);

        try {
            if (
                $action === Params::ACTION_CREATE_AND_UPDATE ||
                $action === Params::ACTION_UPDATE
            ) {
                if (!count($updateByAttributeList)) {
                    return null;
                }

                $queryBuilder = $this->selectBuilderFactory
                    ->create()
                    ->forUser($this->user)
                    ->from($this->entityType)
                    ->withAccessControlFilter()
                    ->buildQueryBuilder();

                $entity = $this->entityManager
                    ->getRDBRepository($this->entityType)
                    ->clone($queryBuilder->where($whereClause)->build())
                    ->findOne();

                if ($entity && !$this->aclManager->checkEntityRead($this->user, $entity)) {
                    $entity = null;
                }

                if ($entity && !$this->checkUpdateByForeignEntityAccess($entity, $updateByAttributeList)) {
                    $entity = null;
                }

                if ($entity) {
                    if (!$entity instanceof CoreEntity) {
                        throw new Error("Only `Espo\Core\ORM\Entity` supported.");
                    }

                    $this->loadExistingLinkMultipleFields($entity, $attributeList, $params->getDefaultValues());

                    if (!$this->aclManager->checkEntityEdit($this->user, $entity)) {
                        $this->createError(
                            ImportError::TYPE_NO_ACCESS,
                            index: $index,
                            row: $row,
                            import: $import,
                            errorIndex: $errorIndex,
                        );

                        return ['isError' => true];
                    }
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
                        $whereClause[Attribute::ID] !== '' &&
                        $this->isAdminOrSystem()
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

            $writableAttributeList = [];

            foreach ($attributeList as $i => $attribute) {
                if ($attribute !== '' && !isset($this->updateByOnlyIndices[$i])) {
                    $writableAttributeList[$i] = $attribute;
                }
            }

            $defaultValues = $params->getDefaultValues();

            if (get_object_vars($defaultValues) !== []) {
                $entity->setMultiple(
                    $isNew ? $defaultValues : $this->filterValuesMap($defaultValues, true, $entity)
                );
            }

            // Values are not supposed to be sanitized with the field Sanitizer.
            $valueMap = $this->prepareRowValueMap($writableAttributeList, $row);

            $failureList = [];

            foreach ($writableAttributeList as $i => $attribute) {
                if (!array_key_exists($i, $row)) {
                    continue;
                }

                $value = $row[$i];

                try {
                    $this->processRowItem($entity, $attribute, $value, $valueMap, $updateByAttributeList);
                } catch (ValidationError $e) {
                    $failureList[] = $e->getFailure();
                }
            }

            $defaultCurrency = $params->getCurrency() ?? $this->currencyConfig->getDefaultCurrency();

            $fieldsDefs = $this->metadata->get(['entityDefs', $entity->getEntityType(), 'fields']) ?? [];
            $forbiddenAttributeList = $this->getEffectiveForbiddenAttributeList($entity->getEntityType());
            $readOnlyAfterCreateAttributeList = !$isNew
                ? $this->getReadOnlyAfterCreateAttributeList($entity->getEntityType())
                : [];

            foreach ($fieldsDefs as $field => $defs) {
                $fieldType = $defs['type'] ?? null;

                if ($fieldType === FieldType::CURRENCY) {
                    $currencyAttribute = $field . 'Currency';

                    if (
                        $entity->has($field) &&
                        !$entity->get($currencyAttribute) &&
                        !in_array($currencyAttribute, $forbiddenAttributeList, true) &&
                        !in_array($currencyAttribute, $readOnlyAfterCreateAttributeList, true)
                    ) {
                        $entity->set($currencyAttribute, $defaultCurrency);
                    }
                }
            }

            $this->processForeignNames($writableAttributeList, $entity);
            $this->processForeignFields($writableAttributeList, $entity);

            if ($isNew) {
                $this->populateAssignmentDefaults($entity);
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

            $failureList = array_merge(
                $failureList,
                $this->fieldValidationManager->processAll($entity)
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

            $result = [];
            $isDuplicate = false;

            if ($isNew) {
                if (!$params->skipDuplicateChecking()) {
                    $isDuplicate = $recordService->checkIsDuplicate($entity);
                }
            }

            if ($isNew && $entity->hasId() && $this->isAdminOrSystem()) {
                if (!$this->purgeSoftDeletedEntityIfAllowed($entity)) {
                    $this->createError(
                        type: ImportError::TYPE_NO_ACCESS,
                        index: $index,
                        row: $row,
                        import: $import,
                        errorIndex: $errorIndex,
                    );

                    return ['isError' => true];
                }
            }

            $shouldClearAclCache = $this->shouldClearAclCacheAfterSave($entity, $isNew);
            $wasPortalUser = !$isNew &&
                $entity instanceof User &&
                $entity->getFetched(User::ATTR_TYPE) === User::TYPE_PORTAL;

            $saveOptions = [
                SaveOption::NO_STREAM => true,
                SaveOption::NO_NOTIFICATIONS => true,
                SaveOption::IMPORT => true,
                SaveOption::SILENT => $params->isSilentMode(),
                'actorUser' => $this->user,
            ];

            if ($isNew) {
                if (!$entity->get(Field::CREATED_BY . 'Id')) {
                    $saveOptions[SaveOption::CREATED_BY_ID] = $this->user->getId();
                }
            } else if ($this->hasChangedAttribute($entity)) {
                $saveOptions[SaveOption::MODIFIED_BY_ID] = $this->user->getId();
            }

            $this->entityManager->saveEntity($entity, $saveOptions);

            $this->evictLookupCachesForEntity($entity);
            $this->clearAclCacheAfterSave($entity, $shouldClearAclCache, $wasPortalUser);

            $result['id'] = $entity->getId();

            if ($isNew) {
                $result['isImported'] = true;

                if ($isDuplicate) {
                    $result['isDuplicate'] = true;
                }
            } else {
                $result['isUpdated'] = true;
            }
        } catch (Throwable $e) {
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

        $entityType = $entity->getEntityType();
        $forbiddenAttributeList = $this->getEffectiveForbiddenAttributeList($entityType);
        $forbiddenLinkList = $this->getScopeForbiddenLinkList($entityType, $entity->isNew());

        if (
            in_array($idAttribute, $forbiddenAttributeList, true) ||
            in_array($relation, $forbiddenLinkList, true)
        ) {
            $entity->clear($attribute);

            return;
        }

        if (
            !$entity->isNew() &&
            in_array($idAttribute, $this->getReadOnlyAfterCreateAttributeList($entityType), true)
        ) {
            $entity->clear($attribute);

            return;
        }

        if (!$this->aclManager->checkScope($this->user, $foreignEntityType, Table::ACTION_READ)) {
            $entity->clear($attribute);

            return;
        }

        $foreignReadForbidden = $this->getScopeReadForbiddenAttributeList($foreignEntityType);

        if (in_array($foreignAttribute, $foreignReadForbidden, true)) {
            $entity->clear($attribute);

            return;
        }

        $where = [$foreignAttribute => $value];

        if (
            $foreignAttribute === 'name' &&
            $this->getFieldType($foreignEntityType, $foreignAttribute) === FieldType::PERSON_NAME
        ) {
            $where = $this->parsePersonName($value, $this->params->getPersonNameFormat() ?? '');

            foreach (array_keys($where) as $personAttr) {
                if (in_array($personAttr, $foreignReadForbidden, true)) {
                    $entity->clear($attribute);

                    return;
                }
            }
        }

        $queryBuilder = $this->selectBuilderFactory
            ->create()
            ->forUser($this->user)
            ->from($foreignEntityType)
            ->withAccessControlFilter()
            ->buildQueryBuilder();

        $found = $this->entityManager
            ->getRDBRepository($foreignEntityType)
            ->clone($queryBuilder->where($where)->build())
            ->findOne();

        if ($found && $this->aclManager->checkEntityRead($this->user, $found)) {
            $entity->set($idAttribute, $found->getId());
        } else {
            $entity->clear($attribute);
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
            if ($action === Params::ACTION_CREATE && $value !== '' && $this->isAdminOrSystem()) {
                $entity->set(Attribute::ID, $value);
            }

            return;
        }

        if (
            in_array($action, [Params::ACTION_CREATE_AND_UPDATE, Params::ACTION_UPDATE], true) &&
            in_array($attribute, $updateByAttributeList, true) &&
            !$entity->isNew()
        ) {
            return;
        }

        if (!$entity->isNew()) {
            if (in_array($attribute, $this->getReadOnlyAfterCreateAttributeList($this->entityType), true)) {
                return;
            }

            if (
                $entity instanceof User &&
                $entity->getId() === $this->user->getId() &&
                in_array($attribute, [User::FIELD_IS_ACTIVE, 'isPortalUser', User::FIELD_TYPE], true)
            ) {
                return;
            }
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

        $decimalMark = $params->getDecimalMark();

        if ($decimalMark === null || $decimalMark === '') {
            $decimalMark = self::DEFAULT_DECIMAL_MARK;
        }

        $dateFormat = DateTimeUtil::convertFormatToSystem(
            $params->getDateFormat() ?? self::DEFAULT_DATE_FORMAT
        );

        $timeFormat = DateTimeUtil::convertFormatToSystem(
            $params->getTimeFormat() ?? self::DEFAULT_TIME_FORMAT
        );

        $timezone = $params->getTimezone();

        if ($timezone === null || $timezone === '') {
            $timezone = 'UTC';
        }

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
                try {
                    $timezone = new DateTimeZone($timezone);
                } catch (Exception) {
                    throw ValidationError::create(
                        new Failure($entity->getEntityType(), $attribute, 'valid')
                    );
                }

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
                if (!strlen($value)) {
                    return [];
                }

                if ($value[0] === '[') {
                    try {
                        $list = Json::decode($value);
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
    private function readCsvString(
        string &$string,
        string $separator = ';',
        string $enclosure = '"',
    ): array {

        $o = [];

        $cnt = strlen($string);
        $esc = false;
        $escEsc = false;

        $num = 0;
        $i = 0;

        while ($i < $cnt) {
            $s = $string[$i];

            if ($s == "\n") {
                if ($esc) {
                    $o[$num].= $s;
                } else {
                    $i++;

                    break;
                }
            } else if ($s == $separator) {
                if ($esc) {
                    $o[$num].= $s;
                } else {
                    $num++;

                    $escEsc = false;
                }
            } else if ($s == $enclosure) {
                if ($escEsc) {
                    $o[$num] .= $enclosure;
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

            $i++;
        }

        $string = substr($string, $i);

        $keys = array_keys($o);
        $maxKey = end($keys);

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

        $forbidden = $this->getEffectiveForbiddenAttributeList($entity->getEntityType());
        $readOnlyAfterCreate = !$entity->isNew()
            ? $this->getReadOnlyAfterCreateAttributeList($entity->getEntityType())
            : [];

        $personNameData = $this->parsePersonName($value, $params->getPersonNameFormat() ?? '');

        if (
            !$entity->get($firstNameAttribute) &&
            isset($personNameData['firstName']) &&
            !in_array($firstNameAttribute, $forbidden, true) &&
            !in_array($firstNameAttribute, $readOnlyAfterCreate, true)
        ) {
            $personNameData['firstName'] = $this->prepareAttributeValue(
                $entity,
                $firstNameAttribute,
                $personNameData['firstName']
            );

            $entity->set($firstNameAttribute, $personNameData['firstName']);
        }

        if (
            !$entity->get($lastNameAttribute) &&
            !in_array($lastNameAttribute, $forbidden, true) &&
            !in_array($lastNameAttribute, $readOnlyAfterCreate, true)
        ) {
            $personNameData['lastName'] = $this->prepareAttributeValue(
                $entity,
                $lastNameAttribute,
                $personNameData['lastName']
            );

            $entity->set($lastNameAttribute, $personNameData['lastName']);
        }

        if (
            !$entity->get($middleNameAttribute) &&
            isset($personNameData['middleName']) &&
            !in_array($middleNameAttribute, $forbidden, true) &&
            !in_array($middleNameAttribute, $readOnlyAfterCreate, true)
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

        $forbidden = $this->getEffectiveForbiddenAttributeList($this->entityType);

        if (
            in_array('phoneNumber', $forbidden, true) ||
            in_array('phoneNumberData', $forbidden, true) ||
            (
                !$entity->isNew() &&
                in_array('phoneNumber', $this->getReadOnlyAfterCreateAttributeList($this->entityType), true)
            )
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

        assert(is_string($this->entityType));

        $forbidden = $this->getEffectiveForbiddenAttributeList($this->entityType);

        if (
            in_array('emailAddress', $forbidden, true) ||
            in_array('emailAddressData', $forbidden, true) ||
            (
                !$entity->isNew() &&
                in_array('emailAddress', $this->getReadOnlyAfterCreateAttributeList($this->entityType), true)
            )
        ) {
            return;
        }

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

        try {
            $this->systemRestriction->assertUpdate($entity);
        } catch (Restricted) {
            $noAccess = true;
        }

        if (
            !$noAccess &&
            $entity instanceof User &&
            !$this->checkUserAccess($entity)
        ) {
            $noAccess = true;
        }

        if (!$noAccess) {
            if ($entity->isNew()) {
                if (!$this->aclManager->checkEntityCreate($this->user, $entity)) {
                    $noAccess = true;
                }
            } else {
                if (!$this->aclManager->checkEntityEdit($this->user, $entity)) {
                    $noAccess = true;
                }
            }
        }

        if (!$noAccess && !$this->assignmentCheckerManager->check($this->user, $entity)) {
            $noAccess = true;
        }

        if (!$noAccess) {
            try {
                $this->getLinkCheck()->processFields($entity);
            } catch (Forbidden) {
                $noAccess = true;
            }
        }

        if (!$noAccess && !$this->checkVirtualTargetListAccess($entity)) {
            $noAccess = true;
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

    /**
     * @param string[] $attributeList
     * @throws Forbidden
     */
    private function applyAcl(array &$attributeList): void
    {
        $entityType = $this->entityType ?? throw new LogicException();

        if (
            !$this->metadata->get("scopes.$entityType.entity") ||
            !$this->entityManager->getDefs()->hasEntity($entityType)
        ) {
            throw new Forbidden("Import is forbidden for '$entityType'.");
        }

        if (
            in_array($entityType, self::IMPORT_FORBIDDEN_ENTITY_TYPE_LIST, true) ||
            !$this->systemRestriction->checkEntityTypeWrite($entityType)
        ) {
            throw new Forbidden("Import is restricted for '$entityType'.");
        }

        if (
            !$this->user->isSystem() &&
            !$this->aclManager->checkScope($this->user, ImportEntity::ENTITY_TYPE)
        ) {
            throw new Forbidden("No access to Import scope.");
        }

        if (
            !$this->isAdminOrSystem() &&
            !$this->metadata->get("scopes.$entityType.importable")
        ) {
            throw new Forbidden("Import is not allowed for '$entityType'.");
        }

        $action = $this->params->getAction() ?? self::DEFAULT_ACTION;

        if (!in_array($action, self::ALLOWED_ACTION_LIST, true)) {
            throw new Forbidden("Invalid import action '$action'.");
        }

        if (
            in_array($action, [Params::ACTION_CREATE, Params::ACTION_CREATE_AND_UPDATE], true) &&
            !$this->aclManager->checkScope($this->user, $entityType, Table::ACTION_CREATE)
        ) {
            throw new Forbidden("Create is forbidden for '$entityType'.");
        }

        if (
            in_array($action, [Params::ACTION_UPDATE, Params::ACTION_CREATE_AND_UPDATE], true) &&
            (
                !$this->aclManager->checkScope($this->user, $entityType, Table::ACTION_EDIT) ||
                !$this->aclManager->checkScope($this->user, $entityType, Table::ACTION_READ)
            )
        ) {
            throw new Forbidden("Edit is forbidden for '$entityType'.");
        }

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        $this->updateByOnlyIndices = [];

        $isCreateAction = in_array($action, [Params::ACTION_CREATE, Params::ACTION_CREATE_AND_UPDATE], true);
        $isUpdateAction = in_array($action, [Params::ACTION_UPDATE, Params::ACTION_CREATE_AND_UPDATE], true);
        $updateBy = $isUpdateAction ? $this->params->getUpdateBy() : [];

        if ($isUpdateAction) {
            $this->validateUpdateByAttributes($entityType, $attributeList);
        }

        $forbiddenAttributeList = $this->getEffectiveForbiddenAttributeList($entityType);
        $forbiddenLinkList = $this->getScopeForbiddenLinkList($entityType, $isCreateAction);
        $importDisabledAttributeList = $this->getImportDisabledAttributeList($entityType);

        $emailMultiAllowed =
            $entityDefs->hasAttribute('emailAddress') &&
            $entityDefs->hasAttribute('emailAddressData') &&
            !in_array('emailAddress', $forbiddenAttributeList, true) &&
            !in_array('emailAddressData', $forbiddenAttributeList, true);

        $allowedPhoneMultiList = $this->getAllowedPhoneMultiAttributeList($entityType, $forbiddenAttributeList);

        foreach ($attributeList as $k => $attribute) {
            if (!is_string($attribute) || $attribute === '') {
                $attributeList[$k] = '';

                continue;
            }

            if ($attribute === Attribute::ID) {
                continue;
            }

            if (preg_match('/^emailAddress[2-4]$/', $attribute)) {
                if (!$emailMultiAllowed) {
                    $attributeList[$k] = '';
                }

                continue;
            }

            if (in_array($attribute, $allowedPhoneMultiList, true)) {
                continue;
            }

            if (!$entityDefs->hasAttribute($attribute)) {
                $attributeList[$k] = '';

                continue;
            }

            $attributeDefs = $entityDefs->getAttribute($attribute);
            $isWritable = true;

            if (in_array($attribute, $forbiddenAttributeList, true)) {
                if (
                    in_array($attribute, $importDisabledAttributeList, true) ||
                    !$this->isAllowedRelateOnImportAttribute(
                        $entityType,
                        $attribute,
                        $forbiddenAttributeList,
                        $forbiddenLinkList
                    )
                ) {
                    $isWritable = false;
                }
            } else if ($attributeDefs->getType() === AttributeType::FOREIGN) {
                $relation = $attributeDefs->getParam(AttributeParam::RELATION);
                $foreignAttribute = $attributeDefs->getParam(AttributeParam::FOREIGN);
                $idAttribute = $relation ? $relation . 'Id' : null;

                $isForeignName = $foreignAttribute === Field::NAME && $attribute === $relation . 'Name';
                $isLinkOneId = $attributeDefs->getParam('attributeRole') === 'id';
                $isRelateOnImport = $this->isAllowedRelateOnImportAttribute(
                    $entityType,
                    $attribute,
                    $forbiddenAttributeList,
                    $forbiddenLinkList
                );

                if (
                    (!$isForeignName && !$isLinkOneId && !$isRelateOnImport) ||
                    ($relation && in_array($relation, $forbiddenLinkList, true)) ||
                    ($idAttribute && in_array($idAttribute, $forbiddenAttributeList, true))
                ) {
                    $isWritable = false;
                }
            }

            if (!$isWritable) {
                if ($isUpdateAction && is_int($k) && in_array($k, $updateBy, true)) {
                    $this->updateByOnlyIndices[$k] = true;
                } else {
                    $attributeList[$k] = '';
                }
            }
        }
    }

    private function prepareDelimiter(Params $params): string
    {
        return str_replace('\t', "\t", $params->getDelimiter() ?? self::DEFAULT_DELIMITER);
    }

    private function filterValuesMap(stdClass $values, bool $isUpdate = false, ?CoreEntity $entity = null): stdClass
    {
        $entityType = $this->entityType ?? throw new LogicException();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $forbiddenAttributeList = $this->getEffectiveForbiddenAttributeList($entityType);
        $readOnlyAfterCreateList = $isUpdate ? $this->getReadOnlyAfterCreateAttributeList($entityType) : [];

        $isSelfUserUpdate =
            $isUpdate &&
            $entity instanceof User &&
            $entity->getId() === $this->user->getId();

        $output = (object) [];

        foreach (get_object_vars($values) as $attribute => $value) {
            if ($attribute === Attribute::ID) {
                continue;
            }

            if (!$entityDefs->hasAttribute($attribute)) {
                continue;
            }

            if (in_array($attribute, $forbiddenAttributeList, true)) {
                continue;
            }

            if ($isUpdate && in_array($attribute, $readOnlyAfterCreateList, true)) {
                continue;
            }

            if (
                $isSelfUserUpdate &&
                in_array($attribute, [User::FIELD_IS_ACTIVE, 'isPortalUser', User::FIELD_TYPE], true)
            ) {
                continue;
            }

            $attributeDefs = $entityDefs->getAttribute($attribute);

            if (
                $attributeDefs->getType() === AttributeType::FOREIGN &&
                $attributeDefs->getParam('attributeRole') !== 'id'
            ) {
                continue;
            }

            if ($attributeDefs->getParam(CoreAttributeParam::IS_LINK_MULTIPLE_NAME_MAP)) {
                continue;
            }

            $isValid = true;
            $sanitized = $this->sanitizeDefaultValue($entityDefs, $attribute, $value, $isValid);

            if (!$isValid) {
                continue;
            }

            $output->$attribute = $sanitized;
        }

        return $output;
    }

    private function sanitizeDefaultValue(
        EntityDefs $entityDefs,
        string $attribute,
        mixed $value,
        bool &$isValid,
    ): mixed {
        $isValid = true;

        if ($value === null) {
            return null;
        }

        if ($attribute === 'emailAddressData') {
            if (!is_array($value)) {
                $isValid = false;

                return null;
            }

            $sanitized = [];

            foreach ($value as $item) {
                if (is_array($item)) {
                    $item = (object) $item;
                }

                if (
                    !$item instanceof stdClass ||
                    !isset($item->emailAddress) ||
                    !is_string($item->emailAddress) ||
                    trim($item->emailAddress) === ''
                ) {
                    continue;
                }

                $sanitized[] = (object) [
                    'emailAddress' => $item->emailAddress,
                    'primary' => !empty($item->primary),
                    'optOut' => !empty($item->optOut),
                    'invalid' => !empty($item->invalid),
                ];
            }

            return $sanitized;
        }

        if ($attribute === 'phoneNumberData') {
            if (!is_array($value)) {
                $isValid = false;

                return null;
            }

            $sanitized = [];

            foreach ($value as $item) {
                if (is_array($item)) {
                    $item = (object) $item;
                }

                if (
                    !$item instanceof stdClass ||
                    !isset($item->phoneNumber) ||
                    !is_string($item->phoneNumber) ||
                    trim($item->phoneNumber) === ''
                ) {
                    continue;
                }

                $sanitized[] = (object) [
                    'phoneNumber' => $item->phoneNumber,
                    'type' => isset($item->type) && is_string($item->type) ? $item->type : null,
                    'primary' => !empty($item->primary),
                    'optOut' => !empty($item->optOut),
                    'invalid' => !empty($item->invalid),
                ];
            }

            return $sanitized;
        }

        $attributeDefs = $entityDefs->getAttribute($attribute);

        if (
            $attributeDefs->getParam(CoreAttributeParam::IS_LINK_MULTIPLE_ID_LIST) ||
            $attributeDefs->getParam(CoreAttributeParam::IS_LINK_STUB)
        ) {
            if (!is_array($value)) {
                $isValid = false;

                return null;
            }

            $ids = [];

            foreach ($value as $id) {
                if (!is_string($id) || $id === '') {
                    $isValid = false;

                    return null;
                }

                $ids[] = $id;
            }

            return $ids;
        }

        $type = $attributeDefs->getType();

        if (
            $type === AttributeType::VARCHAR &&
            $attributeDefs->getParam('fieldType') === FieldType::CURRENCY
        ) {
            if (is_string($value)) {
                return $value;
            }

            if (is_int($value) || (is_float($value) && is_finite($value))) {
                return (string) $value;
            }

            return $this->markInvalid($isValid);
        }

        if ($type === AttributeType::JSON_OBJECT) {
            if ($value instanceof stdClass) {
                return $value;
            }

            if (is_array($value)) {
                if ($value === []) {
                    return (object) [];
                }

                if (array_is_list($value)) {
                    return $this->markInvalid($isValid);
                }

                try {
                    $decoded = Json::decode(Json::encode($value));

                    if ($decoded instanceof stdClass) {
                        return $decoded;
                    }
                } catch (JsonException) {}
            }

            return $this->markInvalid($isValid);
        }

        if ($type === AttributeType::INT) {
            if (is_int($value)) {
                return $value;
            }

            if (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false) {
                return (int) $value;
            }

            return $this->markInvalid($isValid);
        }

        if ($type === AttributeType::FLOAT) {
            if (is_int($value) || (is_float($value) && is_finite($value))) {
                return (float) $value;
            }

            if (is_string($value) && is_numeric($value) && is_finite((float) $value)) {
                return (float) $value;
            }

            return $this->markInvalid($isValid);
        }

        return match ($type) {
            AttributeType::JSON_ARRAY => is_array($value) ? $value : $this->markInvalid($isValid),
            AttributeType::BOOL => is_bool($value) ? $value : $this->markInvalid($isValid),
            default => is_string($value) ? $value : $this->markInvalid($isValid),
        };
    }

    private function markInvalid(bool &$isValid): null
    {
        $isValid = false;

        return null;
    }

    /**
     * @return string[]
     */
    private function getEffectiveForbiddenAttributeList(string $entityType): array
    {
        if (array_key_exists($entityType, $this->effectiveForbiddenAttributeCache)) {
            return $this->effectiveForbiddenAttributeCache[$entityType];
        }

        $importDisabledList = $this->getImportDisabledAttributeList($entityType);

        $list = array_merge(
            $this->aclManager->getScopeForbiddenAttributeList($this->user, $entityType, Table::ACTION_EDIT),
            self::ALWAYS_FORBIDDEN_SYSTEM_ATTRIBUTE_LIST,
            $this->isAdminOrSystem() ? [] : self::ADMIN_CREATE_ONLY_SYSTEM_ATTRIBUTE_LIST,
            $importDisabledList,
        );

        if ($this->isAdminOrSystem()) {
            // Allow admins/system to import historical createdAt/createdBy on create (matching step2.js),
            // even though entityDefs marks them readOnly, unless explicitly disabled/importDisabled
            // or globally forbidden (TYPE_FORBIDDEN / TYPE_INTERNAL).
            $readForbiddenList = $this->getScopeReadForbiddenAttributeList($entityType);

            $list = array_filter(
                $list,
                static fn (string $attr): bool =>
                    !in_array($attr, self::ADMIN_CREATE_ONLY_SYSTEM_ATTRIBUTE_LIST, true) ||
                    in_array($attr, $importDisabledList, true) ||
                    in_array($attr, $readForbiddenList, true)
            );
        }

        if ($entityType === User::ENTITY_TYPE) {
            $list = array_merge($list, self::USER_RESTRICTED_ATTRIBUTE_LIST);
        }

        $this->effectiveForbiddenAttributeCache[$entityType] = array_values(array_unique($list));

        return $this->effectiveForbiddenAttributeCache[$entityType];
    }

    /**
     * @return string[]
     */
    private function getScopeForbiddenLinkList(string $entityType, bool $isCreate = false): array
    {
        $cacheKey = $entityType . ':' . ($isCreate ? '1' : '0');

        if (array_key_exists($cacheKey, $this->forbiddenLinkCache)) {
            return $this->forbiddenLinkCache[$cacheKey];
        }

        $list = $this->aclManager->getScopeForbiddenLinkList(
            $this->user,
            $entityType,
            Table::ACTION_EDIT
        );

        if ($isCreate && $this->isAdminOrSystem()) {
            $importDisabledList = $this->getImportDisabledAttributeList($entityType);
            $readForbiddenLinkList = $this->aclManager->getScopeForbiddenLinkList(
                $this->user,
                $entityType,
                Table::ACTION_READ
            );

            if (
                !in_array('createdById', $importDisabledList, true) &&
                !in_array(Field::CREATED_BY, $readForbiddenLinkList, true)
            ) {
                $list = array_values(array_filter(
                    $list,
                    static fn (string $link): bool => $link !== Field::CREATED_BY
                ));
            }
        }

        $this->forbiddenLinkCache[$cacheKey] = $list;

        return $this->forbiddenLinkCache[$cacheKey];
    }

    /**
     * @return string[]
     */
    private function getScopeReadForbiddenAttributeList(string $entityType): array
    {
        if (array_key_exists($entityType, $this->readForbiddenAttributeCache)) {
            return $this->readForbiddenAttributeCache[$entityType];
        }

        $this->readForbiddenAttributeCache[$entityType] = $this->aclManager->getScopeForbiddenAttributeList(
            $this->user,
            $entityType,
            Table::ACTION_READ
        );

        return $this->readForbiddenAttributeCache[$entityType];
    }

    /**
     * @return string[]
     */
    private function getImportDisabledAttributeList(string $entityType): array
    {
        if (array_key_exists($entityType, $this->importDisabledAttributeCache)) {
            return $this->importDisabledAttributeCache[$entityType];
        }

        /** @var array<string, array<string, mixed>> $fieldsDefs */
        $fieldsDefs = $this->metadata->get(['entityDefs', $entityType, 'fields']) ?? [];
        $list = [];

        $isAdminOrSystem = $this->isAdminOrSystem();

        foreach ($fieldsDefs as $field => $defs) {
            $isAdminAllowedCreateField =
                $isAdminOrSystem &&
                in_array($field, self::ADMIN_CREATE_ALLOWED_IMPORT_FIELDS, true);

            $isDisabled =
                !empty($defs['disabled']) ||
                !empty($defs['importDisabled']) ||
                !empty($defs['utility']) ||
                (!$isAdminAllowedCreateField && !empty($defs['directAccessDisabled']) && empty($defs['importEnabled'])) ||
                (
                    !$isAdminAllowedCreateField &&
                    !empty($defs['directUpdateDisabled']) &&
                    empty($defs['importEnabled']) &&
                    empty($defs['directUpdateEnabled'])
                );

            if (!$isDisabled) {
                continue;
            }

            foreach ($this->fieldUtil->getAttributeList($entityType, $field) as $attribute) {
                $list[] = $attribute;
            }
        }

        $this->importDisabledAttributeCache[$entityType] = array_values(array_unique($list));

        return $this->importDisabledAttributeCache[$entityType];
    }

    /**
     * @return string[]
     */
    private function getReadOnlyAfterCreateAttributeList(string $entityType): array
    {
        if (array_key_exists($entityType, $this->readOnlyAfterCreateCache)) {
            return $this->readOnlyAfterCreateCache[$entityType];
        }

        $fieldDefsList = $this->entityManager
            ->getDefs()
            ->getEntity($entityType)
            ->getFieldList();

        $list = self::ADMIN_CREATE_ONLY_SYSTEM_ATTRIBUTE_LIST;

        foreach ($fieldDefsList as $fieldDefs) {
            if (!$fieldDefs->getParam(FieldParam::READ_ONLY_AFTER_CREATE)) {
                continue;
            }

            foreach ($this->fieldUtil->getAttributeList($entityType, $fieldDefs->getName()) as $attribute) {
                $list[] = $attribute;
            }
        }

        $this->readOnlyAfterCreateCache[$entityType] = array_values(array_unique($list));

        return $this->readOnlyAfterCreateCache[$entityType];
    }

    /**
     * @param string[] $forbiddenAttributeList
     * @return string[]
     */
    private function getAllowedPhoneMultiAttributeList(string $entityType, array $forbiddenAttributeList): array
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if (
            !$entityDefs->hasAttribute('phoneNumber') ||
            $entityDefs->getAttribute('phoneNumber')->getParam('fieldType') !== FieldType::PHONE
        ) {
            return [];
        }

        if (
            in_array('phoneNumber', $forbiddenAttributeList, true) ||
            in_array('phoneNumberData', $forbiddenAttributeList, true)
        ) {
            return [];
        }

        /** @var string[] $typeList */
        $typeList = $this->metadata->get(['entityDefs', $entityType, 'fields', 'phoneNumber', 'typeList']) ?? [];
        $list = [];

        foreach ($typeList as $type) {
            $list[] = 'phoneNumber' . str_replace(' ', '_', ucfirst($type));
        }

        return $list;
    }

    /**
     * @param string[] $forbiddenAttributeList
     * @param string[] $forbiddenLinkList
     */
    private function isAllowedRelateOnImportAttribute(
        string $entityType,
        string $attribute,
        array $forbiddenAttributeList,
        array $forbiddenLinkList,
    ): bool {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $attributeDefs = $entityDefs->tryGetAttribute($attribute);

        if ($attributeDefs?->getType() !== AttributeType::FOREIGN) {
            return false;
        }

        if (!$entityDefs->tryGetField($attribute)?->getParam('relateOnImport')) {
            return false;
        }

        if (!$this->aclManager->checkField($this->user, $entityType, $attribute, Table::ACTION_READ)) {
            return false;
        }

        $relation = $attributeDefs->getParam(AttributeParam::RELATION);

        if (!is_string($relation) || $relation === '') {
            return false;
        }

        $idAttribute = $relation . 'Id';

        if (
            in_array($relation, $forbiddenLinkList, true) ||
            in_array($idAttribute, $forbiddenAttributeList, true)
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param string[] $attributeList
     * @throws Forbidden
     */
    private function validateUpdateByAttributes(string $entityType, array $attributeList): void
    {
        $updateBy = $this->params->getUpdateBy();

        if ($updateBy === []) {
            return;
        }

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $readForbiddenList = $this->getScopeReadForbiddenAttributeList($entityType);

        foreach ($updateBy as $i) {
            if (
                !is_int($i) ||
                !array_key_exists($i, $attributeList) ||
                !is_string($attributeList[$i]) ||
                $attributeList[$i] === ''
            ) {
                throw new Forbidden("Update-by attribute is not allowed.");
            }

            $attribute = $attributeList[$i];

            if (!$entityDefs->hasAttribute($attribute)) {
                throw new Forbidden("Invalid update-by attribute '$attribute'.");
            }

            if (
                in_array($attribute, $readForbiddenList, true) ||
                in_array($attribute, self::ALWAYS_FORBIDDEN_SYSTEM_ATTRIBUTE_LIST, true) ||
                (
                    $entityType === User::ENTITY_TYPE &&
                    in_array($attribute, self::USER_RESTRICTED_ATTRIBUTE_LIST, true)
                )
            ) {
                throw new Forbidden("Update-by attribute '$attribute' is forbidden.");
            }

            $attributeDefs = $entityDefs->getAttribute($attribute);

            if (
                in_array($attributeDefs->getType(), [AttributeType::JSON_ARRAY, AttributeType::JSON_OBJECT], true) ||
                $attributeDefs->getParam(CoreAttributeParam::IS_LINK_MULTIPLE_ID_LIST) ||
                $attributeDefs->getParam(CoreAttributeParam::IS_LINK_STUB) ||
                $attributeDefs->getParam(CoreAttributeParam::IS_LINK_MULTIPLE_NAME_MAP) ||
                (
                    $attributeDefs->isNotStorable() &&
                    $attributeDefs->getType() !== AttributeType::FOREIGN &&
                    $attributeDefs->getParam('where') === null
                )
            ) {
                throw new Forbidden("Update-by attribute '$attribute' is not queryable.");
            }

            if ($attributeDefs->getType() === AttributeType::FOREIGN) {
                $relation = $attributeDefs->getParam(AttributeParam::RELATION);
                $foreignAttribute = $attributeDefs->getParam(AttributeParam::FOREIGN);
                $foreignEntityType = is_string($relation)
                    ? $entityDefs->tryGetRelation($relation)?->tryGetForeignEntityType()
                    : null;

                if (
                    !$foreignEntityType ||
                    !is_string($foreignAttribute) ||
                    !$this->aclManager->checkScope($this->user, $foreignEntityType, Table::ACTION_READ) ||
                    in_array(
                        $foreignAttribute,
                        $this->getScopeReadForbiddenAttributeList($foreignEntityType),
                        true
                    )
                ) {
                    throw new Forbidden("Update-by foreign attribute '$attribute' is forbidden.");
                }
            }
        }
    }

    /**
     * @param string[] $attributeList
     */
    private function loadExistingLinkMultipleFields(
        CoreEntity $entity,
        array $attributeList,
        stdClass $defaultValues,
    ): void {
        $toLoad = [];

        $assignmentLevel = $this->aclManager->getPermissionLevel($this->user, Permission::ASSIGNMENT);

        if (in_array($assignmentLevel, [Table::LEVEL_NO, Table::LEVEL_TEAM], true)) {
            $toLoad[] = Field::TEAMS;
        }

        $touchedAttributes = array_merge($attributeList, array_keys(get_object_vars($defaultValues)));

        foreach ($touchedAttributes as $attribute) {
            if (!is_string($attribute)) {
                continue;
            }

            if (str_ends_with($attribute, 'Ids') && strlen($attribute) > 3) {
                $toLoad[] = substr($attribute, 0, -3);
            } else if (str_ends_with($attribute, 'Columns') && strlen($attribute) > 7) {
                $toLoad[] = substr($attribute, 0, -7);
            }
        }

        foreach (array_unique($toLoad) as $field) {
            if ($entity->hasLinkMultipleField($field)) {
                $entity->loadLinkMultipleField($field);
            }
        }
    }

    private function populateAssignmentDefaults(CoreEntity $entity): void
    {
        if (
            $this->user->isPortal() ||
            $this->user->isSystem()
        ) {
            return;
        }

        $entityType = $entity->getEntityType();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $assignmentLevel = $this->aclManager->getPermissionLevel($this->user, Permission::ASSIGNMENT);

        $hasAssignedUsers =
            $entityDefs->hasField(Field::ASSIGNED_USERS) &&
            $entityDefs->getField(Field::ASSIGNED_USERS)->getType() === FieldType::LINK_MULTIPLE &&
            $entityDefs->hasRelation(Field::ASSIGNED_USERS) &&
            $entityDefs->getRelation(Field::ASSIGNED_USERS)->tryGetForeignEntityType() === User::ENTITY_TYPE;

        if (!$this->user->isApi()) {
            if ($hasAssignedUsers) {
                if (
                    $entity->getLinkMultipleIdList(Field::ASSIGNED_USERS) === [] &&
                    $assignmentLevel === Table::LEVEL_NO
                ) {
                    $entity->addLinkMultipleId(Field::ASSIGNED_USERS, $this->user->getId());
                }
            } else if (
                $entityDefs->tryGetField(Field::ASSIGNED_USER)?->getType() === FieldType::LINK &&
                $entity->hasAttribute(Field::ASSIGNED_USER . 'Id') &&
                !$entity->get(Field::ASSIGNED_USER . 'Id') &&
                (
                    $assignmentLevel === Table::LEVEL_NO ||
                    !$this->aclManager->checkField($this->user, $entityType, Field::ASSIGNED_USER, Table::ACTION_EDIT)
                )
            ) {
                $entity->set(Field::ASSIGNED_USER . 'Id', $this->user->getId());
            }
        }

        $userTeamIdList = $this->user->getLinkMultipleIdList(Field::TEAMS);
        $defaultTeamId = $this->user->getDefaultTeam()?->getId();
        $hasAssignee =
            ($hasAssignedUsers && $entity->getLinkMultipleIdList(Field::ASSIGNED_USERS) !== []) ||
            (
                !$hasAssignedUsers &&
                $entity->hasAttribute(Field::ASSIGNED_USER . 'Id') &&
                (bool) $entity->get(Field::ASSIGNED_USER . 'Id')
            );

        if (
            $defaultTeamId &&
            (!$this->user->isApi() || !$hasAssignee) &&
            $entity->hasLinkMultipleField(Field::TEAMS) &&
            $entity->getLinkMultipleIdList(Field::TEAMS) === [] &&
            (
                $assignmentLevel === Table::LEVEL_NO ||
                $assignmentLevel === Table::LEVEL_TEAM ||
                !$this->aclManager->checkField($this->user, $entityType, Field::TEAMS, Table::ACTION_EDIT)
            ) &&
            in_array($defaultTeamId, $userTeamIdList, true)
        ) {
            $entity->addLinkMultipleId(Field::TEAMS, $defaultTeamId);
        }

        if (
            $assignmentLevel === Table::LEVEL_TEAM &&
            $entity->hasLinkMultipleField(Field::TEAMS) &&
            $entity->getLinkMultipleIdList(Field::TEAMS) === [] &&
            $userTeamIdList !== []
        ) {
            if ($this->user->isApi()) {
                if (!$hasAssignee && $entityDefs->hasRelation(Field::TEAMS)) {
                    $entity->addLinkMultipleId(Field::TEAMS, $userTeamIdList[0]);
                }
            } else if ($hasAssignedUsers && $entity->getLinkMultipleIdList(Field::ASSIGNED_USERS) === []) {
                $entity->addLinkMultipleId(Field::ASSIGNED_USERS, $this->user->getId());
            } else if (
                !$hasAssignedUsers &&
                $entityDefs->tryGetField(Field::ASSIGNED_USER)?->getType() === FieldType::LINK &&
                $entity->hasAttribute(Field::ASSIGNED_USER . 'Id') &&
                !$entity->get(Field::ASSIGNED_USER . 'Id')
            ) {
                $entity->set(Field::ASSIGNED_USER . 'Id', $this->user->getId());
            }
        }
    }

    private function checkUserAccess(User $entity): bool
    {
        $restrictedTypes = [User::TYPE_SUPER_ADMIN, User::TYPE_SYSTEM];

        if (
            in_array($entity->getType(), $restrictedTypes, true) ||
            (!$entity->isNew() && in_array($entity->getFetched(User::ATTR_TYPE), $restrictedTypes, true))
        ) {
            return false;
        }

        if (
            $entity->isAttributeChanged(User::ATTR_TYPE) &&
            !in_array($entity->getType(), $this->userUtil->getAllowedUserTypeList(), true)
        ) {
            return false;
        }

        if ($this->user->isSuperAdmin() && $this->aclManager->checkAdmin($this->user)) {
            return true;
        }

        $userLimit = $this->config->get('userLimit');
        $portalUserLimit = $this->config->get('portalUserLimit');

        if ($entity->isNew()) {
            if (
                $userLimit &&
                $entity->isActive() &&
                !$entity->isPortal() &&
                !$entity->isApi() &&
                $this->userUtil->getInternalCount() >= $userLimit
            ) {
                return false;
            }

            if (
                $portalUserLimit &&
                $entity->isActive() &&
                $entity->isPortal() &&
                $this->userUtil->getPortalCount() >= $portalUserLimit
            ) {
                return false;
            }

            return true;
        }

        if (
            $userLimit &&
            $entity->isActive() &&
            (
                (
                    $entity->isAttributeChanged(User::FIELD_IS_ACTIVE) &&
                    !$entity->isPortal() &&
                    !$entity->isApi()
                ) ||
                (
                    !$entity->isPortal() &&
                    !$entity->isApi() &&
                    $entity->isAttributeChanged(User::ATTR_TYPE) &&
                    ($entity->isRegular() || $entity->isAdmin()) &&
                    in_array($entity->getFetched(User::ATTR_TYPE), [User::TYPE_PORTAL, User::TYPE_API], true)
                )
            ) &&
            $this->userUtil->getInternalCount() >= $userLimit
        ) {
            return false;
        }

        if (
            $portalUserLimit &&
            $entity->isActive() &&
            (
                (
                    $entity->isAttributeChanged(User::FIELD_IS_ACTIVE) &&
                    $entity->isPortal()
                ) ||
                (
                    $entity->isPortal() &&
                    $entity->isAttributeChanged(User::ATTR_TYPE)
                )
            ) &&
            $this->userUtil->getPortalCount() >= $portalUserLimit
        ) {
            return false;
        }

        return true;
    }

    private function checkVirtualTargetListAccess(CoreEntity $entity): bool
    {
        if (!$entity->has('targetListId')) {
            return true;
        }

        $targetListId = $entity->get('targetListId');

        if ($targetListId === null || $targetListId === '') {
            return true;
        }

        if (!is_string($targetListId)) {
            return false;
        }

        $entityType = $entity->getEntityType();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if (!$entityDefs->hasRelation('targetLists')) {
            return true;
        }

        $foreignEntityType = $entityDefs->getRelation('targetLists')->tryGetForeignEntityType();

        if (!$foreignEntityType) {
            return false;
        }

        if (in_array('targetLists', $this->getScopeForbiddenLinkList($entityType), true)) {
            return false;
        }

        $cacheKey = $foreignEntityType . "\0" . $targetListId;

        if (!array_key_exists($cacheKey, $this->targetListEntityCache)) {
            $loaded = $this->entityManager->getEntityById($foreignEntityType, $targetListId);
            $resolved = $loaded instanceof CoreEntity && $this->aclManager->checkEntityRead($this->user, $loaded)
                ? $loaded
                : null;

            if (count($this->targetListEntityCache) < self::LOOKUP_CACHE_MAX_SIZE) {
                $this->targetListEntityCache[$cacheKey] = $resolved;
            }

            $targetList = $resolved;
        } else {
            $targetList = $this->targetListEntityCache[$cacheKey];
        }

        if (!$targetList) {
            return false;
        }

        try {
            $this->getLinkCheck()->processLinkForeign($entity, 'targetLists', $targetList);
        } catch (Forbidden) {
            return false;
        }

        return true;
    }

    /**
     * @param string[] $updateByAttributeList
     */
    private function checkUpdateByForeignEntityAccess(Entity $entity, array $updateByAttributeList): bool
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entity->getEntityType());
        $isAdminOrSystem = $this->isAdminOrSystem();

        foreach ($updateByAttributeList as $attribute) {
            $attributeDefs = $entityDefs->tryGetAttribute($attribute);

            if ($attributeDefs?->getType() !== AttributeType::FOREIGN) {
                continue;
            }

            $relation = $attributeDefs->getParam(AttributeParam::RELATION);

            if (!is_string($relation) || $relation === '') {
                return false;
            }

            $foreignEntityType = $entityDefs->tryGetRelation($relation)?->tryGetForeignEntityType();

            if (!$foreignEntityType) {
                return false;
            }

            $idAttribute = $relation . 'Id';
            $foreignId = $entity->hasAttribute($idAttribute) ? $entity->get($idAttribute) : null;

            if (!is_string($foreignId) || $foreignId === '') {
                return false;
            }

            if ($isAdminOrSystem) {
                continue;
            }

            if (
                $this->canShortCircuitForeignReadAll($foreignEntityType) &&
                $this->aclManager->getLevel($this->user, $foreignEntityType, Table::ACTION_READ) === Table::LEVEL_ALL
            ) {
                continue;
            }

            $cacheKey = $foreignEntityType . "\0" . $foreignId;

            if (!array_key_exists($cacheKey, $this->foreignEntityReadCache)) {
                $foreignEntity = $this->entityManager->getEntityById($foreignEntityType, $foreignId);
                $canRead = $foreignEntity !== null && $this->aclManager->checkEntityRead($this->user, $foreignEntity);

                if (count($this->foreignEntityReadCache) < self::LOOKUP_CACHE_MAX_SIZE) {
                    $this->foreignEntityReadCache[$cacheKey] = $canRead;
                }

                if (!$canRead) {
                    return false;
                }
            } else if (!$this->foreignEntityReadCache[$cacheKey]) {
                return false;
            }
        }

        return true;
    }

    private function canShortCircuitForeignReadAll(string $foreignEntityType): bool
    {
        if (array_key_exists($foreignEntityType, $this->canShortCircuitForeignReadAllCache)) {
            return $this->canShortCircuitForeignReadAllCache[$foreignEntityType];
        }

        $result = $this->computeCanShortCircuitForeignReadAll($foreignEntityType);
        $this->canShortCircuitForeignReadAllCache[$foreignEntityType] = $result;

        return $result;
    }

    private function computeCanShortCircuitForeignReadAll(string $foreignEntityType): bool
    {
        if ($this->user->isPortal()) {
            return false;
        }

        if ($this->metadata->get(['scopes', $foreignEntityType, 'acl']) !== true) {
            return false;
        }

        if (
            $this->metadata->get(['aclDefs', $foreignEntityType, 'accessCheckerClassName']) ||
            $this->metadata->get(['aclDefs', $foreignEntityType, 'readCheckerClassName'])
        ) {
            return false;
        }

        if (
            class_exists('Espo\\Custom\\Acl\\' . $foreignEntityType) ||
            class_exists('Espo\\Acl\\' . $foreignEntityType)
        ) {
            return false;
        }

        $module = $this->metadata->get(['scopes', $foreignEntityType, 'module']);

        if (
            is_string($module) &&
            $module !== '' &&
            class_exists('Espo\\Modules\\' . $module . '\\Acl\\' . $foreignEntityType)
        ) {
            return false;
        }

        return true;
    }

    private function hasChangedAttribute(Entity $entity): bool
    {
        foreach ($entity->getAttributeList() as $attribute) {
            if ($entity->isAttributeChanged($attribute)) {
                return true;
            }
        }

        return false;
    }

    private function shouldClearAclCacheAfterSave(CoreEntity $entity, bool $isNew): bool
    {
        if ($entity instanceof User) {
            if ($isNew) {
                return $entity->hasId();
            }

            return
                $entity->isAttributeChanged('rolesIds') ||
                $entity->isAttributeChanged('teamsIds') ||
                $entity->isAttributeChanged(User::ATTR_TYPE) ||
                $entity->isAttributeChanged('portalRolesIds') ||
                $entity->isAttributeChanged('portalsIds') ||
                $entity->isAttributeChanged('contactId') ||
                $entity->isAttributeChanged('accountsIds') ||
                $entity->isAttributeChanged(User::FIELD_IS_ACTIVE);
        }

        if (
            !in_array(
                $entity->getEntityType(),
                [
                    Role::ENTITY_TYPE,
                    PortalRole::ENTITY_TYPE,
                    Team::ENTITY_TYPE,
                    Portal::ENTITY_TYPE,
                ],
                true
            )
        ) {
            return false;
        }

        return $isNew || $this->hasChangedAttribute($entity);
    }

    private function clearAclCacheAfterSave(CoreEntity $entity, bool $shouldClear, bool $wasPortalUser): void
    {
        if (!$shouldClear) {
            return;
        }

        if ($entity instanceof User) {
            $this->aclCacheClearer->clearForUser($entity);

            if ($wasPortalUser && !$entity->isPortal()) {
                $this->pendingClearAllPortalAclCache = true;
            } else if (!$wasPortalUser && $entity->isPortal()) {
                $internalUser = clone $entity;
                $internalUser->set(User::ATTR_TYPE, User::TYPE_REGULAR);

                $this->aclCacheClearer->clearForUser($internalUser);
            }

            return;
        }

        if (in_array($entity->getEntityType(), [Role::ENTITY_TYPE, Team::ENTITY_TYPE], true)) {
            $this->pendingClearAllInternalAclCache = true;

            return;
        }

        if (in_array($entity->getEntityType(), [PortalRole::ENTITY_TYPE, Portal::ENTITY_TYPE], true)) {
            $this->pendingClearAllPortalAclCache = true;
        }
    }

    private function flushPendingAclCacheClears(): void
    {
        if ($this->pendingClearAllInternalAclCache) {
            $this->pendingClearAllInternalAclCache = false;
            $this->aclCacheClearer->clearForAllInternalUsers();
        }

        if ($this->pendingClearAllPortalAclCache) {
            $this->pendingClearAllPortalAclCache = false;
            $this->aclCacheClearer->clearForAllPortalUsers();
        }
    }

    private function evictLookupCachesForEntity(Entity $entity): void
    {
        if (!$entity->hasId()) {
            return;
        }

        $cacheKey = $entity->getEntityType() . "\0" . $entity->getId();

        unset(
            $this->foreignEntityReadCache[$cacheKey],
            $this->targetListEntityCache[$cacheKey],
        );
    }

    private function resetRunLookupCaches(): void
    {
        $this->foreignEntityReadCache = [];
        $this->targetListEntityCache = [];
    }

    private function purgeSoftDeletedEntityIfAllowed(CoreEntity $entity): bool
    {
        $entityType = $entity->getEntityType();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if (!$entityDefs->hasAttribute(Attribute::DELETED)) {
            return true;
        }

        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($entityType)
            ->where([
                Attribute::ID => $entity->getId(),
                Attribute::DELETED => true,
            ])
            ->withDeleted()
            ->build();

        $deletedEntity = $this->entityManager
            ->getRDBRepository($entityType)
            ->clone($query)
            ->findOne();

        if (!$deletedEntity) {
            return true;
        }

        if (!$this->aclManager->checkEntityDelete($this->user, $deletedEntity)) {
            return false;
        }

        try {
            $this->systemRestriction->assertRemoval($deletedEntity);
        } catch (Restricted) {
            return false;
        }

        $this->entityManager
            ->getRDBRepository($entityType)
            ->deleteFromDb($entity->getId(), true);

        return true;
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

    private function isAdminOrSystem(): bool
    {
        return $this->user->isSystem() || $this->aclManager->checkAdmin($this->user);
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
