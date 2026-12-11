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
use Espo\Classes\AclPortal\Note\AccessChecker as PortalAccessChecker;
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
        $aclManager->method('checkEntityRead')->with($portalUser, $victimCase)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($portalUser, $victimCase)->willReturn(false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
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
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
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
        $aclManager->method('checkEntityRead')->with($portalUser, $case)->willReturn(false);
        $aclManager->method('checkEntityStream')->with($portalUser, $case)->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse(
            $checker->checkEntityCreate($portalUser, $note, ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]))
        );
    }

    public function testPortalCreateDeniesInternalNote(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $note = $this->createNoteMock(
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            isInternal: true,
        );

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('checkEntityStream')->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getEntityById')->willReturn($case);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse(
            $checker->checkEntityCreate($portalUser, $note, ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]))
        );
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

    public function testPortalCreateDeniesWhenParentCheckThrowsNotImplemented(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $parent = $this->createEntityMock('CustomEntity', 'id-1');
        $note = $this->createNoteMock(parentType: 'CustomEntity', parentId: 'id-1');

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkEntityRead')->with($portalUser, $parent)->willReturn(true);
        $aclManager->method('checkEntityStream')
            ->with($portalUser, $parent)
            ->willThrowException(new NotImplemented('No stream checker.'));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('CustomEntity')->willReturn(true);
        $entityManager->method('getEntityById')->with('CustomEntity', 'id-1')->willReturn($parent);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);

        $this->assertFalse(
            $checker->checkEntityCreate($portalUser, $note, ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]))
        );
    }

    public function testPortalCreateDeniesForbiddenMissingOrPartialRelated(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $secretLead = $this->createEntityMock(Lead::ENTITY_TYPE, 'lead-secret');

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkEntityRead')->with($portalUser, $case)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($portalUser, $case)->willReturn(true);
        $aclManager->method('tryCheck')
            ->with($portalUser, $secretLead, Table::ACTION_READ)
            ->willReturn(false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => $type !== 'UnknownScope');
        $entityManager->method('getEntityById')
            ->willReturnCallback(function (string $type, string $id) use ($case, $secretLead): ?Entity {
                if ($type === CaseObj::ENTITY_TYPE && $id === 'case-1') {
                    return $case;
                }

                if ($type === Lead::ENTITY_TYPE && $id === 'lead-secret') {
                    return $secretLead;
                }

                return null;
            });

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);
        $scopeData = ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]);

        // Forbidden related record.
        $this->assertFalse($checker->checkEntityCreate(
            $portalUser,
            $this->createNoteMock(
                parentType: CaseObj::ENTITY_TYPE,
                parentId: 'case-1',
                relatedType: Lead::ENTITY_TYPE,
                relatedId: 'lead-secret',
            ),
            $scopeData,
        ));

        // Missing related record.
        $this->assertFalse($checker->checkEntityCreate(
            $portalUser,
            $this->createNoteMock(
                parentType: CaseObj::ENTITY_TYPE,
                parentId: 'case-1',
                relatedType: Lead::ENTITY_TYPE,
                relatedId: 'lead-missing',
            ),
            $scopeData,
        ));

        // Partial related (id without type).
        $this->assertFalse($checker->checkEntityCreate(
            $portalUser,
            $this->createNoteMock(
                parentType: CaseObj::ENTITY_TYPE,
                parentId: 'case-1',
                relatedType: null,
                relatedId: 'lead-secret',
            ),
            $scopeData,
        ));

        // Unknown related repository.
        $this->assertFalse($checker->checkEntityCreate(
            $portalUser,
            $this->createNoteMock(
                parentType: CaseObj::ENTITY_TYPE,
                parentId: 'case-1',
                relatedType: 'UnknownScope',
                relatedId: 'x-1',
            ),
            $scopeData,
        ));
    }

    public function testPortalCreateAllowsValidParentedAndParentlessNotes(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $email = $this->createEntityMock(Email::ENTITY_TYPE, 'email-1');

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkEntityRead')->with($portalUser, $case)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($portalUser, $case)->willReturn(true);
        $aclManager->method('tryCheck')->with($portalUser, $email, Table::ACTION_READ)->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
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

        $note = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'deleted-email-1',
            related: null,
        );

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkEntityRead')->with($portalUser, $case)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($portalUser, $case)->willReturn(true);
        $aclManager->method('checkReadAll')->with($portalUser, Email::ENTITY_TYPE)->willReturn(false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array($type, [Email::ENTITY_TYPE, CaseObj::ENTITY_TYPE], true));

        $checker = $this->createPortalChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertFalse($checker->checkEntityRead($portalUser, $note, ScopeData::fromRaw(true)));
    }

    public function testPortalReadAllowsSoftDeletedRelatedWhenReadAllAndParentAllowed(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $note = $this->createNoteMock(
            type: Note::TYPE_CREATE_RELATED,
            parentType: CaseObj::ENTITY_TYPE,
            parentId: 'case-1',
            parent: $case,
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'deleted-email-1',
            related: null,
        );

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkEntityRead')->with($portalUser, $case)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($portalUser, $case)->willReturn(true);
        $aclManager->method('checkReadAll')->with($portalUser, Email::ENTITY_TYPE)->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array($type, [Email::ENTITY_TYPE, CaseObj::ENTITY_TYPE], true));

        $checker = $this->createPortalChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $aclManager,
            $entityManager,
        );

        $this->assertTrue($checker->checkEntityRead($portalUser, $note, ScopeData::fromRaw(true)));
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
        $aclNoRead->method('checkEntityRead')->with($portalUser, $case)->willReturn(false);
        $aclNoRead->method('checkEntityStream')->with($portalUser, $case)->willReturn(true);

        $checkerNoRead = $this->createPortalChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $aclNoRead,
            $this->createMock(EntityManager::class),
        );

        $this->assertFalse($checkerNoRead->checkEntityRead($portalUser, $note, ScopeData::fromRaw(true)));

        // Stream throws NotImplemented -> denied.
        $aclNotImpl = $this->createMock(PortalAclManager::class);
        $aclNotImpl->method('checkEntityRead')->with($portalUser, $case)->willReturn(true);
        $aclNotImpl->method('checkEntityStream')
            ->with($portalUser, $case)
            ->willThrowException(new NotImplemented('No stream.'));

        $checkerNotImpl = $this->createPortalChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $aclNotImpl,
            $this->createMock(EntityManager::class),
        );

        $this->assertFalse($checkerNotImpl->checkEntityRead($portalUser, $note, ScopeData::fromRaw(true)));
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
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('checkEntityStream')->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);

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
        $aclManager->method('checkEntityRead')->with($portalUser, $reassignedCase)->willReturn(false);
        $aclManager->method('checkEntityStream')->with($portalUser, $reassignedCase)->willReturn(false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);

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

        $aclManager = $this->createMock(PortalAclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturn(true);
        $aclManager->method('checkEntityRead')->with($portalUser, $case)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($portalUser, $case)->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);

        $checker = $this->createPortalChecker($defaultChecker, $aclManager, $entityManager);
        $scopeData = ScopeData::fromRaw((object) ['edit' => Table::LEVEL_OWN, 'delete' => Table::LEVEL_OWN]);

        // Non-Post note denied even if ownership checker were permissive.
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

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Account::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);

        // Stream allowed, Read denied -> false.
        $aclNoRead = $this->createMock(AclManager::class);
        $aclNoRead->method('checkEntityRead')->with($user, $account)->willReturn(false);
        $aclNoRead->method('checkEntityStream')->with($user, $account)->willReturn(true);

        $checkerNoRead = $this->createInternalChecker($defaultChecker, $aclNoRead, $entityManager);
        $this->assertFalse($checkerNoRead->checkEntityCreate($user, $note, $scopeData));

        // Stream throws NotImplemented -> false.
        $aclNotImpl = $this->createMock(AclManager::class);
        $aclNotImpl->method('checkEntityRead')->with($user, $account)->willReturn(true);
        $aclNotImpl->method('checkEntityStream')
            ->with($user, $account)
            ->willThrowException(new NotImplemented('No stream.'));

        $checkerNotImpl = $this->createInternalChecker($defaultChecker, $aclNotImpl, $entityManager);
        $this->assertFalse($checkerNotImpl->checkEntityCreate($user, $note, $scopeData));
    }

    public function testInternalCreateDeniesForbiddenMissingOrPartialRelated(): void
    {
        $user = $this->createUserMock('user-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $secretLead = $this->createEntityMock(Lead::ENTITY_TYPE, 'lead-secret');
        $scopeData = ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES]);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityCreate')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->with($user, $account)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($user, $account)->willReturn(true);
        $aclManager->method('tryCheck')->with($user, $secretLead, Table::ACTION_READ)->willReturn(false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getEntityById')
            ->willReturnCallback(function (string $type, string $id) use ($account, $secretLead): ?Entity {
                if ($type === Account::ENTITY_TYPE && $id === 'acc-1') {
                    return $account;
                }

                if ($type === Lead::ENTITY_TYPE && $id === 'lead-secret') {
                    return $secretLead;
                }

                return null;
            });

        $checker = $this->createInternalChecker($defaultChecker, $aclManager, $entityManager);

        // Forbidden related.
        $this->assertFalse($checker->checkEntityCreate(
            $user,
            $this->createNoteMock(
                parentType: Account::ENTITY_TYPE,
                parentId: 'acc-1',
                relatedType: Lead::ENTITY_TYPE,
                relatedId: 'lead-secret',
            ),
            $scopeData,
        ));

        // Missing related.
        $this->assertFalse($checker->checkEntityCreate(
            $user,
            $this->createNoteMock(
                parentType: Account::ENTITY_TYPE,
                parentId: 'acc-1',
                relatedType: Lead::ENTITY_TYPE,
                relatedId: 'lead-missing',
            ),
            $scopeData,
        ));

        // Partial related.
        $this->assertFalse($checker->checkEntityCreate(
            $user,
            $this->createNoteMock(
                relatedType: null,
                relatedId: 'lead-secret',
            ),
            $scopeData,
        ));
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
        $aclManager->method('checkEntityRead')->with($user, $account)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($user, $account)->willReturn(true);
        $aclManager->method('tryCheck')->with($user, $lead, Table::ACTION_READ)->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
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
        $aclManager->method('checkEntityRead')->with($user, $account)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($user, $account)->willReturn(true);
        $aclManager->method('checkReadAll')->with($user, Lead::ENTITY_TYPE)->willReturn(false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array($type, [Lead::ENTITY_TYPE, Account::ENTITY_TYPE], true));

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

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array($type, [Lead::ENTITY_TYPE, Account::ENTITY_TYPE], true));

        // Read all -> allowed.
        $aclAllow = $this->createMock(AclManager::class);
        $aclAllow->method('checkEntityRead')->with($user, $account)->willReturn(true);
        $aclAllow->method('checkEntityStream')->with($user, $account)->willReturn(true);
        $aclAllow->method('checkReadAll')->with($user, Lead::ENTITY_TYPE)->willReturn(true);

        $checkerAllow = $this->createInternalChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclAllow,
            $entityManager,
        );
        $this->assertTrue($checkerAllow->checkEntityRead($user, $note, ScopeData::fromRaw(true)));

        // checkReadAll throws NotImplemented -> fail closed.
        $aclNotImpl = $this->createMock(AclManager::class);
        $aclNotImpl->method('checkEntityRead')->willReturn(true);
        $aclNotImpl->method('checkEntityStream')->willReturn(true);
        $aclNotImpl->method('checkReadAll')->willThrowException(new NotImplemented('Unsupported.'));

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

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturn(true);
        $aclManager->method('checkEntityRead')->with($user, $account)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($user, $account)->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Account::ENTITY_TYPE)->willReturn(true);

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

    public function testCreateRejectsExplicitNonPostTypesForNonAdminAndPortalButAllowsNullTypeAndAdmin(): void
    {
        $user = $this->createUserMock('user-1');
        $admin = $this->createUserMock('admin-1', isEffectiveAdmin: true);
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getEntityById')->willReturnMap([
            [Account::ENTITY_TYPE, 'acc-1', $account],
            [CaseObj::ENTITY_TYPE, 'case-1', $case],
        ]);

        $internalAcl = $this->createMock(AclManager::class);
        $internalAcl->method('checkEntityRead')->willReturn(true);
        $internalAcl->method('checkEntityStream')->willReturn(true);

        $portalAcl = $this->createMock(PortalAclManager::class);
        $portalAcl->method('checkEntityRead')->willReturn(true);
        $portalAcl->method('checkEntityStream')->willReturn(true);

        $internalChecker = $this->createInternalChecker($this->createMock(DefaultAccessChecker::class), $internalAcl, $em);
        $portalChecker = $this->createPortalChecker($this->createMock(PortalDefaultAccessChecker::class), $portalAcl, $em);

        // Forged system note type rejected for non-admin & portal.
        $forgedStatus = $this->createNoteMock(type: Note::TYPE_STATUS, parentType: Account::ENTITY_TYPE, parentId: 'acc-1');
        $forgedPortalStatus = $this->createNoteMock(type: Note::TYPE_EMAIL_RECEIVED, parentType: CaseObj::ENTITY_TYPE, parentId: 'case-1');

        $this->assertFalse($internalChecker->checkEntityCreate($user, $forgedStatus, ScopeData::fromRaw(true)));
        $this->assertFalse($portalChecker->checkEntityCreate($portalUser, $forgedPortalStatus, ScopeData::fromRaw(true)));

        // Admin allowed to create system note types.
        $this->assertTrue($internalChecker->checkEntityCreate($admin, $forgedStatus, ScopeData::fromRaw(true)));

        // Unpopulated type (null before default 'Post' is applied) allowed when parent is accessible.
        $nullTypeInternal = $this->createMock(Note::class);
        $nullTypeInternal->method('isInternal')->willReturn(false);
        $nullTypeInternal->method('getType')->willReturn(null);
        $nullTypeInternal->method('getParentType')->willReturn(Account::ENTITY_TYPE);
        $nullTypeInternal->method('getParentId')->willReturn('acc-1');
        $nullTypeInternal->method('getRelatedType')->willReturn(null);
        $nullTypeInternal->method('getRelatedId')->willReturn(null);

        $nullTypePortal = $this->createMock(Note::class);
        $nullTypePortal->method('isInternal')->willReturn(false);
        $nullTypePortal->method('getType')->willReturn(null);
        $nullTypePortal->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $nullTypePortal->method('getParentId')->willReturn('case-1');
        $nullTypePortal->method('getRelatedType')->willReturn(null);
        $nullTypePortal->method('getRelatedId')->willReturn(null);

        $this->assertTrue($internalChecker->checkEntityCreate($user, $nullTypeInternal, ScopeData::fromRaw(true)));
        $this->assertTrue($portalChecker->checkEntityCreate($portalUser, $nullTypePortal, ScopeData::fromRaw(true)));
    }

    // ---------------------------------------------------------------------
    // Tools\Stream\Api\PostNotePin
    // ---------------------------------------------------------------------

    public function testPostNotePinRejectsPortalUserBeforeNoteLookup(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('checkEntityStream')->willReturn(true);

        $action = new PostNotePin(
            $this->createMock(Config::class),
            $entityManager,
            $acl,
            $portalUser,
        );

        $this->expectException(Forbidden::class);

        $action->process($this->createRequestMock(['id' => 'note-1']));
    }

    public function testPostNotePinRejectsWhitespaceId(): void
    {
        $user = $this->createUserMock('user-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $action = new PostNotePin(
            $this->createMock(Config::class),
            $entityManager,
            $this->createMock(Acl::class),
            $user,
        );

        $this->expectException(BadRequest::class);

        $action->process($this->createRequestMock(['id' => '   ']));
    }

    public function testPostNotePinRejectsWhenNoteScopeReadForbiddenBeforeLookup(): void
    {
        $user = $this->createUserMock('user-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(Note::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);

        $action = new PostNotePin(
            $this->createMock(Config::class),
            $entityManager,
            $acl,
            $user,
        );

        $this->expectException(Forbidden::class);

        $action->process($this->createRequestMock(['id' => 'missing-note-1']));
    }

    public function testPostNotePinRejectsUnknownParentRepositoryAndUserParent(): void
    {
        $user = $this->createUserMock('user-1');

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
        $entityManager->method('hasRepository')->with('UnknownScope')->willReturn(false);
        $entityManager->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('checkEntityStream')->willReturn(true);

        $action = new PostNotePin(
            $this->createMock(Config::class),
            $entityManager,
            $acl,
            $user,
        );

        try {
            $action->process($this->createRequestMock(['id' => 'note-unknown']));
            $this->fail('Expected Forbidden for unknown parent repository.');
        } catch (Forbidden) {
            // Expected.
        }

        $this->expectException(Forbidden::class);
        $action->process($this->createRequestMock(['id' => 'note-user']));
    }

    public function testPostNotePinRequiresParentStreamAndReadAndCatchesNotImplemented(): void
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

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $entityManager->method('hasRepository')->with(Account::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $entityManager->expects($this->never())->method('saveEntity');

        // Edit true, Stream false -> Forbidden.
        $aclNoStream = $this->createMock(Acl::class);
        $aclNoStream->method('checkScope')->willReturn(true);
        $aclNoStream->method('checkEntityRead')->willReturn(true);
        $aclNoStream->method('checkEntityEdit')->with($account)->willReturn(true);
        $aclNoStream->method('checkEntityStream')->with($account)->willReturn(false);

        $actionNoStream = new PostNotePin(
            $this->createMock(Config::class),
            $entityManager,
            $aclNoStream,
            $user,
        );

        try {
            $actionNoStream->process($this->createRequestMock(['id' => 'note-1']));
            $this->fail('Expected Forbidden when parent stream access is denied.');
        } catch (Forbidden) {
            // Expected.
        }

        // Stream throws NotImplemented -> Forbidden (not 500).
        $aclNotImpl = $this->createMock(Acl::class);
        $aclNotImpl->method('checkScope')->willReturn(true);
        $aclNotImpl->method('checkEntityRead')->willReturn(true);
        $aclNotImpl->method('checkEntityEdit')->with($account)->willReturn(true);
        $aclNotImpl->method('checkEntityStream')
            ->with($account)
            ->willThrowException(new NotImplemented('No stream.'));

        $actionNotImpl = new PostNotePin(
            $this->createMock(Config::class),
            $entityManager,
            $aclNotImpl,
            $user,
        );

        $this->expectException(Forbidden::class);
        $actionNotImpl->process($this->createRequestMock(['id' => 'note-1']));
    }

    public function testPostNotePinAllowsAuthorizedUserAndIsIdempotentWhenAlreadyPinned(): void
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

        $pinnedNote = $this->createNoteMock(
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            isPinned: true,
        );
        $pinnedNote->expects($this->never())->method('setIsPinned');

        $countBuilder = $this->createMock(RDBSelectBuilder::class);
        $countBuilder->method('count')->willReturn(2);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')
            ->willReturnMap([
                ['note-unpinned', $unpinnedNote],
                ['note-pinned', $pinnedNote],
            ]);
        $noteRepo->expects($this->once())->method('where')->willReturn($countBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $entityManager->method('hasRepository')->with(Account::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $entityManager->expects($this->once())->method('saveEntity')->with($unpinnedNote);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityStream')->with($account)->willReturn(true);
        $acl->method('checkEntityEdit')->with($account)->willReturn(true);

        $config = $this->createMock(Config::class);
        $config->method('get')->with('notePinnedMaxCount')->willReturn(5);

        $action = new PostNotePin($config, $entityManager, $acl, $user);

        $response1 = $action->process($this->createRequestMock(['id' => 'note-unpinned']));
        $this->assertSame('true', (string) $response1->getBody());

        $response2 = $action->process($this->createRequestMock(['id' => 'note-pinned']));
        $this->assertSame('true', (string) $response2->getBody());
    }

    // ---------------------------------------------------------------------
    // Tools\Stream\Api\DeleteNotePin
    // ---------------------------------------------------------------------

    public function testDeleteNotePinRejectsPortalUserBeforeNoteLookup(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('checkEntityStream')->willReturn(true);

        $action = new DeleteNotePin($entityManager, $acl, $portalUser);

        $this->expectException(Forbidden::class);

        $action->process($this->createRequestMock(['id' => 'note-1']));
    }

    public function testDeleteNotePinRejectsWhitespaceIdAndScopeForbiddenBeforeLookup(): void
    {
        $user = $this->createUserMock('user-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(Note::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);

        $action = new DeleteNotePin($entityManager, $acl, $user);

        try {
            $action->process($this->createRequestMock(['id' => '   ']));
            $this->fail('Expected BadRequest for whitespace ID.');
        } catch (BadRequest) {
            // Expected.
        }

        $this->expectException(Forbidden::class);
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

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $entityManager->method('hasRepository')
            ->willReturnMap([
                ['UnknownScope', false],
                [Account::ENTITY_TYPE, true],
            ]);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($account);
        $entityManager->expects($this->never())->method('saveEntity');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->with($account)->willReturn(true);
        $acl->method('checkEntityStream')->with($account)->willReturn(false);

        $action = new DeleteNotePin($entityManager, $acl, $user);

        try {
            $action->process($this->createRequestMock(['id' => 'note-unknown']));
            $this->fail('Expected Forbidden for unknown parent repository.');
        } catch (Forbidden) {
            // Expected.
        }

        $this->expectException(Forbidden::class);
        $action->process($this->createRequestMock(['id' => 'note-acc']));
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

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('note-1')->willReturn($note);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $entityManager->method('hasRepository')->with(Account::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $entityManager->expects($this->once())->method('saveEntity')->with($note);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityStream')->with($account)->willReturn(true);
        $acl->method('checkEntityEdit')->with($account)->willReturn(true);

        $action = new DeleteNotePin($entityManager, $acl, $user);

        $response = $action->process($this->createRequestMock(['id' => 'note-1']));
        $this->assertSame('true', (string) $response->getBody());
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
        $acl->method('check')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);

        $action = new PostFollowers($service, $acl, $portalUser);

        $this->expectException(Forbidden::class);

        $action->process($this->createRequestMock(
            ['entityType' => CaseObj::ENTITY_TYPE, 'id' => 'case-1'],
            (object) ['ids' => ['user-1']],
        ));
    }

    public function testPostFollowersRequiresScopeEditAndStreamAndCatchesNotImplemented(): void
    {
        $user = $this->createUserMock('user-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('link');
        $service->expects($this->never())->method('linkMultiple');

        // Scope enabled, read & edit allowed, stream denied -> Forbidden.
        $aclNoStream = $this->createMock(Acl::class);
        $aclNoStream->method('check')->willReturn(true);
        $aclNoStream->method('checkScope')
            ->willReturnCallback(
                fn (string $scope, ?string $action): bool =>
                    in_array($action, [Table::ACTION_READ, Table::ACTION_EDIT], true)
            );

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

        // checkScope throws NotImplemented -> Forbidden (not 500).
        $aclNotImpl = $this->createMock(Acl::class);
        $aclNotImpl->method('check')->willThrowException(new NotImplemented('No stream.'));
        $aclNotImpl->method('checkScope')->willThrowException(new NotImplemented('No stream.'));

        $actionNotImpl = new PostFollowers($service, $aclNotImpl, $user);

        $this->expectException(Forbidden::class);
        $actionNotImpl->process($this->createRequestMock(
            ['entityType' => Note::ENTITY_TYPE, 'id' => 'note-1'],
            (object) ['ids' => ['user-2']],
        ));
    }

    public function testPostFollowersRejectsEmptyStringWhitespaceNonListAndExcessiveIds(): void
    {
        $user = $this->createUserMock('user-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('link');
        $service->expects($this->never())->method('linkMultiple');

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);

        $action = new PostFollowers($service, $acl, $user);

        $invalidPayloads = [
            (object) ['ids' => ['']],
            (object) ['ids' => ['   ']],
            (object) ['ids' => ['a' => 'user-1']],
            (object) ['ids' => array_fill(0, 101, 'user-1')],
            (object) ['id' => ''],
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

    public function testPostFollowersDeduplicatesIdsAndCallsLinkOncePerUniqueUser(): void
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
        $acl->method('check')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);

        $action = new PostFollowers($service, $acl, $user);

        $response = $action->process($this->createRequestMock(
            ['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1'],
            (object) ['ids' => ['user-2', 'user-3', 'user-2']],
        ));

        $this->assertSame('true', (string) $response->getBody());
        $this->assertSame(
            [Account::ENTITY_TYPE, 'acc-1', ['user-2', 'user-3']],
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
        $acl->method('check')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);

        $action = new DeleteFollowers($service, $acl, $portalUser);

        $this->expectException(Forbidden::class);

        $action->process($this->createRequestMock(
            ['entityType' => CaseObj::ENTITY_TYPE, 'id' => 'case-1'],
            (object) ['ids' => ['user-1']],
        ));
    }

    public function testDeleteFollowersRequiresScopeEditAndStreamAndCatchesNotImplemented(): void
    {
        $user = $this->createUserMock('user-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('unlink');
        $service->expects($this->never())->method('unlinkMultiple');

        $aclNoEdit = $this->createMock(Acl::class);
        $aclNoEdit->method('check')->willReturn(true);
        $aclNoEdit->method('checkScope')
            ->willReturnCallback(
                fn (string $scope, ?string $action): bool =>
                    in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true)
            );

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

        $aclNotImpl = $this->createMock(Acl::class);
        $aclNotImpl->method('check')->willThrowException(new NotImplemented('No stream.'));
        $aclNotImpl->method('checkScope')->willThrowException(new NotImplemented('No stream.'));

        $actionNotImpl = new DeleteFollowers($service, $aclNotImpl, $user);

        $this->expectException(Forbidden::class);
        $actionNotImpl->process($this->createRequestMock(
            ['entityType' => Note::ENTITY_TYPE, 'id' => 'note-1'],
            (object) ['ids' => ['user-2']],
        ));
    }

    public function testDeleteFollowersRejectsEmptyStringWhitespaceNonListAndExcessiveIds(): void
    {
        $user = $this->createUserMock('user-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('unlink');
        $service->expects($this->never())->method('unlinkMultiple');

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);

        $action = new DeleteFollowers($service, $acl, $user);

        $invalidPayloads = [
            (object) ['ids' => ['']],
            (object) ['ids' => ['   ']],
            (object) ['ids' => ['a' => 'user-1']],
            (object) ['ids' => array_fill(0, 101, 'user-1')],
            (object) ['id' => ''],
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

    public function testDeleteFollowersDeduplicatesIdsAndCallsUnlinkOncePerUniqueUser(): void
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
        $acl->method('check')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);

        $action = new DeleteFollowers($service, $acl, $user);

        $response = $action->process($this->createRequestMock(
            ['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1'],
            (object) ['ids' => ['user-2', 'user-3', 'user-2']],
        ));

        $this->assertSame('true', (string) $response->getBody());
        $this->assertSame(
            [Account::ENTITY_TYPE, 'acc-1', ['user-2', 'user-3']],
            $unlinkedBatch
        );
    }

    public function testPostAndDeleteFollowersRequireScopeReadAlongsideEditAndStream(): void
    {
        $user = $this->createUserMock('user-1');

        $service = $this->createMock(FollowerRecordService::class);
        $service->expects($this->never())->method('link');
        $service->expects($this->never())->method('unlink');
        $service->expects($this->never())->method('linkMultiple');
        $service->expects($this->never())->method('unlinkMultiple');

        $aclNoRead = $this->createMock(Acl::class);
        $aclNoRead->method('checkScope')
            ->willReturnCallback(fn (string $scope, ?string $action): bool => $action !== Table::ACTION_READ);

        $postAction = new PostFollowers($service, $aclNoRead, $user);
        $deleteAction = new DeleteFollowers($service, $aclNoRead, $user);

        try {
            $postAction->process($this->createRequestMock(
                ['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1'],
                (object) ['ids' => ['user-2']],
            ));
            $this->fail('Expected Forbidden in PostFollowers when scope READ is denied.');
        } catch (Forbidden) {
            // Expected.
        }

        $this->expectException(Forbidden::class);
        $deleteAction->process($this->createRequestMock(
            ['entityType' => Account::ENTITY_TYPE, 'id' => 'acc-1'],
            (object) ['ids' => ['user-2']],
        ));
    }

    public function testPortalNoteAccessCheckerTargetPortalsFallsBackToUserPortalsWhenRuntimePortalIdIsNull(): void
    {
        // Background/notification context: $user->getPortalId() is null, but user belongs to ['portal-b'].
        $portalUser = $this->createUserMock('portal-user-1', isPortal: true, portalId: null, portalIdList: ['portal-b']);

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

        $this->assertTrue($checker->checkEntityRead($portalUser, $matchingNote, ScopeData::fromRaw(true)));
        $this->assertFalse($checker->checkEntityRead($portalUser, $otherPortalNote, ScopeData::fromRaw(true)));
    }

    public function testNoteAccessCheckerSoftDeletedRelatedEvaluatesAclViaWithDeletedBeforeCheckReadAll(): void
    {
        $regularUser = $this->createUserMock('user-1');
        $portalUser = $this->createUserMock('portal-1', isPortal: true, portalId: 'p-1');

        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $softDeletedEmail = $this->createEntityMock(Email::ENTITY_TYPE, 'email-del-1');
        $forbiddenSoftDeletedEmail = $this->createEntityMock(Email::ENTITY_TYPE, 'email-del-secret');

        $noteAllowedSoftDeleted = $this->createNoteMock(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-del-1',
            related: null, // getRelated() returns null for soft-deleted rows!
        );
        $noteForbiddenSoftDeleted = $this->createNoteMock(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-del-secret',
            related: null,
        );
        $noteHardDeleted = $this->createNoteMock(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            parent: $account,
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-hard-gone',
            related: null,
        );

        $lookupSoftDeleted = static fn (string $id): ?Entity => match ($id) {
            'email-del-1' => $softDeletedEmail,
            'email-del-secret' => $forbiddenSoftDeletedEmail,
            default => null,
        };

        $makeEmailRepo = function () use ($lookupSoftDeleted): RDBRepository {
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('clone')->willReturnCallback(function (Select $query) use ($lookupSoftDeleted): RDBSelectBuilder {
                $raw = $query->getRaw();
                $this->assertTrue($raw['withDeleted'] ?? false, 'Soft-deleted lookup must set withDeleted=true.');
                $id = $raw['whereClause']['id'] ?? null;

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('findOne')->willReturn(is_string($id) ? $lookupSoftDeleted($id) : null);

                return $builder;
            });

            return $repo;
        };

        $emailEntityDefs = $this->createMock(EntityDefs::class);
        $emailEntityDefs->method('getParam')->willReturn(null);
        $emailDefs = $this->createMock(Defs::class);
        $emailDefs->method('tryGetEntity')->with(Email::ENTITY_TYPE)->willReturn($emailEntityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->with(Email::ENTITY_TYPE)->willReturnCallback($makeEmailRepo);
        $em->method('getDefs')->willReturn($emailDefs);

        // Internal user with Email: read=own (checkReadAll === false), owns email-del-1, does NOT own email-del-secret.
        $internalAcl = $this->createMock(AclManager::class);
        $internalAcl->method('checkEntityRead')->with($regularUser, $account)->willReturn(true);
        $internalAcl->method('checkEntityStream')->with($regularUser, $account)->willReturn(true);
        $internalAcl->method('checkReadAll')->with($regularUser, Email::ENTITY_TYPE)->willReturn(false);
        $internalAcl->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity $e, ?string $action): bool => $e === $softDeletedEmail && $action === Table::ACTION_READ
        );

        $internalChecker = $this->createInternalChecker($this->createMock(DefaultAccessChecker::class), $internalAcl, $em);

        $this->assertTrue($internalChecker->checkEntityRead($regularUser, $noteAllowedSoftDeleted, ScopeData::fromRaw(true)));
        $this->assertFalse($internalChecker->checkEntityRead($regularUser, $noteForbiddenSoftDeleted, ScopeData::fromRaw(true)));
        $this->assertFalse($internalChecker->checkEntityRead($regularUser, $noteHardDeleted, ScopeData::fromRaw(true)));

        // Portal user with Email: read=account (checkReadAll === false), owns email-del-1.
        $portalAcl = $this->createMock(PortalAclManager::class);
        $portalAcl->method('checkEntityRead')->with($portalUser, $account)->willReturn(true);
        $portalAcl->method('checkEntityStream')->with($portalUser, $account)->willReturn(true);
        $portalAcl->method('checkReadAll')->with($portalUser, Email::ENTITY_TYPE)->willReturn(false);
        $portalAcl->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity $e, ?string $action): bool => $e === $softDeletedEmail && $action === Table::ACTION_READ
        );

        $portalChecker = $this->createPortalChecker($this->createMock(PortalDefaultAccessChecker::class), $portalAcl, $em);

        $this->assertTrue($portalChecker->checkEntityRead($portalUser, $noteAllowedSoftDeleted, ScopeData::fromRaw(true)));
        $this->assertFalse($portalChecker->checkEntityRead($portalUser, $noteForbiddenSoftDeleted, ScopeData::fromRaw(true)));
        $this->assertFalse($portalChecker->checkEntityRead($portalUser, $noteHardDeleted, ScopeData::fromRaw(true)));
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

        $settingsEntityDefs = $this->createMock(EntityDefs::class);
        $settingsEntityDefs->method('getParam')
            ->willReturnCallback(static fn (string $param): mixed => $param === 'skipRebuild' ? true : null);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->willReturnCallback(static fn (string $type): EntityDefs => $settingsEntityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnMap([
            ['Preferences', $nonRdbRepo],
            ['Settings', $settingsRdbRepo],
        ]);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->willThrowException(
            new \RuntimeException("Repository is not RDB or skipRebuild.")
        );

        $internalAcl = $this->createMock(AclManager::class);
        $internalAcl->method('checkEntityRead')->with($regularUser, $account)->willReturn(true);
        $internalAcl->method('checkEntityStream')->with($regularUser, $account)->willReturn(true);
        $internalAcl->method('checkReadAll')->willReturn(false);

        $portalAcl = $this->createMock(PortalAclManager::class);
        $portalAcl->method('checkEntityRead')->with($portalUser, $account)->willReturn(true);
        $portalAcl->method('checkEntityStream')->with($portalUser, $account)->willReturn(true);
        $portalAcl->method('checkReadAll')->willReturn(false);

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
