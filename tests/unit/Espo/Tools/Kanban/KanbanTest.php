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
     */
    private function createKanban(
        array $statusList,
        array $collectionsByStatus,
        array $countsByStatus,
        int $overallTotal,
        ListLoadProcessor $listLoadProcessor,
        RecordService $recordService,
    ): Kanban {
        $baseQuery = Select::fromRaw(['from' => 'Task']);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('withSearchParams')->willReturnSelf();
        $coreSelectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $coreSelectBuilder->method('build')->willReturn($baseQuery);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);

        $repository = $this->createMock(RDBRepository::class);
        $repository
            ->method('clone')
            ->willReturnCallback(
                function (Select $query) use ($collectionsByStatus, $countsByStatus, $overallTotal): RDBSelectBuilder {
                    $where = $query->getWhere()?->getRaw() ?? [];
                    $status = $where['status'] ?? null;

                    $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);

                    if (is_string($status)) {
                        $rdbSelectBuilder
                            ->method('find')
                            ->willReturn($collectionsByStatus[$status] ?? new EntityCollection([], 'Task'));
                        $rdbSelectBuilder
                            ->method('count')
                            ->willReturn($countsByStatus[$status] ?? 0);
                    } else {
                        $rdbSelectBuilder
                            ->method('count')
                            ->willReturn($overallTotal);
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
        );

        $result = $kanban
            ->setEntityType('Task')
            ->setSearchParams(SearchParams::fromRaw([
                'select' => ['id', 'name', 'parentId', 'parentType', 'parentName'],
            ]))
            ->getResult();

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
                'batch:t1,t2,t3,t4',
                'prepare:t1',
                'prepare:t2',
                'prepare:t3',
                'prepare:t4',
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

        $batchedIds = [];
        $preparedIds = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $entities) use (&$batchedIds): void {
                foreach ($entities as $e) {
                    $batchedIds[] = $e->getId();
                }
            });

        $recordService = $this->createMock(RecordService::class);
        $recordService
            ->expects($this->exactly(3))
            ->method('prepareEntityForOutput')
            ->willReturnCallback(function (Entity $entity) use (&$preparedIds): void {
                $preparedIds[] = $entity->getId();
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
        );

        $result = $kanban
            ->setEntityType('Task')
            ->setCountDisabled(true)
            ->setSearchParams(SearchParams::fromRaw(['maxSize' => 2]))
            ->getResult();

        $this->assertSame(['t1', 't2', 't3'], $batchedIds);
        $this->assertSame(['t1', 't2', 't3'], $preparedIds);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());

        $groups = $result->getGroups();
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $groups[0]->collection->getTotal());
        $this->assertCount(2, iterator_to_array($groups[0]->collection->getCollection()));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $groups[1]->collection->getTotal());
        $this->assertCount(1, iterator_to_array($groups[1]->collection->getCollection()));
    }

    public function testEmptyColumnsDoNotCallProcessCollection(): void
    {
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
        );

        $result = $kanban
            ->setEntityType('Task')
            ->setSearchParams(SearchParams::create())
            ->getResult();

        $this->assertSame(0, $result->getTotal());
        $this->assertCount(2, $result->getGroups());
    }
}
