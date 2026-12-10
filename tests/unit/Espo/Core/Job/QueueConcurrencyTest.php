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
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Locker\BaseLocker;
use Espo\ORM\Locker\Locker;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Exception;
use PDO;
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

                return $this->createMock(PDOStatement::class);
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
            ->willReturn($this->createMock(PDOStatement::class));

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

                return $this->createMock(PDOStatement::class);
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

    public function testProcessPoolScheduledJobRollsBackTableLockWhenCommitThrowsAndPreservesOriginalException(): void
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
        $locker->expects($this->once())
            ->method('commit')
            ->willThrowException(new RuntimeException('Commit failed'));
        $locker->expects($this->once())
            ->method('rollback')
            ->willThrowException(new RuntimeException("Can't rollback not started transaction."));

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->method('isJobPending')->willReturn(true);
        $queueUtil->method('isScheduledJobRunning')->willReturn(false);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Update::class))
            ->willReturn($this->createMock(PDOStatement::class));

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

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Commit failed');

        $processor->process(Params::create());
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
