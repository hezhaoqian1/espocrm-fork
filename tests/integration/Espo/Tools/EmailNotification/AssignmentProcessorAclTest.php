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
use Espo\Core\Name\Field;
use Espo\Core\Utils\Log;
use Espo\Entities\Email;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Task;
use Espo\Tools\EmailNotification\AssignmentProcessor;
use Espo\Tools\EmailNotification\AssignmentProcessorData;
use tests\integration\Core\BaseTestCase;

class AssignmentProcessorAclTest extends BaseTestCase
{
    protected $initData = [
        'config' => [
            'siteUrl' => 'https://crm.example.com',
        ],
    ];

    /**
     * @param Email[] $sentEmails
     */
    private function createProcessorWithCapture(array &$sentEmails): AssignmentProcessor
    {
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('send')->willReturnCallback(function (Email $email) use (&$sentEmails): void {
            $sentEmails[] = $email;
        });

        $log = $this->createMock(Log::class);
        $log->expects($this->never())->method('error');

        return $this->getInjectableFactory()->createWith(AssignmentProcessor::class, [
            'emailSender' => $emailSender,
            'log' => $log,
        ]);
    }

    private function enableAssignmentNotifications(User $user): void
    {
        $em = $this->getEntityManager();
        $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $this->assertNotNull($prefs);

        $prefs->set('receiveAssignmentEmailNotifications', true);
        $em->saveEntity($prefs);
    }

    public function testBlocksInactiveAndNoReadAccessUsers(): void
    {
        $em = $this->getEntityManager();

        $assigner = $this->createUser([
            'userName' => 'assigner',
            'lastName' => 'Assigner',
            'emailAddress' => 'assigner@example.com',
        ]);

        $inactiveUser = $this->createUser(
            [
                'userName' => 'inactive_assignee',
                'lastName' => 'Inactive',
                'emailAddress' => 'inactive_assignee@example.com',
                'isActive' => false,
            ],
            [
                Role::FIELD_DATA => [
                    Task::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                ],
            ],
        );

        $noReadUser = $this->createUser(
            [
                'userName' => 'noread_assignee',
                'lastName' => 'NoRead',
                'emailAddress' => 'noread_assignee@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    Task::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        );

        $this->enableAssignmentNotifications($inactiveUser);
        $this->enableAssignmentNotifications($noReadUser);

        $taskInactive = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Task For Inactive',
            'assignedUserId' => $inactiveUser->getId(),
        ]);

        $taskNoRead = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Task For NoRead',
            'assignedUserId' => $noReadUser->getId(),
        ]);

        $this->authenticate(null);

        $sentEmails = [];
        $processor = $this->createProcessorWithCapture($sentEmails);

        $processor->process(
            AssignmentProcessorData::create()
                ->withUserId($inactiveUser->getId())
                ->withAssignerUserId($assigner->getId())
                ->withEntityType(Task::ENTITY_TYPE)
                ->withEntityId($taskInactive->getId())
        );

        $processor->process(
            AssignmentProcessorData::create()
                ->withUserId($noReadUser->getId())
                ->withAssignerUserId($assigner->getId())
                ->withEntityType(Task::ENTITY_TYPE)
                ->withEntityId($taskNoRead->getId())
        );

        $this->assertCount(0, $sentEmails);
    }

    public function testBlocksStaleAssignedUsersAndRedactsForbiddenFields(): void
    {
        $em = $this->getEntityManager();

        $assigner = $this->createUser([
            'userName' => 'assigner2',
            'lastName' => 'Assigner',
            'emailAddress' => 'assigner2@example.com',
        ]);

        $userA = $this->createUser(
            [
                'userName' => 'assignee_a',
                'lastName' => 'UserA',
                'emailAddress' => 'assignee_a@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    Meeting::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                    Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
                    Email::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                ],
                'fieldData' => [
                    Meeting::ENTITY_TYPE => [
                        Field::NAME => [Table::ACTION_READ => Table::LEVEL_NO],
                    ],
                ],
            ],
        );

        $userB = $this->createUser(
            [
                'userName' => 'assignee_b',
                'lastName' => 'UserB',
                'emailAddress' => 'assignee_b@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    Meeting::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                    Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                ],
            ],
        );

        $this->enableAssignmentNotifications($userA);
        $this->enableAssignmentNotifications($userB);

        $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Top Secret Account',
        ]);

        // Meeting's built-in assignment/en_US/Meeting/body.tpl renders `{{#if parentName}}<p>Parent: {{parentName}}</p>{{/if}}`.
        $meetingForA = $em->createEntity(Meeting::ENTITY_TYPE, [
            Field::NAME => 'Confidential Meeting Name',
            'assignedUserId' => $userA->getId(),
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $secretAccount->getId(),
            'dateStart' => '2026-12-10 10:00:00',
            'dateEnd' => '2026-12-10 11:00:00',
        ]);

        $meetingForB = $em->createEntity(Meeting::ENTITY_TYPE, [
            Field::NAME => 'Visible Meeting Name',
            'assignedUserId' => $userB->getId(),
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $secretAccount->getId(),
            'dateStart' => '2026-12-10 10:00:00',
            'dateEnd' => '2026-12-10 11:00:00',
        ]);

        // Email uses assignedUsers link-multiple; assign only to userB, notify userA -> stale, must be blocked.
        $emailRecord = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Shared Email',
            'status' => Email::STATUS_ARCHIVED,
            'assignedUsersIds' => [$userB->getId()],
        ]);

        $this->authenticate(null);

        $sentEmails = [];
        $processor = $this->createProcessorWithCapture($sentEmails);

        // Stale assignedUsers link-multiple check -> blocked.
        $processor->process(
            AssignmentProcessorData::create()
                ->withUserId($userA->getId())
                ->withAssignerUserId($assigner->getId())
                ->withEntityType(Email::ENTITY_TYPE)
                ->withEntityId($emailRecord->getId())
        );

        $this->assertCount(0, $sentEmails);

        // Legitimate Meeting assignment for userA: Meeting.name and Account parent are forbidden -> both redacted.
        $processor->process(
            AssignmentProcessorData::create()
                ->withUserId($userA->getId())
                ->withAssignerUserId($assigner->getId())
                ->withEntityType(Meeting::ENTITY_TYPE)
                ->withEntityId($meetingForA->getId())
        );

        // Positive control for userB: authorized user receives rendered Meeting.name and Parent: Top Secret Account.
        $processor->process(
            AssignmentProcessorData::create()
                ->withUserId($userB->getId())
                ->withAssignerUserId($assigner->getId())
                ->withEntityType(Meeting::ENTITY_TYPE)
                ->withEntityId($meetingForB->getId())
        );

        $this->assertCount(2, $sentEmails);

        $this->assertSame('assignee_a@example.com', $sentEmails[0]->get('to'));
        $this->assertStringNotContainsString('Confidential Meeting Name', (string) $sentEmails[0]->getSubject());
        $this->assertStringNotContainsString('Confidential Meeting Name', (string) $sentEmails[0]->getBody());
        $this->assertStringNotContainsString('Top Secret Account', (string) $sentEmails[0]->getBody());

        $this->assertSame('assignee_b@example.com', $sentEmails[1]->get('to'));
        $this->assertStringContainsString('Visible Meeting Name', (string) $sentEmails[1]->getBody());
        $this->assertStringContainsString('Parent: Top Secret Account', (string) $sentEmails[1]->getBody());
    }

    public function testAllowsDirectAssignedUserIdOnEmailWhenAssignedUsersHasOtherUser(): void
    {
        $em = $this->getEntityManager();

        $assigner = $this->createUser([
            'userName' => 'email_assigner',
            'lastName' => 'Assigner',
            'emailAddress' => 'email_assigner@example.com',
        ]);

        $userA = $this->createUser(
            [
                'userName' => 'email_direct_assignee',
                'lastName' => 'DirectAssignee',
                'emailAddress' => 'email_direct_assignee@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    Email::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                ],
            ],
        );

        $userB = $this->createUser(
            [
                'userName' => 'email_multi_participant',
                'lastName' => 'Participant',
                'emailAddress' => 'email_multi_participant@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    Email::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                ],
            ],
        );

        $userC = $this->createUser(
            [
                'userName' => 'email_stale_user',
                'lastName' => 'StaleUser',
                'emailAddress' => 'email_stale_user@example.com',
            ],
            [
                Role::FIELD_DATA => [
                    Email::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                ],
            ],
        );

        $this->enableAssignmentNotifications($userA);
        $this->enableAssignmentNotifications($userB);
        $this->enableAssignmentNotifications($userC);

        // Email has BOTH assignedUsers (auto-populated from internal from/to addresses, here userB)
        // AND direct assignedUserId (userA). userA MUST receive the assignment notification; stale userC MUST be blocked.
        $emailRecord = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Customer Escalation Email',
            'status' => Email::STATUS_ARCHIVED,
            'assignedUserId' => $userA->getId(),
            'assignedUsersIds' => [$userB->getId()],
        ]);

        $reloaded = $em->getEntityById(Email::ENTITY_TYPE, $emailRecord->getId());
        $this->assertNotNull($reloaded);
        $this->assertSame($userA->getId(), $reloaded->get('assignedUserId'));
        $this->assertSame([$userB->getId()], $reloaded->getLinkMultipleIdList(Field::ASSIGNED_USERS));

        $this->authenticate(null);

        $sentEmails = [];
        $processor = $this->createProcessorWithCapture($sentEmails);

        $processor->process(
            AssignmentProcessorData::create()
                ->withUserId($userA->getId())
                ->withAssignerUserId($assigner->getId())
                ->withEntityType(Email::ENTITY_TYPE)
                ->withEntityId($emailRecord->getId())
        );

        $processor->process(
            AssignmentProcessorData::create()
                ->withUserId($userC->getId())
                ->withAssignerUserId($assigner->getId())
                ->withEntityType(Email::ENTITY_TYPE)
                ->withEntityId($emailRecord->getId())
        );

        $this->assertCount(1, $sentEmails);
        $this->assertSame('email_direct_assignee@example.com', $sentEmails[0]->get('to'));
        $this->assertStringContainsString('Customer Escalation Email', (string) $sentEmails[0]->getBody());
    }
}
