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
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\Exceptions\Restricted;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Link;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportError;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\ImportFactory;
use Espo\Tools\Import\Jobs\RunIdle;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

class ImportUserAclAndCacheTest extends TestCase
{
    private function createImport(
        AclManager $aclManager,
        User $user,
        ?EntityManager $entityManager = null,
        ?Metadata $metadata = null,
        ?SystemRestriction $systemRestriction = null,
    ): Import {
        return new Import(
            $aclManager,
            $entityManager ?? $this->createMock(EntityManager::class),
            $metadata ?? $this->createMock(Metadata::class),
            $user,
            $this->createMock(FileStorageManager::class),
            $this->createMock(RecordServiceContainer::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $systemRestriction ?? $this->createMock(SystemRestriction::class),
            $this->createMock(AssignmentCheckerManager::class),
            $this->createMock(AssignmentCheckerHelper::class),
            $this->createMock(InjectableFactory::class),
            $this->createMock(SelectBuilderFactory::class),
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

    public function testProcessAdditionalAccessCheckBlocksSuperAdminSystemAndSystemRestrictedUsers(): void
    {
        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-1');

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->exactly(4))
            ->method('createEntity')
            ->with(ImportError::ENTITY_TYPE, $this->callback(
                static fn (array $data): bool => ($data['type'] ?? null) === ImportError::TYPE_NO_ACCESS
            ));

        $systemRestriction = $this->createMock(SystemRestriction::class);
        $systemRestriction->method('assertUpdate')->willReturnCallback(
            static function (User $u): void {
                if ($u->getId() === 'restricted-user') {
                    throw new Restricted('Restricted user');
                }
            }
        );

        $import = $this->createImport(
            $this->createMock(AclManager::class),
            $this->createMock(User::class),
            $em,
            null,
            $systemRestriction,
        );
        $check = new ReflectionMethod($import, 'processAdditionalAccessCheck');

        $blockedCases = [
            'new super-admin' => $this->createRealUser(['type' => User::TYPE_SUPER_ADMIN]),
            'new system user' => $this->createRealUser(['type' => User::TYPE_SYSTEM]),
            'downgrading fetched super-admin' => (function (): User {
                $u = $this->createRealUser(['id' => 'u-sa', 'type' => User::TYPE_SUPER_ADMIN], asFetched: true);
                $u->set('type', User::TYPE_REGULAR);

                return $u;
            })(),
            'systemRestriction denied' => $this->createRealUser(['id' => 'restricted-user', 'type' => User::TYPE_REGULAR]),
        ];

        $errorIndex = 0;
        foreach ($blockedCases as $label => $targetUser) {
            $caught = false;
            try {
                $check->invokeArgs($import, [$targetUser, $importEntity, ['row'], 0, &$errorIndex]);
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue($caught, "Expected Forbidden for processAdditionalAccessCheck case: {$label}");
        }
        $this->assertSame(4, $errorIndex);

        // Regular unrestricted user passes without error.
        $allowedUser = $this->createRealUser(['id' => 'u-regular', 'type' => User::TYPE_REGULAR]);
        $check->invokeArgs($import, [$allowedUser, $importEntity, ['row'], 1, &$errorIndex]);
        $this->assertSame(4, $errorIndex);
    }

    public function testApplyAclStripsRestrictedSyntheticAndForbiddenAttributesAndEnforcesScopes(): void
    {
        $user = $this->createMock(User::class);

        $phoneAttr = $this->createMock(AttributeDefs::class);
        $phoneAttr->method('getParam')->with('fieldType')->willReturn(FieldType::PHONE);

        $foreignAttr = $this->createMock(AttributeDefs::class);
        $foreignAttr->method('getType')->willReturn(AttributeType::FOREIGN);

        $relateField = $this->createMock(FieldDefs::class);
        $relateField->method('getParam')->with('relateOnImport')->willReturn(true);

        $userDefs = $this->createMock(EntityDefs::class);
        $userDefs->method('getFieldList')->willReturn([]);
        $userDefs->method('hasAttribute')->willReturnCallback(
            static fn (string $a): bool => $a === 'phoneNumber'
        );
        $userDefs->method('getAttribute')->with('phoneNumber')->willReturn($phoneAttr);
        $userDefs->method('tryGetAttribute')->willReturnCallback(
            static fn (string $a): ?AttributeDefs => $a === 'accountCode' ? $foreignAttr : null
        );
        $userDefs->method('tryGetField')->willReturnCallback(
            static fn (string $f): ?FieldDefs => $f === 'accountCode' ? $relateField : null
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(User::ENTITY_TYPE)->willReturn($userDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed =>
                $path === ['entityDefs', User::ENTITY_TYPE, 'fields', 'phoneNumber', 'typeList']
                    ? ['Mobile', 'Office']
                    : null
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->with($user, User::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn([
            'emailAddress',
            'phoneNumber',
            'accountCode',
            'createdById',
        ]);
        $aclManager->method('checkField')->with($user, User::ENTITY_TYPE, 'accountCode')->willReturn(true);
        $aclManager->method('checkScope')->willReturn(true);

        $systemRestriction = $this->createMock(SystemRestriction::class);
        $systemRestriction->method('checkEntityTypeWrite')->with(User::ENTITY_TYPE)->willReturn(true);

        $import = $this->createImport($aclManager, $user, $em, $metadata, $systemRestriction);
        $import->setEntityType(User::ENTITY_TYPE);

        $applyAcl = new ReflectionMethod($import, 'applyAcl');
        $attributeList = [
            'userName',
            'password',
            'passwordConfirm',
            'deleted',
            'deleteId',
            'versionNumber',
            'emailAddress2',
            'phoneNumberMobile',
            'accountCode',
            'createdById',
            123,
        ];
        $applyAcl->invokeArgs($import, [&$attributeList]);

        $this->assertSame([
            'userName',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            'accountCode',
            '',
            '',
        ], $attributeList);

        // filterValuesMap must also strip id, password, deleted, and edit-forbidden attributes.
        $filterValues = new ReflectionMethod($import, 'filterValuesMap');
        $filtered = $filterValues->invoke($import, (object) [
            'id' => 'forced-id',
            'userName' => 'alice',
            'password' => 'secret',
            'deleted' => true,
            'createdById' => 'other-user',
        ]);
        $this->assertSame(['userName' => 'alice'], get_object_vars($filtered));

        // Missing Import scope -> Forbidden.
        $aclNoImport = $this->createMock(AclManager::class);
        $aclNoImport->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoImport->method('checkScope')->willReturnCallback(
            static fn (User $u, string $scope): bool => $scope !== ImportEntity::ENTITY_TYPE
        );
        $importNoScope = $this->createImport($aclNoImport, $user, $em, $metadata, $systemRestriction);
        $importNoScope->setEntityType(User::ENTITY_TYPE);

        $attrs2 = ['userName'];
        $this->expectException(Forbidden::class);
        $applyAcl->invokeArgs($importNoScope, [&$attrs2]);
    }

    public function testProcessForeignAttributeBlocksEditForbiddenCreatedByIdBeforeForeignQuery(): void
    {
        $user = $this->createMock(User::class);

        $accountDefs = $this->createMock(EntityDefs::class);
        $accountDefs->method('getFieldList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($accountDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->expects($this->never())->method('getRDBRepository');
        $em->expects($this->never())->method('getEntityById');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')
            ->with($user, 'Account', Table::ACTION_EDIT)
            ->willReturn(['createdById', 'createdByName']);
        $aclManager->expects($this->never())->method('tryCheck');

        $import = $this->createImport($aclManager, $user, $em);
        $import->setEntityType('Account');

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

        $processForeign = new ReflectionMethod($import, 'processForeignAttribute');
        $processForeign->invoke($import, $existingEntity, 'createdByName');

        $this->assertSame(
            'orig-user',
            $existingEntity->get('createdById'),
            'processForeignAttribute must not resolve or overwrite edit-forbidden createdById.'
        );
    }

    public function testGetAttachmentEnforcesRoleAndOwnershipIncludingScopedAdmin(): void
    {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getRole')->willReturn(Import::FILE_ROLE);
        $attachment->method('getCreatedBy')->willReturn(Link::create('owner-1'));

        $wrongRoleAttachment = $this->createMock(Attachment::class);
        $wrongRoleAttachment->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);

        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('getById')->willReturnMap([
            ['att-1', $attachment],
            ['att-wrong', $wrongRoleAttachment],
        ]);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);

        // 1. Wrong attachment role -> Error.
        $owner = $this->createMock(User::class);
        $owner->method('getId')->willReturn('owner-1');
        $owner->method('isEffectiveAdmin')->willReturn(false);
        $owner->method('isSystem')->willReturn(false);

        $importWrongRole = $this->createImport($this->createMock(AclManager::class), $owner, $em);
        $importWrongRole->setAttachmentId('att-wrong');
        $getAttachment = new ReflectionMethod($importWrongRole, 'getAttachment');

        $caughtWrongRole = false;
        try {
            $getAttachment->invoke($importWrongRole);
        } catch (Error) {
            $caughtWrongRole = true;
        }
        $this->assertTrue($caughtWrongRole);

        // 2. Non-owner / scoped admin (isEffectiveAdmin=false) -> Forbidden.
        $scopedAdmin = $this->createMock(User::class);
        $scopedAdmin->method('getId')->willReturn('other-user');
        $scopedAdmin->method('isEffectiveAdmin')->willReturn(false);
        $scopedAdmin->method('isSystem')->willReturn(false);

        $importScoped = $this->createImport($this->createMock(AclManager::class), $scopedAdmin, $em);
        $importScoped->setAttachmentId('att-1');

        $caughtForbidden = false;
        try {
            $getAttachment->invoke($importScoped);
        } catch (Forbidden) {
            $caughtForbidden = true;
        }
        $this->assertTrue($caughtForbidden, 'Scoped admin lacking effective admin must not read another user import file.');

        // 3. Owner succeeds.
        $importOwner = $this->createImport($this->createMock(AclManager::class), $owner, $em);
        $importOwner->setAttachmentId('att-1');
        $this->assertSame($attachment, $getAttachment->invoke($importOwner));

        // 4. Effective admin succeeds even when not owner.
        $effectiveAdmin = $this->createMock(User::class);
        $effectiveAdmin->method('getId')->willReturn('admin-1');
        $effectiveAdmin->method('isEffectiveAdmin')->willReturn(true);
        $effectiveAdmin->method('isSystem')->willReturn(false);

        $importAdmin = $this->createImport($this->createMock(AclManager::class), $effectiveAdmin, $em);
        $importAdmin->setAttachmentId('att-1');
        $this->assertSame($attachment, $getAttachment->invoke($importAdmin));
    }

    public function testRunIdleEnforcesUserStatusPortalScopesScopeAclMismatchesAndAtomicClaim(): void
    {
        $buildRunIdleMocks = function (
            ?User $loadedUser,
            int $claimRows = 1,
            string $storedEntityType = 'Account',
            string $storedFileId = 'att-1',
            bool $hasImportScope = true,
        ): array {
            $savedStatuses = [];
            $currentStatus = ImportEntity::STATUS_IN_PROCESS;

            $importEntity = $this->createMock(ImportEntity::class);
            $importEntity->method('get')->willReturnCallback(
                static function (string $attr) use (&$currentStatus, $storedEntityType, $storedFileId): mixed {
                    return match ($attr) {
                        'entityType' => $storedEntityType,
                        'fileId' => $storedFileId,
                        'status' => $currentStatus,
                        default => null,
                    };
                }
            );
            $importEntity->method('set')->willReturnCallback(
                static function (string $attr, mixed $val) use (&$currentStatus, &$savedStatuses, $importEntity): ImportEntity {
                    if ($attr === 'status' && is_string($val)) {
                        $currentStatus = $val;
                        $savedStatuses[] = $val;
                    }

                    return $importEntity;
                }
            );

            $importRepo = $this->createMock(RDBRepository::class);
            $importRepo->method('getById')->with('imp-1')->willReturn($importEntity);

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->method('getById')->with('u-1')->willReturn($loadedUser);

            $claimStmt = $this->createMock(PDOStatement::class);
            $claimStmt->method('rowCount')->willReturn($claimRows);

            $queryExecutor = $this->createMock(QueryExecutor::class);
            $queryExecutor->method('execute')->willReturn($claimStmt);

            $em = $this->createMock(EntityManager::class);
            $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
            $em->method('getQueryExecutor')->willReturn($queryExecutor);
            $em->method('getRDBRepositoryByClass')->willReturnMap([
                [ImportEntity::class, $importRepo],
                [User::class, $userRepo],
            ]);

            $aclManager = $this->createMock(AclManager::class);
            $aclManager->method('checkScope')->with($this->anything(), ImportEntity::ENTITY_TYPE)->willReturn($hasImportScope);

            $factory = $this->createMock(ImportFactory::class);

            return [
                'em' => $em,
                'aclManager' => $aclManager,
                'factory' => $factory,
                'savedStatuses' => &$savedStatuses,
            ];
        };

        $validJobData = JobData::create([
            'entityType' => 'Account',
            'attachmentId' => 'att-1',
            'importId' => 'imp-1',
            'importAttributeList' => ['name'],
            'userId' => 'u-1',
            'params' => (object) [],
            RunIdle::PARAM_USER_SCOPES => ['Account'],
        ]);

        // 1. Atomic claim returning 0 rows skips execution cleanly without invoking factory.
        $mClaim = $buildRunIdleMocks($this->createMock(User::class), claimRows: 0);
        $mClaim['factory']->expects($this->never())->method('create');
        (new RunIdle($mClaim['factory'], $mClaim['em'], $mClaim['aclManager']))->run($validJobData);

        // 2. Inactive user, portal user, missing user, revoked Import scope, and entityType/fileId mismatches fail closed and mark Failed.
        $inactiveUser = $this->createMock(User::class);
        $inactiveUser->method('isActive')->willReturn(false);
        $inactiveUser->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('isActive')->willReturn(true);
        $portalUser->method('isPortal')->willReturn(true);

        $activeUser = $this->createMock(User::class);
        $activeUser->method('isActive')->willReturn(true);
        $activeUser->method('isPortal')->willReturn(false);

        $failureCases = [
            'missing user' => [null, 'Account', 'att-1', true],
            'inactive user' => [$inactiveUser, 'Account', 'att-1', true],
            'portal user' => [$portalUser, 'Account', 'att-1', true],
            'revoked Import scope' => [$activeUser, 'Account', 'att-1', false],
            'entityType mismatch' => [$activeUser, 'Contact', 'att-1', true],
            'attachmentId mismatch' => [$activeUser, 'Account', 'att-other', true],
        ];

        foreach ($failureCases as $label => [$u, $storedType, $storedFile, $scopeOk]) {
            $m = $buildRunIdleMocks($u, 1, $storedType, $storedFile, $scopeOk);
            $m['factory']->expects($this->never())->method('create');
            $m['em']->expects($this->once())->method('saveEntity');

            $caught = false;
            try {
                (new RunIdle($m['factory'], $m['em'], $m['aclManager']))->run($validJobData);
            } catch (RuntimeException) {
                $caught = true;
            }
            $this->assertTrue($caught, "Expected RuntimeException for RunIdle failure case: {$label}");
            $this->assertSame([ImportEntity::STATUS_FAILED], $m['savedStatuses']);
        }

        // 3. Applies userScopes BEFORE checking Import scope ACL.
        $scopesApplied = false;
        $scopedUser = $this->createMock(User::class);
        $scopedUser->method('isActive')->willReturn(true);
        $scopedUser->method('isPortal')->willReturn(false);
        $scopedUser->expects($this->once())
            ->method('setScopes')
            ->with(['Account'])
            ->willReturnCallback(function () use (&$scopesApplied, $scopedUser): User {
                $scopesApplied = true;

                return $scopedUser;
            });

        $mScoped = $buildRunIdleMocks($scopedUser);
        $aclScoped = $this->createMock(AclManager::class);
        $aclScoped->expects($this->once())
            ->method('checkScope')
            ->with($scopedUser, ImportEntity::ENTITY_TYPE)
            ->willReturnCallback(static function () use (&$scopesApplied): bool {
                // Once scopes=['Account'] is applied, Import scope is no longer allowed.
                return !$scopesApplied;
            });
        $mScoped['factory']->expects($this->never())->method('create');

        $caughtScoped = false;
        try {
            (new RunIdle($mScoped['factory'], $mScoped['em'], $aclScoped))->run($validJobData);
        } catch (RuntimeException) {
            $caughtScoped = true;
        }
        $this->assertTrue($caughtScoped, 'RunIdle must apply userScopes BEFORE checking Import scope ACL.');
        $this->assertSame([ImportEntity::STATUS_FAILED], $mScoped['savedStatuses']);
    }
}
