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

namespace tests\unit\Espo\Core\FieldProcessing\Stars;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\FieldProcessing\Stars\StarLoader;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Entities\StarSubscription;
use Espo\Entities\User;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Stars\StarService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class StarLoaderTest extends TestCase
{
    /** @var StarService&MockObject */
    private StarService $service;
    private User $user;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;
    private StarLoader $loader;

    protected function setUp(): void
    {
        $this->service = $this->createMock(StarService::class);
        $this->user = $this->createUser('u1');
        $this->queryExecutor = $this->createMock(QueryExecutor::class);

        $this->entityManager = $this->createMock(EntityManager::class);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);

        $this->loader = new StarLoader($this->service, $this->user, $this->entityManager);
    }

    private function createUser(?string $id): User
    {
        $user = new User(
            'User',
            [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class),
        );

        if ($id !== null) {
            $user->set('id', $id);
            $user->setAsNotNew();
            $user->setAsFetched();
        }

        return $user;
    }

    private function createEntity(
        string $entityType,
        mixed $id = null,
        bool $hasIsStarredAttribute = true,
        ?bool $prePopulatedIsStarred = null,
    ): CoreEntity {
        $attributes = [
            'id' => ['type' => AttributeType::ID],
        ];

        if ($hasIsStarredAttribute) {
            $attributes[Field::IS_STARRED] = [
                'type' => AttributeType::BOOL,
                'notStorable' => true,
            ];
        }

        $entity = new CoreEntity($entityType, ['attributes' => $attributes]);

        if ($id !== null) {
            $entity->set('id', $id);
            $entity->setAsNotNew();
            $entity->setAsFetched();
        }

        if ($prePopulatedIsStarred !== null) {
            $entity->set(Field::IS_STARRED, $prePopulatedIsStarred);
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
            StarSubscription::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'entityId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::VARCHAR],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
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
        $legacyLoader = new StarLoader($this->service, $this->user);

        $a1 = $this->createEntity('Account', 'a1');
        $a2 = $this->createEntity('Account', 'a2');

        $this->service->method('isEnabled')->with('Account')->willReturn(true);
        $this->service->expects($this->exactly(2))
            ->method('isStarred')
            ->willReturnMap([
                [$a1, $this->user, true],
                [$a2, $this->user, false],
            ]);

        $legacyLoader->processBatch([$a1, $a2], Params::create());

        $this->assertTrue($a1->get(Field::IS_STARRED));
        $this->assertFalse($a2->get(Field::IS_STARRED));
    }

    public function testProcessBatchEmptyListDoesNotQuery(): void
    {
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([], Params::create());
    }

    public function testProcessBatchQueriesAndRefreshesPrePopulatedEligibleEntitiesAndVerifiesMysqlAndPgSql(): void
    {
        $a1 = $this->createEntity('Account', 'a1');
        $a2 = $this->createEntity('Account', 'a2');
        $aPreTrue = $this->createEntity('Account', 'a3', true, true);
        $aPreFalse = $this->createEntity('Account', 'a4', true, false);
        $aNoAttr = $this->createEntity('Account', 'a5', false);
        $aNoId = $this->createEntity('Account', null);
        $aEmptyId = $this->createEntity('Account', '');
        $disabled = $this->createEntity('Task', 't1');

        $this->service->method('isEnabled')->willReturnCallback(
            fn (string $type): bool => $type === 'Account'
        );
        $this->service->expects($this->never())->method('isStarred');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                // a3 had stale true -> refreshed to false; a4 had default false -> refreshed to true.
                return $this->createStatement([
                    ['entityId' => 'a1'],
                    ['entityId' => 'a4'],
                ]);
            });

        $this->loader->processBatch(
            [$a1, $a2, $aPreTrue, $aPreFalse, $aNoAttr, $aNoId, $aEmptyId, $disabled],
            Params::create(),
        );

        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();
        $mysqlSql = $mysqlComposer->composeSelect($executedQueries[0]);
        $pgSql = $pgComposer->composeSelect($executedQueries[0]);

        $this->assertStringContainsString('FROM `star_subscription`', $mysqlSql);
        $this->assertStringContainsString("star_subscription.user_id = 'u1'", $mysqlSql);
        $this->assertStringContainsString("star_subscription.entity_type = 'Account'", $mysqlSql);
        $this->assertStringContainsString("star_subscription.entity_id IN ('a1','a2','a3','a4')", $mysqlSql);
        $this->assertStringContainsString('star_subscription.deleted = 0', $mysqlSql);

        $this->assertStringContainsString('FROM "star_subscription"', $pgSql);
        $this->assertStringContainsString('"star_subscription"."user_id" = \'u1\'', $pgSql);
        $this->assertStringContainsString('"star_subscription"."entity_type" = \'Account\'', $pgSql);
        $this->assertStringContainsString('"star_subscription"."entity_id" IN (\'a1\',\'a2\',\'a3\',\'a4\')', $pgSql);
        $this->assertStringContainsString('"star_subscription"."deleted" = false', $pgSql);

        $this->assertTrue($a1->get(Field::IS_STARRED));
        $this->assertFalse($a2->get(Field::IS_STARRED));
        $this->assertFalse($aPreTrue->get(Field::IS_STARRED));
        $this->assertTrue($aPreFalse->get(Field::IS_STARRED));
        $this->assertFalse($aNoAttr->has(Field::IS_STARRED));
        $this->assertFalse($aNoId->has(Field::IS_STARRED));
        $this->assertFalse($aEmptyId->has(Field::IS_STARRED));
        $this->assertFalse($disabled->has(Field::IS_STARRED));
    }

    public function testProcessBatchPreservesNumericStringIdsZeroAndLeadingZeros(): void
    {
        $e0 = $this->createEntity('Account', '0');
        $e01 = $this->createEntity('Account', '01');
        $e1 = $this->createEntity('Account', '1');

        $this->service->method('isEnabled')->with('Account')->willReturn(true);

        $capturedIds = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedIds): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedIds = $query->getRaw()['whereClause']['entityId'] ?? [];

                return $this->createStatement([
                    ['entityId' => '0'],
                    ['entityId' => '01'],
                ]);
            });

        $this->loader->processBatch([$e0, $e01, $e1], Params::create());

        $this->assertSame(['0', '01', '1'], $capturedIds);
        $this->assertTrue($e0->get(Field::IS_STARRED));
        $this->assertTrue($e01->get(Field::IS_STARRED));
        $this->assertFalse($e1->get(Field::IS_STARRED));
    }

    public function testProcessBatchChunksAt500Ids(): void
    {
        $entities = [];

        for ($i = 1; $i <= 505; $i++) {
            $entities[] = $this->createEntity('Account', 'a' . $i);
        }

        $this->service->method('isEnabled')->with('Account')->willReturn(true);

        $chunkSizes = [];

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$chunkSizes): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $chunkSizes[] = count($query->getRaw()['whereClause']['entityId'] ?? []);

                return $this->createStatement([]);
            });

        $this->loader->processBatch($entities, Params::create());

        $this->assertSame([500, 5], $chunkSizes);
    }

    public function testProcessBatchHandlesMariaDbCaseInsensitiveMatchAndPreservesPgCaseSensitivity(): void
    {
        $this->service->method('isEnabled')->with('Account')->willReturn(true);

        $ciEntity = $this->createEntity('Account', 'AbC1');
        $upper = $this->createEntity('Account', 'AbC1');
        $lower = $this->createEntity('Account', 'abc1');

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnOnConsecutiveCalls(
                $this->createStatement([['entityId' => 'abc1']]),
                $this->createStatement([['entityId' => 'abc1']]),
            );

        $this->loader->processBatch([$ciEntity], Params::create());
        $this->assertTrue($ciEntity->get(Field::IS_STARRED));

        $this->loader->processBatch([$upper, $lower], Params::create());
        $this->assertFalse($upper->get(Field::IS_STARRED));
        $this->assertTrue($lower->get(Field::IS_STARRED));
    }

    public function testProcessBatchResolvesCaseInsensitiveRowsPerChunkWithoutCrossChunkPollution(): void
    {
        $this->service->method('isEnabled')->with('Account')->willReturn(true);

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
            ->willReturnCallback(function (Query $query) use (&$callIndex): PDOStatement {
                $callIndex++;

                // Chunk 1 queries 'AbC1' (not 'abc1'); MariaDB CI returns 'abc1' -> must match 'AbC1', NOT 'abc1' in chunk 2!
                if ($callIndex === 1) {
                    return $this->createStatement([['entityId' => 'abc1']]);
                }

                // Chunk 2 queries 'abc1' and finds no star subscription.
                return $this->createStatement([]);
            });

        $this->loader->processBatch($entities, Params::create());

        $this->assertTrue($firstChunkEntity->get(Field::IS_STARRED));
        $this->assertFalse($secondChunkEntity->get(Field::IS_STARRED));
    }

    public function testProcessBatchUserWithoutIdSetsFalseWithoutQuery(): void
    {
        $loader = new StarLoader($this->service, $this->createUser(null), $this->entityManager);
        $a1 = $this->createEntity('Account', 'a1');

        $this->service->method('isEnabled')->with('Account')->willReturn(true);
        $this->queryExecutor->expects($this->never())->method('execute');

        $loader->processBatch([$a1], Params::create());

        $this->assertFalse($a1->get(Field::IS_STARRED));
    }
}
