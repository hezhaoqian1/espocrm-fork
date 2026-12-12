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

namespace tests\integration\Espo\Tools\Merge;

use Espo\Core\Acl\Table;
use Espo\Core\Action\Actions\Merge\Merger;
use Espo\Core\Action\Params;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\DateTimeOptional;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\TargetList;
use tests\integration\Core\BaseTestCase;

class MergeTest extends BaseTestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMerge(): void
    {
        $em = $this->getEntityManager();

        $lead1 = $em->getRepositoryByClass(Lead::class)->getNew();
        $lead1->setLastName('L 1');
        $em->saveEntity($lead1);

        $lead2 = $em->getRepositoryByClass(Lead::class)->getNew();
        $lead2->setLastName('L 2');
        $em->saveEntity($lead2);

        $meeting = $em->getRepositoryByClass(Meeting::class)->getNew();
        $meeting->setParent($lead2);
        $meeting->setName('M');
        $meeting->setDateStart(DateTimeOptional::createNow());
        $em->saveEntity($meeting);

        $merger = $this->getInjectableFactory()->create(Merger::class);

        $merger->process(
            params: new Params(Lead::ENTITY_TYPE, $lead1->getId()),
            sourceIdList: [$lead2->getId()],
            data: (object) [],
        );

        $em->refreshEntity($meeting);

        $this->assertEquals($lead1->getId(), $meeting->getParent()?->getId());
        $this->assertEquals(Lead::ENTITY_TYPE, $meeting->getParent()?->getEntityType());

        $this->assertNull(
            $em->getEntityById(Lead::ENTITY_TYPE, $lead2->getId())
        );
    }

    /**
     * Wave #173 (BUG-57): Real MariaDB 11.4.14 integration verification for all 5 merge vectors:
     * V1 Contact.portalUser HAS_ONE transfer / 409 Conflict / non-admin 403 + skip duplicateIgnore originalLead,
     * V2a Document.file ownership transfer (passing LinkCheck cleanly & rejecting unrelated 3rd-party file),
     * V2b Case.attachments HAS_CHILDREN merge for non-admin with READ ACL (excluding inline attachments & syncing relatedId),
     * V3 Shared TargetList opted_out=1 monotonic merge + targetListsColumns revert guard,
     * V4 Case cross-Account note.superParentId & NoteAcl (note_team/note_user) resync beyond 3-day cap.
     */
    public function testWave173Bug57AllFiveMergeVectors(): void
    {
        $em = $this->getEntityManager();
        $adminMerger = $this->getInjectableFactory()->create(Merger::class);

        // --- V1: Contact.portalUser (HAS_ONE) ---
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'W173 Merge Portal',
            'isActive' => true,
        ], [SaveOption::SILENT => true]);

        $c1 = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'W173 Target'], [SaveOption::SILENT => true]);
        $c2 = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'W173 Source'], [SaveOption::SILENT => true]);
        $c3 = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'W173 Conflict'], [SaveOption::SILENT => true]);

        $portalUserSrc = $this->createUser([
            'userName' => 'w173_portal_src',
            'contactId' => $c2->getId(),
            'portalsIds' => [$portal->getId()],
        ], [], isPortal: true);

        $portalUserConflict = $this->createUser([
            'userName' => 'w173_portal_conflict',
            'contactId' => $c3->getId(),
            'portalsIds' => [$portal->getId()],
        ], [], isPortal: true);

        $origLead = $em->createEntity(Lead::ENTITY_TYPE, [
            'lastName' => 'W173 OrigLead',
            'createdContactId' => $c2->getId(),
        ], [SaveOption::SILENT => true]);

        // V1a: Transfer source portalUser to target Contact (and skip duplicateIgnore originalLead)
        $adminMerger->process(new Params(Contact::ENTITY_TYPE, $c1->getId()), [$c2->getId()], (object) []);
        $reloadedPortalSrc = $em->getEntityById(User::ENTITY_TYPE, $portalUserSrc->getId());
        $this->assertNotNull($reloadedPortalSrc);
        $this->assertSame($c1->getId(), $reloadedPortalSrc->get('contactId'), 'V1: Source Contact.portalUser must transfer to target Contact.');

        $reloadedLead = $em->getEntityById(Lead::ENTITY_TYPE, $origLead->getId());
        $this->assertNotNull($reloadedLead);
        $this->assertNotSame($c1->getId(), $reloadedLead->get('createdContactId'), 'V1: duplicateIgnore Lead.createdContact must not be re-pointed.');

        // V1b: Both c1 and c3 now have active portalUsers -> MUST throw 409 Conflict!
        $threwConflict = false;
        try {
            $adminMerger->process(new Params(Contact::ENTITY_TYPE, $c1->getId()), [$c3->getId()], (object) []);
        } catch (Conflict) {
            $threwConflict = true;
        }
        $this->assertTrue($threwConflict, 'V1: Merging two Contacts that both have active portalUsers must throw 409 Conflict.');
        $this->assertNotNull($em->getEntityById(Contact::ENTITY_TYPE, $c3->getId()), 'V1: Conflicting source Contact must remain intact.');
        $this->assertSame(
            $c3->getId(),
            $em->getEntityById(User::ENTITY_TYPE, $portalUserConflict->getId())?->get('contactId'),
            'V1: Conflicting source portalUser must remain linked to c3.'
        );

        // --- V2a: Document.file single-file transfer ---
        $doc1 = $em->createEntity(Document::ENTITY_TYPE, ['name' => 'W173 Doc Target'], [SaveOption::SILENT => true]);
        $doc2 = $em->createEntity(Document::ENTITY_TYPE, ['name' => 'W173 Doc Source'], [SaveOption::SILENT => true]);
        $doc3 = $em->createEntity(Document::ENTITY_TYPE, ['name' => 'W173 Doc Other'], [SaveOption::SILENT => true]);

        $attDoc1 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'target.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'file',
            'relatedType' => Document::ENTITY_TYPE,
            'relatedId' => $doc1->getId(),
            'contents' => 'target-file-bytes',
        ], [SaveOption::SILENT => true]);
        $attDoc2 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'source.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'file',
            'relatedType' => Document::ENTITY_TYPE,
            'relatedId' => $doc2->getId(),
            'contents' => 'source-file-bytes',
        ], [SaveOption::SILENT => true]);
        $attDoc3 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'other.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'file',
            'relatedType' => Document::ENTITY_TYPE,
            'relatedId' => $doc3->getId(),
            'contents' => 'other-file-bytes',
        ], [SaveOption::SILENT => true]);

        $doc1->set('fileId', $attDoc1->getId());
        $em->saveEntity($doc1, [SaveOption::SILENT => true]);
        $doc2->set('fileId', $attDoc2->getId());
        $em->saveEntity($doc2, [SaveOption::SILENT => true]);
        $doc3->set('fileId', $attDoc3->getId());
        $em->saveEntity($doc3, [SaveOption::SILENT => true]);

        $adminMerger->process(
            new Params(Document::ENTITY_TYPE, $doc1->getId()),
            [$doc2->getId()],
            (object) ['fileId' => $attDoc2->getId()]
        );

        $reloadedDoc1 = $em->getEntityById(Document::ENTITY_TYPE, $doc1->getId());
        $reloadedAtt2 = $em->getEntityById(Attachment::ENTITY_TYPE, $attDoc2->getId());
        $this->assertNotNull($reloadedDoc1);
        $this->assertNotNull($reloadedAtt2, 'V2a: Chosen source Document.file attachment must survive merge.');
        $this->assertSame($attDoc2->getId(), $reloadedDoc1->get('fileId'), 'V2a: Target Document.fileId must point to transferred attachment.');
        $this->assertSame($doc1->getId(), $reloadedAtt2->get('relatedId'), 'V2a: Transferred Attachment.relatedId must point to target Document.');
        $this->assertNull($em->getEntityById(Document::ENTITY_TYPE, $doc2->getId()), 'V2a: Source Document must be deleted.');

        // V2a negative control: trying to steal 3rd-party Document's file during merge must throw Forbidden!
        // Use a direct DB update so File\Saver does not legitimately reassign $attDoc3 away from $doc3.
        $doc4 = $em->createEntity(Document::ENTITY_TYPE, [
            'name' => 'W173 Doc Hijack',
        ], [SaveOption::SILENT => true]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Document::ENTITY_TYPE)
                ->set(['fileId' => $attDoc3->getId()])
                ->where(['id' => $doc4->getId()])
                ->build()
        );
        $this->assertSame($doc3->getId(), $em->getEntityById(Attachment::ENTITY_TYPE, $attDoc3->getId())?->get('relatedId'));
        $threwFileHijack = false;
        try {
            $adminMerger->process(
                new Params(Document::ENTITY_TYPE, $doc1->getId()),
                [$doc4->getId()],
                (object) ['fileId' => $attDoc3->getId()]
            );
        } catch (Forbidden) {
            $threwFileHijack = true;
        }
        $this->assertTrue($threwFileHijack, 'V2a: Must reject transferring an Attachment owned by an unrelated 3rd-party Document.');
        $this->assertSame($doc3->getId(), $em->getEntityById(Attachment::ENTITY_TYPE, $attDoc3->getId())?->get('relatedId'));

        // --- V3: Shared TargetList opted_out=1 monotonic merge + revert guard ---
        $tl = $em->createEntity(TargetList::ENTITY_TYPE, ['name' => 'W173 OptOut List'], [SaveOption::SILENT => true]);
        $cOptTarget = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'W173 OptTarget'], [SaveOption::SILENT => true]);
        $cOptSource = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'W173 OptSource'], [SaveOption::SILENT => true]);

        $em->getRDBRepository(Contact::ENTITY_TYPE)->getRelation($cOptTarget, 'targetLists')->relate($tl, ['optedOut' => false]);
        $em->getRDBRepository(Contact::ENTITY_TYPE)->getRelation($cOptSource, 'targetLists')->relate($tl, ['optedOut' => true]);

        $adminMerger->process(
            new Params(Contact::ENTITY_TYPE, $cOptTarget->getId()),
            [$cOptSource->getId()],
            (object) [
                'targetListsIds' => [$tl->getId()],
                'targetListsColumns' => (object) [
                    $tl->getId() => (object) ['optedOut' => false],
                ],
            ]
        );

        $relAfter = $em->getRDBRepository(Contact::ENTITY_TYPE)
            ->getRelation($cOptTarget, 'targetLists')
            ->where(['id' => $tl->getId()])
            ->findOne();
        $this->assertNotNull($relAfter);
        $this->assertTrue((bool) $relAfter->get('isOptedOut'), 'V3: Shared TargetList opted_out=1 must survive merge and resist targetListsColumns revert.');

        // --- V4: Case cross-Account note.superParentId + NoteAcl resync (beyond 3-day cap + collaborators!) ---
        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'W173 Team A'], [SaveOption::SILENT => true]);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'W173 Team B'], [SaveOption::SILENT => true]);
        $teamStale = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'W173 Team Stale'], [SaveOption::SILENT => true]);
        $userA = $this->createUser(['userName' => 'w173_user_a', 'teamsIds' => [$teamA->getId()]], []);
        $userB = $this->createUser(['userName' => 'w173_user_b', 'teamsIds' => [$teamB->getId()]], []);
        $userStale = $this->createUser(['userName' => 'w173_user_stale', 'teamsIds' => [$teamStale->getId()]], []);
        $collabA = $this->createUser(['userName' => 'w173_collab_a', 'teamsIds' => [$teamA->getId()]], []);

        $accA = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'W173 Account A'], [SaveOption::SILENT => true]);
        $accB = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'W173 Account B'], [SaveOption::SILENT => true]);

        $caseTarget = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'W173 Case Target',
            'accountId' => $accA->getId(),
            'assignedUserId' => $userA->getId(),
            'teamsIds' => [$teamA->getId()],
            'collaboratorsIds' => [$collabA->getId()],
        ], [SaveOption::SILENT => true]);
        $caseSource = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'W173 Case Source',
            'accountId' => $accB->getId(),
            'assignedUserId' => $userB->getId(),
            'teamsIds' => [$teamB->getId()],
        ], [SaveOption::SILENT => true]);

        // Create a Note > 3 days old on caseSource (under accB, stale teamStale + teamB, userB)
        $srcNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Old source case note',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseSource->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $accB->getId(),
            'teamsIds' => [$teamB->getId(), $teamStale->getId()],
            'usersIds' => [$userB->getId(), $userStale->getId()],
            'createdAt' => '2025-01-01 00:00:00',
        ], [SaveOption::SILENT => true]);

        $adminMerger->process(new Params(CaseObj::ENTITY_TYPE, $caseTarget->getId()), [$caseSource->getId()], (object) []);

        $reloadedNote = $em->getEntityById(Note::ENTITY_TYPE, $srcNote->getId());
        $this->assertNotNull($reloadedNote);
        $this->assertSame($caseTarget->getId(), $reloadedNote->getParentId());
        $this->assertSame(Account::ENTITY_TYPE, $reloadedNote->get('superParentType'), 'V4: Migrated Case note superParentType must stay Account.');
        $this->assertSame($accA->getId(), $reloadedNote->get('superParentId'), 'V4: Migrated Case note superParentId must be recomputed to target Case accountId.');
        $reloadedNote->loadLinkMultipleField('teams');
        $reloadedNote->loadLinkMultipleField('users');
        $noteTeamIds = $reloadedNote->getLinkMultipleIdList('teams');
        sort($noteTeamIds);
        $expectedTeamIds = [$teamA->getId(), $teamB->getId()];
        sort($expectedTeamIds);
        $this->assertSame($expectedTeamIds, $noteTeamIds, 'V4: Migrated Case note note_team must match final merged target Case teams (adding teamA and dropping stale teamStale).');
        $noteUserIds = $reloadedNote->getLinkMultipleIdList('users');
        sort($noteUserIds);
        // Collaborators hook adds source Case assignedUser ($userB) to source collaborators, which Merger unions onto target Case.
        $expectedUserIds = [$userA->getId(), $collabA->getId(), $userB->getId()];
        sort($expectedUserIds);
        $this->assertSame($expectedUserIds, $noteUserIds, 'V4 / R2 Blocker #1: Migrated Case note note_user must match final target assigned user + merged collaborators (dropping stale userStale).');

        // --- V2b + V1c (non-admin): Case.attachments HAS_CHILDREN + non-admin portalUser 403 ---
        $nonAdmin = $this->createUser([
            'userName' => 'w173_non_admin',
            'teamsIds' => [$teamA->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $caseAttTgt = $em->createEntity(CaseObj::ENTITY_TYPE, ['name' => 'W173 Case Att Tgt'], [SaveOption::SILENT => true]);
        $caseAttSrc = $em->createEntity(CaseObj::ENTITY_TYPE, ['name' => 'W173 Case Att Src'], [SaveOption::SILENT => true]);
        $regCaseAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'case-doc.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseAttSrc->getId(),
            'relatedType' => CaseObj::ENTITY_TYPE,
            'relatedId' => $caseAttSrc->getId(),
            'contents' => 'case-reg-bytes',
        ], [SaveOption::SILENT => true, SaveOption::CREATED_BY_ID => $userB->getId()]);
        $inlineCaseAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'inline.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'field' => 'attachments',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseAttSrc->getId(),
            'contents' => 'inline-bytes',
        ], [SaveOption::SILENT => true, SaveOption::CREATED_BY_ID => $userB->getId()]);

        $cNoPortal = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'W173 NoPortal'], [SaveOption::SILENT => true]);

        $this->authenticate('w173_non_admin');
        $nonAdminMerger = $this->getInjectableFactory()->create(Merger::class);

        // V2b: Non-admin merges Case with colleague's attachment (READ ACL on Attachment, inline excluded, relatedId synced)
        $nonAdminMerger->process(
            new Params(CaseObj::ENTITY_TYPE, $caseAttTgt->getId()),
            [$caseAttSrc->getId()],
            (object) ['attachmentsIds' => []]
        );
        $reloadedRegCaseAtt = $em->getEntityById(Attachment::ENTITY_TYPE, $regCaseAtt->getId());
        $this->assertNotNull($reloadedRegCaseAtt, 'V2b: Regular Case attachment must survive merge.');
        $this->assertSame($caseAttTgt->getId(), $reloadedRegCaseAtt->get('parentId'), 'V2b: Regular Case attachment parentId must transfer to target Case.');
        $this->assertSame($caseAttTgt->getId(), $reloadedRegCaseAtt->get('relatedId'), 'V2b: Regular Case attachment relatedId must sync to target Case.');

        $reloadedInlineCaseAtt = $em->getEntityById(Attachment::ENTITY_TYPE, $inlineCaseAtt->getId());
        $this->assertNotSame(
            $caseAttTgt->getId(),
            $reloadedInlineCaseAtt?->get('parentId'),
            'V2b: Inline attachment must NOT be merged into target Case attachments.'
        );

        // V1c: Non-admin trying to merge Contact with portalUser (c3) into cNoPortal -> MUST throw 403 Forbidden!
        $threwNonAdminPortal = false;
        try {
            $nonAdminMerger->process(
                new Params(Contact::ENTITY_TYPE, $cNoPortal->getId()),
                [$c3->getId()],
                (object) []
            );
        } catch (Forbidden) {
            $threwNonAdminPortal = true;
        }
        $this->assertTrue($threwNonAdminPortal, 'V1c: Non-admin lacking User.contact edit permission must be denied portalUser transfer.');
        $this->assertNotNull($em->getEntityById(Contact::ENTITY_TYPE, $c3->getId()));
    }
}
