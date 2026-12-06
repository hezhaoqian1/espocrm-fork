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

namespace Espo\Core\Repositories;

use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\ORM\Entity;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Selection;
use PDO;

/**
 * @template TEntity of Entity
 * @extends Database<Entity>
 */
class CategoryTree extends Database
{
    /** @internal */
    public const string OPTION_PRE_LOCKED_REPARENT = '_categoryTreePreLockedReparent';

    private const string ATTR_ORDER = 'order';
    private const string ATTR_PARENT_ID = 'parentId';

    private const string PATH_ATTR_ASCENDOR_ID = 'ascendorId';
    private const string PATH_ATTR_DESCENDOR_ID = 'descendorId';

    private const int MAX_REPARENT_RETRIES = 5;
    private const int MAX_ANCESTOR_DEPTH = 1000;

    /**
     * @inheritDoc
     * @throws Forbidden
     * @throws Conflict
     */
    public function save(Entity $entity, array $options = []): void
    {
        $preLockedReparent = !empty($options[self::OPTION_PRE_LOCKED_REPARENT]);
        unset($options[self::OPTION_PRE_LOCKED_REPARENT]);

        $rawParentId = $entity->get(self::ATTR_PARENT_ID);
        $parentId = (is_string($rawParentId) && $rawParentId !== '') ? $rawParentId : null;
        $hasFetchedParentId = $entity->hasFetched(self::ATTR_PARENT_ID);
        $fetchedRawParentId = $hasFetchedParentId ? $entity->getFetched(self::ATTR_PARENT_ID) : null;
        $fetchedParentId = (is_string($fetchedRawParentId) && $fetchedRawParentId !== '') ? $fetchedRawParentId : null;
        $isReparent = !$entity->isNew() &&
            $entity->isAttributeChanged(self::ATTR_PARENT_ID) &&
            (!$hasFetchedParentId || $parentId !== $fetchedParentId);

        $transactionManager = $this->entityManager->getTransactionManager();
        $isNestedTx = $transactionManager->isStarted();

        if ($isReparent && $isNestedTx && $preLockedReparent) {
            if ($parentId !== null && $parentId === $entity->getId()) {
                throw new Forbidden("Cannot move. Circle reference.");
            }

            // Caller (MoveService) has already locked category rows, verified the ancestor chain,
            // and locked transitive *_path rows in global ascending ORDER BY id FOR UPDATE order
            // with all provisional discovery executed outside the transaction.
            parent::save($entity, $options);

            return;
        }

        if ($isReparent && $parentId !== null) {
            $entityId = $entity->getId();

            if ($parentId === $entityId) {
                throw new Forbidden("Cannot move. Circle reference.");
            }

            /** @var string[] $extraAncestorIds */
            $extraAncestorIds = [];
            /** @var string[] $extraDescendantIds */
            $extraDescendantIds = [];

            for ($attempt = 0; $attempt < self::MAX_REPARENT_RETRIES; $attempt++) {
                $needsRetry = false;
                $pendingMissingAncestorId = null;

                // Collect provisional ancestor & descendant IDs OUTSIDE TransactionManager::run()
                // so InnoDB REPEATABLE READ never pins a stale snapshot T0 prior to acquiring locks.
                $provisionalAncestors = $this->collectProvisionalAncestorIds($parentId);
                $provisionalDescendants = in_array($entityId, $provisionalAncestors, true)
                    ? []
                    : $this->collectProvisionalDescendantIds($entityId);

                $transactionManager->run(function () use (
                    $entity,
                    $options,
                    $entityId,
                    $parentId,
                    $isNestedTx,
                    $provisionalAncestors,
                    $provisionalDescendants,
                    &$extraAncestorIds,
                    &$extraDescendantIds,
                    &$pendingMissingAncestorId,
                    &$needsRetry,
                ): void {
                    $needsRetry = false;
                    $pendingMissingAncestorId = null;

                    $categoryLockIds = array_values(array_unique(array_merge(
                        [$entityId, $parentId],
                        $provisionalAncestors,
                        $extraAncestorIds,
                    )));
                    sort($categoryLockIds, SORT_STRING);

                    $requestedLockIdSet = [];

                    foreach ($categoryLockIds as $lockId) {
                        $requestedLockIdSet["\0" . $lockId] = true;
                    }

                    // Global lock order: category table (ORDER BY id FOR UPDATE) FIRST,
                    // *_path table (ORDER BY id FOR UPDATE) SECOND.
                    $lockedParentMap = $this->lockCategoryRows($categoryLockIds);

                    $missingAncestorId = $this->verifyLockedAncestorChain(
                        $entityId,
                        $parentId,
                        $lockedParentMap,
                        $requestedLockIdSet,
                    );

                    if ($missingAncestorId !== null) {
                        if ($isNestedTx) {
                            throw new Conflict("Concurrent category reparent conflict.");
                        }

                        $pendingMissingAncestorId = $missingAncestorId;
                        $needsRetry = true;

                        return;
                    }

                    $pathLockIds = array_values(array_unique(array_merge(
                        [$entityId, $parentId],
                        $provisionalDescendants,
                        $extraDescendantIds,
                    )));

                    $missingDescendants = $this->lockPathEntries($pathLockIds, $entityId);

                    if ($missingDescendants !== []) {
                        if ($isNestedTx) {
                            throw new Conflict("Concurrent category reparent conflict.");
                        }

                        $extraDescendantIds = array_values(array_unique(array_merge(
                            $extraDescendantIds,
                            $missingDescendants,
                        )));
                        $needsRetry = true;

                        return;
                    }

                    parent::save($entity, $options);
                });

                if (!$needsRetry) {
                    return;
                }

                if ($pendingMissingAncestorId !== null) {
                    $extraAncestorIds = array_values(array_unique(array_merge(
                        $extraAncestorIds,
                        [$pendingMissingAncestorId],
                        $this->collectProvisionalAncestorIds($pendingMissingAncestorId),
                    )));
                }
            }

            throw new Conflict("Concurrent category reparent conflict.");
        }

        if ($isReparent) {
            $entityId = $entity->getId();
            /** @var string[] $extraDescendantIds */
            $extraDescendantIds = [];

            for ($attempt = 0; $attempt < self::MAX_REPARENT_RETRIES; $attempt++) {
                $needsRetry = false;
                $provisionalDescendants = $this->collectProvisionalDescendantIds($entityId);

                $transactionManager->run(function () use (
                    $entity,
                    $options,
                    $entityId,
                    $isNestedTx,
                    $provisionalDescendants,
                    &$extraDescendantIds,
                    &$needsRetry,
                ): void {
                    $needsRetry = false;

                    $this->lockCategoryRows([$entityId]);

                    $pathLockIds = array_values(array_unique(array_merge(
                        [$entityId],
                        $provisionalDescendants,
                        $extraDescendantIds,
                    )));

                    $missingDescendants = $this->lockPathEntries($pathLockIds, $entityId);

                    if ($missingDescendants !== []) {
                        if ($isNestedTx) {
                            throw new Conflict("Concurrent category reparent conflict.");
                        }

                        $extraDescendantIds = array_values(array_unique(array_merge(
                            $extraDescendantIds,
                            $missingDescendants,
                        )));
                        $needsRetry = true;

                        return;
                    }

                    parent::save($entity, $options);
                });

                if (!$needsRetry) {
                    return;
                }
            }

            throw new Conflict("Concurrent category reparent conflict.");
        }

        $transactionManager->run(function () use ($entity, $options, $parentId): void {
            if ($entity->isNew() && $parentId !== null) {
                $this->lockCategoryRows([$parentId]);
                $this->lockPathEntries([$parentId]);
            }

            parent::save($entity, $options);
        });
    }

    /**
     * @inheritDoc
     * @throws Conflict
     */
    public function remove(Entity $entity, array $options = []): void
    {
        $entityId = $entity->getId();
        $transactionManager = $this->entityManager->getTransactionManager();
        $isNestedTx = $transactionManager->isStarted();
        /** @var string[] $extraDescendantIds */
        $extraDescendantIds = [];

        for ($attempt = 0; $attempt < self::MAX_REPARENT_RETRIES; $attempt++) {
            $needsRetry = false;
            $provisionalDescendants = $this->collectProvisionalDescendantIds($entityId);

            $transactionManager->run(function () use (
                $entity,
                $options,
                $entityId,
                $isNestedTx,
                $provisionalDescendants,
                &$extraDescendantIds,
                &$needsRetry,
            ): void {
                $needsRetry = false;

                // Global lock order: category table FIRST, *_path table SECOND.
                $this->lockCategoryRows([$entityId], withDeleted: true);

                $pathLockIds = array_values(array_unique(array_merge(
                    [$entityId],
                    $provisionalDescendants,
                    $extraDescendantIds,
                )));

                $missingDescendants = $this->lockPathEntries($pathLockIds, $entityId);

                if ($missingDescendants !== []) {
                    if ($isNestedTx) {
                        throw new Conflict("Concurrent category reparent conflict.");
                    }

                    $extraDescendantIds = array_values(array_unique(array_merge(
                        $extraDescendantIds,
                        $missingDescendants,
                    )));
                    $needsRetry = true;

                    return;
                }

                parent::remove($entity, $options);
            });

            if (!$needsRetry) {
                return;
            }
        }

        throw new Conflict("Concurrent category reparent conflict.");
    }

    /**
     * Non-locking provisional read of subtree descendant IDs from *_path so lockPathEntries()
     * locks all transitive (ancestor, descendant) rows in ONE ascending ORDER BY id FOR UPDATE query.
     *
     * @return string[]
     */
    private function collectProvisionalDescendantIds(string $entityId): array
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($this->getPathEntityType())
            ->select([self::PATH_ATTR_DESCENDOR_ID])
            ->where([self::PATH_ATTR_ASCENDOR_ID => $entityId])
            ->build();

        $rows = $this->entityManager
            ->getQueryExecutor()
            ->execute($query)
            ->fetchAll(PDO::FETCH_ASSOC);

        $ids = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $descId = $row[self::PATH_ATTR_DESCENDOR_ID] ?? null;

            if (is_string($descId) && $descId !== '') {
                $ids[] = $descId;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * @return string[]
     */
    private function collectProvisionalAncestorIds(string $startId): array
    {
        $ids = [];
        $visited = [];
        $currentId = $startId;
        $depth = 0;

        while ($currentId !== null && $depth < self::MAX_ANCESTOR_DEPTH) {
            if (isset($visited["\0" . $currentId])) {
                break;
            }

            $visited["\0" . $currentId] = true;
            $ids[] = $currentId;

            $node = $this->entityManager->getEntityById($this->entityType, $currentId);

            if (!$node) {
                break;
            }

            $rawParentId = $node->get(self::ATTR_PARENT_ID);
            $currentId = (is_string($rawParentId) && $rawParentId !== '') ? $rawParentId : null;
            $depth++;
        }

        return $ids;
    }

    /**
     * Acquire deterministic ascending row locks on the category table and return id -> parentId map.
     *
     * @param string[] $idList
     * @return array<string, ?string>
     */
    private function lockCategoryRows(array $idList, bool $withDeleted = false): array
    {
        $idList = array_values(array_unique($idList));

        if ($idList === []) {
            return [];
        }

        sort($idList, SORT_STRING);

        $builder = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($this->entityType)
            ->select([Attribute::ID, self::ATTR_PARENT_ID])
            ->where([Attribute::ID => $idList])
            ->order(Attribute::ID)
            ->forUpdate();

        if ($withDeleted) {
            $builder->withDeleted();
        }

        $rows = $this->entityManager
            ->getQueryExecutor()
            ->execute($builder->build())
            ->fetchAll(PDO::FETCH_ASSOC);

        $parentMap = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $rowId = $row[Attribute::ID] ?? null;

            if (!is_string($rowId) || $rowId === '') {
                continue;
            }

            $rawParentId = $row[self::ATTR_PARENT_ID] ?? null;
            $parentMap["\0" . $rowId] = (is_string($rawParentId) && $rawParentId !== '') ? $rawParentId : null;
        }

        return $parentMap;
    }

    /**
     * @param array<string, ?string> $lockedParentMap
     * @param array<string, true> $requestedLockIdSet
     * @throws Forbidden
     */
    private function verifyLockedAncestorChain(
        string $entityId,
        string $targetParentId,
        array $lockedParentMap,
        array $requestedLockIdSet,
    ): ?string {
        $visited = ["\0" . $entityId => true];
        $currentId = $targetParentId;
        $depth = 0;

        while ($currentId !== null) {
            if ($depth >= self::MAX_ANCESTOR_DEPTH || isset($visited["\0" . $currentId])) {
                throw new Forbidden("Cannot move. Circle reference.");
            }

            $visited["\0" . $currentId] = true;

            if (!array_key_exists("\0" . $currentId, $lockedParentMap)) {
                if (!isset($requestedLockIdSet["\0" . $currentId])) {
                    return $currentId;
                }

                return null;
            }

            $currentId = $lockedParentMap["\0" . $currentId];
            $depth++;
        }

        return null;
    }

    /**
     * Acquire ascending ORDER BY id FOR UPDATE locks on all *_path rows touching $idList.
     * When $subtreeRootId is provided, returns any newly discovered descendant IDs of $subtreeRootId
     * whose transitive (ancestor, descendant) path rows were not yet covered by $idList.
     *
     * @param string[] $idList
     * @return string[]
     */
    private function lockPathEntries(array $idList, ?string $subtreeRootId = null): array
    {
        $idList = array_values(array_unique($idList));

        if ($idList === []) {
            return [];
        }

        sort($idList, SORT_STRING);

        $selectCols = $subtreeRootId !== null
            ? [Attribute::ID, self::PATH_ATTR_ASCENDOR_ID, self::PATH_ATTR_DESCENDOR_ID]
            : [Attribute::ID];

        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($this->getPathEntityType())
            ->select($selectCols)
            ->where([
                'OR' => [
                    self::PATH_ATTR_ASCENDOR_ID => $idList,
                    self::PATH_ATTR_DESCENDOR_ID => $idList,
                ],
            ])
            ->order(Attribute::ID)
            ->forUpdate()
            ->build();

        $rows = $this->entityManager
            ->getQueryExecutor()
            ->execute($query)
            ->fetchAll(PDO::FETCH_ASSOC);

        if ($subtreeRootId === null) {
            return [];
        }

        $coveredSet = [];

        foreach ($idList as $id) {
            $coveredSet["\0" . $id] = true;
        }

        $missingDescendants = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            if (($row[self::PATH_ATTR_ASCENDOR_ID] ?? null) !== $subtreeRootId) {
                continue;
            }

            $descId = $row[self::PATH_ATTR_DESCENDOR_ID] ?? null;

            if (is_string($descId) && $descId !== '' && !isset($coveredSet["\0" . $descId])) {
                $coveredSet["\0" . $descId] = true;
                $missingDescendants[] = $descId;
            }
        }

        sort($missingDescendants, SORT_STRING);

        return $missingDescendants;
    }

    protected function beforeSave(Entity $entity, array $options = [])
    {
        if ($entity->get(self::ATTR_ORDER) === null && $entity->hasAttribute(self::ATTR_ORDER)) {
            $this->setOrderToEnd($entity);
        }

        parent::beforeSave($entity, $options);
    }

    /**
     * @param array<string, mixed> $options
     * @return void
     */
    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        $parentId = $entity->get(self::ATTR_PARENT_ID);

        $em = $this->entityManager;

        $pathEntityType = $this->getPathEntityType();

        if ($entity->isNew()) {
            if ($parentId) {
                $idExpression = Expression::value($entity->getId());

                $subSelect1 = $em->getQueryBuilder()
                    ->select()
                    ->from($pathEntityType)
                    ->select([
                        self::PATH_ATTR_ASCENDOR_ID,
                        Selection::create($idExpression, self::PATH_ATTR_DESCENDOR_ID),
                    ])
                    ->where([
                        'descendorId' => $parentId,
                    ])
                    ->build();

                $subSelect2 = $em->getQueryBuilder()
                    ->select()
                    ->select([
                        Selection::create($idExpression, self::PATH_ATTR_ASCENDOR_ID),
                        Selection::create($idExpression, self::PATH_ATTR_DESCENDOR_ID),
                    ])
                    ->build();

                $select = $em->getQueryBuilder()
                    ->union()
                    ->all()
                    ->query($subSelect1)
                    ->query($subSelect2)
                    ->build();

                $insert = $em->getQueryBuilder()
                    ->insert()
                    ->into($pathEntityType)
                    ->columns(['ascendorId', 'descendorId'])
                    ->valuesQuery($select)
                    ->build();

                $em->getQueryExecutor()->execute($insert);

                return;
            }

            $insert = $em->getQueryBuilder()
                ->insert()
                ->into($pathEntityType)
                ->columns(['ascendorId', 'descendorId'])
                ->values([
                    'ascendorId' => $entity->getId(),
                    'descendorId' => $entity->getId(),
                ])
                ->build();

            $em->getQueryExecutor()->execute($insert);

            return;
        }

        $hasFetchedParentId = $entity->hasFetched(self::ATTR_PARENT_ID);
        $fetchedRawParentId = $hasFetchedParentId ? $entity->getFetched(self::ATTR_PARENT_ID) : null;
        $fetchedParentId = (is_string($fetchedRawParentId) && $fetchedRawParentId !== '') ? $fetchedRawParentId : null;
        $normalizedParentId = (is_string($parentId) && $parentId !== '') ? $parentId : null;

        if (
            !$entity->isAttributeChanged(self::ATTR_PARENT_ID) ||
            ($hasFetchedParentId && $normalizedParentId === $fetchedParentId)
        ) {
            return;
        }

        $delete = $em->getQueryBuilder()
            ->delete()
            ->from($pathEntityType, 'a')
            ->join(
                $pathEntityType,
                'd',
                [
                    'd.descendorId:' => 'a.descendorId',
                ]
            )
            ->leftJoin(
                $pathEntityType,
                'x',
                [
                    'x.ascendorId:' => 'd.ascendorId',
                    'x.descendorId:' => 'a.ascendorId',
                ]
            )
            ->where([
                'd.ascendorId' => $entity->getId(),
                'x.ascendorId' => null,
            ])
            ->build();

        $em->getQueryExecutor()->execute($delete);

        if (!empty($parentId)) {
            $select = $em->getQueryBuilder()
                ->select()
                ->from($pathEntityType)
                ->select(['ascendorId', 's.descendorId'])
                ->join($pathEntityType, 's')
                ->where([
                    's.ascendorId' => $entity->getId(),
                    'descendorId' => $parentId,
                ])
                ->build();

            $insert = $em->getQueryBuilder()
                ->insert()
                ->into($pathEntityType)
                ->columns(['ascendorId', 'descendorId'])
                ->valuesQuery($select)
                ->build();

            $em->getQueryExecutor()->execute($insert);
        }
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        $pathEntityType = $this->getPathEntityType();

        $em = $this->entityManager;
        $pathRepository = $em->getRDBRepository($pathEntityType);
        $isInTx = $em->getTransactionManager()->isStarted();

        // Use ORDER BY id FOR UPDATE inside active transactions so InnoDB REPEATABLE READ
        // performs a current read on rows already locked by lockPathEntries() (zero new locks)
        // instead of reading a stale MVCC snapshot that could miss concurrently reparented ancestors.
        $ancestorBuilder = $pathRepository
            ->sth()
            ->select([self::PATH_ATTR_ASCENDOR_ID])
            ->where([self::PATH_ATTR_DESCENDOR_ID => $entity->getId()]);

        if ($isInTx) {
            $ancestorBuilder->order(Attribute::ID);
            $ancestorBuilder->forUpdate();
        }

        $ancestorCollection = $ancestorBuilder->find();

        $ancestorIdList = [];

        foreach ($ancestorCollection as $item) {
            $ancestorId = $item->get(self::PATH_ATTR_ASCENDOR_ID);

            if (is_string($ancestorId) && $ancestorId !== '') {
                $ancestorIdList[] = $ancestorId;
            }
        }

        $descendantBuilder = $pathRepository
            ->sth()
            ->select([self::PATH_ATTR_DESCENDOR_ID])
            ->where([self::PATH_ATTR_ASCENDOR_ID => $entity->getId()]);

        if ($isInTx) {
            $descendantBuilder->order(Attribute::ID);
            $descendantBuilder->forUpdate();
        }

        $descendantCollection = $descendantBuilder->find();

        $descendantIdList = [];

        foreach ($descendantCollection as $item) {
            $descendantId = $item->get(self::PATH_ATTR_DESCENDOR_ID);

            if (is_string($descendantId) && $descendantId !== '') {
                $descendantIdList[] = $descendantId;
            }
        }

        if ($ancestorIdList !== [] && $descendantIdList !== []) {
            $deleteTransitive = $em->getQueryBuilder()
                ->delete()
                ->from($pathEntityType)
                ->where([
                    self::PATH_ATTR_ASCENDOR_ID => array_values(array_unique($ancestorIdList)),
                    self::PATH_ATTR_DESCENDOR_ID => array_values(array_unique($descendantIdList)),
                ])
                ->build();

            $em->getQueryExecutor()->execute($deleteTransitive);
        }

        $delete = $em->getQueryBuilder()
            ->delete()
            ->from($pathEntityType)
            ->where([
                'OR' => [
                    self::PATH_ATTR_DESCENDOR_ID => $entity->getId(),
                    self::PATH_ATTR_ASCENDOR_ID => $entity->getId(),
                ],
            ])
            ->build();

        $em->getQueryExecutor()->execute($delete);

        $mapper = $em->getMapper();

        if (!$mapper instanceof BaseMapper) {
            return;
        }

        $mapper->deleteFromDb($entity->getEntityType(), $entity->getId());
    }

    private function setOrderToEnd(Entity $entity): void
    {
        $rawParentId = $entity->get(self::ATTR_PARENT_ID);
        $parentId = (is_string($rawParentId) && $rawParentId !== '') ? $rawParentId : null;

        $where = $parentId === null
            ? [
                'OR' => [
                    [self::ATTR_PARENT_ID => null],
                    [self::ATTR_PARENT_ID => ''],
                ],
            ]
            : [self::ATTR_PARENT_ID => $parentId];

        $where[self::ATTR_ORDER . '!='] = null;

        if (!$entity->isNew()) {
            $where[Attribute::ID . '!='] = $entity->getId();
        }

        $last = $this
            ->where($where)
            ->order(self::ATTR_ORDER, Order::DESC)
            ->findOne();

        $order = $last ? ((int) $last->get(self::ATTR_ORDER) + 1) : 1;

        $entity->set(self::ATTR_ORDER, $order);
    }

    private function getPathEntityType(): string
    {
        return $this->entityType . 'Path';
    }
}
