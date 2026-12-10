<?php

namespace tests\unit\Espo\Tools\Pipeline;

use Closure;
use Espo\Core\Acl;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Templates\Entities\CategoryTree;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Pipeline;
use Espo\ORM\Defs;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\CategoryTree\Move\LoopReferenceChecker;
use Espo\Tools\CategoryTree\Move\MoveParams;
use Espo\Tools\CategoryTree\MoveService as CategoryTreeMoveService;
use Espo\Tools\Pipeline\CacheClearer;
use Espo\Tools\Pipeline\MoveService as PipelineMoveService;
use PHPUnit\Framework\TestCase;

class MoveServiceMvccAndCategoryRollbackHardeningTest extends TestCase
{
    public function testRetroF5CategoryTreeMoveServiceSyncsFetchedStateAndRestoresOriginalEntityOnOuterRollback(): void
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'order' => ['type' => AttributeType::INT],
            ],
        ];

        $makeCat = static function (string $id, ?string $parentId, int $order) use ($defs): CategoryTree {
            $e = new CategoryTree('KnowledgeBaseCategory', $defs);
            $e->set(['id' => $id, 'name' => "Cat $id", 'parentId' => $parentId, 'order' => $order]);
            $e->setAsFetched();

            return $e;
        };

        $rollbackCallbacks = [];
        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(false);
        $tm->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());
        $tm->method('addAfterRollbackCallback')->willReturnCallback(static function (Closure $cb) use (&$rollbackCallbacks): void {
            $rollbackCallbacks[] = $cb;
        });

        $rows = [
            'cat-1' => $makeCat('cat-1', 'p-1', 3),
            'p-1' => $makeCat('p-1', null, 1),
            'p-2' => $makeCat('p-2', null, 2),
        ];

        $repo = $this->createMock(RDBRepository::class);
        $makeSb = function () use (&$rows): RDBSelectBuilder {
            $where = [];
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturn($sb);
            $sb->method('order')->willReturn($sb);
            $sb->method('forUpdate')->willReturn($sb);
            $sb->method('sth')->willReturn($sb);
            $sb->method('where')->willReturnCallback(static function (array $w) use ($sb, &$where): RDBSelectBuilder {
                $where = array_merge($where, $w);

                return $sb;
            });
            $sb->method('findOne')->willReturnCallback(static function () use (&$where, &$rows): ?Entity {
                if (isset($where['id']) && is_string($where['id'])) {
                    return isset($rows[$where['id']]) ? clone $rows[$where['id']] : null;
                }

                return null;
            });
            $sb->method('find')->willReturnCallback(static function () use (&$where, &$rows): EntityCollection {
                if (isset($where['OR']) && is_array($where['OR'])) {
                    $out = [];
                    foreach ($rows as $r) {
                        $matched = false;
                        foreach ($where['OR'] as $clause) {
                            if (isset($clause['id']) && is_array($clause['id']) && in_array($r->getId(), $clause['id'], true)) {
                                $matched = true;
                            }
                            if (is_array($clause) && array_key_exists('parentId', $clause) && $r->get('parentId') === $clause['parentId']) {
                                $matched = true;
                            }
                        }
                        if ($matched) {
                            $out[] = clone $r;
                        }
                    }

                    return new EntityCollection($out, 'KnowledgeBaseCategory');
                }
                if (isset($where['id']) && is_array($where['id'])) {
                    $out = [];
                    foreach ($where['id'] as $id) {
                        if (isset($rows[$id])) {
                            $out[] = clone $rows[$id];
                        }
                    }

                    return new EntityCollection($out, 'KnowledgeBaseCategory');
                }
                if (array_key_exists('parentId', $where)) {
                    $out = [];
                    foreach ($rows as $r) {
                        if ($r->get('parentId') === $where['parentId']) {
                            $out[] = clone $r;
                        }
                    }

                    return new EntityCollection($out, 'KnowledgeBaseCategory');
                }

                return new EntityCollection([], 'KnowledgeBaseCategory');
            });

            return $sb;
        };
        $repo->method('select')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb());
        $repo->method('where')->willReturnCallback(static fn (array $w): RDBSelectBuilder => $makeSb()->where($w));
        $repo->method('order')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb());
        $repo->method('forUpdate')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb());
        $repo->method('getById')->willReturnCallback(static fn (string $id): ?Entity => isset($rows[$id]) ? clone $rows[$id] : null);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getRDBRepository')->willReturn($repo);
        $em->method('getEntityById')->willReturnCallback(static function (string $t, string $id) use (&$rows): ?Entity {
            return isset($rows[$id]) ? clone $rows[$id] : null;
        });
        $em->method('hasRepository')->willReturnCallback(static fn (string $t): bool => $t === 'KnowledgeBaseCategory');
        $em->method('getDefs')->willReturn($this->createMock(Defs::class));
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$rows): void {
            $rows[$e->getId()] = clone $e;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (mixed $k): mixed => $k === ['entityDefs', 'KnowledgeBaseCategory', 'fields', 'order'] ? ['type' => 'int'] : null);

        $svc = new CategoryTreeMoveService(
            $em,
            $acl,
            $this->createMock(LoopReferenceChecker::class),
            $meta,
        );

        // Part A: Move cat-1 from p-1 (order=3) into p-2 -> original entity MUST sync BOTH set() and setFetched()!
        $cat = $makeCat('cat-1', 'p-1', 3);
        $svc->move($cat, new MoveParams(MoveParams::TYPE_INTO, 'p-2'));

        $this->assertSame('p-2', $cat->get('parentId'));
        $this->assertSame(1, $cat->get('order'));
        $this->assertFalse(
            $cat->isAttributeChanged('parentId'),
            'Retro-F5: CategoryTree\MoveService must call setFetched(parentId) so post-move saves do not falsely re-trigger reparent.'
        );
        $this->assertFalse(
            $cat->isAttributeChanged('order'),
            'Retro-F5: CategoryTree\MoveService must call setFetched(order) after move.'
        );

        // Part B: Outer-transaction rollback must invoke registered rollback callback restoring $cat to S0 (parentId='p-1', order=3)
        $this->assertNotEmpty($rollbackCallbacks, 'Retro-F5: CategoryTree\MoveService must register an afterRollbackCallback for $originalEntity.');
        foreach (array_reverse($rollbackCallbacks) as $cb) {
            $cb();
        }
        $this->assertSame('p-1', $cat->get('parentId'), 'Retro-F5: Outer tx rollback must restore originalEntity parentId to S0.');
        $this->assertSame(3, $cat->get('order'), 'Retro-F5: Outer tx rollback must restore originalEntity order to S0.');
        $this->assertSame('p-1', $cat->getFetched('parentId'), 'Retro-F5: Outer tx rollback must restore fetched parentId to S0.');
        $this->assertSame(3, $cat->getFetched('order'), 'Retro-F5: Outer tx rollback must restore fetched order to S0.');
        $this->assertFalse($cat->isAttributeChanged('parentId'));
        $this->assertFalse($cat->isAttributeChanged('order'));

        // Part C: TYPE_BEFORE (processReorder) also syncs setFetched() AND restores S0 on outer rollback
        $rollbackCallbacks = [];
        $rows = [
            'cat-1' => $makeCat('cat-1', 'p-1', 2),
            'cat-2' => $makeCat('cat-2', 'p-1', 1),
            'p-1' => $makeCat('p-1', null, 1),
        ];
        $catReorder = $makeCat('cat-1', 'p-1', 2);
        $svc->move($catReorder, new MoveParams(MoveParams::TYPE_BEFORE, 'cat-2'));
        $this->assertSame(1, $catReorder->get('order'));
        $this->assertFalse($catReorder->isAttributeChanged('parentId'), 'Retro-F5: processReorder must sync fetched parentId.');
        $this->assertFalse($catReorder->isAttributeChanged('order'), 'Retro-F5: processReorder must sync fetched order.');
        foreach (array_reverse($rollbackCallbacks) as $cb) {
            $cb();
        }
        $this->assertSame(2, $catReorder->get('order'), 'Retro-F5: processReorder outer rollback must restore S0 order.');
    }

    public function testR42F1PipelineMoveServiceComputesNeighborsFromLiveLockedRowsInsteadOfStaleMvccSnapshot(): void
    {
        $makePipe = static function (string $id, int $order): Pipeline {
            $p = new Pipeline(Pipeline::ENTITY_TYPE, [
                'attributes' => ['id' => ['type' => AttributeType::ID], 'order' => ['type' => AttributeType::INT]],
            ]);
            $p->set(['id' => $id, 'order' => $order]);
            $p->setAsFetched();

            return $p;
        };

        // Stale MVCC T0 snapshot: p-1=1, p-2=2, p-3=3.
        // Live committed DB rows (returned by FOR UPDATE): p-1=2, p-2=1, p-3=3 (peer already swapped p-1 & p-2!).
        $staleT0Rows = [
            'p-1' => $makePipe('p-1', 1),
            'p-2' => $makePipe('p-2', 2),
            'p-3' => $makePipe('p-3', 3),
        ];
        $liveRows = [
            'p-1' => $makePipe('p-1', 2),
            'p-2' => $makePipe('p-2', 1),
            'p-3' => $makePipe('p-3', 3),
        ];

        $staleOrderFindOneCalls = 0;
        $forUpdateFindOneSelects = [];

        $repo = $this->createMock(RDBRepository::class);
        $makeSb = function () use (&$staleT0Rows, &$liveRows, &$staleOrderFindOneCalls, &$forUpdateFindOneSelects): RDBSelectBuilder {
            $where = [];
            $selected = null;
            $isForUpdate = false;
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturnCallback(static function (mixed $cols) use ($sb, &$selected): RDBSelectBuilder {
                $selected = $cols;

                return $sb;
            });
            $sb->method('order')->willReturn($sb);
            $sb->method('sth')->willReturn($sb);
            $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$isForUpdate): RDBSelectBuilder {
                $isForUpdate = true;

                return $sb;
            });
            $sb->method('where')->willReturnCallback(static function (array $w) use ($sb, &$where): RDBSelectBuilder {
                $where = array_merge($where, $w);

                return $sb;
            });
            $sb->method('find')->willReturnCallback(static function () use (&$isForUpdate, &$where, &$liveRows, &$staleT0Rows): EntityCollection {
                if ($isForUpdate) {
                    return new EntityCollection(array_values($liveRows), Pipeline::ENTITY_TYPE);
                }
                if (isset($where['id']) && is_array($where['id'])) {
                    $vis = [];
                    foreach ($where['id'] as $id) {
                        if (isset($staleT0Rows[$id])) {
                            $vis[] = $staleT0Rows[$id];
                        }
                    }

                    return new EntityCollection($vis, Pipeline::ENTITY_TYPE);
                }

                return new EntityCollection(array_values($staleT0Rows), Pipeline::ENTITY_TYPE);
            });
            $sb->method('findOne')->willReturnCallback(static function () use (&$isForUpdate, &$where, &$selected, &$liveRows, &$staleT0Rows, &$staleOrderFindOneCalls, &$forUpdateFindOneSelects): ?Pipeline {
                if (!$isForUpdate && (isset($where['order<']) || isset($where['order>']))) {
                    $staleOrderFindOneCalls++;

                    return $staleT0Rows['p-1'];
                }
                if ($isForUpdate && isset($where['id']) && is_string($where['id'])) {
                    $forUpdateFindOneSelects[] = $selected;

                    return $liveRows[$where['id']] ?? null;
                }

                return null;
            });

            return $sb;
        };
        $repo->method('select')->willReturnCallback(static fn (mixed $cols): RDBSelectBuilder => $makeSb()->select($cols));
        $repo->method('where')->willReturnCallback(static fn (array $w): RDBSelectBuilder => $makeSb()->where($w));
        $repo->method('clone')->willReturnCallback(static fn (Select $q): RDBSelectBuilder => $makeSb());

        // Real-shape Pipeline defs with own storable columns + foreign createdByName (must be excluded from FOR UPDATE select!)
        $makeAttr = function (string $name, string $type, bool $notStorable = false): AttributeDefs {
            $a = $this->createMock(AttributeDefs::class);
            $a->method('getName')->willReturn($name);
            $a->method('getType')->willReturn($type);
            $a->method('isNotStorable')->willReturn($notStorable);
            $a->method('getParam')->willReturn(null);

            return $a;
        };
        $pipeEntityDefs = $this->createMock(EntityDefs::class);
        $pipeEntityDefs->method('getAttributeList')->willReturn([
            $makeAttr('id', AttributeType::ID),
            $makeAttr('name', AttributeType::VARCHAR),
            $makeAttr('order', AttributeType::INT),
            $makeAttr('createdById', AttributeType::FOREIGN_ID),
            $makeAttr('createdByName', AttributeType::FOREIGN),
        ]);
        $defsMock = $this->createMock(Defs::class);
        $defsMock->method('tryGetEntity')->with(Pipeline::ENTITY_TYPE)->willReturn($pipeEntityDefs);

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($repo);
        $em->method('getDefs')->willReturn($defsMock);
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$liveRows): void {
            if (!$e->isAttributeChanged(Pipeline::FIELD_ORDER)) {
                return;
            }
            $liveRows[$e->getId()]->set(Pipeline::FIELD_ORDER, $e->get(Pipeline::FIELD_ORDER));
            $liveRows[$e->getId()]->setFetched(Pipeline::FIELD_ORDER, $e->get(Pipeline::FIELD_ORDER));
        });

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withStrictAccessControl')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from(Pipeline::ENTITY_TYPE));
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $svc = new PipelineMoveService($em, $sbf, $this->createMock(CacheClearer::class));

        // Caller holds stale p-1 (order=1 from T0), live DB has p-1=2, p-2=1 -> move UP must swap p-1 with p-2!
        $p1Caller = $makePipe('p-1', 1);
        $svc->move($p1Caller, PipelineMoveService::TYPE_UP, SearchParams::create());

        $this->assertSame(0, $staleOrderFindOneCalls, 'R42-F1: Pipeline\MoveService must NOT use non-locking order</order> findOne() against stale T0 snapshot.');
        $this->assertSame(
            [['id', 'name', 'order', 'createdById']],
            $forUpdateFindOneSelects,
            '#148 R1 Blocker: FOR UPDATE single-PK read in moveUp/moveDown must select only own storable DB columns (no LEFT JOIN user).'
        );
        $this->assertSame(1, $liveRows['p-1']->get(Pipeline::FIELD_ORDER), 'R42-F1: p-1 must swap from live order=2 to order=1.');
        $this->assertSame(2, $liveRows['p-2']->get(Pipeline::FIELD_ORDER), 'R42-F1: p-2 must swap from live order=1 to order=2.');
        $this->assertSame(1, $p1Caller->get(Pipeline::FIELD_ORDER));
        $this->assertFalse($p1Caller->isAttributeChanged(Pipeline::FIELD_ORDER));
    }

    public function testQa0803High1PipelineMoveServiceSeesT1InsertedNeighborUnderFilterlessAndJoinFreeBaseQueryAndSavesReverseIdOrder(): void
    {
        $makePipe = static function (string $id, int $order): Pipeline {
            $p = new Pipeline(Pipeline::ENTITY_TYPE, [
                'attributes' => ['id' => ['type' => AttributeType::ID], 'order' => ['type' => AttributeType::INT]],
            ]);
            $p->set(['id' => $id, 'order' => $order]);
            $p->setAsFetched();

            return $p;
        };

        // T0 snapshot only has p-1(1) and p-3(3); concurrent TX2 committed p-2(2) at T1!
        $staleT0Rows = [
            'p-1' => $makePipe('p-1', 1),
            'p-3' => $makePipe('p-3', 3),
        ];
        $liveRows = [
            'p-1' => $makePipe('p-1', 1),
            'p-2' => $makePipe('p-2', 2),
            'p-3' => $makePipe('p-3', 3),
        ];

        $visibilityFindCalls = 0;
        $visibilityForUpdateFlags = [];
        $saveOrder = [];

        $repo = $this->createMock(RDBRepository::class);
        $makeSb = function (bool $isClonedBase = false) use (&$liveRows, &$staleT0Rows, &$visibilityFindCalls, &$visibilityForUpdateFlags): RDBSelectBuilder {
            $isForUpdate = false;
            $where = [];

            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturn($sb);
            $sb->method('order')->willReturn($sb);
            $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$isForUpdate): RDBSelectBuilder {
                $isForUpdate = true;

                return $sb;
            });
            $sb->method('where')->willReturnCallback(static function (array $w) use ($sb, &$where): RDBSelectBuilder {
                $where = array_merge($where, $w);

                return $sb;
            });
            $sb->method('find')->willReturnCallback(static function () use ($isClonedBase, &$isForUpdate, &$where, &$liveRows, &$staleT0Rows, &$visibilityFindCalls, &$visibilityForUpdateFlags): EntityCollection {
                if ($isClonedBase) {
                    $visibilityFindCalls++;
                    $visibilityForUpdateFlags[] = $isForUpdate;
                    $source = $isForUpdate ? $liveRows : $staleT0Rows;
                    $vis = [];
                    foreach (($where['id'] ?? []) as $id) {
                        if (isset($source[$id])) {
                            $vis[] = $source[$id];
                        }
                    }

                    return new EntityCollection($vis, Pipeline::ENTITY_TYPE);
                }

                return new EntityCollection(array_values($liveRows), Pipeline::ENTITY_TYPE);
            });
            $sb->method('findOne')->willReturnCallback(static function () use (&$where, &$liveRows): ?Pipeline {
                if (isset($where['id']) && is_string($where['id'])) {
                    return isset($liveRows[$where['id']]) ? clone $liveRows[$where['id']] : null;
                }

                return null;
            });

            return $sb;
        };

        $repo->method('select')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb(false));
        $repo->method('where')->willReturnCallback(static fn (array $w): RDBSelectBuilder => $makeSb(false)->where($w));
        $repo->method('clone')->willReturnCallback(static fn (Select $q): RDBSelectBuilder => $makeSb(true));

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($repo);
        $em->method('getDefs')->willReturn($this->createMock(Defs::class));
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$liveRows, &$saveOrder): void {
            if (!$e->isAttributeChanged(Pipeline::FIELD_ORDER)) {
                return;
            }
            $saveOrder[] = $e->getId();
            $liveRows[$e->getId()]->set(Pipeline::FIELD_ORDER, $e->get(Pipeline::FIELD_ORDER));
            $liveRows[$e->getId()]->setFetched(Pipeline::FIELD_ORDER, $e->get(Pipeline::FIELD_ORDER));
        });

        // Case A: Filterless $baseQuery (empty where/joins) -> must short-circuit with 0 visibility queries,
        // swap p-3 (id > p-2) with T1-inserted p-2, AND save in ascending ID order ['p-2', 'p-3']!
        $currentBaseQuery = SelectBuilder::create()->from(Pipeline::ENTITY_TYPE);
        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withStrictAccessControl')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static function () use (&$currentBaseQuery): SelectBuilder {
            return clone $currentBaseQuery;
        });
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $svc = new PipelineMoveService($em, $sbf, $this->createMock(CacheClearer::class));

        $p3Caller = $makePipe('p-3', 3);
        $svc->move($p3Caller, PipelineMoveService::TYPE_UP, SearchParams::create());

        $this->assertSame(0, $visibilityFindCalls, '#148 HIGH-1: Filterless baseQuery must short-circuit without non-locking T0 visibility query.');
        $this->assertSame(2, $liveRows['p-3']->get(Pipeline::FIELD_ORDER), '#148 HIGH-1: p-3 must swap with T1-inserted p-2 (order 2), not skip over it to p-1.');
        $this->assertSame(3, $liveRows['p-2']->get(Pipeline::FIELD_ORDER));
        $this->assertSame(['p-2', 'p-3'], $saveOrder, '#148 MEDIUM-1: Reverse-ID swap (p-3 > p-2) must save in ascending ID order [p-2, p-3].');

        // Case B: Join-free scalar-filtered $baseQuery (where entityType='Opportunity') -> MUST attach forUpdate()
        // so current read sees T1-inserted p-2 instead of stale T0 snapshot!
        $liveRows = [
            'p-1' => $makePipe('p-1', 1),
            'p-2' => $makePipe('p-2', 2),
            'p-3' => $makePipe('p-3', 3),
        ];
        $saveOrder = [];
        $visibilityFindCalls = 0;
        $visibilityForUpdateFlags = [];
        $currentBaseQuery = SelectBuilder::create()
            ->from(Pipeline::ENTITY_TYPE)
            ->where(['entityType' => 'Opportunity']);

        $p3Caller2 = $makePipe('p-3', 3);
        $svc->move($p3Caller2, PipelineMoveService::TYPE_UP, SearchParams::create());

        $this->assertSame(1, $visibilityFindCalls);
        $this->assertSame([true], $visibilityForUpdateFlags, '#148 HIGH-1: Join-free scalar baseQuery must use forUpdate() current read on already-locked candidates.');
        $this->assertSame(2, $liveRows['p-3']->get(Pipeline::FIELD_ORDER), '#148 HIGH-1: Join-free filtered moveUp must swap with T1-inserted p-2.');
        $this->assertSame(3, $liveRows['p-2']->get(Pipeline::FIELD_ORDER));

        // Case C (#151 R1 Blockers #1 & #2): Queries with leftJoins, embedded WHERE subqueries (OnlyTeam id=s),
        // customHaving (PG 0A000), or forShare (RuntimeException) MUST NOT attach forUpdate()!
        $onlyTeamSub = SelectBuilder::create()->from('EntityTeam')->select(['entityId'])->where(['teamId' => 't-1'])->build();
        $unsafeQueries = [
            'leftJoin' => SelectBuilder::create()->from(Pipeline::ENTITY_TYPE)->leftJoin('teams'),
            'subqueryWhere' => SelectBuilder::create()->from(Pipeline::ENTITY_TYPE)->where(['id=s' => $onlyTeamSub]),
            'customHaving' => SelectBuilder::create()->from(Pipeline::ENTITY_TYPE)->having(['id!=' => null]),
            'forShare' => SelectBuilder::create()->from(Pipeline::ENTITY_TYPE)->where(['entityType' => 'Opportunity'])->forShare(),
        ];
        // Also test raw customHaving via Select::fromRaw()
        $unsafeQueries['rawCustomHaving'] = SelectBuilder::create()->clone(
            Select::fromRaw(['from' => Pipeline::ENTITY_TYPE, 'customHaving' => '1=1'])
        );

        foreach ($unsafeQueries as $label => $unsafeBuilder) {
            $liveRows = [
                'p-1' => $makePipe('p-1', 1),
                'p-2' => $makePipe('p-2', 2),
                'p-3' => $makePipe('p-3', 3),
            ];
            $visibilityFindCalls = 0;
            $visibilityForUpdateFlags = [];
            $currentBaseQuery = $unsafeBuilder;

            $svc->move($makePipe('p-3', 3), PipelineMoveService::TYPE_UP, SearchParams::create());

            $this->assertSame(
                [false],
                $visibilityForUpdateFlags,
                "#151 R1 Blockers: baseQuery '$label' must NOT attach forUpdate()."
            );
        }
    }
}
