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

namespace tests\unit\Espo\Tools\Pipeline;

use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\ORM\DatabaseParams;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\EventDispatcher;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\SqlExecutor;
use Espo\ORM\Metadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\PDO\PDOProvider;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\QueryComposer\QueryComposerFactory;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RepositoryFactory;
use Espo\ORM\Value\AttributeExtractorFactory;
use Espo\ORM\Value\ValueFactoryFactory;
use Espo\Tools\Pipeline\CacheClearer;
use Espo\Tools\Pipeline\MoveService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class MoveServiceTest extends TestCase
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $tables = [];

    /** @var string[] */
    private array $events = [];

    private bool $hasActiveCursor = false;
    private bool $writeDuringOpenCursorDetected = false;
    private bool $inTransaction = false;

    /** @var array<string, array<string, array<string, mixed>>>|null */
    private ?array $txSnapshot = null;

    private int $failNextUpdateCount = 0;

    private EntityManager $entityManager;
    private CacheClearer $cacheClearer;
    private MoveService $service;

    protected function setUp(): void
    {
        $this->tables = [
            'pipeline' => [],
            'pipeline_stage' => [],
        ];
        $this->events = [];
        $this->hasActiveCursor = false;
        $this->writeDuringOpenCursorDetected = false;
        $this->inTransaction = false;
        $this->txSnapshot = null;
        $this->failNextUpdateCount = 0;

        $ormMetadata = [
            Pipeline::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'order' => ['type' => Entity::INT],
                    'entityType' => ['type' => Entity::VARCHAR],
                    'field' => ['type' => Entity::VARCHAR],
                    'status' => ['type' => Entity::VARCHAR],
                    'isAvailableForAll' => ['type' => Entity::BOOL, 'default' => true],
                ],
                'relations' => [],
            ],
            PipelineStage::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'order' => ['type' => Entity::INT],
                    'pipelineId' => ['type' => Entity::FOREIGN_ID],
                    'mappedStatus' => ['type' => Entity::VARCHAR],
                ],
                'relations' => [],
            ],
        ];

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($ormMetadata);
        $metadata = new Metadata($metadataDataProvider);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            fn (string $v): string => "'" . str_replace("'", "''", $v) . "'"
        );
        $pdo->method('beginTransaction')->willReturnCallback(function (): bool {
            $this->inTransaction = true;
            $this->txSnapshot = $this->tables;
            $this->events[] = 'BEGIN';

            return true;
        });
        $pdo->method('commit')->willReturnCallback(function (): bool {
            $this->inTransaction = false;
            $this->txSnapshot = null;
            $this->events[] = 'COMMIT';

            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(function (): bool {
            $this->inTransaction = false;

            if ($this->txSnapshot !== null) {
                $this->tables = $this->txSnapshot;
                $this->txSnapshot = null;
            }

            $this->events[] = 'ROLLBACK';

            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(fn (): bool => $this->inTransaction);
        $pdo->method('exec')->willReturnCallback(function (string $sql): int {
            $this->events[] = $sql;

            return 0;
        });

        $pdoProvider = $this->createMock(PDOProvider::class);
        $pdoProvider->method('get')->willReturn($pdo);

        $relationsMap = new RelationsMap();

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            function (string $entityType) use ($metadata): Entity {
                $defs = $metadata->get($entityType) ?? [];
                $className = $entityType === Pipeline::ENTITY_TYPE
                    ? Pipeline::class
                    : PipelineStage::class;

                return new $className($entityType, $defs, $this->entityManager);
            }
        );

        $queryComposer = new PostgresqlQueryComposer($pdo, $entityFactory, $metadata);
        $queryComposerFactory = $this->createMock(QueryComposerFactory::class);
        $queryComposerFactory->method('create')->willReturn($queryComposer);

        $repositoryFactory = $this->createMock(RepositoryFactory::class);
        $repositoryFactory->method('create')->willReturnCallback(
            fn (string $entityType): RDBRepository =>
                new RDBRepository($entityType, $this->entityManager, $entityFactory)
        );

        $sqlExecutor = $this->createMock(SqlExecutor::class);
        $sqlExecutor->method('execute')->willReturnCallback(
            fn (string $sql, bool $rerunIfDeadlock = false): PDOStatement => $this->executeFakeSql($sql)
        );

        $this->entityManager = new EntityManager(
            databaseParams: DatabaseParams::create()->withPlatform('Postgresql'),
            metadata: $metadata,
            repositoryFactory: $repositoryFactory,
            entityFactory: $entityFactory,
            queryComposerFactory: $queryComposerFactory,
            valueFactoryFactory: $this->createMock(ValueFactoryFactory::class),
            attributeExtractorFactory: $this->createMock(AttributeExtractorFactory::class),
            eventDispatcher: new EventDispatcher(),
            pdoProvider: $pdoProvider,
            relationsMap: $relationsMap,
            sqlExecutor: $sqlExecutor,
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturnCallback(function (): CoreSelectBuilder {
            $coreBuilder = $this->createMock(CoreSelectBuilder::class);
            $entityType = Pipeline::ENTITY_TYPE;

            $coreBuilder->method('from')->willReturnCallback(
                function (string $from) use ($coreBuilder, &$entityType): CoreSelectBuilder {
                    $entityType = $from;

                    return $coreBuilder;
                }
            );
            $coreBuilder->method('withSearchParams')->willReturnSelf();
            $coreBuilder->method('withStrictAccessControl')->willReturnSelf();
            $coreBuilder->method('buildQueryBuilder')->willReturnCallback(
                function () use (&$entityType): SelectBuilder {
                    return SelectBuilder::create()->from($entityType);
                }
            );

            return $coreBuilder;
        });

        $this->cacheClearer = $this->createMock(CacheClearer::class);
        $this->cacheClearer->method('clear')->willReturnCallback(function (): void {
            $this->events[] = 'CACHE_CLEAR';
        });

        $this->service = new MoveService(
            $this->entityManager,
            $selectBuilderFactory,
            $this->cacheClearer,
        );
    }

    public function testReOrderPipelineExecutesForUpdateOrderedById(): void
    {
        $this->seedPipeline('p1', 5);
        $this->seedPipeline('p2', 1);
        $this->seedPipeline('p3', 3);

        $this->service->reOrder(Pipeline::class);

        $expectedLockSql =
            'SELECT "pipeline"."id" AS "id" FROM "pipeline" AS "pipeline" ' .
            'WHERE "pipeline"."deleted" = false ORDER BY "pipeline"."id" ASC FOR UPDATE';

        $this->assertSame('BEGIN', $this->events[0] ?? null);
        $this->assertSame($expectedLockSql, $this->events[1] ?? null);
        $this->assertSame('COMMIT', end($this->events));

        $this->assertFalse(
            $this->writeDuringOpenCursorDetected,
            'Reorder collection must be materialized before saving entities.'
        );

        $this->assertSame(1, $this->tables['pipeline']['p2']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p3']['order']);
        $this->assertSame(3, $this->tables['pipeline']['p1']['order']);
    }

    public function testReOrderPipelineStageScopesForUpdateByPipelineId(): void
    {
        $this->seedStage('s1', 'pl-1', 10);
        $this->seedStage('s2', 'pl-1', 2);
        $this->seedStage('s3', 'pl-2', 99);

        $this->service->reOrder(PipelineStage::class, 'pl-1');

        $expectedLockSql =
            'SELECT "pipelineStage"."id" AS "id" FROM "pipeline_stage" AS "pipelineStage" ' .
            'WHERE "pipelineStage"."pipeline_id" = \'pl-1\' AND "pipelineStage"."deleted" = false ' .
            'ORDER BY "pipelineStage"."id" ASC FOR UPDATE';

        $this->assertSame('BEGIN', $this->events[0] ?? null);
        $this->assertSame($expectedLockSql, $this->events[1] ?? null);
        $this->assertSame('COMMIT', end($this->events));

        $this->assertSame(1, $this->tables['pipeline_stage']['s2']['order']);
        $this->assertSame(2, $this->tables['pipeline_stage']['s1']['order']);
        $this->assertSame(99, $this->tables['pipeline_stage']['s3']['order']);
    }

    public function testMoveWrapsLockMoveAndReOrderInSingleTransactionAndRefreshesStaleEntity(): void
    {
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 2);
        $this->seedPipeline('p3', 3);

        // Simulate stale entity loaded before concurrent reorder changed its order from 3 to 2.
        /** @var Pipeline $staleP2 */
        $staleP2 = $this->entityManager->getEntityFactory()->create(Pipeline::ENTITY_TYPE);
        $staleP2->setMultiple(['id' => 'p2', 'name' => 'p2', 'order' => 3]);
        $staleP2->setAsFetched();

        $this->service->move($staleP2, MoveService::TYPE_UP, SearchParams::create());

        $beginCount = count(array_filter($this->events, fn (string $e): bool => $e === 'BEGIN'));
        $commitCount = count(array_filter($this->events, fn (string $e): bool => $e === 'COMMIT'));
        $savepointCount = count(array_filter($this->events, fn (string $e): bool => str_starts_with($e, 'SAVEPOINT')));
        $forUpdateQueries = array_values(array_filter(
            $this->events,
            fn (string $e): bool => str_contains($e, 'FOR UPDATE')
        ));

        $this->assertSame(1, $beginCount, 'move() and reOrder() must share one transaction.');
        $this->assertSame(1, $commitCount, 'move() and reOrder() must commit once.');
        $this->assertSame(0, $savepointCount, 'move() must not open nested transactions for reOrder().');
        $this->assertCount(1, $forUpdateQueries, 'Lock query must execute once at transaction start.');
        $this->assertSame('BEGIN', $this->events[0] ?? null);
        $this->assertStringContainsString('ORDER BY "pipeline"."id" ASC FOR UPDATE', $this->events[1] ?? '');

        $commitIdx = array_search('COMMIT', $this->events, true);
        $cacheClearIdx = array_search('CACHE_CLEAR', $this->events, true);
        $this->assertIsInt($commitIdx);
        $this->assertIsInt($cacheClearIdx);
        $this->assertGreaterThan($commitIdx, $cacheClearIdx, 'Cache must be cleared only after commit.');

        // Because stale order=3 was refreshed to DB order=2 after locking, moveUp swaps p2 with p1.
        $this->assertSame(1, $this->tables['pipeline']['p2']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p1']['order']);
        $this->assertSame(3, $this->tables['pipeline']['p3']['order']);
    }

    public function testMoveTopBottomAndDownInSingleTransaction(): void
    {
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 2);
        $this->seedPipeline('p3', 3);

        /** @var Pipeline $p3 */
        $p3 = $this->entityManager->getRDBRepositoryByClass(Pipeline::class)->getById('p3');
        $this->events = [];

        $this->service->move($p3, MoveService::TYPE_TOP, SearchParams::create());
        $this->assertSame(1, $this->tables['pipeline']['p3']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p1']['order']);
        $this->assertSame(3, $this->tables['pipeline']['p2']['order']);

        /** @var Pipeline $p3Fresh */
        $p3Fresh = $this->entityManager->getRDBRepositoryByClass(Pipeline::class)->getById('p3');
        $this->events = [];

        $this->service->move($p3Fresh, MoveService::TYPE_BOTTOM, SearchParams::create());
        $this->assertSame(1, $this->tables['pipeline']['p1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p2']['order']);
        $this->assertSame(3, $this->tables['pipeline']['p3']['order']);

        /** @var Pipeline $p1Fresh */
        $p1Fresh = $this->entityManager->getRDBRepositoryByClass(Pipeline::class)->getById('p1');
        $this->events = [];

        $this->service->move($p1Fresh, MoveService::TYPE_DOWN, SearchParams::create());
        $this->assertSame(1, $this->tables['pipeline']['p2']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p1']['order']);
        $this->assertSame(3, $this->tables['pipeline']['p3']['order']);
    }

    public function testMoveRetriesCleanlyOnDeadlockWithoutDuplicatingClauses(): void
    {
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 2);
        $this->seedPipeline('p3', 3);

        /** @var Pipeline $p2 */
        $p2 = $this->entityManager->getRDBRepositoryByClass(Pipeline::class)->getById('p2');
        $this->events = [];
        $this->failNextUpdateCount = 1;

        $this->service->move($p2, MoveService::TYPE_UP, SearchParams::create());

        $rollbackCount = count(array_filter($this->events, fn (string $e): bool => $e === 'ROLLBACK'));
        $commitCount = count(array_filter($this->events, fn (string $e): bool => $e === 'COMMIT'));
        $cacheClearCount = count(array_filter($this->events, fn (string $e): bool => $e === 'CACHE_CLEAR'));

        $this->assertSame(1, $rollbackCount);
        $this->assertSame(1, $commitCount);
        $this->assertSame(1, $cacheClearCount);

        // Verify the retry neighbor query did not accumulate duplicated WHERE predicates.
        $neighborSelects = array_values(array_filter(
            $this->events,
            fn (string $e): bool => str_contains($e, '"order" <')
        ));
        $this->assertCount(2, $neighborSelects);
        $this->assertSame($neighborSelects[0], $neighborSelects[1]);

        $this->assertSame(1, $this->tables['pipeline']['p2']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p1']['order']);
        $this->assertSame(3, $this->tables['pipeline']['p3']['order']);
    }

    public function testMoveReturnsCleanlyWhenEntityDeletedBeforeLock(): void
    {
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 2);

        /** @var Pipeline $deleted */
        $deleted = $this->entityManager->getEntityFactory()->create(Pipeline::ENTITY_TYPE);
        $deleted->setMultiple(['id' => 'p-gone', 'name' => 'gone', 'order' => 2]);
        $deleted->setAsFetched();

        $this->service->move($deleted, MoveService::TYPE_UP, SearchParams::create());

        $updates = array_filter($this->events, fn (string $e): bool => str_starts_with($e, 'UPDATE '));

        $this->assertCount(0, $updates, 'Deleted entity must not mutate existing pipelines.');
        $this->assertNotContains('CACHE_CLEAR', $this->events);
        $this->assertSame(1, $this->tables['pipeline']['p1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p2']['order']);
    }

    public function testReOrderBreaksOrderTiesDeterministicallyById(): void
    {
        $this->seedPipeline('p3', 2);
        $this->seedPipeline('p2', 1);
        $this->seedPipeline('p1', 1);

        $this->service->reOrder(Pipeline::class);

        $this->assertSame(1, $this->tables['pipeline']['p1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p2']['order']);
        $this->assertSame(3, $this->tables['pipeline']['p3']['order']);
    }

    public function testReOrderRetriesCleanlyOnDeadlock(): void
    {
        $this->seedPipeline('p1', 5);
        $this->seedPipeline('p2', 1);

        $this->failNextUpdateCount = 1;

        $this->service->reOrder(Pipeline::class);

        $rollbackCount = count(array_filter($this->events, fn (string $e): bool => $e === 'ROLLBACK'));
        $commitCount = count(array_filter($this->events, fn (string $e): bool => $e === 'COMMIT'));

        $this->assertSame(1, $rollbackCount);
        $this->assertSame(1, $commitCount);
        $this->assertSame(1, $this->tables['pipeline']['p2']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p1']['order']);
    }

    public function testMoveAlreadyAtTopCompactsGapsAndClearsCache(): void
    {
        $this->seedPipeline('p1', 10);
        $this->seedPipeline('p2', 20);

        /** @var Pipeline $p1 */
        $p1 = $this->entityManager->getRDBRepositoryByClass(Pipeline::class)->getById('p1');
        $this->events = [];

        $this->service->move($p1, MoveService::TYPE_UP, SearchParams::create());

        $this->assertSame(1, $this->tables['pipeline']['p1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p2']['order']);
        $this->assertContains('CACHE_CLEAR', $this->events);
    }

    private function seedPipeline(string $id, int $order): void
    {
        $this->tables['pipeline'][$id] = [
            'id' => $id,
            'name' => $id,
            'deleted' => false,
            'order' => $order,
            'entityType' => 'Opportunity',
            'field' => 'stage',
            'status' => Pipeline::STATUS_ACTIVE,
            'isAvailableForAll' => true,
        ];
    }

    private function seedStage(string $id, string $pipelineId, int $order): void
    {
        $this->tables['pipeline_stage'][$id] = [
            'id' => $id,
            'name' => $id,
            'deleted' => false,
            'order' => $order,
            'pipelineId' => $pipelineId,
            'mappedStatus' => 'Prospecting',
        ];
    }

    private function executeFakeSql(string $sql): PDOStatement
    {
        $this->events[] = $sql;

        if (str_starts_with($sql, 'UPDATE ')) {
            if ($this->hasActiveCursor) {
                $this->writeDuringOpenCursorDetected = true;
            }

            if ($this->failNextUpdateCount > 0) {
                $this->failNextUpdateCount--;

                throw new DeadlockException('Simulated PostgreSQL 40P01 deadlock.');
            }

            $this->handleFakeUpdate($sql);

            return $this->createStatementMock([]);
        }

        if (str_starts_with($sql, 'SELECT ')) {
            $rows = $this->handleFakeSelect($sql);

            return $this->createStatementMock($rows);
        }

        return $this->createStatementMock([]);
    }

    private function handleFakeUpdate(string $sql): void
    {
        if (!preg_match('/^UPDATE "(\w+)" SET (.+) WHERE .*"id" = \'([^\']+)\'/', $sql, $m)) {
            $this->fail("Unsupported fake UPDATE SQL: $sql");
        }

        $table = $m[1];
        $setClause = $m[2];
        $id = $m[3];

        if (!isset($this->tables[$table][$id])) {
            return;
        }

        if (preg_match('/"order" = (-?\d+)/', $setClause, $om)) {
            $this->tables[$table][$id]['order'] = (int) $om[1];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function handleFakeSelect(string $sql): array
    {
        if (!preg_match('/FROM "(\w+)"/', $sql, $m)) {
            $this->fail("Unsupported fake SELECT SQL: $sql");
        }

        $table = $m[1];
        $rows = array_values(array_filter(
            $this->tables[$table] ?? [],
            fn (array $row): bool => !$row['deleted']
        ));

        if (preg_match('/"id" = \'([^\']+)\'/', $sql, $idM)) {
            $rows = array_values(array_filter($rows, fn (array $r): bool => $r['id'] === $idM[1]));
        }

        if (preg_match('/"pipeline_id" = \'([^\']+)\'/', $sql, $plM)) {
            $rows = array_values(array_filter($rows, fn (array $r): bool => $r['pipelineId'] === $plM[1]));
        }

        if (preg_match('/"order" < (-?\d+)/', $sql, $ltM)) {
            $val = (int) $ltM[1];
            $rows = array_values(array_filter($rows, fn (array $r): bool => $r['order'] < $val));
        }

        if (preg_match('/"order" > (-?\d+)/', $sql, $gtM)) {
            $val = (int) $gtM[1];
            $rows = array_values(array_filter($rows, fn (array $r): bool => $r['order'] > $val));
        }

        if (preg_match('/ORDER BY (.+?)(?:\s+LIMIT|\s+FOR UPDATE|$)/', $sql, $ordM)) {
            $specs = array_map('trim', explode(',', $ordM[1]));
            usort($rows, function (array $a, array $b) use ($specs): int {
                foreach ($specs as $spec) {
                    if (!preg_match('/"(\w+)"\s+(ASC|DESC)/', $spec, $sm)) {
                        continue;
                    }

                    $col = $sm[1];
                    $dir = $sm[2] === 'DESC' ? -1 : 1;
                    $cmp = $a[$col] <=> $b[$col];

                    if ($cmp !== 0) {
                        return $cmp * $dir;
                    }
                }

                return 0;
            });
        }

        if (preg_match('/LIMIT (\d+)/', $sql, $limM)) {
            $rows = array_slice($rows, 0, (int) $limM[1]);
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function createStatementMock(array $rows): PDOStatement
    {
        $index = 0;
        $total = count($rows);

        if ($total > 0) {
            $this->hasActiveCursor = true;
        }

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(function () use ($rows, &$index, $total) {
            if ($index >= $total) {
                $this->hasActiveCursor = false;

                return false;
            }

            $row = $rows[$index++];

            if ($index >= $total) {
                $this->hasActiveCursor = false;
            }

            return $row;
        });

        return $sth;
    }
}
