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

use Espo\Core\ApplicationState;
use Espo\Core\HookManager;
use Espo\Core\ORM\EntityFactory as CoreEntityFactory;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\Repositories\Database as DatabaseRepository;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata as AppMetadata;
use Espo\Core\Utils\SystemUser;
use Espo\ORM\BaseEntity;
use Espo\ORM\CollectionFactory;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\DefsData;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Metadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Part\Lock\LockWait;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\Relation\RDBRelations;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\HookMediator;
use Espo\ORM\Repository\Option\SaveContext;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\TransactionManager;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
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

    public function testRemoveRollbackRestoresDeletedAndModifiedStateAndPreventsSilentSoftDeleteOnSave(): void
    {
        $rows = [];
        $uncommittedRows = [];
        $inTx = false;
        $updatedDeletedValues = [];
        $afterRemoveCalls = 0;
        $beforeRemoveDeletedObserved = [];

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(
            static function () use (&$inTx, &$rows, &$uncommittedRows): bool {
                $inTx = true;
                $uncommittedRows = $rows;

                return true;
            }
        );
        $pdo->method('inTransaction')->willReturnCallback(static fn (): bool => $inTx);
        $pdo->method('rollBack')->willReturnCallback(
            static function () use (&$inTx, &$uncommittedRows): bool {
                $inTx = false;
                $uncommittedRows = [];

                return true;
            }
        );
        $pdo->method('commit')->willReturnCallback(
            static function () use (&$inTx, &$rows, &$uncommittedRows): bool {
                $rows = $uncommittedRows;
                $uncommittedRows = [];
                $inTx = false;

                return true;
            }
        );
        $pdo->method('exec')->willReturn(0);

        $queryComposer = $this->createMock(QueryComposer::class);
        $queryComposer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $queryComposer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $queryComposer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');
        $tm = new TransactionManager($pdo, $queryComposer);

        $mapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();
        $mapper->method('update')->willReturnCallback(
            static function (Entity $entity) use (&$inTx, &$rows, &$uncommittedRows, &$updatedDeletedValues): bool {
                $id = $entity->getId();
                $store = $inTx ? $uncommittedRows : $rows;
                $target = isset($store[$id]) ? clone $store[$id] : new stdClass();

                foreach ($entity->getAttributeList() as $attr) {
                    if ($attr === 'id') {
                        continue;
                    }

                    if ($entity->has($attr) && $entity->isAttributeChanged($attr)) {
                        $target->$attr = $entity->get($attr);

                        if ($attr === 'deleted') {
                            $updatedDeletedValues[] = $entity->get($attr);
                        }
                    }
                }

                if ($inTx) {
                    $uncommittedRows[$id] = $target;
                } else {
                    $rows[$id] = $target;
                }

                return true;
            }
        );
        $mapper->method('delete')->willReturnCallback(
            static function (Entity $entity) use ($mapper): void {
                $entity->set('deleted', true);
                $mapper->update($entity);
            }
        );

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn([
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'modifiedAt' => ['type' => Entity::DATETIME],
                ],
                'relations' => [],
            ],
        ]);
        $defs = new Defs(new DefsData(new Metadata($metadataDataProvider)));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($tm);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityFactory = $this->createMock(EntityFactory::class);

        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('beforeRemove')->willReturnCallback(
            static function (Entity $e) use (&$beforeRemoveDeletedObserved): void {
                $beforeRemoveDeletedObserved[] = $e->get('deleted');
                $e->set('modifiedAt', '2026-12-02 00:00:00');
            }
        );
        $hookMediator->method('afterRemove')->willReturnCallback(
            static function () use (&$afterRemoveCalls): void {
                $afterRemoveCalls++;

                if ($afterRemoveCalls === 1) {
                    throw new RuntimeException('Simulated afterRemove failure');
                }

                if ($afterRemoveCalls === 2) {
                    throw new DeadlockException('Deadlock on remove');
                }
            }
        );

        $repo = new class ('Account', $entityManager, $entityFactory, $hookMediator) extends RDBRepository {
            public function __construct(
                string $entityType,
                EntityManager $entityManager,
                EntityFactory $entityFactory,
                HookMediator $hookMediator,
            ) {
                parent::__construct($entityType, $entityManager, $entityFactory, $hookMediator);
                $this->transactionalSave = true;
            }
        };

        $entity = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL, 'default' => false],
                'modifiedAt' => ['type' => Entity::DATETIME],
            ],
            'relations' => [],
        ], $entityManager);
        $entity->set([
            'id' => 'acc-rm-1',
            'name' => 'Live Account',
            'deleted' => false,
            'modifiedAt' => '2025-01-01 00:00:00',
        ]);
        $entity->setAsFetched();
        $rows['acc-rm-1'] = $entity->getValueMap();

        // 1. Rolled-back remove() must restore deleted=false and modifiedAt, preventing silent soft-delete on save().
        try {
            $repo->remove($entity);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected rollback.
        }

        $this->assertFalse(
            $entity->get('deleted'),
            'R11-F2: Rolled-back remove() must restore deleted=false on entity.'
        );
        $this->assertFalse(
            $entity->isAttributeChanged('deleted'),
            'R11-F2: Rolled-back remove() must not leave deleted dirty.'
        );
        $this->assertSame('2025-01-01 00:00:00', $entity->get('modifiedAt'));
        $this->assertFalse($entity->isAttributeChanged('modifiedAt'));

        $updatedDeletedValues = [];
        $entity->set('name', 'Still Live Account');
        $repo->save($entity);

        $this->assertSame(
            [],
            $updatedDeletedValues,
            'R11-F2: Subsequent save() after rolled-back remove() must NOT soft-delete the live row.'
        );
        $this->assertFalse($rows['acc-rm-1']->deleted);
        $this->assertSame('Still Live Account', $rows['acc-rm-1']->name);

        // 2. Deadlock retry on remove() must observe deleted=false on attempt 2 and succeed.
        $beforeRemoveDeletedObserved = [];
        $repo->remove($entity);
        $this->assertSame(3, $afterRemoveCalls);
        $this->assertSame([false, false], $beforeRemoveDeletedObserved);
        $this->assertTrue($rows['acc-rm-1']->deleted);
    }

    public function testDatabaseRepositorySaveRollbackRestoresGeneratedIdAndAuditFields(): void
    {
        $inTx = false;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;

            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static fn (): bool => $inTx);
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('exec')->willReturn(0);

        $queryComposer = $this->createMock(QueryComposer::class);
        $queryComposer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $queryComposer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $queryComposer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');
        $tm = new TransactionManager($pdo, $queryComposer);

        $mapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn([
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'createdAt' => ['type' => Entity::DATETIME],
                    'modifiedAt' => ['type' => Entity::DATETIME],
                    'createdById' => ['type' => Entity::FOREIGN_ID],
                    'modifiedById' => ['type' => Entity::FOREIGN_ID],
                    'modifiedByName' => ['type' => Entity::FOREIGN],
                ],
                'relations' => [],
            ],
        ]);
        $defs = new Defs(new DefsData(new Metadata($metadataDataProvider)));

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($tm);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityFactory = $this->createMock(CoreEntityFactory::class);

        $appMetadata = $this->createMock(AppMetadata::class);
        $appMetadata->method('get')->willReturnCallback(
            static fn (string $path): mixed => $path === 'entityDefs.Account.transactionalSave' ? true : null
        );

        $afterSaveMode = 'throw';
        $deadlockAttempts = 0;
        $hookManager = $this->createMock(HookManager::class);
        $hookManager->method('process')->willReturnCallback(
            static function (string $scope, string $type) use (&$afterSaveMode, &$deadlockAttempts): void {
                if ($type !== 'afterSave') {
                    return;
                }

                if ($afterSaveMode === 'throw') {
                    throw new RuntimeException('Simulated afterSave rollback');
                }

                if ($afterSaveMode === 'deadlockOnce') {
                    $deadlockAttempts++;

                    if ($deadlockAttempts === 1) {
                        throw new DeadlockException('Deadlock on Database::save');
                    }
                }
            }
        );

        $actorUser = $this->createMock(\Espo\Entities\User::class);
        $actorUser->method('getId')->willReturn('actor-user');
        $actorUser->method('getName')->willReturn('Actor User');

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('hasUser')->willReturn(true);
        $appState->method('getUser')->willReturn($actorUser);

        $idCounter = 0;
        $idGenerator = $this->createMock(RecordIdGenerator::class);
        $idGenerator->method('generate')->willReturnCallback(static function () use (&$idCounter): string {
            $idCounter++;

            return 'gen-id-' . $idCounter;
        });

        $systemUser = $this->createMock(SystemUser::class);
        $systemUser->method('getId')->willReturn('system');

        $repo = new DatabaseRepository(
            'Account',
            $entityManager,
            $entityFactory,
            $appMetadata,
            $hookManager,
            $appState,
            $idGenerator,
            $systemUser,
            null,
        );

        $entityDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'createdAt' => ['type' => Entity::DATETIME],
                'modifiedAt' => ['type' => Entity::DATETIME],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'modifiedById' => ['type' => Entity::FOREIGN_ID],
                'modifiedByName' => ['type' => Entity::FOREIGN],
            ],
            'relations' => [],
        ];

        // 1. New entity without ID: rollback must restore hasId()=false and clear createdAt/modifiedAt.
        $newEntity = new BaseEntity('Account', $entityDefs, $entityManager);
        $newEntity->set('name', 'Brand New');

        try {
            $repo->save($newEntity);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected rollback.
        }

        $this->assertTrue($newEntity->isNew());
        $this->assertFalse(
            $newEntity->hasId(),
            'R11-F2: Database::save() rollback must restore new entity hasId() to false.'
        );
        $this->assertFalse(
            $newEntity->has('createdAt'),
            'R11-F2: Database::save() rollback must revert prepareSave createdAt.'
        );
        $this->assertFalse(
            $newEntity->has('modifiedAt'),
            'R11-F2: Database::save() rollback must revert prepareSave modifiedAt.'
        );

        // 2. Existing entity: rollback must not leak dirty modifiedAt/modifiedById/modifiedByName.
        $existing = new BaseEntity('Account', $entityDefs, $entityManager);
        $existing->set([
            'id' => 'acc-existing-1',
            'name' => 'Original',
            'modifiedAt' => '2025-01-01 00:00:00',
            'modifiedById' => 'orig-user',
            'modifiedByName' => 'Orig User',
        ]);
        $existing->setAsFetched();
        $existing->set('name', 'Changed');

        try {
            $repo->save($existing);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected rollback.
        }

        $this->assertSame('2025-01-01 00:00:00', $existing->get('modifiedAt'));
        $this->assertFalse(
            $existing->isAttributeChanged('modifiedAt'),
            'R11-F2: Database::save() rollback must not leak dirty modifiedAt on existing entity.'
        );
        $this->assertSame('orig-user', $existing->get('modifiedById'));
        $this->assertFalse($existing->isAttributeChanged('modifiedById'));

        // 3. Deadlock retry on Database::save() for new entity must regenerate ID cleanly inside retry.
        $afterSaveMode = 'deadlockOnce';
        $retryEntity = new BaseEntity('Account', $entityDefs, $entityManager);
        $retryEntity->set('name', 'Retry New');

        $repo->save($retryEntity);

        $this->assertSame(2, $deadlockAttempts);
        $this->assertFalse($retryEntity->isNew());
        $this->assertTrue($retryEntity->hasId());
        $this->assertSame('gen-id-3', $retryEntity->getId());
    }

    public function testSaveSetRelationHasOneRollbackRestoresRelatedEntityState(): void
    {
        $inTx = false;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;

            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static fn (): bool => $inTx);
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('exec')->willReturn(0);

        $queryComposer = $this->createMock(QueryComposer::class);
        $queryComposer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $queryComposer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $queryComposer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');
        $tm = new TransactionManager($pdo, $queryComposer);

        $mapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();
        $mapper->method('relate')->willReturn(true);

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn([
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'profileId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [
                    'profile' => [
                        'type' => Entity::HAS_ONE,
                        'entity' => 'Profile',
                        'foreignKey' => 'accountId',
                        'foreign' => 'account',
                    ],
                ],
            ],
            'Profile' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                ],
                'relations' => [
                    'account' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Account',
                        'key' => 'accountId',
                        'foreign' => 'profile',
                    ],
                ],
            ],
        ]);
        $defs = new Defs(new DefsData(new Metadata($metadataDataProvider)));

        $profileSelectBuilder = $this->getMockBuilder(\Espo\ORM\Repository\RDBSelectBuilder::class)
            ->disableOriginalConstructor()
            ->getMock();
        $profileSelectBuilder->method('findOne')->willReturn(null);

        $profileRepo = $this->getMockBuilder(RDBRepository::class)
            ->disableOriginalConstructor()
            ->getMock();
        $profileRepo->method('where')->willReturn($profileSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($tm);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getRDBRepository')->with('Profile')->willReturn($profileRepo);

        $entityFactory = $this->createMock(EntityFactory::class);
        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('afterSave')->willThrowException(new RuntimeException('Rollback after hasOne'));

        $relationsMap = new RelationsMap();
        $repo = new class ('Account', $entityManager, $entityFactory, $hookMediator, $relationsMap) extends RDBRepository {
            public function __construct(
                string $entityType,
                EntityManager $entityManager,
                EntityFactory $entityFactory,
                HookMediator $hookMediator,
                RelationsMap $relationsMap,
            ) {
                parent::__construct($entityType, $entityManager, $entityFactory, $hookMediator, $relationsMap);
                $this->transactionalSave = true;
            }
        };

        $account = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'profileId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [
                'profile' => [
                    'type' => Entity::HAS_ONE,
                    'entity' => 'Profile',
                    'foreignKey' => 'accountId',
                    'foreign' => 'account',
                ],
            ],
        ], $entityManager);
        $account->set(['id' => 'acc-new', 'name' => 'New Account']);

        $profile = new BaseEntity('Profile', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                    'key' => 'accountId',
                    'foreign' => 'profile',
                ],
            ],
        ], $entityManager);
        $profile->set([
            'id' => 'prof-1',
            'accountId' => 'acc-old',
            'accountName' => 'Old Account',
        ]);
        $profile->setAsFetched();

        $relations = new RDBRelations($entityManager);
        $relations->setEntity($account);
        $relations->set('profile', $profile);
        $relationsMap->set($account, $relations);

        try {
            $repo->save($account);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected rollback.
        }

        $this->assertSame(
            'acc-old',
            $profile->get('accountId'),
            'R11-F2: Rolled-back saveSetRelationHasOne() must restore related entity accountId.'
        );
        $this->assertSame('acc-old', $profile->getFetched('accountId'));
        $this->assertSame('Old Account', $profile->get('accountName'));
    }

    public function testRdbRelationBelongsToAndBelongsToParentRollbackRestoresEntityState(): void
    {
        $inTx = false;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;

            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static fn (): bool => $inTx);
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('exec')->willReturn(0);

        $queryComposer = $this->createMock(QueryComposer::class);
        $queryComposer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $queryComposer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $queryComposer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');
        $tm = new TransactionManager($pdo, $queryComposer);

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn([
            'Task' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                ],
                'relations' => [
                    'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId'],
                    'parent' => ['type' => Entity::BELONGS_TO_PARENT],
                ],
            ],
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                ],
                'relations' => [],
            ],
        ]);
        $ormMetadata = new Metadata($metadataDataProvider);
        $defs = new Defs(new DefsData($ormMetadata));

        $affectedStatement = $this->createMock(\PDOStatement::class);
        $affectedStatement->method('rowCount')->willReturn(1);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($affectedStatement);
        $mapper = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $queryExecutor,
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($tm);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getDefs')->willReturn($defs);

        $task = new BaseEntity('Task', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::FOREIGN_TYPE],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId'],
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
            ],
        ], $entityManager);
        $task->set([
            'id' => 'task-1',
            'accountId' => 'acc-orig',
            'parentId' => 'acc-orig',
            'parentType' => 'Account',
        ]);
        $task->setAsFetched();

        $newAccount = new BaseEntity('Account', [
            'attributes' => ['id' => ['type' => Entity::ID]],
            'relations' => [],
        ], $entityManager);
        $newAccount->set('id', 'acc-new');
        $newAccount->setAsFetched();

        $origAccount = new BaseEntity('Account', [
            'attributes' => ['id' => ['type' => Entity::ID]],
            'relations' => [],
        ], $entityManager);
        $origAccount->set('id', 'acc-orig');
        $origAccount->setAsFetched();

        $hookMediator = $this->createMock(HookMediator::class);

        // 1. Rolled-back BELONGS_TO & BELONGS_TO_PARENT relate() must restore prior IDs & fetched values.
        try {
            $tm->run(static function () use ($entityManager, $task, $newAccount, $hookMediator): void {
                (new RDBRelation($entityManager, $task, 'account', $hookMediator))->relate($newAccount);
                (new RDBRelation($entityManager, $task, 'parent', $hookMediator))->relate($newAccount);

                throw new RuntimeException('Abort relate transaction');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected rollback.
        }

        $this->assertSame('acc-orig', $task->get('accountId'));
        $this->assertSame('acc-orig', $task->getFetched('accountId'));
        $this->assertSame('acc-orig', $task->get('parentId'));
        $this->assertSame('Account', $task->get('parentType'));
        $this->assertSame('acc-orig', $task->getFetched('parentId'));
        $this->assertSame('Account', $task->getFetched('parentType'));

        // 2. Rolled-back BELONGS_TO & BELONGS_TO_PARENT unrelate() must restore prior IDs & fetched values.
        try {
            $tm->run(function () use ($entityManager, $task, $origAccount, $hookMediator): void {
                (new RDBRelation($entityManager, $task, 'account', $hookMediator))->unrelate($origAccount);
                (new RDBRelation($entityManager, $task, 'parent', $hookMediator))->unrelate($origAccount);

                $this->assertNull($task->get('accountId'));
                $this->assertNull($task->get('parentId'));
                $this->assertNull($task->get('parentType'));

                throw new RuntimeException('Abort unrelate transaction');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected rollback.
        }

        $this->assertSame('acc-orig', $task->get('accountId'));
        $this->assertSame('acc-orig', $task->getFetched('accountId'));
        $this->assertSame('acc-orig', $task->get('parentId'));
        $this->assertSame('Account', $task->get('parentType'));
        $this->assertSame('acc-orig', $task->getFetched('parentId'));
        $this->assertSame('Account', $task->getFetched('parentType'));
    }

    public function testBaseMapperRelationSqlFailureDoesNotMutateEntity(): void
    {
        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn([
            'Task' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                ],
                'relations' => [
                    'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId'],
                    'parent' => ['type' => Entity::BELONGS_TO_PARENT],
                ],
            ],
            'Account' => [
                'attributes' => ['id' => ['type' => Entity::ID]],
                'relations' => [],
            ],
        ]);
        $ormMetadata = new Metadata($metadataDataProvider);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willThrowException(new RuntimeException('SQL error'));

        $mapper = new BaseMapper(
            $this->createMock(PDO::class),
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $queryExecutor,
        );

        $task = new BaseEntity('Task', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::FOREIGN_TYPE],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId'],
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
            ],
        ]);
        $task->set([
            'id' => 'task-1',
            'accountId' => 'acc-orig',
            'parentId' => 'acc-orig',
            'parentType' => 'Account',
        ]);
        $task->setAsFetched();

        $other = new BaseEntity('Account', [
            'attributes' => ['id' => ['type' => Entity::ID]],
            'relations' => [],
        ]);
        $other->set('id', 'acc-other');
        $other->setAsFetched();

        foreach (
            [
                static fn () => $mapper->relate($task, 'account', $other),
                static fn () => $mapper->relate($task, 'parent', $other),
                static fn () => $mapper->unrelate($task, 'account', $other),
                static fn () => $mapper->unrelate($task, 'parent', $other),
            ] as $op
        ) {
            try {
                $op();
                $this->fail('Expected RuntimeException');
            } catch (RuntimeException) {
                // Expected SQL error.
            }

            $this->assertSame('acc-orig', $task->get('accountId'));
            $this->assertSame('acc-orig', $task->getFetched('accountId'));
            $this->assertSame('acc-orig', $task->get('parentId'));
            $this->assertSame('Account', $task->get('parentType'));
            $this->assertSame('acc-orig', $task->getFetched('parentId'));
            $this->assertSame('Account', $task->getFetched('parentType'));
        }
    }

    public function testBaseMapperDeleteSqlFailureDoesNotMutateEntityDeleted(): void
    {
        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn([
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
        ]);
        $ormMetadata = new Metadata($metadataDataProvider);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willThrowException(new RuntimeException('Deadlock on delete'));

        $mapper = new BaseMapper(
            $this->createMock(PDO::class),
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $queryExecutor,
        );

        $entity = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL, 'default' => false],
            ],
            'relations' => [],
        ]);
        $entity->set([
            'id' => 'acc-live',
            'name' => 'Live Account',
            'deleted' => false,
        ]);
        $entity->setAsFetched();

        try {
            $mapper->delete($entity);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected SQL failure outside transaction.
        }

        $this->assertFalse(
            $entity->get('deleted'),
            'R11-F2 R2: Failed BaseMapper::delete() outside a transaction must leave deleted=false.'
        );
        $this->assertFalse(
            $entity->isAttributeChanged('deleted'),
            'R11-F2 R2: Failed BaseMapper::delete() outside a transaction must not leave deleted dirty.'
        );
    }

    public function testRollbackInvalidatesRdbRelationsCacheAndRestoresSetDataAcrossRelationHasOneAndRemove(): void
    {
        $inTx = false;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;

            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static fn (): bool => $inTx);
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('exec')->willReturn(0);

        $queryComposer = $this->createMock(QueryComposer::class);
        $queryComposer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $queryComposer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $queryComposer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');
        $tm = new TransactionManager($pdo, $queryComposer);

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn([
            'Task' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [
                    'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId'],
                ],
            ],
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'profileId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [
                    'profile' => [
                        'type' => Entity::HAS_ONE,
                        'entity' => 'Profile',
                        'foreignKey' => 'accountId',
                        'foreign' => 'account',
                    ],
                ],
            ],
            'Profile' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                ],
                'relations' => [
                    'account' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Account',
                        'key' => 'accountId',
                        'foreign' => 'profile',
                    ],
                ],
            ],
        ]);
        $ormMetadata = new Metadata($metadataDataProvider);
        $defs = new Defs(new DefsData($ormMetadata));

        $affectedStatement = $this->createMock(\PDOStatement::class);
        $affectedStatement->method('rowCount')->willReturn(1);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($affectedStatement);
        $mapper = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $queryExecutor,
        );

        $profileSelectBuilder = $this->getMockBuilder(\Espo\ORM\Repository\RDBSelectBuilder::class)
            ->disableOriginalConstructor()
            ->getMock();
        $profileSelectBuilder->method('findOne')->willReturn(null);

        $profileRepo = $this->getMockBuilder(RDBRepository::class)
            ->disableOriginalConstructor()
            ->getMock();
        $profileRepo->method('where')->willReturn($profileSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($tm);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getRDBRepository')->with('Profile')->willReturn($profileRepo);

        $dataProp = new \ReflectionProperty(RDBRelations::class, 'data');

        // 1. RDBRelation::relate() rollback must invalidate cached loaded relation & restore staged setData.
        $taskRelations = new RDBRelations($entityManager);
        $task = new BaseEntity('Task', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId'],
            ],
        ], $entityManager, null, $taskRelations);
        $taskRelations->setEntity($task);
        $task->set(['id' => 'task-rel-1', 'accountId' => 'acc-orig']);
        $task->setAsFetched();

        $stagedAccount = new BaseEntity('Account', ['attributes' => ['id' => ['type' => Entity::ID]], 'relations' => []]);
        $stagedAccount->set('id', 'acc-staged');
        $stagedAccount->setAsFetched();
        $taskRelations->set('account', $stagedAccount);

        $newAccount = new BaseEntity('Account', ['attributes' => ['id' => ['type' => Entity::ID]], 'relations' => []]);
        $newAccount->set('id', 'acc-new');
        $newAccount->setAsFetched();

        $hookMediator = $this->createMock(HookMediator::class);

        try {
            $tm->run(static function () use ($entityManager, $task, $newAccount, $hookMediator, $taskRelations): void {
                (new RDBRelation($entityManager, $task, 'account', $hookMediator))->relate($newAccount);
                // Simulate afterRelate hook caching the newly related account.
                $taskRelations->setLoaded('account', $newAccount);

                throw new RuntimeException('Abort relate tx');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected rollback.
        }

        $this->assertSame('acc-staged', $task->get('accountId'));
        $this->assertSame('acc-orig', $task->getFetched('accountId'));
        $this->assertArrayNotHasKey(
            'account',
            $dataProp->getValue($taskRelations),
            'R11-F2 R2: Rolled-back RDBRelation::relate() must invalidate cached loaded relation.'
        );
        $this->assertTrue(
            $taskRelations->isSet('account'),
            'R11-F2 R2: Rolled-back RDBRelation::relate() must restore prior staged setData.'
        );
        $this->assertSame($stagedAccount, $taskRelations->getSet('account'));

        // 2. saveSetRelationHasOne() rollback must invalidate cached loaded relation on $related ($profile).
        $profileRelations = new RDBRelations($entityManager);
        $profile = new BaseEntity('Profile', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                    'key' => 'accountId',
                    'foreign' => 'profile',
                ],
            ],
        ], $entityManager, null, $profileRelations);
        $profileRelations->setEntity($profile);
        $profile->set(['id' => 'prof-r2', 'accountId' => 'acc-old', 'accountName' => 'Old Account']);
        $profile->setAsFetched();

        $accountRelations = new RDBRelations($entityManager);
        $account = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL, 'default' => false],
                'profileId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [
                'profile' => [
                    'type' => Entity::HAS_ONE,
                    'entity' => 'Profile',
                    'foreignKey' => 'accountId',
                    'foreign' => 'account',
                ],
            ],
        ], $entityManager, null, $accountRelations);
        $accountRelations->setEntity($account);
        $account->set(['id' => 'acc-hasone-new', 'name' => 'New Account', 'deleted' => false]);

        $relationsMap = new RelationsMap();
        $accountRelations->set('profile', $profile);
        $relationsMap->set($account, $accountRelations);
        $relationsMap->set($profile, $profileRelations);

        $saveMapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();
        $saveMapper->method('relate')->willReturn(true);

        $emSave = $this->createMock(EntityManager::class);
        $emSave->method('getTransactionManager')->willReturn($tm);
        $emSave->method('getMapper')->willReturn($saveMapper);
        $emSave->method('getDefs')->willReturn($defs);
        $emSave->method('getRDBRepository')->with('Profile')->willReturn($profileRepo);

        $failAfterSaveHook = $this->createMock(HookMediator::class);
        $failAfterSaveHook->method('afterSave')->willReturnCallback(
            static function () use ($profileRelations, $account): void {
                $profileRelations->setLoaded('account', $account);

                throw new RuntimeException('Abort saveSetRelationHasOne');
            }
        );
        $failAfterSaveHook->method('afterRemove')->willReturnCallback(
            static function () use ($accountRelations, $profile): void {
                $accountRelations->setLoaded('profile', null);

                throw new RuntimeException('Abort removeInternal');
            }
        );

        $repo = new class ('Account', $emSave, $this->createMock(EntityFactory::class), $failAfterSaveHook, $relationsMap) extends RDBRepository {
            public function __construct(
                string $entityType,
                EntityManager $entityManager,
                EntityFactory $entityFactory,
                HookMediator $hookMediator,
                RelationsMap $relationsMap,
            ) {
                parent::__construct($entityType, $entityManager, $entityFactory, $hookMediator, $relationsMap);
                $this->transactionalSave = true;
            }
        };

        try {
            $repo->save($account);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected rollback.
        }

        $this->assertSame('acc-old', $profile->get('accountId'));
        $this->assertArrayNotHasKey(
            'account',
            $dataProp->getValue($profileRelations),
            'R11-F2 R2: Rolled-back saveSetRelationHasOne() must invalidate cached loaded relation on $related.'
        );

        // 3. removeInternal() rollback must invalidate cached loaded relation on $account.
        $account->setAsFetched();

        try {
            $repo->remove($account);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected rollback.
        }

        $this->assertFalse($account->get('deleted'));
        $this->assertArrayNotHasKey(
            'profile',
            $dataProp->getValue($accountRelations),
            'R11-F2 R2: Rolled-back removeInternal() must invalidate cached loaded relations.'
        );
    }

    /**
     * @return array{0: PDO, 1: TransactionManager}
     */
    private function createTransactionalPdoAndManager(): array
    {
        $inTx = false;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;

            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static fn (): bool => $inTx);
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('exec')->willReturn(0);

        $queryComposer = $this->createMock(QueryComposer::class);
        $queryComposer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $queryComposer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $queryComposer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');

        return [$pdo, new TransactionManager($pdo, $queryComposer)];
    }

    public function testR13F1LateAfterSaveAndRemoveDeferUntilOutermostCommitAndSkipRollbackOrRetry(): void
    {
        [$pdo, $tm] = $this->createTransactionalPdoAndManager();
        $mapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getMapper')->willReturn($mapper);

        $events = [];

        $makeRepo = function (bool $transactional) use ($em, &$events, $tm): RDBRepository {
            return new class ('Account', $em, $this->createMock(EntityFactory::class), $transactional, $events, $tm) extends RDBRepository {
                /** @var list<string> */
                private array $eventsRef;

                /**
                 * @param list<string> $events
                 */
                public function __construct(
                    string $entityType,
                    EntityManager $entityManager,
                    EntityFactory $entityFactory,
                    bool $transactional,
                    array &$events,
                    private TransactionManager $tmRef,
                ) {
                    parent::__construct($entityType, $entityManager, $entityFactory);
                    $this->transactionalSave = $transactional;
                    $this->eventsRef = &$events;
                }

                protected function lateAfterSave(Entity $entity, array $options): void
                {
                    $ctx = $options[SaveContext::NAME] ?? null;
                    $isNew = $ctx instanceof SaveContext ? ($ctx->isNew() ? 'new' : 'old') : 'none';
                    $this->eventsRef[] = sprintf(
                        'lateAfterSave(%s,started=%s,isNew=%s)',
                        $entity->getId(),
                        $this->tmRef->isStarted() ? 'true' : 'false',
                        $isNew
                    );
                }

                protected function lateAfterRemove(Entity $entity, array $options): void
                {
                    $this->eventsRef[] = sprintf(
                        'lateAfterRemove(%s,started=%s)',
                        $entity->getId(),
                        $this->tmRef->isStarted() ? 'true' : 'false'
                    );
                }
            };
        };

        foreach ([false, true] as $txFlag) {
            $events = [];
            $repo = $makeRepo($txFlag);

            $entity = new BaseEntity('Account', [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
                'relations' => [],
            ]);
            $entity->set(['id' => 'acc-rb', 'name' => 'Rollback', 'deleted' => false]);

            // 1. Rolled-back outer transaction must fire 0 lateAfterSave / lateAfterRemove hooks.
            try {
                $tm->run(static function () use ($repo, $entity): void {
                    $repo->save($entity);
                    $repo->remove($entity);

                    throw new RuntimeException('Force rollback');
                });
                $this->fail('Expected RuntimeException');
            } catch (RuntimeException) {
                // Expected.
            }

            $this->assertSame(
                [],
                $events,
                "R13-F1 (transactionalSave=" . ($txFlag ? 'true' : 'false') . "): lateAfterSave/lateAfterRemove must NOT fire when outer tx rolls back."
            );

            // 2. Deadlock retry (attempt 1 fails with SQLSTATE 40001, attempt 2 commits) must fire late hooks ONCE post-commit.
            $events = [];
            $attempts = 0;

            $tm->run(function () use (&$attempts, $repo, $entity, &$events): void {
                $attempts++;
                $repo->save($entity);

                $this->assertSame([], $events, 'R13-F1: lateAfterSave must NOT fire synchronously while outer tx is active.');

                if ($attempts === 1) {
                    throw new DeadlockException('Deadlock found when trying to get lock');
                }
            });

            $this->assertSame(2, $attempts);
            $this->assertSame(
                ['lateAfterSave(acc-rb,started=false,isNew=new)'],
                $events,
                'R13-F1: lateAfterSave must fire exactly once after outermost commit with isStarted() === false.'
            );
        }

        // 3. BC control: standalone non-transactional save/remove executes late hooks synchronously.
        $events = [];
        $nonTxRepo = $makeRepo(false);
        $solo = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'deleted' => ['type' => Entity::BOOL, 'default' => false],
            ],
            'relations' => [],
        ]);
        $solo->set(['id' => 'acc-solo', 'deleted' => false]);
        $nonTxRepo->save($solo);
        $nonTxRepo->remove($solo);
        $this->assertSame(
            [
                'lateAfterSave(acc-solo,started=false,isNew=new)',
                'lateAfterRemove(acc-solo,started=false)',
            ],
            $events,
            'R13-F1 BC: Standalone non-transactional save/remove must fire late hooks immediately.'
        );
    }

    public function testQa0213NonTransactionalRemoveAndSaveFailureRestorePreWriteStateOnly(): void
    {
        [$pdo, $tm] = $this->createTransactionalPdoAndManager();

        $failDelete = true;
        $failInsert = true;
        $failAfterSave = false;
        $failAfterRemove = false;

        $mapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();
        $mapper->method('delete')->willReturnCallback(static function (Entity $entity) use (&$failDelete): void {
            if ($failDelete) {
                throw new PDOException('Lock wait timeout on DELETE');
            }
            $entity->set('deleted', true);
        });
        $mapper->method('insert')->willReturnCallback(static function () use (&$failInsert): void {
            if ($failInsert) {
                throw new PDOException('Lock wait timeout on INSERT');
            }
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getMapper')->willReturn($mapper);

        $hookMediator = $this->createMock(HookMediator::class);
        $hookMediator->method('beforeRemove')->willReturnCallback(static function (Entity $entity): void {
            // Simulates DeleteId::beforeRemove() + Database::beforeRemove().
            $entity->set('deleteId', 'del-dirty-999');
            $entity->set('modifiedAt', '2026-12-02 04:00:00');
        });
        $hookMediator->method('beforeSave')->willReturnCallback(static function (Entity $entity): void {
            $entity->set('versionNumber', 2);
        });
        $hookMediator->method('afterSave')->willReturnCallback(static function () use (&$failAfterSave): void {
            if ($failAfterSave) {
                throw new RuntimeException('Post-commit afterSave failure');
            }
        });
        $hookMediator->method('afterRemove')->willReturnCallback(static function () use (&$failAfterRemove): void {
            if ($failAfterRemove) {
                throw new RuntimeException('Post-commit afterRemove failure');
            }
        });

        $repo = new class ('User', $em, $this->createMock(EntityFactory::class), $hookMediator) extends RDBRepository {
            protected function prepareSave(Entity $entity, array $options = []): void
            {
                if ($entity->isNew() && !$entity->hasId()) {
                    $entity->set('id', 'gen-id-1');
                    $entity->set('createdAt', '2026-12-02 04:00:00');
                }
            }
        };

        // 1. Non-transactional remove() failing in BaseMapper::delete() must revert dirty deleteId & modifiedAt.
        $user = new BaseEntity('User', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'userName' => ['type' => Entity::VARCHAR],
                'deleteId' => ['type' => Entity::VARCHAR, 'default' => '0'],
                'modifiedAt' => ['type' => Entity::DATETIME],
                'deleted' => ['type' => Entity::BOOL, 'default' => false],
            ],
            'relations' => [],
        ]);
        $user->set([
            'id' => 'usr-1',
            'userName' => 'alice',
            'deleteId' => '0',
            'modifiedAt' => '2026-01-01 00:00:00',
            'deleted' => false,
        ]);
        $user->setAsFetched();

        try {
            $repo->remove($user);
            $this->fail('Expected PDOException');
        } catch (PDOException) {
            // Expected.
        }

        $this->assertSame('0', $user->get('deleteId'), 'QA 02:13 HIGH: Failed non-tx remove() must revert dirty deleteId to 0.');
        $this->assertFalse($user->isAttributeChanged('deleteId'), 'QA 02:13 HIGH: deleteId must not remain dirty after failed non-tx remove().');
        $this->assertSame('2026-01-01 00:00:00', $user->get('modifiedAt'));
        $this->assertFalse($user->get('deleted'));

        // 2. Non-transactional save() failing in insert() must revert prepareSave() ID/createdAt & beforeSave() versionNumber.
        $newUser = new BaseEntity('User', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'userName' => ['type' => Entity::VARCHAR],
                'createdAt' => ['type' => Entity::DATETIME],
                'versionNumber' => ['type' => Entity::INT],
            ],
            'relations' => [],
        ]);
        $newUser->set('userName', 'bob');
        $saveCtx = new SaveContext();

        try {
            $repo->save($newUser, [SaveContext::NAME => $saveCtx]);
            $this->fail('Expected PDOException');
        } catch (PDOException) {
            // Expected.
        }

        $this->assertFalse($newUser->hasId(), 'QA 02:13 HIGH: Failed non-tx insert must revert generated ID.');
        $this->assertTrue($newUser->isNew());
        $this->assertNull($newUser->get('createdAt'));
        $this->assertNull($newUser->get('versionNumber'));
        $this->assertSame('bob', $newUser->get('userName'));

        // 3. Negative control: when DB write succeeded outside tx and afterSave()/afterRemove() throws, do NOT falsely revert committed state.
        $failInsert = false;
        $failAfterSave = true;
        try {
            $repo->save($newUser);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected.
        }
        $this->assertTrue($newUser->hasId(), 'Non-tx post-insert afterSave() failure must NOT revert already-committed ID.');
        $this->assertTrue($newUser->isSaved());

        $failDelete = false;
        $failAfterRemove = true;
        try {
            $repo->remove($user);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected.
        }
        $this->assertTrue($user->get('deleted'), 'Non-tx post-delete afterRemove() failure must NOT revert already-committed deleted=true.');
        $this->assertSame('del-dirty-999', $user->get('deleteId'));
    }

    public function testQa0213RelationCacheInvalidationAndZeroRowMutationGuards(): void
    {
        [$pdo, $tm] = $this->createTransactionalPdoAndManager();

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn([
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
                'relations' => [
                    'teams' => [
                        'type' => Entity::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                        'key' => 'id',
                        'foreignKey' => 'id',
                        'midKeys' => ['entityId', 'teamId'],
                    ],
                    'profile' => [
                        'type' => Entity::HAS_ONE,
                        'entity' => 'Profile',
                        'foreignKey' => 'accountId',
                        'foreign' => 'account',
                    ],
                ],
            ],
            'Team' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
                'relations' => [
                    'accounts' => [
                        'type' => Entity::MANY_MANY,
                        'entity' => 'Account',
                        'relationName' => 'entityTeam',
                        'key' => 'id',
                        'foreignKey' => 'id',
                        'midKeys' => ['teamId', 'entityId'],
                    ],
                ],
            ],
            'Task' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
                'relations' => [
                    'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId'],
                    'parent' => ['type' => Entity::BELONGS_TO_PARENT],
                ],
            ],
            'Profile' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
                'relations' => [
                    'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId', 'foreign' => 'profile'],
                ],
            ],
        ]);
        $ormMetadata = new Metadata($metadataDataProvider);
        $defs = new Defs(new DefsData($ormMetadata));

        // 1. BaseMapper::removeRelation() 0-row guard for BELONGS_TO & BELONGS_TO_PARENT (when !$all).
        $zeroStmt = $this->createMock(\PDOStatement::class);
        $zeroStmt->method('rowCount')->willReturn(0);
        $zeroStmt->method('fetch')->willReturn(['value' => 1]);
        $zeroExec = $this->createMock(QueryExecutor::class);
        $zeroExec->method('execute')->willReturn($zeroStmt);

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (string $type): BaseEntity => new BaseEntity($type, $ormMetadata->get($type) ?? [])
        );

        $relationsMap = new RelationsMap();
        $mapper = new BaseMapper(
            $pdo,
            $entityFactory,
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $zeroExec,
            $tm,
            $relationsMap,
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getDefs')->willReturn($defs);

        $task = new BaseEntity('Task', $ormMetadata->get('Task'), $em);
        $task->set(['id' => 't1', 'accountId' => 'acc-real', 'parentId' => 'acc-real', 'parentType' => 'Account']);
        $task->setAsFetched();

        $wrongAccount = new BaseEntity('Account', $ormMetadata->get('Account'), $em);
        $wrongAccount->set('id', 'acc-wrong');
        $wrongAccount->setAsFetched();

        $mapper->unrelate($task, 'account', $wrongAccount);
        $mapper->unrelate($task, 'parent', $wrongAccount);

        $this->assertSame('acc-real', $task->get('accountId'), 'QA 02:13: 0-row unrelate() must NOT clear BELONGS_TO FK.');
        $this->assertSame('acc-real', $task->getFetched('accountId'));
        $this->assertSame('acc-real', $task->get('parentId'), 'QA 02:13: 0-row unrelate() must NOT clear BELONGS_TO_PARENT FK.');
        $this->assertSame('Account', $task->get('parentType'));

        // 2. BaseMapper::addRelation() HAS_ONE returns false when query2 hits 0 rows, and saveSetRelationHasOne() leaves $related untouched.
        $profile = new BaseEntity('Profile', $ormMetadata->get('Profile'), $em);
        $profile->set(['id' => 'prof-gone', 'accountId' => 'acc-old', 'accountName' => 'Old Name']);
        $profile->setAsFetched();

        $account = new BaseEntity('Account', $ormMetadata->get('Account'), $em);
        $account->set('id', 'acc-1');
        $account->setAsFetched();

        $this->assertFalse(
            $mapper->relate($account, 'profile', $profile),
            'QA 02:13: BaseMapper::relate() HAS_ONE must return false when query2 updates 0 rows.'
        );

        $accountRel = new RDBRelations($em);
        $accountWithRel = new BaseEntity('Account', $ormMetadata->get('Account'), $em, null, $accountRel);
        $accountRel->setEntity($accountWithRel);
        $accountWithRel->set(['id' => 'acc-new', 'deleted' => false]);
        $accountRel->set('profile', $profile);
        $relationsMap->set($accountWithRel, $accountRel);

        $profileRepo = $this->createMock(RDBRepository::class);
        $profileSb = $this->createMock(\Espo\ORM\Repository\RDBSelectBuilder::class);
        $profileSb->method('where')->willReturnSelf();
        $profileSb->method('findOne')->willReturn(null);
        $profileRepo->method('where')->willReturn($profileSb);

        $emHasOne = $this->createMock(EntityManager::class);
        $emHasOne->method('getTransactionManager')->willReturn($tm);
        $emHasOne->method('getMapper')->willReturn($mapper);
        $emHasOne->method('getDefs')->willReturn($defs);
        $emHasOne->method('getRDBRepository')->with('Profile')->willReturn($profileRepo);

        $repoHasOne = new RDBRepository('Account', $emHasOne, $this->createMock(EntityFactory::class), null, $relationsMap);
        $repoHasOne->save($accountWithRel);

        $this->assertSame('acc-old', $profile->get('accountId'), 'QA 02:13: saveSetRelationHasOne() must leave $related FK untouched when relate() returns false.');
        $this->assertSame('acc-old', $profile->getFetched('accountId'));
        $this->assertSame('Old Name', $profile->get('accountName'));

        // 3. Rolled-back RDBRelation::relate() on MANY_MANY invalidates RDBRelations::$data on BOTH sides,
        //    and rolled-back BaseMapper::unrelateAll() restores BELONGS_TO FK & invalidates cache.
        $dataProp = new ReflectionProperty(RDBRelations::class, 'data');

        $accRel = new RDBRelations($em);
        $acc = new BaseEntity('Account', $ormMetadata->get('Account'), $em, null, $accRel);
        $accRel->setEntity($acc);
        $acc->set('id', 'acc-mm');
        $acc->setAsFetched();
        $relationsMap->set($acc, $accRel);

        $teamRel = new RDBRelations($em);
        $team = new BaseEntity('Team', $ormMetadata->get('Team'), $em, null, $teamRel);
        $teamRel->setEntity($team);
        $team->set('id', 'team-mm');
        $team->setAsFetched();
        $relationsMap->set($team, $teamRel);

        $hookMediator = $this->createMock(HookMediator::class);
        $okMapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();
        $okMapper->method('relate')->willReturn(true);

        $emMm = $this->createMock(EntityManager::class);
        $emMm->method('getTransactionManager')->willReturn($tm);
        $emMm->method('getMapper')->willReturn($okMapper);
        $emMm->method('getDefs')->willReturn($defs);

        try {
            $tm->run(static function () use ($emMm, $acc, $team, $hookMediator, $relationsMap, $accRel, $teamRel, $dataProp): void {
                (new RDBRelation($emMm, $acc, 'teams', $hookMediator, $relationsMap))->relate($team);
                $dataProp->setValue($accRel, ['teams' => new \Espo\ORM\EntityCollection([$team])]);
                $dataProp->setValue($teamRel, ['accounts' => new \Espo\ORM\EntityCollection([$acc])]);

                throw new RuntimeException('Abort MANY_MANY tx');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame([], $dataProp->getValue($accRel), 'QA 02:13: Rolled-back MANY_MANY relate() must invalidate $entity RDBRelations cache.');
        $this->assertSame([], $dataProp->getValue($teamRel), 'QA 02:13: Rolled-back MANY_MANY relate() must invalidate $foreignEntity RDBRelations cache.');

        // BaseMapper::unrelateAll() inside rolled-back tx must restore BELONGS_TO FK.
        try {
            $tm->run(static function () use ($mapper, $task): void {
                $mapper->unrelateAll($task, 'account');
                throw new RuntimeException('Abort unrelateAll tx');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame('acc-real', $task->get('accountId'), 'QA 02:13: Rolled-back BaseMapper::unrelateAll() must restore BELONGS_TO FK.');
        $this->assertSame('acc-real', $task->getFetched('accountId'));
    }

    public function testR17F1SaveDeadlockRetryAndRollbackPreserveLifoWhenBeforeSaveRegistersInnerCallback(): void
    {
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
        $insertAttempt = 0;
        $mapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();
        $mapper->method('insert')->willReturnCallback(static function () use (&$insertAttempt): bool {
            $insertAttempt++;
            if ($insertAttempt === 1) {
                throw new DeadlockException('Deadlock during insert');
            }

            return true;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getMapper')->willReturn($mapper);

        $attempt = 0;
        $seenAtPrepareSave = [];

        $repo = new class ('Account', $em, $this->createMock(EntityFactory::class), $tm, $attempt, $seenAtPrepareSave) extends RDBRepository {
            protected bool $transactionalSave = true;

            /** @param array<int, array{id: mixed, modifiedAt: mixed}> $seen */
            public function __construct(
                string $entityType,
                EntityManager $em,
                EntityFactory $ef,
                private TransactionManager $tmRef,
                private int &$attemptRef,
                private array &$seenRef,
            ) {
                parent::__construct($entityType, $em, $ef);
            }

            protected function prepareSave(Entity $entity, array $options = []): void
            {
                $this->attemptRef++;
                $this->seenRef[] = [
                    'id' => $entity->has('id') ? $entity->get('id') : null,
                    'modifiedAt' => $entity->has('modifiedAt') ? $entity->get('modifiedAt') : null,
                ];
                $entity->set('id', 'gen-id-attempt-' . $this->attemptRef);
                $entity->set('modifiedAt', '2026-12-02 00:00:0' . $this->attemptRef);
            }

            protected function beforeSave(Entity $entity, array $options = []): void
            {
                // Simulate an inner ORM operation (e.g. relate/unrelate/nested save) capturing post-prepareSave state S1.
                if ($entity instanceof BaseEntity) {
                    $dirtySnapshot = $entity->captureSaveState();
                    $this->tmRef->addAfterRollbackCallback(static function () use ($entity, $dirtySnapshot): void {
                        $entity->restoreSaveState($dirtySnapshot);
                    });
                }
            }
        };

        $entityDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'modifiedAt' => ['type' => Entity::DATETIME],
            ],
            'relations' => [],
        ];

        // 1. Deadlock retry on insert() must unwind CB1 then CB0 (LIFO) so Attempt 2 starts from clean S0.
        $entity = new BaseEntity('Account', $entityDefs, $em);
        $entity->set('name', 'Acme');
        $repo->save($entity);

        $this->assertSame(2, $attempt);
        $this->assertSame(
            [
                ['id' => null, 'modifiedAt' => null],
                ['id' => null, 'modifiedAt' => null],
            ],
            $seenAtPrepareSave,
            'R17-F1: Deadlock retry Attempt 2 must see clean pre-save S0, not Attempt 1 dirty state S1 restored by CB1.'
        );
        $this->assertSame('gen-id-attempt-2', $entity->getId());

        // 2. Non-retryable throw in beforeSave inside outer tx must still leave clean S0 after rollback.
        $throwingRepo = new class ('Account', $em, $this->createMock(EntityFactory::class), $tm) extends RDBRepository {
            public function __construct(
                string $entityType,
                EntityManager $em,
                EntityFactory $ef,
                private TransactionManager $tmRef,
            ) {
                parent::__construct($entityType, $em, $ef);
            }

            protected function prepareSave(Entity $entity, array $options = []): void
            {
                $entity->set('id', 'leaked-id-on-rollback');
                $entity->set('modifiedAt', '2026-12-02 01:02:03');
            }

            protected function beforeSave(Entity $entity, array $options = []): void
            {
                if ($entity instanceof BaseEntity) {
                    $dirtySnapshot = $entity->captureSaveState();
                    $this->tmRef->addAfterRollbackCallback(static function () use ($entity, $dirtySnapshot): void {
                        $entity->restoreSaveState($dirtySnapshot);
                    });
                }

                throw new RuntimeException('Validation failed in beforeSave');
            }
        };

        $entity2 = new BaseEntity('Account', $entityDefs, $em);
        $entity2->set('name', 'Beta');

        try {
            $tm->run(static function () use ($throwingRepo, $entity2): void {
                $throwingRepo->save($entity2);
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertFalse($entity2->has('id'), 'R17-F1: Rolled-back transactional save must not leak generated ID from CB1.');
        $this->assertFalse($entity2->has('modifiedAt'), 'R17-F1: Rolled-back transactional save must not leak modifiedAt from CB1.');

        // 3. Caller catches beforeSave error inside active tx and commits outer tx => immediate S0 restoration still works.
        $entity3 = new BaseEntity('Account', $entityDefs, $em);
        $entity3->set('name', 'Gamma');
        $tm->run(static function () use ($throwingRepo, $entity3): void {
            try {
                $throwingRepo->save($entity3);
            } catch (RuntimeException) {
                // Caller catches without rolling back outer tx.
            }
        });
        $this->assertFalse($entity3->has('id'), 'R17-F1: Caught pre-write failure inside active tx must still restore S0 immediately.');
        $this->assertFalse($entity3->has('modifiedAt'));
    }

    public function testR17F1RemoveRollbackPreservesLifoWhenBeforeRemoveRegistersInnerCallback(): void
    {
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
        $mapper->method('delete')->willThrowException(new RuntimeException('SQL delete failure'));

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getMapper')->willReturn($mapper);

        $repo = new class ('User', $em, $this->createMock(EntityFactory::class), $tm) extends RDBRepository {
            public function __construct(
                string $entityType,
                EntityManager $em,
                EntityFactory $ef,
                private TransactionManager $tmRef,
            ) {
                parent::__construct($entityType, $em, $ef);
            }

            protected function beforeRemove(Entity $entity, array $options = []): void
            {
                $entity->set('deleteId', 'dirty-del-id');
                $entity->set('modifiedAt', '2026-12-02 09:09:09');

                if ($entity instanceof BaseEntity) {
                    $dirtySnapshot = $entity->captureSaveState();
                    $this->tmRef->addAfterRollbackCallback(static function () use ($entity, $dirtySnapshot): void {
                        $entity->restoreSaveState($dirtySnapshot);
                    });
                }
            }
        };

        $entity = new BaseEntity('User', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'deleteId' => ['type' => Entity::VARCHAR],
                'modifiedAt' => ['type' => Entity::DATETIME],
            ],
            'relations' => [],
        ], $em);
        $entity->set(['id' => 'u1', 'deleteId' => '0', 'modifiedAt' => '2026-12-01 00:00:00']);
        $entity->setAsFetched();

        try {
            $tm->run(static function () use ($repo, $entity): void {
                $repo->remove($entity);
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame('0', $entity->get('deleteId'), 'R17-F1: Rolled-back transactional remove must restore clean deleteId=0, not dirty CB1 state.');
        $this->assertSame('2026-12-01 00:00:00', $entity->get('modifiedAt'));
    }

    public function testR19F2HasOneRelateRollsBackUnbindOnZeroRowTargetAndHandlesAlreadyLinkedAndRevertsStaleFk(): void
    {
        $ormMetadata = new Metadata(new class implements MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Account' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'name' => ['type' => Entity::VARCHAR],
                            'profileId' => ['type' => Entity::FOREIGN_ID],
                            'profileName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'profile' => [
                                'type' => Entity::HAS_ONE,
                                'entity' => 'Profile',
                                'foreignKey' => 'accountId',
                                'foreign' => 'account',
                            ],
                        ],
                    ],
                    'Profile' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'name' => ['type' => Entity::VARCHAR],
                            'accountId' => ['type' => Entity::FOREIGN_ID],
                            'accountName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'account' => [
                                'type' => Entity::BELONGS_TO,
                                'entity' => 'Account',
                                'key' => 'accountId',
                                'foreign' => 'profile',
                            ],
                        ],
                    ],
                ];
            }
        });
        $defs = new Defs(new DefsData($ormMetadata));

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (string $type): BaseEntity => new BaseEntity($type, $ormMetadata->get($type) ?? [])
        );

        // Part A: Concurrent delete race (SELECT sees row with different FK -> query1 unbinds -> query2 returns 0 rows).
        // Must roll back tx/savepoint so query1 unbind is undone, include id!=targetId in query1, and return false.
        $txEvents = [];
        $pdo = $this->createMock(PDO::class);
        $inTx = false;
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx, &$txEvents): bool {
            $inTx = true;
            $txEvents[] = 'begin';
            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx, &$txEvents): bool {
            $inTx = false;
            $txEvents[] = 'rollback';
            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx, &$txEvents): bool {
            $inTx = false;
            $txEvents[] = 'commit';
            return true;
        });

        $tm = new TransactionManager($pdo, $this->createMock(QueryComposer::class));
        $capturedUpdates = [];
        $execRace = $this->createMock(QueryExecutor::class);
        $execRace->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $query) use (&$capturedUpdates): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($query instanceof \Espo\ORM\Query\Select) {
                    $raw = $query->getRaw();
                    if (($raw['from'] ?? null) === 'Account') {
                        $stmt->method('fetch')->willReturn(['id' => 'acc-1']);
                    } else {
                        $stmt->method('fetch')->willReturn(['id' => 'prof-race', 'accountId' => 'acc-other', 'value' => 1]);
                        $stmt->method('fetchAll')->willReturn([['id' => 'prof-race', 'accountId' => 'acc-other']]);
                    }
                    return $stmt;
                }
                if ($query instanceof \Espo\ORM\Query\Update) {
                    $capturedUpdates[] = $query->getRaw();
                    // First update (unbind) affects 1 row; second update (bind target) hits 0 rows (deleted concurrently).
                    $stmt->method('rowCount')->willReturn(count($capturedUpdates) === 1 ? 1 : 0);
                    return $stmt;
                }
                return $stmt;
            }
        );

        $relationsMap = new RelationsMap();
        $mapperRace = new BaseMapper(
            $pdo,
            $entityFactory,
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $execRace,
            $tm,
            $relationsMap,
        );

        $account = new BaseEntity('Account', $ormMetadata->get('Account'));
        $account->set(['id' => 'acc-1', 'name' => 'Acme', 'deleted' => false]);
        $account->setAsFetched();

        $raceProfile = new BaseEntity('Profile', $ormMetadata->get('Profile'));
        $raceProfile->set(['id' => 'prof-race', 'accountId' => 'acc-other', 'deleted' => false]);
        $raceProfile->setAsFetched();

        $this->assertFalse(
            $mapperRace->relate($account, 'profile', $raceProfile),
            'R19-F2: HAS_ONE relate() must return false when target UPDATE hits 0 rows.'
        );
        $this->assertSame(
            ['begin', 'rollback'],
            $txEvents,
            'R19-F2: HAS_ONE relate() must wrap unbind+bind in a tx/savepoint and roll back unbind when query2 hits 0 rows.'
        );
        $this->assertNotEmpty($capturedUpdates);
        $this->assertSame(
            'prof-race',
            $capturedUpdates[0]['whereClause']['id!='] ?? null,
            'R19-F2: HAS_ONE unbind query1 must exclude target id (id!=) to avoid clearing target own FK.'
        );

        // Part B: Already-linked HAS_ONE target must return true (even though MySQL UPDATE would report rowCount=0).
        $txEvents2 = [];
        $pdo2 = $this->createMock(PDO::class);
        $inTx2 = false;
        $pdo2->method('beginTransaction')->willReturnCallback(static function () use (&$inTx2, &$txEvents2): bool {
            $inTx2 = true;
            $txEvents2[] = 'begin';
            return true;
        });
        $pdo2->method('inTransaction')->willReturnCallback(static function () use (&$inTx2): bool {
            return $inTx2;
        });
        $pdo2->method('commit')->willReturnCallback(static function () use (&$inTx2, &$txEvents2): bool {
            $inTx2 = false;
            $txEvents2[] = 'commit';
            return true;
        });
        $pdo2->method('rollBack')->willReturnCallback(static function () use (&$inTx2, &$txEvents2): bool {
            $inTx2 = false;
            $txEvents2[] = 'rollback';
            return true;
        });
        $tm2 = new TransactionManager($pdo2, $this->createMock(QueryComposer::class));
        $updateCount2 = 0;
        $execAlready = $this->createMock(QueryExecutor::class);
        $execAlready->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $query) use (&$updateCount2): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($query instanceof \Espo\ORM\Query\Select) {
                    $raw = $query->getRaw();
                    if (($raw['from'] ?? null) === 'Account') {
                        $stmt->method('fetch')->willReturn(['id' => 'acc-1']);
                    } else {
                        $stmt->method('fetch')->willReturn(['id' => 'prof-same', 'accountId' => 'acc-1', 'value' => 1]);
                        $stmt->method('fetchAll')->willReturn([['id' => 'prof-same', 'accountId' => 'acc-1']]);
                    }
                    return $stmt;
                }
                if ($query instanceof \Espo\ORM\Query\Update) {
                    $updateCount2++;
                    $stmt->method('rowCount')->willReturn(0);
                    return $stmt;
                }
                return $stmt;
            }
        );

        $mapperAlready = new BaseMapper(
            $pdo2,
            $entityFactory,
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $execAlready,
            $tm2,
            new RelationsMap(),
        );
        $sameProfile = new BaseEntity('Profile', $ormMetadata->get('Profile'));
        $sameProfile->set(['id' => 'prof-same', 'accountId' => 'acc-1', 'deleted' => false]);
        $sameProfile->setAsFetched();

        $this->assertTrue(
            $mapperAlready->relate($account, 'profile', $sameProfile),
            'R19-F2: Re-relating an already-linked HAS_ONE target must return true (no MySQL rowCount=0 false-negative).'
        );
        $this->assertSame(['begin', 'commit'], $txEvents2);
        $this->assertSame(1, $updateCount2, 'R19-F2: Already-linked HAS_ONE only runs duplicate cleanup query1, not redundant query2.');

        // Part C: saveSetRelationHasOne() must revert staged $entity FK/Name when relateWithResult() returns false.
        $prevProfile = new BaseEntity('Profile', $ormMetadata->get('Profile'));
        $prevProfile->set(['id' => 'prof-prev', 'name' => 'Real Profile', 'accountId' => 'acc-save']);
        $prevProfile->setAsFetched();

        $ghostProfile = new BaseEntity('Profile', $ormMetadata->get('Profile'));
        $ghostProfile->set(['id' => 'prof-ghost', 'name' => 'Ghost Profile']);

        $profileSb = $this->createMock(\Espo\ORM\Repository\RDBSelectBuilder::class);
        $profileSb->method('where')->willReturnSelf();
        $profileSb->method('findOne')->willReturn($prevProfile);
        $profileRepo = $this->createMock(RDBRepository::class);
        $profileRepo->method('where')->willReturn($profileSb);

        $emSave = $this->createMock(EntityManager::class);
        $emSave->method('getTransactionManager')->willReturn($tm);
        $emSave->method('getMapper')->willReturn($mapperRace);
        $emSave->method('getDefs')->willReturn($defs);
        $emSave->method('getRDBRepository')->with('Profile')->willReturn($profileRepo);

        $accRel = new RDBRelations($emSave);
        $accSave = new BaseEntity('Account', $ormMetadata->get('Account'), $emSave, null, $accRel);
        $accRel->setEntity($accSave);
        $accSave->set(['id' => 'acc-save', 'name' => 'Beta', 'profileId' => 'prof-prev', 'deleted' => false]);
        $accSave->setAsFetched();

        // Stage ghost profile on $accSave (RDBRelations::set sets profileId='prof-ghost', profileName='Ghost Profile').
        $accRel->set('profile', $ghostProfile);
        $relationsMap->set($accSave, $accRel);

        $repoSave = new RDBRepository('Account', $emSave, $entityFactory, null, $relationsMap);
        $repoSave->save($accSave, [\Espo\ORM\Repository\Option\SaveOption::KEEP_RELATIONS => true]);

        $this->assertSame(
            'prof-prev',
            $accSave->get('profileId'),
            'R19-F2: Failed saveSetRelationHasOne() must revert $entity profileId to previous persisted ID.'
        );
        $this->assertSame(
            'prof-prev',
            $accSave->getFetched('profileId'),
            'R19-F2: Failed saveSetRelationHasOne() must NOT promote unpersisted ghost profileId into fetched state.'
        );
        $this->assertFalse(
            $accSave->has('profileName'),
            'R19-F2: Failed saveSetRelationHasOne() must clear ghost profileName.'
        );
        $this->assertFalse(
            $accRel->isSet('profile'),
            'R21-F4: Failed saveSetRelationHasOne() must reset staged relation in RDBRelations.'
        );

        // Part D (R1 blocker #1): Nested HAS_ONE relate() where inner savepoint rollback throws PDOException
        // must NOT double-rollback the caller's outer transaction.
        $outerRollbacks = 0;
        $pdoNested = $this->createMock(PDO::class);
        $nestedInTx = false;
        $pdoNested->method('beginTransaction')->willReturnCallback(static function () use (&$nestedInTx): bool {
            $nestedInTx = true;
            return true;
        });
        $pdoNested->method('inTransaction')->willReturnCallback(static function () use (&$nestedInTx): bool {
            return $nestedInTx;
        });
        $pdoNested->method('rollBack')->willReturnCallback(static function () use (&$nestedInTx, &$outerRollbacks): bool {
            $nestedInTx = false;
            $outerRollbacks++;
            return true;
        });
        $pdoNested->method('exec')->willReturnCallback(static function (string $sql): int {
            if (str_contains(strtoupper($sql), 'ROLLBACK')) {
                throw new PDOException('Savepoint lost');
            }
            return 0;
        });
        $qcNested = $this->createMock(QueryComposer::class);
        $qcNested->method('composeCreateSavepoint')->willReturn('SAVEPOINT POINT_1');
        $qcNested->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT POINT_1');
        $qcNested->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT POINT_1');

        $tmNested = new TransactionManager($pdoNested, $qcNested);
        $execMissing = $this->createMock(QueryExecutor::class);
        $missingStmt = $this->createMock(\PDOStatement::class);
        $missingStmt->method('fetch')->willReturn(false);
        $execMissing->method('execute')->willReturn($missingStmt);

        $mapperNested = new BaseMapper(
            $pdoNested,
            $entityFactory,
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $execMissing,
            $tmNested,
            new RelationsMap(),
        );

        $tmNested->start(); // Outer level = 1
        $savepointThrew = false;
        try {
            $mapperNested->relate($account, 'profile', $raceProfile);
        } catch (PDOException) {
            $savepointThrew = true;
        }
        $this->assertTrue($savepointThrew);
        $this->assertSame(
            1,
            $tmNested->getLevel(),
            'R19-F2 R1: Inner savepoint rollback failure must NOT pop caller outer transaction level.'
        );
        $this->assertSame(
            0,
            $outerRollbacks,
            'R19-F2 R1: Inner savepoint rollback failure must NOT invoke outer PDO::rollBack().'
        );

        // Part E (R1 blocker #2): Already-linked HAS_ONE target with native PHP int FK from PDO (42 vs '42')
        // must be recognized as already linked, commit without query2, and return true.
        $intUpdates = 0;
        $pdoInt = $this->createMock(PDO::class);
        $intInTx = false;
        $intCommitted = 0;
        $pdoInt->method('beginTransaction')->willReturnCallback(static function () use (&$intInTx): bool {
            $intInTx = true;
            return true;
        });
        $pdoInt->method('inTransaction')->willReturnCallback(static function () use (&$intInTx): bool {
            return $intInTx;
        });
        $pdoInt->method('commit')->willReturnCallback(static function () use (&$intInTx, &$intCommitted): bool {
            $intInTx = false;
            $intCommitted++;
            return true;
        });
        $tmInt = new TransactionManager($pdoInt, $this->createMock(QueryComposer::class));
        $execInt = $this->createMock(QueryExecutor::class);
        $execInt->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $query) use (&$intUpdates): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($query instanceof \Espo\ORM\Query\Select) {
                    $raw = $query->getRaw();
                    if (($raw['from'] ?? null) === 'Account') {
                        $stmt->method('fetch')->willReturn(['id' => 42]);
                    } else {
                        $stmt->method('fetch')->willReturn(['id' => 10, 'accountId' => 42]);
                        $stmt->method('fetchAll')->willReturn([['id' => 10, 'accountId' => 42]]);
                    }
                    return $stmt;
                }
                if ($query instanceof \Espo\ORM\Query\Update) {
                    $intUpdates++;
                    $stmt->method('rowCount')->willReturn(0);
                    return $stmt;
                }
                return $stmt;
            }
        );

        $mapperInt = new BaseMapper(
            $pdoInt,
            $entityFactory,
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $execInt,
            $tmInt,
            new RelationsMap(),
        );
        $intAccount = new BaseEntity('Account', $ormMetadata->get('Account'));
        $intAccount->set(['id' => '42', 'deleted' => false]);
        $intAccount->setAsFetched();
        $intProfile = new BaseEntity('Profile', $ormMetadata->get('Profile'));
        $intProfile->set(['id' => '10', 'deleted' => false]);
        $intProfile->setAsFetched();

        $this->assertTrue(
            $mapperInt->relate($intAccount, 'profile', $intProfile),
            'R19-F2 R1: Native int FK 42 from PDO must match Entity::getId() string "42" as already linked.'
        );
        $this->assertSame(1, $intCommitted);
        $this->assertSame(1, $intUpdates, 'Already-linked int-ID HAS_ONE must only execute duplicate-cleanup query1.');
    }

    public function testR19F4SaveInternalMarksEntitySavedBeforeSaveSetRelations(): void
    {
        $ormMetadata = new Metadata(new class implements MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Account' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'name' => ['type' => Entity::VARCHAR],
                            'profileId' => ['type' => Entity::FOREIGN_ID],
                            'ownerId' => ['type' => Entity::FOREIGN_ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'profile' => [
                                'type' => Entity::HAS_ONE,
                                'entity' => 'Profile',
                                'foreignKey' => 'accountId',
                                'foreign' => 'account',
                            ],
                            'owner' => [
                                'type' => Entity::BELONGS_TO,
                                'entity' => 'Team',
                                'key' => 'ownerId',
                                'foreign' => 'accounts',
                            ],
                        ],
                    ],
                    'Team' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'accounts' => [
                                'type' => Entity::HAS_MANY,
                                'entity' => 'Account',
                                'foreignKey' => 'ownerId',
                                'foreign' => 'owner',
                            ],
                        ],
                    ],
                    'Profile' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'accountId' => ['type' => Entity::FOREIGN_ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'account' => [
                                'type' => Entity::BELONGS_TO,
                                'entity' => 'Account',
                                'key' => 'accountId',
                                'foreign' => 'profile',
                            ],
                        ],
                    ],
                ];
            }
        });
        $defs = new Defs(new DefsData($ormMetadata));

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

        $ops = [];
        $mapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();
        $mapper->method('insert')->willReturnCallback(static function (Entity $e) use (&$ops): bool {
            $ops[] = 'insert:' . $e->getId();
            return true;
        });
        $mapper->method('update')->willReturnCallback(static function (Entity $e) use (&$ops): bool {
            $ops[] = 'update:' . $e->getId();
            return true;
        });
        $mapper->method('relate')->willReturn(true);

        $profileSb = $this->createMock(\Espo\ORM\Repository\RDBSelectBuilder::class);
        $profileSb->method('where')->willReturnSelf();
        $profileSb->method('findOne')->willReturn(null);
        $profileRepo = $this->createMock(RDBRepository::class);
        $profileRepo->method('where')->willReturn($profileSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Profile')->willReturn($profileRepo);

        // Part A: Re-entrant save($entity) inside afterRelate hook during saveSetRelations()
        // must call update(), NOT duplicate insert().
        $relationsMap = new RelationsMap();
        $hookMediator = $this->createMock(HookMediator::class);
        $reentered = false;
        $repo = new RDBRepository('Account', $em, $this->createMock(EntityFactory::class), $hookMediator, $relationsMap);

        $hookMediator->method('afterRelate')->willReturnCallback(
            static function (Entity $e) use (&$reentered, $repo): void {
                if (!$reentered) {
                    $reentered = true;
                    $e->set('name', 'UpdatedInAfterRelate');
                    $repo->save($e, [\Espo\ORM\Repository\Option\SaveOption::SKIP_ALL => true]);
                }
            }
        );

        $profile = new BaseEntity('Profile', $ormMetadata->get('Profile'), $em);
        $profile->set(['id' => 'p1', 'deleted' => false]);
        $profile->setAsFetched();

        $accRel = new RDBRelations($em);
        $acc = new BaseEntity('Account', $ormMetadata->get('Account'), $em, null, $accRel);
        $accRel->setEntity($acc);
        $acc->set(['id' => 'a1', 'name' => 'Initial', 'deleted' => false]);
        $accRel->set('profile', $profile);
        $relationsMap->set($acc, $accRel);

        $repo->save($acc);

        $this->assertSame(
            ['insert:a1', 'update:a1'],
            $ops,
            'R19-F4: Re-entrant save() during saveSetRelations() must execute update(), never duplicate insert().'
        );

        // Part B: Non-transactional saveSetRelations() throw (non-1:1 BELONGS_TO -> HAS_MANY) must leave
        // $entity->isSaved() === true (DB INSERT committed).
        $team = new BaseEntity('Team', $ormMetadata->get('Team'), $em);
        $team->set(['id' => 't1', 'deleted' => false]);
        $team->setAsFetched();

        $throwMediator = $this->createMock(HookMediator::class);
        $throwMediator->method('afterRelate')->willThrowException(new RuntimeException('Hook error in saveSetRelations'));
        $relationsMap2 = new RelationsMap();
        $repoNonTx = new RDBRepository('Account', $em, $this->createMock(EntityFactory::class), $throwMediator, $relationsMap2);

        $accRel2 = new RDBRelations($em);
        $acc2 = new BaseEntity('Account', $ormMetadata->get('Account'), $em, null, $accRel2);
        $accRel2->setEntity($acc2);
        $acc2->set(['id' => 'a2', 'name' => 'NonTx', 'deleted' => false]);
        $accRel2->set('owner', $team);
        $relationsMap2->set($acc2, $accRel2);

        try {
            $repoNonTx->save($acc2);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected.
        }
        $this->assertTrue(
            $acc2->isSaved(),
            'R19-F4: Non-transactional save() whose insert() succeeded before saveSetRelations() threw must mark isSaved()=true.'
        );

        // Part B2 (Round-32 H4): Staged HAS_ONE even on transactionalSave=false auto-wraps in a transaction,
        // so afterRelate throw rolls back DB INSERT and restores isSaved()=false.
        $accRel2b = new RDBRelations($em);
        $acc2b = new BaseEntity('Account', $ormMetadata->get('Account'), $em, null, $accRel2b);
        $accRel2b->setEntity($acc2b);
        $acc2b->set(['id' => 'a2b', 'name' => 'AutoTxHasOne', 'deleted' => false]);
        $accRel2b->set('profile', $profile);
        $relationsMap2->set($acc2b, $accRel2b);

        try {
            $repoNonTx->save($acc2b);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected.
        }
        $this->assertFalse(
            $acc2b->isSaved(),
            'Round-32 H4: Auto-transactional HAS_ONE save rollback must restore isSaved()=false.'
        );

        // Part C: Transactional rollback after saveSetRelations() throws must STILL restore isSaved()=false.
        $relationsMap3 = new RelationsMap();
        $repoTx = new class ('Account', $em, $this->createMock(EntityFactory::class), $throwMediator, $relationsMap3) extends RDBRepository {
            protected bool $transactionalSave = true;
        };

        $accRel3 = new RDBRelations($em);
        $acc3 = new BaseEntity('Account', $ormMetadata->get('Account'), $em, null, $accRel3);
        $accRel3->setEntity($acc3);
        $acc3->set(['id' => 'a3', 'name' => 'TxRollback', 'deleted' => false]);
        $accRel3->set('profile', $profile);
        $relationsMap3->set($acc3, $accRel3);

        try {
            $repoTx->save($acc3);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected.
        }
        $this->assertFalse(
            $acc3->isSaved(),
            'R19-F4: Transactional rollback must still restore isSaved()=false from S0.'
        );
    }

    public function testR19F5EntityManagerRefreshEntityRestoresPreRefreshStateOnRollback(): void
    {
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
        $relationsMap = new RelationsMap();

        $entityDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'parentId'],
            ],
        ];

        $fetchedInTx = new BaseEntity('Account', $entityDefs);
        $fetchedInTx->set(['id' => 'acc-1', 'name' => 'InTxUncommitted', 'parentId' => null]);
        $fetchedInTx->setAsFetched();

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('acc-1')->willReturn($fetchedInTx);

        $em = $this->getMockBuilder(EntityManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getRepository'])
            ->getMock();
        $em->method('getRepository')->with('Account')->willReturn($repo);

        $ormMeta = new Metadata(new class ($entityDefs) implements MetadataDataProvider {
            /** @param array<string, mixed> $defs */
            public function __construct(private array $defs) {}
            public function get(): array
            {
                return ['Account' => $this->defs];
            }
        });
        (new ReflectionProperty(EntityManager::class, 'transactionManager'))->setValue($em, $tm);
        (new ReflectionProperty(EntityManager::class, 'relationsMap'))->setValue($em, $relationsMap);
        (new ReflectionProperty(EntityManager::class, 'metadata'))->setValue($em, $ormMeta);

        $parent = new BaseEntity('Account', $entityDefs, $em);
        $parent->set(['id' => 'p-staged', 'name' => 'Staged Parent']);
        $parent->setAsFetched();

        $rel = new RDBRelations($em);
        $entity = new BaseEntity('Account', $entityDefs, $em, null, $rel);
        $rel->setEntity($entity);
        $entity->set(['id' => 'acc-1', 'name' => 'PreTxCommitted', 'parentId' => 'p-orig']);
        $entity->setAsFetched();
        $rel->set('parent', $parent);
        $relationsMap->set($entity, $rel);

        try {
            $tm->run(function () use ($em, $entity, $rel): void {
                $em->refreshEntity($entity);
                $this->assertSame('InTxUncommitted', $entity->get('name'));
                $this->assertFalse($rel->isSet('parent'));

                throw new RuntimeException('Abort transaction after refreshEntity');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame(
            'PreTxCommitted',
            $entity->get('name'),
            'R19-F5: Rolled-back refreshEntity() must restore pre-refresh attribute values.'
        );
        $this->assertSame(
            'PreTxCommitted',
            $entity->getFetched('name'),
            'R19-F5: Rolled-back refreshEntity() must restore pre-refresh fetched values.'
        );
        $this->assertTrue(
            $rel->isSet('parent'),
            'R19-F5: Rolled-back refreshEntity() must restore pre-refresh staged RDBRelations.'
        );
    }

    public function testR23BelongsToForeignHasOneRelateIsAtomicAndDoesNotClearPreviousOwnerWhenMissing(): void
    {
        $ormMetadata = new Metadata(new class () implements MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Account' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'profile' => [
                                'type' => Entity::HAS_ONE,
                                'entity' => 'Profile',
                                'foreign' => 'account',
                            ],
                        ],
                    ],
                    'Profile' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'accountId' => ['type' => Entity::FOREIGN_ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'account' => [
                                'type' => Entity::BELONGS_TO,
                                'entity' => 'Account',
                                'key' => 'accountId',
                                'foreign' => 'profile',
                            ],
                        ],
                    ],
                ];
            }
        });

        // Simulated DB state: Profile 'p-old' owns Account 'acc-1'; Profile 'p-deleted' is already soft-deleted!
        $committedOwner = ['p-old' => 'acc-1'];
        $workingOwner = $committedOwner;
        $inTx = false;
        $begins = 0;
        $commits = 0;
        $rollbacks = 0;

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(
            static function () use (&$inTx, &$begins, &$committedOwner, &$workingOwner): bool {
                $inTx = true;
                $begins++;
                $workingOwner = $committedOwner;

                return true;
            }
        );
        $pdo->method('inTransaction')->willReturnCallback(static fn (): bool => $inTx);
        $pdo->method('commit')->willReturnCallback(
            static function () use (&$inTx, &$commits, &$committedOwner, &$workingOwner): bool {
                $inTx = false;
                $commits++;
                $committedOwner = $workingOwner;

                return true;
            }
        );
        $pdo->method('rollBack')->willReturnCallback(
            static function () use (&$inTx, &$rollbacks, &$committedOwner, &$workingOwner): bool {
                $inTx = false;
                $rollbacks++;
                $workingOwner = $committedOwner;

                return true;
            }
        );

        $tm = new TransactionManager($pdo, $this->createMock(QueryComposer::class));

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $query) use (&$inTx, &$committedOwner, &$workingOwner): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);

                if ($query instanceof \Espo\ORM\Query\Select) {
                    $raw = $query->getRaw();
                    $from = $raw['from'] ?? null;

                    if ($from === 'Account') {
                        $accId = $raw['whereClause']['id'] ?? null;
                        $stmt->method('fetch')->willReturn($accId === 'acc-1' ? ['id' => 'acc-1'] : false);

                        return $stmt;
                    }

                    $store = $inTx ? $workingOwner : $committedOwner;
                    $orClauses = $raw['whereClause']['OR'] ?? null;
                    $matchedRows = [];

                    if (is_array($orClauses)) {
                        $wantId = $orClauses[0]['id'] ?? null;
                        $wantAccId = $orClauses[1]['accountId'] ?? null;

                        foreach ($store as $pid => $aid) {
                            if ($pid === $wantId || ($wantAccId !== null && $aid === $wantAccId)) {
                                $matchedRows[] = ['id' => $pid, 'accountId' => $aid];
                            }
                        }
                    } else {
                        $targetId = $raw['whereClause']['id'] ?? null;
                        if (is_string($targetId) && array_key_exists($targetId, $store)) {
                            $matchedRows[] = ['id' => $targetId, 'accountId' => $store[$targetId]];
                        }
                    }

                    $stmt->method('fetch')->willReturn($matchedRows[0] ?? false);
                    $stmt->method('fetchAll')->willReturn($matchedRows);

                    return $stmt;
                }

                if ($query instanceof \Espo\ORM\Query\Update) {
                    $raw = $query->getRaw();
                    $set = $raw['set'] ?? [];
                    $where = $raw['whereClause'] ?? [];
                    $store = &$committedOwner;
                    if ($inTx) {
                        $store = &$workingOwner;
                    }

                    if (array_key_exists('accountId', $set) && $set['accountId'] === null) {
                        $excludeId = $where['id!='] ?? null;
                        $matchAccount = $where['accountId'] ?? null;
                        $affected = 0;

                        foreach ($store as $pid => $aid) {
                            if ($pid !== $excludeId && $aid === $matchAccount) {
                                $store[$pid] = null;
                                $affected++;
                            }
                        }

                        $stmt->method('rowCount')->willReturn($affected);

                        return $stmt;
                    }

                    $targetId = $where['id'] ?? null;
                    if (is_string($targetId) && array_key_exists($targetId, $store)) {
                        $store[$targetId] = $set['accountId'] ?? null;
                        $stmt->method('rowCount')->willReturn(1);
                    } else {
                        $stmt->method('rowCount')->willReturn(0);
                    }

                    return $stmt;
                }

                return $stmt;
            }
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $mapper = new BaseMapper(
            $pdo,
            $entityFactory,
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $queryExecutor,
            $tm,
            new RelationsMap(),
        );

        $deletedProfile = new BaseEntity('Profile', $ormMetadata->get('Profile'));
        $deletedProfile->set(['id' => 'p-deleted', 'accountId' => null, 'deleted' => false]);
        $deletedProfile->setAsFetched();

        $account = new BaseEntity('Account', $ormMetadata->get('Account'));
        $account->set(['id' => 'acc-1', 'deleted' => false]);
        $account->setAsFetched();

        // 1. Relating a missing/soft-deleted Profile (BELONGS_TO side of HAS_ONE) MUST return false,
        //    keep previous owner 'p-old' intact, and NOT mutate $deletedProfile's accountId.
        $result = $mapper->relate($deletedProfile, 'account', $account);

        $this->assertFalse($result, 'BELONGS_TO->HAS_ONE relate() on missing/deleted entity must return false.');
        $this->assertSame(
            'acc-1',
            $committedOwner['p-old'],
            'BELONGS_TO->HAS_ONE relate() failure must NOT clear previous owner accountId (silent data loss).'
        );
        $this->assertNull($deletedProfile->get('accountId'));
        $this->assertGreaterThanOrEqual(1, $begins);
        $this->assertGreaterThanOrEqual(1, $rollbacks);

        // 2. Relating a live Profile atomically transfers ownership from 'p-old' to 'p-new' and updates entity state.
        $committedOwner['p-new'] = null;
        $liveProfile = new BaseEntity('Profile', $ormMetadata->get('Profile'));
        $liveProfile->set(['id' => 'p-new', 'accountId' => null, 'deleted' => false]);
        $liveProfile->setAsFetched();

        $ok = $mapper->relate($liveProfile, 'account', $account);

        $this->assertTrue($ok);
        $this->assertNull($committedOwner['p-old']);
        $this->assertSame('acc-1', $committedOwner['p-new']);
        $this->assertSame('acc-1', $liveProfile->get('accountId'));
        $this->assertSame('acc-1', $liveProfile->getFetched('accountId'));
        $this->assertGreaterThanOrEqual(1, $commits);
    }

    public function testR26HasOneAndBelongsToParentFirstLockingOrderedChildLocksAndBelongsToSaveSetRevert(): void
    {
        $ormMetadata = new Metadata(new class () implements MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Account' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'profile' => [
                                'type' => Entity::HAS_ONE,
                                'entity' => 'Profile',
                                'foreignKey' => 'accountId',
                                'foreign' => 'account',
                            ],
                        ],
                    ],
                    'Profile' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'accountId' => ['type' => Entity::FOREIGN_ID],
                            'accountName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'account' => [
                                'type' => Entity::BELONGS_TO,
                                'entity' => 'Account',
                                'key' => 'accountId',
                                'foreign' => 'profile',
                            ],
                        ],
                    ],
                ];
            }
        });
        $defs = new Defs(new DefsData($ormMetadata));

        $inTx = false;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;

            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static fn (): bool => $inTx);
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });

        $queryComposer = $this->createMock(QueryComposer::class);
        $queryComposer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $queryComposer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $queryComposer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');
        $tm = new TransactionManager($pdo, $queryComposer);

        // 1. BELONGS_TO -> HAS_ONE must lock parent (Account) FOR UPDATE FIRST; if Account is missing/deleted,
        //    must return false without running any UPDATE (never clearing prior owner).
        $selectLog = [];
        $updateCount = 0;
        $execMissingParent = $this->createMock(QueryExecutor::class);
        $execMissingParent->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$selectLog, &$updateCount): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $raw = $q->getRaw();
                    $selectLog[] = $raw;
                    if (($raw['from'] ?? null) === 'Account') {
                        $stmt->method('fetch')->willReturn(false);
                    } else {
                        $stmt->method('fetch')->willReturn(['id' => 'p-1', 'accountId' => null]);
                        $stmt->method('fetchAll')->willReturn([['id' => 'p-1', 'accountId' => null]]);
                    }

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $updateCount++;
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );

        $mapperMissingParent = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $execMissingParent,
            $tm,
            new RelationsMap(),
        );

        $p1 = new BaseEntity('Profile', $ormMetadata->get('Profile'));
        $p1->set(['id' => 'p-1', 'accountId' => 'acc-old', 'accountName' => 'Old', 'deleted' => false]);
        $p1->setAsFetched();

        $deletedAcc = new BaseEntity('Account', $ormMetadata->get('Account'));
        $deletedAcc->set(['id' => 'acc-deleted', 'deleted' => false]);
        $deletedAcc->setAsFetched();

        $resMissing = $mapperMissingParent->relate($p1, 'account', $deletedAcc);
        $this->assertFalse($resMissing, 'BELONGS_TO->HAS_ONE relate() must return false when parent Account is missing/deleted.');
        $this->assertSame(0, $updateCount, 'No UPDATE may run when parent Account lock returns no row.');
        $this->assertNotEmpty($selectLog);
        $this->assertSame('Account', $selectLog[0]['from'] ?? null, 'BELONGS_TO->HAS_ONE must lock parent Account FIRST.');
        $this->assertTrue((bool) ($selectLog[0]['forUpdate'] ?? false));

        // 2. Live BELONGS_TO -> HAS_ONE locks parent Account FIRST, then locks child Profile rows with ORDER BY id FOR UPDATE
        //    covering both target id and current owner (accountId = $id) to prevent AB-BA swap deadlocks.
        $liveSelectLog = [];
        $execLive = $this->createMock(QueryExecutor::class);
        $execLive->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$liveSelectLog): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $raw = $q->getRaw();
                    $liveSelectLog[] = $raw;
                    if (($raw['from'] ?? null) === 'Account') {
                        $stmt->method('fetch')->willReturn(['id' => 'acc-live']);
                    } else {
                        $stmt->method('fetch')->willReturn(['id' => 'p-1', 'accountId' => 'acc-old']);
                        $stmt->method('fetchAll')->willReturn([
                            ['id' => 'p-0', 'accountId' => 'acc-live'],
                            ['id' => 'p-1', 'accountId' => 'acc-old'],
                        ]);
                    }

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );

        $mapperLive = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $execLive,
            $tm,
            new RelationsMap(),
        );

        $liveAcc = new BaseEntity('Account', $ormMetadata->get('Account'));
        $liveAcc->set(['id' => 'acc-live', 'deleted' => false]);
        $liveAcc->setAsFetched();

        $this->assertTrue($mapperLive->relate($p1, 'account', $liveAcc));
        $this->assertGreaterThanOrEqual(2, count($liveSelectLog));
        $this->assertSame('Account', $liveSelectLog[0]['from'] ?? null, 'First FOR UPDATE lock must be parent Account.');
        $this->assertSame('Profile', $liveSelectLog[1]['from'] ?? null, 'Second FOR UPDATE lock must be child Profile rows.');
        $this->assertNotEmpty($liveSelectLog[1]['orderBy'] ?? [], 'Child Profile lock must use deterministic ORDER BY id.');

        // 3. RDBRepository::saveSetRelationBelongsTo() must revert DB FK, staged FK/fetched FK, fetched Name, & relationsMap on false.
        $revertQueries = [];
        $revertExecutor = $this->createMock(QueryExecutor::class);
        $revertExecutor->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$revertQueries): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $raw = $q->getRaw();
                    if (($raw['from'] ?? null) === 'Account') {
                        $stmt->method('fetch')->willReturn(['id' => 'acc-orig']);
                        $stmt->method('fetchAll')->willReturn([['id' => 'acc-orig']]);
                    } else {
                        $stmt->method('fetch')->willReturn(false);
                        $stmt->method('fetchAll')->willReturn([]);
                    }

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $revertQueries[] = $q->getRaw();
                }

                return $stmt;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($tm);
        $entityManager->method('getMapper')->willReturn($mapperMissingParent);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getQueryExecutor')->willReturn($revertExecutor);

        $hookMediator = $this->createMock(HookMediator::class);
        $relationsMap = new RelationsMap();
        $repo = new RDBRepository('Profile', $entityManager, $this->createMock(EntityFactory::class), $hookMediator, $relationsMap);

        $pFail = new BaseEntity('Profile', $ormMetadata->get('Profile'), $entityManager);
        $pFail->set(['id' => 'p-1', 'accountId' => 'acc-orig', 'accountName' => 'OrigAcc', 'deleted' => false]);
        $pFail->setAsFetched();
        $pFail->set(['accountId' => 'acc-deleted', 'accountName' => 'DeletedAcc']);

        $rel = new RDBRelations($entityManager);
        $rel->setEntity($pFail);
        $rel->set('account', $deletedAcc);
        $relationsMap->set($pFail, $rel);

        $refMethod = new \ReflectionMethod($repo, 'saveSetRelationBelongsTo');
        $refMethod->invoke($repo, $pFail, 'account', $deletedAcc);

        $this->assertSame('acc-orig', $pFail->get('accountId'), 'Failed BELONGS_TO relate must revert staged accountId.');
        $this->assertSame('acc-orig', $pFail->getFetched('accountId'));
        $this->assertSame('OrigAcc', $pFail->get('accountName'), 'Failed BELONGS_TO relate must restore fetched accountName, not staged name.');
        $this->assertFalse($rel->isSet('account'), 'Failed BELONGS_TO relate must reset relationsMap entry.');
        $this->assertCount(1, $revertQueries, 'Failed BELONGS_TO relate after staged FK change must revert DB FK column.');
        $this->assertSame('acc-orig', $revertQueries[0]['set']['accountId'] ?? null);

        // 4. Self-referencing BELONGS_TO -> HAS_ONE locks parent, child, and current owner in ONE single ORDER BY id FOR UPDATE query.
        $selfMeta = new Metadata(new class () implements MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Node' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'partnerId' => ['type' => Entity::FOREIGN_ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'partner' => ['type' => Entity::BELONGS_TO, 'entity' => 'Node', 'key' => 'partnerId', 'foreign' => 'owner'],
                            'owner' => ['type' => Entity::HAS_ONE, 'entity' => 'Node', 'foreignKey' => 'partnerId', 'foreign' => 'partner'],
                        ],
                    ],
                ];
            }
        });
        $selfSelectLog = [];
        $execSelf = $this->createMock(QueryExecutor::class);
        $execSelf->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$selfSelectLog): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $selfSelectLog[] = $q->getRaw();
                    $stmt->method('fetchAll')->willReturn([
                        ['id' => 'n-1', 'partnerId' => null],
                        ['id' => 'n-2', 'partnerId' => null],
                    ]);

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );
        $mapperSelf = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $selfMeta,
            $execSelf,
            $tm,
            new RelationsMap(),
        );
        $n1 = new BaseEntity('Node', $selfMeta->get('Node'));
        $n1->set(['id' => 'n-1', 'partnerId' => null, 'deleted' => false]);
        $n1->setAsFetched();
        $n2 = new BaseEntity('Node', $selfMeta->get('Node'));
        $n2->set(['id' => 'n-2', 'partnerId' => null, 'deleted' => false]);
        $n2->setAsFetched();

        $this->assertTrue($mapperSelf->relate($n1, 'partner', $n2));
        $this->assertCount(1, $selfSelectLog, 'Self-referencing BELONGS_TO->HAS_ONE must lock all rows in a SINGLE ORDER BY id FOR UPDATE query.');
        $this->assertTrue((bool) ($selfSelectLog[0]['forUpdate'] ?? false));
        $this->assertNotEmpty($selfSelectLog[0]['orderBy'] ?? []);
    }

    public function testBelongsToHasOneSaveLocksParentFirstDefersFkAndGuardsRevertUniqueness(): void
    {
        $ormMetadata = new Metadata(new class () implements MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Account' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'name' => ['type' => Entity::VARCHAR],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'profile' => ['type' => Entity::HAS_ONE, 'entity' => 'Profile', 'foreignKey' => 'accountId', 'foreign' => 'account'],
                        ],
                    ],
                    'Profile' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'name' => ['type' => Entity::VARCHAR],
                            'accountId' => ['type' => Entity::FOREIGN_ID],
                            'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId', 'foreign' => 'profile'],
                        ],
                    ],
                ];
            }
        });
        $defs = new Defs(new DefsData($ormMetadata));

        $inTx = false;
        $txStarts = 0;
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx, &$txStarts): bool {
            $inTx = true;
            $txStarts++;

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });

        $queryComposer = $this->createMock(QueryComposer::class);
        $queryComposer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $queryComposer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $queryComposer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');

        $tm = new TransactionManager($pdo, $queryComposer);

        // 1. Round-29 HIGH-1: save() with staged BELONGS_TO->HAS_ONE (even with default transactionalSave=false)
        //    must wrap in a transaction, lock Parent Account FOR UPDATE BEFORE UPDATE Profile executes,
        //    and defer writing accountId during mapper->update() so UPDATE Profile does NOT touch accountId.
        $opLog = [];
        $exec1 = $this->createMock(QueryExecutor::class);
        $exec1->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$opLog, &$inTx): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $raw = $q->getRaw();
                    $opLog[] = [
                        'op' => 'SELECT',
                        'from' => $raw['from'] ?? null,
                        'forUpdate' => (bool) ($raw['forUpdate'] ?? false),
                        'inTx' => $inTx,
                    ];
                    if (($raw['from'] ?? null) === 'Account') {
                        $stmt->method('fetch')->willReturn(['id' => 'acc-2']);
                        $stmt->method('fetchAll')->willReturn([['id' => 'acc-2']]);
                    } else {
                        $stmt->method('fetch')->willReturn(['id' => 'p-1', 'accountId' => 'acc-1']);
                        $stmt->method('fetchAll')->willReturn([['id' => 'p-1', 'accountId' => 'acc-1']]);
                    }

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $raw = $q->getRaw();
                    $opLog[] = [
                        'op' => 'UPDATE',
                        'in' => $raw['in'] ?? null,
                        'set' => $raw['set'] ?? [],
                        'inTx' => $inTx,
                    ];
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );

        $relationsMap1 = new RelationsMap();
        $mapper1 = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $exec1,
            $tm,
            $relationsMap1,
        );
        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getTransactionManager')->willReturn($tm);
        $em1->method('getMapper')->willReturn($mapper1);
        $em1->method('getDefs')->willReturn($defs);
        $em1->method('getQueryExecutor')->willReturn($exec1);

        $repo1 = new RDBRepository('Profile', $em1, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $relationsMap1);

        $rel1 = new RDBRelations($em1);
        $profile1 = new BaseEntity('Profile', $ormMetadata->get('Profile'), $em1, relations: $rel1);
        $rel1->setEntity($profile1);
        $relationsMap1->set($profile1, $rel1);
        $profile1->set(['id' => 'p-1', 'name' => 'OldName', 'accountId' => 'acc-1', 'accountName' => 'Acc1', 'deleted' => false]);
        $profile1->setAsFetched();
        $profile1->set(['name' => 'NewName']);

        $acc2 = new BaseEntity('Account', $ormMetadata->get('Account'), $em1);
        $acc2->set(['id' => 'acc-2', 'name' => 'Acc2', 'deleted' => false]);
        $acc2->setAsFetched();

        $rel1->set('account', $acc2);

        $repo1->save($profile1);

        $this->assertGreaterThanOrEqual(1, $txStarts, 'Round-29 HIGH-1/2: save() with staged BELONGS_TO->HAS_ONE must run inside a transaction even when transactionalSave=false.');
        $this->assertGreaterThanOrEqual(3, count($opLog));
        $this->assertSame('SELECT', $opLog[0]['op'], 'Round-29 HIGH-1: First DB operation must lock Parent Account FOR UPDATE.');
        $this->assertSame('Account', $opLog[0]['from']);
        $this->assertTrue($opLog[0]['forUpdate']);
        $this->assertTrue($opLog[0]['inTx']);
        $this->assertSame('SELECT', $opLog[1]['op'], 'R1-1a: Second DB operation must lock Profile (entity + current parent owners) in ORDER BY id FOR UPDATE BEFORE UPDATE Profile.');
        $this->assertSame('Profile', $opLog[1]['from']);
        $this->assertTrue($opLog[1]['forUpdate']);

        $updates = array_values(array_filter($opLog, static fn (array $e): bool => $e['op'] === 'UPDATE'));
        $this->assertNotEmpty($updates);
        $this->assertArrayHasKey('name', $updates[0]['set']);
        $this->assertArrayNotHasKey(
            'accountId',
            $updates[0]['set'],
            'Round-29 HIGH-1/2: mapper->update() must defer unvalidated BELONGS_TO->HAS_ONE FK column to saveSetRelationBelongsTo().'
        );
        $wroteAcc2 = false;
        foreach ($updates as $u) {
            if (($u['set']['accountId'] ?? null) === 'acc-2') {
                $wroteAcc2 = true;
                break;
            }
        }
        $this->assertTrue($wroteAcc2, 'saveSetRelationBelongsTo() must authoritatively write accountId=acc-2 after locks.');
        $this->assertSame('acc-2', $profile1->get('accountId'));
        $this->assertSame('acc-2', $profile1->getFetched('accountId'));

        // 2. Round-29 HIGH-2 (via save() with dirty non-FK column): when staged target Parent is missing/deleted,
        //    non-FK column ('name') still persists, DB NEVER receives the deleted parent ID, and NO blind revert UPDATE runs.
        $failUpdates = [];
        $exec2 = $this->createMock(QueryExecutor::class);
        $exec2->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$failUpdates): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $stmt->method('fetch')->willReturn(false);
                    $stmt->method('fetchAll')->willReturn([]);

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $failUpdates[] = $q->getRaw();
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );

        $relationsMap2 = new RelationsMap();
        $mapper2 = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $exec2,
            $tm,
            $relationsMap2,
        );
        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($tm);
        $em2->method('getMapper')->willReturn($mapper2);
        $em2->method('getDefs')->willReturn($defs);
        $em2->method('getQueryExecutor')->willReturn($exec2);

        $repo2 = new RDBRepository('Profile', $em2, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $relationsMap2);

        $rel2 = new RDBRelations($em2);
        $profile2 = new BaseEntity('Profile', $ormMetadata->get('Profile'), $em2, relations: $rel2);
        $rel2->setEntity($profile2);
        $relationsMap2->set($profile2, $rel2);
        $profile2->set(['id' => 'p-1', 'name' => 'OldName', 'accountId' => 'acc-1', 'accountName' => 'Acc1', 'deleted' => false]);
        $profile2->setAsFetched();
        $profile2->set(['name' => 'UpdatedName']);

        $accDeleted = new BaseEntity('Account', $ormMetadata->get('Account'), $em2);
        $accDeleted->set(['id' => 'acc-deleted', 'name' => 'Deleted', 'deleted' => false]);
        $accDeleted->setAsFetched();

        $rel2->set('account', $accDeleted);

        $repo2->save($profile2);

        $this->assertCount(1, $failUpdates, 'Only non-FK update must run when staged parent is deleted.');
        $this->assertSame(['name' => 'UpdatedName'], $failUpdates[0]['set'] ?? [], 'Failed staged BELONGS_TO->HAS_ONE save must not write invalid FK or run blind revert UPDATE.');
        $this->assertSame('acc-1', $profile2->get('accountId'));
        $this->assertSame('Acc1', $profile2->get('accountName'));

        // 3. Round-29 HIGH-2 + R1-4a (direct fallback revert guard): if DB already had unvalidated FK written and another child p-2
        //    has concurrently claimed acc-orig, saveSetRelationBelongsTo() locks Profile(p-1 OR accountId=acc-orig) ORDER BY id FOR UPDATE
        //    and reverts to NULL (NOT acc-orig) to preserve 1:1 uniqueness.
        $claimedSelects = [];
        $claimedRevertUpdates = [];
        $execClaimed = $this->createMock(QueryExecutor::class);
        $execClaimed->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$claimedSelects, &$claimedRevertUpdates): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $raw = $q->getRaw();
                    $claimedSelects[] = $raw;
                    if (($raw['from'] ?? null) === 'Account') {
                        $idFilter = $raw['whereClause']['id'] ?? null;
                        $exists = $idFilter === 'acc-orig' || (is_array($idFilter) && in_array('acc-orig', $idFilter, true));
                        $stmt->method('fetch')->willReturn($exists ? ['id' => 'acc-orig'] : false);
                        $stmt->method('fetchAll')->willReturn($exists ? [['id' => 'acc-orig']] : []);
                    } else {
                        $stmt->method('fetch')->willReturn(['id' => 'p-2']);
                        $stmt->method('fetchAll')->willReturn([['id' => 'p-1'], ['id' => 'p-2']]);
                    }

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $claimedRevertUpdates[] = $q->getRaw();
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );

        $relationsMap3 = new RelationsMap();
        $mapper3 = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $execClaimed,
            $tm,
            $relationsMap3,
        );
        $em3 = $this->createMock(EntityManager::class);
        $em3->method('getTransactionManager')->willReturn($tm);
        $em3->method('getMapper')->willReturn($mapper3);
        $em3->method('getDefs')->willReturn($defs);
        $em3->method('getQueryExecutor')->willReturn($execClaimed);

        $repo3 = new RDBRepository('Profile', $em3, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $relationsMap3);
        $pClaimed = new BaseEntity('Profile', $ormMetadata->get('Profile'), $em3);
        $pClaimed->set(['id' => 'p-1', 'accountId' => 'acc-orig', 'accountName' => 'Orig', 'deleted' => false]);
        $pClaimed->setAsFetched();
        $pClaimed->set(['accountId' => 'acc-deleted', 'accountName' => 'Deleted']);

        $rel3 = new RDBRelations($em3);
        $rel3->setEntity($pClaimed);
        $rel3->set('account', $accDeleted);
        $relationsMap3->set($pClaimed, $rel3);

        $refSaveBelongsTo = new \ReflectionMethod($repo3, 'saveSetRelationBelongsTo');
        $refSaveBelongsTo->invoke($repo3, $pClaimed, 'account', $accDeleted);

        $this->assertCount(1, $claimedRevertUpdates);
        $this->assertArrayHasKey('accountId', $claimedRevertUpdates[0]['set'] ?? []);
        $this->assertNull(
            $claimedRevertUpdates[0]['set']['accountId'],
            'Round-29 HIGH-2: Fallback revert must clear FK to NULL when previous parent was claimed by another child.'
        );
        $this->assertNull($pClaimed->get('accountId'));
        $this->assertNull($pClaimed->getFetched('accountId'));
        $this->assertFalse($pClaimed->has('accountName'));
        $profileRevertSelect = end($claimedSelects);
        $this->assertSame('Profile', $profileRevertSelect['from'] ?? null);
        $this->assertArrayHasKey('OR', $profileRevertSelect['whereClause'] ?? [], 'R1-4a: Fallback revert child lock must include entityId and previousId owner in ascending ORDER BY id FOR UPDATE.');

        // 4. R1-1b (Self-referencing save()): preLock must include BOTH direct IDs (n-3, n-5) AND current owner (partnerId=n-5)
        //    in a SINGLE ORDER BY id FOR UPDATE query BEFORE UPDATE Node.
        $selfMeta = new Metadata(new class () implements MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Node' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'name' => ['type' => Entity::VARCHAR],
                            'partnerId' => ['type' => Entity::FOREIGN_ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'partner' => ['type' => Entity::BELONGS_TO, 'entity' => 'Node', 'key' => 'partnerId', 'foreign' => 'owner'],
                            'owner' => ['type' => Entity::HAS_ONE, 'entity' => 'Node', 'foreignKey' => 'partnerId', 'foreign' => 'partner'],
                        ],
                    ],
                ];
            }
        });
        $selfDefs = new Defs(new DefsData($selfMeta));
        $selfOps = [];
        $execSelf = $this->createMock(QueryExecutor::class);
        $execSelf->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$selfOps): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $selfOps[] = ['op' => 'SELECT', 'raw' => $q->getRaw()];
                    $stmt->method('fetchAll')->willReturn([
                        ['id' => 'n-1', 'partnerId' => 'n-5'],
                        ['id' => 'n-3', 'partnerId' => null],
                        ['id' => 'n-5', 'partnerId' => null],
                    ]);

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $selfOps[] = ['op' => 'UPDATE', 'raw' => $q->getRaw()];
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );
        $selfRelMap = new RelationsMap();
        $selfMapper = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $selfMeta,
            $execSelf,
            $tm,
            $selfRelMap,
        );
        $selfEm = $this->createMock(EntityManager::class);
        $selfEm->method('getTransactionManager')->willReturn($tm);
        $selfEm->method('getMapper')->willReturn($selfMapper);
        $selfEm->method('getDefs')->willReturn($selfDefs);
        $selfEm->method('getQueryExecutor')->willReturn($execSelf);
        $selfRepo = new RDBRepository('Node', $selfEm, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $selfRelMap);

        $selfRel = new RDBRelations($selfEm);
        $n3 = new BaseEntity('Node', $selfMeta->get('Node'), $selfEm, relations: $selfRel);
        $selfRel->setEntity($n3);
        $selfRelMap->set($n3, $selfRel);
        $n3->set(['id' => 'n-3', 'name' => 'Old', 'partnerId' => null, 'deleted' => false]);
        $n3->setAsFetched();
        $n3->set(['name' => 'New']);
        $n5 = new BaseEntity('Node', $selfMeta->get('Node'), $selfEm);
        $n5->set(['id' => 'n-5', 'deleted' => false]);
        $n5->setAsFetched();
        $selfRel->set('partner', $n5);

        $selfRepo->save($n3);

        $this->assertSame('SELECT', $selfOps[0]['op']);
        $this->assertSame('Node', $selfOps[0]['raw']['from'] ?? null);
        $this->assertTrue((bool) ($selfOps[0]['raw']['forUpdate'] ?? false));
        $this->assertArrayHasKey('OR', $selfOps[0]['raw']['whereClause'] ?? [], 'R1-1b: Self-referencing preLock must include current owner (partnerId=n-5) alongside direct IDs.');

        // 5. R1-2 (isNew() INSERT FK deferral): INSERT omits nullable accountId so UNIQUE 1:1 steal never collides
        //    and deleted parent leaves new entity accountId=NULL with ZERO revert UPDATE.
        $insertQueries = [];
        $insertUpdates = [];
        $execInsert = $this->createMock(QueryExecutor::class);
        $execInsert->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$insertQueries, &$insertUpdates): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $stmt->method('fetch')->willReturn(false);
                    $stmt->method('fetchAll')->willReturn([]);

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Insert) {
                    $insertQueries[] = $q->getRaw();
                    $stmt->method('rowCount')->willReturn(1);

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $insertUpdates[] = $q->getRaw();
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );
        $insRelMap = new RelationsMap();
        $insMapper = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $execInsert,
            $tm,
            $insRelMap,
        );
        $insEm = $this->createMock(EntityManager::class);
        $insEm->method('getTransactionManager')->willReturn($tm);
        $insEm->method('getMapper')->willReturn($insMapper);
        $insEm->method('getDefs')->willReturn($defs);
        $insEm->method('getQueryExecutor')->willReturn($execInsert);
        $insRepo = new RDBRepository('Profile', $insEm, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $insRelMap);

        $insRel = new RDBRelations($insEm);
        $newProfile = new BaseEntity('Profile', $ormMetadata->get('Profile'), $insEm, relations: $insRel);
        $insRel->setEntity($newProfile);
        $insRelMap->set($newProfile, $insRel);
        $newProfile->set(['id' => 'p-new', 'name' => 'BrandNew', 'deleted' => false]);
        $insRel->set('account', $accDeleted);

        $insRepo->save($newProfile);

        $this->assertCount(1, $insertQueries);
        $this->assertNotContains('accountId', $insertQueries[0]['columns'] ?? [], 'R1-2: INSERT must defer nullable BELONGS_TO->HAS_ONE FK column.');
        $this->assertSame([], $insertUpdates, 'R1-2: Failed new-entity 1:1 save needs ZERO revert UPDATE.');
        $this->assertNull($newProfile->get('accountId'));
        $this->assertFalse($newProfile->has('accountName'));

        // 6. R1-3 (beforeSave-staged 1:1 failure & rollback restoration with transactionalSave=false):
        //    When saveSetRelations throws inside inner TransactionManager::run(), DB rolls back AND entity state
        //    (including isSaved=false and beforeSave mutations) MUST be restored.
        $bsRelMap = new RelationsMap();
        $execBsFail = $this->createMock(QueryExecutor::class);
        $execBsFail->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q): \PDOStatement {
                if ($q instanceof \Espo\ORM\Query\Update) {
                    throw new RuntimeException('Simulated failure during saveSetRelations');
                }
                $stmt = $this->createMock(\PDOStatement::class);
                $stmt->method('fetch')->willReturn(['id' => 'acc-2']);
                $stmt->method('fetchAll')->willReturn([['id' => 'acc-2']]);

                return $stmt;
            }
        );
        $bsMapper = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $execBsFail,
            $tm,
            $bsRelMap,
        );
        $bsEm = $this->createMock(EntityManager::class);
        $bsEm->method('getTransactionManager')->willReturn($tm);
        $bsEm->method('getMapper')->willReturn($bsMapper);
        $bsEm->method('getDefs')->willReturn($defs);
        $bsEm->method('getQueryExecutor')->willReturn($execBsFail);

        $bsHook = $this->createMock(HookMediator::class);
        $bsHook->method('beforeSave')->willReturnCallback(
            static function (Entity $e) use ($bsEm, $bsRelMap, $acc2): void {
                $e->set('name', 'MutatedInBeforeSave');
                $r = new RDBRelations($bsEm);
                $r->setEntity($e);
                $r->set('account', $acc2);
                $bsRelMap->set($e, $r);
            }
        );
        $bsRepo = new RDBRepository('Profile', $bsEm, $this->createMock(EntityFactory::class), $bsHook, $bsRelMap);
        $pBs = new BaseEntity('Profile', $ormMetadata->get('Profile'), $bsEm);
        $pBs->set(['id' => 'p-bs', 'name' => 'InitialName', 'accountId' => 'acc-1', 'deleted' => false]);
        $pBs->setAsFetched();

        $threwBs = false;
        try {
            $bsRepo->save($pBs);
        } catch (RuntimeException) {
            $threwBs = true;
        }
        $this->assertTrue($threwBs);
        $this->assertFalse($pBs->isSaved(), 'R1-3: Rolled-back beforeSave-staged 1:1 save must restore isSaved=false.');
        $this->assertSame('InitialName', $pBs->get('name'), 'R1-3: Rolled-back beforeSave-staged 1:1 save must revert beforeSave mutations.');

        // 7. Partial existing entity (!hasFetched accountId) with deleted parent clears accountId without writing DB FK.
        $partialUpdates = [];
        $execPartial = $this->createMock(QueryExecutor::class);
        $execPartial->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$partialUpdates): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $stmt->method('fetch')->willReturn(false);
                    $stmt->method('fetchAll')->willReturn([]);

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $partialUpdates[] = $q->getRaw();
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );
        $partialRelMap = new RelationsMap();
        $partialMapper = new BaseMapper(
            $pdo,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $execPartial,
            $tm,
            $partialRelMap,
        );
        $partialEm = $this->createMock(EntityManager::class);
        $partialEm->method('getTransactionManager')->willReturn($tm);
        $partialEm->method('getMapper')->willReturn($partialMapper);
        $partialEm->method('getDefs')->willReturn($defs);
        $partialEm->method('getQueryExecutor')->willReturn($execPartial);
        $partialRepo = new RDBRepository('Profile', $partialEm, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $partialRelMap);

        $partialRel = new RDBRelations($partialEm);
        $pPartial = new BaseEntity('Profile', $ormMetadata->get('Profile'), $partialEm, relations: $partialRel);
        $partialRel->setEntity($pPartial);
        $partialRelMap->set($pPartial, $partialRel);
        $pPartial->set(['id' => 'p-partial', 'name' => 'Orig']);
        $pPartial->setAsFetched(); // accountId intentionally NOT fetched!
        $partialRel->set('account', $accDeleted);

        $partialRepo->save($pPartial);

        $this->assertSame([], $partialUpdates, 'Partial entity with unfetched FK must not overwrite DB FK on failed 1:1 save.');
        $this->assertFalse($pPartial->has('accountId'), 'Partial entity with unfetched FK must clear accountId instead of setting bogus null.');
    }

    public function testRound30ClearedFkKeepNewAndNotNullInsertOnBelongsToHasOne(): void
    {
        $ormMetadata = new Metadata(new class () implements MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Account' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'name' => ['type' => Entity::VARCHAR],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'profile' => ['type' => Entity::HAS_ONE, 'entity' => 'Profile', 'foreignKey' => 'accountId', 'foreign' => 'account'],
                            'strictProfile' => ['type' => Entity::HAS_ONE, 'entity' => 'StrictProfile', 'foreignKey' => 'accountId', 'foreign' => 'account'],
                        ],
                    ],
                    'Profile' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'name' => ['type' => Entity::VARCHAR],
                            'accountId' => ['type' => Entity::FOREIGN_ID],
                            'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId', 'foreign' => 'profile'],
                        ],
                    ],
                    'StrictProfile' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'name' => ['type' => Entity::VARCHAR],
                            'accountId' => ['type' => Entity::FOREIGN_ID, 'notNull' => true],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId', 'foreign' => 'strictProfile'],
                        ],
                    ],
                ];
            }
        });
        $defs = new Defs(new DefsData($ormMetadata));

        $inTx = false;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });

        $queryComposer = $this->createMock(QueryComposer::class);
        $queryComposer->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $queryComposer->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $queryComposer->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');
        $tm = new TransactionManager($pdo, $queryComposer);

        // 1. Round-30 #2 (HIGH AB-BA deadlock + silent FK wipe): Existing entity with cleared FK + staged deleted parent
        //    did NOT have accountId written by mapper->update(), so saveSetRelationBelongsTo() MUST NOT call
        //    revertBelongsToHasOneFkSafely() (must NOT lock acc1 after Child c1, and must NOT run UPDATE accountId=NULL).
        $clearedSelects = [];
        $clearedUpdates = [];
        $execCleared = $this->createMock(QueryExecutor::class);
        $execCleared->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$clearedSelects, &$clearedUpdates): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $clearedSelects[] = $q->getRaw();
                    $stmt->method('fetch')->willReturn(false);
                    $stmt->method('fetchAll')->willReturn([]);

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $clearedUpdates[] = $q->getRaw();
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );

        $relMap1 = new RelationsMap();
        $mapper1 = new BaseMapper($pdo, $this->createMock(EntityFactory::class), $this->createMock(CollectionFactory::class), $ormMetadata, $execCleared, $tm, $relMap1);
        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getTransactionManager')->willReturn($tm);
        $em1->method('getMapper')->willReturn($mapper1);
        $em1->method('getDefs')->willReturn($defs);
        $em1->method('getQueryExecutor')->willReturn($execCleared);
        $repo1 = new RDBRepository('Profile', $em1, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $relMap1);

        $rel1 = new RDBRelations($em1);
        $p1 = new BaseEntity('Profile', $ormMetadata->get('Profile'), $em1, relations: $rel1);
        $rel1->setEntity($p1);
        $relMap1->set($p1, $rel1);
        $p1->set(['id' => 'c1', 'name' => 'Orig', 'accountId' => 'acc1', 'deleted' => false]);
        $p1->setAsFetched();

        $accDeleted = new BaseEntity('Account', $ormMetadata->get('Account'), $em1);
        $accDeleted->set(['id' => 'acc2', 'deleted' => false]);
        $accDeleted->setAsFetched();

        $rel1->set('account', $accDeleted);
        $p1->clear('accountId');
        $p1->set('name', 'Changed');

        $repo1->save($p1);

        $lockedAccountAcc1 = false;
        foreach ($clearedSelects as $sel) {
            if (($sel['from'] ?? null) === 'Account' && (($sel['whereClause']['id'] ?? null) === 'acc1')) {
                $lockedAccountAcc1 = true;
            }
        }
        $this->assertFalse($lockedAccountAcc1, 'Round-30 #2: Cleared-FK update must NOT lock previous parent acc1 inside active tx after locking child.');
        $this->assertCount(1, $clearedUpdates, 'Only non-FK name update may run; no revert UPDATE accountId=NULL.');
        $this->assertSame(['name' => 'Changed'], $clearedUpdates[0]['set'] ?? []);

        // 2. Round-30 #4 (MEDIUM KEEP_NEW re-save): Entity saved with KEEP_NEW (isNew=true, isSaved=true)
        //    must include its own ID in preLockBelongsToHasOneTargets() childDirectIds.
        $keepNewSelects = [];
        $execKeepNew = $this->createMock(QueryExecutor::class);
        $execKeepNew->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$keepNewSelects): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $keepNewSelects[] = $q->getRaw();
                    $stmt->method('fetch')->willReturn(false);
                    $stmt->method('fetchAll')->willReturn([]);

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update || $q instanceof \Espo\ORM\Query\Insert) {
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );

        $relMap2 = new RelationsMap();
        $mapper2 = new BaseMapper($pdo, $this->createMock(EntityFactory::class), $this->createMock(CollectionFactory::class), $ormMetadata, $execKeepNew, $tm, $relMap2);
        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($tm);
        $em2->method('getMapper')->willReturn($mapper2);
        $em2->method('getDefs')->willReturn($defs);
        $em2->method('getQueryExecutor')->willReturn($execKeepNew);
        $repo2 = new RDBRepository('Profile', $em2, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $relMap2);

        $rel2 = new RDBRelations($em2);
        $pKeepNew = new BaseEntity('Profile', $ormMetadata->get('Profile'), $em2, relations: $rel2);
        $rel2->setEntity($pKeepNew);
        $relMap2->set($pKeepNew, $rel2);
        $pKeepNew->set(['id' => 'c1', 'name' => 'First', 'deleted' => false]);
        $repo2->save($pKeepNew, [\Espo\ORM\Repository\Option\SaveOption::KEEP_NEW => true]);
        $this->assertTrue($pKeepNew->isNew());
        $this->assertTrue($pKeepNew->isSaved());

        $keepNewSelects = [];
        $pKeepNew->set('name', 'Second');
        $rel2->set('account', $accDeleted);
        $repo2->save($pKeepNew);

        $profilePreLock = null;
        foreach ($keepNewSelects as $sel) {
            if (($sel['from'] ?? null) === 'Profile') {
                $profilePreLock = $sel;
                break;
            }
        }
        $this->assertNotNull($profilePreLock);
        $this->assertArrayHasKey(
            'OR',
            $profilePreLock['whereClause'] ?? [],
            'Round-30 #4: KEEP_NEW re-save (isNew=true, isSaved=true) must include entity ID c1 alongside current owners in child preLock.'
        );

        // 3. Round-30 #5 (MEDIUM notNull=>true INSERT failed relate): Must throw RuntimeException to abort & roll back tx
        //    instead of issuing UPDATE SET accountId = NULL on a NOT NULL column.
        $strictUpdates = [];
        $execStrict = $this->createMock(QueryExecutor::class);
        $execStrict->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$strictUpdates): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $stmt->method('fetch')->willReturn(false);
                    $stmt->method('fetchAll')->willReturn([]);

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $strictUpdates[] = $q->getRaw();
                    $stmt->method('rowCount')->willReturn(1);
                } elseif ($q instanceof \Espo\ORM\Query\Insert) {
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );

        $relMap3 = new RelationsMap();
        $mapper3 = new BaseMapper($pdo, $this->createMock(EntityFactory::class), $this->createMock(CollectionFactory::class), $ormMetadata, $execStrict, $tm, $relMap3);
        $em3 = $this->createMock(EntityManager::class);
        $em3->method('getTransactionManager')->willReturn($tm);
        $em3->method('getMapper')->willReturn($mapper3);
        $em3->method('getDefs')->willReturn($defs);
        $em3->method('getQueryExecutor')->willReturn($execStrict);
        $repo3 = new RDBRepository('StrictProfile', $em3, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $relMap3);

        $rel3 = new RDBRelations($em3);
        $pStrict = new BaseEntity('StrictProfile', $ormMetadata->get('StrictProfile'), $em3, relations: $rel3);
        $rel3->setEntity($pStrict);
        $relMap3->set($pStrict, $rel3);
        $pStrict->set(['id' => 'sp-1', 'name' => 'Strict', 'deleted' => false]);
        $rel3->set('account', $accDeleted);

        $threwStrict = false;
        try {
            $repo3->save($pStrict);
        } catch (RuntimeException) {
            $threwStrict = true;
        }
        $this->assertTrue($threwStrict, 'Round-30 #5: Failed relate on notNull=true 1:1 FK must throw RuntimeException to roll back tx.');
        $this->assertSame([], $strictUpdates, 'Round-30 #5: Must NOT execute UPDATE SET accountId=NULL on notNull=true column.');

        // 4. R1-1 (Non-HAS_ONE BELONGS_TO written by mapper->update() must still revert DB on failed relate):
        //    Contact.account -> Account.contacts (HAS_MANY). When caller stages account=$accDeleted ('acc3')
        //    AND sets accountId='acc2' (so $setId !== $related->getId()), mapper->update() writes 'acc2' to DB;
        //    if relateWithResult() fails, DB MUST still revert back to previous 'acc1' (no DB/entity divergence!).
        $nonHasOneMeta = new Metadata(new class () implements MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Account' => [
                        'attributes' => ['id' => ['type' => Entity::ID], 'deleted' => ['type' => Entity::BOOL, 'default' => false]],
                        'relations' => ['contacts' => ['type' => Entity::HAS_MANY, 'entity' => 'Contact', 'foreignKey' => 'accountId', 'foreign' => 'account']],
                    ],
                    'Contact' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'accountId' => ['type' => Entity::FOREIGN_ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => ['account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId', 'foreign' => 'contacts']],
                    ],
                ];
            }
        });
        $nonHasOneDefs = new Defs(new DefsData($nonHasOneMeta));
        $nonHasOneUpdates = [];
        $execNonHasOne = $this->createMock(QueryExecutor::class);
        $execNonHasOne->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$nonHasOneUpdates): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $nonHasOneUpdates[] = $q->getRaw();
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );

        $relMap4 = new RelationsMap();
        $mapper4 = $this->createMock(\Espo\ORM\Mapper\RDBMapper::class);
        $mapper4->method('update')->willReturnCallback(static function (Entity $e) use (&$nonHasOneUpdates): void {
            if ($e->isAttributeChanged('accountId')) {
                $nonHasOneUpdates[] = ['in' => 'Contact', 'set' => ['accountId' => $e->get('accountId')]];
            }
        });
        $mapper4->method('relate')->willReturn(false);

        $em4 = $this->createMock(EntityManager::class);
        $em4->method('getTransactionManager')->willReturn($tm);
        $em4->method('getMapper')->willReturn($mapper4);
        $em4->method('getDefs')->willReturn($nonHasOneDefs);
        $em4->method('getQueryExecutor')->willReturn($execNonHasOne);
        $repo4 = new RDBRepository('Contact', $em4, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $relMap4);

        $rel4 = new RDBRelations($em4);
        $c1 = new BaseEntity('Contact', $nonHasOneMeta->get('Contact'), $em4, relations: $rel4);
        $rel4->setEntity($c1);
        $relMap4->set($c1, $rel4);
        $c1->set(['id' => 'ct-1', 'accountId' => 'acc1', 'deleted' => false]);
        $c1->setAsFetched();

        $acc3 = new BaseEntity('Account', $nonHasOneMeta->get('Account'), $em4);
        $acc3->set(['id' => 'acc3', 'deleted' => false]);
        $acc3->setAsFetched();

        // Simulate beforeSave or caller mutating accountId to 'acc2' while relation 'account' is staged to 'acc3'.
        $hook4 = $this->createMock(HookMediator::class);
        $hook4->method('beforeSave')->willReturnCallback(static function (Entity $e) use ($rel4, $acc3): void {
            $rel4->set('account', $acc3);
            $saved = $rel4->captureSetData();
            $e->set('accountId', 'acc2');
            $rel4->restoreSetData($saved);
        });
        $repo4 = new RDBRepository('Contact', $em4, $this->createMock(EntityFactory::class), $hook4, $relMap4);

        $repo4->save($c1);

        $this->assertCount(2, $nonHasOneUpdates, 'R1-1: Non-HAS_ONE BELONGS_TO written by mapper->update() must issue DB revert UPDATE on failed relate.');
        $this->assertSame('acc2', $nonHasOneUpdates[0]['set']['accountId'] ?? null);
        $this->assertSame('acc1', $nonHasOneUpdates[1]['set']['accountId'] ?? null, 'R1-1: DB revert UPDATE must restore previous accountId=acc1.');
        $this->assertSame('acc1', $c1->get('accountId'));
        $this->assertSame('acc1', $c1->getFetched('accountId'));
    }

    public function testRound32HasOneAutoTransactionPreLockForUpdateAndUpdateDeferralOrder(): void
    {
        $ormMetadata = new Metadata(new class () implements MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Account' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'name' => ['type' => Entity::VARCHAR],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                            'profileId' => ['type' => Entity::FOREIGN_ID, 'notStorable' => true],
                        ],
                        'relations' => [
                            'profile' => [
                                'type' => Entity::HAS_ONE,
                                'entity' => 'Profile',
                                'foreignKey' => 'accountId',
                                'foreign' => 'account',
                            ],
                            'primaryChild' => [
                                'type' => Entity::HAS_ONE,
                                'entity' => 'CustomChild',
                                'foreignKey' => 'secondaryId',
                                'foreign' => 'primary',
                            ],
                        ],
                    ],
                    'Profile' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'accountId' => ['type' => Entity::FOREIGN_ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'account' => [
                                'type' => Entity::BELONGS_TO,
                                'entity' => 'Account',
                                'key' => 'accountId',
                                'foreign' => 'profile',
                            ],
                        ],
                    ],
                    'Node' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'name' => ['type' => Entity::VARCHAR],
                            'parentId' => ['type' => Entity::FOREIGN_ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'child' => [
                                'type' => Entity::HAS_ONE,
                                'entity' => 'Node',
                                'foreignKey' => 'parentId',
                                'foreign' => 'parent',
                            ],
                            'parent' => [
                                'type' => Entity::BELONGS_TO,
                                'entity' => 'Node',
                                'key' => 'parentId',
                                'foreign' => 'child',
                            ],
                        ],
                    ],
                    'Team' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'children' => [
                                'type' => Entity::HAS_MANY,
                                'entity' => 'CustomChild',
                                'foreignKey' => 'teamRefId',
                                'foreign' => 'secondary',
                            ],
                        ],
                    ],
                    'CustomChild' => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'secondaryId' => ['type' => Entity::FOREIGN_ID],
                            'teamRefId' => ['type' => Entity::FOREIGN_ID],
                            'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        ],
                        'relations' => [
                            'primary' => [
                                'type' => Entity::BELONGS_TO,
                                'entity' => 'Account',
                                'key' => 'secondaryId',
                                'foreign' => 'primaryChild',
                            ],
                            'secondary' => [
                                'type' => Entity::BELONGS_TO,
                                'entity' => 'Team',
                                'key' => 'teamRefId',
                                'foreign' => 'children',
                            ],
                        ],
                    ],
                ];
            }
        });
        $defs = new Defs(new DefsData($ormMetadata));

        $makeTm = function (int &$beginCount, int &$rollbackCount): array {
            $inTx = false;
            $pdo = $this->createMock(PDO::class);
            $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx, &$beginCount): bool {
                $inTx = true;
                $beginCount++;

                return true;
            });
            $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
                $inTx = false;

                return true;
            });
            $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx, &$rollbackCount): bool {
                $inTx = false;
                $rollbackCount++;

                return true;
            });
            $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
                return $inTx;
            });

            $qc = $this->createMock(QueryComposer::class);
            $qc->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
            $qc->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
            $qc->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');

            return [$pdo, new TransactionManager($pdo, $qc)];
        };

        // 1. Round-32 H4a: Staged HAS_ONE (including explicit null unrelate and beforeSave-staged HAS_ONE)
        //    with transactionalSave=false MUST auto-wrap in a transaction and use ORDER BY id FOR UPDATE for $previous,
        //    locking Parent FIRST even when parent has 0 dirty columns.
        $beginCount1 = 0;
        $rollbackCount1 = 0;
        [$pdo1, $tm1] = $makeTm($beginCount1, $rollbackCount1);

        $opLog1 = [];
        $exec1 = $this->createMock(QueryExecutor::class);
        $exec1->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$opLog1): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $raw = $q->getRaw();
                    $opLog1[] = [
                        'op' => 'select',
                        'from' => $raw['from'] ?? null,
                        'forUpdate' => !empty($raw['forUpdate']),
                        'order' => $raw['orderBy'] ?? null,
                        'where' => $raw['whereClause'] ?? null,
                    ];
                    $stmt->method('fetch')->willReturn(['id' => 'acc-1']);
                    $stmt->method('fetchAll')->willReturn([['id' => 'acc-1']]);

                    return $stmt;
                }
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $opLog1[] = ['op' => 'update', 'in' => $q->getRaw()['in'] ?? null];
                    $stmt->method('rowCount')->willReturn(1);
                }

                return $stmt;
            }
        );

        $previousQueryLog = [];
        $profileRepo1 = $this->createMock(RDBRepository::class);
        $profileRepo1->method('where')->willReturnCallback(
            function (array $w) use (&$previousQueryLog, &$opLog1): \Espo\ORM\Repository\RDBSelectBuilder {
                $entry = ['where' => $w, 'order' => null, 'forUpdate' => false];
                $sb = $this->createMock(\Espo\ORM\Repository\RDBSelectBuilder::class);
                $sb->method('order')->willReturnCallback(static function (string $col) use ($sb, &$entry): \Espo\ORM\Repository\RDBSelectBuilder {
                    $entry['order'] = $col;

                    return $sb;
                });
                $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$entry): \Espo\ORM\Repository\RDBSelectBuilder {
                    $entry['forUpdate'] = true;

                    return $sb;
                });
                $sb->method('findOne')->willReturnCallback(static function () use (&$entry, &$previousQueryLog, &$opLog1): ?Entity {
                    $previousQueryLog[] = $entry;
                    $opLog1[] = ['op' => 'prev-findOne', 'forUpdate' => $entry['forUpdate'], 'order' => $entry['order']];

                    return null;
                });

                return $sb;
            }
        );

        $relMap1 = new RelationsMap();
        $mapper1 = $this->createMock(\Espo\ORM\Mapper\RDBMapper::class);
        $mapper1->method('relate')->willReturn(true);

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getTransactionManager')->willReturn($tm1);
        $em1->method('getMapper')->willReturn($mapper1);
        $em1->method('getDefs')->willReturn($defs);
        $em1->method('getQueryExecutor')->willReturn($exec1);
        $em1->method('getRDBRepository')->with('Profile')->willReturn($profileRepo1);

        $repo1 = new RDBRepository('Account', $em1, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $relMap1);

        $accRel1 = new RDBRelations($em1);
        $acc1 = new BaseEntity('Account', $ormMetadata->get('Account'), $em1, relations: $accRel1);
        $accRel1->setEntity($acc1);
        $relMap1->set($acc1, $accRel1);
        $acc1->set(['id' => 'acc-1', 'name' => 'CleanParent', 'deleted' => false]);
        $acc1->setAsFetched();

        $prof2 = new BaseEntity('Profile', $ormMetadata->get('Profile'), $em1);
        $prof2->set(['id' => 'prof-2', 'accountId' => null, 'deleted' => false]);
        $prof2->setAsFetched();

        // No dirty scalar columns on $acc1 — ONLY HAS_ONE relation staged!
        $accRel1->set('profile', $prof2);
        $repo1->save($acc1);

        $this->assertSame(1, $beginCount1, 'Round-32 H4a: Staged HAS_ONE save with transactionalSave=false must auto-wrap in a transaction.');
        $this->assertCount(1, $previousQueryLog);
        $this->assertTrue($previousQueryLog[0]['forUpdate'], 'Round-32 H4a: saveSetRelationHasOne() must read $previous with FOR UPDATE (InnoDB current read).');
        $this->assertSame('id', $previousQueryLog[0]['order'], 'Round-32 H4a: saveSetRelationHasOne() must order $previous FOR UPDATE by id.');
        $this->assertGreaterThanOrEqual(3, count($opLog1));
        $this->assertSame('select', $opLog1[0]['op'], 'Round-32 H4a: Parent row must be pre-locked BEFORE child table lock / $previous read.');
        $this->assertSame('Account', $opLog1[0]['from']);
        $this->assertTrue($opLog1[0]['forUpdate']);
        $this->assertSame('select', $opLog1[1]['op'], 'Round-32 H4a: Non-self HAS_ONE child table must pre-lock both target ID and current children in ONE ORDER BY id FOR UPDATE.');
        $this->assertSame('Profile', $opLog1[1]['from']);
        $this->assertTrue($opLog1[1]['forUpdate']);
        $this->assertSame('prev-findOne', $opLog1[2]['op']);

        // Also test explicit unrelate (HAS_ONE set to null) wraps in a transaction when transactionalSave=false.
        $accRel1->set('profile', null);
        $repo1->save($acc1);
        $this->assertSame(2, $beginCount1, 'Round-32 H4a: Staged HAS_ONE null unrelate must also auto-wrap in a transaction.');

        // Also test beforeSave() staging a HAS_ONE relation when transactionalSave=false.
        $hookStageHasOne = $this->createMock(HookMediator::class);
        $hookStageHasOne->method('beforeSave')->willReturnCallback(static function (Entity $e) use ($accRel1, $prof2): void {
            $accRel1->set('profile', $prof2);
        });
        $repo1Hook = new RDBRepository('Account', $em1, $this->createMock(EntityFactory::class), $hookStageHasOne, $relMap1);
        $repo1Hook->save($acc1);
        $this->assertSame(3, $beginCount1, 'Round-32 H4a: beforeSave()-staged HAS_ONE must auto-wrap writeAndRelate in a transaction.');

        // 2. Round-32 H4b: Self-referencing HAS_ONE (Node 'b' sets child = Node 'a', where 'a' < 'b')
        //    must pre-lock ['a', 'b'] + current children (parentId = 'b') in ONE ascending ORDER BY id FOR UPDATE
        //    BEFORE mapper->update() touches 'b'.
        $beginCount2 = 0;
        $rollbackCount2 = 0;
        [$pdo2, $tm2] = $makeTm($beginCount2, $rollbackCount2);

        $selfOps = [];
        $exec2 = $this->createMock(QueryExecutor::class);
        $exec2->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$selfOps): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $selfOps[] = ['op' => 'select', 'raw' => $q->getRaw()];
                    $stmt->method('fetchAll')->willReturn([['id' => 'a'], ['id' => 'b']]);

                    return $stmt;
                }
                $stmt->method('fetchAll')->willReturn([]);

                return $stmt;
            }
        );

        $nodeRepo2Mock = $this->createMock(RDBRepository::class);
        $nodeSb2 = $this->createMock(\Espo\ORM\Repository\RDBSelectBuilder::class);
        $nodeSb2->method('order')->willReturnSelf();
        $nodeSb2->method('forUpdate')->willReturnSelf();
        $nodeSb2->method('findOne')->willReturn(null);
        $nodeRepo2Mock->method('where')->willReturn($nodeSb2);

        $mapper2 = $this->createMock(\Espo\ORM\Mapper\RDBMapper::class);
        $mapper2->method('update')->willReturnCallback(static function (Entity $e) use (&$selfOps): void {
            $selfOps[] = ['op' => 'mapper-update', 'id' => $e->getId()];
        });
        $mapper2->method('relate')->willReturn(true);

        $relMap2 = new RelationsMap();
        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($tm2);
        $em2->method('getMapper')->willReturn($mapper2);
        $em2->method('getDefs')->willReturn($defs);
        $em2->method('getQueryExecutor')->willReturn($exec2);
        $em2->method('getRDBRepository')->with('Node')->willReturn($nodeRepo2Mock);

        $repo2 = new RDBRepository('Node', $em2, $this->createMock(EntityFactory::class), $this->createMock(HookMediator::class), $relMap2);

        $nodeRel = new RDBRelations($em2);
        $nodeB = new BaseEntity('Node', $ormMetadata->get('Node'), $em2, relations: $nodeRel);
        $nodeRel->setEntity($nodeB);
        $relMap2->set($nodeB, $nodeRel);
        $nodeB->set(['id' => 'b', 'name' => 'OldB', 'parentId' => null, 'deleted' => false]);
        $nodeB->setAsFetched();

        $nodeA = new BaseEntity('Node', $ormMetadata->get('Node'), $em2);
        $nodeA->set(['id' => 'a', 'name' => 'NodeA', 'parentId' => null, 'deleted' => false]);
        $nodeA->setAsFetched();

        $nodeB->set('name', 'NewB');
        $nodeRel->set('child', $nodeA);
        $repo2->save($nodeB);

        $this->assertGreaterThanOrEqual(2, count($selfOps));
        $this->assertSame('select', $selfOps[0]['op'], 'Round-32 H4b: Self-ref HAS_ONE unified pre-lock must run BEFORE mapper->update().');
        $this->assertSame('mapper-update', $selfOps[1]['op']);
        $rawSelfLock = $selfOps[0]['raw'];
        $this->assertSame('Node', $rawSelfLock['from'] ?? null);
        $this->assertTrue(!empty($rawSelfLock['forUpdate']));
        $this->assertSame([['id', 'ASC']], $rawSelfLock['orderBy'] ?? null);
        $orClauses = $rawSelfLock['whereClause']['OR'] ?? [];
        $this->assertSame(['a', 'b'], $orClauses[0]['id'] ?? null, 'Self-ref HAS_ONE must pre-lock both target a and entity b in ascending ID order.');
        $this->assertSame(['b'], $orClauses[1]['parentId'] ?? null, 'Self-ref HAS_ONE must also lock current child rows where parentId = b.');

        // 3. QA 07:17 UPDATE deferral ordering: CustomChild has primary (BELONGS_TO->HAS_ONE, FK='secondaryId')
        //    and secondary (BELONGS_TO->HAS_MANY, FK='teamRefId'). Deferring 'secondaryId' triggers
        //    $entity->set('secondaryId', $fetched) -> $relations->reset('secondary').
        //    restoreSetData() MUST run BEFORE collectWrittenStagedBelongsToFkAttributes() so 'teamRefId' is
        //    recorded as written and reverted in DB when relate('secondary', ...) fails.
        $beginCount3 = 0;
        $rollbackCount3 = 0;
        [$pdo3, $tm3] = $makeTm($beginCount3, $rollbackCount3);

        $customUpdates = [];
        $exec3 = $this->createMock(QueryExecutor::class);
        $exec3->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$customUpdates): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Update) {
                    $customUpdates[] = $q->getRaw();
                    $stmt->method('rowCount')->willReturn(1);
                } else {
                    $stmt->method('fetchAll')->willReturn([]);
                }

                return $stmt;
            }
        );

        $mapper3 = $this->createMock(\Espo\ORM\Mapper\RDBMapper::class);
        $mapper3->method('update')->willReturnCallback(static function (Entity $e) use (&$customUpdates): void {
            $set = [];
            if ($e->isAttributeChanged('teamRefId')) {
                $set['teamRefId'] = $e->get('teamRefId');
            }
            if ($set !== []) {
                $customUpdates[] = ['in' => 'CustomChild', 'set' => $set];
            }
        });
        $mapper3->method('relate')->willReturnCallback(
            static fn (Entity $e, string $relName): bool => $relName === 'primary'
        );

        $relMap3 = new RelationsMap();
        $em3 = $this->createMock(EntityManager::class);
        $em3->method('getTransactionManager')->willReturn($tm3);
        $em3->method('getMapper')->willReturn($mapper3);
        $em3->method('getDefs')->willReturn($defs);
        $em3->method('getQueryExecutor')->willReturn($exec3);

        $accTarget = new BaseEntity('Account', $ormMetadata->get('Account'), $em3);
        $accTarget->set(['id' => 'acc-new', 'deleted' => false]);
        $accTarget->setAsFetched();

        $teamTarget = new BaseEntity('Team', $ormMetadata->get('Team'), $em3);
        $teamTarget->set(['id' => 'team-gone', 'deleted' => false]);
        $teamTarget->setAsFetched();

        $childRel = new RDBRelations($em3);
        $child = new BaseEntity('CustomChild', $ormMetadata->get('CustomChild'), $em3, relations: $childRel);
        $childRel->setEntity($child);
        $relMap3->set($child, $childRel);
        $child->set(['id' => 'cc-1', 'secondaryId' => 'acc-old', 'teamRefId' => 'team-old', 'deleted' => false]);
        $child->setAsFetched();

        $hook3 = $this->createMock(HookMediator::class);
        $hook3->method('beforeSave')->willReturnCallback(static function (Entity $e) use ($childRel, $accTarget, $teamTarget): void {
            $childRel->set('primary', $accTarget);
            $childRel->set('secondary', $teamTarget);
            $saved = $childRel->captureSetData();
            $e->set('secondaryId', 'acc-new');
            $e->set('teamRefId', 'team-written');
            $childRel->restoreSetData($saved);
        });

        $repo3 = new RDBRepository('CustomChild', $em3, $this->createMock(EntityFactory::class), $hook3, $relMap3);
        $repo3->save($child);

        $this->assertCount(
            2,
            $customUpdates,
            'QA 07:17: restoreSetData() before collectWrittenStagedBelongsToFkAttributes() must detect teamRefId as written and revert it on failed relate.'
        );
        $this->assertSame('team-written', $customUpdates[0]['set']['teamRefId'] ?? null);
        $this->assertSame('team-old', $customUpdates[1]['set']['teamRefId'] ?? null);

        // 4. QA 06:06: BaseMapper single-row parent FOR UPDATE locks must closeCursor().
        $closeCursorCalls = 0;
        $execCursor = $this->createMock(QueryExecutor::class);
        $execCursor->method('execute')->willReturnCallback(
            function (\Espo\ORM\Query\Query $q) use (&$closeCursorCalls): \PDOStatement {
                $stmt = $this->createMock(\PDOStatement::class);
                if ($q instanceof \Espo\ORM\Query\Select) {
                    $raw = $q->getRaw();
                    if (($raw['from'] ?? null) === 'Account') {
                        $stmt->method('fetch')->willReturn(['id' => 'acc-1']);
                        $stmt->method('closeCursor')->willReturnCallback(static function () use (&$closeCursorCalls): bool {
                            $closeCursorCalls++;

                            return true;
                        });
                    } else {
                        $stmt->method('fetchAll')->willReturn([['id' => 'prof-2', 'accountId' => null]]);
                    }

                    return $stmt;
                }
                $stmt->method('rowCount')->willReturn(1);

                return $stmt;
            }
        );

        $beginCount4 = 0;
        $rollbackCount4 = 0;
        [$pdo4, $tm4] = $makeTm($beginCount4, $rollbackCount4);
        $baseMapper = new BaseMapper(
            $pdo4,
            $this->createMock(EntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $ormMetadata,
            $execCursor,
            $tm4,
            new RelationsMap()
        );
        $this->assertTrue($baseMapper->relate($acc1, 'profile', $prof2));
        $this->assertTrue($baseMapper->relate($prof2, 'account', $acc1));
        $this->assertSame(2, $closeCursorCalls, 'QA 06:06: BaseMapper single-row parent FOR UPDATE locks (HAS_ONE & BELONGS_TO->HAS_ONE) must closeCursor().');
    }
}
