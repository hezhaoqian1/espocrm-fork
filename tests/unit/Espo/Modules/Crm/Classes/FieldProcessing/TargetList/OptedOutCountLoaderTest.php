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

namespace tests\unit\Espo\Modules\Crm\Classes\FieldProcessing\TargetList;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Metadata;
use Espo\Modules\Crm\Classes\FieldProcessing\TargetList\OptedOutCountLoader;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager as OrmEntityManager;
use Espo\ORM\EventDispatcher;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\ORM\Value\ValueAccessorFactory;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OptedOutCountLoaderTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $rawDefsMap = [];
    /** @var string[] */
    private array $targetLinkList = ['accounts', 'contacts', 'leads', 'users'];
    private OrmMetadata $ormMetadata;
    private Defs $ormDefs;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;
    private OptedOutCountLoader $loader;

    protected function setUp(): void
    {
        $this->rawDefsMap = [
            'TargetList' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'optedOutCount' => ['type' => AttributeType::INT, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'accounts' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Account',
                        'foreign' => 'targetLists',
                        'relationName' => 'accountTargetList',
                        'midKeys' => ['targetListId', 'accountId'],
                    ],
                    'contacts' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Contact',
                        'foreign' => 'targetLists',
                        'relationName' => 'contactTargetList',
                        'midKeys' => ['targetListId', 'contactId'],
                    ],
                    'leads' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Lead',
                        'foreign' => 'targetLists',
                        'relationName' => 'leadTargetList',
                        'midKeys' => ['targetListId', 'leadId'],
                    ],
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'User',
                        'foreign' => 'targetLists',
                        'relationName' => 'targetListUser',
                        'midKeys' => ['targetListId', 'userId'],
                    ],
                ],
            ],
            'Account' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'targetLists' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'TargetList',
                        'foreign' => 'accounts',
                        'relationName' => 'accountTargetList',
                        'midKeys' => ['accountId', 'targetListId'],
                        'additionalColumns' => [
                            'optedOut' => ['type' => AttributeType::BOOL],
                        ],
                    ],
                ],
            ],
            'Contact' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'targetLists' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'TargetList',
                        'foreign' => 'contacts',
                        'relationName' => 'contactTargetList',
                        'midKeys' => ['contactId', 'targetListId'],
                        'additionalColumns' => [
                            'optedOut' => ['type' => AttributeType::BOOL],
                        ],
                    ],
                ],
            ],
            'Lead' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'targetLists' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'TargetList',
                        'foreign' => 'leads',
                        'relationName' => 'leadTargetList',
                        'midKeys' => ['leadId', 'targetListId'],
                        'additionalColumns' => [
                            'optedOut' => ['type' => AttributeType::BOOL],
                        ],
                    ],
                ],
            ],
            'User' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'targetLists' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'TargetList',
                        'foreign' => 'users',
                        'relationName' => 'targetListUser',
                        'midKeys' => ['userId', 'targetListId'],
                        'additionalColumns' => [
                            'optedOut' => ['type' => AttributeType::BOOL],
                        ],
                    ],
                ],
            ],
        ];

        $this->rebuildLoader();
    }

    private function rebuildLoader(): void
    {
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

        $this->queryExecutor = $this->createMock(QueryExecutor::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->entityManager->method('getDefs')->willReturn($this->ormDefs);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);

        $metadata = $this->createMock(Metadata::class);
        $metadata
            ->method('get')
            ->with(['scopes', 'TargetList', 'targetLinkList'])
            ->willReturn($this->targetLinkList);

        $this->loader = new OptedOutCountLoader($this->entityManager, $metadata);
    }

    private function createTargetList(?string $id): TargetList
    {
        $entity = new TargetList(TargetList::ENTITY_TYPE, $this->rawDefsMap['TargetList']);

        if ($id !== null) {
            $entity->set('id', $id);
        }

        $entity->setAsNotNew();
        $entity->setAsFetched();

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

    public function testProcessBatchEarlyReturnsWhenEmptyOrSelectOmitsOptedOutCount(): void
    {
        $this->queryExecutor->expects($this->never())->method('execute');

        $tl = $this->createTargetList('tl1');

        $this->loader->processBatch([], Params::create()->withSelect(['optedOutCount']));
        $this->loader->processBatch([$tl], Params::create()->withSelect(['id', 'name']));

        $this->assertFalse($tl->has('optedOutCount'));
    }

    public function testProcessBatchSumsOptedOutCountsAcrossAllLinksWithMysqlAndPgParity(): void
    {
        $tl1 = $this->createTargetList('tl1');
        $tlNumeric = $this->createTargetList('12345');
        $tlEmpty = $this->createTargetList('tlEmpty');
        $tl1Dup = $this->createTargetList('tl1');

        /** @var array<string, Select> $queriesByFrom */
        $queriesByFrom = [];

        $this->queryExecutor
            ->expects($this->exactly(4))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$queriesByFrom): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $from = $query->getFrom();
                $this->assertNotNull($from);
                $queriesByFrom[$from] = $query;

                return match ($from) {
                    'Account' => $this->createStatement([
                        ['__ownerId' => 'tl1', '__count' => '1'],
                    ]),
                    'Contact' => $this->createStatement([
                        ['__ownerId' => 'tl1', '__count' => 2],
                        ['__ownerId' => '12345', '__count' => '3'],
                    ]),
                    'Lead' => $this->createStatement([]),
                    'User' => $this->createStatement([
                        ['__ownerId' => 'tl1', '__count' => 1],
                        ['__ownerId' => '12345', '__count' => '2'],
                    ]),
                    default => $this->fail("Unexpected FROM: $from"),
                };
            });

        $this->loader->processBatch([$tl1, $tlNumeric, $tlEmpty, $tl1Dup], Params::create());

        $this->assertSame(4, $tl1->get('optedOutCount'));
        $this->assertSame(4, $tl1Dup->get('optedOutCount'));
        $this->assertSame(5, $tlNumeric->get('optedOutCount'));
        $this->assertSame(0, $tlEmpty->get('optedOutCount'));

        // Verify strict string deduplicated IDs + optedOut = true
        $accountJoinCond = $queriesByFrom['Account']->getJoins()[0]->getConditions()?->getRaw() ?? [];
        $this->assertSame(['tl1', '12345', 'tlEmpty'], $accountJoinCond['targetListId'] ?? null);
        $this->assertTrue($accountJoinCond['optedOut'] ?? false);
        $this->assertFalse($accountJoinCond['deleted'] ?? true);

        // Verify MySQL & PG SQL including optedOut and reserved-word User
        [$mysql, $pg] = $this->createComposers();

        $userMysql = $mysql->composeSelect($queriesByFrom['User']);
        $userPg = $pg->composeSelect($queriesByFrom['User']);

        $this->assertStringContainsString('COUNT(user.id) AS `__count`', $userMysql);
        $this->assertStringContainsString('targetListUser.deleted = 0', $userMysql);
        $this->assertStringContainsString('targetListUser.opted_out = 1', $userMysql);
        $this->assertStringContainsString('JOIN `target_list` AS `targetLists` ON targetLists.id = targetListUser.target_list_id AND targetLists.deleted = 0', $userMysql);
        $this->assertStringContainsString('WHERE user.deleted = 0', $userMysql);
        $this->assertStringContainsString('GROUP BY targetListUser.target_list_id', $userMysql);

        $this->assertStringContainsString('COUNT("user"."id") AS "__count"', $userPg);
        $this->assertStringContainsString('"targetListUser"."deleted" = false', $userPg);
        $this->assertStringContainsString('"targetListUser"."opted_out" = true', $userPg);
        $this->assertStringContainsString('JOIN "target_list" AS "targetLists" ON "targetLists"."id" = "targetListUser"."target_list_id" AND "targetLists"."deleted" = false', $userPg);
        $this->assertStringContainsString('WHERE "user"."deleted" = false', $userPg);
        $this->assertStringContainsString('GROUP BY "targetListUser"."target_list_id"', $userPg);
    }

    public function testProcessBatchAppliesRelationConditionsAndHandlesEmptyLinkListOrMissingId(): void
    {
        $this->targetLinkList = ['accounts'];
        $this->rawDefsMap['Account']['relations']['targetLists']['conditions'] = [
            'entityType' => 'TargetList',
        ];
        $this->rebuildLoader();

        $tl1 = $this->createTargetList('tl1');
        $tlNoId = $this->createTargetList(null);
        $capturedQuery = null;

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQuery): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQuery = $query;

                return $this->createStatement([
                    ['__ownerId' => 'tl1', '__count' => 3],
                ]);
            });

        $this->loader->processBatch([$tl1, $tlNoId], Params::create()->withSelect(['optedOutCount']));

        $this->assertInstanceOf(Select::class, $capturedQuery);
        [$mysql, $pg] = $this->createComposers();

        $mysqlSql = $mysql->composeSelect($capturedQuery);
        $pgSql = $pg->composeSelect($capturedQuery);

        $this->assertStringContainsString('accountTargetList.opted_out = 1', $mysqlSql);
        $this->assertStringContainsString("accountTargetList.entity_type = 'TargetList'", $mysqlSql);
        $this->assertStringContainsString('"accountTargetList"."opted_out" = true', $pgSql);
        $this->assertStringContainsString('"accountTargetList"."entity_type" = \'TargetList\'', $pgSql);

        $this->assertSame(3, $tl1->get('optedOutCount'));
        $this->assertSame(0, $tlNoId->get('optedOutCount'));

        // Empty targetLinkList -> zero queries, sets 0
        $this->targetLinkList = [];
        $this->rebuildLoader();
        $this->queryExecutor->expects($this->never())->method('execute');

        $tl2 = $this->createTargetList('tl2');
        $this->loader->processBatch([$tl2], Params::create()->withSelect(['optedOutCount']));
        $this->assertSame(0, $tl2->get('optedOutCount'));
    }

    public function testProcessBatchChunksOver1000TargetLists(): void
    {
        $this->targetLinkList = ['accounts', 'contacts'];
        $this->rebuildLoader();

        $list = [];

        for ($i = 1; $i <= 1005; $i++) {
            $list[] = $this->createTargetList('tl' . $i);
        }

        $chunkSizes = [];

        $this->queryExecutor
            ->expects($this->exactly(4))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$chunkSizes): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $joinCond = $query->getJoins()[0]->getConditions()?->getRaw() ?? [];
                $chunkSizes[] = count($joinCond['targetListId']);

                return $this->createStatement([]);
            });

        $this->loader->processBatch($list, Params::create()->withSelect(['optedOutCount']));

        $this->assertSame([1000, 5, 1000, 5], $chunkSizes);
    }

    public function testProcessBatchFallsBackPerEntityForCustomNonManyManyLink(): void
    {
        $this->targetLinkList = ['accounts', 'customHasMany'];
        $this->rawDefsMap['TargetList']['relations']['customHasMany'] = [
            'type' => RelationType::HAS_MANY,
            'entity' => 'Contact',
            'foreign' => 'targetList',
        ];
        $this->rebuildLoader();

        $tl1 = $this->createTargetList('tl1');
        $tl1Dup = $this->createTargetList('tl1');
        $tl2 = $this->createTargetList('tl2');
        $tlNumeric = $this->createTargetList('12345');

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                ['__ownerId' => 'tl1', '__count' => 1],
                ['__ownerId' => 'tl2', '__count' => 2],
                ['__ownerId' => '12345', '__count' => 4],
            ]));

        $builder1 = $this->createMock(RDBSelectBuilder::class);
        $builder1->expects($this->once())->method('where')->with($this->identicalTo([
            'targetListsMiddle.targetListId' => 'tl1',
            'targetListsMiddle.optedOut' => true,
        ]))->willReturnSelf();
        $builder1->expects($this->once())->method('count')->willReturn(2);

        $builder2 = $this->createMock(RDBSelectBuilder::class);
        $builder2->expects($this->once())->method('where')->with($this->identicalTo([
            'targetListsMiddle.targetListId' => 'tl2',
            'targetListsMiddle.optedOut' => true,
        ]))->willReturnSelf();
        $builder2->expects($this->once())->method('count')->willReturn(5);

        $builder3 = $this->createMock(RDBSelectBuilder::class);
        $builder3->expects($this->once())->method('where')->with($this->identicalTo([
            'targetListsMiddle.targetListId' => '12345',
            'targetListsMiddle.optedOut' => true,
        ]))->willReturnSelf();
        $builder3->expects($this->once())->method('count')->willReturn(6);

        $builders = [$builder1, $builder2, $builder3];
        $callCount = 0;
        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->exactly(3))
            ->method('join')
            ->with('targetLists')
            ->willReturnCallback(function () use (&$callCount, $builders): RDBSelectBuilder {
                return $builders[$callCount++];
            });

        $this->entityManager
            ->method('getRDBRepository')
            ->with('Contact')
            ->willReturn($contactRepo);

        $this->loader->processBatch([$tl1, $tl1Dup, $tl2, $tlNumeric], Params::create()->withSelect(['optedOutCount']));

        $this->assertSame(3, $tl1->get('optedOutCount'));
        $this->assertSame(3, $tl1Dup->get('optedOutCount'));
        $this->assertSame(7, $tl2->get('optedOutCount'));
        $this->assertSame(10, $tlNumeric->get('optedOutCount'));
    }

    public function testProcessBatchPrefixRelationConditionsHandlesWhitespaceOrExpressionAndArrayValues(): void
    {
        $this->targetLinkList = ['accounts'];
        $this->rawDefsMap['Account']['relations']['targetLists']['conditions'] = [
            'OR' => [
                ['source' => 'import'],
                ['source' => 'manual'],
            ],
            'OR ' => [
                ['tier' => 'gold'],
                ['@relation.tier' => 'silver'],
            ],
            'NOT ' => [
                'excluded' => true,
            ],
            'colA' => Expression::column('@relation.colB'),
            'accountId=s' => [
                'from' => 'Account',
                'select' => ['id'],
                'whereClause' => [
                    'id:' => '@relation.accountId',
                ],
            ],
        ];
        $this->rebuildLoader();

        $tl1 = $this->createTargetList('tl1');
        $capturedQuery = null;

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQuery): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQuery = $query;

                return $this->createStatement([]);
            });

        $this->loader->processBatch([$tl1], Params::create()->withSelect(['optedOutCount']));

        $this->assertInstanceOf(Select::class, $capturedQuery);
        [$mysql, $pg] = $this->createComposers();

        $mysqlSql = $mysql->composeSelect($capturedQuery);
        $pgSql = $pg->composeSelect($capturedQuery);

        $this->assertStringContainsString("(accountTargetList.source = 'import' OR accountTargetList.source = 'manual')", $mysqlSql);
        $this->assertStringContainsString("(accountTargetList.tier = 'gold' OR accountTargetList.tier = 'silver')", $mysqlSql);
        $this->assertStringContainsString('NOT (accountTargetList.excluded = 1)', $mysqlSql);
        $this->assertStringContainsString('accountTargetList.col_a = accountTargetList.col_b', $mysqlSql);
        $this->assertStringContainsString('account.id = accountTargetList.account_id', $mysqlSql);
        $this->assertStringNotContainsString('accountTargetList.OR', $mysqlSql);
        $this->assertStringNotContainsString('accountTargetList.o_r', $mysqlSql);
        $this->assertStringNotContainsString('accountTargetList.n_o_t', $mysqlSql);
        $this->assertStringNotContainsString('@relation.', $mysqlSql);

        $this->assertStringContainsString('("accountTargetList"."source" = \'import\' OR "accountTargetList"."source" = \'manual\')', $pgSql);
        $this->assertStringContainsString('("accountTargetList"."tier" = \'gold\' OR "accountTargetList"."tier" = \'silver\')', $pgSql);
        $this->assertStringContainsString('NOT ("accountTargetList"."excluded" = true)', $pgSql);
        $this->assertStringContainsString('"accountTargetList"."col_a" = "accountTargetList"."col_b"', $pgSql);
        $this->assertStringContainsString('"account"."id" = "accountTargetList"."account_id"', $pgSql);
        $this->assertStringNotContainsString('"accountTargetList"."OR"', $pgSql);
        $this->assertStringNotContainsString('"accountTargetList"."o_r"', $pgSql);
        $this->assertStringNotContainsString('"accountTargetList"."n_o_t"', $pgSql);
        $this->assertStringNotContainsString('@relation.', $pgSql);
    }

    public function testProcessBatchAppliesAsymmetricConditionsAndStructureFromForeignTargetListsRelation(): void
    {
        $this->targetLinkList = ['accounts'];
        // Asymmetric defs: TargetList.accounts has NO conditions and default relationName/midKeys,
        // while Account.targetLists has custom relationName, midKeys, foreignKey, and RelationParam::CONDITIONS!
        unset($this->rawDefsMap['TargetList']['relations']['accounts']['conditions']);
        $this->rawDefsMap['Account']['relations'] = [
            'targetLists' => [
                'type' => RelationType::MANY_MANY,
                'entity' => 'TargetList',
                'foreign' => 'accounts',
                'relationName' => 'customAccountTargetList',
                'midKeys' => ['customAccountId', 'targetListId'],
                'foreignKey' => 'id',
                'additionalColumns' => [
                    'optedOut' => ['type' => AttributeType::BOOL],
                ],
                'conditions' => [
                    'entityType' => 'CustomTarget',
                ],
            ],
        ];
        $this->rebuildLoader();

        $tl1 = $this->createTargetList('tl1');
        $capturedQuery = null;

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQuery): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQuery = $query;

                return $this->createStatement([
                    ['__ownerId' => 'tl1', '__count' => 7],
                ]);
            });

        $this->loader->processBatch([$tl1], Params::create()->withSelect(['optedOutCount']));

        $this->assertInstanceOf(Select::class, $capturedQuery);
        $this->assertSame(7, $tl1->get('optedOutCount'));

        [$mysql, $pg] = $this->createComposers();
        $mysqlSql = $mysql->composeSelect($capturedQuery);
        $pgSql = $pg->composeSelect($capturedQuery);

        $this->assertStringContainsString('JOIN `custom_account_target_list` AS `customAccountTargetList`', $mysqlSql);
        $this->assertStringContainsString('customAccountTargetList.custom_account_id = account.id', $mysqlSql);
        $this->assertStringContainsString("customAccountTargetList.entity_type = 'CustomTarget'", $mysqlSql);
        $this->assertStringContainsString('customAccountTargetList.opted_out = 1', $mysqlSql);

        $this->assertStringContainsString('JOIN "custom_account_target_list" AS "customAccountTargetList"', $pgSql);
        $this->assertStringContainsString('"customAccountTargetList"."custom_account_id" = "account"."id"', $pgSql);
        $this->assertStringContainsString('"customAccountTargetList"."entity_type" = \'CustomTarget\'', $pgSql);
        $this->assertStringContainsString('"customAccountTargetList"."opted_out" = true', $pgSql);

        // Verify parity against process()'s own join('targetLists') SQL composition.
        $processQuery = (new QueryBuilder())
            ->select()
            ->from('Account')
            ->join('targetLists')
            ->where([
                'targetListsMiddle.targetListId' => 'tl1',
                'targetListsMiddle.optedOut' => true,
            ])
            ->build();
        $processMysql = $mysql->composeSelect($processQuery);
        $this->assertStringContainsString('JOIN `custom_account_target_list` AS `targetListsMiddle`', $processMysql);
        $this->assertStringContainsString('account.id = targetListsMiddle.custom_account_id', $processMysql);
        $this->assertStringContainsString("targetListsMiddle.entity_type = 'CustomTarget'", $processMysql);
    }

    public function testProcessBatchFailsClosedWhenForeignTargetListsRelationIsMissingOrNonStandard(): void
    {
        // Account: missing targetLists relation
        // Contact: targetLists is HAS_MANY (not MANY_MANY)
        // Lead: targetLists foreign entity is Campaign (not TargetList)
        // User: targetLists lacks optedOut column
        $this->targetLinkList = ['accounts', 'contacts', 'leads', 'users'];
        $this->rawDefsMap['Account']['relations'] = [];
        $this->rawDefsMap['Contact']['relations'] = [
            'targetLists' => [
                'type' => RelationType::HAS_MANY,
                'entity' => 'TargetList',
                'foreign' => 'contacts',
            ],
        ];
        $this->rawDefsMap['Lead']['relations'] = [
            'targetLists' => [
                'type' => RelationType::MANY_MANY,
                'entity' => 'Campaign',
                'foreign' => 'leads',
                'relationName' => 'leadTargetList',
                'midKeys' => ['leadId', 'targetListId'],
                'additionalColumns' => [
                    'optedOut' => ['type' => AttributeType::BOOL],
                ],
            ],
        ];
        $this->rawDefsMap['User']['relations'] = [
            'targetLists' => [
                'type' => RelationType::MANY_MANY,
                'entity' => 'TargetList',
                'foreign' => 'users',
                'relationName' => 'targetListUser',
                'midKeys' => ['userId', 'targetListId'],
                'additionalColumns' => [
                    'otherColumn' => ['type' => AttributeType::VARCHAR],
                ],
            ],
        ];
        $this->rebuildLoader();

        $this->queryExecutor->expects($this->never())->method('execute');

        $countsByEntity = [
            'Account' => 1,
            'Contact' => 2,
            'Lead' => 3,
            'User' => 4,
        ];

        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnCallback(function (string $entityType) use ($countsByEntity): RDBRepository {
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->expects($this->once())->method('where')->with($this->identicalTo([
                    'targetListsMiddle.targetListId' => 'tl1',
                    'targetListsMiddle.optedOut' => true,
                ]))->willReturnSelf();
                $builder->expects($this->once())->method('count')->willReturn($countsByEntity[$entityType]);

                $repo = $this->createMock(RDBRepository::class);
                $repo->expects($this->once())->method('join')->with('targetLists')->willReturn($builder);

                return $repo;
            });

        $tl1 = $this->createTargetList('tl1');
        $this->loader->processBatch([$tl1], Params::create()->withSelect(['optedOutCount']));

        $this->assertSame(10, $tl1->get('optedOutCount'));
    }

    public function testProcessBatchChecksColumnAttributeMapWhenAdditionalColumnsIsEmptyArray(): void
    {
        $this->targetLinkList = ['accounts'];
        $this->rawDefsMap['Account']['relations']['targetLists'] = [
            'type' => RelationType::MANY_MANY,
            'entity' => 'TargetList',
            'foreign' => 'accounts',
            'relationName' => 'accountTargetList',
            'midKeys' => ['accountId', 'targetListId'],
            'additionalColumns' => [],
            'columnAttributeMap' => [
                'optedOut' => 'isOptedOut',
            ],
        ];
        $this->rebuildLoader();

        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                ['__ownerId' => 'tl1', '__count' => 6],
            ]));

        $tl1 = $this->createTargetList('tl1');
        $this->loader->processBatch([$tl1], Params::create()->withSelect(['optedOutCount']));

        $this->assertSame(6, $tl1->get('optedOutCount'));
    }
}
