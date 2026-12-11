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

use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Join;
use Espo\ORM\Query\Part\Lock\LockWait;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Part\Where\Comparison;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\QueryComposer\Part\FunctionConverterFactory;
use Espo\ORM\QueryComposer\Part\FunctionConverter;

use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer as QueryComposer;

use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Insert;
use Espo\ORM\Query\LockTableBuilder;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Update;

use Espo\ORM\QueryComposer\Util;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use tests\unit\testData\DB\TestEntity;

require_once 'tests/unit/testData/DB/Entities.php';
require_once 'tests/unit/testData/DB/MockPDO.php';
require_once 'tests/unit/testData/DB/MockDBResult.php';

class MysqlQueryComposerTest extends TestCase
{
    protected ?QueryComposer $query = null;
    protected $pdo = null;
    protected ?EntityFactory $entityFactory = null;

    private $queryBuilder;
    private $metadata;
    private $entityManager;

    protected function setUp(): void
    {
        $this->queryBuilder = new QueryBuilder();

        $this->pdo = $this->createMock('MockPDO');
        $this->pdo
            ->expects($this->any())
            ->method('quote')
            ->willReturnCallback(function() {
                $args = func_get_args();

                $s = $args[0];

                $s = str_replace("'", "\'", $s);

                return "'" . $s . "'";
            });

        $this->entityManager = $this->getMockBuilder(EntityManager::class)->disableOriginalConstructor()->getMock();

        $this->entityFactory = $this->getMockBuilder(EntityFactory::class)->disableOriginalConstructor()->getMock();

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

        $this->metadata = new Metadata($metadataDataProvider);

        $this->entityFactory
            ->expects($this->any())
            ->method('create')
            ->willReturnCallback(
                    function () {
                        $args = func_get_args();

                        $className = "tests\\unit\\testData\\DB\\" . $args[0];

                        $defs = $this->metadata->get($args[0]) ?? [];

                        if (!class_exists($className)) {
                            return new TestEntity($args[0], $defs, $this->entityManager);
                        }

                        return new $className($args[0], $defs, $this->entityManager);
                    }
            );

        $this->query = new QueryComposer($this->pdo, $this->entityFactory, $this->metadata);
    }

    public function testDelete1()
    {
        $sql = $this->query->compose(Delete::fromRaw([
            'from' => 'Account',
            'whereClause' => [
                'name' => 'test',
            ],
        ]));

        $expectedSql =
            "DELETE FROM `account` " .
            "WHERE account.name = 'test'";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testDeleteWithLimit1()
    {
        $sql = $this->query->compose(Delete::fromRaw([
            'from' => 'Account',
            'whereClause' => [
                'name' => 'test',
            ],
            'orderBy' => 'name',
            'limit' => 1,
        ]));

        $expectedSql =
            "DELETE FROM `account` " .
            "WHERE account.name = 'test' " .
            "ORDER BY account.name ASC " .
            "LIMIT 1";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testDeleteWithLimit0()
    {
        $sql = $this->query->compose(Delete::fromRaw([
            'from' => 'Account',
            'whereClause' => [
                'name' => 'test',
            ],
            'orderBy' => 'name',
            'limit' => 0,
        ]));

        $expectedSql =
            "DELETE FROM `account` " .
            "WHERE account.name = 'test' " .
            "ORDER BY account.name ASC " .
            "LIMIT 0";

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

        $sql = $this->query->compose($query);

        $expectedSql =
            "DELETE `a` FROM `account` AS `a` " .
            "WHERE a.name = 'test'";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testDeleteWithDeleted()
    {
        $sql = $this->query->compose(Delete::fromRaw([
            'from' => 'Account',
            'whereClause' => [
                'name' => 'test',
                'deleted' => true,
            ],
        ]));

        $expectedSql =
            "DELETE FROM `account` " .
            "WHERE account.name = 'test' AND account.deleted = 1";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testUpdateQuery0()
    {
        $sql = $this->query->compose(Update::fromRaw([
            'from' => 'Account',
            'whereClause' => [
                'name' => 'test',
            ],
            'set' => [
                'deleted' => false,
                'name' => 'hello',
            ],
            'limit' => 0,
        ]));

        $expectedSql =
            "UPDATE `account` " .
            "SET account.deleted = 0, account.name = 'hello' ".
            "WHERE account.name = 'test' LIMIT 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testUpdateQuery1()
    {
        $sql = $this->query->compose(Update::fromRaw([
            'from' => 'Account',
            'whereClause' => [
                'name' => 'test',
            ],
            'set' => [
                'deleted' => false,
                'name' => 'hello',
            ],
        ]));

        $expectedSql =
            "UPDATE `account` " .
            "SET account.deleted = 0, account.name = 'hello' ".
            "WHERE account.name = 'test'";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testUpdateQueryWithJoin()
    {
        $sql = $this->query->compose(Update::fromRaw([
            'from' => 'Comment',
            'whereClause' => [
                'name' => 'test',
            ],
            'joins' => ['post'],
            'set' => [
                'name:' => 'post.name',
            ],
        ]));

        $expectedSql =
            "UPDATE `comment` " .
            "JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 ".
            "SET comment.name = post.name ".
            "WHERE comment.name = 'test'";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testUpdateQueryWithOrder()
    {
        $sql = $this->query->compose(Update::fromRaw([
            'from' => 'Account',
            'whereClause' => [
                'name' => 'test',
            ],
            'orderBy' => 'name',
            'set' => [
                'deleted' => false,
                'name' => 'hello',
            ]
        ]));

        $expectedSql =
            "UPDATE `account` " .
            "SET account.deleted = 0, account.name = 'hello' ".
            "WHERE account.name = 'test' " .
            "ORDER BY account.name ASC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testUpdateQueryWithLimit()
    {
        $sql = $this->query->compose(Update::fromRaw([
            'from' => 'Account',
            'whereClause' => [
                'name' => 'test',
            ],
            'orderBy' => 'name',
            'limit' => 1,
            'set' => [
                'deleted' => false,
                'name' => 'hello',
            ],
        ]));

        $expectedSql =
            "UPDATE `account` " .
            "SET account.deleted = 0, account.name = 'hello' ".
            "WHERE account.name = 'test' " .
            "ORDER BY account.name ASC " .
            "LIMIT 1";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testUpdateQueryWithSetExpression()
    {
        $query = $this->queryBuilder
            ->update()
            ->in('Comment')
            ->join('post')
            ->set([
                'name' => Expression::column('post.name'),
            ])
            ->build();

        $sql = $this->query->composeUpdate($query);

        $expectedSql =
            "UPDATE `comment` " .
            "JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 ".
            "SET comment.name = post.name";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testInsertQuery1()
    {
        $sql = $this->query->compose(Insert::fromRaw([
            'into' => 'Account',
            'columns' => ['id', 'name'],
            'values' => [
                'id' => '1',
                'name' => 'hello',
            ],
        ]));

        $expectedSql =
            "INSERT INTO `account` (`id`, `name`) VALUES ('1', 'hello')";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testInsertQuery2()
    {
        $sql = $this->query->compose(Insert::fromRaw([
            'into' => 'Account',
            'columns' => ['id', 'name'],
            'values' => [
                [
                    'id' => '1',
                    'name' => 'hello',
                ],
                [
                    'id' => '2',
                    'name' => 'test',
                ],
            ],
        ]));

        $expectedSql =
            "INSERT INTO `account` (`id`, `name`) VALUES ('1', 'hello'), ('2', 'test')";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testInsertValuesQuery1()
    {
        $selectQuery = $this->queryBuilder
            ->select()
            ->from('Account')
            ->select('id')
            ->withDeleted()
            ->build();

        $query = $this->queryBuilder
            ->insert()
            ->into('Account')
            ->columns(['id'])
            ->valuesQuery($selectQuery)
            ->build();

        $sql = $this->query->compose($query);

        $expectedSql =
            "INSERT INTO `account` (`id`) SELECT account.id AS `id` FROM `account`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testInsertUpdate()
    {
        $sql = $this->query->compose(Insert::fromRaw([
            'into' => 'Account',
            'columns' => ['id', 'name'],
            'values' => [
                'id' => '1',
                'name' => 'hello',
            ],
            'updateSet' => [
                'deleted' => false,
                'name' => 'test'
            ],
        ]));

        $expectedSql =
            "INSERT INTO `account` (`id`, `name`) VALUES ('1', 'hello') ".
            "ON DUPLICATE KEY UPDATE `deleted` = 0, `name` = 'test'";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectLimit1()
    {
        $select = $this->queryBuilder
            ->select(['id'])
            ->from('Account')
            ->limit(1, 0)
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT account.id AS `id` FROM `account` " .
            "WHERE account.deleted = 0 LIMIT 1, 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectLimit2()
    {
        $select = $this->queryBuilder
            ->select(['id'])
            ->from('Account')
            ->limit(null, 0)
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT account.id AS `id` FROM `account` " .
            "WHERE account.deleted = 0 LIMIT 0, 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectAllColumns1()
    {
        $select = $this->queryBuilder
            ->select()
            ->from('Account')
            ->order('name', 'ASC')
            ->where([
                'deleted' => false,
            ])
            ->limit(10, 20)
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT account.id AS `id`, account.name AS `name`, account.deleted AS `deleted` FROM `account` " .
            "WHERE account.deleted = 0 ORDER BY account.name ASC LIMIT 10, 20";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectAllColumns2()
    {
        $expectedSql =
            "SELECT account.id AS `id`, account.name AS `name`, account.deleted AS `deleted` FROM `account` " .
            "WHERE account.deleted = 0";

        $select = $this->queryBuilder
            ->select()
            ->from('Account')
            ->select(['*'])
            ->where([
                'deleted' => false,
            ])
            ->build();

        $sql = $this->query->compose($select);

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectAllColumnsWithExtra()
    {
        $expectedSql =
            "SELECT account.id AS `id`, account.name AS `name`, account.deleted AS `deleted`, ".
            "LOWER(account.name) AS `lowerName` " .
            "FROM `account` " .
            "WHERE account.deleted = 0";

        $select = $this->queryBuilder
            ->select()
            ->from('Account')
            ->select(['*', ['LOWER:name', 'lowerName']])
            ->where([
                'deleted' => false,
            ])
            ->build();

        $sql = $this->query->compose($select);

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectSkipTextColumns()
    {
        $sql = $this->query->compose(
            Select::fromRaw([
                'from' => 'Article',
                'orderBy' => 'name',
                'order' => 'ASC',
                'offset' => 10,
                'limit' => 20,
                'skipTextColumns' => true,
            ])
        );

        $expectedSql =
            "SELECT article.id AS `id`, article.name AS `name`, article.deleted AS `deleted` FROM `article` " .
            "WHERE article.deleted = 0 ORDER BY article.name ASC LIMIT 10, 20";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectWithBelongsToJoin()
    {
        $sql = $this->query->compose(
            Select::fromRaw([
                'from' => 'Comment',
            ])
        );

        $expectedSql =
            "SELECT comment.id AS `id`, comment.post_id AS `postId`, post.name AS `postName`, ".
            "comment.name AS `name`, comment.deleted AS `deleted` FROM `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectWithSpecifiedColumns()
    {
        $sql = $this->query->compose(
            Select::fromRaw([
                'from' => 'Comment',
                'select' => ['id', 'name']
            ])
        );

        $expectedSql =
            "SELECT comment.id AS `id`, comment.name AS `name` FROM `comment` " .
            "WHERE comment.deleted = 0";

        $this->assertEquals($expectedSql, $sql);

        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', 'name', 'postName'],
        ]));

        $expectedSql =
            "SELECT comment.id AS `id`, comment.name AS `name`, post.name AS `postName` FROM `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $this->assertEquals($expectedSql, $sql);

        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', 'name', 'postName'],
            'leftJoins' => ['post'], // bc
        ]));

        $this->assertEquals($expectedSql, $sql);

        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', 'name'],
            'joins' => ['post']
        ]));

        $expectedSql =
            "SELECT comment.id AS `id`, comment.name AS `name` FROM `comment` " .
            "JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectDependee1()
    {
        $sql = $this->query->compose(
            Select::fromRaw([
                'from' => 'Dependee',
                'select' => ['name'],
            ])
        );

        $expectedSql =
            "SELECT dependee.name AS `name`, dependee.test AS `test` FROM `dependee`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectDependee2()
    {
        $sql = $this->query->compose(
            Select::fromRaw([
                'from' => 'Dependee',
                'select' => ['name', 'test'],
            ])
        );

        $expectedSql =
            "SELECT dependee.name AS `name`, dependee.test AS `test` FROM `dependee`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectDependee3()
    {
        $sql = $this->query->compose(
            Select::fromRaw([
                'from' => 'Dependee',
            ])
        );

        $expectedSql =
            "SELECT dependee.id AS `id`, dependee.name AS `name`, dependee.test AS `test` FROM `dependee`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectUseIndex()
    {
        $select = $this->queryBuilder
            ->select()
            ->from('Account')
            ->select(['id', 'name'])
            ->useIndex('name')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT account.id AS `id`, account.name AS `name` FROM `account` USE INDEX (`IDX_NAME`) " .
            "WHERE account.deleted = 0";

        $this->assertEquals($expectedSql, $sql);

        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Account',
            'select' => ['id', 'name'],
            'useIndex' => ['name'],
        ]));

        $expectedSql =
            "SELECT account.id AS `id`, account.name AS `name` FROM `account` USE INDEX (`IDX_NAME`) " .
            "WHERE account.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testWithSpecifiedFunction()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', 'postId', 'post.name', 'COUNT:id'],
            'joins' => ['post'],
            'groupBy' => ['postId', 'post.name']
        ]));

        $expectedSql =
            "SELECT comment.id AS `id`, comment.post_id AS `postId`, post.name AS `post.name`, ".
            "COUNT(comment.id) AS `COUNT:id` FROM `comment` " .
            "JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0 " .
            "GROUP BY comment.post_id, post.name";

        $this->assertEquals($expectedSql, $sql);


        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', 'COUNT:id', 'MONTH:post.createdAt'],
            'joins' => ['post'],
            'groupBy' => ['MONTH:post.createdAt']
        ]));

        $expectedSql =
            "SELECT comment.id AS `id`, COUNT(comment.id) AS `COUNT:id`, ".
            "DATE_FORMAT(post.created_at, '%Y-%m') AS `MONTH:post.createdAt` FROM `comment` " .
            "JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0 " .
            "GROUP BY DATE_FORMAT(post.created_at, '%Y-%m')";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectWithJoinChildren()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id', 'name'],
            'leftJoins' => [['notes', 'notesLeft']]
        ]));

        $expectedSql =
            "SELECT post.id AS `id`, post.name AS `name` FROM `post` " .
            "LEFT JOIN `note` AS `notesLeft` ON post.id = notesLeft.parent_id AND notesLeft.parent_type = 'Post' ".
            "AND notesLeft.deleted = 0 " .
            "WHERE post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testJoinConditions1()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id', 'name'],
            'leftJoins' => [['notes', 'notesLeft', ['notesLeft.name!=' => null]]]
        ]));

        $expectedSql =
            "SELECT post.id AS `id`, post.name AS `name` FROM `post` " .
            "LEFT JOIN `note` AS `notesLeft` ON post.id = notesLeft.parent_id AND notesLeft.parent_type = 'Post' ".
            "AND notesLeft.deleted = 0 " .
            "AND notesLeft.name IS NOT NULL " .
            "WHERE post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testJoinConditions2()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id', 'name'],
            'leftJoins' => [['notes', 'notesLeft', ['notesLeft.name=:' => 'post.name']]]
        ]));

        $expectedSql =
            "SELECT post.id AS `id`, post.name AS `name` FROM `post` " .
            "LEFT JOIN `note` AS `notesLeft` ON post.id = notesLeft.parent_id AND notesLeft.parent_type = 'Post' ".
            "AND notesLeft.deleted = 0 ".
            "AND notesLeft.name = post.name " .
            "WHERE post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testJoinConditions3()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Note',
            'select' => ['id'],
            'leftJoins' => [['post', 'post', [
                'OR' => [
                    ['name' => 'test'],
                    ['post.name' => null],
                ]
            ]]],
            'withDeleted' => true,
        ]));

        $expectedSql = "SELECT note.id AS `id` FROM `note` LEFT JOIN `post` AS `post` ".
            "ON (post.name = 'test' OR post.name IS NULL)";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testJoinConditions4()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Note',
            'select' => ['id'],
            'leftJoins' => [['post', 'post', [
                'name' => null,
                'OR' => [
                    ['name' => 'test'],
                    ['post.name' => null],
                ]
            ]]],
            'withDeleted' => true,
        ]));

        $expectedSql = "SELECT note.id AS `id` FROM `note` LEFT JOIN `post` AS `post` ON post.name IS NULL ".
            "AND (post.name = 'test' OR post.name IS NULL)";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testJoinConditions5(): void
    {
        $query = $this->queryBuilder
            ->select('id')
            ->from('Note')
            ->leftJoin(
                'Post',
                'post',
                Condition::notEqual(
                    Expression::value('TEST'),
                    Expression::column('post.id')
                )
            )
            ->withDeleted()
            ->build();

        $sql = $this->query->composeSelect($query);

        $expectedSql = "SELECT note.id AS `id` FROM `note` LEFT JOIN `post` AS `post` ON 'TEST' <> post.id";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testJoinConditions6(): void
    {
        $query = $this->queryBuilder
            ->select('id')
            ->from('Note')
            ->leftJoin(
                'Post',
                'post',
                Condition::equal(
                    Expression::column('id'),
                    Expression::column('post.id')
                )
            )
            ->withDeleted()
            ->build();

        $sql = $this->query->composeSelect($query);

        $expectedSql = "SELECT note.id AS `id` FROM `note` LEFT JOIN `post` AS `post` ON note.id = post.id";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testJoinConditions7(): void
    {
        $query = $this->queryBuilder
            ->select('id')
            ->from('Note')
            ->leftJoin(
                'Post',
                'post',
                Condition::or(
                    Condition::equal(
                        Expression::column('id'),
                        Expression::column('post.id')
                    ),
                    Condition::equal(
                        Expression::column('post.id'),
                        Expression::column('id')
                    )
                )
            )
            ->withDeleted()
            ->build();

        $sql = $this->query->composeSelect($query);

        $expectedSql =
            "SELECT note.id AS `id` FROM `note` ".
            "LEFT JOIN `post` AS `post` ON (note.id = post.id OR post.id = note.id)";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testJoinTable1()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id', 'name'],
            'leftJoins' => [[
                'NoteTable', 'note', [
                    'note.parentId' => Expression::column('post.id'),
                    'note.parentType' => 'Post',
                ]
            ]]
        ]));

        $expectedSql =
            "SELECT post.id AS `id`, post.name AS `name` FROM `post` " .
            "LEFT JOIN `note_table` AS `note` ON note.parent_id = post.id AND note.parent_type = 'Post' " .
            "WHERE post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testJoinTable2()
    {
        $query = $this->queryBuilder
            ->select()
            ->select(['id', 'n.id'])
            ->from('Post')
            ->join('NoteTable', 'n')
            ->build();

        $sql = $this->query->compose($query);

        $expectedSql =
            "SELECT post.id AS `id`, n.id AS `n.id` FROM `post` " .
            "JOIN `note_table` AS `n` " .
            "WHERE post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testJoinOnlyMiddle1()
    {
        $sql = $this->query->composeSelect(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id'],
            'leftJoins' => [['tags', null, null, ['onlyMiddle' => true]]]
        ]));

        $expectedSql =
            "SELECT post.id AS `id` FROM `post` " .
            "LEFT JOIN `post_tag` AS `tags` ON post.id = tags.post_id AND tags.deleted = 0 " .
            "WHERE post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testJoinOnlyMiddle2(): void
    {
        $sql =
            "SELECT post.id AS `id` FROM `post` " .
            "JOIN `post_tag` AS `tags` ON post.id = tags.post_id AND tags.deleted = 0 AND tags.post_id = '1' " .
            "WHERE post.deleted = 0";

        $query = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->join(
                Join::create('tags')->withOnlyMiddle()
                    ->withConditions(WhereClause::fromRaw(['tags.postId' => '1']))
            )
            ->build();

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($query)
        );
    }

    public function testJoinSubQuery1(): void
    {
        $sql =
            "SELECT post.id AS `id` FROM `post` " .
            "JOIN (SELECT post.id AS `id` FROM `post` WHERE post.deleted = 0) AS `a` ON a.id = post.id " .
            "WHERE post.deleted = 0";

        $select = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->join(
                Join
                    ::createWithSubQuery(
                        SelectBuilder::create()
                            ->select('id')
                            ->from('Post')
                            ->build(),
                        'a'
                    )
                    ->withConditions(
                        WhereClause::create(
                            Condition::equal(
                                Expression::column('a.id'),
                                Expression::column('post.id')
                            )
                        )
                    )
            )
            ->build();

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($select)
        );
    }

    public function testJoinSubQuery2(): void
    {
        $sql =
            "SELECT post.id AS `id` FROM `post` " .
            "JOIN (SELECT post.id AS `id` FROM `post` WHERE post.deleted = 0) AS `a` ON a.id = post.id " .
            "WHERE post.deleted = 0";

        $select = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->join(
                SelectBuilder::create()
                    ->select('id')
                    ->from('Post')
                    ->build(),
                'a',
                Condition::equal(
                    Expression::column('a.id'),
                    Expression::column('post.id')
                )
            )
            ->build();

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($select)
        );
    }

    public function testJoinSubQueryLateral(): void
    {
        $sql =
            "SELECT post.id AS `id` FROM `post` " .
            "JOIN LATERAL (SELECT post.id AS `id` FROM `post` LIMIT 0, 1) AS `a` ON TRUE";

        $select = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->join(
                Join::createWithSubQuery(
                    SelectBuilder::create()
                        ->select('id')
                        ->from('Post')
                        ->limit(0, 1)
                        ->withDeleted()
                        ->build(),
                    'a',
                )
                ->withLateral()
                ->withConditions(
                    Expression::value(true)
                )
            )
            ->withDeleted()
            ->build();

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($select)
        );
    }

    public function testJoinOrder1(): void
    {
        $sql =
            "SELECT post.id AS `id` FROM `post` " .
            "LEFT JOIN LATERAL (SELECT post.id AS `id` FROM `post` LIMIT 0, 1) AS `a` ON TRUE " .
            "JOIN LATERAL (SELECT post.id AS `id` FROM `post` LIMIT 0, 1) AS `b` ON TRUE";

        $select = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->leftJoin(
                Join::createWithSubQuery(
                    SelectBuilder::create()
                        ->select('id')
                        ->from('Post')
                        ->limit(0, 1)
                        ->withDeleted()
                        ->build(),
                    'a',
                )
                    ->withLateral()
                    ->withConditions(
                        Expression::value(true)
                    )
            )
            ->join(
                Join::createWithSubQuery(
                    SelectBuilder::create()
                        ->select('id')
                        ->from('Post')
                        ->limit(0, 1)
                        ->withDeleted()
                        ->build(),
                    'b',
                )
                    ->withLateral()
                    ->withConditions(
                        Expression::value(true)
                    )
            )
            ->withDeleted()
            ->build();

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($select)
        );
    }

    public function testJoinOrder2(): void
    {
        $sql =
            "SELECT post.id AS `id` FROM `post` " .
            "JOIN LATERAL (SELECT post.id AS `id` FROM `post` LIMIT 0, 1) AS `a` ON TRUE " .
            "LEFT JOIN LATERAL (SELECT post.id AS `id` FROM `post` LIMIT 0, 1) AS `b` ON TRUE";

        $select = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->join(
                Join::createWithSubQuery(
                    SelectBuilder::create()
                        ->select('id')
                        ->from('Post')
                        ->limit(0, 1)
                        ->withDeleted()
                        ->build(),
                    'a',
                )
                    ->withLateral()
                    ->withConditions(
                        Expression::value(true)
                    )
            )
            ->leftJoin(
                Join::createWithSubQuery(
                    SelectBuilder::create()
                        ->select('id')
                        ->from('Post')
                        ->limit(0, 1)
                        ->withDeleted()
                        ->build(),
                    'b',
                )
                    ->withLateral()
                    ->withConditions(
                        Expression::value(true)
                    )
            )
            ->withDeleted()
            ->build();

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($select)
        );
    }

    public function testJoinSubQueryInOn(): void
    {
        $sql =
            "SELECT post.id AS `id` FROM `post` " .
            "JOIN `post` AS `p` ON p.id IN (SELECT p1.id AS `id` FROM `post` AS `p1` LIMIT 0, 1)";

        $select = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->join(
                Join::createWithTableTarget('Post', 'p')
                    ->withConditions(
                        Condition::in(
                            Expression::column('p.id'),
                            SelectBuilder::create()
                                ->select('id')
                                ->from('Post', 'p1')
                                ->limit(0, 1)
                                ->withDeleted()
                                ->build()
                        )
                    )
            )
            ->withDeleted()
            ->build();

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($select)
        );
    }

    public function testJoinSubQueryException1(): void
    {
        $this->expectException(LogicException::class);

        $select = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->join(
                SelectBuilder::create()
                    ->select('id')
                    ->from('Post')
                    ->build(),
            )
            ->build();

        $this->query->composeSelect($select);
    }

    public function testWhereNotValue1()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id', 'name'],
            'whereClause' => [
                'name!=:' => 'post.id'
            ]
        ]));

        $expectedSql =
            "SELECT post.id AS `id`, post.name AS `name` FROM `post` " .
            "WHERE post.name <> post.id AND post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testWhereNotValue2()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id', 'name'],
            'whereClause' => [
                'name:' => null
            ],
            'withDeleted' => true
        ]));

        $expectedSql =
            "SELECT post.id AS `id`, post.name AS `name` FROM `post` " .
            "WHERE post.name";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testWhereNotValue3()
    {
        $sql = $this->query->composeSelect(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id', 'name'],
            'whereClause' => [
                'name!=' => Expression::column('post.id')
            ]
        ]));

        $expectedSql =
            "SELECT post.id AS `id`, post.name AS `name` FROM `post` " .
            "WHERE post.name <> post.id AND post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectWithSubquery1()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id', 'name'],
            'whereClause' => [
                'post.id=s' => [
                    'entityType' => 'Post',
                    'selectParams' => [
                        'select' => ['id'],
                        'whereClause' => [
                            'name' => 'test'
                        ]
                    ]
                ]
            ]
        ]));

        $expectedSql = "SELECT post.id AS `id`, post.name AS `name` FROM `post` ".
            "WHERE post.id IN (SELECT post.id AS `id` FROM `post` ".
            "WHERE post.name = 'test' AND post.deleted = 0) AND post.deleted = 0";
        $this->assertEquals($expectedSql, $sql);

        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id', 'name'],
            'whereClause' => [
                'post.id!=s' => [
                    'entityType' => 'Post',
                    'selectParams' => [
                        'select' => ['id'],
                        'whereClause' => [
                            'name' => 'test'
                        ]
                    ]
                ]
            ]
        ]));

        $expectedSql = "SELECT post.id AS `id`, post.name AS `name` FROM `post` ".
            "WHERE post.id NOT IN (SELECT post.id AS `id` FROM `post` ".
            "WHERE post.name = 'test' AND post.deleted = 0) AND post.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectWithSubquery2()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id', 'name'],
            'whereClause' => [
                'post.id=s' => [
                    'from' => 'Post',
                    'select' => ['id'],
                    'whereClause' => [
                        'name' => 'test'
                    ]
                ]
            ]
        ]));

        $expectedSql =
            "SELECT post.id AS `id`, post.name AS `name` ".
            "FROM `post` ".
            "WHERE post.id IN ".
            "(SELECT post.id AS `id` FROM `post` WHERE post.name = 'test' AND post.deleted = 0) AND ".
            "post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectWithSubquery3()
    {
        $subQuery = SelectBuilder::create()
            ->from('Post')
            ->select('id')
            ->where(['name' => 'test'])
            ->build();

        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Post',
            'select' => ['id', 'name'],
            'whereClause' => [
                'post.id=s' => $subQuery
            ]
        ]));

        $expectedSql = "SELECT post.id AS `id`, post.name AS `name` FROM `post` ".
            "WHERE post.id IN (SELECT post.id AS `id` FROM `post` ".
            "WHERE post.name = 'test' AND post.deleted = 0) AND post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectWithSubquery4()
    {
        $subQuery = SelectBuilder::create()
            ->from('Post')
            ->select('id')
            ->where(['name' => 'test'])
            ->build();

        $sql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Post')
                ->select('id')
                ->where(
                    Comparison::in(Expression::value('1'), $subQuery)
                )
                ->build()
        );

        $expectedSql =
            "SELECT post.id AS `id` FROM `post` ".
            "WHERE '1' IN (SELECT post.id AS `id` FROM `post` ".
            "WHERE post.name = 'test' AND post.deleted = 0) AND post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectWithSubquery5()
    {
        $subQuery = SelectBuilder::create()
            ->from('Post')
            ->select('id')
            ->where(['name' => 'test'])
            ->build();

        $sql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Post')
                ->select('id')
                ->where(
                    Comparison::equal(Expression::value('1'), $subQuery)
                )
                ->build()
        );

        $expectedSql =
            "SELECT post.id AS `id` FROM `post` ".
            "WHERE '1' = (SELECT post.id AS `id` FROM `post` ".
            "WHERE post.name = 'test' AND post.deleted = 0) AND post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectWithSubquery6()
    {
        $subQuery = SelectBuilder::create()
            ->from('Post')
            ->select('id')
            ->where(['name' => 'test'])
            ->build();

        $sql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Post')
                ->select('id')
                ->where(
                    Comparison::greaterOrEqual(Expression::value('1'), $subQuery)
                )
                ->build()
        );

        $expectedSql =
            "SELECT post.id AS `id` FROM `post` ".
            "WHERE '1' >= (SELECT post.id AS `id` FROM `post` ".
            "WHERE post.name = 'test' AND post.deleted = 0) AND post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectWithSubquery7()
    {
        $subQuery = SelectBuilder::create()
            ->from('Post')
            ->select('id')
            ->where(['name' => 'test'])
            ->build();

        $sql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Post')
                ->select('id')
                ->where(
                    Comparison::greaterOrEqualAny(Expression::value('1'), $subQuery)
                )
                ->build()
        );

        $expectedSql =
            "SELECT post.id AS `id` FROM `post` ".
            "WHERE '1' >= ANY (SELECT post.id AS `id` FROM `post` ".
            "WHERE post.name = 'test' AND post.deleted = 0) AND post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectWithSubquery8()
    {
        $subQuery = SelectBuilder::create()
            ->from('Post')
            ->select('id')
            ->where(['name' => 'test'])
            ->build();

        $sql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Post')
                ->select('id')
                ->where(
                    Comparison::greaterOrEqualAll(Expression::value('1'), $subQuery)
                )
                ->build()
        );

        $expectedSql =
            "SELECT post.id AS `id` FROM `post` ".
            "WHERE '1' >= ALL (SELECT post.id AS `id` FROM `post` ".
            "WHERE post.name = 'test' AND post.deleted = 0) AND post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectExists1(): void
    {
        $expectedSql =
            "SELECT post.id AS `id` FROM `post` AS `post` " .
            "WHERE EXISTS (" .
            "SELECT sq.id AS `id` FROM `post` AS `sq` WHERE sq.id = post.id AND sq.deleted = 0" .
            ") AND post.deleted = 0";

        $query = (new QueryBuilder())
            ->select('id')
            ->from('Post', 'post')
            ->where([
                'EXISTS' => (new QueryBuilder())
                    ->select('id')
                    ->from('Post', 'sq')
                    ->where(['sq.id:' => 'post.id'])
                    ->build()
            ])
            ->build();

        $sql = $this->query->composeSelect($query);
        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectExists2(): void
    {
        $expectedSql =
            "SELECT post.id AS `id` FROM `post` AS `post` " .
            "WHERE EXISTS (" .
            "SELECT sq.id AS `id` FROM `post` AS `sq` WHERE sq.id = post.id AND sq.deleted = 0" .
            ") AND post.deleted = 0";

        $query = (new QueryBuilder())
            ->select('id')
            ->from('Post', 'post')
            ->where([
                'EXISTS' => (new QueryBuilder())
                    ->select('id')
                    ->from('Post', 'sq')
                    ->where(['sq.id:' => 'post.id'])
                    ->build()
                    ->getRaw()
            ])
            ->build();

        $sql = $this->query->composeSelect($query);
        $this->assertEquals($expectedSql, $sql);
    }

    public function testNot1(): void
    {
        $sql = $this->query->compose(
            Select::fromRaw([
                'from' => 'Post',
                'select' => ['id', 'name'],
                'whereClause' => [
                    'NOT' => [
                        'name' => 'test',
                        'post.createdById' => '1',
                    ]
                ]
            ])
        );

        $expectedSql =
            "SELECT post.id AS `id`, post.name AS `name` FROM `post` ".
            "WHERE NOT (post.name = 'test' AND post.created_by_id = '1') AND post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testNot2(): void
    {
        $sql = $this->query->compose(
            Select::fromRaw([
                'from' => 'Post',
                'select' => ['id', 'name'],
                'whereClause' => [
                    'NOT' => [
                        'OR' => [
                            ['name' => 'test1'],
                            ['name' => 'test2'],
                        ]
                    ]
                ]
            ])
        );

        $expectedSql =
            "SELECT post.id AS `id`, post.name AS `name` FROM `post` ".
            "WHERE NOT (((post.name = 'test1') OR (post.name = 'test2'))) AND post.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testGroupBy()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['COUNT:id', 'QUARTER:comment.createdAt'],
            'groupBy' => ['QUARTER:comment.createdAt']
        ]));
        $expectedSql =
            "SELECT COUNT(comment.id) AS `COUNT:id`, CONCAT(YEAR(comment.created_at), '_', ".
            "QUARTER(comment.created_at)) AS `QUARTER:comment.createdAt` FROM `comment` " .
            "WHERE comment.deleted = 0 " .
            "GROUP BY CONCAT(YEAR(comment.created_at), '_', QUARTER(comment.created_at))";
        $this->assertEquals($expectedSql, $sql);


        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['COUNT:id', 'YEAR_5:comment.createdAt'],
            'groupBy' => ['YEAR_5:comment.createdAt']
        ]));

        $expectedSql =
            "SELECT COUNT(comment.id) AS `COUNT:id`, CASE WHEN MONTH(comment.created_at) >= 6 ".
            "THEN YEAR(comment.created_at) ELSE YEAR(comment.created_at) - 1 END AS `YEAR_5:comment.createdAt` ".
            "FROM `comment` " .
            "WHERE comment.deleted = 0 " .
            "GROUP BY CASE WHEN MONTH(comment.created_at) >= 6 THEN YEAR(comment.created_at) ".
            "ELSE YEAR(comment.created_at) - 1 END";
        $this->assertEquals($expectedSql, $sql);


        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['COUNT:id', 'QUARTER_4:comment.createdAt'],
            'groupBy' => ['QUARTER_4:comment.createdAt']
        ]));

        $expectedSql =
            "SELECT COUNT(comment.id) AS `COUNT:id`, CASE WHEN MONTH(comment.created_at) >= 5 ".
            "THEN CONCAT(YEAR(comment.created_at), '_', FLOOR((MONTH(comment.created_at) - 5) / 3) + 1) ".
            "ELSE CONCAT(YEAR(comment.created_at) - 1, '_', CEIL((MONTH(comment.created_at) + 8) / 3)) ".
            "END AS `QUARTER_4:comment.createdAt` FROM `comment` " .
            "WHERE comment.deleted = 0 " .
            "GROUP BY CASE WHEN MONTH(comment.created_at) >= 5 THEN CONCAT(YEAR(comment.created_at), '_', ".
            "FLOOR((MONTH(comment.created_at) - 5) / 3) + 1) ELSE CONCAT(YEAR(comment.created_at) - 1, '_', ".
            "CEIL((MONTH(comment.created_at) + 8) / 3)) END";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testOrderBy1()
    {
        $sql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['COUNT:id', 'YEAR:post.createdAt'])
                ->leftJoin('post')
                ->group('YEAR:post.createdAt')
                ->order(2)
                ->build()
        );

        $expectedSql =
            "SELECT COUNT(comment.id) AS `COUNT:id`, YEAR(post.created_at) AS `YEAR:post.createdAt` FROM `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0 " .
            "GROUP BY YEAR(post.created_at) ".
            "ORDER BY 2 ASC";

        $this->assertEquals($expectedSql, $sql);

        $sql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['COUNT:id', 'post.name'])
                ->leftJoin('post')
                ->group('post.name')
                ->order(Order::createByPositionInList(Expression::column('post.name'), ['Test', 'Hello']))
                ->build()
        );

        $expectedSql =
            "SELECT COUNT(comment.id) AS `COUNT:id`, post.name AS `post.name` FROM `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0 " .
            "GROUP BY post.name ".
            "ORDER BY FIELD(post.name, 'Hello', 'Test') DESC";

        $this->assertEquals($expectedSql, $sql);

        $sql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['COUNT:id', 'YEAR:post.createdAt', 'post.name'])
                ->leftJoin('post')
                ->group('YEAR:post.createdAt')
                ->group('post.name')
                ->order(2, Order::DESC)
                ->order(Order::createByPositionInList(Expression::column('post.name'), ['Test', 'Hello']))
                ->build()
        );

        $expectedSql =
            "SELECT COUNT(comment.id) AS `COUNT:id`, YEAR(post.created_at) AS `YEAR:post.createdAt`, ".
            "post.name AS `post.name` ".
            "FROM `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0 " .
            "GROUP BY YEAR(post.created_at), post.name ".
            "ORDER BY 2 DESC, FIELD(post.name, 'Hello', 'Test') DESC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testOrderByList1()
    {
        $select = $this->queryBuilder
            ->select('id')
            ->from('Comment')
            ->leftJoin('post')
            ->distinct()
            ->order('LIST:post.name:Test,Hello')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT DISTINCT comment.id AS `id`, post.name AS `post.name` FROM `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0 " .
            "ORDER BY FIELD(post.name, 'Hello', 'Test') DESC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testOrderByList2()
    {
        $select = $this->queryBuilder
            ->select('id')
            ->from('Comment')
            ->leftJoin('post')
            ->order(
                Order::createByPositionInList(
                    Expression::column('post.name'),
                    [
                        'Test',
                        'Hello',
                    ]
                )
            )
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT comment.id AS `id` FROM `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0 " .
            "ORDER BY FIELD(post.name, 'Hello', 'Test') DESC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testOrderByExpression1()
    {
        $select = $this->queryBuilder
            ->select()
            ->from('Article')
            ->distinct()
            ->select(['id', 'name'])
            ->order('MATCH_BOOLEAN:(name,description,\'test\')', 'DESC')
            ->build();

        $expectedSql =
            "SELECT DISTINCT article.id AS `id`, article.name AS `name`, article.description AS `description` " .
            "FROM `article` WHERE article.deleted = 0 ".
            "ORDER BY MATCH (article.name, article.description) AGAINST ('test' IN BOOLEAN MODE) DESC";

        $sql = $this->query->compose($select);

        $this->assertEquals($expectedSql, $sql);
    }

    public function testOrderByExpression2()
    {
        $select = $this->queryBuilder
            ->select()
            ->from('Article')
            ->distinct()
            ->select(['id', ['name', 'name']])
            ->order([['MATCH_BOOLEAN:(name,description,\'test\')', 'DESC']])
            ->build();

        $expectedSql =
            "SELECT DISTINCT article.id AS `id`, article.name AS `name`, article.description AS `description` " .
            "FROM `article` WHERE article.deleted = 0 ".
            "ORDER BY MATCH (article.name, article.description) AGAINST ('test' IN BOOLEAN MODE) DESC";

        $sql = $this->query->compose($select);

        $this->assertEquals($expectedSql, $sql);
    }

    public function testOrderByExpression3()
    {
        $select = $this->queryBuilder
            ->select()
            ->from('Article')
            ->distinct()
            ->select(['id'])
            ->order(Expression::create('1'), 'DESC')
            ->build();

        $expectedSql =
            "SELECT DISTINCT article.id AS `id` " .
            "FROM `article` WHERE article.deleted = 0 ".
            "ORDER BY 1 DESC";

        $sql = $this->query->compose($select);

        $this->assertEquals($expectedSql, $sql);
    }

    public function testOrderBy2()
    {
        $select = $this->queryBuilder
            ->select()
            ->from('Article')
            ->distinct()
            ->select(['id', 'name'])
            ->order(1)
            ->order(2, 'DESC')
            ->withDeleted()
            ->build();

        $expectedSql =
            "SELECT DISTINCT article.id AS `id`, article.name AS `name` " .
            "FROM `article` ".
            "ORDER BY 1 ASC, 2 DESC";

        $sql = $this->query->compose($select);

        $this->assertEquals($expectedSql, $sql);
    }

    public function testForeign()
    {
        $sql = $this->query->composeSelect(
            SelectBuilder::create()->from('Comment')
                ->select(['COUNT:comment.id', 'postId', 'postName'])
                ->leftJoin('post')
                ->group('postId')
                ->where(['post.createdById' => 'id_1'])
                ->build()
        );

        $expectedSql =
            "SELECT COUNT(comment.id) AS `COUNT:comment.id`, comment.post_id AS `postId`, post.name AS `postName` ".
            "FROM `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE post.created_by_id = 'id_1' AND comment.deleted = 0 " .
            "GROUP BY comment.post_id";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testForeign1()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => [],
        ]));

        $this->assertTrue(strpos($sql, 'LEFT JOIN `post`') !== false);
    }

    public function testForeignInWhere()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id'],
            'whereClause' => [
                'postName' => 'test',
            ],
            'withDeleted' => true,
        ]));

        $expectedSql =  "SELECT comment.id AS `id` FROM `comment` WHERE post.name = 'test'";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testInArray()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id'],
            'whereClause' => array(
                'id' => ['id_1']
            ),
        ]));
        $expectedSql =
            "SELECT comment.id AS `id` FROM `comment` " .
            "WHERE comment.id IN ('id_1') AND comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);

        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id'],
            'whereClause' => array(
                'id!=' => ['id_1']
            ),
        ]));
        $expectedSql =
            "SELECT comment.id AS `id` FROM `comment` " .
            "WHERE comment.id NOT IN ('id_1') AND comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);

        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id'],
            'whereClause' => array(
                'id' => []
            ),
        ]));
        $expectedSql =
            "SELECT comment.id AS `id` FROM `comment` " .
            "WHERE 0 AND comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);

        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id'],
            'whereClause' => array(
                'name' => 'Test',
                'id!=' => []
            ),
        ]));
        $expectedSql =
            "SELECT comment.id AS `id` FROM `comment` " .
            "WHERE comment.name = 'Test' AND 1 AND comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction1()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id'],
            'whereClause' => [
                'MONTH_NUMBER:comment.created_at' => 2
            ]
        ]));
        $expectedSql =
            "SELECT comment.id AS `id` FROM `comment` " .
            "WHERE MONTH(comment.created_at) = 2 AND comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction2()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id'],
            'whereClause' => [
                'WEEK_NUMBER_1:createdAt' => 2
            ]
        ]));
        $expectedSql =
            "SELECT comment.id AS `id` FROM `comment` " .
            "WHERE WEEK(comment.created_at, 3) = 2 AND comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction3()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id'],
            'whereClause' => [
                'MONTH_NUMBER:(comment.created_at)' => 2
            ]
        ]));
        $expectedSql =
            "SELECT comment.id AS `id` FROM `comment` " .
            "WHERE MONTH(comment.created_at) = 2 AND comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction4()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id'],
            'whereClause' => [
                "CONCAT:(MONTH:comment.created_at,' ',CONCAT:(comment.name,'+'))" => 'Test Hello'
            ]
        ]));
        $expectedSql =
            "SELECT comment.id AS `id` FROM `comment` " .
            "WHERE CONCAT(DATE_FORMAT(comment.created_at, '%Y-%m'), ' ', CONCAT(comment.name, '+')) = 'Test Hello' ".
            "AND comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction5()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', ['FLOOR:3.5', 'FLOOR:3.5']],
            'whereClause' => [
            ]
        ]));
        $expectedSql =
            "SELECT comment.id AS `id`, FLOOR(3.5) AS `FLOOR:3.5` FROM `comment` " .
            "WHERE comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction6()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', ['ROUND:3.5,1', 'ROUND:3.5,1']],
            'whereClause' => []
        ]));
        $expectedSql =
            "SELECT comment.id AS `id`, ROUND(3.5, 1) AS `ROUND:3.5,1` FROM `comment` " .
            "WHERE comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction7()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', 'ROUND:3.5,1'],
            'whereClause' => []
        ]));
        $expectedSql =
            "SELECT comment.id AS `id`, ROUND(3.5, 1) AS `ROUND:3.5,1` FROM `comment` " .
            "WHERE comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction8()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', ["CONCAT:(',test',\"+\",'\"', \"'\")", 'value']]
        ]));
        $expectedSql =
            "SELECT comment.id AS `id`, CONCAT(',test', '+', '\"', '\\'') AS `value` FROM `comment` " .
            "WHERE comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction9()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', ["COALESCE:(name,FALSE,true,null)", 'value']]
        ]));
        $expectedSql =
            "SELECT comment.id AS `id`, COALESCE(comment.name, FALSE, TRUE, NULL) AS `value` FROM `comment` " .
            "WHERE comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction10()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', ["IF:(LIKE:(name,'%test%'),'1','0')", 'value']]
        ]));
        $expectedSql =
            "SELECT comment.id AS `id`, IF(comment.name LIKE '%test%', '1', '0') AS `value` FROM `comment` " .
            "WHERE comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction11()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => [["IS_NULL:(name)", 'value1'], ["IS_NOT_NULL:(name)", 'value2']],
            'withDeleted' => true
        ]));
        $expectedSql =
            "SELECT comment.name IS NULL AS `value1`, comment.name IS NOT NULL AS `value2` FROM `comment`";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction12()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ["IF:(OR:('1','0'),'1',' ')"],
            'withDeleted' => true
        ]));
        $expectedSql =
            "SELECT IF(('1' OR '0'), '1', ' ') AS `IF:(OR:('1','0'),'1',' ')` FROM `comment`";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction13()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ["IN:(name,'1','0')"],
            'withDeleted' => true
        ]));
        $expectedSql =
            "SELECT comment.name IN ('1', '0') AS `IN:(name,'1','0')` FROM `comment`";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction14()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ["NOT:(name)"],
            'withDeleted' => true
        ]));
        $expectedSql =
            "SELECT NOT comment.name AS `NOT:(name)` FROM `comment`";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction15()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ["MUL:(2,2.5,SUB:(3,1))"],
            'withDeleted' => true
        ]));
        $expectedSql =
            "SELECT (2 * 2.5 * (3 - 1)) AS `MUL:(2,2.5,SUB:(3,1))` FROM `comment`";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction16()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ["NOW:()"],
            'withDeleted' => true
        ]));
        $expectedSql =
            "SELECT NOW() AS `NOW:()` FROM `comment`";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction17()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => [["TIMESTAMPDIFF_YEAR:('2016-10-10', '2018-10-10')", 'test']],
            'withDeleted' => true
        ]));
        $expectedSql =
            "SELECT TIMESTAMPDIFF(YEAR, '2016-10-10', '2018-10-10') AS `test` FROM `comment`";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction18()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => [["IFNULL:(name, '')", 'test']],
            'withDeleted' => true
        ]));
        $expectedSql =
            "SELECT IFNULL(comment.name, '') AS `test` FROM `comment`";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunction19()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => [['MUL:(id, 10)', 'test']],
            'withDeleted' => true,
        ]));
        $expectedSql =
            "SELECT (comment.id * 10) AS `test` FROM `comment`";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunctionTZ1()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', "MONTH_NUMBER:TZ:(comment.created_at,-3.5)"],
            'whereClause' => []
        ]));
        $expectedSql =
            "SELECT comment.id AS `id`, MONTH(CONVERT_TZ(comment.created_at, '+00:00', '-03:30')) ".
            "AS `MONTH_NUMBER:TZ:(comment.created_at,-3.5)` FROM `comment` " .
            "WHERE comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunctionTZ2()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id', "MONTH_NUMBER:TZ:(comment.created_at,0)"],
            'whereClause' => []
        ]));
        $expectedSql =
            "SELECT comment.id AS `id`, MONTH(CONVERT_TZ(comment.created_at, '+00:00', '+00:00')) ".
            "AS `MONTH_NUMBER:TZ:(comment.created_at,0)` FROM `comment` " .
            "WHERE comment.deleted = 0";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testHaving()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['COUNT:comment.id', 'postId', 'postName'],
            'leftJoins' => ['post'],
            'groupBy' => ['postId'],
            'whereClause' => [
                'post.createdById' => 'id_1'
            ],
            'havingClause' => [
                'COUNT:comment.id>' => 1
            ]
        ]));

        $sql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['COUNT:comment.id', 'postId', 'postName'])
                ->leftJoin('post')
                ->where(['post.createdById' => 'id_1'])
                ->having(['COUNT:comment.id>' => 1])
                ->group('postId')
                ->build()
        );

        $expectedSql =
            "SELECT COUNT(comment.id) AS `COUNT:comment.id`, comment.post_id AS `postId`, post.name AS `postName` " .
            "FROM `comment` LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE post.created_by_id = 'id_1' AND comment.deleted = 0 " .
            "GROUP BY comment.post_id " .
            "HAVING COUNT(comment.id) > 1";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testWhere1()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => ['id'],
            'whereClause' => [
                'post.createdById<=' => '1'
            ],
            'withDeleted' => true
        ]));

        $expectedSql =
            "SELECT comment.id AS `id` " .
            "FROM `comment` " .
            "WHERE post.created_by_id <= '1'";
        $this->assertEquals($expectedSql, $sql);
    }

    public function testMatch1()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Article',
            'select' => ['id', 'name'],
            'whereClause' => [
                'MATCH_BOOLEAN:(name,description,\'test +hello\')',
                'id!=' => null
            ]
        ]));

        $expectedSql =
            "SELECT article.id AS `id`, article.name AS `name` FROM `article` " .
            "WHERE MATCH (article.name, article.description) AGAINST " .
            "('test +hello' IN BOOLEAN MODE) AND article.id IS NOT NULL AND article.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testMatch2()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Article',
            'select' => ['id', 'name'],
            'whereClause' => [
                'MATCH_NATURAL_LANGUAGE:(description,"test hello")'
            ]
        ]));

        $expectedSql =
            "SELECT article.id AS `id`, article.name AS `name` FROM `article` " .
            "WHERE MATCH (article.description) AGAINST ('test hello' IN NATURAL LANGUAGE MODE) AND article.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testMatch3()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Article',
            'select' => ['id', 'MATCH_BOOLEAN:(description,\'test\')'],
            'whereClause' => [
                'MATCH_BOOLEAN:(description,\'test\')'
            ],
            'orderBy' => [
                [2, 'DESC']
            ]
        ]));

        $expectedSql =
            "SELECT article.id AS `id`, ".
            "MATCH (article.description) AGAINST ('test' IN BOOLEAN MODE) AS `MATCH_BOOLEAN:(description,'test')` ".
            "FROM `article` " .
            "WHERE MATCH (article.description) AGAINST ('test' IN BOOLEAN MODE) AND article.deleted = 0 " .
            "ORDER BY 2 DESC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testMatch4()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Article',
            'select' => ['id', ['MATCH_BOOLEAN:(description,\'test\')', 'relevance']],
            'whereClause' => [
                'MATCH_BOOLEAN:(description,\'test\')'
            ],
            'orderBy' => [
                [2, 'DESC']
            ]
        ]));

        $expectedSql =
            "SELECT article.id AS `id`, MATCH (article.description) AGAINST ".
            "('test' IN BOOLEAN MODE) AS `relevance` FROM `article` " .
            "WHERE MATCH (article.description) AGAINST ('test' IN BOOLEAN MODE) AND article.deleted = 0 " .
            "ORDER BY 2 DESC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testMatch5()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Article',
            'select' => ['id', 'name'],
            'whereClause' => [
                'MATCH_NATURAL_LANGUAGE:(description,\'test\')>' => 1
            ]
        ]));

        $expectedSql =
            "SELECT article.id AS `id`, article.name AS `name` FROM `article` " .
            "WHERE MATCH (article.description) AGAINST ('test' IN NATURAL LANGUAGE MODE) > 1 AND article.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testMatch6()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Article',
            'select' => ['id', 'name'],
            'whereClause' => [
                'MATCH_NATURAL_LANGUAGE:(description,\'test\')'
            ]
        ]));

        $expectedSql =
            "SELECT article.id AS `id`, article.name AS `name` FROM `article` " .
            "WHERE MATCH (article.description) AGAINST ('test' IN NATURAL LANGUAGE MODE) AND article.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testGetAllAttributesFromComplexExpression()
    {
        $expression = "CONCAT:(MONTH:comment.created_at,' ',CONCAT:(comment.name,'+'))";

        $list = Util::getAllAttributesFromComplexExpression($expression);

        $this->assertTrue(in_array('comment.created_at', $list));
        $this->assertTrue(in_array('comment.name', $list));
    }

    public function testGetAllAttributesFromComplexExpression1()
    {
        $expression = "test";
        $list = Util::getAllAttributesFromComplexExpression($expression);
        $this->assertTrue(in_array('test', $list));
    }

    public function testGetAllAttributesFromComplexExpression2()
    {
        $expression = "comment.test";
        $list = Util::getAllAttributesFromComplexExpression($expression);
        $this->assertTrue(in_array('comment.test', $list));
    }

    public function testGetAllAttributesFromComplexExpression3()
    {
        $expression = "SUM:(test, #test, sq.#test)";

        $list = Util::getAllAttributesFromComplexExpression($expression);

        $this->assertEquals(['test'], $list);
    }

    public function testGetAllAttributesFromComplexExpression4()
    {
        $expression = "SUM:('тестван', test1, 'тест', test2, link.test3)";

        $list = Util::getAllAttributesFromComplexExpression($expression);

        $this->assertEquals(['test1', 'test2', 'link.test3'], $list);
    }

    public function testComplexExpressionString1(): void
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select('"test\\"test"', 'test1')
            ->select("'test\\'test'", 'test2')
            ->withDeleted()
            ->build();

        $sql = $this->query->composeSelect($select);

        $expectedSql =
            "SELECT 'test\"test' AS `test1`, 'test\\'test' AS `test2` ".
            "FROM `test_where`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testCustomWhere1()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select(['id'])
            ->where([
                'test1' => "hello' test",
            ])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT test_where.id AS `id` ".
            "FROM `test_where` ".
            "LEFT JOIN `test` AS `t` ON t.id = test_where.id ".
            "WHERE (" .
                "((test_where.test = 'hello\\' test') OR (test_where.test = '1') OR (test_where.test = LOWER('hello\\' test')))" .
            ")";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testCustomWhere2()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select(['id'])
            ->where([
                'test2' => 1,
                'test' => 2,
            ])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT test_where.id AS `id` ".
            "FROM `test_where` ".
            "WHERE (test_where.test = 1 AND test_where.id IS NOT NULL) AND test_where.test = 2";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testCustomWhere3()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select(['id'])
            ->where([
                'test1' => ['hello', 'test'],
            ])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT test_where.id AS `id` ".
            "FROM `test_where` ".
            "WHERE (test_where.test IN ('hello','test'))";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testCustomWhere4()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select(['id'])
            ->where([
                'test1!=' => ['hello', 'test'],
            ])
            ->build();

        $sql = $this->query->composeSelect($select);

        $expectedSql =
            "SELECT test_where.id AS `id` ".
            "FROM `test_where` ".
            "WHERE (test_where.id NOT IN ".
            "(SELECT test_where.id AS `id` FROM `test_where` WHERE test_where.test NOT IN ('hello','test')))";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testCustomWhereLeftJoin()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select(['id'])
            ->where([
                'test3' => 1,
            ])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT test_where.id AS `id` ".
            "FROM `test_where` ".
            "LEFT JOIN `test` AS `t` ON t.id = test_where.id ".
            "WHERE (test_where.test = 1)";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testCustomOrder1()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select(['id'])
            ->order('test1', 'DESC')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT test_where.id AS `id` ".
            "FROM `test_where` ".
            "LEFT JOIN `test` AS `t` ON t.id = test_where.id ".
            "ORDER BY test_where.test DESC, t.id DESC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testCustomOrder2()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestSelect')
            ->select(['test'])
            ->order('test')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT (test_select.id * 1) AS `test` " .
            "FROM `test_select` " .
            "ORDER BY (alias.id * 1) ASC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testCustomSelect1()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select(['test1'])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT (t.id * test_where.test) AS `test1` ".
            "FROM `test_where` ".
            "JOIN `test` AS `t` ON t.id = test_where.id";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testCustomSelect2()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestSelect')
            ->select(['test'])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT (test_select.id * 1) AS `test` ".
            "FROM `test_select`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testCustomSelect3()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestSelectRight')
            ->select(['left.test'])
            ->join('left')
            ->order('left.test')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT (left.id * 1) AS `left.test` ".
            "FROM `test_select_right` ".
            "JOIN `test_select` AS `left` ON test_select_right.left_id = left.id ".
            "ORDER BY (left.id * 1) ASC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testCustomSelect4()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestSelect')
            ->select(['testAnother'])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT (test_select.id * 1) AS `testAnother` ".
            "FROM `test_select`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testWhereExpression1()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select(['id'])
            ->where([
                "'value'" => 'test',
            ])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT test_where.id AS `id` ".
            "FROM `test_where` ".
            "WHERE 'value' = 'test'";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testWhereExpression2()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select(['id'])
            ->where([
                "2:" => 'test',
            ])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT test_where.id AS `id` ".
            "FROM `test_where` ".
            "WHERE 2 = test_where.test";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testWhereExpression3()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select(['id'])
            ->where([
                "TRUE:" => 'test',
            ])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT test_where.id AS `id` ".
            "FROM `test_where` ".
            "WHERE TRUE = test_where.test";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testWhereExpression4()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('TestWhere')
            ->select(['id'])
            ->where([
                "test:" => '4',
            ])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT test_where.id AS `id` ".
            "FROM `test_where` ".
            "WHERE test_where.test = 4";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testWhereExpression5(): void
    {
        $expectedSql =
            "SELECT post.id AS `id` FROM `post` " .
            "WHERE ((1 OR 0) AND 1)";

        $query = SelectBuilder::create()
            ->from('Post')
            ->select('id')
            ->where(
                Expression::and(
                    Expression::or(
                        Expression::value(1),
                        Expression::value(0)
                    ),
                    Expression::value(1)
                )
            )
            ->withDeleted()
            ->build();

        $sql = $this->query->composeSelect($query);
        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectValue1()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('Test')
            ->select(['VALUE:Hello Man'])
            ->withDeleted()
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT 'Hello Man' AS `VALUE:Hello Man` FROM `test`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectValue2()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('Test')
            ->select([['VALUE:Hello Man', 'value']])
            ->withDeleted()
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT 'Hello Man' AS `value` FROM `test`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectValue3()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->from('Test')
            ->select([['\'Hello Man\'', 'value']])
            ->withDeleted()
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT 'Hello Man' AS `value` FROM `test`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectSubQuery1()
    {
        $queryBuilder = new QueryBuilder();

        $subQuery = $queryBuilder
            ->select()
            ->select('\'test\'', 'test')
            ->build();

        $select = $queryBuilder->select()
            ->fromQuery($subQuery, 'a')
            ->select('COUNT:(a.id)', 'value')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT COUNT(a.id) AS `value` FROM (SELECT 'test' AS `test`) AS `a`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectSubQuery2()
    {
        $queryBuilder = new QueryBuilder();

        $subQuery = $queryBuilder
            ->select()
            ->select('\'test\'', 'test')
            ->build();

        $select = $queryBuilder->select()
            ->fromQuery($subQuery, 'a')
            ->select('a.id', 'value')
            ->join('Account', 'j', ['j.id:' => 'a.id'])
            ->where([
                'a.id' => '1',
            ])
            ->order('a.id')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT a.id AS `value` FROM (SELECT 'test' AS `test`) AS `a` ".
            "JOIN `account` AS `j` ON j.id = a.id ".
            "WHERE a.id = '1' " .
            "ORDER BY a.id ASC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectSubQuery3()
    {
        $queryBuilder = new QueryBuilder();

        $subQuery2 = $queryBuilder
            ->select()
            ->select('\'test\'', 'test')
            ->build();

        $subQuery1 = $queryBuilder
            ->select()
            ->fromQuery($subQuery2, 't')
            ->select('t.test', 'value')
            ->build();

        $query = $queryBuilder
            ->select()
            ->from('Test')
            ->select('id')
            ->where([
                'id=s' => $subQuery1->getRaw(),
            ])
            ->build();

        $sql = $this->query->compose($query);

        $expectedSql =
            "SELECT test.id AS `id` FROM `test` " .
            "WHERE test.id IN " .
            "(SELECT t.test AS `value` FROM (SELECT 'test' AS `test`) AS `t`) AND " .
            "test.deleted = 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectNoFrom1()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->select([['\'Hello Man\'', 'value']])
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT 'Hello Man' AS `value`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectNoFrom2()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->select("CONCAT:('Test', ' ', 'Hello')", 'value')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT CONCAT('Test', ' ', 'Hello') AS `value`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectNoFrom3()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->select("CONCAT:('Test', ' ', 'Hello')", 'value')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT CONCAT('Test', ' ', 'Hello') AS `value`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectNoFrom4()
    {
        $queryBuilder = new QueryBuilder();

        $select = $queryBuilder->select()
            ->select("CONCAT:(test, ' ', 'Hello')", 'value')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "SELECT CONCAT(__stub.test, ' ', 'Hello') AS `value`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testUnion1()
    {
        $queryBuilder = new QueryBuilder();

        $q1 = $queryBuilder->select()
            ->select("'test1'", 'value')
            ->build();

        $q2 = $queryBuilder->select()
            ->select("'test2'", 'value')
            ->build();

        $select = $queryBuilder
            ->union()
            ->query($q1)
            ->query($q2)
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "(SELECT 'test1' AS `value`) ".
            "UNION ".
            "(SELECT 'test2' AS `value`)";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectPair()
    {
        $sql = $this->query->compose(Select::fromRaw([
            'from' => 'Comment',
            'select' => [
                ['id', 'alias']
            ],
            'withDeleted' => true,
        ]));

        $expectedSql =  "SELECT comment.id AS `alias` FROM `comment`";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testUnion2()
    {
        $queryBuilder = new QueryBuilder();

        $q1 = $queryBuilder->select()
            ->select("'test1'", 'value')
            ->build();

        $q2 = $queryBuilder->select()
            ->select("'test2'", 'value')
            ->build();

        $select = $queryBuilder
            ->union()
            ->all()
            ->query($q1)
            ->query($q2)
            ->limit(0, 2)
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "(SELECT 'test1' AS `value`) ".
            "UNION ALL ".
            "(SELECT 'test2' AS `value`) ".
            "LIMIT 0, 2";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testUnionOrder1()
    {
        $queryBuilder = new QueryBuilder();

        $q1 = $queryBuilder->select()
            ->select("'test1'", 'value')
            ->build();

        $q2 = $queryBuilder->select()
            ->select("'test2'", 'value')
            ->build();

        $select = $queryBuilder
            ->union()
            ->all()
            ->query($q1)
            ->query($q2)
            ->limit(0, 0)
            ->order(1, 'DESC')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "(SELECT 'test1' AS `value`) ".
            "UNION ALL ".
            "(SELECT 'test2' AS `value`) ".
            "ORDER BY 1 DESC ".
            "LIMIT 0, 0";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testUnionOrder2()
    {
        $queryBuilder = new QueryBuilder();

        $q1 = $queryBuilder->select()
            ->select("'test1'", 'value')
            ->build();

        $q2 = $queryBuilder->select()
            ->select("'test2'", 'value')
            ->build();

        $select = $queryBuilder
            ->union()
            ->all()
            ->query($q1)
            ->query($q2)
            ->order('value', 'DESC')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "(SELECT 'test1' AS `value`) ".
            "UNION ALL ".
            "(SELECT 'test2' AS `value`) ".
            "ORDER BY `value` DESC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testUnionOrder3()
    {
        $queryBuilder = new QueryBuilder();

        $q1 = $queryBuilder->select()
            ->select("'test1'", 'value1')
            ->select("'test2'", 'value2')
            ->build();

        $q2 = $queryBuilder->select()
            ->select("'test1'", 'value1')
            ->select("'test2'", 'value2')
            ->build();

        $select = $queryBuilder
            ->union()
            ->all()
            ->query($q1)
            ->query($q2)
            ->order('value1', 'DESC')
            ->order('value2')
            ->build();

        $sql = $this->query->compose($select);

        $expectedSql =
            "(SELECT 'test1' AS `value1`, 'test2' AS `value2`) ".
            "UNION ALL ".
            "(SELECT 'test1' AS `value1`, 'test2' AS `value2`) ".
            "ORDER BY `value1` DESC, `value2` ASC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectAlias1()
    {
        $qb = new QueryBuilder();

        $query = $qb->select()
            ->select('id')
            ->select('CONCAT:(id,name)', 'c')
            ->from('Account', 'a')
            ->join('SomeTable', 's', ['s.id:' => 'a.id'])
            ->where([
                'a.name' => 'Test',
            ])
            ->order('a.name')
            ->group(['id'])
            ->withDeleted()
            ->build();

        $sql = $this->query->compose($query);

        $expectedSql =
            "SELECT a.id AS `id`, CONCAT(a.id, a.name) AS `c` ".
            "FROM `account` AS `a` ".
            "JOIN `some_table` AS `s` ON s.id = a.id ".
            "WHERE a.name = 'Test' ".
            "GROUP BY a.id ".
            "ORDER BY a.name ASC";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForUpdate()
    {
        $qb = new QueryBuilder();

        $query = $qb
            ->select()
            ->select('id')
            ->from('Account')
            ->withDeleted()
            ->forUpdate()
            ->build();

        $sql = $this->query->compose($query);

        $expectedSql =
            "SELECT account.id AS `id` ".
            "FROM `account` ".
            "FOR UPDATE";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForShare()
    {
        $qb = new QueryBuilder();

        $query = $qb
            ->select()
            ->select('id')
            ->from('Account')
            ->withDeleted()
            ->forShare()
            ->build();

        $sql = $this->query->compose($query);

        $expectedSql =
            "SELECT account.id AS `id` ".
            "FROM `account` ".
            "LOCK IN SHARE MODE";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForUpdateNoWait(): void
    {
        $qb = new QueryBuilder();

        $query = $qb
            ->select()
            ->select('id')
            ->from('Account')
            ->withDeleted()
            ->forUpdate(LockWait::NoWait)
            ->build();

        $sql = $this->query->composeSelect($query);

        $expectedSql =
            "SELECT account.id AS `id` ".
            "FROM `account` ".
            "FOR UPDATE NOWAIT";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForShareNoWait(): void
    {
        $qb = new QueryBuilder();

        $query = $qb
            ->select()
            ->select('id')
            ->from('Account')
            ->withDeleted()
            ->forShare(LockWait::NoWait)
            ->build();

        $sql = $this->query->composeSelect($query);

        $expectedSql =
            "SELECT account.id AS `id` ".
            "FROM `account` ".
            "LOCK IN SHARE MODE NOWAIT";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForUpdateSkipLocked(): void
    {
        $qb = new QueryBuilder();

        $query = $qb
            ->select()
            ->select('id')
            ->from('Account')
            ->withDeleted()
            ->forUpdate(LockWait::SkipLocked)
            ->build();

        $sql = $this->query->composeSelect($query);

        $expectedSql =
            "SELECT account.id AS `id` ".
            "FROM `account` ".
            "FOR UPDATE SKIP LOCKED";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testSelectForShareSkipLocked(): void
    {
        $qb = new QueryBuilder();

        $query = $qb
            ->select()
            ->select('id')
            ->from('Account')
            ->withDeleted()
            ->forShare(LockWait::SkipLocked)
            ->build();

        $sql = $this->query->composeSelect($query);

        $expectedSql =
            "SELECT account.id AS `id` ".
            "FROM `account` ".
            "LOCK IN SHARE MODE SKIP LOCKED";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testLockTableShare()
    {
        $builder = new LockTableBuilder();

        $query = $builder
            ->table('Account')
            ->inShareMode()
            ->build();

        $sql = $this->query->compose($query);

        $expectedSql = "LOCK TABLES `account` READ";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testLockTableExclusive1()
    {
        $builder = new LockTableBuilder();

        $query = $builder
            ->table('Account')
            ->inExclusiveMode()
            ->build();

        $sql = $this->query->compose($query);

        $expectedSql = "LOCK TABLES `account` WRITE";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testLockTableExclusive2()
    {
        $builder = new LockTableBuilder();

        $query = $builder
            ->table('EntityTeam')
            ->inExclusiveMode()
            ->build();

        $sql = $this->query->compose($query);

        $expectedSql = "LOCK TABLES `entity_team` WRITE, `entity_team` AS `entityTeam` WRITE";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunctionConverter1(): void
    {
        $functionConverter = $this->createMock(FunctionConverter::class);

        $functionConverter
            ->expects($this->once())
            ->method('convert')
            ->with('1', '2')
            ->willReturn('TEST(1, 2)');

        $functionConverterFactory = $this->createMock(FunctionConverterFactory::class);

        $functionConverterFactory
            ->expects($this->once())
            ->method('isCreatable')
            ->with('TEST_HELLO')
            ->willReturn(true);

        $functionConverterFactory
            ->expects($this->once())
            ->method('create')
            ->with('TEST_HELLO')
            ->willReturn($functionConverter);

        $query = (new QueryBuilder())
            ->select('id')
            ->from('Account')
            ->where([
                'TEST_HELLO:(1, 2)' => 'test'
            ])
            ->withDeleted()
            ->build();

        $composer = new QueryComposer($this->pdo, $this->entityFactory, $this->metadata, $functionConverterFactory);

        $sql = $composer->compose($query);

        $expectedSql =
            "SELECT account.id AS `id` ".
            "FROM `account` ".
            "WHERE TEST(1, 2) = 'test'";

        $this->assertEquals($expectedSql, $sql);
    }

    public function testFunctionConverterNoFunction(): void
    {
        $functionConverterFactory = $this->createMock(FunctionConverterFactory::class);

        $functionConverterFactory
            ->expects($this->once())
            ->method('isCreatable')
            ->with('TEST_HELLO')
            ->willReturn(false);
        $query = (new QueryBuilder())
            ->select('id')
            ->from('Account')
            ->where([
                'TEST_HELLO:(1, 2)' => 'test'
            ])
            ->withDeleted()
            ->build();

        $composer = new QueryComposer($this->pdo, $this->entityFactory, $this->metadata, $functionConverterFactory);

        $this->expectException(RuntimeException::class);

        $composer->compose($query);
    }

    public function testSelect1(): void
    {
        $sql =
            "SELECT post.id AS `id`, post.name AS `name`, " .
                "NULLIF(TRIM(CONCAT(COALESCE(createdBy.salutation_name, ''), " .
            "COALESCE(createdBy.first_name, ''), ' ', COALESCE(createdBy.last_name, ''))), '') AS `createdByName`, " .
            "post.created_by_id AS `createdById`, post.deleted AS `deleted` ".
            "FROM `post` AS `post` ".
            "LEFT JOIN `user` AS `createdBy` ON post.created_by_id = createdBy.id " .
            "JOIN `post_tag` AS `tagsMiddle` ON post.id = tagsMiddle.post_id AND tagsMiddle.deleted = 0 ".
            "JOIN `tag` AS `tags` ON tags.id = tagsMiddle.tag_id AND tags.deleted = 0 ".
            "JOIN `comment` AS `comments` ON post.id = comments.post_id AND comments.deleted = 0 ".
            "WHERE post.name = 'test_1' AND (post.id = '100' OR post.name LIKE 'test_%') AND " .
                "tags.name = 'yoTag' AND post.deleted = 0 ".
            "ORDER BY post.name DESC ".
            "LIMIT 0, 10";

        $query = Select::fromRaw([
            'from' => 'Post',
            'fromAlias' => 'post',
            'whereClause' => [
                'name' => 'test_1',
                'OR' => [
                    'id' => '100',
                    'name*' => 'test_%',
                ],
                'tags.name' => 'yoTag',
            ],
            'order' => 'DESC',
            'orderBy' => 'name',
            'limit' => 10,
            'joins' => [
                'tags',
                'comments',
            ],
        ]);

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($query)
        );
    }

    public function testSelect2(): void
    {
        $sql =
            "SELECT contact.id AS `id`, TRIM(CONCAT(contact.first_name, ' ', contact.last_name)) AS `name`, " .
            "contact.first_name AS `firstName`, contact.last_name AS `lastName`, contact.deleted AS `deleted` ".
            "FROM `contact` AS `contact` ".
            "WHERE " .
            "(contact.first_name LIKE 'test%' OR contact.last_name LIKE 'test%' OR ".
            "CONCAT(contact.first_name, ' ', contact.last_name) LIKE 'test%') ".
            "AND contact.deleted = 0 ".
            "ORDER BY contact.first_name DESC, contact.last_name DESC ".
            "LIMIT 0, 10";

        $query = Select::fromRaw([
            'from' => 'Contact',
            'fromAlias' => 'contact',
            'whereClause' => [
                'name*' => 'test%',
            ],
            'order' => 'DESC',
            'orderBy' => 'name',
            'limit' => 10,
        ]);

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($query)
        );
    }

    public function testSelect3(): void
    {
        $sql =
            "SELECT comment.id AS `id`, comment.post_id AS `postId`, " .
                "post.name AS `postName`, comment.name AS `name`, " .
            "comment.deleted AS `deleted` ".
            "FROM `comment` AS `comment` ".
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 ".
            "WHERE comment.deleted = 0";

        $query = Select::fromRaw([
            'from' => 'Comment',
            'fromAlias' => 'comment',
        ]);

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($query)
        );
    }

    public function testSelectJoinConditions1(): void
    {
        $sql =
            "SELECT team.id AS `id`, team.name AS `name`, team.deleted AS `deleted`, entityTeam.team_id AS `stub` " .
            "FROM `team` AS `team` ".
            "JOIN `entity_team` AS `entityTeam` ON entityTeam.team_id = team.id AND entityTeam.entity_id = '1' AND " .
            "entityTeam.deleted = 0 AND entityTeam.entity_type = 'Account' WHERE team.deleted = 0";

        $query = SelectBuilder::create()
            ->from('Team', 'team')
            ->select([
                '*',
                ['entityTeam.teamId', 'stub'],
            ])
            ->join('EntityTeam', 'entityTeam', [
                'teamId:' => 'id',
                'entityId' => '1',
                'deleted' => false,
                'entityType' => 'Account',
            ])
            ->where([])
            ->build();

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($query)
        );
    }

    public function testSwitch1(): void
    {
        $sql = "SELECT CASE WHEN 1 THEN '1' WHEN 0 THEN '0' ELSE NULL END AS `value`";

        $query = SelectBuilder::create()
            ->select('SWITCH:(1, "1", 0, "0", null)', 'value')
            ->build();

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($query)
        );
    }

    public function testSwitch2(): void
    {
        $sql = "SELECT CASE WHEN 1 THEN '1' WHEN 0 THEN '0' END AS `value`";

        $query = SelectBuilder::create()
            ->select('SWITCH:(1, "1", 0, "0")', 'value')
            ->build();

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($query)
        );
    }

    public function testMap1(): void
    {
        $sql =
            "SELECT CASE post.number WHEN 1 THEN '1' WHEN 0 THEN '0' ELSE NULL END AS `value` " .
            "FROM `post` WHERE post.deleted = 0";

        $query = SelectBuilder::create()
            ->select('MAP:(post.number, 1, "1", 0, "0", null)', 'value')
            ->from('Post')
            ->build();

        $this->assertEquals(
            $sql,
            $this->query->composeSelect($query)
        );
    }

    public function testSelections1(): void
    {
        $query1 = SelectBuilder::create()
            ->select(['number'])
            ->from('Post')
            ->build();

        $query2 = SelectBuilder::create()
            ->select($query1->getSelect())
            ->from('Post')
            ->build();

        $this->assertEquals(
            $this->query->composeSelect($query1),
            $this->query->composeSelect($query2)
        );
    }

    public function testStringWithColon(): void
    {
        $query = SelectBuilder::create()
            ->select(["'2020-10-10 20:20:20'"])
            ->from('Post')
            ->build();

        $sql = $this->query->composeSelect($query);

        $this->assertIsString($sql);
    }

    public function testAlias1(): void
    {
        $query = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->where(['subQuery.#someId' => '1'])
            ->withDeleted()
            ->build();

        $expectedSql = "SELECT post.id AS `id` FROM `post` WHERE subQuery.someId = '1'";

        $sql = $this->query->composeSelect($query);

        $this->assertEquals($expectedSql, $sql);
    }

    public function testAlias2(): void
    {
        $query = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->where(['#someId' => '1'])
            ->withDeleted()
            ->build();

        $expectedSql = "SELECT post.id AS `id` FROM `post` WHERE someId = '1'";

        $sql = $this->query->composeSelect($query);

        $this->assertEquals($expectedSql, $sql);
    }

    public function testAlias3(): void
    {
        $query = SelectBuilder::create()
            ->select('id')
            ->from('Post')
            ->leftJoin(
                'Test',
                'test',
                ['test.#testId' => '1']
            )
            ->withDeleted()
            ->build();

        $expectedSql = "SELECT post.id AS `id` FROM `post` LEFT JOIN `test` AS `test` ON test.testId = '1'";

        $sql = $this->query->composeSelect($query);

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
            "SELECT post.id AS `id` FROM `post` LEFT JOIN " .
            "(SELECT test.id AS `someId` FROM `test`) AS `sqAlias` ON sqAlias.someId = post.id";

        $sql = $this->query->composeSelect($query);

        $this->assertEquals($expectedSql, $sql);
    }

    public function testWithRecursive1(): void
    {
        $query = (new SelectBuilder())
            ->select('id')
            ->from('Test', 'test')
            ->withRecursive(
                UnionBuilder::create()
                    ->all()
                    ->query(
                        SelectBuilder::create()
                            ->select([
                                Selection::fromString('order')->withNoAlias(),
                                'id',
                                'parentId'
                            ])
                            ->from('Category')
                            ->where(['parentId' => null])
                            ->build()
                    )
                    ->query(
                        SelectBuilder::create()
                            ->select([
                                Selection::fromString('order')->withNoAlias(),
                                'id',
                                'parentId',
                            ])
                            ->from('Category')
                            ->join(
                                Join::createWithTableTarget('CommonTable', 'comTab')
                                    ->withConditions(
                                        Cond::equal(
                                            Expression::column('comTab.id'),
                                            Expression::column('parentId'),
                                        )
                                    )
                            )
                            ->where(['parentId' => null])
                            ->build()
                    )
                    ->build(),
                'CommonTable'
            )
            ->join(
                Join::createWithTableTarget('CommonTable', 'comTab')
                    ->withConditions(
                        Cond::equal(
                            Expression::column('comTab.id'),
                            Expression::column('categoryId'),
                        )
                    )
            )
            ->withDeleted()
            ->build();

        $sql = $this->query->composeSelect($query);

        $expected =
            "WITH RECURSIVE `common_table` AS (" .
            "(SELECT category.order, category.id AS `id`, category.parent_id AS `parentId` FROM `category` " .
            "WHERE category.parent_id IS NULL) UNION ALL " .
            "(SELECT category.order, category.id AS `id`, category.parent_id AS `parentId` FROM `category` " .
            "JOIN `common_table` AS `comTab` ON comTab.id = category.parent_id " .
            "WHERE category.parent_id IS NULL)) SELECT test.id AS `id` FROM `test` AS `test` " .
            "JOIN `common_table` AS `comTab` ON comTab.id = test.category_id";

        $this->assertEquals($expected, $sql);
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

        $sql = $this->query->composeSelect($query);

        $expectedSql =
            "SELECT contact.id AS `id`, contact.first_name AS `firstName`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` " .
            "WHERE star_subscription.user_id = 'user1' " .
            "AND star_subscription.entity_type = 'Contact' " .
            "AND star_subscription.entity_id = contact.id) AS `isStarred` " .
            "FROM `contact` AS `contact` " .
            "WHERE contact.deleted = 0";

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
            ->select(Cond::exists($subQuery), 'isStarred')
            ->build();

        $sql = $this->query->composeSelect($query);

        $expectedSql =
            "SELECT c.id AS `id`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` " .
            "WHERE star_subscription.user_id = 'user1' " .
            "AND star_subscription.entity_type = 'Contact' " .
            "AND star_subscription.entity_id = c.id) AS `isStarred` " .
            "FROM `contact` AS `c` " .
            "WHERE c.deleted = 0";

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

        $sql = $this->query->composeSelect($query);

        $expectedSql =
            "SELECT comment.id AS `id`, post.name AS `postName`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` " .
            "WHERE star_subscription.user_id = 'user1' " .
            "AND star_subscription.entity_type = 'Comment' " .
            "AND star_subscription.entity_id = comment.id) AS `isStarred` " .
            "FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0";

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

        $sql = $this->query->composeSelect($countQuery);

        $expectedSql =
            "SELECT COUNT(contact.id) AS `value` " .
            "FROM `contact` AS `contact` " .
            "WHERE contact.deleted = 0";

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

        $exists = Cond::exists($subQuery);

        // 1. Bare $exists in raw select (first item -> tests isSelectAll + getBelongsToJoinsPart + getSelectPart)
        $bareQuery = Select::fromRaw([
            'from' => 'Comment',
            'select' => [$exists],
        ]);
        $this->assertSame(
            "SELECT EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user1' AND starSubscription.entity_type = 'Comment' " .
            "AND starSubscription.entity_id = comment.id) " .
            "FROM `comment` WHERE comment.deleted = 0",
            $this->query->composeSelect($bareQuery)
        );

        // 2. [$exists] without alias
        $noAliasArrayQuery = Select::fromRaw([
            'from' => 'Comment',
            'select' => [[$exists]],
        ]);
        $this->assertSame(
            "SELECT EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user1' AND starSubscription.entity_type = 'Comment' " .
            "AND starSubscription.entity_id = comment.id) " .
            "FROM `comment` WHERE comment.deleted = 0",
            $this->query->composeSelect($noAliasArrayQuery)
        );

        // 3. [$exists, ''] explicit empty alias
        $emptyAliasQuery = Select::fromRaw([
            'from' => 'Comment',
            'select' => [[$exists, '']],
        ]);
        $this->assertSame(
            "SELECT EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user1' AND starSubscription.entity_type = 'Comment' " .
            "AND starSubscription.entity_id = comment.id) " .
            "FROM `comment` WHERE comment.deleted = 0",
            $this->query->composeSelect($emptyAliasQuery)
        );

        // 4. [$exists, 'isStarred'] with belongsTo relation
        $aliasedQuery = Select::fromRaw([
            'from' => 'Comment',
            'select' => [[$exists, 'isStarred'], 'postName'],
        ]);
        $this->assertSame(
            "SELECT EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user1' AND starSubscription.entity_type = 'Comment' " .
            "AND starSubscription.entity_id = comment.id) AS `isStarred`, post.name AS `postName` " .
            "FROM `comment` LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0",
            $this->query->composeSelect($aliasedQuery)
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
            "SELECT knowledge_base_article.id AS `id`, knowledge_base_article.name AS `name`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user1' " .
            "AND starSubscription.entity_type = 'KnowledgeBaseArticle' " .
            "AND starSubscription.entity_id = knowledge_base_article.id) AS `isStarred` " .
            "FROM `knowledge_base_article` WHERE knowledge_base_article.deleted = 0",
            $this->query->composeSelect($kbaQuery)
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
            "SELECT case.id AS `id`, case.name AS `name`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user1' " .
            "AND starSubscription.entity_type = 'Case' " .
            "AND starSubscription.entity_id = case.id) AS `isStarred` " .
            "FROM `case` WHERE case.deleted = 0",
            $this->query->composeSelect($caseQuery)
        );
    }

    public function testSelectExistsInvalidRawItemsThrowRuntimeException(): void
    {
        $subQuery = SelectBuilder::create()
            ->from('StarSubscription', 'starSubscription')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->build();

        $exists = Cond::exists($subQuery);

        foreach ([[[$exists, 123]], [['k' => $exists]]] as $rawSelect) {
            try {
                $this->query->composeSelect(Select::fromRaw([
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
            "SELECT outerPost.id AS `id`, " .
            "EXISTS (SELECT comment.id AS `id`, post.name AS `postName` " .
            "FROM `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE post.name = 'Alpha' AND comment.deleted = 0) AS `hasMatchingComment` " .
            "FROM `post` AS `outerPost` WHERE outerPost.deleted = 0",
            $this->query->composeSelect($queryWithForeignSelect)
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
            "SELECT outerPost.id AS `id`, " .
            "EXISTS (SELECT comment.id AS `id`, comment.post_id AS `postId`, post.name AS `postName`, " .
            "comment.name AS `name`, comment.deleted AS `deleted` " .
            "FROM `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE post.name = 'Beta' AND comment.deleted = 0) AS `hasAnyComment` " .
            "FROM `post` AS `outerPost` WHERE outerPost.deleted = 0",
            $this->query->composeSelect($querySelectAll)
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
            "SELECT outerPost.id AS `id`, " .
            "EXISTS (SELECT 1 FROM `comment` " .
            "WHERE comment.post_id = outerPost.id AND comment.deleted = 0) AS `hasChildComment` " .
            "FROM `post` AS `outerPost` WHERE outerPost.deleted = 0",
            $this->query->composeSelect($queryCorrelated)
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
            "SELECT outerAcc.id AS `id`, " .
            "EXISTS (SELECT 1 FROM `contact` " .
            "JOIN `account` AS `account` ON account.id = contact.id " .
            "WHERE account.name = 'Acme' AND contact.deleted = 0) AS `hasContact` " .
            "FROM `account` AS `outerAcc` WHERE outerAcc.deleted = 0",
            $this->query->composeSelect($query)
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
            "SELECT outerAcc.id AS `id`, " .
            "EXISTS (SELECT outerAcc.id) AS `hasAcc` " .
            "FROM `account` AS `outerAcc` WHERE outerAcc.deleted = 0";

        $this->assertSame($expectedSql, $this->query->composeSelect($query));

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
            "SELECT outerAcc.id AS `id`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user1' " .
            "AND starSubscription.entity_type = 'Account' " .
            "AND starSubscription.entity_id = outerAcc.id) AS `isStarred` " .
            "FROM `account` AS `outerAcc` WHERE outerAcc.deleted = 0",
            $this->query->composeSelect($query)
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

        // Mirrors list_account_deep_offset: BELONGS_TO assignedUser joined, HAS_ONE originalLead NOT joined.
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
            "SELECT deferred_account.id AS `id`, deferred_account.name AS `name`, " .
            "assignedUser.name AS `assignedUserName`, " .
            "EXISTS (SELECT 1 FROM `star_subscription` AS `starSubscription` " .
            "WHERE starSubscription.user_id = 'user1' " .
            "AND starSubscription.entity_type = 'DeferredAccount' " .
            "AND starSubscription.entity_id = deferred_account.id) AS `isStarred` " .
            "FROM (SELECT deferred_account.id AS `id` FROM `deferred_account` USE INDEX (`IDX_CREATED_AT`) " .
            "WHERE deferred_account.deleted = 0 " .
            "ORDER BY deferred_account.created_at DESC, deferred_account.id DESC LIMIT 20000, 50) AS `_espo_lrl` " .
            "JOIN `deferred_account` AS `deferred_account` ON deferred_account.id = _espo_lrl.id " .
            "LEFT JOIN `account` AS `assignedUser` ON deferred_account.assigned_user_id = assignedUser.id " .
            "AND assignedUser.deleted = 0 " .
            "ORDER BY deferred_account.created_at DESC, deferred_account.id DESC";

        $this->assertSame($expectedSql, $this->query->composeSelect($query));

        // Exact threshold boundary (OFFSET 1000) is eligible.
        $thresholdQuery = SelectBuilder::create()
            ->from('Comment')
            ->select(['id', 'postName'])
            ->order('name', 'ASC')
            ->limit(1000, 10)
            ->build();

        $expectedThresholdSql =
            "SELECT comment.id AS `id`, post.name AS `postName` " .
            "FROM (SELECT comment.id AS `id` FROM `comment` WHERE comment.deleted = 0 " .
            "ORDER BY comment.name ASC LIMIT 1000, 10) AS `_espo_lrl` " .
            "JOIN `comment` AS `comment` ON comment.id = _espo_lrl.id " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "ORDER BY comment.name ASC";

        $this->assertSame($expectedThresholdSql, $this->query->composeSelect($thresholdQuery));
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
            "SELECT account.id AS `id`, account.name AS `name` " .
            "FROM (SELECT account.id AS `id` FROM `account` ORDER BY account.name ASC LIMIT 2000, 25) AS `_espo_lrl` " .
            "JOIN `account` AS `account` ON account.id = _espo_lrl.id " .
            "ORDER BY account.name ASC",
            $this->query->composeSelect($emptyWhereQuery)
        );

        // Custom fromAlias with prefixed ORDER BY and WHERE EXISTS referencing primary alias.
        $safeExists = SelectBuilder::create()
            ->from('StarSubscription', 'ss')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where(['ss.entityId:' => 'c.id'])
            ->withDeleted()
            ->build();

        $customAliasQuery = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select(['id', 'postName'])
            ->where(Cond::exists($safeExists))
            ->order('c.name', 'DESC')
            ->limit(1500, 20)
            ->build();

        $this->assertSame(
            "SELECT c.id AS `id`, post.name AS `postName` " .
            "FROM (SELECT c.id AS `id` FROM `comment` AS `c` " .
            "WHERE EXISTS (SELECT 1 FROM `star_subscription` AS `ss` WHERE ss.entity_id = c.id) " .
            "AND c.deleted = 0 ORDER BY c.name DESC LIMIT 1500, 20) AS `_espo_lrl` " .
            "JOIN `comment` AS `c` ON c.id = _espo_lrl.id " .
            "LEFT JOIN `post` AS `post` ON c.post_id = post.id AND post.deleted = 0 " .
            "ORDER BY c.name DESC",
            $this->query->composeSelect($customAliasQuery)
        );

        // Derived alias collision with fromAlias `_espo_lrl` -> `_espo_lrl_1`.
        $collisionQuery = SelectBuilder::create()
            ->from('Account', '_espo_lrl')
            ->select(['id', 'name'])
            ->order('name', 'ASC')
            ->limit(1000, 10)
            ->build();

        $this->assertSame(
            "SELECT _espo_lrl.id AS `id`, _espo_lrl.name AS `name` " .
            "FROM (SELECT _espo_lrl.id AS `id` FROM `account` AS `_espo_lrl` WHERE _espo_lrl.deleted = 0 " .
            "ORDER BY _espo_lrl.name ASC LIMIT 1000, 10) AS `_espo_lrl_1` " .
            "JOIN `account` AS `_espo_lrl` ON _espo_lrl.id = _espo_lrl_1.id " .
            "ORDER BY _espo_lrl.name ASC",
            $this->query->composeSelect($collisionQuery)
        );
    }

    public function testDeferredJoinBelowThresholdUnchanged(): void
    {
        $query = SelectBuilder::create()
            ->from('Comment')
            ->select(['id', 'name', 'postName'])
            ->order('name', 'DESC')
            ->limit(999, 50)
            ->build();

        $expectedSql =
            "SELECT comment.id AS `id`, comment.name AS `name`, post.name AS `postName` FROM `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0 ORDER BY comment.name DESC LIMIT 999, 50";

        $this->assertSame($expectedSql, $this->query->composeSelect($query));

        // LIMIT 0 is ineligible.
        $zeroLimitQuery = SelectBuilder::create()
            ->from('Comment')
            ->select(['id', 'name', 'postName'])
            ->order('name', 'DESC')
            ->limit(2000, 0)
            ->build();

        $this->assertStringNotContainsString('_espo_lrl', $this->query->composeSelect($zeroLimitQuery));
    }

    public function testDeferredJoinIneligibleModifiersUnchanged(): void
    {
        // DISTINCT
        $distinctSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->distinct()
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $distinctSql);

        // GROUP BY
        $groupBySql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name'])
                ->group('id')
                ->group('name')
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $groupBySql);

        // HAVING
        $havingSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name'])
                ->having(['name' => 'a'])
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $havingSql);

        // FOR UPDATE / FOR SHARE
        $forUpdateSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->forUpdate()
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $forUpdateSql);

        $forShareSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->forShare()
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $forShareSql);

        // No ORDER BY
        $noOrderSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $noOrderSql);

        // customWhere / customJoin / customHaving
        $customWhereSql = $this->query->composeSelect(
            Select::fromRaw([
                'from' => 'Account',
                'select' => ['id', 'name'],
                'customWhere' => "AND account.name = 'x'",
                'orderBy' => 'name',
                'offset' => 2000,
                'limit' => 50,
            ])
        );
        $this->assertStringNotContainsString('_espo_lrl', $customWhereSql);

        // WITH RECURSIVE
        $cteUnion = UnionBuilder::create()
            ->query(SelectBuilder::create()->from('Category')->select(['id', 'parentId'])->build())
            ->query(SelectBuilder::create()->from('Category')->select(['id', 'parentId'])->build())
            ->build();

        $withRecursiveSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Account')
                ->select(['id', 'name'])
                ->withRecursive($cteUnion, 'Tree')
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $withRecursiveSql);
    }

    public function testDeferredJoinIneligibleJoinsUnchanged(): void
    {
        // Explicit LEFT JOIN
        $explicitLeftJoinSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->leftJoin('post')
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $explicitLeftJoinSql);

        // Explicit INNER JOIN
        $explicitJoinSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name'])
                ->join('post')
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $explicitJoinSql);

        // Custom select attribute that injects a join (TestWhere.test1)
        $customSelectJoinSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('TestWhere')
                ->select(['id', 'test1'])
                ->order('test', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $customSelectJoinSql);

        // Implicit HAS_ONE join via selected foreign attribute (DeferredAccount.originalLeadName)
        $hasOneExplicitSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('DeferredAccount')
                ->select(['id', 'name', 'originalLeadName'])
                ->order('createdAt', 'DESC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $hasOneExplicitSql);

        // Implicit HAS_ONE join via wildcard / default SELECT * on DeferredAccount
        $hasOneSelectAllSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('DeferredAccount')
                ->order('createdAt', 'DESC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $hasOneSelectAllSql);

        // Implicit BELONGS_TO join with non-id foreignKey (DeferredAccount.customFkRelName)
        $nonIdFkSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('DeferredAccount')
                ->select(['id', 'name', 'customFkRelName'])
                ->order('createdAt', 'DESC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $nonIdFkSql);
    }

    public function testDeferredJoinIneligibleWhereAndOrderByUnchanged(): void
    {
        // WHERE referencing foreign attribute
        $whereForeignSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(['postName' => 'Alpha'])
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $whereForeignSql);

        // WHERE referencing relation alias
        $whereRelAliasSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(['post.name' => 'Alpha'])
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $whereRelAliasSql);

        // WHERE referencing non-storable attribute with custom where SQL
        $whereCustomSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Contact')
                ->select(['id', 'firstName', 'lastName'])
                ->where(['name*' => 'John%'])
                ->order('firstName', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $whereCustomSql);

        // WHERE EXISTS referencing outer implicit join alias `post`
        $unsafeExistsSubQuery = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where(['n.name:' => 'post.name'])
            ->withDeleted()
            ->build();

        $whereExistsImplicitJoinSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($unsafeExistsSubQuery))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $whereExistsImplicitJoinSql);

        // ORDER BY referencing foreign attribute
        $orderForeignSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->order('postName', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $orderForeignSql);

        // ORDER BY referencing relation alias
        $orderRelAliasSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->order('post.name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $orderRelAliasSql);

        // ORDER BY positional integer
        $orderPositionalIntSql = $this->query->composeSelect(
            Select::fromRaw([
                'from' => 'Comment',
                'select' => ['id', 'name', 'postName'],
                'orderBy' => 1,
                'order' => 'ASC',
                'offset' => 2000,
                'limit' => 50,
            ])
        );
        $this->assertStringNotContainsString('_espo_lrl', $orderPositionalIntSql);

        // ORDER BY positional string (as normalized by SelectBuilder)
        $orderPositionalStrSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->order([1])
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $orderPositionalStrSql);

        // ORDER BY custom order attribute (Contact.name)
        $orderCustomSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Contact')
                ->select(['id', 'firstName', 'lastName'])
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $orderCustomSql);

        // ORDER BY complex expression / LIST: / #alias
        foreach (['LOWER:name', 'LIST:name:a,b', '#name'] as $exprOrder) {
            $exprOrderSql = $this->query->composeSelect(
                SelectBuilder::create()
                    ->from('Account')
                    ->select(['id', 'name'])
                    ->order($exprOrder, 'ASC')
                    ->limit(2000, 50)
                    ->build()
            );
            $this->assertStringNotContainsString('_espo_lrl', $exprOrderSql, "Failed for orderBy=$exprOrder");
        }
    }

    public function testDeferredJoinWorthwhileGate(): void
    {
        // SELECT id only with no joins -> NOT worthwhile, unchanged.
        $idOnlyQuery = SelectBuilder::create()
            ->from('Account')
            ->select(['id'])
            ->order('name', 'ASC')
            ->limit(20000, 50)
            ->build();

        $this->assertSame(
            "SELECT account.id AS `id` FROM `account` WHERE account.deleted = 0 " .
            "ORDER BY account.name ASC LIMIT 20000, 50",
            $this->query->composeSelect($idOnlyQuery)
        );

        // SELECT EXISTS only with no joins -> WORTHWHILE, uses deferred join.
        $subQuery = SelectBuilder::create()
            ->from('StarSubscription', 'ss')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where(['ss.entityId:' => 'account.id'])
            ->withDeleted()
            ->build();

        $existsOnlyQuery = SelectBuilder::create()
            ->from('Account')
            ->select(Selection::fromExists($subQuery, 'isStarred'))
            ->order('name', 'ASC')
            ->limit(20000, 50)
            ->build();

        $this->assertStringContainsString('AS `_espo_lrl`', $this->query->composeSelect($existsOnlyQuery));

        // Nested AND/OR/NOT with primary storable columns -> eligible.
        $nestedSafeWhere = SelectBuilder::create()
            ->from('Comment')
            ->select(['id', 'name', 'postName'])
            ->where(
                Cond::and(
                    Cond::notEqual(Expression::column('name'), null),
                    Cond::or(
                        Cond::equal(Expression::column('name'), 'A'),
                        Cond::not(Cond::equal(Expression::column('postId'), 'p1'))
                    )
                )
            )
            ->order('name', 'ASC')
            ->limit(2000, 50)
            ->build();

        $this->assertStringContainsString('AS `_espo_lrl`', $this->query->composeSelect($nestedSafeWhere));

        // Nested OR with one foreign branch -> ineligible.
        $nestedUnsafeWhere = SelectBuilder::create()
            ->from('Comment')
            ->select(['id', 'name', 'postName'])
            ->where([
                'OR' => [
                    ['name' => 'A'],
                    ['postName' => 'B'],
                ],
            ])
            ->order('name', 'ASC')
            ->limit(2000, 50)
            ->build();

        $this->assertStringNotContainsString('_espo_lrl', $this->query->composeSelect($nestedUnsafeWhere));

        // WHERE IN (=s) subquery referencing outer implicit join alias -> ineligible.
        $unsafeInSubQuery = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->where(['n.name:' => 'post.name'])
            ->withDeleted()
            ->build();

        $whereInUnsafeSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(['id=s' => $unsafeInSubQuery])
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $whereInUnsafeSql);

        // WHERE EXISTS subquery referencing outer implicit join via unjoined foreign attribute -> ineligible.
        $unsafeForeignExistsSubQuery = SelectBuilder::create()
            ->from('Comment', 'c2')
            ->select(['id'])
            ->where(['postName' => 'Alpha'])
            ->withDeleted()
            ->build();

        $whereForeignExistsSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($unsafeForeignExistsSubQuery))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $whereForeignExistsSql);

        // Ungrouped aggregate in SELECT -> ineligible.
        $aggregateSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Account')
                ->select(['COUNT:id', 'MAX:name'])
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $aggregateSql);
    }

    public function testDeferredJoinExtraAndAdditionalSelectColumnsFallback(): void
    {
        // Catch #1: extraAdditionalSelect with aggregate on outer query -> falls back.
        $extraAdditionalSql = $this->query->composeSelect(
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
        $this->assertStringNotContainsString('_espo_lrl', $extraAdditionalSql);

        // Catch #1: additionalSelectColumns on outer query -> falls back.
        $additionalColumnsSql = $this->query->composeSelect(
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
        $this->assertStringNotContainsString('_espo_lrl', $additionalColumnsSql);

        // Catch #1: subquery with extraAdditionalSelect referencing outer implicit join -> falls back.
        $subWithExtraSelect = Select::fromRaw([
            'from' => 'Note',
            'fromAlias' => 'n',
            'select' => ['id'],
            'extraAdditionalSelect' => ['post.name'],
            'withDeleted' => true,
        ]);

        $outerWithSubExtraSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subWithExtraSelect))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $outerWithSubExtraSql);

        // Catch #1: subquery with additionalSelectColumns -> falls back.
        $subWithAdditionalCols = Select::fromRaw([
            'from' => 'Note',
            'fromAlias' => 'n',
            'select' => ['id'],
            'additionalSelectColumns' => ['post.name'],
            'withDeleted' => true,
        ]);

        $outerWithSubAdditionalColsSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subWithAdditionalCols))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $outerWithSubAdditionalColsSql);
    }

    public function testDeferredJoinDisabledInNestedSubqueries(): void
    {
        // Catch #2: nested subquery with offset >= 1000 referencing grandparent column inside WHERE EXISTS
        // must NOT emit _espo_lrl (breaks MariaDB 11.4 correlated derived table scoping).
        $grandparentCorrelatedExists = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(Selection::create(Expression::value(1))->withNoAlias())
            ->where(['n.parentId:' => 'outerPost.id'])
            ->withDeleted()
            ->build();

        $nestedDeepSub = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select(['id', 'name'])
            ->where(Cond::exists($grandparentCorrelatedExists))
            ->order('c.name', 'ASC')
            ->limit(2000, 50)
            ->build();

        $whereExistsSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Post', 'outerPost')
                ->select(['id', 'name'])
                ->where(Cond::exists($nestedDeepSub))
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $whereExistsSql);

        // Catch #2: SELECT EXISTS with nested deep-offset subquery.
        $selectExistsSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Post', 'outerPost')
                ->select(['id', Selection::fromExists($nestedDeepSub, 'hasDeepComment')])
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $selectExistsSql);

        // Catch #2: WHERE =s / IN with nested deep-offset subquery.
        $nestedInSub = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select(['postId', 'name'])
            ->where(Cond::exists($grandparentCorrelatedExists))
            ->order('c.name', 'ASC')
            ->limit(2000, 50)
            ->build();

        $whereInSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Post', 'outerPost')
                ->select(['id', 'name'])
                ->where(['id=s' => $nestedInSub])
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $whereInSql);

        // Catch #2: HAVING EXISTS with nested deep-offset subquery.
        $havingExistsSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Post', 'outerPost')
                ->select(['id', 'name'])
                ->group('id')
                ->having(Cond::exists($nestedDeepSub))
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $havingExistsSql);

        // Catch #2: JOIN derived table with deep-offset subquery.
        $derivedJoinSub = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select(['id', 'postId'])
            ->order('c.name', 'ASC')
            ->limit(2000, 50)
            ->build();

        $joinDerivedSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Post', 'outerPost')
                ->select(['id', 'name'])
                ->join(
                    Join::create($derivedJoinSub, 'deepComments')
                        ->withConditions(Cond::equal(Expression::column('deepComments.postId'), Expression::column('outerPost.id')))
                )
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $joinDerivedSql);

        // Catch #2: fromQuery with deep-offset subquery.
        $fromQuerySql = $this->query->composeSelect(
            SelectBuilder::create()
                ->fromQuery($derivedJoinSub, 'sub')
                ->select(['sub.id'])
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $fromQuerySql);

        // Top-level UNION branches keep depth 0 and remain eligible.
        $unionBranch1 = SelectBuilder::create()
            ->from('Account')
            ->select(['id', 'name'])
            ->order('name', 'ASC')
            ->limit(2000, 50)
            ->build();

        $unionBranch2 = SelectBuilder::create()
            ->from('Team')
            ->select(['id', 'name'])
            ->order('name', 'ASC')
            ->limit(2000, 50)
            ->build();

        $unionSql = $this->query->composeUnion(
            UnionBuilder::create()->query($unionBranch1)->query($unionBranch2)->build()
        );
        $this->assertStringContainsString('AS `_espo_lrl`', $unionSql);
    }

    public function testDeferredJoinSubqueryDerivedJoinTargetAndSequentialOnFallback(): void
    {
        // Catch #3a: derived-table JOIN target aliased to outer join alias `post`, referencing outer `post.name`.
        $derivedTarget = SelectBuilder::create()
            ->from('Account', 'a')
            ->select(['id'])
            ->where(['a.name:' => 'post.name'])
            ->withDeleted()
            ->build();

        $subWithDerivedShadow = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->join(
                Join::create($derivedTarget, 'post')
                    ->withConditions(Cond::equal(Expression::column('id'), Expression::column('n.id')))
            )
            ->withDeleted()
            ->build();

        $derivedShadowSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subWithDerivedShadow))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $derivedShadowSql);

        // Catch #3b: earlier JOIN ON references outer `post.name` before later JOIN shadows `post`.
        $subSequentialOn = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->join('Account', 'a', ['a.name:' => 'post.name'])
            ->join('Post', 'post', ['id:' => 'n.parentId'])
            ->withDeleted()
            ->build();

        $sequentialOnSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subSequentialOn))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $sequentialOnSql);

        // Catch #3c: earlier joinConditions[$alias] references outer `post.name` before later JOIN shadows `post`.
        $subJoinConditions = Select::fromRaw([
            'from' => 'Note',
            'fromAlias' => 'n',
            'select' => ['id'],
            'joins' => [
                ['Account', 'a'],
                ['Post', 'post', ['id:' => 'n.parentId']],
            ],
            'joinConditions' => [
                'a' => ['a.name:' => 'post.name'],
            ],
            'withDeleted' => true,
        ]);

        $joinConditionsSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subJoinConditions))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $joinConditionsSql);
    }

    public function testDeferredJoinIsNotValueArrayAndExpressionWhitespaceFallback(): void
    {
        // Catch #4: $isNotValue with array right in outer WHERE -> falls back.
        $outerIsNotValueArraySql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(['name:' => ['post.name', 'name']])
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $outerIsNotValueArraySql);

        // Catch #4: $isNotValue with array right in subquery WHERE -> falls back.
        $subIsNotValueArray = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->where(['n.name:' => ['post.name', 'n.name']])
            ->withDeleted()
            ->build();

        $subIsNotValueArraySql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subIsNotValueArray))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $subIsNotValueArraySql);

        // Catch #5: whitespace after ':' and trailing whitespace in SELECT aggregate expression -> falls back.
        foreach (['TRIM: (COUNT:(id))', 'TRIM:(COUNT:(id)) ', 'ADD:(1, COUNT: (id))'] as $expr) {
            $whitespaceAggSql = $this->query->composeSelect(
                SelectBuilder::create()
                    ->from('Account')
                    ->select([[$expr, 'x'], 'name'])
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            );
            $this->assertStringNotContainsString('_espo_lrl', $whitespaceAggSql, "Failed for select expr: '$expr'");
        }

        // Catch #5: whitespace after ':' in outer WHERE expression referencing join alias -> falls back.
        $whereWhitespaceSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(['LOWER: (post.name)' => 'alpha'])
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $whereWhitespaceSql);

        // Catch #5: LIST: value containing ':' in subquery ORDER BY -> falls back.
        $subListWithColon = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->order('LIST:post.name:09:00,10:00')
            ->withDeleted()
            ->build();

        $listColonSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subListWithColon))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $listColonSql);
    }

    public function testDeferredJoinCustomSelectMetadataNonAllowlistedFunctionsAndMaxLimit(): void
    {
        // Catch #6: custom 'select' metadata (raw SQL, 'sql' key, expression aggregate) and select-all -> falls back.
        foreach ([['id', 'aggCount'], ['id', 'windowRank'], ['id', 'exprAgg'], ['*'], null] as $select) {
            $builder = SelectBuilder::create()
                ->from('DeferredCustomAgg')
                ->order('name', 'ASC')
                ->limit(2000, 50);

            if ($select !== null) {
                $builder->select($select);
            }

            $sql = $this->query->composeSelect($builder->build());
            $this->assertStringNotContainsString('_espo_lrl', $sql);
        }

        // Catch #6: non-allowlisted custom function (GROUP_CONCAT) via FunctionConverterFactory -> falls back.
        $groupConcatConverter = $this->createMock(FunctionConverter::class);
        $groupConcatConverter
            ->expects($this->any())
            ->method('convert')
            ->willReturn('GROUP_CONCAT(account.id)');

        $functionConverterFactory = $this->createMock(FunctionConverterFactory::class);
        $functionConverterFactory
            ->expects($this->any())
            ->method('isCreatable')
            ->with('GROUP_CONCAT')
            ->willReturn(true);
        $functionConverterFactory
            ->expects($this->any())
            ->method('create')
            ->with('GROUP_CONCAT')
            ->willReturn($groupConcatConverter);

        $customComposer = new QueryComposer($this->pdo, $this->entityFactory, $this->metadata, $functionConverterFactory);
        $groupConcatSql = $customComposer->composeSelect(
            SelectBuilder::create()
                ->from('Account')
                ->select([['GROUP_CONCAT:(id)', 'ids'], 'name'])
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $groupConcatSql);

        // Catch #6 positive: safe PersonName-style 'select' + FOREIGN 'selectForeign' stays eligible!
        $personSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('DeferredPerson')
                ->select(['id', 'name', 'assignedPersonName'])
                ->order('createdAt', 'DESC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringContainsString('AS `_espo_lrl`', $personSql);

        // Catch #7: limit > DEFERRED_JOIN_MAX_LIMIT (500) or limit > offset -> falls back; limit == 500 stays eligible.
        $limit501Sql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Account')
                ->select(['id', 'name'])
                ->order('name', 'ASC')
                ->limit(2000, 501)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $limit501Sql);

        $limitGtOffsetSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Account')
                ->select(['id', 'name'])
                ->order('name', 'ASC')
                ->limit(1000, 1001)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $limitGtOffsetSql);

        $limit500Sql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Account')
                ->select(['id', 'name'])
                ->order('name', 'ASC')
                ->limit(2000, 500)
                ->build()
        );
        $this->assertStringContainsString('AS `_espo_lrl`', $limit500Sql);
    }

    public function testDeferredJoinSubqueryHashAliasAndForeignAttributeExpressionsFallback(): void
    {
        // R2 Catch #1: Expression::alias('post.name') ('#post.name') inside subquery WHERE must be detected!
        $subHashAlias = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->where(Cond::equal(Expression::column('n.name'), Expression::alias('post.name')))
            ->withDeleted()
            ->build();

        $hashAliasSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subHashAlias))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $hashAliasSql);

        // R2 Catch #2a: foreign attribute 'postName' on subquery $isNotValue RHS
        $subForeignRhs = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select(['id'])
            ->where(['c.name:' => 'postName'])
            ->withDeleted()
            ->build();

        $foreignRhsSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subForeignRhs))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $foreignRhsSql);

        // R2 Catch #2b: foreign attribute 'postName' inside subquery complex LHS expression
        $subForeignComplex = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select(['id'])
            ->where(['LOWER:(postName)' => 'foo'])
            ->withDeleted()
            ->build();

        $foreignComplexSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subForeignComplex))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $foreignComplexSql);

        // onlyMiddle MANY_MANY in subquery exposes ONLY $alias (not $alias.'Middle'):
        // referencing outer implicit join alias `postMiddle` when subquery joins `tags` with alias `post` + onlyMiddle
        // must NOT think `postMiddle` is shadowed by the subquery!
        $subOnlyMiddle = SelectBuilder::create()
            ->from('Post', 'p')
            ->select(['id'])
            ->join(
                \Espo\ORM\Query\Part\Join::createWithRelationTarget('tags')
                    ->withAlias('tagAlias')
                    ->withOnlyMiddle()
            )
            ->where(['tagAliasMiddle.name' => 'x'])
            ->withDeleted()
            ->build();

        // Outer query has BELONGS_TO implicit join `tagAliasMiddle` (simulated via post alias collision check):
        $subOnlyMiddleOuterRef = SelectBuilder::create()
            ->from('Post', 'p')
            ->select(['id'])
            ->join(
                \Espo\ORM\Query\Part\Join::createWithRelationTarget('tags')
                    ->withAlias('post')
                    ->withOnlyMiddle()
            )
            ->where(['post.tagId' => 't1'])
            ->withDeleted()
            ->build();

        // When subquery joins tags AS post with onlyMiddle, `post` IS in scope (shadows outer `post`) -> eligible!
        $onlyMiddleShadowSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subOnlyMiddleOuterRef))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringContainsString('AS `_espo_lrl`', $onlyMiddleShadowSql);
    }

    public function testDeferredJoinUntrimmedWhereKeysFallback(): void
    {
        // Untrimmed logical keys inside subquery WHERE must NOT bypass isSubqueryWhereFreeOfAliases().
        foreach ([
            ['OR ' => ['post.name' => 'Alpha']],
            [' AND ' => ['post.name' => 'Alpha']],
            ['NOT ' => ['post.name' => 'Alpha']],
        ] as $idx => $subWhere) {
            $subQuery = SelectBuilder::create()
                ->from('Note', 'n')
                ->select(['id'])
                ->where($subWhere)
                ->withDeleted()
                ->build();

            $sql = $this->query->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(['id', 'name', 'postName'])
                    ->where(Cond::exists($subQuery))
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            );

            $this->assertStringNotContainsString(
                '_espo_lrl',
                $sql,
                'Deferred join must fall back for untrimmed subquery logical key case #' . $idx,
            );
        }

        // Untrimmed operator key on foreign attribute in subquery WHERE (`postName= `) must NOT bypass alias guard.
        $subForeignUntrimmed = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select(['id'])
            ->where(['postName= ' => 'Alpha'])
            ->withDeleted()
            ->build();

        $subForeignUntrimmedSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(['id', 'name', 'postName'])
                ->where(Cond::exists($subForeignUntrimmed))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringNotContainsString('_espo_lrl', $subForeignUntrimmedSql);

        // Untrimmed logical / EXISTS / operator keys in outer WHERE must also fall back.
        $unsafeSub = SelectBuilder::create()
            ->from('Note', 'n')
            ->select(['id'])
            ->where(['n.name:' => 'post.name'])
            ->withDeleted()
            ->build();

        foreach ([
            ['OR ' => ['postName' => 'Alpha']],
            ['NOT ' => ['post.name' => 'Alpha']],
            ['EXISTS ' => $unsafeSub],
            ['postName= ' => 'Alpha'],
        ] as $idx => $outerWhere) {
            $sql = $this->query->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(['id', 'name', 'postName'])
                    ->where($outerWhere)
                    ->order('name', 'ASC')
                    ->limit(2000, 50)
                    ->build()
            );

            $this->assertStringNotContainsString(
                '_espo_lrl',
                $sql,
                'Deferred join must fall back for untrimmed outer WHERE case #' . $idx,
            );
        }
    }

    public function testDeferredJoinSelectHashAliasExpressionFallback(): void
    {
        // Bug #1: unqualified `#`-prefixed alias expression in SELECT causes ambiguous column error
        // when deferred join projects `_espo_lrl.id` alongside `JOIN account AS account`.
        foreach ([
            ['id', ['#id', 'rawId']],
            ['id', ['LOWER:(#id)', 'lowerId']],
        ] as $idx => $select) {
            $sql = $this->query->composeSelect(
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

        $aliasObjSql = $this->query->composeSelect(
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
        // correlates to outer `Case`'s implicit `LEFT JOIN account` -> must fall back.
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

        $sqlIn = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Case')
                ->select(['id', 'name', 'accountName'])
                ->where(Cond::exists($subExistsIn))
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

        $sqlNotIn = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Case')
                ->select(['id', 'name', 'accountName'])
                ->where(Cond::exists($subExistsNotIn))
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

        $sqlInherit = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Case')
                ->select(['id', 'name', 'accountName'])
                ->where(Cond::exists($subInheritEntity))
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

        $sqlCustomWhere = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Case')
                ->select(['id', 'name', 'accountName'])
                ->where(Cond::exists($subCustomWhere))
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

        $sqlSafe = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Case')
                ->select(['id', 'name', 'accountName'])
                ->where(Cond::exists($subSafe))
                ->order('name', 'ASC')
                ->limit(2000, 50)
                ->build()
        );
        $this->assertStringContainsString('AS `_espo_lrl`', $sqlSafe);
    }

    public function testR5F3AndRound4F5BackslashExpressionInjectionAndCurrencyCodeEscaping(): void
    {
        // 1. Util::isArgumentString() must reject single quotes, unclosed escaped quotes, and split literals.
        $this->assertFalse(Util::isArgumentString("'"));
        $this->assertFalse(Util::isArgumentString('"'));
        $this->assertFalse(Util::isArgumentString("'a\\'"));
        $this->assertFalse(Util::isArgumentString("'a', 'b'"));
        $this->assertTrue(Util::isArgumentString("''"));
        $this->assertTrue(Util::isArgumentString("'a\\\\'"));
        $this->assertTrue(Util::isArgumentString("'a\\\\\\'b'"));

        // 2. Util::parseArgumentListFromFunctionContent() must track escaped backslashes cleanly.
        $this->assertSame(
            ["'foo\\\\'", "'bar'"],
            Util::parseArgumentListFromFunctionContent("'foo\\\\', 'bar'")
        );
        $this->assertSame(
            ["'a\\\\'", "', name, '"],
            Util::parseArgumentListFromFunctionContent("'a\\\\', ', name, '")
        );

        // 3. Expr::concat() and Expr::in() with trailing backslash must NEVER inject unquoted columns.
        $concatQuery = SelectBuilder::create()
            ->from('Account')
            ->select(Expression::concat('a\\', ', name, '), 'leaked')
            ->build();
        $concatSql = $this->query->composeSelect($concatQuery);
        $this->assertStringNotContainsString(
            'account.name',
            $concatSql,
            'R5-F3: Trailing backslash in Expr::concat() must not inject column reference.'
        );

        $inQuery = SelectBuilder::create()
            ->from('Account')
            ->select('id')
            ->where(Expression::in(Expression::column('name'), ['a\\', ', name']))
            ->build();
        $inSql = $this->query->composeSelect($inQuery);
        $this->assertStringNotContainsString(
            ', account.name',
            $inSql,
            'R5-F3: Trailing backslash in Expr::in() must not inject column tautology.'
        );

        // 4. Verify exact unescaping round-trip passed to PDO::quote() for backslashes & quotes.
        $quotedInputs = [];
        $spyPdo = $this->createMock('MockPDO');
        $spyPdo->method('quote')->willReturnCallback(static function (string $s) use (&$quotedInputs): string {
            $quotedInputs[] = $s;

            return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $s) . "'";
        });
        $spyComposer = new QueryComposer($spyPdo, $this->entityFactory, $this->metadata);

        $roundTripQuery = SelectBuilder::create()
            ->from('Account')
            ->select(Expression::concat('a\\', "a\\'b", 'a\\\\b', "a'b"), 'rt')
            ->build();
        $spyComposer->composeSelect($roundTripQuery);
        $this->assertSame(['a\\', "a\\'b", 'a\\\\b', "a'b"], $quotedInputs);

        // 5. ROUND4-F5: FieldConverters\Currency::convert() must safely compose CURRENCY_RATE without raw interpolation.
        $malCode = "USD'), IF:(EQUAL:(1, 1), name, 0), CONCAT:('";
        $shortCode = "a')";
        $config = $this->createMock(\Espo\Core\Utils\Config::class);
        $config->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'currencyNoJoinMode' => true,
            default => null,
        });
        $configDataProvider = $this->createMock(\Espo\Core\Currency\ConfigDataProvider::class);
        $configDataProvider->method('getDefaultCurrency')->willReturn('USD');
        $configDataProvider->method('getCurrencyList')->willReturn([$malCode, $shortCode, 'USD']);

        $converter = new \Espo\Core\Utils\Database\Orm\FieldConverters\Currency($config, $configDataProvider);
        $fieldDefs = \Espo\ORM\Defs\FieldDefs::fromRaw(['type' => 'currency'], 'amount');
        $entityDefs = $converter->convert($fieldDefs, 'Account');
        $convertedSelect = $entityDefs->getAttribute('amountConverted')->getParam('select')['select'] ?? '';
        $this->assertIsString($convertedSelect);

        $seenCurrencyArgs = [];
        $rateConverter = new class ($seenCurrencyArgs) implements FunctionConverter {
            /** @param list<string> $seen */
            public function __construct(private array &$seen) {}

            public function convert(string ...$argumentList): string
            {
                $this->seen[] = $argumentList[0] ?? '';

                return '1.0';
            }
        };
        $fcFactory = $this->createMock(FunctionConverterFactory::class);
        $fcFactory->method('isCreatable')->willReturnCallback(static fn (string $name): bool => $name === 'CURRENCY_RATE');
        $fcFactory->method('create')->willReturn($rateConverter);

        $currencyComposer = new QueryComposer($spyPdo, $this->entityFactory, $this->metadata, $fcFactory);
        $currQuery = SelectBuilder::create()
            ->from('Account')
            ->select(Expression::create($convertedSelect), 'converted')
            ->build();
        $currSql = $currencyComposer->composeSelect($currQuery);
        $this->assertStringNotContainsString(
            'account.name',
            $currSql,
            'ROUND4-F5: Malicious currency code must not inject unquoted column expressions via CURRENCY_RATE.'
        );
        $this->assertCount(3, $seenCurrencyArgs);
        $this->assertSame("'USD\'), IF:(EQUAL:(1, 1), name, 0), CONCAT:(\''", $seenCurrencyArgs[0]);
        $this->assertSame("'a\')'", $seenCurrencyArgs[1]);
        $this->assertSame("'USD'", $seenCurrencyArgs[2]);
    }

    public function testR12F1F2F7CteUnionOrderListTzAndComplexAttributeExtraction(): void
    {
        // 1. R12-F1: quoteIdentifier() must escape embedded backticks, CTE name must be sanitized,
        //    and Union orderBy direction must be strictly allowlisted.
        $cteUnion = \Espo\ORM\Query\UnionBuilder::create()
            ->all()
            ->query(SelectBuilder::create()->from('Account')->select('id')->build())
            ->build();
        $cteQuery = SelectBuilder::create()
            ->from('Account')
            ->select('id')
            ->withRecursive($cteUnion, 'cte` as (select 1), `x')
            ->build();
        $cteSql = $this->query->composeSelect($cteQuery);
        $this->assertStringNotContainsString(
            '`cte` as (select 1)',
            $cteSql,
            'R12-F1: withRecursive CTE name must be sanitized before identifier quoting.'
        );

        $unionQuery = \Espo\ORM\Query\Union::fromRaw([
            'queries' => [
                SelectBuilder::create()->from('Account')->select('id')->build(),
            ],
            'orderBy' => [
                ['id', 'ASC, (SELECT 1)'],
            ],
        ]);
        $unionSql = $this->query->composeUnion($unionQuery);
        $this->assertStringNotContainsString(
            '(SELECT 1)',
            $unionSql,
            'R12-F1: Union ORDER BY direction must only allow ASC/DESC.'
        );
        $this->assertStringEndsWith('ORDER BY `id` ASC', $unionSql);

        // 2. R12-F2: LIST: ordering must stringify via Expression\Util (preserving colons, quotes, backslashes)
        //    instead of driver PDO::quote() and unlimited explode(':').
        $listQuery = SelectBuilder::create()
            ->from('Account')
            ->select('id')
            ->order("LIST:name:O'Brien,A:B,a\\_COMMA_secret")
            ->build();
        $listSql = $this->query->composeSelect($listQuery);
        $this->assertStringNotContainsString(
            'account.secret',
            $listSql,
            'R12-F2: LIST: ordering must not split trailing backslash/comma into column references.'
        );
        $this->assertStringContainsString(
            'A:B',
            $listSql,
            'R12-F2: LIST: ordering must preserve colons inside list values (explode limit 3).'
        );

        // 3. R12-F7 / QA 01:04 F3: Util::getAllAttributesFromComplexExpression() must check
        //    isArgumentString() BEFORE splitting on ':' and only skip leading '#'.
        $this->assertSame(
            ['name'],
            Util::getAllAttributesFromComplexExpression("CONCAT:(name, ':')")
        );
        $this->assertSame(
            ['createdAt'],
            Util::getAllAttributesFromComplexExpression("EQUAL:(createdAt, '2026-01-01 12:00:00')")
        );
        $this->assertSame(
            ['name'],
            Util::getAllAttributesFromComplexExpression("CONCAT:(name, ':teams.id')")
        );
        $this->assertSame(
            ['sec#ret', 'link.sec#ret', 'l#ink.secret'],
            Util::getAllAttributesFromComplexExpression('CONCAT:(sec#ret, link.sec#ret, l#ink.secret)')
        );
        $this->assertSame(
            [],
            Util::getAllAttributesFromComplexExpression('CONCAT:(#validAlias, sq.#validCol)')
        );

        // 4. R12-F3 (MySQL TZ symmetry): fractional offset rounding & non-numeric rejection.
        $tzRounded = SelectBuilder::create()
            ->from('Comment')
            ->select(Expression::create("TZ:(createdAt, '5.3')"), 't')
            ->build();
        $tzSql = $this->query->composeSelect($tzRounded);
        $this->assertStringContainsString("'+05:18'", $tzSql);

        $badTzThrown = false;
        try {
            $this->query->composeSelect(
                SelectBuilder::create()
                    ->from('Comment')
                    ->select(Expression::create("TZ:(createdAt, 'not-a-number')"), 't')
                    ->build()
            );
        } catch (\RuntimeException) {
            $badTzThrown = true;
        }
        $this->assertTrue($badTzThrown, 'TZ: must reject non-numeric offset strings.');

        // 5. R12 R2 blockers: empty/falsy function names (!:, 0:,  :) must throw Not allowed function
        //    instead of falling through to getFunctionArgumentPart(), and TZ: must reject overflow / out-of-range
        //    offsets & format -0.001 as +00:00.
        foreach (
            [
                "!:('name', '')",
                "0:('name', '')",
                " :('name', '')",
                " :('name', '')=",
                ":('name', '')=",
                ":name",
                "!:'name'",
                "CONCAT:(name, :('name', ''))",
                "!:('post', '.name')",
            ] as $falsyFnExpr
        ) {
            $thrown = false;
            try {
                $this->query->composeSelect(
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
                "R12 R2: Falsy/empty function expression '{$falsyFnExpr}' must throw RuntimeException."
            );
        }

        foreach (['1e307', '1.6e17', '1e18', '100', '-25'] as $badOffset) {
            $thrown = false;
            try {
                $this->query->composeSelect(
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
                "R12 R2: MySQL TZ: must reject out-of-range/overflow offset '{$badOffset}'."
            );
        }

        $negZeroTzSql = $this->query->composeSelect(
            SelectBuilder::create()
                ->from('Comment')
                ->select(Expression::create("TZ:(createdAt, '-0.001')"), 't')
                ->build()
        );
        $this->assertStringContainsString("'+00:00'", $negZeroTzSql);
        $this->assertStringNotContainsString("'-00:00'", $negZeroTzSql);
    }
}
