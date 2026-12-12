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

namespace tests\unit\Espo\Tools\Notification;

use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\WebSocket\Submission;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\Notification\Service;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class ServiceAclTest extends TestCase
{
    public function testR17F5CheckUserNoteAccessRequiresReadActionOnRelatedAndParentScopes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $readAllowed = false;

        $aclManager = $this->createMock(AclManager::class);
        // Simulate create-only / read=no scope: action-less checkScope() returns true,
        // whereas tryCheck(..., ACTION_READ) returns $readAllowed.
        $aclManager->method('checkScope')->willReturnCallback(
            static function (User $u, string $scope, ?string $action = null) use (&$readAllowed): bool {
                if ($action === Table::ACTION_READ) {
                    return $readAllowed;
                }

                return true;
            }
        );
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $u, mixed $subject, ?string $action = null) use (&$readAllowed): bool {
                if (is_string($subject) && $action === Table::ACTION_READ) {
                    return $readAllowed;
                }

                return false;
            }
        );

        $service = new Service(
            $this->createMock(EntityManager::class),
            $aclManager,
            $this->createMock(Submission::class),
            $this->createMock(RecordIdGenerator::class),
        );

        $method = new ReflectionMethod($service, 'checkUserNoteAccess');

        // 1. Note with parentType='Account', parentId=null and Account {create=yes, read=no} => MUST deny.
        $noteParent = $this->createMock(Note::class);
        $noteParent->method('getType')->willReturn(Note::TYPE_POST);
        $noteParent->method('getParentType')->willReturn('Account');
        $noteParent->method('getParentId')->willReturn(null);
        $noteParent->method('getRelatedType')->willReturn(null);
        $noteParent->method('getRelatedId')->willReturn(null);

        $this->assertFalse(
            $method->invoke($service, $user, $noteParent, null, null),
            'R17-F5: checkUserNoteAccess() must deny parentType when user lacks ACTION_READ.'
        );

        // 2. Note with relatedType='Account', relatedId=null and Account {create=yes, read=no} => MUST deny.
        $noteRelated = $this->createMock(Note::class);
        $noteRelated->method('getType')->willReturn(Note::TYPE_POST);
        $noteRelated->method('getParentType')->willReturn(null);
        $noteRelated->method('getParentId')->willReturn(null);
        $noteRelated->method('getRelatedType')->willReturn('Account');
        $noteRelated->method('getRelatedId')->willReturn(null);

        $this->assertFalse(
            $method->invoke($service, $user, $noteRelated, null, null),
            'R17-F5: checkUserNoteAccess() must deny relatedType when user lacks ACTION_READ.'
        );

        // 3. Positive BC control: when user HAS ACTION_READ on Account, both allow.
        $readAllowed = true;
        $this->assertTrue($method->invoke($service, $user, $noteParent, null, null));
        $this->assertTrue($method->invoke($service, $user, $noteRelated, null, null));
    }
}
