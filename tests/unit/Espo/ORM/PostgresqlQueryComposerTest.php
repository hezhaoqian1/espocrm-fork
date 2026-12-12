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
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer as QueryComposer;
use PHPUnit\Framework\TestCase;

require_once 'tests/unit/testData/DB/Entities.php';
require_once 'tests/unit/testData/DB/MockPDO.php';
require_once 'tests/unit/testData/DB/MockDBResult.php';

class PostgresqlQueryComposerTest extends TestCase
{
    private ?QueryComposer $queryComposer;
    private ?EntityManager $entityManager;
    private ?EntityFactory $entityFactory = null;
    private ?Metadata $metadata = null;

    private $queryBuilder;

    protected function setUp(): void
    {
        $ormMetadata = include('tests/unit/testData/DB/ormMetadata.php');

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);

        $metadataDataProvider
            ->expects($this->any())
            ->method('get')
            ->willReturn($ormMetadata);

        $metadata = new Metadata($metadataDataProvider);

        $this->queryBuilder = new QueryBuilder();

        $pdo = $this->createMock('MockPDO');
        $pdo
            ->expects($this->any())
            ->method('quote')
            ->willReturnCallback(function() {
                $args = func_get_args();

                return "'" . $args[0] . "'";
            });

        $this->entityManager = $this->createMock(EntityManager::class);
        $entityFactory = $this->createMock(EntityFactory::class);

        $entityFactory
            ->expects($this->any())
            ->method('create')
            ->willReturnCallback(
                function () use ($metadata) {
                    $args = func_get_args();
                    $className = "tests\\unit\\testData\\DB\\" . $args[0];
                    $defs = $metadata->get($args[0]) ?? [];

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
