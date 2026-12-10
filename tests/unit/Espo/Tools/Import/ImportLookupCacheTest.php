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
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\EntityManager;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Import\Import;
use Espo\Tools\User\UserUtil;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class ImportLookupCacheTest extends TestCase
{
    private function createImport(
        AclManager $aclManager,
        EntityManager $entityManager,
        User $user,
        ?Metadata $metadata = null,
        ?InjectableFactory $injectableFactory = null,
    ): Import {
        return new Import(
            $aclManager,
            $entityManager,
            $metadata ?? $this->createMock(Metadata::class),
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
            $injectableFactory ?? $this->createMock(InjectableFactory::class),
            $this->createMock(AclCacheClearer::class),
            $this->createMock(Config::class),
            $this->createMock(UserUtil::class),
        );
    }

    private function createContactEntity(array $values): CoreEntity
    {
        $entity = new CoreEntity(
            'Contact',
            [
                'attributes' => [
                    'accountId' => ['type' => 'foreignId'],
                    'assignedUserId' => ['type' => 'foreignId'],
                    'targetListId' => ['type' => 'varchar'],
                ],
            ],
            null,
            $this->createMock(ValueAccessorFactory::class),
        );
        $entity->setMultiple($values);

        return $entity;
    }

    private function createContactDefsMock(): EntityDefs
    {
        $accountAttrDefs = $this->createMock(AttributeDefs::class);
        $accountAttrDefs->method('getType')->willReturn(AttributeType::FOREIGN);
        $accountAttrDefs->method('getParam')->with('relation')->willReturn('account');

        $userAttrDefs = $this->createMock(AttributeDefs::class);
        $userAttrDefs->method('getType')->willReturn(AttributeType::FOREIGN);
        $userAttrDefs->method('getParam')->with('relation')->willReturn('assignedUser');

        $accountRel = $this->createMock(RelationDefs::class);
        $accountRel->method('tryGetForeignEntityType')->willReturn('Account');

        $userRel = $this->createMock(RelationDefs::class);
        $userRel->method('tryGetForeignEntityType')->willReturn('User');

        $tlRel = $this->createMock(RelationDefs::class);
        $tlRel->method('tryGetForeignEntityType')->willReturn('TargetList');

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetAttribute')->willReturnCallback(
            static fn (string $name): ?AttributeDefs => match ($name) {
                'accountName' => $accountAttrDefs,
                'assignedUserName' => $userAttrDefs,
                default => null,
            }
        );
        $entityDefs->method('tryGetRelation')->willReturnCallback(
            static fn (string $name): ?RelationDefs => match ($name) {
                'account' => $accountRel,
                'assignedUser' => $userRel,
                default => null,
            }
        );
        $entityDefs->method('hasRelation')->with('targetLists')->willReturn(true);
        $entityDefs->method('getRelation')->with('targetLists')->willReturn($tlRel);

        return $entityDefs;
    }

    private function createStandardAclMetadataMock(): Metadata
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array $path): mixed {
                if ($path === ['scopes', 'Account', 'acl']) {
                    return true;
                }

                if ($path === ['scopes', 'User', 'acl']) {
                    return true;
                }

                if ($path === ['aclDefs', 'User', 'accessCheckerClassName']) {
                    return 'Espo\\Classes\\Acl\\User\\AccessChecker';
                }

                return null;
            }
        );

        return $metadata;
    }

    public function testCheckUpdateByForeignEntityAccessShortCircuitsOnlyStandardAclScopes(): void
    {
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($this->createContactDefsMock());

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->expects($this->never())->method('getEntityById');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('isAdmin')->willReturn(false);
        $regularUser->method('isSystem')->willReturn(false);

        $adminUser = $this->createMock(User::class);
        $adminUser->method('isAdmin')->willReturn(true);
        $adminUser->method('isSystem')->willReturn(false);

        $entity = $this->createContactEntity(['accountId' => 'acc-1']);

        $import = $this->createImport($aclManager, $em, $regularUser, $this->createStandardAclMetadataMock());
        $method = new ReflectionMethod($import, 'checkUpdateByForeignEntityAccess');

        // Standard role-ACL scope (Account) at LEVEL_ALL must not execute per-row getEntityById
        $this->assertTrue($method->invoke($import, $entity, ['accountName']));
        $this->assertTrue($method->invoke($import, $entity, ['accountName']));

        // Admin must also short-circuit without getEntityById when foreignId is present
        $import->setUser($adminUser);
        $this->assertTrue($method->invoke($import, $entity, ['accountName']));

        // Missing foreignId must consistently return false even for Admin / LEVEL_ALL
        $nullForeignEntity = $this->createContactEntity(['accountId' => null]);
        $this->assertFalse($method->invoke($import, $nullForeignEntity, ['accountName']));
    }

    public function testCheckUpdateByForeignEntityAccessDoesNotShortCircuitCustomAccessCheckerScopes(): void
    {
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($this->createContactDefsMock());

        $secretUser = new CoreEntity('User', ['attributes' => []], null, $this->createMock(ValueAccessorFactory::class));

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        // Must load User once (NOT short-circuit!) and cache across repeated rows
        $em->expects($this->once())
            ->method('getEntityById')
            ->with('User', 'super-admin-1')
            ->willReturn($secretUser);

        $aclManager = $this->createMock(AclManager::class);
        // User has a custom AccessChecker (aclDefs.User.accessCheckerClassName), so getLevel() = LEVEL_ALL must NOT short-circuit checkEntityRead()
        $aclManager->method('getLevel')->with($this->anything(), 'User', Table::ACTION_READ)->willReturn(Table::LEVEL_ALL);
        $aclManager->expects($this->once())
            ->method('checkEntityRead')
            ->willReturn(false);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('isAdmin')->willReturn(false);
        $regularUser->method('isSystem')->willReturn(false);

        $entity = $this->createContactEntity(['assignedUserId' => 'super-admin-1']);

        $import = $this->createImport($aclManager, $em, $regularUser, $this->createStandardAclMetadataMock());
        $method = new ReflectionMethod($import, 'checkUpdateByForeignEntityAccess');

        $this->assertFalse($method->invoke($import, $entity, ['assignedUserName']));
        $this->assertFalse($method->invoke($import, $entity, ['assignedUserName']));

        // Portal users must also never short-circuit standard scopes (portal uses aclPortalDefs/AclPortal)
        $portalAccount = new CoreEntity('Account', ['attributes' => []], null, $this->createMock(ValueAccessorFactory::class));
        $emPortal = $this->createMock(EntityManager::class);
        $emPortal->method('getDefs')->willReturn($defs);
        $emPortal->expects($this->once())
            ->method('getEntityById')
            ->with('Account', 'acc-portal')
            ->willReturn($portalAccount);

        $aclPortal = $this->createMock(AclManager::class);
        $aclPortal->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclPortal->expects($this->once())->method('checkEntityRead')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('isAdmin')->willReturn(false);
        $portalUser->method('isSystem')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $portalImport = $this->createImport($aclPortal, $emPortal, $portalUser, $this->createStandardAclMetadataMock());
        $portalEntity = $this->createContactEntity(['accountId' => 'acc-portal']);

        $this->assertFalse($method->invoke($portalImport, $portalEntity, ['accountName']));
    }

    public function testCheckUpdateByForeignEntityAccessCachesPerRunAndResetsOnSetUser(): void
    {
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($this->createContactDefsMock());

        $foreignAccount = new CoreEntity('Account', ['attributes' => []], null, $this->createMock(ValueAccessorFactory::class));

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        // 5 calls for user1 -> 1 DB lookup; after setUser(user2), 3 calls -> 1 more DB lookup = 2 total
        $em->expects($this->exactly(2))
            ->method('getEntityById')
            ->with('Account', 'acc-shared')
            ->willReturn($foreignAccount);

        $user1 = $this->createMock(User::class);
        $user1->method('isAdmin')->willReturn(false);
        $user1->method('isSystem')->willReturn(false);

        $user2 = $this->createMock(User::class);
        $user2->method('isAdmin')->willReturn(false);
        $user2->method('isSystem')->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $aclManager->method('checkEntityRead')->willReturnCallback(
            static fn (User $u): bool => $u === $user1
        );

        $entity = $this->createContactEntity(['accountId' => 'acc-shared']);

        $import = $this->createImport($aclManager, $em, $user1, $this->createStandardAclMetadataMock());
        $method = new ReflectionMethod($import, 'checkUpdateByForeignEntityAccess');

        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($method->invoke($import, $entity, ['accountName']));
        }

        // Switching user must invalidate cache and re-check ACL
        $import->setUser($user2);

        for ($i = 0; $i < 3; $i++) {
            $this->assertFalse($method->invoke($import, $entity, ['accountName']));
        }
    }

    public function testCheckVirtualTargetListAccessCachesEntityAndResetsOnSetUser(): void
    {
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($this->createContactDefsMock());

        $targetList = new CoreEntity('TargetList', ['attributes' => []], null, $this->createMock(ValueAccessorFactory::class));

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        // 5 calls for user1 -> 1 DB lookup; after setUser(user2), 2 calls -> 1 more DB lookup = 2 total
        $em->expects($this->exactly(2))
            ->method('getEntityById')
            ->with('TargetList', 'tl-shared')
            ->willReturn($targetList);

        $user1 = $this->createMock(User::class);
        $user1->method('isAdmin')->willReturn(false);
        $user1->method('isSystem')->willReturn(false);

        $user2 = $this->createMock(User::class);
        $user2->method('isAdmin')->willReturn(false);
        $user2->method('isSystem')->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkEntityRead')->willReturnCallback(
            static fn (User $u): bool => $u === $user1
        );

        $linkCheck = $this->createMock(LinkCheck::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($linkCheck);

        $entity = $this->createContactEntity(['targetListId' => 'tl-shared']);

        $import = $this->createImport($aclManager, $em, $user1, null, $injectableFactory);
        $method = new ReflectionMethod($import, 'checkVirtualTargetListAccess');

        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($method->invoke($import, $entity));
        }

        $import->setUser($user2);

        for ($i = 0; $i < 2; $i++) {
            $this->assertFalse($method->invoke($import, $entity));
        }
    }
}
