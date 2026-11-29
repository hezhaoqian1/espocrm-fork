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

namespace tests\integration\Espo\Core\Job;

use Espo\Classes\Jobs\SendScheduledEmails;
use Espo\Core\Acl\Table;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Exceptions\Error as EspoError;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\Job\Status;
use Espo\Core\Job\JobManager;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Job\PrepareProcessor;
use Espo\Core\Job\QueueName;
use Espo\Core\Job\QueueUtil;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Entities\Email;
use Espo\Entities\Job as JobEntity;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Role;
use Espo\Entities\ScheduledJob;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\ORM\EntityManager;
use Espo\Tools\UserSecurity\Password\Jobs\SendAccessInfo;
use RuntimeException;
use tests\integration\Core\BaseTestCase;
use tests\integration\testClasses\Job\Job as TestJob;

class JobTest extends BaseTestCase
{
    /**
     * @var JobManager
     */
    private $jobManager;


    /** @var EntityManager */
    private $entityManager;

    /**
     * @var JobSchedulerFactory
     */
    private $schedulerFactory;

    private ?PrepareProcessor $prepareProcessor = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->jobManager = $this->getContainer()->getByClass(JobManager::class);
        $this->prepareProcessor = $this->getInjectableFactory()->create(PrepareProcessor::class);

        $this->entityManager = $this->getContainer()->getByClass(EntityManager::class);

        $this->schedulerFactory = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->create(JobSchedulerFactory::class);
    }

    public function testScheduler(): void
    {
        $this->schedulerFactory
            ->create()
            ->setClassName(TestJob::class)
            ->setQueue(QueueName::Q0)
            ->schedule();

        $this->jobManager->processQueue(QueueName::Q0, 10);

        $job = $this->entityManager
            ->getRDBRepositoryByClass(JobEntity::class)
            ->where(['className' => TestJob::class])
            ->findOne();

        $this->assertNotNull($job);

        $this->assertEquals(Status::SUCCESS, $job->getStatus());
    }

    public function testProcessQueueNoGroup(): void
    {
        $job = $this->entityManager->createEntity('Job', [
            'job' => 'Dummy',
            'queue' => 'q0',
        ]);

        $this->jobManager->processQueue('q0', 10);

        $jobReloaded = $this->entityManager->getEntityById('Job', $job->getId());

        $this->assertEquals(Status::SUCCESS, $jobReloaded->getStatus());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testProcessQueueGroupAll(): void
    {
        $job1 = $this->entityManager->createEntity('Job', [
            'job' => 'Dummy',
            'group' => 'group-0',
        ]);

        $job2 = $this->entityManager->createEntity('Job', [
            'job' => 'Dummy',
            'group' => 'group-1',
        ]);

        $job3 = $this->entityManager->createEntity('Job', [
            'job' => 'Dummy',
            'group' => 'group-1',
        ]);


        $this->prepareProcessor->process();
        $this->jobManager->processMainQueue();

        $job1Reloaded = $this->entityManager->getEntityById('Job', $job1->getId());
        $job2Reloaded = $this->entityManager->getEntityById('Job', $job2->getId());
        $job3Reloaded = $this->entityManager->getEntityById('Job', $job3->getId());

        $this->assertEquals(Status::SUCCESS, $job1Reloaded->getStatus());
        $this->assertEquals(Status::SUCCESS, $job2Reloaded->getStatus());
        $this->assertEquals(Status::SUCCESS, $job3Reloaded->getStatus());
    }

    public function testProcessQueueGroupSeparate(): void
    {
        $job1 = $this->entityManager->createEntity('Job', [
            'job' => 'Dummy',
            'group' => 'group-0',
        ]);

        $job2 = $this->entityManager->createEntity('Job', [
            'job' => 'Dummy',
            'group' => 'group-1',
        ]);

        $job3 = $this->entityManager->createEntity('Job', [
            'job' => 'Dummy',
            'group' => 'group-1',
        ]);

        $this->jobManager->processGroup('group-1', 100);

        $job1Reloaded = $this->entityManager->getEntityById('Job', $job1->getId());
        $job2Reloaded = $this->entityManager->getEntityById('Job', $job2->getId());
        $job3Reloaded = $this->entityManager->getEntityById('Job', $job3->getId());

        $this->assertEquals(Status::PENDING, $job1Reloaded->getStatus());
        $this->assertEquals(Status::SUCCESS, $job2Reloaded->getStatus());
        $this->assertEquals(Status::SUCCESS, $job3Reloaded->getStatus());

        $this->jobManager->processGroup('group-0', 100);

        $job1Reloaded2 = $this->entityManager->getEntityById('Job', $job1->getId());

        $this->assertEquals(Status::SUCCESS, $job1Reloaded2->getStatus());
    }

    public function testRunJobById(): void
    {
        $job = $this->entityManager->createEntity('Job', [
            'job' => 'Dummy',
            'status' => Status::READY,
        ]);

        $this->jobManager->runJobById($job->getId());

        $jobReloaded = $this->entityManager->getEntityById('Job', $job->getId());

        $this->assertEquals(Status::SUCCESS, $jobReloaded->getStatus());
    }

    public function testRunJobByEntity(): void
    {
        $job = $this->entityManager->createEntity('Job', [
            'job' => 'Dummy',
        ]);

        $this->jobManager->runJob($job);

        $jobReloaded = $this->entityManager->getEntityById('Job', $job->getId());

        $this->assertEquals(Status::SUCCESS, $jobReloaded->getStatus());
    }

    public function testRunJobWithClassName(): void
    {
        $job = $this->entityManager->createEntity('Job', [
            'className' => TestJob::class,
            'data' => (object) [
                'test' => '1',
            ],
        ]);

        $this->jobManager->runJob($job);

        $jobReloaded = $this->entityManager->getEntityById('Job', $job->getId());

        $this->assertEquals(Status::SUCCESS, $jobReloaded->getStatus());
    }

    public function testRemovePendingJobDuplicatesKeepsOneDueJobFutureAndTargetedJobs(): void
    {
        $em = $this->getEntityManager();

        $scheduledJob = $em->createEntity(ScheduledJob::ENTITY_TYPE, [
            'name' => 'Dedup Dummy Job',
            'job' => 'Dummy',
            'status' => 'Active',
            'scheduling' => '*/5 * * * *',
        ]);

        $due1 = $em->createEntity(JobEntity::ENTITY_TYPE, [
            'name' => 'Due 1',
            'job' => 'Dummy',
            'scheduledJobId' => $scheduledJob->getId(),
            'status' => Status::PENDING,
            'executeTime' => gmdate('Y-m-d H:i:s', time() - 1200),
        ]);
        $due2 = $em->createEntity(JobEntity::ENTITY_TYPE, [
            'name' => 'Due 2 Duplicate',
            'job' => 'Dummy',
            'scheduledJobId' => $scheduledJob->getId(),
            'status' => Status::PENDING,
            'executeTime' => gmdate('Y-m-d H:i:s', time() - 600),
        ]);
        $future = $em->createEntity(JobEntity::ENTITY_TYPE, [
            'name' => 'Future Pending',
            'job' => 'Dummy',
            'scheduledJobId' => $scheduledJob->getId(),
            'status' => Status::PENDING,
            'executeTime' => gmdate('Y-m-d H:i:s', time() + 1800),
        ]);
        $targeted = $em->createEntity(JobEntity::ENTITY_TYPE, [
            'name' => 'Targeted Due',
            'job' => 'Dummy',
            'scheduledJobId' => $scheduledJob->getId(),
            'targetId' => 'target-1',
            'status' => Status::PENDING,
            'executeTime' => gmdate('Y-m-d H:i:s', time() - 300),
        ]);

        $queueUtil = $this->getInjectableFactory()->create(QueueUtil::class);
        $queueUtil->removePendingJobDuplicates();

        $this->assertNotNull(
            $em->getEntityById(JobEntity::ENTITY_TYPE, $due1->getId()),
            'removePendingJobDuplicates() must keep one due Pending job instead of wiping all.'
        );
        $this->assertNull(
            $em->getEntityById(JobEntity::ENTITY_TYPE, $due2->getId()),
            'removePendingJobDuplicates() must remove the excess due duplicate.'
        );
        $this->assertNotNull(
            $em->getEntityById(JobEntity::ENTITY_TYPE, $future->getId()),
            'removePendingJobDuplicates() must preserve future scheduled Pending jobs.'
        );
        $this->assertNotNull(
            $em->getEntityById(JobEntity::ENTITY_TYPE, $targeted->getId()),
            'removePendingJobDuplicates() must preserve target-specific Pending jobs.'
        );
    }

    public function testSendScheduledEmailsEnforcesActivePortalEditAclAndResetsDraftOnFailure(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('outboundEmailFromAddress', 'noreply@example.test');
        $configWriter->set('outboundEmailIsShared', true);
        $configWriter->set('smtpServer', 'smtp.example.test');
        $configWriter->set('siteUrl', 'https://crm.example.test');
        $configWriter->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $activeUser = $this->createUser('sched_active_user', [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        ]);
        $deactivatedUser = $this->createUser('sched_inactive_user', [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $portalUser = $this->createUser([
            'userName' => 'sched_portal_user',
            'type' => User::TYPE_PORTAL,
        ]);
        $noCreateUser = $this->createUser('sched_nocreate_user', [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $createOnlyUser = $this->createUser('sched_createonly_user', [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                ],
            ],
        ]);

        // Deactivate user after scheduling.
        $deactivatedUser->set('isActive', false);
        $em->saveEntity($deactivatedUser);

        $pastSendAt = gmdate('Y-m-d H:i:s', time() - 300);

        $makeDraft = static fn (User $creator, string $subject): Email => $em->createEntity(Email::ENTITY_TYPE, [
            'name' => $subject,
            'status' => Email::STATUS_DRAFT,
            'sendAt' => $pastSendAt,
            'from' => 'noreply@example.test',
            'to' => 'recipient@example.test',
            'assignedUserId' => $creator->getId(),
        ], [
            \Espo\Core\ORM\Repository\Option\SaveOption::CREATED_BY_ID => $creator->getId(),
        ]);

        // Create an Account unreadable by activeUser (read=no on Account) to verify SendService blocks noteEmailSent().
        $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Secret Parent Account',
        ]);

        $emailActive = $makeDraft($activeUser, 'Active Scheduled Email');
        $emailActive->set([
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $secretAccount->getId(),
        ]);
        $em->saveEntity($emailActive);
        $emailCreateOnly = $makeDraft($createOnlyUser, 'CreateOnly Own Draft');
        $emailInactive = $makeDraft($deactivatedUser, 'Inactive Scheduled Email');
        $emailPortal = $makeDraft($portalUser, 'Portal Scheduled Email');
        $emailNoCreate = $makeDraft($noCreateUser, 'NoCreate Scheduled Email');
        $emailCancelled = $makeDraft($activeUser, 'Cancelled Mid-Batch Email');

        // Run under genuine system background user context.
        $this->authenticate(null);
        $this->assertSame('system', $this->getContainer()->getByClass(User::class)->getId());

        $sentIds = [];
        $emForCallback = $this->getEntityManager();
        $cancelledId = $emailCancelled->getId();
        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withSmtpParams')->willReturnSelf();
        $mailSender->method('withParams')->willReturnSelf();
        $mailSender->method('withMessageContainer')->willReturnSelf();
        $mailSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$sentIds, $emForCallback, $cancelledId): void {
                // Simulate user cancelling scheduling on a queued draft while an earlier batch email is sending.
                $emForCallback->getQueryExecutor()->execute(
                    $emForCallback->getQueryBuilder()
                        ->update()
                        ->in(Email::ENTITY_TYPE)
                        ->set(['sendAt' => null])
                        ->where(['id' => $cancelledId])
                        ->build()
                );

                $sentIds[] = $email->getId();
                $email->setStatus(Email::STATUS_SENT);
                $email->setSendAt(null);
            }
        );

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('create')->willReturn($mailSender);

        $realFactory = $this->getInjectableFactory();
        $factoryProxy = $this->createMock(InjectableFactory::class);
        $factoryProxy->method('createWithBinding')->willReturnCallback(
            static fn (string $className, BindingContainer $binding): object =>
                $realFactory->createWith($className, ['emailSender' => $emailSender], $binding)
        );

        $job = $realFactory->createWith(SendScheduledEmails::class, [
            'injectableFactory' => $factoryProxy,
        ]);

        $job->run();

        $em = $this->getEntityManager();
        $em->refreshEntity($emailActive);
        $em->refreshEntity($emailCreateOnly);
        $em->refreshEntity($emailInactive);
        $em->refreshEntity($emailPortal);
        $em->refreshEntity($emailNoCreate);
        $em->refreshEntity($emailCancelled);

        $expectedSent = [$emailActive->getId(), $emailCreateOnly->getId()];
        sort($expectedSent);
        sort($sentIds);
        $this->assertSame($expectedSent, $sentIds);
        $this->assertSame(Email::STATUS_SENT, $emailActive->getStatus());
        $this->assertSame($activeUser->getId(), $emailActive->get('modifiedById'));
        $this->assertSame(Email::STATUS_SENT, $emailCreateOnly->getStatus());

        // Mid-batch cancelled draft must NOT be sent and must stay Draft without error notification.
        $this->assertSame(Email::STATUS_DRAFT, $emailCancelled->getStatus());
        $this->assertNull($emailCancelled->getSendAt());
        $activeFailNotification = $em->getRDBRepositoryByClass(Notification::class)
            ->where(['userId' => $activeUser->getId()])
            ->findOne();
        $this->assertNull(
            $activeFailNotification,
            'Skipped claim on cancelled draft must not trigger failure notification.'
        );

        // Unreadable parent Account must NOT receive an EmailSent stream note from activeUser.
        $parentNote = $em->getRDBRepositoryByClass(Note::class)
            ->where([
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => $secretAccount->getId(),
                'type' => Note::TYPE_EMAIL_SENT,
            ])
            ->findOne();
        $this->assertNull(
            $parentNote,
            'SendService must not inject EmailSent stream note onto unreadable parent record.'
        );

        foreach ([$emailInactive, $emailPortal, $emailNoCreate] as $blockedEmail) {
            $this->assertSame(
                Email::STATUS_DRAFT,
                $blockedEmail->getStatus(),
                "Blocked scheduled email '{$blockedEmail->get('name')}' must reset to Draft (not Sent or stuck Sending)."
            );
            $this->assertNull($blockedEmail->getSendAt());
        }

        // Verify failure notification link includes the '/' separator before '#Email/view/'.
        $notification = $em->getRDBRepositoryByClass(Notification::class)
            ->where(['userId' => $noCreateUser->getId()])
            ->findOne();
        $this->assertNotNull($notification);
        $this->assertStringContainsString(
            'https://crm.example.test/#Email/view/' . $emailNoCreate->getId(),
            (string) $notification->get('message')
        );

        // Post-SMTP failure after status=Sent (e.g. streamService throwing after SMTP send) must NOT revert Sent to Draft.
        $readableAccount = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Readable Parent Account']);
        $postSmtpUser = $this->createUser('sched_post_smtp_user', [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $emailPostSmtpFail = $makeDraft($postSmtpUser, 'Post-SMTP Failure Email');
        $emailPostSmtpFail->set([
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $readableAccount->getId(),
        ]);
        $em->saveEntity($emailPostSmtpFail);

        $postSmtpSender = $this->createMock(MailSender::class);
        $postSmtpSender->method('withSmtpParams')->willReturnSelf();
        $postSmtpSender->method('withParams')->willReturnSelf();
        $postSmtpSender->method('withMessageContainer')->willReturnSelf();
        $postSmtpSender->method('send')->willReturnCallback(
            static function (Email $email): void {
                $email->setStatus(Email::STATUS_SENT);
                $email->setSendAt(null);
            }
        );
        $postEmailSender = $this->createMock(EmailSender::class);
        $postEmailSender->method('create')->willReturn($postSmtpSender);
        $failingStreamService = $this->createMock(\Espo\Tools\Stream\Service::class);
        $failingStreamService->method('noteEmailSent')->willThrowException(
            new RuntimeException('Simulated post-SMTP stream error')
        );
        $postFactoryProxy = $this->createMock(InjectableFactory::class);
        $postFactoryProxy->method('createWithBinding')->willReturnCallback(
            static fn (string $className, BindingContainer $binding): object =>
                $realFactory->createWith(
                    $className,
                    [
                        'emailSender' => $postEmailSender,
                        'streamService' => $failingStreamService,
                    ],
                    $binding
                )
        );
        $realFactory->createWith(SendScheduledEmails::class, [
            'injectableFactory' => $postFactoryProxy,
        ])->run();

        $em->refreshEntity($emailPostSmtpFail);
        $this->assertSame(
            Email::STATUS_SENT,
            $emailPostSmtpFail->getStatus(),
            'Post-SMTP exception after STATUS_SENT must not corrupt Sent email back to Draft.'
        );
    }

    public function testSendAccessInfoRejectsInactiveAndSystemUsersWithoutCorruptingPassword(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('smtpServer', 'smtp.example.test');
        $configWriter->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $inactiveUser = $this->createUser([
            'userName' => 'access_info_inactive',
            'password' => 'OriginalSecret123!',
            'emailAddress' => 'inactive-access@example.test',
            'isActive' => false,
        ]);
        $origHash = $em->getEntityById(User::ENTITY_TYPE, $inactiveUser->getId())?->get('password');
        $this->assertNotEmpty($origHash);

        $this->authenticate(null);
        $job = $this->getInjectableFactory()->create(SendAccessInfo::class);

        $threw = false;
        try {
            $job->run(JobData::create()->withTargetId($inactiveUser->getId()));
        } catch (EspoError) {
            $threw = true;
        }

        $this->assertTrue($threw, 'SendAccessInfo must reject inactive user.');
        $reloadedHash = $this->getEntityManager()
            ->getEntityById(User::ENTITY_TYPE, $inactiveUser->getId())
            ?->get('password');
        $this->assertSame(
            $origHash,
            $reloadedHash,
            'SendAccessInfo must not overwrite inactive user password before validation.'
        );

        // System user must also be rejected without password mutation.
        $systemUser = $this->getEntityManager()
            ->getRDBRepositoryByClass(User::class)
            ->where(['userName' => 'system'])
            ->findOne();
        $this->assertNotNull($systemUser);
        $systemUser->set('emailAddress', 'system-access@example.test');
        $this->getEntityManager()->saveEntity($systemUser);
        $origSystemHash = $systemUser->get('password');

        $threwSystem = false;
        try {
            $job->run(JobData::create()->withTargetId($systemUser->getId()));
        } catch (EspoError) {
            $threwSystem = true;
        }

        $this->assertTrue($threwSystem, 'SendAccessInfo must reject system user.');
        $this->assertSame(
            $origSystemHash,
            $this->getEntityManager()->getEntityById(User::ENTITY_TYPE, $systemUser->getId())?->get('password'),
            'SendAccessInfo must not overwrite system user password.'
        );
    }
}
