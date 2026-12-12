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
use Espo\Core\Acl\Permission;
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
use TypeError;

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

        $this->allowMultiUserReadScope();

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $capturedQueries = [];
        $this->setupHybridReactionQueries(
            $capturedQueries,
            [['userId' => 'user-2'], ['userId' => 'user-3']],
            [['id' => 'user-2'], ['id' => 'user-3']],
            [['parentId' => 'note-1', 'type' => 'Like', 'count' => '2']],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('myReactions', ['Like']);

        $this->preparator->prepare([$note]);

        $this->assertFalse($note->has('myReactions'));
        $this->assertNull($note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 2], $note->get('reactionCounts'));
        $this->assertCount(3, $capturedQueries);
        $this->assertDistinctUserIdsQuery($capturedQueries[0], ['note-1'], ['Like']);
        $this->assertAggregatedCountQuery($capturedQueries[2], ['note-1'], ['Like'], ['user-2', 'user-3']);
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

        $this->allowMultiUserReadScope();

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $capturedQueries = [];
        $this->setupHybridReactionQueries(
            $capturedQueries,
            [['userId' => 'user-2']],
            [['id' => 'user-2']],
            [['parentId' => 'note-1', 'type' => 'Like', 'count' => '1']],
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

    public function testUserScopeReadDeniedUsesSelfOnlyAggregatedSqlWithZeroUserQueries(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $this->acl->expects($this->never())->method('getLevel');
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
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
    }

    public function testUserScopeReadDeniedWithoutIdSkipsReactionCountQuery(): void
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
            ->willReturn(false);

        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('reactionCounts', ['Like' => 4]);

        $preparator->prepare([$note]);

        $this->assertSame([], $note->get('myReactions'));
        $this->assertEquals((object) [], $note->get('reactionCounts'));
    }

    public function testUserScopeReadOwnWithoutPortalPermissionUsesSelfOnlyAggregatedSqlWithZeroUserQueries(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $this->acl->expects($this->once())
            ->method('getLevel')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(Table::LEVEL_OWN);

        $this->acl->expects($this->once())
            ->method('getPermissionLevel')
            ->with(Permission::PORTAL)
            ->willReturn(Table::LEVEL_NO);

        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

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

    public function testUserScopeReadOwnWithPortalPermissionUsesMultiUserHybridPath(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $this->acl->expects($this->once())
            ->method('getLevel')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(Table::LEVEL_OWN);

        $this->acl->expects($this->once())
            ->method('getPermissionLevel')
            ->with(Permission::PORTAL)
            ->willReturn(Table::LEVEL_YES);

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [$this->createReactionMock('note-1', 'Like')],
        );

        $capturedQueries = [];
        $this->setupHybridReactionQueries(
            $capturedQueries,
            [['userId' => 'user-1'], ['userId' => 'portal-2'], ['userId' => 'staff-other']],
            [['id' => 'portal-2']],
            [['parentId' => 'note-1', 'type' => 'Like', 'count' => '2']],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $this->preparator->prepare([$note]);

        $this->assertCount(3, $capturedQueries);
        $this->assertDistinctUserIdsQuery($capturedQueries[0], ['note-1'], ['Like']);
        $this->assertSame(User::ENTITY_TYPE, $capturedQueries[1]->getFrom());
        $this->assertAggregatedCountQuery($capturedQueries[2], ['note-1'], ['Like'], ['user-1', 'portal-2']);
        $this->assertSame(['Like'], $note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 2], $note->get('reactionCounts'));
    }

    public function testPortalUserUsesSelfOnlyAggregatedSqlWithZeroUserQueries(): void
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
        $this->acl->expects($this->never())->method('getLevel');
        $this->acl->expects($this->never())->method('getPermissionLevel');
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [$this->createReactionMock('note-1', 'Like')],
        );

        $noteWithSelf = $this->createNote('note-1', Note::TYPE_POST);
        $noteOthersOnly = $this->createNote('note-2', Note::TYPE_POST);
        $preparator->prepare([$noteWithSelf, $noteOthersOnly]);

        $this->assertSame(['Like'], $noteWithSelf->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $noteWithSelf->get('reactionCounts'));
        $this->assertSame([], $noteOthersOnly->get('myReactions'));
        $this->assertEquals((object) [], $noteOthersOnly->get('reactionCounts'));
    }

    public function testPortalUserWithoutIdSkipsAllReactionQueries(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('hasId')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->expects($this->never())->method('getId');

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
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $preparator->prepare([$note]);

        $this->assertSame([], $note->get('myReactions'));
        $this->assertEquals((object) [], $note->get('reactionCounts'));
    }

    public function testZeroReactionsFastPathSkipsUserVisibilityAndAggregationQueries(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();
        $this->allowMultiUserReadScope();

        $this->selectBuilderFactory->expects($this->never())->method('create');

        $capturedWhere = null;
        $this->setupMyReactionsRepository($capturedWhere, []);

        $capturedQueries = [];
        $this->setupQueryExecutorSequence($capturedQueries, [[]]);

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $emptyIdNote = $this->createNote('', Note::TYPE_POST);

        $this->preparator->prepare([$note, $emptyIdNote]);

        $this->assertCount(1, $capturedQueries);
        $this->assertDistinctUserIdsQuery($capturedQueries[0], ['note-1'], ['Like']);
        $this->assertSame([], $note->get('myReactions'));
        $this->assertEquals((object) [], $note->get('reactionCounts'));
        $this->assertFalse($emptyIdNote->has('myReactions'));
        $this->assertFalse($emptyIdNote->has('reactionCounts'));
    }

    public function testOnlyCurrentUserReactedInMultiUserScopeSkipsUserTableQuery(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();
        $this->allowMultiUserReadScope();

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
                [['userId' => 'user-1']],
                [['parentId' => 'note-1', 'type' => 'Like', 'count' => '1']],
            ],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $this->preparator->prepare([$note]);

        $this->assertCount(2, $capturedQueries);
        $this->assertDistinctUserIdsQuery($capturedQueries[0], ['note-1'], ['Like']);
        $this->assertAggregatedCountQuery($capturedQueries[1], ['note-1'], ['Like'], ['user-1']);
        $this->assertSame(['Like'], $note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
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
        $this->allowMultiUserReadScope();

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
                [['userId' => 'user-2']],
            ],
        );

        $capturedWhere = null;
        $this->setupMyReactionsRepository($capturedWhere, []);

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('reactionCounts', ['Like' => 3]);

        $this->preparator->prepare([$note]);

        $this->assertCount(1, $capturedQueries);
        $this->assertDistinctUserIdsQuery($capturedQueries[0], ['note-1'], ['Like']);
        $this->assertSame([], $note->get('myReactions'));
        $this->assertEquals((object) [], $note->get('reactionCounts'));
    }

    public function testInternalAccessControlExceptionStillPreservesOwnReaction(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();
        $this->allowMultiUserReadScope();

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
                    ['userId' => 'user-1'],
                    ['userId' => 'user-2'],
                ],
                [
                    ['parentId' => 'note-1', 'type' => 'Like', 'count' => '1'],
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

        $this->assertCount(2, $capturedQueries);
        $this->assertDistinctUserIdsQuery($capturedQueries[0], ['note-1'], ['Like']);
        $this->assertAggregatedCountQuery($capturedQueries[1], ['note-1'], ['Like'], ['user-1']);
        $this->assertSame(['Like'], $note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
    }

    public function testAclCheckScopeExceptionFailsClosedToSelfOnlyFastPath(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willThrowException(new NotImplemented('Not implemented'));

        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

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

    public function testUserVisibilityQueryExecutionExceptionFailsClosedWhilePreservingOwnReaction(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();
        $this->allowMultiUserReadScope();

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

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [$this->createReactionMock('note-1', 'Like')],
        );

        $distinctStmt = $this->createMock(PDOStatement::class);
        $distinctStmt->expects($this->once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                ['userId' => 'user-1'],
                ['userId' => '1'],
            ]);

        $aggregateStmt = $this->createMock(PDOStatement::class);
        $aggregateStmt->expects($this->once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                ['parentId' => 'note-1', 'type' => 'Like', 'count' => '1'],
            ]);

        $capturedQueries = [];
        $callCount = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(
                function (Query $query) use (&$callCount, &$capturedQueries, $distinctStmt, $aggregateStmt): PDOStatement {
                    $this->assertInstanceOf(Select::class, $query);
                    $capturedQueries[] = $query;
                    $callCount++;

                    if ($callCount === 1) {
                        return $distinctStmt;
                    }

                    if ($callCount === 2) {
                        throw new RuntimeException('DB failure');
                    }

                    return $aggregateStmt;
                }
            );

        $this->entityManager->expects($this->exactly(3))
            ->method('getQueryExecutor')
            ->willReturn($queryExecutor);

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $this->preparator->prepare([$note]);

        $this->assertCount(3, $capturedQueries);
        $this->assertDistinctUserIdsQuery($capturedQueries[0], ['note-1'], ['Like']);
        $this->assertSame(User::ENTITY_TYPE, $capturedQueries[1]->getFrom());
        $this->assertAggregatedCountQuery($capturedQueries[2], ['note-1'], ['Like'], ['user-1']);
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
        $this->allowMultiUserReadScope();

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $capturedQueries = [];
        $this->setupHybridReactionQueries(
            $capturedQueries,
            [['userId' => 'user-2']],
            [['id' => 'user-2']],
            [['parentId' => 'note-1', 'type' => 'Like', 'count' => '1']],
            $userWithoutId,
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);

        $preparator->prepare([$note]);

        $this->assertCount(3, $capturedQueries);
        $this->assertDistinctUserIdsQuery($capturedQueries[0], ['note-1'], ['Like']);
        $this->assertAggregatedCountQuery($capturedQueries[2], ['note-1'], ['Like'], ['user-2']);
        $this->assertSame([], $note->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
    }

    public function testNormalMappingFiltersAvailableReactionsUsesDistinctAndGroupByAndHandlesGenerator(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like', 'Love', 'Like', '']);

        $this->allowAllNoteFields();
        $this->allowMultiUserReadScope();

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [
                $this->createReactionMock('note-1', 'Like'),
                $this->createReactionMock('note-1', 'RetiredType'),
            ],
        );

        $capturedQueries = [];
        $this->setupHybridReactionQueries(
            $capturedQueries,
            [
                ['userId' => 'user-1'],
                ['userId' => 'user-2'],
                ['userId' => 'user-3'],
                ['userId' => 'user-hidden'],
            ],
            [
                ['id' => 'user-2'],
                ['id' => 'user-3'],
            ],
            [
                ['parentId' => 'note-1', 'type' => 'Like', 'count' => '3'],
                ['parentId' => 'note-1', 'type' => 'Love', 'count' => 1],
                ['parentId' => 'note-1', 'type' => 'RetiredType', 'count' => '4'],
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

        $this->assertCount(3, $capturedQueries);

        $this->assertDistinctUserIdsQuery($capturedQueries[0], ['note-1', 'note-2'], ['Like', 'Love']);

        $userQuery = $capturedQueries[1];
        $this->assertSame(User::ENTITY_TYPE, $userQuery->getFrom());
        $this->assertSame([Attribute::ID], array_map(
            static fn ($selection): string => $selection->getExpression()->getValue(),
            $userQuery->getSelect(),
        ));
        $userWhere = $userQuery->getWhere()?->getRaw();
        $this->assertIsArray($userWhere);
        $this->assertSame(['user-2', 'user-3', 'user-hidden'], $userWhere[Attribute::ID] ?? null);

        $this->assertAggregatedCountQuery(
            $capturedQueries[2],
            ['note-1', 'note-2'],
            ['Like', 'Love'],
            ['user-1', 'user-2', 'user-3'],
        );

        $this->assertSame(['Like'], $post1->get('myReactions'));
        $this->assertEquals((object) ['Like' => 3, 'Love' => 1], $post1->get('reactionCounts'));
        $this->assertSame(3, $post1->get('reactionCounts')->Like);
        $this->assertSame(1, $post1->get('reactionCounts')->Love);

        $this->assertSame([], $post2->get('myReactions'));
        $this->assertEquals((object) [], $post2->get('reactionCounts'));

        $this->assertFalse($updateNote->has('myReactions'));
        $this->assertFalse($updateNote->has('reactionCounts'));
    }

    public function testNumericStringUserIdsStayStringsAndNullableRowsAreSkipped(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();
        $this->allowMultiUserReadScope();

        $capturedWhere = null;
        $this->setupMyReactionsRepository($capturedWhere, []);

        $capturedQueries = [];
        $this->setupHybridReactionQueries(
            $capturedQueries,
            [
                ['userId' => '1'],
                ['userId' => '42'],
                ['userId' => null],
                ['userId' => ''],
            ],
            [
                ['id' => '1'],
                ['id' => '42'],
            ],
            [
                ['parentId' => 'note-1', 'type' => 'Like', 'count' => '2'],
                ['parentId' => null, 'type' => 'Like', 'count' => '5'],
                ['parentId' => 'note-1', 'type' => null, 'count' => '5'],
                ['parentId' => 'note-1', 'type' => 'Like', 'count' => null],
                ['parentId' => 'note-1', 'type' => 'Like', 'count' => '0'],
            ],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $this->preparator->prepare([$note]);

        $this->assertCount(3, $capturedQueries);

        $userWhere = $capturedQueries[1]->getWhere()?->getRaw();
        $this->assertIsArray($userWhere);
        $this->assertSame(['1', '42'], $userWhere[Attribute::ID] ?? null);

        $this->assertAggregatedCountQuery($capturedQueries[2], ['note-1'], ['Like'], ['1', '42']);
        $this->assertEquals((object) ['Like' => 2], $note->get('reactionCounts'));
    }

    public function testChunkingOver500UsersBuildsBaseFilterOnceAndSumsAggregatedCountsAcrossChunks(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();
        $this->allowMultiUserReadScope();

        $capturedWhere = null;
        $this->setupMyReactionsRepository($capturedWhere, []);

        $distinctUserRows = [];
        $chunk1Visible = [];

        for ($i = 1; $i <= 501; $i++) {
            $uid = (string) $i;
            $distinctUserRows[] = ['userId' => $uid];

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
                $distinctUserRows,
                $chunk1Visible,
                [['id' => '501']],
                [['parentId' => 'note-1', 'type' => 'Like', 'count' => '500']],
                [['parentId' => 'note-1', 'type' => 'Like', 'count' => '1']],
            ],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $this->preparator->prepare([$note]);

        $this->assertCount(5, $capturedQueries);
        $this->assertDistinctUserIdsQuery($capturedQueries[0], ['note-1'], ['Like']);

        $userChunk1Where = $capturedQueries[1]->getWhere()?->getRaw();
        $userChunk2Where = $capturedQueries[2]->getWhere()?->getRaw();
        $this->assertIsArray($userChunk1Where);
        $this->assertIsArray($userChunk2Where);
        $this->assertCount(500, $userChunk1Where[Attribute::ID] ?? []);
        $this->assertSame('1', ($userChunk1Where[Attribute::ID] ?? [])[0] ?? null);
        $this->assertSame(['501'], $userChunk2Where[Attribute::ID] ?? null);

        $aggChunk1Where = $capturedQueries[3]->getWhere()?->getRaw();
        $aggChunk2Where = $capturedQueries[4]->getWhere()?->getRaw();
        $this->assertIsArray($aggChunk1Where);
        $this->assertIsArray($aggChunk2Where);
        $this->assertCount(500, $aggChunk1Where['userId'] ?? []);
        $this->assertSame('1', ($aggChunk1Where['userId'] ?? [])[0] ?? null);
        $this->assertSame(['501'], $aggChunk2Where['userId'] ?? null);
        $this->assertSame(
            ['parentId', 'type'],
            array_map(static fn ($expr): string => $expr->getValue(), $capturedQueries[3]->getGroup()),
        );
        $this->assertSame(
            ['parentId', 'type'],
            array_map(static fn ($expr): string => $expr->getValue(), $capturedQueries[4]->getGroup()),
        );

        $this->assertEquals((object) ['Like' => 501], $note->get('reactionCounts'));
    }

    public function testSelfOnlyPortalAndNoUserReadReuseMyReactionsWithZeroExecutorQueries(): void
    {
        // 1. Portal user with both myReactions and reactionCounts allowed: 0 QueryExecutor calls.
        $portalUser = $this->createMock(User::class);
        $portalUser->method('hasId')->willReturn(true);
        $portalUser->method('getId')->willReturn('portal-1');
        $portalUser->method('isPortal')->willReturn(true);

        $portalPreparator = new MassNotePreparator(
            $this->entityManager,
            $portalUser,
            $this->config,
            $this->acl,
            $this->selectBuilderFactory,
        );

        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like', 'Love']);

        $this->allowAllNoteFields();
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        /** @var RDBSelectBuilder<UserReaction>&MockObject $rdbSelectBuilder1 */
        $rdbSelectBuilder1 = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder1->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([
                $this->createReactionMock('note-1', 'Like'),
                $this->createReactionMock('note-1', 'Love'),
            ], UserReaction::ENTITY_TYPE));

        /** @var RDBSelectBuilder<UserReaction>&MockObject $rdbSelectBuilder2 */
        $rdbSelectBuilder2 = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder2->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([
                $this->createReactionMock('note-3', 'Like'),
            ], UserReaction::ENTITY_TYPE));

        /** @var RDBRepository<UserReaction>&MockObject $repository */
        $repository = $this->createMock(RDBRepository::class);
        $repository->expects($this->exactly(2))
            ->method('where')
            ->willReturnOnConsecutiveCalls($rdbSelectBuilder1, $rdbSelectBuilder2);

        $this->entityManager->expects($this->exactly(2))
            ->method('getRDBRepositoryByClass')
            ->with(UserReaction::class)
            ->willReturn($repository);

        $note1 = $this->createNote('note-1', Note::TYPE_POST);
        $note2 = $this->createNote('note-2', Note::TYPE_POST);

        $portalPreparator->prepare([$note1, $note2]);

        $this->assertSame(['Like', 'Love'], $note1->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1, 'Love' => 1], $note1->get('reactionCounts'));
        $this->assertSame([], $note2->get('myReactions'));
        $this->assertEquals((object) [], $note2->get('reactionCounts'));

        // 2. Internal user with User.read = no and both fields allowed: 0 QueryExecutor calls.
        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $note3 = $this->createNote('note-3', Note::TYPE_POST);
        $this->preparator->prepare([$note3]);

        $this->assertSame(['Like'], $note3->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note3->get('reactionCounts'));
    }

    public function testSelfOnlyUserWithMyReactionsForbiddenStillComputesCountsViaSingleSql(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('hasId')->willReturn(true);
        $portalUser->method('getId')->willReturn('portal-1');
        $portalUser->method('isPortal')->willReturn(true);

        $portalPreparator = new MassNotePreparator(
            $this->entityManager,
            $portalUser,
            $this->config,
            $this->acl,
            $this->selectBuilderFactory,
        );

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

        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $capturedQueries = [];
        $this->setupQueryExecutorSequence(
            $capturedQueries,
            [
                [['parentId' => 'note-1', 'type' => 'Like', 'count' => '1']],
            ],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('myReactions', ['Like']);

        $portalPreparator->prepare([$note]);

        $this->assertCount(1, $capturedQueries);
        $this->assertAggregatedCountQuery($capturedQueries[0], ['note-1'], ['Like'], 'portal-1');
        $this->assertFalse($note->has('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
    }

    public function testNoUserReadWithMyReactionsForbiddenStillComputesCountsViaSingleSql(): void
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
            ->willReturn(false);

        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $capturedQueries = [];
        $this->setupQueryExecutorSequence(
            $capturedQueries,
            [
                [['parentId' => 'note-1', 'type' => 'Like', 'count' => '1']],
            ],
        );

        $note = $this->createNote('note-1', Note::TYPE_POST);
        $note->set('myReactions', ['Like']);

        $this->preparator->prepare([$note]);

        $this->assertCount(1, $capturedQueries);
        $this->assertAggregatedCountQuery($capturedQueries[0], ['note-1'], ['Like'], 'user-1');
        $this->assertFalse($note->has('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $note->get('reactionCounts'));
    }

    public function testPrepareMyReactionsSkipsAbnormalReactionWithNullParentWithoutTypeError(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like', 'Love']);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Note::ENTITY_TYPE)
            ->willReturn([]);

        $this->acl->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'myReactions', Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, false],
            ]);

        // Abnormal mock simulating UserReaction::getParent() failing when parent value object is null.
        $nullParentMock = $this->createMock(UserReaction::class);
        $nullParentMock->method('get')->willReturn(null);
        $nullParentMock->method('getParent')->willThrowException(new TypeError('Return value must be of type LinkParent, null returned'));
        $nullParentMock->method('getType')->willReturn('Like');

        // Real UserReaction entity with missing parentId/parentType.
        $realNullParent = new UserReaction(
            UserReaction::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'parentId' => ['type' => 'foreignId'],
                    'parentType' => ['type' => 'varchar'],
                    'type' => ['type' => 'varchar'],
                ],
            ],
        );
        $realNullParent->set('type', 'Like');

        // Real UserReaction entity with valid parentId and type.
        $realValid = new UserReaction(
            UserReaction::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'parentId' => ['type' => 'foreignId'],
                    'parentType' => ['type' => 'varchar'],
                    'type' => ['type' => 'varchar'],
                ],
            ],
        );
        $realValid->set('parentId', 'note-2');
        $realValid->set('type', 'Love');

        $capturedWhere = null;
        $this->setupMyReactionsRepository(
            $capturedWhere,
            [
                $nullParentMock,
                $realNullParent,
                $this->createReactionMock('note-1', 'Like'),
                $realValid,
            ],
        );

        $note1 = $this->createNote('note-1', Note::TYPE_POST);
        $note2 = $this->createNote('note-2', Note::TYPE_POST);
        $note3 = $this->createNote('note-3', Note::TYPE_POST);

        $this->preparator->prepare([$note1, $note2, $note3]);

        $this->assertSame(['Like'], $note1->get('myReactions'));
        $this->assertSame(['Love'], $note2->get('myReactions'));
        $this->assertSame([], $note3->get('myReactions'));
    }

    public function testLargeNoteIdSetOver500IsChunkedAcrossMyReactionsAndCountsQueries(): void
    {
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);

        $this->allowAllNoteFields();
        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $notes = [];
        for ($i = 1; $i <= 501; $i++) {
            $notes[] = $this->createNote('note-' . $i, Note::TYPE_POST);
        }

        $capturedChunks = [];
        $callIndex = 0;

        /** @var RDBSelectBuilder<UserReaction>&MockObject $builder1 */
        $builder1 = $this->createMock(RDBSelectBuilder::class);
        $builder1->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$this->createReactionMock('note-1', 'Like')], UserReaction::ENTITY_TYPE));

        /** @var RDBSelectBuilder<UserReaction>&MockObject $builder2 */
        $builder2 = $this->createMock(RDBSelectBuilder::class);
        $builder2->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$this->createReactionMock('note-501', 'Like')], UserReaction::ENTITY_TYPE));

        /** @var RDBRepository<UserReaction>&MockObject $repository */
        $repository = $this->createMock(RDBRepository::class);
        $repository->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(
                function (array $where) use (&$capturedChunks, &$callIndex, $builder1, $builder2): RDBSelectBuilder {
                    $capturedChunks[] = $where['parentId'] ?? [];
                    $callIndex++;

                    return $callIndex === 1 ? $builder1 : $builder2;
                }
            );

        $this->entityManager->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(UserReaction::class)
            ->willReturn($repository);

        $this->preparator->prepare($notes);

        $this->assertCount(2, $capturedChunks);
        $this->assertCount(500, $capturedChunks[0]);
        $this->assertSame('note-1', $capturedChunks[0][0]);
        $this->assertSame(['note-501'], $capturedChunks[1]);
        $this->assertSame(['Like'], $notes[0]->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $notes[0]->get('reactionCounts'));
        $this->assertSame([], $notes[1]->get('myReactions'));
        $this->assertEquals((object) [], $notes[1]->get('reactionCounts'));
        $this->assertSame(['Like'], $notes[500]->get('myReactions'));
        $this->assertEquals((object) ['Like' => 1], $notes[500]->get('reactionCounts'));
    }

    public function testLargeNoteIdSetOver500IsChunkedInMultiUserReactionCountsQueries(): void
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

        $this->allowMultiUserReadScope();
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $notes = [];
        for ($i = 1; $i <= 501; $i++) {
            $notes[] = $this->createNote('note-' . $i, Note::TYPE_POST);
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
                [['userId' => 'user-2']],
                [['userId' => 'user-3']],
                [['id' => 'user-2'], ['id' => 'user-3']],
                [['parentId' => 'note-1', 'type' => 'Like', 'count' => '2']],
                [['parentId' => 'note-501', 'type' => 'Like', 'count' => '1']],
            ],
        );

        $this->preparator->prepare($notes);

        $this->assertCount(5, $capturedQueries);

        $distinct1Where = $capturedQueries[0]->getWhere()?->getRaw();
        $distinct2Where = $capturedQueries[1]->getWhere()?->getRaw();
        $this->assertIsArray($distinct1Where);
        $this->assertIsArray($distinct2Where);
        $this->assertCount(500, $distinct1Where['parentId'] ?? []);
        $this->assertSame(['note-501'], $distinct2Where['parentId'] ?? null);

        $agg1Where = $capturedQueries[3]->getWhere()?->getRaw();
        $agg2Where = $capturedQueries[4]->getWhere()?->getRaw();
        $this->assertIsArray($agg1Where);
        $this->assertIsArray($agg2Where);
        $this->assertCount(500, $agg1Where['parentId'] ?? []);
        $this->assertSame(['note-501'], $agg2Where['parentId'] ?? null);

        $this->assertEquals((object) ['Like' => 2], $notes[0]->get('reactionCounts'));
        $this->assertEquals((object) [], $notes[1]->get('reactionCounts'));
        $this->assertEquals((object) ['Like' => 1], $notes[500]->get('reactionCounts'));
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

    private function allowMultiUserReadScope(string $level = Table::LEVEL_TEAM): void
    {
        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $this->acl->expects($this->once())
            ->method('getLevel')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn($level);
    }

    /**
     * @param string[] $expectedParentIds
     * @param string[] $expectedTypes
     */
    private function assertDistinctUserIdsQuery(
        Select $query,
        array $expectedParentIds,
        array $expectedTypes,
    ): void {
        $this->assertSame(UserReaction::ENTITY_TYPE, $query->getFrom());
        $this->assertTrue($query->isDistinct());
        $this->assertSame(
            ['userId'],
            array_map(static fn ($selection): string => $selection->getExpression()->getValue(), $query->getSelect()),
        );
        $this->assertSame([], $query->getGroup());

        $where = $query->getWhere()?->getRaw();
        $this->assertIsArray($where);
        $this->assertSame(Note::ENTITY_TYPE, $where['parentType'] ?? null);
        $this->assertSame($expectedParentIds, $where['parentId'] ?? null);
        $this->assertSame($expectedTypes, $where['type'] ?? null);
        $this->assertArrayNotHasKey('userId', $where);
        $this->assertArrayNotHasKey('userId=s', $where);
    }

    /**
     * @param string[] $expectedParentIds
     * @param string[] $expectedTypes
     * @param string|list<string> $expectedUserId
     */
    private function assertAggregatedCountQuery(
        Select $query,
        array $expectedParentIds,
        array $expectedTypes,
        string|array $expectedUserId,
    ): void {
        $this->assertSame(UserReaction::ENTITY_TYPE, $query->getFrom());
        $this->assertFalse($query->isDistinct());

        $selects = $query->getSelect();
        $this->assertCount(3, $selects);
        $this->assertSame('COUNT:(id)', $selects[0]->getExpression()->getValue());
        $this->assertSame('count', $selects[0]->getAlias());
        $this->assertSame('parentId', $selects[1]->getExpression()->getValue());
        $this->assertSame('type', $selects[2]->getExpression()->getValue());

        $this->assertSame(
            ['parentId', 'type'],
            array_map(static fn ($expr): string => $expr->getValue(), $query->getGroup()),
        );

        $where = $query->getWhere()?->getRaw();
        $this->assertIsArray($where);
        $this->assertSame(Note::ENTITY_TYPE, $where['parentType'] ?? null);
        $this->assertSame($expectedParentIds, $where['parentId'] ?? null);
        $this->assertSame($expectedTypes, $where['type'] ?? null);
        $this->assertSame($expectedUserId, $where['userId'] ?? null);
        $this->assertArrayNotHasKey('userId=s', $where);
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
     * @param array<int, array{userId: ?string}> $distinctUserRows
     * @param array<int, array{id: string}> $visibleUserRows
     * @param array<int, array{parentId: ?string, type: ?string, count: int|string|null}> $aggregatedCountRows
     */
    private function setupHybridReactionQueries(
        array &$capturedQueries,
        array $distinctUserRows,
        array $visibleUserRows,
        array $aggregatedCountRows,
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

        $this->setupQueryExecutorSequence(
            $capturedQueries,
            [$distinctUserRows, $visibleUserRows, $aggregatedCountRows],
        );
    }
}
