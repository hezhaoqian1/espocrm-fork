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

use Espo\Core\Authentication\Oidc\PkceUtil;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Session\Session;
use Espo\Entities\OAuthAccount;
use Espo\Entities\OAuthProvider;
use Espo\ORM\EntityManager;
use Espo\Tools\OAuth\ConfigDataProvider;
use Espo\Tools\OAuth\ConnectionService;
use Espo\Tools\OAuth\GenericProviderFactory;
use Espo\Tools\OAuth\TokenSetter;
use InvalidArgumentException;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class ConnectionServiceTest extends TestCase
{
    /**
     * @param array<string, mixed> $store
     */
    private function createSessionMock(array &$store): Session
    {
        $session = $this->createMock(Session::class);
        $session->method('get')->willReturnCallback(
            static function (string $name) use (&$store): mixed {
                return $store[$name] ?? null;
            }
        );
        $session->method('set')->willReturnCallback(
            static function (string $name, mixed $value) use (&$store, $session): Session {
                $store[$name] = $value;

                return $session;
            }
        );
        $session->method('clear')->willReturnCallback(
            static function (string $name) use (&$store): void {
                unset($store[$name]);
            }
        );

        return $session;
    }

    private function createProviderMock(
        string $id = 'prov-1',
        bool $active = true,
        bool $pkce = true,
        ?string $scopeSeparator = ' ',
    ): OAuthProvider {
        $provider = $this->createMock(OAuthProvider::class);
        $provider->method('getId')->willReturn($id);
        $provider->method('isActive')->willReturn($active);
        $provider->method('useAuthorizationPkce')->willReturn($pkce);
        $provider->method('getAuthorizationEndpoint')->willReturn('https://idp.example.com/authorize');
        $provider->method('getClientId')->willReturn('client-123');
        $provider->method('getScopes')->willReturn(['read', 'write']);
        $provider->method('getScopeSeparator')->willReturn($scopeSeparator);
        $provider->method('getAuthorizationPrompt')->willReturn('consent');
        $provider->method('getAuthorizationParams')->willReturn(null);

        return $provider;
    }

    private function createAccountMock(string $id, OAuthProvider $provider): OAuthAccount
    {
        $account = $this->createMock(OAuthAccount::class);
        $account->method('getId')->willReturn($id);
        $account->method('getProvider')->willReturn($provider);

        return $account;
    }

    public function testGetAuthorizationDataRejectsInactiveProvider(): void
    {
        $store = [];
        $config = $this->createMock(ConfigDataProvider::class);
        $config->method('getRedirectUri')->willReturn('https://crm.example.com/oauth-callback.php');

        $service = new ConnectionService(
            $this->createMock(EntityManager::class),
            $this->createMock(GenericProviderFactory::class),
            $this->createMock(TokenSetter::class),
            $this->createSessionMock($store),
            $config,
        );

        $account = $this->createAccountMock('acc-1', $this->createProviderMock(active: false));

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Provider is not active.');
        $service->getAuthorizationData($account);
    }

    public function testGetAuthorizationDataReturnsStateAndHandlesEmptyScopeSeparator(): void
    {
        $store = [];
        $config = $this->createMock(ConfigDataProvider::class);
        $config->method('getRedirectUri')->willReturn('https://crm.example.com/oauth-callback.php');

        $service = new ConnectionService(
            $this->createMock(EntityManager::class),
            $this->createMock(GenericProviderFactory::class),
            $this->createMock(TokenSetter::class),
            $this->createSessionMock($store),
            $config,
        );

        $account = $this->createAccountMock('acc-1', $this->createProviderMock(pkce: false, scopeSeparator: ''));
        $data = $service->getAuthorizationData($account);

        $this->assertObjectHasProperty('state', $data);
        $this->assertIsString($data->state);
        $this->assertGreaterThanOrEqual(32, strlen($data->state));
        $this->assertEquals('read write', $data->scope, 'Empty scopeSeparator must fall back to space.');
        $this->assertNull($data->codeChallenge);
    }

    public function testConnectRejectsNullEmptyMismatchedAndReplayedState(): void
    {
        $store = [];
        $config = $this->createMock(ConfigDataProvider::class);
        $config->method('getRedirectUri')->willReturn('https://crm.example.com/oauth-callback.php');

        $genericProvider = $this->createMock(GenericProvider::class);
        $genericProvider->method('setPkceCode')->willReturn($genericProvider);
        $genericProvider->expects($this->once())->method('getAccessToken')->willReturn(new AccessToken([
            'access_token' => 'at-ok',
            'expires_in' => 3600,
        ]));

        $factory = $this->createMock(GenericProviderFactory::class);
        $factory->expects($this->once())->method('create')->willReturn($genericProvider);

        $service = new ConnectionService(
            $this->createMock(EntityManager::class),
            $factory,
            $this->createMock(TokenSetter::class),
            $this->createSessionMock($store),
            $config,
        );

        $account = $this->createAccountMock('acc-1', $this->createProviderMock(pkce: true));

        // 1. Null state fails and consumes stored state
        $authNull = $service->getAuthorizationData($account);

        try {
            $service->connect($account, 'auth-code', null);
            $this->fail('Null state must throw Forbidden.');
        } catch (Forbidden $e) {
            $this->assertEquals('Invalid state.', $e->getMessage());
        }

        // 2. Empty string state fails and consumes stored state
        $service->getAuthorizationData($account);

        try {
            $service->connect($account, 'auth-code', '');
            $this->fail('Empty state must throw Forbidden.');
        } catch (Forbidden $e) {
            $this->assertEquals('Invalid state.', $e->getMessage());
        }

        // 3. Mismatched state fails and consumes stored state (single-use)
        $authData = $service->getAuthorizationData($account);
        $this->assertNotEquals($authNull->state, $authData->state);

        try {
            $service->connect($account, 'auth-code', 'wrong-state');
            $this->fail('Mismatched state must throw Forbidden.');
        } catch (Forbidden $e) {
            $this->assertEquals('Invalid state.', $e->getMessage());
        }

        try {
            $service->connect($account, 'auth-code', $authData->state);
            $this->fail('Consumed state must not be reusable after failed attempt.');
        } catch (Forbidden $e) {
            $this->assertEquals('Invalid state.', $e->getMessage());
        }

        // 4. Post-success replay must also fail
        $validAuth = $service->getAuthorizationData($account);
        $service->connect($account, 'auth-code', $validAuth->state);

        try {
            $service->connect($account, 'auth-code', $validAuth->state);
            $this->fail('State must not be replayable after a successful connect().');
        } catch (Forbidden $e) {
            $this->assertEquals('Invalid state.', $e->getMessage());
        }
    }

    public function testConcurrentAuthorizationsIncludingNumericIdsPreserveExactPkceBindings(): void
    {
        $store = [];
        $config = $this->createMock(ConfigDataProvider::class);
        $config->method('getRedirectUri')->willReturn('https://crm.example.com/oauth-callback.php');

        $pkceCodesSeen = [];
        $genericProvider = $this->createMock(GenericProvider::class);
        $genericProvider->method('setPkceCode')->willReturnCallback(
            static function (?string $code) use (&$pkceCodesSeen, $genericProvider): GenericProvider {
                $pkceCodesSeen[] = $code;

                return $genericProvider;
            }
        );
        $genericProvider->method('getAccessToken')->willReturn(new AccessToken([
            'access_token' => 'at-1',
            'expires_in' => 3600,
        ]));

        $factory = $this->createMock(GenericProviderFactory::class);
        $factory->method('create')->willReturn($genericProvider);

        $tokenSetter = $this->createMock(TokenSetter::class);
        $tokenSetter->expects($this->exactly(2))->method('set');

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->exactly(2))->method('saveEntity');

        $service = new ConnectionService(
            $em,
            $factory,
            $tokenSetter,
            $this->createSessionMock($store),
            $config,
        );

        // Numeric string IDs test PHP int array-key coercion safety inside pruneAuthStateMap()
        $account1 = $this->createAccountMock('12345', $this->createProviderMock('prov-1', true, true));
        $account2 = $this->createAccountMock('67890', $this->createProviderMock('prov-2', true, true));

        $auth1 = $service->getAuthorizationData($account1);
        $auth2 = $service->getAuthorizationData($account2);

        $this->assertNotEquals($auth1->state, $auth2->state);

        // Connect account 1 FIRST even though account 2 authorized second
        $service->connect($account1, 'code-1', $auth1->state);
        $service->connect($account2, 'code-2', $auth2->state);

        $this->assertCount(2, $pkceCodesSeen);
        $this->assertIsString($pkceCodesSeen[0]);
        $this->assertIsString($pkceCodesSeen[1]);
        $this->assertNotEquals($pkceCodesSeen[0], $pkceCodesSeen[1]);
        $this->assertEquals(
            $auth1->codeChallenge,
            PkceUtil::hashAndEncodeCodeVerifier($pkceCodesSeen[0]),
            'Account 1 connect() must use Account 1 PKCE verifier.',
        );
        $this->assertEquals(
            $auth2->codeChallenge,
            PkceUtil::hashAndEncodeCodeVerifier($pkceCodesSeen[1]),
            'Account 2 connect() must use Account 2 PKCE verifier.',
        );
        $this->assertArrayNotHasKey(ConnectionService::SESSION_KEY_CODE_VERIFIER, $store);
    }

    public function testConnectPreventsSilentPkceDowngradeAndMidFlowPkceToggle(): void
    {
        $store = [
            ConnectionService::SESSION_KEY_CODE_VERIFIER => [
                'id:acc-missing-verifier' => [
                    'state' => 'valid-state-1',
                    'verifier' => null,
                    'providerId' => 'prov-1',
                    'pkce' => true,
                    'expiresAt' => time() + 300,
                ],
                'id:acc-toggled-off' => [
                    'state' => 'valid-state-2',
                    'verifier' => 'stored-verifier',
                    'providerId' => 'prov-1',
                    'pkce' => true,
                    'expiresAt' => time() + 300,
                ],
            ],
        ];

        $factory = $this->createMock(GenericProviderFactory::class);
        $factory->expects($this->never())->method('create');

        $service = new ConnectionService(
            $this->createMock(EntityManager::class),
            $factory,
            $this->createMock(TokenSetter::class),
            $this->createSessionMock($store),
            $this->createMock(ConfigDataProvider::class),
        );

        try {
            $service->connect(
                $this->createAccountMock('acc-missing-verifier', $this->createProviderMock('prov-1', true, true)),
                'code-1',
                'valid-state-1',
            );
            $this->fail('Missing PKCE verifier must throw Forbidden.');
        } catch (Forbidden $e) {
            $this->assertEquals('Invalid PKCE verifier.', $e->getMessage());
        }

        // Provider toggled PKCE from true -> false between getAuthorizationData and connect
        try {
            $service->connect(
                $this->createAccountMock('acc-toggled-off', $this->createProviderMock('prov-1', true, false)),
                'code-2',
                'valid-state-2',
            );
            $this->fail('Mid-flow PKCE toggle must throw Forbidden.');
        } catch (Forbidden $e) {
            $this->assertEquals('Invalid PKCE verifier.', $e->getMessage());
        }
    }

    public function testConnectRejectsExpiredStateAndProviderSwap(): void
    {
        $store = [
            ConnectionService::SESSION_KEY_CODE_VERIFIER => [
                'id:acc-expired' => [
                    'state' => 'exp-state',
                    'verifier' => 'v1',
                    'providerId' => 'prov-1',
                    'pkce' => true,
                    'expiresAt' => time() - 5,
                ],
                'id:acc-swapped' => [
                    'state' => 'swap-state',
                    'verifier' => 'v2',
                    'providerId' => 'prov-original',
                    'pkce' => true,
                    'expiresAt' => time() + 300,
                ],
            ],
        ];

        $factory = $this->createMock(GenericProviderFactory::class);
        $factory->expects($this->never())->method('create');

        $service = new ConnectionService(
            $this->createMock(EntityManager::class),
            $factory,
            $this->createMock(TokenSetter::class),
            $this->createSessionMock($store),
            $this->createMock(ConfigDataProvider::class),
        );

        try {
            $service->connect(
                $this->createAccountMock('acc-expired', $this->createProviderMock('prov-1', true, true)),
                'code',
                'exp-state',
            );
            $this->fail('Expired OAuth state must throw Forbidden.');
        } catch (Forbidden $e) {
            $this->assertEquals('State expired.', $e->getMessage());
        }

        try {
            $service->connect(
                $this->createAccountMock('acc-swapped', $this->createProviderMock('prov-attacker', true, true)),
                'code',
                'swap-state',
            );
            $this->fail('Provider mismatch between authorization and connect must throw Forbidden.');
        } catch (Forbidden $e) {
            $this->assertEquals('Provider mismatch.', $e->getMessage());
        }
    }

    public function testConnectWrapsMalformedTokenResponseIntoError(): void
    {
        $store = [];
        $config = $this->createMock(ConfigDataProvider::class);
        $config->method('getRedirectUri')->willReturn('https://crm.example.com/oauth-callback.php');

        foreach (
            [
                new UnexpectedValueException('Invalid response received from Authorization Server.'),
                new InvalidArgumentException('Required option not passed: "access_token"'),
            ] as $idx => $exception
        ) {
            $genericProvider = $this->createMock(GenericProvider::class);
            $genericProvider->method('getAccessToken')->willThrowException($exception);

            $factory = $this->createMock(GenericProviderFactory::class);
            $factory->method('create')->willReturn($genericProvider);

            $service = new ConnectionService(
                $this->createMock(EntityManager::class),
                $factory,
                $this->createMock(TokenSetter::class),
                $this->createSessionMock($store),
                $config,
            );

            $account = $this->createAccountMock('acc-1', $this->createProviderMock('prov-1', true, false));
            $authData = $service->getAuthorizationData($account);

            $caught = false;

            try {
                $service->connect($account, 'code-1', $authData->state);
            } catch (Error $e) {
                $caught = true;
                $this->assertSame($exception, $e->getPrevious());
            }

            $this->assertTrue($caught, "Malformed IdP exception #$idx must be wrapped as Error.");
        }
    }

    public function testMissingProviderAndCorruptedLegacySessionHandledWithoutCrash(): void
    {
        $store = [
            ConnectionService::SESSION_KEY_CODE_VERIFIER => 'legacy-scalar-verifier',
        ];
        $config = $this->createMock(ConfigDataProvider::class);
        $config->method('getRedirectUri')->willReturn('https://crm.example.com/oauth-callback.php');

        $service = new ConnectionService(
            $this->createMock(EntityManager::class),
            $this->createMock(GenericProviderFactory::class),
            $this->createMock(TokenSetter::class),
            $this->createSessionMock($store),
            $config,
        );

        $missingProviderAccount = $this->createMock(OAuthAccount::class);
        $missingProviderAccount->method('getId')->willReturn('acc-missing');
        $missingProviderAccount->method('getProvider')->willThrowException(new UnexpectedValueException('No provider.'));

        try {
            $service->getAuthorizationData($missingProviderAccount);
            $this->fail('Missing provider in getAuthorizationData must throw Forbidden.');
        } catch (Forbidden $e) {
            $this->assertEquals('Provider is not available.', $e->getMessage());
        }

        $account = $this->createAccountMock('acc-1', $this->createProviderMock('prov-1', true, true));

        try {
            $service->connect($account, 'code-1', 'some-state');
            $this->fail('Legacy non-array session value must throw Forbidden cleanly.');
        } catch (Forbidden $e) {
            $this->assertEquals('Invalid state.', $e->getMessage());
        }
    }

    public function testConnectWrapsTokenSetterUnexpectedValueExceptionWithoutSaving(): void
    {
        $store = [];
        $config = $this->createMock(ConfigDataProvider::class);
        $config->method('getRedirectUri')->willReturn('https://crm.example.com/oauth-callback.php');

        $genericProvider = $this->createMock(GenericProvider::class);
        $genericProvider->method('getAccessToken')->willReturn(new AccessToken([
            'access_token' => 'at-1',
            'expires_in' => 3600,
        ]));

        $factory = $this->createMock(GenericProviderFactory::class);
        $factory->method('create')->willReturn($genericProvider);

        $tokenSetter = $this->createMock(TokenSetter::class);
        $tokenSetter->method('set')->willThrowException(new UnexpectedValueException('Invalid refresh token.'));

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('saveEntity');

        $service = new ConnectionService(
            $em,
            $factory,
            $tokenSetter,
            $this->createSessionMock($store),
            $config,
        );

        $account = $this->createAccountMock('acc-1', $this->createProviderMock('prov-1', true, false));
        $authData = $service->getAuthorizationData($account);

        $this->expectException(Error::class);
        $service->connect($account, 'code-1', $authData->state);
    }
}
