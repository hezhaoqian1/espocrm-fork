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
use Espo\Classes\AclPortal\Note\AccessChecker as PortalNoteAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\Field\Link;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker;
use Espo\Core\Portal\AclManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Settings;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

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
        );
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
        bool $relatedExists = true,
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('isInternal')->willReturn($isInternal);
        $note->method('getType')->willReturn($type);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getRelatedType')->willReturn($relatedType);
        $note->method('getRelatedId')->willReturn($relatedId);
        $note->method('getRelated')->willReturn(
            ($relatedId !== null && $relatedId !== '' && $relatedExists) ? $this->createMock(Entity::class) : null
        );
        $note->method('getTargetType')->willReturn($targetType);
        $note->method('getCreatedById')->willReturn($createdById);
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
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-internal')->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->never())->method('checkEntityRead');

        $checker = $this->createChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }

    public function testTargetPortalsRespectsActiveSessionPortalIdAndIsolatesCrossPortal(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Note::ENTITY_TYPE)->willReturn(true);

        $portalANote = $this->createPortalNote(portalIds: ['portal-1']);
        $portalBNote = $this->createPortalNote(portalIds: ['portal-2']);

        $entityManager->method('getEntityById')
            ->willReturnMap([
                [Note::ENTITY_TYPE, 'note-portal-a', $portalANote],
                [Note::ENTITY_TYPE, 'note-portal-b', $portalBNote],
            ]);

        $noteChecker = new PortalNoteAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $this->createMock(AclManager::class),
            $entityManager,
            $this->createMock(Config::class),
            $this->createMock(Metadata::class),
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')
            ->willReturnCallback(
                static fn (User $u, Note $n): bool => $noteChecker->checkEntityRead($u, $n, ScopeData::fromRaw(true))
            );
        $aclManager->method('checkField')->with($this->anything(), Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS)
            ->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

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

    public function testTargetPortalsCliContextRespectsActivePortalsOnly(): void
    {
        $user = $this->createPortalUser(id: 'portal-user-1', portalId: null);
        $note = $this->createPortalNote(portalIds: ['portal-inactive']);

        $activePortal = $this->createMock(Portal::class);
        $activePortal->method('getId')->willReturn('portal-active');

        $builder = $this->createMock(RDBRelationSelectBuilder::class);
        $builder->method('where')->with(['isActive' => true])->willReturnSelf();
        $builder->method('find')->willReturn(new EntityCollection([$activePortal], Portal::ENTITY_TYPE));

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('select')->with([Attribute::ID])->willReturn($builder);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->with($user, User::LINK_PORTALS)->willReturn($relation);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Note::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-inactive')->willReturn($note);
        $entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);

        $noteChecker = new PortalNoteAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $this->createMock(AclManager::class),
            $entityManager,
            $this->createMock(Config::class),
            $this->createMock(Metadata::class),
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')
            ->willReturnCallback(
                static fn (User $u, Note $n): bool => $noteChecker->checkEntityRead($u, $n, ScopeData::fromRaw(true))
            );

        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-inactive',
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
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-email')->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkEntityRead')
            ->with($user, $note)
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
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-1')->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->with($user, $note)->willReturn(true);
        $aclManager->expects($this->once())
            ->method('checkField')
            ->with($user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS)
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
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-email')->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->with($user, $note)->willReturn(true);
        $aclManager->method('tryCheck')->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclManager->method('checkField')
            ->willReturnMap([
                [$user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ, true],
                [$user, Email::ENTITY_TYPE, 'attachments', Table::ACTION_READ, false],
            ]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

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
        $entityManager->method('hasRepository')->with('Case')->willReturn(true);
        $entityManager->method('getEntityById')->with('Case', 'case-1')->willReturn($case);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkEntity')
            ->with($user, $case)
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
        $defaultChecker->expects($this->once())
            ->method('checkEntityRead')
            ->with($author, $draft, $this->anything())
            ->willReturn(true);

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
        $entityManager->method('hasRepository')->with('Case')->willReturn(true);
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
        $entityManager->method('hasRepository')->with('Case')->willReturn(true);
        $entityManager->method('getEntityById')->with('Case', 'case-1')->willReturn($case);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntity')->with($user, $case)->willReturn(true);
        $aclManager->method('checkField')->with($user, 'Case', 'attachments')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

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
            relatedExists: false,
        );
        $attachment = $this->createAttachment(
            parentType: Note::ENTITY_TYPE,
            parentId: 'note-portal-deleted-rel',
            targetField: Note::FIELD_ATTACHMENTS,
            createdById: 'portal-user-1',
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getEntityById')
            ->with(Note::ENTITY_TYPE, 'note-portal-deleted-rel')
            ->willReturn($note);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->never())->method('checkEntityRead');

        $checker = $this->createChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($user, $attachment, ScopeData::fromRaw(true)));
    }
}
