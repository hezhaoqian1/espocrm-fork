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

namespace tests\unit\Espo\Core\Select\Applier\AdditionalAppliers;

use Espo\Core\Name\Field;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Select\Applier\AdditionalAppliers\IsStarred;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Metadata as CoreMetadata;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use tests\unit\testData\DB\TestEntity;

require_once 'tests/unit/testData/DB/Entities.php';
require_once 'tests/unit/testData/DB/MockPDO.php';

class IsStarredTest extends TestCase
{
    private MysqlQueryComposer $mysqlComposer;
    private PostgresqlQueryComposer $pgComposer;

    protected function setUp(): void
    {
        $ormMetadataArray = include('tests/unit/testData/DB/ormMetadata.php');

        $ormMetadataArray['KnowledgeBaseArticle'] = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL, 'default' => 0],
            ],
        ];
        $ormMetadataArray['Case'] = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL, 'default' => 0],
            ],
        ];

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider
            ->method('get')
            ->willReturn($ormMetadataArray);

        $ormMetadata = new OrmMetadata($metadataDataProvider);
        $entityManager = $this->createMock(EntityManager::class);
        $entityFactory = $this->createMock(EntityFactory::class);

        $entityFactory
            ->method('create')
            ->willReturnCallback(
                function (string $entityType) use ($ormMetadata, $entityManager) {
                    $className = "tests\\unit\\testData\\DB\\" . $entityType;
                    $defs = $ormMetadata->get($entityType) ?? [];

                    if (!class_exists($className)) {
                        return new TestEntity($entityType, $defs, $entityManager);
                    }

                    return new $className($entityType, $defs, $entityManager);
                }
            );

        $pdo = $this->createMock('MockPDO');
        $pdo
            ->method('quote')
            ->willReturnCallback(fn (string $s) => "'" . str_replace("'", "\'", $s) . "'");

        $this->mysqlComposer = new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata);
        $this->pgComposer = new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata);
    }

    private function createUser(?string $id): User
    {
        $user = $this->createMock(User::class);

        if ($id === null) {
            $user->method('hasId')->willReturn(false);
            $user->method('getId')->willThrowException(new RuntimeException('Entity ID is not set.'));

            return $user;
        }

        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    private function createMetadata(bool $starsEnabled): CoreMetadata
    {
        $metadata = $this->createMock(CoreMetadata::class);
        $metadata
            ->method('get')
            ->willReturnCallback(fn ($key) => str_ends_with((string) $key, '.stars') ? $starsEnabled : null);

        return $metadata;
    }

    public function testSkipsWhenStarsNotEnabled(): void
    {
        $applier = new IsStarred('Contact', $this->createUser('user-1'), $this->createMetadata(false));

        $qb = SelectBuilder::create()
            ->from('Contact')
            ->select(['id', 'firstName']);

        $applier->apply($qb, SearchParams::create());

        $query = $qb->build();

        $this->assertCount(2, $query->getSelect());
        $this->assertSame([], $query->getJoins());
        $this->assertSame([], $query->getLeftJoins());
    }

    public function testDefaultFromAliasSingleWordEntity(): void
    {
        $applier = new IsStarred('Contact', $this->createUser('user-1'), $this->createMetadata(true));

        $qb = SelectBuilder::create()
            ->from('Contact')
            ->select(['id', 'firstName']);

        $applier->apply($qb, SearchParams::create());

        $query = $qb->build();

        // Zero joins/leftJoins added and outer fromAlias NOT mutated
        $this->assertSame([], $query->getJoins());
        $this->assertSame([], $query->getLeftJoins());
        $this->assertNull($query->getFromAlias());

        // Select::getSelect() is safe and preserves EXISTS metadata
        $selectItems = $query->getSelect();
        $this->assertCount(3, $selectItems);
        $this->assertSame(Field::IS_STARRED, $selectItems[2]->getAlias());
        $this->assertSame('EXISTS', $selectItems[2]->getExpression()->getValue());
        $this->assertNotNull($selectItems[2]->getExists());

        // MariaDB / MySQL SQL
        $mysqlSql = $this->mysqlComposer->composeSelect($query);
        $this->assertSame(
            "SELECT contact.id AS `id`, contact.first_name AS `firstName`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user-1' " .
            "AND starSubscription.entity_type = 'Contact' " .
            "AND starSubscription.entity_id = contact.id) AS `isStarred` " .
            "FROM `contact` WHERE contact.deleted = 0",
            $mysqlSql
        );
        $this->assertStringNotContainsString('LEFT JOIN', $mysqlSql);

        // PostgreSQL SQL
        $pgSql = $this->pgComposer->composeSelect($query);
        $this->assertSame(
            'SELECT "contact"."id" AS "id", "contact"."first_name" AS "firstName", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user-1\' ' .
            'AND "starSubscription"."entity_type" = \'Contact\' ' .
            'AND "starSubscription"."entity_id" = "contact"."id") AS "isStarred" ' .
            'FROM "contact" WHERE "contact"."deleted" = false',
            $pgSql
        );
        $this->assertStringNotContainsString('LEFT JOIN', $pgSql);

        // COUNT omits star_subscription completely
        $raw = $query->getRaw();
        unset($raw['select']);
        $countQuery = SelectBuilder::create()
            ->clone(Select::fromRaw($raw))
            ->select('COUNT:(id)', 'value')
            ->build();

        $this->assertStringNotContainsString('star_subscription', $this->mysqlComposer->composeSelect($countQuery));
        $this->assertStringNotContainsString('star_subscription', $this->pgComposer->composeSelect($countQuery));
    }

    public function testDefaultFromAliasMultiWordEntity(): void
    {
        $applier = new IsStarred('KnowledgeBaseArticle', $this->createUser('user-2'), $this->createMetadata(true));

        $qb = SelectBuilder::create()
            ->from('KnowledgeBaseArticle')
            ->select(['id', 'name']);

        $applier->apply($qb, SearchParams::create());

        $query = $qb->build();

        // Outer fromAlias MUST stay null so table remains knowledge_base_article
        $this->assertNull($query->getFromAlias());
        $this->assertSame([], $query->getJoins());
        $this->assertSame([], $query->getLeftJoins());

        $mysqlSql = $this->mysqlComposer->composeSelect($query);
        $this->assertSame(
            "SELECT knowledge_base_article.id AS `id`, knowledge_base_article.name AS `name`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user-2' " .
            "AND starSubscription.entity_type = 'KnowledgeBaseArticle' " .
            "AND starSubscription.entity_id = knowledge_base_article.id) AS `isStarred` " .
            "FROM `knowledge_base_article` WHERE knowledge_base_article.deleted = 0",
            $mysqlSql
        );

        $pgSql = $this->pgComposer->composeSelect($query);
        $this->assertSame(
            'SELECT "knowledge_base_article"."id" AS "id", "knowledge_base_article"."name" AS "name", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user-2\' ' .
            'AND "starSubscription"."entity_type" = \'KnowledgeBaseArticle\' ' .
            'AND "starSubscription"."entity_id" = "knowledge_base_article"."id") AS "isStarred" ' .
            'FROM "knowledge_base_article" WHERE "knowledge_base_article"."deleted" = false',
            $pgSql
        );

        // When BaseMapper later applies lcfirst fromAlias, correlated EXISTS remaps cleanly
        $mappedQuery = SelectBuilder::create()
            ->clone($query)
            ->from('KnowledgeBaseArticle', 'knowledgeBaseArticle')
            ->build();

        $this->assertSame(
            "SELECT knowledgeBaseArticle.id AS `id`, knowledgeBaseArticle.name AS `name`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user-2' " .
            "AND starSubscription.entity_type = 'KnowledgeBaseArticle' " .
            "AND starSubscription.entity_id = knowledgeBaseArticle.id) AS `isStarred` " .
            "FROM `knowledge_base_article` AS `knowledgeBaseArticle` WHERE knowledgeBaseArticle.deleted = 0",
            $this->mysqlComposer->composeSelect($mappedQuery)
        );

        $this->assertSame(
            'SELECT "knowledgeBaseArticle"."id" AS "id", "knowledgeBaseArticle"."name" AS "name", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user-2\' ' .
            'AND "starSubscription"."entity_type" = \'KnowledgeBaseArticle\' ' .
            'AND "starSubscription"."entity_id" = "knowledgeBaseArticle"."id") AS "isStarred" ' .
            'FROM "knowledge_base_article" AS "knowledgeBaseArticle" WHERE "knowledgeBaseArticle"."deleted" = false',
            $this->pgComposer->composeSelect($mappedQuery)
        );
    }

    public function testCustomFromAlias(): void
    {
        $applier = new IsStarred('Contact', $this->createUser('user-3'), $this->createMetadata(true));

        $qb = SelectBuilder::create()
            ->from('Contact', 'my_contact')
            ->select(['*']);

        $applier->apply($qb, SearchParams::create());

        $query = $qb->build();

        $this->assertSame('my_contact', $query->getFromAlias());
        $this->assertSame([], $query->getJoins());
        $this->assertSame([], $query->getLeftJoins());

        // Select::getSelect() safety with leading '*'
        $selectItems = $query->getSelect();
        $this->assertCount(2, $selectItems);
        $this->assertSame('*', $selectItems[0]->getExpression()->getValue());
        $this->assertSame(Field::IS_STARRED, $selectItems[1]->getAlias());

        $mysqlSql = $this->mysqlComposer->composeSelect($query);
        $this->assertStringContainsString(
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user-3' " .
            "AND starSubscription.entity_type = 'Contact' " .
            "AND starSubscription.entity_id = my_contact.id) AS `isStarred`",
            $mysqlSql
        );
        $this->assertStringContainsString("FROM `contact` AS `my_contact`", $mysqlSql);
        $this->assertStringNotContainsString('LEFT JOIN', $mysqlSql);

        $pgSql = $this->pgComposer->composeSelect($query);
        $this->assertStringContainsString(
            'EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user-3\' ' .
            'AND "starSubscription"."entity_type" = \'Contact\' ' .
            'AND "starSubscription"."entity_id" = "my_contact"."id") AS "isStarred"',
            $pgSql
        );
        $this->assertStringContainsString('FROM "contact" AS "my_contact"', $pgSql);
        $this->assertStringNotContainsString('LEFT JOIN', $pgSql);
    }

    public function testNullUserIdEmitsLiteralFalseWithoutExists(): void
    {
        $applier = new IsStarred('Contact', $this->createUser(null), $this->createMetadata(true));

        $qb = SelectBuilder::create()
            ->from('Contact')
            ->select(['id', 'firstName']);

        $applier->apply($qb, SearchParams::create());

        $query = $qb->build();

        $this->assertNull($query->getFromAlias());
        $this->assertSame([], $query->getJoins());
        $this->assertSame([], $query->getLeftJoins());

        $selectItems = $query->getSelect();
        $this->assertCount(3, $selectItems);
        $this->assertSame(Field::IS_STARRED, $selectItems[2]->getAlias());
        $this->assertNull($selectItems[2]->getExists());

        $mysqlSql = $this->mysqlComposer->composeSelect($query);
        $this->assertSame(
            "SELECT contact.id AS `id`, contact.first_name AS `firstName`, FALSE AS `isStarred` " .
            "FROM `contact` WHERE contact.deleted = 0",
            $mysqlSql
        );
        $this->assertStringNotContainsString('EXISTS', $mysqlSql);
        $this->assertStringNotContainsString('IS NULL', $mysqlSql);
        $this->assertStringNotContainsString('star_subscription', $mysqlSql);

        $pgSql = $this->pgComposer->composeSelect($query);
        $this->assertSame(
            'SELECT "contact"."id" AS "id", "contact"."first_name" AS "firstName", FALSE AS "isStarred" ' .
            'FROM "contact" WHERE "contact"."deleted" = false',
            $pgSql
        );
        $this->assertStringNotContainsString('EXISTS', $pgSql);
        $this->assertStringNotContainsString('IS NULL', $pgSql);
        $this->assertStringNotContainsString('star_subscription', $pgSql);
    }

    public function testEmptyStringFromAliasDoesNotEmitBareDotId(): void
    {
        $applier = new IsStarred('KnowledgeBaseArticle', $this->createUser('user-4'), $this->createMetadata(true));

        $rawSelect = Select::fromRaw([
            'from' => 'KnowledgeBaseArticle',
            'fromAlias' => '',
            'select' => ['id'],
        ]);

        $qb = SelectBuilder::create()->clone($rawSelect);

        $applier->apply($qb, SearchParams::create());

        $query = $qb->build();

        $this->assertSame('', $query->getFromAlias());

        $mysqlSql = $this->mysqlComposer->composeSelect($query);
        $this->assertStringNotContainsString(' .id', $mysqlSql);
        $this->assertSame(
            "SELECT knowledge_base_article.id AS `id`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user-4' " .
            "AND starSubscription.entity_type = 'KnowledgeBaseArticle' " .
            "AND starSubscription.entity_id = knowledge_base_article.id) AS `isStarred` " .
            "FROM `knowledge_base_article` WHERE knowledge_base_article.deleted = 0",
            $mysqlSql
        );

        $pgSql = $this->pgComposer->composeSelect($query);
        $this->assertSame(
            'SELECT "knowledge_base_article"."id" AS "id", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user-4\' ' .
            'AND "starSubscription"."entity_type" = \'KnowledgeBaseArticle\' ' .
            'AND "starSubscription"."entity_id" = "knowledge_base_article"."id") AS "isStarred" ' .
            'FROM "knowledge_base_article" WHERE "knowledge_base_article"."deleted" = false',
            $pgSql
        );
    }

    public function testFromAliasStarSubscriptionAvoidsSelfShadowing(): void
    {
        $applier = new IsStarred('Contact', $this->createUser('user-5'), $this->createMetadata(true));

        $qb = SelectBuilder::create()
            ->from('Contact', 'starSubscription')
            ->select(['id']);

        $applier->apply($qb, SearchParams::create());

        $query = $qb->build();

        $this->assertSame('starSubscription', $query->getFromAlias());

        $mysqlSql = $this->mysqlComposer->composeSelect($query);
        $this->assertSame(
            "SELECT starSubscription.id AS `id`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscriptionIsStarred` " .
            "WHERE starSubscriptionIsStarred.user_id = 'user-5' " .
            "AND starSubscriptionIsStarred.entity_type = 'Contact' " .
            "AND starSubscriptionIsStarred.entity_id = starSubscription.id) AS `isStarred` " .
            "FROM `contact` AS `starSubscription` WHERE starSubscription.deleted = 0",
            $mysqlSql
        );

        $pgSql = $this->pgComposer->composeSelect($query);
        $this->assertSame(
            'SELECT "starSubscription"."id" AS "id", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscriptionIsStarred" ' .
            'WHERE "starSubscriptionIsStarred"."user_id" = \'user-5\' ' .
            'AND "starSubscriptionIsStarred"."entity_type" = \'Contact\' ' .
            'AND "starSubscriptionIsStarred"."entity_id" = "starSubscription"."id") AS "isStarred" ' .
            'FROM "contact" AS "starSubscription" WHERE "starSubscription"."deleted" = false',
            $pgSql
        );
    }

    public function testOuterStarSubscriptionEntityNeverSelfShadows(): void
    {
        $applier = new IsStarred('StarSubscription', $this->createUser('user-6'), $this->createMetadata(true));

        $qb = SelectBuilder::create()
            ->from('StarSubscription')
            ->select(['id']);

        $applier->apply($qb, SearchParams::create());

        $query = $qb->build();

        $this->assertNull($query->getFromAlias());

        $mysqlSql = $this->mysqlComposer->composeSelect($query);
        $this->assertSame(
            "SELECT star_subscription.id AS `id`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscriptionIsStarred` " .
            "WHERE starSubscriptionIsStarred.user_id = 'user-6' " .
            "AND starSubscriptionIsStarred.entity_type = 'StarSubscription' " .
            "AND starSubscriptionIsStarred.entity_id = star_subscription.id) AS `isStarred` " .
            "FROM `star_subscription` WHERE star_subscription.deleted = 0",
            $mysqlSql
        );

        // And after BaseMapper adds lcfirst alias 'starSubscription'
        $mappedQuery = SelectBuilder::create()
            ->clone($query)
            ->from('StarSubscription', 'starSubscription')
            ->build();

        $this->assertSame(
            "SELECT starSubscription.id AS `id`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscriptionIsStarred` " .
            "WHERE starSubscriptionIsStarred.user_id = 'user-6' " .
            "AND starSubscriptionIsStarred.entity_type = 'StarSubscription' " .
            "AND starSubscriptionIsStarred.entity_id = starSubscription.id) AS `isStarred` " .
            "FROM `star_subscription` AS `starSubscription` WHERE starSubscription.deleted = 0",
            $this->mysqlComposer->composeSelect($mappedQuery)
        );
    }

    public function testReservedWordEntityCase(): void
    {
        $applier = new IsStarred('Case', $this->createUser('user-7'), $this->createMetadata(true));

        $qb = SelectBuilder::create()
            ->from('Case')
            ->select(['id', 'name']);

        $applier->apply($qb, SearchParams::create());

        $query = $qb->build();

        $this->assertNull($query->getFromAlias());

        $this->assertSame(
            "SELECT case.id AS `id`, case.name AS `name`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user-7' " .
            "AND starSubscription.entity_type = 'Case' " .
            "AND starSubscription.entity_id = case.id) AS `isStarred` " .
            "FROM `case` WHERE case.deleted = 0",
            $this->mysqlComposer->composeSelect($query)
        );

        $this->assertSame(
            'SELECT "case"."id" AS "id", "case"."name" AS "name", ' .
            'EXISTS (SELECT 1 FROM "star_subscription" AS "starSubscription" ' .
            'WHERE "starSubscription"."user_id" = \'user-7\' ' .
            'AND "starSubscription"."entity_type" = \'Case\' ' .
            'AND "starSubscription"."entity_id" = "case"."id") AS "isStarred" ' .
            'FROM "case" WHERE "case"."deleted" = false',
            $this->pgComposer->composeSelect($query)
        );
    }

    public function testEmptyStringUserIdEmitsLiteralFalseWithoutExists(): void
    {
        // Both mocked User returning '' from getId() and real User with id === '' (where getId() would throw)
        $realEmptyIdUser = new User(
            'User',
            ['attributes' => ['id' => ['type' => Entity::ID]]],
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class)
        );
        $realEmptyIdUser->set('id', '');

        foreach ([$this->createUser(''), $realEmptyIdUser] as $user) {
            $applier = new IsStarred('Contact', $user, $this->createMetadata(true));

            $qb = SelectBuilder::create()
                ->from('Contact')
                ->select(['id', 'firstName']);

            $applier->apply($qb, SearchParams::create());

            $query = $qb->build();

            $mysqlSql = $this->mysqlComposer->composeSelect($query);
            $this->assertSame(
                "SELECT contact.id AS `id`, contact.first_name AS `firstName`, FALSE AS `isStarred` " .
                "FROM `contact` WHERE contact.deleted = 0",
                $mysqlSql
            );
            $this->assertStringNotContainsString('EXISTS', $mysqlSql);
            $this->assertStringNotContainsString('star_subscription', $mysqlSql);

            $pgSql = $this->pgComposer->composeSelect($query);
            $this->assertSame(
                'SELECT "contact"."id" AS "id", "contact"."first_name" AS "firstName", FALSE AS "isStarred" ' .
                'FROM "contact" WHERE "contact"."deleted" = false',
                $pgSql
            );
            $this->assertStringNotContainsString('EXISTS', $pgSql);
            $this->assertStringNotContainsString('star_subscription', $pgSql);
        }
    }
}
