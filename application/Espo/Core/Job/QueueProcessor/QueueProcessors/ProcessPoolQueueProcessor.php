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

namespace Espo\Core\Job\QueueProcessor\QueueProcessors;

use Espo\Core\Job\AsyncPoolFactory;
use Espo\Core\Job\ConfigDataProvider;
use Espo\Core\Job\Job\Status;
use Espo\Core\Job\JobTask;
use Espo\Core\Job\QueueProcessor;
use Espo\Core\Job\QueueProcessor\Params;
use Espo\Core\Job\QueueProcessor\Picker;
use Espo\Core\Job\QueueUtil;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Entities\Job;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\SthCollection;
use Spatie\Async\Pool as AsyncPool;
use Throwable;

class ProcessPoolQueueProcessor implements QueueProcessor
{
    private const int MAX_LOCK_ATTEMPT_COUNT = 4;

    public function __construct(
        private QueueUtil $queueUtil,
        private AsyncPoolFactory $asyncPoolFactory,
        private EntityManager $entityManager,
        private Picker $picker,
        private ConfigDataProvider $configDataProvider,
    ) {}

    public function process(Params $params): void
    {
        $skipLock = $this->skipLock($params);
        $noTableLocking = $this->configDataProvider->noTableLocking();

        $pool = $this->asyncPoolFactory->create();

        $jobList = $this->picker->pick($params);

        if ($jobList instanceof SthCollection) {
            $jobList = iterator_to_array($jobList, false);
        }

        try {
            foreach ($jobList as $job) {
                $this->processJob($skipLock, $noTableLocking, $job, $pool);
            }
        } finally {
            $pool->wait();
        }
    }

    private function processJob(bool $skipLock, bool $noTableLocking, Job $job, AsyncPool $pool): void
    {
        $lockTable = !$skipLock && !$noTableLocking && $job->getScheduledJobId();

        if ($lockTable) {
            if (!$this->claimJobWithTableLock($job)) {
                return;
            }

            $this->runJob($job, $pool);

            return;
        }

        if (!$skipLock) {
            /** @var bool $prepared */
            $prepared = $this->entityManager
                ->getTransactionManager()
                ->run(function () use ($job): bool {
                    if ($this->toSkip(false, $job)) {
                        return false;
                    }

                    return $this->prepareJob($job);
                });

            if (!$prepared) {
                return;
            }

            $this->runJob($job, $pool);

            return;
        }

        if ($this->toSkip(true, $job)) {
            return;
        }

        if (!$this->prepareJob($job)) {
            return;
        }

        $this->runJob($job, $pool);
    }

    private function claimJobWithTableLock(Job $job): bool
    {
        $locker = $this->entityManager->getLocker();

        for ($attempt = 1; ; $attempt++) {
            try {
                // MySQL doesn't allow to lock non-existent rows. We resort to locking an entire table.
                $locker->lockExclusive(Job::ENTITY_TYPE);

                if ($this->toSkip(false, $job) || !$this->prepareJob($job)) {
                    $locker->rollback();

                    return false;
                }

                $locker->commit();

                return true;
            } catch (DeadlockException $e) {
                if ($locker->isLocked()) {
                    try {
                        $locker->rollback();
                    } catch (Throwable) {
                    }
                }

                if ($attempt >= self::MAX_LOCK_ATTEMPT_COUNT) {
                    throw $e;
                }
            } catch (Throwable $e) {
                if ($locker->isLocked()) {
                    try {
                        $locker->rollback();
                    } catch (Throwable) {
                    }
                }

                throw $e;
            }
        }
    }

    private function toSkip(bool $noLock, Job $job): bool
    {
        if (!$noLock && !$this->queueUtil->isJobPending($job)) {
            return true;
        }

        if ($this->queueUtil->isScheduledJobRunning($job)) {
            return true;
        }

        return false;
    }

    private function prepareJob(Job $job): bool
    {
        $now = DateTimeUtil::getSystemNowString();

        $update = UpdateBuilder::create()
            ->in(Job::ENTITY_TYPE)
            ->set([
                Job::FIELD_STATUS => Status::READY,
                // Needed for failing not started.
                'startedAt' => $now,
                'modifiedAt' => $now,
            ])
            ->where([
                Attribute::ID => $job->getId(),
                Job::FIELD_STATUS => Status::PENDING,
                Attribute::DELETED => false,
            ])
            ->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($update);

        return $sth->rowCount() > 0;
    }

    private function runJob(Job $job, AsyncPool $pool): void
    {
        $task = new JobTask($job->getId());

        $pool->add($task);
    }

    private function skipLock(Params $params): bool
    {
        return
            $params->getGroup() !== null ||
            $params->getQueue() !== null;
    }
}
