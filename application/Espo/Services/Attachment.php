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
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as FieldLoaderParams;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\DeleteResult;
use Espo\Core\Record\FindParams;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Record\UpdateResult;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Attachment as AttachmentEntity;
use Espo\Entities\User;
use Espo\Hooks\Attachment\EmailModifiedBy;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use PDO;
use stdClass;
use Throwable;

/**
 * Wraps Attachment update and delete operations in a transaction with scoped WeakMap
 * cleanup so `BeforeUpdate`/`BeforeDelete` hold the linked `Email` and `Attachment`
 * FOR UPDATE row locks across the entire mutation until commit (while `RemoveFile`
 * defers physical file unlinking via `TransactionManager::addAfterCommitCallback()`).
 *
 * @extends Record<AttachmentEntity>
 */
class Attachment extends Record
{
    private const int ACL_FIND_BATCH_SIZE = 200;

    /**
     * Enforces per-entity `Acl\Attachment\AccessChecker::checkEntityRead()` on list queries
     * for non-super-admins (since `selectDefs/Attachment` has no SQL ACL filter) while
     * preserving accurate pagination and readable total counts without leaking hidden rows.
     *
     * @return RecordCollection<AttachmentEntity>
     * @throws BadRequest
     * @throws Forbidden
     */
    public function find(SearchParams $searchParams, ?FindParams $params = null): RecordCollection
    {
        if (
            $this->user->isSuperAdmin() &&
            $this->user->isEffectiveAdmin() &&
            !$this->user->isPortal()
        ) {
            return parent::find($searchParams, $params);
        }

        if (!$this->acl->check($this->entityType, AclTable::ACTION_READ)) {
            throw new ForbiddenSilent("No read access.");
        }

        if (!$params) {
            $params = FindParams::create();
        }

        $disableCount = $params->noTotal() ||
            $this->metadata->get(['entityDefs', $this->entityType, 'collection', 'countDisabled']);

        $preparedSearchParams = $this->prepareSearchParams($searchParams);
        $offset = max(0, $preparedSearchParams->getOffset() ?? 0);
        $rawMaxSize = $preparedSearchParams->getMaxSize();
        $maxSize = $rawMaxSize !== null ? max(0, $rawMaxSize) : null;

        $batchSearchParams = $preparedSearchParams->withOffset(null)->withMaxSize(null);

        $select = $batchSearchParams->getSelect();

        if ($select !== null && $select !== [] && !in_array('*', $select, true)) {
            $requiredAclAttrs = [
                Attribute::ID,
                'parentId',
                'parentType',
                'relatedId',
                'relatedType',
                'field',
                'role',
                'createdById',
            ];
            $batchSearchParams = $batchSearchParams->withSelect(
                array_values(array_unique(array_merge($select, $requiredAclAttrs)))
            );
        }

        $binding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $this->user)
            ->bindInstance(Acl::class, $this->acl)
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
            // Mirror Core\Record\Service::find() contract: SelectBuilder Forbidden maps to BadRequest (400).
            throw new BadRequest($e->getMessage(), 400, $e);
        }

        $baseQuery = $baseQueryBuilder->build();
        $hasIdOrder = false;

        foreach ($baseQuery->getOrder() as $orderItem) {
            if ($orderItem->getExpression()->getValue() === Attribute::ID) {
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

        $repository = $this->getRepository();
        $txManager = $this->entityManager->getTransactionManager();
        $startedSnapshotTx = $txManager->getLevel() === 0;

        $pgSnapshotState = new stdClass();
        $pgSnapshotState->failed = false;

        /**
         * @return array{items: list<AttachmentEntity>, readableCount: int, hasMore: bool}
         */
        $scan = function (bool $usePgRepeatableRead) use (
            $baseQueryBuilder,
            $repository,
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
            /** @var list<AttachmentEntity> $pageItems */
            $pageItems = [];
            /** @var array<string, true> $seenIds */
            $seenIds = [];

            while (true) {
                $batchQuery = (clone $baseQueryBuilder)
                    ->limit($scanOffset, self::ACL_FIND_BATCH_SIZE)
                    ->build();

                $batch = $repository->clone($batchQuery)->find();
                $fetchedInBatch = 0;

                foreach ($batch as $entity) {
                    $fetchedInBatch++;

                    if ($entity->hasId()) {
                        $entityId = $entity->getId();

                        if (isset($seenIds[$entityId])) {
                            continue;
                        }

                        $seenIds[$entityId] = true;
                    }

                    if (!$this->acl->checkEntityRead($entity)) {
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
                /** @var array{items: list<AttachmentEntity>, readableCount: int, hasMore: bool} $scanResult */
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

                // PostgreSQL enters an aborted transaction state (25P02) if SET TRANSACTION fails.
                // TransactionManager rolled back the aborted transaction; retry cleanly with $seenIds.
                /** @var array{items: list<AttachmentEntity>, readableCount: int, hasMore: bool} $scanResult */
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

        foreach ($pageItems as $entity) {
            $listLoadProcessor->process($entity, $loaderParams);
            $this->prepareEntityForOutput($entity);
        }

        /** @var EntityCollection<AttachmentEntity> $collection */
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
            // Non-PDO or unsupported driver before issuing SQL; safe to proceed.
            return;
        }

        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        } catch (Throwable $e) {
            // On PostgreSQL, any SQL failure inside a transaction aborts it (SQLSTATE 25P02).
            // Signal caller so TransactionManager rolls back before retrying with $seenIds.
            $pgSnapshotState->failed = true;

            throw $e;
        }
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     * @throws Conflict
     */
    public function update(string $id, stdClass $data, UpdateParams $params = new UpdateParams()): UpdateResult
    {
        return $this->entityManager->getTransactionManager()->run(
            function () use ($id, $data, $params): UpdateResult {
                EmailModifiedBy::beginHookScope();

                try {
                    return parent::update($id, $data, $params);
                } finally {
                    EmailModifiedBy::endHookScope();
                }
            }
        );
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     * @throws Conflict
     */
    public function delete(string $id, DeleteParams $params = new DeleteParams()): DeleteResult
    {
        return $this->entityManager->getTransactionManager()->run(
            function () use ($id, $params): DeleteResult {
                EmailModifiedBy::beginHookScope();

                try {
                    return parent::delete($id, $params);
                } finally {
                    EmailModifiedBy::endHookScope();
                }
            }
        );
    }
}
