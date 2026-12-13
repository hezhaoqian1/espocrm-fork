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

namespace tests\unit\Espo\Tools\OAuthServer;

use DateInterval;
use Espo\Core\Acl\Scope;
use Espo\Core\AclManager;
use Espo\Core\ApplicationState;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\OAuthServer\AuthorizationService;
use Espo\Tools\OAuthServer\Entities\AuthorizationCode;
use Espo\Tools\OAuthServer\Entities\Client;
use Espo\Tools\OAuthServer\Entities\RefreshToken;
use Espo\Tools\OAuthServer\League\AuthorizationRequestStorage;
use Espo\Tools\OAuthServer\League\AuthorizationServerFactory;
use Espo\Tools\OAuthServer\League\ConfigDataProvider;
use Espo\Tools\OAuthServer\League\Entities\ClientEntity;
use Espo\Tools\OAuthServer\League\Entities\ScopeEntity;
use Espo\Tools\OAuthServer\League\Repositories\AccessTokenRepository;
use Espo\Tools\OAuthServer\League\Repositories\AuthCodeRepository;
use Espo\Tools\OAuthServer\League\Repositories\ClientRepository as LeagueClientRepository;
use Espo\Tools\OAuthServer\League\Repositories\RefreshTokenRepository;
use Espo\Tools\OAuthServer\League\Repositories\ScopeRepository;
use Espo\Tools\OAuthServer\Repository\AuthorizationCodeRepository as AuthorizationCodeRepositoryInternal;
use Espo\Tools\OAuthServer\Repository\ClientRepository as ClientRepositoryInternal;
use Espo\Tools\OAuthServer\Repository\RefreshTokenRepository as RefreshTokenRepositoryInternal;
use Espo\Tools\OAuthServer\Scope\ScopeSorter;
use Espo\Tools\OAuthServer\Scope\ScopeValidator;
use Espo\Tools\OAuthServer\Scope\UserAvailableScopesFilter;
use Espo\Tools\OAuthServer\UserValidation;
use Espo\Tools\OAuthServer\Utils\CryptKeyProvider;
use Espo\Tools\OAuthServer\Utils\IdentifierHasher;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AbstractGrant;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionProperty;
use Slim\Psr7\Response;

class OAuthServerHardeningTest extends TestCase
{
    public function testTokenWrapsRespondToAccessTokenRequestInTransactionAndCommitsOnSuccess(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('commit')->willReturn(true);
        $pdo->expects($this->never())->method('rollBack');

        $transactionManager = new TransactionManager(
            $pdo,
            $this->createMock(MysqlQueryComposer::class),
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);

        $request = $this->createMock(ServerRequestInterface::class);
        $inputResponse = new Response();
        $expectedResponse = (new Response())->withStatus(200);

        $levelInsideGrant = null;

        $authServer = $this->createMock(AuthorizationServer::class);
        $authServer->expects($this->once())
            ->method('respondToAccessTokenRequest')
            ->with($request, $inputResponse)
            ->willReturnCallback(
                function () use ($transactionManager, $expectedResponse, &$levelInsideGrant): ResponseInterface {
                    $levelInsideGrant = $transactionManager->getLevel();

                    return $expectedResponse;
                }
            );

        $service = $this->createAuthorizationService($authServer, $entityManager);

        $actualResponse = $service->token($request, $inputResponse);

        $this->assertSame($expectedResponse, $actualResponse);
        $this->assertSame(1, $levelInsideGrant);
        $this->assertSame(0, $transactionManager->getLevel());
    }

    public function testTokenRollsBackTransactionAndReturnsOAuthErrorResponseOnException(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdo->expects($this->never())->method('commit');
        $pdo->expects($this->once())->method('rollBack')->willReturn(true);

        $transactionManager = new TransactionManager(
            $pdo,
            $this->createMock(MysqlQueryComposer::class),
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);

        $request = $this->createMock(ServerRequestInterface::class);
        $inputResponse = new Response();

        $levelInsideGrant = null;

        $authServer = $this->createMock(AuthorizationServer::class);
        $authServer->expects($this->once())
            ->method('respondToAccessTokenRequest')
            ->with($request, $inputResponse)
            ->willReturnCallback(
                function () use ($transactionManager, &$levelInsideGrant): ResponseInterface {
                    $levelInsideGrant = $transactionManager->getLevel();

                    throw OAuthServerException::invalidGrant(
                        'Authorization code has already been used or revoked.'
                    );
                }
            );

        $service = $this->createAuthorizationService($authServer, $entityManager);

        $result = $service->token($request, $inputResponse);

        $this->assertSame(1, $levelInsideGrant);
        $this->assertSame(0, $transactionManager->getLevel());
        $this->assertSame(400, $result->getStatusCode());

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $result->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('invalid_grant', $decoded['error'] ?? null);
        $this->assertSame('Authorization code has already been used or revoked.', $decoded['hint'] ?? null);
    }

    public function testAuthCodeRevokeSucceedsOnSingleUpdatedRow(): void
    {
        $hasher = new IdentifierHasher();
        $codeId = 'auth-code-plain-id';
        $expectedHash = $hasher->hash($codeId);

        $sth = $this->createMock(PDOStatement::class);
        $sth->expects($this->once())->method('rowCount')->willReturn(1);

        $capturedQuery = null;

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use ($sth, &$capturedQuery): PDOStatement {
                $capturedQuery = $query;

                return $sth;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $repo = new AuthCodeRepository(
            $entityManager,
            $this->createMock(AuthorizationCodeRepositoryInternal::class),
            $this->createMock(ClientRepositoryInternal::class),
            $hasher,
        );

        $repo->revokeAuthCode($codeId);

        $this->assertInstanceOf(Update::class, $capturedQuery);
        $this->assertSame(AuthorizationCode::ENTITY_TYPE, $capturedQuery->getIn());

        $set = $capturedQuery->getSet();
        $this->assertSame(AuthorizationCode::STATUS_REVOKED, $set[AuthorizationCode::FIELD_STATUS] ?? null);
        $this->assertIsString($set[Field::MODIFIED_AT] ?? null);

        $where = $capturedQuery->getWhere()?->getRaw();
        $this->assertSame([
            AuthorizationCode::FIELD_HASH => $expectedHash,
            AuthorizationCode::FIELD_STATUS => AuthorizationCode::STATUS_ACTIVE,
            Attribute::DELETED => false,
        ], $where);
    }

    public function testAuthCodeRevokeThrowsInvalidGrantOnZeroUpdatedRows(): void
    {
        $sth = $this->createMock(PDOStatement::class);
        $sth->expects($this->once())->method('rowCount')->willReturn(0);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())->method('execute')->willReturn($sth);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $repo = new AuthCodeRepository(
            $entityManager,
            $this->createMock(AuthorizationCodeRepositoryInternal::class),
            $this->createMock(ClientRepositoryInternal::class),
            new IdentifierHasher(),
        );

        try {
            $repo->revokeAuthCode('replayed-code-id');
            $this->fail('Expected OAuthServerException was not thrown.');
        } catch (OAuthServerException $e) {
            $this->assertSame('invalid_grant', $e->getErrorType());
            $this->assertSame(400, $e->getHttpStatusCode());
            $this->assertSame('Authorization code has already been used or revoked.', $e->getHint());
        }
    }

    public function testAuthCodeIsRevokedUsesForUpdateWhenInTransaction(): void
    {
        $hasher = new IdentifierHasher();
        $codeId = 'tx-auth-code';
        $expectedHash = $hasher->hash($codeId);

        $activeEntity = $this->createMock(AuthorizationCode::class);
        $activeEntity->method('isActive')->willReturn(true);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('where')
            ->with([
                AuthorizationCode::FIELD_HASH => $expectedHash,
                AuthorizationCode::FIELD_STATUS => AuthorizationCode::STATUS_ACTIVE,
            ])
            ->willReturnSelf();
        $selectBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('findOne')->willReturn($activeEntity);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->expects($this->once())
            ->method('select')
            ->with([Attribute::ID, AuthorizationCode::FIELD_STATUS])
            ->willReturn($selectBuilder);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())->method('getLevel')->willReturn(1);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(AuthorizationCode::class)
            ->willReturn($rdbRepo);

        $internalRepo = $this->createMock(AuthorizationCodeRepositoryInternal::class);
        $internalRepo->expects($this->never())->method('getActiveByIdentifier');

        $repo = new AuthCodeRepository(
            $entityManager,
            $internalRepo,
            $this->createMock(ClientRepositoryInternal::class),
            $hasher,
        );

        $this->assertFalse($repo->isAuthCodeRevoked($codeId));
    }

    public function testAuthCodeIsRevokedReturnsTrueWhenForUpdateFindsNoActiveRow(): void
    {
        $hasher = new IdentifierHasher();
        $codeId = 'revoked-tx-auth-code';
        $expectedHash = $hasher->hash($codeId);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('where')
            ->with([
                AuthorizationCode::FIELD_HASH => $expectedHash,
                AuthorizationCode::FIELD_STATUS => AuthorizationCode::STATUS_ACTIVE,
            ])
            ->willReturnSelf();
        $selectBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('findOne')->willReturn(null);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->expects($this->once())
            ->method('select')
            ->with([Attribute::ID, AuthorizationCode::FIELD_STATUS])
            ->willReturn($selectBuilder);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())->method('getLevel')->willReturn(1);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(AuthorizationCode::class)
            ->willReturn($rdbRepo);

        $internalRepo = $this->createMock(AuthorizationCodeRepositoryInternal::class);
        $internalRepo->expects($this->never())->method('getActiveByIdentifier');

        $repo = new AuthCodeRepository(
            $entityManager,
            $internalRepo,
            $this->createMock(ClientRepositoryInternal::class),
            $hasher,
        );

        $this->assertTrue($repo->isAuthCodeRevoked($codeId));
    }

    public function testAuthCodeIsRevokedDelegatesToRepositoryOutsideTransaction(): void
    {
        $codeId = 'non-tx-auth-code';

        $activeEntity = $this->createMock(AuthorizationCode::class);
        $activeEntity->method('isActive')->willReturn(true);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())->method('getLevel')->willReturn(0);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $internalRepo = $this->createMock(AuthorizationCodeRepositoryInternal::class);
        $internalRepo->expects($this->once())
            ->method('getActiveByIdentifier')
            ->with($codeId)
            ->willReturn($activeEntity);

        $repo = new AuthCodeRepository(
            $entityManager,
            $internalRepo,
            $this->createMock(ClientRepositoryInternal::class),
            new IdentifierHasher(),
        );

        $this->assertFalse($repo->isAuthCodeRevoked($codeId));
    }

    public function testRefreshTokenRevokeSucceedsOnSingleUpdatedRow(): void
    {
        $hasher = new IdentifierHasher();
        $tokenId = 'refresh-token-plain-id';
        $expectedHash = $hasher->hash($tokenId);

        $sth = $this->createMock(PDOStatement::class);
        $sth->expects($this->once())->method('rowCount')->willReturn(1);

        $capturedQuery = null;

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use ($sth, &$capturedQuery): PDOStatement {
                $capturedQuery = $query;

                return $sth;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $repo = new RefreshTokenRepository(
            $entityManager,
            $this->createMock(RefreshTokenRepositoryInternal::class),
            $this->createMock(ClientRepositoryInternal::class),
            $hasher,
        );

        $repo->revokeRefreshToken($tokenId);

        $this->assertInstanceOf(Update::class, $capturedQuery);
        $this->assertSame(RefreshToken::ENTITY_TYPE, $capturedQuery->getIn());

        $set = $capturedQuery->getSet();
        $this->assertSame(RefreshToken::STATUS_REVOKED, $set[RefreshToken::FIELD_STATUS] ?? null);
        $this->assertIsString($set[Field::MODIFIED_AT] ?? null);

        $where = $capturedQuery->getWhere()?->getRaw();
        $this->assertSame([
            RefreshToken::FIELD_HASH => $expectedHash,
            RefreshToken::FIELD_STATUS => RefreshToken::STATUS_ACTIVE,
            Attribute::DELETED => false,
        ], $where);
    }

    public function testRefreshTokenRevokeThrowsInvalidRefreshTokenOnZeroUpdatedRows(): void
    {
        $sth = $this->createMock(PDOStatement::class);
        $sth->expects($this->once())->method('rowCount')->willReturn(0);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())->method('execute')->willReturn($sth);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $repo = new RefreshTokenRepository(
            $entityManager,
            $this->createMock(RefreshTokenRepositoryInternal::class),
            $this->createMock(ClientRepositoryInternal::class),
            new IdentifierHasher(),
        );

        try {
            $repo->revokeRefreshToken('replayed-refresh-token-id');
            $this->fail('Expected OAuthServerException was not thrown.');
        } catch (OAuthServerException $e) {
            $this->assertSame('invalid_grant', $e->getErrorType());
            $this->assertSame(400, $e->getHttpStatusCode());
            $this->assertSame(8, $e->getCode());
            $this->assertSame('Refresh token has already been used or revoked.', $e->getHint());
        }
    }

    public function testRefreshTokenIsRevokedUsesForUpdateWhenInTransaction(): void
    {
        $hasher = new IdentifierHasher();
        $tokenId = 'tx-refresh-token';
        $expectedHash = $hasher->hash($tokenId);

        $activeEntity = $this->createMock(RefreshToken::class);
        $activeEntity->method('isActive')->willReturn(true);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('where')
            ->with([
                RefreshToken::FIELD_HASH => $expectedHash,
                RefreshToken::FIELD_STATUS => RefreshToken::STATUS_ACTIVE,
            ])
            ->willReturnSelf();
        $selectBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('findOne')->willReturn($activeEntity);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->expects($this->once())
            ->method('select')
            ->with([Attribute::ID, RefreshToken::FIELD_STATUS])
            ->willReturn($selectBuilder);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())->method('getLevel')->willReturn(1);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(RefreshToken::class)
            ->willReturn($rdbRepo);

        $internalRepo = $this->createMock(RefreshTokenRepositoryInternal::class);
        $internalRepo->expects($this->never())->method('getActiveByIdentifier');

        $repo = new RefreshTokenRepository(
            $entityManager,
            $internalRepo,
            $this->createMock(ClientRepositoryInternal::class),
            $hasher,
        );

        $this->assertFalse($repo->isRefreshTokenRevoked($tokenId));
    }

    public function testRefreshTokenIsRevokedReturnsTrueWhenForUpdateFindsNoActiveRow(): void
    {
        $hasher = new IdentifierHasher();
        $tokenId = 'revoked-tx-refresh-token';
        $expectedHash = $hasher->hash($tokenId);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('where')
            ->with([
                RefreshToken::FIELD_HASH => $expectedHash,
                RefreshToken::FIELD_STATUS => RefreshToken::STATUS_ACTIVE,
            ])
            ->willReturnSelf();
        $selectBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('findOne')->willReturn(null);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->expects($this->once())
            ->method('select')
            ->with([Attribute::ID, RefreshToken::FIELD_STATUS])
            ->willReturn($selectBuilder);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())->method('getLevel')->willReturn(1);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(RefreshToken::class)
            ->willReturn($rdbRepo);

        $internalRepo = $this->createMock(RefreshTokenRepositoryInternal::class);
        $internalRepo->expects($this->never())->method('getActiveByIdentifier');

        $repo = new RefreshTokenRepository(
            $entityManager,
            $internalRepo,
            $this->createMock(ClientRepositoryInternal::class),
            $hasher,
        );

        $this->assertTrue($repo->isRefreshTokenRevoked($tokenId));
    }

    public function testRefreshTokenIsRevokedDelegatesToRepositoryOutsideTransaction(): void
    {
        $tokenId = 'non-tx-refresh-token';

        $activeEntity = $this->createMock(RefreshToken::class);
        $activeEntity->method('isActive')->willReturn(true);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())->method('getLevel')->willReturn(0);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $internalRepo = $this->createMock(RefreshTokenRepositoryInternal::class);
        $internalRepo->expects($this->once())
            ->method('getActiveByIdentifier')
            ->with($tokenId)
            ->willReturn($activeEntity);

        $repo = new RefreshTokenRepository(
            $entityManager,
            $internalRepo,
            $this->createMock(ClientRepositoryInternal::class),
            new IdentifierHasher(),
        );

        $this->assertFalse($repo->isRefreshTokenRevoked($tokenId));
    }

    public function testFinalizeScopesRejectsMissingUser(): void
    {
        $this->assertFinalizeScopesRejectsUser(null);
    }

    public function testFinalizeScopesRejectsInactiveRegularUser(): void
    {
        $this->assertFinalizeScopesRejectsUser($this->createMockUser(false, User::TYPE_REGULAR));
    }

    public function testFinalizeScopesRejectsInactiveAdminUser(): void
    {
        $this->assertFinalizeScopesRejectsUser($this->createMockUser(false, User::TYPE_ADMIN));
    }

    public function testFinalizeScopesRejectsPortalUser(): void
    {
        $this->assertFinalizeScopesRejectsUser($this->createMockUser(true, User::TYPE_PORTAL));
    }

    public function testFinalizeScopesRejectsApiUser(): void
    {
        $this->assertFinalizeScopesRejectsUser($this->createMockUser(true, User::TYPE_API));
    }

    public function testFinalizeScopesRejectsSystemUser(): void
    {
        $this->assertFinalizeScopesRejectsUser($this->createMockUser(true, User::TYPE_SYSTEM));
    }

    public function testFinalizeScopesRejectsSuperAdminUser(): void
    {
        $this->assertFinalizeScopesRejectsUser($this->createMockUser(true, User::TYPE_SUPER_ADMIN));
    }

    public function testFinalizeScopesAllowsActiveRegularAndAdminUsers(): void
    {
        foreach ([User::TYPE_REGULAR, User::TYPE_ADMIN] as $userType) {
            $user = $this->createMockUser(true, $userType);
            $userId = 'user-' . $userType;

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->expects($this->once())
                ->method('getById')
                ->with($userId)
                ->willReturn($user);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->expects($this->once())
                ->method('getRDBRepositoryByClass')
                ->with(User::class)
                ->willReturn($userRepo);

            $client = $this->createMock(Client::class);
            $client->method('getScopes')->willReturn([Scope::GLOBAL, 'Account']);

            $clientRepo = $this->createMock(ClientRepositoryInternal::class);
            $clientRepo->method('getActiveByIdentifier')->with('client-1')->willReturn($client);

            $scopesFilter = $this->createMock(UserAvailableScopesFilter::class);
            $scopesFilter->expects($this->once())
                ->method('filterForUser')
                ->with($user, [Scope::GLOBAL, 'Account'])
                ->willReturn([Scope::GLOBAL, 'Account']);
            $scopesFilter->expects($this->never())->method('filter');

            $scopeRepository = new ScopeRepository(
                $this->createMock(ScopeValidator::class),
                $scopesFilter,
                $clientRepo,
                $entityManager,
            );

            $result = $scopeRepository->finalizeScopes(
                [new ScopeEntity(Scope::GLOBAL), new ScopeEntity('Account'), new ScopeEntity('Contact')],
                'authorization_code',
                $this->createClientEntity('client-1'),
                $userId,
            );

            $this->assertSame(
                [Scope::GLOBAL, 'Account'],
                array_map(fn ($scope) => $scope->getIdentifier(), $result),
            );
        }
    }

    public function testFinalizeScopesAllowsNullUserIdentifierForClientCredentials(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $client = $this->createMock(Client::class);
        $client->method('getScopes')->willReturn([Scope::GLOBAL, 'Account']);

        $clientRepo = $this->createMock(ClientRepositoryInternal::class);
        $clientRepo->method('getActiveByIdentifier')->with('client-cc')->willReturn($client);

        $scopesFilter = $this->createMock(UserAvailableScopesFilter::class);
        $scopesFilter->expects($this->never())->method('filter');

        $scopeRepository = new ScopeRepository(
            $this->createMock(ScopeValidator::class),
            $scopesFilter,
            $clientRepo,
            $entityManager,
        );

        $result = $scopeRepository->finalizeScopes(
            [new ScopeEntity(Scope::GLOBAL), new ScopeEntity('Account'), new ScopeEntity('Contact')],
            'client_credentials',
            $this->createClientEntity('client-cc'),
            null,
        );

        $this->assertSame(
            [Scope::GLOBAL, 'Account'],
            array_map(fn ($scope) => $scope->getIdentifier(), $result),
        );
    }

    public function testFinalizeScopesThrowsInvalidGrantWhenClientIsInactiveOrDeleted(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $clientRepo = $this->createMock(ClientRepositoryInternal::class);
        $clientRepo->expects($this->once())
            ->method('getActiveByIdentifier')
            ->with('deactivated-client')
            ->willReturn(null);

        $scopesFilter = $this->createMock(UserAvailableScopesFilter::class);
        $scopesFilter->expects($this->never())->method('filter');
        $scopesFilter->expects($this->never())->method('filterForUser');

        $scopeRepository = new ScopeRepository(
            $this->createMock(ScopeValidator::class),
            $scopesFilter,
            $clientRepo,
            $entityManager,
        );

        try {
            $scopeRepository->finalizeScopes(
                [new ScopeEntity(Scope::GLOBAL), new ScopeEntity('Account')],
                'refresh_token',
                $this->createClientEntity('deactivated-client'),
                'user-1',
            );

            $this->fail('Expected OAuthServerException when OAuth client is inactive or deleted.');
        } catch (OAuthServerException $e) {
            $this->assertSame('invalid_grant', $e->getErrorType());
            $this->assertSame(400, $e->getHttpStatusCode());
            $this->assertSame('Client is not active.', $e->getHint());
        }
    }

    public function testAssertUserRejectsInactiveRegularUser(): void
    {
        $inactiveUser = $this->createMockUser(false, User::TYPE_REGULAR);

        $authRequest = new \League\OAuth2\Server\RequestTypes\AuthorizationRequest();
        $authRequest->setClient($this->createClientEntity('client-1'));
        $authRequest->setRedirectUri('http://localhost/callback');

        $service = new AuthorizationService(
            $this->createMock(AuthorizationServerFactory::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(AuthorizationRequestStorage::class),
            $this->createMock(ScopeSorter::class),
            $this->createMock(ClientRepositoryInternal::class),
            $this->createMock(UserValidation::class),
            $this->createMock(ScopeValidator::class),
            $this->createMock(EntityManager::class),
        );

        $method = new \ReflectionMethod(AuthorizationService::class, 'assertUser');

        try {
            $method->invoke($service, $inactiveUser, $authRequest);
            $this->fail('Expected OAuthServerException for inactive regular user in assertUser().');
        } catch (OAuthServerException $e) {
            $this->assertSame('access_denied', $e->getErrorType());
        }
    }

    public function testUserAvailableScopesFilterReturnsEmptyForMissingInactiveAndDisallowedUsers(): void
    {
        $rejectedUsers = [
            null,
            $this->createMockUser(false, User::TYPE_REGULAR),
            $this->createMockUser(false, User::TYPE_ADMIN),
            $this->createMockUser(true, User::TYPE_PORTAL),
            $this->createMockUser(true, User::TYPE_API),
            $this->createMockUser(true, User::TYPE_SYSTEM),
            $this->createMockUser(true, User::TYPE_SUPER_ADMIN),
        ];

        foreach ($rejectedUsers as $index => $user) {
            $userId = 'rejected-' . $index;

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->expects($this->once())
                ->method('getById')
                ->with($userId)
                ->willReturn($user);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->expects($this->once())
                ->method('getRDBRepositoryByClass')
                ->with(User::class)
                ->willReturn($userRepo);

            $aclManagerProvider = $this->createMock(UserAclManagerProvider::class);
            $aclManagerProvider->expects($this->never())->method('get');

            $filter = new UserAvailableScopesFilter($entityManager, $aclManagerProvider);

            $this->assertSame([], $filter->filter($userId, [Scope::GLOBAL, 'Account']));
        }
    }

    public function testUserAvailableScopesFilterAllowsActiveRegularAndAdminUsers(): void
    {
        foreach ([User::TYPE_REGULAR, User::TYPE_ADMIN] as $userType) {
            $user = $this->createMockUser(true, $userType);
            $userId = 'allowed-' . $userType;

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->expects($this->once())
                ->method('getById')
                ->with($userId)
                ->willReturn($user);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->expects($this->once())
                ->method('getRDBRepositoryByClass')
                ->with(User::class)
                ->willReturn($userRepo);

            $aclManager = $this->createMock(AclManager::class);
            $aclManager->method('tryCheck')
                ->willReturnCallback(fn (User $u, mixed $scope): bool => $scope === 'Account');

            $aclManagerProvider = $this->createMock(UserAclManagerProvider::class);
            $aclManagerProvider->expects($this->once())
                ->method('get')
                ->with($user)
                ->willReturn($aclManager);

            $filter = new UserAvailableScopesFilter($entityManager, $aclManagerProvider);

            $this->assertSame(
                [Scope::GLOBAL, 'Account'],
                $filter->filter($userId, [Scope::GLOBAL, 'Account', 'Contact']),
            );
        }
    }

    public function testAuthorizationServerFactoryPropagatesCustomRefreshTokenTtlToAuthCodeGrant(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')
            ->willReturnMap([
                ['oAuthServer.ttl.authorizationCode', 'PT5M'],
                ['oAuthServer.ttl.accessToken', 'PT30M'],
                ['oAuthServer.ttl.refreshToken', 'P7D'],
            ]);

        $configDataProvider = new ConfigDataProvider($config);

        $cryptKeyProvider = $this->createMock(CryptKeyProvider::class);
        $cryptKeyProvider->method('getCryptKey')->willReturn(str_repeat('a', 64));

        $factory = new AuthorizationServerFactory(
            $this->createMock(LeagueClientRepository::class),
            $this->createMock(AccessTokenRepository::class),
            $this->createMock(ScopeRepository::class),
            $this->createMock(AuthCodeRepository::class),
            $this->createMock(RefreshTokenRepository::class),
            $cryptKeyProvider,
            $configDataProvider,
        );

        $server = $factory->create();

        $grantsProp = new ReflectionProperty(AuthorizationServer::class, 'enabledGrantTypes');
        /** @var array<string, AbstractGrant> $grants */
        $grants = $grantsProp->getValue($server);

        $this->assertArrayHasKey('authorization_code', $grants);
        $this->assertArrayHasKey('refresh_token', $grants);
        $this->assertInstanceOf(AuthCodeGrant::class, $grants['authorization_code']);
        $this->assertInstanceOf(RefreshTokenGrant::class, $grants['refresh_token']);

        $ttlProp = new ReflectionProperty(AbstractGrant::class, 'refreshTokenTTL');

        /** @var DateInterval $authCodeRefreshTtl */
        $authCodeRefreshTtl = $ttlProp->getValue($grants['authorization_code']);
        /** @var DateInterval $refreshGrantTtl */
        $refreshGrantTtl = $ttlProp->getValue($grants['refresh_token']);

        $this->assertSame(0, $authCodeRefreshTtl->m);
        $this->assertSame(7, $authCodeRefreshTtl->d);
        $this->assertSame(0, $refreshGrantTtl->m);
        $this->assertSame(7, $refreshGrantTtl->d);
    }

    private function createAuthorizationService(
        AuthorizationServer $authServer,
        EntityManager $entityManager,
    ): AuthorizationService {

        $factory = $this->createMock(AuthorizationServerFactory::class);
        $factory->expects($this->once())->method('create')->willReturn($authServer);

        return new AuthorizationService(
            $factory,
            $this->createMock(ApplicationState::class),
            $this->createMock(AuthorizationRequestStorage::class),
            $this->createMock(ScopeSorter::class),
            $this->createMock(ClientRepositoryInternal::class),
            $this->createMock(UserValidation::class),
            $this->createMock(ScopeValidator::class),
            $entityManager,
        );
    }

    private function assertFinalizeScopesRejectsUser(?User $user): void
    {
        $userId = 'target-user-id';

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('getById')
            ->with($userId)
            ->willReturn($user);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $client = $this->createMock(Client::class);
        $client->method('getScopes')->willReturn([Scope::GLOBAL, 'Account']);

        $clientRepo = $this->createMock(ClientRepositoryInternal::class);
        $clientRepo->method('getActiveByIdentifier')->with('client-1')->willReturn($client);

        $scopesFilter = $this->createMock(UserAvailableScopesFilter::class);
        $scopesFilter->expects($this->never())->method('filter');

        $scopeRepository = new ScopeRepository(
            $this->createMock(ScopeValidator::class),
            $scopesFilter,
            $clientRepo,
            $entityManager,
        );

        try {
            $scopeRepository->finalizeScopes(
                [new ScopeEntity(Scope::GLOBAL), new ScopeEntity('Account')],
                'refresh_token',
                $this->createClientEntity('client-1'),
                $userId,
            );

            $this->fail('Expected OAuthServerException was not thrown.');
        } catch (OAuthServerException $e) {
            $this->assertSame('invalid_grant', $e->getErrorType());
            $this->assertSame(400, $e->getHttpStatusCode());
            $this->assertSame('User is not active or not allowed.', $e->getHint());
        }
    }

    private function createMockUser(bool $isActive, string $type): User
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn($isActive);
        $user->method('getType')->willReturn($type);
        $user->method('isRegular')->willReturn($type === User::TYPE_REGULAR);

        return $user;
    }

    /**
     * @param non-empty-string $identifier
     */
    private function createClientEntity(string $identifier): ClientEntity
    {
        return new ClientEntity(
            entityId: 'entity-' . $identifier,
            identifier: $identifier,
            name: 'Test Client',
            redirectUri: ['http://localhost/callback'],
            isConfidential: true,
        );
    }
}
