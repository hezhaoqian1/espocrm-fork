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

use Espo\Classes\FieldDuplicators\AttachmentMultiple as AttachmentMultipleDuplicator;
use Espo\Classes\FieldDuplicators\File as FileDuplicator;
use Espo\Classes\Jobs\SendScheduledEmails;
use Espo\Classes\RecordHooks\Email\BeforeLink;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Error as EspoError;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Field\DateTime as FieldDateTime;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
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
use Espo\Core\MassAction\Data as MassActionData;
use Espo\Core\MassAction\MassActionFactory;
use Espo\Core\MassAction\Params as MassActionParams;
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
use Espo\Entities\EmailAddress;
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
use Espo\EntryPoints\Image as ImageEntryPoint;
use Espo\Hooks\Attachment\RemoveFile;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Tools\Lead\Convert\Params as LeadConvertParams;
use Espo\Modules\Crm\Tools\Lead\Convert\Values as LeadConvertValues;
use Espo\Modules\Crm\Tools\Lead\ConvertService as LeadConvertService;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Classes\RecordHooks\Email\BeforeUpdate as EmailBeforeUpdate;
use Espo\Tools\Attachment\FieldData as AttachmentFieldData;
use Espo\Tools\Attachment\Service as AttachmentToolService;
use Espo\Tools\Attachment\UploadService;
use Espo\Tools\Email\InboxService;
use Espo\Tools\Email\SendService;
use Espo\Tools\Email\Service as EmailToolService;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\MassUpdate\Data as MassUpdateData;
use Espo\Tools\MassUpdate\Processor as MassUpdateProcessor;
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

                $wrapperRevertOnError = true;
                $wrapper = $this->createMock(SendService::class);
                $wrapper->method('withRevertOnError')->willReturnCallback(
                    static function (bool $revertOnError) use ($wrapper, &$wrapperRevertOnError): SendService {
                        $wrapperRevertOnError = $revertOnError;

                        return $wrapper;
                    }
                );
                $wrapper->method('send')->willReturnCallback(
                    static function (Email $email, ?User $user = null) use (
                        $realSendService,
                        $emailPostSaveFail,
                        $emailTypeError,
                        &$wrapperRevertOnError,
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

                        $realSendService->withRevertOnError($wrapperRevertOnError)->send($email, $user);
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
            ->where([
                'userId' => $senderUser->getId(),
                'message*' => '%/#Email/view/' . $emailRealSmtpFail->getId() . '%',
            ])
            ->findOne();
        $this->assertNotNull(
            $smtpFailNotif,
            'A2c: Real SMTP failure must create couldNotSentScheduledEmail failure notification referencing the email.'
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

    public function testEmailLinkTransactionNullStatusScheduledSendConcurrencyAndAttachmentMutationBypass(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('outboundEmailFromAddress', 'noreply@example.test');
        $configWriter->set('outboundEmailIsShared', true);
        $configWriter->set('smtpServer', 'smtp.example.test');
        $configWriter->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $adminUser = $this->createUser([
            'userName' => 'b1b_admin',
            'type' => User::TYPE_ADMIN,
            'emailAddress' => 'b1b-admin@example.test',
        ], []);

        $teamEditor = $this->createUser([
            'userName' => 'b1b_editor',
            'emailAddress' => 'b1b-editor@example.test',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        $noEmailEditUser = $this->createUser([
            'userName' => 'b1b_no_email_edit',
            'emailAddress' => 'b1b-no-edit@example.test',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        $pastSendAt = gmdate('Y-m-d H:i:s', time() - 120);
        $futureSendAt = gmdate('Y-m-d H:i:s', time() + 3600);

        // =====================================================================
        // Finding 3: SQL `NULL <> 'Sending'` three-valued logic trap in BeforeLink.
        // Linking an attachment to an Email row whose DB status is NULL must still stamp modifiedById!
        // =====================================================================
        $nullStatusEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Null Status Email',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'dest-null@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
            SaveOption::MODIFIED_BY_ID => $adminUser->getId(),
        ]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Email::ENTITY_TYPE)
                ->set(['status' => null, 'modifiedById' => $adminUser->getId()])
                ->where([Attribute::ID => $nullStatusEmail->getId()])
                ->build()
        );

        $nullAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'null-status.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);

        $this->authenticate('b1b_editor', password: '1');
        $editorEmailService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Email::class);
        $editorEmailService->link($nullStatusEmail->getId(), 'attachments', $nullAtt->getId());

        $this->authenticate(null);
        $em = $this->getEntityManager();
        $reloadedNullStatus = $em->getEntityById(Email::ENTITY_TYPE, $nullStatusEmail->getId());
        $this->assertNotNull($reloadedNullStatus);
        $this->assertSame(
            $teamEditor->getId(),
            $reloadedNullStatus->get('modifiedById'),
            'Finding 3: Linking to an Email with status=NULL must still stamp modifiedById.'
        );

        // =====================================================================
        // Finding 1a: BeforeLink must perform FOR UPDATE current read of DB status/sendAt/from
        // so concurrent Admin scheduling cannot be bypassed using a stale in-memory snapshot.
        // =====================================================================
        $toctouDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'TOCTOU Unscheduled Then Scheduled',
            'status' => Email::STATUS_DRAFT,
            'from' => 'b1b-admin@example.test',
            'to' => 'dest-toctou@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $toctouAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'toctou.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);

        // Load stale snapshot in memory BEFORE Admin sets sendAt in DB.
        $this->authenticate('b1b_editor', password: '1');
        $staleSnapshot = $this->getEntityManager()->getEntityById(Email::ENTITY_TYPE, $toctouDraft->getId());
        $this->assertInstanceOf(Email::class, $staleSnapshot);
        $this->assertNull($staleSnapshot->getSendAt());

        // Concurrently schedule the draft in DB behind the stale snapshot's back.
        $this->getEntityManager()->getQueryExecutor()->execute(
            $this->getEntityManager()->getQueryBuilder()
                ->update()
                ->in(Email::ENTITY_TYPE)
                ->set(['sendAt' => $futureSendAt, 'modifiedById' => $adminUser->getId()])
                ->where([Attribute::ID => $toctouDraft->getId()])
                ->build()
        );

        $beforeLink = $this->getInjectableFactory()->create(BeforeLink::class);
        $toctouBlocked = false;
        try {
            $beforeLink->process($staleSnapshot, 'attachments', $toctouAtt);
        } catch (Forbidden) {
            $toctouBlocked = true;
        }
        $this->assertTrue(
            $toctouBlocked,
            'Finding 1a: BeforeLink must inspect fresh FOR UPDATE DB state and reject unauthorized from on concurrently scheduled Draft.'
        );

        // =====================================================================
        // Finding 1b: No-op link() (already linked MANY_MANY toEmailAddresses) must NOT leak
        // WeakMap suppression into subsequent direct relate() calls on the same Email.
        // =====================================================================
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $noopDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Noop Link WeakMap Check',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'noop-initial@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $attNoop1 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'noop-att1.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $noopDraft->getId(),
            'field' => 'attachments',
        ]);
        $attNoop2 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'noop-att2.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $noopDraft->getId(),
            'field' => 'attachments',
        ]);
        $em->getRelation($noopDraft, 'attachments')->relate($attNoop1);

        $this->authenticate('b1b_admin', password: '1');
        $adminEmailService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Email::class);
        // Second link of already-linked $attNoop1 is a no-op inside RDBRelation::relate() (afterRelate not fired).
        $adminEmailService->link($noopDraft->getId(), 'attachments', $attNoop1->getId());

        // Reset modifiedById to teamEditor in DB, then directly relate $attNoop2 as admin -> must stamp admin!
        $this->getEntityManager()->getQueryExecutor()->execute(
            $this->getEntityManager()->getQueryBuilder()
                ->update()
                ->in(Email::ENTITY_TYPE)
                ->set(['modifiedById' => $teamEditor->getId()])
                ->where([Attribute::ID => $noopDraft->getId()])
                ->build()
        );
        $noopLoaded = $this->getEntityManager()->getEntityById(Email::ENTITY_TYPE, $noopDraft->getId());
        $this->assertInstanceOf(Email::class, $noopLoaded);

        // Verify scoped cleanup also clears unconsumed system-user marks on the exact same Entity object instance.
        \Espo\Hooks\Email\AttachmentsModifiedBy::beginBeforeLinkScope();
        try {
            \Espo\Hooks\Email\AttachmentsModifiedBy::markLinkHandledByBeforeLink($noopLoaded, 'attachments', null);
        } finally {
            \Espo\Hooks\Email\AttachmentsModifiedBy::endBeforeLinkScope();
        }
        $this->getEntityManager()->getRelation($noopLoaded, 'attachments')->relate($attNoop2);

        $reloadedNoop = $this->getEntityManager()->getEntityById(Email::ENTITY_TYPE, $noopDraft->getId());
        $this->assertNotNull($reloadedNoop);
        $this->assertSame(
            $adminUser->getId(),
            $reloadedNoop->get('modifiedById'),
            'Finding 1b: No-op Service::link() and scoped WeakMap cleanup must not suppress subsequent direct relate().'
        );

        // =====================================================================
        // Finding 2a & 2b:
        // - Direct SendService::send() revert on due scheduled Sending email must clear sendAt=null atomically.
        // - SendScheduledEmails::run() must keep status='Sending' until processFail() atomically reverts
        //   status='Draft' + sendAt=null, and processFail() must NEVER wipe a user's newly rescheduled future sendAt.
        // =====================================================================
        $this->authenticate(null);
        $em = $this->getEntityManager();

        $directDueEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Direct SendService Due Scheduled Revert',
            'status' => Email::STATUS_SENDING,
            'from' => 'b1b-admin@example.test',
            'to' => 'dest-direct-due@example.test',
            'sendAt' => $pastSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $failingDirectSender = $this->createMock(MailSender::class);
        $failingDirectSender->method('withSmtpParams')->willReturnSelf();
        $failingDirectSender->method('withParams')->willReturnSelf();
        $failingDirectSender->method('withMessageContainer')->willReturnSelf();
        $failingDirectSender->method('send')->willThrowException(new RuntimeException('Direct SMTP down'));
        $failingDirectEmailSender = $this->createMock(EmailSender::class);
        $failingDirectEmailSender->method('create')->willReturn($failingDirectSender);

        $fetchedAdmin = $em->getRDBRepositoryByClass(User::class)->getById($adminUser->getId());
        $this->assertInstanceOf(User::class, $fetchedAdmin);

        $directSendService = $this->getInjectableFactory()->createWith(SendService::class, [
            'emailSender' => $failingDirectEmailSender,
        ]);
        $directThrew = false;
        try {
            $directSendService->send($directDueEmail, $fetchedAdmin);
        } catch (EspoError) {
            $directThrew = true;
        }
        $this->assertTrue($directThrew);
        $em->refreshEntity($directDueEmail);
        $this->assertSame(Email::STATUS_DRAFT, $directDueEmail->getStatus());
        $this->assertNull(
            $directDueEmail->getSendAt(),
            'Finding 2a: Direct SendService::revertSendingToDraft() on a due scheduled email must atomically clear sendAt.'
        );

        // Finding 2b: During SendScheduledEmails::run() failure, DB stays Sending inside send() and processFail()
        // never clobbers a newly rescheduled future Draft.
        $rescheduledDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Rescheduled Future Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => 'b1b-admin@example.test',
            'to' => 'dest-resched@example.test',
            'sendAt' => $futureSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $schedJob = $this->getInjectableFactory()->create(SendScheduledEmails::class);
        $processFailMethod = new ReflectionMethod($schedJob, 'processFail');
        $processFailMethod->invoke($schedJob, $rescheduledDraft);

        $em->refreshEntity($rescheduledDraft);
        $this->assertSame(
            $futureSendAt,
            $rescheduledDraft->getSendAt()?->toString(),
            'Finding 2b: SendScheduledEmails::processFail() must NOT wipe sendAt on an already-Draft rescheduled email.'
        );

        // Verify SendScheduledEmails::run() still reverts a genuine Sending failure cleanly and sends notification.
        $schedFailEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Scheduled Fail Atomic Revert',
            'status' => Email::STATUS_DRAFT,
            'from' => 'b1b-admin@example.test',
            'to' => 'dest-sched-fail@example.test',
            'sendAt' => $pastSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $statusSeenWhenSendThrew = null;
        $realFactory = $this->getInjectableFactory();
        $factoryProxy = $this->createMock(InjectableFactory::class);
        $factoryProxy->method('createWithBinding')->willReturnCallback(
            static function (string $className, BindingContainer $binding) use (
                $realFactory,
                $failingDirectEmailSender,
                $em,
                $schedFailEmail,
                &$statusSeenWhenSendThrew
            ): object {
                $realSend = $realFactory->createWith($className, ['emailSender' => $failingDirectEmailSender], $binding);

                return new class ($realSend, $em, $schedFailEmail->getId(), $statusSeenWhenSendThrew) extends SendService {
                    private SendService $inner;
                    private EntityManager $emRef;
                    private string $targetId;
                    private mixed $capturedStatus;

                    public function __construct(SendService $inner, EntityManager $em, string $targetId, mixed &$capturedStatus)
                    {
                        $this->inner = $inner;
                        $this->emRef = $em;
                        $this->targetId = $targetId;
                        $this->capturedStatus = &$capturedStatus;
                    }

                    public function withRevertOnError(bool $revertOnError): self
                    {
                        $clone = clone $this;
                        $clone->inner = $this->inner->withRevertOnError($revertOnError);

                        return $clone;
                    }

                    public function send(Email $entity, ?User $user = null): void
                    {
                        try {
                            $this->inner->send($entity, $user);
                        } catch (\Throwable $e) {
                            if ($entity->getId() === $this->targetId) {
                                $row = $this->emRef->getEntityById(Email::ENTITY_TYPE, $this->targetId);
                                $this->capturedStatus = $row?->getStatus();
                            }

                            throw $e;
                        }
                    }
                };
            }
        );

        $realFactory->createWith(SendScheduledEmails::class, [
            'injectableFactory' => $factoryProxy,
        ])->run();

        $this->assertSame(
            Email::STATUS_SENDING,
            $statusSeenWhenSendThrew,
            'Finding 2b: SendScheduledEmails must keep DB status=Sending until processFail() atomically reverts status+sendAt.'
        );
        $em->refreshEntity($schedFailEmail);
        $this->assertSame(Email::STATUS_DRAFT, $schedFailEmail->getStatus());
        $this->assertNull($schedFailEmail->getSendAt());
        $schedFailNotif = $em->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $adminUser->getId(),
                'message*' => '%/#Email/view/' . $schedFailEmail->getId() . '%',
            ])
            ->findOne();
        $this->assertNotNull(
            $schedFailNotif,
            'Finding 2b (L2): SendScheduledEmails::processFail() must create failure notification referencing the failed email.'
        );

        // =====================================================================
        // BUG-48 (QA HIGH): Attachment direct PUT/DELETE/uploadChunk & isBeingUploaded bypasses!
        // =====================================================================
        $beingUploadedAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'chunked.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'field' => 'attachments',
            'isBeingUploaded' => true,
            'storage' => EspoUploadDir::NAME,
            'size' => 100,
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);
        $beingUploadedInline = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'inline-chunked.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'relatedType' => Email::ENTITY_TYPE,
            'field' => 'body',
            'isBeingUploaded' => true,
            'storage' => EspoUploadDir::NAME,
            'size' => 100,
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);

        $targetDraftForUpload = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Draft For Incomplete Upload Check',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'dest-up@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);

        $this->authenticate('b1b_editor', password: '1');
        $editorEmailService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Email::class);

        // 1. Linking an isBeingUploaded=true attachment via POST /Email/{id}/attachments must throw Forbidden.
        $linkBeingUploadedBlocked = false;
        try {
            $editorEmailService->link($targetDraftForUpload->getId(), 'attachments', $beingUploadedAtt->getId());
        } catch (Forbidden) {
            $linkBeingUploadedBlocked = true;
        }
        $this->assertTrue(
            $linkBeingUploadedBlocked,
            'BUG-48: LinkCheck must reject linking an attachment with isBeingUploaded=true.'
        );

        // 2. Embedding an isBeingUploaded=true inline attachment in Email.body must throw Forbidden.
        $inlineBeingUploadedBlocked = false;
        try {
            $editorEmailService->update($targetDraftForUpload->getId(), (object) [
                'isHtml' => true,
                'body' => '<img src="?entryPoint=attachment&amp;id=' . $beingUploadedInline->getId() . '">',
            ], UpdateParams::create());
        } catch (Forbidden) {
            $inlineBeingUploadedBlocked = true;
        }
        $this->assertTrue(
            $inlineBeingUploadedBlocked,
            'BUG-48: BodyCheck must reject embedding an inline attachment with isBeingUploaded=true.'
        );

        // 3. uploadChunk() on an attachment already linked to an Email must throw Forbidden.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $linkedChunkAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'already-linked-chunk.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $targetDraftForUpload->getId(),
            'field' => 'attachments',
            'isBeingUploaded' => true,
            'storage' => EspoUploadDir::NAME,
            'size' => 100,
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);

        $this->authenticate('b1b_editor', password: '1');
        $uploadService = $this->getInjectableFactory()->create(UploadService::class);
        $chunkBlocked = false;
        try {
            $uploadService->uploadChunk($linkedChunkAtt->getId(), 'data:text/plain;base64,' . base64_encode('evil'));
        } catch (Forbidden) {
            $chunkBlocked = true;
        }
        $this->assertTrue(
            $chunkBlocked,
            'BUG-48: UploadService::uploadChunk() must reject attachments already bound to a parent/related record.'
        );

        // 4. PUT /Attachment/{id} and DELETE /Attachment/{id} on Email-bound attachments (parentType AND relatedType):
        //    - User with Attachment: edit/delete=own but NO Email: edit must be denied (Forbidden).
        //    - User with Email: edit on scheduled Draft with unauthorized from must be denied (Forbidden).
        //    - User with Email: edit on STATUS_SENDING Email must be denied (Forbidden).
        //    - User with Email: edit on authorized scheduled Draft succeeds, filters field/role/global, and stamps Email.modifiedById!
        $this->authenticate(null);
        $em = $this->getEntityManager();

        $adminOnlyScheduled = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Admin Only Scheduled Email For Attachment Guard',
            'status' => Email::STATUS_DRAFT,
            'from' => 'b1b-admin@example.test',
            'to' => 'dest-att-guard@example.test',
            'sendAt' => $futureSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $noEditUserAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'no-edit-owner.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $adminOnlyScheduled->getId(),
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $noEmailEditUser->getId(),
        ]);
        $noEditUserInlineAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'no-edit-inline.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $adminOnlyScheduled->getId(),
            'field' => 'body',
        ], [
            SaveOption::CREATED_BY_ID => $noEmailEditUser->getId(),
        ]);

        // 4a. User without Email:edit cannot PUT or DELETE attachments bound to Email (via parent OR related).
        $this->authenticate('b1b_no_email_edit', password: '1');
        $noEditAttService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class);

        foreach ([$noEditUserAtt, $noEditUserInlineAtt] as $boundAtt) {
            $putDenied = false;
            try {
                $noEditAttService->update($boundAtt->getId(), (object) ['name' => 'tampered.exe'], UpdateParams::create());
            } catch (Forbidden) {
                $putDenied = true;
            }
            $this->assertTrue($putDenied, 'BUG-48: PUT /Attachment/{id} without Email edit access must throw Forbidden.');

            $delDenied = false;
            try {
                $noEditAttService->delete($boundAtt->getId());
            } catch (Forbidden) {
                $delDenied = true;
            }
            $this->assertTrue($delDenied, 'BUG-48: DELETE /Attachment/{id} without Email edit access must throw Forbidden.');
        }

        // 4b. User WITH Email:edit cannot PUT or DELETE attachment on scheduled Draft with unauthorized from address.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $editorUnauthAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'editor-unauth.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $adminOnlyScheduled->getId(),
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);

        $this->authenticate('b1b_editor', password: '1');
        $editorAttService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class);

        $unauthFromPutDenied = false;
        try {
            $editorAttService->update($editorUnauthAtt->getId(), (object) ['name' => 'spoof.pdf'], UpdateParams::create());
        } catch (Forbidden) {
            $unauthFromPutDenied = true;
        }
        $this->assertTrue($unauthFromPutDenied, 'BUG-48: PUT /Attachment/{id} on scheduled Draft with unauthorized from must throw Forbidden.');

        $unauthFromDelDenied = false;
        try {
            $editorAttService->delete($editorUnauthAtt->getId());
        } catch (Forbidden) {
            $unauthFromDelDenied = true;
        }
        $this->assertTrue($unauthFromDelDenied, 'BUG-48: DELETE /Attachment/{id} on scheduled Draft with unauthorized from must throw Forbidden.');

        // 4c. User WITH Email:edit cannot PUT or DELETE attachment on STATUS_SENDING Email.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $sendingForAtt = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Sending Email For Attachment Guard',
            'status' => Email::STATUS_SENDING,
            'from' => 'noreply@example.test',
            'to' => 'dest-sending-att@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $sendingAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'sending-bound.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $sendingForAtt->getId(),
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);

        $this->authenticate('b1b_editor', password: '1');
        $editorAttService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class);

        $sendingPutDenied = false;
        try {
            $editorAttService->update($sendingAtt->getId(), (object) ['name' => 'changed.txt'], UpdateParams::create());
        } catch (Forbidden) {
            $sendingPutDenied = true;
        }
        $this->assertTrue($sendingPutDenied, 'BUG-48: PUT /Attachment/{id} on STATUS_SENDING email must throw Forbidden.');

        $sendingDelDenied = false;
        try {
            $editorAttService->delete($sendingAtt->getId());
        } catch (Forbidden) {
            $sendingDelDenied = true;
        }
        $this->assertTrue($sendingDelDenied, 'BUG-48: DELETE /Attachment/{id} on STATUS_SENDING email must throw Forbidden.');

        // 4d. Authorized scheduled Draft: PUT /Attachment/{id} filters field/role/global and stamps Email.modifiedById!
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $sharedScheduled = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Shared Scheduled Email For Attachment Guard',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'dest-shared-att@example.test',
            'sendAt' => $futureSendAt,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $sharedAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'orig.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $sharedScheduled->getId(),
            'field' => 'attachments',
            'global' => false,
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);

        $this->authenticate('b1b_editor', password: '1');
        $editorAttService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class);
        $updatedAttResult = $editorAttService->update($sharedAtt->getId(), (object) [
            'name' => 'renamed.txt',
            'type' => 'text/html',
            'field' => 'tamperedField',
            'role' => Attachment::ROLE_EXPORT_FILE,
            'global' => true,
        ], UpdateParams::create());
        $updatedAtt = $updatedAttResult->getEntity();
        $this->assertSame('renamed.txt', $updatedAtt->getName());
        $this->assertSame('text/plain', $updatedAtt->getType(), 'BUG-48 (M2): UpdateInputFilter must strip type.');
        $this->assertSame('attachments', $updatedAtt->getTargetField(), 'BUG-48: UpdateInputFilter must strip field.');
        $this->assertSame(Attachment::ROLE_ATTACHMENT, $updatedAtt->getRole(), 'BUG-48: UpdateInputFilter must strip role.');
        $this->assertFalse((bool) $updatedAtt->get('global'), 'BUG-48: UpdateInputFilter must strip global.');

        $this->authenticate(null);
        $em = $this->getEntityManager();
        $reloadedShared = $em->getEntityById(Email::ENTITY_TYPE, $sharedScheduled->getId());
        $this->assertNotNull($reloadedShared);
        $this->assertSame(
            $teamEditor->getId(),
            $reloadedShared->get('modifiedById'),
            'BUG-48: Updating an Email-bound attachment must stamp Email.modifiedById.'
        );

        // =====================================================================
        // Round-2 Regression Guards (H1, H2, H3, M2, L1)
        // =====================================================================

        // H1a: Attachment\Service::copy() must reject attachments with isBeingUploaded=true.
        $this->authenticate('b1b_editor', password: '1');
        $attToolService = $this->getInjectableFactory()->create(AttachmentToolService::class);
        $copyBeingUploadedBlocked = false;
        try {
            $attToolService->copy(
                $beingUploadedAtt->getId(),
                new AttachmentFieldData('attachments', Email::ENTITY_TYPE, null)
            );
        } catch (Forbidden) {
            $copyBeingUploadedBlocked = true;
        }
        $this->assertTrue(
            $copyBeingUploadedBlocked,
            'BUG-48 (H1): Copying an attachment with isBeingUploaded=true must throw Forbidden.'
        );

        // H1b: UploadService::uploadChunk() must reject attachments whose disk file is referenced by another copy (sourceId).
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $sharedSourceChunkAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'shared-src-orig.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'isBeingUploaded' => true,
            'storage' => EspoUploadDir::NAME,
            'size' => 100,
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);
        $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'shared-src-copy.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'sourceId' => $sharedSourceChunkAtt->getId(),
            'isBeingUploaded' => false,
            'storage' => EspoUploadDir::NAME,
            'size' => 100,
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);

        $this->authenticate('b1b_editor', password: '1');
        $uploadServiceH1 = $this->getInjectableFactory()->create(UploadService::class);
        $chunkSharedSourceBlocked = false;
        try {
            $uploadServiceH1->uploadChunk($sharedSourceChunkAtt->getId(), 'data:text/plain;base64,' . base64_encode('mutate'));
        } catch (Forbidden) {
            $chunkSharedSourceBlocked = true;
        }
        $this->assertTrue(
            $chunkSharedSourceBlocked,
            'BUG-48 (H1): uploadChunk() must reject attachments whose underlying file is referenced via sourceId by another Attachment.'
        );

        // H2a: Wysiwyg\Saver saving inline attachments under an Admin ApplicationState
        // must NOT overwrite Email.modifiedById with ambient Admin (neither on create nor on update).
        $this->authenticate('b1b_admin', password: '1');
        $em = $this->getEntityManager();
        $h2InlineAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'h2-inline.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'field' => 'body',
            'storage' => EspoUploadDir::NAME,
            'size' => 10,
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);
        $h2Email = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'H2 Wysiwyg Actor Preservation',
            'status' => Email::STATUS_DRAFT,
            'isHtml' => true,
            'body' => '<p>hi <img src="?entryPoint=attachment&amp;id=' . $h2InlineAtt->getId() . '"></p>',
            'from' => 'noreply@example.test',
            'to' => 'dest-h2@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);
        $reloadedH2 = $em->getEntityById(Email::ENTITY_TYPE, $h2Email->getId());
        $this->assertNotNull($reloadedH2);
        $this->assertSame($teamEditor->getId(), $reloadedH2->get('createdById'));
        $this->assertNull(
            $reloadedH2->get('modifiedById'),
            'BUG-48 (H2): Wysiwyg\\Saver during Email create under Admin session must not stamp Email.modifiedById with Admin.'
        );

        $h2InlineAtt2 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'h2-inline-2.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'field' => 'body',
            'storage' => EspoUploadDir::NAME,
            'size' => 10,
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);
        $reloadedH2->set('body', '<p>updated <img src="?entryPoint=attachment&amp;id=' . $h2InlineAtt->getId() . '"><img src="?entryPoint=attachment&amp;id=' . $h2InlineAtt2->getId() . '"></p>');
        $em->saveEntity($reloadedH2, [
            SaveOption::MODIFIED_BY_ID => $teamEditor->getId(),
        ]);
        $reloadedH2Updated = $em->getEntityById(Email::ENTITY_TYPE, $h2Email->getId());
        $this->assertNotNull($reloadedH2Updated);
        $this->assertSame(
            $teamEditor->getId(),
            $reloadedH2Updated->get('modifiedById'),
            'BUG-48 (H2): Wysiwyg\\Saver during Email update under Admin session must preserve explicit non-admin MODIFIED_BY_ID.'
        );

        // H2b: Explicit MODIFIED_BY_ID => 'system' on Attachment save under Admin session must NOT fall through to ambient Admin.
        $h2BoundAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'h2-sys-save.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $h2Email->getId(),
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);
        $h2BoundAtt->set('name', 'h2-sys-save-renamed.txt');
        $em->saveEntity($h2BoundAtt, [
            SaveOption::MODIFIED_BY_ID => 'system',
        ]);
        $reloadedH2AfterSys = $em->getEntityById(Email::ENTITY_TYPE, $h2Email->getId());
        $this->assertNotNull($reloadedH2AfterSys);
        $this->assertSame(
            $teamEditor->getId(),
            $reloadedH2AfterSys->get('modifiedById'),
            'BUG-48 (H2): Explicit MODIFIED_BY_ID=system must not fall through to ambient Admin ApplicationState.'
        );

        // M2: (a) BodyCheck rejects reusing an inline attachment already bound to another Email;
        //     (b) Non-admin direct PUT/DELETE on a bound inline attachment throws Forbidden.
        $this->authenticate('b1b_editor', password: '1');
        $editorEmailServiceM2 = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Email::class);
        $reuseOtherEmailInlineBlocked = false;
        $reuseOtherEmailInlineMsg = '';
        try {
            $editorEmailServiceM2->create((object) [
                'name' => 'Draft B Reusing Draft A Inline',
                'status' => Email::STATUS_DRAFT,
                'isHtml' => true,
                'body' => '<p><img src="?entryPoint=attachment&amp;id=' . $h2InlineAtt->getId() . '"></p>',
                'from' => 'noreply@example.test',
                'to' => 'dest-m2@example.test',
            ], CreateParams::create());
        } catch (Forbidden $e) {
            $reuseOtherEmailInlineBlocked = true;
            $reuseOtherEmailInlineMsg = $e->getMessage();
        }
        $this->assertTrue(
            $reuseOtherEmailInlineBlocked,
            'BUG-48 (M2): BodyCheck must reject embedding an inline attachment already bound to another Email.'
        );
        $this->assertStringContainsString(
            'Already bound to another email',
            $reuseOtherEmailInlineMsg,
            'BUG-48 (M2): Must reach BodyCheck bound-to-other-email guard rather than failing Email.create ACL.'
        );

        $editorAttServiceM2 = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class);
        $inlineDirectPutDenied = false;
        try {
            $editorAttServiceM2->update($h2InlineAtt->getId(), (object) ['name' => 'inline-hacked.png'], UpdateParams::create());
        } catch (Forbidden) {
            $inlineDirectPutDenied = true;
        }
        $this->assertTrue(
            $inlineDirectPutDenied,
            'BUG-48 (M2): Non-admin direct PUT /Attachment/{id} on a bound inline attachment must throw Forbidden.'
        );

        $inlineDirectDelDenied = false;
        try {
            $editorAttServiceM2->delete($h2InlineAtt->getId());
        } catch (Forbidden) {
            $inlineDirectDelDenied = true;
        }
        $this->assertTrue(
            $inlineDirectDelDenied,
            'BUG-48 (M2): Non-admin direct DELETE /Attachment/{id} on a bound inline attachment must throw Forbidden.'
        );

        // H3 + L1: Attachment MassDelete uses transactional Attachment\MassDelete (blocking STATUS_SENDING and
        // unauth-from scheduled drafts, succeeding on authorized draft while stamping Email.modifiedById and
        // deferring physical file unlink until post-commit).
        $this->authenticate(null);
        $em = $this->getEntityManager();
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $massDelAllowedAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'mass-del-allowed.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $sharedScheduled->getId(),
            'field' => 'attachments',
            'storage' => EspoUploadDir::NAME,
            'contents' => 'removable-bytes',
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);
        $this->assertTrue($fileStorageManager->exists($massDelAllowedAtt));

        // Reset Email.modifiedById back to Admin before MassDelete to prove MassDelete stamps the acting user.
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Email::ENTITY_TYPE)
                ->set(['modifiedById' => $adminUser->getId()])
                ->where([Attribute::ID => $sharedScheduled->getId()])
                ->build()
        );

        $this->authenticate('b1b_editor', password: '1');
        $fetchedEditor = $this->getEntityManager()->getEntityById(User::ENTITY_TYPE, $teamEditor->getId());
        $this->assertNotNull($fetchedEditor);
        $massDeleteAction = $this->getInjectableFactory()
            ->create(MassActionFactory::class)
            ->createForUser('delete', Attachment::ENTITY_TYPE, $fetchedEditor);
        $this->assertInstanceOf(
            \Espo\Classes\MassAction\Attachment\MassDelete::class,
            $massDeleteAction,
            'BUG-48 (H3): recordDefs/Attachment.json must resolve transactional Attachment\\MassDelete.'
        );
        $massResult = $massDeleteAction->process(
            MassActionParams::createWithIds(Attachment::ENTITY_TYPE, [
                $sendingAtt->getId(),
                $editorUnauthAtt->getId(),
                $massDelAllowedAtt->getId(),
            ]),
            MassActionData::fromRaw((object) [])
        );
        $this->assertSame(
            [$massDelAllowedAtt->getId()],
            $massResult->getIds(),
            'BUG-48 (H3): Attachment MassDelete must reject STATUS_SENDING and unauthorized-from scheduled drafts and only delete allowed attachments.'
        );
        $this->assertFalse(
            $fileStorageManager->exists($massDelAllowedAtt),
            'BUG-48 (L1): Committed Attachment MassDelete must unlink the physical file after commit.'
        );
        $reloadedAfterMassDel = $this->getEntityManager()->getEntityById(Email::ENTITY_TYPE, $sharedScheduled->getId());
        $this->assertNotNull($reloadedAfterMassDel);
        $this->assertSame(
            $teamEditor->getId(),
            $reloadedAfterMassDel->get('modifiedById'),
            'BUG-48 (H3): Committed Attachment MassDelete must stamp Email.modifiedById with the acting user.'
        );

        // L1 rollback proof: aborting a transaction inside RemoveFile deferred scope must NOT unlink the disk file.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $rollbackAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'rollback-keep-file.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'storage' => EspoUploadDir::NAME,
            'contents' => 'must-survive-rollback',
        ], [
            SaveOption::CREATED_BY_ID => $teamEditor->getId(),
        ]);
        $this->assertTrue($fileStorageManager->exists($rollbackAtt));

        RemoveFile::beginDeferredScope();
        $rollbackCommitted = false;
        try {
            $em->getTransactionManager()->run(static function () use ($em, $rollbackAtt): void {
                $em->removeEntity($rollbackAtt);

                throw new RuntimeException('Simulated post-remove rollback');
            });
            $rollbackCommitted = true;
        } catch (RuntimeException) {
            // Expected rollback.
        } finally {
            if ($rollbackCommitted) {
                RemoveFile::flushDeferredScope();
            } else {
                RemoveFile::discardDeferredScope();
            }
        }
        $this->assertFalse($rollbackCommitted);
        $this->assertNotNull(
            $em->getEntityById(Attachment::ENTITY_TYPE, $rollbackAtt->getId()),
            'BUG-48 (L1): Rolled-back attachment row must still exist in DB.'
        );
        $this->assertTrue(
            $fileStorageManager->exists($rollbackAtt),
            'BUG-48 (L1): Rolled-back attachment transaction must NOT unlink the physical file on disk.'
        );
        $this->assertNotNull($em->getEntityById(Attachment::ENTITY_TYPE, $sendingAtt->getId()));
        $this->assertNotNull($em->getEntityById(Attachment::ENTITY_TYPE, $editorUnauthAtt->getId()));

        // =====================================================================
        // QA dead-coverage #2: Direct system saveEntity() WITHOUT SKIP_MODIFIED_BY
        // must exercise AttachmentsModifiedBy::beforeSave() and preserve human modifiedById.
        // =====================================================================
        $reloadedShared->set('name', 'System Touch Without SkipModifiedBy');
        $em->saveEntity($reloadedShared);
        $reloadedAfterSystemSave = $em->getEntityById(Email::ENTITY_TYPE, $sharedScheduled->getId());
        $this->assertNotNull($reloadedAfterSystemSave);
        $this->assertSame(
            $teamEditor->getId(),
            $reloadedAfterSystemSave->get('modifiedById'),
            'AttachmentsModifiedBy::beforeSave() must prevent system saveEntity() from overwriting human modifiedById.'
        );
    }

    /**
     * Audit-Fix B1c: Closes all 7 HIGH/MEDIUM findings from fresh 6-category audit & QA on ee65006c62:
     * - F-01: PUT /Email/:id STATUS_SENDING & Sent/imported-Archived status/content bypass + non-admin attachment guards
     * - F-02: UploadService::uploadChunk() pre-write size validation & FOR UPDATE locking
     * - F-03: Email\BeforeLink FOR UPDATE on foreign Attachment (cross-Email steal & deleted-attachment phantom stamp)
     * - F-04: TransactionManager level-scoped after-commit callbacks preventing nested-tx premature file unlink
     * - F-05: SendService::revertSendingToDraft() conditional atomic UPDATE (never clobbers Sent/rescheduled Draft)
     * - F-06: SendService::send() 10.1.4 2-arg LSP signature BC
     * - F-07: EntryPoints\Image, MassUpdate\Processor, and FieldDuplicators isBeingUploaded=true guards
     */
    public function testAuditFixB1cEmailUpdateUploadChunkAttachmentLockNestedTxAndLspBc(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('outboundEmailFromAddress', 'noreply@example.test');
        $configWriter->set('outboundEmailIsShared', true);
        $configWriter->set('smtpServer', 'smtp.example.test');
        $configWriter->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');

        $adminUser = $this->createUser([
            'userName' => 'b1c_admin',
            'type' => User::TYPE_ADMIN,
            'emailAddress' => 'b1c-admin@example.test',
        ], []);

        $editorUser = $this->createUser([
            'userName' => 'b1c_editor',
            'emailAddress' => 'b1c-editor@example.test',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        // =====================================================================
        // F-01a: PUT /Email/:id on persisted STATUS_SENDING must throw Forbidden
        // even when payload tries to set status='Draft', sendAt=null, attachmentsIds=[...].
        // =====================================================================
        $sendingEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'In-Flight Admin Scheduled Email',
            'status' => Email::STATUS_SENDING,
            'from' => 'b1c-admin@example.test',
            'to' => 'victim@example.test',
            'body' => 'Original body',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $attackerAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'injected-payload.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'field' => 'attachments',
            'storage' => EspoUploadDir::NAME,
            'contents' => 'injected',
        ], [
            SaveOption::CREATED_BY_ID => $editorUser->getId(),
        ]);

        $this->authenticate('b1c_editor', password: '1');
        $editorEmailService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Email::class);

        $sendingPutBlocked = false;
        try {
            $editorEmailService->update($sendingEmail->getId(), (object) [
                'status' => Email::STATUS_DRAFT,
                'sendAt' => null,
                'attachmentsIds' => [$attackerAtt->getId()],
            ], UpdateParams::create());
        } catch (Forbidden) {
            $sendingPutBlocked = true;
        }
        $this->assertTrue(
            $sendingPutBlocked,
            'F-01a: PUT /Email/:id against persisted STATUS_SENDING must throw Forbidden.'
        );

        $this->authenticate(null);
        $em = $this->getEntityManager();
        $reloadedSending = $em->getEntityById(Email::ENTITY_TYPE, $sendingEmail->getId());
        $this->assertNotNull($reloadedSending);
        $this->assertSame(Email::STATUS_SENDING, $reloadedSending->getStatus());
        $reloadedAttackerAtt = $em->getEntityById(Attachment::ENTITY_TYPE, $attackerAtt->getId());
        $this->assertNotNull($reloadedAttackerAtt);
        $this->assertNull($reloadedAttackerAtt->getParentId());

        // =====================================================================
        // F-01b: Non-admin PUT /Email/:id on Sent & system-imported Archived emails
        // must NOT revert status to Draft or overwrite body/subject; and non-admin
        // attachment link/update/delete on Sent & system-imported Archived must throw Forbidden.
        // =====================================================================
        $sentEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Original Sent Subject',
            'status' => Email::STATUS_SENT,
            'from' => 'b1c-admin@example.test',
            'to' => 'recipient@example.test',
            'body' => 'Original sent body',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $sentAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'sent-att.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $sentEmail->getId(),
            'field' => 'attachments',
            'storage' => EspoUploadDir::NAME,
            'contents' => 'sent-bytes',
        ], [
            SaveOption::CREATED_BY_ID => $editorUser->getId(),
        ]);
        $importedArchived = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Imported Archived Subject',
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'external@example.test',
            'to' => 'inbox@example.test',
            'body' => 'Original archived body',
        ], [
            SaveOption::CREATED_BY_ID => 'system',
        ]);
        $manualArchived = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Manually Archived Subject',
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'b1c-editor@example.test',
            'to' => 'client@example.test',
            'body' => 'Original manual body',
        ], [
            SaveOption::CREATED_BY_ID => $editorUser->getId(),
        ]);

        $this->authenticate('b1c_editor', password: '1');
        $editorEmailService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Email::class);
        $editorAttService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class);

        $editorEmailService->update($sentEmail->getId(), (object) [
            'status' => Email::STATUS_DRAFT,
            'name' => 'Forged Sent Subject',
            'body' => 'Forged sent body',
        ], UpdateParams::create());
        $editorEmailService->update($importedArchived->getId(), (object) [
            'status' => Email::STATUS_DRAFT,
            'name' => 'Forged Archived Subject',
            'body' => 'Forged archived body',
        ], UpdateParams::create());
        // Positive BC: manually archived email remains editable by non-admin.
        $editorEmailService->update($manualArchived->getId(), (object) [
            'name' => 'Updated Manual Archived Subject',
        ], UpdateParams::create());

        $sentLinkBlocked = false;
        try {
            $editorEmailService->link($sentEmail->getId(), 'attachments', $attackerAtt->getId());
        } catch (Forbidden) {
            $sentLinkBlocked = true;
        }
        $this->assertTrue($sentLinkBlocked, 'F-01b: Non-admin must not link attachments to a Sent email.');

        $sentAttPutBlocked = false;
        try {
            $editorAttService->update($sentAtt->getId(), (object) ['name' => 'renamed-sent.txt'], UpdateParams::create());
        } catch (Forbidden) {
            $sentAttPutBlocked = true;
        }
        $this->assertTrue($sentAttPutBlocked, 'F-01b: Non-admin must not PUT an attachment of a Sent email.');

        $sentAttDelBlocked = false;
        try {
            $editorAttService->delete($sentAtt->getId());
        } catch (Forbidden) {
            $sentAttDelBlocked = true;
        }
        $this->assertTrue($sentAttDelBlocked, 'F-01b: Non-admin must not DELETE an attachment of a Sent email.');

        $importedLinkBlocked = false;
        try {
            $editorEmailService->link($importedArchived->getId(), 'attachments', $attackerAtt->getId());
        } catch (Forbidden) {
            $importedLinkBlocked = true;
        }
        $this->assertTrue($importedLinkBlocked, 'F-01b: Non-admin must not link attachments to a system-imported Archived email.');

        $this->authenticate(null);
        $em = $this->getEntityManager();
        $reloadedSent = $em->getEntityById(Email::ENTITY_TYPE, $sentEmail->getId());
        $this->assertNotNull($reloadedSent);
        $this->assertSame(Email::STATUS_SENT, $reloadedSent->getStatus(), 'F-01b: Sent email status must remain Sent.');
        $this->assertSame('Original Sent Subject', $reloadedSent->getSubject(), 'F-01b: Sent email subject must not be overwritten.');
        $this->assertSame('Original sent body', $reloadedSent->getBody(), 'F-01b: Sent email body must not be overwritten.');

        $reloadedImported = $em->getEntityById(Email::ENTITY_TYPE, $importedArchived->getId());
        $this->assertNotNull($reloadedImported);
        $this->assertSame(Email::STATUS_ARCHIVED, $reloadedImported->getStatus());
        $this->assertSame('Imported Archived Subject', $reloadedImported->getSubject());
        $this->assertSame('Original archived body', $reloadedImported->getBody());

        $reloadedManual = $em->getEntityById(Email::ENTITY_TYPE, $manualArchived->getId());
        $this->assertNotNull($reloadedManual);
        $this->assertSame('Updated Manual Archived Subject', $reloadedManual->getSubject());

        // =====================================================================
        // F-02: UploadService::uploadChunk() must check size BEFORE writing to disk,
        // so an oversized chunk does not corrupt the file and upload can still finish.
        // =====================================================================
        $chunkAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'chunk-guard.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'field' => 'attachments',
            'isBeingUploaded' => true,
            'storage' => EspoUploadDir::NAME,
            'size' => 5,
        ], [
            SaveOption::CREATED_BY_ID => $editorUser->getId(),
        ]);

        $this->authenticate('b1c_editor', password: '1');
        $uploadService = $this->getInjectableFactory()->create(UploadService::class);
        $uploadService->uploadChunk($chunkAtt->getId(), 'data:text/plain;base64,' . base64_encode('abc'));

        $oversizeThrew = false;
        try {
            $uploadService->uploadChunk($chunkAtt->getId(), 'data:text/plain;base64,' . base64_encode('defg'));
        } catch (EspoError) {
            $oversizeThrew = true;
        }
        $this->assertTrue($oversizeThrew, 'F-02: Oversized chunk must throw Error.');

        /** @var FileStorageManager $editorFsm */
        $editorFsm = $this->getContainer()->get('fileStorageManager');
        $this->assertSame(
            'abc',
            $editorFsm->getContents($chunkAtt),
            'F-02: Oversized chunk must NOT append bytes to disk before rejecting.'
        );

        // Upload can still cleanly finish with the valid remaining 2 bytes.
        $uploadService->uploadChunk($chunkAtt->getId(), 'data:text/plain;base64,' . base64_encode('de'));
        $finishedChunkAtt = $this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $chunkAtt->getId());
        $this->assertNotNull($finishedChunkAtt);
        $this->assertFalse($finishedChunkAtt->isBeingUploaded());
        $this->assertSame('abcde', $editorFsm->getContents($finishedChunkAtt));

        // =====================================================================
        // F-03: Email\BeforeLink must lock & verify foreign Attachment FOR UPDATE,
        // rejecting cross-Email stealing and concurrently deleted attachments.
        // =====================================================================
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $draftE1 = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Draft E1 Owner',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'e1@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $draftE2 = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Draft E2 Attacker',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'e2@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
            SaveOption::MODIFIED_BY_ID => $adminUser->getId(),
        ]);
        $boundToE1 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'e1-secret.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $draftE1->getId(),
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $editorUser->getId(),
        ]);
        $deletedInDbAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'gone.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'field' => 'attachments',
        ], [
            SaveOption::CREATED_BY_ID => $editorUser->getId(),
        ]);
        $staleUnboundCopyOfE1Att = clone $boundToE1;
        $staleUnboundCopyOfE1Att->set('parentId', null);
        $staleDeletedCopy = clone $deletedInDbAtt;
        $em->removeEntity($deletedInDbAtt);

        $this->authenticate('b1c_editor', password: '1');
        $beforeLink = $this->getInjectableFactory()->create(BeforeLink::class);
        $stealBlocked = false;
        try {
            $beforeLink->process($draftE2, 'attachments', $staleUnboundCopyOfE1Att);
        } catch (Conflict) {
            $stealBlocked = true;
        }
        $this->assertTrue(
            $stealBlocked,
            'F-03: BeforeLink must acquire FOR UPDATE on foreign Attachment and reject stealing an Attachment bound to another Email.'
        );

        $deletedAttBlocked = false;
        try {
            $beforeLink->process($draftE2, 'attachments', $staleDeletedCopy);
        } catch (Conflict) {
            $deletedAttBlocked = true;
        }
        $this->assertTrue(
            $deletedAttBlocked,
            'F-03: BeforeLink must reject linking a concurrently deleted Attachment with Conflict before stamping Email.modifiedById.'
        );

        $this->authenticate(null);
        $em = $this->getEntityManager();
        $reloadedE2 = $em->getEntityById(Email::ENTITY_TYPE, $draftE2->getId());
        $this->assertNotNull($reloadedE2);
        $this->assertNull(
            $reloadedE2->get('modifiedById'),
            'F-03: Rejected BeforeLink on deleted Attachment must not leave a phantom Email.modifiedById stamp.'
        );

        // =====================================================================
        // F-04: Nested DB transaction calling Services\Attachment::delete()
        // followed by outer rollback must NOT unlink the physical file on disk.
        // =====================================================================
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $nestedRollbackAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'nested-tx-keep.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'storage' => EspoUploadDir::NAME,
            'contents' => 'nested-must-survive',
        ], [
            SaveOption::CREATED_BY_ID => $editorUser->getId(),
        ]);
        $this->assertTrue($fileStorageManager->exists($nestedRollbackAtt));

        $this->authenticate('b1c_editor', password: '1');
        $editorEm = $this->getEntityManager();
        $editorAttService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class);
        /** @var FileStorageManager $editorFsm */
        $editorFsm = $this->getContainer()->get('fileStorageManager');

        $outerRolledBack = false;
        try {
            $editorEm->getTransactionManager()->run(static function () use ($editorAttService, $nestedRollbackAtt): void {
                $editorAttService->delete($nestedRollbackAtt->getId());

                throw new RuntimeException('Simulated outer transaction failure');
            });
        } catch (RuntimeException) {
            $outerRolledBack = true;
        }
        $this->assertTrue($outerRolledBack);
        $this->assertNotNull(
            $editorEm->getEntityById(Attachment::ENTITY_TYPE, $nestedRollbackAtt->getId()),
            'F-04: Outer transaction rollback must restore Attachment row in DB.'
        );
        $this->assertTrue(
            $editorFsm->exists($nestedRollbackAtt),
            'F-04: Nested savepoint release inside Services\\Attachment::delete() must NOT unlink physical file before outer commit.'
        );

        // When outer transaction DOES commit, physical file MUST be unlinked.
        $editorEm->getTransactionManager()->run(static function () use ($editorAttService, $nestedRollbackAtt): void {
            $editorAttService->delete($nestedRollbackAtt->getId());
        });
        $this->assertNull($editorEm->getEntityById(Attachment::ENTITY_TYPE, $nestedRollbackAtt->getId()));
        $this->assertFalse(
            $editorFsm->exists($nestedRollbackAtt),
            'F-04: Outermost transaction commit must unlink the deferred Attachment file.'
        );

        // =====================================================================
        // F-05 & F-06: SendService::send() 10.1.4 2-param LSP signature BC, and
        // SendService::revertSendingToDraft() conditional atomic UPDATE.
        // =====================================================================
        $this->authenticate(null);
        $em = $this->getEntityManager();

        $sendMethodRef = new ReflectionMethod(SendService::class, 'send');
        $this->assertSame(
            2,
            $sendMethodRef->getNumberOfParameters(),
            'F-06: SendService::send() must preserve exact 10.1.4 2-parameter signature for PHP 8 subclass LSP compatibility.'
        );

        $alreadySentEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Concurrent Sent Finalized',
            'status' => Email::STATUS_SENT,
            'from' => 'noreply@example.test',
            'to' => 'concurrent@example.test',
            'body' => 'Final sent body',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $staleSendingView = $em->getEntityById(Email::ENTITY_TYPE, $alreadySentEmail->getId());
        $this->assertInstanceOf(Email::class, $staleSendingView);
        $staleSendingView->setFetched('status', Email::STATUS_DRAFT);
        $staleSendingView->setStatus(Email::STATUS_SENDING);
        $staleSendingView->set('body', 'Stale dirty body');

        $sendServiceInstance = $this->getInjectableFactory()->create(SendService::class);
        $revertMethod = new ReflectionMethod($sendServiceInstance, 'revertSendingToDraft');
        $revertMethod->invoke($sendServiceInstance, $staleSendingView, true);

        $reloadedConcurrentSent = $em->getEntityById(Email::ENTITY_TYPE, $alreadySentEmail->getId());
        $this->assertNotNull($reloadedConcurrentSent);
        $this->assertSame(
            Email::STATUS_SENT,
            $reloadedConcurrentSent->getStatus(),
            'F-05: revertSendingToDraft() must NOT clobber an Email already finalized as Sent in DB.'
        );
        $this->assertSame(
            'Final sent body',
            $reloadedConcurrentSent->getBody(),
            'F-05: revertSendingToDraft() must NOT overwrite DB columns with stale KEEP_DIRTY entity attributes.'
        );

        // =====================================================================
        // F-07: EntryPoints\Image, MassUpdate\Processor, and FieldDuplicators
        // must safely handle isBeingUploaded=true attachments without leaking bytes or throwing 500.
        // =====================================================================
        $partialImageAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'partial.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_ATTACHMENT,
            'isBeingUploaded' => true,
            'storage' => EspoUploadDir::NAME,
            'contents' => 'not-a-valid-png-yet',
            'size' => 100,
        ], [
            SaveOption::CREATED_BY_ID => $editorUser->getId(),
        ]);

        $this->authenticate('b1c_editor', password: '1');
        $imageEntryPoint = $this->getInjectableFactory()->create(ImageEntryPoint::class);
        $mockReq = $this->createMock(Request::class);
        $mockReq->method('getQueryParam')->willReturnCallback(
            static fn (string $k): ?string => $k === 'id' ? $partialImageAtt->getId() : null
        );
        $mockResp = $this->createMock(Response::class);
        $imageBlocked = false;
        try {
            $imageEntryPoint->run($mockReq, $mockResp);
        } catch (ForbiddenSilent) {
            $imageBlocked = true;
        }
        $this->assertTrue(
            $imageBlocked,
            'F-07: EntryPoints\\Image must reject attachments with isBeingUploaded=true.'
        );

        // MassUpdate\Processor copyFileField & copyAttachmentMultipleField must throw Forbidden (not 500 RuntimeException).
        $massUpdateProcessor = $this->getInjectableFactory()->create(MassUpdateProcessor::class);
        $copyFileMethod = new ReflectionMethod($massUpdateProcessor, 'copyFileField');
        $copyFileForbidden = false;
        try {
            $copyFileMethod->invoke(
                $massUpdateProcessor,
                'file',
                MassUpdateData::create()->with('fileId', $partialImageAtt->getId())
            );
        } catch (Forbidden) {
            $copyFileForbidden = true;
        }
        $this->assertTrue(
            $copyFileForbidden,
            'F-07: MassUpdate\\Processor::copyFileField() must throw Forbidden (not RuntimeException 500) on isBeingUploaded=true.'
        );

        $copyAttMultMethod = new ReflectionMethod($massUpdateProcessor, 'copyAttachmentMultipleField');
        $copyAttMultForbidden = false;
        try {
            $copyAttMultMethod->invoke(
                $massUpdateProcessor,
                'attachments',
                MassUpdateData::create()->with('attachmentsIds', [$partialImageAtt->getId()])
            );
        } catch (Forbidden) {
            $copyAttMultForbidden = true;
        }
        $this->assertTrue(
            $copyAttMultForbidden,
            'F-07: MassUpdate\\Processor::copyAttachmentMultipleField() must throw Forbidden (not RuntimeException 500) on isBeingUploaded=true.'
        );

        // FieldDuplicators\AttachmentMultiple & File must skip isBeingUploaded=true instead of throwing RuntimeException.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $dupDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Draft With Partial Att For Duplicator',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'dup@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'partial-dup.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $dupDraft->getId(),
            'field' => 'attachments',
            'isBeingUploaded' => true,
            'storage' => EspoUploadDir::NAME,
            'size' => 100,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $attMultDup = $this->getInjectableFactory()->create(AttachmentMultipleDuplicator::class);
        $dupResult = $attMultDup->duplicate($dupDraft, 'attachments');
        $this->assertSame(
            [],
            $dupResult->attachmentsIds ?? [],
            'F-07: FieldDuplicators\\AttachmentMultiple must skip isBeingUploaded=true attachments without throwing RuntimeException.'
        );

        $partialDocAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'partial-doc.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'isBeingUploaded' => true,
            'storage' => EspoUploadDir::NAME,
            'size' => 100,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $dupDoc = $em->createEntity(Document::ENTITY_TYPE, [
            'name' => 'Doc With Partial File',
            'fileId' => $partialDocAtt->getId(),
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $fileDup = $this->getInjectableFactory()->create(FileDuplicator::class);
        $fileDupResult = $fileDup->duplicate($dupDoc, 'file');
        $this->assertFalse(
            property_exists($fileDupResult, 'fileId'),
            'F-07: FieldDuplicators\\File must skip isBeingUploaded=true attachments without throwing RuntimeException.'
        );

        // B1c-R2 F10b: Tools\Email\Service::copyAttachments() must skip isBeingUploaded=true attachments (no 500).
        $this->authenticate('b1c_admin');
        $emailToolService = $this->getInjectableFactory()->create(EmailToolService::class);
        $copiedAtts = $emailToolService->copyAttachments(
            $dupDraft->getId(),
            new AttachmentFieldData('attachments', Email::ENTITY_TYPE, null)
        );
        $this->assertSame(
            [],
            $copiedAtts,
            'B1c-R2 (F10b): Tools\\Email\\Service::copyAttachments() must skip isBeingUploaded=true attachments.'
        );

        // B1c-R2 F2: Real DI-created Email\BeforeUpdate (via InjectableFactory) must resolve
        // SendingAccountProvider & ConfigDataProvider and reject concurrent scheduled Draft unauthorized `from`.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $staleUnscheduledDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Concurrent Scheduled Draft DI Proof',
            'status' => Email::STATUS_DRAFT,
            'from' => 'b1c-unauthorized-ceo@example.test',
            'to' => 'target@example.test',
            'sendAt' => null,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        // Simulate stale MVCC entity read before concurrent request scheduled sendAt in DB.
        /** @var Email $staleDraftSnapshot */
        $staleDraftSnapshot = $em->getEntityById(Email::ENTITY_TYPE, $staleUnscheduledDraft->getId());
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Email::ENTITY_TYPE)
                ->set(['sendAt' => gmdate('Y-m-d H:i:s', time() + 3600)])
                ->where(['id' => $staleUnscheduledDraft->getId()])
                ->build()
        );
        $this->authenticate('b1c_editor');
        $diBeforeUpdate = $this->getInjectableFactory()->create(EmailBeforeUpdate::class);
        $staleDraftSnapshot->set('name', 'Tampered Body Behind Stale Snapshot');
        $diGuardFired = false;
        try {
            $diBeforeUpdate->process($staleDraftSnapshot, UpdateParams::create());
        } catch (Forbidden) {
            $diGuardFired = true;
        }
        $this->assertTrue(
            $diGuardFired,
            'B1c-R2 (F2): Production DI-created Email\\BeforeUpdate must resolve SendingAccountProvider/ConfigDataProvider and block unauthorized concurrent scheduled Draft.'
        );

        // B1c-R2 F4b: Admin PUT /Email/:id with status=Sending against persisted STATUS_SENT must throw Forbidden.
        $this->authenticate('b1c_admin');
        $adminSentMsgId = '<b1c-r2-sent-immutable@example.invalid>';
        $adminSentEmail = $this->getEntityManager()->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Already Sent Email For Admin Guard',
            'status' => Email::STATUS_SENT,
            'from' => 'b1c-admin@example.test',
            'to' => 'dest@example.test',
            'messageId' => $adminSentMsgId,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $adminEmailService = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(Email::ENTITY_TYPE);
        $adminResendBlocked = false;
        try {
            $adminEmailService->update(
                $adminSentEmail->getId(),
                (object) ['status' => Email::STATUS_SENDING],
                UpdateParams::create()
            );
        } catch (Forbidden) {
            $adminResendBlocked = true;
        }
        $this->assertTrue(
            $adminResendBlocked,
            'B1c-R2 (F4b): Even admins must be blocked from transitioning persisted STATUS_SENT back to STATUS_SENDING.'
        );
        $reloadedAdminSent = $this->getEntityManager()->getEntityById(Email::ENTITY_TYPE, $adminSentEmail->getId());
        $this->assertSame(Email::STATUS_SENT, $reloadedAdminSent->getStatus());
        $this->assertSame($adminSentMsgId, $reloadedAdminSent->get('messageId'));

        // B1c-R2 F4a: Services\Email::update(status=Sending) inside a rolled-back outer transaction
        // must NOT execute SMTP send (deferred via TransactionManager::addAfterCommitCallback).
        $nestedDraft = $this->getEntityManager()->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Nested Tx Rollback Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => 'b1c-admin@example.test',
            'to' => 'nested-dest@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $outerRollbackEm = $this->getEntityManager();
        $outerRolledBack = false;
        try {
            $outerRollbackEm->getTransactionManager()->run(function () use ($adminEmailService, $nestedDraft): void {
                // Note: If AfterUpdate ran SMTP synchronously inside the savepoint, SendService would throw
                // NoSmtp/SendingError because no SMTP server is configured; deferral hands it to outer commit.
                $adminEmailService->update(
                    $nestedDraft->getId(),
                    (object) ['status' => Email::STATUS_SENDING],
                    UpdateParams::create()
                );

                throw new RuntimeException('Abort outer tx before commit');
            });
        } catch (RuntimeException $e) {
            $outerRolledBack = $e->getMessage() === 'Abort outer tx before commit';
        }
        $this->assertTrue(
            $outerRolledBack,
            'B1c-R2 (F4a): Nested Services\\Email::update(status=Sending) must defer SMTP until outer commit rather than sending inside savepoint.'
        );
        $reloadedNestedDraft = $outerRollbackEm->getEntityById(Email::ENTITY_TYPE, $nestedDraft->getId());
        $this->assertSame(
            Email::STATUS_DRAFT,
            $reloadedNestedDraft->getStatus(),
            'B1c-R2 (F4a): Outer transaction rollback must restore Email status to Draft.'
        );

        // B1c-R3 (Blocker 1b): Intermediate savepoint rollback of Services\Email::update(status=Sending)
        // inside an outer transaction that commits must discard the rolled-back send callback.
        $savepointRolledBack = false;
        $outerRollbackEm->getTransactionManager()->run(
            function () use ($outerRollbackEm, $adminEmailService, $nestedDraft, &$savepointRolledBack): void {
                try {
                    $outerRollbackEm->getTransactionManager()->run(
                        function () use ($adminEmailService, $nestedDraft): void {
                            $adminEmailService->update(
                                $nestedDraft->getId(),
                                (object) ['status' => Email::STATUS_SENDING],
                                UpdateParams::create()
                            );

                            throw new RuntimeException('Abort intermediate savepoint');
                        }
                    );
                } catch (RuntimeException $e) {
                    $savepointRolledBack = $e->getMessage() === 'Abort intermediate savepoint';
                }
            }
        );
        $this->assertTrue(
            $savepointRolledBack,
            'B1c-R3: Outer commit after rolled-back intermediate savepoint must NOT execute deferred SMTP send.'
        );
        $reloadedAfterSavepoint = $outerRollbackEm->getEntityById(Email::ENTITY_TYPE, $nestedDraft->getId());
        $this->assertSame(Email::STATUS_DRAFT, $reloadedAfterSavepoint->getStatus());

        // B1c-R2 F10a: UploadService::uploadChunk() must truncate disk bytes if DB commit/save fails.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $rollbackChunkAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'chunk-rollback.bin',
            'type' => 'application/octet-stream',
            'role' => Attachment::ROLE_ATTACHMENT,
            'storage' => EspoUploadDir::NAME,
            'size' => 10,
            'isBeingUploaded' => true,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $this->authenticate('b1c_admin');
        $uploadService = $this->getInjectableFactory()->create(UploadService::class);
        $uploadService->uploadChunk($rollbackChunkAtt->getId(), 'data:application/octet-stream;base64,' . base64_encode('12345'));
        $chunkFilePath = $this->getEntityManager()->getRepositoryByClass(Attachment::class)->getFilePath($rollbackChunkAtt);
        clearstatcache(true, $chunkFilePath);
        $this->assertSame(5, filesize($chunkFilePath));
        // Exercise revertAppendedChunk via reflection and confirm disk file truncates back cleanly.
        $this->getContainer()->get('fileManager')->appendContents($chunkFilePath, '67890');
        clearstatcache(true, $chunkFilePath);
        $this->assertSame(10, filesize($chunkFilePath));
        $revertMethod = new ReflectionMethod($uploadService, 'revertAppendedChunk');
        $revertMethod->invoke($uploadService, $chunkFilePath, 5, true);
        clearstatcache(true, $chunkFilePath);
        $this->assertSame(
            5,
            filesize($chunkFilePath),
            'B1c-R2 (F10a): UploadService::revertAppendedChunk() must truncate disk file back to previousSize on DB rollback.'
        );
        // Subsequent retry of final 5-byte chunk must now succeed cleanly.
        $uploadService->uploadChunk($rollbackChunkAtt->getId(), 'data:application/octet-stream;base64,' . base64_encode('67890'));
        $reloadedChunkAtt = $this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $rollbackChunkAtt->getId());
        $this->assertFalse($reloadedChunkAtt->isBeingUploaded());
        clearstatcache(true, $chunkFilePath);
        $this->assertSame(10, filesize($chunkFilePath));

        // B1d-F1: Services\Email::update(status=Sending) must pass an UNSTRIPPED clone to SendService::send()
        //         even when caller's role has field-level read=no on Email fields (e.g. bcc).
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $bccRestrictedUser = $this->createUser([
            'userName' => 'b1d_bcc_restricted',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                'Email' => [
                    'create' => Table::LEVEL_YES,
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_ALL,
                    'delete' => Table::LEVEL_OWN,
                ],
            ],
            'fieldData' => [
                'Email' => [
                    'bcc' => ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_NO],
                ],
            ],
        ]);
        $bccDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Draft With Hidden BCC',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'visible-to@example.test',
            'bcc' => 'hidden-bcc@example.test',
        ], [
            SaveOption::CREATED_BY_ID => $bccRestrictedUser->getId(),
        ]);

        $capturedBcc = null;
        $mockSendServiceForBcc = $this->createMock(SendService::class);
        $mockSendServiceForBcc
            ->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (Email $sentEmail) use (&$capturedBcc): void {
                $capturedBcc = $sentEmail->get('bcc');

                $sendEm = $this->getEntityManager();
                $sendEm->getQueryExecutor()->execute(
                    $sendEm->getQueryBuilder()
                        ->update()
                        ->in(Email::ENTITY_TYPE)
                        ->set(['status' => Email::STATUS_SENT])
                        ->where(['id' => $sentEmail->getId()])
                        ->build()
                );
            });

        $this->auth('b1d_bcc_restricted', password: '1');
        $this->reCreateApplication(
            binding: $this->prepareBinding(
                static function (\Espo\Core\Binding\Binder $binder) use ($mockSendServiceForBcc): void {
                    $binder->bindInstance(SendService::class, $mockSendServiceForBcc);
                }
            )
        );

        $restrictedEmailService = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(Email::ENTITY_TYPE);
        $bccUpdateResult = $restrictedEmailService->update(
            $bccDraft->getId(),
            (object) ['status' => Email::STATUS_SENDING],
            UpdateParams::create()
        );
        $this->assertSame(
            'hidden-bcc@example.test',
            $capturedBcc,
            'B1d-F1: Deferred SendService::send() must receive unstripped Email (preserving read=no bcc field).'
        );
        $this->assertSame(
            Email::STATUS_SENT,
            $bccUpdateResult->getEntity()->getStatus(),
            'B1d-F1: Services\\Email::update() must refresh entity post-send so HTTP response reflects Sent status.'
        );
        $this->assertNull(
            $bccUpdateResult->getEntity()->get('bcc'),
            'B1d-F1: HTTP output entity must still strip read=no bcc field.'
        );

        // Restore clean unbound application for subsequent assertions.
        $this->auth(null);
        $this->reCreateApplication();

        // B1d-F5: Symmetric MVCC race — unscheduled Draft whose DB `from` was concurrently changed to
        //         an unauthorized address while non-admin sets `sendAt` must still be rejected by BeforeUpdate.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $symDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Symmetric Concurrent From Race Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => 'noreply@example.test',
            'to' => 'sym@example.test',
            'sendAt' => null,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        /** @var Email $symSnapshot */
        $symSnapshot = $em->getEntityById(Email::ENTITY_TYPE, $symDraft->getId());
        // Simulate concurrent admin update changing DB `from` to unauthorized CEO address while sendAt remains null.
        $ceoAddr = $em->createEntity(EmailAddress::ENTITY_TYPE, ['name' => 'b1d-ceo-unauth@example.test']);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Email::ENTITY_TYPE)
                ->set(['fromEmailAddressId' => $ceoAddr->getId()])
                ->where(['id' => $symDraft->getId()])
                ->build()
        );

        $this->authenticate('b1c_editor');
        $symBeforeUpdate = $this->getInjectableFactory()->create(EmailBeforeUpdate::class);
        $symSnapshot->set('sendAt', gmdate('Y-m-d H:i:s', time() + 3600));
        $symGuardFired = false;
        try {
            $symBeforeUpdate->process($symSnapshot, UpdateParams::create());
        } catch (Forbidden) {
            $symGuardFired = true;
        }
        $this->assertTrue(
            $symGuardFired,
            'B1d-F5: BeforeUpdate must enforce CheckFromAddress when setting sendAt on an unscheduled Draft whose committed `from` concurrently changed.'
        );

        // B1d-F6: Nested transaction calling UploadService::uploadChunk() followed by outer rollback
        //         must revert appended disk bytes cleanly via TransactionManager::addAfterRollbackCallback().
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $nestedChunkAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'nested-chunk-rollback.bin',
            'type' => 'application/octet-stream',
            'role' => Attachment::ROLE_ATTACHMENT,
            'storage' => EspoUploadDir::NAME,
            'size' => 10,
            'isBeingUploaded' => true,
        ], [
            SaveOption::CREATED_BY_ID => $adminUser->getId(),
        ]);
        $this->authenticate('b1c_admin');
        $nestedUploadService = $this->getInjectableFactory()->create(UploadService::class);
        $nestedUploadService->uploadChunk($nestedChunkAtt->getId(), 'data:application/octet-stream;base64,' . base64_encode('12345'));
        $nestedChunkPath = $this->getEntityManager()->getRepositoryByClass(Attachment::class)->getFilePath($nestedChunkAtt);
        clearstatcache(true, $nestedChunkPath);
        $this->assertSame(5, filesize($nestedChunkPath));

        $nestedChunkOuterAborted = false;
        try {
            $this->getEntityManager()->getTransactionManager()->run(
                function () use ($nestedUploadService, $nestedChunkAtt): void {
                    $nestedUploadService->uploadChunk(
                        $nestedChunkAtt->getId(),
                        'data:application/octet-stream;base64,' . base64_encode('67890')
                    );

                    throw new RuntimeException('Abort outer tx after nested uploadChunk');
                }
            );
        } catch (RuntimeException $e) {
            $nestedChunkOuterAborted = $e->getMessage() === 'Abort outer tx after nested uploadChunk';
        }
        $this->assertTrue($nestedChunkOuterAborted);
        clearstatcache(true, $nestedChunkPath);
        $this->assertSame(
            5,
            filesize($nestedChunkPath),
            'B1d-F6: Outer transaction rollback after nested uploadChunk() must truncate disk file back to pre-chunk size.'
        );

        $badBase64Blocked = false;
        try {
            $nestedUploadService->uploadChunk($nestedChunkAtt->getId(), 'data:application/octet-stream;base64,!!!not-base64!!!');
        } catch (\Espo\Core\Exceptions\BadRequest) {
            $badBase64Blocked = true;
        }
        $this->assertTrue($badBase64Blocked, 'UploadService::uploadChunk() must reject invalid base64 with BadRequest.');
        clearstatcache(true, $nestedChunkPath);
        $this->assertSame(5, filesize($nestedChunkPath));
    }

    public function testB1fEmailCreateUnstrippedSendAndAfterUpdateSkipsDeletedOrRevertedDraft(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser([
            'userName' => 'b1f_email_sender',
            'emailAddress' => 'b1f-sender@example.test',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                'Email' => [
                    'create' => Table::LEVEL_YES,
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_ALL,
                    'delete' => Table::LEVEL_ALL,
                ],
            ],
            'fieldData' => [
                'Email' => [
                    'bcc' => ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_YES],
                ],
            ],
        ]);

        // 1. Services\Email::create(status='Sending') must pass UNSTRIPPED bcc to SendService/Sender,
        //    reflect STATUS_SENT, and re-strip read=no bcc + forbidden emailAccountsIds from HTTP response.
        $this->setConfigParams([
            'outboundEmailIsShared' => true,
            'outboundEmailFromAddress' => 'noreply@example.test',
        ]);

        $personalAccount = $em->createEntity(EmailAccount::ENTITY_TYPE, [
            'name' => 'B1f Personal Account',
            'emailAddress' => 'b1f-sender@example.test',
            'assignedUserId' => $user->getId(),
            'status' => 'Active',
            'useSmtp' => true,
            'smtpHost' => '127.0.0.1',
            'smtpPort' => 25,
            'storeSentEmails' => false,
        ]);

        $capturedCreateBcc = null;
        $mockSender = $this->createMock(MailSender::class);
        $mockSender->method('withSmtpParams')->willReturnSelf();
        $mockSender->method('withParams')->willReturnSelf();
        $mockSender->method('withMessageContainer')->willReturnSelf();
        $mockSender
            ->expects($this->once())
            ->method('send')
            ->willReturnCallback(static function (Email $sentEmail) use (&$capturedCreateBcc): void {
                $capturedCreateBcc = $sentEmail->get('bcc');
                $sentEmail->setStatus(Email::STATUS_SENT);
            });

        $mockEmailSender = $this->createMock(EmailSender::class);
        $mockEmailSender->method('create')->willReturn($mockSender);

        $this->auth('b1f_email_sender', password: '1');
        $this->reCreateApplication(
            binding: $this->prepareBinding(
                static function (\Espo\Core\Binding\Binder $binder) use ($mockEmailSender): void {
                    $binder->bindInstance(EmailSender::class, $mockEmailSender);
                }
            )
        );

        $emailService = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(Email::ENTITY_TYPE);

        $createResult = $emailService->create(
            (object) [
                'name' => 'B1f Create Sending Email',
                'status' => Email::STATUS_SENDING,
                'from' => 'b1f-sender@example.test',
                'to' => 'dest@example.test',
                'bcc' => 'create-hidden-bcc@example.test',
            ],
            CreateParams::create()
        );

        $this->assertSame(
            'create-hidden-bcc@example.test',
            $capturedCreateBcc,
            'B1f-F4: Services\\Email::create(status=Sending) must pass unstripped Email (preserving read=no bcc) to SendService.'
        );
        $this->assertSame(
            Email::STATUS_SENT,
            $createResult->getEntity()->getStatus(),
            'B1f-F4: Services\\Email::create() must refresh returned entity post-send.'
        );
        $this->assertSame(
            'b1f-sender@example.test',
            $createResult->getEntity()->get('from'),
            'B1f-F4: Services\\Email::create() must reload additional fields (from) after post-send refresh.'
        );
        $this->assertSame(
            'dest@example.test',
            $createResult->getEntity()->get('to'),
            'B1f-F4: Services\\Email::create() must reload additional fields (to) after post-send refresh.'
        );
        $this->assertNull(
            $createResult->getEntity()->get('bcc'),
            'B1f-F4: Services\\Email::create() HTTP response must strip read=no bcc.'
        );
        $this->assertNull(
            $createResult->getEntity()->get('emailAccountsIds'),
            'B1f-F4: Services\\Email::create() HTTP response must re-run prepareEntityForOutput() to strip forbidden emailAccountsIds.'
        );

        // 2. Email\AfterUpdate::resolveSendEntity() must NOT send an email reverted to Draft or deleted before outer commit.
        $mockNeverSend = $this->createMock(SendService::class);
        $mockNeverSend->expects($this->never())->method('send');

        $this->auth('b1f_email_sender', password: '1');
        $this->reCreateApplication(
            binding: $this->prepareBinding(
                static function (\Espo\Core\Binding\Binder $binder) use ($mockNeverSend): void {
                    $binder->bindInstance(SendService::class, $mockNeverSend);
                }
            )
        );

        $em = $this->getEntityManager();
        $revertedDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'B1f Reverted Before Commit',
            'status' => Email::STATUS_DRAFT,
            'from' => 'b1f-sender@example.test',
            'to' => 'dest2@example.test',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $deletedDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'B1f Deleted Before Commit',
            'status' => Email::STATUS_DRAFT,
            'from' => 'b1f-sender@example.test',
            'to' => 'dest3@example.test',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $emailService2 = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(Email::ENTITY_TYPE);

        $em->getTransactionManager()->run(static function () use ($em, $emailService2, $revertedDraft, $deletedDraft): void {
            $emailService2->update($revertedDraft->getId(), (object) ['status' => Email::STATUS_SENDING], UpdateParams::create());
            // Revert to Draft before outer transaction commits.
            $em->getQueryExecutor()->execute(
                $em->getQueryBuilder()
                    ->update()
                    ->in(Email::ENTITY_TYPE)
                    ->set(['status' => Email::STATUS_DRAFT])
                    ->where(['id' => $revertedDraft->getId()])
                    ->build()
            );

            $emailService2->update($deletedDraft->getId(), (object) ['status' => Email::STATUS_SENDING], UpdateParams::create());
            // Soft-delete before outer transaction commits.
            $em->removeEntity($deletedDraft);
        });

        $this->auth(null);
        $this->reCreateApplication();
    }

    public function testB1gBeforeLinkBlocksInlineAttachmentUnlinkAndRoleConfusion(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser([
            'userName' => 'b1g_att_role_user',
            'emailAddress' => 'b1g-att@example.test',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                'Email' => [
                    'create' => Table::LEVEL_YES,
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_ALL,
                    'delete' => Table::LEVEL_ALL,
                ],
                'Attachment' => [
                    'create' => Table::LEVEL_YES,
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_ALL,
                    'delete' => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $draft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'B1g Inline Role Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => 'b1g-att@example.test',
            'to' => 'dest@example.test',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $boundInline = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'inline-bound.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $draft->getId(),
            'isBeingUploaded' => false,
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $unboundExport = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'export-file.csv',
            'type' => 'text/csv',
            'role' => Attachment::ROLE_EXPORT_FILE,
            'isBeingUploaded' => false,
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $this->authenticate('b1g_att_role_user', password: '1');
        $emailService = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(Email::ENTITY_TYPE);

        // 1. Non-admin must NOT unlink a bound Inline Attachment via DELETE /Email/:id/attachments.
        $unlinkInlineBlocked = false;
        try {
            $emailService->unlink($draft->getId(), 'attachments', $boundInline->getId());
        } catch (Forbidden) {
            $unlinkInlineBlocked = true;
        }
        $this->assertTrue(
            $unlinkInlineBlocked,
            'B1g: Non-admin must be blocked from unlinking a bound Inline Attachment via Email.attachments.'
        );

        // 2. Non-admin must NOT link a non-Attachment role (e.g. Export File) onto Email.attachments.
        $linkExportBlocked = false;
        try {
            $emailService->link($draft->getId(), 'attachments', $unboundExport->getId());
        } catch (Forbidden) {
            $linkExportBlocked = true;
        }
        $this->assertTrue(
            $linkExportBlocked,
            'B1g: Linking non-Attachment role (Export File) onto Email.attachments must throw Forbidden.'
        );

        // 3. Positive control: non-admin CAN link and unlink a normal Attachment role on their Draft email.
        $this->authenticate(null);
        $normalAttachment = $this->getEntityManager()->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'normal-doc.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'isBeingUploaded' => false,
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $this->authenticate('b1g_att_role_user', password: '1');
        $emailService2 = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(Email::ENTITY_TYPE);
        $emailService2->link($draft->getId(), 'attachments', $normalAttachment->getId());
        $linkedAtt = $this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $normalAttachment->getId());
        $this->assertSame($draft->getId(), $linkedAtt->getParentId());

        $emailService2->unlink($draft->getId(), 'attachments', $normalAttachment->getId());
        $unlinkedAtt = $this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $normalAttachment->getId());
        $this->assertNull($unlinkedAtt->getParentId());

        // 4. Sibling endpoints (PATCH /Email/:id & POST /Email with attachmentsIds) must enforce the same rules.
        $this->authenticate(null);
        $unboundInline = $this->getEntityManager()->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'inline-unbound.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'isBeingUploaded' => false,
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $this->authenticate('b1g_att_role_user', password: '1');
        $emailService3 = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(Email::ENTITY_TYPE);

        // 4a. PATCH /Email/:id {"attachmentsIds": []} must NOT unlink bound Inline Attachment for non-admin.
        $patchUnlinkInlineBlocked = false;
        try {
            $emailService3->update($draft->getId(), (object) ['attachmentsIds' => []], UpdateParams::create());
        } catch (Forbidden) {
            $patchUnlinkInlineBlocked = true;
        }
        $this->assertTrue(
            $patchUnlinkInlineBlocked,
            'B1g: PATCH /Email/:id with attachmentsIds=[] must NOT unlink bound Inline Attachment for non-admin.'
        );
        $reloadedBoundInline = $this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $boundInline->getId());
        $this->assertSame($draft->getId(), $reloadedBoundInline->getParentId());

        // 4b. PATCH /Email/:id with Export File or unbound Inline Attachment in attachmentsIds must throw Forbidden.
        foreach ([$unboundExport->getId(), $unboundInline->getId()] as $disallowedId) {
            $patchAddBlocked = false;
            try {
                $emailService3->update(
                    $draft->getId(),
                    (object) ['attachmentsIds' => [$boundInline->getId(), $disallowedId]],
                    UpdateParams::create()
                );
            } catch (Forbidden) {
                $patchAddBlocked = true;
            }
            $this->assertTrue(
                $patchAddBlocked,
                "B1g: PATCH /Email/:id must reject disallowed attachment role ({$disallowedId}) in attachmentsIds."
            );
        }

        // 4c. POST /Email with Export File or unbound Inline Attachment in attachmentsIds must throw Forbidden.
        foreach ([$unboundExport->getId(), $unboundInline->getId()] as $disallowedId) {
            $createAddBlocked = false;
            try {
                $emailService3->create(
                    (object) [
                        'name' => 'B1g Disallowed Create Att',
                        'status' => Email::STATUS_DRAFT,
                        'from' => 'b1g-att@example.test',
                        'to' => 'dest@example.test',
                        'attachmentsIds' => [$disallowedId],
                    ],
                    \Espo\Core\Record\CreateParams::create()
                );
            } catch (Forbidden) {
                $createAddBlocked = true;
            }
            $this->assertTrue(
                $createAddBlocked,
                "B1g: POST /Email must reject disallowed attachment role ({$disallowedId}) in attachmentsIds."
            );
        }

        // 4d. Positive control: PATCH /Email/:id adding & removing a normal Attachment while preserving boundInline succeeds.
        $emailService3->update(
            $draft->getId(),
            (object) ['attachmentsIds' => [$boundInline->getId(), $normalAttachment->getId()]],
            UpdateParams::create()
        );
        $this->assertSame(
            $draft->getId(),
            $this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $normalAttachment->getId())->getParentId()
        );
        $emailService3->update(
            $draft->getId(),
            (object) ['attachmentsIds' => [$boundInline->getId()]],
            UpdateParams::create()
        );
        $this->assertNull(
            $this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $normalAttachment->getId())->getParentId()
        );
        $this->assertSame(
            $draft->getId(),
            $this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $boundInline->getId())->getParentId()
        );

        // 5. Admin symmetry: Admin CANNOT link/add an unbound Inline Attachment via POST link or PATCH attachmentsIds,
        //    but Admin CAN unlink a bound Inline Attachment via both DELETE link and PATCH attachmentsIds=[].
        $this->authenticate(null);
        $adminUser = $this->createUser([
            'userName' => 'b1g_att_role_admin',
            'type' => User::TYPE_ADMIN,
        ], []);
        $boundInline2 = $this->getEntityManager()->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'inline-bound-2.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $draft->getId(),
            'isBeingUploaded' => false,
        ], [SaveOption::CREATED_BY_ID => $adminUser->getId()]);

        $this->authenticate('b1g_att_role_admin', password: '1');
        $adminEmailService = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(Email::ENTITY_TYPE);

        $adminLinkInlineBlocked = false;
        try {
            $adminEmailService->link($draft->getId(), 'attachments', $unboundInline->getId());
        } catch (Forbidden) {
            $adminLinkInlineBlocked = true;
        }
        $this->assertTrue($adminLinkInlineBlocked, 'B1g: Even admin must NOT link an unbound Inline Attachment via Email.attachments.');

        $adminPatchAddInlineBlocked = false;
        try {
            $adminEmailService->update(
                $draft->getId(),
                (object) ['attachmentsIds' => [$boundInline->getId(), $boundInline2->getId(), $unboundInline->getId()]],
                UpdateParams::create()
            );
        } catch (Forbidden) {
            $adminPatchAddInlineBlocked = true;
        }
        $this->assertTrue($adminPatchAddInlineBlocked, 'B1g: Even admin must NOT add an unbound Inline Attachment via PATCH attachmentsIds.');

        // Admin CAN unlink bound Inline Attachment via DELETE /Email/:id/attachments.
        $adminEmailService->unlink($draft->getId(), 'attachments', $boundInline->getId());
        $this->assertNull(
            $this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $boundInline->getId())->getParentId(),
            'B1g: Admin must remain able to unlink a bound Inline Attachment via DELETE /Email/:id/attachments.'
        );

        // Admin CAN also unlink bound Inline Attachment via PATCH /Email/:id {"attachmentsIds": []}.
        $adminEmailService->update($draft->getId(), (object) ['attachmentsIds' => []], UpdateParams::create());
        $this->assertNull(
            $this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $boundInline2->getId())->getParentId(),
            'B1g: Admin must remain able to unlink a bound Inline Attachment via PATCH attachmentsIds=[].'
        );
    }

    public function testB1hDataPrivacyErasorEnforcesEmailImmutabilityAndBlocksAttachment(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser([
            'userName' => 'b1h_dp_email_user',
            'emailAddress' => 'b1h-dp@example.test',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                'Email' => [
                    'create' => Table::LEVEL_YES,
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_ALL,
                    'delete' => Table::LEVEL_ALL,
                ],
                'Attachment' => [
                    'create' => Table::LEVEL_YES,
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_ALL,
                    'delete' => Table::LEVEL_ALL,
                ],
            ],
            'dataPrivacyPermission' => Table::LEVEL_YES,
        ]);

        $sentEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'B1h Sent Immutable',
            'status' => Email::STATUS_SENT,
            'body' => 'Immutable Sent Body',
            'from' => 'b1h-dp@example.test',
            'to' => 'dest@example.test',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);
        $sentAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'sent-doc.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $sentEmail->getId(),
            'isBeingUploaded' => false,
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $sendingEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'B1h Sending In-Flight',
            'status' => Email::STATUS_SENDING,
            'body' => 'In-Flight Body',
            'from' => 'b1h-dp@example.test',
            'to' => 'dest@example.test',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);
        $sendingAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'sending-doc.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $sendingEmail->getId(),
            'isBeingUploaded' => false,
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $importedEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'B1h System Archived',
            'status' => Email::STATUS_ARCHIVED,
            'body' => 'Imported Archived Body',
            'from' => 'external@example.test',
            'to' => 'b1h-dp@example.test',
        ], [SaveOption::CREATED_BY_ID => 'system']);

        $draftEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'B1h Editable Draft',
            'status' => Email::STATUS_DRAFT,
            'body' => 'Draft Body To Erase',
            'from' => 'b1h-dp@example.test',
            'to' => 'dest@example.test',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $this->authenticate('b1h_dp_email_user', password: '1');
        $erasor = $this->getInjectableFactory()->create(\Espo\Tools\DataPrivacy\Erasor::class);

        foreach ([
            ['Sent', $sentEmail->getId(), ['body', 'attachments']],
            ['Sending', $sendingEmail->getId(), ['body', 'attachments']],
            ['Imported Archived', $importedEmail->getId(), ['body']],
        ] as [$label, $emailId, $fields]) {
            $blocked = false;
            try {
                $erasor->erase(Email::ENTITY_TYPE, $emailId, $fields);
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "B1h-F3: Non-admin DataPrivacy\\Erasor must throw Forbidden on {$label} email content/attachments."
            );
        }

        // Direct Attachment erase must also throw Forbidden.
        $attEraseBlocked = false;
        try {
            $erasor->erase(Attachment::ENTITY_TYPE, $sentAtt->getId(), ['name']);
        } catch (Forbidden) {
            $attEraseBlocked = true;
        }
        $this->assertTrue($attEraseBlocked, 'B1h-F3: DataPrivacy\\Erasor must reject direct Attachment erasure.');

        // Direct AppLogRecord erase must also throw Forbidden (QA 12:12 MEDIUM-1).
        $logEraseBlocked = false;
        try {
            $erasor->erase(\Espo\Entities\AppLogRecord::ENTITY_TYPE, 'anylogid000000001', ['message']);
        } catch (Forbidden) {
            $logEraseBlocked = true;
        }
        $this->assertTrue($logEraseBlocked, 'B1h-F3: DataPrivacy\\Erasor must reject AppLogRecord erasure.');

        // Verify zero mutation / deletion occurred on protected emails and attachments.
        $this->authenticate(null);
        $emCheck = $this->getEntityManager();
        $this->assertSame('Immutable Sent Body', $emCheck->getEntityById(Email::ENTITY_TYPE, $sentEmail->getId())->getBody());
        $this->assertNotNull($emCheck->getEntityById(Attachment::ENTITY_TYPE, $sentAtt->getId()));
        $this->assertSame('In-Flight Body', $emCheck->getEntityById(Email::ENTITY_TYPE, $sendingEmail->getId())->getBody());
        $this->assertNotNull($emCheck->getEntityById(Attachment::ENTITY_TYPE, $sendingAtt->getId()));
        $this->assertSame('Imported Archived Body', $emCheck->getEntityById(Email::ENTITY_TYPE, $importedEmail->getId())->getBody());

        // Non-string elements in $fieldList must throw Forbidden cleanly (never fatal Error 500 on string interpolation).
        $nonStringBlocked = false;
        try {
            /** @phpstan-ignore argument.type */
            $erasor->erase(Email::ENTITY_TYPE, $draftEmail->getId(), [(object) ['bad' => 1]]);
        } catch (Forbidden) {
            $nonStringBlocked = true;
        }
        $this->assertTrue($nonStringBlocked, 'B1h-R2: Non-string fieldList element must throw Forbidden cleanly.');

        // Non-admin erasing Email.attachments when a bound Inline Attachment is present must throw Forbidden
        // and leave BOTH the inline attachment AND sibling normal attachment intact (atomic transaction).
        $this->authenticate(null);
        $emSeed = $this->getEntityManager();
        $draftNormalAtt = $emSeed->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'draft-normal.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $draftEmail->getId(),
            'isBeingUploaded' => false,
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);
        $draftInlineAtt = $emSeed->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'draft-inline.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $draftEmail->getId(),
            'isBeingUploaded' => false,
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $this->authenticate('b1h_dp_email_user', password: '1');
        $inlineEraseBlocked = false;
        try {
            $this->getInjectableFactory()->create(\Espo\Tools\DataPrivacy\Erasor::class)
                ->erase(Email::ENTITY_TYPE, $draftEmail->getId(), ['attachments']);
        } catch (Forbidden) {
            $inlineEraseBlocked = true;
        }
        $this->assertTrue($inlineEraseBlocked, 'B1h-R2: Non-admin DataPrivacy\\Erasor must not delete bound Inline Attachment on Draft.');
        $this->assertNotNull($this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $draftInlineAtt->getId()));
        $this->assertNotNull($this->getEntityManager()->getEntityById(Attachment::ENTITY_TYPE, $draftNormalAtt->getId()));

        // Positive control: non-admin CAN still erase body on their own Draft email.
        $this->getInjectableFactory()->create(\Espo\Tools\DataPrivacy\Erasor::class)
            ->erase(Email::ENTITY_TYPE, $draftEmail->getId(), ['body']);
        $this->assertNull($this->getEntityManager()->getEntityById(Email::ENTITY_TYPE, $draftEmail->getId())->getBody());
    }

    public function testB1hEmailUpdateAndCreateSurviveConcurrentDeleteBeforePostSendRefresh(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser([
            'userName' => 'b1h_email_refresh_user',
            'emailAddress' => 'b1h-refresh@example.test',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                'Email' => [
                    'create' => Table::LEVEL_YES,
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_ALL,
                    'delete' => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->setConfigParams([
            'outboundEmailIsShared' => true,
            'outboundEmailFromAddress' => 'b1h-refresh@example.test',
            'smtpServer' => 'localhost',
            'smtpPort' => 25,
        ]);

        // 1. Services\Email::update() when the email is concurrently deleted right after commit
        //    (before AfterUpdate deferred send runs) must NOT crash with RuntimeException in refreshEntity().
        $mockNeverSend = $this->createMock(SendService::class);
        $mockNeverSend->expects($this->never())->method('send');

        $this->auth('b1h_email_refresh_user', password: '1');
        $this->reCreateApplication(
            binding: $this->prepareBinding(
                static function (\Espo\Core\Binding\Binder $binder) use ($mockNeverSend): void {
                    $binder->bindInstance(SendService::class, $mockNeverSend);
                }
            )
        );

        $em = $this->getEntityManager();
        $draft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'B1h Concurrent Delete Update',
            'status' => Email::STATUS_DRAFT,
            'from' => 'b1h-refresh@example.test',
            'to' => 'dest@example.test',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        // Register a post-commit hook ahead of Services\Email::update() by using an outer tx where
        // the row is soft-deleted right before outer commit so AfterUpdate's callback finds !fresh.
        // Also verify standalone update() when AfterUpdate's callback runs after a concurrent delete.
        $emailService = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(Email::ENTITY_TYPE);

        $crashedOnUpdate = false;
        try {
            $em->getTransactionManager()->run(static function () use ($em, $emailService, $draft): void {
                $em->getTransactionManager()->addAfterCommitCallback(static function () use ($em, $draft): void {
                    // Simulate concurrent delete before deferred send runs.
                    $em->getQueryExecutor()->execute(
                        $em->getQueryBuilder()
                            ->update()
                            ->in(Email::ENTITY_TYPE)
                            ->set(['deleted' => true])
                            ->where(['id' => $draft->getId()])
                            ->build()
                    );
                });

                $emailService->update($draft->getId(), (object) ['status' => Email::STATUS_SENDING], UpdateParams::create());
            });
        } catch (\RuntimeException) {
            $crashedOnUpdate = true;
        }

        // Now test standalone (non-nested) update() where a concurrent delete happens right before refreshEntity().
        $draft2 = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'B1h Standalone Concurrent Delete',
            'status' => Email::STATUS_DRAFT,
            'from' => 'b1h-refresh@example.test',
            'to' => 'dest@example.test',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $mockDeleteDuringSend = $this->createMock(SendService::class);
        $mockDeleteDuringSend->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (Email $sentEmail): void {
                $emInner = $this->getEntityManager();
                $emInner->getQueryExecutor()->execute(
                    $emInner->getQueryBuilder()
                        ->update()
                        ->in(Email::ENTITY_TYPE)
                        ->set(['deleted' => true])
                        ->where(['id' => $sentEmail->getId()])
                        ->build()
                );
            });

        $this->auth('b1h_email_refresh_user', password: '1');
        $this->reCreateApplication(
            binding: $this->prepareBinding(
                static function (\Espo\Core\Binding\Binder $binder) use ($mockDeleteDuringSend): void {
                    $binder->bindInstance(SendService::class, $mockDeleteDuringSend);
                }
            )
        );

        $emailServiceStandalone = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(Email::ENTITY_TYPE);

        try {
            $emailServiceStandalone->update($draft2->getId(), (object) ['status' => Email::STATUS_SENDING], UpdateParams::create());
        } catch (\RuntimeException) {
            $crashedOnUpdate = true;
        }
        $this->assertFalse(
            $crashedOnUpdate,
            'B1h-F5: Services\\Email::update() must not crash with RuntimeException when email is concurrently deleted before post-send refreshEntity().'
        );

        // 2. Services\Email::create(status='Sending') surviving concurrent delete right before refreshEntity().
        $mockSenderCreateDelete = $this->createMock(MailSender::class);
        $mockSenderCreateDelete->method('withSmtpParams')->willReturnSelf();
        $mockSenderCreateDelete->method('withParams')->willReturnSelf();
        $mockSenderCreateDelete->method('withMessageContainer')->willReturnSelf();
        $mockSenderCreateDelete->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (Email $sentEmail): void {
                $sentEmail->setStatus(Email::STATUS_SENT);
                $emInner = $this->getEntityManager();
                $emInner->getQueryExecutor()->execute(
                    $emInner->getQueryBuilder()
                        ->update()
                        ->in(Email::ENTITY_TYPE)
                        ->set(['deleted' => true])
                        ->where(['id' => $sentEmail->getId()])
                        ->build()
                );
            });
        $mockEmailSenderCreate = $this->createMock(EmailSender::class);
        $mockEmailSenderCreate->method('create')->willReturn($mockSenderCreateDelete);

        $this->auth('b1h_email_refresh_user', password: '1');
        $this->reCreateApplication(
            binding: $this->prepareBinding(
                static function (\Espo\Core\Binding\Binder $binder) use ($mockEmailSenderCreate): void {
                    $binder->bindInstance(EmailSender::class, $mockEmailSenderCreate);
                }
            )
        );

        $emailServiceCreate = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(Email::ENTITY_TYPE);

        $crashedOnCreate = false;
        try {
            $emailServiceCreate->create(
                (object) [
                    'name' => 'B1h Concurrent Delete Create',
                    'status' => Email::STATUS_SENDING,
                    'from' => 'b1h-refresh@example.test',
                    'to' => 'dest@example.test',
                ],
                CreateParams::create()
            );
        } catch (\RuntimeException) {
            $crashedOnCreate = true;
        }
        $this->assertFalse(
            $crashedOnCreate,
            'B1h-F5: Services\\Email::create() must not crash with RuntimeException when email is concurrently deleted before post-send refreshEntity().'
        );

        $this->auth(null);
        $this->reCreateApplication();
    }

    public function testB1jEmailTemplateSubjectAndHtmlizerPostProcessEnforceAttachmentAcl(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'b1j_htmlizer_admin',
            'type' => User::TYPE_ADMIN,
        ]);
        $regUser = $this->createUser([
            'userName' => 'b1j_htmlizer_reg',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                Account::ENTITY_TYPE => ['read' => Table::LEVEL_ALL, 'edit' => Table::LEVEL_ALL],
                \Espo\Entities\EmailTemplate::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Attachment::ENTITY_TYPE => ['read' => Table::LEVEL_OWN],
            ],
        ]);
        $regUser = $em->getEntityById(User::ENTITY_TYPE, $regUser->getId());
        $admin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());

        $privateAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'admin-secret-export.csv',
            'type' => 'text/csv',
            'role' => Attachment::ROLE_EXPORT_FILE,
            'size' => 12,
        ], [
            SaveOption::CREATED_BY_ID => $admin->getId(),
        ]);

        $probeUrl = '?entryPoint=attachment&id=' . $privateAtt->getId();
        $account = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => $probeUrl,
        ]);
        $template = $em->createEntity(\Espo\Entities\EmailTemplate::ENTITY_TYPE, [
            'name' => 'B1j Subject Probe Template',
            'subject' => '{{{name}}}',
            'body' => 'Body {{{name}}}',
            'isHtml' => true,
        ]);

        // 1. EmailTemplate\Processor::process() must NOT rewrite attachment URLs in subject into filesystem paths.
        $processor = $this->getInjectableFactory()->create(\Espo\Tools\EmailTemplate\Processor::class);
        $res = $processor->process(
            $template,
            \Espo\Tools\EmailTemplate\Params::create()->withApplyAcl(true),
            \Espo\Tools\EmailTemplate\Data::create()->withParent($account)->withUser($regUser)
        );
        $this->assertStringNotContainsString(
            'data/upload',
            $res->getSubject(),
            'B1j/AF-05: EmailTemplate subject must not leak internal Attachment storage path.'
        );
        $this->assertSame($probeUrl, $res->getSubject());

        // 2. Htmlizer::postProcessHtml() with skipInlineAttachmentHandling=false (e.g. PDF) MUST enforce Attachment ACL.
        $htmlizerFactory = $this->getInjectableFactory()->create(\Espo\Core\Htmlizer\HtmlizerFactory::class);
        $regHtmlizer = $htmlizerFactory->createForUser($regUser);
        $renderedForReg = $regHtmlizer->render($account, '{{{name}}}', null, false, false);
        $this->assertSame(
            '',
            $renderedForReg,
            'B1j/AF-05: Htmlizer::postProcessHtml() must not disclose storage path of unreadable Attachment.'
        );

        // Positive control: Admin retains Attachment path resolution when skipInlineAttachmentHandling=false.
        $adminHtmlizer = $htmlizerFactory->createForUser($admin);
        $renderedForAdmin = $adminHtmlizer->render($account, '{{{name}}}', null, false, false);
        $this->assertStringContainsString(
            $privateAtt->getSourceId(),
            $renderedForAdmin,
            'B1j/AF-05 positive control: Admin retains PDF inline attachment path resolution.'
        );
    }

    #[\integration\Core\NoTransaction]
    public function testB1jDataPrivacyErasorNonEmailIsTransactionalAndBlocksUploadingAttachment(): void
    {
        $em = $this->getEntityManager();
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');

        $admin = $this->createUser([
            'userName' => 'b1j_erasor_admin',
            'type' => User::TYPE_ADMIN,
        ]);
        $admin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());

        // 1. Single FILE field with isBeingUploaded=true MUST throw Forbidden and NOT silently clear fileId.
        $doc = $em->createEntity('Document', ['name' => 'B1j Uploading Doc']);
        $uploadingFile = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'in-progress.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => 'Document',
            'parentId' => $doc->getId(),
            'field' => 'file',
            'isBeingUploaded' => true,
        ]);
        $doc->set('fileId', $uploadingFile->getId());
        $em->saveEntity($doc);

        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);
        $adminBinding = \Espo\Core\Binding\BindingContainerBuilder::create()
            ->bindInstance(User::class, $admin)
            ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($admin))
            ->build();
        $erasor = $this->getInjectableFactory()->createWithBinding(\Espo\Tools\DataPrivacy\Erasor::class, $adminBinding);

        $docBlocked = false;
        try {
            $erasor->erase('Document', $doc->getId(), ['file']);
        } catch (Forbidden) {
            $docBlocked = true;
        }
        $this->assertTrue(
            $docBlocked,
            'B1j/AF-09: DataPrivacy\\Erasor must reject erasing a FILE field whose Attachment isBeingUploaded.'
        );
        $reloadedDoc = $em->getEntityById('Document', $doc->getId());
        $this->assertSame(
            $uploadingFile->getId(),
            $reloadedDoc->get('fileId'),
            'B1j/AF-09: Rejected FILE erase must NOT silently detach fileId.'
        );

        // 2. Transactional atomicity on non-Email erase: a Note with [completedFile (on disk), uploadingFile]
        //    failing mid-erase MUST roll back completedFile DB row AND preserve its physical file on disk.
        $note = $em->createEntity(\Espo\Entities\Note::ENTITY_TYPE, [
            'type' => 'Post',
            'post' => 'B1j Tx Note',
        ]);
        $completedAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'a-completed.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => \Espo\Entities\Note::ENTITY_TYPE,
            'parentId' => $note->getId(),
            'field' => 'attachments',
            'isBeingUploaded' => false,
            'contents' => 'precious-non-email-data',
        ]);
        $uploadingAtt2 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'z-uploading.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => \Espo\Entities\Note::ENTITY_TYPE,
            'parentId' => $note->getId(),
            'field' => 'attachments',
            'isBeingUploaded' => true,
        ]);
        $this->assertTrue($fileStorageManager->exists($completedAtt));

        $noteBlocked = false;
        try {
            $erasor->erase(\Espo\Entities\Note::ENTITY_TYPE, $note->getId(), ['attachments']);
        } catch (Forbidden) {
            $noteBlocked = true;
        }
        $this->assertTrue(
            $noteBlocked,
            'B1j/AF-09: Note attachments erase must throw Forbidden when any attachment isBeingUploaded.'
        );
        $this->assertNotNull(
            $em->getEntityById(Attachment::ENTITY_TYPE, $completedAtt->getId()),
            'B1j/AF-09: Failed non-Email erase must roll back earlier Attachment DB removal.'
        );
        $this->assertTrue(
            $fileStorageManager->exists($completedAtt),
            'B1j/AF-09: Failed non-Email erase must NOT unlink physical file before transaction commits.'
        );

        // Positive control: once upload finishes, Note.attachments erase genuinely deletes attachments & physical files.
        $uploadingAtt2->set('isBeingUploaded', false);
        $em->saveEntity($uploadingAtt2);
        $erasor->erase(\Espo\Entities\Note::ENTITY_TYPE, $note->getId(), ['attachments']);
        $this->assertNull(
            $em->getEntityById(Attachment::ENTITY_TYPE, $completedAtt->getId()),
            'B1j/AF-09 positive control: Erasing completed Note.attachments must remove Attachment DB row.'
        );
        $this->assertFalse(
            $fileStorageManager->exists($completedAtt),
            'B1j/AF-09 positive control: Erasing completed Note.attachments must remove physical file after commit.'
        );

        // 3. Cross-field transactional rollback: erasing ['emailAddress', 'avatar'] on a regular User
        //    mutates EmailAddress FIRST, then throws Forbidden on uploading avatar -> EmailAddress MUST roll back!
        $targetUser = $this->createUser([
            'userName' => 'b1j_erasor_rollback_user',
            'type' => User::TYPE_REGULAR,
            'emailAddress' => 'b1j-preserve-me@example.test',
        ]);
        $uploadingAvatar = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'avatar-uploading.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => User::ENTITY_TYPE,
            'parentId' => $targetUser->getId(),
            'field' => 'avatar',
            'isBeingUploaded' => true,
        ]);
        $targetUser->set('avatarId', $uploadingAvatar->getId());
        $em->saveEntity($targetUser);

        $userEraseBlocked = false;
        try {
            $erasor->erase(User::ENTITY_TYPE, $targetUser->getId(), ['emailAddress', 'avatar']);
        } catch (Forbidden) {
            $userEraseBlocked = true;
        }
        $this->assertTrue($userEraseBlocked);
        $reloadedTargetUser = $em->getEntityById(User::ENTITY_TYPE, $targetUser->getId());
        $this->assertSame(
            'b1j-preserve-me@example.test',
            $reloadedTargetUser->get('emailAddress'),
            'B1j/AF-09: Rolled-back non-Email erase must NOT leave EmailAddress overwritten with ERASED:...'
        );
    }

    public function testB1mSystemOutboundEmailAndTemplateMergeDoNotExfiltratePrivateAttachmentsThroughRealSender(): void
    {
        $em = $this->getEntityManager();
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');

        $victimExport = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'ceo-payroll.csv',
            'type' => 'text/csv',
            'role' => Attachment::ROLE_EXPORT_FILE,
            'size' => 19,
        ]);
        $fileStorageManager->putContents($victimExport, 'SECRET-PAYROLL-9999');

        $victimInline = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'private-board.png',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'size' => 19,
        ]);
        $fileStorageManager->putContents($victimInline, 'SECRET-INLINE-88888');

        $capturedMessages = [];
        $mockTransport = $this->createMock(\Symfony\Component\Mailer\Transport\TransportInterface::class);
        $mockTransport->method('send')
            ->willReturnCallback(static function (\Symfony\Component\Mime\RawMessage $msg) use (&$capturedMessages): ?\Symfony\Component\Mailer\SentMessage {
                $capturedMessages[] = $msg;

                return null;
            });

        $mockPreparator = $this->createMock(\Espo\Core\Mail\Sender\TransportPreparator::class);
        $mockPreparator->method('prepare')->willReturn($mockTransport);

        $mockPreparatorFactory = $this->createMock(\Espo\Core\Mail\Sender\TransportPreparatorFactory::class);
        $mockPreparatorFactory->method('create')->willReturn($mockPreparator);

        $mockAccount = $this->createMock(\Espo\Core\Mail\Account\Account::class);
        $mockAccount->method('getSmtpParams')->willReturn(
            \Espo\Core\Mail\SmtpParams::create('127.0.0.1', 2525)
                ->withFromAddress('noreply@example.test')
        );
        $mockAccountProvider = $this->createMock(\Espo\Core\Mail\Account\SendingAccountProvider::class);
        $mockAccountProvider->method('getSystem')->willReturn($mockAccount);

        $realFactory = $this->getInjectableFactory();
        $senderBinding = \Espo\Core\Binding\BindingContainerBuilder::create()
            ->bindInstance(\Espo\Core\Mail\Sender\TransportPreparatorFactory::class, $mockPreparatorFactory)
            ->bindInstance(\Espo\Core\Mail\Account\SendingAccountProvider::class, $mockAccountProvider)
            ->build();

        $wrappedInjectableFactory = $this->createMock(\Espo\Core\InjectableFactory::class);
        $wrappedInjectableFactory->method('createWithBinding')
            ->willReturnCallback(static fn (): \Espo\Core\Mail\Sender => $realFactory->createWithBinding(
                \Espo\Core\Mail\Sender::class,
                $senderBinding
            ));

        $realEmailSender = new \Espo\Core\Mail\EmailSender(
            $this->getConfig(),
            $mockAccountProvider,
            $wrappedInjectableFactory
        );

        // 1. Real EmailReminder with attacker-controlled Meeting.name referencing private attachments -> real Mail\Sender.
        $attacker = $this->createUser([
            'userName' => 'b1m_reminder_attacker',
            'type' => User::TYPE_REGULAR,
            'emailAddress' => 'attacker@example.test',
        ], [
            'data' => [
                \Espo\Modules\Crm\Entities\Meeting::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'own'],
            ],
        ]);
        $attacker = $em->getEntityById(User::ENTITY_TYPE, $attacker->getId());

        $meeting = $em->createEntity(\Espo\Modules\Crm\Entities\Meeting::ENTITY_TYPE, [
            'name' => 'Agenda ?entryPoint=attachment&id=' . $victimExport->getId() .
                ' <img src="?entryPoint=attachment&id=' . $victimInline->getId() . '">',
            'dateStart' => '2026-12-01 10:00:00',
            'dateEnd' => '2026-12-01 11:00:00',
            'assignedUserId' => $attacker->getId(),
            'usersIds' => [$attacker->getId()],
        ]);
        $reminder = $em->createEntity(\Espo\Modules\Crm\Entities\Reminder::ENTITY_TYPE, [
            'entityType' => \Espo\Modules\Crm\Entities\Meeting::ENTITY_TYPE,
            'entityId' => $meeting->getId(),
            'userId' => $attacker->getId(),
            'type' => 'Email',
            'remindAt' => '2026-12-01 09:45:00',
        ]);

        $emailReminder = $this->getInjectableFactory()->createWithBinding(
            \Espo\Modules\Crm\Tools\Reminder\Sender\EmailReminder::class,
            \Espo\Core\Binding\BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\Mail\EmailSender::class, $realEmailSender)
                ->build()
        );
        $emailReminder->send($reminder);

        $this->assertCount(1, $capturedMessages, 'EmailReminder must dispatch 1 email through real Mail\\Sender.');
        /** @var \Symfony\Component\Mime\Email $sentReminderMsg */
        $sentReminderMsg = $capturedMessages[0];
        $this->assertCount(
            0,
            $sentReminderMsg->getAttachments(),
            'B1m/CRITICAL-1: System EmailReminder must attach 0 private inline attachments via real Mail\\Sender.'
        );
        $rawMime = $sentReminderMsg->toString();
        $this->assertStringNotContainsString(
            'SECRET-PAYROLL-9999',
            $rawMime,
            'B1m/CRITICAL-1: Private EXPORT_FILE contents must NOT leak into outbound EmailReminder MIME.'
        );
        $this->assertStringNotContainsString(
            'SECRET-INLINE-88888',
            $rawMime,
            'B1m/CRITICAL-1: Private INLINE_ATTACHMENT contents must NOT leak into outbound EmailReminder MIME.'
        );

        // 2. Unauthenticated/applyAcl=false EmailTemplate\Processor merge (LeadCapture/AfterFetch vector):
        //    untrusted Lead.firstName injecting <img src="?entryPoint=attachment&id=..."> must be neutralized.
        $lead = $em->createEntity(\Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE, [
            'firstName' => '<img src="?entryPoint=attachment&id=' . $victimInline->getId() . '">',
            'lastName' => 'Probe',
        ]);
        $tpl = $em->createEntity(\Espo\Entities\EmailTemplate::ENTITY_TYPE, [
            'name' => 'B1m AutoReply Template',
            'subject' => 'Welcome',
            'body' => '<p>Hello {Lead.firstName}</p>',
            'isHtml' => true,
        ]);

        $tplProcessor = $this->getInjectableFactory()->create(\Espo\Tools\EmailTemplate\Processor::class);
        $tplResult = $tplProcessor->process(
            $tpl,
            \Espo\Tools\EmailTemplate\Params::create()->withApplyAcl(false),
            \Espo\Tools\EmailTemplate\Data::create()->withEntityHash(['Lead' => $lead])
        );

        $tplEmail = $em->getRDBRepositoryByClass(Email::class)->getNew();
        $tplEmail->addToAddress('lead@example.test');
        $tplEmail->setSubject($tplResult->getSubject());
        $tplEmail->setBody($tplResult->getBody());
        $tplEmail->setIsHtml(true);

        $realEmailSender->create()->send($tplEmail);
        $this->assertCount(2, $capturedMessages);
        /** @var \Symfony\Component\Mime\Email $sentTplMsg */
        $sentTplMsg = $capturedMessages[1];
        $this->assertCount(
            0,
            $sentTplMsg->getAttachments(),
            'B1m/CRITICAL-1: Untrusted entity placeholder in EmailTemplate\\Processor must NOT trigger inline attachment exfiltration.'
        );
        $this->assertStringNotContainsString('SECRET-INLINE-88888', $sentTplMsg->toString());

        // 3. Explicit Sender::withoutInlineAttachments() must block inline extraction even on non-system HTML email.
        $ownInline = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'logo.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'size' => 12,
        ]);
        $fileStorageManager->putContents($ownInline, 'LOGO-OK-1234');

        $composedEmail = $em->getRDBRepositoryByClass(Email::class)->getNew();
        $composedEmail->addToAddress('recipient@example.test');
        $composedEmail->setSubject('Composed');
        $composedEmail->setBody('<p><img src="?entryPoint=attachment&id=' . $ownInline->getId() . '"></p>');
        $composedEmail->setIsHtml(true);

        $realEmailSender->withoutInlineAttachments()->send($composedEmail);
        $this->assertCount(3, $capturedMessages);
        /** @var \Symfony\Component\Mime\Email $skippedMsg */
        $skippedMsg = $capturedMessages[2];
        $this->assertCount(
            0,
            $skippedMsg->getAttachments(),
            'B1m/CRITICAL-1: Sender::withoutInlineAttachments() must suppress inline attachment extraction.'
        );

        // 4. Positive control: normal composed HTML email with valid own ROLE_INLINE_ATTACHMENT still embeds cid inline part.
        $realEmailSender->create()->send($composedEmail);
        $this->assertCount(4, $capturedMessages);
        /** @var \Symfony\Component\Mime\Email $normalMsg */
        $normalMsg = $capturedMessages[3];
        $this->assertCount(
            1,
            $normalMsg->getAttachments(),
            'B1m/CRITICAL-1 positive control: Normal composed HTML email retains valid inline attachment.'
        );
        $this->assertStringContainsString('cid:' . $ownInline->getId() . '@espo', (string) $normalMsg->getHtmlBody());

        // 5. BLOCKER-1 regression guard: lowercase `?entrypoint=attachment` must NOT bypass BodyCheck or be extracted by Email.
        $caseBypassEmail = $em->getRDBRepositoryByClass(Email::class)->getNew();
        $caseBypassEmail->addToAddress('recipient@example.test');
        $caseBypassEmail->setSubject('Case Probe');
        $caseBypassEmail->setBody('<p><img src="?entrypoint=attachment&id=' . $victimInline->getId() . '"></p>');
        $caseBypassEmail->setIsHtml(true);
        $realEmailSender->create()->send($caseBypassEmail);
        $this->assertCount(5, $capturedMessages);
        /** @var \Symfony\Component\Mime\Email $caseBypassMsg */
        $caseBypassMsg = $capturedMessages[4];
        $this->assertCount(
            0,
            $caseBypassMsg->getAttachments(),
            'B1m/BLOCKER-1: Lowercase ?entrypoint=attachment must NOT extract inline attachments.'
        );

        // 6. BLOCKER-2 & BLOCKER-3: Confused-deputy MassEmail/Compose (applyAcl=true as Admin) must neutralize
        //    unrelated KB inline attachment injected via Lead.firstName (both literal & entity-encoded suffix/ID),
        //    while preserving legitimate template-authored inline image.
        $kbArticle = $em->createEntity(\Espo\Modules\Crm\Entities\KnowledgeBaseArticle::ENTITY_TYPE, [
            'name' => 'Confidential KB',
        ]);
        $kbPrivateInline = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'kb-secret.png',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'parentType' => \Espo\Modules\Crm\Entities\KnowledgeBaseArticle::ENTITY_TYPE,
            'parentId' => $kbArticle->getId(),
            'size' => 17,
        ]);
        $fileStorageManager->putContents($kbPrivateInline, 'SECRET-KB-CONFID!');

        $admin = $this->createUser(['userName' => 'b1m_deputy_admin', 'type' => User::TYPE_ADMIN]);
        $admin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());

        $deputyLead = $em->createEntity(\Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE, [
            'firstName' => 'LeadDeputy',
            'lastName' => 'Probe',
            'description' =>
                '<img src="?entryPoint=attachment&id=' . $kbPrivateInline->getId() . '">' .
                '<img src="?entryPoint=attachment&#38;id=' . $kbPrivateInline->getId() . '">' .
                '<img src="?entryPoint=attachment&AMP;id=' . $kbPrivateInline->getId() . '">' .
                '<img src="?entryPoint=attachment&amp;id=&#97;' . substr($kbPrivateInline->getId(), 1) . '">',
        ]);
        $deputyTpl = $em->createEntity(\Espo\Entities\EmailTemplate::ENTITY_TYPE, [
            'name' => 'B1m Deputy MassEmail Template',
            'subject' => 'Promo',
            'body' => '<p><img src="?entryPoint=attachment&amp;id=' . $ownInline->getId() . '"> Hi {Lead.description}</p>',
            'isHtml' => true,
        ]);

        $deputyResult = $tplProcessor->process(
            $deputyTpl,
            \Espo\Tools\EmailTemplate\Params::create()->withApplyAcl(true),
            \Espo\Tools\EmailTemplate\Data::create()
                ->withEntityHash(['Lead' => $deputyLead])
                ->withUser($admin)
        );
        $this->assertStringNotContainsString(
            '?entryPoint=attachment&id=' . $kbPrivateInline->getId(),
            $deputyResult->getBody(),
            'B1m/BLOCKER-2: applyAcl=true Admin merge must neutralize unrelated KB inline attachment injected via Lead.firstName.'
        );
        $this->assertStringNotContainsString(
            '?entryPoint=attachment&#38;id=',
            $deputyResult->getBody(),
            'B1m/BLOCKER-3: Entity-encoded &#38; separator must be neutralized.'
        );
        $this->assertStringNotContainsString(
            '?entryPoint=attachment&AMP;id=',
            $deputyResult->getBody(),
            'B1m/BLOCKER-3: Uppercase &AMP; separator must be neutralized.'
        );
        $this->assertStringNotContainsString(
            '?entryPoint=attachment&amp;id=&#97;',
            $deputyResult->getBody(),
            'B1m/BLOCKER-3: Entity-encoded ID character must be neutralized.'
        );

        $deputyEmail = $em->getRDBRepositoryByClass(Email::class)->getNew();
        $deputyEmail->addToAddress('deputy-lead@example.test');
        $deputyEmail->setSubject($deputyResult->getSubject());
        $deputyEmail->setBody($deputyResult->getBody());
        $deputyEmail->setIsHtml(true);
        $realEmailSender->create()->send($deputyEmail);
        $this->assertCount(6, $capturedMessages);
        /** @var \Symfony\Component\Mime\Email $deputyMsg */
        $deputyMsg = $capturedMessages[5];
        $this->assertCount(
            1,
            $deputyMsg->getAttachments(),
            'B1m/BLOCKER-2: Only the legitimate template-authored inline image (1), NOT the injected KB image, may be attached.'
        );
        $this->assertStringNotContainsString('SECRET-KB-CONFID!', $deputyMsg->toString());
        $this->assertStringContainsString('cid:' . $ownInline->getId() . '@espo', (string) $deputyMsg->getHtmlBody());
    }
}
