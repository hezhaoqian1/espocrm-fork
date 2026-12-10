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
}
