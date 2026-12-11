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

namespace tests\integration\Espo\Stream;

use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\ORM\Collection;
use Espo\Tools\Stream\Api\GetNoteReactors;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\RecordService;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\Stream\UserRecordService;
use stdClass;
use tests\integration\Core\BaseTestCase;

class MassNotePreparatorAccessTest extends BaseTestCase
{
    private const string REACTION_LIKE = 'Like';

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testReactionCountsIsolateUserVisibilityAndMatchGetNoteReactors(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Reaction Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Reaction Team B']);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Reaction Visibility Portal']);

        $viewerTeam = $this->createUser([
            User::FIELD_USER_NAME => 'rc-viewer-team',
            'firstName' => 'Team',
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
            Permission::PORTAL => Table::LEVEL_NO,
        ]);

        $viewerOwn = $this->createUser([
            User::FIELD_USER_NAME => 'rc-viewer-own',
            'firstName' => 'Own',
            'lastName' => 'Viewer',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
            Permission::PORTAL => Table::LEVEL_NO,
        ]);

        $viewerNoUserScope = $this->createUser([
            User::FIELD_USER_NAME => 'rc-viewer-no-user',
            'firstName' => 'NoUser',
            'lastName' => 'Viewer',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => false,
            ],
            Permission::PORTAL => Table::LEVEL_NO,
        ]);

        $teammate = $this->createUser([
            User::FIELD_USER_NAME => 'rc-teammate',
            'firstName' => 'Active',
            'lastName' => 'Teammate',
            'teamsIds' => [$teamA->getId()],
        ]);

        $outsider = $this->createUser([
            User::FIELD_USER_NAME => 'rc-outsider',
            'firstName' => 'CrossTeam',
            'lastName' => 'Outsider',
            'teamsIds' => [$teamB->getId()],
        ]);

        /** @var User $inactiveUser */
        $inactiveUser = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => 'rc-inactive-user',
            'firstName' => 'Inactive',
            'lastName' => 'Member',
            'type' => User::TYPE_REGULAR,
            'isActive' => false,
            'teamsIds' => [$teamA->getId()],
        ]);

        /** @var User $superAdmin */
        $superAdmin = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => 'rc-super-admin',
            'firstName' => 'Hidden',
            'lastName' => 'SuperAdmin',
            'type' => User::TYPE_SUPER_ADMIN,
            'isActive' => true,
            'teamsIds' => [$teamA->getId()],
        ]);

        /** @var User $apiUser */
        $apiUser = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => 'rc-api-user',
            'firstName' => 'Hidden',
            'lastName' => 'ApiUser',
            'type' => User::TYPE_API,
            'isActive' => true,
            'teamsIds' => [$teamA->getId()],
        ]);

        $portalReactor = $this->createUser([
            User::FIELD_USER_NAME => 'rc-portal-user',
            'firstName' => 'Hidden',
            'lastName' => 'PortalReactor',
            'portalsIds' => [$portal->getId()],
        ], isPortal: true);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Reaction Isolation Account',
        ], [SaveOption::SILENT => true]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($account)
            ->setPost('Visibility isolated post');
        $em->saveEntity($note, [SaveOption::SILENT => true]);

        $reactors = [
            $viewerTeam,
            $viewerOwn,
            $viewerNoUserScope,
            $teammate,
            $outsider,
            $inactiveUser,
            $superAdmin,
            $apiUser,
            $portalReactor,
        ];

        foreach ($reactors as $reactor) {
            $reaction = $em->getRDBRepositoryByClass(UserReaction::class)->getNew()
                ->setParent($note)
                ->setUser($reactor)
                ->setType(self::REACTION_LIKE);
            $em->saveEntity($reaction);
        }

        // Retired/disallowed reaction type not in availableReactions must be excluded.
        $disallowedReaction = $em->getRDBRepositoryByClass(UserReaction::class)->getNew()
            ->setParent($note)
            ->setUser($viewerTeam)
            ->setType('Smile');
        $em->saveEntity($disallowedReaction);

        // 1. User.read = team (without portalPermission): sees only the 4 active regular users in Team A
        //    ($viewerTeam, $viewerOwn, $viewerNoUserScope, $teammate); excludes outsider, inactive,
        //    super-admin, API, portal, and disallowed reaction type.
        $this->authenticate('rc-viewer-team');

        $teamStreamNote = $this->findNoteById(
            $this->getInjectableFactory()
                ->create(RecordService::class)
                ->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())
                ->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($teamStreamNote);
        $this->assertSame([self::REACTION_LIKE], $teamStreamNote->get('myReactions'));

        $teamCounts = $teamStreamNote->get('reactionCounts');
        $this->assertInstanceOf(stdClass::class, $teamCounts);
        $this->assertSame(4, $teamCounts->{self::REACTION_LIKE} ?? null);
        $this->assertFalse(property_exists($teamCounts, 'Smile'));

        $teamReactorsResponse = $this->getInjectableFactory()
            ->create(GetNoteReactors::class)
            ->process($this->createRequest('GET', routeParams: [
                'id' => $note->getId(),
                'type' => self::REACTION_LIKE,
            ]));
        /** @var stdClass $teamReactorsData */
        $teamReactorsData = json_decode((string) $teamReactorsResponse->getBody());
        $this->assertSame(4, $teamReactorsData->total);
        $this->assertSame($teamReactorsData->total, $teamCounts->{self::REACTION_LIKE});

        $noteRecordService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get(Note::ENTITY_TYPE);
        /** @var Note $teamDirectNote */
        $teamDirectNote = $noteRecordService->read($note->getId(), ReadParams::create())->getEntity();
        $this->assertSame(4, $teamDirectNote->get('reactionCounts')->{self::REACTION_LIKE} ?? null);

        // 2. User.read = own (without portalPermission): sees only self (count = 1), matching GetNoteReactors.
        $this->authenticate('rc-viewer-own');

        $ownStreamNote = $this->findNoteById(
            $this->getInjectableFactory()
                ->create(RecordService::class)
                ->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())
                ->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($ownStreamNote);
        $this->assertSame([self::REACTION_LIKE], $ownStreamNote->get('myReactions'));
        $this->assertSame(1, $ownStreamNote->get('reactionCounts')->{self::REACTION_LIKE} ?? null);

        $ownReactorsResponse = $this->getInjectableFactory()
            ->create(GetNoteReactors::class)
            ->process($this->createRequest('GET', routeParams: [
                'id' => $note->getId(),
                'type' => self::REACTION_LIKE,
            ]));
        /** @var stdClass $ownReactorsData */
        $ownReactorsData = json_decode((string) $ownReactorsResponse->getBody());
        $this->assertSame(1, $ownReactorsData->total);
        $this->assertSame($ownReactorsData->total, $ownStreamNote->get('reactionCounts')->{self::REACTION_LIKE});

        // 3. User scope = false (no User read): counts ONLY self reaction (preserving myReactions/reactionCounts
        //    invariant so UI never renders -1), while excluding all other users (zero leakage).
        $this->authenticate('rc-viewer-no-user');

        $noUserStreamNote = $this->findNoteById(
            $this->getInjectableFactory()
                ->create(RecordService::class)
                ->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())
                ->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($noUserStreamNote);
        $this->assertSame([self::REACTION_LIKE], $noUserStreamNote->get('myReactions'));
        $this->assertEquals((object) [self::REACTION_LIKE => 1], $noUserStreamNote->get('reactionCounts'));

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(GetNoteReactors::class)
                ->process($this->createRequest('GET', routeParams: [
                    'id' => $note->getId(),
                    'type' => self::REACTION_LIKE,
                ])),
            'User without User read scope must not access GetNoteReactors.'
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalUserReactionCountsIsolateOtherPortalAndInternalUsers(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Isolated Reactions Portal']);
        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Portal Reactions Account']);

        $internalUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal-rc-internal',
            'firstName' => 'Internal',
            'lastName' => 'Agent',
        ]);

        $activeAdminUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal-rc-active-admin',
            'firstName' => 'Active',
            'lastName' => 'Admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $deletedInternalUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal-rc-deleted-internal',
            'firstName' => 'Deleted',
            'lastName' => 'Agent',
        ]);

        $apiUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal-rc-api-user',
            'firstName' => 'Api',
            'lastName' => 'User',
            'type' => User::TYPE_API,
        ]);

        $inactiveInternalUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal-rc-inactive-internal',
            'firstName' => 'Inactive',
            'lastName' => 'Agent',
            User::ATTR_IS_ACTIVE => false,
        ]);

        $superAdminUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal-rc-super-admin',
            'firstName' => 'Super',
            'lastName' => 'Admin',
            'type' => User::TYPE_SUPER_ADMIN,
        ]);

        $portalUser1 = $this->createUser([
            User::FIELD_USER_NAME => 'portal-rc-user-1',
            'firstName' => 'Portal',
            'lastName' => 'One',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$account->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $portalUser2 = $this->createUser([
            User::FIELD_USER_NAME => 'portal-rc-user-2',
            'firstName' => 'Portal',
            'lastName' => 'Two',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$account->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal Reaction Case',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        $noteWithSelf = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($case)
            ->setPost('Public post reacted by self, support staff, and isolated users');
        $em->saveEntity($noteWithSelf, [SaveOption::SILENT => true]);

        $noteStaffAndIsolated = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($case)
            ->setPost('Public post reacted by support staff and isolated users');
        $em->saveEntity($noteStaffAndIsolated, [SaveOption::SILENT => true]);

        $noteIsolatedOnly = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($case)
            ->setPost('Public post reacted only by isolated users');
        $em->saveEntity($noteIsolatedOnly, [SaveOption::SILENT => true]);

        $systemUser = $em->getRDBRepositoryByClass(User::class)->getById('system');
        $this->assertNotNull($systemUser);

        foreach ([
            $internalUser,
            $activeAdminUser,
            $deletedInternalUser,
            $apiUser,
            $systemUser,
            $inactiveInternalUser,
            $superAdminUser,
            $portalUser1,
            $portalUser2,
        ] as $reactor) {
            $reaction = $em->getRDBRepositoryByClass(UserReaction::class)->getNew()
                ->setParent($noteWithSelf)
                ->setUser($reactor)
                ->setType(self::REACTION_LIKE);
            $em->saveEntity($reaction);
        }

        foreach ([
            $internalUser,
            $activeAdminUser,
            $deletedInternalUser,
            $apiUser,
            $systemUser,
            $inactiveInternalUser,
            $superAdminUser,
            $portalUser2,
        ] as $reactor) {
            $reaction = $em->getRDBRepositoryByClass(UserReaction::class)->getNew()
                ->setParent($noteStaffAndIsolated)
                ->setUser($reactor)
                ->setType(self::REACTION_LIKE);
            $em->saveEntity($reaction);
        }

        foreach ([
            $deletedInternalUser,
            $apiUser,
            $systemUser,
            $inactiveInternalUser,
            $superAdminUser,
            $portalUser2,
        ] as $reactor) {
            $reaction = $em->getRDBRepositoryByClass(UserReaction::class)->getNew()
                ->setParent($noteIsolatedOnly)
                ->setUser($reactor)
                ->setType(self::REACTION_LIKE);
            $em->saveEntity($reaction);
        }

        // Soft-delete the deletedInternalUser after creating reactions to verify deleted=false filtering.
        $em->removeEntity($deletedInternalUser, [SaveOption::SILENT => true]);

        $this->authenticatePortal('portal-rc-user-1', $portal->getId());

        $collection = $this->getInjectableFactory()
            ->create(RecordService::class)
            ->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())
            ->getCollection();

        // Counts self + active regular + active admin support staff (3), excluding deleted/api/system/portal/inactive/super-admin.
        $foundWithSelf = $this->findNoteById($collection, $noteWithSelf->getId());
        $this->assertNotNull($foundWithSelf);
        $this->assertSame([self::REACTION_LIKE], $foundWithSelf->get('myReactions'));
        $this->assertEquals((object) [self::REACTION_LIKE => 3], $foundWithSelf->get('reactionCounts'));

        // Counts active regular + active admin support staff (2), excluding all isolated types.
        $foundStaffAndIsolated = $this->findNoteById($collection, $noteStaffAndIsolated->getId());
        $this->assertNotNull($foundStaffAndIsolated);
        $this->assertSame([], $foundStaffAndIsolated->get('myReactions'));
        $this->assertEquals((object) [self::REACTION_LIKE => 2], $foundStaffAndIsolated->get('reactionCounts'));

        // Deleted/api/system/other-portal/inactive/super-admin reactions are all invisible to portal user (empty).
        $foundIsolatedOnly = $this->findNoteById($collection, $noteIsolatedOnly->getId());
        $this->assertNotNull($foundIsolatedOnly);
        $this->assertSame([], $foundIsolatedOnly->get('myReactions'));
        $this->assertEquals((object) [], $foundIsolatedOnly->get('reactionCounts'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNoteFieldAclPreventsBackfillingReactions(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            User::FIELD_USER_NAME => 'rc-acl-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser('rc-acl-viewer', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                GlobalRecordService::SCOPE_NAME => true,
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Reaction Field ACL Account',
        ], [SaveOption::SILENT => true]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($account)
            ->setPost('Confidential reaction post');
        $em->saveEntity($note, [SaveOption::SILENT => true]);

        $reaction = $em->getRDBRepositoryByClass(UserReaction::class)->getNew()
            ->setParent($note)
            ->setUser($viewer)
            ->setType(self::REACTION_LIKE);
        $em->saveEntity($reaction);

        $adminReaction = $em->getRDBRepositoryByClass(UserReaction::class)->getNew()
            ->setParent($note)
            ->setUser($admin)
            ->setType(self::REACTION_LIKE);
        $em->saveEntity($adminReaction);

        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $streamService->followEntity($account, $viewer->getId());

        // 1. Note.post = false via mandatory scopeFieldLevel: neither myReactions nor reactionCounts backfilled.
        $this->getMetadata()->set('app', 'acl', [
            'mandatory' => [
                'scopeFieldLevel' => [
                    Note::ENTITY_TYPE => [
                        Note::FIELD_POST => false,
                    ],
                ],
            ],
        ]);
        $this->getMetadata()->save();

        try {
            // Admin positive control.
            $this->auth(userName: 'rc-acl-admin');
            $this->reCreateApplication(reuse: true);

            $adminFound = $this->findNoteById(
                $this->getInjectableFactory()
                    ->create(RecordService::class)
                    ->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())
                    ->getCollection(),
                $note->getId()
            );
            $this->assertNotNull($adminFound);
            $this->assertSame('Confidential reaction post', $adminFound->getPost());
            $this->assertSame([self::REACTION_LIKE], $adminFound->get('myReactions'));
            $this->assertSame(2, $adminFound->get('reactionCounts')->{self::REACTION_LIKE} ?? null);

            // Restricted viewer across RecordService, GlobalRecordService, UserRecordService, direct Note read,
            // and direct MassNotePreparator with pre-populated stale values.
            $this->auth(userName: 'rc-acl-viewer');
            $this->reCreateApplication(reuse: true);

            $recordFound = $this->findNoteById(
                $this->getInjectableFactory()
                    ->create(RecordService::class)
                    ->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())
                    ->getCollection(),
                $note->getId()
            );
            $this->assertNotNull($recordFound);
            $this->assertNull($recordFound->getPost());
            $this->assertFalse($recordFound->has('myReactions'));
            $this->assertFalse($recordFound->has('reactionCounts'));

            $globalFound = $this->findNoteById(
                $this->getInjectableFactory()
                    ->create(GlobalRecordService::class)
                    ->find(SearchParams::create()->withMaxSize(20))
                    ->getCollection(),
                $note->getId()
            );
            $this->assertNotNull($globalFound);
            $this->assertNull($globalFound->getPost());
            $this->assertFalse($globalFound->has('myReactions'));
            $this->assertFalse($globalFound->has('reactionCounts'));

            $userStreamFound = $this->findNoteById(
                $this->getInjectableFactory()
                    ->create(UserRecordService::class)
                    ->find(null, SearchParams::create()->withMaxSize(20))
                    ->getCollection(),
                $note->getId()
            );
            $this->assertNotNull($userStreamFound);
            $this->assertNull($userStreamFound->getPost());
            $this->assertFalse($userStreamFound->has('myReactions'));
            $this->assertFalse($userStreamFound->has('reactionCounts'));

            $noteRecordService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get(Note::ENTITY_TYPE);
            /** @var Note $directNote */
            $directNote = $noteRecordService->read($note->getId(), ReadParams::create())->getEntity();
            $this->assertNull($directNote->getPost());
            $this->assertFalse($directNote->has('myReactions'));
            $this->assertFalse($directNote->has('reactionCounts'));

            $staleNote = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getById($note->getId());
            $this->assertNotNull($staleNote);
            $staleNote->set('myReactions', [self::REACTION_LIKE]);
            $staleNote->set('reactionCounts', [self::REACTION_LIKE => 99]);

            $this->getInjectableFactory()->create(MassNotePreparator::class)->prepare([$staleNote]);
            $this->assertFalse($staleNote->has('myReactions'));
            $this->assertFalse($staleNote->has('reactionCounts'));
        } finally {
            $this->auth(userName: 'admin');
            $this->reCreateApplication(reuse: true);
            $this->getMetadata()->delete('app', 'acl', ['mandatory.scopeFieldLevel.Note']);
            $this->getMetadata()->save();
        }

        // 2. Note.reactionCounts = false: myReactions still populated, reactionCounts omitted.
        $this->getMetadata()->set('app', 'acl', [
            'mandatory' => [
                'scopeFieldLevel' => [
                    Note::ENTITY_TYPE => [
                        'reactionCounts' => false,
                    ],
                ],
            ],
        ]);
        $this->getMetadata()->save();

        try {
            $this->auth(userName: 'rc-acl-viewer');
            $this->reCreateApplication(reuse: true);

            $recordFound = $this->findNoteById(
                $this->getInjectableFactory()
                    ->create(RecordService::class)
                    ->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())
                    ->getCollection(),
                $note->getId()
            );
            $this->assertNotNull($recordFound);
            $this->assertSame('Confidential reaction post', $recordFound->getPost());
            $this->assertSame([self::REACTION_LIKE], $recordFound->get('myReactions'));
            $this->assertFalse($recordFound->has('reactionCounts'));
            $this->assertNull($recordFound->get('reactionCounts'));

            $noteRecordService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get(Note::ENTITY_TYPE);
            /** @var Note $directNote */
            $directNote = $noteRecordService->read($note->getId(), ReadParams::create())->getEntity();
            $this->assertSame([self::REACTION_LIKE], $directNote->get('myReactions'));
            $this->assertFalse($directNote->has('reactionCounts'));
        } finally {
            $this->auth(userName: 'admin');
            $this->reCreateApplication(reuse: true);
            $this->getMetadata()->delete('app', 'acl', ['mandatory.scopeFieldLevel.Note']);
            $this->getMetadata()->save();
        }

        // 3. Note.myReactions = false: reactionCounts still populated, myReactions omitted.
        $this->getMetadata()->set('app', 'acl', [
            'mandatory' => [
                'scopeFieldLevel' => [
                    Note::ENTITY_TYPE => [
                        'myReactions' => false,
                    ],
                ],
            ],
        ]);
        $this->getMetadata()->save();

        try {
            $this->auth(userName: 'rc-acl-viewer');
            $this->reCreateApplication(reuse: true);

            $recordFound = $this->findNoteById(
                $this->getInjectableFactory()
                    ->create(RecordService::class)
                    ->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())
                    ->getCollection(),
                $note->getId()
            );
            $this->assertNotNull($recordFound);
            $this->assertSame('Confidential reaction post', $recordFound->getPost());
            $this->assertFalse($recordFound->has('myReactions'));
            $this->assertNull($recordFound->get('myReactions'));
            $this->assertSame(2, $recordFound->get('reactionCounts')->{self::REACTION_LIKE} ?? null);
        } finally {
            $this->auth(userName: 'admin');
            $this->reCreateApplication(reuse: true);
            $this->getMetadata()->delete('app', 'acl', ['mandatory.scopeFieldLevel.Note']);
            $this->getMetadata()->save();
        }
    }

    /**
     * @param Collection<Note> $collection
     */
    private function findNoteById(Collection $collection, string $id): ?Note
    {
        foreach ($collection as $note) {
            if ($note->getId() === $id) {
                return $note;
            }
        }

        return null;
    }

    private function authenticatePortal(string $userName, string $portalId): void
    {
        $this->auth(
            userName: $userName,
            portalId: $portalId,
        );

        $app = $this->createApplication(
            portalId: $portalId,
            reuse: true,
        );

        $this->setApplication($app);
    }

    private function assertForbidden(callable $callback, string $message): void
    {
        try {
            $callback();
        } catch (Forbidden) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail($message . ' (Expected Forbidden, but no Forbidden was thrown.)');
    }
}
