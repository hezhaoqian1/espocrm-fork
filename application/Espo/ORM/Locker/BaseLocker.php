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
use WeakReference;

class BaseLocker implements Locker
{
    private bool $isLocked = false;
    private int $lockDepth = 0;
    private int $baseTransactionLevel = 0;
    private bool $trackTransactionLevel = false;
    /** @var list<int> */
    private array $openedLevels = [];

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

        if ($this->openedLevels === []) {
            $this->lockDepth = 0;
            $this->baseTransactionLevel = 0;
            $this->isLocked = false;
            $this->trackTransactionLevel = false;

            return;
        }

        $currentLevel = $this->transactionManager->getLevel();

        while ($this->openedLevels !== [] && end($this->openedLevels) > $currentLevel) {
            array_pop($this->openedLevels);
        }

        $this->lockDepth = count($this->openedLevels);

        if ($this->openedLevels === []) {
            $this->baseTransactionLevel = 0;
            $this->isLocked = false;
            $this->trackTransactionLevel = false;

            return;
        }

        $this->baseTransactionLevel = $this->openedLevels[0] - 1;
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
            $this->openedLevels = [];
        }

        $this->transactionManager->start();

        $levelAfter = $this->transactionManager->getLevel();
        $openedTrackedLevel = null;

        if ($levelAfter > $levelBefore) {
            $this->trackTransactionLevel = true;
            $openedTrackedLevel = $levelAfter;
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

                $this->baseTransactionLevel = 0;
                $this->trackTransactionLevel = false;
                $this->openedLevels = [];
            }

            if ($this->isDeadlockException($e)) {
                throw new DeadlockException($e->getMessage(), previous: $e);
            }

            throw $e;
        }

        if ($openedTrackedLevel !== null) {
            $this->openedLevels[] = $openedTrackedLevel;
            $this->lockDepth = count($this->openedLevels);
        } else {
            $this->lockDepth++;
        }

        $this->isLocked = true;

        if ($this->trackTransactionLevel) {
            $selfRef = WeakReference::create($this);
            $this->transactionManager->addAfterRollbackCallback(static function () use ($selfRef): void {
                $selfRef->get()?->syncWithTransactionManager();
            });
        }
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
                $this->lockDepth = 0;
                $this->baseTransactionLevel = 0;
                $this->isLocked = false;
                $this->trackTransactionLevel = false;
                $this->openedLevels = [];
            }

            return;
        }

        $hasUnclosedInner = false;

        try {
            while ($this->openedLevels !== []) {
                $topLevel = end($this->openedLevels);
                $currentLevel = $this->transactionManager->getLevel();

                if ($currentLevel < $topLevel) {
                    array_pop($this->openedLevels);
                    $this->lockDepth = count($this->openedLevels);

                    continue;
                }

                if ($currentLevel > $topLevel) {
                    $hasUnclosedInner = true;

                    break;
                }

                $this->transactionManager->commit();
                array_pop($this->openedLevels);
                $this->lockDepth = count($this->openedLevels);
            }
        } catch (Throwable $e) {
            $this->cleanupAfterFailedTrackedCommit();

            if ($this->isDeadlockException($e)) {
                throw new DeadlockException($e->getMessage(), previous: $e);
            }

            throw $e;
        } finally {
            $this->syncWithTransactionManager();
        }

        if ($hasUnclosedInner) {
            throw new RuntimeException("Cannot commit lock: an inner transaction or savepoint is still open.");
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
                $this->lockDepth = 0;
                $this->baseTransactionLevel = 0;
                $this->isLocked = false;
                $this->trackTransactionLevel = false;
                $this->openedLevels = [];
            }

            return;
        }

        $firstException = null;
        $hasUnclosedInner = false;

        try {
            while ($this->openedLevels !== []) {
                $topLevel = end($this->openedLevels);
                $currentLevel = $this->transactionManager->getLevel();

                if ($currentLevel < $topLevel) {
                    array_pop($this->openedLevels);
                    $this->lockDepth = count($this->openedLevels);

                    continue;
                }

                if ($currentLevel > $topLevel) {
                    $hasUnclosedInner = true;

                    break;
                }

                array_pop($this->openedLevels);
                $this->lockDepth = count($this->openedLevels);

                try {
                    $this->transactionManager->rollback();
                } catch (Throwable $e) {
                    $firstException ??= $e;
                }
            }

            if ($firstException !== null && $this->openedLevels === [] && !$this->transactionManager->isStarted()) {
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

            if ($hasUnclosedInner) {
                throw new RuntimeException("Cannot rollback lock: an inner transaction or savepoint is still open.");
            }
        } finally {
            $this->syncWithTransactionManager();
        }
    }

    private function cleanupAfterFailedTrackedCommit(): void
    {
        while ($this->openedLevels !== []) {
            $topLevel = end($this->openedLevels);
            $currentLevel = $this->transactionManager->getLevel();

            if ($currentLevel < $topLevel) {
                array_pop($this->openedLevels);
                $this->lockDepth = count($this->openedLevels);

                continue;
            }

            if ($currentLevel > $topLevel) {
                break;
            }

            array_pop($this->openedLevels);
            $this->lockDepth = count($this->openedLevels);

            try {
                $this->transactionManager->rollback();
            } catch (Throwable) {
            }
        }

        $this->syncWithTransactionManager();

        if ($this->openedLevels === [] && !$this->transactionManager->isStarted()) {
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
