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
use Espo\ORM\Query\LockTableBuilder;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\TransactionManager;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

class BaseLocker implements Locker
{
    private bool $isLocked = false;
    private int $lockDepth = 0;
    private int $baseTransactionLevel = 0;
    private bool $trackTransactionLevel = false;
    /** @var list<array{level: int, token: ?int}> */
    private array $openedFrames = [];

    public function __construct(
        private PDO $pdo,
        private QueryComposer $queryComposer,
        private TransactionManager $transactionManager
    ) {}

    /**
     * {@inheritdoc}
     */
    public function isLocked(): bool
    {
        $this->syncWithTransactionManager();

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

    private function syncWithTransactionManager(): void
    {
        if (!$this->trackTransactionLevel) {
            return;
        }

        if ($this->openedFrames === []) {
            $this->resetTrackedState();

            return;
        }

        $currentLevel = $this->transactionManager->getLevel();

        while ($this->openedFrames !== []) {
            $topFrame = end($this->openedFrames);

            if ($topFrame['level'] > $currentLevel) {
                array_pop($this->openedFrames);

                continue;
            }

            if (
                $topFrame['token'] !== null &&
                $this->transactionManager->getFrameTokenAtLevel($topFrame['level']) !== $topFrame['token']
            ) {
                array_pop($this->openedFrames);

                continue;
            }

            break;
        }

        $this->lockDepth = count($this->openedFrames);

        if ($this->openedFrames === []) {
            $this->resetTrackedState();

            return;
        }

        $this->baseTransactionLevel = $this->openedFrames[0]['level'] - 1;
    }

    private function resetTrackedState(): void
    {
        $this->lockDepth = 0;
        $this->baseTransactionLevel = 0;
        $this->isLocked = false;
        $this->trackTransactionLevel = false;
        $this->openedFrames = [];
    }

    private function areOpenedFramesContiguousAtTop(): bool
    {
        if ($this->openedFrames === []) {
            return false;
        }

        $currentLevel = $this->transactionManager->getLevel();
        $topFrame = end($this->openedFrames);

        if ($currentLevel !== $topFrame['level']) {
            return false;
        }

        $count = count($this->openedFrames);

        for ($i = 1; $i < $count; $i++) {
            if ($this->openedFrames[$i]['level'] !== $this->openedFrames[$i - 1]['level'] + 1) {
                return false;
            }
        }

        return true;
    }

    private function lock(string $entityType, bool $exclusive): void
    {
        $this->syncWithTransactionManager();

        $builder = (new LockTableBuilder())->table($entityType);

        $query = $exclusive
            ? $builder->inExclusiveMode()->build()
            : $builder->inShareMode()->build();

        $sql = $this->queryComposer->composeLockTable($query);

        $levelBefore = $this->transactionManager->getLevel();

        if ($this->lockDepth === 0) {
            $this->baseTransactionLevel = $levelBefore;
            $this->trackTransactionLevel = false;
            $this->openedFrames = [];
        }

        $this->transactionManager->start();

        $levelAfter = $this->transactionManager->getLevel();
        /** @var ?array{level: int, token: ?int} $openedTrackedFrame */
        $openedTrackedFrame = null;

        if ($levelAfter > $levelBefore) {
            $this->trackTransactionLevel = true;
            $openedTrackedFrame = [
                'level' => $levelAfter,
                'token' => $this->transactionManager->getFrameTokenAtLevel($levelAfter),
            ];
        }

        try {
            if ($this->pdo->exec($sql) === false) {
                throw new RuntimeException("Failed to lock table '$entityType'.");
            }
        } catch (Throwable $e) {
            try {
                $this->transactionManager->rollback();
            } catch (Throwable) {
            }

            if ($this->lockDepth === 0) {
                if ($this->baseTransactionLevel === 0 && !$this->transactionManager->isStarted()) {
                    try {
                        if ($this->pdo->inTransaction()) {
                            $this->pdo->rollBack();
                        }
                    } catch (PDOException) {
                    }
                }

                $this->resetTrackedState();
            }

            if ($this->isDeadlockException($e)) {
                throw new DeadlockException($e->getMessage(), previous: $e);
            }

            throw $e;
        }

        if ($openedTrackedFrame !== null) {
            $this->openedFrames[] = $openedTrackedFrame;
            $this->lockDepth = count($this->openedFrames);
        } else {
            $this->lockDepth++;
        }

        $this->isLocked = true;
    }

    private function isDeadlockException(Throwable $e): bool
    {
        if (!$e instanceof PDOException || !$e->errorInfo) {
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
        $this->syncWithTransactionManager();

        if (!$this->isLocked) {
            throw new RuntimeException("Can't commit, it was not locked.");
        }

        if (!$this->trackTransactionLevel) {
            $targetLevel = $this->baseTransactionLevel;

            try {
                while ($this->lockDepth > 0) {
                    $this->transactionManager->commit();
                    $this->lockDepth--;
                }
            } catch (Throwable $e) {
                $this->cleanupAfterFailedCommit($targetLevel);

                if ($this->isDeadlockException($e)) {
                    throw new DeadlockException($e->getMessage(), previous: $e);
                }

                throw $e;
            } finally {
                $this->resetTrackedState();
            }

            return;
        }

        if (!$this->areOpenedFramesContiguousAtTop()) {
            throw new RuntimeException("Cannot commit lock: an inner transaction or savepoint is still open.");
        }

        $framesToCommit = $this->openedFrames;
        $this->resetTrackedState();

        try {
            while ($framesToCommit !== []) {
                $topFrame = array_pop($framesToCommit);
                $currentLevel = $this->transactionManager->getLevel();

                if (
                    $topFrame['level'] > $currentLevel ||
                    (
                        $topFrame['token'] !== null &&
                        $this->transactionManager->getFrameTokenAtLevel($topFrame['level']) !== $topFrame['token']
                    )
                ) {
                    continue;
                }

                if ($topFrame['level'] < $currentLevel) {
                    $remainingOuter = array_merge($framesToCommit, [$topFrame]);
                    $this->openedFrames = array_merge($remainingOuter, $this->openedFrames);
                    $this->trackTransactionLevel = true;
                    $this->isLocked = true;

                    throw new RuntimeException(
                        "Cannot commit lock: an inner transaction or savepoint is still open."
                    );
                }

                try {
                    $this->transactionManager->commit();
                } catch (Throwable $e) {
                    $framesToCommit[] = $topFrame;
                    $this->cleanupAfterFailedTrackedCommit($framesToCommit);

                    if ($this->isDeadlockException($e)) {
                        throw new DeadlockException($e->getMessage(), previous: $e);
                    }

                    throw $e;
                }
            }
        } finally {
            $this->syncWithTransactionManager();
        }
    }

    /**
     * {@inheritdoc}
     */
    public function rollback(): void
    {
        $this->syncWithTransactionManager();

        if (!$this->isLocked) {
            throw new RuntimeException("Can't rollback, it was not locked.");
        }

        if (!$this->trackTransactionLevel) {
            $targetLevel = $this->baseTransactionLevel;
            $firstException = null;

            try {
                while ($this->lockDepth > 0) {
                    $this->lockDepth--;

                    try {
                        $this->transactionManager->rollback();
                    } catch (Throwable $e) {
                        $firstException ??= $e;
                    }
                }

                if ($firstException !== null && $targetLevel === 0 && !$this->transactionManager->isStarted()) {
                    try {
                        if ($this->pdo->inTransaction()) {
                            $this->pdo->rollBack();
                        }
                    } catch (PDOException) {
                    }
                }

                if ($firstException !== null) {
                    throw $firstException;
                }
            } finally {
                $this->resetTrackedState();
            }

            return;
        }

        if (!$this->areOpenedFramesContiguousAtTop()) {
            throw new RuntimeException("Cannot rollback lock: an inner transaction or savepoint is still open.");
        }

        $framesToRollback = $this->openedFrames;
        $this->resetTrackedState();
        $firstException = null;

        try {
            while ($framesToRollback !== []) {
                $topFrame = array_pop($framesToRollback);
                $currentLevel = $this->transactionManager->getLevel();

                if (
                    $topFrame['level'] > $currentLevel ||
                    (
                        $topFrame['token'] !== null &&
                        $this->transactionManager->getFrameTokenAtLevel($topFrame['level']) !== $topFrame['token']
                    )
                ) {
                    continue;
                }

                if ($topFrame['level'] < $currentLevel) {
                    $remainingOuter = array_merge($framesToRollback, [$topFrame]);
                    $this->openedFrames = array_merge($remainingOuter, $this->openedFrames);
                    $this->trackTransactionLevel = true;
                    $this->isLocked = true;
                    $firstException ??= new RuntimeException(
                        "Cannot rollback lock: an inner transaction or savepoint is still open."
                    );

                    break;
                }

                try {
                    $this->transactionManager->rollback();
                } catch (Throwable $e) {
                    $firstException ??= $e;
                }
            }

            if ($firstException !== null && $this->openedFrames === [] && !$this->transactionManager->isStarted()) {
                try {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                } catch (PDOException) {
                }
            }

            if ($firstException !== null) {
                throw $firstException;
            }
        } finally {
            $this->syncWithTransactionManager();
        }
    }

    /**
     * @param list<array{level: int, token: ?int}> $framesToClean
     */
    private function cleanupAfterFailedTrackedCommit(array $framesToClean): void
    {
        while ($framesToClean !== []) {
            $topFrame = array_pop($framesToClean);
            $currentLevel = $this->transactionManager->getLevel();

            if (
                $topFrame['level'] > $currentLevel ||
                (
                    $topFrame['token'] !== null &&
                    $this->transactionManager->getFrameTokenAtLevel($topFrame['level']) !== $topFrame['token']
                )
            ) {
                continue;
            }

            if ($topFrame['level'] < $currentLevel) {
                $remainingOuter = array_merge($framesToClean, [$topFrame]);
                $this->openedFrames = array_merge($remainingOuter, $this->openedFrames);
                $this->trackTransactionLevel = true;
                $this->isLocked = true;

                break;
            }

            try {
                $this->transactionManager->rollback();
            } catch (Throwable) {
            }
        }

        $this->syncWithTransactionManager();

        if ($this->openedFrames === [] && !$this->transactionManager->isStarted()) {
            try {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } catch (PDOException) {
            }
        }
    }

    private function cleanupAfterFailedCommit(int $targetLevel): void
    {
        $remaining = max(
            $this->lockDepth,
            max(0, $this->transactionManager->getLevel() - $targetLevel)
        );

        while ($remaining > 0 && $this->transactionManager->getLevel() > $targetLevel) {
            $remaining--;

            try {
                $this->transactionManager->rollback();
            } catch (Throwable) {
            }
        }

        if ($targetLevel === 0 && !$this->transactionManager->isStarted()) {
            try {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } catch (PDOException) {
            }
        }
    }
}
