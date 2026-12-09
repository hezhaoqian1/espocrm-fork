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

namespace tests\unit\Espo\Tools\OAuth;

use Espo\Core\Utils\Crypt;
use Espo\Entities\OAuthProvider;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\OAuth\ConfigDataProvider;
use Espo\Tools\OAuth\GenericProviderFactory;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class GenericProviderFactoryTest extends TestCase
{
    public function testCreateConfiguresHttpTimeoutAndAllowsNullClientSecret(): void
    {
        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('getRedirectUri')->willReturn('https://crm.example.com/oauth-callback.php');

        $crypt = $this->createMock(Crypt::class);
        $crypt->expects($this->never())->method('decrypt');

        $provider = $this->createMock(OAuthProvider::class);
        $provider->method('getClientId')->willReturn('public-pkce-client');
        $provider->method('getClientSecret')->willReturn(null);
        $provider->method('getTokenEndpoint')->willReturn('https://idp.example.com/token');

        $factory = new GenericProviderFactory($configDataProvider, $crypt);
        $genericProvider = $factory->create($provider);

        /** @var mixed $timeout */
        $timeout = $genericProvider->getHttpClient()->getConfig('timeout');
        $this->assertEquals(10, $timeout, 'GenericProvider HTTP client must configure 10s timeout.');
    }

    public function testCreateAllowsEmptyStringClientSecretWithoutDecrypting(): void
    {
        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('getRedirectUri')->willReturn('https://crm.example.com/oauth-callback.php');

        $crypt = $this->createMock(Crypt::class);
        $crypt->expects($this->never())->method('decrypt');

        $provider = $this->createMock(OAuthProvider::class);
        $provider->method('getClientId')->willReturn('public-pkce-client');
        $provider->method('getClientSecret')->willReturn('');
        $provider->method('getTokenEndpoint')->willReturn('https://idp.example.com/token');

        $factory = new GenericProviderFactory($configDataProvider, $crypt);
        $genericProvider = $factory->create($provider);

        /** @var mixed $timeout */
        $timeout = $genericProvider->getHttpClient()->getConfig('timeout');
        $this->assertEquals(10, $timeout);
    }

    public function testCreateDecryptsNonEmptyClientSecret(): void
    {
        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('getRedirectUri')->willReturn('https://crm.example.com/oauth-callback.php');

        $crypt = $this->createMock(Crypt::class);
        $crypt->expects($this->once())->method('decrypt')->with('enc:secret')->willReturn('plain-secret');

        $provider = $this->createMock(OAuthProvider::class);
        $provider->method('getClientId')->willReturn('confidential-client');
        $provider->method('getClientSecret')->willReturn('enc:secret');
        $provider->method('getTokenEndpoint')->willReturn('https://idp.example.com/token');

        $factory = new GenericProviderFactory($configDataProvider, $crypt);
        $genericProvider = $factory->create($provider);

        /** @var mixed $timeout */
        $timeout = $genericProvider->getHttpClient()->getConfig('timeout');
        $this->assertEquals(10, $timeout);
    }

    public function testOAuthProviderEntityHandlesNullableFieldsCleanly(): void
    {
        $defs = [
            'attributes' => [
                'isActive' => ['type' => 'bool'],
                'clientSecret' => ['type' => 'varchar'],
                'authorizationPrompt' => ['type' => 'varchar'],
            ],
        ];

        $provider = new OAuthProvider(
            OAuthProvider::ENTITY_TYPE,
            $defs,
            null,
            $this->createMock(ValueAccessorFactory::class),
        );

        $this->assertFalse($provider->isActive());
        $this->assertNull($provider->getClientSecret());
        $this->assertEquals('none', $provider->getAuthorizationPrompt());

        $provider->set('isActive', true);
        $this->assertTrue($provider->isActive());

        $provider->set('clientSecret', 'enc:abc');
        $this->assertEquals('enc:abc', $provider->getClientSecret());

        $provider->set('clientSecret', '');
        $this->assertNull($provider->getClientSecret(), 'Empty string clientSecret must normalize to null.');

        $provider->set('authorizationPrompt', 'consent');
        $this->assertEquals('consent', $provider->getAuthorizationPrompt());

        $provider->set('authorizationPrompt', '');
        $this->assertEquals('', $provider->getAuthorizationPrompt(), 'Explicit empty authorizationPrompt must not be rewritten to none.');

        // Untyped attribute definition allows non-string value in container to verify runtime guard.
        $corruptProvider = new OAuthProvider(
            OAuthProvider::ENTITY_TYPE,
            ['attributes' => ['clientSecret' => []]],
            null,
            $this->createMock(ValueAccessorFactory::class),
        );
        $corruptProvider->set('clientSecret', ['invalid']);

        $this->expectException(UnexpectedValueException::class);
        $corruptProvider->getClientSecret();
    }
}
