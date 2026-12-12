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

namespace tests\unit\Espo\Core\Record;

use Espo\Core\Acl;
use Espo\Core\Acl\Table as AclTable;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as FieldLoaderParams;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\FindParams;
use Espo\Core\Record\Output\Filter as OutputFilter;
use Espo\Core\Record\Output\FilterProvider;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Record\Service;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use PHPUnit\Framework\TestCase;

class ServiceBatchOverflowTest extends TestCase
{
    public function testFindNoTotalTrimsOverflowBeforeBatchLoadAndPrepareForOutput(): void
    {
        $e1 = $this->createTask('t1');
        $e2 = $this->createTask('t2');
        $e3 = $this->createTask('t3-overflow');

        $rawCollection = new EntityCollection([$e1, $e2, $e3], 'Task');
        $select = ['id', 'name', 'parentId', 'parentType', 'parentName'];

        $log = [];
        $capturedSearchParams = null;
        $capturedQuery = null;
        $service = $this->createServiceForFind(
            entityType: 'Task',
            rawCollection: $rawCollection,
            countDisabledMeta: false,
            log: $log,
            expectedSelect: $select,
            capturedSearchParams: $capturedSearchParams,
            capturedQuery: $capturedQuery,
        );

        $maxSize = 2;
        $searchParams = SearchParams::fromRaw([
            'select' => $select,
            'maxSize' => $maxSize,
        ]);

        $result = $service->find($searchParams, FindParams::create()->withNoTotal());

        $this->assertNotNull($capturedSearchParams);
        $this->assertSame($maxSize + 1, $capturedSearchParams->getMaxSize());
        $this->assertNotNull($capturedQuery);
        $this->assertSame($maxSize + 1, $capturedQuery->getLimit());
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());

        $returnedIds = array_map(
            static fn (Entity $e): string => $e->getId(),
            iterator_to_array($result->getCollection())
        );

        $this->assertSame(['t1', 't2'], $returnedIds);
        $this->assertSame(
            [
                'find',
                'batch:t1,t2',
                'output:t1',
                'output:t2',
            ],
            $log,
            'Overflow row t3-overflow must be trimmed before batch-loading and prepareEntityForOutput().'
        );
    }

    public function testFindNoTotalNoOverflowReturnsTotalHasNoMore(): void
    {
        $e1 = $this->createTask('t1');
        $e2 = $this->createTask('t2');

        $rawCollection = new EntityCollection([$e1, $e2], 'Task');
        $select = ['id', 'name', 'parentId', 'parentType', 'parentName'];

        $log = [];
        $capturedSearchParams = null;
        $capturedQuery = null;
        $service = $this->createServiceForFind(
            entityType: 'Task',
            rawCollection: $rawCollection,
            countDisabledMeta: false,
            log: $log,
            expectedSelect: $select,
            capturedSearchParams: $capturedSearchParams,
            capturedQuery: $capturedQuery,
        );

        $maxSize = 2;
        $result = $service->find(
            SearchParams::fromRaw([
                'select' => $select,
                'maxSize' => $maxSize,
            ]),
            FindParams::create()->withNoTotal()
        );

        $this->assertNotNull($capturedSearchParams);
        $this->assertSame($maxSize + 1, $capturedSearchParams->getMaxSize());
        $this->assertNotNull($capturedQuery);
        $this->assertSame($maxSize + 1, $capturedQuery->getLimit());
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());

        $returnedIds = array_map(
            static fn (Entity $e): string => $e->getId(),
            iterator_to_array($result->getCollection())
        );

        $this->assertSame(['t1', 't2'], $returnedIds);
        $this->assertSame(
            [
                'find',
                'batch:t1,t2',
                'output:t1',
                'output:t2',
            ],
            $log
        );
    }

    public function testFindCountDisabledMetadataTrimsOverflowBeforeBatchLoadAndPrepareForOutput(): void
    {
        $e1 = $this->createTask('t1');
        $e2 = $this->createTask('t2');
        $e3 = $this->createTask('t3-overflow');

        $rawCollection = new EntityCollection([$e1, $e2, $e3], 'Task');
        $select = ['id', 'name'];

        $log = [];
        $capturedSearchParams = null;
        $capturedQuery = null;
        $service = $this->createServiceForFind(
            entityType: 'Task',
            rawCollection: $rawCollection,
            countDisabledMeta: true,
            log: $log,
            expectedSelect: $select,
            capturedSearchParams: $capturedSearchParams,
            capturedQuery: $capturedQuery,
        );

        $maxSize = 2;
        $searchParams = SearchParams::fromRaw([
            'select' => $select,
            'maxSize' => $maxSize,
        ]);

        $result = $service->find($searchParams);

        $this->assertNotNull($capturedSearchParams);
        $this->assertSame($maxSize + 1, $capturedSearchParams->getMaxSize());
        $this->assertNotNull($capturedQuery);
        $this->assertSame($maxSize + 1, $capturedQuery->getLimit());
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());

        $returnedIds = array_map(
            static fn (Entity $e): string => $e->getId(),
            iterator_to_array($result->getCollection())
        );

        $this->assertSame(['t1', 't2'], $returnedIds);
        $this->assertSame(
            [
                'find',
                'batch:t1,t2',
                'output:t1',
                'output:t2',
            ],
            $log
        );
    }

    public function testFindNoTotalWithNullAndZeroMaxSizePreservesBehavior(): void
    {
        $select = ['id', 'name'];

        // Case 1: maxSize === null
        $e1 = $this->createTask('t1');
        $e2 = $this->createTask('t2');
        $rawCollectionNull = new EntityCollection([$e1, $e2], 'Task');

        $logNull = [];
        $capturedSearchParamsNull = null;
        $capturedQueryNull = null;
        $serviceNull = $this->createServiceForFind(
            entityType: 'Task',
            rawCollection: $rawCollectionNull,
            countDisabledMeta: false,
            log: $logNull,
            expectedSelect: $select,
            capturedSearchParams: $capturedSearchParamsNull,
            capturedQuery: $capturedQueryNull,
        );

        $resultNull = $serviceNull->find(
            SearchParams::fromRaw(['select' => $select]),
            FindParams::create()->withNoTotal()
        );

        $this->assertNotNull($capturedSearchParamsNull);
        $this->assertNull($capturedSearchParamsNull->getMaxSize());
        $this->assertNotNull($capturedQueryNull);
        $this->assertNull($capturedQueryNull->getLimit());
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $resultNull->getTotal());
        $this->assertCount(2, iterator_to_array($resultNull->getCollection()));
        $this->assertSame(['find', 'batch:t1,t2', 'output:t1', 'output:t2'], $logNull);

        // Case 2: maxSize === 0 (empty collection)
        $rawCollectionZero = new EntityCollection([], 'Task');
        $logZero = [];
        $capturedSearchParamsZero = null;
        $capturedQueryZero = null;
        $serviceZero = $this->createServiceForFind(
            entityType: 'Task',
            rawCollection: $rawCollectionZero,
            countDisabledMeta: false,
            log: $logZero,
            expectedSelect: $select,
            capturedSearchParams: $capturedSearchParamsZero,
            capturedQuery: $capturedQueryZero,
        );

        $resultZero = $serviceZero->find(
            SearchParams::fromRaw(['select' => $select, 'maxSize' => 0]),
            FindParams::create()->withNoTotal()
        );

        $this->assertNotNull($capturedSearchParamsZero);
        $this->assertSame(0, $capturedSearchParamsZero->getMaxSize());
        $this->assertNotNull($capturedQueryZero);
        $this->assertSame(0, $capturedQueryZero->getLimit());
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $resultZero->getTotal());
        $this->assertCount(0, iterator_to_array($resultZero->getCollection()));
        $this->assertSame(['find', 'batch:'], $logZero);
    }

    public function testFindNoTotalWithZeroMaxSizeTrimsSingleOverflowRowBeforeBatchLoad(): void
    {
        $overflow = $this->createTask('t1-overflow');
        $rawCollection = new EntityCollection([$overflow], 'Task');
        $select = ['id', 'name', 'parentId', 'parentType', 'parentName'];

        $log = [];
        $capturedSearchParams = null;
        $capturedQuery = null;
        $service = $this->createServiceForFind(
            entityType: 'Task',
            rawCollection: $rawCollection,
            countDisabledMeta: false,
            log: $log,
            expectedSelect: $select,
            capturedSearchParams: $capturedSearchParams,
            capturedQuery: $capturedQuery,
        );

        $result = $service->find(
            SearchParams::fromRaw(['select' => $select, 'maxSize' => 0]),
            FindParams::create()->withNoTotal()
        );

        $this->assertNotNull($capturedSearchParams);
        $this->assertSame(0, $capturedSearchParams->getMaxSize());
        $this->assertNotNull($capturedQuery);
        $this->assertSame(0, $capturedQuery->getLimit());
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertSame([], iterator_to_array($result->getCollection()));
        $this->assertSame(
            [
                'find',
                'batch:',
            ],
            $log,
            'Single overflow row for maxSize=0 must be trimmed to [] before batch-loading and output filtering.'
        );
    }

    public function testFindLinkedCountDisabledTrimsOverflowBeforeBatchLoadAndPrepareForOutput(): void
    {
        $t1 = $this->createTask('lt1');
        $t2 = $this->createTask('lt2');
        $t3 = $this->createTask('lt3-overflow');

        $rawCollection = new EntityCollection([$t1, $t2, $t3], 'Task');
        $select = ['id', 'name', 'parentId', 'parentType', 'parentName'];

        $log = [];
        $capturedSearchParams = null;
        $capturedQuery = null;
        $service = $this->createServiceForFindLinked(
            rawCollection: $rawCollection,
            expectedOutputCount: 2,
            expectedSelect: $select,
            log: $log,
            capturedSearchParams: $capturedSearchParams,
            capturedQuery: $capturedQuery,
        );

        $maxSize = 2;
        $result = $service->findLinked(
            'acc-1',
            'tasks',
            SearchParams::fromRaw([
                'select' => $select,
                'maxSize' => $maxSize,
            ])
        );

        $this->assertNotNull($capturedSearchParams);
        $this->assertSame($maxSize + 1, $capturedSearchParams->getMaxSize());
        $this->assertNotNull($capturedQuery);
        $this->assertSame($maxSize + 1, $capturedQuery->getLimit());
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());

        $returnedIds = array_map(
            static fn (Entity $e): string => $e->getId(),
            iterator_to_array($result->getCollection())
        );

        $this->assertSame(['lt1', 'lt2'], $returnedIds);
        $this->assertSame(
            [
                'find',
                'batch:lt1,lt2',
                'output:lt1',
                'output:lt2',
            ],
            $log,
            'Overflow row lt3-overflow must be trimmed before batch-loading and prepareEntityForOutput() in findLinked().'
        );
    }

    public function testFindLinkedCountDisabledNoOverflowReturnsTotalHasNoMore(): void
    {
        $t1 = $this->createTask('lt1');
        $t2 = $this->createTask('lt2');

        $rawCollection = new EntityCollection([$t1, $t2], 'Task');
        $select = ['id', 'name', 'parentId', 'parentType', 'parentName'];

        $log = [];
        $capturedSearchParams = null;
        $capturedQuery = null;
        $service = $this->createServiceForFindLinked(
            rawCollection: $rawCollection,
            expectedOutputCount: 2,
            expectedSelect: $select,
            log: $log,
            capturedSearchParams: $capturedSearchParams,
            capturedQuery: $capturedQuery,
        );

        $maxSize = 2;
        $result = $service->findLinked(
            'acc-1',
            'tasks',
            SearchParams::fromRaw([
                'select' => $select,
                'maxSize' => $maxSize,
            ])
        );

        $this->assertNotNull($capturedSearchParams);
        $this->assertSame($maxSize + 1, $capturedSearchParams->getMaxSize());
        $this->assertNotNull($capturedQuery);
        $this->assertSame($maxSize + 1, $capturedQuery->getLimit());
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());

        $returnedIds = array_map(
            static fn (Entity $e): string => $e->getId(),
            iterator_to_array($result->getCollection())
        );

        $this->assertSame(['lt1', 'lt2'], $returnedIds);
        $this->assertSame(
            [
                'find',
                'batch:lt1,lt2',
                'output:lt1',
                'output:lt2',
            ],
            $log
        );
    }

    public function testFindLinkedCountDisabledWithZeroMaxSizeTrimsSingleOverflowRowBeforeBatchLoad(): void
    {
        $overflow = $this->createTask('lt1-overflow');
        $rawCollection = new EntityCollection([$overflow], 'Task');
        $select = ['id', 'name'];

        $log = [];
        $capturedSearchParams = null;
        $capturedQuery = null;
        $service = $this->createServiceForFindLinked(
            rawCollection: $rawCollection,
            expectedOutputCount: 0,
            expectedSelect: $select,
            log: $log,
            capturedSearchParams: $capturedSearchParams,
            capturedQuery: $capturedQuery,
        );

        $result = $service->findLinked(
            'acc-1',
            'tasks',
            SearchParams::fromRaw([
                'select' => $select,
                'maxSize' => 0,
            ])
        );

        $this->assertNotNull($capturedSearchParams);
        $this->assertSame(0, $capturedSearchParams->getMaxSize());
        $this->assertNotNull($capturedQuery);
        $this->assertSame(0, $capturedQuery->getLimit());
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertSame([], iterator_to_array($result->getCollection()));
        $this->assertSame(
            [
                'find',
                'batch:',
            ],
            $log
        );
    }

    private function createTask(string $id): Entity
    {
        $entity = new BaseEntity('Task', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $entity->set('id', $id);

        return $entity;
    }

    /**
     * @param EntityCollection<Entity> $rawCollection
     * @param string[] $log
     * @param ?string[] $expectedSelect
     * @param-out ?SearchParams $capturedSearchParams
     * @param-out ?Select $capturedQuery
     * @return Service<Entity>
     */
    private function createServiceForFind(
        string $entityType,
        EntityCollection $rawCollection,
        bool $countDisabledMeta,
        array &$log,
        ?array $expectedSelect = null,
        ?SearchParams &$capturedSearchParams = null,
        ?Select &$capturedQuery = null,
    ): Service {
        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $collection, ?FieldLoaderParams $params) use (&$log, $expectedSelect): void {
                $this->assertNotNull($params);
                $this->assertSame($expectedSelect, $params->getSelect());

                $ids = [];

                foreach ($collection as $entity) {
                    $ids[] = $entity->getId();
                }

                $log[] = 'batch:' . implode(',', $ids);
            });

        $outputFilter = $this->createMock(OutputFilter::class);
        $outputFilter
            ->method('filter')
            ->willReturnCallback(function (Entity $entity) use (&$log): void {
                $log[] = 'output:' . $entity->getId();
            });

        $filterProvider = $this->createMock(FilterProvider::class);
        $filterProvider->method('get')->with($entityType)->willReturn([$outputFilter]);

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->with($entityType)->willReturn([]);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder
            ->method('withSearchParams')
            ->willReturnCallback(
                static function (SearchParams $params) use ($selectBuilder, &$capturedSearchParams): SelectBuilder {
                    $capturedSearchParams = $params;

                    return $selectBuilder;
                }
            );
        $selectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $selectBuilder
            ->method('build')
            ->willReturnCallback(
                static function () use ($entityType, &$capturedSearchParams): Select {
                    $raw = ['from' => $entityType];

                    if ($capturedSearchParams?->getMaxSize() !== null) {
                        $raw['limit'] = $capturedSearchParams->getMaxSize();
                    }

                    return Select::fromRaw($raw);
                }
            );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->willReturnCallback(
            function (string $className) use ($applierProvider, $filterProvider): object {
                if ($className === ApplierClassNameListProvider::class) {
                    return $applierProvider;
                }

                if ($className === FilterProvider::class) {
                    return $filterProvider;
                }

                $this->fail("Unexpected injectableFactory->create($className)");
            }
        );
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            function (string $className) use ($listLoadProcessor, $selectBuilderFactory, $filterProvider): object {
                if ($className === ListLoadProcessor::class) {
                    return $listLoadProcessor;
                }

                if ($className === SelectBuilderFactory::class) {
                    return $selectBuilderFactory;
                }

                if ($className === FilterProvider::class) {
                    return $filterProvider;
                }

                $this->fail("Unexpected injectableFactory->createWithBinding($className)");
            }
        );

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder
            ->method('find')
            ->willReturnCallback(
                static function () use ($rawCollection, &$log): EntityCollection {
                    $log[] = 'find';

                    return $rawCollection;
                }
            );
        $rdbSelectBuilder->expects($this->never())->method('count');

        $repository = $this->createMock(RDBRepository::class);
        $repository
            ->method('clone')
            ->willReturnCallback(
                static function (Select $query) use ($rdbSelectBuilder, &$capturedQuery): RDBSelectBuilder {
                    $capturedQuery = $query;

                    return $rdbSelectBuilder;
                }
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with($entityType)->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->with($entityType, AclTable::ACTION_READ)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with($entityType)->willReturn([]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (mixed $path) use ($entityType, $countDisabledMeta): mixed {
                if ($path === ['entityDefs', $entityType, 'collection', 'countDisabled']) {
                    return $countDisabledMeta;
                }

                return null;
            }
        );

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(null);

        /** @var Service<Entity> $service */
        $service = new Service($selectBuilderFactory, $entityType);
        $service->setAcl($acl);
        $service->setMetadata($metadata);
        $service->setEntityManager($entityManager);
        $service->setInjectableFactory($injectableFactory);
        $service->setConfig($config);
        $service->setUser($this->createMock(User::class));

        return $service;
    }

    /**
     * @param EntityCollection<Entity> $rawCollection
     * @param ?string[] $expectedSelect
     * @param string[] $log
     * @param-out ?SearchParams $capturedSearchParams
     * @param-out ?Select $capturedQuery
     * @return Service<Entity>
     */
    private function createServiceForFindLinked(
        EntityCollection $rawCollection,
        int $expectedOutputCount,
        ?array $expectedSelect,
        array &$log,
        ?SearchParams &$capturedSearchParams = null,
        ?Select &$capturedQuery = null,
    ): Service {
        $account = new BaseEntity('Account', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $account->set('id', 'acc-1');

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $collection, ?FieldLoaderParams $params) use (&$log, $expectedSelect): void {
                $this->assertNotNull($params);
                $this->assertSame($expectedSelect, $params->getSelect());

                $ids = [];

                foreach ($collection as $entity) {
                    $ids[] = $entity->getId();
                }

                $log[] = 'batch:' . implode(',', $ids);
            });

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder
            ->method('withSearchParams')
            ->willReturnCallback(
                static function (SearchParams $params) use ($selectBuilder, &$capturedSearchParams): SelectBuilder {
                    $capturedSearchParams = $params;

                    return $selectBuilder;
                }
            );
        $selectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder
            ->method('build')
            ->willReturnCallback(
                static function () use (&$capturedSearchParams): Select {
                    $raw = ['from' => 'Task'];

                    if ($capturedSearchParams?->getMaxSize() !== null) {
                        $raw['limit'] = $capturedSearchParams->getMaxSize();
                    }

                    return Select::fromRaw($raw);
                }
            );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->willReturnCallback(
            function (string $className) use ($applierProvider): object {
                if ($className === ApplierClassNameListProvider::class) {
                    return $applierProvider;
                }

                $this->fail("Unexpected injectableFactory->create($className)");
            }
        );
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            function (string $className) use ($listLoadProcessor, $selectBuilderFactory): object {
                if ($className === ListLoadProcessor::class) {
                    return $listLoadProcessor;
                }

                if ($className === SelectBuilderFactory::class) {
                    return $selectBuilderFactory;
                }

                $this->fail("Unexpected injectableFactory->createWithBinding($className)");
            }
        );

        $foreignRecordService = $this->createMock(Service::class);
        $foreignRecordService->method('prepareSearchParams')->willReturnArgument(0);
        $foreignRecordService
            ->expects($this->exactly($expectedOutputCount))
            ->method('prepareEntityForOutput')
            ->willReturnCallback(function (Entity $entity) use (&$log): void {
                $log[] = 'output:' . $entity->getId();
            });

        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $recordServiceContainer->method('get')->with('Task')->willReturn($foreignRecordService);

        $relationSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relationSelectBuilder
            ->method('find')
            ->willReturnCallback(
                static function () use ($rawCollection, &$log): EntityCollection {
                    $log[] = 'find';

                    return $rawCollection;
                }
            );
        $relationSelectBuilder->expects($this->never())->method('count');

        $relation = $this->createMock(RDBRelation::class);
        $relation
            ->method('clone')
            ->willReturnCallback(
                static function (Select $query) use ($relationSelectBuilder, &$capturedQuery): RDBRelationSelectBuilder {
                    $capturedQuery = $query;

                    return $relationSelectBuilder;
                }
            );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('getById')->with('acc-1')->willReturn($account);
        $repository->method('getRelation')->with($account, 'tasks')->willReturn($relation);

        $relationDefs = $this->createMock(RelationDefs::class);
        $relationDefs->method('getForeignEntityType')->willReturn('Task');

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasRelation')->with('tasks')->willReturn(true);
        $entityDefs->method('getRelation')->with('tasks')->willReturn($relationDefs);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Account')->willReturn($repository);
        $entityManager->method('getDefs')->willReturn($defs);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('getScopeForbiddenLinkList')->with('Account')->willReturn([]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (mixed $path): mixed {
            if ($path === 'recordDefs.Account.relationships.tasks.countDisabled') {
                return true;
            }

            if ($path === 'recordDefs.Account.relationships.tasks.selectAccessControlDisabled') {
                return false;
            }

            if ($path === 'recordDefs.Account.relationships.tasks.mandatoryAttributeList') {
                return [];
            }

            return null;
        });

        /** @var Service<Entity> $service */
        $service = new Service($selectBuilderFactory, 'Account');
        $service->setAcl($acl);
        $service->setMetadata($metadata);
        $service->setEntityManager($entityManager);
        $service->setInjectableFactory($injectableFactory);
        $service->setConfig($this->createMock(Config::class));
        $service->setUser($this->createMock(User::class));
        $service->setRecordServiceContainer($recordServiceContainer);

        return $service;
    }

    public function testReadAndListLoadProcessorCacheInvalidatesWhenUserOrAclChanges(): void
    {
        $userA = $this->createMock(User::class);
        $userB = $this->createMock(User::class);
        $aclA = $this->createMock(Acl::class);
        $aclB = $this->createMock(Acl::class);

        $readProcessorA = $this->createMock(\Espo\Core\FieldProcessing\ReadLoadProcessor::class);
        $readProcessorA->expects($this->exactly(2))->method('process');
        $readProcessorB = $this->createMock(\Espo\Core\FieldProcessing\ReadLoadProcessor::class);
        $readProcessorB->expects($this->once())->method('processCollection');
        $readProcessorC = $this->createMock(\Espo\Core\FieldProcessing\ReadLoadProcessor::class);
        $readProcessorC->expects($this->once())->method('process');

        $readCreateUsers = [];
        $readCreateAcls = [];
        $readCallIdx = 0;

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            function (string $className, \Espo\Core\Binding\BindingContainer $binding) use (
                &$readCreateUsers,
                &$readCreateAcls,
                &$readCallIdx,
                $readProcessorA,
                $readProcessorB,
                $readProcessorC,
            ): object {
                $this->assertSame(\Espo\Core\FieldProcessing\ReadLoadProcessor::class, $className);

                $readCreateUsers[] = $binding->getByInterface(User::class)->getValue();
                $readCreateAcls[] = $binding->getByInterface(Acl::class)->getValue();

                return match ($readCallIdx++) {
                    0 => $readProcessorA,
                    1 => $readProcessorB,
                    default => $readProcessorC,
                };
            }
        );

        /** @var Service<Entity> $service */
        $service = new Service($this->createMock(SelectBuilderFactory::class), 'Account');
        $service->setInjectableFactory($injectableFactory);
        $service->setUser($userA);
        $service->setAcl($aclA);

        $e1 = new BaseEntity('Account', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $e1->set('id', 'a1');

        // Same user+acl -> reused cache (only 1 creation for 2 calls).
        $service->loadAdditionalFields($e1);
        $service->loadAdditionalFields($e1);

        // Switch User -> MUST rebuild ReadLoadProcessor bound to $userB!
        $service->setUser($userB);
        $service->loadAdditionalFieldsForCollection([$e1]);

        // Switch Acl -> MUST rebuild ReadLoadProcessor bound to $aclB!
        $service->setAcl($aclB);
        $service->loadAdditionalFields($e1);

        $this->assertSame([$userA, $userB, $userB], $readCreateUsers);
        $this->assertSame([$aclA, $aclA, $aclB], $readCreateAcls);
    }
}
