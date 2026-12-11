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

namespace tests\unit\Espo\Core\MassAction\Actions;

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\MassAction\Actions\MassUnfollow;
use Espo\Core\MassAction\Data;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\ORM\EntityManager;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\Service as StreamService;
use Generator;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MassUnfollowTest extends TestCase
{
    private QueryBuilder&MockObject $queryBuilder;
    private StreamService&MockObject $streamService;
    private EntityManager&MockObject $entityManager;
    private User&MockObject $user;

    protected function setUp(): void
    {
        $this->queryBuilder = $this->createMock(QueryBuilder::class);
        $this->streamService = $this->createMock(StreamService::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->user = $this->createMock(User::class);

        $this->user->method('getId')->willReturn('user-1');
    }

    public function testProcessThrowsForbiddenWhenNonAdminPassesUserId(): void
    {
        $this->user->method('isEffectiveAdmin')->willReturn(false);

        $action = new MassUnfollow(
            $this->queryBuilder,
            $this->streamService,
            $this->entityManager,
            $this->user,
        );

        $this->expectException(Forbidden::class);

        $action->process(
            Params::createWithIds('Account', ['a-1']),
            Data::fromRaw((object) ['userId' => 'other-user']),
        );
    }

    public function testProcessSelectsOnlyIdAndChunksUnfollowEntityIdListBy500(): void
    {
        $params = Params::createWithIds('Account', ['00123']);
        $query = SelectBuilder::create()->from('Account')->build();

        $this->queryBuilder
            ->expects($this->once())
            ->method('build')
            ->with($params)
            ->willReturn($query);

        $entities = [
            $this->createEntity('Account', '00123'),
            $this->createEntity('Account', '45678'),
        ];

        for ($i = 3; $i <= 1005; $i++) {
            $entities[] = $this->createEntity('Account', 'e-' . $i);
        }

        $sthCollection = $this->createSthCollection($entities);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder
            ->expects($this->once())
            ->method('select')
            ->with([Attribute::ID])
            ->willReturnSelf();
        $selectBuilder->expects($this->once())->method('sth')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('find')->willReturn($sthCollection);

        $repository = $this->createMock(RDBRepository::class);
        $repository->expects($this->once())->method('clone')->with($query)->willReturn($selectBuilder);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepository')
            ->with('Account')
            ->willReturn($repository);

        $this->streamService->expects($this->never())->method('unfollowEntity');

        /** @var array<int, list<string>> $chunks */
        $chunks = [];

        $this->streamService
            ->expects($this->exactly(3))
            ->method('unfollowEntityIdList')
            ->willReturnCallback(function (string $entityType, array $idChunk, string $userId) use (&$chunks): bool {
                $this->assertSame('Account', $entityType);
                $this->assertSame('user-1', $userId);

                /** @var list<string> $idChunk */
                $chunks[] = $idChunk;

                return true;
            });

        $action = new MassUnfollow(
            $this->queryBuilder,
            $this->streamService,
            $this->entityManager,
            $this->user,
        );

        $result = $action->process($params, Data::fromRaw((object) []));

        $this->assertCount(3, $chunks);
        $this->assertCount(500, $chunks[0]);
        $this->assertCount(500, $chunks[1]);
        $this->assertCount(5, $chunks[2]);
        $this->assertSame('00123', $chunks[0][0]);
        $this->assertSame('45678', $chunks[0][1]);
        $this->assertSame('e-1005', $chunks[2][4]);

        $this->assertSame(1005, $result->getCount());
        $this->assertCount(1005, $result->getIds());
        $this->assertSame('00123', $result->getIds()[0]);
        $this->assertSame('45678', $result->getIds()[1]);
        $this->assertSame('e-1005', $result->getIds()[1004]);
    }

    public function testProcessEmptyCollectionSkipsUnfollowCallAndReturnsEmptyResult(): void
    {
        $params = Params::createWithIds('Account', []);
        $query = SelectBuilder::create()->from('Account')->build();

        $this->queryBuilder->method('build')->with($params)->willReturn($query);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())->method('select')->with([Attribute::ID])->willReturnSelf();
        $selectBuilder->expects($this->once())->method('sth')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('find')->willReturn($this->createSthCollection([]));

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('clone')->with($query)->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repository);

        $this->streamService->expects($this->never())->method('unfollowEntity');
        $this->streamService->expects($this->never())->method('unfollowEntityIdList');

        $action = new MassUnfollow(
            $this->queryBuilder,
            $this->streamService,
            $this->entityManager,
            $this->user,
        );

        $result = $action->process($params, Data::fromRaw((object) []));

        $this->assertSame(0, $result->getCount());
        $this->assertSame([], $result->getIds());
    }

    public function testProcessAllowsEffectiveAdminToUnfollowForAnotherUser(): void
    {
        $this->user->method('isEffectiveAdmin')->willReturn(true);

        $params = Params::createWithIds('Account', ['a-1']);
        $query = SelectBuilder::create()->from('Account')->build();

        $this->queryBuilder->method('build')->with($params)->willReturn($query);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())->method('select')->with([Attribute::ID])->willReturnSelf();
        $selectBuilder->expects($this->once())->method('sth')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('find')->willReturn(
            $this->createSthCollection([$this->createEntity('Account', 'a-1')]),
        );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('clone')->with($query)->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repository);

        $this->streamService
            ->expects($this->once())
            ->method('unfollowEntityIdList')
            ->with('Account', ['a-1'], 'target-user')
            ->willReturn(true);

        $action = new MassUnfollow(
            $this->queryBuilder,
            $this->streamService,
            $this->entityManager,
            $this->user,
        );

        $result = $action->process($params, Data::fromRaw((object) ['userId' => 'target-user']));

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['a-1'], $result->getIds());
    }

    public function testProcessReturnsEmptyAndAbortsWhenStreamIsDisabled(): void
    {
        $params = Params::createWithIds('Account', ['a-1']);
        $query = SelectBuilder::create()->from('Account')->build();

        $this->queryBuilder->method('build')->with($params)->willReturn($query);

        $yielded = 0;

        /** @var SthCollection<Entity>&MockObject $sthCollection */
        $sthCollection = $this->createMock(SthCollection::class);
        $sthCollection
            ->method('getIterator')
            ->willReturnCallback(function () use (&$yielded): Generator {
                for ($i = 1; $i <= 600; $i++) {
                    $yielded++;
                    yield $this->createEntity('Account', 'a-' . $i);
                }
            });

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->with([Attribute::ID])->willReturnSelf();
        $selectBuilder->method('sth')->willReturnSelf();
        $selectBuilder->method('find')->willReturn($sthCollection);

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('clone')->with($query)->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repository);

        // Stream disabled: unfollowEntityIdList returns false on first chunk -> abort immediately!
        $this->streamService
            ->expects($this->once())
            ->method('unfollowEntityIdList')
            ->willReturn(false);

        $action = new MassUnfollow(
            $this->queryBuilder,
            $this->streamService,
            $this->entityManager,
            $this->user,
        );

        $result = $action->process($params, Data::fromRaw((object) []));

        $this->assertSame(0, $result->getCount());
        $this->assertSame([], $result->getIds());
        $this->assertSame(500, $yielded);
    }

    public function testProcessClearsOrderForUnboundedDistinctQueryAndSkipsSelectNarrowingWhenLimitedDistinctOrdered(): void
    {
        // Case 1: Unbounded DISTINCT + ORDER BY createdAt DESC -> clears ORDER BY so PG 17 SELECT DISTINCT id works!
        $unboundedQuery = SelectBuilder::create()
            ->from('Account')
            ->distinct()
            ->order('createdAt', Order::DESC)
            ->build();

        $this->queryBuilder->method('build')->willReturn($unboundedQuery);

        $selectBuilder1 = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder1->expects($this->once())->method('order')->with([])->willReturnSelf();
        $selectBuilder1->expects($this->once())->method('select')->with([Attribute::ID])->willReturnSelf();
        $selectBuilder1->expects($this->once())->method('sth')->willReturnSelf();
        $selectBuilder1->expects($this->once())->method('find')->willReturn($this->createSthCollection([]));

        $repo1 = $this->createMock(RDBRepository::class);
        $repo1->method('clone')->with($unboundedQuery)->willReturn($selectBuilder1);

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getRDBRepository')->with('Account')->willReturn($repo1);

        $action1 = new MassUnfollow($this->queryBuilder, $this->streamService, $em1, $this->user);
        $action1->process(Params::createWithIds('Account', []), Data::fromRaw((object) []));

        // Verify the cleared query actually compiles clean SQL without ORDER BY on both MySQL and PG 17.
        $clearedQuery = SelectBuilder::create()
            ->clone($unboundedQuery)
            ->order([])
            ->select([Attribute::ID])
            ->build();

        $dataProvider = $this->createMock(\Espo\ORM\MetadataDataProvider::class);
        $dataProvider->method('get')->willReturn([
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'createdAt' => ['type' => Entity::DATETIME],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
            ],
        ]);
        $ormMetadata = new \Espo\ORM\Metadata($dataProvider);
        $entityFactory = $this->createMock(\Espo\ORM\EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $type): Entity => new BaseEntity($type, [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'createdAt' => ['type' => Entity::DATETIME],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
            ], $this->entityManager)
        );
        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(static fn (string $v): string => "'" . $v . "'");

        $mysqlSql = (new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata))->compose($clearedQuery);
        $pgsqlSql = (new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata))->compose($clearedQuery);

        $this->assertStringNotContainsString('ORDER BY', $mysqlSql);
        $this->assertStringNotContainsString('ORDER BY', $pgsqlSql);
        $this->assertStringContainsString('SELECT DISTINCT account.id AS `id`', $mysqlSql);
        $this->assertStringContainsString('SELECT DISTINCT "account"."id" AS "id"', $pgsqlSql);

        // Case 2: Limited DISTINCT + ORDER BY -> preserves ORDER BY and skips narrowing select([id]).
        $limitedQuery = SelectBuilder::create()
            ->from('Account')
            ->distinct()
            ->order('createdAt', Order::DESC)
            ->limit(0, 10)
            ->build();

        $qb2 = $this->createMock(QueryBuilder::class);
        $qb2->method('build')->willReturn($limitedQuery);

        $selectBuilder2 = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder2->expects($this->never())->method('order');
        $selectBuilder2->expects($this->never())->method('select');
        $selectBuilder2->expects($this->once())->method('sth')->willReturnSelf();
        $selectBuilder2->expects($this->once())->method('find')->willReturn($this->createSthCollection([]));

        $repo2 = $this->createMock(RDBRepository::class);
        $repo2->method('clone')->with($limitedQuery)->willReturn($selectBuilder2);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getRDBRepository')->with('Account')->willReturn($repo2);

        $action2 = new MassUnfollow($qb2, $this->streamService, $em2, $this->user);
        $action2->process(Params::createWithIds('Account', []), Data::fromRaw((object) []));
    }

    private function createEntity(string $entityType, string $id): BaseEntity
    {
        $entity = new BaseEntity($entityType, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
            ],
        ], $this->entityManager);
        $entity->set('id', $id);

        return $entity;
    }

    /**
     * @param list<Entity> $entities
     * @return SthCollection<Entity>
     */
    private function createSthCollection(array $entities): SthCollection
    {
        /** @var SthCollection<Entity>&MockObject $collection */
        $collection = $this->createMock(SthCollection::class);
        $collection
            ->method('getIterator')
            ->willReturnCallback(static function () use ($entities): Generator {
                foreach ($entities as $entity) {
                    yield $entity;
                }
            });

        return $collection;
    }
}
