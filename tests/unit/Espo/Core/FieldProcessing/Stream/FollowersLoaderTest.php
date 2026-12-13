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

namespace tests\unit\Espo\Core\FieldProcessing\Stream;

use Espo\Core\Acl;
use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\FieldProcessing\Stream\FollowersLoader;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Union;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Stream\Service as StreamService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class FollowersLoaderTest extends TestCase
{
    /** @var StreamService&MockObject */
    private StreamService $streamService;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    private User $user;
    /** @var Acl&MockObject */
    private Acl $acl;
    /** @var Config&MockObject */
    private Config $config;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;
    private FollowersLoader $loader;

    protected function setUp(): void
    {
        $this->streamService = $this->createMock(StreamService::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->user = $this->createUser('u1', User::TYPE_REGULAR);
        $this->acl = $this->createMock(Acl::class);
        $this->config = $this->createMock(Config::class);
        $this->queryExecutor = $this->createMock(QueryExecutor::class);

        $this->entityManager = $this->createMock(EntityManager::class);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);

        $this->loader = new FollowersLoader(
            $this->streamService,
            $this->metadata,
            $this->user,
            $this->acl,
            $this->config,
            $this->entityManager,
        );
    }

    private function createUser(?string $id, string $type = User::TYPE_REGULAR): User
    {
        $user = new User(
            'User',
            [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'userName' => ['type' => AttributeType::VARCHAR],
                    'name' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class),
        );

        if ($id !== null) {
            $user->set('id', $id);
        }

        $user->set('type', $type);
        $user->setAsNotNew();
        $user->setAsFetched();

        return $user;
    }

    private function createEntity(
        string $entityType,
        mixed $id = null,
        bool $hasIsFollowed = true,
    ): CoreEntity {
        $attributes = [
            'id' => ['type' => AttributeType::ID],
            Field::FOLLOWERS . 'Ids' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
            Field::FOLLOWERS . 'Names' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
        ];

        if ($hasIsFollowed) {
            $attributes[Field::IS_FOLLOWED] = ['type' => AttributeType::BOOL, 'notStorable' => true];
        }

        $entity = new CoreEntity($entityType, ['attributes' => $attributes]);

        if ($id !== null) {
            $entity->set('id', $id);
            $entity->setAsNotNew();
            $entity->setAsFetched();
        }

        return $entity;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function createStatement(array $rows): PDOStatement
    {
        $stmt = $this->createMock(PDOStatement::class);
        $index = 0;

        $stmt->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturnCallback(function () use ($rows, &$index): array|false {
                if (!isset($rows[$index])) {
                    return false;
                }

                return $rows[$index++];
            });

        return $stmt;
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer}
     */
    private function createQueryComposers(): array
    {
        $rawDefs = [
            StreamSubscription::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'entityId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::VARCHAR],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            User::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'userName' => ['type' => AttributeType::VARCHAR],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'name' => [
                        'type' => AttributeType::VARCHAR,
                        'notStorable' => true,
                        'select' => [
                            'select' => "NULLIF:(TRIM:(CONCAT:(IFNULL:(firstName, ''), ' ', IFNULL:(lastName, ''))), '')",
                        ],
                        'order' => [
                            'order' => [
                                ['firstName', '{direction}'],
                                ['lastName', '{direction}'],
                            ],
                        ],
                        'dependeeAttributeList' => ['userName'],
                    ],
                    'isActive' => ['type' => AttributeType::BOOL],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ];

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($rawDefs);
        $ormMetadata = new OrmMetadata($metadataDataProvider);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            fn (string $value): string => "'" . str_replace("'", "\\'", $value) . "'"
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $type): CoreEntity => new CoreEntity($type, ['attributes' => $rawDefs[$type]['attributes']])
        );

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata),
        ];
    }

    public function testImplementsBatchLoader(): void
    {
        $this->assertInstanceOf(BatchLoader::class, $this->loader);
    }

    public function testConstructorIsBackwardCompatibleAndFallsBackWhenNoEntityManager(): void
    {
        $legacyLoader = new FollowersLoader(
            $this->streamService,
            $this->metadata,
            $this->user,
            $this->acl,
            $this->config,
        );

        $a1 = $this->createEntity('Account', 'a1');
        $a2 = $this->createEntity('Account', 'a2');

        $this->metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);
        $this->acl->method('checkEntityStream')->willReturn(true);
        $this->config->method('get')->with('recordFollowersLoadLimit')->willReturn(6);

        $this->streamService->expects($this->exactly(2))
            ->method('checkIsFollowed')
            ->willReturnMap([
                [$a1, null, true],
                [$a2, null, false],
            ]);
        $this->streamService->expects($this->exactly(2))
            ->method('getEntityFollowers')
            ->willReturn(['idList' => ['u1'], 'nameMap' => (object) ['u1' => 'Alice']]);

        $legacyLoader->processBatch([$a1, $a2], Params::create());

        $this->assertTrue($a1->get(Field::IS_FOLLOWED));
        $this->assertFalse($a2->get(Field::IS_FOLLOWED));
        $this->assertSame(['u1'], $a1->get('followersIds'));
        $this->assertSame(['u1'], $a2->get('followersIds'));
    }

    public function testProcessBatchEmptyListDoesNotQuery(): void
    {
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([], Params::create());
    }

    public function testProcessBatchLoadsIsFollowedAndFollowersInTwoQueriesAndVerifiesMysqlAndPgSql(): void
    {
        $a1 = $this->createEntity('Account', 'a1');
        $a1Dup = $this->createEntity('Account', 'a1');
        $a2 = $this->createEntity('Account', 'a2');

        $this->metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);
        $this->acl->method('checkEntityStream')->willReturn(true);
        $this->config->method('get')->with('recordFollowersLoadLimit')->willReturn(2);

        $this->streamService->expects($this->never())->method('checkIsFollowed');
        $this->streamService->expects($this->never())->method('getEntityFollowers');

        /** @var array<int, Select|Union> $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                if ($query instanceof Select && $query->getFrom() === StreamSubscription::ENTITY_TYPE) {
                    $executedQueries[] = $query;

                    return $this->createStatement([
                        ['entityId' => 'a1'],
                    ]);
                }

                $this->assertInstanceOf(Union::class, $query);
                $executedQueries[] = $query;

                // Branch 0 = a1, Branch 1 = a2. Returns 3 rows for branch 0 -> defense-in-depth cap at limit=2;
                // tests stringified branchIndex ('0'), userName fallback when name is null.
                return $this->createStatement([
                    ['__branchIndex' => '0', 'id' => 'u1', 'name' => null, 'userName' => 'admin'],
                    ['__branchIndex' => 0, 'id' => 'u2', 'name' => 'Bob Smith', 'userName' => 'bob'],
                    ['__branchIndex' => 0, 'id' => 'u3', 'name' => 'Carol White', 'userName' => 'carol'],
                ]);
            });

        $this->loader->processBatch([$a1, $a1Dup, $a2], Params::create());

        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();

        // Query 1: isFollowed
        $this->assertInstanceOf(Select::class, $executedQueries[0]);
        $mysqlIsFollowed = $mysqlComposer->composeSelect($executedQueries[0]);
        $pgIsFollowed = $pgComposer->composeSelect($executedQueries[0]);

        $this->assertStringContainsString('FROM `stream_subscription`', $mysqlIsFollowed);
        $this->assertStringContainsString("stream_subscription.user_id = 'u1'", $mysqlIsFollowed);
        $this->assertStringContainsString("stream_subscription.entity_type = 'Account'", $mysqlIsFollowed);
        $this->assertStringContainsString("stream_subscription.entity_id IN ('a1','a2')", $mysqlIsFollowed);
        $this->assertStringContainsString('stream_subscription.deleted = 0', $mysqlIsFollowed);

        $this->assertStringContainsString('FROM "stream_subscription"', $pgIsFollowed);
        $this->assertStringContainsString('"stream_subscription"."user_id" = \'u1\'', $pgIsFollowed);
        $this->assertStringContainsString('"stream_subscription"."entity_type" = \'Account\'', $pgIsFollowed);
        $this->assertStringContainsString('"stream_subscription"."entity_id" IN (\'a1\',\'a2\')', $pgIsFollowed);
        $this->assertStringContainsString('"stream_subscription"."deleted" = false', $pgIsFollowed);

        // Query 2: SQL-capped UNION ALL + EXISTS followers query
        $this->assertInstanceOf(Union::class, $executedQueries[1]);
        $mysqlFollowers = $mysqlComposer->composeUnion($executedQueries[1]);
        $pgFollowers = $pgComposer->composeUnion($executedQueries[1]);

        $this->assertStringContainsString('UNION ALL', $mysqlFollowers);
        $this->assertStringContainsString('FROM `user` AS `user`', $mysqlFollowers);
        $this->assertStringContainsString('EXISTS (SELECT 1 AS `1` FROM `stream_subscription` AS `subscription`', $mysqlFollowers);
        $this->assertStringContainsString("subscription.entity_id = 'a1'", $mysqlFollowers);
        $this->assertStringContainsString("subscription.entity_id = 'a2'", $mysqlFollowers);
        $this->assertStringContainsString('subscription.deleted = 0', $mysqlFollowers);
        $this->assertStringContainsString('user.is_active = 1', $mysqlFollowers);
        $this->assertStringContainsString('user.deleted = 0', $mysqlFollowers);
        $this->assertStringContainsString("FIELD(user.id, 'u1')", $mysqlFollowers);
        $this->assertStringContainsString('LIMIT 0, 2)', $mysqlFollowers);

        $this->assertStringContainsString('UNION ALL', $pgFollowers);
        $this->assertStringContainsString('FROM "user" AS "user"', $pgFollowers);
        $this->assertStringContainsString('EXISTS (SELECT 1 AS "1" FROM "stream_subscription" AS "subscription"', $pgFollowers);
        $this->assertStringContainsString('"subscription"."entity_id" = \'a1\'', $pgFollowers);
        $this->assertStringContainsString('"subscription"."entity_id" = \'a2\'', $pgFollowers);
        $this->assertStringContainsString('"subscription"."deleted" = false', $pgFollowers);
        $this->assertStringContainsString('"user"."is_active" = true', $pgFollowers);
        $this->assertStringContainsString('"user"."deleted" = false', $pgFollowers);
        $this->assertStringContainsString('CASE WHEN "user"."id" = \'u1\' THEN 1 ELSE 0 END', $pgFollowers);
        $this->assertStringContainsString('LIMIT 2 OFFSET 0)', $pgFollowers);

        // Verify parity & limit cap + userName fallback + object cloning
        $this->assertTrue($a1->get(Field::IS_FOLLOWED));
        $this->assertSame(['u1', 'u2'], $a1->get('followersIds'));
        $this->assertEquals((object) ['u1' => 'admin', 'u2' => 'Bob Smith'], $a1->get('followersNames'));

        $this->assertTrue($a1Dup->get(Field::IS_FOLLOWED));
        $this->assertSame(['u1', 'u2'], $a1Dup->get('followersIds'));
        $this->assertNotSame($a1->get('followersNames'), $a1Dup->get('followersNames'));

        $this->assertFalse($a2->get(Field::IS_FOLLOWED));
        $this->assertSame([], $a2->get('followersIds'));
        $this->assertEquals((object) [], $a2->get('followersNames'));
    }

    public function testProcessBatchRespectsPortalUserStreamScopeAndAclChecks(): void
    {
        // Portal user: loads isFollowed ONLY, NEVER queries followers!
        $portalUser = $this->createUser('p1', User::TYPE_PORTAL);
        $portalLoader = new FollowersLoader(
            $this->streamService,
            $this->metadata,
            $portalUser,
            $this->acl,
            $this->config,
            $this->entityManager,
        );

        $a1 = $this->createEntity('Account', 'a1');
        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([['entityId' => 'a1']]));

        $portalLoader->processBatch([$a1], Params::create());

        $this->assertTrue($a1->get(Field::IS_FOLLOWED));
        $this->assertFalse($a1->has('followersIds'));
        $this->assertFalse($a1->has('followersNames'));

        // Regular user: ACL allows acc1, denies acc2; non-stream Task skips followers
        $accAllowed = $this->createEntity('Account', 'acc1');
        $accDenied = $this->createEntity('Account', 'acc2');
        $taskNoStream = $this->createEntity('Task', 't1');

        $queryExecutor2 = $this->createMock(QueryExecutor::class);
        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em2->method('getQueryExecutor')->willReturn($queryExecutor2);

        $metadata2 = $this->createMock(Metadata::class);
        $metadata2->method('get')->willReturnCallback(
            fn (array $path): bool => $path === ['scopes', 'Account', 'stream']
        );

        $acl2 = $this->createMock(Acl::class);
        $acl2->method('checkEntityStream')->willReturnCallback(
            fn (Entity $e): bool => $e->getId() === 'acc1'
        );

        $config2 = $this->createMock(Config::class);
        $config2->method('get')->with('recordFollowersLoadLimit')->willReturn(6);

        $followersSql = '';
        [$mysqlComposer] = $this->createQueryComposers();

        // 2 isFollowed queries (Account, Task) + 1 single-branch Select followers query (Account, only acc1)
        $queryExecutor2->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$followersSql, $mysqlComposer): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);

                if ($query->getFrom() === User::ENTITY_TYPE) {
                    $followersSql = $mysqlComposer->composeSelect($query);

                    return $this->createStatement([
                        ['__branchIndex' => 0, 'id' => 'u1', 'name' => 'Alice', 'userName' => 'alice'],
                    ]);
                }

                return $this->createStatement([]);
            });

        $loader2 = new FollowersLoader(
            $this->streamService,
            $metadata2,
            $this->user,
            $acl2,
            $config2,
            $em2,
        );

        $loader2->processBatch([$accAllowed, $accDenied, $taskNoStream], Params::create());

        $this->assertStringContainsString("subscription.entity_id = 'acc1'", $followersSql);
        $this->assertStringNotContainsString('acc2', $followersSql);
        $this->assertStringContainsString('LIMIT 0, 6', $followersSql);
        $this->assertSame(['u1'], $accAllowed->get('followersIds'));
        $this->assertFalse($accDenied->has('followersIds'));
        $this->assertFalse($taskNoStream->has('followersIds'));
        $this->assertFalse($accDenied->get(Field::IS_FOLLOWED));
        $this->assertFalse($taskNoStream->get(Field::IS_FOLLOWED));
    }

    public function testProcessBatchRespectsZeroConfigLimitFallbackTo200(): void
    {
        $a1 = $this->createEntity('Account', 'a1', hasIsFollowed: false);

        $this->metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);
        $this->acl->method('checkEntityStream')->willReturn(true);
        $this->config->method('get')->with('recordFollowersLoadLimit')->willReturn(0);

        $rows = [];

        for ($i = 1; $i <= 205; $i++) {
            $rows[] = ['__branchIndex' => 0, 'id' => 'u' . $i, 'name' => 'User ' . $i, 'userName' => 'u' . $i];
        }

        $capturedLimit = null;

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedLimit, $rows): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedLimit = $query->getLimit();

                return $this->createStatement($rows);
            });

        $this->loader->processBatch([$a1], Params::create());

        $this->assertSame(200, $capturedLimit);
        $this->assertCount(200, $a1->get('followersIds'));
    }

    public function testProcessBatchPreservesNumericStringIdsZeroLeadingZerosAndSkipsInvalidIds(): void
    {
        $e0 = $this->createEntity('Account', '0');
        $e01 = $this->createEntity('Account', '01');
        $e1 = $this->createEntity('Account', '1');
        $eNoId = $this->createEntity('Account', null);
        $eEmpty = $this->createEntity('Account', '');

        $this->metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);
        $this->acl->method('checkEntityStream')->willReturn(true);
        $this->config->method('get')->with('recordFollowersLoadLimit')->willReturn(6);

        $isFollowedIds = [];
        $followersSql = '';
        [$mysqlComposer] = $this->createQueryComposers();

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$isFollowedIds, &$followersSql, $mysqlComposer): PDOStatement {
                if ($query instanceof Select && $query->getFrom() === StreamSubscription::ENTITY_TYPE) {
                    $isFollowedIds = $query->getRaw()['whereClause']['entityId'] ?? [];

                    return $this->createStatement([
                        ['entityId' => '0'],
                        ['entityId' => '01'],
                    ]);
                }

                $this->assertInstanceOf(Union::class, $query);
                $followersSql = $mysqlComposer->composeUnion($query);

                return $this->createStatement([
                    ['__branchIndex' => 0, 'id' => 'u1', 'name' => 'Zero User', 'userName' => 'u1'],
                    ['__branchIndex' => 1, 'id' => 'u2', 'name' => 'ZeroOne User', 'userName' => 'u2'],
                    ['__branchIndex' => 2, 'id' => 'u3', 'name' => 'One User', 'userName' => 'u3'],
                ]);
            });

        $this->loader->processBatch([$e0, $e01, $e1, $eNoId, $eEmpty], Params::create());

        $this->assertSame(['0', '01', '1'], $isFollowedIds);
        $this->assertStringContainsString("subscription.entity_id = '0'", $followersSql);
        $this->assertStringContainsString("subscription.entity_id = '01'", $followersSql);
        $this->assertStringContainsString("subscription.entity_id = '1'", $followersSql);
        $this->assertTrue($e0->get(Field::IS_FOLLOWED));
        $this->assertTrue($e01->get(Field::IS_FOLLOWED));
        $this->assertFalse($e1->get(Field::IS_FOLLOWED));
        $this->assertSame(['u1'], $e0->get('followersIds'));
        $this->assertSame(['u2'], $e01->get('followersIds'));
        $this->assertSame(['u3'], $e1->get('followersIds'));
        $this->assertFalse($eNoId->has(Field::IS_FOLLOWED));
        $this->assertFalse($eEmpty->has(Field::IS_FOLLOWED));
    }

    public function testProcessBatchChunksIsFollowedAt500AndFollowersUnionAt50(): void
    {
        $entities = [];

        for ($i = 1; $i <= 505; $i++) {
            $entities[] = $this->createEntity('Account', 'a' . $i);
        }

        $this->metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);
        $this->acl->method('checkEntityStream')->willReturn(true);
        $this->config->method('get')->with('recordFollowersLoadLimit')->willReturn(6);

        $isFollowedChunks = [];
        $followersChunks = [];

        // 2 isFollowed chunks (500, 5) + 11 followers UNION ALL chunks (10 x 50, 5) = 13 queries
        $this->queryExecutor
            ->expects($this->exactly(13))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$isFollowedChunks, &$followersChunks): PDOStatement {
                if ($query instanceof Select && $query->getFrom() === StreamSubscription::ENTITY_TYPE) {
                    $isFollowedChunks[] = count($query->getRaw()['whereClause']['entityId'] ?? []);
                } else {
                    $this->assertInstanceOf(Union::class, $query);
                    $followersChunks[] = count($query->getRaw()['queries'] ?? []);
                }

                return $this->createStatement([]);
            });

        $this->loader->processBatch($entities, Params::create());

        $this->assertSame([500, 5], $isFollowedChunks);
        $this->assertSame([50, 50, 50, 50, 50, 50, 50, 50, 50, 50, 5], $followersChunks);
    }

    public function testProcessBatchHandlesMariaDbCaseInsensitiveMatchAndPreservesPgCaseSensitivity(): void
    {
        $this->metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);
        $this->acl->method('checkEntityStream')->willReturn(true);
        $this->config->method('get')->with('recordFollowersLoadLimit')->willReturn(6);

        $ciEntity = $this->createEntity('Account', 'AbC1');
        $upper = $this->createEntity('Account', 'AbC1');
        $lower = $this->createEntity('Account', 'abc1');

        $this->queryExecutor
            ->expects($this->exactly(4))
            ->method('execute')
            ->willReturnOnConsecutiveCalls(
                $this->createStatement([['entityId' => 'abc1']]),
                $this->createStatement([['__branchIndex' => 0, 'id' => 'u1', 'name' => 'Alice', 'userName' => 'alice']]),
                $this->createStatement([['entityId' => 'abc1']]),
                // Branch 0 = 'AbC1' (empty under PG CS), Branch 1 = 'abc1' (matched)
                $this->createStatement([['__branchIndex' => 1, 'id' => 'u1', 'name' => 'Alice', 'userName' => 'alice']]),
            );

        $this->loader->processBatch([$ciEntity], Params::create());
        $this->assertTrue($ciEntity->get(Field::IS_FOLLOWED));
        $this->assertSame(['u1'], $ciEntity->get('followersIds'));

        $this->loader->processBatch([$upper, $lower], Params::create());
        $this->assertFalse($upper->get(Field::IS_FOLLOWED));
        $this->assertSame([], $upper->get('followersIds'));
        $this->assertTrue($lower->get(Field::IS_FOLLOWED));
        $this->assertSame(['u1'], $lower->get('followersIds'));
    }

    public function testProcessBatchIsFollowedResolvesCaseInsensitiveRowsPerChunkWithoutCrossChunkPollution(): void
    {
        $this->metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(false);

        $firstChunkEntity = $this->createEntity('Account', 'AbC1');
        $entities = [$firstChunkEntity];

        for ($i = 1; $i <= 499; $i++) {
            $entities[] = $this->createEntity('Account', 'pad_' . $i);
        }

        $secondChunkEntity = $this->createEntity('Account', 'abc1');
        $entities[] = $secondChunkEntity;

        $callIndex = 0;

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function () use (&$callIndex): PDOStatement {
                $callIndex++;

                if ($callIndex === 1) {
                    return $this->createStatement([['entityId' => 'abc1']]);
                }

                return $this->createStatement([]);
            });

        $this->loader->processBatch($entities, Params::create());

        $this->assertTrue($firstChunkEntity->get(Field::IS_FOLLOWED));
        $this->assertFalse($secondChunkEntity->get(Field::IS_FOLLOWED));
    }
}
