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

namespace tests\integration\Espo\Portal;

use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Api\RequestWrapper;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Console\Command\Params as CommandParams;
use Espo\Core\Console\Commands\AclCheck;
use Espo\Core\Console\IO;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender;
use Espo\Core\Mail\Smtp\HandlerProcessor;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\Utils\SystemUser;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAccount;
use Espo\Entities\InboundEmail;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Entities\WorkingTimeCalendar;
use Espo\EntryPoints\Avatar;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Tools\Calendar\Api\GetBusyRanges;
use Espo\Modules\Crm\Tools\Calendar\Service as CalendarService;
use Espo\Tools\Email\Api\PostSendTest;
use Espo\Tools\Email\SendService;
use Espo\Tools\Email\TestSendData;
use Espo\Tools\Stream\MyReactionsService;
use integration\Core\NoTransaction;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use tests\integration\Core\BaseTestCase;

class StreamAndPortalEntryPointAclTest extends BaseTestCase
{
    #[NoTransaction]
    public function testPortalCheckUserPermissionDoesNotDelegateToInternalAcl(): void
    {
        $em = $this->getEntityManager();

        // Standard EspoCRM config with baselineRoleId / aclStrictMode=false where
        // InternalAclManager grants userPermission/userCalendarPermission/assignmentPermission.
        $baselineRole = $em->createEntity('Role', [
            'name' => 'Baseline SP Perm',
            'userPermission' => 'all',
            'userCalendarPermission' => 'all',
            'assignmentPermission' => 'all',
            'mentionPermission' => 'all',
        ]);
        $this->setConfigParams([
            'aclStrictMode' => false,
            'baselineRoleId' => $baselineRole->getId(),
        ]);
        $this->reCreateApplication(reuse: false);
        $em = $this->getEntityManager();

        $admin = $this->createUser(['userName' => 'admin_sp_perm', 'type' => User::TYPE_ADMIN], []);
        $internalUser = $this->createUser(['userName' => 'internal_sp_perm'], []);

        $portal = $em->createEntity('Portal', ['name' => 'Portal SP Perm']);
        $portalUser = $this->createUser([
            'userName' => 'portal_sp_perm',
            'portalsIds' => [$portal->getId()],
        ], [
            'data' => [],
        ], true);

        $this->auth('portal_sp_perm', portalId: $portal->getId());
        $app = $this->createApplication(portalId: $portal->getId(), reuse: false);
        $this->setApplication($app);

        $acl = $this->getContainer()->getByClass(Acl::class);

        $this->assertTrue(
            $acl->checkUserPermission($portalUser, Permission::USER),
            'Portal user may check self permission.'
        );
        $this->assertFalse(
            $acl->checkUserPermission($admin, Permission::USER),
            'Portal user must NEVER pass checkUserPermission(USER) for internal admin via internalAclManager.'
        );
        $this->assertFalse(
            $acl->checkUserPermission($internalUser, Permission::USER_CALENDAR),
            'Portal user must NEVER pass checkUserPermission(USER_CALENDAR) for internal user.'
        );
        $this->assertFalse(
            $acl->checkUserPermission($internalUser, Permission::ASSIGNMENT),
            'Portal user must NEVER pass checkUserPermission(ASSIGNMENT) for internal user.'
        );
        $this->assertFalse(
            $acl->checkUserPermission($internalUser, Permission::MENTION),
            'Portal user must NEVER pass checkUserPermission(MENTION) for internal user.'
        );
    }

    public function testAvatarEnforcesUserAclAndPreventsExistenceOracle(): void
    {
        $em = $this->getEntityManager();

        $adminAvatarUser = $this->createUser([
            'userName' => 'admin_avatar_u',
            'type' => User::TYPE_ADMIN,
        ], []);

        // Create target internal user WITH an uploaded avatar attachment and another WITHOUT.
        $victimWithAvatar = $this->createUser([
            'userName' => 'victim_avatar_1',
            'firstName' => 'Secret',
            'lastName' => 'Executive',
        ], []);

        $victimWithoutAvatar = $this->createUser([
            'userName' => 'victim_avatar_2',
            'firstName' => 'Hidden',
            'lastName' => 'Director',
        ], []);

        // Create a real tiny 1x1 PNG attachment linked as victimWithAvatar's avatar.
        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            true
        );
        $this->assertIsString($pngBytes);

        /** @var Attachment $avatarAttachment */
        $avatarAttachment = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'secret-avatar.png',
            'type' => 'image/png',
            'size' => strlen($pngBytes),
            'role' => Attachment::ROLE_ATTACHMENT,
            'relatedType' => User::ENTITY_TYPE,
            'relatedId' => $victimWithAvatar->getId(),
            'field' => 'avatar',
            'contents' => $pngBytes,
        ]);

        $victimWithAvatar->set('avatarId', $avatarAttachment->getId());
        $em->saveEntity($victimWithAvatar);

        // Portal user with ZERO portal role permissions.
        $portal = $em->createEntity('Portal', ['name' => 'Portal Avatar']);
        $portalUser = $this->createUser([
            'userName' => 'portal_avatar_u',
            'firstName' => 'Portal',
            'lastName' => 'Client',
            'portalsIds' => [$portal->getId()],
        ], [
            'data' => [],
        ], true);

        $this->auth('portal_avatar_u', portalId: $portal->getId());
        $app = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($app);

        $avatarEntryPoint = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->create(Avatar::class);

        $nonExistentResponse = $this->runAvatarEntryPoint($avatarEntryPoint, 'nonexistentuser17');
        $victimWithAvatarResponse = $this->runAvatarEntryPoint($avatarEntryPoint, $victimWithAvatar->getId());
        $victimWithoutAvatarResponse = $this->runAvatarEntryPoint($avatarEntryPoint, $victimWithoutAvatar->getId());
        $selfResponse = $this->runAvatarEntryPoint($avatarEntryPoint, $portalUser->getId());
        $systemUser = $this->getEntityManager()
            ->getRDBRepositoryByClass(User::class)
            ->where(['userName' => SystemUser::NAME])
            ->findOne();
        $this->assertNotNull($systemUser);
        $systemResponse = $this->runAvatarEntryPoint($avatarEntryPoint, $systemUser->getId());

        $this->assertSame('blank', $nonExistentResponse->getHeader('Etag'));
        $this->assertSame(
            'blank',
            $victimWithAvatarResponse->getHeader('Etag'),
            'SP-01: Portal user must NOT receive victim avatarId ETag or uploaded avatar bytes.'
        );
        $this->assertSame(
            (string) $nonExistentResponse->getBody(),
            (string) $victimWithAvatarResponse->getBody(),
            'SP-01: Unauthorized user avatar must be byte-identical to nonexistent user (no existence oracle).'
        );
        $this->assertSame(
            'blank',
            $victimWithoutAvatarResponse->getHeader('Etag'),
            'SP-01: Portal user must NOT receive victim initials/color avatar or ETag.'
        );
        $this->assertSame(
            (string) $nonExistentResponse->getBody(),
            (string) $victimWithoutAvatarResponse->getBody(),
            'SP-01: Unauthorized user without uploaded avatar must match blank response.'
        );
        $this->assertNotSame(
            'blank',
            $selfResponse->getHeader('Etag'),
            'Portal user must still be able to load own avatar.'
        );
        $this->assertNotSame(
            'blank',
            $systemResponse->getHeader('Etag'),
            'System user avatar must still render for Stream UI compatibility.'
        );

        // Also test internal user with User.read = own cannot read another user's avatar.
        $this->auth('admin');
        $appAdmin = $this->createApplication(reuse: true);
        $this->setApplication($appAdmin);

        $restrictedInternal = $this->createUser([
            'userName' => 'restricted_avatar_u',
            'firstName' => 'Restricted',
            'lastName' => 'Internal',
        ], [
            'data' => [
                'User' => [
                    'read' => 'own',
                ],
            ],
        ]);

        $this->auth('restricted_avatar_u');
        $appRestricted = $this->createApplication(reuse: true);
        $this->setApplication($appRestricted);

        $avatarEntryPointInternal = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->create(Avatar::class);

        $deniedInternalResp = $this->runAvatarEntryPoint($avatarEntryPointInternal, $victimWithAvatar->getId());
        $ownInternalResp = $this->runAvatarEntryPoint($avatarEntryPointInternal, $restrictedInternal->getId());

        $this->assertSame(
            'blank',
            $deniedInternalResp->getHeader('Etag'),
            'SP-01: Internal user with User.read=own must NOT read another user uploaded avatar.'
        );
        $this->assertNotSame(
            'blank',
            $ownInternalResp->getHeader('Etag'),
            'Internal user must still be able to read own avatar.'
        );

        // If-None-Match with victim avatarId must NOT return 304 (must still return 200 blank).
        $etagProbeReq = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withHeader('If-None-Match', $avatarAttachment->getId())
            ->withQueryParams([
                'entryPoint' => 'avatar',
                'id' => $victimWithAvatar->getId(),
                'size' => 'small',
            ]);
        $etagProbeResp = new ResponseWrapper((new ResponseFactory())->createResponse());
        $avatarEntryPointInternal->run(new RequestWrapper($etagProbeReq), $etagProbeResp);
        $this->assertSame(200, $etagProbeResp->getStatusCode());
        $this->assertSame('blank', $etagProbeResp->getHeader('Etag'));

        // Blocker 4: invalid size on user WITH uploaded avatar must return blank (not HTTP 500),
        // and a parentType='Note' (relatedType=null) attachment on avatarId must NOT bypass Attachment ACL!
        $this->auth($adminAvatarUser->getUserName());
        $appAdmin2 = $this->createApplication(reuse: true);
        $this->setApplication($appAdmin2);
        $emAdmin = $this->getEntityManager();

        /** @var Note $secretNote */
        $secretNote = $emAdmin->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Secret admin note',
            'targetType' => Note::TARGET_SELF,
        ]);

        /** @var Attachment $noteAttachment */
        $noteAttachment = $emAdmin->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'secret-note-img.png',
            'type' => 'image/png',
            'size' => strlen($pngBytes),
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $secretNote->getId(),
            'contents' => $pngBytes,
        ]);

        // Give restrictedInternal their own readable user whose avatarId points to the forbidden Note attachment
        // AND test invalid size on victimWithAvatar as admin.
        $restrictedInternal->set('avatarId', $noteAttachment->getId());
        $emAdmin->saveEntity($restrictedInternal);

        $adminAvatarEp = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->create(Avatar::class);
        $badSizeReq = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withQueryParams([
                'entryPoint' => 'avatar',
                'id' => $victimWithAvatar->getId(),
                'size' => 'nonexistent_size',
            ]);
        $badSizeResp = new ResponseWrapper((new ResponseFactory())->createResponse());
        $adminAvatarEp->run(new RequestWrapper($badSizeReq), $badSizeResp);
        $this->assertSame(
            'blank',
            $badSizeResp->getHeader('Etag'),
            'SP-01: Invalid size on user with uploaded avatar must return blank instead of HTTP 500.'
        );

        $this->auth('restricted_avatar_u');
        $appRestricted2 = $this->createApplication(reuse: true);
        $this->setApplication($appRestricted2);

        $restrictedAvatarEp2 = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->create(Avatar::class);
        $noteAvatarResp = $this->runAvatarEntryPoint($restrictedAvatarEp2, $restrictedInternal->getId());
        $this->assertSame(
            'blank',
            $noteAvatarResp->getHeader('Etag'),
            'SP-01: Attachment with parentType=Note (relatedType=null) must NOT bypass Attachment ACL.'
        );
    }

    public function testBusyRangesEnforcesCalendarScopeAndAccessCheckEvenForLongRanges(): void
    {
        $em = $this->getEntityManager();

        /** @var WorkingTimeCalendar $wtc */
        $wtc = $em->createEntity(WorkingTimeCalendar::ENTITY_TYPE, [
            'name' => 'Secret Exec Schedule',
            'timeZone' => 'UTC',
            'weekday0' => false,
            'weekday1' => true,
            'weekday2' => true,
            'weekday3' => true,
            'weekday4' => true,
            'weekday5' => true,
            'weekday6' => false,
            'timeRanges' => [['09:00', '17:00']],
        ]);

        $targetUser = $this->createUser([
            'userName' => 'exec_calendar_target',
            'workingTimeCalendarId' => $wtc->getId(),
        ], []);

        $portal = $em->createEntity('Portal', ['name' => 'Portal BusyRanges']);
        $this->createUser([
            'userName' => 'portal_busy_u',
            'portalsIds' => [$portal->getId()],
        ], [
            'data' => [],
        ], true);

        // 1. Portal user calling GET /Timeline/busyRanges (> 20 days) must get Forbidden.
        $this->auth('portal_busy_u', portalId: $portal->getId());
        $appPortal = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($appPortal);

        $getBusyRanges = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->create(GetBusyRanges::class);

        $psrRequest = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/v1/Timeline/busyRanges')
            ->withQueryParams([
                'from' => '2026-01-01 00:00:00',
                'to' => '2026-02-15 00:00:00',
                'userIdList' => $targetUser->getId(),
            ]);

        $portalDenied = false;

        try {
            $getBusyRanges->process(new RequestWrapper($psrRequest));
        } catch (Forbidden) {
            $portalDenied = true;
        }

        $this->assertTrue(
            $portalDenied,
            'SP-02: Portal user must receive Forbidden on GET /Timeline/busyRanges.'
        );

        // 2. Internal user WITH Calendar scope but userCalendarPermission=no calling >20-day range
        //    must NOT receive targetUser's key or NonWorkingRange items.
        $this->auth('admin');
        $appAdmin = $this->createApplication(reuse: true);
        $this->setApplication($appAdmin);

        $lowPrivInternal = $this->createUser([
            'userName' => 'low_cal_internal',
            'workingTimeCalendarId' => $wtc->getId(),
        ], [
            'userCalendarPermission' => 'no',
            'data' => [
                'Calendar' => true,
            ],
        ]);

        $this->auth('low_cal_internal');
        $appLow = $this->createApplication(reuse: true);
        $this->setApplication($appLow);

        $calendarService = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->create(CalendarService::class);

        $map = $calendarService->fetchBusyRangesForUsers(
            [$targetUser->getId(), $lowPrivInternal->getId()],
            DateTimeField::fromString('2026-01-01 00:00:00'),
            DateTimeField::fromString('2026-02-15 00:00:00')
        );

        $this->assertArrayNotHasKey(
            $targetUser->getId(),
            $map,
            'SP-02: >20-day busyRanges must still run accessCheck() and omit unauthorized target users.'
        );
        $this->assertArrayHasKey(
            $lowPrivInternal->getId(),
            $map,
            'SP-02: Caller own working calendar ranges must still be returned.'
        );
        $this->assertNotEmpty(
            $map[$lowPrivInternal->getId()],
            'Caller own NonWorkingRange list must be populated.'
        );

        // 3. Blocker 1 regression: Internal user with Meeting access and Calendar=false
        //    MUST succeed on Meeting Scheduler busyRanges, while non-calendar entityType='Account'
        //    or user with neither Calendar nor any calendar scope MUST receive Forbidden.
        $this->auth('admin');
        $appAdminCal = $this->createApplication(reuse: true);
        $this->setApplication($appAdminCal);

        $meetingOnlyUser = $this->createUser([
            'userName' => 'meeting_only_sched_u',
            'workingTimeCalendarId' => $wtc->getId(),
        ], [
            'userCalendarPermission' => 'no',
            'data' => [
                'Calendar' => false,
                'Meeting' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                ],
                'Account' => [
                    'read' => 'all',
                ],
            ],
        ]);

        $noCalendarOrActivityUser = $this->createUser([
            'userName' => 'no_cal_no_act_u',
        ], [
            'data' => [
                'Calendar' => false,
                'Meeting' => false,
                'Call' => false,
                'Account' => [
                    'read' => 'all',
                ],
            ],
        ]);

        $this->auth('meeting_only_sched_u');
        $appMeetingOnly = $this->createApplication(reuse: true);
        $this->setApplication($appMeetingOnly);

        $meetingBusyRanges = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->create(GetBusyRanges::class);

        $meetingReq = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/v1/Timeline/busyRanges')
            ->withQueryParams([
                'from' => '2026-01-01 00:00:00',
                'to' => '2026-01-05 00:00:00',
                'userIdList' => $meetingOnlyUser->getId() . ',' . $targetUser->getId(),
                'entityType' => 'Meeting',
            ]);
        $meetingResp = $meetingBusyRanges->process(new RequestWrapper($meetingReq));
        $decodedMeetingResp = json_decode((string) $meetingResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey(
            $meetingOnlyUser->getId(),
            $decodedMeetingResp,
            'SP-02: Meeting user without Calendar scope must still be able to use Meeting Scheduler for own busy ranges.'
        );
        $this->assertArrayNotHasKey(
            $targetUser->getId(),
            $decodedMeetingResp,
            'SP-02: Meeting user with userCalendarPermission=no must not see unauthorized target user.'
        );

        // Passing non-calendar entityType='Account' must be rejected with Forbidden.
        $nonCalEntityDenied = false;

        try {
            $nonCalReq = (new ServerRequestFactory())
                ->createServerRequest('GET', '/api/v1/Timeline/busyRanges')
                ->withQueryParams([
                    'from' => '2026-01-01 00:00:00',
                    'to' => '2026-01-05 00:00:00',
                    'userIdList' => $meetingOnlyUser->getId(),
                    'entityType' => 'Account',
                ]);
            $meetingBusyRanges->process(new RequestWrapper($nonCalReq));
        } catch (Forbidden) {
            $nonCalEntityDenied = true;
        }

        $this->assertTrue($nonCalEntityDenied, 'SP-02: Non-calendar entityType=Account must throw Forbidden.');

        // User with neither Calendar nor any calendar/activity scope must be Forbidden.
        $this->auth('no_cal_no_act_u');
        $appNoCal = $this->createApplication(reuse: true);
        $this->setApplication($appNoCal);

        $noCalBusyRanges = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->create(GetBusyRanges::class);

        $noCalDenied = false;

        try {
            $noCalReq = (new ServerRequestFactory())
                ->createServerRequest('GET', '/api/v1/Timeline/busyRanges')
                ->withQueryParams([
                    'from' => '2026-01-01 00:00:00',
                    'to' => '2026-01-05 00:00:00',
                    'userIdList' => $targetUser->getId(),
                ]);
            $noCalBusyRanges->process(new RequestWrapper($noCalReq));
        } catch (Forbidden) {
            $noCalDenied = true;
        }

        $this->assertTrue(
            $noCalDenied,
            'SP-02: User with neither Calendar nor any busy-range activity scope must receive Forbidden.'
        );
    }

    #[NoTransaction]
    public function testWebSocketAclCheckDoesNotFallThroughForPortalUsersAndBlocksInactiveUsers(): void
    {
        $em = $this->getEntityManager();

        // Configure a baseline internal Role with Case/Note read+stream=all so that
        // falling through from processPortal() to internal AclManager would falsely grant access.
        $baselineRole = $em->createEntity('Role', [
            'name' => 'Baseline WS Fallthrough',
            'data' => (object) [
                'Case' => (object) ['read' => 'all', 'stream' => 'all'],
                'Note' => (object) ['read' => 'all'],
            ],
        ]);
        $this->setConfigParams([
            'aclStrictMode' => false,
            'baselineRoleId' => $baselineRole->getId(),
        ]);
        $this->reCreateApplication(reuse: false);
        $em = $this->getEntityManager();

        $accountA = $em->createEntity('Account', ['name' => 'Tenant A']);
        $accountB = $em->createEntity('Account', ['name' => 'Tenant B']);
        $contactA = $em->createEntity('Contact', ['accountId' => $accountA->getId()]);

        $activePortal = $em->createEntity('Portal', [
            'name' => 'Active Portal WS',
            'isActive' => true,
        ]);
        $inactivePortal = $em->createEntity('Portal', [
            'name' => 'Inactive Portal WS',
            'isActive' => false,
        ]);

        $portalUser = $this->createUser([
            'userName' => 'portal_ws_u',
            'portalsIds' => [$activePortal->getId()],
            'contactId' => $contactA->getId(),
            'accountsIds' => [$accountA->getId()],
        ], [
            'data' => [
                'Case' => [
                    'read' => 'account',
                    'stream' => 'account',
                ],
            ],
        ], true);

        $inactivePortalUser = $this->createUser([
            'userName' => 'portal_ws_inactive_p',
            'portalsIds' => [$inactivePortal->getId()],
            'contactId' => $contactA->getId(),
            'accountsIds' => [$accountA->getId()],
        ], [
            'data' => [
                'Case' => [
                    'read' => 'account',
                    'stream' => 'account',
                ],
            ],
        ], true);

        $deactivatedInternal = $this->createUser([
            'userName' => 'deactivated_ws_internal',
            'isActive' => false,
        ], [
            'data' => [
                'Case' => [
                    'read' => 'all',
                    'stream' => 'all',
                ],
            ],
        ]);

        /** @var CaseObj $ownPublicCase */
        $ownPublicCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Tenant A Public Case',
            'accountId' => $accountA->getId(),
            'isInternal' => false,
        ]);

        /** @var CaseObj $ownInternalCase */
        $ownInternalCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Tenant A Internal Case',
            'accountId' => $accountA->getId(),
            'isInternal' => true,
        ]);

        /** @var CaseObj $otherTenantCase */
        $otherTenantCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Tenant B Case',
            'accountId' => $accountB->getId(),
            'isInternal' => false,
        ]);

        /** @var Note $internalNote */
        $internalNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Secret internal staff note',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $ownPublicCase->getId(),
            'isInternal' => true,
        ]);

        // Ensure non-strict internal ACL would have granted read/stream if AclCheck fell through!
        $aclCheck = new AclCheck($this->getContainer());

        // 1. Portal user allowed on own public Case stream -> exit 0.
        $ioAllowed = $this->runAclCheck($aclCheck, $portalUser->getId(), 'Case', $ownPublicCase->getId(), 'stream');
        $this->assertSame(0, $ioAllowed->exitStatus, 'Portal user must pass AclCheck for own public Case stream.');

        // 2. Portal user DENIED on internal Case -> MUST NOT fall through to internal AclManager!
        $ioInternalCase = $this->runAclCheck($aclCheck, $portalUser->getId(), 'Case', $ownInternalCase->getId(), 'stream');
        $this->assertSame(
            1,
            $ioInternalCase->exitStatus,
            'SP-03: Portal user must fail AclCheck on isInternal=true Case (no fall-through to internal AclManager).'
        );

        // 3. Portal user DENIED on other tenant Case -> MUST NOT fall through!
        $ioOtherTenant = $this->runAclCheck($aclCheck, $portalUser->getId(), 'Case', $otherTenantCase->getId(), 'read');
        $this->assertSame(
            1,
            $ioOtherTenant->exitStatus,
            'SP-03: Portal user must fail AclCheck on Tenant B Case.'
        );

        // 4. Portal user DENIED on isInternal=true Note -> MUST NOT fall through!
        $ioInternalNote = $this->runAclCheck($aclCheck, $portalUser->getId(), 'Note', $internalNote->getId(), 'read');
        $this->assertSame(
            1,
            $ioInternalNote->exitStatus,
            'SP-03: Portal user must fail AclCheck on isInternal=true Note.'
        );

        // 5. Portal user on inactive portal -> MUST fail!
        $ioInactivePortal = $this->runAclCheck(
            $aclCheck,
            $inactivePortalUser->getId(),
            'Case',
            $ownPublicCase->getId(),
            'stream'
        );
        $this->assertSame(
            1,
            $ioInactivePortal->exitStatus,
            'SP-03: Portal user belonging only to inactive portal must fail AclCheck.'
        );

        // 6. Deactivated internal user -> MUST fail!
        $ioDeactivated = $this->runAclCheck(
            $aclCheck,
            $deactivatedInternal->getId(),
            'Case',
            $ownPublicCase->getId(),
            'read'
        );
        $this->assertSame(
            1,
            $ioDeactivated->exitStatus,
            'SP-03: Deactivated user must fail AclCheck.'
        );

        // 6b. Moderate #1: Portal user with TARGET_PORTALS Note requires portalId populated on portalUser,
        //     and non-stream boolean scope (Pipeline) with action=stream must fail.
        /** @var Note $portalTargetNote */
        $portalTargetNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Portal announcement',
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$activePortal->getId()],
            'isInternal' => false,
        ]);
        $ioPortalTargetNote = $this->runAclCheck(
            $aclCheck,
            $portalUser->getId(),
            'Note',
            $portalTargetNote->getId(),
            'read'
        );
        $this->assertSame(
            0,
            $ioPortalTargetNote->exitStatus,
            'SP-03: Portal user must pass AclCheck for TARGET_PORTALS Note targeting their active portal.'
        );

        $pipeline = $em->createEntity('Pipeline', [
            'name' => 'Sales Pipe',
            'entityType' => 'Opportunity',
        ]);
        $ioPipelineStream = $this->runAclCheck(
            $aclCheck,
            $portalUser->getId(),
            'Pipeline',
            $pipeline->getId(),
            'stream'
        );
        $this->assertSame(
            1,
            $ioPipelineStream->exitStatus,
            'SP-03: Non-stream boolean scope Pipeline must fail AclCheck for action=stream.'
        );

        // 7. MyReactionsService must NOT broadcast WebSocket events for isInternal=true notes.
        $submittedTopics = [];
        $mockWsSubmission = $this->createMock(WebSocketSubmission::class);
        $mockWsSubmission->method('submit')
            ->willReturnCallback(function (string $topic) use (&$submittedTopics): void {
                $submittedTopics[] = $topic;
            });

        $myReactions = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->createWith(MyReactionsService::class, [
                'webSocketSubmission' => $mockWsSubmission,
            ]);

        $myReactions->react($internalNote, 'Like');
        $this->assertSame(
            [],
            $submittedTopics,
            'SP-03: Reacting to isInternal=true note must NOT broadcast over shared Case WebSocket topic.'
        );
    }

    public function testSendTestEmailEnforcesPortalOwnershipAndAdminAuthorizationEvenWithEmptyPassword(): void
    {
        $em = $this->getEntityManager();

        $victimOwner = $this->createUser(['userName' => 'ea_owner_sp04'], [
            'data' => [
                'EmailAccountScope' => true,
            ],
        ]);
        $attackerInternal = $this->createUser(['userName' => 'ea_attacker_sp04'], [
            'data' => [
                'Email' => [
                    'read' => 'own',
                    'create' => 'yes',
                ],
            ],
        ]);

        /** @var EmailAccount $victimEmailAccount */
        $victimEmailAccount = $em->createEntity(EmailAccount::ENTITY_TYPE, [
            'name' => 'Victim Personal Account',
            'emailAddress' => 'victim@example.test',
            'assignedUserId' => $victimOwner->getId(),
            'smtpHandler' => 'FakeOAuthHandler',
        ]);

        /** @var InboundEmail $adminInbound */
        $adminInbound = $em->createEntity(InboundEmail::ENTITY_TYPE, [
            'name' => 'Admin Group Inbound',
            'emailAddress' => 'support@example.test',
            'smtpHandler' => 'FakeAdminOAuthHandler',
        ]);

        $portal = $em->createEntity('Portal', ['name' => 'Portal SendTest']);
        $this->createUser([
            'userName' => 'portal_sendtest_u',
            'portalsIds' => [$portal->getId()],
        ], [
            'data' => [
                'Email' => [
                    'read' => 'contact',
                    'create' => 'no',
                ],
            ],
        ], true);

        // 1. Portal user calling POST /Email/sendTest with password: "" and admin's InboundEmail id -> Forbidden!
        $this->auth('portal_sendtest_u', portalId: $portal->getId());
        $appPortal = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($appPortal);

        $handlerCalls = 0;
        $mockHandler = $this->createMock(HandlerProcessor::class);
        $mockHandler->method('handle')
            ->willReturnCallback(function (string $class, SmtpParams $params) use (&$handlerCalls): SmtpParams {
                $handlerCalls++;

                return $params;
            });

        $mockSender = $this->createMock(Sender::class);
        $mockEmailSender = $this->createMock(EmailSender::class);
        $mockEmailSender->method('withSmtpParams')->willReturn($mockSender);

        $portalSendService = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->createWith(SendService::class, [
                'handlerProcessor' => $mockHandler,
                'emailSender' => $mockEmailSender,
            ]);

        $postSendTest = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->createWith(PostSendTest::class, [
                'sendService' => $portalSendService,
            ]);

        $portalReq = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/Email/sendTest')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode([
                'server' => '127.0.0.1',
                'port' => 2525,
                'auth' => true,
                'username' => 'x',
                'password' => '',
                'emailAddress' => 'attacker@example.test',
                'type' => 'inboundEmail',
                'id' => $adminInbound->getId(),
            ], JSON_THROW_ON_ERROR)));

        $portalThrown = null;

        try {
            $postSendTest->process(new RequestWrapper($portalReq));
        } catch (Forbidden $e) {
            $portalThrown = $e;
        }

        $this->assertNotNull($portalThrown, 'SP-04: Portal user must be rejected on POST /Email/sendTest.');
        $this->assertNotSame(
            'Not allowed internal host.',
            $portalThrown->getMessage(),
            'SP-04: Portal rejection must happen BEFORE internal host / DNS SSRF probe.'
        );
        $this->assertSame(0, $handlerCalls, 'SP-04: SMTP handler must NEVER be invoked for portal user.');

        // 2. Non-admin internal user calling sendTestEmail with password="" on InboundEmail, other user's EmailAccount, or system SMTP -> ALL Forbidden!
        $this->auth('ea_attacker_sp04');
        $appAttacker = $this->createApplication(reuse: true);
        $this->setApplication($appAttacker);

        $attackerSendService = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->createWith(SendService::class, [
                'handlerProcessor' => $mockHandler,
                'emailSender' => $mockEmailSender,
            ]);

        $paramsEmptyPwd = SmtpParams::create('smtp.example.test', 587)
            ->withAuth(true)
            ->withUsername('u')
            ->withPassword('');

        // 2a. Admin InboundEmail with password: ""
        $caught = false;

        try {
            $attackerSendService->sendTestEmail(
                $paramsEmptyPwd,
                new TestSendData('attacker@example.test', 'inboundEmail', $adminInbound->getId(), null)
            );
        } catch (Forbidden) {
            $caught = true;
        }

        $this->assertTrue($caught, 'SP-04: Non-admin with password="" must be Forbidden on inboundEmail.');

        // 2b. Victim's EmailAccount with password: ""
        $caught = false;

        try {
            $attackerSendService->sendTestEmail(
                $paramsEmptyPwd,
                new TestSendData('attacker@example.test', 'emailAccount', $victimEmailAccount->getId(), null)
            );
        } catch (Forbidden) {
            $caught = true;
        }

        $this->assertTrue($caught, 'SP-04: Non-admin with password="" must be Forbidden on another user EmailAccount.');

        // 2c. System SMTP (type=null) with password: ""
        $caught = false;

        try {
            $attackerSendService->sendTestEmail(
                $paramsEmptyPwd,
                new TestSendData('attacker@example.test', null, null, null)
            );
        } catch (Forbidden) {
            $caught = true;
        }

        $this->assertTrue($caught, 'SP-04: Non-admin with password="" must be Forbidden on system SMTP test.');
        $this->assertSame(0, $handlerCalls, 'SP-04: Handler must NEVER be called on unauthorized sendTestEmail.');

        // 2d. Blocker 2: Non-admin internal user calling PostSendTest HTTP action with internal host
        //     must be rejected BEFORE HostCheck (no pre-auth DNS SSRF / internal host oracle),
        //     and malformed optional field types must throw BadRequest (not 500 TypeError).
        $attackerPostSendTest = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->createWith(PostSendTest::class, [
                'sendService' => $attackerSendService,
            ]);

        $internalSsrfReq = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/Email/sendTest')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode([
                'server' => '127.0.0.1',
                'port' => 2525,
                'auth' => true,
                'username' => 'u',
                'password' => '',
                'emailAddress' => 'attacker@example.test',
                'type' => 'inboundEmail',
                'id' => $adminInbound->getId(),
            ], JSON_THROW_ON_ERROR)));

        $internalSsrfThrown = null;

        try {
            $attackerPostSendTest->process(new RequestWrapper($internalSsrfReq));
        } catch (Forbidden $e) {
            $internalSsrfThrown = $e;
        }

        $this->assertNotNull($internalSsrfThrown, 'SP-04: Non-admin internal user must be rejected on PostSendTest.');
        $this->assertNotSame(
            'Not allowed internal host.',
            $internalSsrfThrown->getMessage(),
            'SP-04: Non-admin rejection must happen BEFORE HostCheck internal host / DNS probe.'
        );

        $badTypeReq = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/Email/sendTest')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode([
                'server' => 'smtp.example.test',
                'port' => 587,
                'emailAddress' => 'attacker@example.test',
                'type' => ['invalid'],
            ], JSON_THROW_ON_ERROR)));

        $badTypeCaught = false;

        try {
            $attackerPostSendTest->process(new RequestWrapper($badTypeReq));
        } catch (\Espo\Core\Exceptions\BadRequest) {
            $badTypeCaught = true;
        }

        $this->assertTrue($badTypeCaught, 'SP-04: Malformed optional field type must throw BadRequest, not TypeError.');

        // 3. Legitimate owner testing OWN EmailAccount still succeeds!
        $this->auth('ea_owner_sp04');
        $appOwner = $this->createApplication(reuse: true);
        $this->setApplication($appOwner);

        $ownerSendCalls = 0;
        $ownerSender = $this->createMock(Sender::class);
        $ownerSender->method('send')->willReturnCallback(function () use (&$ownerSendCalls): void {
            $ownerSendCalls++;
        });
        $ownerEmailSender = $this->createMock(EmailSender::class);
        $ownerEmailSender->method('withSmtpParams')->willReturn($ownerSender);

        $ownerSendService = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->createWith(SendService::class, [
                'handlerProcessor' => $mockHandler,
                'emailSender' => $ownerEmailSender,
            ]);

        $ownerSendService->sendTestEmail(
            $paramsEmptyPwd,
            new TestSendData('owner@example.test', 'emailAccount', $victimEmailAccount->getId(), $victimOwner->getId())
        );

        $this->assertSame(1, $ownerSendCalls, 'Owner testing own EmailAccount must succeed.');
        $this->assertSame(1, $handlerCalls, 'Owner SMTP handler must be called once.');
    }

    private function runAvatarEntryPoint(Avatar $entryPoint, string $userId): ResponseWrapper
    {
        $psrRequest = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withQueryParams([
                'entryPoint' => 'avatar',
                'id' => $userId,
                'size' => 'small',
            ]);

        $response = new ResponseWrapper((new ResponseFactory())->createResponse());
        $entryPoint->run(new RequestWrapper($psrRequest), $response);

        return $response;
    }

    private function runAclCheck(
        AclCheck $aclCheck,
        string $userId,
        string $scope,
        ?string $id,
        ?string $action
    ): object {
        $options = [
            'userId' => $userId,
            'scope' => $scope,
        ];

        if ($id !== null) {
            $options['id'] = $id;
        }

        if ($action !== null) {
            $options['action'] = $action;
        }

        $result = (object) [
            'exitStatus' => 0,
            'output' => '',
        ];

        $io = $this->createMock(IO::class);
        $io->method('setExitStatus')
            ->willReturnCallback(function (int $status) use ($result): void {
                $result->exitStatus = $status;
            });
        $io->method('write')
            ->willReturnCallback(function (string $text) use ($result): void {
                $result->output .= $text;
            });

        $aclCheck->run(new CommandParams($options, [], []), $io);

        return $result;
    }
}
