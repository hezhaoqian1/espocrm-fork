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
use PDO;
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
        $this->user->method('isPortal')->willReturn(false);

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

        $capturedQueries = [];
        $this->setupTwoStepReactionQueries(
            $capturedQueries,
            [
                ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-2'],
                ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-3'],
            ],
            [['id' => 'user-2'], ['id' => 'user-3']],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('myReactions', ['Like']);

        $this->preparator->prepare([$note]);

        $this->assertFalse($note->has('myReactions'));
        $this->assertNull($note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 2], $note->get('reactionCounts'));
        $this->assertCount(2, $capturedQueries);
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

        $capturedQueries = [];
        $this->setupTwoStepReactionQueries(
            $capturedQueries,
            [['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-2']],
            [['id' => 'user-2']],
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

    public function testUserScopeReadDeniedCountsOwnReactionAndExcludesOthers(): void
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

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [$this->createReactionMock('note-1', 'Like')],
        );

        $capturedQueries = [];
        $this->setupQueryExecutorSequence(
            $capturedQueries,
            [
                [
                    ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-1'],
                    ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-other'],
                ],
            ],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('reactionCounts', ['Like' => 10]);

        $this->preparator->prepare([$note]);

        $this->assertCount(1, $capturedQueries);
        $this->assertSame(['Like'], $note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
    }

    public function testZeroReactionsFastPathSkipsUserVisibilityQuery(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->never())->method('checkScope');
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $capturedWhere = null;
        $this->setupMyReactionsRepository($capturedWhere, []);

        $capturedQueries = [];
        $this->setupQueryExecutorSequence($capturedQueries, [[]]);

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $emptyIdNote = $this->createNote('', Note::TYPE_POST);

        $this->preparator->prepare([$note, $emptyIdNote]);

        $this->assertCount(1, $capturedQueries);
        $this->assertSame([], $note->get('myReactions'));
        $this->assertEquals((object) [], $note->get('reactionCounts'));
        $this->assertFalse($emptyIdNote->has('myReactions'));
        $this->assertFalse($emptyIdNote->has('reactionCounts'));
    }

    public function testPortalUserCountsSelfAndActiveSupportStaffOnly(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('hasId')->willReturn(true);
        $portalUser->method('getId')->willReturn('portal-1');
        $portalUser->method('isPortal')->willReturn(true);

        $preparator = new MassNotePreparator(
            $this->entityManager,
            $portalUser,
            $this->config,
            $this->acl,
            $this->selectBuilderFactory,
        );

        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->never())->method('checkScope');
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [$this->createReactionMock('note-1', 'Like')],
        );

        $capturedQueries = [];
        $this->setupQueryExecutorSequence(
            $capturedQueries,
            [
                [
                    ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'portal-1'],
                    ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'agent-1'],
                    ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'portal-2'],
                ],
                [
                    ['id' => 'agent-1'],
                ],
            ],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $preparator->prepare([$note]);

        $this->assertCount(2, $capturedQueries);
        $userQuery = $capturedQueries[1];
        $this->assertSame(User::ENTITY_TYPE, $userQuery->getFrom());
        $userWhere = $userQuery->getWhere()?->getRaw();
        $this->assertIsArray($userWhere);
        $this->assertSame(['agent-1', 'portal-2'], $userWhere[Attribute::ID] ?? null);
        $this->assertSame(false, $userWhere['deleted'] ?? null);
        $this->assertSame(true, $userWhere[User::ATTR_IS_ACTIVE] ?? null);
        $this->assertSame([User::TYPE_REGULAR, User::TYPE_ADMIN], $userWhere[User::ATTR_TYPE] ?? null);

        $this->assertSame(['Like'], $note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 2], $note->get('reactionCounts'));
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

        $capturedQueries = [];
        $this->setupQueryExecutorSequence(
            $capturedQueries,
            [
                [['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-2']],
            ],
        );

        $capturedWhere = null;
        $this->setupMyReactionsRepository($capturedWhere, []);

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('reactionCounts', ['Like' => 3]);

        $this->preparator->prepare([$note]);

        $this->assertCount(1, $capturedQueries);
        $this->assertSame([], $note->get('myReactions'));
        $this->assertEquals((object) [], $note->get('reactionCounts'));
    }

    public function testInternalAccessControlExceptionStillPreservesOwnReaction(): void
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
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('forUser')->willReturnSelf();
        $coreSelectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willThrowException(new RuntimeException('ACL error'));

        $this->selectBuilderFactory->expects($this->once())
            ->method('create')
            ->willReturn($coreSelectBuilder);

        $capturedQueries = [];
        $this->setupQueryExecutorSequence(
            $capturedQueries,
            [
                [
                    ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-1'],
                    ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-2'],
                ],
            ],
        );

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [$this->createReactionMock('note-1', 'Like')],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $this->preparator->prepare([$note]);

        $this->assertSame(['Like'], $note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
    }

    public function testUserWithoutIdSkipsMyReactionsQueryAndStillComputesCounts(): void
    {
        $userWithoutId = $this->createMock(User::class);
        $userWithoutId->method('hasId')->willReturn(false);
        $userWithoutId->method('isPortal')->willReturn(false);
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

        $capturedQueries = [];
        $this->setupTwoStepReactionQueries(
            $capturedQueries,
            [['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-2']],
            [['id' => 'user-2']],
            $userWithoutId,
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);

        $preparator->prepare([$note]);

        $this->assertSame([], $note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
    }

    public function testNormalMappingFiltersAvailableReactionsUsesTwoStepUserFilterAndHandlesGenerator(): void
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

        $capturedQueries = [];
        $this->setupTwoStepReactionQueries(
            $capturedQueries,
            [
                ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-1'],
                ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-2'],
                ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-3'],
                ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'user-hidden'],
                ['parentId' => 'note-1', 'type' => 'Love', 'userId' => 'user-2'],
                ['parentId' => 'note-1', 'type' => 'RetiredType', 'userId' => 'user-2'],
            ],
            [
                ['id' => 'user-2'],
                ['id' => 'user-3'],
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

        $this->assertCount(2, $capturedQueries);

        $reactionQuery = $capturedQueries[0];
        $this->assertSame(UserReaction::ENTITY_TYPE, $reactionQuery->getFrom());
        $reactionWhere = $reactionQuery->getWhere()?->getRaw();
        $this->assertIsArray($reactionWhere);
        $this->assertSame(Note::ENTITY_TYPE, $reactionWhere['parentType'] ?? null);
        $this->assertSame(['note-1', 'note-2'], $reactionWhere['parentId'] ?? null);
        $this->assertSame(['Like', 'Love'], $reactionWhere['type'] ?? null);
        $this->assertArrayNotHasKey('userId=s', $reactionWhere);

        $userQuery = $capturedQueries[1];
        $this->assertSame(User::ENTITY_TYPE, $userQuery->getFrom());
        $this->assertSame([Attribute::ID], array_map(
            static fn ($selection): string => $selection->getExpression()->getValue(),
            $userQuery->getSelect(),
        ));
        $userWhere = $userQuery->getWhere()?->getRaw();
        $this->assertIsArray($userWhere);
        $this->assertSame(['user-2', 'user-3', 'user-hidden'], $userWhere[Attribute::ID] ?? null);

        $this->assertSame(['Like'], $post1->get('myReactions'));
        $this->assertEquals((object) ['Like' => 3, 'Love' => 1], $post1->get('reactionCounts'));
        $this->assertSame(3, $post1->get('reactionCounts')->Like);
        $this->assertSame(1, $post1->get('reactionCounts')->Love);

        $this->assertSame([], $post2->get('myReactions'));
        $this->assertEquals((object) [], $post2->get('reactionCounts'));

        $this->assertFalse($updateNote->has('myReactions'));
        $this->assertFalse($updateNote->has('reactionCounts'));
    }

    public function testNumericStringUserIdsStayStringsAndNullableColumnsAreSkipped(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $capturedWhere = null;
        $this->setupMyReactionsRepository($capturedWhere, []);

        $capturedQueries = [];
        $this->setupTwoStepReactionQueries(
            $capturedQueries,
            [
                ['parentId' => 'note-1', 'type' => 'Like', 'userId' => '1'],
                ['parentId' => 'note-1', 'type' => 'Like', 'userId' => '42'],
                ['parentId' => 'note-1', 'type' => 'Like', 'userId' => null],
                ['parentId' => null, 'type' => 'Like', 'userId' => '1'],
                ['parentId' => 'note-1', 'type' => null, 'userId' => '1'],
            ],
            [
                ['id' => '1'],
                ['id' => '42'],
            ],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $this->preparator->prepare([$note]);

        $this->assertCount(2, $capturedQueries);
        $userWhere = $capturedQueries[1]->getWhere()?->getRaw();
        $this->assertIsArray($userWhere);
        $this->assertSame(['1', '42'], $userWhere[Attribute::ID] ?? null);
        $this->assertEquals((object) ['Like' => 2], $note->get('reactionCounts'));
    }

    public function testPortalUserQueryExceptionFailsClosedWhilePreservingOwnReaction(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('hasId')->willReturn(true);
        $portalUser->method('getId')->willReturn('portal-1');
        $portalUser->method('isPortal')->willReturn(true);

        $preparator = new MassNotePreparator(
            $this->entityManager,
            $portalUser,
            $this->config,
            $this->acl,
            $this->selectBuilderFactory,
        );

        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [$this->createReactionMock('note-1', 'Like')],
        );

        $reactionStmt = $this->createMock(PDOStatement::class);
        $reactionStmt->expects($this->once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                ['parentId' => 'note-1', 'type' => 'Like', 'userId' => 'portal-1'],
                ['parentId' => 'note-1', 'type' => 'Like', 'userId' => '1'],
            ]);

        $callCount = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(
                static function (Query $query) use (&$callCount, $reactionStmt): PDOStatement {
                    $callCount++;

                    if ($callCount === 1) {
                        return $reactionStmt;
                    }

                    throw new RuntimeException('DB failure');
                }
            );

        $this->entityManager->expects($this->exactly(2))
            ->method('getQueryExecutor')
            ->willReturn($queryExecutor);

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $preparator->prepare([$note]);

        $this->assertSame(['Like'], $note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
    }

    public function testInternalAndPortalChunkingOver500UsersBuildsBaseFilterOnce(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $capturedWhere = null;
        $this->setupMyReactionsRepository($capturedWhere, []);

        $reactionRows = [];
        $chunk1Visible = [];

        for ($i = 1; $i <= 501; $i++) {
            $uid = (string) $i;
            $reactionRows[] = ['parentId' => 'note-1', 'type' => 'Like', 'userId' => $uid];

            if ($i <= 500) {
                $chunk1Visible[] = ['id' => $uid];
            }
        }

        $ormBuilder = OrmSelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->where(['isActive' => true]);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->expects($this->once())->method('from')->with(User::ENTITY_TYPE)->willReturnSelf();
        $coreSelectBuilder->expects($this->once())->method('forUser')->with($this->user)->willReturnSelf();
        $coreSelectBuilder->expects($this->once())->method('withAccessControlFilter')->willReturnSelf();
        $coreSelectBuilder->expects($this->once())->method('buildQueryBuilder')->willReturn($ormBuilder);

        $this->selectBuilderFactory->expects($this->once())
            ->method('create')
            ->willReturn($coreSelectBuilder);

        $capturedQueries = [];
        $this->setupQueryExecutorSequence(
            $capturedQueries,
            [
                $reactionRows,
                $chunk1Visible,
                [['id' => '501']],
            ],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $this->preparator->prepare([$note]);

        $this->assertCount(3, $capturedQueries);
        $chunk1Where = $capturedQueries[1]->getWhere()?->getRaw();
        $chunk2Where = $capturedQueries[2]->getWhere()?->getRaw();
        $this->assertIsArray($chunk1Where);
        $this->assertIsArray($chunk2Where);
        $this->assertCount(500, $chunk1Where[Attribute::ID] ?? []);
        $this->assertSame('1', ($chunk1Where[Attribute::ID] ?? [])[0] ?? null);
        $this->assertSame(['501'], $chunk2Where[Attribute::ID] ?? null);
        $this->assertEquals((object) ['Like' => 501], $note->get('reactionCounts'));
    }

    public function testPortalChunkingOver500UsersExecutesTwoChunksWithStringIds(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('hasId')->willReturn(true);
        $portalUser->method('getId')->willReturn('portal-self');
        $portalUser->method('isPortal')->willReturn(true);

        $preparator = new MassNotePreparator(
            $this->entityManager,
            $portalUser,
            $this->config,
            $this->acl,
            $this->selectBuilderFactory,
        );

        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $capturedWhere = null;
        $this->setupMyReactionsRepository($capturedWhere, []);

        $reactionRows = [];

        for ($i = 1; $i <= 501; $i++) {
            $reactionRows[] = ['parentId' => 'note-1', 'type' => 'Like', 'userId' => (string) $i];
        }

        $capturedQueries = [];
        $this->setupQueryExecutorSequence(
            $capturedQueries,
            [
                $reactionRows,
                [['id' => '1']],
                [['id' => '501']],
            ],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $preparator->prepare([$note]);

        $this->assertCount(3, $capturedQueries);
        $chunk1Where = $capturedQueries[1]->getWhere()?->getRaw();
        $chunk2Where = $capturedQueries[2]->getWhere()?->getRaw();
        $this->assertIsArray($chunk1Where);
        $this->assertIsArray($chunk2Where);
        $this->assertCount(500, $chunk1Where[Attribute::ID] ?? []);
        $this->assertSame('1', ($chunk1Where[Attribute::ID] ?? [])[0] ?? null);
        $this->assertSame(['501'], $chunk2Where[Attribute::ID] ?? null);
        $this->assertEquals((object) ['Like' => 2], $note->get('reactionCounts'));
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
     * @param list<Select> $capturedQueries
     * @param list<array<int, array<string, mixed>>> $resultSets
     */
    private function setupQueryExecutorSequence(
        array &$capturedQueries,
        array $resultSets,
    ): void {
        $callIndex = 0;

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(count($resultSets)))
            ->method('execute')
            ->willReturnCallback(
                function (Query $query) use (&$capturedQueries, $resultSets, &$callIndex): PDOStatement {
                    $this->assertInstanceOf(Select::class, $query);
                    $capturedQueries[] = $query;

                    $statement = $this->createMock(PDOStatement::class);
                    $statement->expects($this->once())
                        ->method('fetchAll')
                        ->with(PDO::FETCH_ASSOC)
                        ->willReturn($resultSets[$callIndex] ?? []);
                    $callIndex++;

                    return $statement;
                }
            );

        $this->entityManager->expects($this->exactly(count($resultSets)))
            ->method('getQueryExecutor')
            ->willReturn($queryExecutor);
    }

    /**
     * @param list<Select> $capturedQueries
     * @param array<int, array{parentId: ?string, type: ?string, userId: ?string}> $reactionRows
     * @param array<int, array{id: string}> $visibleUserRows
     */
    private function setupTwoStepReactionQueries(
        array &$capturedQueries,
        array $reactionRows,
        array $visibleUserRows,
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

        $this->setupQueryExecutorSequence($capturedQueries, [$reactionRows, $visibleUserRows]);
    }
}
