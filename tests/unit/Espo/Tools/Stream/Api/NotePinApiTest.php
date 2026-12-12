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

namespace tests\unit\Espo\Tools\Stream\Api;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\Tools\Stream\Api\DeleteNotePin;
use Espo\Tools\Stream\Api\PostNotePin;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class NotePinApiTest extends TestCase
{
    /** @var Config&MockObject */
    private Config $config;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var Acl&MockObject */
    private Acl $acl;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var User&MockObject */
    private User $user;
    /** @var RDBRepository<Note>&MockObject */
    private RDBRepository $noteRepository;
    /** @var RDBRepository<Entity>&MockObject */
    private RDBRepository $parentRepository;
    private PostNotePin $postAction;
    private DeleteNotePin $deleteAction;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->user = $this->createMock(User::class);
        /** @var RDBRepository<Note>&MockObject $noteRepository */
        $noteRepository = $this->createMock(RDBRepository::class);
        $this->noteRepository = $noteRepository;
        /** @var RDBRepository<Entity>&MockObject $parentRepository */
        $parentRepository = $this->createMock(RDBRepository::class);
        $this->parentRepository = $parentRepository;

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(Note::class)
            ->willReturn($this->noteRepository);

        $this->postAction = new PostNotePin(
            $this->config,
            $this->entityManager,
            $this->acl,
            $this->metadata,
            $this->user,
        );

        $this->deleteAction = new DeleteNotePin(
            $this->entityManager,
            $this->acl,
            $this->metadata,
            $this->user,
        );
    }

    public function testPostThrowsBadRequestWhenIdMissing(): void
    {
        $this->expectException(BadRequest::class);

        $this->postAction->process($this->createRequest(null));
    }

    public function testDeleteThrowsBadRequestWhenIdMissing(): void
    {
        $this->expectException(BadRequest::class);

        $this->deleteAction->process($this->createRequest(null));
    }

    public function testPostThrowsNotFoundWhenNoteMissing(): void
    {
        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->expects($this->once())
            ->method('getById')
            ->with('note-missing')
            ->willReturn(null);

        $this->expectException(NotFound::class);

        $this->postAction->process($this->createRequest('note-missing'));
    }

    public function testDeleteThrowsNotFoundWhenNoteMissing(): void
    {
        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->expects($this->once())
            ->method('getById')
            ->with('note-missing')
            ->willReturn(null);

        $this->expectException(NotFound::class);

        $this->deleteAction->process($this->createRequest('note-missing'));
    }

    public function testPostThrowsForbiddenWhenNoteNotReadable(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1');
        $this->allowValidParentType('Account');

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->expects($this->once())
            ->method('checkEntityRead')
            ->with($note)
            ->willReturn(false);

        $this->expectException(Forbidden::class);

        $this->postAction->process($this->createRequest('note-1'));
    }

    public function testDeleteThrowsForbiddenWhenNoteNotReadable(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1', isPinned: true);
        $this->allowValidParentType('Account');

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->expects($this->once())
            ->method('checkEntityRead')
            ->with($note)
            ->willReturn(false);

        $this->expectException(Forbidden::class);

        $this->deleteAction->process($this->createRequest('note-1'));
    }

    public function testPostThrowsForbiddenForNonPinnableNoteType(): void
    {
        $note = $this->createNote(Note::TYPE_UPDATE, 'Account', 'acc-1');
        $this->allowValidParentType('Account');

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Cannot pin note.');

        $this->postAction->process($this->createRequest('note-1'));
    }

    public function testPostThrowsForbiddenWhenNoParent(): void
    {
        $note = $this->createNote(Note::TYPE_POST, null, null);

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent.');

        $this->postAction->process($this->createRequest('note-1'));
    }

    public function testDeleteThrowsForbiddenWhenNoParent(): void
    {
        $note = $this->createNote(Note::TYPE_POST, null, null, isPinned: true);

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent.');

        $this->deleteAction->process($this->createRequest('note-1'));
    }

    public function testPostThrowsForbiddenWhenParentScopeHasNoStream(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Document', 'doc-1');

        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->metadata->method('get')->with(['scopes', 'Document', 'stream'])->willReturn(false);

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent stream.');

        $this->postAction->process($this->createRequest('note-1'));
    }

    public function testDeleteThrowsForbiddenWhenParentScopeHasNoStream(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Document', 'doc-1', isPinned: true);

        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->metadata->method('get')->with(['scopes', 'Document', 'stream'])->willReturn(false);

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent stream.');

        $this->deleteAction->process($this->createRequest('note-1'));
    }

    public function testPostBlocksNonStreamParentBeforeReadCheckForNonAdmin(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Settings', '1');

        $this->user->method('isEffectiveAdmin')->willReturn(false);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->metadata->method('get')->with(['scopes', 'Settings', 'stream'])->willReturn(null);

        $this->acl->expects($this->never())->method('checkEntityRead');
        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No read access.');

        $this->postAction->process($this->createRequest('note-1'));
    }

    public function testPostThrowsForbiddenWithoutCrashWhenParentRepositoryMissing(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'DeletedCustomEntity', 'id-1');

        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->metadata->method('get')->with(['scopes', 'DeletedCustomEntity', 'stream'])->willReturn(true);

        $this->entityManager->expects($this->once())
            ->method('hasRepository')
            ->with('DeletedCustomEntity')
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Parent not found.');

        $this->postAction->process($this->createRequest('note-1'));
    }

    public function testDeleteThrowsForbiddenWithoutCrashWhenParentRepositoryMissing(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'DeletedCustomEntity', 'id-1', isPinned: true);

        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->metadata->method('get')->with(['scopes', 'DeletedCustomEntity', 'stream'])->willReturn(true);

        $this->entityManager->expects($this->once())
            ->method('hasRepository')
            ->with('DeletedCustomEntity')
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Parent not found.');

        $this->deleteAction->process($this->createRequest('note-1'));
    }

    public function testPostThrowsForbiddenWithoutCrashWhenParentRepositoryIsNotRdb(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Preferences', 'user-1');

        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->metadata->method('get')->with(['scopes', 'Preferences', 'stream'])->willReturn(true);

        /** @var Repository<Entity>&MockObject $nonRdbRepository */
        $nonRdbRepository = $this->createMock(Repository::class);

        $this->entityManager->expects($this->once())
            ->method('hasRepository')
            ->with('Preferences')
            ->willReturn(true);

        $this->entityManager->expects($this->once())
            ->method('getRepository')
            ->with('Preferences')
            ->willReturn($nonRdbRepository);

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Parent not found.');

        $this->postAction->process($this->createRequest('note-1'));
    }

    public function testDeleteThrowsForbiddenWithoutCrashWhenParentRepositoryIsNotRdb(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Preferences', 'user-1', isPinned: true);

        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->metadata->method('get')->with(['scopes', 'Preferences', 'stream'])->willReturn(true);

        /** @var Repository<Entity>&MockObject $nonRdbRepository */
        $nonRdbRepository = $this->createMock(Repository::class);

        $this->entityManager->expects($this->once())
            ->method('hasRepository')
            ->with('Preferences')
            ->willReturn(true);

        $this->entityManager->expects($this->once())
            ->method('getRepository')
            ->with('Preferences')
            ->willReturn($nonRdbRepository);

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Parent not found.');

        $this->deleteAction->process($this->createRequest('note-1'));
    }

    public function testPostThrowsForbiddenWhenParentEntityNotFound(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-missing');
        $this->allowValidParentType('Account');

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->entityManager->expects($this->once())
            ->method('getEntityById')
            ->with('Account', 'acc-missing')
            ->willReturn(null);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Parent not found.');

        $this->postAction->process($this->createRequest('note-1'));
    }

    public function testPostThrowsForbiddenWhenNoParentEditAccess(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1');
        $parent = $this->createMock(Entity::class);
        $this->allowValidParentType('Account');

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);

        $this->acl->expects($this->once())
            ->method('tryCheck')
            ->with($parent, Table::ACTION_EDIT)
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent edit access.');

        $this->postAction->process($this->createRequest('note-1'));
    }

    public function testDeleteThrowsForbiddenWhenNoParentEditAccess(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1', isPinned: true);
        $parent = $this->createMock(Entity::class);
        $this->allowValidParentType('Account');

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);

        $this->acl->expects($this->once())
            ->method('tryCheck')
            ->with($parent, Table::ACTION_EDIT)
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent edit access.');

        $this->deleteAction->process($this->createRequest('note-1'));
    }

    public function testPostThrowsForbiddenWhenNoParentStreamAccessForAdmin(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1');
        $parent = $this->createMock(Entity::class);
        $this->allowValidParentType('Account');

        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);

        $this->acl->expects($this->exactly(2))
            ->method('tryCheck')
            ->willReturnMap([
                [$parent, Table::ACTION_EDIT, true],
                [$parent, Table::ACTION_STREAM, false],
            ]);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent stream access.');

        $this->postAction->process($this->createRequest('note-1'));
    }

    public function testDeleteThrowsForbiddenWhenNoParentStreamAccessForAdmin(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1', isPinned: true);
        $parent = $this->createMock(Entity::class);
        $this->allowValidParentType('Account');

        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);

        $this->acl->expects($this->exactly(2))
            ->method('tryCheck')
            ->willReturnMap([
                [$parent, Table::ACTION_EDIT, true],
                [$parent, Table::ACTION_STREAM, false],
            ]);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent stream access.');

        $this->deleteAction->process($this->createRequest('note-1'));
    }

    public function testPostThrowsForbiddenWhenPinnedMaxCountExceeded(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1');
        $parent = $this->createMock(Entity::class);
        $this->allowValidParentType('Account');

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);
        $this->acl->method('tryCheck')->willReturn(true);

        $this->config->method('get')->with('notePinnedMaxCount')->willReturn(2);

        /** @var RDBSelectBuilder<Note>&MockObject $countBuilder */
        $countBuilder = $this->createMock(RDBSelectBuilder::class);
        $countBuilder->expects($this->once())->method('count')->willReturn(2);

        $this->noteRepository->expects($this->once())
            ->method('where')
            ->with([
                'parentId' => 'acc-1',
                'parentType' => 'Account',
                'isPinned' => true,
            ])
            ->willReturn($countBuilder);

        $this->entityManager->expects($this->never())->method('saveEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Pinned notes max count exceeded.');

        $this->postAction->process($this->createRequest('note-1'));
    }

    public function testPostPortalUserExcludesInternalNotesFromPinnedCount(): void
    {
        $parent = $this->createMock(Entity::class);
        $note = $this->createNote(Note::TYPE_POST, 'Case', 'case-1', parent: $parent);
        $this->allowValidParentType('Case');

        $this->user->method('isEffectiveAdmin')->willReturn(false);
        $this->user->method('isPortal')->willReturn(true);

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);

        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->acl->expects($this->exactly(2))
            ->method('tryCheck')
            ->willReturnMap([
                [$parent, Table::ACTION_EDIT, true],
                [$parent, Table::ACTION_STREAM, true],
            ]);

        $this->config->method('get')->with('notePinnedMaxCount')->willReturn(2);

        /** @var RDBSelectBuilder<Note>&MockObject $countBuilder */
        $countBuilder = $this->createMock(RDBSelectBuilder::class);
        $countBuilder->expects($this->once())->method('count')->willReturn(1);

        $this->noteRepository->expects($this->once())
            ->method('where')
            ->with([
                'parentId' => 'case-1',
                'parentType' => 'Case',
                'isPinned' => true,
                Note::FIELD_IS_INTERNAL => false,
            ])
            ->willReturn($countBuilder);

        $note->expects($this->once())->method('setIsPinned')->with(true)->willReturnSelf();
        $this->entityManager->expects($this->once())->method('saveEntity')->with($note);

        $response = $this->postAction->process($this->createRequest('note-1'));

        $this->assertSame('true', (string) $response->getBody());
    }

    public function testPostSucceedsForNonAdminReusingCachedParentWithoutDuplicateQueries(): void
    {
        $parent = $this->createMock(Entity::class);
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1', parent: $parent);
        $this->allowValidParentType('Account');

        $this->user->method('isEffectiveAdmin')->willReturn(false);
        $this->user->method('isPortal')->willReturn(false);

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->acl->expects($this->exactly(2))
            ->method('tryCheck')
            ->willReturnMap([
                [$parent, Table::ACTION_EDIT, true],
                [$parent, Table::ACTION_STREAM, true],
            ]);

        $this->config->method('get')->with('notePinnedMaxCount')->willReturn(5);

        /** @var RDBSelectBuilder<Note>&MockObject $countBuilder */
        $countBuilder = $this->createMock(RDBSelectBuilder::class);
        $countBuilder->expects($this->once())->method('count')->willReturn(1);

        $this->noteRepository->expects($this->once())
            ->method('where')
            ->willReturn($countBuilder);

        $note->expects($this->once())->method('setIsPinned')->with(true)->willReturnSelf();
        $this->entityManager->expects($this->once())->method('saveEntity')->with($note);

        $response = $this->postAction->process($this->createRequest('note-1'));

        $this->assertSame('true', (string) $response->getBody());
    }

    public function testPostSucceedsWhenAdminEditAndStreamAccessGranted(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1');
        $parent = $this->createMock(Entity::class);
        $this->allowValidParentType('Account');

        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);

        $this->acl->expects($this->exactly(2))
            ->method('tryCheck')
            ->willReturnMap([
                [$parent, Table::ACTION_EDIT, true],
                [$parent, Table::ACTION_STREAM, true],
            ]);

        $this->config->method('get')->with('notePinnedMaxCount')->willReturn(5);

        /** @var RDBSelectBuilder<Note>&MockObject $countBuilder */
        $countBuilder = $this->createMock(RDBSelectBuilder::class);
        $countBuilder->expects($this->once())->method('count')->willReturn(1);

        $this->noteRepository->expects($this->once())
            ->method('where')
            ->willReturn($countBuilder);

        $note->expects($this->once())->method('setIsPinned')->with(true)->willReturnSelf();
        $this->entityManager->expects($this->once())->method('saveEntity')->with($note);

        $response = $this->postAction->process($this->createRequest('note-1'));

        $this->assertSame('true', (string) $response->getBody());
    }

    public function testDeleteSucceedsForNonAdminReusingCachedParentWithoutDuplicateQueries(): void
    {
        $parent = $this->createMock(Entity::class);
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1', isPinned: true, parent: $parent);
        $this->allowValidParentType('Account');

        $this->user->method('isEffectiveAdmin')->willReturn(false);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->acl->expects($this->exactly(2))
            ->method('tryCheck')
            ->willReturnMap([
                [$parent, Table::ACTION_EDIT, true],
                [$parent, Table::ACTION_STREAM, true],
            ]);

        $note->expects($this->once())->method('setIsPinned')->with(false)->willReturnSelf();
        $this->entityManager->expects($this->once())->method('saveEntity')->with($note);

        $response = $this->deleteAction->process($this->createRequest('note-1'));

        $this->assertSame('true', (string) $response->getBody());
    }

    public function testDeleteSucceedsAndSavesWhenPinnedForAdmin(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1', isPinned: true);
        $parent = $this->createMock(Entity::class);
        $this->allowValidParentType('Account');

        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);

        $this->acl->expects($this->exactly(2))
            ->method('tryCheck')
            ->willReturnMap([
                [$parent, Table::ACTION_EDIT, true],
                [$parent, Table::ACTION_STREAM, true],
            ]);

        $note->expects($this->once())->method('setIsPinned')->with(false)->willReturnSelf();
        $this->entityManager->expects($this->once())->method('saveEntity')->with($note);

        $response = $this->deleteAction->process($this->createRequest('note-1'));

        $this->assertSame('true', (string) $response->getBody());
    }

    public function testDeleteSkipsSaveWhenAlreadyUnpinned(): void
    {
        $note = $this->createNote(Note::TYPE_POST, 'Account', 'acc-1', isPinned: false);
        $parent = $this->createMock(Entity::class);
        $this->allowValidParentType('Account');

        $this->noteRepository->method('getById')->with('note-1')->willReturn($note);
        $this->acl->method('checkEntityRead')->with($note)->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);
        $this->acl->method('tryCheck')->willReturn(true);

        $note->expects($this->never())->method('setIsPinned');
        $this->entityManager->expects($this->never())->method('saveEntity');

        $response = $this->deleteAction->process($this->createRequest('note-1'));

        $this->assertSame('true', (string) $response->getBody());
    }

    private function allowValidParentType(string $parentType): void
    {
        $this->metadata->method('get')
            ->with(['scopes', $parentType, 'stream'])
            ->willReturn(true);

        $this->entityManager->method('hasRepository')
            ->with($parentType)
            ->willReturn(true);

        $this->entityManager->method('getRepository')
            ->with($parentType)
            ->willReturn($this->parentRepository);
    }

    private function createRequest(?string $id): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn($id);

        return $request;
    }

    /**
     * @return Note&MockObject
     */
    private function createNote(
        string $type,
        ?string $parentType,
        ?string $parentId,
        bool $isPinned = false,
        ?Entity $parent = null,
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn($type);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('isPinned')->willReturn($isPinned);
        $note->method('getParent')->willReturn($parent);

        return $note;
    }
}
