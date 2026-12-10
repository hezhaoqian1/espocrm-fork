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

use Espo\Classes\Acl\User\AccessChecker as UserAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\DateTime;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\StreamSubscription;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\Tools\Stream\UserRecordService;
use Espo\Tools\UserReaction\ReactionStreamService;
use tests\integration\Core\BaseTestCase;

class UserStreamAccessTest extends BaseTestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCrossUserStreamEnforcesRequesterAcl(): void
    {
        $em = $this->getEntityManager();

        $otherTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Secret Team']);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Customer Portal']);

        $admin = $this->createUser([
            'userName' => 'stream-admin',
            'type' => User::TYPE_ADMIN,
            'teamsIds' => [$otherTeam->getId()],
        ]);

        $otherUser = $this->createUser([
            'userName' => 'other-sender',
            'teamsIds' => [$otherTeam->getId()],
        ]);

        $viewer = $this->createUser([
            'userName' => 'viewer',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
            'portalPermission' => Table::LEVEL_NO,
        ]);

        $privateAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Admin Private Account',
            'assignedUserId' => $admin->getId(),
        ]);

        $sharedAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Viewer Account',
            'assignedUserId' => $viewer->getId(),
        ]);

        $privateOpportunity = $this->createRecordSilently(Opportunity::ENTITY_TYPE, [
            'name' => 'Secret Deal',
            'assignedUserId' => $admin->getId(),
        ]);

        $this->subscribeUser($admin, $privateAccount);
        $this->subscribeUser($admin, $sharedAccount);

        $privateAccountNote = $this->createPost($privateAccount, 'Private account secret', $admin->getId());
        $sharedAccountNote = $this->createPost($sharedAccount, 'Shared account update', $admin->getId());

        $privateRelatedNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $privateRelatedNote
            ->setType(Note::TYPE_CREATE_RELATED)
            ->setParent($sharedAccount)
            ->setRelated($privateOpportunity)
            ->setUsersIds([$admin->getId()]);
        $em->saveEntity($privateRelatedNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        // Private DM to admin from otherUser
        $adminPrivateDm = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $adminPrivateDm
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_USERS)
            ->setUsersIds([$admin->getId()])
            ->setPost('Direct message to admin only');
        $em->saveEntity($adminPrivateDm, [SaveOption::CREATED_BY_ID => $otherUser->getId()]);

        // Admin self-only note
        $adminSelfNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $adminSelfNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_SELF)
            ->setPost('Admin private scratchpad');
        $em->saveEntity($adminSelfNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        // Post to otherTeam (viewer is not a member)
        $otherTeamPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $otherTeamPost
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_TEAMS)
            ->setTeamsIds([$otherTeam->getId()])
            ->setPost('Secret team announcement');
        $em->saveEntity($otherTeamPost, [SaveOption::CREATED_BY_ID => $otherUser->getId()]);

        // Portal post (viewer has portalPermission = no)
        $portalPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $portalPost
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_PORTALS)
            ->set('portalsIds', [$portal->getId()])
            ->setPost('Portal announcement');
        $em->saveEntity($portalPost, [SaveOption::CREATED_BY_ID => $otherUser->getId()]);

        // Global post (accessible to internal users)
        $globalPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $globalPost
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_ALL)
            ->set('isGlobal', true)
            ->setPost('Company-wide post');
        $em->saveEntity($globalPost, [SaveOption::CREATED_BY_ID => $otherUser->getId()]);

        $this->authenticate('viewer');

        $service = $this->getInjectableFactory()->create(UserRecordService::class);

        $ids = $this->extractIds(
            $service->find($admin->getId(), SearchParams::create()->withMaxSize(50))
        );

        $this->assertContains($sharedAccountNote->getId(), $ids);
        $this->assertContains($globalPost->getId(), $ids);

        $this->assertNotContains($privateAccountNote->getId(), $ids, 'Private account note leaked.');
        $this->assertNotContains($privateRelatedNote->getId(), $ids, 'Private related entity note leaked.');
        $this->assertNotContains($adminPrivateDm->getId(), $ids, 'Private DM to target user leaked.');
        $this->assertNotContains($adminSelfNote->getId(), $ids, 'Target user self-note leaked.');
        $this->assertNotContains($otherTeamPost->getId(), $ids, 'Other team post leaked.');
        $this->assertNotContains($portalPost->getId(), $ids, 'Portal post leaked without portalPermission.');

        // Also check primaryFilter='posts' (GET User/:id/posts)
        $postIds = $this->extractIds(
            $service->find(
                $admin->getId(),
                SearchParams::create()->withPrimaryFilter('posts')->withMaxSize(50)
            )
        );

        $this->assertContains($sharedAccountNote->getId(), $postIds);
        $this->assertContains($globalPost->getId(), $postIds);
        $this->assertNotContains($privateAccountNote->getId(), $postIds);
        $this->assertNotContains($adminPrivateDm->getId(), $postIds);
        $this->assertNotContains($adminSelfNote->getId(), $postIds);
        $this->assertNotContains($otherTeamPost->getId(), $postIds);
        $this->assertNotContains($portalPost->getId(), $postIds);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCrossUserStreamAndOwnApplyRequesterFieldRedaction(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'field-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser([
            'userName' => 'field-viewer',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Opportunity::FIELD_AMOUNT => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $opportunity = $this->createRecordSilently(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Big Deal',
            Opportunity::FIELD_AMOUNT => 50000,
            Opportunity::FIELD_AMOUNT . 'Currency' => 'USD',
            'assignedUserId' => $viewer->getId(),
        ]);

        $this->subscribeUser($admin, $opportunity);

        $updateNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $updateNote
            ->setType(Note::TYPE_UPDATE)
            ->setParent($opportunity)
            ->setData([
                'fields' => [Opportunity::FIELD_AMOUNT, Field::NAME],
                'attributes' => [
                    'was' => [
                        Opportunity::FIELD_AMOUNT => 50000,
                        Opportunity::FIELD_AMOUNT . 'Currency' => 'USD',
                        Field::NAME => 'Old Deal',
                    ],
                    'became' => [
                        Opportunity::FIELD_AMOUNT => 99000,
                        Opportunity::FIELD_AMOUNT . 'Currency' => 'USD',
                        Field::NAME => 'Big Deal',
                    ],
                ],
            ]);
        $em->saveEntity($updateNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        $this->authenticate('field-viewer');
        $service = $this->getInjectableFactory()->create(UserRecordService::class);

        foreach ([
            $service->find($admin->getId(), SearchParams::create()->withMaxSize(50)),
            $service->findOwn($admin->getId(), SearchParams::create()->withMaxSize(50)),
        ] as $collection) {
            $found = null;

            foreach ($collection->getCollection() as $note) {
                if ($note->getId() === $updateNote->getId()) {
                    $found = $note;
                }
            }

            $this->assertNotNull($found);

            $data = $found->getData();
            $this->assertNotContains(Opportunity::FIELD_AMOUNT, $data->fields ?? []);
            $this->assertObjectNotHasProperty(Opportunity::FIELD_AMOUNT, $data->attributes->was ?? (object) []);
            $this->assertObjectNotHasProperty(Opportunity::FIELD_AMOUNT, $data->attributes->became ?? (object) []);
        }
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCrossUserFindOwnEnforcesAclAndBlocksNonStreamAuditNotes(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'own-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser([
            'userName' => 'own-viewer',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $privateAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Private',
            'assignedUserId' => $admin->getId(),
        ]);
        $sharedAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Shared',
            'assignedUserId' => $viewer->getId(),
        ]);

        $privateNote = $this->createPost($privateAccount, 'Private post', $admin->getId());
        $sharedNote = $this->createPost($sharedAccount, 'Shared post', $admin->getId());

        // Non-stream audit Update note on User
        $userAuditNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $userAuditNote
            ->setType(Note::TYPE_UPDATE)
            ->setParent($admin)
            ->setData(['fields' => ['emailAddress']]);
        $em->saveEntity($userAuditNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        // Non-stream audit Update note on Role
        $role = $em->createEntity(Role::ENTITY_TYPE, ['name' => 'Secret Role']);
        $roleAuditNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $roleAuditNote
            ->setType(Note::TYPE_UPDATE)
            ->setParent($role)
            ->setData(['fields' => ['name']]);
        $em->saveEntity($roleAuditNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        // Admin self-only note
        $selfNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $selfNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_SELF)
            ->setPost('Admin private note');
        $em->saveEntity($selfNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        $this->authenticate('own-viewer');
        $service = $this->getInjectableFactory()->create(UserRecordService::class);

        $ids = $this->extractIds(
            $service->findOwn($admin->getId(), SearchParams::create()->withMaxSize(50))
        );

        $this->assertContains($sharedNote->getId(), $ids);
        $this->assertNotContains($privateNote->getId(), $ids);
        $this->assertNotContains($userAuditNote->getId(), $ids);
        $this->assertNotContains($roleAuditNote->getId(), $ids);
        $this->assertNotContains($selfNote->getId(), $ids);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testTargetUserRestrictions(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Restricted Portal']);

        $superAdmin = $this->createUser([
            'userName' => 'super-target',
            'type' => User::TYPE_SUPER_ADMIN,
        ]);

        $regularAdmin = $this->createUser([
            'userName' => 'regular-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $inactiveUser = $this->createUser([
            'userName' => 'inactive-target',
            'isActive' => false,
        ]);

        $apiUser = $this->createUser([
            'userName' => 'api-target',
            'type' => User::TYPE_API,
        ]);

        $portalUser = $this->createUser([
            'userName' => 'portal-target',
            'portalsIds' => [$portal->getId()],
        ], [], isPortal: true);

        $regularTarget = $this->createUser([
            'userName' => 'regular-target',
        ]);

        $this->createUser([
            'userName' => 'viewer-all',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
            'portalPermission' => Table::LEVEL_NO,
        ]);

        $this->createUser([
            'userName' => 'viewer-own-user',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        // Regular user with userPermission=all cannot access system, super-admin, inactive, api, or portal user
        $this->authenticate('viewer-all');
        $service = $this->getInjectableFactory()->create(UserRecordService::class);

        foreach ([
            'system',
            $superAdmin->getId(),
            $inactiveUser->getId(),
            $apiUser->getId(),
            $portalUser->getId(),
        ] as $targetId) {
            $this->assertThrowsForbidden(fn () => $service->find($targetId, SearchParams::create()->withMaxSize(10)));
            $this->assertThrowsForbidden(fn () => $service->findOwn($targetId, SearchParams::create()->withMaxSize(10)));
        }

        // Regular admin cannot access system or super-admin stream/own
        $this->authenticate('regular-admin');
        $adminService = $this->getInjectableFactory()->create(UserRecordService::class);
        $this->assertThrowsForbidden(fn () => $adminService->find('system', SearchParams::create()->withMaxSize(10)));
        $this->assertThrowsForbidden(fn () => $adminService->findOwn('system', SearchParams::create()->withMaxSize(10)));
        $this->assertThrowsForbidden(fn () => $adminService->find($superAdmin->getId(), SearchParams::create()->withMaxSize(10)));
        $this->assertThrowsForbidden(fn () => $adminService->findOwn($superAdmin->getId(), SearchParams::create()->withMaxSize(10)));

        // User with User.read=own cannot access another regular user even with userPermission=all
        $this->authenticate('viewer-own-user');
        $ownService = $this->getInjectableFactory()->create(UserRecordService::class);
        $this->assertThrowsForbidden(fn () => $ownService->find($regularTarget->getId(), SearchParams::create()->withMaxSize(10)));
        $this->assertThrowsForbidden(fn () => $ownService->findOwn($regularTarget->getId(), SearchParams::create()->withMaxSize(10)));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSelfFindOwnEnforcesRevokedAccessAndPortalInternal(): void
    {
        $em = $this->getEntityManager();

        $otherUser = $this->createUser(['userName' => 'reassigned-owner']);
        $user = $this->createUser([
            'userName' => 'revoked-self',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $account = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Reassigned Account',
            'assignedUserId' => $user->getId(),
        ]);

        $ownPost = $this->createPost($account, 'Created before losing access', $user->getId());

        // Revoke access by reassigning account to otherUser
        $account->set('assignedUserId', $otherUser->getId());
        $em->saveEntity($account, [SaveOption::SILENT => true]);

        $this->authenticate('revoked-self');
        $service = $this->getInjectableFactory()->create(UserRecordService::class);

        $ids = $this->extractIds($service->findOwn($user->getId(), SearchParams::create()->withMaxSize(50)));
        $this->assertNotContains($ownPost->getId(), $ids, 'Revoked-access note leaked in self findOwn.');

        // Portal self findOwn must not expose internal notes
        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Self Portal']);
        $portalUser = $this->createUser([
            'userName' => 'portal-self',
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
            'name' => 'Portal Case',
        ], [
            SaveOption::CREATED_BY_ID => $portalUser->getId(),
            SaveOption::SILENT => true,
        ]);

        $publicNote = $this->createPost($case, 'Public portal note', $portalUser->getId());

        $internalNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $internalNote
            ->setType(Note::TYPE_POST)
            ->setParent($case)
            ->setPost('Internal secret note')
            ->setIsInternal(true);
        $em->saveEntity($internalNote, [SaveOption::CREATED_BY_ID => $portalUser->getId()]);

        $this->auth(userName: 'portal-self', portalId: $portal->getId());
        $app = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($app);

        $portalService = $this->getInjectableFactory()->create(UserRecordService::class);
        $portalOwnIds = $this->extractIds(
            $portalService->findOwn($portalUser->getId(), SearchParams::create()->withMaxSize(50))
        );

        $this->assertContains($publicNote->getId(), $portalOwnIds);
        $this->assertNotContains($internalNote->getId(), $portalOwnIds);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalUserCannotBypassIsolationViaBaselineRole(): void
    {
        $em = $this->getEntityManager();

        $baselineRole = $em->createEntity(Role::ENTITY_TYPE, [
            'name' => 'Baseline All User Perm',
            'userPermission' => Table::LEVEL_ALL,
            'userCalendarPermission' => Table::LEVEL_ALL,
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('baselineRoleId', $baselineRole->getId());
        $configWriter->save();

        try {
            $admin = $this->createUser([
                'userName' => 'portal-victim-admin',
                'type' => User::TYPE_ADMIN,
            ]);

            $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Isolated Portal']);
            $portalUser = $this->createUser([
                'userName' => 'portal-attacker',
                'portalsIds' => [$portal->getId()],
            ], [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_OWN,
                        Table::ACTION_STREAM => Table::LEVEL_OWN,
                    ],
                ],
            ], isPortal: true);

            // Also verify DefaultRoleListProvider independently blocks baselineRoleId for portal users
            // when evaluated via internal AclManager (even outside Portal\AclManager).
            $fetchedPortalUser = $em->getRDBRepositoryByClass(User::class)->getById($portalUser->getId());
            $this->assertNotNull($fetchedPortalUser);
            $internalAclManager = $this->getContainer()->getByClass(AclManager::class);
            $this->assertFalse($internalAclManager->checkUserPermission($fetchedPortalUser, $admin, Permission::USER));
            $this->assertFalse($internalAclManager->checkUserPermission($fetchedPortalUser, $admin, Permission::USER_CALENDAR));

            $this->auth(userName: 'portal-attacker', portalId: $portal->getId());
            $app = $this->createApplication(portalId: $portal->getId(), reuse: true);
            $this->setApplication($app);

            $acl = $this->getContainer()->getByClass(Acl::class);

            $this->assertFalse($acl->checkUserPermission($admin, Permission::USER));
            $this->assertFalse($acl->checkUserPermission($admin, Permission::USER_CALENDAR));
            $this->assertTrue($acl->checkUserPermission($portalUser, Permission::USER));

            $service = $this->getInjectableFactory()->create(UserRecordService::class);

            $this->assertThrowsForbidden(fn () => $service->find($admin->getId(), SearchParams::create()->withMaxSize(10)));
            $this->assertThrowsForbidden(fn () => $service->findOwn($admin->getId(), SearchParams::create()->withMaxSize(10)));
            $this->assertThrowsForbidden(fn () => $service->findOwn('system', SearchParams::create()->withMaxSize(10)));

            // Portal user's own stream still works
            $ownStream = $service->find(null, SearchParams::create()->withMaxSize(10));
            $this->assertInstanceOf(RecordCollection::class, $ownStream);
        } finally {
            $configWriter->set('baselineRoleId', null);
            $configWriter->save();
        }
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testReactionStreamServiceDoesNotLeakUnauthorizedNotes(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'react-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser([
            'userName' => 'react-viewer',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $privateAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'React Private',
            'assignedUserId' => $admin->getId(),
        ]);
        $sharedAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'React Shared',
            'assignedUserId' => $viewer->getId(),
        ]);

        $this->subscribeUser($admin, $privateAccount);
        $this->subscribeUser($admin, $sharedAccount);

        // Create shared notes first and private note last so privateNote has the highest number
        $sharedNote1 = $this->createPost($sharedAccount, 'Shared react post 1', $admin->getId());
        $sharedNote2 = $this->createPost($sharedAccount, 'Shared react post 2', $admin->getId());
        $privateNote = $this->createPost($privateAccount, 'Private react post', $admin->getId());

        $before = DateTime::createNow()->modify('-5 minutes');

        foreach ([$sharedNote1, $sharedNote2, $privateNote] as $note) {
            $em->createEntity(UserReaction::ENTITY_TYPE, [
                'parentType' => Note::ENTITY_TYPE,
                'parentId' => $note->getId(),
                'userId' => $admin->getId(),
                'type' => 'Like',
            ]);
        }

        $this->authenticate('react-viewer');
        $reactionService = $this->getInjectableFactory()->create(ReactionStreamService::class);

        $updates = $reactionService->getReactionUpdates(
            $before,
            [$privateNote->getId(), $sharedNote1->getId(), $sharedNote2->getId()],
            $admin->getId()
        );

        $updatedIds = array_map(fn ($item) => $item->id, $updates);
        $this->assertContains($sharedNote1->getId(), $updatedIds);
        $this->assertContains($sharedNote2->getId(), $updatedIds);
        $this->assertNotContains($privateNote->getId(), $updatedIds);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCrossUserPaginationUnderFiltering(): void
    {
        $admin = $this->createUser([
            'userName' => 'page-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser([
            'userName' => 'page-viewer',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $privateAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Page Private',
            'assignedUserId' => $admin->getId(),
        ]);
        $sharedAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Page Shared',
            'assignedUserId' => $viewer->getId(),
        ]);

        $this->subscribeUser($admin, $privateAccount);
        $this->subscribeUser($admin, $sharedAccount);

        $sharedNotes = [];
        for ($i = 0; $i < 3; $i++) {
            $sharedNotes[] = $this->createPost($sharedAccount, "Shared #{$i}", $admin->getId());
        }

        // Create 25 newer private notes (> FILTER_BATCH_MIN_SIZE = 20) so batch 0 is 100% filtered
        // and the cursor loop (number < $lastNumber) must run multiple iterations.
        for ($i = 0; $i < 25; $i++) {
            $this->createPost($privateAccount, "Private #{$i}", $admin->getId());
        }

        $this->authenticate('page-viewer');
        $service = $this->getInjectableFactory()->create(UserRecordService::class);

        $page1 = $service->find($admin->getId(), SearchParams::create()->withOffset(0)->withMaxSize(2));
        $page1Ids = $this->extractIds($page1);

        $this->assertCount(2, $page1Ids);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $page1->getTotal());
        $this->assertSame([$sharedNotes[2]->getId(), $sharedNotes[1]->getId()], $page1Ids);

        $page2 = $service->find($admin->getId(), SearchParams::create()->withOffset(2)->withMaxSize(2));
        $page2Ids = $this->extractIds($page2);

        $this->assertCount(1, $page2Ids);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $page2->getTotal());
        $this->assertSame([$sharedNotes[0]->getId()], $page2Ids);

        // Negative offset must clamp to 0 instead of slicing from end
        $negPage = $service->find($admin->getId(), SearchParams::create()->withOffset(-5)->withMaxSize(2));
        $this->assertSame([$sharedNotes[2]->getId(), $sharedNotes[1]->getId()], $this->extractIds($negPage));

        // Negative maxSize must clamp to 0 cleanly without SQL error or slicing from end
        $negMaxFiltered = $service->find($admin->getId(), SearchParams::create()->withOffset(0)->withMaxSize(-5));
        $this->assertCount(0, $this->extractIds($negMaxFiltered));

        $this->authenticate('page-admin');
        $adminService = $this->getInjectableFactory()->create(UserRecordService::class);
        $negMaxUnfiltered = $adminService->find(null, SearchParams::create()->withOffset(0)->withMaxSize(-5));
        $this->assertCount(0, $this->extractIds($negMaxUnfiltered));

        // Unbounded maxSize === null with offset > 0 slices cleanly (exact comparison against offset=0)
        $allIds = $this->extractIds($adminService->find(null, SearchParams::create()->withOffset(0)->withMaxSize(null)));
        $offsetOnlyIds = $this->extractIds($adminService->find(null, SearchParams::create()->withOffset(1)->withMaxSize(null)));
        $this->assertSame(array_slice($allIds, 1), $offsetOnlyIds);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testActionStreamEnforcedIndependentlyOfRead(): void
    {
        $admin = $this->createUser([
            'userName' => 'stream-flag-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        // Case 1: Account.read = ALL, Account.stream = NO (scope-level stream deny)
        $viewerNoStream = $this->createUser([
            'userName' => 'read-yes-stream-no',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        // Case 2: Account.read = ALL, Account.stream = OWN (not in SQL ignore list;
        // proves entity-level tryCheck($parent, ACTION_STREAM) in checkNoteAccess() directly!)
        $viewerOwnStream = $this->createUser([
            'userName' => 'read-all-stream-own',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $adminAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Readable Non-Owned Stream Account',
            'assignedUserId' => $admin->getId(),
        ]);

        $viewerOwnAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Viewer Owned Stream Account',
            'assignedUserId' => $viewerOwnStream->getId(),
        ]);

        $this->subscribeUser($admin, $adminAccount);
        $this->subscribeUser($admin, $viewerOwnAccount);
        $adminAccountNote = $this->createPost($adminAccount, 'Should be blocked by stream=no/own', $admin->getId());
        $viewerOwnAccountNote = $this->createPost($viewerOwnAccount, 'Allowed for read-all-stream-own', $admin->getId());

        $this->authenticate('read-yes-stream-no');
        $serviceNoStream = $this->getInjectableFactory()->create(UserRecordService::class);

        $this->assertNotContains(
            $adminAccountNote->getId(),
            $this->extractIds($serviceNoStream->find($admin->getId(), SearchParams::create()->withMaxSize(20))),
            'Account.stream=no was bypassed in cross-user find().'
        );
        $this->assertNotContains(
            $adminAccountNote->getId(),
            $this->extractIds($serviceNoStream->findOwn($admin->getId(), SearchParams::create()->withMaxSize(20))),
            'Account.stream=no was bypassed in cross-user findOwn().'
        );

        $this->authenticate('read-all-stream-own');
        $serviceOwnStream = $this->getInjectableFactory()->create(UserRecordService::class);

        $findIds = $this->extractIds($serviceOwnStream->find($admin->getId(), SearchParams::create()->withMaxSize(20)));
        $findOwnIds = $this->extractIds($serviceOwnStream->findOwn($admin->getId(), SearchParams::create()->withMaxSize(20)));

        $this->assertContains($viewerOwnAccountNote->getId(), $findIds);
        $this->assertNotContains(
            $adminAccountNote->getId(),
            $findIds,
            'Entity-level Account.stream=own was bypassed in cross-user find().'
        );
        $this->assertContains($viewerOwnAccountNote->getId(), $findOwnIds);
        $this->assertNotContains(
            $adminAccountNote->getId(),
            $findOwnIds,
            'Entity-level Account.stream=own was bypassed in cross-user findOwn().'
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSuperParentStreamRespectsParentAcl(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'sp-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser([
            'userName' => 'sp-viewer',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $sharedAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Shared SuperParent Account',
            'assignedUserId' => $viewer->getId(),
        ]);

        $privateOpp = $this->createRecordSilently(Opportunity::ENTITY_TYPE, [
            'name' => 'Admin Secret Opportunity',
            'accountId' => $sharedAccount->getId(),
            'assignedUserId' => $admin->getId(),
        ]);

        $sharedOpp = $this->createRecordSilently(Opportunity::ENTITY_TYPE, [
            'name' => 'Viewer Shared Opportunity',
            'accountId' => $sharedAccount->getId(),
            'assignedUserId' => $viewer->getId(),
        ]);

        // Admin follows only the sharedAccount (superParent); Opportunity notes appear via superParent query.
        $this->subscribeUser($admin, $sharedAccount);

        $privateOppNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $privateOppNote
            ->setType(Note::TYPE_CREATE)
            ->setParent($privateOpp)
            ->setSuperParent($sharedAccount)
            ->setData(['statusField' => 'stage', 'statusValue' => 'Prospecting']);
        $em->saveEntity($privateOppNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        $sharedOppNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $sharedOppNote
            ->setType(Note::TYPE_CREATE)
            ->setParent($sharedOpp)
            ->setSuperParent($sharedAccount)
            ->setData(['statusField' => 'stage', 'statusValue' => 'Prospecting']);
        $em->saveEntity($sharedOppNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        $this->authenticate('sp-viewer');
        $service = $this->getInjectableFactory()->create(UserRecordService::class);
        $ids = $this->extractIds($service->find($admin->getId(), SearchParams::create()->withMaxSize(50)));

        $this->assertContains($sharedOppNote->getId(), $ids);
        $this->assertNotContains(
            $privateOppNote->getId(),
            $ids,
            'Private Opportunity note leaked via shared Account superParent subscription.'
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCrossUserStandaloneSqlPushdownPreventsFalseTruncation(): void
    {
        $em = $this->getEntityManager();
        $targetTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Target Only Team']);
        $viewerTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Viewer Only Team']);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Pushdown Portal']);

        $admin = $this->createUser([
            'userName' => 'pushdown-admin',
            'type' => User::TYPE_ADMIN,
            'teamsIds' => [$targetTeam->getId()],
        ]);

        $thirdParty = $this->createUser([
            'userName' => 'pushdown-carol',
        ]);

        $viewer = $this->createUser([
            'userName' => 'pushdown-viewer',
            'teamsIds' => [$viewerTeam->getId()],
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
            'portalPermission' => Table::LEVEL_NO,
        ]);

        $sharedAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Pushdown Shared Account',
            'assignedUserId' => $viewer->getId(),
        ]);
        $this->subscribeUser($admin, $sharedAccount);

        // Create an older accessible note FIRST.
        $sharedNote = $this->createPost($sharedAccount, 'Older accessible note', $admin->getId());

        // Mass-insert 1,050 newer private self-notes for $admin (> 50 * 20 = 1,000 max PHP-filtered scan).
        // Without SQL pushdown on standalone branches, find(..., maxSize=5) and findOwn(..., maxSize=5)
        // exhaust ITERATION_LIMIT and falsely return [] with TOTAL_HAS_NO_MORE.
        $collection = new EntityCollection();
        for ($i = 0; $i < 1050; $i++) {
            $n = $em->getRDBRepositoryByClass(Note::class)->getNew();
            $n->set([
                'id' => sprintf('pushdownself%05d', $i),
                'type' => Note::TYPE_POST,
                'targetType' => Note::TARGET_SELF,
                'post' => "Private self note #{$i}",
                'createdById' => $admin->getId(),
                'isGlobal' => false,
                'isInternal' => false,
            ]);
            $collection[] = $n;
        }
        $em->getMapper()->massInsert($collection);

        // Legitimate standalone posts that SQL pushdown MUST preserve:
        // 1. Global post by $admin
        $globalNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $globalNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_ALL)
            ->set('isGlobal', true)
            ->setPost('Global announcement by admin');
        $em->saveEntity($globalNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        // 2. DM from $admin to $viewer
        $dmToViewer = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $dmToViewer
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_USERS)
            ->setUsersIds([$viewer->getId()])
            ->setPost('Direct message to viewer');
        $em->saveEntity($dmToViewer, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        // 3. Third-party multi-team post targeting BOTH [$targetTeam, $viewerTeam] (disjoint team memberships!)
        $multiTeamNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $multiTeamNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_TEAMS)
            ->setTeamsIds([$targetTeam->getId(), $viewerTeam->getId()])
            ->setPost('Multi-team post targeting both targetTeam and viewerTeam');
        $em->saveEntity($multiTeamNote, [SaveOption::CREATED_BY_ID => $thirdParty->getId()]);

        // 4. Portal post authored by $viewer even though $viewer now has portalPermission = NO
        $viewerAuthoredPortalNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $viewerAuthoredPortalNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_PORTALS)
            ->set('portalsIds', [$portal->getId()])
            ->setPost('Viewer authored portal post');
        $em->saveEntity($viewerAuthoredPortalNote, [SaveOption::CREATED_BY_ID => $viewer->getId()]);

        $this->authenticate('pushdown-viewer');
        $service = $this->getInjectableFactory()->create(UserRecordService::class);
        $result = $service->find($admin->getId(), SearchParams::create()->withMaxSize(10));
        $ids = $this->extractIds($result);

        $this->assertContains($sharedNote->getId(), $ids, 'Shared note falsely truncated by 1,050 private self notes.');
        $this->assertContains($globalNote->getId(), $ids);
        $this->assertContains($dmToViewer->getId(), $ids);
        $this->assertContains($multiTeamNote->getId(), $ids, 'Legitimate multi-team post dropped by SQL pushdown.');
        $this->assertContains($viewerAuthoredPortalNote->getId(), $ids, 'Viewer-authored portal post dropped by SQL pushdown.');
        $this->assertNotContains('pushdownself00000', $ids);

        // Cross-user findOwn() must ALSO survive 1,050 private self notes without false truncation
        $findOwnIds = $this->extractIds($service->findOwn($admin->getId(), SearchParams::create()->withMaxSize(10)));
        $this->assertContains($sharedNote->getId(), $findOwnIds, 'Shared note falsely truncated in cross-user findOwn().');
        $this->assertContains($globalNote->getId(), $findOwnIds);
        $this->assertContains($dmToViewer->getId(), $findOwnIds);
        $this->assertNotContains('pushdownself00000', $findOwnIds);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPushdownExcludesSoftDeletedNoteLinksAndHandlesEmptyTeams(): void
    {
        $em = $this->getEntityManager();
        $targetTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'SoftDel Target Team']);
        $viewerTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'SoftDel Viewer Team']);

        $admin = $this->createUser([
            'userName' => 'softlink-admin',
            'type' => User::TYPE_ADMIN,
            'teamsIds' => [$targetTeam->getId()],
        ]);

        $viewer = $this->createUser([
            'userName' => 'softlink-viewer',
            'teamsIds' => [$viewerTeam->getId()],
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $noTeamViewer = $this->createUser([
            'userName' => 'noteam-viewer',
            'teamsIds' => [],
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $sharedAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'SoftLink Shared Account',
            'assignedUserId' => $viewer->getId(),
        ]);
        $this->subscribeUser($admin, $sharedAccount);

        $noTeamAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'NoTeam Shared Account',
            'assignedUserId' => $noTeamViewer->getId(),
        ]);
        $this->subscribeUser($admin, $noTeamAccount);

        // Older accessible notes created FIRST.
        $sharedNote = $this->createPost($sharedAccount, 'Older accessible note for viewer', $admin->getId());
        $noTeamSharedNote = $this->createPost($noTeamAccount, 'Older accessible note for no-team viewer', $admin->getId());

        // Mass-insert 1,050 newer TARGET_USERS notes with soft-deleted NoteUser rows pointing to $viewer,
        // and 1,050 newer TARGET_TEAMS notes with soft-deleted NoteTeam rows pointing to $viewerTeam.
        // Because BaseQueryComposer auto-injects `deleted = 0` on NoteUser/NoteTeam pushdown subqueries
        // (unless withDeleted() is used), both find() and findOwn() must exclude these rows in SQL
        // instead of pulling 1,050 inaccessible rows, exhausting ITERATION_LIMIT, and falsely truncating $sharedNote.
        $pdo = $em->getPDO();
        $noteCollection = new EntityCollection();
        for ($i = 0; $i < 1050; $i++) {
            $uNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
            $uNote->set([
                'id' => sprintf('softdelunote%05d', $i),
                'type' => Note::TYPE_POST,
                'targetType' => Note::TARGET_USERS,
                'post' => "Revoked DM #{$i}",
                'createdById' => $admin->getId(),
                'isGlobal' => false,
                'isInternal' => false,
            ]);
            $noteCollection[] = $uNote;

            $tNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
            $tNote->set([
                'id' => sprintf('softdeltnote%05d', $i),
                'type' => Note::TYPE_POST,
                'targetType' => Note::TARGET_TEAMS,
                'post' => "Revoked Team Post #{$i}",
                'createdById' => $admin->getId(),
                'isGlobal' => false,
                'isInternal' => false,
            ]);
            $noteCollection[] = $tNote;
        }
        $em->getMapper()->massInsert($noteCollection);

        $userValues = [];
        $teamValues = [];
        $quotedViewerId = $pdo->quote($viewer->getId());
        $quotedViewerTeamId = $pdo->quote($viewerTeam->getId());
        $quotedTargetTeamId = $pdo->quote($targetTeam->getId());
        for ($i = 0; $i < 1050; $i++) {
            $uId = $pdo->quote(sprintf('softdelunote%05d', $i));
            $tId = $pdo->quote(sprintf('softdeltnote%05d', $i));
            $userValues[] = "({$uId}, {$quotedViewerId}, 1)";
            $teamValues[] = "({$tId}, {$quotedViewerTeamId}, 1)";
            $teamValues[] = "({$tId}, {$quotedTargetTeamId}, 0)";
        }
        $pdo->exec('INSERT INTO note_user (note_id, user_id, deleted) VALUES ' . implode(',', $userValues));
        $pdo->exec('INSERT INTO note_team (note_id, team_id, deleted) VALUES ' . implode(',', $teamValues));

        // Viewer-authored post targeting $targetTeam even though $noTeamViewer has empty teamsIds = [].
        $noTeamAuthoredTeamNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $noTeamAuthoredTeamNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_TEAMS)
            ->setTeamsIds([$targetTeam->getId()])
            ->setPost('Team post authored by user with no teams');
        $em->saveEntity($noTeamAuthoredTeamNote, [SaveOption::CREATED_BY_ID => $noTeamViewer->getId()]);

        // 1. $viewer must NOT experience false truncation from soft-deleted NoteUser / NoteTeam rows.
        $this->authenticate('softlink-viewer');
        $service = $this->getInjectableFactory()->create(UserRecordService::class);
        $findIds = $this->extractIds($service->find($admin->getId(), SearchParams::create()->withMaxSize(5)));
        $findOwnIds = $this->extractIds($service->findOwn($admin->getId(), SearchParams::create()->withMaxSize(5)));

        $this->assertContains($sharedNote->getId(), $findIds, 'Soft-deleted NoteUser/NoteTeam links caused false truncation in find().');
        $this->assertContains($sharedNote->getId(), $findOwnIds, 'Soft-deleted NoteUser/NoteTeam links caused false truncation in findOwn().');
        $this->assertNotContains('softdelunote00000', $findIds);
        $this->assertNotContains('softdeltnote00000', $findIds);

        // 2. Empty-teams viewer ($noTeamViewer) works cleanly in find() and findOwn() without dropping authored team posts.
        $this->authenticate('noteam-viewer');
        $noTeamService = $this->getInjectableFactory()->create(UserRecordService::class);
        $noTeamFindIds = $this->extractIds($noTeamService->find($admin->getId(), SearchParams::create()->withMaxSize(10)));
        $noTeamFindOwnIds = $this->extractIds($noTeamService->findOwn($admin->getId(), SearchParams::create()->withMaxSize(10)));

        $this->assertContains($noTeamSharedNote->getId(), $noTeamFindIds);
        $this->assertContains($noTeamAuthoredTeamNote->getId(), $noTeamFindIds);
        $this->assertContains($noTeamSharedNote->getId(), $noTeamFindOwnIds);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSoftDeletedPrivateRelatedAndUnknownRelatedTypeFailClosed(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'softdel-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser([
            'userName' => 'softdel-viewer',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $sharedAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'SoftDel Shared Account',
            'assignedUserId' => $viewer->getId(),
        ]);

        $this->subscribeUser($admin, $sharedAccount);

        $legitNote = $this->createPost($sharedAccount, 'Legitimate note on shared account', $admin->getId());

        // Create a private Email linked to sharedAccount, attach an EmailReceived note, then soft-delete the Email
        $privateEmail = $this->createRecordSilently(Email::ENTITY_TYPE, [
            'name' => 'Confidential Deleted Email',
            'assignedUserId' => $admin->getId(),
            'usersIds' => [$admin->getId()],
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $sharedAccount->getId(),
        ]);

        $deletedEmailNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $deletedEmailNote
            ->setType(Note::TYPE_EMAIL_RECEIVED)
            ->setParent($sharedAccount)
            ->setRelated($privateEmail)
            ->setPost('Confidential deleted email body')
            ->setData([
                'emailId' => $privateEmail->getId(),
                'emailName' => 'Confidential Deleted Email',
            ]);
        $em->saveEntity($deletedEmailNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);

        $em->removeEntity($privateEmail, [SaveOption::SILENT => true]);

        // Create an orphaned note whose relatedType is no longer defined in metadata
        // (simulating an entity removed in Entity Manager after the note was persisted).
        $orphanedNote = $this->createPost($sharedAccount, 'Orphaned note', $admin->getId());
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Note::ENTITY_TYPE)
                ->set([
                    'type' => Note::TYPE_RELATE,
                    'relatedType' => 'RemovedCustomEntity',
                    'relatedId' => 'removed-entity-1',
                ])
                ->where(['id' => $orphanedNote->getId()])
                ->build()
        );

        $this->authenticate('softdel-viewer');
        $service = $this->getInjectableFactory()->create(UserRecordService::class);

        $streamIds = $this->extractIds($service->find($admin->getId(), SearchParams::create()->withMaxSize(50)));
        $ownIds = $this->extractIds($service->findOwn($admin->getId(), SearchParams::create()->withMaxSize(50)));

        $this->assertContains($legitNote->getId(), $streamIds);
        $this->assertNotContains($deletedEmailNote->getId(), $streamIds, 'Soft-deleted private Email note leaked via cross-user stream.');
        $this->assertNotContains($orphanedNote->getId(), $streamIds, 'Orphaned unknown relatedType note must fail closed.');

        $this->assertContains($legitNote->getId(), $ownIds);
        $this->assertNotContains($deletedEmailNote->getId(), $ownIds, 'Soft-deleted private Email note leaked via cross-user findOwn.');
        $this->assertNotContains($orphanedNote->getId(), $ownIds, 'Orphaned unknown relatedType note must fail closed in findOwn.');
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testUserAccessCheckerCheckEntityStreamRequiresEntityRead(): void
    {
        $em = $this->getEntityManager();
        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Checker Portal']);

        $inactiveUser = $this->createUser(['userName' => 'chk-inactive', 'isActive' => false]);
        $apiUser = $this->createUser(['userName' => 'chk-api', 'type' => User::TYPE_API]);
        $portalUser = $this->createUser(['userName' => 'chk-portal', 'portalsIds' => [$portal->getId()]], [], isPortal: true);
        $regularUser = $this->createUser(['userName' => 'chk-regular']);
        $systemUser = $em->getRDBRepositoryByClass(User::class)->getById('system');
        $this->assertNotNull($systemUser);

        $viewerAll = $this->createUser(['userName' => 'chk-viewer-all'], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => true,
            ],
            'userPermission' => Table::LEVEL_ALL,
            'portalPermission' => Table::LEVEL_NO,
        ]);

        $viewerOwn = $this->createUser(['userName' => 'chk-viewer-own'], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $viewerAll = $em->getRDBRepositoryByClass(User::class)->getById($viewerAll->getId());
        $viewerOwn = $em->getRDBRepositoryByClass(User::class)->getById($viewerOwn->getId());
        $this->assertNotNull($viewerAll);
        $this->assertNotNull($viewerOwn);

        $aclManager = $this->getContainer()->getByClass(AclManager::class);

        $this->assertFalse($aclManager->checkEntityStream($viewerAll, $systemUser));
        $this->assertFalse($aclManager->checkEntityStream($viewerAll, $inactiveUser));
        $this->assertFalse($aclManager->checkEntityStream($viewerAll, $apiUser));
        $this->assertFalse($aclManager->checkEntityStream($viewerAll, $portalUser));
        $this->assertTrue($aclManager->checkEntityStream($viewerAll, $regularUser));

        $this->assertFalse($aclManager->checkEntityStream($viewerOwn, $regularUser));

        // Direct User\AccessChecker check for read=own + stream=all ScopeData
        // (scopes/User.json only exposes read/edit in aclActionList, so Role table strips stream;
        // testing User\AccessChecker directly proves checkEntityStream enforces checkEntityRead).
        $userAccessChecker = $this->getInjectableFactory()->create(UserAccessChecker::class);
        $ownReadScopeData = ScopeData::fromRaw((object) [
            Table::ACTION_READ => Table::LEVEL_OWN,
            Table::ACTION_STREAM => Table::LEVEL_ALL,
        ]);

        $this->assertFalse($userAccessChecker->checkEntityStream($viewerOwn, $regularUser, $ownReadScopeData));
        $this->assertTrue($userAccessChecker->checkEntityStream($viewerOwn, $viewerOwn, $ownReadScopeData));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testLegitimateFlowsPreserved(): void
    {
        $em = $this->getEntityManager();
        $team = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Sales Team']);

        $admin = $this->createUser([
            'userName' => 'legit-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $memberA = $this->createUser([
            'userName' => 'member-a',
            'teamsIds' => [$team->getId()],
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                    Table::ACTION_STREAM => Table::LEVEL_TEAM,
                ],
            ],
            'userPermission' => Table::LEVEL_TEAM,
        ]);

        $memberB = $this->createUser([
            'userName' => 'member-b',
            'teamsIds' => [$team->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                    Table::ACTION_STREAM => Table::LEVEL_TEAM,
                ],
            ],
        ]);

        $noUserRead = $this->createUser([
            'userName' => 'no-user-read',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $teamAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'Team Account',
            'teamsIds' => [$team->getId()],
        ]);

        $this->subscribeUser($memberB, $teamAccount);
        $this->subscribeUser($noUserRead, $teamAccount);

        $teamNote = $this->createPost($teamAccount, 'Team update', $memberB->getId());

        // Teammate with User.read=team + userPermission=team sees teammate's accessible notes
        $this->authenticate('member-a');
        $serviceA = $this->getInjectableFactory()->create(UserRecordService::class);
        $this->assertContains(
            $teamNote->getId(),
            $this->extractIds($serviceA->find($memberB->getId(), SearchParams::create()->withMaxSize(20)))
        );

        // Admin viewing regular user's stream and findOwn works
        $this->authenticate('legit-admin');
        $adminService = $this->getInjectableFactory()->create(UserRecordService::class);
        $this->assertContains(
            $teamNote->getId(),
            $this->extractIds($adminService->find($memberB->getId(), SearchParams::create()->withMaxSize(20)))
        );
        $this->assertContains(
            $teamNote->getId(),
            $this->extractIds($adminService->findOwn($memberB->getId(), SearchParams::create()->withMaxSize(20)))
        );

        // User with User.read=no still sees own stream via find(null) and find($selfId)
        $this->authenticate('no-user-read');
        $selfService = $this->getInjectableFactory()->create(UserRecordService::class);
        $this->assertContains(
            $teamNote->getId(),
            $this->extractIds($selfService->find(null, SearchParams::create()->withMaxSize(20)))
        );
        $this->assertContains(
            $teamNote->getId(),
            $this->extractIds($selfService->find($noUserRead->getId(), SearchParams::create()->withMaxSize(20)))
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testFindOwnPaginationAndPushdownUnderNonStreamAndRevokedParentNoise(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'findown-noise-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser([
            'userName' => 'findown-noise-viewer',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                'Call' => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $ownAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'FindOwn Accessible Account',
            'assignedUserId' => $viewer->getId(),
        ]);

        $revokedAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'FindOwn Revoked Account',
            'assignedUserId' => $admin->getId(),
        ]);

        // Create 3 older accessible posts authored by $viewer.
        $ownNotes = [];
        for ($i = 0; $i < 3; $i++) {
            $ownNotes[] = $this->createPost($ownAccount, "Own Post #{$i}", $viewer->getId());
        }

        // Mass-insert 1,050 newer non-stream (parentType = 'Call', scopes.Call.stream is falsy) audit notes
        // PLUS 1,050 newer notes on a single revoked Account, all created by $viewer.
        // Without SQL stream-parentType pushdown and denied-parent exclusion across iterations,
        // findOwn() scans 50*20 = 1,000 ineligible rows, hits ITERATION_LIMIT, and falsely returns [] / TOTAL_HAS_NO_MORE.
        $noteCollection = new EntityCollection();
        for ($i = 0; $i < 1050; $i++) {
            $callNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
            $callNote->set([
                'id' => sprintf('nscall%05d', $i),
                'type' => Note::TYPE_UPDATE,
                'parentType' => 'Call',
                'parentId' => 'callid00000000001',
                'createdById' => $viewer->getId(),
                'isGlobal' => false,
                'isInternal' => false,
            ]);
            $noteCollection[] = $callNote;

            $revokedNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
            $revokedNote->set([
                'id' => sprintf('revacc%05d', $i),
                'type' => Note::TYPE_POST,
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => $revokedAccount->getId(),
                'post' => "Revoked Post #{$i}",
                'createdById' => $viewer->getId(),
                'isGlobal' => false,
                'isInternal' => false,
            ]);
            $noteCollection[] = $revokedNote;
        }
        $em->getMapper()->massInsert($noteCollection);

        $this->authenticate('findown-noise-viewer');
        $service = $this->getInjectableFactory()->create(UserRecordService::class);

        $page1 = $service->findOwn($viewer->getId(), SearchParams::create()->withOffset(0)->withMaxSize(2));
        $page1Ids = $this->extractIds($page1);
        $this->assertSame([$ownNotes[2]->getId(), $ownNotes[1]->getId()], $page1Ids);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $page1->getTotal());

        $page2 = $service->findOwn($viewer->getId(), SearchParams::create()->withOffset(2)->withMaxSize(2));
        $page2Ids = $this->extractIds($page2);
        $this->assertSame([$ownNotes[0]->getId()], $page2Ids);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $page2->getTotal());

        // Negative offset clamps to 0.
        $negOffset = $service->findOwn($viewer->getId(), SearchParams::create()->withOffset(-5)->withMaxSize(2));
        $this->assertSame([$ownNotes[2]->getId(), $ownNotes[1]->getId()], $this->extractIds($negOffset));

        // Negative maxSize clamps to 0 cleanly.
        $negMax = $service->findOwn($viewer->getId(), SearchParams::create()->withOffset(0)->withMaxSize(-5));
        $this->assertCount(0, $this->extractIds($negMax));

        // Unbounded maxSize === null with offset > 0 slices cleanly.
        $allIds = $this->extractIds($service->findOwn($viewer->getId(), SearchParams::create()->withOffset(0)->withMaxSize(null)));
        $offsetIds = $this->extractIds($service->findOwn($viewer->getId(), SearchParams::create()->withOffset(1)->withMaxSize(null)));
        $this->assertSame([$ownNotes[2]->getId(), $ownNotes[1]->getId(), $ownNotes[0]->getId()], $allIds);
        $this->assertSame(array_slice($allIds, 1), $offsetIds);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testHalfBrokenForeignKeysFailClosedInFindAndFindOwn(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'halfbroken-fk-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser([
            'userName' => 'halfbroken-fk-viewer',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $sharedAccount = $this->createRecordSilently(Account::ENTITY_TYPE, [
            'name' => 'HalfBroken FK Shared Account',
            'assignedUserId' => $viewer->getId(),
        ]);
        $this->subscribeUser($admin, $sharedAccount);

        $legitNote = $this->createPost($sharedAccount, 'Legit note', $admin->getId());

        $relNullNote = $this->createPost($sharedAccount, 'Related type with null id', $admin->getId());
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Note::ENTITY_TYPE)
                ->set([
                    'type' => Note::TYPE_RELATE,
                    'relatedType' => Opportunity::ENTITY_TYPE,
                    'relatedId' => null,
                ])
                ->where(['id' => $relNullNote->getId()])
                ->build()
        );

        $relEmptyNote = $this->createPost($sharedAccount, 'Related type with empty id', $admin->getId());
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Note::ENTITY_TYPE)
                ->set([
                    'type' => Note::TYPE_RELATE,
                    'relatedType' => Opportunity::ENTITY_TYPE,
                    'relatedId' => '',
                ])
                ->where(['id' => $relEmptyNote->getId()])
                ->build()
        );

        $parNullNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $parNullNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_ALL)
            ->set('isGlobal', true)
            ->setPost('Parent type with null id');
        $em->saveEntity($parNullNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Note::ENTITY_TYPE)
                ->set([
                    'parentType' => Account::ENTITY_TYPE,
                    'parentId' => null,
                ])
                ->where(['id' => $parNullNote->getId()])
                ->build()
        );

        $parEmptyNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $parEmptyNote
            ->setType(Note::TYPE_POST)
            ->set('targetType', Note::TARGET_ALL)
            ->set('isGlobal', true)
            ->setPost('Parent type with empty id');
        $em->saveEntity($parEmptyNote, [SaveOption::CREATED_BY_ID => $admin->getId()]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Note::ENTITY_TYPE)
                ->set([
                    'parentType' => Account::ENTITY_TYPE,
                    'parentId' => '',
                ])
                ->where(['id' => $parEmptyNote->getId()])
                ->build()
        );

        $this->authenticate('halfbroken-fk-viewer');
        $service = $this->getInjectableFactory()->create(UserRecordService::class);

        $findIds = $this->extractIds($service->find($admin->getId(), SearchParams::create()->withMaxSize(50)));
        $findOwnIds = $this->extractIds($service->findOwn($admin->getId(), SearchParams::create()->withMaxSize(50)));

        $this->assertContains($legitNote->getId(), $findIds);
        $this->assertNotContains($relNullNote->getId(), $findIds);
        $this->assertNotContains($relEmptyNote->getId(), $findIds);
        $this->assertNotContains($parNullNote->getId(), $findIds);
        $this->assertNotContains($parEmptyNote->getId(), $findIds);

        $this->assertContains($legitNote->getId(), $findOwnIds);
        $this->assertNotContains($relNullNote->getId(), $findOwnIds);
        $this->assertNotContains($relEmptyNote->getId(), $findOwnIds);
        $this->assertNotContains($parNullNote->getId(), $findOwnIds);
        $this->assertNotContains($parEmptyNote->getId(), $findOwnIds);
    }

    /**
     * @param RecordCollection<Note> $collection
     * @return string[]
     */
    private function extractIds(RecordCollection $collection): array
    {
        $ids = [];

        foreach ($collection->getCollection() as $note) {
            $ids[] = $note->getId();
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createRecordSilently(string $entityType, array $data): Entity
    {
        return $this->getEntityManager()->createEntity($entityType, $data, [SaveOption::SILENT => true]);
    }

    private function subscribeUser(User $user, Entity $entity): void
    {
        $em = $this->getEntityManager();

        $em->createEntity(StreamSubscription::ENTITY_TYPE, [
            'entityType' => $entity->getEntityType(),
            'entityId' => $entity->getId(),
            'userId' => $user->getId(),
        ]);
    }

    private function createPost(Entity $parent, string $post, string $createdById): Note
    {
        $em = $this->getEntityManager();

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $note
            ->setType(Note::TYPE_POST)
            ->setParent($parent)
            ->setPost($post);

        $em->saveEntity($note, [SaveOption::CREATED_BY_ID => $createdById]);

        return $note;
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
