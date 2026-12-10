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
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Entity;
use PHPUnit\Framework\TestCase;

class AccessCheckerTest extends TestCase
{
    public function testCheckEntityCreateEnforcesStreamAndValidParent(): void
    {
        $user = $this->createMock(User::class);
        $parent = $this->createMock(Entity::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturnCallback(fn (string $type): bool => $type !== 'Bogus');
        $entityManager->method('getEntityById')->willReturnMap([
            ['Account', 'a1', $parent],
        ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            ['scopes', 'Account', 'stream'] => true,
            default => false,
        });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->with($user, $parent, Table::ACTION_STREAM)
            ->willReturnOnConsecutiveCalls(false, true);

        $checker = new AccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $entityManager,
            $this->createMock(Config::class),
            $metadata,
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

        // Non-stream scope (Campaign) rejected.
        $campaign = $this->createMock(Note::class);
        $campaign->method('getParentType')->willReturn('Campaign');
        $campaign->method('getParentId')->willReturn('c1');
        $this->assertFalse($checker->checkEntityCreate($user, $campaign, $scopeData));

        // Stream=no on Account rejected.
        $accountNote = $this->createMock(Note::class);
        $accountNote->method('getParentType')->willReturn('Account');
        $accountNote->method('getParentId')->willReturn('a1');
        $this->assertFalse($checker->checkEntityCreate($user, $accountNote, $scopeData));

        // Positive control: stream allowed on Account succeeds.
        $this->assertTrue($checker->checkEntityCreate($user, $accountNote, $scopeData));
    }

    public function testCheckEntityEditAndDeleteRequireCurrentReadAccessForNonAdmin(): void
    {
        $staff = $this->createMock(User::class);
        $staff->method('isEffectiveAdmin')->willReturn(false);

        $admin = $this->createMock(User::class);
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $parent = $this->createMock(Entity::class);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturn(true);
        $aclManager->method('tryCheck')
            ->with($staff, $parent, Table::ACTION_STREAM)
            ->willReturnOnConsecutiveCalls(false, false, true, true);

        $note = $this->createMock(Note::class);
        $note->method('getRelated')->willReturn(null);
        $note->method('getParentType')->willReturn('Account');
        $note->method('getParentId')->willReturn('a1');
        $note->method('getParent')->willReturn($parent);
        $note->method('get')->with(Field::CREATED_AT)->willReturn(null);

        $checker = new AccessChecker(
            $defaultChecker,
            $aclManager,
            $this->createMock(EntityManager::class),
            $this->createMock(Config::class),
            $this->createMock(Metadata::class),
        );
        $scopeData = ScopeData::fromRaw(true);

        // Revoked parent access blocks non-admin edit & delete.
        $this->assertFalse($checker->checkEntityEdit($staff, $note, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($staff, $note, $scopeData));

        // Positive control: active stream access permits non-admin edit & delete.
        $this->assertTrue($checker->checkEntityEdit($staff, $note, $scopeData));
        $this->assertTrue($checker->checkEntityDelete($staff, $note, $scopeData));

        // Admin remains unrestricted.
        $this->assertTrue($checker->checkEntityEdit($admin, $note, $scopeData));
        $this->assertTrue($checker->checkEntityDelete($admin, $note, $scopeData));
    }
}
