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

namespace tests\unit\Espo\Core\FieldProcessing\LinkParent;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\LinkParent\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\ORM\BaseEntity;
use Espo\ORM\Collection;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\Type\AttributeType;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class LoaderTest extends TestCase
{
    private Loader $loader;
    /** @var OrmDefs&MockObject */
    private OrmDefs $ormDefs;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;

    protected function setUp(): void
    {
        $taskDefs = EntityDefs::fromRaw([
            'fields' => [
                'name' => [
                    'type' => FieldType::VARCHAR,
                ],
                'parent' => [
                    'type' => FieldType::LINK_PARENT,
                ],
            ],
        ], 'Task');

        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ], 'Account');

        $contactDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ], 'Contact');

        $noNameDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
            ],
        ], 'NoName');

        $phpComputedNameDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'firstName' => ['type' => AttributeType::VARCHAR],
                'lastName' => ['type' => AttributeType::VARCHAR],
                'name' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
            ],
        ], 'PhpComputedName');

        $sqlComputedNameDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'firstName' => ['type' => AttributeType::VARCHAR],
                'lastName' => ['type' => AttributeType::VARCHAR],
                'name' => [
                    'type' => AttributeType::VARCHAR,
                    'notStorable' => true,
                    'select' => ['select' => "CONCAT:(firstName, ' ', lastName)"],
                ],
            ],
        ], 'SqlComputedName');

        $foreignComputedNameDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => [
                    'type' => Entity::FOREIGN,
                    'notStorable' => true,
                ],
            ],
        ], 'ForeignComputedName');

        $relationComputedNameDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => [
                    'type' => AttributeType::VARCHAR,
                    'notStorable' => true,
                    'relation' => 'account',
                    'foreign' => 'name',
                ],
            ],
        ], 'RelationComputedName');

        $nonRdbParentDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ], 'NonRdbParent');

        $nonRdbOwnerDefs = EntityDefs::fromRaw([
            'fields' => [
                'parent' => [
                    'type' => FieldType::LINK_PARENT,
                ],
            ],
        ], 'NonRdbOwner');

        $defsMap = [
            'Task' => $taskDefs,
            'Account' => $accountDefs,
            'Contact' => $contactDefs,
            'NoName' => $noNameDefs,
            'PhpComputedName' => $phpComputedNameDefs,
            'SqlComputedName' => $sqlComputedNameDefs,
            'ForeignComputedName' => $foreignComputedNameDefs,
            'RelationComputedName' => $relationComputedNameDefs,
            'NonRdbParent' => $nonRdbParentDefs,
            'NonRdbOwner' => $nonRdbOwnerDefs,
        ];

        $this->ormDefs = $this->createMock(OrmDefs::class);
        $this->ormDefs
            ->method('hasEntity')
            ->willReturnCallback(fn (string $type): bool => isset($defsMap[$type]));
        $this->ormDefs
            ->method('getEntity')
            ->willReturnCallback(fn (string $type): EntityDefs => $defsMap[$type]);

        $this->entityManager = $this->createMock(EntityManager::class);

        $this->loader = new Loader($this->ormDefs, $this->entityManager);
    }

    /**
     * @return CoreEntity&object{loadedFields: string[]}
     */
    private function createSpyEntity(): CoreEntity
    {
        return new class ('Task', []) extends CoreEntity {
            /** @var string[] */
            public array $loadedFields = [];

            public function loadParentNameField(string $field): void
            {
                $this->loadedFields[] = $field;
            }
        };
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createTaskEntity(
        array $values,
        bool $isNew = false,
        bool $partiallyLoaded = false,
        ?EntityManager $em = null,
    ): CoreEntity {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                'parentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
            ],
        ];

        $entity = new CoreEntity('Task', $defs, $em);
        $entity->set($values);

        if (!$isNew) {
            $entity->setAsNotNew();
            $entity->setAsFetched();
        }

        if ($partiallyLoaded) {
            $entity->setAsPartiallyLoaded();
        }

        return $entity;
    }

    private function createForeignEntity(string $entityType, string $id, ?string $name): Entity
    {
        $e = new BaseEntity($entityType, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $e->set(['id' => $id, 'name' => $name]);

        return $e;
    }

    public function testImplementsBatchLoader(): void
    {
        $this->assertInstanceOf(BatchLoader::class, $this->loader);
    }

    public function testSkipsWhenSelectOmitsParentAttributes(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect(['id', 'name']);

        $this->loader->process($entity, $params);

        $this->assertSame([], $entity->loadedFields);
    }

    public function testSkipsWhenSelectIsEmpty(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect([]);

        $this->loader->process($entity, $params);

        $this->assertSame([], $entity->loadedFields);
    }

    public function testLoadsWhenSelectIsNull(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create();

        $this->loader->process($entity, $params);

        $this->assertSame(['parent'], $entity->loadedFields);
    }

    public function testLoadsWhenSelectHasWildcard(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect(['*']);

        $this->loader->process($entity, $params);

        $this->assertSame(['parent'], $entity->loadedFields);
    }

    public function testLoadsWhenSelectHasParentName(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect(['id', 'parentName']);

        $this->loader->process($entity, $params);

        $this->assertSame(['parent'], $entity->loadedFields);
    }

    public function testSkipsWhenSelectHasOnlyParentId(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect(['id', 'parentId']);

        $this->loader->process($entity, $params);

        $this->assertSame([], $entity->loadedFields);
    }

    public function testSkipsWhenSelectHasOnlyParentType(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect(['id', 'parentType']);

        $this->loader->process($entity, $params);

        $this->assertSame([], $entity->loadedFields);
    }

    public function testLoadsWhenSelectHasParentIdAndParentType(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect(['id', 'parentId', 'parentType']);

        $this->loader->process($entity, $params);

        $this->assertSame(['parent'], $entity->loadedFields);
    }

    public function testProcessBatchEmptyListDoesNotQuery(): void
    {
        $this->entityManager->expects($this->never())->method('getRepository');
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->loader->processBatch([], Params::create());
    }

    public function testProcessBatchSkipsWhenSelectOmitsParent(): void
    {
        $this->entityManager->expects($this->never())->method('getRepository');
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $task = $this->createTaskEntity([
            'id' => 't1',
            'parentId' => 'acc1',
            'parentType' => 'Account',
        ]);

        $this->loader->processBatch([$task], Params::create()->withSelect(['id', 'name']));
        $this->loader->processBatch([$task], Params::create()->withSelect(['id', 'parentId']));
        $this->loader->processBatch([$task], Params::create()->withSelect(['id', 'parentType']));

        $this->assertFalse($task->has('parentName'));
    }

    public function testProcessBatchGroupsByParentTypeDeduplicatesAndPreservesFetchedSemantics(): void
    {
        $t1 = $this->createTaskEntity(['id' => 't1', 'parentId' => 'acc1', 'parentType' => 'Account']);
        $t2 = $this->createTaskEntity(['id' => 't2', 'parentId' => 'acc1', 'parentType' => 'Account']);
        $t3 = $this->createTaskEntity(['id' => 't3', 'parentId' => '12345', 'parentType' => 'Account']);
        $t4 = $this->createTaskEntity(['id' => 't4', 'parentId' => 'con1', 'parentType' => 'Contact']);
        $t5 = $this->createTaskEntity(['id' => 't5', 'parentId' => 'missing', 'parentType' => 'Account']);
        $t6 = $this->createTaskEntity(['id' => 't6', 'parentId' => null, 'parentType' => null]);
        $t7 = $this->createTaskEntity(['id' => 't7', 'parentId' => 'u1', 'parentType' => 'UnknownType']);
        $t8 = $this->createTaskEntity(['id' => 't8', 'parentId' => 'nn1', 'parentType' => 'NoName']);

        // New entity -> should NOT setFetched
        $tNew = $this->createTaskEntity(['id' => 'tNew', 'parentId' => 'acc1', 'parentType' => 'Account'], isNew: true);
        // Changed parentId -> should NOT setFetched
        $tChanged = $this->createTaskEntity(['id' => 'tChg', 'parentId' => 'oldAcc', 'parentType' => 'Account']);
        $tChanged->set('parentId', 'acc1');

        $queriedIdsByType = [];

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array($type, ['Account', 'Contact', 'NoName'], true));

        $makeRepo = function (string $type, array $returnEntities) use (&$queriedIdsByType): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('select')->with(['id', 'name'])->willReturnSelf();
            $builder->method('where')->willReturnCallback(
                function (array $clause) use ($type, &$queriedIdsByType, $builder): RDBSelectBuilder {
                    $queriedIdsByType[$type][] = $clause['id'];

                    return $builder;
                }
            );
            $builder->method('sth')->willReturnSelf();
            $builder->method('find')->willReturn(new EntityCollection($returnEntities, $type));

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('select')->with(['id', 'name'])->willReturn($builder);

            return $repo;
        };

        $accountRepo = $makeRepo('Account', [
            $this->createForeignEntity('Account', 'acc1', 'Acme Corp'),
            $this->createForeignEntity('Account', '12345', 'Numeric Account'),
        ]);
        $contactRepo = $makeRepo('Contact', [
            $this->createForeignEntity('Contact', 'con1', 'Jane Doe'),
        ]);

        $this->entityManager
            ->method('getRepository')
            ->willReturnCallback(function (string $type) use ($accountRepo, $contactRepo): RDBRepository {
                if ($type === 'Account') {
                    return $accountRepo;
                }
                if ($type === 'Contact') {
                    return $contactRepo;
                }

                $this->fail("Unexpected repository query for $type");
            });

        $this->loader->processBatch(
            [$t1, $t2, $t3, $t4, $t5, $t6, $t7, $t8, $tNew, $tChanged],
            Params::create()->withSelect(['id', 'parentId', 'parentType', 'parentName']),
        );

        // Deduplicated and strict string values (PG 17 safety for '12345')
        $this->assertSame([['acc1', '12345', 'missing']], $queriedIdsByType['Account']);
        $this->assertSame([['con1']], $queriedIdsByType['Contact']);
        $this->assertArrayNotHasKey('NoName', $queriedIdsByType);

        $this->assertSame('Acme Corp', $t1->get('parentName'));
        $this->assertSame('Acme Corp', $t1->getFetched('parentName'));
        $this->assertSame('Acme Corp', $t2->get('parentName'));
        $this->assertSame('Numeric Account', $t3->get('parentName'));
        $this->assertSame('Jane Doe', $t4->get('parentName'));
        $this->assertSame('Jane Doe', $t4->getFetched('parentName'));
        $this->assertNull($t5->get('parentName'));
        $this->assertTrue($t5->hasFetched('parentName'));
        $this->assertNull($t5->getFetched('parentName'));
        $this->assertNull($t6->get('parentName'));
        $this->assertTrue($t6->hasFetched('parentName'));
        $this->assertFalse($t7->has('parentName'));
        $this->assertFalse($t8->has('parentName'));
        $this->assertFalse($t8->hasFetched('parentName'));

        $this->assertSame('Acme Corp', $tNew->get('parentName'));
        $this->assertFalse($tNew->hasFetched('parentName'));

        $this->assertSame('Acme Corp', $tChanged->get('parentName'));
        $this->assertFalse($tChanged->hasFetched('parentName'));
    }

    public function testProcessBatchGuardsMissingParentHalfOnPartiallyLoadedEntityWithoutRefetch(): void
    {
        $emForEntity = $this->createMock(EntityManager::class);
        $emForEntity->expects($this->never())->method('getRDBRepository');
        $emForEntity->expects($this->never())->method('getEntityById');

        // Partially loaded entity having ONLY id and parentId (missing parentType)
        $partial = $this->createTaskEntity(
            ['id' => 't1', 'parentId' => 'acc1'],
            isNew: false,
            partiallyLoaded: true,
            em: $emForEntity,
        );

        $this->entityManager->expects($this->never())->method('getRepository');
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->loader->processBatch([$partial], Params::create()->withSelect(['id', 'parentName']));

        $this->assertTrue($partial->isPartiallyLoaded());
        $this->assertFalse($partial->hasLoadedAttribute('parentType'));
    }

    public function testProcessBatchChunksOver1000Ids(): void
    {
        $tasks = [];
        for ($i = 1; $i <= 1005; $i++) {
            $tasks[] = $this->createTaskEntity([
                'id' => 't' . $i,
                'parentId' => 'acc' . $i,
                'parentType' => 'Account',
            ]);
        }

        $chunkSizes = [];

        $this->entityManager->method('hasRepository')->with('Account')->willReturn(true);

        $builder = $this->createMock(RDBSelectBuilder::class);
        $builder->method('select')->with(['id', 'name'])->willReturnSelf();
        $builder->method('where')->willReturnCallback(
            function (array $clause) use (&$chunkSizes, $builder): RDBSelectBuilder {
                $chunkSizes[] = count($clause['id']);

                return $builder;
            }
        );
        $builder->method('sth')->willReturnSelf();
        $builder->method('find')->willReturn(new EntityCollection([], 'Account'));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->with(['id', 'name'])->willReturn($builder);

        $this->entityManager->method('getRepository')->with('Account')->willReturn($repo);

        $this->loader->processBatch($tasks, Params::create());

        $this->assertSame([1000, 5], $chunkSizes);
    }

    public function testProcessBatchSkipsNonStringOrIntParentIdWithoutWarning(): void
    {
        $tValid = $this->createTaskEntity([
            'id' => 't1',
            'parentId' => 'acc1',
            'parentType' => 'Account',
        ]);
        $tBadObject = $this->createTaskEntity([
            'id' => 't2',
            'parentId' => (object) ['bad' => true],
            'parentType' => 'Account',
        ]);
        $tBadArray = $this->createTaskEntity([
            'id' => 't3',
            'parentId' => ['bad'],
            'parentType' => 'Account',
        ]);

        $queriedIds = [];

        $this->entityManager->method('hasRepository')->with('Account')->willReturn(true);

        $builder = $this->createMock(RDBSelectBuilder::class);
        $builder->method('select')->with(['id', 'name'])->willReturnSelf();
        $builder->method('where')->willReturnCallback(
            function (array $clause) use (&$queriedIds, $builder): RDBSelectBuilder {
                $queriedIds[] = $clause['id'];

                return $builder;
            }
        );
        $builder->method('sth')->willReturnSelf();
        $builder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Account', 'acc1', 'Acme Corp'),
        ], 'Account'));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->with(['id', 'name'])->willReturn($builder);

        $this->entityManager->method('getRepository')->with('Account')->willReturn($repo);

        $this->loader->processBatch(
            [$tValid, $tBadObject, $tBadArray],
            Params::create()->withSelect(['id', 'parentId', 'parentType', 'parentName']),
        );

        $this->assertSame([['acc1']], $queriedIds);
        $this->assertSame('Acme Corp', $tValid->get('parentName'));
        $this->assertFalse($tBadObject->has('parentName'));
        $this->assertFalse($tBadArray->has('parentName'));
    }

    public function testProcessBatchLoadsPartiallyLoadedEntitiesWhenParentNameSelectedWithoutParentIdAndType(): void
    {
        // Partially loaded Tasks fetched with select(['id', 'name']) only -> parentId & parentType are NOT in container,
        // yet caller explicitly asked for parentName (or omitted select). Must batch-fetch [id, parentId, parentType]
        // and then batch-fetch parent names, achieving 100% parity with single-entity process() without N+1 SELECT *!
        $t1 = $this->createTaskEntity(['id' => 't1'], partiallyLoaded: true);
        $t2 = $this->createTaskEntity(['id' => 't2'], partiallyLoaded: true);
        $t3 = $this->createTaskEntity(['id' => 't3'], partiallyLoaded: true);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array($type, ['Task', 'Account'], true));

        $taskHydrated1 = $this->createTaskEntity(['id' => 't1', 'parentId' => 'acc1', 'parentType' => 'Account']);
        $taskHydrated2 = $this->createTaskEntity(['id' => 't2', 'parentId' => 'acc1', 'parentType' => 'Account']);
        $taskHydrated3 = $this->createTaskEntity(['id' => 't3', 'parentId' => null, 'parentType' => null]);

        $taskSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $taskSelectBuilder->method('sth')->willReturnSelf();
        $taskSelectBuilder->method('find')->willReturn(new EntityCollection([$taskHydrated1, $taskHydrated2, $taskHydrated3], 'Task'));

        $capturedTaskQuery = null;
        $taskRepo = $this->createMock(RDBRepository::class);
        $taskRepo->expects($this->once())->method('clone')->willReturnCallback(
            function (\Espo\ORM\Query\Select $query) use (&$capturedTaskQuery, $taskSelectBuilder): RDBSelectBuilder {
                $capturedTaskQuery = $query;

                return $taskSelectBuilder;
            }
        );

        $accountSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $accountSelectBuilder->method('select')->with(['id', 'name'])->willReturnSelf();
        $accountSelectBuilder->expects($this->once())->method('where')->with(['id' => ['acc1']])->willReturnSelf();
        $accountSelectBuilder->method('sth')->willReturnSelf();
        $accountSelectBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Account', 'acc1', 'Acme Corp'),
        ], 'Account'));

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('select')->with(['id', 'name'])->willReturn($accountSelectBuilder);

        $this->entityManager
            ->method('getRepository')
            ->willReturnMap([
                ['Task', $taskRepo],
                ['Account', $accountRepo],
            ]);

        $this->loader->processBatch(
            [$t1, $t2, $t3],
            Params::create()->withSelect(['id', 'parentName']),
        );

        $this->assertInstanceOf(\Espo\ORM\Query\Select::class, $capturedTaskQuery);
        $this->assertTrue($capturedTaskQuery->getRaw()['withDeleted'] ?? false, 'Partial-load batch query must include withDeleted()');
        $this->assertSame(['id', 'parentId', 'parentType'], $capturedTaskQuery->getRaw()['select'] ?? null);
        $this->assertSame(['id' => ['t1', 't2', 't3']], $capturedTaskQuery->getRaw()['whereClause'] ?? null);
        $this->assertSame('Acme Corp', $t1->get('parentName'));
        $this->assertSame('Acme Corp', $t1->getFetched('parentName'));
        $this->assertSame('Acme Corp', $t2->get('parentName'));
        $this->assertNull($t3->get('parentName'));
        $this->assertTrue($t1->isPartiallyLoaded(), 'Must NOT trigger SELECT * full-entity refetch on partial entities');
    }

    public function testProcessBatchSkipsDbFetchWhenLoadedParentHalfIsFalsyOnPartialEntity(): void
    {
        $tNullId = $this->createTaskEntity(['id' => 't1', 'parentId' => null], partiallyLoaded: true);
        $tNullType = $this->createTaskEntity(['id' => 't2', 'parentType' => null], partiallyLoaded: true);

        $this->entityManager->method('hasRepository')->with('Task')->willReturn(true);
        $this->entityManager->expects($this->never())->method('getRepository');
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->loader->processBatch(
            [$tNullId, $tNullType],
            Params::create()->withSelect(['id', 'parentName']),
        );

        $this->assertNull($tNullId->get('parentName'));
        $this->assertTrue($tNullId->hasFetched('parentName'));
        $this->assertNull($tNullType->get('parentName'));
        $this->assertTrue($tNullType->hasFetched('parentName'));
        $this->assertTrue($tNullId->isPartiallyLoaded());
        $this->assertTrue($tNullType->isPartiallyLoaded());
    }

    public function testProcessBatchNewEntityWithPreAssignedIdDoesNotHydrateFromDbAndPartialWithoutIdClearsParentName(): void
    {
        $newWithId = $this->createTaskEntity(['id' => 'soft-deleted-id'], isNew: true, partiallyLoaded: true);
        $partialNoId = $this->createTaskEntity(['name' => 'No Id'], isNew: false, partiallyLoaded: true);

        $this->entityManager->method('hasRepository')->with('Task')->willReturn(true);
        $this->entityManager->expects($this->never())->method('getRepository');
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->loader->processBatch(
            [$newWithId, $partialNoId],
            Params::create()->withSelect(['id', 'parentName']),
        );

        $this->assertTrue($newWithId->has('parentName'));
        $this->assertNull($newWithId->get('parentName'));
        $this->assertFalse($newWithId->hasFetched('parentName'), 'New entity must not mark parentName fetched');

        $this->assertTrue($partialNoId->has('parentName'));
        $this->assertNull($partialNoId->get('parentName'));
        $this->assertTrue($partialNoId->hasFetched('parentName'));
    }

    public function testProcessBatchDoesNotSetFetchedWhenOnlyParentTypeChanged(): void
    {
        $task = $this->createTaskEntity([
            'id' => 't1',
            'parentId' => 'shared-1',
            'parentType' => 'Account',
            'parentName' => 'Old Account',
        ]);
        // Mutate ONLY parentType while leaving parentId unchanged!
        $task->set('parentType', 'Contact');

        $this->entityManager->method('hasRepository')->with('Contact')->willReturn(true);

        $contactBuilder = $this->createMock(RDBSelectBuilder::class);
        $contactBuilder->method('select')->with(['id', 'name'])->willReturnSelf();
        $contactBuilder->method('where')->with(['id' => ['shared-1']])->willReturnSelf();
        $contactBuilder->method('sth')->willReturnSelf();
        $contactBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Contact', 'shared-1', 'Jane Doe'),
        ], 'Contact'));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('select')->with(['id', 'name'])->willReturn($contactBuilder);
        $this->entityManager->method('getRepository')->with('Contact')->willReturn($contactRepo);

        $this->loader->processBatch([$task], Params::create());

        $this->assertSame('Jane Doe', $task->get('parentName'));
        $this->assertSame('Old Account', $task->getFetched('parentName'), 'Must NOT overwrite fetched parentName when parentType changed');
    }

    public function testProcessBatchOmitsSelectForPhpComputedNotStorableNameAndNarrowsSqlForeignAndRelationName(): void
    {
        $tPhp = $this->createTaskEntity(['id' => 't1', 'parentId' => 'php1', 'parentType' => 'PhpComputedName']);
        $tSql = $this->createTaskEntity(['id' => 't2', 'parentId' => 'sql1', 'parentType' => 'SqlComputedName']);
        $tForeign = $this->createTaskEntity(['id' => 't3', 'parentId' => 'for1', 'parentType' => 'ForeignComputedName']);
        $tRel = $this->createTaskEntity(['id' => 't4', 'parentId' => 'rel1', 'parentType' => 'RelationComputedName']);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array(
                $type,
                ['PhpComputedName', 'SqlComputedName', 'ForeignComputedName', 'RelationComputedName'],
                true,
            ));

        $phpEntity = new class ('PhpComputedName', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'firstName' => ['type' => AttributeType::VARCHAR],
                'lastName' => ['type' => AttributeType::VARCHAR],
                'name' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
            ],
        ]) extends BaseEntity {
            protected function _getName(): string
            {
                return trim((string) $this->get('firstName') . ' ' . (string) $this->get('lastName'));
            }
        };
        $phpEntity->set(['id' => 'php1', 'firstName' => 'Ada', 'lastName' => 'Lovelace']);

        $phpBuilder = $this->createMock(RDBSelectBuilder::class);
        $phpBuilder->expects($this->once())->method('sth')->willReturnSelf();
        $phpBuilder->expects($this->once())->method('find')->willReturn(new EntityCollection([$phpEntity], 'PhpComputedName'));

        $phpRepo = $this->createMock(RDBRepository::class);
        $phpRepo->expects($this->never())->method('select');
        $phpRepo->expects($this->once())->method('where')->with(['id' => ['php1']])->willReturn($phpBuilder);

        $makeNarrowRepo = function (string $type, string $id, string $name): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->expects($this->once())->method('where')->with(['id' => [$id]])->willReturnSelf();
            $builder->expects($this->once())->method('sth')->willReturnSelf();
            $builder->expects($this->once())->method('find')->willReturn(new EntityCollection([
                $this->createForeignEntity($type, $id, $name),
            ], $type));

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects($this->once())->method('select')->with(['id', 'name'])->willReturn($builder);

            return $repo;
        };

        $makeFullRepo = function (string $type, string $id, string $name): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->expects($this->once())->method('sth')->willReturnSelf();
            $builder->expects($this->once())->method('find')->willReturn(new EntityCollection([
                $this->createForeignEntity($type, $id, $name),
            ], $type));

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects($this->never())->method('select');
            $repo->expects($this->once())->method('where')->with(['id' => [$id]])->willReturn($builder);

            return $repo;
        };

        $repos = [
            'PhpComputedName' => $phpRepo,
            'SqlComputedName' => $makeNarrowRepo('SqlComputedName', 'sql1', 'Grace Hopper'),
            'ForeignComputedName' => $makeNarrowRepo('ForeignComputedName', 'for1', 'Foreign Corp'),
            // non-FOREIGN, notStorable, no SQL select with only 'relation' is NOT SQL-selectable by BaseQueryComposer -> must load full entity!
            'RelationComputedName' => $makeFullRepo('RelationComputedName', 'rel1', 'Relation Corp'),
        ];

        $this->entityManager
            ->method('getRepository')
            ->willReturnCallback(fn (string $type): RDBRepository => $repos[$type]);
        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnCallback(fn (string $type): RDBRepository => $repos[$type]);

        $this->loader->processBatch([$tPhp, $tSql, $tForeign, $tRel], Params::create());

        $this->assertSame('Ada Lovelace', $tPhp->get('parentName'));
        $this->assertSame('Ada Lovelace', $tPhp->getFetched('parentName'));
        $this->assertSame('Grace Hopper', $tSql->get('parentName'));
        $this->assertSame('Foreign Corp', $tForeign->get('parentName'));
        $this->assertSame('Relation Corp', $tRel->get('parentName'));
    }

    public function testProcessBatchDoesNotClobberExistingParentNameForNamelessParentType(): void
    {
        $taskWithExisting = $this->createTaskEntity([
            'id' => 't1',
            'parentId' => 'nn1',
            'parentType' => 'NoName',
            'parentName' => 'Keep Existing',
        ]);
        $taskWithoutName = $this->createTaskEntity([
            'id' => 't2',
            'parentId' => 'nn2',
            'parentType' => 'NoName',
        ]);

        $this->entityManager->method('hasRepository')->with('NoName')->willReturn(true);
        $this->entityManager->expects($this->never())->method('getRepository');
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->loader->processBatch(
            [$taskWithExisting, $taskWithoutName],
            Params::create()->withSelect(['id', 'parentId', 'parentType', 'parentName']),
        );

        $this->assertSame('Keep Existing', $taskWithExisting->get('parentName'));
        $this->assertSame('Keep Existing', $taskWithExisting->getFetched('parentName'));
        $this->assertFalse($taskWithoutName->has('parentName'));
        $this->assertFalse($taskWithoutName->hasFetched('parentName'));
    }

    public function testProcessBatchFallsBackPerEntityWhenParentRepositoryIsNotRdb(): void
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                'parentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
            ],
        ];

        $spyNonRdb = new class ('Task', $defs) extends CoreEntity {
            /** @var string[] */
            public array $loadedFields = [];

            public function loadParentNameField(string $field): void
            {
                $this->loadedFields[] = $field;
                $this->set($field . 'Name', 'Fallback Parent Name');
            }
        };
        $spyNonRdb->set(['id' => 't1', 'parentId' => 'nr1', 'parentType' => 'NonRdbParent']);
        $spyNonRdb->setAsNotNew();
        $spyNonRdb->setAsFetched();

        $tRdb = $this->createTaskEntity(['id' => 't2', 'parentId' => 'acc1', 'parentType' => 'Account']);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array($type, ['NonRdbParent', 'Account'], true));

        $nonRdbRepo = $this->createMock(Repository::class);

        $accountBuilder = $this->createMock(RDBSelectBuilder::class);
        $accountBuilder->expects($this->once())->method('where')->with(['id' => ['acc1']])->willReturnSelf();
        $accountBuilder->expects($this->once())->method('sth')->willReturnSelf();
        $accountBuilder->expects($this->once())->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Account', 'acc1', 'Acme Corp'),
        ], 'Account'));

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('select')->with(['id', 'name'])->willReturn($accountBuilder);

        $this->entityManager
            ->method('getRepository')
            ->willReturnCallback(fn (string $type): Repository => $type === 'Account' ? $accountRepo : $nonRdbRepo);
        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnCallback(function (string $type) use ($accountRepo): RDBRepository {
                if ($type === 'Account') {
                    return $accountRepo;
                }

                throw new RuntimeException("Repository '$type' is not RDB.");
            });

        $this->loader->processBatch([$spyNonRdb, $tRdb], Params::create());

        $this->assertSame(['parent'], $spyNonRdb->loadedFields);
        $this->assertSame('Fallback Parent Name', $spyNonRdb->get('parentName'));
        $this->assertSame('Acme Corp', $tRdb->get('parentName'));
        $this->assertSame('Acme Corp', $tRdb->getFetched('parentName'));
    }

    public function testProcessBatchFallsBackPerEntityWhenOwnerRepositoryIsNotRdbForPartiallyLoadedEntity(): void
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                'parentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
            ],
        ];

        $spyOwner = new class ('NonRdbOwner', $defs) extends CoreEntity {
            /** @var string[] */
            public array $loadedFields = [];

            public function loadParentNameField(string $field): void
            {
                $this->loadedFields[] = $field;
                $this->set($field . 'Name', 'Non-RDB Owner Fallback');
            }
        };
        $spyOwner->set(['id' => 'o1']);
        $spyOwner->setAsNotNew();
        $spyOwner->setAsFetched();
        $spyOwner->setAsPartiallyLoaded();

        $this->entityManager->method('hasRepository')->with('NonRdbOwner')->willReturn(true);

        $nonRdbRepo = $this->createMock(Repository::class);
        $this->entityManager->method('getRepository')->with('NonRdbOwner')->willReturn($nonRdbRepo);
        $this->entityManager->method('getRDBRepository')->with('NonRdbOwner')->willThrowException(
            new RuntimeException("Repository 'NonRdbOwner' is not RDB.")
        );

        $this->loader->processBatch([$spyOwner], Params::create()->withSelect(['id', 'parentName']));

        $this->assertSame(['parent'], $spyOwner->loadedFields);
        $this->assertSame('Non-RDB Owner Fallback', $spyOwner->get('parentName'));
    }
}
