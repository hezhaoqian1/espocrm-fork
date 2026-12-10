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
}
