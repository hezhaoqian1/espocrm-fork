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

namespace tests\unit\Espo\Tools\ExternalAccount;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\Entities\ExternalAccount;
use Espo\Entities\Integration;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\ExternalAccount\OAuthService;
use Espo\Tools\ExternalAccount\Service;
use PHPUnit\Framework\TestCase;
use Throwable;

class ServiceTest extends TestCase
{
    private function createExternalAccountEntity(string $id, array $data = [], bool $enabled = true): ExternalAccount
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => 'varchar'],
                'data' => ['type' => 'jsonObject'],
                'enabled' => ['type' => 'bool'],
                'isLocked' => ['type' => 'bool'],
                'deleted' => ['type' => 'bool'],
            ],
        ];

        $entity = new ExternalAccount(
            ExternalAccount::ENTITY_TYPE,
            $defs,
            $this->createMock(EntityManager::class),
            $this->createMock(ValueAccessorFactory::class)
        );

        $entity->set('id', $id);
        $entity->set('enabled', $enabled);
        $entity->set('data', (object) $data);

        return $entity;
    }

    private function createMockUser(
        string $id,
        bool $isAdmin = false,
        bool $isSuperAdmin = false,
        bool $isSystem = false,
        bool $isPortal = false,
        bool $isApi = false
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isAdmin')->willReturn($isAdmin || $isSuperAdmin);
        $user->method('isEffectiveAdmin')->willReturn($isAdmin || $isSuperAdmin);
        $user->method('isSuperAdmin')->willReturn($isSuperAdmin);
        $user->method('isSystem')->willReturn($isSystem);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isApi')->willReturn($isApi);

        return $user;
    }

    public function testUpdateRejectsBodyIdMismatchBeforeSaving(): void
    {
        $regularUser = $this->createMockUser('user1');
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);

        $ownEntity = $this->createExternalAccountEntity('Google__user1');
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->willReturn($ownEntity);

        $intRepo = $this->createMock(RDBRepository::class);
        $intRepo->method('getById')->willReturn(null);

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->willReturn($regularUser);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $class) => $class === Integration::class ? $intRepo : $repo
        );
        $em->expects($this->never())->method('saveEntity');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (string|array $key): mixed {
            if ($key === 'integrations') {
                return ['Google' => ['allowUserAccounts' => true]];
            }

            if ($key === ['integrations', 'Google', 'allowUserAccounts']) {
                return true;
            }

            return null;
        });

        $service = new Service(
            $metadata,
            $em,
            $acl,
            $regularUser,
            $this->createMock(ApplicationConfig::class),
            $this->createMock(OAuthService::class),
        );

        $blocked = false;

        try {
            $service->update('Google__user1', (object) [
                'id' => 'Google__1',
                'enabled' => false,
            ]);
        } catch (Forbidden) {
            $blocked = true;
        }

        $this->assertTrue($blocked, 'BUG-49: Mismatched body id in ExternalAccount::update() must throw Forbidden.');
    }

    public function testUpdateStripsSecretsFromResponseAndBlocksTokenInjection(): void
    {
        $regularUser = $this->createMockUser('user1');
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (string|array $key): mixed {
            if ($key === 'integrations') {
                return ['Google' => ['allowUserAccounts' => true]];
            }

            if ($key === ['integrations', 'Google', 'externalAccountSecretAttributeList']) {
                return ['customSecret'];
            }

            if ($key === ['integrations', 'Google']) {
                return ['allowUserAccounts' => true];
            }

            if ($key === ['integrations', 'Google', 'allowUserAccounts']) {
                return true;
            }

            return null;
        });

        $ownEntity = $this->createExternalAccountEntity('Google__user1', [
            'accessToken' => 'secret-access-token',
            'refreshToken' => 'secret-refresh-token',
            'customSecret' => 'top-secret-value',
            'email' => 'user1@example.test',
        ]);

        $rdbSelectBuilder = $this->createMock(\Espo\ORM\Repository\RDBSelectBuilder::class);
        $rdbSelectBuilder->method('where')->willReturnSelf();
        $rdbSelectBuilder->method('findOne')->willReturn($ownEntity);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('Google__user1')->willReturn($ownEntity);
        $repo->method('forUpdate')->willReturn($rdbSelectBuilder);
        $repo->method('clone')->willReturn($rdbSelectBuilder);

        $tm = $this->createMock(\Espo\ORM\TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (callable $cb) => $cb());

        $savedAccessToken = null;
        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getQueryBuilder')->willReturn(new \Espo\ORM\QueryBuilder());
        $em->method('getEntityById')->with(User::ENTITY_TYPE, 'user1')->willReturn($regularUser);
        $em->method('getRDBRepositoryByClass')->willReturn($repo);
        $em->expects($this->once())->method('saveEntity')->willReturnCallback(
            static function (ExternalAccount $entity) use (&$savedAccessToken): void {
                $savedAccessToken = $entity->get('accessToken');
            }
        );

        $service = new Service(
            $metadata,
            $em,
            $acl,
            $regularUser,
            $this->createMock(ApplicationConfig::class),
            $this->createMock(OAuthService::class),
        );

        $payload = (object) [
            'enabled' => true,
            'accessToken' => 'injected-token',
            'data' => (object) ['accessToken' => 'injected-via-data'],
        ];

        $result = $service->update('Google__user1', $payload);

        $this->assertSame(
            'secret-access-token',
            $savedAccessToken,
            'BUG-49: ExternalAccount::update() must not allow injecting accessToken or raw data payload.'
        );
        $this->assertFalse(
            property_exists($result, 'accessToken'),
            'BUG-49: ExternalAccount::update() response must strip accessToken.'
        );
        $this->assertFalse(
            property_exists($result, 'refreshToken'),
            'BUG-49: ExternalAccount::update() response must strip refreshToken.'
        );
        $this->assertFalse(
            property_exists($result, 'customSecret'),
            'BUG-49: ExternalAccount::update() response must strip externalAccountSecretAttributeList.'
        );
        $this->assertSame('user1@example.test', $result->email ?? null);
    }

    public function testGetOAuth2InfoUsesStrictIdComparisonAndRejectsRegularAdminOnSuperAdmin(): void
    {
        $numericUser = $this->createMockUser('001');
        $otherUser = $this->createMockUser('1');
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);

        $integrationEntity = $this->createMock(Integration::class);
        $integrationEntity->method('get')->willReturn('client-123');
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->willReturn($integrationEntity);

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(User::ENTITY_TYPE, '1')->willReturn($otherUser);
        $em->method('getRDBRepositoryByClass')->willReturn($repo);

        $oAuth = $this->createMock(OAuthService::class);
        $oAuth->method('ping')->willReturn(true);

        $service = new Service(
            $this->createMock(Metadata::class),
            $em,
            $acl,
            $numericUser,
            $this->createMock(ApplicationConfig::class),
            $oAuth,
        );

        $blocked = false;

        try {
            $service->getActionGetOAuth2Info('Google__1');
        } catch (Forbidden) {
            $blocked = true;
        }

        $this->assertTrue(
            $blocked,
            'BUG-49: getActionGetOAuth2Info() must use strict !== comparison (001 !== 1).'
        );

        // Regular admin must not access super-admin ExternalAccount.
        $regularAdmin = $this->createMockUser('admin2', isAdmin: true, isSuperAdmin: false);
        $superAdmin = $this->createMockUser('1', isAdmin: true, isSuperAdmin: true);
        $adminAcl = $this->createMock(Acl::class);
        $adminAcl->method('checkScope')->willReturn(true);
        $adminAcl->method('checkAdmin')->willReturn(true);

        $adminEm = $this->createMock(EntityManager::class);
        $adminEm->method('getEntityById')->with(User::ENTITY_TYPE, '1')->willReturn($superAdmin);
        $adminEm->method('getRDBRepositoryByClass')->willReturn($repo);

        $adminService = new Service(
            $this->createMock(Metadata::class),
            $adminEm,
            $adminAcl,
            $regularAdmin,
            $this->createMock(ApplicationConfig::class),
            $oAuth,
        );

        $superAdminBlocked = false;

        try {
            $adminService->getActionGetOAuth2Info('Google__1');
        } catch (Forbidden) {
            $superAdminBlocked = true;
        }

        $this->assertTrue(
            $superAdminBlocked,
            'BUG-49: Regular admin must be blocked from accessing super-admin ExternalAccount.'
        );
    }

    public function testMalformedIdThrowsBadRequest(): void
    {
        $regularUser = $this->createMockUser('user1');
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $service = new Service(
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
            $acl,
            $regularUser,
            $this->createMock(ApplicationConfig::class),
            $this->createMock(OAuthService::class),
        );

        $badReq = false;

        try {
            $service->update('malformed-id-without-separator', (object) ['enabled' => false]);
        } catch (BadRequest) {
            $badReq = true;
        } catch (Throwable) {
            $badReq = false;
        }

        $this->assertTrue($badReq, 'BUG-49: Malformed ExternalAccount id must throw BadRequest.');
    }
}
