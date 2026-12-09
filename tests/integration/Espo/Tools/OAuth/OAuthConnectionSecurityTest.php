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

namespace integration\Espo\Tools\OAuth;

use Espo\Core\Api\RequestWrapper;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Session\Session;
use Espo\Entities\OAuthAccount;
use Espo\Entities\OAuthProvider;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\OAuth\Api\DeleteConnection;
use Espo\Tools\OAuth\Api\GetAuthorizationData;
use Espo\Tools\OAuth\Api\PostConnection;
use Espo\Tools\OAuth\ConnectionService;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use tests\integration\Core\BaseTestCase;

class OAuthConnectionSecurityTest extends BaseTestCase
{
    private function createJsonRequest(string $method, string $id, ?array $body = null): RequestWrapper
    {
        $psrRequest = (new ServerRequestFactory())->createServerRequest($method, "/OAuth/$id/connection");

        if ($body !== null) {
            $stream = (new StreamFactory())->createStream((string) json_encode($body));
            $psrRequest = $psrRequest
                ->withHeader('Content-Type', 'application/json')
                ->withBody($stream);
        }

        return new RequestWrapper($psrRequest, '', ['id' => $id]);
    }

    private function createActiveAccountFixture(): OAuthAccount
    {
        $em = $this->getApplication()->getContainer()->getByClass(EntityManager::class);

        /** @var OAuthProvider $provider */
        $provider = $em->getNewEntity(OAuthProvider::ENTITY_TYPE);
        $provider->set([
            'name' => 'Test OAuth Provider',
            'isActive' => true,
            'clientId' => 'test-client-id',
            'authorizationEndpoint' => 'https://idp.example.com/authorize',
            'tokenEndpoint' => 'https://idp.example.com/token',
            'authorizationPrompt' => 'consent',
            'authorizationPkce' => true,
            'scopes' => ['openid', 'profile'],
            'scopeSeparator' => ' ',
        ]);
        $em->saveEntity($provider);

        /** @var OAuthAccount $account */
        $account = $em->getNewEntity(OAuthAccount::ENTITY_TYPE);
        $account->set([
            'name' => 'Test OAuth Account',
            'providerId' => $provider->getId(),
        ]);
        $em->saveEntity($account);

        return $account;
    }

    public function testNonAdminGetsForbiddenWithoutExistenceOracle(): void
    {
        $account = $this->createActiveAccountFixture();

        $this->createUser('regularUser', [
            'data' => [
                'Account' => ['read' => 'all', 'edit' => 'all'],
            ],
        ]);
        $this->auth('regularUser');
        $app = $this->createApplication();
        $factory = $app->getContainer()->getByClass(InjectableFactory::class);

        $actions = [
            [$factory->create(GetAuthorizationData::class), $this->createJsonRequest('GET', $account->getId())],
            [$factory->create(GetAuthorizationData::class), $this->createJsonRequest('GET', 'non-existent-id-123')],
            [$factory->create(DeleteConnection::class), $this->createJsonRequest('DELETE', $account->getId())],
            [$factory->create(DeleteConnection::class), $this->createJsonRequest('DELETE', 'non-existent-id-123')],
            [
                $factory->create(PostConnection::class),
                $this->createJsonRequest('POST', $account->getId(), ['code' => 'c1', 'state' => 's1']),
            ],
            [
                $factory->create(PostConnection::class),
                $this->createJsonRequest('POST', 'non-existent-id-123', ['code' => 'c1', 'state' => 's1']),
            ],
        ];

        foreach ($actions as $idx => [$action, $request]) {
            $caught = false;

            try {
                $action->process($request);
            } catch (Forbidden $e) {
                $caught = true;
                $this->assertEquals('', $e->getMessage(), "Request #$idx must be rejected at checkAdmin() before lookup.");
            }

            $this->assertTrue($caught, "Non-admin request #$idx must throw Forbidden (no 404 existence oracle).");
        }
    }

    public function testScopedAdminTokenWithoutAdminScopeIsBlockedFromOAuthEndpoints(): void
    {
        $account = $this->createActiveAccountFixture();

        // Test BOTH ['Account'] (including non-existent ID to prove no 404 oracle)
        // AND ['OAuthAccount'] (which would pass checkEntityEdit if checkAdmin were not enforced).
        foreach ([['Account'], ['OAuthAccount']] as $scopes) {
            $userName = 'scopedAdmin_' . implode('_', $scopes);
            $this->createUser([
                'userName' => $userName,
                'lastName' => $userName,
                'type' => User::TYPE_ADMIN,
            ]);
            $this->auth($userName);
            $app = $this->createApplication();

            /** @var User $adminUser */
            $adminUser = $app->getContainer()->getByClass(User::class);
            $adminUser->setScopes($scopes);

            $factory = $app->getContainer()->getByClass(InjectableFactory::class);

            $cases = [
                [$factory->create(GetAuthorizationData::class), $this->createJsonRequest('GET', $account->getId())],
                [$factory->create(GetAuthorizationData::class), $this->createJsonRequest('GET', 'non-existent-id-123')],
                [$factory->create(DeleteConnection::class), $this->createJsonRequest('DELETE', $account->getId())],
                [$factory->create(DeleteConnection::class), $this->createJsonRequest('DELETE', 'non-existent-id-123')],
                [
                    $factory->create(PostConnection::class),
                    $this->createJsonRequest('POST', $account->getId(), ['code' => 'c1', 'state' => 's1']),
                ],
                [
                    $factory->create(PostConnection::class),
                    $this->createJsonRequest('POST', 'non-existent-id-123', ['code' => 'c1', 'state' => 's1']),
                ],
            ];

            foreach ($cases as $idx => [$action, $request]) {
                $caught = false;

                try {
                    $action->process($request);
                } catch (Forbidden $e) {
                    $caught = true;
                    $this->assertEquals(
                        '',
                        $e->getMessage(),
                        'Scoped admin (' . implode(',', $scopes) . ") case #$idx must fail at checkAdmin() before lookup."
                    );
                }

                $this->assertTrue(
                    $caught,
                    'Scoped admin (' . implode(',', $scopes) . ") lacking 'admin'/'global' scope must be blocked on case #$idx."
                );
            }
        }
    }

    public function testAdminAuthorizationDataPersistsSessionStateAndPostConnectionConsumesIt(): void
    {
        $account = $this->createActiveAccountFixture();

        $this->createUser([
            'userName' => 'fullAdmin',
            'lastName' => 'fullAdmin',
            'type' => User::TYPE_ADMIN,
        ]);
        $this->auth('fullAdmin');
        $app = $this->createApplication();
        $container = $app->getContainer();
        $factory = $container->getByClass(InjectableFactory::class);
        $session = $container->getByClass(Session::class);

        $getAuth = $factory->create(GetAuthorizationData::class);
        $response = $getAuth->process($this->createJsonRequest('GET', $account->getId()));
        $data = json_decode((string) $response->getBody());

        $this->assertIsObject($data);
        $this->assertObjectHasProperty('state', $data);
        $this->assertIsString($data->state);
        $this->assertGreaterThanOrEqual(32, strlen($data->state));
        $this->assertIsString($data->codeChallenge);

        // Verify real container Session actually persisted the state keyed by account ID
        $storedMap = $session->get(ConnectionService::SESSION_KEY_CODE_VERIFIER);
        $expectedKey = 'id:' . $account->getId();
        $this->assertIsArray($storedMap);
        $this->assertArrayHasKey($expectedKey, $storedMap);
        $this->assertEquals($data->state, $storedMap[$expectedKey]['state']);

        $postConn = $factory->create(PostConnection::class);

        // Missing state -> BadRequest (does not consume session state)
        try {
            $postConn->process($this->createJsonRequest('POST', $account->getId(), ['code' => 'c1']));
            $this->fail('POST connection without state must throw BadRequest.');
        } catch (BadRequest) {
        }

        $this->assertArrayHasKey(
            $expectedKey,
            (array) $session->get(ConnectionService::SESSION_KEY_CODE_VERIFIER),
            'BadRequest before service call must not alter valid session state.',
        );

        // Wrong state -> Forbidden and atomically consumes/clears session state
        try {
            $postConn->process(
                $this->createJsonRequest('POST', $account->getId(), ['code' => 'c1', 'state' => 'wrong-state'])
            );
            $this->fail('POST connection with wrong state must throw Forbidden.');
        } catch (Forbidden $e) {
            $this->assertEquals('Invalid state.', $e->getMessage());
        }

        $this->assertNull(
            $session->get(ConnectionService::SESSION_KEY_CODE_VERIFIER),
            'Failed state validation must clear the single-use session state.',
        );

        // Replaying the original valid state must now fail
        try {
            $postConn->process(
                $this->createJsonRequest('POST', $account->getId(), ['code' => 'c1', 'state' => $data->state])
            );
            $this->fail('Consumed state must not succeed on replay.');
        } catch (Forbidden $e) {
            $this->assertEquals('Invalid state.', $e->getMessage());
        }
    }
}
