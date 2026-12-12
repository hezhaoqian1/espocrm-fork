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

use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Import\Import;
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
        ?SelectBuilderFactory $selectBuilderFactory = null,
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
            $this->createMock(AssignmentCheckerManager::class),
            $this->createMock(AssignmentCheckerHelper::class),
            $injectableFactory ?? $this->createMock(InjectableFactory::class),
            $selectBuilderFactory ?? $this->createMock(SelectBuilderFactory::class),
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createContactEntity(array $values, bool $asFetched = false): CoreEntity
    {
        $entity = new CoreEntity(
            'Contact',
            [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'accountName' => ['type' => AttributeType::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                    'assignedUserName' => ['type' => AttributeType::FOREIGN, 'relation' => 'assignedUser', 'foreign' => 'name'],
                    'targetListId' => ['type' => AttributeType::FOREIGN_ID],
                    'disabledLinkId' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [
                    'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account'],
                    'assignedUser' => ['type' => Entity::BELONGS_TO, 'entity' => 'User'],
                ],
            ],
            null,
            $this->createMock(ValueAccessorFactory::class),
        );

        $entity->setMultiple($values);

        if ($asFetched) {
            $entity->setAsNotNew();
            $entity->setAsFetched();
        }

        return $entity;
    }

    private function createContactDefsMock(): EntityDefs
    {
        $targetListField = $this->createMock(FieldDefs::class);
        $targetListField->method('getName')->willReturn('targetList');
        $targetListField->method('getType')->willReturn(FieldType::LINK);
        $targetListField->method('getParam')->willReturnCallback(
            static fn (string $param): mixed => match ($param) {
                'entity' => 'TargetList',
                'importDisabled' => false,
                default => null,
            }
        );

        $disabledLinkField = $this->createMock(FieldDefs::class);
        $disabledLinkField->method('getName')->willReturn('disabledLink');
        $disabledLinkField->method('getType')->willReturn(FieldType::LINK);
        $disabledLinkField->method('getParam')->willReturnCallback(
            static fn (string $param): mixed => match ($param) {
                'entity' => 'Account',
                'importDisabled' => true,
                default => null,
            }
        );

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getFieldList')->willReturn([$targetListField, $disabledLinkField]);
        $entityDefs->method('hasRelation')->willReturnCallback(
            static fn (string $rel): bool => in_array($rel, ['account', 'assignedUser', 'targetLists'], true)
        );
        $entityDefs->method('hasAttribute')->willReturnCallback(
            static fn (string $attr): bool => in_array($attr, ['targetListId', 'disabledLinkId', 'accountId', 'assignedUserId'], true)
        );

        return $entityDefs;
    }

    public function testProcessForeignAttributeEnforcesForeignScopeFieldAndRecordReadAclAndRespectsSetUser(): void
    {
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            fn (string $type): EntityDefs => $type === 'Contact'
                ? $this->createContactDefsMock()
                : $this->createMock(EntityDefs::class)
        );

        $foundAccountIdOnly = $this->createMock(Entity::class);
        $foundAccountIdOnly->method('getId')->willReturn('acc-1');

        $fullAccount = new CoreEntity('Account', ['attributes' => ['id' => ['type' => AttributeType::ID]]], null, $this->createMock(ValueAccessorFactory::class));
        $fullAccount->set('id', 'acc-1');

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('select')->willReturnSelf();
        $rdbSelectBuilder->method('where')->willReturnSelf();
        $rdbSelectBuilder->method('findOne')->willReturn($foundAccountIdOnly);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('clone')->willReturn($rdbSelectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($accountRepo);
        $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($fullAccount);

        $user1 = $this->createMock(User::class);
        $user2 = $this->createMock(User::class);

        $selectBuilderUsers = [];
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturnCallback(
            function () use (&$selectBuilderUsers): SelectBuilder {
                $sb = $this->createMock(SelectBuilder::class);
                $sb->method('forUser')->willReturnCallback(
                    static function (User $u) use (&$selectBuilderUsers, $sb): SelectBuilder {
                        $selectBuilderUsers[] = $u;

                        return $sb;
                    }
                );
                $sb->method('from')->with('Account')->willReturnSelf();
                $sb->method('withAccessControlFilter')->willReturnSelf();
                $sb->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

                return $sb;
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $u, string|Entity $subject, ?string $action) use ($user1, $fullAccount): bool {
                if ($subject === 'Account' && $action === Table::ACTION_READ) {
                    return true;
                }
                if ($subject === $fullAccount && $action === Table::ACTION_READ) {
                    // Only user1 can read this specific Account record.
                    return $u === $user1;
                }

                return true;
            }
        );

        $import = $this->createImport($aclManager, $em, $user1, null, null, $selectBuilderFactory);
        $import->setEntityType('Contact');
        $processForeign = new ReflectionMethod($import, 'processForeignAttribute');

        // user1 resolves accountName -> accountId = 'acc-1'.
        $entity1 = $this->createContactEntity(['accountName' => 'Acme']);
        $processForeign->invoke($import, $entity1, 'accountName');
        $this->assertSame('acc-1', $entity1->get('accountId'));

        // Switching to user2 via setUser() MUST re-evaluate ACL and NOT resolve unreadable Account!
        $import->setUser($user2);
        $entity2 = $this->createContactEntity(['accountName' => 'Acme']);
        $processForeign->invoke($import, $entity2, 'accountName');
        $this->assertNull($entity2->get('accountId'), 'Foreign lookup must enforce per-user record read ACL after setUser().');
        $this->assertSame([$user1, $user2], $selectBuilderUsers);
    }

    public function testProcessForeignAttributeBlocksForbiddenForeignScopeAndForbiddenForeignAttribute(): void
    {
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            fn (string $type): EntityDefs => $type === 'Contact'
                ? $this->createContactDefsMock()
                : $this->createMock(EntityDefs::class)
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->expects($this->never())->method('getRDBRepository');
        $em->expects($this->never())->method('getEntityById');

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->never())->method('create');

        $user = $this->createMock(User::class);

        // Case 1: Foreign scope Account READ denied -> returns early before any query.
        $aclNoScope = $this->createMock(AclManager::class);
        $aclNoScope->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoScope->method('tryCheck')->with($user, 'Account', Table::ACTION_READ)->willReturn(false);

        $importNoScope = $this->createImport($aclNoScope, $em, $user, null, null, $selectBuilderFactory);
        $importNoScope->setEntityType('Contact');
        $processForeign = new ReflectionMethod($importNoScope, 'processForeignAttribute');

        $entity1 = $this->createContactEntity(['accountName' => 'Secret Corp']);
        $processForeign->invoke($importNoScope, $entity1, 'accountName');
        $this->assertNull($entity1->get('accountId'));

        // Case 2: Foreign attribute 'name' is read-forbidden on Account -> returns early before any query.
        $aclNoAttr = $this->createMock(AclManager::class);
        $aclNoAttr->method('tryCheck')->with($user, 'Account', Table::ACTION_READ)->willReturn(true);
        $aclNoAttr->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope, string $action): array =>
                ($scope === 'Account' && $action === Table::ACTION_READ) ? ['name'] : []
        );

        $importNoAttr = $this->createImport($aclNoAttr, $em, $user, null, null, $selectBuilderFactory);
        $importNoAttr->setEntityType('Contact');

        $entity2 = $this->createContactEntity(['accountName' => 'Secret Corp']);
        $processForeign->invoke($importNoAttr, $entity2, 'accountName');
        $this->assertNull($entity2->get('accountId'));
    }

    public function testCheckNonRelationLinkFieldsEnforcesTargetListAclImportDisabledAndUserSwitch(): void
    {
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($this->createContactDefsMock());

        $targetList = new CoreEntity('TargetList', ['attributes' => ['id' => ['type' => AttributeType::ID]]], null, $this->createMock(ValueAccessorFactory::class));
        $targetList->set('id', 'tl-shared');

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->with('TargetList', 'tl-shared')->willReturn($targetList);

        $user1 = $this->createMock(User::class);
        $user2 = $this->createMock(User::class);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->with($this->anything(), 'Contact', 'targetLists', Table::ACTION_EDIT)->willReturn(true);
        $aclManager->method('checkLink')->with($this->anything(), 'Contact', 'targetLists', Table::ACTION_EDIT)->willReturn(true);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity $e, string $action): bool => $u === $user1 && $e === $targetList && $action === Table::ACTION_READ
        );

        $import = $this->createImport($aclManager, $em, $user1);
        $import->setEntityType('Contact');
        $checkMethod = new ReflectionMethod($import, 'checkNonRelationLinkFields');

        // 1. Authorized user1 passes targetList check.
        $entity = $this->createContactEntity(['targetListId' => 'tl-shared']);
        $checkMethod->invoke($import, $entity);
        $this->addToAssertionCount(1);

        // 2. Switching to unauthorized user2 via setUser() MUST fail closed with Forbidden.
        $import->setUser($user2);
        $caughtDeniedUser2 = false;
        try {
            $checkMethod->invoke($import, $entity);
        } catch (Forbidden) {
            $caughtDeniedUser2 = true;
        }
        $this->assertTrue($caughtDeniedUser2, 'Unauthorized user2 must be rejected for targetListId after setUser().');

        // 3. Field with importDisabled=true MUST be rejected with Forbidden even for user1.
        $import->setUser($user1);
        $disabledEntity = $this->createContactEntity(['disabledLinkId' => 'acc-1']);
        $caughtDisabled = false;
        try {
            $checkMethod->invoke($import, $disabledEntity);
        } catch (Forbidden) {
            $caughtDisabled = true;
        }
        $this->assertTrue($caughtDisabled, 'Non-relation link field with importDisabled=true must throw Forbidden.');

        // 4. Denied targetLists link EDIT ACL MUST throw Forbidden before reading TargetList.
        $aclNoLinkEdit = $this->createMock(AclManager::class);
        $aclNoLinkEdit->method('checkField')->willReturn(true);
        $aclNoLinkEdit->method('checkLink')->with($user1, 'Contact', 'targetLists', Table::ACTION_EDIT)->willReturn(false);

        $emNeverRead = $this->createMock(EntityManager::class);
        $emNeverRead->method('getDefs')->willReturn($defs);
        $emNeverRead->expects($this->never())->method('getEntityById');

        $importNoLinkEdit = $this->createImport($aclNoLinkEdit, $emNeverRead, $user1);
        $importNoLinkEdit->setEntityType('Contact');

        $this->expectException(Forbidden::class);
        $checkMethod->invoke($importNoLinkEdit, $entity);
    }

    public function testSetUserClearsLinkCheckValidationAndCustomAssignmentCheckerCaches(): void
    {
        $user1 = $this->createMock(User::class);
        $user2 = $this->createMock(User::class);

        $acl1 = $this->createMock(Acl::class);
        $acl2 = $this->createMock(Acl::class);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->willReturnCallback(
            static fn (User $u): Acl => $u === $user1 ? $acl1 : $acl2
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed =>
                $path === ['aclDefs', 'Contact', 'assignmentCheckerClassName'] ? AssignmentChecker::class : null
        );

        $linkCheck1 = $this->createMock(LinkCheck::class);
        $linkCheck2 = $this->createMock(LinkCheck::class);
        $validator1 = $this->createMock(FieldValidationManager::class);
        $validator2 = $this->createMock(FieldValidationManager::class);
        $checker1 = $this->createMock(AssignmentChecker::class);
        $checker1->expects($this->exactly(2))->method('check')->with($user1, $this->anything())->willReturn(true);
        $checker2 = $this->createMock(AssignmentChecker::class);
        $checker2->expects($this->once())->method('check')->with($user2, $this->anything())->willReturn(false);

        $linkCheckCalls = 0;
        $validatorCalls = 0;
        $checkerCalls = 0;

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static function (string $className) use (
                &$linkCheckCalls,
                &$validatorCalls,
                &$checkerCalls,
                $linkCheck1,
                $linkCheck2,
                $validator1,
                $validator2,
                $checker1,
                $checker2,
            ): object {
                return match ($className) {
                    LinkCheck::class => (++$linkCheckCalls === 1) ? $linkCheck1 : $linkCheck2,
                    FieldValidationManager::class => (++$validatorCalls === 1) ? $validator1 : $validator2,
                    AssignmentChecker::class => (++$checkerCalls === 1) ? $checker1 : $checker2,
                    default => throw new \RuntimeException("Unexpected class: {$className}"),
                };
            }
        );

        $import = $this->createImport(
            $aclManager,
            $this->createMock(EntityManager::class),
            $user1,
            $metadata,
            $injectableFactory,
        );

        $getLinkCheck = new ReflectionMethod($import, 'getLinkCheck');
        $getValidator = new ReflectionMethod($import, 'getUserFieldValidationManager');
        $checkAssignment = new ReflectionMethod($import, 'checkAssignment');

        $entity = $this->createContactEntity([]);

        // Cached within the same user across repeated invocations.
        $this->assertSame($linkCheck1, $getLinkCheck->invoke($import));
        $this->assertSame($linkCheck1, $getLinkCheck->invoke($import));
        $this->assertSame($validator1, $getValidator->invoke($import));
        $this->assertSame($validator1, $getValidator->invoke($import));
        $this->assertTrue($checkAssignment->invoke($import, $entity));
        $this->assertTrue($checkAssignment->invoke($import, $entity));
        $this->assertSame(1, $linkCheckCalls);
        $this->assertSame(1, $validatorCalls);
        $this->assertSame(1, $checkerCalls);

        // setUser($user2) MUST invalidate all three per-user caches.
        $import->setUser($user2);

        $this->assertSame($linkCheck2, $getLinkCheck->invoke($import));
        $this->assertSame($validator2, $getValidator->invoke($import));
        $this->assertFalse($checkAssignment->invoke($import, $entity));
        $this->assertSame(2, $linkCheckCalls);
        $this->assertSame(2, $validatorCalls);
        $this->assertSame(2, $checkerCalls);
    }
}
