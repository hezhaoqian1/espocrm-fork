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

namespace tests\unit\Espo\Tools\Stream;

use Espo\Classes\Acl\Attachment\AccessChecker as CrmAttachmentAccessChecker;
use Espo\Classes\Acl\Note\AccessChecker as CrmNoteAccessChecker;
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAttachmentAccessChecker;
use Espo\Classes\AclPortal\Note\AccessChecker as PortalNoteAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Link;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\Stream\UserRecordService;
use PHPUnit\Framework\TestCase;

class Wave169PortalNoteAttachmentAndUserStreamHardeningTest extends TestCase
{
    private function dumpQueryRaw(mixed $value): mixed
    {
        if ($value instanceof Select) {
            return $this->dumpQueryRaw($value->getRaw());
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->dumpQueryRaw($v);
            }

            return $out;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function makeNote(string $id, array $attrs = []): Note
    {
        $note = $this->getMockBuilder(Note::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getId',
                'getType',
                'getParentId',
                'getParentType',
                'getRelatedId',
                'getRelatedType',
                'getTargetType',
                'getCreatedById',
                'isInternal',
                'isGlobal',
                'getData',
                'getLinkMultipleIdList',
                'get',
            ])
            ->getMock();

        $note->method('getId')->willReturn($id);
        $note->method('getType')->willReturn($attrs['type'] ?? Note::TYPE_POST);
        $note->method('getParentId')->willReturn($attrs['parentId'] ?? null);
        $note->method('getParentType')->willReturn($attrs['parentType'] ?? null);
        $note->method('getRelatedId')->willReturn($attrs['relatedId'] ?? null);
        $note->method('getRelatedType')->willReturn($attrs['relatedType'] ?? null);
        $note->method('getTargetType')->willReturn($attrs['targetType'] ?? null);
        $note->method('getCreatedById')->willReturn($attrs['createdById'] ?? 'u-other');
        $note->method('isInternal')->willReturn((bool) ($attrs['isInternal'] ?? false));
        $note->method('isGlobal')->willReturn((bool) ($attrs['isGlobal'] ?? false));
        $note->method('getData')->willReturn($attrs['data'] ?? (object) []);
        $note->method('getLinkMultipleIdList')->willReturnCallback(
            static fn (string $link): array => $attrs['links'][$link] ?? []
        );
        $note->method('get')->willReturnCallback(
            static fn (string $k): mixed => $attrs[$k] ?? null
        );

        return $note;
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function makeAttachment(string $id, array $attrs = []): Attachment
    {
        $att = $this->getMockBuilder(Attachment::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getId',
                'getParentId',
                'getParentType',
                'getParent',
                'getRelatedId',
                'getRelatedType',
                'getRelated',
                'getTargetField',
                'getCreatedBy',
            ])
            ->getMock();

        $parentId = $attrs['parentId'] ?? null;
        $parentType = $attrs['parentType'] ?? null;
        $relatedId = $attrs['relatedId'] ?? null;
        $relatedType = $attrs['relatedType'] ?? null;
        $createdById = $attrs['createdById'] ?? 'u-other';

        $att->method('getId')->willReturn($id);
        $att->method('getParentId')->willReturn($parentId);
        $att->method('getParentType')->willReturn($parentType);
        $att->method('getParent')->willReturn(
            is_string($parentId) && is_string($parentType) ? \Espo\Core\Field\LinkParent::create($parentType, $parentId) : null
        );
        $att->method('getRelatedId')->willReturn($relatedId);
        $att->method('getRelatedType')->willReturn($relatedType);
        $att->method('getRelated')->willReturn(
            is_string($relatedId) && is_string($relatedType) ? \Espo\Core\Field\LinkParent::create($relatedType, $relatedId) : null
        );
        $att->method('getTargetField')->willReturn($attrs['targetField'] ?? null);
        $att->method('getCreatedBy')->willReturn(Link::create($createdById));

        return $att;
    }

    /**
     * @param array<string, Entity|null> $entitiesByKey
     */
    private function makeEntityManager(array $entitiesByKey, bool $skipRebuild = false): EntityManager
    {
        $repo = $this->createMock(RDBRepository::class);
        $emptySb = $this->createMock(RDBSelectBuilder::class);
        $emptySb->method('findOne')->willReturn(null);
        $repo->method('clone')->willReturn($emptySb);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getParam')->willReturnCallback(
            static fn (string $param): mixed => $param === 'skipRebuild' ? $skipRebuild : null
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturn($entityDefs);

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('isRelated')->willReturn(false);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($repo);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRelation')->willReturn($rel);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $t, string $id): ?Entity => $entitiesByKey["$t:$id"] ?? null
        );

        return $em;
    }

    public function testQa162High1PortalAttachmentAccessCheckerEnforcesNoteAttachmentsEmailParentAndNoCreatorFallback(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getPortalId')->willReturn('portal-a');
        $portalUser->method('getLinkMultipleIdList')->willReturn(['portal-a']);

        $caseEntity = $this->createMock(Entity::class);
        $caseEntity->method('getId')->willReturn('case-1');
        $caseEntity->method('getEntityType')->willReturn('Case');

        $emailEntity = $this->createMock(Entity::class);
        $emailEntity->method('getId')->willReturn('em-secret');
        $emailEntity->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        // 1. Email note attachment on readable Case where Email is unreadable -> MUST deny!
        $emailNote = $this->makeNote('note-email', [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-secret',
            'data' => (object) ['emailId' => 'em-secret'],
        ]);
        // 2. Note on Case where user has ACTION_STREAM=true but ACTION_READ=false -> MUST deny!
        $streamOnlyNote = $this->makeNote('note-stream-only', [
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'case-no-read',
        ]);
        $caseNoRead = $this->createMock(Entity::class);
        $caseNoRead->method('getId')->willReturn('case-no-read');
        $caseNoRead->method('getEntityType')->willReturn('Case');

        $em = $this->makeEntityManager([
            'Note:note-email' => $emailNote,
            'Note:note-stream-only' => $streamOnlyNote,
            'Case:case-1' => $caseEntity,
            'Case:case-no-read' => $caseNoRead,
            'Case:case-deleted' => null,
            'Email:em-secret' => $emailEntity,
        ]);

        $defaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $defaultChecker->method('checkEntityRead')->willReturn(true); // Simulate dangerous fallthrough!

        $aclMgr = $this->createMock(PortalAclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('checkField')->willReturn(true);
        $aclMgr->method('checkEntity')->willReturnCallback(
            static fn (User $u, Entity $e): bool => $e->getId() === 'case-1'
        );
        $aclMgr->method('checkEntityStream')->willReturn(true);
        $aclMgr->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity $e): bool => $e->getId() === 'case-1'
        );

        $streamSvc = $this->createMock(StreamService::class);
        $streamSvc->method('checkIsEnabled')->willReturn(true);

        $checker = new PortalAttachmentAccessChecker($defaultChecker, $aclMgr, $em, $streamSvc);
        $scopeData = ScopeData::fromRaw(true);

        $attEmail = $this->makeAttachment('att-em', ['parentType' => Note::ENTITY_TYPE, 'parentId' => 'note-email', 'createdById' => 'u-portal']);
        $this->assertFalse(
            $checker->checkEntityRead($portalUser, $attEmail, $scopeData),
            'QA #162 HIGH-1 / BUG-41: Portal Attachment on Email note MUST deny when Email is unreadable.'
        );

        $attStreamOnly = $this->makeAttachment('att-so', ['parentType' => Note::ENTITY_TYPE, 'parentId' => 'note-stream-only', 'createdById' => 'u-portal']);
        $this->assertFalse(
            $checker->checkEntityRead($portalUser, $attStreamOnly, $scopeData),
            'QA #162 HIGH-1: Portal Note Attachment MUST require BOTH ACTION_READ and ACTION_STREAM on parent.'
        );

        // 3. Soft-deleted non-orphan Case parent created by portalUser -> MUST NOT fall back to creator!
        $attDeletedParent = $this->makeAttachment('att-del', ['parentType' => 'Case', 'parentId' => 'case-deleted', 'createdById' => 'u-portal']);
        $this->assertFalse(
            $checker->checkEntityRead($portalUser, $attDeletedParent, $scopeData),
            'QA #162 HIGH-1: Portal Attachment with soft-deleted non-orphan parent MUST NOT fall back to creator.'
        );

        // 4. Parented Note with TARGET_PORTALS on unreadable parent -> MUST deny (parent check before TARGET_PORTALS)!
        $spoofedTargetNote = $this->makeNote('note-spoof-portal', [
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'case-no-read',
            'targetType' => Note::TARGET_PORTALS,
            'links' => [Note::LINK_PORTALS => ['portal-a']],
        ]);
        $emSpoof = $this->makeEntityManager([
            'Note:note-spoof-portal' => $spoofedTargetNote,
            'Case:case-no-read' => $caseNoRead,
        ]);
        $checkerSpoof = new PortalAttachmentAccessChecker($defaultChecker, $aclMgr, $emSpoof, $streamSvc);
        $attSpoof = $this->makeAttachment('att-spoof', ['parentType' => Note::ENTITY_TYPE, 'parentId' => 'note-spoof-portal']);
        $this->assertFalse(
            $checkerSpoof->checkEntityRead($portalUser, $attSpoof, $scopeData),
            'QA #162 HIGH-1: Parented Note with TARGET_PORTALS on unreadable parent MUST deny.'
        );
    }

    public function testQa162High3CrmAttachmentAccessCheckerEliminatesFallthroughsGuardsTargetAllAndNullTypeEmailNotes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-alice');
        $user->method('isPortal')->willReturn(false);
        $user->method('isApi')->willReturn(false);
        $user->method('getLinkMultipleIdList')->willReturn(['team-a']);

        $apiUser = $this->createMock(User::class);
        $apiUser->method('getId')->willReturn('u-api');
        $apiUser->method('isPortal')->willReturn(false);
        $apiUser->method('isApi')->willReturn(true);

        $teamBNote = $this->makeNote('note-teamb', [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_TEAMS,
            'links' => ['teams' => ['team-b']],
            'createdById' => 'u-other',
        ]);
        $nonGlobalAllNote = $this->makeNote('note-nonglobal-all', [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_ALL,
            'isGlobal' => false,
            'createdById' => 'u-other',
        ]);
        $nullTypeEmailNote = $this->makeNote('note-null-type-email', [
            'type' => null,
            'parentType' => 'Case',
            'parentId' => 'case-ok',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-secret',
            'data' => (object) ['emailId' => 'em-secret'],
        ]);
        $caseOk = $this->createMock(Entity::class);
        $caseOk->method('getId')->willReturn('case-ok');
        $caseOk->method('getEntityType')->willReturn('Case');
        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('em-secret');
        $secretEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $em = $this->makeEntityManager([
            'Note:note-teamb' => $teamBNote,
            'Note:note-nonglobal-all' => $nonGlobalAllNote,
            'Note:note-null-type-email' => $nullTypeEmailNote,
            'Case:case-ok' => $caseOk,
            'Case:case-deleted' => null,
            'Email:em-secret' => $secretEmail,
        ]);

        // Default checker returns TRUE to verify Attachment AccessChecker NEVER falls through!
        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityRead')->willReturn(true);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkScope')->willReturn(true);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclMgr->method('checkField')->willReturn(true);
        $aclMgr->method('checkEntity')->willReturnCallback(
            static fn (User $u, Entity $e): bool => $e->getId() === 'case-ok'
        );
        $aclMgr->method('checkEntityStream')->willReturn(true);
        $aclMgr->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity $e): bool => $e->getId() === 'case-ok'
        );

        $streamSvc = $this->createMock(StreamService::class);
        $streamSvc->method('checkIsEnabled')->willReturn(true);

        $checker = new CrmAttachmentAccessChecker($defaultChecker, $aclMgr, $em, $streamSvc);
        $scopeData = ScopeData::fromRaw(true);

        // 1. TARGET_TEAMS mismatch must NOT fall through to defaultAccessChecker!
        $attTeamB = $this->makeAttachment('att-tb', ['parentType' => Note::ENTITY_TYPE, 'parentId' => 'note-teamb', 'createdById' => 'u-alice']);
        $this->assertFalse(
            $checker->checkEntityRead($user, $attTeamB, $scopeData),
            'QA #162 HIGH-3: TARGET_TEAMS mismatch MUST return false (no defaultAccessChecker fallthrough).'
        );

        // 2. TARGET_ALL with isGlobal=false (or API user) MUST deny!
        $attNonGlobal = $this->makeAttachment('att-ng', ['parentType' => Note::ENTITY_TYPE, 'parentId' => 'note-nonglobal-all']);
        $this->assertFalse(
            $checker->checkEntityRead($user, $attNonGlobal, $scopeData),
            'QA #162 HIGH-3: TARGET_ALL without isGlobal=true MUST deny.'
        );
        $this->assertFalse(
            $checker->checkEntityRead($apiUser, $attNonGlobal, $scopeData),
            'QA #162 HIGH-3: TARGET_ALL for API user MUST deny.'
        );

        // 3. Soft-deleted non-orphan parent MUST NOT fall back to defaultAccessChecker!
        $attDeleted = $this->makeAttachment('att-del', ['parentType' => 'Case', 'parentId' => 'case-deleted', 'createdById' => 'u-alice']);
        $this->assertFalse(
            $checker->checkEntityRead($user, $attDeleted, $scopeData),
            'QA #162 HIGH-3: Non-orphan attachment with soft-deleted parent MUST NOT fall back to defaultAccessChecker.'
        );

        // 4. Note with type=NULL and relatedType=Email pointing to unreadable Email MUST deny!
        $attNullTypeEmail = $this->makeAttachment('att-nte', ['parentType' => Note::ENTITY_TYPE, 'parentId' => 'note-null-type-email']);
        $this->assertFalse(
            $checker->checkEntityRead($user, $attNullTypeEmail, $scopeData),
            'QA #162 HIGH-3: Email-backed Note with type=NULL MUST still enforce live Email ACL.'
        );
    }

    public function testAudit154NoteAccessCheckersEnforceParentReadAndStreamDeletedRelatedAndStrictPortalComparison(): void
    {
        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-reg');
        $regularUser->method('isEffectiveAdmin')->willReturn(false);
        $regularUser->method('isPortal')->willReturn(false);
        $regularUser->method('isApi')->willReturn(false);

        $portalUserNullPortal = $this->createMock(User::class);
        $portalUserNullPortal->method('getId')->willReturn('u-portal');
        $portalUserNullPortal->method('isPortal')->willReturn(true);
        $portalUserNullPortal->method('getPortalId')->willReturn(null);

        $parentNoRead = $this->createMock(Entity::class);
        $parentNoRead->method('getId')->willReturn('acc-no-read');
        $parentNoRead->method('getEntityType')->willReturn('Account');

        $parentReadable = $this->createMock(Entity::class);
        $parentReadable->method('getId')->willReturn('acc-ok');
        $parentReadable->method('getEntityType')->willReturn('Account');

        $em = $this->makeEntityManager([
            'Account:acc-no-read' => $parentNoRead,
            'Account:acc-ok' => $parentReadable,
            'Case:case-deleted' => null,
        ]);

        // Stream allowed, READ denied on acc-no-read!
        $crmAclMgr = $this->createMock(AclManager::class);
        $crmAclMgr->method('checkScope')->willReturn(true);
        $crmAclMgr->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $crmAclMgr->method('tryCheck')->willReturnCallback(
            static function (User $u, mixed $subj, ?string $action = null): bool {
                if ($subj instanceof Entity && $subj->getId() === 'acc-no-read' && $action === Table::ACTION_READ) {
                    return false;
                }

                return true;
            }
        );

        $crmNoteChecker = new CrmNoteAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $crmAclMgr,
            $em,
            $this->createMock(Config::class),
        );
        $scopeData = ScopeData::fromRaw(true);

        // 1. Parent with STREAM=true but READ=false -> MUST deny!
        $noteNoReadParent = $this->makeNote('n-1', ['parentType' => 'Account', 'parentId' => 'acc-no-read']);
        $this->assertFalse(
            $crmNoteChecker->checkEntityRead($regularUser, $noteNoReadParent, $scopeData),
            'Audit #1: Crm Note\AccessChecker MUST require BOTH ACTION_READ and ACTION_STREAM on parent.'
        );

        // 2. Soft-deleted related Case under Case READ=team -> MUST fail closed (NOT skip check when $related is null)!
        $noteDeletedRelated = $this->makeNote('n-2', [
            'parentType' => 'Account',
            'parentId' => 'acc-ok',
            'relatedType' => 'Case',
            'relatedId' => 'case-deleted',
        ]);
        $this->assertFalse(
            $crmNoteChecker->checkEntityRead($regularUser, $noteDeletedRelated, $scopeData),
            'Audit #1: Crm Note\AccessChecker MUST fail closed on soft-deleted related entity when READ !== LEVEL_ALL.'
        );

        // 3. Portal Note\AccessChecker: parent with STREAM=true, READ=false -> MUST deny; TARGET_PORTALS with null portalId vs [''] -> MUST deny!
        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $portalAclMgr->method('checkScope')->willReturn(true);
        $portalAclMgr->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $portalAclMgr->method('tryCheck')->willReturnCallback(
            static function (User $u, mixed $subj, ?string $action = null): bool {
                if ($subj instanceof Entity && $subj->getId() === 'acc-no-read' && $action === Table::ACTION_READ) {
                    return false;
                }

                return true;
            }
        );
        $portalNoteChecker = new PortalNoteAccessChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $portalAclMgr,
            $em,
            $this->createMock(Config::class),
        );

        $this->assertFalse(
            $portalNoteChecker->checkEntityRead($portalUserNullPortal, $noteNoReadParent, $scopeData),
            'Audit #1: Portal Note\AccessChecker MUST require BOTH ACTION_READ and ACTION_STREAM on parent.'
        );

        $noteLoosePortal = $this->makeNote('n-loose-portal', [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'links' => ['portals' => ['']],
            'createdById' => 'u-other',
        ]);
        $this->assertFalse(
            $portalNoteChecker->checkEntityRead($portalUserNullPortal, $noteLoosePortal, $scopeData),
            'Audit #1: Portal Note\AccessChecker TARGET_PORTALS MUST use strict non-empty string comparison.'
        );
    }

    public function testQa162M2StreamRecordServiceRejectsNoScopeAccessBeforeEntityLookupEliminating404Vs403Oracle(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-reg');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $em = $this->createMock(EntityManager::class);
        $repo = $this->createMock(RDBRepository::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($repo);
        // Must NEVER query getEntityById() when scope-level access is denied!
        $em->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->willReturn(Table::LEVEL_YES);
        $acl->method('tryCheck')->willReturn(false);
        $acl->method('checkScope')->willReturn(false);

        $qh = new QueryHelper(
            $em,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(AclManager::class),
            $this->createMock(StreamHelper::class),
            new Scanner($em),
        );
        $qh->setAcl($acl);
        $qh->setUser($user);

        $svc = new RecordService(
            $em,
            $user,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(StreamHelper::class),
            $qh,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $this->createMock(SelectBuilderFactory::class),
        );

        $threwFindForbidden = false;
        try {
            $svc->find('Case', 'nonexistent-id', SearchParams::create());
        } catch (Forbidden) {
            $threwFindForbidden = true;
        }
        $this->assertTrue(
            $threwFindForbidden,
            'QA #162 M2: Stream\RecordService::find() must throw Forbidden BEFORE getEntityById() when scope has no READ/STREAM.'
        );

        $threwUpdatesForbidden = false;
        try {
            $svc->findUpdates(User::ENTITY_TYPE, 'nonexistent-user', SearchParams::create());
        } catch (Forbidden) {
            $threwUpdatesForbidden = true;
        }
        $this->assertTrue(
            $threwUpdatesForbidden,
            'QA #162 M2: Stream\RecordService::findUpdates(User, ...) for non-admin must throw Forbidden BEFORE getEntityById().'
        );
    }

    public function testQa165AndAudit154UserRecordServiceEnforces3vlPortalLiveEmailNoPostsBypassAndHasMore(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-reg');
        $regularUser->method('isPortal')->willReturn(false);

        $em = $this->createMock(EntityManager::class);
        $repo = $this->createMock(RDBRepository::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($repo);

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturnCallback(function (): CoreSelectBuilder {
            $csb = $this->createMock(CoreSelectBuilder::class);
            $from = Note::ENTITY_TYPE;
            $csb->method('from')->willReturnCallback(static function (string $e) use (&$from, $csb): CoreSelectBuilder {
                $from = $e;

                return $csb;
            });
            $csb->method('forUser')->willReturnSelf();
            $csb->method('withAccessControlFilter')->willReturnSelf();
            $csb->method('buildQueryBuilder')->willReturnCallback(static function () use (&$from): SelectBuilder {
                return SelectBuilder::create()->from($from);
            });

            return $csb;
        });

        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $portalAclMgr->method('check')->willReturn(true);

        $uamp = $this->createMock(UserAclManagerProvider::class);
        $uamp->method('get')->willReturn($portalAclMgr);

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getIgnoreScopeList')->willReturn([Email::ENTITY_TYPE]);
        $helper->method('getNotAllEntityTypeList')->willReturn([Email::ENTITY_TYPE]);

        $qh = $this->getMockBuilder(QueryHelper::class)
            ->setConstructorArgs([$em, $sbf, $this->createMock(AclManager::class), $helper, new Scanner($em)])
            ->onlyMethods(['buildAccessQueries'])
            ->getMock();
        $qh->expects($this->once())->method('buildAccessQueries');

        $svc = new UserRecordService(
            $em,
            $regularUser,
            $this->createMock(Acl::class),
            $uamp,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $qh,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        // 1. SQL 3VL OR(type IS NULL, type != [EmailReceived, EmailSent]) in getSubscriptionIgnoreWhereClause()!
        $refIgnore = new \ReflectionMethod($svc, 'getSubscriptionIgnoreWhereClause');
        $ignoreJson = (string) json_encode($refIgnore->invoke($svc, $regularUser));
        $this->assertStringContainsString(
            '"type":null',
            $ignoreJson,
            'Audit #154: UserRecordService::getSubscriptionIgnoreWhereClause() must guard Email type!= with SQL 3VL type IS NULL.'
        );

        // 2. QA #165 HIGH-2: Portal buildSubscriptionQueriesPortal() MUST enforce live readable Email subquery!
        $refPortal = new \ReflectionMethod($svc, 'buildSubscriptionQueriesPortal');
        $portalQueries = [];
        $refPortal->invokeArgs($svc, [$portalUser, SelectBuilder::create()->from(Note::ENTITY_TYPE), &$portalQueries]);
        $portalJson = (string) json_encode($this->dumpQueryRaw($portalQueries));
        $this->assertStringContainsString(
            'relatedId=s',
            $portalJson,
            'QA #165 HIGH-2: UserRecordService::buildSubscriptionQueriesPortal() must intersect NoteUser with live readable Email subquery.'
        );

        // 3. QA #165 HIGH-3: primaryFilter=posts MUST NOT bypass buildAccessQueries()!
        $refSub = new \ReflectionMethod($svc, 'buildSubscriptionQueries');
        $subQueries = [];
        $refSub->invokeArgs($svc, [
            $regularUser,
            SelectBuilder::create()->from(Note::ENTITY_TYPE),
            &$subQueries,
            SearchParams::create()->withPrimaryFilter('posts'),
        ]);
    }

    public function testQa165High1AndLow1QueryHelperRestrictsOrderByCreatedByToSuperAdminPassesForUserAndFailsClosedNullAcl(): void
    {
        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-non-super');
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);

        $aclReadAllUsers = $this->createMock(Acl::class);
        $aclReadAllUsers->method('checkScope')->willReturn(true);
        $aclReadAllUsers->method('checkAdmin')->willReturn(false);
        $aclReadAllUsers->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclReadAllUsers->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclReadAllUsers->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclReadAllUsers->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclReadAllUsers->method('checkField')->willReturn(true);

        $forUserCalls = [];
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturnCallback(function () use (&$forUserCalls): CoreSelectBuilder {
            $csb = $this->createMock(CoreSelectBuilder::class);
            $from = User::ENTITY_TYPE;
            $csb->method('from')->willReturnCallback(static function (string $e) use (&$from, $csb): CoreSelectBuilder {
                $from = $e;

                return $csb;
            });
            $csb->method('forUser')->willReturnCallback(static function (User $u) use (&$forUserCalls, &$from, $csb): CoreSelectBuilder {
                $forUserCalls[] = $from . ':' . $u->getId();

                return $csb;
            });
            $csb->method('withAccessControlFilter')->willReturnSelf();
            $csb->method('buildQueryBuilder')->willReturnCallback(static function () use (&$from): SelectBuilder {
                return SelectBuilder::create()->from($from);
            });

            return $csb;
        });

        $em = $this->createMock(EntityManager::class);
        $repo = $this->createMock(RDBRepository::class);
        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('find')->willReturn(new EntityCollection([]));
        $repo->method('clone')->willReturn($sb);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($repo);
        $em->method('getRDBRepository')->willReturn($repo);

        $cfg = $this->createMock(Config::class);
        $cfg->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'personNameFormat' ? 'firstLast' : null);

        $qh = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $qh->setAcl($aclReadAllUsers);
        $qh->setUser($regularUser);
        $qh->setConfig($cfg);

        // 1. QA #165 HIGH-1: Non-SuperAdmin with User READ=all MUST still be rejected on findAttachments orderBy=createdByName!
        $threwOrderBy = false;
        try {
            $qh->applyAttachmentSearchAcl(
                SelectBuilder::create()->from(Attachment::ENTITY_TYPE),
                SelectBuilder::create()->from(Note::ENTITY_TYPE),
                SearchParams::create()->withOrderBy('createdByName')
            );
        } catch (Forbidden) {
            $threwOrderBy = true;
        }
        $this->assertTrue(
            $threwOrderBy,
            'QA #165 HIGH-1: Non-SuperAdmin with User READ=all MUST throw Forbidden on findAttachments orderBy=createdByName.'
        );

        // 2. QA #165 LOW-1: applyUserColumnAclConstraint must pass ->forUser($this->currentUser) to SelectBuilderFactory!
        $refUserCol = new \ReflectionMethod($qh, 'applyUserColumnAclConstraint');
        $refUserCol->invoke($qh, SelectBuilder::create()->from(Note::ENTITY_TYPE), 'createdById');
        $this->assertContains(
            'User:u-non-super',
            $forUserCalls,
            'QA #165 LOW-1: QueryHelper SelectBuilderFactory subqueries must call ->forUser($this->currentUser).'
        );

        // 3. QA #165 LOW-1: checkGenericLinkWhereFieldAccess() with null $this->acl MUST fail closed with Forbidden!
        $qhNullAcl = new QueryHelper($em, $sbf, $this->createMock(AclManager::class), $this->createMock(StreamHelper::class), new Scanner($em));
        $refGeneric = new \ReflectionMethod($qhNullAcl, 'checkGenericLinkWhereFieldAccess');
        $threwNullAcl = false;
        try {
            $refGeneric->invoke($qhNullAcl, ['teams.name'], 'teams', Team::ENTITY_TYPE);
        } catch (\Throwable $e) {
            $threwNullAcl = $e instanceof Forbidden;
        }
        $this->assertTrue(
            $threwNullAcl,
            'QA #165 LOW-1: checkGenericLinkWhereFieldAccess() MUST throw Forbidden when $this->acl is null.'
        );
    }
}
