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
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\AppLogRecord;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\ExternalAccount;
use Espo\Entities\Integration;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\DataPrivacy\Erasor;
use PHPUnit\Framework\MockObject\MockObject;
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
                $parts = is_array($path) ? $path : explode('.', $path);
                $fullKey = implode('.', $parts);

                if (array_key_exists($fullKey, $metaMap)) {
                    return $metaMap[$fullKey];
                }

                // Resolve nested lookup when a prefix key stores an associative array
                // (e.g. 'entityDefs.Contact.fields' => ['emailAddress' => ['type' => 'email']]).
                for ($i = count($parts) - 1; $i >= 1; $i--) {
                    $prefix = implode('.', array_slice($parts, 0, $i));

                    if (!array_key_exists($prefix, $metaMap) || !is_array($metaMap[$prefix])) {
                        continue;
                    }

                    $cursor = $metaMap[$prefix];
                    $found = true;

                    foreach (array_slice($parts, $i) as $part) {
                        if (!is_array($cursor) || !array_key_exists($part, $cursor)) {
                            $found = false;
                            break;
                        }

                        $cursor = $cursor[$part];
                    }

                    if ($found) {
                        return $cursor;
                    }
                }

                return null;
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
        bool $isBeingUploaded = false,
    ): Attachment {
        $att = $this->createMock(Attachment::class);
        $att->method('getId')->willReturn($id);
        $att->method('getParentType')->willReturn($parentType);
        $att->method('getParentId')->willReturn($parentId);
        $att->method('getRelatedType')->willReturn($relatedType);
        $att->method('getRelatedId')->willReturn($relatedId);
        $att->method('getTargetField')->willReturn($targetField);
        $att->method('getRole')->willReturn($role);
        $att->method('isBeingUploaded')->willReturn($isBeingUploaded);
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

    /**
     * Creates a stub RDBRepository whose select()->forUpdate()->where()->findOne() returns $lockedEntity.
     *
     * @return RDBRepository<Entity>&MockObject
     */
    private function createLockingRepository(?Entity $lockedEntity): RDBRepository
    {
        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('select')->willReturnSelf();
        $sb->method('forUpdate')->willReturnSelf();
        $sb->method('where')->willReturnSelf();
        $sb->method('order')->willReturnSelf();
        $sb->method('findOne')->willReturn($lockedEntity);

        /** @var RDBRepository<Entity>&MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->willReturn($sb);

        return $repo;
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
    // 2. Erasor: DATA_PRIVACY permission, protected system entities, invalid field names
    // -------------------------------------------------------------------------

    public function testErasorRejectsNoPermissionProtectedSystemEntitiesAndInvalidFieldNames(): void
    {
        $aclNo = $this->createMock(Acl::class);
        $aclNo->method('getPermissionLevel')
            ->with(Permission::DATA_PRIVACY)
            ->willReturn(Table::LEVEL_NO);

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getEntityById');
        $em->expects($this->never())->method('getTransactionManager');

        $erasor = $this->createErasor($aclNo, $this->createMetadataFromMap([]), $em);

        $caughtPerm = false;
        try {
            $erasor->erase('Contact', 'c1', ['emailAddress']);
        } catch (Forbidden) {
            $caughtPerm = true;
        }
        $this->assertTrue($caughtPerm, 'Erasor must fail closed when dataPrivacyPermission === no.');

        $aclYes = $this->createMock(Acl::class);
        $aclYes->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $aclYes->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclYes->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclYes->method('checkLink')->willReturn(true);

        $meta = $this->createMetadataFromMap([
            'entityAcl.SystemAudit.systemWriteForbidden' => true,
            'entityDefs.Contact.fields' => [
                'emailAddress' => ['type' => FieldType::EMAIL],
            ],
        ]);

        $erasor2 = $this->createErasor($aclYes, $meta, $em);

        // Protected system entities must be rejected with Forbidden before touching DB.
        foreach ([
            Integration::ENTITY_TYPE,
            ExternalAccount::ENTITY_TYPE,
            Attachment::ENTITY_TYPE,
            AppLogRecord::ENTITY_TYPE,
            'SystemAudit',
        ] as $protectedEntityType) {
            $caughtProtected = false;
            try {
                $erasor2->erase($protectedEntityType, 'id-1', ['name']);
            } catch (Forbidden) {
                $caughtProtected = true;
            }
            $this->assertTrue($caughtProtected, "Erasor must block protected entity '{$protectedEntityType}'.");
        }

        // Empty / non-string / unknown field names must be rejected with Forbidden before touching DB.
        /** @var list<array<int, mixed>> $invalidFieldLists */
        $invalidFieldLists = [
            [''],
            [123],
            [' emailAddress '],
            ['noSuchField'],
        ];

        foreach ($invalidFieldLists as $idx => $fields) {
            $caughtInvalid = false;
            try {
                /** @var string[] $fields */
                $erasor2->erase('Contact', 'c1', $fields);
            } catch (Forbidden) {
                $caughtInvalid = true;
            }
            $this->assertTrue($caughtInvalid, "Expected Forbidden for Erasor invalid fieldList #{$idx}.");
        }
    }

    public function testErasorRequiresEntityEditAccessAndEnforcesImmutableEmailEffectiveAdminCheck(): void
    {
        // Case 1: Entity lacks EDIT access -> Forbidden after FOR UPDATE lock, never loads additional fields or saves.
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('c1');
        $entity->method('isNew')->willReturn(false);
        $entity->method('getEntityType')->willReturn('Contact');

        $tx = $this->createMock(TransactionManager::class);
        $tx->expects($this->once())->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRDBRepository')->with('Contact')->willReturn($this->createLockingRepository($entity));
        $em->expects($this->once())->method('getEntityById')->with('Contact', 'c1')->willReturn($entity);
        $em->expects($this->never())->method('saveEntity');

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('loadAdditionalFields');
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Contact')->willReturn($recordService);

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkLink')->willReturn(true);
        $acl->expects($this->once())
            ->method('check')
            ->with($entity, Table::ACTION_EDIT)
            ->willReturn(false);

        $meta = $this->createMetadataFromMap([
            'entityDefs.Contact.fields' => [
                'emailAddress' => ['type' => FieldType::EMAIL],
            ],
        ]);

        $erasor = $this->createErasor($acl, $meta, $em, $serviceContainer);

        $caughtEdit = false;
        try {
            $erasor->erase('Contact', 'c1', ['emailAddress']);
        } catch (Forbidden) {
            $caughtEdit = true;
        }
        $this->assertTrue($caughtEdit, 'Erasor must enforce entity EDIT access via acl->check().');

        // Case 2: Scope-restricted super-admin token (user->isSuperAdmin=true, user->isAdmin=true, BUT acl->checkAdmin()=false)
        // MUST be treated as non-admin when attempting to erase body of an immutable Sent Email!
        $sentEmail = $this->createMock(Email::class);
        $sentEmail->method('getId')->willReturn('em-1');
        $sentEmail->method('isNew')->willReturn(false);
        $sentEmail->method('getStatus')->willReturn(Email::STATUS_SENT);

        $txEmail = $this->createMock(TransactionManager::class);
        $txEmail->expects($this->once())->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $emEmail = $this->createMock(EntityManager::class);
        $emEmail->method('getTransactionManager')->willReturn($txEmail);
        $emEmail->method('getRDBRepositoryByClass')
            ->with(Email::class)
            ->willReturn($this->createLockingRepository($sentEmail));
        $emEmail->method('getEntityById')->with(Email::ENTITY_TYPE, 'em-1')->willReturn($sentEmail);
        $emEmail->expects($this->never())->method('saveEntity');

        $emailRecordService = $this->createMock(RecordService::class);
        $emailRecordService->expects($this->never())->method('loadAdditionalFields');
        $emailServiceContainer = $this->createMock(ServiceContainer::class);
        $emailServiceContainer->method('get')->with(Email::ENTITY_TYPE)->willReturn($emailRecordService);

        $aclRestricted = $this->createMock(Acl::class);
        $aclRestricted->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $aclRestricted->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclRestricted->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclRestricted->method('checkLink')->willReturn(true);
        $aclRestricted->method('check')->with($sentEmail, Table::ACTION_EDIT)->willReturn(true);
        $aclRestricted->method('checkAdmin')->willReturn(false);

        $metaEmail = $this->createMetadataFromMap([
            'entityDefs.Email.fields' => [
                'body' => ['type' => FieldType::TEXT],
            ],
        ]);

        $restrictedSuperAdmin = $this->createUserMock('sa-1', isSuperAdmin: true, isAdmin: true);
        $erasorRestricted = $this->createErasor(
            $aclRestricted,
            $metaEmail,
            $emEmail,
            $emailServiceContainer,
            user: $restrictedSuperAdmin,
        );

        $caughtScoped = false;
        try {
            $erasorRestricted->erase(Email::ENTITY_TYPE, 'em-1', ['body']);
        } catch (Forbidden) {
            $caughtScoped = true;
        }
        $this->assertTrue($caughtScoped, 'Scope-restricted token (checkAdmin=false) must be blocked from erasing immutable Sent Email body.');
    }

    // -------------------------------------------------------------------------
    // 3. Erasor: unknown, readOnlyAfterCreate, EDIT-forbidden field/attribute & EDIT-forbidden link ACLs
    // -------------------------------------------------------------------------

    public function testErasorRejectsUnknownReadOnlyAfterCreateAndEditForbiddenFieldsAttributesAndLinks(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getEntityById');
        $em->expects($this->never())->method('getTransactionManager');
        $em->expects($this->never())->method('saveEntity');

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->expects($this->never())->method('get');

        $metadata = $this->createMetadataFromMap([
            'entityDefs.Contact.fields' => [
                'editForbiddenField' => ['type' => FieldType::VARCHAR],
                'editForbiddenAttrField' => ['type' => FieldType::VARCHAR],
                'readOnlyAfterCreateField' => ['type' => FieldType::VARCHAR, 'readOnlyAfterCreate' => true],
                'forbiddenLinkEmail' => ['type' => FieldType::EMAIL],
                'forbiddenLinkFile' => ['type' => FieldType::FILE],
            ],
        ]);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getAttributeList')->willReturnCallback(
            static fn (string $et, string $f): array => match ($f) {
                'editForbiddenAttrField' => ['secretAttr'],
                'forbiddenLinkFile' => ['forbiddenLinkFileId'],
                default => [$f],
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $acl->method('getScopeForbiddenFieldList')
            ->with('Contact', Table::ACTION_EDIT)
            ->willReturn(['editForbiddenField']);
        $acl->method('getScopeForbiddenAttributeList')
            ->with('Contact', Table::ACTION_EDIT)
            ->willReturn(['secretAttr']);
        $acl->method('checkLink')->willReturnCallback(
            static fn (string $et, string $link, string $action): bool =>
                !($et === 'Contact' && $action === Table::ACTION_EDIT && in_array($link, [Link::EMAIL_ADDRESSES, 'forbiddenLinkFile'], true))
        );

        $erasor = $this->createErasor($acl, $metadata, $em, $serviceContainer, $fieldUtil);

        foreach ([
            'unknown field' => ['noSuchField'],
            'readOnlyAfterCreate field' => ['readOnlyAfterCreateField'],
            'EDIT-forbidden field' => ['editForbiddenField'],
            'EDIT-forbidden attribute' => ['editForbiddenAttrField'],
            'EDIT-forbidden emailAddresses link' => ['forbiddenLinkEmail'],
            'EDIT-forbidden file link' => ['forbiddenLinkFile'],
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
    // 4. Erasor: strict attachment ownership/field/role/uploading guards + Email/Phone/File in-tx erasure
    // -------------------------------------------------------------------------

    public function testErasorBlocksUnsafeAttachmentsAndErasesOwnedFilesEmailAndPhoneInTransaction(): void
    {
        $ormDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'avatarId' => ['type' => Entity::FOREIGN_ID],
                'idDocId' => ['type' => Entity::FOREIGN_ID],
                'documentsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'emailAddress' => ['type' => Entity::VARCHAR],
                'emailAddressData' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'phoneNumber' => ['type' => Entity::VARCHAR],
                'phoneNumberData' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [
                'documents' => ['type' => Entity::HAS_CHILDREN],
            ],
        ];

        $metadata = $this->createMetadataFromMap([
            'entityDefs.Contact.fields' => [
                'avatar' => ['type' => FieldType::IMAGE],
                'idDoc' => ['type' => FieldType::FILE],
                'documents' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
                'emailAddress' => ['type' => FieldType::EMAIL],
                'phoneNumber' => ['type' => FieldType::PHONE],
            ],
        ]);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getAttributeList')->willReturnCallback(
            static fn (string $et, string $f): array => match ($f) {
                'avatar' => ['avatarId'],
                'idDoc' => ['idDocId'],
                'documents' => ['documentsIds'],
                default => [$f],
            }
        );
        $fieldUtil->method('getActualAttributeList')->willReturnMap([
            ['Contact', 'avatar', ['avatarId']],
            ['Contact', 'idDoc', ['idDocId']],
            ['Contact', 'documents', ['documentsIds']],
            ['Contact', 'emailAddress', ['emailAddress']],
            ['Contact', 'phoneNumber', ['phoneNumber']],
        ]);

        // 4a. Single FILE/IMAGE field MUST throw Forbidden (fail closed) and never remove/save for unsafe attachments.
        $unsafeSingleCases = [
            'foreign entity' => $this->createAttachmentMock('att-foreign', 'Contact', 'other', 'Contact', 'other', 'avatar', Attachment::ROLE_ATTACHMENT),
            'mismatched field' => $this->createAttachmentMock('att-wrong-field', null, null, 'Contact', 'c1', 'secretContract', Attachment::ROLE_ATTACHMENT),
            'unowned' => $this->createAttachmentMock('att-unowned', null, null, null, null, null, Attachment::ROLE_ATTACHMENT),
            'wrong parent entity' => $this->createAttachmentMock('att-note-parent', 'Note', 'note-1', 'Contact', 'c1', null, Attachment::ROLE_ATTACHMENT),
            'still being uploaded' => $this->createAttachmentMock('att-uploading', null, null, 'Contact', 'c1', 'avatar', Attachment::ROLE_ATTACHMENT, isBeingUploaded: true),
        ];

        foreach ($unsafeSingleCases as $label => $unsafeAtt) {
            $emUnsafe = $this->createMock(EntityManager::class);
            $entityUnsafe = new CoreEntity('Contact', $ormDefs, $emUnsafe);
            $entityUnsafe->set(['id' => 'c1', 'avatarId' => $unsafeAtt->getId()]);
            $entityUnsafe->setAsNotNew();

            $txUnsafe = $this->createMock(TransactionManager::class);
            $txUnsafe->expects($this->once())->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

            $emUnsafe->method('getTransactionManager')->willReturn($txUnsafe);
            $emUnsafe->method('getRDBRepository')->with('Contact')->willReturn($this->createLockingRepository($entityUnsafe));
            $emUnsafe->method('getRDBRepositoryByClass')
                ->with(Attachment::class)
                ->willReturn($this->createLockingRepository($unsafeAtt));
            $emUnsafe->method('getEntityById')->with('Contact', 'c1')->willReturn($entityUnsafe);
            $emUnsafe->expects($this->never())->method('removeEntity');
            $emUnsafe->expects($this->never())->method('saveEntity');

            $aclUnsafe = $this->createMock(Acl::class);
            $aclUnsafe->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
            $aclUnsafe->method('getScopeForbiddenFieldList')->willReturn([]);
            $aclUnsafe->method('getScopeForbiddenAttributeList')->willReturn([]);
            $aclUnsafe->method('checkLink')->willReturn(true);
            $aclUnsafe->method('check')->with($entityUnsafe, Table::ACTION_EDIT)->willReturn(true);

            $rsUnsafe = $this->createMock(RecordService::class);
            $scUnsafe = $this->createMock(ServiceContainer::class);
            $scUnsafe->method('get')->with('Contact')->willReturn($rsUnsafe);

            $erasorUnsafe = $this->createErasor($aclUnsafe, $metadata, $emUnsafe, $scUnsafe, $fieldUtil);

            $caught = false;
            try {
                $erasorUnsafe->erase('Contact', 'c1', ['avatar']);
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue($caught, "Unsafe single attachment ({$label}) must throw Forbidden.");
        }

        // 4b. ATTACHMENT_MULTIPLE MUST block inline attachments for non-admin and being-uploaded attachments.
        foreach ([
            'inline attachment for non-admin' => $this->createAttachmentMock('att-inline', 'Contact', 'c1', null, null, 'documents', Attachment::ROLE_INLINE_ATTACHMENT),
            'uploading attachment' => $this->createAttachmentMock('att-up', 'Contact', 'c1', null, null, 'documents', Attachment::ROLE_ATTACHMENT, isBeingUploaded: true),
        ] as $label => $badMultiAtt) {
            $emBadMulti = $this->createMock(EntityManager::class);
            $entityBadMulti = new CoreEntity('Contact', $ormDefs, $emBadMulti);
            $entityBadMulti->set(['id' => 'c1']);
            $entityBadMulti->setAsNotNew();

            $entityDefsMock = $this->createMock(EntityDefs::class);
            $entityDefsMock->method('tryGetRelation')->with('documents')->willReturn(null);
            $defsMock = $this->createMock(Defs::class);
            $defsMock->method('getEntity')->with('Contact')->willReturn($entityDefsMock);

            $attSb = $this->createMock(RDBSelectBuilder::class);
            $attSb->method('forUpdate')->willReturnSelf();
            $attSb->method('where')->willReturnSelf();
            $attSb->method('order')->willReturnSelf();
            $attSb->method('find')->willReturn(new EntityCollection([$badMultiAtt], Attachment::ENTITY_TYPE));

            $attRepo = $this->createMock(RDBRepository::class);
            $attRepo->method('select')->willReturn($attSb);

            $txBadMulti = $this->createMock(TransactionManager::class);
            $txBadMulti->expects($this->once())->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

            $emBadMulti->method('getTransactionManager')->willReturn($txBadMulti);
            $emBadMulti->method('getDefs')->willReturn($defsMock);
            $emBadMulti->method('getRDBRepository')->with('Contact')->willReturn($this->createLockingRepository($entityBadMulti));
            $emBadMulti->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);
            $emBadMulti->method('getEntityById')->with('Contact', 'c1')->willReturn($entityBadMulti);
            $emBadMulti->expects($this->never())->method('removeEntity');
            $emBadMulti->expects($this->never())->method('saveEntity');

            $aclBadMulti = $this->createMock(Acl::class);
            $aclBadMulti->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
            $aclBadMulti->method('getScopeForbiddenFieldList')->willReturn([]);
            $aclBadMulti->method('getScopeForbiddenAttributeList')->willReturn([]);
            $aclBadMulti->method('checkLink')->willReturn(true);
            $aclBadMulti->method('check')->with($entityBadMulti, Table::ACTION_EDIT)->willReturn(true);
            $aclBadMulti->method('checkAdmin')->willReturn(false);

            $scBadMulti = $this->createMock(ServiceContainer::class);
            $scBadMulti->method('get')->with('Contact')->willReturn($this->createMock(RecordService::class));

            $erasorBadMulti = $this->createErasor($aclBadMulti, $metadata, $emBadMulti, $scBadMulti, $fieldUtil);

            $caught = false;
            try {
                $erasorBadMulti->erase('Contact', 'c1', ['documents']);
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue($caught, "Unsafe attachment-multiple ({$label}) must throw Forbidden.");
        }

        // 4c. Happy path: owned single file, attachmentMultiple (locked with FOR UPDATE + parentType/parentId/field),
        // emailAddress & phoneNumber erased cleanly inside transaction.
        $em = $this->createMock(EntityManager::class);

        $entity = new CoreEntity('Contact', $ormDefs, $em);
        $entity->set([
            'id' => 'c1',
            'idDocId' => 'att-owned',
            'emailAddress' => 'alice@example.com',
            'emailAddressData' => [(object) ['emailAddress' => 'alice@example.com']],
            'phoneNumber' => '+15551234',
            'phoneNumberData' => [(object) ['phoneNumber' => '+15551234']],
        ]);
        $entity->setAsNotNew();

        $ownedFileAtt = $this->createAttachmentMock('att-owned', null, null, 'Contact', 'c1', 'idDoc', Attachment::ROLE_ATTACHMENT);
        $multiOwnedAtt = $this->createAttachmentMock('att-multi-1', 'Contact', 'c1', null, null, 'documents', Attachment::ROLE_ATTACHMENT);

        $emailAddress = $this->createMock(EmailAddress::class);
        $emailAddress->method('getId')->willReturn('ea-1');
        $emailAddress->expects($this->once())->method('set')->with(Field::NAME, 'ERASED:ea-1');
        $emailAddress->expects($this->once())->method('setOptedOut')->with(true);

        $phoneNumber = $this->createMock(PhoneNumber::class);
        $phoneNumber->method('getId')->willReturn('pn-1');
        $phoneNumber->expects($this->once())->method('set')->with(Field::NAME, 'ERASED:pn-1');
        $phoneNumber->expects($this->once())->method('setOptedOut')->with(true);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetRelation')->with('documents')->willReturn(null);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($entityDefs);

        $emailRel = $this->createMock(RDBRelation::class);
        $emailRel->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$emailAddress], EmailAddress::ENTITY_TYPE));

        $phoneRel = $this->createMock(RDBRelation::class);
        $phoneRel->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$phoneNumber], PhoneNumber::ENTITY_TYPE));

        $capturedAttWhere = [];
        $attSb = $this->createMock(RDBSelectBuilder::class);
        $attSb->method('forUpdate')->willReturnSelf();
        $attSb->method('order')->willReturnSelf();
        $attSb->method('where')->willReturnCallback(
            static function (array $where) use ($attSb, &$capturedAttWhere): RDBSelectBuilder {
                $capturedAttWhere[] = $where;

                return $attSb;
            }
        );
        $attSb->method('findOne')->willReturn($ownedFileAtt);
        $attSb->method('find')->willReturn(new EntityCollection([$multiOwnedAtt], Attachment::ENTITY_TYPE));

        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('select')->willReturn($attSb);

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

        $savedEmail = false;
        $savedPhone = false;
        $savedTarget = null;
        $removedIds = [];

        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Contact')->willReturn($this->createLockingRepository($entity));
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);
        $em->method('getEntityById')->with('Contact', 'c1')->willReturn($entity);
        $em->method('getRelation')->willReturnCallback(
            static fn (Entity $e, string $link): RDBRelation => match ($link) {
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
            static function (Entity $saved) use (
                $emailAddress,
                $phoneNumber,
                &$savedEmail,
                &$savedPhone,
                &$savedTarget,
                &$events
            ): void {
                if ($saved === $emailAddress) {
                    $savedEmail = true;
                } elseif ($saved === $phoneNumber) {
                    $savedPhone = true;
                } elseif ($saved instanceof CoreEntity && $saved->getEntityType() === 'Contact') {
                    $events[] = 'save:Contact';
                    $savedTarget = $saved;
                }
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('check')->with($entity, Table::ACTION_EDIT)->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);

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
            'idDoc',
            'documents',
            'emailAddress',
            'phoneNumber',
        ]);

        $this->assertTrue($savedEmail, 'EmailAddress must be saved after erasure.');
        $this->assertTrue($savedPhone, 'PhoneNumber must be saved after erasure.');
        $this->assertInstanceOf(CoreEntity::class, $savedTarget);
        $this->assertNull($savedTarget->get('idDocId'));
        $this->assertFalse($savedTarget->has('emailAddress'));
        $this->assertFalse($savedTarget->has('emailAddressData'));
        $this->assertFalse($savedTarget->has('phoneNumber'));
        $this->assertFalse($savedTarget->has('phoneNumberData'));

        $this->assertSame(['att-owned', 'att-multi-1'], $removedIds);
        // Verify FOR UPDATE query on attachmentMultiple scoped strictly to parentType/parentId/field
        $this->assertSame(
            [
                Attribute::DELETED => false,
                'parentType' => 'Contact',
                'parentId' => 'c1',
                'field' => 'documents',
            ],
            $capturedAttWhere[1] ?? null
        );
        $this->assertSame(
            ['tx:start', 'remove:att-owned', 'remove:att-multi-1', 'save:Contact', 'tx:commit'],
            $events,
            'Attachments must be locked FOR UPDATE and removed inside the transaction (physical file cleanup deferred via RemoveFile after-commit hook).'
        );
    }

    // -------------------------------------------------------------------------
    // 5. DeadlockException retry re-fetches fresh ORM entity & reloads additional fields inside transaction
    // -------------------------------------------------------------------------

    public function testErasorRetriesCleanlyOnDeadlockByRefetchingFreshEntity(): void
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
            'entityDefs.Contact.fields' => [
                'idDoc' => ['type' => FieldType::FILE],
                'firstName' => ['type' => FieldType::VARCHAR],
            ],
        ]);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getAttributeList')->willReturnCallback(
            static fn (string $et, string $f): array => $f === 'idDoc' ? ['idDocId'] : [$f]
        );
        $fieldUtil->method('getActualAttributeList')->willReturnMap([
            ['Contact', 'idDoc', ['idDocId']],
            ['Contact', 'firstName', ['firstName']],
        ]);

        $ownedAtt = $this->createAttachmentMock('att-owned', null, null, 'Contact', 'c1', 'idDoc', Attachment::ROLE_ATTACHMENT);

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
        $removedOnAttempts = [];

        $emRetry->method('getTransactionManager')->willReturn($txRetry);
        $emRetry->method('getRDBRepository')->with('Contact')->willReturn($this->createLockingRepository($entityAttempt1));
        $emRetry->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($this->createLockingRepository($ownedAtt));
        $emRetry->method('getEntityById')->willReturnCallback(
            static function (string $et, string $id) use (
                &$contactFetchCount,
                $entityAttempt1,
                $entityAttempt2,
            ): ?Entity {
                if ($et === 'Contact' && $id === 'c1') {
                    $contactFetchCount++;

                    return $contactFetchCount === 1 ? $entityAttempt1 : $entityAttempt2;
                }

                return null;
            }
        );
        $emRetry->method('saveEntity')->willReturnCallback(
            static function (Entity $saved) use (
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
                        $saved->isAttributeChanged('firstName') &&
                        $saved->isAttributeChanged('idDocId') &&
                        $saved->get('firstName') === null &&
                        $saved->get('idDocId') === null;
                }
            }
        );
        $emRetry->method('removeEntity')->willReturnCallback(
            static function (Entity $removed) use (&$attempt, &$removedOnAttempts): void {
                $removedOnAttempts[] = $attempt . ':' . $removed->getId();
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::DATA_PRIVACY)->willReturn(Table::LEVEL_YES);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('check')->willReturn(true);

        $retryRecordService = $this->createMock(RecordService::class);
        $retryRecordService->expects($this->exactly(2))->method('loadAdditionalFields');
        $retryServiceContainer = $this->createMock(ServiceContainer::class);
        $retryServiceContainer->method('get')->with('Contact')->willReturn($retryRecordService);

        $erasorRetry = $this->createErasor($acl, $metadata, $emRetry, $retryServiceContainer, $fieldUtil);
        $erasorRetry->erase('Contact', 'c1', ['idDoc', 'firstName']);

        $this->assertSame($entityAttempt1, $savedOnAttempt1, 'Attempt 1 must operate on original ORM entity without cloning.');
        $this->assertSame($entityAttempt2, $savedOnAttempt2, 'Attempt 2 must operate on freshly re-fetched ORM entity without cloning.');
        $this->assertTrue($changedOnAttempt2, 'Deadlock retry must re-fetch entity so attempt 2 sees dirty attributes.');
        $this->assertSame(['1:att-owned', '2:att-owned'], $removedOnAttempts, 'Retry attempt must re-run in-transaction attachment removal cleanly.');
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

        // Must BLOCK all unsafe cases:
        $runCase($this->createAttachmentMock('att-foreign', null, null, 'Contact', 'other-contact', 'avatar', Attachment::ROLE_ATTACHMENT), false);
        $runCase($this->createAttachmentMock('att-wrong-field', null, null, 'Contact', 'c1', 'secretContract', Attachment::ROLE_ATTACHMENT), false);
        $runCase($this->createAttachmentMock('att-unowned', null, null, null, null, null, null), false);
        $runCase($this->createAttachmentMock('att-type-hint-only', 'Contact', null, null, null, 'avatar', Attachment::ROLE_ATTACHMENT), false);
        $runCase($this->createAttachmentMock('att-pending-note-parent-hint', 'Note', null, 'Contact', 'c1', null, Attachment::ROLE_ATTACHMENT), false);
        $runCase($this->createAttachmentMock('att-wrong-related-hint', 'Contact', 'c1', 'Account', null, 'avatar', Attachment::ROLE_ATTACHMENT), false);
        $runCase($this->createAttachmentMock('att-note-parent', 'Note', 'note-1', 'Contact', 'c1', null, Attachment::ROLE_ATTACHMENT), false);
        $runCase($this->createAttachmentMock('att-inline', null, null, 'Contact', 'c1', null, Attachment::ROLE_INLINE_ATTACHMENT), false);

        // Must ALLOW valid owned attachments (including legacy FileTest.php and standard UI uploads with parentType hint + relatedType/Id):
        $runCase($this->createAttachmentMock('att-valid-legacy', null, null, 'Contact', 'c1', null, null), true);
        $runCase($this->createAttachmentMock('att-valid-full', null, null, 'Contact', 'c1', 'avatar', Attachment::ROLE_ATTACHMENT), true);
        $runCase($this->createAttachmentMock('att-valid-parent-type-hint', 'Contact', null, 'Contact', 'c1', 'avatar', Attachment::ROLE_ATTACHMENT), true);
        $runCase($this->createAttachmentMock('att-valid-bound-parent', 'Contact', 'c1', null, null, 'avatar', Attachment::ROLE_ATTACHMENT), true);

        // Must SKIP removal when SAVE_OPTION_SKIP_REMOVE_PREVIOUS is true (defers physical unlink until post-commit):
        $runCase($this->createAttachmentMock('att-valid-deferred', null, null, 'Contact', 'c1', 'avatar', Attachment::ROLE_ATTACHMENT), false, true);
    }
}
