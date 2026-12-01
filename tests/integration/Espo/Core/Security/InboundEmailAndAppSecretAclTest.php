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

namespace tests\integration\Espo\Core\Security;

use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Formula\Exceptions\NotAllowedUsage;
use Espo\Core\Formula\Manager as FormulaManager;
use Espo\Core\Record\ServiceContainer;
use Espo\Entities\AppSecret;
use Espo\Entities\CurrencyRecord;
use Espo\Entities\CurrencyRecordRate;
use Espo\Entities\InboundEmail;
use Espo\Entities\OAuthProvider;

class InboundEmailAndAppSecretAclTest extends \tests\integration\Core\BaseTestCase
{
    public function testInboundEmailHandlersAndAppSecretDeleteIdAreForbiddenToWrite(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getInjectableFactory()->create(FormulaManager::class);
        $systemRestriction = $this->getInjectableFactory()->create(SystemRestriction::class);
        $serviceContainer = $this->getContainer()->getByClass(ServiceContainer::class);

        $inboundEmail = $em->createEntity(InboundEmail::ENTITY_TYPE, [
            'name' => 'Acl Group Inbox',
            'status' => 'Inactive',
            'host' => 'imap.example.test',
            'port' => 993,
            'username' => 'inbox@example.test',
        ]);

        foreach (['imapHandler', 'smtpHandler'] as $handlerField) {
            $blocked = false;
            try {
                $fm->run("record\\update('InboundEmail', '{$inboundEmail->getId()}', '{$handlerField}', 'Espo\\\\Core\\\\Utils\\\\Log')");
            } catch (NotAllowedUsage) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "QA 03:24 HIGH-3: Formula write on InboundEmail.{$handlerField} must throw NotAllowedUsage."
            );
        }

        // Verify InboundEmail handlers remain empty in DB.
        $reloaded = $em->getEntityById(InboundEmail::ENTITY_TYPE, $inboundEmail->getId());
        $this->assertNotNull($reloaded);
        $this->assertNull($reloaded->get('imapHandler'));
        $this->assertNull($reloaded->get('smtpHandler'));

        // Verify AppSecret, CurrencyRecord, and CurrencyRecordRate deleteId are forbidden to write/read
        // (matching User.deleteId and preventing Formula unique-index shadowing / rate corruption).
        foreach ([AppSecret::ENTITY_TYPE, CurrencyRecord::ENTITY_TYPE, CurrencyRecordRate::ENTITY_TYPE] as $deleteIdScope) {
            $this->assertFalse(
                $systemRestriction->checkAttributeWrite($deleteIdScope, 'deleteId'),
                "AUDIT-F5: {$deleteIdScope}.deleteId must be forbidden to write."
            );
            $this->assertFalse(
                $systemRestriction->checkAttributeRead($deleteIdScope, 'deleteId'),
                "AUDIT-F5: {$deleteIdScope}.deleteId must be forbidden to read."
            );
        }

        // Positive controls (BC): Admin Record\Service create/update/read on AppSecret & OAuthProvider
        // must remain fully functional while stripping forbidden/internal fields on output/input.
        $appSecretService = $serviceContainer->get(AppSecret::ENTITY_TYPE);
        $createdSecret = $appSecretService->create((object) [
            'name' => 'TestAdminSecret',
            'value' => 'top-secret-value-1',
            'description' => 'Initial secret desc',
            'deleteId' => 'forged-by-api',
        ])->getEntity();

        $appSecretId = $createdSecret->getId();
        $rawSecret = $em->getEntityById(AppSecret::ENTITY_TYPE, $appSecretId);
        $this->assertNotNull($rawSecret);
        $this->assertSame('0', (string) $rawSecret->get('deleteId'), 'AUDIT-F5: Record\Service create must strip forged deleteId on AppSecret.');

        $appSecretService->update($appSecretId, (object) [
            'description' => 'Updated secret desc',
        ]);

        $readSecret = $appSecretService->getEntity($appSecretId);
        $this->assertNotNull($readSecret);
        $this->assertSame('Updated secret desc', $readSecret->get('description'));
        $this->assertFalse($readSecret->has('deleteId'), 'AUDIT-F5: AppSecret Record\Service::getEntity() must strip deleteId.');
        $this->assertFalse($readSecret->has('value'), 'AUDIT-F5: AppSecret Record\Service::getEntity() must strip internal value.');

        $oauthProviderService = $serviceContainer->get(OAuthProvider::ENTITY_TYPE);
        $createdOAuth = $oauthProviderService->create((object) [
            'name' => 'TestAdminOAuth',
            'clientId' => 'cid-admin-1',
            'clientSecret' => 'csecret-admin-1',
            'authorizationEndpoint' => 'https://idp.example.test/auth',
            'tokenEndpoint' => 'https://idp.example.test/token',
            'description' => 'Initial oauth desc',
        ])->getEntity();

        $oauthProviderId = $createdOAuth->getId();
        $oauthProviderService->update($oauthProviderId, (object) [
            'description' => 'Updated oauth desc',
        ]);

        $readOAuth = $oauthProviderService->getEntity($oauthProviderId);
        $this->assertNotNull($readOAuth);
        $this->assertSame('Updated oauth desc', $readOAuth->get('description'));
        $this->assertFalse($readOAuth->has('clientSecret'), 'QA 05:15 MEDIUM-4: OAuthProvider Record\Service::getEntity() must strip internal clientSecret.');

        // Create a non-base CurrencyRecord fixture for CurrencyRecordRate tests and read-stripping checks.
        $currencyRecord = $em->createEntity(CurrencyRecord::ENTITY_TYPE, [
            'code' => 'ZZY',
            'status' => 'Active',
        ]);

        // Formula must not be able to create CurrencyRecord or CurrencyRecordRate with a forged deleteId shadow key.
        foreach (
            [
                "record\\create('CurrencyRecord', 'code', 'ZZZ', 'status', 'Active', 'deleteId', 'shadow1')",
                "record\\create('CurrencyRecordRate', 'recordId', '{$currencyRecord->getId()}', 'baseCode', 'USD', 'date', '2026-12-01', 'rate', 1.25, 'deleteId', 'shadow-rate')",
            ] as $currencyScript
        ) {
            $currencyDeleteIdBlocked = false;
            try {
                $fm->run($currencyScript);
            } catch (NotAllowedUsage) {
                $currencyDeleteIdBlocked = true;
            }
            $this->assertTrue(
                $currencyDeleteIdBlocked,
                "AUDIT-F5: Formula forged deleteId must throw NotAllowedUsage: {$currencyScript}"
            );
        }

        $this->assertNull(
            $em->getRDBRepository(CurrencyRecord::ENTITY_TYPE)->where(['code' => 'ZZZ'])->findOne(),
            'AUDIT-F5: Blocked Formula create must not persist CurrencyRecord ZZZ.'
        );
        $this->assertSame(
            0,
            $em->getRDBRepository(CurrencyRecordRate::ENTITY_TYPE)->where(['recordId' => $currencyRecord->getId()])->count(),
            'AUDIT-F5: Blocked Formula create must not persist CurrencyRecordRate with forged deleteId.'
        );

        // Verify Record\Service::getEntity() strips deleteId on CurrencyRecord & CurrencyRecordRate.
        $currencyRate = $em->createEntity(CurrencyRecordRate::ENTITY_TYPE, [
            'recordId' => $currencyRecord->getId(),
            'baseCode' => 'USD',
            'date' => '2026-12-01',
            'rate' => '1.25000000',
        ]);

        $readCurrency = $serviceContainer->get(CurrencyRecord::ENTITY_TYPE)->getEntity($currencyRecord->getId());
        $this->assertNotNull($readCurrency);
        $this->assertFalse($readCurrency->has('deleteId'), 'AUDIT-F5: CurrencyRecord Record\Service::getEntity() must strip deleteId.');

        $readRate = $serviceContainer->get(CurrencyRecordRate::ENTITY_TYPE)->getEntity($currencyRate->getId());
        $this->assertNotNull($readRate);
        $this->assertFalse($readRate->has('deleteId'), 'AUDIT-F5: CurrencyRecordRate Record\Service::getEntity() must strip deleteId.');

        // QA 05:15 MEDIUM-4: AppSecret and OAuthProvider must be systemWriteForbidden (create, update, delete).
        foreach (
            [
                "record\\create('AppSecret', 'name', 'forgedSecret', 'value', 'pwned')",
                "record\\update('AppSecret', '{$appSecretId}', 'description', 'pwned-desc')",
                "record\\delete('AppSecret', '{$appSecretId}')",
                "record\\create('OAuthProvider', 'name', 'forgedOAuth', 'tokenEndpoint', 'https://evil.example.test/token')",
                "record\\update('OAuthProvider', '{$oauthProviderId}', 'tokenEndpoint', 'https://evil.example.test/token')",
                "record\\delete('OAuthProvider', '{$oauthProviderId}')",
            ] as $formulaScript
        ) {
            $blocked = false;
            try {
                $fm->run($formulaScript);
            } catch (NotAllowedUsage) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "QA 05:15 MEDIUM-4: Formula write must be blocked by systemWriteForbidden: {$formulaScript}"
            );
        }

        // Verify zero forged rows created and existing AppSecret / OAuthProvider rows remain completely unchanged in DB.
        $this->assertNull(
            $em->getRDBRepository(AppSecret::ENTITY_TYPE)->where(['name' => 'forgedSecret'])->findOne(),
            'QA 05:15 MEDIUM-4: Blocked Formula create must not persist forgedSecret AppSecret.'
        );
        $this->assertNull(
            $em->getRDBRepository(OAuthProvider::ENTITY_TYPE)->where(['name' => 'forgedOAuth'])->findOne(),
            'QA 05:15 MEDIUM-4: Blocked Formula create must not persist forgedOAuth OAuthProvider.'
        );

        $reloadedSecret = $em->getEntityById(AppSecret::ENTITY_TYPE, $appSecretId);
        $this->assertNotNull($reloadedSecret);
        $this->assertFalse((bool) $reloadedSecret->get('deleted'));
        $this->assertSame('Updated secret desc', $reloadedSecret->get('description'));

        $reloadedOAuth = $em->getEntityById(OAuthProvider::ENTITY_TYPE, $oauthProviderId);
        $this->assertNotNull($reloadedOAuth);
        $this->assertFalse((bool) $reloadedOAuth->get('deleted'));
        $this->assertSame('https://idp.example.test/token', $reloadedOAuth->get('tokenEndpoint'));
        $this->assertSame('Updated oauth desc', $reloadedOAuth->get('description'));

        // Positive control: benign InboundEmail fields remain updatable via Formula.
        $fm->run("record\\update('InboundEmail', '{$inboundEmail->getId()}', 'name', 'Acl Group Inbox Renamed')");
        $reloaded2 = $em->getEntityById(InboundEmail::ENTITY_TYPE, $inboundEmail->getId());
        $this->assertNotNull($reloaded2);
        $this->assertSame('Acl Group Inbox Renamed', $reloaded2->get('name'));
    }
}
