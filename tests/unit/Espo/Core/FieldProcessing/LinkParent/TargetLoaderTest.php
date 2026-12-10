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
use Espo\Core\FieldProcessing\LinkParent\TargetLoader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\EntityManager;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager as OrmEntityManager;
use Espo\ORM\EventDispatcher;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Value\ValueAccessorFactory;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TargetLoaderTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $rawDefsMap = [];
    private OrmMetadata $ormMetadata;
    private Defs $ormDefs;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    private TargetLoader $loader;

    protected function setUp(): void
    {
        $this->rawDefsMap = [
            'ActionHistoryRecord' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'targetType' => ['type' => AttributeType::VARCHAR],
                    'targetId' => ['type' => AttributeType::FOREIGN_ID],
                    'targetName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
            ],
            'Account' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'Contact' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'NoName' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'PhpComputedName' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'name' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'SqlComputedName' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'name' => [
                        'type' => AttributeType::VARCHAR,
                        'notStorable' => true,
                        'select' => ['select' => 'CONCAT:(firstName, \' \', lastName)'],
                    ],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'RelationComputedName' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => [
                        'type' => AttributeType::FOREIGN,
                        'notStorable' => true,
                        'relation' => 'parent',
                        'foreign' => 'name',
                    ],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ];

        $raw = $this->rawDefsMap;

        $provider = new class ($raw) implements MetadataDataProvider {
            /** @param array<string, array<string, mixed>> $data */
            public function __construct(private array $data) {}

            /** @return array<string, array<string, mixed>> */
            public function get(): array
            {
                return $this->data;
            }
        };

        $this->ormMetadata = new OrmMetadata($provider, new EventDispatcher());
        $this->ormDefs = $this->ormMetadata->getDefs();

        $this->entityManager = $this->createMock(EntityManager::class);
        $this->entityManager->method('getDefs')->willReturn($this->ormDefs);

        $this->loader = new TargetLoader($this->entityManager);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createHistoryRecord(array $values): Entity
    {
        $entity = new BaseEntity('ActionHistoryRecord', $this->rawDefsMap['ActionHistoryRecord']);
        $entity->set($values);

        return $entity;
    }

    private function createTargetEntity(string $entityType, string $id, ?string $name): Entity
    {
        $entity = new BaseEntity($entityType, $this->rawDefsMap[$entityType]);
        $entity->set(['id' => $id, 'name' => $name]);

        return $entity;
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer}
     */
    private function createComposers(): array
    {
        $pdo = new class extends PDO {
            public function __construct() {}

            public function quote(string $string, int $type = PDO::PARAM_STR): string
            {
                return "'" . str_replace("'", "''", $string) . "'";
            }
        };

        $metadata = $this->ormMetadata;

        $entityFactory = new class ($metadata) implements EntityFactory {
            public function __construct(private OrmMetadata $metadata) {}

            public function create(string $entityType): Entity
            {
                return new BaseEntity($entityType, $this->metadata->get($entityType) ?? []);
            }

            public function setEntityManager(OrmEntityManager $entityManager): void {}

            public function setValueAccessorFactory(ValueAccessorFactory $valueAccessorFactory): void {}
        };

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $this->ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $this->ormMetadata),
        ];
    }

    public function testImplementsBatchLoader(): void
    {
        $this->assertInstanceOf(BatchLoader::class, $this->loader);
    }

    public function testProcessBatchEmptyListDoesNotQuery(): void
    {
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->loader->processBatch([], Params::create());
    }

    public function testProcessBatchGroupsByTypeWithDeletedAndMatchesTruthyNameSemantics(): void
    {
        $r1 = $this->createHistoryRecord(['id' => 'h1', 'targetType' => 'Account', 'targetId' => 'acc1']);
        $r2 = $this->createHistoryRecord(['id' => 'h2', 'targetType' => 'Account', 'targetId' => 'acc1']);
        $rNumeric = $this->createHistoryRecord(['id' => 'h3', 'targetType' => 'Account', 'targetId' => '12345']);
        $rDeleted = $this->createHistoryRecord(['id' => 'h4', 'targetType' => 'Account', 'targetId' => 'accDel']);
        $rEmptyName = $this->createHistoryRecord(['id' => 'h5', 'targetType' => 'Account', 'targetId' => 'accEmpty']);
        $rNullName = $this->createHistoryRecord(['id' => 'h6', 'targetType' => 'Account', 'targetId' => 'accNull']);
        $rZeroName = $this->createHistoryRecord(['id' => 'h7', 'targetType' => 'Account', 'targetId' => 'accZero']);
        $rMissing = $this->createHistoryRecord(['id' => 'h8', 'targetType' => 'Account', 'targetId' => 'accMissing']);
        $rContact = $this->createHistoryRecord(['id' => 'h9', 'targetType' => 'Contact', 'targetId' => 'con1']);
        $rUnknown = $this->createHistoryRecord(['id' => 'h10', 'targetType' => 'UnknownType', 'targetId' => 'u1']);
        $rNoName = $this->createHistoryRecord(['id' => 'h11', 'targetType' => 'NoName', 'targetId' => 'nn1']);
        $rNoTarget = $this->createHistoryRecord(['id' => 'h12', 'targetType' => null, 'targetId' => null]);
        $rBadId = $this->createHistoryRecord(['id' => 'h13', 'targetType' => 'Account', 'targetId' => ['bad']]);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array($type, ['Account', 'Contact', 'NoName'], true));

        /** @var array<string, Select[]> $capturedQueries */
        $capturedQueries = [];

        $makeRepo = function (string $type, array $entities) use (&$capturedQueries): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->expects($this->once())->method('sth')->willReturnSelf();
            $builder->expects($this->once())->method('find')->willReturn(new EntityCollection($entities, $type));

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects($this->once())->method('clone')->willReturnCallback(
                function (Select $query) use ($type, &$capturedQueries, $builder): RDBSelectBuilder {
                    $capturedQueries[$type][] = $query;

                    return $builder;
                }
            );

            return $repo;
        };

        $accountRepo = $makeRepo('Account', [
            $this->createTargetEntity('Account', 'acc1', 'Acme Corp'),
            $this->createTargetEntity('Account', '12345', 'Numeric Corp'),
            $this->createTargetEntity('Account', 'accDel', 'Deleted Corp'),
            $this->createTargetEntity('Account', 'accEmpty', ''),
            $this->createTargetEntity('Account', 'accNull', null),
            $this->createTargetEntity('Account', 'accZero', '0'),
        ]);

        $contactRepo = $makeRepo('Contact', [
            $this->createTargetEntity('Contact', 'con1', 'Jane Doe'),
        ]);

        $noNameEntity = new BaseEntity('NoName', $this->rawDefsMap['NoName']);
        $noNameEntity->set(['id' => 'nn1']);
        $noNameRepo = $makeRepo('NoName', [$noNameEntity]);

        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnCallback(function (string $type) use ($accountRepo, $contactRepo, $noNameRepo): RDBRepository {
                return match ($type) {
                    'Account' => $accountRepo,
                    'Contact' => $contactRepo,
                    'NoName' => $noNameRepo,
                    default => $this->fail("Unexpected repository call for $type"),
                };
            });

        $this->loader->processBatch(
            [
                $r1,
                $r2,
                $rNumeric,
                $rDeleted,
                $rEmptyName,
                $rNullName,
                $rZeroName,
                $rMissing,
                $rContact,
                $rUnknown,
                $rNoName,
                $rNoTarget,
                $rBadId,
            ],
            Params::create(),
        );

        $this->assertArrayHasKey('Account', $capturedQueries);
        $this->assertArrayHasKey('Contact', $capturedQueries);
        $this->assertArrayHasKey('NoName', $capturedQueries);
        $this->assertSame([], $capturedQueries['NoName'][0]->getSelect());
        $this->assertArrayNotHasKey('UnknownType', $capturedQueries);

        $accountRaw = $capturedQueries['Account'][0]->getRaw();
        $this->assertSame('Account', $accountRaw['from']);
        $this->assertSame(['id', 'name'], $accountRaw['select']);
        $this->assertTrue($accountRaw['withDeleted'] ?? false);
        $this->assertSame(
            ['acc1', '12345', 'accDel', 'accEmpty', 'accNull', 'accZero', 'accMissing'],
            $accountRaw['whereClause']['id'] ?? null,
        );

        // Verify MySQL & PG SQL omits deleted filter (withDeleted) and selects only [id, name]
        [$mysql, $pg] = $this->createComposers();
        $mysqlSql = $mysql->composeSelect($capturedQueries['Account'][0]);
        $pgSql = $pg->composeSelect($capturedQueries['Account'][0]);

        $this->assertStringNotContainsString('deleted', $mysqlSql);
        $this->assertStringContainsString('account.id AS `id`, account.name AS `name`', $mysqlSql);
        $this->assertStringNotContainsString('deleted', $pgSql);
        $this->assertStringContainsString('"account"."id" AS "id", "account"."name" AS "name"', $pgSql);

        // Truthy names set
        $this->assertSame('Acme Corp', $r1->get('targetName'));
        $this->assertSame('Acme Corp', $r2->get('targetName'));
        $this->assertSame('Numeric Corp', $rNumeric->get('targetName'));
        $this->assertSame('Deleted Corp', $rDeleted->get('targetName'));
        $this->assertSame('Jane Doe', $rContact->get('targetName'));

        // Falsy/missing/skipped names MUST NOT set targetName (exact L80-84 parity)
        $this->assertFalse($rEmptyName->has('targetName'));
        $this->assertFalse($rNullName->has('targetName'));
        $this->assertFalse($rZeroName->has('targetName'));
        $this->assertFalse($rMissing->has('targetName'));
        $this->assertFalse($rUnknown->has('targetName'));
        $this->assertFalse($rNoName->has('targetName'));
        $this->assertFalse($rNoTarget->has('targetName'));
        $this->assertFalse($rBadId->has('targetName'));
    }

    public function testProcessBatchChunksOver1000Ids(): void
    {
        $records = [];

        for ($i = 1; $i <= 1005; $i++) {
            $records[] = $this->createHistoryRecord([
                'id' => 'h' . $i,
                'targetType' => 'Account',
                'targetId' => 'acc' . $i,
            ]);
        }

        $this->entityManager->method('hasRepository')->with('Account')->willReturn(true);

        $chunkSizes = [];

        $builder = $this->createMock(RDBSelectBuilder::class);
        $builder->method('sth')->willReturnSelf();
        $builder->method('find')->willReturn(new EntityCollection([], 'Account'));

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->exactly(2))->method('clone')->willReturnCallback(
            function (Select $query) use (&$chunkSizes, $builder): RDBSelectBuilder {
                $chunkSizes[] = count($query->getRaw()['whereClause']['id']);

                return $builder;
            }
        );

        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repo);

        $this->loader->processBatch($records, Params::create());

        $this->assertSame([1000, 5], $chunkSizes);
    }

    public function testProcessBatchLoadsFullEntityForPhpComputedNotStorableOrNoNameAttributeAndNarrowsSqlOrRelationName(): void
    {
        $rPhp = $this->createHistoryRecord(['id' => 'h1', 'targetType' => 'PhpComputedName', 'targetId' => 'php1']);
        $rNoName = $this->createHistoryRecord(['id' => 'h2', 'targetType' => 'NoName', 'targetId' => 'nn1']);
        $rSql = $this->createHistoryRecord(['id' => 'h3', 'targetType' => 'SqlComputedName', 'targetId' => 'sql1']);
        $rRel = $this->createHistoryRecord(['id' => 'h4', 'targetType' => 'RelationComputedName', 'targetId' => 'rel1']);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array(
                $type,
                ['PhpComputedName', 'NoName', 'SqlComputedName', 'RelationComputedName'],
                true,
            ));

        $phpEntity = new class ('PhpComputedName', $this->rawDefsMap['PhpComputedName']) extends BaseEntity {
            public function get(string $attribute): mixed
            {
                if ($attribute === 'name') {
                    return trim((string) parent::get('firstName') . ' ' . (string) parent::get('lastName'));
                }

                return parent::get($attribute);
            }
        };
        $phpEntity->set(['id' => 'php1', 'firstName' => 'Ada', 'lastName' => 'Lovelace']);

        $noNameEntity = new class ('NoName', $this->rawDefsMap['NoName']) extends BaseEntity {
            public function get(string $attribute): mixed
            {
                if ($attribute === 'name') {
                    return 'Dynamic NoName Title';
                }

                return parent::get($attribute);
            }
        };
        $noNameEntity->set(['id' => 'nn1']);

        $sqlEntity = $this->createTargetEntity('SqlComputedName', 'sql1', 'Grace Hopper');
        $relEntity = $this->createTargetEntity('RelationComputedName', 'rel1', 'Foreign Corp');

        /** @var array<string, Select> $capturedQueries */
        $capturedQueries = [];

        $makeRepo = function (string $type, array $entities) use (&$capturedQueries): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->expects($this->once())->method('sth')->willReturnSelf();
            $builder->expects($this->once())->method('find')->willReturn(new EntityCollection($entities, $type));

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects($this->once())->method('clone')->willReturnCallback(
                function (Select $query) use ($type, &$capturedQueries, $builder): RDBSelectBuilder {
                    $capturedQueries[$type] = $query;

                    return $builder;
                }
            );

            return $repo;
        };

        $repos = [
            'PhpComputedName' => $makeRepo('PhpComputedName', [$phpEntity]),
            'NoName' => $makeRepo('NoName', [$noNameEntity]),
            'SqlComputedName' => $makeRepo('SqlComputedName', [$sqlEntity]),
            'RelationComputedName' => $makeRepo('RelationComputedName', [$relEntity]),
        ];

        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnCallback(fn (string $type): RDBRepository => $repos[$type]);

        $this->loader->processBatch([$rPhp, $rNoName, $rSql, $rRel], Params::create());

        // PHP-computed notStorable name and entity without name attr MUST omit ->select(...)
        $this->assertArrayHasKey('PhpComputedName', $capturedQueries);
        $this->assertSame([], $capturedQueries['PhpComputedName']->getSelect());
        $this->assertArrayHasKey('NoName', $capturedQueries);
        $this->assertSame([], $capturedQueries['NoName']->getSelect());

        // SQL-computed ('select') and foreign ('relation') name attrs STILL narrow to [id, name]
        $this->assertSame(['id', 'name'], $capturedQueries['SqlComputedName']->getRaw()['select'] ?? null);
        $this->assertSame(['id', 'name'], $capturedQueries['RelationComputedName']->getRaw()['select'] ?? null);

        $this->assertSame('Ada Lovelace', $rPhp->get('targetName'));
        $this->assertSame('Dynamic NoName Title', $rNoName->get('targetName'));
        $this->assertSame('Grace Hopper', $rSql->get('targetName'));
        $this->assertSame('Foreign Corp', $rRel->get('targetName'));
    }
}
