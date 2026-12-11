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

use Espo\Core\Acl\AccessChecker\AccessCheckerFactory;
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
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Event\EventDispatcher;
use Espo\Entities\User;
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

    public function testCachesTableAndMapSeparatelyByUserScopesAndInvalidatesAllOnRoleUpdate(): void
    {
        $tableFactory = $this->createMock(TableFactory::class);
        $mapFactory = $this->createMock(MapFactory::class);

        $tableUnscoped = $this->createMock(Table::class);
        $tableUnscoped->method('getPermissionLevel')->willReturn(Table::LEVEL_ALL);

        $tableContactOnly = $this->createMock(Table::class);
        $tableContactOnly->method('getPermissionLevel')->willReturn(Table::LEVEL_NO);

        $tableBoth = $this->createMock(Table::class);
        $tableBoth->method('getPermissionLevel')->willReturn(Table::LEVEL_TEAM);

        $tableEmpty = $this->createMock(Table::class);
        $tableEmpty->method('getPermissionLevel')->willReturn(Table::LEVEL_OWN);

        $tableCalls = 0;
        $tableFactory->method('create')->willReturnCallback(
            function (User $u) use (&$tableCalls, $tableUnscoped, $tableContactOnly, $tableBoth, $tableEmpty): Table {
                $tableCalls++;
                $scopes = $u->getScopes();

                if ($scopes === null) {
                    return $tableUnscoped;
                }
                if ($scopes === []) {
                    return $tableEmpty;
                }
                if ($scopes === ['Contact']) {
                    return $tableContactOnly;
                }

                return $tableBoth;
            }
        );

        $mapCalls = 0;
        $mapFactory->method('create')->willReturnCallback(
            function (User $u, Table $table) use (&$mapCalls): Map {
                $mapCalls++;
                $map = $this->createMock(Map::class);
                $map->method('getHash')->willReturn('hash-' . $mapCalls);

                return $map;
            }
        );

        /** @var ?callable $roleUpdateListener */
        $roleUpdateListener = null;
        $eventDispatcher = $this->createMock(EventDispatcher::class);
        $eventDispatcher->method('subscribe')->willReturnCallback(
            function (string $eventClass, callable $listener) use (&$roleUpdateListener): void {
                if ($eventClass === UserRoleUpdate::class) {
                    $roleUpdateListener = $listener;
                }
            }
        );

        $aclManager = new AclManager(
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
            $u->method('getId')->willReturn('u1');
            $u->method('getScopes')->willReturn($scopes);

            return $u;
        };

        $uNull = $makeUser(null);
        $uContact = $makeUser(['Contact']);
        $uBoth1 = $makeUser(['Account', 'Contact']);
        $uBoth2 = $makeUser(['Contact', 'Account']);
        $uEmpty = $makeUser([]);

        // Unscoped and scoped users with the SAME ID must NOT collide in tableHashMap or mapHashMap.
        $this->assertSame(Table::LEVEL_ALL, $aclManager->getPermissionLevel($uNull, Permission::EXPORT));
        $this->assertSame(Table::LEVEL_NO, $aclManager->getPermissionLevel($uContact, Permission::EXPORT));
        $this->assertSame(Table::LEVEL_TEAM, $aclManager->getPermissionLevel($uBoth1, Permission::EXPORT));
        $this->assertSame(Table::LEVEL_TEAM, $aclManager->getPermissionLevel($uBoth2, Permission::EXPORT));
        $this->assertSame(Table::LEVEL_OWN, $aclManager->getPermissionLevel($uEmpty, Permission::EXPORT));

        // 4 distinct scope sets: null, ['Contact'], ['Account','Contact'] (reused by ['Contact','Account']), [].
        $this->assertSame(4, $tableCalls);

        $hashNull = $aclManager->getHash($uNull);
        $hashContact = $aclManager->getHash($uContact);
        $this->assertNotSame($hashNull, $hashContact);
        $this->assertSame(2, $mapCalls);

        // Role update for 'u1' must invalidate BOTH unscoped and all scoped cache entries.
        $this->assertNotNull($roleUpdateListener);
        $roleUpdateListener(new UserRoleUpdate('u1'));

        $aclManager->getPermissionLevel($uNull, Permission::EXPORT);
        $aclManager->getPermissionLevel($uContact, Permission::EXPORT);
        $this->assertSame(6, $tableCalls, 'UserRoleUpdate must evict both unscoped and scoped cached tables.');
    }
}
