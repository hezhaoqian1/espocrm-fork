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

namespace Espo\ORM;

use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\QueryComposer\QueryComposer;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use Closure;

class TransactionManager
{
    private int $level = 0;

    /** @var array<int, list<Closure(): void>> */
    private array $afterCommitCallbacks = [];

    private const int MAX_ATTEMPT_COUNT = 4;

    public function __construct(private PDO $pdo, private QueryComposer $queryComposer)
    {}

    /**
     * Register a callback to be invoked once the outermost transaction commits.
     * If no transaction is active, the callback is invoked immediately.
     *
     * @param Closure(): void $callback
     */
    public function addAfterCommitCallback(Closure $callback): void
    {
        if ($this->level === 0) {
            $callback();

            return;
        }

        $this->afterCommitCallbacks[$this->level][] = $callback;
    }

    /**
     * Whether a transaction is started.
     */
    public function isStarted(): bool
    {
        return $this->level > 0;
    }

    /**
     * Get a current nesting level.
     */
    public function getLevel(): int
    {
        return $this->level;
    }

    /**
     * Run a function in a transaction. Commits if success, rolls back if an exception occurs.
     *
     * @return mixed A function result.
     */
    public function run(Closure $function): mixed
    {
        return $this->runInternal($function);
    }

    /**
     * @throws PDOException
     */
    private function runInternal(Closure $function, ?int $counter = null): mixed
    {
        $counter ??= self::MAX_ATTEMPT_COUNT;

        $startLevel = $this->level;
        $isOutermost = $startLevel === 0;

        $this->start();

        try {
            $result = $function();

            $callbacks = $this->commitTransaction();
        } catch (DeadlockException $e) {
            // The entire transaction is aborted, including save points.
            if ($this->level > $startLevel) {
                $this->level--;
            }

            if (!$isOutermost) {
                $this->afterCommitCallbacks = [];

                throw $e;
            }

            $this->forceRollback();

            $counter--;

            if ($counter === 0) {
                throw $e;
            }

            return $this->runInternal($function, $counter);
        } catch (Throwable $e) {
            if ($this->level > $startLevel) {
                $this->rollback();
            }

            /** @var PDOException $e */
            throw $e;
        }

        $this->executeAfterCommitCallbacks($callbacks);

        return $result;
    }

    /**
     * Start a transaction.
     */
    public function start(): void
    {
        if ($this->level > 0) {
            $this->createSavepoint();

            $this->level++;

            return;
        }

        $this->pdo->beginTransaction();

        $this->level++;
    }

    /**
     * Commit a transaction.
     */
    public function commit(): void
    {
        $callbacks = $this->commitTransaction();

        $this->executeAfterCommitCallbacks($callbacks);
    }

    /**
     * @return list<Closure(): void>
     */
    private function commitTransaction(): array
    {
        if ($this->level === 0) {
            throw new RuntimeException("Can't commit not started transaction.");
        }

        $completedLevel = $this->level;
        $callbacks = $this->afterCommitCallbacks[$completedLevel] ?? [];
        unset($this->afterCommitCallbacks[$completedLevel]);

        $this->level--;

        if ($this->level > 0) {
            $this->releaseSavepoint();

            foreach ($callbacks as $callback) {
                $this->afterCommitCallbacks[$this->level][] = $callback;
            }

            return [];
        }

        $this->afterCommitCallbacks = [];

        $this->pdo->commit();

        return $callbacks;
    }

    /**
     * @param list<Closure(): void> $callbacks
     */
    private function executeAfterCommitCallbacks(array $callbacks): void
    {
        $firstException = null;

        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $e) {
                $firstException ??= $e;
            }
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Rollback a transaction.
     */
    public function rollback(): void
    {
        if ($this->level === 0) {
            throw new RuntimeException("Can't rollback not started transaction.");
        }

        $abortedLevel = $this->level;
        unset($this->afterCommitCallbacks[$abortedLevel]);

        $this->level--;

        if ($this->level > 0) {
            $this->rollbackToSavepoint();

            return;
        }

        $this->afterCommitCallbacks = [];

        $this->pdo->rollBack();
    }

    private function getCurrentSavepoint(): string
    {
        return 'POINT_' . $this->level;
    }

    private function createSavepoint(): void
    {
        $sql = $this->queryComposer->composeCreateSavepoint($this->getCurrentSavepoint());

        $this->pdo->exec($sql);
    }

    private function releaseSavepoint(): void
    {
        $sql = $this->queryComposer->composeReleaseSavepoint($this->getCurrentSavepoint());

        $this->pdo->exec($sql);
    }

    private function rollbackToSavepoint(): void
    {
        $sql = $this->queryComposer->composeRollbackToSavepoint($this->getCurrentSavepoint());

        $this->pdo->exec($sql);
    }

    private function forceRollback(): void
    {
        $this->afterCommitCallbacks = [];

        try {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        } catch (PDOException) {}
    }
}
