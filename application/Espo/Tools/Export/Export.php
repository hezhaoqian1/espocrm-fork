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

namespace Espo\Tools\Export;

use Espo\Core\ORM\Defs\AttributeParam;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\ORM\Defs\Params\AttributeParam as OrmAttributeParam;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Export\Collection as ExportCollection;
use Espo\Tools\Export\Processor\Params as ProcessorParams;
use Espo\ORM\Entity;
use Espo\ORM\BaseEntity;
use Espo\Entities\User;
use Espo\Entities\Attachment;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Collection;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;

use Closure;
use IteratorAggregate;
use RuntimeException;
use LogicException;
use stdClass;
use Throwable;
use Traversable;

class Export
{
    private const DEFAULT_FORMAT = 'csv';
    private const int FOREIGN_ACL_BATCH_SIZE = 200;
    private const int FOREIGN_ACL_DB_PAGE_SIZE = 1000;
    private const int FOREIGN_ACL_CACHE_LIMIT = 10000;

    /** @var ?Params */
    private ?Params $params = null;
    /** @var ?Collection<Entity> */
    private ?Collection $collection = null;
    private ?stdClass $aclMapData = null;

    public function __construct(
        private ProcessorFactory $processorFactory,
        private ProcessorParamsHandlerFactory $processorParamsHandlerFactory,
        private AdditionalFieldsLoaderFactory $additionalFieldsLoaderFactory,
        private SelectBuilderFactory $selectBuilderFactory,
        private RecordServiceFactory $recordServiceFactory,
        private Acl $acl,
        private EntityManager $entityManager,
        private Metadata $metadata,
        private FileStorageManager $fileStorageManager,
        private ListLoadProcessor $listLoadProcessor,
        private FieldUtil $fieldUtil,
        private User $user,
        private ApplierClassNameListProvider $applierClassNameListProvider
    ) {}

    public function setParams(Params $params): self
    {
        $this->params = $params;

        return $this;
    }

    /**
     * @param Collection<Entity> $collection
     */
    public function setCollection(Collection $collection): self
    {
        $this->collection = $collection;

        return $this;
    }

    /**
     * Run export.
     */
    public function run(): Result
    {
        if (!$this->params) {
            throw new LogicException("No params set.");
        }

        $this->aclMapData = null;

        $params = $this->params;

        $entityType = $params->getEntityType();
        $format = $params->getFormat() ?? self::DEFAULT_FORMAT;

        $processor = $this->processorFactory->create($format);

        $processorParams = $this->createProcessorParams($params)
            ->withAttributeList($this->getAttributeList($params))
            ->withFieldList($this->getFieldList($params));

        if ($this->processorParamsHandlerFactory->isCreatable($format)) {
            $processorParams = $this->processorParamsHandlerFactory
                ->create($format)
                ->handle($params, $processorParams);
        }

        $deniedForeignAttributeList = $this->collectDeniedForeignAttributeList($params, $processorParams);
        $restrictedForeignRelationMap = $this->buildRestrictedForeignRelationMap(
            $params,
            $processorParams,
            $deniedForeignAttributeList
        );
        $this->aclMapData = null;

        $requiredKeyAttributeList = [];
        $needsPerRowForeignLookup = false;

        foreach ($restrictedForeignRelationMap as $spec) {
            if (!$spec['unconditionallyDeny'] && $spec['keyAttribute'] !== null) {
                $needsPerRowForeignLookup = true;
                $requiredKeyAttributeList[] = $spec['keyAttribute'];
            }
        }

        $collection = $this->getCollection(
            $params,
            $requiredKeyAttributeList,
            $needsPerRowForeignLookup
        );

        $loaderParams = LoaderParams::create()
            ->withSelect($processorParams->getAttributeList());

        $recordService = $this->recordServiceFactory->createForUser($entityType, $this->user);

        $loader = $this->additionalFieldsLoaderFactory->isCreatable($format) ?
            $this->additionalFieldsLoaderFactory->create($format) : null;

        $exportCollection = $restrictedForeignRelationMap === [] && $deniedForeignAttributeList === [] ?
            new ExportCollection(
                collection: $collection,
                listLoadProcessor: $this->listLoadProcessor,
                loaderParams: $loaderParams,
                additionalFieldsLoader: $loader,
                recordService: $recordService,
                processorParams: $processorParams,
                applyAccessControl: $params->applyAccessControl(),
            ) :
            $this->createForeignAclExportCollection(
                collection: $collection,
                loaderParams: $loaderParams,
                additionalFieldsLoader: $loader,
                recordService: $recordService,
                processorParams: $processorParams,
                restrictedForeignRelationMap: $restrictedForeignRelationMap,
                deniedForeignAttributeList: $deniedForeignAttributeList,
                needsPerRowForeignLookup: $needsPerRowForeignLookup,
                applyAccessControl: $params->applyAccessControl(),
            );

        $stream = $processor->process($processorParams, $exportCollection);

        try {
            $mimeType = $this->metadata->get(['app', 'export', 'formatDefs', $format, 'mimeType']);

            /** @var Attachment $attachment */
            $attachment = $this->entityManager->getRepositoryByClass(Attachment::class)->getNew();

            $attachment
                ->setName($processorParams->getFileName())
                ->setRole(Attachment::ROLE_EXPORT_FILE)
                ->setType($mimeType)
                ->setSize($stream->getSize());

            $this->entityManager->saveEntity($attachment, [
                SaveOption::CREATED_BY_ID => $this->user->getId(),
            ]);

            try {
                $this->fileStorageManager->putStream($attachment, $stream);
            } catch (Throwable $e) {
                try {
                    $this->entityManager->removeEntity($attachment);
                } catch (Throwable) {
                    // Preserve the original storage failure exception.
                }

                throw $e;
            }
        } finally {
            $stream->close();
        }

        return new Result($attachment->getId());
    }

    private function createProcessorParams(Params $params): ProcessorParams
    {
        $fileName = $params->getFileName();
        $format = $params->getFormat() ?? self::DEFAULT_FORMAT;
        $entityType = $params->getEntityType();
        $attributeList = $params->getAttributeList() ?? [];
        $fieldList = $params->getFieldList();

        $fileExtension = $this->metadata->get(['app', 'export', 'formatDefs', $format, 'fileExtension']);

        if ($fileName !== null) {
            $fileName = trim($fileName);
        }

        $fileName = $fileName ?
            $fileName . '.' . $fileExtension :
            "Export_$entityType.$fileExtension";

        $processorParams = (new ProcessorParams($fileName, $attributeList, $fieldList))
            ->withName($params->getName())
            ->withEntityType($params->getEntityType());

        foreach ($params->getParamList() as $n) {
            $processorParams = $processorParams->withParam($n, $params->getParam($n));
        }

        return $processorParams;
    }

    private function getForeignAttributeType(Entity $entity, string $attribute): ?string
    {
        $defs = $this->entityManager->getDefs();
        $entityDefs = $defs->getEntity($entity->getEntityType());

        [$relation, $foreign] = str_contains($attribute, '_') ?
            explode('_', $attribute, 2) :
            [
                $this->getAttributeParam($entity, $attribute, OrmAttributeParam::RELATION),
                $this->getAttributeParam($entity, $attribute, 'foreign')
            ];

        if (!$relation) {
            return null;
        }

        if (!$foreign) {
            return null;
        }

        if (!is_string($foreign)) {
            return Entity::VARCHAR;
        }

        if (!$entityDefs->hasRelation($relation)) {
            return null;
        }

        if (!$entityDefs->getRelation($relation)->hasForeignEntityType()) {
            return null;
        }

        $entityType = $entityDefs->getRelation($relation)->getForeignEntityType();

        if (!$defs->hasEntity($entityType)) {
            return null;
        }

        $foreignEntityDefs = $defs->getEntity($entityType);

        if (!$foreignEntityDefs->hasAttribute($foreign)) {
            return null;
        }

        return $foreignEntityDefs->getAttribute($foreign)->getType();
    }

    private function checkAttributeIsAllowedForExport(
        Entity $entity,
        string $attribute,
        bool $exportAllFields = false,
        bool $applyAccessControl = false
    ): bool {
        $entityType = $entity->getEntityType();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if (!$entityDefs->hasAttribute($attribute) && (str_contains($attribute, '_') || str_contains($attribute, '.'))) {
            if (!$this->checkForeignReferenceAttributeIsAllowedForExport($entityType, $attribute, $applyAccessControl)) {
                return false;
            }
        } else if ($this->isDeclaredForeignAttribute($entityType, $attribute)) {
            if (!$this->checkDeclaredForeignAttributeIsAllowedForExport($entity, $attribute, $applyAccessControl)) {
                return false;
            }
        }

        $type = $entity->getAttributeType($attribute);

        if ($type === Entity::FOREIGN || str_contains($attribute, '_')) {
            $type = $this->getForeignAttributeType($entity, $attribute) ?? $type;
        }

        if ($type === Entity::PASSWORD) {
            return false;
        }

        if ($this->getAttributeParam($entity, $attribute, AttributeParam::NOT_EXPORTABLE)) {
            return false;
        }

        if (!$exportAllFields) {
            return true;
        }

        if ($this->getAttributeParam($entity, $attribute, AttributeParam::IS_LINK_MULTIPLE_ID_LIST)) {
            return false;
        }

        if ($this->getAttributeParam($entity, $attribute, AttributeParam::IS_LINK_MULTIPLE_NAME_MAP)) {
            return false;
        }

        // Revise.
        if ($this->getAttributeParam($entity, $attribute, 'isLinkStub')) {
            return false;
        }

        return true;
    }

    private function isDeclaredForeignAttribute(string $entityType, string $attribute): bool
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if (!$entityDefs->hasAttribute($attribute)) {
            return false;
        }

        $attributeDefs = $entityDefs->getAttribute($attribute);

        if ($attributeDefs->getType() === Entity::FOREIGN) {
            return true;
        }

        return
            $attributeDefs->hasParam(OrmAttributeParam::RELATION) &&
            $attributeDefs->hasParam(OrmAttributeParam::FOREIGN);
    }

    private function checkDeclaredForeignAttributeIsAllowedForExport(
        Entity $entity,
        string $attribute,
        bool $applyAccessControl
    ): bool {
        $entityType = $entity->getEntityType();
        $relation = $this->getAttributeParam($entity, $attribute, OrmAttributeParam::RELATION);
        $foreign = $this->getAttributeParam($entity, $attribute, OrmAttributeParam::FOREIGN);

        if (!is_string($relation) || $relation === '') {
            return false;
        }

        $defs = $this->entityManager->getDefs();
        $entityDefs = $defs->getEntity($entityType);

        if (!$entityDefs->hasRelation($relation)) {
            return false;
        }

        $relationDefs = $entityDefs->getRelation($relation);

        if (!$relationDefs->hasForeignEntityType()) {
            return false;
        }

        $foreignEntityType = $relationDefs->getForeignEntityType();

        if (!$defs->hasEntity($foreignEntityType)) {
            return false;
        }

        $foreignEntityDefs = $defs->getEntity($foreignEntityType);

        $foreignAttributeList = [];

        if (is_string($foreign)) {
            if ($foreign === '') {
                return false;
            }

            $foreignAttributeList = [$foreign];
        } else if (is_array($foreign)) {
            foreach ($foreign as $part) {
                if (!is_string($part)) {
                    return false;
                }

                if ($foreignEntityDefs->hasAttribute($part)) {
                    $foreignAttributeList[] = $part;
                } else if (preg_match('/[A-Za-z0-9]/', $part) === 1) {
                    return false;
                }
            }
        }

        if ($foreignAttributeList === []) {
            return false;
        }

        return $this->checkForeignAttributesAreAllowedForExport(
            $entityType,
            $relation,
            $foreignAttributeList,
            $applyAccessControl
        );
    }

    private function checkForeignReferenceAttributeIsAllowedForExport(
        string $entityType,
        string $attribute,
        bool $applyAccessControl
    ): bool {
        $isDot = str_contains($attribute, '.');
        $separator = $isDot ? '.' : '_';

        [$relation, $foreign] = explode($separator, $attribute, 2);

        if ($relation === '' || $foreign === '') {
            return !$isDot;
        }

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if (!$entityDefs->hasRelation($relation)) {
            return !$isDot;
        }

        return $this->checkForeignAttributesAreAllowedForExport(
            $entityType,
            $relation,
            [$foreign],
            $applyAccessControl
        );
    }

    /**
     * @param string[] $foreignAttributeList
     */
    private function checkForeignAttributesAreAllowedForExport(
        string $entityType,
        string $relation,
        array $foreignAttributeList,
        bool $applyAccessControl
    ): bool {
        $defs = $this->entityManager->getDefs();
        $entityDefs = $defs->getEntity($entityType);

        if (!$entityDefs->hasRelation($relation)) {
            return false;
        }

        if ($applyAccessControl) {
            if (!$this->acl->checkLink($entityType, $relation)) {
                return false;
            }

            if ($entityDefs->hasField($relation) && !$this->acl->checkField($entityType, $relation)) {
                return false;
            }
        }

        $relationDefs = $entityDefs->getRelation($relation);

        if (!$this->isSupportedForeignRelation($relationDefs)) {
            return false;
        }

        $foreignEntityType = $relationDefs->getForeignEntityType();

        if (!$defs->hasEntity($foreignEntityType)) {
            return false;
        }

        if ($applyAccessControl && !$this->hasForeignScopeReadAccess($foreignEntityType)) {
            return false;
        }

        $foreignAttributeListToSkip = $applyAccessControl ?
            $this->acl->getScopeForbiddenAttributeList($foreignEntityType) :
            $this->acl->getScopeRestrictedAttributeList($foreignEntityType, [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
            ]);

        $foreignEntityDefs = $defs->getEntity($foreignEntityType);

        foreach ($foreignAttributeList as $foreign) {
            if ($foreign === Attribute::DELETED) {
                return false;
            }

            if (in_array($foreign, $foreignAttributeListToSkip, true)) {
                return false;
            }

            if (!$foreignEntityDefs->hasAttribute($foreign)) {
                return false;
            }

            $foreignAttributeDefs = $foreignEntityDefs->getAttribute($foreign);

            if ($foreignAttributeDefs->getType() === Entity::PASSWORD) {
                return false;
            }

            if ($foreignAttributeDefs->getParam(AttributeParam::NOT_EXPORTABLE)) {
                return false;
            }
        }

        return true;
    }

    private function checkForeignFieldIsAllowedForExport(
        string $entityType,
        string $field,
        bool $applyAccessControl
    ): bool {
        $isDot = str_contains($field, '.');
        $separator = $isDot ? '.' : '_';

        [$relation, $foreignField] = explode($separator, $field, 2);

        if ($relation === '' || $foreignField === '') {
            return !$isDot;
        }

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if (!$entityDefs->hasRelation($relation)) {
            return !$isDot;
        }

        return $this->checkForeignFieldTargetIsAllowedForExport(
            $entityType,
            $relation,
            $foreignField,
            $applyAccessControl
        );
    }

    private function checkForeignFieldTargetIsAllowedForExport(
        string $entityType,
        string $relation,
        string $foreignField,
        bool $applyAccessControl
    ): bool {
        $defs = $this->entityManager->getDefs();
        $entityDefs = $defs->getEntity($entityType);

        if (!$entityDefs->hasRelation($relation)) {
            return false;
        }

        if ($applyAccessControl) {
            if (!$this->acl->checkLink($entityType, $relation)) {
                return false;
            }

            if ($entityDefs->hasField($relation) && !$this->acl->checkField($entityType, $relation)) {
                return false;
            }
        }

        $relationDefs = $entityDefs->getRelation($relation);

        if (!$this->isSupportedForeignRelation($relationDefs)) {
            return false;
        }

        $foreignEntityType = $relationDefs->getForeignEntityType();

        if (!$defs->hasEntity($foreignEntityType)) {
            return false;
        }

        if ($applyAccessControl && !$this->hasForeignScopeReadAccess($foreignEntityType)) {
            return false;
        }

        if ($foreignField === Attribute::DELETED) {
            return false;
        }

        if ($applyAccessControl) {
            if (!$this->acl->checkField($foreignEntityType, $foreignField)) {
                return false;
            }
        } else {
            $restrictedFieldList = $this->acl->getScopeRestrictedFieldList($foreignEntityType, [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
            ]);

            if (in_array($foreignField, $restrictedFieldList, true)) {
                return false;
            }
        }

        $foreignEntityDefs = $defs->getEntity($foreignEntityType);

        if ($foreignField === Attribute::ID) {
            return true;
        }

        if (!$foreignEntityDefs->hasField($foreignField)) {
            return false;
        }

        $foreignFieldDefs = $foreignEntityDefs->getField($foreignField);

        if ($foreignFieldDefs->getType() === FieldType::PASSWORD) {
            return false;
        }

        if ($foreignFieldDefs->getParam('exportDisabled')) {
            return false;
        }

        return true;
    }

    /**
     * @param string[] $requiredKeyAttributeList
     * @return Collection<Entity>
     */
    private function getCollection(
        Params $params,
        array $requiredKeyAttributeList = [],
        bool $useBufferedPaging = false
    ): Collection {
        if ($this->collection) {
            return $this->collection;
        }

        $entityType = $params->getEntityType();

        $searchParams = $this->prepareSearchParams($params);

        if ($requiredKeyAttributeList !== []) {
            $select = $searchParams->getSelect();

            if ($select !== null && $select !== ['*']) {
                $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
                $added = false;

                foreach ($requiredKeyAttributeList as $keyAttr) {
                    if ($entityDefs->hasAttribute($keyAttr) && !in_array($keyAttr, $select, true)) {
                        $select[] = $keyAttr;
                        $added = true;
                    }
                }

                if ($added) {
                    $searchParams = $searchParams->withSelect($select);
                }
            }
        }

        $builder = $this->selectBuilderFactory
            ->create()
            ->forUser($this->user)
            ->from($entityType)
            ->withAdditionalApplierClassNameList(
                $this->applierClassNameListProvider->get($entityType)
            )
            ->withSearchParams($searchParams);

        if ($params->applyAccessControl()) {
            $builder->withStrictAccessControl();
        }

        $query = $builder->build();

        if ($useBufferedPaging) {
            return $this->createPagedCollection($entityType, $query);
        }

        /** @var Collection<Entity> */
        return $this->entityManager
            ->getRDBRepository($entityType)
            ->clone($query)
            ->sth()
            ->find();
    }

    private function prepareSearchParams(Params $params): SearchParams
    {
        $entityType = $params->getEntityType();
        $searchParams = $params->getSearchParams();

        if ($this->metadata->get(['recordDefs', $entityType, 'forceSelectAllAttributes'])) {
            return $searchParams->withSelect(['*']);
        }

        $select = $searchParams->getSelect();

        if (!$select || in_array('*', $select, true)) {
            return $searchParams->withSelect(['*']);
        }

        /** @var string[] $mandatoryAttributeList */
        $mandatoryAttributeList = $this->metadata->get(['recordDefs', $entityType, 'mandatoryAttributeList']) ?? [];

        if ($mandatoryAttributeList === []) {
            return $searchParams;
        }

        $select = array_values(
            array_unique(
                array_merge($select, $mandatoryAttributeList)
            )
        );

        return $searchParams->withSelect($select);
    }

    /**
     * Fetch records in bounded buffered pages so each DB statement closes completely
     * before per-row foreign ACL lookup queries execute on the same connection.
     *
     * @return Collection<Entity>
     */
    private function createPagedCollection(string $entityType, Select $query): Collection
    {
        $entityManager = $this->entityManager;
        $pageSize = self::FOREIGN_ACL_DB_PAGE_SIZE;

        /** @var Collection<Entity> */
        return new class($entityManager, $entityType, $query, $pageSize) implements Collection, IteratorAggregate {
            public function __construct(
                private EntityManager $entityManager,
                private string $entityType,
                private Select $query,
                private int $pageSize,
            ) {}

            /**
             * @return Traversable<int, Entity>
             */
            public function getIterator(): Traversable
            {
                $baseOffset = max(0, $this->query->getOffset() ?? 0);
                $maxLimit = $this->query->getLimit();

                if ($maxLimit !== null && $maxLimit <= 0) {
                    return;
                }

                $effectiveQuery = $this->query;
                $hasIdAttribute = $this->entityManager
                    ->getDefs()
                    ->getEntity($this->entityType)
                    ->hasAttribute(Attribute::ID);

                if ($effectiveQuery->getOrder() === [] && $hasIdAttribute) {
                    $effectiveQuery = OrmSelectBuilder::create()
                        ->clone($effectiveQuery)
                        ->order(Attribute::ID, Select::ORDER_ASC)
                        ->build();
                }

                $keysetDirection = null;

                if ($baseOffset === 0 && $hasIdAttribute) {
                    $orderList = $effectiveQuery->getOrder();

                    if (count($orderList) === 1) {
                        $orderItem = $orderList[0];
                        $orderExpr = $orderItem->getExpression()->getValue();
                        $fromAlias = $effectiveQuery->getFromAlias();

                        $isIdOrder =
                            $orderExpr === Attribute::ID ||
                            $orderExpr === $this->entityType . '.' . Attribute::ID ||
                            ($fromAlias !== null && $orderExpr === $fromAlias . '.' . Attribute::ID);

                        if ($isIdOrder) {
                            $keysetDirection = $orderItem->getDirection();
                        }
                    }
                }

                $fetched = 0;
                $lastId = null;

                while (true) {
                    $limit = $this->pageSize;

                    if ($maxLimit !== null) {
                        $remaining = $maxLimit - $fetched;

                        if ($remaining <= 0) {
                            break;
                        }

                        $limit = min($limit, $remaining);
                    }

                    $selectBuilder = $this->entityManager
                        ->getRDBRepository($this->entityType)
                        ->clone($effectiveQuery);

                    if ($keysetDirection !== null) {
                        if ($lastId !== null) {
                            $operator = $keysetDirection === Select::ORDER_DESC ? '<' : '>';
                            $selectBuilder = $selectBuilder->where([Attribute::ID . $operator => $lastId]);
                        }

                        $page = $selectBuilder
                            ->limit(0, $limit)
                            ->find();
                    } else {
                        $page = $selectBuilder
                            ->limit($baseOffset + $fetched, $limit)
                            ->find();
                    }

                    $count = 0;
                    $pageLastId = null;

                    foreach ($page as $entity) {
                        $count++;

                        if ($entity->hasId()) {
                            $pageLastId = $entity->getId();
                        }

                        yield $entity;
                    }

                    $fetched += $count;

                    if ($count < $limit) {
                        break;
                    }

                    if ($keysetDirection !== null) {
                        if ($pageLastId === null || $pageLastId === $lastId) {
                            break;
                        }

                        $lastId = $pageLastId;
                    }
                }
            }

            /**
             * @return stdClass[]
             */
            public function getValueMapList(): array
            {
                $list = [];

                foreach ($this as $entity) {
                    $list[] = $entity->getValueMap();
                }

                return $list;
            }
        };
    }

    /**
     * @return string[]
     */
    private function getAttributeList(Params $params): array
    {
        $list = [];

        $entityType = $params->getEntityType();

        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entityType);

        $attributeListToSkip = $params->applyAccessControl() ?
            $this->acl->getScopeForbiddenAttributeList($entityType) :
            $this->acl->getScopeRestrictedAttributeList($entityType, [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
            ]);

        $attributeListToSkip[] = Attribute::DELETED;

        $initialAttributeList = $params->getAttributeList();

        if (
            $params->getAttributeList() === null &&
            $params->getFieldList() !== null
        ) {
            $initialAttributeList = $this->getAttributeListFromFieldList($params);
        }

        if (
            $params->getAttributeList() === null &&
            $params->getFieldList() === null
        ) {
            $initialAttributeList = $entityDefs->getAttributeNameList();
        }

        assert($initialAttributeList !== null);

        $seed = $this->entityManager->getNewEntity($entityType);

        foreach ($initialAttributeList as $attribute) {
            if (in_array($attribute, $attributeListToSkip)) {
                continue;
            }

            if (
                !$this->checkAttributeIsAllowedForExport(
                    $seed,
                    $attribute,
                    $params->allFields(),
                    $params->applyAccessControl()
                )
            ) {
                continue;
            }

            $list[] = $attribute;
        }

        return $list;
    }

    /**
     * @return string[]
     * @throws RuntimeException
     */
    private function getAttributeListFromFieldList(Params $params): array
    {
        $entityType = $params->getEntityType();

        $fieldList = $params->getFieldList();

        if ($fieldList === null) {
            throw new RuntimeException();
        }

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $applyAccessControl = $params->applyAccessControl();

        $attributeList = [];

        foreach ($fieldList as $field) {
            if (!$entityDefs->hasField($field) && (str_contains($field, '_') || str_contains($field, '.'))) {
                $expanded = $this->expandForeignFieldAttributes($entityType, $field, $applyAccessControl);

                if ($expanded !== null) {
                    $attributeList = array_merge($attributeList, $expanded);

                    continue;
                }
            }

            $attributeList = array_merge(
                $attributeList,
                $this->fieldUtil->getAttributeList($entityType, $field)
            );
        }

        return $attributeList;
    }

    /**
     * Expand a foreign field reference (e.g. `account_billingAddress`, `account.billingAddress`)
     * on a `belongsTo` or `hasOne` relation into its prefixed foreign attributes.
     *
     * @return ?string[] Returns null when $field does not reference a valid belongsTo/hasOne foreign field;
     *                   returns [] when the referenced foreign field is not allowed for export.
     */
    private function expandForeignFieldAttributes(
        string $entityType,
        string $field,
        bool $applyAccessControl
    ): ?array {
        $isDot = str_contains($field, '.');
        $separator = $isDot ? '.' : '_';

        [$relation, $foreignField] = explode($separator, $field, 2);

        if ($relation === '' || $foreignField === '') {
            return null;
        }

        $defs = $this->entityManager->getDefs();
        $entityDefs = $defs->getEntity($entityType);

        if (!$entityDefs->hasRelation($relation)) {
            return null;
        }

        $relationDefs = $entityDefs->getRelation($relation);

        if (!$this->isSupportedForeignRelation($relationDefs)) {
            return null;
        }

        $foreignEntityType = $relationDefs->getForeignEntityType();

        if (!$defs->hasEntity($foreignEntityType)) {
            return null;
        }

        if (!$this->checkForeignFieldTargetIsAllowedForExport($entityType, $relation, $foreignField, $applyAccessControl)) {
            return [];
        }

        if ($foreignField === Attribute::ID) {
            return [$relation . $separator . Attribute::ID];
        }

        $foreignEntityDefs = $defs->getEntity($foreignEntityType);

        if (!$foreignEntityDefs->hasField($foreignField)) {
            return null;
        }

        $foreignAttributeList = $this->fieldUtil->getAttributeList($foreignEntityType, $foreignField);

        if ($foreignAttributeList === [] && $foreignEntityDefs->hasAttribute($foreignField)) {
            $foreignAttributeList = [$foreignField];
        }

        return array_map(
            static fn (string $foreignAttribute): string => $relation . $separator . $foreignAttribute,
            $foreignAttributeList
        );
    }

    /**
     * Resolve raw prefixed foreign attributes for a foreign field reference
     * (e.g. `account_billingAddress`, `account.billingAddress`) on a `belongsTo` or `hasOne` relation
     * without applying ACL filtering.
     *
     * @return ?string[] Returns null when $field does not reference a valid belongsTo/hasOne foreign field/attribute.
     */
    private function resolveForeignFieldAttributeList(string $entityType, string $field): ?array
    {
        $isDot = str_contains($field, '.');
        $separator = $isDot ? '.' : '_';

        [$relation, $foreignField] = explode($separator, $field, 2);

        if ($relation === '' || $foreignField === '') {
            return null;
        }

        $defs = $this->entityManager->getDefs();
        $entityDefs = $defs->getEntity($entityType);

        if (!$entityDefs->hasRelation($relation)) {
            return null;
        }

        $relationDefs = $entityDefs->getRelation($relation);

        if (!$this->isSupportedForeignRelation($relationDefs)) {
            return null;
        }

        $foreignEntityType = $relationDefs->getForeignEntityType();

        if (!$defs->hasEntity($foreignEntityType)) {
            return null;
        }

        if ($foreignField === Attribute::ID) {
            return [$relation . $separator . Attribute::ID];
        }

        $foreignEntityDefs = $defs->getEntity($foreignEntityType);

        if ($foreignEntityDefs->hasField($foreignField)) {
            $foreignAttributeList = $this->fieldUtil->getAttributeList($foreignEntityType, $foreignField);

            if ($foreignAttributeList === [] && $foreignEntityDefs->hasAttribute($foreignField)) {
                $foreignAttributeList = [$foreignField];
            }

            if ($foreignAttributeList !== []) {
                return array_map(
                    static fn (string $foreignAttribute): string => $relation . $separator . $foreignAttribute,
                    $foreignAttributeList
                );
            }
        }

        if ($foreignEntityDefs->hasAttribute($foreignField)) {
            return [$relation . $separator . $foreignField];
        }

        return null;
    }

    /**
     * Collect declared foreign attributes associated with a local field.
     *
     * @return string[]
     */
    private function getLocalFieldDeclaredForeignAttributes(string $entityType, string $field): array
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if (!$entityDefs->hasField($field)) {
            return [];
        }

        $candidates = $this->fieldUtil->getAttributeList($entityType, $field);
        $fieldType = $entityDefs->getField($field)->getType();

        if ($fieldType === FieldType::LINK || $fieldType === FieldType::LINK_ONE) {
            $nameAttribute = $field . 'Name';

            if (!in_array($nameAttribute, $candidates, true)) {
                $candidates[] = $nameAttribute;
            }
        }

        if ($fieldType === FieldType::FOREIGN && !in_array($field, $candidates, true)) {
            $candidates[] = $field;
        }

        $result = [];

        foreach ($candidates as $attribute) {
            if ($this->isDeclaredForeignAttribute($entityType, $attribute)) {
                $result[] = $attribute;
            }
        }

        return $result;
    }

    /**
     * @return ?string[]
     */
    private function getFieldList(Params $params): ?array
    {
        $entityType = $params->getEntityType();
        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entityType);

        $fieldList = $params->getFieldList();

        if ($params->allFields()) {
            $fieldList = $entityDefs->getFieldNameList();

            array_unshift($fieldList, 'id');
        }

        if ($fieldList === null) {
            return null;
        }

        $applyAccessControl = $params->applyAccessControl();
        $seed = $this->entityManager->getNewEntity($entityType);

        foreach ($fieldList as $i => $field) {
            if ($field === 'id') {
                continue;
            }

            if ($entityDefs->hasField($field)) {
                $fieldDefs = $entityDefs->getField($field);

                if ($fieldDefs->getParam('exportDisabled')) {
                    unset($fieldList[$i]);

                    continue;
                }

                $fieldType = $fieldDefs->getType();

                if (
                    $params->allFields() &&
                    in_array($fieldType, [FieldType::LINK_MULTIPLE, FieldType::ATTACHMENT_MULTIPLE], true)
                ) {
                    unset($fieldList[$i]);

                    continue;
                }

                if ($fieldType === FieldType::FOREIGN) {
                    $link = $fieldDefs->getParam('link');
                    $foreignField = $fieldDefs->getParam('field');

                    if (
                        !is_string($link) ||
                        $link === '' ||
                        !is_string($foreignField) ||
                        $foreignField === '' ||
                        !$this->checkForeignFieldTargetIsAllowedForExport(
                            $entityType,
                            $link,
                            $foreignField,
                            $applyAccessControl
                        ) ||
                        (
                            $this->isDeclaredForeignAttribute($entityType, $field) &&
                            !$this->checkDeclaredForeignAttributeIsAllowedForExport($seed, $field, $applyAccessControl)
                        )
                    ) {
                        unset($fieldList[$i]);
                    }

                    continue;
                }

                if ($fieldType === FieldType::LINK || $fieldType === FieldType::LINK_ONE) {
                    $nameAttribute = $field . 'Name';

                    if (
                        $this->isDeclaredForeignAttribute($entityType, $nameAttribute) &&
                        !$this->checkDeclaredForeignAttributeIsAllowedForExport($seed, $nameAttribute, $applyAccessControl)
                    ) {
                        unset($fieldList[$i]);

                        continue;
                    }
                }

                $localDeclaredForeignAttrs = $this->getLocalFieldDeclaredForeignAttributes($entityType, $field);

                if ($localDeclaredForeignAttrs !== []) {
                    $hasAllowedForeignAttr = false;

                    foreach ($localDeclaredForeignAttrs as $declaredForeignAttr) {
                        if (
                            $this->checkDeclaredForeignAttributeIsAllowedForExport(
                                $seed,
                                $declaredForeignAttr,
                                $applyAccessControl
                            )
                        ) {
                            $hasAllowedForeignAttr = true;

                            break;
                        }
                    }

                    if (!$hasAllowedForeignAttr) {
                        unset($fieldList[$i]);
                    }
                }

                continue;
            }

            if (str_contains($field, '_') || str_contains($field, '.')) {
                if (!$this->checkForeignFieldIsAllowedForExport($entityType, $field, $applyAccessControl)) {
                    unset($fieldList[$i]);

                    continue;
                }

                $expanded = $this->expandForeignFieldAttributes($entityType, $field, $applyAccessControl);

                if ($expanded !== null && $expanded !== []) {
                    $hasAllowedAttribute = false;

                    foreach ($expanded as $expandedAttribute) {
                        if (
                            $this->checkAttributeIsAllowedForExport(
                                $seed,
                                $expandedAttribute,
                                $params->allFields(),
                                $applyAccessControl
                            )
                        ) {
                            $hasAllowedAttribute = true;

                            break;
                        }
                    }

                    if (!$hasAllowedAttribute) {
                        unset($fieldList[$i]);
                    }
                }
            }
        }

        if ($applyAccessControl) {
            $fieldList = array_filter($fieldList, function ($item) use ($entityType) {
                return $this->acl->checkField($entityType, $item);
            });
        } else {
            $restrictedFieldList = $this->acl->getScopeRestrictedFieldList($entityType, [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
            ]);

            $fieldList = array_filter($fieldList, static function ($item) use ($restrictedFieldList) {
                return !in_array($item, $restrictedFieldList);
            });
        }

        return array_values($fieldList);
    }

    private function getAttributeParam(Entity $entity, string $attribute, string $param): mixed
    {
        if ($entity instanceof BaseEntity) {
            return $entity->getAttributeParam($attribute, $param);
        }

        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entity->getEntityType());

        if (!$entityDefs->hasAttribute($attribute)) {
            return null;
        }

        return $entityDefs->getAttribute($attribute)->getParam($param);
    }

    private function isSupportedForeignRelation(RelationDefs $relationDefs): bool
    {
        return
            ($relationDefs->isBelongsTo() || $relationDefs->isHasOne()) &&
            $relationDefs->hasForeignEntityType();
    }

    private function isBooleanScopeGranted(string $scope): bool
    {
        if ($this->aclMapData === null) {
            $this->aclMapData = $this->acl->getMapData();
        }

        $table = $this->aclMapData->table ?? null;

        if (!$table instanceof stdClass) {
            return false;
        }

        return ($table->$scope ?? null) === true;
    }

    private function hasForeignScopeReadAccess(string $foreignEntityType): bool
    {
        if (!$this->acl->tryCheck($foreignEntityType, Table::ACTION_READ)) {
            return false;
        }

        try {
            $level = $this->acl->getLevel($foreignEntityType, Table::ACTION_READ);
        } catch (NotImplemented) {
            return false;
        }

        if ($level !== Table::LEVEL_NO && $level !== '') {
            return true;
        }

        if ($level === Table::LEVEL_NO) {
            return $this->isBooleanScopeGranted($foreignEntityType);
        }

        return false;
    }

    private function hasForeignScopeFullReadAccess(string $foreignEntityType): bool
    {
        if (!$this->acl->tryCheck($foreignEntityType, Table::ACTION_READ)) {
            return false;
        }

        try {
            $level = $this->acl->getLevel($foreignEntityType, Table::ACTION_READ);
        } catch (NotImplemented) {
            return false;
        }

        if (in_array($level, [Table::LEVEL_ALL, Table::LEVEL_YES], true)) {
            return true;
        }

        if ($level === Table::LEVEL_NO) {
            return $this->isBooleanScopeGranted($foreignEntityType);
        }

        return false;
    }

    /**
     * Collect foreign attributes (declared or referenced via `rel_attr` / `rel.attr`) that were
     * requested or implied by export params/fields but disallowed for export, so they are
     * unconditionally cleared on every yielded entity (including dynamic foreign attributes absent
     * from BaseEntity::getAttributeList()).
     *
     * @return string[]
     */
    private function collectDeniedForeignAttributeList(Params $params, ProcessorParams $processorParams): array
    {
        $entityType = $params->getEntityType();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $applyAccessControl = $params->applyAccessControl();
        $allFields = $params->allFields();
        $seed = $this->entityManager->getNewEntity($entityType);

        $localAttributeListToSkip = $applyAccessControl ?
            $this->acl->getScopeForbiddenAttributeList($entityType) :
            $this->acl->getScopeRestrictedAttributeList($entityType, [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
            ]);
        $localAttributeListToSkip[] = Attribute::DELETED;

        $allowedMap = array_fill_keys($processorParams->getAttributeList(), true);

        /** @var array<string, true> $deniedMap */
        $deniedMap = [];

        $recordIfDisallowed = function (string $attribute) use (
            $entityType,
            $seed,
            $allFields,
            $applyAccessControl,
            $localAttributeListToSkip,
            $allowedMap,
            &$deniedMap,
        ): void {
            if (isset($allowedMap[$attribute])) {
                return;
            }

            if ($this->resolveForeignAttributeRelation($entityType, $attribute) === null) {
                return;
            }

            if (
                in_array($attribute, $localAttributeListToSkip, true) ||
                !$this->checkAttributeIsAllowedForExport($seed, $attribute, $allFields, $applyAccessControl)
            ) {
                $deniedMap[$attribute] = true;
            }
        };

        $requestedAttributeList = $params->getAttributeList();

        if ($requestedAttributeList !== null) {
            foreach ($requestedAttributeList as $attribute) {
                $recordIfDisallowed($attribute);
            }
        }

        $requestedFieldList = $params->getFieldList();

        if ($allFields) {
            $requestedFieldList = $entityDefs->getFieldNameList();

            foreach ($entityDefs->getAttributeNameList() as $attribute) {
                if ($this->isDeclaredForeignAttribute($entityType, $attribute)) {
                    $recordIfDisallowed($attribute);
                }
            }
        }

        if ($requestedFieldList !== null) {
            foreach ($requestedFieldList as $field) {
                if ($entityDefs->hasField($field)) {
                    foreach ($this->getLocalFieldDeclaredForeignAttributes($entityType, $field) as $attr) {
                        $recordIfDisallowed($attr);
                    }

                    continue;
                }

                if (str_contains($field, '_') || str_contains($field, '.')) {
                    $fieldAllowed = $this->checkForeignFieldIsAllowedForExport($entityType, $field, $applyAccessControl);
                    $resolved = $this->resolveForeignFieldAttributeList($entityType, $field);

                    if ($resolved !== null) {
                        foreach ($resolved as $attr) {
                            if (!$fieldAllowed && !isset($allowedMap[$attr])) {
                                $deniedMap[$attr] = true;
                            } else {
                                $recordIfDisallowed($attr);
                            }
                        }
                    } else if (!$fieldAllowed && !isset($allowedMap[$field])) {
                        $deniedMap[$field] = true;
                    } else {
                        $recordIfDisallowed($field);
                    }
                }
            }
        }

        return array_keys($deniedMap);
    }

    /**
     * Build a map of exported foreign relations whose foreign scope has restricted read ACL
     * (not `LEVEL_ALL` / `LEVEL_YES`), requiring per-record `checkEntityRead` verification.
     *
     * @param string[] $deniedForeignAttributeList
     * @return array<string, array{
     *     foreignEntityType: string,
     *     keyAttribute: ?string,
     *     attributes: string[],
     *     unconditionallyDeny: bool,
     * }>
     */
    private function buildRestrictedForeignRelationMap(
        Params $params,
        ProcessorParams $processorParams,
        array $deniedForeignAttributeList = [],
    ): array {
        if (!$params->applyAccessControl()) {
            return [];
        }

        $entityType = $params->getEntityType();
        $defs = $this->entityManager->getDefs();
        $entityDefs = $defs->getEntity($entityType);
        $deniedMap = array_fill_keys($deniedForeignAttributeList, true);

        $candidateAttributeList = $processorParams->getAttributeList();

        foreach ($processorParams->getFieldList() ?? [] as $field) {
            if ($entityDefs->hasField($field)) {
                foreach ($this->getLocalFieldDeclaredForeignAttributes($entityType, $field) as $attr) {
                    $candidateAttributeList[] = $attr;
                }

                continue;
            }

            if (str_contains($field, '_') || str_contains($field, '.')) {
                $expanded = $this->expandForeignFieldAttributes($entityType, $field, true);

                if ($expanded !== null) {
                    foreach ($expanded as $attr) {
                        $candidateAttributeList[] = $attr;
                    }
                }
            }
        }

        $map = [];

        foreach ($candidateAttributeList as $attribute) {
            if (isset($deniedMap[$attribute])) {
                continue;
            }

            $relation = $this->resolveForeignAttributeRelation($entityType, $attribute);

            if ($relation === null || !$entityDefs->hasRelation($relation)) {
                continue;
            }

            $relationDefs = $entityDefs->getRelation($relation);

            if (!$relationDefs->hasForeignEntityType()) {
                continue;
            }

            $foreignEntityType = $relationDefs->getForeignEntityType();

            if (!$defs->hasEntity($foreignEntityType)) {
                continue;
            }

            if ($this->hasForeignScopeFullReadAccess($foreignEntityType)) {
                continue;
            }

            if (!isset($map[$relation])) {
                $keyAttribute = null;

                if ($relationDefs->isBelongsTo()) {
                    $candidateKey = $relationDefs->hasKey() ? $relationDefs->getKey() : $relation . 'Id';

                    if ($entityDefs->hasAttribute($candidateKey)) {
                        $keyAttribute = $candidateKey;
                    }
                } else if ($relationDefs->isHasOne()) {
                    $candidateKey = $relation . 'Id';

                    if ($entityDefs->hasAttribute($candidateKey)) {
                        $keyAttribute = $candidateKey;
                    }
                }

                $map[$relation] = [
                    'foreignEntityType' => $foreignEntityType,
                    'keyAttribute' => $keyAttribute,
                    'attributes' => [],
                    'unconditionallyDeny' =>
                        $keyAttribute === null ||
                        !$this->hasForeignScopeReadAccess($foreignEntityType),
                ];
            }

            if (!in_array($attribute, $map[$relation]['attributes'], true)) {
                $map[$relation]['attributes'][] = $attribute;
            }
        }

        return $map;
    }

    private function resolveForeignAttributeRelation(string $entityType, string $attribute): ?string
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if ($this->isDeclaredForeignAttribute($entityType, $attribute)) {
            $relation = $entityDefs->getAttribute($attribute)->getParam(OrmAttributeParam::RELATION);

            return is_string($relation) && $relation !== '' ? $relation : null;
        }

        if (!$entityDefs->hasAttribute($attribute) && (str_contains($attribute, '_') || str_contains($attribute, '.'))) {
            $separator = str_contains($attribute, '.') ? '.' : '_';
            [$relation, $foreign] = explode($separator, $attribute, 2);

            if ($relation !== '' && $foreign !== '') {
                return $relation;
            }
        }

        return null;
    }

    /**
     * Wrap the export collection with bounded batched foreign-entity ACL prefetching and
     * per-row foreign attribute scrubbing for restricted foreign scopes (`team`/`own`/etc.)
     * and unconditionally denied foreign attributes.
     *
     * @param Collection<Entity> $collection
     * @param RecordService<Entity> $recordService
     * @param array<string, array{
     *     foreignEntityType: string,
     *     keyAttribute: ?string,
     *     attributes: string[],
     *     unconditionallyDeny: bool,
     * }> $restrictedForeignRelationMap
     * @param string[] $deniedForeignAttributeList
     */
    private function createForeignAclExportCollection(
        Collection $collection,
        LoaderParams $loaderParams,
        ?AdditionalFieldsLoader $additionalFieldsLoader,
        RecordService $recordService,
        ProcessorParams $processorParams,
        array $restrictedForeignRelationMap,
        array $deniedForeignAttributeList = [],
        bool $needsPerRowForeignLookup = true,
        bool $applyAccessControl = true,
    ): ExportCollection {
        /** @var array<string, array<string, bool>> $foreignReadCache */
        $foreignReadCache = [];
        /** @var array<string, ?string> $currentRowForeignIds */
        $currentRowForeignIds = [];
        /** @var array<string, string[]> $currentBatchIdsByType */
        $currentBatchIdsByType = [];

        /**
         * @param Entity[] $batch
         * @return array<int, array<string, ?string>>
         */
        $prefetchBatch = function (array $batch) use (
            &$foreignReadCache,
            &$currentBatchIdsByType,
            $restrictedForeignRelationMap,
        ): array {
            /** @var array<int, array<string, ?string>> $batchForeignIds */
            $batchForeignIds = [];
            /** @var array<string, array<string, true>> $batchIdsByType */
            $batchIdsByType = [];
            /** @var array<string, array<string, true>> $idsToFetchByType */
            $idsToFetchByType = [];

            foreach ($batch as $idx => $entity) {
                $rowIds = [];

                foreach ($restrictedForeignRelationMap as $relation => $spec) {
                    if ($spec['unconditionallyDeny']) {
                        continue;
                    }

                    $keyAttribute = $spec['keyAttribute'];
                    $foreignId = $keyAttribute !== null ? $entity->get($keyAttribute) : null;

                    if (is_string($foreignId) && $foreignId !== '') {
                        $rowIds[$relation] = $foreignId;
                        $foreignEntityType = $spec['foreignEntityType'];
                        $batchIdsByType[$foreignEntityType][$foreignId] = true;

                        if (!array_key_exists($foreignId, $foreignReadCache[$foreignEntityType] ?? [])) {
                            $idsToFetchByType[$foreignEntityType][$foreignId] = true;
                        }
                    } else {
                        $rowIds[$relation] = null;
                    }
                }

                $batchForeignIds[$idx] = $rowIds;
            }

            $currentBatchIdsByType = [];

            foreach ($batchIdsByType as $foreignEntityType => $idSet) {
                $currentBatchIdsByType[$foreignEntityType] = array_keys($idSet);
            }

            foreach ($idsToFetchByType as $foreignEntityType => $idSet) {
                $this->populateForeignReadCache(
                    $foreignEntityType,
                    array_keys($idSet),
                    $foreignReadCache,
                    $currentBatchIdsByType[$foreignEntityType] ?? [],
                );
            }

            return $batchForeignIds;
        };

        /**
         * @param array<string, ?string> $rowIds
         */
        $setCurrentRowForeignIds = static function (array $rowIds) use (&$currentRowForeignIds): void {
            $currentRowForeignIds = $rowIds;
        };

        $scrubEntity = function (Entity $entity) use (
            &$foreignReadCache,
            &$currentRowForeignIds,
            &$currentBatchIdsByType,
            $restrictedForeignRelationMap,
            $deniedForeignAttributeList,
        ): void {
            if ($deniedForeignAttributeList !== []) {
                $this->clearAttributes($entity, $deniedForeignAttributeList);
            }

            foreach ($restrictedForeignRelationMap as $relation => $spec) {
                if ($spec['unconditionallyDeny']) {
                    $this->clearAttributes($entity, $spec['attributes']);

                    continue;
                }

                $foreignId = $currentRowForeignIds[$relation] ?? null;

                if ($foreignId === null && $spec['keyAttribute'] !== null) {
                    $candidate = $entity->get($spec['keyAttribute']);

                    if (is_string($candidate) && $candidate !== '') {
                        $foreignId = $candidate;
                    }
                }

                if ($foreignId === null) {
                    $this->clearAttributes($entity, $spec['attributes']);

                    continue;
                }

                $foreignEntityType = $spec['foreignEntityType'];

                if (!array_key_exists($foreignId, $foreignReadCache[$foreignEntityType] ?? [])) {
                    $this->populateForeignReadCache(
                        $foreignEntityType,
                        [$foreignId],
                        $foreignReadCache,
                        $currentBatchIdsByType[$foreignEntityType] ?? [],
                    );
                }

                if (!($foreignReadCache[$foreignEntityType][$foreignId] ?? false)) {
                    $this->clearAttributes($entity, $spec['attributes']);
                }
            }
        };

        $sourceCollection = $collection;

        if ($needsPerRowForeignLookup) {
            /** @var Collection<Entity> $sourceCollection */
            $sourceCollection = new class(
                $collection,
                $prefetchBatch,
                $setCurrentRowForeignIds,
                self::FOREIGN_ACL_BATCH_SIZE,
            ) implements Collection, IteratorAggregate {
                /**
                 * @param Collection<Entity> $source
                 * @param Closure(Entity[]): array<int, array<string, ?string>> $prefetchBatch
                 * @param Closure(array<string, ?string>): void $setCurrentRowForeignIds
                 */
                public function __construct(
                    private Collection $source,
                    private Closure $prefetchBatch,
                    private Closure $setCurrentRowForeignIds,
                    private int $batchSize,
                ) {}

                /**
                 * @return Traversable<int, Entity>
                 */
                public function getIterator(): Traversable
                {
                    $batch = [];

                    foreach ($this->source as $entity) {
                        $batch[] = $entity;

                        if (count($batch) >= $this->batchSize) {
                            yield from $this->yieldBatch($batch);
                            $batch = [];
                        }
                    }

                    if ($batch !== []) {
                        yield from $this->yieldBatch($batch);
                    }
                }

                /**
                 * @param Entity[] $batch
                 * @return Traversable<int, Entity>
                 */
                private function yieldBatch(array $batch): Traversable
                {
                    $batchForeignIds = ($this->prefetchBatch)($batch);

                    foreach ($batch as $idx => $entity) {
                        ($this->setCurrentRowForeignIds)($batchForeignIds[$idx] ?? []);

                        yield $entity;
                    }
                }

                public function getValueMapList(): array
                {
                    return $this->source->getValueMapList();
                }
            };
        }

        return new class(
            $sourceCollection,
            $this->listLoadProcessor,
            $loaderParams,
            $additionalFieldsLoader,
            $recordService,
            $processorParams,
            $applyAccessControl,
            $scrubEntity,
        ) extends ExportCollection {
            /**
             * @param Collection<Entity> $collection
             * @param RecordService<Entity> $recordService
             * @param Closure(Entity): void $scrubEntity
             */
            public function __construct(
                Collection $collection,
                ListLoadProcessor $listLoadProcessor,
                LoaderParams $loaderParams,
                ?AdditionalFieldsLoader $additionalFieldsLoader,
                RecordService $recordService,
                ProcessorParams $processorParams,
                bool $applyAccessControl,
                private Closure $scrubEntity,
            ) {
                parent::__construct(
                    collection: $collection,
                    listLoadProcessor: $listLoadProcessor,
                    loaderParams: $loaderParams,
                    additionalFieldsLoader: $additionalFieldsLoader,
                    recordService: $recordService,
                    processorParams: $processorParams,
                    applyAccessControl: $applyAccessControl,
                );
            }

            public function getIterator(): Traversable
            {
                foreach (parent::getIterator() as $entity) {
                    ($this->scrubEntity)($entity);

                    yield $entity;
                }
            }
        };
    }

    /**
     * @param string[] $idList
     * @param array<string, array<string, bool>> $foreignReadCache
     * @param string[] $preserveIdList
     */
    private function populateForeignReadCache(
        string $foreignEntityType,
        array $idList,
        array &$foreignReadCache,
        array $preserveIdList = [],
    ): void {
        if ($idList === []) {
            return;
        }

        if (
            isset($foreignReadCache[$foreignEntityType]) &&
            count($foreignReadCache[$foreignEntityType]) + count($idList) > self::FOREIGN_ACL_CACHE_LIMIT
        ) {
            $preserved = [];

            foreach ($preserveIdList as $preserveId) {
                if (array_key_exists($preserveId, $foreignReadCache[$foreignEntityType])) {
                    $preserved[$preserveId] = $foreignReadCache[$foreignEntityType][$preserveId];
                }
            }

            $foreignReadCache[$foreignEntityType] = $preserved;
        }

        $foreignReadCache[$foreignEntityType] ??= [];

        foreach ($idList as $id) {
            $foreignReadCache[$foreignEntityType][$id] = false;
        }

        $foreignCollection = $this->entityManager
            ->getRDBRepository($foreignEntityType)
            ->where([Attribute::ID => $idList])
            ->find();

        foreach ($foreignCollection as $foreignEntity) {
            if (!$foreignEntity->hasId()) {
                continue;
            }

            try {
                $foreignReadCache[$foreignEntityType][$foreignEntity->getId()] =
                    $this->acl->checkEntityRead($foreignEntity);
            } catch (NotImplemented) {
                $foreignReadCache[$foreignEntityType][$foreignEntity->getId()] = false;
            }
        }
    }

    /**
     * @param string[] $attributeList
     */
    private function clearAttributes(Entity $entity, array $attributeList): void
    {
        foreach ($attributeList as $attribute) {
            $entity->clear($attribute);
        }
    }
}
