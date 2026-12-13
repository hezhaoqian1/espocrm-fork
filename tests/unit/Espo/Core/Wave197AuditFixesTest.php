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
use Espo\Core\Acl;
use Espo\Core\ApplicationState;
use Espo\Core\Authentication\AuthToken\Manager as AuthTokenManager;
use Espo\Core\Authentication\Logins\Espo as EspoLogin;
use Espo\Core\Authentication\Util\MethodProvider as AuthenticationMethodProvider;
use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Mail\EmailSender;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Converter as WhereConverter;
use Espo\Core\Select\Where\ConverterFactory as WhereConverterFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\PasswordHash;
use Espo\Entities\AuthToken;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params as UpcomingParams;
use Espo\Modules\Crm\Tools\Activities\UpcomingService;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\OAuthServer\AuthorizationService;
use Espo\Tools\OAuthServer\Entities\AccessToken;
use Espo\Tools\OAuthServer\Entities\AuthorizationCode;
use Espo\Tools\OAuthServer\Entities\RefreshToken;
use Espo\Tools\OAuthServer\League\AuthorizationRequestStorage;
use Espo\Tools\OAuthServer\League\AuthorizationServerFactory;
use Espo\Tools\OAuthServer\Record\RevokeService;
use Espo\Tools\OAuthServer\Record\RevokeService\Params as RevokeParams;
use Espo\Tools\OAuthServer\Repository\ClientRepository;
use Espo\Tools\OAuthServer\Scope\ScopeSorter;
use Espo\Tools\OAuthServer\Scope\ScopeValidator;
use Espo\Tools\OAuthServer\UserValidation;
use Espo\Tools\UserSecurity\Password\Checker;
use Espo\Tools\UserSecurity\Password\Generator as PasswordGenerator;
use Espo\Tools\UserSecurity\Password\RecoveryService;
use Espo\Tools\UserSecurity\Password\Sender;
use Espo\Tools\UserSecurity\Password\Service as PasswordService;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Response;

/**
 * Wave #197: Closure of QA [6057255906] red-team findings (HIGH-1, HIGH-3, MEDIUM-1)
 * and Fresh Read-Only Auditor f3cd9a71 finding (UpcomingService deep-offset / custom ACL).
 */
class Wave197AuditFixesTest extends TestCase
{
    public function testTransactionManagerAndAuthorizationServiceTokenReapplyReadCommittedOnDeadlockRetry(): void
    {
        $events = [];
        $inTx = false;

        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$events): int {
            if ($sql === 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED') {
                $events[] = 'set_read_committed';
            }

            return 0;
        });
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$events, &$inTx): bool {
            $events[] = 'begin';
            $inTx = true;

            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$events, &$inTx): bool {
            $events[] = 'rollback';
            $inTx = false;

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$events, &$inTx): bool {
            $events[] = 'commit';
            $inTx = false;

            return true;
        });

        $tm = new TransactionManager($pdo, $this->createMock(QueryComposer::class));

        $em = $this->createMock(EntityManager::class);
        $em->method('getPDO')->willReturn($pdo);
        $em->method('getTransactionManager')->willReturn($tm);

        $attempt = 0;
        $okResponse = (new Response())->withStatus(200);
        $authServer = $this->createMock(AuthorizationServer::class);
        $authServer->method('respondToAccessTokenRequest')->willReturnCallback(
            static function () use (&$attempt, &$events, $okResponse): Response {
                $attempt++;
                $events[] = 'body_' . $attempt;

                if ($attempt === 1) {
                    throw new DeadlockException('Simulated InnoDB 1213 deadlock');
                }

                return $okResponse;
            }
        );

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

        $this->assertSame($okResponse, $resp);
        $this->assertSame(
            [
                'set_read_committed',
                'begin',
                'body_1',
                'rollback',
                'set_read_committed',
                'begin',
                'body_2',
                'commit',
            ],
            $events,
            'QA HIGH-1: AuthorizationService::token() must re-apply SET TRANSACTION ISOLATION LEVEL READ COMMITTED before every DeadlockException retry beginTransaction().'
        );
    }

    public function testRevokeServiceRunsRefreshTokenVerificationBeforeAccessTokensAcrossAllModesWithZeroAtToRtBackEdge(): void
    {
        // Global mode (new Params()) must ALSO perform RT verification sweep strictly BEFORE AccessToken
        // so there is ZERO AccessToken -> RefreshToken back-edge and concurrent RT2/AT2 are caught.
        $events = [];

        $rt1 = $this->createMock(RefreshToken::class);
        $rt1->method('getId')->willReturn('rt-zzz');
        $rt2Concurrent = $this->createMock(RefreshToken::class);
        $rt2Concurrent->method('getId')->willReturn('rt-000-concurrent');
        $at2Concurrent = $this->createMock(AccessToken::class);
        $at2Concurrent->method('getId')->willReturn('at-000-concurrent');

        $rtCall = 0;
        $atCall = 0;

        $makeRepo = function (string $label, string $entityType, Closure $batchProvider) use (&$events): RDBRepository {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('where')->willReturnSelf();
            $sb->method('join')->willReturnSelf();
            $sb->method('order')->willReturnSelf();
            $sb->method('limit')->willReturnSelf();
            $sb->method('forUpdate')->willReturnCallback(function () use (&$events, $label, $sb): RDBSelectBuilder {
                $events[] = $label;

                return $sb;
            });
            $sb->method('find')->willReturnCallback($batchProvider);

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('select')->willReturn($sb);

            return $repo;
        };

        $acRepo = $makeRepo('AC', AuthorizationCode::ENTITY_TYPE, static fn (): EntityCollection => new EntityCollection([], AuthorizationCode::ENTITY_TYPE));
        $rtRepo = $makeRepo('RT', RefreshToken::ENTITY_TYPE, static function () use (&$rtCall, $rt1, $rt2Concurrent): EntityCollection {
            $rtCall++;

            return match ($rtCall) {
                1 => new EntityCollection([$rt1], RefreshToken::ENTITY_TYPE),
                2 => new EntityCollection([$rt2Concurrent], RefreshToken::ENTITY_TYPE),
                default => new EntityCollection([], RefreshToken::ENTITY_TYPE),
            };
        });
        $atRepo = $makeRepo('AT', AccessToken::ENTITY_TYPE, static function () use (&$atCall, $at2Concurrent): EntityCollection {
            $atCall++;

            return match ($atCall) {
                1 => new EntityCollection([$at2Concurrent], AccessToken::ENTITY_TYPE),
                default => new EntityCollection([], AccessToken::ENTITY_TYPE),
            };
        });

        $globalUserSb = $this->createMock(RDBSelectBuilder::class);
        $globalUserSb->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));
        $globalUserRepo = $this->createMock(RDBRepository::class);
        $globalUserRepo->method('clone')->willReturnCallback(static function (\Espo\ORM\Query\Select $q) use (&$events, $globalUserSb): RDBSelectBuilder {
            if ($q->isForUpdate()) {
                $events[] = 'User';
            }

            return $globalUserSb;
        });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $savedIds = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $globalUserRepo],
            [AuthorizationCode::class, $acRepo],
            [RefreshToken::class, $rtRepo],
            [AccessToken::class, $atRepo],
        ]);
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$savedIds): void {
            $savedIds[] = $e->getId();
        });

        $service = new RevokeService($em);
        $service->revoke(new RevokeParams());

        $this->assertContains('rt-000-concurrent', $savedIds, 'QA HIGH-1: Global revoke must also run RT verification sweep to catch concurrently rotated RT2.');
        $this->assertContains('at-000-concurrent', $savedIds);

        // Verify ZERO AT -> RT back-edge across single-user mode as well!
        $singleEvents = [];
        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('where')->willReturnSelf();
        $userSb->method('order')->willReturnSelf();
        $userSb->method('forUpdate')->willReturnCallback(static function () use (&$singleEvents, $userSb): RDBSelectBuilder {
            $singleEvents[] = 'User';

            return $userSb;
        });
        $userSb->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->willReturn($userSb);

        $makeSingleRepo = function (string $label, string $entityType) use (&$singleEvents): RDBRepository {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('where')->willReturnSelf();
            $sb->method('order')->willReturnSelf();
            $sb->method('limit')->willReturnSelf();
            $sb->method('forUpdate')->willReturnCallback(static function () use (&$singleEvents, $label, $sb): RDBSelectBuilder {
                $singleEvents[] = $label;

                return $sb;
            });
            $sb->method('find')->willReturn(new EntityCollection([], $entityType));
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('select')->willReturn($sb);

            return $repo;
        };

        $emSingle = $this->createMock(EntityManager::class);
        $emSingle->method('getTransactionManager')->willReturn($txManager);
        $emSingle->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [AuthorizationCode::class, $makeSingleRepo('AC', AuthorizationCode::ENTITY_TYPE)],
            [RefreshToken::class, $makeSingleRepo('RT', RefreshToken::ENTITY_TYPE)],
            [AccessToken::class, $makeSingleRepo('AT', AccessToken::ENTITY_TYPE)],
        ]);

        (new RevokeService($emSingle))->revoke(new RevokeParams(userId: 'u-1'));

        $firstAtIdx = array_search('AT', $singleEvents, true);
        $lastRtIdx = max(array_keys($singleEvents, 'RT', true) ?: [-1]);

        $this->assertNotFalse($firstAtIdx);
        $this->assertLessThan(
            $firstAtIdx,
            $lastRtIdx,
            'QA HIGH-1: All RefreshToken FOR UPDATE sweeps must finish BEFORE the first AccessToken FOR UPDATE (zero AT -> RT back-edge). Actual order: ' . implode(' -> ', $singleEvents)
        );
    }

    public function testAuthorizeCompleteRejectsPasswordVersionDriftOrRevokedAuthTokenAndRevokeAllRunsInSingleTxWithUserForUpdate(): void
    {
        // Part A: authorizeComplete() rejects when locked User.passwordVersion changed concurrently.
        $sessionUser = $this->createMock(User::class);
        $sessionUser->method('getId')->willReturn('u-1');
        $sessionUser->method('isActive')->willReturn(true);
        $sessionUser->method('isRegular')->willReturn(true);
        $sessionUser->method('getType')->willReturn(User::TYPE_REGULAR);
        $sessionUser->method('has')->willReturnCallback(static fn (string $k): bool => $k === User::FIELD_PASSWORD_VERSION);
        $sessionUser->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            User::FIELD_PASSWORD_VERSION => 'ver-1',
            User::ATTR_AUTH_TOKEN_ID => 'tok-1',
            default => null,
        });

        $lockedUserDrift = $this->createMock(User::class);
        $lockedUserDrift->method('getId')->willReturn('u-1');
        $lockedUserDrift->method('isActive')->willReturn(true);
        $lockedUserDrift->method('isRegular')->willReturn(true);
        $lockedUserDrift->method('getType')->willReturn(User::TYPE_REGULAR);
        $lockedUserDrift->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            Attribute::DELETED => false,
            User::FIELD_PASSWORD_VERSION => 'ver-2-changed',
            default => null,
        });

        $userLockSb = $this->createMock(RDBSelectBuilder::class);
        $userLockSb->method('where')->willReturnSelf();
        $userLockSb->method('forShare')->willReturnSelf();
        $userLockSb->method('findOne')->willReturn($lockedUserDrift);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->willReturn($userLockSb);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
        ]);

        $clientEntity = $this->createMock(ClientEntityInterface::class);
        $clientEntity->method('getIdentifier')->willReturn('cid-1');
        $authRequest = new AuthorizationRequest();
        $authRequest->setClient($clientEntity);
        $authRequest->setRedirectUri('https://app.example.com/cb');
        $authRequest->setScopes([]);

        $storage = $this->createMock(AuthorizationRequestStorage::class);
        $storage->method('get')->with('cid-1')->willReturn($authRequest);

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('getUser')->willReturn($sessionUser);

        $scopeSorter = $this->createMock(ScopeSorter::class);
        $scopeSorter->method('sort')->willReturn([]);

        $userValidation = $this->createMock(UserValidation::class);

        $authServer = $this->createMock(AuthorizationServer::class);
        $authServer->method('completeAuthorizationRequest')->willReturn((new Response())->withStatus(200));

        $serverFactory = $this->createMock(AuthorizationServerFactory::class);
        $serverFactory->method('create')->willReturn($authServer);

        $authService = new AuthorizationService(
            $serverFactory,
            $appState,
            $storage,
            $scopeSorter,
            $this->createMock(ClientRepository::class),
            $userValidation,
            $this->createMock(ScopeValidator::class),
            $em,
        );

        $respDrift = $authService->authorizeComplete('cid-1', new Response(), true, []);
        $this->assertNotSame(200, $respDrift->getStatusCode(), 'QA HIGH-3: authorizeComplete() must reject when locked User.passwordVersion changed.');
        $this->assertGreaterThanOrEqual(300, $respDrift->getStatusCode());

        // Part B: authorizeComplete() rejects when current session AuthToken is inactivated under FOR SHARE.
        $lockEvents = [];
        $lockedUserSameVer = $this->createMock(User::class);
        $lockedUserSameVer->method('getId')->willReturn('u-1');
        $lockedUserSameVer->method('isActive')->willReturn(true);
        $lockedUserSameVer->method('isRegular')->willReturn(true);
        $lockedUserSameVer->method('getType')->willReturn(User::TYPE_REGULAR);
        $lockedUserSameVer->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            Attribute::DELETED => false,
            User::FIELD_PASSWORD_VERSION => 'ver-1',
            default => null,
        });

        $userLockSb2 = $this->createMock(RDBSelectBuilder::class);
        $userLockSb2->method('where')->willReturnSelf();
        $userLockSb2->method('forShare')->willReturnCallback(static function () use (&$lockEvents, $userLockSb2): RDBSelectBuilder {
            $lockEvents[] = 'User:FOR_SHARE';

            return $userLockSb2;
        });
        $userLockSb2->method('findOne')->willReturn($lockedUserSameVer);
        $userRepo2 = $this->createMock(RDBRepository::class);
        $userRepo2->method('select')->willReturn($userLockSb2);

        $inactiveAuthToken = $this->createMock(AuthToken::class);
        $inactiveAuthToken->method('isActive')->willReturn(false);
        $inactiveAuthToken->method('getUserId')->willReturn('u-1');

        $authTokenSb = $this->createMock(RDBSelectBuilder::class);
        $authTokenSb->method('where')->willReturnSelf();
        $authTokenSb->method('forShare')->willReturnCallback(static function () use (&$lockEvents, $authTokenSb): RDBSelectBuilder {
            $lockEvents[] = 'AuthToken:FOR_SHARE';

            return $authTokenSb;
        });
        $authTokenSb->method('findOne')->willReturn($inactiveAuthToken);
        $authTokenRepo = $this->createMock(RDBRepository::class);
        $authTokenRepo->method('select')->willReturn($authTokenSb);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($txManager);
        $em2->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo2],
            [AuthToken::class, $authTokenRepo],
        ]);

        $authServer2 = $this->createMock(AuthorizationServer::class);
        $authServer2->expects($this->never())->method('completeAuthorizationRequest');
        $serverFactory2 = $this->createMock(AuthorizationServerFactory::class);
        $serverFactory2->method('create')->willReturn($authServer2);

        $authService2 = new AuthorizationService(
            $serverFactory2,
            $appState,
            $storage,
            $scopeSorter,
            $this->createMock(ClientRepository::class),
            $userValidation,
            $this->createMock(ScopeValidator::class),
            $em2,
        );

        $authService2->authorizeComplete('cid-1', new Response(), true, []);
        $this->assertSame(['User:FOR_SHARE', 'AuthToken:FOR_SHARE'], $lockEvents, 'QA HIGH-3: authorizeComplete() must lock User FOR SHARE then AuthToken FOR SHARE.');

        // Part C: RevokeAuthenticationTokensService wraps revokeAll() in TransactionManager::run() with User FOR UPDATE.
        $revokeEvents = [];
        $authTokenManager = $this->createMock(AuthTokenManager::class);
        $authTokenManager->expects($this->once())->method('inactivateAllForUser')->with('u-1')->willReturnCallback(
            static function () use (&$revokeEvents): void {
                $revokeEvents[] = 'inactivate_auth_tokens';
            }
        );

        $oauthRevoke = $this->createMock(RevokeService::class);
        $oauthRevoke->expects($this->once())->method('revoke')->willReturnCallback(
            static function () use (&$revokeEvents): void {
                $revokeEvents[] = 'revoke_oauth';
            }
        );

        $revokeAllSvc = new RevokeAuthenticationTokensService($authTokenManager, $oauthRevoke);
        $this->assertInstanceOf(
            EntityManagerAware::class,
            $revokeAllSvc,
            'QA HIGH-3: RevokeAuthenticationTokensService must implement Di\\EntityManagerAware (preserving 2-arg constructor BC).'
        );

        $userForUpdateSb = $this->createMock(RDBSelectBuilder::class);
        $userForUpdateSb->method('where')->willReturnSelf();
        $userForUpdateSb->method('forUpdate')->willReturnCallback(static function () use (&$revokeEvents, $userForUpdateSb): RDBSelectBuilder {
            $revokeEvents[] = 'user_for_update';

            return $userForUpdateSb;
        });
        $userForUpdateSb->method('findOne')->willReturn(null);
        $userForUpdateRepo = $this->createMock(RDBRepository::class);
        $userForUpdateRepo->method('select')->willReturn($userForUpdateSb);
        $userForUpdateRepo->method('clone')->willReturnCallback(static function (\Espo\ORM\Query\Select $query) use (&$revokeEvents, $userForUpdateSb): RDBSelectBuilder {
            if ($query->isForUpdate()) {
                $revokeEvents[] = 'user_for_update';
            }

            return $userForUpdateSb;
        });

        $txRevoke = $this->createMock(TransactionManager::class);
        $txRevoke->expects($this->once())->method('run')->willReturnCallback(static function (Closure $fn) use (&$revokeEvents): mixed {
            $revokeEvents[] = 'tx:start';
            $res = $fn();
            $revokeEvents[] = 'tx:commit';

            return $res;
        });

        $emRevoke = $this->createMock(EntityManager::class);
        $emRevoke->method('getTransactionManager')->willReturn($txRevoke);
        $emRevoke->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userForUpdateRepo);

        $revokeAllSvc->setEntityManager($emRevoke);
        $revokeAllSvc->revokeAll('u-1');

        $this->assertSame(
            ['tx:start', 'user_for_update', 'inactivate_auth_tokens', 'revoke_oauth', 'tx:commit'],
            $revokeEvents,
            'QA HIGH-3: RevokeAuthenticationTokensService::revokeAll() must run atomically in TransactionManager::run() with User FOR UPDATE first.'
        );
    }

    public function testGenerateAndSendNewPasswordReleasesLocksBeforeSmtpRejectsInternalOnlySmtpAndRejectsZeroActivePortalUser(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(true);

        // Case 1: Only internalSmtpServer configured (hasSystemSmtp() === false) -> MUST throw Forbidden before DB write!
        $u1 = $this->createMock(User::class);
        $u1->method('getId')->willReturn('u-int');
        $u1->method('isActive')->willReturn(true);
        $u1->method('isApi')->willReturn(false);
        $u1->method('isSuperAdmin')->willReturn(false);
        $u1->method('isSystem')->willReturn(false);
        $u1->method('getEmailAddress')->willReturn('u1@example.com');

        $recSvc1 = $this->createMock(RecordService::class);
        $recSvc1->method('getEntity')->with('u-int')->willReturn($u1);
        $svcContainer1 = $this->createMock(ServiceContainer::class);
        $svcContainer1->method('getByClass')->with(User::class)->willReturn($recSvc1);

        $configInternalOnly = $this->createMock(Config::class);
        $configInternalOnly->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'internalSmtpServer' ? 'smtp.internal.local' : null);

        $emailSenderNoSys = $this->createMock(EmailSender::class);
        $emailSenderNoSys->method('hasSystemSmtp')->willReturn(false);

        $em1 = $this->createMock(EntityManager::class);
        $em1->expects($this->never())->method('saveEntity');

        $pwSvc1 = $this->createPasswordService($em1, $admin, $acl, $svcContainer1, $this->createMock(Sender::class), $configInternalOnly, $emailSenderNoSys);

        $caughtInternalForbidden = false;

        try {
            $pwSvc1->generateAndSendNewPasswordForUser('u-int');
        } catch (Forbidden) {
            $caughtInternalForbidden = true;
        }

        $this->assertTrue(
            $caughtInternalForbidden,
            'QA MEDIUM-1: generateAndSendNewPasswordForUser() must reject internalSmtpServer-only config with Forbidden instead of silently skipping Sender::sendPassword().'
        );

        // Case 2: Portal user with 0 active portals -> MUST throw Forbidden BEFORE savePassword() / revokeAll() / sendPassword()!
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isActive')->willReturn(true);
        $portalUser->method('isApi')->willReturn(false);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isSystem')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getEmailAddress')->willReturn('portal@example.com');
        $portalUser->method('get')->willReturnCallback(static fn (string $k): mixed => $k === Attribute::DELETED ? false : null);

        $recSvc2 = $this->createMock(RecordService::class);
        $recSvc2->method('getEntity')->with('u-portal')->willReturn($portalUser);
        $svcContainer2 = $this->createMock(ServiceContainer::class);
        $svcContainer2->method('getByClass')->with(User::class)->willReturn($recSvc2);

        $userLockSb2 = $this->createMock(RDBSelectBuilder::class);
        $userLockSb2->method('where')->willReturnSelf();
        $userLockSb2->method('forUpdate')->willReturnSelf();
        $userLockSb2->method('findOne')->willReturn($portalUser);
        $userRepo2 = $this->createMock(RDBRepository::class);
        $userRepo2->method('select')->willReturn($userLockSb2);
        $userRepo2->method('getById')->with('u-portal')->willReturn($portalUser);

        $portalSb = $this->createMock(RDBSelectBuilder::class);
        $portalSb->method('distinct')->willReturnSelf();
        $portalSb->method('join')->willReturnSelf();
        $portalSb->method('where')->willReturnSelf();
        $portalSb->method('findOne')->willReturn(null);
        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->method('distinct')->willReturn($portalSb);
        $portalRepo->method('select')->willReturn($portalSb);

        $tx2 = $this->createMock(TransactionManager::class);
        $tx2->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($tx2);
        $em2->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo2],
            [Portal::class, $portalRepo],
        ]);
        $em2->expects($this->never())->method('saveEntity');

        $sender2 = $this->createMock(Sender::class);
        $sender2->expects($this->never())->method('sendPassword');

        $pwSvc2 = $this->createPasswordService($em2, $admin, $acl, $svcContainer2, $sender2);

        $caughtPortalForbidden = false;

        try {
            $pwSvc2->generateAndSendNewPasswordForUser('u-portal');
        } catch (Forbidden) {
            $caughtPortalForbidden = true;
        }

        $this->assertTrue(
            $caughtPortalForbidden,
            'QA MEDIUM-1: Portal user with 0 active portals must throw Forbidden BEFORE mutating password/tokens.'
        );

        // Case 3: Normal active user -> TransactionManager::run() MUST commit (releasing FOR UPDATE locks) BEFORE Sender::sendPassword()!
        $events = [];
        $activeUser = $this->createMock(User::class);
        $activeUser->method('getId')->willReturn('u-ok');
        $activeUser->method('isActive')->willReturn(true);
        $activeUser->method('isApi')->willReturn(false);
        $activeUser->method('isSuperAdmin')->willReturn(false);
        $activeUser->method('isSystem')->willReturn(false);
        $activeUser->method('isPortal')->willReturn(false);
        $activeUser->method('getEmailAddress')->willReturn('ok@example.com');
        $activeUser->method('get')->willReturnCallback(static fn (string $k): mixed => $k === Attribute::DELETED ? false : null);

        $recSvc3 = $this->createMock(RecordService::class);
        $recSvc3->method('getEntity')->with('u-ok')->willReturn($activeUser);
        $svcContainer3 = $this->createMock(ServiceContainer::class);
        $svcContainer3->method('getByClass')->with(User::class)->willReturn($recSvc3);

        $userLockSb3 = $this->createMock(RDBSelectBuilder::class);
        $userLockSb3->method('where')->willReturnSelf();
        $userLockSb3->method('forUpdate')->willReturnSelf();
        $userLockSb3->method('findOne')->willReturn($activeUser);
        $userRepo3 = $this->createMock(RDBRepository::class);
        $userRepo3->method('select')->willReturn($userLockSb3);
        $userRepo3->method('getById')->with('u-ok')->willReturn($activeUser);

        $tx3 = $this->createMock(TransactionManager::class);
        $tx3->method('isStarted')->willReturn(false);
        $tx3->method('run')->willReturnCallback(static function (Closure $fn) use (&$events): mixed {
            $events[] = 'tx:start';
            $res = $fn();
            $events[] = 'tx:commit';

            return $res;
        });

        $em3 = $this->createMock(EntityManager::class);
        $em3->method('getTransactionManager')->willReturn($tx3);
        $em3->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo3);
        $em3->method('saveEntity')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'save_password';
        });

        $sender3 = $this->createMock(Sender::class);
        $sender3->expects($this->once())->method('sendPassword')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'send_password';
        });

        $pwSvc3 = $this->createPasswordService($em3, $admin, $acl, $svcContainer3, $sender3);
        $pwSvc3->generateAndSendNewPasswordForUser('u-ok');

        $this->assertSame(
            ['tx:start', 'save_password', 'tx:commit', 'send_password'],
            $events,
            'QA MEDIUM-1: generateAndSendNewPasswordForUser() must commit DB tx and release FOR UPDATE locks BEFORE synchronous external SMTP sendPassword().'
        );
    }

    public function testUpcomingServiceCustomAccessCheckerAvoidsDeepOffsetCoordinateMismatchAndNeverErasesEarlierPagesToZero(): void
    {
        // Part A: Custom restricting accessCheckerClassName with 150 SQL rows where 15 of first 115 fail tryCheck().
        $totalRows = 150;
        $allSqlRows = [];
        $entities = [];
        $deniedIds = [];

        for ($i = 1; $i <= $totalRows; $i++) {
            $id = sprintf('cust-%04d', $i);
            $allSqlRows[] = ['entityType' => 'CustomActivity', 'id' => $id];

            $m = $this->createMock(CoreEntity::class);
            $m->method('getId')->willReturn($id);
            $m->method('hasLinkParentField')->willReturn(false);
            $entities[$id] = $m;

            if ($i <= 15) {
                $deniedIds[$id] = true;
            }
        }

        $svcCustom = $this->createUpcomingService(
            entityType: 'CustomActivity',
            allSqlRows: $allSqlRows,
            entities: $entities,
            tryCheckFn: static fn (mixed $e): bool => !$e instanceof Entity || !isset($deniedIds[$e->getId()]),
            customAccessChecker: 'Espo\\Custom\\Classes\\Acl\\CustomActivity\\AccessChecker',
        );

        $page100 = $svcCustom->get('u-1', new UpcomingParams(offset: 100, maxSize: 20, futureDays: 3, entityTypeList: ['CustomActivity']));
        $ids100 = [];
        foreach ($page100->getCollection() as $e) {
            $ids100[] = $e->getId();
        }

        $page120 = $svcCustom->get('u-1', new UpcomingParams(offset: 120, maxSize: 20, futureDays: 3, entityTypeList: ['CustomActivity']));
        $ids120 = [];
        foreach ($page120->getCollection() as $e) {
            $ids120[] = $e->getId();
        }

        $overlap = array_values(array_intersect($ids100, $ids120));
        $this->assertSame(
            [],
            $overlap,
            'Auditor f3cd9a71 HIGH: offset=100 -> offset=120 must NOT switch to pre-ACL SQL offset and duplicate 15 rows under a custom restricting accessChecker.'
        );
        $this->assertSame('cust-0116', $ids100[0] ?? null);
        $this->assertSame('cust-0136', $ids120[0] ?? null);
        $this->assertCount(15, $ids120);

        // Part A2: maxSize=0 with custom accessChecker and 300 rows (rows 1..20 readable, rows 21..300 denied) must NOT leak raw 300!
        $rows300 = [];
        $ent300 = [];
        for ($i = 1; $i <= 300; $i++) {
            $id = sprintf('c300-%04d', $i);
            $rows300[] = ['entityType' => 'CustomActivity', 'id' => $id];
            $m = $this->createMock(CoreEntity::class);
            $m->method('getId')->willReturn($id);
            $m->method('hasLinkParentField')->willReturn(false);
            $ent300[$id] = $m;
        }
        $svcCustom300 = $this->createUpcomingService(
            entityType: 'CustomActivity',
            allSqlRows: $rows300,
            entities: $ent300,
            tryCheckFn: static fn (mixed $e): bool => !$e instanceof Entity || (int) substr($e->getId(), 5) <= 20,
            customAccessChecker: 'Espo\\Custom\\Classes\\Acl\\CustomActivity\\AccessChecker',
        );
        $zeroCustom = $svcCustom300->get('u-1', new UpcomingParams(offset: 0, maxSize: 0, futureDays: 3, entityTypeList: ['CustomActivity']));
        $this->assertNotSame(
            300,
            $zeroCustom->getTotal(),
            'Auditor f3cd9a71 HIGH: maxSize=0 with custom accessChecker must not short-circuit at page 0 and leak unverified totalCount=300.'
        );

        // Part B: Standard Meeting deep offset (offset=120 > 100) where tail slice rows 121..140 are all denied/deleted ->
        // must NOT erase earlier readable pages by returning total=0 (must return TOTAL_HAS_NO_MORE = -2).
        $rows140 = [];
        $ent140 = [];
        for ($i = 1; $i <= 140; $i++) {
            $id = sprintf('m-%04d', $i);
            $rows140[] = ['entityType' => Meeting::ENTITY_TYPE, 'id' => $id];
            $m = $this->createMock(CoreEntity::class);
            $m->method('getId')->willReturn($id);
            $m->method('hasLinkParentField')->willReturn(false);
            $ent140[$id] = $m;
        }
        $svcMeeting = $this->createUpcomingService(
            entityType: Meeting::ENTITY_TYPE,
            allSqlRows: $rows140,
            entities: $ent140,
            tryCheckFn: static fn (mixed $e): bool => !$e instanceof Entity || (int) substr($e->getId(), 2) <= 120,
            customAccessChecker: null,
        );
        $tailDenied = $svcMeeting->get('u-1', new UpcomingParams(offset: 120, maxSize: 20, futureDays: 3, entityTypeList: [Meeting::ENTITY_TYPE]));
        $this->assertCount(0, $tailDenied->getCollection());
        $this->assertSame(
            RecordCollection::TOTAL_HAS_NO_MORE,
            $tailDenied->getTotal(),
            'Auditor f3cd9a71 HIGH: Deep-offset slice with all-denied rows must return TOTAL_HAS_NO_MORE (-2), never total=0.'
        );
    }

    private function createPasswordService(
        EntityManager $em,
        User $currentUser,
        Acl $acl,
        ServiceContainer $svcContainer,
        Sender $sender,
        ?Config $config = null,
        ?EmailSender $emailSender = null,
    ): PasswordService {
        $config ??= $this->createMock(Config::class);

        if ($emailSender === null) {
            $emailSender = $this->createMock(EmailSender::class);
            $emailSender->method('hasSystemSmtp')->willReturn(true);
        }

        $generator = $this->createMock(PasswordGenerator::class);
        $generator->method('generate')->willReturn('TempPass!999');

        $pwHash = $this->createMock(PasswordHash::class);
        $pwHash->method('hash')->willReturn('hashed');

        $validation = $this->createMock(FieldValidationManager::class);
        $validation->method('check')->willReturn(true);

        $checker = $this->createMock(Checker::class);
        $checker->method('checkStrength')->willReturn(true);

        $authMethodProvider = $this->createMock(AuthenticationMethodProvider::class);
        $authMethodProvider->method('get')->willReturn(EspoLogin::NAME);

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('isPortal')->willReturn(false);

        return new PasswordService(
            $currentUser,
            $svcContainer,
            $emailSender,
            $config,
            $generator,
            $sender,
            $pwHash,
            $em,
            $this->createMock(RecoveryService::class),
            $validation,
            $checker,
            $authMethodProvider,
            $appState,
            $this->createMock(RevokeAuthenticationTokensService::class),
            $acl,
        );
    }

    /**
     * @param list<array{entityType: string, id: string}> $allSqlRows
     * @param array<string, CoreEntity> $entities
     * @param Closure(mixed): bool $tryCheckFn
     */
    private function createUpcomingService(
        string $entityType,
        array $allSqlRows,
        array $entities,
        Closure $tryCheckFn,
        ?string $customAccessChecker,
    ): UpcomingService {
        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('u-1');

        $targetSelect = $this->createMock(SelectBuilder::class);
        $targetSelect->method('from')->willReturnSelf();
        $targetSelect->method('forUser')->willReturnSelf();
        $targetSelect->method('withBoolFilter')->willReturnSelf();
        $targetSelect->method('withPrimaryFilter')->willReturnSelf();
        $targetSelect->method('build')->willReturn(Select::fromRaw(['from' => $entityType]));

        $callerSelect = $this->createMock(SelectBuilder::class);
        $callerSelect->method('from')->willReturnSelf();
        $callerSelect->method('clone')->willReturnSelf();
        $callerSelect->method('withStrictAccessControl')->willReturnSelf();
        $callerSelect->method('buildQueryBuilder')->willReturnCallback(
            static fn (): OrmSelectBuilder => (new OrmSelectBuilder())->from($entityType)
        );

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturnCallback(static function () use ($targetSelect, $callerSelect): SelectBuilder {
            static $i = 0;

            return ($i++ % 2 === 0) ? $targetSelect : $callerSelect;
        });

        $curOffset = 0;
        $curLimit = 10;
        $unionBuilder = $this->createMock(UnionBuilder::class);
        $unionBuilder->method('query')->willReturnSelf();
        $unionBuilder->method('order')->willReturnSelf();
        $unionBuilder->method('limit')->willReturnCallback(
            static function (int $offset, ?int $limit) use (&$curOffset, &$curLimit, $unionBuilder): UnionBuilder {
                $curOffset = $offset;
                $curLimit = $limit ?? 100;

                return $unionBuilder;
            }
        );
        $unionBuilder->method('build')->willReturnCallback(
            static function () use (&$curOffset, &$curLimit, $entityType): Union {
                return Union::fromRaw([
                    'queries' => [Select::fromRaw(['from' => $entityType])],
                    'offset' => $curOffset,
                    'limit' => $curLimit,
                ]);
            }
        );

        $countSb = $this->createMock(OrmSelectBuilder::class);
        $countSb->method('fromQuery')->willReturnSelf();
        $countSb->method('select')->willReturnSelf();
        $countSb->method('build')->willReturn(Select::fromRaw(['from' => $entityType]));

        $ormQb = $this->createMock(OrmQueryBuilder::class);
        $ormQb->method('union')->willReturn($unionBuilder);
        $ormQb->method('select')->willReturn($countSb);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(
            function (object $query) use ($allSqlRows): PDOStatement {
                $sth = $this->createMock(PDOStatement::class);

                if ($query instanceof Select) {
                    $sth->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(['count' => count($allSqlRows)]);

                    return $sth;
                }

                if ($query instanceof Union) {
                    $raw = $query->getRaw();
                    $slice = array_slice($allSqlRows, (int) ($raw['offset'] ?? 0), (int) ($raw['limit'] ?? 10));
                    $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn($slice);

                    return $sth;
                }

                return $sth;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): mixed => $type === User::ENTITY_TYPE ? $targetUser : ($entities[$id] ?? null)
        );
        $em->method('getQueryBuilder')->willReturn($ormQb);
        $em->method('getQueryExecutor')->willReturn($executor);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback($tryCheckFn);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $path): mixed => match ($path) {
            ['scopes', $entityType, 'activity'] => true,
            ['entityDefs', $entityType, 'fields', 'dateStart'] => ['type' => 'datetime'],
            ['entityDefs', $entityType, 'fields', 'dateEnd'] => ['type' => 'datetime'],
            ['aclDefs', $entityType, 'accessCheckerClassName'] => $customAccessChecker,
            default => null,
        });

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->willReturn($this->createMock(RecordService::class));

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn([$entityType]);

        $converter = $this->createMock(WhereConverter::class);
        $converter->method('convert')->willReturn(WhereClause::fromRaw([]));
        $wcf = $this->createMock(WhereConverterFactory::class);
        $wcf->method('create')->willReturn($converter);

        return new UpcomingService(
            $wcf,
            $sbf,
            $config,
            $metadata,
            $acl,
            $em,
            $serviceContainer,
            $this->createMock(ApplicationConfig::class),
        );
    }
}
