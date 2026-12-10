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

namespace tests\unit\Espo\Core\Utils\Acl;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\AclManager;
use Espo\Core\ApplicationState;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use PHPUnit\Framework\TestCase;

class UserAclManagerProviderTest extends TestCase
{
    public function testThrowsNotAvailableWhenPortalUserHasOnlyInactivePortals(): void
    {
        $em = $this->createMock(EntityManager::class);
        $baseAcl = $this->createMock(AclManager::class);
        $portalAclContainer = $this->createMock(PortalAclManagerContainer::class);
        $appState = $this->createMock(ApplicationState::class);
        $appState->method('isPortal')->willReturn(false);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(true);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn('portal-user-1');

        $selectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('order')
            ->with(Attribute::ID, Order::ASC)
            ->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([], Portal::ENTITY_TYPE));

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())
            ->method('where')
            ->with(['isActive' => true])
            ->willReturn($selectBuilder);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('getRelation')
            ->with($user, User::LINK_PORTALS)
            ->willReturn($relation);

        $em->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);
        $portalAclContainer->expects($this->never())->method('get');

        $provider = new UserAclManagerProvider($em, $baseAcl, $portalAclContainer, $appState);

        $this->expectException(NotAvailable::class);
        $provider->get($user);
    }

    public function testThrowsNotAvailableWhenPortalUserHasNoId(): void
    {
        $em = $this->createMock(EntityManager::class);
        $baseAcl = $this->createMock(AclManager::class);
        $portalAclContainer = $this->createMock(PortalAclManagerContainer::class);
        $appState = $this->createMock(ApplicationState::class);
        $appState->method('isPortal')->willReturn(false);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(true);
        $user->method('hasId')->willReturn(false);

        $em->expects($this->never())->method('getRDBRepository');
        $portalAclContainer->expects($this->never())->method('get');

        $provider = new UserAclManagerProvider($em, $baseAcl, $portalAclContainer, $appState);

        $this->expectException(NotAvailable::class);
        $provider->get($user);
    }

    public function testPrefersDefaultActivePortalDeterministically(): void
    {
        $em = $this->createMock(EntityManager::class);
        $baseAcl = $this->createMock(AclManager::class);
        $portalAclContainer = $this->createMock(PortalAclManagerContainer::class);
        $appState = $this->createMock(ApplicationState::class);
        $appState->method('isPortal')->willReturn(false);

        $config = $this->createMock(Config::class);
        $config->method('get')->with('defaultPortalId')->willReturn('portal-b');

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(true);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn('portal-user-2');

        $portalA = $this->createMock(Portal::class);
        $portalA->method('getId')->willReturn('portal-a');
        $portalB = $this->createMock(Portal::class);
        $portalB->method('getId')->willReturn('portal-b');

        $selectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('order')
            ->with(Attribute::ID, Order::ASC)
            ->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$portalA, $portalB], Portal::ENTITY_TYPE));

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())
            ->method('where')
            ->with(['isActive' => true])
            ->willReturn($selectBuilder);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->with($user, User::LINK_PORTALS)->willReturn($relation);
        $em->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);

        $portalBAcl = $this->createMock(PortalAclManager::class);
        $portalAclContainer->expects($this->once())
            ->method('get')
            ->with($portalB)
            ->willReturn($portalBAcl);

        $provider = new UserAclManagerProvider($em, $baseAcl, $portalAclContainer, $appState, $config);

        $this->assertSame($portalBAcl, $provider->get($user));
    }
}
