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

namespace tests\unit\Espo\Classes\Acl\Note;

use DateTimeImmutable;
use Espo\Classes\Acl\Note\AccessChecker;
use Espo\Classes\Acl\Note\OwnershipChecker as InternalNoteOwnershipChecker;
use Espo\Classes\AclPortal\Note\AccessChecker as PortalAccessChecker;
use Espo\Classes\AclPortal\Note\OwnershipChecker as PortalNoteOwnershipChecker;
use Espo\Classes\RecordHooks\Note\BeforeCreate as NoteBeforeCreateHook;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\Repository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\Api\DeleteFollowers;
use Espo\Tools\Stream\Api\DeleteNotePin;
use Espo\Tools\Stream\Api\GetStreamAttachments;
use Espo\Tools\Stream\Api\PostFollowers;
use Espo\Tools\Stream\Api\PostNotePin;
use Espo\Tools\Stream\FollowerRecordService;
use Espo\Tools\Stream\NoteUtil;
use Espo\Tools\Stream\RecordService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class NoteAclAndStreamApiSecurityTest extends TestCase
{
    // ---------------------------------------------------------------------
    // AclPortal\Note\AccessChecker — checkEntityCreate
    // ---------------------------------------------------------------------

    public function testPortalCreateDeniesWhenParentStreamDeniedEvenIfDefaultCreateAllowed(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $victimCase = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'victim-case-1');
        $note = $this->createNoteMock(
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'victim-case-1',
        );

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnMap([
                [$portalUser, $victimCase, Table::ACTION_READ, true],
                [$portalUser, $victimCase, Table::ACTION_STREAM, false],
            ]);

        $entityManager = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $entityManager->method('getEntityById')
            ->with(CaseObj::ENTITY_TYPE, 'victim-case-1')
            ->willReturn($victimCase);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse(
            $checker->checkEntityCreate($portalUser, $note, ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]))
        );
    }

    public function testPortalCreateDeniesWhenParentMissingEvenIfDefaultCreateAllowed(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $note = $this->createNoteMock(
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'missing-case-1',
        );

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $aclManager = $this->createMock(PortalAclManager::class);
        $entityManager = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $entityManager->method('getEntityById')
            ->with(CaseObj::ENTITY_TYPE, 'missing-case-1')
            ->willReturn(null);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse(
            $checker->checkEntityCreate($portalUser, $note, ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]))
        );
    }

    public function testPortalCreateDeniesWhenParentReadDeniedEvenIfParentStreamAllowed(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $note = $this->createNoteMock(
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
        );

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnMap([
                [$portalUser, $case, Table::ACTION_READ, false],
                [$portalUser, $case, Table::ACTION_STREAM, true],
            ]);

        $entityManager = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse(
            $checker->checkEntityCreate($portalUser, $note, ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]))
        );
    }

    public function testPortalCreateBeforeHookStripsInternalNoteFlag(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $note = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            isInternal: true,
        );
        $note->method('isPost')->willReturn(true);
        $note->expects($this->atLeastOnce())->method('setIsInternal')->with(false);

        $entityManager = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->with($case, Table::ACTION_READ)->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('streamDefs.Case.allowInternalNotes')->willReturn(true);

        $hook = new NoteBeforeCreateHook(
            $entityManager,
            $acl,
            $portalUser,
            $this->createMock(NoteUtil::class),
            $metadata,
        );

        $hook->process($note);
    }

    public function testPortalCreateDeniesOrphanedParentIdAndOrphanedParentType(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $checker = $this->createPortalChecker(
            $defaultChecker,
            $this->createMock(PortalAclManager::class),
            $entityManager,
        );

        $onlyId = $this->createNoteMock(parentType: null, parentId: 'case-1');
        $onlyType = $this->createNoteMock(parentType: CaseObj::ENTITY_TYPE, parentId: null);
        $zeroIdWithoutType = $this->createNoteMock(parentType: null, parentId: '0');

        $scopeData = ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]);

        $this->assertFalse($checker->checkEntityCreate($portalUser, $onlyId, $scopeData));
        $this->assertFalse($checker->checkEntityCreate($portalUser, $onlyType, $scopeData));
        $this->assertFalse($checker->checkEntityCreate($portalUser, $zeroIdWithoutType, $scopeData));
    }

    public function testPortalCreateDeniesUnknownParentTypeWithoutThrowing(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $note = $this->createNoteMock(parentType: 'NonExistentScope', parentId: 'id-1');

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('NonExistentScope')->willReturn(false);
        $entityManager->expects($this->never())->method('getEntityById');

        $checker = $this->createPortalChecker(
            $defaultChecker,
            $this->createMock(PortalAclManager::class),
            $entityManager,
        );

        $this->assertFalse(
            $checker->checkEntityCreate($portalUser, $note, ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]))
        );
    }

    public function testPortalCreateDeniesWhenParentStreamCheckReturnsFalseFromTryCheck(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $parent = $this->createEntityMock('CustomEntity', 'id-1');
        $note = $this->createNoteMock(parentType: 'CustomEntity', parentId: 'id-1');

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnMap([
                [$portalUser, $parent, Table::ACTION_READ, true],
                [$portalUser, $parent, Table::ACTION_STREAM, false],
            ]);

        $entityManager = $this->createRdbEntityManagerMock(['CustomEntity']);
        $entityManager->method('getEntityById')->with('CustomEntity', 'id-1')->willReturn($parent);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse(
            $checker->checkEntityCreate($portalUser, $note, ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]))
        );
    }

    public function testPortalCreateAllowsValidParentedAndParentlessNotes(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $email = $this->createEntityMock(Email::ENTITY_TYPE, 'email-1');

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnMap([
                [$portalUser, $case, Table::ACTION_READ, true],
                [$portalUser, $case, Table::ACTION_STREAM, true],
                [$portalUser, $email, Table::ACTION_READ, true],
            ]);

        $entityManager = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE, Email::ENTITY_TYPE]);
        $entityManager->method('getEntityById')
            ->willReturnMap([
                [CaseObj::ENTITY_TYPE, 'case-1', $case],
                [Email::ENTITY_TYPE, 'email-1', $email],
            ]);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);
        $scopeData = ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]);

        // Parented + readable related.
        $this->assertTrue($checker->checkEntityCreate(
            $portalUser,
            $this->createNoteMock(
                parentType: CaseObj::ENTITY_TYPE,
                parentId: 'case-1',
                relatedType: Email::ENTITY_TYPE,
                relatedId: 'email-1',
            ),
            $scopeData,
        ));

        // Parentless when defaultAccessChecker allows.
        $this->assertTrue($checker->checkEntityCreate(
            $portalUser,
            $this->createNoteMock(),
            $scopeData,
        ));

        // Parentless denied when defaultAccessChecker denies.
        $denyingDefault = $this->createMock(PortalDefaultAccessChecker::class);
        $denyingDefault->method('checkEntityCreate')->willReturn(false);
        $denyingChecker = $this->createPortalChecker($denyingDefault, $aclManager, $entityManager);

        $this->assertFalse($denyingChecker->checkEntityCreate($portalUser, $this->createNoteMock(), $scopeData));
    }

    // ---------------------------------------------------------------------
    // AclPortal\Note\AccessChecker — checkEntityRead
    // ---------------------------------------------------------------------

    public function testPortalReadDeniesSoftDeletedRelatedWhenNotReadAll(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $emailNote = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'deleted-email-1',
            related: null,
        );
        $leadNote = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
            relatedType: Lead::ENTITY_TYPE,
            relatedId: 'deleted-lead-1',
            related: null,
        );

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnMap([
                [$portalUser, $case, Table::ACTION_READ, true],
                [$portalUser, $case, Table::ACTION_STREAM, true],
                [$portalUser, Email::ENTITY_TYPE, Table::ACTION_READ, true],
                [$portalUser, Lead::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_OWN);

        $entityManager = $this->createRdbEntityManagerMock([Email::ENTITY_TYPE, Lead::ENTITY_TYPE, CaseObj::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->willReturnMap([
            [CaseObj::ENTITY_TYPE, 'case-1', $case],
            [Email::ENTITY_TYPE, 'deleted-email-1', null],
            [Lead::ENTITY_TYPE, 'deleted-lead-1', null],
        ]);

        $checker = $this->createPortalChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($portalUser, $emailNote, ScopeData::fromRaw(true)));
        $this->assertFalse($checker->checkEntityRead($portalUser, $leadNote, ScopeData::fromRaw(true)));
    }

    public function testPortalReadAllowsSoftDeletedGenericRelatedWhenReadAllAndDeniesDeletedEmail(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $leadNote = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
            relatedType: Lead::ENTITY_TYPE,
            relatedId: 'deleted-lead-1',
            related: null,
        );
        $emailNote = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'deleted-email-1',
            related: null,
        );

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnMap([
                [$portalUser, $case, Table::ACTION_READ, true],
                [$portalUser, $case, Table::ACTION_STREAM, true],
                [$portalUser, Lead::ENTITY_TYPE, Table::ACTION_READ, true],
                [$portalUser, Email::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $entityManager = $this->createRdbEntityManagerMock([Email::ENTITY_TYPE, Lead::ENTITY_TYPE, CaseObj::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->willReturnMap([
            [CaseObj::ENTITY_TYPE, 'case-1', $case],
            [Lead::ENTITY_TYPE, 'deleted-lead-1', null],
            [Email::ENTITY_TYPE, 'deleted-email-1', null],
        ]);

        $checker = $this->createPortalChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );
        $checker->setMetadata($this->createMock(\Espo\Core\Utils\Metadata::class));

        $this->assertTrue($checker->checkEntityRead($portalUser, $leadNote, ScopeData::fromRaw(true)));
        // Email-backed notes always require a live readable Email entity.
        $this->assertFalse($checker->checkEntityRead($portalUser, $emailNote, ScopeData::fromRaw(true)));
    }

    public function testPortalReadDeniesSoftDeletedRelatedWhenUnknownRepository(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $note = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
            relatedType: 'UnknownScope',
            relatedId: 'id-1',
            related: null,
        );

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('checkEntityStream')->willReturn(true);
        $aclManager->method('checkReadAll')->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('UnknownScope')->willReturn(false);

        $checker = $this->createPortalChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($portalUser, $note, ScopeData::fromRaw(true)));
    }

    public function testPortalReadDeniesPartialRelatedOrPartialParent(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('checkEntityStream')->willReturn(true);

        $checker = $this->createPortalChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $aclManager,
            $this->createMock(EntityManager::class),
        );

        // RelatedId without relatedType.
        $this->assertFalse($checker->checkEntityRead(
            $portalUser,
            $this->createNoteMock(
                parentType: CaseObj::ENTITY_TYPE,
                parentId: 'case-1',
                parent: $case,
                relatedType: null,
                relatedId: 'rel-1',
            ),
            ScopeData::fromRaw(true),
        ));

        // ParentId without parentType (even if createdById matches user!).
        $this->assertFalse($checker->checkEntityRead(
            $portalUser,
            $this->createNoteMock(
                type: Note::TYPE_POST,
                parentType: null,
                parentId: 'case-1',
                createdById: 'portal-1',
            ),
            ScopeData::fromRaw(true),
        ));

        // ParentType without parentId.
        $this->assertFalse($checker->checkEntityRead(
            $portalUser,
            $this->createNoteMock(
                type: Note::TYPE_POST,
                parentType: CaseObj::ENTITY_TYPE,
                parentId: null,
                createdById: 'portal-1',
            ),
            ScopeData::fromRaw(true),
        ));
    }

    public function testPortalReadRequiresBothParentReadAndStreamAndCatchesNotImplemented(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $note = $this->createNoteMock(
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
        );

        // Stream true, Read false -> denied.
        $aclNoRead = $this->createMock(PortalAclManager::class);
        $aclNoRead->method('tryCheck')
            ->willReturnMap([
                [$portalUser, $case, Table::ACTION_READ, false],
                [$portalUser, $case, Table::ACTION_STREAM, true],
            ]);

        $entityManager = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);

        $checkerNoRead = $this->createPortalChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $aclNoRead,
            $entityManager,
        );

        $this->assertFalse($checkerNoRead->checkEntityRead($portalUser, $note, ScopeData::fromRaw(true)));

        // Read true, Stream false (e.g. NotImplemented caught by tryCheck) -> denied.
        $aclNoStream = $this->createMock(PortalAclManager::class);
        $aclNoStream->method('tryCheck')
            ->willReturnMap([
                [$portalUser, $case, Table::ACTION_READ, true],
                [$portalUser, $case, Table::ACTION_STREAM, false],
            ]);

        $checkerNoStream = $this->createPortalChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $aclNoStream,
            $entityManager,
        );

        $this->assertFalse($checkerNoStream->checkEntityRead($portalUser, $note, ScopeData::fromRaw(true)));
    }

    // ---------------------------------------------------------------------
    // AclPortal\Note\AccessChecker — checkEntityEdit & checkEntityDelete
    // ---------------------------------------------------------------------

    public function testPortalEditAndDeleteDenyInternalNote(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $note = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
            isInternal: true,
            createdById: 'portal-1',
            createdAt: (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        );

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $entityManager = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);
        $scopeData = ScopeData::fromRaw((object) ['edit' => Table::LEVEL_OWN, 'delete' => Table::LEVEL_OWN]);

        $this->assertFalse($checker->checkEntityEdit($portalUser, $note, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($portalUser, $note, $scopeData));
    }

    public function testPortalEditAndDeleteDenyWhenParentAccessLostOrMissing(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $reassignedCase = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-reassigned');
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(false);

        $entityManager = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->willReturnMap([
            [CaseObj::ENTITY_TYPE, 'case-reassigned', $reassignedCase],
            [CaseObj::ENTITY_TYPE, 'case-deleted', null],
        ]);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);
        $scopeData = ScopeData::fromRaw((object) ['edit' => Table::LEVEL_OWN, 'delete' => Table::LEVEL_OWN]);

        // Reassigned parent (lost access).
        $lostAccessNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-reassigned',
            parent: $reassignedCase,
            createdById: 'portal-1',
            createdAt: $now,
        );
        $this->assertFalse($checker->checkEntityEdit($portalUser, $lostAccessNote, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($portalUser, $lostAccessNote, $scopeData));

        // Deleted/missing parent.
        $deletedParentNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-deleted',
            parent: null,
            createdById: 'portal-1',
            createdAt: $now,
        );
        $this->assertFalse($checker->checkEntityEdit($portalUser, $deletedParentNote, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($portalUser, $deletedParentNote, $scopeData));
    }

    public function testPortalEditAndDeleteDenyNonPostNoteAndAllowOwnPostOnAccessibleParent(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $ownershipChecker = new PortalNoteOwnershipChecker();
        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkOwnershipOwn')
            ->willReturnCallback(static fn (User $u, Entity $e): bool => $ownershipChecker->checkOwn($u, $e));
        $aclManager->method('tryCheck')
            ->willReturnMap([
                [$portalUser, $case, Table::ACTION_READ, true],
                [$portalUser, $case, Table::ACTION_STREAM, true],
            ]);

        $entityManager = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);
        $scopeData = ScopeData::fromRaw((object) ['edit' => Table::LEVEL_OWN, 'delete' => Table::LEVEL_OWN]);

        // Non-Post note denied by PortalNoteOwnershipChecker.
        $updateNote = $this->createNoteMock(
            type: Note::TYPE_UPDATE,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
            createdById: 'portal-1',
            createdAt: $now,
        );
        $this->assertFalse($checker->checkEntityEdit($portalUser, $updateNote, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($portalUser, $updateNote, $scopeData));

        // Own Post note on accessible parent allowed.
        $ownPost = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
            createdById: 'portal-1',
            createdAt: $now,
        );
        $this->assertTrue($checker->checkEntityEdit($portalUser, $ownPost, $scopeData));
        $this->assertTrue($checker->checkEntityDelete($portalUser, $ownPost, $scopeData));
    }

    // ---------------------------------------------------------------------
    // Acl\Note\AccessChecker — checkEntityCreate
    // ---------------------------------------------------------------------

    public function testInternalCreateDeniesOrphanedParentIdOrParentType(): void
    {
        $user = $this->createUserMock('user-1');

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $checker = $this->createInternalChecker(
            $defaultChecker,
            $this->createMock(AclManager::class),
            $entityManager,
        );

        $scopeData = ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]);

        $this->assertFalse($checker->checkEntityCreate(
            $user,
            $this->createNoteMock(parentType: null, parentId: 'acc-1'),
            $scopeData,
        ));

        $this->assertFalse($checker->checkEntityCreate(
            $user,
            $this->createNoteMock(parentType: Account::ENTITY_TYPE, parentId: null),
            $scopeData,
        ));
    }

    public function testInternalCreateDeniesUnknownParentTypeWithoutThrowing(): void
    {
        $user = $this->createUserMock('user-1');

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('FakeEntity')->willReturn(false);
        $entityManager->expects($this->never())->method('getEntityById');

        $checker = $this->createInternalChecker(
            $defaultChecker,
            $this->createMock(AclManager::class),
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityCreate(
            $user,
            $this->createNoteMock(parentType: 'FakeEntity', parentId: 'id-1'),
            ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]),
        ));
    }

    public function testInternalCreateRequiresBothParentReadAndStreamAndCatchesNotImplemented(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $note = $this->createNoteMock(parentType: Account::ENTITY_TYPE, parentId: 'acc-1');
        $scopeData = ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $entityManager = $this->createRdbEntityManagerMock([Account::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);

        // Stream allowed, Read denied -> false.
        $aclNoRead = $this->createMock(AclManager::class);
        $aclNoRead->method('tryCheck')
            ->willReturnMap([
                [$user, $account, Table::ACTION_READ, false],
                [$user, $account, Table::ACTION_STREAM, true],
            ]);

        $checkerNoRead = $this->createInternalChecker($defaultChecker, $aclNoRead, $entityManager);
        $this->assertFalse($checkerNoRead->checkEntityCreate($user, $note, $scopeData));

        // Read allowed, Stream denied (e.g. NotImplemented caught by tryCheck) -> false.
        $aclNoStream = $this->createMock(AclManager::class);
        $aclNoStream->method('tryCheck')
            ->willReturnMap([
                [$user, $account, Table::ACTION_READ, true],
                [$user, $account, Table::ACTION_STREAM, false],
            ]);

        $checkerNoStream = $this->createInternalChecker($defaultChecker, $aclNoStream, $entityManager);
        $this->assertFalse($checkerNoStream->checkEntityCreate($user, $note, $scopeData));
    }

    public function testInternalCreateAllowsValidParentedAndParentlessNotes(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $lead = $this->createEntityMock(Lead::ENTITY_TYPE, 'lead-1');
        $scopeData = ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnMap([
                [$user, $account, Table::ACTION_READ, true],
                [$user, $account, Table::ACTION_STREAM, true],
                [$user, $lead, Table::ACTION_READ, true],
            ]);

        $entityManager = $this->createRdbEntityManagerMock([Account::ENTITY_TYPE, Lead::ENTITY_TYPE]);
        $entityManager->method('getEntityById')
            ->willReturnMap([
                [Account::ENTITY_TYPE, 'acc-1', $account],
                [Lead::ENTITY_TYPE, 'lead-1', $lead],
            ]);

        $checker = $this->createInternalChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertTrue($checker->checkEntityCreate(
            $user,
            $this->createNoteMock(
                parentType: Account::ENTITY_TYPE,
                parentId: 'acc-1',
                relatedType: Lead::ENTITY_TYPE,
                relatedId: 'lead-1',
            ),
            $scopeData,
        ));

        $this->assertTrue($checker->checkEntityCreate($user, $this->createNoteMock(), $scopeData));
    }

    // ---------------------------------------------------------------------
    // Acl\Note\AccessChecker — checkEntityRead
    // ---------------------------------------------------------------------

    public function testInternalReadDeniesSoftDeletedRelatedWhenNotReadAll(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $note = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: Lead::ENTITY_TYPE,
            relatedId: 'deleted-lead-1',
            related: null,
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnMap([
                [$user, $account, Table::ACTION_READ, true],
                [$user, $account, Table::ACTION_STREAM, true],
                [$user, Lead::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);
        $aclManager->method('getLevel')->with($user, Lead::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_TEAM);

        $entityManager = $this->createRdbEntityManagerMock([Lead::ENTITY_TYPE, Account::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->willReturnMap([
            [Account::ENTITY_TYPE, 'acc-1', $account],
            [Lead::ENTITY_TYPE, 'deleted-lead-1', null],
        ]);

        $checker = $this->createInternalChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($user, $note, ScopeData::fromRaw(true)));
    }

    public function testInternalReadAllowsSoftDeletedRelatedWhenReadAllAndCatchesNotImplemented(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $note = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: Lead::ENTITY_TYPE,
            relatedId: 'deleted-lead-1',
            related: null,
        );

        $entityManager = $this->createRdbEntityManagerMock([Lead::ENTITY_TYPE, Account::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->willReturnMap([
            [Account::ENTITY_TYPE, 'acc-1', $account],
            [Lead::ENTITY_TYPE, 'deleted-lead-1', null],
        ]);

        // Read all -> allowed.
        $aclAllow = $this->createMock(AclManager::class);
        $aclAllow->method('tryCheck')
            ->willReturnMap([
                [$user, $account, Table::ACTION_READ, true],
                [$user, $account, Table::ACTION_STREAM, true],
                [$user, Lead::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);
        $aclAllow->method('getLevel')->with($user, Lead::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_ALL);

        $checkerAllow = $this->createInternalChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclAllow,
            $entityManager,
        );
        $checkerAllow->setMetadata($this->createMock(\Espo\Core\Utils\Metadata::class));
        $this->assertTrue($checkerAllow->checkEntityRead($user, $note, ScopeData::fromRaw(true)));

        // tryCheck on relatedType returns false (e.g. NotImplemented) -> fail closed.
        $aclNotImpl = $this->createMock(AclManager::class);
        $aclNotImpl->method('tryCheck')
            ->willReturnMap([
                [$user, $account, Table::ACTION_READ, true],
                [$user, $account, Table::ACTION_STREAM, true],
                [$user, Lead::ENTITY_TYPE, Table::ACTION_READ, false],
            ]);

        $checkerNotImpl = $this->createInternalChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclNotImpl,
            $entityManager,
        );
        $this->assertFalse($checkerNotImpl->checkEntityRead($user, $note, ScopeData::fromRaw(true)));
    }

    public function testInternalReadDeniesPartialRelatedOrPartialParent(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('checkEntityStream')->willReturn(true);

        $checker = $this->createInternalChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $this->createMock(EntityManager::class),
        );

        // Partial related.
        $this->assertFalse($checker->checkEntityRead(
            $user,
            $this->createNoteMock(
                parentType: Account::ENTITY_TYPE,
                parentId: 'acc-1',
                parent: $account,
                relatedType: null,
                relatedId: 'lead-1',
            ),
            ScopeData::fromRaw(true),
        ));

        // Partial parent (even on TARGET_ALL Post!).
        $this->assertFalse($checker->checkEntityRead(
            $user,
            $this->createNoteMock(
                type: Note::TYPE_POST,
                parentType: null,
                parentId: 'acc-1',
                targetType: Note::TARGET_ALL,
            ),
            ScopeData::fromRaw(true),
        ));
    }

    public function testInternalReadRequiresBothParentReadAndStreamAndCatchesNotImplemented(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $note = $this->createNoteMock(
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
        );

        // Stream allowed, Read denied -> false.
        $aclNoRead = $this->createMock(AclManager::class);
        $aclNoRead->method('checkEntityRead')->with($user, $account)->willReturn(false);
        $aclNoRead->method('checkEntityStream')->with($user, $account)->willReturn(true);

        $checkerNoRead = $this->createInternalChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclNoRead,
            $this->createMock(EntityManager::class),
        );
        $this->assertFalse($checkerNoRead->checkEntityRead($user, $note, ScopeData::fromRaw(true)));

        // Stream throws NotImplemented -> false.
        $aclNotImpl = $this->createMock(AclManager::class);
        $aclNotImpl->method('checkEntityRead')->with($user, $account)->willReturn(true);
        $aclNotImpl->method('checkEntityStream')
            ->with($user, $account)
            ->willThrowException(new NotImplemented('No stream.'));

        $checkerNotImpl = $this->createInternalChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclNotImpl,
            $this->createMock(EntityManager::class),
        );
        $this->assertFalse($checkerNotImpl->checkEntityRead($user, $note, ScopeData::fromRaw(true)));
    }

    public function testInternalReadAdminAndParentlessTargetsStillWork(): void
    {
        $admin = $this->createUserMock('admin-1', isEffectiveAdmin: true);
        $user = $this->createUserMock('user-1', teamIdList: ['team-1']);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getPermissionLevel')
            ->with($user, Permission::PORTAL)
            ->willReturn(Table::LEVEL_YES);

        $checker = $this->createInternalChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $this->createMock(EntityManager::class),
        );

        $this->assertTrue($checker->checkEntityRead($admin, $this->createNoteMock(type: Note::TYPE_UPDATE), ScopeData::fromRaw(true)));

        $teamPost = $this->createNoteMock(
            type: Note::TYPE_POST,
            targetType: Note::TARGET_TEAMS,
            linkMultipleIds: [Field::TEAMS => ['team-1']],
        );
        $this->assertTrue($checker->checkEntityRead($user, $teamPost, ScopeData::fromRaw(true)));

        $userPost = $this->createNoteMock(
            type: Note::TYPE_POST,
            targetType: Note::TARGET_USERS,
            linkMultipleIds: [Note::LINK_USERS => ['user-1']],
        );
        $this->assertTrue($checker->checkEntityRead($user, $userPost, ScopeData::fromRaw(true)));

        $portalPost = $this->createNoteMock(
            type: Note::TYPE_POST,
            targetType: Note::TARGET_PORTALS,
        );
        $this->assertTrue($checker->checkEntityRead($user, $portalPost, ScopeData::fromRaw(true)));
    }

    // ---------------------------------------------------------------------
    // Acl\Note\AccessChecker — checkEntityEdit & checkEntityDelete
    // ---------------------------------------------------------------------

    public function testInternalEditAndDeleteDenyNonAdminWhenParentAccessLostOrPartial(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturn(true);
        $aclManager->method('checkEntityRead')->with($user, $account)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($user, $account)->willReturn(false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Account::ENTITY_TYPE)->willReturn(true);

        $checker = $this->createInternalChecker($defaultChecker, $aclManager, $entityManager);
        $scopeData = ScopeData::fromRaw((object) ['edit' => Table::LEVEL_OWN, 'delete' => Table::LEVEL_OWN]);

        // Parent stream revoked.
        $noteLostStream = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            createdById: 'user-1',
            createdAt: $now,
        );
        $this->assertFalse($checker->checkEntityEdit($user, $noteLostStream, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($user, $noteLostStream, $scopeData));

        // Partial parent link.
        $notePartialParent = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: null,
            createdById: 'user-1',
            createdAt: $now,
        );
        $this->assertFalse($checker->checkEntityEdit($user, $notePartialParent, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($user, $notePartialParent, $scopeData));

        // Deleted parent.
        $noteDeletedParent = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-deleted',
            parent: null,
            createdById: 'user-1',
            createdAt: $now,
        );
        $this->assertFalse($checker->checkEntityEdit($user, $noteDeletedParent, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($user, $noteDeletedParent, $scopeData));
    }

    public function testInternalEditAndDeleteDenyNonPostForNonAdminAndAllowValidPostOrAdmin(): void
    {
        $user = $this->createUserMock('user-1');
        $admin = $this->createUserMock('admin-1', isEffectiveAdmin: true);
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $ownershipChecker = new InternalNoteOwnershipChecker();
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkOwnershipOwn')
            ->willReturnCallback(static fn (User $u, Entity $e): bool => $ownershipChecker->checkOwn($u, $e));
        $aclManager->method('tryCheck')
            ->willReturnMap([
                [$user, $account, Table::ACTION_READ, true],
                [$user, $account, Table::ACTION_STREAM, true],
            ]);

        $entityManager = $this->createRdbEntityManagerMock([Account::ENTITY_TYPE]);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);

        $checker = $this->createInternalChecker($defaultChecker, $aclManager, $entityManager);
        $scopeData = ScopeData::fromRaw((object) ['edit' => Table::LEVEL_OWN, 'delete' => Table::LEVEL_OWN]);

        $nonPost = $this->createNoteMock(
            type: Note::TYPE_ASSIGN,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            createdById: 'user-1',
            createdAt: $now,
        );
        $this->assertFalse($checker->checkEntityEdit($user, $nonPost, $scopeData));
        $this->assertFalse($checker->checkEntityDelete($user, $nonPost, $scopeData));

        // Admin always allowed.
        $this->assertTrue($checker->checkEntityEdit($admin, $nonPost, $scopeData));
        $this->assertTrue($checker->checkEntityDelete($admin, $nonPost, $scopeData));

        // Non-admin own Post on accessible parent allowed.
        $ownPost = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            createdById: 'user-1',
            createdAt: $now,
        );
        $this->assertTrue($checker->checkEntityEdit($user, $ownPost, $scopeData));
        $this->assertTrue($checker->checkEntityDelete($user, $ownPost, $scopeData));
    }

    public function testEditAndDeleteDenyRevokedSoftDeletedOrPartialRelatedForInternalAndPortal(): void
    {
        $user = $this->createUserMock('user-1');
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $forbiddenLead = $this->createEntityMock(Lead::ENTITY_TYPE, 'lead-revoked');
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $scopeData = ScopeData::fromRaw((object) ['edit' => Table::LEVEL_OWN, 'delete' => Table::LEVEL_OWN]);

        $internalDefault = $this->createMock(DefaultAccessChecker::class);
        $internalDefault->method('checkEntityEdit')->willReturn(true);
        $internalDefault->method('checkEntityDelete')->willReturn(true);

        $internalAcl = $this->createMock(AclManager::class);
        $internalAcl->method('checkOwnershipOwn')->willReturn(true);
        $internalAcl->method('checkEntityRead')->with($user, $account)->willReturn(true);
        $internalAcl->method('checkEntityStream')->with($user, $account)->willReturn(true);
        $internalAcl->method('tryCheck')->with($user, $forbiddenLead, Table::ACTION_READ)->willReturn(false);
        $internalAcl->method('checkReadAll')->with($user, Lead::ENTITY_TYPE)->willReturn(false);

        $internalEm = $this->createMock(EntityManager::class);
        $internalEm->method('hasRepository')->willReturn(true);

        $internalChecker = $this->createInternalChecker($internalDefault, $internalAcl, $internalEm);

        // 1. Revoked related entity on own Post note -> edit & delete MUST be denied.
        $revokedRelatedNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: Lead::ENTITY_TYPE,
            relatedId: 'lead-revoked',
            related: $forbiddenLead,
            createdById: 'user-1',
            createdAt: $now,
        );
        $this->assertFalse($internalChecker->checkEntityEdit($user, $revokedRelatedNote, $scopeData));
        $this->assertFalse($internalChecker->checkEntityDelete($user, $revokedRelatedNote, $scopeData));

        // 2. Soft-deleted related entity without read-all -> edit & delete MUST be denied.
        $deletedRelatedNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: Lead::ENTITY_TYPE,
            relatedId: 'lead-deleted',
            related: null,
            createdById: 'user-1',
            createdAt: $now,
        );
        $this->assertFalse($internalChecker->checkEntityEdit($user, $deletedRelatedNote, $scopeData));
        $this->assertFalse($internalChecker->checkEntityDelete($user, $deletedRelatedNote, $scopeData));

        // 3. Portal user with revoked related on accessible Case -> edit & delete MUST be denied.
        $portalDefault = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefault->method('checkEntityEdit')->willReturn(true);
        $portalDefault->method('checkEntityDelete')->willReturn(true);

        $portalAcl = $this->createMock(PortalAclManager::class);
        $portalAcl->method('checkOwnershipOwn')->willReturn(true);
        $portalAcl->method('checkEntityRead')->with($portalUser, $case)->willReturn(true);
        $portalAcl->method('checkEntityStream')->with($portalUser, $case)->willReturn(true);
        $portalAcl->method('tryCheck')->with($portalUser, $forbiddenLead, Table::ACTION_READ)->willReturn(false);

        $portalChecker = $this->createPortalChecker($portalDefault, $portalAcl, $internalEm);

        $portalRevokedNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
            relatedType: Lead::ENTITY_TYPE,
            relatedId: 'lead-revoked',
            related: $forbiddenLead,
            createdById: 'portal-1',
            createdAt: $now,
        );
        $this->assertFalse($portalChecker->checkEntityEdit($portalUser, $portalRevokedNote, $scopeData));
        $this->assertFalse($portalChecker->checkEntityDelete($portalUser, $portalRevokedNote, $scopeData));
    }

    public function testHasRepositoryCheckedBeforeCallingNoteGetRelatedAndGetParent(): void
    {
        $user = $this->createUserMock('user-1');
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');

        $emNoRepo = $this->createMock(EntityManager::class);
        $emNoRepo->method('hasRepository')->willReturn(false);

        $internalChecker = $this->createInternalChecker(
            $this->createMock(DefaultAccessChecker::class),
            $this->createMock(AclManager::class),
            $emNoRepo,
        );
        $portalChecker = $this->createPortalChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $this->createMock(PortalAclManager::class),
            $emNoRepo,
        );

        // Unknown relatedType: getRelated() MUST NEVER be called.
        $badRelatedNote = $this->createMock(Note::class);
        $badRelatedNote->method('isInternal')->willReturn(false);
        $badRelatedNote->method('getRelatedType')->willReturn('MissingScope');
        $badRelatedNote->method('getRelatedId')->willReturn('id-1');
        $badRelatedNote->expects($this->never())->method('getRelated');

        $this->assertFalse($internalChecker->checkEntityRead($user, $badRelatedNote, ScopeData::fromRaw(true)));
        $this->assertFalse($portalChecker->checkEntityRead($portalUser, $badRelatedNote, ScopeData::fromRaw(true)));

        // Unknown parentType: getParent() MUST NEVER be called.
        $badParentNote = $this->createMock(Note::class);
        $badParentNote->method('isInternal')->willReturn(false);
        $badParentNote->method('getRelatedType')->willReturn(null);
        $badParentNote->method('getRelatedId')->willReturn(null);
        $badParentNote->method('getRelated')->willReturn(null);
        $badParentNote->method('getParentType')->willReturn('MissingParentScope');
        $badParentNote->method('getParentId')->willReturn('p-1');
        $badParentNote->expects($this->never())->method('getParent');

        $this->assertFalse($internalChecker->checkEntityRead($user, $badParentNote, ScopeData::fromRaw(true)));
        $this->assertFalse($portalChecker->checkEntityRead($portalUser, $badParentNote, ScopeData::fromRaw(true)));
    }

    public function testBeforeCreateHookRejectsNonPostTypesForNonAdminAndPortalButAllowsPostAndAdmin(): void
    {
        $user = $this->createUserMock('user-1');
        $admin = $this->createUserMock('admin-1', isEffectiveAdmin: true);
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $em = $this->createRdbEntityManagerMock([Account::ENTITY_TYPE, CaseObj::ENTITY_TYPE]);
        $em->method('getEntityById')->willReturnMap([
            [Account::ENTITY_TYPE, 'acc-1', $account],
            [CaseObj::ENTITY_TYPE, 'case-1', $case],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $noteUtil = $this->createMock(NoteUtil::class);

        $forgedStatus = $this->createNoteMock(type: Note::TYPE_STATUS, parentType: Account::ENTITY_TYPE, parentId: 'acc-1');
        $forgedStatus->method('isPost')->willReturn(false);

        $forgedPortalEmail = $this->createNoteMock(type: Note::TYPE_EMAIL_RECEIVED, parentType: CaseObj::ENTITY_TYPE, parentId: 'case-1');
        $forgedPortalEmail->method('isPost')->willReturn(false);

        $validPost = $this->createNoteMock(type: Note::TYPE_POST, parentType: Account::ENTITY_TYPE, parentId: 'acc-1');
        $validPost->method('isPost')->willReturn(true);

        // Forged system note type rejected for non-admin & portal.
        $userHook = new NoteBeforeCreateHook($em, $acl, $user, $noteUtil, $metadata);
        $threwUser = false;
        try {
            $userHook->process($forgedStatus);
        } catch (Forbidden) {
            $threwUser = true;
        }
        $this->assertTrue($threwUser, 'Non-admin must not be able to create non-Post note.');

        $portalHook = new NoteBeforeCreateHook($em, $acl, $portalUser, $noteUtil, $metadata);
        $threwPortal = false;
        try {
            $portalHook->process($forgedPortalEmail);
        } catch (Forbidden) {
            $threwPortal = true;
        }
        $this->assertTrue($threwPortal, 'Portal user must not be able to create non-Post note.');

        // Admin allowed to create system note types; regular user allowed to create Post.
        $adminHook = new NoteBeforeCreateHook($em, $acl, $admin, $noteUtil, $metadata);
        $adminHook->process($forgedStatus);
        $userHook->process($validPost);
        $this->addToAssertionCount(2);
    }

    // ---------------------------------------------------------------------
    // Tools\Stream\Api\PostNotePin
    // ---------------------------------------------------------------------

    public function testPostNotePinRejectsPortalUserWhenNoteReadOrParentEditDenied(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $internalNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            isInternal: true,
        );
        $publicNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            isInternal: false,
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')
            ->willReturnMap([
                ['note-internal', $internalNote],
                ['note-public', $publicNote],
            ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', CaseObj::ENTITY_TYPE, 'stream'])->willReturn(true);

        // 1. Portal user cannot read internal note -> Forbidden before parent lookup or save.
        $emNoRead = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $emNoRead->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $emNoRead->expects($this->never())->method('getEntityById');
        $emNoRead->expects($this->never())->method('saveEntity');

        $aclNoRead = $this->createMock(Acl::class);
        $aclNoRead->expects($this->once())->method('checkEntityRead')->with($internalNote)->willReturn(false);
        $aclNoRead->expects($this->never())->method('tryCheck');

        $actionNoRead = new PostNotePin(
            $this->createMock(Config::class),
            $emNoRead,
            $aclNoRead,
            $metadata,
            $portalUser,
        );

        try {
            $actionNoRead->process($this->createRequestMock(['id' => 'note-internal']));
            $this->fail('Expected Forbidden when portal user cannot read internal note.');
        } catch (Forbidden $e) {
            $this->assertSame('No read access.', $e->getMessage());
        }

        // 2. Portal user can read public note but lacks parent edit access -> Forbidden, zero saves.
        $emNoEdit = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $emNoEdit->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $emNoEdit->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $emNoEdit->expects($this->never())->method('saveEntity');

        $aclNoEdit = $this->createMock(Acl::class);
        $aclNoEdit->method('checkEntityRead')->with($publicNote)->willReturn(true);
        $aclNoEdit->expects($this->once())
            ->method('tryCheck')
            ->with($case, Table::ACTION_EDIT)
            ->willReturn(false);

        $actionNoEdit = new PostNotePin(
            $this->createMock(Config::class),
            $emNoEdit,
            $aclNoEdit,
            $metadata,
            $portalUser,
        );

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent edit access.');

        $actionNoEdit->process($this->createRequestMock(['id' => 'note-public']));
    }

    public function testPostNotePinRejectsEmptyOrMissingIdBeforeNoteLookup(): void
    {
        $user = $this->createUserMock('user-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $action = new PostNotePin(
            $this->createMock(Config::class),
            $entityManager,
            $this->createMock(Acl::class),
            $this->createMock(Metadata::class),
            $user,
        );

        foreach (['', null] as $invalidId) {
            try {
                $action->process($this->createRequestMock(['id' => $invalidId]));
                $this->fail('Expected BadRequest for empty or missing note ID.');
            } catch (BadRequest) {
                // Expected.
            }
        }

        $this->addToAssertionCount(2);
    }

    public function testPostNotePinRejectsUnreadableNoteAndInvalidParentBeforeParentLoad(): void
    {
        $user = $this->createUserMock('user-1');

        $nonStreamParentNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: 'Settings',
            parentId: '1',
        );
        $unreadableAccountNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')
            ->willReturnMap([
                ['note-settings', $nonStreamParentNote],
                ['note-acc', $unreadableAccountNote],
                ['missing-note-1', null],
            ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnMap([
                [['scopes', 'Settings', 'stream'], null, false],
                [['scopes', Account::ENTITY_TYPE, 'stream'], null, true],
            ]);

        // 1. Non-admin with non-stream parent -> Forbidden before checkEntityRead or parent load.
        $em1 = $this->createRdbEntityManagerMock([Account::ENTITY_TYPE]);
        $em1->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $em1->expects($this->never())->method('getEntityById');
        $em1->expects($this->never())->method('saveEntity');

        $acl1 = $this->createMock(Acl::class);
        $acl1->expects($this->never())->method('checkEntityRead');
        $acl1->expects($this->never())->method('tryCheck');

        $action1 = new PostNotePin(
            $this->createMock(Config::class),
            $em1,
            $acl1,
            $metadata,
            $user,
        );

        try {
            $action1->process($this->createRequestMock(['id' => 'note-settings']));
            $this->fail('Expected Forbidden for non-stream parent type.');
        } catch (Forbidden $e) {
            $this->assertSame('No read access.', $e->getMessage());
        }

        // 2. Valid stream parent but note read denied -> Forbidden before parent load or save.
        $acl2 = $this->createMock(Acl::class);
        $acl2->expects($this->once())->method('checkEntityRead')->with($unreadableAccountNote)->willReturn(false);
        $acl2->expects($this->never())->method('tryCheck');

        $action2 = new PostNotePin(
            $this->createMock(Config::class),
            $em1,
            $acl2,
            $metadata,
            $user,
        );

        try {
            $action2->process($this->createRequestMock(['id' => 'note-acc']));
            $this->fail('Expected Forbidden when checkEntityRead returns false.');
        } catch (Forbidden $e) {
            $this->assertSame('No read access.', $e->getMessage());
        }

        // 3. Missing note -> NotFound.
        $this->expectException(NotFound::class);
        $action2->process($this->createRequestMock(['id' => 'missing-note-1']));
    }

    public function testPostNotePinRejectsUnknownParentRepositoryAndUserParent(): void
    {
        $user = $this->createUserMock('user-1');
        $admin = $this->createUserMock('admin-1', isEffectiveAdmin: true);

        $unknownParentNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: 'UnknownScope',
            parentId: 'x-1',
        );
        $userParentNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: User::ENTITY_TYPE,
            parentId: 'user-2',
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')
            ->willReturnMap([
                ['note-unknown', $unknownParentNote],
                ['note-user', $userParentNote],
            ]);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $entityManager->method('hasRepository')
            ->willReturnMap([
                ['UnknownScope', false],
                [User::ENTITY_TYPE, true],
            ]);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->expects($this->never())->method('saveEntity');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnMap([
                [['scopes', 'UnknownScope', 'stream'], null, true],
                [['scopes', User::ENTITY_TYPE, 'stream'], null, false],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);

        $userAction = new PostNotePin(
            $this->createMock(Config::class),
            $entityManager,
            $acl,
            $metadata,
            $user,
        );
        $adminAction = new PostNotePin(
            $this->createMock(Config::class),
            $entityManager,
            $acl,
            $metadata,
            $admin,
        );

        foreach ([$userAction, $adminAction] as $action) {
            try {
                $action->process($this->createRequestMock(['id' => 'note-unknown']));
                $this->fail('Expected Forbidden for unknown parent repository.');
            } catch (Forbidden) {
                // Expected.
            }

            try {
                $action->process($this->createRequestMock(['id' => 'note-user']));
                $this->fail('Expected Forbidden for non-stream User parent.');
            } catch (Forbidden) {
                // Expected.
            }
        }

        $this->addToAssertionCount(4);
    }

    public function testPostNotePinRequiresParentEditAndStreamViaTryCheck(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $note = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('note-1')->willReturn($note);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', Account::ENTITY_TYPE, 'stream'])->willReturn(true);

        $entityManager = $this->createRdbEntityManagerMock([Account::ENTITY_TYPE]);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $entityManager->expects($this->never())->method('saveEntity');

        // Edit true, Stream false (e.g. denied or NotImplemented handled by tryCheck) -> Forbidden.
        $aclNoStream = $this->createMock(Acl::class);
        $aclNoStream->method('checkEntityRead')->with($note)->willReturn(true);
        $aclNoStream->expects($this->never())->method('checkEntityEdit');
        $aclNoStream->expects($this->never())->method('checkEntityStream');
        $aclNoStream->expects($this->exactly(2))
            ->method('tryCheck')
            ->willReturnMap([
                [$account, Table::ACTION_EDIT, true],
                [$account, Table::ACTION_STREAM, false],
            ]);

        $actionNoStream = new PostNotePin(
            $this->createMock(Config::class),
            $entityManager,
            $aclNoStream,
            $metadata,
            $user,
        );

        try {
            $actionNoStream->process($this->createRequestMock(['id' => 'note-1']));
            $this->fail('Expected Forbidden when parent stream access is denied.');
        } catch (Forbidden $e) {
            $this->assertSame('No parent stream access.', $e->getMessage());
        }

        // Edit false, Stream true -> Forbidden.
        $aclNoEdit = $this->createMock(Acl::class);
        $aclNoEdit->method('checkEntityRead')->with($note)->willReturn(true);
        $aclNoEdit->expects($this->never())->method('checkEntityEdit');
        $aclNoEdit->expects($this->never())->method('checkEntityStream');
        $aclNoEdit->expects($this->once())
            ->method('tryCheck')
            ->with($account, Table::ACTION_EDIT)
            ->willReturn(false);

        $actionNoEdit = new PostNotePin(
            $this->createMock(Config::class),
            $entityManager,
            $aclNoEdit,
            $metadata,
            $user,
        );

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent edit access.');
        $actionNoEdit->process($this->createRequestMock(['id' => 'note-1']));
    }

    public function testPostNotePinAllowsAuthorizedUserAndEnforcesPinnedMaxCount(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $unpinnedNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            isPinned: false,
        );
        $unpinnedNote->expects($this->once())->method('setIsPinned')->with(true);

        $overflowNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            isPinned: false,
        );
        $overflowNote->expects($this->never())->method('setIsPinned');

        $countBuilder = $this->createMock(RDBSelectBuilder::class);
        $countBuilder->expects($this->exactly(2))
            ->method('count')
            ->willReturnOnConsecutiveCalls(2, 5);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')
            ->willReturnMap([
                ['note-unpinned', $unpinnedNote],
                ['note-overflow', $overflowNote],
            ]);
        $noteRepo->expects($this->exactly(2))
            ->method('where')
            ->with([
                'parentId' => 'acc-1',
                'parentType' => Account::ENTITY_TYPE,
                'isPinned' => true,
            ])
            ->willReturn($countBuilder);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', Account::ENTITY_TYPE, 'stream'])->willReturn(true);

        $entityManager = $this->createRdbEntityManagerMock([Account::ENTITY_TYPE]);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $entityManager->expects($this->once())->method('saveEntity')->with($unpinnedNote);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('tryCheck')
            ->willReturnMap([
                [$account, Table::ACTION_EDIT, true],
                [$account, Table::ACTION_STREAM, true],
            ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->with('notePinnedMaxCount')->willReturn(5);

        $action = new PostNotePin($config, $entityManager, $acl, $metadata, $user);

        $response1 = $action->process($this->createRequestMock(['id' => 'note-unpinned']));
        $this->assertSame('true', (string) $response1->getBody());

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Pinned notes max count exceeded.');
        $action->process($this->createRequestMock(['id' => 'note-overflow']));
    }

    // ---------------------------------------------------------------------
    // Tools\Stream\Api\DeleteNotePin
    // ---------------------------------------------------------------------

    public function testDeleteNotePinRejectsPortalUserWhenNoteReadOrParentEditDenied(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $internalNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            isInternal: true,
            isPinned: true,
        );
        $publicNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            isInternal: false,
            isPinned: true,
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')
            ->willReturnMap([
                ['note-internal', $internalNote],
                ['note-public', $publicNote],
            ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', CaseObj::ENTITY_TYPE, 'stream'])->willReturn(true);

        // 1. Portal user cannot read internal note -> Forbidden before parent lookup or save.
        $emNoRead = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $emNoRead->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $emNoRead->expects($this->never())->method('getEntityById');
        $emNoRead->expects($this->never())->method('saveEntity');

        $aclNoRead = $this->createMock(Acl::class);
        $aclNoRead->expects($this->once())->method('checkEntityRead')->with($internalNote)->willReturn(false);
        $aclNoRead->expects($this->never())->method('tryCheck');

        $actionNoRead = new DeleteNotePin($emNoRead, $aclNoRead, $metadata, $portalUser);

        try {
            $actionNoRead->process($this->createRequestMock(['id' => 'note-internal']));
            $this->fail('Expected Forbidden when portal user cannot read internal note.');
        } catch (Forbidden $e) {
            $this->assertSame('No read access.', $e->getMessage());
        }

        // 2. Portal user can read public note but lacks parent edit access -> Forbidden, zero saves.
        $emNoEdit = $this->createRdbEntityManagerMock([CaseObj::ENTITY_TYPE]);
        $emNoEdit->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $emNoEdit->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $emNoEdit->expects($this->never())->method('saveEntity');

        $aclNoEdit = $this->createMock(Acl::class);
        $aclNoEdit->method('checkEntityRead')->with($publicNote)->willReturn(true);
        $aclNoEdit->expects($this->once())
            ->method('tryCheck')
            ->with($case, Table::ACTION_EDIT)
            ->willReturn(false);

        $actionNoEdit = new DeleteNotePin($emNoEdit, $aclNoEdit, $metadata, $portalUser);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent edit access.');

        $actionNoEdit->process($this->createRequestMock(['id' => 'note-public']));
    }

    public function testDeleteNotePinRejectsEmptyOrMissingIdAndUnreadableNoteBeforeParentLoad(): void
    {
        $user = $this->createUserMock('user-1');

        $emNoLookup = $this->createMock(EntityManager::class);
        $emNoLookup->expects($this->never())->method('getRDBRepositoryByClass');

        $actionEmpty = new DeleteNotePin(
            $emNoLookup,
            $this->createMock(Acl::class),
            $this->createMock(Metadata::class),
            $user,
        );

        foreach (['', null] as $invalidId) {
            try {
                $actionEmpty->process($this->createRequestMock(['id' => $invalidId]));
                $this->fail('Expected BadRequest for empty or missing note ID.');
            } catch (BadRequest) {
                // Expected.
            }
        }

        $unreadableNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            isPinned: true,
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')
            ->willReturnMap([
                ['note-acc', $unreadableNote],
                ['missing-note-1', null],
            ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', Account::ENTITY_TYPE, 'stream'])->willReturn(true);

        $em = $this->createRdbEntityManagerMock([Account::ENTITY_TYPE]);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $em->expects($this->never())->method('getEntityById');
        $em->expects($this->never())->method('saveEntity');

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())->method('checkEntityRead')->with($unreadableNote)->willReturn(false);
        $acl->expects($this->never())->method('tryCheck');

        $action = new DeleteNotePin($em, $acl, $metadata, $user);

        try {
            $action->process($this->createRequestMock(['id' => 'note-acc']));
            $this->fail('Expected Forbidden when note read access is denied.');
        } catch (Forbidden $e) {
            $this->assertSame('No read access.', $e->getMessage());
        }

        $this->expectException(NotFound::class);
        $action->process($this->createRequestMock(['id' => 'missing-note-1']));
    }

    public function testDeleteNotePinRequiresParentRepositoryReadStreamAndEdit(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $unknownParentNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: 'UnknownScope',
            parentId: 'x-1',
            isPinned: true,
        );
        $accountNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            isPinned: true,
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')
            ->willReturnMap([
                ['note-unknown', $unknownParentNote],
                ['note-acc', $accountNote],
            ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnMap([
                [['scopes', 'UnknownScope', 'stream'], null, true],
                [['scopes', Account::ENTITY_TYPE, 'stream'], null, true],
            ]);

        $entityManager = $this->createRdbEntityManagerMock([Account::ENTITY_TYPE]);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($account);
        $entityManager->expects($this->never())->method('saveEntity');

        $aclNoStream = $this->createMock(Acl::class);
        $aclNoStream->method('checkEntityRead')->willReturn(true);
        $aclNoStream->expects($this->never())->method('checkEntityEdit');
        $aclNoStream->expects($this->never())->method('checkEntityStream');
        $aclNoStream->method('tryCheck')
            ->willReturnMap([
                [$account, Table::ACTION_EDIT, true],
                [$account, Table::ACTION_STREAM, false],
            ]);

        $actionNoStream = new DeleteNotePin($entityManager, $aclNoStream, $metadata, $user);

        try {
            $actionNoStream->process($this->createRequestMock(['id' => 'note-unknown']));
            $this->fail('Expected Forbidden for unknown parent repository.');
        } catch (Forbidden) {
            // Expected.
        }

        try {
            $actionNoStream->process($this->createRequestMock(['id' => 'note-acc']));
            $this->fail('Expected Forbidden when parent stream access is denied.');
        } catch (Forbidden $e) {
            $this->assertSame('No parent stream access.', $e->getMessage());
        }

        $aclNoEdit = $this->createMock(Acl::class);
        $aclNoEdit->method('checkEntityRead')->willReturn(true);
        $aclNoEdit->expects($this->once())
            ->method('tryCheck')
            ->with($account, Table::ACTION_EDIT)
            ->willReturn(false);

        $actionNoEdit = new DeleteNotePin($entityManager, $aclNoEdit, $metadata, $user);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No parent edit access.');
        $actionNoEdit->process($this->createRequestMock(['id' => 'note-acc']));
    }

    public function testDeleteNotePinAllowsAuthorizedUser(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $note = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            isPinned: true,
        );
        $note->expects($this->once())->method('setIsPinned')->with(false);

        $alreadyUnpinned = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            isPinned: false,
        );
        $alreadyUnpinned->expects($this->never())->method('setIsPinned');

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')
            ->willReturnMap([
                ['note-1', $note],
                ['note-unpinned', $alreadyUnpinned],
            ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', Account::ENTITY_TYPE, 'stream'])->willReturn(true);

        $entityManager = $this->createRdbEntityManagerMock([Account::ENTITY_TYPE]);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $entityManager->expects($this->once())->method('saveEntity')->with($note);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('tryCheck')
            ->willReturnMap([
                [$account, Table::ACTION_EDIT, true],
                [$account, Table::ACTION_STREAM, true],
            ]);

        $action = new DeleteNotePin($entityManager, $acl, $metadata, $user);

        $response1 = $action->process($this->createRequestMock(['id' => 'note-1']));
        $this->assertSame('true', (string) $response1->getBody());

        $response2 = $action->process($this->createRequestMock(['id' => 'note-unpinned']));
        $this->assertSame('true', (string) $response2->getBody());
    }

    // ---------------------------------------------------------------------
    // Tools\Stream\Api\GetStreamAttachments
    // ---------------------------------------------------------------------

    public function testGetStreamAttachmentsRejectsEmptyOrWhitespaceRouteParams(): void
    {
        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('get');

        $action = new GetStreamAttachments(
            $entityProvider,
            $this->createMock(Acl::class),
            $this->createMock(SearchParamsFetcher::class),
            $this->createMock(RecordService::class),
            $this->createMock(EntityManager::class),
        );

        try {
            $action->process($this->createRequestMock(['entityType' => '', 'id' => 'acc-1']));
            $this->fail('Expected BadRequest for empty entityType.');
        } catch (BadRequest) {
            // Expected.
        }

        $this->expectException(BadRequest::class);
        $action->process($this->createRequestMock(['entityType' => Account::ENTITY_TYPE, 'id' => '   ']));
    }

    public function testGetStreamAttachmentsRejectsUserScopeBeforeEntityLoad(): void
    {
        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('get');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $action = new GetStreamAttachments(
            $entityProvider,
            $acl,
            $this->createMock(SearchParamsFetcher::class),
            $this->createMock(RecordService::class),
            $this->createMock(EntityManager::class),
        );

        $this->expectException(Forbidden::class);

        $action->process($this->createRequestMock(['entityType' => User::ENTITY_TYPE, 'id' => 'admin-1']));
    }

    public function testGetStreamAttachmentsRejectsWhenScopeReadOrStreamForbiddenBeforeEntityLoad(): void
    {
        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('get');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(
                fn (string $scope, ?string $action): bool => $action === Table::ACTION_READ
            );

        $action = new GetStreamAttachments(
            $entityProvider,
            $acl,
            $this->createMock(SearchParamsFetcher::class),
            $this->createMock(RecordService::class),
            $this->createMock(EntityManager::class),
        );

        $this->expectException(Forbidden::class);

        $action->process($this->createRequestMock(['entityType' => Account::ENTITY_TYPE, 'id' => 'nonexistent']));
    }

    public function testGetStreamAttachmentsCatchesNotImplementedOnScopeCheck(): void
    {
        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('get');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willThrowException(new NotImplemented('No stream.'));

        $action = new GetStreamAttachments(
            $entityProvider,
            $acl,
            $this->createMock(SearchParamsFetcher::class),
            $this->createMock(RecordService::class),
            $this->createMock(EntityManager::class),
        );

        $this->expectException(Forbidden::class);

        $action->process($this->createRequestMock(['entityType' => Note::ENTITY_TYPE, 'id' => 'note-1']));
    }

    public function testGetStreamAttachmentsReturnsNotFoundForUnknownRepository(): void
    {
        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('get');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('FakeScope')->willReturn(false);

        $action = new GetStreamAttachments(
            $entityProvider,
            $acl,
            $this->createMock(SearchParamsFetcher::class),
            $this->createMock(RecordService::class),
            $entityManager,
        );

        $this->expectException(NotFound::class);

        $action->process($this->createRequestMock(['entityType' => 'FakeScope', 'id' => 'id-1']));
    }

    public function testGetStreamAttachmentsRequiresEntityReadAndStreamAndCatchesNotImplemented(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('get')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Account::ENTITY_TYPE)->willReturn(true);

        $service = $this->createMock(RecordService::class);
        $service->expects($this->never())->method('findAttachments');

        // Entity read false even if provider returned entity -> Forbidden.
        $aclNoRead = $this->createMock(Acl::class);
        $aclNoRead->method('checkScope')->willReturn(true);
        $aclNoRead->method('checkEntityRead')->with($account)->willReturn(false);
        $aclNoRead->method('checkEntityStream')->with($account)->willReturn(true);

        $actionNoRead = new GetStreamAttachments(
            $entityProvider,
            $aclNoRead,
            $this->createMock(SearchParamsFetcher::class),
            $service,
            $entityManager,
        );

        try {
            $actionNoRead->process($this->createRequestMock(['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1']));
            $this->fail('Expected Forbidden when entity read access is denied.');
        } catch (Forbidden) {
            // Expected.
        }

        // Entity stream throws NotImplemented -> Forbidden (not 500).
        $aclNotImpl = $this->createMock(Acl::class);
        $aclNotImpl->method('checkScope')->willReturn(true);
        $aclNotImpl->method('checkEntityRead')->with($account)->willReturn(true);
        $aclNotImpl->method('checkEntityStream')
            ->with($account)
            ->willThrowException(new NotImplemented('No stream.'));

        $actionNotImpl = new GetStreamAttachments(
            $entityProvider,
            $aclNotImpl,
            $this->createMock(SearchParamsFetcher::class),
            $service,
            $entityManager,
        );

        $this->expectException(Forbidden::class);
        $actionNotImpl->process($this->createRequestMock(['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1']));
    }

    public function testGetStreamAttachmentsAllowsAuthorizedUser(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $searchParams = SearchParams::create();
        $collection = new RecordCollection(new EntityCollection([], Attachment::ENTITY_TYPE), 0);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('get')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->with($case)->willReturn(true);
        $acl->method('checkEntityStream')->with($case)->willReturn(true);

        $fetcher = $this->createMock(SearchParamsFetcher::class);
        $fetcher->method('fetch')->willReturn($searchParams);

        $service = $this->createMock(RecordService::class);
        $service->expects($this->once())
            ->method('findAttachments')
            ->with($case, $searchParams)
            ->willReturn($collection);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);

        $action = new GetStreamAttachments($entityProvider, $acl, $fetcher, $service, $entityManager);

        $response = $action->process($this->createRequestMock(['entityType' => CaseObj::ENTITY_TYPE, 'id' => 'case-1']));
        $this->assertStringContainsString('"total":0', (string) $response->getBody());
    }

    // ---------------------------------------------------------------------
    // Tools\Stream\Api\PostFollowers & DeleteFollowers
    // ---------------------------------------------------------------------

    public function testPostFollowersRejectsPortalUserBeforeServiceCall(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('link');
        $service->expects($this->never())->method('linkMultiple');

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('tryCheck');

        $action = new PostFollowers($service, $acl, $portalUser);

        $this->expectException(Forbidden::class);

        $action->process($this->createRequestMock(
            ['entityType' => CaseObj::ENTITY_TYPE, 'id' => 'case-1'],
            (object) ['ids' => ['user-1']],
        ));
    }

    public function testPostFollowersRequiresScopeEditAndStreamViaTryCheck(): void
    {
        $user = $this->createUserMock('user-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('link');
        $service->expects($this->never())->method('linkMultiple');

        // Edit allowed, stream denied (or NotImplemented caught by tryCheck) -> Forbidden.
        $aclNoStream = $this->createMock(Acl::class);
        $aclNoStream->expects($this->never())->method('check');
        $aclNoStream->expects($this->never())->method('checkScope');
        $aclNoStream->expects($this->exactly(2))
            ->method('tryCheck')
            ->willReturnMap([
                [Account::ENTITY_TYPE, Table::ACTION_EDIT, true],
                [Account::ENTITY_TYPE, Table::ACTION_STREAM, false],
            ]);

        $actionNoStream = new PostFollowers($service, $aclNoStream, $user);

        try {
            $actionNoStream->process($this->createRequestMock(
                ['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1'],
                (object) ['ids' => ['user-2']],
            ));
            $this->fail('Expected Forbidden when scope stream is denied.');
        } catch (Forbidden) {
            // Expected.
        }

        // Edit denied, stream allowed -> Forbidden before checking stream.
        $aclNoEdit = $this->createMock(Acl::class);
        $aclNoEdit->expects($this->never())->method('check');
        $aclNoEdit->expects($this->never())->method('checkScope');
        $aclNoEdit->expects($this->once())
            ->method('tryCheck')
            ->with(Note::ENTITY_TYPE, Table::ACTION_EDIT)
            ->willReturn(false);

        $actionNoEdit = new PostFollowers($service, $aclNoEdit, $user);

        $this->expectException(Forbidden::class);
        $actionNoEdit->process($this->createRequestMock(
            ['entityType' => Note::ENTITY_TYPE, 'id' => 'note-1'],
            (object) ['ids' => ['user-2']],
        ));
    }

    public function testPostFollowersRejectsEmptyStringNonStringEmptyAndExcessiveIds(): void
    {
        $user = $this->createUserMock('user-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('link');
        $service->expects($this->never())->method('linkMultiple');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnMap([
                [Account::ENTITY_TYPE, Table::ACTION_EDIT, true],
                [Account::ENTITY_TYPE, Table::ACTION_STREAM, true],
            ]);

        $action = new PostFollowers($service, $acl, $user);

        $invalidPayloads = [
            (object) ['ids' => ['']],
            (object) ['ids' => [123]],
            (object) ['ids' => [null]],
            (object) ['ids' => []],
            (object) ['ids' => 'not-an-array'],
            (object) ['ids' => array_fill(0, FollowerRecordService::MAX_BATCH_SIZE + 1, 'user-1')],
            (object) ['id' => ''],
            (object) [],
        ];

        foreach ($invalidPayloads as $index => $payload) {
            try {
                $action->process($this->createRequestMock(
                    ['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1'],
                    $payload,
                ));
                $this->fail("Expected BadRequest for invalid payload #$index.");
            } catch (BadRequest) {
                // Expected.
            }
        }

        $this->addToAssertionCount(count($invalidPayloads));
    }

    public function testPostFollowersForwardsBatchToLinkMultipleForAuthorizedUser(): void
    {
        $user = $this->createUserMock('user-1');

        $linkedBatch = null;
        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('link');
        $service->expects($this->once())
            ->method('linkMultiple')
            ->willReturnCallback(function (string $entityType, string $id, array $userIds) use (&$linkedBatch): void {
                $linkedBatch = [$entityType, $id, $userIds];
            });

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnMap([
                [Account::ENTITY_TYPE, Table::ACTION_EDIT, true],
                [Account::ENTITY_TYPE, Table::ACTION_STREAM, true],
            ]);

        $action = new PostFollowers($service, $acl, $user);

        $response = $action->process($this->createRequestMock(
            ['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1'],
            (object) ['ids' => ['user-2', 'user-3', 'user-2']],
        ));

        $this->assertSame('true', (string) $response->getBody());
        $this->assertSame(
            [Account::ENTITY_TYPE, 'acc-1', ['user-2', 'user-3', 'user-2']],
            $linkedBatch
        );
    }

    public function testDeleteFollowersRejectsPortalUserBeforeServiceCall(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('unlink');
        $service->expects($this->never())->method('unlinkMultiple');

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('tryCheck');

        $action = new DeleteFollowers($service, $acl, $portalUser);

        $this->expectException(Forbidden::class);

        $action->process($this->createRequestMock(
            ['entityType' => CaseObj::ENTITY_TYPE, 'id' => 'case-1'],
            (object) ['ids' => ['user-1']],
        ));
    }

    public function testDeleteFollowersRequiresScopeEditAndStreamViaTryCheck(): void
    {
        $user = $this->createUserMock('user-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('unlink');
        $service->expects($this->never())->method('unlinkMultiple');

        $aclNoEdit = $this->createMock(Acl::class);
        $aclNoEdit->expects($this->never())->method('check');
        $aclNoEdit->expects($this->never())->method('checkScope');
        $aclNoEdit->expects($this->once())
            ->method('tryCheck')
            ->with(Account::ENTITY_TYPE, Table::ACTION_EDIT)
            ->willReturn(false);

        $actionNoEdit = new DeleteFollowers($service, $aclNoEdit, $user);

        try {
            $actionNoEdit->process($this->createRequestMock(
                ['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1'],
                (object) ['ids' => ['user-2']],
            ));
            $this->fail('Expected Forbidden when scope edit is denied.');
        } catch (Forbidden) {
            // Expected.
        }

        $aclNoStream = $this->createMock(Acl::class);
        $aclNoStream->expects($this->never())->method('check');
        $aclNoStream->expects($this->never())->method('checkScope');
        $aclNoStream->expects($this->exactly(2))
            ->method('tryCheck')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Table::ACTION_EDIT, true],
                [Note::ENTITY_TYPE, Table::ACTION_STREAM, false],
            ]);

        $actionNoStream = new DeleteFollowers($service, $aclNoStream, $user);

        $this->expectException(Forbidden::class);
        $actionNoStream->process($this->createRequestMock(
            ['entityType' => Note::ENTITY_TYPE, 'id' => 'note-1'],
            (object) ['ids' => ['user-2']],
        ));
    }

    public function testDeleteFollowersRejectsEmptyStringNonStringEmptyAndExcessiveIds(): void
    {
        $user = $this->createUserMock('user-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('unlink');
        $service->expects($this->never())->method('unlinkMultiple');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnMap([
                [Account::ENTITY_TYPE, Table::ACTION_EDIT, true],
                [Account::ENTITY_TYPE, Table::ACTION_STREAM, true],
            ]);

        $action = new DeleteFollowers($service, $acl, $user);

        $invalidPayloads = [
            (object) ['ids' => ['']],
            (object) ['ids' => [123]],
            (object) ['ids' => [null]],
            (object) ['ids' => []],
            (object) ['ids' => 'not-an-array'],
            (object) ['ids' => array_fill(0, FollowerRecordService::MAX_BATCH_SIZE + 1, 'user-1')],
            (object) ['id' => ''],
            (object) [],
        ];

        foreach ($invalidPayloads as $index => $payload) {
            try {
                $action->process($this->createRequestMock(
                    ['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1'],
                    $payload,
                ));
                $this->fail("Expected BadRequest for invalid payload #$index.");
            } catch (BadRequest) {
                // Expected.
            }
        }

        $this->addToAssertionCount(count($invalidPayloads));
    }

    public function testDeleteFollowersForwardsBatchToUnlinkMultipleForAuthorizedUser(): void
    {
        $user = $this->createUserMock('user-1');

        $unlinkedBatch = null;
        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('unlink');
        $service->expects($this->once())
            ->method('unlinkMultiple')
            ->willReturnCallback(function (string $entityType, string $id, array $userIds) use (&$unlinkedBatch): void {
                $unlinkedBatch = [$entityType, $id, $userIds];
            });

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnMap([
                [Account::ENTITY_TYPE, Table::ACTION_EDIT, true],
                [Account::ENTITY_TYPE, Table::ACTION_STREAM, true],
            ]);

        $action = new DeleteFollowers($service, $acl, $user);

        $response = $action->process($this->createRequestMock(
            ['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1'],
            (object) ['ids' => ['user-2', 'user-3', 'user-2']],
        ));

        $this->assertSame('true', (string) $response->getBody());
        $this->assertSame(
            [Account::ENTITY_TYPE, 'acc-1', ['user-2', 'user-3', 'user-2']],
            $unlinkedBatch
        );
    }

    public function testPostAndDeleteFollowersRequireBothScopeEditAndStreamBeforeBodyParsing(): void
    {
        $user = $this->createUserMock('user-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('link');
        $service->expects($this->never())->method('unlink');
        $service->expects($this->never())->method('linkMultiple');
        $service->expects($this->never())->method('unlinkMultiple');

        $aclNoStream = $this->createMock(Acl::class);
        $aclNoStream->method('tryCheck')
            ->willReturnCallback(static fn (string $scope, ?string $action): bool => $action === Table::ACTION_EDIT);

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')
            ->willReturnMap([
                ['entityType', Account::ENTITY_TYPE],
                ['id', 'acc-1'],
            ]);
        $request->expects($this->never())->method('getParsedBody');

        $postAction = new PostFollowers($service, $aclNoStream, $user);
        $deleteAction = new DeleteFollowers($service, $aclNoStream, $user);

        try {
            $postAction->process($request);
            $this->fail('Expected Forbidden in PostFollowers when scope STREAM is denied.');
        } catch (Forbidden) {
            // Expected.
        }

        $this->expectException(Forbidden::class);
        $deleteAction->process($request);
    }

    public function testPortalNoteAccessCheckerTargetPortalsRequiresStrictActivePortalId(): void
    {
        // Strict active portal check: null portalId must fail closed; active matching portalId succeeds.
        $portalUserNull = $this->createUserMock('portal-user-1', isPortal: true, portalId: null, portalIdList: ['portal-b']);
        $portalUserActive = $this->createUserMock('portal-user-2', isPortal: true, portalId: 'portal-b', portalIdList: ['portal-b']);

        $matchingNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            targetType: Note::TARGET_PORTALS,
            createdById: 'admin-1',
            linkMultipleIds: [Note::LINK_PORTALS => ['portal-b']],
        );
        $otherPortalNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            targetType: Note::TARGET_PORTALS,
            createdById: 'admin-1',
            linkMultipleIds: [Note::LINK_PORTALS => ['portal-a']],
        );

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $aclManager = $this->createMock(PortalAclManager::class);
        $em = $this->createMock(EntityManager::class);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $em);

        $this->assertFalse($checker->checkEntityRead($portalUserNull, $matchingNote, ScopeData::fromRaw(true)));
        $this->assertTrue($checker->checkEntityRead($portalUserActive, $matchingNote, ScopeData::fromRaw(true)));
        $this->assertFalse($checker->checkEntityRead($portalUserActive, $otherPortalNote, ScopeData::fromRaw(true)));
    }

    public function testNoteAccessCheckerSoftDeletedRelatedEvaluatesAclViaWithDeletedBeforeCheckReadAll(): void
    {
        $regularUser = $this->createUserMock('user-1');
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');

        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $softDeletedLead = $this->createEntityMock(Lead::ENTITY_TYPE, 'lead-del-1');
        $forbiddenSoftDeletedLead = $this->createEntityMock(Lead::ENTITY_TYPE, 'lead-del-secret');

        $noteAllowedSoftDeleted = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: Lead::ENTITY_TYPE,
            relatedId: 'lead-del-1',
            related: null,
        );
        $noteForbiddenSoftDeleted = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: Lead::ENTITY_TYPE,
            relatedId: 'lead-del-secret',
            related: null,
        );
        $noteHardDeleted = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: Lead::ENTITY_TYPE,
            relatedId: 'lead-hard-gone',
            related: null,
        );
        $noteSoftDeletedEmail = $this->createNoteMock(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-del-1',
            related: null,
        );

        $lookupSoftDeleted = static fn (string $id): ?Entity => match ($id) {
            'lead-del-1' => $softDeletedLead,
            'lead-del-secret' => $forbiddenSoftDeletedLead,
            default => null,
        };

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('clone')->willReturnCallback(function (Select $query) use ($lookupSoftDeleted): RDBSelectBuilder {
            $raw = $query->getRaw();
            $this->assertTrue($raw['withDeleted'] ?? false, 'Soft-deleted lookup must set withDeleted=true.');
            $id = $raw['whereClause']['id'] ?? null;

            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('findOne')->willReturn(is_string($id) ? $lookupSoftDeleted($id) : null);

            return $builder;
        });

        $dummyRdb = $this->createMock(RDBRepository::class);
        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getParam')->willReturn(null);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => $type === Lead::ENTITY_TYPE ? $leadRepo : $dummyRdb
        );
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity =>
                ($type === Account::ENTITY_TYPE && $id === 'acc-1') ? $account : null
        );

        // Internal user with Lead: read=own (getLevel !== LEVEL_ALL), owns lead-del-1, does NOT own lead-del-secret.
        $internalAcl = $this->createMock(AclManager::class);
        $internalAcl->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $internalAcl->method('tryCheck')->willReturnCallback(
            static function (User $u, string|Entity $subject, ?string $action = null) use ($account, $softDeletedLead): bool {
                if ($subject === $account) {
                    return in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true);
                }

                if ($subject === Lead::ENTITY_TYPE || $subject === Email::ENTITY_TYPE) {
                    return $action === Table::ACTION_READ;
                }

                return $subject === $softDeletedLead && $action === Table::ACTION_READ;
            }
        );

        $internalChecker = $this->createInternalChecker($this->createMock(DefaultAccessChecker::class), $internalAcl, $em);

        $this->assertTrue($internalChecker->checkEntityRead($regularUser, $noteAllowedSoftDeleted, ScopeData::fromRaw(true)));
        $this->assertFalse($internalChecker->checkEntityRead($regularUser, $noteForbiddenSoftDeleted, ScopeData::fromRaw(true)));
        $this->assertFalse($internalChecker->checkEntityRead($regularUser, $noteHardDeleted, ScopeData::fromRaw(true)));
        $this->assertFalse($internalChecker->checkEntityRead($regularUser, $noteSoftDeletedEmail, ScopeData::fromRaw(true)));

        // Portal user with Lead: read=account (getLevel !== LEVEL_ALL), owns lead-del-1.
        $portalAcl = $this->createMock(PortalAclManager::class);
        $portalAcl->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $portalAcl->method('tryCheck')->willReturnCallback(
            static function (User $u, string|Entity $subject, ?string $action = null) use ($account, $softDeletedLead): bool {
                if ($subject === $account) {
                    return in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true);
                }

                if ($subject === Lead::ENTITY_TYPE || $subject === Email::ENTITY_TYPE) {
                    return $action === Table::ACTION_READ;
                }

                return $subject === $softDeletedLead && $action === Table::ACTION_READ;
            }
        );

        $portalChecker = $this->createPortalChecker($this->createMock(PortalDefaultAccessChecker::class), $portalAcl, $em);

        $this->assertTrue($portalChecker->checkEntityRead($portalUser, $noteAllowedSoftDeleted, ScopeData::fromRaw(true)));
        $this->assertFalse($portalChecker->checkEntityRead($portalUser, $noteForbiddenSoftDeleted, ScopeData::fromRaw(true)));
        $this->assertFalse($portalChecker->checkEntityRead($portalUser, $noteHardDeleted, ScopeData::fromRaw(true)));
        $this->assertFalse($portalChecker->checkEntityRead($portalUser, $noteSoftDeletedEmail, ScopeData::fromRaw(true)));
    }

    public function testCheckRelatedReadAccessHandlesNonRdbAndSkipRebuildRepositoriesWithoutCrashing(): void
    {
        $regularUser = $this->createUserMock('user-1', isPortal: false);
        $portalUser = $this->createUserMock('portal-user-1', isPortal: true, portalId: 'portal-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $noteNonRdb = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: 'Preferences',
            relatedId: 'user-1',
            related: null,
        );

        $noteSkipRebuild = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: 'Settings',
            relatedId: '1',
            related: null,
        );

        $nonRdbRepo = $this->createMock(Repository::class);
        $settingsRdbRepo = $this->createMock(RDBRepository::class);
        $settingsRdbRepo->expects($this->never())->method('clone');
        $accountRdbRepo = $this->createMock(RDBRepository::class);

        $settingsEntityDefs = $this->createMock(EntityDefs::class);
        $settingsEntityDefs->method('getParam')
            ->willReturnCallback(static fn (string $param): mixed => $param === 'skipRebuild' ? true : null);
        $accountEntityDefs = $this->createMock(EntityDefs::class);
        $accountEntityDefs->method('getParam')->willReturn(null);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')
            ->willReturnCallback(static fn (string $type): EntityDefs =>
                $type === Account::ENTITY_TYPE ? $accountEntityDefs : $settingsEntityDefs
            );

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnMap([
            [Account::ENTITY_TYPE, $accountRdbRepo],
            ['Preferences', $nonRdbRepo],
            ['Settings', $settingsRdbRepo],
        ]);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity =>
                ($type === Account::ENTITY_TYPE && $id === 'acc-1') ? $account : null
        );
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->willThrowException(
            new \RuntimeException("Repository is not RDB or skipRebuild.")
        );

        $internalAcl = $this->createMock(AclManager::class);
        $internalAcl->method('tryCheck')
            ->willReturnCallback(static fn (User $u, string|Entity $s): bool => $s === $account);

        $portalAcl = $this->createMock(PortalAclManager::class);
        $portalAcl->method('tryCheck')
            ->willReturnCallback(static fn (User $u, string|Entity $s): bool => $s === $account);

        $internalChecker = $this->createInternalChecker($this->createMock(DefaultAccessChecker::class), $internalAcl, $em);
        $portalChecker = $this->createPortalChecker($this->createMock(PortalDefaultAccessChecker::class), $portalAcl, $em);

        $this->assertFalse($internalChecker->checkEntityRead($regularUser, $noteNonRdb, ScopeData::fromRaw(true)));
        $this->assertFalse($internalChecker->checkEntityRead($regularUser, $noteSkipRebuild, ScopeData::fromRaw(true)));
        $this->assertFalse($portalChecker->checkEntityRead($portalUser, $noteNonRdb, ScopeData::fromRaw(true)));
        $this->assertFalse($portalChecker->checkEntityRead($portalUser, $noteSkipRebuild, ScopeData::fromRaw(true)));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * @param string[] $validTypes
     * @return EntityManager&MockObject
     */
    private function createRdbEntityManagerMock(array $validTypes): EntityManager
    {
        $emptySelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $emptySelectBuilder->method('findOne')->willReturn(null);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('clone')->willReturn($emptySelectBuilder);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getParam')->willReturn(null);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $type): bool => in_array($type, $validTypes, true)
        );
        $defs->method('getEntity')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => in_array($type, $validTypes, true)
        );
        $em->method('getRepository')->willReturnCallback(
            static fn (string $type): ?RDBRepository => in_array($type, $validTypes, true) ? $rdbRepo : null
        );
        $em->method('getDefs')->willReturn($defs);

        return $em;
    }

    private function createPortalChecker(
        PortalDefaultAccessChecker $defaultChecker,
        PortalAclManager $aclManager,
        EntityManager $entityManager,
        ?Config $config = null,
    ): PortalAccessChecker {
        $config = $config ?? $this->createConfigMock();

        return new PortalAccessChecker($defaultChecker, $aclManager, $entityManager, $config);
    }

    private function createInternalChecker(
        DefaultAccessChecker $defaultChecker,
        AclManager $aclManager,
        EntityManager $entityManager,
        ?Config $config = null,
    ): AccessChecker {
        $config = $config ?? $this->createConfigMock();

        return new AccessChecker($defaultChecker, $aclManager, $entityManager, $config);
    }

    private function createConfigMock(): Config
    {
        $config = $this->createMock(Config::class);
        $config->method('get')
            ->willReturnCallback(fn (string $key, mixed $default = null): mixed => $default);

        return $config;
    }

    /**
     * @param string[] $teamIdList
     * @param string[] $portalIdList
     * @return User&MockObject
     */
    private function createUserMock(
        string $id,
        bool $isPortal = false,
        bool $isEffectiveAdmin = false,
        ?string $portalId = null,
        array $teamIdList = [],
        array $portalIdList = [],
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);
        $user->method('getPortalId')->willReturn($portalId);
        $user->method('getTeamIdList')->willReturn($teamIdList);
        $user->method('getLinkMultipleIdList')->willReturnCallback(
            static fn (string $link): array => $link === User::LINK_PORTALS ? $portalIdList : []
        );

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

        return $entity;
    }

    /**
     * @param array<string, string[]> $linkMultipleIds
     * @return Note&MockObject
     */
    private function createNoteMock(
        string $type = Note::TYPE_POST,
        ?string $parentType = null,
        ?string $parentId = null,
        ?Entity $parent = null,
        ?string $relatedType = null,
        ?string $relatedId = null,
        ?Entity $related = null,
        bool $isInternal = false,
        bool $isPinned = false,
        ?string $createdById = null,
        ?string $createdAt = null,
        ?string $targetType = null,
        array $linkMultipleIds = [],
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn($type);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getParent')->willReturn($parent);
        $note->method('getRelatedType')->willReturn($relatedType);
        $note->method('getRelatedId')->willReturn($relatedId);
        $note->method('getRelated')->willReturn($related);
        $note->method('isInternal')->willReturn($isInternal);
        $note->method('isPinned')->willReturn($isPinned);
        $note->method('getCreatedById')->willReturn($createdById);
        $note->method('getTargetType')->willReturn($targetType);
        $note->method('get')
            ->willReturnCallback(fn (string $attr): mixed => $attr === Field::CREATED_AT ? $createdAt : null);
        $note->method('getLinkMultipleIdList')
            ->willReturnCallback(fn (string $link): array => $linkMultipleIds[$link] ?? []);

        return $note;
    }

    /**
     * @param array<string, ?string> $routeParams
     * @return Request&MockObject
     */
    private function createRequestMock(array $routeParams = [], ?stdClass $body = null): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')
            ->willReturnCallback(fn (string $name): ?string => $routeParams[$name] ?? null);
        $request->method('getParsedBody')->willReturn($body ?? (object) []);

        return $request;
    }
}
