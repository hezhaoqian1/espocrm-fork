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

namespace Espo\Services;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table as AclTable;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as FieldLoaderParams;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\FindParams;
use Espo\Core\Record\Output\FilterProvider as OutputFilterProvider;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\Note as NoteEntity;
use Espo\Entities\User;
use Espo\ORM\Collection as OrmCollection;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select as SelectQuery;
use Espo\ORM\Repository\RDBRelation;
use Espo\Tools\Stream\RecordService\QueryHelper;
use PDO;
use ReflectionProperty;
use stdClass;
use Throwable;

/**
 * Enforces per-entity `Acl{,Portal}\Note\AccessChecker::checkEntityRead()` on list & linked
 * queries for non-super-admins so revoked-parent, internal, unreadable-email, or
 * restricted-target notes are never leaked via `GET /api/v1/Note` or `GET /.../:id/notes`
 * while preserving accurate totals & pagination.
 *
 * @extends Record<NoteEntity>
 */
class Note extends Record
{
    private const int ACL_FIND_BATCH_SIZE = 200;
    private const int MAX_PARENTED_READ_CACHE_SIZE = 10000;
    private const int MAX_SEEN_IDS_SIZE = 50000;

    /** @var list<string> */
    private const array REQUIRED_ACL_ATTRIBUTES = [
        Attribute::ID,
        'number',
        'type',
        'parentId',
        'parentType',
        'relatedId',
        'relatedType',
        'createdById',
        'isInternal',
        'targetType',
        'isGlobal',
        'data',
    ];

    /**
     * @return RecordCollection<NoteEntity>
     * @throws BadRequest
     * @throws Forbidden
     */
    public function find(SearchParams $searchParams, ?FindParams $params = null): RecordCollection
    {
        if (
            $this->user->isSuperAdmin() &&
            $this->user->isEffectiveAdmin() &&
            !$this->user->isPortal() &&
            $this->acl->checkAdmin()
        ) {
            return parent::find($searchParams, $params);
        }

        if (!$this->acl->check($this->entityType, AclTable::ACTION_READ)) {
            throw new ForbiddenSilent("No read access.");
        }

        if (!$params) {
            $params = FindParams::create();
        }

        $disableCount = (bool) (
            $params->noTotal() ||
            $this->metadata->get(['entityDefs', $this->entityType, 'collection', 'countDisabled'])
        );

        $preparedSearchParams = $this->prepareSearchParams($searchParams);
        $repository = $this->getRepository();

        return $this->findWithPerEntityAcl(
            $preparedSearchParams,
            $disableCount,
            $this->user,
            $this->acl,
            static fn (SelectQuery $batchQuery): OrmCollection => $repository->clone($batchQuery)->find(),
            true,
        );
    }

    /**
     * Find linked Note records with per-entity read ACL enforcement.
     *
     * @param RDBRelation<Entity> $relation
     * @return RecordCollection<NoteEntity>
     * @throws BadRequest
     * @throws Forbidden
     * @internal
     */
    public function findRelated(
        RDBRelation $relation,
        SearchParams $preparedSearchParams,
        bool $disableCount,
        User $user,
        Acl $acl,
    ): RecordCollection {
        return $this->findWithPerEntityAcl(
            $preparedSearchParams,
            $disableCount,
            $user,
            $acl,
            static fn (SelectQuery $batchQuery): OrmCollection => $relation->clone($batchQuery)->find(),
            false,
        );
    }

    /**
     * @param callable(SelectQuery): OrmCollection<Entity> $fetchBatch
     * @return RecordCollection<NoteEntity>
     * @throws BadRequest
     * @throws Forbidden
     */
    private function findWithPerEntityAcl(
        SearchParams $preparedSearchParams,
        bool $disableCount,
        User $user,
        Acl $acl,
        callable $fetchBatch,
        bool $useOwnOutputPipeline,
    ): RecordCollection {
        $offset = max(0, $preparedSearchParams->getOffset() ?? 0);
        $rawMaxSize = $preparedSearchParams->getMaxSize();
        $maxSize = $rawMaxSize !== null ? max(0, $rawMaxSize) : null;

        $batchSearchParams = $preparedSearchParams->withOffset(null)->withMaxSize(null);

        $select = $batchSearchParams->getSelect();
        /** @var list<string> $extraAddedAttrs */
        $extraAddedAttrs = [];

        if ($select !== null && $select !== [] && array_values($select) !== ['*']) {
            $contractualSelect = $this->resolveContractualSelectAttributeList($preparedSearchParams, $user);

            $batchSearchParams = $batchSearchParams->withSelect(
                array_values(array_unique(array_merge($select, self::REQUIRED_ACL_ATTRIBUTES)))
            );

            $batchContractualSelect = $this->resolveContractualSelectAttributeList($batchSearchParams, $user);

            $extraAddedAttrs = array_values(array_diff(
                array_values(array_unique(array_merge(self::REQUIRED_ACL_ATTRIBUTES, $batchContractualSelect))),
                $contractualSelect
            ));
        }

        $bindingBuilder = BindingContainerBuilder::create()
            ->bindInstance(User::class, $user)
            ->bindInstance(Acl::class, $acl);

        if ($acl instanceof PortalAcl) {
            $bindingBuilder->bindInstance(PortalAcl::class, $acl);
        }

        $aclManager = $this->resolveUserAclManager($user);

        if ($aclManager !== null) {
            $bindingBuilder->bindInstance(AclManager::class, $aclManager);

            if ($aclManager instanceof PortalAclManager) {
                $bindingBuilder->bindInstance(PortalAclManager::class, $aclManager);
            }
        }

        $binding = $bindingBuilder->build();

        $selectBuilder = $this->injectableFactory
            ->createWithBinding(SelectBuilderFactory::class, $binding)
            ->create();

        $applierProvider = $this->injectableFactory->create(ApplierClassNameListProvider::class);

        try {
            $baseQueryBuilder = $selectBuilder
                ->from($this->entityType)
                ->withStrictAccessControl()
                ->withSearchParams($batchSearchParams)
                ->withAdditionalApplierClassNameList($applierProvider->get($this->entityType))
                ->buildQueryBuilder();
        } catch (Forbidden $e) {
            throw new BadRequest($e->getMessage(), 400, $e);
        }

        $queryHelper = $this->injectableFactory->createWithBinding(QueryHelper::class, $binding);
        $queryHelper->applyNoteListSecurityGuards($baseQueryBuilder, $batchSearchParams);

        $baseQuery = $baseQueryBuilder->build();
        $hasIdOrder = false;

        foreach ($baseQuery->getOrder() as $orderItem) {
            $orderExpr = $orderItem->getExpression()->getValue();

            if (
                $orderExpr === Attribute::ID ||
                $orderExpr === 'note.' . Attribute::ID ||
                $orderExpr === $this->entityType . '.' . Attribute::ID
            ) {
                $hasIdOrder = true;

                break;
            }
        }

        if (!$hasIdOrder) {
            $baseQueryBuilder->order(Attribute::ID, 'ASC');
        }

        $keysetConfig = $this->resolveKeysetPaginationConfig($baseQueryBuilder->build());
        $canMemoizeParentedRead = $this->canMemoizeParentedReadCheck($user);

        $listLoadProcessor = $this->injectableFactory->createWithBinding(ListLoadProcessor::class, $binding);
        $loaderParams = new FieldLoaderParams();

        if ($preparedSearchParams->getSelect()) {
            $loaderParams = $loaderParams->withSelect($preparedSearchParams->getSelect());
        }

        $txManager = $this->entityManager->getTransactionManager();
        $startedSnapshotTx = $txManager->getLevel() === 0;

        $pgSnapshotState = new stdClass();
        $pgSnapshotState->failed = false;

        /**
         * @return array{items: list<NoteEntity>, readableCount: int, hasMore: bool}
         */
        $scan = function (bool $usePgRepeatableRead) use (
            $baseQueryBuilder,
            $fetchBatch,
            $acl,
            $offset,
            $maxSize,
            $disableCount,
            $pgSnapshotState,
            $keysetConfig,
            $canMemoizeParentedRead,
        ): array {
            if ($usePgRepeatableRead) {
                $this->setRepeatableReadForPostgres($pgSnapshotState);
            }

            $scanOffset = 0;
            $readableCount = 0;
            $hasMore = false;
            /** @var list<NoteEntity> $pageItems */
            $pageItems = [];
            /** @var array<string, true> $seenIds */
            $seenIds = [];
            /** @var array<string, bool> $parentedReadCache */
            $parentedReadCache = [];
            $useKeyset = $keysetConfig !== null;
            /** @var int|string|null $cursorNumber */
            $cursorNumber = null;
            /** @var ?string $cursorId */
            $cursorId = null;

            while (true) {
                $batchBuilder = clone $baseQueryBuilder;

                if ($useKeyset && $cursorId !== null && $keysetConfig !== null) {
                    $this->applyKeysetCursorWhere($batchBuilder, $keysetConfig, $cursorNumber, $cursorId);
                    $batchQuery = $batchBuilder->limit(0, self::ACL_FIND_BATCH_SIZE)->build();
                } else {
                    $batchQuery = $batchBuilder->limit($scanOffset, self::ACL_FIND_BATCH_SIZE)->build();
                }

                $batch = $fetchBatch($batchQuery);
                $fetchedInBatch = 0;
                $lastEntity = null;

                foreach ($batch as $entity) {
                    $fetchedInBatch++;

                    if (!$entity instanceof NoteEntity) {
                        continue;
                    }

                    $lastEntity = $entity;

                    if ($entity->hasId()) {
                        $entityId = $entity->getId();

                        if (isset($seenIds[$entityId])) {
                            continue;
                        }

                        if (count($seenIds) >= self::MAX_SEEN_IDS_SIZE) {
                            $seenIds = array_slice($seenIds, (int) (self::MAX_SEEN_IDS_SIZE / 2), null, true);
                        }

                        $seenIds[$entityId] = true;
                    }

                    if (!$this->isNoteReadable($acl, $entity, $canMemoizeParentedRead, $parentedReadCache)) {
                        continue;
                    }

                    if ($readableCount >= $offset) {
                        if ($maxSize === null || count($pageItems) < $maxSize) {
                            $pageItems[] = $entity;
                        } else {
                            $hasMore = true;

                            if ($disableCount) {
                                break 2;
                            }
                        }
                    }

                    $readableCount++;
                }

                if ($fetchedInBatch < self::ACL_FIND_BATCH_SIZE) {
                    break;
                }

                $scanOffset += self::ACL_FIND_BATCH_SIZE;

                if ($useKeyset && $keysetConfig !== null && $lastEntity instanceof NoteEntity && $lastEntity->hasId()) {
                    $nextId = $lastEntity->getId();

                    if ($keysetConfig['mode'] === 'number_id') {
                        if ($nextId !== '') {
                            $rawNumber = $lastEntity->get('number');

                            if (
                                is_int($rawNumber) ||
                                (is_string($rawNumber) && ctype_digit($rawNumber)) ||
                                ($rawNumber === null && $lastEntity->has('number'))
                            ) {
                                $cursorNumber = $rawNumber;
                                $cursorId = $nextId;
                            } else {
                                $useKeyset = false;
                            }
                        } else {
                            $useKeyset = false;
                        }
                    } elseif ($nextId !== '') {
                        $cursorId = $nextId;
                    } else {
                        $useKeyset = false;
                    }
                } else {
                    $useKeyset = false;
                }
            }

            return [
                'items' => $pageItems,
                'readableCount' => $readableCount,
                'hasMore' => $hasMore,
            ];
        };

        if ($startedSnapshotTx) {
            try {
                /** @var array{items: list<NoteEntity>, readableCount: int, hasMore: bool} $scanResult */
                $scanResult = $txManager->run(
                    static function () use ($scan): array {
                        return $scan(true);
                    },
                    function (): void {
                        $this->setRepeatableReadForMysql();
                    }
                );
            } catch (Throwable $e) {
                if (!$this->didPgSnapshotFail($pgSnapshotState)) {
                    throw $e;
                }

                /** @var array{items: list<NoteEntity>, readableCount: int, hasMore: bool} $scanResult */
                $scanResult = $txManager->run(
                    static function () use ($scan): array {
                        return $scan(false);
                    }
                );
            }
        } else {
            $scanResult = $scan(false);
        }

        $pageItems = $scanResult['items'];
        $readableCount = $scanResult['readableCount'];
        $hasMore = $scanResult['hasMore'];

        $outputFilterList = $useOwnOutputPipeline
            ? null
            : $this->injectableFactory
                ->createWithBinding(OutputFilterProvider::class, $binding)
                ->get($this->entityType);

        $forbiddenAttributeList = $useOwnOutputPipeline
            ? null
            : $acl->getScopeForbiddenAttributeList($this->entityType);

        foreach ($pageItems as $entity) {
            $listLoadProcessor->process($entity, $loaderParams);

            if ($useOwnOutputPipeline) {
                $this->prepareEntityForOutput($entity);
            } else {
                assert($forbiddenAttributeList !== null && $outputFilterList !== null);

                foreach ($forbiddenAttributeList as $attribute) {
                    $entity->clear($attribute);
                }

                foreach ($outputFilterList as $filter) {
                    $filter->filter($entity);
                }
            }

            foreach ($extraAddedAttrs as $extraAttr) {
                $entity->clear($extraAttr);
            }
        }

        /** @var EntityCollection<NoteEntity> $collection */
        $collection = new EntityCollection($pageItems, $this->entityType);

        if ($disableCount) {
            return new RecordCollection(
                $collection,
                $hasMore ? RecordCollection::TOTAL_HAS_MORE : RecordCollection::TOTAL_HAS_NO_MORE
            );
        }

        return RecordCollection::create($collection, $readableCount);
    }

    /**
     * Mirror `Core\Select\Select\Applier::getSelectAttributeList()` so partial selects
     * preserve contractual `id`, `acl{,Portal}AttributeList`, `orderBy` / default `orderBy`,
     * and `selectAttributesDependencyMap` attributes while stripping only ACL-only additions.
     *
     * @return list<string>
     */
    private function resolveContractualSelectAttributeList(SearchParams $preparedSearchParams, User $user): array
    {
        $passedAttributeList = $preparedSearchParams->getSelect() ?? [];
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($this->entityType);
        $hasAttribute = static fn (string $attribute): bool =>
            $entityDefs !== null && $entityDefs->hasAttribute($attribute);

        /** @var list<string> $attributeList */
        $attributeList = [Attribute::ID];

        $rawAclAttrList = $user->isPortal()
            ? $this->metadata->get(['selectDefs', $this->entityType, 'aclPortalAttributeList'])
            : $this->metadata->get(['selectDefs', $this->entityType, 'aclAttributeList']);

        $aclAttrList = is_array($rawAclAttrList)
            ? $rawAclAttrList
            : ($user->isPortal()
                ? ['assignedUserId', 'createdById', 'contactId', 'accountId']
                : ['assignedUserId', 'createdById']);

        foreach ($aclAttrList as $attribute) {
            if (
                is_string($attribute) &&
                !in_array($attribute, $attributeList, true) &&
                $hasAttribute($attribute)
            ) {
                $attributeList[] = $attribute;
            }
        }

        foreach ($passedAttributeList as $attribute) {
            if (
                !in_array($attribute, $attributeList, true) &&
                ($entityDefs === null || $entityDefs->hasAttribute($attribute))
            ) {
                $attributeList[] = $attribute;
            }
        }

        $orderByField = $preparedSearchParams->getOrderBy();

        if ($orderByField === null) {
            $defaultOrderBy = $this->metadata->get(['entityDefs', $this->entityType, 'collection', 'orderBy']);
            $orderByField = is_string($defaultOrderBy) && $defaultOrderBy !== '' ? $defaultOrderBy : null;
        }

        if ($orderByField !== null && $orderByField !== '') {
            $hasFieldUtil = (new ReflectionProperty($this, 'fieldUtil'))->isInitialized($this);
            $sortByAttributeList = $hasFieldUtil
                ? $this->fieldUtil->getAttributeList($this->entityType, $orderByField)
                : [$orderByField];

            foreach ($sortByAttributeList as $attribute) {
                if (
                    !in_array($attribute, $attributeList, true) &&
                    $hasAttribute($attribute)
                ) {
                    $attributeList[] = $attribute;
                }
            }
        }

        $depMap = $this->metadata->get(['selectDefs', $this->entityType, 'selectAttributesDependencyMap']);

        if (is_array($depMap)) {
            foreach ($depMap as $attribute => $dependantAttributeList) {
                if (
                    !is_string($attribute) ||
                    !is_array($dependantAttributeList) ||
                    !in_array($attribute, $attributeList, true)
                ) {
                    continue;
                }

                foreach ($dependantAttributeList as $dependantAttribute) {
                    if (
                        is_string($dependantAttribute) &&
                        !in_array($dependantAttribute, $attributeList, true)
                    ) {
                        $attributeList[] = $dependantAttribute;
                    }
                }
            }
        }

        return $attributeList;
    }

    /**
     * @return ?array{mode: 'number_id'|'id', numberDir: string, idDir: string}
     */
    private function resolveKeysetPaginationConfig(SelectQuery $query): ?array
    {
        if ($query->getGroup() !== [] || $query->isDistinct()) {
            return null;
        }

        $orderList = $query->getOrder();

        if (count($orderList) === 1) {
            $expr = $this->normalizeNoteOrderExpr($orderList[0]->getExpression()->getValue());

            if ($expr === Attribute::ID) {
                return [
                    'mode' => 'id',
                    'numberDir' => Order::ASC,
                    'idDir' => $orderList[0]->getDirection(),
                ];
            }

            return null;
        }

        if (count($orderList) === 2) {
            $first = $this->normalizeNoteOrderExpr($orderList[0]->getExpression()->getValue());
            $second = $this->normalizeNoteOrderExpr($orderList[1]->getExpression()->getValue());

            if ($first === 'number' && $second === Attribute::ID) {
                return [
                    'mode' => 'number_id',
                    'numberDir' => $orderList[0]->getDirection(),
                    'idDir' => $orderList[1]->getDirection(),
                ];
            }
        }

        return null;
    }

    private function normalizeNoteOrderExpr(string $expr): string
    {
        if (str_starts_with($expr, 'note.')) {
            return substr($expr, 5);
        }

        if (str_starts_with($expr, $this->entityType . '.')) {
            return substr($expr, strlen($this->entityType) + 1);
        }

        return $expr;
    }

    /**
     * @param array{mode: 'number_id'|'id', numberDir: string, idDir: string} $config
     */
    private function applyKeysetCursorWhere(
        \Espo\ORM\Query\SelectBuilder $builder,
        array $config,
        int|string|null $cursorNumber,
        string $cursorId,
    ): void {
        $idOp = $config['idDir'] === Order::DESC ? '<' : '>';

        if ($config['mode'] === 'id') {
            $builder->where([Attribute::ID . $idOp => $cursorId]);

            return;
        }

        $nullsLast = $this->isNullsLastForOrder($config['numberDir']);

        if ($cursorNumber === null) {
            if ($nullsLast) {
                $builder->where([
                    'number' => null,
                    Attribute::ID . $idOp => $cursorId,
                ]);

                return;
            }

            $builder->where([
                'OR' => [
                    [
                        'AND' => [
                            'number' => null,
                            Attribute::ID . $idOp => $cursorId,
                        ],
                    ],
                    ['number!=' => null],
                ],
            ]);

            return;
        }

        $numOp = $config['numberDir'] === Order::DESC ? '<' : '>';

        $orConditions = [
            ['number' . $numOp => $cursorNumber],
            [
                'AND' => [
                    'number=' => $cursorNumber,
                    Attribute::ID . $idOp => $cursorId,
                ],
            ],
        ];

        if ($nullsLast) {
            $orConditions[] = ['number' => null];
        }

        $builder->where([
            'OR' => $orConditions,
        ]);
    }

    private function isNullsLastForOrder(string $direction): bool
    {
        try {
            $driver = $this->entityManager->getPDO()->getAttribute(PDO::ATTR_DRIVER_NAME);

            if ($driver === 'pgsql') {
                return $direction !== Order::DESC;
            }
        } catch (Throwable) {
            // Fall through to MySQL/MariaDB NULL ordering (NULL sorts smallest -> LAST on DESC).
        }

        return $direction === Order::DESC;
    }

    /**
     * @throws Forbidden
     */
    private function resolveUserAclManager(User $user): ?AclManager
    {
        $provider = $this->createOptionalService(UserAclManagerProvider::class);

        if (!$provider instanceof UserAclManagerProvider) {
            $isCrossUser = $user !== $this->user && (
                !$this->user->hasId() ||
                !$user->hasId() ||
                $user->getId() !== $this->user->getId()
            );

            if ($user->isPortal() || $isCrossUser) {
                throw new ForbiddenSilent("Cannot resolve user ACL manager.");
            }

            return null;
        }

        try {
            $aclManager = $provider->get($user);
        } catch (NotAvailable $e) {
            throw new ForbiddenSilent("No portal access.", 403, $e);
        }

        if ($user->isPortal() && !$aclManager instanceof PortalAclManager) {
            throw new ForbiddenSilent("No portal access.");
        }

        return $aclManager;
    }

    /**
     * @param class-string $className
     */
    private function createOptionalService(string $className): ?object
    {
        try {
            return $this->injectableFactory->create($className);
        } catch (Throwable) {
            return null;
        }
    }

    private function canMemoizeParentedReadCheck(User $user): bool
    {
        $checkerKey = $user->isPortal() ? 'portalAccessCheckerClassName' : 'accessCheckerClassName';
        $customChecker = $this->metadata->get(['aclDefs', NoteEntity::ENTITY_TYPE, $checkerKey]);

        return !is_string($customChecker) ||
            $customChecker === '' ||
            $customChecker === \Espo\Classes\Acl\Note\AccessChecker::class ||
            $customChecker === \Espo\Classes\AclPortal\Note\AccessChecker::class;
    }

    /**
     * @param array<string, bool> $parentedReadCache
     */
    private function isNoteReadable(
        Acl $acl,
        NoteEntity $entity,
        bool $canMemoizeParentedRead,
        array &$parentedReadCache,
    ): bool {
        if ($canMemoizeParentedRead) {
            $parentType = $entity->getParentType();
            $parentId = $entity->getParentId();

            if (
                is_string($parentType) &&
                $parentType !== '' &&
                is_string($parentId) &&
                $parentId !== ''
            ) {
                $rawEmailId = $entity->getData()->emailId ?? null;
                $dataEmailId = is_string($rawEmailId) && $rawEmailId !== '' ? $rawEmailId : null;
                $cacheKey = json_encode([
                    $entity->getType(),
                    $parentType,
                    $parentId,
                    $entity->getRelatedType(),
                    $entity->getRelatedId(),
                    $entity->isInternal(),
                    $dataEmailId,
                    $entity->getCreatedById(),
                ]);

                if (is_string($cacheKey)) {
                    if (array_key_exists($cacheKey, $parentedReadCache)) {
                        return $parentedReadCache[$cacheKey];
                    }

                    $allowed = $acl->checkEntityRead($entity);

                    if (count($parentedReadCache) >= self::MAX_PARENTED_READ_CACHE_SIZE) {
                        $parentedReadCache = array_slice(
                            $parentedReadCache,
                            (int) (self::MAX_PARENTED_READ_CACHE_SIZE / 2),
                            null,
                            true
                        );
                    }

                    $parentedReadCache[$cacheKey] = $allowed;

                    return $allowed;
                }
            }
        }

        return $acl->checkEntityRead($entity);
    }

    private function setRepeatableReadForMysql(): void
    {
        try {
            $pdo = $this->entityManager->getPDO();

            if ($pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return;
            }

            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        } catch (Throwable) {
            // Non-PDO or unsupported driver; $seenIds deduplication still guards cross-batch duplicates.
        }
    }

    private function didPgSnapshotFail(stdClass $pgSnapshotState): bool
    {
        return !empty($pgSnapshotState->failed);
    }

    private function setRepeatableReadForPostgres(stdClass $pgSnapshotState): void
    {
        try {
            $pdo = $this->entityManager->getPDO();

            if (!$pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
                return;
            }
        } catch (Throwable) {
            return;
        }

        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        } catch (Throwable $e) {
            $pgSnapshotState->failed = true;

            throw $e;
        }
    }
}
