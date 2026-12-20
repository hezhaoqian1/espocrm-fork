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
use Espo\Core\Acl\Table as AclTable;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as FieldLoaderParams;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\FindParams;
use Espo\Core\Record\Output\FilterProvider as OutputFilterProvider;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Note as NoteEntity;
use Espo\Entities\User;
use Espo\ORM\Collection as OrmCollection;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select as SelectQuery;
use Espo\ORM\Repository\RDBRelation;
use PDO;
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

    /** @var list<string> */
    private const array REQUIRED_ACL_ATTRIBUTES = [
        Attribute::ID,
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

        if ($select !== null && $select !== [] && !in_array('*', $select, true)) {
            $extraAddedAttrs = array_values(array_diff(
                self::REQUIRED_ACL_ATTRIBUTES,
                array_merge($select, [Attribute::ID])
            ));

            $batchSearchParams = $batchSearchParams->withSelect(
                array_values(array_unique(array_merge($select, self::REQUIRED_ACL_ATTRIBUTES)))
            );
        }

        $binding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $user)
            ->bindInstance(Acl::class, $acl)
            ->build();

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
            $pgSnapshotState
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

            while (true) {
                $batchQuery = (clone $baseQueryBuilder)
                    ->limit($scanOffset, self::ACL_FIND_BATCH_SIZE)
                    ->build();

                $batch = $fetchBatch($batchQuery);
                $fetchedInBatch = 0;

                foreach ($batch as $entity) {
                    $fetchedInBatch++;

                    if (!$entity instanceof NoteEntity) {
                        continue;
                    }

                    if ($entity->hasId()) {
                        $entityId = $entity->getId();

                        if (isset($seenIds[$entityId])) {
                            continue;
                        }

                        $seenIds[$entityId] = true;
                    }

                    if (!$acl->checkEntityRead($entity)) {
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
