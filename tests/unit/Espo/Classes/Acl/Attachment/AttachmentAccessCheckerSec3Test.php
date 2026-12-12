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
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAccessChecker;
use Espo\Classes\Record\Attachment\CreateInputFilter;
use Espo\Classes\Record\Attachment\UpdateInputFilter;
use Espo\Classes\RecordHooks\Attachment\BeforeUpdate;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\LinkChecker\LinkCheckerFactory;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Link;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\Account\SendingAccountProvider;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\Access\LinkCheck\WysiwygCheck;
use Espo\Core\Record\Input\Data as InputData;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Settings;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Attachment\AccessChecker as ToolAccessChecker;
use Espo\Tools\Attachment\Checker as AttachmentChecker;
use Espo\Tools\Attachment\DetailsObtainer;
use Espo\Tools\Attachment\FieldData;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AttachmentAccessCheckerSec3Test extends TestCase
{
    /** @var DefaultAccessChecker&MockObject */
    private DefaultAccessChecker $defaultAccessChecker;
    /** @var AclManager&MockObject */
    private AclManager $aclManager;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var StreamService&MockObject */
    private StreamService $streamService;
    private AccessChecker $checker;

    /** @var PortalDefaultAccessChecker&MockObject */
    private PortalDefaultAccessChecker $portalDefaultAccessChecker;
    /** @var PortalAclManager&MockObject */
    private PortalAclManager $portalAclManager;
    private PortalAccessChecker $portalChecker;

    private ScopeData $scopeData;

    protected function setUp(): void
    {
        $this->defaultAccessChecker = $this->createMock(DefaultAccessChecker::class);
        $this->aclManager = $this->createMock(AclManager::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $entityType): bool => $entityType !== 'UnknownEntity'
        );
        $rdbRepo = $this->createMock(RDBRepository::class);
        $this->entityManager->method('getRepository')->willReturnCallback(
            static fn (string $entityType): ?RDBRepository => $entityType !== 'UnknownEntity' ? $rdbRepo : null
        );
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $entityType): bool => $entityType !== 'UnknownEntity'
        );
        $defs->method('getEntity')->willReturnCallback(
            function (string $entityType): EntityDefs {
                $entityDefs = $this->createMock(EntityDefs::class);
                $entityDefs->method('getParam')->willReturnCallback(
                    static fn (string $param): mixed =>
                        $param === 'skipRebuild' ? ($entityType === Settings::ENTITY_TYPE) : null
                );

                return $entityDefs;
            }
        );
        $this->entityManager->method('getDefs')->willReturn($defs);
        $this->streamService = $this->createMock(StreamService::class);

        $this->checker = new AccessChecker(
            $this->defaultAccessChecker,
            $this->aclManager,
            $this->entityManager,
            $this->streamService,
        );

        $this->portalDefaultAccessChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $this->portalAclManager = $this->createMock(PortalAclManager::class);

        $this->portalChecker = new PortalAccessChecker(
            $this->portalDefaultAccessChecker,
            $this->portalAclManager,
            $this->entityManager,
            $this->streamService,
        );

        $this->scopeData = ScopeData::fromRaw((object) [
            Table::ACTION_CREATE => Table::LEVEL_YES,
            Table::ACTION_READ => Table::LEVEL_OWN,
            Table::ACTION_EDIT => Table::LEVEL_OWN,
            Table::ACTION_DELETE => Table::LEVEL_OWN,
        ]);
    }

    // -------------------------------------------------------------------------
    // Internal AccessChecker: Admin & Settings
    // -------------------------------------------------------------------------

    public function testInternalAdminShortCircuitsReadEditDelete(): void
    {
        $user = $this->createUserMock('admin-1');
        $attachment = $this->createAttachmentMock(relatedType: Settings::ENTITY_TYPE, field: 'otherSetting');

        $this->aclManager->method('checkAdmin')->with($user)->willReturn(true);

        $this->assertTrue($this->checker->checkEntityRead($user, $attachment, $this->scopeData));
        $this->assertTrue($this->checker->checkEntityEdit($user, $attachment, $this->scopeData));
        $this->assertTrue($this->checker->checkEntityDelete($user, $attachment, $this->scopeData));
    }

    public function testInternalCompanyLogoPublicReadButNotEditOrDelete(): void
    {
        $user = $this->createUserMock('user-1');
        $attachment = $this->createAttachmentMock(
            relatedType: Settings::ENTITY_TYPE,
            relatedId: '1',
            field: Settings::FIELD_COMPANY_LOGO,
        );

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->defaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->defaultAccessChecker->method('checkEntityDelete')->willReturn(true);

        $this->assertTrue($this->checker->checkEntityRead($user, $attachment, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityEdit($user, $attachment, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityDelete($user, $attachment, $this->scopeData));
    }

    public function testInternalOtherSettingsAttachmentDeniedForNonAdmin(): void
    {
        $user = $this->createUserMock('user-1');
        $byRelated = $this->createAttachmentMock(relatedType: Settings::ENTITY_TYPE, relatedId: '1', field: 'secretLogo');
        $byParent = $this->createAttachmentMock(parentType: Settings::ENTITY_TYPE, parentId: '1', field: Settings::FIELD_COMPANY_LOGO);

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->defaultAccessChecker->expects($this->never())->method('checkEntityRead');
        $this->defaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->defaultAccessChecker->method('checkEntityDelete')->willReturn(true);

        $this->assertFalse($this->checker->checkEntityRead($user, $byRelated, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityEdit($user, $byRelated, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityDelete($user, $byRelated, $this->scopeData));

        $this->assertFalse($this->checker->checkEntityRead($user, $byParent, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityEdit($user, $byParent, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityDelete($user, $byParent, $this->scopeData));
    }

    // -------------------------------------------------------------------------
    // Internal AccessChecker: Dangling vs Unlinked
    // -------------------------------------------------------------------------

    public function testInternalDanglingParentDeniedWithoutFallback(): void
    {
        $user = $this->createUserMock('user-1');
        $danglingParent = $this->createAttachmentMock(parentType: 'Account', parentId: 'deleted-1');
        $danglingRelated = $this->createAttachmentMock(relatedType: 'Document', relatedId: 'deleted-2');

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->entityManager->method('getEntityById')->willReturn(null);
        $this->defaultAccessChecker->expects($this->never())->method('checkEntityRead');
        $this->defaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->defaultAccessChecker->method('checkEntityDelete')->willReturn(true);

        $this->assertFalse($this->checker->checkEntityRead($user, $danglingParent, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityEdit($user, $danglingParent, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityDelete($user, $danglingParent, $this->scopeData));

        $this->assertFalse($this->checker->checkEntityRead($user, $danglingRelated, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityEdit($user, $danglingRelated, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityDelete($user, $danglingRelated, $this->scopeData));
    }

    public function testInternalTrulyUnlinkedDelegatesToDefaultAccessChecker(): void
    {
        $user = $this->createUserMock('user-1');
        $unlinked = $this->createAttachmentMock(
            parentType: 'Account',
            parentId: null,
            field: 'attachments',
            createdById: 'user-1',
        );

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->defaultAccessChecker->expects($this->once())
            ->method('checkEntityRead')
            ->with($user, $unlinked, $this->scopeData)
            ->willReturn(true);
        $this->defaultAccessChecker->expects($this->once())
            ->method('checkEntityEdit')
            ->with($user, $unlinked, $this->scopeData)
            ->willReturn(false);
        $this->defaultAccessChecker->expects($this->once())
            ->method('checkEntityDelete')
            ->with($user, $unlinked, $this->scopeData)
            ->willReturn(true);

        $this->assertTrue($this->checker->checkEntityRead($user, $unlinked, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityEdit($user, $unlinked, $this->scopeData));
        $this->assertTrue($this->checker->checkEntityDelete($user, $unlinked, $this->scopeData));
    }

    // -------------------------------------------------------------------------
    // Internal AccessChecker: Non-Note Parent
    // -------------------------------------------------------------------------

    public function testInternalNonNoteParentReadDeniedNeverFallsThrough(): void
    {
        $user = $this->createUserMock('user-1');
        $parent = $this->createEntityMock('Account', 'acc-1');
        $attachment = $this->createAttachmentMock(parentType: 'Account', parentId: 'acc-1', field: 'attachments');

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);
        $this->aclManager->method('tryCheck')->with($user, $parent, Table::ACTION_READ)->willReturn(false);
        $this->defaultAccessChecker->expects($this->never())->method('checkEntityRead');

        $this->assertFalse($this->checker->checkEntityRead($user, $attachment, $this->scopeData));
    }

    public function testInternalNonNoteParentReadChecksFieldAcl(): void
    {
        $user = $this->createUserMock('user-1');
        $parent = $this->createEntityMock('Document', 'doc-1');
        $attachment = $this->createAttachmentMock(relatedType: 'Document', relatedId: 'doc-1', field: 'file');

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->entityManager->method('getEntityById')->with('Document', 'doc-1')->willReturn($parent);
        $this->aclManager->method('tryCheck')->with($user, $parent, Table::ACTION_READ)->willReturn(true);
        $this->aclManager->method('checkField')
            ->with($user, 'Document', 'file', Table::ACTION_READ)
            ->willReturnOnConsecutiveCalls(false, true);
        $this->defaultAccessChecker->expects($this->never())->method('checkEntityRead');

        $this->assertFalse($this->checker->checkEntityRead($user, $attachment, $this->scopeData));
        $this->assertTrue($this->checker->checkEntityRead($user, $attachment, $this->scopeData));
    }

    public function testInternalNonNoteParentEditAndDeleteRequireParentAndFieldEdit(): void
    {
        $user = $this->createUserMock('user-1');
        $parent = $this->createEntityMock('Document', 'doc-1');
        $attachment = $this->createAttachmentMock(relatedType: 'Document', relatedId: 'doc-1', field: 'file');

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->entityManager->method('getEntityById')->with('Document', 'doc-1')->willReturn($parent);
        $this->defaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->defaultAccessChecker->method('checkEntityDelete')->willReturn(true);

        $this->aclManager->method('tryCheck')
            ->with($user, $parent, Table::ACTION_EDIT)
            ->willReturnOnConsecutiveCalls(false, true, true, true, false);
        $this->aclManager->method('checkField')
            ->with($user, 'Document', 'file', Table::ACTION_EDIT)
            ->willReturnOnConsecutiveCalls(false, true, true);

        // 1. No parent edit -> edit false
        $this->assertFalse($this->checker->checkEntityEdit($user, $attachment, $this->scopeData));
        // 2. Parent edit true, field edit false -> edit false
        $this->assertFalse($this->checker->checkEntityEdit($user, $attachment, $this->scopeData));
        // 3. Parent edit true, field edit true -> edit true
        $this->assertTrue($this->checker->checkEntityEdit($user, $attachment, $this->scopeData));
        // 4. Parent edit true, field edit true -> delete true
        $this->assertTrue($this->checker->checkEntityDelete($user, $attachment, $this->scopeData));
        // 5. No parent edit -> delete false
        $this->assertFalse($this->checker->checkEntityDelete($user, $attachment, $this->scopeData));
    }

    public function testPendingNoteAttachmentAllowsCreatorWithStreamOnlyAccessAndBlocksCrossUserInProgressHijack(): void
    {
        $creatorRegular = $this->createUserMock('user-a');
        $otherRegular = $this->createUserMock('user-b');
        $creatorPortal = $this->createUserMock('portal-a');
        $case = $this->createEntityMock('Case', 'case-1');

        $pendingNoteAttRegular = $this->createAttachmentMock(
            parentType: Note::ENTITY_TYPE,
            parentId: null,
            relatedType: 'Case',
            relatedId: 'case-1',
            field: 'attachments',
            isBeingUploaded: true,
            createdById: 'user-a',
        );
        $pendingNoteAttPortal = $this->createAttachmentMock(
            parentType: Note::ENTITY_TYPE,
            parentId: null,
            relatedType: 'Case',
            relatedId: 'case-1',
            field: 'attachments',
            isBeingUploaded: true,
            createdById: 'portal-a',
        );
        $inProgressCaseAtt = $this->createAttachmentMock(
            parentType: 'Case',
            parentId: 'case-1',
            field: 'file',
            isBeingUploaded: true,
            createdById: 'user-a',
        );

        $this->entityManager->method('getEntityById')
            ->willReturnCallback(fn (string $type, string $id): ?Entity => $type === 'Case' && $id === 'case-1' ? $case : null);

        $this->defaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->defaultAccessChecker->method('checkEntityDelete')->willReturn(true);
        $this->portalDefaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->portalDefaultAccessChecker->method('checkEntityDelete')->willReturn(true);

        // Regular user-a has read+stream on Case, NO edit on Case, NO Case.attachments field edit/read.
        // Regular user-b has FULL edit on Case (team colleague) but is NOT the creator.
        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->aclManager->method('tryCheck')
            ->willReturnCallback(fn (User $u, string|Entity $e, ?string $action = null): bool => match ($action) {
                Table::ACTION_READ, Table::ACTION_STREAM => $e === $case,
                Table::ACTION_EDIT => $u === $otherRegular && $e === $case,
                default => false,
            });
        $this->aclManager->method('checkField')->willReturn(false);

        // 1. Regular creator with read+stream (edit=no, Case.attachments=no) MUST be allowed to read/edit/delete pending Note attachment.
        $this->assertTrue($this->checker->checkEntityRead($creatorRegular, $pendingNoteAttRegular, $this->scopeData));
        $this->assertTrue($this->checker->checkEntityEdit($creatorRegular, $pendingNoteAttRegular, $this->scopeData));
        $this->assertTrue($this->checker->checkEntityDelete($creatorRegular, $pendingNoteAttRegular, $this->scopeData));

        // 2. Different colleague user-b (even with Case edit=true) MUST be blocked from hijacking user-a's in-progress upload!
        $this->assertFalse($this->checker->checkEntityEdit($otherRegular, $pendingNoteAttRegular, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityEdit($otherRegular, $inProgressCaseAtt, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityDelete($otherRegular, $inProgressCaseAtt, $this->scopeData));

        // 3. Portal creator with Case read+stream (edit=no, Case.attachments=no) MUST be allowed to read/edit/delete pending Note attachment.
        $this->portalAclManager->method('tryCheck')
            ->willReturnCallback(fn (User $u, string|Entity $e, ?string $action = null): bool =>
                $u === $creatorPortal &&
                $e === $case &&
                in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true)
            );
        $this->portalAclManager->method('checkField')->willReturn(false);

        $this->assertTrue($this->portalChecker->checkEntityRead($creatorPortal, $pendingNoteAttPortal, $this->scopeData));
        $this->assertTrue($this->portalChecker->checkEntityEdit($creatorPortal, $pendingNoteAttPortal, $this->scopeData));
        $this->assertTrue($this->portalChecker->checkEntityDelete($creatorPortal, $pendingNoteAttPortal, $this->scopeData));

        // 4. Portal non-creator MUST be blocked from editing/deleting another user's in-progress upload.
        $otherPortal = $this->createUserMock('portal-b');
        $this->assertFalse($this->portalChecker->checkEntityEdit($otherPortal, $pendingNoteAttPortal, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityEdit($otherPortal, $inProgressCaseAtt, $this->scopeData));
    }

    public function testPendingNoteAttachmentDeniedWhenCreatorLacksStreamAccessToRelatedCase(): void
    {
        $creatorPortal = $this->createUserMock('portal-a');
        $case = $this->createEntityMock('Case', 'case-1');
        $pendingNoteAttPortal = $this->createAttachmentMock(
            parentType: Note::ENTITY_TYPE,
            parentId: null,
            relatedType: 'Case',
            relatedId: 'case-1',
            field: 'attachments',
            isBeingUploaded: true,
            createdById: 'portal-a',
        );

        $this->entityManager->method('getEntityById')->with('Case', 'case-1')->willReturn($case);
        $this->portalDefaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->portalDefaultAccessChecker->method('checkEntityDelete')->willReturn(true);

        $this->portalAclManager->method('tryCheck')
            ->willReturnCallback(fn (User $u, string|Entity $e, ?string $action = null): bool =>
                $u === $creatorPortal && $e === $case && $action === Table::ACTION_READ
            );
        $this->portalAclManager->method('checkField')->willReturn(true);

        $this->assertFalse($this->portalChecker->checkEntityRead($creatorPortal, $pendingNoteAttPortal, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityEdit($creatorPortal, $pendingNoteAttPortal, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityDelete($creatorPortal, $pendingNoteAttPortal, $this->scopeData));
    }

    public function testPendingNoteAttachmentHandlesNotImplementedFromTargetEntityReadCheckWithoutCrashing(): void
    {
        $creatorRegular = $this->createUserMock('user-a');
        $creatorPortal = $this->createUserMock('portal-a');
        $unscopedTarget = $this->createEntityMock('NextNumber', 'nn-1');

        $pendingRegular = $this->createAttachmentMock(
            parentType: Note::ENTITY_TYPE,
            parentId: null,
            relatedType: 'NextNumber',
            relatedId: 'nn-1',
            field: 'attachments',
            isBeingUploaded: true,
            createdById: 'user-a',
        );
        $pendingPortal = $this->createAttachmentMock(
            parentType: Note::ENTITY_TYPE,
            parentId: null,
            relatedType: 'NextNumber',
            relatedId: 'nn-1',
            field: 'attachments',
            isBeingUploaded: true,
            createdById: 'portal-a',
        );

        $this->entityManager->method('getEntityById')->with('NextNumber', 'nn-1')->willReturn($unscopedTarget);

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->aclManager->method('checkEntity')
            ->willThrowException(new \Espo\Core\Acl\Exceptions\NotImplemented('No scope ACL'));
        $this->aclManager->method('tryCheck')->with($creatorRegular, $unscopedTarget)->willReturn(false);

        $this->portalAclManager->method('checkEntity')
            ->willThrowException(new \Espo\Core\Acl\Exceptions\NotImplemented('No scope ACL'));
        $this->portalAclManager->method('tryCheck')->with($creatorPortal, $unscopedTarget)->willReturn(false);

        $this->assertFalse($this->checker->checkEntityRead($creatorRegular, $pendingRegular, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityEdit($creatorRegular, $pendingRegular, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityRead($creatorPortal, $pendingPortal, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityEdit($creatorPortal, $pendingPortal, $this->scopeData));
    }

    // -------------------------------------------------------------------------
    // Internal AccessChecker: Note Parent
    // -------------------------------------------------------------------------

    public function testInternalNoteParentDeniedWhenRelatedInaccessible(): void
    {
        $user = $this->createUserMock('user-1');
        $relatedEntity = $this->createEntityMock('Email', 'email-1');
        $note = $this->createNoteMock(related: $relatedEntity, targetType: Note::TARGET_ALL);
        $attachment = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'note-1');

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->aclManager->method('checkField')->willReturn(true);
        $this->aclManager->method('checkScope')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'note-1', $note],
            ['Email', 'email-1', $relatedEntity],
        ]);
        $this->aclManager->method('tryCheck')->with($user, $relatedEntity, Table::ACTION_READ)->willReturn(false);
        $this->defaultAccessChecker->expects($this->never())->method('checkEntityRead');

        $this->assertFalse($this->checker->checkEntityRead($user, $attachment, $this->scopeData));
    }

    public function testInternalNoteWithParentRequiresStreamAndIgnoresTargetAllAndNeverFallsThrough(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock('Account', 'acc-1');
        $note = $this->createNoteMock(
            parentType: 'Account',
            parentId: 'acc-1',
            targetType: Note::TARGET_ALL,
            type: Note::TYPE_POST,
            createdById: 'user-1',
        );
        $attachment = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'note-1');

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->aclManager->method('checkField')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'note-1', $note],
            ['Account', 'acc-1', $account],
        ]);
        $this->aclManager->method('tryCheck')
            ->willReturnCallback(fn (User $u, string|Entity $e, ?string $action = null): bool =>
                $e === $account && $action === Table::ACTION_READ
            );
        $this->defaultAccessChecker->expects($this->never())->method('checkEntityRead');

        $this->assertFalse($this->checker->checkEntityRead($user, $attachment, $this->scopeData));
    }

    public function testInternalNoteWithDeletedParentDenied(): void
    {
        $user = $this->createUserMock('user-1');
        $note = $this->createNoteMock(parentType: 'Account', parentId: 'deleted-acc');
        $attachment = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'note-1');

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->aclManager->method('checkField')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'note-1', $note],
            ['Account', 'deleted-acc', null],
        ]);
        $this->defaultAccessChecker->expects($this->never())->method('checkEntityRead');

        $this->assertFalse($this->checker->checkEntityRead($user, $attachment, $this->scopeData));
    }

    public function testInternalNoteRequiresBothParentReadAndStreamFailClosed(): void
    {
        $user = $this->createUserMock('user-1');
        $custom = $this->createEntityMock('CustomEntity', 'c-1');
        $note = $this->createNoteMock(parentType: 'CustomEntity', parentId: 'c-1');
        $attachment = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'note-1');

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->aclManager->method('checkField')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'note-1', $note],
            ['CustomEntity', 'c-1', $custom],
        ]);
        $this->aclManager->method('tryCheck')
            ->willReturnMap([
                [$user, $custom, Table::ACTION_READ, true],
                [$user, $custom, Table::ACTION_STREAM, false],
            ]);

        // Stream denied / NotImplemented via tryCheck -> fails closed (no fallback to checkEntity).
        $this->assertFalse($this->checker->checkEntityRead($user, $attachment, $this->scopeData));
    }

    public function testInternalStandaloneNoteRules(): void
    {
        $user = $this->createUserMock('user-1', teams: ['team-1']);
        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->aclManager->method('checkField')
            ->with($user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ)
            ->willReturn(true);
        $this->defaultAccessChecker->expects($this->never())->method('checkEntityRead');

        // 1. Standalone post created by user -> true
        $ownPost = $this->createNoteMock(type: Note::TYPE_POST, createdById: 'user-1', targetType: Note::TARGET_SELF);
        $att1 = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-own');

        // 2. TARGET_PORTALS -> checks Permission::PORTAL
        $portalNote = $this->createNoteMock(type: Note::TYPE_POST, createdById: 'other', targetType: Note::TARGET_PORTALS);
        $att2 = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-portal');

        // 3. TARGET_TEAMS mismatch -> false (no fallback!)
        $otherTeamNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            createdById: 'other',
            targetType: Note::TARGET_TEAMS,
            teams: ['team-2'],
        );
        $att3 = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-team-other');

        // 4. TARGET_USERS not related -> false (no fallback!)
        $usersNote = $this->createNoteMock(type: Note::TYPE_POST, createdById: 'other', targetType: Note::TARGET_USERS);
        $att4 = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-users');

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('isRelated')->with($user)->willReturnOnConsecutiveCalls(false, true);

        $this->entityManager->method('getRelation')->with($usersNote, Note::LINK_USERS)->willReturn($relation);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'n-own', $ownPost],
            [Note::ENTITY_TYPE, 'n-portal', $portalNote],
            [Note::ENTITY_TYPE, 'n-team-other', $otherTeamNote],
            [Note::ENTITY_TYPE, 'n-users', $usersNote],
        ]);
        $this->aclManager->method('getPermissionLevel')
            ->with($user, Permission::PORTAL)
            ->willReturnOnConsecutiveCalls(Table::LEVEL_YES, Table::LEVEL_NO);

        $this->assertTrue($this->checker->checkEntityRead($user, $att1, $this->scopeData));
        $this->assertTrue($this->checker->checkEntityRead($user, $att2, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityRead($user, $att2, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityRead($user, $att3, $this->scopeData));
        $this->assertFalse($this->checker->checkEntityRead($user, $att4, $this->scopeData));
        $this->assertTrue($this->checker->checkEntityRead($user, $att4, $this->scopeData));
    }

    public function testInternalNoteParentEditAndDeleteRequireBothNoteReadAndNoteEdit(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock('Account', 'acc-1');
        $note = $this->createNoteMock(parentType: 'Account', parentId: 'acc-1');
        $attachment = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'note-1');

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->aclManager->method('checkField')->willReturn(true);
        $this->defaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->defaultAccessChecker->method('checkEntityDelete')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'note-1', $note],
            ['Account', 'acc-1', $account],
        ]);
        $streamCalls = 0;
        $editCalls = 0;
        $this->aclManager->method('tryCheck')
            ->willReturnCallback(function (User $u, string|Entity $e, ?string $action = null) use (
                $account,
                $note,
                &$streamCalls,
                &$editCalls,
            ): bool {
                if ($e === $account && $action === Table::ACTION_READ) {
                    return true;
                }

                if ($e === $account && $action === Table::ACTION_STREAM) {
                    return (++$streamCalls) > 1;
                }

                if ($e === $note && $action === Table::ACTION_EDIT) {
                    return (++$editCalls) > 1;
                }

                return false;
            });

        // 1. Stream read false -> edit false (short-circuits before note edit)
        $this->assertFalse($this->checker->checkEntityEdit($user, $attachment, $this->scopeData));
        // 2. Stream read true, note edit false -> edit false
        $this->assertFalse($this->checker->checkEntityEdit($user, $attachment, $this->scopeData));
        // 3. Stream read true, note edit true -> edit true
        $this->assertTrue($this->checker->checkEntityEdit($user, $attachment, $this->scopeData));
        // 4. Stream read true, note edit true -> delete true
        $this->assertTrue($this->checker->checkEntityDelete($user, $attachment, $this->scopeData));
    }

    // -------------------------------------------------------------------------
    // Portal AccessChecker
    // -------------------------------------------------------------------------

    public function testPortalNeverGrantsAdminAndProtectsSettings(): void
    {
        $user = $this->createUserMock('portal-user-1', portalId: 'portal-1');
        $logo = $this->createAttachmentMock(
            relatedType: Settings::ENTITY_TYPE,
            relatedId: '1',
            field: Settings::FIELD_COMPANY_LOGO,
        );
        $otherSettings = $this->createAttachmentMock(relatedType: Settings::ENTITY_TYPE, relatedId: '1', field: 'other');

        $this->portalAclManager->expects($this->never())->method('checkAdmin');
        $this->portalDefaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->portalDefaultAccessChecker->method('checkEntityDelete')->willReturn(true);

        $this->assertTrue($this->portalChecker->checkEntityRead($user, $logo, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityEdit($user, $logo, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityDelete($user, $logo, $this->scopeData));

        $this->assertFalse($this->portalChecker->checkEntityRead($user, $otherSettings, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityEdit($user, $otherSettings, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityDelete($user, $otherSettings, $this->scopeData));
    }

    public function testPortalDanglingParentDoesNotLeakToCreator(): void
    {
        $user = $this->createUserMock('portal-user-1', portalId: 'portal-1');
        $attachment = $this->createAttachmentMock(
            parentType: 'Case',
            parentId: 'deleted-case',
            createdById: 'portal-user-1',
        );

        $this->entityManager->method('getEntityById')->with('Case', 'deleted-case')->willReturn(null);
        $this->portalDefaultAccessChecker->expects($this->never())->method('checkEntityRead');
        $this->portalDefaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->portalDefaultAccessChecker->method('checkEntityDelete')->willReturn(true);

        $this->assertFalse($this->portalChecker->checkEntityRead($user, $attachment, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityEdit($user, $attachment, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityDelete($user, $attachment, $this->scopeData));
    }

    public function testPortalTrulyUnlinkedEnforcesCreatorOwnershipWithoutDefaultAccessChecker(): void
    {
        $user = $this->createUserMock('portal-user-1', portalId: 'portal-1');
        $ownUnlinked = $this->createAttachmentMock(parentType: 'Case', parentId: null, createdById: 'portal-user-1');
        $otherUnlinked = $this->createAttachmentMock(parentType: 'Case', parentId: null, createdById: 'other-user');
        $nullCreatorUnlinked = $this->createAttachmentMock(parentType: 'Case', parentId: null, createdById: null);
        $emptyCreatorUnlinked = $this->createAttachmentMock(parentType: 'Case', parentId: null, createdById: '');

        // When defaultAccessChecker denies edit/delete, portal edit/delete respects scope ACL denial;
        // checkEntityRead still evaluates creator ownership directly without calling defaultAccessChecker.
        $denyingDefault = $this->createMock(PortalDefaultAccessChecker::class);
        $denyingDefault->expects($this->never())->method('checkEntityRead');
        $denyingDefault->method('checkEntityEdit')->willReturn(false);
        $denyingDefault->method('checkEntityDelete')->willReturn(false);

        $portalCheckerWithDenyDefault = new PortalAccessChecker(
            $denyingDefault,
            $this->portalAclManager,
            $this->entityManager,
            $this->streamService,
        );

        $this->assertTrue($portalCheckerWithDenyDefault->checkEntityRead($user, $ownUnlinked, $this->scopeData));
        $this->assertFalse($portalCheckerWithDenyDefault->checkEntityEdit($user, $ownUnlinked, $this->scopeData));
        $this->assertFalse($portalCheckerWithDenyDefault->checkEntityDelete($user, $ownUnlinked, $this->scopeData));

        // Even if defaultAccessChecker returns true (e.g. permissive scope),
        // portal user CAN edit/delete own unlinked draft and MUST be DENIED foreign / null-creator / empty-creator drafts!
        $allowingDefault = $this->createMock(PortalDefaultAccessChecker::class);
        $allowingDefault->expects($this->never())->method('checkEntityRead');
        $allowingDefault->method('checkEntityEdit')->willReturn(true);
        $allowingDefault->method('checkEntityDelete')->willReturn(true);

        $portalCheckerWithAllowDefault = new PortalAccessChecker(
            $allowingDefault,
            $this->portalAclManager,
            $this->entityManager,
            $this->streamService,
        );

        $this->assertTrue($portalCheckerWithAllowDefault->checkEntityEdit($user, $ownUnlinked, $this->scopeData));
        $this->assertTrue($portalCheckerWithAllowDefault->checkEntityDelete($user, $ownUnlinked, $this->scopeData));

        foreach ([$otherUnlinked, $nullCreatorUnlinked, $emptyCreatorUnlinked] as $foreignDraft) {
            $this->assertFalse($portalCheckerWithAllowDefault->checkEntityRead($user, $foreignDraft, $this->scopeData));
            $this->assertFalse($portalCheckerWithAllowDefault->checkEntityEdit($user, $foreignDraft, $this->scopeData));
            $this->assertFalse($portalCheckerWithAllowDefault->checkEntityDelete($user, $foreignDraft, $this->scopeData));
        }
    }

    public function testOrphanedParentIdOrRelatedIdWithoutTypeFailsClosedForInternalAndPortal(): void
    {
        $user = $this->createUserMock('user-1');
        $portalUser = $this->createUserMock('portal-user-1', portalId: 'portal-1');
        $readableAccount = $this->createEntityMock('Account', 'readable');

        $orphanedParentWithReadableRelated = $this->createAttachmentMock(
            parentType: null,
            parentId: 'secret',
            relatedType: 'Account',
            relatedId: 'readable',
            createdById: 'portal-user-1',
        );
        $orphanedRelatedOnly = $this->createAttachmentMock(
            parentType: null,
            parentId: null,
            relatedType: null,
            relatedId: 'secret-rel',
            createdById: 'portal-user-1',
        );

        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Account', 'readable', $readableAccount],
        ]);
        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->aclManager->method('tryCheck')->willReturn(true);
        $this->portalAclManager->method('tryCheck')->willReturn(true);

        $this->defaultAccessChecker->expects($this->never())->method('checkEntityRead');
        $this->defaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->defaultAccessChecker->method('checkEntityDelete')->willReturn(true);
        $this->portalDefaultAccessChecker->expects($this->never())->method('checkEntityRead');
        $this->portalDefaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->portalDefaultAccessChecker->method('checkEntityDelete')->willReturn(true);

        foreach ([$orphanedParentWithReadableRelated, $orphanedRelatedOnly] as $attachment) {
            $this->assertFalse(
                $this->checker->checkEntityRead($user, $attachment, $this->scopeData),
                'Internal read must fail closed when parentId/relatedId lacks its type.'
            );
            $this->assertFalse(
                $this->checker->checkEntityEdit($user, $attachment, $this->scopeData),
                'Internal edit must fail closed when parentId/relatedId lacks its type.'
            );
            $this->assertFalse(
                $this->checker->checkEntityDelete($user, $attachment, $this->scopeData),
                'Internal delete must fail closed when parentId/relatedId lacks its type.'
            );
            $this->assertFalse(
                $this->portalChecker->checkEntityRead($portalUser, $attachment, $this->scopeData),
                'Portal read must fail closed when parentId/relatedId lacks its type.'
            );
            $this->assertFalse(
                $this->portalChecker->checkEntityEdit($portalUser, $attachment, $this->scopeData),
                'Portal edit must fail closed when parentId/relatedId lacks its type.'
            );
            $this->assertFalse(
                $this->portalChecker->checkEntityDelete($portalUser, $attachment, $this->scopeData),
                'Portal delete must fail closed when parentId/relatedId lacks its type.'
            );
        }
    }

    public function testPortalNonNoteParentEditDeleteAndNoReadFallthrough(): void
    {
        $user = $this->createUserMock('portal-user-1', portalId: 'portal-1');
        $case = $this->createEntityMock('Case', 'case-1');
        $attachment = $this->createAttachmentMock(parentType: 'Case', parentId: 'case-1', field: 'attachments');

        $this->entityManager->method('getEntityById')->with('Case', 'case-1')->willReturn($case);
        $editCalls = 0;
        $this->portalAclManager->method('tryCheck')
            ->willReturnCallback(function (User $u, string|Entity $e, ?string $action = null) use ($case, &$editCalls): bool {
                if ($e === $case && $action === Table::ACTION_READ) {
                    return false;
                }

                if ($e === $case && $action === Table::ACTION_EDIT) {
                    return (++$editCalls) > 1;
                }

                return false;
            });
        $this->portalAclManager->method('checkField')
            ->with($user, 'Case', 'attachments', Table::ACTION_EDIT)
            ->willReturnOnConsecutiveCalls(false, true);
        $this->portalDefaultAccessChecker->expects($this->never())->method('checkEntityRead');
        $this->portalDefaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->portalDefaultAccessChecker->method('checkEntityDelete')->willReturn(true);

        $this->assertFalse($this->portalChecker->checkEntityRead($user, $attachment, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityEdit($user, $attachment, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityEdit($user, $attachment, $this->scopeData));
        $this->assertTrue($this->portalChecker->checkEntityDelete($user, $attachment, $this->scopeData));
    }

    public function testPortalNoteParentBlocksInternalAndEnforcesStreamAndPortals(): void
    {
        $user = $this->createUserMock('portal-user-1', portalId: 'portal-1', portals: ['portal-1', 'portal-2']);
        $userNoActivePortal = $this->createUserMock('portal-user-2', portalId: null, portals: ['portal-2']);
        $userPortal2 = $this->createUserMock('portal-user-3', portalId: 'portal-2', portals: ['portal-2']);
        $case = $this->createEntityMock('Case', 'case-1');
        $related = $this->createEntityMock('Email', 'email-1');

        $internalNote = $this->createNoteMock(isInternal: true, parentType: 'Case', parentId: 'case-1');
        $relatedDeniedNote = $this->createNoteMock(related: $related, parentType: 'Case', parentId: 'case-1');
        $streamDeniedNote = $this->createNoteMock(parentType: 'Case', parentId: 'case-1');
        $portal2Note = $this->createNoteMock(
            type: Note::TYPE_POST,
            createdById: 'admin',
            targetType: Note::TARGET_PORTALS,
            portals: ['portal-2'],
        );
        $ownPostNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            createdById: 'portal-user-1',
            targetType: Note::TARGET_SELF,
        );

        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'n-internal', $internalNote],
            [Note::ENTITY_TYPE, 'n-related', $relatedDeniedNote],
            [Note::ENTITY_TYPE, 'n-stream', $streamDeniedNote],
            [Note::ENTITY_TYPE, 'n-portal2', $portal2Note],
            [Note::ENTITY_TYPE, 'n-own', $ownPostNote],
            ['Case', 'case-1', $case],
            ['Email', 'email-1', $related],
        ]);
        $this->portalAclManager->method('checkScope')->willReturn(true);
        $this->portalAclManager->method('checkField')->willReturn(true);
        $this->portalAclManager->method('tryCheck')
            ->willReturnCallback(fn (User $u, string|Entity $e, ?string $action = null): bool =>
                $e === $case && $action === Table::ACTION_READ
            );
        $this->portalDefaultAccessChecker->expects($this->never())->method('checkEntityRead');
        $this->portalDefaultAccessChecker->method('checkEntityEdit')->willReturn(true);

        $this->assertFalse($this->portalChecker->checkEntityRead(
            $user,
            $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-internal'),
            $this->scopeData
        ));
        $this->assertFalse($this->portalChecker->checkEntityEdit(
            $user,
            $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-internal'),
            $this->scopeData
        ));
        $this->assertFalse($this->portalChecker->checkEntityRead(
            $user,
            $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-related'),
            $this->scopeData
        ));
        $this->assertFalse($this->portalChecker->checkEntityRead(
            $user,
            $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-stream'),
            $this->scopeData
        ));
        // Active portal is portal-1, note targets portal-2 -> denied for active portal-1 session
        $this->assertFalse($this->portalChecker->checkEntityRead(
            $user,
            $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-portal2'),
            $this->scopeData
        ));
        // User without active portalId fails closed under strict active portal comparison
        $this->assertFalse($this->portalChecker->checkEntityRead(
            $userNoActivePortal,
            $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-portal2'),
            $this->scopeData
        ));
        // User with matching active portalId -> allowed
        $this->assertTrue($this->portalChecker->checkEntityRead(
            $userPortal2,
            $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-portal2'),
            $this->scopeData
        ));
        // Standalone post created by portal user -> allowed
        $this->assertTrue($this->portalChecker->checkEntityRead(
            $user,
            $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-own'),
            $this->scopeData
        ));
    }

    // -------------------------------------------------------------------------
    // Tools\Attachment\AccessChecker: checkAdmin() instead of isEffectiveAdmin()
    // -------------------------------------------------------------------------

    public function testToolsAttachmentAccessCheckerUsesAclCheckAdmin(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isEffectiveAdmin')->willReturn(true);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (array $path): mixed {
            if ($path === ['entityDefs', Settings::ENTITY_TYPE, 'fields', 'companyLogo', 'type']) {
                return FieldType::IMAGE;
            }

            return null;
        });

        $toolChecker = new ToolAccessChecker($user, $acl, $metadata);

        // TemplateManager inline attachment must fail when acl->checkAdmin() is false
        $thrownTemplate = false;
        try {
            $toolChecker->check(
                new FieldData('body', null, 'TemplateManager'),
                Attachment::ROLE_INLINE_ATTACHMENT,
            );
        } catch (Forbidden) {
            $thrownTemplate = true;
        }
        $this->assertTrue($thrownTemplate, 'TemplateManager inline attachment must require acl->checkAdmin().');

        // Settings image attachment must fail when acl->checkAdmin() is false
        $thrownSettings = false;
        try {
            $toolChecker->check(
                new FieldData('companyLogo', null, Settings::ENTITY_TYPE),
                Attachment::ROLE_ATTACHMENT,
            );
        } catch (Forbidden) {
            $thrownSettings = true;
        }
        $this->assertTrue($thrownSettings, 'Settings attachment must require acl->checkAdmin().');

        // When acl->checkAdmin() is true, both pass
        $aclAdmin = $this->createMock(Acl::class);
        $aclAdmin->method('checkAdmin')->willReturn(true);

        $toolCheckerAdmin = new ToolAccessChecker($user, $aclAdmin, $metadata);
        $toolCheckerAdmin->check(
            new FieldData('body', null, 'TemplateManager'),
            Attachment::ROLE_INLINE_ATTACHMENT,
        );
        $toolCheckerAdmin->check(
            new FieldData('companyLogo', null, Settings::ENTITY_TYPE),
            Attachment::ROLE_ATTACHMENT,
        );
        $this->addToAssertionCount(2);
    }

    // -------------------------------------------------------------------------
    // CreateInputFilter, UpdateInputFilter & BeforeUpdate
    // -------------------------------------------------------------------------

    public function testCreateInputFilterClearsStorageFilePathAndGlobal(): void
    {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('setTargetField')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setMultiple')->willReturnSelf();

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getNew')->willReturn($attachment);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repo);

        $toolAccessChecker = $this->createMock(ToolAccessChecker::class);
        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->willReturn(1024);

        $filter = new CreateInputFilter($em, $toolAccessChecker, $detailsObtainer);

        $raw = (object) [
            'parentId' => 'evil-id',
            'relatedId' => 'evil-rel',
            'parentType' => 'Case',
            'field' => 'attachments',
            'file' => 'data:text/plain;base64,' . base64_encode('hello'),
            'storageFilePath' => '/etc/passwd',
            'global' => true,
        ];
        $input = new InputData($raw);

        $filter->filter($input);

        $this->assertFalse($input->has('parentId'));
        $this->assertFalse($input->has('relatedId'));
        $this->assertFalse($input->has('storageFilePath'));
        $this->assertFalse($input->has('global'));
    }

    public function testUpdateInputFilterClearsSensitiveAttributes(): void
    {
        $filter = new UpdateInputFilter();

        $raw = (object) [
            'name' => 'renamed.txt',
            'parentId' => '1',
            'parentType' => 'Case',
            'relatedId' => '2',
            'relatedType' => 'Document',
            'isBeingUploaded' => false,
            'storage' => 'EspoUploadDir',
            'type' => 'text/html',
            'field' => 'otherField',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'size' => 999,
            'contents' => 'evil',
            'file' => 'data:text/html;base64,PGh0bWw+',
            'storageFilePath' => '/etc/passwd',
            'global' => true,
        ];
        $input = new InputData($raw);

        $filter->filter($input);

        $this->assertTrue($input->has('name'));
        $this->assertSame('renamed.txt', $input->get('name'));

        foreach ([
            'parentId',
            'parentType',
            'relatedId',
            'relatedType',
            'isBeingUploaded',
            'storage',
            'type',
            'field',
            'role',
            'size',
            'contents',
            'file',
            'storageFilePath',
            'global',
        ] as $cleared) {
            $this->assertFalse($input->has($cleared), "Expected '$cleared' to be cleared by UpdateInputFilter.");
        }
    }

    public function testBeforeUpdateHookValidatesTypeWhenNameOrTypeChanged(): void
    {
        $attachmentChecker = $this->createMock(AttachmentChecker::class);
        $attachmentChecker->expects($this->exactly(2))->method('checkType');

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')
            ->with(AttachmentChecker::class)
            ->willReturn($attachmentChecker);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isSystem')->willReturn(false);

        $hook = new BeforeUpdate(
            $user,
            $this->createMock(SendingAccountProvider::class),
            $this->createMock(Acl::class),
            $this->createMock(ConfigDataProvider::class),
            $this->createMock(EntityManager::class),
            $injectableFactory,
        );

        $params = UpdateParams::create();

        $nameChanged = $this->createMock(Attachment::class);
        $nameChanged->method('hasId')->willReturn(false);
        $nameChanged->method('isAttributeChanged')->willReturnMap([
            ['name', true],
            ['type', false],
        ]);
        $hook->process($nameChanged, $params);

        $typeChanged = $this->createMock(Attachment::class);
        $typeChanged->method('hasId')->willReturn(false);
        $typeChanged->method('isAttributeChanged')->willReturnMap([
            ['name', false],
            ['type', true],
        ]);
        $hook->process($typeChanged, $params);

        $unchanged = $this->createMock(Attachment::class);
        $unchanged->method('hasId')->willReturn(false);
        $unchanged->method('isAttributeChanged')->willReturn(false);
        $hook->process($unchanged, $params);
    }

    // -------------------------------------------------------------------------
    // LinkCheck & WysiwygCheck
    // -------------------------------------------------------------------------

    public function testLinkCheckManyRejectsUploadingWrongRoleWrongTypeAndWrongField(): void
    {
        // 1. isBeingUploaded = true -> Forbidden
        $this->assertLinkManyThrowsForbidden(
            $this->createAttachmentMock(
                parentType: 'Case',
                field: 'attachments',
                role: Attachment::ROLE_ATTACHMENT,
                isBeingUploaded: true,
            ),
            'isBeingUploaded attachment must be rejected'
        );

        // 2. Non-Attachment role -> Forbidden
        $this->assertLinkManyThrowsForbidden(
            $this->createAttachmentMock(
                parentType: 'Case',
                field: 'attachments',
                role: Attachment::ROLE_INLINE_ATTACHMENT,
            ),
            'Inline Attachment role must be rejected'
        );

        $this->assertLinkManyThrowsForbidden(
            $this->createAttachmentMock(
                parentType: 'Case',
                field: 'attachments',
                role: Attachment::ROLE_EXPORT_FILE,
            ),
            'Export File role must be rejected'
        );

        // 3. Mismatched parentType (unlinked) -> Forbidden
        $this->assertLinkManyThrowsForbidden(
            $this->createAttachmentMock(
                parentType: 'Note',
                field: 'attachments',
                role: Attachment::ROLE_ATTACHMENT,
            ),
            'Mismatched parentType must be rejected'
        );

        // 4. Mismatched relatedType (unlinked) -> Forbidden
        $this->assertLinkManyThrowsForbidden(
            $this->createAttachmentMock(
                relatedType: 'Document',
                field: 'attachments',
                role: Attachment::ROLE_ATTACHMENT,
            ),
            'Mismatched relatedType must be rejected'
        );

        // 5. Mismatched target field -> Forbidden
        $this->assertLinkManyThrowsForbidden(
            $this->createAttachmentMock(
                parentType: 'Case',
                field: 'otherAttachments',
                role: Attachment::ROLE_ATTACHMENT,
            ),
            'Mismatched target field must be rejected'
        );

        // 6. Valid unlinked attachment (matching type & field & role) -> allowed
        $this->runLinkMany(
            $this->createAttachmentMock(
                parentType: 'Case',
                field: 'attachments',
                role: Attachment::ROLE_ATTACHMENT,
            )
        );

        // 7. Null role/type/field (LinkTest fixture style) -> allowed
        $this->runLinkMany(
            $this->createAttachmentMock()
        );

        $this->addToAssertionCount(2);
    }

    public function testLinkCheckOneRejectsUploadingWrongRoleWrongTypeAndWrongField(): void
    {
        // 1. isBeingUploaded = true -> Forbidden
        $this->assertLinkOneThrowsForbidden(
            $this->createAttachmentMock(
                relatedType: 'Document',
                field: 'file',
                role: Attachment::ROLE_ATTACHMENT,
                isBeingUploaded: true,
            ),
            'isBeingUploaded attachment must be rejected for one-link'
        );

        // 2. Non-Attachment role -> Forbidden
        $this->assertLinkOneThrowsForbidden(
            $this->createAttachmentMock(
                relatedType: 'Document',
                field: 'file',
                role: Attachment::ROLE_INLINE_ATTACHMENT,
            ),
            'Inline Attachment role must be rejected for one-link'
        );

        // 3. Mismatched relatedType -> Forbidden
        $this->assertLinkOneThrowsForbidden(
            $this->createAttachmentMock(
                relatedType: 'Account',
                field: 'file',
                role: Attachment::ROLE_ATTACHMENT,
            ),
            'Mismatched relatedType must be rejected for one-link'
        );

        // 4. Mismatched parentType -> Forbidden
        $this->assertLinkOneThrowsForbidden(
            $this->createAttachmentMock(
                parentType: 'Account',
                field: 'file',
                role: Attachment::ROLE_ATTACHMENT,
            ),
            'Mismatched parentType must be rejected for one-link'
        );

        // 5. Mismatched target field -> Forbidden
        $this->assertLinkOneThrowsForbidden(
            $this->createAttachmentMock(
                relatedType: 'Document',
                field: 'otherFile',
                role: Attachment::ROLE_ATTACHMENT,
            ),
            'Mismatched target field must be rejected for one-link'
        );

        // 6. Valid unlinked attachment -> allowed
        $this->runLinkOne(
            $this->createAttachmentMock(
                relatedType: 'Document',
                field: 'file',
                role: Attachment::ROLE_ATTACHMENT,
            )
        );

        // 7. Null role/type/field (LinkTest fixture style) -> allowed
        $this->runLinkOne(
            $this->createAttachmentMock()
        );

        $this->addToAssertionCount(2);
    }

    public function testWysiwygCheckRejectsBeingUploadedInlineAttachment(): void
    {
        $attachment = $this->createAttachmentMock(
            role: Attachment::ROLE_INLINE_ATTACHMENT,
            isBeingUploaded: true,
            id: 'att-uploading',
        );

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('att-uploading')->willReturn($attachment);

        $fieldDefs = $this->createMock(FieldDefs::class);
        $fieldDefs->method('getName')->willReturn('body');
        $fieldDefs->method('getType')->willReturn(FieldType::WYSIWYG);
        $fieldDefs->method('getParam')->with('hasPlain')->willReturn(false);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getFieldList')->willReturn([$fieldDefs]);
        $entityDefs->method('getField')->with('body')->willReturn($fieldDefs);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('KnowledgeBaseArticle')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($repo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('KnowledgeBaseArticle');
        $entity->method('isAttributeChanged')->with('body')->willReturn(true);
        $entity->method('get')->with('body')->willReturn('<img src="?entryPoint=attachment&amp;id=att-uploading">');
        $entity->method('getFetched')->with('body')->willReturn(null);

        $wysiwygCheck = new WysiwygCheck($em, $acl, $metadata);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Not allowed inline attachment 'att-uploading'. Attachment is still being uploaded.");

        $wysiwygCheck->process($entity);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @param string[] $teams
     * @param string[] $portals
     * @return User&MockObject
     */
    private function createUserMock(
        string $id,
        array $teams = [],
        ?string $portalId = null,
        array $portals = [],
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getPortalId')->willReturn($portalId);
        $user->method('getLinkMultipleIdList')->willReturnMap([
            [Field::TEAMS, $teams],
            [User::LINK_PORTALS, $portals],
        ]);

        return $user;
    }

    /**
     * @return Entity&MockObject
     */
    private function createEntityMock(string $entityType, string $id): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn($entityType);
        $entity->method('getId')->willReturn($id);
        $entity->method('hasId')->willReturn(true);

        return $entity;
    }

    /**
     * @return Attachment&MockObject
     */
    private function createAttachmentMock(
        ?string $parentType = null,
        ?string $parentId = null,
        ?string $relatedType = null,
        ?string $relatedId = null,
        ?string $field = null,
        ?string $role = null,
        bool $isBeingUploaded = false,
        ?string $createdById = null,
        string $id = 'att-1',
    ): Attachment {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn($id);
        $attachment->method('getParentType')->willReturn($parentType);
        $attachment->method('getParentId')->willReturn($parentId);
        $attachment->method('getRelatedType')->willReturn($relatedType);
        $attachment->method('getRelatedId')->willReturn($relatedId);
        $attachment->method('getTargetField')->willReturn($field);
        $attachment->method('getRole')->willReturn($role);
        $attachment->method('isBeingUploaded')->willReturn($isBeingUploaded);
        $attachment->method('getCreatedBy')->willReturn(
            $createdById !== null && $createdById !== '' ? new Link($createdById) : null
        );
        $attachment->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                'createdById' => $createdById,
                Field::NAME => 'test.txt',
                default => null,
            }
        );

        return $attachment;
    }

    /**
     * @param string[] $teams
     * @param string[] $portals
     * @return Note&MockObject
     */
    private function createNoteMock(
        ?string $parentType = null,
        ?string $parentId = null,
        ?Entity $related = null,
        ?string $targetType = null,
        ?string $type = Note::TYPE_POST,
        ?string $createdById = null,
        bool $isInternal = false,
        array $teams = [],
        array $portals = [],
        ?string $relatedType = null,
        ?string $relatedId = null,
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getRelated')->willReturn($related);
        $note->method('getRelatedType')->willReturn($relatedType ?? ($related ? $related->getEntityType() : null));
        $note->method('getRelatedId')->willReturn($relatedId ?? ($related && $related->hasId() ? $related->getId() : null));
        $note->method('getTargetType')->willReturn($targetType);
        $note->method('getType')->willReturn($type);
        $note->method('getCreatedById')->willReturn($createdById);
        $note->method('isInternal')->willReturn($isInternal);
        $note->method('getLinkMultipleIdList')->willReturnMap([
            [Field::TEAMS, $teams],
            [Note::LINK_PORTALS, $portals],
        ]);

        return $note;
    }

    public function testNoteWithDeletedOrOrphanedOrUnknownRelatedFailsClosedForInternalAndPortal(): void
    {
        $user = $this->createUserMock('user-1');
        $portalUser = $this->createUserMock('portal-1', portalId: 'p-1');

        $account = $this->createEntityMock('Account', 'acc-1');

        // Soft-deleted Note.related: relatedId='email-deleted', relatedType='Email', DB returns null
        $noteDeletedRelated = $this->createNoteMock(
            parentType: 'Account',
            parentId: 'acc-1',
            related: null,
            relatedType: 'Email',
            relatedId: 'email-deleted',
        );

        // Orphaned Note.related: relatedId='email-orphan', relatedType=null
        $noteOrphanedRelated = $this->createNoteMock(
            parentType: 'Account',
            parentId: 'acc-1',
            related: null,
            relatedType: null,
            relatedId: 'email-orphan',
        );

        // Unknown Note.relatedType: hasRepository('UnknownEntity') === false; getRelated() would throw RuntimeException
        $noteUnknownRelated = $this->createMock(Note::class);
        $noteUnknownRelated->method('getParentType')->willReturn('Account');
        $noteUnknownRelated->method('getParentId')->willReturn('acc-1');
        $noteUnknownRelated->method('getRelatedType')->willReturn('UnknownEntity');
        $noteUnknownRelated->method('getRelatedId')->willReturn('unk-1');
        $noteUnknownRelated->method('getRelated')->willThrowException(new \RuntimeException('Unknown repository'));
        $noteUnknownRelated->method('isInternal')->willReturn(false);

        $attDeleted = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-del');
        $attOrphaned = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-orph');
        $attUnknown = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'n-unk');

        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'n-del', $noteDeletedRelated],
            [Note::ENTITY_TYPE, 'n-orph', $noteOrphanedRelated],
            [Note::ENTITY_TYPE, 'n-unk', $noteUnknownRelated],
            ['Account', 'acc-1', $account],
            ['Email', 'email-deleted', null],
        ]);

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->aclManager->method('checkField')->willReturn(true);
        $this->aclManager->method('checkScope')->willReturn(true);
        $this->aclManager->method('tryCheck')
            ->willReturnCallback(fn (User $u, string|Entity $e): bool => $e === $account);
        $this->portalAclManager->method('checkField')->willReturn(true);
        $this->portalAclManager->method('checkScope')->willReturn(true);
        $this->portalAclManager->method('tryCheck')
            ->willReturnCallback(fn (User $u, string|Entity $e): bool => $e === $account);

        $this->assertFalse(
            $this->checker->checkEntityRead($user, $attDeleted, $this->scopeData),
            'Soft-deleting a restricted Note.related record must NOT grant internal read access to the Note attachment.'
        );
        $this->assertFalse(
            $this->portalChecker->checkEntityRead($portalUser, $attDeleted, $this->scopeData),
            'Soft-deleting a restricted Note.related record must NOT grant portal read access to the Note attachment.'
        );
        $this->assertFalse(
            $this->checker->checkEntityRead($user, $attOrphaned, $this->scopeData),
            'Orphaned Note.relatedId without relatedType must fail closed.'
        );
        $this->assertFalse(
            $this->portalChecker->checkEntityRead($portalUser, $attOrphaned, $this->scopeData),
            'Orphaned Note.relatedId without relatedType must fail closed in portal.'
        );
        $this->assertFalse(
            $this->checker->checkEntityRead($user, $attUnknown, $this->scopeData),
            'Unknown Note.relatedType must fail closed without throwing RuntimeException.'
        );
        $this->assertFalse(
            $this->portalChecker->checkEntityRead($portalUser, $attUnknown, $this->scopeData),
            'Unknown Note.relatedType must fail closed in portal without throwing RuntimeException.'
        );
    }

    private function assertLinkManyThrowsForbidden(Attachment $attachment, string $message): void
    {
        $thrown = false;

        try {
            $this->runLinkMany($attachment);
        } catch (Forbidden) {
            $thrown = true;
        }

        $this->assertTrue($thrown, $message);
    }

    private function runLinkMany(Attachment $attachment): void
    {
        $relationDefs = $this->createMock(RelationDefs::class);
        $relationDefs->method('getName')->willReturn('attachments');
        $relationDefs->method('getType')->willReturn(Entity::HAS_MANY);
        $relationDefs->method('hasForeignEntityType')->willReturn(true);
        $relationDefs->method('getForeignEntityType')->willReturn(Attachment::ENTITY_TYPE);

        $fieldDefs = $this->createMock(FieldDefs::class);
        $fieldDefs->method('getType')->willReturn(FieldType::ATTACHMENT_MULTIPLE);
        $fieldDefs->method('getParam')->willReturn(null);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getName')->willReturn('Case');
        $entityDefs->method('getRelationList')->willReturn([$relationDefs]);
        $entityDefs->method('hasAttribute')->willReturnCallback(
            static fn (string $a): bool => $a === 'attachmentsIds'
        );
        $entityDefs->method('hasField')->with('attachments')->willReturn(true);
        $entityDefs->method('getField')->with('attachments')->willReturn($fieldDefs);
        $entityDefs->method('tryGetField')->with('attachments')->willReturn($fieldDefs);
        $entityDefs->method('tryGetAttribute')->willReturn(null);

        $attEntityDefs = $this->createMock(EntityDefs::class);
        $attEntityDefs->method('getParam')->willReturn(null);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $t): bool => in_array($t, ['Case', Attachment::ENTITY_TYPE], true)
        );
        $defs->method('getEntity')->willReturnMap([
            ['Case', $entityDefs],
            [Attachment::ENTITY_TYPE, $attEntityDefs],
        ]);

        $attRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->with(Attachment::ENTITY_TYPE)->willReturn(true);
        $em->method('getRepository')->with(Attachment::ENTITY_TYPE)->willReturn($attRepo);
        $em->method('getEntityById')->with(Attachment::ENTITY_TYPE, 'att-1')->willReturn($attachment);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);

        $wysiwygCheck = $this->createMock(WysiwygCheck::class);
        $linkCheckerFactory = $this->createMock(LinkCheckerFactory::class);

        $linkCheck = new LinkCheck($defs, $em, $acl, $metadata, $user, $wysiwygCheck, $linkCheckerFactory);

        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Case');
        $entity->method('hasId')->willReturn(true);
        $entity->method('getId')->willReturn('case-1');
        $entity->method('isAttributeChanged')->willReturnCallback(
            static fn (string $a): bool => $a === 'attachmentsIds'
        );
        $entity->method('get')->willReturnCallback(
            static fn (string $a): mixed => $a === 'attachmentsIds' ? ['att-1'] : null
        );
        $entity->method('getFetched')->willReturn(null);

        $linkCheck->processFields($entity);
    }

    private function assertLinkOneThrowsForbidden(Attachment $attachment, string $message): void
    {
        $thrown = false;

        try {
            $this->runLinkOne($attachment);
        } catch (Forbidden) {
            $thrown = true;
        }

        $this->assertTrue($thrown, $message);
    }

    private function runLinkOne(Attachment $attachment): void
    {
        $relationDefs = $this->createMock(RelationDefs::class);
        $relationDefs->method('getName')->willReturn('file');
        $relationDefs->method('getType')->willReturn(Entity::BELONGS_TO);
        $relationDefs->method('hasForeignEntityType')->willReturn(true);
        $relationDefs->method('getForeignEntityType')->willReturn(Attachment::ENTITY_TYPE);

        $fieldDefs = $this->createMock(FieldDefs::class);
        $fieldDefs->method('getType')->willReturn(FieldType::FILE);
        $fieldDefs->method('getParam')->willReturn(null);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getName')->willReturn('Document');
        $entityDefs->method('getRelationList')->willReturn([$relationDefs]);
        $entityDefs->method('hasAttribute')->willReturnCallback(
            static fn (string $a): bool => $a === 'fileId'
        );
        $entityDefs->method('hasField')->with('file')->willReturn(true);
        $entityDefs->method('getField')->with('file')->willReturn($fieldDefs);
        $entityDefs->method('tryGetField')->with('file')->willReturn($fieldDefs);
        $entityDefs->method('tryGetAttribute')->willReturn(null);

        $attEntityDefs = $this->createMock(EntityDefs::class);
        $attEntityDefs->method('getParam')->willReturn(null);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $t): bool => in_array($t, ['Document', Attachment::ENTITY_TYPE], true)
        );
        $defs->method('getEntity')->willReturnMap([
            ['Document', $entityDefs],
            [Attachment::ENTITY_TYPE, $attEntityDefs],
        ]);

        $attRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->with(Attachment::ENTITY_TYPE)->willReturn(true);
        $em->method('getRepository')->with(Attachment::ENTITY_TYPE)->willReturn($attRepo);
        $em->method('getEntityById')->with(Attachment::ENTITY_TYPE, 'att-1')->willReturn($attachment);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);

        $wysiwygCheck = $this->createMock(WysiwygCheck::class);
        $linkCheckerFactory = $this->createMock(LinkCheckerFactory::class);

        $linkCheck = new LinkCheck($defs, $em, $acl, $metadata, $user, $wysiwygCheck, $linkCheckerFactory);

        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Document');
        $entity->method('hasId')->willReturn(true);
        $entity->method('getId')->willReturn('doc-1');
        $entity->method('isAttributeChanged')->willReturnCallback(
            static fn (string $a): bool => $a === 'fileId'
        );
        $entity->method('get')->willReturnCallback(
            static fn (string $a): mixed => $a === 'fileId' ? 'att-1' : null
        );
        $entity->method('getFetched')->willReturn(null);

        $linkCheck->processFields($entity);
    }

    // -------------------------------------------------------------------------
    // Audit F1 & F2: Admin/SuperAdmin Isolation, Half-Pair Edit/Delete, Unlinked Creator, Related/Email/Note Field EDIT ACL
    // -------------------------------------------------------------------------

    public function testF1RegularAdminCannotBypassSuperAdminOrSystemUserIsolationOrUploadingGuardOrDisabledAdminScope(): void
    {
        $regularAdmin = $this->createUserMock('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);

        $superAdminTarget = $this->createUserMock('admin-super');
        $superAdminTarget->method('isSuperAdmin')->willReturn(true);
        $superAdminTarget->method('isSystem')->willReturn(false);

        $systemTarget = $this->createUserMock('system');
        $systemTarget->method('isSuperAdmin')->willReturn(false);
        $systemTarget->method('isSystem')->willReturn(true);

        $noteOnSuper = $this->createNoteMock(parentType: User::ENTITY_TYPE, parentId: 'admin-super');

        $attOnSuper = $this->createAttachmentMock(relatedType: User::ENTITY_TYPE, relatedId: 'admin-super', field: 'avatar');
        $attOnSystem = $this->createAttachmentMock(parentType: User::ENTITY_TYPE, parentId: 'system', field: 'file');
        $attOnSuperNote = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'note-super');
        $uploadingOther = $this->createAttachmentMock(
            relatedType: 'Account',
            relatedId: 'acc-1',
            isBeingUploaded: true,
            createdById: 'admin-super',
        );

        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'admin-super', $superAdminTarget],
            [User::ENTITY_TYPE, 'system', $systemTarget],
            [Note::ENTITY_TYPE, 'note-super', $noteOnSuper],
        ]);
        $this->aclManager->method('checkAdmin')->with($regularAdmin)->willReturn(true);
        $this->aclManager->method('tryCheck')->willReturn(false);

        foreach ([$attOnSuper, $attOnSystem, $attOnSuperNote, $uploadingOther] as $idx => $att) {
            $this->assertFalse(
                $this->checker->checkEntityRead($regularAdmin, $att, $this->scopeData),
                "F1: regular admin must be denied READ on isolated attachment #{$idx}."
            );
            $this->assertFalse(
                $this->checker->checkEntityEdit($regularAdmin, $att, $this->scopeData),
                "F1: regular admin must be denied EDIT on isolated attachment #{$idx}."
            );
            $this->assertFalse(
                $this->checker->checkEntityDelete($regularAdmin, $att, $this->scopeData),
                "F1: regular admin must be denied DELETE on isolated attachment #{$idx}."
            );
        }

        // Super-admin retains full access.
        $superAdminActor = $this->createUserMock('admin-super-actor');
        $superAdminActor->method('isSuperAdmin')->willReturn(true);
        $superAdminActor->method('isEffectiveAdmin')->willReturn(true);

        $superAcl = $this->createMock(AclManager::class);
        $superAcl->method('checkAdmin')->with($superAdminActor)->willReturn(true);
        $superChecker = new AccessChecker($this->defaultAccessChecker, $superAcl, $this->entityManager, $this->streamService);

        $this->assertTrue($superChecker->checkEntityRead($superAdminActor, $attOnSuper, $this->scopeData));
        $this->assertTrue($superChecker->checkEntityEdit($superAdminActor, $attOnSuper, $this->scopeData));
        $this->assertTrue($superChecker->checkEntityDelete($superAdminActor, $attOnSuper, $this->scopeData));

        // Scope::ADMIN denied (isEffectiveAdmin=true, checkAdmin=false) must NOT short-circuit READ.
        $disabledAdmin = $this->createUserMock('admin-disabled');
        $disabledAdmin->method('isEffectiveAdmin')->willReturn(true);
        $disabledAdmin->method('isPortal')->willReturn(false);

        $disabledAcl = $this->createMock(AclManager::class);
        $disabledAcl->method('checkAdmin')->with($disabledAdmin)->willReturn(false);
        $disabledAcl->method('tryCheck')->willReturn(false);

        $disabledChecker = new AccessChecker($this->defaultAccessChecker, $disabledAcl, $this->entityManager, $this->streamService);
        $settingsAtt = $this->createAttachmentMock(relatedType: Settings::ENTITY_TYPE, relatedId: '1', field: 'secretKey');

        $this->assertFalse(
            $disabledChecker->checkEntityRead($disabledAdmin, $settingsAtt, $this->scopeData),
            'F1: disabled Scope::ADMIN must not short-circuit checkEntityRead via isEffectiveAdmin().'
        );
    }

    public function testF2EditAndDeleteEnforceHalfPairGuardInternalUnlinkedCreatorAndRelatedEmailNoteFieldEditAcls(): void
    {
        $user = $this->createUserMock('user-1');
        $portalUser = $this->createUserMock('portal-1', portalId: 'p-1');
        $account = $this->createEntityMock('Account', 'acc-1');
        $case = $this->createEntityMock('Case', 'case-1');

        $email = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
            ],
        ]);
        $email->set('id', 'email-1');

        $note = $this->createNoteMock(parentType: 'Account', parentId: 'acc-1');

        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Account', 'acc-1', $account],
            ['Case', 'case-1', $case],
            [Email::ENTITY_TYPE, 'email-1', $email],
            [Note::ENTITY_TYPE, 'note-1', $note],
        ]);

        $this->aclManager->method('checkAdmin')->willReturn(false);
        $this->defaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->defaultAccessChecker->method('checkEntityDelete')->willReturn(true);
        $this->portalDefaultAccessChecker->method('checkEntityEdit')->willReturn(true);
        $this->portalDefaultAccessChecker->method('checkEntityDelete')->willReturn(true);

        $this->aclManager->method('tryCheck')->willReturn(true);
        $this->portalAclManager->method('tryCheck')->willReturn(true);

        $fieldCheck = static fn (User $u, string $scope, string $field, string $action): bool => match (true) {
            $action === Table::ACTION_READ => true,
            $scope === 'Case' && $field === 'secretDoc' && $action === Table::ACTION_EDIT => false,
            $scope === Email::ENTITY_TYPE && $field === 'attachments' && $action === Table::ACTION_EDIT => false,
            $scope === Email::ENTITY_TYPE && $field === 'body' && $action === Table::ACTION_EDIT => false,
            $scope === Note::ENTITY_TYPE && $field === Note::FIELD_ATTACHMENTS && $action === Table::ACTION_EDIT => false,
            default => true,
        };
        $this->aclManager->method('checkField')->willReturnCallback($fieldCheck);
        $this->portalAclManager->method('checkField')->willReturnCallback($fieldCheck);

        // 1. Cross-side half-pairs denied for EDIT & DELETE in both Internal and Portal.
        $halfPairA = $this->createAttachmentMock(parentType: 'Account', parentId: 'acc-1', relatedType: 'Case', relatedId: null);
        $halfPairB = $this->createAttachmentMock(parentType: 'Case', parentId: null, relatedType: 'Account', relatedId: 'acc-1');

        foreach ([$halfPairA, $halfPairB] as $idx => $hp) {
            $this->assertFalse($this->checker->checkEntityEdit($user, $hp, $this->scopeData), "F2: Internal half-pair #{$idx} edit must be denied.");
            $this->assertFalse($this->checker->checkEntityDelete($user, $hp, $this->scopeData), "F2: Internal half-pair #{$idx} delete must be denied.");
            $this->assertFalse($this->portalChecker->checkEntityEdit($portalUser, $hp, $this->scopeData), "F2: Portal half-pair #{$idx} edit must be denied.");
            $this->assertFalse($this->portalChecker->checkEntityDelete($portalUser, $hp, $this->scopeData), "F2: Portal half-pair #{$idx} delete must be denied.");
        }

        // 2. Internal unlinked attachment denies non-creator and null-creator even when defaultAccessChecker returns true.
        $foreignUnlinked = $this->createAttachmentMock(parentType: 'Account', parentId: null, createdById: 'other-user');
        $nullUnlinked = $this->createAttachmentMock(parentType: 'Account', parentId: null, createdById: null);
        $ownUnlinked = $this->createAttachmentMock(parentType: 'Account', parentId: null, createdById: 'user-1');

        $this->assertFalse($this->checker->checkEntityEdit($user, $foreignUnlinked, $this->scopeData), 'F2: Internal non-creator unlinked edit must be denied.');
        $this->assertFalse($this->checker->checkEntityDelete($user, $foreignUnlinked, $this->scopeData), 'F2: Internal non-creator unlinked delete must be denied.');
        $this->assertFalse($this->checker->checkEntityEdit($user, $nullUnlinked, $this->scopeData), 'F2: Internal null-creator unlinked edit must be denied.');
        $this->assertFalse($this->checker->checkEntityDelete($user, $nullUnlinked, $this->scopeData), 'F2: Internal null-creator unlinked delete must be denied.');
        $this->assertTrue($this->checker->checkEntityEdit($user, $ownUnlinked, $this->scopeData));
        $this->assertTrue($this->checker->checkEntityDelete($user, $ownUnlinked, $this->scopeData));

        // 3. Dual-linked attachment: $related's targetField edit=no denies edit/delete in Internal & Portal.
        $dualFieldDenied = $this->createAttachmentMock(
            parentType: 'Account',
            parentId: 'acc-1',
            relatedType: 'Case',
            relatedId: 'case-1',
            field: 'secretDoc',
        );
        $this->assertFalse($this->checker->checkEntityEdit($user, $dualFieldDenied, $this->scopeData), 'F2: Internal dual-linked related field edit=no must be denied.');
        $this->assertFalse($this->checker->checkEntityDelete($user, $dualFieldDenied, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityEdit($portalUser, $dualFieldDenied, $this->scopeData), 'F2: Portal dual-linked related field edit=no must be denied.');
        $this->assertFalse($this->portalChecker->checkEntityDelete($portalUser, $dualFieldDenied, $this->scopeData));

        // 4. Email attachments with empty field / Inline role respect Email.attachments & Email.body EDIT ACL.
        $emailAtt = $this->createAttachmentMock(parentType: Email::ENTITY_TYPE, parentId: 'email-1', field: null);
        $emailInlineAtt = $this->createAttachmentMock(
            parentType: Email::ENTITY_TYPE,
            parentId: 'email-1',
            field: null,
            role: Attachment::ROLE_INLINE_ATTACHMENT,
        );
        $dualEmailRelated = $this->createAttachmentMock(
            parentType: 'Account',
            parentId: 'acc-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-1',
            field: null,
        );
        foreach ([$emailAtt, $emailInlineAtt, $dualEmailRelated] as $idx => $ea) {
            $this->assertFalse($this->checker->checkEntityEdit($user, $ea, $this->scopeData), "F2: Internal Email attachment #{$idx} edit must respect role/field EDIT ACL.");
            $this->assertFalse($this->checker->checkEntityDelete($user, $ea, $this->scopeData));
            $this->assertFalse($this->portalChecker->checkEntityEdit($portalUser, $ea, $this->scopeData), "F2: Portal Email attachment #{$idx} edit must respect role/field EDIT ACL.");
            $this->assertFalse($this->portalChecker->checkEntityDelete($portalUser, $ea, $this->scopeData));
        }

        // 5. Note attachment respects Note.attachments EDIT ACL.
        $noteAtt = $this->createAttachmentMock(parentType: Note::ENTITY_TYPE, parentId: 'note-1');
        $this->assertFalse($this->checker->checkEntityEdit($user, $noteAtt, $this->scopeData), 'F2: Internal Note attachment edit must respect Note.attachments EDIT ACL.');
        $this->assertFalse($this->checker->checkEntityDelete($user, $noteAtt, $this->scopeData));
        $this->assertFalse($this->portalChecker->checkEntityEdit($portalUser, $noteAtt, $this->scopeData), 'F2: Portal Note attachment edit must respect Note.attachments EDIT ACL.');
        $this->assertFalse($this->portalChecker->checkEntityDelete($portalUser, $noteAtt, $this->scopeData));
    }
}
