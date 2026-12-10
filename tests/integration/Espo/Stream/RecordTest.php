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

namespace tests\integration\Espo\Stream;

use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SearchParams;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Tools\Stream\RecordService;
use Espo\Tools\Stream\UserRecordService;
use tests\integration\Core\BaseTestCase;

class RecordTest extends BaseTestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortal(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Test']);

        $portalUser = $this->createUser([
            'userName' => 'test',
            'portalsIds' => [$portal->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ]
            ],
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Test',
        ], [SaveOption::CREATED_BY_ID => $portalUser->getId(), SaveOption::SILENT => true]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $note->setParent($case);
        $note->setType(Note::TYPE_POST);
        $em->saveEntity($note);

        $notePinned = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $notePinned->setParent($case);
        $notePinned->setType(Note::TYPE_POST);
        $notePinned->setIsPinned(true);
        $em->saveEntity($notePinned);

        $noteInternal = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $noteInternal->setParent($case);
        $noteInternal->setType(Note::TYPE_POST);
        $noteInternal->setIsInternal(true);
        $em->saveEntity($noteInternal);

        $noteInternalPinned = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $noteInternalPinned->setParent($case);
        $noteInternalPinned->setType(Note::TYPE_POST);
        $noteInternalPinned->setIsPinned(true);
        $noteInternalPinned->setIsInternal(true);
        $em->saveEntity($noteInternalPinned);

        $this->auth(
            userName: 'test',
            portalId: $portal->getId(),
        );

        $app = $this->createApplication(
            portalId: $portal->getId(),
            reuse: true,
        );

        $this->setApplication($app);

        $service = $this->getInjectableFactory()->create(RecordService::class);

        $collection = $service->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();
        $pinnedCollection = $service->getPinned(CaseObj::ENTITY_TYPE, $case->getId());

        $this->assertCount(2, $collection);
        $this->assertEquals($note->getId(), $collection[1]->getId());
        $this->assertEquals($notePinned->getId(), $collection[0]->getId());

        $this->assertCount(1, $pinnedCollection);
        $this->assertEquals($notePinned->getId(), $collection[0]->getId());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWhereDataForbidden(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('tester', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Test']);

        $this->auth(userName: 'tester');
        $this->reCreateApplication(reuse: true);

        $service = $this->getInjectableFactory()->create(RecordService::class);

        $searchParams = SearchParams::fromRaw([
            'where' => [
                [
                    'type' => 'contains',
                    'attribute' => 'data',
                    'value' => 'test',
                ],
            ],
        ]);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Not allowed 'data' attribute in where.");

        $service->find(Account::ENTITY_TYPE, $account->getId(), $searchParams);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSuperParentStreamHidesChildScopeWithStreamNoEvenWhenAllScopesReadable(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Parent Corp']);
        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Secret Deal',
            'accountId' => $account->getId(),
        ]);

        $accountNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'post' => 'Visible account post',
        ]);

        $oppNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opportunity->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $account->getId(),
            'post' => 'Secret opportunity stream post',
        ]);

        $accountAttachment = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'visible-account.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $accountNote->getId(),
        ]);

        $oppAttachment = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'secret-opp.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $oppNote->getId(),
        ]);

        $accountUpdate = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_UPDATE,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'data' => (object) ['fields' => ['name']],
        ]);

        $oppUpdate = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_UPDATE,
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opportunity->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $account->getId(),
            'data' => (object) ['fields' => ['name']],
        ]);

        $roleDataStream = [];
        $roleDataAudit = [];

        foreach ($this->getMetadata()->get('scopes', []) as $scopeName => $scopeDefs) {
            if (!is_array($scopeDefs) || empty($scopeDefs['entity']) || empty($scopeDefs['object'])) {
                continue;
            }

            $roleDataStream[$scopeName] = [
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_STREAM => $scopeName === Opportunity::ENTITY_TYPE ? Table::LEVEL_NO : Table::LEVEL_ALL,
            ];

            $roleDataAudit[$scopeName] = [
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_STREAM => in_array($scopeName, [Account::ENTITY_TYPE, Opportunity::ENTITY_TYPE], true)
                    ? Table::LEVEL_NO
                    : Table::LEVEL_ALL,
            ];
        }

        $this->createUser('stream_all_read_user', [
            Role::FIELD_DATA => $roleDataStream,
        ]);

        $this->createUser('audit_no_stream_user', [
            'auditPermission' => Table::LEVEL_YES,
            Role::FIELD_DATA => $roleDataAudit,
        ]);

        // 1. User has READ=all on every object scope (so ignoreRelatedScopeList is empty)
        //    and STREAM=no on Opportunity: Account super-parent stream & attachments MUST hide Opportunity notes.
        $this->authenticate('stream_all_read_user');
        $service = $this->getInjectableFactory()->create(RecordService::class);

        $notes = $service->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())->getCollection();
        $noteIds = array_map(static fn (Note $n): string => $n->getId(), [...$notes]);

        $this->assertContains($accountNote->getId(), $noteIds);
        $this->assertNotContains(
            $oppNote->getId(),
            $noteIds,
            'Account super-parent stream must hide child Opportunity notes when Opportunity has STREAM=no.'
        );
        $this->assertNotContains(
            $oppUpdate->getId(),
            $noteIds,
            'Account super-parent stream must hide child Opportunity update notes when Opportunity has STREAM=no.'
        );

        $attachments = $service->findAttachments($account, SearchParams::create())->getCollection();
        $attachmentIds = array_map(static fn (Attachment $a): string => $a->getId(), [...$attachments]);

        $this->assertContains(
            $accountAttachment->getId(),
            $attachmentIds,
            'Account findAttachments() must keep attachments from allowed Account notes.'
        );
        $this->assertNotContains(
            $oppAttachment->getId(),
            $attachmentIds,
            'Account findAttachments() must hide attachments from child Opportunity notes when Opportunity has STREAM=no.'
        );

        // 2. Audit log user with auditPermission=yes, READ=all, Account STREAM=no, Opportunity STREAM=no:
        //    Account's own updates MUST remain visible, while child Opportunity updates MUST stay hidden.
        $this->authenticate('audit_no_stream_user');
        $auditService = $this->getInjectableFactory()->create(RecordService::class);

        $updates = $auditService->findUpdates(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())->getCollection();
        $updateIds = array_map(static fn (Note $n): string => $n->getId(), [...$updates]);

        $this->assertContains(
            $accountUpdate->getId(),
            $updateIds,
            'Audit log findUpdates() must still show target Account updates when Account has READ=all, STREAM=no, audit=yes.'
        );
        $this->assertNotContains(
            $oppUpdate->getId(),
            $updateIds,
            'Audit log findUpdates() must hide child Opportunity updates when Opportunity has STREAM=no.'
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testStreamCreatedByAndEmailBodyOraclesBlockedForRestrictedUser(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Oracle Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Oracle Team B']);

        $userA = $this->createUser([
            'userName' => 'oracle_user_a',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                User::ENTITY_TYPE => [
                    'gender' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $userB = $this->createUser([
            'userName' => 'oracle_user_b',
            'gender' => 'Female',
            'teamsIds' => [$teamB->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Shared Stream Account']);

        $noteByA = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'post' => 'Post by user A',
        ], [SaveOption::CREATED_BY_ID => $userA->getId(), SaveOption::SILENT => true]);

        $noteByB = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'post' => 'Post by other-team user B',
            'usersIds' => [$userB->getId()],
        ], [SaveOption::CREATED_BY_ID => $userB->getId(), SaveOption::SILENT => true]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Note::ENTITY_TYPE)
                ->set(['modifiedById' => $userB->getId()])
                ->where(['id' => $noteByB->getId()])
                ->build()
        );

        $noteSharedAB = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'post' => 'Shared note co-linked to user A and other-team user B',
            'usersIds' => [$userA->getId(), $userB->getId()],
        ], [SaveOption::CREATED_BY_ID => $userA->getId(), SaveOption::SILENT => true]);

        $systemUserId = (string) ($this->getConfig()->get('systemUserId') ?: 'system');
        $noteBySystem = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'post' => 'Automated system post',
            'usersIds' => [$systemUserId],
        ], [SaveOption::CREATED_BY_ID => $systemUserId, SaveOption::SILENT => true]);

        $nullAuthorNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'post' => 'Silent null-author post',
        ], [SaveOption::SILENT => true]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Note::ENTITY_TYPE)
                ->set(['createdById' => null])
                ->where(['id' => $nullAuthorNote->getId()])
                ->build()
        );

        $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'post' => 'UltraSecretSalaryPayload999',
            'data' => (object) ['emailName' => 'Private Email'],
        ], [SaveOption::SILENT => true]);

        $this->authenticate('oracle_user_a');

        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $userRecordService = $this->getInjectableFactory()->create(UserRecordService::class);

        // 1. Filtering createdById for unreadable other-team userB MUST return 0 rows (closes non-EmailSent User ACL oracle).
        $otherTeamFilter = SearchParams::fromRaw([
            'where' => [
                ['type' => 'equals', 'attribute' => 'createdById', 'value' => $userB->getId()],
            ],
        ]);
        $otherTeamNotes = $recordService->find(Account::ENTITY_TYPE, $account->getId(), $otherTeamFilter)->getCollection();
        $this->assertCount(0, $otherTeamNotes, 'createdById filter must not act as an oracle for unreadable other-team users.');

        // 2. Filtering createdById for readable self (userA) MUST still return userA's post (BC intact).
        $selfFilter = SearchParams::fromRaw([
            'where' => [
                ['type' => 'equals', 'attribute' => 'createdById', 'value' => $userA->getId()],
            ],
        ]);
        $selfNotes = $recordService->find(Account::ENTITY_TYPE, $account->getId(), $selfFilter)->getCollection();
        $selfIds = array_map(static fn (Note $n): string => $n->getId(), [...$selfNotes]);
        $this->assertContains($noteByA->getId(), $selfIds);
        $this->assertContains($noteSharedAB->getId(), $selfIds);
        $this->assertNotContains($noteByB->getId(), $selfIds);

        // 2b. #155 R1 B1: createdById IS NULL, createdById = system, and createdById != userA must preserve NULL/system notes
        //     while still hiding unreadable other-team userB's note!
        $nullFilter = SearchParams::fromRaw([
            'where' => [
                ['type' => 'isNull', 'attribute' => 'createdById'],
            ],
        ]);
        $nullNotes = $recordService->find(Account::ENTITY_TYPE, $account->getId(), $nullFilter)->getCollection();
        $nullIds = array_map(static fn (Note $n): string => $n->getId(), [...$nullNotes]);
        $this->assertContains($nullAuthorNote->getId(), $nullIds, 'createdById IS NULL must still match NULL-authored notes for non-admins.');

        $sysFilter = SearchParams::fromRaw([
            'where' => [
                ['type' => 'equals', 'attribute' => 'createdById', 'value' => $systemUserId],
            ],
        ]);
        $sysNotes = $recordService->find(Account::ENTITY_TYPE, $account->getId(), $sysFilter)->getCollection();
        $sysIds = array_map(static fn (Note $n): string => $n->getId(), [...$sysNotes]);
        $this->assertContains($noteBySystem->getId(), $sysIds, 'createdById=system must still match system-authored notes for non-admins.');
        $this->assertNotContains($noteByA->getId(), $sysIds);
        $this->assertNotContains($noteByB->getId(), $sysIds);

        $notSelfFilter = SearchParams::fromRaw([
            'where' => [
                ['type' => 'notEquals', 'attribute' => 'createdById', 'value' => $userA->getId()],
            ],
        ]);
        $notSelfNotes = $recordService->find(Account::ENTITY_TYPE, $account->getId(), $notSelfFilter)->getCollection();
        $notSelfIds = array_map(static fn (Note $n): string => $n->getId(), [...$notSelfNotes]);
        $this->assertContains($noteBySystem->getId(), $notSelfIds, 'notEquals(createdById, self) must preserve system-authored notes.');
        $this->assertNotContains($noteByB->getId(), $notSelfIds, 'notEquals(createdById, self) must still exclude unreadable other-team userB notes.');

        // 3. UserRecordService::find() joins createdBy (User) — verify createdById subquery executes cleanly and returns userA's post without userB's!
        $em->createEntity(\Espo\Entities\StreamSubscription::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'entityId' => $account->getId(),
            'userId' => $userA->getId(),
        ]);
        $userStreamSelf = $userRecordService->find(null, $selfFilter)->getCollection();
        $userStreamSelfIds = array_map(static fn (Note $n): string => $n->getId(), [...$userStreamSelf]);
        $this->assertContains($noteByA->getId(), $userStreamSelfIds);
        $this->assertNotContains($noteByB->getId(), $userStreamSelfIds);

        // 3b. QA #155 HIGH-1 + #157 R1 B1/B2: modifiedById & users link filters enforce User ACL without dropping shared/system notes!
        $modByBFilter = SearchParams::fromRaw([
            'where' => [
                ['type' => 'equals', 'attribute' => 'modifiedById', 'value' => $userB->getId()],
            ],
        ]);
        $this->assertCount(
            0,
            $recordService->find(Account::ENTITY_TYPE, $account->getId(), $modByBFilter)->getCollection(),
            'QA #155 HIGH-1: modifiedById filter must not probe unreadable other-team users.'
        );

        $linkedUserBForbidden = false;
        try {
            $recordService->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::fromRaw([
                'where' => [
                    ['type' => 'linkedWith', 'attribute' => 'users', 'value' => [$userB->getId()]],
                ],
            ]));
        } catch (Forbidden) {
            $linkedUserBForbidden = true;
        }
        $this->assertTrue($linkedUserBForbidden, 'linkedWith users=[unreadableUserB] must throw Forbidden.');

        $linkedUserANotes = $recordService->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::fromRaw([
            'where' => [
                ['type' => 'linkedWith', 'attribute' => 'users', 'value' => [$userA->getId()]],
            ],
        ]))->getCollection();
        $linkedUserAIds = array_map(static fn (Note $n): string => $n->getId(), [...$linkedUserANotes]);
        $this->assertContains(
            $noteSharedAB->getId(),
            $linkedUserAIds,
            '#157 R1 B2: linkedWith users=[readableUserA] must preserve shared notes co-linked with an unreadable user.'
        );

        $isLinkedAnyNotes = $recordService->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::fromRaw([
            'where' => [
                ['type' => 'isLinked', 'attribute' => 'users'],
            ],
        ]))->getCollection();
        $isLinkedAnyIds = array_map(static fn (Note $n): string => $n->getId(), [...$isLinkedAnyNotes]);
        $this->assertNotContains(
            $noteByB->getId(),
            $isLinkedAnyIds,
            'QA #155 HIGH-1: isLinked(users) must exclude notes linked to unreadable other-team userB.'
        );
        $this->assertContains(
            $noteBySystem->getId(),
            $isLinkedAnyIds,
            '#157 R1 B1: isLinked(users) must preserve system-user-linked notes.'
        );

        // 4. Filtering createdByGender when User.gender is READ-forbidden MUST throw Forbidden.
        $genderFilter = SearchParams::fromRaw([
            'where' => [
                ['type' => 'equals', 'attribute' => 'createdByGender', 'value' => 'Female'],
            ],
        ]);
        $genderForbidden = false;
        try {
            $recordService->find(Account::ENTITY_TYPE, $account->getId(), $genderFilter);
        } catch (Forbidden) {
            $genderForbidden = true;
        }
        $this->assertTrue($genderForbidden, 'Filtering createdByGender when User.gender is READ-forbidden must throw Forbidden.');

        // 5. Text-filtering EmailReceived note.post when Email READ=own (< LEVEL_ALL) MUST return 0 rows.
        $emailBodyFilter = SearchParams::create()->withTextFilter('UltraSecretSalaryPayload999');
        $bodyMatches = $recordService->find(Account::ENTITY_TYPE, $account->getId(), $emailBodyFilter)->getCollection();
        $this->assertCount(0, $bodyMatches, 'textFilter must exclude EmailReceived/EmailSent notes when Email READ < LEVEL_ALL.');
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSuperParentStreamEnforcesChildActionStreamOwnAndRelatedIdParentGuard(): void
    {
        $em = $this->getEntityManager();

        $viewer = $this->createUser('super_parent_viewer', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $owner = $this->createUser('super_parent_other_owner', []);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Mega Corp'], [SaveOption::SILENT => true]);

        $otherCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Private Executive Case',
            'accountId' => $account->getId(),
            'assignedUserId' => $owner->getId(),
        ], [SaveOption::SILENT => true]);

        $ownCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Viewer Own Case',
            'accountId' => $account->getId(),
            'assignedUserId' => $viewer->getId(),
        ], [SaveOption::SILENT => true]);

        $meeting = $em->createEntity(Meeting::ENTITY_TYPE, ['name' => 'Public Meeting'], [SaveOption::SILENT => true]);

        // 1. Private Case POST note (relatedId=null, superParent=Account, assigned to other owner) -> MUST be hidden!
        $otherCasePost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $otherCasePost->set([
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $otherCase->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $account->getId(),
            'post' => 'Private case comment',
            'usersIds' => [$owner->getId()],
        ]);
        $em->saveEntity($otherCasePost);

        // 2. Own Case POST note (relatedId=null, superParent=Account, assigned to viewer) -> MUST stay visible!
        $ownCasePost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $ownCasePost->set([
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $ownCase->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $account->getId(),
            'post' => 'Viewer own case comment',
            'usersIds' => [$viewer->getId()],
        ]);
        $em->saveEntity($ownCasePost);

        // 3. Private Case CreateRelated Meeting note (relatedId!=null, Meeting READ=all) -> MUST be hidden!
        $otherCaseMeetingNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $otherCaseMeetingNote->set([
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $otherCase->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $account->getId(),
            'relatedType' => Meeting::ENTITY_TYPE,
            'relatedId' => $meeting->getId(),
        ]);
        $em->saveEntity($otherCaseMeetingNote);

        // 4. Direct Account CreateRelated Meeting note (parentType=Account, relatedId!=null) -> MUST stay visible!
        $directAccountMeetingNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $directAccountMeetingNote->set([
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'relatedType' => Meeting::ENTITY_TYPE,
            'relatedId' => $meeting->getId(),
        ]);
        $em->saveEntity($directAccountMeetingNote);

        $this->authenticate('super_parent_viewer');
        $service = $this->getInjectableFactory()->create(RecordService::class);

        $notes = $service->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())->getCollection();
        $ids = array_map(static fn (Note $n): string => $n->getId(), [...$notes]);

        $this->assertContains($ownCasePost->getId(), $ids, 'Viewer own Case super-parent post must remain visible.');
        $this->assertContains($directAccountMeetingNote->getId(), $ids, 'Direct Account related Meeting note must remain visible.');
        $this->assertNotContains($otherCasePost->getId(), $ids, 'Other owner Case super-parent post must be hidden when Case STREAM=own.');
        $this->assertNotContains($otherCaseMeetingNote->getId(), $ids, 'Other owner Case related Meeting note must not bypass Case STREAM=own on super-parent Account stream.');
    }
}
