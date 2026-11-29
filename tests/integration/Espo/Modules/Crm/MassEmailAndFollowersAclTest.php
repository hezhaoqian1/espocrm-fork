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

namespace tests\integration\Espo\Modules\Crm;

use Espo\Core\Acl\Table;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailTemplate;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\Job as JobEntity;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Role;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\EmailQueueItem;
use Espo\Modules\Crm\Entities\MassEmail;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Modules\Crm\Jobs\ProcessMassEmail;
use Espo\Modules\Crm\Tools\Campaign\LogService as CampaignLogService;
use Espo\Modules\Crm\Tools\MassEmail\QueueCreator;
use Espo\Modules\Crm\Tools\MassEmail\SendingProcessor;
use Espo\Modules\Crm\Tools\MassEmail\Service as MassEmailService;
use Espo\Tools\EmailTemplate\Data as EmailTemplateData;
use Espo\Tools\EmailTemplate\Params as EmailTemplateParams;
use Espo\Tools\EmailTemplate\Processor as EmailTemplateProcessor;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Jobs\RunIdle;
use Espo\Tools\Import\Service as ImportService;
use Espo\Tools\Notification\NoteNotifyParams;
use Espo\Tools\Notification\Service as NotificationService;
use Espo\Tools\Stream\Jobs\AutoFollow;
use Espo\Tools\Stream\Jobs\ControlFollowers;
use Espo\Tools\Stream\Service as StreamService;
use RuntimeException;
use tests\integration\Core\BaseTestCase;

class MassEmailAndFollowersAclTest extends BaseTestCase
{
    public function testProcessMassEmailAndTestSendEnforceCreatorAclFieldAclExclusionsAndAtomicClaim(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('outboundEmailFromAddress', 'marketing@example.test');
        $configWriter->set('smtpServer', 'smtp.example.test');
        $configWriter->set('siteUrl', 'https://crm.example.test');
        $configWriter->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $restrictedCreator = $this->createUser([
            'userName' => 'me_restricted',
            'emailAddress' => 'me-restricted@example.test',
        ], [
            Role::FIELD_DATA => [
                Campaign::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                MassEmail::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                EmailTemplate::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_OWN],
                TargetList::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_OWN],
                Contact::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_OWN],
            ],
            Role::FIELD_FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    'description' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        $otherUser = $this->createUser([
            'userName' => 'me_other',
            'emailAddress' => 'me-other@example.test',
        ], []);

        $deactivatedCreator = $this->createUser([
            'userName' => 'me_deactivated',
            'emailAddress' => 'me-deactivated@example.test',
        ], [
            Role::FIELD_DATA => [
                Campaign::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                MassEmail::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                EmailTemplate::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                TargetList::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Contact::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);

        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'AliceOwn',
            'lastName' => 'Visible',
            'emailAddress' => 'alice-own@example.test',
            'description' => 'CONFIDENTIAL_CONTACT_DESCRIPTION',
            'assignedUserId' => $restrictedCreator->getId(),
        ]);
        $foreignContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'BobForeign',
            'lastName' => 'Hidden',
            'emailAddress' => 'bob-foreign@example.test',
            'description' => 'FOREIGN_SECRET',
            'assignedUserId' => $otherUser->getId(),
        ]);
        $excludedOwnContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'CharlieExcluded',
            'lastName' => 'OptedOut',
            'emailAddress' => 'charlie-excluded@example.test',
            'assignedUserId' => $restrictedCreator->getId(),
        ]);
        $deactivatedTarget = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'DanaDeact',
            'lastName' => 'Target',
            'emailAddress' => 'dana-deact@example.test',
            'assignedUserId' => $deactivatedCreator->getId(),
        ]);

        // Own target list includes own, foreign (unreadable), and excluded own contacts.
        $ownTargetList = $em->createEntity(TargetList::ENTITY_TYPE, [
            'name' => 'Own Target List',
            'assignedUserId' => $restrictedCreator->getId(),
        ], [SaveOption::CREATED_BY_ID => $restrictedCreator->getId()]);
        $em->getRelation($ownTargetList, 'contacts')->relate($ownContact);
        $em->getRelation($ownTargetList, 'contacts')->relate($foreignContact);
        $em->getRelation($ownTargetList, 'contacts')->relate($excludedOwnContact);

        // Legal excluding target list is owned by another user (unreadable by creator, yet MUST still exclude!).
        $unreadableExcludingList = $em->createEntity(TargetList::ENTITY_TYPE, [
            'name' => 'Global Legal Suppression List',
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId()]);
        $em->getRelation($unreadableExcludingList, 'contacts')->relate($excludedOwnContact);

        $deactivatedTargetList = $em->createEntity(TargetList::ENTITY_TYPE, [
            'name' => 'Deactivated Target List',
            'assignedUserId' => $deactivatedCreator->getId(),
        ], [SaveOption::CREATED_BY_ID => $deactivatedCreator->getId()]);
        $em->getRelation($deactivatedTargetList, 'contacts')->relate($deactivatedTarget);

        $ownTemplate = $em->createEntity(EmailTemplate::ENTITY_TYPE, [
            'name' => 'Own Template',
            'subject' => 'Hello {Contact.firstName} {{description}}',
            'body' => 'Body: {Contact.firstName} | Placeholder={Contact.description} | Hbs={{description}}',
            'isHtml' => true,
            'assignedUserId' => $restrictedCreator->getId(),
        ], [SaveOption::CREATED_BY_ID => $restrictedCreator->getId()]);

        $foreignTemplate = $em->createEntity(EmailTemplate::ENTITY_TYPE, [
            'name' => 'Secret Foreign Template',
            'subject' => 'Secret Foreign Subject',
            'body' => 'Secret Foreign Body',
            'isHtml' => true,
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId()]);

        $campaign = $em->createEntity(Campaign::ENTITY_TYPE, [
            'name' => 'Audit Mass Campaign',
            'type' => Campaign::TYPE_EMAIL,
            'status' => Campaign::STATUS_ACTIVE,
        ]);

        $massEmailRestricted = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Restricted Mass Email',
            'status' => MassEmail::STATUS_PENDING,
            'startAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $ownTemplate->getId(),
            'targetListsIds' => [$ownTargetList->getId()],
            'excludingTargetListsIds' => [$unreadableExcludingList->getId()],
            'fromAddress' => 'marketing@example.test',
        ], [SaveOption::CREATED_BY_ID => $restrictedCreator->getId()]);

        $massEmailDeactivated = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Deactivated Creator Mass Email',
            'status' => MassEmail::STATUS_PENDING,
            'startAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $ownTemplate->getId(),
            'targetListsIds' => [$deactivatedTargetList->getId()],
            'fromAddress' => 'marketing@example.test',
        ], [SaveOption::CREATED_BY_ID => $deactivatedCreator->getId()]);

        // Pre-queued In Process MassEmail whose target is unreadable by creator (revoked between queue & send).
        $massEmailRevokedTarget = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Revoked Target Mass Email',
            'status' => MassEmail::STATUS_IN_PROCESS,
            'startAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $ownTemplate->getId(),
            'fromAddress' => 'marketing@example.test',
        ], [SaveOption::CREATED_BY_ID => $restrictedCreator->getId()]);
        $revokedQueueItem = $em->createEntity(EmailQueueItem::ENTITY_TYPE, [
            'massEmailId' => $massEmailRevokedTarget->getId(),
            'status' => EmailQueueItem::STATUS_PENDING,
            'targetId' => $foreignContact->getId(),
            'targetType' => Contact::ENTITY_TYPE,
            'isTest' => false,
        ]);

        // Deactivate creator after scheduling.
        $deactivatedCreator->set('isActive', false);
        $em->saveEntity($deactivatedCreator);

        // Execute ProcessMassEmail in system/cron context.
        $this->authenticate(null);
        $em = $this->getEntityManager();

        /** @var array<string, list<array{subject: string, body: string}>> $sent */
        $sent = [];
        $mockSender = $this->createMock(MailSender::class);
        $mockSender->method('withSmtpParams')->willReturnSelf();
        $mockSender->method('withParams')->willReturnSelf();
        $mockSender->method('withAttachments')->willReturnSelf();
        $mockSender->method('withEnvelopeFromAddress')->willReturnSelf();
        $mockSender->method('withAddedHeader')->willReturnSelf();
        $mockSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$sent): void {
                $to = $email->getToAddressList()[0] ?? '';
                $sent[$to][] = [
                    'subject' => (string) $email->getSubject(),
                    'body' => (string) $email->getBody(),
                ];
            }
        );
        $mockEmailSender = $this->createMock(EmailSender::class);
        $mockEmailSender->method('create')->willReturn($mockSender);

        $binding = BindingContainerBuilder::create()
            ->bindInstance(EmailSender::class, $mockEmailSender)
            ->build();

        $sendingProcessor = $this->getInjectableFactory()->createWithBinding(SendingProcessor::class, $binding);
        $queueCreator = $this->getInjectableFactory()->create(QueueCreator::class);
        $job = $this->getInjectableFactory()->createWith(ProcessMassEmail::class, [
            'processor' => $sendingProcessor,
            'queue' => $queueCreator,
        ]);

        $job->run();

        // 1. Only own non-excluded Contact received the email.
        $this->assertArrayHasKey('alice-own@example.test', $sent);
        $this->assertCount(1, $sent['alice-own@example.test']);
        $this->assertArrayNotHasKey(
            'bob-foreign@example.test',
            $sent,
            'MassEmail must not send to Contacts unreadable by creator (neither via QueueCreator nor SendingProcessor).'
        );
        $this->assertArrayNotHasKey(
            'charlie-excluded@example.test',
            $sent,
            'MassEmail excludingTargetLists must remain unfiltered so legal suppressions always apply.'
        );
        $this->assertArrayNotHasKey(
            'dana-deact@example.test',
            $sent,
            'MassEmail created by a deactivated user must not send.'
        );

        // 2. Forbidden Contact.description must be stripped from BOTH placeholder and Handlebars rendering.
        $alicePayload = $sent['alice-own@example.test'][0]['subject'] . ' ' . $sent['alice-own@example.test'][0]['body'];
        $this->assertStringContainsString('AliceOwn', $alicePayload);
        $this->assertStringNotContainsString(
            'CONFIDENTIAL_CONTACT_DESCRIPTION',
            $alicePayload,
            'MassEmail SendingProcessor must enforce creator field-level ACL when rendering EmailTemplate.'
        );

        // 3. Status transitions: restricted -> Complete, deactivated -> Failed, revoked target item -> Failed.
        $em->refreshEntity($massEmailRestricted);
        $this->assertSame(MassEmail::STATUS_COMPLETE, $massEmailRestricted->getStatus());

        $em->refreshEntity($massEmailDeactivated);
        $this->assertSame(
            MassEmail::STATUS_FAILED,
            $massEmailDeactivated->getStatus(),
            'Deactivated creator MassEmail must be marked Failed (not left Pending forever).'
        );

        $em->refreshEntity($revokedQueueItem);
        $this->assertSame(
            EmailQueueItem::STATUS_FAILED,
            $revokedQueueItem->getStatus(),
            'Queued item targeting an unreadable record must be marked Failed at send time.'
        );

        // 4. Synchronous MassEmail\Service::processTest() rejects unreadable EmailTemplate and enforces field ACL.
        $massEmailForeignTpl = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Mass Email With Foreign Template',
            'status' => MassEmail::STATUS_DRAFT,
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $foreignTemplate->getId(),
            'fromAddress' => 'marketing@example.test',
        ], [SaveOption::CREATED_BY_ID => $restrictedCreator->getId()]);

        $this->authenticate('me_restricted', password: '1');
        $testSent = [];
        $testMockSender = $this->createMock(MailSender::class);
        $testMockSender->method('withSmtpParams')->willReturnSelf();
        $testMockSender->method('withParams')->willReturnSelf();
        $testMockSender->method('withAttachments')->willReturnSelf();
        $testMockSender->method('withEnvelopeFromAddress')->willReturnSelf();
        $testMockSender->method('withAddedHeader')->willReturnSelf();
        $testMockSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$testSent): void {
                $testSent[] = (string) $email->getSubject() . ' ' . (string) $email->getBody();
            }
        );
        $testEmailSender = $this->createMock(EmailSender::class);
        $testEmailSender->method('create')->willReturn($testMockSender);

        $testSendingProcessor = $this->getInjectableFactory()->createWithBinding(
            SendingProcessor::class,
            BindingContainerBuilder::create()->bindInstance(EmailSender::class, $testEmailSender)->build()
        );
        $massEmailService = $this->getInjectableFactory()->createWith(MassEmailService::class, [
            'sendingProcessor' => $testSendingProcessor,
        ]);

        $threwForbidden = false;
        try {
            $massEmailService->processTest($massEmailForeignTpl->getId(), [
                (object) ['id' => $ownContact->getId(), 'type' => Contact::ENTITY_TYPE],
            ]);
        } catch (Forbidden) {
            $threwForbidden = true;
        }
        $this->assertTrue($threwForbidden, 'MassEmail::processTest() must reject unreadable EmailTemplate with Forbidden.');

        $massEmailService->processTest($massEmailRestricted->getId(), [
            (object) ['id' => $ownContact->getId(), 'type' => Contact::ENTITY_TYPE],
        ]);
        $this->assertCount(1, $testSent);
        $this->assertStringContainsString('AliceOwn', $testSent[0]);
        $this->assertStringNotContainsString(
            'CONFIDENTIAL_CONTACT_DESCRIPTION',
            $testSent[0],
            'MassEmail::processTest() must strip forbidden fields via creator ACL.'
        );
    }

    public function testMassEmailRound2AtomicityModifiedByErrorRecoveryAndTemplateHashAcl(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('outboundEmailFromAddress', 'marketing@example.test');
        $configWriter->set('smtpServer', 'smtp.example.test');
        $configWriter->set('siteUrl', 'https://crm.example.test');
        $configWriter->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();
        $admin = $this->createUser([
            'userName' => 'me_r2_admin',
            'type' => User::TYPE_ADMIN,
        ], []);

        $restrictedEditor = $this->createUser([
            'userName' => 'me_r2_editor',
            'emailAddress' => 'me-r2-editor@example.test',
        ], [
            Role::FIELD_DATA => [
                Campaign::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                MassEmail::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                EmailTemplate::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                TargetList::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Contact::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_OWN],
            ],
            Role::FIELD_FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    'description' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        $tempModifier = $this->createUser([
            'userName' => 'me_r2_deleted_mod',
            'emailAddress' => 'me-r2-delmod@example.test',
        ], [
            Role::FIELD_DATA => [
                Campaign::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                MassEmail::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                EmailTemplate::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                TargetList::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Contact::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);

        $otherUser = $this->createUser([
            'userName' => 'me_r2_other',
            'emailAddress' => 'me-r2-other@example.test',
        ], []);

        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'AliceR2',
            'lastName' => 'Own',
            'emailAddress' => 'alice-r2@example.test',
            'description' => 'R2_CONFIDENTIAL_DESC',
            'assignedUserId' => $restrictedEditor->getId(),
        ]);
        $foreignContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'BobR2',
            'lastName' => 'Foreign',
            'emailAddress' => 'bob-r2@example.test',
            'description' => 'R2_FOREIGN_SECRET',
            'assignedUserId' => $otherUser->getId(),
        ]);

        $targetList = $em->createEntity(TargetList::ENTITY_TYPE, ['name' => 'R2 Shared List']);
        $em->getRelation($targetList, 'contacts')->relate($ownContact);
        $em->getRelation($targetList, 'contacts')->relate($foreignContact);

        $template = $em->createEntity(EmailTemplate::ENTITY_TYPE, [
            'name' => 'R2 Template',
            'subject' => 'Hi {Contact.firstName} {{description}}',
            'body' => 'Contact={Contact.firstName} Desc={Contact.description} Hbs={{description}}',
            'isHtml' => true,
        ]);

        $campaign = $em->createEntity(Campaign::ENTITY_TYPE, [
            'name' => 'R2 Audit Campaign',
            'type' => Campaign::TYPE_EMAIL,
            'status' => Campaign::STATUS_ACTIVE,
        ]);

        // Blocker #3: Admin creates MassEmail, then restrictedEditor modifies it -> MUST use restrictedEditor ACL, never Admin!
        $adminCreatedModifiedByRestricted = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Admin Created Restricted Modified',
            'status' => MassEmail::STATUS_PENDING,
            'startAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $template->getId(),
            'targetListsIds' => [$targetList->getId()],
            'fromAddress' => 'marketing@example.test',
        ], [SaveOption::CREATED_BY_ID => $admin->getId()]);
        $adminCreatedModifiedByRestricted->set('name', 'Edited By Restricted');
        $em->saveEntity($adminCreatedModifiedByRestricted, [SaveOption::MODIFIED_BY_ID => $restrictedEditor->getId()]);

        // Blocker #3b: Admin creates MassEmail, tempModifier modifies it, then tempModifier is deleted -> MUST fail closed (no escalation to Admin!).
        $deletedModifierMassEmail = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Admin Created Deleted Modifier',
            'status' => MassEmail::STATUS_PENDING,
            'startAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $template->getId(),
            'targetListsIds' => [$targetList->getId()],
            'fromAddress' => 'marketing@example.test',
        ], [SaveOption::CREATED_BY_ID => $admin->getId()]);
        $deletedModifierMassEmail->set('name', 'Edited By Deleted User');
        $em->saveEntity($deletedModifierMassEmail, [SaveOption::MODIFIED_BY_ID => $tempModifier->getId()]);
        $em->removeEntity($tempModifier);

        // Blocker #1: Atomic QueueCreator::create() called twice with a stale Pending entity snapshot must not duplicate items.
        $atomicMassEmail = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Atomic Queue Mass Email',
            'status' => MassEmail::STATUS_PENDING,
            'startAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $template->getId(),
            'targetListsIds' => [$targetList->getId()],
            'fromAddress' => 'marketing@example.test',
        ], [SaveOption::CREATED_BY_ID => $restrictedEditor->getId()]);

        // Blocker #2a: Null targetId item must transition to Failed (never stranded in Sending) so MassEmail completes.
        $nullTargetMassEmail = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Null Target Recovery',
            'status' => MassEmail::STATUS_IN_PROCESS,
            'startAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $template->getId(),
            'fromAddress' => 'marketing@example.test',
        ], [SaveOption::CREATED_BY_ID => $restrictedEditor->getId()]);
        $nullTargetItem = $em->createEntity(EmailQueueItem::ENTITY_TYPE, [
            'massEmailId' => $nullTargetMassEmail->getId(),
            'status' => EmailQueueItem::STATUS_PENDING,
            'targetType' => Contact::ENTITY_TYPE,
            'targetId' => null,
            'isTest' => false,
        ]);

        $this->authenticate(null);
        $em = $this->getEntityManager();

        // Verify Blocker #1: concurrent QueueCreator calls on stale Pending snapshot create exactly 1 item (not 2).
        $staleSnapshot = $em->getRDBRepositoryByClass(MassEmail::class)->getById($atomicMassEmail->getId());
        $staleSnapshot2 = $em->getRDBRepositoryByClass(MassEmail::class)->getById($atomicMassEmail->getId());
        $this->assertInstanceOf(MassEmail::class, $staleSnapshot);
        $this->assertInstanceOf(MassEmail::class, $staleSnapshot2);

        $queueCreator = $this->getInjectableFactory()->create(QueueCreator::class);
        $queueCreator->create($staleSnapshot);
        $queueCreator->create($staleSnapshot2);

        $atomicItemCount = $em->getRDBRepositoryByClass(EmailQueueItem::class)
            ->where(['massEmailId' => $atomicMassEmail->getId()])
            ->count();
        $this->assertSame(1, $atomicItemCount, 'Blocker #1: Concurrent QueueCreator::create() must not duplicate EmailQueueItems.');

        // Run ProcessMassEmail across the pending/in-process MassEmails.
        /** @var array<string, list<string>> $sent */
        $sent = [];
        $mockSender = $this->createMock(MailSender::class);
        $mockSender->method('withSmtpParams')->willReturnSelf();
        $mockSender->method('withParams')->willReturnSelf();
        $mockSender->method('withAttachments')->willReturnSelf();
        $mockSender->method('withEnvelopeFromAddress')->willReturnSelf();
        $mockSender->method('withAddedHeader')->willReturnSelf();
        $mockSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$sent): void {
                $to = $email->getToAddressList()[0] ?? '';
                $sent[$to][] = (string) $email->getSubject() . ' ' . (string) $email->getBody();
            }
        );
        $mockEmailSender = $this->createMock(EmailSender::class);
        $mockEmailSender->method('create')->willReturn($mockSender);

        $sendingProcessor = $this->getInjectableFactory()->createWithBinding(
            SendingProcessor::class,
            BindingContainerBuilder::create()->bindInstance(EmailSender::class, $mockEmailSender)->build()
        );
        $job = $this->getInjectableFactory()->createWith(ProcessMassEmail::class, [
            'processor' => $sendingProcessor,
            'queue' => $queueCreator,
        ]);
        $job->run();

        // Blocker #3 assertions: BobForeign never sent; AliceR2 sent without R2_CONFIDENTIAL_DESC; modifiedById preserved.
        $this->assertArrayNotHasKey('bob-r2@example.test', $sent, 'Blocker #3: Admin-created MassEmail modified by restricted user must NOT escalate to Admin.');
        $this->assertArrayHasKey('alice-r2@example.test', $sent);
        foreach ($sent['alice-r2@example.test'] as $payload) {
            $this->assertStringContainsString('AliceR2', $payload);
            $this->assertStringNotContainsString('R2_CONFIDENTIAL_DESC', $payload);
        }
        $em->refreshEntity($adminCreatedModifiedByRestricted);
        $this->assertSame(MassEmail::STATUS_COMPLETE, $adminCreatedModifiedByRestricted->getStatus());
        $this->assertSame(
            $restrictedEditor->getId(),
            $adminCreatedModifiedByRestricted->get('modifiedById'),
            'Background status saves must preserve modifiedById via SaveOption::SKIP_MODIFIED_BY.'
        );

        $em->refreshEntity($deletedModifierMassEmail);
        $this->assertSame(
            MassEmail::STATUS_FAILED,
            $deletedModifierMassEmail->getStatus(),
            'Blocker #3b: Deleted non-system modifier must fail closed instead of escalating to Admin createdById.'
        );

        // Blocker #2a assertions: NULL targetId item marked Failed and MassEmail completes cleanly.
        $em->refreshEntity($nullTargetItem);
        $this->assertSame(EmailQueueItem::STATUS_FAILED, $nullTargetItem->getStatus());
        $em->refreshEntity($nullTargetMassEmail);
        $this->assertSame(MassEmail::STATUS_COMPLETE, $nullTargetMassEmail->getStatus());

        // Blocker #2b: Post-SMTP failure in Campaign\LogService::logSent() leaves EmailQueueItem as Sent (not Sending).
        $postSendMassEmail = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Post Send Log Failure',
            'status' => MassEmail::STATUS_IN_PROCESS,
            'startAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $template->getId(),
            'fromAddress' => 'marketing@example.test',
        ], [SaveOption::CREATED_BY_ID => $restrictedEditor->getId()]);
        $postSendItem = $em->createEntity(EmailQueueItem::ENTITY_TYPE, [
            'massEmailId' => $postSendMassEmail->getId(),
            'status' => EmailQueueItem::STATUS_PENDING,
            'targetType' => Contact::ENTITY_TYPE,
            'targetId' => $ownContact->getId(),
            'isTest' => false,
        ]);

        $throwingLogService = $this->createMock(CampaignLogService::class);
        $throwingLogService->method('logSent')->willThrowException(new RuntimeException('Simulated post-SMTP log failure'));

        $sendingProcessorPostFail = $this->getInjectableFactory()->createWithBinding(
            SendingProcessor::class,
            BindingContainerBuilder::create()
                ->bindInstance(EmailSender::class, $mockEmailSender)
                ->bindInstance(CampaignLogService::class, $throwingLogService)
                ->build()
        );
        $sendingProcessorPostFail->process($postSendMassEmail, false);

        $em->refreshEntity($postSendItem);
        $this->assertSame(
            EmailQueueItem::STATUS_SENT,
            $postSendItem->getStatus(),
            'Blocker #2b: EmailQueueItem must be persisted as Sent immediately after SMTP delivery even if logSent throws.'
        );

        // Blocker #8: Transient SMTP failure on isTest item marks it Failed immediately (never Pending for another caller to steal).
        $failingSender = $this->createMock(MailSender::class);
        $failingSender->method('withSmtpParams')->willReturnSelf();
        $failingSender->method('withParams')->willReturnSelf();
        $failingSender->method('withAttachments')->willReturnSelf();
        $failingSender->method('withEnvelopeFromAddress')->willReturnSelf();
        $failingSender->method('withAddedHeader')->willReturnSelf();
        $failingSender->method('send')->willThrowException(new RuntimeException('Transient SMTP timeout'));
        $failingEmailSender = $this->createMock(EmailSender::class);
        $failingEmailSender->method('create')->willReturn($failingSender);

        $failingSendingProcessor = $this->getInjectableFactory()->createWithBinding(
            SendingProcessor::class,
            BindingContainerBuilder::create()->bindInstance(EmailSender::class, $failingEmailSender)->build()
        );
        $testItemIds = $queueCreator->createForTest($adminCreatedModifiedByRestricted, [$ownContact], $restrictedEditor);
        $this->assertCount(1, $testItemIds);
        $failingSendingProcessor->process($adminCreatedModifiedByRestricted, true, $restrictedEditor, $testItemIds);

        $testItem = $em->getRDBRepositoryByClass(EmailQueueItem::class)->getById($testItemIds[0]);
        $this->assertInstanceOf(EmailQueueItem::class, $testItem);
        $this->assertSame(
            EmailQueueItem::STATUS_FAILED,
            $testItem->getStatus(),
            'Blocker #8: Failed test EmailQueueItem must be marked Failed immediately (not Pending).'
        );

        // Blocker #5: EmailTemplate\Processor strips unreadable pre-populated entityHash entries when applyAcl=true.
        $tplProcessor = $this->getInjectableFactory()->create(EmailTemplateProcessor::class);
        $foreignRendered = $tplProcessor->process(
            $template,
            EmailTemplateParams::create()->withApplyAcl(true)->withCopyAttachments(false),
            EmailTemplateData::create()
                ->withUser($restrictedEditor)
                ->withEntityHash([Contact::ENTITY_TYPE => $foreignContact])
        );
        $foreignOut = $foreignRendered->getSubject() . ' ' . $foreignRendered->getBody();
        $this->assertStringNotContainsString('BobR2', $foreignOut, 'Blocker #5: Pre-populated unreadable entityHash entry must be stripped.');
        $this->assertStringNotContainsString('R2_FOREIGN_SECRET', $foreignOut);

        $ownRendered = $tplProcessor->process(
            $template,
            EmailTemplateParams::create()->withApplyAcl(true)->withCopyAttachments(false),
            EmailTemplateData::create()
                ->withUser($restrictedEditor)
                ->withEntityHash([Contact::ENTITY_TYPE => $ownContact])
        );
        $ownOut = $ownRendered->getSubject() . ' ' . $ownRendered->getBody();
        $this->assertStringContainsString('AliceR2', $ownOut);
        $this->assertStringNotContainsString('R2_CONFIDENTIAL_DESC', $ownOut);
    }

    public function testControlFollowersAutoFollowAndNotificationServiceEnforcePortalAndRecordAcl(): void
    {
        $em = $this->getEntityManager();

        $accountA = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Tenant Account A']);
        $accountB = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Tenant Account B']);

        $contactA = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Portal',
            'lastName' => 'TenantA',
            'accountId' => $accountA->getId(),
        ]);
        $contactB = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Portal',
            'lastName' => 'TenantB',
            'accountId' => $accountB->getId(),
        ]);

        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            'name' => 'Portal Case Account Role',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => (object) [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ]);

        $activePortal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Active Customer Portal',
            'isActive' => true,
            'portalRolesIds' => [$portalRole->getId()],
        ]);
        $inactivePortal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Deactivated Customer Portal',
            'isActive' => false,
            'portalRolesIds' => [$portalRole->getId()],
        ]);

        $portalUserA = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'cf_portal_a',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'PortalA',
            'isActive' => true,
            'contactId' => $contactA->getId(),
            'accountsIds' => [$accountA->getId()],
            'portalsIds' => [$activePortal->getId()],
        ]);
        $portalUserB = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'cf_portal_b',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'PortalB',
            'isActive' => true,
            'contactId' => $contactB->getId(),
            'accountsIds' => [$accountB->getId()],
            'portalsIds' => [$activePortal->getId()],
        ]);
        $portalUserInactivePortal = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'cf_portal_inactive_p',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'PortalInactive',
            'isActive' => true,
            'contactId' => $contactB->getId(),
            'accountsIds' => [$accountB->getId()],
            'portalsIds' => [$inactivePortal->getId()],
        ]);

        $internalNoAccess = $this->createUser('cf_internal_noaccess', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ]);
        $inactiveInternal = $this->createUser('cf_internal_inactive', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $inactiveInternal->set('isActive', false);
        $em->saveEntity($inactiveInternal);

        // Case starts on Account A, then is transferred to Account B.
        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Cross-Tenant Case',
            'accountId' => $accountB->getId(),
            'contactId' => $contactB->getId(),
        ]);

        // Seed existing StreamSubscription rows for old tenant A, new tenant B, inactive-portal user, internal no-access,
        // inactive internal user, and a non-existent/deleted user ID (Blocker #6).
        foreach ([$portalUserA, $portalUserB, $portalUserInactivePortal, $internalNoAccess, $inactiveInternal] as $u) {
            $em->createEntity(StreamSubscription::ENTITY_TYPE, [
                'entityType' => CaseObj::ENTITY_TYPE,
                'entityId' => $case->getId(),
                'userId' => $u->getId(),
            ]);
        }
        $em->createEntity(StreamSubscription::ENTITY_TYPE, [
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => $case->getId(),
            'userId' => 'deletedghostusr01',
        ]);

        // Run ControlFollowers in system/cron context.
        $this->authenticate(null);
        $em = $this->getEntityManager();

        $controlFollowers = $this->getInjectableFactory()->create(ControlFollowers::class);
        $controlFollowers->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => $case->getId(),
        ]));

        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $remainingFollowers = $streamService->getEntityFollowerIdList($case);

        $rawSubscriptions = $em->getRDBRepositoryByClass(StreamSubscription::class)
            ->where([
                'entityType' => CaseObj::ENTITY_TYPE,
                'entityId' => $case->getId(),
            ])
            ->find();
        $rawSubscriberIds = [];
        foreach ($rawSubscriptions as $sub) {
            $rawSubscriberIds[] = $sub->get('userId');
        }

        $this->assertNotContains(
            $portalUserA->getId(),
            $remainingFollowers,
            'BUG-25: ControlFollowers must unfollow portal user from previous tenant Account A.'
        );
        $this->assertNotContains(
            $portalUserInactivePortal->getId(),
            $remainingFollowers,
            'ControlFollowers must unfollow portal user whose portal is deactivated.'
        );
        $this->assertNotContains(
            $internalNoAccess->getId(),
            $remainingFollowers,
            'ControlFollowers must unfollow internal user lacking read/stream access.'
        );
        $this->assertSame(
            [$portalUserB->getId()],
            $rawSubscriberIds,
            'Blocker #6: ControlFollowers must delete inactive and deleted-user StreamSubscription rows too.'
        );
        $this->assertContains(
            $portalUserB->getId(),
            $remainingFollowers,
            'ControlFollowers must preserve subscription for authorized portal user on Account B.'
        );

        // Note #3: Changing Case.accountId must automatically schedule a ControlFollowers job via HookProcessor.
        $case->set('accountId', $accountA->getId());
        $em->saveEntity($case);
        $scheduledCfJobs = $em->getRDBRepositoryByClass(JobEntity::class)
            ->where(['className' => ControlFollowers::class])
            ->find();
        $matchedCfJob = false;
        foreach ($scheduledCfJobs as $cfJob) {
            $cfData = $cfJob->getData();
            if (($cfData->entityType ?? null) === CaseObj::ENTITY_TYPE && ($cfData->entityId ?? null) === $case->getId()) {
                $matchedCfJob = true;
                break;
            }
        }
        $this->assertTrue(
            $matchedCfJob,
            'Note #3: Updating Case.accountId must automatically schedule ControlFollowers via HookProcessor.'
        );
        // Restore Case back to Account B for the AutoFollow & Notification\Service assertions below.
        $case->set('accountId', $accountB->getId());
        $em->saveEntity($case);

        // Test AutoFollow + Notification\Service (internal note must not notify portal user, inactive/unauthorized must not follow or get WS pings).
        $streamService->unfollowEntity($case, $portalUserB->getId());

        $internalNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'INTERNAL_STAFF_ONLY_NOTE',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'isInternal' => true,
        ]);
        $publicNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'PUBLIC_PORTAL_NOTE',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'isInternal' => false,
        ]);

        /** @var string[] $wsNotifiedUsers */
        $wsNotifiedUsers = [];
        $wsMock = $this->createMock(WebSocketSubmission::class);
        $wsMock->method('submit')->willReturnCallback(
            static function (string $topic, ?string $userId = null) use (&$wsNotifiedUsers): void {
                if ($topic === 'newNotification' && $userId !== null) {
                    $wsNotifiedUsers[] = $userId;
                }
            }
        );

        $autoFollow = $this->getInjectableFactory()->createWithBinding(
            AutoFollow::class,
            BindingContainerBuilder::create()->bindInstance(WebSocketSubmission::class, $wsMock)->build()
        );
        $autoFollow->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => $case->getId(),
            'userIdList' => [
                $inactiveInternal->getId(),
                $portalUserA->getId(),
                $portalUserB->getId(),
            ],
        ]));

        $followersAfterAuto = $streamService->getEntityFollowerIdList($case);
        $this->assertSame(
            [$portalUserB->getId()],
            $followersAfterAuto,
            'AutoFollow must only follow active authorized users (not inactive or cross-tenant portal users).'
        );

        $portalBNotifications = $em->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $portalUserB->getId(),
                'type' => Notification::TYPE_NOTE,
            ])
            ->find();
        $notifiedNoteIds = [];
        foreach ($portalBNotifications as $notif) {
            $notifiedNoteIds[] = $notif->get('relatedId');
        }

        $this->assertContains($publicNote->getId(), $notifiedNoteIds, 'Authorized portal user must be notified of external note.');
        $this->assertNotContains(
            $internalNote->getId(),
            $notifiedNoteIds,
            'Notification\Service must never create notifications for internal notes for portal users.'
        );
        $this->assertSame(
            [$portalUserB->getId()],
            array_values(array_unique($wsNotifiedUsers)),
            'WebSocket newNotification must only be sent to actually-notified users.'
        );

        // Blocker #4 (A/B/C): Notification\Service enforces portal Email read ACL, internal no-parent Note ACL, and isSuper superParent ACL.
        $notificationService = $this->getInjectableFactory()->create(NotificationService::class);

        // 4A: Portal user lacks Email:read -> must NOT be notified of EmailReceived note on Case.
        $secretEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Confidential Case Email',
            'status' => Email::STATUS_ARCHIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ]);
        $emailNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $secretEmail->getId(),
            'isInternal' => false,
        ]);
        $notificationService->notifyAboutNote([$portalUserB->getId()], $emailNote);
        $emailNotifCount = $em->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $portalUserB->getId(),
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $emailNote->getId(),
            ])
            ->count();
        $this->assertSame(0, $emailNotifCount, 'Blocker #4A: Portal user without Email read ACL must not be notified of Email note.');

        // 4B: Internal user must NOT be notified of an unreadable no-parent private Note targeted only to someone else.
        $privateNoParentNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'PRIVATE_DIRECT_NOTE',
            'targetType' => Note::TARGET_USERS,
            'usersIds' => [$inactiveInternal->getId()],
        ]);
        $notificationService->notifyAboutNote([$internalNoAccess->getId()], $privateNoParentNote);
        $privateNotifCount = $em->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $internalNoAccess->getId(),
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $privateNoParentNote->getId(),
            ])
            ->count();
        $this->assertSame(0, $privateNotifCount, 'Blocker #4B: Internal user must not be notified of unreadable no-parent Note.');

        // 4C: isSuper=true must verify superParent stream+read ACL (portalUserB can read Case on AccountB, NOT superParent AccountA).
        $internalAccountReader = $this->createUser('cf_internal_acc_reader', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $superNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'SUPER_PARENT_NOTE',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $accountA->getId(),
            'isInternal' => false,
        ], [SaveOption::SKIP_HOOKS => true]);
        $notificationService->notifyAboutNote(
            [$portalUserB->getId(), $internalAccountReader->getId()],
            $superNote,
            notifyParams: new NoteNotifyParams(isSuper: true)
        );
        $superNotifPortalCount = $em->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $portalUserB->getId(),
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $superNote->getId(),
            ])
            ->count();
        $this->assertSame(0, $superNotifPortalCount, 'Blocker #4C: isSuper notification must check superParent ACL.');
        $superNotifInternalCount = $em->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $internalAccountReader->getId(),
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $superNote->getId(),
            ])
            ->count();
        $this->assertSame(1, $superNotifInternalCount, 'Positive control: authorized internal reader of superParent still gets isSuper notification.');
    }

    public function testImportRunIdleAtomicClaimPreventsDuplicateImportAndCorruptingActiveImport(): void
    {
        $em = $this->getEntityManager();

        $importer = $this->createUser('runidle_atomic_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $csv = "Name\nAtomic Claim Account\n";
        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('atomic-claim.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents($csv);
        $em->saveEntity($attachment, [SaveOption::CREATED_BY_ID => $importer->getId()]);

        $importRecord = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'fileId' => $attachment->getId(),
            'status' => ImportEntity::STATUS_PENDING,
        ]);

        $jobData = JobData::create([
            'entityType' => Account::ENTITY_TYPE,
            'attachmentId' => $attachment->getId(),
            'importId' => $importRecord->getId(),
            'importAttributeList' => ['name'],
            'userId' => $importer->getId(),
            'params' => (object) [
                'action' => 'create',
                'headerRow' => true,
                'fieldDelimiter' => ',',
                'textQualifier' => '"',
                'silentMode' => true,
                'idleMode' => false,
            ],
        ]);

        $this->authenticate(null);
        $em = $this->getEntityManager();

        $runIdle = $this->getInjectableFactory()->create(RunIdle::class);

        // First worker claims Pending -> In Process -> Complete.
        $runIdle->run($jobData);

        $em->refreshEntity($importRecord);
        $this->assertSame(ImportEntity::STATUS_COMPLETE, $importRecord->get('status'));
        $countAfterFirst = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'Atomic Claim Account'])
            ->count();
        $this->assertSame(1, $countAfterFirst);

        // Duplicate delivery on already-Complete Import must be a no-op (no duplicate row, status stays Complete).
        $runIdle->run($jobData);

        $em->refreshEntity($importRecord);
        $this->assertSame(ImportEntity::STATUS_COMPLETE, $importRecord->get('status'));
        $countAfterSecond = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'Atomic Claim Account'])
            ->count();
        $this->assertSame(1, $countAfterSecond, 'Duplicate RunIdle delivery must not re-import rows.');

        // Active In Process Import (held by another worker) must NOT be corrupted to Failed by losing worker.
        $activeImport = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'fileId' => $attachment->getId(),
            'status' => ImportEntity::STATUS_IN_PROCESS,
        ]);
        $activeJobData = JobData::create([
            'entityType' => Account::ENTITY_TYPE,
            'attachmentId' => $attachment->getId(),
            'importId' => $activeImport->getId(),
            'importAttributeList' => ['name'],
            'userId' => $importer->getId(),
            'params' => (object) [
                'action' => 'create',
                'headerRow' => true,
                'fieldDelimiter' => ',',
                'textQualifier' => '"',
                'silentMode' => true,
                'idleMode' => false,
            ],
        ]);
        $runIdle->run($activeJobData);

        $em->refreshEntity($activeImport);
        $this->assertSame(
            ImportEntity::STATUS_IN_PROCESS,
            $activeImport->get('status'),
            'Losing RunIdle worker must not corrupt an active In Process import.'
        );

        // Mismatched entityType between job payload and stored Import record must throw and mark Failed.
        $mismatchImport = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Contact::ENTITY_TYPE,
            'fileId' => $attachment->getId(),
            'status' => ImportEntity::STATUS_PENDING,
        ]);
        $mismatchJobData = JobData::create([
            'entityType' => Account::ENTITY_TYPE,
            'attachmentId' => $attachment->getId(),
            'importId' => $mismatchImport->getId(),
            'importAttributeList' => ['name'],
            'userId' => $importer->getId(),
            'params' => (object) [
                'action' => 'create',
                'headerRow' => true,
                'fieldDelimiter' => ',',
                'textQualifier' => '"',
                'silentMode' => true,
                'idleMode' => false,
            ],
        ]);
        $threwMismatch = false;
        try {
            $runIdle->run($mismatchJobData);
        } catch (RuntimeException) {
            $threwMismatch = true;
        }
        $this->assertTrue($threwMismatch, 'RunIdle must reject entityType mismatch against stored Import record.');
        $em->refreshEntity($mismatchImport);
        $this->assertSame(ImportEntity::STATUS_FAILED, $mismatchImport->get('status'));

        // Blocker #7: Import\Service::importById() resuming a failed idle-mode import must force idleMode=false and complete synchronously.
        $resumeCsv = "Name\nResumed Idle Account\n";
        $resumeAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $resumeAttachment
            ->setName('resume-idle.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents($resumeCsv);
        $em->saveEntity($resumeAttachment, [SaveOption::CREATED_BY_ID => $importer->getId()]);

        $failedIdleImport = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'fileId' => $resumeAttachment->getId(),
            'status' => ImportEntity::STATUS_FAILED,
            'attributeList' => ['name'],
            'params' => (object) [
                'action' => 'create',
                'headerRow' => true,
                'fieldDelimiter' => ',',
                'textQualifier' => '"',
                'silentMode' => true,
                'idleMode' => true,
            ],
        ], [SaveOption::CREATED_BY_ID => $importer->getId()]);

        $this->authenticate('runidle_atomic_user', password: '1');
        $em = $this->getEntityManager();
        $importService = $this->getInjectableFactory()->create(ImportService::class);
        $importService->importById($failedIdleImport->getId(), true, true);

        $em->refreshEntity($failedIdleImport);
        $this->assertSame(
            ImportEntity::STATUS_COMPLETE,
            $failedIdleImport->get('status'),
            'Blocker #7: importById() resuming a failed idleMode=true import must complete synchronously instead of bricking in In Process.'
        );
        $resumedCount = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'Resumed Idle Account'])
            ->count();
        $this->assertSame(1, $resumedCount);
    }

    public function testMassEmailRelationLinkUnlinkAndSystemSaveCannotEscalateToAdmin(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'me_rel_admin',
            'type' => User::TYPE_ADMIN,
        ], []);

        $restrictedEditor = $this->createUser([
            'userName' => 'me_rel_editor',
            'password' => '1',
        ], [
            'data' => [
                MassEmail::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Campaign::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                TargetList::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                EmailTemplate::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $secretContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Secret',
            'lastName' => 'Vip',
            'emailAddress' => 'vip.rel@example.test',
            'assignedUserId' => $admin->getId(),
        ]);

        $secretList = $em->createEntity(TargetList::ENTITY_TYPE, [
            'name' => 'Secret VIP List',
            'contactsIds' => [$secretContact->getId()],
        ]);

        $campaign = $em->createEntity(Campaign::ENTITY_TYPE, [
            'name' => 'Rel Esc Campaign',
            'type' => Campaign::TYPE_EMAIL,
            'status' => Campaign::STATUS_ACTIVE,
        ], [SaveOption::CREATED_BY_ID => $admin->getId()]);

        $template = $em->createEntity(EmailTemplate::ENTITY_TYPE, [
            'name' => 'Rel Esc Template',
            'subject' => 'Hi',
            'body' => 'Hello',
        ], [SaveOption::CREATED_BY_ID => $admin->getId()]);

        /** @var MassEmail $massEmail */
        $massEmail = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Admin Pending MassEmail',
            'status' => MassEmail::STATUS_PENDING,
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $template->getId(),
            'startAt' => date('Y-m-d H:i:s', time() + 3600),
        ], [SaveOption::CREATED_BY_ID => $admin->getId()]);

        // Also test reverse link from TargetList -> massEmails AND unlink excludingTargetLists.
        $secondList = $em->createEntity(TargetList::ENTITY_TYPE, ['name' => 'Reverse Link List']);
        $massEmail2 = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Admin Pending MassEmail 2',
            'status' => MassEmail::STATUS_PENDING,
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $template->getId(),
            'excludingTargetListsIds' => [$secondList->getId()],
            'startAt' => date('Y-m-d H:i:s', time() + 3600),
        ], [SaveOption::CREATED_BY_ID => $admin->getId()]);

        $this->authenticate('me_rel_editor', password: '1');
        $rsc2 = $this->getContainer()->getByClass(\Espo\Core\Record\ServiceContainer::class);
        $rsc2->get(TargetList::ENTITY_TYPE)->link($secondList->getId(), 'massEmails', $massEmail2->getId());
        $em = $this->getEntityManager();
        $em->refreshEntity($massEmail2);
        $this->assertSame(
            $restrictedEditor->getId(),
            $massEmail2->get('modifiedById'),
            'FINDING-01: Reverse link TargetList->massEmails must stamp MassEmail.modifiedById.'
        );

        // Reset modifiedById back to null via SQL and prove unlink excludingTargetLists stamps modifiedById too.
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(MassEmail::ENTITY_TYPE)
                ->set(['modifiedById' => null])
                ->where(['id' => $massEmail2->getId()])
                ->build()
        );
        $rsc2->get(MassEmail::ENTITY_TYPE)->unlink($massEmail2->getId(), 'excludingTargetLists', $secondList->getId());
        $em->refreshEntity($massEmail2);
        $this->assertSame(
            $restrictedEditor->getId(),
            $massEmail2->get('modifiedById'),
            'FINDING-01: Unlinking excludingTargetLists must stamp MassEmail.modifiedById.'
        );

        // Restricted editor links TargetList via standard relation endpoint POST /MassEmail/{id}/targetLists.
        $this->authenticate('me_rel_editor', password: '1');
        $recordServiceContainer = $this->getContainer()->getByClass(\Espo\Core\Record\ServiceContainer::class);
        $recordServiceContainer->get(MassEmail::ENTITY_TYPE)->link($massEmail->getId(), 'targetLists', $secretList->getId());

        $em = $this->getEntityManager();
        $em->refreshEntity($massEmail);
        $this->assertSame(
            $restrictedEditor->getId(),
            $massEmail->get('modifiedById'),
            'FINDING-01: Linking targetLists on MassEmail must stamp modifiedById to the acting user.'
        );

        // Secondary vector: system save without SKIP_MODIFIED_BY must NOT wipe human modifiedById back to system -> Admin!
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $em->refreshEntity($massEmail);
        $massEmail->set('name', 'Workflow Touched MassEmail');
        $em->saveEntity($massEmail);

        $em->refreshEntity($massEmail);
        $this->assertSame(
            $restrictedEditor->getId(),
            $massEmail->get('modifiedById'),
            'FINDING-01: System save on MassEmail must preserve existing non-system modifiedById.'
        );

        // QueueCreator must run under restrictedEditor's ACL (Contact: read=own) -> 0 items enqueued for admin's Contact!
        $queueCreator = $this->getInjectableFactory()->create(QueueCreator::class);
        $queueCreator->create($massEmail);

        $queuedCount = $em->getRDBRepositoryByClass(EmailQueueItem::class)
            ->where(['massEmailId' => $massEmail->getId()])
            ->count();
        $this->assertSame(
            0,
            $queuedCount,
            'FINDING-01: Restricted editor must not escalate to Admin ACL via relation link + QueueCreator.'
        );
    }

    public function testStreamHookProcessorSchedulesControlFollowersOnUnrelateAndIsInternal(): void
    {
        $em = $this->getEntityManager();

        $accountA = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Unrel Tenant A']);
        $contactA = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice',
            'lastName' => 'TenantA',
            'accountId' => $accountA->getId(),
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Subpanel Unrelate Case',
            'accountId' => $accountA->getId(),
            'contactsIds' => [$contactA->getId()],
            'isInternal' => false,
        ]);

        $clearJobs = function () use ($em): void {
            $del = $em->getQueryBuilder()
                ->delete()
                ->from(JobEntity::ENTITY_TYPE)
                ->where(['className' => ControlFollowers::class])
                ->build();
            $em->getQueryExecutor()->execute($del);
        };

        $hasCfJobForCase = function () use ($em, $case): bool {
            $jobs = $em->getRDBRepositoryByClass(JobEntity::class)
                ->where(['className' => ControlFollowers::class])
                ->find();

            foreach ($jobs as $job) {
                $d = $job->getData();
                if (($d->entityType ?? null) === CaseObj::ENTITY_TYPE && ($d->entityId ?? null) === $case->getId()) {
                    return true;
                }
            }

            return false;
        };

        // 1. Reverse subpanel unlink: DELETE /Contact/{id}/cases (does NOT invoke Case afterSave!).
        $clearJobs();
        $em->getRDBRepository(Contact::ENTITY_TYPE)
            ->getRelation($contactA, 'cases')
            ->unrelate($case);
        $this->assertTrue(
            $hasCfJobForCase(),
            'FINDING-02: Unlinking Case from Contact subpanel must schedule ControlFollowers for the Case.'
        );

        // 2. Direct subpanel unlink: DELETE /Account/{id}/cases.
        $clearJobs();
        $em->getRDBRepository(Account::ENTITY_TYPE)
            ->getRelation($accountA, 'cases')
            ->unrelate($case);
        $this->assertTrue(
            $hasCfJobForCase(),
            'FINDING-02: Unlinking Case from Account subpanel must schedule ControlFollowers for the Case.'
        );

        // 3. Flipping Case.isInternal=true must schedule ControlFollowers via afterSaveStreamNotNew2().
        $clearJobs();
        $em->refreshEntity($case);
        $case->set('isInternal', true);
        $em->saveEntity($case);
        $this->assertTrue(
            $hasCfJobForCase(),
            'QA Finding #2: Flipping isInternal=true on a stream entity must schedule ControlFollowers.'
        );
    }

    public function testSendingProcessorSetCompleteCannotClobberFailedOrDraftStatus(): void
    {
        $em = $this->getEntityManager();

        $senderUser = $this->createUser([
            'userName' => 'race_sender_u',
            'type' => User::TYPE_ADMIN,
        ], []);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Race',
            'lastName' => 'Recipient',
            'emailAddress' => 'race.recipient@example.test',
        ]);

        $campaign = $em->createEntity(Campaign::ENTITY_TYPE, [
            'name' => 'Race Campaign',
            'type' => Campaign::TYPE_EMAIL,
            'status' => Campaign::STATUS_ACTIVE,
        ], [SaveOption::CREATED_BY_ID => $senderUser->getId()]);

        $template = $em->createEntity(EmailTemplate::ENTITY_TYPE, [
            'name' => 'Race Template',
            'subject' => 'Race Subj',
            'body' => 'Race Body',
        ], [SaveOption::CREATED_BY_ID => $senderUser->getId()]);

        /** @var MassEmail $massEmail */
        $massEmail = $em->createEntity(MassEmail::ENTITY_TYPE, [
            'name' => 'Race MassEmail',
            'status' => MassEmail::STATUS_IN_PROCESS,
            'campaignId' => $campaign->getId(),
            'emailTemplateId' => $template->getId(),
            'fromAddress' => 'noreply@example.test',
            'fromName' => 'NoReply',
        ], [SaveOption::CREATED_BY_ID => $senderUser->getId()]);

        $em->createEntity(EmailQueueItem::ENTITY_TYPE, [
            'massEmailId' => $massEmail->getId(),
            'status' => EmailQueueItem::STATUS_PENDING,
            'targetType' => Contact::ENTITY_TYPE,
            'targetId' => $contact->getId(),
            'isTest' => false,
        ]);

        // Simulate concurrent Worker B marking MassEmail Failed while Worker A is mid-SMTP on Item 1.
        $senderMock = $this->createMock(\Espo\Core\Mail\Sender::class);
        $senderMock->method('withSmtpParams')->willReturnSelf();
        $senderMock->method('withParams')->willReturnSelf();
        $senderMock->method('withAttachments')->willReturnSelf();
        $senderMock->method('withAddedHeader')->willReturnSelf();
        $senderMock->method('withEnvelopeFromAddress')->willReturnSelf();
        $senderMock->method('send')->willReturnCallback(function () use ($em, $massEmail): void {
            $update = $em->getQueryBuilder()
                ->update()
                ->in(MassEmail::ENTITY_TYPE)
                ->set(['status' => MassEmail::STATUS_FAILED])
                ->where(['id' => $massEmail->getId()])
                ->build();
            $em->getQueryExecutor()->execute($update);
        });

        $emailSenderMock = $this->createMock(EmailSender::class);
        $emailSenderMock->method('create')->willReturn($senderMock);

        $this->authenticate(null);
        $em = $this->getEntityManager();

        $sendingProcessor = $this->getInjectableFactory()->createWithBinding(
            SendingProcessor::class,
            BindingContainerBuilder::create()->bindInstance(EmailSender::class, $emailSenderMock)->build()
        );

        $sendingProcessor->process($massEmail);

        $fresh = $em->getEntityById(MassEmail::ENTITY_TYPE, $massEmail->getId());
        $this->assertNotNull($fresh);
        $this->assertSame(
            MassEmail::STATUS_FAILED,
            $fresh->get('status'),
            'FINDING-04: Worker A finishing last item must NOT clobber concurrent Failed status back to Complete.'
        );
    }

    public function testMultiPortalUserPreservedByControlFollowersAndNotifiedByNotificationService(): void
    {
        $em = $this->getEntityManager();

        $accountX = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Multi-Portal Account X']);
        $contactX = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Multi',
            'lastName' => 'Portal',
            'accountId' => $accountX->getId(),
        ]);

        // Portal A (lower ID) grants NO Case access; Portal B (higher ID) grants Case read+stream=account.
        $portalRoleA = $em->createEntity('PortalRole', [
            'name' => 'Portal Role No Case',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => false,
            ],
        ]);
        $portalRoleB = $em->createEntity('PortalRole', [
            'name' => 'Portal Role With Case',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => (object) [
                    Table::ACTION_READ => 'account',
                    Table::ACTION_STREAM => 'account',
                ],
            ],
        ]);

        $portalA = $em->createEntity('Portal', [
            'id' => '000000000000000pa',
            'name' => 'Portal A NoCase',
            'isActive' => true,
            'portalRolesIds' => [$portalRoleA->getId()],
        ]);
        $portalB = $em->createEntity('Portal', [
            'id' => 'zzzzzzzzzzzzzzzpb',
            'name' => 'Portal B WithCase',
            'isActive' => true,
            'portalRolesIds' => [$portalRoleB->getId()],
        ]);

        $multiPortalUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'multi_portal_user_f06',
            'type' => User::TYPE_PORTAL,
            'isActive' => true,
            'contactId' => $contactX->getId(),
            'accountsIds' => [$accountX->getId()],
            'portalsIds' => [$portalA->getId(), $portalB->getId()],
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Multi-Portal Case',
            'accountId' => $accountX->getId(),
            'contactId' => $contactX->getId(),
            'isInternal' => false,
        ]);

        $em->createEntity(StreamSubscription::ENTITY_TYPE, [
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => $case->getId(),
            'userId' => $multiPortalUser->getId(),
        ]);

        $publicNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Hello multi-portal customer',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'isInternal' => false,
        ], [SaveOption::SKIP_HOOKS => true]);

        // Run in system/internal context (outside portal HTTP request).
        $this->authenticate(null);
        $em = $this->getEntityManager();

        $controlFollowers = $this->getInjectableFactory()->create(ControlFollowers::class);
        $controlFollowers->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => $case->getId(),
        ]));

        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $followers = $streamService->getEntityFollowerIdList($case);
        $this->assertContains(
            $multiPortalUser->getId(),
            $followers,
            'FINDING-06: ControlFollowers must keep multi-portal user when ANY active portal grants Case read+stream.'
        );

        $notificationService = $this->getInjectableFactory()->create(NotificationService::class);
        $notificationService->notifyAboutNote([$multiPortalUser->getId()], $publicNote);

        $notifCount = $em->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $multiPortalUser->getId(),
                'type' => Notification::TYPE_NOTE,
                'relatedId' => $publicNote->getId(),
            ])
            ->count();
        $this->assertSame(
            1,
            $notifCount,
            'FINDING-06: Notification\Service must notify multi-portal user when ANY active portal grants Case access.'
        );
    }
}
