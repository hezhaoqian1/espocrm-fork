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

namespace tests\unit\Espo\ORM;

use Espo\ORM\EntityFactory;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Locker\BaseLocker;
use Espo\ORM\Metadata;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\TransactionManager;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

class BaseLockerTest extends TestCase
{
    private $transactionManager;
    private $locker;
    private $pdo;

    protected function setUp() : void
    {
        $this->pdo = $this->createMock(PDO::class);

        $entityFactory = $this->createMock(EntityFactory::class);

        $metadata = $this->getMockBuilder(Metadata::class)->disableOriginalConstructor()->getMock();

        $this->transactionManager = $this->getMockBuilder(TransactionManager::class)
            ->disableOriginalConstructor()->getMock();

        $composer = new MysqlQueryComposer($this->pdo, $entityFactory, $metadata);

        $this->locker = new BaseLocker($this->pdo, $composer, $this->transactionManager);
    }

    public function testLockCommit()
    {
        $this->transactionManager
            ->expects($this->exactly(2))
            ->method('start');

        $invokedCount = $this->exactly(2);

        $this->pdo
            ->expects($invokedCount)
            ->method('exec')
            ->willReturnCallback(function ($sql) use ($invokedCount) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals('LOCK TABLES `account` WRITE', $sql);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals('LOCK TABLES `contact` READ', $sql);
                }

                return 1;
            });

        $this->transactionManager
            ->expects($this->exactly(2))
            ->method('commit');

        $this->locker->lockExclusive('Account');
        $this->locker->lockShare('Contact');

        $this->assertTrue($this->locker->isLocked());

        $this->locker->commit();

        $this->assertFalse($this->locker->isLocked());
    }

    public function testLockRollback()
    {
        $this->transactionManager
            ->expects($this->exactly(2))
            ->method('start');

        $invokedCount = $this->exactly(2);

        $this->pdo
            ->expects($invokedCount)
            ->method('exec')
            ->willReturnCallback(function ($sql) use ($invokedCount) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals('LOCK TABLES `account` WRITE', $sql);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals('LOCK TABLES `contact` READ', $sql);
                }

                return 1;
            });

        $this->transactionManager
            ->expects($this->exactly(2))
            ->method('rollback');

        $this->locker->lockExclusive('Account');
        $this->locker->lockShare('Contact');

        $this->assertTrue($this->locker->isLocked());

        $this->locker->rollback();

        $this->assertFalse($this->locker->isLocked());
    }

    public function testNestedLockCommitAndRollbackCloseAllRealTransactionLevels(): void
    {
        $pdoCommit = $this->createMock(PDO::class);
        $pdoCommit->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdoCommit->method('exec')->willReturn(0);
        $pdoCommit->expects($this->once())->method('commit')->willReturn(true);

        $composer = new PostgresqlQueryComposer(
            $pdoCommit,
            $this->createMock(EntityFactory::class),
            $this->getMockBuilder(Metadata::class)->disableOriginalConstructor()->getMock(),
        );
        $txCommit = new TransactionManager($pdoCommit, $composer);
        $lockerCommit = new BaseLocker($pdoCommit, $composer, $txCommit);

        $lockerCommit->lockExclusive('Account');
        $lockerCommit->lockShare('Contact');
        $this->assertSame(2, $txCommit->getLevel());

        $lockerCommit->commit();

        $this->assertFalse($lockerCommit->isLocked());
        $this->assertFalse($txCommit->isStarted(), 'Nested lock commit must release savepoint and commit outer tx.');

        $pdoRollback = $this->createMock(PDO::class);
        $pdoRollback->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdoRollback->method('exec')->willReturn(0);
        $pdoRollback->expects($this->once())->method('rollBack')->willReturn(true);

        $txRollback = new TransactionManager($pdoRollback, $composer);
        $lockerRollback = new BaseLocker($pdoRollback, $composer, $txRollback);

        $lockerRollback->lockExclusive('Account');
        $lockerRollback->lockShare('Contact');
        $lockerRollback->rollback();

        $this->assertFalse($lockerRollback->isLocked());
        $this->assertFalse($txRollback->isStarted(), 'Nested lock rollback must roll back all started tx levels.');
    }

    public function testCommitFailureTranslatesDeadlocksAndRollsBackAbortedPdoTransaction(): void
    {
        $deadlockCases = [
            'PG 40P01' => ['40P01', 7, 'deadlock detected'],
            'MySQL 40001/1213' => ['40001', 1213, 'Deadlock found'],
            'MariaDB HY000/1020' => ['HY000', 1020, 'Record has changed'],
        ];

        $entityFactory = $this->createMock(EntityFactory::class);
        $metadata = $this->getMockBuilder(Metadata::class)->disableOriginalConstructor()->getMock();

        foreach ($deadlockCases as $label => $errorInfo) {
            $inTx = false;
            $pdo = $this->createMock(PDO::class);
            $pdo->expects($this->once())->method('beginTransaction')->willReturnCallback(
                function () use (&$inTx): bool {
                    $inTx = true;

                    return true;
                }
            );
            $pdo->method('exec')->willReturn(0);
            $pdo->method('inTransaction')->willReturnCallback(
                function () use (&$inTx): bool {
                    return $inTx;
                }
            );
            $pdo->expects($this->once())->method('rollBack')->willReturnCallback(
                function () use (&$inTx): bool {
                    $inTx = false;

                    return true;
                }
            );

            $pdoException = new PDOException("Commit failure ($label)");
            $pdoException->errorInfo = $errorInfo;
            $pdo->expects($this->once())->method('commit')->willThrowException($pdoException);

            $composer = new PostgresqlQueryComposer($pdo, $entityFactory, $metadata);
            $tx = new TransactionManager($pdo, $composer);
            $locker = new BaseLocker($pdo, $composer, $tx);

            $locker->lockExclusive('Account');

            try {
                $locker->commit();
                $this->fail("Expected DeadlockException for $label.");
            } catch (DeadlockException $e) {
                $this->assertSame($pdoException, $e->getPrevious());
                $this->assertFalse($locker->isLocked());
                $this->assertFalse($tx->isStarted());
            }
        }

        // Non-deadlock PDOException (e.g. deferred constraint 23505) passes through AND rolls back aborted tx.
        $inTx2 = false;
        $pdoConstraint = $this->createMock(PDO::class);
        $pdoConstraint->expects($this->once())->method('beginTransaction')->willReturnCallback(
            function () use (&$inTx2): bool {
                $inTx2 = true;

                return true;
            }
        );
        $pdoConstraint->method('exec')->willReturn(0);
        $pdoConstraint->method('inTransaction')->willReturnCallback(
            function () use (&$inTx2): bool {
                return $inTx2;
            }
        );
        $pdoConstraint->expects($this->once())->method('rollBack')->willReturnCallback(
            function () use (&$inTx2): bool {
                $inTx2 = false;

                return true;
            }
        );

        $constraintException = new PDOException('Deferred unique violation');
        $constraintException->errorInfo = ['23505', 7, 'unique_violation'];
        $pdoConstraint->expects($this->once())->method('commit')->willThrowException($constraintException);

        $composer2 = new PostgresqlQueryComposer($pdoConstraint, $entityFactory, $metadata);
        $tx2 = new TransactionManager($pdoConstraint, $composer2);
        $locker2 = new BaseLocker($pdoConstraint, $composer2, $tx2);

        $locker2->lockExclusive('Account');

        try {
            $locker2->commit();
            $this->fail('Expected non-deadlock PDOException to pass through.');
        } catch (PDOException $e) {
            $this->assertNotInstanceOf(DeadlockException::class, $e);
            $this->assertSame($constraintException, $e);
            $this->assertFalse($locker2->isLocked());
        }
    }

    public function testNestedRollbackUnwindsOuterTransactionWhenInnerSavepointRollbackThrows(): void
    {
        $entityFactory = $this->createMock(EntityFactory::class);
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn([]);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willReturn(true);
        $pdo->method('inTransaction')->willReturn(false);

        $savepointException = new PDOException('SQLSTATE[42000]: SAVEPOINT POINT_1 does not exist');
        $savepointException->errorInfo = ['42000', 1305, 'SAVEPOINT POINT_1 does not exist'];

        $pdo->method('exec')->willReturnCallback(
            function (string $sql) use ($savepointException): int {
                if (str_contains($sql, 'TO SAVEPOINT')) {
                    throw $savepointException;
                }

                return 0;
            }
        );

        $composer = new PostgresqlQueryComposer($pdo, $entityFactory, $metadata);
        $tx = new TransactionManager($pdo, $composer);
        $locker = new BaseLocker($pdo, $composer, $tx);

        $locker->lockExclusive('Account');
        $locker->lockShare('Contact');

        $this->assertSame(2, $tx->getLevel());

        try {
            $locker->rollback();
            $this->fail('Expected savepoint PDOException to be rethrown.');
        } catch (PDOException $e) {
            $this->assertSame($savepointException, $e);
            $this->assertFalse($locker->isLocked());
            $this->assertFalse($tx->isStarted());
            $this->assertSame(0, $tx->getLevel());
        }
    }

    public function testNestedAndOuterTxSavepointReleaseFailureUnwindsToPreLockLevel(): void
    {
        $entityFactory = $this->createMock(EntityFactory::class);
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn([]);

        // Case 1: lockDepth = 2 (no outer tx), RELEASE SAVEPOINT throws deadlock 40P01 ->
        // must unwind TransactionManager to level 0, roll back PDO transaction, and clear lock state.
        $inTx1 = false;
        $pdo1 = $this->createMock(PDO::class);
        $pdo1->expects($this->once())->method('beginTransaction')->willReturnCallback(
            function () use (&$inTx1): bool {
                $inTx1 = true;

                return true;
            }
        );
        $pdo1->method('inTransaction')->willReturnCallback(static function () use (&$inTx1): bool {
            return $inTx1;
        });
        $pdo1->expects($this->once())->method('rollBack')->willReturnCallback(
            function () use (&$inTx1): bool {
                $inTx1 = false;

                return true;
            }
        );

        $releaseDeadlock = new PDOException('SQLSTATE[40P01]: deadlock detected on RELEASE SAVEPOINT');
        $releaseDeadlock->errorInfo = ['40P01', 7, 'deadlock detected'];

        $pdo1->method('exec')->willReturnCallback(
            function (string $sql) use ($releaseDeadlock): int {
                if (str_contains($sql, 'RELEASE SAVEPOINT')) {
                    throw $releaseDeadlock;
                }

                return 0;
            }
        );

        $composer1 = new PostgresqlQueryComposer($pdo1, $entityFactory, $metadata);
        $tx1 = new TransactionManager($pdo1, $composer1);
        $locker1 = new BaseLocker($pdo1, $composer1, $tx1);

        $locker1->lockExclusive('Account');
        $locker1->lockShare('Contact');
        $this->assertSame(2, $tx1->getLevel());

        try {
            $locker1->commit();
            $this->fail('Expected DeadlockException when RELEASE SAVEPOINT fails with 40P01.');
        } catch (DeadlockException $e) {
            $this->assertSame($releaseDeadlock, $e->getPrevious());
            $this->assertFalse($locker1->isLocked());
            $this->assertFalse($tx1->isStarted(), 'Outer tx must not leak after nested savepoint release failure.');
            $this->assertSame(0, $tx1->getLevel());
            $this->assertFalse($inTx1, 'PDO transaction must be rolled back.');
        }

        // Case 2: lockDepth = 1 inside an active outer tx (level 1 -> 2), RELEASE SAVEPOINT throws ->
        // must unwind back to pre-lock level 1 WITHOUT rolling back the outer caller's PDO transaction!
        $inTx2 = false;
        $pdo2 = $this->createMock(PDO::class);
        $pdo2->expects($this->once())->method('beginTransaction')->willReturnCallback(
            function () use (&$inTx2): bool {
                $inTx2 = true;

                return true;
            }
        );
        $pdo2->method('inTransaction')->willReturnCallback(static function () use (&$inTx2): bool {
            return $inTx2;
        });
        $pdo2->expects($this->never())->method('rollBack');

        $savepointErr = new PDOException('SQLSTATE[3B001]: savepoint does not exist');
        $savepointErr->errorInfo = ['3B001', 7, 'savepoint does not exist'];

        $pdo2->method('exec')->willReturnCallback(
            function (string $sql) use ($savepointErr): int {
                if (str_contains($sql, 'RELEASE SAVEPOINT')) {
                    throw $savepointErr;
                }

                return 0;
            }
        );

        $composer2 = new PostgresqlQueryComposer($pdo2, $entityFactory, $metadata);
        $tx2 = new TransactionManager($pdo2, $composer2);
        $locker2 = new BaseLocker($pdo2, $composer2, $tx2);

        $tx2->start();
        $locker2->lockExclusive('Account');
        $this->assertSame(2, $tx2->getLevel());

        try {
            $locker2->commit();
            $this->fail('Expected PDOException on savepoint release failure.');
        } catch (PDOException $e) {
            $this->assertSame($savepointErr, $e);
            $this->assertFalse($locker2->isLocked());
            $this->assertTrue($tx2->isStarted(), 'Outer caller transaction must remain open.');
            $this->assertSame(1, $tx2->getLevel(), 'TransactionManager level must unwind strictly to pre-lock level 1.');
            $this->assertTrue($inTx2);
        }
    }

    public function testBaseLockerResyncsAfterTransactionManagerRunDeadlockRetryAndExternalRollback(): void
    {
        $entityFactory = $this->createMock(EntityFactory::class);
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn([]);

        // Case 1: TransactionManager::run() retries after nested lockExclusive() hits PG deadlock 40P01.
        // Without resync, BaseLocker carries stale lockDepth=1 into retry, increments to 2, and prematurely
        // commits the outer TransactionManager::run() transaction!
        $inTx = false;
        $attempt = 0;
        $deadlock = new PDOException('SQLSTATE[40P01]: deadlock detected');
        $deadlock->errorInfo = ['40P01', 7, 'deadlock detected'];

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$attempt, $deadlock): int {
            if ($attempt === 1 && str_contains($sql, '"contact"')) {
                throw $deadlock;
            }

            return 0;
        });

        $composer = new PostgresqlQueryComposer($pdo, $entityFactory, $metadata);
        $tx = new TransactionManager($pdo, $composer);
        $locker = new BaseLocker($pdo, $composer, $tx);

        $completedAttempts = 0;
        $tx->run(function () use ($locker, $tx, &$attempt, &$completedAttempts): void {
            $attempt++;
            $locker->lockExclusive('Account');
            $locker->lockExclusive('Contact');
            $locker->commit();

            // Outer tx from TransactionManager::run() MUST still be open (level === 1)!
            $this->assertSame(1, $tx->getLevel(), 'BaseLocker::commit() must never prematurely commit enclosing TransactionManager::run() tx.');
            $completedAttempts++;
        });

        $this->assertSame(2, $attempt);
        $this->assertSame(1, $completedAttempts);
        $this->assertFalse($locker->isLocked());
        $this->assertFalse($tx->isStarted());

        // Case 2: External rollback without calling $locker->rollback() must NOT poison singleton state!
        $tx->start();
        $locker->lockExclusive('Account');
        $this->assertTrue($locker->isLocked());
        $tx->rollback(); // unwinds savepoint
        $tx->rollback(); // unwinds outer tx

        $this->assertFalse($locker->isLocked(), 'BaseLocker must resync isLocked()=false after external transaction rollback.');
        $locker->lockExclusive('Account');
        $locker->commit();
        $this->assertFalse($locker->isLocked());
        $this->assertSame(0, $tx->getLevel());
    }
}
