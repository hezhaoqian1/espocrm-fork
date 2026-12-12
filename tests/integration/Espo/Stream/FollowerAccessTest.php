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

use Espo\Core\Acl\Table;
use Espo\Core\Api\RequestWrapper;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Select\SearchParams;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\StreamSubscription;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Tools\Stream\Api\DeleteFollowers;
use Espo\Tools\Stream\Api\GetFollowers;
use Espo\Tools\Stream\Api\PostFollowers;
use Espo\Tools\Stream\FollowerRecordService;
use Espo\Tools\Stream\Service as StreamService;
use stdClass;
use tests\integration\Core\BaseTestCase;

class FollowerAccessTest extends BaseTestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalCallerRejectedOnGetPostDeleteFollowers(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Followers Portal']);
        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Portal Account']);

        $internalFollower = $this->createUser([
            User::FIELD_USER_NAME => 'portal-case-internal-follower',
            'firstName' => 'Internal',
            'lastName' => 'Follower',
        ]);

        $portalUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal-caller',
            'firstName' => 'Portal',
            'lastName' => 'Caller',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$account->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_EDIT => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal Case',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        $this->createSubscription($internalFollower->getId(), CaseObj::ENTITY_TYPE, $case->getId());

        $this->authenticatePortal('portal-caller', $portal->getId());

        $routeParams = [
            'entityType' => CaseObj::ENTITY_TYPE,
            'id' => $case->getId(),
        ];

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(GetFollowers::class)
                ->process($this->createRequest('GET', routeParams: $routeParams)),
            'Portal caller must be rejected on GetFollowers.'
        );

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, ['id' => $portalUser->getId()])),
            'Portal caller must be rejected on PostFollowers.'
        );

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteFollowers::class)
                ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $internalFollower->getId()])),
            'Portal caller must be rejected on DeleteFollowers.'
        );

        $service = $this->getInjectableFactory()->create(FollowerRecordService::class);

        $this->captureForbidden(
            fn () => $service->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create()),
            'Portal caller must be rejected on FollowerRecordService::find().'
        );

        $this->captureForbidden(
            fn () => $service->link(CaseObj::ENTITY_TYPE, $case->getId(), $portalUser->getId()),
            'Portal caller must be rejected on FollowerRecordService::link().'
        );

        $this->captureForbidden(
            fn () => $service->unlink(CaseObj::ENTITY_TYPE, $case->getId(), $internalFollower->getId()),
            'Portal caller must be rejected on FollowerRecordService::unlink().'
        );

        $streamService = $this->getInjectableFactory()->create(StreamService::class);

        $this->assertTrue($streamService->checkIsFollowed($case, $internalFollower->getId()));
        $this->assertFalse($streamService->checkIsFollowed($case, $portalUser->getId()));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testStreamAclEnforcedOnGetPostDeleteAndNoRecordExistenceOracle(): void
    {
        $em = $this->getEntityManager();

        $owner = $this->createUser([
            User::FIELD_USER_NAME => 'follower-owner',
            'lastName' => 'Owner',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $noStreamUser = $this->createUser([
            User::FIELD_USER_NAME => 'follower-no-stream',
            'lastName' => 'NoStream',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'followerManagementPermission' => Table::LEVEL_ALL,
        ]);

        $ownStreamUser = $this->createUser([
            User::FIELD_USER_NAME => 'follower-own-stream',
            'lastName' => 'OwnStream',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'followerManagementPermission' => Table::LEVEL_NO,
        ]);

        $ownersAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Owners Account',
            'assignedUserId' => $owner->getId(),
        ], [SaveOption::SILENT => true]);

        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Own Stream Account',
            'assignedUserId' => $ownStreamUser->getId(),
        ], [SaveOption::SILENT => true]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($ownersAccount)
            ->setPost('Non-stream entity test');
        $em->saveEntity($note, [SaveOption::SILENT => true]);

        $this->createSubscription($owner->getId(), Account::ENTITY_TYPE, $ownersAccount->getId());
        $this->createSubscription($owner->getId(), Account::ENTITY_TYPE, $ownAccount->getId());

        // 1. User with read=all, edit=all, stream=no:
        //    Rejected on GetFollowers/PostFollowers/DeleteFollowers and FollowerRecordService for BOTH
        //    existing and non-existent Account IDs (no 404 existence Oracle).
        $this->authenticate('follower-no-stream');

        $existingRoute = ['entityType' => Account::ENTITY_TYPE, 'id' => $ownersAccount->getId()];
        $missingRoute = ['entityType' => Account::ENTITY_TYPE, 'id' => 'non-existent-account-id'];

        foreach ([$existingRoute, $missingRoute] as $routeParams) {
            $this->captureForbidden(
                fn () => $this->getInjectableFactory()
                    ->create(GetFollowers::class)
                    ->process($this->createRequest('GET', routeParams: $routeParams)),
                'User with stream=no must receive Forbidden on GetFollowers.'
            );

            $this->captureForbidden(
                fn () => $this->getInjectableFactory()
                    ->create(PostFollowers::class)
                    ->process($this->createJsonRequest('POST', $routeParams, ['id' => $noStreamUser->getId()])),
                'User with stream=no must receive Forbidden (never 404) on PostFollowers.'
            );

            $this->captureForbidden(
                fn () => $this->getInjectableFactory()
                    ->create(DeleteFollowers::class)
                    ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $owner->getId()])),
                'User with stream=no must receive Forbidden (never 404) on DeleteFollowers.'
            );
        }

        $service = $this->getInjectableFactory()->create(FollowerRecordService::class);

        $this->captureForbidden(
            fn () => $service->find(Account::ENTITY_TYPE, 'non-existent-account-id', SearchParams::create()),
            'FollowerRecordService::find() with stream=no must fail before DB lookup.'
        );

        $this->captureForbidden(
            fn () => $service->link(Account::ENTITY_TYPE, 'non-existent-account-id', $noStreamUser->getId()),
            'FollowerRecordService::link() with stream=no must fail before DB lookup.'
        );

        $this->captureForbidden(
            fn () => $service->unlink(Account::ENTITY_TYPE, 'non-existent-account-id', $owner->getId()),
            'FollowerRecordService::unlink() with stream=no must fail before DB lookup.'
        );

        // 2. User with read=all, edit=all, stream=own:
        //    Denied on another user's Account; allowed on own Account.
        $this->authenticate('follower-own-stream');

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(GetFollowers::class)
                ->process($this->createRequest('GET', routeParams: $existingRoute)),
            'User with stream=own must not list followers of an unowned Account.'
        );

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $existingRoute, ['id' => $ownStreamUser->getId()])),
            'User with stream=own must not add followers on an unowned Account.'
        );

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteFollowers::class)
                ->process($this->createJsonRequest('DELETE', $existingRoute, ['id' => $ownStreamUser->getId()])),
            'User with stream=own must not remove followers on an unowned Account.'
        );

        // Positive control on own Account.
        $ownRoute = ['entityType' => Account::ENTITY_TYPE, 'id' => $ownAccount->getId()];

        $getResponse = $this->getInjectableFactory()
            ->create(GetFollowers::class)
            ->process($this->createRequest('GET', routeParams: $ownRoute));

        /** @var stdClass $getData */
        $getData = json_decode((string) $getResponse->getBody());
        $followerIds = array_map(static fn (stdClass $item): string => (string) $item->id, $getData->list);
        $this->assertContains($owner->getId(), $followerIds);

        $this->getInjectableFactory()
            ->create(PostFollowers::class)
            ->process($this->createJsonRequest('POST', $ownRoute, ['id' => $ownStreamUser->getId()]));

        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $this->assertTrue($streamService->checkIsFollowed($ownAccount, $ownStreamUser->getId()));

        $this->getInjectableFactory()
            ->create(DeleteFollowers::class)
            ->process($this->createJsonRequest('DELETE', $ownRoute, ['id' => $ownStreamUser->getId()]));

        $this->assertFalse($streamService->checkIsFollowed($ownAccount, $ownStreamUser->getId()));

        // 3. Scope without AccessStreamChecker (Note): returns Forbidden instead of NotImplemented 500.
        $noteRoute = ['entityType' => Note::ENTITY_TYPE, 'id' => $note->getId()];

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(GetFollowers::class)
                ->process($this->createRequest('GET', routeParams: $noteRoute)),
            'Scope without stream checker must throw Forbidden (not 500) on GetFollowers.'
        );

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $noteRoute, ['id' => $ownStreamUser->getId()])),
            'Scope without stream checker must throw Forbidden (not 500) on PostFollowers.'
        );

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteFollowers::class)
                ->process($this->createJsonRequest('DELETE', $noteRoute, ['id' => $ownStreamUser->getId()])),
            'Scope without stream checker must throw Forbidden (not 500) on DeleteFollowers.'
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalTargetRequiresFollowerManagementAllPortalPermissionAndActiveStatus(): void
    {
        $em = $this->getEntityManager();

        $team = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Support Team']);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Customer Portal']);
        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Customer Account']);

        $activePortalUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal-target-active',
            'firstName' => 'Active',
            'lastName' => 'Portal',
            User::ATTR_IS_ACTIVE => true,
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

        $inactivePortalUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal-target-inactive',
            'firstName' => 'Inactive',
            'lastName' => 'Portal',
            User::ATTR_IS_ACTIVE => false,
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

        $caseScope = [
            CaseObj::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_EDIT => Table::LEVEL_ALL,
                Table::ACTION_STREAM => Table::LEVEL_ALL,
            ],
            User::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ];

        $this->createUser([
            User::FIELD_USER_NAME => 'fm-no-portal-yes',
            'lastName' => 'FmNo',
            'teamsIds' => [$team->getId()],
        ], [
            Role::FIELD_DATA => $caseScope,
            'followerManagementPermission' => Table::LEVEL_NO,
            'portalPermission' => Table::LEVEL_YES,
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'fm-team-portal-yes',
            'lastName' => 'FmTeam',
            'teamsIds' => [$team->getId()],
        ], [
            Role::FIELD_DATA => $caseScope,
            'followerManagementPermission' => Table::LEVEL_TEAM,
            'portalPermission' => Table::LEVEL_YES,
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'fm-all-portal-no',
            'lastName' => 'PortalNo',
        ], [
            Role::FIELD_DATA => $caseScope,
            'followerManagementPermission' => Table::LEVEL_ALL,
            'portalPermission' => Table::LEVEL_NO,
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'fm-all-portal-yes-no-user-read',
            'lastName' => 'NoUserRead',
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => false,
            ],
            'followerManagementPermission' => Table::LEVEL_ALL,
            'portalPermission' => Table::LEVEL_YES,
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'fm-all-portal-yes',
            'lastName' => 'FmAll',
        ], [
            Role::FIELD_DATA => $caseScope,
            'followerManagementPermission' => Table::LEVEL_ALL,
            'portalPermission' => Table::LEVEL_YES,
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal Followers Case',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        // Pre-subscribe inactive portal user to prove non-admin cannot unlink inactive portal user either.
        $this->createSubscription($inactivePortalUser->getId(), CaseObj::ENTITY_TYPE, $case->getId());

        $routeParams = [
            'entityType' => CaseObj::ENTITY_TYPE,
            'id' => $case->getId(),
        ];

        $internalTarget = $this->createUser([
            User::FIELD_USER_NAME => 'internal-target-for-fm-check',
            'lastName' => 'InternalTarget',
            'teamsIds' => [$team->getId()],
        ], [
            Role::FIELD_DATA => $caseScope,
        ]);

        // 1. followerManagement = no, portalPermission = yes:
        //    - MUST allow adding & removing active portal user (matches frontend activePortal filter contract).
        //    - MUST reject regular internal user & inactive portal user with uniform 'No access to user.'.
        $this->authenticate('fm-no-portal-yes');
        $streamService = $this->getInjectableFactory()->create(StreamService::class);

        $this->getInjectableFactory()
            ->create(PostFollowers::class)
            ->process($this->createJsonRequest('POST', $routeParams, ['id' => $activePortalUser->getId()]));

        $this->assertTrue($streamService->checkIsFollowed($case, $activePortalUser->getId()));

        $this->getInjectableFactory()
            ->create(DeleteFollowers::class)
            ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $activePortalUser->getId()]));

        $this->assertFalse($streamService->checkIsFollowed($case, $activePortalUser->getId()));

        $fmNoInternalErr = $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, ['id' => $internalTarget->getId()])),
            'followerManagement=no must not add regular internal user to followers.'
        );
        $fmNoInactivePortalErr = $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, ['id' => $inactivePortalUser->getId()])),
            'followerManagement=no must not add inactive portal user to followers.'
        );
        $fmNoMissingErr = $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, ['id' => 'nonexistent-user-id-xyz'])),
            'followerManagement=no must reject nonexistent user with uniform message.'
        );
        $this->assertSame('No access to user.', $fmNoInternalErr->getMessage());
        $this->assertSame('No access to user.', $fmNoInactivePortalErr->getMessage());
        $this->assertSame('No access to user.', $fmNoMissingErr->getMessage());

        // 2. followerManagement = team, portalPermission = yes:
        //    - MUST allow adding & removing active portal user.
        //    - MUST reject inactive portal user.
        $this->authenticate('fm-team-portal-yes');

        $this->getInjectableFactory()
            ->create(PostFollowers::class)
            ->process($this->createJsonRequest('POST', $routeParams, ['id' => $activePortalUser->getId()]));

        $this->assertTrue($streamService->checkIsFollowed($case, $activePortalUser->getId()));

        $this->getInjectableFactory()
            ->create(DeleteFollowers::class)
            ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $activePortalUser->getId()]));

        $this->assertFalse($streamService->checkIsFollowed($case, $activePortalUser->getId()));

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, ['id' => $inactivePortalUser->getId()])),
            'followerManagement=team must not add inactive portal user to followers.'
        );

        // 3. followerManagement = all, portalPermission = no: MUST NOT add or remove portal user.
        $this->authenticate('fm-all-portal-no');

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, ['id' => $activePortalUser->getId()])),
            'portalPermission=no must not add portal user to followers.'
        );

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteFollowers::class)
                ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $activePortalUser->getId()])),
            'portalPermission=no must not remove portal user from followers.'
        );

        // 4. User scope disabled, followerManagement = all, portalPermission = yes:
        //    - MUST block active portal user, inactive portal user, and regular internal user
        //      (no User scope bypass and no userName leak via follow() error).
        $this->authenticate('fm-all-portal-yes-no-user-read');

        $noUserReadActiveErr = $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, ['id' => $activePortalUser->getId()])),
            'User scope disabled must reject active portal user on PostFollowers.'
        );
        $this->assertSame('No access to user.', $noUserReadActiveErr->getMessage());

        $noUserReadUnlinkErr = $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteFollowers::class)
                ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $activePortalUser->getId()])),
            'User scope disabled must reject active portal user on DeleteFollowers.'
        );
        $this->assertSame('No access to user.', $noUserReadUnlinkErr->getMessage());

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, ['id' => $inactivePortalUser->getId()])),
            'User scope disabled must still reject inactive portal user.'
        );
        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, ['id' => $internalTarget->getId()])),
            'User scope disabled must still reject regular internal user.'
        );

        // 4b. Batch mixed valid + forbidden IDs MUST fail atomically with 403 and zero partial writes.
        $this->authenticate('fm-no-portal-yes');
        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, [
                    'ids' => [$activePortalUser->getId(), $inactivePortalUser->getId()],
                ])),
            'Batch PostFollowers with mixed valid and forbidden target IDs must throw Forbidden.'
        );
        $this->assertFalse(
            $streamService->checkIsFollowed($case, $activePortalUser->getId()),
            'Batch 403 must not partially subscribe valid users before rejecting forbidden users.'
        );

        // 5. followerManagement = all, portalPermission = yes, User read = all:
        //    - Inactive portal user is REJECTED on both PostFollowers and DeleteFollowers.
        //    - Active portal user SUCCEEDS on PostFollowers, appears in GetFollowers, and SUCCEEDS on DeleteFollowers.
        $this->authenticate('fm-all-portal-yes');

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, ['id' => $inactivePortalUser->getId()])),
            'Non-admin must not add inactive portal user to followers.'
        );

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteFollowers::class)
                ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $inactivePortalUser->getId()])),
            'Non-admin must not remove inactive portal user from followers.'
        );

        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $this->assertTrue(
            $streamService->checkIsFollowed($case, $inactivePortalUser->getId()),
            'Inactive portal user subscription must remain untouched.'
        );

        $this->getInjectableFactory()
            ->create(PostFollowers::class)
            ->process($this->createJsonRequest('POST', $routeParams, ['id' => $activePortalUser->getId()]));

        $this->assertTrue($streamService->checkIsFollowed($case, $activePortalUser->getId()));

        $getResponse = $this->getInjectableFactory()
            ->create(GetFollowers::class)
            ->process($this->createRequest('GET', routeParams: $routeParams));

        /** @var stdClass $getData */
        $getData = json_decode((string) $getResponse->getBody());
        $listedIds = array_map(static fn (stdClass $item): string => (string) $item->id, $getData->list);
        $this->assertContains($activePortalUser->getId(), $listedIds);
        $this->assertNotContains($inactivePortalUser->getId(), $listedIds);

        $this->getInjectableFactory()
            ->create(DeleteFollowers::class)
            ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $activePortalUser->getId()]));

        $this->assertFalse($streamService->checkIsFollowed($case, $activePortalUser->getId()));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNoUserExistenceOrTypeOracleOnPostAndDeleteFollowers(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Team B']);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Oracle Portal']);

        $sameTeamTarget = $this->createUser([
            User::FIELD_USER_NAME => 'oracle-same-team',
            'lastName' => 'SameTeam',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $otherTeamTarget = $this->createUser([
            User::FIELD_USER_NAME => 'oracle-other-team',
            'lastName' => 'OtherTeam',
            'teamsIds' => [$teamB->getId()],
        ]);

        $inactiveRegular = $this->createUser([
            User::FIELD_USER_NAME => 'oracle-inactive-regular',
            'lastName' => 'InactiveReg',
            User::ATTR_IS_ACTIVE => false,
            'teamsIds' => [$teamA->getId()],
        ]);

        $activePortal = $this->createUser([
            User::FIELD_USER_NAME => 'oracle-active-portal',
            'lastName' => 'ActivePortal',
            'portalsIds' => [$portal->getId()],
        ], [], isPortal: true);

        $inactivePortal = $this->createUser([
            User::FIELD_USER_NAME => 'oracle-inactive-portal',
            'lastName' => 'InactivePortal',
            User::ATTR_IS_ACTIVE => false,
            'portalsIds' => [$portal->getId()],
        ], [], isPortal: true);

        $superAdminTarget = $this->createUser([
            User::FIELD_USER_NAME => 'oracle-super-admin',
            'lastName' => 'SuperAdmin',
            User::FIELD_TYPE => User::TYPE_SUPER_ADMIN,
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'oracle-caller-team',
            'lastName' => 'CallerTeam',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
            ],
            'followerManagementPermission' => Table::LEVEL_TEAM,
            'portalPermission' => Table::LEVEL_YES,
        ]);

        $callerNoFm = $this->createUser([
            User::FIELD_USER_NAME => 'oracle-caller-no-fm',
            'lastName' => 'CallerNoFm',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'followerManagementPermission' => Table::LEVEL_NO,
            'portalPermission' => Table::LEVEL_NO,
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'oracle-caller-all-no-portal',
            'lastName' => 'CallerAllNoPortal',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'followerManagementPermission' => Table::LEVEL_ALL,
            'portalPermission' => Table::LEVEL_NO,
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Oracle Account',
        ], [SaveOption::SILENT => true]);

        $routeParams = [
            'entityType' => Account::ENTITY_TYPE,
            'id' => $account->getId(),
        ];

        $nonExistentUserId = 'non-existent-user-id-999';

        // 1. Caller with followerManagement=team: every unauthorized/non-existent target yields identical 403 message.
        $this->authenticate('oracle-caller-team');

        $teamDeniedTargets = [
            $nonExistentUserId,
            $otherTeamTarget->getId(),
            $inactiveRegular->getId(),
            $inactivePortal->getId(),
            $superAdminTarget->getId(),
            'system',
        ];

        $teamMessages = [];

        foreach ($teamDeniedTargets as $targetId) {
            $teamMessages[] = $this->captureForbidden(
                fn () => $this->getInjectableFactory()
                    ->create(PostFollowers::class)
                    ->process($this->createJsonRequest('POST', $routeParams, ['id' => $targetId])),
                "Target $targetId must be rejected on PostFollowers."
            )->getMessage();

            $teamMessages[] = $this->captureForbidden(
                fn () => $this->getInjectableFactory()
                    ->create(DeleteFollowers::class)
                    ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $targetId])),
                "Target $targetId must be rejected on DeleteFollowers."
            )->getMessage();
        }

        $this->assertSame(['No access to user.'], array_values(array_unique($teamMessages)));

        // Positive control for same-team active regular user.
        $this->getInjectableFactory()
            ->create(PostFollowers::class)
            ->process($this->createJsonRequest('POST', $routeParams, ['id' => $sameTeamTarget->getId()]));

        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $this->assertTrue($streamService->checkIsFollowed($account, $sameTeamTarget->getId()));

        $this->getInjectableFactory()
            ->create(DeleteFollowers::class)
            ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $sameTeamTarget->getId()]));

        $this->assertFalse($streamService->checkIsFollowed($account, $sameTeamTarget->getId()));

        // 2. Caller with followerManagement=no: all non-self targets yield identical pre-DB 403 message;
        //    self still works.
        $this->authenticate('oracle-caller-no-fm');

        $noFmTargets = [
            $nonExistentUserId,
            $sameTeamTarget->getId(),
            $activePortal->getId(),
            'system',
        ];

        $noFmMessages = [];

        foreach ($noFmTargets as $targetId) {
            $noFmMessages[] = $this->captureForbidden(
                fn () => $this->getInjectableFactory()
                    ->create(PostFollowers::class)
                    ->process($this->createJsonRequest('POST', $routeParams, ['id' => $targetId])),
                "followerManagement=no must reject $targetId on PostFollowers."
            )->getMessage();

            $noFmMessages[] = $this->captureForbidden(
                fn () => $this->getInjectableFactory()
                    ->create(DeleteFollowers::class)
                    ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $targetId])),
                "followerManagement=no must reject $targetId on DeleteFollowers."
            )->getMessage();
        }

        $this->assertSame(["No 'followerManagement' permission."], array_values(array_unique($noFmMessages)));

        $this->getInjectableFactory()
            ->create(PostFollowers::class)
            ->process($this->createJsonRequest('POST', $routeParams, ['id' => $callerNoFm->getId()]));

        $noFmStreamService = $this->getInjectableFactory()->create(StreamService::class);
        $this->assertTrue($noFmStreamService->checkIsFollowed($account, $callerNoFm->getId()));

        $this->getInjectableFactory()
            ->create(DeleteFollowers::class)
            ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $callerNoFm->getId()]));

        $this->assertFalse($noFmStreamService->checkIsFollowed($account, $callerNoFm->getId()));

        // 3. Caller with followerManagement=all, portalPermission=no: portal user indistinguishable from non-existent.
        $this->authenticate('oracle-caller-all-no-portal');

        $noPortalTargets = [
            $nonExistentUserId,
            $activePortal->getId(),
            $inactiveRegular->getId(),
            $superAdminTarget->getId(),
            'system',
        ];

        $noPortalMessages = [];

        foreach ($noPortalTargets as $targetId) {
            $noPortalMessages[] = $this->captureForbidden(
                fn () => $this->getInjectableFactory()
                    ->create(PostFollowers::class)
                    ->process($this->createJsonRequest('POST', $routeParams, ['id' => $targetId])),
                "Target $targetId must be rejected on PostFollowers."
            )->getMessage();

            $noPortalMessages[] = $this->captureForbidden(
                fn () => $this->getInjectableFactory()
                    ->create(DeleteFollowers::class)
                    ->process($this->createJsonRequest('DELETE', $routeParams, ['id' => $targetId])),
                "Target $targetId must be rejected on DeleteFollowers."
            )->getMessage();
        }

        $this->assertSame(['No access to user.'], array_values(array_unique($noPortalMessages)));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testBatchPostFollowersDoesNotPartiallySubscribeWhenLaterUserLacksStreamAccess(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            User::FIELD_USER_NAME => 'follower-atomic-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $hasStreamUser = $this->createUser([
            User::FIELD_USER_NAME => 'follower-atomic-allowed',
            'lastName' => 'Allowed',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $noStreamUser = $this->createUser([
            User::FIELD_USER_NAME => 'follower-atomic-denied',
            'lastName' => 'Denied',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Atomic Batch Account',
        ]);

        $this->authenticate('follower-atomic-admin');

        $routeParams = [
            'entityType' => Account::ENTITY_TYPE,
            'id' => $account->getId(),
        ];

        $this->captureForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostFollowers::class)
                ->process($this->createJsonRequest('POST', $routeParams, [
                    'ids' => [$hasStreamUser->getId(), $noStreamUser->getId()],
                ])),
            'Batch PostFollowers must fail with 403 when any target user lacks stream access.'
        );

        /** @var StreamService $streamService */
        $streamService = $this->getInjectableFactory()->create(StreamService::class);

        $this->assertFalse(
            $streamService->checkIsFollowed($account, $hasStreamUser->getId()),
            'First target user must NOT be partially subscribed when a later user fails stream pre-check.'
        );
        $this->assertFalse(
            $streamService->checkIsFollowed($account, $noStreamUser->getId()),
            'Unauthorized target user must NOT be subscribed.'
        );
        $this->assertNotEmpty($admin->getId());
    }

    private function createSubscription(string $userId, string $entityType, string $entityId): void
    {
        $this->getEntityManager()->createEntity(StreamSubscription::ENTITY_TYPE, [
            'userId' => $userId,
            'entityType' => $entityType,
            'entityId' => $entityId,
        ]);
    }

    /**
     * @param array<string, string> $routeParams
     * @param array<string, mixed> $payload
     */
    private function createJsonRequest(string $method, array $routeParams, array $payload): RequestWrapper
    {
        return $this->createRequest(
            $method,
            headers: ['Content-Type' => 'application/json'],
            body: (string) json_encode($payload),
            routeParams: $routeParams,
        );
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

    private function captureForbidden(callable $callback, string $message): Forbidden
    {
        try {
            $callback();
        } catch (Forbidden $e) {
            $this->addToAssertionCount(1);

            return $e;
        }

        $this->fail($message . ' (Expected Forbidden, but no Forbidden was thrown.)');
    }
}
