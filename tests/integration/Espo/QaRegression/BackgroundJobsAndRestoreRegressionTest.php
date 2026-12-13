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

namespace tests\integration\Espo\QaRegression;

use Espo\Classes\Jobs\AuthTokenControl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\Job\Status as JobStatus;
use Espo\Core\Job\JobRunner;
use Espo\Core\Job\QueueName;
use Espo\Core\Job\QueueUtil;
use Espo\Core\MassAction\Jobs\Process as MassActionProcessJob;
use Espo\Core\MassAction\Params as MassActionParams;
use Espo\Core\MassAction\Service as MassActionService;
use Espo\Core\MassAction\ServiceParams as MassActionServiceParams;
use Espo\Core\Name\Field;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\System;
use Espo\Entities\AuthToken;
use Espo\Entities\Job as JobEntity;
use Espo\Entities\MassAction as MassActionEntity;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\ScheduledJob;
use Espo\Entities\ScheduledJobLogRecord;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Stream\Jobs\ControlFollowers;
use Espo\Tools\Stream\Service as StreamService;
use PDO;
use RuntimeException;
use stdClass;
use tests\integration\Core\BaseTestCase;

/**
 * Live-MariaDB regression suite for background jobs, async MassAction/Stream ACL invariants,
 * and soft-delete/restore relational integrity across Contact, Account, and User graphs.
 *
 * All assertions validate forward-compatible healthy invariants, security gates, and raw SQL
 * relational consistency so both EspoCRM 10.1.4 HEAD and upcoming core bug fixes stay green.
 */
class BackgroundJobsAndRestoreRegressionTest extends BaseTestCase
{
    /**
     * Verifies core scheduled/background job lifecycle controls under system user context:
     * 1. AuthTokenControl enforces both combined and single-policy token expiration:
     *    - authTokenLifetime=8 / authTokenMaxIdleTime=1 preserves fresh active tokens (30m / 5m)
     *      and deactivates both-expired tokens (10h / 90m).
     *    - authTokenLifetime=8 / authTokenMaxIdleTime=0 expires old active tokens (10h / 5m)
     *      while keeping fresh tokens (1h / 5m) active.
     *    - authTokenLifetime=0 / authTokenMaxIdleTime=1 expires idle tokens (2h / 90m)
     *      while keeping recently active tokens (2h / 5m) active.
     * 2. QueueUtil::updateFailedJobAttempts() requeues due retryable Failed jobs (attempts 2->1,
     *    failedAttempts 0->1, status Failed->Pending), enforces the attempts 1->0 exhaustion boundary,
     *    leaves exhausted Failed jobs (attempts=0) Failed, and does not requeue future execute_time jobs.
     * 3. QueueUtil::removePendingJobDuplicates() verifies the no-false-positive-deletion invariant:
     *    seeding 1 overdue + 1 future Pending job for a ScheduledJob must keep both rows intact
     *    (deleted=0, status=Pending); multi-overdue duplicate pruning defect BUG-11 is tracked
     *    separately in scripts/qa/repros/verify-live-bugs.php.
     * 4. JobRunner::run() transitions a real Dummy job Pending -> Success (stamping startedAt and
     *    executedAt) and transitions a throwing real MassAction\Jobs\Process job (nonexistent target ID)
     *    Pending -> Failed (stamping startedAt, leaving executedAt null); JobRunner::runById() rejects
     *    missing and non-Ready jobs with RuntimeException while executing Ready jobs to Success.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testScheduledJobLifecycleSystemContextAndRetryControls(): void
    {
        $em = $this->getEntityManager();
        $sql = $em->getSqlExecutor();
        $factory = $this->getInjectableFactory();
        $config = $this->getConfig();

        $this->assertSame('system', $this->getContainer()->getByClass(User::class)->getId());

        $origLifetime = $config->get('authTokenLifetime');
        $origMaxIdleTime = $config->get('authTokenMaxIdleTime');

        try {
            $this->setConfigParams([
                'authTokenLifetime' => 8,
                'authTokenMaxIdleTime' => 1,
            ]);

            $this->assertSame(8, $this->getConfig()->get('authTokenLifetime'));
            $this->assertSame(1, $this->getConfig()->get('authTokenMaxIdleTime'));

            $tokenUser = $this->createUser([
                User::FIELD_USER_NAME => 'qa-job-token-user',
                'lastName' => 'TokenUser',
            ]);

            $healthyToken = $em->createEntity(AuthToken::ENTITY_TYPE, [
                AuthToken::ATTR_USER_ID => $tokenUser->getId(),
                AuthToken::FIELD_TOKEN => 'qa-tok-healthy-' . bin2hex(random_bytes(4)),
                'hash' => hash('sha256', 'qa-tok-healthy'),
                AuthToken::FIELD_IS_ACTIVE => true,
            ]);

            $expiredToken = $em->createEntity(AuthToken::ENTITY_TYPE, [
                AuthToken::ATTR_USER_ID => $tokenUser->getId(),
                AuthToken::FIELD_TOKEN => 'qa-tok-expired-' . bin2hex(random_bytes(4)),
                'hash' => hash('sha256', 'qa-tok-expired'),
                AuthToken::FIELD_IS_ACTIVE => true,
            ]);

            $healthyId = $healthyToken->getId();
            $expiredId = $expiredToken->getId();

            $this->assertValidId($healthyId);
            $this->assertValidId($expiredId);

            $sql->execute(
                "UPDATE auth_token " .
                "SET created_at = UTC_TIMESTAMP() - INTERVAL 30 MINUTE, " .
                "last_access = UTC_TIMESTAMP() - INTERVAL 5 MINUTE " .
                "WHERE id = '{$healthyId}'"
            );

            $sql->execute(
                "UPDATE auth_token " .
                "SET created_at = UTC_TIMESTAMP() - INTERVAL 10 HOUR, " .
                "last_access = UTC_TIMESTAMP() - INTERVAL 90 MINUTE " .
                "WHERE id = '{$expiredId}'"
            );

            $authTokenControl = $factory->create(AuthTokenControl::class);
            $authTokenControl->run();

            $this->assertSame(
                1,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$healthyId}'"),
                'Healthy active token (30m old, 5m idle) must remain active.'
            );
            $this->assertSame(
                0,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$expiredId}'"),
                'Both-expired token (10h old, 90m idle) must be deactivated.'
            );

            $healthyReloaded = $em->getRDBRepositoryByClass(AuthToken::class)->getById($healthyId);
            $expiredReloaded = $em->getRDBRepositoryByClass(AuthToken::class)->getById($expiredId);
            $this->assertNotNull($healthyReloaded);
            $this->assertNotNull($expiredReloaded);
            $this->assertTrue($healthyReloaded->isActive());
            $this->assertFalse($expiredReloaded->isActive());

            // Single-policy (a): authTokenLifetime = 8h, authTokenMaxIdleTime = 0 (disabled).
            // Must expire an old active token (-10h created / -5m lastAccess) while keeping
            // a fresh active token (-1h created / -5m lastAccess) active on both master and hardening.
            $this->setConfigParams([
                'authTokenLifetime' => 8,
                'authTokenMaxIdleTime' => 0,
            ]);
            $this->assertSame(8, $this->getConfig()->get('authTokenLifetime'));
            $this->assertSame(0, $this->getConfig()->get('authTokenMaxIdleTime'));

            $lifetimeExpiredToken = $em->createEntity(AuthToken::ENTITY_TYPE, [
                AuthToken::ATTR_USER_ID => $tokenUser->getId(),
                AuthToken::FIELD_TOKEN => 'qa-tok-life-exp-' . bin2hex(random_bytes(4)),
                'hash' => hash('sha256', 'qa-tok-life-exp'),
                AuthToken::FIELD_IS_ACTIVE => true,
            ]);
            $lifetimeFreshToken = $em->createEntity(AuthToken::ENTITY_TYPE, [
                AuthToken::ATTR_USER_ID => $tokenUser->getId(),
                AuthToken::FIELD_TOKEN => 'qa-tok-life-fresh-' . bin2hex(random_bytes(4)),
                'hash' => hash('sha256', 'qa-tok-life-fresh'),
                AuthToken::FIELD_IS_ACTIVE => true,
            ]);

            $lifetimeExpiredId = $lifetimeExpiredToken->getId();
            $lifetimeFreshId = $lifetimeFreshToken->getId();
            $this->assertValidId($lifetimeExpiredId);
            $this->assertValidId($lifetimeFreshId);

            $sql->execute(
                "UPDATE auth_token " .
                "SET created_at = UTC_TIMESTAMP() - INTERVAL 10 HOUR, " .
                "last_access = UTC_TIMESTAMP() - INTERVAL 5 MINUTE " .
                "WHERE id = '{$lifetimeExpiredId}'"
            );
            $sql->execute(
                "UPDATE auth_token " .
                "SET created_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR, " .
                "last_access = UTC_TIMESTAMP() - INTERVAL 5 MINUTE " .
                "WHERE id = '{$lifetimeFreshId}'"
            );

            $factory->create(AuthTokenControl::class)->run();

            $this->assertSame(
                0,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$lifetimeExpiredId}'"),
                'Lifetime-only policy (8h / maxIdle=0) must deactivate old active token (-10h / -5m).'
            );
            $this->assertSame(
                1,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$lifetimeFreshId}'"),
                'Lifetime-only policy (8h / maxIdle=0) must preserve fresh active token (-1h / -5m).'
            );

            // Single-policy (b): authTokenLifetime = 0 (disabled), authTokenMaxIdleTime = 1h.
            // Must expire an idle token (-2h created / -90m lastAccess) while keeping an active
            // token (-2h created / -5m lastAccess) active on both master and hardening.
            $this->setConfigParams([
                'authTokenLifetime' => 0,
                'authTokenMaxIdleTime' => 1,
            ]);
            $this->assertSame(0, $this->getConfig()->get('authTokenLifetime'));
            $this->assertSame(1, $this->getConfig()->get('authTokenMaxIdleTime'));

            $idleExpiredToken = $em->createEntity(AuthToken::ENTITY_TYPE, [
                AuthToken::ATTR_USER_ID => $tokenUser->getId(),
                AuthToken::FIELD_TOKEN => 'qa-tok-idle-exp-' . bin2hex(random_bytes(4)),
                'hash' => hash('sha256', 'qa-tok-idle-exp'),
                AuthToken::FIELD_IS_ACTIVE => true,
            ]);
            $idleActiveToken = $em->createEntity(AuthToken::ENTITY_TYPE, [
                AuthToken::ATTR_USER_ID => $tokenUser->getId(),
                AuthToken::FIELD_TOKEN => 'qa-tok-idle-act-' . bin2hex(random_bytes(4)),
                'hash' => hash('sha256', 'qa-tok-idle-act'),
                AuthToken::FIELD_IS_ACTIVE => true,
            ]);

            $idleExpiredId = $idleExpiredToken->getId();
            $idleActiveId = $idleActiveToken->getId();
            $this->assertValidId($idleExpiredId);
            $this->assertValidId($idleActiveId);

            $sql->execute(
                "UPDATE auth_token " .
                "SET created_at = UTC_TIMESTAMP() - INTERVAL 2 HOUR, " .
                "last_access = UTC_TIMESTAMP() - INTERVAL 90 MINUTE " .
                "WHERE id = '{$idleExpiredId}'"
            );
            $sql->execute(
                "UPDATE auth_token " .
                "SET created_at = UTC_TIMESTAMP() - INTERVAL 2 HOUR, " .
                "last_access = UTC_TIMESTAMP() - INTERVAL 5 MINUTE " .
                "WHERE id = '{$idleActiveId}'"
            );

            $factory->create(AuthTokenControl::class)->run();

            $this->assertSame(
                0,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$idleExpiredId}'"),
                'Idle-only policy (lifetime=0 / maxIdle=1h) must deactivate idle token (-2h / -90m).'
            );
            $this->assertSame(
                1,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$idleActiveId}'"),
                'Idle-only policy (lifetime=0 / maxIdle=1h) must preserve recently active token (-2h / -5m).'
            );
        } finally {
            $this->setConfigParams([
                'authTokenLifetime' => $origLifetime,
                'authTokenMaxIdleTime' => $origMaxIdleTime,
            ]);
        }

        // QueueUtil::updateFailedJobAttempts() healthy retry transition, exhausted control,
        // future execute_time guard, and attempts = 1 -> 0 exhaustion boundary.
        $retryableJob = $em->createEntity(JobEntity::ENTITY_TYPE, [
            Field::NAME => 'QA Retryable Failed Job',
            'job' => 'Dummy',
            JobEntity::FIELD_STATUS => JobStatus::FAILED,
            'attempts' => 2,
            'failedAttempts' => 0,
        ]);

        $exhaustedJob = $em->createEntity(JobEntity::ENTITY_TYPE, [
            Field::NAME => 'QA Exhausted Failed Job',
            'job' => 'Dummy',
            JobEntity::FIELD_STATUS => JobStatus::FAILED,
            'attempts' => 0,
            'failedAttempts' => 2,
        ]);

        $futureFailedJob = $em->createEntity(JobEntity::ENTITY_TYPE, [
            Field::NAME => 'QA Future Failed Job',
            'job' => 'Dummy',
            JobEntity::FIELD_STATUS => JobStatus::FAILED,
            'attempts' => 2,
            'failedAttempts' => 0,
        ]);

        $lastAttemptJob = $em->createEntity(JobEntity::ENTITY_TYPE, [
            Field::NAME => 'QA Last Attempt Failed Job',
            'job' => 'Dummy',
            JobEntity::FIELD_STATUS => JobStatus::FAILED,
            'attempts' => 1,
            'failedAttempts' => 1,
        ]);

        $retryableId = $retryableJob->getId();
        $exhaustedId = $exhaustedJob->getId();
        $futureFailedId = $futureFailedJob->getId();
        $lastAttemptId = $lastAttemptJob->getId();
        $this->assertValidId($retryableId);
        $this->assertValidId($exhaustedId);
        $this->assertValidId($futureFailedId);
        $this->assertValidId($lastAttemptId);

        $sql->execute(
            "UPDATE job SET execute_time = UTC_TIMESTAMP() - INTERVAL 5 MINUTE " .
            "WHERE id IN ('{$retryableId}', '{$exhaustedId}', '{$lastAttemptId}')"
        );
        $sql->execute(
            "UPDATE job SET execute_time = UTC_TIMESTAMP() + INTERVAL 30 MINUTE " .
            "WHERE id = '{$futureFailedId}'"
        );

        $queueUtil = $factory->create(QueueUtil::class);
        $queueUtil->updateFailedJobAttempts();

        $retryableReloaded = $em->getRDBRepositoryByClass(JobEntity::class)->getById($retryableId);
        $this->assertNotNull($retryableReloaded);
        $this->assertSame(JobStatus::PENDING, $retryableReloaded->getStatus());
        $this->assertSame(1, $retryableReloaded->getAttempts());
        $this->assertSame(1, $retryableReloaded->getFailedAttempts());

        $exhaustedReloaded = $em->getRDBRepositoryByClass(JobEntity::class)->getById($exhaustedId);
        $this->assertNotNull($exhaustedReloaded);
        $this->assertSame(JobStatus::FAILED, $exhaustedReloaded->getStatus());
        $this->assertSame(0, $exhaustedReloaded->getAttempts());
        $this->assertSame(2, $exhaustedReloaded->getFailedAttempts());

        $futureFailedReloaded = $em->getRDBRepositoryByClass(JobEntity::class)->getById($futureFailedId);
        $this->assertNotNull($futureFailedReloaded);
        $this->assertSame(
            JobStatus::FAILED,
            $futureFailedReloaded->getStatus(),
            'Failed job with future execute_time must NOT be requeued prematurely.'
        );
        $this->assertSame(2, $futureFailedReloaded->getAttempts());
        $this->assertSame(0, $futureFailedReloaded->getFailedAttempts());

        // Exhaustion boundary: attempts 1 -> 0 requeues once, then failing again stays Failed permanently.
        $lastAttemptAfterFirst = $em->getRDBRepositoryByClass(JobEntity::class)->getById($lastAttemptId);
        $this->assertNotNull($lastAttemptAfterFirst);
        $this->assertSame(JobStatus::PENDING, $lastAttemptAfterFirst->getStatus());
        $this->assertSame(0, $lastAttemptAfterFirst->getAttempts());
        $this->assertSame(2, $lastAttemptAfterFirst->getFailedAttempts());

        $lastAttemptAfterFirst->set(JobEntity::FIELD_STATUS, JobStatus::FAILED);
        $em->saveEntity($lastAttemptAfterFirst);

        $queueUtil->updateFailedJobAttempts();

        $lastAttemptExhausted = $em->getRDBRepositoryByClass(JobEntity::class)->getById($lastAttemptId);
        $this->assertNotNull($lastAttemptExhausted);
        $this->assertSame(
            JobStatus::FAILED,
            $lastAttemptExhausted->getStatus(),
            'Once attempts reaches 0, a subsequent Failed status must remain Failed.'
        );
        $this->assertSame(0, $lastAttemptExhausted->getAttempts());
        $this->assertSame(2, $lastAttemptExhausted->getFailedAttempts());

        // QueueUtil::removePendingJobDuplicates() no-false-positive-deletion invariant:
        // Seeding exactly 1 overdue + 1 future Pending job for a ScheduledJob must delete neither row
        // (multi-overdue duplicate pruning defect BUG-11 is tracked separately in scripts/qa/repros/verify-live-bugs.php).
        $scheduledJob = $em->createEntity(ScheduledJob::ENTITY_TYPE, [
            Field::NAME => 'QA Non-Duplicate Scheduled Dummy',
            ScheduledJob::FIELD_JOB => 'Dummy',
            ScheduledJob::FIELD_STATUS => ScheduledJob::STATUS_ACTIVE,
            ScheduledJob::FIELD_SCHEDULING => '0 0 * * *',
        ]);

        $singleOverdueJob = $em->createEntity(JobEntity::ENTITY_TYPE, [
            Field::NAME => 'QA Single Overdue Scheduled Job',
            JobEntity::ATTR_SCHEDULED_JOB_ID => $scheduledJob->getId(),
            JobEntity::FIELD_STATUS => JobStatus::PENDING,
        ]);

        $futurePendingJob = $em->createEntity(JobEntity::ENTITY_TYPE, [
            Field::NAME => 'QA Future Scheduled Job',
            JobEntity::ATTR_SCHEDULED_JOB_ID => $scheduledJob->getId(),
            JobEntity::FIELD_STATUS => JobStatus::PENDING,
        ]);

        $singleOverdueId = $singleOverdueJob->getId();
        $futurePendingId = $futurePendingJob->getId();
        $this->assertValidId($singleOverdueId);
        $this->assertValidId($futurePendingId);

        $sql->execute(
            "UPDATE job SET execute_time = UTC_TIMESTAMP() - INTERVAL 10 MINUTE WHERE id = '{$singleOverdueId}'"
        );
        $sql->execute(
            "UPDATE job SET execute_time = UTC_TIMESTAMP() + INTERVAL 30 MINUTE WHERE id = '{$futurePendingId}'"
        );

        $queueUtil->removePendingJobDuplicates();

        $this->assertSame(0, $this->fetchDeletedFlag('job', $singleOverdueId));
        $this->assertSame(0, $this->fetchDeletedFlag('job', $futurePendingId));

        $singleOverdueReloaded = $em->getRDBRepositoryByClass(JobEntity::class)->getById($singleOverdueId);
        $futurePendingReloaded = $em->getRDBRepositoryByClass(JobEntity::class)->getById($futurePendingId);
        $this->assertNotNull($singleOverdueReloaded);
        $this->assertNotNull($futurePendingReloaded);
        $this->assertSame(JobStatus::PENDING, $singleOverdueReloaded->getStatus());
        $this->assertSame(JobStatus::PENDING, $futurePendingReloaded->getStatus());

        // JobRunner::run() executes a real Dummy job entity: Pending -> Success + timestamps stamped.
        $dummyJob = $em->createEntity(JobEntity::ENTITY_TYPE, [
            Field::NAME => 'QA Direct Dummy Execution',
            'job' => 'Dummy',
            JobEntity::FIELD_STATUS => JobStatus::PENDING,
        ]);
        $dummyJobId = $dummyJob->getId();
        $this->assertValidId($dummyJobId);

        $this->assertNull($dummyJob->getStartedAt());
        $this->assertNull($dummyJob->get('executedAt'));

        $jobRunner = $factory->create(JobRunner::class);
        $jobRunner->run($dummyJob);

        $dummyReloaded = $em->getRDBRepositoryByClass(JobEntity::class)->getById($dummyJobId);
        $this->assertNotNull($dummyReloaded);
        $this->assertSame(JobStatus::SUCCESS, $dummyReloaded->getStatus());
        $this->assertNotEmpty($dummyReloaded->getStartedAt());
        $this->assertNotEmpty($dummyReloaded->get('executedAt'));

        $dummyRow = $this->fetchRow("SELECT status, started_at, executed_at, deleted FROM job WHERE id = '{$dummyJobId}'");
        $this->assertSame(JobStatus::SUCCESS, $dummyRow['status']);
        $this->assertNotEmpty($dummyRow['started_at']);
        $this->assertNotEmpty($dummyRow['executed_at']);
        $this->assertSame(0, (int) $dummyRow['deleted']);

        // JobRunner::run() failing-job transition: real MassAction\Jobs\Process with nonexistent targetId
        // throws RuntimeException inside runInternal(), transitioning Pending -> Failed without rethrowing.
        $failingJob = $em->createEntity(JobEntity::ENTITY_TYPE, [
            Field::NAME => 'QA Failing MassAction Process Job',
            'className' => MassActionProcessJob::class,
            JobEntity::ATTR_TARGET_ID => 'nonexistent-mass-action-id-qa',
            JobEntity::ATTR_TARGET_TYPE => MassActionEntity::ENTITY_TYPE,
            JobEntity::FIELD_STATUS => JobStatus::PENDING,
        ]);
        $failingJobId = $failingJob->getId();
        $this->assertValidId($failingJobId);

        $jobRunner->run($failingJob);

        $failingReloaded = $em->getRDBRepositoryByClass(JobEntity::class)->getById($failingJobId);
        $this->assertNotNull($failingReloaded);
        $this->assertSame(
            JobStatus::FAILED,
            $failingReloaded->getStatus(),
            'JobRunner::run() must transition a throwing job Pending -> Failed.'
        );
        $this->assertNotEmpty($failingReloaded->getStartedAt());
        $this->assertNull($failingReloaded->get('executedAt'));

        $failingRow = $this->fetchRow("SELECT status, started_at, executed_at, deleted FROM job WHERE id = '{$failingJobId}'");
        $this->assertSame(JobStatus::FAILED, $failingRow['status']);
        $this->assertNotEmpty($failingRow['started_at']);
        $this->assertNull($failingRow['executed_at']);
        $this->assertSame(0, (int) $failingRow['deleted']);

        // JobRunner::runById() guards: missing ID and non-Ready status throw RuntimeException; Ready succeeds.
        $missingJobException = null;

        try {
            $jobRunner->runById('nonexistent-job-id-qa');
        } catch (RuntimeException $e) {
            $missingJobException = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $missingJobException);
        $this->assertStringContainsString('not found', $missingJobException->getMessage());

        $notReadyJob = $em->createEntity(JobEntity::ENTITY_TYPE, [
            Field::NAME => 'QA Non-Ready RunById Guard Job',
            'job' => 'Dummy',
            JobEntity::FIELD_STATUS => JobStatus::PENDING,
        ]);
        $notReadyJobId = $notReadyJob->getId();
        $this->assertValidId($notReadyJobId);

        $notReadyException = null;

        try {
            $jobRunner->runById($notReadyJobId);
        } catch (RuntimeException $e) {
            $notReadyException = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $notReadyException);
        $this->assertStringContainsString('not Ready status', $notReadyException->getMessage());

        $notReadyRow = $this->fetchRow("SELECT status, started_at, executed_at FROM job WHERE id = '{$notReadyJobId}'");
        $this->assertSame(JobStatus::PENDING, $notReadyRow['status']);
        $this->assertNull($notReadyRow['started_at']);
        $this->assertNull($notReadyRow['executed_at']);

        $readyJob = $em->createEntity(JobEntity::ENTITY_TYPE, [
            Field::NAME => 'QA Ready RunById Positive Control',
            'job' => 'Dummy',
            JobEntity::FIELD_STATUS => JobStatus::READY,
        ]);
        $readyJobId = $readyJob->getId();
        $this->assertValidId($readyJobId);

        $jobRunner->runById($readyJobId);

        $readyReloaded = $em->getRDBRepositoryByClass(JobEntity::class)->getById($readyJobId);
        $this->assertNotNull($readyReloaded);
        $this->assertSame(JobStatus::SUCCESS, $readyReloaded->getStatus());
        $this->assertNotEmpty($readyReloaded->getStartedAt());
        $this->assertNotEmpty($readyReloaded->get('executedAt'));
    }

    /**
     * Verifies MassAction scope/record/IDOR ACL enforcement in sync and idle background execution,
     * plus ControlFollowers internal follower pruning (scope-level and entity-level `stream=own`):
     * 1. Sync MassAction (`isIdle=false`) on disabled scope (`Note` update) throws Forbidden (403) and
     *    leaves the Note row untouched; non-admin sync MassDelete (`Account: read=all, delete=no`)
     *    throws Forbidden (403) and keeps `account.deleted = 0` in MariaDB.
     * 2. Active user with `Account: read=all, delete=all` queueing idle MassDelete and running
     *    `MassAction\Jobs\Process::run()` as `system` deletes ONLY the targeted Account (preserving
     *    unrelated Accounts) and marks the MassAction entity `Success`.
     * 3. Active user with `Account: read=own, delete=own` queueing idle MassDelete targeting another
     *    user's Account MUST NOT delete the foreign Account when `Process::run()` executes under
     *    `system` worker context (verifying per-record ACL re-binding in background workers);
     *    cross-user MassAction IDOR on `getStatusData()` and `subscribeToNotificationOnSuccess()`
     *    throws Forbidden (403) leaving `notify_on_finish = 0`, while the owning user's `getStatusData()`
     *    succeeds with `status === 'Success'` and `processedCount === 1`.
     * 4. `ControlFollowers::run()` keeps the authorized internal follower (`stream=all`), prunes the
     *    unauthorized internal follower (`stream=no`), prunes an `Account: read=all, stream=own`
     *    follower from a foreign Account (`COUNT = 0`) while preserving its subscription on an own
     *    Account (`COUNT = 1`), and excludes an inactive internal follower from all active lists.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testBackgroundMassActionAndControlFollowersAclInvariants(): void
    {
        $em = $this->getEntityManager();

        // Part 1a: Sync MassAction on disabled scope (Note update) must throw Forbidden (403) and keep Note intact.
        $parentAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA Note Parent Account',
        ]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($parentAccount)
            ->setType(Note::TYPE_POST)
            ->setPost('Original immutable note body');
        $em->saveEntity($note);
        $noteId = $note->getId();
        $this->assertValidId($noteId);

        $syncMassActionService = $this->getInjectableFactory()->create(MassActionService::class);
        $noteUpdateParams = MassActionServiceParams::create(
            MassActionParams::createWithIds(Note::ENTITY_TYPE, [$noteId])
        )->withIsIdle(false);

        $noteUpdateForbidden = null;

        try {
            $syncMassActionService->process(
                Note::ENTITY_TYPE,
                'update',
                $noteUpdateParams,
                (object) ['post' => 'Tampered note body']
            );
        } catch (Forbidden $e) {
            $noteUpdateForbidden = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $noteUpdateForbidden,
            'Sync mass update on disabled Note scope must throw Forbidden (403).'
        );
        $this->assertSame(403, $noteUpdateForbidden->getCode());

        $noteRow = $this->fetchRow("SELECT post, deleted FROM note WHERE id = '{$noteId}'");
        $this->assertSame('Original immutable note body', $noteRow['post']);
        $this->assertSame(0, (int) $noteRow['deleted']);

        // Part 1b: Non-admin sync MassDelete (`isIdle=false`) with Account read=all, delete=no -> Forbidden (403).
        $this->createUser([
            User::FIELD_USER_NAME => 'qa-mass-del-no-delete',
            'lastName' => 'NoDeleteSync',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        $syncDeniedAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA Sync MassDelete Denied Account',
        ]);
        $syncDeniedAccountId = $syncDeniedAccount->getId();
        $this->assertValidId($syncDeniedAccountId);

        $this->authenticate('qa-mass-del-no-delete');
        $noDeleteMassActionService = $this->getInjectableFactory()->create(MassActionService::class);

        $syncDeleteForbidden = null;

        try {
            $noDeleteMassActionService->process(
                Account::ENTITY_TYPE,
                'delete',
                MassActionServiceParams::create(
                    MassActionParams::createWithIds(Account::ENTITY_TYPE, [$syncDeniedAccountId])
                )->withIsIdle(false),
                (object) []
            );
        } catch (Forbidden $e) {
            $syncDeleteForbidden = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $syncDeleteForbidden,
            'Non-admin sync MassDelete with Account delete=no must throw Forbidden (403).'
        );
        $this->assertSame(403, $syncDeleteForbidden->getCode());
        $this->assertSame(
            0,
            $this->fetchDeletedFlag('account', $syncDeniedAccountId),
            'Account must remain deleted = 0 in MariaDB after rejected sync MassDelete.'
        );

        $this->authenticate(null);
        $em = $this->getEntityManager();

        // Part 2: Active user (Account read=all, delete=all) queueing idle MassDelete -> deletes ONLY target.
        $allDeleteUser = $this->createUser([
            User::FIELD_USER_NAME => 'qa-mass-del-all',
            'lastName' => 'AllDeleter',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $targetAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA MassDelete Target Account',
            'assignedUserId' => $allDeleteUser->getId(),
        ]);
        $unrelatedAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA MassDelete Unrelated Account',
            'assignedUserId' => $allDeleteUser->getId(),
        ]);

        $targetAccountId = $targetAccount->getId();
        $unrelatedAccountId = $unrelatedAccount->getId();

        $this->authenticate('qa-mass-del-all');
        $this->assertSame($allDeleteUser->getId(), $this->getContainer()->getByClass(User::class)->getId());

        $userMassActionService = $this->getInjectableFactory()->create(MassActionService::class);
        $allDeleteResult = $userMassActionService->process(
            Account::ENTITY_TYPE,
            'delete',
            MassActionServiceParams::create(
                MassActionParams::createWithIds(Account::ENTITY_TYPE, [$targetAccountId])
            )->withIsIdle(true),
            (object) []
        );

        $this->assertFalse($allDeleteResult->hasResult());
        $allDeleteMassActionId = $allDeleteResult->getId();
        $this->assertNotNull($allDeleteMassActionId);
        $this->assertValidId($allDeleteMassActionId);

        // Execute real queued MassAction Job row via JobRunner as `system` background worker.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $this->assertSame('system', $this->getContainer()->getByClass(User::class)->getId());

        $allDeleteJob = $em->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'className' => MassActionProcessJob::class,
                'targetId' => $allDeleteMassActionId,
                'targetType' => MassActionEntity::ENTITY_TYPE,
                'status' => JobStatus::PENDING,
            ])
            ->findOne();
        $this->assertInstanceOf(
            JobEntity::class,
            $allDeleteJob,
            'MassAction\Service::schedule() must persist a Pending Job row for idle MassDelete.'
        );
        $this->assertNull(
            $allDeleteJob->getData()->{MassActionProcessJob::PARAM_USER_SCOPES} ?? null,
            'Non-OAuth user idle MassDelete Job.data PARAM_USER_SCOPES must be null.'
        );

        $this->getInjectableFactory()->create(JobRunner::class)->runThrowingException($allDeleteJob);

        $reloadedAllDeleteJob = $em->getRDBRepositoryByClass(JobEntity::class)->getById($allDeleteJob->getId());
        $this->assertInstanceOf(JobEntity::class, $reloadedAllDeleteJob);
        $this->assertSame(JobStatus::SUCCESS, $reloadedAllDeleteJob->getStatus());

        $this->assertSame(1, $this->fetchDeletedFlag('account', $targetAccountId));
        $this->assertNull($em->getRDBRepositoryByClass(Account::class)->getById($targetAccountId));
        $this->assertSame(0, $this->fetchDeletedFlag('account', $unrelatedAccountId));
        $this->assertNotNull($em->getRDBRepositoryByClass(Account::class)->getById($unrelatedAccountId));

        $allDeleteMassAction = $em->getRDBRepositoryByClass(MassActionEntity::class)->getById($allDeleteMassActionId);
        $this->assertNotNull($allDeleteMassAction);
        $this->assertSame(MassActionEntity::STATUS_SUCCESS, $allDeleteMassAction->getStatus());
        $this->assertSame(1, $allDeleteMassAction->getProcessedCount());

        // Part 3: Active user (Account read=own, delete=own) queueing idle MassDelete targeting another user's Account,
        //         plus cross-user MassAction IDOR checks against `$allDeleteMassActionId`.
        $ownDeleteUser = $this->createUser([
            User::FIELD_USER_NAME => 'qa-mass-del-own',
            'lastName' => 'OwnDeleter',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $foreignAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA Foreign Owner Account',
            'assignedUserId' => $allDeleteUser->getId(),
        ]);
        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA Own Owner Account',
            'assignedUserId' => $ownDeleteUser->getId(),
        ]);

        $foreignAccountId = $foreignAccount->getId();
        $ownAccountId = $ownAccount->getId();

        $this->authenticate('qa-mass-del-own');
        $this->assertSame($ownDeleteUser->getId(), $this->getContainer()->getByClass(User::class)->getId());

        $ownMassActionService = $this->getInjectableFactory()->create(MassActionService::class);

        // Cross-user MassAction IDOR: non-owner calling getStatusData() and subscribeToNotificationOnSuccess() -> 403.
        $idorStatusForbidden = null;

        try {
            $ownMassActionService->getStatusData($allDeleteMassActionId);
        } catch (Forbidden $e) {
            $idorStatusForbidden = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $idorStatusForbidden,
            'Cross-user MassAction::getStatusData() must throw Forbidden (403).'
        );
        $this->assertSame(403, $idorStatusForbidden->getCode());

        $idorNotifyForbidden = null;

        try {
            $ownMassActionService->subscribeToNotificationOnSuccess($allDeleteMassActionId);
        } catch (Forbidden $e) {
            $idorNotifyForbidden = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $idorNotifyForbidden,
            'Cross-user MassAction::subscribeToNotificationOnSuccess() must throw Forbidden (403).'
        );
        $this->assertSame(403, $idorNotifyForbidden->getCode());
        $this->assertSame(
            0,
            $this->queryScalarInt("SELECT notify_on_finish FROM mass_action WHERE id = '{$allDeleteMassActionId}'"),
            'Rejected cross-user subscribeToNotificationOnSuccess() must keep notify_on_finish = 0 in MariaDB.'
        );

        $ownDeleteResult = $ownMassActionService->process(
            Account::ENTITY_TYPE,
            'delete',
            MassActionServiceParams::create(
                MassActionParams::createWithIds(Account::ENTITY_TYPE, [$foreignAccountId, $ownAccountId])
            )->withIsIdle(true),
            (object) []
        );

        $this->assertFalse($ownDeleteResult->hasResult());
        $ownDeleteMassActionId = $ownDeleteResult->getId();
        $this->assertNotNull($ownDeleteMassActionId);

        // Positive notification subscription control: owner (`qa-mass-del-own`) subscribes to finish notification.
        $ownMassActionService->subscribeToNotificationOnSuccess($ownDeleteMassActionId);
        $this->assertSame(
            1,
            $this->queryScalarInt("SELECT notify_on_finish FROM mass_action WHERE id = '{$ownDeleteMassActionId}'"),
            'Owner subscribeToNotificationOnSuccess() must persist notify_on_finish = 1 in MariaDB.'
        );

        // Positive MassAction ownership control: creating user (`qa-mass-del-all`) CAN read its own status data.
        $this->authenticate('qa-mass-del-all');
        $ownerMassActionService = $this->getInjectableFactory()->create(MassActionService::class);
        $ownerStatusData = $ownerMassActionService->getStatusData($allDeleteMassActionId);
        $this->assertSame(MassActionEntity::STATUS_SUCCESS, $ownerStatusData->status);
        $this->assertSame(1, $ownerStatusData->processedCount);

        // Execute real queued MassAction Job via JobRunner as `system`: must enforce `ownDeleteUser` per-record ACL
        // and emit a finish Notification for the subscribing owner.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $this->assertSame('system', $this->getContainer()->getByClass(User::class)->getId());

        $ownNotifBefore = $em->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $ownDeleteUser->getId(),
                'type' => Notification::TYPE_MESSAGE,
            ])
            ->count();

        $ownDeleteJob = $em->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'className' => MassActionProcessJob::class,
                'targetId' => $ownDeleteMassActionId,
                'targetType' => MassActionEntity::ENTITY_TYPE,
                'status' => JobStatus::PENDING,
            ])
            ->findOne();
        $this->assertInstanceOf(
            JobEntity::class,
            $ownDeleteJob,
            'MassAction\Service::schedule() must persist a Pending Job row for own-scoped idle MassDelete.'
        );

        $this->getInjectableFactory()->create(JobRunner::class)->runThrowingException($ownDeleteJob);

        $reloadedOwnDeleteJob = $em->getRDBRepositoryByClass(JobEntity::class)->getById($ownDeleteJob->getId());
        $this->assertInstanceOf(JobEntity::class, $reloadedOwnDeleteJob);
        $this->assertSame(JobStatus::SUCCESS, $reloadedOwnDeleteJob->getStatus());

        $this->assertSame(
            0,
            $this->fetchDeletedFlag('account', $foreignAccountId),
            'Background MassDelete must NOT delete a foreign Account outside own ACL.'
        );
        $this->assertNotNull($em->getRDBRepositoryByClass(Account::class)->getById($foreignAccountId));
        $this->assertSame(
            1,
            $this->fetchDeletedFlag('account', $ownAccountId),
            'Background MassDelete must still delete the user\'s own permitted Account.'
        );

        $ownDeleteMassAction = $em->getRDBRepositoryByClass(MassActionEntity::class)->getById($ownDeleteMassActionId);
        $this->assertNotNull($ownDeleteMassAction);
        $this->assertSame(MassActionEntity::STATUS_SUCCESS, $ownDeleteMassAction->getStatus());
        $this->assertSame(1, $ownDeleteMassAction->getProcessedCount());

        $ownNotifAfter = $em->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $ownDeleteUser->getId(),
                'type' => Notification::TYPE_MESSAGE,
            ])
            ->count();
        $this->assertSame(
            $ownNotifBefore + 1,
            $ownNotifAfter,
            'Completed MassAction with notifyOnFinish=true must persist a TYPE_MESSAGE Notification for the owner.'
        );

        // Part 3b: OAuth PARAM_USER_SCOPES persistence + enforcement & failure lifecycle in MassAction\Jobs\Process:
        //   (a) Positive control: user with scopes=[Account] persists userScopes=[Account] in Job.data and succeeds via JobRunner.
        //   (b) Negative/failure lifecycle: Job.data with PARAM_USER_SCOPES=[Task] (excluding Account) and notifyOnFinish=true
        //       MUST fail via JobRunner (RuntimeException, Job=FAILED, MassAction=STATUS_FAILED, 0 Accounts deleted, 0 notifications).
        $scopedAllowedAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA Scoped MassDelete Allowed Account',
        ]);
        $scopedProtectedAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA Scoped MassDelete Protected Account',
        ]);
        $scopedAllowedAccountId = $scopedAllowedAccount->getId();
        $scopedProtectedAccountId = $scopedProtectedAccount->getId();

        $this->authenticate('qa-mass-del-all');
        $this->getContainer()->getByClass(User::class)->setScopes([Account::ENTITY_TYPE]);
        $scopedMassActionService = $this->getInjectableFactory()->create(MassActionService::class);
        $scopedAllowedResult = $scopedMassActionService->process(
            Account::ENTITY_TYPE,
            'delete',
            MassActionServiceParams::create(
                MassActionParams::createWithIds(Account::ENTITY_TYPE, [$scopedAllowedAccountId])
            )->withIsIdle(true),
            (object) []
        );
        $scopedAllowedMaId = $scopedAllowedResult->getId();
        $this->assertIsString($scopedAllowedMaId);

        $scopedFailResult = $scopedMassActionService->process(
            Account::ENTITY_TYPE,
            'delete',
            MassActionServiceParams::create(
                MassActionParams::createWithIds(Account::ENTITY_TYPE, [$scopedProtectedAccountId])
            )->withIsIdle(true),
            (object) []
        );
        $scopedFailMaId = $scopedFailResult->getId();
        $this->assertIsString($scopedFailMaId);
        $scopedMassActionService->subscribeToNotificationOnSuccess($scopedFailMaId);

        $this->authenticate(null);
        $em = $this->getEntityManager();

        $scopedAllowedJob = $em->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'className' => MassActionProcessJob::class,
                'targetId' => $scopedAllowedMaId,
                'targetType' => MassActionEntity::ENTITY_TYPE,
                'status' => JobStatus::PENDING,
            ])
            ->findOne();
        $this->assertInstanceOf(JobEntity::class, $scopedAllowedJob);
        $this->assertSame(
            [Account::ENTITY_TYPE],
            $scopedAllowedJob->getData()->{MassActionProcessJob::PARAM_USER_SCOPES} ?? null,
            'MassAction\Service::schedule() must persist userScopes=[Account] into Job.data.'
        );
        $this->getInjectableFactory()->create(JobRunner::class)->runThrowingException($scopedAllowedJob);
        $reloadedScopedAllowedJob = $em->getRDBRepositoryByClass(JobEntity::class)->getById($scopedAllowedJob->getId());
        $this->assertInstanceOf(JobEntity::class, $reloadedScopedAllowedJob);
        $this->assertSame(JobStatus::SUCCESS, $reloadedScopedAllowedJob->getStatus());
        $this->assertSame(1, $this->fetchDeletedFlag('account', $scopedAllowedAccountId));

        $scopedFailJob = $em->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'className' => MassActionProcessJob::class,
                'targetId' => $scopedFailMaId,
                'targetType' => MassActionEntity::ENTITY_TYPE,
                'status' => JobStatus::PENDING,
            ])
            ->findOne();
        $this->assertInstanceOf(JobEntity::class, $scopedFailJob);
        $scopedFailJob->set('data', (object) [MassActionProcessJob::PARAM_USER_SCOPES => [Task::ENTITY_TYPE]]);
        $em->saveEntity($scopedFailJob);

        // Reset container AclManager before executing the narrowed-scope Job (matches an isolated cron worker
        // and avoids 10.1.4 HEAD AclManager::$tableHashMap keying solely on userId across different scopes).
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $scopedFailJob = $em->getRDBRepositoryByClass(JobEntity::class)->getById($scopedFailJob->getId());
        $this->assertInstanceOf(JobEntity::class, $scopedFailJob);

        $allUserNotifBeforeFail = $em->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $allDeleteUser->getId(),
                'type' => Notification::TYPE_MESSAGE,
            ])
            ->count();

        $scopedFailException = null;
        try {
            $this->getInjectableFactory()->create(JobRunner::class)->runThrowingException($scopedFailJob);
        } catch (RuntimeException $e) {
            $scopedFailException = $e;
        }
        $this->assertInstanceOf(
            RuntimeException::class,
            $scopedFailException,
            'JobRunner executing MassAction with narrowed PARAM_USER_SCOPES=[Task] on Account must throw RuntimeException.'
        );
        $scopedFailErrMsg = $scopedFailException->getMessage();
        $this->assertStringContainsString('Mass action job error:', $scopedFailErrMsg);
        $this->assertDoesNotMatchRegularExpression(
            '/(?:TypeError|ArgumentCountError|Undefined|Call to|SQLSTATE|PDOException|Fatal|ParseError|must be of type|Too few arguments|Cannot access|Cannot instantiate|Class .* not found|Division by zero)/i',
            $scopedFailErrMsg,
            'Narrowed-scope MassAction failure must be a genuine ACL/scope denial, not a PHP/DB crash: ' . $scopedFailErrMsg
        );
        $this->assertMatchesRegularExpression(
            '/\b(no\s+(?:delete\s+)?access|forbidden|not\s+allowed|access\s+denied|scope)\b/i',
            $scopedFailErrMsg,
            'Narrowed-scope MassAction failure must report ACL/scope denial, got: ' . $scopedFailErrMsg
        );

        $reloadedScopedFailJob = $em->getRDBRepositoryByClass(JobEntity::class)->getById($scopedFailJob->getId());
        $this->assertInstanceOf(JobEntity::class, $reloadedScopedFailJob);
        $this->assertSame(JobStatus::FAILED, $reloadedScopedFailJob->getStatus());

        $reloadedScopedFailMa = $em->getRDBRepositoryByClass(MassActionEntity::class)->getById($scopedFailMaId);
        $this->assertInstanceOf(MassActionEntity::class, $reloadedScopedFailMa);
        $this->assertSame(MassActionEntity::STATUS_FAILED, $reloadedScopedFailMa->getStatus());
        $this->assertSame(
            0,
            $this->fetchDeletedFlag('account', $scopedProtectedAccountId),
            'Failed narrowed-scope MassDelete must NOT delete the protected Account.'
        );
        $this->assertSame(
            $allUserNotifBeforeFail,
            $em->getRDBRepositoryByClass(Notification::class)
                ->where([
                    'userId' => $allDeleteUser->getId(),
                    'type' => Notification::TYPE_MESSAGE,
                ])
                ->count(),
            'Failed MassAction must create 0 finish notifications even when notifyOnFinish=true.'
        );

        // Part 4: ControlFollowers on Account with authorized (stream=all), unauthorized (stream=no),
        //         entity-level `stream=own` (subscribed to both own and foreign Accounts), and inactive users.
        $streamAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA ControlFollowers Target Account',
        ]);
        $streamAccountId = $streamAccount->getId();
        $this->assertValidId($streamAccountId);

        $authorizedFollower = $this->createUser([
            User::FIELD_USER_NAME => 'qa-follower-allowed',
            'lastName' => 'AllowedFollower',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $unauthorizedFollower = $this->createUser([
            User::FIELD_USER_NAME => 'qa-follower-denied',
            'lastName' => 'DeniedFollower',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $inactiveFollower = $this->createUser([
            User::FIELD_USER_NAME => 'qa-follower-inactive',
            'lastName' => 'InactiveFollower',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $ownStreamFollower = $this->createUser([
            User::FIELD_USER_NAME => 'qa-follower-own',
            'lastName' => 'OwnStreamFollower',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $authorizedId = $authorizedFollower->getId();
        $unauthorizedId = $unauthorizedFollower->getId();
        $inactiveId = $inactiveFollower->getId();
        $ownStreamFollowerId = $ownStreamFollower->getId();
        $this->assertValidId($authorizedId);
        $this->assertValidId($unauthorizedId);
        $this->assertValidId($inactiveId);
        $this->assertValidId($ownStreamFollowerId);

        $ownStreamAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA ControlFollowers Own Account',
            'assignedUserId' => $ownStreamFollowerId,
        ]);
        $ownStreamAccountId = $ownStreamAccount->getId();
        $this->assertValidId($ownStreamAccountId);

        $streamService = $this->getInjectableFactory()->create(StreamService::class);

        $this->assertTrue($streamService->followEntity($streamAccount, $authorizedId));
        $this->assertFalse(
            $streamService->followEntity($streamAccount, $unauthorizedId, false),
            'ACL-checked followEntity must reject an internal user with Account stream=no.'
        );
        // Simulate a pre-existing stale subscription whose user later lost Account stream access.
        $this->assertTrue($streamService->followEntity($streamAccount, $unauthorizedId, true));
        // Subscribe while active, then deactivate the internal user.
        $this->assertTrue($streamService->followEntity($streamAccount, $inactiveId));
        // Entity-level stream=own follower subscribed (skipAcl=true) to BOTH own and foreign Accounts.
        $this->assertTrue($streamService->followEntity($ownStreamAccount, $ownStreamFollowerId, true));
        $this->assertTrue($streamService->followEntity($streamAccount, $ownStreamFollowerId, true));

        $inactiveFollower->set(User::ATTR_IS_ACTIVE, false);
        $em->saveEntity($inactiveFollower);

        // Non-vacuous pre-conditions BEFORE ControlFollowers::run():
        // verify inactive user is deactivated in DB and all individual stream_subscription rows
        // (including inactive and own-scoped-on-foreign rows) are present in MariaDB.
        $this->assertSame(
            0,
            $this->queryScalarInt("SELECT is_active FROM `user` WHERE id = '{$inactiveId}'"),
            'Inactive follower must be persisted with is_active = 0 before ControlFollowers::run().'
        );
        $this->assertSame(4, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription WHERE entity_type = 'Account' AND entity_id = '{$streamAccountId}'"
        ));
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM stream_subscription " .
                "WHERE entity_type = 'Account' AND entity_id = '{$streamAccountId}' AND user_id = '{$authorizedId}'"
            ),
            'Pre-condition: authorized follower stream_subscription row must exist before ControlFollowers::run().'
        );
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM stream_subscription " .
                "WHERE entity_type = 'Account' AND entity_id = '{$streamAccountId}' AND user_id = '{$unauthorizedId}'"
            ),
            'Pre-condition: unauthorized follower stream_subscription row must exist before ControlFollowers::run().'
        );
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM stream_subscription " .
                "WHERE entity_type = 'Account' AND entity_id = '{$streamAccountId}' AND user_id = '{$inactiveId}'"
            ),
            'Pre-condition: inactive user stream_subscription row must exist in MariaDB before ControlFollowers::run().'
        );
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM stream_subscription " .
                "WHERE entity_type = 'Account' AND entity_id = '{$streamAccountId}' AND user_id = '{$ownStreamFollowerId}'"
            ),
            'Pre-condition: stream=own follower subscription on foreign Account must exist before ControlFollowers::run().'
        );
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM stream_subscription " .
                "WHERE entity_type = 'Account' AND entity_id = '{$ownStreamAccountId}' AND user_id = '{$ownStreamFollowerId}'"
            ),
            'Pre-condition: stream=own follower subscription on own Account must exist before ControlFollowers::run().'
        );
        $this->assertTrue(
            $streamService->checkIsFollowed($streamAccount, $inactiveId),
            'Pre-condition: Stream\\Service::checkIsFollowed() must see inactive user subscription row before ControlFollowers::run().'
        );

        // Trigger Stream\HookProcessor::afterSaveStreamNotNew2() via real ACL-affecting Account updates
        // (`assignedUserId` on `$streamAccount`, `teamsIds` on `$ownStreamAccount`) and execute the real
        // persisted QueueName::Q1 ControlFollowers Job rows through JobRunner.
        $controlTriggerTeam = $em->createEntity(Team::ENTITY_TYPE, [
            Field::NAME => 'QA ControlFollowers Hook Trigger Team',
        ]);

        $streamAccount->set('assignedUserId', $authorizedId);
        $em->saveEntity($streamAccount);

        $ownStreamAccount->set('teamsIds', [$controlTriggerTeam->getId()]);
        $em->saveEntity($ownStreamAccount);

        $findQueuedControlFollowersJob = static function (string $targetEntityId) use ($em): ?JobEntity {
            $pendingJobs = $em->getRDBRepositoryByClass(JobEntity::class)
                ->where([
                    'className' => ControlFollowers::class,
                    'queue' => QueueName::Q1,
                    'status' => JobStatus::PENDING,
                ])
                ->order('number', 'DESC')
                ->find();

            foreach ($pendingJobs as $job) {
                $data = $job->getData();
                if (
                    ($data->entityType ?? null) === Account::ENTITY_TYPE
                    && ($data->entityId ?? null) === $targetEntityId
                ) {
                    return $job;
                }
            }

            return null;
        };

        $streamAccountControlJob = $findQueuedControlFollowersJob($streamAccountId);
        $this->assertInstanceOf(
            JobEntity::class,
            $streamAccountControlJob,
            'Updating Account.assignedUserId must trigger Stream\\HookProcessor to enqueue a Pending Q1 ControlFollowers Job.'
        );
        $ownStreamAccountControlJob = $findQueuedControlFollowersJob($ownStreamAccountId);
        $this->assertInstanceOf(
            JobEntity::class,
            $ownStreamAccountControlJob,
            'Updating Account.teamsIds must trigger Stream\\HookProcessor to enqueue a Pending Q1 ControlFollowers Job.'
        );

        $jobRunner = $this->getInjectableFactory()->create(JobRunner::class);
        $jobRunner->runThrowingException($streamAccountControlJob);
        $jobRunner->runThrowingException($ownStreamAccountControlJob);

        $reloadedStreamControlJob = $em->getRDBRepositoryByClass(JobEntity::class)->getById($streamAccountControlJob->getId());
        $this->assertInstanceOf(JobEntity::class, $reloadedStreamControlJob);
        $this->assertSame(JobStatus::SUCCESS, $reloadedStreamControlJob->getStatus());

        $reloadedOwnControlJob = $em->getRDBRepositoryByClass(JobEntity::class)->getById($ownStreamAccountControlJob->getId());
        $this->assertInstanceOf(JobEntity::class, $reloadedOwnControlJob);
        $this->assertSame(JobStatus::SUCCESS, $reloadedOwnControlJob->getStatus());

        // Authorized internal follower remains subscribed; unauthorized (stream=no) and foreign (stream=own) are unfollowed.
        $this->assertTrue($streamService->checkIsFollowed($streamAccount, $authorizedId));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription " .
            "WHERE entity_type = 'Account' AND entity_id = '{$streamAccountId}' AND user_id = '{$authorizedId}'"
        ));

        $this->assertFalse($streamService->checkIsFollowed($streamAccount, $unauthorizedId));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription " .
            "WHERE entity_type = 'Account' AND entity_id = '{$streamAccountId}' AND user_id = '{$unauthorizedId}'"
        ));

        $this->assertFalse($streamService->checkIsFollowed($streamAccount, $ownStreamFollowerId));
        $this->assertSame(
            0,
            $this->queryCount(
                "SELECT COUNT(*) FROM stream_subscription " .
                "WHERE entity_type = 'Account' AND entity_id = '{$streamAccountId}' AND user_id = '{$ownStreamFollowerId}'"
            ),
            'ControlFollowers::run() must prune stream=own follower subscription from foreign Account.'
        );

        $this->assertTrue($streamService->checkIsFollowed($ownStreamAccount, $ownStreamFollowerId));
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM stream_subscription " .
                "WHERE entity_type = 'Account' AND entity_id = '{$ownStreamAccountId}' AND user_id = '{$ownStreamFollowerId}'"
            ),
            'ControlFollowers::run() must preserve stream=own follower subscription on own Account.'
        );
        $this->assertSame([$ownStreamFollowerId], $streamService->getEntityFollowerIdList($ownStreamAccount));

        // Note: on 10.1.4 HEAD, Stream\Service::getEntityFollowerIdList() filters `isActive = true` before
        // ControlFollowers::run() checks `!$user->isActive()`, so the inactive user is excluded from every
        // active follower/subscriber query and rejected by followEntity(..., false) both before and after fix.
        $this->assertSame([$authorizedId], $streamService->getEntityFollowerIdList($streamAccount));
        $this->assertSame([$authorizedId], $streamService->getEntityFollowers($streamAccount)['idList']);
        $this->assertSame(
            [$authorizedId],
            $this->extractCollectionIds($streamService->getSubscriberList(Account::ENTITY_TYPE, $streamAccountId))
        );
        $this->assertFalse(
            $streamService->followEntity($streamAccount, $inactiveId, false),
            'Inactive internal user must not be permitted to follow an entity.'
        );
    }

    /**
     * Soft-delete and restore of a richly connected Contact graph in MariaDB:
     * - Account A + Team T1 + Contact C (linked to A, T1, primary+secondary EmailAddress & PhoneNumber)
     *   + Opportunity O (linked to A & C) + Case K (linked to A & C).
     * - Soft-delete C via Record\Service::delete() -> C hidden from non-admin read() (NotFound) and
     *   find() for all users while A, O, K, T1 stay active (deleted=0) and raw join tables stay intact.
     * - Non-admin restoreDeleted() throws Forbidden (403) and leaves contact.deleted = 1.
     * - Admin restoreDeleted() restores C cleanly with identical scalar fields, primary/secondary
     *   EmailAddress & PhoneNumber, and all join tables reconnected with zero duplicate rows.
     * - Second restoreDeleted() on the already-active Contact throws Conflict (409).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSoftDeleteAndRestorePreservesScalarAndManyToManyRelations(): void
    {
        $em = $this->getEntityManager();
        $sc = $this->getContainer()->getByClass(ServiceContainer::class);

        $accountService = $sc->getByClass(Account::class);
        $contactService = $sc->getByClass(Contact::class);
        $oppService = $sc->getByClass(Opportunity::class);
        $caseService = $sc->getByClass(CaseObj::class);

        $this->createUser([
            User::FIELD_USER_NAME => 'qa-contact-restore-non-admin',
            'lastName' => 'RegularViewer',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                CaseObj::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);

        $team1 = $em->createEntity(Team::ENTITY_TYPE, [
            Field::NAME => 'QA Restore Graph Team',
        ]);
        $team1Id = $team1->getId();

        $account = $accountService->create((object) [
            Field::NAME => 'QA Restore Graph Corp',
            'type' => Account::TYPE_CUSTOMER,
        ], CreateParams::create())->getEntity();
        $accountId = $account->getId();

        $primaryEmail = 'clara.primary@example.test';
        $secondaryEmail = 'clara.secondary@example.test';
        $primaryPhone = '+15552001001';
        $secondaryPhone = '+15552001002';

        $contact = $contactService->create((object) [
            'firstName' => 'Clara',
            'lastName' => 'Restorable',
            'title' => 'Chief Architect',
            Contact::ATTR_ACCOUNT_ID => $accountId,
            'accountsIds' => [$accountId],
            'teamsIds' => [$team1Id],
            Field::EMAIL_ADDRESS => $primaryEmail,
            'emailAddressData' => [
                (object) [
                    'emailAddress' => $primaryEmail,
                    'primary' => true,
                    'optOut' => false,
                    'invalid' => false,
                ],
                (object) [
                    'emailAddress' => $secondaryEmail,
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ],
            Field::PHONE_NUMBER => $primaryPhone,
            'phoneNumberData' => [
                (object) [
                    'phoneNumber' => $primaryPhone,
                    'type' => 'Mobile',
                    'primary' => true,
                    'optOut' => false,
                    'invalid' => false,
                ],
                (object) [
                    'phoneNumber' => $secondaryPhone,
                    'type' => 'Office',
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ],
        ], CreateParams::create())->getEntity();
        $contactId = $contact->getId();

        $opp = $oppService->create((object) [
            Field::NAME => 'QA Restore Graph Deal',
            'accountId' => $accountId,
            'contactId' => $contactId,
            'amount' => 75000.0,
            'amountCurrency' => 'USD',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
        ], CreateParams::create())->getEntity();
        $oppId = $opp->getId();

        $caseObj = $caseService->create((object) [
            Field::NAME => 'QA Restore Graph Case',
            'accountId' => $accountId,
            'contactId' => $contactId,
        ], CreateParams::create())->getEntity();
        $caseId = $caseObj->getId();

        $this->assertValidId($accountId);
        $this->assertValidId($team1Id);
        $this->assertValidId($contactId);
        $this->assertValidId($oppId);
        $this->assertValidId($caseId);

        // Pre-delete raw MariaDB baseline across all 6 tables.
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $contactId));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '{$accountId}' AND contact_id = '{$contactId}' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_team WHERE entity_type = 'Contact' AND entity_id = '{$contactId}' AND team_id = '{$team1Id}' AND deleted = 0"
        ));
        $this->assertSame(2, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '{$contactId}' AND deleted = 0"
        ));
        $this->assertSame(2, $this->queryCount(
            "SELECT COUNT(*) FROM entity_phone_number WHERE entity_type = 'Contact' AND entity_id = '{$contactId}' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM contact_opportunity WHERE contact_id = '{$contactId}' AND opportunity_id = '{$oppId}' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM case_contact WHERE case_id = '{$caseId}' AND contact_id = '{$contactId}' AND deleted = 0"
        ));

        // Step 1: Soft-delete Contact C via Record\Service::delete().
        $contactService->delete($contactId, DeleteParams::create());

        // Inspect raw MariaDB tables: Contact soft-deleted; connected entities untouched.
        $this->assertSame(1, $this->fetchDeletedFlag('contact', $contactId));
        $this->assertSame(0, $this->fetchDeletedFlag('account', $accountId));
        $this->assertSame(0, $this->fetchDeletedFlag('opportunity', $oppId));
        $this->assertSame(0, $this->fetchDeletedFlag('`case`', $caseId));
        $this->assertSame(0, $this->fetchDeletedFlag('team', $team1Id));

        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '{$accountId}' AND contact_id = '{$contactId}'"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_team WHERE entity_type = 'Contact' AND entity_id = '{$contactId}' AND team_id = '{$team1Id}'"
        ));
        $this->assertSame(2, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '{$contactId}'"
        ));
        $this->assertSame(2, $this->queryCount(
            "SELECT COUNT(*) FROM entity_phone_number WHERE entity_type = 'Contact' AND entity_id = '{$contactId}'"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM contact_opportunity WHERE contact_id = '{$contactId}' AND opportunity_id = '{$oppId}'"
        ));

        // Active ORM lookup & Admin find() must hide the soft-deleted Contact.
        $this->assertNull($em->getRDBRepositoryByClass(Contact::class)->getById($contactId));
        $this->assertNotContains(
            $contactId,
            $this->extractCollectionIds($contactService->find(SearchParams::create())->getCollection())
        );

        // Non-admin (even with Contact create=yes, read/edit/delete=all) read() throws NotFound (404),
        // find() hides Contact, and restoreDeleted() throws Forbidden (403, 'Only admin can restore.').
        $this->authenticate('qa-contact-restore-non-admin');
        $nonAdminContactService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Contact::class);

        $readNotFound = null;

        try {
            $nonAdminContactService->read($contactId, ReadParams::create());
        } catch (NotFound $e) {
            $readNotFound = $e;
        }

        $this->assertInstanceOf(
            NotFound::class,
            $readNotFound,
            'Non-admin Record\\Service::read() on soft-deleted Contact must throw NotFound (404).'
        );
        $this->assertSame(404, $readNotFound->getCode());
        $this->assertNotContains(
            $contactId,
            $this->extractCollectionIds($nonAdminContactService->find(SearchParams::create())->getCollection())
        );

        $restoreForbidden = null;

        try {
            $nonAdminContactService->restoreDeleted($contactId);
        } catch (Forbidden $e) {
            $restoreForbidden = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $restoreForbidden,
            'Non-admin restoreDeleted() with full Contact CRUD+delete rights must still throw Forbidden (403).'
        );
        $this->assertSame(403, $restoreForbidden->getCode());
        $this->assertSame('Only admin can restore.', $restoreForbidden->getMessage());
        $this->assertSame(1, $this->fetchDeletedFlag('contact', $contactId));

        // Step 2: Restore Contact C via Admin Record\Service::restoreDeleted().
        $this->authenticate(null);
        $adminSc = $this->getContainer()->getByClass(ServiceContainer::class);
        $adminContactService = $adminSc->getByClass(Contact::class);
        $adminOppService = $adminSc->getByClass(Opportunity::class);
        $adminCaseService = $adminSc->getByClass(CaseObj::class);

        // Negative guard: admin restoreDeleted() on nonexistent Contact ID must throw NotFound (404).
        $missingContactRestoreNotFound = null;

        try {
            $adminContactService->restoreDeleted('nonexistent-contact-id-qa');
        } catch (NotFound $e) {
            $missingContactRestoreNotFound = $e;
        }

        $this->assertInstanceOf(
            NotFound::class,
            $missingContactRestoreNotFound,
            'Calling restoreDeleted() on a nonexistent Contact ID must throw NotFound (404).'
        );
        $this->assertSame(404, $missingContactRestoreNotFound->getCode());

        $adminContactService->restoreDeleted($contactId);

        $this->assertSame(0, $this->fetchDeletedFlag('contact', $contactId));

        $restoredContact = $adminContactService->read($contactId, ReadParams::create())->getEntity();
        $this->assertFalse((bool) $restoredContact->get(Attribute::DELETED));
        $this->assertSame('Clara', $restoredContact->get('firstName'));
        $this->assertSame('Restorable', $restoredContact->get('lastName'));
        $this->assertSame($accountId, $restoredContact->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame('QA Restore Graph Corp', $restoredContact->get('accountName'));
        $this->assertSame([$accountId], $restoredContact->get('accountsIds'));
        $this->assertSame([$team1Id], $restoredContact->get('teamsIds'));
        $this->assertSame($primaryEmail, $restoredContact->get(Field::EMAIL_ADDRESS));
        $this->assertSame($primaryPhone, $restoredContact->get(Field::PHONE_NUMBER));

        /** @var array<int, stdClass> $restoredEmailData */
        $restoredEmailData = $restoredContact->get('emailAddressData');
        $this->assertCount(2, $restoredEmailData);
        $this->assertEqualsCanonicalizing(
            [$primaryEmail, $secondaryEmail],
            array_map(static fn (stdClass $row): string => (string) $row->emailAddress, $restoredEmailData)
        );

        /** @var array<int, stdClass> $restoredPhoneData */
        $restoredPhoneData = $restoredContact->get('phoneNumberData');
        $this->assertCount(2, $restoredPhoneData);
        $this->assertEqualsCanonicalizing(
            [$primaryPhone, $secondaryPhone],
            array_map(static fn (stdClass $row): string => (string) $row->phoneNumber, $restoredPhoneData)
        );

        $this->assertContains(
            $contactId,
            $this->extractCollectionIds($adminContactService->find(SearchParams::create())->getCollection())
        );

        // Connected Opportunity & Case cleanly resolve the restored Contact.
        $restoredOpp = $adminOppService->read($oppId, ReadParams::create())->getEntity();
        $this->assertSame($contactId, $restoredOpp->get('contactId'));
        $this->assertSame('Clara Restorable', $restoredOpp->get('contactName'));
        $this->assertSame([$contactId], $restoredOpp->get('contactsIds'));

        $restoredCase = $adminCaseService->read($caseId, ReadParams::create())->getEntity();
        $this->assertSame($contactId, $restoredCase->get('contactId'));
        $this->assertSame('Clara Restorable', $restoredCase->get('contactName'));
        $this->assertSame([$contactId], $restoredCase->get('contactsIds'));

        // Raw MariaDB join tables must have exact counts with ZERO duplicate rows.
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '{$accountId}' AND contact_id = '{$contactId}'"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '{$accountId}' AND contact_id = '{$contactId}' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_team WHERE entity_type = 'Contact' AND entity_id = '{$contactId}'"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_team WHERE entity_type = 'Contact' AND entity_id = '{$contactId}' AND team_id = '{$team1Id}' AND deleted = 0"
        ));
        $this->assertSame(2, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '{$contactId}'"
        ));
        $this->assertSame(2, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '{$contactId}' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '{$contactId}' AND `primary` = 1 AND deleted = 0"
        ));
        $this->assertSame(2, $this->queryCount(
            "SELECT COUNT(*) FROM entity_phone_number WHERE entity_type = 'Contact' AND entity_id = '{$contactId}'"
        ));
        $this->assertSame(2, $this->queryCount(
            "SELECT COUNT(*) FROM entity_phone_number WHERE entity_type = 'Contact' AND entity_id = '{$contactId}' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_phone_number WHERE entity_type = 'Contact' AND entity_id = '{$contactId}' AND `primary` = 1 AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM contact_opportunity WHERE contact_id = '{$contactId}' AND opportunity_id = '{$oppId}'"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM contact_opportunity WHERE contact_id = '{$contactId}' AND opportunity_id = '{$oppId}' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM case_contact WHERE case_id = '{$caseId}' AND contact_id = '{$contactId}' AND deleted = 0"
        ));

        // Double-restore on an already-active Contact must throw Conflict (409).
        $conflictCaught = false;

        try {
            $adminContactService->restoreDeleted($contactId);
        } catch (Conflict $e) {
            $conflictCaught = $e->getCode() === 409;
        }

        $this->assertTrue($conflictCaught, 'Calling restoreDeleted() a second time on an active Contact must throw Conflict (409).');
    }

    /**
     * Soft-delete and restore of Account (with Opportunity, Case, and Team) and User (with Team,
     * Role, deleteId reset, and Preferences row):
     * 1. Soft-delete Account -> Account hidden while Opportunity, Case, Team survive intact; non-admin
     *    restoreDeleted() throws Forbidden (403) and leaves account.deleted = 1.
     * 2. Admin restoreDeleted() on Account -> Opportunity.accountId/accountName, Case.accountId/accountName,
     *    and Account.teamsIds resolve cleanly with zero duplicate entity_team rows; double-restore throws Conflict.
     * 3. Soft-delete and restore User -> enforces non-admin Forbidden (403) and nonexistent-ID NotFound
     *    (404), preserves userName, firstName, lastName, teamsIds, rolesIds, resets delete_id to '0',
     *    keeps the MariaDB preferences row and payload intact with zero duplicate team_user/role_user
     *    rows, enforces Conflict (409) on double-restore, and enforces User\DeletedRestorer
     *    username-collision Conflict (409, 'userNameExists').
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSoftDeleteAndRestoreAccountWithChildrenAndUserPreferencesIntegrity(): void
    {
        $em = $this->getEntityManager();
        $sc = $this->getContainer()->getByClass(ServiceContainer::class);

        $accountService = $sc->getByClass(Account::class);
        $oppService = $sc->getByClass(Opportunity::class);
        $caseService = $sc->getByClass(CaseObj::class);

        $this->createUser([
            User::FIELD_USER_NAME => 'qa-account-restore-non-admin',
            'lastName' => 'NonAdminAccountUser',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                CaseObj::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);

        // Part 1: Account + Team + Opportunity + Case soft-delete and restore.
        $accountTeam = $em->createEntity(Team::ENTITY_TYPE, [
            Field::NAME => 'QA Account Restore Team',
        ]);
        $accountTeamId = $accountTeam->getId();

        $account = $accountService->create((object) [
            Field::NAME => 'QA Parent Restore Holdings',
            'type' => Account::TYPE_PARTNER,
            'teamsIds' => [$accountTeamId],
        ], CreateParams::create())->getEntity();
        $accountId = $account->getId();

        $opp = $oppService->create((object) [
            Field::NAME => 'QA Child Restore Opportunity',
            'accountId' => $accountId,
            'amount' => 30000.0,
            'amountCurrency' => 'USD',
            'stage' => 'Qualification',
            'closeDate' => '2026-11-30',
        ], CreateParams::create())->getEntity();
        $oppId = $opp->getId();

        $caseObj = $caseService->create((object) [
            Field::NAME => 'QA Child Restore Case',
            'accountId' => $accountId,
        ], CreateParams::create())->getEntity();
        $caseId = $caseObj->getId();

        $this->assertValidId($accountId);
        $this->assertValidId($accountTeamId);
        $this->assertValidId($oppId);
        $this->assertValidId($caseId);

        $accountService->delete($accountId, DeleteParams::create());

        $this->assertSame(1, $this->fetchDeletedFlag('account', $accountId));
        $this->assertSame(0, $this->fetchDeletedFlag('opportunity', $oppId));
        $this->assertSame(0, $this->fetchDeletedFlag('`case`', $caseId));
        $this->assertSame(0, $this->fetchDeletedFlag('team', $accountTeamId));
        $this->assertNull($em->getRDBRepositoryByClass(Account::class)->getById($accountId));
        $this->assertNotContains(
            $accountId,
            $this->extractCollectionIds($accountService->find(SearchParams::create())->getCollection())
        );

        // Children survive intact while parent Account is soft-deleted.
        $oppDuringDelete = $oppService->read($oppId, ReadParams::create())->getEntity();
        $this->assertNull($oppDuringDelete->get('accountName'));
        $caseDuringDelete = $caseService->read($caseId, ReadParams::create())->getEntity();
        $this->assertNull($caseDuringDelete->get('accountName'));

        // Non-admin (even with Account create=yes, read/edit/delete=all) restoreDeleted() on soft-deleted Account
        // must throw Forbidden (403, 'Only admin can restore.') and keep deleted=1.
        $this->authenticate('qa-account-restore-non-admin');
        $nonAdminAccountService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Account::class);

        $acctReadNotFound = null;

        try {
            $nonAdminAccountService->read($accountId, ReadParams::create());
        } catch (NotFound $e) {
            $acctReadNotFound = $e;
        }

        $this->assertInstanceOf(
            NotFound::class,
            $acctReadNotFound,
            'Non-admin read() on soft-deleted Account must throw NotFound (404).'
        );
        $this->assertSame(404, $acctReadNotFound->getCode());

        $acctRestoreForbidden = null;

        try {
            $nonAdminAccountService->restoreDeleted($accountId);
        } catch (Forbidden $e) {
            $acctRestoreForbidden = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $acctRestoreForbidden,
            'Non-admin restoreDeleted() with full Account CRUD+delete rights must still throw Forbidden (403).'
        );
        $this->assertSame(403, $acctRestoreForbidden->getCode());
        $this->assertSame('Only admin can restore.', $acctRestoreForbidden->getMessage());
        $this->assertSame(1, $this->fetchDeletedFlag('account', $accountId));

        // Admin restoreDeleted() reconnects Account, Opportunity, Case, and Team without duplicate join rows.
        $this->authenticate(null);
        $adminSc = $this->getContainer()->getByClass(ServiceContainer::class);
        $adminAccountService = $adminSc->getByClass(Account::class);
        $adminOppService = $adminSc->getByClass(Opportunity::class);
        $adminCaseService = $adminSc->getByClass(CaseObj::class);
        $adminUserService = $adminSc->getByClass(User::class);

        $adminAccountService->restoreDeleted($accountId);

        $this->assertSame(0, $this->fetchDeletedFlag('account', $accountId));

        $restoredAccount = $adminAccountService->read($accountId, ReadParams::create())->getEntity();
        $this->assertFalse((bool) $restoredAccount->get(Attribute::DELETED));
        $this->assertSame('QA Parent Restore Holdings', $restoredAccount->get(Field::NAME));
        $this->assertSame([$accountTeamId], $restoredAccount->get('teamsIds'));

        $restoredOpp = $adminOppService->read($oppId, ReadParams::create())->getEntity();
        $this->assertSame($accountId, $restoredOpp->get('accountId'));
        $this->assertSame('QA Parent Restore Holdings', $restoredOpp->get('accountName'));

        $restoredCase = $adminCaseService->read($caseId, ReadParams::create())->getEntity();
        $this->assertSame($accountId, $restoredCase->get('accountId'));
        $this->assertSame('QA Parent Restore Holdings', $restoredCase->get('accountName'));

        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_team WHERE entity_type = 'Account' AND entity_id = '{$accountId}'"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_team WHERE entity_type = 'Account' AND entity_id = '{$accountId}' AND team_id = '{$accountTeamId}' AND deleted = 0"
        ));

        $acctDoubleRestoreConflict = false;

        try {
            $adminAccountService->restoreDeleted($accountId);
        } catch (Conflict $e) {
            $acctDoubleRestoreConflict = $e->getCode() === 409;
        }

        $this->assertTrue($acctDoubleRestoreConflict, 'Double-restore on active Account must throw Conflict (409).');

        // Part 2: User + Team + Role + Preferences soft-delete and restore integrity.
        $userTeam = $em->createEntity(Team::ENTITY_TYPE, [
            Field::NAME => 'QA User Restore Team',
        ]);
        $userRole = $em->createEntity(Role::ENTITY_TYPE, [
            Field::NAME => 'QA User Restore Role',
            Role::FIELD_DATA => (object) [
                Account::ENTITY_TYPE => (object) [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
            ],
        ]);
        $userTeamId = $userTeam->getId();
        $userRoleId = $userRole->getId();

        $targetUser = $this->createUser([
            User::FIELD_USER_NAME => 'qa-restorable-user',
            'firstName' => 'Victor',
            'lastName' => 'Restored',
            'defaultTeamId' => $userTeamId,
            'teamsIds' => [$userTeamId],
            'rolesIds' => [$userRoleId],
        ]);
        $targetUserId = $targetUser->getId();

        $this->assertValidId($userTeamId);
        $this->assertValidId($userRoleId);
        $this->assertValidId($targetUserId);

        /** @var ?Preferences $preferences */
        $preferences = $em->getEntityById(Preferences::ENTITY_TYPE, $targetUserId);
        $this->assertNotNull($preferences);
        $preferences->set('timeZone', 'America/New_York');
        $preferences->set('dateFormat', 'DD.MM.YYYY');
        $preferences->set('signature', 'Victor Restored Signature');
        $em->saveEntity($preferences);

        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM preferences WHERE id = '{$targetUserId}'"
        ));

        // Soft-delete User via Record\Service::delete() as system admin.
        $adminUserService->delete($targetUserId, DeleteParams::create());

        $deletedUserRow = $this->fetchRow("SELECT deleted, delete_id FROM `user` WHERE id = '{$targetUserId}'");
        $this->assertSame(1, (int) $deletedUserRow['deleted']);
        $this->assertNotSame('0', (string) $deletedUserRow['delete_id']);
        $this->assertNull($em->getRDBRepositoryByClass(User::class)->getById($targetUserId));
        $this->assertSame(
            1,
            $this->queryCount("SELECT COUNT(*) FROM preferences WHERE id = '{$targetUserId}'"),
            'Soft-deleting a User must keep the Preferences row intact for restore.'
        );

        // Negative User restore guard 1: non-admin restoreDeleted() on soft-deleted User -> Forbidden (403).
        $this->authenticate('qa-account-restore-non-admin');
        $nonAdminUserService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(User::class);

        $nonAdminUserRestoreForbidden = null;

        try {
            $nonAdminUserService->restoreDeleted($targetUserId);
        } catch (Forbidden $e) {
            $nonAdminUserRestoreForbidden = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $nonAdminUserRestoreForbidden,
            'Non-admin restoreDeleted() on a soft-deleted User must throw Forbidden (403).'
        );
        $this->assertSame(403, $nonAdminUserRestoreForbidden->getCode());
        $this->assertSame('Only admin can restore.', $nonAdminUserRestoreForbidden->getMessage());
        $this->assertSame(
            1,
            $this->fetchDeletedFlag('`user`', $targetUserId),
            'Soft-deleted User must remain deleted = 1 after rejected non-admin restore.'
        );

        // Re-authenticate as system admin for remaining User restore assertions.
        $this->authenticate(null);
        $adminUserService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(User::class);

        // Negative User restore guard 2: restoreDeleted() on nonexistent User ID -> NotFound (404).
        $nonexistentUserRestoreNotFound = false;

        try {
            $adminUserService->restoreDeleted('nonexistent-user-id-qa');
        } catch (NotFound $e) {
            $nonexistentUserRestoreNotFound = $e->getCode() === 404;
        }

        $this->assertTrue(
            $nonexistentUserRestoreNotFound,
            'Calling restoreDeleted() on a nonexistent User ID must throw NotFound (404).'
        );

        // Restore User via Admin Record\Service::restoreDeleted().
        $adminUserService->restoreDeleted($targetUserId);

        $restoredUserRow = $this->fetchRow("SELECT deleted, delete_id FROM `user` WHERE id = '{$targetUserId}'");
        $this->assertSame(0, (int) $restoredUserRow['deleted']);
        $this->assertSame('0', (string) $restoredUserRow['delete_id']);

        $restoredUser = $adminUserService->read($targetUserId, ReadParams::create())->getEntity();
        $this->assertFalse((bool) $restoredUser->get(Attribute::DELETED));
        $this->assertSame('qa-restorable-user', $restoredUser->getUserName());
        $this->assertSame('Victor', $restoredUser->get('firstName'));
        $this->assertSame('Restored', $restoredUser->get('lastName'));
        $this->assertSame([$userTeamId], $restoredUser->get('teamsIds'));
        $this->assertSame([$userRoleId], $restoredUser->get('rolesIds'));

        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM team_user WHERE user_id = '{$targetUserId}' AND team_id = '{$userTeamId}'"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM team_user WHERE user_id = '{$targetUserId}' AND team_id = '{$userTeamId}' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM role_user WHERE user_id = '{$targetUserId}' AND role_id = '{$userRoleId}'"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM role_user WHERE user_id = '{$targetUserId}' AND role_id = '{$userRoleId}' AND deleted = 0"
        ));

        // Verify Preferences row and persisted JSON payload in MariaDB survived soft-delete + restore.
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM preferences WHERE id = '{$targetUserId}'"
        ));
        $prefsRow = $this->fetchRow("SELECT data FROM preferences WHERE id = '{$targetUserId}'");
        $prefsData = json_decode((string) $prefsRow['data'], true);
        $this->assertIsArray($prefsData);
        $this->assertSame('America/New_York', $prefsData['timeZone'] ?? null);
        $this->assertSame('DD.MM.YYYY', $prefsData['dateFormat'] ?? null);
        $this->assertSame('Victor Restored Signature', $prefsData['signature'] ?? null);

        /** @var ?Preferences $reloadedPreferences */
        $reloadedPreferences = $em->getEntityById(Preferences::ENTITY_TYPE, $targetUserId);
        $this->assertNotNull($reloadedPreferences);
        $this->assertSame('America/New_York', $reloadedPreferences->getTimeZone());

        // Double-restore on already-active User must throw Conflict (409).
        $userDoubleRestoreConflict = false;

        try {
            $adminUserService->restoreDeleted($targetUserId);
        } catch (Conflict $e) {
            $userDoubleRestoreConflict = $e->getCode() === 409;
        }

        $this->assertTrue($userDoubleRestoreConflict, 'Double-restore on active User must throw Conflict (409).');

        // Negative User restore guard 3 (User\DeletedRestorer): username collision -> Conflict (409, 'userNameExists').
        $collisionOrigUser = $this->createUser([
            User::FIELD_USER_NAME => 'qa-restore-collision-user',
            'lastName' => 'CollisionOriginal',
        ]);
        $collisionOrigId = $collisionOrigUser->getId();
        $this->assertValidId($collisionOrigId);

        $adminUserService->delete($collisionOrigId, DeleteParams::create());
        $this->assertSame(1, $this->fetchDeletedFlag('`user`', $collisionOrigId));

        $collisionActiveUser = $this->createUser([
            User::FIELD_USER_NAME => 'qa-restore-collision-user',
            'lastName' => 'CollisionReplacement',
        ]);
        $collisionActiveId = $collisionActiveUser->getId();
        $this->assertValidId($collisionActiveId);

        $userNameCollisionException = null;

        try {
            $adminUserService->restoreDeleted($collisionOrigId);
        } catch (Conflict $e) {
            $userNameCollisionException = $e;
        }

        $this->assertInstanceOf(
            Conflict::class,
            $userNameCollisionException,
            'User\\DeletedRestorer must throw Conflict when an active user already holds the same userName.'
        );
        $this->assertSame(409, $userNameCollisionException->getCode());
        $this->assertSame('userNameExists', $userNameCollisionException->getMessage());
        $this->assertSame(
            1,
            $this->fetchDeletedFlag('`user`', $collisionOrigId),
            'Colliding soft-deleted User must remain deleted = 1 after Conflict.'
        );
        $this->assertSame(
            0,
            $this->fetchDeletedFlag('`user`', $collisionActiveId),
            'Active replacement User must remain untouched (deleted = 0) after restore Conflict.'
        );
    }

    /**
     * Real-MariaDB regression test for QueueUtil safety guards, QueueUtil::markJobsFailed(),
     * and AuthTokenControl per-Portal overrides / isolation / disabled-policy no-op:
     * 1. QueueUtil::removePendingJobDuplicates() preserves:
     *    (a) 2 overdue Pending jobs with non-null targetId,
     *    (b) 2 overdue Pending jobs for a preparable ScheduledJob (CheckEmailAccounts),
     *    (c) 1 overdue Pending job each across 2 distinct ScheduledJob IDs.
     * 2. QueueUtil::markJobsFailed() transitions a stale Ready job (started_at older than
     *    jobPeriodForReadyNotStarted) Ready -> Failed (attempts = 0) and writes a
     *    ScheduledJobLogRecord, while preserving a fresh Ready job.
     * 3. AuthTokenControl enforces per-Portal authTokenLifetime/authTokenMaxIdleTime overrides
     *    and $ignorePortalIds isolation (global 1h policy deactivates internal + 1h-portal
     *    tokens while keeping 24h-portal tokens active), plus global (0, 0) disabled no-op.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testQueueUtilDuplicateGuardsMarkJobsFailedAndAuthTokenControlPortalPolicies(): void
    {
        $em = $this->getEntityManager();
        $sql = $em->getSqlExecutor();
        $factory = $this->getInjectableFactory();
        $queueUtil = $factory->create(QueueUtil::class);

        // 1. QueueUtil::removePendingJobDuplicates() safety guards (using PHP UTC timestamps).
        $overdueTs = gmdate('Y-m-d H:i:s', time() - 600);

        $targetedSchedJob = $em->createEntity(ScheduledJob::ENTITY_TYPE, [
            Field::NAME => 'QA Targeted Overdue SchedJob',
            ScheduledJob::FIELD_JOB => 'Dummy',
            ScheduledJob::FIELD_STATUS => ScheduledJob::STATUS_ACTIVE,
            ScheduledJob::FIELD_SCHEDULING => '0 0 * * *',
        ]);
        $preparableSchedJob = $em->createEntity(ScheduledJob::ENTITY_TYPE, [
            Field::NAME => 'QA Preparable CheckEmailAccounts SchedJob',
            ScheduledJob::FIELD_JOB => 'CheckEmailAccounts',
            ScheduledJob::FIELD_STATUS => ScheduledJob::STATUS_ACTIVE,
            ScheduledJob::FIELD_SCHEDULING => '*/1 * * * *',
        ]);
        $distinctSchedJobA = $em->createEntity(ScheduledJob::ENTITY_TYPE, [
            Field::NAME => 'QA Distinct SchedJob A',
            ScheduledJob::FIELD_JOB => 'Dummy',
            ScheduledJob::FIELD_STATUS => ScheduledJob::STATUS_ACTIVE,
            ScheduledJob::FIELD_SCHEDULING => '0 0 * * *',
        ]);
        $distinctSchedJobB = $em->createEntity(ScheduledJob::ENTITY_TYPE, [
            Field::NAME => 'QA Distinct SchedJob B',
            ScheduledJob::FIELD_JOB => 'Dummy',
            ScheduledJob::FIELD_STATUS => ScheduledJob::STATUS_ACTIVE,
            ScheduledJob::FIELD_SCHEDULING => '0 0 * * *',
        ]);
        $duplicateSchedJob = $em->createEntity(ScheduledJob::ENTITY_TYPE, [
            Field::NAME => 'QA Duplicate Overdue SchedJob',
            ScheduledJob::FIELD_JOB => 'Dummy',
            ScheduledJob::FIELD_STATUS => ScheduledJob::STATUS_ACTIVE,
            ScheduledJob::FIELD_SCHEDULING => '0 0 * * *',
        ]);

        $guardedJobIds = [];
        $seedPending = function (
            string $name,
            string $schedId,
            ?string $targetId = null,
            ?string $targetType = null,
            bool $guarded = true,
        ) use (
            $em,
            $sql,
            $overdueTs,
            &$guardedJobIds,
        ): string {
            $attrs = [
                Field::NAME => $name,
                JobEntity::ATTR_SCHEDULED_JOB_ID => $schedId,
                JobEntity::FIELD_STATUS => JobStatus::PENDING,
            ];
            if ($targetId !== null) {
                $attrs['targetId'] = $targetId;
                $attrs['targetType'] = $targetType;
            }
            $job = $em->createEntity(JobEntity::ENTITY_TYPE, $attrs);
            $jobId = $job->getId();
            $this->assertValidId($jobId);
            $sql->execute("UPDATE job SET execute_time = '{$overdueTs}' WHERE id = '{$jobId}'");
            if ($guarded) {
                $guardedJobIds[] = $jobId;
            }

            return $jobId;
        };

        // (a) 2 overdue jobs with non-null targetId
        $seedPending('QA Targeted Overdue 1', $targetedSchedJob->getId(), 'qa-target-1', Account::ENTITY_TYPE);
        $seedPending('QA Targeted Overdue 2', $targetedSchedJob->getId(), 'qa-target-1', Account::ENTITY_TYPE);
        // (b) 2 overdue jobs on a preparable ScheduledJob (CheckEmailAccounts)
        $seedPending('QA Preparable Overdue 1', $preparableSchedJob->getId());
        $seedPending('QA Preparable Overdue 2', $preparableSchedJob->getId());
        // (c) 1 overdue job each on 2 distinct ScheduledJob IDs
        $seedPending('QA Distinct Overdue A', $distinctSchedJobA->getId());
        $seedPending('QA Distinct Overdue B', $distinctSchedJobB->getId());
        // (d) Non-vacuous positive control: 2 genuine duplicate overdue Pending jobs (targetId=null, non-preparable)
        $dupJobId1 = $seedPending('QA Genuine Duplicate 1', $duplicateSchedJob->getId(), null, null, false);
        $dupJobId2 = $seedPending('QA Genuine Duplicate 2', $duplicateSchedJob->getId(), null, null, false);

        $queueUtil->removePendingJobDuplicates();

        foreach ($guardedJobIds as $jobId) {
            $this->assertSame(0, $this->fetchDeletedFlag('job', $jobId), "Guarded job {$jobId} must not be deleted.");
            $reloaded = $em->getRDBRepositoryByClass(JobEntity::class)->getById($jobId);
            $this->assertNotNull($reloaded);
            $this->assertSame(JobStatus::PENDING, $reloaded->getStatus());
        }

        // Verify removePendingJobDuplicates() actually DELETEd duplicate row(s) from `job` (not a no-op
        // or accidental status transition), staying compatible with both 10.1.4 (BUG-11 deletes 2)
        // and hardened builds (deletes 1, keeps 1 active Pending row).
        $dupTotalRows = $this->queryScalarInt(
            "SELECT COUNT(*) FROM job WHERE id IN ('{$dupJobId1}', '{$dupJobId2}')"
        );
        $dupActivePendingRows = $this->queryScalarInt(
            "SELECT COUNT(*) FROM job WHERE id IN ('{$dupJobId1}', '{$dupJobId2}') AND deleted = 0 AND status = 'Pending'"
        );
        $dupRemovedRows = 2 - $dupTotalRows;
        $this->assertGreaterThanOrEqual(
            1,
            $dupRemovedRows,
            'removePendingJobDuplicates() must physically delete at least 1 genuine duplicate overdue Pending job row.'
        );
        $this->assertSame(
            $dupTotalRows,
            $dupActivePendingRows,
            'Every surviving duplicate job row must remain active (deleted = 0) and Pending.'
        );
        $this->assertLessThanOrEqual(
            1,
            $dupActivePendingRows,
            'removePendingJobDuplicates() must leave at most 1 active Pending duplicate job.'
        );

        // 2. QueueUtil::markJobsFailed() ALL 4 recovery routines + exact ScheduledJobLogRecord persistence:
        //    (a) markJobsFailedReadyNotStarted (stale Ready -> Failed; fresh Ready preserved)
        //    (b) markJobsFailedByNotExistingProcesses (stale Running dead PID -> Failed; null PID preserved; live PID preserved on POSIX)
        //    (c) markJobsFailedByPeriod(false) (Running null PID older than jobPeriod -> Failed)
        //    (d) markJobsFailedByPeriod(true) (Running active PID older than jobPeriodForActiveProcess -> Failed)
        $readyPeriodSec = (int) ($this->getConfig()->get('jobPeriodForReadyNotStarted') ?? 1800);
        if ($readyPeriodSec < 60) {
            $readyPeriodSec = 1800;
        }
        $notExistingPeriodSec = (int) ($this->getConfig()->get('jobPeriodForNotExistingProcess') ?? 1800);
        if ($notExistingPeriodSec < 60) {
            $notExistingPeriodSec = 1800;
        }
        $jobPeriodSec = (int) ($this->getConfig()->get('jobPeriod') ?? 7800);
        if ($jobPeriodSec < 60) {
            $jobPeriodSec = 7800;
        }
        $activeProcessPeriodSec = (int) ($this->getConfig()->get('jobPeriodForActiveProcess') ?? 36000);
        if ($activeProcessPeriodSec <= $jobPeriodSec + 1200) {
            $activeProcessPeriodSec = $jobPeriodSec + 3600;
        }

        $staleReadyTs = gmdate('Y-m-d H:i:s', time() - $readyPeriodSec - 600);
        $staleNotExistTs = gmdate('Y-m-d H:i:s', time() - $notExistingPeriodSec - 600);
        $staleJobPeriodTs = gmdate('Y-m-d H:i:s', time() - $jobPeriodSec - 600);
        $staleActivePeriodTs = gmdate('Y-m-d H:i:s', time() - $activeProcessPeriodSec - 600);
        $freshTs = gmdate('Y-m-d H:i:s', time() - 30);

        $markFailSchedJob = $em->createEntity(ScheduledJob::ENTITY_TYPE, [
            Field::NAME => 'QA Stale Recovery SchedJob',
            ScheduledJob::FIELD_JOB => 'Dummy',
            ScheduledJob::FIELD_STATUS => ScheduledJob::STATUS_ACTIVE,
            ScheduledJob::FIELD_SCHEDULING => '0 0 * * *',
        ]);
        $markFailSchedId = $markFailSchedJob->getId();

        $createTrackedJob = function (string $name, string $status, ?int $pid, string $startedAt, string $executeTime) use (
            $em,
            $sql,
            $markFailSchedId,
        ): string {
            $attrs = [
                Field::NAME => $name,
                JobEntity::ATTR_SCHEDULED_JOB_ID => $markFailSchedId,
                JobEntity::FIELD_STATUS => $status,
                'attempts' => 3,
            ];
            if ($pid !== null) {
                $attrs['pid'] = $pid;
            }
            $job = $em->createEntity(JobEntity::ENTITY_TYPE, $attrs);
            $jobId = $job->getId();
            $this->assertValidId($jobId);
            $pidSql = $pid === null ? 'NULL' : (string) $pid;
            $sql->execute(
                "UPDATE job SET pid = {$pidSql}, started_at = '{$startedAt}', execute_time = '{$executeTime}' WHERE id = '{$jobId}'"
            );

            return $jobId;
        };

        $staleReadyId = $createTrackedJob('QA Stale Ready Job', JobStatus::READY, null, $staleReadyTs, $staleReadyTs);
        $freshReadyId = $createTrackedJob('QA Fresh Ready Job', JobStatus::READY, null, $freshTs, $freshTs);
        $deadPid = $this->allocateDeadPid();
        $this->assertFalse(
            System::isProcessActive($deadPid),
            "Allocated dead PID {$deadPid} must not be reported active before markJobsFailed()."
        );
        $deadPidRunningId = $createTrackedJob('QA Dead PID Running Job', JobStatus::RUNNING, $deadPid, $staleNotExistTs, $freshTs);
        $nullPidRecentExecId = $createTrackedJob('QA Null PID Recent Exec Running Job', JobStatus::RUNNING, null, $staleNotExistTs, $freshTs);
        $nullPidJobPeriodId = $createTrackedJob('QA Null PID JobPeriod Running Job', JobStatus::RUNNING, null, $freshTs, $staleJobPeriodTs);
        $currentPid = System::getPid() ?? 1;
        $activePeriodRunningId = $createTrackedJob('QA Active Period Exceeded Running Job', JobStatus::RUNNING, $currentPid, $freshTs, $staleActivePeriodTs);
        $livePosixRunningId = null;
        if (System::isPosixSupported()) {
            $this->assertTrue(
                System::isProcessActive($currentPid),
                "Current POSIX process PID {$currentPid} must be reported active."
            );
            $livePosixRunningId = $createTrackedJob('QA Live POSIX PID Running Job', JobStatus::RUNNING, $currentPid, $staleNotExistTs, $freshTs);
        } else {
            $this->assertFalse(System::isPosixSupported());
            $this->assertFalse(
                System::isProcessActive($currentPid),
                'On non-POSIX platforms (e.g., Windows without ext-posix), System::isProcessActive() must return false so dead-PID detection remains deterministic.'
            );
        }

        $queueUtil->markJobsFailed();

        foreach ([
            $staleReadyId => 'stale Ready (markJobsFailedReadyNotStarted)',
            $deadPidRunningId => 'dead-PID Running (markJobsFailedByNotExistingProcesses)',
            $nullPidJobPeriodId => 'null-PID stale executeTime Running (markJobsFailedByPeriod(false))',
            $activePeriodRunningId => 'active-period exceeded Running (markJobsFailedByPeriod(true))',
        ] as $expectedFailedId => $label) {
            $reloadedFailed = $em->getRDBRepositoryByClass(JobEntity::class)->getById($expectedFailedId);
            $this->assertNotNull($reloadedFailed);
            $this->assertSame(
                JobStatus::FAILED,
                $reloadedFailed->getStatus(),
                "QueueUtil::markJobsFailed() must transition {$label} to Failed."
            );
            $this->assertSame(0, $reloadedFailed->getAttempts(), "Failed {$label} must have attempts = 0.");
        }

        $reloadedFresh = $em->getRDBRepositoryByClass(JobEntity::class)->getById($freshReadyId);
        $this->assertNotNull($reloadedFresh);
        $this->assertSame(JobStatus::READY, $reloadedFresh->getStatus(), 'QueueUtil::markJobsFailed() must preserve fresh Ready job.');
        $this->assertSame(3, $reloadedFresh->getAttempts());

        $reloadedNullPidRecent = $em->getRDBRepositoryByClass(JobEntity::class)->getById($nullPidRecentExecId);
        $this->assertNotNull($reloadedNullPidRecent);
        $this->assertSame(
            JobStatus::RUNNING,
            $reloadedNullPidRecent->getStatus(),
            'Running job with null PID and fresh executeTime must not be failed by markJobsFailedByNotExistingProcesses().'
        );
        $this->assertSame(3, $reloadedNullPidRecent->getAttempts());

        if ($livePosixRunningId !== null) {
            $reloadedLivePosix = $em->getRDBRepositoryByClass(JobEntity::class)->getById($livePosixRunningId);
            $this->assertNotNull($reloadedLivePosix);
            $this->assertSame(
                JobStatus::RUNNING,
                $reloadedLivePosix->getStatus(),
                'Running job with active POSIX PID and fresh executeTime must stay Running.'
            );
            $this->assertSame(3, $reloadedLivePosix->getAttempts());
        }

        $logCount = $em->getRDBRepositoryByClass(ScheduledJobLogRecord::class)
            ->where([
                'scheduledJobId' => $markFailSchedId,
                'status' => JobStatus::FAILED,
            ])
            ->count();
        $this->assertSame(
            4,
            $logCount,
            'QueueUtil::markJobsFailed() must write exactly 4 Failed ScheduledJobLogRecord rows (one per failed job, zero for preserved jobs).'
        );

        // 2b. Unconfounded Windows-compatible verification of markJobsFailedByPeriod(true) (jobPeriodForActiveProcess):
        //     Configure jobPeriod (72000s) >> jobPeriodForActiveProcess (3600s) so markJobsFailedByPeriod(false)
        //     CANNOT match a job with execute_time = now - 5400s (fresh started_at excludes markJobsFailedByNotExistingProcesses),
        //     proving markJobsFailedByPeriod(true) independently fails the 5400s job while preserving the 1800s negative control.
        $config = $this->getConfig();
        /** @var ConfigWriter $configWriter */
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $hadJobPeriod = $config->has('jobPeriod');
        $prevJobPeriod = $config->get('jobPeriod');
        $hadActivePeriod = $config->has('jobPeriodForActiveProcess');
        $prevActivePeriod = $config->get('jobPeriodForActiveProcess');
        try {
            $configWriter->set('jobPeriod', 72000);
            $configWriter->set('jobPeriodForActiveProcess', 3600);
            $configWriter->save();
            $config->update();

            $activeOnlyFailTs = gmdate('Y-m-d H:i:s', time() - 5400);
            $activeOnlyKeepTs = gmdate('Y-m-d H:i:s', time() - 1800);
            $activeOnlyFreshStartTs = gmdate('Y-m-d H:i:s', time() - 30);

            $activeOnlyFailId = $createTrackedJob(
                'QA ActivePeriodOnly Exceeded Running Job',
                JobStatus::RUNNING,
                $currentPid,
                $activeOnlyFreshStartTs,
                $activeOnlyFailTs,
            );
            $activeOnlyKeepId = $createTrackedJob(
                'QA ActivePeriodOnly Within Threshold Running Job',
                JobStatus::RUNNING,
                $currentPid,
                $activeOnlyFreshStartTs,
                $activeOnlyKeepTs,
            );

            $this->getInjectableFactory()->create(QueueUtil::class)->markJobsFailed();

            $reloadedActiveFail = $em->getRDBRepositoryByClass(JobEntity::class)->getById($activeOnlyFailId);
            $this->assertNotNull($reloadedActiveFail);
            $this->assertSame(
                JobStatus::FAILED,
                $reloadedActiveFail->getStatus(),
                'markJobsFailedByPeriod(true) must fail Running job between jobPeriodForActiveProcess (3600s) and jobPeriod (72000s).'
            );
            $this->assertSame(0, $reloadedActiveFail->getAttempts());

            $reloadedActiveKeep = $em->getRDBRepositoryByClass(JobEntity::class)->getById($activeOnlyKeepId);
            $this->assertNotNull($reloadedActiveKeep);
            $this->assertSame(
                JobStatus::RUNNING,
                $reloadedActiveKeep->getStatus(),
                'Running job within jobPeriodForActiveProcess (1800s < 3600s) must stay Running.'
            );
            $this->assertSame(3, $reloadedActiveKeep->getAttempts());
        } finally {
            if ($hadJobPeriod) {
                $configWriter->set('jobPeriod', $prevJobPeriod);
            } else {
                $configWriter->remove('jobPeriod');
            }
            if ($hadActivePeriod) {
                $configWriter->set('jobPeriodForActiveProcess', $prevActivePeriod);
            } else {
                $configWriter->remove('jobPeriodForActiveProcess');
            }
            $configWriter->save();
            $config->update();
        }

        // 3. AuthTokenControl per-Portal overrides (unconfounded), $ignorePortalIds isolation, explicit (0,0) opt-out,
        //    null inheritance, & global (0, 0) disabled no-op guard.
        $tokenUser = $this->createUser('qa-portal-tok-user');
        $portalLong = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'QA Long Lifetime Portal',
            'isActive' => true,
            'authTokenLifetime' => 24,
            'authTokenMaxIdleTime' => 24,
        ]);
        $portalShort = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'QA Short Lifetime Portal',
            'isActive' => true,
            'authTokenLifetime' => 1,
            'authTokenMaxIdleTime' => 1,
        ]);
        $portalZero = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'QA Zero OptOut Portal',
            'isActive' => true,
            'authTokenLifetime' => 0,
            'authTokenMaxIdleTime' => 0,
        ]);
        $portalInherit = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'QA Inherit Global Portal',
            'isActive' => true,
            'authTokenLifetime' => null,
            'authTokenMaxIdleTime' => null,
        ]);

        $origLifetime = $this->getConfig()->get('authTokenLifetime');
        $origMaxIdle = $this->getConfig()->get('authTokenMaxIdleTime');

        try {
            $threeHoursAgo = gmdate('Y-m-d H:i:s', time() - (3 * 3600));
            $fiveMinutesAgo = gmdate('Y-m-d H:i:s', time() - 300);
            $seedToken = function (
                string $suffix,
                ?string $portalId,
                string $createdAt,
                ?string $lastAccess = null,
            ) use ($em, $sql, $tokenUser): string {
                $effectiveLastAccess = $lastAccess ?? $createdAt;
                $attrs = [
                    AuthToken::ATTR_USER_ID => $tokenUser->getId(),
                    AuthToken::FIELD_TOKEN => 'qa-ptok-' . $suffix . '-' . bin2hex(random_bytes(4)),
                    'hash' => hash('sha256', 'qa-ptok-' . $suffix),
                    AuthToken::FIELD_IS_ACTIVE => true,
                ];
                if ($portalId !== null) {
                    $attrs['portalId'] = $portalId;
                }
                $tok = $em->createEntity(AuthToken::ENTITY_TYPE, $attrs);
                $tokId = $tok->getId();
                $this->assertValidId($tokId);
                $sql->execute(
                    "UPDATE auth_token SET created_at = '{$createdAt}', last_access = '{$effectiveLastAccess}' WHERE id = '{$tokId}'"
                );

                return $tokId;
            };

            // Phase A: Global (1, 1) — verifies internal expiry, fresh-token preservation, null-portal inheritance,
            // explicit (0,0) opt-out, and 24h portal override ($ignorePortalIds isolation).
            $this->setConfigParams([
                'authTokenLifetime' => 1,
                'authTokenMaxIdleTime' => 1,
            ]);

            $internalTokId = $seedToken('internal-3h', null, $threeHoursAgo);
            $internalFreshTokId = $seedToken('internal-fresh', null, $fiveMinutesAgo);
            $portalLongTokId = $seedToken('portal-long-3h', $portalLong->getId(), $threeHoursAgo);
            $portalZeroTokId = $seedToken('portal-zero-3h', $portalZero->getId(), $threeHoursAgo);
            $portalInheritTokId = $seedToken('portal-inherit-3h', $portalInherit->getId(), $threeHoursAgo);

            $factory->create(AuthTokenControl::class)->run();

            $this->assertSame(
                0,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$internalTokId}'"),
                'Global 1h policy must deactivate 3h-old internal AuthToken.'
            );
            $this->assertSame(
                1,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$internalFreshTokId}'"),
                'Global 1h policy must keep fresh 5m-old internal AuthToken active (non-blanket expiry).'
            );
            $this->assertSame(
                0,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$portalInheritTokId}'"),
                'Portal with null authTokenLifetime/authTokenMaxIdleTime must inherit global 1h policy.'
            );
            $this->assertSame(
                1,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$portalZeroTokId}'"),
                'Portal with explicit (0, 0) override must opt out of global 1h policy and keep 3h-old token active.'
            );
            $this->assertSame(
                1,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$portalLongTokId}'"),
                '24h Portal override & $ignorePortalIds must keep 3h-old Portal AuthToken active.'
            );

            // Phase B: Global (0, 0) — unconfounded proof that:
            //   1) global (0, 0) preserves 48h-old internal & 24h-portal tokens;
            //   2) portalShort (1, 1) STILL deactivates its own 3h-old token independently of global (0, 0)!
            $this->setConfigParams([
                'authTokenLifetime' => 0,
                'authTokenMaxIdleTime' => 0,
            ]);
            $twoDaysAgo = gmdate('Y-m-d H:i:s', time() - (48 * 3600));
            $disabledPolicyTokId = $seedToken('disabled-48h', null, $twoDaysAgo);
            $portalShortIndependentTokId = $seedToken('pshort-g0-3h', $portalShort->getId(), $threeHoursAgo);

            $factory->create(AuthTokenControl::class)->run();

            $this->assertSame(
                1,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$disabledPolicyTokId}'"),
                'AuthTokenControl with global (0, 0) must preserve old active internal tokens.'
            );
            $this->assertSame(
                0,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$portalShortIndependentTokId}'"),
                'Portal with explicit (1, 1) override must still deactivate 3h-old tokens even when global policy is (0, 0).'
            );
            $this->assertSame(
                1,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$portalLongTokId}'"),
                '24h Portal token must remain active under global (0, 0).'
            );

            // Phase C: Unconfounded lifetime-only policy (authTokenLifetime=1, authTokenMaxIdleTime=0)
            $this->setConfigParams([
                'authTokenLifetime' => 1,
                'authTokenMaxIdleTime' => 0,
            ]);
            $lifetimeExpiredActiveTokId = $seedToken('life-3h-act', null, $threeHoursAgo, $fiveMinutesAgo);
            $lifetimeFreshTokId = $seedToken('life-fresh', null, $fiveMinutesAgo, $fiveMinutesAgo);

            $factory->create(AuthTokenControl::class)->run();

            $this->assertSame(
                0,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$lifetimeExpiredActiveTokId}'"),
                'Lifetime-only policy (1, 0) must deactivate 3h-old token even when last_access is fresh (5m ago).'
            );
            $this->assertSame(
                1,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$lifetimeFreshTokId}'"),
                'Lifetime-only policy (1, 0) must preserve fresh 5m-old token.'
            );

            // Phase D: Unconfounded idle-only policy (authTokenLifetime=0, authTokenMaxIdleTime=1)
            $this->setConfigParams([
                'authTokenLifetime' => 0,
                'authTokenMaxIdleTime' => 1,
            ]);
            $idleExpiredFreshTokId = $seedToken('idle-3h-new', null, $fiveMinutesAgo, $threeHoursAgo);
            $idleFreshTokId = $seedToken('idle-fresh', null, $fiveMinutesAgo, $fiveMinutesAgo);

            $factory->create(AuthTokenControl::class)->run();

            $this->assertSame(
                0,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$idleExpiredFreshTokId}'"),
                'Idle-only policy (0, 1) must deactivate token idle for 3h even when created_at is fresh (5m ago).'
            );
            $this->assertSame(
                1,
                $this->queryScalarInt("SELECT is_active FROM auth_token WHERE id = '{$idleFreshTokId}'"),
                'Idle-only policy (0, 1) must preserve recently accessed (5m ago) token.'
            );
        } finally {
            $this->setConfigParams([
                'authTokenLifetime' => $origLifetime,
                'authTokenMaxIdleTime' => $origMaxIdle,
            ]);
        }
    }

    /**
     * @param iterable<Entity> $collection
     * @return string[]
     */
    private function extractCollectionIds(iterable $collection): array
    {
        $ids = [];

        foreach ($collection as $entity) {
            $ids[] = $entity->getId();
        }

        return $ids;
    }

    private function assertValidId(string $id): void
    {
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+$/', $id);
    }

    private function fetchDeletedFlag(string $table, string $id): int
    {
        $this->assertValidId($id);

        $val = $this->getEntityManager()
            ->getSqlExecutor()
            ->execute("SELECT deleted FROM {$table} WHERE " . Attribute::ID . " = '{$id}'")
            ->fetchColumn();

        $this->assertNotFalse($val, "Expected row '{$id}' to exist in table {$table}.");

        return (int) $val;
    }

    private function queryCount(string $sql): int
    {
        $val = $this->getEntityManager()
            ->getSqlExecutor()
            ->execute($sql)
            ->fetchColumn();

        $this->assertNotFalse($val);

        return (int) $val;
    }

    private function queryScalarInt(string $sql): int
    {
        $val = $this->getEntityManager()
            ->getSqlExecutor()
            ->execute($sql)
            ->fetchColumn();

        $this->assertNotFalse($val);

        return (int) $val;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(string $sql): array
    {
        $row = $this->getEntityManager()
            ->getSqlExecutor()
            ->execute($sql)
            ->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($row, "Expected row for query: {$sql}");

        return $row;
    }

    private function allocateDeadPid(): int
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $proc = proc_open([PHP_BINARY, '-r', 'exit(0);'], $descriptors, $pipes);

        if (is_resource($proc)) {
            $status = proc_get_status($proc);
            $childPid = $status['pid'];

            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            proc_close($proc);

            if ($childPid > 0) {
                for ($attempt = 0; $attempt < 20 && System::isProcessActive($childPid); $attempt++) {
                    usleep(10_000);
                }

                if (!System::isProcessActive($childPid)) {
                    return $childPid;
                }
            }
        }

        for ($candidate = 2_147_483_000; $candidate >= 2_147_482_900; $candidate--) {
            if (!System::isProcessActive($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException('Unable to allocate a verified inactive PID for markJobsFailed() test.');
    }
}
