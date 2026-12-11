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

namespace tests\integration\Espo\Tools\Notification;

use Espo\Core\Acl\Table;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SearchParams;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Task;
use Espo\Tools\Notification\RecordService;
use tests\integration\Core\BaseTestCase;

class RecordServiceTest extends BaseTestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testGet(): void
    {
        $this->createUser('tester');
        $this->authenticate('tester');

        $service = $this->getInjectableFactory()->create(RecordService::class);

        $user = $this->getContainer()->getByClass(User::class);

        $service->get($user, SearchParams::create());

        $this->assertTrue(true);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSystemActorAttributionPreservedAndRelatedTaskNameScrubbedForRegularUser(): void
    {
        $em = $this->getEntityManager();

        $regularUser = $this->createUser('regular_notif_user', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        // Disable notificationGrouping (default true in Preferences.json) so individual Note notifications are returned directly.
        $prefs = $em->getEntityById(\Espo\Entities\Preferences::ENTITY_TYPE, $regularUser->getId());
        if ($prefs) {
            $prefs->set('notificationGrouping', false);
            $em->saveEntity($prefs);
        }

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Shared Client Account',
        ]);

        $otherUser = $this->createUser('other_task_owner', []);

        $secretTask = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Secret Admin Only Task',
            'assignedUserId' => $otherUser->getId(),
        ]);

        $systemUserId = (string) ($this->getConfig()->get('systemUserId') ?: 'system');

        $systemPostNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'post' => 'Automated workflow update',
        ], [SaveOption::CREATED_BY_ID => $systemUserId, SaveOption::SILENT => true]);

        $deletedTask = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Soft-Deleted Secret Task',
            'assignedUserId' => $otherUser->getId(),
        ]);
        $em->removeEntity($deletedTask);

        $deletedRelatedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'relatedType' => Task::ENTITY_TYPE,
            'relatedId' => $deletedTask->getId(),
            'data' => (object) ['action' => 'created'],
        ], [SaveOption::CREATED_BY_ID => $systemUserId, SaveOption::SILENT => true]);

        $liveUnreadableRelatedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'relatedType' => Task::ENTITY_TYPE,
            'relatedId' => $secretTask->getId(),
            'data' => (object) ['action' => 'created'],
        ], [SaveOption::CREATED_BY_ID => $systemUserId, SaveOption::SILENT => true]);

        $assignNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_ASSIGN,
            'userId' => $regularUser->getId(),
            'relatedType' => Account::ENTITY_TYPE,
            'relatedId' => $account->getId(),
            'data' => (object) [
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => $account->getId(),
                'entityName' => 'Shared Client Account',
                'userId' => $systemUserId,
                'userName' => 'System',
            ],
        ], [SaveOption::CREATED_BY_ID => $systemUserId, SaveOption::SILENT => true]);

        $systemPostNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $regularUser->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $systemPostNote->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $account->getId(),
            'data' => (object) ['noteId' => $systemPostNote->getId()],
        ], [SaveOption::CREATED_BY_ID => $systemUserId, SaveOption::SILENT => true]);

        $deletedRelatedNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $regularUser->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $deletedRelatedNote->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $account->getId(),
            'data' => (object) ['noteId' => $deletedRelatedNote->getId()],
        ], [SaveOption::CREATED_BY_ID => $systemUserId, SaveOption::SILENT => true]);

        $liveUnreadableRelatedNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $regularUser->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $liveUnreadableRelatedNote->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $account->getId(),
            'data' => (object) ['noteId' => $liveUnreadableRelatedNote->getId()],
        ], [SaveOption::CREATED_BY_ID => $systemUserId, SaveOption::SILENT => true]);

        $this->authenticate('regular_notif_user');

        $service = $this->getInjectableFactory()->create(RecordService::class);
        $currentUser = $this->getContainer()->getByClass(User::class);

        $collection = $service->get($currentUser, SearchParams::create()->withMaxSize(20))->getCollection();

        $byId = [];
        foreach ($collection as $item) {
            $byId[$item->getId()] = $item;
        }

        // 1. System-authored Assign notification preserves System actor attribution for regular non-admin user.
        $this->assertArrayHasKey($assignNotif->getId(), $byId);
        $gotAssign = $byId[$assignNotif->getId()];
        $this->assertSame($systemUserId, $gotAssign->get('createdById'));
        $this->assertSame($systemUserId, $gotAssign->getData()?->userId ?? null);
        $this->assertSame('System', $gotAssign->getData()?->userName ?? null);

        // 2. System-authored Post note notification preserves System actor attribution in noteData.
        $this->assertArrayHasKey($systemPostNotif->getId(), $byId);
        $gotPostData = $byId[$systemPostNotif->getId()]->get('noteData');
        $this->assertInstanceOf(\stdClass::class, $gotPostData);
        $this->assertSame($systemUserId, $gotPostData->createdById ?? null);

        // 3. Soft-deleted unreadable related Task: NoteAccessChecker allows missing related record,
        //    so RecordService::loadNoteFields() MUST scrub relatedName (Task READ=own < LEVEL_ALL).
        $this->assertArrayHasKey($deletedRelatedNotif->getId(), $byId);
        $gotDeletedData = $byId[$deletedRelatedNotif->getId()]->get('noteData');
        $this->assertInstanceOf(\stdClass::class, $gotDeletedData);
        $this->assertSame($systemUserId, $gotDeletedData->createdById ?? null);
        $this->assertObjectNotHasProperty(
            'relatedName',
            $gotDeletedData,
            'Unreadable soft-deleted related Task name must be cleared in noteData for regular user.'
        );

        // 4. Live unreadable related Task: Note\AccessChecker denies entire notification.
        $this->assertArrayNotHasKey($liveUnreadableRelatedNotif->getId(), $byId);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWave166GroupedPaginationOffsetTypeEntityRemovedAndUnreadCountAcl(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity('Team', ['name' => 'Wave166 Team A']);
        $teamB = $em->createEntity('Team', ['name' => 'Wave166 Team B']);

        $viewer = $this->createUser(
            [
                'userName' => 'wave166_notif_viewer',
                'teamsIds' => [$teamA->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    Account::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                        Table::ACTION_STREAM => Table::LEVEL_TEAM,
                    ],
                    Task::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                        Table::ACTION_STREAM => Table::LEVEL_TEAM,
                    ],
                    \Espo\Entities\Email::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_OWN,
                    ],
                ],
            ]
        );

        $otherUser = $this->createUser(
            [
                'userName' => 'wave166_notif_other',
                'teamsIds' => [$teamB->getId()],
            ],
            []
        );

        // Enable notificationGrouping = true for viewer!
        $prefs = $em->getEntityById(\Espo\Entities\Preferences::ENTITY_TYPE, $viewer->getId());
        if ($prefs) {
            $prefs->set('notificationGrouping', true);
            $em->saveEntity($prefs);
        }

        // Create 3 readable Accounts (2 with Note groups -> 2 Record groups) + 1 readable Email + 1 unreadable Email + 1 Rest assign notification = 4 visible grouped items total!
        $acc1 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'W166 Acc 1', 'teamsIds' => [$teamA->getId()]]);
        $acc2 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'W166 Acc 2', 'teamsIds' => [$teamA->getId()]]);
        $accSecret = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'W166 Secret Acc', 'teamsIds' => [$teamB->getId()]]);

        $note1 = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc1->getId(),
            'post' => 'Group 1 note',
        ], [SaveOption::SILENT => true]);
        $note2 = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc2->getId(),
            'post' => 'Group 2 note',
        ], [SaveOption::SILENT => true]);

        $ownEmail = $em->createEntity(\Espo\Entities\Email::ENTITY_TYPE, [
            'name' => 'W166 Own Email',
            'assignedUserId' => $viewer->getId(),
        ], [SaveOption::SILENT => true]);
        $secretEmail = $em->createEntity(\Espo\Entities\Email::ENTITY_TYPE, [
            'name' => 'W166 Secret Email',
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::SILENT => true]);

        $deletedSecretTask = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'W166 Deleted Secret Task',
            'teamsIds' => [$teamB->getId()],
        ], [SaveOption::SILENT => true]);
        $em->removeEntity($deletedSecretTask);

        // 1. Readable Record group 1 (acc1)
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $viewer->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $note1->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $acc1->getId(),
            'data' => (object) ['noteId' => $note1->getId()],
        ], [SaveOption::SILENT => true]);

        // 2. Readable Record group 2 (acc2)
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $viewer->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $note2->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $acc2->getId(),
            'data' => (object) ['noteId' => $note2->getId()],
        ], [SaveOption::SILENT => true]);

        // 3. Readable EmailReceived group (1 own email) + 1 unreadable EmailReceived (must NOT inflate groupedUnreadCount!)
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'userId' => $viewer->getId(),
            'relatedType' => \Espo\Entities\Email::ENTITY_TYPE,
            'relatedId' => $ownEmail->getId(),
            'data' => (object) ['emailId' => $ownEmail->getId()],
        ], [SaveOption::SILENT => true]);
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'userId' => $viewer->getId(),
            'relatedType' => \Espo\Entities\Email::ENTITY_TYPE,
            'relatedId' => $secretEmail->getId(),
            'data' => (object) ['emailId' => $secretEmail->getId()],
        ], [SaveOption::SILENT => true]);

        // 4. Readable Rest Assign notification (acc1)
        $assignReadable = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_ASSIGN,
            'userId' => $viewer->getId(),
            'relatedType' => Account::ENTITY_TYPE,
            'relatedId' => $acc1->getId(),
            'data' => (object) ['entityType' => Account::ENTITY_TYPE, 'entityId' => $acc1->getId(), 'entityName' => 'W166 Acc 1'],
        ], [SaveOption::SILENT => true]);

        // 5. Unreadable TYPE_ENTITY_REMOVED notifications (revoked live parent + soft-deleted unreadable task) -> MUST NOT appear or count!
        $remSecretParent = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_ENTITY_REMOVED,
            'userId' => $viewer->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $accSecret->getId(),
            'relatedType' => Account::ENTITY_TYPE,
            'relatedId' => $acc1->getId(),
            'data' => (object) ['entityType' => Account::ENTITY_TYPE, 'entityId' => $acc1->getId()],
        ], [SaveOption::SILENT => true]);
        $remSecretTask = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_ENTITY_REMOVED,
            'userId' => $viewer->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $acc1->getId(),
            'relatedType' => Task::ENTITY_TYPE,
            'relatedId' => $deletedSecretTask->getId(),
            'data' => (object) ['entityType' => Task::ENTITY_TYPE, 'entityId' => $deletedSecretTask->getId()],
        ], [SaveOption::SILENT => true]);

        // Audit #4: Still authenticated as ADMIN -> calling getNotReadCount($viewer) MUST resolve $viewer's ACL (4, not 6)!
        $adminService = $this->getInjectableFactory()->create(RecordService::class);
        $fetchedViewer = $em->getEntityById(User::ENTITY_TYPE, $viewer->getId());
        $this->assertInstanceOf(User::class, $fetchedViewer);
        $this->assertSame(
            4,
            $adminService->getNotReadCount($fetchedViewer),
            'Audit #4/#5/#6: Admin calling getNotReadCount($viewer) must enforce $viewer ACL (4 readable grouped items, excluding 2 forbidden TYPE_ENTITY_REMOVED).'
        );

        // Now authenticate as $viewer and verify grouped pagination Page 1 (offset=0, maxSize=2) + Page 2 (offset=2, maxSize=2)!
        $this->authenticate('wave166_notif_viewer');
        $viewerService = $this->getInjectableFactory()->create(RecordService::class);
        $currentViewer = $this->getContainer()->getByClass(User::class);

        $this->assertSame(4, $viewerService->getNotReadCount($currentViewer));

        // Fetch Page 1 (2 items) and Page 2 (offset=2, 2 items) -> previously double-OFFSET dropped Page 2 completely!
        $page1 = $viewerService->get($currentViewer, SearchParams::fromRaw(['offset' => 0, 'maxSize' => 2]));
        $page2 = $viewerService->get($currentViewer, SearchParams::fromRaw(['offset' => 2, 'maxSize' => 2]));

        $allItems = array_merge([...$page1->getCollection()], [...$page2->getCollection()]);
        $allIds = array_map(static fn (Notification $n): string => $n->getId(), $allItems);

        $this->assertCount(2, [...$page1->getCollection()], 'Audit #3: Grouped page 1 must return 2 items.');
        $this->assertCount(2, [...$page2->getCollection()], 'Audit #3: Grouped page 2 (offset=2) must NOT be silently dropped by double-applied OFFSET.');
        $this->assertContains($assignReadable->getId(), $allIds);
        $this->assertNotContains($remSecretParent->getId(), $allIds, 'Audit #5: TYPE_ENTITY_REMOVED with unreadable live relatedParent must be excluded.');
        $this->assertNotContains($remSecretTask->getId(), $allIds, 'Audit #5: TYPE_ENTITY_REMOVED with soft-deleted unreadable related Task must be excluded.');

        // Verify EmailReceived group has groupedUnreadCount === 1 (unreadable secretEmail excluded from SQL group!).
        $emailGroup = null;
        foreach ($allItems as $item) {
            if ($item->getGroupType() === Notification::GROUP_TYPE_EMAIL_RECEIVED) {
                $emailGroup = $item;
            }
        }
        $this->assertNotNull($emailGroup, 'Readable EmailReceived group must be returned across grouped pages.');
        $this->assertSame(1, (int) $emailGroup->get('groupedUnreadCount'), 'Audit #6: Unreadable EmailReceived notification must be excluded from Email group count.');
    }
}
