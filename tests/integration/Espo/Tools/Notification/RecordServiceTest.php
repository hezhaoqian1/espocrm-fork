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

        $ownDeletedTask = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Soft-Deleted Own Task',
            'assignedUserId' => $regularUser->getId(),
        ]);
        $em->removeEntity($ownDeletedTask);

        $deletedRelatedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'relatedType' => Task::ENTITY_TYPE,
            'relatedId' => $deletedTask->getId(),
            'data' => (object) ['action' => 'created'],
        ], [SaveOption::CREATED_BY_ID => $systemUserId, SaveOption::SILENT => true]);

        $ownDeletedRelatedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'relatedType' => Task::ENTITY_TYPE,
            'relatedId' => $ownDeletedTask->getId(),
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

        $ownDeletedRelatedNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $regularUser->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $ownDeletedRelatedNote->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $account->getId(),
            'data' => (object) ['noteId' => $ownDeletedRelatedNote->getId()],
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

        // 3a. Soft-deleted unreadable related Task: Note\AccessChecker enforces withDeleted() ACL and denies entire notification.
        $this->assertArrayNotHasKey(
            $deletedRelatedNotif->getId(),
            $byId,
            'Unreadable soft-deleted related Task notification must be denied by Note\AccessChecker.'
        );

        // 3b. Soft-deleted OWN related Task: Note\AccessChecker allows via withDeleted() ownership,
        //     and RecordService::loadNoteFields() scrubs relatedName when Task READ=own < LEVEL_ALL.
        $this->assertArrayHasKey($ownDeletedRelatedNotif->getId(), $byId);
        $gotOwnDeletedData = $byId[$ownDeletedRelatedNotif->getId()]->get('noteData');
        $this->assertInstanceOf(\stdClass::class, $gotOwnDeletedData);
        $this->assertSame($systemUserId, $gotOwnDeletedData->createdById ?? null);
        $this->assertObjectNotHasProperty(
            'relatedName',
            $gotOwnDeletedData,
            'Soft-deleted own related Task name must still be scrubbed when Task READ=own < LEVEL_ALL.'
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

    public function testWave167GroupedNoteStreamAclEmailParentAclEntityRemovedAndBeforeNumberValidation(): void
    {
        $em = $this->getEntityManager();
        $otherUser = $this->createUser('wave167_other');

        // Viewer has:
        // - Account: READ=all, STREAM=own (can read otherUser's Account, CANNOT stream it!)
        // - Lead: READ=all, STREAM=no (can read Lead, CANNOT stream any Lead!)
        // - Case: READ=own, STREAM=own
        // - Email: READ=own
        // - Team: READ=no (non-object RDB entity!)
        $viewer = $this->createUser('wave167_viewer', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                \Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
                \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                \Espo\Entities\Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                \Espo\Entities\Team::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
            ],
        ]);

        $prefs = $em->getEntityById(\Espo\Entities\Preferences::ENTITY_TYPE, $viewer->getId());
        if ($prefs) {
            $prefs->set('notificationGrouping', true);
            $em->saveEntity($prefs);
        }

        // 1. Account owned by viewer (streamable) vs Account owned by otherUser (READ=all, STREAM=own -> NOT streamable!)
        $ownAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'W167 Own Acc',
            'assignedUserId' => $viewer->getId(),
        ]);
        $otherAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'W167 Other Acc',
            'assignedUserId' => $otherUser->getId(),
        ]);
        $lead = $em->createEntity(\Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE, [
            'lastName' => 'W167 NoStream Lead',
            'assignedUserId' => $viewer->getId(),
        ]);

        $noteOwnAcc = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $ownAcc->getId(),
            'post' => 'Streamable own account post',
        ], [SaveOption::SILENT => true]);
        $noteOtherAcc = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $otherAcc->getId(),
            'post' => 'Non-streamable other account post',
        ], [SaveOption::SILENT => true]);
        $noteNoStreamLead = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => \Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE,
            'parentId' => $lead->getId(),
            'post' => 'No-stream lead post',
        ], [SaveOption::SILENT => true]);

        // Notification on streamable own Account -> MUST appear (1)
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $viewer->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $noteOwnAcc->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $ownAcc->getId(),
            'data' => (object) ['noteId' => $noteOwnAcc->getId()],
        ], [SaveOption::SILENT => true]);

        // Defect #1: Notification on READ-ok / STREAM-denied other Account -> MUST be excluded!
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $viewer->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $noteOtherAcc->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $otherAcc->getId(),
            'data' => (object) ['noteId' => $noteOtherAcc->getId()],
        ], [SaveOption::SILENT => true]);

        // Defect #1: Notification on READ=all / STREAM=no Lead -> MUST be excluded!
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $viewer->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $noteNoStreamLead->getId(),
            'relatedParentType' => \Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE,
            'relatedParentId' => $lead->getId(),
            'data' => (object) ['noteId' => $noteNoStreamLead->getId()],
        ], [SaveOption::SILENT => true]);

        // 2. Defect #2 & #3: EmailReceived with readable ownEmail, unreadable Case relatedParent, divergent data->emailId, and missing IDs
        $ownEmail = $em->createEntity(\Espo\Entities\Email::ENTITY_TYPE, [
            'name' => 'W167 Own Email',
            'assignedUserId' => $viewer->getId(),
        ], [SaveOption::SILENT => true]);
        $secretEmail = $em->createEntity(\Espo\Entities\Email::ENTITY_TYPE, [
            'name' => 'W167 Secret Email',
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::SILENT => true]);
        $ownCase = $em->createEntity(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, [
            'name' => 'W167 Own Case',
            'assignedUserId' => $viewer->getId(),
        ], [SaveOption::SILENT => true]);
        $secretCase = $em->createEntity(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, [
            'name' => 'W167 Secret Case',
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::SILENT => true]);

        // Readable EmailReceived on own Case -> MUST appear (groupedUnreadCount = 1) (2)
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'userId' => $viewer->getId(),
            'relatedType' => \Espo\Entities\Email::ENTITY_TYPE,
            'relatedId' => $ownEmail->getId(),
            'relatedParentType' => \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE,
            'relatedParentId' => $ownCase->getId(),
            'data' => (object) ['emailId' => $ownEmail->getId()],
        ], [SaveOption::SILENT => true]);

        // Defect #2: Readable ownEmail but unreadable secretCase relatedParent -> MUST NOT appear or inflate email group!
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'userId' => $viewer->getId(),
            'relatedType' => \Espo\Entities\Email::ENTITY_TYPE,
            'relatedId' => $ownEmail->getId(),
            'relatedParentType' => \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE,
            'relatedParentId' => $secretCase->getId(),
            'data' => (object) ['emailId' => $ownEmail->getId()],
        ], [SaveOption::SILENT => true]);

        // Defect #2 (divergent data->emailId): relatedId=ownEmail, data->emailId=secretEmail -> MUST route to Rest and be dropped!
        $divergentNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'userId' => $viewer->getId(),
            'relatedType' => \Espo\Entities\Email::ENTITY_TYPE,
            'relatedId' => $ownEmail->getId(),
            'data' => (object) ['emailId' => $secretEmail->getId()],
        ], [SaveOption::SILENT => true]);

        // Defect #3: EmailReceived with missing relatedId AND missing data->emailId under Email READ=own -> MUST be dropped!
        $emptyEmailNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'userId' => $viewer->getId(),
            'relatedType' => \Espo\Entities\Email::ENTITY_TYPE,
            'relatedId' => null,
            'data' => (object) ['emailName' => 'No ID Leak'],
        ], [SaveOption::SILENT => true]);

        // 3. Defect #6: TYPE_ENTITY_REMOVED whose own Case relatedParent is soft-deleted -> MUST be preserved! (3)
        $deletedOwnCase = $em->createEntity(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, [
            'name' => 'W167 Own Soft-Deleted Case',
            'assignedUserId' => $viewer->getId(),
        ], [SaveOption::SILENT => true]);
        $em->removeEntity($deletedOwnCase);

        $remOwnParent = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_ENTITY_REMOVED,
            'userId' => $viewer->getId(),
            'relatedParentType' => \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE,
            'relatedParentId' => $deletedOwnCase->getId(),
            'relatedType' => \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE,
            'relatedId' => $deletedOwnCase->getId(),
            'data' => (object) ['entityType' => \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, 'entityId' => $deletedOwnCase->getId()],
        ], [SaveOption::SILENT => true]);

        $this->authenticate('wave167_viewer');
        $service = $this->getInjectableFactory()->create(RecordService::class);
        $currentViewer = $this->getContainer()->getByClass(User::class);

        // Defect #7: Invalid non-digit beforeNumber MUST throw BadRequest!
        $threwBadBefore = false;
        try {
            $service->get($currentViewer, SearchParams::fromRaw(['maxSize' => 10]), beforeNumber: 'abc');
        } catch (\Espo\Core\Exceptions\BadRequest) {
            $threwBadBefore = true;
        }
        $this->assertTrue($threwBadBefore, 'Defect #7: Non-digit beforeNumber must throw BadRequest.');

        // Exactly 3 visible items: (1) ownAcc RecordGroup, (2) EmailReceived group (count=1), (3) remOwnParent!
        $this->assertSame(
            3,
            $service->getNotReadCount($currentViewer),
            'Wave 167: Grouped unread count must equal 3 (ownAcc RecordGroup + 1 valid EmailReceived + own soft-deleted TYPE_ENTITY_REMOVED).'
        );

        $res = $service->get($currentViewer, SearchParams::fromRaw(['maxSize' => 20]));
        $items = [...$res->getCollection()];
        $ids = array_map(static fn (Notification $n): string => $n->getId(), $items);

        $this->assertCount(3, $items, 'Wave 167: Grouped get() must return exactly 3 items matching getNotReadCount().');
        $this->assertContains('Record_Account_' . $ownAcc->getId(), $ids, 'Own streamable Account group must appear.');
        $this->assertNotContains('Record_Account_' . $otherAcc->getId(), $ids, 'Defect #1: Other Account with READ=all/STREAM=own must NOT appear.');
        $this->assertNotContains('Record_Lead_' . $lead->getId(), $ids, 'Defect #1: Lead with STREAM=no must NOT appear.');
        $this->assertNotContains($divergentNotif->getId(), $ids, 'Defect #2: Divergent data->emailId notification must be routed to Rest and dropped.');
        $this->assertNotContains($emptyEmailNotif->getId(), $ids, 'Defect #3: Missing-ID EmailReceived must be dropped under Email READ=own.');
        $this->assertContains($remOwnParent->getId(), $ids, 'Defect #6: Own soft-deleted Case TYPE_ENTITY_REMOVED must NOT be silently dropped.');

        $emailGroup = null;
        foreach ($items as $it) {
            if ($it->getGroupType() === Notification::GROUP_TYPE_EMAIL_RECEIVED) {
                $emailGroup = $it;
            }
        }
        $this->assertNotNull($emailGroup, 'Valid EmailReceived group must appear.');
        $this->assertSame(1, (int) $emailGroup->get('groupedUnreadCount'), 'Defect #2: EmailReceived with unreadable Case relatedParent must NOT inflate groupedUnreadCount.');
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWave170ExactBinaryReplaceEmailDataPartitionGroupAllParityAndBigIntCursor(): void
    {
        $em = $this->getEntityManager();
        $otherUser = $this->createUser('wave170_other');
        $viewer = $this->createUser('wave170_viewer', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                \Espo\Entities\Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $prefs = $em->getEntityById(\Espo\Entities\Preferences::ENTITY_TYPE, $viewer->getId());
        if ($prefs) {
            $prefs->set('notificationGrouping', true);
            $em->saveEntity($prefs);
        }

        // 1. Create readable Email with underscore ID ('w170_em_1'), readable Email2 ('w170_em_2'), and forbidden Emails ('w170XemX1', 'w170secret2')!
        $emOwnUnderscore = $em->getRDBRepositoryByClass(\Espo\Entities\Email::class)->getNew();
        $emOwnUnderscore->set([
            'id' => 'w170_em_1',
            'name' => 'W170 Underscore Own',
            'assignedUserId' => $viewer->getId(),
        ]);
        $em->saveEntity($emOwnUnderscore, [SaveOption::SILENT => true]);

        $emOwn2 = $em->getRDBRepositoryByClass(\Espo\Entities\Email::class)->getNew();
        $emOwn2->set([
            'id' => 'w170_em_2',
            'name' => 'W170 Second Own',
            'assignedUserId' => $viewer->getId(),
        ]);
        $em->saveEntity($emOwn2, [SaveOption::SILENT => true]);

        $emForbiddenWildcardMatch = $em->getRDBRepositoryByClass(\Espo\Entities\Email::class)->getNew();
        $emForbiddenWildcardMatch->set([
            'id' => 'w170XemX1',
            'name' => 'W170 Wildcard Secret',
            'assignedUserId' => $otherUser->getId(),
        ]);
        $em->saveEntity($emForbiddenWildcardMatch, [SaveOption::SILENT => true]);

        $emForbiddenNested = $em->getRDBRepositoryByClass(\Espo\Entities\Email::class)->getNew();
        $emForbiddenNested->set([
            'id' => 'w170secret2',
            'name' => 'W170 Nested Secret',
            'assignedUserId' => $otherUser->getId(),
        ]);
        $em->saveEntity($emForbiddenNested, [SaveOption::SILENT => true]);

        // Normal EmailReceived (stays in EmailGroup!)
        $normalEmailNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'userId' => $viewer->getId(),
            'relatedType' => \Espo\Entities\Email::ENTITY_TYPE,
            'relatedId' => $emOwnUnderscore->getId(),
            'data' => (object) ['emailId' => $emOwnUnderscore->getId(), 'emailName' => 'Normal Subject'],
        ], [SaveOption::SILENT => true]);

        // Defect 5 (LIKE wildcard '_' attack): relatedId = 'w170_em_1', data->emailId = 'w170XemX1' (forbidden!) -> MUST route to Rest & be DROPPED!
        $wildcardBypassNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'userId' => $viewer->getId(),
            'relatedType' => \Espo\Entities\Email::ENTITY_TYPE,
            'relatedId' => $emOwnUnderscore->getId(),
            'data' => (object) ['emailId' => $emForbiddenWildcardMatch->getId()],
        ], [SaveOption::SILENT => true]);

        // Defect 5 (nested JSON key attack): relatedId = 'w170_em_1', data has {"meta":{"emailId":"w170_em_1"},"emailId":"w170secret2"} -> MUST route to Rest & be DROPPED!
        $nestedBypassNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'userId' => $viewer->getId(),
            'relatedType' => \Espo\Entities\Email::ENTITY_TYPE,
            'relatedId' => $emOwnUnderscore->getId(),
            'data' => (object) [
                'meta' => (object) ['emailId' => $emOwnUnderscore->getId()],
                'emailId' => $emForbiddenNested->getId(),
            ],
        ], [SaveOption::SILENT => true]);

        // QA #167 M3: Divergent BOTH-readable EmailReceived (relatedId = emOwnUnderscore, data->emailId = emOwn2) -> routes to Rest, MUST stay visible & UNTOUCHED by GroupAllService::markRead('EmailReceived_')!
        $divergentReadableNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'userId' => $viewer->getId(),
            'relatedType' => \Espo\Entities\Email::ENTITY_TYPE,
            'relatedId' => $emOwnUnderscore->getId(),
            'data' => (object) ['emailId' => $emOwn2->getId()],
        ], [SaveOption::SILENT => true]);

        // QA #167 HIGH-3 (iii): Email note on own Account whose relatedId=emOwnUnderscore but Note.data->emailId=emForbiddenNested -> MUST NOT appear in NoteGroup or Rest!
        $ownAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'W170 Own Acc',
            'assignedUserId' => $viewer->getId(),
        ], [SaveOption::SILENT => true]);
        $otherAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'W170 Other Acc',
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::SILENT => true]);

        $divergentEmailNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $ownAcc->getId(),
            'relatedType' => \Espo\Entities\Email::ENTITY_TYPE,
            'relatedId' => $emOwnUnderscore->getId(),
            'data' => (object) ['emailId' => $emForbiddenNested->getId()],
        ], [SaveOption::SILENT => true]);
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $viewer->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $divergentEmailNote->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $ownAcc->getId(),
            'data' => (object) ['noteId' => $divergentEmailNote->getId()],
        ], [SaveOption::SILENT => true]);

        // Defect 6a: Own-account Post note + Other-account Post note (for 7-arg BC ctor without setInjectableFactory)
        $ownPostNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $ownAcc->getId(),
            'post' => 'W170 Own Post',
        ], [SaveOption::SILENT => true]);
        $ownPostNotif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $viewer->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $ownPostNote->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $ownAcc->getId(),
            'data' => (object) ['noteId' => $ownPostNote->getId()],
        ], [SaveOption::SILENT => true]);
        $otherPostNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $otherAcc->getId(),
            'post' => 'W170 Other Post',
        ], [SaveOption::SILENT => true]);
        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $viewer->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $otherPostNote->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $otherAcc->getId(),
            'data' => (object) ['noteId' => $otherPostNote->getId()],
        ], [SaveOption::SILENT => true]);

        $this->authenticate('wave170_viewer');
        $service = $this->getInjectableFactory()->create(RecordService::class);
        $groupAllService = $this->getInjectableFactory()->create(\Espo\Tools\Notification\GroupAllService::class);
        $currentViewer = $this->getContainer()->getByClass(User::class);

        // QA #167 LOW-1: 64-bit signed BIGINT overflow rejected, max accepted!
        $threwOverflow = false;
        try {
            $service->get($currentViewer, SearchParams::fromRaw(['maxSize' => 10]), beforeNumber: '9223372036854775808');
        } catch (\Espo\Core\Exceptions\BadRequest) {
            $threwOverflow = true;
        }
        $this->assertTrue($threwOverflow, 'QA #167 LOW-1: beforeNumber > 9223372036854775807 must throw BadRequest.');

        // Verify exact unread count before markRead: 1 EmailGroup + 1 divergentReadableNotif (Rest) + 1 ownAcc NoteGroup = 3!
        $this->assertSame(
            3,
            $service->getNotReadCount($currentViewer),
            'Wave 170: Wildcard/nested EmailReceived bypasses and divergent-emailId Note must NOT inflate unread count.'
        );

        // QA #167 M3: GroupAllService::markRead('EmailReceived_') must mark normalEmailNotif read while keeping Rest-routed divergentReadableNotif UNREAD!
        $groupAllService->markRead(Notification::GROUP_TYPE_EMAIL_RECEIVED . '_');

        $reloadedNormal = $em->getEntityById(Notification::ENTITY_TYPE, $normalEmailNotif->getId());
        $reloadedDivergent = $em->getEntityById(Notification::ENTITY_TYPE, $divergentReadableNotif->getId());
        $this->assertNotNull($reloadedNormal);
        $this->assertNotNull($reloadedDivergent);
        $this->assertTrue((bool) $reloadedNormal->get('read'), 'Normal EmailGroup notification must be marked read.');
        $this->assertFalse(
            (bool) $reloadedDivergent->get('read'),
            'QA #167 M3: Rest-routed divergent EmailReceived notification must NOT be marked read by GroupAllService::markRead(EmailReceived_).'
        );

        // Check grouped get() results (using max BIGINT cursor 9223372036854775807):
        $res = $service->get($currentViewer, SearchParams::fromRaw(['maxSize' => 20]), beforeNumber: '9223372036854775807');
        $items = [...$res->getCollection()];
        $ids = array_map(static fn (Notification $n): string => $n->getId(), $items);

        $this->assertContains($divergentReadableNotif->getId(), $ids, 'Divergent both-readable EmailReceived must appear in Rest.');
        $this->assertNotContains($wildcardBypassNotif->getId(), $ids, 'Defect 5: Wildcard bypass EmailReceived must be dropped.');
        $this->assertNotContains($nestedBypassNotif->getId(), $ids, 'Defect 5: Nested JSON key bypass EmailReceived must be dropped.');
        $this->assertContains('Record_Account_' . $ownAcc->getId(), $ids, 'Own Account Record group must appear.');
        $this->assertNotContains('Record_Account_' . $otherAcc->getId(), $ids, 'Other Account (STREAM=own) must not appear.');

        $emailGroup = null;
        $ownAccGroup = null;
        foreach ($items as $it) {
            if ($it->getGroupType() === Notification::GROUP_TYPE_EMAIL_RECEIVED) {
                $emailGroup = $it;
            }
            if ($it->getId() === 'Record_Account_' . $ownAcc->getId()) {
                $ownAccGroup = $it;
            }
        }
        $this->assertNotNull($emailGroup);
        $this->assertSame(0, (int) $emailGroup->get('groupedUnreadCount'), 'Wildcard/nested bypass rows must NOT inflate EmailGroup count.');
        $this->assertNotNull($ownAccGroup);
        $this->assertSame(1, (int) $ownAccGroup->get('groupedUnreadCount'), 'QA #167 HIGH-3 (iii): Divergent-emailId Note must NOT inflate RecordGroup unread count.');

        // Defect 6a: Pure 7-arg BC RecordService without setInjectableFactory() MUST still return $ownPostNotif via Rest (zero silent drop)!
        $container = $this->getContainer();
        $bcService = new RecordService(
            $em,
            $container->getByClass(\Espo\Core\Acl::class),
            $container->getByClass(\Espo\Core\Utils\Metadata::class),
            $this->getInjectableFactory()->create(\Espo\Tools\Stream\NoteAccessControl::class),
            $this->getInjectableFactory()->create(\Espo\Core\Select\SelectBuilderFactory::class),
            $container->getByClass(\Espo\Core\Utils\Config::class),
            $this->getInjectableFactory()->create(\Espo\Tools\User\PreferencesProvider::class),
        );
        $bcItems = [...$bcService->get($currentViewer, SearchParams::fromRaw(['maxSize' => 20]))->getCollection()];
        $bcIds = array_map(static fn (Notification $n): string => $n->getId(), $bcItems);
        $this->assertContains(
            $ownPostNotif->getId(),
            $bcIds,
            'Defect 6a: 7-arg BC RecordService without setInjectableFactory() must recover own-Account Note notification via Rest instead of silently dropping it.'
        );
    }

    public function testWave174OuterNotificationScrubsDataEmailIdPostNote(): void
    {
        $em = $this->getEntityManager();

        $viewer = $this->createUser('wave174_notif_viewer', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                \Espo\Entities\Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'fieldData' => [
                \Espo\Entities\Email::ENTITY_TYPE => [
                    'from' => ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_NO],
                    'attachments' => ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_NO],
                ],
            ],
        ]);

        $acc = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'W174 Notif Acc'], [SaveOption::SILENT => true]);
        $email = $em->createEntity(\Espo\Entities\Email::ENTITY_TYPE, [
            'name' => 'W174 Notif Email',
            'status' => \Espo\Entities\Email::STATUS_ARCHIVED,
            'from' => 'vip@w174-secret.test',
        ], [SaveOption::SILENT => true]);

        $note = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Post carrying data->emailId',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc->getId(),
            'data' => (object) [
                'emailId' => $email->getId(),
                'fromString' => 'vip@w174-secret.test',
            ],
            'isInternal' => false,
        ], [SaveOption::SILENT => true]);

        $em->createEntity(\Espo\Entities\Attachment::ENTITY_TYPE, [
            'name' => 'w174-secret.pdf',
            'type' => 'application/pdf',
            'role' => \Espo\Entities\Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $note->getId(),
        ], [SaveOption::SILENT => true]);

        $notif = $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $viewer->getId(),
            'read' => false,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $note->getId(),
            'relatedParentType' => Account::ENTITY_TYPE,
            'relatedParentId' => $acc->getId(),
            'data' => (object) [
                'noteId' => $note->getId(),
                'fromString' => 'vip@w174-secret.test',
            ],
        ], [SaveOption::SILENT => true]);

        $this->authenticate('wave174_notif_viewer');
        $service = $this->getInjectableFactory()->create(RecordService::class);
        $currentViewer = $this->getContainer()->getByClass(User::class);

        $res = $service->get($currentViewer, SearchParams::fromRaw(['maxSize' => 20]));
        $matched = null;
        $expectedIds = [$notif->getId(), 'Record_Account_' . $acc->getId()];
        foreach ($res->getCollection() as $item) {
            if (in_array($item->getId(), $expectedIds, true)) {
                $matched = $item;
                break;
            }
        }

        $this->assertNotNull($matched, 'Wave #174 positive control: readable Post notification wrapping readable Email must remain visible.');
        $outerData = $matched->getData();
        $this->assertFalse(
            $outerData !== null && property_exists($outerData, 'fromString'),
            'Wave #174 Defect 4b: Outer Notification wrapping data->emailId Post note must scrub fromString when Email.from=no.'
        );
        $noteData = $matched->get('noteData');
        $this->assertFalse(
            is_object($noteData) && property_exists($noteData, 'attachmentsIds'),
            'Wave #174 Defect 4b: Notification noteData must clear attachmentsIds on data->emailId Post note when Email.attachments=no.'
        );
    }
}
