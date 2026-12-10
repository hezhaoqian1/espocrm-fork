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

namespace tests\integration\Espo\Notification;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\LinkParent;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\Entity;
use Espo\Tools\Notification\GroupAllService;
use Espo\Tools\Notification\GroupService;
use Espo\Tools\Notification\RecordService;
use tests\integration\Core\BaseTestCase;

class NotificationAccessTest extends BaseTestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRevokedParentAccessHidesNotificationWithoutDeletingAndRestores(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'notif-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $user = $this->createUser([
            'userName' => 'notif-user',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $revokedAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Secret Revoked Account',
            'assignedUserId' => $user->getId(),
        ], [SaveOption::SILENT => true]);

        $legitAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Legit Account',
            'assignedUserId' => $user->getId(),
        ], [SaveOption::SILENT => true]);

        $revokedNote = $this->createNote($revokedAccount, 'Sensitive note', $admin->getId());
        $legitNote = $this->createNote($legitAccount, 'Normal note', $admin->getId());

        $actionId = 'act-group-revoked-test';

        $legitNotif = $this->createNoteNotification(
            userId: $user->getId(),
            note: $legitNote,
            parent: $legitAccount,
            actionId: $actionId,
        );

        $revokedNotif = $this->createNoteNotification(
            userId: $user->getId(),
            note: $revokedNote,
            parent: $revokedAccount,
            actionId: $actionId,
            isFeatured: true,
        );

        // Revoke access by reassigning revokedAccount to admin.
        $revokedAccount->set('assignedUserId', $admin->getId());
        $em->saveEntity($revokedAccount, [SaveOption::SILENT => true]);

        $this->authenticate('notif-user');

        $currentUser = $this->getContainer()->getByClass(User::class);
        $acl = $this->getContainer()->getByClass(Acl::class);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $groupAllService = $this->getInjectableFactory()->create(GroupAllService::class);
        $groupService = $this->getInjectableFactory()->create(GroupService::class);
        $entityRecordService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Notification::class);

        // 1. Direct GET /Notification/:id ACL check.
        $this->assertFalse($acl->checkEntityRead($revokedNotif));
        $this->assertTrue($acl->checkEntityRead($legitNotif));
        $this->assertThrowsForbidden(fn () => $entityRecordService->getEntity($revokedNotif->getId()));

        // 2. Unread count (flat) must NOT count the revoked notification.
        $this->setNotificationGrouping($user->getId(), false);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $this->assertSame(1, $recordService->getNotReadCount($currentUser));

        // 3. GroupService must NOT return revoked sibling in same actionId group.
        $groupSiblings = $this->extractIds($groupService->get($legitNotif));
        $this->assertNotContains($revokedNotif->getId(), $groupSiblings);
        $this->assertCount(0, $groupSiblings);

        // Calling GroupService on the revoked notification itself returns empty.
        $this->assertCount(0, $this->extractIds($groupService->get($revokedNotif)));

        // 4. GroupAllService must hide revoked parent group.
        $revokedGroupId = Notification::GROUP_TYPE_RECORD . '_' . Account::ENTITY_TYPE . '_' . $revokedAccount->getId();
        $this->assertCount(
            0,
            $this->extractIds($groupAllService->get(Notification::GROUP_TYPE_RECORD, $revokedGroupId, SearchParams::create()->withMaxSize(20)))
        );

        // 5. Grouped mode RecordService::get() and getNotReadCount().
        $this->setNotificationGrouping($user->getId(), true);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);

        $this->assertSame(1, $recordService->getNotReadCount($currentUser));

        $groupedList = $recordService->get($currentUser, SearchParams::create()->withMaxSize(20));
        $groupedIds = $this->extractIds($groupedList);
        $legitGroupId = Notification::GROUP_TYPE_RECORD . '_' . Account::ENTITY_TYPE . '_' . $legitAccount->getId();

        $this->assertContains($legitGroupId, $groupedIds);
        $this->assertNotContains($revokedGroupId, $groupedIds);

        // 6. Flat mode RecordService::get().
        $this->setNotificationGrouping($user->getId(), false);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);

        $flatList = $recordService->get($currentUser, SearchParams::create()->withMaxSize(20));
        $flatItems = iterator_to_array($flatList->getCollection());
        $flatIds = array_map(fn (Notification $n): string => $n->getId(), $flatItems);

        $this->assertContains($legitNotif->getId(), $flatIds);
        $this->assertNotContains($revokedNotif->getId(), $flatIds);

        // Grouped count for actionId must reflect only the 1 accessible item, NOT 2.
        foreach ($flatItems as $item) {
            if ($item->getId() === $legitNotif->getId()) {
                $this->assertSame(1, $item->get('groupedCount'));
            }
        }

        // 7. DB row for revokedNotif MUST NOT be deleted (and MUST stay unread).
        $stillInDb = $em->getRDBRepositoryByClass(Notification::class)->getById($revokedNotif->getId());
        $this->assertNotNull($stillInDb, 'Notification row must NOT be deleted on ACL deny.');
        $this->assertFalse($stillInDb->isRead());

        // 8. Restore access to revokedAccount: notification MUST reappear!
        $revokedAccount->set('assignedUserId', $user->getId());
        $em->saveEntity($revokedAccount, [SaveOption::SILENT => true]);

        $this->authenticate('notif-user');

        $currentUser = $this->getContainer()->getByClass(User::class);
        $acl = $this->getContainer()->getByClass(Acl::class);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $groupAllService = $this->getInjectableFactory()->create(GroupAllService::class);
        $groupService = $this->getInjectableFactory()->create(GroupService::class);

        $this->assertTrue($acl->checkEntityRead($revokedNotif));
        $this->assertSame(1, $recordService->getNotReadCount($currentUser));
        $this->assertContains($revokedNotif->getId(), $this->extractIds($groupService->get($legitNotif)));
        $this->assertContains(
            $revokedNotif->getId(),
            $this->extractIds($groupAllService->get(Notification::GROUP_TYPE_RECORD, $revokedGroupId, SearchParams::create()->withMaxSize(20)))
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalUserCannotSeeInternalNoteNotifications(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'portal-notif-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Notif Portal']);

        $portalUser = $this->createUser([
            'userName' => 'portal-notif-user',
            'portalsIds' => [$portal->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Support Case',
        ], [
            SaveOption::CREATED_BY_ID => $portalUser->getId(),
            SaveOption::SILENT => true,
        ]);

        $publicNote = $this->createNote($case, 'Public reply', $admin->getId(), isInternal: false);
        $internalNote = $this->createNote($case, 'Internal staff secret', $admin->getId(), isInternal: true);

        $publicNotif = $this->createNoteNotification($portalUser->getId(), $publicNote, $case, isFeatured: false);
        $internalNotif = $this->createNoteNotification($portalUser->getId(), $internalNote, $case, isFeatured: true);

        $this->auth(userName: 'portal-notif-user', portalId: $portal->getId());
        $app = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($app);

        $currentUser = $this->getContainer()->getByClass(User::class);
        $acl = $this->getContainer()->getByClass(Acl::class);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $groupAllService = $this->getInjectableFactory()->create(GroupAllService::class);
        $entityRecordService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Notification::class);

        // Direct read ACL
        $this->assertTrue($acl->checkEntityRead($publicNotif));
        $this->assertFalse($acl->checkEntityRead($internalNotif));
        $this->assertThrowsForbidden(fn () => $entityRecordService->getEntity($internalNotif->getId()));

        // Flat unread count = 1 (internal note excluded)
        $this->setNotificationGrouping($portalUser->getId(), false);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $this->assertSame(1, $recordService->getNotReadCount($currentUser));

        // Grouped mode: group exists for publicNote, groupedUnreadCount = 1, isFeatured = false!
        $this->setNotificationGrouping($portalUser->getId(), true);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);

        $this->assertSame(1, $recordService->getNotReadCount($currentUser));

        $groupedList = $recordService->get($currentUser, SearchParams::create()->withMaxSize(20));
        $groupedItems = iterator_to_array($groupedList->getCollection());
        $caseGroupId = Notification::GROUP_TYPE_RECORD . '_' . CaseObj::ENTITY_TYPE . '_' . $case->getId();

        $caseGroup = null;

        foreach ($groupedItems as $item) {
            if ($item->getId() === $caseGroupId) {
                $caseGroup = $item;
            }
        }

        $this->assertNotNull($caseGroup);
        $this->assertSame(1, $caseGroup->get('groupedUnreadCount'));
        $this->assertFalse((bool) $caseGroup->get(Notification::FIELD_IS_FEATURED));

        // GroupAllService returns ONLY publicNotif, never internalNotif.
        $groupItems = $this->extractIds(
            $groupAllService->get(Notification::GROUP_TYPE_RECORD, $caseGroupId, SearchParams::create()->withMaxSize(20))
        );
        $this->assertContains($publicNotif->getId(), $groupItems);
        $this->assertNotContains($internalNotif->getId(), $groupItems);

        // Flat RecordService::get() returns ONLY publicNotif.
        $this->setNotificationGrouping($portalUser->getId(), false);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $flatIds = $this->extractIds($recordService->get($currentUser, SearchParams::create()->withMaxSize(20)));
        $this->assertContains($publicNotif->getId(), $flatIds);
        $this->assertNotContains($internalNotif->getId(), $flatIds);

        // Internal notification row must still exist in DB (never deleted on ACL deny).
        $this->assertNotNull($em->getRDBRepositoryByClass(Notification::class)->getById($internalNotif->getId()));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMentionInPrivateNoParentPostDoesNotNotifyUnauthorizedUser(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Mention Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Mention Team B']);

        $author = $this->createUser([
            'userName' => 'mention-author',
            'teamsIds' => [$teamA->getId()],
        ], [
            'mentionPermission' => Table::LEVEL_YES,
        ]);

        $allowedUser = $this->createUser([
            'userName' => 'allowed-mention',
            'teamsIds' => [$teamA->getId()],
        ]);

        $unauthorizedUser = $this->createUser([
            'userName' => 'unauth-mention',
            'teamsIds' => [$teamB->getId()],
        ]);

        $this->authenticate('mention-author');

        // 1. TARGET_SELF post mentioning unauthorizedUser
        $selfNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $selfNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_SELF)
            ->setPost('Self reminder about @unauth-mention');
        $em->saveEntity($selfNote, [SaveOption::CREATED_BY_ID => $author->getId()]);

        // 2. TARGET_TEAMS (Team A) post mentioning both allowedUser and unauthorizedUser
        $teamNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $teamNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_TEAMS)
            ->setTeamsIds([$teamA->getId()])
            ->setPost('Team A private post @allowed-mention and @unauth-mention');
        $em->saveEntity($teamNote, [SaveOption::CREATED_BY_ID => $author->getId()]);

        // 3. TARGET_USERS (allowedUser only) post mentioning both
        $usersNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $usersNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_USERS)
            ->setUsersIds([$allowedUser->getId()])
            ->setPost('Direct post @allowed-mention and @unauth-mention');
        $em->saveEntity($usersNote, [SaveOption::CREATED_BY_ID => $author->getId()]);

        // 4. TARGET_ALL post mentioning unauthorizedUser (legitimately readable)
        $allNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $allNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_ALL)
            ->set('isGlobal', true)
            ->setPost('Company-wide post @unauth-mention');
        $em->saveEntity($allNote, [SaveOption::CREATED_BY_ID => $author->getId()]);

        $unauthMentionNoteIds = $this->findMentionNoteIdsForUser($unauthorizedUser->getId());
        $allowedMentionNoteIds = $this->findMentionNoteIdsForUser($allowedUser->getId());

        $this->assertNotContains($selfNote->getId(), $unauthMentionNoteIds, 'TARGET_SELF post must not notify mentioned user.');
        $this->assertNotContains($teamNote->getId(), $unauthMentionNoteIds, 'TARGET_TEAMS post must not notify non-member.');
        $this->assertNotContains($usersNote->getId(), $unauthMentionNoteIds, 'TARGET_USERS post must not notify non-recipient.');
        $this->assertContains($allNote->getId(), $unauthMentionNoteIds, 'TARGET_ALL post must notify mentioned user.');

        $this->assertContains($teamNote->getId(), $allowedMentionNoteIds);
        $this->assertContains($usersNote->getId(), $allowedMentionNoteIds);

        // Even if a pre-existing MentionInPost row exists for selfNote, read paths must still block it.
        $staleMention = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $staleMention
            ->setType(Notification::TYPE_MENTION_IN_POST)
            ->setUserId($unauthorizedUser->getId())
            ->setData(['noteId' => $selfNote->getId()])
            ->setRelated(LinkParent::fromEntity($selfNote));
        $em->saveEntity($staleMention);

        $this->authenticate('unauth-mention');

        $currentUser = $this->getContainer()->getByClass(User::class);
        $acl = $this->getContainer()->getByClass(Acl::class);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);

        $this->assertFalse($acl->checkEntityRead($staleMention));
        $this->assertSame(1, $recordService->getNotReadCount($currentUser));

        $ids = $this->extractIds($recordService->get($currentUser, SearchParams::create()->withMaxSize(20)));
        $this->assertNotContains($staleMention->getId(), $ids);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testEmailReceivedAndAssignInaccessibleHidden(): void
    {
        $em = $this->getEntityManager();

        $otherUser = $this->createUser(['userName' => 'email-owner-other']);

        $user = $this->createUser([
            'userName' => 'email-notif-viewer',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $accessibleEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'My Email',
            'assignedUserId' => $user->getId(),
            'usersIds' => [$user->getId()],
        ], [SaveOption::SILENT => true]);

        $inaccessibleEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Secret Email',
            'assignedUserId' => $otherUser->getId(),
            'usersIds' => [$otherUser->getId()],
        ], [SaveOption::SILENT => true]);

        $accessibleAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'My Account',
            'assignedUserId' => $user->getId(),
        ], [SaveOption::SILENT => true]);

        $inaccessibleAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Secret Account',
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::SILENT => true]);

        $accessibleEmailNotif = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $accessibleEmailNotif
            ->setType(Notification::TYPE_EMAIL_RECEIVED)
            ->setUserId($user->getId())
            ->setRelated(LinkParent::fromEntity($accessibleEmail))
            ->setData(['emailName' => 'My Email']);
        $em->saveEntity($accessibleEmailNotif);

        $inaccessibleEmailNotif = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $inaccessibleEmailNotif
            ->setType(Notification::TYPE_EMAIL_RECEIVED)
            ->setUserId($user->getId())
            ->setRelated(LinkParent::fromEntity($inaccessibleEmail))
            ->setData(['emailName' => 'Secret Email']);
        $em->saveEntity($inaccessibleEmailNotif);

        $accessibleAssignNotif = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $accessibleAssignNotif
            ->setType(Notification::TYPE_ASSIGN)
            ->setUserId($user->getId())
            ->setRelated(LinkParent::fromEntity($accessibleAccount))
            ->setData(['entityType' => Account::ENTITY_TYPE, 'entityId' => $accessibleAccount->getId(), 'relatedName' => 'My Account']);
        $em->saveEntity($accessibleAssignNotif);

        $inaccessibleAssignNotif = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $inaccessibleAssignNotif
            ->setType(Notification::TYPE_ASSIGN)
            ->setUserId($user->getId())
            ->setRelated(LinkParent::fromEntity($inaccessibleAccount))
            ->setData(['entityType' => Account::ENTITY_TYPE, 'entityId' => $inaccessibleAccount->getId(), 'relatedName' => 'Secret Account']);
        $em->saveEntity($inaccessibleAssignNotif);

        $this->authenticate('email-notif-viewer');

        $currentUser = $this->getContainer()->getByClass(User::class);
        $acl = $this->getContainer()->getByClass(Acl::class);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $groupAllService = $this->getInjectableFactory()->create(GroupAllService::class);

        // Direct read ACL
        $this->assertTrue($acl->checkEntityRead($accessibleEmailNotif));
        $this->assertFalse($acl->checkEntityRead($inaccessibleEmailNotif));
        $this->assertTrue($acl->checkEntityRead($accessibleAssignNotif));
        $this->assertFalse($acl->checkEntityRead($inaccessibleAssignNotif));

        // Flat unread count = 2 (NOT 4)
        $this->setNotificationGrouping($user->getId(), false);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $this->assertSame(2, $recordService->getNotReadCount($currentUser));

        // Grouped mode: EmailReceived group has groupedUnreadCount = 1 (NOT 2), Assign rest item visible.
        $this->setNotificationGrouping($user->getId(), true);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);

        $this->assertSame(2, $recordService->getNotReadCount($currentUser));

        $groupedItems = iterator_to_array($recordService->get($currentUser, SearchParams::create()->withMaxSize(20))->getCollection());
        $emailGroup = null;

        foreach ($groupedItems as $item) {
            if ($item->getGroupType() === Notification::GROUP_TYPE_EMAIL_RECEIVED) {
                $emailGroup = $item;
            }
        }

        $this->assertNotNull($emailGroup);
        $this->assertSame(1, $emailGroup->get('groupedUnreadCount'));

        // GroupAllService EmailReceived returns ONLY accessibleEmailNotif.
        $emailGroupItems = $this->extractIds(
            $groupAllService->get(
                Notification::GROUP_TYPE_EMAIL_RECEIVED,
                Notification::GROUP_TYPE_EMAIL_RECEIVED . '_',
                SearchParams::create()->withMaxSize(20)
            )
        );
        $this->assertContains($accessibleEmailNotif->getId(), $emailGroupItems);
        $this->assertNotContains($inaccessibleEmailNotif->getId(), $emailGroupItems);

        // Flat list returns ONLY accessible notifications.
        $this->setNotificationGrouping($user->getId(), false);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $flatIds = $this->extractIds($recordService->get($currentUser, SearchParams::create()->withMaxSize(20)));
        $this->assertContains($accessibleEmailNotif->getId(), $flatIds);
        $this->assertContains($accessibleAssignNotif->getId(), $flatIds);
        $this->assertNotContains($inaccessibleEmailNotif->getId(), $flatIds);
        $this->assertNotContains($inaccessibleAssignNotif->getId(), $flatIds);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testEntityRemovedMessageAndBatchedPagination(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'page-notif-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $user = $this->createUser([
            'userName' => 'page-notif-user',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
            ],
        ]);

        $accessibleAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Owned Account',
            'assignedUserId' => $user->getId(),
        ], [SaveOption::SILENT => true]);

        $hiddenAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Hidden Account',
            'assignedUserId' => $admin->getId(),
        ], [SaveOption::SILENT => true]);

        // EntityRemoved for readable scope (allowed) vs unreadable scope (denied)
        $removedAllowed = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $removedAllowed
            ->setType(Notification::TYPE_ENTITY_REMOVED)
            ->setUserId($user->getId())
            ->setData(['entityType' => Account::ENTITY_TYPE, 'entityId' => 'gone-acc-1', 'entityName' => 'Old Account']);
        $em->saveEntity($removedAllowed);

        $removedDenied = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $removedDenied
            ->setType(Notification::TYPE_ENTITY_REMOVED)
            ->setUserId($user->getId())
            ->setData(['entityType' => Opportunity::ENTITY_TYPE, 'entityId' => 'gone-opp-1', 'entityName' => 'Secret Opp']);
        $em->saveEntity($removedDenied);

        $messageNotif = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $messageNotif
            ->setType(Notification::TYPE_MESSAGE)
            ->setUserId($user->getId())
            ->setMessage('Export ready');
        $em->saveEntity($messageNotif);

        $legitNote = $this->createNote($accessibleAccount, 'Accessible note', $admin->getId());
        $legitNoteNotif = $this->createNoteNotification($user->getId(), $legitNote, $accessibleAccount);

        // Create 25 newer inaccessible notifications (> FILTER_BATCH_MIN_SIZE = 20) to verify batched cursor pagination.
        for ($i = 0; $i < 25; $i++) {
            $hiddenNote = $this->createNote($hiddenAccount, "Hidden #{$i}", $admin->getId());
            $this->createNoteNotification($user->getId(), $hiddenNote, $hiddenAccount);
        }

        // Disable grouping so all 25 inaccessible notifications span > FILTER_BATCH_MIN_SIZE (20) flat rows.
        $this->setNotificationGrouping($user->getId(), false);
        $this->authenticate('page-notif-user');

        $currentUser = $this->getContainer()->getByClass(User::class);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);

        // Total accessible unread = 3 (removedAllowed, messageNotif, legitNoteNotif).
        $this->assertSame(3, $recordService->getNotReadCount($currentUser));

        $page1 = $recordService->get($currentUser, SearchParams::create()->withOffset(0)->withMaxSize(2));
        $page1Ids = $this->extractIds($page1);

        $this->assertCount(2, $page1Ids);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $page1->getTotal());
        $this->assertSame([$legitNoteNotif->getId(), $messageNotif->getId()], $page1Ids);

        $page2 = $recordService->get($currentUser, SearchParams::create()->withOffset(2)->withMaxSize(2));
        $page2Ids = $this->extractIds($page2);

        $this->assertCount(1, $page2Ids);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $page2->getTotal());
        $this->assertSame([$removedAllowed->getId()], $page2Ids);
        $this->assertNotContains($removedDenied->getId(), array_merge($page1Ids, $page2Ids));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testGroupedPaginationDoesNotSkipGroupsOrLeakHiddenActivityRecency(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'grp-cursor-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser([
            'userName' => 'grp-cursor-viewer',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $accountA = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Group A'], [SaveOption::SILENT => true]);
        $accountB = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Group B'], [SaveOption::SILENT => true]);
        $secretOpp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Secret Opp',
            'assignedUserId' => $admin->getId(),
        ], [SaveOption::SILENT => true]);

        // Chronological order:
        // #1 (oldest): Accessible note on Group A
        $noteA1 = $this->createNote($accountA, 'Group A accessible older', $admin->getId());
        $notifA1 = $this->createNoteNotification($viewer->getId(), $noteA1, $accountA);

        // #2 (middle): Accessible note on Group B
        $noteB1 = $this->createNote($accountB, 'Group B accessible middle', $admin->getId());
        $notifB1 = $this->createNoteNotification($viewer->getId(), $noteB1, $accountB);

        // #3 (newest): Inaccessible note on Group A (linked to unreadable related Opportunity)
        $noteA2Hidden = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $noteA2Hidden
            ->setType(Note::TYPE_RELATE)
            ->setParent($accountA)
            ->setRelated($secretOpp);
        $em->saveEntity($noteA2Hidden, [SaveOption::CREATED_BY_ID => $admin->getId(), SaveOption::SILENT => true]);
        $this->createNoteNotification($viewer->getId(), $noteA2Hidden, $accountA);

        $notifA1 = $em->getEntityById(Notification::ENTITY_TYPE, $notifA1->getId());
        $notifB1 = $em->getEntityById(Notification::ENTITY_TYPE, $notifB1->getId());
        $this->assertNotNull($notifA1);
        $this->assertNotNull($notifB1);

        $this->setNotificationGrouping($viewer->getId(), true);
        $this->authenticate('grp-cursor-viewer');

        $currentUser = $this->getContainer()->getByClass(User::class);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);

        // Page 1 (maxSize=1): Group B MUST sort first (accessible #2 > accessible #1);
        // Group A must NOT sort ahead due to hidden #3!
        $page1 = $recordService->get($currentUser, SearchParams::create()->withMaxSize(1));
        $page1Items = iterator_to_array($page1->getCollection());
        $this->assertCount(1, $page1Items);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $page1->getTotal());
        $this->assertSame(
            Notification::GROUP_TYPE_RECORD . '_' . Account::ENTITY_TYPE . '_' . $accountB->getId(),
            $page1Items[0]->getId()
        );
        $this->assertSame((string) $notifB1->get(Notification::ATTR_NUMBER), (string) $page1Items[0]->get(Notification::ATTR_NUMBER));

        // Page 2 (beforeNumber = page1.number): Group A MUST NOT be skipped!
        $page2 = $recordService->get(
            $currentUser,
            SearchParams::create()->withMaxSize(1),
            beforeNumber: (string) $page1Items[0]->get(Notification::ATTR_NUMBER),
        );
        $page2Items = iterator_to_array($page2->getCollection());
        $this->assertCount(1, $page2Items);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $page2->getTotal());
        $this->assertSame(
            Notification::GROUP_TYPE_RECORD . '_' . Account::ENTITY_TYPE . '_' . $accountA->getId(),
            $page2Items[0]->getId()
        );
        $this->assertSame((string) $notifA1->get(Notification::ATTR_NUMBER), (string) $page2Items[0]->get(Notification::ATTR_NUMBER));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testFlatActionGroupingBeforeNumberDoesNotDropAccessibleNewerSibling(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'act-cursor-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser([
            'userName' => 'act-cursor-viewer',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $hiddenAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Hidden Action Account',
            'assignedUserId' => $admin->getId(),
        ], [SaveOption::SILENT => true]);

        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Own Action Account',
            'assignedUserId' => $viewer->getId(),
        ], [SaveOption::SILENT => true]);

        $actionId = 'shared-action-001';

        // #1 (oldest): Inaccessible sibling of actionId
        $hiddenNote = $this->createNote($hiddenAccount, 'Hidden action sibling', $admin->getId());
        $this->createNoteNotification($viewer->getId(), $hiddenNote, $hiddenAccount, actionId: $actionId);

        // #2 (middle): Accessible ungrouped notification
        $middleNote = $this->createNote($ownAccount, 'Middle ungrouped note', $admin->getId());
        $middleNotif = $this->createNoteNotification($viewer->getId(), $middleNote, $ownAccount);

        // #3 (newest): Accessible sibling of actionId
        $visibleSiblingNote = $this->createNote($ownAccount, 'Visible newer action sibling', $admin->getId());
        $visibleSiblingNotif = $this->createNoteNotification($viewer->getId(), $visibleSiblingNote, $ownAccount, actionId: $actionId);

        $this->setNotificationGrouping($viewer->getId(), false);
        $this->authenticate('act-cursor-viewer');

        $currentUser = $this->getContainer()->getByClass(User::class);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);

        // Page 1 (maxSize=1): returns newest accessible sibling (#3) with groupedCount = 1.
        $page1 = $recordService->get($currentUser, SearchParams::create()->withMaxSize(1));
        $page1Items = iterator_to_array($page1->getCollection());
        $this->assertCount(1, $page1Items);
        $this->assertSame($visibleSiblingNotif->getId(), $page1Items[0]->getId());
        $this->assertSame(1, $page1Items[0]->get('groupedCount'));
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $page1->getTotal());

        // Page 2 (beforeNumber = page1.number): returns middle ungrouped (#2), monotonic DESC, no duplicate/loop.
        $page2 = $recordService->get(
            $currentUser,
            SearchParams::create()->withMaxSize(2),
            beforeNumber: (string) $page1Items[0]->get(Notification::ATTR_NUMBER),
        );
        $page2Ids = $this->extractIds($page2);
        $this->assertSame([$middleNotif->getId()], $page2Ids);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $page2->getTotal());

        // Harder case: #3 (newest) is HIDDEN sibling of actionId2, #2 (middle) is accessible ungrouped,
        // #1 (oldest) is ACCESSIBLE sibling of actionId2.
        // Page 1 must return #2 (not promote #1 ahead of #2); Page 2 (beforeNumber = #2.number) must NOT drop #1!
        $viewer2 = $this->createUser([
            'userName' => 'act-cursor-viewer-2',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $ownAccount2 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Own Action Account 2',
            'assignedUserId' => $viewer2->getId(),
        ], [SaveOption::SILENT => true]);

        $actionId2 = 'shared-action-002';

        // #1 (oldest): Accessible sibling of actionId2
        $olderVisibleNote = $this->createNote($ownAccount2, 'Visible older action sibling', $admin->getId());
        $olderVisibleNotif = $this->createNoteNotification($viewer2->getId(), $olderVisibleNote, $ownAccount2, actionId: $actionId2);

        // #2 (middle): Accessible ungrouped notification
        $middleNote2 = $this->createNote($ownAccount2, 'Middle ungrouped note 2', $admin->getId());
        $middleNotif2 = $this->createNoteNotification($viewer2->getId(), $middleNote2, $ownAccount2);

        // #3 (newest): Inaccessible sibling of actionId2 (hiddenAccount owned by admin)
        $newerHiddenNote = $this->createNote($hiddenAccount, 'Hidden newer action sibling', $admin->getId());
        $this->createNoteNotification($viewer2->getId(), $newerHiddenNote, $hiddenAccount, actionId: $actionId2);

        $this->setNotificationGrouping($viewer2->getId(), false);
        $this->authenticate('act-cursor-viewer-2');

        $currentUser2 = $this->getContainer()->getByClass(User::class);
        $recordService2 = $this->getInjectableFactory()->create(RecordService::class);

        // Page 1 (maxSize=1): returns middle ungrouped (#2), TOTAL_HAS_MORE.
        $hardPage1 = $recordService2->get($currentUser2, SearchParams::create()->withMaxSize(1));
        $hardPage1Items = iterator_to_array($hardPage1->getCollection());
        $this->assertCount(1, $hardPage1Items);
        $this->assertSame($middleNotif2->getId(), $hardPage1Items[0]->getId());
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $hardPage1->getTotal());

        // Page 2 (beforeNumber = #2.number): hidden #3 above cursor must NOT suppress accessible older sibling #1!
        $hardPage2 = $recordService2->get(
            $currentUser2,
            SearchParams::create()->withMaxSize(2),
            beforeNumber: (string) $hardPage1Items[0]->get(Notification::ATTR_NUMBER),
        );
        $hardPage2Items = iterator_to_array($hardPage2->getCollection());
        $this->assertCount(1, $hardPage2Items);
        $this->assertSame($olderVisibleNotif->getId(), $hardPage2Items[0]->getId());
        $this->assertSame(1, $hardPage2Items[0]->get('groupedCount'));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $hardPage2->getTotal());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testFieldLevelAclOnListGroupedDirectReadAndMarkRemovePreservesHidden(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'field-notif-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser([
            'userName' => 'field-notif-viewer',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
            'fieldData' => [
                Account::ENTITY_TYPE => [
                    'name' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Secret Account Name'], [SaveOption::SILENT => true]);
        $secretOpp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Secret Opp',
            'assignedUserId' => $admin->getId(),
        ], [SaveOption::SILENT => true]);

        $note = $this->createNote($account, 'Public post body', $admin->getId());
        $noteNotif = $this->createNoteNotification($viewer->getId(), $note, $account);

        // UserReaction notification with snapshot data->entityName.
        $reactionNotif = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $reactionNotif
            ->setType(Notification::TYPE_USER_REACTION)
            ->setUserId($viewer->getId())
            ->setRelated(LinkParent::fromEntity($note))
            ->set('relatedParentType', Account::ENTITY_TYPE)
            ->set('relatedParentId', $account->getId())
            ->setData([
                'noteId' => $note->getId(),
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => $account->getId(),
                'entityName' => 'Secret Account Name',
            ]);
        $em->saveEntity($reactionNotif);

        // Hidden notification in the same Account group (related to unreadable Opportunity).
        $hiddenNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $hiddenNote
            ->setType(Note::TYPE_RELATE)
            ->setParent($account)
            ->setRelated($secretOpp);
        $em->saveEntity($hiddenNote, [SaveOption::CREATED_BY_ID => $admin->getId(), SaveOption::SILENT => true]);
        $hiddenNotif = $this->createNoteNotification($viewer->getId(), $hiddenNote, $account);

        $this->authenticate('field-notif-viewer');
        $currentUser = $this->getContainer()->getByClass(User::class);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $groupAllService = $this->getInjectableFactory()->create(GroupAllService::class);

        $groupId = Notification::GROUP_TYPE_RECORD . '_' . Account::ENTITY_TYPE . '_' . $account->getId();

        // 1. Direct GET /Notification/:id must scrub forbidden Account.name & data->entityName via OutputFilter.
        $notifCrudService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Notification::class);
        $directReaction = $notifCrudService->read($reactionNotif->getId(), ReadParams::create())->getEntity();
        $this->assertNull($directReaction->get('relatedParentName'));
        $this->assertFalse(property_exists($directReaction->getData() ?? (object) [], 'entityName'));

        // 2. Grouped RecordService::get() must return exact group row with scrubbed relatedParentName and unreadCount=2.
        $this->setNotificationGrouping($viewer->getId(), true);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $groupedItems = iterator_to_array($recordService->get($currentUser, SearchParams::create()->withMaxSize(20))->getCollection());
        $this->assertCount(1, $groupedItems);
        $this->assertSame($groupId, $groupedItems[0]->getId());
        $this->assertNull($groupedItems[0]->get('relatedParentName'));
        $this->assertSame(2, $groupedItems[0]->get('groupedUnreadCount'));

        // 3. GroupAllService::get() must return exact 2 accessible notifications with scrubbed names/snapshots.
        $groupAllItems = iterator_to_array(
            $groupAllService->get(Notification::GROUP_TYPE_RECORD, $groupId, SearchParams::create()->withMaxSize(20))->getCollection()
        );
        $groupAllById = [];

        foreach ($groupAllItems as $item) {
            $groupAllById[$item->getId()] = $item;
        }

        $this->assertSame([$reactionNotif->getId(), $noteNotif->getId()], array_keys($groupAllById));
        $this->assertNotNull($groupAllById[$noteNotif->getId()]->get('noteData'));
        $this->assertNull($groupAllById[$noteNotif->getId()]->get('noteData')->parentName ?? null);
        $this->assertNull($groupAllById[$reactionNotif->getId()]->get('relatedParentName'));
        $this->assertFalse(property_exists($groupAllById[$reactionNotif->getId()]->getData() ?? (object) [], 'entityName'));

        // 4. Flat RecordService::get() must return exact 2 accessible notifications with scrubbed names/snapshots.
        $this->setNotificationGrouping($viewer->getId(), false);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $flatItems = iterator_to_array($recordService->get($currentUser, SearchParams::create()->withMaxSize(20))->getCollection());
        $flatById = [];

        foreach ($flatItems as $item) {
            $flatById[$item->getId()] = $item;
        }

        $this->assertSame([$reactionNotif->getId(), $noteNotif->getId()], array_keys($flatById));
        $this->assertNotNull($flatById[$noteNotif->getId()]->get('noteData'));
        $this->assertNull($flatById[$noteNotif->getId()]->get('noteData')->parentName ?? null);
        $this->assertNull($flatById[$reactionNotif->getId()]->get('relatedParentName'));
        $this->assertFalse(property_exists($flatById[$reactionNotif->getId()]->getData() ?? (object) [], 'entityName'));

        // Reset noteNotif to unread so markAllRead() is verified to mark accessible unread while preserving hidden unread.
        $noteNotifReloaded = $em->getEntityById(Notification::ENTITY_TYPE, $noteNotif->getId());
        $this->assertNotNull($noteNotifReloaded);
        $noteNotifReloaded->set('read', false);
        $em->saveEntity($noteNotifReloaded);

        // 5. markAllRead() and GroupAllService::remove() must NOT mark/delete the hidden notification!
        $recordService->markAllRead($viewer->getId());
        $refreshedNoteAfterMark = $em->getEntityById(Notification::ENTITY_TYPE, $noteNotif->getId());
        $this->assertNotNull($refreshedNoteAfterMark);
        $this->assertTrue($refreshedNoteAfterMark->isRead());

        $refreshedHiddenAfterMark = $em->getEntityById(Notification::ENTITY_TYPE, $hiddenNotif->getId());
        $this->assertNotNull($refreshedHiddenAfterMark);
        $this->assertFalse($refreshedHiddenAfterMark->isRead());

        $groupAllService->remove($groupId);

        // Accessible notifications in group removed; hidden notification preserved!
        $this->assertNull($em->getEntityById(Notification::ENTITY_TYPE, $noteNotif->getId()));
        $this->assertNull($em->getEntityById(Notification::ENTITY_TYPE, $reactionNotif->getId()));
        $this->assertNotNull($em->getEntityById(Notification::ENTITY_TYPE, $hiddenNotif->getId()));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDataUserNameAndNullCreatedByNameScrubbedByUserAcl(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Notif User Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Notif User Team B']);

        $otherUser = $this->createUser([
            'userName' => 'notif-hidden-actor',
            'firstName' => 'Hidden',
            'lastName' => 'Actor',
            'teamsIds' => [$teamB->getId()],
        ]);

        $viewer = $this->createUser([
            'userName' => 'notif-team-viewer',
            'firstName' => 'Visible',
            'lastName' => 'Viewer',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Shared Account'], [SaveOption::SILENT => true]);

        $hiddenActorNotif = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $hiddenActorNotif
            ->setType(Notification::TYPE_ASSIGN)
            ->setUserId($viewer->getId())
            ->setRelated(LinkParent::fromEntity($account))
            ->setData([
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => $account->getId(),
                'relatedName' => 'Shared Account',
                'userId' => $otherUser->getId(),
                'userName' => 'Hidden Actor',
                'createdByName' => 'Hidden Creator',
            ]);
        $em->saveEntity($hiddenActorNotif);

        // Explicitly NULL out createdById in DB to verify null-createdById fail-closed behavior.
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Notification::ENTITY_TYPE)
                ->set(['createdById' => null])
                ->where(['id' => $hiddenActorNotif->getId()])
                ->build()
        );
        $this->assertNull($em->getEntityById(Notification::ENTITY_TYPE, $hiddenActorNotif->getId())?->get('createdById'));

        $selfActorNotif = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $selfActorNotif
            ->setType(Notification::TYPE_ASSIGN)
            ->setUserId($viewer->getId())
            ->setRelated(LinkParent::fromEntity($account))
            ->setData([
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => $account->getId(),
                'relatedName' => 'Shared Account',
                'userId' => $viewer->getId(),
                'userName' => 'Visible Viewer',
            ]);
        $em->saveEntity($selfActorNotif);

        $this->setNotificationGrouping($viewer->getId(), false);
        $this->authenticate('notif-team-viewer');

        $currentUser = $this->getContainer()->getByClass(User::class);
        $notifCrudService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Notification::class);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);

        // 1. Direct GET /Notification/:id scrubs data->userName and null-createdById data->createdByName.
        $directHidden = $notifCrudService->read($hiddenActorNotif->getId(), ReadParams::create())->getEntity();
        $this->assertNull($directHidden->get('createdByName'));
        $directHiddenData = $directHidden->getData() ?? (object) [];
        $this->assertFalse(property_exists($directHiddenData, 'userName'));
        $this->assertFalse(property_exists($directHiddenData, 'createdByName'));

        $directSelf = $notifCrudService->read($selfActorNotif->getId(), ReadParams::create())->getEntity();
        $this->assertSame('Visible Viewer', $directSelf->getData()?->userName);

        // 2. Flat list scrubs data->userName and null-createdById data->createdByName, preserves self.
        $flatItems = iterator_to_array($recordService->get($currentUser, SearchParams::create()->withMaxSize(20))->getCollection());
        $byId = [];

        foreach ($flatItems as $item) {
            $byId[$item->getId()] = $item;
        }

        $this->assertSame([$selfActorNotif->getId(), $hiddenActorNotif->getId()], array_keys($byId));
        $this->assertFalse(property_exists($byId[$hiddenActorNotif->getId()]->getData() ?? (object) [], 'userName'));
        $this->assertFalse(property_exists($byId[$hiddenActorNotif->getId()]->getData() ?? (object) [], 'createdByName'));
        $this->assertNull($byId[$hiddenActorNotif->getId()]->get('createdByName'));
        $this->assertSame('Visible Viewer', $byId[$selfActorNotif->getId()]->getData()?->userName);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testEmailSubjectFieldAclRedactsNoteEmailReceivedAndAssignNotifications(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'email-subj-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        // Only Email.subject is forbidden; Email.name is NOT explicitly restricted.
        $viewer = $this->createUser([
            'userName' => 'email-subj-viewer',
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
            'fieldData' => [
                Email::ENTITY_TYPE => [
                    'subject' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Deal Account'], [SaveOption::SILENT => true]);
        $email = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Confidential M&A Subject',
            'assignedUserId' => $viewer->getId(),
            'usersIds' => [$viewer->getId()],
        ], [SaveOption::SILENT => true]);

        // 1. Note (EmailReceived) notification linked to Email.
        $emailNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $emailNote
            ->setType(Note::TYPE_EMAIL_RECEIVED)
            ->setParent($account)
            ->setRelated($email)
            ->setData([
                'emailId' => $email->getId(),
                'emailName' => 'Confidential M&A Subject',
            ]);
        $em->saveEntity($emailNote, [SaveOption::CREATED_BY_ID => $admin->getId(), SaveOption::SILENT => true]);
        $emailNoteNotif = $this->createNoteNotification($viewer->getId(), $emailNote, $account);

        // 2. EmailReceived notification.
        $emailReceivedNotif = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $emailReceivedNotif
            ->setType(Notification::TYPE_EMAIL_RECEIVED)
            ->setUserId($viewer->getId())
            ->setRelated(LinkParent::fromEntity($email))
            ->setData([
                'emailId' => $email->getId(),
                'emailName' => 'Confidential M&A Subject',
            ]);
        $em->saveEntity($emailReceivedNotif);

        // 3. Assign notification for Email.
        $assignEmailNotif = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $assignEmailNotif
            ->setType(Notification::TYPE_ASSIGN)
            ->setUserId($viewer->getId())
            ->setRelated(LinkParent::fromEntity($email))
            ->setData([
                'entityType' => Email::ENTITY_TYPE,
                'entityId' => $email->getId(),
                'relatedName' => 'Confidential M&A Subject',
            ]);
        $em->saveEntity($assignEmailNotif);

        $this->setNotificationGrouping($viewer->getId(), false);
        $this->authenticate('email-subj-viewer');

        $currentUser = $this->getContainer()->getByClass(User::class);
        $notifCrudService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Notification::class);
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $groupAllService = $this->getInjectableFactory()->create(GroupAllService::class);

        // Direct GET /Notification/:id must scrub Email subject/name on EmailReceived and Assign.
        $directEmailReceived = $notifCrudService->read($emailReceivedNotif->getId(), ReadParams::create())->getEntity();
        $this->assertNull($directEmailReceived->get('relatedName'));
        $this->assertFalse(property_exists($directEmailReceived->getData() ?? (object) [], 'emailName'));

        $directAssign = $notifCrudService->read($assignEmailNotif->getId(), ReadParams::create())->getEntity();
        $this->assertNull($directAssign->get('relatedName'));
        $this->assertFalse(property_exists($directAssign->getData() ?? (object) [], 'relatedName'));

        // GroupAllService EmailReceived must scrub subject.
        $emailGroupItems = iterator_to_array(
            $groupAllService->get(
                Notification::GROUP_TYPE_EMAIL_RECEIVED,
                Notification::GROUP_TYPE_EMAIL_RECEIVED . '_',
                SearchParams::create()->withMaxSize(20),
            )->getCollection()
        );
        $this->assertCount(1, $emailGroupItems);
        $this->assertSame($emailReceivedNotif->getId(), $emailGroupItems[0]->getId());
        $this->assertNull($emailGroupItems[0]->get('relatedName'));
        $this->assertFalse(property_exists($emailGroupItems[0]->getData() ?? (object) [], 'emailName'));

        // Flat RecordService::get() must scrub subject across Note, EmailReceived, and Assign.
        $flatItems = iterator_to_array($recordService->get($currentUser, SearchParams::create()->withMaxSize(20))->getCollection());
        $byId = [];

        foreach ($flatItems as $item) {
            $byId[$item->getId()] = $item;
        }

        $this->assertSame(
            [$assignEmailNotif->getId(), $emailReceivedNotif->getId(), $emailNoteNotif->getId()],
            array_keys($byId),
        );

        $noteData = $byId[$emailNoteNotif->getId()]->get('noteData');
        $this->assertNotNull($noteData);
        $this->assertNull($noteData->relatedName ?? null);
        $this->assertFalse(property_exists($noteData->data ?? (object) [], 'emailName'));

        $this->assertNull($byId[$emailReceivedNotif->getId()]->get('relatedName'));
        $this->assertFalse(property_exists($byId[$emailReceivedNotif->getId()]->getData() ?? (object) [], 'emailName'));

        $this->assertNull($byId[$assignEmailNotif->getId()]->get('relatedName'));
        $this->assertFalse(property_exists($byId[$assignEmailNotif->getId()]->getData() ?? (object) [], 'relatedName'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDeleteNotificationEnforcesOwnershipAndUnderlyingAccess(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'del-notif-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $owner = $this->createUser([
            'userName' => 'del-notif-owner',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $otherUser = $this->createUser([
            'userName' => 'del-notif-other',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Owner Account',
            'assignedUserId' => $owner->getId(),
        ], [SaveOption::SILENT => true]);

        $hiddenAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Admin Hidden Account',
            'assignedUserId' => $admin->getId(),
        ], [SaveOption::SILENT => true]);

        $ownNote = $this->createNote($ownAccount, 'Accessible note', $admin->getId());
        $hiddenNote = $this->createNote($hiddenAccount, 'Hidden note', $admin->getId());

        $accessibleNotif = $this->createNoteNotification($owner->getId(), $ownNote, $ownAccount);
        $hiddenNotif = $this->createNoteNotification($owner->getId(), $hiddenNote, $hiddenAccount);

        // 1. Owner cannot delete their own hidden notification.
        $this->authenticate('del-notif-owner');
        $ownerAcl = $this->getContainer()->getByClass(Acl::class);
        $ownerCrudService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Notification::class);

        $this->assertFalse($ownerAcl->checkEntityDelete($hiddenNotif));
        $this->assertTrue($ownerAcl->checkEntityDelete($accessibleNotif));
        $this->assertThrowsForbidden(fn () => $ownerCrudService->delete($hiddenNotif->getId(), DeleteParams::create()));
        $this->assertNotNull($em->getEntityById(Notification::ENTITY_TYPE, $hiddenNotif->getId()));

        // 2. Another user cannot delete owner's accessible notification.
        $this->authenticate('del-notif-other');
        $otherAcl = $this->getContainer()->getByClass(Acl::class);
        $otherCrudService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Notification::class);

        $this->assertFalse($otherAcl->checkEntityDelete($accessibleNotif));
        $this->assertThrowsForbidden(fn () => $otherCrudService->delete($accessibleNotif->getId(), DeleteParams::create()));
        $this->assertNotNull($em->getEntityById(Notification::ENTITY_TYPE, $accessibleNotif->getId()));

        // 3. Owner CAN delete their own accessible notification.
        $this->authenticate('del-notif-owner');
        $ownerCrudService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Notification::class);
        $ownerCrudService->delete($accessibleNotif->getId(), DeleteParams::create());
        $this->assertNull($em->getEntityById(Notification::ENTITY_TYPE, $accessibleNotif->getId()));
        $this->assertNotNull($em->getEntityById(Notification::ENTITY_TYPE, $hiddenNotif->getId()));

        // 4. Portal user cannot delete their own hidden (internal note) notification.
        $this->authenticate(null);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Delete ACL Portal', 'isActive' => true]);
        $portalUser = $this->createUser([
            'userName' => 'del-notif-portal-user',
            'portalsIds' => [$portal->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, ['name' => 'Portal Case'], [
            SaveOption::CREATED_BY_ID => $portalUser->getId(),
            SaveOption::SILENT => true,
        ]);
        $internalNote = $this->createNote($case, 'Internal secret', $admin->getId(), isInternal: true);
        $publicNote = $this->createNote($case, 'Public reply', $admin->getId(), isInternal: false);
        $internalNotif = $this->createNoteNotification($portalUser->getId(), $internalNote, $case);
        $publicNotif = $this->createNoteNotification($portalUser->getId(), $publicNote, $case);

        $this->auth(userName: 'del-notif-portal-user', portalId: $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($portalApp);

        $portalAcl = $this->getContainer()->getByClass(Acl::class);
        $portalCrudService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Notification::class);

        $this->assertFalse($portalAcl->checkEntityDelete($internalNotif));
        $this->assertTrue($portalAcl->checkEntityDelete($publicNotif));
        $this->assertThrowsForbidden(fn () => $portalCrudService->delete($internalNotif->getId(), DeleteParams::create()));
        $this->assertNotNull($em->getEntityById(Notification::ENTITY_TYPE, $internalNotif->getId()));

        $portalCrudService->delete($publicNotif->getId(), DeleteParams::create());
        $this->assertNull($em->getEntityById(Notification::ENTITY_TYPE, $publicNotif->getId()));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMultiPortalMarkAllReadPreservesOtherPortalNotifications(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'multi-portal-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $portalA = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Portal A', 'isActive' => true]);
        $portalB = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Portal B', 'isActive' => true]);

        $portalUser = $this->createUser([
            'userName' => 'multi-portal-markall-user',
            'portalsIds' => [$portalA->getId(), $portalB->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ], isPortal: true);

        $noteA = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $noteA
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_PORTALS)
            ->set('portalsIds', [$portalA->getId()])
            ->setPost('Portal A broadcast');
        $em->saveEntity($noteA, [SaveOption::CREATED_BY_ID => $admin->getId(), SaveOption::SILENT => true]);

        $noteB = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $noteB
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_PORTALS)
            ->set('portalsIds', [$portalB->getId()])
            ->setPost('Portal B broadcast');
        $em->saveEntity($noteB, [SaveOption::CREATED_BY_ID => $admin->getId(), SaveOption::SILENT => true]);

        // Clear any notifications auto-created by Hooks\Note\Notifications::afterSave() so only $notifA and $notifB exist.
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->delete()
                ->from(Notification::ENTITY_TYPE)
                ->where([Notification::ATTR_USER_ID => $portalUser->getId()])
                ->build()
        );

        $notifA = $this->createNoteNotification($portalUser->getId(), $noteA);
        $notifB = $this->createNoteNotification($portalUser->getId(), $noteB);

        // Log into Portal A and call markAllRead(): MUST mark Portal A's notification read and preserve Portal B's!
        $this->auth(userName: 'multi-portal-markall-user', portalId: $portalA->getId());
        $appA = $this->createApplication(portalId: $portalA->getId(), reuse: true);
        $this->setApplication($appA);

        $currentUserA = $this->getContainer()->getByClass(User::class);
        $aclA = $this->getContainer()->getByClass(Acl::class);
        $recordServiceA = $this->getInjectableFactory()->create(RecordService::class);

        $this->assertSame($portalA->getId(), $currentUserA->getPortalId());
        $this->assertTrue($aclA->checkEntityRead($notifA));
        $this->assertFalse($aclA->checkEntityRead($notifB));
        $this->assertSame(1, $recordServiceA->getNotReadCount($currentUserA));

        $recordServiceA->markAllRead($portalUser->getId());

        $reloadedA = $em->getEntityById(Notification::ENTITY_TYPE, $notifA->getId());
        $reloadedB = $em->getEntityById(Notification::ENTITY_TYPE, $notifB->getId());
        $this->assertNotNull($reloadedA);
        $this->assertNotNull($reloadedB);
        $this->assertTrue($reloadedA->isRead(), 'Portal A notification should be marked read from Portal A.');
        $this->assertFalse($reloadedB->isRead(), 'Portal B notification MUST remain unread when markAllRead runs in Portal A.');

        // Log into Portal B: Portal B notification is still unread and visible.
        $this->auth(userName: 'multi-portal-markall-user', portalId: $portalB->getId());
        $appB = $this->createApplication(portalId: $portalB->getId(), reuse: true);
        $this->setApplication($appB);

        $currentUserB = $this->getContainer()->getByClass(User::class);
        $aclB = $this->getContainer()->getByClass(Acl::class);
        $recordServiceB = $this->getInjectableFactory()->create(RecordService::class);

        $this->assertSame($portalB->getId(), $currentUserB->getPortalId());
        $this->assertTrue($aclB->checkEntityRead($notifB));
        $this->assertSame(1, $recordServiceB->getNotReadCount($currentUserB));

        $recordServiceB->markAllRead($portalUser->getId());
        $this->assertTrue($em->getEntityById(Notification::ENTITY_TYPE, $notifB->getId())?->isRead());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testOAuthScopesMarkAllReadPreservesOutOfScopeNotifications(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'oauth-markall-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $user = $this->createUser([
            'userName' => 'oauth-markall-user',
        ], [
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

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'In-Scope Account'], [SaveOption::SILENT => true]);
        $case = $em->createEntity(CaseObj::ENTITY_TYPE, ['name' => 'Out-Of-Scope Case'], [SaveOption::SILENT => true]);

        $accNote = $this->createNote($account, 'Account note', $admin->getId());
        $caseNote = $this->createNote($case, 'Case note', $admin->getId());

        $accNotif = $this->createNoteNotification($user->getId(), $accNote, $account);
        $caseNotif = $this->createNoteNotification($user->getId(), $caseNote, $case);

        $this->authenticate('oauth-markall-user');
        $currentUser = $this->getContainer()->getByClass(User::class);
        $currentUser->setScopes([Account::ENTITY_TYPE]);

        $recordService = $this->getInjectableFactory()->create(RecordService::class);

        $this->assertSame(1, $recordService->getNotReadCount($currentUser));

        $recordService->markAllRead($user->getId());

        $this->assertTrue($em->getEntityById(Notification::ENTITY_TYPE, $accNotif->getId())?->isRead());
        $this->assertFalse(
            $em->getEntityById(Notification::ENTITY_TYPE, $caseNotif->getId())?->isRead(),
            'Out-of-scope Case notification MUST remain unread when OAuth token only has Account scope.'
        );
    }

    private function createNote(Entity $parent, string $post, string $createdById, bool $isInternal = false): Note
    {
        $em = $this->getEntityManager();

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $note
            ->setType(Note::TYPE_POST)
            ->setParent($parent)
            ->setPost($post)
            ->setIsInternal($isInternal);

        $em->saveEntity($note, [
            SaveOption::CREATED_BY_ID => $createdById,
            SaveOption::SILENT => true,
        ]);

        return $note;
    }

    private function createNoteNotification(
        string $userId,
        Note $note,
        ?Entity $parent = null,
        ?string $actionId = null,
        bool $isFeatured = false,
    ): Notification {
        $em = $this->getEntityManager();

        $notification = $em->getRDBRepositoryByClass(Notification::class)->getNew();
        $notification
            ->setType(Notification::TYPE_NOTE)
            ->setUserId($userId)
            ->setData([Notification::DATE_ATTR_NOTE_ID => $note->getId()])
            ->setRelated(LinkParent::fromEntity($note))
            ->setActionId($actionId)
            ->setIsFeatured($isFeatured);

        if ($parent !== null) {
            $notification->setRelatedParent(LinkParent::fromEntity($parent));
        }

        $em->saveEntity($notification);

        return $notification;
    }

    private function setNotificationGrouping(string $userId, bool $enabled): void
    {
        $em = $this->getEntityManager();
        $preferences = $em->getRepositoryByClass(Preferences::class)->getById($userId);

        if ($preferences === null) {
            $preferences = $em->getRepositoryByClass(Preferences::class)->getNew();
            $preferences->set('id', $userId);
        }

        $preferences->set('notificationGrouping', $enabled);
        $em->saveEntity($preferences);
    }

    /**
     * @return string[]
     */
    private function findMentionNoteIdsForUser(string $userId): array
    {
        $notifications = $this->getEntityManager()
            ->getRDBRepositoryByClass(Notification::class)
            ->where([
                Notification::ATTR_USER_ID => $userId,
                Notification::FIELD_TYPE => Notification::TYPE_MENTION_IN_POST,
            ])
            ->find();

        $noteIds = [];

        foreach ($notifications as $notification) {
            $noteId = $notification->get(Notification::ATTR_RELATED_ID);

            if (is_string($noteId)) {
                $noteIds[] = $noteId;
            }
        }

        return $noteIds;
    }

    /**
     * @param RecordCollection<Notification> $collection
     * @return string[]
     */
    private function extractIds(RecordCollection $collection): array
    {
        $ids = [];

        foreach ($collection->getCollection() as $entity) {
            $ids[] = $entity->getId();
        }

        return $ids;
    }

    private function assertThrowsForbidden(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected Forbidden exception was not thrown.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }
    }
}
