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

use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\TransactionManager;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class TransactionManagerTest extends TestCase
{
    private ?PDO $pdo = null;
    private ?MysqlQueryComposer $composer = null;
    private ?TransactionManager $manager = null;

    protected function setUp() : void
    {
        $this->pdo = $this->createMock(PDO::class);
        $composer = $this->createMock(MysqlQueryComposer::class);
        $this->composer = $composer;

        $composer
            ->expects($this->any())
            ->method('composeCreateSavepoint')
            ->willReturnCallback(
                function ($name) {
                    return 'SAVEPOINT ' . $name;
                }
            );

        $composer
            ->expects($this->any())
            ->method('composeReleaseSavepoint')
            ->willReturnCallback(
                function ($name) {
                    return 'RELEASE SAVEPOINT ' . $name;
                }
            );

        $composer
            ->expects($this->any())
            ->method('composeRollbackToSavepoint')
            ->willReturnCallback(
                function ($name) {
                    return 'ROLLBACK TO SAVEPOINT ' . $name;
                }
            );

        $this->manager = new TransactionManager($this->pdo, $composer);
    }

    public function testStartOnce()
    {
        $this->pdo
            ->expects($this->once())
            ->method('beginTransaction');

        $this->manager->start();
    }

    public function testNested()
    {
        $this->pdo
            ->expects($this->exactly(1))
            ->method('beginTransaction');

        $invokedCount = $this->exactly(4);

        $this->pdo
            ->expects($invokedCount)
            ->method('exec')
            ->willReturnCallback(function ($sql) use ($invokedCount) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals('SAVEPOINT POINT_1', $sql);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals('SAVEPOINT POINT_2', $sql);
                }

                if ($invokedCount->numberOfInvocations() === 3) {
                    $this->assertEquals('RELEASE SAVEPOINT POINT_2', $sql);
                }

                if ($invokedCount->numberOfInvocations() === 4) {
                    $this->assertEquals('ROLLBACK TO SAVEPOINT POINT_1', $sql);
                }

                return 1;
            });

       $this->pdo
            ->expects($this->exactly(1))
            ->method('commit');

        $this->manager->start();
        $this->manager->start();
        $this->manager->start();

        $this->manager->commit();
        $this->manager->rollback();
        $this->manager->commit();
    }

    public function testNestedRollback()
    {
        $invokedCount = $this->exactly(2);

        $this->pdo
            ->expects($invokedCount)
            ->method('exec')
            ->willReturnCallback(function ($sql) use ($invokedCount) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals('SAVEPOINT POINT_1', $sql);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals('ROLLBACK TO SAVEPOINT POINT_1', $sql);
                }

                return 1;
            });

        $this->pdo
            ->expects($this->once())
            ->method('rollBack');

        $this->manager->start();
        $this->manager->start();

        $this->manager->rollback();
        $this->manager->rollback();
    }

    public function testLevel()
    {
        $this->assertEquals(0, $this->manager->getLevel());

        $this->assertFalse($this->manager->isStarted());

        $this->manager->start();

        $this->assertEquals(1, $this->manager->getLevel());

        $this->assertTrue($this->manager->isStarted());

        $this->manager->start();

        $this->assertEquals(2, $this->manager->getLevel());

        $this->manager->commit();

        $this->assertEquals(1, $this->manager->getLevel());

        $this->manager->rollback();

        $this->assertEquals(0, $this->manager->getLevel());

        $this->assertFalse($this->manager->isStarted());
    }

    public function testError1()
    {
        $this->expectException(RuntimeException::class);

        $this->manager->commit();
    }

    public function testError2()
    {
        $this->expectException(RuntimeException::class);

        $this->manager->start();

        $this->assertTrue($this->manager->isStarted());

        $this->manager->commit();
        $this->manager->rollback();
    }

    public function testRunOnce()
    {
        $this->pdo
            ->expects($this->once())
            ->method('beginTransaction');

        $this->pdo
            ->expects($this->once())
            ->method('commit');

        $this->manager->run(
            function () {}
        );
    }

    public function testRunNested()
    {
        $this->pdo
            ->expects($this->once())
            ->method('beginTransaction');

        $invokedCount = $this->exactly(2);

        $this->pdo
            ->expects($invokedCount)
            ->method('exec')
            ->willReturnCallback(function ($sql) use ($invokedCount) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals('SAVEPOINT POINT_1', $sql);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals('RELEASE SAVEPOINT POINT_1', $sql);
                }

                return 1;
            });

        $this->pdo
            ->expects($this->once())
            ->method('commit');

        $this->manager->run(
            function () {
                $this->manager->run(
                    function () {}
                );
            }
        );
    }

    public function testRunException()
    {
        $this->pdo
            ->expects($this->once())
            ->method('beginTransaction');

        $this->pdo
            ->expects($this->once())
            ->method('rollback');

        try {
            $this->manager->run(
                function () {
                    throw new RuntimeException();
                }
            );
        } catch (RuntimeException) {}
    }

    public function testDeadlock(): void
    {
        $expectedCount = 4;

        $this->pdo
            ->expects($this->exactly($expectedCount))
            ->method('beginTransaction');

        $this->pdo
            ->expects($this->exactly($expectedCount))
            ->method('inTransaction')
            ->willReturn(false);

        $this->pdo
            ->expects($this->never())
            ->method('rollBack');

        $counter = 0;
        $thrown = false;

        try {
            $this->manager->run(function () use (&$counter) {
                $counter ++;

                throw new DeadlockException(previous: new PDOException());
            });
        } catch (DeadlockException) {
            $thrown = true;
        }

        $this->assertTrue($thrown);
        $this->assertEquals($expectedCount, $counter);
    }

    public function testNestedDeadlock(): void
    {
        $expectedCount = 4;

        $this->pdo
            ->expects($this->exactly($expectedCount))
            ->method('beginTransaction');

        $this->pdo
            ->expects($this->exactly($expectedCount))
            ->method('inTransaction')
            ->willReturn(false);

        $this->pdo
            ->expects($this->never())
            ->method('rollBack');

        $counter = 0;
        $outermostCounter = 0;
        $thrown = false;

        try {
            $this->manager->run(function () use (&$counter, &$outermostCounter) {
                $outermostCounter ++;

                $this->manager->run(function () use (&$counter, &$outermostCounter) {
                    $counter ++;

                    throw new DeadlockException(previous: new PDOException());
                });
            });

        } catch (DeadlockException) {
            $thrown = true;
        }

        $this->assertTrue($thrown);
        $this->assertEquals($expectedCount, $counter);
    }

    public function testAfterCommitDeadlockDoesNotRetryCommittedTransaction(): void
    {
        $this->pdo
            ->expects($this->once())
            ->method('beginTransaction');

        $this->pdo
            ->expects($this->once())
            ->method('commit');

        $this->pdo
            ->expects($this->never())
            ->method('rollBack');

        $runs = 0;
        $secondCallbackRan = false;
        $caughtDeadlock = false;

        try {
            $this->manager->run(function () use (&$runs, &$secondCallbackRan): void {
                $runs++;

                $this->manager->addAfterCommitCallback(function (): void {
                    throw new DeadlockException(previous: new PDOException());
                });

                $this->manager->addAfterCommitCallback(function () use (&$secondCallbackRan): void {
                    $secondCallbackRan = true;
                });
            });
        } catch (DeadlockException) {
            $caughtDeadlock = true;
        }

        $this->assertTrue($caughtDeadlock);
        $this->assertSame(1, $runs, 'Post-commit DeadlockException must NOT retry an already-committed transaction.');
        $this->assertTrue($secondCallbackRan, 'Subsequent after-commit callbacks must still execute when an earlier callback throws.');
        $this->assertSame(0, $this->manager->getLevel());
    }

    public function testNestedReleaseSavepointFailureDoesNotRollbackOuterTransaction(): void
    {
        $this->pdo
            ->expects($this->once())
            ->method('beginTransaction');

        $this->pdo
            ->expects($this->once())
            ->method('commit');

        $this->pdo
            ->expects($this->never())
            ->method('rollBack');

        $this->pdo
            ->method('exec')
            ->willReturnCallback(function (string $sql): int {
                if ($sql === 'RELEASE SAVEPOINT POINT_1') {
                    throw new RuntimeException('Simulated savepoint release failure');
                }

                return 1;
            });

        $outerCallbackRan = false;
        $nestedFailed = false;

        $this->manager->run(function () use (&$outerCallbackRan, &$nestedFailed): void {
            $this->manager->addAfterCommitCallback(function () use (&$outerCallbackRan): void {
                $outerCallbackRan = true;
            });

            try {
                $this->manager->run(function (): void {});
            } catch (RuntimeException) {
                $nestedFailed = true;
            }

            $this->assertSame(1, $this->manager->getLevel(), 'Outer transaction level must remain active after nested releaseSavepoint() error.');
        });

        $this->assertTrue($nestedFailed);
        $this->assertTrue($outerCallbackRan, 'Outer transaction callbacks must still commit and run.');
        $this->assertSame(0, $this->manager->getLevel());
    }

    public function testNestedSavepointRollbackDiscardsInnerCallbacksAndPreservesOuter(): void
    {
        $this->pdo
            ->expects($this->once())
            ->method('beginTransaction');

        $this->pdo
            ->expects($this->once())
            ->method('commit');

        $this->pdo
            ->expects($this->never())
            ->method('rollBack');

        $this->pdo
            ->method('exec')
            ->willReturn(1);

        $outerRan = false;
        $innerCommittedRan = false;
        $innerRolledBackRan = false;

        $this->manager->run(function () use (&$outerRan, &$innerCommittedRan, &$innerRolledBackRan): void {
            $this->manager->addAfterCommitCallback(function () use (&$outerRan): void {
                $outerRan = true;
            });

            $this->manager->run(function () use (&$innerCommittedRan): void {
                $this->manager->addAfterCommitCallback(function () use (&$innerCommittedRan): void {
                    $innerCommittedRan = true;
                });
            });

            try {
                $this->manager->run(function () use (&$innerRolledBackRan): void {
                    $this->manager->addAfterCommitCallback(function () use (&$innerRolledBackRan): void {
                        $innerRolledBackRan = true;
                    });

                    throw new RuntimeException('Abort inner savepoint');
                });
            } catch (RuntimeException) {}

            $this->assertFalse($outerRan, 'Callbacks must not run before outermost commit.');
            $this->assertFalse($innerCommittedRan, 'Promoted inner callbacks must not run before outermost commit.');
        });

        $this->assertTrue($outerRan);
        $this->assertTrue($innerCommittedRan);
        $this->assertFalse($innerRolledBackRan);
    }

    public function testNestedReleaseSavepointFailureRollsBackFailedSavepointAndPreservesOuter(): void
    {
        $this->pdo
            ->expects($this->once())
            ->method('beginTransaction');

        $this->pdo
            ->expects($this->once())
            ->method('commit');

        $this->pdo
            ->expects($this->never())
            ->method('rollBack');

        $executedSql = [];
        $this->pdo
            ->method('exec')
            ->willReturnCallback(function (string $sql) use (&$executedSql): int {
                $executedSql[] = $sql;

                if ($sql === 'RELEASE SAVEPOINT POINT_1') {
                    throw new RuntimeException('Simulated releaseSavepoint failure');
                }

                return 1;
            });

        $outerCallbackRan = false;
        $nestedFailed = false;

        $this->manager->run(function () use (&$outerCallbackRan, &$nestedFailed): void {
            $this->manager->addAfterCommitCallback(function () use (&$outerCallbackRan): void {
                $outerCallbackRan = true;
            });

            try {
                $this->manager->run(function (): void {});
            } catch (RuntimeException) {
                $nestedFailed = true;
            }

            $this->assertSame(1, $this->manager->getLevel());
        });

        $this->assertTrue($nestedFailed);
        $this->assertTrue($outerCallbackRan);
        $this->assertContains(
            'ROLLBACK TO SAVEPOINT POINT_1',
            $executedSql,
            'B1d-F4: Failed nested releaseSavepoint() must still roll back the failed inner savepoint while preserving outer tx.'
        );
    }

    public function testOutermostCommitFailureRollsBackWhenPdoStillInTransaction(): void
    {
        $this->pdo
            ->expects($this->once())
            ->method('beginTransaction');

        $this->pdo
            ->expects($this->once())
            ->method('commit')
            ->willThrowException(new PDOException('Deferred constraint failure'));

        $this->pdo
            ->expects($this->once())
            ->method('inTransaction')
            ->willReturn(true);

        $this->pdo
            ->expects($this->once())
            ->method('rollBack');

        $callbackRan = false;
        $caught = false;

        try {
            $this->manager->run(function () use (&$callbackRan): void {
                $this->manager->addAfterCommitCallback(function () use (&$callbackRan): void {
                    $callbackRan = true;
                });
            });
        } catch (PDOException) {
            $caught = true;
        }

        $this->assertTrue($caught);
        $this->assertFalse($callbackRan);
        $this->assertSame(0, $this->manager->getLevel());
    }

    public function testAfterRollbackCallbacksPromotionLifoAndDiscardOnCommit(): void
    {
        $this->pdo->method('exec')->willReturn(1);

        // 1. Outermost commit discards promoted rollback callbacks.
        $discarded = false;
        $this->manager->run(function () use (&$discarded): void {
            $this->manager->addAfterRollbackCallback(function () use (&$discarded): void {
                $discarded = true;
            });
            $this->manager->run(function () use (&$discarded): void {
                $this->manager->addAfterRollbackCallback(function () use (&$discarded): void {
                    $discarded = true;
                });
            });
        });
        $this->assertFalse($discarded, 'Committed transaction must discard after-rollback callbacks.');

        // 2. Nested rollback executes inner callbacks immediately; promoted inner callbacks run LIFO on outer rollback.
        $order = [];
        try {
            $this->manager->run(function () use (&$order): void {
                $this->manager->addAfterRollbackCallback(function () use (&$order): void {
                    $order[] = 'outer';
                });

                $this->manager->run(function () use (&$order): void {
                    $this->manager->addAfterRollbackCallback(function () use (&$order): void {
                        $order[] = 'promoted-inner';
                    });
                });

                try {
                    $this->manager->run(function () use (&$order): void {
                        $this->manager->addAfterRollbackCallback(function () use (&$order): void {
                            $order[] = 'aborted-inner';
                        });
                        throw new RuntimeException('inner fail');
                    });
                } catch (RuntimeException) {}

                $this->assertSame(['aborted-inner'], $order);

                throw new RuntimeException('outer fail');
            });
        } catch (RuntimeException) {}

        $this->assertSame(['aborted-inner', 'promoted-inner', 'outer'], $order);
    }

    public function testAfterRollbackCallbacksRunOnCommitFailureAndRollbackException(): void
    {
        // 1. Outermost pdo->commit() throws -> rollback callbacks still execute.
        $commitFailRan = false;
        $this->pdo->method('inTransaction')->willReturn(true);
        $this->pdo->method('commit')->willThrowException(new PDOException('commit fail'));
        try {
            $this->manager->run(function () use (&$commitFailRan): void {
                $this->manager->addAfterRollbackCallback(function () use (&$commitFailRan): void {
                    $commitFailRan = true;
                });
            });
        } catch (PDOException) {}
        $this->assertTrue($commitFailRan, 'Outermost commit failure must invoke after-rollback callbacks.');

        // 2. Nested rollbackToSavepoint() throws -> inner rollback callback still executes via finally.
        $nestedPdo = $this->createMock(PDO::class);
        $nestedPdo->method('exec')->willReturnCallback(function (string $sql): int {
            if ($sql === 'ROLLBACK TO SAVEPOINT POINT_1') {
                throw new PDOException('savepoint lost');
            }
            return 1;
        });
        $nestedManager = new TransactionManager($nestedPdo, $this->composer);
        $nestedRollbackRan = false;
        $nestedManager->start();
        $nestedManager->start();
        $nestedManager->addAfterRollbackCallback(function () use (&$nestedRollbackRan): void {
            $nestedRollbackRan = true;
        });
        $nestedThrew = false;
        try {
            $nestedManager->rollback();
        } catch (PDOException) {
            $nestedThrew = true;
        }
        $this->assertTrue($nestedThrew);
        $this->assertTrue($nestedRollbackRan, 'Nested rollbackToSavepoint() failure must still invoke rollback callbacks.');

        // 3. Outermost pdo->rollBack() throws -> rollback callbacks still execute via finally.
        $outerPdo = $this->createMock(PDO::class);
        $outerPdo->method('rollBack')->willThrowException(new PDOException('connection gone'));
        $outerManager = new TransactionManager($outerPdo, $this->composer);
        $outerRollbackRan = false;
        $outerManager->start();
        $outerManager->addAfterRollbackCallback(function () use (&$outerRollbackRan): void {
            $outerRollbackRan = true;
        });
        $outerThrew = false;
        try {
            $outerManager->rollback();
        } catch (PDOException) {
            $outerThrew = true;
        }
        $this->assertTrue($outerThrew);
        $this->assertTrue($outerRollbackRan, 'Outermost pdo->rollBack() failure must still invoke rollback callbacks.');
    }

    public function testNestedDeadlockDrainsInnerRollbackCallbacksAndUnwindSurvivesSavepointFailure(): void
    {
        // 1. Nested DeadlockException must drain & execute inner after-rollback callbacks before rethrowing.
        $dlPdo = $this->createMock(PDO::class);
        $dlPdo->method('exec')->willReturn(1);
        $dlPdo->method('inTransaction')->willReturn(false);
        $dlManager = new TransactionManager($dlPdo, $this->composer);

        $innerDlRollbackRan = false;
        $outerDlRollbackRan = false;
        $dlCaught = false;

        try {
            $dlManager->start();
            $dlManager->addAfterRollbackCallback(static function () use (&$outerDlRollbackRan): void {
                $outerDlRollbackRan = true;
            });

            $dlManager->run(static function () use ($dlManager, &$innerDlRollbackRan): void {
                $dlManager->addAfterRollbackCallback(static function () use (&$innerDlRollbackRan): void {
                    $innerDlRollbackRan = true;
                });

                throw new DeadlockException(previous: new PDOException('Deadlock'));
            });
        } catch (DeadlockException) {
            $dlCaught = true;
        }

        $this->assertTrue($dlCaught);
        $this->assertTrue(
            $innerDlRollbackRan,
            'B1f: Nested DeadlockException must drain & execute inner level rollback callbacks before rethrowing.'
        );
        $this->assertFalse($outerDlRollbackRan, 'Outer level callbacks remain owned by outer tx until outer aborts.');
        $this->assertSame(1, $dlManager->getLevel());

        // 2. Nested runInternal() multi-level unwind must survive savepoint PDOException, unwind completely to startLevel,
        //    execute all inner rollback callbacks, and preserve the original RuntimeException.
        $unwindPdo = $this->createMock(PDO::class);
        $unwindPdo->method('exec')->willReturnCallback(static function (string $sql): int {
            if (str_starts_with($sql, 'ROLLBACK TO SAVEPOINT')) {
                throw new PDOException('SQLSTATE[42000]: 1305 SAVEPOINT does not exist');
            }

            return 1;
        });
        $unwindManager = new TransactionManager($unwindPdo, $this->composer);
        $unwindManager->start(); // level 1

        $order = [];
        $caughtOriginal = false;

        try {
            $unwindManager->run(static function () use ($unwindManager, &$order): void {
                // level 2
                $unwindManager->addAfterRollbackCallback(static function () use (&$order): void {
                    $order[] = 'level2';
                });
                $unwindManager->start(); // level 3 (unclosed manual nested start)
                $unwindManager->addAfterRollbackCallback(static function () use (&$order): void {
                    $order[] = 'level3';
                });

                throw new RuntimeException('Original business exception');
            });
        } catch (RuntimeException $e) {
            $caughtOriginal = $e->getMessage() === 'Original business exception';
        } catch (PDOException) {
            $caughtOriginal = false;
        }

        $this->assertTrue(
            $caughtOriginal,
            'B1f: runInternal() must rethrow original exception even when nested rollbackToSavepoint() throws PDOException.'
        );
        $this->assertSame(
            1,
            $unwindManager->getLevel(),
            'B1f: runInternal() must unwind all nested levels back to startLevel despite rollback PDOException.'
        );
        $this->assertSame(['level3', 'level2'], $order);
    }
}
