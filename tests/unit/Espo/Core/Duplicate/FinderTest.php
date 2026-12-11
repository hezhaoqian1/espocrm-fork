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
use Espo\Core\Duplicate\WhereBuilder;
use Espo\Core\Duplicate\WhereBuilderFactory;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Database\Orm\FieldConverters\Email as EmailFieldConverter;
use Espo\Core\Utils\Database\Orm\FieldConverters\Phone as PhoneFieldConverter;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Part\Where\Exists;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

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

    /**
     * @param array<string, array<string, mixed>> $extraContactAttributes
     * @return array<string, array<string, mixed>>
     */
    private function createOrmMetadataRaw(array $extraContactAttributes = []): array
    {
        $emailConverter = new EmailFieldConverter();
        $phoneConverter = new PhoneFieldConverter();

        $contactEmail = $emailConverter
            ->convert(FieldDefs::fromRaw(['type' => 'email'], 'emailAddress'), 'Contact')
            ->toAssoc();
        $contactPhone = $phoneConverter
            ->convert(FieldDefs::fromRaw(['type' => 'phone'], 'phoneNumber'), 'Contact')
            ->toAssoc();
        $accountEmail = $emailConverter
            ->convert(FieldDefs::fromRaw(['type' => 'email'], 'emailAddress'), 'Account')
            ->toAssoc();

        return [
            'Contact' => [
                'attributes' => array_merge(
                    [
                        'id' => ['type' => Entity::ID],
                        'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        'firstName' => ['type' => Entity::VARCHAR],
                        'lastName' => ['type' => Entity::VARCHAR],
                        'createdAt' => ['type' => Entity::DATETIME],
                        'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                        'code' => ['type' => Entity::VARCHAR],
                        'isActive' => ['type' => Entity::BOOL],
                        'accountId' => ['type' => Entity::FOREIGN_ID],
                        'accountName' => [
                            'type' => Entity::FOREIGN,
                            'relation' => 'account',
                            'foreign' => 'name',
                        ],
                    ],
                    $contactEmail['attributes'] ?? [],
                    $contactPhone['attributes'] ?? [],
                    $extraContactAttributes,
                ),
                'relations' => array_merge(
                    [
                        'teams' => [
                            'type' => Entity::MANY_MANY,
                            'entity' => 'Team',
                            'relationName' => 'entityTeam',
                            'midKeys' => ['entityId', 'teamId'],
                            'conditions' => ['entityType' => 'Contact'],
                        ],
                        'account' => [
                            'type' => Entity::BELONGS_TO,
                            'entity' => 'Account',
                            'key' => 'accountId',
                            'foreignKey' => 'id',
                        ],
                    ],
                    $contactEmail['relations'] ?? [],
                    $contactPhone['relations'] ?? [],
                ),
                'indexes' => [
                    'firstName' => ['columns' => ['firstName', 'deleted']],
                    'name' => ['columns' => ['firstName', 'lastName']],
                    'deletedCode' => ['columns' => ['deleted', 'code']],
                    'fulltextName' => ['columns' => ['lastName'], 'flags' => ['fulltext']],
                ],
            ],
            'Account' => [
                'attributes' => array_merge(
                    [
                        'id' => ['type' => Entity::ID],
                        'deleted' => ['type' => Entity::BOOL, 'default' => false],
                        'name' => ['type' => Entity::VARCHAR],
                        'website' => ['type' => Entity::VARCHAR],
                        'sicCode' => ['type' => Entity::VARCHAR],
                        'billingAddressPostalCode' => ['type' => Entity::VARCHAR],
                        'code' => ['type' => Entity::VARCHAR],
                        'isActive' => ['type' => Entity::BOOL],
                        'createdAt' => ['type' => Entity::DATETIME],
                        'parentId' => ['type' => Entity::FOREIGN_ID],
                        'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                    ],
                    $accountEmail['attributes'] ?? [],
                ),
                'relations' => array_merge(
                    [],
                    $accountEmail['relations'] ?? [],
                ),
                'indexes' => [
                    'name' => ['columns' => ['name', 'deleted']],
                    'fulltextWebsite' => ['columns' => ['website'], 'flags' => ['fulltext']],
                ],
            ],
            'EmailAddress' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'name' => ['type' => Entity::VARCHAR],
                    'lower' => ['type' => Entity::VARCHAR],
                    'optOut' => ['type' => Entity::BOOL],
                    'invalid' => ['type' => Entity::BOOL],
                ],
                'relations' => [],
            ],
            'EntityEmailAddress' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'entityId' => ['type' => Entity::FOREIGN_ID],
                    'entityType' => ['type' => Entity::VARCHAR],
                    'emailAddressId' => ['type' => Entity::FOREIGN_ID],
                    'primary' => ['type' => Entity::BOOL],
                ],
                'relations' => [
                    'emailAddress' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'EmailAddress',
                        'key' => 'emailAddressId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
            'PhoneNumber' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'name' => ['type' => Entity::VARCHAR],
                    'numeric' => ['type' => Entity::VARCHAR],
                    'optOut' => ['type' => Entity::BOOL],
                    'invalid' => ['type' => Entity::BOOL],
                ],
                'relations' => [],
            ],
            'EntityPhoneNumber' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'entityId' => ['type' => Entity::FOREIGN_ID],
                    'entityType' => ['type' => Entity::VARCHAR],
                    'phoneNumberId' => ['type' => Entity::FOREIGN_ID],
                    'primary' => ['type' => Entity::BOOL],
                ],
                'relations' => [
                    'phoneNumber' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'PhoneNumber',
                        'key' => 'phoneNumberId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
            'Team' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'name' => ['type' => Entity::VARCHAR],
                ],
                'relations' => [],
            ],
            'EntityTeam' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'entityId' => ['type' => Entity::FOREIGN_ID],
                    'entityType' => ['type' => Entity::VARCHAR],
                    'teamId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'User' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'userName' => ['type' => Entity::VARCHAR],
                ],
                'relations' => [],
            ],
            'Opportunity' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'name' => ['type' => Entity::VARCHAR],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'contactId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [],
            ],
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $extraContactAttributes
     */
    private function createOrmMetadata(array $extraContactAttributes = []): Metadata
    {
        $raw = $this->createOrmMetadataRaw($extraContactAttributes);
        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($raw);

        return new Metadata($provider);
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer}
     */
    private function createQueryComposers(Metadata $metadata): array
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')
            ->willReturnCallback(static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'");

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')
            ->willReturnCallback(static function (string $entityType) use ($metadata): Entity {
                $defs = $metadata->get($entityType) ?? [];

                return new BaseEntity($entityType, $defs);
            });

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $metadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $metadata),
        ];
    }

    /**
     * Creates a mock RDBRepository whose clone() backs every call with a real OrmSelectBuilder
     * so tests inspect exact compiled Select objects (and can feed them into real SQL composers).
     *
     * @param Select[] $capturedQueries
     * @param array<int, EntityCollection<Entity>> $findResults
     * @return RDBRepository<Entity>
     */
    private function createRecordingRepository(array &$capturedQueries, array $findResults): RDBRepository
    {
        $callIndex = 0;

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('clone')
            ->willReturnCallback(function (Select $query) use (&$capturedQueries, &$callIndex, $findResults) {
                $idx = $callIndex++;
                $realBuilder = OrmSelectBuilder::create()->clone($query);
                $mockBuilder = $this->createMock(RDBSelectBuilder::class);

                $mockBuilder->method('select')
                    ->willReturnCallback(function ($select, ?string $alias = null) use ($realBuilder, $mockBuilder) {
                        $realBuilder->select($select, $alias);
                        return $mockBuilder;
                    });
                $mockBuilder->method('where')
                    ->willReturnCallback(function ($clause = [], $value = null) use ($realBuilder, $mockBuilder) {
                        $realBuilder->where($clause, $value);
                        return $mockBuilder;
                    });
                $mockBuilder->method('distinct')
                    ->willReturnCallback(function () use ($realBuilder, $mockBuilder) {
                        $realBuilder->distinct();
                        return $mockBuilder;
                    });
                $mockBuilder->method('limit')
                    ->willReturnCallback(function (?int $offset = null, ?int $limit = null) use ($realBuilder, $mockBuilder) {
                        $realBuilder->limit($offset, $limit);
                        return $mockBuilder;
                    });
                $mockBuilder->method('order')
                    ->willReturnCallback(function ($orderBy, $direction = null) use ($realBuilder, $mockBuilder) {
                        $realBuilder->order($orderBy, $direction);
                        return $mockBuilder;
                    });
                $mockBuilder->method('group')
                    ->willReturnCallback(function ($groupBy) use ($realBuilder, $mockBuilder) {
                        $realBuilder->group($groupBy);
                        return $mockBuilder;
                    });
                $mockBuilder->method('having')
                    ->willReturnCallback(function ($clause = [], $value = null) use ($realBuilder, $mockBuilder) {
                        $realBuilder->having($clause, $value);
                        return $mockBuilder;
                    });
                $mockBuilder->method('find')
                    ->willReturnCallback(function () use ($realBuilder, &$capturedQueries, $findResults, $idx) {
                        $capturedQueries[] = $realBuilder->build();

                        return $findResults[$idx] ?? new EntityCollection([]);
                    });

                return $mockBuilder;
            });

        return $repository;
    }

    private function createSelectBuilderFactory(string $entityType, OrmSelectBuilder $baseOrmBuilder): SelectBuilderFactory
    {
        $appSelectBuilder = $this->createMock(SelectBuilder::class);
        $appSelectBuilder->method('from')->with($entityType)->willReturnSelf();
        $appSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $appSelectBuilder->method('buildQueryBuilder')->willReturn($baseOrmBuilder);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($appSelectBuilder);

        return $selectBuilderFactory;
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
        /** @var array<int, array<string|int, mixed>> $capturedWhere */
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
        /** @var array<int, array<string|int, mixed>> $capturedWhere */
        $capturedWhere = [];
        $withRawString = OrGroup::fromRaw([
            "LOWER:(name) = 'acme'",
            ['emailAddress=' => 'jane@example.com'],
        ]);

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Contact'), $withRawString));
        $this->assertCount(1, $capturedWhere);
        $this->assertSame($withRawString->getRaw(), $capturedWhere[0]);

        // Whitespace-only numeric-keyed string inside nested AND must also fall back (never emit empty WHERE).
        /** @var array<int, array<string|int, mixed>> $capturedWhere */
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

        $selectBuilderFactory = $this->createSelectBuilderFactory('Contact', $baseOrmBuilder);

        $branchWheres = [];
        $branchLimits = [];
        $branchSelects = [];
        $finalClonedQuery = null;
        $finalWhere = null;
        /** @var int $callIndex */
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

    public function testFindByWherePrependsWildcardWhenAdditionalApplierAppendsSelectWithoutStar(): void
    {
        $metadata = $this->createOrmMetadata();
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        // Case (a): AdditionalApplier calls select('VALUE:ok', 'customAlias') on an empty base select (NO '*').
        // Test BOTH multi-branch final fetch and single-branch direct fetch!
        $capturedMulti = [];
        $repoMulti = $this->createRecordingRepository($capturedMulti, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
            1 => new EntityCollection([]),
            2 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
        ]);

        $entityManagerMulti = $this->createMock(EntityManager::class);
        $entityManagerMulti->method('getDefs')->willReturn($metadata->getDefs());
        $entityManagerMulti->method('getRDBRepository')->with('Contact')->willReturn($repoMulti);

        $baseOrmBuilderMulti = OrmSelectBuilder::create()
            ->from('Contact')
            ->select('VALUE:ok', 'customAlias');

        $finderMulti = new Finder(
            $entityManagerMulti,
            $this->createSelectBuilderFactory('Contact', $baseOrmBuilderMulti),
            $this->createMock(WhereBuilderFactory::class),
        );

        $multiWhere = OrGroup::createBuilder()
            ->add(Cond::and(
                Cond::equal(Cond::column('firstName'), 'Jane'),
                Cond::equal(Cond::column('lastName'), 'Doe'),
            ))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $resMulti = $finderMulti->findByWhere($this->createStubEntity('Contact'), $multiWhere);
        $this->assertNotNull($resMulti);
        $this->assertCount(3, $capturedMulti);

        $finalQuery = $capturedMulti[2];
        $this->assertSame(['*', ['VALUE:ok', 'customAlias']], $finalQuery->getRaw()['select']);

        $mysqlSql = $mysqlComposer->composeSelect($finalQuery);
        $pgSql = $pgComposer->composeSelect($finalQuery);

        $this->assertStringContainsString('contact.id AS `id`', $mysqlSql);
        $this->assertStringContainsString('contact.first_name AS `firstName`', $mysqlSql);
        $this->assertStringContainsString('AS `customAlias`', $mysqlSql);

        $this->assertStringContainsString('"contact"."id" AS "id"', $pgSql);
        $this->assertStringContainsString('"contact"."first_name" AS "firstName"', $pgSql);
        $this->assertStringContainsString('AS "customAlias"', $pgSql);

        // Single-branch direct fetch with AdditionalApplier select('VALUE:ok', 'customAlias').
        $capturedSingle = [];
        $repoSingle = $this->createRecordingRepository($capturedSingle, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
        ]);

        $entityManagerSingle = $this->createMock(EntityManager::class);
        $entityManagerSingle->method('getDefs')->willReturn($metadata->getDefs());
        $entityManagerSingle->method('getRDBRepository')->with('Contact')->willReturn($repoSingle);

        $baseOrmBuilderSingle = OrmSelectBuilder::create()
            ->from('Contact')
            ->select('VALUE:ok', 'customAlias');

        $finderSingle = new Finder(
            $entityManagerSingle,
            $this->createSelectBuilderFactory('Contact', $baseOrmBuilderSingle),
            $this->createMock(WhereBuilderFactory::class),
        );

        $resSingle = $finderSingle->findByWhere(
            $this->createStubEntity('Contact'),
            Cond::equal(Cond::column('firstName'), 'Jane'),
        );
        $this->assertNotNull($resSingle);
        $this->assertCount(1, $capturedSingle);
        $this->assertSame(['*', ['VALUE:ok', 'customAlias']], $capturedSingle[0]->getRaw()['select']);

        $mysqlSingleSql = $mysqlComposer->composeSelect($capturedSingle[0]);
        $pgSingleSql = $pgComposer->composeSelect($capturedSingle[0]);
        $this->assertStringContainsString('contact.id AS `id`', $mysqlSingleSql);
        $this->assertStringContainsString('AS `customAlias`', $mysqlSingleSql);
        $this->assertStringContainsString('"contact"."id" AS "id"', $pgSingleSql);
        $this->assertStringContainsString('AS "customAlias"', $pgSingleSql);
    }

    public function testFindByWhereNormalizesNonLeadingWildcardSelectToLeadingStarWithoutDuplication(): void
    {
        $metadata = $this->createOrmMetadata();
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        $capturedQueries = [];
        $repo = $this->createRecordingRepository($capturedQueries, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
        ]);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($metadata->getDefs());
        $entityManager->method('getRDBRepository')->with('Contact')->willReturn($repo);

        // Case (b): non-leading wildcard select([['VALUE:ok', 'customAlias'], '*']).
        $baseOrmBuilder = OrmSelectBuilder::create()
            ->from('Contact')
            ->select([['VALUE:ok', 'customAlias'], '*']);

        $finder = new Finder(
            $entityManager,
            $this->createSelectBuilderFactory('Contact', $baseOrmBuilder),
            $this->createMock(WhereBuilderFactory::class),
        );

        $result = $finder->findByWhere(
            $this->createStubEntity('Contact'),
            Cond::equal(Cond::column('firstName'), 'Jane'),
        );

        $this->assertNotNull($result);
        $this->assertCount(1, $capturedQueries);
        $this->assertSame(['*', ['VALUE:ok', 'customAlias']], $capturedQueries[0]->getRaw()['select']);

        $mysqlSql = $mysqlComposer->composeSelect($capturedQueries[0]);
        $pgSql = $pgComposer->composeSelect($capturedQueries[0]);
        $this->assertStringContainsString('contact.id AS `id`', $mysqlSql);
        $this->assertStringContainsString('AS `customAlias`', $mysqlSql);
        $this->assertStringContainsString('"contact"."id" AS "id"', $pgSql);
        $this->assertStringContainsString('AS "customAlias"', $pgSql);
    }

    public function testFindByWhereSkipsSplittingWhenBaseQueryHasOrderGroupOrHaving(): void
    {
        $metadata = $this->createOrmMetadata();

        $orWhere = OrGroup::createBuilder()
            ->add(Cond::and(
                Cond::equal(Cond::column('firstName'), 'Jane'),
                Cond::equal(Cond::column('lastName'), 'Doe'),
            ))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        // 1. ORDER BY from AdditionalApplier.
        $capturedOrder = [];
        $repoOrder = $this->createRecordingRepository($capturedOrder, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
        ]);
        $emOrder = $this->createMock(EntityManager::class);
        $emOrder->method('getDefs')->willReturn($metadata->getDefs());
        $emOrder->method('getRDBRepository')->with('Contact')->willReturn($repoOrder);

        $finderOrder = new Finder(
            $emOrder,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->from('Contact')->order('createdAt', 'DESC'),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $resOrder = $finderOrder->findByWhere($this->createStubEntity('Contact', 'self-1'), $orWhere);
        $this->assertNotNull($resOrder);
        $this->assertCount(1, $capturedOrder);
        $this->assertSame(5, $capturedOrder[0]->getLimit());
        $this->assertCount(1, $capturedOrder[0]->getOrder());
        $this->assertSame('createdAt', $capturedOrder[0]->getOrder()[0]->getExpression()->getValue());
        $this->assertSame('DESC', $capturedOrder[0]->getOrder()[0]->getDirection());
        $this->assertSame(
            ['AND' => [$orWhere->getRaw(), ['id!=' => 'self-1']]],
            $capturedOrder[0]->getWhere()?->getRaw(),
        );

        // 2. GROUP BY from AdditionalApplier.
        $capturedGroup = [];
        $repoGroup = $this->createRecordingRepository($capturedGroup, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
        ]);
        $emGroup = $this->createMock(EntityManager::class);
        $emGroup->method('getDefs')->willReturn($metadata->getDefs());
        $emGroup->method('getRDBRepository')->with('Contact')->willReturn($repoGroup);

        $finderGroup = new Finder(
            $emGroup,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->from('Contact')->group('id'),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderGroup->findByWhere($this->createStubEntity('Contact'), $orWhere));
        $this->assertCount(1, $capturedGroup);
        $this->assertCount(1, $capturedGroup[0]->getGroup());

        // 3. HAVING from AdditionalApplier.
        $capturedHaving = [];
        $repoHaving = $this->createRecordingRepository($capturedHaving, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
        ]);
        $emHaving = $this->createMock(EntityManager::class);
        $emHaving->method('getDefs')->willReturn($metadata->getDefs());
        $emHaving->method('getRDBRepository')->with('Contact')->willReturn($repoHaving);

        $finderHaving = new Finder(
            $emHaving,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->from('Contact')->having(['id!=' => 'ignored']),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderHaving->findByWhere($this->createStubEntity('Contact'), $orWhere));
        $this->assertCount(1, $capturedHaving);
        $this->assertNotNull($capturedHaving[0]->getHaving());
    }

    public function testFindByWhereAppliesDistinctOnlyWhenBranchOrBaseQueryMayMultiplyRows(): void
    {
        $metadata = $this->createOrmMetadata();
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        // Scenario 1: single-table branch (firstName+lastName) + single emailAddress= + coalesced multi-phoneNumberNumeric.
        $captured = [];
        $repo = $this->createRecordingRepository($captured, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'id-1')]),
            1 => new EntityCollection([]),
            2 => new EntityCollection([]),
            3 => new EntityCollection([$this->createStubEntity('Contact', 'id-1')]),
        ]);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($metadata->getDefs());
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $finder = new Finder(
            $em,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $where = OrGroup::createBuilder()
            ->add(Cond::and(
                Cond::equal(Cond::column('firstName'), 'Jane'),
                Cond::equal(Cond::column('lastName'), 'Doe'),
            ))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->add(Cond::equal(Cond::column('phoneNumberNumeric'), '15550001111'))
            ->build();

        $res = $finder->findByWhere($this->createStubEntity('Contact'), $where);
        $this->assertNotNull($res);
        $this->assertCount(4, $captured);

        // Branch 0: firstName + lastName (plain base-table columns) -> NO DISTINCT!
        $this->assertFalse($captured[0]->isDistinct());
        $mysqlBranch0 = $mysqlComposer->composeSelect($captured[0]);
        $pgBranch0 = $pgComposer->composeSelect($captured[0]);
        $this->assertStringNotContainsString('SELECT DISTINCT', $mysqlBranch0);
        $this->assertStringNotContainsString('SELECT DISTINCT', $pgBranch0);

        // Branch 1: single emailAddress= (uses leftJoins) -> DISTINCT required!
        $this->assertTrue($captured[1]->isDistinct());

        // Branch 2: single phoneNumberNumeric= (uses id=s subquery, NO outer join) -> NO DISTINCT!
        $this->assertFalse($captured[2]->isDistinct());
        $this->assertStringNotContainsString('SELECT DISTINCT', $mysqlComposer->composeSelect($captured[2]));
        $this->assertStringNotContainsString('SELECT DISTINCT', $pgComposer->composeSelect($captured[2]));

        // Scenario 2: coalesced multi-email (uses emailAddress IN -> id=s subquery, NO outer join) -> NO DISTINCT!
        $capturedCoalesced = [];
        $repoCoalesced = $this->createRecordingRepository($capturedCoalesced, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([$this->createStubEntity('Contact', 'id-2')]),
            2 => new EntityCollection([$this->createStubEntity('Contact', 'id-2')]),
        ]);

        $emCoalesced = $this->createMock(EntityManager::class);
        $emCoalesced->method('getDefs')->willReturn($metadata->getDefs());
        $emCoalesced->method('getRDBRepository')->with('Contact')->willReturn($repoCoalesced);

        $finderCoalesced = new Finder(
            $emCoalesced,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $multiEmailWhere = OrGroup::createBuilder()
            ->add(Cond::and(
                Cond::equal(Cond::column('firstName'), 'Jane'),
                Cond::equal(Cond::column('lastName'), 'Doe'),
            ))
            ->add(Cond::equal(Cond::column('emailAddress'), 'Jane@Example.com'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane2@example.com'))
            ->build();

        $this->assertNotNull($finderCoalesced->findByWhere($this->createStubEntity('Contact'), $multiEmailWhere));
        $this->assertCount(3, $capturedCoalesced);
        $this->assertFalse($capturedCoalesced[0]->isDistinct());
        $this->assertFalse($capturedCoalesced[1]->isDistinct());
        $this->assertStringNotContainsString('SELECT DISTINCT', $mysqlComposer->composeSelect($capturedCoalesced[1]));
        $this->assertStringNotContainsString('SELECT DISTINCT', $pgComposer->composeSelect($capturedCoalesced[1]));

        // Scenario 3: baseQuery with a leftJoin -> DISTINCT required even on single-table branch!
        $capturedJoin = [];
        $repoJoin = $this->createRecordingRepository($capturedJoin, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
        ]);

        $emJoin = $this->createMock(EntityManager::class);
        $emJoin->method('getDefs')->willReturn($metadata->getDefs());
        $emJoin->method('getRDBRepository')->with('Contact')->willReturn($repoJoin);

        $finderJoin = new Finder(
            $emJoin,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->from('Contact')->leftJoin('teams'),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $twoPlainBranches = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('firstName'), 'Jane'))
            ->add(Cond::equal(Cond::column('code'), 'C-1'))
            ->build();

        $this->assertNull($finderJoin->findByWhere($this->createStubEntity('Contact'), $twoPlainBranches));
        $this->assertCount(2, $capturedJoin);
        $this->assertTrue($capturedJoin[0]->isDistinct());
        $this->assertTrue($capturedJoin[1]->isDistinct());

        // Scenario 4: baseQuery with a custom-where condition that adds a leftJoin -> DISTINCT required!
        $capturedBaseWhere = [];
        $repoBaseWhere = $this->createRecordingRepository($capturedBaseWhere, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
        ]);

        $emBaseWhere = $this->createMock(EntityManager::class);
        $emBaseWhere->method('getDefs')->willReturn($metadata->getDefs());
        $emBaseWhere->method('getRDBRepository')->with('Contact')->willReturn($repoBaseWhere);

        $finderBaseWhere = new Finder(
            $emBaseWhere,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->from('Contact')->where(['emailAddress=' => 'scope@example.com']),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNull($finderBaseWhere->findByWhere($this->createStubEntity('Contact'), $twoPlainBranches));
        $this->assertCount(2, $capturedBaseWhere);
        $this->assertTrue($capturedBaseWhere[0]->isDistinct());
        $this->assertTrue($capturedBaseWhere[1]->isDistinct());
    }

    public function testUnindexedSameTableFieldsCollapseIntoSingleQueryAndIndexedRunFirst(): void
    {
        $metadata = $this->createOrmMetadata();

        // 1. 3 unindexed varchar fields on Account (including website which only has a fulltext index)
        // must collapse into 1 single query in both checkByWhere() and findByWhere()!
        $capturedCheck = [];
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn(null);

        $repoCheck = $this->createMock(RDBRepository::class);
        $repoCheck->expects($this->once())
            ->method('where')
            ->willReturnCallback(function (WhereItem $w) use (&$capturedCheck, $selectBuilder) {
                $capturedCheck[] = $w->getRaw();
                return $selectBuilder;
            });

        $emCheck = $this->createMock(EntityManager::class);
        $emCheck->method('getDefs')->willReturn($metadata->getDefs());
        $emCheck->method('getRDBRepository')->with('Account')->willReturn($repoCheck);

        $finderCheck = new Finder(
            $emCheck,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        $unindexedOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('website'), 'https://acme.example'))
            ->add(Cond::equal(Cond::column('sicCode'), '1234'))
            ->add(Cond::equal(Cond::column('billingAddressPostalCode'), '10001'))
            ->build();

        $this->assertFalse($finderCheck->checkByWhere($this->createStubEntity('Account'), $unindexedOr));
        $this->assertCount(1, $capturedCheck);
        $this->assertSame(
            [
                'AND' => [
                    'OR' => [
                        ['website=' => 'https://acme.example'],
                        ['sicCode=' => '1234'],
                        ['billingAddressPostalCode=' => '10001'],
                    ],
                ],
            ],
            $capturedCheck[0],
        );

        // Same 3 unindexed fields in findByWhere() -> 1 single direct query!
        $capturedFind = [];
        $repoFind = $this->createRecordingRepository($capturedFind, [
            0 => new EntityCollection([]),
        ]);
        $emFind = $this->createMock(EntityManager::class);
        $emFind->method('getDefs')->willReturn($metadata->getDefs());
        $emFind->method('getRDBRepository')->with('Account')->willReturn($repoFind);

        $finderFind = new Finder(
            $emFind,
            $this->createSelectBuilderFactory('Account', OrmSelectBuilder::create()->from('Account')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNull($finderFind->findByWhere($this->createStubEntity('Account'), $unindexedOr));
        $this->assertCount(1, $capturedFind);

        // 2. Mix of indexed (name, emailAddress) + 2 unindexed (website, sicCode), even when unindexed appears first:
        // must split into 3 branches: name FIRST, emailAddress SECOND, (website OR sicCode) LAST!
        $capturedMix = [];
        $repoMix = $this->createMock(RDBRepository::class);
        $repoMix->expects($this->exactly(3))
            ->method('where')
            ->willReturnCallback(function (WhereItem $w) use (&$capturedMix, $selectBuilder) {
                $capturedMix[] = $w->getRaw();
                return $selectBuilder;
            });

        $emMix = $this->createMock(EntityManager::class);
        $emMix->method('getDefs')->willReturn($metadata->getDefs());
        $emMix->method('getRDBRepository')->with('Account')->willReturn($repoMix);

        $finderMix = new Finder(
            $emMix,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        $mixedOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('website'), 'https://acme.example'))
            ->add(Cond::equal(Cond::column('name'), 'Acme'))
            ->add(Cond::equal(Cond::column('sicCode'), '1234'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'info@acme.example'))
            ->build();

        $this->assertFalse($finderMix->checkByWhere($this->createStubEntity('Account'), $mixedOr));
        $this->assertSame(
            [
                ['AND' => ['name=' => 'Acme']],
                ['AND' => ['emailAddress=' => 'info@acme.example']],
                [
                    'AND' => [
                        'OR' => [
                            ['website=' => 'https://acme.example'],
                            ['sicCode=' => '1234'],
                        ],
                    ],
                ],
            ],
            $capturedMix,
        );
    }

    public function testCoalescesMultiEmailMultiPhoneNonAsciiPreservedAndStrictDedup(): void
    {
        $metadata = $this->createOrmMetadata();

        $capturedWhere = [];
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn(null);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')
            ->willReturnCallback(function (WhereItem $w) use (&$capturedWhere, $selectBuilder) {
                $capturedWhere[] = $w->getRaw();
                return $selectBuilder;
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($metadata->getDefs());
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $finder = new Finder(
            $em,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        // 5 ASCII emails (incl. mixed-case duplicates) + 3 phones -> 2 queries instead of 8!
        $multiEmailPhone = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('emailAddress'), 'Alice@Example.com'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'bob@example.com'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'ALICE@example.com'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'carol@example.com'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'Bob@Example.COM'))
            ->add(Cond::equal(Cond::column('phoneNumber'), '+15551110001'))
            ->add(Cond::equal(Cond::column('phoneNumber'), '+15551110002'))
            ->add(Cond::equal(Cond::column('phoneNumber'), '+15551110003'))
            ->build();

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Contact'), $multiEmailPhone));
        $this->assertSame(
            [
                ['AND' => ['emailAddress=' => ['alice@example.com', 'bob@example.com', 'carol@example.com']]],
                ['AND' => ['phoneNumber=' => ['+15551110001', '+15551110002', '+15551110003']]],
            ],
            $capturedWhere,
        );

        // Non-ASCII email must NOT be lowercased or coalesced into IN!
        $capturedWhere = [];
        $withNonAscii = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('emailAddress'), 'Alice@Example.com'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'Üser@example.com'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'bob@example.com'))
            ->build();

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Contact'), $withNonAscii));
        $this->assertSame(
            [
                ['AND' => ['emailAddress=' => ['alice@example.com', 'bob@example.com']]],
                ['AND' => ['emailAddress=' => 'Üser@example.com']],
            ],
            $capturedWhere,
        );

        // phoneNumberNumeric coalesces into IN!
        $capturedWhere = [];
        $multiNumericPhone = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('phoneNumberNumeric'), '15551110001'))
            ->add(Cond::equal(Cond::column('phoneNumberNumeric'), '15551110002'))
            ->add(Cond::equal(Cond::column('phoneNumberNumeric'), '15551110001'))
            ->build();

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Contact'), $multiNumericPhone));
        $this->assertSame(
            [
                ['AND' => ['phoneNumberNumeric=' => ['15551110001', '15551110002']]],
            ],
            $capturedWhere,
        );

        // Strict deduplication preserves '01' vs '1' (no loose array_unique collision),
        // and non-coalesceable values (null, bool, array) stay uncoalesced.
        $capturedWhere = [];
        $strictDedup = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('code'), '01'))
            ->add(Cond::equal(Cond::column('code'), '1'))
            ->add(Cond::equal(Cond::column('code'), '01'))
            ->build();

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Contact'), $strictDedup));
        $this->assertSame(
            [
                ['AND' => ['code=' => ['01', '1']]],
            ],
            $capturedWhere,
        );

        $capturedWhere = [];
        $nonCoalesceable = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('firstName'), null))
            ->add(Cond::equal(Cond::column('isActive'), true))
            ->add(Cond::in(Cond::column('firstName'), ['Alice', 'Bob']))
            ->build();

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Contact'), $nonCoalesceable));
        // firstName=['Alice','Bob'] is indexed (runs first), while firstName=null and isActive=true are unindexed
        // and NOT coalesced into any array.
        $this->assertSame(
            [
                ['AND' => ['firstName=' => ['Alice', 'Bob']]],
                [
                    'AND' => [
                        'OR' => [
                            ['firstName=' => null],
                            ['isActive=' => true],
                        ],
                    ],
                ],
            ],
            $capturedWhere,
        );
    }

    public function testExceedingMaxSplitBranchesFallsBackToSingleUnsplitQuery(): void
    {
        $metadata = $this->createOrmMetadata();

        // Build 17 distinct indexed/join branches (non-ASCII emails won't coalesce, so 17 separate branches > 16).
        $orBuilder = OrGroup::createBuilder();
        for ($i = 1; $i <= 17; $i++) {
            $orBuilder->add(Cond::equal(Cond::column('emailAddress'), "üser{$i}@example.com"));
        }
        $wideOr = $orBuilder->build();

        $capturedCheck = [];
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn(null);

        $repoCheck = $this->createMock(RDBRepository::class);
        $repoCheck->expects($this->once())
            ->method('where')
            ->willReturnCallback(function (WhereItem $w) use (&$capturedCheck, $selectBuilder) {
                $capturedCheck[] = $w->getRaw();
                return $selectBuilder;
            });

        $emCheck = $this->createMock(EntityManager::class);
        $emCheck->method('getDefs')->willReturn($metadata->getDefs());
        $emCheck->method('getRDBRepository')->with('Contact')->willReturn($repoCheck);

        $finderCheck = new Finder(
            $emCheck,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertFalse($finderCheck->checkByWhere($this->createStubEntity('Contact'), $wideOr));
        $this->assertCount(1, $capturedCheck);
        $this->assertSame($wideOr->getRaw(), $capturedCheck[0]);

        // Also verify findByWhere() falls back to 1 direct query!
        $capturedFind = [];
        $repoFind = $this->createRecordingRepository($capturedFind, [
            0 => new EntityCollection([]),
        ]);
        $emFind = $this->createMock(EntityManager::class);
        $emFind->method('getDefs')->willReturn($metadata->getDefs());
        $emFind->method('getRDBRepository')->with('Contact')->willReturn($repoFind);

        $finderFind = new Finder(
            $emFind,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNull($finderFind->findByWhere($this->createStubEntity('Contact'), $wideOr));
        $this->assertCount(1, $capturedFind);
        $this->assertSame($wideOr->getRaw(), $capturedFind[0]->getWhere()?->getRaw());
    }

    public function testNestedZeroKeyUnwrappingEmptyLogicalGroupsAndNotExistsBranches(): void
    {
        $metadata = $this->createOrmMetadata();

        $capturedWhere = [];
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn(null);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')
            ->willReturnCallback(function (WhereItem $w) use (&$capturedWhere, $selectBuilder) {
                $capturedWhere[] = $w->getRaw();
                return $selectBuilder;
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($metadata->getDefs());
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);

        $finder = new Finder(
            $em,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        // Nested [0 => [0 => ['name' => 'Acme']]] unwraps cleanly.
        $nestedValid = OrGroup::fromRaw([
            [0 => [0 => ['name' => 'Acme']]],
            ['emailAddress=' => 'info@acme.example'],
        ]);

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Account'), $nestedValid));
        $this->assertSame(
            [
                ['AND' => ['name' => 'Acme']],
                ['AND' => ['emailAddress=' => 'info@acme.example']],
            ],
            $capturedWhere,
        );

        // Nested [0 => [0 => 'raw expr']] falls back cleanly.
        /** @var array<int, array<string|int, mixed>> $capturedWhere */
        $capturedWhere = [];
        $nestedRaw = OrGroup::fromRaw([
            [0 => [0 => "LOWER:(name) = 'acme'"]],
            ['emailAddress=' => 'info@acme.example'],
        ]);

        $this->assertFalse($finder->checkByWhere($this->createStubEntity('Account'), $nestedRaw));
        $this->assertCount(1, $capturedWhere);
        $this->assertSame($nestedRaw->getRaw(), $capturedWhere[0]);

        // Top-level string-keyed empty 'AND' / 'OR' / 'NOT' inside OrGroup fall back cleanly.
        foreach (['AND', 'OR', 'NOT'] as $logicalOp) {
            /** @var array<int, array<string|int, mixed>> $capturedWhere */
            $capturedWhere = [];
            $emptyTop = OrGroup::fromRaw([
                $logicalOp => [],
                'emailAddress=' => 'info@acme.example',
            ]);

            $this->assertFalse($finder->checkByWhere($this->createStubEntity('Account'), $emptyTop));
            $this->assertCount(1, $capturedWhere);
            $this->assertSame($emptyTop->getRaw(), $capturedWhere[0]);
        }

        // Cond::not(...) and Cond::exists(...) inside OrGroup split cleanly and neither triggers DISTINCT.
        $subQuery = OrmSelectBuilder::create()
            ->from('EmailAddress')
            ->select('id')
            ->where(['lower=' => 'info@acme.example'])
            ->build();

        $notAndExists = OrGroup::createBuilder()
            ->add(Cond::not(Cond::equal(Cond::column('name'), 'Excluded')))
            ->add(Cond::exists($subQuery))
            ->build();

        $capturedFind = [];
        $repoFind = $this->createRecordingRepository($capturedFind, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
        ]);
        $emFind = $this->createMock(EntityManager::class);
        $emFind->method('getDefs')->willReturn($metadata->getDefs());
        $emFind->method('getRDBRepository')->with('Account')->willReturn($repoFind);

        $finderFind = new Finder(
            $emFind,
            $this->createSelectBuilderFactory('Account', OrmSelectBuilder::create()->from('Account')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNull($finderFind->findByWhere($this->createStubEntity('Account'), $notAndExists));
        $this->assertCount(2, $capturedFind);
        // EXISTS branch is classified as indexable/join -> runs first; NOT branch runs second. Neither needs DISTINCT.
        $this->assertFalse($capturedFind[0]->isDistinct());
        $this->assertFalse($capturedFind[1]->isDistinct());
        $this->assertArrayHasKey('EXISTS', $capturedFind[0]->getWhere()?->getRaw()['AND'] ?? []);
        $this->assertArrayHasKey('NOT', $capturedFind[1]->getWhere()?->getRaw()['AND'] ?? []);
    }

    public function testFindByWhereWrapsForbiddenAndBadRequestIntoRuntimeException(): void
    {
        foreach ([new Forbidden('Access denied'), new BadRequest('Bad query')] as $exception) {
            $appSelectBuilder = $this->createMock(SelectBuilder::class);
            $appSelectBuilder->method('from')->willReturnSelf();
            $appSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
            $appSelectBuilder->method('buildQueryBuilder')->willThrowException($exception);

            $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
            $selectBuilderFactory->method('create')->willReturn($appSelectBuilder);

            $finder = new Finder(
                $this->createMock(EntityManager::class),
                $selectBuilderFactory,
                $this->createMock(WhereBuilderFactory::class),
            );

            try {
                $finder->findByWhere(
                    $this->createStubEntity('Contact'),
                    Cond::equal(Cond::column('firstName'), 'Jane'),
                );
                $this->fail('Expected RuntimeException to be thrown.');
            } catch (RuntimeException $caught) {
                $this->assertSame($exception->getMessage(), $caught->getMessage());
                $this->assertSame($exception, $caught->getPrevious());
            }
        }
    }

    public function testCheckAndFindCacheWhereBuilderAndHandleMissingOrNullWhere(): void
    {
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn(null);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($selectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $whereBuilder = $this->createMock(WhereBuilder::class);
        $whereBuilder->expects($this->exactly(2))
            ->method('build')
            ->willReturnOnConsecutiveCalls(
                Cond::equal(Cond::column('firstName'), 'Jane'),
                null,
            );

        $whereBuilderFactory = $this->createMock(WhereBuilderFactory::class);
        $whereBuilderFactory->expects($this->exactly(2))
            ->method('has')
            ->willReturnMap([
                ['Contact', true],
                ['NoBuilderEntity', false],
            ]);
        // Must only instantiate WhereBuilder ONCE for 'Contact' despite two calls!
        $whereBuilderFactory->expects($this->once())
            ->method('create')
            ->with('Contact')
            ->willReturn($whereBuilder);

        $finder = new Finder(
            $em,
            $this->createMock(SelectBuilderFactory::class),
            $whereBuilderFactory,
        );

        // First call builds WhereItem and checks via repository.
        $this->assertFalse($finder->check($this->createStubEntity('Contact')));
        // Second call uses cached WhereBuilder; builder returns null -> find() returns null immediately.
        $this->assertNull($finder->find($this->createStubEntity('Contact')));

        // Missing WhereBuilder cached as null -> check() returns false, find() returns null without re-querying factory.
        $this->assertFalse($finder->check($this->createStubEntity('NoBuilderEntity')));
        $this->assertNull($finder->find($this->createStubEntity('NoBuilderEntity')));
    }

    public function testFindByWhereReturnsNullWhenFinalFetchIsEmptyAfterConcurrentDelete(): void
    {
        $captured = [];
        $repo = $this->createRecordingRepository($captured, [
            // Branch 1 finds 1 candidate ID.
            0 => new EntityCollection([$this->createStubEntity('Contact', 'deleted-in-race')]),
            // Branch 2 finds nothing.
            1 => new EntityCollection([]),
            // Final fetch finds 0 rows (record concurrently deleted or lost ACL visibility).
            2 => new EntityCollection([]),
        ]);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $finder = new Finder(
            $entityManager,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $where = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('firstName'), 'Race'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'race@example.com'))
            ->build();

        $this->assertNull($finder->findByWhere($this->createStubEntity('Contact'), $where));
        $this->assertCount(3, $captured);
        $this->assertSame([Attribute::ID => ['deleted-in-race']], $captured[2]->getWhere()?->getRaw());
    }

    public function testFindByWhereSingleBranchDirectFetchReturnsNullWhenEmpty(): void
    {
        $captured = [];
        $repo = $this->createRecordingRepository($captured, [
            0 => new EntityCollection([]),
        ]);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $finder = new Finder(
            $entityManager,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $where = Cond::equal(Cond::column('emailAddress'), 'nobody@example.com');

        $this->assertNull($finder->findByWhere($this->createStubEntity('Contact'), $where));
        $this->assertCount(1, $captured);
        $this->assertSame([], $captured[0]->getSelect());
    }

    public function testFindByWhereSkipsSplittingWhenImplicitJoinRequiredByForeignAttributeOrDotNotation(): void
    {
        $metadata = $this->createOrmMetadata();
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        // 1. FOREIGN attribute (accountName) inside OrGroup -> must NOT split; composes LEFT JOIN account on both engines.
        $capturedForeign = [];
        $repoForeign = $this->createRecordingRepository($capturedForeign, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
        ]);
        $emForeign = $this->createMock(EntityManager::class);
        $emForeign->method('getDefs')->willReturn($metadata->getDefs());
        $emForeign->method('getRDBRepository')->with('Contact')->willReturn($repoForeign);

        $finderForeign = new Finder(
            $emForeign,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $foreignOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('accountName'), 'Acme'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $this->assertNotNull($finderForeign->findByWhere($this->createStubEntity('Contact'), $foreignOr));
        $this->assertCount(1, $capturedForeign);

        $mysqlForeignSql = $mysqlComposer->composeSelect($capturedForeign[0]);
        $pgForeignSql = $pgComposer->composeSelect($capturedForeign[0]);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlForeignSql);
        $this->assertStringContainsString('account.name', $mysqlForeignSql);
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgForeignSql);
        $this->assertStringContainsString('"account"."name"', $pgForeignSql);

        // 2. Unjoined dot-notation (account.name) inside OrGroup -> must NOT split; composes LEFT JOIN account.
        $capturedDot = [];
        $repoDot = $this->createRecordingRepository($capturedDot, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-2')]),
        ]);
        $emDot = $this->createMock(EntityManager::class);
        $emDot->method('getDefs')->willReturn($metadata->getDefs());
        $emDot->method('getRDBRepository')->with('Contact')->willReturn($repoDot);

        $finderDot = new Finder(
            $emDot,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $dotOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('account.name'), 'Acme'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $this->assertNotNull($finderDot->findByWhere($this->createStubEntity('Contact'), $dotOr));
        $this->assertCount(1, $capturedDot);

        $mysqlDotSql = $mysqlComposer->composeSelect($capturedDot[0]);
        $pgDotSql = $pgComposer->composeSelect($capturedDot[0]);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlDotSql);
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgDotSql);

        // 3. baseQuery->getWhere() referencing FOREIGN attribute (accountName) -> must NOT split; composes LEFT JOIN account.
        $capturedBaseForeign = [];
        $repoBaseForeign = $this->createRecordingRepository($capturedBaseForeign, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-3')]),
        ]);
        $emBaseForeign = $this->createMock(EntityManager::class);
        $emBaseForeign->method('getDefs')->willReturn($metadata->getDefs());
        $emBaseForeign->method('getRDBRepository')->with('Contact')->willReturn($repoBaseForeign);

        $finderBaseForeign = new Finder(
            $emBaseForeign,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->from('Contact')->where(['accountName=' => 'Acme']),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $plainOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('firstName'), 'Jane'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $this->assertNotNull($finderBaseForeign->findByWhere($this->createStubEntity('Contact'), $plainOr));
        $this->assertCount(1, $capturedBaseForeign);

        $mysqlBaseSql = $mysqlComposer->composeSelect($capturedBaseForeign[0]);
        $pgBaseSql = $pgComposer->composeSelect($capturedBaseForeign[0]);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlBaseSql);
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgBaseSql);

        // 4. Complex expression containing unjoined relation (LOWER:(account.name)) -> must NOT split.
        $capturedComplex = [];
        $repoComplex = $this->createRecordingRepository($capturedComplex, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-4')]),
        ]);
        $emComplex = $this->createMock(EntityManager::class);
        $emComplex->method('getDefs')->willReturn($metadata->getDefs());
        $emComplex->method('getRDBRepository')->with('Contact')->willReturn($repoComplex);

        $finderComplex = new Finder(
            $emComplex,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $complexOr = OrGroup::fromRaw([
            ['LOWER:(account.name)=' => 'acme'],
            ['emailAddress=' => 'jane@example.com'],
        ]);

        $this->assertNotNull($finderComplex->findByWhere($this->createStubEntity('Contact'), $complexOr));
        $this->assertCount(1, $capturedComplex);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedComplex[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedComplex[0]));

        // 5. Explicit leftJoin('account') on baseQuery satisfies accountName -> splitting STILL works!
        $capturedExplicitJoin = [];
        $repoExplicitJoin = $this->createRecordingRepository($capturedExplicitJoin, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-5')]),
            1 => new EntityCollection([]),
            2 => new EntityCollection([$this->createStubEntity('Contact', 'dup-5')]),
        ]);
        $emExplicitJoin = $this->createMock(EntityManager::class);
        $emExplicitJoin->method('getDefs')->willReturn($metadata->getDefs());
        $emExplicitJoin->method('getRDBRepository')->with('Contact')->willReturn($repoExplicitJoin);

        $finderExplicitJoin = new Finder(
            $emExplicitJoin,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->from('Contact')->leftJoin('account'),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderExplicitJoin->findByWhere($this->createStubEntity('Contact'), $foreignOr));
        $this->assertCount(3, $capturedExplicitJoin);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedExplicitJoin[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedExplicitJoin[0]));
    }

    public function testFindByWherePreservesExplicitGroupByProjectionWithoutPrependingWildcard(): void
    {
        $metadata = $this->createOrmMetadata();
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        $captured = [];
        $repo = $this->createRecordingRepository($captured, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
        ]);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($metadata->getDefs());
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $baseBuilder = OrmSelectBuilder::create()
            ->from('Contact')
            ->select(['id', 'firstName'])
            ->group(['id', 'firstName']);

        $finder = new Finder(
            $em,
            $this->createSelectBuilderFactory('Contact', $baseBuilder),
            $this->createMock(WhereBuilderFactory::class),
        );

        $orWhere = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('firstName'), 'Jane'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $this->assertNotNull($finder->findByWhere($this->createStubEntity('Contact'), $orWhere));
        $this->assertCount(1, $captured);
        $this->assertSame(['id', 'firstName'], $captured[0]->getRaw()['select']);

        $mysqlSql = $mysqlComposer->composeSelect($captured[0]);
        $pgSql = $pgComposer->composeSelect($captured[0]);

        $this->assertStringContainsString('SELECT contact.id AS `id`, contact.first_name AS `firstName`', $mysqlSql);
        $this->assertStringContainsString('GROUP BY contact.id, contact.first_name', $mysqlSql);
        $this->assertStringNotContainsString('last_name', $mysqlSql);

        $this->assertStringContainsString('SELECT "contact"."id" AS "id", "contact"."first_name" AS "firstName"', $pgSql);
        $this->assertStringContainsString('GROUP BY "contact"."id", "contact"."first_name"', $pgSql);
        $this->assertStringNotContainsString('last_name', $pgSql);
    }

    public function testFindByWhereAppliesDistinctForSubqueryCustomWhereExpressionRhsNestedCustomWhereAndFromQuery(): void
    {
        $metadata = $this->createOrmMetadata([
            'storableSubqueryJoin' => [
                'type' => Entity::VARCHAR,
                'where' => [
                    'IN' => [
                        'leftJoins' => ['teams'],
                        'whereClause' => [
                            'teams.name=' => '{value}',
                        ],
                    ],
                ],
            ],
            'customNestedJoinWhere' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'whereClause' => [
                            'teams.id=' => '{value}',
                        ],
                    ],
                ],
            ],
            'customRawSqlWhere' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'sql' => 'contact.first_name = {value}',
                    ],
                ],
            ],
        ]);
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        // (a) Storable attribute with custom where['IN'] defining leftJoins queried via '=s' -> DISTINCT required!
        // Also verify plain 'id=s' STILL omits DISTINCT!
        $subQuery = OrmSelectBuilder::create()
            ->from('Team')
            ->select('name')
            ->where(['name=' => 'Alpha'])
            ->build();

        $idSubQuery = OrmSelectBuilder::create()
            ->from('Contact')
            ->select('id')
            ->where(['firstName=' => 'Jane'])
            ->build();

        $capturedSub = [];
        $repoSub = $this->createRecordingRepository($capturedSub, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
            2 => new EntityCollection([]),
        ]);
        $emSub = $this->createMock(EntityManager::class);
        $emSub->method('getDefs')->willReturn($metadata->getDefs());
        $emSub->method('getRDBRepository')->with('Contact')->willReturn($repoSub);

        $finderSub = new Finder(
            $emSub,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $subOr = OrGroup::fromRaw([
            ['storableSubqueryJoin=s' => $subQuery],
            ['id=s' => $idSubQuery],
            ['code=' => 'C-1'],
        ]);

        $this->assertNull($finderSub->findByWhere($this->createStubEntity('Contact'), $subOr));
        $this->assertCount(3, $capturedSub);
        $this->assertTrue($capturedSub[0]->isDistinct());
        $this->assertFalse($capturedSub[1]->isDistinct());
        $this->assertFalse($capturedSub[2]->isDistinct());

        // (b) Expression RHS (Expression::create('COALESCE:(firstName, lastName)')) on firstName= -> DISTINCT required on branch 1 only!
        $capturedExpr = [];
        $repoExpr = $this->createRecordingRepository($capturedExpr, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
        ]);
        $emExpr = $this->createMock(EntityManager::class);
        $emExpr->method('getDefs')->willReturn($metadata->getDefs());
        $emExpr->method('getRDBRepository')->with('Contact')->willReturn($repoExpr);

        $finderExpr = new Finder(
            $emExpr,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $exprOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('code'), 'C-1'))
            ->add(Cond::equal(Cond::column('firstName'), Expression::create('COALESCE:(firstName, lastName)')))
            ->build();

        $this->assertNull($finderExpr->findByWhere($this->createStubEntity('Contact'), $exprOr));
        $this->assertCount(2, $capturedExpr);
        $this->assertFalse($capturedExpr[0]->isDistinct());
        $this->assertTrue($capturedExpr[1]->isDistinct());
        $this->assertStringContainsString('SELECT DISTINCT', $mysqlComposer->composeSelect($capturedExpr[1]));
        $this->assertStringContainsString('SELECT DISTINCT', $pgComposer->composeSelect($capturedExpr[1]));

        // (b2) Raw Expression RHS (['firstName=' => Expression::create('COALESCE:(firstName, lastName)')]) without ':' -> DISTINCT required!
        $capturedRawExpr = [];
        $repoRawExpr = $this->createRecordingRepository($capturedRawExpr, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
        ]);
        $emRawExpr = $this->createMock(EntityManager::class);
        $emRawExpr->method('getDefs')->willReturn($metadata->getDefs());
        $emRawExpr->method('getRDBRepository')->with('Contact')->willReturn($repoRawExpr);

        $finderRawExpr = new Finder(
            $emRawExpr,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $rawExprOr = OrGroup::fromRaw([
            ['code=' => 'C-1'],
            ['firstName=' => Expression::create('COALESCE:(firstName, lastName)')],
        ]);

        $this->assertNull($finderRawExpr->findByWhere($this->createStubEntity('Contact'), $rawExprOr));
        $this->assertCount(2, $capturedRawExpr);
        $this->assertFalse($capturedRawExpr[0]->isDistinct());
        $this->assertTrue($capturedRawExpr[1]->isDistinct());

        // (b3) Expression RHS referencing select-joined attribute 'emailAddress' MUST skip splitting so LEFT JOIN emailAddress is kept!
        $capturedEmailRhs = [];
        $repoEmailRhs = $this->createRecordingRepository($capturedEmailRhs, [
            0 => new EntityCollection([]),
        ]);
        $emEmailRhs = $this->createMock(EntityManager::class);
        $emEmailRhs->method('getDefs')->willReturn($metadata->getDefs());
        $emEmailRhs->method('getRDBRepository')->with('Contact')->willReturn($repoEmailRhs);

        $finderEmailRhs = new Finder(
            $emEmailRhs,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $emailRhsOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('code'), 'C-1'))
            ->add(Cond::equal(Cond::column('firstName'), Expression::create('emailAddress')))
            ->build();

        $this->assertNull($finderEmailRhs->findByWhere($this->createStubEntity('Contact'), $emailRhsOr));
        $this->assertCount(1, $capturedEmailRhs);
        $this->assertStringContainsString('LEFT JOIN `email_address` AS `emailAddresses`', $mysqlComposer->composeSelect($capturedEmailRhs[0]));
        $this->assertStringContainsString('LEFT JOIN "email_address" AS "emailAddresses"', $pgComposer->composeSelect($capturedEmailRhs[0]));

        // (c) Custom where whose whereClause references teams.id (no top-level joins/leftJoins) OR raw 'sql' -> DISTINCT required!
        $capturedCustom = [];
        $repoCustom = $this->createRecordingRepository($capturedCustom, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
            2 => new EntityCollection([]),
        ]);
        $emCustom = $this->createMock(EntityManager::class);
        $emCustom->method('getDefs')->willReturn($metadata->getDefs());
        $emCustom->method('getRDBRepository')->with('Contact')->willReturn($repoCustom);

        $finderCustom = new Finder(
            $emCustom,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $customOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('customNestedJoinWhere'), 'team-1'))
            ->add(Cond::equal(Cond::column('customRawSqlWhere'), 'Jane'))
            ->add(Cond::equal(Cond::column('code'), 'C-1'))
            ->build();

        $this->assertNull($finderCustom->findByWhere($this->createStubEntity('Contact'), $customOr));
        $this->assertCount(3, $capturedCustom);
        $this->assertTrue($capturedCustom[0]->isDistinct());
        $this->assertTrue($capturedCustom[1]->isDistinct());
        $this->assertFalse($capturedCustom[2]->isDistinct());

        // (d) baseQuery with fromQuery -> DISTINCT required on all branches!
        $capturedFromQuery = [];
        $repoFromQuery = $this->createRecordingRepository($capturedFromQuery, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
        ]);
        $emFromQuery = $this->createMock(EntityManager::class);
        $emFromQuery->method('getDefs')->willReturn($metadata->getDefs());
        $emFromQuery->method('getRDBRepository')->with('Contact')->willReturn($repoFromQuery);

        $derivedSubQuery = OrmSelectBuilder::create()
            ->from('Contact')
            ->select(['id', 'firstName', 'code'])
            ->build();

        $finderFromQuery = new Finder(
            $emFromQuery,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->fromQuery($derivedSubQuery, 'contact'),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $twoPlain = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('firstName'), 'Jane'))
            ->add(Cond::equal(Cond::column('code'), 'C-1'))
            ->build();

        $this->assertNull($finderFromQuery->findByWhere($this->createStubEntity('Contact'), $twoPlain));
        $this->assertCount(2, $capturedFromQuery);
        $this->assertTrue($capturedFromQuery[0]->isDistinct());
        $this->assertTrue($capturedFromQuery[1]->isDistinct());
    }

    public function testNotStorableAttributesWithoutTypeKeyDoNotThrowTypeError(): void
    {
        $metadata = $this->createOrmMetadata([
            'virtualNoType' => [
                'notStorable' => true,
            ],
            'virtualCustomWhereNoType' => [
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'whereClause' => [
                            'firstName=' => '{value}',
                        ],
                    ],
                ],
            ],
        ]);

        $orWhere = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('virtualNoType'), 'foo'))
            ->add(Cond::equal(Cond::column('virtualCustomWhereNoType'), 'bar'))
            ->add(Cond::equal(Cond::column('code'), 'C-1'))
            ->build();

        // checkByWhere() must not throw TypeError.
        $capturedCheck = [];
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturn(null);

        $repoCheck = $this->createMock(RDBRepository::class);
        $repoCheck->method('where')
            ->willReturnCallback(function (WhereItem $w) use (&$capturedCheck, $selectBuilder) {
                $capturedCheck[] = $w->getRaw();
                return $selectBuilder;
            });

        $emCheck = $this->createMock(EntityManager::class);
        $emCheck->method('getDefs')->willReturn($metadata->getDefs());
        $emCheck->method('getRDBRepository')->with('Contact')->willReturn($repoCheck);

        $finderCheck = new Finder(
            $emCheck,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertFalse($finderCheck->checkByWhere($this->createStubEntity('Contact'), $orWhere));
        $this->assertCount(3, $capturedCheck);

        // findByWhere() must not throw TypeError and evaluates DISTINCT accurately.
        $capturedFind = [];
        $repoFind = $this->createRecordingRepository($capturedFind, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
            2 => new EntityCollection([]),
        ]);

        $emFind = $this->createMock(EntityManager::class);
        $emFind->method('getDefs')->willReturn($metadata->getDefs());
        $emFind->method('getRDBRepository')->with('Contact')->willReturn($repoFind);

        $finderFind = new Finder(
            $emFind,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNull($finderFind->findByWhere($this->createStubEntity('Contact'), $orWhere));
        $this->assertCount(3, $capturedFind);
        // Branch 0: virtualCustomWhereNoType (indexable/custom where with safe base-table whereClause) -> NO DISTINCT.
        $this->assertFalse($capturedFind[0]->isDistinct());
        // Branch 1: code (indexed base-table column) -> NO DISTINCT.
        $this->assertFalse($capturedFind[1]->isDistinct());
        // Branch 2: virtualNoType (notStorable without custom where, unindexed -> trailing branch) -> DISTINCT.
        $this->assertTrue($capturedFind[2]->isDistinct());
    }

    public function testFindByWhereSkipsSplittingWhenBaseQueryHasForUpdateForShareOrCustomHaving(): void
    {
        $metadata = $this->createOrmMetadata();

        $orWhere = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('firstName'), 'Jane'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        // 1. forUpdate()
        $capturedForUpdate = [];
        $repoForUpdate = $this->createRecordingRepository($capturedForUpdate, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
        ]);
        $emForUpdate = $this->createMock(EntityManager::class);
        $emForUpdate->method('getDefs')->willReturn($metadata->getDefs());
        $emForUpdate->method('getRDBRepository')->with('Contact')->willReturn($repoForUpdate);

        $finderForUpdate = new Finder(
            $emForUpdate,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->from('Contact')->forUpdate(),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderForUpdate->findByWhere($this->createStubEntity('Contact'), $orWhere));
        $this->assertCount(1, $capturedForUpdate);
        $this->assertTrue($capturedForUpdate[0]->isForUpdate());

        // 2. forShare()
        $capturedForShare = [];
        $repoForShare = $this->createRecordingRepository($capturedForShare, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-2')]),
        ]);
        $emForShare = $this->createMock(EntityManager::class);
        $emForShare->method('getDefs')->willReturn($metadata->getDefs());
        $emForShare->method('getRDBRepository')->with('Contact')->willReturn($repoForShare);

        $finderForShare = new Finder(
            $emForShare,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->from('Contact')->forShare(),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderForShare->findByWhere($this->createStubEntity('Contact'), $orWhere));
        $this->assertCount(1, $capturedForShare);
        $this->assertTrue($capturedForShare[0]->isForShare());

        // 3. customHaving
        $capturedCustomHaving = [];
        $repoCustomHaving = $this->createRecordingRepository($capturedCustomHaving, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-3')]),
        ]);
        $emCustomHaving = $this->createMock(EntityManager::class);
        $emCustomHaving->method('getDefs')->willReturn($metadata->getDefs());
        $emCustomHaving->method('getRDBRepository')->with('Contact')->willReturn($repoCustomHaving);

        $finderCustomHaving = new Finder(
            $emCustomHaving,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->clone(Select::fromRaw([
                    'from' => 'Contact',
                    'customHaving' => 'COUNT(contact.id) > 0',
                ])),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderCustomHaving->findByWhere($this->createStubEntity('Contact'), $orWhere));
        $this->assertCount(1, $capturedCustomHaving);
        $this->assertSame('COUNT(contact.id) > 0', $capturedCustomHaving[0]->getRaw()['customHaving']);

        // 4. customWhere
        $capturedCustomWhere = [];
        $repoCustomWhere = $this->createRecordingRepository($capturedCustomWhere, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-4')]),
        ]);
        $emCustomWhere = $this->createMock(EntityManager::class);
        $emCustomWhere->method('getDefs')->willReturn($metadata->getDefs());
        $emCustomWhere->method('getRDBRepository')->with('Contact')->willReturn($repoCustomWhere);

        $finderCustomWhere = new Finder(
            $emCustomWhere,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->clone(Select::fromRaw([
                    'from' => 'Contact',
                    'customWhere' => "AND account.name = 'Acme'",
                ])),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderCustomWhere->findByWhere($this->createStubEntity('Contact'), $orWhere));
        $this->assertCount(1, $capturedCustomWhere);
        $this->assertSame("AND account.name = 'Acme'", $capturedCustomWhere[0]->getRaw()['customWhere']);
    }

    public function testFindByWhereSkipsSplittingForColonForeignComparisonSelfReferentialMultiWordEntityAndRawSqlCustomWhere(): void
    {
        $metadata = $this->createOrmMetadata([
            'customSqlAccountWhere' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'sql' => 'account.name = {value}',
                    ],
                ],
            ],
            'customStringAccountWhere' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => 'account.name = {value}',
                ],
            ],
        ]);
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        // 1. Typed column-to-column comparison with trailing ':' on FOREIGN LHS ('accountName=:' => 'firstName').
        $capturedColonLhs = [];
        $repoColonLhs = $this->createRecordingRepository($capturedColonLhs, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
        ]);
        $emColonLhs = $this->createMock(EntityManager::class);
        $emColonLhs->method('getDefs')->willReturn($metadata->getDefs());
        $emColonLhs->method('getRDBRepository')->with('Contact')->willReturn($repoColonLhs);

        $finderColonLhs = new Finder(
            $emColonLhs,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $colonLhsOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('accountName'), Cond::column('firstName')))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $this->assertNotNull($finderColonLhs->findByWhere($this->createStubEntity('Contact'), $colonLhsOr));
        $this->assertCount(1, $capturedColonLhs);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedColonLhs[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedColonLhs[0]));

        // 2. Typed column-to-column comparison with FOREIGN RHS ('firstName=:' => 'accountName').
        $capturedColonRhs = [];
        $repoColonRhs = $this->createRecordingRepository($capturedColonRhs, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-2')]),
        ]);
        $emColonRhs = $this->createMock(EntityManager::class);
        $emColonRhs->method('getDefs')->willReturn($metadata->getDefs());
        $emColonRhs->method('getRDBRepository')->with('Contact')->willReturn($repoColonRhs);

        $finderColonRhs = new Finder(
            $emColonRhs,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $colonRhsOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('firstName'), Cond::column('accountName')))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $this->assertNotNull($finderColonRhs->findByWhere($this->createStubEntity('Contact'), $colonRhsOr));
        $this->assertCount(1, $capturedColonRhs);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedColonRhs[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedColonRhs[0]));

        // 3. Multi-word entity (SalesOrder -> table sales_order) with self-named BELONGS_TO relation 'salesOrder'.
        $salesOrderMetaData = new \Espo\ORM\Metadata(
            new class implements \Espo\ORM\MetadataDataProvider {
                public function get(): array
                {
                    return [
                        'SalesOrder' => [
                            'attributes' => [
                                'id' => ['type' => Entity::ID],
                                'deleted' => ['type' => Entity::BOOL, 'default' => false],
                                'name' => ['type' => Entity::VARCHAR],
                                'salesOrderId' => ['type' => Entity::FOREIGN_ID],
                                'salesOrderName' => [
                                    'type' => Entity::FOREIGN,
                                    'relation' => 'salesOrder',
                                    'foreign' => 'name',
                                ],
                            ],
                            'relations' => [
                                'salesOrder' => [
                                    'type' => Entity::BELONGS_TO,
                                    'entity' => 'SalesOrder',
                                    'key' => 'salesOrderId',
                                    'foreignKey' => 'id',
                                ],
                            ],
                            'indexes' => [
                                'name' => ['columns' => ['name']],
                            ],
                        ],
                    ];
                }
            }
        );
        [$soMysqlComposer, $soPgComposer] = $this->createQueryComposers($salesOrderMetaData);

        $capturedSo = [];
        $repoSo = $this->createRecordingRepository($capturedSo, [
            0 => new EntityCollection([$this->createStubEntity('SalesOrder', 'so-1')]),
        ]);
        $emSo = $this->createMock(EntityManager::class);
        $emSo->method('getDefs')->willReturn($salesOrderMetaData->getDefs());
        $emSo->method('getRDBRepository')->with('SalesOrder')->willReturn($repoSo);

        $finderSo = new Finder(
            $emSo,
            $this->createSelectBuilderFactory('SalesOrder', OrmSelectBuilder::create()->from('SalesOrder')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $soOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('salesOrderName'), 'Parent SO'))
            ->add(Cond::equal(Cond::column('name'), 'Child SO'))
            ->build();

        $this->assertNotNull($finderSo->findByWhere($this->createStubEntity('SalesOrder'), $soOr));
        $this->assertCount(1, $capturedSo);
        $this->assertStringContainsString('LEFT JOIN `sales_order` AS `salesOrder`', $soMysqlComposer->composeSelect($capturedSo[0]));
        $this->assertStringContainsString('LEFT JOIN "sales_order" AS "salesOrder"', $soPgComposer->composeSelect($capturedSo[0]));

        // 4. Custom where with raw 'sql' referencing unjoined account.name -> must skip splitting!
        $capturedSqlWhere = [];
        $repoSqlWhere = $this->createRecordingRepository($capturedSqlWhere, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-3')]),
        ]);
        $emSqlWhere = $this->createMock(EntityManager::class);
        $emSqlWhere->method('getDefs')->willReturn($metadata->getDefs());
        $emSqlWhere->method('getRDBRepository')->with('Contact')->willReturn($repoSqlWhere);

        $finderSqlWhere = new Finder(
            $emSqlWhere,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $sqlWhereOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('customSqlAccountWhere'), 'Acme'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $this->assertNotNull($finderSqlWhere->findByWhere($this->createStubEntity('Contact'), $sqlWhereOr));
        $this->assertCount(1, $capturedSqlWhere);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedSqlWhere[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedSqlWhere[0]));

        // 5. Custom where with raw string definition referencing unjoined account.name -> must skip splitting!
        $capturedStrWhere = [];
        $repoStrWhere = $this->createRecordingRepository($capturedStrWhere, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-4')]),
        ]);
        $emStrWhere = $this->createMock(EntityManager::class);
        $emStrWhere->method('getDefs')->willReturn($metadata->getDefs());
        $emStrWhere->method('getRDBRepository')->with('Contact')->willReturn($repoStrWhere);

        $finderStrWhere = new Finder(
            $emStrWhere,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $strWhereOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('customStringAccountWhere'), 'Acme'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $this->assertNotNull($finderStrWhere->findByWhere($this->createStubEntity('Contact'), $strWhereOr));
        $this->assertCount(1, $capturedStrWhere);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedStrWhere[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedStrWhere[0]));
    }

    /**
     * Creates a mock RDBRepository whose where() backs every call with a real OrmSelectBuilder
     * so checkByWhere() tests inspect exact compiled Select objects on real SQL composers.
     *
     * @param Select[] $capturedQueries
     * @param array<int, ?Entity> $findOneResults
     * @return RDBRepository<Entity>
     */
    private function createCheckRecordingRepository(
        string $entityType,
        array &$capturedQueries,
        array $findOneResults,
    ): RDBRepository {
        $callIndex = 0;

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('where')
            ->willReturnCallback(function ($clause = [], $value = null) use (
                $entityType,
                &$capturedQueries,
                &$callIndex,
                $findOneResults,
            ) {
                $idx = $callIndex++;
                $realBuilder = OrmSelectBuilder::create()
                    ->from($entityType)
                    ->where($clause, $value);
                $mockBuilder = $this->createMock(RDBSelectBuilder::class);

                $mockBuilder->method('select')
                    ->willReturnCallback(function ($select, ?string $alias = null) use ($realBuilder, $mockBuilder) {
                        $realBuilder->select($select, $alias);
                        return $mockBuilder;
                    });
                $mockBuilder->method('findOne')
                    ->willReturnCallback(function () use ($realBuilder, &$capturedQueries, $findOneResults, $idx) {
                        $capturedQueries[] = $realBuilder->limit(0, 1)->build();

                        return $findOneResults[$idx] ?? null;
                    });

                return $mockBuilder;
            });

        return $repository;
    }

    public function testCheckByWhereOmitsSelectIdWhenBranchRequiresImplicitJoinAndPreservesItOtherwise(): void
    {
        $metadata = $this->createOrmMetadata();
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        // 1. OrGroup with accountName='Acme' (implicit BELONGS_TO join) + emailAddress='jane@example.com' (no implicit join).
        $capturedOr = [];
        $repoOr = $this->createCheckRecordingRepository('Contact', $capturedOr, [
            0 => null,
            1 => $this->createStubEntity('Contact', 'dup-email'),
        ]);

        $emOr = $this->createMock(EntityManager::class);
        $emOr->method('getDefs')->willReturn($metadata->getDefs());
        $emOr->method('getRDBRepository')->with('Contact')->willReturn($repoOr);

        $finderOr = new Finder(
            $emOr,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        $foreignOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('accountName'), 'Acme'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $this->assertTrue($finderOr->checkByWhere($this->createStubEntity('Contact'), $foreignOr));
        $this->assertCount(2, $capturedOr);

        // Branch 0 (accountName): select(Attribute::ID) MUST be omitted so BaseQueryComposer auto-attaches LEFT JOIN account!
        $this->assertSame([], $capturedOr[0]->getRaw()['select'] ?? []);
        $mysqlBranch0 = $mysqlComposer->composeSelect($capturedOr[0]);
        $pgBranch0 = $pgComposer->composeSelect($capturedOr[0]);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlBranch0);
        $this->assertStringContainsString('account.name', $mysqlBranch0);
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgBranch0);
        $this->assertStringContainsString('"account"."name"', $pgBranch0);

        // Branch 1 (emailAddress): select(Attribute::ID) MUST still be applied!
        $this->assertSame([Attribute::ID], $capturedOr[1]->getRaw()['select'] ?? []);

        // 2. Single-branch accountName='Acme' -> select(Attribute::ID) MUST be omitted so LEFT JOIN account is emitted!
        $capturedSingle = [];
        $repoSingle = $this->createCheckRecordingRepository('Contact', $capturedSingle, [
            0 => $this->createStubEntity('Contact', 'dup-acct'),
        ]);

        $emSingle = $this->createMock(EntityManager::class);
        $emSingle->method('getDefs')->willReturn($metadata->getDefs());
        $emSingle->method('getRDBRepository')->with('Contact')->willReturn($repoSingle);

        $finderSingle = new Finder(
            $emSingle,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        $singleForeign = Cond::equal(Cond::column('accountName'), 'Acme');
        $this->assertTrue($finderSingle->checkByWhere($this->createStubEntity('Contact'), $singleForeign));
        $this->assertCount(1, $capturedSingle);
        $this->assertSame([], $capturedSingle[0]->getRaw()['select'] ?? []);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedSingle[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedSingle[0]));

        // 3. Normal firstName+lastName / emailAddress branches MUST still call select(Attribute::ID)!
        $capturedNormal = [];
        $repoNormal = $this->createCheckRecordingRepository('Contact', $capturedNormal, [
            0 => null,
            1 => null,
        ]);

        $emNormal = $this->createMock(EntityManager::class);
        $emNormal->method('getDefs')->willReturn($metadata->getDefs());
        $emNormal->method('getRDBRepository')->with('Contact')->willReturn($repoNormal);

        $finderNormal = new Finder(
            $emNormal,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WhereBuilderFactory::class),
        );

        $normalOr = OrGroup::createBuilder()
            ->add(Cond::and(
                Cond::equal(Cond::column('firstName'), 'Jane'),
                Cond::equal(Cond::column('lastName'), 'Doe'),
            ))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $this->assertFalse($finderNormal->checkByWhere($this->createStubEntity('Contact'), $normalOr));
        $this->assertCount(2, $capturedNormal);
        $this->assertSame([Attribute::ID], $capturedNormal[0]->getRaw()['select'] ?? []);
        $this->assertSame([Attribute::ID], $capturedNormal[1]->getRaw()['select'] ?? []);
    }

    public function testFindByWhereSkipsSplittingForCustomJoinExplicitJoinOnConditionsAndCorrelatedSubqueries(): void
    {
        $metadata = $this->createOrmMetadata();
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        $plainOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('firstName'), 'Jane'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        // 1. baseQuery with customJoin referencing account.assigned_user_id -> must skip splitting!
        $capturedCustomJoin = [];
        $repoCustomJoin = $this->createRecordingRepository($capturedCustomJoin, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-1')]),
        ]);
        $emCustomJoin = $this->createMock(EntityManager::class);
        $emCustomJoin->method('getDefs')->willReturn($metadata->getDefs());
        $emCustomJoin->method('getRDBRepository')->with('Contact')->willReturn($repoCustomJoin);

        $finderCustomJoin = new Finder(
            $emCustomJoin,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->clone(Select::fromRaw([
                    'from' => 'Contact',
                    'customJoin' => 'LEFT JOIN user AS acct_owner ON acct_owner.id = account.assigned_user_id',
                ])),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderCustomJoin->findByWhere($this->createStubEntity('Contact'), $plainOr));
        $this->assertCount(1, $capturedCustomJoin);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedCustomJoin[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedCustomJoin[0]));

        // 2. baseQuery with explicit leftJoin ON condition referencing account.assignedUserId -> must skip splitting!
        $capturedJoinOn = [];
        $repoJoinOn = $this->createRecordingRepository($capturedJoinOn, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-2')]),
        ]);
        $emJoinOn = $this->createMock(EntityManager::class);
        $emJoinOn->method('getDefs')->willReturn($metadata->getDefs());
        $emJoinOn->method('getRDBRepository')->with('Contact')->willReturn($repoJoinOn);

        $finderJoinOn = new Finder(
            $emJoinOn,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()
                    ->from('Contact')
                    ->leftJoin('User', 'acctOwner', ['acctOwner.id:' => 'account.assignedUserId']),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderJoinOn->findByWhere($this->createStubEntity('Contact'), $plainOr));
        $this->assertCount(1, $capturedJoinOn);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedJoinOn[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedJoinOn[0]));

        // 3. OrGroup with correlated EXISTS referencing account.id -> must skip splitting!
        $capturedExists = [];
        $repoExists = $this->createRecordingRepository($capturedExists, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-3')]),
        ]);
        $emExists = $this->createMock(EntityManager::class);
        $emExists->method('getDefs')->willReturn($metadata->getDefs());
        $emExists->method('getRDBRepository')->with('Contact')->willReturn($repoExists);

        $finderExists = new Finder(
            $emExists,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $correlatedExists = OrmSelectBuilder::create()
            ->from('Account', 'a2')
            ->select('id')
            ->where(['a2.parentId:' => 'account.id'])
            ->build();

        $existsOr = OrGroup::createBuilder()
            ->add(Cond::exists($correlatedExists))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $this->assertNotNull($finderExists->findByWhere($this->createStubEntity('Contact'), $existsOr));
        $this->assertCount(1, $capturedExists);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedExists[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedExists[0]));

        // 4. OrGroup with correlated id=s subquery referencing account.id -> must skip splitting!
        $capturedSubIn = [];
        $repoSubIn = $this->createRecordingRepository($capturedSubIn, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-4')]),
        ]);
        $emSubIn = $this->createMock(EntityManager::class);
        $emSubIn->method('getDefs')->willReturn($metadata->getDefs());
        $emSubIn->method('getRDBRepository')->with('Contact')->willReturn($repoSubIn);

        $finderSubIn = new Finder(
            $emSubIn,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $correlatedOppSub = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('contactId')
            ->where(['accountId:' => 'account.id'])
            ->build();

        $subInOr = OrGroup::fromRaw([
            ['id=s' => $correlatedOppSub],
            ['emailAddress=' => 'jane@example.com'],
        ]);

        $this->assertNotNull($finderSubIn->findByWhere($this->createStubEntity('Contact'), $subInOr));
        $this->assertCount(1, $capturedSubIn);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedSubIn[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedSubIn[0]));

        // 5. OnlyTeam-style id=s on Contact with leftJoin EntityTeam -> MUST STILL split!
        $onlyTeamSub = OrmSelectBuilder::create()
            ->select(Attribute::ID)
            ->from('Contact')
            ->leftJoin('EntityTeam', 'entityTeam', [
                'entityTeam.entityId:' => Attribute::ID,
                'entityTeam.entityType' => 'Contact',
                'entityTeam.deleted' => false,
            ])
            ->where([
                'OR' => [
                    'entityTeam.teamId' => ['team-1'],
                    'assignedUserId' => 'user-1',
                ],
            ])
            ->build();

        $capturedOnlyTeam = [];
        $repoOnlyTeam = $this->createRecordingRepository($capturedOnlyTeam, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'dup-5')]),
            1 => new EntityCollection([]),
            2 => new EntityCollection([$this->createStubEntity('Contact', 'dup-5')]),
        ]);
        $emOnlyTeam = $this->createMock(EntityManager::class);
        $emOnlyTeam->method('getDefs')->willReturn($metadata->getDefs());
        $emOnlyTeam->method('getRDBRepository')->with('Contact')->willReturn($repoOnlyTeam);

        $finderOnlyTeam = new Finder(
            $emOnlyTeam,
            $this->createSelectBuilderFactory(
                'Contact',
                OrmSelectBuilder::create()->from('Contact')->where(['id=s' => $onlyTeamSub]),
            ),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderOnlyTeam->findByWhere($this->createStubEntity('Contact'), $plainOr));
        $this->assertCount(3, $capturedOnlyTeam);
        $this->assertSame([Attribute::ID], $capturedOnlyTeam[0]->getRaw()['select'] ?? []);
        $this->assertSame([Attribute::ID], $capturedOnlyTeam[1]->getRaw()['select'] ?? []);

        // 6. Non-correlated EXISTS on Team -> MUST STILL split!
        $nonCorrelatedExists = OrmSelectBuilder::create()
            ->from('Team')
            ->select('id')
            ->where(['name' => 'Alpha'])
            ->build();

        $nonCorrelatedOr = OrGroup::createBuilder()
            ->add(Cond::exists($nonCorrelatedExists))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $capturedNonCorr = [];
        $repoNonCorr = $this->createRecordingRepository($capturedNonCorr, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
        ]);
        $emNonCorr = $this->createMock(EntityManager::class);
        $emNonCorr->method('getDefs')->willReturn($metadata->getDefs());
        $emNonCorr->method('getRDBRepository')->with('Contact')->willReturn($repoNonCorr);

        $finderNonCorr = new Finder(
            $emNonCorr,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNull($finderNonCorr->findByWhere($this->createStubEntity('Contact'), $nonCorrelatedOr));
        $this->assertCount(2, $capturedNonCorr);
        $this->assertSame([Attribute::ID], $capturedNonCorr[0]->getRaw()['select'] ?? []);
        $this->assertSame([Attribute::ID], $capturedNonCorr[1]->getRaw()['select'] ?? []);
    }

    public function testImplicitJoinGuardHandlesUnaliasedMultiWordSubqueryCustomWhereJoinOnAndSubqueryOrderGroup(): void
    {
        // 1. Unaliased subquery from('SalesOrder') referencing outer implicit BELONGS_TO 'salesOrder'.
        $salesOrderMetaData = new \Espo\ORM\Metadata(
            new class implements \Espo\ORM\MetadataDataProvider {
                public function get(): array
                {
                    return [
                        'SalesOrder' => [
                            'attributes' => [
                                'id' => ['type' => Entity::ID],
                                'deleted' => ['type' => Entity::BOOL, 'default' => false],
                                'name' => ['type' => Entity::VARCHAR],
                                'salesOrderId' => ['type' => Entity::FOREIGN_ID],
                                'salesOrderName' => [
                                    'type' => Entity::FOREIGN,
                                    'relation' => 'salesOrder',
                                    'foreign' => 'name',
                                ],
                            ],
                            'relations' => [
                                'salesOrder' => [
                                    'type' => Entity::BELONGS_TO,
                                    'entity' => 'SalesOrder',
                                    'key' => 'salesOrderId',
                                    'foreignKey' => 'id',
                                ],
                            ],
                            'indexes' => [
                                'name' => ['columns' => ['name']],
                            ],
                        ],
                    ];
                }
            }
        );
        [$soMysql, $soPg] = $this->createQueryComposers($salesOrderMetaData);

        $subSo = OrmSelectBuilder::create()
            ->from('SalesOrder')
            ->select('id')
            ->where(['salesOrderId:' => 'salesOrder.id'])
            ->build();

        $soOr = OrGroup::createBuilder()
            ->add(Cond::exists($subSo))
            ->add(Cond::equal(Cond::column('name'), 'Child SO'))
            ->build();

        $capturedSoFind = [];
        $repoSoFind = $this->createRecordingRepository($capturedSoFind, [
            0 => new EntityCollection([$this->createStubEntity('SalesOrder', 'so-1')]),
        ]);
        $emSoFind = $this->createMock(EntityManager::class);
        $emSoFind->method('getDefs')->willReturn($salesOrderMetaData->getDefs());
        $emSoFind->method('getRDBRepository')->with('SalesOrder')->willReturn($repoSoFind);

        $finderSo = new Finder(
            $emSoFind,
            $this->createSelectBuilderFactory('SalesOrder', OrmSelectBuilder::create()->from('SalesOrder')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderSo->findByWhere($this->createStubEntity('SalesOrder'), $soOr));
        $this->assertCount(1, $capturedSoFind);
        $this->assertStringContainsString('LEFT JOIN `sales_order` AS `salesOrder`', $soMysql->composeSelect($capturedSoFind[0]));
        $this->assertStringContainsString('LEFT JOIN "sales_order" AS "salesOrder"', $soPg->composeSelect($capturedSoFind[0]));

        // 2. Custom where attribute whose leftJoins ON condition references outer implicit 'account.assignedUserId'.
        $metadata = $this->createOrmMetadata([
            'accountOwnerUserName' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'leftJoins' => [
                            ['User', 'acctOwner', ['acctOwner.id:' => 'account.assignedUserId']],
                        ],
                        'whereClause' => [
                            'acctOwner.userName=' => '{value}',
                        ],
                    ],
                ],
            ],
        ]);
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        $customJoinOnOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('accountOwnerUserName'), 'admin'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $capturedCustomOn = [];
        $repoCustomOn = $this->createRecordingRepository($capturedCustomOn, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'c-1')]),
        ]);
        $emCustomOn = $this->createMock(EntityManager::class);
        $emCustomOn->method('getDefs')->willReturn($metadata->getDefs());
        $emCustomOn->method('getRDBRepository')->with('Contact')->willReturn($repoCustomOn);

        $finderCustomOn = new Finder(
            $emCustomOn,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderCustomOn->findByWhere($this->createStubEntity('Contact'), $customJoinOnOr));
        $this->assertCount(1, $capturedCustomOn);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedCustomOn[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedCustomOn[0]));

        // 3. Correlated subquery ordering/grouping by outer implicit 'account.id' -> must skip splitting!
        $subOrder = OrmSelectBuilder::create()
            ->from('Opportunity', 'opp')
            ->select('opp.contactId')
            ->order('EQUAL:(opp.accountId, account.id)', 'DESC')
            ->limit(0, 1)
            ->build();

        $orderSubOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('id'), $subOrder))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $capturedOrderSub = [];
        $repoOrderSub = $this->createRecordingRepository($capturedOrderSub, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'c-2')]),
        ]);
        $emOrderSub = $this->createMock(EntityManager::class);
        $emOrderSub->method('getDefs')->willReturn($metadata->getDefs());
        $emOrderSub->method('getRDBRepository')->with('Contact')->willReturn($repoOrderSub);

        $finderOrderSub = new Finder(
            $emOrderSub,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderOrderSub->findByWhere($this->createStubEntity('Contact'), $orderSubOr));
        $this->assertCount(1, $capturedOrderSub);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedOrderSub[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedOrderSub[0]));

        // 4. Correlated subquery GROUP BY referencing outer implicit 'account.id' -> must skip splitting!
        $subGroup = OrmSelectBuilder::create()
            ->from('Opportunity', 'opp')
            ->select('opp.contactId')
            ->group(['opp.contactId', 'account.id'])
            ->build();

        $groupSubOr = OrGroup::fromRaw([
            ['id=s' => $subGroup],
            ['emailAddress=' => 'jane@example.com'],
        ]);

        $capturedGroupSub = [];
        $repoGroupSub = $this->createRecordingRepository($capturedGroupSub, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'c-3')]),
        ]);
        $emGroupSub = $this->createMock(EntityManager::class);
        $emGroupSub->method('getDefs')->willReturn($metadata->getDefs());
        $emGroupSub->method('getRDBRepository')->with('Contact')->willReturn($repoGroupSub);

        $finderGroupSub = new Finder(
            $emGroupSub,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderGroupSub->findByWhere($this->createStubEntity('Contact'), $groupSubOr));
        $this->assertCount(1, $capturedGroupSub);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedGroupSub[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedGroupSub[0]));
    }

    public function testImplicitJoinGuardHandlesFunctionWrappedForeignSelectBackedAttrAndPhoneIntCoalescing(): void
    {
        $metadata = $this->createOrmMetadata([
            'accountLabelExpr' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'select' => 'account.name',
            ],
        ]);
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        // 1. checkByWhere() with LOWER:(accountName) must omit select(['id']) so implicit LEFT JOIN account survives.
        $lowerForeignWhere = Cond::equal(Expression::create('LOWER:(accountName)'), 'acme');

        $capturedCheck = [];
        $repoCheck = $this->createCheckRecordingRepository('Contact', $capturedCheck, [
            0 => $this->createStubEntity('Contact', 'c-fn-1'),
        ]);
        $emCheck = $this->createMock(EntityManager::class);
        $emCheck->method('getDefs')->willReturn($metadata->getDefs());
        $emCheck->method('getRDBRepository')->with('Contact')->willReturn($repoCheck);

        $finderCheck = new Finder(
            $emCheck,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertTrue($finderCheck->checkByWhere($this->createStubEntity('Contact'), $lowerForeignWhere));
        $this->assertCount(1, $capturedCheck);
        $this->assertSame([], $capturedCheck[0]->getRaw()['select'] ?? []);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedCheck[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedCheck[0]));

        // 2. findByWhere() OR-branch with LOWER:(accountName) must skip splitting so LEFT JOIN account survives.
        $lowerForeignOr = OrGroup::createBuilder()
            ->add(Cond::equal(Expression::create('LOWER:(accountName)'), 'acme'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $capturedFindFn = [];
        $repoFindFn = $this->createRecordingRepository($capturedFindFn, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'c-fn-2')]),
        ]);
        $emFindFn = $this->createMock(EntityManager::class);
        $emFindFn->method('getDefs')->willReturn($metadata->getDefs());
        $emFindFn->method('getRDBRepository')->with('Contact')->willReturn($repoFindFn);

        $finderFindFn = new Finder(
            $emFindFn,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderFindFn->findByWhere($this->createStubEntity('Contact'), $lowerForeignOr));
        $this->assertCount(1, $capturedFindFn);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedFindFn[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedFindFn[0]));

        // 3. notStorable attribute with metadata `select => 'account.name'` must preserve implicit LEFT JOIN account.
        $selectAttrOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('accountLabelExpr'), 'Acme'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();

        $capturedSelectAttr = [];
        $repoSelectAttr = $this->createRecordingRepository($capturedSelectAttr, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'c-fn-3')]),
        ]);
        $emSelectAttr = $this->createMock(EntityManager::class);
        $emSelectAttr->method('getDefs')->willReturn($metadata->getDefs());
        $emSelectAttr->method('getRDBRepository')->with('Contact')->willReturn($repoSelectAttr);

        $finderSelectAttr = new Finder(
            $emSelectAttr,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertNotNull($finderSelectAttr->findByWhere($this->createStubEntity('Contact'), $selectAttrOr));
        $this->assertCount(1, $capturedSelectAttr);
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedSelectAttr[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedSelectAttr[0]));

        // 4. PHONE coalescing must reject non-string int values to avoid PG 17 IN (123, '456') type mismatch.
        $mixedPhoneOr = OrGroup::fromRaw([
            ['phoneNumber=' => 123456],
            ['phoneNumber=' => '+15551110001'],
        ]);

        $capturedMixedPhone = [];
        $repoMixedPhone = $this->createCheckRecordingRepository('Contact', $capturedMixedPhone, [
            0 => null,
            1 => null,
        ]);
        $emMixedPhone = $this->createMock(EntityManager::class);
        $emMixedPhone->method('getDefs')->willReturn($metadata->getDefs());
        $emMixedPhone->method('getRDBRepository')->with('Contact')->willReturn($repoMixedPhone);

        $finderMixedPhone = new Finder(
            $emMixedPhone,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertFalse($finderMixedPhone->checkByWhere($this->createStubEntity('Contact'), $mixedPhoneOr));
        $this->assertCount(2, $capturedMixedPhone);

        // 5. select['leftJoins'] attribute (e.g. custom alias accJoin) MUST prevent select(['id']) narrowing.
        $metadataSelectJoin = $this->createOrmMetadata([
            'accountJoinLabel' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'select' => [
                    'select' => 'accJoin.name',
                    'leftJoins' => [['Account', 'accJoin', ['accJoin.id:' => 'accountId']]],
                ],
            ],
        ]);
        [$mysqlSJ, $pgSJ] = $this->createQueryComposers($metadataSelectJoin);

        $capturedSJ = [];
        $repoSJ = $this->createCheckRecordingRepository('Contact', $capturedSJ, [
            0 => $this->createStubEntity('Contact', 'c-sj-1'),
        ]);
        $emSJ = $this->createMock(EntityManager::class);
        $emSJ->method('getDefs')->willReturn($metadataSelectJoin->getDefs());
        $emSJ->method('getRDBRepository')->with('Contact')->willReturn($repoSJ);

        $finderSJ = new Finder(
            $emSJ,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertTrue(
            $finderSJ->checkByWhere(
                $this->createStubEntity('Contact'),
                Cond::equal(Cond::column('accountJoinLabel'), 'Acme')
            )
        );
        $this->assertCount(1, $capturedSJ);
        $this->assertSame([], $capturedSJ[0]->getRaw()['select'] ?? []);
        $this->assertStringContainsString('LEFT JOIN `account` AS `accJoin`', $mysqlSJ->composeSelect($capturedSJ[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "accJoin"', $pgSJ->composeSelect($capturedSJ[0]));

        // 6. Non-parenthesized expression (CASE WHEN / IS NOT NULL) and PG backslash-terminated literal wrapping FOREIGN attr.
        $capturedNoParen = [];
        $repoNoParen = $this->createCheckRecordingRepository('Contact', $capturedNoParen, [
            0 => $this->createStubEntity('Contact', 'c-np-1'),
            1 => $this->createStubEntity('Contact', 'c-np-2'),
        ]);
        $emNoParen = $this->createMock(EntityManager::class);
        $emNoParen->method('getDefs')->willReturn($metadata->getDefs());
        $emNoParen->method('getRDBRepository')->with('Contact')->willReturn($repoNoParen);

        $finderNoParen = new Finder(
            $emNoParen,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertTrue(
            $finderNoParen->checkByWhere(
                $this->createStubEntity('Contact'),
                Cond::equal(Expression::create("CASE WHEN accountName = 'Acme' THEN 1 ELSE 0 END"), 1)
            )
        );
        $this->assertTrue(
            $finderNoParen->checkByWhere(
                $this->createStubEntity('Contact'),
                Cond::equal(Expression::create("CONCAT:('foo\\', accountName, 'bar')"), 'foo\\Acmebar')
            )
        );
        $this->assertCount(2, $capturedNoParen);
        $this->assertSame([], $capturedNoParen[0]->getRaw()['select'] ?? []);
        $this->assertSame([], $capturedNoParen[1]->getRaw()['select'] ?? []);

        // 7. PHONE with identical id=s where['='] and where['IN'] must STILL reject non-string int values.
        $metadataPhoneSubq = $this->createOrmMetadata([
            'customPhone' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'fieldType' => 'phone',
                'where' => [
                    '=' => ['whereClause' => ['id=s' => ['from' => 'PhoneNumber', 'select' => ['id'], 'whereClause' => ['name' => '{value}']]]],
                    'IN' => ['whereClause' => ['id=s' => ['from' => 'PhoneNumber', 'select' => ['id'], 'whereClause' => ['name' => '{value}']]]],
                ],
            ],
        ]);

        $capturedPhoneSubq = [];
        $repoPhoneSubq = $this->createCheckRecordingRepository('Contact', $capturedPhoneSubq, [
            0 => null,
            1 => null,
        ]);
        $emPhoneSubq = $this->createMock(EntityManager::class);
        $emPhoneSubq->method('getDefs')->willReturn($metadataPhoneSubq->getDefs());
        $emPhoneSubq->method('getRDBRepository')->with('Contact')->willReturn($repoPhoneSubq);

        $finderPhoneSubq = new Finder(
            $emPhoneSubq,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertFalse(
            $finderPhoneSubq->checkByWhere(
                $this->createStubEntity('Contact'),
                OrGroup::fromRaw([
                    ['customPhone=' => 123456],
                    ['customPhone=' => '+15551110001'],
                ])
            )
        );
        $this->assertCount(2, $capturedPhoneSubq);

        // 8. Single-arg ORM function syntax (LOWER:accountName, LOWER:accountJoinLabel, trailing ':'),
        //    PG ::text cast, and non-relation select['leftJoins'] dot-alias (accJoin.name) MUST prevent
        //    select(['id']) narrowing, while negative controls (VALUE:accountName, LOWER:firstName) keep ['id'].
        $capturedSyntax = [];
        $repoSyntax = $this->createCheckRecordingRepository('Contact', $capturedSyntax, [
            0 => $this->createStubEntity('Contact', 'c-syn-1'),
            1 => $this->createStubEntity('Contact', 'c-syn-2'),
            2 => $this->createStubEntity('Contact', 'c-syn-3'),
            3 => $this->createStubEntity('Contact', 'c-syn-4'),
            4 => $this->createStubEntity('Contact', 'c-syn-5'),
            5 => $this->createStubEntity('Contact', 'c-syn-6'),
            6 => $this->createStubEntity('Contact', 'c-syn-7'),
        ]);
        $emSyntax = $this->createMock(EntityManager::class);
        $emSyntax->method('getDefs')->willReturn($metadataSelectJoin->getDefs());
        $emSyntax->method('getRDBRepository')->with('Contact')->willReturn($repoSyntax);

        $finderSyntax = new Finder(
            $emSyntax,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $this->assertTrue(
            $finderSyntax->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['LOWER:accountName=' => 'acme'])
            )
        );
        $this->assertTrue(
            $finderSyntax->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['LOWER:accountJoinLabel=' => 'acme'])
            )
        );
        $this->assertTrue(
            $finderSyntax->checkByWhere(
                $this->createStubEntity('Contact'),
                Cond::equal(Expression::create('accountName::text'), 'Acme')
            )
        );
        $this->assertTrue(
            $finderSyntax->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['accJoin.name=' => 'Acme'])
            )
        );
        $this->assertTrue(
            $finderSyntax->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['LOWER:accountName=:' => 'firstName'])
            )
        );
        // Negative controls: VALUE:accountName literal and LOWER:firstName (storable) MUST still narrow to ['id']!
        $this->assertTrue(
            $finderSyntax->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['firstName=' => Expression::create('VALUE:accountName')])
            )
        );
        $this->assertTrue(
            $finderSyntax->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['LOWER:firstName=' => 'jane'])
            )
        );

        $this->assertCount(7, $capturedSyntax);
        for ($idx = 0; $idx < 5; $idx++) {
            $this->assertSame([], $capturedSyntax[$idx]->getRaw()['select'] ?? [], "Case #$idx must keep wildcard select");
        }
        $this->assertStringContainsString('LEFT JOIN `account` AS `accJoin`', $mysqlSJ->composeSelect($capturedSyntax[3]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "accJoin"', $pgSJ->composeSelect($capturedSyntax[3]));
        $this->assertSame([Attribute::ID], $capturedSyntax[5]->getRaw()['select'] ?? [], 'VALUE:accountName must keep select(id)');
        $this->assertSame([Attribute::ID], $capturedSyntax[6]->getRaw()['select'] ?? [], 'LOWER:firstName must keep select(id)');
    }

    public function testImplicitJoinGuardHandlesIsNotValueArrayExpressionLists(): void
    {
        $metadata = $this->createOrmMetadata();

        $captured = [];
        $repo = $this->createCheckRecordingRepository('Contact', $captured, [
            0 => $this->createStubEntity('Contact', 'c-arr-1'),
            1 => $this->createStubEntity('Contact', 'c-arr-2'),
            2 => $this->createStubEntity('Contact', 'c-arr-3'),
            3 => $this->createStubEntity('Contact', 'c-arr-4'),
            4 => $this->createStubEntity('Contact', 'c-arr-5'),
            5 => $this->createStubEntity('Contact', 'c-arr-6'),
            6 => $this->createStubEntity('Contact', 'c-arr-7'),
            7 => $this->createStubEntity('Contact', 'c-arr-8'),
            8 => $this->createStubEntity('Contact', 'c-arr-9'),
        ]);
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($metadata->getDefs());
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $finder = new Finder(
            $em,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        // 0. Outer key: array RHS with dot alias referencing outer implicit BELONGS_TO account.
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['id=:' => ['account.id', 'assignedUserId']])
            )
        );

        // 1. Outer key: array RHS with non-dot FOREIGN attribute accountName.
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['firstName=:' => ['lastName', 'accountName']])
            )
        );

        // 2. Outer key: array RHS with Expression object referencing account.id.
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['id=:' => [Expression::column('account.id')]])
            )
        );

        // 3. Outer key: array RHS with unexpected non-string/non-Expression item -> fail closed.
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['id=:' => [123]])
            )
        );

        // 4. Subquery key: array RHS referencing outer implicit account.id.
        $subArrDot = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->where(['accountId=:' => ['account.id', 'contactId']])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subArrDot))
        );

        // 5. Subquery key: array RHS with Expression item referencing account.id.
        $subArrExpr = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->where(['accountId=:' => [Expression::column('account.id')]])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subArrExpr))
        );

        // 6. Subquery key: array RHS with unexpected non-string/non-Expression item -> fail closed.
        $subArrInvalid = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->where(['accountId=:' => [456]])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subArrInvalid))
        );

        // 7. Negative control: outer key: array RHS with storable columns MUST keep select(['id']).
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['firstName=:' => ['lastName', 'code']])
            )
        );

        // 8. Negative control: subquery key: array RHS with inner storable columns MUST keep select(['id']).
        $subArrSafe = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->where(['accountId=:' => ['contactId', 'id']])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subArrSafe))
        );

        $this->assertCount(9, $captured);
        for ($i = 0; $i <= 6; $i++) {
            $this->assertSame([], $captured[$i]->getRaw()['select'] ?? [], "Array RHS case #$i must keep wildcard select");
        }
        $this->assertSame([Attribute::ID], $captured[7]->getRaw()['select'] ?? [], 'Safe outer array RHS must keep select(id)');
        $this->assertSame([Attribute::ID], $captured[8]->getRaw()['select'] ?? [], 'Safe subquery array RHS must keep select(id)');

        // findByWhere() OR-branch with key: array RHS must skip splitting!
        $capturedFind = [];
        $repoFind = $this->createRecordingRepository($capturedFind, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'c-arr-find')]),
        ]);
        $emFind = $this->createMock(EntityManager::class);
        $emFind->method('getDefs')->willReturn($metadata->getDefs());
        $emFind->method('getRDBRepository')->with('Contact')->willReturn($repoFind);

        $finderFind = new Finder(
            $emFind,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $orWhere = OrGroup::fromRaw([
            ['id=:' => ['account.id', 'assignedUserId']],
            ['emailAddress=' => 'jane@example.com'],
        ]);
        $this->assertNotNull($finderFind->findByWhere($this->createStubEntity('Contact'), $orWhere));
        $this->assertCount(1, $capturedFind);
    }

    public function testImplicitJoinGuardUnwrapsNestedWhereItemsAndFailsClosedOnNonArrayClauses(): void
    {
        $metadata = $this->createOrmMetadata();

        $captured = [];
        $repo = $this->createCheckRecordingRepository('Contact', $captured, [
            0 => $this->createStubEntity('Contact', 'c-wi-0'),
            1 => $this->createStubEntity('Contact', 'c-wi-1'),
            2 => $this->createStubEntity('Contact', 'c-wi-2'),
            3 => $this->createStubEntity('Contact', 'c-wi-3'),
            4 => $this->createStubEntity('Contact', 'c-wi-4'),
            5 => $this->createStubEntity('Contact', 'c-wi-5'),
            6 => $this->createStubEntity('Contact', 'c-wi-6'),
            7 => $this->createStubEntity('Contact', 'c-wi-7'),
            8 => $this->createStubEntity('Contact', 'c-wi-8'),
            9 => $this->createStubEntity('Contact', 'c-wi-9'),
            10 => $this->createStubEntity('Contact', 'c-wi-10'),
            11 => $this->createStubEntity('Contact', 'c-wi-11'),
        ]);
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($metadata->getDefs());
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $finder = new Finder(
            $em,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        // 0. Nested WhereItem inside integer-keyed AND list.
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['AND' => [WhereClause::fromRaw(['accountName' => 'Acme'])]])
            )
        );

        // 1. WhereItem directly under NOT.
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['NOT' => WhereClause::fromRaw(['account.id' => '1'])])
            )
        );

        // 2. Subquery whereClause is a WhereItem object.
        $subWhereItem = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => ['id'],
            'whereClause' => WhereClause::fromRaw(['accountId:' => 'account.id']),
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subWhereItem))
        );

        // 3. Subquery havingClause is a WhereItem object.
        $subHavingItem = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => ['id'],
            'havingClause' => WhereClause::fromRaw(['account.id' => '1']),
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subHavingItem))
        );

        // 4. Subquery joinConditions entry is a WhereItem object.
        $subJoinCondItem = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => ['id'],
            'leftJoins' => [['User', 'u']],
            'joinConditions' => ['u' => WhereClause::fromRaw(['u.id:' => 'account.assignedUserId'])],
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subJoinCondItem))
        );

        // 5. Subquery inline leftJoin ON condition ($joinItem[2]) is a WhereItem object.
        $subInlineJoinItem = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => ['id'],
            'leftJoins' => [['User', 'u', WhereClause::fromRaw(['u.id:' => 'account.assignedUserId'])]],
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subInlineJoinItem))
        );

        // 6. Nested WhereItem under NOT inside subquery whereClause.
        $subNestedNot = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => ['id'],
            'whereClause' => ['NOT' => WhereClause::fromRaw(['accountId:' => 'account.id'])],
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subNestedNot))
        );

        // 7. Nested WhereItem inside integer-keyed AND list in subquery whereClause.
        $subNestedAnd = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => ['id'],
            'whereClause' => ['AND' => [WhereClause::fromRaw(['accountId:' => 'account.id'])]],
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subNestedAnd))
        );

        // 8. Unexpected non-array value under NOT -> fail closed.
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['NOT' => 123])
            )
        );

        // 9. Unexpected non-array subquery whereClause -> fail closed.
        $subInvalidWhere = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => ['id'],
            'whereClause' => 123,
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subInvalidWhere))
        );

        // 10. Negative control: nested WhereItem referencing only storable column -> MUST keep select(['id']).
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['AND' => [WhereClause::fromRaw(['firstName' => 'Jane'])]])
            )
        );

        // 11. Negative control: subquery WhereItem referencing only inner storable column -> MUST keep select(['id']).
        $subSafeItem = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => ['id'],
            'whereClause' => WhereClause::fromRaw(['name' => 'Deal']),
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subSafeItem))
        );

        $this->assertCount(12, $captured);
        for ($i = 0; $i <= 9; $i++) {
            $this->assertSame([], $captured[$i]->getRaw()['select'] ?? [], "WhereItem case #$i must keep wildcard select");
        }
        $this->assertSame([Attribute::ID], $captured[10]->getRaw()['select'] ?? [], 'Safe nested WhereItem must keep select(id)');
        $this->assertSame([Attribute::ID], $captured[11]->getRaw()['select'] ?? [], 'Safe subquery WhereItem must keep select(id)');

        // findByWhere() OR-branch with subquery WhereItem must skip splitting!
        $capturedFind = [];
        $repoFind = $this->createRecordingRepository($capturedFind, [
            0 => new EntityCollection([$this->createStubEntity('Contact', 'c-wi-find')]),
        ]);
        $emFind = $this->createMock(EntityManager::class);
        $emFind->method('getDefs')->willReturn($metadata->getDefs());
        $emFind->method('getRDBRepository')->with('Contact')->willReturn($repoFind);

        $finderFind = new Finder(
            $emFind,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $orWhere = OrGroup::createBuilder()
            ->add(Cond::exists($subWhereItem))
            ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
            ->build();
        $this->assertNotNull($finderFind->findByWhere($this->createStubEntity('Contact'), $orWhere));
        $this->assertCount(1, $capturedFind);
    }

    public function testImplicitJoinGuardHandlesSubquerySelectExistsForeignAndCustomWhereAttributes(): void
    {
        $rawMeta = $this->createOrmMetadataRaw();
        $rawMeta['Opportunity'] = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'deleted' => ['type' => Entity::BOOL, 'default' => false],
                'name' => ['type' => Entity::VARCHAR],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'contactId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'account',
                    'foreign' => 'name',
                ],
                'contactName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'contact',
                    'foreign' => 'firstName',
                ],
                'customAccountFilter' => [
                    'type' => Entity::VARCHAR,
                    'notStorable' => true,
                    'where' => [
                        '=' => [
                            'whereClause' => [
                                'account.name=' => '{value}',
                            ],
                        ],
                    ],
                ],
                'safeCustomFilter' => [
                    'type' => Entity::VARCHAR,
                    'notStorable' => true,
                    'where' => [
                        '=' => [
                            'whereClause' => [
                                'name=' => '{value}',
                            ],
                        ],
                    ],
                ],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                    'key' => 'accountId',
                    'foreignKey' => 'id',
                ],
                'contact' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Contact',
                    'key' => 'contactId',
                    'foreignKey' => 'id',
                ],
            ],
        ];

        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($rawMeta);
        $metadata = new Metadata($provider);
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        $innerCorrelated = OrmSelectBuilder::create()
            ->from('Account', 'a2')
            ->select('id')
            ->where(['a2.parentId:' => 'account.id'])
            ->build();

        $innerNonCorrelated = OrmSelectBuilder::create()
            ->from('Team')
            ->select('id')
            ->where(['name' => 'Alpha'])
            ->build();

        $captured = [];
        $repo = $this->createCheckRecordingRepository('Contact', $captured, [
            0 => $this->createStubEntity('Contact', 'c-sq-0'),
            1 => $this->createStubEntity('Contact', 'c-sq-1'),
            2 => $this->createStubEntity('Contact', 'c-sq-2'),
            3 => $this->createStubEntity('Contact', 'c-sq-3'),
            4 => $this->createStubEntity('Contact', 'c-sq-4'),
            5 => $this->createStubEntity('Contact', 'c-sq-5'),
            6 => $this->createStubEntity('Contact', 'c-sq-6'),
            7 => $this->createStubEntity('Contact', 'c-sq-7'),
            8 => $this->createStubEntity('Contact', 'c-sq-8'),
            9 => $this->createStubEntity('Contact', 'c-sq-9'),
            10 => $this->createStubEntity('Contact', 'c-sq-10'),
        ]);
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($metadata->getDefs());
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $finder = new Finder(
            $em,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        // 0. Subquery select contains Exists via OrmSelectBuilder::select(Exists, alias).
        $subSelectExists = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select(Exists::create($innerCorrelated), 'hasParent')
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subSelectExists))
        );

        // 1. Subquery raw select contains Selection::fromExists(...).
        $subSelectionExists = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => [Selection::fromExists($innerCorrelated, 'hasParent')],
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subSelectionExists))
        );

        // 2. Subquery raw select contains Selection wrapping Expression referencing outer account.name.
        $subSelectionExpr = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => [Selection::create(Expression::column('account.name'), 'acctName')],
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subSelectionExpr))
        );

        // 3. Subquery whereClause references non-dot FOREIGN attribute Opportunity.accountName (unjoined in subquery!).
        $subForeignWhere = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->where(['accountName' => 'Acme'])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subForeignWhere))
        );

        // 4. Subquery whereClause references custom 'where' attribute Opportunity.customAccountFilter.
        $subCustomWhere = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->where(['customAccountFilter' => 'Acme'])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subCustomWhere))
        );

        // 5. Nested raw '=s' subquery omitting 'from' propagates parent $subEntityType ('Opportunity').
        $subNestedInheritedFrom = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => ['id'],
            'whereClause' => [
                'id=s' => [
                    'select' => ['id'],
                    'whereClause' => ['accountName' => 'Acme'],
                ],
            ],
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subNestedInheritedFrom))
        );

        // 6. Nested raw '=s' subquery with legacy 'entityType' + 'selectParams' propagates 'Opportunity'.
        $subNestedLegacyEntityType = Select::fromRaw([
            'from' => 'Team',
            'select' => ['id'],
            'whereClause' => [
                'id=s' => [
                    'entityType' => 'Opportunity',
                    'selectParams' => [
                        'select' => ['id'],
                        'whereClause' => ['accountName' => 'Acme'],
                    ],
                ],
            ],
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subNestedLegacyEntityType))
        );

        // 7. Negative control: subquery select with non-correlated Exists MUST keep select(['id']).
        $subSelectNonCorrelated = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select(Exists::create($innerNonCorrelated), 'hasTeam')
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subSelectNonCorrelated))
        );

        // 8. Negative control: Opportunity subquery explicitly left-joining 'account' shadows outer account -> keep select(['id']).
        $subShadowedAccount = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->leftJoin('account')
            ->where(['accountName' => 'Acme'])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subShadowedAccount))
        );

        // 9. Negative control: Opportunity subquery with safe custom 'where' (only references Opportunity.name) -> keep select(['id']).
        $subSafeCustom = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->where(['safeCustomFilter' => 'Big Deal'])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subSafeCustom))
        );

        // 10. Negative control: Opportunity subquery with FOREIGN contactName on Contact (contact is base table, already known) -> keep select(['id']).
        $subKnownContactForeign = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->where(['contactName' => 'Jane'])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subKnownContactForeign))
        );

        $this->assertCount(11, $captured);
        for ($i = 0; $i <= 6; $i++) {
            $this->assertSame([], $captured[$i]->getRaw()['select'] ?? [], "Subquery case #$i must keep wildcard select");
        }
        // Verify real MySQL and PG SQL emit outer LEFT JOIN account for both select-Exists (#0) and FOREIGN where (#3).
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($captured[0]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($captured[0]));
        $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($captured[3]));
        $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($captured[3]));

        for ($i = 7; $i <= 10; $i++) {
            $this->assertSame([Attribute::ID], $captured[$i]->getRaw()['select'] ?? [], "Negative control #$i must keep select(id)");
        }

        // findByWhere() OR-branch with subquery FOREIGN accountName AND select-Exists must BOTH skip splitting!
        foreach ([$subSelectExists, $subForeignWhere] as $idx => $subQuery) {
            $capturedFind = [];
            $repoFind = $this->createRecordingRepository($capturedFind, [
                0 => new EntityCollection([$this->createStubEntity('Contact', "c-sq-find-$idx")]),
            ]);
            $emFind = $this->createMock(EntityManager::class);
            $emFind->method('getDefs')->willReturn($metadata->getDefs());
            $emFind->method('getRDBRepository')->with('Contact')->willReturn($repoFind);

            $finderFind = new Finder(
                $emFind,
                $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
                $this->createMock(WhereBuilderFactory::class),
            );

            $orWhere = OrGroup::createBuilder()
                ->add(Cond::exists($subQuery))
                ->add(Cond::equal(Cond::column('emailAddress'), 'jane@example.com'))
                ->build();

            $this->assertNotNull($finderFind->findByWhere($this->createStubEntity('Contact'), $orWhere));
            $this->assertCount(1, $capturedFind);
            $this->assertStringContainsString('LEFT JOIN `account` AS `account`', $mysqlComposer->composeSelect($capturedFind[0]));
            $this->assertStringContainsString('LEFT JOIN "account" AS "account"', $pgComposer->composeSelect($capturedFind[0]));
        }
    }

    public function testImplicitJoinGuardHandlesRedTeamR1Bypasses(): void
    {
        $rawMeta = $this->createOrmMetadataRaw();

        // Outer Contact custom attributes for R1 findings #1 (outer '{value}' delegation) & #3 (outer select['sql']).
        $rawMeta['Contact']['attributes']['customA'] = [
            'type' => Entity::VARCHAR,
            'notStorable' => true,
            'where' => [
                'IN' => [
                    'whereClause' => [
                        'customB=' => '{value}',
                    ],
                ],
            ],
        ];
        $rawMeta['Contact']['attributes']['customB'] = [
            'type' => Entity::VARCHAR,
            'notStorable' => true,
            'where' => [
                '=' => [
                    'whereClause' => [
                        'firstName=' => '{value}',
                    ],
                ],
                'IN' => [
                    'whereClause' => [
                        'account.name=' => '{value}',
                    ],
                ],
            ],
        ];
        $rawMeta['Contact']['attributes']['legacyAccountName'] = [
            'type' => Entity::VARCHAR,
            'notStorable' => true,
            'select' => [
                'sql' => 'account.name',
            ],
        ];

        $rawMeta['Opportunity'] = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'deleted' => ['type' => Entity::BOOL, 'default' => false],
                'name' => ['type' => Entity::VARCHAR],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                // R1 Finding #1 (subquery): FOREIGN attribute with partial custom where ('= NULL' only).
                'accountNamePartialWhere' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'account',
                    'foreign' => 'name',
                    'where' => [
                        '= NULL' => [
                            'whereClause' => [
                                'accountId' => null,
                            ],
                        ],
                    ],
                ],
                'filterByAccountPartial' => [
                    'type' => Entity::VARCHAR,
                    'notStorable' => true,
                    'where' => [
                        '=' => [
                            'whereClause' => [
                                'accountNamePartialWhere=' => '{value}',
                            ],
                        ],
                    ],
                ],
                // R1 Finding #2 (subquery groupBy): select-backed attr declaring select['leftJoins'] (discarded in GROUP BY).
                'acctLabel' => [
                    'type' => Entity::VARCHAR,
                    'notStorable' => true,
                    'select' => [
                        'select' => 'account.name',
                        'leftJoins' => [['Account', 'account']],
                    ],
                ],
                // R1 Finding #4 (subquery orderBy): FOREIGN attribute referenced via LIST:<attr>:<vals>.
                'accountName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'account',
                    'foreign' => 'name',
                ],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                    'key' => 'accountId',
                    'foreignKey' => 'id',
                ],
            ],
        ];

        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($rawMeta);
        $metadata = new Metadata($provider);
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        $captured = [];
        $repo = $this->createCheckRecordingRepository('Contact', $captured, [
            0 => $this->createStubEntity('Contact', 'c-r1-0'),
            1 => $this->createStubEntity('Contact', 'c-r1-1'),
            2 => $this->createStubEntity('Contact', 'c-r1-2'),
            3 => $this->createStubEntity('Contact', 'c-r1-3'),
            4 => $this->createStubEntity('Contact', 'c-r1-4'),
            5 => $this->createStubEntity('Contact', 'c-r1-5'),
        ]);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($metadata->getDefs());
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $finder = new Finder(
            $em,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        // 0. R1 #1 (subquery): filterByAccountPartial -> accountNamePartialWhere= '{value}' must still inspect FOREIGN fallback.
        $subPartialCustomWhere = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->where(['filterByAccountPartial' => 'Acme'])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subPartialCustomWhere))
        );

        // 1. R1 #1 (outer): customA IN -> customB= '{value}' must inspect all customB branches including 'IN' (account.name=).
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['customA=' => ['Acme', 'Beta']])
            )
        );

        // 2. R1 #2: subquery groupBy referencing select-backed attr with select['leftJoins'] (join NOT emitted for GROUP BY).
        $subGroupBySelectAttr = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->groupBy('acctLabel')
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subGroupBySelectAttr))
        );

        // 3. R1 #3: outer attribute using select['sql'] => 'account.name' inside function expression.
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['LOWER:(legacyAccountName)=' => 'acme'])
            )
        );

        // 4. R1 #4: subquery orderBy LIST:accountName:Acme,Beta referencing FOREIGN attribute.
        $subListOrderBy = Select::fromRaw([
            'from' => 'Opportunity',
            'select' => ['id'],
            'orderBy' => [['LIST:accountName:Acme,Beta', 'ASC']],
        ]);
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subListOrderBy))
        );

        // 5. Negative control: subquery SELECT (not groupBy) with select-backed acctLabel DOES emit its own leftJoin -> keep select(['id']).
        $subSelectAttrOwnJoin = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('acctLabel')
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subSelectAttrOwnJoin))
        );

        $this->assertCount(6, $captured);

        for ($i = 0; $i <= 4; $i++) {
            $this->assertSame([], $captured[$i]->getRaw()['select'] ?? [], "R1 bypass case #$i must keep wildcard select");
            $this->assertStringContainsString(
                'LEFT JOIN `account` AS `account`',
                $mysqlComposer->composeSelect($captured[$i]),
                "R1 bypass case #$i must emit MySQL outer LEFT JOIN account"
            );
            $this->assertStringContainsString(
                'LEFT JOIN "account" AS "account"',
                $pgComposer->composeSelect($captured[$i]),
                "R1 bypass case #$i must emit PostgreSQL outer LEFT JOIN account"
            );
        }

        $this->assertSame([Attribute::ID], $captured[5]->getRaw()['select'] ?? [], 'Negative control #5 must keep select(id)');
        $neg5Mysql = $mysqlComposer->composeSelect($captured[5]);
        $neg5Pg = $pgComposer->composeSelect($captured[5]);
        $this->assertSame(1, substr_count($neg5Mysql, 'LEFT JOIN `account` AS `account`'), 'Negative control #5 must only join account inside subquery (MySQL)');
        $this->assertSame(1, substr_count($neg5Pg, 'LEFT JOIN "account" AS "account"'), 'Negative control #5 must only join account inside subquery (PostgreSQL)');
    }

    public function testImplicitJoinGuardHandlesJoinOnConditionDiscardedDynamicJoinsAndSubqueryTemplateDelegation(): void
    {
        $rawMeta = $this->createOrmMetadataRaw();

        // Repro C (outer): outerLeftJoinTrigger leftJoin ON references innerCustomWhere whose leftJoins are discarded by getJoinsPart().
        $rawMeta['Contact']['attributes']['outerLeftJoinTrigger'] = [
            'type' => Entity::VARCHAR,
            'notStorable' => true,
            'where' => [
                '=' => [
                    'leftJoins' => [
                        ['Account', 'a2', ['innerCustomWhere=' => 'Acme']],
                    ],
                    'whereClause' => ['a2.name=' => '{value}'],
                ],
            ],
        ];
        $rawMeta['Contact']['attributes']['innerCustomWhere'] = [
            'type' => Entity::VARCHAR,
            'notStorable' => true,
            'where' => [
                '=' => [
                    'leftJoins' => [['Account', 'account']],
                    'whereClause' => ['account.name=' => '{value}'],
                ],
            ],
        ];

        $rawMeta['Opportunity'] = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'deleted' => ['type' => Entity::BOOL, 'default' => false],
                'name' => ['type' => Entity::VARCHAR],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'acctLabel' => [
                    'type' => Entity::VARCHAR,
                    'notStorable' => true,
                    'select' => [
                        'select' => 'account.name',
                        'leftJoins' => [['Account', 'account']],
                    ],
                ],
                // Repro A: subquery whereDef['leftJoins'] ON condition references acctLabel (select['leftJoins'] discarded).
                'joinWithAcctLabel' => [
                    'type' => Entity::VARCHAR,
                    'notStorable' => true,
                    'where' => [
                        '=' => [
                            'leftJoins' => [
                                ['Account', 'a2', ['acctLabel=' => 'Acme']],
                            ],
                            'whereClause' => ['a2.name=' => '{value}'],
                        ],
                    ],
                ],
                // Repro B: subquery select['leftJoins'] ON condition references acctLabel (select['leftJoins'] discarded).
                'selectWithJoinCond' => [
                    'type' => Entity::VARCHAR,
                    'notStorable' => true,
                    'select' => [
                        'select' => 'a2.name',
                        'leftJoins' => [
                            ['Account', 'a2', ['acctLabel=' => 'Acme']],
                        ],
                    ],
                ],
                // Subquery '{value}' custom-where delegation (subCustomA -> subCustomB 'IN' referencing account.name=).
                'subCustomA' => [
                    'type' => Entity::VARCHAR,
                    'notStorable' => true,
                    'where' => [
                        'IN' => [
                            'whereClause' => [
                                'subCustomB=' => '{value}',
                            ],
                        ],
                    ],
                ],
                'subCustomB' => [
                    'type' => Entity::VARCHAR,
                    'notStorable' => true,
                    'where' => [
                        '=' => [
                            'whereClause' => [
                                'name=' => '{value}',
                            ],
                        ],
                        'IN' => [
                            'whereClause' => [
                                'account.name=' => '{value}',
                            ],
                        ],
                    ],
                ],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                    'key' => 'accountId',
                    'foreignKey' => 'id',
                ],
            ],
        ];

        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($rawMeta);
        $metadata = new Metadata($provider);
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers($metadata);

        $captured = [];
        $repo = $this->createCheckRecordingRepository('Contact', $captured, [
            0 => $this->createStubEntity('Contact', 'c-r2-0'),
            1 => $this->createStubEntity('Contact', 'c-r2-1'),
            2 => $this->createStubEntity('Contact', 'c-r2-2'),
            3 => $this->createStubEntity('Contact', 'c-r2-3'),
            4 => $this->createStubEntity('Contact', 'c-r2-4'),
        ]);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($metadata->getDefs());
        $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

        $finder = new Finder(
            $em,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        // 0. Repro A: subquery whereDef['leftJoins'] ON condition references acctLabel.
        $subReproA = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->where(['joinWithAcctLabel' => 'Acme'])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subReproA))
        );

        // 1. Repro B: subquery select['leftJoins'] ON condition references acctLabel.
        $subReproB = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('selectWithJoinCond')
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subReproB))
        );

        // 2. Repro C: outer whereDef['leftJoins'] ON condition references nested custom where with leftJoins.
        $this->assertTrue(
            $finder->checkByWhere(
                $this->createStubEntity('Contact'),
                WhereClause::fromRaw(['outerLeftJoinTrigger=' => 'Acme'])
            )
        );

        // 3. Top-level subquery leftJoin ON condition referencing acctLabel.
        $subTopJoinOn = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->leftJoin('Account', 'a2', ['acctLabel=' => 'Acme'])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subTopJoinOn))
        );

        // 4. Subquery '{value}' delegation (subCustomA -> subCustomB 'IN' referencing account.name=).
        $subTemplateDelegation = OrmSelectBuilder::create()
            ->from('Opportunity')
            ->select('id')
            ->where(['subCustomA=' => ['Acme', 'Beta']])
            ->build();
        $this->assertTrue(
            $finder->checkByWhere($this->createStubEntity('Contact'), Cond::exists($subTemplateDelegation))
        );

        $this->assertCount(5, $captured);

        for ($i = 0; $i <= 4; $i++) {
            $this->assertSame([], $captured[$i]->getRaw()['select'] ?? [], "R2 case #$i must keep wildcard select");
            $this->assertStringContainsString(
                'LEFT JOIN `account` AS `account`',
                $mysqlComposer->composeSelect($captured[$i]),
                "R2 case #$i must emit MySQL outer LEFT JOIN account"
            );
            $this->assertStringContainsString(
                'LEFT JOIN "account" AS "account"',
                $pgComposer->composeSelect($captured[$i]),
                "R2 case #$i must emit PostgreSQL outer LEFT JOIN account"
            );
        }
    }

    public function testNestedCustomWherePlaceholderValueKeepsDistinctWhenAnyOperatorMultipliesRows(): void
    {
        $rawMeta = $this->createOrmMetadataRaw([
            'outerAlias' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    'IN' => [
                        'whereClause' => [
                            'innerAlias=' => '{value}',
                        ],
                    ],
                ],
            ],
            'innerAlias' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'whereClause' => [
                            'firstName=' => '{value}',
                        ],
                    ],
                    'IN' => [
                        'leftJoins' => [['teams', 'teams']],
                        'whereClause' => [
                            'teams.name=' => '{value}',
                        ],
                    ],
                ],
            ],
            'outerEmptyInner' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'whereClause' => [
                            'emptyCustomInner=' => '{value}',
                        ],
                    ],
                ],
            ],
            'emptyCustomInner' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [],
            ],
            'outerMalformedInner' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'whereClause' => [
                            'malformedCustomInner=' => '{value}',
                        ],
                    ],
                ],
            ],
            'malformedCustomInner' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => 'not-an-array',
            ],
            'outerMultiplyingWhereItem' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    'IN' => [
                        'whereClause' => [
                            'innerMultiplyingWhereItem=' => '{value}',
                        ],
                    ],
                ],
            ],
            'innerMultiplyingWhereItem' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'whereClause' => WhereClause::fromRaw(['firstName=' => '{value}']),
                    ],
                    'IN' => [
                        'whereClause' => WhereClause::fromRaw(['teams.name=' => '{value}']),
                    ],
                ],
            ],
            'outerSafeWhereItem' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    'IN' => [
                        'whereClause' => [
                            'innerSafeWhereItem=' => '{value}',
                        ],
                    ],
                ],
            ],
            'innerSafeWhereItem' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'whereClause' => WhereClause::fromRaw(['firstName=' => '{value}']),
                    ],
                    'IN' => [
                        'whereClause' => WhereClause::fromRaw(['lastName=' => '{value}']),
                    ],
                ],
            ],
            // R2 Repros A/B/C: notStorable inner attribute with custom where ONLY for '=' (missing operators fall back to notStorable -> fail closed with DISTINCT).
            'innerOnlyEq' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'whereClause' => ['firstName=' => '{value}'],
                    ],
                ],
            ],
            'outerOpMismatch' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'whereClause' => ['innerOnlyEq!=' => '{value}'],
                    ],
                ],
            ],
            'outerInMissing' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    'IN' => [
                        'whereClause' => ['innerOnlyEq=' => '{value}'],
                    ],
                ],
            ],
            // Precision check: scalar '=' delegating to inner attribute whose '=' is safe (only 'IN' joins).
            'outerScalarSafe' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'whereClause' => ['innerSafeEqMultiplyingIn=' => '{value}'],
                    ],
                ],
            ],
            'innerSafeEqMultiplyingIn' => [
                'type' => Entity::VARCHAR,
                'notStorable' => true,
                'where' => [
                    '=' => [
                        'whereClause' => ['firstName=' => '{value}'],
                    ],
                    'IN' => [
                        'leftJoins' => [['teams', 'teams']],
                        'whereClause' => ['teams.name=' => '{value}'],
                    ],
                ],
            ],
        ]);

        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($rawMeta);
        $metadata = new Metadata($provider);

        $cases = [
            ['outerAlias=' => ['Sales', 'Support'], 'expectedDistinct' => true, 'label' => 'nested {value} with multiplying IN leftJoins'],
            ['outerEmptyInner=' => 'x', 'expectedDistinct' => true, 'label' => 'nested {value} with empty customWhere'],
            ['outerMalformedInner=' => 'x', 'expectedDistinct' => true, 'label' => 'nested {value} with non-array customWhere'],
            ['outerMultiplyingWhereItem=' => ['Sales', 'Support'], 'expectedDistinct' => true, 'label' => 'nested {value} with multiplying WhereItem'],
            ['outerSafeWhereItem=' => ['Alice', 'Bob'], 'expectedDistinct' => false, 'label' => 'nested {value} with all-safe WhereItem'],
            ['outerOpMismatch=' => 'Sales', 'expectedDistinct' => true, 'label' => 'Repro A: outer = delegates to inner != absent from custom where'],
            ['outerInMissing=' => ['Sales', 'Support'], 'expectedDistinct' => true, 'label' => 'Repro B: outer IN delegates to inner = missing IN custom where'],
            ['innerOnlyEq!=' => '{value}', 'expectedDistinct' => true, 'label' => 'Repro C: direct literal {value} on missing != operator fails closed'],
            ['outerScalarSafe=' => 'Alice', 'expectedDistinct' => false, 'label' => 'Precision: scalar = delegates to inner = (safe) without false-positive DISTINCT from IN'],
        ];

        foreach ($cases as $case) {
            $captured = [];
            $repo = $this->createRecordingRepository($captured, [
                0 => new EntityCollection([]),
                1 => new EntityCollection([]),
            ]);

            $em = $this->createMock(EntityManager::class);
            $em->method('getDefs')->willReturn($metadata->getDefs());
            $em->method('getRDBRepository')->with('Contact')->willReturn($repo);

            $finder = new Finder(
                $em,
                $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
                $this->createMock(WhereBuilderFactory::class),
            );

            $attrKey = array_key_first($case);
            $this->assertIsString($attrKey);

            $where = OrGroup::createBuilder()
                ->add(WhereClause::fromRaw([$attrKey => $case[$attrKey]]))
                ->add(Cond::equal(Cond::column('code'), 'C-1'))
                ->build();

            $finder->findByWhere($this->createStubEntity('Contact'), $where);

            $this->assertCount(2, $captured, $case['label']);

            // Find the branch query containing $attrKey (order depends on indexability).
            $targetQuery = null;

            foreach ($captured as $query) {
                $rawWhere = $query->getWhere()?->getRaw() ?? [];
                $encodedWhere = json_encode($rawWhere, JSON_THROW_ON_ERROR);

                if (str_contains($encodedWhere, '"' . $attrKey . '"')) {
                    $targetQuery = $query;

                    break;
                }
            }

            $this->assertNotNull($targetQuery, 'Expected branch query for ' . $case['label']);
            $this->assertSame($case['expectedDistinct'], $targetQuery->isDistinct(), $case['label']);
        }
    }

    public function testIsNonEmptyWhereArrayRecognizesRawStringAndWhereItemPredicates(): void
    {
        $metadata = $this->createOrmMetadata();

        // 1. Behavioral test: OR with indexed firstName + AND containing raw SQL string predicate must split into 2 queries.
        $capturedRawSql = [];
        $repoRawSql = $this->createRecordingRepository($capturedRawSql, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
        ]);

        $emRawSql = $this->createMock(EntityManager::class);
        $emRawSql->method('getDefs')->willReturn($metadata->getDefs());
        $emRawSql->method('getRDBRepository')->with('Contact')->willReturn($repoRawSql);

        $finderRawSql = new Finder(
            $emRawSql,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $whereWithRawSql = WhereClause::fromRaw([
            'OR' => [
                'firstName=' => 'Alice',
                'AND' => ["contact.last_name = 'Smith'"],
            ],
        ]);

        $finderRawSql->findByWhere($this->createStubEntity('Contact'), $whereWithRawSql);
        $this->assertCount(2, $capturedRawSql, 'Raw SQL string predicate under AND must not be misclassified as empty');

        // 2. Behavioral test: OR with indexed firstName + AND containing WhereItem value must split into 2 queries.
        $capturedWhereItem = [];
        $repoWhereItem = $this->createRecordingRepository($capturedWhereItem, [
            0 => new EntityCollection([]),
            1 => new EntityCollection([]),
        ]);

        $emWhereItem = $this->createMock(EntityManager::class);
        $emWhereItem->method('getDefs')->willReturn($metadata->getDefs());
        $emWhereItem->method('getRDBRepository')->with('Contact')->willReturn($repoWhereItem);

        $finderWhereItem = new Finder(
            $emWhereItem,
            $this->createSelectBuilderFactory('Contact', OrmSelectBuilder::create()->from('Contact')),
            $this->createMock(WhereBuilderFactory::class),
        );

        $whereWithWhereItem = WhereClause::fromRaw([
            'OR' => [
                'firstName=' => 'Alice',
                'AND' => [Cond::equal(Cond::column('lastName'), 'Smith')],
            ],
        ]);

        $finderWhereItem->findByWhere($this->createStubEntity('Contact'), $whereWithWhereItem);
        $this->assertCount(2, $capturedWhereItem, 'WhereItem predicate under AND must not be misclassified as empty');

        // 3. Direct edge-case matrix for isNonEmptyWhereArray().
        $method = new ReflectionMethod(Finder::class, 'isNonEmptyWhereArray');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($finderRawSql, ["contact.first_name = 'Alice'"]));
        $this->assertTrue($method->invoke($finderRawSql, ['AND' => ["contact.first_name = 'Alice'"]]));
        $this->assertTrue($method->invoke($finderRawSql, [WhereClause::fromRaw(['firstName=' => 'Alice'])]));
        $this->assertTrue($method->invoke($finderRawSql, ['AND' => WhereClause::fromRaw(['firstName=' => 'Alice'])]));
        $this->assertTrue($method->invoke($finderRawSql, ['  OR ' => WhereClause::fromRaw(['firstName=' => 'Alice'])]));
        $this->assertTrue($method->invoke($finderRawSql, [Expression::create('1=1')]));
        $this->assertTrue($method->invoke($finderRawSql, ['NOT' => Expression::create('1=1')]));

        $this->assertFalse($method->invoke($finderRawSql, []));
        $this->assertFalse($method->invoke($finderRawSql, ['   ']));
        $this->assertFalse($method->invoke($finderRawSql, [null]));
        $this->assertFalse($method->invoke($finderRawSql, ['AND' => null]));
        $this->assertFalse($method->invoke($finderRawSql, ['  AND ' => []]));
        $this->assertFalse($method->invoke($finderRawSql, ['  OR ' => [WhereClause::fromRaw([])]]));
        $this->assertFalse($method->invoke($finderRawSql, ['NOT' => WhereClause::fromRaw([])]));
        $this->assertFalse($method->invoke($finderRawSql, ['AND' => '   ']));
        $this->assertFalse($method->invoke($finderRawSql, ['OR' => '']));
        $this->assertFalse($method->invoke($finderRawSql, ['NOT' => '   ']));
    }
}
