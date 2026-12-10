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
use Espo\Modules\Crm\Classes\FieldProcessing\TargetList\EntryCountLoader;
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
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\ORM\Value\ValueAccessorFactory;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class EntryCountLoaderTest extends TestCase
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
    private EntryCountLoader $loader;

    protected function setUp(): void
    {
        $this->rawDefsMap = [
            'TargetList' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'entryCount' => ['type' => AttributeType::INT, 'notStorable' => true],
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
            ],
            'Contact' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'Lead' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'User' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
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

        $this->loader = new EntryCountLoader($this->entityManager, $metadata);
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

    public function testProcessBatchEarlyReturnsWhenEmptyOrSelectOmitsEntryCount(): void
    {
        $this->queryExecutor->expects($this->never())->method('execute');

        $tl = $this->createTargetList('tl1');

        $this->loader->processBatch([], Params::create()->withSelect(['entryCount']));
        $this->loader->processBatch([$tl], Params::create()->withSelect(['id', 'name']));

        $this->assertFalse($tl->has('entryCount'));
    }

    public function testProcessBatchSumsGroupByCountsAcrossAllLinksWithMysqlAndPgParity(): void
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
                        ['__ownerId' => 'tl1', '__count' => '2'],
                    ]),
                    'Contact' => $this->createStatement([
                        ['__ownerId' => 'tl1', '__count' => 3],
                        ['__ownerId' => '12345', '__count' => '1'],
                    ]),
                    'Lead' => $this->createStatement([
                        ['__ownerId' => '12345', '__count' => 4],
                    ]),
                    'User' => $this->createStatement([
                        ['__ownerId' => 'tl1', '__count' => '1'],
                    ]),
                    default => $this->fail("Unexpected FROM: $from"),
                };
            });

        // Null select should load entryCount (matching process())
        $this->loader->processBatch([$tl1, $tlNumeric, $tlEmpty, $tl1Dup], Params::create());

        $this->assertSame(6, $tl1->get('entryCount'));
        $this->assertSame(6, $tl1Dup->get('entryCount'));
        $this->assertSame(5, $tlNumeric->get('entryCount'));
        $this->assertSame(0, $tlEmpty->get('entryCount'));

        // Verify strict string deduplicated IDs
        $accountJoinCond = $queriesByFrom['Account']->getJoins()[0]->getConditions()?->getRaw() ?? [];
        $this->assertSame(['tl1', '12345', 'tlEmpty'], $accountJoinCond['targetListId'] ?? null);

        // Verify MySQL & PG SQL for Account and reserved-word User
        [$mysql, $pg] = $this->createComposers();

        $userMysql = $mysql->composeSelect($queriesByFrom['User']);
        $userPg = $pg->composeSelect($queriesByFrom['User']);

        $this->assertStringContainsString('COUNT(user.id) AS `__count`', $userMysql);
        $this->assertStringContainsString('targetListUser.deleted = 0', $userMysql);
        $this->assertStringContainsString('WHERE user.deleted = 0', $userMysql);
        $this->assertStringContainsString('GROUP BY targetListUser.target_list_id', $userMysql);

        $this->assertStringContainsString('COUNT("user"."id") AS "__count"', $userPg);
        $this->assertStringContainsString('"targetListUser"."deleted" = false', $userPg);
        $this->assertStringContainsString('WHERE "user"."deleted" = false', $userPg);
        $this->assertStringContainsString('GROUP BY "targetListUser"."target_list_id"', $userPg);
    }

    public function testProcessBatchAppliesRelationConditionsAndHandlesEmptyLinkListOrMissingId(): void
    {
        $this->targetLinkList = ['accounts'];
        $this->rawDefsMap['TargetList']['relations']['accounts']['conditions'] = [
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
                    ['__ownerId' => 'tl1', '__count' => 7],
                ]);
            });

        $this->loader->processBatch([$tl1, $tlNoId], Params::create()->withSelect(['entryCount']));

        $this->assertInstanceOf(Select::class, $capturedQuery);
        [$mysql, $pg] = $this->createComposers();

        $this->assertStringContainsString("accountTargetList.entity_type = 'TargetList'", $mysql->composeSelect($capturedQuery));
        $this->assertStringContainsString('"accountTargetList"."entity_type" = \'TargetList\'', $pg->composeSelect($capturedQuery));

        $this->assertSame(7, $tl1->get('entryCount'));
        $this->assertSame(0, $tlNoId->get('entryCount'));

        // Empty targetLinkList -> zero queries, sets 0
        $this->targetLinkList = [];
        $this->rebuildLoader();
        $this->queryExecutor->expects($this->never())->method('execute');

        $tl2 = $this->createTargetList('tl2');
        $this->loader->processBatch([$tl2], Params::create()->withSelect(['entryCount']));
        $this->assertSame(0, $tl2->get('entryCount'));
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

        $this->loader->processBatch($list, Params::create()->withSelect(['entryCount']));

        $this->assertSame([1000, 5, 1000, 5], $chunkSizes);
    }

    public function testProcessBatchFallsBackPerEntityForCustomNonManyManyLink(): void
    {
        $this->targetLinkList = ['accounts', 'customHasMany'];
        $this->rawDefsMap['TargetList']['relations']['customHasMany'] = [
            'type' => RelationType::HAS_MANY,
            'entity' => 'Account',
            'foreign' => 'targetList',
        ];
        $this->rebuildLoader();

        $tl1 = $this->createTargetList('tl1');
        $tl1Dup = $this->createTargetList('tl1');
        $tl2 = $this->createTargetList('tl2');

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                ['__ownerId' => 'tl1', '__count' => 2],
                ['__ownerId' => 'tl2', '__count' => 1],
            ]));

        $rel1 = $this->createMock(RDBRelation::class);
        $rel1->expects($this->once())->method('count')->willReturn(3);

        $rel2 = $this->createMock(RDBRelation::class);
        $rel2->expects($this->once())->method('count')->willReturn(4);

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->exactly(2))
            ->method('getRelation')
            ->willReturnCallback(function (Entity $entity, string $link) use ($rel1, $rel2): RDBRelation {
                $this->assertSame('customHasMany', $link);

                return $entity->getId() === 'tl1' ? $rel1 : $rel2;
            });

        $this->entityManager
            ->method('getRDBRepository')
            ->with(TargetList::ENTITY_TYPE)
            ->willReturn($repo);

        $this->loader->processBatch([$tl1, $tl1Dup, $tl2], Params::create()->withSelect(['entryCount']));

        $this->assertSame(5, $tl1->get('entryCount'));
        $this->assertSame(5, $tl1Dup->get('entryCount'));
        $this->assertSame(5, $tl2->get('entryCount'));
    }

    public function testProcessBatchPrefixRelationConditionsHandlesWhitespaceOrExpressionAndArrayValues(): void
    {
        $this->targetLinkList = ['accounts'];
        $this->rawDefsMap['TargetList']['relations']['accounts']['conditions'] = [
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

        $this->loader->processBatch([$tl1], Params::create()->withSelect(['entryCount']));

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

    public function testPrefixRelationConditionsPreservesAtRelationLiteralsInInArrayValues(): void
    {
        $this->targetLinkList = ['accounts'];
        $this->rawDefsMap['TargetList']['relations']['accounts']['conditions'] = [
            'tag' => ['@relation.literal', 'other'],
            'colA:' => '@relation.colB',
            'colC' => Expression::column('@relation.colB'),
            'accountId=s' => [
                'from' => 'Account',
                'select' => ['id'],
                'whereClause' => [
                    'id:' => '@relation.accountId',
                    'id!=' => ['@relation.literalInSubqueryIn', 'other'],
                    'EXISTS' => [
                        'from' => 'Account',
                        'select' => ['id'],
                        'whereClause' => [
                            'id:' => '@relation.accountId',
                            'id!=' => ['@relation.literalInExistsIn', 'other'],
                        ],
                    ],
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

        $this->loader->processBatch([$tl1], Params::create()->withSelect(['entryCount']));

        $this->assertInstanceOf(Select::class, $capturedQuery);
        [$mysql, $pg] = $this->createComposers();

        $mysqlSql = $mysql->composeSelect($capturedQuery);
        $pgSql = $pg->composeSelect($capturedQuery);

        $this->assertStringContainsString("accountTargetList.tag IN ('@relation.literal','other')", $mysqlSql);
        $this->assertStringContainsString('accountTargetList.col_a = accountTargetList.col_b', $mysqlSql);
        $this->assertStringContainsString('accountTargetList.col_c = accountTargetList.col_b', $mysqlSql);
        $this->assertStringContainsString('account.id = accountTargetList.account_id', $mysqlSql);
        $this->assertStringContainsString("account.id NOT IN ('@relation.literalInSubqueryIn','other')", $mysqlSql);
        $this->assertStringContainsString("account.id NOT IN ('@relation.literalInExistsIn','other')", $mysqlSql);

        $this->assertStringContainsString("\"accountTargetList\".\"tag\" IN ('@relation.literal','other')", $pgSql);
        $this->assertStringContainsString('"accountTargetList"."col_a" = "accountTargetList"."col_b"', $pgSql);
        $this->assertStringContainsString('"accountTargetList"."col_c" = "accountTargetList"."col_b"', $pgSql);
        $this->assertStringContainsString('"account"."id" = "accountTargetList"."account_id"', $pgSql);
        $this->assertStringContainsString("\"account\".\"id\" NOT IN ('@relation.literalInSubqueryIn','other')", $pgSql);
        $this->assertStringContainsString("\"account\".\"id\" NOT IN ('@relation.literalInExistsIn','other')", $pgSql);
    }
}
