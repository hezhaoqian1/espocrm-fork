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
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\QueryBuilder;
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
    private ?EntityFactory $entityFactory;
    private ?Metadata $metadata;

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
                'deleted' => ['type' => Entity::BOOL, 'default' => 0],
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
}
