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

namespace tests\unit\Espo\Tools\Stream;

use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentHelper;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\Mapper;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\InsertBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Object\MetadataProvider as ObjectMetadataProvider;
use Espo\Tools\Stream\Service;
use Generator;
use IteratorAggregate;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Traversable;

class ServicePerfTest extends TestCase
{
    private EntityManager&MockObject $entityManager;
    private Config&MockObject $config;
    private User&MockObject $user;
    private Metadata&MockObject $metadata;
    private AclManager&MockObject $aclManager;
    private FieldUtil&MockObject $fieldUtil;
    private SelectBuilderFactory&MockObject $selectBuilderFactory;
    private UserAclManagerProvider&MockObject $userAclManagerProvider;
    private RecordServiceContainer&MockObject $recordServiceContainer;
    private SystemUser&MockObject $systemUser;
    private AssignmentHelper&MockObject $assignmentHelper;
    private ObjectMetadataProvider&MockObject $objectMetadataProvider;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->config = $this->createMock(Config::class);
        $this->user = $this->createMock(User::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->aclManager = $this->createMock(AclManager::class);
        $this->fieldUtil = $this->createMock(FieldUtil::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $this->recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $this->systemUser = $this->createMock(SystemUser::class);
        $this->assignmentHelper = $this->createMock(AssignmentHelper::class);
        $this->objectMetadataProvider = $this->createMock(ObjectMetadataProvider::class);

        $this->systemUser->method('getId')->willReturn('system');
    }

    private function createService(): Service
    {
        return new Service(
            $this->entityManager,
            $this->config,
            $this->user,
            $this->metadata,
            $this->aclManager,
            $this->fieldUtil,
            $this->selectBuilderFactory,
            $this->userAclManagerProvider,
            $this->recordServiceContainer,
            $this->systemUser,
            $this->assignmentHelper,
            $this->objectMetadataProvider,
        );
    }

    public function testFollowEntityMassEarlyExitsWhenStreamDisabled(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $this->metadata
            ->expects($this->once())
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');
        $this->entityManager->expects($this->never())->method('getMapper');

        $this->createService()->followEntityMass($entity, ['u-1', 'u-2']);
    }

    public function testFollowEntityMassEarlyExitsForEmptyOrSystemUserOnly(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');
        $this->entityManager->expects($this->never())->method('getMapper');

        $service = $this->createService();
        $service->followEntityMass($entity, []);
        $service->followEntityMass($entity, ['system', 'system']);
    }

    public function testFollowEntityMassBatchesUsersChecksAclHandlesNotImplementedAndInsertsOnlyMissing(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        // 1005 unique non-system IDs:
        // - '00123' (allowed, already subscribed)
        // - '123' (allowed, NOT subscribed - must NOT collide with '00123'!)
        // - '45678' (allowed, NOT subscribed - numeric string must stay strict string)
        // - 'inactive-user' (not returned by active User query)
        // - 'denied-user' (ACL returns false)
        // - 'not-impl-user' (ACL throws AclNotImplemented)
        // - 'u-7' .. 'u-1005' (allowed, 'u-1005' already subscribed)
        $sourceUserIds = [
            'system',
            '00123',
            '123',
            '45678',
            'inactive-user',
            'denied-user',
            'not-impl-user',
            '45678', // duplicate numeric string
        ];

        for ($i = 7; $i <= 1005; $i++) {
            $sourceUserIds[] = 'u-' . $i;
        }

        $sourceUserIds[] = '00123'; // duplicate leading-zero string
        $sourceUserIds[] = 'u-1005'; // duplicate across chunk boundary

        /** @var array<int, list<mixed>> $userQueryChunks */
        $userQueryChunks = [];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('select');
        $userRepo
            ->expects($this->exactly(3))
            ->method('where')
            ->willReturnCallback(function (array $where) use (&$userQueryChunks): RDBSelectBuilder {
                $this->assertTrue($where[User::ATTR_IS_ACTIVE] ?? null);
                $this->assertIsArray($where[Attribute::ID] ?? null);

                $userQueryChunks[] = $where[Attribute::ID];

                $selectBuilder = $this->createMock(RDBSelectBuilder::class);
                $selectBuilder
                    ->expects($this->once())
                    ->method('find')
                    ->willReturnCallback(function () use (&$userQueryChunks): EntityCollection {
                        $lastChunk = $userQueryChunks[count($userQueryChunks) - 1];
                        $users = [];

                        foreach ($lastChunk as $uid) {
                            if ($uid === 'inactive-user') {
                                continue;
                            }

                            $users[] = $this->createActiveUser((string) $uid);
                        }

                        return new EntityCollection($users);
                    });

                return $selectBuilder;
            });

        $this->userAclManagerProvider
            ->method('get')
            ->willReturn($this->aclManager);

        $this->aclManager
            ->method('checkEntityStream')
            ->willReturnCallback(function (User $u, Entity $e) use ($entity): bool {
                $this->assertSame($entity, $e);

                if ($u->getId() === 'denied-user') {
                    return false;
                }

                if ($u->getId() === 'not-impl-user') {
                    throw new AclNotImplemented();
                }

                return true;
            });

        $this->aclManager
            ->method('checkEntityRead')
            ->willReturn(true);

        /** @var array<int, list<mixed>> $deletedSubChunks */
        $deletedSubChunks = [];

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(static function (callable $fn): void {
            $fn();
        });
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $lockBuilder = $this->createMock(RDBSelectBuilder::class);
        $lockBuilder->method('where')->willReturnSelf();
        $lockBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $lockBuilder->expects($this->once())->method('findOne')->willReturn($entity);
        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($lockBuilder);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $this->entityManager
            ->method('getRDBRepository')
            ->with('Account')
            ->willReturn($accountRepo);

        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor
            ->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(function (Delete $delete) use (&$deletedSubChunks): PDOStatement {
                $where = $delete->getRaw()['whereClause'] ?? [];
                $this->assertSame('Account', $where['entityType'] ?? null);
                $this->assertSame('acc-1', $where['entityId'] ?? null);
                $this->assertIsArray($where['userId'] ?? null);
                $deletedSubChunks[] = $where['userId'];

                return $this->createMock(PDOStatement::class);
            });
        $this->entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $this->entityManager
            ->method('getNewEntity')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): StreamSubscription => $this->createEmptySubscription());

        /** @var array<int, list<string>> $insertedChunks */
        $insertedChunks = [];

        $mapper = $this->createMock(Mapper::class);
        $mapper
            ->expects($this->exactly(3))
            ->method('massInsert')
            ->willReturnCallback(function (Collection $collection) use (&$insertedChunks): void {
                $chunkUserIds = [];

                foreach ($collection as $subscription) {
                    $this->assertSame('Account', $subscription->get('entityType'));
                    $this->assertSame('acc-1', $subscription->get('entityId'));
                    $uid = $subscription->get('userId');
                    $this->assertIsString($uid);
                    $chunkUserIds[] = $uid;
                }

                $insertedChunks[] = $chunkUserIds;
            });

        $this->entityManager
            ->method('getMapper')
            ->willReturn($mapper);

        $this->createService()->followEntityMass($entity, $sourceUserIds);

        // 1005 unique non-system user IDs queried in chunks [500, 500, 5].
        $this->assertCount(3, $userQueryChunks);
        $this->assertCount(500, $userQueryChunks[0]);
        $this->assertCount(500, $userQueryChunks[1]);
        $this->assertCount(5, $userQueryChunks[2]);
        $this->assertSame('00123', $userQueryChunks[0][0]);
        $this->assertSame('123', $userQueryChunks[0][1]);
        $this->assertSame('45678', $userQueryChunks[0][2]);

        // 1002 allowed users (1005 minus inactive-user, denied-user, not-impl-user) -> chunks [500, 500, 2]
        // deleted + massInserted atomically under FOR UPDATE entity lock (hardening canonical contract).
        $this->assertCount(3, $deletedSubChunks);
        $this->assertCount(500, $deletedSubChunks[0]);
        $this->assertCount(500, $deletedSubChunks[1]);
        $this->assertCount(2, $deletedSubChunks[2]);

        $this->assertCount(3, $insertedChunks);
        $this->assertCount(500, $insertedChunks[0]);
        $this->assertSame('00123', $insertedChunks[0][0]);
        $this->assertSame('123', $insertedChunks[0][1]);
        $this->assertSame('45678', $insertedChunks[0][2]);
        $this->assertCount(500, $insertedChunks[1]);
        $this->assertCount(2, $insertedChunks[2]);
    }

    public function testFollowEntityMassSkipAclCheckSkipsUserQueriesAndDeletesInsertsUnderLock(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(static function (callable $fn): void {
            $fn();
        });
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $lockBuilder = $this->createMock(RDBSelectBuilder::class);
        $lockBuilder->method('where')->willReturnSelf();
        $lockBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $lockBuilder->expects($this->once())->method('findOne')->willReturn($entity);
        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($lockBuilder);
        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($accountRepo);

        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())->method('execute')->with($this->callback(
            static fn (Delete $d): bool => ($d->getRaw()['whereClause']['userId'] ?? null) === ['u-1', 'u-2']
        ))->willReturn($this->createMock(PDOStatement::class));
        $this->entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $this->entityManager->method('getNewEntity')->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): StreamSubscription => $this->createEmptySubscription());
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())->method('massInsert');
        $this->entityManager->method('getMapper')->willReturn($mapper);

        $this->createService()->followEntityMass($entity, ['u-1', 'u-2', 'u-1'], skipAclCheck: true);
    }

    public function testFollowEntityCollectionEarlyExitsForSystemUserOrDisabledStreamWithoutIterating(): void
    {
        /** @var IteratorAggregate<int, Entity> $neverIterate */
        $neverIterate = new class () implements IteratorAggregate {
            public function getIterator(): Traversable
            {
                throw new RuntimeException('Iterable must not be iterated on early exit.');
            }
        };

        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->entityManager->expects($this->never())->method('getMapper');

        $service = $this->createService();

        $this->assertSame([], $service->followEntityCollection('Account', $neverIterate, 'system'));
        $this->assertSame([], $service->followEntityCollection('Account', $neverIterate, 'u-1'));
    }

    public function testFollowEntityCollectionEarlyExitsWhenUserInactiveOrAclManagerMissingWithoutIterating(): void
    {
        /** @var IteratorAggregate<int, Entity> $neverIterate */
        $neverIterate = new class () implements IteratorAggregate {
            public function getIterator(): Traversable
            {
                throw new RuntimeException('Iterable must not be iterated when user or ACL manager is missing.');
            }
        };

        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->exactly(2))->method('findOne')->willReturnOnConsecutiveCalls(
            null,
            $this->createActiveUser('u-2'),
        );

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo
            ->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $where) use ($selectBuilder): RDBSelectBuilder {
                $this->assertTrue($where[User::ATTR_IS_ACTIVE] ?? null);

                return $selectBuilder;
            });

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $this->userAclManagerProvider
            ->expects($this->once())
            ->method('get')
            ->willThrowException(new NotAvailable());

        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->entityManager->expects($this->never())->method('getMapper');

        $service = $this->createService();

        $this->assertSame([], $service->followEntityCollection('Account', $neverIterate, 'u-1'));
        $this->assertSame([], $service->followEntityCollection('Account', $neverIterate, 'u-2'));
    }

    public function testFollowEntityCollectionStreamsGeneratorResolvesUserAndAclOnceChunksBy500AndInsertsOnlyMissing(): void
    {
        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        $activeUser = $this->createActiveUser('u-1');

        $userSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $userSelectBuilder->expects($this->once())->method('findOne')->willReturn($activeUser);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo
            ->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => 'u-1',
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturn($userSelectBuilder);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $userAclManager = $this->createMock(AclManager::class);
        $userAclManager
            ->method('check')
            ->willReturnCallback(function (User $u, Entity $e, string $action) use ($activeUser): bool {
                $this->assertSame($activeUser, $u);
                $this->assertContains($action, [Table::ACTION_STREAM, Table::ACTION_READ]);

                return $e->getId() !== 'denied-entity';
            });

        $this->userAclManagerProvider
            ->expects($this->once())
            ->method('get')
            ->with($activeUser)
            ->willReturn($userAclManager);

        /** @var array<int, list<mixed>> $existingChunks */
        $existingChunks = [];

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo
            ->expects($this->exactly(3))
            ->method('select')
            ->with(['entityId'])
            ->willReturnCallback(function () use (&$existingChunks): RDBSelectBuilder {
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder
                    ->expects($this->once())
                    ->method('where')
                    ->willReturnCallback(function (array $where) use (&$existingChunks, $builder): RDBSelectBuilder {
                        $this->assertSame('u-1', $where['userId'] ?? null);
                        $this->assertSame('Account', $where['entityType'] ?? null);
                        $this->assertIsArray($where['entityId'] ?? null);

                        $existingChunks[] = $where['entityId'];

                        return $builder;
                    });
                $builder
                    ->expects($this->once())
                    ->method('find')
                    ->willReturnCallback(function () use (&$existingChunks): EntityCollection {
                        $lastChunk = $existingChunks[count($existingChunks) - 1];
                        $rows = [];

                        foreach (['00123', 'e-1005'] as $alreadyFollowedId) {
                            if (in_array($alreadyFollowedId, $lastChunk, true)) {
                                $rows[] = $this->createSubscriptionEntity('u-1', 'Account', $alreadyFollowedId);
                            }
                        }

                        return new EntityCollection($rows);
                    });

                return $builder;
            });

        $this->entityManager
            ->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);

        $this->entityManager
            ->method('getNewEntity')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): StreamSubscription => $this->createEmptySubscription());

        /** @var array<int, list<string>> $insertedChunks */
        $insertedChunks = [];

        $mapper = $this->createMock(Mapper::class);
        $mapper
            ->expects($this->exactly(3))
            ->method('massInsert')
            ->willReturnCallback(function (Collection $collection) use (&$insertedChunks): void {
                $ids = [];

                foreach ($collection as $sub) {
                    $this->assertSame('u-1', $sub->get('userId'));
                    $this->assertSame('Account', $sub->get('entityType'));
                    $eid = $sub->get('entityId');
                    $this->assertIsString($eid);
                    $ids[] = $eid;
                }

                $insertedChunks[] = $ids;
            });

        $this->entityManager
            ->method('getMapper')
            ->willReturn($mapper);

        $generator = (function (): Generator {
            yield $this->createTargetEntity('Account', '00123');
            yield $this->createTargetEntity('Account', '123');
            yield $this->createTargetEntity('Account', '45678');
            yield $this->createTargetEntity('Account', 'denied-entity');
            yield $this->createTargetEntity('Account', '45678'); // duplicate numeric string

            for ($i = 4; $i <= 1005; $i++) {
                yield $this->createTargetEntity('Account', 'e-' . $i);
            }

            yield $this->createTargetEntity('Account', '00123'); // duplicate across chunks
        })();

        $followedIds = $this->createService()->followEntityCollection('Account', $generator, 'u-1');

        // Total permitted unique IDs: 00123, 123, 45678, e-4..e-1005 => 1005 IDs.
        $this->assertCount(1005, $followedIds);
        $this->assertSame('00123', $followedIds[0]);
        $this->assertSame('123', $followedIds[1]);
        $this->assertSame('45678', $followedIds[2]);
        $this->assertSame('e-1005', $followedIds[1004]);
        $this->assertNotContains('denied-entity', $followedIds);

        // Existing lookup chunks: [500, 500, 5].
        $this->assertCount(3, $existingChunks);
        $this->assertCount(500, $existingChunks[0]);
        $this->assertCount(500, $existingChunks[1]);
        $this->assertCount(5, $existingChunks[2]);

        // Inserted chunks: 499 (00123 skipped), 500, 4 (e-1005 skipped).
        $this->assertCount(3, $insertedChunks);
        $this->assertCount(499, $insertedChunks[0]);
        $this->assertSame('123', $insertedChunks[0][0]);
        $this->assertSame('45678', $insertedChunks[0][1]);
        $this->assertNotContains('00123', $insertedChunks[0]);
        $this->assertCount(500, $insertedChunks[1]);
        $this->assertCount(4, $insertedChunks[2]);
        $this->assertNotContains('e-1005', $insertedChunks[2]);
    }

    public function testFollowEntityCollectionSkipAclCheckSkipsUserAndAclLookup(): void
    {
        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->userAclManagerProvider->expects($this->never())->method('get');

        $builder = $this->createMock(RDBSelectBuilder::class);
        $builder->expects($this->once())->method('where')->with([
            'userId' => 'u-1',
            'entityType' => 'Account',
            'entityId' => ['a-1', 'a-2'],
        ])->willReturnSelf();
        $builder->expects($this->once())->method('find')->willReturn(new EntityCollection([]));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->expects($this->once())->method('select')->with(['entityId'])->willReturn($builder);
        $this->entityManager->method('getRDBRepository')->with(StreamSubscription::ENTITY_TYPE)->willReturn($subRepo);
        $this->entityManager->method('getNewEntity')->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): StreamSubscription => $this->createEmptySubscription());

        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())->method('massInsert');
        $this->entityManager->method('getMapper')->willReturn($mapper);

        $result = $this->createService()->followEntityCollection(
            'Account',
            [
                $this->createTargetEntity('Account', 'a-1'),
                $this->createTargetEntity('Account', 'a-2'),
            ],
            'u-1',
            skipAclCheck: true,
        );

        $this->assertSame(['a-1', 'a-2'], $result);
    }

    public function testUnfollowEntityIdListReturnsFalseWhenStreamDisabled(): void
    {
        $this->metadata
            ->expects($this->once())
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $this->assertFalse($this->createService()->unfollowEntityIdList('Account', ['a-1'], 'u-1'));
    }

    public function testUnfollowEntityIdListReturnsTrueAndSkipsDbWhenEmpty(): void
    {
        $this->metadata
            ->expects($this->once())
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $this->assertTrue($this->createService()->unfollowEntityIdList('Account', [], 'u-1'));
    }

    public function testUnfollowEntityIdListDeduplicatesPreservesNumericStringsChunksBy500AndSqlParity(): void
    {
        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        $ids = ['00123', '123', '45678', '45678'];

        for ($i = 4; $i <= 1005; $i++) {
            $ids[] = 'e-' . $i;
        }

        $ids[] = '00123';
        $ids[] = 'e-1005';

        $this->entityManager
            ->method('getQueryBuilder')
            ->willReturn(new QueryBuilder());

        /** @var list<Delete> $executedDeletes */
        $executedDeletes = [];

        $executor = $this->createMock(QueryExecutor::class);
        $executor
            ->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(function (Delete $delete) use (&$executedDeletes): PDOStatement {
                $executedDeletes[] = $delete;

                return $this->createMock(PDOStatement::class);
            });

        $this->entityManager
            ->method('getQueryExecutor')
            ->willReturn($executor);

        $result = $this->createService()->unfollowEntityIdList('Account', $ids, 'u-1');

        $this->assertTrue($result);
        $this->assertCount(3, $executedDeletes);

        $chunk0Where = $executedDeletes[0]->getRaw()['whereClause'] ?? [];
        $chunk1Where = $executedDeletes[1]->getRaw()['whereClause'] ?? [];
        $chunk2Where = $executedDeletes[2]->getRaw()['whereClause'] ?? [];

        $this->assertIsArray($chunk0Where);
        $this->assertIsArray($chunk1Where);
        $this->assertIsArray($chunk2Where);

        $this->assertSame('u-1', $chunk0Where['userId']);
        $this->assertSame('Account', $chunk0Where['entityType']);
        $this->assertIsArray($chunk0Where['entityId']);
        $this->assertCount(500, $chunk0Where['entityId']);
        $this->assertSame('00123', $chunk0Where['entityId'][0]);
        $this->assertSame('123', $chunk0Where['entityId'][1]);
        $this->assertSame('45678', $chunk0Where['entityId'][2]);

        $this->assertIsArray($chunk1Where['entityId']);
        $this->assertCount(500, $chunk1Where['entityId']);

        $this->assertIsArray($chunk2Where['entityId']);
        $this->assertCount(5, $chunk2Where['entityId']);
        $this->assertSame('e-1005', $chunk2Where['entityId'][4]);

        // Verify MariaDB 11.4 & PostgreSQL 17 SQL parity for Delete + massInsert queries with numeric-string IDs.
        $ormMetadata = new OrmMetadata(new class () implements MetadataDataProvider {
            /**
             * @return array<string, mixed>
             */
            public function get(): array
            {
                return [
                    StreamSubscription::ENTITY_TYPE => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID, 'dbType' => 'bigint', 'autoincrement' => true],
                            'entityId' => ['type' => Entity::FOREIGN_ID],
                            'entityType' => ['type' => Entity::FOREIGN_TYPE],
                            'userId' => ['type' => Entity::FOREIGN_ID],
                        ],
                    ],
                ];
            }
        });

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(fn (string $v): string => "'" . str_replace("'", "''", $v) . "'");

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): StreamSubscription => $this->createEmptySubscription());

        $mysqlComposer = new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata);
        $pgComposer = new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata);

        $mysqlDeleteSql = $mysqlComposer->composeDelete($executedDeletes[0]);
        $pgDeleteSql = $pgComposer->composeDelete($executedDeletes[0]);

        $this->assertStringContainsString("IN ('00123','123','45678'", $mysqlDeleteSql);
        $this->assertStringContainsString("IN ('00123','123','45678'", $pgDeleteSql);
        $this->assertStringContainsString('DELETE FROM `stream_subscription`', $mysqlDeleteSql);
        $this->assertStringContainsString('DELETE FROM "stream_subscription"', $pgDeleteSql);

        $insertQuery = InsertBuilder::create()
            ->into(StreamSubscription::ENTITY_TYPE)
            ->columns(['entityId', 'entityType', 'userId'])
            ->values([
                ['entityId' => '00123', 'entityType' => 'Account', 'userId' => '45678'],
                ['entityId' => '123', 'entityType' => 'Account', 'userId' => '45678'],
            ])
            ->build();

        $mysqlInsertSql = $mysqlComposer->composeInsert($insertQuery);
        $pgInsertSql = $pgComposer->composeInsert($insertQuery);

        $this->assertStringContainsString("('00123', 'Account', '45678')", $mysqlInsertSql);
        $this->assertStringContainsString("('123', 'Account', '45678')", $mysqlInsertSql);
        $this->assertStringContainsString("('00123', 'Account', '45678')", $pgInsertSql);
        $this->assertStringContainsString("('123', 'Account', '45678')", $pgInsertSql);
    }

    public function testUnfollowEntityMassReturnsFalseWhenStreamDisabled(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $this->metadata
            ->expects($this->once())
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $this->assertFalse($this->createService()->unfollowEntityMass($entity, ['u-1', 'u-2']));
    }

    public function testUnfollowEntityMassReturnsTrueAndSkipsDbWhenEmptyOrOnlyInvalidIds(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $service = $this->createService();

        $this->assertTrue($service->unfollowEntityMass($entity, []));

        /** @var array<int, mixed> $invalidIds */
        $invalidIds = ['', null, 0, false, 1.5, [], new \stdClass()];
        /** @phpstan-ignore argument.type */
        $this->assertTrue($service->unfollowEntityMass($entity, $invalidIds));
    }

    public function testUnfollowEntityMassDeduplicatesPreservesZeroAndNumericStringsChunksBy500AndSqlParity(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        /** @var array<int, mixed> $ids */
        $ids = ['', null, 0, false, 1.5, [], new \stdClass(), '0', '00123', '123', '45678', '45678', '0'];

        for ($i = 5; $i <= 1005; $i++) {
            $ids[] = 'u-' . $i;
        }

        $ids[] = '00123';
        $ids[] = 'u-1005';

        $this->entityManager
            ->method('getQueryBuilder')
            ->willReturn(new QueryBuilder());

        /** @var list<Delete> $executedDeletes */
        $executedDeletes = [];

        $executor = $this->createMock(QueryExecutor::class);
        $executor
            ->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(function (Delete $delete) use (&$executedDeletes): PDOStatement {
                $executedDeletes[] = $delete;

                return $this->createMock(PDOStatement::class);
            });

        $this->entityManager
            ->method('getQueryExecutor')
            ->willReturn($executor);

        /** @phpstan-ignore argument.type */
        $result = $this->createService()->unfollowEntityMass($entity, $ids);

        $this->assertTrue($result);
        $this->assertCount(3, $executedDeletes);

        $chunk0Where = $executedDeletes[0]->getRaw()['whereClause'] ?? [];
        $chunk1Where = $executedDeletes[1]->getRaw()['whereClause'] ?? [];
        $chunk2Where = $executedDeletes[2]->getRaw()['whereClause'] ?? [];

        $this->assertIsArray($chunk0Where);
        $this->assertIsArray($chunk1Where);
        $this->assertIsArray($chunk2Where);

        $this->assertSame('acc-1', $chunk0Where['entityId']);
        $this->assertSame('Account', $chunk0Where['entityType']);
        $this->assertIsArray($chunk0Where['userId']);
        $this->assertCount(500, $chunk0Where['userId']);
        $this->assertSame('0', $chunk0Where['userId'][0]);
        $this->assertSame('00123', $chunk0Where['userId'][1]);
        $this->assertSame('123', $chunk0Where['userId'][2]);
        $this->assertSame('45678', $chunk0Where['userId'][3]);
        $this->assertSame('u-5', $chunk0Where['userId'][4]);

        $this->assertIsArray($chunk1Where['userId']);
        $this->assertCount(500, $chunk1Where['userId']);

        $this->assertIsArray($chunk2Where['userId']);
        $this->assertCount(5, $chunk2Where['userId']);
        $this->assertSame('u-1005', $chunk2Where['userId'][4]);

        $ormMetadata = new OrmMetadata(new class () implements MetadataDataProvider {
            /**
             * @return array<string, mixed>
             */
            public function get(): array
            {
                return [
                    StreamSubscription::ENTITY_TYPE => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID, 'dbType' => 'bigint', 'autoincrement' => true],
                            'entityId' => ['type' => Entity::FOREIGN_ID],
                            'entityType' => ['type' => Entity::FOREIGN_TYPE],
                            'userId' => ['type' => Entity::FOREIGN_ID],
                        ],
                    ],
                ];
            }
        });

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(fn (string $v): string => "'" . str_replace("'", "''", $v) . "'");

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): StreamSubscription => $this->createEmptySubscription());

        $mysqlComposer = new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata);
        $pgComposer = new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata);

        $mysqlDeleteSql = $mysqlComposer->composeDelete($executedDeletes[0]);
        $pgDeleteSql = $pgComposer->composeDelete($executedDeletes[0]);

        $this->assertStringContainsString("IN ('0','00123','123','45678'", $mysqlDeleteSql);
        $this->assertStringContainsString("IN ('0','00123','123','45678'", $pgDeleteSql);
        $this->assertStringContainsString('DELETE FROM `stream_subscription`', $mysqlDeleteSql);
        $this->assertStringContainsString('DELETE FROM "stream_subscription"', $pgDeleteSql);
    }

    public function testFollowEntityMassFiltersNonStringAndEmptyIdsWhilePreservingZeroId(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(static function (callable $fn): void {
            $fn();
        });
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $lockBuilder = $this->createMock(RDBSelectBuilder::class);
        $lockBuilder->method('where')->willReturnSelf();
        $lockBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $lockBuilder->expects($this->once())->method('findOne')->willReturn($entity);
        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($lockBuilder);
        $this->entityManager->expects($this->once())->method('getRDBRepository')->with('Account')->willReturn($accountRepo);

        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())->method('execute')->with($this->callback(
            static fn (Delete $d): bool => ($d->getRaw()['whereClause']['userId'] ?? null) === ['0', '00123', '123']
        ))->willReturn($this->createMock(PDOStatement::class));
        $this->entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $this->entityManager
            ->method('getNewEntity')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): StreamSubscription => $this->createEmptySubscription());

        /** @var list<string> $insertedUserIds */
        $insertedUserIds = [];
        $mapper = $this->createMock(Mapper::class);
        $mapper
            ->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function (Collection $collection) use (&$insertedUserIds): void {
                foreach ($collection as $sub) {
                    $uid = $sub->get('userId');
                    $this->assertIsString($uid);
                    $insertedUserIds[] = $uid;
                }
            });

        $this->entityManager->method('getMapper')->willReturn($mapper);

        $service = $this->createService();

        /** @var array<int, mixed> $onlyInvalid */
        $onlyInvalid = ['', null, 0, false, 1.5, [], new \stdClass(), 'system'];
        /** @phpstan-ignore argument.type */
        $service->followEntityMass($entity, $onlyInvalid, skipAclCheck: true);

        /** @var array<int, mixed> $mixed */
        $mixed = ['', null, 0, false, 'system', '0', '00123', '123', '0'];
        /** @phpstan-ignore argument.type */
        $service->followEntityMass($entity, $mixed, skipAclCheck: true);

        $this->assertSame(['0', '00123', '123'], $insertedUserIds);
    }

    public function testUnfollowEntityIdListFiltersNonStringAndEmptyIdsWhilePreservingZeroId(): void
    {
        $this->metadata
            ->method('get')
            ->with('scopes.Account.stream')
            ->willReturn(true);

        $this->entityManager
            ->method('getQueryBuilder')
            ->willReturn(new QueryBuilder());

        /** @var list<Delete> $executedDeletes */
        $executedDeletes = [];
        $executor = $this->createMock(QueryExecutor::class);
        $executor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Delete $delete) use (&$executedDeletes): PDOStatement {
                $executedDeletes[] = $delete;

                return $this->createMock(PDOStatement::class);
            });

        $this->entityManager
            ->method('getQueryExecutor')
            ->willReturn($executor);

        $service = $this->createService();

        /** @var array<int, mixed> $onlyInvalid */
        $onlyInvalid = ['', null, 0, false, 1.5, [], new \stdClass()];
        /** @phpstan-ignore argument.type */
        $this->assertTrue($service->unfollowEntityIdList('Account', $onlyInvalid, 'u-1'));

        /** @var array<int, mixed> $mixed */
        $mixed = ['', null, 0, false, '0', '00123', '0'];
        /** @phpstan-ignore argument.type */
        $this->assertTrue($service->unfollowEntityIdList('Account', $mixed, 'u-1'));

        $this->assertCount(1, $executedDeletes);
        $where = $executedDeletes[0]->getRaw()['whereClause'] ?? [];
        $this->assertIsArray($where);
        $this->assertSame(['0', '00123'], $where['entityId']);
    }

    public function testGetEntityFollowerIdListWithoutLimitAndWithLimit(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $expectedJoinCondition = [
            'subscription.userId=:' => 'user.id',
            'subscription.entityId' => 'acc-1',
            'subscription.entityType' => 'Account',
        ];

        $builderWithoutLimit = $this->createMock(RDBSelectBuilder::class);
        $builderWithoutLimit
            ->expects($this->once())
            ->method('join')
            ->with(StreamSubscription::ENTITY_TYPE, 'subscription', $expectedJoinCondition)
            ->willReturnSelf();
        $builderWithoutLimit
            ->expects($this->once())
            ->method('where')
            ->with(['isActive' => true])
            ->willReturnSelf();
        $builderWithoutLimit
            ->expects($this->never())
            ->method('limit');
        $builderWithoutLimit
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([
                $this->createActiveUser('u-1'),
                $this->createActiveUser('u-2'),
            ]));

        $builderWithLimit = $this->createMock(RDBSelectBuilder::class);
        $builderWithLimit
            ->expects($this->once())
            ->method('join')
            ->with(StreamSubscription::ENTITY_TYPE, 'subscription', $expectedJoinCondition)
            ->willReturnSelf();
        $builderWithLimit
            ->expects($this->once())
            ->method('where')
            ->with(['isActive' => true])
            ->willReturnSelf();
        $builderWithLimit
            ->expects($this->once())
            ->method('limit')
            ->with(0, 200)
            ->willReturnSelf();
        $builderWithLimit
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([
                $this->createActiveUser('u-1'),
                $this->createActiveUser('u-3'),
            ]));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo
            ->expects($this->exactly(2))
            ->method('select')
            ->with([Attribute::ID])
            ->willReturnOnConsecutiveCalls($builderWithoutLimit, $builderWithLimit);

        $this->entityManager
            ->expects($this->exactly(2))
            ->method('getRDBRepository')
            ->with(User::ENTITY_TYPE)
            ->willReturn($userRepo);

        $service = $this->createService();

        $this->assertSame(['u-1', 'u-2'], $service->getEntityFollowerIdList($entity));
        $this->assertSame(['u-1', 'u-3'], $service->getEntityFollowerIdList($entity, 200));
    }

    public function testFollowEntityMassResolvesMariaDbCiUsersAndPreventsDuplicateSubscriptions(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-ci');
        $u1 = $this->createActiveUser('user1');
        $u2 = $this->createActiveUser('user2');
        $uSystem = $this->createActiveUser('system');

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturnCallback(function (array $where) use ($u1, $u2, $uSystem): RDBSelectBuilder {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $idClause = $where[Attribute::ID] ?? null;

            if (is_array($idClause)) {
                $builder->method('find')->willReturn(new EntityCollection([$u1, $u2, $uSystem]));
            } else {
                $builder->method('findOne')->willReturn(match ($idClause) {
                    'USER1' => $u1,
                    'SYSTEM' => $uSystem,
                    default => null,
                });
            }

            return $builder;
        });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(static function (callable $fn): void {
            $fn();
        });
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $lockBuilder = $this->createMock(RDBSelectBuilder::class);
        $lockBuilder->method('where')->willReturnSelf();
        $lockBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $lockBuilder->expects($this->once())->method('findOne')->willReturn($entity);
        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($lockBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($accountRepo);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());

        $deletedUserIds = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())->method('execute')->willReturnCallback(
            function (Delete $delete) use (&$deletedUserIds): PDOStatement {
                $deletedUserIds = $delete->getRaw()['whereClause']['userId'] ?? [];

                return $this->createMock(PDOStatement::class);
            }
        );
        $this->entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $this->entityManager->method('getNewEntity')->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): StreamSubscription => $this->createEmptySubscription());

        $this->metadata->method('get')->willReturn(true);
        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->aclManager->method('checkEntityStream')->willReturn(true);
        $this->aclManager->method('checkEntityRead')->willReturn(true);

        $insertedIds = [];
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())->method('massInsert')->willReturnCallback(
            static function (Collection $collection) use (&$insertedIds): void {
                foreach ($collection as $sub) {
                    $insertedIds[] = (string) $sub->get('userId');
                }
            }
        );
        $this->entityManager->method('getMapper')->willReturn($mapper);

        // 'user1' + 'USER1' must deduplicate to canonical 'user1'; 'SYSTEM' must be excluded;
        // delete+massInsert runs atomically under FOR UPDATE lock with canonical IDs ['user1', 'user2'].
        $this->createService()->followEntityMass($entity, ['user1', 'USER1', 'SYSTEM', 'user2']);

        $this->assertSame(['user1', 'user2'], $deletedUserIds);
        $this->assertSame(['user1', 'user2'], $insertedIds);
    }

    public function testFollowEntityCollectionPreventsDuplicateSubscriptionUnderMariaDbCiPadSpace(): void
    {
        $acc1 = $this->createTargetEntity('Account', 'acc1');
        $acc2 = $this->createTargetEntity('Account', 'acc2');

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->with(['entityId'])->willReturnCallback(function (): RDBSelectBuilder {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('where')->willReturnSelf();
            // MariaDB CI returns existing subscription with uppercase 'ACC1' when querying ['acc1', 'acc2'].
            $builder->method('find')->willReturn(new EntityCollection([
                $this->createSubscriptionEntity('user1', 'Account', 'ACC1'),
            ]));

            return $builder;
        });
        $subRepo->method('where')->willReturnCallback(function (array $where): RDBSelectBuilder {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $eid = $where['entityId'] ?? null;
            $builder->method('findOne')->willReturn(
                $eid === 'acc1' ? $this->createSubscriptionEntity('user1', 'Account', 'ACC1') : null
            );

            return $builder;
        });

        $this->entityManager->method('getRDBRepository')->with(StreamSubscription::ENTITY_TYPE)->willReturn($subRepo);
        $this->entityManager->method('getNewEntity')->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): StreamSubscription => $this->createEmptySubscription());
        $this->metadata->method('get')->willReturn(true);

        $insertedEntityIds = [];
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())->method('massInsert')->willReturnCallback(
            static function (Collection $collection) use (&$insertedEntityIds): void {
                foreach ($collection as $sub) {
                    $insertedEntityIds[] = (string) $sub->get('entityId');
                }
            }
        );
        $this->entityManager->method('getMapper')->willReturn($mapper);

        $followed = $this->createService()->followEntityCollection('Account', [$acc1, $acc2], 'user1', true);

        $this->assertSame(['acc1', 'acc2'], $followed);
        // Only 'acc2' should be inserted; 'acc1' already has CI-matching subscription 'ACC1'!
        $this->assertSame(['acc2'], $insertedEntityIds);
    }

    private function createTargetEntity(string $entityType, string $id): BaseEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
            ],
        ];

        $entity = new BaseEntity($entityType, $defs, $this->entityManager);
        $entity->set('id', $id);

        return $entity;
    }

    private function createActiveUser(string $id): User
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'isActive' => ['type' => Entity::BOOL],
            ],
        ];

        $user = new User(User::ENTITY_TYPE, $defs, $this->entityManager, $this->createMock(OrmHelper::class));
        $user->set([
            'id' => $id,
            'type' => User::TYPE_REGULAR,
            'isActive' => true,
        ]);

        return $user;
    }

    private function createEmptySubscription(): StreamSubscription
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'entityId' => ['type' => Entity::FOREIGN_ID],
                'entityType' => ['type' => Entity::FOREIGN_TYPE],
                'userId' => ['type' => Entity::FOREIGN_ID],
            ],
        ];

        return new StreamSubscription(StreamSubscription::ENTITY_TYPE, $defs, $this->entityManager);
    }

    private function createSubscriptionEntity(string $userId, string $entityType, string $entityId): StreamSubscription
    {
        $sub = $this->createEmptySubscription();
        $sub->set([
            'userId' => $userId,
            'entityType' => $entityType,
            'entityId' => $entityId,
        ]);

        return $sub;
    }
}
