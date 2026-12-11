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

use Espo\Core\ApplicationState;
use Espo\Core\Authentication\Util\MethodProvider as AuthenticationMethodProvider;
use Espo\Core\Exceptions\Error;
use Espo\Core\Field\Link;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Job\Job\Status;
use Espo\Core\Job\JobDataLess;
use Espo\Core\Job\JobFactory;
use Espo\Core\Job\JobRunner;
use Espo\Core\Job\ScheduleUtil;
use Espo\Core\Mail\Account\PersonalAccount\Account as PersonalAccount;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Smtp\HandlerProcessor;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Crypt;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\PasswordHash;
use Espo\Entities\EmailAccount;
use Espo\Entities\Job as JobEntity;
use Espo\Entities\ScheduledJob;
use Espo\Entities\User;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\UserSecurity\Password\Checker;
use Espo\Tools\UserSecurity\Password\Generator;
use Espo\Tools\UserSecurity\Password\RecoveryService;
use Espo\Tools\UserSecurity\Password\Sender as PasswordSender;
use Espo\Tools\UserSecurity\Password\Service as PasswordService;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class JobHardeningTest extends TestCase
{
    public function testJobRunnerLogsScheduledJobFailureBeforeRethrowingOriginalException(): void
    {
        $originalException = new CustomMultiArgJobException('boom-detail', 'extra-context', 503);

        $jobImpl = $this->createMock(JobDataLess::class);
        $jobImpl->method('run')->willThrowException($originalException);

        $jobFactory = $this->createMock(JobFactory::class);
        $jobFactory->method('create')->with('FailingJob')->willReturn($jobImpl);

        $scheduleUtil = $this->createMock(ScheduleUtil::class);
        $scheduleUtil
            ->expects($this->once())
            ->method('addLogRecord')
            ->with('sched-1', Status::FAILED, null, 'target-42', 'Account');

        $scheduledJob = $this->createMock(ScheduledJob::class);
        $scheduledJob->method('getJob')->willReturn('FailingJob');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(ScheduledJob::ENTITY_TYPE, 'sched-1')
            ->willReturn($scheduledJob);
        $log = $this->createMock(Log::class);

        $jobEntity = $this->createMock(JobEntity::class);
        $jobEntity->method('getStatus')->willReturn(Status::RUNNING);
        $jobEntity->method('getScheduledJobId')->willReturn('sched-1');
        $jobEntity->method('getScheduledJobJob')->willReturn('FailingJob');
        $jobEntity->method('getJob')->willReturn('FailingJob');
        $jobEntity->method('hasId')->willReturn(true);
        $jobEntity->method('getId')->willReturn('job-1');
        $jobEntity->method('getTargetId')->willReturn('target-42');
        $jobEntity->method('getTargetType')->willReturn('Account');

        $runner = new JobRunner($jobFactory, $scheduleUtil, $entityManager, $log);

        $caught = null;
        try {
            $runner->runThrowingException($jobEntity);
        } catch (CustomMultiArgJobException $e) {
            $caught = $e;
        }

        $this->assertSame(
            $originalException,
            $caught,
            'JobRunner::runThrowingException must rethrow original exception instance instead of calling new $exception().'
        );
    }

    public function testPersonalAccountIsAvailableForFetchingRejectsInactiveAndPortalUsers(): void
    {
        $makeAccount = function (bool $entityAvailable, bool $userActive, bool $userPortal): PersonalAccount {
            $userLink = Link::create('user-1');

            $emailAccount = $this->createMock(EmailAccount::class);
            $emailAccount->method('getAssignedUser')->willReturn($userLink);
            $emailAccount->method('isAvailableForFetching')->willReturn($entityAvailable);
            $emailAccount->method('isAvailableForSending')->willReturn($entityAvailable);

            $user = $this->createMock(User::class);
            $user->method('isActive')->willReturn($userActive);
            $user->method('isPortal')->willReturn($userPortal);

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->method('getById')->with('user-1')->willReturn($user);

            $em = $this->createMock(EntityManager::class);
            $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

            return new PersonalAccount(
                $emailAccount,
                $em,
                $this->createMock(Config::class),
                $this->createMock(HandlerProcessor::class),
                $this->createMock(Crypt::class),
            );
        };

        $this->assertTrue($makeAccount(true, true, false)->isAvailableForFetching());
        $this->assertFalse(
            $makeAccount(true, false, false)->isAvailableForFetching(),
            'PersonalAccount must not be available for fetching when assigned user is inactive.'
        );
        $this->assertFalse(
            $makeAccount(true, true, true)->isAvailableForFetching(),
            'PersonalAccount must not be available for fetching when assigned user is a portal user.'
        );
        $this->assertFalse($makeAccount(false, true, false)->isAvailableForFetching());

        $this->assertTrue($makeAccount(true, true, false)->isAvailableForSending());
        $this->assertFalse(
            $makeAccount(true, false, false)->isAvailableForSending(),
            'PersonalAccount must not be available for sending when assigned user is inactive.'
        );
        $this->assertFalse(
            $makeAccount(true, true, true)->isAvailableForSending(),
            'PersonalAccount must not be available for sending when assigned user is a portal user.'
        );
        $this->assertFalse($makeAccount(false, true, false)->isAvailableForSending());
    }

    public function testSendAccessInfoValidatesUserBeforeMutatingPassword(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('inactive-user');
        $user->method('getEmailAddress')->willReturn('inactive@example.test');

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'smtpServer' ? 'smtp.example.test' : null
        );

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('saveEntity');

        $recovery = $this->createMock(RecoveryService::class);
        $recovery
            ->expects($this->once())
            ->method('createRequestForNewUser')
            ->with($user)
            ->willThrowException(new Error('User is not allowed for password change request.'));

        $generator = $this->createMock(Generator::class);
        $generator->expects($this->never())->method('generate');

        $sender = $this->createMock(PasswordSender::class);
        $sender->expects($this->never())->method('sendAccessInfo');

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);

        $service = new PasswordService(
            $this->createMock(User::class),
            $this->createMock(ServiceContainer::class),
            $emailSender,
            $config,
            $generator,
            $sender,
            $this->createMock(PasswordHash::class),
            $em,
            $recovery,
            $this->createMock(FieldValidationManager::class),
            $this->createMock(Checker::class),
            $this->createMock(AuthenticationMethodProvider::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RevokeAuthenticationTokensService::class),
        );

        $this->expectException(Error::class);
        $service->sendAccessInfoForNewUser($user);
    }
}

/**
 * @internal
 */
class CustomMultiArgJobException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $extraContext,
        int $code = 0,
    ) {
        parent::__construct($message, $code);
    }
}
