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

namespace tests\unit\Espo\ORM;

use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\DeleteBuilder;
use Espo\ORM\Query\InsertBuilder;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Join;
use Espo\ORM\Query\Part\Lock\LockWait;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\Part\FunctionConverter;
use Espo\ORM\QueryComposer\Part\FunctionConverterFactory;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer as QueryComposer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use tests\unit\testData\DB\TestEntity;

require_once 'tests/unit/testData/DB/Entities.php';
require_once 'tests/unit/testData/DB/MockPDO.php';
require_once 'tests/unit/testData/DB/MockDBResult.php';

class PostgresqlQueryComposerTest extends TestCase
{
    private ?QueryComposer $queryComposer;
    private ?EntityManager $entityManager;
    private $pdo;
    private ?EntityFactory $entityFactory = null;
    private ?Metadata $metadata = null;

    private $queryBuilder;

    protected function setUp(): void
    {
        $ormMetadata = include('tests/unit/testData/DB/ormMetadata.php');
        $ormMetadata['KnowledgeBaseArticle'] = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL, 'default' => 0],
            ],
        ];
        $ormMetadata['Case'] = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'account',
                    'foreign' => 'name',
                ],
                'deleted' => ['type' => Entity::BOOL, 'default' => 0],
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
        $ormMetadata['Opportunity'] = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'account',
                    'foreign' => 'name',
                ],
                'deleted' => ['type' => Entity::BOOL, 'default' => 0],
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
        $ormMetadata['DeferredAccount'] = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'createdAt' => ['type' => Entity::DATETIME],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                'assignedUserName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'assignedUser',
                    'foreign' => 'name',
                ],
                'originalLeadName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'originalLead',
                    'foreign' => 'name',
                ],
                'customFkRelId' => ['type' => Entity::FOREIGN_ID],
                'customFkRelName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'customFkRel',
                    'foreign' => 'name',
                ],
                'deleted' => ['type' => Entity::BOOL, 'default' => 0],
            ],
            'relations' => [
                'assignedUser' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                    'key' => 'assignedUserId',
                    'foreignKey' => 'id',
                ],
                'originalLead' => [
                    'type' => Entity::HAS_ONE,
                    'entity' => 'Post',
                    'foreignKey' => 'createdById',
                ],
                'customFkRel' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Post',
                    'key' => 'customFkRelId',
                    'foreignKey' => 'name',
                ],
            ],
            'indexes' => [
                'createdAt' => [
                    'key' => 'IDX_CREATED_AT',
                ],
            ],
        ];
        $ormMetadata['DeferredCustomAgg'] = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL, 'default' => 0],
                'aggCount' => [
                    'type' => Entity::INT,
                    'notStorable' => true,
                    'select' => 'COUNT(deferred_custom_agg.id)',
                ],
                'windowRank' => [
                    'type' => Entity::INT,
                    'notStorable' => true,
                    'select' => [
                        'sql' => 'ROW_NUMBER() OVER (ORDER BY deferred_custom_agg.name)',
                    ],
                ],
                'exprAgg' => [
                    'type' => Entity::INT,
                    'notStorable' => true,
                    'select' => [
                        'select' => 'COUNT:(id)',
                    ],
                ],
            ],
        ];
        $ormMetadata['DeferredPerson'] = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'firstName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
                'createdAt' => ['type' => Entity::DATETIME],
                'deleted' => ['type' => Entity::BOOL, 'default' => 0],
                'name' => [
                    'type' => Entity::VARCHAR,
                    'notStorable' => true,
                    'select' => [
                        'select' => "NULLIF:(TRIM:(CONCAT:(IFNULL:(firstName, ''), ' ', IFNULL:(lastName, ''))), '')",
                    ],
                    'selectForeign' => [
                        'select' => "NULLIF:(TRIM:(CONCAT:(IFNULL:({alias}.firstName, ''), ' ', IFNULL:({alias}.lastName, ''))), '')",
                    ],
                ],
                'assignedPersonId' => ['type' => Entity::FOREIGN_ID],
                'assignedPersonName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'assignedPerson',
                    'foreign' => 'name',
                ],
            ],
            'relations' => [
                'assignedPerson' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'DeferredPerson',
                    'key' => 'assignedPersonId',
                    'foreignKey' => 'id',
                ],
            ],
        ];

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);

        $metadataDataProvider
            ->expects($this->any())
            ->method('get')
            ->willReturn($ormMetadata);

        $metadata = new Metadata($metadataDataProvider);
        $this->metadata = $metadata;

        $this->queryBuilder = new QueryBuilder();

        $pdo = $this->createMock('MockPDO');
        $pdo
            ->expects($this->any())
            ->method('quote')
            ->willReturnCallback(function() {
                $args = func_get_args();

                return "'" . $args[0] . "'";
            });
        $this->pdo = $pdo;

        $this->entityManager = $this->createMock(EntityManager::class);
        $entityFactory = $this->createMock(EntityFactory::class);
        $this->entityFactory = $entityFactory;

        $entityFactory
            ->expects($this->any())
            ->method('create')
            ->willReturnCallback(
                function () use ($metadata) {
                    $args = func_get_args();
                    $className = "tests\\unit\\testData\\DB\\" . $args[0];
                    $defs = $metadata->get($args[0]) ?? [];

                    if (!class_exists($className)) {
                        return new TestEntity($args[0], $defs, $this->entityManager);
                    }

                    return new $className($args[0], $defs, $this->entityManager);
                }
            );

        $this->metadata = $metadata;
        $this->entityFactory = $entityFactory;
        $this->queryComposer = new QueryComposer($pdo, $entityFactory, $metadata);
    }

    public function testUpdate1(): void
    {
        $query = UpdateBuilder::create()
            ->in('Comment')
            ->set(['name' => '1'])
            ->where(['name' => 'post.name'])
            ->join('post')
            ->limit(1)
            ->order('name')
            ->build();

        $sql = $this->queryComposer->composeUpdate($query);

        $expectedSql =
            'UPDATE "comment" SET "name" = \'1\' WHERE "comment"."id" IN ' .
            '(SELECT "comment"."id" AS "id" FROM "comment" ' .
            'JOIN "post" AS "post" ON "comment"."post_id" = "post"."id" AND "post"."deleted" = false ' .
            'WHERE "comment"."name" = \'post.name\' AND "comment"."deleted" = false ' .
            'ORDER BY "comment"."name" ASC LIMIT 1 OFFSET 0 FOR UPDATE)';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelect1()
    {
        $query = SelectBuilder::create()
            ->from('Comment')
            ->select(['name', 'postId', 'postName'])
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "comment"."name" AS "name", "comment"."post_id" AS "postId", "post"."name" AS "postName" ' .
            'FROM "comment" LEFT JOIN "post" AS "post" ON "comment"."post_id" = "post"."id" ' .
            'AND "post"."deleted" = false ' .
            'WHERE "comment"."deleted" = false';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForUpdate(): void
    {
        $query = SelectBuilder::create()
            ->from('Comment')
            ->select(['name', 'postId', 'postName'])
            ->forUpdate()
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "comment"."name" AS "name", "comment"."post_id" AS "postId" ' .
            'FROM "comment" WHERE "comment"."deleted" = false FOR UPDATE';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForShare(): void
    {
        $query = SelectBuilder::create()
            ->from('Comment')
            ->select(['name', 'postId', 'postName'])
            ->forShare()
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "comment"."name" AS "name", "comment"."post_id" AS "postId" ' .
            'FROM "comment" WHERE "comment"."deleted" = false FOR SHARE';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForUpdateNoWait(): void
    {
        $query = SelectBuilder::create()
            ->from('Comment')
            ->select(['name', 'postId', 'postName'])
            ->forUpdate(LockWait::NoWait)
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "comment"."name" AS "name", "comment"."post_id" AS "postId" ' .
            'FROM "comment" WHERE "comment"."deleted" = false FOR UPDATE NOWAIT';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForShareNoWait(): void
    {
        $query = SelectBuilder::create()
            ->from('Comment')
            ->select(['name', 'postId', 'postName'])
            ->forShare(LockWait::NoWait)
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "comment"."name" AS "name", "comment"."post_id" AS "postId" ' .
            'FROM "comment" WHERE "comment"."deleted" = false FOR SHARE NOWAIT';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForUpdateSkipLocked(): void
    {
        $query = SelectBuilder::create()
            ->from('Comment')
            ->select(['name', 'postId', 'postName'])
            ->forUpdate(LockWait::SkipLocked)
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "comment"."name" AS "name", "comment"."post_id" AS "postId" ' .
            'FROM "comment" WHERE "comment"."deleted" = false FOR UPDATE SKIP LOCKED';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForShareSkipLocked(): void
    {
        $query = SelectBuilder::create()
            ->from('Comment')
            ->select(['name', 'postId', 'postName'])
            ->forShare(LockWait::SkipLocked)
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "comment"."name" AS "name", "comment"."post_id" AS "postId" ' .
            'FROM "comment" WHERE "comment"."deleted" = false FOR SHARE SKIP LOCKED';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testDelete1(): void
    {
        $query = DeleteBuilder::create()
            ->from('Account')
            ->where(['name' => 'test'])
            ->build();

        $sql = $this->queryComposer->composeDelete($query);

        $expectedSql =
            "DELETE FROM \"account\" " .
            "WHERE \"account\".\"name\" = 'test'";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testDelete2(): void
    {
        $query = DeleteBuilder::create()
            ->from('Comment')
            ->join('post')
            ->where(['name' => 'post.name'])
            ->limit(1)
            ->order('name')
            ->build();

        $sql = $this->queryComposer->composeDelete($query);

        $expectedSql =
            'DELETE FROM "comment" WHERE "comment"."id" IN ' .
            '(SELECT "comment"."id" AS "id" FROM "comment" ' .
            'JOIN "post" AS "post" ON "comment"."post_id" = "post"."id" AND "post"."deleted" = false ' .
            'WHERE "comment"."name" = \'post.name\' AND "comment"."deleted" = false ' .
            'ORDER BY "comment"."name" ASC LIMIT 1 OFFSET 0)';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testInsertUpdate1(): void
    {
        $query = InsertBuilder::create()
            ->into('PostTag')
            ->columns(['id', 'postId', 'tagId'])
            ->values([
                'id' => '1',
                'postId' => 'post-id',
                'tagId' => 'tag-id',
            ])
            ->updateSet([
                'deleted' => 0
            ])
            ->build();

        $sql = $this->queryComposer->composeInsert($query);

        $expectedSql =
            "INSERT INTO \"post_tag\" (\"id\", \"post_id\", \"tag_id\") VALUES ('1', 'post-id', 'tag-id') " .
            "ON CONFLICT(\"post_id\", \"tag_id\") DO UPDATE SET \"deleted\" = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testInsertUpdate2(): void
    {
        $query = InsertBuilder::create()
            ->into('Account')
            ->columns(['id', 'name'])
            ->values([
                'id' => '1',
                'name' => 'name',
            ])
            ->updateSet([
                'deleted' => 0
            ])
            ->build();

        $sql = $this->queryComposer->composeInsert($query);

        $expectedSql =
            "INSERT INTO \"account\" (\"id\", \"name\") VALUES ('1', 'name') " .
            "ON CONFLICT(\"id\") DO UPDATE SET \"deleted\" = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testAlias4(): void
    {
        $subQuery =
            SelectBuilder::create()
                ->select('id', 'someId')
                ->from('Test')
                ->withDeleted()
                ->build();

        $query = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->leftJoin(
                Join::createWithSubQuery($subQuery, 'sqAlias')
                    ->withConditions(
                        Condition::equal(
                            Expression::alias('sqAlias.someId'),
                            Expression::column('id')
                        )
                    )
            )
            ->withDeleted()
            ->build();

        $expectedSql =
            "SELECT \"post\".\"id\" AS \"id\" FROM \"post\" LEFT JOIN " .
            "(SELECT \"test\".\"id\" AS \"someId\" FROM \"test\") AS \"sqAlias\" ON \"sqAlias\".\"someId\" = \"post\".\"id\"";

        $sql = $this->queryComposer->composeSelect($query);

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectFunctionTz1()
    {
        $query = SelectBuilder::create()
            ->from('Comment')
            ->select(
                Expression::convertTimezone(
                    Expression::column('createdAt'),
                    5.5
                ),
                'createdAt'
            )
            ->withDeleted()
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "comment"."created_at" + INTERVAL \'330 MINUTE\' AS "createdAt" ' .
            'FROM "comment"';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectFunctionTz2()
    {
        $query = SelectBuilder::create()
            ->from('Comment')
            ->select(
                Expression::convertTimezone(
                    Expression::column('createdAt'),
                    -5.5
                ),
                'createdAt'
            )
            ->withDeleted()
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "comment"."created_at" + INTERVAL \'-330 MINUTE\' AS "createdAt" ' .
            'FROM "comment"';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectFunctionTz3()
    {
        $query = SelectBuilder::create()
            ->from('Comment')
            ->select(
                Expression::convertTimezone(
                    Expression::column('createdAt'),
                    5
                ),
                'createdAt'
            )
            ->withDeleted()
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "comment"."created_at" + INTERVAL \'5 HOUR\' AS "createdAt" ' .
            'FROM "comment"';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testDeleteWithAlias()
    {
        $query = $this->queryBuilder
            ->delete()
            ->from('Account', 'a')
            ->where([
                'a.name' => 'test',
            ])
            ->build();

        $sql = $this->queryComposer->compose($query);

        $expectedSql =
            "DELETE FROM \"account\" AS \"a\" " .
            "WHERE \"a\".\"name\" = 'test'";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectExistsInSelectClause(): void
    {
        $subQuery = SelectBuilder::create()
            ->from('StarSubscription')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where([
                'userId' => 'user1',
                'entityType' => 'Contact',
                'entityId:' => 'contact.id',
            ])
            ->withDeleted()
            ->build();

        $query = SelectBuilder::create()
            ->from('Contact', 'contact')
            ->select(['id', 'firstName'])
            ->select(Selection::fromExists($subQuery, 'isStarred'))
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "contact"."id" AS "id", "contact"."first_name" AS "firstName", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" ' .
            'WHERE "star_subscription"."user_id" = \'user1\' ' .
            'AND "star_subscription"."entity_type" = \'Contact\' ' .
            'AND "star_subscription"."entity_id" = "contact"."id") AS "isStarred" ' .
            'FROM "contact" AS "contact" ' .
            'WHERE "contact"."deleted" = false';

        $this->assertEquals($expectedSql, $sql);
        $this->assertStringNotContainsString('LEFT JOIN', $sql);
    }

    public function testSelectExistsInSelectClauseWithCustomFromAlias(): void
    {
        $subQuery = SelectBuilder::create()
            ->from('StarSubscription')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where([
                'userId' => 'user1',
                'entityType' => 'Contact',
                'entityId:' => 'c.id',
            ])
            ->withDeleted()
            ->build();

        $query = SelectBuilder::create()
            ->from('Contact', 'c')
            ->select(['id'])
            ->select(Condition::exists($subQuery), 'isStarred')
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "c"."id" AS "id", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" ' .
            'WHERE "star_subscription"."user_id" = \'user1\' ' .
            'AND "star_subscription"."entity_type" = \'Contact\' ' .
            'AND "star_subscription"."entity_id" = "c"."id") AS "isStarred" ' .
            'FROM "contact" AS "c" ' .
            'WHERE "c"."deleted" = false';

        $this->assertEquals($expectedSql, $sql);
        $this->assertStringNotContainsString('LEFT JOIN', $sql);
    }

    public function testSelectExistsInSelectClauseWithBelongsToRelation(): void
    {
        $subQuery = SelectBuilder::create()
            ->from('StarSubscription')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where([
                'userId' => 'user1',
                'entityType' => 'Comment',
                'entityId:' => 'comment.id',
            ])
            ->withDeleted()
            ->build();

        $query = SelectBuilder::create()
            ->from('Comment', 'comment')
            ->select(['id', 'postName'])
            ->select(Selection::fromExists($subQuery, 'isStarred'))
            ->build();

        $sql = $this->queryComposer->composeSelect($query);

        $expectedSql =
            'SELECT "comment"."id" AS "id", "post"."name" AS "postName", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" ' .
            'WHERE "star_subscription"."user_id" = \'user1\' ' .
            'AND "star_subscription"."entity_type" = \'Comment\' ' .
            'AND "star_subscription"."entity_id" = "comment"."id") AS "isStarred" ' .
            'FROM "comment" AS "comment" ' .
            'LEFT JOIN "post" AS "post" ON "comment"."post_id" = "post"."id" AND "post"."deleted" = false ' .
            'WHERE "comment"."deleted" = false';

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectExistsDroppedInCountAggregation(): void
    {
        $subQuery = SelectBuilder::create()
            ->from('StarSubscription')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where([
                'userId' => 'user1',
                'entityType' => 'Contact',
                'entityId:' => 'contact.id',
            ])
            ->withDeleted()
            ->build();

        $query = SelectBuilder::create()
            ->from('Contact', 'contact')
            ->select(['id', 'firstName'])
            ->select(Selection::fromExists($subQuery, 'isStarred'))
            ->build();

        $raw = $query->getRaw();
        unset($raw['select']);

        $countQuery = SelectBuilder::create()
            ->clone(Select::fromRaw($raw))
            ->select('COUNT:(id)', 'value')
            ->build();

        $sql = $this->queryComposer->composeSelect($countQuery);

        $expectedSql =
            'SELECT COUNT("contact"."id") AS "value" ' .
            'FROM "contact" AS "contact" ' .
            'WHERE "contact"."deleted" = false';

        $this->assertEquals($expectedSql, $sql);
        $this->assertStringNotContainsString('star_subscription', $sql);
    }

    public function testSelectExistsAllFormsAndBelongsToJoinsSafety(): void
    {
        $subQuery = SelectBuilder::create()
            ->from('StarSubscription', 'starSubscription')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where([
                'userId' => 'user1',
                'entityType' => 'Comment',
                'entityId:' => 'comment.id',
            ])
            ->withDeleted()
            ->build();

        $exists = Condition::exists($subQuery);

        $expectedNoAlias =
            'SELECT EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user1\' ' .
            'AND "starSubscription"."entity_type" = \'Comment\' ' .
            'AND "starSubscription"."entity_id" = "comment"."id") ' .
            'FROM "comment" WHERE "comment"."deleted" = false';

        $this->assertSame(
            $expectedNoAlias,
            $this->queryComposer->composeSelect(Select::fromRaw(['from' => 'Comment', 'select' => [$exists]]))
        );
        $this->assertSame(
            $expectedNoAlias,
            $this->queryComposer->composeSelect(Select::fromRaw(['from' => 'Comment', 'select' => [[$exists]]]))
        );
        $this->assertSame(
            $expectedNoAlias,
            $this->queryComposer->composeSelect(Select::fromRaw(['from' => 'Comment', 'select' => [[$exists, '']]]))
        );

        $aliasedQuery = Select::fromRaw([
            'from' => 'Comment',
            'select' => [[$exists, 'isStarred'], 'postName'],
        ]);
        $this->assertSame(
            'SELECT EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user1\' ' .
            'AND "starSubscription"."entity_type" = \'Comment\' ' .
            'AND "starSubscription"."entity_id" = "comment"."id") AS "isStarred", "post"."name" AS "postName" ' .
            'FROM "comment" LEFT JOIN "post" AS "post" ON "comment"."post_id" = "post"."id" AND "post"."deleted" = false ' .
            'WHERE "comment"."deleted" = false',
            $this->queryComposer->composeSelect($aliasedQuery)
        );
    }

    public function testSelectExistsMultiWordUnaliasedAndReservedWordCase(): void
    {
        $kbaSubQuery = SelectBuilder::create()
            ->from('StarSubscription', 'starSubscription')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where([
                'userId' => 'user1',
                'entityType' => 'KnowledgeBaseArticle',
                'entityId:' => 'knowledge_base_article.id',
            ])
            ->withDeleted()
            ->build();

        $kbaQuery = SelectBuilder::create()
            ->from('KnowledgeBaseArticle')
            ->select(['id', 'name'])
            ->select(Selection::fromExists($kbaSubQuery, 'isStarred'))
            ->build();

        $this->assertSame(
            'SELECT "knowledge_base_article"."id" AS "id", "knowledge_base_article"."name" AS "name", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user1\' ' .
            'AND "starSubscription"."entity_type" = \'KnowledgeBaseArticle\' ' .
            'AND "starSubscription"."entity_id" = "knowledge_base_article"."id") AS "isStarred" ' .
            'FROM "knowledge_base_article" WHERE "knowledge_base_article"."deleted" = false',
            $this->queryComposer->composeSelect($kbaQuery)
        );

        $caseSubQuery = SelectBuilder::create()
            ->from('StarSubscription', 'starSubscription')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where([
                'userId' => 'user1',
                'entityType' => 'Case',
                'entityId:' => 'case.id',
            ])
            ->withDeleted()
            ->build();

        $caseQuery = SelectBuilder::create()
            ->from('Case')
            ->select(['id', 'name'])
            ->select(Selection::fromExists($caseSubQuery, 'isStarred'))
            ->build();

        $this->assertSame(
            'SELECT "case"."id" AS "id", "case"."name" AS "name", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user1\' ' .
            'AND "starSubscription"."entity_type" = \'Case\' ' .
            'AND "starSubscription"."entity_id" = "case"."id") AS "isStarred" ' .
            'FROM "case" WHERE "case"."deleted" = false',
            $this->queryComposer->composeSelect($caseQuery)
        );
    }

    public function testSelectExistsInvalidRawItemsThrowRuntimeException(): void
    {
        $subQuery = SelectBuilder::create()
            ->from('StarSubscription', 'starSubscription')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->build();

        $exists = Condition::exists($subQuery);

        foreach ([[[$exists, 123]], [['k' => $exists]]] as $rawSelect) {
            try {
                $this->queryComposer->composeSelect(Select::fromRaw([
                    'from' => 'Contact',
                    'select' => $rawSelect,
                ]));

                $this->fail('Expected RuntimeException for invalid raw select item.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSelectExistsOuterAliasDoesNotCorruptInnerImplicitBelongsToJoin(): void
    {
        // Case 1: Inner query implicitly joins `post` via foreign attribute `postName`
        $subQueryWithForeignSelect = SelectBuilder::create()
            ->from('Comment')
            ->select(['id', 'postName'])
            ->where([
                'post.name' => 'Alpha',
            ])
            ->build();

        $queryWithForeignSelect = SelectBuilder::create()
            ->from('Post', 'outerPost')
            ->select(['id'])
            ->select(Selection::fromExists($subQueryWithForeignSelect, 'hasMatchingComment'))
            ->build();

        $this->assertSame(
            'SELECT "outerPost"."id" AS "id", ' .
            'EXISTS (SELECT "comment"."id" AS "id", "post"."name" AS "postName" ' .
            'FROM "comment" ' .
            'LEFT JOIN "post" AS "post" ON "comment"."post_id" = "post"."id" AND "post"."deleted" = false ' .
            'WHERE "post"."name" = \'Alpha\' AND "comment"."deleted" = false) AS "hasMatchingComment" ' .
            'FROM "post" AS "outerPost" WHERE "outerPost"."deleted" = false',
            $this->queryComposer->composeSelect($queryWithForeignSelect)
        );

        // Case 2: Inner query implicitly joins `post` via default select-all
        $subQuerySelectAll = SelectBuilder::create()
            ->from('Comment')
            ->where([
                'post.name' => 'Beta',
            ])
            ->build();

        $querySelectAll = SelectBuilder::create()
            ->from('Post', 'outerPost')
            ->select(['id'])
            ->select(Selection::fromExists($subQuerySelectAll, 'hasAnyComment'))
            ->build();

        $this->assertSame(
            'SELECT "outerPost"."id" AS "id", ' .
            'EXISTS (SELECT "comment"."id" AS "id", "comment"."post_id" AS "postId", "post"."name" AS "postName", ' .
            '"comment"."name" AS "name", "comment"."deleted" AS "deleted" ' .
            'FROM "comment" ' .
            'LEFT JOIN "post" AS "post" ON "comment"."post_id" = "post"."id" AND "post"."deleted" = false ' .
            'WHERE "post"."name" = \'Beta\' AND "comment"."deleted" = false) AS "hasAnyComment" ' .
            'FROM "post" AS "outerPost" WHERE "outerPost"."deleted" = false',
            $this->queryComposer->composeSelect($querySelectAll)
        );

        // Case 3: Inner query does NOT implicitly join `post` -> correlated reference STILL rewrites to outer alias
        $subQueryCorrelated = SelectBuilder::create()
            ->from('Comment')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where([
                'postId:' => 'post.id',
            ])
            ->build();

        $queryCorrelated = SelectBuilder::create()
            ->from('Post', 'outerPost')
            ->select(['id'])
            ->select(Selection::fromExists($subQueryCorrelated, 'hasChildComment'))
            ->build();

        $this->assertSame(
            'SELECT "outerPost"."id" AS "id", ' .
            'EXISTS (SELECT 1 FROM "comment" ' .
            'WHERE "comment"."post_id" = "outerPost"."id" AND "comment"."deleted" = false) AS "hasChildComment" ' .
            'FROM "post" AS "outerPost" WHERE "outerPost"."deleted" = false',
            $this->queryComposer->composeSelect($queryCorrelated)
        );
    }

    public function testSelectExistsOuterAliasDoesNotCorruptInnerJoinOnComplexExpression(): void
    {
        $subQuery = SelectBuilder::create()
            ->from('Contact')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->join('Account', 'account', [
                'account.id:' => 'contact.id',
            ])
            ->where([
                'account.name' => 'Acme',
            ])
            ->build();

        $query = SelectBuilder::create()
            ->from('Account', 'outerAcc')
            ->select(['id'])
            ->select(Selection::fromExists($subQuery, 'hasContact'))
            ->build();

        $this->assertSame(
            'SELECT "outerAcc"."id" AS "id", ' .
            'EXISTS (SELECT 1 FROM "contact" ' .
            'JOIN "account" AS "account" ON "account"."id" = "contact"."id" ' .
            'WHERE "account"."name" = \'Acme\' AND "contact"."deleted" = false) AS "hasContact" ' .
            'FROM "account" AS "outerAcc" WHERE "outerAcc"."deleted" = false',
            $this->queryComposer->composeSelect($query)
        );
    }

    public function testSelectExistsOuterAliasWithFromLessInnerSubQuery(): void
    {
        $subQuery = SelectBuilder::create()
            ->select(Selection::create(Expression::column('account.id'))->withNoAlias())
            ->build();

        $query = SelectBuilder::create()
            ->from('Account', 'outerAcc')
            ->select(['id'])
            ->select(Selection::fromExists($subQuery, 'hasAcc'))
            ->build();

        $expectedSql =
            'SELECT "outerAcc"."id" AS "id", ' .
            'EXISTS (SELECT "outerAcc"."id") AS "hasAcc" ' .
            'FROM "account" AS "outerAcc" WHERE "outerAcc"."deleted" = false';

        $this->assertSame($expectedSql, $this->queryComposer->composeSelect($query));

        // Even when seed entity for a from-less query has empty entityType '', must not throw RuntimeException
        $emptySeedComposer = new class ($this->pdo, $this->entityFactory, $this->metadata) extends QueryComposer {
            protected function getSeed(?string $entityType): Entity
            {
                if (!$entityType) {
                    return new BaseEntity('', []);
                }

                return parent::getSeed($entityType);
            }
        };

        $this->assertSame($expectedSql, $emptySeedComposer->composeSelect($query));
    }

    public function testSelectExistsOuterAliasedAccountCorrelatedReferenceRewrites(): void
    {
        $subQuery = SelectBuilder::create()
            ->from('StarSubscription', 'starSubscription')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where([
                'userId' => 'user1',
                'entityType' => 'Account',
                'entityId:' => 'account.id',
            ])
            ->withDeleted()
            ->build();

        $query = SelectBuilder::create()
            ->from('Account', 'outerAcc')
            ->select(['id'])
            ->select(Selection::fromExists($subQuery, 'isStarred'))
            ->build();

        $this->assertSame(
            'SELECT "outerAcc"."id" AS "id", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user1\' ' .
            'AND "starSubscription"."entity_type" = \'Account\' ' .
            'AND "starSubscription"."entity_id" = "outerAcc"."id") AS "isStarred" ' .
            'FROM "account" AS "outerAcc" WHERE "outerAcc"."deleted" = false',
            $this->queryComposer->composeSelect($query)
        );
    }

    public function testDeferredJoinEligibleDeepOffsetWithBelongsToAndSelectExists(): void
    {
        $starSubQuery = SelectBuilder::create()
            ->from('StarSubscription', 'starSubscription')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where([
                'userId' => 'user1',
                'entityType' => 'DeferredAccount',
                'entityId:' => 'deferred_account.id',
            ])
            ->withDeleted()
            ->build();

        // Mirrors list_account_deep_offset on PostgreSQL: double quotes, LIMIT 50 OFFSET 20000, no USE INDEX.
        $query = SelectBuilder::create()
            ->from('DeferredAccount')
            ->select(['id', 'name', 'assignedUserName'])
            ->select(Selection::fromExists($starSubQuery, 'isStarred'))
            ->useIndex('createdAt')
            ->order('createdAt', 'DESC')
            ->order('id', 'DESC')
            ->limit(20000, 50)
            ->build();

        $expectedSql =
            'SELECT "deferred_account"."id" AS "id", "deferred_account"."name" AS "name", ' .
            '"assignedUser"."name" AS "assignedUserName", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user1\' ' .
            'AND "starSubscription"."entity_type" = \'DeferredAccount\' ' .
            'AND "starSubscription"."entity_id" = "deferred_account"."id") AS "isStarred" ' .
            'FROM (SELECT "deferred_account"."id" AS "id" FROM "deferred_account" ' .
            'WHERE "deferred_account"."deleted" = false ' .
            'ORDER BY "deferred_account"."created_at" DESC, "deferred_account"."id" DESC LIMIT 50 OFFSET 20000) ' .
            'AS "_espo_lrl" ' .
            'JOIN "deferred_account" AS "deferred_account" ON "deferred_account"."id" = "_espo_lrl"."id" ' .
            'LEFT JOIN "account" AS "assignedUser" ON "deferred_account"."assigned_user_id" = "assignedUser"."id" ' .
            'AND "assignedUser"."deleted" = false ' .
            'ORDER BY "deferred_account"."created_at" DESC, "deferred_account"."id" DESC';

        $this->assertSame($expectedSql, $this->queryComposer->composeSelect($query));
    }

    public function testDeferredJoinEmptyWhereCustomAliasAndAliasCollision(): void
    {
        // Empty WHERE (withDeleted) must not emit empty WHERE clause.
        $emptyWhereQuery = SelectBuilder::create()
            ->from('Account')
            ->select(['id', 'name'])
            ->withDeleted()
            ->order('name', 'ASC')
            ->limit(2000, 25)
            ->build();

        $this->assertSame(
            'SELECT "account"."id" AS "id", "account"."name" AS "name" ' .
            'FROM (SELECT "account"."id" AS "id" FROM "account" ORDER BY "account"."name" ASC LIMIT 25 OFFSET 2000) ' .
            'AS "_espo_lrl" ' .
            'JOIN "account" AS "account" ON "account"."id" = "_espo_lrl"."id" ' .
            'ORDER BY "account"."name" ASC',
            $this->queryComposer->composeSelect($emptyWhereQuery)
        );

        // Derived alias collision with fromAlias `_espo_lrl` -> `_espo_lrl_1`.
        $collisionQuery = SelectBuilder::create()
            ->from('Account', '_espo_lrl')
            ->select(['id', 'name'])
            ->order('name', 'ASC')
            ->limit(1000, 10)
            ->build();

        $this->assertSame(
            'SELECT "_espo_lrl"."id" AS "id", "_espo_lrl"."name" AS "name" ' .
            'FROM (SELECT "_espo_lrl"."id" AS "id" FROM "account" AS "_espo_lrl" ' .
            'WHERE "_espo_lrl"."deleted" = false ' .
            'ORDER BY "_espo_lrl"."name" ASC LIMIT 10 OFFSET 1000) AS "_espo_lrl_1" ' .
            'JOIN "account" AS "_espo_lrl" ON "_espo_lrl"."id" = "_espo_lrl_1"."id" ' .
            'ORDER BY "_espo_lrl"."name" ASC',
            $this->queryComposer->composeSelect($collisionQuery)
        );
    }

    public function testDeferredJoinBelowThresholdAndIneligibleCasesUnchanged(): void
    {
        // Below threshold (OFFSET 999)
        $belowThresholdSql = $this->queryComposer->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->order('name', 'DESC')
                ->limit(999, 50)
                ->build()
        );
        $this->assertSame(
            'SELECT "comment"."id" AS "id", "comment"."name" AS "name", "post"."name" AS "postName" ' .
            'FROM "comment" LEFT JOIN "post" AS "post" ON "comment"."post_id" = "post"."id" ' .
            'AND "post"."deleted" = false ' .
            'WHERE "comment"."deleted" = false ORDER BY "comment"."name" DESC LIMIT 50 OFFSET 999',
            $belowThresholdSql
        );

        // DISTINCT, GROUP BY, HAVING, FOR UPDATE, FOR SHARE, explicit joins, HAS_ONE, WHERE/ORDER foreign, SELECT id
        $cases = [
            'distinct' => SelectBuilder::create()
                ->from('Comment')->select(['id', 'name', 'postName'])->distinct()->order('name')->limit(2000, 50)->build(),
            'groupBy' => SelectBuilder::create()
                ->from('Comment')->select(['id', 'name'])->group('id')->group('name')->order('name')->limit(2000, 50)->build(),
            'having' => SelectBuilder::create()
                ->from('Comment')->select(['id', 'name'])->having(['name' => 'a'])->order('name')->limit(2000, 50)->build(),
            'forUpdate' => SelectBuilder::create()
                ->from('Comment')->select(['id', 'name', 'postName'])->order('name')->limit(2000, 50)->forUpdate()->build(),
            'forShare' => SelectBuilder::create()
                ->from('Comment')->select(['id', 'name', 'postName'])->order('name')->limit(2000, 50)->forShare()->build(),
            'explicitLeftJoin' => SelectBuilder::create()
                ->from('Comment')->select(['id', 'name', 'postName'])->leftJoin('post')->order('name')->limit(2000, 50)->build(),
            'explicitJoin' => SelectBuilder::create()
                ->from('Comment')->select(['id', 'name'])->join('post')->order('name')->limit(2000, 50)->build(),
            'whereForeign' => SelectBuilder::create()
                ->from('Comment')->select(['id', 'name', 'postName'])->where(['postName' => 'a'])->order('name')->limit(2000, 50)->build(),
            'whereAlias' => SelectBuilder::create()
                ->from('Comment')->select(['id', 'name', 'postName'])->where(['post.name' => 'a'])->order('name')->limit(2000, 50)->build(),
            'orderForeign' => SelectBuilder::create()
                ->from('Comment')->select(['id', 'name', 'postName'])->order('postName')->limit(2000, 50)->build(),
            'orderPositional' => SelectBuilder::create()
                ->from('Comment')->select(['id', 'name', 'postName'])->order([1])->limit(2000, 50)->build(),
            'hasOneImplicit' => SelectBuilder::create()
                ->from('DeferredAccount')->select(['id', 'name', 'originalLeadName'])->order('createdAt', 'DESC')->limit(2000, 50)->build(),
            'hasOneSelectAll' => SelectBuilder::create()
                ->from('DeferredAccount')->order('createdAt', 'DESC')->limit(2000, 50)->build(),
            'nonIdForeignKey' => SelectBuilder::create()
                ->from('DeferredAccount')->select(['id', 'name', 'customFkRelName'])->order('createdAt', 'DESC')->limit(2000, 50)->build(),
            'idOnly' => SelectBuilder::create()
                ->from('Account')->select(['id'])->order('name')->limit(20000, 50)->build(),
            'withRecursive' => SelectBuilder::create()
                ->from('Account')->select(['id', 'name'])
                ->withRecursive(
                    UnionBuilder::create()
                        ->query(SelectBuilder::create()->from('Category')->select(['id', 'parentId'])->build())
                        ->query(SelectBuilder::create()->from('Category')->select(['id', 'parentId'])->build())
                        ->build(),
                    'Tree'
                )
                ->order('name')->limit(2000, 50)->build(),
        ];

        foreach ($cases as $label => $q) {
            $this->assertStringNotContainsString(
                '_espo_lrl',
                $this->queryComposer->composeSelect($q),
                "Expected deferred join NOT to activate for case: $label"
            );
        }
    }

    public function testDeferredJoinRedTeamRegressions(): void
    {
        // Catch #1: extraAdditionalSelect & additionalSelectColumns
        $extraSelectSql = $this->queryComposer->composeSelect(
            Select::fromRaw([
                'from' => 'Account',
                'select' => ['id', 'name'],
                'extraAdditionalSelect' => ['COUNT:id'],
                'orderBy' => 'name',
                'order' => 'ASC',
                'offset' => 2000,
                'limit' => 50,
            ])
        );
        $this->assertStringNotContainsString('_espo_lrl', $extraSelectSql);

        $additionalColsSql = $this->queryComposer->composeSelect(
            Select::fromRaw([
                'from' => 'Account',
                'select' => ['id', 'name'],
                'additionalSelectColumns' => ['COUNT:id'],
                'orderBy' => 'name',
                'order' => 'ASC',
                'offset' => 2000,
                'limit' => 50,
            ])
        );
        $this->assertStringNotContainsString('_espo_lrl', $additionalColsSql);

        // Catch #2: nested subquery with offset >= 1000 referencing grandparent column must NOT emit _espo_lrl
        $grandparentCorrelatedExists = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where(['n.parentId:' => 'outerPost.id'])
            ->withDeleted()
            ->build();

        $nestedDeepSub = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select(['id', 'name'])
            ->where(Condition::exists($grandparentCorrelatedExists))
            ->order('c.name', 'ASC')
            ->limit(2000, 50)
            ->build();

        $whereExistsSql = $this->queryComposer->composeSelect(
            SelectBuilder::create()
                ->from('Post', 'outerPost')
                ->select(['id', 'name'])
                ->where(Condition::exists($nestedDeepSub))
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $whereExistsSql);

        // Catch #3: derived-table JOIN target aliased to outer `post` + sequential ON before shadowing
        $derivedTarget = SelectBuilder::create()
            ->from('Account', 'a')
            ->select(['id'])
            ->where(['a.name:' => 'post.name'])
            ->withDeleted()
            ->build();

        $subDerivedShadow = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->join(
                Join::create($derivedTarget, 'post')
                    ->withConditions(Condition::equal(Expression::column('id'), Expression::column('n.id')))
            )
            ->withDeleted()
            ->build();

        $this->assertStringNotContainsString(
            '_espo_lrl',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(['id', 'name', 'postName'])
                    ->where(Condition::exists($subDerivedShadow))
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            )
        );

        $subSequentialOn = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->join('Account', 'a', ['a.name:' => 'post.name'])
            ->join('Post', 'post', ['id:' => 'n.parentId'])
            ->withDeleted()
            ->build();

        $this->assertStringNotContainsString(
            '_espo_lrl',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(['id', 'name', 'postName'])
                    ->where(Condition::exists($subSequentialOn))
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            )
        );

        // Catch #4: $isNotValue array
        $this->assertStringNotContainsString(
            '_espo_lrl',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(['id', 'name', 'postName'])
                    ->where(['name:' => ['post.name', 'name']])
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            )
        );

        // Catch #5: whitespace after ':' and LIST: value containing ':'
        foreach (['TRIM: (COUNT:(id))', 'TRIM:(COUNT:(id)) ', 'ADD:(1, COUNT: (id))'] as $expr) {
            $this->assertStringNotContainsString(
                '_espo_lrl',
                $this->queryComposer->composeSelect(
                    SelectBuilder::create()
                        ->from('Account')
                        ->select([[$expr, 'x'], 'name'])
                        ->order('name', 'ASC')
                        ->limit(2000, 50)
                        ->build()
                ),
                "Failed for select expr: '$expr'"
            );
        }

        $subListColon = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->order('LIST:post.name:09:00,10:00')
            ->withDeleted()
            ->build();

        $this->assertStringNotContainsString(
            '_espo_lrl',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(['id', 'name', 'postName'])
                    ->where(Condition::exists($subListColon))
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            )
        );

        // Catch #6: custom 'select' metadata + non-allowlisted STRING_AGG via FunctionConverterFactory
        $this->assertStringNotContainsString(
            '_espo_lrl',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('DeferredCustomAgg')
                    ->select(['id', 'aggCount'])
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            )
        );

        $stringAggConverter = $this->createMock(FunctionConverter::class);
        $stringAggConverter
            ->expects($this->any())
            ->method('convert')
            ->willReturn("STRING_AGG(\"account\".\"name\", ',')");

        $functionConverterFactory = $this->createMock(FunctionConverterFactory::class);
        $functionConverterFactory
            ->expects($this->any())
            ->method('isCreatable')
            ->with('STRING_AGG')
            ->willReturn(true);
        $functionConverterFactory
            ->expects($this->any())
            ->method('create')
            ->with('STRING_AGG')
            ->willReturn($stringAggConverter);

        $customComposer = new QueryComposer($this->pdo, $this->entityFactory, $this->metadata, $functionConverterFactory);
        $this->assertStringNotContainsString(
            '_espo_lrl',
            $customComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Account')
                    ->select([["STRING_AGG:(name, ',')", 'names'], 'id'])
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            )
        );

        // Catch #6 positive: safe PersonName-style 'select' + FOREIGN 'selectForeign' stays eligible
        $this->assertStringContainsString(
            'AS "_espo_lrl"',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('DeferredPerson')
                    ->select(['id', 'name', 'assignedPersonName'])
                    ->order('createdAt', 'DESC')
                    ->limit(2000, 50)
                    ->build()
            )
        );

        // Catch #7: limit > 500 or limit > offset -> falls back; limit == 500 stays eligible
        $this->assertStringNotContainsString(
            '_espo_lrl',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Account')
                    ->select(['id', 'name'])
                    ->order('name', 'ASC')
                    ->limit(2000, 501)
                    ->build()
            )
        );
        $this->assertStringNotContainsString(
            '_espo_lrl',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Account')
                    ->select(['id', 'name'])
                    ->order('name', 'ASC')
                    ->limit(1000, 1001)
                    ->build()
            )
        );
        $this->assertStringContainsString(
            'AS "_espo_lrl"',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Account')
                    ->select(['id', 'name'])
                    ->order('name', 'ASC')
                    ->limit(2000, 500)
                    ->build()
            )
        );

        // R2 Catch #1: Expression::alias('post.name') ('#post.name') inside subquery WHERE -> falls back
        $subHashAlias = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->where(Condition::equal(Expression::column('n.name'), Expression::alias('post.name')))
            ->withDeleted()
            ->build();

        $this->assertStringNotContainsString(
            '_espo_lrl',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(['id', 'name', 'postName'])
                    ->where(Condition::exists($subHashAlias))
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            )
        );

        // R2 Catch #2: foreign attribute 'postName' in subquery RHS and complex LHS -> falls back
        $subForeignRhs = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select(['id'])
            ->where(['c.name:' => 'postName'])
            ->withDeleted()
            ->build();

        $this->assertStringNotContainsString(
            '_espo_lrl',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(['id', 'name', 'postName'])
                    ->where(Condition::exists($subForeignRhs))
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            )
        );

        $subForeignComplex = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select(['id'])
            ->where(['LOWER:(postName)' => 'foo'])
            ->withDeleted()
            ->build();

        $this->assertStringNotContainsString(
            '_espo_lrl',
            $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(['id', 'name', 'postName'])
                    ->where(Condition::exists($subForeignComplex))
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            )
        );
    }

    public function testDeferredJoinSelectHashAliasExpressionFallback(): void
    {
        // Bug #1: unqualified `#`-prefixed alias expression in SELECT causes ambiguous column error
        // when deferred join projects `"_espo_lrl"."id"` alongside `JOIN "account" AS "account"`.
        foreach ([
            ['id', ['#id', 'rawId']],
            ['id', ['LOWER:(#id)', 'lowerId']],
        ] as $idx => $select) {
            $sql = $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Account')
                    ->select($select)
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            );

            $this->assertStringNotContainsString(
                '_espo_lrl',
                $sql,
                'Deferred join must fall back for #-prefixed SELECT expression case #' . $idx,
            );
        }

        $aliasObjSql = $this->queryComposer->composeSelect(
            SelectBuilder::create()
                ->from('Account')
                ->select('id')
                ->select(Expression::alias('id'), 'rawId')
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );

        $this->assertStringNotContainsString('_espo_lrl', $aliasObjSql);
    }

    public function testDeferredJoinNestedRawSubqueryEntityTypeFallback(): void
    {
        // Bug #2a: nested raw `=s` with `entityType` + `selectParams` referencing foreign `accountName`
        // correlates to outer `Case`'s implicit `LEFT JOIN "account"` -> must fall back.
        $subExistsIn = SelectBuilder::create()
            ->from('Contact')
            ->select(['id'])
            ->where([
                'id=s' => [
                    'entityType' => 'Opportunity',
                    'selectParams' => [
                        'select' => ['id'],
                        'whereClause' => ['accountName' => 'Acme'],
                    ],
                ],
            ])
            ->withDeleted()
            ->build();

        $sqlIn = $this->queryComposer->composeSelect(
            SelectBuilder::create()
                ->from('Case')
                ->select(['id', 'name', 'accountName'])
                ->where(Condition::exists($subExistsIn))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $sqlIn);

        // Bug #2b: `!=s` variant with `entityType` + `selectParams` referencing foreign `accountName`.
        $subExistsNotIn = SelectBuilder::create()
            ->from('Contact')
            ->select(['id'])
            ->where([
                'id!=s' => [
                    'entityType' => 'Opportunity',
                    'selectParams' => [
                        'select' => ['id'],
                        'whereClause' => ['accountName' => 'Acme'],
                    ],
                ],
            ])
            ->withDeleted()
            ->build();

        $sqlNotIn = $this->queryComposer->composeSelect(
            SelectBuilder::create()
                ->from('Case')
                ->select(['id', 'name', 'accountName'])
                ->where(Condition::exists($subExistsNotIn))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $sqlNotIn);

        // Bug #2c: nested raw `=s` omitting both `from` and `entityType` inherits enclosing subquery entity.
        $subInheritEntity = SelectBuilder::create()
            ->from('Opportunity', 'opp')
            ->select(['id'])
            ->where([
                'opp.id=s' => [
                    'selectParams' => [
                        'select' => ['id'],
                        'whereClause' => ['accountName' => 'Acme'],
                    ],
                ],
            ])
            ->withDeleted()
            ->build();

        $sqlInherit = $this->queryComposer->composeSelect(
            SelectBuilder::create()
                ->from('Case')
                ->select(['id', 'name', 'accountName'])
                ->where(Condition::exists($subInheritEntity))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $sqlInherit);

        // Bug #2d: nested raw `=s` with `entityType` targeting custom `where` attribute (`Contact.name`).
        $subCustomWhere = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->where([
                'n.parentId=s' => [
                    'entityType' => 'Contact',
                    'selectParams' => [
                        'select' => ['id'],
                        'whereClause' => ['name*' => '%Acme%'],
                    ],
                ],
            ])
            ->withDeleted()
            ->build();

        $sqlCustomWhere = $this->queryComposer->composeSelect(
            SelectBuilder::create()
                ->from('Case')
                ->select(['id', 'name', 'accountName'])
                ->where(Condition::exists($subCustomWhere))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $sqlCustomWhere);

        // Positive control: safe nested raw `=s` without outer-alias or custom-where references stays eligible.
        $subSafe = SelectBuilder::create()
            ->from('Contact')
            ->select(['id'])
            ->where([
                'id=s' => [
                    'entityType' => 'Opportunity',
                    'selectParams' => [
                        'select' => ['id'],
                        'whereClause' => ['name' => 'Acme'],
                    ],
                ],
            ])
            ->withDeleted()
            ->build();

        $sqlSafe = $this->queryComposer->composeSelect(
            SelectBuilder::create()
                ->from('Case')
                ->select(['id', 'name', 'accountName'])
                ->where(Condition::exists($subSafe))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringContainsString('AS "_espo_lrl"', $sqlSafe);
    }

    public function testR5F3BackslashExpressionInjectionBlockedInPostgresql(): void
    {
        $concatQuery = SelectBuilder::create()
            ->from('Account')
            ->select(Expression::concat('a\\', ', name, '), 'leaked')
            ->build();
        $concatSql = $this->queryComposer->composeSelect($concatQuery);
        $this->assertStringNotContainsString('"account"."name"', $concatSql);

        $inQuery = SelectBuilder::create()
            ->from('Account')
            ->select('id')
            ->where(Expression::in(Expression::column('name'), ['a\\', ', name']))
            ->build();
        $inSql = $this->queryComposer->composeSelect($inQuery);
        $this->assertStringNotContainsString(', "account"."name"', $inSql);
    }

    public function testR12F1F2F3PostgresqlIdentifierListAndTzInjectionBlocked(): void
    {
        // 1. R12-F1: quoteIdentifier() must double embedded double-quotes in select aliases & auto-aliases.
        $aliasQuery = SelectBuilder::create()
            ->from('Account')
            ->select('id', 'x", (SELECT 1) AS "y')
            ->build();
        $aliasSql = $this->queryComposer->composeSelect($aliasQuery);
        $this->assertStringContainsString(
            'AS "x"", (SELECT 1) AS ""y"',
            $aliasSql,
            'R12-F1: Embedded double quotes in PostgreSQL identifiers must be escaped by doubling.'
        );

        $autoAliasQuery = SelectBuilder::create()
            ->from('Account')
            ->select(Expression::create('CONCAT:("a", name)'))
            ->build();
        $autoAliasSql = $this->queryComposer->composeSelect($autoAliasQuery);
        $this->assertStringContainsString(
            'AS "CONCAT:(""a"", name)"',
            $autoAliasSql,
            'R12-F1: Auto-generated alias containing double quotes must produce valid PostgreSQL SQL.'
        );

        // CTE name sanitization & Union ORDER BY direction allowlist.
        $cteUnion = \Espo\ORM\Query\UnionBuilder::create()
            ->all()
            ->query(SelectBuilder::create()->from('Account')->select('id')->build())
            ->build();
        $cteQuery = SelectBuilder::create()
            ->from('Account')
            ->select('id')
            ->withRecursive($cteUnion, 'cte" as (select 1), "x')
            ->build();
        $cteSql = $this->queryComposer->composeSelect($cteQuery);
        $this->assertStringNotContainsString('"cte" as (select 1)', $cteSql);

        $unionQuery = \Espo\ORM\Query\Union::fromRaw([
            'queries' => [
                SelectBuilder::create()->from('Account')->select('id')->build(),
            ],
            'orderBy' => [
                ['id', 'DESC; DROP TABLE account'],
            ],
        ]);
        $unionSql = $this->queryComposer->composeUnion($unionQuery);
        $this->assertStringNotContainsString('DROP TABLE', $unionSql);
        $this->assertStringEndsWith('ORDER BY "id" ASC', $unionSql);

        // 2. R12-F2 / QA 01:04 F1: LIST: with apostrophes, trailing backslash, and colons on PostgreSQL.
        // Simulate real PostgreSQL PDO::quote (doubles single quotes, leaves backslashes unescaped).
        $pgPdo = $this->createMock('MockPDO');
        $pgPdo->method('quote')->willReturnCallback(
            static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'"
        );
        $pgComposer = new \Espo\ORM\QueryComposer\PostgresqlQueryComposer(
            $pgPdo,
            $this->entityFactory,
            $this->metadata,
        );

        $aposListQuery = SelectBuilder::create()
            ->from('Account')
            ->select('id')
            ->order("LIST:name:O'Brien,secret'")
            ->build();
        $aposSql = $pgComposer->composeSelect($aposListQuery);
        $this->assertStringNotContainsString(
            '"account"."secret"',
            $aposSql,
            'R12-F2: PostgreSQL LIST: apostrophe must not fall through to column resolution.'
        );
        $this->assertStringNotContainsString('"account"."o_brien"', $aposSql);
        $this->assertStringContainsString("'O''Brien'", $aposSql);

        $bsListQuery = SelectBuilder::create()
            ->from('Account')
            ->select('id')
            ->order("LIST:name:_COMMA_secret_COMMA_,a\\")
            ->build();
        $bsSql = $pgComposer->composeSelect($bsListQuery);
        $this->assertStringNotContainsString(
            '"account"."secret"',
            $bsSql,
            'R12-F2: PostgreSQL LIST: trailing backslash must not split arguments into column references.'
        );

        $colonListQuery = SelectBuilder::create()
            ->from('Account')
            ->select('id')
            ->order('LIST:name:A:B,C')
            ->build();
        $colonSql = $pgComposer->composeSelect($colonListQuery);
        $this->assertStringContainsString("'A:B'", $colonSql);

        // 3. R12-F3 / QA 01:04 F2: PostgreSQL TZ: must reject non-numeric / SQLi expressions and round minutes.
        $tzInjectedThrown = false;
        try {
            $pgComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(Expression::create("TZ:(createdAt, EQUAL:('1 HOUR', 'x'))"), 't')
                    ->build()
            );
        } catch (\RuntimeException) {
            $tzInjectedThrown = true;
        }
        $this->assertTrue(
            $tzInjectedThrown,
            'R12-F3: PostgreSQL TZ: must reject non-numeric/injected second arguments.'
        );

        $tzRoundedSql = $pgComposer->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(Expression::create("TZ:(createdAt, '5.3')"), 't')
                ->build()
        );
        $this->assertStringContainsString("INTERVAL '318 MINUTE'", $tzRoundedSql);

        $tzHalfSql = $pgComposer->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(Expression::create("TZ:(createdAt, '-2.5')"), 't')
                ->build()
        );
        $this->assertStringContainsString("INTERVAL '-150 MINUTE'", $tzHalfSql);

        // 4. R12 R2 blockers: falsy/empty function names (!:, 0:) & TZ: extreme/out-of-range offsets.
        foreach (
            [
                "!:('name', '')",
                "0:('name', '')",
                " :('name', '')=",
                ":('name', '')=",
                ":name",
                "CONCAT:(name, :('name', ''))",
                "!:('post', '.name')",
            ] as $falsyFnExpr
        ) {
            $thrown = false;
            try {
                $pgComposer->composeSelect(
                    SelectBuilder::create()
                        ->from('Comment')
                        ->select('id')
                        ->where([$falsyFnExpr => 'x'])
                        ->build()
                );
            } catch (\RuntimeException) {
                $thrown = true;
            }
            $this->assertTrue(
                $thrown,
                "R12 R2: PostgreSQL falsy/empty function expression '{$falsyFnExpr}' must throw RuntimeException."
            );
        }

        foreach (['1e307', '1.6e17', '1e18', '100', '-25'] as $badOffset) {
            $thrown = false;
            try {
                $pgComposer->composeSelect(
                    SelectBuilder::create()
                        ->from('Comment')
                        ->select(Expression::create("TZ:(createdAt, '{$badOffset}')"), 't')
                        ->build()
                );
            } catch (\RuntimeException) {
                $thrown = true;
            }
            $this->assertTrue(
                $thrown,
                "R12 R2: PostgreSQL TZ: must reject out-of-range/overflow offset '{$badOffset}'."
            );
        }
    }

    public function testR17F4DeleteWithAliasAndJoinPreservesFromAliasAndWeekUsesIsoYear(): void
    {
        // 1. R17-F4 / QA 05:15 MEDIUM #1: Aliased DELETE with JOIN (e.g. CategoryTree::afterSave() move-node)
        //    must preserve fromAlias inside the rewritten IN (SELECT ...) subquery so JOIN/WHERE references
        //    resolve inside the subquery rather than crashing with PostgreSQL 42P01.
        $deleteQuery = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->join('post', 'p')
            ->where(['a.name' => 'moved', 'p.name' => 'root'])
            ->build();

        $deleteSql = $this->queryComposer->composeDelete($deleteQuery);

        $this->assertStringContainsString(
            'DELETE FROM "comment" AS "a" WHERE "a"."id" IN (SELECT "a"."id" AS "id" FROM "comment" AS "a" ',
            $deleteSql,
            'R17-F4: PostgresqlQueryComposer::composeDelete() must pass fromAlias into the rewritten subquery.'
        );
        $this->assertStringContainsString(
            'JOIN "post" AS "p" ON "a"."post_id" = "p"."id"',
            $deleteSql
        );

        // 2. R17-F4: WEEK / WEEK_0 / WEEK_1 must pair ISO week ('IW') with ISO week-numbering year ('IYYY'),
        //    not calendar year ('YYYY') which corrupts year-boundary dates (e.g. 2025-12-29 -> 2025/1 vs 2026/1).
        foreach (['WEEK', 'WEEK_0', 'WEEK_1'] as $fn) {
            $weekSql = $this->queryComposer->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(Expression::create("{$fn}:(createdAt)"), 'w')
                    ->build()
            );

            $this->assertStringContainsString(
                "TO_CHAR(\"comment\".\"created_at\", 'IYYY')",
                $weekSql,
                "R17-F4: {$fn} must use ISO week-year 'IYYY' alongside 'IW'."
            );
            $this->assertStringNotContainsString(
                "TO_CHAR(\"comment\".\"created_at\", 'YYYY')",
                $weekSql
            );
        }

        $literalWeekSql = $this->queryComposer->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(Expression::create("WEEK:('2025-12-29')"), 'w')
                ->build()
        );
        $this->assertStringContainsString("TO_CHAR(DATE '2025-12-29', 'IYYY')", $literalWeekSql);
    }

    public function testR21F1DeleteAndUpdateWithExplicitDeletedWhereDoNotInjectDeletedFalse(): void
    {
        // 1. DeleteBuilder with Cond::equal(column('deleted'), true) + LIMIT must not inject contradictory deleted = false.
        $delCond = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(Condition::equal(Expression::column('deleted'), true))
            ->limit(100)
            ->build();
        $delCondSql = $this->queryComposer->composeDelete($delCond);
        $this->assertStringNotContainsString('"a"."deleted" = false', $delCondSql);
        $this->assertStringContainsString('"a"."deleted" = true', $delCondSql);

        // 2. DeleteBuilder with aliased ['a.deleted' => true] + LIMIT must not inject contradictory deleted = false.
        $delAliased = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(['a.deleted' => true])
            ->limit(100)
            ->build();
        $delAliasedSql = $this->queryComposer->composeDelete($delAliased);
        $this->assertStringNotContainsString('"a"."deleted" = false', $delAliasedSql);
        $this->assertStringContainsString('"a"."deleted" = true', $delAliasedSql);

        // 3. Nested OR referencing deleted must not inject contradictory deleted = false.
        $delOr = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(Condition::or(
                Condition::equal(Expression::column('a.deleted'), true),
                Condition::equal(Expression::column('a.name'), 'old'),
            ))
            ->limit(50)
            ->build();
        $delOrSql = $this->queryComposer->composeDelete($delOr);
        $this->assertStringNotContainsString('"a"."deleted" = false', $delOrSql);

        // 4. UpdateBuilder with Cond::equal(column('deleted'), true) + LIMIT must not inject contradictory deleted = false.
        $updCond = UpdateBuilder::create()
            ->in('Comment')
            ->set(['name' => 'purged'])
            ->where(Condition::equal(Expression::column('deleted'), true))
            ->limit(100)
            ->build();
        $updCondSql = $this->queryComposer->composeUpdate($updCond);
        $this->assertStringNotContainsString('"comment"."deleted" = false', $updCondSql);
        $this->assertStringContainsString('"comment"."deleted" = true', $updCondSql);

        // 5. Joined table's post.deleted does NOT suppress comment.deleted = false (preserves upstream testDelete2 semantics).
        $delJoinForeign = DeleteBuilder::create()
            ->from('Comment')
            ->join('post')
            ->where(['post.deleted' => true])
            ->limit(10)
            ->build();
        $delJoinForeignSql = $this->queryComposer->composeDelete($delJoinForeign);
        $this->assertStringContainsString('"comment"."deleted" = false', $delJoinForeignSql);

        // 6. R1 Blocker #1: String literals containing 'deleted' must NOT suppress outer deleted = false.
        $delLiteral = DeleteBuilder::create()
            ->from('Comment')
            ->where(Condition::equal(Expression::column('name'), 'deleted'))
            ->limit(10)
            ->build();
        $this->assertStringContainsString('"comment"."deleted" = false', $this->queryComposer->composeDelete($delLiteral));

        $delExprLiteral = DeleteBuilder::create()
            ->from('Comment')
            ->where(["EQUAL:(name, 'deleted'):" => null])
            ->limit(10)
            ->build();
        $this->assertStringContainsString('"comment"."deleted" = false', $this->queryComposer->composeDelete($delExprLiteral));

        // 7. R1 Blocker #2: Raw array subqueries (EXISTS, =s) referencing foreign deleted must NOT suppress outer deleted = false.
        $delExistsForeign = DeleteBuilder::create()
            ->from('Comment')
            ->where([
                'EXISTS' => [
                    'from' => 'Post',
                    'whereClause' => ['deleted' => true],
                ],
            ])
            ->limit(10)
            ->build();
        $this->assertStringContainsString('"comment"."deleted" = false', $this->queryComposer->composeDelete($delExistsForeign));

        $delInSubForeign = DeleteBuilder::create()
            ->from('Comment')
            ->where([
                'postId=s' => [
                    'from' => 'Post',
                    'select' => ['id'],
                    'whereClause' => ['deleted' => true],
                ],
            ])
            ->limit(10)
            ->build();
        $this->assertStringContainsString('"comment"."deleted" = false', $this->queryComposer->composeDelete($delInSubForeign));

        // 8. R1 Blocker #3: Expression column, Cond::not, RHS deleted, positional string, and paren-less NOT:deleted.
        $delExprCol = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(['deleted:' => null])
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delExprCol));

        $delNotExpr = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(Condition::not(Expression::column('deleted')))
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delNotExpr));

        $delExprVal = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(Condition::equal(Expression::column('deleted'), Expression::value(true)))
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delExprVal));

        $delRhs = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(Condition::equal(Expression::value(true), Expression::column('deleted')))
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delRhs));

        $delParenLess = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(['NOT:deleted:' => null])
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delParenLess));

        // 9. R1 Blocker #4: Multi-word entity snake_case table alias (toDb) & aliased self-join isolation.
        $delMultiWord = DeleteBuilder::create()
            ->from('PostTag')
            ->where(['post_tag.deleted' => true])
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"post_tag"."deleted" = false', $this->queryComposer->composeDelete($delMultiWord));

        $delSelfJoin = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->join('Comment', 'comment')
            ->where(['comment.deleted' => true])
            ->limit(10)
            ->build();
        $this->assertStringContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delSelfJoin));

        // 10. QA 13:46 M4: Aliases/attributes needing sanitize() or toDb() normalization (e.g. my-alias.deleted, @a.deleted, a.Deleted).
        $delDashAlias = DeleteBuilder::create()
            ->from('Comment', 'my-alias')
            ->where(['my-alias.deleted' => true])
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"myalias"."deleted" = false', $this->queryComposer->composeDelete($delDashAlias));

        $delAtAlias = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(['@a.deleted' => true])
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delAtAlias));

        $delUpperAttr = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(['a.Deleted' => true])
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delUpperAttr));

        // 11. R1 Blockers: empty-sanitized identifiers must never crash toDb(''); non-complex 'Deleted'
        //     must retain deleted=false; complex EQUAL:(Deleted, true), @.deleted, and a.deleted.extra suppress it.
        foreach ([['' => 'x'], ['---' => 'x'], ['a.' => 'x'], ['a.---' => 'x'], ['EQUAL:(a.name, *):' => null]] as $edgeWhere) {
            $delEdge = DeleteBuilder::create()
                ->from('Comment', 'a')
                ->where($edgeWhere)
                ->limit(10)
                ->build();
            $this->assertStringContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delEdge));
        }

        $delNonComplexUpper = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(['OR' => ['Deleted' => true, 'name' => 'foo']])
            ->limit(10)
            ->build();
        $this->assertStringContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delNonComplexUpper));

        $delComplexUpper = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(['EQUAL:(Deleted, true):' => null])
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delComplexUpper));

        $delEmptySanitizedAlias = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(['@.deleted' => true])
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delEmptySanitizedAlias));

        $delMultiDot = DeleteBuilder::create()
            ->from('Comment', 'a')
            ->where(['a.deleted.extra' => true])
            ->limit(10)
            ->build();
        $this->assertStringNotContainsString('"a"."deleted" = false', $this->queryComposer->composeDelete($delMultiDot));
    }

    public function testComposeUpdateAndSelectWithLeftJoinAndForUpdateUsesOfBaseTable(): void
    {
        $updLeftJoin = UpdateBuilder::create()
            ->in('Comment')
            ->leftJoin('post')
            ->set(['name' => 'updated'])
            ->where(['post.id' => null])
            ->build();

        $sql = $this->queryComposer->composeUpdate($updLeftJoin);

        $this->assertStringContainsString(
            'FOR UPDATE OF "comment"',
            $sql,
            'PostgreSQL composeUpdate() with LEFT JOIN must emit FOR UPDATE OF "<base>" to avoid SQLSTATE 0A000.'
        );

        $selLeftJoinForShare = SelectBuilder::create()
            ->from('Comment', 'c')
            ->leftJoin('post')
            ->forShare()
            ->build();

        $selSql = $this->queryComposer->composeSelect($selLeftJoinForShare);

        $this->assertStringContainsString(
            'FOR SHARE OF "c"',
            $selSql,
            'PostgreSQL SELECT with LEFT JOIN and FOR SHARE must emit FOR SHARE OF "<fromAlias>".'
        );

        // Sanitize-to-empty fromAlias falls back to base table name ("comment").
        $selBadAlias = SelectBuilder::create()
            ->from('Comment', '---')
            ->leftJoin('post')
            ->forUpdate()
            ->build();
        $this->assertStringContainsString('FOR UPDATE OF "comment"', $this->queryComposer->composeSelect($selBadAlias));

        // fromQuery with alias + LEFT JOIN emits FOR UPDATE OF "<alias>".
        $sub = SelectBuilder::create()->from('Comment')->select(['id', 'postId'])->build();
        $selFromQuery = SelectBuilder::create()
            ->fromQuery($sub, 'sq')
            ->select(['sq.id'])
            ->leftJoin('Post', 'p', ['p.id:' => 'sq.postId'])
            ->forUpdate()
            ->build();
        $this->assertStringContainsString('FOR UPDATE OF "sq"', $this->queryComposer->composeSelect($selFromQuery));

        // Legacy customJoin with LEFT JOIN emits FOR UPDATE OF base table.
        $selCustomLeftJoin = \Espo\ORM\Query\Select::fromRaw([
            'from' => 'Comment',
            'customJoin' => 'LEFT JOIN "post" ON "post"."id" = "comment"."post_id"',
            'forUpdate' => true,
        ]);
        $this->assertStringContainsString('FOR UPDATE OF "comment"', $this->queryComposer->composeSelect($selCustomLeftJoin));
    }
}
