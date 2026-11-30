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

namespace tests\integration\Espo\User;

use Espo\Controllers\ExternalAccount as ExternalAccountController;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Utils\Json;
use Espo\Entities\ExternalAccount;
use Espo\Entities\Integration;
use Espo\Entities\User;
use Espo\Services\Integration as IntegrationService;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Export\Service as ExportService;
use Espo\Tools\Export\ServiceParams as ExportServiceParams;
use Espo\Tools\ExternalAccount\Service as ExternalAccountService;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\Import\Service as ImportService;
use tests\integration\Core\BaseTestCase;

class ExternalAccountTest extends BaseTestCase
{
    public function testBug49ExternalAccountCrossUserOverwriteTokenTheftRecordBypassAndSuperAdminProtection(): void
    {
        $metadata = $this->getMetadata();
        $metadata->set('integrations', 'Google', [
            'allowUserAccounts' => true,
            'authMethod' => 'OAuth2',
            'clientClassName' => \Espo\Core\ExternalAccount\Clients\Google::class,
        ]);
        $metadata->save();

        $em = $this->getEntityManager();

        $superAdmin = $this->createUser([
            'userName' => 'ea_super_admin',
            'type' => User::TYPE_SUPER_ADMIN,
        ], []);

        $regularAdmin = $this->createUser([
            'userName' => 'ea_regular_admin',
            'type' => User::TYPE_ADMIN,
        ], []);

        $attacker = $this->createUser([
            'userName' => 'ea_attacker_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                'ExternalAccount' => true,
            ],
            'exportPermission' => 'yes',
        ]);

        $otherRegular = $this->createUser([
            'userName' => 'ea_victim_regular',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                'ExternalAccount' => true,
            ],
        ]);

        // Seed super-admin and attacker ExternalAccount rows directly in DB with OAuth2 secrets.
        $superAdminEaId = 'Google__' . $superAdmin->getId();
        $superAdminEa = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($superAdminEaId);
        $this->assertInstanceOf(ExternalAccount::class, $superAdminEa);
        $superAdminEa->set([
            'enabled' => true,
            'data' => (object) [
                'accessToken' => 'super-admin-oauth-access-token',
                'refreshToken' => 'super-admin-oauth-refresh-token',
                'email' => 'super@example.test',
            ],
        ]);
        $em->saveEntity($superAdminEa);

        $attackerEaId = 'Google__' . $attacker->getId();
        $attackerEa = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($attackerEaId);
        $this->assertInstanceOf(ExternalAccount::class, $attackerEa);
        $attackerEa->set([
            'enabled' => true,
            'data' => (object) [
                'accessToken' => 'attacker-oauth-access-token',
                'refreshToken' => 'attacker-oauth-refresh-token',
                'email' => 'attacker@example.test',
            ],
        ]);
        $em->saveEntity($attackerEa);

        // 1. Authenticate as regular user with ExternalAccount: true.
        $this->authenticate('ea_attacker_user', password: '1');
        $this->assertSame(
            $attacker->getId(),
            $this->getContainer()->getByClass(User::class)->getId()
        );

        $eaToolService = $this->getInjectableFactory()->create(ExternalAccountService::class);
        $eaController = $this->getInjectableFactory()->create(ExternalAccountController::class);

        // 1a. PUT /ExternalAccount/Google__{ownId} with body {"id": "Google__{superAdminId}"} MUST throw Forbidden.
        $bodyIdOverwriteBlocked = false;
        try {
            $eaToolService->update($attackerEaId, (object) [
                'id' => $superAdminEaId,
                'enabled' => false,
            ]);
        } catch (Forbidden) {
            $bodyIdOverwriteBlocked = true;
        }
        $this->assertTrue(
            $bodyIdOverwriteBlocked,
            'BUG-49: Regular user must not overwrite super-admin ExternalAccount via body id.'
        );

        // 1b. Non-string body id MUST also throw Forbidden.
        foreach ([null, 123, ['Google__1']] as $badId) {
            $nonStringBlocked = false;
            try {
                $eaToolService->update($attackerEaId, (object) [
                    'id' => $badId,
                    'enabled' => true,
                ]);
            } catch (Forbidden) {
                $nonStringBlocked = true;
            }
            $this->assertTrue($nonStringBlocked, 'BUG-49: Non-string body id must throw Forbidden.');
        }

        // 1c. POST /ExternalAccount/action/getDuplicateAttributes MUST NOT leak super-admin OAuth2 tokens!
        $dupTokenTheftBlocked = false;
        try {
            $dupReq = $this->createRequest(
                'POST',
                headers: ['Content-Type' => 'application/json'],
                body: Json::encode(['id' => $superAdminEaId]),
                resourcePath: '/ExternalAccount/action/getDuplicateAttributes',
            );
            $eaController->postActionGetDuplicateAttributes($dupReq);
        } catch (Forbidden) {
            $dupTokenTheftBlocked = true;
        }
        $this->assertTrue(
            $dupTokenTheftBlocked,
            'BUG-49 (F1): POST /ExternalAccount/action/getDuplicateAttributes must throw Forbidden (must not leak OAuth2 tokens).'
        );

        // 1d. PATCH /ExternalAccount/Google__{superAdminId} MUST throw Forbidden (must not hit raw RecordBase::patchActionUpdate).
        $patchBypassBlocked = false;
        try {
            $patchReq = $this->createRequest(
                'PATCH',
                headers: ['Content-Type' => 'application/json'],
                body: Json::encode(['enabled' => false]),
                routeParams: ['id' => $superAdminEaId],
                resourcePath: '/ExternalAccount/' . $superAdminEaId,
            );
            $eaController->patchActionUpdate($patchReq, $this->createResponse());
        } catch (Forbidden) {
            $patchBypassBlocked = true;
        }
        $this->assertTrue(
            $patchBypassBlocked,
            'BUG-49 (F1): PATCH /ExternalAccount/{victimId} must throw Forbidden.'
        );

        // 1e. DELETE /ExternalAccount/Google__{superAdminId} MUST throw Forbidden.
        $deleteBypassBlocked = false;
        try {
            $delReq = $this->createRequest(
                'DELETE',
                routeParams: ['id' => $superAdminEaId],
                resourcePath: '/ExternalAccount/' . $superAdminEaId,
            );
            $eaController->deleteActionDelete($delReq, $this->createResponse());
        } catch (Forbidden) {
            $deleteBypassBlocked = true;
        }
        $this->assertTrue(
            $deleteBypassBlocked,
            'BUG-49 (F1): DELETE /ExternalAccount/{victimId} must throw Forbidden.'
        );

        // 1f. POST /ExternalAccount MUST throw Forbidden.
        $createBypassBlocked = false;
        try {
            $createReq = $this->createRequest(
                'POST',
                headers: ['Content-Type' => 'application/json'],
                body: Json::encode([
                    'id' => 'Google__' . $otherRegular->getId(),
                    'enabled' => true,
                    'data' => ['accessToken' => 'poisoned'],
                ]),
                resourcePath: '/ExternalAccount',
            );
            $eaController->postActionCreate($createReq, $this->createResponse());
        } catch (Forbidden) {
            $createBypassBlocked = true;
        }
        $this->assertTrue(
            $createBypassBlocked,
            'BUG-49 (F1): POST /ExternalAccount must throw Forbidden.'
        );

        // 1g. Export on ExternalAccount MUST throw Forbidden (must not dump external_account table).
        $exportBlocked = false;
        try {
            $this->getInjectableFactory()
                ->create(ExportService::class)
                ->process(
                    ExportParams::create(ExternalAccount::ENTITY_TYPE),
                    ExportServiceParams::create()
                );
        } catch (Forbidden) {
            $exportBlocked = true;
        }
        $this->assertTrue(
            $exportBlocked,
            'BUG-49 (F1): Export on ExternalAccount must throw Forbidden.'
        );

        // 1h. Own PUT /ExternalAccount/Google__{ownId} must strip accessToken/refreshToken from response
        //     and ignore injected accessToken / data fields while keeping DB tokens intact.
        $ownUpdateResult = $eaToolService->update($attackerEaId, (object) [
            'enabled' => true,
            'accessToken' => 'forged-access',
            'data' => (object) ['accessToken' => 'forged-data'],
            'customFlag' => true,
        ]);
        $this->assertFalse(
            property_exists($ownUpdateResult, 'accessToken'),
            'BUG-49: ExternalAccount::update() response must NOT echo accessToken.'
        );
        $this->assertFalse(
            property_exists($ownUpdateResult, 'refreshToken'),
            'BUG-49: ExternalAccount::update() response must NOT echo refreshToken.'
        );
        $this->assertTrue($ownUpdateResult->customFlag ?? false);

        // Verify super-admin row in DB is completely intact and attacker DB accessToken was not overwritten.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $reloadedSuper = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($superAdminEaId);
        $this->assertTrue($reloadedSuper->isEnabled());
        $this->assertSame('super-admin-oauth-access-token', $reloadedSuper->get('accessToken'));
        $this->assertSame('super-admin-oauth-refresh-token', $reloadedSuper->get('refreshToken'));

        $reloadedAttacker = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($attackerEaId);
        $this->assertSame('attacker-oauth-access-token', $reloadedAttacker->get('accessToken'));

        // Verify own disable (enabled: false) legitimately clears data in DB.
        $this->authenticate('ea_attacker_user', password: '1');
        $attackerAcl = $this->getContainer()->getByClass(Acl::class);
        $this->assertFalse(
            $attackerAcl->checkScope(ExternalAccount::ENTITY_TYPE, Table::ACTION_CREATE),
            'BUG-49 (R2): Scope-level ExternalAccount create must return false.'
        );
        $this->assertFalse(
            $attackerAcl->checkScope(ExternalAccount::ENTITY_TYPE, Table::ACTION_DELETE),
            'BUG-49 (R2): Scope-level ExternalAccount delete must return false.'
        );

        // Case-variant and admin-only integration guards on ExternalAccount.
        $caseVariantEaBlocked = false;
        try {
            $this->getInjectableFactory()
                ->create(ExternalAccountService::class)
                ->update('googlemaps__' . $attacker->getId(), (object) ['enabled' => true]);
        } catch (NotFound) {
            $caseVariantEaBlocked = true;
        }
        $this->assertTrue(
            $caseVariantEaBlocked,
            'BUG-49 (R2): Case-variant integration ID (googlemaps__) must be rejected with NotFound.'
        );

        $adminOnlyEaBlocked = false;
        try {
            $this->getInjectableFactory()
                ->create(ExternalAccountService::class)
                ->update('GoogleMaps__' . $attacker->getId(), (object) ['enabled' => true]);
        } catch (Forbidden) {
            $adminOnlyEaBlocked = true;
        }
        $this->assertTrue(
            $adminOnlyEaBlocked,
            'BUG-49 (R2): Admin-only integration without allowUserAccounts (GoogleMaps__) must throw Forbidden.'
        );

        $disabledResult = $this->getInjectableFactory()
            ->create(ExternalAccountService::class)
            ->update($attackerEaId, (object) ['enabled' => false]);
        $this->assertFalse($disabledResult->enabled ?? true);

        $this->authenticate(null);
        $reloadedDisabled = $this->getEntityManager()
            ->getRDBRepositoryByClass(ExternalAccount::class)
            ->getById($attackerEaId);
        $this->assertFalse($reloadedDisabled->isEnabled());
        $this->assertNull($reloadedDisabled->get('accessToken'));
        $this->assertNull($reloadedDisabled->get('refreshToken'));

        // 2. Regular admin MUST be blocked from reading/updating super-admin or system ExternalAccount.
        $this->authenticate('ea_regular_admin', password: '1');
        $adminEaController = $this->getInjectableFactory()->create(ExternalAccountController::class);
        $adminEaTool = $this->getInjectableFactory()->create(ExternalAccountService::class);

        foreach ([$superAdminEaId, 'Google__system'] as $protectedId) {
            $readBlocked = false;
            try {
                $readReq = $this->createRequest('GET', routeParams: ['id' => $protectedId]);
                $adminEaController->getActionRead($readReq, $this->createResponse());
            } catch (Forbidden) {
                $readBlocked = true;
            }
            $this->assertTrue($readBlocked, "BUG-49: Regular admin must not read {$protectedId}.");

            $updBlocked = false;
            try {
                $adminEaTool->update($protectedId, (object) ['enabled' => false]);
            } catch (Forbidden) {
                $updBlocked = true;
            }
            $this->assertTrue($updBlocked, "BUG-49: Regular admin must not update {$protectedId}.");
        }

        // 2b. Services\Integration::update() must reject mismatched body id.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $integrationA = $em->getRDBRepositoryByClass(Integration::class)->getById('GoogleMaps');
        if (!$integrationA) {
            $integrationA = $em->createEntity(Integration::ENTITY_TYPE, [
                'id' => 'GoogleMaps',
                'enabled' => false,
            ]);
        }
        $integrationB = $em->getRDBRepositoryByClass(Integration::class)->getById('GoogleReCaptcha');
        if (!$integrationB) {
            $integrationB = $em->createEntity(Integration::ENTITY_TYPE, [
                'id' => 'GoogleReCaptcha',
                'enabled' => false,
            ]);
        }
        $integrationB->set('secretKey', 'recaptcha-top-secret-key');
        $em->saveEntity($integrationB);

        $this->authenticate('ea_super_admin', password: '1');
        $integrationService = $this->getInjectableFactory()->create(IntegrationService::class);
        $integrationBodyIdBlocked = false;
        try {
            $integrationService->update('GoogleMaps', (object) [
                'id' => 'GoogleReCaptcha',
                'enabled' => true,
            ]);
        } catch (Forbidden) {
            $integrationBodyIdBlocked = true;
        }
        $this->assertTrue(
            $integrationBodyIdBlocked,
            'BUG-49: Services\\Integration::update() must reject mismatched body id.'
        );

        // Case-variant PUT /Integration/googlerecaptcha MUST be rejected with NotFound
        // (must NOT match GoogleReCaptcha case-insensitively and echo secretKey or pollute config.php).
        $caseVariantIntegrationBlocked = false;
        try {
            $integrationService->update('googlerecaptcha', (object) [
                'enabled' => true,
            ]);
        } catch (NotFound) {
            $caseVariantIntegrationBlocked = true;
        }
        $this->assertTrue(
            $caseVariantIntegrationBlocked,
            'BUG-49 (R2): Case-variant Integration::update("googlerecaptcha") must throw NotFound instead of leaking secretKey.'
        );
        $integrationsConfig = $this->getConfig()->get('integrations');
        $this->assertFalse(
            is_object($integrationsConfig) && property_exists($integrationsConfig, 'googlerecaptcha'),
            'BUG-49 (R2): Case-variant Integration::update() must not pollute config.php with lowercase key.'
        );

        // 3. Super-admin CAN legitimately read & update another regular user's ExternalAccount (without secret leak).
        $superReadReq = $this->createRequest('GET', routeParams: ['id' => $attackerEaId]);
        $superReadMap = $this->getInjectableFactory()
            ->create(ExternalAccountController::class)
            ->getActionRead($superReadReq, $this->createResponse());
        $this->assertSame($attackerEaId, $superReadMap->id ?? null);
        $this->assertFalse(property_exists($superReadMap, 'accessToken'));

        // 4. B1d-F2: MariaDB PAD SPACE (trailing space), trailing newline, UCA diacritic collation variants,
        //    and dot-paths must be rejected across ExternalAccount and Integration.
        $this->authenticate('ea_attacker_user', password: '1');
        $attackerTool = $this->getInjectableFactory()->create(ExternalAccountService::class);
        foreach ([
            'GoogleMaps __' . $attacker->getId(),
            "GoogleMaps\n__" . $attacker->getId(),
            'Googlé__' . $attacker->getId(),
            'Google.Maps__' . $attacker->getId(),
        ] as $badEaId) {
            $badEaBlocked = false;
            try {
                $attackerTool->update($badEaId, (object) ['enabled' => true]);
            } catch (BadRequest | Forbidden | NotFound) {
                $badEaBlocked = true;
            }
            $this->assertTrue(
                $badEaBlocked,
                "B1d-F2: Non-ASCII / trailing-space / trailing-newline / dot-path ExternalAccount ID '{$badEaId}' must be rejected."
            );
        }

        // OAuthService::authorizationCode must NOT persist a dirty enabled row for an unknown integration.
        $dirtyOAuthId = 'NonExistentOAuth__' . $attacker->getId();
        $dirtyOAuthBlocked = false;
        try {
            $attackerTool->authorizationCode($dirtyOAuthId, 'fake-code');
        } catch (BadRequest | Forbidden | NotFound | \Espo\Core\Exceptions\Error) {
            $dirtyOAuthBlocked = true;
        }
        $this->assertTrue($dirtyOAuthBlocked);
        $this->assertSame(
            0,
            $this->getEntityManager()
                ->getRDBRepositoryByClass(ExternalAccount::class)
                ->where(['id' => $dirtyOAuthId])
                ->count(),
            'OAuthService::authorizationCode() must not persist a dirty ExternalAccount row for unknown integrations.'
        );

        $this->authenticate('ea_super_admin', password: '1');
        $superIntService = $this->getInjectableFactory()->create(IntegrationService::class);
        foreach (['GoogleReCaptcha ', "GoogleReCaptcha\n", 'GoogleReCaptchá', 'Google.ReCaptcha', 'UnknownNonMetaIntegration'] as $badIntId) {
            $badIntBlocked = false;
            try {
                $superIntService->update($badIntId, (object) ['enabled' => true]);
            } catch (BadRequest | NotFound) {
                $badIntBlocked = true;
            }
            $this->assertTrue(
                $badIntBlocked,
                "B1d-F2: Non-canonical / unknown Integration ID '{$badIntId}' must be rejected."
            );
        }

        // 5. B1d-F3: Scoped Admin OAuth token restricted to ["Import"] (no Admin scope) MUST NOT be able to
        //    write Integration via Import or pass ACL check for Integration.
        $this->authenticate('ea_regular_admin', password: '1');
        $scopedAdmin = $this->getContainer()->getByClass(User::class);
        $scopedAdmin->setScopes(['Import']);
        $scopedAcl = $this->getContainer()->getByClass(Acl::class);
        $this->assertFalse(
            $scopedAcl->checkScope(Integration::ENTITY_TYPE, Table::ACTION_CREATE),
            'B1d-F3: Scoped admin without Admin scope must NOT have Integration create access.'
        );
        $this->assertFalse(
            $scopedAcl->checkScope(Integration::ENTITY_TYPE, Table::ACTION_EDIT),
            'B1d-F3: Scoped admin without Admin scope must NOT have Integration edit access.'
        );

        $importBlocked = false;
        try {
            $this->getInjectableFactory()
                ->create(ImportService::class)
                ->import(
                    Integration::ENTITY_TYPE,
                    ['id', 'enabled'],
                    'nonexistent-attachment',
                    ImportParams::create()
                );
        } catch (Forbidden) {
            $importBlocked = true;
        }
        $this->assertTrue(
            $importBlocked,
            'B1d-F3: Scoped admin with ["Import"] scope must be blocked from importing Integration.'
        );
    }

    public function testB1fHtmlizerSecretExfiltrationDataPrivacyEraseAndUnknownIntegrationBlocked(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser([
            'userName' => 'ea_b1f_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                'ExternalAccount' => true,
                'EmailTemplate' => ['create' => Table::LEVEL_YES, 'read' => Table::LEVEL_ALL, 'edit' => Table::LEVEL_ALL],
            ],
            'dataPrivacyPermission' => Table::LEVEL_YES,
        ]);

        $admin = $this->createUser([
            'userName' => 'ea_b1f_admin',
            'type' => User::TYPE_ADMIN,
        ], []);

        $eaId = 'Google__' . $user->getId();
        $ea = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($eaId);
        $ea->set([
            'enabled' => true,
            'isLocked' => true,
            'data' => (object) [
                'accessToken' => 'b1f-secret-oauth-access-token',
                'refreshToken' => 'b1f-secret-oauth-refresh-token',
            ],
        ]);
        $em->saveEntity($ea);

        $recaptcha = $em->getRDBRepositoryByClass(Integration::class)->getById('GoogleReCaptcha');
        $recaptcha->set([
            'id' => 'GoogleReCaptcha',
            'enabled' => true,
            'secretKey' => 'b1f-recaptcha-secret-key-xyz',
        ]);
        $em->saveEntity($recaptcha);

        $tpl = $em->createEntity(\Espo\Entities\EmailTemplate::ENTITY_TYPE, [
            'name' => 'B1f Secret Probe Template',
            'subject' => '{{accessToken}}|{{refreshToken}}|{{secretKey}}',
            'body' => 'A={{accessToken}} R={{refreshToken}} S={{secretKey}}',
            'isHtml' => false,
        ]);

        // 1. QA #1: EmailTemplate / Htmlizer MUST NOT exfiltrate ExternalAccount OAuth2 tokens or Integration password secrets.
        $this->authenticate('ea_b1f_user', password: '1');
        $processor = $this->getInjectableFactory()->create(\Espo\Tools\EmailTemplate\Processor::class);
        $renderedEa = $processor->process(
            $tpl,
            \Espo\Tools\EmailTemplate\Params::create()->withApplyAcl(true),
            \Espo\Tools\EmailTemplate\Data::create()
                ->withParentType(ExternalAccount::ENTITY_TYPE)
                ->withParentId($eaId)
        );
        $this->assertStringNotContainsString(
            'b1f-secret-oauth-access-token',
            $renderedEa->getSubject() . ' ' . $renderedEa->getBody(),
            'B1f/QA#1: EmailTemplate/Htmlizer must NOT leak ExternalAccount accessToken.'
        );
        $this->assertStringNotContainsString(
            'b1f-secret-oauth-refresh-token',
            $renderedEa->getSubject() . ' ' . $renderedEa->getBody(),
            'B1f/QA#1: EmailTemplate/Htmlizer must NOT leak ExternalAccount refreshToken.'
        );

        $this->authenticate('ea_b1f_admin', password: '1');
        $adminProcessor = $this->getInjectableFactory()->create(\Espo\Tools\EmailTemplate\Processor::class);
        $renderedInt = $adminProcessor->process(
            $tpl,
            \Espo\Tools\EmailTemplate\Params::create()->withApplyAcl(true),
            \Espo\Tools\EmailTemplate\Data::create()
                ->withParentType(Integration::ENTITY_TYPE)
                ->withParentId('GoogleReCaptcha')
        );
        $this->assertStringNotContainsString(
            'b1f-recaptcha-secret-key-xyz',
            $renderedInt->getSubject() . ' ' . $renderedInt->getBody(),
            'B1f/QA#1: EmailTemplate/Htmlizer must NOT leak Integration password secretKey.'
        );

        // 2. QA #3: DataPrivacy\Erasor MUST NOT clear ExternalAccount.isLocked or mutate Integration/ExternalAccount.
        $this->authenticate('ea_b1f_user', password: '1');
        $erasor = $this->getInjectableFactory()->create(\Espo\Tools\DataPrivacy\Erasor::class);
        $eraseBlocked = false;
        try {
            $erasor->erase(ExternalAccount::ENTITY_TYPE, $eaId, ['isLocked']);
        } catch (Forbidden) {
            $eraseBlocked = true;
        }
        $this->assertTrue(
            $eraseBlocked,
            'B1f/QA#3: DataPrivacy\\Erasor must throw Forbidden on ExternalAccount.'
        );
        $reloadedEa = $this->getEntityManager()->getRDBRepositoryByClass(ExternalAccount::class)->getById($eaId);
        $this->assertTrue((bool) $reloadedEa->get('isLocked'));

        // 3. QA #6: PUT /ExternalAccount/NonExistentFake__<ownId> must be rejected (no dirty row inserted).
        $unknownEaId = 'NonExistentFake__' . $user->getId();
        $unknownBlocked = false;
        try {
            $this->getInjectableFactory()
                ->create(ExternalAccountService::class)
                ->update($unknownEaId, (object) ['enabled' => true]);
        } catch (NotFound | Forbidden) {
            $unknownBlocked = true;
        }
        $this->assertTrue(
            $unknownBlocked,
            'B1f/QA#6: Unknown non-metadata integration in ExternalAccount::update() must be rejected.'
        );
        $this->assertSame(
            0,
            $this->getEntityManager()
                ->getRDBRepositoryByClass(ExternalAccount::class)
                ->where(['id' => $unknownEaId])
                ->count()
        );

        // 4. B1f R2 Blocker #1: Failed first-time OAuthService::authorizationCode() MUST hard-delete the
        //    temporary row (NOT soft-delete with deleted=1) so subsequent update()/connect() does not hit
        //    SQLSTATE[23000] 1062 Duplicate entry permanent lockout.
        $this->authenticate(null);
        $metadata = $this->getMetadata();
        $metadata->set('integrations', 'Google', [
            'allowUserAccounts' => true,
            'authMethod' => 'OAuth2',
            'clientClassName' => \Espo\Core\ExternalAccount\Clients\Google::class,
        ]);
        $metadata->save();

        $em = $this->getEntityManager();
        $googleInt = $em->getRDBRepositoryByClass(Integration::class)->getById('Google');
        $googleInt->set(['id' => 'Google', 'enabled' => true]);
        $em->saveEntity($googleInt);

        $freshUser = $this->createUser([
            'userName' => 'ea_b1f_fresh_oauth',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => ['ExternalAccount' => true],
        ]);
        $freshEaId = 'Google__' . $freshUser->getId();

        $mockClientMgr = $this->createMock(\Espo\Core\ExternalAccount\ClientManager::class);
        $mockClientMgr->method('create')->willReturn(null);
        $oauthService = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\ExternalAccount\OAuthService::class,
            \Espo\Core\Binding\BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\ExternalAccount\ClientManager::class, $mockClientMgr)
                ->build()
        );

        $oauthFailed = false;
        try {
            $oauthService->authorizationCode('Google', $freshUser->getId(), 'bad-code');
        } catch (\RuntimeException) {
            $oauthFailed = true;
        }
        $this->assertTrue($oauthFailed);

        // Zero rows (including soft-deleted rows!) must remain in external_account.
        $remainingRows = $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->select()
                ->from(ExternalAccount::ENTITY_TYPE)
                ->select(['id'])
                ->where(['id' => $freshEaId])
                ->withDeleted()
                ->build()
        )->fetchAll();
        $this->assertSame(
            0,
            count($remainingRows),
            'B1f-R2: Failed first-time authorizationCode() must hard-delete temporary row (not leave deleted=1 PK blocker).'
        );

        // Subsequent normal Service::update() MUST succeed cleanly without 1062 Duplicate entry.
        $this->authenticate('ea_b1f_fresh_oauth', password: '1');
        $retryMap = $this->getInjectableFactory()
            ->create(ExternalAccountService::class)
            ->update($freshEaId, (object) ['enabled' => true]);
        $this->assertSame($freshEaId, $retryMap->id ?? null);
        $this->assertTrue((bool) ($retryMap->enabled ?? false));
    }

    public function testB1hControlRefreshTokenAttemptsRespectsDisabledStateAndFreshTokens(): void
    {
        $em = $this->getEntityManager();

        $metadata = $this->getMetadata();
        $metadata->set('integrations', 'Google', [
            'allowUserAccounts' => true,
            'authMethod' => 'OAuth2',
            'clientClassName' => \Espo\Core\ExternalAccount\Clients\Google::class,
        ]);
        $metadata->save();

        $googleInt = $em->getRDBRepositoryByClass(Integration::class)->getById('Google');
        $googleInt->set([
            'id' => 'Google',
            'enabled' => true,
            'clientId' => 'b1h-client-id',
            'clientSecret' => 'b1h-client-secret',
        ]);
        $em->saveEntity($googleInt);

        $user = $this->createUser([
            'userName' => 'ea_b1h_refresh_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => ['ExternalAccount' => true],
        ]);
        $eaId = 'Google__' . $user->getId();

        $ea = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($eaId);
        $ea->set([
            'enabled' => true,
            'data' => (object) [
                'accessToken' => 'old-access-token',
                'refreshToken' => 'old-refresh-token',
                'tokenType' => 'Bearer',
                'expiresAt' => gmdate('Y-m-d H:i:s', time() - 86400 * 5),
                'refreshTokenAttempts' => 25,
            ],
        ]);
        $em->saveEntity($ea);

        $clientManager = $this->getInjectableFactory()->create(\Espo\Core\ExternalAccount\ClientManager::class);
        $client = $clientManager->create('Google', $user->getId());
        $this->assertNotNull($client);

        // 1. Simulate concurrent OAuth reconnect writing brand-new tokens & clearing refreshTokenAttempts in DB
        //    while $client still holds the stale old-access-token / old-refresh-token.
        $reconnected = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($eaId);
        $reconnected->set([
            'enabled' => true,
            'data' => (object) [
                'accessToken' => 'fresh-access-token',
                'refreshToken' => 'fresh-refresh-token',
                'tokenType' => 'Bearer',
                'expiresAt' => gmdate('Y-m-d H:i:s', time() + 3600),
                'refreshTokenAttempts' => null,
            ],
        ]);
        $em->saveEntity($reconnected);

        $clientManager->controlRefreshTokenAttempts($client);

        $afterReconnectCheck = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($eaId);
        $this->assertTrue($afterReconnectCheck->isEnabled(), 'B1h-F4: Stale client must not disable freshly reconnected ExternalAccount.');
        $this->assertSame('fresh-access-token', $afterReconnectCheck->getAccessToken());
        $this->assertSame(
            0,
            $afterReconnectCheck->getRefreshTokenAttempts(),
            'B1h-F4: Stale client failing on old refreshToken must not increment refreshTokenAttempts on brand-new token.'
        );

        // 2. Already-disabled account must NOT have data mutated or receive spurious disable Notification.
        $disabledEa = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($eaId);
        $disabledEa->setIsEnabled(false);
        $disabledEa->unsetData();
        $em->saveEntity($disabledEa);

        $notifCountBefore = $em->getRDBRepository(\Espo\Entities\Notification::ENTITY_TYPE)
            ->where(['userId' => $user->getId()])
            ->count();

        $clientManager->controlRefreshTokenAttempts($client);

        $notifCountAfter = $em->getRDBRepository(\Espo\Entities\Notification::ENTITY_TYPE)
            ->where(['userId' => $user->getId()])
            ->count();
        $this->assertSame(
            $notifCountBefore,
            $notifCountAfter,
            'B1h-F4: Disabled ExternalAccount must not emit spurious disable notifications.'
        );
        $afterDisabledCheck = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($eaId);
        $this->assertSame(
            0,
            $afterDisabledCheck->getRefreshTokenAttempts(),
            'B1h-F4: Disabled ExternalAccount must not have refreshTokenAttempts written into data.'
        );

        // 3. Positive control: an enabled account still on the same expired token past limit IS disabled.
        $expiredAgain = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($eaId);
        $expiredAgain->set([
            'enabled' => true,
            'data' => (object) [
                'accessToken' => 'old-access-token',
                'refreshToken' => 'old-refresh-token',
                'tokenType' => 'Bearer',
                'expiresAt' => gmdate('Y-m-d H:i:s', time() - 86400 * 5),
                'refreshTokenAttempts' => 25,
            ],
        ]);
        $em->saveEntity($expiredAgain);

        $clientManager->controlRefreshTokenAttempts($client);
        $afterDisable = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($eaId);
        $this->assertFalse($afterDisable->isEnabled(), 'B1h-F4 positive control: enabled expired token past limit must be disabled.');
        $this->assertNull($afterDisable->getAccessToken());
    }

    public function testB1iOAuthServiceRecoversSoftDeletedRowWithoutIntermediateCommit(): void
    {
        $em = $this->getEntityManager();

        $metadata = $this->getMetadata();
        $metadata->set('integrations', 'Google', [
            'allowUserAccounts' => true,
            'authMethod' => 'OAuth2',
            'clientClassName' => \Espo\Core\ExternalAccount\Clients\Google::class,
        ]);
        $metadata->save();

        $googleInt = $em->getRDBRepositoryByClass(Integration::class)->getById('Google');
        $googleInt->set([
            'id' => 'Google',
            'enabled' => true,
            'clientId' => 'b1i-oauth-cid',
            'clientSecret' => 'b1i-oauth-csec',
        ]);
        $em->saveEntity($googleInt);

        $user = $this->createUser([
            'userName' => 'ea_b1i_softdel_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => ['ExternalAccount' => true],
        ]);
        $eaId = 'Google__' . $user->getId();

        // Pre-seed a soft-deleted row (deleted = 1) in external_account (legacy soft-delete state).
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->insert()
                ->into(ExternalAccount::ENTITY_TYPE)
                ->columns(['id', 'enabled', 'deleted'])
                ->values(['id' => $eaId, 'enabled' => false, 'deleted' => true])
                ->build()
        );

        $findWithDeleted = static function (string $id) use ($em): ?ExternalAccount {
            $query = $em->getQueryBuilder()
                ->select()
                ->from(ExternalAccount::ENTITY_TYPE)
                ->where(['id' => $id])
                ->withDeleted()
                ->build();

            return $em->getRDBRepositoryByClass(ExternalAccount::class)
                ->clone($query)
                ->findOne();
        };

        $seenEnabledInsideRollbackTx = false;
        $seenStillSoftDeletedDuringHttp = false;

        // 1. Failing HTTP exchange on a soft-deleted row must NOT commit any intermediate row
        //    and must leave the row deleted=1, enabled=0.
        $failingClient = $this->createMock(\Espo\Core\ExternalAccount\Clients\OAuth2Abstract::class);
        $failingClient->expects($this->once())
            ->method('getAccessTokenFromAuthorizationCode')
            ->with('bad-b1i-code')
            ->willReturnCallback(function () use ($findWithDeleted, $eaId, &$seenStillSoftDeletedDuringHttp): array {
                $row = $findWithDeleted($eaId);
                $seenStillSoftDeletedDuringHttp = $row !== null
                    && (bool) $row->get('deleted')
                    && !$row->isEnabled();

                return [];
            });

        $failingClientMgr = $this->createMock(\Espo\Core\ExternalAccount\ClientManager::class);
        $failingClientMgr->method('create')
            ->willReturnCallback(function () use ($em, $eaId, $failingClient, &$seenEnabledInsideRollbackTx) {
                $row = $em->getRDBRepositoryByClass(ExternalAccount::class)
                    ->where(['id' => $eaId])
                    ->findOne();
                $seenEnabledInsideRollbackTx = $row !== null && $row->isEnabled();

                return $failingClient;
            });

        $failingOAuthService = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\ExternalAccount\OAuthService::class,
            \Espo\Core\Binding\BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\ExternalAccount\ClientManager::class, $failingClientMgr)
                ->build()
        );

        $failedAsExpected = false;
        try {
            $failingOAuthService->authorizationCode('Google', $user->getId(), 'bad-b1i-code');
        } catch (\Espo\Core\Exceptions\Error) {
            $failedAsExpected = true;
        }

        $this->assertTrue($failedAsExpected);
        $this->assertTrue(
            $seenEnabledInsideRollbackTx,
            'B1i/QA-HIGH-3: ClientManager::create() must see enabled row inside rollback-sentinel TX.'
        );
        $this->assertTrue(
            $seenStillSoftDeletedDuringHttp,
            'B1i/QA-HIGH-3: No intermediate DB commit may occur before HTTP token exchange.'
        );

        $afterFailedRow = $findWithDeleted($eaId);
        $this->assertNotNull($afterFailedRow);
        $this->assertTrue((bool) $afterFailedRow->get('deleted'));
        $this->assertFalse($afterFailedRow->isEnabled());

        // 2. Failing HTTP exchange on a brand-new user with NO row must leave zero committed rows.
        $freshUser = $this->createUser([
            'userName' => 'ea_b1i_fresh_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => ['ExternalAccount' => true],
        ]);
        $freshEaId = 'Google__' . $freshUser->getId();

        $freshFailingClient = $this->createMock(\Espo\Core\ExternalAccount\Clients\OAuth2Abstract::class);
        $freshFailingClient->expects($this->once())
            ->method('getAccessTokenFromAuthorizationCode')
            ->willReturn([]);
        $freshClientMgr = $this->createMock(\Espo\Core\ExternalAccount\ClientManager::class);
        $freshClientMgr->method('create')->willReturn($freshFailingClient);

        $freshOAuthService = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\ExternalAccount\OAuthService::class,
            \Espo\Core\Binding\BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\ExternalAccount\ClientManager::class, $freshClientMgr)
                ->build()
        );

        $freshFailed = false;
        try {
            $freshOAuthService->authorizationCode('Google', $freshUser->getId(), 'bad-fresh-code');
        } catch (\Espo\Core\Exceptions\Error) {
            $freshFailed = true;
        }
        $this->assertTrue($freshFailed);
        $this->assertNull(
            $findWithDeleted($freshEaId),
            'B1i/QA-HIGH-3: Failed OAuth token exchange must leave zero orphan ExternalAccount rows.'
        );

        // 3. Successful HTTP exchange restores the soft-deleted row atomically without 1062.
        $seenStillDeletedOnSuccessHttp = false;
        $mockClient = $this->createMock(\Espo\Core\ExternalAccount\Clients\OAuth2Abstract::class);
        $mockClient->expects($this->once())
            ->method('getAccessTokenFromAuthorizationCode')
            ->with('valid-b1i-code')
            ->willReturnCallback(function () use ($findWithDeleted, $eaId, &$seenStillDeletedOnSuccessHttp): array {
                $row = $findWithDeleted($eaId);
                $seenStillDeletedOnSuccessHttp = $row !== null && (bool) $row->get('deleted');

                return [
                    'accessToken' => 'b1i-restored-access',
                    'refreshToken' => 'b1i-restored-refresh',
                    'tokenType' => 'Bearer',
                ];
            });

        $mockClientMgr = $this->createMock(\Espo\Core\ExternalAccount\ClientManager::class);
        $mockClientMgr->method('create')->willReturn($mockClient);

        $oauthService = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\ExternalAccount\OAuthService::class,
            \Espo\Core\Binding\BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\ExternalAccount\ClientManager::class, $mockClientMgr)
                ->build()
        );

        $recovered = false;
        try {
            $oauthService->authorizationCode('Google', $user->getId(), 'valid-b1i-code');
            $recovered = true;
        } catch (\PDOException) {
            $recovered = false;
        }

        $this->assertTrue(
            $recovered,
            'B1i/QA-MEDIUM-4: OAuthService::authorizationCode() must recover a pre-existing deleted=1 row without hitting 1062 Duplicate entry.'
        );
        $this->assertTrue(
            $seenStillDeletedOnSuccessHttp,
            'B1i/QA-HIGH-3: Soft-deleted row must remain deleted=1 until post-HTTP commit.'
        );

        $reloaded = $em->getRDBRepositoryByClass(ExternalAccount::class)
            ->where(['id' => $eaId])
            ->findOne();
        $this->assertNotNull($reloaded);
        $this->assertTrue($reloaded->isEnabled());
        $this->assertSame('b1i-restored-access', $reloaded->getAccessToken());
    }

    public function testB1jExternalAccountAndIntegrationServiceUpdateRecoverSoftDeletedRows(): void
    {
        $em = $this->getEntityManager();

        $metadata = $this->getMetadata();
        $metadata->set('integrations', 'Google', [
            'allowUserAccounts' => true,
            'authMethod' => 'OAuth2',
            'clientClassName' => \Espo\Core\ExternalAccount\Clients\Google::class,
        ]);
        $metadata->save();

        // 1. Soft-deleted Integration ('Google', deleted=1) must be restored cleanly by Services\Integration::update() without 1062.
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()->delete()->from(Integration::ENTITY_TYPE)->where(['id' => 'Google'])->build()
        );
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->insert()
                ->into(Integration::ENTITY_TYPE)
                ->columns(['id', 'enabled', 'data', 'deleted'])
                ->values([
                    'id' => 'Google',
                    'enabled' => false,
                    'data' => json_encode(['clientSecret' => 'stale-deleted-int-secret', 'extraKey' => 'leak']),
                    'deleted' => true,
                ])
                ->build()
        );

        $admin = $this->createUser([
            'userName' => 'b1j_int_restore_admin',
            'type' => User::TYPE_ADMIN,
        ]);
        $admin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);
        $adminBinding = \Espo\Core\Binding\BindingContainerBuilder::create()
            ->bindInstance(User::class, $admin)
            ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($admin))
            ->build();

        $integrationService = $this->getInjectableFactory()->createWithBinding(
            \Espo\Services\Integration::class,
            $adminBinding
        );

        $intRecovered = false;
        try {
            $integrationService->update('Google', (object) [
                'enabled' => true,
                'clientId' => 'b1j-restored-google-cid',
            ]);
            $intRecovered = true;
        } catch (\PDOException) {
            $intRecovered = false;
        }
        $this->assertTrue(
            $intRecovered,
            'B1j/AF-08: Services\\Integration::update() must restore soft-deleted Integration row without 1062.'
        );
        $reloadedInt = $em->getRDBRepositoryByClass(Integration::class)->where(['id' => 'Google'])->findOne();
        $this->assertNotNull($reloadedInt);
        $this->assertTrue((bool) $reloadedInt->get('enabled'));
        $this->assertSame('b1j-restored-google-cid', $reloadedInt->get('clientId'));
        $this->assertNull(
            $reloadedInt->get('clientSecret'),
            'B1m-2a/MED-6: Soft-delete recovery of Integration must clear stale deleted secrets.'
        );
        $this->assertNull($reloadedInt->get('extraKey'));

        // 2. Soft-deleted ExternalAccount (deleted=1) with non-empty stale data must be restored cleanly without 1062.
        $user = $this->createUser([
            'userName' => 'b1j_ea_restore_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => ['ExternalAccount' => true],
        ]);
        $user = $em->getEntityById(User::ENTITY_TYPE, $user->getId());
        $eaId = 'Google__' . $user->getId();

        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->insert()
                ->into(ExternalAccount::ENTITY_TYPE)
                ->columns(['id', 'enabled', 'data', 'deleted'])
                ->values([
                    'id' => $eaId,
                    'enabled' => false,
                    'data' => json_encode(['accessToken' => 'stale-deleted-ea-token']),
                    'deleted' => true,
                ])
                ->build()
        );

        $userBinding = \Espo\Core\Binding\BindingContainerBuilder::create()
            ->bindInstance(User::class, $user)
            ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($user))
            ->build();
        $eaService = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\ExternalAccount\Service::class,
            $userBinding
        );

        $eaRecovered = false;
        try {
            $eaService->update($eaId, (object) ['enabled' => true]);
            $eaRecovered = true;
        } catch (\PDOException) {
            $eaRecovered = false;
        }
        $this->assertTrue(
            $eaRecovered,
            'B1j/AF-08: Tools\\ExternalAccount\\Service::update() must restore soft-deleted ExternalAccount row without 1062.'
        );
        $reloadedEa = $em->getRDBRepositoryByClass(ExternalAccount::class)->where(['id' => $eaId])->findOne();
        $this->assertNotNull($reloadedEa);
        $this->assertTrue($reloadedEa->isEnabled());
        $this->assertNull(
            $reloadedEa->getAccessToken(),
            'B1m-2a/MED-6: Soft-delete recovery of ExternalAccount must clear stale deleted tokens.'
        );
    }

    public function testB1kOAuthReconnectAndDisableClearStaleIsLockedFlag(): void
    {
        $em = $this->getEntityManager();

        $metadata = $this->getMetadata();
        $metadata->set('integrations', 'Google', [
            'allowUserAccounts' => true,
            'authMethod' => 'OAuth2',
            'clientClassName' => \Espo\Core\ExternalAccount\Clients\Google::class,
        ]);
        $metadata->save();

        $googleInt = $em->getRDBRepositoryByClass(Integration::class)->getById('Google');
        $googleInt->set([
            'id' => 'Google',
            'enabled' => true,
            'clientId' => 'b1k-cid',
            'clientSecret' => 'b1k-csec',
        ]);
        $em->saveEntity($googleInt);

        $user = $this->createUser([
            'userName' => 'b1k_locked_ea_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => ['ExternalAccount' => true],
        ]);
        $user = $em->getEntityById(User::ENTITY_TYPE, $user->getId());
        $eaId = 'Google__' . $user->getId();

        // Seed an active (deleted=0) row stuck with isLocked=1 from a crashed refresh worker.
        $ea = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($eaId);
        $ea->set([
            'enabled' => true,
            'isLocked' => true,
            'accessToken' => 'stale-token',
        ]);
        $em->saveEntity($ea);

        // 1. OAuthService::authorizationCode() reconnect must reset isLocked=false.
        $mockClient = $this->createMock(\Espo\Core\ExternalAccount\Clients\OAuth2Abstract::class);
        $mockClient->expects($this->once())
            ->method('getAccessTokenFromAuthorizationCode')
            ->willReturn([
                'accessToken' => 'b1k-new-token',
                'refreshToken' => 'b1k-new-refresh',
                'tokenType' => 'Bearer',
            ]);
        $mockClientMgr = $this->createMock(\Espo\Core\ExternalAccount\ClientManager::class);
        $mockClientMgr->method('create')->willReturn($mockClient);

        $oauthService = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\ExternalAccount\OAuthService::class,
            \Espo\Core\Binding\BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\ExternalAccount\ClientManager::class, $mockClientMgr)
                ->build()
        );
        $oauthService->authorizationCode('Google', $user->getId(), 'b1k-code');

        $afterReconnect = $em->getRDBRepositoryByClass(ExternalAccount::class)->where(['id' => $eaId])->findOne();
        $this->assertNotNull($afterReconnect);
        $this->assertFalse(
            $afterReconnect->isLocked(),
            'B1k/QA-LOW-6: OAuthService::authorizationCode() must clear stale isLocked=true on reconnect.'
        );
        $this->assertSame('b1k-new-token', $afterReconnect->getAccessToken());

        // 2. Disabling via ExternalAccount\Service::update(enabled=false) must also clear isLocked=false.
        $afterReconnect->setIsLocked(true);
        $em->saveEntity($afterReconnect);

        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);
        $userBinding = \Espo\Core\Binding\BindingContainerBuilder::create()
            ->bindInstance(User::class, $user)
            ->bindInstance(\Espo\Core\Acl::class, $aclManager->createUserAcl($user))
            ->build();
        $eaService = $this->getInjectableFactory()->createWithBinding(
            \Espo\Tools\ExternalAccount\Service::class,
            $userBinding
        );
        $eaService->update($eaId, (object) ['enabled' => false]);

        $afterDisable = $em->getRDBRepositoryByClass(ExternalAccount::class)->where(['id' => $eaId])->findOne();
        $this->assertNotNull($afterDisable);
        $this->assertFalse(
            $afterDisable->isLocked(),
            'B1k/QA-LOW-6: ExternalAccount\\Service::update(enabled=false) must clear isLocked=true.'
        );
        $this->assertNull($afterDisable->getAccessToken());
    }

    #[\integration\Core\NoTransaction]
    public function testB1lIntegrationUpdatePreservesConcurrentIntegrationConfigAcrossStaleConfigSnapshots(): void
    {
        $em = $this->getEntityManager();
        $metadata = $this->getMetadata();
        $metadata->set('integrations', 'Google', [
            'allowUserAccounts' => true,
            'authMethod' => 'OAuth2',
            'clientClassName' => \Espo\Core\ExternalAccount\Clients\Google::class,
        ]);
        $metadata->set('integrations', 'Outlook', [
            'allowUserAccounts' => true,
            'authMethod' => 'OAuth2',
            'clientClassName' => \Espo\Core\ExternalAccount\Clients\Google::class,
        ]);
        $metadata->save();

        $admin = $this->createUser([
            'userName' => 'b1l_int_sync_admin',
            'type' => User::TYPE_ADMIN,
        ]);
        $admin = $em->getEntityById(User::ENTITY_TYPE, $admin->getId());
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);
        $adminAcl = $aclManager->createUserAcl($admin);

        // Two independent Config instances snapshotted BEFORE either write (simulating concurrent workers).
        $fileManager = $this->getContainer()->getByClass(\Espo\Core\Utils\File\Manager::class);
        $configA = new \Espo\Core\Utils\Config(
            new \Espo\Core\Utils\Config\ConfigFileManager($fileManager)
        );
        $configB = new \Espo\Core\Utils\Config(
            new \Espo\Core\Utils\Config\ConfigFileManager($fileManager)
        );
        // Prime both snapshots before writes.
        $configA->get('integrations');
        $configB->get('integrations');

        $writerA = $this->getInjectableFactory()->createWithBinding(
            \Espo\Core\Utils\Config\ConfigWriter::class,
            \Espo\Core\Binding\BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\Utils\Config::class, $configA)
                ->build()
        );
        $writerB = $this->getInjectableFactory()->createWithBinding(
            \Espo\Core\Utils\Config\ConfigWriter::class,
            \Espo\Core\Binding\BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\Utils\Config::class, $configB)
                ->build()
        );

        $serviceA = new \Espo\Services\Integration($em, $admin, $configA, $writerA, $metadata, $adminAcl);
        $serviceB = new \Espo\Services\Integration($em, $admin, $configB, $writerB, $metadata, $adminAcl);

        // Mode A: Worker A enables Google; Worker B (with stale snapshot) enables Outlook.
        $serviceA->update('Google', (object) ['enabled' => true]);
        $serviceB->update('Outlook', (object) ['enabled' => true]);

        $freshConfig = new \Espo\Core\Utils\Config(
            new \Espo\Core\Utils\Config\ConfigFileManager($fileManager)
        );
        $integrations = $freshConfig->get('integrations');
        $this->assertIsObject($integrations);
        $this->assertTrue(
            (bool) ($integrations->Google ?? false),
            'B1l/DEFECT-3: Concurrent Integration::update(Outlook) from stale Config must NOT wipe Google=true from config.php.'
        );
        $this->assertTrue(
            (bool) ($integrations->Outlook ?? false),
            'B1l/DEFECT-3: Outlook=true must be present in config.php.'
        );

        // Mode B: Worker A disables Google; Worker B (stale snapshot) updates Outlook -> config.php must converge to DB (Google=false).
        $serviceA->update('Google', (object) ['enabled' => false]);
        $serviceB->update('Outlook', (object) ['enabled' => true]);

        $freshConfig2 = new \Espo\Core\Utils\Config(
            new \Espo\Core\Utils\Config\ConfigFileManager($fileManager)
        );
        $integrations2 = $freshConfig2->get('integrations');
        $this->assertFalse(
            (bool) ($integrations2->Google ?? true),
            'B1l/DEFECT-3: config.php must converge to authoritative DB state (Google=false) across stale snapshots.'
        );
        $this->assertTrue((bool) ($integrations2->Outlook ?? false));

        // B1m-2a/MED-6: Outer-transaction commit must NOT write config.php mid-transaction and MUST write after commit.
        $tm = $em->getTransactionManager();
        $tm->start();
        $serviceA->update('Google', (object) ['enabled' => true]);

        $midTxConfig = new \Espo\Core\Utils\Config(
            new \Espo\Core\Utils\Config\ConfigFileManager($fileManager)
        );
        $midTxIntegrations = $midTxConfig->get('integrations');
        $this->assertFalse(
            (bool) ($midTxIntegrations->Google ?? true),
            'B1m-2a/MED-6: config.php must NOT be updated before outer transaction commits.'
        );
        $tm->commit();

        $afterCommitConfig = new \Espo\Core\Utils\Config(
            new \Espo\Core\Utils\Config\ConfigFileManager($fileManager)
        );
        $afterCommitIntegrations = $afterCommitConfig->get('integrations');
        $this->assertTrue(
            (bool) ($afterCommitIntegrations->Google ?? false),
            'B1m-2a/MED-6: config.php must reflect Google=true after outer transaction commits.'
        );

        // Reset Google=false before rollback test.
        $serviceA->update('Google', (object) ['enabled' => false]);

        // B1m-2a/MED-6: Outer-transaction rollback must NOT persist uncommitted Google=true into config.php.
        $tm->start();
        $serviceA->update('Google', (object) ['enabled' => true]);
        $tm->rollback();

        $afterRollbackConfig = new \Espo\Core\Utils\Config(
            new \Espo\Core\Utils\Config\ConfigFileManager($fileManager)
        );
        $afterRollbackIntegrations = $afterRollbackConfig->get('integrations');
        $this->assertFalse(
            (bool) ($afterRollbackIntegrations->Google ?? true),
            'B1m-2a/MED-6: Rolled-back outer transaction must NOT pollute config.php with Google=true.'
        );

        // B1m-2a/R1-BLOCKER-4: Enabling Google then soft-deleting Google inside the same outer transaction must
        // reconcile Google=false in config.php on commit (must NOT resurrect Google=true from stale callback arg).
        $tm->start();
        $serviceA->update('Google', (object) ['enabled' => true]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Integration::ENTITY_TYPE)
                ->set(['deleted' => true])
                ->where(['id' => 'Google'])
                ->build()
        );
        $tm->commit();

        $afterDeleteCommitConfig = new \Espo\Core\Utils\Config(
            new \Espo\Core\Utils\Config\ConfigFileManager($fileManager)
        );
        $afterDeleteCommitIntegrations = $afterDeleteCommitConfig->get('integrations');
        $this->assertFalse(
            (bool) ($afterDeleteCommitIntegrations->Google ?? true),
            'B1m-2a/R1-BLOCKER-4: Soft-deleted Google committed in same outer tx must NOT be resurrected to true in config.php.'
        );

        // Restore Google row before Outlook soft-delete test.
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Integration::ENTITY_TYPE)
                ->set(['deleted' => false])
                ->where(['id' => 'Google'])
                ->build()
        );

        // B1m-2a/QA-LOW-6: Soft-deleted canonical integration (Outlook) must reconcile to false in config.php
        // and lockfile must NOT be placed under data/cache/application (clearCache conflict).
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Integration::ENTITY_TYPE)
                ->set(['deleted' => true])
                ->where(['id' => 'Outlook'])
                ->build()
        );
        $serviceA->update('Google', (object) ['enabled' => true]);

        $afterSoftDeleteConfig = new \Espo\Core\Utils\Config(
            new \Espo\Core\Utils\Config\ConfigFileManager($fileManager)
        );
        $afterSoftDeleteIntegrations = $afterSoftDeleteConfig->get('integrations');
        $this->assertTrue((bool) ($afterSoftDeleteIntegrations->Google ?? false));
        $this->assertFalse(
            (bool) ($afterSoftDeleteIntegrations->Outlook ?? true),
            'B1m-2a/QA-LOW-6: Soft-deleted canonical integration Outlook must be reconciled to false in config.php.'
        );
        $cacheLockPath = dirname($configA->getConfigPath()) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'application' . DIRECTORY_SEPARATOR . '.integration-config.lock';
        $this->assertFileDoesNotExist(
            $cacheLockPath,
            'B1m-2a/QA-LOW-6: Integration config lockfile must NOT reside in data/cache/application.'
        );
    }
}
