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

namespace tests\unit\Espo\Tools\GlobalSearch;

use Espo\Core\Acl;
use Espo\Core\Record\Collection;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Text\FullTextSearch\DataComposer;
use Espo\Core\Select\Text\FullTextSearch\DataComposerFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\GlobalSearch\Service;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ServiceTest extends TestCase
{
    /**
     * @param string[] $entityTypeList
     * @param array<string, ?string> $statusFieldMap
     * @param array<int, array<string, mixed>> $unionRows
     * @param callable(EntityManager&MockObject, ServiceContainer&MockObject): void $configureHydration
     * @param array<string, array<string, mixed>> $entityDefsRawMap
     * @param ?callable(mixed): void $onExecuteUnion
     */
    private function createService(
        array $entityTypeList,
        array $statusFieldMap,
        array $unionRows,
        callable $configureHydration,
        array $entityDefsRawMap = [],
        ?callable $onExecuteUnion = null,
    ): Service {
        $dataComposer = $this->createMock(DataComposer::class);
        $dataComposer
            ->method('compose')
            ->willReturn(null);

        $fullTextSearchDataComposerFactory = $this->createMock(DataComposerFactory::class);
        $fullTextSearchDataComposerFactory
            ->method('create')
            ->willReturn($dataComposer);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory
            ->method('create')
            ->willReturnCallback(function (): SelectBuilder {
                $entityType = '';

                $builder = $this->createMock(SelectBuilder::class);

                $builder
                    ->method('from')
                    ->willReturnCallback(function (string $from) use (&$entityType, $builder): SelectBuilder {
                        $entityType = $from;

                        return $builder;
                    });

                $builder
                    ->method('withStrictAccessControl')
                    ->willReturn($builder);

                $builder
                    ->method('withTextFilter')
                    ->willReturn($builder);

                $builder
                    ->method('build')
                    ->willReturnCallback(static function () use (&$entityType): Select {
                        return Select::fromRaw(['from' => $entityType]);
                    });

                return $builder;
            });

        $defs = $this->createMock(Defs::class);
        $defs
            ->method('getEntity')
            ->willReturnCallback(static function (string $entityType) use ($entityDefsRawMap, $statusFieldMap): EntityDefs {
                if (isset($entityDefsRawMap[$entityType])) {
                    return EntityDefs::fromRaw($entityDefsRawMap[$entityType], $entityType);
                }

                $attributes = [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                ];

                $statusField = $statusFieldMap[$entityType] ?? null;

                if ($statusField) {
                    $attributes[$statusField] = ['type' => Entity::VARCHAR];
                }

                return EntityDefs::fromRaw([
                    'fields' => [
                        'name' => ['type' => 'varchar'],
                    ],
                    'attributes' => $attributes,
                ], $entityType);
            });

        $sth = $this->createMock(PDOStatement::class);
        $sth
            ->method('fetch')
            ->willReturnOnConsecutiveCalls(...[...$unionRows, false]);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(static function (mixed $query) use ($sth, $onExecuteUnion): PDOStatement {
                if ($onExecuteUnion !== null) {
                    $onExecuteUnion($query);
                }

                return $sth;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->method('getDefs')
            ->willReturn($defs);
        $entityManager
            ->method('getQueryBuilder')
            ->willReturn(new QueryBuilder());
        $entityManager
            ->method('getQueryExecutor')
            ->willReturn($queryExecutor);

        $metadata = $this->createMock(Metadata::class);
        $metadata
            ->method('get')
            ->willReturnCallback(static function (string|array $key) use ($entityTypeList, $statusFieldMap): mixed {
                if (!is_string($key)) {
                    return null;
                }

                foreach ($entityTypeList as $entityType) {
                    if ($key === "scopes.$entityType") {
                        return ['entity' => true];
                    }

                    if ($key === "scopes.$entityType.statusField") {
                        return $statusFieldMap[$entityType] ?? null;
                    }
                }

                return null;
            });

        $acl = $this->createMock(Acl::class);
        $acl
            ->method('checkScope')
            ->willReturn(true);

        $config = $this->createMock(Config::class);
        $config
            ->method('get')
            ->willReturnCallback(static fn (string $key): mixed => match ($key) {
                'globalSearchEntityList' => $entityTypeList,
                default => null,
            });

        $applicationConfig = $this->createMock(ApplicationConfig::class);
        $applicationConfig
            ->method('getRecordsPerPage')
            ->willReturn(20);

        $serviceContainer = $this->createMock(ServiceContainer::class);

        $configureHydration($entityManager, $serviceContainer);

        return new Service(
            $fullTextSearchDataComposerFactory,
            $selectBuilderFactory,
            $entityManager,
            $metadata,
            $acl,
            $config,
            $applicationConfig,
            $serviceContainer,
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createEntity(string $entityType, array $values): BaseEntity
    {
        $attributes = [
            'id' => ['type' => Entity::ID],
            'name' => ['type' => Entity::VARCHAR],
            'stage' => ['type' => Entity::VARCHAR],
            'prepared' => ['type' => Entity::BOOL],
        ];

        $entity = new BaseEntity($entityType, ['attributes' => $attributes]);
        $entity->setMultiple($values);
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @param string[] $expectedSelect
     * @param string[] $expectedIds
     * @param Entity[] $entities
     * @return RDBRepository<Entity>&MockObject
     */
    private function createBatchRepositoryMock(
        array $expectedSelect,
        array $expectedIds,
        array $entities,
    ): RDBRepository {
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);

        $selectBuilder
            ->expects($this->once())
            ->method('where')
            ->with($this->callback(function (mixed $whereClause) use ($expectedIds): bool {
                if (!is_array($whereClause) || !array_key_exists(Attribute::ID, $whereClause)) {
                    return false;
                }

                $this->assertSame($expectedIds, $whereClause[Attribute::ID]);

                return true;
            }))
            ->willReturn($selectBuilder);

        $selectBuilder
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection($entities));

        $selectBuilder
            ->expects($this->never())
            ->method('findOne');

        /** @var RDBRepository<Entity>&MockObject $repository */
        $repository = $this->createMock(RDBRepository::class);

        $repository
            ->expects($this->once())
            ->method('select')
            ->with($expectedSelect)
            ->willReturn($selectBuilder);

        return $repository;
    }

    public function testBatchedHydrationPreservesUnionOrderAndIssuesOneQueryPerEntityType(): void
    {
        $unionRows = [
            ['id' => 'acc-1', 'entityType' => 'Account'],
            ['id' => 'con-1', 'entityType' => 'Contact'],
            ['id' => 'acc-2', 'entityType' => 'Account'],
            ['id' => 'con-2', 'entityType' => 'Contact'],
            ['id' => 'acc-3', 'entityType' => 'Account'],
        ];

        // Return entities out of UNION order from each batched IN query to prove exact order reconstruction.
        $accountEntities = [
            $this->createEntity('Account', ['id' => 'acc-3', 'name' => 'Account 3']),
            $this->createEntity('Account', ['id' => 'acc-1', 'name' => 'Account 1']),
            $this->createEntity('Account', ['id' => 'acc-2', 'name' => 'Account 2']),
        ];

        $contactEntities = [
            $this->createEntity('Contact', ['id' => 'con-2', 'name' => 'Contact 2']),
            $this->createEntity('Contact', ['id' => 'con-1', 'name' => 'Contact 1']),
        ];

        $preparedIds = [];

        $service = $this->createService(
            entityTypeList: ['Account', 'Contact'],
            statusFieldMap: ['Account' => null, 'Contact' => null],
            unionRows: $unionRows,
            configureHydration: function (
                EntityManager&MockObject $entityManager,
                ServiceContainer&MockObject $serviceContainer,
            ) use ($accountEntities, $contactEntities, &$preparedIds): void {
                $accountRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['acc-1', 'acc-2', 'acc-3'],
                    $accountEntities,
                );

                $contactRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['con-1', 'con-2'],
                    $contactEntities,
                );

                $entityManager
                    ->expects($this->exactly(2))
                    ->method('getRDBRepository')
                    ->willReturnMap([
                        ['Account', $accountRepo],
                        ['Contact', $contactRepo],
                    ]);

                $accountRecordService = $this->createMock(RecordService::class);
                $accountRecordService
                    ->expects($this->exactly(3))
                    ->method('prepareEntityForOutput')
                    ->willReturnCallback(static function (Entity $entity) use (&$preparedIds): void {
                        $entity->set('prepared', true);
                        $preparedIds[] = $entity->getEntityType() . ':' . $entity->getId();
                    });

                $contactRecordService = $this->createMock(RecordService::class);
                $contactRecordService
                    ->expects($this->exactly(2))
                    ->method('prepareEntityForOutput')
                    ->willReturnCallback(static function (Entity $entity) use (&$preparedIds): void {
                        $entity->set('prepared', true);
                        $preparedIds[] = $entity->getEntityType() . ':' . $entity->getId();
                    });

                $serviceContainer
                    ->expects($this->exactly(2))
                    ->method('get')
                    ->willReturnMap([
                        ['Account', $accountRecordService],
                        ['Contact', $contactRecordService],
                    ]);
            },
        );

        $result = $service->find('test', 0, 10);

        $this->assertSame(Collection::TOTAL_HAS_NO_MORE, $result->getTotal());

        $items = [...$result->getCollection()];

        $this->assertCount(5, $items);
        $this->assertSame(
            ['Account:acc-1', 'Contact:con-1', 'Account:acc-2', 'Contact:con-2', 'Account:acc-3'],
            array_map(static fn (Entity $e): string => $e->getEntityType() . ':' . $e->getId(), $items),
        );

        foreach ($items as $item) {
            $this->assertTrue($item->get('prepared'));
        }

        $this->assertCount(5, $preparedIds);
    }

    public function testStatusFieldSelectionIncludedInBatchedQuery(): void
    {
        $unionRows = [
            ['id' => 'opp-1', 'entityType' => 'Opportunity'],
            ['id' => 'acc-1', 'entityType' => 'Account'],
            ['id' => 'opp-2', 'entityType' => 'Opportunity'],
        ];

        $opp1 = $this->createEntity('Opportunity', ['id' => 'opp-1', 'name' => 'Deal 1', 'stage' => 'Prospecting']);
        $opp2 = $this->createEntity('Opportunity', ['id' => 'opp-2', 'name' => 'Deal 2', 'stage' => 'Closed Won']);
        $acc1 = $this->createEntity('Account', ['id' => 'acc-1', 'name' => 'Acme']);

        $service = $this->createService(
            entityTypeList: ['Opportunity', 'Account'],
            statusFieldMap: ['Opportunity' => 'stage', 'Account' => null],
            unionRows: $unionRows,
            configureHydration: function (
                EntityManager&MockObject $entityManager,
                ServiceContainer&MockObject $serviceContainer,
            ) use ($opp1, $opp2, $acc1): void {
                $oppRepo = $this->createBatchRepositoryMock(
                    ['id', 'name', 'stage'],
                    ['opp-1', 'opp-2'],
                    [$opp2, $opp1],
                );

                $accRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['acc-1'],
                    [$acc1],
                );

                $entityManager
                    ->expects($this->exactly(2))
                    ->method('getRDBRepository')
                    ->willReturnMap([
                        ['Opportunity', $oppRepo],
                        ['Account', $accRepo],
                    ]);

                $oppService = $this->createMock(RecordService::class);
                $oppService->expects($this->exactly(2))->method('prepareEntityForOutput');

                $accService = $this->createMock(RecordService::class);
                $accService->expects($this->once())->method('prepareEntityForOutput');

                $serviceContainer
                    ->expects($this->exactly(2))
                    ->method('get')
                    ->willReturnMap([
                        ['Opportunity', $oppService],
                        ['Account', $accService],
                    ]);
            },
        );

        $result = $service->find('deal', 0, 10);
        $items = [...$result->getCollection()];

        $this->assertCount(3, $items);
        $this->assertSame('opp-1', $items[0]->getId());
        $this->assertSame('Prospecting', $items[0]->get('stage'));
        $this->assertSame('acc-1', $items[1]->getId());
        $this->assertSame('opp-2', $items[2]->getId());
        $this->assertSame('Closed Won', $items[2]->get('stage'));
    }

    public function testEmptyUnionResultIssuesZeroHydrationQueries(): void
    {
        $service = $this->createService(
            entityTypeList: ['Account', 'Contact'],
            statusFieldMap: ['Account' => null, 'Contact' => null],
            unionRows: [],
            configureHydration: function (
                EntityManager&MockObject $entityManager,
                ServiceContainer&MockObject $serviceContainer,
            ): void {
                $entityManager
                    ->expects($this->never())
                    ->method('getRDBRepository');

                $serviceContainer
                    ->expects($this->never())
                    ->method('get');
            },
        );

        $result = $service->find('nonexistent', 0, 10);

        $this->assertSame(Collection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $this->assertCount(0, $result->getCollection());
    }

    public function testConcurrentDeleteSkipsMissingEntities(): void
    {
        $unionRows = [
            ['id' => 'acc-deleted', 'entityType' => 'Account'],
            ['id' => 'con-deleted', 'entityType' => 'Contact'],
            ['id' => 'acc-live', 'entityType' => 'Account'],
        ];

        $liveAccount = $this->createEntity('Account', ['id' => 'acc-live', 'name' => 'Live Account']);

        $service = $this->createService(
            entityTypeList: ['Account', 'Contact'],
            statusFieldMap: ['Account' => null, 'Contact' => null],
            unionRows: $unionRows,
            configureHydration: function (
                EntityManager&MockObject $entityManager,
                ServiceContainer&MockObject $serviceContainer,
            ) use ($liveAccount): void {
                $accountRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['acc-deleted', 'acc-live'],
                    [$liveAccount],
                );

                $contactRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['con-deleted'],
                    [],
                );

                $entityManager
                    ->expects($this->exactly(2))
                    ->method('getRDBRepository')
                    ->willReturnMap([
                        ['Account', $accountRepo],
                        ['Contact', $contactRepo],
                    ]);

                $accountRecordService = $this->createMock(RecordService::class);
                $accountRecordService
                    ->expects($this->once())
                    ->method('prepareEntityForOutput')
                    ->with($liveAccount);

                $serviceContainer
                    ->expects($this->once())
                    ->method('get')
                    ->with('Account')
                    ->willReturn($accountRecordService);
            },
        );

        $result = $service->find('test', 0, 10);
        $items = [...$result->getCollection()];

        $this->assertCount(1, $items);
        $this->assertSame('acc-live', $items[0]->getId());
    }

    public function testDuplicateRowsAreDeduplicatedInQueryAndInstantiatedViaEntityManager(): void
    {
        $unionRows = [
            ['id' => 'acc-1', 'entityType' => 'Account'],
            ['id' => 'con-1', 'entityType' => 'Contact'],
            ['id' => 'acc-1', 'entityType' => 'Account'],
            ['id' => 'acc-1', 'entityType' => 'Account'],
        ];

        $acc1 = $this->createEntity('Account', ['id' => 'acc-1', 'name' => 'Acme']);
        $acc1->setAsPartiallyLoaded();
        $con1 = $this->createEntity('Contact', ['id' => 'con-1', 'name' => 'Jane']);
        $con1->setAsPartiallyLoaded();

        $freshCopy1 = $this->createEntity('Account', ['name' => 'DefaultName']);
        $freshCopy2 = $this->createEntity('Account', ['name' => 'DefaultName']);

        $service = $this->createService(
            entityTypeList: ['Account', 'Contact'],
            statusFieldMap: ['Account' => null, 'Contact' => null],
            unionRows: $unionRows,
            configureHydration: function (
                EntityManager&MockObject $entityManager,
                ServiceContainer&MockObject $serviceContainer,
            ) use ($acc1, $con1, $freshCopy1, $freshCopy2): void {
                // Account ID must be deduplicated in WHERE id IN (...).
                $accountRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['acc-1'],
                    [$acc1],
                );

                $contactRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['con-1'],
                    [$con1],
                );

                $entityManager
                    ->expects($this->exactly(2))
                    ->method('getRDBRepository')
                    ->willReturnMap([
                        ['Account', $accountRepo],
                        ['Contact', $contactRepo],
                    ]);

                // Duplicate rows MUST be instantiated via getNewEntity() instead of shallow clone.
                $entityManager
                    ->expects($this->exactly(2))
                    ->method('getNewEntity')
                    ->with('Account')
                    ->willReturnOnConsecutiveCalls($freshCopy1, $freshCopy2);

                $accountRecordService = $this->createMock(RecordService::class);
                $accountRecordService
                    ->expects($this->exactly(3))
                    ->method('prepareEntityForOutput')
                    ->willReturnCallback(static function (Entity $entity): void {
                        $entity->set('prepared', true);
                    });

                $contactRecordService = $this->createMock(RecordService::class);
                $contactRecordService
                    ->expects($this->once())
                    ->method('prepareEntityForOutput')
                    ->willReturnCallback(static function (Entity $entity): void {
                        $entity->set('prepared', true);
                    });

                $serviceContainer
                    ->expects($this->exactly(2))
                    ->method('get')
                    ->willReturnMap([
                        ['Account', $accountRecordService],
                        ['Contact', $contactRecordService],
                    ]);
            },
        );

        $result = $service->find('test', 0, 10);
        $items = [...$result->getCollection()];

        $this->assertCount(4, $items);
        $this->assertSame(
            ['Account:acc-1', 'Contact:con-1', 'Account:acc-1', 'Account:acc-1'],
            array_map(static fn (Entity $e): string => $e->getEntityType() . ':' . $e->getId(), $items),
        );

        // Fresh instances from EntityManager::getNewEntity(), never shallow-cloned.
        $this->assertSame($acc1, $items[0]);
        $this->assertSame($freshCopy1, $items[2]);
        $this->assertSame($freshCopy2, $items[3]);
        $this->assertNotSame($items[0], $items[2]);
        $this->assertNotSame($items[0], $items[3]);
        $this->assertNotSame($items[2], $items[3]);

        // Fresh duplicate entities preserve partially-loaded, fetched, and prepared state independently.
        $this->assertTrue($items[2]->isFetched());
        $this->assertFalse($items[2]->isNew());
        $this->assertTrue($items[2] instanceof BaseEntity && $items[2]->isPartiallyLoaded());
        $this->assertTrue($items[3]->isFetched());
        $this->assertTrue($items[3] instanceof BaseEntity && $items[3]->isPartiallyLoaded());

        $this->assertTrue($items[0]->get('prepared'));
        $this->assertTrue($items[2]->get('prepared'));
        $this->assertTrue($items[3]->get('prepared'));

        $items[2]->set('name', 'Mutated');
        $this->assertSame('Acme', $items[0]->get('name'));
        $this->assertSame('Acme', $items[3]->get('name'));
    }

    public function testInvalidEntityTypeThrowsRuntimeExceptionBeforeHydration(): void
    {
        $unionRows = [
            ['id' => 'acc-1', 'entityType' => 'Account'],
            ['id' => 'bad-1', 'entityType' => null],
        ];

        $service = $this->createService(
            entityTypeList: ['Account'],
            statusFieldMap: ['Account' => null],
            unionRows: $unionRows,
            configureHydration: function (
                EntityManager&MockObject $entityManager,
                ServiceContainer&MockObject $serviceContainer,
            ): void {
                $entityManager
                    ->expects($this->never())
                    ->method('getRDBRepository');

                $serviceContainer
                    ->expects($this->never())
                    ->method('get');
            },
        );

        $this->expectException(RuntimeException::class);

        $service->find('test', 0, 10);
    }

    public function testPaginationMaxSizePlusOneSetsTotalHasMore(): void
    {
        $unionRows = [
            ['id' => 'acc-1', 'entityType' => 'Account'],
            ['id' => 'con-1', 'entityType' => 'Contact'],
            ['id' => 'acc-2', 'entityType' => 'Account'],
        ];

        $acc1 = $this->createEntity('Account', ['id' => 'acc-1', 'name' => 'A1']);
        $acc2 = $this->createEntity('Account', ['id' => 'acc-2', 'name' => 'A2']);
        $con1 = $this->createEntity('Contact', ['id' => 'con-1', 'name' => 'C1']);

        $service = $this->createService(
            entityTypeList: ['Account', 'Contact'],
            statusFieldMap: ['Account' => null, 'Contact' => null],
            unionRows: $unionRows,
            configureHydration: function (
                EntityManager&MockObject $entityManager,
                ServiceContainer&MockObject $serviceContainer,
            ) use ($acc1, $acc2, $con1): void {
                $accountRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['acc-1', 'acc-2'],
                    [$acc2, $acc1],
                );

                $contactRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['con-1'],
                    [$con1],
                );

                $entityManager
                    ->expects($this->exactly(2))
                    ->method('getRDBRepository')
                    ->willReturnMap([
                        ['Account', $accountRepo],
                        ['Contact', $contactRepo],
                    ]);

                $accountService = $this->createMock(RecordService::class);
                $accountService->expects($this->exactly(2))->method('prepareEntityForOutput');

                $contactService = $this->createMock(RecordService::class);
                $contactService->expects($this->once())->method('prepareEntityForOutput');

                $serviceContainer
                    ->expects($this->exactly(2))
                    ->method('get')
                    ->willReturnMap([
                        ['Account', $accountService],
                        ['Contact', $contactService],
                    ]);
            },
        );

        $result = $service->find('test', 0, 2);
        $items = [...$result->getCollection()];

        $this->assertSame(Collection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertCount(2, $items);
        $this->assertSame('acc-1', $items[0]->getId());
        $this->assertSame('con-1', $items[1]->getId());
    }

    public function testNumericStringIdsArePreservedAsStrings(): void
    {
        $unionRows = [
            ['id' => '123', 'entityType' => 'Account'],
            ['id' => '007', 'entityType' => 'Account'],
        ];

        $acc123 = $this->createEntity('Account', ['id' => '123', 'name' => 'One Two Three']);
        $acc007 = $this->createEntity('Account', ['id' => '007', 'name' => 'Bond']);

        $service = $this->createService(
            entityTypeList: ['Account'],
            statusFieldMap: ['Account' => null],
            unionRows: $unionRows,
            configureHydration: function (
                EntityManager&MockObject $entityManager,
                ServiceContainer&MockObject $serviceContainer,
            ) use ($acc123, $acc007): void {
                $accountRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['123', '007'],
                    [$acc007, $acc123],
                );

                $entityManager
                    ->expects($this->once())
                    ->method('getRDBRepository')
                    ->with('Account')
                    ->willReturn($accountRepo);

                $accountService = $this->createMock(RecordService::class);
                $accountService->expects($this->exactly(2))->method('prepareEntityForOutput');

                $serviceContainer
                    ->expects($this->once())
                    ->method('get')
                    ->with('Account')
                    ->willReturn($accountService);
            },
        );

        $result = $service->find('test', 0, 10);
        $items = [...$result->getCollection()];

        $this->assertCount(2, $items);
        $this->assertSame('123', $items[0]->getId());
        $this->assertSame('007', $items[1]->getId());
    }

    public function testIntegerIdsFromPdoAreNormalizedToStringsIncludingZero(): void
    {
        $unionRows = [
            ['id' => 42, 'entityType' => 'Account'],
            ['id' => 0, 'entityType' => 'Account'],
            ['id' => '', 'entityType' => 'Account'],
            ['id' => null, 'entityType' => 'Account'],
        ];

        $acc42 = $this->createEntity('Account', ['id' => '42', 'name' => 'Forty Two']);
        $acc0 = $this->createEntity('Account', ['id' => '0', 'name' => 'Zero']);

        $service = $this->createService(
            entityTypeList: ['Account'],
            statusFieldMap: ['Account' => null],
            unionRows: $unionRows,
            configureHydration: function (
                EntityManager&MockObject $entityManager,
                ServiceContainer&MockObject $serviceContainer,
            ) use ($acc42, $acc0): void {
                $accountRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['42', '0'],
                    [$acc0, $acc42],
                );

                $entityManager
                    ->expects($this->once())
                    ->method('getRDBRepository')
                    ->with('Account')
                    ->willReturn($accountRepo);

                $accountService = $this->createMock(RecordService::class);
                $accountService->expects($this->exactly(2))->method('prepareEntityForOutput');

                $serviceContainer
                    ->expects($this->once())
                    ->method('get')
                    ->with('Account')
                    ->willReturn($accountService);
            },
        );

        $result = $service->find('test', 0, 10);
        $items = [...$result->getCollection()];

        $this->assertCount(2, $items);
        $this->assertSame('42', $items[0]->getId());
        $this->assertSame('0', $items[1]->getId());
    }

    public function testLargeIdListIsChunkedIntoMultipleQueriesPreservingExactUnionOrder(): void
    {
        $unionRows = [];
        $expectedAccountIds = [];
        $chunk1Entities = [];
        $chunk2Entities = [];

        for ($i = 1; $i <= 605; $i++) {
            $id = 'acc-' . $i;
            $expectedAccountIds[] = $id;
            $unionRows[] = ['id' => $id, 'entityType' => 'Account'];

            if ($i === 250) {
                $unionRows[] = ['id' => 'con-mid', 'entityType' => 'Contact'];
            }

            $entity = $this->createEntity('Account', ['id' => $id, 'name' => 'Account ' . $i]);

            if ($i <= 500) {
                $chunk1Entities[] = $entity;
            } else {
                $chunk2Entities[] = $entity;
            }
        }

        // Reverse entities within each chunk to verify UNION ordering is preserved across chunks.
        $chunk1Entities = array_reverse($chunk1Entities);
        $chunk2Entities = array_reverse($chunk2Entities);

        $conMid = $this->createEntity('Contact', ['id' => 'con-mid', 'name' => 'Contact Mid']);

        $capturedAccountChunks = [];

        $service = $this->createService(
            entityTypeList: ['Account', 'Contact'],
            statusFieldMap: ['Account' => null, 'Contact' => null],
            unionRows: $unionRows,
            configureHydration: function (
                EntityManager&MockObject $entityManager,
                ServiceContainer&MockObject $serviceContainer,
            ) use ($chunk1Entities, $chunk2Entities, $conMid, &$capturedAccountChunks): void {
                $chunkCallIndex = 0;

                $accountSelectBuilder = $this->createMock(RDBSelectBuilder::class);
                $accountSelectBuilder
                    ->expects($this->exactly(2))
                    ->method('where')
                    ->willReturnCallback(function (mixed $whereClause) use (&$capturedAccountChunks, $accountSelectBuilder) {
                        $this->assertIsArray($whereClause);
                        $this->assertArrayHasKey(Attribute::ID, $whereClause);
                        $capturedAccountChunks[] = $whereClause[Attribute::ID];

                        return $accountSelectBuilder;
                    });
                $accountSelectBuilder
                    ->expects($this->exactly(2))
                    ->method('find')
                    ->willReturnCallback(function () use (&$chunkCallIndex, $chunk1Entities, $chunk2Entities): EntityCollection {
                        $idx = $chunkCallIndex++;

                        return new EntityCollection($idx === 0 ? $chunk1Entities : $chunk2Entities);
                    });

                /** @var RDBRepository<Entity>&MockObject $accountRepo */
                $accountRepo = $this->createMock(RDBRepository::class);
                $accountRepo
                    ->expects($this->exactly(2))
                    ->method('select')
                    ->with(['id', 'name'])
                    ->willReturn($accountSelectBuilder);

                $contactRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['con-mid'],
                    [$conMid],
                );

                $entityManager
                    ->expects($this->exactly(2))
                    ->method('getRDBRepository')
                    ->willReturnMap([
                        ['Account', $accountRepo],
                        ['Contact', $contactRepo],
                    ]);

                $accountService = $this->createMock(RecordService::class);
                $accountService->expects($this->exactly(605))->method('prepareEntityForOutput');

                $contactService = $this->createMock(RecordService::class);
                $contactService->expects($this->once())->method('prepareEntityForOutput');

                $serviceContainer
                    ->expects($this->exactly(2))
                    ->method('get')
                    ->willReturnMap([
                        ['Account', $accountService],
                        ['Contact', $contactService],
                    ]);
            },
        );

        $result = $service->find('test', 0, 1000);
        $items = [...$result->getCollection()];

        $this->assertCount(2, $capturedAccountChunks);
        $this->assertSame(array_slice($expectedAccountIds, 0, 500), $capturedAccountChunks[0]);
        $this->assertSame(array_slice($expectedAccountIds, 500), $capturedAccountChunks[1]);

        $this->assertCount(606, $items);
        $this->assertSame('Account:acc-1', $items[0]->getEntityType() . ':' . $items[0]->getId());
        $this->assertSame('Account:acc-250', $items[249]->getEntityType() . ':' . $items[249]->getId());
        $this->assertSame('Contact:con-mid', $items[250]->getEntityType() . ':' . $items[250]->getId());
        $this->assertSame('Account:acc-501', $items[501]->getEntityType() . ':' . $items[501]->getId());
        $this->assertSame('Account:acc-605', $items[605]->getEntityType() . ':' . $items[605]->getId());
    }

    public function testEntityWithoutNameAttributeAndInvalidOrDuplicateStatusFieldSelectsOnlyValidAttributes(): void
    {
        $noNameEntity = new BaseEntity('CustomLog', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $noNameEntity->setMultiple(['id' => 'log-1', 'status' => 'Active']);
        $noNameEntity->setAsFetched();

        $dupStatusEntity = new BaseEntity('CustomTicket', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $dupStatusEntity->setMultiple(['id' => 'tkt-1', 'name' => 'Ticket 1']);
        $dupStatusEntity->setAsFetched();

        $capturedUnionQuery = null;

        $service = $this->createService(
            entityTypeList: ['CustomLog', 'CustomTicket'],
            statusFieldMap: [
                'CustomLog' => 'status',
                'CustomTicket' => 'nonExistentStatus',
            ],
            unionRows: [
                ['id' => 'log-1', 'entityType' => 'CustomLog'],
                ['id' => 'tkt-1', 'entityType' => 'CustomTicket'],
            ],
            configureHydration: function (
                EntityManager&MockObject $entityManager,
                ServiceContainer&MockObject $serviceContainer,
            ) use ($noNameEntity, $dupStatusEntity): void {
                // CustomLog has NO `name` attribute -> must select ['id', 'status'], NOT ['id', 'name', 'status']!
                $logRepo = $this->createBatchRepositoryMock(
                    ['id', 'status'],
                    ['log-1'],
                    [$noNameEntity],
                );

                // CustomTicket has `name` but statusField `nonExistentStatus` does not exist -> must select ['id', 'name']!
                $ticketRepo = $this->createBatchRepositoryMock(
                    ['id', 'name'],
                    ['tkt-1'],
                    [$dupStatusEntity],
                );

                $entityManager
                    ->expects($this->exactly(2))
                    ->method('getRDBRepository')
                    ->willReturnMap([
                        ['CustomLog', $logRepo],
                        ['CustomTicket', $ticketRepo],
                    ]);

                $logService = $this->createMock(RecordService::class);
                $logService->expects($this->once())->method('prepareEntityForOutput');

                $ticketService = $this->createMock(RecordService::class);
                $ticketService->expects($this->once())->method('prepareEntityForOutput');

                $serviceContainer
                    ->expects($this->exactly(2))
                    ->method('get')
                    ->willReturnMap([
                        ['CustomLog', $logService],
                        ['CustomTicket', $ticketService],
                    ]);
            },
            entityDefsRawMap: [
                'CustomLog' => [
                    'fields' => [
                        'status' => ['type' => 'enum'],
                    ],
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'status' => ['type' => Entity::VARCHAR],
                    ],
                ],
                'CustomTicket' => [
                    'fields' => [
                        'name' => ['type' => 'varchar'],
                    ],
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'name' => ['type' => Entity::VARCHAR],
                    ],
                ],
            ],
            onExecuteUnion: function (mixed $query) use (&$capturedUnionQuery): void {
                $capturedUnionQuery = $query;
            },
        );

        $result = $service->find('test', 0, 10);
        $items = [...$result->getCollection()];

        $this->assertCount(2, $items);
        $this->assertSame('log-1', $items[0]->getId());
        $this->assertSame('tkt-1', $items[1]->getId());

        // Verify UNION subqueries: CustomLog aliases [id, name], CustomTicket keeps plain 'name',
        // dead `status` column is omitted from UNION branches, while firstName/lastName parity is retained
        // for SELECT DISTINCT ... ORDER BY first_name, last_name compatibility on PG 17 & ONLY_FULL_GROUP_BY MariaDB!
        $this->assertInstanceOf(\Espo\ORM\Query\Union::class, $capturedUnionQuery);
        $subQueries = $capturedUnionQuery->getRaw()['queries'] ?? [];
        $this->assertCount(2, $subQueries);
        $logRawSelect = $subQueries[0]->getRaw()['select'] ?? [];
        $ticketRawSelect = $subQueries[1]->getRaw()['select'] ?? [];
        $this->assertContains(['id', 'name'], $logRawSelect);
        $this->assertContains('name', $ticketRawSelect);
        $this->assertContains(['VALUE:', 'firstName'], $logRawSelect);
        $this->assertContains(['VALUE:', 'lastName'], $logRawSelect);
        $this->assertContains(['status', 'status'], $logRawSelect);
        $this->assertNotContains(['nonExistentStatus', 'status'], $ticketRawSelect);
        $this->assertContains(['VALUE:', 'status'], $ticketRawSelect);
        $this->assertSame(count($logRawSelect), count($ticketRawSelect));
    }

    public function testDistinctPersonNameUnionRetainsOrderByColumnsForPg17AndOnlyFullGroupBy(): void
    {
        $capturedUnionQuery = null;

        $service = $this->createService(
            entityTypeList: ['Account', 'Contact'],
            statusFieldMap: ['Account' => null, 'Contact' => null],
            unionRows: [],
            configureHydration: static function (): void {},
            entityDefsRawMap: [
                'Account' => [
                    'fields' => [
                        'name' => ['type' => 'varchar'],
                    ],
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'name' => ['type' => Entity::VARCHAR],
                    ],
                ],
                'Contact' => [
                    'fields' => [
                        'name' => ['type' => 'personName'],
                    ],
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'firstName' => ['type' => Entity::VARCHAR],
                        'lastName' => ['type' => Entity::VARCHAR],
                        'name' => [
                            'type' => Entity::VARCHAR,
                            'fieldType' => 'personName',
                            'notStorable' => true,
                        ],
                    ],
                ],
            ],
            onExecuteUnion: function (mixed $query) use (&$capturedUnionQuery): void {
                $capturedUnionQuery = $query;
            },
        );

        $service->find('john', 0, 10);

        $this->assertInstanceOf(\Espo\ORM\Query\Union::class, $capturedUnionQuery);
        $subQueries = $capturedUnionQuery->getRaw()['queries'] ?? [];
        $this->assertCount(2, $subQueries);

        $accountSelect = $subQueries[0]->getRaw()['select'] ?? [];
        $contactSelect = $subQueries[1]->getRaw()['select'] ?? [];

        // Equal column counts across UNION ALL branches (7 columns each, no dead status column).
        $this->assertSame(count($accountSelect), count($contactSelect));
        $this->assertContains(['VALUE:', 'firstName'], $accountSelect);
        $this->assertContains(['VALUE:', 'lastName'], $accountSelect);
        $this->assertContains('firstName', $contactSelect);
        $this->assertContains('lastName', $contactSelect);

        // Compile DISTINCT Contact branch on BOTH MysqlQueryComposer and PostgresqlQueryComposer
        // verifying ORDER BY columns (first_name, last_name) appear in SELECT DISTINCT!
        $ormMeta = new \Espo\ORM\Metadata(new class implements \Espo\ORM\MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Contact' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'deleted' => ['type' => Entity::BOOL],
                            'firstName' => ['type' => Entity::VARCHAR],
                            'lastName' => ['type' => Entity::VARCHAR],
                            'name' => [
                                'type' => Entity::VARCHAR,
                                'fieldType' => 'personName',
                                'notStorable' => true,
                                'select' => [
                                    'select' => "TRIM:(CONCAT:(IFNULL:(firstName, ''), ' ', IFNULL:(lastName, '')))",
                                ],
                                'order' => [
                                    'order' => [
                                        ['firstName', '{direction}'],
                                        ['lastName', '{direction}'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ];
            }
        });

        $pdo = new class extends \PDO {
            public function __construct() {}
            public function quote(string $string, int $type = \PDO::PARAM_STR): string|false
            {
                return "'" . str_replace("'", "''", $string) . "'";
            }
        };
        $ef = new class ($ormMeta) implements \Espo\ORM\EntityFactory {
            public function __construct(private \Espo\ORM\Metadata $m) {}
            public function create(string $entityType): Entity
            {
                return new BaseEntity($entityType, $this->m->get($entityType));
            }
            public function setEntityManager(EntityManager $entityManager): void {}
            public function setValueAccessorFactory(\Espo\ORM\Value\ValueAccessorFactory $valueAccessorFactory): void {}
        };

        $distinctContact = \Espo\ORM\Query\SelectBuilder::create()
            ->clone($subQueries[1])
            ->distinct()
            ->build();

        $mysqlSql = (new \Espo\ORM\QueryComposer\MysqlQueryComposer($pdo, $ef, $ormMeta))->composeSelect($distinctContact);
        $pgSql = (new \Espo\ORM\QueryComposer\PostgresqlQueryComposer($pdo, $ef, $ormMeta))->composeSelect($distinctContact);

        $this->assertStringContainsString('SELECT DISTINCT', $mysqlSql);
        $this->assertStringContainsString('contact.first_name AS `firstName`', $mysqlSql);
        $this->assertStringContainsString('contact.last_name AS `lastName`', $mysqlSql);
        $this->assertStringContainsString('ORDER BY contact.first_name ASC, contact.last_name ASC', $mysqlSql);

        $this->assertStringContainsString('SELECT DISTINCT', $pgSql);
        $this->assertStringContainsString('"contact"."first_name" AS "firstName"', $pgSql);
        $this->assertStringContainsString('"contact"."last_name" AS "lastName"', $pgSql);
        $this->assertStringContainsString('ORDER BY "contact"."first_name" ASC, "contact"."last_name" ASC', $pgSql);
    }
}
