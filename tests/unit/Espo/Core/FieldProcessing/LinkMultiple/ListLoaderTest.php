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

namespace tests\unit\Espo\Core\FieldProcessing\LinkMultiple;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\LinkMultiple\ListLoader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\Defs\AttributeParam;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ListLoaderTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $rawDefsMap = [];
    /** @var array<string, EntityDefs> */
    private array $defsMap = [];
    /** @var OrmDefs&MockObject */
    private OrmDefs $ormDefs;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;
    private ListLoader $loader;

    protected function setUp(): void
    {
        $this->rawDefsMap = [
            'Account' => [
                'fields' => [
                    'teams' => [
                        'type' => FieldType::LINK_MULTIPLE,
                    ],
                    'opportunities' => [
                        'type' => FieldType::LINK_MULTIPLE,
                    ],
                    'exotic' => [
                        'type' => FieldType::LINK_MULTIPLE,
                    ],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'teamsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'teamsNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'opportunitiesIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'opportunitiesNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'exoticIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'exoticNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'contactRole' => [
                        'type' => AttributeType::VARCHAR,
                        'notStorable' => true,
                    ],
                    'contactIsInactive' => [
                        'type' => AttributeType::BOOL,
                        'notStorable' => true,
                    ],
                ],
                'relations' => [
                    'teams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                        'midKeys' => ['entityId', 'teamId'],
                        'conditions' => ['entityType' => 'Account'],
                    ],
                    'opportunities' => [
                        'type' => RelationType::HAS_MANY,
                        'entity' => 'Opportunity',
                        'foreign' => 'account',
                    ],
                    'contacts' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Contact',
                        'foreign' => 'accounts',
                        'relationName' => 'accountContact',
                        'columnAttributeMap' => [
                            'role' => 'contactRole',
                            'isInactive' => 'contactIsInactive',
                        ],
                    ],
                    'exotic' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => 'Team',
                    ],
                ],
            ],
            'Team' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'collection' => [
                    'orderBy' => 'name',
                    'order' => 'ASC',
                ],
            ],
            'Opportunity' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'Contact' => [
                'fields' => [
                    'accounts' => [
                        'type' => FieldType::LINK_MULTIPLE,
                        'columns' => [
                            'role' => 'contactRole',
                            'isInactive' => 'contactIsInactive',
                        ],
                    ],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'accountsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                        'orderBy' => '@relation.createdAt',
                        'orderDirection' => 'DESC',
                    ],
                    'accountsNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'accountsColumns' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                ],
                'relations' => [
                    'accounts' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Account',
                        'foreign' => 'contacts',
                        'relationName' => 'accountContact',
                        'midKeys' => ['contactId', 'accountId'],
                    ],
                ],
            ],
            'Task' => [
                'fields' => [
                    'attachments' => [
                        'type' => FieldType::ATTACHMENT_MULTIPLE,
                    ],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'attachmentsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                        'orderBy' => [
                            ['createdAt', 'ASC'],
                            ['name', 'ASC'],
                        ],
                    ],
                    'attachmentsNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'attachmentsTypes' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                ],
                'relations' => [
                    'attachments' => [
                        'type' => RelationType::HAS_CHILDREN,
                        'entity' => 'Attachment',
                        'foreignKey' => 'parentId',
                        'foreignType' => 'parentType',
                        'conditions' => [
                            'OR' => [
                                ['field' => null],
                                ['field' => 'attachments'],
                            ],
                        ],
                    ],
                ],
            ],
            'Attachment' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'field' => ['type' => AttributeType::VARCHAR],
                    'createdAt' => ['type' => AttributeType::DATETIME],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ];

        foreach ($this->rawDefsMap as $type => $raw) {
            $this->defsMap[$type] = EntityDefs::fromRaw($raw, $type);
        }

        $this->ormDefs = $this->createMock(OrmDefs::class);
        $this->ormDefs
            ->method('hasEntity')
            ->willReturnCallback(fn (string $type): bool => isset($this->defsMap[$type]));
        $this->ormDefs
            ->method('getEntity')
            ->willReturnCallback(fn (string $type): EntityDefs => $this->defsMap[$type]);

        $this->queryExecutor = $this->createMock(QueryExecutor::class);
        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $type): CoreEntity => $this->createEntity($type, null, isNew: false)
        );
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $this->entityManager->method('getEntityFactory')->willReturn($entityFactory);
        $this->entityManager->method('getNewEntity')->willReturnCallback(
            fn (string $type): CoreEntity => $this->createEntity($type, null, isNew: true)
        );

        $this->loader = new ListLoader($this->ormDefs, $this->entityManager);
    }

    /**
     * @param array<string, mixed> $extraValues
     */
    private function createEntity(
        string $entityType,
        ?string $id,
        bool $isNew = false,
        array $extraValues = [],
    ): CoreEntity {
        $defs = [
            'attributes' => $this->rawDefsMap[$entityType]['attributes'] ?? [],
            'relations' => $this->rawDefsMap[$entityType]['relations'] ?? [],
        ];

        $entity = new CoreEntity($entityType, $defs);

        if ($id !== null) {
            $entity->set('id', $id);
        }

        if ($extraValues !== []) {
            $entity->set($extraValues);
        }

        if (!$isNew) {
            $entity->setAsNotNew();
            $entity->setAsFetched();
        }

        return $entity;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function createStatement(array $rows): PDOStatement
    {
        $stmt = $this->createMock(PDOStatement::class);
        $index = 0;

        $stmt->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturnCallback(function () use ($rows, &$index): array|false {
                if (!isset($rows[$index])) {
                    return false;
                }

                return $rows[$index++];
            });

        $stmt->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn($rows);

        return $stmt;
    }

    public function testImplementsBatchLoader(): void
    {
        $this->assertInstanceOf(BatchLoader::class, $this->loader);
    }

    public function testProcessBatchEmptyListOrEmptySelectDoesNotQuery(): void
    {
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([], Params::create()->withSelect(['teamsIds']));
        $this->loader->processBatch(
            [$this->createEntity('Account', 'a1')],
            Params::create()->withSelect([]),
        );
        $this->loader->processBatch(
            [$this->createEntity('Account', 'a1')],
            Params::create(),
        );
    }

    public function testProcessBatchSkipsUnselectedAndAlreadyLoadedEntities(): void
    {
        $a1 = $this->createEntity('Account', 'a1');
        $a1->set('teamsIds', ['team1']);
        $a1->set('teamsNames', (object) ['team1' => 'Sales']);

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([$a1], Params::create()->withSelect(['id', 'name']));
        $this->loader->processBatch([$a1], Params::create()->withSelect(['id', 'teamsIds']));
    }

    public function testProcessBatchManyManyWithConditionsAndZeroLinks(): void
    {
        $a1 = $this->createEntity('Account', 'a1');
        $aNumeric = $this->createEntity('Account', '42');
        $aEmpty = $this->createEntity('Account', 'a3');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([
                    ['__ownerId' => 'a1', 'id' => 't1', 'name' => 'Alpha'],
                    ['__ownerId' => 'a1', 'id' => 't2', 'name' => 'Beta'],
                    ['__ownerId' => '42', 'id' => 't2', 'name' => 'Beta'],
                ]);
            });

        $this->loader->processBatch(
            [$a1, $aNumeric, $aEmpty],
            Params::create()->withSelect(['id', 'teamsIds', 'teamsNames']),
        );

        $raw = $executedQueries[0]->getRaw();
        $this->assertSame('Team', $raw['from']);
        $joins = $executedQueries[0]->getJoins();
        $this->assertCount(1, $joins);

        $join = $joins[0];
        $this->assertSame('EntityTeam', $join->getTarget());
        $this->assertSame('entityTeam', $join->getAlias());
        $joinCond = $join->getConditions()?->getRaw();
        $this->assertIsArray($joinCond);
        $this->assertSame('id', $joinCond['teamId:']);
        $this->assertSame(['a1', '42', 'a3'], $joinCond['entityId']);
        $this->assertFalse($joinCond['deleted']);
        $this->assertSame(['entityTeam.entityType' => 'Account'], $joinCond[0]);

        $this->assertSame(['t1', 't2'], $a1->get('teamsIds'));
        $this->assertEquals((object) ['t1' => 'Alpha', 't2' => 'Beta'], $a1->get('teamsNames'));
        $this->assertFalse($a1->isAttributeWritten('teamsIds'));
        $this->assertFalse($a1->isAttributeWritten('teamsNames'));
        $this->assertSame(['t1', 't2'], $a1->getFetched('teamsIds'));

        $this->assertSame(['t2'], $aNumeric->get('teamsIds'));
        $this->assertEquals((object) ['t2' => 'Beta'], $aNumeric->get('teamsNames'));

        $this->assertSame([], $aEmpty->get('teamsIds'));
        $this->assertEquals((object) [], $aEmpty->get('teamsNames'));
        $this->assertSame([], $aEmpty->getFetched('teamsIds'));
        $this->assertFalse($aEmpty->isAttributeWritten('teamsIds'));
    }

    public function testProcessBatchManyManyWithColumnsColumnAttributeMapAndAtRelationOrderBy(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([
                    [
                        '__ownerId' => 'c1',
                        'id' => 'acc1',
                        'name' => 'Acme',
                        'contactRole' => 'CEO',
                        'contactIsInactive' => 0,
                    ],
                    [
                        '__ownerId' => 'c1',
                        'id' => 'acc2',
                        'name' => 'OldCo',
                        'contactRole' => 'Advisor',
                        'contactIsInactive' => 1,
                    ],
                ]);
            });

        $this->loader->processBatch(
            [$c1, $c2],
            Params::create()->withSelect(['id', 'accountsColumns']),
        );

        $raw = $executedQueries[0]->getRaw();
        $this->assertSame('Account', $raw['from']);

        // Verify @relation. in orderBy translated to middle alias
        $orderList = $executedQueries[0]->getOrder();
        $this->assertNotEmpty($orderList);
        $this->assertSame('accountContact.createdAt', $orderList[0]->getExpression()->getValue());
        $this->assertSame('DESC', $orderList[0]->getDirection());

        // Verify typed column coercion (0 -> false, 1 -> true)
        $cols1 = $c1->get('accountsColumns');
        $this->assertSame('CEO', $cols1->acc1->role);
        $this->assertFalse($cols1->acc1->isInactive);
        $this->assertSame('Advisor', $cols1->acc2->role);
        $this->assertTrue($cols1->acc2->isInactive);
        $this->assertFalse($c1->isAttributeWritten('accountsColumns'));
        $this->assertEquals($cols1, $c1->getFetched('accountsColumns'));

        // Zero-link contact gets empty columns object
        $this->assertSame([], $c2->get('accountsIds'));
        $this->assertEquals((object) [], $c2->get('accountsColumns'));
        $this->assertFalse($c2->isAttributeWritten('accountsColumns'));
    }

    public function testProcessBatchHasChildrenWithOrConditionsAndTypes(): void
    {
        $t1 = $this->createEntity('Task', 't1');
        $t2 = $this->createEntity('Task', 't2');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([
                    [
                        '__ownerId' => 't1',
                        'id' => 'att1',
                        'name' => 'spec.pdf',
                        'type' => 'application/pdf',
                    ],
                ]);
            });

        $this->loader->processBatch(
            [$t1, $t2],
            Params::create()->withSelect(['id', 'attachmentsIds', 'attachmentsNames']),
        );

        $raw = $executedQueries[0]->getRaw();
        $this->assertSame('Attachment', $raw['from']);
        $where = $raw['whereClause'];
        $this->assertSame(['t1', 't2'], $where['parentId']);
        $this->assertSame('Task', $where['parentType']);
        $this->assertSame([['field' => null], ['field' => 'attachments']], $where['OR']);

        $this->assertSame(['att1'], $t1->get('attachmentsIds'));
        $this->assertEquals((object) ['att1' => 'spec.pdf'], $t1->get('attachmentsNames'));
        $this->assertEquals((object) ['att1' => 'application/pdf'], $t1->get('attachmentsTypes'));
        $this->assertFalse($t1->isAttributeWritten('attachmentsTypes'));
        $this->assertEquals((object) ['att1' => 'application/pdf'], $t1->getFetched('attachmentsTypes'));

        $this->assertSame([], $t2->get('attachmentsIds'));
        $this->assertEquals((object) [], $t2->get('attachmentsTypes'));
    }

    public function testProcessBatchHasMany(): void
    {
        $a1 = $this->createEntity('Account', 'a1');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([
                    ['__ownerId' => 'a1', 'id' => 'opp1', 'name' => 'Big Deal'],
                ]);
            });

        $this->loader->processBatch(
            [$a1],
            Params::create()->withSelect(['id', 'opportunitiesIds']),
        );

        $raw = $executedQueries[0]->getRaw();
        $this->assertSame('Opportunity', $raw['from']);
        $where = $raw['whereClause'];
        $this->assertSame(['a1'], $where['accountId']);

        $this->assertSame(['opp1'], $a1->get('opportunitiesIds'));
        $this->assertEquals((object) ['opp1' => 'Big Deal'], $a1->get('opportunitiesNames'));
    }

    public function testProcessBatchFallsBackForUnsupportedRelationType(): void
    {
        $defs = [
            'attributes' => $this->rawDefsMap['Account']['attributes'] ?? [],
            'relations' => $this->rawDefsMap['Account']['relations'] ?? [],
        ];

        $spy = new class ('Account', $defs) extends CoreEntity {
            /** @var string[] */
            public array $fallbackFields = [];

            public function loadLinkMultipleField(string $field, ?array $columns = null): void
            {
                $this->fallbackFields[] = $field;
            }
        };
        $spy->set('id', 'a1');
        $spy->setAsNotNew();

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([$spy], Params::create()->withSelect(['id', 'exoticIds']));

        $this->assertSame(['exotic'], $spy->fallbackFields);
    }

    public function testProcessBatchChunksOver1000Owners(): void
    {
        $accounts = [];
        for ($i = 1; $i <= 1005; $i++) {
            $accounts[] = $this->createEntity('Account', 'a' . $i);
        }

        $chunkSizes = [];

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$chunkSizes): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $joinCond = $query->getJoins()[0]->getConditions()?->getRaw();
                $this->assertIsArray($joinCond);
                $chunkSizes[] = count($joinCond['entityId']);

                return $this->createStatement([]);
            });

        $this->loader->processBatch(
            $accounts,
            Params::create()->withSelect(['id', 'teamsIds']),
        );

        $this->assertSame([1000, 5], $chunkSizes);
    }

    /**
     * @param array<string, array<string, mixed>> $overrides
     */
    private function rebuildDefs(array $overrides): void
    {
        foreach ($overrides as $type => $raw) {
            $this->rawDefsMap[$type] = $raw;
            $this->defsMap[$type] = EntityDefs::fromRaw($raw, $type);
        }

        $this->loader = new ListLoader($this->ormDefs, $this->entityManager);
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
            fn (string $value): string => "'" . str_replace("'", "\\'", $value) . "'"
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $type): CoreEntity => $this->createEntity($type, null, isNew: true)
        );

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata),
        ];
    }

    public function testProcessBatchHasChildrenDerivesForeignKeyAndTypeFromForeignRelationName(): void
    {
        $this->rebuildDefs([
            'Task' => [
                'fields' => [
                    'linkedDocs' => [
                        'type' => FieldType::LINK_MULTIPLE,
                    ],
                    'fallbackChildren' => [
                        'type' => FieldType::LINK_MULTIPLE,
                    ],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'linkedDocsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'linkedDocsNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'fallbackChildrenIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'fallbackChildrenNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                ],
                'relations' => [
                    'linkedDocs' => [
                        'type' => RelationType::HAS_CHILDREN,
                        'entity' => 'Attachment',
                        'foreign' => 'target',
                    ],
                    'fallbackChildren' => [
                        'type' => RelationType::HAS_CHILDREN,
                        'entity' => 'Attachment',
                    ],
                ],
            ],
            'Attachment' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'targetId' => ['type' => AttributeType::FOREIGN_ID],
                    'targetType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ]);

        $t1 = $this->createEntity('Task', 't1');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([
                    ['__ownerId' => 't1', 'id' => 'att1', 'name' => 'doc.pdf'],
                ]);
            });

        $this->loader->processBatch(
            [$t1],
            Params::create()->withSelect(['id', 'linkedDocsIds', 'fallbackChildrenIds']),
        );

        // Derived from foreign => 'target' -> targetId / targetType
        $where1 = $executedQueries[0]->getRaw()['whereClause'];
        $this->assertSame(['t1'], $where1['targetId'] ?? null);
        $this->assertSame('Task', $where1['targetType'] ?? null);

        // Fallback when foreign, foreignKey, foreignType are all unset -> parentId / parentType
        $where2 = $executedQueries[1]->getRaw()['whereClause'];
        $this->assertSame(['t1'], $where2['parentId'] ?? null);
        $this->assertSame('Task', $where2['parentType'] ?? null);
    }

    public function testProcessBatchManyManyOrderBySupportsStringItemsOneElementTuplesAndNonStringExpr(): void
    {
        // Case 1: Array of string items
        $contactRaw = $this->rawDefsMap['Contact'];
        $contactRaw['attributes']['accountsIds']['orderBy'] = ['@relation.createdAt', 'contactRole', 'name'];
        $contactRaw['attributes']['accountsIds']['orderDirection'] = 'DESC';
        $this->rebuildDefs(['Contact' => $contactRaw]);

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([]);
            });

        $this->loader->processBatch(
            [$this->createEntity('Contact', 'c1')],
            Params::create()->withSelect(['id', 'accountsIds']),
        );

        $order1 = $executedQueries[0]->getOrder();
        $this->assertCount(3, $order1);
        $this->assertSame('accountContact.createdAt', $order1[0]->getExpression()->getValue());
        $this->assertSame('DESC', $order1[0]->getDirection());
        $this->assertSame('accountContact.role', $order1[1]->getExpression()->getValue());
        $this->assertSame('DESC', $order1[1]->getDirection());
        $this->assertSame('name', $order1[2]->getExpression()->getValue());
        $this->assertSame('DESC', $order1[2]->getDirection());

        // Case 2: 1-element tuples mixed with 2-element tuples
        $contactRaw['attributes']['accountsIds']['orderBy'] = [
            ['@relation.createdAt'],
            ['name', 'ASC'],
        ];
        $contactRaw['attributes']['accountsIds']['orderDirection'] = 'DESC';
        $this->rebuildDefs(['Contact' => $contactRaw]);

        $this->loader->processBatch(
            [$this->createEntity('Contact', 'c2')],
            Params::create()->withSelect(['id', 'accountsIds']),
        );

        $order2 = $executedQueries[1]->getOrder();
        $this->assertCount(2, $order2);
        $this->assertSame('accountContact.createdAt', $order2[0]->getExpression()->getValue());
        $this->assertSame('DESC', $order2[0]->getDirection());
        $this->assertSame('name', $order2[1]->getExpression()->getValue());
        $this->assertSame('ASC', $order2[1]->getDirection());

        // Case 3: Non-string expr in tuple (e.g. int positional order item) must not TypeError on str_contains
        $contactRaw['attributes']['accountsIds']['orderBy'] = [
            [1, 'ASC'],
            ['@relation.createdAt', 'DESC'],
        ];
        $this->rebuildDefs(['Contact' => $contactRaw]);

        $this->loader->processBatch(
            [$this->createEntity('Contact', 'c3')],
            Params::create()->withSelect(['id', 'accountsIds']),
        );

        $order3 = $executedQueries[2]->getOrder();
        $this->assertCount(2, $order3);
        $this->assertSame('1', $order3[0]->getExpression()->getValue());
        $this->assertSame('ASC', $order3[0]->getDirection());
        $this->assertSame('accountContact.createdAt', $order3[1]->getExpression()->getValue());
        $this->assertSame('DESC', $order3[1]->getDirection());
    }

    public function testProcessBatchManyManyRelationConditionsPreserveBaseKeysAndPrefixRecursivelyForMysqlAndPostgresql(): void
    {
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['relations']['teams']['conditions'] = [
            'entityType' => 'Account',
            'deleted' => true,
            'entityId' => 'spoofed',
            'teamId:' => 'otherCol',
            'OR' => [
                ['role' => 'primary'],
                ['role!=' => 'archived'],
            ],
            'AND' => [
                ['isActive' => true],
                ['team.name!=' => 'Excluded'],
            ],
            'NOT' => [
                'status' => 'disabled',
            ],
            [
                ['scope' => 'global'],
            ],
        ];
        $this->rebuildDefs(['Account' => $accountRaw]);

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([]);
            });

        $this->loader->processBatch(
            [$this->createEntity('Account', 'a1'), $this->createEntity('Account', 'a2')],
            Params::create()->withSelect(['id', 'teamsIds']),
        );

        $select = $executedQueries[0];
        $joinCond = $select->getJoins()[0]->getConditions()?->getRaw();
        $this->assertIsArray($joinCond);

        // Base join keys MUST NOT be overwritten by relationConditions
        $this->assertSame('id', $joinCond['teamId:']);
        $this->assertSame(['a1', 'a2'], $joinCond['entityId']);
        $this->assertFalse($joinCond['deleted']);

        // Verify composed SQL with real MysqlQueryComposer AND PostgresqlQueryComposer
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();

        $mysqlSql = $mysqlComposer->composeSelect($select);
        $this->assertStringContainsString('entityTeam.team_id = team.id', $mysqlSql);
        $this->assertStringContainsString("entityTeam.entity_id IN ('a1','a2')", $mysqlSql);
        $this->assertStringContainsString('entityTeam.deleted = 0', $mysqlSql);
        $this->assertStringContainsString("entityTeam.entity_type = 'Account'", $mysqlSql);
        $this->assertStringContainsString("(entityTeam.role = 'primary' OR entityTeam.role <> 'archived')", $mysqlSql);
        $this->assertStringContainsString("(entityTeam.is_active = 1 AND team.name <> 'Excluded')", $mysqlSql);
        $this->assertStringNotContainsString('entityTeam.team.name', $mysqlSql);
        $this->assertStringContainsString("NOT (entityTeam.status = 'disabled')", $mysqlSql);
        $this->assertStringContainsString("entityTeam.scope = 'global'", $mysqlSql);

        $pgSql = $pgComposer->composeSelect($select);
        $this->assertStringContainsString('"entityTeam"."team_id" = "team"."id"', $pgSql);
        $this->assertStringContainsString('"entityTeam"."entity_id" IN (\'a1\',\'a2\')', $pgSql);
        $this->assertStringContainsString('"entityTeam"."deleted" = false', $pgSql);
        $this->assertStringContainsString('"entityTeam"."entity_type" = \'Account\'', $pgSql);
        $this->assertStringContainsString(
            '("entityTeam"."role" = \'primary\' OR "entityTeam"."role" <> \'archived\')',
            $pgSql,
        );
        $this->assertStringContainsString(
            '("entityTeam"."is_active" = true AND "team"."name" <> \'Excluded\')',
            $pgSql,
        );
        $this->assertStringNotContainsString('"entityTeam"."team"."name"', $pgSql);
        $this->assertStringContainsString('NOT ("entityTeam"."status" = \'disabled\')', $pgSql);
        $this->assertStringContainsString('"entityTeam"."scope" = \'global\'', $pgSql);
    }

    public function testProcessBatchDeepClonesNestedColumnsObjectsAcrossSharedOwnerEntities(): void
    {
        $defs = [
            'attributes' => $this->rawDefsMap['Contact']['attributes'] ?? [],
            'relations' => $this->rawDefsMap['Contact']['relations'] ?? [],
        ];

        $makeSpy = function () use ($defs): CoreEntity {
            $entity = new class ('Contact', $defs) extends CoreEntity {
                public ?\stdClass $receivedColumnsData = null;

                public function setLinkMultipleFieldData(
                    string $field,
                    array $ids,
                    \stdClass $names,
                    ?\stdClass $types = null,
                    ?\stdClass $columnsData = null,
                ): void {
                    $this->receivedColumnsData = $columnsData;

                    parent::setLinkMultipleFieldData($field, $ids, $names, $types, $columnsData);
                }
            };
            $entity->set('id', 'c1');
            $entity->setAsNotNew();
            $entity->setAsFetched();

            return $entity;
        };

        $c1a = $makeSpy();
        $c1b = $makeSpy();

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                [
                    '__ownerId' => 'c1',
                    'id' => 'acc1',
                    'name' => 'Acme',
                    'contactRole' => 'CEO',
                    'contactIsInactive' => 0,
                ],
            ]));

        $this->loader->processBatch(
            [$c1a, $c1b],
            Params::create()->withSelect(['id', 'accountsColumns']),
        );

        $this->assertNotNull($c1a->receivedColumnsData);
        $this->assertNotNull($c1b->receivedColumnsData);
        $this->assertNotSame($c1a->receivedColumnsData, $c1b->receivedColumnsData);
        $this->assertNotSame($c1a->receivedColumnsData->acc1, $c1b->receivedColumnsData->acc1);

        $c1a->receivedColumnsData->acc1->role = 'Mutated';
        $this->assertSame('CEO', $c1b->receivedColumnsData->acc1->role);
        $this->assertSame('CEO', $c1b->get('accountsColumns')->acc1->role);
    }

    public function testProcessBatchSkipsNonStringOrIntOwnerKeyWithoutWarning(): void
    {
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['attributes']['customKey'] = ['type' => AttributeType::FOREIGN_ID, 'notStorable' => true];
        $accountRaw['relations']['teams']['key'] = 'customKey';
        $this->rebuildDefs(['Account' => $accountRaw]);

        $aValid = $this->createEntity('Account', 'a1', extraValues: ['customKey' => 'k1']);
        $aValidInt = $this->createEntity('Account', 'a4', extraValues: ['customKey' => 99]);
        $aBadObj = $this->createEntity('Account', 'a2', extraValues: ['customKey' => (object) ['x' => 1]]);
        $aBadArr = $this->createEntity('Account', 'a3', extraValues: ['customKey' => ['bad']]);

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([
                    ['__ownerId' => 'k1', 'id' => 't1', 'name' => 'Alpha'],
                    ['__ownerId' => 99, 'id' => 't2', 'name' => 'Beta'],
                ]);
            });

        $this->loader->processBatch(
            [$aValid, $aValidInt, $aBadObj, $aBadArr],
            Params::create()->withSelect(['id', 'teamsIds']),
        );

        $joinCond = $executedQueries[0]->getJoins()[0]->getConditions()?->getRaw();
        $this->assertIsArray($joinCond);
        $this->assertSame(['k1', '99'], $joinCond['entityId']);
        $this->assertSame(['t1'], $aValid->get('teamsIds'));
        $this->assertSame(['t2'], $aValidInt->get('teamsIds'));
        $this->assertSame([], $aBadObj->get('teamsIds'));
        $this->assertSame([], $aBadArr->get('teamsIds'));
    }

    public function testProcessBatchManyManyDoesNotDoublePrefixAlreadyQualifiedKeysAndRewritesColonRhsRelationAlias(): void
    {
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['relations']['teams']['conditions'] = [
            'entityType' => 'Account',
            'team.status' => 'Active',
            'entityTeam.customFlag' => true,
            'colA:' => '@relation.colB',
            'LOWER:(@relation.role)' => 'admin',
            'colC: ' => '@relation.colD',
        ];
        $this->rebuildDefs(['Account' => $accountRaw]);

        $a1 = $this->createEntity('Account', 'a1');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([
                    ['__ownerId' => 'a1', 'id' => 't1', 'name' => 'Alpha'],
                ]);
            });

        $this->loader->processBatch(
            [$a1],
            Params::create()->withSelect(['id', 'teamsIds', 'teamsNames']),
        );

        $joinCond = $executedQueries[0]->getJoins()[0]->getConditions()?->getRaw();
        $this->assertIsArray($joinCond);
        $prefixed = $joinCond[0];

        $this->assertArrayHasKey('entityTeam.entityType', $prefixed);
        $this->assertArrayHasKey('team.status', $prefixed);
        $this->assertArrayNotHasKey('entityTeam.team.status', $prefixed);
        $this->assertArrayHasKey('entityTeam.customFlag', $prefixed);
        $this->assertArrayNotHasKey('entityTeam.entityTeam.customFlag', $prefixed);
        $this->assertSame('entityTeam.colB', $prefixed['entityTeam.colA:']);
        $this->assertArrayHasKey('LOWER:(entityTeam.role)', $prefixed);
        $this->assertSame('admin', $prefixed['LOWER:(entityTeam.role)']);
        $this->assertArrayHasKey('entityTeam.colC: ', $prefixed);
        $this->assertSame('entityTeam.colD', $prefixed['entityTeam.colC: ']);
    }

    public function testProcessBatchManyManyRewritesListOrderByFieldAndPreservesListValues(): void
    {
        $contactRaw = $this->rawDefsMap['Contact'];
        $contactRaw['attributes']['accountsIds']['orderBy'] = [
            ['LIST:contactRole:CEO,VP,Staff', 'DESC'],
            ['LIST:name', ['Acme', 'Beta']],
        ];
        $this->rebuildDefs(['Contact' => $contactRaw]);

        $c1 = $this->createEntity('Contact', 'c1');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([
                    ['__ownerId' => 'c1', 'id' => 'a1', 'name' => 'Acme', 'contactRole' => 'CEO', 'contactIsInactive' => 0],
                ]);
            });

        $this->loader->processBatch(
            [$c1],
            Params::create()->withSelect(['id', 'accountsIds', 'accountsNames', 'accountsColumns']),
        );

        $rawOrderBy = $executedQueries[0]->getRaw()['orderBy'] ?? null;
        $this->assertIsArray($rawOrderBy);
        $this->assertCount(2, $rawOrderBy);
        $this->assertSame('LIST:accountContact.role:CEO,VP,Staff', $rawOrderBy[0][0]);
        $this->assertSame('DESC', $rawOrderBy[0][1]);
        $this->assertSame('LIST:name', $rawOrderBy[1][0]);
        $this->assertSame(['Acme', 'Beta'], $rawOrderBy[1][1]);
    }

    public function testProcessBatchPreservesPositionalIntegerOrderBy(): void
    {
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['attributes']['teamsIds']['orderBy'] = [
            [1, 'DESC'],
        ];
        $this->rebuildDefs(['Account' => $accountRaw]);

        $a1 = $this->createEntity('Account', 'a1');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([
                    ['__ownerId' => 'a1', 'id' => 't1', 'name' => 'Alpha'],
                ]);
            });

        $this->loader->processBatch(
            [$a1],
            Params::create()->withSelect(['id', 'teamsIds', 'teamsNames']),
        );

        $rawOrderBy = $executedQueries[0]->getRaw()['orderBy'] ?? null;
        $this->assertIsArray($rawOrderBy);
        $this->assertSame(1, $rawOrderBy[0][0], 'Positional integer orderBy must stay int, not string');
        $this->assertSame('DESC', $rawOrderBy[0][1]);
    }

    public function testProcessBatchHydratesFreshForeignEntityPerRowHonoringCustomGettersWithoutStateLeak(): void
    {
        $contactRaw = $this->rawDefsMap['Contact'];
        $contactRaw['attributes']['accountsTypes'] = [
            'type' => AttributeType::JSON_OBJECT,
            'notStorable' => true,
        ];
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['attributes']['type'] = ['type' => AttributeType::VARCHAR];
        $accountRaw['attributes']['unselectedDefault'] = [
            'type' => AttributeType::VARCHAR,
            'default' => 'SHOULD_NOT_POPULATE',
        ];
        $this->rebuildDefs(['Contact' => $contactRaw, 'Account' => $accountRaw]);

        $accountDefs = [
            'attributes' => $this->rawDefsMap['Account']['attributes'],
            'relations' => $this->rawDefsMap['Account']['relations'],
        ];

        $prototype = new class ('Account', $accountDefs) extends CoreEntity {
            public bool $stickySetterState = false;

            public function setMultiple(array|\stdClass $valueMap): static
            {
                parent::setMultiple($valueMap);

                if (is_array($valueMap) && ($valueMap['contactRole'] ?? null) === 'CEO') {
                    $this->stickySetterState = true;
                }

                return $this;
            }

            public function get(string $attribute): mixed
            {
                if ($attribute === 'name') {
                    $fetchedTag = $this->isNew() ? 'NEW' : ($this->hasFetched('name') ? 'FETCHED' : 'UNFETCHED');
                    $defaultLeak = $this->has('unselectedDefault') ? ':DEFAULT_LEAK' : '';

                    return 'CUSTOM:' . $fetchedTag . $defaultLeak . ':' . (string) $this->getId() . ':' . (string) parent::get('name');
                }

                if ($attribute === 'type') {
                    return strtoupper((string) parent::get('type'));
                }

                if ($attribute === 'contactRole') {
                    $val = parent::get('contactRole');

                    return $this->stickySetterState ? 'LEAKED_OR_CEO:' . (string) $val : $val;
                }

                return parent::get($attribute);
            }
        };

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->expects($this->once())->method('create')->with('Account')->willReturn($prototype);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $entityManager->method('getEntityFactory')->willReturn($entityFactory);
        $entityManager->expects($this->never())->method('getNewEntity');

        $loader = new ListLoader($this->ormDefs, $entityManager);
        $c1 = $this->createEntity('Contact', 'c1');

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                ['__ownerId' => 'c1', 'id' => 'a1', 'name' => 'Acme', 'type' => 'customer', 'contactRole' => 'CEO', 'contactIsInactive' => 0],
                ['__ownerId' => 'c1', 'id' => 'a2', 'name' => 'Beta', 'type' => 'partner', 'contactRole' => 'Staff', 'contactIsInactive' => 1],
            ]));

        $loader->processBatch(
            [$c1],
            Params::create()->withSelect(['id', 'accountsIds', 'accountsNames', 'accountsTypes', 'accountsColumns']),
        );

        $this->assertSame(['a1', 'a2'], $c1->get('accountsIds'));
        $this->assertSame('CUSTOM:FETCHED:a1:Acme', $c1->get('accountsNames')->a1);
        $this->assertSame('CUSTOM:FETCHED:a2:Beta', $c1->get('accountsNames')->a2);
        $this->assertSame('CUSTOMER', $c1->get('accountsTypes')->a1);
        $this->assertSame('PARTNER', $c1->get('accountsTypes')->a2);
        $this->assertSame('LEAKED_OR_CEO:CEO', $c1->get('accountsColumns')->a1->role);
        $this->assertSame('Staff', $c1->get('accountsColumns')->a2->role, 'Row 1 entity state must NOT leak into Row 2');
        $this->assertFalse($c1->get('accountsColumns')->a1->isInactive);
        $this->assertTrue($c1->get('accountsColumns')->a2->isInactive);
    }

    public function testProcessBatchHasManyResolvesEmptyForeignNameAndCustomInverseBelongsToKey(): void
    {
        // Case A: empty foreign string -> falls back to lcfirst($entityType) . 'Id', NOT 'Id'
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['relations']['opportunities']['foreign'] = '';
        $this->rebuildDefs(['Account' => $accountRaw]);

        $a1 = $this->createEntity('Account', 'a1');
        $queries = [];

        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$queries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $queries[] = $query;

                return $this->createStatement([]);
            });

        $this->loader->processBatch([$a1], Params::create()->withSelect(['id', 'opportunitiesIds']));

        $whereA = $queries[0]->getWhere()?->getRaw() ?? [];
        $this->assertSame(['a1'], $whereA['accountId'] ?? null);
        $this->assertArrayNotHasKey('Id', $whereA);

        // Case B: HAS_MANY pointing to inverse BELONGS_TO with custom 'key'
        $accountRaw['relations']['opportunities']['foreign'] = 'parentAccount';
        $oppRaw = $this->rawDefsMap['Opportunity'];
        $oppRaw['attributes']['customParentAccId'] = ['type' => AttributeType::FOREIGN_ID];
        $oppRaw['relations']['parentAccount'] = [
            'type' => RelationType::BELONGS_TO,
            'entity' => 'Account',
            'key' => 'customParentAccId',
        ];
        $this->rebuildDefs(['Account' => $accountRaw, 'Opportunity' => $oppRaw]);

        $a2 = $this->createEntity('Account', 'a2');
        $this->loader->processBatch([$a2], Params::create()->withSelect(['id', 'opportunitiesIds']));

        $whereB = $queries[1]->getWhere()?->getRaw() ?? [];
        $this->assertSame(['a2'], $whereB['customParentAccId'] ?? null);
        $this->assertArrayNotHasKey('parentAccountId', $whereB);
    }

    public function testProcessBatchNormalizesBooleanOrderDirectionAcrossAttributeAndRelationDefs(): void
    {
        // Case A: legacy boolean orderDirection=true (DESC) on attribute defs
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['attributes']['teamsIds']['orderBy'] = 'name';
        $accountRaw['attributes']['teamsIds']['orderDirection'] = true;
        $this->rebuildDefs(['Account' => $accountRaw]);

        $queries = [];
        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$queries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $queries[] = $query;

                return $this->createStatement([]);
            });

        $a1 = $this->createEntity('Account', 'a1');
        $this->loader->processBatch([$a1], Params::create()->withSelect(['id', 'teamsIds']));
        $this->assertSame('DESC', $queries[0]->getOrder()[0]->getDirection());

        // Case B: legacy boolean order=true (DESC) on relation defs
        unset($accountRaw['attributes']['teamsIds']['orderBy'], $accountRaw['attributes']['teamsIds']['orderDirection']);
        $accountRaw['relations']['teams']['orderBy'] = 'name';
        $accountRaw['relations']['teams']['order'] = true;
        $this->rebuildDefs(['Account' => $accountRaw]);

        $a2 = $this->createEntity('Account', 'a2');
        $this->loader->processBatch([$a2], Params::create()->withSelect(['id', 'teamsIds']));
        $this->assertSame('DESC', $queries[1]->getOrder()[0]->getDirection());
    }

    public function testProcessBatchCoercesRawPdoColumnTypesIdenticallyToBaseMapper(): void
    {
        $contactRaw = $this->rawDefsMap['Contact'];
        $contactRaw['fields']['accounts']['columns'] = [
            'role' => 'contactRole',
            'isInactive' => 'contactIsInactive',
            'rank' => 'contactRank',
            'score' => 'contactScore',
            'tags' => 'contactTags',
            'meta' => 'contactMeta',
        ];
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['attributes']['contactRank'] = ['type' => AttributeType::INT, 'notStorable' => true];
        $accountRaw['attributes']['contactScore'] = ['type' => AttributeType::FLOAT, 'notStorable' => true];
        $accountRaw['attributes']['contactTags'] = ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true];
        $accountRaw['attributes']['contactMeta'] = ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true];
        $accountRaw['relations']['contacts']['columnAttributeMap'] = [
            'role' => 'contactRole',
            'isInactive' => 'contactIsInactive',
            'rank' => 'contactRank',
            'score' => 'contactScore',
            'tags' => 'contactTags',
            'meta' => 'contactMeta',
        ];
        $this->rebuildDefs(['Contact' => $contactRaw, 'Account' => $accountRaw]);

        $c1 = $this->createEntity('Contact', 'c1');

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                [
                    '__ownerId' => 'c1',
                    'id' => 'a1',
                    'name' => 'MariaDbStrings',
                    'contactRole' => 'CEO',
                    'contactIsInactive' => '1',
                    'contactRank' => '42',
                    'contactScore' => '3.14',
                    'contactTags' => '["vip","tier1"]',
                    'contactMeta' => '{"region":"APAC"}',
                ],
                [
                    '__ownerId' => 'c1',
                    'id' => 'a2',
                    'name' => 'PgNativeTypes',
                    'contactRole' => 'Staff',
                    'contactIsInactive' => false,
                    'contactRank' => 7,
                    'contactScore' => 2.5,
                    'contactTags' => '[]',
                    'contactMeta' => null,
                ],
            ]));

        $this->loader->processBatch(
            [$c1],
            Params::create()->withSelect(['id', 'accountsIds', 'accountsNames', 'accountsColumns']),
        );

        $cols = $c1->get('accountsColumns');
        $this->assertTrue($cols->a1->isInactive);
        $this->assertSame(42, $cols->a1->rank);
        $this->assertSame(3.14, $cols->a1->score);
        $this->assertSame(['vip', 'tier1'], $cols->a1->tags);
        $this->assertEquals((object) ['region' => 'APAC'], $cols->a1->meta);

        $this->assertFalse($cols->a2->isInactive);
        $this->assertSame(7, $cols->a2->rank);
        $this->assertSame(2.5, $cols->a2->score);
        $this->assertSame([], $cols->a2->tags);
        $this->assertNull($cols->a2->meta);
    }

    public function testProcessBatchPrefixRelationConditionsHandlesWhitespaceDisambiguatedLogicalKeysExpressionAndArrayValues(): void
    {
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['relations']['teams']['conditions'] = [
            'entityType' => 'Account',
            'OR' => [
                ['role' => 'primary'],
                ['role' => 'lead'],
            ],
            'OR ' => [
                ['scope' => 'global'],
                ['@relation.scope' => 'regional'],
            ],
            'AND ' => [
                ['isActive' => true],
                ['team.name!=' => 'Excluded'],
            ],
            'NOT ' => [
                'status' => 'disabled',
            ],
            'colA' => Expression::column('@relation.colB'),
            'teamId=s' => [
                'from' => 'Team',
                'select' => ['id'],
                'whereClause' => [
                    'id:' => '@relation.teamId',
                ],
            ],
        ];
        $this->rebuildDefs(['Account' => $accountRaw]);

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([]);
            });

        $this->loader->processBatch(
            [$this->createEntity('Account', 'a1')],
            Params::create()->withSelect(['id', 'teamsIds']),
        );

        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();

        $mysqlSql = $mysqlComposer->composeSelect($executedQueries[0]);
        $pgSql = $pgComposer->composeSelect($executedQueries[0]);

        $this->assertStringContainsString("(entityTeam.role = 'primary' OR entityTeam.role = 'lead')", $mysqlSql);
        $this->assertStringContainsString("(entityTeam.scope = 'global' OR entityTeam.scope = 'regional')", $mysqlSql);
        $this->assertStringContainsString("(entityTeam.is_active = 1 AND team.name <> 'Excluded')", $mysqlSql);
        $this->assertStringContainsString("NOT (entityTeam.status = 'disabled')", $mysqlSql);
        $this->assertStringContainsString('entityTeam.col_a = entityTeam.col_b', $mysqlSql);
        $this->assertStringContainsString('team.id = entityTeam.team_id', $mysqlSql);
        $this->assertStringNotContainsString('entityTeam.OR', $mysqlSql);
        $this->assertStringNotContainsString('entityTeam.o_r', $mysqlSql);
        $this->assertStringNotContainsString('entityTeam.a_n_d', $mysqlSql);
        $this->assertStringNotContainsString('entityTeam.n_o_t', $mysqlSql);
        $this->assertStringNotContainsString('@relation.', $mysqlSql);

        $this->assertStringContainsString('("entityTeam"."role" = \'primary\' OR "entityTeam"."role" = \'lead\')', $pgSql);
        $this->assertStringContainsString('("entityTeam"."scope" = \'global\' OR "entityTeam"."scope" = \'regional\')', $pgSql);
        $this->assertStringContainsString('("entityTeam"."is_active" = true AND "team"."name" <> \'Excluded\')', $pgSql);
        $this->assertStringContainsString('NOT ("entityTeam"."status" = \'disabled\')', $pgSql);
        $this->assertStringContainsString('"entityTeam"."col_a" = "entityTeam"."col_b"', $pgSql);
        $this->assertStringContainsString('"team"."id" = "entityTeam"."team_id"', $pgSql);
        $this->assertStringNotContainsString('"entityTeam"."OR"', $pgSql);
        $this->assertStringNotContainsString('"entityTeam"."o_r"', $pgSql);
        $this->assertStringNotContainsString('"entityTeam"."a_n_d"', $pgSql);
        $this->assertStringNotContainsString('"entityTeam"."n_o_t"', $pgSql);
        $this->assertStringNotContainsString('@relation.', $pgSql);
    }

    public function testProcessBatchFallsBackPerEntityWhenForeignNameIsPhpComputedNotStorable(): void
    {
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['fields']['phpNamedItems'] = ['type' => FieldType::LINK_MULTIPLE];
        $accountRaw['attributes']['phpNamedItemsIds'] = [
            'type' => AttributeType::JSON_ARRAY,
            'notStorable' => true,
            AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
        ];
        $accountRaw['attributes']['phpNamedItemsNames'] = [
            'type' => AttributeType::JSON_OBJECT,
            'notStorable' => true,
        ];
        $accountRaw['relations']['phpNamedItems'] = [
            'type' => RelationType::HAS_MANY,
            'entity' => 'PhpNamedItem',
            'foreignKey' => 'accountId',
        ];

        $this->rebuildDefs([
            'Account' => $accountRaw,
            'PhpNamedItem' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'name' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ]);

        $defs = [
            'attributes' => $this->rawDefsMap['Account']['attributes'],
            'relations' => $this->rawDefsMap['Account']['relations'],
        ];

        $spy = new class ('Account', $defs) extends CoreEntity {
            /** @var string[] */
            public array $fallbackFields = [];

            public function loadLinkMultipleField(string $field, ?array $columns = null): void
            {
                $this->fallbackFields[] = $field;
            }
        };
        $spy->set('id', 'a1');
        $spy->setAsNotNew();

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([$spy], Params::create()->withSelect(['id', 'phpNamedItemsIds', 'phpNamedItemsNames']));

        $this->assertSame(['phpNamedItems'], $spy->fallbackFields);
    }

    public function testProcessBatchFallsBackPerEntityWhenNonMiddleTableColumnIsPhpComputedNotStorable(): void
    {
        $contactRaw = $this->rawDefsMap['Contact'];
        $contactRaw['fields']['accounts']['columns']['computedLabel'] = 'virtualLabel';

        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['attributes']['virtualLabel'] = [
            'type' => AttributeType::VARCHAR,
            'notStorable' => true,
        ];

        $this->rebuildDefs([
            'Contact' => $contactRaw,
            'Account' => $accountRaw,
        ]);

        $defs = [
            'attributes' => $this->rawDefsMap['Contact']['attributes'],
            'relations' => $this->rawDefsMap['Contact']['relations'],
        ];

        $spy = new class ('Contact', $defs) extends CoreEntity {
            /** @var string[] */
            public array $fallbackFields = [];

            public function loadLinkMultipleField(string $field, ?array $columns = null): void
            {
                $this->fallbackFields[] = $field;
            }
        };
        $spy->set('id', 'c1');
        $spy->setAsNotNew();

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([$spy], Params::create()->withSelect(['id', 'accountsColumns']));

        $this->assertSame(['accounts'], $spy->fallbackFields);
    }

    public function testProcessBatchStaysBatchedForSqlSelectForeignAndRelationNotStorableNameAndColumns(): void
    {
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['fields']['sqlNamedItems'] = [
            'type' => FieldType::LINK_MULTIPLE,
            'columns' => [
                'foreignLabel' => 'parentLabel',
                'sqlTag' => 'computedTag',
            ],
        ];
        $accountRaw['attributes']['sqlNamedItemsIds'] = [
            'type' => AttributeType::JSON_ARRAY,
            'notStorable' => true,
            AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
        ];
        $accountRaw['attributes']['sqlNamedItemsNames'] = [
            'type' => AttributeType::JSON_OBJECT,
            'notStorable' => true,
        ];
        $accountRaw['attributes']['sqlNamedItemsColumns'] = [
            'type' => AttributeType::JSON_OBJECT,
            'notStorable' => true,
        ];
        $accountRaw['relations']['sqlNamedItems'] = [
            'type' => RelationType::HAS_MANY,
            'entity' => 'SqlNamedItem',
            'foreignKey' => 'accountId',
        ];

        $this->rebuildDefs([
            'Account' => $accountRaw,
            'SqlNamedItem' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'name' => [
                        'type' => AttributeType::VARCHAR,
                        'notStorable' => true,
                        'select' => ['select' => "CONCAT:(firstName, ' ', lastName)"],
                    ],
                    'parentLabel' => [
                        'type' => Entity::FOREIGN,
                        'notStorable' => true,
                        'relation' => 'account',
                        'foreign' => 'name',
                    ],
                    'computedTag' => [
                        'type' => AttributeType::VARCHAR,
                        'notStorable' => true,
                        'select' => ['select' => "UPPER:(tag)"],
                    ],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ]);

        $a1 = $this->createEntity('Account', 'a1');

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                [
                    '__ownerId' => 'a1',
                    'id' => 'item1',
                    'name' => 'Grace Hopper',
                    'parentLabel' => 'Acme',
                    'computedTag' => 'VIP',
                ],
            ]));

        $this->loader->processBatch(
            [$a1],
            Params::create()->withSelect(['id', 'sqlNamedItemsIds', 'sqlNamedItemsNames', 'sqlNamedItemsColumns']),
        );

        $this->assertSame(['item1'], $a1->get('sqlNamedItemsIds'));
        $this->assertSame('Grace Hopper', $a1->get('sqlNamedItemsNames')->item1);
        $this->assertSame('Acme', $a1->get('sqlNamedItemsColumns')->item1->foreignLabel);
        $this->assertSame('VIP', $a1->get('sqlNamedItemsColumns')->item1->sqlTag);
    }

    public function testProcessBatchHydratesMariaDbRawPdoScalarAndJsonColumnTypesToStrictPhpTypes(): void
    {
        $contactRaw = $this->rawDefsMap['Contact'];
        $contactRaw['fields']['accounts']['columns'] = [
            'isInactive' => 'contactIsInactive',
            'count' => 'contactCount',
            'ratio' => 'contactRatio',
            'tags' => 'contactTags',
            'meta' => 'contactMeta',
            'undeclaredCol' => 'nonExistentForeignAttr',
        ];
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['attributes']['contactCount'] = ['type' => AttributeType::INT, 'notStorable' => true];
        $accountRaw['attributes']['contactRatio'] = ['type' => AttributeType::FLOAT, 'notStorable' => true];
        $accountRaw['attributes']['contactTags'] = ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true];
        $accountRaw['attributes']['contactMeta'] = ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true];
        $accountRaw['relations']['contacts']['columnAttributeMap'] = [
            'isInactive' => 'contactIsInactive',
            'count' => 'contactCount',
            'ratio' => 'contactRatio',
            'tags' => 'contactTags',
            'meta' => 'contactMeta',
        ];
        $this->rebuildDefs(['Contact' => $contactRaw, 'Account' => $accountRaw]);

        $c1 = $this->createEntity('Contact', 'c1');

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                [
                    '__ownerId' => 'c1',
                    'id' => 'a1',
                    'name' => 'RowOne',
                    'contactIsInactive' => '1',
                    'contactCount' => '42',
                    'contactRatio' => '3.14',
                    'contactTags' => '["a"]',
                    'contactMeta' => '{"k":"v"}',
                ],
                [
                    '__ownerId' => 'c1',
                    'id' => 'a2',
                    'name' => 'RowTwo',
                    'contactIsInactive' => '0',
                    'contactCount' => 0,
                    'contactRatio' => '0.0',
                    'contactTags' => '["b","c"]',
                    'contactMeta' => '{"x":1}',
                ],
            ]));

        $this->loader->processBatch(
            [$c1],
            Params::create()->withSelect(['id', 'accountsColumns']),
        );

        $cols = $c1->get('accountsColumns');

        $this->assertTrue($cols->a1->isInactive);
        $this->assertSame(42, $cols->a1->count);
        $this->assertSame(3.14, $cols->a1->ratio);
        $this->assertSame(['a'], $cols->a1->tags);
        $this->assertInstanceOf(\stdClass::class, $cols->a1->meta);
        $this->assertSame('v', $cols->a1->meta->k);
        $this->assertObjectNotHasProperty('undeclaredCol', $cols->a1);

        $this->assertFalse($cols->a2->isInactive);
        $this->assertSame(0, $cols->a2->count);
        $this->assertSame(0.0, $cols->a2->ratio);
        $this->assertSame(['b', 'c'], $cols->a2->tags);
        $this->assertInstanceOf(\stdClass::class, $cols->a2->meta);
        $this->assertSame(1, $cols->a2->meta->x);
    }

    public function testProcessBatchFallsBackPerEntityForNonForeignNotStorableAttributeWithRelationParam(): void
    {
        // Standard EspoCRM virtual attributes like parentName (varchar, notStorable: true, relation: 'parent')
        // are NOT SQL-selectable by BaseQueryComposer -> must fall back per entity instead of returning null.
        $contactRaw = $this->rawDefsMap['Contact'];
        $contactRaw['fields']['accounts']['columns'] = ['virtualRel' => 'parentLabel'];
        $accountRaw = $this->rawDefsMap['Account'];
        $accountRaw['attributes']['parentLabel'] = [
            'type' => AttributeType::VARCHAR,
            'notStorable' => true,
            'relation' => 'parent',
        ];
        $this->rebuildDefs(['Contact' => $contactRaw, 'Account' => $accountRaw]);

        $c1 = new class ('Contact', $this->rawDefsMap['Contact']) extends \Espo\Core\ORM\Entity {
            /** @var string[] */
            public array $loadedFields = [];

            public function loadLinkMultipleField(string $field, ?array $columns = null): void
            {
                $this->loadedFields[] = $field;
            }
        };
        $c1->set('id', 'c1');
        $c1->setAsNotNew();
        $c1->setAsFetched();

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([$c1], Params::create()->withSelect(['id', 'accountsColumns']));

        $this->assertSame(['accounts'], $c1->loadedFields);
    }

    public function testLoadFieldForEntitiesBatchLoadsNoLoadFieldInSingleQuery(): void
    {
        $noteRaw = [
            'fields' => [
                'users' => [
                    'type' => FieldType::LINK_MULTIPLE,
                    'noLoad' => true,
                ],
            ],
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'usersIds' => [
                    'type' => AttributeType::JSON_ARRAY,
                    'notStorable' => true,
                    AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                ],
                'usersNames' => [
                    'type' => AttributeType::JSON_OBJECT,
                    'notStorable' => true,
                ],
            ],
            'relations' => [
                'users' => [
                    'type' => RelationType::MANY_MANY,
                    'entity' => 'Team',
                    'relationName' => 'noteUser',
                    'midKeys' => ['noteId', 'userId'],
                ],
            ],
        ];
        $this->rebuildDefs(['Note' => $noteRaw]);

        $n1 = $this->createEntity('Note', 'n1');
        $n2 = $this->createEntity('Note', 'n2');

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                ['__ownerId' => 'n1', 'id' => 'u1', 'name' => 'Alice'],
                ['__ownerId' => 'n1', 'id' => 'u2', 'name' => 'Bob'],
            ]));

        $this->loader->loadFieldForEntities('Note', [$n1, $n2], 'users');

        $this->assertSame(['u1', 'u2'], $n1->get('usersIds'));
        $this->assertSame('Alice', $n1->get('usersNames')->u1);
        $this->assertSame('Bob', $n1->get('usersNames')->u2);
        $this->assertSame(['u1', 'u2'], $n1->getFetched('usersIds'));

        $this->assertSame([], $n2->get('usersIds'));
        $this->assertEquals((object) [], $n2->get('usersNames'));
        $this->assertSame([], $n2->getFetched('usersIds'));
    }

    public function testLoadFieldForEntitiesEmptyListExecutesNoQueries(): void
    {
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->loadFieldForEntities('Account', [], 'teams');
    }

    public function testLoadFieldForEntitiesFallsBackPerEntityWhenEntityMissingInDefs(): void
    {
        $entity = new class ('UnknownType', ['attributes' => ['id' => ['type' => AttributeType::ID]]]) extends CoreEntity {
            /** @var string[] */
            public array $loadedFields = [];

            public function loadLinkMultipleField(string $field, ?array $columns = null): void
            {
                $this->loadedFields[] = $field;
            }
        };
        $entity->set('id', 'x1');

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->loadFieldForEntities('UnknownType', [$entity], 'teams');

        $this->assertSame(['teams'], $entity->loadedFields);
    }
}
