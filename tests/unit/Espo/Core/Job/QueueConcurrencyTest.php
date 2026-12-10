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
use Espo\ORM\Entity;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Locker\Locker;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Exception;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Spatie\Async\Pool as AsyncPool;
use Spatie\Async\Process\Runnable;

class QueueConcurrencyTest extends TestCase
{
    public function testProcessPoolNonScheduledJobWrapsIsJobPendingAndPrepareJobInTransactionBeforeDispatch(): void
    {
        $events = [];
        $inTransaction = false;

        $job = $this->createJobMock('job-1', scheduledJobId: null);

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

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->expects($this->once())
            ->method('saveEntity')
            ->with($job)
            ->willReturnCallback(function () use (&$events, &$inTransaction): void {
                $events[] = $inTransaction ? 'SAVE_READY_IN_TX' : 'SAVE_READY_OUTSIDE_TX';
            });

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
            'SAVE_READY_IN_TX',
            'TX_COMMIT',
            'POOL_ADD_OUTSIDE_TX',
        ], $events);
    }

    public function testProcessPoolNonScheduledJobDeadlockRetryKeepsBothStatusAndStartedAtDirty(): void
    {
        $em = $this->createMock(EntityManager::class);

        $job = new Job(Job::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'startedAt' => ['type' => Entity::DATETIME],
                'scheduledJobId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ], $em);
        $job->setMultiple(['id' => 'job-retry-1', 'scheduledJobId' => null]);
        $job->setAsFetched();

        $attempt = 0;
        $retryChangedStatus = false;
        $retryChangedStartedAt = false;

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(function (callable $fn) use (&$attempt) {
                while (true) {
                    $attempt++;

                    try {
                        $res = $fn();

                        if ($attempt === 1) {
                            // Simulates deadlock at commit() after saveEntity() already updated fetched values.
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

        $em->method('getTransactionManager')->willReturn($txManager);
        $em->expects($this->exactly(2))
            ->method('saveEntity')
            ->with($job)
            ->willReturnCallback(
                function (Job $entity) use (&$attempt, &$retryChangedStatus, &$retryChangedStartedAt): void {
                    if ($attempt === 2) {
                        $retryChangedStatus = $entity->isAttributeChanged(Job::FIELD_STATUS);
                        $retryChangedStartedAt = $entity->isAttributeChanged('startedAt');
                    }

                    // Mimics RDBRepository::saveInternal() calling updateFetchedValues() before commit().
                    $entity->updateFetchedValues();
                }
            );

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
        $this->assertTrue($retryChangedStatus, 'status must remain dirty on deadlock retry.');
        $this->assertTrue($retryChangedStartedAt, 'startedAt must remain dirty on deadlock retry.');
    }

    public function testProcessPoolNonScheduledJobSkipsSaveAndDispatchWhenPeerClaimedJob(): void
    {
        $job = $this->createJobMock('job-2', scheduledJobId: null);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(fn (callable $fn) => $fn());

        $queueUtil = $this->createMock(QueueUtil::class);
        $queueUtil->expects($this->once())
            ->method('isJobPending')
            ->with($job)
            ->willReturn(false);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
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

    public function testProcessPoolScheduledJobRollsBackTableLockWhenPrepareJobThrowsAndPreservesOriginalException(): void
    {
        $job = $this->createJobMock('job-sched-1', scheduledJobId: 'sched-1');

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

        $em = $this->createMock(EntityManager::class);
        $em->method('getLocker')->willReturn($locker);
        $em->expects($this->once())->method('saveEntity');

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

    public function testJobProviderClaimsReadyJobWithLocalColumnsInTransactionThenLoadsFullEntity(): void
    {
        $events = [];
        $inTransaction = false;
        $status = Status::READY;

        $lockedJob = $this->createMock(Job::class);
        $lockedJob->method('getId')->willReturn('rmq-job-1');
        $lockedJob->method('getStatus')->willReturnCallback(function () use (&$status): string {
            return $status;
        });
        $lockedJob->method('getStartedAt')->willReturn(null);
        $lockedJob->expects($this->once())->method('setStartedAtNow')->willReturnSelf();
        $lockedJob->expects($this->once())
            ->method('setStatus')
            ->with(Status::RUNNING)
            ->willReturnCallback(function (string $newStatus) use (&$status, $lockedJob): Job {
                $status = $newStatus;

                return $lockedJob;
            });
        $lockedJob->expects($this->once())->method('setPid')->willReturnSelf();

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
            ->with([Attribute::ID, Job::FIELD_STATUS, 'startedAt', 'pid'])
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

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(Job::class)->willReturn($repo);
        $em->expects($this->once())
            ->method('saveEntity')
            ->with($lockedJob)
            ->willReturnCallback(function () use (&$events, &$inTransaction): void {
                $events[] = $inTransaction ? 'SAVE_RUNNING_IN_TX' : 'SAVE_RUNNING_OUTSIDE_TX';
            });

        $provider = new JobProvider($em);

        $claimed = $provider->get('rmq-job-1');

        $this->assertSame($fullJob, $claimed);
        $this->assertSame(Status::RUNNING, $claimed->getStatus());
        $this->assertSame([
            'TX_BEGIN',
            'FOR_UPDATE_FIND_IN_TX',
            'SAVE_RUNNING_IN_TX',
            'TX_COMMIT',
            'GET_FULL_OUTSIDE_TX',
        ], $events);
    }

    public function testJobProviderRejectsJobAlreadyClaimedByPeerWithoutSaving(): void
    {
        $runningJob = $this->createMock(Job::class);
        $runningJob->method('getStatus')->willReturn(Status::RUNNING);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('forUpdate')->willReturnSelf();
        $selectBuilder->method('where')->with([Attribute::ID => 'rmq-job-2'])->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn($runningJob);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')
            ->with([Attribute::ID, Job::FIELD_STATUS, 'startedAt', 'pid'])
            ->willReturn($selectBuilder);
        $repo->expects($this->never())->method('getById');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn) => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(Job::class)->willReturn($repo);
        $em->expects($this->never())->method('saveEntity');

        $provider = new JobProvider($em);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Job rmq-job-2 is not in status Ready.');

        $provider->get('rmq-job-2');
    }

    public function testJobRunnerRunByIdLocksLocalColumnsInTransactionThenLoadsAndRunsOutsideTransaction(): void
    {
        $events = [];
        $inTransaction = false;
        $status = Status::READY;

        $lockedJob = $this->createMock(Job::class);
        $lockedJob->method('getId')->willReturn('run-job-1');
        $lockedJob->method('getStatus')->willReturnCallback(function () use (&$status): string {
            return $status;
        });
        $lockedJob->method('getStartedAt')->willReturn(null);
        $lockedJob->method('setStartedAtNow')->willReturnSelf();
        $lockedJob->method('setPid')->willReturnSelf();
        $lockedJob->method('setStatus')->willReturnCallback(function (string $newStatus) use (&$status, $lockedJob): Job {
            $status = $newStatus;

            return $lockedJob;
        });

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
            ->with([Attribute::ID, Job::FIELD_STATUS, 'startedAt', 'pid'])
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

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(Job::class)->willReturn($repo);
        $em->method('saveEntity')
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
            'SAVE_IN_TX:Running',
            'TX_COMMIT',
            'GET_FULL_OUTSIDE_TX',
            'JOB_RUN_OUTSIDE_TX',
            'SAVE_OUTSIDE_TX:Success',
        ], $events);
    }

    public function testJobRunnerRunByIdRejectsPeerClaimedJobWithoutSavingOrExecuting(): void
    {
        $runningJob = $this->createMock(Job::class);
        $runningJob->method('getStatus')->willReturn(Status::RUNNING);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('forUpdate')->willReturnSelf();
        $selectBuilder->method('where')->with([Attribute::ID => 'run-job-2'])->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn($runningJob);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')
            ->with([Attribute::ID, Job::FIELD_STATUS, 'startedAt', 'pid'])
            ->willReturn($selectBuilder);
        $repo->expects($this->never())->method('getById');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn) => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(Job::class)->willReturn($repo);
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

    private function createJobMock(string $id, ?string $scheduledJobId): Job
    {
        $job = $this->createMock(Job::class);
        $job->method('getId')->willReturn($id);
        $job->method('getScheduledJobId')->willReturn($scheduledJobId);
        $job->method('setStartedAtNow')->willReturnSelf();
        $job->method('setStatus')->willReturnSelf();

        return $job;
    }
}
