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

namespace tests\integration\Espo\Tools\EmailNotification;

use Espo\Core\Acl\Table;
use Espo\Core\Htmlizer\CreateForUserParams;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\WebSocket\ConfigDataProvider as WebSocketConfigDataProvider;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Jobs\SubmitPopupReminders;
use Espo\Modules\Crm\Tools\Activities\PopupNotificationsProvider;
use Espo\Modules\Crm\Tools\Reminder\Sender\EmailReminder;
use Espo\Tools\EmailNotification\AssignmentProcessor;
use Espo\Tools\EmailNotification\AssignmentProcessorData;
use Espo\Tools\EmailNotification\Processor as EmailNotificationProcessor;
use tests\integration\Core\BaseTestCase;

class ReminderAndNotificationAclTest extends BaseTestCase
{
    public function testEmailReminderEnforcesActivePortalReadAclAndFieldAcl(): void
    {
        $em = $this->getEntityManager();

        $activeUser = $this->createUser([
            'userName' => 'rem_email_active',
            'emailAddress' => 'rem-active@example.test',
        ], [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $inactiveUser = $this->createUser([
            'userName' => 'rem_email_inactive',
            'emailAddress' => 'rem-inactive@example.test',
        ], [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $revokedUser = $this->createUser([
            'userName' => 'rem_email_revoked',
            'emailAddress' => 'rem-revoked@example.test',
        ], [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
            ],
        ]);
        $portalUser = $this->createUser([
            'userName' => 'rem_email_portal',
            'type' => User::TYPE_PORTAL,
            'emailAddress' => 'rem-portal@example.test',
        ]);
        $restrictedFieldUser = $this->createUser([
            'userName' => 'rem_email_field_no',
            'emailAddress' => 'rem-field-no@example.test',
        ], [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    'name' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $inactiveUser->set('isActive', false);
        $em->saveEntity($inactiveUser);

        $meeting = $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'TOP_SECRET_BOARD_MEETING',
            'dateStart' => gmdate('Y-m-d H:i:s', time() + 600),
            'dateEnd' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);

        $makeReminder = static fn (User $user): Reminder => $em->createEntity(Reminder::ENTITY_TYPE, [
            'entityType' => Meeting::ENTITY_TYPE,
            'entityId' => $meeting->getId(),
            'type' => Reminder::TYPE_EMAIL,
            'userId' => $user->getId(),
            'remindAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'startAt' => $meeting->get('dateStart'),
        ]);

        $reminders = [
            $makeReminder($activeUser),
            $makeReminder($inactiveUser),
            $makeReminder($revokedUser),
            $makeReminder($portalUser),
            $makeReminder($restrictedFieldUser),
        ];

        $this->authenticate(null);

        /** @var array<string, array{subject: string, body: string}> $sent */
        $sent = [];
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$sent): void {
                $to = $email->getToAddressList()[0] ?? '';
                $sent[$to] = [
                    'subject' => (string) $email->getSubject(),
                    'body' => (string) $email->getBody(),
                ];
            }
        );

        $sender = $this->getInjectableFactory()->createWithBinding(
            EmailReminder::class,
            BindingContainerBuilder::create()
                ->bindInstance(EmailSender::class, $emailSender)
                ->build()
        );

        foreach ($reminders as $reminder) {
            $sender->send($reminder);
        }

        $this->assertArrayHasKey('rem-active@example.test', $sent, 'Active authorized user must receive reminder.');
        $this->assertStringContainsString('TOP_SECRET_BOARD_MEETING', $sent['rem-active@example.test']['subject']);

        $this->assertArrayNotHasKey('rem-inactive@example.test', $sent, 'Inactive user must not receive reminder.');
        $this->assertArrayNotHasKey('rem-revoked@example.test', $sent, 'Revoked read ACL user must not receive reminder.');
        $this->assertArrayNotHasKey('rem-portal@example.test', $sent, 'Portal user must not receive email reminder.');

        $this->assertArrayHasKey('rem-field-no@example.test', $sent);
        $this->assertStringNotContainsString(
            'TOP_SECRET_BOARD_MEETING',
            $sent['rem-field-no@example.test']['subject'] . ' ' . $sent['rem-field-no@example.test']['body'],
            'Forbidden name field must not leak into reminder email.'
        );
    }

    public function testPopupRemindersJobAndHttpProviderEnforceActivePortalReadAndFieldAcl(): void
    {
        $em = $this->getEntityManager();

        $activeUser = $this->createUser('rem_popup_active', [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $inactiveUser = $this->createUser('rem_popup_inactive', [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $revokedUser = $this->createUser('rem_popup_revoked', [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
            ],
        ]);
        $portalUser = $this->createUser([
            'userName' => 'rem_popup_portal',
            'type' => User::TYPE_PORTAL,
        ]);
        $fieldRestrictedUser = $this->createUser('rem_popup_field_no', [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    'name' => [Table::ACTION_READ => Table::LEVEL_NO],
                    'dateStart' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        $inactiveUser->set('isActive', false);
        $em->saveEntity($inactiveUser);

        $startAt = gmdate('Y-m-d H:i:s', time() + 600);
        $meeting = $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'SECRET_POPUP_MEETING',
            'dateStart' => $startAt,
            'dateEnd' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);

        $makePopup = static fn (User $u): Reminder => $em->createEntity(Reminder::ENTITY_TYPE, [
            'entityType' => Meeting::ENTITY_TYPE,
            'entityId' => $meeting->getId(),
            'type' => Reminder::TYPE_POPUP,
            'userId' => $u->getId(),
            'remindAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'startAt' => $startAt,
            'isSubmitted' => false,
        ]);

        $rActive = $makePopup($activeUser);
        $rInactive = $makePopup($inactiveUser);
        $rRevoked = $makePopup($revokedUser);
        $rPortal = $makePopup($portalUser);
        $rFieldNo = $makePopup($fieldRestrictedUser);

        $this->authenticate(null);

        /** @var array<string, mixed[]> $submitted */
        $submitted = [];
        $wsSubmission = $this->createMock(WebSocketSubmission::class);
        $wsSubmission->method('submit')->willReturnCallback(
            static function (string $topic, ?string $userId, $data) use (&$submitted): void {
                if ($userId !== null) {
                    $submitted[$userId] = $data['list'] ?? [];
                }
            }
        );
        $wsConfig = $this->createMock(WebSocketConfigDataProvider::class);
        $wsConfig->method('isEnabled')->willReturn(true);

        $job = $this->getInjectableFactory()->createWith(SubmitPopupReminders::class, [
            'webSocketSubmission' => $wsSubmission,
            'webSocketConfig' => $wsConfig,
        ]);
        $job->run();

        $this->assertArrayHasKey($activeUser->getId(), $submitted);
        $this->assertSame('SECRET_POPUP_MEETING', $submitted[$activeUser->getId()][0]['data']->name);

        $this->assertArrayNotHasKey($inactiveUser->getId(), $submitted, 'Inactive user must not receive WS popup.');
        $this->assertArrayNotHasKey($revokedUser->getId(), $submitted, 'Revoked ACL user must not receive WS popup.');
        $this->assertArrayNotHasKey($portalUser->getId(), $submitted, 'Portal user must not receive WS popup.');

        // Unauthorized/inactive/portal reminder rows must be deleted from DB.
        $emSys = $this->getEntityManager();
        $this->assertNotNull($emSys->getEntityById(Reminder::ENTITY_TYPE, $rActive->getId()));
        $this->assertNull($emSys->getEntityById(Reminder::ENTITY_TYPE, $rInactive->getId()));
        $this->assertNull($emSys->getEntityById(Reminder::ENTITY_TYPE, $rRevoked->getId()));
        $this->assertNull($emSys->getEntityById(Reminder::ENTITY_TYPE, $rPortal->getId()));

        // Field-restricted user receives popup with forbidden name and dateStart masked to null.
        $this->assertArrayHasKey($fieldRestrictedUser->getId(), $submitted);
        $this->assertNull($submitted[$fieldRestrictedUser->getId()][0]['data']->name);
        $this->assertNull($submitted[$fieldRestrictedUser->getId()][0]['data']->attributes->dateStart);

        // HTTP PopupNotificationsProvider parity checks.
        $provider = $this->getInjectableFactory()->create(PopupNotificationsProvider::class);

        $rRevokedHttp = $makePopup($revokedUser);
        $this->assertSame([], $provider->get($inactiveUser));
        $this->assertSame([], $provider->get($portalUser));
        $this->assertSame([], $provider->get($revokedUser));
        $this->assertNull(
            $emSys->getEntityById(Reminder::ENTITY_TYPE, $rRevokedHttp->getId()),
            'HTTP PopupNotificationsProvider must delete unauthorized reminder.'
        );

        $activeItems = $provider->get($activeUser);
        $this->assertCount(1, $activeItems);
        $this->assertSame('SECRET_POPUP_MEETING', $activeItems[0]->getData()->name);

        $maskedItems = $provider->get($fieldRestrictedUser);
        $this->assertCount(1, $maskedItems);
        $this->assertNull($maskedItems[0]->getData()->name);
        $this->assertNull($maskedItems[0]->getData()->attributes->dateStart);
    }

    public function testSendEmailNotificationsEnforcesActivePortalInternalParentEmailAndFieldAcl(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('mentionEmailNotifications', true);
        $configWriter->set('streamEmailNotifications', true);
        $configWriter->set('portalStreamEmailNotifications', true);
        $configWriter->set('streamEmailNotificationsEntityList', [Account::ENTITY_TYPE, CaseObj::ENTITY_TYPE]);
        $configWriter->set('streamEmailNotificationsTypeList', ['Post', 'Status', 'EmailReceived']);
        $configWriter->set('streamEmailNotificationsEmailReceivedEntityTypeList', [Account::ENTITY_TYPE]);
        $configWriter->set('emailNotificationsDelay', 0);
        $configWriter->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $activeUser = $this->createUser([
            'userName' => 'notif_active',
            'emailAddress' => 'notif-active@example.test',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $inactiveUser = $this->createUser([
            'userName' => 'notif_inactive',
            'emailAddress' => 'notif-inactive@example.test',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $noAccessUser = $this->createUser([
            'userName' => 'notif_noaccess',
            'emailAddress' => 'notif-noaccess@example.test',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);
        $noEmailReadUser = $this->createUser([
            'userName' => 'notif_noemailread',
            'emailAddress' => 'notif-noemailread@example.test',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
            ],
        ]);
        $maskedNameUser = $this->createUser([
            'userName' => 'notif_maskedname',
            'emailAddress' => 'notif-maskedname@example.test',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'name' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        // Set up Portal + PortalRole + Portal User for internal-note & cross-account isolation test.
        $portalAccount = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Portal Customer Corp']);
        $otherAccount = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Other Customer Corp']);
        $portalContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'PortalClient',
            'accountId' => $portalAccount->getId(),
        ]);
        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            'name' => 'PortalCaseRole',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => (object) [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ]);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'CustomerPortal',
            'isActive' => true,
            'portalRolesIds' => [$portalRole->getId()],
        ]);
        $portalUser = $this->createUser([
            'userName' => 'notif_portal_user',
            'type' => User::TYPE_PORTAL,
            'emailAddress' => 'notif-portal@example.test',
            'contactId' => $portalContact->getId(),
            'accountsIds' => [$portalAccount->getId()],
            'portalsIds' => [$portal->getId()],
        ]);

        // Enable email notification preferences for all users.
        foreach ([$activeUser, $inactiveUser, $noAccessUser, $noEmailReadUser, $maskedNameUser, $portalUser] as $u) {
            /** @var Preferences $pref */
            $pref = $em->getEntityById(Preferences::ENTITY_TYPE, $u->getId());
            $pref->set([
                'receiveMentionEmailNotifications' => true,
                'receiveStreamEmailNotifications' => true,
            ]);
            $em->saveEntity($pref);
        }

        $inactiveUser->set('isActive', false);
        $em->saveEntity($inactiveUser);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'CONFIDENTIAL_ACCOUNT_NAME']);
        $portalCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Portal Visible Case',
            'accountId' => $portalAccount->getId(),
        ]);
        $otherCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Foreign Secret Case',
            'accountId' => $otherAccount->getId(),
        ]);
        $secretEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'SECRET_INBOUND_EMAIL_SUBJECT',
            'status' => Email::STATUS_ARCHIVED,
        ]);

        $postNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Hello confidential post',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
        ]);
        $emailReceivedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $secretEmail->getId(),
            'data' => (object) [
                'emailId' => $secretEmail->getId(),
                'emailName' => 'SECRET_INBOUND_EMAIL_SUBJECT',
                'fromString' => 'sender@external.test',
            ],
        ]);
        $portalPublicNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'PUBLIC_PORTAL_REPLY',
            'isInternal' => false,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $portalCase->getId(),
        ]);
        $portalInternalNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'INTERNAL_STAFF_ONLY_SECRET',
            'isInternal' => true,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $portalCase->getId(),
        ]);
        $otherCaseNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'OTHER_TENANT_CASE_SECRET',
            'isInternal' => false,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $otherCase->getId(),
        ]);

        $makeNotif = static fn (User $u, string $type, Note $note): Notification => $em->createEntity(
            Notification::ENTITY_TYPE,
            [
                'userId' => $u->getId(),
                'type' => $type,
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $note->getId(),
                'relatedParentType' => $note->getParentType(),
                'relatedParentId' => $note->getParentId(),
                'read' => false,
                'emailIsProcessed' => false,
            ]
        );

        // Create pending notifications for every scenario.
        $makeNotif($activeUser, Notification::TYPE_MENTION_IN_POST, $postNote);
        $makeNotif($inactiveUser, Notification::TYPE_MENTION_IN_POST, $postNote);
        $makeNotif($noAccessUser, Notification::TYPE_MENTION_IN_POST, $postNote);
        $makeNotif($noAccessUser, Notification::TYPE_NOTE, $postNote);
        $makeNotif($noEmailReadUser, Notification::TYPE_NOTE, $emailReceivedNote);
        $makeNotif($maskedNameUser, Notification::TYPE_NOTE, $postNote);
        $makeNotif($portalUser, Notification::TYPE_NOTE, $portalPublicNote);
        $makeNotif($portalUser, Notification::TYPE_NOTE, $portalInternalNote);
        $makeNotif($portalUser, Notification::TYPE_NOTE, $otherCaseNote);

        $this->authenticate(null);

        /** @var array<string, list<array{subject: string, body: string}>> $sentByRecipient */
        $sentByRecipient = [];
        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withParams')->willReturnSelf();
        $mailSender->method('withAddedHeader')->willReturnSelf();
        $mailSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$sentByRecipient): void {
                $to = $email->getToAddressList()[0] ?? '';
                $sentByRecipient[$to][] = [
                    'subject' => (string) $email->getSubject(),
                    'body' => (string) $email->getBody(),
                ];
            }
        );
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('withParams')->willReturn($mailSender);
        $emailSender->method('withAddedHeader')->willReturn($mailSender);
        $emailSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$sentByRecipient): void {
                $to = $email->getToAddressList()[0] ?? '';
                $sentByRecipient[$to][] = [
                    'subject' => (string) $email->getSubject(),
                    'body' => (string) $email->getBody(),
                ];
            }
        );

        $processor = $this->getInjectableFactory()->createWithBinding(
            EmailNotificationProcessor::class,
            BindingContainerBuilder::create()
                ->bindInstance(EmailSender::class, $emailSender)
                ->build()
        );
        $processor->process();

        $this->assertCount(1, $sentByRecipient['notif-active@example.test'] ?? [], 'Active user must receive mention email.');
        $this->assertArrayNotHasKey('notif-inactive@example.test', $sentByRecipient, 'Inactive user must not receive mention email.');
        $this->assertArrayNotHasKey('notif-noaccess@example.test', $sentByRecipient, 'No-access user must not receive mention/note email.');
        $this->assertArrayNotHasKey('notif-noemailread@example.test', $sentByRecipient, 'User without Email read ACL must not receive EmailReceived email.');

        // Masked-name user receives post notification without leaking Account name.
        $this->assertCount(1, $sentByRecipient['notif-maskedname@example.test'] ?? []);
        $maskedAll = $sentByRecipient['notif-maskedname@example.test'][0]['subject'] . ' ' .
            $sentByRecipient['notif-maskedname@example.test'][0]['body'];
        $this->assertStringNotContainsString('CONFIDENTIAL_ACCOUNT_NAME', $maskedAll);

        // Portal user receives ONLY the public note on their own Case (NOT internal note, NOT other tenant's Case).
        $portalEmails = $sentByRecipient['notif-portal@example.test'] ?? [];
        $this->assertCount(1, $portalEmails, 'Portal user must receive only public note on accessible Case.');
        $this->assertStringContainsString('PUBLIC_PORTAL_REPLY', $portalEmails[0]['body']);
        $this->assertStringNotContainsString('INTERNAL_STAFF_ONLY_SECRET', $portalEmails[0]['body']);
        $this->assertStringNotContainsString('OTHER_TENANT_CASE_SECRET', $portalEmails[0]['body']);
    }

    public function testAssignmentProcessorEnforcesActiveMembershipReadAndFieldAcl(): void
    {
        $em = $this->getEntityManager();

        $assigner = $this->createUser('assign_sender', []);
        $activeUser = $this->createUser([
            'userName' => 'assign_active',
            'emailAddress' => 'assign-active@example.test',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);
        $inactiveUser = $this->createUser([
            'userName' => 'assign_inactive',
            'emailAddress' => 'assign-inactive@example.test',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);
        $noReadUser = $this->createUser([
            'userName' => 'assign_noread',
            'emailAddress' => 'assign-noread@example.test',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
            ],
        ]);
        $maskedFieldUser = $this->createUser([
            'userName' => 'assign_masked',
            'emailAddress' => 'assign-masked@example.test',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'name' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        foreach ([$activeUser, $inactiveUser, $noReadUser, $maskedFieldUser] as $u) {
            /** @var Preferences $pref */
            $pref = $em->getEntityById(Preferences::ENTITY_TYPE, $u->getId());
            $pref->set('receiveAssignmentEmailNotifications', true);
            $em->saveEntity($pref);
        }

        $inactiveUser->set('isActive', false);
        $em->saveEntity($inactiveUser);

        $accActive = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'ASSIGN_SECRET_ACTIVE',
            'assignedUserId' => $activeUser->getId(),
        ]);
        $accInactive = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'ASSIGN_SECRET_INACTIVE',
            'assignedUserId' => $inactiveUser->getId(),
        ]);
        $accNoRead = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'ASSIGN_SECRET_NOREAD',
            'assignedUserId' => $noReadUser->getId(),
        ]);
        $accMasked = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'ASSIGN_SECRET_MASKED',
            'assignedUserId' => $maskedFieldUser->getId(),
        ]);

        $this->authenticate(null);

        /** @var array<string, array{subject: string, body: string}> $sent */
        $sent = [];
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$sent): void {
                $to = $email->getToAddressList()[0] ?? '';
                $sent[$to] = [
                    'subject' => (string) $email->getSubject(),
                    'body' => (string) $email->getBody(),
                ];
            }
        );

        $processor = $this->getInjectableFactory()->createWithBinding(
            AssignmentProcessor::class,
            BindingContainerBuilder::create()
                ->bindInstance(EmailSender::class, $emailSender)
                ->build()
        );

        foreach ([
            [$activeUser, $accActive],
            [$inactiveUser, $accInactive],
            [$noReadUser, $accNoRead],
            [$maskedFieldUser, $accMasked],
        ] as [$u, $acc]) {
            $processor->process(
                AssignmentProcessorData::create()
                    ->withUserId($u->getId())
                    ->withAssignerUserId($assigner->getId())
                    ->withEntityType(Account::ENTITY_TYPE)
                    ->withEntityId($acc->getId())
            );
        }

        $this->assertArrayHasKey('assign-active@example.test', $sent);
        $this->assertStringContainsString('ASSIGN_SECRET_ACTIVE', $sent['assign-active@example.test']['subject']);

        $this->assertArrayNotHasKey('assign-inactive@example.test', $sent, 'Inactive user must not receive assignment email.');
        $this->assertArrayNotHasKey('assign-noread@example.test', $sent, 'User without read ACL must not receive assignment email.');

        $this->assertArrayHasKey('assign-masked@example.test', $sent);
        $this->assertStringNotContainsString(
            'ASSIGN_SECRET_MASKED',
            $sent['assign-masked@example.test']['subject'] . ' ' . $sent['assign-masked@example.test']['body'],
            'Assignment email must strip forbidden fields via HtmlizerFactory::createForUser().'
        );

        // User not in Meeting.assignedUsers link-multiple must NOT receive assignment email.
        $emSys = $this->getEntityManager();
        $unassignedUser = $this->createUser([
            'userName' => 'assign_not_member',
            'emailAddress' => 'assign-notmember@example.test',
        ], [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);
        /** @var Preferences $unassignedPref */
        $unassignedPref = $emSys->getEntityById(Preferences::ENTITY_TYPE, $unassignedUser->getId());
        $unassignedPref->set('receiveAssignmentEmailNotifications', true);
        $emSys->saveEntity($unassignedPref);

        $meetingNoMember = $emSys->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'SECRET_MEETING_UNASSIGNED',
            'dateStart' => gmdate('Y-m-d H:i:s', time() + 600),
            'dateEnd' => gmdate('Y-m-d H:i:s', time() + 3600),
            'assignedUserId' => $assigner->getId(),
        ]);

        $processor->process(
            AssignmentProcessorData::create()
                ->withUserId($unassignedUser->getId())
                ->withAssignerUserId($assigner->getId())
                ->withEntityType(Meeting::ENTITY_TYPE)
                ->withEntityId($meetingNoMember->getId())
        );

        $this->assertArrayNotHasKey(
            'assign-notmember@example.test',
            $sent,
            'Non-member user must not receive assignment email.'
        );
    }

    public function testAuditBlockersLocaleApplyAclFalseParentNameInactivePortalAndEmailFromAcl(): void
    {
        $em = $this->getEntityManager();

        // --- B1 + B2: HtmlizerFactory::createForUser() default language & applyAcl=false ---
        $deCaller = $this->createUser([
            'userName' => 'locale_de_caller',
            'emailAddress' => 'locale-de@example.test',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                CaseObj::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'name' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);
        /** @var Preferences $dePref */
        $dePref = $em->getEntityById(Preferences::ENTITY_TYPE, $deCaller->getId());
        $dePref->set('language', 'de_DE');
        $em->saveEntity($dePref);

        $enTarget = $this->createUser([
            'userName' => 'locale_en_target',
            'emailAddress' => 'locale-en@example.test',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                CaseObj::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);
        /** @var Preferences $enPref */
        $enPref = $em->getEntityById(Preferences::ENTITY_TYPE, $enTarget->getId());
        $enPref->set('language', '');
        $em->saveEntity($enPref);

        $sampleCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Locale Case',
            'status' => 'New',
        ]);
        $sampleAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'NO_ACL_VISIBLE_ACCOUNT',
        ]);

        // Authenticate as German-locale restricted caller (ambient language = de_DE, Account.name = no).
        $this->auth('locale_de_caller');
        $emDe = $this->getEntityManager();
        /** @var User $enTargetFetched */
        $enTargetFetched = $emDe->getRDBRepositoryByClass(User::class)->getById($enTarget->getId());
        /** @var User $deCallerFetched */
        $deCallerFetched = $emDe->getRDBRepositoryByClass(User::class)->getById($deCaller->getId());
        $htmlizerFactory = $this->getInjectableFactory()->create(HtmlizerFactory::class);

        $enHtmlizer = $htmlizerFactory->createForUser($enTargetFetched);
        $renderedStatus = $enHtmlizer->render($sampleCase, '{{status}}', null, true);
        $this->assertSame(
            'New',
            $renderedStatus,
            'HtmlizerFactory::createForUser() must use system default language, not ambient HTTP caller language.'
        );

        $noAclParams = new CreateForUserParams();
        $noAclParams->applyAcl = false;
        $noAclParams->useUserTimezone = true;

        $noAclHtmlizer = $htmlizerFactory->createForUser($deCallerFetched, $noAclParams);
        $renderedAccName = $noAclHtmlizer->render($sampleAcc, '{{name}}', null, true);
        $this->assertSame(
            'NO_ACL_VISIBLE_ACCOUNT',
            $renderedAccName,
            'HtmlizerFactory::createForUser() with applyAcl=false must not inherit ambient user/ACL.'
        );

        // --- B3: AssignmentProcessor::loadParentNameFields() must not leak forbidden parent name ---
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $assigner = $this->createUser('assign_parent_sender', []);
        $taskUser = $this->createUser([
            'userName' => 'assign_task_noparent',
            'emailAddress' => 'assign-task@example.test',
        ], [
            Role::FIELD_DATA => [
                Task::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
            ],
        ]);
        /** @var Preferences $taskPref */
        $taskPref = $em->getEntityById(Preferences::ENTITY_TYPE, $taskUser->getId());
        $taskPref->set('receiveAssignmentEmailNotifications', true);
        $em->saveEntity($taskPref);

        $secretParentAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'CONFIDENTIAL_PHOENIX_ACQ',
        ]);
        $taskEntity = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'VISIBLE_TASK_TITLE',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $secretParentAcc->getId(),
            'assignedUserId' => $taskUser->getId(),
        ]);

        // --- B4 + N1: Inactive portal blocked, multi-portal defaultPortalId respected, EmailReceived from ACL ---
        $portalAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Portal B4 Account',
        ]);
        $portalContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Portal',
            'lastName' => 'B4',
            'accountId' => $portalAcc->getId(),
        ]);

        $allowRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            'name' => 'Allow Case Portal Role',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => (object) [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ]);
        $denyRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            'name' => 'Deny Case Portal Role',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => (object) [
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $inactivePortal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Inactive Portal B4',
            'isActive' => false,
            'portalRolesIds' => [$allowRole->getId()],
        ]);
        $activeAllowPortal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Active Allow Portal',
            'isActive' => true,
            'portalRolesIds' => [$allowRole->getId()],
        ]);
        $activeDefaultDenyPortal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Active Default Deny Portal',
            'isActive' => true,
            'portalRolesIds' => [$denyRole->getId()],
        ]);

        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('streamEmailNotifications', true);
        $configWriter->set('portalStreamEmailNotifications', true);
        $configWriter->set('streamEmailNotificationsEntityList', [Account::ENTITY_TYPE, CaseObj::ENTITY_TYPE]);
        $configWriter->set('streamEmailNotificationsTypeList', ['Post', 'Status', 'EmailReceived']);
        $configWriter->set('streamEmailNotificationsEmailReceivedEntityTypeList', [Account::ENTITY_TYPE, CaseObj::ENTITY_TYPE]);
        $configWriter->set('emailNotificationsDelay', 0);
        $configWriter->set('defaultPortalId', $activeDefaultDenyPortal->getId());
        $configWriter->save();
        $this->reCreateApplication();
        $this->authenticate(null);
        $em = $this->getEntityManager();

        $activePortalPositive = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'portal_b4_active_pos',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'ActivePortalPos',
            'isActive' => true,
            'emailAddress' => 'portal-active-pos@example.test',
            'contactId' => $portalContact->getId(),
            'accountsIds' => [$portalAcc->getId()],
            'portalsIds' => [$activeAllowPortal->getId()],
        ]);
        $inactivePortalUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'portal_b4_inactive',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'InactivePortal',
            'isActive' => true,
            'emailAddress' => 'portal-inactive@example.test',
            'contactId' => $portalContact->getId(),
            'accountsIds' => [$portalAcc->getId()],
            'portalsIds' => [$inactivePortal->getId()],
        ]);
        $multiPortalUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'portal_b4_multi',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'MultiPortal',
            'isActive' => true,
            'emailAddress' => 'portal-multi@example.test',
            'contactId' => $portalContact->getId(),
            'accountsIds' => [$portalAcc->getId()],
            'portalsIds' => [$activeAllowPortal->getId(), $activeDefaultDenyPortal->getId()],
        ]);
        $fromMaskedUser = $this->createUser([
            'userName' => 'email_from_masked',
            'emailAddress' => 'email-from-masked@example.test',
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    'from' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        // Task reminder user with Task.dateEnd forbidden (N2).
        $taskDateMaskedUser = $this->createUser([
            'userName' => 'task_date_masked',
            'emailAddress' => 'task-date-masked@example.test',
        ], [
            Role::FIELD_DATA => [
                Task::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
            Role::FIELD_FIELD_DATA => [
                Task::ENTITY_TYPE => [
                    'dateEnd' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        foreach ([$activePortalPositive, $inactivePortalUser, $multiPortalUser, $fromMaskedUser] as $u) {
            /** @var Preferences $p */
            $p = $em->getEntityById(Preferences::ENTITY_TYPE, $u->getId());
            $p->set('receiveStreamEmailNotifications', true);
            $em->saveEntity($p);
        }

        $b4Case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'PORTAL_B4_CASE_SECRET',
            'accountId' => $portalAcc->getId(),
            'contactId' => $portalContact->getId(),
        ]);

        $b4Note = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'PORTAL_B4_NOTE_BODY',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $b4Case->getId(),
            'isInternal' => false,
        ]);

        $inboundEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'INBOUND_VISIBLE_SUBJ',
            'from' => 'vip@secret.test',
            'status' => Email::STATUS_ARCHIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $b4Case->getId(),
        ]);
        $emailReceivedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $b4Case->getId(),
            'data' => (object) [
                'emailId' => $inboundEmail->getId(),
                'emailName' => 'INBOUND_VISIBLE_SUBJ',
                'personEntityName' => 'SECRET_VIP_SENDER',
                'fromString' => 'vip@secret.test',
            ],
        ]);

        foreach ([$activePortalPositive, $inactivePortalUser, $multiPortalUser] as $pu) {
            $em->createEntity(Notification::ENTITY_TYPE, [
                'type' => Notification::TYPE_NOTE,
                'userId' => $pu->getId(),
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $b4Note->getId(),
            ]);
        }
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $fromMaskedUser->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $emailReceivedNote->getId(),
        ]);

        $remTask = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'TASK_POPUP_N2',
            'dateEnd' => gmdate('Y-m-d H:i:s', time() + 600),
            'assignedUserId' => $taskDateMaskedUser->getId(),
        ]);
        $em->createEntity(Reminder::ENTITY_TYPE, [
            'type' => Reminder::TYPE_POPUP,
            'entityType' => Task::ENTITY_TYPE,
            'entityId' => $remTask->getId(),
            'userId' => $taskDateMaskedUser->getId(),
            'remindAt' => gmdate('Y-m-d H:i:s', time() - 60),
            'startAt' => gmdate('Y-m-d H:i:s', time() + 600),
            'isSubmitted' => false,
        ]);

        // Run jobs in system/cron context.
        $this->authenticate(null);

        /** @var array<string, array{subject: string, body: string}> $assignSent */
        $assignSent = [];
        $assignSender = $this->createMock(EmailSender::class);
        $assignSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$assignSent): void {
                $to = $email->getToAddressList()[0] ?? '';
                $assignSent[$to] = [
                    'subject' => (string) $email->getSubject(),
                    'body' => (string) $email->getBody(),
                ];
            }
        );

        $assignmentProcessor = $this->getInjectableFactory()->createWithBinding(
            AssignmentProcessor::class,
            BindingContainerBuilder::create()
                ->bindInstance(EmailSender::class, $assignSender)
                ->build()
        );
        $assignmentProcessor->process(
            AssignmentProcessorData::create()
                ->withUserId($taskUser->getId())
                ->withAssignerUserId($assigner->getId())
                ->withEntityType(Task::ENTITY_TYPE)
                ->withEntityId($taskEntity->getId())
        );

        $this->assertArrayHasKey('assign-task@example.test', $assignSent);
        $this->assertStringContainsString('VISIBLE_TASK_TITLE', $assignSent['assign-task@example.test']['subject'] . ' ' . $assignSent['assign-task@example.test']['body']);
        $this->assertStringNotContainsString(
            'CONFIDENTIAL_PHOENIX_ACQ',
            $assignSent['assign-task@example.test']['subject'] . ' ' . $assignSent['assign-task@example.test']['body'],
            'AssignmentProcessor must not leak unreadable parent record names.'
        );

        /** @var array<string, list<array{subject: string, body: string}>> $notifSent */
        $notifSent = [];
        $mockMailSender = $this->createMock(MailSender::class);
        $mockMailSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$notifSent): void {
                $to = $email->getToAddressList()[0] ?? '';
                $notifSent[$to][] = [
                    'subject' => (string) $email->getSubject(),
                    'body' => (string) $email->getBody(),
                ];
            }
        );
        $mockEmailSender = $this->createMock(EmailSender::class);
        $mockEmailSender->method('withParams')->willReturn($mockMailSender);

        $notifProcessor = $this->getInjectableFactory()->createWithBinding(
            EmailNotificationProcessor::class,
            BindingContainerBuilder::create()
                ->bindInstance(EmailSender::class, $mockEmailSender)
                ->build()
        );
        $notifProcessor->process();

        $this->assertArrayHasKey(
            'portal-active-pos@example.test',
            $notifSent,
            'Positive control: portal user on active allowed portal must receive notification email.'
        );
        $this->assertArrayNotHasKey(
            'portal-inactive@example.test',
            $notifSent,
            'Portal user whose portal is inactive must not receive notification emails.'
        );
        $this->assertArrayNotHasKey(
            'portal-multi@example.test',
            $notifSent,
            'Multi-portal user must be evaluated consistently against active defaultPortalId.'
        );
        $this->assertArrayHasKey('email-from-masked@example.test', $notifSent);
        $maskedEmailPayload = $notifSent['email-from-masked@example.test'][0]['subject'] . ' ' .
            $notifSent['email-from-masked@example.test'][0]['body'];
        $this->assertStringNotContainsString(
            'SECRET_VIP_SENDER',
            $maskedEmailPayload,
            'EmailReceived notification must mask sender name when Email.from field is forbidden.'
        );
        $this->assertStringNotContainsString(
            'vip@secret.test',
            $maskedEmailPayload,
            'EmailReceived notification must mask fromString when Email.from field is forbidden.'
        );

        // N2: SubmitPopupReminders defaults Task to dateEnd and masks dateEnd when forbidden.
        /** @var array<string, list<array<string, mixed>>> $submitted */
        $submitted = [];
        $wsSub = $this->createMock(WebSocketSubmission::class);
        $wsSub->method('submit')->willReturnCallback(
            static function (string $topic, ?string $userId = null, ?array $data = null) use (&$submitted): void {
                if ($userId !== null && $data !== null) {
                    $submitted[$userId] = $data['list'] ?? [];
                }
            }
        );
        $wsConfig = $this->createMock(WebSocketConfigDataProvider::class);
        $wsConfig->method('isEnabled')->willReturn(true);

        $popupJob = $this->getInjectableFactory()->createWithBinding(
            SubmitPopupReminders::class,
            BindingContainerBuilder::create()
                ->bindInstance(WebSocketSubmission::class, $wsSub)
                ->bindInstance(WebSocketConfigDataProvider::class, $wsConfig)
                ->build()
        );
        $popupJob->run();

        $this->assertArrayHasKey($taskDateMaskedUser->getId(), $submitted);
        $taskPayload = $submitted[$taskDateMaskedUser->getId()][0]['data'];
        $this->assertSame('dateEnd', $taskPayload->dateField, 'SubmitPopupReminders must default Task reminders to dateEnd.');
        $this->assertNull($taskPayload->attributes->dateEnd, 'SubmitPopupReminders must mask forbidden Task.dateEnd.');
    }

    public function testRecentCommitAuditFindingsPortalAclEmailBodyAssignmentMultiPortalAndHtmlizer(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('siteUrl', 'https://crm.example.test');
        $configWriter->set('outboundEmailFromAddress', 'noreply@example.test');
        $configWriter->set('smtpServer', 'smtp.example.test');
        $configWriter->set('timeZone', 'UTC');
        $configWriter->set('dateFormat', 'MM/DD/YYYY');
        $configWriter->set('timeFormat', 'hh:mm a');
        $configWriter->set('language', 'en_US');
        $configWriter->set('streamEmailNotifications', true);
        $configWriter->set('portalStreamEmailNotifications', true);
        $configWriter->set('streamEmailNotificationsEntityList', [Account::ENTITY_TYPE, CaseObj::ENTITY_TYPE]);
        $configWriter->set('streamEmailNotificationsTypeList', ['Post', 'Status', 'EmailReceived']);
        $configWriter->set('streamEmailNotificationsEmailReceivedEntityTypeList', [Account::ENTITY_TYPE, CaseObj::ENTITY_TYPE]);
        $configWriter->set('emailNotificationsDelay', 0);
        $configWriter->set('assignmentEmailNotifications', true);
        $configWriter->set('assignmentEmailNotificationsEntityList', [Email::ENTITY_TYPE, Meeting::ENTITY_TYPE]);
        $configWriter->save();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Shared Tenant Account']);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Portal',
            'lastName' => 'Member',
            'accountId' => $account->getId(),
        ]);
        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Audit Finding Case',
            'accountId' => $account->getId(),
            'contactId' => $contact->getId(),
        ]);

        // --- FINDING-01: Cross-portal / inactive-portal escalation in UserAclManagerProvider ---
        $allowCasePortalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            'name' => 'Allow Case Portal Role',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => (object) [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ]);
        $denyCasePortalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            'name' => 'Deny Case Portal Role',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => (object) [
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $portalA = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Audit Portal A',
            'isActive' => true,
            'customUrl' => 'https://portal-a.example.test',
            'portalRolesIds' => [$allowCasePortalRole->getId()],
        ]);
        $portalBInactive = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Audit Portal B Inactive',
            'isActive' => false,
            'portalRolesIds' => [$allowCasePortalRole->getId()],
        ]);
        $portalBRestricted = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Audit Portal B Restricted',
            'isActive' => true,
            'customUrl' => 'https://portal-b.example.test',
            'timeZone' => 'Europe/Berlin',
            'dateFormat' => 'DD.MM.YYYY',
            'timeFormat' => 'HH:mm',
            'language' => 'de_DE',
            'portalRolesIds' => [$denyCasePortalRole->getId()],
        ]);

        $portalUserA = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'f01_portal_a',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'PortalA',
            'isActive' => true,
            'contactId' => $contact->getId(),
            'accountsIds' => [$account->getId()],
            'portalsIds' => [$portalA->getId()],
        ]);
        $portalUserBInactive = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'f01_portal_b_inactive',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'PortalBInactive',
            'isActive' => true,
            'contactId' => $contact->getId(),
            'accountsIds' => [$account->getId()],
            'portalsIds' => [$portalBInactive->getId()],
        ]);
        $portalUserBRestricted = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'f01_portal_b_restricted',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'PortalBRestricted',
            'isActive' => true,
            'contactId' => $contact->getId(),
            'accountsIds' => [$account->getId()],
            'portalsIds' => [$portalBRestricted->getId()],
        ]);

        // --- FINDING-06: Multi-portal user linked to Portal A (primary/default) + Portal B Restricted (secondary) ---
        $multiPortalUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'f06_multi_portal',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'MultiPortal',
            'emailAddress' => 'f06-multi@example.test',
            'isActive' => true,
            'contactId' => $contact->getId(),
            'accountsIds' => [$account->getId()],
            'portalsIds' => [$portalA->getId(), $portalBRestricted->getId()],
        ]);
        /** @var Preferences $multiPref */
        $multiPref = $em->getEntityById(Preferences::ENTITY_TYPE, $multiPortalUser->getId());
        $multiPref->set('receiveStreamEmailNotifications', true);
        $em->saveEntity($multiPref);

        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('defaultPortalId', $portalA->getId());
        $configWriter->save();
        $this->reCreateApplication();
        $em = $this->getEntityManager();

        // --- FINDING-02: EmailReceived notification Email.body / bodyPlain field-level ACL ---
        $bodyBlockedUser = $this->createUser([
            'userName' => 'f02_body_blocked',
            'emailAddress' => 'f02-blocked@example.test',
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    'body' => [Table::ACTION_READ => Table::LEVEL_NO],
                    'bodyPlain' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);
        $bodyAllowedUser = $this->createUser([
            'userName' => 'f02_body_allowed',
            'emailAddress' => 'f02-allowed@example.test',
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);
        foreach ([$bodyBlockedUser, $bodyAllowedUser] as $u) {
            /** @var Preferences $p */
            $p = $em->getEntityById(Preferences::ENTITY_TYPE, $u->getId());
            $p->set('receiveStreamEmailNotifications', true);
            $p->set('receiveAssignmentEmailNotifications', true);
            $em->saveEntity($p);
        }

        $inboundEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Inbound Case Subject',
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'customer@external.test',
            'body' => 'CONFIDENTIAL_INBOUND_BODY_SECRET',
            'bodyPlain' => 'CONFIDENTIAL_INBOUND_BODY_SECRET',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ]);
        $emailReceivedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'post' => 'CONFIDENTIAL_INBOUND_BODY_SECRET',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $inboundEmail->getId(),
            'data' => (object) [
                'emailId' => $inboundEmail->getId(),
                'emailName' => 'Inbound Case Subject',
                'fromString' => 'customer@external.test',
            ],
        ]);
        foreach ([$bodyBlockedUser, $bodyAllowedUser] as $u) {
            $em->createEntity(Notification::ENTITY_TYPE, [
                'type' => Notification::TYPE_NOTE,
                'userId' => $u->getId(),
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $emailReceivedNote->getId(),
                'data' => (object) ['noteId' => $emailReceivedNote->getId()],
            ]);
        }

        // FINDING-06 fixture: No-parent Note targeting ONLY secondary portal ($portalBRestricted).
        $secondaryPortalNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'SECONDARY_PORTAL_ANNOUNCEMENT',
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portalBRestricted->getId()],
        ]);
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $multiPortalUser->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $secondaryPortalNote->getId(),
            'data' => (object) ['noteId' => $secondaryPortalNote->getId()],
        ]);

        // FINDING-04 fixture: Email entity assigned via assignedUserId (Email has both assignedUser and assignedUsers!).
        $assignedEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Assigned Email Record F04',
            'status' => Email::STATUS_ARCHIVED,
            'assignedUserId' => $bodyAllowedUser->getId(),
        ]);

        // --- Execute FINDING-01 in simulated Portal A HTTP ApplicationState ---
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $portalAFetched = $em->getRDBRepositoryByClass(Portal::class)->getById($portalA->getId());
        $portalUserAFetched = $em->getRDBRepositoryByClass(User::class)->getById($portalUserA->getId());
        $portalUserBInactiveFetched = $em->getRDBRepositoryByClass(User::class)->getById($portalUserBInactive->getId());
        $portalUserBRestrictedFetched = $em->getRDBRepositoryByClass(User::class)->getById($portalUserBRestricted->getId());
        $caseFetched = $em->getRDBRepositoryByClass(CaseObj::class)->getById($case->getId());
        $this->assertNotNull($portalAFetched);
        $this->assertNotNull($portalUserAFetched);
        $this->assertNotNull($portalUserBInactiveFetched);
        $this->assertNotNull($portalUserBRestrictedFetched);
        $this->assertNotNull($caseFetched);

        $portalAclManagerContainer = $this->getInjectableFactory()->create(\Espo\Core\Portal\AclManagerContainer::class);
        $portalAAclManager = $portalAclManagerContainer->get($portalAFetched);
        $mockAppState = $this->createMock(\Espo\Core\ApplicationState::class);
        $mockAppState->method('isPortal')->willReturn(true);
        $mockAppState->method('getPortal')->willReturn($portalAFetched);
        $mockAppState->method('hasUser')->willReturn(true);
        $mockAppState->method('getUser')->willReturn($portalUserAFetched);

        $providerInPortalA = new \Espo\Core\Utils\Acl\UserAclManagerProvider(
            $em,
            $portalAAclManager,
            $portalAclManagerContainer,
            $mockAppState,
            $this->getContainer()->getByClass(\Espo\Core\Utils\Config::class),
        );

        // Positive control: Portal A user gets Portal A and can read Case.
        $this->assertSame($portalAFetched->getId(), $providerInPortalA->resolveActivePortal($portalUserAFetched)?->getId());
        $this->assertTrue($providerInPortalA->get($portalUserAFetched)->checkEntityRead($portalUserAFetched, $caseFetched));

        // FINDING-01a: Portal B inactive user must NOT inherit Portal A!
        $this->assertNull(
            $providerInPortalA->resolveActivePortal($portalUserBInactiveFetched),
            'FINDING-01: resolveActivePortal() inside Portal A request must not return Portal A for user of inactive Portal B.'
        );
        $threwNotAvailable = false;
        try {
            $providerInPortalA->get($portalUserBInactiveFetched);
        } catch (\Espo\Core\Acl\Exceptions\NotAvailable) {
            $threwNotAvailable = true;
        }
        $this->assertTrue(
            $threwNotAvailable,
            'FINDING-01: UserAclManagerProvider::get() inside Portal A request must throw NotAvailable for user with only inactive portal.'
        );

        // FINDING-01b: Portal B restricted user must get Portal B's ACL (Case read=no), NOT Portal A's ACL!
        $this->assertSame(
            $portalBRestricted->getId(),
            $providerInPortalA->resolveActivePortal($portalUserBRestrictedFetched)?->getId(),
            'FINDING-01: resolveActivePortal() inside Portal A request must resolve user B own active portal.'
        );
        $this->assertFalse(
            $providerInPortalA->get($portalUserBRestrictedFetched)->checkEntityRead($portalUserBRestrictedFetched, $caseFetched),
            'FINDING-01: UserAclManagerProvider::get() inside Portal A request must not escalate user B with Portal A roles.'
        );

        // --- Execute FINDING-02 & FINDING-06 via EmailNotification\Processor ---
        /** @var array<string, list<array{subject: string, body: string}>> $sent */
        $sent = [];
        $mockMailSender = $this->createMock(MailSender::class);
        $mockMailSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$sent): void {
                $to = $email->getToAddressList()[0] ?? '';
                $sent[$to][] = [
                    'subject' => (string) $email->getSubject(),
                    'body' => (string) $email->getBody(),
                ];
            }
        );
        $mockEmailSender = $this->createMock(EmailSender::class);
        $mockEmailSender->method('withParams')->willReturn($mockMailSender);
        $mockEmailSender->method('create')->willReturn($mockMailSender);

        $notifProcessor = $this->getInjectableFactory()->createWithBinding(
            EmailNotificationProcessor::class,
            BindingContainerBuilder::create()->bindInstance(EmailSender::class, $mockEmailSender)->build()
        );
        $notifProcessor->process();

        $this->assertArrayHasKey('f02-allowed@example.test', $sent);
        $this->assertStringContainsString(
            'CONFIDENTIAL_INBOUND_BODY_SECRET',
            $sent['f02-allowed@example.test'][0]['body'],
            'FINDING-02 positive control: user with Email.body read access receives email body.'
        );
        $this->assertArrayHasKey('f02-blocked@example.test', $sent);
        $this->assertStringNotContainsString(
            'CONFIDENTIAL_INBOUND_BODY_SECRET',
            $sent['f02-blocked@example.test'][0]['body'],
            'FINDING-02: EmailReceived notification must strip Email.body when field read=no.'
        );

        $this->assertArrayHasKey(
            'f06-multi@example.test',
            $sent,
            'FINDING-06: Multi-portal user must receive no-parent TARGET_PORTALS email notification for secondary active portal.'
        );
        $this->assertStringContainsString(
            'https://portal-b.example.test',
            $sent['f06-multi@example.test'][0]['body'],
            'FINDING-06: Notification link must use the matched secondary portal URL.'
        );

        // --- Execute FINDING-04 via AssignmentProcessor on Email ---
        $assignSent = [];
        $assignEmailSender = $this->createMock(EmailSender::class);
        $assignEmailSender->method('send')->willReturnCallback(
            static function (Email $email) use (&$assignSent): void {
                $to = $email->getToAddressList()[0] ?? '';
                $assignSent[$to][] = (string) $email->getSubject();
            }
        );

        $assignProcessor = $this->getInjectableFactory()->createWithBinding(
            AssignmentProcessor::class,
            BindingContainerBuilder::create()->bindInstance(EmailSender::class, $assignEmailSender)->build()
        );
        $assignProcessor->process(
            AssignmentProcessorData::create()
                ->withUserId($bodyAllowedUser->getId())
                ->withAssignerUserId($bodyBlockedUser->getId())
                ->withEntityType(Email::ENTITY_TYPE)
                ->withEntityId($assignedEmail->getId())
        );
        $this->assertArrayHasKey(
            'f02-allowed@example.test',
            $assignSent,
            'FINDING-04: AssignmentProcessor must send assignment email for Email entity assigned via assignedUserId.'
        );

        // --- Execute FINDING-08 via HtmlizerFactory::createForUser() for portal user inheriting Portal settings ---
        $htmlizerFactory = $this->getInjectableFactory()->create(HtmlizerFactory::class);
        $sampleMeeting = $em->getNewEntity(Meeting::ENTITY_TYPE);
        $sampleMeeting->set('dateStart', '2026-06-15 10:00:00');
        $portalHtmlParams = new CreateForUserParams();
        $portalHtmlParams->useUserTimezone = true;
        $portalHtmlParams->applyAcl = false;
        $renderedForPortalB = $htmlizerFactory
            ->createForUser($portalUserBRestrictedFetched, $portalHtmlParams)
            ->render($sampleMeeting, '{{dateStart}}', null, true);

        $this->assertSame(
            '15.06.2026 12:00',
            trim($renderedForPortalB),
            'FINDING-08: HtmlizerFactory::createForUser() must fall back to active portal timeZone/dateFormat/timeFormat (Europe/Berlin DD.MM.YYYY HH:mm).'
        );
    }
}
