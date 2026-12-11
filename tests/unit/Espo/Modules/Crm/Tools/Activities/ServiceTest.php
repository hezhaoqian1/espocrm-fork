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

namespace tests\unit\Espo\Modules\Crm\Tools\Activities;

use Espo\Core\Acl;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as FieldLoaderParams;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\Helpers\RelationQueryHelper;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\ServiceFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\Modules\Crm\Tools\Activities\FetchParams;
use Espo\Modules\Crm\Tools\Activities\Service;
use Espo\ORM\BaseEntity;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\SthCollection;
use Espo\Repositories\Email as EmailRepository;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class ServiceTest extends TestCase
{
    public function testFindActivitiesEntityTypeUsesProcessCollectionBeforePrepareEntityForOutput(): void
    {
        $account = new BaseEntity('Account', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $account->set('id', 'acc-1');

        $meetingSeed = new BaseEntity('Meeting', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'dateStartDate' => ['type' => Entity::DATE],
                'dateEndDate' => ['type' => Entity::DATE],
            ],
        ]);

        $m1 = new BaseEntity('Meeting', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $m1->set('id', 'm1');
        $m2 = new BaseEntity('Meeting', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $m2->set('id', 'm2');

        $entityCollection = new EntityCollection([$m1, $m2], 'Meeting');
        $sthCollection = $this->createMock(SthCollection::class);

        $searchParams = SearchParams::fromRaw([
            'select' => ['id', 'name', 'parentId', 'parentType', 'parentName'],
            'maxSize' => 20,
            'offset' => 0,
        ]);

        $log = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(
                function (iterable $collection, ?FieldLoaderParams $params) use ($entityCollection, &$log): void {
                    $this->assertSame($entityCollection, $collection);
                    $this->assertNotNull($params);
                    $this->assertSame(
                        ['id', 'name', 'parentId', 'parentType', 'parentName'],
                        $params->getSelect()
                    );

                    $ids = [];

                    foreach ($collection as $e) {
                        $ids[] = $e->getId();
                    }

                    $log[] = 'batch:' . implode(',', $ids);
                }
            );

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('prepareSearchParams')->willReturn($searchParams);
        $recordService
            ->expects($this->exactly(2))
            ->method('prepareEntityForOutput')
            ->willReturnCallback(function (Entity $entity) use (&$log): void {
                $log[] = 'prepare:' . $entity->getId();
            });

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Meeting')->willReturn($recordService);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('clone')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('withSearchParams')->willReturnSelf();
        $coreSelectBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $coreSelectBuilder->method('withWherePermissionCheck')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturnCallback(
            fn (): OrmSelectBuilder => OrmSelectBuilder::create()->from('Meeting')
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(function (mixed $path): mixed {
            if ($path === ['scopes', 'Meeting', 'activity']) {
                return true;
            }

            if ($path === ['scopes', 'Meeting', 'activityStatusList']) {
                return ['Planned'];
            }

            return null;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with('Meeting')->willReturn(true);
        $acl->method('check')->with($account, Acl\Table::ACTION_READ)->willReturn(true);

        $serviceFactory = $this->createMock(ServiceFactory::class);
        $serviceFactory->method('checkExists')->willReturn(false);

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('findBySql')->with('SELECT 1')->willReturn($sthCollection);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory
            ->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn($entityCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $pdoStatement = $this->createMock(PDOStatement::class);
        $pdoStatement->method('fetch')->willReturn(['count' => 2]);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($pdoStatement);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $entityManager->method('getNewEntity')->with('Meeting')->willReturn($meetingSeed);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepository')->with('Meeting')->willReturn($repository);
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $service = new Service(
            listLoadProcessor: $listLoadProcessor,
            recordServiceContainer: $recordServiceContainer,
            selectBuilderFactory: $selectBuilderFactory,
            config: $this->createMock(Config::class),
            metadata: $metadata,
            acl: $acl,
            serviceFactory: $serviceFactory,
            entityManager: $entityManager,
            user: $this->createMock(User::class),
            relationQueryHelper: $this->createMock(RelationQueryHelper::class),
        );

        $result = $service->findActivitiesEntityType('Account', 'acc-1', 'Meeting', false, $searchParams);

        $this->assertSame(2, $result->getTotal());
        $this->assertSame($entityCollection, $result->getCollection());
        $this->assertSame(
            [
                'batch:m1,m2',
                'prepare:m1',
                'prepare:m2',
            ],
            $log
        );
    }

    public function testFindActivitiesEntityTypeForwardsPreparedSelectWithMandatoryAttributes(): void
    {
        $rawSearchParams = SearchParams::fromRaw([
            'select' => ['id', 'name'],
            'maxSize' => 20,
            'offset' => 0,
        ]);

        // Simulates Record\Service::prepareSearchParams() appending mandatoryAttributeList.
        $preparedSearchParams = $rawSearchParams->withSelect([
            'id',
            'name',
            'parentId',
            'parentType',
            'parentName',
        ]);

        $capturedSelect = $this->runFindActivitiesEntityTypeAndCaptureLoaderSelect(
            $rawSearchParams,
            $preparedSearchParams
        );

        $this->assertSame(
            ['id', 'name', 'parentId', 'parentType', 'parentName'],
            $capturedSelect
        );
    }

    public function testFindActivitiesEntityTypeForwardsPreparedSelectWithForceSelectAllAttributes(): void
    {
        $rawSearchParams = SearchParams::fromRaw([
            'select' => ['id', 'name'],
            'maxSize' => 20,
            'offset' => 0,
        ]);

        // Simulates Record\Service::prepareSearchParams() when forceSelectAllAttributes is enabled (null -> ['*']).
        $preparedSearchParams = $rawSearchParams->withSelect(['*']);

        $capturedSelect = $this->runFindActivitiesEntityTypeAndCaptureLoaderSelect(
            $rawSearchParams,
            $preparedSearchParams
        );

        $this->assertSame(['*'], $capturedSelect);
    }

    public function testFindActivitiesEntityTypeLeavesLoaderSelectNullWhenPreparedSelectIsEmptyOrNull(): void
    {
        $rawSearchParams = SearchParams::fromRaw([
            'select' => ['id', 'name'],
            'maxSize' => 20,
            'offset' => 0,
        ]);

        $capturedNullSelect = $this->runFindActivitiesEntityTypeAndCaptureLoaderSelect(
            $rawSearchParams,
            $rawSearchParams->withSelect(null)
        );
        $this->assertNull($capturedNullSelect);

        $capturedEmptySelect = $this->runFindActivitiesEntityTypeAndCaptureLoaderSelect(
            $rawSearchParams,
            $rawSearchParams->withSelect([])
        );
        $this->assertNull($capturedEmptySelect);
    }

    /**
     * @return ?string[]
     */
    private function runFindActivitiesEntityTypeAndCaptureLoaderSelect(
        SearchParams $rawSearchParams,
        SearchParams $preparedSearchParams,
    ): ?array {
        $account = new BaseEntity('Account', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $account->set('id', 'acc-1');

        $meetingSeed = new BaseEntity('Meeting', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'dateStartDate' => ['type' => Entity::DATE],
                'dateEndDate' => ['type' => Entity::DATE],
            ],
        ]);

        $m1 = new BaseEntity('Meeting', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $m1->set('id', 'm1');

        $entityCollection = new EntityCollection([$m1], 'Meeting');
        $sthCollection = $this->createMock(SthCollection::class);

        $capturedParams = null;

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(
                function (iterable $collection, ?FieldLoaderParams $params) use (&$capturedParams): void {
                    $capturedParams = $params;
                }
            );

        $recordService = $this->createMock(RecordService::class);
        $recordService
            ->expects($this->once())
            ->method('prepareSearchParams')
            ->with($rawSearchParams)
            ->willReturn($preparedSearchParams);
        $recordService->expects($this->once())->method('prepareEntityForOutput');

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with('Meeting')->willReturn($recordService);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('clone')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('withSearchParams')->willReturnSelf();
        $coreSelectBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $coreSelectBuilder->method('withWherePermissionCheck')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturnCallback(
            fn (): OrmSelectBuilder => OrmSelectBuilder::create()->from('Meeting')
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (mixed $path): mixed {
            if ($path === ['scopes', 'Meeting', 'activity']) {
                return true;
            }

            if ($path === ['scopes', 'Meeting', 'activityStatusList']) {
                return ['Planned'];
            }

            return null;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with('Meeting')->willReturn(true);
        $acl->method('check')->with($account, Acl\Table::ACTION_READ)->willReturn(true);

        $serviceFactory = $this->createMock(ServiceFactory::class);
        $serviceFactory->method('checkExists')->willReturn(false);

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('findBySql')->with('SELECT 1')->willReturn($sthCollection);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')->with($sthCollection)->willReturn($entityCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $pdoStatement = $this->createMock(PDOStatement::class);
        $pdoStatement->method('fetch')->willReturn(['count' => 1]);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($pdoStatement);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $entityManager->method('getNewEntity')->with('Meeting')->willReturn($meetingSeed);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepository')->with('Meeting')->willReturn($repository);
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $service = new Service(
            listLoadProcessor: $listLoadProcessor,
            recordServiceContainer: $recordServiceContainer,
            selectBuilderFactory: $selectBuilderFactory,
            config: $this->createMock(Config::class),
            metadata: $metadata,
            acl: $acl,
            serviceFactory: $serviceFactory,
            entityManager: $entityManager,
            user: $this->createMock(User::class),
            relationQueryHelper: $this->createMock(RelationQueryHelper::class),
        );

        $service->findActivitiesEntityType('Account', 'acc-1', 'Meeting', false, $rawSearchParams);

        $this->assertInstanceOf(FieldLoaderParams::class, $capturedParams);

        return $capturedParams->getSelect();
    }

    private function createEmailEntity(): Email
    {
        return new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'dateSent' => ['type' => Entity::DATETIME],
                'status' => ['type' => Entity::VARCHAR],
                'createdAt' => ['type' => Entity::DATETIME],
            ],
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param Query[] $executedQueries
     * @param-out Query[] $executedQueries
     * @param string[] $preparedEmailIds
     * @param-out string[] $preparedEmailIds
     * @param int $hydratedCount
     * @param-out int $hydratedCount
     */
    private function createUserHistoryService(
        array $rows,
        array &$executedQueries = [],
        array &$preparedEmailIds = [],
        int &$hydratedCount = 0,
    ): Service {
        $entityManager = $this->createMock(EntityManager::class);

        $user = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'contactId' => ['type' => Entity::ID],
                ],
            ],
            $entityManager,
            $this->createMock(OrmHelper::class),
        );
        $user->set('id', 'user-1');
        $user->set('type', User::TYPE_REGULAR);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturnCallback(
            static fn (): OrmSelectBuilder => OrmSelectBuilder::create()->from(Email::ENTITY_TYPE)
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);

        $config = $this->createMock(Config::class);
        $config->method('get')->with('historyEntityList')->willReturn([Email::ENTITY_TYPE]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (mixed $path): mixed {
            if ($path === 'scopes.Email.activity') {
                return true;
            }

            if ($path === ['scopes', Email::ENTITY_TYPE, 'historyStatusList']) {
                return [Email::STATUS_ARCHIVED, Email::STATUS_SENT];
            }

            return null;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($user, Acl\Permission::USER_CALENDAR)->willReturn(true);
        $acl->method('checkScope')->with(Email::ENTITY_TYPE)->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $serviceFactory = $this->createMock(ServiceFactory::class);
        $serviceFactory->method('checkExists')->willReturn(false);

        $pdoStatement = $this->createMock(PDOStatement::class);
        $pdoStatement->method('fetchAll')->willReturn($rows);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor
            ->method('execute')
            ->willReturnCallback(static function (Query $query) use ($pdoStatement, &$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $pdoStatement;
            });

        $emailRepository = $this->createMock(EmailRepository::class);
        $emailRepository
            ->method('loadFromField')
            ->willReturnCallback(static function (Email $email) use (&$preparedEmailIds): void {
                $preparedEmailIds[] = 'from:' . $email->getId();
            });
        $emailRepository
            ->method('loadNameHash')
            ->willReturnCallback(static function (Email $email) use (&$preparedEmailIds): void {
                $preparedEmailIds[] = 'nameHash:' . $email->getId();
            });

        $entityManager->method('getEntityById')->with(User::ENTITY_TYPE, 'user-1')->willReturn($user);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($emailRepository);
        $entityManager
            ->method('getNewEntity')
            ->with(Email::ENTITY_TYPE)
            ->willReturnCallback(function () use (&$hydratedCount): Email {
                $hydratedCount++;

                return $this->createEmailEntity();
            });

        return new Service(
            listLoadProcessor: $this->createMock(ListLoadProcessor::class),
            recordServiceContainer: $this->createMock(RecordServiceContainer::class),
            selectBuilderFactory: $selectBuilderFactory,
            config: $config,
            metadata: $metadata,
            acl: $acl,
            serviceFactory: $serviceFactory,
            entityManager: $entityManager,
            user: $user,
            relationQueryHelper: $this->createMock(RelationQueryHelper::class),
        );
    }

    public function testGetHistoryForUserSlicesOverflowRowBeforeHydrationAndPrepareEntity(): void
    {
        $executedQueries = [];
        $preparedEmailIds = [];
        $hydratedCount = 0;

        $service = $this->createUserHistoryService(
            rows: [
                ['_scope' => Email::ENTITY_TYPE, 'id' => 'e1', 'name' => 'Mail 1', 'dateStart' => '2026-01-03 10:00:00'],
                ['_scope' => Email::ENTITY_TYPE, 'id' => 'e2', 'name' => 'Mail 2', 'dateStart' => '2026-01-02 10:00:00'],
                ['_scope' => Email::ENTITY_TYPE, 'id' => 'e-overflow', 'name' => 'Mail 3', 'dateStart' => '2026-01-01 10:00:00'],
            ],
            executedQueries: $executedQueries,
            preparedEmailIds: $preparedEmailIds,
            hydratedCount: $hydratedCount,
        );

        $result = $service->getHistory(User::ENTITY_TYPE, 'user-1', new FetchParams(2, 0, null));

        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $items = iterator_to_array($result->getCollection());
        $this->assertCount(2, $items);
        $this->assertSame(['e1', 'e2'], array_map(static fn (Entity $e): string => $e->getId(), $items));
        $this->assertSame('2026-01-03 10:00:00', $items[0]->get('dateSent'));
        $this->assertSame('2026-01-02 10:00:00', $items[1]->get('dateSent'));

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Union::class, $executedQueries[0]);
        $unionRaw = $executedQueries[0]->getRaw();
        $this->assertSame(0, $unionRaw['offset']);
        $this->assertSame(3, $unionRaw['limit']);
        /** @var Select[] $subQueries */
        $subQueries = $unionRaw['queries'];
        $this->assertCount(1, $subQueries);
        $this->assertSame(0, $subQueries[0]->getOffset());
        $this->assertSame(3, $subQueries[0]->getLimit());

        $this->assertSame(
            2,
            $hydratedCount,
            'Overflow row must be sliced before entity hydration.'
        );
        $this->assertSame(
            ['from:e1', 'nameHash:e1', 'from:e2', 'nameHash:e2'],
            $preparedEmailIds,
            'Overflow row must never invoke EmailRepository::loadFromField() or loadNameHash().'
        );
    }

    public function testGetHistoryForUserWithNoOverflowReturnsTotalHasNoMore(): void
    {
        $executedQueries = [];
        $preparedEmailIds = [];
        $hydratedCount = 0;

        $service = $this->createUserHistoryService(
            rows: [
                ['_scope' => Email::ENTITY_TYPE, 'id' => 'e1', 'name' => 'Mail 1', 'dateStart' => '2026-01-03 10:00:00'],
                ['_scope' => Email::ENTITY_TYPE, 'id' => 'e2', 'name' => 'Mail 2', 'dateStart' => '2026-01-02 10:00:00'],
            ],
            executedQueries: $executedQueries,
            preparedEmailIds: $preparedEmailIds,
            hydratedCount: $hydratedCount,
        );

        $result = $service->getHistory(User::ENTITY_TYPE, 'user-1', new FetchParams(2, 0, null));

        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $items = iterator_to_array($result->getCollection());
        $this->assertCount(2, $items);
        $this->assertSame(2, $hydratedCount);
        $this->assertSame(['from:e1', 'nameHash:e1', 'from:e2', 'nameHash:e2'], $preparedEmailIds);
    }

    public function testGetHistoryForUserWithZeroMaxSizeProbesSingleRowWithoutHydrationOrPrepareEntity(): void
    {
        $executedQueries = [];
        $preparedEmailIds = [];
        $hydratedCount = 0;

        $serviceWithRow = $this->createUserHistoryService(
            rows: [
                ['_scope' => Email::ENTITY_TYPE, 'id' => 'e-probe', 'name' => 'Probe Mail', 'dateStart' => '2026-01-03 10:00:00'],
            ],
            executedQueries: $executedQueries,
            preparedEmailIds: $preparedEmailIds,
            hydratedCount: $hydratedCount,
        );

        $resultWithRow = $serviceWithRow->getHistory(User::ENTITY_TYPE, 'user-1', new FetchParams(0, 5, null));

        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $resultWithRow->getTotal());
        $this->assertSame([], iterator_to_array($resultWithRow->getCollection()));
        $this->assertSame(0, $hydratedCount);
        $this->assertSame([], $preparedEmailIds);

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Union::class, $executedQueries[0]);
        $unionRaw = $executedQueries[0]->getRaw();
        $this->assertSame(5, $unionRaw['offset'] ?? null);
        $this->assertSame(1, $unionRaw['limit'] ?? null);
        /** @var Select[] $subQueries */
        $subQueries = $unionRaw['queries'];
        $this->assertCount(1, $subQueries);
        $this->assertSame(0, $subQueries[0]->getOffset());
        $this->assertSame(6, $subQueries[0]->getLimit());

        $executedQueriesEmpty = [];
        $preparedEmailIdsEmpty = [];
        $hydratedCountEmpty = 0;

        $serviceEmpty = $this->createUserHistoryService(
            rows: [],
            executedQueries: $executedQueriesEmpty,
            preparedEmailIds: $preparedEmailIdsEmpty,
            hydratedCount: $hydratedCountEmpty,
        );

        $resultEmpty = $serviceEmpty->getHistory(User::ENTITY_TYPE, 'user-1', new FetchParams(0, 0, null));

        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $resultEmpty->getTotal());
        $this->assertSame([], iterator_to_array($resultEmpty->getCollection()));
        $this->assertSame(0, $hydratedCountEmpty);
        $this->assertSame([], $preparedEmailIdsEmpty);
        $this->assertCount(1, $executedQueriesEmpty);
        $this->assertInstanceOf(Union::class, $executedQueriesEmpty[0]);
        $this->assertSame(1, $executedQueriesEmpty[0]->getRaw()['limit'] ?? null);
    }

    public function testGetHistoryForNonUserScopeWithZeroMaxSizeSkipsUnionDataQueryAndReturnsCount(): void
    {
        $account = new BaseEntity('Account', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $account->set('id', 'acc-1');

        $meetingSeed = new BaseEntity('Meeting', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'dateStartDate' => ['type' => Entity::DATE],
                'dateEndDate' => ['type' => Entity::DATE],
            ],
        ]);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturnCallback(
            static fn (): OrmSelectBuilder => OrmSelectBuilder::create()->from('Meeting')
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);

        $config = $this->createMock(Config::class);
        $config->method('get')->with('historyEntityList')->willReturn(['Meeting']);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (mixed $path): mixed {
            if ($path === 'scopes.Meeting.activity') {
                return true;
            }

            if ($path === ['scopes', 'Meeting', 'historyStatusList']) {
                return ['Held', 'Not Held'];
            }

            return null;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->with($account, Acl\Table::ACTION_READ)->willReturn(true);
        $acl->method('checkScope')->with('Meeting')->willReturn(true);

        $serviceFactory = $this->createMock(ServiceFactory::class);
        $serviceFactory->method('checkExists')->willReturn(false);

        $countStatement = $this->createMock(PDOStatement::class);
        $countStatement->expects($this->once())->method('fetch')->willReturn(['count' => 42]);
        $countStatement->expects($this->never())->method('fetchAll');

        $executedQueries = [];

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(static function (Query $query) use ($countStatement, &$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $countStatement;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $entityManager->method('getNewEntity')->with('Meeting')->willReturn($meetingSeed);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $service = new Service(
            listLoadProcessor: $this->createMock(ListLoadProcessor::class),
            recordServiceContainer: $this->createMock(RecordServiceContainer::class),
            selectBuilderFactory: $selectBuilderFactory,
            config: $config,
            metadata: $metadata,
            acl: $acl,
            serviceFactory: $serviceFactory,
            entityManager: $entityManager,
            user: $this->createMock(User::class),
            relationQueryHelper: $this->createMock(RelationQueryHelper::class),
        );

        $result = $service->getHistory('Account', 'acc-1', new FetchParams(0, 0, null));

        $this->assertSame(42, $result->getTotal());
        $this->assertSame([], iterator_to_array($result->getCollection()));
        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Select::class, $executedQueries[0]);
    }
}
