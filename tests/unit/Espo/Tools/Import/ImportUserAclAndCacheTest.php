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

namespace tests\unit\Espo\Tools\Import;

use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Import\Import;
use Espo\Tools\User\UserUtil;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

class ImportUserAclAndCacheTest extends TestCase
{
    private function createImport(
        AclManager $aclManager,
        User $user,
        AclCacheClearer $aclCacheClearer,
        Config $config,
        UserUtil $userUtil,
    ): Import {
        return new Import(
            $aclManager,
            $this->createMock(EntityManager::class),
            $this->createMock(Metadata::class),
            $user,
            $this->createMock(FileStorageManager::class),
            $this->createMock(RecordServiceContainer::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $this->createMock(SystemRestriction::class),
            $this->createMock(FieldUtil::class),
            $this->createMock(AssignmentCheckerManager::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(InjectableFactory::class),
            $aclCacheClearer,
            $config,
            $userUtil,
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createRealUser(array $values, bool $asFetched = false): User
    {
        $user = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'type' => ['type' => 'varchar'],
                    'isActive' => ['type' => 'bool'],
                    'rolesIds' => ['type' => 'jsonArray'],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class),
            $this->createMock(ValueAccessorFactory::class),
        );
        $user->setMultiple($values);

        if ($asFetched) {
            $user->setAsNotNew();
            $user->setAsFetched();
        }

        return $user;
    }

    public function testScopedSuperAdminCannotBypassUserLimitAndInactiveUsersAllowedAtLimit(): void
    {
        $scopedSuperAdmin = $this->createMock(User::class);
        $scopedSuperAdmin->method('isSuperAdmin')->willReturn(true);
        $scopedSuperAdmin->method('isEffectiveAdmin')->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkAdmin')->with($scopedSuperAdmin)->willReturn(false);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k): mixed => match ($k) {
                'userLimit' => 5,
                'portalUserLimit' => 2,
                default => null,
            }
        );

        $userUtil = $this->createMock(UserUtil::class);
        $userUtil->method('getAllowedUserTypeList')->willReturn([User::TYPE_REGULAR, User::TYPE_ADMIN, User::TYPE_PORTAL, User::TYPE_API]);
        $userUtil->method('getInternalCount')->willReturn(5);
        $userUtil->method('getPortalCount')->willReturn(2);

        $import = $this->createImport(
            $aclManager,
            $scopedSuperAdmin,
            $this->createMock(AclCacheClearer::class),
            $config,
            $userUtil,
        );

        $checkUserAccess = new ReflectionMethod($import, 'checkUserAccess');

        // 1. Scoped super-admin (checkAdmin=false) creating an ACTIVE user at userLimit must be rejected
        $activeNewInternal = $this->createRealUser(['type' => User::TYPE_REGULAR, 'isActive' => true]);
        $this->assertFalse(
            $checkUserAccess->invoke($import, $activeNewInternal),
            'Scoped super-admin lacking admin scope must NOT bypass userLimit.'
        );

        // 2. Creating an INACTIVE internal or portal user at limit MUST be allowed (limits only count active users)
        $inactiveNewInternal = $this->createRealUser(['type' => User::TYPE_REGULAR, 'isActive' => false]);
        $this->assertTrue(
            $checkUserAccess->invoke($import, $inactiveNewInternal),
            'Importing an inactive internal user must be allowed even when active internal count is at userLimit.'
        );

        $inactiveNewPortal = $this->createRealUser(['type' => User::TYPE_PORTAL, 'isActive' => false]);
        $this->assertTrue(
            $checkUserAccess->invoke($import, $inactiveNewPortal),
            'Importing an inactive portal user must be allowed even when active portal count is at portalUserLimit.'
        );

        // 3. Updating an INACTIVE portal user to regular (still inactive) MUST be allowed at userLimit
        $inactiveTypeChange = $this->createRealUser(['id' => 'u-1', 'type' => User::TYPE_PORTAL, 'isActive' => false], asFetched: true);
        $inactiveTypeChange->set('type', User::TYPE_REGULAR);
        $this->assertTrue(
            $checkUserAccess->invoke($import, $inactiveTypeChange),
            'Changing type of an inactive user must not be blocked by active userLimit.'
        );

        // 4. Updating an ACTIVE portal user to regular at userLimit MUST still be blocked
        $activeTypeChange = $this->createRealUser(['id' => 'u-2', 'type' => User::TYPE_PORTAL, 'isActive' => true], asFetched: true);
        $activeTypeChange->set('type', User::TYPE_REGULAR);
        $this->assertFalse(
            $checkUserAccess->invoke($import, $activeTypeChange),
            'Converting an active portal user to regular at userLimit must be blocked.'
        );
    }

    public function testInternalToPortalDowngradeClearsBothPortalAndInternalAclCache(): void
    {
        $seenPortalFlags = [];
        $aclCacheClearer = $this->createMock(AclCacheClearer::class);
        $aclCacheClearer->expects($this->exactly(2))
            ->method('clearForUser')
            ->willReturnCallback(
                static function (User $u) use (&$seenPortalFlags): void {
                    $seenPortalFlags[] = $u->isPortal();
                }
            );

        $import = $this->createImport(
            $this->createMock(AclManager::class),
            $this->createMock(User::class),
            $aclCacheClearer,
            $this->createMock(Config::class),
            $this->createMock(UserUtil::class),
        );

        $downgradedUser = $this->createRealUser(['id' => 'u-downgrade', 'type' => User::TYPE_ADMIN, 'isActive' => true], asFetched: true);
        $downgradedUser->set('type', User::TYPE_PORTAL);

        $clearMethod = new ReflectionMethod($import, 'clearAclCacheAfterSave');
        $clearMethod->invoke($import, $downgradedUser, true, false);

        $this->assertSame([true, false], $seenPortalFlags, 'Internal->Portal downgrade must clear both portal and internal ACL caches.');
        $this->assertTrue($downgradedUser->isPortal(), 'Original saved User entity must remain portal type.');
    }

    public function testBulkAclCacheWipeSkipsUnchangedRecordsAndDefersUntilFlush(): void
    {
        $aclCacheClearer = $this->createMock(AclCacheClearer::class);
        // 5 created Teams must trigger clearForAllInternalUsers() ONCE upon flush, NOT 5 times per row!
        $aclCacheClearer->expects($this->once())->method('clearForAllInternalUsers');

        $import = $this->createImport(
            $this->createMock(AclManager::class),
            $this->createMock(User::class),
            $aclCacheClearer,
            $this->createMock(Config::class),
            $this->createMock(UserUtil::class),
        );

        $shouldClear = new ReflectionMethod($import, 'shouldClearAclCacheAfterSave');
        $clearAfterSave = new ReflectionMethod($import, 'clearAclCacheAfterSave');

        // Unchanged existing Team must NOT trigger ACL cache wipe
        $unchangedTeam = new CoreEntity(
            Team::ENTITY_TYPE,
            ['attributes' => ['id' => ['type' => 'id'], 'name' => ['type' => 'varchar']]],
            null,
            $this->createMock(ValueAccessorFactory::class),
        );
        $unchangedTeam->setMultiple(['id' => 't-1', 'name' => 'Alpha']);
        $unchangedTeam->setAsNotNew();
        $unchangedTeam->setAsFetched();

        $this->assertFalse(
            $shouldClear->invoke($import, $unchangedTeam, false),
            'No-op update on Team must not trigger full ACL cache wipe.'
        );

        // 5 newly created Teams must defer and coalesce into ONE clearForAllInternalUsers() on flush
        for ($i = 0; $i < 5; $i++) {
            $newTeam = new CoreEntity(
                Team::ENTITY_TYPE,
                ['attributes' => ['id' => ['type' => 'id'], 'name' => ['type' => 'varchar']]],
                null,
                $this->createMock(ValueAccessorFactory::class),
            );
            $newTeam->set('name', "Team $i");

            $this->assertTrue($shouldClear->invoke($import, $newTeam, true));
            $clearAfterSave->invoke($import, $newTeam, true, false);
        }

        $flush = new ReflectionMethod($import, 'flushPendingAclCacheClears');
        $flush->invoke($import);
    }

    public function testAdminCreatedByLinkAllowedUnlessReadForbiddenAndExplicitIdNewUserClearsAclCache(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('isSystem')->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkAdmin')->with($admin)->willReturn(true);
        $aclManager->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (User $u, string $scope, string $action): array => match ([$scope, $action]) {
                ['Account', Table::ACTION_EDIT] => ['createdBy', 'modifiedBy'],
                ['Account', Table::ACTION_READ] => [],
                ['RestrictedEntity', Table::ACTION_EDIT] => ['createdBy'],
                ['RestrictedEntity', Table::ACTION_READ] => ['createdBy'],
                default => [],
            }
        );
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope, string $action): array => match ([$scope, $action]) {
                ['Account', Table::ACTION_EDIT] => ['createdAt', 'createdById', 'createdByName'],
                ['Account', Table::ACTION_READ] => [],
                ['RestrictedEntity', Table::ACTION_EDIT] => ['createdAt', 'createdById'],
                ['RestrictedEntity', Table::ACTION_READ] => ['createdAt'],
                default => [],
            }
        );

        $import = $this->createImport(
            $aclManager,
            $admin,
            $this->createMock(AclCacheClearer::class),
            $this->createMock(Config::class),
            $this->createMock(UserUtil::class),
        );

        $getForbiddenLinks = new ReflectionMethod($import, 'getScopeForbiddenLinkList');
        $getForbiddenAttrs = new ReflectionMethod($import, 'getEffectiveForbiddenAttributeList');

        // Normal entity where createdBy is only readOnly (not read-forbidden):
        // - on create ($isCreate = true): admin must be allowed to resolve createdByName
        // - on update ($isCreate = false / default): createdBy MUST remain forbidden even for admin
        $this->assertNotContains(
            'createdBy',
            $getForbiddenLinks->invoke($import, 'Account', true),
            'Admin must not have createdBy link blocked on create when it is only readOnly.'
        );
        $this->assertContains('modifiedBy', $getForbiddenLinks->invoke($import, 'Account', true));
        $this->assertContains(
            'createdBy',
            $getForbiddenLinks->invoke($import, 'Account', false),
            'Admin must still have createdBy link forbidden in update mode ($isCreate = false).'
        );
        $this->assertContains(
            'createdBy',
            $getForbiddenLinks->invoke($import, 'Account'),
            'Default getScopeForbiddenLinkList() must treat mode as non-create and keep createdBy forbidden.'
        );

        // Entity where createdBy/createdAt is TYPE_FORBIDDEN (appears in ACTION_READ forbidden list): admin must STILL be blocked even on create
        $this->assertContains(
            'createdBy',
            $getForbiddenLinks->invoke($import, 'RestrictedEntity', true),
            'Explicitly forbidden createdBy link must remain blocked even for admin on create.'
        );
        $this->assertContains(
            'createdAt',
            $getForbiddenAttrs->invoke($import, 'RestrictedEntity'),
            'Explicitly forbidden createdAt attribute must remain blocked even for admin.'
        );

        // Recycled soft-deleted User imported with explicit id ($isNew = true, $entity->hasId() = true) MUST clear ACL cache
        $shouldClear = new ReflectionMethod($import, 'shouldClearAclCacheAfterSave');

        $newUserWithExplicitId = $this->createRealUser(['id' => 'recycled-user-1', 'type' => User::TYPE_REGULAR, 'isActive' => true]);
        $this->assertTrue(
            $shouldClear->invoke($import, $newUserWithExplicitId, true),
            'Importing a new User with an explicit (potentially recycled soft-deleted) ID must clear stale ACL cache.'
        );

        $newUserWithoutId = $this->createRealUser(['type' => User::TYPE_REGULAR, 'isActive' => true]);
        $this->assertFalse(
            $shouldClear->invoke($import, $newUserWithoutId, true),
            'Importing a new User with auto-generated ID does not need pre-existing ACL cache eviction.'
        );
    }

    public function testGetScopeForbiddenLinkListSeparatesCreateAndUpdateCacheAndBlocksNonAdmin(): void
    {
        $regularUser = $this->createMock(User::class);
        $regularUser->method('isSystem')->willReturn(false);

        $regularAcl = $this->createMock(AclManager::class);
        $regularAcl->method('checkAdmin')->with($regularUser)->willReturn(false);
        $regularAcl->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (User $u, string $scope, string $action): array =>
                $action === Table::ACTION_EDIT ? ['createdBy', 'modifiedBy'] : []
        );

        $regularImport = $this->createImport(
            $regularAcl,
            $regularUser,
            $this->createMock(AclCacheClearer::class),
            $this->createMock(Config::class),
            $this->createMock(UserUtil::class),
        );

        $getForbiddenLinks = new ReflectionMethod($regularImport, 'getScopeForbiddenLinkList');

        // Non-admin must ALWAYS have createdBy forbidden, even when $isCreate = true
        $this->assertContains('createdBy', $getForbiddenLinks->invoke($regularImport, 'Account', true));
        $this->assertContains('createdBy', $getForbiddenLinks->invoke($regularImport, 'Account', false));

        // Admin: verify calling update mode first does NOT pollute create mode cache (and vice versa)
        $admin = $this->createMock(User::class);
        $admin->method('isSystem')->willReturn(false);

        $adminAcl = $this->createMock(AclManager::class);
        $adminAcl->method('checkAdmin')->with($admin)->willReturn(true);
        $adminAcl->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (User $u, string $scope, string $action): array =>
                $action === Table::ACTION_EDIT ? ['createdBy', 'modifiedBy'] : []
        );

        $adminImport = $this->createImport(
            $adminAcl,
            $admin,
            $this->createMock(AclCacheClearer::class),
            $this->createMock(Config::class),
            $this->createMock(UserUtil::class),
        );

        // Warm update-mode cache first, then call create mode, then re-read update mode
        $this->assertSame(['createdBy', 'modifiedBy'], $getForbiddenLinks->invoke($adminImport, 'Account', false));
        $this->assertSame(['modifiedBy'], $getForbiddenLinks->invoke($adminImport, 'Account', true));
        $this->assertSame(['createdBy', 'modifiedBy'], $getForbiddenLinks->invoke($adminImport, 'Account', false));

        // Process foreign attribute 'createdByName' on an existing (non-new) entity:
        // getScopeForbiddenLinkList('Account', false) blocks 'createdBy' before foreign scope lookup.
        $existingEntity = new CoreEntity(
            'Account',
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'createdById' => ['type' => 'foreignId'],
                    'createdByName' => ['type' => 'foreign', 'relation' => 'createdBy', 'foreign' => 'name'],
                ],
                'relations' => [
                    'createdBy' => ['type' => 'belongsTo', 'entity' => 'User'],
                ],
            ],
            null,
            $this->createMock(ValueAccessorFactory::class),
        );
        $existingEntity->setMultiple(['id' => 'acc-1', 'createdById' => 'orig-user', 'createdByName' => 'Original']);
        $existingEntity->setAsNotNew();
        $existingEntity->setAsFetched();
        $existingEntity->set('createdByName', 'Other User');

        $adminAcl->expects($this->never())->method('checkScope');
        $adminAcl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $processForeign = new ReflectionMethod($adminImport, 'processForeignAttribute');
        $processForeign->invoke($adminImport, $existingEntity, 'createdByName');

        $this->assertFalse(
            $existingEntity->has('createdByName'),
            'processForeignAttribute must clear createdByName on non-new entities via update-mode forbidden link list.'
        );
    }

    public function testLookupCachesEvictSavedEntityAndResetAcrossRuns(): void
    {
        $import = $this->createImport(
            $this->createMock(AclManager::class),
            $this->createMock(User::class),
            $this->createMock(AclCacheClearer::class),
            $this->createMock(Config::class),
            $this->createMock(UserUtil::class),
        );

        $foreignProp = new ReflectionProperty($import, 'foreignEntityReadCache');
        $targetListProp = new ReflectionProperty($import, 'targetListEntityCache');

        $targetEntity = new CoreEntity(
            'Account',
            ['attributes' => ['id' => ['type' => 'id'], 'name' => ['type' => 'varchar']]],
            null,
            $this->createMock(ValueAccessorFactory::class),
        );
        $targetEntity->setMultiple(['id' => 'acc-1', 'name' => 'Updated']);

        $foreignProp->setValue($import, [
            "Account\0acc-1" => true,
            "Account\0acc-2" => true,
        ]);
        $targetListProp->setValue($import, [
            "Account\0acc-1" => $targetEntity,
            "TargetList\0tl-1" => $targetEntity,
        ]);

        $evict = new ReflectionMethod($import, 'evictLookupCachesForEntity');
        $evict->invoke($import, $targetEntity);

        $this->assertSame(["Account\0acc-2" => true], $foreignProp->getValue($import));
        $this->assertSame(["TargetList\0tl-1" => $targetEntity], $targetListProp->getValue($import));

        $reset = new ReflectionMethod($import, 'resetRunLookupCaches');
        $reset->invoke($import);

        $this->assertSame([], $foreignProp->getValue($import));
        $this->assertSame([], $targetListProp->getValue($import));
    }
}
