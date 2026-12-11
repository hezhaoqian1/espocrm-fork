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

namespace tests\unit\Espo\Tools\Stream;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\LinkParent;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\MassNotePreparator;
use Generator;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

class MassNotePreparatorTest extends TestCase
{
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var User&MockObject */
    private User $user;
    /** @var Config&MockObject */
    private Config $config;
    /** @var Acl&MockObject */
    private Acl $acl;
    /** @var SelectBuilderFactory&MockObject */
    private SelectBuilderFactory $selectBuilderFactory;
    private MassNotePreparator $preparator;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->user = $this->createMock(User::class);
        $this->config = $this->createMock(Config::class);
        $this->acl = $this->createMock(Acl::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $this->user->method('hasId')->willReturn(true);
        $this->user->method('getId')->willReturn('user-1');

        $this->preparator = new MassNotePreparator(
            $this->entityManager,
            $this->user,
            $this->config,
            $this->acl,
            $this->selectBuilderFactory,
        );
    }

    public function testSkipsEverythingWhenNoAvailableReactions(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn([]);

        $this->acl->expects($this->never())->method('getScopeForbiddenAttributeList');
        $this->acl->expects($this->never())->method('checkField');
        $this->acl->expects($this->never())->method('checkScope');
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $note = $this->createNote('note-1', Note::TYPE_POST);

        $this->preparator->prepare([$note]);

        $this->assertFalse($note->has('myReactions'));
        $this->assertFalse($note->has('reactionCounts'));
    }

    public function testEmptyNotesSkipsAllQueries(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->acl->expects($this->never())->method('getScopeForbiddenAttributeList');
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $this->preparator->prepare([]);
    }

    public function testEmptyPostIdsSkipsAllDbQueries(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->never())->method('checkScope');
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $updateNote = $this->createNote('note-update', Note::TYPE_UPDATE);
        $assignNote = $this->createNote('note-assign', Note::TYPE_ASSIGN);
        $unsavedPost = $this->createNote(null, Note::TYPE_POST);

        $this->preparator->prepare([$updateNote, $assignNote, $unsavedPost]);

        $this->assertFalse($updateNote->has('myReactions'));
        $this->assertFalse($updateNote->has('reactionCounts'));
        $this->assertFalse($unsavedPost->has('myReactions'));
        $this->assertFalse($unsavedPost->has('reactionCounts'));
    }

    public function testNotePostFieldDeniedClearsResidualAttributesAndSkipsQueries(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Note::ENTITY_TYPE)
            ->willReturn([]);

        $this->acl->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, false],
                [Note::ENTITY_TYPE, 'myReactions', Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
            ]);

        $this->acl->expects($this->never())->method('checkScope');
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('myReactions', ['Like']);
        $note->set('reactionCounts', ['Like' => 4]);

        $this->preparator->prepare([$note]);

        $this->assertFalse($note->has('myReactions'));
        $this->assertNull($note->get('myReactions'));
        $this->assertFalse($note->has('reactionCounts'));
        $this->assertNull($note->get('reactionCounts'));
    }

    public function testNotePostInForbiddenAttributesClearsResidualAttributesAndSkipsQueries(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Note::ENTITY_TYPE)
            ->willReturn([Note::FIELD_POST]);

        $this->acl->method('checkField')->willReturn(true);

        $this->acl->expects($this->never())->method('checkScope');
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('myReactions', ['Like']);
        $note->set('reactionCounts', ['Like' => 2]);

        $this->preparator->prepare([$note]);

        $this->assertFalse($note->has('myReactions'));
        $this->assertFalse($note->has('reactionCounts'));
    }

    public function testNoteMyReactionsDeniedClearsMyReactionsAndStillLoadsCounts(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Note::ENTITY_TYPE)
            ->willReturn([]);

        $this->acl->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'myReactions', Table::ACTION_READ, false],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
            ]);

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $capturedCountQuery = null;
        $this->setupVisibleUserSubQueryAndCountQuery(
            $capturedCountQuery,
            [['parentId' => 'note-1', 'type' => 'Like', 'count' => 2]],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('myReactions', ['Like']);

        $this->preparator->prepare([$note]);

        $this->assertFalse($note->has('myReactions'));
        $this->assertNull($note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 2], $note->get('reactionCounts'));
        $this->assertInstanceOf(Select::class, $capturedCountQuery);
    }

    public function testNoteMyReactionsInForbiddenAttributesClearsMyReactionsAndSkipsQuery(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Note::ENTITY_TYPE)
            ->willReturn(['myReactions']);

        $this->acl->method('checkField')->willReturn(true);

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $capturedCountQuery = null;
        $this->setupVisibleUserSubQueryAndCountQuery(
            $capturedCountQuery,
            [['parentId' => 'note-1', 'type' => 'Like', 'count' => 1]],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('myReactions', ['Like']);

        $this->preparator->prepare([$note]);

        $this->assertFalse($note->has('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
    }

    public function testNoteReactionCountsDeniedClearsCountsAndStillLoadsMyReactions(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Note::ENTITY_TYPE)
            ->willReturn([]);

        $this->acl->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'myReactions', Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, false],
            ]);

        $this->acl->expects($this->never())->method('checkScope');
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [$this->createReactionMock('note-1', 'Like')],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('reactionCounts', ['Like' => 9]);

        $this->preparator->prepare([$note]);

        $this->assertSame(['Like'], $note->get('myReactions'));
        $this->assertFalse($note->has('reactionCounts'));
        $this->assertNull($note->get('reactionCounts'));
        $this->assertSame([
            'userId' => 'user-1',
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => ['note-1'],
            'type' => ['Like'],
        ], $capturedWhere);
    }

    public function testNoteReactionCountsInForbiddenAttributesClearsCountsAndSkipsQuery(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Note::ENTITY_TYPE)
            ->willReturn(['reactionCounts']);

        $this->acl->method('checkField')->willReturn(true);

        $this->acl->expects($this->never())->method('checkScope');
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $capturedWhere = null;
        $this->setupMyReactionsRepository($capturedWhere, []);

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('reactionCounts', ['Like' => 5]);

        $this->preparator->prepare([$note]);

        $this->assertSame([], $note->get('myReactions'));
        $this->assertFalse($note->has('reactionCounts'));
    }

    public function testUserScopeReadDeniedReturnsEmptyReactionCountsWithoutQuerying(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [$this->createReactionMock('note-1', 'Like')],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('reactionCounts', ['Like' => 10]);

        $this->preparator->prepare([$note]);

        $this->assertSame(['Like'], $note->get('myReactions'));
        $this->assertEquals((object) [], $note->get('reactionCounts'));
    }

    /**
     * @return array<string, array{Throwable}>
     */
    public static function accessControlExceptionProvider(): array
    {
        return [
            'Forbidden' => [new Forbidden('Denied')],
            'BadRequest' => [new BadRequest('Invalid')],
            'NotAvailable' => [new NotAvailable('Unavailable')],
            'NotImplemented' => [new NotImplemented('Not implemented')],
            'RuntimeException' => [new RuntimeException('Failed')],
        ];
    }

    #[DataProvider('accessControlExceptionProvider')]
    public function testUserAccessControlFilterExceptionFailsClosedToEmptyCounts(Throwable $exception): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->expects($this->once())
            ->method('from')
            ->with(User::ENTITY_TYPE)
            ->willReturnSelf();
        $coreSelectBuilder->expects($this->once())
            ->method('forUser')
            ->with($this->user)
            ->willReturnSelf();
        $coreSelectBuilder->expects($this->once())
            ->method('withAccessControlFilter')
            ->willReturnSelf();
        $coreSelectBuilder->expects($this->once())
            ->method('buildQueryBuilder')
            ->willThrowException($exception);

        $this->selectBuilderFactory->expects($this->once())
            ->method('create')
            ->willReturn($coreSelectBuilder);

        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $capturedWhere = null;
        $this->setupMyReactionsRepository($capturedWhere, []);

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('reactionCounts', ['Like' => 3]);

        $this->preparator->prepare([$note]);

        $this->assertSame([], $note->get('myReactions'));
        $this->assertEquals((object) [], $note->get('reactionCounts'));
    }

    public function testUserWithoutIdSkipsMyReactionsQueryAndStillComputesCounts(): void
    {
        $userWithoutId = $this->createMock(User::class);
        $userWithoutId->method('hasId')->willReturn(false);
        $userWithoutId->expects($this->never())->method('getId');

        $preparator = new MassNotePreparator(
            $this->entityManager,
            $userWithoutId,
            $this->config,
            $this->acl,
            $this->selectBuilderFactory,
        );

        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $capturedCountQuery = null;
        $this->setupVisibleUserSubQueryAndCountQuery(
            $capturedCountQuery,
            [['parentId' => 'note-1', 'type' => 'Like', 'count' => 1]],
            $userWithoutId,
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);

        $preparator->prepare([$note]);

        $this->assertSame([], $note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
    }

    public function testNormalMappingFiltersAvailableReactionsAppliesUserSubQueryAndHandlesGenerator(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like', 'Love', 'Like', '']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [
                $this->createReactionMock('note-1', 'Like'),
                $this->createReactionMock('note-1', 'RetiredType'),
            ],
        );

        $capturedCountQuery = null;
        $this->setupVisibleUserSubQueryAndCountQuery(
            $capturedCountQuery,
            [
                ['parentId' => 'note-1', 'type' => 'Like', 'count' => '3'],
                ['parentId' => 'note-1', 'type' => 'Love', 'count' => 1],
                ['parentId' => 'note-1', 'type' => 'RetiredType', 'count' => 5],
            ],
        );

        $post1 = $this->createNote('note-1', Note::TYPE_POST);
        $post2 = $this->createNote('note-2', Note::TYPE_POST);
        $updateNote = $this->createNote('note-3', Note::TYPE_UPDATE);

        $generator = (static function () use ($post1, $post2, $updateNote): Generator {
            yield $post1;
            yield $post2;
            yield $updateNote;
        })();

        $this->preparator->prepare($generator);

        $this->assertSame([
            'userId' => 'user-1',
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => ['note-1', 'note-2'],
            'type' => ['Like', 'Love'],
        ], $capturedWhere);

        $this->assertInstanceOf(Select::class, $capturedCountQuery);
        $this->assertSame(UserReaction::ENTITY_TYPE, $capturedCountQuery->getFrom());
        $this->assertSame(['parentId', 'type'], array_map(
            static fn ($expr): string => $expr->getValue(),
            $capturedCountQuery->getGroup(),
        ));

        $whereRaw = $capturedCountQuery->getWhere()?->getRaw();
        $this->assertIsArray($whereRaw);
        $this->assertSame(Note::ENTITY_TYPE, $whereRaw['parentType'] ?? null);
        $this->assertSame(['note-1', 'note-2'], $whereRaw['parentId'] ?? null);
        $this->assertSame(['Like', 'Love'], $whereRaw['type'] ?? null);
        $this->assertArrayHasKey('userId=s', $whereRaw);
        $this->assertInstanceOf(Select::class, $whereRaw['userId=s']);
        /** @var Select $subQuery */
        $subQuery = $whereRaw['userId=s'];
        $this->assertSame(User::ENTITY_TYPE, $subQuery->getFrom());
        $this->assertSame([Attribute::ID], array_map(
            static fn ($selection): string => $selection->getExpression()->getValue(),
            $subQuery->getSelect(),
        ));
        $this->assertSame(['isActive' => true], $subQuery->getWhere()?->getRaw());

        $this->assertSame(['Like'], $post1->get('myReactions'));
        $this->assertEquals((object) ['Like' => 3, 'Love' => 1], $post1->get('reactionCounts'));
        $this->assertSame(3, $post1->get('reactionCounts')->Like);
        $this->assertSame(1, $post1->get('reactionCounts')->Love);

        $this->assertSame([], $post2->get('myReactions'));
        $this->assertEquals((object) [], $post2->get('reactionCounts'));

        $this->assertFalse($updateNote->has('myReactions'));
        $this->assertFalse($updateNote->has('reactionCounts'));
    }

    private function allowAllNoteFields(): void
    {
        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Note::ENTITY_TYPE)
            ->willReturn([]);

        $this->acl->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'myReactions', Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
            ]);
    }

    private function createNote(?string $id, string $type): Note
    {
        $note = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'type' => ['type' => 'varchar'],
                    'post' => ['type' => 'text'],
                    'myReactions' => ['type' => 'jsonArray'],
                    'reactionCounts' => ['type' => 'jsonObject'],
                ],
            ],
        );

        if ($id !== null) {
            $note->set('id', $id);
        }

        $note->setType($type);

        return $note;
    }

    private function createReactionMock(string $parentId, string $type): UserReaction
    {
        $reaction = $this->createMock(UserReaction::class);
        $reaction->method('getParent')->willReturn(LinkParent::create(Note::ENTITY_TYPE, $parentId));
        $reaction->method('getType')->willReturn($type);

        return $reaction;
    }

    /**
     * @param ?array<string, mixed> $capturedWhere
     * @param UserReaction[] $reactions
     */
    private function setupMyReactionsRepository(?array &$capturedWhere, array $reactions): void
    {
        /** @var RDBSelectBuilder<UserReaction>&MockObject $rdbSelectBuilder */
        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection($reactions, UserReaction::ENTITY_TYPE));

        /** @var RDBRepository<UserReaction>&MockObject $repository */
        $repository = $this->createMock(RDBRepository::class);
        $repository->expects($this->once())
            ->method('where')
            ->willReturnCallback(
                function (array $where) use (&$capturedWhere, $rdbSelectBuilder): RDBSelectBuilder {
                    $capturedWhere = $where;

                    return $rdbSelectBuilder;
                }
            );

        $this->entityManager->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(UserReaction::class)
            ->willReturn($repository);
    }

    /**
     * @param ?Select $capturedCountQuery
     * @param array<int, array{count: int|numeric-string, type: string, parentId: string}> $rows
     */
    private function setupVisibleUserSubQueryAndCountQuery(
        ?Select &$capturedCountQuery,
        array $rows,
        ?User $expectedUser = null,
    ): void {
        $ormBuilder = OrmSelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->where(['isActive' => true]);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->expects($this->once())
            ->method('from')
            ->with(User::ENTITY_TYPE)
            ->willReturnSelf();
        $coreSelectBuilder->expects($this->once())
            ->method('forUser')
            ->with($expectedUser ?? $this->user)
            ->willReturnSelf();
        $coreSelectBuilder->expects($this->once())
            ->method('withAccessControlFilter')
            ->willReturnSelf();
        $coreSelectBuilder->expects($this->once())
            ->method('buildQueryBuilder')
            ->willReturn($ormBuilder);

        $this->selectBuilderFactory->expects($this->once())
            ->method('create')
            ->willReturn($coreSelectBuilder);

        $statement = $this->createMock(PDOStatement::class);
        $statement->expects($this->once())
            ->method('fetchAll')
            ->willReturn($rows);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(
                function (Query $query) use (&$capturedCountQuery, $statement): PDOStatement {
                    $this->assertInstanceOf(Select::class, $query);
                    $capturedCountQuery = $query;

                    return $statement;
                }
            );

        $this->entityManager->expects($this->once())
            ->method('getQueryExecutor')
            ->willReturn($queryExecutor);
    }
}
