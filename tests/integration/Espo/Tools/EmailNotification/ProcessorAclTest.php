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
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Tools\EmailNotification\Processor;
use tests\integration\Core\BaseTestCase;

class ProcessorAclTest extends BaseTestCase
{
    protected $initData = [
        'config' => [
            'mentionEmailNotifications' => true,
            'streamEmailNotifications' => true,
            'portalStreamEmailNotifications' => true,
            'emailNotificationsDelay' => 0,
            'streamEmailNotificationsEntityList' => [CaseObj::ENTITY_TYPE, Account::ENTITY_TYPE],
            'streamEmailNotificationsTypeList' => [Note::TYPE_POST, 'Status', Note::TYPE_EMAIL_RECEIVED],
            'siteUrl' => 'https://crm.example.com',
        ],
    ];

    /**
     * @param Email[] $sentEmails
     */
    private function createProcessorWithCapture(
        array &$sentEmails,
        ?TemplateFileManager $templateFileManager = null,
        ?Log $log = null,
    ): Processor {
        $sender = $this->createMock(Sender::class);
        $sender->method('withParams')->willReturnSelf();
        $sender->method('withAddedHeader')->willReturnSelf();
        $sender->method('send')->willReturnCallback(function (Email $email) use (&$sentEmails): void {
            $sentEmails[] = $email;
        });

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('withParams')->willReturn($sender);
        $emailSender->method('withAddedHeader')->willReturn($sender);
        $emailSender->method('send')->willReturnCallback(function (Email $email) use (&$sentEmails): void {
            $sentEmails[] = $email;
        });

        if ($log === null) {
            $log = $this->createMock(Log::class);
            $log->expects($this->never())->method('error');
        }

        $with = [
            'emailSender' => $emailSender,
            'log' => $log,
        ];

        if ($templateFileManager !== null) {
            $with['templateFileManager'] = $templateFileManager;
        }

        return $this->getInjectableFactory()->createWith(Processor::class, $with);
    }

    private function enableNotificationPreferences(User $user): void
    {
        $em = $this->getEntityManager();
        $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $this->assertNotNull($prefs);

        $prefs->set([
            'receiveMentionEmailNotifications' => true,
            'receiveStreamEmailNotifications' => true,
        ]);
        $em->saveEntity($prefs);
    }

    private function clearAllNotifications(): void
    {
        $em = $this->getEntityManager();
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->delete()
                ->from(Notification::ENTITY_TYPE)
                ->build()
        );
    }

    private function createNotification(
        User $user,
        Note $note,
        string $type,
        bool $overrideRelatedParent = false,
        ?string $relatedParentType = null,
        ?string $relatedParentId = null,
    ): Notification {
        /** @var Notification */
        return $this->getEntityManager()->createEntity(Notification::ENTITY_TYPE, [
            'type' => $type,
            'userId' => $user->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $note->getId(),
            'relatedParentType' => $overrideRelatedParent ? $relatedParentType : $note->getParentType(),
            'relatedParentId' => $overrideRelatedParent ? $relatedParentId : $note->getParentId(),
            'read' => false,
            'emailIsProcessed' => false,
        ]);
    }

    public function testMentionBlocksPrivateNoParentPostsAndInactiveOrPortalUsers(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Team B']);

        $author = $this->createUser([
            'userName' => 'author',
            'lastName' => 'Author',
            'emailAddress' => 'author@example.com',
            'teamsIds' => [$teamA->getId()],
        ]);

        $victim = $this->createUser([
            'userName' => 'victim',
            'lastName' => 'Victim',
            'emailAddress' => 'victim@example.com',
            'teamsIds' => [$teamB->getId()],
        ]);

        $inactive = $this->createUser([
            'userName' => 'inactive_user',
            'lastName' => 'Inactive',
            'emailAddress' => 'inactive@example.com',
            'isActive' => false,
            'teamsIds' => [$teamB->getId()],
        ]);

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Active Portal',
            'isActive' => true,
        ]);

        $portalUser = $this->createUser(
            [
                'userName' => 'portal_mention',
                'lastName' => 'Portal',
                'emailAddress' => 'portal_mention@example.com',
                'portalsIds' => [$portal->getId()],
            ],
            isPortal: true,
        );

        foreach ([$victim, $inactive, $portalUser] as $u) {
            $this->enableNotificationPreferences($u);
        }

        // Private self post mentioning victim -> must be blocked.
        /** @var Note $selfNote */
        $selfNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_SELF,
            'post' => 'Secret self note @victim',
            'createdById' => $author->getId(),
        ]);

        // Private Team A post mentioning victim (in Team B) -> must be blocked.
        /** @var Note $teamANote */
        $teamANote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_TEAMS,
            'teamsIds' => [$teamA->getId()],
            'post' => 'Secret Team A note @victim',
            'createdById' => $author->getId(),
        ]);

        // Team B post mentioning victim, inactive, and portal user -> ONLY victim allowed.
        /** @var Note $teamBNote */
        $teamBNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_TEAMS,
            'teamsIds' => [$teamB->getId()],
            'post' => 'Legitimate Team B note @victim',
            'createdById' => $author->getId(),
        ]);

        $this->clearAllNotifications();

        $this->createNotification($victim, $selfNote, Notification::TYPE_MENTION_IN_POST);
        $this->createNotification($victim, $teamANote, Notification::TYPE_MENTION_IN_POST);
        $this->createNotification($victim, $teamBNote, Notification::TYPE_MENTION_IN_POST);
        $this->createNotification($inactive, $teamBNote, Notification::TYPE_MENTION_IN_POST);
        $this->createNotification($portalUser, $teamBNote, Notification::TYPE_MENTION_IN_POST);

        $this->authenticate(null);

        $sentEmails = [];
        $this->createProcessorWithCapture($sentEmails)->process();

        $this->assertCount(1, $sentEmails);
        $this->assertSame('victim@example.com', $sentEmails[0]->get('to'));
        $this->assertStringContainsString('Legitimate Team B note', (string) $sentEmails[0]->getBody());
        $this->assertStringNotContainsString('Secret self note', (string) $sentEmails[0]->getBody());
        $this->assertStringNotContainsString('Secret Team A note', (string) $sentEmails[0]->getBody());
    }

    public function testMentionEnforcesParentStreamAndNameFieldAcl(): void
    {
        $em = $this->getEntityManager();

        $noStreamUser = $this->createUser(
            [
                'userName' => 'nostream',
                'lastName' => 'NoStream',
                'emailAddress' => 'nostream@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_NO,
                    ],
                ],
            ],
        );

        $hiddenNameUser = $this->createUser(
            [
                'userName' => 'hiddenname',
                'lastName' => 'HiddenName',
                'emailAddress' => 'hiddenname@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                ],
                'fieldData' => [
                    CaseObj::ENTITY_TYPE => [
                        Field::NAME => [Table::ACTION_READ => Table::LEVEL_NO],
                    ],
                ],
            ],
        );

        $this->enableNotificationPreferences($noStreamUser);
        $this->enableNotificationPreferences($hiddenNameUser);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Confidential Case Title',
        ]);

        /** @var Note $note */
        $note = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'post' => 'Check this case',
        ]);

        $this->clearAllNotifications();

        $this->createNotification($noStreamUser, $note, Notification::TYPE_MENTION_IN_POST);
        $this->createNotification($hiddenNameUser, $note, Notification::TYPE_MENTION_IN_POST);

        $this->authenticate(null);

        $sentEmails = [];
        $this->createProcessorWithCapture($sentEmails)->process();

        $this->assertCount(1, $sentEmails);
        $this->assertSame('hiddenname@example.com', $sentEmails[0]->get('to'));
        $this->assertStringNotContainsString('Confidential Case Title', (string) $sentEmails[0]->getBody());
    }

    public function testNotePostBlocksInternalForPortalAndEnforcesPortalIsolation(): void
    {
        $em = $this->getEntityManager();

        $portalA = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Portal A', 'isActive' => true]);
        $portalB = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Portal B', 'isActive' => true]);
        $portalInactive = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Portal C', 'isActive' => false]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Customer Account']);
        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal Case',
            'accountId' => $account->getId(),
        ]);

        $portalUser = $this->createUser(
            [
                'userName' => 'portal_stream',
                'lastName' => 'Portal',
                'emailAddress' => 'portal_stream@example.com',
                'portalsIds' => [$portalA->getId(), $portalInactive->getId()],
                'accountsIds' => [$account->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => 'account',
                        Table::ACTION_STREAM => 'account',
                    ],
                ],
            ],
            isPortal: true,
        );
        $this->enableNotificationPreferences($portalUser);

        /** @var Note $internalNote */
        $internalNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'isInternal' => true,
            'post' => 'Internal staff secret',
        ]);

        /** @var Note $publicCaseNote */
        $publicCaseNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'isInternal' => false,
            'post' => 'Public case update',
        ]);

        /** @var Note $crossPortalNote */
        $crossPortalNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portalB->getId()],
            'post' => 'Portal B secret announcement',
        ]);

        /** @var Note $inactivePortalNote */
        $inactivePortalNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portalInactive->getId()],
            'post' => 'Inactive portal announcement',
        ]);

        /** @var Note $ownPortalNote */
        $ownPortalNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portalA->getId()],
            'post' => 'Portal A welcome announcement',
        ]);

        $this->clearAllNotifications();

        $this->createNotification($portalUser, $internalNote, Notification::TYPE_NOTE);
        $this->createNotification($portalUser, $publicCaseNote, Notification::TYPE_NOTE);
        $this->createNotification($portalUser, $crossPortalNote, Notification::TYPE_NOTE);
        $this->createNotification($portalUser, $inactivePortalNote, Notification::TYPE_NOTE);
        $this->createNotification($portalUser, $ownPortalNote, Notification::TYPE_NOTE);

        $this->authenticate(null);

        $sentEmails = [];
        $this->createProcessorWithCapture($sentEmails)->process();

        $this->assertCount(2, $sentEmails);

        $bodies = implode("\n", array_map(fn (Email $e) => (string) $e->getBody(), $sentEmails));

        $this->assertStringContainsString('Public case update', $bodies);
        $this->assertStringContainsString('Portal A welcome announcement', $bodies);
        $this->assertStringNotContainsString('Internal staff secret', $bodies);
        $this->assertStringNotContainsString('Portal B secret announcement', $bodies);
        $this->assertStringNotContainsString('Inactive portal announcement', $bodies);
    }

    public function testNoteStatusEnforcesStatusFieldAndSuperParentAcl(): void
    {
        $em = $this->getEntityManager();

        $statusForbiddenUser = $this->createUser(
            [
                'userName' => 'status_forbidden',
                'lastName' => 'User',
                'emailAddress' => 'status_forbidden@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                    Account::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
                'fieldData' => [
                    CaseObj::ENTITY_TYPE => [
                        'status' => [Table::ACTION_READ => Table::LEVEL_NO],
                    ],
                ],
            ],
        );

        $statusAllowedUser = $this->createUser(
            [
                'userName' => 'status_allowed',
                'lastName' => 'User',
                'emailAddress' => 'status_allowed@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                    Account::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        );

        $superParentAllowedUser = $this->createUser(
            [
                'userName' => 'superparent_allowed',
                'lastName' => 'User',
                'emailAddress' => 'superparent_allowed@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                    Account::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                    ],
                ],
            ],
        );

        $this->enableNotificationPreferences($statusForbiddenUser);
        $this->enableNotificationPreferences($statusAllowedUser);
        $this->enableNotificationPreferences($superParentAllowedUser);

        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Hidden SuperParent Account']);
        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Visible Case',
            'accountId' => $account->getId(),
            'status' => 'Closed',
        ]);

        /** @var Note $statusNote */
        $statusNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_UPDATE,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $account->getId(),
            'data' => [
                'value' => 'Closed',
                'fields' => ['status'],
            ],
        ]);

        $this->clearAllNotifications();
        $this->createNotification($statusForbiddenUser, $statusNote, Notification::TYPE_NOTE);
        $this->createNotification($statusAllowedUser, $statusNote, Notification::TYPE_NOTE);
        $this->createNotification($superParentAllowedUser, $statusNote, Notification::TYPE_NOTE);

        $this->authenticate(null);

        /** @var TemplateFileManager $realTemplateFileManager */
        $realTemplateFileManager = $this->getContainer()->get('templateFileManager');
        $templateFileManager = $this->createMock(TemplateFileManager::class);
        $templateFileManager->method('getTemplate')->willReturnCallback(
            function (string $type, string $name, ?string $entityType = null) use ($realTemplateFileManager): string {
                $tpl = $realTemplateFileManager->getTemplate($type, $name, $entityType);

                if ($type === 'noteStatus' && $name === 'body') {
                    return $tpl . "\n<p>SuperParent: {{superParentName}} ({{superParentId}})</p>";
                }

                return $tpl;
            }
        );

        $sentEmails = [];
        $this->createProcessorWithCapture($sentEmails, $templateFileManager)->process();

        $this->assertCount(2, $sentEmails);

        $byRecipient = [];
        foreach ($sentEmails as $sent) {
            $byRecipient[(string) $sent->get('to')] = $sent;
        }

        $this->assertArrayNotHasKey('status_forbidden@example.com', $byRecipient);
        $this->assertArrayHasKey('status_allowed@example.com', $byRecipient);
        $this->assertArrayHasKey('superparent_allowed@example.com', $byRecipient);

        // Positive control: authorized user receives rendered superParentName & superParentId.
        $this->assertStringContainsString(
            'SuperParent: Hidden SuperParent Account (' . $account->getId() . ')',
            (string) $byRecipient['superparent_allowed@example.com']->getBody()
        );

        // Unauthorized user has both superParentName and superParentId redacted.
        $deniedBody = (string) $byRecipient['status_allowed@example.com']->getBody();
        $this->assertStringNotContainsString('Hidden SuperParent Account', $deniedBody);
        $this->assertStringNotContainsString($account->getId(), $deniedBody);
    }

    public function testNoteEmailReceivedEnforcesEmailReadAcl(): void
    {
        $em = $this->getEntityManager();

        $noEmailReadUser = $this->createUser(
            [
                'userName' => 'no_email_read',
                'lastName' => 'User',
                'emailAddress' => 'no_email_read@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                    Email::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        );

        $emailReadUser = $this->createUser(
            [
                'userName' => 'email_read',
                'lastName' => 'User',
                'emailAddress' => 'email_read@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                    Email::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                    ],
                ],
            ],
        );

        $this->enableNotificationPreferences($noEmailReadUser);
        $this->enableNotificationPreferences($emailReadUser);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [Field::NAME => 'Support Case']);
        $receivedEmail = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Sensitive Customer Email',
            'from' => 'customer@example.org',
            'status' => Email::STATUS_ARCHIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ]);

        /** @var Note $note */
        $note = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'post' => 'Sensitive body snippet',
            'data' => [
                'emailId' => $receivedEmail->getId(),
                'emailName' => 'Sensitive Customer Email',
                'fromString' => 'customer@example.org',
            ],
        ]);

        $this->clearAllNotifications();
        $this->createNotification($noEmailReadUser, $note, Notification::TYPE_NOTE);
        $this->createNotification($emailReadUser, $note, Notification::TYPE_NOTE);

        $this->authenticate(null);

        $sentEmails = [];
        $this->createProcessorWithCapture($sentEmails)->process();

        $this->assertCount(1, $sentEmails);
        $this->assertSame('email_read@example.com', $sentEmails[0]->get('to'));
    }

    public function testPortalUserWithOnlyInactivePortalReceivesNoEmail(): void
    {
        $em = $this->getEntityManager();

        $inactivePortal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Disabled Portal',
            'isActive' => false,
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Inactive Portal Account']);
        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Inactive Portal Case',
            'accountId' => $account->getId(),
        ]);

        $portalUser = $this->createUser(
            [
                'userName' => 'inactive_portal_only',
                'lastName' => 'Portal',
                'emailAddress' => 'inactive_portal_only@example.com',
                'portalsIds' => [$inactivePortal->getId()],
                'accountsIds' => [$account->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => 'account',
                        Table::ACTION_STREAM => 'account',
                    ],
                ],
            ],
            isPortal: true,
        );
        $this->enableNotificationPreferences($portalUser);

        /** @var Note $note */
        $note = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'isInternal' => false,
            'post' => 'Should not reach user of inactive portal',
        ]);

        $this->clearAllNotifications();
        $this->createNotification($portalUser, $note, Notification::TYPE_NOTE);

        $this->authenticate(null);

        $sentEmails = [];
        $this->createProcessorWithCapture($sentEmails)->process();

        $this->assertCount(0, $sentEmails, 'Portal user with only an inactive portal must not receive email notifications or internal CRM URL.');
    }

    public function testNoteEmailReceivedRedactsForbiddenEmailAndPersonFields(): void
    {
        $em = $this->getEntityManager();

        // Case 1: Contact IS readable AND Email.name IS readable, ONLY Email.from & Email.subject & Email.body are forbidden.
        // Proves resolveEmailReceivedFromName() gates on Email.from even when personEntity (Contact) is readable,
        // and subject gates on Email.subject even when Email.name is readable!
        $emailFromForbiddenUser = $this->createUser(
            [
                'userName' => 'email_from_forbidden',
                'lastName' => 'User',
                'emailAddress' => 'email_from_forbidden@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                    Email::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                    ],
                    Contact::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                    ],
                ],
                'fieldData' => [
                    Email::ENTITY_TYPE => [
                        'subject' => [Table::ACTION_READ => Table::LEVEL_NO],
                        'body' => [Table::ACTION_READ => Table::LEVEL_NO],
                        'from' => [Table::ACTION_READ => Table::LEVEL_NO],
                    ],
                ],
            ],
        );
        $this->enableNotificationPreferences($emailFromForbiddenUser);

        // Case 2: Email.from IS readable, ONLY Contact read is denied -> personEntityName must NOT leak!
        $contactForbiddenUser = $this->createUser(
            [
                'userName' => 'contact_forbidden_email_reader',
                'lastName' => 'User',
                'emailAddress' => 'contact_forbidden_email_reader@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                    Email::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                    ],
                    Contact::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        );
        $this->enableNotificationPreferences($contactForbiddenUser);

        $secretContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Secret',
            'lastName' => 'VIPSender',
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [Field::NAME => 'Public Support Case']);
        $receivedEmail = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Top Secret Email Subject',
            'from' => 'vip@secret.example.org',
            'status' => Email::STATUS_ARCHIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ]);

        /** @var Note $note */
        $note = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $receivedEmail->getId(),
            'post' => 'Top Secret Email Body Content',
            'data' => [
                'emailId' => $receivedEmail->getId(),
                'emailName' => 'Top Secret Email Subject',
                'personEntityType' => Contact::ENTITY_TYPE,
                'personEntityId' => $secretContact->getId(),
                'personEntityName' => 'Secret VIPSender',
                'fromString' => 'vip@secret.example.org',
            ],
        ]);

        $this->clearAllNotifications();
        $this->createNotification($emailFromForbiddenUser, $note, Notification::TYPE_NOTE);
        $this->createNotification($contactForbiddenUser, $note, Notification::TYPE_NOTE);

        $this->authenticate(null);

        $sentEmails = [];
        $this->createProcessorWithCapture($sentEmails)->process();

        $this->assertCount(2, $sentEmails);

        $byRecipient = [];
        foreach ($sentEmails as $sent) {
            $byRecipient[(string) $sent->get('to')] = $sent;
        }

        $emailFromMail = $byRecipient['email_from_forbidden@example.com'] ?? null;
        $this->assertNotNull($emailFromMail);
        $this->assertStringNotContainsString('Top Secret Email Subject', (string) $emailFromMail->getSubject());
        $this->assertStringNotContainsString('Top Secret Email Subject', (string) $emailFromMail->getBody());
        $this->assertStringNotContainsString('Top Secret Email Body Content', (string) $emailFromMail->getBody());
        $this->assertStringNotContainsString('Secret VIPSender', (string) $emailFromMail->getBody());
        $this->assertStringNotContainsString('vip@secret.example.org', (string) $emailFromMail->getBody());

        $contactMail = $byRecipient['contact_forbidden_email_reader@example.com'] ?? null;
        $this->assertNotNull($contactMail);
        $this->assertStringContainsString('Top Secret Email Subject', (string) $contactMail->getBody());
        $this->assertStringNotContainsString('Secret VIPSender', (string) $contactMail->getBody());
    }

    public function testUnknownParentAndRelatedTypesDoNotCrashProcessorForNonAdminAndPortalUsers(): void
    {
        $em = $this->getEntityManager();

        $regularUser = $this->createUser(
            [
                'userName' => 'unknown_parent_regular',
                'lastName' => 'Regular',
                'emailAddress' => 'unknown_parent_regular@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                ],
            ],
        );
        $this->enableNotificationPreferences($regularUser);

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Unknown Type Test Portal',
            'isActive' => true,
        ]);
        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            Field::NAME => 'Unknown Type Portal Role',
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $em->getRDBRepositoryByClass(Portal::class)->getRelation($portal, 'portalRoles')->relate($portalRole);

        $portalUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'unknown_parent_portal',
            'lastName' => 'Portal',
            'type' => User::TYPE_PORTAL,
            'emailAddress' => 'unknown_parent_portal@example.com',
            'portalsIds' => [$portal->getId()],
        ]);
        $this->enableNotificationPreferences($portalUser);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [Field::NAME => 'Healthy Case']);

        /** @var Note $brokenParentNote */
        $brokenParentNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => 'RemovedCustomEntity',
            'parentId' => 'missing-id-001',
            'post' => 'Orphaned mention',
        ]);

        /** @var Note $brokenRelatedNote */
        $brokenRelatedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'relatedType' => 'RemovedRelatedEntity',
            'relatedId' => 'missing-rel-001',
            'post' => 'Orphaned related note',
        ]);

        /** @var Note $healthyNote */
        $healthyNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'isInternal' => false,
            'post' => 'Legitimate mention after broken notes',
        ]);

        $this->clearAllNotifications();
        // Use relatedParentType=null on TYPE_NOTE rows for $brokenParentNote so getNotificationQueryBuilderNote()
        // selects them and routes both regular and portal users through processNotificationNote()!
        $this->createNotification($regularUser, $brokenParentNote, Notification::TYPE_MENTION_IN_POST);
        $this->createNotification($regularUser, $brokenParentNote, Notification::TYPE_NOTE, true, null, null);
        $this->createNotification($regularUser, $brokenRelatedNote, Notification::TYPE_NOTE);
        $this->createNotification($regularUser, $healthyNote, Notification::TYPE_MENTION_IN_POST);
        $this->createNotification($portalUser, $brokenParentNote, Notification::TYPE_NOTE, true, null, null);
        $this->createNotification($portalUser, $brokenRelatedNote, Notification::TYPE_NOTE);
        $this->createNotification($portalUser, $healthyNote, Notification::TYPE_NOTE);

        $this->authenticate(null);

        $sentEmails = [];
        $this->createProcessorWithCapture($sentEmails)->process();

        $this->assertCount(2, $sentEmails);

        $byRecipient = [];
        foreach ($sentEmails as $sent) {
            $byRecipient[(string) $sent->get('to')] = $sent;
        }

        $this->assertArrayHasKey('unknown_parent_regular@example.com', $byRecipient);
        $this->assertArrayHasKey('unknown_parent_portal@example.com', $byRecipient);
        $this->assertStringContainsString(
            'Legitimate mention after broken notes',
            (string) $byRecipient['unknown_parent_regular@example.com']->getBody()
        );
        $this->assertStringContainsString(
            'Legitimate mention after broken notes',
            (string) $byRecipient['unknown_parent_portal@example.com']->getBody()
        );
    }

    public function testMultiPortalEnforcesPerPortalAclAndDeliversSecondaryPortalNotifications(): void
    {
        $em = $this->getEntityManager();

        // Deterministic IDs so Portal A is always first in ORDER BY id ASC (primary/default),
        // while Portal B is the secondary active portal with distinct PortalRole permissions.
        $portalA = $em->createEntity(Portal::ENTITY_TYPE, [
            'id' => '00000000000000001',
            Field::NAME => 'Multi Portal A',
            'isActive' => true,
            'customUrl' => 'https://portal-a.example.com',
        ]);
        $portalB = $em->createEntity(Portal::ENTITY_TYPE, [
            'id' => '00000000000000002',
            Field::NAME => 'Multi Portal B',
            'isActive' => true,
            'customUrl' => 'https://portal-b.example.com',
        ]);

        // Portal A: DENIES Case (Scenario B), ALLOWS Account + Email (Scenario A trap if Portal A's ACL were reused for Portal B!).
        $portalRoleA = $em->createEntity(PortalRole::ENTITY_TYPE, [
            Field::NAME => 'Multi Portal Role A',
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => 'account',
                ],
            ],
        ]);
        $em->getRDBRepositoryByClass(Portal::class)->getRelation($portalA, 'portalRoles')->relate($portalRoleA);

        // Portal B: ALLOWS Case (account read + stream) with Case.name FORBIDDEN, DENIES Account & Email.
        $portalRoleB = $em->createEntity(PortalRole::ENTITY_TYPE, [
            Field::NAME => 'Multi Portal Role B',
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => 'account',
                    Table::ACTION_STREAM => 'account',
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
            ],
            'fieldData' => [
                CaseObj::ENTITY_TYPE => [
                    Field::NAME => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);
        $em->getRDBRepositoryByClass(Portal::class)->getRelation($portalB, 'portalRoles')->relate($portalRoleB);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Portal A Only Secret Account',
        ]);
        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal B Hidden Case Name',
            'accountId' => $account->getId(),
            'status' => 'Closed',
        ]);
        $accountEmail = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Portal A Readable Email',
            'status' => Email::STATUS_ARCHIVED,
            'accountId' => $account->getId(),
        ]);

        /** @var User $portalUser */
        $portalUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'multi_portal_user',
            'lastName' => 'MultiPortal',
            'type' => User::TYPE_PORTAL,
            'emailAddress' => 'multi_portal_user@example.com',
            'portalsIds' => [$portalA->getId(), $portalB->getId()],
            'accountsIds' => [$account->getId()],
        ]);
        $this->enableNotificationPreferences($portalUser);

        // Scenario A1: Standalone TARGET_PORTALS note targeting ONLY Portal B with related Email.
        // Portal A allows Email, Portal B denies Email -> MUST be blocked (Portal B's ACL enforced, NOT Portal A's).
        /** @var Note $portalBForbiddenRelatedNote */
        $portalBForbiddenRelatedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portalB->getId()],
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $accountEmail->getId(),
            'post' => 'Cross-portal email related bypass attempt',
        ]);

        // Scenario A2: Standalone TARGET_PORTALS note targeting ONLY Portal B (allowed) -> delivered with Portal B URL.
        /** @var Note $portalBAnnouncement */
        $portalBAnnouncement = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portalB->getId()],
            'post' => 'Portal B legitimate announcement',
        ]);

        // Scenario A4: Half-parented TARGET_PORTALS note (parentId set, parentType null) targeting ONLY Portal B
        // with related Email (Portal A allows Email, Portal B denies Email) -> MUST be blocked (Portal A must NOT bypass!).
        /** @var Note $halfParentedBlockedNote */
        $halfParentedBlockedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'parentId' => 'orphanparent00001',
            'parentType' => null,
            'portalsIds' => [$portalB->getId()],
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $accountEmail->getId(),
            'post' => 'Half-parented cross-portal bypass attempt',
        ]);

        // Scenario A5: Half-parented TARGET_PORTALS note targeting ONLY Portal B (allowed) -> delivered with Portal B URL.
        /** @var Note $halfParentedAllowedNote */
        $halfParentedAllowedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'parentId' => 'orphanparent00002',
            'parentType' => null,
            'portalsIds' => [$portalB->getId()],
            'post' => 'Half-parented Portal B legitimate announcement',
        ]);

        // Scenario B1 + A3: Parented Case NotePost where Portal A has Case=no, Portal B has Case=account & Case.name=no & Account=no.
        // MUST be delivered via Portal B with Portal B URL, Case.name redacted, AND superParent Account redacted!
        /** @var Note $casePostNote */
        $casePostNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $account->getId(),
            'isInternal' => false,
            'post' => 'Portal B case post body',
        ]);

        // Scenario B2: Parented Case status update (Note::TYPE_UPDATE) -> MUST also be delivered via Portal B
        // (not dropped by Portal A's Case=no!) with Portal B URL and Case.name + superParent Account redacted!
        /** @var Note $caseStatusNote */
        $caseStatusNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_UPDATE,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $account->getId(),
            'isInternal' => false,
            'data' => [
                'value' => 'Closed',
                'fields' => ['status'],
            ],
        ]);

        $this->clearAllNotifications();
        $this->createNotification($portalUser, $portalBForbiddenRelatedNote, Notification::TYPE_NOTE);
        $this->createNotification($portalUser, $portalBAnnouncement, Notification::TYPE_NOTE);
        $this->createNotification($portalUser, $halfParentedBlockedNote, Notification::TYPE_NOTE);
        $this->createNotification($portalUser, $halfParentedAllowedNote, Notification::TYPE_NOTE);
        $this->createNotification($portalUser, $casePostNote, Notification::TYPE_NOTE);
        $this->createNotification($portalUser, $caseStatusNote, Notification::TYPE_NOTE);

        $this->authenticate(null);

        /** @var TemplateFileManager $realTemplateFileManager */
        $realTemplateFileManager = $this->getContainer()->get('templateFileManager');
        $templateFileManager = $this->createMock(TemplateFileManager::class);
        $templateFileManager->method('getTemplate')->willReturnCallback(
            function (string $type, string $name, ?string $entityType = null) use ($realTemplateFileManager): string {
                $tpl = $realTemplateFileManager->getTemplate($type, $name, $entityType);

                if (($type === 'notePost' || $type === 'noteStatus') && $name === 'body') {
                    return $tpl . "\n<p>SuperParent: {{superParentName}} ({{superParentId}})</p>";
                }

                return $tpl;
            }
        );

        $sentEmails = [];
        $this->createProcessorWithCapture($sentEmails, $templateFileManager)->process();

        $this->assertCount(4, $sentEmails);

        $allBodies = implode("\n---\n", array_map(fn (Email $e) => (string) $e->getBody(), $sentEmails));
        $allSubjects = implode("\n---\n", array_map(fn (Email $e) => (string) $e->getSubject(), $sentEmails));

        // 1. Cross-portal related Email bypasses (both standalone and half-parented) blocked.
        $this->assertStringNotContainsString('Cross-portal email related bypass attempt', $allBodies);
        $this->assertStringNotContainsString('Half-parented cross-portal bypass attempt', $allBodies);

        // 2. Portal B announcements + Portal B Case post + Portal B Case status all delivered with Portal B URL (never Portal A URL!).
        $this->assertStringContainsString('Portal B legitimate announcement', $allBodies);
        $this->assertStringContainsString('Half-parented Portal B legitimate announcement', $allBodies);
        $this->assertStringContainsString('https://portal-b.example.com/#Notification', $allBodies);
        $this->assertStringContainsString('Portal B case post body', $allBodies);
        $this->assertStringContainsString('https://portal-b.example.com/#Case/view/' . $case->getId(), $allBodies);
        $this->assertStringContainsString('Closed', $allSubjects);
        $this->assertStringNotContainsString('https://portal-a.example.com', $allBodies);

        // 3. Portal B's field & scope restrictions enforced (Case.name=no, Account=no), NOT Portal A's permissive Account=all!
        $this->assertStringNotContainsString('Portal B Hidden Case Name', $allSubjects);
        $this->assertStringNotContainsString('Portal B Hidden Case Name', $allBodies);
        $this->assertStringNotContainsString('Portal A Only Secret Account', $allBodies);
        $this->assertStringNotContainsString($account->getId(), $allBodies);
    }
}
