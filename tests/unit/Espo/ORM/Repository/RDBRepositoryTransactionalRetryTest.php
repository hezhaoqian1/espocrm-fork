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

namespace tests\unit\Espo\ORM\Repository;

use Espo\ORM\BaseEntity;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\DefsData;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Metadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Part\Lock\LockWait;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\Relation\RDBRelations;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\HookMediator;
use Espo\ORM\Repository\Option\SaveContext;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\TransactionManager;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

class RDBRepositoryTransactionalRetryTest extends TestCase
{
    private function createTestContext(
        bool $transactionalSave,
        HookMediator $hookMediator,
        ?callable $onCommit = null,
        ?RelationsMap $relationsMap = null,
    ): array {
        $rows = [];
        $uncommittedRows = [];
        $inTx = false;
        $operations = [];

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(
            static function () use (&$inTx, &$rows, &$uncommittedRows, &$operations): bool {
                $inTx = true;
                $uncommittedRows = $rows;
                $operations[] = 'BEGIN';

                return true;
            }
        );
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $pdo->method('rollBack')->willReturnCallback(
            static function () use (&$inTx, &$uncommittedRows, &$operations): bool {
                $inTx = false;
                $uncommittedRows = [];
                $operations[] = 'ROLLBACK';

                return true;
            }
        );
        $pdo->method('commit')->willReturnCallback(
            static function () use (&$inTx, &$rows, &$uncommittedRows, &$operations, $onCommit): bool {
                if ($onCommit !== null) {
                    $onCommit();
                }

                $rows = $uncommittedRows;
                $uncommittedRows = [];
                $inTx = false;
                $operations[] = 'COMMIT';

                return true;
            }
        );

        $pdo->method('exec')->willReturn(0);

        $queryComposer = $this->createMock(QueryComposer::class);
        $queryComposer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $queryComposer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $queryComposer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');

        $transactionManager = new TransactionManager($pdo, $queryComposer);

        $mapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();
        $mapper->method('insert')->willReturnCallback(
            static function (Entity $entity) use (&$inTx, &$rows, &$uncommittedRows, &$operations): bool {
                $id = $entity->getId();
                $operations[] = "INSERT:$id";

                if ($inTx) {
                    $uncommittedRows[$id] = $entity->getValueMap();
                } else {
                    $rows[$id] = $entity->getValueMap();
                }

                return true;
            }
        );
        $mapper->method('update')->willReturnCallback(
            static function (Entity $entity) use (&$inTx, &$rows, &$uncommittedRows, &$operations): bool {
                $id = $entity->getId();
                $changed = [];

                foreach ($entity->getAttributeList() as $attr) {
                    if ($attr === 'id' || $entity->getAttributeType($attr) === Entity::FOREIGN) {
                        continue;
                    }

                    if ($entity->has($attr) && $entity->isAttributeChanged($attr)) {
                        $changed[$attr] = $entity->get($attr);
                    }
                }

                if ($changed === []) {
                    $operations[] = "UPDATE_NOOP:$id";

                    return true;
                }

                $store = $inTx ? $uncommittedRows : $rows;
                $exists = array_key_exists($id, $store);
                $operations[] = $exists ? "UPDATE_HIT:$id" : "UPDATE_MISS:$id";

                if ($exists) {
                    $target = clone $store[$id];

                    foreach ($changed as $attr => $val) {
                        $target->$attr = $val;
                    }

                    if ($inTx) {
                        $uncommittedRows[$id] = $target;
                    } else {
                        $rows[$id] = $target;
                    }
                }

                return true;
            }
        );

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn([
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'meta' => ['type' => Entity::JSON_OBJECT],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentName' => ['type' => Entity::FOREIGN, 'relation' => 'parent', 'foreign' => 'name'],
                ],
                'relations' => [
                    'parent' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'parentId'],
                ],
            ],
        ]);
        $defs = new Defs(new DefsData(new Metadata($metadataDataProvider)));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getDefs')->willReturn($defs);

        $entityFactory = $this->createMock(EntityFactory::class);

        $repository = new class (
            'Account',
            $entityManager,
            $entityFactory,
            $hookMediator,
            $relationsMap,
            $transactionalSave,
        ) extends RDBRepository {
            public function __construct(
                string $entityType,
                EntityManager $entityManager,
                EntityFactory $entityFactory,
                HookMediator $hookMediator,
                ?RelationsMap $relationsMap,
                bool $transactionalSave,
            ) {
                parent::__construct($entityType, $entityManager, $entityFactory, $hookMediator, $relationsMap);
                $this->transactionalSave = $transactionalSave;
            }
        };

        $entity = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'meta' => ['type' => Entity::JSON_OBJECT],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentName' => ['type' => Entity::FOREIGN, 'relation' => 'parent', 'foreign' => 'name'],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'parentId'],
            ],
        ], $entityManager);
        $entity->set('id', 'acc-1');
        $entity->set('name', 'Acme');

        return [
            'repository' => $repository,
            'entity' => $entity,
            'entityManager' => $entityManager,
            'transactionManager' => $transactionManager,
            'rows' => &$rows,
            'operations' => &$operations,
        ];
    }

    public function testAfterSaveDeadlockRetryInsertsNewRecordInsteadOfSilentUpdateMiss(): void
    {
        $afterSaveCalls = 0;
        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('afterSave')->willReturnCallback(
            static function () use (&$afterSaveCalls): void {
                $afterSaveCalls++;

                if ($afterSaveCalls === 1) {
                    throw new DeadlockException('Deadlock found when trying to get lock');
                }
            }
        );

        $ctx = $this->createTestContext(true, $hookMediator);
        /** @var RDBRepository<Entity> $repo */
        $repo = $ctx['repository'];
        /** @var BaseEntity $entity */
        $entity = $ctx['entity'];

        $repo->save($entity);

        $this->assertSame(2, $afterSaveCalls);
        $this->assertArrayHasKey(
            'acc-1',
            $ctx['rows'],
            'R5-F1: Retried transactional save must INSERT the rolled-back new record instead of silently losing it.'
        );
        $this->assertNotContains('UPDATE_MISS:acc-1', $ctx['operations']);
        $this->assertSame(2, count(array_keys($ctx['operations'], 'INSERT:acc-1', true)));
        $this->assertFalse($entity->isNew());
        $this->assertTrue($entity->isSaved());
        $this->assertFalse($entity->isBeingSaved());
    }

    public function testCommitDeadlockRetryRestoresNewStateAndDirtyAttributes(): void
    {
        $commitCalls = 0;
        $isChangedOnAttempt = [];

        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('beforeSave')->willReturnCallback(
            static function (Entity $entity) use (&$isChangedOnAttempt): void {
                $isChangedOnAttempt[] = [
                    'isNew' => $entity->isNew(),
                    'isSaved' => $entity instanceof BaseEntity ? $entity->isSaved() : null,
                    'nameChanged' => $entity->isAttributeChanged('name'),
                ];
            }
        );

        $ctx = $this->createTestContext(
            true,
            $hookMediator,
            onCommit: static function () use (&$commitCalls): void {
                $commitCalls++;

                if ($commitCalls === 1) {
                    throw new DeadlockException('Deadlock on commit');
                }
            },
        );
        /** @var RDBRepository<Entity> $repo */
        $repo = $ctx['repository'];
        /** @var BaseEntity $entity */
        $entity = $ctx['entity'];

        $repo->save($entity);

        $this->assertSame(2, $commitCalls);
        $this->assertArrayHasKey('acc-1', $ctx['rows']);
        $this->assertNotContains('UPDATE_MISS:acc-1', $ctx['operations']);
        $this->assertSame(
            [
                ['isNew' => true, 'isSaved' => false, 'nameChanged' => true],
                ['isNew' => true, 'isSaved' => false, 'nameChanged' => true],
            ],
            $isChangedOnAttempt,
            'R5-F1: Commit deadlock rollback must restore isNew, isSaved, and dirty fetchedValues before retry.'
        );
        $this->assertFalse($entity->isNew());
        $this->assertFalse($entity->isBeingSaved());
    }

    public function testOuterTransactionMultipleSavesRollbackRestoresOriginalStateAndClearsBeingSaved(): void
    {
        $beforeSaveLog = [];
        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('beforeSave')->willReturnCallback(
            static function (Entity $entity) use (&$beforeSaveLog): void {
                $beforeSaveLog[] = [
                    'isNew' => $entity->isNew(),
                    'name' => $entity->get('name'),
                    'nameChanged' => $entity->isAttributeChanged('name'),
                ];
            }
        );

        $ctx = $this->createTestContext(false, $hookMediator);
        /** @var RDBRepository<Entity> $repo */
        $repo = $ctx['repository'];
        /** @var BaseEntity $entity */
        $entity = $ctx['entity'];
        /** @var TransactionManager $tm */
        $tm = $ctx['transactionManager'];

        $attempt = 0;
        $tm->run(static function () use ($repo, $entity, &$attempt): void {
            $attempt++;
            $repo->save($entity);
            $entity->set('name', 'Acme Updated');
            $repo->save($entity);

            if ($attempt === 1) {
                throw new DeadlockException('Outer tx deadlock after two saves');
            }
        });

        $this->assertSame(2, $attempt);
        $this->assertArrayHasKey('acc-1', $ctx['rows']);
        $this->assertSame('Acme Updated', $ctx['rows']['acc-1']->name);
        $this->assertNotContains('UPDATE_MISS:acc-1', $ctx['operations']);
        $this->assertNotContains('UPDATE_NOOP:acc-1', $ctx['operations']);
        $this->assertSame(
            [
                ['isNew' => true, 'name' => 'Acme', 'nameChanged' => true],
                ['isNew' => false, 'name' => 'Acme Updated', 'nameChanged' => true],
                ['isNew' => true, 'name' => 'Acme', 'nameChanged' => true],
                ['isNew' => false, 'name' => 'Acme Updated', 'nameChanged' => true],
            ],
            $beforeSaveLog,
            'Multi-save outer tx rollback must restore valuesContainer so Attempt 2 replays Save #1 with Acme and Save #2 sees nameChanged=true.'
        );
        $this->assertFalse($entity->isBeingSaved());
    }

    public function testNonDeadlockExceptionResetsIsBeingSavedAndPreservesNestedBeingSaved(): void
    {
        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('beforeSave')->willReturnCallback(
            static function (): void {
                throw new RuntimeException('Validation failure');
            }
        );

        $ctx = $this->createTestContext(false, $hookMediator);
        /** @var RDBRepository<Entity> $repo */
        $repo = $ctx['repository'];
        /** @var BaseEntity $entity */
        $entity = $ctx['entity'];

        $thrown = false;

        try {
            $repo->save($entity);
        } catch (RuntimeException) {
            $thrown = true;
        }

        $this->assertTrue($thrown);
        $this->assertFalse(
            $entity->isBeingSaved(),
            'R5-F1: Exception during save must reset isBeingSaved() via finally.'
        );
    }

    public function testCommitDeadlockRestoresRelationsMapSetDataBeforeRetry(): void
    {
        $commitCalls = 0;
        $hookMediator = $this->createMock(HookMediator::class);

        $relationsMap = new RelationsMap();
        $ctx = $this->createTestContext(
            true,
            $hookMediator,
            onCommit: static function () use (&$commitCalls): void {
                $commitCalls++;

                if ($commitCalls === 1) {
                    throw new DeadlockException('Deadlock on commit with set relations');
                }
            },
            relationsMap: $relationsMap,
        );

        /** @var RDBRepository<Entity> $repo */
        $repo = $ctx['repository'];
        /** @var BaseEntity $entity */
        $entity = $ctx['entity'];
        /** @var EntityManager $em */
        $em = $ctx['entityManager'];

        $parent = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ], $em);
        $parent->set('id', 'parent-1');
        $parent->set('name', 'Parent Corp');

        $rdbRelations = new RDBRelations($em);
        $rdbRelations->setEntity($entity);
        $relationsMap->set($entity, $rdbRelations);
        $rdbRelations->set('parent', $parent);

        $setStateOnBeforeSave = [];
        $hookMediator->method('beforeSave')->willReturnCallback(
            static function () use ($rdbRelations, &$setStateOnBeforeSave): void {
                $setStateOnBeforeSave[] = $rdbRelations->isSet('parent');
            }
        );

        $repo->save($entity);

        $this->assertSame([true, true], $setStateOnBeforeSave);
        $this->assertFalse($rdbRelations->isSet('parent'));
    }

    public function testExistingEntityUpdateCommitDeadlockRestoresDirtyStateWrittenMapAndFetchedObjects(): void
    {
        $commitCalls = 0;
        $attemptObservations = [];

        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('beforeSave')->willReturnCallback(
            static function (Entity $entity) use (&$attemptObservations): void {
                $fetchedMeta = $entity->getFetched('meta');
                $attemptObservations[] = [
                    'nameChanged' => $entity->isAttributeChanged('name'),
                    'nameWritten' => $entity->isAttributeWritten('name'),
                    'fetchedName' => $entity->getFetched('name'),
                    'fetchedMetaKey' => $fetchedMeta instanceof stdClass ? ($fetchedMeta->k ?? null) : null,
                ];
            }
        );

        $ctx = $this->createTestContext(
            true,
            $hookMediator,
            onCommit: static function () use (&$commitCalls): void {
                $commitCalls++;

                if ($commitCalls === 1) {
                    throw new DeadlockException('Deadlock on commit during update');
                }
            },
        );
        /** @var RDBRepository<Entity> $repo */
        $repo = $ctx['repository'];
        /** @var BaseEntity $entity */
        $entity = $ctx['entity'];

        $entity->set('name', 'Old');
        $entity->set('meta', (object) ['k' => 'old']);
        $entity->setAsFetched();
        $ctx['rows']['acc-1'] = $entity->getValueMap();

        $entity->set('name', 'New');
        $entity->set('meta', (object) ['k' => 'new']);

        $repo->save($entity);

        $this->assertSame(2, $commitCalls);
        $this->assertSame(
            [
                [
                    'nameChanged' => true,
                    'nameWritten' => true,
                    'fetchedName' => 'Old',
                    'fetchedMetaKey' => 'old',
                ],
                [
                    'nameChanged' => true,
                    'nameWritten' => true,
                    'fetchedName' => 'Old',
                    'fetchedMetaKey' => 'old',
                ],
            ],
            $attemptObservations,
            'Commit deadlock rollback on UPDATE must restore fetchedValues (incl. deep-cloned objects) and writtenMap.'
        );
        $this->assertSame('New', $ctx['rows']['acc-1']->name);
        $this->assertFalse($entity->isAttributeChanged('name'));
        $this->assertFalse($entity->isAttributeWritten('name'));
    }

    public function testSaveContextDeferredActionsAndIsNewRestoredOnDeadlockRetry(): void
    {
        $commitCalls = 0;
        $deferredRuns = 0;

        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('afterSave')->willReturnCallback(
            static function (Entity $entity, array $options) use (&$deferredRuns): void {
                $context = $options[SaveContext::NAME] ?? null;

                if ($context instanceof SaveContext) {
                    $context->setLinkUpdated();
                    $context->addDeferredAction(static function () use (&$deferredRuns): void {
                        $deferredRuns++;
                    });
                }
            }
        );

        $ctx = $this->createTestContext(
            true,
            $hookMediator,
            onCommit: static function () use (&$commitCalls): void {
                $commitCalls++;

                if ($commitCalls === 1) {
                    throw new DeadlockException('Commit deadlock after deferred action registered');
                }
            },
        );
        /** @var RDBRepository<Entity> $repo */
        $repo = $ctx['repository'];
        /** @var BaseEntity $entity */
        $entity = $ctx['entity'];

        $saveContext = new SaveContext();
        $repo->save($entity, [SaveContext::NAME => $saveContext]);
        $saveContext->callDeferredActions();

        $this->assertSame(2, $commitCalls);
        $this->assertSame(1, $deferredRuns, 'Deferred actions from rolled-back attempt must not duplicate.');
        $this->assertTrue($saveContext->isLinkUpdated());

        // Also verify outer transaction retry reusing an explicit SaveContext does not fail on setIsNew().
        $outerCtx = $this->createTestContext(false, $this->createMock(HookMediator::class));
        /** @var RDBRepository<Entity> $outerRepo */
        $outerRepo = $outerCtx['repository'];
        /** @var BaseEntity $outerEntity */
        $outerEntity = $outerCtx['entity'];
        /** @var TransactionManager $outerTm */
        $outerTm = $outerCtx['transactionManager'];

        $sharedContext = new SaveContext();
        $attempt = 0;

        $outerTm->run(static function () use ($outerRepo, $outerEntity, $sharedContext, &$attempt): void {
            $attempt++;
            $outerRepo->save($outerEntity, [SaveContext::NAME => $sharedContext]);

            if ($attempt === 1) {
                throw new DeadlockException('Outer retry with reused SaveContext');
            }
        });

        $this->assertSame(2, $attempt);
        $this->assertTrue($sharedContext->isNew());
        $this->assertArrayHasKey('acc-1', $outerCtx['rows']);
    }

    public function testAutoIncrementIdClearedOnRollbackAndNestedRecursiveSavePreservesIsBeingSaved(): void
    {
        $afterSaveCalls = 0;
        $hasIdOnInsert = [];
        $nextId = 100;

        $pdo = $this->createMock(PDO::class);
        $inTx = false;
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;
            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;
            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;
            return true;
        });

        $tm = new TransactionManager($pdo, $this->createMock(QueryComposer::class));

        $mapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();
        $mapper->method('insert')->willReturnCallback(
            static function (Entity $entity) use (&$hasIdOnInsert, &$nextId): bool {
                $hasIdOnInsert[] = $entity->hasId();
                $nextId++;
                $entity->set('id', $nextId);
                $entity->setFetched('id', $nextId);
                return true;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getMapper')->willReturn($mapper);

        $hookMediator = $this->createMock(HookMediator::class);
        $beingSavedAfterRecursiveSave = null;
        $repoRef = null;

        $hookMediator->method('afterSave')->willReturnCallback(
            static function (Entity $entity) use (
                &$afterSaveCalls,
                &$beingSavedAfterRecursiveSave,
                &$repoRef,
            ): void {
                $afterSaveCalls++;

                if ($afterSaveCalls === 1) {
                    throw new DeadlockException('Deadlock after autoincrement insert');
                }

                if ($afterSaveCalls === 2 && $repoRef instanceof RDBRepository) {
                    $repoRef->save($entity, ['skipAfterSave' => true]);
                    $beingSavedAfterRecursiveSave = $entity instanceof BaseEntity ? $entity->isBeingSaved() : null;
                }
            }
        );

        $repo = new class (
            'LogEntry',
            $em,
            $this->createMock(EntityFactory::class),
            $hookMediator,
        ) extends RDBRepository {
            protected bool $transactionalSave = true;
        };
        $repoRef = $repo;

        $entity = new BaseEntity('LogEntry', [
            'attributes' => [
                'id' => ['type' => Entity::INT, 'autoincrement' => true],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ], $em);
        $entity->set('name', 'First');

        $repo->save($entity);

        $this->assertSame([false, false], $hasIdOnInsert, 'Rolled-back auto-increment ID must be cleared before retry.');
        $this->assertSame('102', $entity->getId());
        $this->assertTrue(
            $beingSavedAfterRecursiveSave,
            'Recursive nested save must not prematurely clear isBeingSaved() before outer save exits.'
        );
        $this->assertFalse($entity->isBeingSaved());
    }

    public function testSavepointRollbackRestoresInnerSaveWithoutRevertingOuterSave(): void
    {
        $hookMediator = $this->createMock(HookMediator::class);
        $ctx = $this->createTestContext(false, $hookMediator);
        /** @var RDBRepository<Entity> $repo */
        $repo = $ctx['repository'];
        /** @var BaseEntity $entity */
        $entity = $ctx['entity'];
        /** @var TransactionManager $tm */
        $tm = $ctx['transactionManager'];

        $entity->set('name', 'Outer');

        $stateAfterSavepointRollback = null;

        $tm->run(static function () use ($tm, $repo, $entity, &$stateAfterSavepointRollback): void {
            $repo->save($entity);

            try {
                $tm->run(static function () use ($repo, $entity): void {
                    $entity->set('name', 'Inner');
                    $repo->save($entity);

                    throw new RuntimeException('Abort savepoint');
                });
            } catch (RuntimeException) {
                $stateAfterSavepointRollback = [
                    'isNew' => $entity->isNew(),
                    'isSaved' => $entity->isSaved(),
                    'fetchedName' => $entity->getFetched('name'),
                    'nameChanged' => $entity->isAttributeChanged('name'),
                ];
            }
        });

        $this->assertSame(
            [
                'isNew' => false,
                'isSaved' => true,
                'fetchedName' => 'Outer',
                'nameChanged' => true,
            ],
            $stateAfterSavepointRollback,
            'Rolling back a savepoint must revert only the inner save state while preserving the outer save.'
        );
    }

    public function testPartiallyLoadedEntityDeadlockRetryRestoresPartiallyLoadedStateAndPreventsStaleOverwrite(): void
    {
        $commitCalls = 0;
        $loaderCalls = 0;
        $dbDescription = 'Initial DB description';
        $dbVersion = 1;
        $writtenColumnsPerAttempt = [];
        $partiallyLoadedOnBeforeSave = [];

        $pdo = $this->createMock(PDO::class);
        $inTx = false;
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;
            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;
            return true;
        });
        $pdo->method('commit')->willReturnCallback(
            static function () use (&$inTx, &$commitCalls, &$dbDescription, &$dbVersion): bool {
                $commitCalls++;

                if ($commitCalls === 1) {
                    // Simulate another transaction committing an update to unrelated columns before deadlock.
                    $dbDescription = 'Concurrent committed description';
                    $dbVersion = 2;

                    throw new DeadlockException('Deadlock on commit for partially-loaded entity');
                }

                $inTx = false;
                return true;
            }
        );

        $tm = new TransactionManager($pdo, $this->createMock(QueryComposer::class));

        $loader = new class ($loaderCalls, $dbDescription, $dbVersion) implements Loader {
            private int $calls;
            private string $description;
            private int $version;

            public function __construct(int &$calls, string &$description, int &$version)
            {
                $this->calls = &$calls;
                $this->description = &$description;
                $this->version = &$version;
            }

            public function load(Entity $entity, array $skipList = []): void
            {
                $this->calls++;

                if (!isset($skipList['description']) && !$entity->has('description')) {
                    $entity->set('description', $this->description);
                    $entity->setFetched('description', $this->description);
                }

                if (!isset($skipList['versionNumber']) && !$entity->has('versionNumber')) {
                    $entity->set('versionNumber', $this->version);
                    $entity->setFetched('versionNumber', $this->version);
                }
            }
        };

        $mapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();
        $mapper->method('update')->willReturnCallback(
            static function (Entity $entity) use (&$writtenColumnsPerAttempt): void {
                $changed = [];

                foreach ($entity->getAttributeList() as $attr) {
                    if ($attr === 'id') {
                        continue;
                    }

                    // Mimic BaseMapper::toValueMap() calling has() on all attributes, triggering loadPartiallyLoaded().
                    if ($entity->has($attr) && $entity->isAttributeChanged($attr)) {
                        $changed[$attr] = $entity->get($attr);
                    }
                }

                $writtenColumnsPerAttempt[] = $changed;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getMapper')->willReturn($mapper);

        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('beforeSave')->willReturnCallback(
            static function (Entity $entity) use (&$partiallyLoadedOnBeforeSave): void {
                $partiallyLoadedOnBeforeSave[] = $entity instanceof BaseEntity ? $entity->isPartiallyLoaded() : null;
            }
        );

        $repo = new class (
            'Account',
            $em,
            $this->createMock(EntityFactory::class),
            $hookMediator,
        ) extends RDBRepository {
            protected bool $transactionalSave = true;
        };

        $entity = new BaseEntity(
            'Account',
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'description' => ['type' => Entity::TEXT],
                    'versionNumber' => ['type' => Entity::INT],
                ],
                'relations' => [],
            ],
            $em,
            loader: $loader,
        );
        $entity->set('id', 'acc-partial');
        $entity->set('name', 'Old Name');
        $entity->setAsFetched();
        $entity->setAsPartiallyLoaded();

        $entity->set('name', 'New Name');

        $repo->save($entity);

        $this->assertSame(2, $commitCalls);
        $this->assertSame(2, $loaderCalls, 'Retry must re-hydrate partially-loaded attributes from fresh DB state.');
        $this->assertSame([true, true], $partiallyLoadedOnBeforeSave);
        $this->assertSame(
            [
                ['name' => 'New Name'],
                ['name' => 'New Name'],
            ],
            $writtenColumnsPerAttempt,
            'Retry must ONLY update name and must NOT falsely treat hydrated description/versionNumber as changed.'
        );
        $this->assertSame('Concurrent committed description', $entity->get('description'));
        $this->assertSame(2, $entity->get('versionNumber'));
        $this->assertFalse($entity->isAttributeChanged('description'));
        $this->assertFalse($entity->isAttributeChanged('versionNumber'));
    }

    public function testBeforeSaveMutationsAndClearAreRevertedBeforeDeadlockRetry(): void
    {
        $commitCalls = 0;
        $beforeSaveObserved = [];

        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('beforeSave')->willReturnCallback(
            static function (Entity $entity) use (&$beforeSaveObserved): void {
                $current = (int) ($entity->get('meta')->counter ?? 0);
                $beforeSaveObserved[] = [
                    'counter' => $current,
                    'hasParentId' => $entity->has('parentId'),
                ];
                $entity->set('meta', (object) ['counter' => $current + 1]);
                $entity->clear('parentId');
            }
        );

        $ctx = $this->createTestContext(
            true,
            $hookMediator,
            onCommit: static function () use (&$commitCalls): void {
                $commitCalls++;

                if ($commitCalls === 1) {
                    throw new DeadlockException('Deadlock after non-idempotent beforeSave');
                }
            },
        );
        /** @var RDBRepository<Entity> $repo */
        $repo = $ctx['repository'];
        /** @var BaseEntity $entity */
        $entity = $ctx['entity'];

        $entity->set('meta', (object) ['counter' => 1]);
        $entity->set('parentId', 'parent-initial');

        $repo->save($entity);

        $this->assertSame(2, $commitCalls);
        $this->assertSame(
            [
                ['counter' => 1, 'hasParentId' => true],
                ['counter' => 1, 'hasParentId' => true],
            ],
            $beforeSaveObserved,
            'Non-idempotent beforeSave mutations and clear() calls must be reverted on rollback before retry.'
        );
        $this->assertSame(2, $entity->get('meta')->counter);
    }

    public function testTransactionalSaveInsideOuterTxSavepointRollbackResetsSaveContextIsNew(): void
    {
        $calls = 0;
        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('beforeSave')->willReturnCallback(
            static function () use (&$calls): void {
                $calls++;

                if ($calls === 1) {
                    throw new RuntimeException('Validation failed inside savepoint');
                }
            }
        );

        $ctx = $this->createTestContext(true, $hookMediator);
        /** @var RDBRepository<Entity> $repo */
        $repo = $ctx['repository'];
        /** @var BaseEntity $entity */
        $entity = $ctx['entity'];
        /** @var TransactionManager $tm */
        $tm = $ctx['transactionManager'];

        $saveContext = new SaveContext();

        $tm->run(static function () use ($repo, $entity, $saveContext): void {
            try {
                $repo->save($entity, [SaveContext::NAME => $saveContext]);
            } catch (RuntimeException) {
                // Caught inside outer tx after inner savepoint rolled back.
            }

            // Reusing the same SaveContext inside outer tx must NOT throw LogicException("Cannot set already set isNew.").
            $repo->save($entity, [SaveContext::NAME => $saveContext]);
        });

        $this->assertSame(2, $calls);
        $this->assertTrue($saveContext->isNew());
        $this->assertArrayHasKey('acc-1', $ctx['rows']);

        // Also verify standalone failed transactionalSave resets SaveContext::isNew back to null.
        $failHook = $this->createMock(HookMediator::class);
        $failHook->method('beforeSave')->willThrowException(new RuntimeException('Standalone failure'));
        $standaloneCtx = $this->createTestContext(true, $failHook);
        /** @var RDBRepository<Entity> $standaloneRepo */
        $standaloneRepo = $standaloneCtx['repository'];
        /** @var BaseEntity $standaloneEntity */
        $standaloneEntity = $standaloneCtx['entity'];

        $standaloneSaveContext = new SaveContext();

        try {
            $standaloneRepo->save($standaloneEntity, [SaveContext::NAME => $standaloneSaveContext]);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected.
        }

        // Calling setIsNew() again proves rollback restored isNew to null instead of leaving it stuck.
        $standaloneSaveContext->setIsNew(false);
        $this->assertFalse($standaloneSaveContext->isNew());
    }

    public function testUncloneableObjectAndEnumInEntityStateDoNotFailRollbackSnapshot(): void
    {
        $uncloneable = new class () {
            public string $tag = 'singleton';

            private function __clone(): void {}
        };

        $entity = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'meta' => ['type' => Entity::JSON_OBJECT],
            ],
            'relations' => [],
        ]);
        $entity->set('id', 'acc-enum');
        $entity->set('name', 'EnumTest');

        // Inject enum + uncloneable object directly via fetched/values reflection to exercise cloneStateValue guards.
        $ref = new \ReflectionProperty(BaseEntity::class, 'valuesContainer');
        $ref->setValue($entity, [
            'name' => 'EnumTest',
            'meta' => ['enum' => LockWait::Wait, 'obj' => $uncloneable],
        ]);

        $snapshot = $entity->captureSaveState();
        $entity->set('name', 'Mutated');
        $entity->restoreSaveState($snapshot);

        $this->assertSame('EnumTest', $entity->get('name'));
        $restoredValues = $ref->getValue($entity);
        $this->assertSame(LockWait::Wait, $restoredValues['meta']['enum']);
        $this->assertSame($uncloneable, $restoredValues['meta']['obj']);
    }
}
