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

namespace tests\unit\Espo\Classes\AclPortal\Note;

use Espo\Classes\AclPortal\Note\AccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker;
use Espo\Core\Portal\AclManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AccessCheckerTest extends TestCase
{
    private function createChecker(
        EntityManager $entityManager,
        ?DefaultAccessChecker $defaultAccessChecker = null,
        ?AclManager $aclManager = null,
        ?Metadata $metadata = null,
    ): AccessChecker {
        return new AccessChecker(
            $defaultAccessChecker ?? $this->createMock(DefaultAccessChecker::class),
            $aclManager ?? $this->createMock(AclManager::class),
            $entityManager,
            $this->createMock(Config::class),
            $metadata ?? $this->createMock(Metadata::class),
        );
    }

    /**
     * @param string[] $portalIds
     */
    private function createPortalTargetNote(array $portalIds, bool $isInternal = false): Note
    {
        $note = $this->createMock(Note::class);
        $note->method('isInternal')->willReturn($isInternal);
        $note->method('getRelated')->willReturn(null);
        $note->method('getParentId')->willReturn(null);
        $note->method('getParentType')->willReturn(null);
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('getCreatedById')->willReturn('author-1');
        $note->method('getTargetType')->willReturn(Note::TARGET_PORTALS);
        $note->method('getLinkMultipleIdList')
            ->with(Note::LINK_PORTALS)
            ->willReturn($portalIds);

        return $note;
    }

    /**
     * @param EntityManager&MockObject $entityManager
     * @param string[] $activePortalIds
     */
    private function mockActivePortals(EntityManager $entityManager, User $user, array $activePortalIds): void
    {
        $portals = [];

        foreach ($activePortalIds as $id) {
            $portal = $this->createMock(Portal::class);
            $portal->method('getId')->willReturn($id);
            $portals[] = $portal;
        }

        $collection = new EntityCollection($portals, Portal::ENTITY_TYPE);

        $builder = $this->createMock(RDBRelationSelectBuilder::class);
        $builder->expects($this->once())
            ->method('where')
            ->with(['isActive' => true])
            ->willReturnSelf();
        $builder->expects($this->once())
            ->method('find')
            ->willReturn($collection);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())
            ->method('select')
            ->with([Attribute::ID])
            ->willReturn($builder);

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->once())
            ->method('getRelation')
            ->with($user, User::LINK_PORTALS)
            ->willReturn($relation);

        $entityManager->expects($this->once())
            ->method('getRDBRepository')
            ->with(User::ENTITY_TYPE)
            ->willReturn($repo);
    }

    public function testTargetPortalsWithSessionPortalIdAllowed(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepository');

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u1');
        $user->method('getPortalId')->willReturn('portal-1');

        $note = $this->createPortalTargetNote(['portal-1', 'portal-2']);

        $checker = $this->createChecker($entityManager);

        $this->assertTrue($checker->checkEntityRead($user, $note, ScopeData::fromRaw(true)));
    }

    public function testTargetPortalsWithSessionPortalIdCrossPortalBlocked(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepository');

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u1');
        $user->method('getPortalId')->willReturn('portal-3');

        $note = $this->createPortalTargetNote(['portal-1', 'portal-2']);

        $checker = $this->createChecker($entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $note, ScopeData::fromRaw(true)));
    }

    public function testTargetPortalsInCliContextAllowsIntersectingActivePortal(): void
    {
        $entityManager = $this->createMock(EntityManager::class);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u1');
        $user->method('hasId')->willReturn(true);
        $user->method('getPortalId')->willReturn(null);

        $this->mockActivePortals($entityManager, $user, ['portal-2', 'portal-9']);

        $note = $this->createPortalTargetNote(['portal-1', 'portal-2']);

        $checker = $this->createChecker($entityManager);

        $this->assertTrue($checker->checkEntityRead($user, $note, ScopeData::fromRaw(true)));
    }

    public function testTargetPortalsInCliContextBlocksCrossPortal(): void
    {
        $entityManager = $this->createMock(EntityManager::class);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u1');
        $user->method('hasId')->willReturn(true);
        $user->method('getPortalId')->willReturn(null);

        $this->mockActivePortals($entityManager, $user, ['portal-3']);

        $note = $this->createPortalTargetNote(['portal-1', 'portal-2']);

        $checker = $this->createChecker($entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $note, ScopeData::fromRaw(true)));
    }

    public function testTargetPortalsInCliContextBlocksWhenNoActivePortals(): void
    {
        $entityManager = $this->createMock(EntityManager::class);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u1');
        $user->method('hasId')->willReturn(true);
        $user->method('getPortalId')->willReturn(null);

        $this->mockActivePortals($entityManager, $user, []);

        $note = $this->createPortalTargetNote(['portal-1']);

        $checker = $this->createChecker($entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $note, ScopeData::fromRaw(true)));
    }

    public function testInternalNoteBlockedForPortalUser(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepository');

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u1');
        $user->method('getPortalId')->willReturn('portal-1');

        $note = $this->createPortalTargetNote(['portal-1'], isInternal: true);

        $checker = $this->createChecker($entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $note, ScopeData::fromRaw(true)));
    }

    public function testCheckEntityCreateBlocksNoStreamNonStreamInvalidAndStandaloneNotes(): void
    {
        $user = $this->createMock(User::class);
        $parent = $this->createMock(Entity::class);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityCreate');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturnCallback(fn (string $type): bool => $type !== 'Bogus');
        $entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c1', $parent],
            ['Case', 'c-missing', null],
        ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            ['scopes', 'Case', 'stream'] => true,
            default => false,
        });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->with($user, $parent, Table::ACTION_STREAM)
            ->willReturnOnConsecutiveCalls(false, true);

        $checker = $this->createChecker($entityManager, $defaultChecker, $aclManager, $metadata);
        $scopeData = ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]);

        // Standalone note (no parent) denied for portal user.
        $standalone = $this->createMock(Note::class);
        $standalone->method('getParentType')->willReturn(null);
        $standalone->method('getParentId')->willReturn(null);
        $this->assertFalse($checker->checkEntityCreate($user, $standalone, $scopeData));

        // Half-linked parent denied.
        $halfLinked = $this->createMock(Note::class);
        $halfLinked->method('getParentType')->willReturn('Case');
        $halfLinked->method('getParentId')->willReturn(null);
        $this->assertFalse($checker->checkEntityCreate($user, $halfLinked, $scopeData));

        // Bogus entityType denied without calling getEntityById.
        $bogus = $this->createMock(Note::class);
        $bogus->method('getParentType')->willReturn('Bogus');
        $bogus->method('getParentId')->willReturn('1');
        $this->assertFalse($checker->checkEntityCreate($user, $bogus, $scopeData));

        // Non-stream scope (e.g. Pipeline) denied.
        $nonStream = $this->createMock(Note::class);
        $nonStream->method('getParentType')->willReturn('Pipeline');
        $nonStream->method('getParentId')->willReturn('p1');
        $this->assertFalse($checker->checkEntityCreate($user, $nonStream, $scopeData));

        // Missing parent denied.
        $missingParent = $this->createMock(Note::class);
        $missingParent->method('getParentType')->willReturn('Case');
        $missingParent->method('getParentId')->willReturn('c-missing');
        $this->assertFalse($checker->checkEntityCreate($user, $missingParent, $scopeData));

        // Stream=no on Case denied (must NOT fall through to defaultAccessChecker).
        $caseNote = $this->createMock(Note::class);
        $caseNote->method('getParentType')->willReturn('Case');
        $caseNote->method('getParentId')->willReturn('c1');
        $this->assertFalse($checker->checkEntityCreate($user, $caseNote, $scopeData));

        // Positive control: stream allowed on Case succeeds.
        $this->assertTrue($checker->checkEntityCreate($user, $caseNote, $scopeData));
    }

    public function testCheckEntityEditAndDeleteRequireCurrentReadAccess(): void
    {
        $user = $this->createMock(User::class);
        $parent = $this->createMock(Entity::class);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturn(true);
        $aclManager->method('tryCheck')
            ->with($user, $parent, Table::ACTION_STREAM)
            ->willReturnOnConsecutiveCalls(false, false, true, true);

        $note = $this->createMock(Note::class);
        $note->method('isInternal')->willReturn(false);
        $note->method('getRelated')->willReturn(null);
        $note->method('getParentType')->willReturn('Case');
        $note->method('getParentId')->willReturn('c1');
        $note->method('getParent')->willReturn($parent);
        $note->method('get')->with(Field::CREATED_AT)->willReturn(null);

        $internalNote = $this->createMock(Note::class);
        $internalNote->method('isInternal')->willReturn(true);
        $internalNote->method('get')->with(Field::CREATED_AT)->willReturn(null);

        $checker = $this->createChecker($this->createMock(EntityManager::class), $defaultChecker, $aclManager);
        $scopeData = ScopeData::fromRaw(true);

        // Parent access revoked -> edit and delete denied.
        $this->assertFalse($checker->checkEntityEdit($user, $note, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($user, $note, $scopeData));

        // Internal note -> edit and delete denied.
        $this->assertFalse($checker->checkEntityEdit($user, $internalNote, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($user, $internalNote, $scopeData));

        // Positive control: accessible parent -> edit and delete allowed.
        $this->assertTrue($checker->checkEntityEdit($user, $note, $scopeData));
        $this->assertTrue($checker->checkEntityDelete($user, $note, $scopeData));
    }
}
