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

namespace tests\integration\Espo\UserSecurity;

use Espo\Controllers\AuthToken as AuthTokenController;
use Espo\Controllers\DashboardTemplate as DashboardTemplateController;
use Espo\Core\Authentication\TwoFactor\Email\EmailLogin;
use Espo\Core\Authentication\TwoFactor\Email\Util as TwoFactorEmailUtil;
use Espo\Core\Authentication\TwoFactor\Sms\Util as TwoFactorSmsUtil;
use Espo\Core\Authentication\TwoFactor\Totp\TotpLogin;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\MassAction\Data as MassActionData;
use Espo\Core\MassAction\Params as MassActionParams;
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Utils\Json;
use Espo\Entities\AuthToken;
use Espo\Entities\DashboardTemplate;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Tools\Dashboard\Service as DashboardService;
use Espo\Tools\OAuthServer\Entities\AccessToken as OAuthAccessToken;
use Espo\Tools\OAuthServer\Record\MassActions\RevokeMassAction;
use Espo\Tools\UserSecurity\Api\GetUserAcl;
use Espo\Tools\UserSecurity\Api\PostApiKeyGenerate;
use Espo\Tools\UserSecurity\Api\PostRevokeAllAuthenticationTokens;
use Espo\Tools\UserSecurity\Api\PutPassword;
use Espo\Tools\UserSecurity\Password\Service as PasswordService;
use Espo\Tools\UserSecurity\Service as UserSecurityService;
use Espo\Tools\UserSecurity\TwoFactor\EmailService as TwoFactorEmailService;
use Espo\Tools\UserSecurity\TwoFactor\SmsService as TwoFactorSmsService;
use tests\integration\Core\BaseTestCase;

class UserSecurityHardeningTest extends BaseTestCase
{
    public function testF3RegularAdminCannotEscalateAgainstSuperAdminOrBypassPasswordCheck(): void
    {
        $em = $this->getEntityManager();

        $this->setConfigParams([
            'auth2FA' => true,
            'auth2FAInPortal' => false,
            'auth2FAMethodList' => ['Totp', 'Email', 'Sms'],
        ]);

        $superAdmin = $this->createUser([
            'userName' => 'us_super_admin',
            'type' => User::TYPE_SUPER_ADMIN,
            'password' => 'SuperPass123!',
            'emailAddress' => 'super-us@example.test',
        ], []);

        $regularAdmin = $this->createUser([
            'userName' => 'us_regular_admin',
            'type' => User::TYPE_ADMIN,
            'password' => 'AdminPass123!',
            'emailAddress' => 'admin-us@example.test',
        ], []);

        $regularUser = $this->createUser([
            'userName' => 'us_regular_user',
            'type' => User::TYPE_REGULAR,
            'password' => 'UserPass123!',
            'emailAddress' => 'regular-us@example.test',
        ], []);

        $apiUser = $this->createUser([
            'userName' => 'us_api_user',
            'type' => User::TYPE_API,
        ], []);

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'US Hardening Portal',
            'isActive' => true,
        ]);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'USPortalContact',
        ]);
        $portalUser = $this->createUser([
            'userName' => 'us_portal_user',
            'portalsIds' => [$portal->getId()],
            'contactId' => $contact->getId(),
            'emailAddress' => 'portal-us@example.test',
        ], [], true);

        // Enable 2FA on super-admin and regular user.
        foreach ([$superAdmin, $regularUser] as $u) {
            /** @var UserData $ud */
            $ud = $em->getRepositoryByClass(UserData::class)->getByUserId($u->getId());
            $ud->set([
                'auth2FA' => true,
                'auth2FAMethod' => 'Totp',
            ]);
            $em->saveEntity($ud);
        }

        // Authenticate as regular admin (NOT super-admin).
        $this->authenticate('us_regular_admin', password: 'AdminPass123!');
        $this->assertSame(
            $regularAdmin->getId(),
            $this->getContainer()->getByClass(User::class)->getId()
        );

        $usService = $this->getInjectableFactory()->create(UserSecurityService::class);

        // 1. Regular admin MUST NOT read or disable super-admin or system 2FA.
        foreach ([$superAdmin->getId(), 'system'] as $protectedId) {
            $readBlocked = false;
            try {
                $usService->read($protectedId);
            } catch (Forbidden) {
                $readBlocked = true;
            }
            $this->assertTrue($readBlocked, "F3: Regular admin must not read UserSecurity for {$protectedId}.");

            $disableBlocked = false;
            try {
                $usService->update($protectedId, (object) [
                    'auth2FA' => false,
                    'password' => 'AdminPass123!',
                ]);
            } catch (Forbidden) {
                $disableBlocked = true;
            }
            $this->assertTrue($disableBlocked, "F3: Regular admin must not disable 2FA for {$protectedId}.");

            $setupBlocked = false;
            try {
                $usService->getTwoFactorUserSetupData($protectedId, (object) [
                    'password' => 'AdminPass123!',
                    'auth2FAMethod' => 'Totp',
                    'reset' => true,
                ]);
            } catch (Forbidden) {
                $setupBlocked = true;
            }
            $this->assertTrue($setupBlocked, "F3: Regular admin must not reset/setup 2FA for {$protectedId}.");
        }

        // Confirm super-admin 2FA remained enabled in DB.
        $superUd = $this->getEntityManager()->getRepositoryByClass(UserData::class)->getByUserId($superAdmin->getId());
        $this->assertTrue($superUd->getAuth2FA(), 'F3: Super-admin 2FA must remain intact.');

        // 2. Regular admin modifying another regular user's 2FA MUST verify acting admin's own password!
        $wrongPassBlocked = false;
        try {
            $usService->update($regularUser->getId(), (object) [
                'auth2FA' => false,
                'password' => 'completely-wrong-password',
            ]);
        } catch (Forbidden) {
            $wrongPassBlocked = true;
        }
        $this->assertTrue(
            $wrongPassBlocked,
            'F3: Admin updating another user 2FA with wrong password must throw Forbidden.'
        );

        // With correct acting admin password, disabling regular user's 2FA succeeds.
        $updated = $usService->update($regularUser->getId(), (object) [
            'auth2FA' => false,
            'password' => 'AdminPass123!',
        ]);
        $this->assertFalse($updated->auth2FA);

        // 3. TwoFactor\EmailService & SmsService: block super-admin, system, api, and portal (when auth2FAInPortal=false)
        //    BEFORE ever invoking Email\Util or Sms\Util (verified with mock Util expecting never()).
        $mockEmailUtil = $this->createMock(TwoFactorEmailUtil::class);
        $mockEmailUtil->expects($this->never())->method('sendCode');
        $mockEmailUtil->expects($this->never())->method('storeEmailAddress');
        $tfEmail = $this->getInjectableFactory()->createWithBinding(
            TwoFactorEmailService::class,
            BindingContainerBuilder::create()->bindInstance(TwoFactorEmailUtil::class, $mockEmailUtil)->build()
        );

        $mockSmsUtil = $this->createMock(TwoFactorSmsUtil::class);
        $mockSmsUtil->expects($this->never())->method('sendCode');
        $mockSmsUtil->expects($this->never())->method('storePhoneNumber');
        $tfSms = $this->getInjectableFactory()->createWithBinding(
            TwoFactorSmsService::class,
            BindingContainerBuilder::create()->bindInstance(TwoFactorSmsUtil::class, $mockSmsUtil)->build()
        );

        foreach ([$superAdmin->getId(), 'system', $apiUser->getId(), $portalUser->getId()] as $blockedTargetId) {
            $emailBlocked = false;
            try {
                $tfEmail->sendCode($blockedTargetId, 'attacker@example.test');
            } catch (Forbidden) {
                $emailBlocked = true;
            }
            $this->assertTrue($emailBlocked, "F3: TwoFactor\\EmailService must reject target {$blockedTargetId} before Util.");

            $smsBlocked = false;
            try {
                $tfSms->sendCode($blockedTargetId, '+15550001111');
            } catch (Forbidden) {
                $smsBlocked = true;
            }
            $this->assertTrue($smsBlocked, "F3: TwoFactor\\SmsService must reject target {$blockedTargetId} before Util.");
        }

        // 4. Password\Service::createAndSendPasswordRecovery() must throw Forbidden for super-admin & system.
        $pwService = $this->getInjectableFactory()->create(PasswordService::class);
        foreach ([$superAdmin->getId(), 'system'] as $protectedId) {
            $recBlocked = false;
            try {
                $pwService->createAndSendPasswordRecovery($protectedId);
            } catch (Forbidden) {
                $recBlocked = true;
            }
            $this->assertTrue($recBlocked, "F3: Password recovery must throw Forbidden for {$protectedId}.");
        }

        // 5. PostRevokeAllAuthenticationTokens must reject super-admin, system, and api targets.
        $revokeAction = $this->getInjectableFactory()->create(PostRevokeAllAuthenticationTokens::class);
        foreach ([$superAdmin->getId(), 'system', $apiUser->getId()] as $blockedTargetId) {
            $revokeBlocked = false;
            try {
                $revokeAction->process($this->createRequest('POST', routeParams: ['id' => $blockedTargetId]));
            } catch (Forbidden) {
                $revokeBlocked = true;
            }
            $this->assertTrue($revokeBlocked, "F3: PostRevokeAllAuthenticationTokens must reject {$blockedTargetId}.");
        }

        // 6. DashboardTemplate deployToUsers & deployToTeam must protect super-admin/system/portal/api.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $team = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Dashboard Protect Team']);
        foreach ([$superAdmin, $regularUser, $portalUser, $apiUser] as $member) {
            $em->getRelation($team, 'users')->relate($member);
        }

        $origSuperLayout = [(object) ['name' => 'SuperOwnTab', 'layout' => []]];
        $superPrefs = $em->getEntityById(Preferences::ENTITY_TYPE, $superAdmin->getId());
        $superPrefs->set('dashboardLayout', $origSuperLayout);
        $em->saveEntity($superPrefs);

        $templateLayout = [(object) ['name' => 'AdminPushedTab', 'layout' => []]];
        $template = $em->createEntity(DashboardTemplate::ENTITY_TYPE, [
            'name' => 'Test Deploy Template',
            'layout' => $templateLayout,
            'dashletsOptions' => (object) [],
        ]);

        $this->authenticate('us_regular_admin', password: 'AdminPass123!');
        $dashService = $this->getInjectableFactory()->create(DashboardService::class);

        // deployTemplateToUsers targeting [regularUser, superAdmin] must throw Forbidden atomically (neither updated).
        $deploySuperBlocked = false;
        try {
            $dashService->deployTemplateToUsers($template->getId(), [$regularUser->getId(), $superAdmin->getId()]);
        } catch (Forbidden) {
            $deploySuperBlocked = true;
        }
        $this->assertTrue($deploySuperBlocked, 'F3: deployTemplateToUsers must reject super-admin target for regular admin.');

        $regularBeforeTeamDeploy = $this->getEntityManager()->getEntityById(Preferences::ENTITY_TYPE, $regularUser->getId());
        $this->assertNotSame(
            'AdminPushedTab',
            $regularBeforeTeamDeploy->get('dashboardLayout')[0]->name ?? null,
            'F3: Atomic deployTemplateToUsers failure must leave earlier eligible users in the batch untouched.'
        );

        $deploySystemBlocked = false;
        try {
            $dashService->deployTemplateToUsers($template->getId(), ['system']);
        } catch (Forbidden) {
            $deploySystemBlocked = true;
        }
        $this->assertTrue($deploySystemBlocked, 'F3: deployTemplateToUsers must reject system target.');

        // deployTemplateToTeam skips super-admin/portal/api while updating eligible regular user.
        $dashService->deployTemplateToTeam($template->getId(), $team->getId());

        $this->authenticate(null);
        $reloadedSuperPrefs = $this->getEntityManager()->getEntityById(Preferences::ENTITY_TYPE, $superAdmin->getId());
        $this->assertSame(
            'SuperOwnTab',
            $reloadedSuperPrefs->get('dashboardLayout')[0]->name ?? null,
            'F3: deployTemplateToTeam by regular admin must NOT overwrite super-admin dashboard.'
        );
        $reloadedRegularPrefs = $this->getEntityManager()->getEntityById(Preferences::ENTITY_TYPE, $regularUser->getId());
        $this->assertSame(
            'AdminPushedTab',
            $reloadedRegularPrefs->get('dashboardLayout')[0]->name ?? null,
            'F3: deployTemplateToTeam must still update eligible regular team member.'
        );

        // Non-string/non-array payloads on DashboardTemplate controller return BadRequest (not TypeError).
        $this->authenticate('us_regular_admin', password: 'AdminPass123!');
        $dashController = $this->getInjectableFactory()->create(DashboardTemplateController::class);
        $badPayloadBlocked = false;
        try {
            $dashController->postActionDeployToUsers(
                $this->createRequest(
                    'POST',
                    headers: ['Content-Type' => 'application/json'],
                    body: Json::encode(['id' => $template->getId(), 'userIdList' => [123]]),
                )
            );
        } catch (BadRequest) {
            $badPayloadBlocked = true;
        }
        $this->assertTrue($badPayloadBlocked, 'F3: Non-string userIdList elements must throw BadRequest.');
    }

    public function testForcedTwoFactorNullMethodBypassActive2faOverwriteAndTokenAcl(): void
    {
        $em = $this->getEntityManager();

        $this->setConfigParams([
            'auth2FA' => true,
            'auth2FAForced' => true,
            'auth2FAInPortal' => false,
            'auth2FAMethodList' => [TotpLogin::NAME, EmailLogin::NAME],
        ]);

        $superAdmin = $this->createUser([
            'userName' => 'b1e_super_admin',
            'password' => 'SuperPass123!',
            'type' => User::TYPE_SUPER_ADMIN,
        ], []);

        $regularAdmin = $this->createUser([
            'userName' => 'b1e_regular_admin',
            'password' => 'AdminPass123!',
            'type' => User::TYPE_ADMIN,
        ], []);

        $regularUser = $this->createUser([
            'userName' => 'b1e_regular_user',
            'password' => 'UserPass123!',
            'type' => User::TYPE_REGULAR,
            'emailAddressData' => [
                (object) ['emailAddress' => 'b1e-primary@example.test', 'primary' => true],
                (object) ['emailAddress' => 'b1e-secondary@example.test', 'primary' => false],
            ],
        ], []);

        // 1. BUG-53a: {"auth2FA": true, "auth2FAMethod": null} MUST be rejected with BadRequest
        //    (previously bypassed forced 2FA and logged in with zero 2FA challenge).
        $this->authenticate('b1e_regular_user', password: 'UserPass123!');
        $userSecService = $this->getInjectableFactory()->create(UserSecurityService::class);

        $nullMethodBlocked = false;
        try {
            $userSecService->update($regularUser->getId(), (object) [
                'auth2FA' => true,
                'auth2FAMethod' => null,
                'password' => 'UserPass123!',
            ]);
        } catch (BadRequest) {
            $nullMethodBlocked = true;
        }
        $this->assertTrue(
            $nullMethodBlocked,
            'BUG-53a: Enabling auth2FA=true with null/empty auth2FAMethod must throw BadRequest.'
        );

        // Non-string code on verifyData() must throw BadRequest (not 500 TypeError).
        $nonStringCodeBlocked = false;
        try {
            $userSecService->update($regularUser->getId(), (object) [
                'auth2FA' => true,
                'auth2FAMethod' => TotpLogin::NAME,
                'code' => ['not-a-string'],
                'password' => 'UserPass123!',
            ]);
        } catch (BadRequest) {
            $nonStringCodeBlocked = true;
        } catch (\Throwable) {
            $nonStringCodeBlocked = false;
        }
        $this->assertTrue(
            $nonStringCodeBlocked,
            'BUG-53a: Non-string 2FA code must throw BadRequest instead of TypeError.'
        );

        // Disabled 2FA method in getTwoFactorUserSetupData() must throw Forbidden (not 500).
        $disabledMethodBlocked = false;
        try {
            $userSecService->getTwoFactorUserSetupData($regularUser->getId(), (object) [
                'auth2FAMethod' => 'Sms',
                'password' => 'UserPass123!',
            ]);
        } catch (Forbidden) {
            $disabledMethodBlocked = true;
        } catch (\Throwable) {
            $disabledMethodBlocked = false;
        }
        $this->assertTrue(
            $disabledMethodBlocked,
            'BUG-53a: getTwoFactorUserSetupData() must reject methods not in auth2FAMethodList with Forbidden.'
        );

        // 2. Active Totp secret must NOT be overwritten by getTwoFactorUserSetupData(reset: false).
        /** @var \Espo\Repositories\UserData $userDataRepo */
        $userDataRepo = $this->getEntityManager()->getRepository(UserData::ENTITY_TYPE);
        $userData = $userDataRepo->getByUserId($regularUser->getId());
        $userData->set([
            'auth2FA' => true,
            'auth2FAMethod' => TotpLogin::NAME,
            'auth2FATotpSecret' => 'JBSWY3DPEHPK3PXP',
        ]);
        $this->getEntityManager()->saveEntity($userData);

        $userSecService = $this->getInjectableFactory()->create(UserSecurityService::class);
        $totpOverwriteBlocked = false;
        try {
            $userSecService->getTwoFactorUserSetupData($regularUser->getId(), (object) [
                'auth2FAMethod' => TotpLogin::NAME,
                'reset' => false,
                'password' => 'UserPass123!',
            ]);
        } catch (Forbidden) {
            $totpOverwriteBlocked = true;
        }
        $this->assertTrue(
            $totpOverwriteBlocked,
            'BUG-53a: getTwoFactorUserSetupData(reset: false) must refuse overwriting an active Totp secret.'
        );
        $this->assertSame(
            'JBSWY3DPEHPK3PXP',
            $this->getEntityManager()->getRepository(UserData::ENTITY_TYPE)->getByUserId($regularUser->getId())->get('auth2FATotpSecret')
        );

        // 3. Active Email 2FA address must NOT be hijacked via passwordless TwoFactorEmailService::sendCode().
        $userData = $this->getEntityManager()->getRepository(UserData::ENTITY_TYPE)->getByUserId($regularUser->getId());
        $userData->set([
            'auth2FA' => true,
            'auth2FAMethod' => EmailLogin::NAME,
            'auth2FAEmailAddress' => 'b1e-primary@example.test',
        ]);
        $this->getEntityManager()->saveEntity($userData);

        $mockEmailUtil = $this->createMock(TwoFactorEmailUtil::class);
        $mockEmailUtil->expects($this->never())->method('sendCode');
        $mockEmailUtil->expects($this->never())->method('storeEmailAddress');
        $email2faService = $this->getInjectableFactory()->createWithBinding(
            TwoFactorEmailService::class,
            BindingContainerBuilder::create()->bindInstance(TwoFactorEmailUtil::class, $mockEmailUtil)->build()
        );
        $activeEmailSendBlocked = false;
        try {
            $email2faService->sendCode($regularUser->getId(), 'b1e-secondary@example.test');
        } catch (Forbidden) {
            $activeEmailSendBlocked = true;
        }
        $this->assertTrue(
            $activeEmailSendBlocked,
            'Audit-F3: TwoFactorEmailService::sendCode() must refuse overwriting active Email 2FA without reset.'
        );

        // 4. BUG-53b: Regular admin MUST NOT list, edit, delete, or revoke super-admin AuthToken / OAuthAccessToken.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $superAuthToken = $em->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => bin2hex(random_bytes(16)),
            'hash' => bin2hex(random_bytes(32)),
            'userId' => $superAdmin->getId(),
            'isActive' => true,
        ]);
        $superOAuthToken = $em->createEntity(OAuthAccessToken::ENTITY_TYPE, [
            'hash' => hash('sha256', 'b1e-super-oauth-token'),
            'status' => OAuthAccessToken::STATUS_ACTIVE,
            'expiresAt' => gmdate('Y-m-d H:i:s', time() + 3600),
            'userId' => $superAdmin->getId(),
        ]);

        $this->authenticate('b1e_regular_admin', password: 'AdminPass123!');
        $authTokenService = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(AuthToken::ENTITY_TYPE);

        $listedTokens = $authTokenService->find(SearchParams::create()->withWhere(WhereItem::fromRaw([
            'type' => 'equals',
            'attribute' => 'id',
            'value' => $superAuthToken->getId(),
        ])));
        $this->assertSame(
            0,
            count($listedTokens->getCollection()),
            'BUG-53b: Regular admin AuthToken list MUST hide super-admin tokens.'
        );

        $tokenUpdateBlocked = false;
        try {
            $authTokenService->update($superAuthToken->getId(), (object) ['isActive' => false], UpdateParams::create());
        } catch (Forbidden) {
            $tokenUpdateBlocked = true;
        }
        $this->assertTrue($tokenUpdateBlocked, 'BUG-53b: Regular admin must NOT deactivate super-admin AuthToken.');

        $tokenDeleteBlocked = false;
        try {
            $authTokenService->delete($superAuthToken->getId(), \Espo\Core\Record\DeleteParams::create());
        } catch (Forbidden) {
            $tokenDeleteBlocked = true;
        }
        $this->assertTrue($tokenDeleteBlocked, 'BUG-53b: Regular admin must NOT delete super-admin AuthToken.');

        $revokeMass = $this->getInjectableFactory()->create(RevokeMassAction::class);
        $revokeResult = $revokeMass->process(
            MassActionParams::createWithIds(OAuthAccessToken::ENTITY_TYPE, [$superOAuthToken->getId()]),
            MassActionData::fromRaw((object) [])
        );
        $this->assertSame(
            0,
            $revokeResult->getCount(),
            'BUG-53b: Regular admin RevokeMassAction must NOT revoke super-admin OAuthAccessToken.'
        );
        $reloadedOAuth = $this->getEntityManager()->getEntityById(OAuthAccessToken::ENTITY_TYPE, $superOAuthToken->getId());
        $this->assertSame(OAuthAccessToken::STATUS_ACTIVE, $reloadedOAuth->get('status'));

        // 4b. Soft-deleted super-admin AuthToken / OAuthAccessToken / User MUST NOT be restorable by regular admin.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $deletedSuperAuthToken = $em->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => bin2hex(random_bytes(16)),
            'hash' => bin2hex(random_bytes(32)),
            'userId' => $superAdmin->getId(),
            'isActive' => true,
        ]);
        $em->removeEntity($deletedSuperAuthToken);

        $deletedSuperOAuthToken = $em->createEntity(OAuthAccessToken::ENTITY_TYPE, [
            'hash' => hash('sha256', 'b1e-deleted-super-oauth-token'),
            'status' => OAuthAccessToken::STATUS_ACTIVE,
            'expiresAt' => gmdate('Y-m-d H:i:s', time() + 3600),
            'userId' => $superAdmin->getId(),
        ]);
        $em->removeEntity($deletedSuperOAuthToken);

        $deletedSuperUser = $this->createUser([
            'userName' => 'b1e_deleted_super',
            'type' => User::TYPE_SUPER_ADMIN,
        ], []);
        $em->removeEntity($deletedSuperUser);

        $this->authenticate('b1e_regular_admin', password: 'AdminPass123!');
        $recordServiceFactory = $this->getInjectableFactory()->create(RecordServiceFactory::class);

        foreach ([
            [AuthToken::ENTITY_TYPE, $deletedSuperAuthToken->getId()],
            [OAuthAccessToken::ENTITY_TYPE, $deletedSuperOAuthToken->getId()],
            [User::ENTITY_TYPE, $deletedSuperUser->getId()],
        ] as [$restoreEntityType, $restoreId]) {
            $restoreBlocked = false;
            try {
                $recordServiceFactory->create($restoreEntityType)->restoreDeleted($restoreId);
            } catch (Forbidden) {
                $restoreBlocked = true;
            }
            $this->assertTrue(
                $restoreBlocked,
                "BUG-53b: Regular admin must NOT restoreDeleted() soft-deleted {$restoreEntityType} ({$restoreId})."
            );
        }

        $authTokenController = $this->getInjectableFactory()->create(AuthTokenController::class);
        $controllerRestoreBlocked = false;
        try {
            $authTokenController->postActionRestoreDeleted(
                $this->createRequest(
                    'POST',
                    headers: ['Content-Type' => 'application/json'],
                    body: Json::encode(['id' => $deletedSuperAuthToken->getId()])
                )
            );
        } catch (Forbidden) {
            $controllerRestoreBlocked = true;
        }
        $this->assertTrue(
            $controllerRestoreBlocked,
            'BUG-53b: AuthTokenController::postActionRestoreDeleted() must always throw Forbidden.'
        );

        // 5. GetUserAcl must reject super-admin & system targets for regular admin.
        $getUserAcl = $this->getInjectableFactory()->create(GetUserAcl::class);
        foreach ([$superAdmin->getId(), 'system'] as $blockedAclTarget) {
            $aclBlocked = false;
            try {
                $getUserAcl->process($this->createRequest('GET', routeParams: ['id' => $blockedAclTarget]));
            } catch (Forbidden) {
                $aclBlocked = true;
            }
            $this->assertTrue($aclBlocked, "B1e: GetUserAcl must reject {$blockedAclTarget} for regular admin.");
        }

        // 6. Services\User::update() uppercase own ID must NOT bypass self-protection on isActive/type.
        $userRecordService = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(User::ENTITY_TYPE);
        $userRecordService->update(
            strtoupper($regularAdmin->getId()),
            (object) ['isActive' => false],
            UpdateParams::create()
        );
        $reloadedAdmin = $this->getEntityManager()->getEntityById(User::ENTITY_TYPE, $regularAdmin->getId());
        $this->assertTrue(
            $reloadedAdmin->isActive(),
            'B1e: Uppercase own User ID must NOT bypass Services\\User self-protection on isActive.'
        );

        // 7. PutPassword must reject scoped OAuth tokens; PostApiKeyGenerate must reject missing/non-string id with BadRequest.
        $postApiKey = $this->getInjectableFactory()->create(PostApiKeyGenerate::class);
        $badApiKeyReqBlocked = false;
        try {
            $postApiKey->process($this->createRequest('POST', headers: ['Content-Type' => 'application/json'], body: '{}'));
        } catch (BadRequest) {
            $badApiKeyReqBlocked = true;
        } catch (\Throwable) {
            $badApiKeyReqBlocked = false;
        }
        $this->assertTrue($badApiKeyReqBlocked, 'B1e: PostApiKeyGenerate missing id must throw BadRequest.');

        $this->getContainer()->getByClass(User::class)->setScopes(['User']);
        $putPassword = $this->getInjectableFactory()->create(PutPassword::class);
        $scopedPwdBlocked = false;
        try {
            $putPassword->process(
                $this->createRequest(
                    'PUT',
                    headers: ['Content-Type' => 'application/json'],
                    body: Json::encode(['password' => 'NewPass123!', 'currentPassword' => 'AdminPass123!'])
                )
            );
        } catch (Forbidden) {
            $scopedPwdBlocked = true;
        }
        $this->assertTrue($scopedPwdBlocked, 'B1e: PutPassword must reject scoped OAuth tokens.');
    }

    public function testDashboardTemplateAclBlocksScopedAdminMassDeleteAndExport(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'b1f_scoped_admin',
            'password' => 'AdminPass123!',
            'type' => User::TYPE_ADMIN,
        ], []);

        $tpl = $em->createEntity(DashboardTemplate::ENTITY_TYPE, [
            'name' => 'Protected Dashboard Template',
            'layout' => [(object) ['name' => 'Main', 'layout' => []]],
            'dashletsOptions' => (object) [],
        ]);

        // Authenticate as admin with a scoped OAuth2 token restricted to ['Account'] (NO Scope::ADMIN).
        $this->authenticate('b1f_scoped_admin', password: 'AdminPass123!');
        $this->getContainer()->getByClass(User::class)->setScopes(['Account']);

        $massDeleteBlocked = false;
        try {
            $this->getInjectableFactory()
                ->create(\Espo\Core\MassAction\Service::class)
                ->process(
                    DashboardTemplate::ENTITY_TYPE,
                    'delete',
                    \Espo\Core\MassAction\ServiceParams::create(
                        MassActionParams::createWithIds(DashboardTemplate::ENTITY_TYPE, [$tpl->getId()])
                    ),
                    (object) []
                );
        } catch (Forbidden) {
            $massDeleteBlocked = true;
        }
        $this->assertTrue(
            $massDeleteBlocked,
            'B1f-F1: Scoped admin without Scope::ADMIN must NOT mass-delete DashboardTemplate.'
        );

        $exportBlocked = false;
        try {
            $this->getInjectableFactory()
                ->create(\Espo\Tools\Export\Service::class)
                ->process(
                    \Espo\Tools\Export\Params::create(DashboardTemplate::ENTITY_TYPE)
                        ->withFormat('csv')
                        ->withFieldList(['name']),
                    \Espo\Tools\Export\ServiceParams::create()
                );
        } catch (Forbidden) {
            $exportBlocked = true;
        }
        $this->assertTrue(
            $exportBlocked,
            'B1f-F1: Scoped admin without Scope::ADMIN must NOT export DashboardTemplate.'
        );

        $this->authenticate(null);
        $this->assertNotNull(
            $this->getEntityManager()->getEntityById(DashboardTemplate::ENTITY_TYPE, $tpl->getId()),
            'B1f-F1: DashboardTemplate must remain intact in DB.'
        );
    }

    public function testB1gAuth2faZeroMethodBypassAndSoftDeletedSuperAdminTokens(): void
    {
        $em = $this->getEntityManager();

        $this->setConfigParams([
            'auth2FA' => true,
            'auth2FAForced' => true,
            'auth2FAMethodList' => [TotpLogin::NAME, EmailLogin::NAME],
        ]);

        $regularUser = $this->createUser([
            'userName' => 'b1g_zero_method_user',
            'password' => 'UserPass123!',
            'type' => User::TYPE_REGULAR,
        ], []);

        $regularAdmin = $this->createUser([
            'userName' => 'b1g_regular_admin',
            'password' => 'AdminPass123!',
            'type' => User::TYPE_ADMIN,
        ], []);

        $softDeletedSuper = $this->createUser([
            'userName' => 'b1g_soft_deleted_super',
            'type' => User::TYPE_SUPER_ADMIN,
        ], []);

        $softDeletedAuthToken = $em->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => bin2hex(random_bytes(16)),
            'hash' => bin2hex(random_bytes(32)),
            'userId' => $softDeletedSuper->getId(),
            'isActive' => true,
        ]);
        $softDeletedOAuthToken = $em->createEntity(OAuthAccessToken::ENTITY_TYPE, [
            'hash' => hash('sha256', 'b1g-soft-deleted-super-oauth'),
            'status' => OAuthAccessToken::STATUS_ACTIVE,
            'expiresAt' => gmdate('Y-m-d H:i:s', time() + 3600),
            'userId' => $softDeletedSuper->getId(),
        ]);

        // Soft-delete the super-admin user (leaving their tokens behind in DB).
        $em->removeEntity($softDeletedSuper);

        // 1. QA 10:41 HIGH #1: {"auth2FA": true, "auth2FAMethod": "0"} MUST throw Forbidden
        //    (previously bypassed auth2FAMethodList & verifyData() due to PHP (bool)"0" === false!).
        $this->authenticate('b1g_zero_method_user', password: 'UserPass123!');
        $userSecService = $this->getInjectableFactory()->create(UserSecurityService::class);
        $zeroMethodBlocked = false;
        try {
            $userSecService->update($regularUser->getId(), (object) [
                'auth2FA' => true,
                'auth2FAMethod' => '0',
                'password' => 'UserPass123!',
            ]);
        } catch (Forbidden) {
            $zeroMethodBlocked = true;
        }
        $this->assertTrue(
            $zeroMethodBlocked,
            'B1g/BUG-53a: auth2FAMethod="0" must throw Forbidden and never bypass 2FA verification.'
        );
        $reloadedUd = $this->getEntityManager()->getRepository(UserData::ENTITY_TYPE)->getByUserId($regularUser->getId());
        $this->assertFalse((bool) $reloadedUd->getAuth2FA());

        // 2. QA 10:41 HIGH #2 + Audit #3: Soft-deleted super-admin tokens MUST stay hidden & protected from regular admin.
        $this->authenticate('b1g_regular_admin', password: 'AdminPass123!');
        $authTokenService = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(AuthToken::ENTITY_TYPE);

        $foundTokens = $authTokenService->find(SearchParams::create()->withWhere(WhereItem::fromRaw([
            'type' => 'equals',
            'attribute' => 'id',
            'value' => $softDeletedAuthToken->getId(),
        ])));
        $this->assertSame(
            0,
            count($foundTokens->getCollection()),
            'B1g: Regular admin AuthToken list must hide tokens belonging to soft-deleted super-admin.'
        );

        $updateBlocked = false;
        try {
            $authTokenService->update($softDeletedAuthToken->getId(), (object) ['isActive' => false], UpdateParams::create());
        } catch (Forbidden) {
            $updateBlocked = true;
        }
        $this->assertTrue(
            $updateBlocked,
            'B1g: Regular admin must NOT update AuthToken belonging to soft-deleted super-admin.'
        );

        $revokeResult = $this->getInjectableFactory()->create(RevokeMassAction::class)->process(
            MassActionParams::createWithIds(OAuthAccessToken::ENTITY_TYPE, [$softDeletedOAuthToken->getId()]),
            MassActionData::fromRaw((object) [])
        );
        $this->assertSame(
            0,
            $revokeResult->getCount(),
            'B1g: Regular admin must NOT revoke OAuthAccessToken belonging to soft-deleted super-admin.'
        );

        // Partial token entity missing userId attribute must also fail-closed for regular admin.
        $partialToken = $this->getEntityManager()
            ->getRDBRepositoryByClass(AuthToken::class)
            ->select(['id'])
            ->where(['id' => $softDeletedAuthToken->getId()])
            ->findOne();
        $this->assertFalse(
            $this->getContainer()->getByClass(\Espo\Core\Acl::class)->checkEntityRead($partialToken),
            'B1g: AuthToken\\AccessChecker must fail-closed on partial token entity missing userId.'
        );

        // Orphaned token with nonexistent userId must fail-closed for regular admin in both list and entity ACL.
        $this->authenticate(null);
        $orphanToken = $this->getEntityManager()->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => bin2hex(random_bytes(16)),
            'hash' => bin2hex(random_bytes(32)),
            'userId' => 'missinguser000001',
            'isActive' => true,
        ]);
        $softDeletedRegular = $this->createUser([
            'userName' => 'b1g_soft_deleted_reg',
            'type' => User::TYPE_REGULAR,
        ], []);
        $softDeletedRegularToken = $this->getEntityManager()->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => bin2hex(random_bytes(16)),
            'hash' => bin2hex(random_bytes(32)),
            'userId' => $softDeletedRegular->getId(),
            'isActive' => true,
        ]);
        $this->getEntityManager()->removeEntity($softDeletedRegular);

        $this->authenticate('b1g_regular_admin', password: 'AdminPass123!');
        $authTokenService2 = $this->getInjectableFactory()
            ->create(RecordServiceFactory::class)
            ->create(AuthToken::ENTITY_TYPE);

        $orphanFound = $authTokenService2->find(SearchParams::create()->withWhere(WhereItem::fromRaw([
            'type' => 'equals',
            'attribute' => 'id',
            'value' => $orphanToken->getId(),
        ])));
        $this->assertSame(0, count($orphanFound->getCollection()), 'B1g: Orphaned token with missing userId must fail-closed in list for regular admin.');
        $this->assertFalse(
            $this->getContainer()->getByClass(\Espo\Core\Acl::class)->checkEntityRead($orphanToken),
            'B1g: Orphaned token with missing userId must fail-closed in entity ACL for regular admin.'
        );

        // Positive control: regular admin CAN still manage tokens of a soft-deleted regular user.
        $regDeletedFound = $authTokenService2->find(SearchParams::create()->withWhere(WhereItem::fromRaw([
            'type' => 'equals',
            'attribute' => 'id',
            'value' => $softDeletedRegularToken->getId(),
        ])));
        $this->assertSame(1, count($regDeletedFound->getCollection()), 'B1g positive control: regular admin can still see soft-deleted regular user token.');
        $this->assertTrue(
            $this->getContainer()->getByClass(\Espo\Core\Acl::class)->checkEntityRead($softDeletedRegularToken),
            'B1g positive control: regular admin can still read soft-deleted regular user token.'
        );
    }

    public function testB1hPasswordFieldsAuthenticationProviderAndPreferencesAclBoundaries(): void
    {
        $em = $this->getEntityManager();

        $provider = $em->createEntity(\Espo\Entities\AuthenticationProvider::ENTITY_TYPE, [
            'name' => 'B1h OIDC Provider',
            'method' => 'Oidc',
            'oidcClientId' => 'b1h-oidc-client',
            'oidcClientSecret' => 'b1h-super-secret-oidc-999',
        ]);

        $emailTpl = $em->createEntity(\Espo\Entities\EmailTemplate::ENTITY_TYPE, [
            'name' => 'B1h Password Probe Template',
            'subject' => 'P={Parent.oidcClientSecret} S={Parent.signature} I={Integration.id}',
            'body' => 'P={Parent.oidcClientSecret} S={Parent.signature} I={Integration.id}',
            'isHtml' => false,
        ]);

        $pdfTpl = $em->createEntity(\Espo\Entities\Template::ENTITY_TYPE, [
            'name' => 'B1h AuthProvider PDF Probe',
            'entityType' => \Espo\Entities\AuthenticationProvider::ENTITY_TYPE,
            'body' => '<p>{{name}}</p>',
            'filename' => 'auth-{{oidcClientSecret}}.pdf',
            'status' => 'Active',
        ]);

        $superAdmin = $this->createUser([
            'userName' => 'b1h_super_admin',
            'type' => User::TYPE_SUPER_ADMIN,
        ], []);
        $superPrefs = $em->getEntityById(\Espo\Entities\Preferences::ENTITY_TYPE, $superAdmin->getId());
        $superPrefs->set('signature', 'SUPER_SECRET_SIG_B1H');
        $em->saveEntity($superPrefs);

        $regularAdmin = $this->createUser([
            'userName' => 'b1h_regular_admin',
            'type' => User::TYPE_ADMIN,
        ], []);

        $regularUser = $this->createUser([
            'userName' => 'b1h_regular_user',
            'type' => User::TYPE_REGULAR,
        ], []);
        $regPrefs = $em->getEntityById(\Espo\Entities\Preferences::ENTITY_TYPE, $regularUser->getId());
        $regPrefs->set('signature', 'REG_SIG_B1H');
        $em->saveEntity($regPrefs);

        $googleInt = $em->getRDBRepositoryByClass(\Espo\Entities\Integration::class)->getById('Google');
        $googleInt->set(['id' => 'Google', 'enabled' => true]);
        $em->saveEntity($googleInt);

        // 1a. Full admin: EmailTemplate\Processor & Pdf\Service::prepareFilename MUST strip Entity::PASSWORD (oidcClientSecret).
        $this->authenticate('b1h_regular_admin', password: '1');
        $processor = $this->getInjectableFactory()->create(\Espo\Tools\EmailTemplate\Processor::class);
        $renderedAuth = $processor->process(
            $emailTpl,
            \Espo\Tools\EmailTemplate\Params::create()->withApplyAcl(true),
            \Espo\Tools\EmailTemplate\Data::create()
                ->withParentType(\Espo\Entities\AuthenticationProvider::ENTITY_TYPE)
                ->withParentId($provider->getId())
        );
        $this->assertStringNotContainsString(
            'b1h-super-secret-oidc-999',
            $renderedAuth->getSubject() . ' ' . $renderedAuth->getBody(),
            'B1h-F1: EmailTemplate\\Processor must strip Entity::PASSWORD (AuthenticationProvider.oidcClientSecret).'
        );

        $pdfResult = $this->getInjectableFactory()
            ->create(\Espo\Tools\Pdf\Service::class)
            ->generate(
                \Espo\Entities\AuthenticationProvider::ENTITY_TYPE,
                $provider->getId(),
                $pdfTpl->getId()
            );
        $this->assertStringNotContainsString(
            'b1h-super-secret-oidc-999',
            (string) ($pdfResult->getFilename() ?? ''),
            'B1h-F1: Pdf\\Service::prepareFilename() must strip Entity::PASSWORD (oidcClientSecret).'
        );

        // 1b. EmailTemplate\Processor relatedType MUST also block Integration.
        $renderedRelatedInt = $processor->process(
            $emailTpl,
            \Espo\Tools\EmailTemplate\Params::create()->withApplyAcl(true),
            \Espo\Tools\EmailTemplate\Data::create()
                ->withRelatedType(\Espo\Entities\Integration::ENTITY_TYPE)
                ->withRelatedId('Google')
        );
        $this->assertStringNotContainsString(
            'I=Google',
            $renderedRelatedInt->getSubject() . ' ' . $renderedRelatedInt->getBody(),
            'B1h-F1: EmailTemplate\\Processor relatedType must not expose Integration.'
        );

        // 1c. Scoped admin OAuth2 user WITHOUT Scope::ADMIN must be blocked from AuthenticationProvider & Preferences.
        $scopedAdmin = $this->getEntityManager()->getEntityById(User::ENTITY_TYPE, $regularAdmin->getId());
        $scopedAdmin->setScopes([\Espo\Entities\EmailTemplate::ENTITY_TYPE, \Espo\Entities\Template::ENTITY_TYPE]);
        $scopedProcessor = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\EmailTemplate\Processor::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $scopedAdmin)
                ->build()
        );
        $scopedRenderedAuth = $scopedProcessor->process(
            $emailTpl,
            \Espo\Tools\EmailTemplate\Params::create()->withApplyAcl(true),
            \Espo\Tools\EmailTemplate\Data::create()
                ->withUser($scopedAdmin)
                ->withParentType(\Espo\Entities\AuthenticationProvider::ENTITY_TYPE)
                ->withParentId($provider->getId())
        );
        $this->assertStringNotContainsString(
            'b1h-super-secret-oidc-999',
            $scopedRenderedAuth->getSubject() . ' ' . $scopedRenderedAuth->getBody(),
            'B1h-F1: Scoped admin without Scope::ADMIN must not read AuthenticationProvider via EmailTemplate.'
        );

        $scopedAcl = $this->getContainer()->getByClass(\Espo\Core\AclManager::class)->createUserAcl($scopedAdmin);
        $this->assertFalse(
            $scopedAcl->checkEntityRead($provider),
            'B1h-F1: AuthenticationProvider\\AccessChecker must deny scoped admin without Scope::ADMIN.'
        );
        $this->assertFalse(
            $scopedAcl->checkEntityRead($regPrefs),
            'B1h-F2: Preferences\\AccessChecker must deny scoped admin without Scope::ADMIN or Preferences scope.'
        );

        // 2. B1h-F2: Regular admin MUST NOT erase or template-read Super-Admin Preferences.
        $erasePrefsBlocked = false;
        try {
            $this->getInjectableFactory()
                ->create(\Espo\Tools\DataPrivacy\Erasor::class)
                ->erase(\Espo\Entities\Preferences::ENTITY_TYPE, $superAdmin->getId(), ['signature']);
        } catch (Forbidden) {
            $erasePrefsBlocked = true;
        }
        $this->assertTrue(
            $erasePrefsBlocked,
            'B1h-F2: DataPrivacy\\Erasor must throw Forbidden on Preferences.'
        );
        $reloadedSuperPrefs = $this->getEntityManager()->getEntityById(\Espo\Entities\Preferences::ENTITY_TYPE, $superAdmin->getId());
        $this->assertSame('SUPER_SECRET_SIG_B1H', $reloadedSuperPrefs->get('signature'));

        $renderedSuperPrefs = $processor->process(
            $emailTpl,
            \Espo\Tools\EmailTemplate\Params::create()->withApplyAcl(true),
            \Espo\Tools\EmailTemplate\Data::create()
                ->withParentType(\Espo\Entities\Preferences::ENTITY_TYPE)
                ->withParentId($superAdmin->getId())
        );
        $this->assertStringNotContainsString(
            'SUPER_SECRET_SIG_B1H',
            $renderedSuperPrefs->getSubject() . ' ' . $renderedSuperPrefs->getBody(),
            'B1h-F2: Regular admin must not read Super-Admin Preferences via EmailTemplate\\Processor.'
        );

        // Positive controls: regular admin CAN still read/update regular user Preferences; regular user CAN read/update own.
        $prefService = $this->getInjectableFactory()->create(\Espo\Tools\App\PreferencesService::class);
        $this->assertSame('REG_SIG_B1H', $prefService->read($regularUser->getId())->get('signature'));

        $this->authenticate('b1h_regular_user', password: '1');
        $ownPrefService = $this->getInjectableFactory()->create(\Espo\Tools\App\PreferencesService::class);
        $this->assertSame('REG_SIG_B1H', $ownPrefService->read($regularUser->getId())->get('signature'));
        $ownPrefService->update($regularUser->getId(), (object) ['signature' => 'REG_SIG_UPDATED']);
        $this->assertSame('REG_SIG_UPDATED', $ownPrefService->read($regularUser->getId())->get('signature'));

        // B1h-R2 BC: Scope::GLOBAL OAuth2 token MUST keep own Preferences access while blocking other users' Preferences.
        $globalRegUser = $this->getEntityManager()->getEntityById(User::ENTITY_TYPE, $regularUser->getId());
        $globalRegUser->setScopes([\Espo\Core\Acl\Scope::GLOBAL]);
        $globalRegAcl = $this->getContainer()->getByClass(\Espo\Core\AclManager::class)->createUserAcl($globalRegUser);
        $this->assertTrue(
            $globalRegAcl->checkEntityRead($regPrefs),
            'B1h-R2: Regular user with Scope::GLOBAL OAuth2 token must retain read access to own Preferences.'
        );
        $this->assertFalse(
            $globalRegAcl->checkEntityRead($superPrefs),
            'B1h-R2: Regular user with Scope::GLOBAL OAuth2 token must NOT read another user Preferences.'
        );

        $globalAdminUser = $this->getEntityManager()->getEntityById(User::ENTITY_TYPE, $regularAdmin->getId());
        $globalAdminUser->setScopes([\Espo\Core\Acl\Scope::GLOBAL]);
        $globalAdminAcl = $this->getContainer()->getByClass(\Espo\Core\AclManager::class)->createUserAcl($globalAdminUser);
        $adminOwnPrefs = $this->getEntityManager()->getEntityById(\Espo\Entities\Preferences::ENTITY_TYPE, $regularAdmin->getId());
        $this->assertTrue(
            $globalAdminAcl->checkEntityRead($adminOwnPrefs),
            'B1h-R2: Admin with Scope::GLOBAL (no Scope::ADMIN) must retain read access to own Preferences.'
        );
        $this->assertFalse(
            $globalAdminAcl->checkEntityRead($regPrefs),
            'B1h-R2: Admin with Scope::GLOBAL (no Scope::ADMIN) must NOT read another user Preferences.'
        );
    }

    public function testB1iScopedAdminOAuthTokenBlockedFromNonAclAdminEntities(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'b1i_scoped_admin',
            'type' => User::TYPE_ADMIN,
        ], []);

        $account = $em->createEntity(\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE, [
            'name' => 'B1i Scoped Allowed Account',
        ]);

        $pcr = $em->createEntity(\Espo\Entities\PasswordChangeRequest::ENTITY_TYPE, [
            'requestId' => 'b1i-secret-reset-req-' . bin2hex(random_bytes(8)),
            'userId' => $admin->getId(),
            'url' => 'https://example.test/?entryPoint=changePassword&id=secret',
        ]);

        $oauthClient = $em->createEntity(\Espo\Tools\OAuthServer\Entities\Client::ENTITY_TYPE, [
            'name' => 'B1i Scoped Client',
            'clientId' => 'b1i_client_' . bin2hex(random_bytes(4)),
            'scopes' => [\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE],
        ]);

        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);

        $adminOnlyScopes = [
            \Espo\Entities\PasswordChangeRequest::ENTITY_TYPE,
            \Espo\Tools\OAuthServer\Entities\Client::ENTITY_TYPE,
            'OAuthClientSecret',
            'InboundEmail',
            'LeadCapture',
            'Job',
            'Extension',
            'LayoutSet',
            'AddressCountry',
            'AppSecret',
            UserData::ENTITY_TYPE,
            'EmailAddress',
            'PhoneNumber',
        ];

        // 1. Both scopes=['Account'] and scopes=[Scope::GLOBAL] (WITHOUT Scope::ADMIN) MUST be denied
        //    on all non-ACL admin/internal entities.
        foreach ([
            [\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE],
            [\Espo\Core\Acl\Scope::GLOBAL],
        ] as $scopeList) {
            $scopedAdmin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());
            $scopedAdmin->setScopes($scopeList);
            $scopedAcl = $aclManager->createUserAcl($scopedAdmin);

            foreach ($adminOnlyScopes as $scope) {
                $this->assertFalse(
                    $scopedAcl->checkScope($scope),
                    sprintf(
                        'B1i/QA-HIGH-1: Scoped admin [%s] without Scope::ADMIN must NOT have access to non-ACL scope %s.',
                        implode(',', $scopeList),
                        $scope
                    )
                );
            }

            // Positive control: granted Account scope remains readable/editable.
            $this->assertTrue(
                $scopedAcl->checkScope(\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE, \Espo\Core\Acl\Table::ACTION_READ),
                'B1i positive control: scoped admin retains Account read access.'
            );
        }

        // 2. Real Export\Service & MassAction\Service enforcement for scoped admin ['Account'].
        $scopedAdminLive = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());
        $scopedAdminLive->setScopes([\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE]);
        $scopedAclLive = $aclManager->createUserAcl($scopedAdminLive);
        $scopedBinding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $scopedAdminLive)
            ->bindInstance(\Espo\Core\Acl::class, $scopedAclLive)
            ->build();

        $exportBlocked = false;
        try {
            $this->getInjectableFactory()
                ->createWithBinding(\Espo\Tools\Export\Service::class, $scopedBinding)
                ->process(
                    \Espo\Tools\Export\Params::fromRaw([
                        'entityType' => \Espo\Entities\PasswordChangeRequest::ENTITY_TYPE,
                        'format' => 'csv',
                        'fieldList' => ['requestId', 'url'],
                        'ids' => [$pcr->getId()],
                    ]),
                    \Espo\Tools\Export\ServiceParams::create()
                );
        } catch (Forbidden) {
            $exportBlocked = true;
        }
        $this->assertTrue(
            $exportBlocked,
            'B1i/QA-HIGH-1: Scoped admin without Scope::ADMIN must NOT export PasswordChangeRequest.'
        );

        $massUpdateBlocked = false;
        try {
            $this->getInjectableFactory()
                ->createWithBinding(\Espo\Core\MassAction\Service::class, $scopedBinding)
                ->process(
                    \Espo\Tools\OAuthServer\Entities\Client::ENTITY_TYPE,
                    'update',
                    \Espo\Core\MassAction\ServiceParams::create(
                        MassActionParams::createWithIds(
                            \Espo\Tools\OAuthServer\Entities\Client::ENTITY_TYPE,
                            [$oauthClient->getId()]
                        )
                    ),
                    (object) ['scopes' => [\Espo\Core\Acl\Scope::ADMIN]]
                );
        } catch (Forbidden) {
            $massUpdateBlocked = true;
        }
        $this->assertTrue(
            $massUpdateBlocked,
            'B1i/QA-HIGH-1: Scoped admin without Scope::ADMIN must NOT MassUpdate OAuthClient.scopes.'
        );

        $reloadedClient = $em->getEntityById(\Espo\Tools\OAuthServer\Entities\Client::ENTITY_TYPE, $oauthClient->getId());
        $this->assertSame([\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE], $reloadedClient->get('scopes'));

        // Positive control: scoped admin ['Account'] CAN still MassUpdate Account and edit
        // Account.emailAddress / Account.phoneNumber despite EmailAddress/PhoneNumber scopes being denied.
        $acctMassRes = $this->getInjectableFactory()
            ->createWithBinding(\Espo\Core\MassAction\Service::class, $scopedBinding)
            ->process(
                \Espo\Modules\Crm\Entities\Account::ENTITY_TYPE,
                'update',
                \Espo\Core\MassAction\ServiceParams::create(
                    MassActionParams::createWithIds(
                        \Espo\Modules\Crm\Entities\Account::ENTITY_TYPE,
                        [$account->getId()]
                    )
                ),
                (object) ['type' => 'Customer']
            );
        $this->assertSame(1, $acctMassRes->getResult()->getCount());

        $recordServiceFactory = $this->getInjectableFactory()->create(RecordServiceFactory::class);
        $scopedAccountService = $recordServiceFactory->createForUser(
            \Espo\Modules\Crm\Entities\Account::ENTITY_TYPE,
            $scopedAdminLive
        );
        $updatedAccount = $scopedAccountService->update(
            $account->getId(),
            (object) [
                'emailAddress' => 'b1i-scoped-ok@example.test',
                'phoneNumber' => '+15550199999',
            ],
            UpdateParams::create()
        );
        $this->assertSame('b1i-scoped-ok@example.test', $updatedAccount->get('emailAddress'));
        $this->assertSame('+15550199999', $updatedAccount->get('phoneNumber'));

        // Positive control: unscoped admin (scopes === null) and Scope::ADMIN token retain
        // access to non-ACL admin scopes.
        foreach ([null, [\Espo\Core\Acl\Scope::ADMIN]] as $adminScopeList) {
            $fullAdmin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());
            if ($adminScopeList !== null) {
                $fullAdmin->setScopes($adminScopeList);
            }
            $fullAdminAcl = $aclManager->createUserAcl($fullAdmin);

            foreach ([
                \Espo\Entities\PasswordChangeRequest::ENTITY_TYPE,
                \Espo\Tools\OAuthServer\Entities\Client::ENTITY_TYPE,
                'Job',
            ] as $privilegedScope) {
                $this->assertTrue(
                    $fullAdminAcl->checkScope($privilegedScope),
                    sprintf('B1i positive control: full/Scope::ADMIN admin retains %s access.', $privilegedScope)
                );
            }
        }
    }

    public function testB1iOAuthProviderRecordDefsEncryptsSecretPopulatesRedirectUriAndBlocksExport(): void
    {
        $em = $this->getEntityManager();
        $admin = $this->createUser([
            'userName' => 'b1i_oauth_provider_admin',
            'type' => User::TYPE_ADMIN,
        ]);
        $admin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());
        $this->assertNotNull($admin);

        $recordServiceFactory = $this->getInjectableFactory()->create(RecordServiceFactory::class);
        $providerService = $recordServiceFactory->createForUser('OAuthProvider', $admin);

        $plainSecret = 'b1i-super-secret-oauth-client-secret';
        $created = $providerService->create(
            (object) [
                'name' => 'B1i Test OAuth Provider',
                'clientId' => 'b1i-client-id-001',
                'clientSecret' => $plainSecret,
                'authorizationEndpoint' => 'https://idp.example.test/authorize',
                'tokenEndpoint' => 'https://idp.example.test/token',
            ],
            \Espo\Core\Record\CreateParams::create()
        );

        // 1. GeneralFilter must remain wired: DB stores encrypted secret, never plaintext.
        $rawProvider = $em->getEntityById('OAuthProvider', $created->getId());
        $this->assertNotNull($rawProvider);
        $storedSecret = $rawProvider->get('clientSecret');
        $this->assertIsString($storedSecret);
        $this->assertNotSame('', $storedSecret);
        $this->assertNotSame(
            $plainSecret,
            $storedSecret,
            'B1i regression guard: OAuthProvider.clientSecret must be encrypted via GeneralFilter before DB write.'
        );

        $crypt = $this->getInjectableFactory()->create(\Espo\Core\Utils\Crypt::class);
        $this->assertSame($plainSecret, $crypt->decrypt($storedSecret));

        // 2. AuthorizationRedirectUriLoader must remain wired and password field stripped on read.
        $fetched = $providerService->getEntity($created->getId());
        $this->assertNotNull($fetched);
        $this->assertNotEmpty(
            $fetched->get('authorizationRedirectUri'),
            'B1i regression guard: OAuthProvider.authorizationRedirectUri must be populated on read.'
        );
        $this->assertFalse(
            $fetched->has('clientSecret'),
            'B1i regression guard: OAuthProvider.clientSecret must be stripped from API read output.'
        );

        // 3. Export must be disabled even for an admin.
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);
        $adminBinding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $admin)
            ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($admin))
            ->build();

        $exportBlocked = false;
        try {
            $this->getInjectableFactory()
                ->createWithBinding(\Espo\Tools\Export\Service::class, $adminBinding)
                ->process(
                    \Espo\Tools\Export\Params::fromRaw([
                        'entityType' => 'OAuthProvider',
                        'format' => 'csv',
                        'fieldList' => ['name', 'clientId'],
                        'ids' => [$created->getId()],
                    ]),
                    \Espo\Tools\Export\ServiceParams::create()
                );
        } catch (Forbidden) {
            $exportBlocked = true;
        }
        $this->assertTrue(
            $exportBlocked,
            'B1i: OAuthProvider export must be blocked via recordDefs exportDisabled=true.'
        );
    }

    public function testB1kScopedAdminEmailAccountPortalDataPrivacyAndGroupEmailAccountPermissions(): void
    {
        $em = $this->getEntityManager();
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);

        $admin = $this->createUser([
            'userName' => 'b1k_scoped_admin',
            'type' => User::TYPE_ADMIN,
        ]);
        $ea = $em->createEntity(\Espo\Entities\EmailAccount::ENTITY_TYPE, [
            'name' => 'B1k Admin Personal Mail',
            'assignedUserId' => $admin->getId(),
            'status' => 'Inactive',
        ]);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'B1k Secret Portal',
        ]);
        $account = $em->createEntity(\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE, [
            'name' => 'B1k Erase Target',
        ]);

        // 1. Both ['Account'] and [Scope::GLOBAL] scoped admins MUST have portal/dataPrivacy/groupEmailAccount
        //    value permissions converged to LEVEL_NO and Portal scope denied.
        foreach ([
            [\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE],
            [\Espo\Core\Acl\Scope::GLOBAL],
        ] as $scopes) {
            $scopedAdmin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());
            $scopedAdmin->setScopes($scopes);
            $scopedAcl = $aclManager->createUserAcl($scopedAdmin);

            foreach (['portal', 'dataPrivacy', 'groupEmailAccount'] as $perm) {
                $this->assertSame(
                    \Espo\Core\Acl\Table::LEVEL_NO,
                    $scopedAcl->getPermissionLevel($perm),
                    sprintf('B1k/QA-HIGH-3: Scoped admin [%s] must have %s permission = no.', implode(',', $scopes), $perm)
                );
            }
            $this->assertFalse(
                $scopedAcl->checkScope(Portal::ENTITY_TYPE),
                sprintf('B1k/QA-HIGH-3: Scoped admin [%s] must NOT access Portal.', implode(',', $scopes))
            );
        }

        // 2. Scoped admin ['Account'] (no EmailAccountScope) must be blocked from EmailAccount scope,
        //    EmailAccount MassAction, EmailAccount/Portal Export, and DataPrivacy\Erasor.
        $acctAdmin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());
        $acctAdmin->setScopes([\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE]);
        $acctAcl = $aclManager->createUserAcl($acctAdmin);
        $this->assertFalse(
            $acctAcl->checkScope(\Espo\Entities\EmailAccount::ENTITY_TYPE),
            'B1k/QA-HIGH-3: Scoped admin [Account] without EmailAccountScope must NOT access EmailAccount.'
        );

        $acctBinding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $acctAdmin)
            ->bindInstance(\Espo\Core\Acl::class, $acctAcl)
            ->build();

        $eaMassBlocked = false;
        try {
            $this->getInjectableFactory()
                ->createWithBinding(\Espo\Core\MassAction\Service::class, $acctBinding)
                ->process(
                    \Espo\Entities\EmailAccount::ENTITY_TYPE,
                    'delete',
                    \Espo\Core\MassAction\ServiceParams::create(
                        MassActionParams::createWithIds(\Espo\Entities\EmailAccount::ENTITY_TYPE, [$ea->getId()])
                    ),
                    (object) []
                );
        } catch (Forbidden) {
            $eaMassBlocked = true;
        }
        $this->assertTrue($eaMassBlocked, 'B1k/QA-HIGH-3: Scoped admin [Account] must NOT MassDelete EmailAccount.');

        $eraseBlocked = false;
        try {
            $this->getInjectableFactory()
                ->createWithBinding(\Espo\Tools\DataPrivacy\Erasor::class, $acctBinding)
                ->erase(\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE, $account->getId(), ['name']);
        } catch (Forbidden) {
            $eraseBlocked = true;
        }
        $this->assertTrue($eraseBlocked, 'B1k/QA-HIGH-3: Scoped admin [Account] must NOT invoke DataPrivacy\\Erasor.');

        // 3. Even full admin must be blocked from exporting EmailAccount (exportDisabled=true),
        //    while full admin & Scope::ADMIN retain Portal/EmailAccount/dataPrivacy/groupEmailAccount access.
        $fullAdmin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());
        $fullAcl = $aclManager->createUserAcl($fullAdmin);
        $this->assertTrue($fullAcl->checkScope(Portal::ENTITY_TYPE));
        $this->assertTrue($fullAcl->checkScope(\Espo\Entities\EmailAccount::ENTITY_TYPE));
        $this->assertSame(\Espo\Core\Acl\Table::LEVEL_YES, $fullAcl->getPermissionLevel('dataPrivacy'));

        $fullAdminBinding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $fullAdmin)
            ->bindInstance(\Espo\Core\Acl::class, $fullAcl)
            ->build();
        $eaExportBlocked = false;
        try {
            $this->getInjectableFactory()
                ->createWithBinding(\Espo\Tools\Export\Service::class, $fullAdminBinding)
                ->process(
                    \Espo\Tools\Export\Params::fromRaw([
                        'entityType' => \Espo\Entities\EmailAccount::ENTITY_TYPE,
                        'format' => 'csv',
                        'fieldList' => ['name'],
                        'ids' => [$ea->getId()],
                    ]),
                    \Espo\Tools\Export\ServiceParams::create()
                );
        } catch (Forbidden) {
            $eaExportBlocked = true;
        }
        $this->assertTrue($eaExportBlocked, 'B1k/QA-HIGH-3: EmailAccount export must be disabled even for admin.');

        // 4. Regular user without EmailAccountScope is denied; regular user with EmailAccountScope is allowed.
        $noScopeUser = $this->createUser(['userName' => 'b1k_reg_no_ea'], []);
        $noScopeUser = $em->getEntityById(User::ENTITY_TYPE, $noScopeUser->getId());
        $this->assertFalse(
            $aclManager->createUserAcl($noScopeUser)->checkScope(\Espo\Entities\EmailAccount::ENTITY_TYPE),
            'B1k/QA-HIGH-3: Regular user without EmailAccountScope must NOT have EmailAccount scope access.'
        );

        $withScopeUser = $this->createUser(['userName' => 'b1k_reg_with_ea'], [
            'data' => ['EmailAccountScope' => true],
        ]);
        $withScopeUser = $em->getEntityById(User::ENTITY_TYPE, $withScopeUser->getId());
        $this->assertTrue(
            $aclManager->createUserAcl($withScopeUser)->checkScope(\Espo\Entities\EmailAccount::ENTITY_TYPE),
            'B1k/QA-HIGH-3 positive control: Regular user with EmailAccountScope retains EmailAccount access.'
        );
    }

    public function testB1lOrderByForbiddenSubAttributeAndErasorFileOwnershipGuard(): void
    {
        $em = $this->getEntityManager();
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);

        // 1. DEFECT-1: Select\Order\Applier must reject ordering by sub-attributes of Role-forbidden fields.
        $restrictedUser = $this->createUser([
            'userName' => 'b1l_order_acl_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE => ['read' => 'all'],
                \Espo\Modules\Crm\Entities\Account::ENTITY_TYPE => ['read' => 'all'],
            ],
            'fieldData' => [
                \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE => [
                    'name' => ['read' => 'no', 'edit' => 'no'],
                ],
                \Espo\Modules\Crm\Entities\Account::ENTITY_TYPE => [
                    'billingAddress' => ['read' => 'no', 'edit' => 'no'],
                ],
            ],
        ]);
        $restrictedUser = $em->getEntityById(User::ENTITY_TYPE, $restrictedUser->getId());
        $selectFactory = $this->getInjectableFactory()->create(\Espo\Core\Select\SelectBuilderFactory::class);

        foreach ([
            [\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, 'lastName'],
            [\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, 'firstName'],
            [\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE, 'billingAddressPostalCode'],
        ] as [$et, $subAttr]) {
            $blocked = false;
            try {
                $selectFactory->create()
                    ->from($et)
                    ->forUser($restrictedUser)
                    ->withStrictAccessControl()
                    ->withSearchParams(
                        \Espo\Core\Select\SearchParams::create()->withOrderBy($subAttr)
                    )
                    ->build();
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "B1l/DEFECT-1: Ordering {$et} by forbidden sub-attribute '{$subAttr}' must throw Forbidden."
            );
        }

        // Formula/system-mode Order\Applier must also reject SystemRestriction-forbidden sub-attributes (User.userDataId).
        $fm = $this->getContainer()->getByClass(\Espo\Core\Formula\Manager::class);
        $sysOrderBlocked = false;
        try {
            $fm->run("record\\findOne('User', 'userDataId', 'asc')");
        } catch (\Espo\Core\Formula\Exceptions\Error | Forbidden) {
            $sysOrderBlocked = true;
        }
        $this->assertTrue(
            $sysOrderBlocked,
            'B1l/DEFECT-1: Formula record\\findOne ordering by restricted attribute User.userDataId must be blocked.'
        );

        // Positive control: ordering Contact by allowed attribute succeeds.
        $okQuery = $selectFactory->create()
            ->from(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE)
            ->forUser($restrictedUser)
            ->withStrictAccessControl()
            ->withSearchParams(
                \Espo\Core\Select\SearchParams::create()->withOrderBy('createdAt')
            )
            ->build();
        $this->assertNotNull($okQuery);
    }

    public function testB1lErasorNonEmailFileOwnershipGuardAndRowLocking(): void
    {
        $em = $this->getEntityManager();
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);

        // DEFECT-5: DataPrivacy\Erasor non-Email FILE field must verify attachment ownership before removal.
        $victimDoc = $em->createEntity(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, [
            'name' => 'B1l Victim Doc',
        ]);
        $victimAtt = $em->createEntity(\Espo\Entities\Attachment::ENTITY_TYPE, [
            'name' => 'victim-secret.txt',
            'type' => 'text/plain',
            'role' => \Espo\Entities\Attachment::ROLE_ATTACHMENT,
            'relatedType' => \Espo\Modules\Crm\Entities\Document::ENTITY_TYPE,
            'relatedId' => $victimDoc->getId(),
            'field' => 'file',
        ]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE)
                ->set(['fileId' => $victimAtt->getId()])
                ->where(['id' => $victimDoc->getId()])
                ->build()
        );

        $otherDoc = $em->createEntity(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, [
            'name' => 'B1l Cross-Ref Doc',
        ]);
        // Simulate stale/cross-referenced fileId pointing at victimDoc's attachment.
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE)
                ->set(['fileId' => $victimAtt->getId()])
                ->where(['id' => $otherDoc->getId()])
                ->build()
        );

        $admin = $this->createUser(['userName' => 'b1l_eraser_admin', 'type' => User::TYPE_ADMIN]);
        $admin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());
        $adminBinding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $admin)
            ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($admin))
            ->build();
        $erasor = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            $adminBinding
        );

        $crossEraseBlocked = false;
        try {
            $erasor->erase(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, $otherDoc->getId(), ['file']);
        } catch (Forbidden) {
            $crossEraseBlocked = true;
        }
        $this->assertTrue(
            $crossEraseBlocked,
            'B1l/DEFECT-5: Erasor must refuse removing a FILE attachment owned by another record.'
        );
        $this->assertNotNull(
            $em->getEntityById(\Espo\Entities\Attachment::ENTITY_TYPE, $victimAtt->getId()),
            'B1l/DEFECT-5: Victim attachment must remain intact when cross-referenced erasure is blocked.'
        );

        // Positive control: erasing victimDoc's legitimately owned file succeeds cleanly.
        $erasor->erase(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, $victimDoc->getId(), ['file']);
        $this->assertNull(
            $em->getEntityById(\Espo\Entities\Attachment::ENTITY_TYPE, $victimAtt->getId()),
            'B1l/DEFECT-5 positive control: Legitimately owned FILE attachment is erased.'
        );

        // QA 20:58 HIGH-1: Pre-uploaded FILE attachment (parentType=Document, parentId=null, relatedType=Document, relatedId=$docId)
        // MUST be erasable, while an all-null unbound orphan attachment MUST be rejected.
        $preUploadDoc = $em->createEntity(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, [
            'name' => 'B1m PreUpload Doc',
        ]);
        $preUploadAtt = $em->createEntity(\Espo\Entities\Attachment::ENTITY_TYPE, [
            'name' => 'preupload.pdf',
            'type' => 'application/pdf',
            'role' => \Espo\Entities\Attachment::ROLE_ATTACHMENT,
            'parentType' => \Espo\Modules\Crm\Entities\Document::ENTITY_TYPE,
            'parentId' => null,
            'relatedType' => \Espo\Modules\Crm\Entities\Document::ENTITY_TYPE,
            'relatedId' => $preUploadDoc->getId(),
            'field' => 'file',
        ]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE)
                ->set(['fileId' => $preUploadAtt->getId()])
                ->where(['id' => $preUploadDoc->getId()])
                ->build()
        );
        $erasor->erase(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, $preUploadDoc->getId(), ['file']);
        $this->assertNull(
            $em->getEntityById(\Espo\Entities\Attachment::ENTITY_TYPE, $preUploadAtt->getId()),
            'B1m/QA-HIGH-1: Pre-uploaded FILE attachment (parentType=Document, parentId=null, relatedId=$docId) must be erasable.'
        );

        $orphanDoc = $em->createEntity(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, [
            'name' => 'B1m Orphan Ref Doc',
        ]);
        $orphanAtt = $em->createEntity(\Espo\Entities\Attachment::ENTITY_TYPE, [
            'name' => 'unbound-orphan.csv',
            'type' => 'text/csv',
            'role' => \Espo\Entities\Attachment::ROLE_EXPORT_FILE,
            'field' => 'file',
        ]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE)
                ->set(['fileId' => $orphanAtt->getId()])
                ->where(['id' => $orphanDoc->getId()])
                ->build()
        );
        $orphanBlocked = false;
        try {
            $erasor->erase(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, $orphanDoc->getId(), ['file']);
        } catch (Forbidden) {
            $orphanBlocked = true;
        }
        $this->assertTrue(
            $orphanBlocked,
            'B1m/QA-HIGH-1: Unbound all-null orphan attachment must NOT be erasable via FILE field.'
        );
        $this->assertNotNull(
            $em->getEntityById(\Espo\Entities\Attachment::ENTITY_TYPE, $orphanAtt->getId())
        );
    }

    public function testB1mErasorNonEmailAttachmentMultipleEnforcesRoleGuard(): void
    {
        $em = $this->getEntityManager();
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);

        $case = $em->createEntity(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, [
            'name' => 'B1m Case With Inline Attachment',
        ]);
        $inlineAtt = $em->createEntity(\Espo\Entities\Attachment::ENTITY_TYPE, [
            'name' => 'inline-note.png',
            'type' => 'image/png',
            'role' => \Espo\Entities\Attachment::ROLE_INLINE_ATTACHMENT,
            'parentType' => \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'field' => 'attachments',
        ]);

        $nonAdmin = $this->createUser([
            'userName' => 'b1m_erasor_role_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'dataPrivacyPermission' => 'yes',
            'data' => [
                \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
            ],
        ]);
        $nonAdmin = $em->getEntityById(User::ENTITY_TYPE, $nonAdmin->getId());
        $binding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $nonAdmin)
            ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($nonAdmin))
            ->build();
        $erasor = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            $binding
        );

        $blocked = false;
        try {
            $erasor->erase(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, $case->getId(), ['attachments']);
        } catch (Forbidden) {
            $blocked = true;
        }
        $this->assertTrue(
            $blocked,
            'B1m/LOW-7: Non-admin DataPrivacy\\Erasor on non-Email/custom attachmentMultiple must block erasing ROLE_INLINE_ATTACHMENT.'
        );
        $this->assertNotNull(
            $em->getEntityById(\Espo\Entities\Attachment::ENTITY_TYPE, $inlineAtt->getId()),
            'B1m/LOW-7: Protected inline attachment must remain intact.'
        );
    }

    public function testB1n1ErasorLinkMultipleAndTargetListOptOutAclAndHook(): void
    {
        $em = $this->getEntityManager();
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);

        // 1. DEFECT-6b + R1 BLOCKER-4: DataPrivacy\Erasor must unrelate linkMultiple fields (accounts with 2 accounts, teams)
        //    AND clear Contact.accountId so the erased primary Account is neither retained nor resurrected on next save.
        $account = $em->createEntity(\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE, [
            'name' => 'B1n1 Erasor Account 1',
        ]);
        $account2 = $em->createEntity(\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE, [
            'name' => 'B1n1 Erasor Account 2',
        ]);
        $team = $em->createEntity(\Espo\Entities\Team::ENTITY_TYPE, [
            'name' => 'B1n1 Erasor Team',
        ]);
        $contact = $em->createEntity(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, [
            'firstName' => 'Erase',
            'lastName' => 'LinkMulti',
            'accountsIds' => [$account->getId(), $account2->getId()],
            'teamsIds' => [$team->getId()],
        ]);
        $this->assertSame(
            2,
            $em->getRDBRepository(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE)
                ->getRelation($contact, 'accounts')
                ->count()
        );
        $this->assertSame(
            1,
            $em->getRDBRepository(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE)
                ->getRelation($contact, 'teams')
                ->count()
        );

        $admin = $this->createUser(['userName' => 'b1n1_eraser_admin', 'type' => User::TYPE_ADMIN]);
        $admin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());
        $erasor = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $admin)
                ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($admin))
                ->build()
        );
        $erasor->erase(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, $contact->getId(), ['accounts', 'teams']);

        $this->assertSame(
            0,
            $em->getRDBRepository(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE)
                ->getRelation($contact, 'accounts')
                ->count(),
            'B1n-1/DEFECT-6b: DataPrivacy\\Erasor must unrelate linkMultiple Contact.accounts rows.'
        );
        $this->assertSame(
            0,
            $em->getRDBRepository(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE)
                ->getRelation($contact, 'teams')
                ->count(),
            'B1n-1/DEFECT-6b: DataPrivacy\\Erasor must unrelate linkMultiple Contact.teams rows.'
        );
        $reloadedContact = $em->getEntityById(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, $contact->getId());
        $this->assertNull(
            $reloadedContact->get('accountId'),
            'B1n-1/R1-BLOCKER-4: Erasing Contact.accounts must also clear Contact.accountId to prevent retention/resurrection.'
        );

        // R2 BLOCKER-3: Metadata-driven primaryLink (Case.contacts -> Case.contactId) must also be cleared.
        $caseContact1 = $em->createEntity(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, [
            'firstName' => 'Case',
            'lastName' => 'Primary',
        ]);
        $caseContact2 = $em->createEntity(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, [
            'firstName' => 'Case',
            'lastName' => 'Secondary',
        ]);
        $caseEntity = $em->createEntity(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, [
            'name' => 'B1n1 PrimaryLink Case',
            'contactId' => $caseContact1->getId(),
            'contactsIds' => [$caseContact1->getId(), $caseContact2->getId()],
        ]);
        $erasor->erase(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, $caseEntity->getId(), ['contacts']);
        $this->assertSame(
            0,
            $em->getRDBRepository(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE)
                ->getRelation($caseEntity, 'contacts')
                ->count(),
            'B1n-1/R2-BLOCKER-3: Erasing Case.contacts must unrelate all case_contact rows.'
        );
        $reloadedCase = $em->getEntityById(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, $caseEntity->getId());
        $this->assertNull(
            $reloadedCase->get('contactId'),
            'B1n-1/R2-BLOCKER-3: Erasing Case.contacts must also clear coupled primaryLink Case.contactId.'
        );

        // R2 BLOCKER-1: Erasor must enforce readOnlyAfterCreate and link edit ACL (e.g., Note.teams / Note.users).
        $dpUser = $this->createUser([
            'userName' => 'b1n1_dp_note_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'dataPrivacyPermission' => 'yes',
            'data' => [
                \Espo\Entities\Note::ENTITY_TYPE => ['create' => 'yes', 'read' => 'own', 'edit' => 'own'],
            ],
        ]);
        $dpUser = $em->getEntityById(User::ENTITY_TYPE, $dpUser->getId());
        $streamNote = $em->createEntity(\Espo\Entities\Note::ENTITY_TYPE, [
            'type' => \Espo\Entities\Note::TYPE_POST,
            'post' => 'Audience-locked note',
            'targetType' => \Espo\Entities\Note::TARGET_TEAMS,
            'teamsIds' => [$team->getId()],
            'usersIds' => [$admin->getId()],
            'createdById' => $dpUser->getId(),
        ]);
        $dpErasor = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $dpUser)
                ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($dpUser))
                ->build()
        );
        foreach (['teams', 'users'] as $lockedField) {
            $noteEraseBlocked = false;
            try {
                $dpErasor->erase(\Espo\Entities\Note::ENTITY_TYPE, $streamNote->getId(), [$lockedField]);
            } catch (Forbidden) {
                $noteEraseBlocked = true;
            }
            $this->assertTrue(
                $noteEraseBlocked,
                "B1n-1/R2-BLOCKER-1: DataPrivacy\\Erasor must reject readOnlyAfterCreate/link-readOnly Note.{$lockedField}."
            );
        }
        $this->assertSame(
            1,
            $em->getRDBRepository(\Espo\Entities\Note::ENTITY_TYPE)->getRelation($streamNote, 'teams')->count()
        );
        $this->assertSame(
            1,
            $em->getRDBRepository(\Espo\Entities\Note::ENTITY_TYPE)->getRelation($streamNote, 'users')->count()
        );

        // 2. DEFECT-2: TargetList\OptOutService::find() must enforce scope ACL, row-level ACL, and field ACL,
        //    and return empty collection cleanly when all target scopes are denied.
        $restrictedUser = $this->createUser([
            'userName' => 'b1n1_tl_acl_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'userPermission' => 'no',
            'data' => [
                \Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
                \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE => false,
                \Espo\Modules\Crm\Entities\Account::ENTITY_TYPE => false,
                \Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE => ['read' => 'own'],
            ],
            'fieldData' => [
                \Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE => [
                    'name' => ['read' => 'no', 'edit' => 'no'],
                ],
            ],
        ]);
        $restrictedUser = $em->getEntityById(User::ENTITY_TYPE, $restrictedUser->getId());

        $noTargetsUser = $this->createUser([
            'userName' => 'b1n1_tl_none_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'userPermission' => 'no',
            'data' => [
                \Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE => ['read' => 'all'],
                \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE => false,
                \Espo\Modules\Crm\Entities\Account::ENTITY_TYPE => false,
                \Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE => false,
            ],
        ]);
        $noTargetsUser = $em->getEntityById(User::ENTITY_TYPE, $noTargetsUser->getId());

        $targetList = $em->createEntity(\Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE, [
            'name' => 'B1n1 OptOut ACL List',
        ]);
        $secretContact = $em->createEntity(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, [
            'firstName' => 'Hidden',
            'lastName' => 'Contact',
        ]);
        $secretAccount = $em->createEntity(\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE, [
            'name' => 'Hidden Account',
        ]);
        $otherLead = $em->createEntity(\Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE, [
            'firstName' => 'Other',
            'lastName' => 'Lead',
            'assignedUserId' => $admin->getId(),
        ]);
        $ownLead = $em->createEntity(\Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE, [
            'firstName' => 'OwnSecret',
            'lastName' => 'LeadName',
            'assignedUserId' => $restrictedUser->getId(),
        ]);

        $tlRepo = $em->getRDBRepository(\Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE);
        $tlRepo->getRelation($targetList, 'contacts')->relate($secretContact, ['optedOut' => true]);
        $tlRepo->getRelation($targetList, 'accounts')->relate($secretAccount, ['optedOut' => true]);
        $tlRepo->getRelation($targetList, 'users')->relate($admin, ['optedOut' => true]);
        $tlRepo->getRelation($targetList, 'leads')->relate($otherLead, ['optedOut' => true]);
        $tlRepo->getRelation($targetList, 'leads')->relate($ownLead, ['optedOut' => true]);

        $this->authenticate('b1n1_tl_acl_user', password: '1');
        $optOutService = $this->getInjectableFactory()->create(\Espo\Modules\Crm\Tools\TargetList\OptOutService::class);
        $result = $optOutService->find($targetList->getId(), SearchParams::create()->withMaxSize(20));

        $this->assertSame(
            1,
            $result->getTotal(),
            'B1n-1/DEFECT-2: OptOutService::find() must expose ONLY the 1 authorized own Lead (zero Contact/Account/User/foreign Lead).'
        );
        $returnedIds = [];
        foreach ($result->getCollection() as $item) {
            $returnedIds[] = $item->getId();
            $this->assertFalse(
                $item->has('name'),
                'B1n-1/DEFECT-2: Forbidden attribute Lead.name must be cleared from OptOutService output.'
            );
        }
        $this->assertSame([$ownLead->getId()], $returnedIds);

        // When ALL target scopes are denied (narrow OAuth2 scopes=['TargetList'] -> $queryList === []),
        // OptOutService::find() must return 0 cleanly without empty-UNION SQL syntax error.
        $scopedTlUser = $em->getEntityById(User::ENTITY_TYPE, $noTargetsUser->getId());
        $scopedTlUser->setScopes([\Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE]);
        $scopedOptOutService = $this->getInjectableFactory()->createWithBinding(
            \Espo\Modules\Crm\Tools\TargetList\OptOutService::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $scopedTlUser)
                ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($scopedTlUser))
                ->build()
        );
        $emptyResult = $scopedOptOutService->find($targetList->getId(), SearchParams::create()->withMaxSize(20));
        $this->assertSame(0, $emptyResult->getTotal());
        $this->assertCount(0, $emptyResult->getCollection());

        // R1 BLOCKER-5: optOut() & cancelOptOut() must enforce TargetList link edit ACL (entityAcl/GlobalRestriction via checkLink)
        // and reject unsupported types with Forbidden before entityProvider->get() lookup.
        $noLinkEditUser = $this->createUser([
            'userName' => 'b1n1_tl_nolinkedit',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                \Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
                \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE => ['read' => 'all'],
            ],
        ]);
        $noLinkEditUser = $em->getEntityById(User::ENTITY_TYPE, $noLinkEditUser->getId());
        $this->authenticate('b1n1_tl_nolinkedit', password: '1');
        $noLinkEditOptOut = $this->getInjectableFactory()->create(\Espo\Modules\Crm\Tools\TargetList\OptOutService::class);

        $aclMock = $this->createMock(\Espo\Core\Acl::class);
        $aclMock->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link, string $action = \Espo\Core\Acl\Table::ACTION_READ): bool =>
                !($scope === \Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE && $link === 'contacts' && $action === \Espo\Core\Acl\Table::ACTION_EDIT)
        );
        $aclMock->method('checkField')->willReturn(true);
        $aclMock->method('checkEntityEdit')->willReturn(true);
        $aclMock->method('check')->willReturn(true);
        $restrictedLinkOptOut = $this->getInjectableFactory()->createWithBinding(
            \Espo\Modules\Crm\Tools\TargetList\OptOutService::class,
            BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\Acl::class, $aclMock)
                ->build()
        );

        $optOutLinkBlocked = false;
        try {
            $restrictedLinkOptOut->optOut($targetList->getId(), \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, $secretContact->getId());
        } catch (Forbidden) {
            $optOutLinkBlocked = true;
        }
        $this->assertTrue(
            $optOutLinkBlocked,
            'B1n-1/R1-BLOCKER-5: OptOutService::optOut() must enforce TargetList link edit ACL.'
        );

        $cancelLinkBlocked = false;
        try {
            $restrictedLinkOptOut->cancelOptOut($targetList->getId(), \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, $secretContact->getId());
        } catch (Forbidden) {
            $cancelLinkBlocked = true;
        }
        $this->assertTrue(
            $cancelLinkBlocked,
            'B1n-1/R1-BLOCKER-5: OptOutService::cancelOptOut() must enforce TargetList link edit ACL.'
        );

        $badTypeBlocked = false;
        try {
            $noLinkEditOptOut->optOut($targetList->getId(), 'InvalidNonExistentScope', 'nonexistent01');
        } catch (Forbidden) {
            $badTypeBlocked = true;
        }
        $this->assertTrue(
            $badTypeBlocked,
            'B1n-1/R1-BLOCKER-5: OptOutService::optOut() must reject unsupported targetType with Forbidden before entity lookup.'
        );

        // R2 Note-1: Denied target scope with non-existent ID must throw Forbidden (not NotFound), closing ID oracle.
        $this->authenticate('b1n1_tl_acl_user', password: '1');
        $oracleOptOut = $this->getInjectableFactory()->create(\Espo\Modules\Crm\Tools\TargetList\OptOutService::class);
        $deniedScopeNonExistentBlocked = false;
        try {
            $oracleOptOut->optOut($targetList->getId(), \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, 'nonexistent_contact_id_99');
        } catch (Forbidden) {
            $deniedScopeNonExistentBlocked = true;
        }
        $this->assertTrue(
            $deniedScopeNonExistentBlocked,
            'B1n-1/R2-Note-1: OptOutService::optOut() on denied target scope must throw Forbidden before existence lookup.'
        );
        $this->authenticate('b1n1_tl_nolinkedit', password: '1');

        // Positive control: user with Contact.name readable sees name populated via Expression::column(Field::NAME).
        $readableResult = $noLinkEditOptOut->find($targetList->getId(), SearchParams::create()->withMaxSize(20));
        $this->assertGreaterThanOrEqual(1, $readableResult->getTotal());
        $foundContactName = null;
        foreach ($readableResult->getCollection() as $item) {
            if ($item->getId() === $secretContact->getId()) {
                $foundContactName = $item->get('name');
            }
        }
        $this->assertSame('Hidden Contact', $foundContactName);

        // DEFECT-2 bonus: OptOutService::cancelOptOut() must dispatch hook 'afterCancelOptOut' (not 'TargetList').
        $this->authenticate(null);
        $hookManagerSpy = $this->createMock(\Espo\Core\HookManager::class);
        $hookManagerSpy
            ->expects($this->once())
            ->method('process')
            ->with(
                \Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE,
                'afterCancelOptOut',
                $this->callback(static fn ($e): bool => $e instanceof \Espo\Modules\Crm\Entities\TargetList && $e->getId() === $targetList->getId()),
                [],
                $this->callback(static fn (array $data): bool => ($data['targetId'] ?? null) === $secretContact->getId())
            );
        $optOutWithSpy = $this->getInjectableFactory()->createWithBinding(
            \Espo\Modules\Crm\Tools\TargetList\OptOutService::class,
            BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\HookManager::class, $hookManagerSpy)
                ->build()
        );
        $optOutWithSpy->cancelOptOut($targetList->getId(), \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, $secretContact->getId());
    }

    public function testQa0515High2OptOutPersonNameSubfieldAndErasorLinkParentAcl(): void
    {
        $em = $this->getEntityManager();
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);

        $targetList = $em->createEntity(\Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE, [
            'name' => 'QA0515 PersonName OptOut List',
        ]);
        $contact = $em->createEntity(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, [
            'salutationName' => 'Dr.',
            'firstName' => 'AliceSecret',
            'lastName' => 'ConfidentialSurname',
        ]);
        $account = $em->createEntity(\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE, [
            'name' => 'Public Acme Corp',
        ]);

        $tlRepo = $em->getRDBRepository(\Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE);
        $tlRepo->getRelation($targetList, 'contacts')->relate($contact, ['optedOut' => true]);
        $tlRepo->getRelation($targetList, 'accounts')->relate($account, ['optedOut' => true]);

        // 1. QA 05:15 HIGH-2: Restricting any personName sub-field (lastName / firstName / salutationName)
        //    MUST suppress composite Contact.name in OptOutService::find(), while leaving Account.name intact.
        foreach (['lastName', 'firstName', 'salutationName'] as $deniedSubField) {
            $userName = 'qa0515_deny_' . strtolower($deniedSubField);
            $this->createUser([
                'userName' => $userName,
                'type' => User::TYPE_REGULAR,
            ], [
                'data' => [
                    \Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE => ['read' => 'all'],
                    \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE => ['read' => 'all'],
                    \Espo\Modules\Crm\Entities\Account::ENTITY_TYPE => ['read' => 'all'],
                ],
                'fieldData' => [
                    \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE => [
                        $deniedSubField => ['read' => 'no', 'edit' => 'no'],
                    ],
                ],
            ]);

            $this->authenticate($userName, password: '1');
            $optOutService = $this->getInjectableFactory()->create(\Espo\Modules\Crm\Tools\TargetList\OptOutService::class);
            $result = $optOutService->find($targetList->getId(), SearchParams::create()->withMaxSize(20));

            $this->assertSame(2, $result->getTotal());
            $contactRow = null;
            $accountRow = null;
            foreach ($result->getCollection() as $item) {
                if ($item->getId() === $contact->getId()) {
                    $contactRow = $item;
                }
                if ($item->getId() === $account->getId()) {
                    $accountRow = $item;
                }
            }
            $this->assertNotNull($contactRow);
            $this->assertNotNull($accountRow);
            $this->assertFalse(
                $contactRow->has('name'),
                "QA 05:15 HIGH-2: Denying Contact.{$deniedSubField} must clear composite Contact.name in OptOutService::find()."
            );
            $this->assertNull(
                $contactRow->get('name'),
                "QA 05:15 HIGH-2: Denying Contact.{$deniedSubField} must not leak personName value."
            );
            $this->assertSame(
                'Public Acme Corp',
                $accountRow->get('name'),
                "QA 05:15 HIGH-2 BC: Account.name must remain readable when Contact.{$deniedSubField} is denied."
            );
        }

        // Positive BC control: user without Contact name subfield restrictions still sees full Contact.name.
        $this->createUser([
            'userName' => 'qa0515_allow_contact_name',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                \Espo\Modules\Crm\Entities\TargetList::ENTITY_TYPE => ['read' => 'all'],
                \Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE => ['read' => 'all'],
            ],
        ]);
        $this->authenticate('qa0515_allow_contact_name', password: '1');
        $allowedOptOut = $this->getInjectableFactory()->create(\Espo\Modules\Crm\Tools\TargetList\OptOutService::class);
        $allowedResult = $allowedOptOut->find($targetList->getId(), SearchParams::create()->withMaxSize(20));
        $allowedName = null;
        foreach ($allowedResult->getCollection() as $item) {
            if ($item->getId() === $contact->getId()) {
                $allowedName = $item->get('name');
            }
        }
        $this->assertSame('AliceSecret ConfidentialSurname', $allowedName);

        // 2. QA 05:15 LOW: OptOutService::find() must fail closed when constructed with $user = null
        //    (preventing silent fallback to container's default/system User).
        $nullUserService = new \Espo\Modules\Crm\Tools\TargetList\OptOutService(
            $em,
            $this->getInjectableFactory()->create(\Espo\Modules\Crm\Tools\TargetList\MetadataProvider::class),
            $this->getInjectableFactory()->create(\Espo\Core\Record\EntityProvider::class),
            $this->getContainer()->getByClass(\Espo\Core\HookManager::class),
            $this->getContainer()->getByClass(\Espo\Core\Acl::class),
            $this->getInjectableFactory(),
            null
        );
        $nullUserBlocked = false;
        try {
            $nullUserService->find($targetList->getId(), SearchParams::create()->withMaxSize(20));
        } catch (\RuntimeException) {
            $nullUserBlocked = true;
        }
        $this->assertTrue(
            $nullUserBlocked,
            'QA 05:15 LOW: OptOutService::find() must fail closed with RuntimeException when $this->user is null.'
        );

        // 3. QA 05:15 LOW: DataPrivacy\Erasor must enforce Acl::checkLink(..., ACTION_EDIT) on FieldType::LINK_PARENT.
        $this->authenticate(null);
        $task = $em->createEntity(\Espo\Modules\Crm\Entities\Task::ENTITY_TYPE, [
            'name' => 'QA0515 Parent Link Task',
            'parentType' => \Espo\Modules\Crm\Entities\Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
        ]);

        $aclMock = $this->createMock(\Espo\Core\Acl::class);
        $aclMock->method('getPermissionLevel')->willReturn(\Espo\Core\Acl\Table::LEVEL_YES);
        $aclMock->method('check')->willReturn(true);
        $aclMock->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMock->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link, string $action = \Espo\Core\Acl\Table::ACTION_READ): bool =>
                !($scope === \Espo\Modules\Crm\Entities\Task::ENTITY_TYPE && $link === 'parent' && $action === \Espo\Core\Acl\Table::ACTION_EDIT)
        );

        $restrictedErasor = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\Acl::class, $aclMock)
                ->build()
        );
        $parentEraseBlocked = false;
        try {
            $restrictedErasor->erase(\Espo\Modules\Crm\Entities\Task::ENTITY_TYPE, $task->getId(), ['parent']);
        } catch (Forbidden) {
            $parentEraseBlocked = true;
        }
        $this->assertTrue(
            $parentEraseBlocked,
            'QA 05:15 LOW: DataPrivacy\\Erasor must reject LINK_PARENT erase when checkLink(..., ACTION_EDIT) is false.'
        );
        $reloadedTask = $em->getEntityById(\Espo\Modules\Crm\Entities\Task::ENTITY_TYPE, $task->getId());
        $this->assertSame($account->getId(), $reloadedTask->get('parentId'));
        $this->assertSame(\Espo\Modules\Crm\Entities\Account::ENTITY_TYPE, $reloadedTask->get('parentType'));

        // Positive BC control: Admin Erasor CAN still erase editable LINK_PARENT Task.parent.
        $adminUser = $this->createUser(['userName' => 'qa0515_parent_erase_admin', 'type' => User::TYPE_ADMIN]);
        $adminUser = $em->getEntityById(User::ENTITY_TYPE, $adminUser->getId());
        $adminErasor = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $adminUser)
                ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($adminUser))
                ->build()
        );
        $adminErasor->erase(\Espo\Modules\Crm\Entities\Task::ENTITY_TYPE, $task->getId(), ['parent']);
        $erasedTask = $em->getEntityById(\Espo\Modules\Crm\Entities\Task::ENTITY_TYPE, $task->getId());
        $this->assertNull($erasedTask->get('parentId'));
        $this->assertNull($erasedTask->get('parentType'));
    }

    public function testAudit3ErasorEnforcesLinkEditAclForFileImageAttachmentEmailAndPhone(): void
    {
        $em = $this->getEntityManager();
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);

        $this->authenticate(null);

        // 1. FieldType::FILE (Document.file)
        $docAttachment = $em->createEntity(\Espo\Entities\Attachment::ENTITY_TYPE, [
            'name' => 'audit3-doc.txt',
            'type' => 'text/plain',
            'role' => \Espo\Entities\Attachment::ROLE_ATTACHMENT,
            'field' => 'file',
        ]);
        $document = $em->createEntity(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, [
            'name' => 'Audit3 Doc',
            'fileId' => $docAttachment->getId(),
        ]);
        $docAttachment->set([
            'relatedType' => \Espo\Modules\Crm\Entities\Document::ENTITY_TYPE,
            'relatedId' => $document->getId(),
        ]);
        $em->saveEntity($docAttachment);

        // 2. FieldType::IMAGE (User.avatar)
        $avatarAttachment = $em->createEntity(\Espo\Entities\Attachment::ENTITY_TYPE, [
            'name' => 'audit3-avatar.png',
            'type' => 'image/png',
            'role' => \Espo\Entities\Attachment::ROLE_ATTACHMENT,
            'field' => 'avatar',
        ]);
        $avatarUser = $this->createUser([
            'userName' => 'audit3_avatar_user',
            'type' => User::TYPE_REGULAR,
            'avatarId' => $avatarAttachment->getId(),
        ], []);
        $avatarAttachment->set([
            'relatedType' => User::ENTITY_TYPE,
            'relatedId' => $avatarUser->getId(),
        ]);
        $em->saveEntity($avatarAttachment);

        // 3. FieldType::ATTACHMENT_MULTIPLE (Task.attachments)
        $task = $em->createEntity(\Espo\Modules\Crm\Entities\Task::ENTITY_TYPE, [
            'name' => 'Audit3 Attachments Task',
        ]);
        $taskAttachment = $em->createEntity(\Espo\Entities\Attachment::ENTITY_TYPE, [
            'name' => 'audit3-task.txt',
            'type' => 'text/plain',
            'role' => \Espo\Entities\Attachment::ROLE_ATTACHMENT,
            'parentType' => \Espo\Modules\Crm\Entities\Task::ENTITY_TYPE,
            'parentId' => $task->getId(),
            'field' => 'attachments',
        ]);

        // 4 & 5. FieldType::EMAIL & FieldType::PHONE (Contact.emailAddress / phoneNumber)
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Audit3',
            'lastName' => 'Contact',
            'emailAddress' => 'audit3-link-acl@example.test',
            'phoneNumber' => '+15550109999',
        ]);

        $deniedCases = [
            [\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, $document->getId(), 'file', 'file'],
            [User::ENTITY_TYPE, $avatarUser->getId(), 'avatar', 'avatar'],
            [\Espo\Modules\Crm\Entities\Task::ENTITY_TYPE, $task->getId(), 'attachments', 'attachments'],
            [Contact::ENTITY_TYPE, $contact->getId(), 'emailAddress', \Espo\Core\Name\Link::EMAIL_ADDRESSES],
            [Contact::ENTITY_TYPE, $contact->getId(), 'phoneNumber', \Espo\Core\Name\Link::PHONE_NUMBERS],
        ];

        foreach ($deniedCases as [$scope, $entityId, $field, $deniedLink]) {
            $aclMock = $this->createMock(\Espo\Core\Acl::class);
            $aclMock->method('getPermissionLevel')->willReturn(\Espo\Core\Acl\Table::LEVEL_YES);
            $aclMock->method('check')->willReturn(true);
            $aclMock->method('getScopeForbiddenFieldList')->willReturn([]);
            $aclMock->method('checkLink')->willReturnCallback(
                static fn (string $s, string $l, string $a = \Espo\Core\Acl\Table::ACTION_READ): bool =>
                    !($s === $scope && $l === $deniedLink && $a === \Espo\Core\Acl\Table::ACTION_EDIT)
            );

            $restrictedErasor = $this->getInjectableFactory()->createWithBinding(
                \Espo\Tools\DataPrivacy\Erasor::class,
                BindingContainerBuilder::create()
                    ->bindInstance(\Espo\Core\Acl::class, $aclMock)
                    ->build()
            );

            $blocked = false;
            try {
                $restrictedErasor->erase($scope, $entityId, [$field]);
            } catch (Forbidden) {
                $blocked = true;
            }

            $this->assertTrue(
                $blocked,
                "AUDIT3-F2: Erasor must reject {$scope}.{$field} erase when checkLink('{$scope}', '{$deniedLink}', ACTION_EDIT) is false."
            );
        }

        // Verify none of the blocked erasures mutated persisted data or removed attachments.
        $this->assertSame(
            $docAttachment->getId(),
            $em->getEntityById(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, $document->getId())?->get('fileId')
        );
        $this->assertNotNull($em->getEntityById(\Espo\Entities\Attachment::ENTITY_TYPE, $docAttachment->getId()));
        $this->assertSame(
            $avatarAttachment->getId(),
            $em->getEntityById(User::ENTITY_TYPE, $avatarUser->getId())?->get('avatarId')
        );
        $this->assertNotNull($em->getEntityById(\Espo\Entities\Attachment::ENTITY_TYPE, $avatarAttachment->getId()));
        $this->assertNotNull($em->getEntityById(\Espo\Entities\Attachment::ENTITY_TYPE, $taskAttachment->getId()));

        $reloadedContact = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('audit3-link-acl@example.test', $reloadedContact?->get('emailAddress'));
        $this->assertSame('+15550109999', $reloadedContact?->get('phoneNumber'));

        // Positive BC controls: Admin Erasor CAN still erase editable FILE, ATTACHMENT_MULTIPLE, EMAIL, PHONE.
        $adminUser = $this->createUser(['userName' => 'audit3_link_erase_admin', 'type' => User::TYPE_ADMIN]);
        $adminUser = $em->getEntityById(User::ENTITY_TYPE, $adminUser->getId());
        $adminErasor = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $adminUser)
                ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($adminUser))
                ->build()
        );

        $adminErasor->erase(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, $document->getId(), ['file']);
        $this->assertNull($em->getEntityById(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, $document->getId())?->get('fileId'));

        $adminErasor->erase(\Espo\Modules\Crm\Entities\Task::ENTITY_TYPE, $task->getId(), ['attachments']);
        $this->assertNull($em->getEntityById(\Espo\Entities\Attachment::ENTITY_TYPE, $taskAttachment->getId()));

        $adminErasor->erase(Contact::ENTITY_TYPE, $contact->getId(), ['emailAddress', 'phoneNumber']);
        $erasedContact = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertStringStartsWith('ERASED:', (string) $erasedContact?->get('emailAddress'));
        $this->assertStringStartsWith('ERASED:', (string) $erasedContact?->get('phoneNumber'));
    }

    public function testRound4F1Bug52ErasorEnforcesCompositeFieldAndSubfieldBidirectionalAcl(): void
    {
        $em = $this->getEntityManager();
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);

        $this->authenticate(null);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'salutationName' => 'Dr.',
            'firstName' => 'Alice',
            'lastName' => 'Confidential',
            'addressStreet' => '100 Secret Ave',
            'addressCity' => 'Zurich',
            'description' => 'Erasable note',
        ]);

        // V1: Sub-field Contact.lastName edit=no must block erasing composite parent ['name'].
        $userV1 = $this->createUser(
            ['userName' => 'bug52_v1_sub_denied', 'type' => User::TYPE_REGULAR],
            [
                'dataPrivacyPermission' => 'yes',
                'data' => [
                    Contact::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
                ],
                'fieldData' => [
                    Contact::ENTITY_TYPE => [
                        'lastName' => ['read' => 'yes', 'edit' => 'no'],
                    ],
                ],
            ]
        );
        $userV1 = $em->getEntityById(User::ENTITY_TYPE, $userV1->getId());
        $erasorV1 = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $userV1)
                ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($userV1))
                ->build()
        );

        $blockedV1 = false;
        try {
            $erasorV1->erase(Contact::ENTITY_TYPE, $contact->getId(), ['name']);
        } catch (Forbidden) {
            $blockedV1 = true;
        }
        $this->assertTrue(
            $blockedV1,
            'ROUND4-F1/BUG-52 V1: Contact.lastName edit=no must block erasing composite parent field name.'
        );

        $afterV1 = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('Confidential', $afterV1?->get('lastName'));
        $this->assertSame('Alice', $afterV1?->get('firstName'));

        // V2: Role UI default — composite parent Contact.name edit=no must block erasing sub-fields ['lastName'], ['firstName'], ['salutationName'].
        $userV2 = $this->createUser(
            ['userName' => 'bug52_v2_parent_denied', 'type' => User::TYPE_REGULAR],
            [
                'dataPrivacyPermission' => 'yes',
                'data' => [
                    Contact::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
                ],
                'fieldData' => [
                    Contact::ENTITY_TYPE => [
                        'name' => ['read' => 'yes', 'edit' => 'no'],
                    ],
                ],
            ]
        );
        $userV2 = $em->getEntityById(User::ENTITY_TYPE, $userV2->getId());
        $erasorV2 = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $userV2)
                ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($userV2))
                ->build()
        );

        foreach (['lastName', 'firstName', 'salutationName'] as $subField) {
            $blockedV2 = false;
            try {
                $erasorV2->erase(Contact::ENTITY_TYPE, $contact->getId(), [$subField]);
            } catch (Forbidden) {
                $blockedV2 = true;
            }
            $this->assertTrue(
                $blockedV2,
                "ROUND4-F1/BUG-52 V2: Contact.name edit=no must block erasing sub-field '{$subField}'."
            );
        }

        $afterV2 = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('Dr.', $afterV2?->get('salutationName'));
        $this->assertSame('Alice', $afterV2?->get('firstName'));
        $this->assertSame('Confidential', $afterV2?->get('lastName'));

        // V3a & V3b: Address composite <-> sub-field bidirectional enforcement.
        $userV3a = $this->createUser(
            ['userName' => 'bug52_v3a_street_denied', 'type' => User::TYPE_REGULAR],
            [
                'dataPrivacyPermission' => 'yes',
                'data' => [
                    Contact::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
                ],
                'fieldData' => [
                    Contact::ENTITY_TYPE => [
                        'addressStreet' => ['read' => 'yes', 'edit' => 'no'],
                    ],
                ],
            ]
        );
        $userV3a = $em->getEntityById(User::ENTITY_TYPE, $userV3a->getId());
        $erasorV3a = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $userV3a)
                ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($userV3a))
                ->build()
        );

        $blockedV3a = false;
        try {
            $erasorV3a->erase(Contact::ENTITY_TYPE, $contact->getId(), ['address']);
        } catch (Forbidden) {
            $blockedV3a = true;
        }
        $this->assertTrue(
            $blockedV3a,
            'ROUND4-F1/BUG-52 V3a: Contact.addressStreet edit=no must block erasing composite field address.'
        );

        $userV3b = $this->createUser(
            ['userName' => 'bug52_v3b_address_denied', 'type' => User::TYPE_REGULAR],
            [
                'dataPrivacyPermission' => 'yes',
                'data' => [
                    Contact::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
                ],
                'fieldData' => [
                    Contact::ENTITY_TYPE => [
                        'address' => ['read' => 'yes', 'edit' => 'no'],
                    ],
                ],
            ]
        );
        $userV3b = $em->getEntityById(User::ENTITY_TYPE, $userV3b->getId());
        $erasorV3b = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $userV3b)
                ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($userV3b))
                ->build()
        );

        $blockedV3b = false;
        try {
            $erasorV3b->erase(Contact::ENTITY_TYPE, $contact->getId(), ['addressStreet']);
        } catch (Forbidden) {
            $blockedV3b = true;
        }
        $this->assertTrue(
            $blockedV3b,
            'ROUND4-F1/BUG-52 V3b: Contact.address edit=no must block erasing sub-field addressStreet.'
        );

        // Unknown field name must also be rejected rather than acquiring locks / triggering save hooks.
        $blockedUnknown = false;
        try {
            $erasorV3b->erase(Contact::ENTITY_TYPE, $contact->getId(), ['nonExistentBogusField']);
        } catch (Forbidden) {
            $blockedUnknown = true;
        }
        $this->assertTrue(
            $blockedUnknown,
            'ROUND4-F1: Unknown field name must be rejected with Forbidden.'
        );

        $afterV3 = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('100 Secret Ave', $afterV3?->get('addressStreet'));
        $this->assertSame('Zurich', $afterV3?->get('addressCity'));

        // V4: Link-level edit ACL on emailAddresses / phoneNumbers must also block synthesized sub-fields
        //     (emailAddressIsOptedOut / emailAddressIsInvalid / phoneNumberIsOptedOut / phoneNumberIsInvalid)
        //     so GDPR opt-out/invalid flags cannot be silently wiped to false.
        $contactOptOut = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'OptOut',
            'lastName' => 'Protected',
            'emailAddress' => 'bug52-optout-protected@example.test',
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
            'phoneNumber' => '+15550198888',
            'phoneNumberIsOptedOut' => true,
            'phoneNumberIsInvalid' => true,
        ]);

        $linkDeniedCases = [
            ['emailAddresses', 'emailAddressIsOptedOut'],
            ['emailAddresses', 'emailAddressIsInvalid'],
            ['phoneNumbers', 'phoneNumberIsOptedOut'],
            ['phoneNumbers', 'phoneNumberIsInvalid'],
        ];

        foreach ($linkDeniedCases as [$deniedLink, $subField]) {
            $aclMock = $this->createMock(\Espo\Core\Acl::class);
            $aclMock->method('getPermissionLevel')->willReturn(\Espo\Core\Acl\Table::LEVEL_YES);
            $aclMock->method('check')->willReturn(true);
            $aclMock->method('getScopeForbiddenFieldList')->willReturn([]);
            $aclMock->method('getScopeForbiddenAttributeList')->willReturn([]);
            $aclMock->method('checkLink')->willReturnCallback(
                static fn (string $s, string $l, string $a = \Espo\Core\Acl\Table::ACTION_READ): bool =>
                    !($s === Contact::ENTITY_TYPE && $l === $deniedLink && $a === \Espo\Core\Acl\Table::ACTION_EDIT)
            );

            $linkRestrictedErasor = $this->getInjectableFactory()->createWithBinding(
                \Espo\Tools\DataPrivacy\Erasor::class,
                BindingContainerBuilder::create()
                    ->bindInstance(\Espo\Core\Acl::class, $aclMock)
                    ->build()
            );

            $blockedSubLink = false;
            try {
                $linkRestrictedErasor->erase(Contact::ENTITY_TYPE, $contactOptOut->getId(), [$subField]);
            } catch (Forbidden) {
                $blockedSubLink = true;
            }
            $this->assertTrue(
                $blockedSubLink,
                "ROUND4-F1/R2: Denying link '{$deniedLink}' edit must block erasing synthesized sub-field '{$subField}'."
            );
        }

        $reloadedOptOut = $em->getEntityById(Contact::ENTITY_TYPE, $contactOptOut->getId());
        $this->assertTrue((bool) $reloadedOptOut?->get('emailAddressIsOptedOut'));
        $this->assertTrue((bool) $reloadedOptOut?->get('emailAddressIsInvalid'));
        $this->assertTrue((bool) $reloadedOptOut?->get('phoneNumberIsOptedOut'));
        $this->assertTrue((bool) $reloadedOptOut?->get('phoneNumberIsInvalid'));

        // Positive BC controls: user with address edit=no can still erase unrelated editable description;
        // unrestricted DataPrivacy user can still erase composite name & address.
        $erasorV3b->erase(Contact::ENTITY_TYPE, $contact->getId(), ['description']);
        $this->assertNull($em->getEntityById(Contact::ENTITY_TYPE, $contact->getId())?->get('description'));

        $allowedUser = $this->createUser(
            ['userName' => 'bug52_allowed_user', 'type' => User::TYPE_REGULAR],
            [
                'dataPrivacyPermission' => 'yes',
                'data' => [
                    Contact::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
                ],
            ]
        );
        $allowedUser = $em->getEntityById(User::ENTITY_TYPE, $allowedUser->getId());
        $allowedErasor = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\DataPrivacy\Erasor::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $allowedUser)
                ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($allowedUser))
                ->build()
        );
        $allowedErasor->erase(Contact::ENTITY_TYPE, $contact->getId(), ['name', 'address']);
        $erased = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertNull($erased?->get('firstName'));
        $this->assertNull($erased?->get('lastName'));
        $this->assertNull($erased?->get('addressStreet'));
        $this->assertNull($erased?->get('addressCity'));
    }
}
