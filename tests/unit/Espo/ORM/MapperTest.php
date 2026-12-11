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

/** @noinspection PhpVariableIsUsedOnlyInClosureInspection */

namespace tests\unit\Espo\ORM;

use Espo\ORM\BaseEntity;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\DefaultQueryExecutor;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Metadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Join;
use Espo\ORM\Query\Part\Join\JoinType;
use Espo\ORM\Query\Part\Where\Exists;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer as QueryComposer;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Executor\SqlExecutor;
use Espo\ORM\SthCollection;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use tests\unit\testData\DB\Comment;
use tests\unit\testData\DB\Note;
use tests\unit\testData\DB\Post;
use tests\unit\testData\DB\Tag;

use PDO;
use PDOStatement;

require_once 'tests/unit/testData/DB/Entities.php';

class MapperTest extends TestCase
{
    protected $db;
    protected $pdo;
    protected $post;
    protected $note;
    protected $comment;
    protected $entityFactory;
    protected $team;
    protected $account;
    protected $contact;
    protected $postData;
    protected $tag;
    protected $query;
    protected $sqlExecutor;
    protected $metadata;

    private ?CollectionFactory $collectionFactory = null;

    protected function setUp() : void
    {
        $this->pdo = $this->getMockBuilder(PDO::class)->disableOriginalConstructor()->getMock();
        $this->pdo
            ->expects($this->any())
            ->method('quote')
            ->willReturnCallback(function() {
                $args = func_get_args();

                return "'" . $args[0] . "'";
            });

        $ormMetadata = include('tests/unit/testData/DB/ormMetadata.php');

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);

        $metadataDataProvider
            ->expects($this->any())
            ->method('get')
            ->willReturn($ormMetadata);

        $this->metadata = new Metadata($metadataDataProvider);

        $this->sqlExecutor = $this->createMock(SqlExecutor::class);
        $entityManager = $this->createMock(EntityManager::class);

        $entityManager
            ->method('getMetadata')
            ->willReturn($this->metadata);

        $this->entityFactory = $this->createMock(EntityFactory::class);

        $this->entityFactory
            ->expects($this->any())
            ->method('create')
            ->willReturnCallback(
                function () use ($entityManager) {
                    $args = func_get_args();
                    $className = "tests\\unit\\testData\\DB\\" . $args[0];
                    $defs = $this->metadata->get($args[0]) ?? [];

                    return new $className($args[0], $defs, $entityManager);
                }
            );

        $entityManager
            ->method('getEntityFactory')
            ->willReturn($this->entityFactory);

        $entityFactory = $this->entityFactory;

        $this->collectionFactory = $this->getMockBuilder(CollectionFactory::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->query = new QueryComposer($this->pdo, $this->entityFactory, $this->metadata);

        $queryExecutor = new DefaultQueryExecutor($this->sqlExecutor, new QueryComposerWrapper($this->query));

        $this->db = new BaseMapper(
            $this->pdo,
            $this->entityFactory,
            $this->collectionFactory,
            $this->metadata,
            $queryExecutor,
        );

        $this->post = $entityFactory->create('Post');
        $this->comment = $entityFactory->create('Comment');
        $this->tag = $entityFactory->create('Tag');
        $this->note = $entityFactory->create('Note');
        $this->postData = $entityFactory->create('PostData');

        $this->contact = $entityFactory->create('Contact');
        $this->account = $entityFactory->create('Account');
        $this->team = $entityFactory->create('Team');
    }

    protected function tearDown() : void
    {
        unset($this->pdo, $this->db, $this->post, $this->comment);
    }

    protected function createSthMock(array $data, bool $noIteration = false)
    {
        $sth = $this->getMockBuilder(PDOStatement::class)->disableOriginalConstructor()->getMock();

        if (!$noIteration) {
            $values = [];

            foreach ($data as $item) {
                $values[] = $item;
            }

            $sth->expects($this->exactly(count($values)))
                ->method('fetch')
                ->willReturnOnConsecutiveCalls(...$values);
        }

        $sth->expects($this->any())
            ->method('fetchAll')
            ->willReturn($data);

        return $sth;
    }

    protected function mockQuery(string $sql, $return = true, $any = false, bool $noIteration = false)
    {
        if ($any) {
            $expects = $this->any();
        } else {
            $expects = $this->once();
        }

        if ($return === true) {
            $return = $this->createSthMock([]);
        } else if (is_array($return)) {
            $return = $this->createSthMock($return, $noIteration);
        }

        $this->sqlExecutor->expects($expects)
            ->method('execute')
            ->with($sql)
            ->willReturn($return);
    }

    protected function mockSqlCollection(string $entityType, string $sql, SthCollection $collection)
    {
        $this->collectionFactory
            ->expects($this->once())
            ->method('createFromSql')
            ->with($entityType, $sql)
            ->willReturn($collection);
    }

    protected function createCollectionMock(array $itemList) : SthCollection
    {
        $collection = $this->getMockBuilder(SthCollection::class)->disableOriginalConstructor()->getMock();

        $generator = (function () use ($itemList) {
            foreach ($itemList as $item) {
                yield $item;
            }
        })();

        $collection
            ->expects($this->any())
            ->method('getIterator')
            ->willReturn(
                $generator
            );

        return $collection;
    }

    public function testSelectOne()
    {
        $query =
            "SELECT post.id AS `id`, post.name AS `name`, NULLIF(TRIM(CONCAT(COALESCE(createdBy.salutation_name, ''), " .
            "COALESCE(createdBy.first_name, ''), ' ', COALESCE(createdBy.last_name, ''))), '') AS `createdByName`, ".
             "post.created_by_id AS `createdById`, post.deleted AS `deleted` ".
            "FROM `post` AS `post` ".
            "LEFT JOIN `user` AS `createdBy` ON post.created_by_id = createdBy.id " .
            "WHERE post.id = '1' AND post.deleted = 0";

        $return = [
            [
                'id' => '1',
                'name' => 'test',
                'deleted' => false,
            ],
        ];

        $this->mockQuery($query, $return);

        $select = Select::fromRaw([
            'from' => 'Post',
            'whereClause' => [
                'id' => '1',
            ],
        ]);

        $post = $this->db->selectOne($select);

        $this->assertEquals('1', $post->id);
    }

    public function testSelect1(): void
    {
        $post1 = $this->entityFactory->create('Post');
        $post1->set([
            'id' => '2',
            'name' => 'test_2',
            'deleted' => false,
        ]);

        $post2 = $this->entityFactory->create('Post');
        $post2->set([
            'id' => '1',
            'name' => 'test_1',
            'deleted' => false,
        ]);

        $collection = $this->createCollectionMock([$post1, $post2]);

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

        $this->collectionFactory
            ->expects($this->once())
            ->method('createFromQuery')
            ->with($query)
            ->willReturn($collection);

        $list = $this->db->select($query);

        $entity = null;
        foreach ($list as $item) {
            $entity = $item;
            break;
        }

        $this->assertTrue($entity instanceof Post);
        $this->assertTrue(isset($entity->id));
        $this->assertEquals('2', $entity->id);
    }

    public function testSelectWithSpecifiedParams(): void
    {
        $contact = $this->entityFactory->create('Post');
        $contact->set([
            'id' => '1',
            'name' => 'test',
            'deleted' => false,
        ]);

        $collection = $this->createCollectionMock([$contact]);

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

        $this->collectionFactory
            ->expects($this->once())
            ->method('createFromQuery')
            ->with($query)
            ->willReturn($collection);

        $this->db->select($query);
    }

    public function testJoin(): void
    {
        $comment = $this->entityFactory->create('Comment');
        $comment->set([
            'id' => '11',
            'postId' => '1',
            'postName' => 'test',
            'name' => 'test_comment',
            'deleted' => false,
        ]);

        $collection = $this->createCollectionMock([$comment]);

        $query = Select::fromRaw([
            'from' => 'Comment',
            'fromAlias' => 'comment',
        ]);

        $this->collectionFactory
            ->expects($this->once())
            ->method('createFromQuery')
            ->with($query)
            ->willReturn($collection);

        $list = $this->db->select($query);

        $entity = null;
        foreach ($list as $item) {
            $entity = $item;
            break;
        }

        $this->assertTrue($entity instanceof Comment);
        $this->assertTrue($entity->has('postName'));
        $this->assertEquals('test', $entity->get('postName'));
    }

    public function testSelectRelatedManyMany1()
    {
        $tag = $this->entityFactory->create('Tag');
        $tag->set([
            'id' => '1',
            'name' => 'test',
            'deleted' => false,
        ]);
        $collection = $this->createCollectionMock([$tag]);

        $this->post->set('id', '1');

        $query = SelectBuilder::create()
            ->from('Tag', 'tag')
            ->select([
                ['*'],
                ['postTag.role', 'postRole']
            ])
            ->join('PostTag', 'postTag', [
                'tagId:' => 'id',
                'postId' => '1',
                'deleted' => false,
            ])
            ->build();

        $this->collectionFactory
            ->expects($this->once())
            ->method('createFromQuery')
            ->with($query)
            ->willReturn($collection);

        $list = $this->db->selectRelated($this->post, 'tags');

        $entity = null;
        foreach ($list as $item) {
            $entity = $item;
            break;
        }

        $this->assertTrue($entity instanceof Tag);
        $this->assertTrue($entity->has('name'));
        $this->assertEquals('test', $entity->get('name'));
    }

    public function testSelectRelatedManyMany2()
    {
        $select = Select::fromRaw([
            'select' => ['id', 'postRole'],
            'from' => 'Tag',
        ]);

        $tag = $this->entityFactory->create('Tag');
        $tag->set([
            'id' => '1',
            'name' => 'test',
            'deleted' => false,
        ]);
        $collection = $this->createCollectionMock([$tag]);

        $this->post->set('id', '1');

        $query = SelectBuilder::create()
            ->from('Tag', 'tag')
            ->select([
                ['id'],
                ['postTag.role', 'postRole'],
            ])
            ->join('PostTag', 'postTag', [
                'tagId:' => 'id',
                'postId' => '1',
                'deleted' => false,
            ])
            ->build();

        $this->collectionFactory
            ->expects($this->once())
            ->method('createFromQuery')
            ->with($query)
            ->willReturn($collection);

        $this->db->selectRelated($this->post, 'tags', $select);
    }

    public function testSelectRelatedManyManyWithConditions(): void
    {
        $team = $this->entityFactory->create('Team');
        $team->set([
            'id' => '1',
            'name' => 'test',
            'deleted' => false,
        ]);
        $collection = $this->createCollectionMock([$team]);

        $this->account->set('id', '1');

        $query = SelectBuilder::create()
            ->from('Team', 'team')
            ->select([
                ['*'],
                ['entityTeam.teamId', 'stub'],
            ])
            ->join('EntityTeam', 'entityTeam', [
                'teamId:' => 'id',
                'entityId' => '1',
                'entityType' => 'Account',
                'deleted' => false,
            ])
            ->build();

        $this->collectionFactory
            ->expects($this->once())
            ->method('createFromQuery')
            ->with($query)
            ->willReturn($collection);

        $select = Select::fromRaw([
            'from' => 'Team',
            'select' => [
                '*',
                ['entityTeam.teamId', 'stub'],
            ],
        ]);

        $this->db->selectRelated($this->account, 'teams', $select);
    }

    public function testSelectRelatedHasChildren()
    {
        $note = $this->entityFactory->create('Note');

        $note->set([
            'id' => '1',
            'name' => 'test',
            'deleted' => false,
        ]);

        $collection = $this->createCollectionMock([$note]);

        $query = SelectBuilder::create()
            ->from('Note', 'note')
            ->where([
                'parentId' => '1',
                'parentType' => 'Post',
            ])
            ->build();

        $this->collectionFactory
            ->expects($this->once())
            ->method('createFromQuery')
            ->with($query)
            ->willReturn($collection);

        $this->post->id = '1';
        $list = $this->db->selectRelated($this->post, 'notes');

        $entity = null;

        foreach ($list as $item) {
            $entity = $item;
            break;
        }

        $this->assertTrue($entity instanceof Note);
        $this->assertTrue($entity->has('name'));
        $this->assertEquals('test', $entity->get('name'));
    }

    public function testSelectRelatedBelongsTo1(): void
    {
        $query =
            "SELECT ".
            "post.id AS `id`, post.name AS `name`, NULLIF(TRIM(CONCAT(COALESCE(createdBy.salutation_name, ''), ".
            "COALESCE(createdBy.first_name, ''), ' ', COALESCE(createdBy.last_name, ''))), '') AS `createdByName`, ".
            "post.created_by_id AS `createdById`, post.deleted AS `deleted` ".
            "FROM `post` AS `post` ".
            "LEFT JOIN `user` AS `createdBy` ON post.created_by_id = createdBy.id " .
            "WHERE post.id = '1' AND post.deleted = 0 ".
            "LIMIT 0, 1";

        $return = [
            [
                'id' => '1',
                'name' => 'test',
                'deleted' => false,
            ],
        ];

        $this->mockQuery($query, $return);

        $this->comment->set('id', '11');
        $this->comment->set('postId', '1');
        $post = $this->db->selectRelated($this->comment, 'post');

        $this->assertTrue($post instanceof Post);
        $this->assertTrue($post->has('name'));
        $this->assertEquals('test', $post->get('name'));
    }

    public function testSelectRelatedBelongsToWithQuery(): void
    {
        $query =
            "SELECT ".
            "p.id AS `id`, p.name AS `name`, NULLIF(TRIM(CONCAT(COALESCE(createdBy.salutation_name, ''), ".
            "COALESCE(createdBy.first_name, ''), ' ', COALESCE(createdBy.last_name, ''))), '') AS `createdByName`, ".
            "p.created_by_id AS `createdById`, p.deleted AS `deleted` ".
            "FROM `post` AS `p` ".
            "LEFT JOIN `user` AS `createdBy` ON p.created_by_id = createdBy.id " .
            "WHERE p.id = '1' AND p.deleted = 0 ".
            "LIMIT 0, 1";

        $return = [
            [
                'id' => '1',
                'name' => 'test',
                'deleted' => false,
            ],
        ];

        $this->mockQuery($query, $return);

        $select = SelectBuilder::create()
            ->from('Post', 'p')
            ->build();

        $this->comment->set('id', '11');
        $this->comment->set('postId', '1');

        $this->db->selectRelated($this->comment, 'post', $select);
    }

    public function testCountRelated()
    {
        $query =
            "SELECT COUNT(tag.id) AS `value` ".
            "FROM `tag` AS `tag` ".
            "JOIN `post_tag` AS `postTag` ON postTag.tag_id = tag.id AND postTag.post_id = '1' AND postTag.deleted = 0 ".
            "WHERE tag.deleted = 0";

        $return = [
            [
                'value' => 1,
            ],
        ];

        $this->mockQuery($query, $return);

        $this->post->id = '1';

        $count = $this->db->countRelated($this->post, 'tags');

        $this->assertEquals(1, $count);
    }

    public function testCount1(): void
    {
        $sql = "SELECT COUNT(post.id) AS `value` FROM `post` AS `post` WHERE post.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Post')
            ->build();

        $this->mockQuery($sql, ['value' => 1]);

        $this->db->count($select);
    }

    public function testCountWithDistinct(): void
    {
        $sql = "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT DISTINCT post.id AS `id` FROM `post` AS `post` WHERE post.deleted = 0" .
            ") AS `asq`";

        $select = SelectBuilder::create()
            ->from('Post')
            ->distinct()
            ->order('id')
            ->build();

        $this->mockQuery($sql, ['value' => 1]);

        $this->db->count($select);
    }

    public function testInsert()
    {
        $query = "INSERT INTO `post` (`id`, `name`) VALUES ('1', 'test')";

        $this->mockQuery($query);

        $this->post->reset();
        $this->post->id = '1';
        $this->post->set('name', 'test');
        $this->post->set('privateField', 'dontStoreThis');

        $this->db->insert($this->post);
    }

    public function testInsertUpdate()
    {
        $query =
            "INSERT INTO `post` (`id`, `name`, `deleted`) VALUES ('1', 'test', 0) " .
            "ON DUPLICATE KEY UPDATE `name` = 'test', `deleted` = 0";

        $this->mockQuery($query);

        $this->post->reset();
        $this->post->id = '1';
        $this->post->set('name', 'test');
        $this->post->set('deleted', false);

        $this->db->insertOnDuplicateUpdate($this->post, ['name', 'deleted']);
    }

    public function testMassInsert()
    {
        $query = "INSERT INTO `post` (`id`, `name`) VALUES ('1', 'test1'), ('2', 'test2')";

        $this->mockQuery($query);

        $post1 = $this->entityFactory->create('Post');
        $post2 = $this->entityFactory->create('Post');

        $post1->id = '1';
        $post1->set('name', 'test1');

        $post2->id = '2';
        $post2->set('name', 'test2');

        $collection = new EntityCollection([
            $post1,
            $post2,
        ]);

        $this->db->massInsert($collection);
    }

    public function testUpdate1()
    {
        $query = "UPDATE `post` SET post.name = 'test' WHERE post.id = '1' AND post.deleted = 0";
        $this->mockQuery($query);

        $this->post->reset();
        $this->post->id = '1';
        $this->post->set('name', 'test');

        $this->db->update($this->post);
    }

    public function testUpdate2()
    {
        $query = "UPDATE `post` SET post.name = 'test', post.deleted = 0 WHERE post.id = '1' AND post.deleted = 0";
        $this->mockQuery($query);

        $this->post->reset();
        $this->post->id = '1';
        $this->post->set('name', 'test');
        $this->post->set('deleted', false);

        $this->db->update($this->post);
    }

    public function testUpdateArray1()
    {
        $query = "UPDATE `job` SET job.array = '[\"2\",\"1\"]' WHERE job.id = '1' AND job.deleted = 0";

        $this->mockQuery($query);

        $job = $this->entityFactory->create('Job');
        $job->id = '1';
        $job->setFetched('array', ['1', '2']);
        $job->set('array', ['2', '1']);

        $this->db->update($job);
    }

    public function testUpdateArray2()
    {
        $query = "UPDATE `job` SET job.array = NULL WHERE job.id = '1' AND job.deleted = 0";

        $this->mockQuery($query);

        $job = $this->entityFactory->create('Job');
        $job->id = '1';
        $job->setFetched('array', ['1', '2']);
        $job->set('array', null);

        $this->db->update($job);
    }

    public function testRemoveManyToOne()
    {
        $query =
            "UPDATE `comment` SET comment.post_id = NULL " .
            "WHERE comment.id = 'commentId' AND comment.post_id = 'postId' AND comment.deleted = 0";

        $this->mockQuery($query, true);

        $this->post->id = 'postId';
        $this->comment->id = 'commentId';

        $this->db->unrelate($this->comment, 'post', $this->post);
    }

    public function testRemoveAllManyToOne()
    {
        $query =
            "UPDATE `comment` SET comment.post_id = NULL " .
            "WHERE comment.id = 'commentId' AND comment.deleted = 0";

        $this->mockQuery($query, true);

        $this->comment->id = 'commentId';

        $this->db->unrelateAll($this->comment, 'post');
    }

    public function testRemoveChildrenToParent()
    {
        $query =
            "UPDATE `note` SET note.parent_id = NULL, note.parent_type = NULL " .
            "WHERE note.id = 'noteId' AND note.parent_id = 'postId' AND note.parent_type = 'Post' AND note.deleted = 0";

        $this->mockQuery($query);

        $this->note->id = 'noteId';
        $this->post->id = 'postId';

        $this->db->unrelate($this->note, 'parent', $this->post);
    }

    public function testRemoveAllChildrenToParent()
    {
        $query =
            "UPDATE `note` SET note.parent_id = NULL, note.parent_type = NULL " .
            "WHERE note.id = 'noteId' AND note.deleted = 0";

        $this->mockQuery($query);

        $this->note->id = 'noteId';
        $this->db->unrelateAll($this->note, 'parent');
    }

    public function testRemoveOneToMany()
    {
        $query =
            "UPDATE `comment` SET comment.post_id = NULL " .
            "WHERE comment.id = 'commentId' AND comment.post_id = 'postId' AND comment.deleted = 0";

        $this->mockQuery($query);

        $this->post->id = 'postId';

        $this->db->unrelateById($this->post, 'comments', 'commentId');
    }

    public function testRemoveAllOneToMany()
    {
        $query =
            "UPDATE `comment` SET comment.post_id = NULL " .
            "WHERE comment.post_id = 'postId' AND comment.deleted = 0";

        $this->mockQuery($query, true);

        $this->post->id = 'postId';

        $this->db->unrelateAll($this->post, 'comments');
    }

    public function testRemoveOneToOne1()
    {
        $this->post->id = 'postId';
        $this->postData->id = 'dataId';

        $query =
            "UPDATE `post_data` SET post_data.post_id = NULL " .
            "WHERE post_data.post_id = 'postId' AND post_data.deleted = 0";

        $this->mockQuery($query, true);

        $this->db->unrelateById($this->post, 'postData', 'dataId');
    }

    public function testRemovedParentToChildren()
    {
        $query =
            "UPDATE `note` SET note.parent_id = NULL, note.parent_type = NULL " .
            "WHERE note.id = 'noteId' AND note.parent_id = 'postId' AND note.parent_type = 'Post' AND note.deleted = 0";

        $this->mockQuery($query, true);

        $this->post->id = 'postId';

        $this->db->unrelateById($this->post, 'notes', 'noteId');
    }

    public function testRemoveAllParentToChildren()
    {
        $query =
            "UPDATE `note` SET note.parent_id = NULL, note.parent_type = NULL " .
            "WHERE note.parent_id = 'postId' AND note.parent_type = 'Post' AND note.deleted = 0";

        $this->mockQuery($query, true);

        $this->post->id = 'postId';

        $this->db->unrelateAll($this->post, 'notes');
    }

    public function testRemoveManyMany()
    {
        $query = "UPDATE `post_tag` SET post_tag.deleted = 1 WHERE post_tag.post_id = '1' AND post_tag.tag_id = '100'";
        $this->mockQuery($query);

        $this->post->id = '1';

        $this->db->unrelateById($this->post, 'tags', '100');
    }

    public function testRemoveAllManyMany()
    {
        $query = "UPDATE `post_tag` SET post_tag.deleted = 1 WHERE post_tag.post_id = '1'";

        $this->mockQuery($query);

        $this->post->id = '1';

        $this->db->unrelateAll($this->post, 'tags');
    }

    public function testRemoveRelationManyManyWithCondition()
    {
        $query =
            "UPDATE `entity_team` SET entity_team.deleted = 1 ".
            "WHERE entity_team.entity_id = '1' AND entity_team.team_id = '100' AND entity_team.entity_type = 'Account'";

        $this->mockQuery($query);

        $this->account->id = '1';

        $this->db->unrelateById($this->account, 'teams', '100');
    }

    public function testRemoveAllManyManyWithCondition()
    {
        $query =
            "UPDATE `entity_team` SET entity_team.deleted = 1 ".
            "WHERE entity_team.entity_id = '1' AND entity_team.entity_type = 'Account'";

        $this->mockQuery($query, true);

        $this->account->id = '1';
        $this->db->unrelateAll($this->account, 'teams');
    }

    public function testUnrelateManyToMany()
    {
        $query = "UPDATE `post_tag` SET post_tag.deleted = 1 WHERE post_tag.post_id = 'postId' AND post_tag.tag_id = 'tagId'";

        $this->mockQuery($query, true);

        $this->post->id = 'postId';
        $this->tag->id = 'tagId';

        $this->db->unrelate($this->post, 'tags', $this->tag);
    }

    public function testRelateOneToMany()
    {
        $this->post->id = 'p';
        $this->comment->id = 'c';

        $query1 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "WHERE comment.id = 'c' AND comment.deleted = 0";

        $query2 =
            "UPDATE `comment` SET comment.post_id = 'p' WHERE comment.id = 'c' AND comment.deleted = 0";

        $invokedCount = $this->exactly(2);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $query1, $query2) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals($query1, $sql);

                    return $this->createSthMock([['value' => 1]]);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals($query2, $sql);

                    return $this->createSthMock([]);
                }

                throw new RuntimeException();
            });

        $this->db->relate($this->post, 'comments', $this->comment);
    }

    public function testRelateParentToChildren()
    {
        $this->post->id = 'p';
        $this->note->id = 'n';

        $query1 =
            "SELECT COUNT(note.id) AS `value` FROM `note` AS `note` " .
            "WHERE note.id = 'n' AND note.deleted = 0";

        $query2 =
            "UPDATE `note` SET note.parent_id = 'p', note.parent_type = 'Post' WHERE note.id = 'n' AND note.deleted = 0";

        $invokedCount = $this->exactly(2);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $query1, $query2) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals($query1, $sql);

                    return $this->createSthMock([['value' => 1]]);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals($query2, $sql);

                    return $this->createSthMock([]);
                }

                throw new RuntimeException();
            });

        $this->db->relate($this->post, 'notes', $this->note);
    }

    public function testRelateManyToOne()
    {
        $this->comment->id = 'c';
        $this->post->id = 'p';

        $query1 =
            "UPDATE `comment` SET comment.post_id = 'p' WHERE comment.id = 'c' AND comment.deleted = 0";


        $invokedCount = $this->exactly(1);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $query1) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals($query1, $sql);

                    return $this->createSthMock([]);
                }

                throw new RuntimeException();
            });

        $this->db->relate($this->comment, 'post', $this->post);
    }

    public function testRelateChildrenToParent()
    {
        $this->note->id = 'n';
        $this->post->id = 'p';

        $query1 =
            "UPDATE `note` SET note.parent_id = 'p', note.parent_type = 'Post' WHERE note.id = 'n' AND note.deleted = 0";

        $invokedCount = $this->exactly(1);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $query1) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals($query1, $sql);

                    return $this->createSthMock([]);
                }

                throw new RuntimeException();
            });

        $this->db->relate($this->note, 'parent', $this->post);
    }

    public function testRelateOneToOne1()
    {
        $this->post->id = 'p';
        $this->postData->id = 'd';

        $query1 =
            "UPDATE `post_data` SET post_data.post_id = NULL WHERE post_data.id <> 'd' AND post_data.post_id = 'p' AND post_data.deleted = 0";

        $query2 =
            "UPDATE `post_data` SET post_data.post_id = 'p' WHERE post_data.id = 'd' AND post_data.deleted = 0";

        $invokedCount = $this->exactly(2);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $query1, $query2) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals($query1, $sql);

                    return $this->createSthMock([]);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals($query2, $sql);

                    return $this->createSthMock([]);
                }

                throw new RuntimeException();
            });

        $this->db->relate($this->postData, 'post', $this->post);
    }

    public function testRelateOneToOne2()
    {
        $this->post->id = 'p';
        $this->postData->id = 'd';

        $query1 =
            "SELECT COUNT(postData.id) AS `value` FROM `post_data` AS `postData` " .
            "WHERE postData.id = 'd' AND postData.deleted = 0";

        $query2 =
            "UPDATE `post_data` SET post_data.post_id = NULL WHERE post_data.post_id = 'p' AND post_data.deleted = 0";

        $query3 =
            "UPDATE `post_data` SET post_data.post_id = 'p' WHERE post_data.id = 'd' AND post_data.deleted = 0";

        $invokedCount = $this->exactly(3);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $query1, $query2, $query3) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals($query1, $sql);

                    return $this->createSthMock([['value' => 1]]);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals($query2, $sql);

                    return $this->createSthMock([]);
                }

                if ($invokedCount->numberOfInvocations() === 3) {
                    $this->assertEquals($query3, $sql);

                    return $this->createSthMock([]);
                }

                throw new RuntimeException();
            });

        $this->db->relate($this->post, 'postData', $this->postData);
    }

    public function testRelateManyToMany1Insert()
    {
        $this->post->id = 'postId';
        $this->tag->id = 'tagId';

        $query1 =
            "SELECT COUNT(tag.id) AS `value` FROM `tag` AS `tag` " .
            "WHERE tag.id = 'tagId' AND tag.deleted = 0";

        $query2 =
            "SELECT post_tag.id AS `id` FROM `post_tag` " .
            "WHERE post_tag.post_id = 'postId' AND post_tag.tag_id = 'tagId'";

        $query3 =
            "INSERT INTO `post_tag` (`post_id`, `tag_id`, `role`) VALUES ('postId', 'tagId', 'Test') " .
            "ON DUPLICATE KEY UPDATE `deleted` = 0, `role` = 'Test'";

        $ps = $this->createMock(PDOStatement::class);
        $ps->expects($this->exactly(1))
            ->method('rowCount')
            ->willReturn(0);


        $invokedCount = $this->exactly(3);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $query1, $query2, $query3, $ps) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals($query1, $sql);

                    return $this->createSthMock([['value' => 1]]);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals($query2, $sql);

                    return $ps;
                }

                if ($invokedCount->numberOfInvocations() === 3) {
                    $this->assertEquals($query3, $sql);

                    return $this->createSthMock([]);
                }

                throw new RuntimeException();
            });

        $this->db->relate($this->post, 'tags', $this->tag, ['role' => 'Test']);
    }

    public function testRelateManyToMany1Update()
    {
        $this->post->id = 'postId';
        $this->tag->id = 'tagId';

        $query1 =
            "SELECT COUNT(tag.id) AS `value` FROM `tag` AS `tag` " .
            "WHERE tag.id = 'tagId' AND tag.deleted = 0";

        $query2 =
            "SELECT post_tag.id AS `id` FROM `post_tag` " .
            "WHERE post_tag.post_id = 'postId' AND post_tag.tag_id = 'tagId'";

        $query3 =
            "UPDATE `post_tag` SET post_tag.deleted = 0, post_tag.role = 'Test' " .
            "WHERE post_tag.post_id = 'postId' AND post_tag.tag_id = 'tagId'";

        $ps = $this->createMock(PDOStatement::class);
        $ps->expects($this->exactly(1))
            ->method('rowCount')
            ->willReturn(1);

        $invokedCount = $this->exactly(3);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $query1, $query2, $query3, $ps) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals($query1, $sql);

                    return $this->createSthMock([['value' => 1]]);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals($query2, $sql);

                    return $ps;
                }

                if ($invokedCount->numberOfInvocations() === 3) {
                    $this->assertEquals($query3, $sql);

                    return $this->createSthMock([]);
                }

                throw new RuntimeException();
            });

        $this->db->relate($this->post, 'tags', $this->tag, ['role' => 'Test']);
    }

    public function testRelateManyToMany2Insert()
    {
        $this->account->id = 'accountId';
        $this->team->id = 'teamId';

        $query1 =
            "SELECT COUNT(team.id) AS `value` FROM `team` AS `team` " .
            "WHERE team.id = 'teamId' AND team.deleted = 0";

        $query2 =
            "SELECT entity_team.id AS `id` FROM `entity_team` " .
            "WHERE entity_team.entity_id = 'accountId' AND entity_team.team_id = 'teamId' AND entity_team.entity_type = 'Account'";

        $query3 =
            "INSERT INTO `entity_team` (`entity_id`, `team_id`, `entity_type`) VALUES ('accountId', 'teamId', 'Account') " .
            "ON DUPLICATE KEY UPDATE `deleted` = 0";

        $ps = $this->createMock(PDOStatement::class);
        $ps->expects($this->exactly(1))
            ->method('rowCount')
            ->willReturn(0);

        $invokedCount = $this->exactly(3);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $query1, $query2, $query3, $ps) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals($query1, $sql);

                    return $this->createSthMock([['value' => 1]]);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals($query2, $sql);

                    return $ps;
                }

                if ($invokedCount->numberOfInvocations() === 3) {
                    $this->assertEquals($query3, $sql);

                    return $this->createSthMock([]);
                }

                throw new RuntimeException();
            });

        $this->db->relate($this->account, 'teams', $this->team);
    }

    public function testRelateManyToMany2Update()
    {
        $this->account->id = 'accountId';
        $this->team->id = 'teamId';

        $query1 =
            "SELECT COUNT(team.id) AS `value` FROM `team` AS `team` " .
            "WHERE team.id = 'teamId' AND team.deleted = 0";

        $query2 =
            "SELECT entity_team.id AS `id` FROM `entity_team` " .
            "WHERE entity_team.entity_id = 'accountId' AND entity_team.team_id = 'teamId' AND entity_team.entity_type = 'Account'";

        $query3 =
            "UPDATE `entity_team` SET entity_team.deleted = 0 " .
            "WHERE entity_team.entity_id = 'accountId' AND entity_team.team_id = 'teamId' AND entity_team.entity_type = 'Account'";

        $ps = $this->createMock(PDOStatement::class);
        $ps->expects($this->exactly(1))
            ->method('rowCount')
            ->willReturn(1);

        $invokedCount = $this->exactly(3);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $query1, $query2, $query3, $ps) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    $this->assertEquals($query1, $sql);

                    return $this->createSthMock([['value' => 1]]);
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    $this->assertEquals($query2, $sql);

                    return $ps;
                }

                if ($invokedCount->numberOfInvocations() === 3) {
                    $this->assertEquals($query3, $sql);

                    return $this->createSthMock([]);
                }

                throw new RuntimeException();
            });

        $this->db->relate($this->account, 'teams', $this->team);
    }

    public function testGetRelationColumn()
    {
        $this->post->id = 'postId';
        $this->tag->id = 'tagId';

        $query =
            "SELECT post_tag.role AS `value` FROM `post_tag` " .
            "WHERE post_tag.post_id = 'postId' AND post_tag.tag_id = 'tagId' AND post_tag.deleted = 0";

        $this->mockQuery($query, [['value' => 'test']]);

        $result = $this->db->getRelationColumn($this->post, 'tags', 'tagId', 'role');

        $this->assertEquals('test', $result);
    }

    public function testUpdateRelationColumns()
    {
        $this->post->id = 'postId';
        $this->tag->id = 'tagId';

        $query =
            "UPDATE `post_tag` SET post_tag.role = 'test' " .
            "WHERE post_tag.post_id = 'postId' AND post_tag.tag_id = 'tagId' AND post_tag.deleted = 0";

        $this->mockQuery($query);

        $this->db->updateRelationColumns($this->post, 'tags', 'tagId', [
            'role' => 'test'
        ]);
    }

    public function testMax()
    {
        $query = "SELECT MAX(post.id) AS `value` FROM `post` AS `post` WHERE post.deleted = 0";

        $return = [
            [
                'value' => 10,
            ]
        ];

        $this->mockQuery($query, $return);

        $value = $this->db->max(Select::fromRaw(['from' => 'Post']), 'id');

        $this->assertEquals(10, $value);
    }

    public function testMassRelate()
    {
        $query =
            "INSERT INTO `post_tag` (`post_id`, `tag_id`) ".
            "SELECT '1' AS `v0`, tag.id AS `id` FROM `tag` WHERE tag.name = 'test' AND tag.deleted = 0 ".
            "ON DUPLICATE KEY UPDATE `deleted` = 0";

        $this->mockQuery($query);

        $this->post->id = '1';

        $select = Select::fromRaw([
            'from' => 'Tag',
            'whereClause' => [
                'name' => 'test',
            ],
        ]);

        $this->db->massRelate($this->post, 'tags', $select);
    }

    public function testDeleteFromDb1()
    {
        $query = "DELETE FROM `comment` WHERE comment.id = '1'";
        $this->mockQuery($query);

        $this->db->deleteFromDb('Comment', '1');
    }

    public function testDeleteFromDb2()
    {
        $query = "DELETE FROM `comment` WHERE comment.id = '1' AND comment.deleted = 1";
        $this->mockQuery($query);

        $this->db->deleteFromDb('Comment', '1', true);
    }

    public function testRestoreDeleted()
    {
        $query = "UPDATE `comment` SET comment.deleted = 0 WHERE comment.id = '1'";
        $this->mockQuery($query);

        $this->db->restoreDeleted('Comment', '1');
    }

    public function testCountStripsUnusedBelongsToLeftJoin(): void
    {
        $sql = "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` WHERE comment.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->select(['id', 'post.name'])
            ->leftJoin('post')
            ->order('post.name', 'ASC')
            ->build();

        $this->mockQuery($sql, [['value' => 5]]);

        $this->assertEquals(5, $this->db->count($select));
    }

    public function testCountStripsUnusedBelongsToLeftJoinWithCustomAlias(): void
    {
        $sql = "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` WHERE comment.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->select(['id', 'p.name'])
            ->leftJoin('post', 'p')
            ->order('p.name', 'DESC')
            ->build();

        $this->mockQuery($sql, [['value' => 3]]);

        $this->assertEquals(3, $this->db->count($select));
    }

    public function testCountKeepsReferencedBelongsToLeftJoinInWhere(): void
    {
        $sql =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE p.name = 'hello' AND comment.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(['p.name' => 'hello'])
            ->build();

        $this->mockQuery($sql, [['value' => 2]]);

        $this->assertEquals(2, $this->db->count($select));
    }

    public function testCountKeepsReferencedBelongsToLeftJoinIsNull(): void
    {
        $sql =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE p.id IS NULL AND comment.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(['p.id' => null])
            ->build();

        $this->mockQuery($sql, [['value' => 1]]);

        $this->assertEquals(1, $this->db->count($select));
    }

    public function testCountKeepsReferencedBelongsToLeftJoinViaForeignAttribute(): void
    {
        $sql =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE post.name = 'hello' AND comment.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post')
            ->where(['postName' => 'hello'])
            ->build();

        $this->mockQuery($sql, [['value' => 4]]);

        $this->assertEquals(4, $this->db->count($select));
    }

    public function testCountKeepsReferencedBelongsToLeftJoinChainedByKeptJoin(): void
    {
        $sql =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "JOIN `tag` AS `t` ON t.name = p.name " .
            "WHERE comment.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->join('Tag', 't', ['t.name:' => 'p.name'])
            ->build();

        $this->mockQuery($sql, [['value' => 2]]);

        $this->assertEquals(2, $this->db->count($select));
    }

    public function testCountKeepsReferencedBelongsToLeftJoinInExistsSubquery(): void
    {
        $sql =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE EXISTS (SELECT tag.id AS `id` FROM `tag` AS `tag` WHERE tag.name = p.name AND tag.deleted = 0) " .
            "AND comment.deleted = 0";

        $subQuery = SelectBuilder::create()
            ->from('Tag', 'tag')
            ->select('id')
            ->where(['tag.name:' => 'p.name'])
            ->build();

        $select = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(Exists::create($subQuery))
            ->build();

        $this->mockQuery($sql, [['value' => 1]]);

        $this->assertEquals(1, $this->db->count($select));
    }

    public function testCountNeverStripsUnusedInnerJoin(): void
    {
        $sql =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->join('post')
            ->build();

        $this->mockQuery($sql, [['value' => 6]]);

        $this->assertEquals(6, $this->db->count($select));
    }

    public function testCountKeepsUnusedNonBelongsToLeftJoinsWithoutDistinct(): void
    {
        $sql =
            "SELECT COUNT(post.id) AS `value` FROM `post` AS `post` " .
            "LEFT JOIN `comment` AS `comments` ON post.id = comments.post_id AND comments.deleted = 0 " .
            "LEFT JOIN `post_tag` AS `tagsMiddle` ON post.id = tagsMiddle.post_id AND tagsMiddle.deleted = 0 " .
            "LEFT JOIN `tag` AS `tags` ON tags.id = tagsMiddle.tag_id AND tags.deleted = 0 " .
            "LEFT JOIN `post_data` AS `postData` ON post.id = postData.post_id AND postData.deleted = 0 " .
            "WHERE post.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Post')
            ->leftJoin('comments')
            ->leftJoin('tags')
            ->leftJoin('postData')
            ->build();

        $this->mockQuery($sql, [['value' => 7]]);

        $this->assertEquals(7, $this->db->count($select));
    }

    public function testCountStripsUnusedBelongsToWhileKeepingHasManyWithoutDistinct(): void
    {
        $sql =
            "SELECT COUNT(post.id) AS `value` FROM `post` AS `post` " .
            "LEFT JOIN `comment` AS `comments` ON post.id = comments.post_id AND comments.deleted = 0 " .
            "WHERE post.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Post')
            ->leftJoin('createdBy')
            ->leftJoin('comments')
            ->order('createdBy.firstName', 'ASC')
            ->build();

        $this->mockQuery($sql, [['value' => 7]]);

        $this->assertEquals(7, $this->db->count($select));
    }

    public function testCountStripsUnusedLeftJoinsWithDistinct(): void
    {
        $sql =
            "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT DISTINCT post.id AS `id` FROM `post` AS `post` WHERE post.deleted = 0" .
            ") AS `asq`";

        $select = SelectBuilder::create()
            ->from('Post')
            ->distinct()
            ->leftJoin('comments')
            ->leftJoin('tags')
            ->leftJoin('postData')
            ->leftJoin('Tag', 't', ['t.name:' => 'name'])
            ->build();

        $this->mockQuery($sql, [['value' => 8]]);

        $this->assertEquals(8, $this->db->count($select));
    }

    public function testCountKeepsManyManyLeftJoinWithDistinctWhenMiddleAliasReferenced(): void
    {
        $sql =
            "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT DISTINCT post.id AS `id` FROM `post` AS `post` " .
            "LEFT JOIN `post_tag` AS `tagsMiddle` ON post.id = tagsMiddle.post_id AND tagsMiddle.deleted = 0 " .
            "LEFT JOIN `tag` AS `tags` ON tags.id = tagsMiddle.tag_id AND tags.deleted = 0 " .
            "WHERE tagsMiddle.role = 'admin' AND post.deleted = 0" .
            ") AS `asq`";

        $select = SelectBuilder::create()
            ->from('Post')
            ->distinct()
            ->leftJoin('tags')
            ->where(['tagsMiddle.role' => 'admin'])
            ->build();

        $this->mockQuery($sql, [['value' => 2]]);

        $this->assertEquals(2, $this->db->count($select));
    }

    public function testCountKeepsUnusedHasManyLeftJoinWithDistinctAndGroupBy(): void
    {
        $sql =
            "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT post.id AS `id` FROM `post` AS `post` " .
            "LEFT JOIN `comment` AS `comments` ON post.id = comments.post_id AND comments.deleted = 0 " .
            "WHERE post.deleted = 0 GROUP BY post.name" .
            ") AS `asq`";

        $select = SelectBuilder::create()
            ->from('Post')
            ->distinct()
            ->group('name')
            ->leftJoin('comments')
            ->build();

        $this->mockQuery($sql, [['value' => 2]]);

        $this->assertEquals(2, $this->db->count($select));
    }

    public function testCountKeepsUnusedOnlyMiddleLeftJoinEvenWithDistinct(): void
    {
        $sql =
            "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT DISTINCT post.id AS `id` FROM `post` AS `post` " .
            "LEFT JOIN `post_tag` AS `t` ON post.id = t.post_id AND t.deleted = 0 " .
            "WHERE post.deleted = 0" .
            ") AS `asq`";

        $select = SelectBuilder::create()
            ->from('Post')
            ->distinct()
            ->leftJoin(
                Join::createWithRelationTarget('tags', 't')->withOnlyMiddle()
            )
            ->build();

        $this->mockQuery($sql, [['value' => 2]]);

        $this->assertEquals(2, $this->db->count($select));
    }

    public function testCountKeepsUnusedSubqueryAndLateralLeftJoinsEvenWithDistinct(): void
    {
        $subQuery = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select('postId')
            ->build();

        $sql =
            "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT DISTINCT post.id AS `id` FROM `post` AS `post` " .
            "LEFT JOIN (SELECT c.post_id AS `postId` FROM `comment` AS `c` WHERE c.deleted = 0) AS `sub` " .
            "ON sub.post_id = post.id " .
            "LEFT JOIN LATERAL (SELECT c.post_id AS `postId` FROM `comment` AS `c` WHERE c.deleted = 0) AS `lat` " .
            "WHERE post.deleted = 0" .
            ") AS `asq`";

        $select = SelectBuilder::create()
            ->from('Post')
            ->distinct()
            ->leftJoin(
                Join::createWithSubQuery($subQuery, 'sub')
                    ->withConditions(Cond::equal(Cond::column('sub.postId'), Cond::column('post.id')))
            )
            ->leftJoin(
                Join::createWithSubQuery($subQuery, 'lat')->withLateral()
            )
            ->build();

        $this->mockQuery($sql, [['value' => 2]]);

        $this->assertEquals(2, $this->db->count($select));
    }

    public function testCountBailsOutOnCustomWhereCustomJoinFromQueryWithRecursive(): void
    {
        // customWhere
        $sql1 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0 AND post.name = 'x'";

        $select1 = Select::fromRaw([
            'from' => 'Comment',
            'joins' => [['post', null, null, ['type' => JoinType::left]]],
            'customWhere' => "AND post.name = 'x'",
        ]);

        // customJoin
        $sql2 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "LEFT JOIN `tag` AS `t` ON t.name = post.name " .
            "WHERE comment.deleted = 0";

        $select2 = Select::fromRaw([
            'from' => 'Comment',
            'joins' => [['post', null, null, ['type' => JoinType::left]]],
            'customJoin' => 'LEFT JOIN `tag` AS `t` ON t.name = post.name',
        ]);

        // fromQuery
        $fromQuery = SelectBuilder::create()
            ->from('Comment', 'c')
            ->select(['id', 'postId', 'deleted'])
            ->build();

        $sql3 =
            "SELECT COUNT(comment.id) AS `value` " .
            "FROM (SELECT c.id AS `id`, c.post_id AS `postId`, c.deleted AS `deleted` " .
            "FROM `comment` AS `c` WHERE c.deleted = 0) AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $select3 = Select::fromRaw([
            'from' => 'Comment',
            'fromAlias' => 'comment',
            'fromQuery' => $fromQuery,
            'joins' => [['post', null, null, ['type' => JoinType::left]]],
        ]);

        // withRecursive
        $union = UnionBuilder::create()
            ->query(SelectBuilder::create()->from('Comment', 'c1')->select('id')->build())
            ->query(SelectBuilder::create()->from('Comment', 'c2')->select('id')->build())
            ->build();

        $sql4 =
            "WITH RECURSIVE `cte` AS (" .
            "(SELECT c1.id AS `id` FROM `comment` AS `c1` WHERE c1.deleted = 0) " .
            "UNION " .
            "(SELECT c2.id AS `id` FROM `comment` AS `c2` WHERE c2.deleted = 0)" .
            ") " .
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $select4 = SelectBuilder::create()
            ->from('Comment')
            ->withRecursive($union, 'cte')
            ->leftJoin('post')
            ->build();

        $invokedCount = $this->exactly(4);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $sql1, $sql2, $sql3, $sql4) {
                $expected = match ($invokedCount->numberOfInvocations()) {
                    1 => $sql1,
                    2 => $sql2,
                    3 => $sql3,
                    4 => $sql4,
                    default => throw new RuntimeException(),
                };

                $this->assertEquals($expected, $sql);

                return $this->createSthMock([['value' => 1]]);
            });

        $this->assertEquals(1, $this->db->count($select1));
        $this->assertEquals(1, $this->db->count($select2));
        $this->assertEquals(1, $this->db->count($select3));
        $this->assertEquals(1, $this->db->count($select4));
    }

    public function testCountStripsLegacyLeftJoinsWhenUnusedAndEligible(): void
    {
        $sql = "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` WHERE comment.deleted = 0";

        $select = Select::fromRaw([
            'from' => 'Comment',
            'leftJoins' => ['post'],
            'joinConditions' => [
                'post' => ['name' => 'ignored'],
            ],
            'orderBy' => 'post.name',
        ]);

        $this->mockQuery($sql, [['value' => 9]]);

        $this->assertEquals(9, $this->db->count($select));
    }

    public function testCountKeepsLegacyLeftJoinsWhenReferenced(): void
    {
        $sql =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE p.name = 'used' AND comment.deleted = 0";

        $select = Select::fromRaw([
            'from' => 'Comment',
            'leftJoins' => [['post', 'p']],
            'whereClause' => ['p.name' => 'used'],
        ]);

        $this->mockQuery($sql, [['value' => 2]]);

        $this->assertEquals(2, $this->db->count($select));
    }

    public function testCountKeepsLeftJoinReferencedInGroupByOrHaving(): void
    {
        $sql1 =
            "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT comment.id AS `id` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE comment.deleted = 0 GROUP BY p.id" .
            ") AS `asq`";

        $select1 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->group('p.id')
            ->build();

        $sql2 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE comment.deleted = 0 HAVING COUNT(p.id) > 0";

        $select2 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->having(['COUNT:(p.id)>' => 0])
            ->build();

        $invokedCount = $this->exactly(2);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $sql1, $sql2) {
                $expected = $invokedCount->numberOfInvocations() === 1 ? $sql1 : $sql2;
                $this->assertEquals($expected, $sql);

                return $this->createSthMock([['value' => 1]]);
            });

        $this->assertEquals(1, $this->db->count($select1));
        $this->assertEquals(1, $this->db->count($select2));
    }

    public function testCountBailsOutOnUnrecognizedObjectInWhereClause(): void
    {
        $unknownObj = new class {
            public function __toString(): string
            {
                return 'val';
            }
        };

        $sql =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.name = 'val' AND comment.deleted = 0";

        $select = Select::fromRaw([
            'from' => 'Comment',
            'joins' => [['post', null, null, ['type' => JoinType::left]]],
            'whereClause' => ['name' => $unknownObj],
        ]);

        $this->mockQuery($sql, [['value' => 1]]);

        $this->assertEquals(1, $this->db->count($select));
    }

    public function testCountKeepsChainedLeftJoinReferencedViaTableLeftJoinWithoutDistinct(): void
    {
        $sql =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "LEFT JOIN `tag` AS `t` ON t.name = p.name " .
            "WHERE comment.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->leftJoin('Tag', 't', ['t.name:' => 'p.name'])
            ->build();

        $this->mockQuery($sql, [['value' => 3]]);

        $this->assertEquals(3, $this->db->count($select));
    }

    public function testCountKeepsChainedLeftJoinWhenSecondReferencedWithDistinct(): void
    {
        $sql =
            "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT DISTINCT comment.id AS `id` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "LEFT JOIN `tag` AS `t` ON t.name = p.name " .
            "WHERE t.id IS NOT NULL AND comment.deleted = 0" .
            ") AS `asq`";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->distinct()
            ->leftJoin('post', 'p')
            ->leftJoin('Tag', 't', ['t.name:' => 'p.name'])
            ->where(['t.id!=' => null])
            ->build();

        $this->mockQuery($sql, [['value' => 2]]);

        $this->assertEquals(2, $this->db->count($select));
    }

    public function testCountKeepsLeftJoinReferencedInComplexExpressionAndLogicalGroups(): void
    {
        $sql =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE (LOWER(p.name) = 'hello' OR comment.name = 'x') AND comment.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where([
                'OR' => [
                    'LOWER:(p.name)' => 'hello',
                    'name' => 'x',
                ],
            ])
            ->build();

        $this->mockQuery($sql, [['value' => 2]]);

        $this->assertEquals(2, $this->db->count($select));
    }

    public function testCountKeepsLeftJoinReferencedByLateralSubqueryWithDistinct(): void
    {
        $latQuery = SelectBuilder::create()
            ->from('Tag', 'tag')
            ->select('id')
            ->where(['tag.name:' => 'p.name'])
            ->build();

        $sql =
            "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT DISTINCT comment.id AS `id` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "LEFT JOIN LATERAL (SELECT tag.id AS `id` FROM `tag` AS `tag` WHERE tag.name = p.name AND tag.deleted = 0) AS `lat` " .
            "WHERE comment.deleted = 0" .
            ") AS `asq`";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->distinct()
            ->leftJoin('post', 'p')
            ->leftJoin(Join::createWithSubQuery($latQuery, 'lat')->withLateral())
            ->build();

        $this->mockQuery($sql, [['value' => 1]]);

        $this->assertEquals(1, $this->db->count($select));
    }

    public function testCountBailsOutOnCustomHavingAndDoesNotAffectMax(): void
    {
        $sql1 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0 HAVING COUNT(post.id) > 0";

        $select1 = Select::fromRaw([
            'from' => 'Comment',
            'joins' => [['post', null, null, ['type' => JoinType::left]]],
            'customHaving' => 'COUNT(post.id) > 0',
        ]);

        $sql2 =
            "SELECT MAX(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $select2 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post')
            ->build();

        $invokedCount = $this->exactly(2);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $sql1, $sql2) {
                $expected = $invokedCount->numberOfInvocations() === 1 ? $sql1 : $sql2;
                $this->assertEquals($expected, $sql);

                return $this->createSthMock([['value' => 1]]);
            });

        $this->assertEquals(1, $this->db->count($select1));
        $this->assertEquals(1, $this->db->max($select2, 'id'));
    }

    public function testCountKeepsLeftJoinUsedByCustomWhereAttributeWithDistinct(): void
    {
        $sql =
            "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT DISTINCT testWhere.id AS `id` FROM `test_where` AS `testWhere` " .
            "LEFT JOIN `test` AS `t` ON t.id = testWhere.id " .
            "WHERE (testWhere.test = 'abc')" .
            ") AS `asq`";

        $select = SelectBuilder::create()
            ->from('TestWhere')
            ->distinct()
            ->leftJoin('Test', 't', ['t.id:' => 'id'])
            ->where(['test3' => 'abc'])
            ->build();

        $this->mockQuery($sql, [['value' => 1]]);

        $this->assertEquals(1, $this->db->count($select));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createMapperWithMetadataOverrides(
        array $overrides,
        ?int &$entityCreateCount = null,
    ): BaseMapper {
        $ormMetadata = include('tests/unit/testData/DB/ormMetadata.php');

        foreach ($overrides as $entityType => $entityDefs) {
            if (!isset($ormMetadata[$entityType])) {
                $ormMetadata[$entityType] = $entityDefs;

                continue;
            }

            foreach (['attributes', 'relations'] as $section) {
                if (isset($entityDefs[$section])) {
                    $ormMetadata[$entityType][$section] = array_merge(
                        $ormMetadata[$entityType][$section] ?? [],
                        $entityDefs[$section]
                    );
                }
            }
        }

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($ormMetadata);

        $metadata = new Metadata($metadataDataProvider);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getMetadata')->willReturn($metadata);

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            function (string $entityType) use ($entityManager, $metadata, &$entityCreateCount) {
                if ($entityCreateCount !== null) {
                    $entityCreateCount++;
                }

                $className = "tests\\unit\\testData\\DB\\" . $entityType;
                $defs = $metadata->get($entityType) ?? [];

                if (class_exists($className)) {
                    return new $className($entityType, $defs, $entityManager);
                }

                return new BaseEntity($entityType, $defs, $entityManager);
            }
        );

        $entityManager->method('getEntityFactory')->willReturn($entityFactory);

        $queryComposer = new QueryComposer($this->pdo, $entityFactory, $metadata);
        $queryExecutor = new DefaultQueryExecutor($this->sqlExecutor, new QueryComposerWrapper($queryComposer));

        return new BaseMapper(
            $this->pdo,
            $entityFactory,
            $this->collectionFactory,
            $metadata,
            $queryExecutor,
        );
    }

    public function testCountKeepsLeftJoinReferencedOnExplicitJoinConditionLhs(): void
    {
        // Catch #1a: explicit $item[2] join condition with root foreign attribute on LHS.
        $sql1 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "JOIN `tag` AS `t` ON t.post_name = 'hello' " .
            "WHERE comment.deleted = 0";

        $select1 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post')
            ->join('Tag', 't', ['postName' => 'hello'])
            ->build();

        // Catch #1b: $raw['joinConditions'][$alias] with root foreign attribute on LHS.
        $sql2 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "JOIN `tag` AS `t` ON t.post_name = 'hello' " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $select2 = Select::fromRaw([
            'from' => 'Comment',
            'joins' => [['Tag', 't']],
            'leftJoins' => ['post'],
            'joinConditions' => [
                't' => ['postName' => 'hello'],
            ],
        ]);

        // Catch #1c: explicit $item[2] join condition with custom-where attribute on LHS.
        $sql3 =
            "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT DISTINCT testWhere.id AS `id` FROM `test_where` AS `testWhere` " .
            "LEFT JOIN `test` AS `t` ON t.id = testWhere.id " .
            "JOIN `tag` AS `tg` ON tg.test3 = 'abc'" .
            ") AS `asq`";

        $select3 = SelectBuilder::create()
            ->from('TestWhere')
            ->distinct()
            ->leftJoin('Test', 't', ['t.id:' => 'id'])
            ->join('Tag', 'tg', ['test3' => 'abc'])
            ->build();

        $invokedCount = $this->exactly(3);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $sql1, $sql2, $sql3) {
                $expected = match ($invokedCount->numberOfInvocations()) {
                    1 => $sql1,
                    2 => $sql2,
                    3 => $sql3,
                    default => throw new RuntimeException(),
                };

                $this->assertEquals($expected, $sql);

                return $this->createSthMock([['value' => 1]]);
            });

        $this->assertEquals(1, $this->db->count($select1));
        $this->assertEquals(1, $this->db->count($select2));
        $this->assertEquals(1, $this->db->count($select3));
    }

    public function testCountStripsUnusedBelongsToWhenRelationParamConditionsMatchesRootForeignName(): void
    {
        $mapper = $this->createMapperWithMetadataOverrides([
            'Account' => [
                'attributes' => [
                    'ownerId' => ['type' => Entity::FOREIGN_ID],
                    'entityType' => [
                        'type' => Entity::FOREIGN,
                        'relation' => 'owner',
                        'foreign' => 'name',
                    ],
                ],
                'relations' => [
                    'owner' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Team',
                        'key' => 'ownerId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
        ]);

        // RelationParam::CONDITIONS on Account.teams has ['entityType' => 'Account'] on middle table,
        // NOT root Account.entityType, so unused owner LEFT JOIN can still be stripped.
        $sql =
            "SELECT COUNT(account.id) AS `value` FROM `account` AS `account` " .
            "JOIN `entity_team` AS `teamsMiddle` ON account.id = teamsMiddle.entity_id " .
            "AND teamsMiddle.deleted = 0 AND teamsMiddle.entity_type = 'Account' " .
            "JOIN `team` AS `teams` ON teams.id = teamsMiddle.team_id AND teams.deleted = 0 " .
            "WHERE account.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Account')
            ->leftJoin('owner')
            ->join('teams')
            ->build();

        $this->mockQuery($sql, [['value' => 3]]);

        $this->assertEquals(3, $mapper->count($select));
    }

    public function testCountKeepsLeftJoinUsedByAttributeSelectDefInWhereAndHaving(): void
    {
        $mapper = $this->createMapperWithMetadataOverrides([
            'Comment' => [
                'attributes' => [
                    'postLabel' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'select' => [
                            'select' => 'p.name',
                        ],
                    ],
                    'postRawSql' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'select' => [
                            'sql' => 'p.name',
                        ],
                    ],
                    'viaCustomWhere' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'where' => [
                            '=' => [
                                'whereClause' => [
                                    'postLabel' => '{value}',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        // Catch #2a: TestWhere.test1 with unmatched operator '!=' falls back to select def referencing `t`.
        $sql1 =
            "SELECT COUNT(asq.id) AS `value` FROM (" .
            "SELECT DISTINCT testWhere.id AS `id` FROM `test_where` AS `testWhere` " .
            "LEFT JOIN `test` AS `t` ON t.id = testWhere.id " .
            "WHERE testWhere.test1 <> 'abc'" .
            ") AS `asq`";

        $select1 = SelectBuilder::create()
            ->from('TestWhere')
            ->distinct()
            ->leftJoin('Test', 't', ['t.id:' => 'id'])
            ->where(['test1!=' => 'abc'])
            ->build();

        // Catch #2b: virtual attribute with `select => ['select' => 'p.name']` in WHERE.
        $sql2 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE comment.post_label = 'foo' AND comment.deleted = 0";

        $select2 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(['postLabel' => 'foo'])
            ->build();

        // Catch #2c: virtual attribute with `select => ['select' => 'p.name']` in HAVING.
        $sql3 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE comment.deleted = 0 HAVING comment.post_label = 'foo'";

        $select3 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->having(['postLabel' => 'foo'])
            ->build();

        // Catch #2d: virtual attribute with `select => ['sql' => ...]` fails closed.
        $sql4 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE comment.post_raw_sql = 'foo' AND comment.deleted = 0";

        $select4 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(['postRawSql' => 'foo'])
            ->build();

        // Catch #2e: inside custom `where['whereClause']` (`$noCustomWhere = true`), still inspects `select`.
        $sql5 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE (comment.post_label = 'foo') AND comment.deleted = 0";

        $select5 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(['viaCustomWhere' => 'foo'])
            ->build();

        $invokedCount = $this->exactly(5);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $sql1, $sql2, $sql3, $sql4, $sql5) {
                $expected = match ($invokedCount->numberOfInvocations()) {
                    1 => $sql1,
                    2 => $sql2,
                    3 => $sql3,
                    4 => $sql4,
                    5 => $sql5,
                    default => throw new RuntimeException(),
                };

                $this->assertEquals($expected, $sql);

                return $this->createSthMock([['value' => 1]]);
            });

        $this->assertEquals(1, $this->db->count($select1));
        $this->assertEquals(1, $mapper->count($select2));
        $this->assertEquals(1, $mapper->count($select3));
        $this->assertEquals(1, $mapper->count($select4));
        $this->assertEquals(1, $mapper->count($select5));
    }

    public function testCountKeepsLeftJoinWhenIsNotValueArrayReferencesAlias(): void
    {
        // Catch #3a: `id:` with array of column expressions referencing alias `p`.
        $sql1 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE comment.id IN ('p.id','p.name') AND comment.deleted = 0";

        $select1 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(['id:' => ['p.id', 'p.name']])
            ->build();

        // Catch #3b: `id:` with non-string element fails closed.
        $sql2 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE comment.id IN (123) AND comment.deleted = 0";

        $select2 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(['id:' => [123]])
            ->build();

        // Normal scalar value array (no trailing `:`) still strips unused left join.
        $sql3 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "WHERE comment.id IN ('1','2') AND comment.deleted = 0";

        $select3 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(['id' => ['1', '2']])
            ->build();

        $invokedCount = $this->exactly(3);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $sql1, $sql2, $sql3) {
                $expected = match ($invokedCount->numberOfInvocations()) {
                    1 => $sql1,
                    2 => $sql2,
                    3 => $sql3,
                    default => throw new RuntimeException(),
                };

                $this->assertEquals($expected, $sql);

                return $this->createSthMock([['value' => 2]]);
            });

        $this->assertEquals(2, $this->db->count($select1));
        $this->assertEquals(2, $this->db->count($select2));
        $this->assertEquals(2, $this->db->count($select3));
    }

    public function testCountBailsOutOnDuplicateJoinAliases(): void
    {
        // Catch #4a: LEFT JOIN then INNER JOIN with same alias must fail closed (never unmask INNER JOIN).
        $sql1 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $select1 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->join('post', 'p')
            ->build();

        // Catch #4b: sanitized alias collision (`p-1` sanitizes to `p1`).
        $sql2 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p1` ON comment.post_id = p1.id AND p1.deleted = 0 " .
            "JOIN `post` AS `p1` ON comment.post_id = p1.id AND p1.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $select2 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p-1')
            ->join('post', 'p1')
            ->build();

        // Catch #4c: eligible BELONGS_TO LEFT JOIN and 1:N HAS_MANY LEFT JOIN sharing alias.
        $sql3 =
            "SELECT COUNT(post.id) AS `value` FROM `post` AS `post` " .
            "LEFT JOIN `user` AS `x` ON post.created_by_id = x.id " .
            "LEFT JOIN `comment` AS `x` ON post.id = x.post_id AND x.deleted = 0 " .
            "WHERE post.deleted = 0";

        $select3 = SelectBuilder::create()
            ->from('Post')
            ->leftJoin('createdBy', 'x')
            ->leftJoin('comments', 'x')
            ->build();

        $invokedCount = $this->exactly(3);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $sql1, $sql2, $sql3) {
                $expected = match ($invokedCount->numberOfInvocations()) {
                    1 => $sql1,
                    2 => $sql2,
                    3 => $sql3,
                    default => throw new RuntimeException(),
                };

                $this->assertEquals($expected, $sql);

                return $this->createSthMock([['value' => 1]]);
            });

        $this->assertEquals(1, $this->db->count($select1));
        $this->assertEquals(1, $this->db->count($select2));
        $this->assertEquals(1, $this->db->count($select3));
    }

    public function testCountKeepsLeftJoinUsedBySelectForeignOnCustomAliasAndTableJoin(): void
    {
        $mapper = $this->createMapperWithMetadataOverrides([
            'Post' => [
                'attributes' => [
                    'virtualTag' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'select' => 'u.name',
                        ],
                    ],
                    'virtualRaw' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'sql' => 'u.name',
                        ],
                    ],
                ],
            ],
            'Comment' => [
                'attributes' => [
                    'authorId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [
                    'author' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Team',
                        'key' => 'authorId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
        ]);

        // Catch #5a: custom alias `p` for relation `post` -> resolves `Post.virtualTag['selectForeign']` -> keeps `u`.
        $sql1 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "LEFT JOIN `team` AS `u` ON comment.author_id = u.id AND u.deleted = 0 " .
            "WHERE p.virtual_tag = 'vip' AND comment.deleted = 0";

        $select1 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->leftJoin('author', 'u')
            ->where(['p.virtualTag' => 'vip'])
            ->build();

        // Catch #5b: entity/table join `Post` as `pTbl` -> resolves `Post.virtualTag['selectForeign']` -> keeps `u`.
        $sql2 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `team` AS `u` ON comment.author_id = u.id AND u.deleted = 0 " .
            "JOIN `post` AS `pTbl` ON pTbl.id = comment.post_id " .
            "WHERE pTbl.virtual_tag = 'vip' AND comment.deleted = 0";

        $select2 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('author', 'u')
            ->join('Post', 'pTbl', ['pTbl.id:' => 'postId'])
            ->where(['pTbl.virtualTag' => 'vip'])
            ->build();

        // Catch #5c: entity/table join `Post` with `selectForeign['sql']` fails closed -> keeps `u`.
        $sql3 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `team` AS `u` ON comment.author_id = u.id AND u.deleted = 0 " .
            "JOIN `post` AS `pTbl` ON pTbl.id = comment.post_id " .
            "WHERE pTbl.virtual_raw = 'vip' AND comment.deleted = 0";

        $select3 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('author', 'u')
            ->join('Post', 'pTbl', ['pTbl.id:' => 'postId'])
            ->where(['pTbl.virtualRaw' => 'vip'])
            ->build();

        $invokedCount = $this->exactly(3);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $sql1, $sql2, $sql3) {
                $expected = match ($invokedCount->numberOfInvocations()) {
                    1 => $sql1,
                    2 => $sql2,
                    3 => $sql3,
                    default => throw new RuntimeException(),
                };

                $this->assertEquals($expected, $sql);

                return $this->createSthMock([['value' => 1]]);
            });

        $this->assertEquals(1, $mapper->count($select1));
        $this->assertEquals(1, $mapper->count($select2));
        $this->assertEquals(1, $mapper->count($select3));
    }

    public function testCountBailsOutOnAdditionalSelectColumns(): void
    {
        // Catch #6a: `$raw['additionalSelectColumns']` must bail out.
        $sql1 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $select1 = Select::fromRaw([
            'from' => 'Comment',
            'joins' => [['post', null, null, ['type' => JoinType::left]]],
            'additionalSelectColumns' => ['post.name' => 'postName'],
        ]);

        // Catch #6b: `$raw['extraAdditionalSelect']` must also bail out.
        $sql2 =
            "SELECT COUNT(comment.id) AS `value`, post.name AS `post.name` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `post` ON comment.post_id = post.id AND post.deleted = 0 " .
            "WHERE comment.deleted = 0";

        $select2 = Select::fromRaw([
            'from' => 'Comment',
            'joins' => [['post', null, null, ['type' => JoinType::left]]],
            'extraAdditionalSelect' => ['post.name'],
        ]);

        $invokedCount = $this->exactly(2);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $sql1, $sql2) {
                $expected = $invokedCount->numberOfInvocations() === 1 ? $sql1 : $sql2;
                $this->assertEquals($expected, $sql);

                return $this->createSthMock([['value' => 1]]);
            });

        $this->assertEquals(1, $this->db->count($select1));
        $this->assertEquals(1, $this->db->count($select2));
    }

    public function testCountKeepsLeftJoinUsedByArrayForeignAttributeSelectForeign(): void
    {
        $mapper = $this->createMapperWithMetadataOverrides([
            'User' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'salutationName' => ['type' => Entity::VARCHAR],
                    'firstName' => [
                        'type' => Entity::VARCHAR,
                        'selectForeign' => [
                            'select' => 'rev.name',
                        ],
                    ],
                    'lastName' => ['type' => Entity::VARCHAR],
                ],
                'relations' => [],
            ],
            'Post' => [
                'attributes' => [
                    'reviewerId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [
                    'reviewer' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Team',
                        'key' => 'reviewerId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
        ]);

        // Post.createdByName has array `foreign`: ['salutationName', 'firstName', ' ', 'lastName'].
        // User.firstName has selectForeign referencing `rev.name`, so `rev` LEFT JOIN must be kept.
        $sql =
            "SELECT COUNT(post.id) AS `value` FROM `post` AS `post` " .
            "LEFT JOIN `user` AS `createdBy` ON post.created_by_id = createdBy.id " .
            "LEFT JOIN `team` AS `rev` ON post.reviewer_id = rev.id AND rev.deleted = 0 " .
            "WHERE NULLIF(TRIM(CONCAT(COALESCE(createdBy.salutation_name, ''), " .
            "COALESCE(createdBy.first_name, ''), ' ', COALESCE(createdBy.last_name, ''))), '') = 'Alice' " .
            "AND post.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Post')
            ->leftJoin('createdBy')
            ->leftJoin('reviewer', 'rev')
            ->where(['createdByName' => 'Alice'])
            ->build();

        $this->mockQuery($sql, [['value' => 2]]);

        $this->assertEquals(2, $mapper->count($select));
    }

    public function testCountKeepsLeftJoinReferencedInNestedSubqueryListOrderByWithColons(): void
    {
        $subQuery = Select::fromRaw([
            'from' => 'Tag',
            'fromAlias' => 'tag',
            'select' => ['id'],
            'orderBy' => 'LIST:p.name:a:b,c',
        ]);

        $sql =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE EXISTS (SELECT tag.id AS `id` FROM `tag` AS `tag` WHERE tag.deleted = 0 " .
            "ORDER BY FIELD(p.name, 'c', 'a:b') DESC) AND comment.deleted = 0";

        $select = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(Exists::create($subQuery))
            ->build();

        $this->mockQuery($sql, [['value' => 1]]);

        $this->assertEquals(1, $this->db->count($select));
    }

    public function testCountRelatedStripsUnusedBelongsToLeftJoinAndReusesRelEntity(): void
    {
        $entityCreateCount = 0;
        $mapper = $this->createMapperWithMetadataOverrides([], $entityCreateCount);

        $this->post->id = '1';

        $sql1 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "WHERE comment.post_id = '1' AND comment.deleted = 0";

        $select1 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->order('p.name', 'ASC')
            ->build();

        $sql2 =
            "SELECT COUNT(comment.id) AS `value` FROM `comment` AS `comment` " .
            "LEFT JOIN `post` AS `p` ON comment.post_id = p.id AND p.deleted = 0 " .
            "WHERE comment.post_id = '1' AND p.name = 'keep' AND comment.deleted = 0";

        $select2 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(['p.name' => 'keep'])
            ->build();

        $invokedCount = $this->exactly(2);

        $this->sqlExecutor
            ->expects($invokedCount)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invokedCount, $sql1, $sql2) {
                $expected = $invokedCount->numberOfInvocations() === 1 ? $sql1 : $sql2;
                $this->assertEquals($expected, $sql);

                return $this->createSthMock([['value' => 4]]);
            });

        $this->assertEquals(4, $mapper->countRelated($this->post, 'comments', $select1));
        $this->assertEquals(4, $mapper->countRelated($this->post, 'comments', $select2));
        // Only 2 entityFactory->create() calls total (1 per countRelated), plus 1 seed in QueryComposer = 3 max;
        // without passing $relEntity, BaseMapper creates 2 extra entities (total 5).
        $this->assertSame(3, $entityCreateCount);
    }

    public function testCountKeepsLeftJoinWhenComplexExpressionUsesForeignAttributeWithSelectForeign(): void
    {
        $mapper = $this->createMapperWithMetadataOverrides([
            'Post' => [
                'attributes' => [
                    'virtualTag' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'select' => 'u.name',
                        ],
                    ],
                ],
            ],
            'Comment' => [
                'attributes' => [
                    'authorId' => ['type' => Entity::FOREIGN_ID],
                    'postVirtualTag' => [
                        'type' => Entity::FOREIGN,
                        'relation' => 'post',
                        'foreign' => 'virtualTag',
                    ],
                ],
                'relations' => [
                    'author' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Team',
                        'key' => 'authorId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
        ]);

        // R2 Catch #1: complex expression referencing unqualified FOREIGN attribute with selectForeign -> keeps `u`!
        $select = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post')
            ->leftJoin('author', 'u')
            ->where(['LOWER:(postVirtualTag)' => 'vip'])
            ->build();

        $capturedSql = null;
        $this->sqlExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function ($sql) use (&$capturedSql) {
                $capturedSql = $sql;

                return $this->createSthMock([['value' => 1]]);
            });

        $this->assertEquals(1, $mapper->count($select));
        $this->assertIsString($capturedSql);
        $this->assertStringContainsString('LEFT JOIN `team` AS `u`', $capturedSql);
    }

    public function testCountKeepsLeftJoinThroughChainedSelectForeignExpressions(): void
    {
        $mapper = $this->createMapperWithMetadataOverrides([
            'Post' => [
                'attributes' => [
                    'virtualOuter' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'select' => 'u.virtualInner',
                        ],
                    ],
                ],
            ],
            'Team' => [
                'attributes' => [
                    'virtualInner' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'select' => 'r.name',
                        ],
                    ],
                ],
            ],
            'Comment' => [
                'attributes' => [
                    'authorId' => ['type' => Entity::FOREIGN_ID],
                    'reviewerId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [
                    'author' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Team',
                        'key' => 'authorId',
                        'foreignKey' => 'id',
                    ],
                    'reviewer' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Team',
                        'key' => 'reviewerId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
        ]);

        // R2 Catch #2: p.virtualOuter -> u.virtualInner -> r.name must keep BOTH `u` AND `r`!
        $select = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->leftJoin('author', 'u')
            ->leftJoin('reviewer', 'r')
            ->where(['p.virtualOuter' => 'vip'])
            ->build();

        $capturedSql = null;
        $this->sqlExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function ($sql) use (&$capturedSql) {
                $capturedSql = $sql;

                return $this->createSthMock([['value' => 1]]);
            });

        $this->assertEquals(1, $mapper->count($select));
        $this->assertIsString($capturedSql);
        $this->assertStringContainsString('LEFT JOIN `team` AS `u`', $capturedSql);
        $this->assertStringContainsString('LEFT JOIN `team` AS `r`', $capturedSql);
    }

    public function testCountKeepsLeftJoinReferencedByDottedHashAliasExpression(): void
    {
        // Expression::alias('post.name') compiles to `post.#name` -> SQL `post.name`.
        $select = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post')
            ->where(Cond::equal(
                \Espo\ORM\Query\Part\Expression::column('comment.name'),
                \Espo\ORM\Query\Part\Expression::alias('post.name'),
            ))
            ->build();

        $capturedSql1 = null;
        $capturedSql2 = null;
        $invoked = $this->exactly(2);
        $this->sqlExecutor
            ->expects($invoked)
            ->method('execute')
            ->willReturnCallback(function ($sql) use ($invoked, &$capturedSql1, &$capturedSql2) {
                if ($invoked->numberOfInvocations() === 1) {
                    $capturedSql1 = $sql;
                } else {
                    $capturedSql2 = $sql;
                }

                return $this->createSthMock([['value' => 1]]);
            });

        $this->assertEquals(1, $this->db->count($select));
        $this->assertIsString($capturedSql1);
        $this->assertStringContainsString('LEFT JOIN `post` AS `post`', $capturedSql1);
        $this->assertStringContainsString('WHERE comment.name = post.name', $capturedSql1);

        // Also test complex function wrapping Expression::alias('post.name') -> `LOWER:(post.#name)`!
        $select2 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post')
            ->where(['LOWER:(post.#name)' => 'hello'])
            ->build();

        $this->assertEquals(1, $this->db->count($select2));
        $this->assertIsString($capturedSql2);
        $this->assertStringContainsString('LEFT JOIN `post` AS `post`', $capturedSql2);
        $this->assertStringContainsString("WHERE LOWER(post.name) = 'hello'", $capturedSql2);
    }

    public function testCountKeepsLeftJoinReferencedByEmptyAliasOrUnmatchedJoinConditions(): void
    {
        $capturedSqls = [];
        $this->sqlExecutor
            ->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(function ($sql) use (&$capturedSqls) {
                $capturedSqls[] = $sql;

                return $this->createSthMock([['value' => 1]]);
            });

        // Case 1: HAS_MANY join with empty-string alias `['comments', '']` and joinConditions[''] referencing `pd`.
        // BaseQueryComposer looks up joinConditions[$rawAlias] BEFORE falling back to target name (`comments`).
        $select1 = Select::fromRaw([
            'from' => 'Post',
            'distinct' => true,
            'joins' => [['comments', '']],
            'leftJoins' => [['postData', 'pd']],
            'joinConditions' => [
                '' => ['pd.name:' => 'comments.name'],
            ],
        ]);
        $this->assertEquals(1, $this->db->count($select1));
        $this->assertStringContainsString('LEFT JOIN `post_data` AS `pd`', $capturedSqls[0]);
        $this->assertStringContainsString('pd.name = comments.name', $capturedSqls[0]);

        // Case 2: unmatched/sanitized-alias key in joinConditions referencing eligible leftJoin `pd`.
        $select2 = Select::fromRaw([
            'from' => 'Post',
            'distinct' => true,
            'joins' => [['Comment', 'c-1']],
            'leftJoins' => [['postData', 'pd']],
            'joinConditions' => [
                'c1' => ['pd.name' => 'bob'],
            ],
        ]);
        $this->assertEquals(1, $this->db->count($select2));
        $this->assertStringContainsString('LEFT JOIN `post_data` AS `pd`', $capturedSqls[1]);

        // Case 3: dropped eligible leftJoin with empty-string alias strips cleanly without leaking joinConditions[''].
        $select3 = Select::fromRaw([
            'from' => 'Post',
            'distinct' => true,
            'leftJoins' => [['postData', '']],
            'joinConditions' => [
                '' => ['postData.name' => 'draft'],
            ],
        ]);
        $this->assertEquals(1, $this->db->count($select3));
        $this->assertStringNotContainsString('LEFT JOIN', $capturedSqls[2]);
    }

    public function testCountKeepsLeftJoinWithUntrimmedWhereKeys(): void
    {
        $mapper = $this->createMapperWithMetadataOverrides([
            'Post' => [
                'attributes' => [
                    'virtualTag' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'select' => 'u.name',
                        ],
                    ],
                ],
            ],
            'Comment' => [
                'attributes' => [
                    'authorId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [
                    'author' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Team',
                        'key' => 'authorId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
        ]);

        $capturedSqls = [];
        $this->sqlExecutor
            ->expects($this->exactly(5))
            ->method('execute')
            ->willReturnCallback(function ($sql) use (&$capturedSqls) {
                $capturedSqls[] = $sql;

                return $this->createSthMock([['value' => 1]]);
            });

        // Case 1: trailing space after operator on dotted selectForeign attribute (`post.virtualTag= `)
        // BaseQueryComposer sanitizes `virtualTag= ` -> `virtualTag` and emits `WHERE u.name = 'vip'`.
        $select1 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post')
            ->leftJoin('author', 'u')
            ->where(['post.virtualTag= ' => 'vip'])
            ->build();
        $this->assertEquals(1, $mapper->count($select1));
        $this->assertStringContainsString('LEFT JOIN `team` AS `u`', $capturedSqls[0]);
        $this->assertStringContainsString("WHERE u.name = 'vip'", $capturedSqls[0]);

        // Case 2: whitespace before trailing `:` (`post.virtualTag = :`) -> emits `WHERE u.name = comment.id`.
        $select2 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post')
            ->leftJoin('author', 'u')
            ->where(['post.virtualTag = :' => 'id'])
            ->build();
        $this->assertEquals(1, $mapper->count($select2));
        $this->assertStringContainsString('LEFT JOIN `team` AS `u`', $capturedSqls[1]);
        $this->assertStringContainsString('WHERE u.name = comment.id', $capturedSqls[1]);

        // Case 3-5: untrimmed logical group keys (`OR `, ` AND `, `NOT `) must still recurse and keep `post`.
        foreach ([['OR ' => ['post.name' => 'foo']], [' AND ' => ['post.name' => 'foo']], ['NOT ' => ['post.name' => 'foo']]] as $idx => $where) {
            $select = SelectBuilder::create()
                ->from('Comment')
                ->leftJoin('post')
                ->where($where)
                ->build();
            $this->assertEquals(1, $mapper->count($select));
            $this->assertStringContainsString('LEFT JOIN `post` AS `post`', $capturedSqls[2 + $idx]);
        }
    }

    public function testCountPrunesUnusedLeftJoinWhenExpressionHasColonInStringLiteral(): void
    {
        $mapper = $this->createMapperWithMetadataOverrides([
            'Comment' => [
                'attributes' => [
                    'createdAt' => ['type' => Entity::DATETIME],
                ],
            ],
        ]);

        $capturedSqls = [];
        $this->sqlExecutor
            ->expects($this->exactly(4))
            ->method('execute')
            ->willReturnCallback(function ($sql) use (&$capturedSqls) {
                $capturedSqls[] = $sql;

                return $this->createSthMock([['value' => 1]]);
            });

        $cases = [
            ["CONCAT:('https://example.com/', id)" => 'https://example.com/1'],
            ["EQUAL:(createdAt, '2026-01-01 12:00:00'):" => null],
            ["CONCAT:('urn:post.name', id)" => 'urn:post.name1'],
            ['CONCAT:("urn:post.name", id)' => 'urn:post.name1'],
        ];

        foreach ($cases as $idx => $where) {
            $select = SelectBuilder::create()
                ->from('Comment')
                ->leftJoin('post')
                ->where($where)
                ->build();

            $this->assertEquals(1, $mapper->count($select));
            $this->assertStringNotContainsString(
                'LEFT JOIN `post`',
                $capturedSqls[$idx],
                'Unused LEFT JOIN should be pruned for string literal containing colon in case #' . $idx,
            );
        }
    }

    public function testCountCustomWhereOperatorMatchingAndFailClosedOnUnmatched(): void
    {
        $mapper = $this->createMapperWithMetadataOverrides([
            'Comment' => [
                'attributes' => [
                    'authorId' => ['type' => Entity::FOREIGN_ID],
                    'anyFilter' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'where' => [
                            '= ANY' => [
                                'whereClause' => [
                                    'p.id=any' => '{value}',
                                ],
                            ],
                        ],
                    ],
                    'boolFlag' => [
                        'type' => Entity::BOOL,
                        'notStorable' => true,
                        'where' => [
                            '= TRUE' => [
                                'whereClause' => [
                                    'p.name!=' => null,
                                ],
                            ],
                            '= FALSE' => [
                                'whereClause' => [
                                    'p.name' => null,
                                ],
                            ],
                        ],
                    ],
                    'customEqOnly' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'where' => [
                            '=' => [
                                'whereClause' => [
                                    'p.name' => '{value}',
                                ],
                            ],
                        ],
                    ],
                ],
                'relations' => [
                    'author' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Team',
                        'key' => 'authorId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
        ]);

        $capturedSqls = [];
        $this->sqlExecutor
            ->expects($this->exactly(4))
            ->method('execute')
            ->willReturnCallback(function ($sql) use (&$capturedSqls) {
                $capturedSqls[] = $sql;

                return $this->createSthMock([['value' => 1]]);
            });

        // Case 1: `=any` maps to `= ANY` custom where key -> keeps `p`, prunes unused `u`.
        $subQuery = SelectBuilder::create()->from('Tag')->select(['id'])->build();
        $select1 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->leftJoin('author', 'u')
            ->where(['anyFilter=any' => $subQuery])
            ->build();
        $this->assertEquals(1, $mapper->count($select1));
        $this->assertStringContainsString('LEFT JOIN `post` AS `p`', $capturedSqls[0]);
        $this->assertStringNotContainsString('LEFT JOIN `team` AS `u`', $capturedSqls[0]);
        $this->assertStringContainsString('WHERE (p.id = ANY (SELECT tag.id AS `id` FROM `tag`', $capturedSqls[0]);

        // Case 2: matched BOOL `= TRUE` -> keeps `p`, prunes unused `u`.
        $select2 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->leftJoin('author', 'u')
            ->where(['boolFlag' => true])
            ->build();
        $this->assertEquals(1, $mapper->count($select2));
        $this->assertStringContainsString('LEFT JOIN `post` AS `p`', $capturedSqls[1]);
        $this->assertStringNotContainsString('LEFT JOIN `team` AS `u`', $capturedSqls[1]);

        // Case 3: unmatched int `1` on Entity::BOOL with non-empty custom `where` -> fails closed, keeps `p`.
        $select3 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(['boolFlag' => 1])
            ->build();
        $this->assertEquals(1, $mapper->count($select3));
        $this->assertStringContainsString('LEFT JOIN `post` AS `p`', $capturedSqls[2]);

        // Case 4: unmatched operator `!=` (`<>`) on attribute with non-empty custom `where` -> fails closed, keeps `p`.
        $select4 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post', 'p')
            ->where(['customEqOnly!=' => 'abc'])
            ->build();
        $this->assertEquals(1, $mapper->count($select4));
        $this->assertStringContainsString('LEFT JOIN `post` AS `p`', $capturedSqls[3]);
    }

    public function testCountKeepsLeftJoinReferencedBySubqueryJoinInCustomDefs(): void
    {
        $correlatedSelect = SelectBuilder::create()
            ->from('Tag')
            ->select(['id'])
            ->where(['tag.name:' => 'ext.name'])
            ->build();

        $opaqueSubSelect = Select::fromRaw([
            'from' => 'Tag',
            'select' => ['id'],
            'customWhere' => " AND ext.name = 'x'",
        ]);

        $mapper = $this->createMapperWithMetadataOverrides([
            'Post' => [
                'attributes' => [
                    'foreignSubAttr' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'leftJoins' => [
                                [$correlatedSelect, 'sub', ['sub.id:' => '{alias}.id']],
                            ],
                            'select' => 'sub.id',
                        ],
                    ],
                ],
            ],
            'Comment' => [
                'attributes' => [
                    'extId' => ['type' => Entity::FOREIGN_ID],
                    'unusedId' => ['type' => Entity::FOREIGN_ID],
                    'customSelectSubAttr' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'select' => [
                            'leftJoins' => [
                                [$correlatedSelect, 'sub', ['sub.id:' => 'id']],
                            ],
                            'select' => 'sub.id',
                        ],
                    ],
                    'customWhereSubAttr' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'where' => [
                            '=' => [
                                'leftJoins' => [
                                    [$correlatedSelect, 'sub', ['sub.id:' => 'id']],
                                ],
                                'whereClause' => [
                                    'sub.id' => '{value}',
                                ],
                            ],
                        ],
                    ],
                    'opaqueSelectSubAttr' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'select' => [
                            'leftJoins' => [
                                [$opaqueSubSelect, 'sub', ['sub.id:' => 'id']],
                            ],
                            'select' => 'sub.id',
                        ],
                    ],
                ],
                'relations' => [
                    'extRel' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Team',
                        'key' => 'extId',
                        'foreignKey' => 'id',
                    ],
                    'unusedRel' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Team',
                        'key' => 'unusedId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
        ]);

        $capturedSqls = [];
        $this->sqlExecutor
            ->expects($this->exactly(4))
            ->method('execute')
            ->willReturnCallback(function ($sql) use (&$capturedSqls) {
                $capturedSqls[] = $sql;

                return $this->createSthMock([['value' => 1]]);
            });

        // Case 1: custom `select` with subquery leftJoin referencing `ext.name` -> keeps `ext`, prunes `unused`.
        $select1 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('extRel', 'ext')
            ->leftJoin('unusedRel', 'unused')
            ->where(['LOWER:(customSelectSubAttr)' => 't1'])
            ->build();
        $this->assertEquals(1, $mapper->count($select1));
        $this->assertStringContainsString('LEFT JOIN `team` AS `ext`', $capturedSqls[0]);
        $this->assertStringContainsString('WHERE tag.name = ext.name', $capturedSqls[0]);
        $this->assertStringNotContainsString('LEFT JOIN `team` AS `unused`', $capturedSqls[0]);

        // Case 2: custom `where` with subquery leftJoin referencing `ext.name` -> keeps `ext`, prunes `unused`.
        $select2 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('extRel', 'ext')
            ->leftJoin('unusedRel', 'unused')
            ->where(['customWhereSubAttr' => 't1'])
            ->build();
        $this->assertEquals(1, $mapper->count($select2));
        $this->assertStringContainsString('LEFT JOIN `team` AS `ext`', $capturedSqls[1]);
        $this->assertStringContainsString('WHERE tag.name = ext.name', $capturedSqls[1]);
        $this->assertStringNotContainsString('LEFT JOIN `team` AS `unused`', $capturedSqls[1]);

        // Case 3: custom `selectForeign` with subquery leftJoin referencing `ext.name` -> keeps `ext`, prunes `unused`.
        $select3 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('post')
            ->leftJoin('extRel', 'ext')
            ->leftJoin('unusedRel', 'unused')
            ->where(['post.foreignSubAttr' => 't1'])
            ->build();
        $this->assertEquals(1, $mapper->count($select3));
        $this->assertStringContainsString('LEFT JOIN `team` AS `ext`', $capturedSqls[2]);
        $this->assertStringContainsString('WHERE tag.name = ext.name', $capturedSqls[2]);
        $this->assertStringNotContainsString('LEFT JOIN `team` AS `unused`', $capturedSqls[2]);

        // Case 4: opaque subquery join (`customWhere`) inside custom `select` -> fails closed, keeps both.
        $select4 = SelectBuilder::create()
            ->from('Comment')
            ->leftJoin('extRel', 'ext')
            ->leftJoin('unusedRel', 'unused')
            ->where(['LOWER:(opaqueSelectSubAttr)' => 't1'])
            ->build();
        $this->assertEquals(1, $mapper->count($select4));
        $this->assertStringContainsString('LEFT JOIN `team` AS `ext`', $capturedSqls[3]);
        $this->assertStringContainsString('LEFT JOIN `team` AS `unused`', $capturedSqls[3]);
    }

    public function testCountKeepsLeftJoinThroughSelectForeignCustomJoinChainedSelectForeign(): void
    {
        $mapper = $this->createMapperWithMetadataOverrides([
            'EntityA' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'relBId' => ['type' => Entity::FOREIGN_ID],
                    'outerAuxId' => ['type' => Entity::FOREIGN_ID],
                    'unusedAuxId' => ['type' => Entity::FOREIGN_ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => 0],
                ],
                'relations' => [
                    'relB' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'EntityB',
                        'key' => 'relBId',
                        'foreignKey' => 'id',
                    ],
                    'outerAux' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'EntityAux',
                        'key' => 'outerAuxId',
                        'foreignKey' => 'id',
                    ],
                    'unusedAux' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'EntityAux',
                        'key' => 'unusedAuxId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
            'EntityB' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'cId' => ['type' => Entity::FOREIGN_ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => 0],
                    'attrX' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'leftJoins' => [
                                ['EntityC', '{alias}C', ['{alias}C.id:' => '{alias}.cId']],
                            ],
                            'select' => '{alias}C.attrY',
                        ],
                    ],
                    'attrXRaw' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'leftJoins' => [
                                ['EntityC', '{alias}CRaw', ['{alias}CRaw.id:' => '{alias}.cId']],
                            ],
                            'select' => '{alias}CRaw.attrYRaw',
                        ],
                    ],
                    'attrXDash' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'leftJoins' => [
                                ['EntityC', '{alias}-C', ['{alias}-C.id:' => '{alias}.cId']],
                            ],
                            'select' => '{alias}-C.attrY',
                        ],
                    ],
                ],
                'relations' => [
                    'relBC' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'EntityC',
                        'key' => 'cId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
            'EntityC' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL, 'default' => 0],
                    'attrY' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'select' => 'outerAux.name',
                        ],
                    ],
                    'attrYRaw' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'sql' => 'outerAux.name',
                        ],
                    ],
                ],
                'relations' => [],
            ],
            'EntityAux' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL, 'default' => 0],
                ],
                'relations' => [],
            ],
        ]);

        $capturedSqls = [];
        $this->sqlExecutor
            ->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(function ($sql) use (&$capturedSqls) {
                $capturedSqls[] = $sql;

                return $this->createSthMock([['value' => 1]]);
            });

        // Case 1: EntityB.attrX -> custom leftJoin EntityC as `{alias}C` -> `{alias}C.attrY` -> `outerAux.name`.
        $select1 = SelectBuilder::create()
            ->from('EntityA')
            ->leftJoin('relB')
            ->leftJoin('outerAux')
            ->leftJoin('unusedAux')
            ->where(['relB.attrX' => 'vip'])
            ->build();
        $this->assertEquals(1, $mapper->count($select1));
        $this->assertStringContainsString("WHERE outerAux.name = 'vip'", $capturedSqls[0]);
        $this->assertStringContainsString('LEFT JOIN `entity_aux` AS `outerAux`', $capturedSqls[0]);
        $this->assertStringNotContainsString('LEFT JOIN `entity_aux` AS `unusedAux`', $capturedSqls[0]);

        // Case 2: EntityC.attrYRaw uses raw `sql` in selectForeign -> fails closed, keeps `outerAux`.
        $select2 = SelectBuilder::create()
            ->from('EntityA')
            ->leftJoin('relB')
            ->leftJoin('outerAux')
            ->leftJoin('unusedAux')
            ->where(['relB.attrXRaw' => 'vip'])
            ->build();
        $this->assertEquals(1, $mapper->count($select2));
        $this->assertStringContainsString('LEFT JOIN `entity_aux` AS `outerAux`', $capturedSqls[1]);
        $this->assertStringContainsString('LEFT JOIN `entity_aux` AS `unusedAux`', $capturedSqls[1]);

        // Case 3: custom join alias `{alias}-C` with non-alphanumeric char -> sanitized mapping resolves EntityC.attrY.
        $select3 = SelectBuilder::create()
            ->from('EntityA')
            ->leftJoin('relB', 'bAlias')
            ->leftJoin('outerAux')
            ->leftJoin('unusedAux')
            ->where(['bAlias.attrXDash' => 'vip'])
            ->build();
        $this->assertEquals(1, $mapper->count($select3));
        $this->assertStringContainsString('LEFT JOIN `entity_aux` AS `outerAux`', $capturedSqls[2]);
        $this->assertStringNotContainsString('LEFT JOIN `entity_aux` AS `unusedAux`', $capturedSqls[2]);
    }

    public function testCountCustomDefsTwoPassJoinsSparseTuplesAndAliasPlaceholderTarget(): void
    {
        $mapper = $this->createMapperWithMetadataOverrides([
            'EntityAux' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL],
                ],
            ],
            'EntityC' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL],
                    'attrY' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'select' => 'outerAux.name',
                        ],
                    ],
                ],
            ],
            'EntityD' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL],
                ],
            ],
            'EntityB' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL],
                    'attrY' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'select' => 'outerAux.name',
                        ],
                    ],
                    'attrAliasSelf' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'leftJoins' => ['{alias}'],
                            'select' => '{alias}.attrY',
                        ],
                    ],
                    'attrAliasTuple' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'selectForeign' => [
                            'leftJoins' => [['{alias}', 'relBAlias']],
                            'select' => 'relBAlias.attrY',
                        ],
                    ],
                ],
            ],
            'EntityA' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'relBId' => ['type' => Entity::FOREIGN_ID],
                    'outerAuxId' => ['type' => Entity::FOREIGN_ID],
                    'unusedAuxId' => ['type' => Entity::FOREIGN_ID],
                    'deleted' => ['type' => Entity::BOOL],
                    'crossJoinAttr' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'select' => [
                            'leftJoins' => [
                                ['EntityD', 'd', ['d.name:' => 'c.attrY']],
                                ['EntityC', 'c', ['c.id:' => 'id']],
                            ],
                            'select' => 'd.name',
                        ],
                    ],
                    'sparseCondAttr' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'select' => [
                            'leftJoins' => [
                                [0 => 'EntityD', 2 => ['EntityD.name:' => 'c.attrY']],
                                [0 => 'EntityC', 1 => 'c', 3 => ['onlyMiddle' => true]],
                            ],
                            'select' => 'EntityD.name',
                        ],
                    ],
                    'emptyTargetAttr' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'select' => [
                            'leftJoins' => [
                                ['', 'c'],
                            ],
                            'select' => 'c.name',
                        ],
                    ],
                    'foreignRelBAttr' => [
                        'type' => Entity::FOREIGN,
                        'relation' => 'relB',
                        'foreign' => 'attrAliasSelf',
                    ],
                    'foreignRelBTupleAttr' => [
                        'type' => Entity::FOREIGN,
                        'relation' => 'relB',
                        'foreign' => 'attrAliasTuple',
                    ],
                ],
                'relations' => [
                    'relB' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'EntityB',
                        'key' => 'relBId',
                        'foreignKey' => 'id',
                    ],
                    'outerAux' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'EntityAux',
                        'key' => 'outerAuxId',
                        'foreignKey' => 'id',
                    ],
                    'unusedAux' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'EntityAux',
                        'key' => 'unusedAuxId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
        ]);

        $capturedSqls = [];
        $this->sqlExecutor
            ->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(function ($sql) use (&$capturedSqls) {
                $capturedSqls[] = $sql;

                return $this->createSthMock([['value' => 1]]);
            });

        // Case 1: forward-referencing leftJoin `d` appears BEFORE target leftJoin `c` -> true two-pass required to resolve c.attrY -> outerAux.name.
        $select1 = SelectBuilder::create()
            ->from('EntityA')
            ->leftJoin('outerAux')
            ->leftJoin('unusedAux')
            ->where(['LOWER:(crossJoinAttr)' => 'vip'])
            ->build();
        $this->assertEquals(1, $mapper->count($select1));
        $this->assertStringContainsString('LEFT JOIN `entity_aux` AS `outerAux`', $capturedSqls[0]);
        $this->assertStringNotContainsString('LEFT JOIN `entity_aux` AS `unusedAux`', $capturedSqls[0]);

        // Case 2: foreign attribute without outer leftJoin('relB') where selectForeign has string `'leftJoins' => ['{alias}']` and `select => '{alias}.attrY'`.
        $select2 = SelectBuilder::create()
            ->from('EntityA')
            ->leftJoin('outerAux')
            ->leftJoin('unusedAux')
            ->where(['foreignRelBAttr' => 'vip'])
            ->build();
        $this->assertEquals(1, $mapper->count($select2));
        $this->assertStringContainsString('LEFT JOIN `entity_aux` AS `outerAux`', $capturedSqls[1]);
        $this->assertStringNotContainsString('LEFT JOIN `entity_aux` AS `unusedAux`', $capturedSqls[1]);

        // Case 3: array-tuple `{alias}` target `[['{alias}', 'relBAlias']]` resolves relBAlias.attrY -> outerAux.name.
        $select3 = SelectBuilder::create()
            ->from('EntityA')
            ->leftJoin('outerAux')
            ->leftJoin('unusedAux')
            ->where(['foreignRelBTupleAttr' => 'vip'])
            ->build();
        $this->assertEquals(1, $mapper->count($select3));
        $this->assertStringContainsString('LEFT JOIN `entity_aux` AS `outerAux`', $capturedSqls[2]);
        $this->assertStringNotContainsString('LEFT JOIN `entity_aux` AS `unusedAux`', $capturedSqls[2]);

        // Cases 4 & 5: verify stripUnusedLeftJoinsForCount directly for sparse tuples (omitted keys 1/2) and empty target `['', 'c']`
        // without triggering BaseQueryComposer's own dense-tuple/non-empty-table assumptions.
        $stripMethod = new \ReflectionMethod($mapper, 'stripUnusedLeftJoinsForCount');
        $entityFactoryProp = new \ReflectionProperty($mapper, 'entityFactory');
        $entityA = $entityFactoryProp->getValue($mapper)->create('EntityA');

        // Case 4: sparse join tuples (omitted key 1 with key 2, and omitted key 2 with key 3) cause no PHP 8.4 warning and still resolve c.attrY -> outerAux.name.
        $raw4 = SelectBuilder::create()
            ->from('EntityA')
            ->leftJoin('outerAux')
            ->leftJoin('unusedAux')
            ->where(['LOWER:(sparseCondAttr)' => 'vip'])
            ->build()
            ->getRaw();
        $stripped4 = $stripMethod->invoke($mapper, $entityA, $raw4, false, []);
        $this->assertIsArray($stripped4['joins'] ?? null);
        $this->assertCount(1, $stripped4['joins']);
        $this->assertSame('outerAux', $stripped4['joins'][0][0] ?? null);

        // Case 5: empty join target `['', 'c']` fails closed (returns $raw unchanged, keeping both outerAux and unusedAux).
        $raw5 = SelectBuilder::create()
            ->from('EntityA')
            ->leftJoin('outerAux')
            ->leftJoin('unusedAux')
            ->where(['LOWER:(emptyTargetAttr)' => 'vip'])
            ->build()
            ->getRaw();
        $stripped5 = $stripMethod->invoke($mapper, $entityA, $raw5, false, []);
        $this->assertSame($raw5, $stripped5);
    }
}
