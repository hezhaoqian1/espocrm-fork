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

namespace tests\unit\Espo\Tools\Export\Format;

use Espo\Binding;
use Espo\Core\Binding\Binder;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Binding\BindingData;
use Espo\Core\Container;
use Espo\Core\FieldProcessing\LinkMultiple\ListLoader as LinkMultipleListLoader;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Defs\AttributeParam;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Metadata;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Tools\Export\AdditionalFieldsLoaderFactory;
use Espo\Tools\Export\BatchAdditionalFieldsLoader;
use Espo\Tools\Export\Format\Csv\AdditionalFieldsLoader as CsvAdditionalFieldsLoader;
use Espo\Tools\Export\Format\Xlsx\AdditionalFieldsLoader as XlsxAdditionalFieldsLoader;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AdditionalFieldsLoaderTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $rawDefsMap = [];
    /** @var array<string, EntityDefs> */
    private array $defsMap = [];

    protected function setUp(): void
    {
        $this->rawDefsMap = [
            'Task' => [
                'fields' => [
                    'name' => ['type' => FieldType::VARCHAR],
                    'parent' => ['type' => FieldType::LINK_PARENT],
                    'teams' => ['type' => FieldType::LINK_MULTIPLE],
                    'attachments' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
                    'calendar' => ['type' => FieldType::LINK],
                    'workingTimeCalendar' => ['type' => FieldType::LINK],
                    'profile' => ['type' => FieldType::LINK],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'parentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'teamsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'teamsNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'attachmentsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'attachmentsNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'attachmentsTypes' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'calendarCode' => ['type' => AttributeType::VARCHAR],
                    'calendarId' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'calendarName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'workingTimeCalendarId' => ['type' => AttributeType::FOREIGN_ID],
                    'workingTimeCalendarName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'profileId' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'profileName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    'parent' => [
                        'type' => RelationType::BELONGS_TO_PARENT,
                    ],
                    'teams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                        'midKeys' => ['entityId', 'teamId'],
                        'conditions' => ['entityType' => 'Task'],
                    ],
                    'attachments' => [
                        'type' => RelationType::HAS_CHILDREN,
                        'entity' => 'Attachment',
                        'foreignKey' => 'parentId',
                        'foreignType' => 'parentType',
                    ],
                    'calendar' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => 'Calendar',
                        'key' => 'calendarCode',
                        'foreignKey' => 'code',
                        RelationParam::NO_JOIN => true,
                    ],
                    'workingTimeCalendar' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => 'WorkingTimeCalendar',
                        'key' => 'workingTimeCalendarId',
                        'foreignKey' => 'id',
                        RelationParam::NO_JOIN => true,
                    ],
                    'profile' => [
                        'type' => RelationType::HAS_ONE,
                        'entity' => 'Profile',
                        'foreign' => 'task',
                        'conditions' => ['isActive' => true],
                    ],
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
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'name' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'NonRdbParent' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                ],
            ],
            'Calendar' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'code' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'WorkingTimeCalendar' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'Profile' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'taskId' => ['type' => AttributeType::FOREIGN_ID],
                    'isActive' => ['type' => AttributeType::BOOL],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'Team' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'Attachment' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ];

        $this->defsMap = [];

        foreach ($this->rawDefsMap as $type => $raw) {
            $this->defsMap[$type] = EntityDefs::fromRaw($raw, $type);
        }
    }

    /**
     * @param array<string, array<string, string>> $fieldTypeMap
     * @return Metadata&MockObject
     */
    private function createMetadataMock(array $fieldTypeMap): Metadata
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata
            ->method('get')
            ->willReturnCallback(static function (array|string $key) use ($fieldTypeMap): mixed {
                if (
                    is_array($key) &&
                    count($key) === 5 &&
                    $key[0] === 'entityDefs' &&
                    $key[2] === 'fields' &&
                    $key[4] === 'type'
                ) {
                    return $fieldTypeMap[$key[1]][$key[3]] ?? null;
                }

                if ($key === ['app', 'export', 'formatDefs', 'csv', 'additionalFieldsLoaderClassName']) {
                    return CsvAdditionalFieldsLoader::class;
                }

                if ($key === ['app', 'export', 'formatDefs', 'xlsx', 'additionalFieldsLoaderClassName']) {
                    return XlsxAdditionalFieldsLoader::class;
                }

                return null;
            });

        return $metadata;
    }

    /**
     * @return OrmDefs&MockObject
     */
    private function createOrmDefsMock(): OrmDefs
    {
        $ormDefs = $this->createMock(OrmDefs::class);
        $ormDefs
            ->method('hasEntity')
            ->willReturnCallback(fn (string $type): bool => isset($this->defsMap[$type]));
        $ormDefs
            ->method('getEntity')
            ->willReturnCallback(fn (string $type): EntityDefs => $this->defsMap[$type]);

        return $ormDefs;
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer}
     */
    private function createQueryComposers(): array
    {
        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($this->rawDefsMap);
        $ormMetadata = new OrmMetadata($metadataDataProvider);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $value): string => "'" . str_replace("'", "\\'", $value) . "'"
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $type): CoreEntity => new CoreEntity($type, $this->rawDefsMap[$type] ?? [])
        );

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata),
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createTaskEntity(
        array $values,
        bool $isNew = false,
        bool $setFetched = true,
        ?EntityManager $em = null,
    ): CoreEntity {
        $entity = new CoreEntity('Task', $this->rawDefsMap['Task'], $em);
        $entity->set($values);

        if (!$isNew) {
            $entity->setAsNotNew();

            if ($setFetched) {
                $entity->setAsFetched();
            }
        }

        return $entity;
    }

    /**
     * @param array<string, mixed> $values
     * @return CoreEntity&object{loadedParentFields: string[], loadedLinkFields: string[], loadedLinkMultipleFields: string[]}
     */
    private function createSpyTaskEntity(array $values): CoreEntity
    {
        $entity = new class ('Task', $this->rawDefsMap['Task']) extends CoreEntity {
            /** @var string[] */
            public array $loadedParentFields = [];
            /** @var string[] */
            public array $loadedLinkFields = [];
            /** @var string[] */
            public array $loadedLinkMultipleFields = [];

            public function loadParentNameField(string $field): void
            {
                $this->loadedParentFields[] = $field;
                $this->set($field . 'Name', 'fallback-parent-' . $this->getId());
            }

            public function loadLinkField(string $field): void
            {
                $this->loadedLinkFields[] = $field;
                $this->set($field . 'Id', 'fallback-id-' . $this->getId());
                $this->set($field . 'Name', 'fallback-name-' . $this->getId());
            }

            public function loadLinkMultipleField(string $field, ?array $columns = null): void
            {
                $this->loadedLinkMultipleFields[] = $field;
                $this->set($field . 'Ids', []);
            }
        };

        $entity->set($values);
        $entity->setAsNotNew();
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createForeignEntity(string $entityType, array $values): Entity
    {
        if ($entityType === 'Contact') {
            $entity = new class ($entityType, $this->rawDefsMap[$entityType]) extends CoreEntity {
                protected function _getName(): ?string
                {
                    $first = $this->get('firstName');
                    $last = $this->get('lastName');

                    return trim(($first ?? '') . ' ' . ($last ?? '')) ?: null;
                }
            };
        } else {
            $entity = new BaseEntity($entityType, $this->rawDefsMap[$entityType]);
        }

        $entity->set($values);
        $entity->setAsNotNew();
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @param list<Select> $capturedQueries
     * @param Entity[] $returnEntities
     * @return RDBRepository<Entity>&MockObject
     */
    private function createMockRdbRepository(array &$capturedQueries, array $returnEntities): RDBRepository
    {
        $collection = new EntityCollection($returnEntities);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('sth')->willReturnSelf();
        $selectBuilder->method('find')->willReturn($collection);

        $repository = $this->createMock(RDBRepository::class);
        $repository
            ->expects($this->once())
            ->method('clone')
            ->willReturnCallback(function (Select $select) use (&$capturedQueries, $selectBuilder): RDBSelectBuilder {
                $capturedQueries[] = $select;

                return $selectBuilder;
            });

        /** @var RDBRepository<Entity>&MockObject $repository */
        return $repository;
    }

    public function testCsvImplementsBatchAdditionalFieldsLoader(): void
    {
        $loader = new CsvAdditionalFieldsLoader($this->createMetadataMock([]));

        $this->assertInstanceOf(BatchAdditionalFieldsLoader::class, $loader);
    }

    public function testCsvLoadBatchCallsListLoaderOncePerFieldSkippingAlreadyLoaded(): void
    {
        $metadata = $this->createMetadataMock([
            'Task' => [
                'name' => FieldType::VARCHAR,
                'teams' => FieldType::LINK_MULTIPLE,
                'attachments' => FieldType::ATTACHMENT_MULTIPLE,
            ],
        ]);

        $t1 = $this->createTaskEntity(['id' => 't1']);
        $t2 = $this->createTaskEntity(['id' => 't2', 'teamsIds' => ['team-1']]);
        $t3 = $this->createTaskEntity(['id' => 't3']);
        $plain = new BaseEntity('Task', $this->rawDefsMap['Task']);
        $plain->set('id', 'plain-1');

        /** @var list<array{string, list<string>, string}> $calls */
        $calls = [];

        $listLoader = $this->createMock(LinkMultipleListLoader::class);
        $listLoader
            ->expects($this->exactly(2))
            ->method('loadFieldForEntities')
            ->willReturnCallback(function (string $entityType, array $entities, string $field) use (&$calls): void {
                $ids = array_map(static fn (CoreEntity $e): string => $e->getId(), $entities);
                $calls[] = [$entityType, $ids, $field];

                foreach ($entities as $entity) {
                    $entity->set($field . 'Ids', ['loaded-' . $entity->getId()]);
                }
            });

        $loader = new CsvAdditionalFieldsLoader($metadata, $listLoader);
        $loader->loadBatch([$t1, $t2, $t3, $plain], ['name', 'teams', 'attachments', 'teams']);

        $this->assertSame(
            [
                ['Task', ['t1', 't3'], 'teams'],
                ['Task', ['t1', 't2', 't3'], 'attachments'],
            ],
            $calls
        );
        $this->assertSame(['loaded-t1'], $t1->get('teamsIds'));
        $this->assertSame(['team-1'], $t2->get('teamsIds'));
        $this->assertSame(['loaded-t3'], $t3->get('teamsIds'));
    }

    public function testCsvLoadBatchFallsBackToLoadWhenConstructedWithOnlyMetadata(): void
    {
        $metadata = $this->createMetadataMock([
            'Task' => [
                'teams' => FieldType::LINK_MULTIPLE,
                'attachments' => FieldType::ATTACHMENT_MULTIPLE,
            ],
        ]);

        $t1 = $this->createSpyTaskEntity(['id' => 't1']);
        $t2 = $this->createSpyTaskEntity(['id' => 't2', 'teamsIds' => ['existing']]);

        // BC 1-arg constructor.
        $loader = new CsvAdditionalFieldsLoader($metadata);
        $loader->loadBatch([$t1, $t2], ['teams', 'attachments']);

        $this->assertSame(['teams', 'attachments'], $t1->loadedLinkMultipleFields);
        $this->assertSame(['attachments'], $t2->loadedLinkMultipleFields);
    }

    public function testCsvLoadBatchResolvesDependenciesViaInjectableFactory(): void
    {
        $metadata = $this->createMetadataMock([
            'Task' => [
                'teams' => FieldType::LINK_MULTIPLE,
            ],
        ]);

        $ormDefs = $this->createOrmDefsMock();
        $queryExecutor = $this->createMock(QueryExecutor::class);

        $rows = [
            ['id' => 'team-1', 'name' => 'Alpha', '__ownerId' => 't1'],
            ['id' => 'team-2', 'name' => 'Beta', '__ownerId' => 't2'],
        ];
        $rowIndex = 0;

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(static function () use ($rows, &$rowIndex): array|false {
            return $rows[$rowIndex++] ?? false;
        });

        $queryExecutor->expects($this->once())->method('execute')->willReturn($sth);

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $type): CoreEntity => new CoreEntity($type, $this->rawDefsMap[$type])
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($ormDefs);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getEntityFactory')->willReturn($entityFactory);

        $bindingData = new BindingData();
        (new Binding())->process(new Binder($bindingData));

        $container = $this->createMock(Container::class);
        $container->method('get')->willReturnCallback(
            static fn (string $name): mixed => match ($name) {
                'metadata' => $metadata,
                'entityManager' => $entityManager,
                default => null,
            }
        );

        $factory = new AdditionalFieldsLoaderFactory(
            new InjectableFactory($container, new BindingContainer($bindingData)),
            $metadata,
        );

        $loader = $factory->create('csv');
        $this->assertInstanceOf(BatchAdditionalFieldsLoader::class, $loader);

        $t1 = $this->createTaskEntity(['id' => 't1']);
        $t2 = $this->createTaskEntity(['id' => 't2']);

        $loader->loadBatch([$t1, $t2], ['teams']);

        $this->assertSame(['team-1'], $t1->get('teamsIds'));
        $this->assertEquals((object) ['team-1' => 'Alpha'], $t1->get('teamsNames'));
        $this->assertSame(['team-2'], $t2->get('teamsIds'));
        $this->assertEquals((object) ['team-2' => 'Beta'], $t2->get('teamsNames'));
    }

    public function testXlsxImplementsBatchAdditionalFieldsLoader(): void
    {
        $loader = new XlsxAdditionalFieldsLoader($this->createMetadataMock([]));

        $this->assertInstanceOf(BatchAdditionalFieldsLoader::class, $loader);
    }

    public function testXlsxLoadBatchBatchesBelongsToParentWithNumericIdsSetFetchedAndNonRdbFallback(): void
    {
        $metadata = $this->createMetadataMock([]);
        $ormDefs = $this->createOrmDefsMock();

        /** @var list<Select> $accountQueries */
        $accountQueries = [];
        $accountRepo = $this->createMockRdbRepository($accountQueries, [
            $this->createForeignEntity('Account', ['id' => '0123', 'name' => 'Leading Zero Corp']),
            $this->createForeignEntity('Account', ['id' => '123', 'name' => 'Plain 123 Corp']),
        ]);

        /** @var list<Select> $contactQueries */
        $contactQueries = [];
        $contactRepo = $this->createMockRdbRepository($contactQueries, [
            $this->createForeignEntity('Contact', ['id' => 'c1', 'firstName' => 'Ada', 'lastName' => 'Lovelace']),
        ]);

        $nonRdbRepo = $this->createMock(Repository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($ormDefs);
        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => in_array($type, ['Account', 'Contact', 'NonRdbParent'], true)
        );
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $type): Repository => match ($type) {
                'Account' => $accountRepo,
                'Contact' => $contactRepo,
                'NonRdbParent' => $nonRdbRepo,
                default => throw new \RuntimeException("Unexpected repo $type"),
            }
        );

        $t1 = $this->createTaskEntity(['id' => 't1', 'parentType' => 'Account', 'parentId' => '0123']);
        $t2 = $this->createTaskEntity(['id' => 't2', 'parentType' => 'Account', 'parentId' => '123']);
        $t3 = $this->createTaskEntity(['id' => 't3', 'parentType' => 'Account', 'parentId' => 'missing-id']);
        $t4 = $this->createTaskEntity(['id' => 't4', 'parentType' => 'Account', 'parentId' => 'old-id']);
        $t4->set('parentId', '0123'); // Changed after fetch -> must NOT overwrite fetched parentName.
        $t5 = $this->createTaskEntity(['id' => 't5', 'parentType' => 'Account', 'parentId' => null]);
        $t6 = $this->createTaskEntity(['id' => 't6', 'parentType' => 'Contact', 'parentId' => 'c1']);
        $t7 = $this->createSpyTaskEntity(['id' => 't7', 'parentType' => 'NonRdbParent', 'parentId' => 'nr-1']);
        $t8 = $this->createTaskEntity([
            'id' => 't8',
            'parentType' => 'Account',
            'parentId' => '0123',
            'parentName' => 'Already Loaded',
        ]);

        $loader = new XlsxAdditionalFieldsLoader($metadata, null, $entityManager);
        $loader->loadBatch([$t1, $t2, $t3, $t4, $t5, $t6, $t7, $t8], ['parent']);

        // Distinct numeric-string IDs '0123' vs '123' preserved without collision.
        $this->assertSame('Leading Zero Corp', $t1->get('parentName'));
        $this->assertSame('Leading Zero Corp', $t1->getFetched('parentName'));

        $this->assertSame('Plain 123 Corp', $t2->get('parentName'));
        $this->assertSame('Plain 123 Corp', $t2->getFetched('parentName'));

        // Missing record sets null + setFetched(null).
        $this->assertTrue($t3->has('parentName'));
        $this->assertNull($t3->get('parentName'));
        $this->assertTrue($t3->hasFetched('parentName'));
        $this->assertNull($t3->getFetched('parentName'));

        // Changed parentId sets parentName without mutating fetched parentName.
        $this->assertSame('Leading Zero Corp', $t4->get('parentName'));
        $this->assertFalse($t4->hasFetched('parentName'));

        // Null parentId sets null + setFetched(null).
        $this->assertNull($t5->get('parentName'));
        $this->assertTrue($t5->hasFetched('parentName'));
        $this->assertNull($t5->getFetched('parentName'));

        // PHP-computed name (notStorable without select/FOREIGN) fetches full row.
        $this->assertSame('Ada Lovelace', $t6->get('parentName'));
        $this->assertSame('Ada Lovelace', $t6->getFetched('parentName'));

        // Non-RDB parent falls back to loadParentNameField().
        $this->assertSame(['parent'], $t7->loadedParentFields);
        $this->assertSame('fallback-parent-t7', $t7->get('parentName'));

        // Already-loaded parentName left untouched.
        $this->assertSame('Already Loaded', $t8->get('parentName'));

        // Verify real MysqlQueryComposer + PostgresqlQueryComposer SQL for both queries!
        $this->assertCount(1, $accountQueries);
        $this->assertCount(1, $contactQueries);
        $this->assertSame(['id', 'name'], $accountQueries[0]->getRaw()['select'] ?? null);
        $this->assertSame([], $contactQueries[0]->getRaw()['select'] ?? []);

        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();

        $accountMysql = $mysqlComposer->composeSelect($accountQueries[0]);
        $this->assertStringContainsString("account.id IN ('0123','123','missing-id')", $accountMysql);
        $this->assertStringContainsString('account.name AS `name`', $accountMysql);
        $this->assertStringContainsString('account.deleted = 0', $accountMysql);

        $accountPg = $pgComposer->composeSelect($accountQueries[0]);
        $this->assertStringContainsString('"account"."id" IN (\'0123\',\'123\',\'missing-id\')', $accountPg);
        $this->assertStringContainsString('"account"."name" AS "name"', $accountPg);
        $this->assertStringContainsString('"account"."deleted" = false', $accountPg);

        $contactMysql = $mysqlComposer->composeSelect($contactQueries[0]);
        $this->assertStringContainsString('contact.first_name AS `firstName`', $contactMysql);
        $this->assertStringContainsString("contact.id IN ('c1')", $contactMysql);

        $contactPg = $pgComposer->composeSelect($contactQueries[0]);
        $this->assertStringContainsString('"contact"."first_name" AS "firstName"', $contactPg);
        $this->assertStringContainsString('"contact"."id" IN (\'c1\')', $contactPg);
    }

    public function testXlsxLoadBatchBatchesBelongsToNoJoinMatchingLoadLinkFieldSemantics(): void
    {
        $metadata = $this->createMetadataMock([]);
        $ormDefs = $this->createOrmDefsMock();

        /** @var list<Select> $calendarQueries */
        $calendarQueries = [];
        $calendarRepo = $this->createMockRdbRepository($calendarQueries, [
            $this->createForeignEntity('Calendar', ['id' => 'cal-zero', 'name' => 'Zero Cal', 'code' => '0123']),
            $this->createForeignEntity('Calendar', ['id' => 'cal-plain', 'name' => 'Plain Cal', 'code' => '123']),
        ]);

        /** @var list<Select> $wtcQueries */
        $wtcQueries = [];
        $wtcRepo = $this->createMockRdbRepository($wtcQueries, [
            $this->createForeignEntity('WorkingTimeCalendar', ['id' => 'wtc-2', 'name' => 'WTC Two']),
        ]);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($ormDefs);
        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => in_array($type, ['Calendar', 'WorkingTimeCalendar'], true)
        );
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $type): Repository => match ($type) {
                'Calendar' => $calendarRepo,
                'WorkingTimeCalendar' => $wtcRepo,
                default => throw new \RuntimeException("Unexpected repo $type"),
            }
        );

        // Custom-key BELONGS_TO (noJoin): calendarId is NOT in container -> both setFetched and set apply.
        $t1 = $this->createTaskEntity(['id' => 't1', 'calendarCode' => '0123']);
        $t2 = $this->createTaskEntity(['id' => 't2', 'calendarCode' => '123']);
        $t3 = $this->createTaskEntity(['id' => 't3', 'calendarCode' => 'missing']);

        // Standard-key BELONGS_TO (noJoin):
        // - w1 has workingTimeCalendarId already set AND fetched -> loadLinkField() is a no-op (0 queries for w1!).
        $w1 = $this->createTaskEntity(['id' => 'w1', 'workingTimeCalendarId' => 'wtc-1'], isNew: false, setFetched: true);
        // - w2 has workingTimeCalendarId set on non-new entity WITHOUT fetched -> sets fetched only, does not overwrite.
        $w2 = $this->createTaskEntity(['id' => 'w2', 'workingTimeCalendarId' => 'wtc-2'], isNew: false, setFetched: false);
        // - w3 does NOT have workingTimeCalendarId in container (null lookup on primary key id) -> sets (null, null) without query.
        $w3 = $this->createTaskEntity(['id' => 'w3'], isNew: false, setFetched: true);

        $loader = new XlsxAdditionalFieldsLoader($metadata, null, $entityManager);
        $loader->loadBatch([$t1, $t2, $t3], ['calendar']);
        $loader->loadBatch([$w1, $w2, $w3], ['workingTimeCalendar']);

        $this->assertSame('cal-zero', $t1->get('calendarId'));
        $this->assertSame('Zero Cal', $t1->get('calendarName'));
        $this->assertSame('cal-zero', $t1->getFetched('calendarId'));
        $this->assertSame('Zero Cal', $t1->getFetched('calendarName'));

        $this->assertSame('cal-plain', $t2->get('calendarId'));
        $this->assertSame('Plain Cal', $t2->get('calendarName'));
        $this->assertSame('cal-plain', $t2->getFetched('calendarId'));
        $this->assertSame('Plain Cal', $t2->getFetched('calendarName'));

        $this->assertTrue($t3->has('calendarId'));
        $this->assertNull($t3->get('calendarId'));
        $this->assertNull($t3->get('calendarName'));
        $this->assertTrue($t3->hasFetched('calendarId'));
        $this->assertNull($t3->getFetched('calendarId'));
        $this->assertNull($t3->getFetched('calendarName'));

        // w1: pure no-op matching CoreEntity::loadLinkField().
        $this->assertSame('wtc-1', $w1->get('workingTimeCalendarId'));
        $this->assertFalse($w1->has('workingTimeCalendarName'));
        $this->assertFalse($w1->hasFetched('workingTimeCalendarName'));

        // w2: setFetched only, container untouched (matching CoreEntity::loadLinkField()).
        $this->assertSame('wtc-2', $w2->get('workingTimeCalendarId'));
        $this->assertFalse($w2->has('workingTimeCalendarName'));
        $this->assertSame('wtc-2', $w2->getFetched('workingTimeCalendarId'));
        $this->assertSame('WTC Two', $w2->getFetched('workingTimeCalendarName'));

        // w3: missing foreignId on primary key -> null + fetched null.
        $this->assertTrue($w3->has('workingTimeCalendarId'));
        $this->assertNull($w3->get('workingTimeCalendarId'));
        $this->assertNull($w3->get('workingTimeCalendarName'));
        $this->assertTrue($w3->hasFetched('workingTimeCalendarId'));
        $this->assertNull($w3->getFetched('workingTimeCalendarId'));
        $this->assertNull($w3->getFetched('workingTimeCalendarName'));

        // Verify SQL on MySQL & PostgreSQL for both queries.
        $this->assertCount(1, $calendarQueries);
        $this->assertCount(1, $wtcQueries);

        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();

        $calMysql = $mysqlComposer->composeSelect($calendarQueries[0]);
        $this->assertStringContainsString("calendar.code IN ('0123','123','missing')", $calMysql);
        $this->assertStringContainsString('calendar.code AS `code`', $calMysql);

        $calPg = $pgComposer->composeSelect($calendarQueries[0]);
        $this->assertStringContainsString('"calendar"."code" IN (\'0123\',\'123\',\'missing\')', $calPg);
        $this->assertStringContainsString('"calendar"."code" AS "code"', $calPg);

        // Verify w1's id ('wtc-1') was NOT queried!
        $wtcMysql = $mysqlComposer->composeSelect($wtcQueries[0]);
        $this->assertStringContainsString("working_time_calendar.id IN ('wtc-2')", $wtcMysql);
        $this->assertStringNotContainsString('wtc-1', $wtcMysql);

        $wtcPg = $pgComposer->composeSelect($wtcQueries[0]);
        $this->assertStringContainsString('"working_time_calendar"."id" IN (\'wtc-2\')', $wtcPg);
        $this->assertStringNotContainsString('wtc-1', $wtcPg);
    }

    public function testXlsxLoadBatchBatchesHasOneWithConditionsNumericIdsAndSetFetched(): void
    {
        $metadata = $this->createMetadataMock([]);
        $ormDefs = $this->createOrmDefsMock();

        /** @var list<Select> $profileQueries */
        $profileQueries = [];
        $profileRepo = $this->createMockRdbRepository($profileQueries, [
            $this->createForeignEntity('Profile', ['id' => 'p-zero', 'name' => 'Zero Profile', 'taskId' => '0123']),
            $this->createForeignEntity('Profile', ['id' => 'p-plain-1', 'name' => 'First 123', 'taskId' => '123']),
            $this->createForeignEntity('Profile', ['id' => 'p-plain-2', 'name' => 'Second 123', 'taskId' => '123']),
        ]);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($ormDefs);
        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => $type === 'Profile'
        );
        $entityManager->method('getRepository')->willReturn($profileRepo);

        $u1 = $this->createTaskEntity(['id' => '0123']);
        $u2 = $this->createTaskEntity(['id' => '123']);
        $u3 = $this->createTaskEntity(['id' => '999']);
        // u4 already has profileId set on non-new entity without fetched -> setFetched only, keep preset value!
        $u4 = $this->createTaskEntity(['id' => '123', 'profileId' => 'preset-id'], isNew: false, setFetched: false);
        // u5 already has both profileId and profileName -> completely skipped!
        $u5 = $this->createTaskEntity(['id' => '555', 'profileId' => 'p-5', 'profileName' => 'Already Loaded']);

        $loader = new XlsxAdditionalFieldsLoader($metadata, null, $entityManager);
        $loader->loadBatch([$u1, $u2, $u3, $u4, $u5], ['profile']);

        $this->assertSame('p-zero', $u1->get('profileId'));
        $this->assertSame('Zero Profile', $u1->get('profileName'));
        $this->assertSame('p-zero', $u1->getFetched('profileId'));
        $this->assertSame('Zero Profile', $u1->getFetched('profileName'));

        // First row wins when multiple rows match (LIMIT 1 parity).
        $this->assertSame('p-plain-1', $u2->get('profileId'));
        $this->assertSame('First 123', $u2->get('profileName'));
        $this->assertSame('p-plain-1', $u2->getFetched('profileId'));
        $this->assertSame('First 123', $u2->getFetched('profileName'));

        // Missing record -> null + fetched null.
        $this->assertTrue($u3->has('profileId'));
        $this->assertNull($u3->get('profileId'));
        $this->assertNull($u3->get('profileName'));
        $this->assertTrue($u3->hasFetched('profileId'));
        $this->assertNull($u3->getFetched('profileId'));
        $this->assertNull($u3->getFetched('profileName'));

        // u4: setFetched updated from DB, preset container value preserved.
        $this->assertSame('preset-id', $u4->get('profileId'));
        $this->assertFalse($u4->has('profileName'));
        $this->assertSame('p-plain-1', $u4->getFetched('profileId'));
        $this->assertSame('First 123', $u4->getFetched('profileName'));

        // u5: skipped.
        $this->assertSame('p-5', $u5->get('profileId'));
        $this->assertSame('Already Loaded', $u5->get('profileName'));

        // Verify real MySQL & PostgreSQL SQL including relation conditions (isActive = true).
        $this->assertCount(1, $profileQueries);

        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();

        $profileMysql = $mysqlComposer->composeSelect($profileQueries[0]);
        $this->assertStringContainsString("profile.task_id IN ('0123','123','999')", $profileMysql);
        $this->assertStringNotContainsString('555', $profileMysql);
        $this->assertStringContainsString('profile.is_active = 1', $profileMysql);
        $this->assertStringContainsString('profile.deleted = 0', $profileMysql);

        $profilePg = $pgComposer->composeSelect($profileQueries[0]);
        $this->assertStringContainsString('"profile"."task_id" IN (\'0123\',\'123\',\'999\')', $profilePg);
        $this->assertStringNotContainsString('555', $profilePg);
        $this->assertStringContainsString('"profile"."is_active" = true', $profilePg);
        $this->assertStringContainsString('"profile"."deleted" = false', $profilePg);
    }

    public function testXlsxLoadBatchBatchesLinkMultipleAndAttachmentMultiple(): void
    {
        $metadata = $this->createMetadataMock([
            'Task' => [
                'teams' => FieldType::LINK_MULTIPLE,
                'attachments' => FieldType::ATTACHMENT_MULTIPLE,
            ],
        ]);

        $t1 = $this->createTaskEntity(['id' => 't1']);
        $t2 = $this->createTaskEntity(['id' => 't2', 'teamsIds' => ['team-existing']]);

        /** @var list<array{string, list<string>, string}> $calls */
        $calls = [];

        $listLoader = $this->createMock(LinkMultipleListLoader::class);
        $listLoader
            ->expects($this->exactly(2))
            ->method('loadFieldForEntities')
            ->willReturnCallback(function (string $entityType, array $entities, string $field) use (&$calls): void {
                $calls[] = [
                    $entityType,
                    array_map(static fn (CoreEntity $e): string => $e->getId(), $entities),
                    $field,
                ];
            });

        $loader = new XlsxAdditionalFieldsLoader($metadata, $listLoader);
        $loader->loadBatch([$t1, $t2], ['teams', 'attachments']);

        $this->assertSame(
            [
                ['Task', ['t1'], 'teams'],
                ['Task', ['t1', 't2'], 'attachments'],
            ],
            $calls
        );
    }

    public function testXlsxLoadBatchFallsBackWhenConstructedWithOnlyMetadata(): void
    {
        $metadata = $this->createMetadataMock([
            'Task' => [
                'teams' => FieldType::LINK_MULTIPLE,
            ],
        ]);

        $t1 = $this->createSpyTaskEntity(['id' => 't1', 'parentType' => 'Account', 'parentId' => 'a1']);

        // BC 1-arg constructor.
        $loader = new XlsxAdditionalFieldsLoader($metadata);
        $loader->loadBatch([$t1], ['parent', 'profile', 'teams']);

        $this->assertSame(['parent'], $t1->loadedParentFields);
        $this->assertSame(['profile'], $t1->loadedLinkFields);
        $this->assertSame(['teams'], $t1->loadedLinkMultipleFields);
    }

    public function testXlsxLoadBatchResolvesDependenciesViaInjectableFactory(): void
    {
        $metadata = $this->createMetadataMock([
            'Task' => [
                'teams' => FieldType::LINK_MULTIPLE,
            ],
        ]);

        $ormDefs = $this->createOrmDefsMock();

        /** @var list<Select> $accountQueries */
        $accountQueries = [];
        $accountRepo = $this->createMockRdbRepository($accountQueries, [
            $this->createForeignEntity('Account', ['id' => 'a1', 'name' => 'DI Corp']),
        ]);

        $rows = [
            ['id' => 'team-1', 'name' => 'DI Team', '__ownerId' => 't1'],
        ];
        $rowIndex = 0;

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(static function () use ($rows, &$rowIndex): array|false {
            return $rows[$rowIndex++] ?? false;
        });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())->method('execute')->willReturn($sth);

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $type): CoreEntity => new CoreEntity($type, $this->rawDefsMap[$type])
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($ormDefs);
        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => $type === 'Account'
        );
        $entityManager->method('getRepository')->willReturn($accountRepo);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getEntityFactory')->willReturn($entityFactory);

        $bindingData = new BindingData();
        (new Binding())->process(new Binder($bindingData));

        $container = $this->createMock(Container::class);
        $container->method('get')->willReturnCallback(
            static fn (string $name): mixed => match ($name) {
                'metadata' => $metadata,
                'entityManager' => $entityManager,
                default => null,
            }
        );

        $factory = new AdditionalFieldsLoaderFactory(
            new InjectableFactory($container, new BindingContainer($bindingData)),
            $metadata,
        );

        $loader = $factory->create('xlsx');
        $this->assertInstanceOf(BatchAdditionalFieldsLoader::class, $loader);

        $t1 = $this->createTaskEntity(['id' => 't1', 'parentType' => 'Account', 'parentId' => 'a1']);
        $t2 = $this->createTaskEntity(['id' => 't2', 'parentType' => 'Account', 'parentId' => 'a1']);

        $loader->loadBatch([$t1, $t2], ['parent', 'teams']);

        $this->assertSame('DI Corp', $t1->get('parentName'));
        $this->assertSame('DI Corp', $t2->get('parentName'));
        $this->assertSame(['team-1'], $t1->get('teamsIds'));
        $this->assertSame([], $t2->get('teamsIds'));
    }
}
