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

namespace tests\unit\Espo\Tools\DataPrivacy;

use Closure;
use Espo\Controllers\DataPrivacy as DataPrivacyController;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\EmailAddress\AccessChecker as EmailAddressAccessChecker;
use Espo\Core\FieldProcessing\File\Saver as FileSaver;
use Espo\Core\FieldProcessing\PhoneNumber\AccessChecker as PhoneNumberAccessChecker;
use Espo\Core\FieldProcessing\Saver\Params as SaverParams;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\Repository;
use Espo\ORM\TransactionManager;
use Espo\Tools\DataPrivacy\Erasor;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DataPrivacySecurityTest extends TestCase
{
    private function createErasor(
        Acl $acl,
        Metadata $metadata,
        EntityManager $entityManager,
        ?ServiceContainer $serviceContainer = null,
        ?FieldUtil $fieldUtil = null,
        ?User $user = null,
        ?EmailAddressAccessChecker $emailChecker = null,
        ?PhoneNumberAccessChecker $phoneChecker = null,
    ): Erasor {
        $erasor = new Erasor(
            $serviceContainer ?? $this->createMock(ServiceContainer::class),
            $emailChecker ?? $this->createMock(EmailAddressAccessChecker::class),
            $phoneChecker ?? $this->createMock(PhoneNumberAccessChecker::class),
        );

        $erasor->setAcl($acl);
        $erasor->setMetadata($metadata);
        $erasor->setEntityManager($entityManager);
        $erasor->setFieldUtil($fieldUtil ?? $this->createMock(FieldUtil::class));
        $erasor->setUser($user ?? $this->createUserMock());

        return $erasor;
    }

    private function createUserMock(
        string $id = 'user-1',
        bool $isSuperAdmin = false,
        bool $isSystem = false,
        bool $isAdmin = false,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isSuperAdmin')->willReturn($isSuperAdmin);
        $user->method('isSystem')->willReturn($isSystem);
        $user->method('isAdmin')->willReturn($isAdmin || $isSuperAdmin);

        return $user;
    }

    /**
     * @param array<string, mixed> $metaMap
     */
    private function createMetadataFromMap(array $metaMap): Metadata
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array|string $path) use ($metaMap): mixed {
                $key = is_array($path) ? implode('.', $path) : $path;

                return $metaMap[$key] ?? null;
            }
        );

        return $metadata;
    }

    private function createAttachmentMock(
        string $id,
        ?string $parentType = null,
        ?string $parentId = null,
        ?string $relatedType = null,
        ?string $relatedId = null,
        ?string $targetField = null,
        ?string $role = null,
    ): Attachment {
        $att = $this->createMock(Attachment::class);
        $att->method('getId')->willReturn($id);
        $att->method('getParentType')->willReturn($parentType);
        $att->method('getParentId')->willReturn($parentId);
        $att->method('getRelatedType')->willReturn($relatedType);
        $att->method('getRelatedId')->willReturn($relatedId);
        $att->method('getTargetField')->willReturn($targetField);
        $att->method('getRole')->willReturn($role);
        $att->method('get')->willReturnCallback(
            static fn (string $k): mixed => match ($k) {
                'field' => $targetField,
                'role' => $role,
                'parentType' => $parentType,
                'parentId' => $parentId,
                'relatedType' => $relatedType,
                'relatedId' => $relatedId,
                default => null,
            }
        );

        return $att;
    }

    // -------------------------------------------------------------------------
    // 1. Controller: strict DATA_PRIVACY === LEVEL_YES, validation & happy path
    // -------------------------------------------------------------------------

    public function testControllerRejectsNonYesPermissionLevel(): void
    {
        foreach (['', Table::LEVEL_NO, 'not-set', 'team'] as $level) {
            $acl = $this->createMock(Acl::class);
            $acl->method('getPermissionLevel')
                ->with(Permission::DATA_PRIVACY)
                ->willReturn($level);

            $caught = false;

            try {
                new DataPrivacyController($this->createMock(Erasor::class), $acl);
            } catch (Forbidden) {
                $caught = true;
            }

            $this->assertTrue($caught, "Controller must reject dataPrivacyPermission='{$level}' with Forbidden.");
        }
    }

    public function testControllerRejectsNonStringUntrimmedAndMalformedFieldListWithBadRequest(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn(Table::LEVEL_YES);

        $erasor = $this->createMock(Erasor::class);
        $erasor->expects($this->never())->method('erase');

        $controller = new DataPrivacyController($erasor, $acl);

        $badPayloads = [
            'non-string entityType' => (object) ['entityType' => ['Contact'], 'id' => 'c1', 'fieldList' => ['emailAddress']],
            'untrimmed entityType' => (object) ['entityType' => ' Contact ', 'id' => 'c1', 'fieldList' => ['emailAddress']],
            'non-string id' => (object) ['entityType' => 'Contact', 'id' => 123, 'fieldList' => ['emailAddress']],
            'untrimmed id' => (object) ['entityType' => 'Contact', 'id' => ' c1 ', 'fieldList' => ['emailAddress']],
            'assoc fieldList' => (object) ['entityType' => 'Contact', 'id' => 'c1', 'fieldList' => ['a' => 'emailAddress']],
            'non-string field item' => (object) ['entityType' => 'Contact', 'id' => 'c1', 'fieldList' => [123]],
            'empty field item' => (object) ['entityType' => 'Contact', 'id' => 'c1', 'fieldList' => ['']],
            'untrimmed field item' => (object) ['entityType' => 'Contact', 'id' => 'c1', 'fieldList' => [' emailAddress ']],
        ];

        foreach ($badPayloads as $label => $body) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);
            $response = $this->createMock(Response::class);
            $response->expects($this->never())->method('writeBody');

            $caught = false;

            try {
                $controller->postActionErase($request, $response);
            } catch (BadRequest) {
                $caught = true;
            }

            $this->assertTrue($caught, "Expected BadRequest for controller payload: {$label}");
        }
    }

    public function testControllerPostActionEraseDelegatesValidPayloadAndWritesTrue(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn(Table::LEVEL_YES);

        $erasor = $this->createMock(Erasor::class);
        $erasor->expects($this->once())
            ->method('erase')
            ->with('Contact', 'c1', ['emailAddress', 'phoneNumber']);

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'entityType' => 'Contact',
            'id' => 'c1',
            'fieldList' => ['emailAddress', 'phoneNumber'],
        ]);

        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('writeBody')->with('true');

        $controller = new DataPrivacyController($erasor, $acl);
        $controller->postActionErase($request, $response);
    }

    // -------------------------------------------------------------------------
    // 2. Erasor: strict permission, scope ACL before DB, RDB/skipRebuild/entity flags
    // -------------------------------------------------------------------------

    public function testErasorRejectsNonYesPermissionLevelAndInvalidArguments(): void
    {
        $aclEmpty = $this->createMock(Acl::class);
        $aclEmpty->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn('');

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getEntityById');

        $erasor = $this->createErasor($aclEmpty, $this->createMock(Metadata::class), $em);

        $caughtPerm = false;
        try {
            $erasor->erase('Contact', 'c1', ['emailAddress']);
        } catch (Forbidden) {
            $caughtPerm = true;
        }
        $this->assertTrue($caughtPerm, 'Erasor must fail closed when dataPrivacyPermission !== yes.');

        $aclYes = $this->createMock(Acl::class);
        $aclYes->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $erasor2 = $this->createErasor($aclYes, $this->createMock(Metadata::class), $em);

        /** @var list<array{string, string, array<int|string, mixed>}> $invalidArgs */
        $invalidArgs = [
            ['', 'c1', ['emailAddress']],
            [' Contact ', 'c1', ['emailAddress']],
            ['Contact', '', ['emailAddress']],
            ['Contact', ' c1 ', ['emailAddress']],
            ['Contact', 'c1', []],
            ['Contact', 'c1', ['a' => 'emailAddress']],
            ['Contact', 'c1', ['']],
            ['Contact', 'c1', [' emailAddress ']],
        ];

        foreach ($invalidArgs as $idx => [$et, $id, $fields]) {
            $caughtBad = false;
            try {
                /** @var string[] $fields */
                $erasor2->erase($et, $id, $fields);
            } catch (BadRequest) {
                $caughtBad = true;
            }
            $this->assertTrue($caughtBad, "Expected BadRequest for Erasor invalid args #{$idx}.");
        }
    }

    public function testErasorChecksScopeAclBeforeDbFetchAndRejectsUnsupportedEntityTypes(): void
    {
        $aclNoScopeEdit = $this->createMock(Acl::class);
        $aclNoScopeEdit->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $aclNoScopeEdit->method('tryCheck')->willReturnMap([
            ['Contact', Table::ACTION_READ, true],
            ['Contact', Table::ACTION_EDIT, false],
        ]);

        $emNoFetch = $this->createMock(EntityManager::class);
        $emNoFetch->expects($this->never())->method('getEntityById');

        $erasor1 = $this->createErasor($aclNoScopeEdit, $this->createMetadataFromMap(['scopes.Contact.entity' => true]), $emNoFetch);
        $caughtOracle = false;
        try {
            $erasor1->erase('Contact', 'non-existent-id', ['emailAddress']);
        } catch (Forbidden) {
            $caughtOracle = true;
        }
        $this->assertTrue($caughtOracle, 'Scope ACL must run before DB fetch to prevent existence oracle.');

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $aclAll->method('tryCheck')->willReturn(true);

        $emStream = $this->createMock(EntityManager::class);
        $emStream->method('hasRepository')->with('Stream')->willReturn(false);
        $emStream->expects($this->never())->method('getEntityById');

        $emPref = $this->createMock(EntityManager::class);
        $emPref->method('hasRepository')->with('Preferences')->willReturn(true);
        $emPref->method('getRepository')->with('Preferences')->willReturn($this->createMock(Repository::class));
        $emPref->expects($this->never())->method('getEntityById');

        $emSettings = $this->createMock(EntityManager::class);
        $emSettings->method('hasRepository')->with('Settings')->willReturn(true);
        $emSettings->method('getRepository')->with('Settings')->willReturn($this->createMock(RDBRepository::class));
        $emSettings->expects($this->never())->method('getEntityById');

        $emJoin = $this->createMock(EntityManager::class);
        $emJoin->method('hasRepository')->with('EntityTeam')->willReturn(true);
        $emJoin->method('getRepository')->with('EntityTeam')->willReturn($this->createMock(RDBRepository::class));
        $emJoin->expects($this->never())->method('getEntityById');

        foreach ([
            ['Stream', $emStream, $this->createMetadataFromMap(['scopes.Stream.entity' => false])],
            ['Preferences', $emPref, $this->createMetadataFromMap(['scopes.Preferences.entity' => true])],
            ['Settings', $emSettings, $this->createMetadataFromMap(['scopes.Settings.entity' => true, 'entityDefs.Settings.skipRebuild' => true])],
            ['EntityTeam', $emJoin, $this->createMetadataFromMap([])],
        ] as [$scope, $emCase, $metaCase]) {
            $e = $this->createErasor($aclAll, $metaCase, $emCase);
            $caught = false;
            try {
                $e->erase($scope, 'id-1', ['name']);
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue($caught, "Erasor must reject unsupported scope '{$scope}' with Forbidden.");
        }
    }

    public function testErasorRequiresEntityReadAccessHandlesNotImplementedAndProtectsUsersViaEffectiveAdmin(): void
    {
        // Case 1: Entity has EDIT but lacks READ -> Forbidden (uses tryCheck, not check throwing NotImplemented).
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('c1');
        $entity->method('getEntityType')->willReturn('Contact');

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('Contact')->willReturn(true);
        $em->method('getRepository')->with('Contact')->willReturn($this->createMock(RDBRepository::class));
        $em->expects($this->once())->method('getEntityById')->with('Contact', 'c1')->willReturn($entity);
        $em->expects($this->never())->method('saveEntity');

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $acl->method('check')->willThrowException(new NotImplemented('Must use tryCheck'));
        $acl->method('tryCheck')->willReturnCallback(
            static function (string|Entity $subject, ?string $action) use ($entity): bool {
                if ($subject === $entity && $action === Table::ACTION_READ) {
                    return false;
                }

                return true;
            }
        );

        $erasor = $this->createErasor($acl, $this->createMetadataFromMap(['scopes.Contact.entity' => true]), $em);

        $caughtRead = false;
        try {
            $erasor->erase('Contact', 'c1', ['emailAddress']);
        } catch (Forbidden) {
            $caughtRead = true;
        }
        $this->assertTrue($caughtRead, 'Erasor must enforce entity READ access via tryCheck.');

        // Case 2: Protected Users — regular admin, non-admin, AND scope-restricted super-admin (checkAdmin=false).
        $superAdminTarget = $this->createUserMock('sa-1', isSuperAdmin: true);
        $systemTarget = $this->createUserMock('sys-1', isSystem: true);
        $adminTarget = $this->createUserMock('adm-target', isAdmin: true);

        $emUsers = $this->createMock(EntityManager::class);
        $emUsers->method('hasRepository')->with(User::ENTITY_TYPE)->willReturn(true);
        $emUsers->method('getRepository')->with(User::ENTITY_TYPE)->willReturn($this->createMock(RDBRepository::class));
        $emUsers->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'sa-1', $superAdminTarget],
            [User::ENTITY_TYPE, 'sys-1', $systemTarget],
            [User::ENTITY_TYPE, 'adm-target', $adminTarget],
        ]);
        $emUsers->expects($this->never())->method('saveEntity');

        $metaUsers = $this->createMetadataFromMap([
            'scopes.User.entity' => true,
            'entityDefs.User.fields.emailAddress.isPersonalData' => true,
        ]);

        // 2a. Regular effective admin cannot erase super-admin or system user.
        $aclAdmin = $this->createMock(Acl::class);
        $aclAdmin->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $aclAdmin->method('tryCheck')->willReturn(true);
        $aclAdmin->method('checkAdmin')->willReturn(true);

        $erasorAdmin = $this->createErasor($aclAdmin, $metaUsers, $emUsers, user: $this->createUserMock('admin-1', isAdmin: true));
        foreach (['sa-1', 'sys-1'] as $uid) {
            $caughtProtected = false;
            try {
                $erasorAdmin->erase(User::ENTITY_TYPE, $uid, ['emailAddress']);
            } catch (Forbidden) {
                $caughtProtected = true;
            }
            $this->assertTrue($caughtProtected, "Regular admin must be blocked from erasing protected User '{$uid}'.");
        }

        // 2b. Scope-restricted super-admin token (user->isSuperAdmin=true, user->isAdmin=true, BUT acl->checkAdmin()=false)
        // MUST be blocked from erasing both super-admin and admin User records!
        $aclRestricted = $this->createMock(Acl::class);
        $aclRestricted->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $aclRestricted->method('tryCheck')->willReturn(true);
        $aclRestricted->method('checkAdmin')->willReturn(false);

        $restrictedSuperAdmin = $this->createUserMock('sa-1', isSuperAdmin: true, isAdmin: true);
        $erasorRestricted = $this->createErasor($aclRestricted, $metaUsers, $emUsers, user: $restrictedSuperAdmin);

        foreach (['sa-1', 'adm-target'] as $uid) {
            $caughtScoped = false;
            try {
                $erasorRestricted->erase(User::ENTITY_TYPE, $uid, ['emailAddress']);
            } catch (Forbidden) {
                $caughtScoped = true;
            }
            $this->assertTrue($caughtScoped, "Scope-restricted token (checkAdmin=false) must be blocked from erasing '{$uid}'.");
        }
    }

    // -------------------------------------------------------------------------
    // 3. Erasor: exact exception types for isPersonalData, readOnly, unknown, READ & EDIT field ACLs
    // -------------------------------------------------------------------------

    public function testErasorRejectsNonPersonalDataReadOnlyUnknownReadForbiddenAndEditForbiddenFields(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('c1');
        $entity->method('getEntityType')->willReturn('Contact');

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasField')->willReturnCallback(
            static fn (string $f): bool => in_array($f, ['description', 'status', 'secretPii', 'editForbiddenPii', 'readOnlyPii'], true)
        );
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with('Contact')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('Contact')->willReturn(true);
        $em->method('getRepository')->with('Contact')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->with('Contact', 'c1')->willReturn($entity);
        $em->expects($this->never())->method('saveEntity');

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('loadAdditionalFields');
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Contact')->willReturn($recordService);

        $metadata = $this->createMetadataFromMap([
            'scopes.Contact.entity' => true,
            'entityDefs.Contact.fields.description.type' => FieldType::TEXT,
            'entityDefs.Contact.fields.description.isPersonalData' => false,
            'entityDefs.Contact.fields.status.type' => FieldType::ENUM,
            'entityDefs.Contact.fields.secretPii.type' => FieldType::VARCHAR,
            'entityDefs.Contact.fields.secretPii.isPersonalData' => true,
            'entityDefs.Contact.fields.editForbiddenPii.type' => FieldType::VARCHAR,
            'entityDefs.Contact.fields.editForbiddenPii.isPersonalData' => true,
            'entityDefs.Contact.fields.readOnlyPii.type' => FieldType::VARCHAR,
            'entityDefs.Contact.fields.readOnlyPii.isPersonalData' => true,
            'entityDefs.Contact.fields.readOnlyPii.readOnly' => true,
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturnMap([
            ['Contact', Table::ACTION_READ, ['secretPii']],
            ['Contact', Table::ACTION_EDIT, ['editForbiddenPii']],
        ]);

        $erasor = $this->createErasor($acl, $metadata, $em, $serviceContainer);

        // Unknown field -> specifically BadRequest.
        $caughtBad = false;
        try {
            $erasor->erase('Contact', 'c1', ['noSuchField']);
        } catch (BadRequest) {
            $caughtBad = true;
        }
        $this->assertTrue($caughtBad, 'Unknown field must throw BadRequest.');

        // Non-PII, read-only, READ-forbidden, and EDIT-forbidden -> specifically Forbidden.
        foreach ([
            'non-personal-data (false)' => ['description'],
            'non-personal-data (omitted)' => ['status'],
            'read-only personal data' => ['readOnlyPii'],
            'READ-forbidden personal data' => ['secretPii'],
            'EDIT-forbidden personal data' => ['editForbiddenPii'],
        ] as $label => $fields) {
            $caughtForbidden = false;
            try {
                $erasor->erase('Contact', 'c1', $fields);
            } catch (Forbidden) {
                $caughtForbidden = true;
            }
            $this->assertTrue($caughtForbidden, "Erasor must throw Forbidden for '{$label}'.");
        }
    }

    // -------------------------------------------------------------------------
    // 4. Erasor: strict attachment ownership/field/role, Phone + Email + MODIFIED_BY_ID, post-commit removal
    // -------------------------------------------------------------------------

    public function testErasorEnforcesStrictAttachmentOwnershipErasesEmailAndPhoneAndRemovesAttachmentsPostCommit(): void
    {
        $ormDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'avatarId' => ['type' => Entity::FOREIGN_ID],
                'wrongFieldFileId' => ['type' => Entity::FOREIGN_ID],
                'unownedFileId' => ['type' => Entity::FOREIGN_ID],
                'noteFileId' => ['type' => Entity::FOREIGN_ID],
                'inlineFileId' => ['type' => Entity::FOREIGN_ID],
                'idDocId' => ['type' => Entity::FOREIGN_ID],
                'documentsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'emailAddress' => ['type' => Entity::VARCHAR],
                'emailAddressData' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'phoneNumber' => ['type' => Entity::VARCHAR],
                'phoneNumberData' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [],
        ];

        $em = $this->createMock(EntityManager::class);

        $entity = new CoreEntity('Contact', $ormDefs, $em);
        $entity->set([
            'id' => 'c1',
            'avatarId' => 'att-foreign',
            'wrongFieldFileId' => 'att-wrong-field',
            'unownedFileId' => 'att-unowned',
            'noteFileId' => 'att-note-parent',
            'inlineFileId' => 'att-inline',
            'idDocId' => 'att-owned',
            'emailAddress' => 'alice@example.com',
            'emailAddressData' => [(object) ['emailAddress' => 'alice@example.com']],
            'phoneNumber' => '+15551234',
            'phoneNumberData' => [(object) ['phoneNumber' => '+15551234']],
        ]);
        $entity->setAsNotNew();

        $foreignAtt = $this->createAttachmentMock('att-foreign', 'Contact', 'other', 'Contact', 'other', 'avatar', Attachment::ROLE_ATTACHMENT);
        $wrongFieldAtt = $this->createAttachmentMock('att-wrong-field', null, null, 'Contact', 'c1', 'secretContract', Attachment::ROLE_ATTACHMENT);
        $unownedAtt = $this->createAttachmentMock('att-unowned', null, null, null, null, null, Attachment::ROLE_ATTACHMENT);
        $noteParentAtt = $this->createAttachmentMock('att-note-parent', 'Note', 'note-1', 'Contact', 'c1', null, Attachment::ROLE_ATTACHMENT);
        $inlineAtt = $this->createAttachmentMock('att-inline', null, null, 'Contact', 'c1', null, Attachment::ROLE_INLINE_ATTACHMENT);
        $ownedFileAtt = $this->createAttachmentMock('att-owned', null, null, 'Contact', 'c1', 'idDoc', Attachment::ROLE_ATTACHMENT);
        $multiOwnedAtt = $this->createAttachmentMock('att-multi-1', 'Contact', 'c1', null, null, 'documents', Attachment::ROLE_ATTACHMENT);
        $multiRelatedOnlyAtt = $this->createAttachmentMock('att-multi-no-parent', null, null, 'Contact', 'c1', 'documents', Attachment::ROLE_ATTACHMENT);

        $emailAddress = $this->createMock(EmailAddress::class);
        $emailAddress->method('getId')->willReturn('ea-1');
        $emailAddress->expects($this->once())->method('set')->with(Field::NAME, 'ERASED:ea-1');
        $emailAddress->expects($this->once())->method('setOptedOut')->with(true);

        $phoneNumber = $this->createMock(PhoneNumber::class);
        $phoneNumber->method('getId')->willReturn('pn-1');
        $phoneNumber->expects($this->once())->method('set')->with(Field::NAME, 'ERASED:pn-1');
        $phoneNumber->expects($this->once())->method('setOptedOut')->with(true);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasField')->willReturn(true);
        $entityDefs->method('hasRelation')->willReturnCallback(
            static fn (string $rel): bool => $rel === 'documents'
        );
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with('Contact')->willReturn($entityDefs);

        $multiRel = $this->createMock(RDBRelation::class);
        $multiRel->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$multiOwnedAtt, $multiRelatedOnlyAtt], Attachment::ENTITY_TYPE));

        $emailRel = $this->createMock(RDBRelation::class);
        $emailRel->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$emailAddress], EmailAddress::ENTITY_TYPE));

        $phoneRel = $this->createMock(RDBRelation::class);
        $phoneRel->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$phoneNumber], PhoneNumber::ENTITY_TYPE));

        $events = [];
        $tx = $this->createMock(TransactionManager::class);
        $tx->expects($this->once())->method('run')->willReturnCallback(
            static function (Closure $fn) use (&$events): mixed {
                $events[] = 'tx:start';
                $res = $fn();
                $events[] = 'tx:commit';

                return $res;
            }
        );

        $savedEmailWithMod = false;
        $savedPhoneWithMod = false;
        $savedTarget = null;
        $removedIds = [];

        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('hasRepository')->with('Contact')->willReturn(true);
        $em->method('getRepository')->with('Contact')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->willReturnMap([
            ['Contact', 'c1', $entity],
            [Attachment::ENTITY_TYPE, 'att-foreign', $foreignAtt],
            [Attachment::ENTITY_TYPE, 'att-wrong-field', $wrongFieldAtt],
            [Attachment::ENTITY_TYPE, 'att-unowned', $unownedAtt],
            [Attachment::ENTITY_TYPE, 'att-note-parent', $noteParentAtt],
            [Attachment::ENTITY_TYPE, 'att-inline', $inlineAtt],
            [Attachment::ENTITY_TYPE, 'att-owned', $ownedFileAtt],
            [Attachment::ENTITY_TYPE, 'att-multi-1', $multiOwnedAtt],
            [Attachment::ENTITY_TYPE, 'att-multi-no-parent', $multiRelatedOnlyAtt],
        ]);
        $em->method('getRelation')->willReturnCallback(
            static fn (Entity $e, string $link): RDBRelation => match ($link) {
                'documents' => $multiRel,
                Link::EMAIL_ADDRESSES => $emailRel,
                Link::PHONE_NUMBERS => $phoneRel,
                default => throw new RuntimeException("Unexpected link: {$link}"),
            }
        );
        $em->method('removeEntity')->willReturnCallback(
            static function (Entity $removed) use (&$removedIds, &$events): void {
                $events[] = 'remove:' . $removed->getId();
                $removedIds[] = $removed->getId();
            }
        );
        $em->method('saveEntity')->willReturnCallback(
            static function (Entity $saved, array $opts = []) use (
                $emailAddress,
                $phoneNumber,
                &$savedEmailWithMod,
                &$savedPhoneWithMod,
                &$savedTarget,
                &$events
            ): void {
                $modId = $opts[SaveOption::MODIFIED_BY_ID] ?? null;
                if ($saved === $emailAddress && $modId === 'user-1') {
                    $savedEmailWithMod = true;
                } elseif ($saved === $phoneNumber && $modId === 'user-1') {
                    $savedPhoneWithMod = true;
                } elseif (
                    $saved instanceof CoreEntity &&
                    $saved->getEntityType() === 'Contact' &&
                    $modId === 'user-1' &&
                    ($opts[FileSaver::SAVE_OPTION_SKIP_REMOVE_PREVIOUS] ?? false) === true
                ) {
                    $events[] = 'save:Contact';
                    $savedTarget = $saved;
                }
            }
        );

        $metadata = $this->createMetadataFromMap([
            'scopes.Contact.entity' => true,
            'entityDefs.Contact.fields.avatar.type' => FieldType::IMAGE,
            'entityDefs.Contact.fields.avatar.isPersonalData' => true,
            'entityDefs.Contact.fields.wrongFieldFile.type' => FieldType::FILE,
            'entityDefs.Contact.fields.wrongFieldFile.isPersonalData' => true,
            'entityDefs.Contact.fields.unownedFile.type' => FieldType::FILE,
            'entityDefs.Contact.fields.unownedFile.isPersonalData' => true,
            'entityDefs.Contact.fields.noteFile.type' => FieldType::FILE,
            'entityDefs.Contact.fields.noteFile.isPersonalData' => true,
            'entityDefs.Contact.fields.inlineFile.type' => FieldType::FILE,
            'entityDefs.Contact.fields.inlineFile.isPersonalData' => true,
            'entityDefs.Contact.fields.idDoc.type' => FieldType::FILE,
            'entityDefs.Contact.fields.idDoc.isPersonalData' => true,
            'entityDefs.Contact.fields.documents.type' => FieldType::ATTACHMENT_MULTIPLE,
            'entityDefs.Contact.fields.documents.isPersonalData' => true,
            'entityDefs.Contact.fields.emailAddress.type' => FieldType::EMAIL,
            'entityDefs.Contact.fields.emailAddress.isPersonalData' => true,
            'entityDefs.Contact.fields.phoneNumber.type' => FieldType::PHONE,
            'entityDefs.Contact.fields.phoneNumber.isPersonalData' => true,
        ]);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getActualAttributeList')->willReturnMap([
            ['Contact', 'avatar', ['avatarId']],
            ['Contact', 'wrongFieldFile', ['wrongFieldFileId']],
            ['Contact', 'unownedFile', ['unownedFileId']],
            ['Contact', 'noteFile', ['noteFileId']],
            ['Contact', 'inlineFile', ['inlineFileId']],
            ['Contact', 'idDoc', ['idDocId']],
            ['Contact', 'documents', ['documentsIds']],
            ['Contact', 'emailAddress', ['emailAddress']],
            ['Contact', 'phoneNumber', ['phoneNumber']],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $emailChecker = $this->createMock(EmailAddressAccessChecker::class);
        $emailChecker->method('checkEdit')->willReturn(true);
        $phoneChecker = $this->createMock(PhoneNumberAccessChecker::class);
        $phoneChecker->method('checkEdit')->willReturn(true);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->once())->method('loadAdditionalFields')->with($entity);
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Contact')->willReturn($recordService);

        $erasor = $this->createErasor(
            $acl,
            $metadata,
            $em,
            $serviceContainer,
            $fieldUtil,
            $this->createUserMock('user-1'),
            $emailChecker,
            $phoneChecker,
        );

        $erasor->erase('Contact', 'c1', [
            'avatar',
            'wrongFieldFile',
            'unownedFile',
            'noteFile',
            'inlineFile',
            'idDoc',
            'documents',
            'emailAddress',
            'emailAddress',
            'phoneNumber',
        ]);

        $this->assertTrue($savedEmailWithMod, 'EmailAddress must be saved with MODIFIED_BY_ID.');
        $this->assertTrue($savedPhoneWithMod, 'PhoneNumber must be saved with MODIFIED_BY_ID.');
        $this->assertInstanceOf(CoreEntity::class, $savedTarget);
        $this->assertNull($savedTarget->get('idDocId'));
        $this->assertNull($savedTarget->get('avatarId'));
        $this->assertFalse($savedTarget->has('emailAddress'));
        $this->assertFalse($savedTarget->has('emailAddressData'));
        $this->assertFalse($savedTarget->has('phoneNumber'));
        $this->assertFalse($savedTarget->has('phoneNumberData'));

        $this->assertSame(['att-owned', 'att-multi-1'], $removedIds);
        $this->assertSame(
            ['tx:start', 'save:Contact', 'tx:commit', 'remove:att-owned', 'remove:att-multi-1'],
            $events,
            'Attachments must only be removed AFTER transaction commit so rollbacks never unlink live files.'
        );
    }

    // -------------------------------------------------------------------------
    // 5. Transaction rollback safety & DeadlockException retry with clean cloned entity
    // -------------------------------------------------------------------------

    public function testErasorDoesNotUnlinkAttachmentsOnRollbackAndRetriesCleanlyOnDeadlock(): void
    {
        $ormDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'idDocId' => ['type' => Entity::FOREIGN_ID],
                'firstName' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ];

        $metadata = $this->createMetadataFromMap([
            'scopes.Contact.entity' => true,
            'entityDefs.Contact.fields.idDoc.type' => FieldType::FILE,
            'entityDefs.Contact.fields.idDoc.isPersonalData' => true,
            'entityDefs.Contact.fields.firstName.type' => FieldType::VARCHAR,
            'entityDefs.Contact.fields.firstName.isPersonalData' => true,
        ]);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getActualAttributeList')->willReturnMap([
            ['Contact', 'idDoc', ['idDocId']],
            ['Contact', 'firstName', ['firstName']],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasField')->willReturn(true);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with('Contact')->willReturn($entityDefs);

        $ownedAtt = $this->createAttachmentMock('att-owned', null, null, 'Contact', 'c1', 'idDoc', Attachment::ROLE_ATTACHMENT);

        // 5a. Rollback case: saveEntity throws -> attachment MUST NOT be removed!
        $emRollback = $this->createMock(EntityManager::class);
        $entityRollback = new CoreEntity('Contact', $ormDefs, $emRollback);
        $entityRollback->set(['id' => 'c1', 'idDocId' => 'att-owned', 'firstName' => 'Alice']);
        $entityRollback->setAsNotNew();

        $txRollback = $this->createMock(TransactionManager::class);
        $txRollback->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $emRollback->method('getTransactionManager')->willReturn($txRollback);
        $emRollback->method('hasRepository')->with('Contact')->willReturn(true);
        $emRollback->method('getRepository')->with('Contact')->willReturn($this->createMock(RDBRepository::class));
        $emRollback->method('getDefs')->willReturn($defs);
        $emRollback->method('getEntityById')->willReturnMap([
            ['Contact', 'c1', $entityRollback],
            [Attachment::ENTITY_TYPE, 'att-owned', $ownedAtt],
        ]);
        $emRollback->method('saveEntity')->willThrowException(new RuntimeException('DB save failed'));
        $emRollback->expects($this->never())->method('removeEntity');

        $recordService = $this->createMock(RecordService::class);
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Contact')->willReturn($recordService);

        $erasorRollback = $this->createErasor($acl, $metadata, $emRollback, $serviceContainer, $fieldUtil);

        $caughtErr = false;
        try {
            $erasorRollback->erase('Contact', 'c1', ['idDoc', 'firstName']);
        } catch (\Throwable $e) {
            $caughtErr = $e instanceof RuntimeException;
        }
        $this->assertTrue($caughtErr);

        // 5b. Deadlock retry case: attempt 1 mutates & updates fetched values then throws on commit;
        // attempt 2 MUST re-fetch a fresh ORM entity (no clone!) + call loadAdditionalFields()!
        $emRetry = $this->createMock(EntityManager::class);
        $entityAttempt1 = new CoreEntity('Contact', $ormDefs, $emRetry);
        $entityAttempt1->set(['id' => 'c1', 'idDocId' => 'att-owned', 'firstName' => 'Alice']);
        $entityAttempt1->setAsNotNew();

        $entityAttempt2 = new CoreEntity('Contact', $ormDefs, $emRetry);
        $entityAttempt2->set(['id' => 'c1', 'idDocId' => 'att-owned', 'firstName' => 'Alice']);
        $entityAttempt2->setAsNotNew();

        $contactFetchCount = 0;
        $attempt = 0;
        $txRetry = $this->createMock(TransactionManager::class);
        $txRetry->expects($this->once())->method('run')->willReturnCallback(
            static function (Closure $fn) use (&$attempt): mixed {
                try {
                    $attempt = 1;
                    $fn();
                } catch (RuntimeException) {
                    $attempt = 2;

                    return $fn();
                }

                return null;
            }
        );

        $savedOnAttempt1 = null;
        $savedOnAttempt2 = null;
        $changedOnAttempt2 = false;
        $removedOnRetry = [];

        $emRetry->method('getTransactionManager')->willReturn($txRetry);
        $emRetry->method('hasRepository')->with('Contact')->willReturn(true);
        $emRetry->method('getRepository')->with('Contact')->willReturn($this->createMock(RDBRepository::class));
        $emRetry->method('getDefs')->willReturn($defs);
        $emRetry->method('getEntityById')->willReturnCallback(
            static function (string $et, string $id) use (
                &$contactFetchCount,
                $entityAttempt1,
                $entityAttempt2,
                $ownedAtt
            ): ?Entity {
                if ($et === 'Contact' && $id === 'c1') {
                    $contactFetchCount++;

                    return $contactFetchCount === 1 ? $entityAttempt1 : $entityAttempt2;
                }
                if ($et === Attachment::ENTITY_TYPE && $id === 'att-owned') {
                    return $ownedAtt;
                }

                return null;
            }
        );
        $emRetry->method('saveEntity')->willReturnCallback(
            static function (Entity $saved, array $opts = []) use (
                &$attempt,
                &$savedOnAttempt1,
                &$savedOnAttempt2,
                &$changedOnAttempt2
            ): void {
                if ($attempt === 1) {
                    $savedOnAttempt1 = $saved;
                    $saved->updateFetchedValues();
                    throw new RuntimeException('Simulated deadlock on commit');
                }
                if ($attempt === 2) {
                    $savedOnAttempt2 = $saved;
                    $changedOnAttempt2 =
                        ($opts[FileSaver::SAVE_OPTION_SKIP_REMOVE_PREVIOUS] ?? false) === true &&
                        $saved->isAttributeChanged('firstName') &&
                        $saved->isAttributeChanged('idDocId') &&
                        $saved->get('firstName') === null &&
                        $saved->get('idDocId') === null;
                }
            }
        );
        $emRetry->method('removeEntity')->willReturnCallback(
            static function (Entity $removed) use (&$removedOnRetry): void {
                $removedOnRetry[] = $removed->getId();
            }
        );

        $retryRecordService = $this->createMock(RecordService::class);
        $retryRecordService->expects($this->exactly(2))->method('loadAdditionalFields');
        $retryServiceContainer = $this->createMock(ServiceContainer::class);
        $retryServiceContainer->method('get')->with('Contact')->willReturn($retryRecordService);

        $erasorRetry = $this->createErasor($acl, $metadata, $emRetry, $retryServiceContainer, $fieldUtil);
        $erasorRetry->erase('Contact', 'c1', ['idDoc', 'firstName']);

        $this->assertSame($entityAttempt1, $savedOnAttempt1, 'Attempt 1 must operate on original ORM entity without cloning.');
        $this->assertSame($entityAttempt2, $savedOnAttempt2, 'Attempt 2 must operate on freshly re-fetched ORM entity without cloning.');
        $this->assertTrue($changedOnAttempt2, 'Deadlock retry must re-fetch entity so attempt 2 sees dirty attributes and passes SAVE_OPTION_SKIP_REMOVE_PREVIOUS.');
        $this->assertSame(['att-owned'], $removedOnRetry, 'Owned attachment must be removed exactly once after successful retry commit.');

        // 5c. Shared attachment ID referenced by earlier mismatched FILE field ('avatar') AND legitimate owner ('documents')
        // MUST still be removed when 'documents' is evaluated (not prematurely skipped by $processedAttachmentIds).
        $emOverlap = $this->createMock(EntityManager::class);
        $overlapDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'avatarId' => ['type' => Entity::FOREIGN_ID],
                'documentsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [],
        ];
        $entityOverlap = new CoreEntity('Contact', $overlapDefs, $emOverlap);
        $entityOverlap->set(['id' => 'c1', 'avatarId' => 'att-shared']);
        $entityOverlap->setAsNotNew();

        $sharedAtt = $this->createAttachmentMock('att-shared', 'Contact', 'c1', null, null, 'documents', Attachment::ROLE_ATTACHMENT);

        $overlapEntityDefs = $this->createMock(EntityDefs::class);
        $overlapEntityDefs->method('hasField')->willReturn(true);
        $overlapEntityDefs->method('hasRelation')->willReturnCallback(static fn (string $r): bool => $r === 'documents');
        $overlapDefsMock = $this->createMock(Defs::class);
        $overlapDefsMock->method('tryGetEntity')->with('Contact')->willReturn($overlapEntityDefs);

        $overlapMultiRel = $this->createMock(RDBRelation::class);
        $overlapMultiRel->method('find')->willReturn(new EntityCollection([$sharedAtt], Attachment::ENTITY_TYPE));

        $txOverlap = $this->createMock(TransactionManager::class);
        $txOverlap->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $overlapRemoved = [];
        $emOverlap->method('getTransactionManager')->willReturn($txOverlap);
        $emOverlap->method('hasRepository')->with('Contact')->willReturn(true);
        $emOverlap->method('getRepository')->with('Contact')->willReturn($this->createMock(RDBRepository::class));
        $emOverlap->method('getDefs')->willReturn($overlapDefsMock);
        $emOverlap->method('getEntityById')->willReturnMap([
            ['Contact', 'c1', $entityOverlap],
            [Attachment::ENTITY_TYPE, 'att-shared', $sharedAtt],
        ]);
        $emOverlap->method('getRelation')->with($entityOverlap, 'documents')->willReturn($overlapMultiRel);
        $emOverlap->method('removeEntity')->willReturnCallback(
            static function (Entity $removed) use (&$overlapRemoved): void {
                $overlapRemoved[] = $removed->getId();
            }
        );

        $overlapMetadata = $this->createMetadataFromMap([
            'scopes.Contact.entity' => true,
            'entityDefs.Contact.fields.avatar.type' => FieldType::IMAGE,
            'entityDefs.Contact.fields.avatar.isPersonalData' => true,
            'entityDefs.Contact.fields.documents.type' => FieldType::ATTACHMENT_MULTIPLE,
            'entityDefs.Contact.fields.documents.isPersonalData' => true,
        ]);
        $overlapFieldUtil = $this->createMock(FieldUtil::class);
        $overlapFieldUtil->method('getActualAttributeList')->willReturnMap([
            ['Contact', 'avatar', ['avatarId']],
            ['Contact', 'documents', ['documentsIds']],
        ]);

        $erasorOverlap = $this->createErasor($acl, $overlapMetadata, $emOverlap, $serviceContainer, $overlapFieldUtil);
        $erasorOverlap->erase('Contact', 'c1', ['avatar', 'documents']);

        $this->assertSame(
            ['att-shared'],
            $overlapRemoved,
            'Earlier field mismatch must NOT prevent legitimate owning field from deleting its personal-data attachment.'
        );
    }

    // -------------------------------------------------------------------------
    // 6. File\Saver::removePrevious() strict ownership, field binding & role guards
    // -------------------------------------------------------------------------

    public function testFileSaverOwnershipFieldAndRoleGuardsOnRemovePrevious(): void
    {
        $runCase = function (Attachment $previousAttachment, bool $expectRemove, bool $skipRemovePrevious = false): void {
            $entity = $this->createMock(Entity::class);
            $entity->method('getId')->willReturn('c1');
            $entity->method('getEntityType')->willReturn('Contact');
            $entity->method('isAttributeChanged')->with('avatarId')->willReturn(true);
            $entity->method('get')->with('avatarId')->willReturn(null);
            $entity->method('getFetched')->with('avatarId')->willReturn($previousAttachment->getId());

            $relDefs = $this->createMock(RelationDefs::class);
            $relDefs->method('getType')->willReturn(Entity::BELONGS_TO);
            $relDefs->method('hasForeignEntityType')->willReturn(true);
            $relDefs->method('getForeignEntityType')->willReturn(Attachment::ENTITY_TYPE);

            $entityDefs = $this->createMock(EntityDefs::class);
            $entityDefs->method('getRelationNameList')->willReturn(['avatar']);
            $entityDefs->method('getRelation')->with('avatar')->willReturn($relDefs);
            $entityDefs->method('hasAttribute')->with('avatarId')->willReturn(true);

            $defs = $this->createMock(Defs::class);
            $defs->method('getEntity')->with('Contact')->willReturn($entityDefs);

            $em = $this->createMock(EntityManager::class);
            $em->method('getDefs')->willReturn($defs);
            $em->method('getEntityById')
                ->with(Attachment::ENTITY_TYPE, $previousAttachment->getId())
                ->willReturn($previousAttachment);

            if ($expectRemove) {
                $em->expects($this->once())->method('removeEntity')->with($previousAttachment);
            } else {
                $em->expects($this->never())->method('removeEntity');
            }

            $params = SaverParams::create();
            if ($skipRemovePrevious) {
                $params = $params->withRawOptions([FileSaver::SAVE_OPTION_SKIP_REMOVE_PREVIOUS => true]);
            }

            $saver = new FileSaver($em);
            $saver->process($entity, $params);
        };

        // Must BLOCK all 5 unsafe cases:
        $runCase($this->createAttachmentMock('att-foreign', null, null, 'Contact', 'other-contact', 'avatar', Attachment::ROLE_ATTACHMENT), false);
        $runCase($this->createAttachmentMock('att-wrong-field', null, null, 'Contact', 'c1', 'secretContract', Attachment::ROLE_ATTACHMENT), false);
        $runCase($this->createAttachmentMock('att-unowned', null, null, null, null, null, null), false);
        $runCase($this->createAttachmentMock('att-note-parent', 'Note', 'note-1', 'Contact', 'c1', null, Attachment::ROLE_ATTACHMENT), false);
        $runCase($this->createAttachmentMock('att-inline', null, null, 'Contact', 'c1', null, Attachment::ROLE_INLINE_ATTACHMENT), false);

        // Must ALLOW valid owned attachments (including FileTest.php where role=null, field=null, relatedType/Id set):
        $runCase($this->createAttachmentMock('att-valid-legacy', null, null, 'Contact', 'c1', null, null), true);
        $runCase($this->createAttachmentMock('att-valid-full', null, null, 'Contact', 'c1', 'avatar', Attachment::ROLE_ATTACHMENT), true);

        // Must SKIP removal when SAVE_OPTION_SKIP_REMOVE_PREVIOUS is true (defers physical unlink until post-commit):
        $runCase($this->createAttachmentMock('att-valid-deferred', null, null, 'Contact', 'c1', 'avatar', Attachment::ROLE_ATTACHMENT), false, true);
    }
}
