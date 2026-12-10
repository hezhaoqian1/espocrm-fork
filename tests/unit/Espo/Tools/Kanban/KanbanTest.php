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

namespace tests\unit\Espo\Tools\Kanban;

use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as FieldLoaderParams;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Join\JoinType;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Kanban\Kanban;
use Espo\Tools\Kanban\MetadataProvider;
use Espo\Tools\Pipeline\PipelineDataProvider;
use PHPUnit\Framework\TestCase;

class KanbanTest extends TestCase
{
    private function createTask(string $id, string $status): Entity
    {
        $entity = new BaseEntity('Task', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $entity->set('id', $id);
        $entity->set('status', $status);

        return $entity;
    }

    /**
     * @param string[] $statusList
     * @param array<string, EntityCollection<Entity>> $collectionsByStatus
     * @param array<string, int> $countsByStatus
     * @param RecordService<Entity> $recordService
     * @param string[] $log
     * @param-out string[] $log
     * @param-out ?SearchParams $capturedSearchParams
     * @param-out ?Select $capturedBaseQuery
     * @param array<string, Select> $capturedQueriesByStatus
     * @param-out array<string, Select> $capturedQueriesByStatus
     * @param array<string, Select> $capturedCountQueriesByStatus
     * @param-out array<string, Select> $capturedCountQueriesByStatus
     */
    private function createKanban(
        array $statusList,
        array $collectionsByStatus,
        array $countsByStatus,
        int $overallTotal,
        ListLoadProcessor $listLoadProcessor,
        RecordService $recordService,
        bool $expectNoCount = false,
        array &$log = [],
        ?SearchParams &$capturedSearchParams = null,
        ?Select &$capturedBaseQuery = null,
        array &$capturedQueriesByStatus = [],
        array &$capturedCountQueriesByStatus = [],
    ): Kanban {
        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder
            ->method('withSearchParams')
            ->willReturnCallback(
                static function (SearchParams $params) use ($coreSelectBuilder, &$capturedSearchParams): CoreSelectBuilder {
                    $capturedSearchParams = $params;

                    return $coreSelectBuilder;
                }
            );
        $coreSelectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $coreSelectBuilder
            ->method('build')
            ->willReturnCallback(
                static function () use (&$capturedSearchParams, &$capturedBaseQuery): Select {
                    $raw = ['from' => 'Task'];

                    if ($capturedSearchParams?->getMaxSize() !== null) {
                        $raw['limit'] = $capturedSearchParams->getMaxSize();
                    }

                    $capturedBaseQuery = Select::fromRaw($raw);

                    return $capturedBaseQuery;
                }
            );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);

        $repository = $this->createMock(RDBRepository::class);
        $repository
            ->method('clone')
            ->willReturnCallback(
                function (Select $query) use (
                    $collectionsByStatus,
                    $countsByStatus,
                    $overallTotal,
                    $expectNoCount,
                    &$log,
                    &$capturedQueriesByStatus,
                    &$capturedCountQueriesByStatus,
                ): RDBSelectBuilder {
                    $where = $query->getWhere()?->getRaw() ?? [];
                    $status = $where['status'] ?? null;

                    $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);

                    if ($expectNoCount) {
                        $rdbSelectBuilder->expects($this->never())->method('count');
                    }

                    if (is_string($status)) {
                        $rdbSelectBuilder
                            ->method('find')
                            ->willReturnCallback(
                                static function () use (
                                    $collectionsByStatus,
                                    $status,
                                    $query,
                                    &$log,
                                    &$capturedQueriesByStatus,
                                ): EntityCollection {
                                    $capturedQueriesByStatus[$status] = $query;
                                    $log[] = 'find:' . $status;

                                    return $collectionsByStatus[$status] ?? new EntityCollection([], 'Task');
                                }
                            );

                        if (!$expectNoCount) {
                            $rdbSelectBuilder
                                ->method('count')
                                ->willReturnCallback(
                                    static function () use (
                                        $countsByStatus,
                                        $status,
                                        $query,
                                        &$log,
                                        &$capturedCountQueriesByStatus,
                                    ): int {
                                        $capturedCountQueriesByStatus[$status] = $query;
                                        $log[] = 'count:' . $status;

                                        return $countsByStatus[$status] ?? 0;
                                    }
                                );
                        }
                    } else {
                        $rdbSelectBuilder->expects($this->never())->method('find');

                        if (!$expectNoCount) {
                            $rdbSelectBuilder
                                ->method('count')
                                ->willReturnCallback(
                                    static function () use ($overallTotal, &$log): int {
                                        $log[] = 'count:total';

                                        return $overallTotal;
                                    }
                                );
                        }
                    }

                    return $rdbSelectBuilder;
                }
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Task')->willReturn($repository);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Task')->willReturn($recordService);

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->with('Task')->willReturn([]);

        $metadataProvider = $this->createMock(MetadataProvider::class);
        $metadataProvider->method('getStatusField')->with('Task')->willReturn('status');
        $metadataProvider->method('getStatusList')->with('Task', null)->willReturn($statusList);

        $pipelineDataProvider = $this->createMock(PipelineDataProvider::class);

        return new Kanban(
            selectBuilderFactory: $selectBuilderFactory,
            entityManager: $entityManager,
            listLoadProcessor: $listLoadProcessor,
            recordServiceContainer: $recordServiceContainer,
            applierClassNameListProvider: $applierProvider,
            metadataProvider: $metadataProvider,
            pipelineDataProvider: $pipelineDataProvider,
        );
    }

    public function testBatchesAcrossAllStatusColumnsInSingleProcessCollectionCall(): void
    {
        $t1 = $this->createTask('t1', 'Not Started');
        $t2 = $this->createTask('t2', 'Not Started');
        $t3 = $this->createTask('t3', 'Completed');
        $t4 = $this->createTask('t4', 'Completed');

        $log = [];
        $capturedSearchParams = null;
        $capturedBaseQuery = null;
        $capturedQueriesByStatus = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $entities, ?FieldLoaderParams $params) use (&$log): void {
                $this->assertNotNull($params);
                $this->assertSame(['id', 'name', 'parentId', 'parentType', 'parentName'], $params->getSelect());

                $ids = [];

                foreach ($entities as $e) {
                    $ids[] = $e->getId();
                }

                $log[] = 'batch:' . implode(',', $ids);
            });

        $recordService = $this->createMock(RecordService::class);
        $recordService
            ->expects($this->exactly(4))
            ->method('prepareEntityForOutput')
            ->willReturnCallback(function (Entity $entity) use (&$log): void {
                $log[] = 'prepare:' . $entity->getId();
            });

        $kanban = $this->createKanban(
            statusList: ['Not Started', 'Started', 'Completed'],
            collectionsByStatus: [
                'Not Started' => new EntityCollection([$t1, $t2], 'Task'),
                'Started' => new EntityCollection([], 'Task'),
                'Completed' => new EntityCollection([$t3, $t4], 'Task'),
            ],
            countsByStatus: [
                'Not Started' => 2,
                'Started' => 0,
                'Completed' => 2,
            ],
            overallTotal: 4,
            listLoadProcessor: $listLoadProcessor,
            recordService: $recordService,
            log: $log,
            capturedSearchParams: $capturedSearchParams,
            capturedBaseQuery: $capturedBaseQuery,
            capturedQueriesByStatus: $capturedQueriesByStatus,
        );

        $result = $kanban
            ->setEntityType('Task')
            ->setSearchParams(SearchParams::fromRaw([
                'select' => ['id', 'name', 'parentId', 'parentType', 'parentName'],
            ]))
            ->getResult();

        $this->assertNotNull($capturedSearchParams);
        $this->assertNull($capturedSearchParams->getMaxSize());
        $this->assertNotNull($capturedBaseQuery);
        $this->assertNull($capturedBaseQuery->getLimit());
        $this->assertSame(['Not Started', 'Started', 'Completed'], array_keys($capturedQueriesByStatus));
        $this->assertNull($capturedQueriesByStatus['Not Started']->getLimit());
        $this->assertNull($capturedQueriesByStatus['Started']->getLimit());
        $this->assertNull($capturedQueriesByStatus['Completed']->getLimit());

        $this->assertSame(4, $result->getTotal());
        $groups = $result->getGroups();
        $this->assertCount(3, $groups);
        $this->assertSame('Not Started', $groups[0]->name);
        $this->assertSame(2, $groups[0]->collection->getTotal());
        $this->assertSame('Started', $groups[1]->name);
        $this->assertSame(0, $groups[1]->collection->getTotal());
        $this->assertSame('Completed', $groups[2]->name);
        $this->assertSame(2, $groups[2]->collection->getTotal());

        $this->assertSame(
            [
                'find:Not Started',
                'count:Not Started',
                'find:Started',
                'count:Started',
                'find:Completed',
                'count:Completed',
                'batch:t1,t2,t3,t4',
                'prepare:t1',
                'prepare:t2',
                'prepare:t3',
                'prepare:t4',
                'count:total',
            ],
            $log
        );
    }

    public function testCountDisabledTrimsOverflowRowBeforeProcessCollection(): void
    {
        $t1 = $this->createTask('t1', 'Not Started');
        $t2 = $this->createTask('t2', 'Not Started');
        $tOverflow = $this->createTask('t-overflow', 'Not Started');
        $t3 = $this->createTask('t3', 'Completed');

        $select = ['id', 'name', 'parentId', 'parentType', 'parentName'];
        $maxSize = 2;

        $log = [];
        $batchedIds = [];
        $preparedIds = [];
        $capturedSearchParams = null;
        $capturedBaseQuery = null;
        $capturedQueriesByStatus = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $entities, ?FieldLoaderParams $params) use (&$log, &$batchedIds, $select): void {
                $this->assertNotNull($params);
                $this->assertSame($select, $params->getSelect());

                $ids = [];

                foreach ($entities as $e) {
                    $id = $e->getId();
                    $ids[] = $id;
                    $batchedIds[] = $id;
                }

                $log[] = 'batch:' . implode(',', $ids);
            });

        $recordService = $this->createMock(RecordService::class);
        $recordService
            ->expects($this->exactly(3))
            ->method('prepareEntityForOutput')
            ->willReturnCallback(function (Entity $entity) use (&$log, &$preparedIds): void {
                $id = $entity->getId();
                $preparedIds[] = $id;
                $log[] = 'prepare:' . $id;
            });

        $kanban = $this->createKanban(
            statusList: ['Not Started', 'Completed'],
            collectionsByStatus: [
                'Not Started' => new EntityCollection([$t1, $t2, $tOverflow], 'Task'),
                'Completed' => new EntityCollection([$t3], 'Task'),
            ],
            countsByStatus: [],
            overallTotal: 0,
            listLoadProcessor: $listLoadProcessor,
            recordService: $recordService,
            expectNoCount: true,
            log: $log,
            capturedSearchParams: $capturedSearchParams,
            capturedBaseQuery: $capturedBaseQuery,
            capturedQueriesByStatus: $capturedQueriesByStatus,
        );

        $result = $kanban
            ->setEntityType('Task')
            ->setCountDisabled(true)
            ->setSearchParams(SearchParams::fromRaw([
                'select' => $select,
                'maxSize' => $maxSize,
            ]))
            ->getResult();

        $this->assertNotNull($capturedSearchParams);
        $this->assertSame($maxSize + 1, $capturedSearchParams->getMaxSize());
        $this->assertNotNull($capturedBaseQuery);
        $this->assertSame($maxSize + 1, $capturedBaseQuery->getLimit());
        $this->assertSame(['Not Started', 'Completed'], array_keys($capturedQueriesByStatus));
        $this->assertSame($maxSize + 1, $capturedQueriesByStatus['Not Started']->getLimit());
        $this->assertSame($maxSize + 1, $capturedQueriesByStatus['Completed']->getLimit());

        $this->assertSame(['t1', 't2', 't3'], $batchedIds);
        $this->assertSame(['t1', 't2', 't3'], $preparedIds);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());

        $groups = $result->getGroups();
        $this->assertCount(2, $groups);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $groups[0]->collection->getTotal());
        $group0Entities = iterator_to_array($groups[0]->collection->getCollection());
        $this->assertCount(2, $group0Entities);
        $this->assertSame(
            ['t1', 't2'],
            array_map(static fn (Entity $e): string => $e->getId(), $group0Entities)
        );
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $groups[1]->collection->getTotal());
        $group1Entities = iterator_to_array($groups[1]->collection->getCollection());
        $this->assertCount(1, $group1Entities);
        $this->assertSame(
            ['t3'],
            array_map(static fn (Entity $e): string => $e->getId(), $group1Entities)
        );

        $this->assertSame(
            [
                'find:Not Started',
                'find:Completed',
                'batch:t1,t2,t3',
                'prepare:t1',
                'prepare:t2',
                'prepare:t3',
            ],
            $log,
            'Overflow row t-overflow must be trimmed before processCollection() and prepareEntityForOutput().'
        );
    }

    public function testCountDisabledNoOverflowReturnsTotalHasNoMore(): void
    {
        $t1 = $this->createTask('t1', 'Not Started');
        $t2 = $this->createTask('t2', 'Not Started');
        $t3 = $this->createTask('t3', 'Completed');

        $select = ['id', 'name', 'parentId', 'parentType', 'parentName'];
        $maxSize = 2;

        $log = [];
        $capturedSearchParams = null;
        $capturedBaseQuery = null;
        $capturedQueriesByStatus = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $entities, ?FieldLoaderParams $params) use (&$log, $select): void {
                $this->assertNotNull($params);
                $this->assertSame($select, $params->getSelect());

                $ids = [];

                foreach ($entities as $e) {
                    $ids[] = $e->getId();
                }

                $log[] = 'batch:' . implode(',', $ids);
            });

        $recordService = $this->createMock(RecordService::class);
        $recordService
            ->expects($this->exactly(3))
            ->method('prepareEntityForOutput')
            ->willReturnCallback(function (Entity $entity) use (&$log): void {
                $log[] = 'prepare:' . $entity->getId();
            });

        $kanban = $this->createKanban(
            statusList: ['Not Started', 'Completed'],
            collectionsByStatus: [
                'Not Started' => new EntityCollection([$t1, $t2], 'Task'),
                'Completed' => new EntityCollection([$t3], 'Task'),
            ],
            countsByStatus: [],
            overallTotal: 0,
            listLoadProcessor: $listLoadProcessor,
            recordService: $recordService,
            expectNoCount: true,
            log: $log,
            capturedSearchParams: $capturedSearchParams,
            capturedBaseQuery: $capturedBaseQuery,
            capturedQueriesByStatus: $capturedQueriesByStatus,
        );

        $result = $kanban
            ->setEntityType('Task')
            ->setCountDisabled(true)
            ->setSearchParams(SearchParams::fromRaw([
                'select' => $select,
                'maxSize' => $maxSize,
            ]))
            ->getResult();

        $this->assertNotNull($capturedSearchParams);
        $this->assertSame($maxSize + 1, $capturedSearchParams->getMaxSize());
        $this->assertNotNull($capturedBaseQuery);
        $this->assertSame($maxSize + 1, $capturedBaseQuery->getLimit());
        $this->assertSame(['Not Started', 'Completed'], array_keys($capturedQueriesByStatus));
        $this->assertSame($maxSize + 1, $capturedQueriesByStatus['Not Started']->getLimit());
        $this->assertSame($maxSize + 1, $capturedQueriesByStatus['Completed']->getLimit());

        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());

        $groups = $result->getGroups();
        $this->assertCount(2, $groups);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $groups[0]->collection->getTotal());
        $this->assertSame(
            ['t1', 't2'],
            array_map(static fn (Entity $e): string => $e->getId(), iterator_to_array($groups[0]->collection->getCollection()))
        );
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $groups[1]->collection->getTotal());
        $this->assertSame(
            ['t3'],
            array_map(static fn (Entity $e): string => $e->getId(), iterator_to_array($groups[1]->collection->getCollection()))
        );

        $this->assertSame(
            [
                'find:Not Started',
                'find:Completed',
                'batch:t1,t2,t3',
                'prepare:t1',
                'prepare:t2',
                'prepare:t3',
            ],
            $log
        );
    }

    public function testCountDisabledWithZeroMaxSizeTrimsSingleOverflowRowBeforeProcessCollection(): void
    {
        $tOverflow = $this->createTask('t-overflow', 'Not Started');

        $log = [];
        $capturedSearchParams = null;
        $capturedBaseQuery = null;
        $capturedQueriesByStatus = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor->expects($this->never())->method('processCollection');

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('prepareEntityForOutput');

        $kanban = $this->createKanban(
            statusList: ['Not Started', 'Completed'],
            collectionsByStatus: [
                'Not Started' => new EntityCollection([$tOverflow], 'Task'),
                'Completed' => new EntityCollection([], 'Task'),
            ],
            countsByStatus: [],
            overallTotal: 0,
            listLoadProcessor: $listLoadProcessor,
            recordService: $recordService,
            expectNoCount: true,
            log: $log,
            capturedSearchParams: $capturedSearchParams,
            capturedBaseQuery: $capturedBaseQuery,
            capturedQueriesByStatus: $capturedQueriesByStatus,
        );

        $result = $kanban
            ->setEntityType('Task')
            ->setCountDisabled(true)
            ->setSearchParams(SearchParams::fromRaw(['maxSize' => 0]))
            ->getResult();

        $this->assertNotNull($capturedSearchParams);
        $this->assertSame(1, $capturedSearchParams->getMaxSize());
        $this->assertNotNull($capturedBaseQuery);
        $this->assertSame(1, $capturedBaseQuery->getLimit());
        $this->assertSame(['Not Started', 'Completed'], array_keys($capturedQueriesByStatus));
        $this->assertSame(1, $capturedQueriesByStatus['Not Started']->getLimit());
        $this->assertSame(1, $capturedQueriesByStatus['Completed']->getLimit());

        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());

        $groups = $result->getGroups();
        $this->assertCount(2, $groups);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $groups[0]->collection->getTotal());
        $this->assertSame([], iterator_to_array($groups[0]->collection->getCollection()));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $groups[1]->collection->getTotal());
        $this->assertSame([], iterator_to_array($groups[1]->collection->getCollection()));

        $this->assertSame(
            [
                'find:Not Started',
                'find:Completed',
            ],
            $log,
            'Single overflow row for maxSize=0 must be trimmed to [] before processCollection() and prepareEntityForOutput().'
        );
    }

    public function testEmptyColumnsDoNotCallProcessCollection(): void
    {
        $log = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor->expects($this->never())->method('processCollection');

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('prepareEntityForOutput');

        $kanban = $this->createKanban(
            statusList: ['Not Started', 'Completed'],
            collectionsByStatus: [
                'Not Started' => new EntityCollection([], 'Task'),
                'Completed' => new EntityCollection([], 'Task'),
            ],
            countsByStatus: [
                'Not Started' => 0,
                'Completed' => 0,
            ],
            overallTotal: 0,
            listLoadProcessor: $listLoadProcessor,
            recordService: $recordService,
            log: $log,
        );

        $result = $kanban
            ->setEntityType('Task')
            ->setSearchParams(SearchParams::create())
            ->getResult();

        $this->assertSame(0, $result->getTotal());
        $this->assertCount(2, $result->getGroups());
        $this->assertSame(
            [
                'find:Not Started',
                'count:Not Started',
                'find:Completed',
                'count:Completed',
                'count:total',
            ],
            $log
        );
    }

    public function testStageCountQueryOmitsKanbanOrderLeftJoinWhenUserOrderingEnabled(): void
    {
        $t1 = $this->createTask('t1', 'Not Started');
        $t2 = $this->createTask('t2', 'Completed');

        $capturedQueriesByStatus = [];
        $capturedCountQueriesByStatus = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor->expects($this->once())->method('processCollection');

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->exactly(2))->method('prepareEntityForOutput');

        $kanban = $this->createKanban(
            statusList: ['Not Started', 'Completed'],
            collectionsByStatus: [
                'Not Started' => new EntityCollection([$t1], 'Task'),
                'Completed' => new EntityCollection([$t2], 'Task'),
            ],
            countsByStatus: [
                'Not Started' => 1,
                'Completed' => 1,
            ],
            overallTotal: 2,
            listLoadProcessor: $listLoadProcessor,
            recordService: $recordService,
            capturedQueriesByStatus: $capturedQueriesByStatus,
            capturedCountQueriesByStatus: $capturedCountQueriesByStatus,
        );

        $result = $kanban
            ->setEntityType('Task')
            ->setUserId('user-1')
            ->setOrderDisabled(false)
            ->setSearchParams(SearchParams::create())
            ->getResult();

        $this->assertSame(2, $result->getTotal());
        $this->assertSame(['Not Started', 'Completed'], array_keys($capturedQueriesByStatus));
        $this->assertSame(['Not Started', 'Completed'], array_keys($capturedCountQueriesByStatus));

        foreach (['Not Started', 'Completed'] as $status) {
            $findQuery = $capturedQueriesByStatus[$status];
            $findJoins = $findQuery->getJoins();
            $this->assertCount(1, $findJoins);
            $this->assertSame('KanbanOrder', $findJoins[0]->getTarget());
            $this->assertSame('kanbanOrder', $findJoins[0]->getAlias());
            $this->assertSame(JoinType::left, $findJoins[0]->getType());
            $findOrder = $findQuery->getOrder();
            $this->assertCount(1, $findOrder);
            $this->assertSame('COALESCE:(kanbanOrder.order, 51)', $findOrder[0]->getExpression()->getValue());

            $countQuery = $capturedCountQueriesByStatus[$status];
            $this->assertSame(
                [],
                $countQuery->getJoins(),
                'Per-stage COUNT(*) query must NOT join KanbanOrder.'
            );
            $this->assertSame(
                [],
                $countQuery->getOrder(),
                'Per-stage COUNT(*) query must NOT carry KanbanOrder COALESCE ORDER BY.'
            );
            $this->assertSame(['status' => $status], $countQuery->getWhere()?->getRaw());
        }
    }
}
