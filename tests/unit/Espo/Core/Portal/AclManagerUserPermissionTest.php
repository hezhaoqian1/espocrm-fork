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

namespace tests\unit\Espo\Core\Portal;

use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\OwnerUserFieldProvider;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager as InternalAclManager;
use Espo\Core\Portal\Acl\AccessChecker\AccessCheckerFactory;
use Espo\Core\Portal\Acl\Map\MapFactory as PortalMapFactory;
use Espo\Core\Portal\Acl\OwnershipChecker\OwnershipCheckerFactory;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Portal\Acl\Table\TableFactory as PortalTableFactory;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Utils\Event\EventDispatcher;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

class AclManagerUserPermissionTest extends TestCase
{
    public function testPortalUserDoesNotDelegateCheckUserPermissionToInternalAclManager(): void
    {
        $internalAclManager = $this->createMock(InternalAclManager::class);
        $internalAclManager
            ->expects($this->never())
            ->method('checkUserPermission');

        $portalTable = $this->createMock(PortalTable::class);
        $portalTable
            ->method('getPermissionLevel')
            ->willReturn(Table::LEVEL_NO);

        $tableFactory = $this->createMock(PortalTableFactory::class);
        $tableFactory
            ->method('create')
            ->willReturn($portalTable);

        $portalAclManager = new PortalAclManager(
            $this->createMock(AccessCheckerFactory::class),
            $this->createMock(OwnershipCheckerFactory::class),
            $tableFactory,
            $this->createMock(PortalMapFactory::class),
            $this->createMock(GlobalRestriction::class),
            $this->createMock(OwnerUserFieldProvider::class),
            $this->createMock(EntityManager::class),
            $internalAclManager,
            $this->createMock(EventDispatcher::class),
        );

        $portalAclManager->setPortal($this->createMock(Portal::class));

        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('isAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('hasId')->willReturn(true);
        $portalUser->method('getId')->willReturn('portal-user-1');

        $adminTarget = $this->createMock(User::class);
        $adminTarget->method('getId')->willReturn('admin-1');

        // Even if internalAclManager would allow it, PortalAclManager must evaluate portalTable directly.
        $this->assertFalse($portalAclManager->checkUserPermission($portalUser, $adminTarget, Permission::USER));
        $this->assertTrue($portalAclManager->checkUserPermission($portalUser, $portalUser, Permission::USER));
    }

    public function testNonPortalUserDelegatesCheckUserPermissionToInternalAclManager(): void
    {
        $regularUser = $this->createMock(User::class);
        $regularUser->method('isPortal')->willReturn(false);

        $targetUser = $this->createMock(User::class);

        $internalAclManager = $this->createMock(InternalAclManager::class);
        $internalAclManager
            ->expects($this->once())
            ->method('checkUserPermission')
            ->with($regularUser, $targetUser, Permission::USER)
            ->willReturn(true);

        $portalAclManager = new PortalAclManager(
            $this->createMock(AccessCheckerFactory::class),
            $this->createMock(OwnershipCheckerFactory::class),
            $this->createMock(PortalTableFactory::class),
            $this->createMock(PortalMapFactory::class),
            $this->createMock(GlobalRestriction::class),
            $this->createMock(OwnerUserFieldProvider::class),
            $this->createMock(EntityManager::class),
            $internalAclManager,
            $this->createMock(EventDispatcher::class),
        );

        $this->assertTrue($portalAclManager->checkUserPermission($regularUser, $targetUser, Permission::USER));
    }
}
