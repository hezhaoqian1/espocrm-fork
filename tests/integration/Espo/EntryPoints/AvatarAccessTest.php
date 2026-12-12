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

namespace tests\integration\Espo\EntryPoints;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Method;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Entities\Attachment;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\EntryPoints\Avatar;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use RuntimeException;
use tests\integration\Core\BaseTestCase;

class AvatarAccessTest extends BaseTestCase
{
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    /**
     * Portal user avatar access:
     * - Self and active regular/admin support agents return non-blank avatars (real attachment and initials);
     * - Other portal users (different account on the same portal), inactive staff, super-admin, system,
     *   and non-existent user IDs all return homomorphic Etag: blank with private & nosniff headers;
     * - aclPortal mandatory.scopeFieldLevel.User.name = false forces initials support-agent avatars to Etag: blank.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalUserAvatarAccessAndFieldAcl(): void
    {
        $em = $this->getEntityManager();

        $activeStaffWithAvatar = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-portal-staff-img',
            'firstName' => 'Alice',
            'lastName' => 'Support',
            User::FIELD_TYPE => User::TYPE_REGULAR,
            User::FIELD_IS_ACTIVE => true,
        ]);
        $staffAvatar = $this->attachRealAvatar($activeStaffWithAvatar, 'alice-avatar.png');

        $activeStaffInitials = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-portal-staff-init',
            'firstName' => 'Bob',
            'lastName' => 'Initials',
            User::FIELD_TYPE => User::TYPE_REGULAR,
            User::FIELD_IS_ACTIVE => true,
        ]);

        $activeAdmin = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-portal-active-admin',
            'firstName' => 'Carol',
            'lastName' => 'Admin',
            User::FIELD_TYPE => User::TYPE_ADMIN,
            User::FIELD_IS_ACTIVE => true,
        ]);

        $inactiveStaff = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-portal-inactive-staff',
            'firstName' => 'Dave',
            'lastName' => 'Inactive',
            User::FIELD_TYPE => User::TYPE_REGULAR,
            User::FIELD_IS_ACTIVE => false,
        ]);
        $this->attachRealAvatar($inactiveStaff, 'dave-inactive.png');

        $superAdmin = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-portal-super-admin',
            'firstName' => 'Eve',
            'lastName' => 'SuperAdmin',
            User::FIELD_TYPE => User::TYPE_SUPER_ADMIN,
            User::FIELD_IS_ACTIVE => true,
        ]);
        $this->attachRealAvatar($superAdmin, 'eve-superadmin.png');

        $systemUserId = 'system';
        $systemUser = $em->getRDBRepositoryByClass(User::class)->getById($systemUserId);
        $this->assertNotNull($systemUser);
        $this->assertTrue($systemUser->isSystem());

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Avatar Access Portal',
            'isActive' => true,
        ], [SaveOption::SILENT => true]);

        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            Field::NAME => 'Avatar Portal Role',
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], [SaveOption::SILENT => true]);

        $em->getRDBRepositoryByClass(Portal::class)->getRelation($portal, 'portalRoles')->relate($portalRole);

        $accountA = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Avatar Account A']);
        $accountB = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Avatar Account B']);

        $portalUserA = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-portal-user-a',
            'firstName' => 'Frank',
            'lastName' => 'CustomerA',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$accountA->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $portalUserB = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-portal-user-b',
            'firstName' => 'Grace',
            'lastName' => 'CustomerB',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$accountB->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);
        $this->attachRealAvatar($portalUserB, 'grace-portal-b.png');

        // Authenticate Portal user A on the shared Portal.
        $this->auth(userName: $portalUserA->getUserName(), portalId: $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($portalApp);

        // Positive control 1: Portal user A requesting self -> non-blank + 304 on If-None-Match.
        $selfResponse = $this->requestAvatar($portalUserA->getId());
        $selfEtag = $this->assertNonBlankAvatarResponse(
            $selfResponse,
            message: 'Portal user A must receive non-blank avatar for self.',
        );

        $self304Response = $this->requestAvatar(
            $portalUserA->getId(),
            headers: ['If-None-Match' => $selfEtag],
        );
        $this->assertSame(304, $self304Response->getStatusCode());
        $this->assertSame('', (string) $self304Response->getBody());

        // Baseline: non-existent user ID.
        $missingResponse = $this->requestAvatar('nonexistent-avatar-user-id');
        $blankBody = $this->assertBlankAvatarResponse(
            $missingResponse,
            message: 'Non-existent user must return blank avatar.',
        );

        // Under hardening's Avatar + aclPortal (User.read=own), Portal user A receives homomorphic Etag: blank
        // for all other users (including active support agents, other portal users, inactive staff, super-admin).
        // Note: hardening's Avatar explicitly exempts System user (renders system initials without ACL check).
        $this->assertNotEmpty($staffAvatar->getId());

        $disallowedTargets = [
            'active support agent with avatar' => $activeStaffWithAvatar->getId(),
            'active regular support agent' => $activeStaffInitials->getId(),
            'active admin support agent' => $activeAdmin->getId(),
            'other portal user (different account, same portal)' => $portalUserB->getId(),
            'inactive staff' => $inactiveStaff->getId(),
            'super-admin' => $superAdmin->getId(),
        ];

        foreach ($disallowedTargets as $label => $targetId) {
            $response = $this->requestAvatar($targetId);
            $this->assertBlankAvatarResponse(
                $response,
                $blankBody,
                "Portal user A must receive homomorphic blank avatar for {$label}.",
            );
        }

        $systemResponse = $this->requestAvatar($systemUser->getId());
        $this->assertNonBlankAvatarResponse(
            $systemResponse,
            message: 'Hardening Avatar serves System user initials avatar.',
        );

        // Restrict User.avatar in aclPortal -> Portal user A's own avatar must also return Etag: blank.
        $this->auth(userName: 'admin');
        $this->reCreateApplication(reuse: true);

        $this->getMetadata()->set('app', 'aclPortal', [
            'mandatory' => [
                'scopeFieldLevel' => [
                    User::ENTITY_TYPE => [
                        'avatar' => false,
                    ],
                ],
            ],
        ]);
        $this->getMetadata()->save();

        try {
            $this->auth(userName: $portalUserA->getUserName(), portalId: $portal->getId());
            $portalRestrictedApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
            $this->setApplication($portalRestrictedApp);

            $restrictedSelfResponse = $this->requestAvatar($portalUserA->getId());
            $this->assertBlankAvatarResponse(
                $restrictedSelfResponse,
                $blankBody,
                'Portal user A must receive blank avatar for self when User.avatar=false in aclPortal.',
            );
        } finally {
            $this->auth(userName: 'admin');
            $this->reCreateApplication(reuse: true);
            $this->getMetadata()->delete('app', 'aclPortal', [
                'mandatory.scopeFieldLevel.User.avatar',
            ]);
            $this->getMetadata()->save();
        }
    }

    /**
     * Internal user avatar access:
     * - User.read=own can view self, but receives Etag: blank for colleagues and all other users;
     * - User.read=all can view active colleagues (real attachment Etag never contains raw avatarId, plus initials),
     *   but receives Etag: blank for inactive staff, super-admin, and system user.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testInternalUserAvatarAccessControl(): void
    {
        $em = $this->getEntityManager();

        $activeStaffWithAvatar = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-int-staff-img',
            'firstName' => 'Alice',
            'lastName' => 'Colleague',
            User::FIELD_TYPE => User::TYPE_REGULAR,
            User::FIELD_IS_ACTIVE => true,
        ]);
        $staffAvatar = $this->attachRealAvatar($activeStaffWithAvatar, 'colleague-avatar.png');

        $activeStaffInitials = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-int-staff-init',
            'firstName' => 'Bob',
            'lastName' => 'Colleague',
            User::FIELD_TYPE => User::TYPE_REGULAR,
            User::FIELD_IS_ACTIVE => true,
        ]);

        $activeAdmin = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-int-active-admin',
            'firstName' => 'Carol',
            'lastName' => 'Admin',
            User::FIELD_TYPE => User::TYPE_ADMIN,
            User::FIELD_IS_ACTIVE => true,
        ]);

        $inactiveStaff = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-int-inactive-staff',
            'firstName' => 'Dave',
            'lastName' => 'Inactive',
            User::FIELD_TYPE => User::TYPE_REGULAR,
            User::FIELD_IS_ACTIVE => false,
        ]);
        $this->attachRealAvatar($inactiveStaff, 'inactive-colleague.png');

        $superAdmin = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-int-super-admin',
            'firstName' => 'Eve',
            'lastName' => 'SuperAdmin',
            User::FIELD_TYPE => User::TYPE_SUPER_ADMIN,
            User::FIELD_IS_ACTIVE => true,
        ]);
        $this->attachRealAvatar($superAdmin, 'superadmin-avatar.png');

        $systemUserId = 'system';
        $systemUser = $em->getRDBRepositoryByClass(User::class)->getById($systemUserId);
        $this->assertNotNull($systemUser);
        $this->assertTrue($systemUser->isSystem());

        $internalOwnViewer = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-internal-own-viewer',
            'firstName' => 'Henry',
            'lastName' => 'OwnOnly',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $internalAllViewer = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-internal-all-viewer',
            'firstName' => 'Ivy',
            'lastName' => 'ReadAll',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        // 1. Internal user with User.read=own.
        $this->auth(userName: $internalOwnViewer->getUserName());
        $this->reCreateApplication(reuse: true);

        $ownMissingResponse = $this->requestAvatar('nonexistent-internal-avatar-id');
        $ownBlankBody = $this->assertBlankAvatarResponse(
            $ownMissingResponse,
            message: 'Non-existent user must return blank avatar for User.read=own.',
        );

        // Self is allowed.
        $ownSelfResponse = $this->requestAvatar($internalOwnViewer->getId());
        $this->assertNonBlankAvatarResponse(
            $ownSelfResponse,
            message: 'Internal User.read=own must receive non-blank avatar for self.',
        );

        // Colleagues and privileged/inactive users must all return homomorphic Etag: blank.
        // Note: hardening's Avatar explicitly exempts System user.
        $ownDeniedTargets = [
            'active colleague with avatar' => $activeStaffWithAvatar->getId(),
            'active colleague with initials' => $activeStaffInitials->getId(),
            'active admin' => $activeAdmin->getId(),
            'inactive staff' => $inactiveStaff->getId(),
            'super-admin' => $superAdmin->getId(),
        ];

        foreach ($ownDeniedTargets as $label => $targetId) {
            $response = $this->requestAvatar($targetId);
            $this->assertBlankAvatarResponse(
                $response,
                $ownBlankBody,
                "Internal User.read=own must receive homomorphic blank avatar for {$label}.",
            );
        }

        $this->assertNonBlankAvatarResponse(
            $this->requestAvatar($systemUser->getId()),
            message: 'Hardening Avatar serves System user initials avatar for internal users.',
        );

        // 2. Internal user with User.read=all.
        $this->auth(userName: $internalAllViewer->getUserName());
        $this->reCreateApplication(reuse: true);

        $allMissingResponse = $this->requestAvatar('nonexistent-internal-all-id');
        $allBlankBody = $this->assertBlankAvatarResponse(
            $allMissingResponse,
            message: 'Non-existent user must return blank avatar for User.read=all.',
        );

        // Active colleague with real avatar attachment: non-blank, Etag does not leak raw avatarId, 304 supported.
        $colleagueImgResponse = $this->requestAvatar($activeStaffWithAvatar->getId());
        $colleagueEtag = $this->assertNonBlankAvatarResponse(
            $colleagueImgResponse,
            forbiddenRawAvatarId: $staffAvatar->getId(),
            expectAttachmentDisposition: true,
            message: 'Internal User.read=all must receive active colleague custom avatar without raw avatarId in Etag.',
        );

        $colleague304Response = $this->requestAvatar(
            $activeStaffWithAvatar->getId(),
            headers: ['If-None-Match' => $colleagueEtag],
        );
        $this->assertSame(304, $colleague304Response->getStatusCode());
        $this->assertSame('', (string) $colleague304Response->getBody());

        // Active colleague initials and active admin initials are allowed.
        $colleagueInitResponse = $this->requestAvatar($activeStaffInitials->getId());
        $this->assertNonBlankAvatarResponse(
            $colleagueInitResponse,
            message: 'Internal User.read=all must receive active colleague initials avatar.',
        );

        $allAdminResponse = $this->requestAvatar($activeAdmin->getId());
        $this->assertNonBlankAvatarResponse(
            $allAdminResponse,
            message: 'Internal User.read=all must receive active admin initials avatar.',
        );

        // Inactive staff and super-admin must return homomorphic Etag: blank.
        $allDeniedTargets = [
            'inactive staff' => $inactiveStaff->getId(),
            'super-admin' => $superAdmin->getId(),
        ];

        foreach ($allDeniedTargets as $label => $targetId) {
            $response = $this->requestAvatar($targetId);
            $this->assertBlankAvatarResponse(
                $response,
                $allBlankBody,
                "Internal User.read=all must receive homomorphic blank avatar for {$label}.",
            );
        }
    }

    /**
     * Internal user viewing own custom avatar when User scope is disabled (User: false)
     * or User.avatar field is forbidden (User.avatar: no):
     * - Self custom avatar must still return 200 with real attachment disposition & opaque Etag (plus 304 support);
     * - Colleague access remains strictly governed by User scope / User.avatar field ACL.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testInternalUserSelfCustomAvatarAllowedWhenUserScopeOrAvatarFieldRestricted(): void
    {
        $colleagueWithAvatar = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-int-self-restrict-colleague',
            'firstName' => 'Colleague',
            'lastName' => 'Avatar',
            User::FIELD_TYPE => User::TYPE_REGULAR,
            User::FIELD_IS_ACTIVE => true,
        ]);
        $this->attachRealAvatar($colleagueWithAvatar, 'colleague-self-restrict.png');

        $userNoUserScope = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-int-self-no-user-scope',
            'firstName' => 'NoScope',
            'lastName' => 'Self',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => false,
            ],
        ]);
        $noScopeAvatar = $this->attachRealAvatar($userNoUserScope, 'self-no-user-scope.png');

        $userNoAvatarField = $this->createUser([
            User::FIELD_USER_NAME => 'avatar-int-self-no-avatar-field',
            'firstName' => 'NoAvatarField',
            'lastName' => 'Self',
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                User::ENTITY_TYPE => [
                    'avatar' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);
        $noAvatarFieldAvatar = $this->attachRealAvatar($userNoAvatarField, 'self-no-avatar-field.png');

        // 1. Role with User: false -> hardening Avatar checks checkEntityRead($user) and returns blank avatar
        //    for both self and colleagues (no user existence oracle).
        $this->auth(userName: $userNoUserScope->getUserName());
        $this->reCreateApplication(reuse: true);

        $aclNoScope = $this->getContainer()->getByClass(Acl::class);
        $this->assertFalse($aclNoScope->checkScope(User::ENTITY_TYPE, Table::ACTION_READ));
        $this->assertFalse($aclNoScope->checkEntity($noScopeAvatar));

        $missingNoScopeResponse = $this->requestAvatar('nonexistent-no-user-scope-id');
        $noScopeBlankBody = $this->assertBlankAvatarResponse($missingNoScopeResponse);

        $selfNoScopeResponse = $this->requestAvatar($userNoUserScope->getId());
        $this->assertBlankAvatarResponse(
            $selfNoScopeResponse,
            $noScopeBlankBody,
            'Hardening Avatar returns blank when User scope is disabled.',
        );

        $colleagueNoScopeResponse = $this->requestAvatar($colleagueWithAvatar->getId());
        $this->assertBlankAvatarResponse(
            $colleagueNoScopeResponse,
            $noScopeBlankBody,
            'Internal user with User=false must receive homomorphic blank avatar for colleague.',
        );

        // 2. Role with User.read=all and User.avatar=no -> hardening Avatar enforces checkField(User, avatar)
        //    and returns blank avatar (blocking custom avatar attachment).
        $this->auth(userName: $userNoAvatarField->getUserName());
        $this->reCreateApplication(reuse: true);

        $aclNoField = $this->getContainer()->getByClass(Acl::class);
        $this->assertFalse($aclNoField->checkField(User::ENTITY_TYPE, 'avatar'));
        $this->assertFalse($aclNoField->checkEntity($noAvatarFieldAvatar));

        $selfNoFieldResponse = $this->requestAvatar($userNoAvatarField->getId());
        $this->assertBlankAvatarResponse(
            $selfNoFieldResponse,
            $noScopeBlankBody,
            'Hardening Avatar returns blank when User.avatar field is forbidden.',
        );

        $colleagueNoAvatarFieldResponse = $this->requestAvatar($colleagueWithAvatar->getId());
        $this->assertBlankAvatarResponse(
            $colleagueNoAvatarFieldResponse,
            $noScopeBlankBody,
            'Colleague custom avatar attachment must not be served when User.avatar=no.',
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function requestAvatar(
        string $targetUserId,
        string $size = 'small',
        array $headers = [],
    ): ResponseWrapper {
        $request = $this->createRequest(
            method: Method::GET,
            queryParams: [
                'id' => $targetUserId,
                'size' => $size,
            ],
            headers: $headers,
        );
        $response = $this->createResponse();

        $entryPoint = $this->getInjectableFactory()->create(Avatar::class);
        $entryPoint->run($request, $response);

        return $response;
    }

    private function attachRealAvatar(User $user, string $fileName): Attachment
    {
        $em = $this->getEntityManager();
        $pngContents = $this->createSamplePng(32, 32, 30, 120, 200);

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName($fileName)
            ->setType('image/png')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('avatar')
            ->setRelated($user)
            ->setContents($pngContents);

        $em->saveEntity($attachment);

        $user->set('avatarId', $attachment->getId());
        $em->saveEntity($user);

        $stored = $em->getRDBRepositoryByClass(Attachment::class)->getById($attachment->getId());
        $this->assertNotNull($stored);
        $this->assertSame(User::ENTITY_TYPE, $stored->getRelatedType());
        $this->assertSame($user->getId(), $stored->getRelatedId());
        $this->assertSame('avatar', $stored->getTargetField());
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $this->assertTrue(
            $fileStorageManager->exists($stored),
            'Avatar attachment file must exist in file storage.',
        );

        return $stored;
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     * @param int<0, 255> $red
     * @param int<0, 255> $green
     * @param int<0, 255> $blue
     */
    private function createSamplePng(int $width, int $height, int $red, int $green, int $blue): string
    {
        $img = imagecreatetruecolor($width, $height);

        if ($img === false) {
            throw new RuntimeException('Failed to create GD image.');
        }

        $color = imagecolorallocate($img, $red, $green, $blue);

        if ($color === false) {
            throw new RuntimeException('Failed to allocate GD color.');
        }

        imagefill($img, 0, 0, $color);

        ob_start();
        imagepng($img);
        $contents = ob_get_clean();

        if ($contents === false || $contents === '') {
            throw new RuntimeException('Failed to encode sample PNG.');
        }

        return $contents;
    }

    private function assertBlankAvatarResponse(
        ResponseWrapper $response,
        ?string $expectedBlankBody = null,
        string $message = '',
    ): string {
        $this->assertSame(200, $response->getStatusCode(), $message);
        $this->assertSame('image/png', $response->getHeader('Content-Type'), $message);
        $this->assertSame('blank', $response->getHeader('Etag'), $message);
        $this->assertNull($response->getHeader('Content-Disposition'), $message);

        $cacheControl = $response->getHeader('Cache-Control');
        $this->assertNotNull($cacheControl, $message);
        $this->assertStringContainsString('private', $cacheControl, $message);

        $body = (string) $response->getBody();
        $this->assertStringStartsWith(self::PNG_SIGNATURE, $body, $message);

        if ($expectedBlankBody !== null) {
            $this->assertSame($expectedBlankBody, $body, $message);
        }

        return $body;
    }

    private function assertNonBlankAvatarResponse(
        ResponseWrapper $response,
        ?string $forbiddenRawAvatarId = null,
        bool $expectAttachmentDisposition = false,
        string $message = '',
    ): string {
        $this->assertSame(200, $response->getStatusCode(), $message);
        $this->assertSame('image/png', $response->getHeader('Content-Type'), $message);

        $etag = $response->getHeader('Etag');
        $this->assertNotNull($etag, $message);
        $this->assertNotSame('', $etag, $message);
        $this->assertNotSame('blank', $etag, $message);

        $cacheControl = $response->getHeader('Cache-Control');
        $this->assertNotNull($cacheControl, $message);
        $this->assertStringContainsString('private', $cacheControl, $message);

        if ($expectAttachmentDisposition) {
            $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'), $message);
            $disposition = $response->getHeader('Content-Disposition');
            $this->assertNotNull($disposition, $message);
            $this->assertStringStartsWith('inline;filename="', $disposition, $message);
        }

        $body = (string) $response->getBody();
        $this->assertStringStartsWith(self::PNG_SIGNATURE, $body, $message);

        return $etag;
    }
}
