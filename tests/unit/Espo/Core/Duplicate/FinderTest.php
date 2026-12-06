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

namespace tests\unit\Espo\Core\Duplicate;

use Espo\Core\Duplicate\Finder;
use Espo\Core\Duplicate\WhereBuilderFactory;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use PHPUnit\Framework\TestCase;

class FinderTest extends TestCase
{
    private function createStubEntity(string $entityType, ?string $id = null): Entity
    {
        $entity = new BaseEntity($entityType, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
            ],
        ]);

        if ($id !== null) {
            $entity->set(Attribute::ID, $id);
        }

        return $entity;
    }

    public function testCheckByWhereSplitsOrGroupAndShortCircuitsOnFirstMatch(): void
    {
        $capturedWhere = [];

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('findOne')
            ->willReturn($this->createStubEntity('Contact', 'dup-1'));

        $repository = $this->createMock(RDBRepository::class);
        $repository->expects($this->once())
            ->method('where')
            ->willReturnCallback(function (WhereItem $where) use (&$capturedWhere, $selectBuilder) {
                $capturedWhere[] = $where->getRaw();
                return $selectBuilder;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Contact')->willReturn($repository);

        $finder = new Finder(
            $entityManager,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        $where = OrGroup::createBuilder()
            ->add(Cond::and(
                Cond::equal(Cond::column('firstName'), 'Jane'),
                Cond::equal(Cond::column('lastName'), 'Doe'),
            ))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $result = $finder->checkByWhere($this->createStubEntity('Contact'), $where);

        $this->assertTrue($result);
        $this->assertCount(1, $capturedWhere);
        $this->assertSame(
            [
                'AND' => [
                    ['firstName=' => 'Jane'],
                    ['lastName=' => 'Doe'],
                ],
            ],
            $capturedWhere[0],
        );
    }

    public function testCheckByWhereSplitsOrGroupAndEvaluatesSecondBranchWhenFirstMisses(): void
    {
        $capturedWhere = [];

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->expects($this->exactly(2))
            ->method('findOne')
            ->willReturnOnConsecutiveCalls(null, $this->createStubEntity('Contact', 'dup-2'));

        $repository = $this->createMock(RDBRepository::class);
        $repository->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (WhereItem $where) use (&$capturedWhere, $selectBuilder) {
                $capturedWhere[] = $where->getRaw();
                return $selectBuilder;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Contact')->willReturn($repository);

        $finder = new Finder(
            $entityManager,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        $where = OrGroup::createBuilder()
            ->add(Cond::and(
                Cond::equal(Cond::column('firstName'), 'Jane'),
                Cond::equal(Cond::column('lastName'), 'Doe'),
            ))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $result = $finder->checkByWhere($this->createStubEntity('Contact', 'self-1'), $where);

        $this->assertTrue($result);
        $this->assertCount(2, $capturedWhere);
        $this->assertSame(
            [
                'AND' => [
                    [
                        ['firstName=' => 'Jane'],
                        ['lastName=' => 'Doe'],
                    ],
                    ['id!=' => 'self-1'],
                ],
            ],
            $capturedWhere[0],
        );
        $this->assertSame(
            [
                'AND' => [
                    ['emailAddress=' => 'jane@example.com'],
                    ['id!=' => 'self-1'],
                ],
            ],
            $capturedWhere[1],
        );
    }

    public function testCheckByWhereSplitsLegacyWhereClauseOrAndPreservesMixedAndSiblings(): void
    {
        $capturedWhere = [];

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn(null);

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('where')
            ->willReturnCallback(function (WhereItem $where) use (&$capturedWhere, $selectBuilder) {
                $capturedWhere[] = $where->getRaw();
                return $selectBuilder;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Account')->willReturn($repository);

        $finder = new Finder(
            $entityManager,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        // Legacy string-key OR clause wrapped in WhereClause splits into 2 queries.
        $legacyOr = WhereClause::fromRaw([
            'OR' => [
                'name' => 'Acme',
                'emailAddress' => 'info@acme.example',
            ],
        ]);

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Account'), $legacyOr));
        $this->assertSame(
            [
                ['AND' => ['name' => 'Acme']],
                ['AND' => ['emailAddress' => 'info@acme.example']],
            ],
            $capturedWhere,
        );

        // WhereClause with OR plus an AND sibling must NOT split and drop the sibling.
        $capturedWhere = [];
        $mixed = WhereClause::fromRaw([
            'OR' => [
                ['name' => 'Acme'],
                ['emailAddress' => 'info@acme.example'],
            ],
            'type' => 'Customer',
        ]);

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Account'), $mixed));
        $this->assertCount(1, $capturedWhere);
        $this->assertSame($mixed->getRaw(), $capturedWhere[0]);
    }

    public function testCheckByWhereFallsBackWhenOrContainsEmptyGroupOrRawStringExpression(): void
    {
        $capturedWhere = [];

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn(null);

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('where')
            ->willReturnCallback(function (WhereItem $where) use (&$capturedWhere, $selectBuilder) {
                $capturedWhere[] = $where->getRaw();
                return $selectBuilder;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Contact')->willReturn($repository);

        $finder = new Finder(
            $entityManager,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        // Nested empty group inside OR must NOT split into an unconstrained query.
        $withEmptyGroup = OrGroup::fromRaw([
            ['AND' => []],
            ['emailAddress=' => 'jane@example.com'],
        ]);

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Contact'), $withEmptyGroup));
        $this->assertCount(1, $capturedWhere);
        $this->assertSame($withEmptyGroup->getRaw(), $capturedWhere[0]);

        // Raw SQL expression string at numeric index inside OR must fall back safely.
        $capturedWhere = [];
        $withRawString = OrGroup::fromRaw([
            "LOWER:(name) = 'acme'",
            ['emailAddress=' => 'jane@example.com'],
        ]);

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Contact'), $withRawString));
        $this->assertCount(1, $capturedWhere);
        $this->assertSame($withRawString->getRaw(), $capturedWhere[0]);

        // Whitespace-only numeric-keyed string inside nested AND must also fall back (never emit empty WHERE).
        $capturedWhere = [];
        $withWhitespaceNested = OrGroup::fromRaw([
            ['AND' => ['   ']],
            ['emailAddress=' => 'jane@example.com'],
        ]);

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Contact'), $withWhitespaceNested));
        $this->assertCount(1, $capturedWhere);
        $this->assertSame($withWhitespaceNested->getRaw(), $capturedWhere[0]);
    }

    public function testCheckByWhereNeverExposesDeletedKeyAtTopLevel(): void
    {
        $capturedWhere = [];

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn(null);

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('where')
            ->willReturnCallback(function (WhereItem $where) use (&$capturedWhere, $selectBuilder) {
                $capturedWhere[] = $where->getRaw();
                return $selectBuilder;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Account')->willReturn($repository);

        $finder = new Finder(
            $entityManager,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        $where = OrGroup::fromRaw([
            ['deleted' => true, 'name' => 'Acme'],
            ['name' => 'Beta'],
        ]);

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Account'), $where));
        $this->assertCount(2, $capturedWhere);
        $this->assertArrayNotHasKey('deleted', $capturedWhere[0]);
        $this->assertSame(['AND' => ['deleted' => true, 'name' => 'Acme']], $capturedWhere[0]);
        $this->assertSame(['AND' => ['name' => 'Beta']], $capturedWhere[1]);
    }

    public function testFindByWhereSplitsOrGroupDeduplicatesAndRespectsLimitWithoutLeakingWhereToFinalFetch(): void
    {
        $baseOrmBuilder = OrmSelectBuilder::create()
            ->from('Contact')
            ->select(['*', ['customExpr', 'customAlias']]);

        $appSelectBuilder = $this->createMock(SelectBuilder::class);
        $appSelectBuilder->method('from')->with('Contact')->willReturnSelf();
        $appSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $appSelectBuilder->method('buildQueryBuilder')->willReturn($baseOrmBuilder);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($appSelectBuilder);

        $branchWheres = [];
        $branchLimits = [];
        $branchSelects = [];
        $finalClonedQuery = null;
        $finalWhere = null;
        $callIndex = 0;

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('clone')
            ->willReturnCallback(function (Select $query) use (
                &$branchWheres,
                &$branchLimits,
                &$branchSelects,
                &$finalClonedQuery,
                &$finalWhere,
                &$callIndex,
            ) {
                $idx = $callIndex++;
                $builder = $this->createMock(RDBSelectBuilder::class);

                if ($idx < 2) {
                    $builder->method('select')
                        ->willReturnCallback(function ($s) use (&$branchSelects, $builder) {
                            $branchSelects[] = $s;
                            return $builder;
                        });
                    $builder->method('where')
                        ->willReturnCallback(function ($w) use (&$branchWheres, $builder) {
                            $branchWheres[] = $w instanceof WhereItem ? $w->getRaw() : $w;
                            return $builder;
                        });
                    $builder->method('distinct')->willReturnSelf();
                    $builder->method('limit')
                        ->willReturnCallback(function (?int $offset, ?int $limit) use (&$branchLimits, $builder) {
                            $branchLimits[] = [$offset, $limit];
                            return $builder;
                        });

                    if ($idx === 0) {
                        $builder->method('find')->willReturn(new EntityCollection([
                            $this->createStubEntity('Contact', 'id-1'),
                            $this->createStubEntity('Contact', 'id-2'),
                            $this->createStubEntity('Contact', 'id-3'),
                        ]));
                    } else {
                        // Include overlapping id-2 to exercise PHP-level deduplication too.
                        $builder->method('find')->willReturn(new EntityCollection([
                            $this->createStubEntity('Contact', 'id-2'),
                            $this->createStubEntity('Contact', 'id-4'),
                            $this->createStubEntity('Contact', 'id-5'),
                        ]));
                    }

                    return $builder;
                }

                // Final full-entity fetch preserves baseQuery select items without calling select(['*']).
                $finalClonedQuery = $query;
                $builder->expects($this->never())->method('select');
                $builder->method('where')
                    ->willReturnCallback(function ($w) use (&$finalWhere, $builder) {
                        $finalWhere = $w;
                        return $builder;
                    });
                $builder->method('find')->willReturn(new EntityCollection([
                    $this->createStubEntity('Contact', 'id-1'),
                    $this->createStubEntity('Contact', 'id-2'),
                    $this->createStubEntity('Contact', 'id-3'),
                    $this->createStubEntity('Contact', 'id-4'),
                    $this->createStubEntity('Contact', 'id-5'),
                ]));

                return $builder;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Contact')->willReturn($repository);

        $finder = new Finder(
            $entityManager,
            $selectBuilderFactory,
            $this->createMock(WhereBuilderFactory::class),
        );

        $where = OrGroup::createBuilder()
            ->add(Cond::and(
                Cond::equal(Cond::column('firstName'), 'John'),
                Cond::equal(Cond::column('lastName'), 'Smith'),
            ))
            ->add(Cond::equal(Cond::column('emailAddress'), 'john@example.com'))
            ->add(Cond::equal(Cond::column('phoneNumber'), '+15551234567'))
            ->build();

        $result = $finder->findByWhere($this->createStubEntity('Contact', 'self-0'), $where);

        $this->assertNotNull($result);
        $this->assertCount(5, $result);

        // Only 2 branch queries run (3rd branch skipped because LIMIT=5 already reached).
        $this->assertCount(2, $branchWheres);
        $this->assertSame([[Attribute::ID], [Attribute::ID]], $branchSelects);
        $this->assertSame([[0, 5], [0, 2]], $branchLimits);

        // Branch 1 excludes self-0; Branch 2 excludes self-0 + id-1..id-3.
        $this->assertSame(
            [
                'AND' => [
                    [
                        ['firstName=' => 'John'],
                        ['lastName=' => 'Smith'],
                    ],
                    ['id!=' => 'self-0'],
                ],
            ],
            $branchWheres[0],
        );
        $this->assertSame(
            [
                'AND' => [
                    ['emailAddress=' => 'john@example.com'],
                    ['id!=' => ['self-0', 'id-1', 'id-2', 'id-3']],
                ],
            ],
            $branchWheres[1],
        );

        // Final fetch uses clean baseQuery (preserving additionalApplier select items, no leaked where) and exact 5 IDs.
        $this->assertNotNull($finalClonedQuery);
        $this->assertNull($finalClonedQuery->getWhere());
        $this->assertSame(['*', ['customExpr', 'customAlias']], $finalClonedQuery->getRaw()['select']);
        $this->assertSame([Attribute::ID => ['id-1', 'id-2', 'id-3', 'id-4', 'id-5']], $finalWhere);
    }

    public function testFindByWhereReturnsNullWhenFinalFetchIsEmptyAfterConcurrentDelete(): void
    {
        $baseOrmBuilder = OrmSelectBuilder::create()->from('Contact');

        $appSelectBuilder = $this->createMock(SelectBuilder::class);
        $appSelectBuilder->method('from')->with('Contact')->willReturnSelf();
        $appSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $appSelectBuilder->method('buildQueryBuilder')->willReturn($baseOrmBuilder);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($appSelectBuilder);

        $callIndex = 0;

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('clone')
            ->willReturnCallback(function () use (&$callIndex) {
                $idx = $callIndex++;
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('select')->willReturnSelf();
                $builder->method('where')->willReturnSelf();
                $builder->method('distinct')->willReturnSelf();
                $builder->method('limit')->willReturnSelf();

                if ($idx === 0) {
                    $builder->method('find')->willReturn(new EntityCollection([
                        $this->createStubEntity('Contact', 'deleted-in-race'),
                    ]));
                } else {
                    // Final fetch finds 0 rows (record concurrently deleted or lost ACL visibility).
                    $builder->method('find')->willReturn(new EntityCollection([]));
                }

                return $builder;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Contact')->willReturn($repository);

        $finder = new Finder(
            $entityManager,
            $selectBuilderFactory,
            $this->createMock(WhereBuilderFactory::class),
        );

        $where = Cond::equal(Cond::column('emailAddress'), 'race@example.com');

        $this->assertNull($finder->findByWhere($this->createStubEntity('Contact'), $where));
    }
}
