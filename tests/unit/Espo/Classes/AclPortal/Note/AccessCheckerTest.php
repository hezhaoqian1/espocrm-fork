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
use Espo\Entities\Note;
use Espo\Entities\Settings;
use Espo\Entities\User;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\Repository\RDBRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class AccessCheckerTest extends TestCase
{
    private function createChecker(
        EntityManager $entityManager,
        ?DefaultAccessChecker $defaultAccessChecker = null,
        ?AclManager $aclManager = null,
    ): AccessChecker {
        return new AccessChecker(
            $defaultAccessChecker ?? $this->createMock(DefaultAccessChecker::class),
            $aclManager ?? $this->createMock(AclManager::class),
            $entityManager,
            $this->createMock(Config::class),
        );
    }

    /**
     * @param EntityManager&MockObject $entityManager
     * @param string[] $validTypes
     * @param string[] $skipRebuildTypes
     */
    private function configureValidRdbEntityTypes(
        EntityManager $entityManager,
        array $validTypes,
        array $skipRebuildTypes = [],
    ): void {
        $allKnown = array_merge($validTypes, $skipRebuildTypes);
        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => in_array($type, $allKnown, true)
        );
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $type) => in_array($type, $allKnown, true) ? $rdbRepo : null
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $type): bool => in_array($type, $allKnown, true)
        );
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $type): EntityDefs => EntityDefs::fromRaw(
                ['skipRebuild' => in_array($type, $skipRebuildTypes, true)],
                $type,
            )
        );

        $entityManager->method('getDefs')->willReturn($defs);
    }

    /**
     * @param string[] $portalIds
     */
    private function createPortalTargetNote(array $portalIds, bool $isInternal = false): Note
    {
        $note = $this->createMock(Note::class);
        $note->method('isInternal')->willReturn($isInternal);
        $note->method('getData')->willReturn(new stdClass());
        $note->method('getRelatedType')->willReturn(null);
        $note->method('getRelatedId')->willReturn(null);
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

    public function testTargetPortalsWithoutBoundPortalIdFailsClosed(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepository');

        $userWithNullPortal = $this->createMock(User::class);
        $userWithNullPortal->method('getId')->willReturn('u1');
        $userWithNullPortal->method('hasId')->willReturn(true);
        $userWithNullPortal->method('getPortalId')->willReturn(null);

        $userWithEmptyPortal = $this->createMock(User::class);
        $userWithEmptyPortal->method('getId')->willReturn('u2');
        $userWithEmptyPortal->method('hasId')->willReturn(true);
        $userWithEmptyPortal->method('getPortalId')->willReturn('');

        $note = $this->createPortalTargetNote(['portal-1', 'portal-2']);

        $checker = $this->createChecker($entityManager);

        $this->assertFalse($checker->checkEntityRead($userWithNullPortal, $note, ScopeData::fromRaw(true)));
        $this->assertFalse($checker->checkEntityRead($userWithEmptyPortal, $note, ScopeData::fromRaw(true)));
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

    public function testCheckEntityCreateEnforcesParentReadStreamAndDelegatesStandaloneToDefaultChecker(): void
    {
        $user = $this->createMock(User::class);
        $parent = $this->createMock(Entity::class);
        $pipelineEntity = $this->createMock(Entity::class);

        $standalone = $this->createMock(Note::class);
        $standalone->method('getParentType')->willReturn(null);
        $standalone->method('getParentId')->willReturn(null);

        $scopeData = ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->once())
            ->method('checkEntityCreate')
            ->with($user, $standalone, $scopeData)
            ->willReturn(false);

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes(
            $entityManager,
            validTypes: ['Case', 'Pipeline'],
            skipRebuildTypes: [Settings::ENTITY_TYPE],
        );
        $entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c1', $parent],
            ['Case', 'c-missing', null],
            ['Pipeline', 'p1', $pipelineEntity],
        ]);

        $state = new class {
            public int $caseAccessPhase = 0;
        };
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $u, string|Entity $subject, ?string $action = null) use (
                $user,
                $parent,
                $pipelineEntity,
                $state,
            ): bool {
                if ($u !== $user) {
                    return false;
                }

                if ($subject === $pipelineEntity) {
                    return $action === Table::ACTION_READ;
                }

                if ($subject === $parent) {
                    return match ($state->caseAccessPhase) {
                        0 => $action === Table::ACTION_READ, // stream=false -> deny
                        1 => $action === Table::ACTION_STREAM, // read=false -> deny
                        default => in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true),
                    };
                }

                return false;
            }
        );

        $checker = $this->createChecker($entityManager, $defaultChecker, $aclManager);

        // Standalone note (no parent) delegates to defaultAccessChecker.
        $this->assertFalse($checker->checkEntityCreate($user, $standalone, $scopeData));

        // Half-linked parent denied without falling through to defaultAccessChecker.
        $halfLinked = $this->createMock(Note::class);
        $halfLinked->method('getParentType')->willReturn('Case');
        $halfLinked->method('getParentId')->willReturn(null);
        $this->assertFalse($checker->checkEntityCreate($user, $halfLinked, $scopeData));

        // Bogus entityType denied safely.
        $bogus = $this->createMock(Note::class);
        $bogus->method('getParentType')->willReturn('Bogus');
        $bogus->method('getParentId')->willReturn('1');
        $this->assertFalse($checker->checkEntityCreate($user, $bogus, $scopeData));

        // skipRebuild entityType denied safely.
        $settingsNote = $this->createMock(Note::class);
        $settingsNote->method('getParentType')->willReturn(Settings::ENTITY_TYPE);
        $settingsNote->method('getParentId')->willReturn('1');
        $this->assertFalse($checker->checkEntityCreate($user, $settingsNote, $scopeData));

        // Non-stream scope (Pipeline: read=true, stream=false) denied.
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
        $state->caseAccessPhase = 0;
        $this->assertFalse($checker->checkEntityCreate($user, $caseNote, $scopeData));

        // Read=no on Case denied even if stream=true.
        $state->caseAccessPhase = 1;
        $this->assertFalse($checker->checkEntityCreate($user, $caseNote, $scopeData));

        // Positive control: read + stream allowed on Case succeeds.
        $state->caseAccessPhase = 2;
        $this->assertTrue($checker->checkEntityCreate($user, $caseNote, $scopeData));
    }

    public function testCheckEntityEditAndDeleteRequireCurrentReadAccess(): void
    {
        $user = $this->createMock(User::class);
        $parent = $this->createMock(Entity::class);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, validTypes: ['Case']);
        $entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c1', $parent],
        ]);

        $state = (object) ['allowParentStream' => false];
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturn(true);
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $u, string|Entity $subject, ?string $action = null) use (
                $user,
                $parent,
                $state,
            ): bool {
                if ($u !== $user || $subject !== $parent) {
                    return false;
                }

                if ($action === Table::ACTION_READ) {
                    return true;
                }

                return $action === Table::ACTION_STREAM && $state->allowParentStream;
            }
        );

        $note = $this->createMock(Note::class);
        $note->method('isInternal')->willReturn(false);
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('getData')->willReturn(new stdClass());
        $note->method('getRelatedType')->willReturn(null);
        $note->method('getRelatedId')->willReturn(null);
        $note->method('getParentType')->willReturn('Case');
        $note->method('getParentId')->willReturn('c1');
        $note->method('get')->with(Field::CREATED_AT)->willReturn(null);

        $internalNote = $this->createMock(Note::class);
        $internalNote->method('isInternal')->willReturn(true);
        $internalNote->method('get')->with(Field::CREATED_AT)->willReturn(null);

        $checker = $this->createChecker($entityManager, $defaultChecker, $aclManager);
        $scopeData = ScopeData::fromRaw(true);

        // Parent access revoked -> edit and delete denied.
        $state->allowParentStream = false;
        $this->assertFalse($checker->checkEntityEdit($user, $note, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($user, $note, $scopeData));

        // Internal note -> edit and delete denied.
        $this->assertFalse($checker->checkEntityEdit($user, $internalNote, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($user, $internalNote, $scopeData));

        // Positive control: accessible parent -> edit and delete allowed.
        $state->allowParentStream = true;
        $this->assertTrue($checker->checkEntityEdit($user, $note, $scopeData));
        $this->assertTrue($checker->checkEntityDelete($user, $note, $scopeData));
    }
}
