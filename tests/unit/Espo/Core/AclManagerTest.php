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

namespace tests\unit\Espo\Core;

use Espo\Core\Acl;
use Espo\Core\Acl\AccessChecker\AccessCheckerFactory;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerFactory;
use Espo\Core\Acl\Events\UserRoleUpdate;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Map\Map;
use Espo\Core\Acl\Map\MapFactory;
use Espo\Core\Acl\OwnershipChecker\OwnershipCheckerFactory;
use Espo\Core\Acl\OwnerUserFieldProvider;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Acl\Table\TableFactory;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Event\EventDispatcher;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\Modules\Crm\Classes\Acl\Meeting\AssignmentChecker as MeetingAssignmentChecker;
use PHPUnit\Framework\TestCase;

class AclManagerTest extends TestCase
{
    /** @var AclManager */
    private $aclManager;
    /** @var TableFactory */
    private $tableFactory;
    /** @var User */
    private $user;

    private $table;

    protected function setUp(): void
    {
        $this->user = $this->createMock(User::class);
        $this->table = $this->createMock(Table::class);

        $accessCheckerFactory = $this->createMock(AccessCheckerFactory::class);
        $ownershipCheckerFactory = $this->createMock(OwnershipCheckerFactory::class);
        $this->tableFactory = $this->createMock(TableFactory::class);
        $mapFactory = $this->createMock(MapFactory::class);
        $globalRestriction = $this->createMock(GlobalRestriction::class);

        $this->aclManager = new AclManager(
            accessCheckerFactory: $accessCheckerFactory,
            ownershipCheckerFactory: $ownershipCheckerFactory,
            tableFactory: $this->tableFactory,
            mapFactory: $mapFactory,
            globalRestriction: $globalRestriction,
            ownerUserFieldProvider: $this->createMock(OwnerUserFieldProvider::class),
            entityManager: $this->createMock(EntityManager::class),
            eventDispatcher: $this->createMock(EventDispatcher::class),
        );
    }

    private function initTableFactory(User $user, Table $table): void
    {
        $this->tableFactory
            ->expects($this->once())
            ->method('create')
            ->with($user)
            ->willReturn($table);
    }

    public function testGetPermissionLevel1(): void
    {
        $this->initTableFactory($this->user, $this->table);

        $this->table
            ->expects($this->once())
            ->method('getPermissionLevel')
            ->with(Permission::ASSIGNMENT)
            ->willReturn(Table::LEVEL_YES);

        $this->aclManager->getPermissionLevel($this->user, Permission::ASSIGNMENT);
    }

    public function testGetPermissionLevel2(): void
    {
        $this->initTableFactory($this->user, $this->table);

        $this->table
            ->expects($this->once())
            ->method('getPermissionLevel')
            ->with(Permission::ASSIGNMENT)
            ->willReturn(Table::LEVEL_YES);

        $this->aclManager->getPermissionLevel($this->user, Permission::ASSIGNMENT);
    }

    public function testScopeAwareInMemoryCacheIsolationAndPrefixEviction(): void
    {
        $subscribers = [];

        $eventDispatcher = $this->createMock(EventDispatcher::class);
        $eventDispatcher->method('subscribe')->willReturnCallback(
            function (string $eventClass, callable $cb) use (&$subscribers): void {
                $subscribers[$eventClass][] = $cb;
            }
        );

        $createdCount = 0;
        $tableFactory = $this->createMock(TableFactory::class);
        $tableFactory->method('create')->willReturnCallback(
            function (User $u) use (&$createdCount): Table {
                $createdCount++;
                $scopes = $u->getScopes();
                $level = ($scopes === null || in_array('Account', $scopes, true)) ?
                    Table::LEVEL_ALL :
                    Table::LEVEL_NO;

                $table = $this->createMock(Table::class);
                $table->method('getPermissionLevel')->willReturn($level);

                return $table;
            }
        );

        $mapFactory = $this->createMock(MapFactory::class);
        $mapFactory->method('create')->willReturnCallback(
            fn (): Map => $this->createMock(Map::class)
        );

        $manager = new AclManager(
            accessCheckerFactory: $this->createMock(AccessCheckerFactory::class),
            ownershipCheckerFactory: $this->createMock(OwnershipCheckerFactory::class),
            tableFactory: $tableFactory,
            mapFactory: $mapFactory,
            globalRestriction: $this->createMock(GlobalRestriction::class),
            ownerUserFieldProvider: $this->createMock(OwnerUserFieldProvider::class),
            entityManager: $this->createMock(EntityManager::class),
            eventDispatcher: $eventDispatcher,
        );

        $makeUser = function (?array $scopes): User {
            $u = $this->createMock(User::class);
            $u->method('hasId')->willReturn(true);
            $u->method('getId')->willReturn('user-42');
            $u->method('getScopes')->willReturn($scopes);

            return $u;
        };

        $unscoped = $makeUser(null);
        $contactOnly = $makeUser(['Contact']);
        $bothOrderA = $makeUser(['Contact', 'Account']);
        $bothOrderB = $makeUser(['Account', 'Contact', 'Account']);
        $emptyScopes = $makeUser([]);

        $this->assertSame(Table::LEVEL_ALL, $manager->getPermissionLevel($unscoped, Permission::ASSIGNMENT));
        $this->assertSame(Table::LEVEL_NO, $manager->getPermissionLevel($contactOnly, Permission::ASSIGNMENT));
        $this->assertSame(Table::LEVEL_ALL, $manager->getPermissionLevel($bothOrderA, Permission::ASSIGNMENT));
        $this->assertSame(Table::LEVEL_ALL, $manager->getPermissionLevel($bothOrderB, Permission::ASSIGNMENT));
        $this->assertSame(Table::LEVEL_NO, $manager->getPermissionLevel($emptyScopes, Permission::ASSIGNMENT));

        // 4 distinct cache keys: null, ['Contact'], ['Account','Contact'] (deduped/sorted), [].
        $this->assertSame(4, $createdCount);

        // UserRoleUpdate must evict BOTH unscoped and all scoped keys for 'user-42'.
        $this->assertArrayHasKey(UserRoleUpdate::class, $subscribers);
        foreach ($subscribers[UserRoleUpdate::class] as $cb) {
            $cb(new UserRoleUpdate('user-42'));
        }

        $manager->getPermissionLevel($unscoped, Permission::ASSIGNMENT);
        $manager->getPermissionLevel($contactOnly, Permission::ASSIGNMENT);
        $this->assertSame(6, $createdCount);
    }

    public function testAssignmentCheckerFactoryDerivesAclWhenOnlyUserIsPassed(): void
    {
        $user = $this->createMock(User::class);
        $derivedAcl = $this->createMock(Acl::class);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($derivedAcl);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['aclDefs', 'Meeting', 'assignmentCheckerClassName'])
            ->willReturn(MeetingAssignmentChecker::class);

        $checker = $this->createMock(MeetingAssignmentChecker::class);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->once())
            ->method('createWithBinding')
            ->with(
                MeetingAssignmentChecker::class,
                $this->callback(function (BindingContainer $bc) use ($user, $derivedAcl): bool {
                    return $bc->hasByInterface(User::class) &&
                        $bc->getByInterface(User::class)->getValue() === $user &&
                        $bc->hasByInterface(Acl::class) &&
                        $bc->getByInterface(Acl::class)->getValue() === $derivedAcl;
                })
            )
            ->willReturn($checker);

        $factory = new AssignmentCheckerFactory($metadata, $injectableFactory, $aclManager);

        $this->assertSame($checker, $factory->create('Meeting', $user));
    }
}
