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

namespace tests\unit\Espo\Core;

use Closure;
use DateTimeImmutable;
use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\ApplicationState;
use Espo\Core\Authentication\AuthToken\EspoManager;
use Espo\Core\Authentication\Login\Data as LoginData;
use Espo\Core\Authentication\Logins\Espo as EspoLogin;
use Espo\Core\Authentication\Repository\UserRepository;
use Espo\Core\Authentication\Result\FailReason;
use Espo\Core\Authentication\Util\MethodProvider as AuthenticationMethodProvider;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\DateTime;
use Espo\Core\Field\Link;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\DateTime\Clock;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\PasswordHash;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\AuthToken as AuthTokenEntity;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\User;
use Espo\Hooks\User\RevokeTokens;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\OAuthServer\AuthorizationService;
use Espo\Tools\OAuthServer\Entities\AccessToken;
use Espo\Tools\OAuthServer\Entities\AuthorizationCode;
use Espo\Tools\OAuthServer\Entities\Client;
use Espo\Tools\OAuthServer\Entities\RefreshToken;
use Espo\Tools\OAuthServer\League\AuthorizationRequestStorage;
use Espo\Tools\OAuthServer\League\AuthorizationServerFactory;
use Espo\Tools\OAuthServer\Login\OAuthLogin;
use Espo\Tools\OAuthServer\Record\RevokeService;
use Espo\Tools\OAuthServer\Record\RevokeService\Params as RevokeParams;
use Espo\Tools\OAuthServer\Repository\AccessTokenRepository;
use Espo\Tools\OAuthServer\Repository\ClientRepository;
use Espo\Tools\OAuthServer\Scope\ScopeSorter;
use Espo\Tools\OAuthServer\Scope\ScopeValidator;
use Espo\Tools\OAuthServer\UserValidation;
use Espo\Tools\UserSecurity\Password\Checker;
use Espo\Tools\UserSecurity\Password\Generator;
use Espo\Tools\UserSecurity\Password\Recovery\UrlValidator;
use Espo\Tools\UserSecurity\Password\RecoveryService;
use Espo\Tools\UserSecurity\Password\Sender;
use Espo\Tools\UserSecurity\Password\Service as PasswordService;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;
use League\OAuth2\Server\AuthorizationServer;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Response;

class Wave194AuditFixesTest extends TestCase
{
    public function testAdminIssuedNewAndExistingUserLinksSurviveRecoveryDisabledPoliciesWhileSelfServiceAndLegacyAreBlocked(): void
    {
        $nowStr = DateTime::createNow()->toString();

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
            'passwordRecoveryDisabled' => true,
            'passwordRecoveryForInternalUsersDisabled' => true,
            'passwordRecoveryForAdminDisabled' => true,
            'passwordRecoveryRequestLifetime' => '3 hours',
            'passwordChangeRequestNewUserLifetime' => '2 days',
            'passwordChangeRequestExistingUserLifetime' => '2 days',
            default => null,
        });

        $adminUser = $this->createMockUser('u-admin', User::TYPE_ADMIN, true);

        $requestsById = [
            'n_welcome123' => $this->createMockPcr('pcr-n', 'n_welcome123', 'u-admin', $nowStr),
            'e_adminreset123' => $this->createMockPcr('pcr-e', 'e_adminreset123', 'u-admin', $nowStr),
            'r_selfservice123' => $this->createMockPcr('pcr-r', 'r_selfservice123', 'u-admin', $nowStr),
            'legacyunprefixed123' => $this->createMockPcr('pcr-l', 'legacyunprefixed123', 'u-admin', $nowStr),
        ];

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturnCallback(function (array $where) use ($requestsById): RDBSelectBuilder {
            $id = $where[PasswordChangeRequest::FIELD_REQUEST_ID] ?? null;
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('forUpdate')->willReturnSelf();
            $builder->method('findOne')->willReturn(is_string($id) ? ($requestsById[$id] ?? null) : null);

            return $builder;
        });

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u-admin')->willReturn($adminUser);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [PasswordChangeRequest::class, $pcrRepo],
            [User::class, $userRepo],
        ]);

        $recoveryService = $this->createRecoveryService($em, $config);

        // Admin-issued new user (n_) and existing user (e_) links MUST still work!
        try {
            $this->assertSame('pcr-n', $recoveryService->getRequest('n_welcome123')->getId());
            $this->assertSame('pcr-e', $recoveryService->getRequest('e_adminreset123')->getId());
        } catch (Forbidden $e) {
            $this->fail('Admin-issued n_/e_ links must NOT be killed by passwordRecovery*Disabled flags: ' . $e->getMessage());
        }

        // Self-service (r_) and legacy unprefixed links MUST still be blocked!
        foreach (['r_selfservice123', 'legacyunprefixed123'] as $blockedId) {
            $caught = false;

            try {
                $recoveryService->getRequest($blockedId);
            } catch (Forbidden) {
                $caught = true;
            }

            $this->assertTrue($caught, "Self-service/legacy request '$blockedId' must be rejected with Forbidden.");
        }

        // Also verify PasswordService::changePasswordByRecovery allows n_ under recovery-disabled flags.
        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->willReturnSelf();
        $userLockSelect->method('forUpdate')->willReturnSelf();
        $userLockSelect->method('findOne')->willReturn($adminUser);
        $userRepo->method('select')->willReturn($userLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $pcrEmptySelect = $this->createMock(RDBSelectBuilder::class);
        $pcrEmptySelect->method('order')->willReturnSelf();
        $pcrEmptySelect->method('limit')->willReturnSelf();
        $pcrEmptySelect->method('forUpdate')->willReturnSelf();
        $pcrEmptySelect->method('find')->willReturn(new EntityCollection([], PasswordChangeRequest::ENTITY_TYPE));

        $pcrRepo2 = $this->createMock(RDBRepository::class);
        $pcrRepo2->method('where')->willReturnCallback(function (array $where) use ($requestsById, $pcrEmptySelect): RDBSelectBuilder {
            if (isset($where[PasswordChangeRequest::FIELD_REQUEST_ID])) {
                $id = $where[PasswordChangeRequest::FIELD_REQUEST_ID];
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('forUpdate')->willReturnSelf();
                $builder->method('findOne')->willReturn(is_string($id) ? ($requestsById[$id] ?? null) : null);

                return $builder;
            }

            return $pcrEmptySelect;
        });

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($txManager);
        $em2->method('getRDBRepositoryByClass')->willReturnMap([
            [PasswordChangeRequest::class, $pcrRepo2],
            [User::class, $userRepo],
        ]);
        $em2->method('getRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
        ]);
        $em2->expects($this->once())->method('saveEntity')->with($adminUser);

        $recoveryService2 = $this->createRecoveryService($em2, $config);
        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->once())->method('revokeAll')->with('u-admin');

        $passwordService = $this->createPasswordService($em2, $recoveryService2, $revokeService, $config);
        $url = $passwordService->changePasswordByRecovery('n_welcome123', 'StrongPass123!');

        $this->assertSame('https://example.com', $url);
    }

    public function testGetRequestAlwaysRejectsDeletedInactiveAndDisallowedUserTypesEvenUnderDefaultConfig(): void
    {
        $nowStr = DateTime::createNow()->toString();
        $defaultConfig = $this->createMock(Config::class);
        $defaultConfig->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
            'passwordRecoveryRequestLifetime' => '3 hours',
            'passwordChangeRequestNewUserLifetime' => '2 days',
            'passwordChangeRequestExistingUserLifetime' => '2 days',
            default => false,
        });

        $cases = [
            'missing/deleted user' => [null, NotFound::class, 'n_del1'],
            'inactive user' => [$this->createMockUser('u-off', User::TYPE_REGULAR, false), Forbidden::class, 'n_off1'],
            'api user' => [$this->createMockUser('u-api', User::TYPE_API, true), Forbidden::class, 'e_api1'],
            'system user' => [$this->createMockUser('u-sys', User::TYPE_SYSTEM, true), Forbidden::class, 'n_sys1'],
            'super-admin user' => [$this->createMockUser('u-sa', User::TYPE_SUPER_ADMIN, true), Forbidden::class, 'e_sa1'],
        ];

        foreach ($cases as $label => [$user, $expectedException, $reqId]) {
            $pcr = $this->createMockPcr('pcr-' . $reqId, $reqId, 'u-target', $nowStr);
            $pcrBuilder = $this->createMock(RDBSelectBuilder::class);
            $pcrBuilder->method('findOne')->willReturn($pcr);

            $pcrRepo = $this->createMock(RDBRepository::class);
            $pcrRepo->method('where')->willReturn($pcrBuilder);

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->method('getById')->with('u-target')->willReturn($user);

            $em = $this->createMock(EntityManager::class);
            $em->method('getRDBRepositoryByClass')->willReturnMap([
                [PasswordChangeRequest::class, $pcrRepo],
                [User::class, $userRepo],
            ]);

            $service = $this->createRecoveryService($em, $defaultConfig);

            $caught = false;

            try {
                $service->getRequest($reqId);
            } catch (\Throwable $e) {
                if ($e instanceof $expectedException) {
                    $caught = true;
                } else {
                    $this->fail("Case '$label': expected $expectedException, got " . $e::class . ': ' . $e->getMessage());
                }
            }

            $this->assertTrue($caught, "Case '$label' must throw $expectedException under default config.");
        }
    }

    public function testRecoveryRequestReChecksUserIsActiveAndTypeAfterForUpdateLock(): void
    {
        $preUser = $this->createMockUser('u-race', User::TYPE_REGULAR, true);
        // Concurrently deactivated before FOR UPDATE acquires lock!
        $lockedDeactivatedUser = $this->createMockUser('u-race', User::TYPE_REGULAR, false);

        $userFindSelect = $this->createMock(RDBSelectBuilder::class);
        $userFindSelect->method('findOne')->willReturn($preUser);

        $capturedSelectCols = null;
        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => 'u-race'])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $userLockSelect->method('findOne')->willReturn($lockedDeactivatedUser);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userFindSelect);
        $userRepo->method('select')->willReturnCallback(function (array $cols) use (&$capturedSelectCols, $userLockSelect): RDBSelectBuilder {
            $capturedSelectCols = $cols;

            return $userLockSelect;
        });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $pcrEmptyBuilder = $this->createMock(RDBSelectBuilder::class);
        $pcrEmptyBuilder->method('order')->willReturnSelf();
        $pcrEmptyBuilder->method('forUpdate')->willReturnSelf();
        $pcrEmptyBuilder->method('find')->willReturn(new EntityCollection([], PasswordChangeRequest::ENTITY_TYPE));

        $pcrNew = $this->createMock(PasswordChangeRequest::class);
        $pcrNew->method('setUserId')->willReturnSelf();
        $pcrNew->method('setRequestId')->willReturnSelf();
        $pcrNew->method('setUrl')->willReturnSelf();

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrEmptyBuilder);
        $pcrRepo->method('getNew')->willReturn($pcrNew);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [PasswordChangeRequest::class, $pcrRepo],
        ]);
        $em->expects($this->never())->method('saveEntity');

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(false);

        $service = $this->createRecoveryService($em, $config);

        $caught = false;

        try {
            $service->request('race@example.com', 'raceuser', null);
        } catch (Forbidden) {
            $caught = true;
        }

        $this->assertTrue($caught, 'Concurrently deactivated user must be rejected with Forbidden after User FOR UPDATE.');
        $this->assertSame(
            [Attribute::ID, Attribute::DELETED, User::ATTR_TYPE, User::FIELD_IS_ACTIVE],
            $capturedSelectCols,
            'User FOR UPDATE in request() must select id, deleted, type, and isActive.'
        );
    }

    public function testRevokeTokensHookHandlesAfterRemoveAndUserTypeChange(): void
    {
        $pcr = $this->createMock(PasswordChangeRequest::class);
        $pcr->method('getId')->willReturn('pcr-1');

        $makePcrRepo = function () use ($pcr): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('order')->willReturnSelf();
            $builder->method('limit')->willReturnSelf();
            $builder->method('forUpdate')->willReturnSelf();
            $builder->method('find')->willReturn(new EntityCollection([$pcr], PasswordChangeRequest::ENTITY_TYPE));

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('where')->willReturn($builder);

            return $repo;
        };

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());
        $txManager->method('getLevel')->willReturn(1);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(PasswordChangeRequest::class)->willReturnCallback($makePcrRepo);
        $em->expects($this->exactly(2))->method('removeEntity')->with($pcr);

        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->exactly(2))->method('revokeAll')->with('u-hook');

        $hook = new RevokeTokens($revokeService, $em);

        // 1. Must implement AfterRemove<User> so DELETE /api/v1/User/{id} revokes tokens & clears PCRs.
        $this->assertInstanceOf(AfterRemove::class, $hook);

        $removedUser = $this->createMockUser('u-hook', User::TYPE_REGULAR, true);
        $hook->afterRemove($removedUser, RemoveOptions::fromAssoc([]));

        // 2. Changing User.type (e.g. regular -> api) must revoke tokens & clear PCRs.
        $typeChangedUser = $this->createMock(User::class);
        $typeChangedUser->method('isNew')->willReturn(false);
        $typeChangedUser->method('getId')->willReturn('u-hook');
        $typeChangedUser->method('isActive')->willReturn(true);
        $typeChangedUser->method('isAttributeChanged')->willReturnCallback(
            static fn (string $attr): bool => $attr === User::ATTR_TYPE
        );

        $hook->afterSave($typeChangedUser, SaveOptions::fromAssoc([]));
    }

    public function testOAuthLoginRejectsInactiveAndNonRegularNonAdminUsers(): void
    {
        $now = new DateTimeImmutable('2026-12-13 10:00:00');
        $future = DateTime::fromDateTime($now->modify('+1 hour'));

        $client = $this->createMock(Client::class);
        $client->method('isActive')->willReturn(true);

        $token = $this->createMock(AccessToken::class);
        $token->method('getExpiresAt')->willReturn($future);
        $token->method('getClient')->willReturn($client);
        $token->method('getUser')->willReturn(Link::create('u-test'));
        $token->method('getScopes')->willReturn(['Account']);

        $tokenRepo = $this->createMock(AccessTokenRepository::class);
        $tokenRepo->method('getActiveByIdentifier')->with('opaque-tok')->willReturn($token);

        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn($now);

        $request = $this->createMock(Request::class);
        $request->method('getHeader')->with('Authorization')->willReturn('Bearer opaque-tok');

        // Disallowed user types & inactive user MUST be denied.
        $deniedUsers = [
            'api' => $this->createMockUser('u-test', User::TYPE_API, true),
            'portal' => $this->createMockUser('u-test', User::TYPE_PORTAL, true),
            'system' => $this->createMockUser('u-test', User::TYPE_SYSTEM, true),
            'super-admin' => $this->createMockUser('u-test', User::TYPE_SUPER_ADMIN, true),
            'inactive regular' => $this->createMockUser('u-test', User::TYPE_REGULAR, false),
        ];

        foreach ($deniedUsers as $label => $deniedUser) {
            $userRepo = $this->createMock(UserRepository::class);
            $userRepo->method('findOneById')->with('u-test')->willReturn($deniedUser);

            $login = new OAuthLogin($tokenRepo, $clock, $userRepo);
            $result = $login->login(new LoginData(null, null), $request);

            $this->assertTrue($result->isFail(), "OAuthLogin must deny $label user.");
            $this->assertSame(FailReason::DENIED, $result->getFailReason());
        }

        // Regular & Admin active users MUST still succeed.
        foreach ([User::TYPE_REGULAR, User::TYPE_ADMIN] as $allowedType) {
            $allowedUser = $this->createMockUser('u-test', $allowedType, true);
            $userRepo = $this->createMock(UserRepository::class);
            $userRepo->method('findOneById')->with('u-test')->willReturn($allowedUser);

            $login = new OAuthLogin($tokenRepo, $clock, $userRepo);
            $result = $login->login(new LoginData(null, null), $request);

            $this->assertFalse($result->isFail(), "OAuthLogin must allow active $allowedType user.");
        }
    }

    public function testOAuthTokenEndpointSetsReadCommittedOnMysqlAndRevokeServiceUsesForUpdateWithVerificationSweep(): void
    {
        // Part A: AuthorizationService::token() sets READ COMMITTED on mysql before TransactionManager::run().
        $events = [];
        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->expects($this->once())
            ->method('exec')
            ->with('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')
            ->willReturnCallback(function () use (&$events): int {
                $events[] = 'set_read_committed';

                return 0;
            });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(0);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            function (Closure $fn, ?Closure $beforeStart = null) use (&$events): mixed {
                if ($beforeStart !== null) {
                    $beforeStart();
                }

                $events[] = 'tx_run';

                return $fn();
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getPDO')->willReturn($pdo);
        $em->method('getTransactionManager')->willReturn($txManager);

        $expectedResponse = (new Response())->withStatus(200);
        $authServer = $this->createMock(AuthorizationServer::class);
        $authServer->method('respondToAccessTokenRequest')->willReturn($expectedResponse);

        $serverFactory = $this->createMock(AuthorizationServerFactory::class);
        $serverFactory->method('create')->willReturn($authServer);

        $authService = new AuthorizationService(
            $serverFactory,
            $this->createMock(ApplicationState::class),
            $this->createMock(AuthorizationRequestStorage::class),
            $this->createMock(ScopeSorter::class),
            $this->createMock(ClientRepository::class),
            $this->createMock(UserValidation::class),
            $this->createMock(ScopeValidator::class),
            $em,
        );

        $resp = $authService->token($this->createMock(ServerRequestInterface::class), new Response());
        $this->assertSame($expectedResponse, $resp);
        $this->assertSame(['set_read_committed', 'tx_run'], $events);

        // Part B: RevokeService uses TransactionManager::run() + own-table select + forUpdate()
        // AND performs a verification sweep that catches concurrently minted RT2 / AT2!
        $rt1 = $this->createMock(RefreshToken::class);
        $rt1->method('getId')->willReturn('rt-zzz');
        $rt2Concurrent = $this->createMock(RefreshToken::class);
        $rt2Concurrent->method('getId')->willReturn('rt-000-concurrent');
        $at2Concurrent = $this->createMock(AccessToken::class);
        $at2Concurrent->method('getId')->willReturn('at-000-concurrent');

        $acCall = 0;
        $rtCall = 0;
        $atCall = 0;
        $forUpdateCounts = ['ac' => 0, 'rt' => 0, 'at' => 0];
        $selectedCols = [];

        $makeRepo = function (string $key, string $entityType, Closure $batchProvider) use (&$forUpdateCounts, &$selectedCols): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('where')->willReturnSelf();
            $builder->method('order')->willReturnSelf();
            $builder->method('limit')->willReturnSelf();
            $builder->method('forUpdate')->willReturnCallback(function () use (&$forUpdateCounts, $key, $builder): RDBSelectBuilder {
                $forUpdateCounts[$key]++;

                return $builder;
            });
            $builder->method('find')->willReturnCallback($batchProvider);

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('select')->willReturnCallback(function (array $cols) use (&$selectedCols, $key, $builder): RDBSelectBuilder {
                $selectedCols[$key] = $cols;

                return $builder;
            });

            return $repo;
        };

        $acRepo = $makeRepo('ac', AuthorizationCode::ENTITY_TYPE, function () use (&$acCall): EntityCollection {
            $acCall++;

            return new EntityCollection([], AuthorizationCode::ENTITY_TYPE);
        });
        $rtRepo = $makeRepo('rt', RefreshToken::ENTITY_TYPE, function () use (&$rtCall, $rt1, $rt2Concurrent): EntityCollection {
            $rtCall++;

            return match ($rtCall) {
                1 => new EntityCollection([$rt1], RefreshToken::ENTITY_TYPE),
                // Pass 2 verification sweep discovers concurrently committed rt2 whose ID < rt1!
                2 => new EntityCollection([$rt2Concurrent], RefreshToken::ENTITY_TYPE),
                default => new EntityCollection([], RefreshToken::ENTITY_TYPE),
            };
        });
        $atRepo = $makeRepo('at', AccessToken::ENTITY_TYPE, function () use (&$atCall, $at2Concurrent): EntityCollection {
            $atCall++;

            return match ($atCall) {
                1 => new EntityCollection([], AccessToken::ENTITY_TYPE),
                2 => new EntityCollection([$at2Concurrent], AccessToken::ENTITY_TYPE),
                default => new EntityCollection([], AccessToken::ENTITY_TYPE),
            };
        });

        $txManager2 = $this->createMock(TransactionManager::class);
        $txManager2->expects($this->once())->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $userLockSb2 = $this->createMock(RDBSelectBuilder::class);
        $userLockSb2->method('where')->willReturnSelf();
        $userLockSb2->method('order')->willReturnSelf();
        $userLockSb2->method('forUpdate')->willReturnSelf();
        $userLockSb2->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));
        $userLockRepo2 = $this->createMock(RDBRepository::class);
        $userLockRepo2->method('select')->willReturn($userLockSb2);

        $savedIds = [];
        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($txManager2);
        $em2->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userLockRepo2],
            [AuthorizationCode::class, $acRepo],
            [RefreshToken::class, $rtRepo],
            [AccessToken::class, $atRepo],
        ]);
        $em2->method('saveEntity')->willReturnCallback(function (Entity $e) use (&$savedIds): void {
            $savedIds[] = $e->getId();
        });

        $revokeService = new RevokeService($em2);
        $revokeService->revoke(new RevokeParams(userId: 'u-1'));

        $this->assertGreaterThanOrEqual(1, $forUpdateCounts['ac']);
        $this->assertGreaterThanOrEqual(2, $forUpdateCounts['rt'], 'Single-user revoke must execute FOR UPDATE verification sweep on RefreshToken.');
        $this->assertGreaterThanOrEqual(2, $forUpdateCounts['at'], 'Single-user revoke must execute FOR UPDATE verification sweep on AccessToken.');
        $this->assertSame([Attribute::ID, AuthorizationCode::FIELD_STATUS], $selectedCols['ac'] ?? null);
        $this->assertSame([Attribute::ID, RefreshToken::FIELD_STATUS], $selectedCols['rt'] ?? null);
        $this->assertSame([Attribute::ID, AccessToken::FIELD_STATUS], $selectedCols['at'] ?? null);
        $this->assertSame(['rt-zzz', 'rt-000-concurrent', 'at-000-concurrent'], $savedIds);
    }

    public function testEspoManagerInactivateAllForUserUsesForUpdateAndDrainsBatchBeforeSavingInsideTransaction(): void
    {
        $events = [];
        $t1 = $this->createMock(AuthTokenEntity::class);
        $t1->method('getId')->willReturn('at-1');
        $t2 = $this->createMock(AuthTokenEntity::class);
        $t2->method('getId')->willReturn('at-2');

        // Custom iterator that records when iteration completes so we prove batch draining BEFORE save()!
        $drainingCollection = new class ([$t1, $t2], AuthTokenEntity::ENTITY_TYPE, $events) extends EntityCollection {
            /** @var list<string> */
            private array $log;
            private bool $closed = false;

            /**
             * @param list<AuthTokenEntity> $list
             * @param list<string> $log
             */
            public function __construct(array $list, string $entityType, array &$log)
            {
                parent::__construct($list, $entityType);
                $this->log = &$log;
            }

            public function valid(): bool
            {
                $v = parent::valid();

                if (!$v && !$this->closed) {
                    $this->closed = true;
                    $this->log[] = 'cursor_closed';
                }

                return $v;
            }
        };

        $forUpdateCalled = false;
        $builder = $this->createMock(RDBSelectBuilder::class);
        $builder->method('where')->willReturnSelf();
        $builder->method('order')->willReturnSelf();
        $builder->method('limit')->willReturnSelf();
        $builder->method('forUpdate')->willReturnCallback(function () use (&$forUpdateCalled, $builder): RDBSelectBuilder {
            $forUpdateCalled = true;

            return $builder;
        });
        $builder->method('find')->willReturn($drainingCollection);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->with([Attribute::ID])->willReturn($builder);
        $repo->method('save')->willReturnCallback(function (Entity $e) use (&$events): void {
            $events[] = 'save:' . $e->getId();
        });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(1);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(AuthTokenEntity::class)->willReturn($repo);

        $manager = new EspoManager($em);
        $manager->inactivateAllForUser('u-tx');

        $this->assertTrue($forUpdateCalled, 'EspoManager::inactivateAllForUser must use forUpdate() inside a transaction.');
        $this->assertSame(
            ['cursor_closed', 'save:at-1', 'save:at-2'],
            $events,
            'EspoManager must drain the FOR UPDATE unbuffered cursor BEFORE calling save() to prevent PDO 2014.'
        );
    }

    public function testGenerateAndSendNewPasswordWrapsPasswordSaveAndRevocationInTransactionWithUserForUpdate(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(true);

        $preUser = $this->createMockUser('u-gen-race', User::TYPE_REGULAR, true);
        $preUser->method('getEmailAddress')->willReturn('gen@example.com');
        // Concurrently deactivated before FOR UPDATE acquires lock!
        $lockedDeactivated = $this->createMockUser('u-gen-race', User::TYPE_REGULAR, false);

        $userRecordService = $this->createMock(RecordService::class);
        $userRecordService->method('getEntity')->with('u-gen-race')->willReturn($preUser);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('getByClass')->with(User::class)->willReturn($userRecordService);

        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => 'u-gen-race'])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $userLockSelect->method('findOne')->willReturn($lockedDeactivated);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->with([Attribute::ID, Attribute::DELETED, User::ATTR_TYPE, User::FIELD_IS_ACTIVE])->willReturn($userLockSelect);

        $txStarted = false;
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(function (Closure $fn) use (&$txStarted): mixed {
            $txStarted = true;

            return $fn();
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->expects($this->never())->method('saveEntity');

        $revoke = $this->createMock(RevokeAuthenticationTokensService::class);
        $revoke->expects($this->never())->method('revokeAll');

        $passwordService = $this->createPasswordService(
            $em,
            $this->createMock(RecoveryService::class),
            $revoke,
            $this->createMock(Config::class),
            currentUser: $admin,
            acl: $acl,
            serviceContainer: $serviceContainer,
        );

        $caught = false;

        try {
            $passwordService->generateAndSendNewPasswordForUser('u-gen-race');
        } catch (Forbidden) {
            $caught = true;
        }

        $this->assertTrue($txStarted, 'generateAndSendNewPasswordForUser must run password write & revocation inside TransactionManager::run().');
        $this->assertTrue($caught, 'Concurrently deactivated user must be rejected with Forbidden after User FOR UPDATE.');
    }

    private function createMockUser(string $id, string $type, bool $isActive): User&\PHPUnit\Framework\MockObject\MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getType')->willReturn($type);
        $user->method('isActive')->willReturn($isActive);
        $user->method('isRegular')->willReturn($type === User::TYPE_REGULAR);
        $user->method('isAdmin')->willReturn($type === User::TYPE_ADMIN || $type === User::TYPE_SUPER_ADMIN);
        $user->method('isPortal')->willReturn($type === User::TYPE_PORTAL);
        $user->method('isApi')->willReturn($type === User::TYPE_API);
        $user->method('isSystem')->willReturn($type === User::TYPE_SYSTEM);
        $user->method('isSuperAdmin')->willReturn($type === User::TYPE_SUPER_ADMIN);
        $user->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            Attribute::DELETED => false,
            User::ATTR_TYPE => $type,
            User::FIELD_IS_ACTIVE => $isActive,
            default => null,
        });

        return $user;
    }

    private function createMockPcr(string $id, string $requestId, string $userId, string $createdAt): PasswordChangeRequest&\PHPUnit\Framework\MockObject\MockObject
    {
        $pcr = $this->createMock(PasswordChangeRequest::class);
        $pcr->method('getId')->willReturn($id);
        $pcr->method('getRequestId')->willReturn($requestId);
        $pcr->method('getUserId')->willReturn($userId);
        $pcr->method('getUrl')->willReturn('https://example.com');
        $pcr->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'createdAt' => $createdAt,
            default => null,
        });

        return $pcr;
    }

    private function createRecoveryService(EntityManager $em, Config $config): RecoveryService
    {
        $authMethodProvider = $this->createMock(AuthenticationMethodProvider::class);
        $authMethodProvider->method('get')->willReturn(EspoLogin::NAME);

        return new RecoveryService(
            $em,
            $config,
            $this->createMock(EmailSender::class),
            $this->createMock(HtmlizerFactory::class),
            $this->createMock(TemplateFileManager::class),
            $this->createMock(Log::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ApplicationState::class),
            $authMethodProvider,
            $this->createMock(UrlValidator::class),
            $this->createMock(ApplicationConfig::class),
        );
    }

    private function createPasswordService(
        EntityManager $em,
        RecoveryService $recovery,
        RevokeAuthenticationTokensService $revokeService,
        Config $config,
        ?User $currentUser = null,
        ?Acl $acl = null,
        ?ServiceContainer $serviceContainer = null,
    ): PasswordService {
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);

        $generator = $this->createMock(Generator::class);
        $generator->method('generate')->willReturn('GeneratedPass123!');

        $passwordHash = $this->createMock(PasswordHash::class);
        $passwordHash->method('hash')->willReturn('hashed');

        $validation = $this->createMock(FieldValidationManager::class);
        $validation->method('check')->willReturn(true);

        $checker = $this->createMock(Checker::class);
        $checker->method('checkStrength')->willReturn(true);

        $authMethodProvider = $this->createMock(AuthenticationMethodProvider::class);
        $authMethodProvider->method('get')->willReturn(EspoLogin::NAME);

        return new PasswordService(
            $currentUser ?? $this->createMock(User::class),
            $serviceContainer ?? $this->createMock(ServiceContainer::class),
            $emailSender,
            $config,
            $generator,
            $this->createMock(Sender::class),
            $passwordHash,
            $em,
            $recovery,
            $validation,
            $checker,
            $authMethodProvider,
            $this->createMock(ApplicationState::class),
            $revokeService,
            $acl,
        );
    }
}
