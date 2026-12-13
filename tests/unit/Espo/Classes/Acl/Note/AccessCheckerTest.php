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

namespace tests\unit\Espo\Classes\Acl\Note;

use Espo\Classes\Acl\Note\AccessChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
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

    public function testCheckEntityCreateEnforcesStreamAndValidParent(): void
    {
        $user = $this->createMock(User::class);
        $parent = $this->createMock(Entity::class);
        $campaignEntity = $this->createMock(Entity::class);

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes(
            $entityManager,
            validTypes: ['Account', 'Campaign'],
            skipRebuildTypes: [Settings::ENTITY_TYPE],
        );
        $entityManager->method('getEntityById')->willReturnMap([
            ['Account', 'a1', $parent],
            ['Campaign', 'c1', $campaignEntity],
        ]);

        $state = new class {
            public int $accountAccessPhase = 0;
        };
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $u, string|Entity $subject, ?string $action = null) use (
                $user,
                $parent,
                $campaignEntity,
                $state,
            ): bool {
                if ($u !== $user) {
                    return false;
                }

                if ($subject === $campaignEntity) {
                    return $action === Table::ACTION_READ;
                }

                if ($subject === $parent) {
                    return match ($state->accountAccessPhase) {
                        0 => $action === Table::ACTION_READ, // read=true, stream=false -> deny
                        1 => $action === Table::ACTION_STREAM, // read=false, stream=true -> deny
                        default => in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true),
                    };
                }

                return false;
            }
        );

        $checker = new AccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $entityManager,
            $this->createMock(Config::class),
        );
        $scopeData = ScopeData::fromRaw(true);

        // Standalone note allowed for internal users (AssignmentCheck governs targets).
        $standalone = $this->createMock(Note::class);
        $standalone->method('getParentType')->willReturn(null);
        $standalone->method('getParentId')->willReturn(null);
        $this->assertTrue($checker->checkEntityCreate($user, $standalone, $scopeData));

        // Half-linked parent rejected.
        $halfType = $this->createMock(Note::class);
        $halfType->method('getParentType')->willReturn('Account');
        $halfType->method('getParentId')->willReturn(null);
        $this->assertFalse($checker->checkEntityCreate($user, $halfType, $scopeData));

        $halfId = $this->createMock(Note::class);
        $halfId->method('getParentType')->willReturn(null);
        $halfId->method('getParentId')->willReturn('a1');
        $this->assertFalse($checker->checkEntityCreate($user, $halfId, $scopeData));

        // Bogus parentType rejected safely.
        $bogus = $this->createMock(Note::class);
        $bogus->method('getParentType')->willReturn('Bogus');
        $bogus->method('getParentId')->willReturn('1');
        $this->assertFalse($checker->checkEntityCreate($user, $bogus, $scopeData));

        // skipRebuild entity (Settings) rejected safely.
        $settingsNote = $this->createMock(Note::class);
        $settingsNote->method('getParentType')->willReturn(Settings::ENTITY_TYPE);
        $settingsNote->method('getParentId')->willReturn('1');
        $this->assertFalse($checker->checkEntityCreate($user, $settingsNote, $scopeData));

        // Non-stream scope (Campaign: read=true, stream=false) rejected.
        $campaign = $this->createMock(Note::class);
        $campaign->method('getParentType')->willReturn('Campaign');
        $campaign->method('getParentId')->willReturn('c1');
        $this->assertFalse($checker->checkEntityCreate($user, $campaign, $scopeData));

        // Stream=no on Account rejected.
        $accountNote = $this->createMock(Note::class);
        $accountNote->method('getParentType')->willReturn('Account');
        $accountNote->method('getParentId')->willReturn('a1');
        $state->accountAccessPhase = 0;
        $this->assertFalse($checker->checkEntityCreate($user, $accountNote, $scopeData));

        // Read=no on Account rejected even if stream=true.
        $state->accountAccessPhase = 1;
        $this->assertFalse($checker->checkEntityCreate($user, $accountNote, $scopeData));

        // Positive control: read + stream allowed on Account succeeds.
        $state->accountAccessPhase = 2;
        $this->assertTrue($checker->checkEntityCreate($user, $accountNote, $scopeData));
    }

    public function testCheckEntityEditAndDeleteRequireCurrentReadAccessForNonAdmin(): void
    {
        $staff = $this->createMock(User::class);
        $staff->method('isEffectiveAdmin')->willReturn(false);

        $admin = $this->createMock(User::class);
        $admin->method('isEffectiveAdmin')->willReturn(true);
        $admin->method('isSuperAdmin')->willReturn(false);
        $admin->method('isPortal')->willReturn(false);

        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('isEffectiveAdmin')->willReturn(true);
        $superAdmin->method('isSuperAdmin')->willReturn(true);
        $superAdmin->method('isPortal')->willReturn(false);

        $parent = $this->createMock(Entity::class);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, validTypes: ['Account']);
        $entityManager->method('getEntityById')->willReturnMap([
            ['Account', 'a1', $parent],
            [User::ENTITY_TYPE, 'u1', $staff],
        ]);

        $state = (object) ['allowParentStream' => false, 'allowAdminRead' => false];
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturn(true);
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $u, string|Entity $subject, ?string $action = null) use (
                $staff,
                $admin,
                $parent,
                $state,
            ): bool {
                if ($subject === $staff && $u === $admin && $action === Table::ACTION_READ) {
                    return true;
                }

                if ($subject !== $parent) {
                    return false;
                }

                if ($u === $admin) {
                    return $action === Table::ACTION_READ && $state->allowAdminRead;
                }

                if ($u !== $staff) {
                    return false;
                }

                if ($action === Table::ACTION_READ) {
                    return true;
                }

                return $action === Table::ACTION_STREAM && $state->allowParentStream;
            }
        );

        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('getCreatedById')->willReturn('u1');
        $note->method('getData')->willReturn(new stdClass());
        $note->method('getRelatedType')->willReturn(null);
        $note->method('getRelatedId')->willReturn(null);
        $note->method('getParentType')->willReturn('Account');
        $note->method('getParentId')->willReturn('a1');
        $note->method('get')->with(Field::CREATED_AT)->willReturn(null);

        $checker = new AccessChecker(
            $defaultChecker,
            $aclManager,
            $entityManager,
            $this->createMock(Config::class),
        );
        $scopeData = ScopeData::fromRaw(true);

        // Revoked parent stream access blocks non-admin edit & delete.
        $state->allowParentStream = false;
        $this->assertFalse($checker->checkEntityEdit($staff, $note, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($staff, $note, $scopeData));

        // Positive control: active read + stream access permits non-admin edit & delete.
        $state->allowParentStream = true;
        $this->assertTrue($checker->checkEntityEdit($staff, $note, $scopeData));
        $this->assertTrue($checker->checkEntityDelete($staff, $note, $scopeData));

        // Super-admin remains unrestricted.
        $this->assertTrue($checker->checkEntityEdit($superAdmin, $note, $scopeData));
        $this->assertTrue($checker->checkEntityDelete($superAdmin, $note, $scopeData));

        // Regular admin requires parent READ access for edit & delete (QA HIGH-1).
        $state->allowAdminRead = false;
        $this->assertFalse($checker->checkEntityEdit($admin, $note, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($admin, $note, $scopeData));

        $state->allowAdminRead = true;
        $this->assertTrue($checker->checkEntityEdit($admin, $note, $scopeData));
        $this->assertTrue($checker->checkEntityDelete($admin, $note, $scopeData));
    }
}
