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
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Map\MapFactory;
use Espo\Core\Acl\OwnershipChecker\OwnershipCheckerFactory;
use Espo\Core\Acl\OwnerUserFieldProvider;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Acl\Table\TableFactory;
use Espo\Core\AclManager;
use Espo\Core\ORM\EntityManager;

use Espo\Core\Acl\Events\UserRoleUpdate;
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

    public function testGetTableSeparatesCacheByUserScopes(): void
    {
        $unrestrictedUser = $this->createMock(User::class);
        $unrestrictedUser->method('hasId')->willReturn(true);
        $unrestrictedUser->method('getId')->willReturn('user-1');
        $unrestrictedUser->method('getScopes')->willReturn(null);

        $scopedUser = $this->createMock(User::class);
        $scopedUser->method('hasId')->willReturn(true);
        $scopedUser->method('getId')->willReturn('user-1');
        $scopedUser->method('getScopes')->willReturn(['Account', 'Import']);

        $scopedUserSameOrder = $this->createMock(User::class);
        $scopedUserSameOrder->method('hasId')->willReturn(true);
        $scopedUserSameOrder->method('getId')->willReturn('user-1');
        $scopedUserSameOrder->method('getScopes')->willReturn(['Import', 'Account']);

        $unrestrictedTable = $this->createMock(Table::class);
        $unrestrictedTable->method('getPermissionLevel')->willReturn(Table::LEVEL_ALL);

        $scopedTable = $this->createMock(Table::class);
        $scopedTable->method('getPermissionLevel')->willReturn(Table::LEVEL_NO);

        // Expect exactly 2 table creations: 1 for unrestricted, 1 shared across both orderings of ['Account', 'Import']
        $this->tableFactory
            ->expects($this->exactly(2))
            ->method('create')
            ->willReturnCallback(
                static fn (User $u): Table => $u->getScopes() === null ? $unrestrictedTable : $scopedTable
            );

        $this->assertEquals(
            Table::LEVEL_ALL,
            $this->aclManager->getPermissionLevel($unrestrictedUser, Permission::ASSIGNMENT)
        );
        $this->assertEquals(
            Table::LEVEL_NO,
            $this->aclManager->getPermissionLevel($scopedUser, Permission::ASSIGNMENT)
        );
        $this->assertEquals(
            Table::LEVEL_NO,
            $this->aclManager->getPermissionLevel($scopedUserSameOrder, Permission::ASSIGNMENT)
        );
    }

    public function testUserRoleUpdateEvictsBothUnscopedAndScopedEntriesIncludingNumericIds(): void
    {
        /** @var ?callable(UserRoleUpdate): void $listener */
        $listener = null;

        $dispatcher = $this->createMock(EventDispatcher::class);
        $dispatcher->method('subscribe')->willReturnCallback(
            static function (string $eventClass, callable $cb) use (&$listener): void {
                if ($eventClass === UserRoleUpdate::class) {
                    $listener = $cb;
                }
            }
        );

        $tableFactory = $this->createMock(TableFactory::class);
        $aclManager = new AclManager(
            accessCheckerFactory: $this->createMock(AccessCheckerFactory::class),
            ownershipCheckerFactory: $this->createMock(OwnershipCheckerFactory::class),
            tableFactory: $tableFactory,
            mapFactory: $this->createMock(MapFactory::class),
            globalRestriction: $this->createMock(GlobalRestriction::class),
            ownerUserFieldProvider: $this->createMock(OwnerUserFieldProvider::class),
            entityManager: $this->createMock(EntityManager::class),
            eventDispatcher: $dispatcher,
        );

        $this->assertNotNull($listener);

        // Numeric user ID '1' (built-in admin ID) exercises PHP int array-key coercion safety
        $unscopedNum = $this->createMock(User::class);
        $unscopedNum->method('hasId')->willReturn(true);
        $unscopedNum->method('getId')->willReturn('1');
        $unscopedNum->method('getScopes')->willReturn(null);

        $scopedNum = $this->createMock(User::class);
        $scopedNum->method('hasId')->willReturn(true);
        $scopedNum->method('getId')->willReturn('1');
        $scopedNum->method('getScopes')->willReturn(['Account']);

        $otherUser = $this->createMock(User::class);
        $otherUser->method('hasId')->willReturn(true);
        $otherUser->method('getId')->willReturn('10');
        $otherUser->method('getScopes')->willReturn(null);

        $table = $this->createMock(Table::class);
        $table->method('getPermissionLevel')->willReturn(Table::LEVEL_ALL);

        // Initial load: 3 calls ('1', "1\0Account", '10'); after evicting '1': 2 more calls ('1', "1\0Account"), '10' stays cached = 5 total
        $tableFactory->expects($this->exactly(5))->method('create')->willReturn($table);

        $aclManager->getPermissionLevel($unscopedNum, Permission::ASSIGNMENT);
        $aclManager->getPermissionLevel($scopedNum, Permission::ASSIGNMENT);
        $aclManager->getPermissionLevel($otherUser, Permission::ASSIGNMENT);

        $listener(new UserRoleUpdate('1'));

        $aclManager->getPermissionLevel($unscopedNum, Permission::ASSIGNMENT);
        $aclManager->getPermissionLevel($scopedNum, Permission::ASSIGNMENT);
        $aclManager->getPermissionLevel($otherUser, Permission::ASSIGNMENT);
    }

    public function testGetTableDeduplicatesDuplicateScopesAndTracksScopeMutations(): void
    {
        $scopes = ['Account', 'Import'];

        $userSingle = $this->createMock(User::class);
        $userSingle->method('hasId')->willReturn(true);
        $userSingle->method('getId')->willReturn('user-dedup');
        $userSingle->method('getScopes')->willReturnCallback(
            static function () use (&$scopes): ?array {
                return $scopes;
            }
        );

        $userDuplicate = $this->createMock(User::class);
        $userDuplicate->method('hasId')->willReturn(true);
        $userDuplicate->method('getId')->willReturn('user-dedup');
        $userDuplicate->method('getScopes')->willReturn(['Import', 'Account', 'Account']);

        $initialTable = $this->createMock(Table::class);
        $initialTable->method('getPermissionLevel')->willReturn(Table::LEVEL_TEAM);

        $mutatedTable = $this->createMock(Table::class);
        $mutatedTable->method('getPermissionLevel')->willReturn(Table::LEVEL_OWN);

        // 1 creation shared across $userSingle + $userDuplicate + repeated call;
        // 2nd creation after mutating $scopes on the SAME $userSingle instance (proves WeakMap invalidation).
        $this->tableFactory
            ->expects($this->exactly(2))
            ->method('create')
            ->willReturnCallback(
                static fn (User $u): Table => $u->getScopes() === ['Account'] ? $mutatedTable : $initialTable
            );

        $this->assertEquals(
            Table::LEVEL_TEAM,
            $this->aclManager->getPermissionLevel($userSingle, Permission::ASSIGNMENT)
        );
        $this->assertEquals(
            Table::LEVEL_TEAM,
            $this->aclManager->getPermissionLevel($userDuplicate, Permission::ASSIGNMENT)
        );
        // Repeated call on same User object hits WeakMap O(1) cache
        $this->assertEquals(
            Table::LEVEL_TEAM,
            $this->aclManager->getPermissionLevel($userSingle, Permission::ASSIGNMENT)
        );

        // Mutating scopes on the SAME User object must invalidate WeakMap entry and build a new Table
        $scopes = ['Account'];

        $this->assertEquals(
            Table::LEVEL_OWN,
            $this->aclManager->getPermissionLevel($userSingle, Permission::ASSIGNMENT)
        );
    }

    public function testGetTableUsesStringSortAndSeparatesEmptyScopesFromSingleEmptyStringScope(): void
    {
        $numericOrderA = $this->createMock(User::class);
        $numericOrderA->method('hasId')->willReturn(true);
        $numericOrderA->method('getId')->willReturn('user-sort');
        $numericOrderA->method('getScopes')->willReturn(['1', '01']);

        $numericOrderB = $this->createMock(User::class);
        $numericOrderB->method('hasId')->willReturn(true);
        $numericOrderB->method('getId')->willReturn('user-sort');
        $numericOrderB->method('getScopes')->willReturn(['01', '1']);

        $emptyScopes = $this->createMock(User::class);
        $emptyScopes->method('hasId')->willReturn(true);
        $emptyScopes->method('getId')->willReturn('user-empty');
        $emptyScopes->method('getScopes')->willReturn([]);

        $singleEmptyStringScope = $this->createMock(User::class);
        $singleEmptyStringScope->method('hasId')->willReturn(true);
        $singleEmptyStringScope->method('getId')->willReturn('user-empty');
        $singleEmptyStringScope->method('getScopes')->willReturn(['']);

        $tableNumeric = $this->createMock(Table::class);
        $tableNumeric->method('getPermissionLevel')->willReturn(Table::LEVEL_ALL);

        $tableEmpty = $this->createMock(Table::class);
        $tableEmpty->method('getPermissionLevel')->willReturn(Table::LEVEL_NO);

        $tableSingleEmpty = $this->createMock(Table::class);
        $tableSingleEmpty->method('getPermissionLevel')->willReturn(Table::LEVEL_OWN);

        // Expect 3 table creations total:
        // 1 shared across ['1', '01'] and ['01', '1'] (SORT_STRING determinism)
        // + 1 for [] and 1 distinct for [''] (injective count-prefixed encoding)
        $this->tableFactory
            ->expects($this->exactly(3))
            ->method('create')
            ->willReturnCallback(
                static function (User $u) use ($tableNumeric, $tableEmpty, $tableSingleEmpty): Table {
                    $scopes = $u->getScopes();

                    if ($scopes === []) {
                        return $tableEmpty;
                    }

                    if ($scopes === ['']) {
                        return $tableSingleEmpty;
                    }

                    return $tableNumeric;
                }
            );

        $this->assertEquals(Table::LEVEL_ALL, $this->aclManager->getPermissionLevel($numericOrderA, Permission::ASSIGNMENT));
        $this->assertEquals(Table::LEVEL_ALL, $this->aclManager->getPermissionLevel($numericOrderB, Permission::ASSIGNMENT));
        $this->assertEquals(Table::LEVEL_NO, $this->aclManager->getPermissionLevel($emptyScopes, Permission::ASSIGNMENT));
        $this->assertEquals(Table::LEVEL_OWN, $this->aclManager->getPermissionLevel($singleEmptyStringScope, Permission::ASSIGNMENT));
    }
}
