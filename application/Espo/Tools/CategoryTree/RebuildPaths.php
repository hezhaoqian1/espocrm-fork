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

namespace Espo\Tools\CategoryTree;

use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Error;
use Espo\Core\Repositories\CategoryTree;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\LockTableBuilder;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Selection;
use PDO;
use Throwable;

/**
 * Rebuild category tree paths.
 */
class RebuildPaths
{
    private const string ATTR_PARENT_ID = 'parentId';
    private const string PATH_ATTR_ASCENDOR_ID = 'ascendorId';
    private const string PATH_ATTR_DESCENDOR_ID = 'descendorId';
    private const int MAX_DEPTH = 1000;
    private const int INSERT_BATCH_SIZE = 500;
    private const int MAX_REBUILD_RETRIES = 5;

    private EntityManager $entityManager;

    /** @var array<string, true> */
    private array $legacyVisited = [];
    private int $legacyDepth = 0;

    public function __construct(EntityManager $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    /**
     * @throws Error
     * @throws Conflict
     */
    public function run(string $entityType): void
    {
        if (
            $entityType === '' ||
            !$this->entityManager->hasRepository($entityType) ||
            !$this->entityManager->getRepository($entityType) instanceof CategoryTree
        ) {
            throw new Error("Bad entity type.");
        }

        $pathEntityType = $entityType . 'Path';
        $defs = $this->entityManager->getDefs();

        if ($defs->hasEntity($entityType) && !$defs->hasEntity($pathEntityType)) {
            throw new Error("Path entity type '{$pathEntityType}' does not exist.");
        }

        $transactionManager = $this->entityManager->getTransactionManager();
        $isNestedTx = $transactionManager->isStarted();

        for ($attempt = 0; $attempt < self::MAX_REBUILD_RETRIES; $attempt++) {
            try {
                $transactionManager->run(function () use ($entityType, $pathEntityType): void {
                    $isPostgresql = $this->isPostgresql();

                    // On PostgreSQL, EXCLUSIVE mode on the category table prevents concurrent root INSERTs
                    // from slipping past row-level FOR UPDATE under READ COMMITTED while leaving plain
                    // SELECT readers unblocked and preserving global lock order (category -> *_path).
                    if ($isPostgresql) {
                        $lockTableQuery = LockTableBuilder::create()
                            ->table($entityType)
                            ->inExclusiveMode()
                            ->build();

                        $this->entityManager->getQueryExecutor()->execute($lockTableQuery);
                    }

                    // Global lock order matching Core\Repositories\CategoryTree and Tools\CategoryTree\MoveService:
                    // category table (ORDER BY id ASC FOR UPDATE) FIRST, *_path table (ORDER BY id ASC FOR UPDATE) SECOND.
                    $rawParentMap = $this->fetchAndLockCategoryParentMap($entityType);
                    $effectiveParentMap = $this->validateAndResolveParentMap($rawParentMap, $entityType);

                    $this->lockPathTable($pathEntityType);
                    $this->clearTable($entityType);

                    // READ COMMITTED defense (e.g. MySQL/MariaDB READ COMMITTED):
                    // verify no new category row was committed between snapshot lock and clearTable().
                    // Skipped on PostgreSQL (already protected by EXCLUSIVE table lock) and on
                    // MySQL/MariaDB REPEATABLE READ / SERIALIZABLE (where InnoDB next-key + supremum locks
                    // block concurrent inserts and a plain SELECT in a nested tx could read a stale RV_0).
                    if (!$isPostgresql && !$this->isRepeatableReadOrSerializable()) {
                        $this->assertNoConcurrentCategoryInsert($entityType, $rawParentMap);
                    }

                    $this->insertClosureRows($pathEntityType, $effectiveParentMap);
                });

                return;
            } catch (Conflict $e) {
                if ($isNestedTx || $attempt === self::MAX_REBUILD_RETRIES - 1) {
                    throw $e;
                }
            }
        }
    }

    private function isPostgresql(): bool
    {
        try {
            return $this->entityManager->getPDO()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        } catch (Throwable) {
            return false;
        }
    }

    private function isRepeatableReadOrSerializable(): bool
    {
        try {
            $pdo = $this->entityManager->getPDO();

            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return false;
            }

            $isolation = $this->querySessionIsolation($pdo, 'SELECT @@transaction_isolation')
                ?? $this->querySessionIsolation($pdo, 'SELECT @@tx_isolation');

            if ($isolation === null) {
                return false;
            }

            $normalized = strtoupper(str_replace(' ', '-', trim($isolation)));

            return $normalized === 'REPEATABLE-READ' || $normalized === 'SERIALIZABLE';
        } catch (Throwable) {
            return false;
        }
    }

    private function querySessionIsolation(PDO $pdo, string $sql): ?string
    {
        try {
            $stmt = $pdo->query($sql);

            if ($stmt === false) {
                return null;
            }

            $value = $stmt->fetchColumn(0);
            $stmt->closeCursor();

            return is_string($value) && $value !== '' ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Non-locking post-clear check ensuring no live category was inserted concurrently
     * before clearTable() (which would have deleted the new category's *_path rows).
     *
     * @param array<string, ?string> $rawParentMap
     * @throws Conflict
     */
    private function assertNoConcurrentCategoryInsert(string $entityType, array $rawParentMap): void
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($entityType)
            ->select([Attribute::ID])
            ->build();

        $rows = $this->entityManager
            ->getQueryExecutor()
            ->execute($query)
            ->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $rowId = $row[Attribute::ID] ?? null;

            if (is_string($rowId) && $rowId !== '' && !array_key_exists("\0" . $rowId, $rawParentMap)) {
                throw new Conflict("Concurrent category insert detected during path rebuild.");
            }
        }
    }

    /**
     * @return array<string, ?string> Keyed by "\0" . $id -> normalized ?string parentId.
     */
    private function fetchAndLockCategoryParentMap(string $entityType): array
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($entityType)
            ->select([Attribute::ID, self::ATTR_PARENT_ID])
            ->order(Attribute::ID, Order::ASC)
            ->forUpdate()
            ->build();

        $rows = $this->entityManager
            ->getQueryExecutor()
            ->execute($query)
            ->fetchAll(PDO::FETCH_ASSOC);

        /** @var array<string, ?string> $parentMap */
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
     * Validate acyclicity and depth bounds iteratively in O(N) time and space,
     * normalizing dangling/deleted parent references to null (root).
     *
     * @param array<string, ?string> $rawParentMap
     * @return array<string, ?string>
     * @throws Error
     */
    private function validateAndResolveParentMap(array $rawParentMap, string $entityType): array
    {
        /** @var array<string, ?string> $effectiveParentMap */
        $effectiveParentMap = [];

        foreach ($rawParentMap as $key => $parentId) {
            if ($parentId !== null && array_key_exists("\0" . $parentId, $rawParentMap)) {
                $effectiveParentMap[$key] = $parentId;
            } else {
                $effectiveParentMap[$key] = null;
            }
        }

        /** @var array<string, int> $state 1 = visiting, 2 = validated */
        $state = [];
        /** @var array<string, int> $depth Validated ancestor edge count (0 for root) */
        $depth = [];

        foreach ($effectiveParentMap as $startKey => $_) {
            if (($state[$startKey] ?? 0) === 2) {
                continue;
            }

            /** @var list<string> $chain */
            $chain = [];
            $currentKey = $startKey;
            $baseDepth = -1;

            while (true) {
                $currentState = $state[$currentKey] ?? 0;

                if ($currentState === 1) {
                    $offendingId = substr($currentKey, 1);

                    throw new Error(
                        "Circular reference detected in category tree '{$entityType}' at ID '{$offendingId}'."
                    );
                }

                if ($currentState === 2) {
                    $baseDepth = $depth[$currentKey];

                    break;
                }

                $state[$currentKey] = 1;
                $chain[] = $currentKey;

                $parentId = $effectiveParentMap[$currentKey];

                if ($parentId === null) {
                    $baseDepth = -1;

                    break;
                }

                $currentKey = "\0" . $parentId;
            }

            for ($i = count($chain) - 1; $i >= 0; $i--) {
                $nodeKey = $chain[$i];
                $baseDepth++;

                if ($baseDepth > self::MAX_DEPTH) {
                    throw new Error(
                        "Category tree '{$entityType}' exceeds maximum depth of " . self::MAX_DEPTH . "."
                    );
                }

                $depth[$nodeKey] = $baseDepth;
                $state[$nodeKey] = 2;
            }
        }

        return $effectiveParentMap;
    }

    private function lockPathTable(string $pathEntityType): void
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($pathEntityType)
            ->select([Attribute::ID])
            ->order(Attribute::ID, Order::ASC)
            ->forUpdate()
            ->build();

        $stmt = $this->entityManager->getQueryExecutor()->execute($query);
        $stmt->closeCursor();
    }

    private function clearTable(string $entityType): void
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->delete()
            ->from($entityType . 'Path')
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);
    }

    /**
     * @param array<string, ?string> $effectiveParentMap
     */
    private function insertClosureRows(string $pathEntityType, array $effectiveParentMap): void
    {
        /** @var list<array{ascendorId: string, descendorId: string}> $batch */
        $batch = [];

        foreach ($effectiveParentMap as $nodeKey => $_) {
            $descendorId = substr($nodeKey, 1);

            /** @var list<string> $ancestors */
            $ancestors = [];
            $currentKey = $nodeKey;

            while (true) {
                $ancestors[] = substr($currentKey, 1);
                $parentId = $effectiveParentMap[$currentKey];

                if ($parentId === null) {
                    break;
                }

                $currentKey = "\0" . $parentId;
            }

            for ($i = count($ancestors) - 1; $i >= 0; $i--) {
                $batch[] = [
                    self::PATH_ATTR_ASCENDOR_ID => $ancestors[$i],
                    self::PATH_ATTR_DESCENDOR_ID => $descendorId,
                ];

                if (count($batch) >= self::INSERT_BATCH_SIZE) {
                    $this->flushPathBatch($pathEntityType, $batch);
                    $batch = [];
                }
            }
        }

        if ($batch !== []) {
            $this->flushPathBatch($pathEntityType, $batch);
        }
    }

    /**
     * @param non-empty-list<array{ascendorId: string, descendorId: string}> $batch
     */
    private function flushPathBatch(string $pathEntityType, array $batch): void
    {
        $insert = $this->entityManager
            ->getQueryBuilder()
            ->insert()
            ->into($pathEntityType)
            ->columns([self::PATH_ATTR_ASCENDOR_ID, self::PATH_ATTR_DESCENDOR_ID])
            ->values($batch)
            ->build();

        $this->entityManager->getQueryExecutor()->execute($insert);
    }

    /**
     * @internal Legacy recursive branch helper retained for backward compatibility; run() uses the transactional batched rebuilder.
     * @throws Error
     */
    protected function processBranch(string $entityType, ?string $parentId): void
    {
        $collection = $this->entityManager
            ->getRDBRepository($entityType)
            ->sth()
            ->where([self::ATTR_PARENT_ID => $parentId])
            ->find();

        foreach ($collection as $entity) {
            $this->processEntity($entity);
        }
    }

    /**
     * @internal Legacy entity helper retained for backward compatibility; run() uses the transactional batched rebuilder.
     * @throws Error
     */
    protected function processEntity(Entity $entity): void
    {
        $entityId = $entity->getId();
        $entityType = $entity->getEntityType();

        if ($this->legacyDepth > self::MAX_DEPTH) {
            throw new Error(
                "Category tree '{$entityType}' exceeds maximum depth of " . self::MAX_DEPTH . "."
            );
        }

        $visitedKey = "\0" . $entityId;

        if (isset($this->legacyVisited[$visitedKey])) {
            throw new Error(
                "Circular reference detected in category tree '{$entityType}' at ID '{$entityId}'."
            );
        }

        $this->legacyVisited[$visitedKey] = true;
        $this->legacyDepth++;

        try {
            $parentId = $entity->get(self::ATTR_PARENT_ID);
            $pathEntityType = $entityType . 'Path';

            if (is_string($parentId) && $parentId !== '') {
                $subSelect1 = $this->entityManager
                    ->getQueryBuilder()
                    ->select()
                    ->from($pathEntityType)
                    ->select([
                        self::PATH_ATTR_ASCENDOR_ID,
                        Selection::create(Expression::value($entityId), self::PATH_ATTR_DESCENDOR_ID),
                    ])
                    ->where([
                        self::PATH_ATTR_DESCENDOR_ID => $parentId,
                    ])
                    ->build();

                $insert = $this->entityManager
                    ->getQueryBuilder()
                    ->insert()
                    ->into($pathEntityType)
                    ->columns([self::PATH_ATTR_ASCENDOR_ID, self::PATH_ATTR_DESCENDOR_ID])
                    ->valuesQuery($subSelect1)
                    ->build();

                $this->entityManager->getQueryExecutor()->execute($insert);
            }

            $insert = $this->entityManager
                ->getQueryBuilder()
                ->insert()
                ->into($pathEntityType)
                ->columns([self::PATH_ATTR_ASCENDOR_ID, self::PATH_ATTR_DESCENDOR_ID])
                ->values([
                    self::PATH_ATTR_ASCENDOR_ID => $entityId,
                    self::PATH_ATTR_DESCENDOR_ID => $entityId,
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($insert);

            $this->processBranch($entityType, $entityId);
        } finally {
            $this->legacyDepth--;
            unset($this->legacyVisited[$visitedKey]);
        }
    }
}
