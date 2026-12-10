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

namespace tests\unit\Espo\Services;

use Espo\Core\Acl;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as FieldLoaderParams;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Import as ImportEntity;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Query\Select;
use Espo\Repositories\Import as ImportRepository;
use Espo\Services\Import as ImportService;
use PHPUnit\Framework\TestCase;

class ImportTest extends TestCase
{
    public function testFindLinkedUsesProcessCollectionBeforePrepareEntityForOutput(): void
    {
        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('get')->with('entityType')->willReturn('Task');

        $t1 = new BaseEntity('Task', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $t1->set('id', 't1');
        $t2 = new BaseEntity('Task', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $t2->set('id', 't2');
        $t3 = new BaseEntity('Task', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $t3->set('id', 't3');

        $collection = new EntityCollection([$t1, $t2, $t3], 'Task');

        $query = Select::fromRaw(['from' => 'Task']);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->with('Task')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder->method('withSearchParams')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($query);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $repository = $this->createMock(ImportRepository::class);
        $repository->method('getById')->with('import-1')->willReturn($importEntity);
        $repository->method('findResultRecords')->with($importEntity, 'imported', $query)->willReturn($collection);
        $repository->method('countResultRecords')->with($importEntity, 'imported', $query)->willReturn(3);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Import')->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);

        $log = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->with($this->identicalTo($collection), $this->isInstanceOf(FieldLoaderParams::class))
            ->willReturnCallback(function (iterable $items, ?FieldLoaderParams $params = null) use (&$log): void {
                $this->assertInstanceOf(FieldLoaderParams::class, $params);
                $this->assertNull($params->getSelect());

                $ids = [];

                foreach ($items as $e) {
                    $ids[] = $e->getId();
                }

                $log[] = 'batch:' . implode(',', $ids);
            });

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->method('create')
            ->with(ListLoadProcessor::class)
            ->willReturn($listLoadProcessor);

        $recordService = $this->createMock(RecordService::class);
        $recordService
            ->expects($this->exactly(3))
            ->method('prepareEntityForOutput')
            ->willReturnCallback(function (Entity $entity) use (&$log): void {
                $log[] = 'prepare:' . $entity->getId();
            });

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Task')->willReturn($recordService);

        $service = new ImportService($selectBuilderFactory);
        $service->setEntityManager($entityManager);
        $service->setAcl($acl);
        $service->setInjectableFactory($injectableFactory);
        $service->setRecordServiceContainer($recordServiceContainer);

        $result = $service->findLinked('import-1', 'imported', SearchParams::create());

        $this->assertSame(3, $result->getTotal());
        $this->assertSame($collection, $result->getCollection());
        $this->assertSame(
            [
                'batch:t1,t2,t3',
                'prepare:t1',
                'prepare:t2',
                'prepare:t3',
            ],
            $log
        );
    }

    public function testFindLinkedForwardsSearchParamsSelectToListLoadProcessor(): void
    {
        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('get')->with('entityType')->willReturn('Task');

        $t1 = new BaseEntity('Task', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $t1->set('id', 't1');
        $t2 = new BaseEntity('Task', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $t2->set('id', 't2');

        $collection = new EntityCollection([$t1, $t2], 'Task');

        $select = ['id', 'name', 'parentId', 'parentType', 'parentName'];
        $searchParams = SearchParams::fromRaw(['select' => $select]);

        $query = Select::fromRaw(['from' => 'Task']);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->with('Task')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder->method('withSearchParams')->with($searchParams)->willReturnSelf();
        $selectBuilder->method('build')->willReturn($query);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $repository = $this->createMock(ImportRepository::class);
        $repository->method('getById')->with('import-2')->willReturn($importEntity);
        $repository->method('findResultRecords')->with($importEntity, 'updated', $query)->willReturn($collection);
        $repository->method('countResultRecords')->with($importEntity, 'updated', $query)->willReturn(2);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Import')->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);

        $capturedParams = null;

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->with($this->identicalTo($collection), $this->isInstanceOf(FieldLoaderParams::class))
            ->willReturnCallback(static function (iterable $items, ?FieldLoaderParams $params = null) use (&$capturedParams): void {
                $capturedParams = $params;
            });

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->method('create')
            ->with(ListLoadProcessor::class)
            ->willReturn($listLoadProcessor);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->exactly(2))->method('prepareEntityForOutput');

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Task')->willReturn($recordService);

        $service = new ImportService($selectBuilderFactory);
        $service->setEntityManager($entityManager);
        $service->setAcl($acl);
        $service->setInjectableFactory($injectableFactory);
        $service->setRecordServiceContainer($recordServiceContainer);

        $result = $service->findLinked('import-2', 'updated', $searchParams);

        $this->assertSame(2, $result->getTotal());
        $this->assertSame($collection, $result->getCollection());
        $this->assertInstanceOf(FieldLoaderParams::class, $capturedParams);
        $this->assertSame($select, $capturedParams->getSelect());
    }
}
