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

use Closure;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Hooks\Pipeline\Order as PipelineOrderHook;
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
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\QueryComposer\QueryComposerFactory;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RepositoryFactory;
use Espo\ORM\Value\AttributeExtractorFactory;
use Espo\ORM\Value\ValueFactoryFactory;
use Espo\Tools\Pipeline\CacheClearer;
use Espo\Tools\Pipeline\MoveService;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class MoveServiceTest extends TestCase
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $tables = [];

    /** @var array<string, array<string, array<string, mixed>>>|null */
    private ?array $staleRepeatableReadSnapshot = null;

    /** @var string[] */
    private array $events = [];

    private int $activeCursorCount = 0;
    private bool $writeDuringOpenCursorDetected = false;
    private bool $inTransaction = false;

    /** @var array<string, array<string, array<string, mixed>>>|null */
    private ?array $txSnapshot = null;

    private int $updateCounter = 0;
    private ?int $failOnUpdateNumber = null;

    private int $saveEntityHookCount = 0;

    /** @var ?string[] */
    private ?array $searchMatchedIds = null;

    /** @var ?Closure(SelectBuilder): SelectBuilder */
    private ?Closure $selectBuilderCustomizer = null;

    private EntityManager $entityManager;
    private CacheClearer $cacheClearer;
    private MoveService $service;

    protected function setUp(): void
    {
        $this->initHarness('Postgresql');
    }

    private function initHarness(string $platform): void
    {
        $this->tables = [
            'pipeline' => [],
            'pipeline_stage' => [],
        ];
        $this->staleRepeatableReadSnapshot = null;
        $this->events = [];
        $this->activeCursorCount = 0;
        $this->writeDuringOpenCursorDetected = false;
        $this->inTransaction = false;
        $this->txSnapshot = null;
        $this->updateCounter = 0;
        $this->failOnUpdateNumber = null;
        $this->saveEntityHookCount = 0;
        $this->searchMatchedIds = null;
        $this->selectBuilderCustomizer = null;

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
                    'customJoinFilter' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'where' => [
                            '=' => [
                                'leftJoins' => [['Team', 'teamFilter', ['teamFilter.id:' => 'pipeline.id']]],
                                'distinct' => true,
                                'whereClause' => ['teamFilter.deleted' => false],
                            ],
                        ],
                    ],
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
            'Team' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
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

        $queryComposer = $platform === 'Mysql'
            ? new MysqlQueryComposer($pdo, $entityFactory, $metadata)
            : new PostgresqlQueryComposer($pdo, $entityFactory, $metadata);
        $queryComposerFactory = $this->createMock(QueryComposerFactory::class);
        $queryComposerFactory->method('create')->willReturn($queryComposer);

        $onSaveWithoutSkipHooks = function (): void {
            $this->saveEntityHookCount++;
        };

        $repositoryFactory = $this->createMock(RepositoryFactory::class);
        $repositoryFactory->method('create')->willReturnCallback(
            fn (string $entityType): RDBRepository =>
                new class ($entityType, $this->entityManager, $entityFactory, $onSaveWithoutSkipHooks) extends RDBRepository {
                    /** @var callable(): void */
                    private $onHook;

                    /** @param callable(): void $onHook */
                    public function __construct(
                        string $entityType,
                        EntityManager $entityManager,
                        EntityFactory $entityFactory,
                        callable $onHook,
                    ) {
                        parent::__construct($entityType, $entityManager, $entityFactory);
                        $this->onHook = $onHook;
                    }

                    protected function beforeSave(Entity $entity, array $options = []): void
                    {
                        parent::beforeSave($entity, $options);
                        ($this->onHook)();
                    }
                }
        );

        $sqlExecutor = $this->createMock(SqlExecutor::class);
        $sqlExecutor->method('execute')->willReturnCallback(
            fn (string $sql, bool $rerunIfDeadlock = false): PDOStatement => $this->executeFakeSql($sql)
        );

        $this->entityManager = new EntityManager(
            databaseParams: DatabaseParams::create()->withPlatform($platform),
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
                    $builder = SelectBuilder::create()->from($entityType);

                    if ($this->searchMatchedIds !== null) {
                        $builder->where(['id' => $this->searchMatchedIds]);
                    }

                    if ($this->selectBuilderCustomizer !== null) {
                        $builder = ($this->selectBuilderCustomizer)($builder);
                    }

                    return $builder;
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
            'SELECT "pipeline"."id" AS "id", "pipeline"."order" AS "order" FROM "pipeline" ' .
            'WHERE "pipeline"."deleted" = false ORDER BY "pipeline"."id" ASC FOR UPDATE';

        $this->assertSame('BEGIN', $this->events[0] ?? null);
        $this->assertSame($expectedLockSql, $this->events[1] ?? null);
        $this->assertSame('COMMIT', end($this->events));

        $selectQueries = array_values(array_filter(
            $this->events,
            fn (string $e): bool => str_starts_with($e, 'SELECT ')
        ));
        $this->assertCount(1, $selectQueries, 'reOrder() must lock and fetch [id, order] in a single SELECT.');

        $this->assertFalse(
            $this->writeDuringOpenCursorDetected,
            'Lock cursor must be fully drained before executing UPDATE statements.'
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
            'SELECT "pipeline_stage"."id" AS "id", "pipeline_stage"."order" AS "order" ' .
            'FROM "pipeline_stage" ' .
            'WHERE "pipeline_stage"."pipeline_id" = \'pl-1\' AND "pipeline_stage"."deleted" = false ' .
            'ORDER BY "pipeline_stage"."id" ASC FOR UPDATE';

        $this->assertSame('BEGIN', $this->events[0] ?? null);
        $this->assertSame($expectedLockSql, $this->events[1] ?? null);
        $this->assertSame('COMMIT', end($this->events));

        $this->assertSame(0, $this->tables['pipeline_stage']['s2']['order']);
        $this->assertSame(1, $this->tables['pipeline_stage']['s1']['order']);
        $this->assertSame(99, $this->tables['pipeline_stage']['s3']['order']);
    }

    public function testReOrderPipelineStagePreservesZeroBasedOrderWithZeroUpdatesOnTailDelete(): void
    {
        $this->seedStage('s1', 'pl-1', 0);
        $this->seedStage('s2', 'pl-1', 1);

        $this->events = [];
        $this->service->reOrder(PipelineStage::class, 'pl-1');

        $updates = array_filter($this->events, fn (string $e): bool => str_starts_with($e, 'UPDATE '));
        $this->assertCount(
            0,
            $updates,
            'Zero-based stages [0, 1] matching Hooks\\PipelineStage\\Order must require 0 UPDATEs on reOrder().'
        );
        $this->assertSame(0, $this->tables['pipeline_stage']['s1']['order']);
        $this->assertSame(1, $this->tables['pipeline_stage']['s2']['order']);
    }

    public function testReOrderPipelineStageSubclassScopesByPipelineId(): void
    {
        $this->seedStage('s1', 'pl-1', 10);
        $this->seedStage('s2', 'pl-1', 2);
        $this->seedStage('s3', 'pl-2', 99);

        $this->service->reOrder(CustomPipelineStageStub::class, 'pl-1');

        $this->assertStringContainsString('"pipeline_id" = \'pl-1\'', $this->events[1] ?? '');
        $this->assertSame(0, $this->tables['pipeline_stage']['s2']['order']);
        $this->assertSame(1, $this->tables['pipeline_stage']['s1']['order']);
        $this->assertSame(99, $this->tables['pipeline_stage']['s3']['order']);
    }

    public function testReOrderPipelineStageWithNullParentIdOnlyCompactsOrphanedStages(): void
    {
        $this->seedStage('s1', null, 10);
        $this->seedStage('s2', null, 2);
        $this->seedStage('s3', 'pl-1', 99);

        $this->service->reOrder(PipelineStage::class, null);

        $this->assertStringContainsString('"pipeline_id" IS NULL', $this->events[1] ?? '');
        $this->assertSame(0, $this->tables['pipeline_stage']['s2']['order']);
        $this->assertSame(1, $this->tables['pipeline_stage']['s1']['order']);
        $this->assertSame(99, $this->tables['pipeline_stage']['s3']['order']);
    }

    public function testMoveAndReOrderScopePipelineByTargetEntityTypeWithoutMutatingOtherEntityTypes(): void
    {
        $this->seedPipeline('o1', 1, 'Opportunity');
        $this->seedPipeline('o2', 2, 'Opportunity');
        $this->seedPipeline('c1', 1, 'Case');
        $this->seedPipeline('c2', 2, 'Case');

        // No-op move on first Opportunity pipeline must NOT lock/mutate Case pipelines or clear cache.
        $o1 = $this->makePipelineEntity('o1', 1, 'Opportunity');
        $this->events = [];

        $this->service->move($o1, MoveService::TYPE_UP, SearchParams::create());

        $this->assertStringContainsString('"entity_type" = \'Opportunity\'', $this->events[1] ?? '');
        $updates = array_filter($this->events, fn (string $e): bool => str_starts_with($e, 'UPDATE '));
        $this->assertCount(0, $updates, 'No-op move on Opportunity must not rewrite Case pipelines.');
        $this->assertNotContains('CACHE_CLEAR', $this->events);
        $this->assertSame(1, $this->tables['pipeline']['o1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['o2']['order']);
        $this->assertSame(1, $this->tables['pipeline']['c1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['c2']['order']);

        // Real move on Opportunity only reorders Opportunity rows, leaving Case untouched.
        $o2 = $this->makePipelineEntity('o2', 2, 'Opportunity');
        $this->events = [];

        $this->service->move($o2, MoveService::TYPE_UP, SearchParams::create());

        $this->assertSame(1, $this->tables['pipeline']['o2']['order']);
        $this->assertSame(2, $this->tables['pipeline']['o1']['order']);
        $this->assertSame(1, $this->tables['pipeline']['c1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['c2']['order']);
        $this->assertContains('CACHE_CLEAR', $this->events);

        // Hooks\Pipeline\Order::afterRemove() scopes reOrder() to deleted pipeline's entityType.
        $this->tables['pipeline']['o1']['order'] = 5;
        $this->events = [];
        $hook = new PipelineOrderHook($this->entityManager, $this->service);
        $hook->afterRemove($o2, RemoveOptions::fromAssoc([]));

        $this->assertStringContainsString('"entity_type" = \'Opportunity\'', $this->events[1] ?? '');
        $this->assertSame(1, $this->tables['pipeline']['o2']['order']);
        $this->assertSame(2, $this->tables['pipeline']['o1']['order']);
        $this->assertSame(1, $this->tables['pipeline']['c1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['c2']['order']);
    }

    public function testReOrderAndMoveUseForUpdateCurrentReadUnderInnoDbRepeatableReadOuterTransaction(): void
    {
        // Outer transaction snapshot T0 has stale orders (p1=1, p2=2, p3=3).
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 2);
        $this->seedPipeline('p3', 3);
        $this->staleRepeatableReadSnapshot = $this->tables;

        // Concurrent transaction committed T1 orders (p3=1, p1=2, p2=3).
        $this->tables['pipeline']['p3']['order'] = 1;
        $this->tables['pipeline']['p1']['order'] = 2;
        $this->tables['pipeline']['p2']['order'] = 3;

        // Under InnoDB REPEATABLE READ inside an outer tx, plain SELECT returns T0 while FOR UPDATE returns T1.
        $this->entityManager->getTransactionManager()->run(function (): void {
            $this->service->reOrder(Pipeline::class);
        });

        // Must preserve T1's committed order rather than overwriting with stale T0 snapshot!
        $this->assertSame(1, $this->tables['pipeline']['p3']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p1']['order']);
        $this->assertSame(3, $this->tables['pipeline']['p2']['order']);

        // Also test move() inside an outer tx: move p1 UP in T1 [p3(1), p1(2), p2(3)] -> [p1(1), p3(2), p2(3)].
        /** @var Pipeline $staleP1 */
        $staleP1 = $this->entityManager->getEntityFactory()->create(Pipeline::ENTITY_TYPE);
        $staleP1->setMultiple(['id' => 'p1', 'name' => 'p1', 'order' => 1, 'entityType' => 'Opportunity']);
        $staleP1->setAsFetched();

        $this->entityManager->getTransactionManager()->run(function () use ($staleP1): void {
            $this->service->move($staleP1, MoveService::TYPE_UP, SearchParams::create());
        });

        $this->assertSame(1, $this->tables['pipeline']['p1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p3']['order']);
        $this->assertSame(3, $this->tables['pipeline']['p2']['order']);

        // Filtered move inside an outer tx where p4 was inserted in T1 (absent from stale T0 snapshot):
        // fetchMatchedIdMap() must use FOR UPDATE current read so p4 is visible and move succeeds.
        $this->seedPipeline('p4', 4);
        $this->searchMatchedIds = ['p1', 'p2', 'p3', 'p4'];
        $p4 = $this->makePipelineEntity('p4', 4);

        $this->entityManager->getTransactionManager()->run(function () use ($p4): void {
            $this->service->move($p4, MoveService::TYPE_UP, SearchParams::create());
        });

        $this->assertSame(1, $this->tables['pipeline']['p1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['p3']['order']);
        $this->assertSame(3, $this->tables['pipeline']['p4']['order']);
        $this->assertSame(4, $this->tables['pipeline']['p2']['order']);
    }

    public function testMoveHandlesDuplicateOrdersAcrossAllFourDirections(): void
    {
        // Deterministic duplicate orders produced across entityTypes: [p1(1), p2(1), p3(2), p4(2)].
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 1);
        $this->seedPipeline('p3', 2);
        $this->seedPipeline('p4', 2);

        $p2 = $this->makePipelineEntity('p2', 1);
        $this->service->move($p2, MoveService::TYPE_UP, SearchParams::create());
        $this->assertSame(
            ['p2' => 1, 'p1' => 2, 'p3' => 3, 'p4' => 4],
            $this->getPipelineOrderMap(),
            'TYPE_UP must move p2 ahead of tied peer p1.'
        );

        // Reset to duplicate orders and test TYPE_DOWN on p1 (must swap with tied p2, not jump to p3).
        $this->tables['pipeline'] = [];
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 1);
        $this->seedPipeline('p3', 2);
        $this->seedPipeline('p4', 2);

        $p1 = $this->makePipelineEntity('p1', 1);
        $this->service->move($p1, MoveService::TYPE_DOWN, SearchParams::create());
        $this->assertSame(
            ['p2' => 1, 'p1' => 2, 'p3' => 3, 'p4' => 4],
            $this->getPipelineOrderMap(),
            'TYPE_DOWN must swap p1 with tied peer p2 instead of skipping over p2.'
        );

        // Reset to duplicate orders and test TYPE_TOP on p2 (must move to position 1).
        $this->tables['pipeline'] = [];
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 1);
        $this->seedPipeline('p3', 2);
        $this->seedPipeline('p4', 2);

        $p2 = $this->makePipelineEntity('p2', 1);
        $this->service->move($p2, MoveService::TYPE_TOP, SearchParams::create());
        $this->assertSame(
            ['p2' => 1, 'p1' => 2, 'p3' => 3, 'p4' => 4],
            $this->getPipelineOrderMap(),
            'TYPE_TOP must move tied p2 to position 1.'
        );

        // Reset to duplicate orders and test TYPE_BOTTOM on p3 (must move below tied p4 to position 4).
        $this->tables['pipeline'] = [];
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 1);
        $this->seedPipeline('p3', 2);
        $this->seedPipeline('p4', 2);

        $p3 = $this->makePipelineEntity('p3', 2);
        $this->service->move($p3, MoveService::TYPE_BOTTOM, SearchParams::create());
        $this->assertSame(
            ['p1' => 1, 'p2' => 2, 'p4' => 3, 'p3' => 4],
            $this->getPipelineOrderMap(),
            'TYPE_BOTTOM must move tied p3 to last position 4.'
        );
    }

    public function testMoveHandlesNullOrderAndIntOverflowBoundaries(): void
    {
        // NULL order sorts after numbered rows; moving p2 UP/TOP must move it to position 1.
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', null);

        $p2 = $this->makePipelineEntity('p2', null);
        $this->service->move($p2, MoveService::TYPE_UP, SearchParams::create());
        $this->assertSame(['p2' => 1, 'p1' => 2], $this->getPipelineOrderMap());

        // Two NULL orders: moving p2 TOP must still move p2 ahead of p1.
        $this->tables['pipeline'] = [];
        $this->seedPipeline('p1', null);
        $this->seedPipeline('p2', null);

        $p2 = $this->makePipelineEntity('p2', null);
        $this->service->move($p2, MoveService::TYPE_TOP, SearchParams::create());
        $this->assertSame(['p2' => 1, 'p1' => 2], $this->getPipelineOrderMap());

        // 32-bit SQL INT_MIN / INT_MAX boundaries must not overflow via order - 1 / order + 1.
        $this->tables['pipeline'] = [];
        $this->seedPipeline('p1', -2147483648);
        $this->seedPipeline('p2', 2147483647);
        $this->events = [];

        $p2 = $this->makePipelineEntity('p2', 2147483647);
        $this->service->move($p2, MoveService::TYPE_TOP, SearchParams::create());
        $this->assertSame(['p2' => 1, 'p1' => 2], $this->getPipelineOrderMap());

        foreach ($this->events as $event) {
            $this->assertStringNotContainsString('-2147483649', $event);
            $this->assertStringNotContainsString('2147483648', $event);
        }

        $this->tables['pipeline'] = [];
        $this->seedPipeline('p1', -2147483648);
        $this->seedPipeline('p2', 2147483647);
        $this->events = [];

        $p1 = $this->makePipelineEntity('p1', -2147483648);
        $this->service->move($p1, MoveService::TYPE_BOTTOM, SearchParams::create());
        $this->assertSame(['p2' => 1, 'p1' => 2], $this->getPipelineOrderMap());

        foreach ($this->events as $event) {
            $this->assertStringNotContainsString('-2147483649', $event);
            $this->assertStringNotContainsString('2147483648', $event);
        }
    }

    public function testMoveWrapsLockMoveAndReOrderInSingleTransactionAndRefreshesStaleEntity(): void
    {
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 2);
        $this->seedPipeline('p3', 3);

        // Simulate stale entity loaded before concurrent reorder changed its order from 3 to 2.
        $staleP2 = $this->makePipelineEntity('p2', 3);

        $this->service->move($staleP2, MoveService::TYPE_UP, SearchParams::create());

        $this->assertSingleTransactionWithLockAndPostCommitCacheClear();
        $this->assertSame(0, $this->saveEntityHookCount, 'Move must not fire ORM save hooks under FOR UPDATE lock.');
        $this->assertFalse($this->writeDuringOpenCursorDetected);

        // Because stale order=3 was refreshed to DB order=2 via FOR UPDATE, moveUp swaps p2 with p1.
        $this->assertSame(['p2' => 1, 'p1' => 2, 'p3' => 3], $this->getPipelineOrderMap());
        $this->assertSame(1, $staleP2->getOrder(), 'Caller entity order should reflect committed order.');
        $this->assertSame(1, $staleP2->getFetched(Pipeline::FIELD_ORDER));
        $this->assertFalse($staleP2->isAttributeChanged(Pipeline::FIELD_ORDER));
    }

    public function testMoveTopBottomAndDownInSingleTransactionWithoutDoubleUpdateOrHooks(): void
    {
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 2);
        $this->seedPipeline('p3', 3);

        $p3 = $this->makePipelineEntity('p3', 3);
        $this->events = [];

        $this->service->move($p3, MoveService::TYPE_TOP, SearchParams::create());
        $this->assertSingleTransactionWithLockAndPostCommitCacheClear();
        $this->assertSame(0, $this->saveEntityHookCount);
        $this->assertSame(['p3' => 1, 'p1' => 2, 'p2' => 3], $this->getPipelineOrderMap());

        $p3Updates = array_filter(
            $this->events,
            fn (string $e): bool => str_starts_with($e, 'UPDATE ') && str_contains($e, "'p3'")
        );
        $this->assertCount(1, $p3Updates, 'TYPE_TOP must update the moved row once with its final order.');

        $p3Fresh = $this->makePipelineEntity('p3', 1);
        $this->events = [];

        $this->service->move($p3Fresh, MoveService::TYPE_BOTTOM, SearchParams::create());
        $this->assertSingleTransactionWithLockAndPostCommitCacheClear();
        $this->assertSame(0, $this->saveEntityHookCount);
        $this->assertSame(['p1' => 1, 'p2' => 2, 'p3' => 3], $this->getPipelineOrderMap());

        $p3BottomUpdates = array_filter(
            $this->events,
            fn (string $e): bool => str_starts_with($e, 'UPDATE ') && str_contains($e, "'p3'")
        );
        $this->assertCount(1, $p3BottomUpdates, 'TYPE_BOTTOM must update the moved row once with its final order.');

        $p1Fresh = $this->makePipelineEntity('p1', 1);
        $this->events = [];

        $this->service->move($p1Fresh, MoveService::TYPE_DOWN, SearchParams::create());
        $this->assertSingleTransactionWithLockAndPostCommitCacheClear();
        $this->assertSame(0, $this->saveEntityHookCount);
        $this->assertSame(['p2' => 1, 'p1' => 2, 'p3' => 3], $this->getPipelineOrderMap());
    }

    public function testMoveWithFilteredSearchParamsMovesWithinFilteredSubsetPreservingUnmatchedRows(): void
    {
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 2);
        $this->seedPipeline('p3', 3);
        $this->seedPipeline('p4', 4);
        $this->seedPipeline('p5', 5);

        $this->searchMatchedIds = ['p1', 'p3', 'p5'];

        // TYPE_UP on p3 swaps with previous matched p1, leaving unmatched p2, p4 in place.
        $this->service->move($this->makePipelineEntity('p3', 3), MoveService::TYPE_UP, SearchParams::create());
        $this->assertSame(
            ['p3' => 1, 'p2' => 2, 'p1' => 3, 'p4' => 4, 'p5' => 5],
            $this->getPipelineOrderMap()
        );

        // TYPE_DOWN on p1 swaps with next matched p5.
        $this->service->move($this->makePipelineEntity('p1', 3), MoveService::TYPE_DOWN, SearchParams::create());
        $this->assertSame(
            ['p3' => 1, 'p2' => 2, 'p5' => 3, 'p4' => 4, 'p1' => 5],
            $this->getPipelineOrderMap()
        );

        // TYPE_TOP on p1 places p1 immediately before first matched p3.
        $this->service->move($this->makePipelineEntity('p1', 5), MoveService::TYPE_TOP, SearchParams::create());
        $this->assertSame(
            ['p1' => 1, 'p3' => 2, 'p2' => 3, 'p5' => 4, 'p4' => 5],
            $this->getPipelineOrderMap()
        );

        // TYPE_BOTTOM on p1 places p1 immediately after last matched p5 (keeping unmatched p4 at 5).
        $this->service->move($this->makePipelineEntity('p1', 1), MoveService::TYPE_BOTTOM, SearchParams::create());
        $this->assertSame(
            ['p3' => 1, 'p2' => 2, 'p5' => 3, 'p1' => 4, 'p4' => 5],
            $this->getPipelineOrderMap()
        );
    }

    public function testMoveNoOpsWhenEntityExcludedByAclOrFilterSubset(): void
    {
        // Case 1: Entity p2 is outside non-empty matched subset [p1, p3].
        $this->seedPipeline('p1', 10);
        $this->seedPipeline('p2', 20);
        $this->seedPipeline('p3', 30);

        $this->searchMatchedIds = ['p1', 'p3'];

        foreach ([
            MoveService::TYPE_UP,
            MoveService::TYPE_DOWN,
            MoveService::TYPE_TOP,
            MoveService::TYPE_BOTTOM,
        ] as $type) {
            $this->events = [];
            $p2 = $this->makePipelineEntity('p2', 20);

            $this->service->move($p2, $type, SearchParams::create());

            $updates = array_filter($this->events, fn (string $e): bool => str_starts_with($e, 'UPDATE '));
            $this->assertCount(0, $updates, "Excluded entity must not mutate DB on move('$type').");
            $this->assertNotContains('CACHE_CLEAR', $this->events);
            $this->assertSame(['p1' => 10, 'p2' => 20, 'p3' => 30], $this->getPipelineOrderMap());
            $this->assertSame(20, $p2->getOrder());
        }

        // Case 2: Empty matched subset (e.g. strict ACL resolved to no access) must not compact gaps or clear cache.
        $this->searchMatchedIds = [];
        $this->events = [];
        $p1 = $this->makePipelineEntity('p1', 10);

        $this->service->move($p1, MoveService::TYPE_UP, SearchParams::create());

        $updates = array_filter($this->events, fn (string $e): bool => str_starts_with($e, 'UPDATE '));
        $this->assertCount(0, $updates, 'Empty ACL/filter result must not compact DB rows.');
        $this->assertNotContains('CACHE_CLEAR', $this->events);
        $this->assertSame(['p1' => 10, 'p2' => 20, 'p3' => 30], $this->getPipelineOrderMap());
        $this->assertSame(10, $p1->getOrder());
    }

    public function testMoveRetriesCleanlyOnDeadlockAfterPartialUpdate(): void
    {
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 2);
        $this->seedPipeline('p3', 3);

        $p2 = $this->makePipelineEntity('p2', 2);
        $this->events = [];
        // Fail on the 2nd UPDATE (after the 1st UPDATE already mutated the fake DB) to prove rollback + retry.
        $this->failOnUpdateNumber = 2;

        $this->service->move($p2, MoveService::TYPE_UP, SearchParams::create());

        $rollbackCount = count(array_filter($this->events, fn (string $e): bool => $e === 'ROLLBACK'));
        $commitCount = count(array_filter($this->events, fn (string $e): bool => $e === 'COMMIT'));
        $cacheClearCount = count(array_filter($this->events, fn (string $e): bool => $e === 'CACHE_CLEAR'));

        $this->assertSame(1, $rollbackCount);
        $this->assertSame(1, $commitCount);
        $this->assertSame(1, $cacheClearCount);
        $this->assertSame(0, $this->saveEntityHookCount);

        $lockQueries = array_values(array_filter(
            $this->events,
            fn (string $e): bool => str_contains($e, 'FOR UPDATE')
        ));
        $this->assertCount(2, $lockQueries);
        $this->assertSame($lockQueries[0], $lockQueries[1]);

        $this->assertSame(['p2' => 1, 'p1' => 2, 'p3' => 3], $this->getPipelineOrderMap());
    }

    public function testMoveReturnsCleanlyWhenEntityDeletedBeforeLock(): void
    {
        $this->seedPipeline('p1', 1);
        $this->seedPipeline('p2', 2);

        $deleted = $this->makePipelineEntity('p-gone', 2);

        $this->service->move($deleted, MoveService::TYPE_UP, SearchParams::create());

        $updates = array_filter($this->events, fn (string $e): bool => str_starts_with($e, 'UPDATE '));

        $this->assertCount(0, $updates, 'Deleted entity must not mutate existing pipelines.');
        $this->assertNotContains('CACHE_CLEAR', $this->events);
        $this->assertSame(['p1' => 1, 'p2' => 2], $this->getPipelineOrderMap());
    }

    public function testReOrderBreaksOrderTiesDeterministicallyById(): void
    {
        $this->seedPipeline('p3', 2);
        $this->seedPipeline('p2', 1);
        $this->seedPipeline('p1', 1);

        $this->service->reOrder(Pipeline::class);

        $this->assertSame(['p1' => 1, 'p2' => 2, 'p3' => 3], $this->getPipelineOrderMap());
    }

    public function testReOrderRetriesCleanlyOnDeadlockAfterPartialUpdate(): void
    {
        $this->seedPipeline('p1', 5);
        $this->seedPipeline('p2', 1);
        $this->seedPipeline('p3', 3);

        // Fail on the 2nd UPDATE (after p3 is updated) to prove rollback + clean retry.
        $this->failOnUpdateNumber = 2;

        $this->service->reOrder(Pipeline::class);

        $rollbackCount = count(array_filter($this->events, fn (string $e): bool => $e === 'ROLLBACK'));
        $commitCount = count(array_filter($this->events, fn (string $e): bool => $e === 'COMMIT'));

        $this->assertSame(1, $rollbackCount);
        $this->assertSame(1, $commitCount);
        $this->assertSame(['p2' => 1, 'p3' => 2, 'p1' => 3], $this->getPipelineOrderMap());
    }

    public function testMoveAlreadyAtTopWithGapsCompactsAndClearsCacheWhileTrueNoOpSkipsCacheClear(): void
    {
        $this->seedPipeline('p1', 10);
        $this->seedPipeline('p2', 20);

        $p1 = $this->makePipelineEntity('p1', 10);
        $this->events = [];

        $this->service->move($p1, MoveService::TYPE_UP, SearchParams::create());

        $this->assertSame(['p1' => 1, 'p2' => 2], $this->getPipelineOrderMap());
        $this->assertContains('CACHE_CLEAR', $this->events);

        // Already compacted [p1(1), p2(2)]: moving p1 UP again is a true no-op -> 0 UPDATEs, 0 CACHE_CLEAR.
        $this->events = [];

        $this->service->move($p1, MoveService::TYPE_UP, SearchParams::create());

        $updates = array_filter($this->events, fn (string $e): bool => str_starts_with($e, 'UPDATE '));
        $this->assertCount(0, $updates);
        $this->assertNotContains('CACHE_CLEAR', $this->events);
    }

    public function testEmptyAndSingleRowBoundariesDoNotCrashOrClearCache(): void
    {
        $this->service->reOrder(Pipeline::class);
        $this->assertNotContains('CACHE_CLEAR', $this->events);

        $this->seedPipeline('only', 1);
        $this->events = [];

        $this->service->move($this->makePipelineEntity('only', 1), MoveService::TYPE_DOWN, SearchParams::create());

        $updates = array_filter($this->events, fn (string $e): bool => str_starts_with($e, 'UPDATE '));
        $this->assertCount(0, $updates);
        $this->assertNotContains('CACHE_CLEAR', $this->events);
    }

    public function testMoveThrowsInvalidArgumentExceptionForUnsupportedType(): void
    {
        $this->seedPipeline('p1', 1);
        $p1 = $this->makePipelineEntity('p1', 1);

        $this->expectException(InvalidArgumentException::class);

        /** @phpstan-ignore argument.type */
        $this->service->move($p1, 'sideways', SearchParams::create());
    }

    public function testMysqlPlatformGeneratesValidForUpdateOrderedByIdSql(): void
    {
        $this->initHarness('Mysql');
        $this->seedPipeline('p1', 5);
        $this->seedPipeline('p2', 1);

        $this->service->reOrder(Pipeline::class);

        $this->assertSame('BEGIN', $this->events[0] ?? null);
        $this->assertStringContainsString('ORDER BY pipeline.id ASC FOR UPDATE', $this->events[1] ?? '');
        $this->assertSame('COMMIT', end($this->events));
        $this->assertSame(['p2' => 1, 'p1' => 2], $this->getPipelineOrderMap());
    }

    public function testOrphanedPipelineMoveAndAfterRemoveDoNotLockOrMutateOtherEntityTypes(): void
    {
        $this->seedPipeline('o1', 1, 'Opportunity');
        $this->seedPipeline('o2', 2, 'Opportunity');
        $this->seedPipeline('c1', 1, 'Case');
        $this->seedPipeline('c2', 2, 'Case');
        $this->seedPipeline('u1', 1, null);
        $this->seedPipeline('u2', 2, '');

        // Moving an orphaned pipeline (entityType = '') must scope lock to NULL/empty entityType only.
        $orphan = $this->makePipelineEntity('u2', 2, '');
        $this->events = [];

        $this->service->move($orphan, MoveService::TYPE_UP, SearchParams::create());

        $lockSql = $this->events[1] ?? '';
        $this->assertStringContainsString('"entity_type" IS NULL', $lockSql);
        $this->assertStringContainsString('"entity_type" = \'\'', $lockSql);

        $this->assertSame(1, $this->tables['pipeline']['o1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['o2']['order']);
        $this->assertSame(1, $this->tables['pipeline']['c1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['c2']['order']);
        $this->assertSame(1, $this->tables['pipeline']['u2']['order']);
        $this->assertSame(2, $this->tables['pipeline']['u1']['order']);

        // Moving an orphaned pipeline with entityType = null must likewise leave Opportunity and Case untouched.
        $orphanNull = $this->makePipelineEntity('u1', 2, null);
        $this->events = [];

        $this->service->move($orphanNull, MoveService::TYPE_UP, SearchParams::create());

        $this->assertSame(1, $this->tables['pipeline']['o1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['o2']['order']);
        $this->assertSame(1, $this->tables['pipeline']['c1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['c2']['order']);
        $this->assertSame(1, $this->tables['pipeline']['u1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['u2']['order']);

        // Deleting an orphaned pipeline via Hooks\Pipeline\Order::afterRemove() must NOT lock/renumber all entity types.
        $hook = new PipelineOrderHook($this->entityManager, $this->service);
        foreach ([null, ''] as $emptyEntityType) {
            $this->events = [];
            $deletedOrphan = $this->makePipelineEntity('u1', 1, $emptyEntityType);
            $hook->afterRemove($deletedOrphan, RemoveOptions::fromAssoc([]));

            $this->assertSame([], $this->events, 'afterRemove() on orphaned pipeline must not run global reOrder().');
            $this->assertSame(1, $this->tables['pipeline']['o1']['order']);
            $this->assertSame(2, $this->tables['pipeline']['o2']['order']);
            $this->assertSame(1, $this->tables['pipeline']['c1']['order']);
            $this->assertSame(2, $this->tables['pipeline']['c2']['order']);
        }
    }

    public function testFetchMatchedIdMapForShareLeftJoinDistinctAndWithRecursiveSkipForUpdateButKeepIdFilter(): void
    {
        $this->seedPipeline('o1', 1, 'Opportunity');
        $this->seedPipeline('o2', 2, 'Opportunity');
        $this->seedPipeline('c1', 1, 'Case');

        // Case 1: forShare() query must not throw "Can't use two lock modes together",
        // must not append FOR UPDATE, and must still restrict WHERE id IN (locked rows).
        // Use a non-ID predicate so "pipeline"."id" IN ('o1','o2') can ONLY come from fetchMatchedIdMap().
        $this->searchMatchedIds = null;
        $this->selectBuilderCustomizer = fn (SelectBuilder $b): SelectBuilder => $b
            ->where(['status' => Pipeline::STATUS_ACTIVE])
            ->forShare();
        $this->events = [];

        $this->service->move($this->makePipelineEntity('o2', 2, 'Opportunity'), MoveService::TYPE_UP, SearchParams::create());

        $matchedQueries = array_values(array_filter(
            $this->events,
            fn (string $e): bool => str_starts_with($e, 'SELECT ')
        ));
        $this->assertCount(2, $matchedQueries);
        $this->assertStringNotContainsString('FOR UPDATE', $matchedQueries[1]);
        $this->assertStringContainsString('FOR SHARE', $matchedQueries[1]);
        $this->assertStringContainsString('"pipeline"."id" IN (\'o1\',\'o2\')', $matchedQueries[1]);
        $this->assertSame(1, $this->tables['pipeline']['o2']['order']);
        $this->assertSame(2, $this->tables['pipeline']['o1']['order']);
        $this->assertSame(1, $this->tables['pipeline']['c1']['order']);

        // Case 2: LEFT JOIN + DISTINCT query (e.g. teams ACL/filter) has $canLock === false;
        // must omit FOR UPDATE while still restricting WHERE "pipeline"."id" IN ('o1','o2').
        $this->searchMatchedIds = null;
        $this->selectBuilderCustomizer = fn (SelectBuilder $b): SelectBuilder => $b
            ->leftJoin('Team', 'teamAlias', ['teamAlias.id:' => 'id'])
            ->distinct();
        $this->events = [];

        $this->service->move($this->makePipelineEntity('o1', 2, 'Opportunity'), MoveService::TYPE_UP, SearchParams::create());

        $matchedQueries = array_values(array_filter(
            $this->events,
            fn (string $e): bool => str_starts_with($e, 'SELECT ')
        ));
        $this->assertCount(2, $matchedQueries);
        $this->assertStringNotContainsString('FOR UPDATE', $matchedQueries[1]);
        $this->assertStringContainsString('DISTINCT', $matchedQueries[1]);
        $this->assertStringContainsString('LEFT JOIN', $matchedQueries[1]);
        $this->assertStringContainsString('"pipeline"."id" IN (\'o2\',\'o1\')', $matchedQueries[1]);
        $this->assertSame(1, $this->tables['pipeline']['o1']['order']);
        $this->assertSame(2, $this->tables['pipeline']['o2']['order']);
        $this->assertSame(1, $this->tables['pipeline']['c1']['order']);

        // Case 3: WITH RECURSIVE query (with no WHERE/JOIN) must NOT take the fast-path,
        // must NOT append FOR UPDATE (rejected by PostgreSQL), and MUST keep WHERE id IN (locked rows).
        $this->searchMatchedIds = null;
        $this->selectBuilderCustomizer = static function (SelectBuilder $b): SelectBuilder {
            $cteQuery = SelectBuilder::create()
                ->from(Pipeline::ENTITY_TYPE)
                ->select(['id'])
                ->build();
            $union = UnionBuilder::create()
                ->query($cteQuery)
                ->build();

            return $b->withRecursive($union, 'PipelineCte');
        };
        $this->events = [];

        $this->service->move($this->makePipelineEntity('o2', 2, 'Opportunity'), MoveService::TYPE_UP, SearchParams::create());

        $cteQueries = array_values(array_filter(
            $this->events,
            fn (string $e): bool => str_starts_with($e, 'WITH RECURSIVE ')
        ));
        $this->assertCount(1, $cteQueries, 'withRecursive baseQuery must not skip execution via fast-path.');
        $this->assertStringNotContainsString('FOR UPDATE', $cteQueries[0]);
        $this->assertStringContainsString('"pipeline"."id" IN (\'o1\',\'o2\')', $cteQueries[0]);
        $this->assertSame(1, $this->tables['pipeline']['o2']['order']);
        $this->assertSame(2, $this->tables['pipeline']['o1']['order']);
        $this->assertSame(1, $this->tables['pipeline']['c1']['order']);
    }

    public function testPipelineOrderHookBeforeSaveUsesSingleMaxAggregateAvoidsPostgresNullsFirstCollision(): void
    {
        $this->seedPipeline('o1', 1, 'Opportunity');
        $this->seedPipeline('o2', 2, 'Opportunity');
        $this->seedPipeline('o3', null, 'Opportunity');
        $this->seedPipeline('c1', 10, 'Case');

        $hook = new PipelineOrderHook($this->entityManager, $this->service);

        /** @var Pipeline $newOpp */
        $newOpp = $this->entityManager->getEntityFactory()->create(Pipeline::ENTITY_TYPE);
        $newOpp->setMultiple(['name' => 'New Opp', 'entityType' => 'Opportunity']);

        $this->events = [];
        $hook->beforeSave($newOpp, SaveOptions::fromAssoc([]));

        $this->assertCount(1, $this->events);
        $this->assertStringNotContainsString('GROUP BY', $this->events[0]);
        $this->assertStringNotContainsString('ORDER BY', $this->events[0]);
        $this->assertStringContainsString('MAX("pipeline"."order")', $this->events[0]);
        $this->assertSame(
            3,
            $newOpp->getOrder(),
            'Single MAX(order) aggregate must ignore NULL rows instead of returning NULL first on PostgreSQL.'
        );

        // When target entityType has only NULL orders or no rows, beforeSave() assigns order = 1.
        /** @var Pipeline $newLead */
        $newLead = $this->entityManager->getEntityFactory()->create(Pipeline::ENTITY_TYPE);
        $newLead->setMultiple(['name' => 'First Lead', 'entityType' => 'Lead']);

        $hook->beforeSave($newLead, SaveOptions::fromAssoc([]));
        $this->assertSame(1, $newLead->getOrder());
    }

    private function assertSingleTransactionWithLockAndPostCommitCacheClear(): void
    {
        $beginCount = count(array_filter($this->events, fn (string $e): bool => $e === 'BEGIN'));
        $commitCount = count(array_filter($this->events, fn (string $e): bool => $e === 'COMMIT'));
        $savepointCount = count(array_filter($this->events, fn (string $e): bool => str_starts_with($e, 'SAVEPOINT')));
        $forUpdateQueries = array_values(array_filter(
            $this->events,
            fn (string $e): bool => str_contains($e, 'FOR UPDATE')
        ));

        $this->assertSame(1, $beginCount, 'move() must run in a single transaction.');
        $this->assertSame(1, $commitCount, 'move() must commit once.');
        $this->assertSame(0, $savepointCount, 'move() must not open nested transactions.');
        $this->assertCount(1, $forUpdateQueries, 'Lock query must execute once at transaction start.');
        $this->assertSame('BEGIN', $this->events[0] ?? null);
        $this->assertStringContainsString('ORDER BY "pipeline"."id" ASC FOR UPDATE', $this->events[1] ?? '');

        $commitIdx = array_search('COMMIT', $this->events, true);
        $cacheClearIdx = array_search('CACHE_CLEAR', $this->events, true);
        $this->assertIsInt($commitIdx);
        $this->assertIsInt($cacheClearIdx);
        $this->assertGreaterThan($commitIdx, $cacheClearIdx, 'Cache must be cleared only after commit.');
    }

    public function testMoveWithCustomOrmWhereInjectingLeftJoinAndDistinctDoesNotEmitIllegalForUpdate(): void
    {
        $this->seedPipeline('p1', 0);
        $this->seedPipeline('p2', 1);
        $this->seedPipeline('p3', 2);

        // Pre-compose SelectBuilder has NO explicit joins/distinct, but ORM custom 'where'
        // injects LEFT JOIN + DISTINCT at SQL-compose time (like Email/Phone/custom attributes).
        $this->selectBuilderCustomizer = fn (SelectBuilder $b): SelectBuilder =>
            $b->where(['customJoinFilter' => 'any']);

        $this->service->move($this->makePipelineEntity('p3', 2), MoveService::TYPE_UP, SearchParams::create());

        $this->assertSame(['p1' => 1, 'p3' => 2, 'p2' => 3], $this->getPipelineOrderMap());
        $joinSelects = array_values(array_filter(
            $this->events,
            fn (string $e): bool => str_contains($e, 'LEFT JOIN "team"') && str_contains($e, 'SELECT DISTINCT')
        ));
        $this->assertCount(1, $joinSelects, 'Filtered query must actually execute with LEFT JOIN and SELECT DISTINCT.');
        $this->assertStringNotContainsString('FOR UPDATE', $joinSelects[0]);
    }

    public function testPipelineOrderHookBeforeSaveHandlesNullEntityTypeAndCompactsAtIntMax(): void
    {
        $hook = new PipelineOrderHook($this->entityManager, $this->service);

        // Case 1: New Pipeline with null entityType must return cleanly without TypeError.
        /** @var Pipeline $orphanNew */
        $orphanNew = $this->entityManager->getEntityFactory()->create(Pipeline::ENTITY_TYPE);
        $orphanNew->setMultiple(['id' => 'p-null', 'entityType' => null]);
        $hook->beforeSave($orphanNew, SaveOptions::fromAssoc([]));
        $this->assertNull($orphanNew->get('order'));

        // Case 2: Existing Pipeline has order = 2147483647 (32-bit INT_MAX) -> must reOrder() before $max + 1!
        $this->seedPipeline('p-low', 0);
        $this->seedPipeline('p-max', 2147483647);

        /** @var Pipeline $newPipeline */
        $newPipeline = $this->entityManager->getEntityFactory()->create(Pipeline::ENTITY_TYPE);
        $newPipeline->setMultiple(['id' => 'p-after-max', 'entityType' => 'Opportunity']);

        $hook->beforeSave($newPipeline, SaveOptions::fromAssoc([]));

        $assignedOrder = $newPipeline->get('order');
        $this->assertIsInt($assignedOrder);
        $this->assertLessThanOrEqual(2147483647, $assignedOrder, 'beforeSave must never overflow 32-bit INT_MAX.');
        $this->assertSame(3, $assignedOrder, 'After compacting 2 existing pipelines (1-based: 1, 2), new pipeline gets order 3.');
    }

    private function makePipelineEntity(string $id, ?int $order, ?string $entityType = 'Opportunity'): Pipeline
    {
        /** @var Pipeline $entity */
        $entity = $this->entityManager->getEntityFactory()->create(Pipeline::ENTITY_TYPE);
        $entity->setMultiple([
            'id' => $id,
            'name' => $id,
            'order' => $order,
            'entityType' => $entityType,
        ]);
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @return array<string, ?int>
     */
    private function getPipelineOrderMap(): array
    {
        $map = [];

        foreach ($this->tables['pipeline'] as $id => $row) {
            $map[$id] = $row['order'];
        }

        asort($map);

        return $map;
    }

    private function seedPipeline(string $id, ?int $order, ?string $entityType = 'Opportunity'): void
    {
        $this->tables['pipeline'][$id] = [
            'id' => $id,
            'name' => $id,
            'deleted' => false,
            'order' => $order,
            'entityType' => $entityType,
            'field' => 'stage',
            'status' => Pipeline::STATUS_ACTIVE,
            'isAvailableForAll' => true,
        ];
    }

    private function seedStage(string $id, ?string $pipelineId, ?int $order): void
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
            if ($this->activeCursorCount > 0) {
                $this->writeDuringOpenCursorDetected = true;
            }

            $this->updateCounter++;

            if ($this->failOnUpdateNumber !== null && $this->updateCounter === $this->failOnUpdateNumber) {
                $this->failOnUpdateNumber = null;

                throw new DeadlockException('Simulated PostgreSQL 40P01 deadlock.');
            }

            $this->handleFakeUpdate($sql);

            return $this->createStatementMock([]);
        }

        if (str_starts_with($sql, 'SELECT ') || str_starts_with($sql, 'WITH ')) {
            if (
                str_contains($sql, 'FOR UPDATE') &&
                (
                    preg_match('/\bJOIN\b/i', $sql) === 1 ||
                    preg_match('/^\s*SELECT\s+DISTINCT\b/i', $sql) === 1
                )
            ) {
                throw new RuntimeException("PostgreSQL 0A000: FOR UPDATE is not allowed with JOIN or DISTINCT: $sql");
            }

            $rows = $this->handleFakeSelect($sql);

            return $this->createStatementMock($rows);
        }

        return $this->createStatementMock([]);
    }

    private function handleFakeUpdate(string $sql): void
    {
        if (!preg_match('/^UPDATE ["`]?(\w+)["`]? SET (.+) WHERE .*(?<![a-z0-9_])["`]?id["`]? = \'([^\']+)\'/', $sql, $m)) {
            $this->fail("Unsupported fake UPDATE SQL: $sql");
        }

        $table = $m[1];
        $setClause = $m[2];
        $id = $m[3];

        if (!isset($this->tables[$table][$id])) {
            return;
        }

        if (preg_match('/["`]?order["`]? = (-?\d+)/', $setClause, $om)) {
            $this->tables[$table][$id]['order'] = (int) $om[1];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function handleFakeSelect(string $sql): array
    {
        if (!preg_match('/FROM ["`]?(\w+)["`]?/', $sql, $m)) {
            $this->fail("Unsupported fake SELECT SQL: $sql");
        }

        $table = $m[1];
        $isForUpdate = str_contains($sql, 'FOR UPDATE');
        $sourceTables = (!$isForUpdate && $this->staleRepeatableReadSnapshot !== null)
            ? $this->staleRepeatableReadSnapshot
            : $this->tables;

        $rows = array_values(array_filter(
            $sourceTables[$table] ?? [],
            fn (array $row): bool => !$row['deleted']
        ));

        if (preg_match('/(?<![a-z0-9_])["`]?id["`]? IS NULL|\bWHERE\s+(?:\()?false\b/i', $sql)) {
            $rows = [];
        }

        if (preg_match('/(?<![a-z0-9_])["`]?id["`]? = \'([^\']+)\'/', $sql, $idM)) {
            $rows = array_values(array_filter($rows, fn (array $r): bool => $r['id'] === $idM[1]));
        }

        if (preg_match_all('/(?<![a-z0-9_])["`]?id["`]? IN \(([^)]+)\)/', $sql, $inMatches)) {
            foreach ($inMatches[1] as $inList) {
                preg_match_all("/'([^']+)'/", $inList, $idsM);
                $allowed = $idsM[1];
                $rows = array_values(array_filter($rows, fn (array $r): bool => in_array($r['id'], $allowed, true)));
            }
        }

        if (
            preg_match('/["`]?entity_type["`]? IS NULL\)?\s+OR\s+\(?(?:["`]?\w+["`]?\.)?["`]?entity_type["`]? = \'\'/', $sql)
        ) {
            $rows = array_values(array_filter(
                $rows,
                fn (array $r): bool => $r['entityType'] === null || $r['entityType'] === ''
            ));
        } else if (preg_match('/["`]?entity_type["`]? = \'([^\']*)\'/', $sql, $etM)) {
            $rows = array_values(array_filter($rows, fn (array $r): bool => $r['entityType'] === $etM[1]));
        }

        if (preg_match('/["`]?pipeline_id["`]? IS NULL/', $sql)) {
            $rows = array_values(array_filter($rows, fn (array $r): bool => $r['pipelineId'] === null));
        } else if (preg_match('/["`]?pipeline_id["`]? = \'([^\']+)\'/', $sql, $plM)) {
            $rows = array_values(array_filter($rows, fn (array $r): bool => $r['pipelineId'] === $plM[1]));
        }

        if (preg_match('/["`]?order["`]? < (-?\d+)/', $sql, $ltM)) {
            $val = (int) $ltM[1];
            $rows = array_values(array_filter(
                $rows,
                fn (array $r): bool => $r['order'] !== null && $r['order'] < $val
            ));
        }

        if (preg_match('/["`]?order["`]? > (-?\d+)/', $sql, $gtM)) {
            $val = (int) $gtM[1];
            $rows = array_values(array_filter(
                $rows,
                fn (array $r): bool => $r['order'] !== null && $r['order'] > $val
            ));
        }

        if (preg_match('/SELECT\s+MAX\([^)]+\)\s+AS\s+["`]?max["`]?/i', $sql)) {
            if (preg_match('/GROUP BY/i', $sql)) {
                $grouped = [];
                foreach ($rows as $row) {
                    $grouped[] = [
                        'id' => $row['id'],
                        'max' => $row['order'],
                    ];
                }

                // PostgreSQL default: ORDER BY MAX(order) DESC sorts NULLS FIRST.
                usort($grouped, static function (array $a, array $b): int {
                    if ($a['max'] === null && $b['max'] === null) {
                        return 0;
                    }
                    if ($a['max'] === null) {
                        return -1;
                    }
                    if ($b['max'] === null) {
                        return 1;
                    }

                    return $b['max'] <=> $a['max'];
                });

                if (preg_match('/LIMIT (\d+)/', $sql, $limM)) {
                    $grouped = array_slice($grouped, 0, (int) $limM[1]);
                }

                return $grouped;
            }

            $max = null;
            foreach ($rows as $row) {
                if ($row['order'] !== null && ($max === null || $row['order'] > $max)) {
                    $max = $row['order'];
                }
            }

            return [['max' => $max]];
        }

        if (preg_match('/ORDER BY (.+?)(?:\s+LIMIT|\s+FOR UPDATE|$)/', $sql, $ordM)) {
            $specs = array_map('trim', explode(',', $ordM[1]));
            usort($rows, function (array $a, array $b) use ($specs): int {
                foreach ($specs as $spec) {
                    if (!preg_match('/["`\.](\w+)["`]?\s+(ASC|DESC)/', $spec, $sm)) {
                        continue;
                    }

                    $col = $sm[1];
                    $isDesc = $sm[2] === 'DESC';
                    $va = $a[$col];
                    $vb = $b[$col];

                    if ($va === null && $vb === null) {
                        continue;
                    }

                    // PostgreSQL default: ASC -> NULLS LAST, DESC -> NULLS FIRST.
                    if ($va === null) {
                        return $isDesc ? -1 : 1;
                    }

                    if ($vb === null) {
                        return $isDesc ? 1 : -1;
                    }

                    $cmp = $va <=> $vb;

                    if ($cmp !== 0) {
                        return $isDesc ? -$cmp : $cmp;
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
        $cursorOpen = $total > 0;

        if ($cursorOpen) {
            $this->activeCursorCount++;
        }

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(function () use ($rows, &$index, $total, &$cursorOpen) {
            if ($index >= $total) {
                if ($cursorOpen) {
                    $cursorOpen = false;
                    $this->activeCursorCount--;
                }

                return false;
            }

            return $rows[$index++];
        });
        $sth->method('closeCursor')->willReturnCallback(function () use (&$cursorOpen): bool {
            if ($cursorOpen) {
                $cursorOpen = false;
                $this->activeCursorCount--;
            }

            return true;
        });

        return $sth;
    }
}

class CustomPipelineStageStub extends PipelineStage
{}
