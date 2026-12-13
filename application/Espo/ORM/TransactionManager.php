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

    private int $nextFrameToken = 0;

    /** @var array<int, int> */
    private array $frameTokenByLevel = [];

    /** @var array<int, list<Closure(): void>> */
    private array $afterCommitCallbacks = [];

    /** @var array<int, list<Closure(): void>> */
    private array $afterRollbackCallbacks = [];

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
     * Register a callback to be invoked if the current transaction (or an enclosing
     * transaction after savepoint release) rolls back. Discarded on outermost commit.
     *
     * @param Closure(): void $callback
     */
    public function addAfterRollbackCallback(Closure $callback): void
    {
        if ($this->level === 0) {
            return;
        }

        $this->afterRollbackCallbacks[$this->level][] = $callback;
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
     * Get the monotonic frame token active at a given nesting level, or null if none.
     */
    public function getFrameTokenAtLevel(int $level): ?int
    {
        return $this->frameTokenByLevel[$level] ?? null;
    }

    /**
     * Run a function in a transaction. Commits if success, rolls back if an exception occurs.
     *
     * @param ?Closure(): void $beforeStartCallback Executed before each outermost beginTransaction()
     *        (including deadlock retries), e.g. to set per-transaction isolation level.
     * @return mixed A function result.
     */
    public function run(Closure $function, ?Closure $beforeStartCallback = null): mixed
    {
        return $this->runInternal($function, beforeStartCallback: $beforeStartCallback);
    }

    /**
     * @param ?Closure(): void $beforeStartCallback
     * @throws PDOException
     */
    private function runInternal(
        Closure $function,
        ?int $counter = null,
        ?Closure $beforeStartCallback = null,
    ): mixed {
        $counter ??= self::MAX_ATTEMPT_COUNT;

        $startLevel = $this->level;
        $isOutermost = $startLevel === 0;

        if ($isOutermost && $beforeStartCallback !== null) {
            $beforeStartCallback();
        }

        $this->start();

        try {
            $result = $function();

            $callbacks = $this->commitTransaction();
        } catch (DeadlockException $e) {
            // The entire transaction is aborted, including save points.
            $innerRollbackCallbacks = !$isOutermost ?
                $this->drainAfterRollbackCallbacksAboveLevel($startLevel) :
                [];

            if ($this->level > $startLevel) {
                $this->level = $startLevel;
                $this->pruneFrameTokensAboveLevel($startLevel);
            }

            if (!$isOutermost) {
                $this->afterCommitCallbacks = [];
                $this->executeAfterRollbackCallbacks($innerRollbackCallbacks);

                throw $e;
            }

            $this->forceRollback();

            $counter--;

            if ($counter === 0) {
                throw $e;
            }

            return $this->runInternal($function, $counter, $beforeStartCallback);
        } catch (Throwable $e) {
            while ($this->level > $startLevel) {
                try {
                    $this->rollback();
                } catch (PDOException) {}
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
            $this->frameTokenByLevel[$this->level] = ++$this->nextFrameToken;

            return;
        }

        $this->pdo->beginTransaction();

        $this->level++;
        $this->frameTokenByLevel[$this->level] = ++$this->nextFrameToken;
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

        if ($completedLevel > 1) {
            $targetLevel = $completedLevel - 1;

            // Release the savepoint BEFORE decrementing $this->level so failures leave
            // $this->level > $startLevel and runInternal() properly rolls back the savepoint.
            $this->releaseSavepointForLevel($targetLevel);

            $commitCallbacks = $this->afterCommitCallbacks[$completedLevel] ?? [];
            unset($this->afterCommitCallbacks[$completedLevel]);

            $rollbackCallbacks = $this->afterRollbackCallbacks[$completedLevel] ?? [];
            unset($this->afterRollbackCallbacks[$completedLevel]);

            $this->level = $targetLevel;
            unset($this->frameTokenByLevel[$completedLevel]);

            foreach ($commitCallbacks as $callback) {
                $this->afterCommitCallbacks[$this->level][] = $callback;
            }

            foreach ($rollbackCallbacks as $callback) {
                $this->afterRollbackCallbacks[$this->level][] = $callback;
            }

            return [];
        }

        $commitCallbacks = $this->afterCommitCallbacks[$completedLevel] ?? [];

        try {
            $this->pdo->commit();
        } catch (Throwable $e) {
            $rollbackCallbacks = $this->drainAllAfterRollbackCallbacks();
            $this->afterCommitCallbacks = [];
            $this->level = 0;
            $this->frameTokenByLevel = [];

            if ($this->pdo->inTransaction()) {
                try {
                    $this->pdo->rollBack();
                } catch (PDOException) {}
            }

            $this->executeAfterRollbackCallbacks($rollbackCallbacks);

            throw $e;
        }

        $this->level = 0;
        $this->frameTokenByLevel = [];
        $this->afterCommitCallbacks = [];
        $this->afterRollbackCallbacks = [];

        return $commitCallbacks;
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
     * @param list<Closure(): void> $callbacks
     */
    private function executeAfterRollbackCallbacks(array $callbacks): void
    {
        foreach (array_reverse($callbacks) as $callback) {
            try {
                $callback();
            } catch (Throwable) {}
        }
    }

    /**
     * @return list<Closure(): void>
     */
    private function drainAfterRollbackCallbacksAboveLevel(int $level): array
    {
        if ($this->afterRollbackCallbacks === []) {
            return [];
        }

        ksort($this->afterRollbackCallbacks);

        $drained = [];

        foreach ($this->afterRollbackCallbacks as $cbLevel => $levelCallbacks) {
            if ($cbLevel <= $level) {
                continue;
            }

            foreach ($levelCallbacks as $callback) {
                $drained[] = $callback;
            }

            unset($this->afterRollbackCallbacks[$cbLevel]);
        }

        return $drained;
    }

    /**
     * @return list<Closure(): void>
     */
    private function drainAllAfterRollbackCallbacks(): array
    {
        if ($this->afterRollbackCallbacks === []) {
            return [];
        }

        ksort($this->afterRollbackCallbacks);

        $all = [];

        foreach ($this->afterRollbackCallbacks as $levelCallbacks) {
            foreach ($levelCallbacks as $callback) {
                $all[] = $callback;
            }
        }

        $this->afterRollbackCallbacks = [];

        return $all;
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
        $this->pruneFrameTokensAboveLevel($this->level);

        if ($this->level > 0) {
            $rollbackCallbacks = $this->afterRollbackCallbacks[$abortedLevel] ?? [];
            unset($this->afterRollbackCallbacks[$abortedLevel]);

            try {
                $this->rollbackToSavepoint();
            } finally {
                $this->executeAfterRollbackCallbacks($rollbackCallbacks);
            }

            return;
        }

        $rollbackCallbacks = $this->drainAllAfterRollbackCallbacks();
        $this->afterCommitCallbacks = [];

        try {
            $this->pdo->rollBack();
        } finally {
            $this->executeAfterRollbackCallbacks($rollbackCallbacks);
        }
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

    private function releaseSavepointForLevel(int $level): void
    {
        $sql = $this->queryComposer->composeReleaseSavepoint('POINT_' . $level);

        $this->pdo->exec($sql);
    }

    private function rollbackToSavepoint(): void
    {
        $sql = $this->queryComposer->composeRollbackToSavepoint($this->getCurrentSavepoint());

        $this->pdo->exec($sql);
    }

    private function forceRollback(): void
    {
        $rollbackCallbacks = $this->drainAllAfterRollbackCallbacks();
        $this->afterCommitCallbacks = [];
        $this->level = 0;
        $this->frameTokenByLevel = [];

        try {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        } catch (PDOException) {}

        $this->executeAfterRollbackCallbacks($rollbackCallbacks);
    }

    private function pruneFrameTokensAboveLevel(int $level): void
    {
        if ($level <= 0) {
            $this->frameTokenByLevel = [];

            return;
        }

        foreach (array_keys($this->frameTokenByLevel) as $frameLevel) {
            if ($frameLevel > $level) {
                unset($this->frameTokenByLevel[$frameLevel]);
            }
        }
    }
}
