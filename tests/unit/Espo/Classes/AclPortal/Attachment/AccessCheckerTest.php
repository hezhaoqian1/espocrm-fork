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

namespace tests\unit\Espo\Classes\AclPortal\Attachment;

use Espo\Classes\AclPortal\Attachment\AccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\Field\Link;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker;
use Espo\Core\Portal\AclManager;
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
    private function createPortalUser(
        string $id = 'portal-user-1',
        ?string $portalId = 'portal-1',
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('getPortalId')->willReturn($portalId);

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
        ?string $createdById = 'portal-user-1',
    ): Attachment {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getParentType')->willReturn($parentType);
        $attachment->method('getParentId')->willReturn($parentId);
        $attachment->method('getRelatedType')->willReturn($relatedType);
        $attachment->method('getRelatedId')->willReturn($relatedId);
        $attachment->method('getTargetField')->willReturn($targetField);
        $attachment->method('getCreatedBy')->willReturn(
            $createdById !== null ? Link::create($createdById) : null
        );

        return $attachment;
    }

    /**
     * @param string[] $portalIds
     * @return Note&MockObject
     */
    private function createPortalNote(
        string $type = Note::TYPE_POST,
        bool $isInternal = false,
        ?string $parentType = null,
        ?string $parentId = null,
        ?string $relatedType = null,
        ?string $relatedId = null,
        ?string $targetType = Note::TARGET_PORTALS,
        array $portalIds = [],
        ?string $createdById = 'staff-1',
        ?stdClass $data = null,
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('isInternal')->willReturn($isInternal);
        $note->method('getType')->willReturn($type);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getRelatedType')->willReturn($relatedType);
        $note->method('getRelatedId')->willReturn($relatedId);
        $note->method('getTargetType')->willReturn($targetType);
        $note->method('getCreatedById')->willReturn($createdById);
        $note->method('getData')->willReturn($data ?? new stdClass());
        $note->method('getLinkMultipleIdList')
            ->with(Note::LINK_PORTALS)
            ->willReturn($portalIds);

        return $note;
    }

    public function testInternalNoteAttachmentBlockedWithoutFallthrough(): void
    {
        $user = $this->createPortalUser();
        $note = $this->createPortalNote(
            isInternal: true,
            parentType: 'Case',
            parentId: 'case-1',
            targetType: null,
        );
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-internal',
            targetField: Note::FIELD_ATTACHMENTS,
            createdById: 'portal-user-1',
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, 'Case']);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-internal')->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->never())->method('checkField');

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testTargetPortalsRespectsActiveSessionPortalIdAndIsolatesCrossPortal(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE]);

        $portalANote = $this->createPortalNote(portalIds: ['portal-1']);
        $portalBNote = $this->createPortalNote(portalIds: ['portal-2']);

        $entityManager->method('getEntityById')
            ->willReturnMap([
                [Note::ENTITY_TYPE, 'note-portal-a', $portalANote],
                [Note::ENTITY_TYPE, 'note-portal-b', $portalBNote],
            ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')
            ->with($this->anything(), Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ)
            ->willReturn(true);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $userInPortalA = $this->createPortalUser(id: 'portal-user-1', portalId: 'portal-1');

        $attachmentA = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-portal-a',
            targetField: Note::FIELD_ATTACHMENTS,
            createdById: 'portal-user-1',
        );
        $attachmentB = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-portal-b',
            targetField: Note::FIELD_ATTACHMENTS,
            createdById: 'portal-user-1',
        );

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertTrue($checker->checkEntityRead($userInPortalA, $attachmentA, ScopeData::fromRaw(true)));
        $this->assertFalse($checker->checkEntityRead($userInPortalA, $attachmentB, ScopeData::fromRaw(true)));
    }

    public function testTargetPortalsWithoutBoundPortalIdFailsClosed(): void
    {
        $user = $this->createPortalUser(id: 'portal-user-1', portalId: null);
        $note = $this->createPortalNote(portalIds: ['portal-active']);

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-cli')->willReturn($note);
        $entityManager->expects($this->never())->method('getRDBRepository');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);

        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-cli',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $checker = $this->createChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testEmailRelatedNoteDeniedWhenEmailAclDenied(): void
    {
        $user = $this->createPortalUser();
        $email = $this->createMock(Email::class);
        $note = $this->createPortalNote(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: 'Case',
            parentId: 'case-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-1',
            targetType: null,
        );
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-email',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, Email::ENTITY_TYPE, 'Case']);
        $entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'note-email', $note],
            [Email::ENTITY_TYPE, 'email-1', $email],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('checkScope')->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclManager->expects($this->once())
            ->method('tryCheck')
            ->with($user, $email, Table::ACTION_READ)
            ->willReturn(false);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testNoteAttachmentsFieldDeniedBlocksPortalUser(): void
    {
        $user = $this->createPortalUser();
        $note = $this->createPortalNote(
            type: Note::TYPE_POST,
            parentType: 'Case',
            parentId: 'case-1',
            targetType: null,
        );
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-1',
            targetField: Note::FIELD_ATTACHMENTS,
            createdById: 'portal-user-1',
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, 'Case']);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-1')->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkField')
            ->with($user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ)
            ->willReturn(false);

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testEmailAttachmentsFieldDeniedBlocksPortalUser(): void
    {
        $user = $this->createPortalUser();
        $note = $this->createPortalNote(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: 'Case',
            parentId: 'case-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-1',
            targetType: null,
        );
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-email',
            targetField: Note::FIELD_ATTACHMENTS,
        );

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, Email::ENTITY_TYPE, 'Case']);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-email')->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclManager->method('checkField')
            ->willReturnMap([
                [$user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ, true],
                [$user, Email::ENTITY_TYPE, 'attachments', Table::ACTION_READ, false],
            ]);

        $checker = $this->createChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testRevokedCaseAccessDoesNotFallthroughToOriginalUploader(): void
    {
        $user = $this->createPortalUser(id: 'portal-user-1');
        $case = $this->createMock(Entity::class);
        $case->method('getEntityType')->willReturn('Case');

        $attachment = $this->createAttachment(
            parentType: 'Case',
            parentId: 'case-1',
            targetField: 'attachments',
            createdById: 'portal-user-1',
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

    public function testDraftAttachmentWithoutParentAllowsAuthorAndBlocksOthers(): void
    {
        $author = $this->createPortalUser(id: 'portal-user-1');
        $otherUser = $this->createPortalUser(id: 'portal-user-2');

        $draft = $this->createAttachment(
            parentType: 'Case',
            parentId: null,
            relatedType: null,
            relatedId: null,
            targetField: 'attachments',
            createdById: 'portal-user-1',
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->expects($this->never())->method('checkEntityRead');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $checker = $this->createChecker(
            $defaultChecker,
            $this->createMock(AclManager::class),
            $entityManager,
        );

        $this->assertTrue($checker->checkEntityRead($author, $draft, ScopeData::fromRaw(true)));
        $this->assertFalse($checker->checkEntityRead($otherUser, $draft, ScopeData::fromRaw(true)));
    }

    public function testInvalidParentTypeDoesNotCrashAndReturnsFalse(): void
    {
        $user = $this->createPortalUser();
        $attachment = $this->createAttachment(
            parentType: 'InvalidEntityType',
            parentId: 'rec-1',
            createdById: 'portal-user-1',
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->once())
            ->method('hasRepository')
            ->with('InvalidEntityType')
            ->willReturn(false);
        $entityManager->expects($this->never())->method('getEntityById');

        $checker = $this->createChecker(
            $this->createMock(DefaultAccessChecker::class),
            $this->createMock(AclManager::class),
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testDeletedParentReturnsFalseEvenForUploader(): void
    {
        $user = $this->createPortalUser(id: 'portal-user-1');
        $attachment = $this->createAttachment(
            parentType: 'Case',
            parentId: 'deleted-case-1',
            createdById: 'portal-user-1',
        );

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, ['Case']);
        $entityManager->method('getEntityById')->with('Case', 'deleted-case-1')->willReturn(null);

        $checker = $this->createChecker(
            $this->createMock(DefaultAccessChecker::class),
            $this->createMock(AclManager::class),
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testAccessibleCaseAndCompanyLogoPositiveControls(): void
    {
        $user = $this->createPortalUser();
        $case = $this->createMock(Entity::class);
        $case->method('getEntityType')->willReturn('Case');

        $caseAttachment = $this->createAttachment(
            parentType: 'Case',
            parentId: 'case-1',
            targetField: 'attachments',
            createdById: 'staff-1',
        );
        $logoAttachment = $this->createAttachment(
            relatedType: Settings::ENTITY_TYPE,
            relatedId: '1',
            targetField: Settings::FIELD_COMPANY_LOGO,
            createdById: 'admin-1',
        );

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, ['Case']);
        $entityManager->method('getEntityById')->with('Case', 'case-1')->willReturn($case);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->with($user, $case, Table::ACTION_READ)->willReturn(true);
        $aclManager->method('checkField')->with($user, 'Case', 'attachments', Table::ACTION_READ)->willReturn(true);

        $checker = $this->createChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertTrue($checker->checkEntityRead($user, $caseAttachment, ScopeData::fromRaw(true)));
        $this->assertTrue($checker->checkEntityRead($user, $logoAttachment, ScopeData::fromRaw(false)));
    }

    public function testPortalNoteAttachmentWithDeletedRelatedEntityDenied(): void
    {
        $user = $this->createPortalUser();
        $note = $this->createPortalNote(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: 'Case',
            parentId: 'case-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'deleted-email-1',
            targetType: null,
        );
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-portal-deleted-rel',
            targetField: Note::FIELD_ATTACHMENTS,
            createdById: 'portal-user-1',
        );

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureValidRdbEntityTypes($entityManager, [Note::ENTITY_TYPE, Email::ENTITY_TYPE, 'Case']);
        $entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'note-portal-deleted-rel', $note],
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
