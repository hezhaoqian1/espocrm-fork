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

namespace tests\integration\Espo\Core\Authentication\AuthToken;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Classes\Jobs\AuthTokenControl;
use Espo\Core\Authentication\AuthToken\Data;
use Espo\Core\Authentication\AuthToken\Manager;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Entities\AuthToken;
use tests\integration\Core\BaseTestCase;

class AuthTokenManagerTest extends BaseTestCase
{
    public function testCreateWithSecret()
    {
        $authTokenManager = $this->getContainer()->getByClass(Manager::class);

        $authTokenData = Data::create([
            'passwordVersion' => 1,
            'ipAddress' => 'ip-address',
            'userId' => 'user-id',
            'portalId' => 'portal-id',
            'createSecret' => true,
        ]);

        $authToken = $authTokenManager->create($authTokenData);

        $this->assertEquals($authTokenData->getPasswordVersion(), $authToken->getPasswordVersion());
        $this->assertEquals($authTokenData->getUserId(), $authToken->getUserId());
        $this->assertEquals($authTokenData->getPortalId(), $authToken->getPortalId());

        $this->assertTrue($authToken->isActive());

        $this->assertNotEmpty($authToken->getToken());
        $this->assertNotEmpty($authToken->getSecret());

        $this->assertNotEmpty($authToken->get('lastAccess'));
    }

    public function testCreateWithNoSecretNoPortal()
    {
        $authTokenManager = $this->getContainer()->getByClass(Manager::class);

        $authTokenData = Data::create([
            'passwordVersion' => 1,
            'ipAddress' => 'ip-address',
            'userId' => 'user-id',
            'portalId' => null,
            'createSecret' => false,
        ]);

        $authToken = $authTokenManager->create($authTokenData);

        $this->assertEquals($authTokenData->getPasswordVersion(), $authToken->getPasswordVersion());
        $this->assertEquals($authTokenData->getUserId(), $authToken->getUserId());

        $this->assertEmpty($authToken->getPortalId());

        $this->assertNotEmpty($authToken->getToken());
        $this->assertEmpty($authToken->getSecret());
    }

    public function testRenew()
    {
        $authTokenManager = $this->getContainer()->getByClass(Manager::class);

        $authTokenData = Data::create([
            'passwordVersion' => 1,
            'userId' => 'user-id',
        ]);

        $authToken = $authTokenManager->create($authTokenData);

        $authToken = $authTokenManager->get($authToken->getToken());

        $authTokenManager->renew($authToken);

        $this->assertNotEmpty($authToken->get('lastAccess'));
    }

    public function testInactivate()
    {
        $authTokenManager = $this->getContainer()->getByClass(Manager::class);

        $authTokenData = Data::create([
            'passwordVersion' => 1,
            'userId' => 'user-id',
        ]);

        $authToken = $authTokenManager->create($authTokenData);

        $authToken = $authTokenManager->get($authToken->getToken());

        $authTokenManager->inactivate($authToken);

        $this->assertFalse($authToken->isActive());
    }

    public function testAuthTokenControlJobExpiresByLifetimeOrMaxIdleTime(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        // authTokenLifetime = 4h, authTokenMaxIdleTime = 1h (both configured simultaneously).
        $configWriter->set('authTokenLifetime', 4);
        $configWriter->set('authTokenMaxIdleTime', 1);
        $configWriter->save();

        $this->reCreateApplication(reuse: false);

        $em = $this->getEntityManager();
        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);
        $fmt = DateTimeUtil::SYSTEM_DATE_TIME_FORMAT;

        // 1. Exceeded max lifetime (created 10h ago), but actively used 5 min ago -> MUST expire.
        $lifetimeExpired = $em->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => 'tok-lifetime-expired',
            'hash' => hash('sha256', 'tok-lifetime-expired'),
            'userId' => 'user-id',
            'isActive' => true,
            'createdAt' => $now->modify('-10 hours')->format($fmt),
            'lastAccess' => $now->modify('-5 minutes')->format($fmt),
        ]);

        // 2. Within lifetime (created 2h ago), but idle for 90 min (> 1h maxIdleTime) -> MUST expire.
        $idleExpired = $em->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => 'tok-idle-expired',
            'hash' => hash('sha256', 'tok-idle-expired'),
            'userId' => 'user-id',
            'isActive' => true,
            'createdAt' => $now->modify('-2 hours')->format($fmt),
            'lastAccess' => $now->modify('-90 minutes')->format($fmt),
        ]);

        // 3. Within both lifetime (created 2h ago) and idle limit (accessed 10 min ago) -> MUST stay active.
        $stillValid = $em->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => 'tok-still-valid',
            'hash' => hash('sha256', 'tok-still-valid'),
            'userId' => 'user-id',
            'isActive' => true,
            'createdAt' => $now->modify('-2 hours')->format($fmt),
            'lastAccess' => $now->modify('-10 minutes')->format($fmt),
        ]);

        // Ensure createdAt wasn't overwritten by ORM beforeSave default timestamp.
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()->update()->in(AuthToken::ENTITY_TYPE)
                ->set([
                    'createdAt' => $now->modify('-10 hours')->format($fmt),
                    'lastAccess' => $now->modify('-5 minutes')->format($fmt),
                ])
                ->where(['id' => $lifetimeExpired->getId()])
                ->build()
        );
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()->update()->in(AuthToken::ENTITY_TYPE)
                ->set([
                    'createdAt' => $now->modify('-2 hours')->format($fmt),
                    'lastAccess' => $now->modify('-90 minutes')->format($fmt),
                ])
                ->where(['id' => $idleExpired->getId()])
                ->build()
        );
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()->update()->in(AuthToken::ENTITY_TYPE)
                ->set([
                    'createdAt' => $now->modify('-2 hours')->format($fmt),
                    'lastAccess' => $now->modify('-10 minutes')->format($fmt),
                ])
                ->where(['id' => $stillValid->getId()])
                ->build()
        );

        $job = $this->getInjectableFactory()->create(AuthTokenControl::class);
        $job->run();

        $em->refreshEntity($lifetimeExpired);
        $em->refreshEntity($idleExpired);
        $em->refreshEntity($stillValid);

        $this->assertFalse(
            (bool) $lifetimeExpired->get('isActive'),
            'Token exceeding authTokenLifetime must be deactivated even if recently accessed.'
        );
        $this->assertFalse(
            (bool) $idleExpired->get('isActive'),
            'Token exceeding authTokenMaxIdleTime must be deactivated even if within authTokenLifetime.'
        );
        $this->assertTrue(
            (bool) $stillValid->get('isActive'),
            'Token within both authTokenLifetime and authTokenMaxIdleTime must remain active.'
        );
    }
}
