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

namespace tests\unit\Espo\Core\Action\Actions\Merge;

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Action\Actions\Merge\Merger;
use Espo\Core\Action\Params;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\DeleteResult;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateResult;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MergerTest extends TestCase
{
    private Acl&MockObject $acl;
    private Metadata&MockObject $metadata;
    private EntityManager&MockObject $entityManager;
    private ServiceContainer&MockObject $serviceContainer;
    private Merger $merger;

    protected function setUp(): void
    {
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->serviceContainer = $this->createMock(ServiceContainer::class);

        $this->merger = new Merger(
            $this->acl,
            $this->metadata,
            $this->entityManager,
            $this->serviceContainer,
        );
    }

    public function testRejectsEmptySelfAndInvalidSourceIdListBeforeStartingTransaction(): void
    {
        $this->acl->method('checkScope')->willReturn(true);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->never())->method('run');
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $invalidCases = [
            'empty list' => [],
            'self-merge only' => ['acc-1'],
            'self-merge mixed' => ['acc-2', 'acc-1'],
            'empty string element' => [''],
            'integer element' => [123],
            'null element' => [null],
            'associative non-list' => ['k' => 'acc-2'],
        ];

        foreach ($invalidCases as $label => $sourceIdList) {
            try {
                /** @phpstan-ignore argument.type */
                $this->merger->process(new Params('Account', 'acc-1'), $sourceIdList, (object) []);
                $this->fail("Expected BadRequest for $label.");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLocksTargetAndDeduplicatedSourcesDeterministicallyForUpdateBeforeReads(): void
    {
        $events = [];
        $capturedSelect = null;
        $capturedWhere = null;
        $capturedOrder = null;
        $forUpdateCalled = false;

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(function (Closure $fn) use (&$events): mixed {
                $events[] = 'tx.start';
                $result = $fn();
                $events[] = 'tx.commit';

                return $result;
            });
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $lockedEntities = [
            $this->createAccountEntity('acc-a'),
            $this->createAccountEntity('acc-b'),
            $this->createAccountEntity('acc-c'),
        ];

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('where')->willReturnCallback(
            function (array $where) use ($selectBuilder, &$capturedWhere): RDBSelectBuilder {
                $capturedWhere = $where;

                return $selectBuilder;
            }
        );
        $selectBuilder->method('order')->willReturnCallback(
            function (string $field, string $dir) use ($selectBuilder, &$capturedOrder): RDBSelectBuilder {
                $capturedOrder = [$field, $dir];

                return $selectBuilder;
            }
        );
        $selectBuilder->method('forUpdate')->willReturnCallback(
            function () use ($selectBuilder, &$forUpdateCalled): RDBSelectBuilder {
                $forUpdateCalled = true;

                return $selectBuilder;
            }
        );
        $selectBuilder->expects($this->once())->method('find')->willReturnCallback(
            function () use (&$events, $lockedEntities): EntityCollection {
                $events[] = 'lock.forUpdate';

                return new EntityCollection($lockedEntities, 'Account');
            }
        );

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->once())
            ->method('select')
            ->willReturnCallback(function (array $cols) use ($selectBuilder, &$capturedSelect): RDBSelectBuilder {
                $capturedSelect = $cols;

                return $selectBuilder;
            });

        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repo);

        $entitiesById = [
            'acc-a' => $this->createAccountEntity('acc-a'),
            'acc-b' => $this->createAccountEntity('acc-b'),
            'acc-c' => $this->createAccountEntity('acc-c'),
        ];

        $this->entityManager->method('getEntityById')->willReturnCallback(
            function (string $entityType, string $id) use (&$events, $entitiesById): ?Entity {
                $events[] = "getEntityById:$id";

                return $entitiesById[$id] ?? null;
            }
        );

        $this->setupMinimalDefsAndQueryExecutor();

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $this->acl->method('check')->willReturn(true);

        $deletedIds = [];
        $updatedIds = [];
        $service = $this->createMock(RecordService::class);
        $service->method('checkAssignment')->willReturn(true);
        $service->method('delete')->willReturnCallback(
            function (string $id) use (&$events, &$deletedIds): DeleteResult {
                $events[] = "delete:$id";
                $deletedIds[] = $id;

                return new DeleteResult();
            }
        );
        $service->method('update')->willReturnCallback(
            function (string $id) use (&$events, &$updatedIds): UpdateResult {
                $events[] = "update:$id";
                $updatedIds[] = $id;

                return new UpdateResult($this->createAccountEntity($id));
            }
        );

        $this->serviceContainer->method('get')->with('Account')->willReturn($service);

        // Pass unsorted + duplicate source IDs; target is 'acc-b'.
        $this->merger->process(new Params('Account', 'acc-b'), ['acc-c', 'acc-a', 'acc-c'], (object) []);

        $this->assertSame([Attribute::ID], $capturedSelect, 'Lock query must select only local id column (no LEFT JOIN FOR UPDATE).');
        $this->assertSame([Attribute::ID => ['acc-a', 'acc-b', 'acc-c']], $capturedWhere, 'Locked IDs must be sorted deterministically.');
        $this->assertSame([Attribute::ID, Order::ASC], $capturedOrder);
        $this->assertTrue($forUpdateCalled);
        $this->assertSame(['acc-c', 'acc-a'], $deletedIds, 'Duplicate source ID acc-c must be deleted only once.');
        $this->assertSame(['acc-b'], $updatedIds);
        $this->assertSame(
            [
                'tx.start',
                'lock.forUpdate',
                'getEntityById:acc-b',
                'getEntityById:acc-c',
                'getEntityById:acc-a',
                'delete:acc-c',
                'delete:acc-a',
                'update:acc-b',
                'tx.commit',
            ],
            $events,
            'FOR UPDATE lock must run first inside transaction before any entity reads or writes.'
        );
    }

    public function testConcurrentOppositeMergeFailsWhenSourceRowMissingUnderForUpdateLock(): void
    {
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $this->acl->method('check')->willReturn(true);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        // Concurrent opposite merge already soft-deleted acc-b -> FOR UPDATE returns only acc-a.
        $target = $this->createAccountEntity('acc-a');
        $selectBuilder = $this->createLockSelectBuilder([$target]);
        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($selectBuilder);
        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repo);

        // Target is read & ACL-checked before source existence is checked (no pre-ACL source oracle);
        // source acc-b is NOT fetched because lockRecords proved it missing.
        $this->entityManager->expects($this->once())
            ->method('getEntityById')
            ->with('Account', 'acc-a')
            ->willReturn($target);
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $service = $this->createMock(RecordService::class);
        $service->method('checkAssignment')->willReturn(true);
        $service->expects($this->never())->method('delete');
        $service->expects($this->never())->method('update');
        $this->serviceContainer->method('get')->with('Account')->willReturn($service);

        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('Source record not found.');

        $this->merger->process(new Params('Account', 'acc-a'), ['acc-b'], (object) []);
    }

    public function testConcurrentChainMergeFailsWhenTargetRowMissingUnderForUpdateLock(): void
    {
        $this->acl->method('checkScope')->willReturn(true);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        // Concurrent merge already soft-deleted target acc-b -> FOR UPDATE returns only acc-c.
        $selectBuilder = $this->createLockSelectBuilder([$this->createAccountEntity('acc-c')]);
        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($selectBuilder);
        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repo);

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');
        $this->serviceContainer->expects($this->never())->method('get');

        $this->expectException(NotFound::class);
        $this->expectExceptionMessage('Record not found.');

        $this->merger->process(new Params('Account', 'acc-b'), ['acc-c'], (object) []);
    }

    public function testTargetWithoutReadAccessThrowsForbiddenBeforeAnyMutations(): void
    {
        $this->acl->method('checkScope')->willReturn(true);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $selectBuilder = $this->createLockSelectBuilder([
            $this->createAccountEntity('acc-1'),
            $this->createAccountEntity('acc-2'),
        ]);
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->with([Attribute::ID])->willReturn($selectBuilder);
        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repo);

        $target = $this->createAccountEntity('acc-1');
        $this->entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($target);

        // Edit returns true, but Read returns false.
        $this->acl->method('check')->willReturnCallback(
            fn (Entity $entity, string $action): bool => $action !== Table::ACTION_READ
        );

        $this->serviceContainer->expects($this->never())->method('get');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $this->expectException(Forbidden::class);

        $this->merger->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);
    }

    public function testDeadlockRetryReAcquiresLockAndCompletesCleanly(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(2))->method('beginTransaction')->willReturn(true);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willReturn(true);
        $pdo->expects($this->once())->method('commit')->willReturn(true);

        $txManager = new TransactionManager($pdo, $this->createMock(QueryComposer::class));
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $lockCalls = 0;
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('where')->willReturnSelf();
        $selectBuilder->method('order')->willReturnSelf();
        $selectBuilder->method('forUpdate')->willReturnSelf();
        $selectBuilder->expects($this->exactly(2))->method('find')->willReturnCallback(
            function () use (&$lockCalls): EntityCollection {
                $lockCalls++;

                return new EntityCollection([
                    $this->createAccountEntity('acc-1'),
                    $this->createAccountEntity('acc-2'),
                ], 'Account');
            }
        );

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->exactly(2))->method('select')->with([Attribute::ID])->willReturn($selectBuilder);
        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repo);

        $this->entityManager->method('getEntityById')->willReturnCallback(
            fn (string $type, string $id): Entity => $this->createAccountEntity($id)
        );

        $this->setupMinimalDefsAndQueryExecutor();
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $this->acl->method('check')->willReturn(true);

        $deleteCalls = 0;
        $service = $this->createMock(RecordService::class);
        $service->method('checkAssignment')->willReturn(true);
        $service->expects($this->exactly(2))->method('delete')->willReturnCallback(
            function () use (&$deleteCalls): DeleteResult {
                $deleteCalls++;

                if ($deleteCalls === 1) {
                    throw new DeadlockException('Simulated DB deadlock during delete');
                }

                return new DeleteResult();
            }
        );
        $service->expects($this->once())->method('update')->willReturn(new UpdateResult($this->createAccountEntity('acc-1')));
        $this->serviceContainer->method('get')->with('Account')->willReturn($service);

        $this->merger->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);

        $this->assertSame(2, $lockCalls);
        $this->assertSame(2, $deleteCalls);
    }

    public function testRejectsMissingScopeReadEditOrDeleteBeforeTransactionAndForUpdateLock(): void
    {
        foreach ([Table::ACTION_READ, Table::ACTION_EDIT, Table::ACTION_DELETE] as $deniedAction) {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturnCallback(
                fn (string $scope, ?string $action = null): bool => $action !== $deniedAction
            );

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->expects($this->never())->method('getTransactionManager');
            $entityManager->expects($this->never())->method('getRDBRepository');

            $merger = new Merger(
                $acl,
                $this->metadata,
                $entityManager,
                $this->serviceContainer,
            );

            try {
                $merger->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);
                $this->fail("Expected Forbidden when scope '$deniedAction' is denied.");
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testInaccessibleTargetWithMissingSourceThrowsForbiddenNotNotFoundOracle(): void
    {
        $this->acl->method('checkScope')->willReturn(true);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        // Target exists, probe source does NOT exist.
        $selectBuilder = $this->createLockSelectBuilder([$this->createAccountEntity('target-other')]);
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->with([Attribute::ID])->willReturn($selectBuilder);
        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repo);

        $target = $this->createAccountEntity('target-other');
        $this->entityManager->method('getEntityById')->with('Account', 'target-other')->willReturn($target);

        $this->acl->method('check')->willReturn(false);

        $this->serviceContainer->expects($this->never())->method('get');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No read or edit access.');

        $this->merger->process(new Params('Account', 'target-other'), ['non-existent-source-id'], (object) []);
    }

    public function testRestrictedUserProbingMissingVsInaccessibleSourceGetsUniformForbidden(): void
    {
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getLevel')->willReturn(Table::LEVEL_OWN);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $ownTarget = $this->createAccountEntity('own-target');
        $otherSource = $this->createAccountEntity('other-source');

        $this->acl->method('check')->willReturnCallback(
            fn (Entity $entity): bool => $entity->getId() === 'own-target'
        );

        $service = $this->createMock(RecordService::class);
        $service->method('checkAssignment')->willReturn(true);
        $service->expects($this->never())->method('delete');
        $service->expects($this->never())->method('update');
        $this->serviceContainer->method('get')->with('Account')->willReturn($service);

        $messages = [];

        foreach (['missing-probe', 'other-source'] as $probeId) {
            $locked = $probeId === 'other-source' ? [$ownTarget, $otherSource] : [$ownTarget];
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('select')->with([Attribute::ID])->willReturn($this->createLockSelectBuilder($locked));

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($txManager);
            $em->method('getRDBRepository')->with('Account')->willReturn($repo);
            $em->method('getEntityById')->willReturnCallback(
                fn (string $type, string $id): ?Entity => match ($id) {
                    'own-target' => $ownTarget,
                    'other-source' => $otherSource,
                    default => null,
                }
            );

            $merger = new Merger($this->acl, $this->metadata, $em, $this->serviceContainer);

            try {
                $merger->process(new Params('Account', 'own-target'), [$probeId], (object) []);
                $this->fail("Expected Forbidden for probe '$probeId'.");
            } catch (Forbidden $e) {
                $messages[] = $e->getMessage();
            }
        }

        $this->assertSame($messages[0], $messages[1], 'Missing and inaccessible source IDs must throw identical Forbidden for restricted users.');
    }

    /**
     * @param Entity[] $entities
     */
    private function createLockSelectBuilder(array $entities): RDBSelectBuilder&MockObject
    {
        $builder = $this->createMock(RDBSelectBuilder::class);
        $builder->method('where')->willReturnSelf();
        $builder->method('order')->willReturnSelf();
        $builder->method('forUpdate')->willReturnSelf();
        $builder->method('find')->willReturn(new EntityCollection($entities, 'Account'));

        return $builder;
    }

    private function createAccountEntity(string $id): CoreEntity
    {
        $entity = new CoreEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ], $this->entityManager);
        $entity->setMultiple(['id' => $id, 'name' => 'Acc ' . $id]);
        $entity->setAsFetched();

        return $entity;
    }

    private function setupMinimalDefsAndQueryExecutor(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'fields' => [],
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ], 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
        $this->entityManager->method('getDefs')->willReturn($defs);

        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($this->createMock(PDOStatement::class));
        $this->entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
    }
}
