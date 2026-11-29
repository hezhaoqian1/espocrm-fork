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

use Espo\Controllers\DashboardTemplate as DashboardTemplateController;
use Espo\Core\Authentication\TwoFactor\Email\Util as TwoFactorEmailUtil;
use Espo\Core\Authentication\TwoFactor\Sms\Util as TwoFactorSmsUtil;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Json;
use Espo\Entities\DashboardTemplate;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Tools\Dashboard\Service as DashboardService;
use Espo\Tools\UserSecurity\Api\PostRevokeAllAuthenticationTokens;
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
}
