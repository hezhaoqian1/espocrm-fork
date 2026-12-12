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

namespace tests\unit\Espo\Classes\Acl\Attachment;

use Espo\Classes\Acl\Attachment\AccessChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\ORM\EntityManager;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Settings;
use Espo\Entities\User;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class AccessCheckerTest extends TestCase
{
    private function createChecker(
        DefaultAccessChecker $defaultAccessChecker,
        AclManager $aclManager,
        EntityManager $entityManager,
    ): AccessChecker {
        return new AccessChecker(
            $defaultAccessChecker,
            $aclManager,
            $entityManager,
            $this->createMock(StreamService::class),
        );
    }

    /**
     * @param EntityManager&MockObject $entityManager
     * @param string[] $validTypes
     * @param string[] $skipRebuildTypes
     */
    private function configureValidRdbEntityTypes(
        EntityManager $entityManager,
        array $validTypes,
        array $skipRebuildTypes = [],
    ): void {
        $allKnown = array_merge($validTypes, $skipRebuildTypes);
        $rdbRepo = $this->createMock(RDBRepository::class);

        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => in_array($type, $allKnown, true)
        );
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $type) => in_array($type, $allKnown, true) ? $rdbRepo : null
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $type): bool => in_array($type, $allKnown, true)
        );
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $type): EntityDefs => EntityDefs::fromRaw(
                ['skipRebuild' => in_array($type, $skipRebuildTypes, true)],
                $type,
            )
        );

        $entityManager->method('getDefs')->willReturn($defs);
    }

    /**
     * @return User&MockObject
     */
    private function createUser(
        string $id = 'user-1',
        bool $isEffectiveAdmin = false,
        bool $isApi = false,
        bool $isPortal = false,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);
        $user->method('isApi')->willReturn($isApi);
        $user->method('isPortal')->willReturn($isPortal);

        return $user;
    }

    /**
     * @return Attachment&MockObject
     */
    private function createAttachment(
        ?string $parentType = null,
        ?string $parentId = null,
        ?string $relatedType = null,
        ?string $relatedId = null,
        ?string $targetField = null,
    ): Attachment {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getParentType')->willReturn($parentType);
        $attachment->method('getParentId')->willReturn($parentId);
        $attachment->method('getRelatedType')->willReturn($relatedType);
        $attachment->method('getRelatedId')->willReturn($relatedId);
        $attachment->method('getTargetField')->willReturn($targetField);

        return $attachment;
    }

    /**
     * @return Note&MockObject
     */
    private function createNote(
        string $type = Note::TYPE_POST,
        ?string $parentType = 'Account',
        ?string $parentId = 'acc-1',
        ?string $relatedType = null,
        ?string $relatedId = null,
        ?string $targetType = null,
        ?string $createdById = 'author-1',
        bool $isGlobal = false,
        ?stdClass $data = null,
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn($type);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getRelatedType')->willReturn($relatedType);
        $note->method('getRelatedId')->willReturn($relatedId);
        $note->method('getTargetType')->willReturn($targetType);
        $note->method('getCreatedById')->willReturn($createdById);
        $note->method('isGlobal')->willReturn($isGlobal);
        $note->method('getData')->willReturn($data ?? new stdClass());

        return $note;
    }

    public function testNoteParentDelegatesToNoteAclAllowedPositiveControl(): void
    {
        $user = $this->createUser();
        $account = $this->createMock(Entity::class);
        $note = $this->createNote();
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-1',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, 'Account']);
        $entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'note-1', $note],
            ['Account', 'acc-1', $account],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkField')
            ->with($user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('tryCheck')->willReturnMap([
            [$user, $account, Table::ACTION_READ, true],
            [$user, $account, Table::ACTION_STREAM, true],
        ]);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertTrue($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testNoteParentDeniedDoesNotFallthroughToDefaultChecker(): void
    {
        $user = $this->createUser();
        $account = $this->createMock(Entity::class);
        $note = $this->createNote();
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-1',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, 'Account']);
        $entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'note-1', $note],
            ['Account', 'acc-1', $account],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')
            ->with($user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->expects($this->once())
            ->method('tryCheck')
            ->with($user, $account, Table::ACTION_READ)
            ->willReturn(false);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testEmailRelatedNoteDeniedWhenEmailScopeReadDenied(): void
    {
        $user = $this->createUser();
        $note = $this->createNote(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: 'Case',
            parentId: 'case-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-1',
        );
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-email-1',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, Email::ENTITY_TYPE, 'Case']);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-email-1')->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')
            ->with($user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->expects($this->once())
            ->method('checkScope')
            ->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testEmailNoteDeniedWhenEmailAttachmentsFieldDenied(): void
    {
        $user = $this->createUser();
        $note = $this->createNote(
            type: Note::TYPE_EMAIL_SENT,
            parentType: 'Case',
            parentId: 'case-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-1',
        );
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-email-2',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, Email::ENTITY_TYPE, 'Case']);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-email-2')->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclManager->method('checkField')
            ->willReturnMap([
                [$user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ, true],
                [$user, Email::ENTITY_TYPE, 'attachments', Table::ACTION_READ, false],
            ]);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testEmailNoteAllowedPositiveControl(): void
    {
        $user = $this->createUser();
        $email = $this->createMock(Email::class);
        $case = $this->createMock(Entity::class);
        $note = $this->createNote(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: 'Case',
            parentId: 'case-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-1',
        );
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-email-3',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, Email::ENTITY_TYPE, 'Case']);
        $entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'note-email-3', $note],
            [Email::ENTITY_TYPE, 'email-1', $email],
            ['Case', 'case-1', $case],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclManager->method('tryCheck')->willReturnMap([
            [$user, $email, Table::ACTION_READ, true],
            [$user, $case, Table::ACTION_READ, true],
            [$user, $case, Table::ACTION_STREAM, true],
        ]);
        $aclManager->method('checkField')->willReturn(true);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertTrue($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testNoteAttachmentsFieldDeniedBlocksAccess(): void
    {
        $user = $this->createUser();
        $note = $this->createNote();
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-1',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, 'Account']);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-1')->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkField')
            ->with($user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ)
            ->willReturn(false);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testRevokedNonNoteParentDoesNotFallthroughToUploader(): void
    {
        $user = $this->createUser();
        $case = $this->createMock(Entity::class);
        $case->method('getEntityType')->willReturn('Case');

        $attachment = $this->createAttachment(
            parentType: 'Case',
            parentId: 'case-1',
            targetField: 'attachments',
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, ['Case']);
        $entityManager->method('getEntityById')->with('Case', 'case-1')->willReturn($case);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('tryCheck')
            ->with($user, $case, Table::ACTION_READ)
            ->willReturn(false);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testNonNoteParentTargetFieldDeniedDoesNotFallthrough(): void
    {
        $user = $this->createUser();
        $account = $this->createMock(Entity::class);
        $account->method('getEntityType')->willReturn('Account');

        $attachment = $this->createAttachment(
            relatedType: 'Account',
            relatedId: 'acc-1',
            targetField: 'secretFile',
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, ['Account']);
        $entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->with($user, $account, Table::ACTION_READ)->willReturn(true);
        $aclManager->expects($this->once())
            ->method('checkField')
            ->with($user, 'Account', 'secretFile', Table::ACTION_READ)
            ->willReturn(false);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testNonNoteParentPositiveControlAllowed(): void
    {
        $user = $this->createUser();
        $case = $this->createMock(Entity::class);
        $case->method('getEntityType')->willReturn('Case');

        $attachment = $this->createAttachment(
            parentType: 'Case',
            parentId: 'case-1',
            targetField: 'attachments',
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, ['Case']);
        $entityManager->method('getEntityById')->with('Case', 'case-1')->willReturn($case);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->with($user, $case, Table::ACTION_READ)->willReturn(true);
        $aclManager->method('checkField')->with($user, 'Case', 'attachments', Table::ACTION_READ)->willReturn(true);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertTrue($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testDraftAttachmentWithoutParentUsesDefaultChecker(): void
    {
        $user = $this->createUser();
        $attachment = $this->createAttachment(
            relatedType: 'KnowledgeBaseArticle',
            relatedId: null,
            targetField: 'body',
        );
        $scopeData = ScopeData::fromRaw((object) [Table::ACTION_READ => Table::LEVEL_OWN]);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->once())
            ->method('checkEntityRead')
            ->with($user, $attachment, $scopeData)
            ->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $aclManager = $this->createMock(AclManager::class);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertTrue($checker->checkEntityRead($user, $attachment, $scopeData));
    }

    public function testInvalidParentTypeDoesNotCrashAndReturnsFalse(): void
    {
        $user = $this->createUser();
        $attachment = $this->createAttachment(
            parentType: 'DeletedCustomEntity',
            parentId: 'rec-1',
            targetField: 'attachments',
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->once())
            ->method('hasRepository')
            ->with('DeletedCustomEntity')
            ->willReturn(false);
        $entityManager->expects($this->never())->method('getEntityById');

        $aclManager = $this->createMock(AclManager::class);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testDeletedParentDoesNotFallthroughToAuthor(): void
    {
        $user = $this->createUser();
        $attachment = $this->createAttachment(
            parentType: 'Case',
            parentId: 'deleted-case-1',
            targetField: 'attachments',
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, ['Case']);
        $entityManager->expects($this->once())
            ->method('getEntityById')
            ->with('Case', 'deleted-case-1')
            ->willReturn(null);

        $aclManager = $this->createMock(AclManager::class);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testSettingsNonCompanyLogoDoesNotCrashForNonAdmin(): void
    {
        $user = $this->createUser();
        $attachment = $this->createAttachment(
            relatedType: Settings::ENTITY_TYPE,
            relatedId: '1',
            targetField: 'otherImage',
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, validTypes: [], skipRebuildTypes: [Settings::ENTITY_TYPE]);
        $entityManager->expects($this->never())->method('getEntityById');

        $aclManager = $this->createMock(AclManager::class);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testCompanyLogoAllowed(): void
    {
        $user = $this->createUser();
        $attachment = $this->createAttachment(
            relatedType: Settings::ENTITY_TYPE,
            relatedId: '1',
            targetField: Settings::FIELD_COMPANY_LOGO,
        );

        $checker = $this->createChecker(
            $this->createMock(DefaultAccessChecker::class),
            $this->createMock(AclManager::class),
            $this->createMock(EntityManager::class),
        );

        $this->assertTrue($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(false)));
    }

    public function testEffectiveAdminAllowedOnValidParentViaAclManager(): void
    {
        $admin = $this->createUser(id: 'admin-1', isEffectiveAdmin: true);
        $case = $this->createMock(Entity::class);
        $case->method('getEntityType')->willReturn('Case');

        $attachment = $this->createAttachment(
            parentType: 'Case',
            parentId: 'case-admin-1',
            targetField: 'attachments',
        );

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, ['Case']);
        $entityManager->method('getEntityById')->with('Case', 'case-admin-1')->willReturn($case);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->with($admin, $case, Table::ACTION_READ)->willReturn(true);
        $aclManager->method('checkField')->with($admin, 'Case', 'attachments', Table::ACTION_READ)->willReturn(true);

        $checker = $this->createChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertTrue($checker->checkEntityRead($admin, $attachment, ScopeData::fromRaw(true)));
    }

    public function testApiUserBlockedFromTargetAllStandaloneNoteAttachment(): void
    {
        $apiUser = $this->createUser(id: 'api-1', isEffectiveAdmin: false, isApi: true);
        $regularUser = $this->createUser(id: 'user-2', isEffectiveAdmin: false, isApi: false);
        $note = $this->createNote(
            type: Note::TYPE_POST,
            parentType: null,
            parentId: null,
            targetType: Note::TARGET_ALL,
            createdById: 'author-1',
            isGlobal: true,
        );
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-all-1',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-all-1')->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);

        $checker = $this->createChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($apiUser, $attachment, ScopeData::fromRaw(true)));
        $this->assertTrue($checker->checkEntityRead($regularUser, $attachment, ScopeData::fromRaw(true)));
    }

    public function testNotImplementedOnParentOrEmailScopeReturnsFalse(): void
    {
        $user = $this->createUser();
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('WeirdScope');

        $attachment = $this->createAttachment(
            parentType: 'WeirdScope',
            parentId: 'w-1',
        );

        $emailNote = $this->createNote(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: 'Case',
            parentId: 'case-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-1',
        );
        $emailNoteAttachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-em-ni',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, ['WeirdScope', Note::ENTITY_TYPE, Email::ENTITY_TYPE, 'Case']);
        $entityManager->method('getEntityById')->willReturnMap([
            ['WeirdScope', 'w-1', $entity],
            [Note::ENTITY_TYPE, 'note-em-ni', $emailNote],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('tryCheck')
            ->with($user, $entity, Table::ACTION_READ)
            ->willReturn(false);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->expects($this->once())
            ->method('checkScope')
            ->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willThrowException(new NotImplemented());

        $checker = $this->createChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
        $this->assertFalse($checker->checkEntityRead($user, $emailNoteAttachment, ScopeData::fromRaw(true)));
    }

    public function testNoteAttachmentWithDeletedRelatedEntityDenied(): void
    {
        $user = $this->createUser();
        $note = $this->createNote(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: 'Account',
            parentId: 'acc-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'deleted-email-1',
        );
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-deleted-rel',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, Email::ENTITY_TYPE, 'Account']);
        $entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'note-deleted-rel', $note],
            [Email::ENTITY_TYPE, 'deleted-email-1', null],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('checkScope')->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);

        $checker = $this->createChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }
}
