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
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error as EspoError;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\Job\Status;
use Espo\Core\Job\JobManager;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Job\PrepareProcessor;
use Espo\Core\Job\QueueName;
use Espo\Core\Job\QueueUtil;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\NoSmtp;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\Mail\SenderParams;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\Utils\Language as PortalLanguage;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAccount;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\InboundEmail;
use Espo\Entities\Job as JobEntity;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Role;
use Espo\Entities\ScheduledJob;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Tools\Lead\Convert\Params as LeadConvertParams;
use Espo\Modules\Crm\Tools\Lead\Convert\Values as LeadConvertValues;
use Espo\Modules\Crm\Tools\Lead\ConvertService as LeadConvertService;
use Espo\ORM\EntityManager;
use Espo\Tools\Email\InboxService;
use Espo\Tools\Email\SendService;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\UserSecurity\Password\Jobs\SendAccessInfo;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use TypeError;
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
        $em->saveEntity($emailActive, [SaveOption::SKIP_MODIFIED_BY => true]);
        $emailCreateOnly = $makeDraft($createOnlyUser, 'CreateOnly Own Draft');
        $emailInactive = $makeDraft($deactivatedUser, 'Inactive Scheduled Email');
        $emailPortal = $makeDraft($portalUser, 'Portal Scheduled Email');
        $emailNoCreate = $makeDraft($noCreateUser, 'NoCreate Scheduled Email');
        $emailCancelled = $makeDraft($activeUser, 'Cancelled Mid-Batch Email');
        $emailCancelled->set('sendAt', gmdate('Y-m-d H:i:s', time() - 60));
        $em->saveEntity($emailCancelled, [SaveOption::SKIP_MODIFIED_BY => true]);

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
        $em->saveEntity($emailPostSmtpFail, [SaveOption::SKIP_MODIFIED_BY => true]);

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

    public function testAuditFixesScheduledEmailStreamActorEmailServicePortalAclAndHtmlizerAdmin(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('outboundEmailFromAddress', 'noreply@example.test');
        $configWriter->set('outboundEmailIsShared', true);
        $configWriter->set('smtpServer', 'smtp.example.test');
        $configWriter->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $senderUser = $this->createUser([
            'userName' => 'audit_sender',
            'emailAddress' => 'audit-sender@example.test',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
            ],
        ]);

        $readableAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Audit Readable Account',
        ]);

        $saveAsSender = [
            \Espo\Core\ORM\Repository\Option\SaveOption::CREATED_BY_ID => $senderUser->getId(),
        ];

        // --- A2a: Post-SMTP save failure (in-memory Sent, DB still Sending) finalizes DB to Sent ---
        $emailPostSaveFail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Post-SMTP Save Fail Email',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'dest1@example.test',
            'sendAt' => gmdate('Y-m-d H:i:s', time() - 120),
            'assignedUserId' => $senderUser->getId(),
        ], $saveAsSender);

        // --- A2b: Non-Exception Throwable (\TypeError) before SMTP reverts Sending -> Draft ---
        $emailTypeError = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Pre-SMTP TypeError Email',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'dest2@example.test',
            'sendAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'assignedUserId' => $senderUser->getId(),
        ], $saveAsSender);

        // --- A4a: Scheduled email stream Note must record senderUser as createdById (not system) ---
        $emailStreamActor = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Scheduled Stream Actor Email',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'dest3@example.test',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $readableAccount->getId(),
            'sendAt' => gmdate('Y-m-d H:i:s', time() - 30),
            'assignedUserId' => $senderUser->getId(),
        ], $saveAsSender);

        // --- A2c: Real SMTP SendingError inside SendService::send() reverts to Draft AND clears sendAt + notifies ---
        $emailRealSmtpFail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Real SMTP SendingError Email',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'dest-smtp-fail@example.test',
            'sendAt' => gmdate('Y-m-d H:i:s', time() - 20),
            'assignedUserId' => $senderUser->getId(),
        ], $saveAsSender);

        // --- BUG-21 residual: revoked user with Email create=yes, read=no, edit=no must be blocked ---
        $revokedReadUser = $this->createUser([
            'userName' => 'audit_revoked_read',
            'emailAddress' => 'audit-revoked@example.test',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                ],
            ],
        ]);
        $emailRevokedRead = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Revoked Read Scheduled Email',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'dest-revoked@example.test',
            'sendAt' => gmdate('Y-m-d H:i:s', time() - 15),
            'assignedUserId' => $revokedReadUser->getId(),
        ], [
            \Espo\Core\ORM\Repository\Option\SaveOption::CREATED_BY_ID => $revokedReadUser->getId(),
        ]);

        // --- A4b: Unreadable Case with InboundEmail replyTo for Services\Email::getSendService() ---
        $inbound = $em->createEntity(InboundEmail::ENTITY_TYPE, [
            'name' => 'Secret Support Box',
            'replyToAddress' => 'secret-reply@internal.test',
            'status' => 'Active',
        ]);
        $forbiddenCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Forbidden Secret Case',
            'inboundEmailId' => $inbound->getId(),
        ]);

        // --- A3: Portal user with PortalRole denying Case read ---
        $portalAcc = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Portal A3 Acc']);
        $portalContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Portal',
            'lastName' => 'A3',
            'accountId' => $portalAcc->getId(),
        ]);
        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            'name' => 'Portal A3 Deny Role',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => (object) [Table::ACTION_READ => Table::LEVEL_NO],
            ],
        ]);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Portal A3 Active',
            'isActive' => true,
            'portalRolesIds' => [$portalRole->getId()],
        ]);
        $portalUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'audit_portal_a3',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'PortalA3',
            'isActive' => true,
            'contactId' => $portalContact->getId(),
            'accountsIds' => [$portalAcc->getId()],
            'portalsIds' => [$portal->getId()],
        ]);

        // --- A5a: Inactive user with personal EmailAccount must return null from getUserSmtpParams ---
        $inactiveSmtpUser = $this->createUser([
            'userName' => 'audit_inactive_smtp',
            'emailAddress' => 'inactive-smtp@example.test',
        ], []);
        $em->createEntity(EmailAccount::ENTITY_TYPE, [
            'name' => 'Inactive Personal SMTP',
            'emailAddress' => 'inactive-smtp@example.test',
            'assignedUserId' => $inactiveSmtpUser->getId(),
            'status' => 'Active',
            'useSmtp' => true,
            'smtpHost' => 'smtp.personal.test',
            'smtpPort' => 587,
        ]);
        $inactiveSmtpUser->set('isActive', false);
        $em->saveEntity($inactiveSmtpUser);

        // --- A5b: Admin user with a Role for Htmlizer onlyAdmin link test ---
        $adminRole = $em->createEntity(Role::ENTITY_TYPE, ['name' => 'AUDIT_ADMIN_VISIBLE_ROLE']);
        $targetRoleUser = $this->createUser([
            'userName' => 'audit_role_subject',
            'rolesIds' => [$adminRole->getId()],
        ], []);
        $adminUser = $this->createUser([
            'userName' => 'audit_admin_user',
            'type' => User::TYPE_ADMIN,
        ], []);

        // Run all checks from non-portal system/cron context.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $realFactory = $this->getInjectableFactory();

        // Execute A2a, A2b, A2c, A4a through SendScheduledEmails.
        $smtpFailAttempts = 0;
        $smtpFailId = $emailRealSmtpFail->getId();
        $okSmtpSender = $this->createMock(MailSender::class);
        $okSmtpSender->method('withSmtpParams')->willReturnSelf();
        $okSmtpSender->method('withParams')->willReturnSelf();
        $okSmtpSender->method('withMessageContainer')->willReturnSelf();
        $okSmtpSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$smtpFailAttempts, $smtpFailId): void {
                if ($email->getId() === $smtpFailId) {
                    $smtpFailAttempts++;

                    throw new SendingError('Simulated real SMTP delivery failure');
                }

                $email->setStatus(Email::STATUS_SENT);
                $email->setSendAt(null);
            }
        );
        $okEmailSender = $this->createMock(EmailSender::class);
        $okEmailSender->method('hasSystemSmtp')->willReturn(true);
        $okEmailSender->method('create')->willReturn($okSmtpSender);

        $proxyFactory = $this->createMock(InjectableFactory::class);
        $proxyFactory->method('createWithBinding')->willReturnCallback(
            function (string $className, BindingContainer $binding) use (
                $realFactory,
                $okEmailSender,
                $emailPostSaveFail,
                $emailTypeError,
            ): object {
                $realSendService = $realFactory->createWith(
                    $className,
                    ['emailSender' => $okEmailSender],
                    $binding
                );

                $wrapper = $this->createMock(SendService::class);
                $wrapper->method('send')->willReturnCallback(
                    static function (Email $email, ?User $user = null) use (
                        $realSendService,
                        $emailPostSaveFail,
                        $emailTypeError,
                    ): void {
                        if ($email->getId() === $emailPostSaveFail->getId()) {
                            // Simulate SMTP succeeded (in-memory Sent + delivery metadata) followed by DB saveEntity() throwing.
                            $email->setStatus(Email::STATUS_SENT);
                            $email->setSendAt(null);
                            $email->set('dateSent', '2026-11-29 12:34:56');
                            $email->set('fromString', 'Audit Sender <noreply@example.test>');
                            $email->set('messageId', '<audit-f05-post-smtp@example.test>');

                            throw new RuntimeException('Simulated post-SMTP saveEntity() DB failure');
                        }

                        if ($email->getId() === $emailTypeError->getId()) {
                            throw new TypeError('Simulated non-Exception PHP Error before SMTP');
                        }

                        $realSendService->send($email, $user);
                    }
                );

                return $wrapper;
            }
        );

        $realJob = $realFactory->createWith(SendScheduledEmails::class, [
            'injectableFactory' => $proxyFactory,
        ]);
        $realJob->run();
        // Run a second time to verify real SMTP failure cleared sendAt and does NOT infinite-retry.
        $realJob->run();

        $em->refreshEntity($emailRealSmtpFail);
        $this->assertSame(
            Email::STATUS_DRAFT,
            $emailRealSmtpFail->getStatus(),
            'A2c: Real SMTP failure inside SendService must leave email in Draft.'
        );
        $this->assertNull(
            $emailRealSmtpFail->getSendAt(),
            'A2c: Real SMTP failure must clear sendAt so cron does not infinite-retry.'
        );
        $this->assertSame(
            1,
            $smtpFailAttempts,
            'A2c: Real SMTP failure must not be retried on subsequent SendScheduledEmails runs.'
        );
        $smtpFailNotif = $em->getRDBRepositoryByClass(Notification::class)
            ->where(['userId' => $senderUser->getId()])
            ->findOne();
        $this->assertNotNull(
            $smtpFailNotif,
            'A2c: Real SMTP failure must create couldNotSentScheduledEmail failure notification.'
        );

        $em->refreshEntity($emailPostSaveFail);
        $this->assertSame(
            Email::STATUS_SENT,
            $emailPostSaveFail->getStatus(),
            'A2: Post-SMTP save failure must finalize DB status Sending -> Sent instead of leaving it stuck in Sending.'
        );
        $this->assertNull($emailPostSaveFail->getSendAt());
        $this->assertSame(
            '2026-11-29 12:34:56',
            $emailPostSaveFail->get('dateSent'),
            'FINDING-05: Post-SMTP recovery UPDATE must persist dateSent so it is not left NULL.'
        );
        $this->assertSame(
            'Audit Sender <noreply@example.test>',
            $emailPostSaveFail->getFromString(),
            'FINDING-05: Post-SMTP recovery UPDATE must persist fromString.'
        );
        $this->assertSame(
            '<audit-f05-post-smtp@example.test>',
            $emailPostSaveFail->getMessageId(),
            'FINDING-05: Post-SMTP recovery UPDATE must persist messageId.'
        );

        $em->refreshEntity($emailTypeError);
        $this->assertSame(
            Email::STATUS_DRAFT,
            $emailTypeError->getStatus(),
            'A2: Non-Exception Throwable before SMTP must revert Sending -> Draft instead of leaving email stuck.'
        );
        $this->assertNull($emailTypeError->getSendAt());

        $em->refreshEntity($emailStreamActor);
        $this->assertSame(Email::STATUS_SENT, $emailStreamActor->getStatus());
        $sentNote = $em->getRDBRepositoryByClass(Note::class)
            ->where([
                'type' => Note::TYPE_EMAIL_SENT,
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => $readableAccount->getId(),
                'relatedId' => $emailStreamActor->getId(),
            ])
            ->findOne();
        $this->assertNotNull($sentNote, 'A4: Stream EmailSent note must be created for readable parent.');
        $this->assertSame(
            $senderUser->getId(),
            $sentNote->getCreatedById(),
            'A4: EmailSent stream Note must record acting senderUser as createdById, not system.'
        );

        // BUG-21: Revoked user (Email create=yes, read=no, edit=no) must be blocked and reset to Draft.
        $em->refreshEntity($emailRevokedRead);
        $this->assertSame(
            Email::STATUS_DRAFT,
            $emailRevokedRead->getStatus(),
            'BUG-21: Scheduled email created by user with Email read=no must not be sent.'
        );
        $this->assertNull($emailRevokedRead->getSendAt());

        // A4b: Services\Email::getSendService() via Record\ServiceFactory::createForUser() binds user ACL.
        $capturedReplyTo = null;
        $captureSmtpSender = $this->createMock(MailSender::class);
        $captureSmtpSender->method('withSmtpParams')->willReturnSelf();
        $captureSmtpSender->method('withMessageContainer')->willReturnSelf();
        $captureSmtpSender->method('withParams')->willReturnCallback(
            static function (SenderParams $params) use (&$capturedReplyTo, $captureSmtpSender): MailSender {
                $capturedReplyTo = $params->getReplyToAddress();

                return $captureSmtpSender;
            }
        );
        $captureSmtpSender->method('send')->willReturnCallback(
            static function (Email $email): void {
                $email->setStatus(Email::STATUS_SENT);
            }
        );
        $captureEmailSender = $this->createMock(EmailSender::class);
        $captureEmailSender->method('hasSystemSmtp')->willReturn(true);
        $captureEmailSender->method('create')->willReturn($captureSmtpSender);

        $emailFactoryProxy = $this->createMock(InjectableFactory::class);
        $emailFactoryProxy->method('createWithBinding')->willReturnCallback(
            static fn (string $className, BindingContainer $binding): object =>
                $className === SendService::class
                    ? $realFactory->createWith($className, ['emailSender' => $captureEmailSender], $binding)
                    : $realFactory->createWithBinding($className, $binding)
        );
        $emailFactoryProxy->method('createWith')->willReturnCallback(
            static fn (string $className, array $with = [], ?BindingContainer $binding = null): object =>
                $realFactory->createWith($className, $with, $binding)
        );
        $emailFactoryProxy->method('create')->willReturnCallback(
            static fn (string $className): object =>
                $className === SendService::class
                    ? $realFactory->createWith($className, ['emailSender' => $captureEmailSender])
                    : $realFactory->create($className)
        );

        /** @var User $senderFetched */
        $senderFetched = $em->getRDBRepositoryByClass(User::class)->getById($senderUser->getId());
        $recordServiceFactory = $realFactory->create(RecordServiceFactory::class);
        $emailRecordService = $recordServiceFactory->createForUser(Email::ENTITY_TYPE, $senderFetched);
        $emailRecordService->setInjectableFactory($emailFactoryProxy);

        $createdEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'A4b Forbidden Parent Email',
            'status' => Email::STATUS_SENDING,
            'from' => 'noreply@example.test',
            'to' => 'recipient@example.test',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $forbiddenCase->getId(),
        ]);

        $getSendServiceMethod = new ReflectionMethod($emailRecordService, 'getSendService');
        /** @var SendService $boundSendService */
        $boundSendService = $getSendServiceMethod->invoke($emailRecordService);
        $boundSendService->send($createdEmail, $senderFetched);

        $this->assertNull(
            $capturedReplyTo,
            'A4: Services\Email::getSendService() must bind requesting user ACL and not leak forbidden parent replyToAddress.'
        );
        $forbiddenCaseNotes = $em->getRDBRepositoryByClass(Note::class)
            ->where([
                'type' => Note::TYPE_EMAIL_SENT,
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => $forbiddenCase->getId(),
                'relatedId' => $createdEmail->getId(),
            ])
            ->count();
        $this->assertSame(
            0,
            $forbiddenCaseNotes,
            'A4: Services\Email::getSendService() must not inject EmailSent note into unreadable parent stream.'
        );

        // A3: Portal user ACL and Language in Record\ServiceFactory::createForUser & Export\Factory::createForUser.
        /** @var User $portalUserFetched */
        $portalUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($portalUser->getId());

        $portalCaseService = $recordServiceFactory->createForUser(CaseObj::ENTITY_TYPE, $portalUserFetched);
        $aclProp = new ReflectionProperty($portalCaseService, 'acl');
        $serviceAcl = $aclProp->getValue($portalCaseService);
        $this->assertInstanceOf(
            PortalAcl::class,
            $serviceAcl,
            'A3: Record\ServiceFactory::createForUser() must resolve PortalAcl for portal users.'
        );
        $this->assertFalse(
            $serviceAcl->checkScope(CaseObj::ENTITY_TYPE, Table::ACTION_READ),
            'A3: PortalAcl must enforce PortalRole denial on Case.'
        );

        $exportFactory = $realFactory->create(ExportFactory::class);
        $portalExport = $exportFactory->createForUser($portalUserFetched);
        $exportAclProp = new ReflectionProperty($portalExport, 'acl');
        $exportProcFactoryProp = new ReflectionProperty($portalExport, 'processorFactory');
        $procFactory = $exportProcFactoryProp->getValue($portalExport);
        /** @var BindingContainer $procBinding */
        $procBinding = (new ReflectionProperty($procFactory, 'bindingContainer'))->getValue($procFactory);
        $this->assertInstanceOf(
            PortalAcl::class,
            $exportAclProp->getValue($portalExport),
            'A3: Export\Factory::createForUser() must resolve PortalAcl for portal users.'
        );
        $this->assertInstanceOf(
            PortalLanguage::class,
            $procBinding->getByInterface(\Espo\Core\Utils\Language::class)->getValue(),
            'A3: Export\Factory::createForUser() must bind Portal\Utils\Language for portal users.'
        );
        $this->assertInstanceOf(
            \Espo\Entities\Preferences::class,
            $procBinding->getByInterface(\Espo\Entities\Preferences::class)->getValue(),
            'A3: Export\Factory::createForUser() must unconditionally bind Preferences.'
        );

        // A5a: SendService::getUserSmtpParams() must return null for inactive user.
        $sendService = $realFactory->create(SendService::class);
        $this->assertNull(
            $sendService->getUserSmtpParams($inactiveSmtpUser->getId()),
            'A5: SendService::getUserSmtpParams() must not return personal SMTP credentials for inactive user.'
        );

        // A5b: Htmlizer allows TYPE_ONLY_ADMIN link ('roles') for Admin but still blocks it for regular user.
        $htmlizerFactory = $realFactory->create(HtmlizerFactory::class);
        /** @var User $adminFetched */
        $adminFetched = $em->getRDBRepositoryByClass(User::class)->getById($adminUser->getId());
        /** @var User $targetRoleUserFetched */
        $targetRoleUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($targetRoleUser->getId());

        $adminHtml = $htmlizerFactory->createForUser($adminFetched)
            ->render($targetRoleUserFetched, '{{#each roles}}{{name}}{{/each}}', null, false);
        $this->assertStringContainsString(
            'AUDIT_ADMIN_VISIBLE_ROLE',
            $adminHtml,
            'A5: Admin Htmlizer must be able to render TYPE_ONLY_ADMIN links like User.roles.'
        );

        $regularHtml = $htmlizerFactory->createForUser($senderFetched)
            ->render($targetRoleUserFetched, '{{#each roles}}{{name}}{{/each}}', null, false);
        $this->assertStringNotContainsString(
            'AUDIT_ADMIN_VISIBLE_ROLE',
            $regularHtml,
            'A5: Non-admin Htmlizer must still block TYPE_ONLY_ADMIN links like User.roles.'
        );
    }

    public function testScheduledEmailModifiedBySpoofAndCheckFromAddressAndSendServiceHardening(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('outboundEmailFromAddress', 'noreply@example.test');
        $configWriter->set('outboundEmailIsShared', true);
        $configWriter->set('smtpServer', 'smtp.example.test');
        $configWriter->set('siteUrl', 'https://crm.example.test');
        $configWriter->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $adminUser = $this->createUser([
            'userName' => 'sched_hijack_admin',
            'type' => User::TYPE_ADMIN,
            'emailAddress' => 'admin-private@example.test',
        ], []);

        $lowPrivNoCreate = $this->createUser([
            'userName' => 'sched_hijack_nocreate',
            'emailAddress' => 'low-nocreate@example.test',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $lowPrivWithImport = $this->createUser([
            'userName' => 'sched_hijack_import',
            'emailAddress' => 'low-import@example.test',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                'Import' => true,
            ],
        ]);

        $lowPrivStandard = $this->createUser([
            'userName' => 'sched_hijack_std',
            'emailAddress' => 'low-std@example.test',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $deletedModifier = $this->createUser([
            'userName' => 'sched_hijack_deleted_mod',
            'emailAddress' => 'deleted-mod@example.test',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $em->removeEntity($deletedModifier);

        $pastSendAt = gmdate('Y-m-d H:i:s', time() - 180);

        // 1a. Admin created draft, then lowPrivNoCreate modified & scheduled it -> must NOT send as admin!
        $hijackedNoCreate = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Hijacked Draft NoCreate',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'victim1@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $hijackedNoCreate->set('sendAt', $pastSendAt);
        $em->saveEntity($hijackedNoCreate, [
            SaveOption::MODIFIED_BY_ID => $lowPrivNoCreate->getId(),
        ]);
        $this->assertSame($lowPrivNoCreate->getId(), $hijackedNoCreate->get('modifiedById'));

        // 1b. Admin created draft with admin's private from, lowPrivStandard modified & scheduled it ->
        // must NOT send as admin or spoof admin-private@example.test via shared system SMTP!
        $hijackedSpoofFrom = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Hijacked Draft Spoof From',
            'status' => Email::STATUS_DRAFT,
            'from' => 'admin-private@example.test',
            'to' => 'victim2@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $hijackedSpoofFrom->set('sendAt', $pastSendAt);
        $em->saveEntity($hijackedSpoofFrom, [
            SaveOption::MODIFIED_BY_ID => $lowPrivStandard->getId(),
        ]);
        $this->assertSame($lowPrivStandard->getId(), $hijackedSpoofFrom->get('modifiedById'));

        // 1c. Admin created draft, deleted human user modified it -> must NOT fall back to admin createdById!
        $hijackedDeletedMod = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Hijacked Draft Deleted Modifier',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'victim3@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $hijackedDeletedMod->set('sendAt', $pastSendAt);
        $em->saveEntity($hijackedDeletedMod, [
            SaveOption::MODIFIED_BY_ID => $deletedModifier->getId(),
        ]);
        $this->assertSame($deletedModifier->getId(), $hijackedDeletedMod->get('modifiedById'));

        // 1d. Positive control: lowPrivStandard created draft, system touched modifiedById -> must fall back to creator & send!
        $systemTouchedValid = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'System Touched Valid Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => 'low-std@example.test',
            'to' => 'legit@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $lowPrivStandard->getId(),
        ]);
        $systemTouchedValid->set('sendAt', $pastSendAt);
        $em->saveEntity($systemTouchedValid, [
            SaveOption::MODIFIED_BY_ID => 'system',
        ]);
        $this->assertSame('system', $systemTouchedValid->get('modifiedById'));

        // Run SendScheduledEmails under genuine system background user context.
        $this->authenticate(null);
        $sentIds = [];
        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withSmtpParams')->willReturnSelf();
        $mailSender->method('withParams')->willReturnSelf();
        $mailSender->method('withMessageContainer')->willReturnSelf();
        $mailSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$sentIds): void {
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

        $realFactory->createWith(SendScheduledEmails::class, [
            'injectableFactory' => $factoryProxy,
        ])->run();

        $em = $this->getEntityManager();
        $em->refreshEntity($hijackedNoCreate);
        $em->refreshEntity($hijackedSpoofFrom);
        $em->refreshEntity($hijackedDeletedMod);
        $em->refreshEntity($systemTouchedValid);

        $this->assertSame(
            [$systemTouchedValid->getId()],
            $sentIds,
            'SendScheduledEmails must authorize non-system modifiedById (blocking no-create, spoofed-from, and deleted modifiers) while falling back to createdById for system modifier.'
        );

        $this->assertSame(Email::STATUS_DRAFT, $hijackedNoCreate->getStatus());
        $this->assertNull($hijackedNoCreate->getSendAt());
        $this->assertSame(
            $lowPrivNoCreate->getId(),
            $hijackedNoCreate->get('modifiedById'),
            'processFail() must preserve human modifiedById rather than overwriting it with system.'
        );

        $this->assertSame(Email::STATUS_DRAFT, $hijackedSpoofFrom->getStatus());
        $this->assertNull($hijackedSpoofFrom->getSendAt());
        $this->assertSame(
            $lowPrivStandard->getId(),
            $hijackedSpoofFrom->get('modifiedById'),
            'processFail() must preserve human modifiedById after spoofed-from rejection.'
        );

        $this->assertSame(Email::STATUS_DRAFT, $hijackedDeletedMod->getStatus());
        $this->assertNull($hijackedDeletedMod->getSendAt());
        $this->assertSame(Email::STATUS_SENT, $systemTouchedValid->getStatus());

        // 2. CheckFromAddress: unchanged unauthorized `from` on existing admin draft must be blocked on schedule/send.
        $adminDraftForSpoof = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Admin Draft For Unchanged From Check',
            'status' => Email::STATUS_DRAFT,
            'from' => 'admin-private@example.test',
            'to' => 'target@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);

        $this->authenticate('sched_hijack_std');
        $emailServiceStd = $this->getContainer()->getByClass(ServiceContainer::class)->get(Email::ENTITY_TYPE);

        $scheduleBlocked = false;
        try {
            $emailServiceStd->update(
                $adminDraftForSpoof->getId(),
                (object) ['sendAt' => gmdate('Y-m-d H:i:s', time() + 3600)],
                UpdateParams::create()
            );
        } catch (Forbidden) {
            $scheduleBlocked = true;
        }
        $this->assertTrue(
            $scheduleBlocked,
            'CheckFromAddress must block scheduling an existing draft whose unchanged from address is unauthorized for the acting user.'
        );

        $sendBlocked = false;
        try {
            $emailServiceStd->update(
                $adminDraftForSpoof->getId(),
                (object) ['status' => Email::STATUS_SENDING],
                UpdateParams::create()
            );
        } catch (Forbidden) {
            $sendBlocked = true;
        }
        $this->assertTrue(
            $sendBlocked,
            'CheckFromAddress must block sending an existing draft whose unchanged from address is unauthorized for the acting user.'
        );

        // Positive control: standard user CAN schedule a draft using shared system outbound address.
        $sharedSystemDraft = $emailServiceStd->create(
            (object) [
                'name' => 'Valid Shared System Scheduled Draft',
                'status' => Email::STATUS_DRAFT,
                'from' => 'noreply@example.test',
                'to' => 'customer@example.test',
                'sendAt' => gmdate('Y-m-d H:i:s', time() + 3600),
            ],
            CreateParams::create()
        )->getEntity();
        $this->assertSame('noreply@example.test', $sharedSystemDraft->getFromAddress());

        // 3. CheckFromAddress: Import scope must NOT bypass from validation for Draft/Sending, ONLY for Archived.
        $this->authenticate('sched_hijack_import');
        $emailServiceImport = $this->getContainer()->getByClass(ServiceContainer::class)->get(Email::ENTITY_TYPE);

        $importDraftSpoofBlocked = false;
        try {
            $emailServiceImport->create(
                (object) [
                    'name' => 'Import User Spoofed Draft',
                    'status' => Email::STATUS_DRAFT,
                    'from' => 'ceo-spoof@example.test',
                    'to' => 'victim@example.test',
                    'sendAt' => gmdate('Y-m-d H:i:s', time() + 3600),
                ],
                CreateParams::create()
            );
        } catch (Forbidden) {
            $importDraftSpoofBlocked = true;
        }
        $this->assertTrue(
            $importDraftSpoofBlocked,
            'CheckFromAddress must not allow Import scope to spoof from address on non-Archived Draft/Sending emails.'
        );

        $archivedEmail = $emailServiceImport->create(
            (object) [
                'name' => 'Legitimate Archived External Email',
                'status' => Email::STATUS_ARCHIVED,
                'from' => 'external-customer@example.test',
                'to' => 'low-import@example.test',
            ],
            CreateParams::create()
        )->getEntity();
        $this->assertSame(Email::STATUS_ARCHIVED, $archivedEmail->getStatus());

        // 4. SendService::send() direct check: shared system SMTP must reject spoofed from for non-admin user.
        $this->authenticate('sched_hijack_std');
        $em = $this->getEntityManager();
        /** @var User $stdUserLoaded */
        $stdUserLoaded = $em->getRDBRepositoryByClass(User::class)->getById($lowPrivStandard->getId());
        $directSpoofEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Direct SendService Spoof',
            'status' => Email::STATUS_SENDING,
            'from' => 'ceo-spoof@example.test',
            'to' => 'victim@example.test',
        ]);

        $directSendService = $this->getInjectableFactory()->createWith(SendService::class, [
            'emailSender' => $emailSender,
        ]);

        $directSpoofBlocked = false;
        try {
            $directSendService->send($directSpoofEmail, $stdUserLoaded);
        } catch (Forbidden) {
            $directSpoofBlocked = true;
        }
        $this->assertTrue(
            $directSpoofBlocked,
            'SendService::send() must throw Forbidden when a non-admin user sends with an unauthorized from address over shared system SMTP.'
        );
        $em->refreshEntity($directSpoofEmail);
        $this->assertSame(
            Email::STATUS_DRAFT,
            $directSpoofEmail->getStatus(),
            'SendService::send() must revert STATUS_SENDING back to Draft when throwing Forbidden.'
        );
    }

    public function testEmailRevertSendingKeepDirtyAttachmentLinkBypassAndSystemModifiedBy(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('outboundEmailIsShared', false);
        $configWriter->set('outboundEmailFromAddress', 'noreply@example.test');
        $configWriter->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();
        $adminUser = $this->createUser([
            'userName' => 'email_audit_b1_admin',
            'type' => User::TYPE_ADMIN,
            'emailAddress' => 'admin-private-att@example.test',
        ], []);

        $stdUser = $this->createUser([
            'userName' => 'email_audit_b1_std',
            'emailAddress' => 'b1-std@example.test',
        ], [
            'data' => [
                Email::ENTITY_TYPE => [
                    'create' => 'yes',
                    'read' => 'all',
                    'edit' => 'all',
                    'delete' => 'no',
                ],
            ],
        ]);

        $noCreateUser = $this->createUser([
            'userName' => 'email_audit_b1_nocreate',
            'emailAddress' => 'b1-nocreate@example.test',
        ], [
            'data' => [
                Email::ENTITY_TYPE => [
                    'create' => 'no',
                    'read' => 'all',
                    'edit' => 'all',
                    'delete' => 'no',
                ],
            ],
        ]);

        // 1. QA-92B-01: PUT /Email/{id} (Service::update with KEEP_DIRTY => true) transitioning Draft -> Sending
        //    must revert DB status back to Draft on both NoSmtp and BadRequest (empty To), not leave row stuck at Sending!
        $this->authenticate('email_audit_b1_std');
        $emailServiceStd = $this->getContainer()->getByClass(ServiceContainer::class)->get(Email::ENTITY_TYPE);

        $draftNoSmtp = $emailServiceStd->create(
            (object) [
                'name' => 'KeepDirty NoSmtp Draft',
                'status' => Email::STATUS_DRAFT,
                'from' => 'b1-std@example.test',
                'to' => 'recipient@example.test',
            ],
            CreateParams::create()
        )->getEntity();

        $noSmtpCaught = false;
        try {
            $emailServiceStd->update(
                $draftNoSmtp->getId(),
                (object) ['status' => Email::STATUS_SENDING],
                UpdateParams::create()
            );
        } catch (NoSmtp) {
            $noSmtpCaught = true;
        }
        $this->assertTrue($noSmtpCaught, 'Expected NoSmtp when outboundEmailIsShared=false and no user/group SMTP exists.');
        $reloadedNoSmtp = $this->getEntityManager()->getEntityById(Email::ENTITY_TYPE, $draftNoSmtp->getId());
        $this->assertNotNull($reloadedNoSmtp);
        $this->assertSame(
            Email::STATUS_DRAFT,
            $reloadedNoSmtp->getStatus(),
            'QA-92B-01: PUT /Email/{id} failing with NoSmtp under KEEP_DIRTY must revert DB status back to Draft.'
        );

        $draftEmptyTo = $emailServiceStd->create(
            (object) [
                'name' => 'KeepDirty Empty To Draft',
                'status' => Email::STATUS_DRAFT,
                'from' => 'b1-std@example.test',
            ],
            CreateParams::create()
        )->getEntity();

        $emptyToCaught = false;
        try {
            $emailServiceStd->update(
                $draftEmptyTo->getId(),
                (object) ['status' => Email::STATUS_SENDING],
                UpdateParams::create()
            );
        } catch (BadRequest) {
            $emptyToCaught = true;
        }
        $this->assertTrue($emptyToCaught, 'Expected BadRequest when sending draft with empty To address.');
        $reloadedEmptyTo = $this->getEntityManager()->getEntityById(Email::ENTITY_TYPE, $draftEmptyTo->getId());
        $this->assertNotNull($reloadedEmptyTo);
        $this->assertSame(
            Email::STATUS_DRAFT,
            $reloadedEmptyTo->getStatus(),
            'QA-92B-01: PUT /Email/{id} failing with empty To under KEEP_DIRTY must revert DB status back to Draft.'
        );

        // Enable shared system SMTP for QA-92B-02 and QA-92B-03 checks.
        $this->authenticate('email_audit_b1_admin');
        $configWriter2 = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter2->set('outboundEmailIsShared', true);
        $configWriter2->set('outboundEmailFromAddress', 'noreply@example.test');
        $configWriter2->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();
        $pastSendAt = gmdate('Y-m-d H:i:s', time() - 300);

        $adminPrivateDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Admin Private Scheduled Draft For Attachment Link',
            'status' => Email::STATUS_DRAFT,
            'from' => 'admin-private-att@example.test',
            'to' => 'victim-att1@example.test',
            'sendAt' => $pastSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);

        $adminSharedDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Admin Shared Scheduled Draft For Attachment Link',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'victim-att2@example.test',
            'sendAt' => $pastSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);

        $att1 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'evil1.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $noCreateUser->getId(),
        ]);

        $att2 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'evil2.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $noCreateUser->getId(),
        ]);

        // 2a. QA-92B-02: POST /Email/{draftId}/attachments on scheduled draft with unauthorized from must throw Forbidden.
        $this->authenticate('email_audit_b1_nocreate');
        $emailServiceNoCreate = $this->getContainer()->getByClass(ServiceContainer::class)->get(Email::ENTITY_TYPE);

        $privateLinkBlocked = false;
        try {
            $emailServiceNoCreate->link($adminPrivateDraft->getId(), 'attachments', $att1->getId());
        } catch (Forbidden) {
            $privateLinkBlocked = true;
        }
        $this->assertTrue(
            $privateLinkBlocked,
            'QA-92B-02: Linking attachment to scheduled draft with unauthorized from address must throw Forbidden.'
        );

        // 2b. QA-92B-02: Linking attachment to scheduled draft with shared system from must stamp email.modifiedById
        //     so SendScheduledEmails blocks it for Email.create=no user!
        $emailServiceNoCreate->link($adminSharedDraft->getId(), 'attachments', $att2->getId());

        $em = $this->getEntityManager();
        $reloadedSharedDraft = $em->getEntityById(Email::ENTITY_TYPE, $adminSharedDraft->getId());
        $this->assertNotNull($reloadedSharedDraft);
        $this->assertSame(
            $noCreateUser->getId(),
            $reloadedSharedDraft->get('modifiedById'),
            'QA-92B-02: POST /Email/{id}/attachments must stamp email.modifiedById with the acting human user.'
        );

        // 3. QA-92B-03: System-triggered saves (Repositories/Email reply parent propagation & Lead\ConvertService)
        //    must NOT overwrite a human modifiedById back to system or admin!
        $this->authenticate('email_audit_b1_admin');
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'B1 Reparent Account']);
        $parentEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Parent Email For Reply Propagation',
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'customer@example.test',
            'to' => 'noreply@example.test',
        ]);
        $replyDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Reply Scheduled Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'customer@example.test',
            'repliedId' => $parentEmail->getId(),
            'sendAt' => $pastSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $replyDraft->set('name', 'Reply Scheduled Draft Edited By LowPriv');
        $em->saveEntity($replyDraft, [SaveOption::MODIFIED_BY_ID => $noCreateUser->getId()]);
        $this->assertSame($noCreateUser->getId(), $replyDraft->get('modifiedById'));

        // Trigger Repositories/Email::afterSave() reply parent propagation under system context.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $parentEmailSys = $em->getEntityById(Email::ENTITY_TYPE, $parentEmail->getId());
        $this->assertNotNull($parentEmailSys);
        $parentEmailSys->setMultiple([
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
        ]);
        $em->saveEntity($parentEmailSys);

        $reloadedReplyDraft = $em->getEntityById(Email::ENTITY_TYPE, $replyDraft->getId());
        $this->assertNotNull($reloadedReplyDraft);
        $this->assertSame($account->getId(), $reloadedReplyDraft->get('parentId'));
        $this->assertSame(
            $noCreateUser->getId(),
            $reloadedReplyDraft->get('modifiedById'),
            'QA-92B-03: Repositories/Email reply parent propagation must preserve human modifiedById.'
        );

        // Trigger Lead\ConvertService reparenting under admin context -> must preserve low-priv modifiedById!
        $this->authenticate('email_audit_b1_admin');
        $em = $this->getEntityManager();
        $lead = $em->createEntity(Lead::ENTITY_TYPE, [
            'lastName' => 'ConvertModifiedByLead',
            'accountName' => 'Converted Account B1',
        ]);
        $leadDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Lead Scheduled Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'lead@example.test',
            'parentType' => Lead::ENTITY_TYPE,
            'parentId' => $lead->getId(),
            'sendAt' => $pastSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $leadDraft->set('name', 'Lead Scheduled Draft Edited By LowPriv');
        $em->saveEntity($leadDraft, [SaveOption::MODIFIED_BY_ID => $noCreateUser->getId()]);
        $this->assertSame($noCreateUser->getId(), $leadDraft->get('modifiedById'));

        $convertService = $this->getInjectableFactory()->create(LeadConvertService::class);
        $convertService->convert(
            $lead->getId(),
            LeadConvertValues::create()->with(Account::ENTITY_TYPE, (object) ['name' => 'Converted Account B1']),
            new LeadConvertParams(skipDuplicateCheck: true)
        );

        $reloadedLeadDraft = $em->getEntityById(Email::ENTITY_TYPE, $leadDraft->getId());
        $this->assertNotNull($reloadedLeadDraft);
        $this->assertSame(Account::ENTITY_TYPE, $reloadedLeadDraft->get('parentType'));
        $this->assertSame(
            $noCreateUser->getId(),
            $reloadedLeadDraft->get('modifiedById'),
            'QA-92B-03: Lead\\ConvertService email reparenting must preserve human modifiedById.'
        );

        // Trigger Case\AfterCreate recursive reply reparenting under admin -> must preserve low-priv modifiedById!
        $inboundForCase = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Inbound Email For Case AfterCreate',
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'customer-case@example.test',
            'to' => 'noreply@example.test',
        ]);
        $caseReplyDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Case Reply Scheduled Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'customer-case@example.test',
            'repliedId' => $inboundForCase->getId(),
            'sendAt' => $pastSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $caseReplyDraft->set('name', 'Case Reply Draft Hijacked');
        $em->saveEntity($caseReplyDraft, [SaveOption::MODIFIED_BY_ID => $noCreateUser->getId()]);
        $this->assertSame($noCreateUser->getId(), $caseReplyDraft->get('modifiedById'));

        $caseService = $this->getContainer()->getByClass(ServiceContainer::class)->get(CaseObj::ENTITY_TYPE);
        $createdCase = $caseService->create((object) [
            'name' => 'Case From Original Email',
            'originalEmailId' => $inboundForCase->getId(),
        ], CreateParams::create())->getEntity();

        $reloadedCaseReplyDraft = $em->getEntityById(Email::ENTITY_TYPE, $caseReplyDraft->getId());
        $this->assertNotNull($reloadedCaseReplyDraft);
        $this->assertSame($createdCase->getId(), $reloadedCaseReplyDraft->get('parentId'));
        $this->assertSame(
            $noCreateUser->getId(),
            $reloadedCaseReplyDraft->get('modifiedById'),
            'B1-R1-F1: Case\\AfterCreate reply reparenting must preserve human modifiedById.'
        );

        // Trigger InboxService group-folder move & Move to Trash under admin -> must preserve low-priv modifiedById!
        $groupFolder = $em->createEntity(GroupEmailFolder::ENTITY_TYPE, [
            'name' => 'Audit B1 Group Folder',
        ]);
        $groupFolderDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Group Folder Scheduled Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'customer-gf@example.test',
            'sendAt' => $pastSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $groupFolderDraft->set('name', 'Group Folder Draft Hijacked');
        $em->saveEntity($groupFolderDraft, [SaveOption::MODIFIED_BY_ID => $noCreateUser->getId()]);
        $this->assertSame($noCreateUser->getId(), $groupFolderDraft->get('modifiedById'));

        $inboxService = $this->getInjectableFactory()->create(InboxService::class);
        $inboxService->moveToFolder($groupFolderDraft->getId(), 'group:' . $groupFolder->getId());
        $inboxService->moveToTrash($groupFolderDraft->getId());

        $reloadedGroupDraft = $em->getEntityById(Email::ENTITY_TYPE, $groupFolderDraft->getId());
        $this->assertNotNull($reloadedGroupDraft);
        $this->assertSame(Email::GROUP_STATUS_FOLDER_TRASH, $reloadedGroupDraft->getGroupStatusFolder());
        $this->assertSame(
            $noCreateUser->getId(),
            $reloadedGroupDraft->get('modifiedById'),
            'B1-R1-F2: InboxService group-folder/trash triage must preserve human modifiedById.'
        );

        // B1-R2-F1: ServiceFactory::createForUser() while ApplicationState is Admin must NOT be overwritten
        // back to Admin by AttachmentsModifiedBy::afterRelate()!
        $adminSharedDraftForUser = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Admin Shared Draft For createForUser',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'victim-cfu@example.test',
            'sendAt' => $pastSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $att3 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'cfu.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $noCreateUser->getId(),
        ]);
        /** @var User $noCreateUserLoaded */
        $noCreateUserLoaded = $em->getRDBRepositoryByClass(User::class)->getById($noCreateUser->getId());
        $emailServiceForNoCreate = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->createForUser(Email::ENTITY_TYPE, $noCreateUserLoaded);
        $emailServiceForNoCreate->link($adminSharedDraftForUser->getId(), 'attachments', $att3->getId());

        $reloadedCfuDraft = $em->getEntityById(Email::ENTITY_TYPE, $adminSharedDraftForUser->getId());
        $this->assertNotNull($reloadedCfuDraft);
        $this->assertSame(
            $noCreateUser->getId(),
            $reloadedCfuDraft->get('modifiedById'),
            'B1-R2-F1: createForUser()->link() under Admin ApplicationState must keep bound user modifiedById (not overwrite with Admin).'
        );

        // B1-R2-F2: Link and unlink of outgoing content relations on STATUS_SENDING email must throw Forbidden.
        $sendingEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'In-Flight Sending Email',
            'status' => Email::STATUS_SENDING,
            'from' => 'noreply@example.test',
            'to' => 'victim-sending@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $prelinkedAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'legit.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $sendingEmail->getId(),
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $noCreateUser->getId(),
        ]);
        $att4 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'injected-while-sending.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $noCreateUser->getId(),
        ]);

        $linkWhileSendingBlocked = false;
        try {
            $emailServiceForNoCreate->link($sendingEmail->getId(), 'attachments', $att4->getId());
        } catch (Forbidden) {
            $linkWhileSendingBlocked = true;
        }
        $this->assertTrue(
            $linkWhileSendingBlocked,
            'B1-R2-F2: Linking attachment to an email in STATUS_SENDING must throw Forbidden.'
        );
        $em->refreshEntity($att4);
        $this->assertNull($att4->get('parentId'), 'B1-R2-F2: Denied link during STATUS_SENDING must leave attachment unlinked.');

        $unlinkWhileSendingBlocked = false;
        try {
            $emailServiceForNoCreate->unlink($sendingEmail->getId(), 'attachments', $prelinkedAtt->getId());
        } catch (Forbidden) {
            $unlinkWhileSendingBlocked = true;
        }
        $this->assertTrue(
            $unlinkWhileSendingBlocked,
            'B1-R2-F2: Unlinking attachment from an email in STATUS_SENDING must throw Forbidden.'
        );
        $em->refreshEntity($prelinkedAtt);
        $this->assertSame($sendingEmail->getId(), $prelinkedAtt->get('parentId'), 'B1-R2-F2: Denied unlink during STATUS_SENDING must keep attachment linked.');

        // Verify SendScheduledEmails blocks all 6 hijacked drafts.
        $this->authenticate(null);
        $sentIds = [];
        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withSmtpParams')->willReturnSelf();
        $mailSender->method('withParams')->willReturnSelf();
        $mailSender->method('withMessageContainer')->willReturnSelf();
        $mailSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$sentIds): void {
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

        $realFactory->createWith(SendScheduledEmails::class, [
            'injectableFactory' => $factoryProxy,
        ])->run();

        $this->assertNotContains($adminSharedDraft->getId(), $sentIds, 'QA-92B-02: Draft with attachment linked by create=no user must not send.');
        $this->assertNotContains($replyDraft->getId(), $sentIds, 'QA-92B-03: Reply draft modified by create=no user must not send after parent propagation.');
        $this->assertNotContains($leadDraft->getId(), $sentIds, 'QA-92B-03: Lead draft modified by create=no user must not send after lead conversion.');
        $this->assertNotContains($caseReplyDraft->getId(), $sentIds, 'B1-R1-F1: Reply draft modified by create=no user must not send after Case\\AfterCreate reparenting.');
        $this->assertNotContains($groupFolderDraft->getId(), $sentIds, 'B1-R1-F2: Group folder draft moved to trash by admin must not send.');
        $this->assertNotContains($adminSharedDraftForUser->getId(), $sentIds, 'B1-R2-F1: Draft linked via createForUser() by create=no user under Admin session must not send.');
    }
}
