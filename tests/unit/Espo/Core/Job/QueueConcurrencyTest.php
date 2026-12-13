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

namespace tests\unit\Espo\Core\Job;

use Espo\Core\Job\AsyncPoolFactory;
use Espo\Core\Job\ConfigDataProvider;
use Espo\Core\Job\Job as JobInterface;
use Espo\Core\Job\Job\Status;
use Espo\Core\Job\JobFactory;
use Espo\Core\Job\JobRunner;
use Espo\Core\Job\Processing\JobProvider;
use Espo\Core\Job\QueueProcessor\Params;
use Espo\Core\Job\QueueProcessor\Picker;
use Espo\Core\Job\QueueProcessor\QueueProcessors\ProcessPoolQueueProcessor;
use Espo\Core\Job\QueueUtil;
use Espo\Core\Job\ScheduleUtil;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Log;
use Espo\Entities\Job;
use Espo\ORM\DataLoader\Loader as EntityDataLoader;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Locker\BaseLocker;
use Espo\ORM\Locker\Locker;
use Espo\ORM\Locker\MysqlLocker;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\ORM\TransactionManager;
use Exception;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Spatie\Async\Pool as AsyncPool;
use Spatie\Async\Process\Runnable;

class QueueConcurrencyTest extends TestCase
{
    public function testProcessPoolNonScheduledJobClaimsWithUpdateInTxWithoutTriggeringRdbLoader(): void
    {
        $events = [];
        $inTransaction = false;
        $capturedUpdate = null;

        $em = $this->createMock(EntityManager::class);
        $job = $this->createPartiallyLoadedJob($em, [
            'id' => 'job-1',
            'scheduledJobId' => null,
        ]);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(function (callable $fn) use (&$events, &$inTransaction) {
                $events[] = 'TX_BEGIN';
                $inTransaction = true;

                try {
                    $result = $fn();
                    $events[] = 'TX_COMMIT';

                    return $result;
                } finally {
                    $inTransaction = false;
                }
            });

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->expects($this->once())
            ->method('isJobPending')
            ->with($job)
            ->willReturnCallback(function () use (&$events, &$inTransaction): bool {
                $events[] = $inTransaction ? 'IS_PENDING_IN_TX' : 'IS_PENDING_OUTSIDE_TX';

                return true;
            });
        $queueUtil->method('isScheduledJobRunning')->willReturn(false);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturnCallback(function (Update $update) use (&$events, &$inTransaction, &$capturedUpdate): PDOStatement {
                $events[] = $inTransaction ? 'UPDATE_READY_IN_TX' : 'UPDATE_READY_OUTSIDE_TX';
                $capturedUpdate = $update;

                return $this->createAffectedStatement(1);
            });

        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->expects($this->never())->method('saveEntity');

        $runnable = $this->createMock(Runnable::class);
        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->once())
            ->method('add')
            ->willReturnCallback(function () use (&$events, &$inTransaction, $runnable): Runnable {
                $events[] = $inTransaction ? 'POOL_ADD_IN_TX' : 'POOL_ADD_OUTSIDE_TX';

                return $runnable;
            });
        $pool->expects($this->once())->method('wait');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn([$job]);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(false);

        $processor = new ProcessPoolQueueProcessor(
            $queueUtil,
            $poolFactory,
            $em,
            $picker,
            $configDataProvider,
        );

        $processor->process(Params::create());

        $this->assertSame([
            'TX_BEGIN',
            'IS_PENDING_IN_TX',
            'UPDATE_READY_IN_TX',
            'TX_COMMIT',
            'POOL_ADD_OUTSIDE_TX',
        ], $events);

        $this->assertInstanceOf(Update::class, $capturedUpdate);
        $this->assertSame(Job::ENTITY_TYPE, $capturedUpdate->getIn());
        $raw = $capturedUpdate->getRaw();
        $this->assertSame(Status::READY, $raw['set'][Job::FIELD_STATUS] ?? null);
        $this->assertNotEmpty($raw['set']['startedAt'] ?? null);
        $this->assertNotEmpty($raw['set']['modifiedAt'] ?? null);
        $this->assertSame('job-1', $raw['whereClause'][Attribute::ID] ?? null);
        $this->assertSame(Status::PENDING, $raw['whereClause'][Job::FIELD_STATUS] ?? null);
        $this->assertFalse($raw['whereClause'][Attribute::DELETED] ?? true);
    }

    public function testProcessPoolScheduledJobUnderTableLockNeverTriggersRdbLoaderOnPartiallyLoadedJob(): void
    {
        // Regression test for MySQL Error 1100: under LOCK TABLES `job` WRITE,
        // touching unselected attributes on a partially-loaded Job from getPendingJobs()
        // fires RDBLoader -> getEntityById() -> LEFT JOIN `scheduled_job` -> crash!
        $em = $this->createMock(EntityManager::class);
        $job = $this->createPartiallyLoadedJob($em, [
            'id' => 'job-sched-mysql',
            'scheduledJobId' => 'sched-42',
        ]);

        $locker = $this->createMock(Locker::class);
        $locker->expects($this->once())->method('lockExclusive')->with(Job::ENTITY_TYPE);
        $locker->expects($this->once())->method('commit');
        $locker->expects($this->never())->method('rollback');

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->expects($this->once())->method('isJobPending')->with($job)->willReturn(true);
        $queueUtil->expects($this->once())->method('isScheduledJobRunning')->with($job)->willReturn(false);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturn($this->createAffectedStatement(1));

        $em->method('getLocker')->willReturn($locker);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->expects($this->never())->method('saveEntity');

        $runnable = $this->createMock(Runnable::class);
        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->once())->method('add')->willReturn($runnable);
        $pool->expects($this->once())->method('wait');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn([$job]);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(false);

        $processor = new ProcessPoolQueueProcessor(
            $queueUtil,
            $poolFactory,
            $em,
            $picker,
            $configDataProvider,
        );

        $processor->process(Params::create());
    }

    public function testProcessPoolNonScheduledJobDeadlockRetryExecutesIdempotentUpdateWithStatusAndStartedAt(): void
    {
        $em = $this->createMock(EntityManager::class);
        $job = $this->createPartiallyLoadedJob($em, [
            'id' => 'job-retry-1',
            'scheduledJobId' => null,
        ]);

        $attempt = 0;
        /** @var list<Update> $updates */
        $updates = [];

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(function (callable $fn) use (&$attempt) {
                while (true) {
                    $attempt++;

                    try {
                        $res = $fn();

                        if ($attempt === 1) {
                            throw new DeadlockException('Deadlock on commit');
                        }

                        return $res;
                    } catch (DeadlockException) {
                        if ($attempt >= 2) {
                            throw new RuntimeException('Too many retries');
                        }
                    }
                }
            });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturnCallback(function (Update $update) use (&$updates): PDOStatement {
                $updates[] = $update;

                return $this->createAffectedStatement(1);
            });

        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->expects($this->never())->method('saveEntity');

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->expects($this->exactly(2))->method('isJobPending')->with($job)->willReturn(true);
        $queueUtil->method('isScheduledJobRunning')->willReturn(false);

        $runnable = $this->createMock(Runnable::class);
        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->once())->method('add')->willReturn($runnable);
        $pool->expects($this->once())->method('wait');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn([$job]);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(false);

        $processor = new ProcessPoolQueueProcessor(
            $queueUtil,
            $poolFactory,
            $em,
            $picker,
            $configDataProvider,
        );

        $processor->process(Params::create());

        $this->assertSame(2, $attempt);
        $this->assertCount(2, $updates);
        foreach ($updates as $u) {
            $raw = $u->getRaw();
            $this->assertSame(Status::READY, $raw['set'][Job::FIELD_STATUS] ?? null);
            $this->assertNotEmpty($raw['set']['startedAt'] ?? null);
        }
    }

    public function testProcessPoolNonScheduledJobSkipsUpdateAndDispatchWhenPeerClaimedJob(): void
    {
        $em = $this->createMock(EntityManager::class);
        $job = $this->createPartiallyLoadedJob($em, [
            'id' => 'job-2',
            'scheduledJobId' => null,
        ]);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(fn (callable $fn) => $fn());

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->expects($this->once())
            ->method('isJobPending')
            ->with($job)
            ->willReturn(false);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->never())->method('execute');

        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->expects($this->never())->method('saveEntity');

        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->never())->method('add');
        $pool->expects($this->once())->method('wait');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn([$job]);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(false);

        $processor = new ProcessPoolQueueProcessor(
            $queueUtil,
            $poolFactory,
            $em,
            $picker,
            $configDataProvider,
        );

        $processor->process(Params::create());
    }

    public function testProcessPoolScheduledJobRollsBackTableLockWhenPrepareThrowsAndPreservesOriginalException(): void
    {
        $em = $this->createMock(EntityManager::class);
        $job = $this->createPartiallyLoadedJob($em, [
            'id' => 'job-sched-1',
            'scheduledJobId' => 'sched-1',
        ]);

        $isLocked = false;
        $locker = $this->createMock(Locker::class);
        $locker->expects($this->once())
            ->method('lockExclusive')
            ->with(Job::ENTITY_TYPE)
            ->willReturnCallback(function () use (&$isLocked): void {
                $isLocked = true;
            });
        $locker->method('isLocked')->willReturnCallback(function () use (&$isLocked): bool {
            return $isLocked;
        });
        $locker->expects($this->never())->method('commit');
        $locker->expects($this->once())
            ->method('rollback')
            ->willReturnCallback(function () use (&$isLocked): void {
                $isLocked = false;

                throw new RuntimeException('Secondary rollback failure');
            });

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->method('isJobPending')->willReturn(true);
        $queueUtil->method('isScheduledJobRunning')->willReturn(false);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willThrowException(new RuntimeException('Prepare update failed'));

        $em->method('getLocker')->willReturn($locker);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->expects($this->never())->method('saveEntity');

        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->never())->method('add');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn([$job]);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(false);

        $processor = new ProcessPoolQueueProcessor(
            $queueUtil,
            $poolFactory,
            $em,
            $picker,
            $configDataProvider,
        );

        try {
            $processor->process(Params::create());
            $this->fail('Expected prepare exception to propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('Prepare update failed', $e->getMessage());
        }

        $this->assertFalse($isLocked);
    }

    public function testProcessPoolWaitsForDispatchedJobsInFinallyWhenLaterJobThrows(): void
    {
        $em = $this->createMock(EntityManager::class);
        $job1 = $this->createPartiallyLoadedJob($em, ['id' => 'job-ok', 'scheduledJobId' => null]);
        $job2 = $this->createPartiallyLoadedJob($em, ['id' => 'job-boom', 'scheduledJobId' => null]);

        $txCalls = 0;
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->exactly(2))
            ->method('run')
            ->willReturnCallback(function (callable $fn) use (&$txCalls) {
                $txCalls++;

                if ($txCalls === 2) {
                    throw new RuntimeException('Second job DB failure');
                }

                return $fn();
            });

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->method('isJobPending')->willReturn(true);
        $queueUtil->method('isScheduledJobRunning')->willReturn(false);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturn($this->createAffectedStatement(1));

        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);

        $runnable = $this->createMock(Runnable::class);
        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->once())->method('add')->willReturn($runnable);
        // Critical: wait() MUST still execute via finally so already-forked child processes are not orphaned!
        $pool->expects($this->once())->method('wait');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn([$job1, $job2]);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(false);

        $processor = new ProcessPoolQueueProcessor($queueUtil, $poolFactory, $em, $picker, $configDataProvider);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Second job DB failure');

        $processor->process(Params::create());
    }

    public function testProcessPoolScheduledJobRetriesDeadlockExceptionFromRealBaseLocker(): void
    {
        $em = $this->createMock(EntityManager::class);
        $job = $this->createPartiallyLoadedJob($em, ['id' => 'job-sched-dl', 'scheduledJobId' => 'sched-dl']);

        $lockAttempts = 0;
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(2))
            ->method('exec')
            ->with('LOCK TABLE "job" IN EXCLUSIVE MODE')
            ->willReturnCallback(function () use (&$lockAttempts): int {
                $lockAttempts++;

                if ($lockAttempts === 1) {
                    $e = new PDOException('SQLSTATE[40P01]: Deadlock detected');
                    $e->errorInfo = ['40P01', 7, 'ERROR: deadlock detected'];

                    throw $e;
                }

                return 0;
            });

        $composer = $this->createMock(QueryComposer::class);
        $composer->method('composeLockTable')->willReturn('LOCK TABLE "job" IN EXCLUSIVE MODE');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->exactly(2))->method('start');
        $txManager->expects($this->once())->method('rollback');
        $txManager->expects($this->once())->method('commit');

        $locker = new BaseLocker($pdo, $composer, $txManager);

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->expects($this->once())->method('isJobPending')->with($job)->willReturn(true);
        $queueUtil->expects($this->once())->method('isScheduledJobRunning')->with($job)->willReturn(false);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturn($this->createAffectedStatement(1));

        $em->method('getLocker')->willReturn($locker);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);

        $runnable = $this->createMock(Runnable::class);
        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->once())->method('add')->willReturn($runnable);
        $pool->expects($this->once())->method('wait');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn([$job]);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(false);

        $processor = new ProcessPoolQueueProcessor($queueUtil, $poolFactory, $em, $picker, $configDataProvider);

        $processor->process(Params::create());

        $this->assertSame(2, $lockAttempts);
        $this->assertFalse($locker->isLocked());
    }

    public function testProcessPoolScheduledJobRollsBackHeldLockOnInLockDeadlockAndRetries(): void
    {
        $em = $this->createMock(EntityManager::class);
        $job = $this->createPartiallyLoadedJob($em, ['id' => 'job-inlock-dl', 'scheduledJobId' => 'sched-inlock']);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(2))->method('exec')->willReturn(0);

        $composer = $this->createMock(QueryComposer::class);
        $composer->method('composeLockTable')->willReturn('LOCK TABLE "job" IN EXCLUSIVE MODE');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->exactly(2))->method('start');
        $txManager->expects($this->once())->method('rollback');
        $txManager->expects($this->once())->method('commit');

        $locker = new BaseLocker($pdo, $composer, $txManager);

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->expects($this->exactly(2))->method('isJobPending')->with($job)->willReturn(true);
        $queueUtil->expects($this->exactly(2))->method('isScheduledJobRunning')->with($job)->willReturn(false);

        $execAttempts = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturnCallback(function () use (&$execAttempts, $locker): PDOStatement {
                $execAttempts++;
                $this->assertTrue($locker->isLocked(), 'Locker must hold lock when prepareJob executes.');

                if ($execAttempts === 1) {
                    throw new DeadlockException('In-lock UPDATE deadlock');
                }

                return $this->createAffectedStatement(1);
            });

        $em->method('getLocker')->willReturn($locker);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);

        $runnable = $this->createMock(Runnable::class);
        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->once())->method('add')->willReturn($runnable);
        $pool->expects($this->once())->method('wait');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn([$job]);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(false);

        $processor = new ProcessPoolQueueProcessor($queueUtil, $poolFactory, $em, $picker, $configDataProvider);

        $processor->process(Params::create());

        $this->assertSame(2, $execAttempts);
        $this->assertFalse($locker->isLocked());
    }

    public function testProcessPoolScheduledJobExhaustsDeadlockRetriesAndStillWaitsPool(): void
    {
        $em = $this->createMock(EntityManager::class);
        $job = $this->createPartiallyLoadedJob($em, ['id' => 'job-exhaust-dl', 'scheduledJobId' => 'sched-exhaust']);

        $lockAttempts = 0;
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(4))
            ->method('exec')
            ->willReturnCallback(function () use (&$lockAttempts): int {
                $lockAttempts++;

                $e = new PDOException('SQLSTATE[40P01]: Persistent deadlock');
                $e->errorInfo = ['40P01', 7, 'ERROR: deadlock detected'];

                throw $e;
            });

        $composer = $this->createMock(QueryComposer::class);
        $composer->method('composeLockTable')->willReturn('LOCK TABLE "job" IN EXCLUSIVE MODE');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->exactly(4))->method('start');
        $txManager->expects($this->exactly(4))->method('rollback');
        $txManager->expects($this->never())->method('commit');

        $locker = new BaseLocker($pdo, $composer, $txManager);

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->expects($this->never())->method('isJobPending');

        $em->method('getLocker')->willReturn($locker);

        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->never())->method('add');
        $pool->expects($this->once())->method('wait');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn([$job]);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(false);

        $processor = new ProcessPoolQueueProcessor($queueUtil, $poolFactory, $em, $picker, $configDataProvider);

        try {
            $processor->process(Params::create());
            $this->fail('Expected DeadlockException after 4 failed lock attempts.');
        } catch (DeadlockException $e) {
            $this->assertSame('SQLSTATE[40P01]: Persistent deadlock', $e->getMessage());
            $this->assertInstanceOf(PDOException::class, $e->getPrevious());
        }

        $this->assertSame(4, $lockAttempts);
        $this->assertFalse($locker->isLocked());
    }

    public function testProcessPoolPrepareJobUsesPendingStatusGuardAndSkipsDispatchWhenRowCountIsZero(): void
    {
        // Case 1: Dedicated queue (skipLock = true) — concurrent worker already moved job out of Pending.
        $capturedUpdate = null;
        $em = $this->createMock(EntityManager::class);
        $job = $this->createPartiallyLoadedJob($em, [
            'id' => 'job-cas-1',
            'scheduledJobId' => null,
        ]);

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->method('isScheduledJobRunning')->willReturn(false);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturnCallback(function (Update $update) use (&$capturedUpdate): PDOStatement {
                $capturedUpdate = $update;

                return $this->createAffectedStatement(0);
            });

        $em->method('getQueryExecutor')->willReturn($queryExecutor);

        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->never())->method('add');
        $pool->expects($this->once())->method('wait');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn([$job]);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(false);

        $processor = new ProcessPoolQueueProcessor(
            $queueUtil,
            $poolFactory,
            $em,
            $picker,
            $configDataProvider,
        );

        $processor->process(Params::create()->withQueue('q0'));

        $this->assertInstanceOf(Update::class, $capturedUpdate);
        $raw = $capturedUpdate->getRaw();
        $this->assertSame(Status::PENDING, $raw['whereClause'][Job::FIELD_STATUS] ?? null);

        // Case 2: Scheduled job under table lock — rowCount === 0 must roll back table lock and skip dispatch.
        $em2 = $this->createMock(EntityManager::class);
        $schedJob = $this->createPartiallyLoadedJob($em2, [
            'id' => 'job-cas-sched',
            'scheduledJobId' => 'sched-99',
        ]);

        $locker = $this->createMock(Locker::class);
        $locker->expects($this->once())->method('lockExclusive')->with(Job::ENTITY_TYPE);
        $locker->expects($this->once())->method('rollback');
        $locker->expects($this->never())->method('commit');

        $queueUtil2 = $this->createMock(QueueUtil::class);
        $queueUtil2->method('isJobPending')->willReturn(true);
        $queueUtil2->method('isScheduledJobRunning')->willReturn(false);

        $queryExecutor2 = $this->createMock(QueryExecutor::class);
        $queryExecutor2->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturn($this->createAffectedStatement(0));

        $em2->method('getLocker')->willReturn($locker);
        $em2->method('getQueryExecutor')->willReturn($queryExecutor2);

        $pool2 = $this->createMock(AsyncPool::class);
        $pool2->expects($this->never())->method('add');
        $pool2->expects($this->once())->method('wait');

        $poolFactory2 = $this->createMock(AsyncPoolFactory::class);
        $poolFactory2->method('create')->willReturn($pool2);

        $picker2 = $this->createMock(Picker::class);
        $picker2->method('pick')->willReturn([$schedJob]);

        $processor2 = new ProcessPoolQueueProcessor(
            $queueUtil2,
            $poolFactory2,
            $em2,
            $picker2,
            $configDataProvider,
        );

        $processor2->process(Params::create());
    }

    public function testProcessPoolNoTableLockingStillUsesRowLockTransactionForNonScheduledAndScheduledJobs(): void
    {
        $em = $this->createMock(EntityManager::class);
        $nonScheduledJob = $this->createPartiallyLoadedJob($em, [
            'id' => 'job-nolock-1',
            'scheduledJobId' => null,
        ]);
        $scheduledJob = $this->createPartiallyLoadedJob($em, [
            'id' => 'job-nolock-2',
            'scheduledJobId' => 'sched-7',
        ]);

        $inTransaction = false;
        $txCount = 0;
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->exactly(2))
            ->method('run')
            ->willReturnCallback(function (callable $fn) use (&$inTransaction, &$txCount) {
                $txCount++;
                $inTransaction = true;

                try {
                    return $fn();
                } finally {
                    $inTransaction = false;
                }
            });

        $em->expects($this->never())->method('getLocker');
        $em->method('getTransactionManager')->willReturn($txManager);

        $pendingChecksInTx = 0;
        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->expects($this->exactly(2))
            ->method('isJobPending')
            ->willReturnCallback(function () use (&$inTransaction, &$pendingChecksInTx): bool {
                if ($inTransaction) {
                    $pendingChecksInTx++;
                }

                return true;
            });
        $queueUtil->method('isScheduledJobRunning')->willReturn(false);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturn($this->createAffectedStatement(1));
        $em->method('getQueryExecutor')->willReturn($queryExecutor);

        $runnable = $this->createMock(Runnable::class);
        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->exactly(2))->method('add')->willReturn($runnable);
        $pool->expects($this->once())->method('wait');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn([$nonScheduledJob, $scheduledJob]);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(true);

        $processor = new ProcessPoolQueueProcessor(
            $queueUtil,
            $poolFactory,
            $em,
            $picker,
            $configDataProvider,
        );

        $processor->process(Params::create());

        $this->assertSame(2, $txCount);
        $this->assertSame(2, $pendingChecksInTx);
    }

    public function testProcessPoolAndPickerMaterializeSthCollectionBeforeIssuingNestedQueries(): void
    {
        $hasActiveCursor = false;
        $nestedQueryDuringOpenCursor = false;

        $em = $this->createMock(EntityManager::class);
        $job1 = $this->createPartiallyLoadedJob($em, ['id' => 'sth-job-1', 'scheduledJobId' => null]);
        $job2 = $this->createPartiallyLoadedJob($em, ['id' => 'sth-job-2', 'scheduledJobId' => null]);

        $rows = [
            ['id' => 'sth-job-1', 'scheduledJobId' => null],
            ['id' => 'sth-job-2', 'scheduledJobId' => null],
        ];
        $rowIndex = 0;

        $selectSth = $this->createMock(PDOStatement::class);
        $selectSth->method('fetch')->willReturnCallback(function () use (&$rows, &$rowIndex, &$hasActiveCursor) {
            if ($rowIndex < count($rows)) {
                $hasActiveCursor = true;

                return $rows[$rowIndex++];
            }

            $hasActiveCursor = false;

            return false;
        });

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')
            ->with(Job::ENTITY_TYPE)
            ->willReturnOnConsecutiveCalls($job1, $job2);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Select|Update $query) use ($selectSth, &$hasActiveCursor, &$nestedQueryDuringOpenCursor): PDOStatement {
                if ($query instanceof Select) {
                    return $selectSth;
                }

                if ($hasActiveCursor) {
                    $nestedQueryDuringOpenCursor = true;
                }

                return $this->createAffectedStatement(1);
            }
        );

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(
            function (callable $fn) use (&$hasActiveCursor, &$nestedQueryDuringOpenCursor) {
                if ($hasActiveCursor) {
                    $nestedQueryDuringOpenCursor = true;
                }

                return $fn();
            }
        );

        $em->method('getEntityFactory')->willReturn($entityFactory);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getTransactionManager')->willReturn($txManager);

        $selectQuery = SelectBuilder::create()
            ->from(Job::ENTITY_TYPE)
            ->select([Attribute::ID, 'scheduledJobId'])
            ->build();

        /** @var SthCollection<Job> $sthCollection */
        $sthCollection = SthCollection::fromQuery($selectQuery, $em, new RelationsMap());

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->method('isJobPending')->willReturn(true);
        $queueUtil->method('isScheduledJobRunning')->willReturn(false);

        $runnable = $this->createMock(Runnable::class);
        $pool = $this->createMock(AsyncPool::class);
        $pool->expects($this->exactly(2))->method('add')->willReturn($runnable);
        $pool->expects($this->once())->method('wait');

        $poolFactory = $this->createMock(AsyncPoolFactory::class);
        $poolFactory->method('create')->willReturn($pool);

        $picker = $this->createMock(Picker::class);
        $picker->method('pick')->willReturn($sthCollection);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('noTableLocking')->willReturn(false);

        $processor = new ProcessPoolQueueProcessor(
            $queueUtil,
            $poolFactory,
            $em,
            $picker,
            $configDataProvider,
        );

        $processor->process(Params::create());

        $this->assertFalse(
            $nestedQueryDuringOpenCursor,
            'ProcessPoolQueueProcessor must materialize SthCollection before running nested transactions/updates.'
        );
        $this->assertFalse($hasActiveCursor, 'SthCollection cursor must be fully drained.');

        // Also verify Picker::pick() materializes SthCollection when subQueueParamsList is empty.
        $pickerRowIndex = 0;
        $pickerCursorActive = false;
        $pickerSelectSth = $this->createMock(PDOStatement::class);
        $pickerSelectSth->method('fetch')->willReturnCallback(function () use (&$rows, &$pickerRowIndex, &$pickerCursorActive) {
            if ($pickerRowIndex < count($rows)) {
                $pickerCursorActive = true;

                return $rows[$pickerRowIndex++];
            }

            $pickerCursorActive = false;

            return false;
        });

        $pickerEm = $this->createMock(EntityManager::class);
        $pickerEntityFactory = $this->createMock(EntityFactory::class);
        $pickerEntityFactory->method('create')->with(Job::ENTITY_TYPE)->willReturnOnConsecutiveCalls(
            $this->createPartiallyLoadedJob($pickerEm, ['id' => 'sth-job-1']),
            $this->createPartiallyLoadedJob($pickerEm, ['id' => 'sth-job-2']),
        );
        $pickerExecutor = $this->createMock(QueryExecutor::class);
        $pickerExecutor->method('execute')->willReturn($pickerSelectSth);
        $pickerEm->method('getEntityFactory')->willReturn($pickerEntityFactory);
        $pickerEm->method('getQueryExecutor')->willReturn($pickerExecutor);

        /** @var SthCollection<Job> $pickerSthCollection */
        $pickerSthCollection = SthCollection::fromQuery($selectQuery, $pickerEm, new RelationsMap());

        $pickerQueueUtil = $this->createMock(QueueUtil::class);
        $pickerQueueUtil->method('getPendingJobs')->willReturn($pickerSthCollection);

        $realPicker = new Picker($pickerQueueUtil);
        $picked = $realPicker->pick(Params::create());

        $this->assertIsArray($picked, 'Picker::pick() must materialize SthCollection before returning.');
        $this->assertCount(2, $picked);
        $this->assertFalse($pickerCursorActive);
    }

    public function testJobProviderClaimsReadyJobWithDirectUpdateWithoutTriggeringRdbLoader(): void
    {
        $events = [];
        $inTransaction = false;
        $capturedUpdate = null;

        $em = $this->createMock(EntityManager::class);
        $lockedJob = $this->createPartiallyLoadedJob($em, [
            'id' => 'rmq-job-1',
            Job::FIELD_STATUS => Status::READY,
            'startedAt' => null,
        ]);

        $fullJob = $this->createMock(Job::class);
        $fullJob->method('getId')->willReturn('rmq-job-1');
        $fullJob->method('getStatus')->willReturn(Status::RUNNING);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => 'rmq-job-1'])
            ->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('findOne')
            ->willReturnCallback(function () use (&$events, &$inTransaction, $lockedJob): Job {
                $events[] = $inTransaction ? 'FOR_UPDATE_FIND_IN_TX' : 'FOR_UPDATE_FIND_OUTSIDE_TX';

                return $lockedJob;
            });

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->once())
            ->method('select')
            ->with([Attribute::ID, Job::FIELD_STATUS, 'startedAt'])
            ->willReturn($selectBuilder);
        $repo->expects($this->once())
            ->method('getById')
            ->with('rmq-job-1')
            ->willReturnCallback(function () use (&$events, &$inTransaction, $fullJob): Job {
                $events[] = $inTransaction ? 'GET_FULL_IN_TX' : 'GET_FULL_OUTSIDE_TX';

                return $fullJob;
            });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(function (callable $fn) use (&$events, &$inTransaction) {
                $events[] = 'TX_BEGIN';
                $inTransaction = true;

                try {
                    $result = $fn();
                    $events[] = 'TX_COMMIT';

                    return $result;
                } finally {
                    $inTransaction = false;
                }
            });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturnCallback(function (Update $update) use (&$events, &$inTransaction, &$capturedUpdate): PDOStatement {
                $events[] = $inTransaction ? 'UPDATE_RUNNING_IN_TX' : 'UPDATE_RUNNING_OUTSIDE_TX';
                $capturedUpdate = $update;

                return $this->createMock(PDOStatement::class);
            });

        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(Job::class)->willReturn($repo);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->expects($this->never())->method('saveEntity');

        $provider = new JobProvider($em);

        $claimed = $provider->get('rmq-job-1');

        $this->assertSame($fullJob, $claimed);
        $this->assertSame(Status::RUNNING, $claimed->getStatus());
        $this->assertSame([
            'TX_BEGIN',
            'FOR_UPDATE_FIND_IN_TX',
            'UPDATE_RUNNING_IN_TX',
            'TX_COMMIT',
            'GET_FULL_OUTSIDE_TX',
        ], $events);

        $this->assertInstanceOf(Update::class, $capturedUpdate);
        $raw = $capturedUpdate->getRaw();
        $this->assertSame(Status::RUNNING, $raw['set'][Job::FIELD_STATUS] ?? null);
        $this->assertArrayHasKey('pid', $raw['set']);
        $this->assertNotEmpty($raw['set']['startedAt'] ?? null);
        $this->assertNotEmpty($raw['set']['modifiedAt'] ?? null);
        $this->assertSame('rmq-job-1', $raw['whereClause'][Attribute::ID] ?? null);
        $this->assertFalse($raw['whereClause'][Attribute::DELETED] ?? true);
    }

    public function testJobProviderPreservesExistingStartedAtWhenAlreadySet(): void
    {
        $capturedUpdate = null;

        $em = $this->createMock(EntityManager::class);
        $lockedJob = $this->createPartiallyLoadedJob($em, [
            'id' => 'rmq-job-started',
            Job::FIELD_STATUS => Status::READY,
            'startedAt' => '2026-12-10 00:00:00',
        ]);

        $fullJob = $this->createMock(Job::class);
        $fullJob->method('getId')->willReturn('rmq-job-started');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('forUpdate')->willReturnSelf();
        $selectBuilder->method('where')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn($lockedJob);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->willReturn($selectBuilder);
        $repo->method('getById')->willReturn($fullJob);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(fn (callable $fn) => $fn());

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Update $update) use (&$capturedUpdate): PDOStatement {
                $capturedUpdate = $update;

                return $this->createMock(PDOStatement::class);
            });

        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(Job::class)->willReturn($repo);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);

        $provider = new JobProvider($em);
        $provider->get('rmq-job-started');

        $this->assertInstanceOf(Update::class, $capturedUpdate);
        $raw = $capturedUpdate->getRaw();
        $this->assertArrayNotHasKey('startedAt', $raw['set']);
    }

    public function testJobProviderRejectsJobAlreadyClaimedByPeerWithoutUpdating(): void
    {
        $em = $this->createMock(EntityManager::class);
        $runningJob = $this->createPartiallyLoadedJob($em, [
            'id' => 'rmq-job-2',
            Job::FIELD_STATUS => Status::RUNNING,
            'startedAt' => '2026-12-10 00:00:00',
        ]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('forUpdate')->willReturnSelf();
        $selectBuilder->method('where')->with([Attribute::ID => 'rmq-job-2'])->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn($runningJob);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')
            ->with([Attribute::ID, Job::FIELD_STATUS, 'startedAt'])
            ->willReturn($selectBuilder);
        $repo->expects($this->never())->method('getById');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn) => $fn());

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->never())->method('execute');

        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(Job::class)->willReturn($repo);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->expects($this->never())->method('saveEntity');

        $provider = new JobProvider($em);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Job rmq-job-2 is not in status Ready.');

        $provider->get('rmq-job-2');
    }

    public function testJobRunnerRunByIdClaimsWithDirectUpdateInTxWithoutTriggeringRdbLoader(): void
    {
        $events = [];
        $inTransaction = false;
        $status = Status::RUNNING;
        $capturedUpdate = null;

        $em = $this->createMock(EntityManager::class);
        $lockedJob = $this->createPartiallyLoadedJob($em, [
            'id' => 'run-job-1',
            Job::FIELD_STATUS => Status::READY,
            'startedAt' => null,
        ]);

        $fullJob = $this->createMock(Job::class);
        $fullJob->method('getId')->willReturn('run-job-1');
        $fullJob->method('hasId')->willReturn(true);
        $fullJob->method('getStatus')->willReturnCallback(function () use (&$status): string {
            return $status;
        });
        $fullJob->method('getScheduledJobId')->willReturn(null);
        $fullJob->method('getJob')->willReturn('TestJob');
        $fullJob->method('getData')->willReturn((object) []);
        $fullJob->method('getTargetId')->willReturn(null);
        $fullJob->method('getTargetType')->willReturn(null);
        $fullJob->method('setExecutedAtNow')->willReturnSelf();
        $fullJob->method('setStatus')->willReturnCallback(function (string $newStatus) use (&$status, $fullJob): Job {
            $status = $newStatus;

            return $fullJob;
        });

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => 'run-job-1'])
            ->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('findOne')
            ->willReturnCallback(function () use (&$events, &$inTransaction, $lockedJob): Job {
                $events[] = $inTransaction ? 'FOR_UPDATE_FIND_IN_TX' : 'FOR_UPDATE_FIND_OUTSIDE_TX';

                return $lockedJob;
            });

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->once())
            ->method('select')
            ->with([Attribute::ID, Job::FIELD_STATUS, 'startedAt'])
            ->willReturn($selectBuilder);
        $repo->expects($this->once())
            ->method('getById')
            ->with('run-job-1')
            ->willReturnCallback(function () use (&$events, &$inTransaction, $fullJob): Job {
                $events[] = $inTransaction ? 'GET_FULL_IN_TX' : 'GET_FULL_OUTSIDE_TX';

                return $fullJob;
            });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(function (callable $fn) use (&$events, &$inTransaction) {
                $events[] = 'TX_BEGIN';
                $inTransaction = true;

                try {
                    $result = $fn();
                    $events[] = 'TX_COMMIT';

                    return $result;
                } finally {
                    $inTransaction = false;
                }
            });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturnCallback(function (Update $update) use (&$events, &$inTransaction, &$capturedUpdate): PDOStatement {
                $events[] = $inTransaction ? 'UPDATE_RUNNING_IN_TX' : 'UPDATE_RUNNING_OUTSIDE_TX';
                $capturedUpdate = $update;

                return $this->createMock(PDOStatement::class);
            });

        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(Job::class)->willReturn($repo);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->expects($this->once())
            ->method('saveEntity')
            ->with($fullJob)
            ->willReturnCallback(function () use (&$events, &$inTransaction, &$status): void {
                $events[] = ($inTransaction ? 'SAVE_IN_TX:' : 'SAVE_OUTSIDE_TX:') . $status;
            });

        $jobImpl = $this->createMock(JobInterface::class);
        $jobImpl->expects($this->once())
            ->method('run')
            ->willReturnCallback(function () use (&$events, &$inTransaction): void {
                $events[] = $inTransaction ? 'JOB_RUN_IN_TX' : 'JOB_RUN_OUTSIDE_TX';
            });

        $jobFactory = $this->createMock(JobFactory::class);
        $jobFactory->method('create')->with('TestJob')->willReturn($jobImpl);

        $runner = new JobRunner(
            $jobFactory,
            $this->createMock(ScheduleUtil::class),
            $em,
            $this->createMock(Log::class),
        );

        $runner->runById('run-job-1');

        $this->assertSame([
            'TX_BEGIN',
            'FOR_UPDATE_FIND_IN_TX',
            'UPDATE_RUNNING_IN_TX',
            'TX_COMMIT',
            'GET_FULL_OUTSIDE_TX',
            'JOB_RUN_OUTSIDE_TX',
            'SAVE_OUTSIDE_TX:Success',
        ], $events);

        $this->assertInstanceOf(Update::class, $capturedUpdate);
        $raw = $capturedUpdate->getRaw();
        $this->assertSame(Status::RUNNING, $raw['set'][Job::FIELD_STATUS] ?? null);
        $this->assertArrayHasKey('pid', $raw['set']);
        $this->assertNotEmpty($raw['set']['startedAt'] ?? null);
    }

    public function testJobRunnerRunByIdRejectsPeerClaimedJobWithoutUpdatingOrExecuting(): void
    {
        $em = $this->createMock(EntityManager::class);
        $runningJob = $this->createPartiallyLoadedJob($em, [
            'id' => 'run-job-2',
            Job::FIELD_STATUS => Status::RUNNING,
            'startedAt' => '2026-12-10 00:00:00',
        ]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('forUpdate')->willReturnSelf();
        $selectBuilder->method('where')->with([Attribute::ID => 'run-job-2'])->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn($runningJob);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')
            ->with([Attribute::ID, Job::FIELD_STATUS, 'startedAt'])
            ->willReturn($selectBuilder);
        $repo->expects($this->never())->method('getById');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn) => $fn());

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->never())->method('execute');

        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(Job::class)->willReturn($repo);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->expects($this->never())->method('saveEntity');

        $jobFactory = $this->createMock(JobFactory::class);
        $jobFactory->expects($this->never())->method('create');

        $runner = new JobRunner(
            $jobFactory,
            $this->createMock(ScheduleUtil::class),
            $em,
            $this->createMock(Log::class),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Can't run job 'run-job-2' with not Ready status.");

        $runner->runById('run-job-2');
    }

    public function testBaseLockerResetsIsLockedOnFailedCommitRollbackAndStart(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('exec')->willReturn(0);

        $composer = $this->createMock(QueryComposer::class);
        $composer->method('composeLockTable')->willReturn('LOCK TABLE "job" IN EXCLUSIVE MODE');

        // Case 1: commit() throws -> isLocked() must still reset to false via finally.
        $txCommitFail = $this->createMock(TransactionManager::class);
        $txCommitFail->expects($this->once())->method('start');
        $txCommitFail->expects($this->once())->method('commit')->willThrowException(new RuntimeException('Commit fail'));

        $locker1 = new BaseLocker($pdo, $composer, $txCommitFail);
        $locker1->lockExclusive(Job::ENTITY_TYPE);
        $this->assertTrue($locker1->isLocked());

        try {
            $locker1->commit();
            $this->fail('Expected commit exception');
        } catch (RuntimeException $e) {
            $this->assertSame('Commit fail', $e->getMessage());
        }

        $this->assertFalse($locker1->isLocked(), 'BaseLocker::commit() must reset isLocked even when commit throws.');

        // Case 2: start() throws -> isLocked() must remain false.
        $txStartFail = $this->createMock(TransactionManager::class);
        $txStartFail->expects($this->once())->method('start')->willThrowException(new RuntimeException('Start fail'));

        $locker2 = new BaseLocker($pdo, $composer, $txStartFail);

        try {
            $locker2->lockExclusive(Job::ENTITY_TYPE);
            $this->fail('Expected start exception');
        } catch (RuntimeException $e) {
            $this->assertSame('Start fail', $e->getMessage());
        }

        $this->assertFalse($locker2->isLocked(), 'BaseLocker::lockExclusive() must not set isLocked when start() throws.');

        // Case 3: rollback() throws -> isLocked() must still reset to false via finally.
        $txRollbackFail = $this->createMock(TransactionManager::class);
        $txRollbackFail->expects($this->once())->method('start');
        $txRollbackFail->expects($this->once())->method('rollback')->willThrowException(new RuntimeException('Rollback fail'));

        $locker3 = new BaseLocker($pdo, $composer, $txRollbackFail);
        $locker3->lockShare(Job::ENTITY_TYPE);
        $this->assertTrue($locker3->isLocked());

        try {
            $locker3->rollback();
            $this->fail('Expected rollback exception');
        } catch (RuntimeException $e) {
            $this->assertSame('Rollback fail', $e->getMessage());
        }

        $this->assertFalse($locker3->isLocked(), 'BaseLocker::rollback() must reset isLocked even when rollback throws.');

        // Case 4: pdo->exec() throws on lockExclusive() / lockShare() -> rolls back started tx and keeps isLocked false.
        $pdoFail = $this->createMock(PDO::class);
        $pdoFail->expects($this->exactly(2))->method('exec')->willThrowException(new RuntimeException('Lock timeout 55P03'));

        $txExecFail = $this->createMock(TransactionManager::class);
        $txExecFail->expects($this->exactly(2))->method('start');
        $txExecFail->expects($this->exactly(2))
            ->method('rollback')
            ->willReturnCallback(function (): void {
                throw new RuntimeException('Secondary rollback error');
            });

        $locker4 = new BaseLocker($pdoFail, $composer, $txExecFail);

        foreach (['lockExclusive', 'lockShare'] as $method) {
            try {
                $locker4->$method(Job::ENTITY_TYPE);
                $this->fail("Expected lock timeout on $method");
            } catch (RuntimeException $e) {
                $this->assertSame('Lock timeout 55P03', $e->getMessage());
            }

            $this->assertFalse($locker4->isLocked(), "BaseLocker::$method() must not leave isLocked=true when exec() throws.");
        }

        // Case 5: composeLockTable() throws -> transaction is not even started and isLocked stays false.
        $badComposer = $this->createMock(QueryComposer::class);
        $badComposer->expects($this->once())->method('composeLockTable')->willThrowException(new RuntimeException('Compose error'));

        $txNeverStarted = $this->createMock(TransactionManager::class);
        $txNeverStarted->expects($this->never())->method('start');
        $txNeverStarted->expects($this->never())->method('rollback');

        $locker5 = new BaseLocker($pdo, $badComposer, $txNeverStarted);

        try {
            $locker5->lockExclusive(Job::ENTITY_TYPE);
            $this->fail('Expected compose exception');
        } catch (RuntimeException $e) {
            $this->assertSame('Compose error', $e->getMessage());
        }

        $this->assertFalse($locker5->isLocked());

        // Case 6: Nested 2nd lock fails on exec() -> rolls back nested savepoint while keeping outer isLocked=true.
        $pdoSecondFail = $this->createMock(PDO::class);
        $pdoSecondFail->expects($this->exactly(2))
            ->method('exec')
            ->willReturnCallback(function () use (&$execCall): int {
                $execCall = ($execCall ?? 0) + 1;

                if ($execCall === 2) {
                    throw new RuntimeException('Second lock deadlock');
                }

                return 0;
            });

        $txNested = $this->createMock(TransactionManager::class);
        $txNested->expects($this->exactly(2))->method('start');
        $txNested->expects($this->once())->method('rollback');

        $locker6 = new BaseLocker($pdoSecondFail, $composer, $txNested);
        $locker6->lockExclusive(Job::ENTITY_TYPE);
        $this->assertTrue($locker6->isLocked());

        try {
            $locker6->lockShare('Account');
            $this->fail('Expected second lock exception');
        } catch (RuntimeException $e) {
            $this->assertSame('Second lock deadlock', $e->getMessage());
        }

        $this->assertTrue($locker6->isLocked(), 'Outer lock must remain marked locked after nested lock failure.');

        // Case 7: MysqlLocker::lockExclusive()/lockShare() throws on exec() -> isLocked stays false.
        $mysqlPdoFail = $this->createMock(PDO::class);
        $mysqlPdoFail->expects($this->exactly(2))->method('exec')->willThrowException(new RuntimeException('MySQL lock wait timeout'));
        $mysqlComposer = $this->createMock(MysqlQueryComposer::class);
        $mysqlComposer->method('composeLockTable')->willReturn('LOCK TABLES `job` WRITE');
        $mysqlLocker = new MysqlLocker($mysqlPdoFail, $mysqlComposer, $this->createMock(TransactionManager::class));

        foreach (['lockExclusive', 'lockShare'] as $method) {
            try {
                $mysqlLocker->$method(Job::ENTITY_TYPE);
                $this->fail("Expected MySQL lock exception on $method");
            } catch (RuntimeException $e) {
                $this->assertSame('MySQL lock wait timeout', $e->getMessage());
            }

            $this->assertFalse($mysqlLocker->isLocked(), "MysqlLocker::$method() must not leave isLocked=true when exec() throws.");
        }

        // Case 8: MysqlLocker::commit()/rollback() returns false from exec() -> throws RuntimeException and resets isLocked.
        $mysqlPdoUnlockFalse = $this->createMock(PDO::class);
        $mysqlPdoUnlockFalse->method('exec')->willReturnCallback(
            fn (string $sql): int|false => str_starts_with($sql, 'UNLOCK') ? false : 0
        );
        $mysqlComposer2 = $this->createMock(MysqlQueryComposer::class);
        $mysqlComposer2->method('composeLockTable')->willReturn('LOCK TABLES `job` WRITE');
        $mysqlComposer2->method('composeUnlockTables')->willReturn('UNLOCK TABLES');
        $mysqlLocker2 = new MysqlLocker($mysqlPdoUnlockFalse, $mysqlComposer2, $this->createMock(TransactionManager::class));

        foreach (['commit', 'rollback'] as $unlockMethod) {
            $mysqlLocker2->lockExclusive(Job::ENTITY_TYPE);
            $this->assertTrue($mysqlLocker2->isLocked());

            try {
                $mysqlLocker2->$unlockMethod();
                $this->fail("Expected RuntimeException when MysqlLocker::$unlockMethod() exec() returns false.");
            } catch (RuntimeException $e) {
                $this->assertSame('Failed to unlock tables.', $e->getMessage());
                $this->assertFalse($mysqlLocker2->isLocked());
            }
        }
    }

    public function testBaseLockerAndMysqlLockerWrapDeadlockPdoExceptionsIntoDeadlockException(): void
    {
        $deadlockCases = [
            'pg-40P01' => ['40P01', 7, 'ERROR: deadlock detected'],
            'mysql-40001-1213' => ['40001', 1213, 'Deadlock found when trying to get lock'],
            'mariadb-HY000-1020' => ['HY000', 1020, 'Record has changed since last read'],
        ];

        $composer = $this->createMock(QueryComposer::class);
        $composer->method('composeLockTable')->willReturn('LOCK TABLE "job" IN EXCLUSIVE MODE');

        $mysqlComposer = $this->createMock(MysqlQueryComposer::class);
        $mysqlComposer->method('composeLockTable')->willReturn('LOCK TABLES `job` WRITE');

        foreach ($deadlockCases as $label => $errorInfo) {
            $pdoErr = new PDOException("Deadlock case $label");
            $pdoErr->errorInfo = $errorInfo;

            // BaseLocker must roll back started tx, keep isLocked=false, and throw DeadlockException.
            $pgPdo = $this->createMock(PDO::class);
            $pgPdo->expects($this->once())->method('exec')->willThrowException($pdoErr);

            $tx = $this->createMock(TransactionManager::class);
            $tx->expects($this->once())->method('start');
            $tx->expects($this->once())->method('rollback');

            $baseLocker = new BaseLocker($pgPdo, $composer, $tx);

            try {
                $baseLocker->lockExclusive(Job::ENTITY_TYPE);
                $this->fail("Expected BaseLocker DeadlockException for $label.");
            } catch (DeadlockException $e) {
                $this->assertSame("Deadlock case $label", $e->getMessage());
                $this->assertSame($pdoErr, $e->getPrevious());
                $this->assertFalse($baseLocker->isLocked());
            }

            // MysqlLocker must keep isLocked=false and throw DeadlockException.
            $mysqlPdo = $this->createMock(PDO::class);
            $mysqlPdo->expects($this->once())->method('exec')->willThrowException($pdoErr);

            $mysqlLocker = new MysqlLocker($mysqlPdo, $mysqlComposer, $this->createMock(TransactionManager::class));

            try {
                $mysqlLocker->lockExclusive(Job::ENTITY_TYPE);
                $this->fail("Expected MysqlLocker DeadlockException for $label.");
            } catch (DeadlockException $e) {
                $this->assertSame("Deadlock case $label", $e->getMessage());
                $this->assertSame($pdoErr, $e->getPrevious());
                $this->assertFalse($mysqlLocker->isLocked());
            }
        }

        // Non-deadlock PDOException (e.g. lock wait timeout 1205 / 55P03) must NOT be wrapped into DeadlockException.
        $timeoutErr = new PDOException('Lock wait timeout exceeded');
        $timeoutErr->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];

        $mysqlTimeoutPdo = $this->createMock(PDO::class);
        $mysqlTimeoutPdo->expects($this->once())->method('exec')->willThrowException($timeoutErr);
        $mysqlTimeoutLocker = new MysqlLocker($mysqlTimeoutPdo, $mysqlComposer, $this->createMock(TransactionManager::class));

        try {
            $mysqlTimeoutLocker->lockExclusive(Job::ENTITY_TYPE);
            $this->fail('Expected raw PDOException for non-deadlock timeout.');
        } catch (PDOException $e) {
            $this->assertSame($timeoutErr, $e);
            $this->assertFalse($mysqlTimeoutLocker->isLocked());
        }

        // BaseLocker::commit() must also wrap commit-time deadlock PDOException and reset isLocked.
        $commitDeadlock = new PDOException('Commit deadlock 40P01');
        $commitDeadlock->errorInfo = ['40P01', 7, 'ERROR: deadlock detected'];

        $commitPdo = $this->createMock(PDO::class);
        $commitPdo->expects($this->once())->method('exec')->willReturn(0);

        $commitTx = $this->createMock(TransactionManager::class);
        $commitTx->expects($this->once())->method('start');
        $commitTx->expects($this->once())->method('commit')->willThrowException($commitDeadlock);

        $commitLocker = new BaseLocker($commitPdo, $composer, $commitTx);
        $commitLocker->lockExclusive(Job::ENTITY_TYPE);

        try {
            $commitLocker->commit();
            $this->fail('Expected DeadlockException from BaseLocker::commit().');
        } catch (DeadlockException $e) {
            $this->assertSame('Commit deadlock 40P01', $e->getMessage());
            $this->assertSame($commitDeadlock, $e->getPrevious());
            $this->assertFalse($commitLocker->isLocked());
        }
    }

    private function createAffectedStatement(int $rowCount): PDOStatement
    {
        $sth = $this->createMock(PDOStatement::class);
        $sth->method('rowCount')->willReturn($rowCount);

        return $sth;
    }

    /**
     * @param array<string, mixed> $selectedValues
     */
    private function createPartiallyLoadedJob(EntityManager $em, array $selectedValues): Job
    {
        $spyLoader = $this->createMock(EntityDataLoader::class);
        $spyLoader->expects($this->never())->method('load');

        $job = new Job(
            Job::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'status' => ['type' => Entity::VARCHAR],
                    'startedAt' => ['type' => Entity::DATETIME],
                    'pid' => ['type' => Entity::INT],
                    'scheduledJobId' => ['type' => Entity::FOREIGN_ID],
                    'scheduledJobJob' => ['type' => Entity::FOREIGN],
                ],
                'relations' => [],
            ],
            $em,
            loader: $spyLoader,
        );

        $job->setMultiple($selectedValues);
        $job->setAsFetched();
        $job->setAsPartiallyLoaded();

        return $job;
    }
}
