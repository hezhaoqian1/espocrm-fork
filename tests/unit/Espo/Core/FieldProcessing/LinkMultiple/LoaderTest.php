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
use Espo\Core\FieldProcessing\LinkMultiple\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\Defs\AttributeParam;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\ORM\Type\FieldType;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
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

class LoaderTest extends TestCase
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
    private Loader $loader;

    protected function setUp(): void
    {
        $this->rawDefsMap = [
            'Account' => [
                'fields' => [
                    'teams' => ['type' => FieldType::LINK_MULTIPLE],
                    'hiddenLinks' => ['type' => FieldType::LINK_MULTIPLE, 'noLoad' => true],
                    'virtualLinks' => ['type' => FieldType::LINK_MULTIPLE, 'notStorable' => true],
                    'missingRel' => ['type' => FieldType::LINK_MULTIPLE],
                    'opportunities' => ['type' => FieldType::LINK_MULTIPLE],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'teamsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'teamsNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'opportunitiesIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'opportunitiesNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'contactRole' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'contactIsInactive' => ['type' => AttributeType::BOOL, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'teams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                        'midKeys' => ['entityId', 'teamId'],
                        'conditions' => ['entityType' => 'Account'],
                    ],
                    'hiddenLinks' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                        'midKeys' => ['entityId', 'teamId'],
                    ],
                    'virtualLinks' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                        'midKeys' => ['entityId', 'teamId'],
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
                    'accountsNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'accountsColumns' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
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
                    'attachments' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
                    'assignedUsers' => ['type' => FieldType::LINK_MULTIPLE],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'attachmentsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'attachmentsNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'attachmentsTypes' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'assignedUsersIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'assignedUsersNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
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
                    'assignedUsers' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'User',
                        'relationName' => 'entityUser',
                        'midKeys' => ['entityId', 'userId'],
                        'conditions' => ['entityType' => 'Task'],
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
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'User' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'userName' => ['type' => AttributeType::VARCHAR],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'name' => [
                        'type' => AttributeType::VARCHAR,
                        'notStorable' => true,
                        'select' => [
                            'select' => "NULLIF:(TRIM:(CONCAT:(IFNULL:(firstName, ''), ' ', IFNULL:(lastName, ''))), '')",
                        ],
                        'dependeeAttributeList' => ['userName'],
                    ],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'ExoticOwner' => [
                'fields' => [
                    'exotic' => ['type' => FieldType::LINK_MULTIPLE],
                    'phpComputed' => ['type' => FieldType::LINK_MULTIPLE],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'exoticIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'exoticNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'phpComputedIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'phpComputedNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                ],
                'relations' => [
                    'exotic' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => 'Team',
                    ],
                    'phpComputed' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'PhpComputedForeign',
                        'relationName' => 'exoticPhpComputed',
                        'midKeys' => ['ownerId', 'foreignId'],
                    ],
                ],
            ],
            'PhpComputedForeign' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ];

        $this->rebuildDefs([]);
    }

    /**
     * @param array<string, array<string, mixed>> $overrides
     */
    private function rebuildDefs(array $overrides): void
    {
        foreach ($overrides as $type => $raw) {
            $this->rawDefsMap[$type] = $raw;
        }

        $this->defsMap = [];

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
            fn (string $type): CoreEntity => $type === User::ENTITY_TYPE
                ? new User(
                    User::ENTITY_TYPE,
                    ['attributes' => $this->rawDefsMap[User::ENTITY_TYPE]['attributes']],
                    $this->createMock(EntityManager::class),
                    $this->createMock(OrmHelper::class),
                )
                : $this->createEntity($type, null, isNew: false)
        );

        $this->entityManager = $this->createMock(EntityManager::class);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $this->entityManager->method('getEntityFactory')->willReturn($entityFactory);

        $this->loader = new Loader($this->ormDefs, $this->entityManager);
    }

    private function createEntity(string $entityType, mixed $id = null, bool $isNew = false): CoreEntity
    {
        $defs = [
            'attributes' => $this->rawDefsMap[$entityType]['attributes'] ?? [],
            'relations' => $this->rawDefsMap[$entityType]['relations'] ?? [],
        ];

        $entity = new CoreEntity($entityType, $defs);

        if ($id !== null) {
            $entity->set('id', $id);
        }

        if (!$isNew && $id !== null) {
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

        return $stmt;
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer}
     */
    private function createQueryComposers(): array
    {
        $rawDefs = $this->rawDefsMap;
        $rawDefs['EntityTeam'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'entityId' => ['type' => AttributeType::FOREIGN_ID],
                'teamId' => ['type' => AttributeType::FOREIGN_ID],
                'entityType' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];
        $rawDefs['AccountContact'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'contactId' => ['type' => AttributeType::FOREIGN_ID],
                'role' => ['type' => AttributeType::VARCHAR],
                'isInactive' => ['type' => AttributeType::BOOL],
                'createdAt' => ['type' => AttributeType::DATETIME],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];
        $rawDefs['EntityUser'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'entityId' => ['type' => AttributeType::FOREIGN_ID],
                'userId' => ['type' => AttributeType::FOREIGN_ID],
                'entityType' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($rawDefs);
        $ormMetadata = new OrmMetadata($metadataDataProvider);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            fn (string $value): string => "'" . str_replace("'", "\\'", $value) . "'"
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $type): CoreEntity => new CoreEntity($type, [
                'attributes' => $rawDefs[$type]['attributes'] ?? [],
                'relations' => $rawDefs[$type]['relations'] ?? [],
            ])
        );

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata),
        ];
    }

    public function testImplementsBatchLoader(): void
    {
        $this->assertInstanceOf(BatchLoader::class, $this->loader);
    }

    public function testConstructorIsBackwardCompatibleAndFallsBackWhenNoEntityManager(): void
    {
        $legacyLoader = new Loader($this->ormDefs);

        $spy = new class ('Account', $this->rawDefsMap['Account']) extends CoreEntity {
            /** @var string[] */
            public array $loadedFields = [];

            public function loadLinkMultipleField(string $field, ?array $columns = null): void
            {
                $this->loadedFields[] = $field;
            }
        };
        $spy->set('id', 'a1');

        $legacyLoader->processBatch([$spy], Params::create());

        $this->assertSame(['teams', 'opportunities'], $spy->loadedFields);
    }

    public function testProcessBatchEmptyListAndNonCoreEntityDoNotQuery(): void
    {
        $nonCore = new BaseEntity('Account', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $nonCore->set('id', 'a1');

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([], Params::create());
        $this->loader->processBatch([$nonCore], Params::create());
    }

    public function testProcessBatchLoadsAllLoadableFieldsRegardlessOfParamsSelectAndReloadsPrePopulated(): void
    {
        $a1 = $this->createEntity('Account', 'a1');
        $a1->set('teamsIds', ['stale']);
        $a1->set('teamsNames', (object) ['stale' => 'Stale']);
        $a2 = $this->createEntity('Account', 'a2');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        // 2 loadable fields on Account: teams (MANY_MANY) and opportunities (HAS_MANY).
        // hiddenLinks (noLoad), virtualLinks (notStorable), missingRel (no relation) are skipped.
        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                if ($query->getFrom() === 'Team') {
                    return $this->createStatement([
                        ['__ownerId' => 'a1', 'id' => 't1', 'name' => 'Alpha'],
                        ['__ownerId' => 'a2', 'id' => 't2', 'name' => 'Beta'],
                    ]);
                }

                return $this->createStatement([
                    ['__ownerId' => 'a1', 'id' => 'opp1', 'name' => 'Deal 1'],
                ]);
            });

        // Empty select / restricted select MUST NOT stop ReadLoadProcessor LinkMultiple\Loader!
        $this->loader->processBatch([$a1, $a2], Params::create()->withSelect(['id']));

        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();

        $mysqlTeams = $mysqlComposer->composeSelect($executedQueries[0]);
        $pgTeams = $pgComposer->composeSelect($executedQueries[0]);
        $this->assertStringContainsString('FROM `team` AS `team`', $mysqlTeams);
        $this->assertStringContainsString('JOIN `entity_team` AS `entityTeam`', $mysqlTeams);
        $this->assertStringContainsString('entityTeam.deleted = 0', $mysqlTeams);
        $this->assertStringContainsString('team.deleted = 0', $mysqlTeams);
        $this->assertStringContainsString('FROM "team" AS "team"', $pgTeams);
        $this->assertStringContainsString('JOIN "entity_team" AS "entityTeam"', $pgTeams);
        $this->assertStringContainsString('"entityTeam"."deleted" = false', $pgTeams);
        $this->assertStringContainsString('"team"."deleted" = false', $pgTeams);

        $mysqlOpps = $mysqlComposer->composeSelect($executedQueries[1]);
        $pgOpps = $pgComposer->composeSelect($executedQueries[1]);
        $this->assertStringContainsString('FROM `opportunity` AS `opportunity`', $mysqlOpps);
        $this->assertStringContainsString('opportunity.deleted = 0', $mysqlOpps);
        $this->assertStringContainsString('FROM "opportunity" AS "opportunity"', $pgOpps);
        $this->assertStringContainsString('"opportunity"."deleted" = false', $pgOpps);

        $this->assertSame(['t1'], $a1->get('teamsIds'));
        $this->assertEquals((object) ['t1' => 'Alpha'], $a1->get('teamsNames'));
        $this->assertSame(['opp1'], $a1->get('opportunitiesIds'));
        $this->assertEquals((object) ['opp1' => 'Deal 1'], $a1->get('opportunitiesNames'));

        $this->assertSame(['t2'], $a2->get('teamsIds'));
        $this->assertSame([], $a2->get('opportunitiesIds'));
    }

    public function testProcessBatchManyManyColumnsPgBooleansHasChildrenTypesAndUserDependeeName(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');
        $t1 = $this->createEntity('Task', 't1');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        // Contact.accounts (MANY_MANY + columns + @relation orderBy), Task.attachments (HAS_CHILDREN + types), Task.assignedUsers (MANY_MANY -> User with userName fallback)
        $this->queryExecutor
            ->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                if ($query->getFrom() === 'Account') {
                    return $this->createStatement([
                        [
                            '__ownerId' => 'c1',
                            'id' => 'acc1',
                            'name' => 'Acme',
                            'contactRole' => 'CEO',
                            'contactIsInactive' => 'f',
                        ],
                        [
                            '__ownerId' => 'c1',
                            'id' => 'acc2',
                            'name' => 'OldCo',
                            'contactRole' => 'Advisor',
                            'contactIsInactive' => 't',
                        ],
                    ]);
                }

                if ($query->getFrom() === 'Attachment') {
                    return $this->createStatement([
                        [
                            '__ownerId' => 't1',
                            'id' => 'att1',
                            'name' => 'spec.pdf',
                            'type' => 'application/pdf',
                        ],
                    ]);
                }

                return $this->createStatement([
                    [
                        '__ownerId' => 't1',
                        'id' => 'u1',
                        'name' => null,
                        'userName' => 'admin',
                    ],
                ]);
            });

        $this->loader->processBatch([$c1, $c2, $t1], Params::create());

        // Verify PG stringified booleans ('t'/'f') in linkMultiple columns!
        $cols1 = $c1->get('accountsColumns');
        $this->assertSame('CEO', $cols1->acc1->role);
        $this->assertFalse($cols1->acc1->isInactive);
        $this->assertSame('Advisor', $cols1->acc2->role);
        $this->assertTrue($cols1->acc2->isInactive);
        $this->assertSame([], $c2->get('accountsIds'));
        $this->assertEquals((object) [], $c2->get('accountsColumns'));

        // Verify HAS_CHILDREN types + conditions
        $this->assertSame(['att1'], $t1->get('attachmentsIds'));
        $this->assertEquals((object) ['att1' => 'spec.pdf'], $t1->get('attachmentsNames'));
        $this->assertEquals((object) ['att1' => 'application/pdf'], $t1->get('attachmentsTypes'));

        // Verify User dependeeAttributeList (userName fallback when name is null)
        $this->assertSame(['u1'], $t1->get('assignedUsersIds'));
        $this->assertEquals((object) ['u1' => 'admin'], $t1->get('assignedUsersNames'));

        // Verify ALL 3 queries compose cleanly on BOTH MySQL and PostgreSQL
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();

        foreach ($executedQueries as $query) {
            $mysqlSql = $mysqlComposer->composeSelect($query);
            $pgSql = $pgComposer->composeSelect($query);
            $this->assertNotEmpty($mysqlSql);
            $this->assertNotEmpty($pgSql);
        }
    }

    public function testProcessBatchPreservesNumericStringIdsZeroLeadingZerosAndSkipsInvalidIds(): void
    {
        $c0 = $this->createEntity('Contact', '0');
        $c01 = $this->createEntity('Contact', '01');
        $c1 = $this->createEntity('Contact', '1');
        $cNoId = $this->createEntity('Contact', null);
        $cEmpty = $this->createEntity('Contact', '');

        $capturedIds = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedIds): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedIds = $query->getJoins()[0]->getConditions()?->getRaw()['contactId'] ?? [];

                return $this->createStatement([
                    ['__ownerId' => '0', 'id' => 'acc0', 'name' => 'Zero', 'contactRole' => 'R0', 'contactIsInactive' => 'f'],
                    ['__ownerId' => '01', 'id' => 'acc01', 'name' => 'ZeroOne', 'contactRole' => 'R01', 'contactIsInactive' => 'f'],
                    ['__ownerId' => '1', 'id' => 'acc1', 'name' => 'One', 'contactRole' => 'R1', 'contactIsInactive' => 'f'],
                ]);
            });

        $this->loader->processBatch([$c0, $c01, $c1, $cNoId, $cEmpty], Params::create());

        $this->assertSame(['0', '01', '1'], $capturedIds);
        $this->assertSame(['acc0'], $c0->get('accountsIds'));
        $this->assertSame(['acc01'], $c01->get('accountsIds'));
        $this->assertSame(['acc1'], $c1->get('accountsIds'));
        $this->assertFalse($cNoId->has('accountsIds'));
        $this->assertFalse($cEmpty->has('accountsIds'));
    }

    public function testProcessBatchChunksAt500Ids(): void
    {
        $entities = [];

        for ($i = 1; $i <= 505; $i++) {
            $entities[] = $this->createEntity('Contact', 'c' . $i);
        }

        $chunkSizes = [];

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$chunkSizes): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $chunkSizes[] = count($query->getJoins()[0]->getConditions()?->getRaw()['contactId'] ?? []);

                return $this->createStatement([]);
            });

        $this->loader->processBatch($entities, Params::create());

        $this->assertSame([500, 5], $chunkSizes);
    }

    public function testProcessBatchHandlesMariaDbCaseInsensitiveMatchAndPreservesPgCaseSensitivity(): void
    {
        $ciEntity = $this->createEntity('Contact', 'AbC1');
        $upper = $this->createEntity('Contact', 'AbC1');
        $lower = $this->createEntity('Contact', 'abc1');

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnOnConsecutiveCalls(
                $this->createStatement([
                    ['__ownerId' => 'abc1', 'id' => 'acc1', 'name' => 'Acme', 'contactRole' => 'CEO', 'contactIsInactive' => 'f'],
                ]),
                $this->createStatement([
                    ['__ownerId' => 'abc1', 'id' => 'acc1', 'name' => 'Acme', 'contactRole' => 'CEO', 'contactIsInactive' => 'f'],
                ]),
            );

        $this->loader->processBatch([$ciEntity], Params::create());
        $this->assertSame(['acc1'], $ciEntity->get('accountsIds'));

        $this->loader->processBatch([$upper, $lower], Params::create());
        $this->assertSame([], $upper->get('accountsIds'));
        $this->assertSame(['acc1'], $lower->get('accountsIds'));
    }

    public function testProcessBatchResolvesCaseInsensitiveRowsPerChunkWithoutCrossChunkPollution(): void
    {
        $firstChunkEntity = $this->createEntity('Contact', 'AbC1');
        $entities = [$firstChunkEntity];

        for ($i = 1; $i <= 499; $i++) {
            $entities[] = $this->createEntity('Contact', 'pad_' . $i);
        }

        $secondChunkEntity = $this->createEntity('Contact', 'abc1');
        $entities[] = $secondChunkEntity;

        $callIndex = 0;

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function () use (&$callIndex): PDOStatement {
                $callIndex++;

                if ($callIndex === 1) {
                    return $this->createStatement([
                        ['__ownerId' => 'abc1', 'id' => 'acc1', 'name' => 'Acme', 'contactRole' => 'CEO', 'contactIsInactive' => 'f'],
                    ]);
                }

                return $this->createStatement([]);
            });

        $this->loader->processBatch($entities, Params::create());

        $this->assertSame(['acc1'], $firstChunkEntity->get('accountsIds'));
        $this->assertSame([], $secondChunkEntity->get('accountsIds'));
    }

    public function testProcessBatchFallsBackPerEntityForExoticRelationAndPhpComputedAttribute(): void
    {
        $spy = new class ('ExoticOwner', $this->rawDefsMap['ExoticOwner']) extends CoreEntity {
            /** @var string[] */
            public array $loadedFields = [];

            public function loadLinkMultipleField(string $field, ?array $columns = null): void
            {
                $this->loadedFields[] = $field;
            }
        };
        $spy->set('id', 'e1');
        $spy->setAsNotNew();
        $spy->setAsFetched();

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([$spy], Params::create());

        $this->assertSame(['exotic', 'phpComputed'], $spy->loadedFields);
    }
}
