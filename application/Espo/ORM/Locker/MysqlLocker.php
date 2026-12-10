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

namespace Espo\ORM\Locker;

use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\Query\LockTableBuilder;
use Espo\ORM\TransactionManager;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Transactions within locking is not supported for MySQL.
 */
class MysqlLocker implements Locker
{
    private MysqlQueryComposer $queryComposer;
    /** @phpstan-ignore-next-line */
    private TransactionManager $transactionManager;

    private bool $isLocked = false;

    public function __construct(
        private PDO $pdo,
        QueryComposer $queryComposer,
        TransactionManager $transactionManager
    ) {
        $this->transactionManager = $transactionManager;

        if (!$queryComposer instanceof MysqlQueryComposer) {
            throw new RuntimeException();
        }

        $this->queryComposer = $queryComposer;
    }

    /**
     * {@inheritdoc}
     */
    public function isLocked(): bool
    {
        return $this->isLocked;
    }
    /**
     * {@inheritdoc}
     */
    public function lockExclusive(string $entityType): void
    {
        $this->lock($entityType, true);
    }

    /**
     * {@inheritdoc}
     */
    public function lockShare(string $entityType): void
    {
        $this->lock($entityType, false);
    }

    private function lock(string $entityType, bool $exclusive): void
    {
        $builder = (new LockTableBuilder())->table($entityType);

        $query = $exclusive
            ? $builder->inExclusiveMode()->build()
            : $builder->inShareMode()->build();

        $sql = $this->queryComposer->composeLockTable($query);

        try {
            if ($this->pdo->exec($sql) === false) {
                throw new RuntimeException("Failed to lock table '$entityType'.");
            }
        } catch (PDOException $e) {
            if ($this->isDeadlockException($e)) {
                throw new DeadlockException($e->getMessage(), previous: $e);
            }

            throw $e;
        }

        $this->isLocked = true;
    }

    private function isDeadlockException(PDOException $e): bool
    {
        if (!$e->errorInfo) {
            return false;
        }

        $state = $e->errorInfo[0] ?? null;

        if ($state === '40P01') {
            return true;
        }

        if ($state === 'HY000' && (int) ($e->errorInfo[1] ?? 0) === 1020) {
            return true;
        }

        return $state === '40001' && (int) ($e->errorInfo[1] ?? 0) === 1213;
    }

    /**
     * {@inheritdoc}
     */
    public function commit(): void
    {
        if (!$this->isLocked) {
            throw new RuntimeException("Can't commit, it was not locked.");
        }

        $this->isLocked = false;

        $sql = $this->queryComposer->composeUnlockTables();

        if ($this->pdo->exec($sql) === false) {
            throw new RuntimeException("Failed to unlock tables.");
        }
    }

    /**
     * Lift locking.
     * Rolling back within locking is not supported for MySQL.
     */
    public function rollback(): void
    {
        if (!$this->isLocked) {
            throw new RuntimeException("Can't rollback, it was not locked.");
        }

        $this->isLocked = false;

        $sql = $this->queryComposer->composeUnlockTables();

        if ($this->pdo->exec($sql) === false) {
            throw new RuntimeException("Failed to unlock tables.");
        }
    }
}
