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
        $this->assertContains(
            $noteSharedAB->getId(),
            $isLinkedAnyIds,
            'Wave #163 Finding #3: isLinked(users) must preserve shared notes co-linked with readable userA and unreadable userB.'
        );

        // Wave #163 Finding #1: notLinkedWith & linkedWithAll with unreadable userB MUST throw Forbidden!
        foreach ([
            ['type' => 'notLinkedWith', 'attribute' => 'users', 'value' => [$userB->getId()]],
            ['type' => 'linkedWithAll', 'attribute' => 'users', 'value' => [$userA->getId(), $userB->getId()]],
            ['type' => 'or', 'value' => [
                ['type' => 'equals', 'attribute' => 'id', 'value' => $noteByB->getId()],
                ['type' => 'equals', 'attribute' => 'createdById', 'value' => $userA->getId()],
            ]],
            ['type' => 'isNull', 'attribute' => 'modifiedById'],
        ] as $oracleClause) {
            $threwOracle = false;
            try {
                $recordService->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::fromRaw(['where' => [$oracleClause]]));
            } catch (Forbidden) {
                $threwOracle = true;
            }
            $this->assertTrue($threwOracle, 'Wave #163: Explicit unreadable link ID / user-column oracle filter must throw Forbidden.');
        }

        // Wave #163 QA #159/#161 HIGH-4: Regular Stream TYPE_POST notes must scrub unreadable createdBy*!
        $allNotes = $recordService->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())->getCollection();
        $foundNoteByB = null;
        foreach ($allNotes as $item) {
            if ($item->getId() === $noteByB->getId()) {
                $foundNoteByB = $item;
                break;
            }
        }
        $this->assertNotNull($foundNoteByB);
        $this->assertFalse($foundNoteByB->has('createdById'), 'Wave #163 HIGH-4: Stream NoteAccessControl must scrub unreadable createdById on regular Post notes.');
        $this->assertFalse($foundNoteByB->has('createdByName'), 'Wave #163 HIGH-4: Stream NoteAccessControl must scrub unreadable createdByName on regular Post notes.');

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

        // 3b. Wave #158 Defect 1: Own Case CreateRelated Meeting note (relatedId!=null) -> MUST BE PRESERVED!
        $ownCaseMeetingNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $ownCaseMeetingNote->set([
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $ownCase->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $account->getId(),
            'relatedType' => Meeting::ENTITY_TYPE,
            'relatedId' => $meeting->getId(),
        ]);
        $em->saveEntity($ownCaseMeetingNote);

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
        $this->assertContains(
            $ownCaseMeetingNote->getId(),
            $ids,
            'Wave #158 Defect 1: Viewer own Case related Meeting note must remain visible on super-parent Account stream.'
        );
        $this->assertContains($directAccountMeetingNote->getId(), $ids, 'Direct Account related Meeting note must remain visible.');
        $this->assertNotContains($otherCasePost->getId(), $ids, 'Other owner Case super-parent post must be hidden when Case STREAM=own.');
        $this->assertNotContains($otherCaseMeetingNote->getId(), $ids, 'Other owner Case related Meeting note must not bypass Case STREAM=own on super-parent Account stream.');
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWave158CheckAccessReadVsStreamPortalDedupeAndFindAttachmentsAcl(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Att Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Att Team B']);

        // 1. User with Account READ=own, STREAM=all MUST get Forbidden on another user's Account stream!
        $readOwnStreamAll = $this->createUser([
            'userName' => 'read_own_stream_all',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $otherUser = $this->createUser([
            'userName' => 'other_team_att_author',
            'teamsIds' => [$teamB->getId()],
        ], []);

        $otherAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Other Owner Account',
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::SILENT => true]);

        $this->authenticate('read_own_stream_all');
        $svc = $this->getInjectableFactory()->create(RecordService::class);

        $threwFind = false;
        try {
            $svc->find(Account::ENTITY_TYPE, $otherAccount->getId(), SearchParams::create());
        } catch (Forbidden) {
            $threwFind = true;
        }
        $this->assertTrue($threwFind, 'QA #156 HIGH-2: RecordService::find() must require ACTION_READ in addition to ACTION_STREAM.');

        // 2. findAttachments() must exclude EmailReceived attachments when Email.attachments is READ-forbidden
        //    and scrub unreadable other-team createdById/createdByName on Post attachments!
        $attViewer = $this->createUser([
            'userName' => 'att_acl_viewer',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    'attachments' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        $sharedAccount = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Attachments Account'], [SaveOption::SILENT => true]);
        $email = $em->createEntity(Email::ENTITY_TYPE, ['name' => 'Secret Attachment Email'], [SaveOption::SILENT => true]);

        $postNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $sharedAccount->getId(),
            'post' => 'Post with attachment',
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId(), SaveOption::SILENT => true]);

        $postAttachment = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'public-post.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $postNote->getId(),
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId(), SaveOption::SILENT => true]);

        $emailNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $sharedAccount->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $email->getId(),
            'data' => (object) ['emailId' => $email->getId()],
        ], [SaveOption::SILENT => true]);

        $emailAttachment = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'secret-email.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $emailNote->getId(),
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId(), SaveOption::SILENT => true]);

        $this->authenticate('att_acl_viewer');
        $attSvc = $this->getInjectableFactory()->create(RecordService::class);
        $attResult = $attSvc->findAttachments($sharedAccount, SearchParams::create());
        $attList = [...$attResult->getCollection()];
        $attIds = array_map(static fn (Attachment $a): string => $a->getId(), $attList);

        $this->assertContains($postAttachment->getId(), $attIds, 'Post attachment must remain visible.');
        $this->assertNotContains($emailAttachment->getId(), $attIds, 'QA #156 MEDIUM-2: Email attachment must be hidden when Email.attachments is READ-forbidden.');
        $this->assertCount(1, $attList);
        $this->assertFalse($attList[0]->has('createdById'), 'findAttachments() must scrub unreadable other-team createdById.');
        $this->assertFalse($attList[0]->has('createdByName'), 'findAttachments() must scrub unreadable other-team createdByName.');

        // 3. Portal stream with multi-user Email note MUST NOT return duplicate rows (Defect 3)!
        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Dedupe Portal']);
        $portalUser = $this->createUser([
            'userName' => 'portal_dedupe_user',
            'portalsIds' => [$portal->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ], isPortal: true);

        $portalCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Portal Dedupe Case',
        ], [SaveOption::CREATED_BY_ID => $portalUser->getId(), SaveOption::SILENT => true]);

        $portalEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Multi-User Email',
            'usersIds' => [$portalUser->getId(), $otherUser->getId()],
        ], [SaveOption::SILENT => true]);

        $multiUserEmailNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $multiUserEmailNote->set([
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $portalCase->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $portalEmail->getId(),
            'usersIds' => [$portalUser->getId(), $otherUser->getId()],
            'data' => (object) ['emailId' => $portalEmail->getId()],
        ]);
        $em->saveEntity($multiUserEmailNote);

        // Legacy EmailReceived without relatedId under Email READ=own -> MUST be blocked for Portal!
        $legacyPortalEmailNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $legacyPortalEmailNote->set([
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $portalCase->getId(),
            'post' => 'Legacy orphan email body',
        ]);
        $em->saveEntity($legacyPortalEmailNote);

        $this->auth(userName: 'portal_dedupe_user', portalId: $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($portalApp);

        $portalRecSvc = $this->getInjectableFactory()->create(RecordService::class);
        $portalRes = $portalRecSvc->find(CaseObj::ENTITY_TYPE, $portalCase->getId(), SearchParams::create());
        $portalIds = array_map(static fn (Note $n): string => $n->getId(), [...$portalRes->getCollection()]);

        $this->assertSame(
            [$multiUserEmailNote->getId()],
            $portalIds,
            'Defect 2 & 3: Portal stream must return multi-user Email note exactly once (no LEFT JOIN duplicates) and exclude legacy Email note without relatedId.'
        );
        $this->assertSame(1, $portalRes->getTotal());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWave162FindAttachmentsLiveEmailAclWhitelistAndOwnEmailSentAuthor(): void
    {
        $em = $this->getEntityManager();

        $viewer = $this->createUser([
            'userName' => 'wave162_att_viewer',
            'firstName' => 'Alice',
            'lastName' => 'Viewer',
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
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $other = $this->createUser([
            'userName' => 'wave162_att_other',
            'firstName' => 'Bob',
            'lastName' => 'Other',
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Wave162 Attachment Corp']);

        // 1. Own readable EmailSent -> attachment must be visible AND preserve own author under Email READ=own.
        $ownEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Own Sent Email',
            'usersIds' => [$viewer->getId()],
        ], [SaveOption::CREATED_BY_ID => $viewer->getId(), SaveOption::SILENT => true]);

        $ownEmailNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_SENT,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $ownEmail->getId(),
            'usersIds' => [$viewer->getId()],
            'data' => (object) ['emailId' => $ownEmail->getId()],
        ], [SaveOption::CREATED_BY_ID => $viewer->getId(), SaveOption::SILENT => true]);

        $ownEmailAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'own-sent.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $ownEmailNote->getId(),
        ], [SaveOption::CREATED_BY_ID => $viewer->getId(), SaveOption::SILENT => true]);

        // 2. Soft-deleted Email whose note_user still references $viewer -> MUST be hidden AND download denied!
        $deletedEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Soon Deleted Email',
            'usersIds' => [$viewer->getId()],
        ], [SaveOption::CREATED_BY_ID => $viewer->getId(), SaveOption::SILENT => true]);

        $deletedEmailNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $deletedEmail->getId(),
            'usersIds' => [$viewer->getId()],
            'data' => (object) ['emailId' => $deletedEmail->getId()],
        ], [SaveOption::SILENT => true]);

        $deletedEmailAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'deleted-email.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $deletedEmailNote->getId(),
        ], [SaveOption::CREATED_BY_ID => $other->getId(), SaveOption::SILENT => true]);

        $em->removeEntity($deletedEmail, [SaveOption::SILENT => true]);

        // 3. Stale note_user snapshot pointing to an Email whose access was revoked from $viewer -> MUST be hidden AND download denied!
        $revokedEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Revoked Email',
            'usersIds' => [$other->getId()],
        ], [SaveOption::CREATED_BY_ID => $other->getId(), SaveOption::SILENT => true]);

        $staleEmailNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $revokedEmail->getId(),
            'usersIds' => [$viewer->getId()],
            'data' => (object) ['emailId' => $revokedEmail->getId()],
        ], [SaveOption::SILENT => true]);

        $staleEmailAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'stale-acl-email.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $staleEmailNote->getId(),
        ], [SaveOption::CREATED_BY_ID => $other->getId(), SaveOption::SILENT => true]);

        $this->authenticate('wave162_att_viewer');
        $service = $this->getInjectableFactory()->create(RecordService::class);
        $acl = $this->getApplication()->getContainer()->get('acl');

        $res = $service->findAttachments($account, SearchParams::create());
        $items = [...$res->getCollection()];
        $ids = array_map(static fn (Attachment $a): string => $a->getId(), $items);

        $this->assertSame(
            [$ownEmailAtt->getId()],
            $ids,
            'QA #158 HIGH-1: findAttachments() must exclude soft-deleted and stale-ACL Email attachments.'
        );
        $this->assertSame(1, $res->getTotal(), 'QA #158 HIGH-1: $total must exclude hidden Email attachments.');
        $this->assertSame(
            $viewer->getId(),
            $items[0]->get('createdById'),
            'QA #158 M3: own readable EmailSent attachment must retain createdById under Email READ=own.'
        );
        $this->assertNotEmpty(
            $items[0]->get('createdByName'),
            'QA #158 M3: own readable EmailSent attachment must retain createdByName under Email READ=own.'
        );

        // Filtering by own createdById must still find own readable EmailSent attachment under Email READ=own!
        $bySelf = $service->findAttachments(
            $account,
            SearchParams::fromRaw([
                'where' => [
                    ['type' => 'equals', 'attribute' => 'createdById', 'value' => $viewer->getId()],
                ],
            ])
        );
        $this->assertSame(
            [$ownEmailAtt->getId()],
            array_map(static fn (Attachment $a): string => $a->getId(), [...$bySelf->getCollection()]),
            'QA #158 M3: createdById filter under Email READ=own must still return own readable EmailSent attachment.'
        );

        // Attachment\AccessChecker direct read check must deny deleted & revoked Email attachments and allow own Email attachment!
        $this->assertTrue($acl->checkEntityRead($ownEmailAtt), 'Own readable Email note attachment must remain downloadable.');
        $this->assertFalse($acl->checkEntityRead($deletedEmailAtt), 'QA #158 HIGH-1: Soft-deleted Email note attachment download must be denied.');
        $this->assertFalse($acl->checkEntityRead($staleEmailAtt), 'QA #158 HIGH-1: Revoked-ACL Email note attachment download must be denied.');

        // QA #158 M2 + #162 Audit: internal Attachment columns & boolFilterList/primaryFilter MUST throw Forbidden!
        foreach ([
            SearchParams::fromRaw(['where' => [['type' => 'contains', 'attribute' => 'storageFilePath', 'value' => '/']]]),
            SearchParams::fromRaw(['where' => [['type' => 'equals', 'attribute' => 'role', 'value' => 'Attachment']]]),
            SearchParams::fromRaw(['orderBy' => 'storageFilePath']),
            SearchParams::fromRaw(['boolFilterList' => ['onlyMy']]),
            SearchParams::fromRaw(['primaryFilter' => 'orphan']),
        ] as $probe) {
            $threw = false;
            try {
                $service->findAttachments($account, $probe);
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, 'QA #158 M2: Non-whitelisted Attachment where/orderBy must throw Forbidden.');
        }
    }

    public function testWave165AuditIsUserFromTeamsOrderByCreatedByAndStaleChildCaseLeak(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity('Team', ['name' => 'Wave165 Team A']);
        $teamB = $em->createEntity('Team', ['name' => 'Wave165 Team B']);

        $viewer = $this->createUser(
            [
                'userName' => 'wave165_viewer',
                'teamsIds' => [$teamA->getId()],
            ],
            [
                'data' => [
                    'Account' => [
                        'read' => Table::LEVEL_ALL,
                        'stream' => Table::LEVEL_ALL,
                    ],
                    'Case' => [
                        'read' => Table::LEVEL_TEAM,
                        'stream' => Table::LEVEL_TEAM,
                    ],
                    'Team' => [
                        'read' => Table::LEVEL_TEAM,
                    ],
                    'User' => [
                        'read' => Table::LEVEL_TEAM,
                    ],
                ],
                'fieldData' => [],
            ]
        );

        $other = $this->createUser(
            [
                'userName' => 'wave165_other',
                'teamsIds' => [$teamB->getId()],
            ],
            [
                'data' => ['Account' => ['read' => Table::LEVEL_ALL, 'stream' => Table::LEVEL_ALL]],
                'fieldData' => [],
            ]
        );

        $account = $em->createEntity('Account', ['name' => 'Wave165 Account']);

        // Child Case initially in Team A (so NoteTeam records Team A), then reassigned to Team B!
        $case = $em->createEntity('Case', [
            'name' => 'Wave165 Secret Case',
            'accountId' => $account->getId(),
            'teamsIds' => [$teamA->getId()],
        ]);

        // 1. TYPE_POST note on child Case (relatedId IS NULL) with stale NoteTeam=Team A + attachment
        $childPostNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Secret post on reassigned child Case',
            'parentType' => 'Case',
            'parentId' => $case->getId(),
            'superParentType' => 'Account',
            'superParentId' => $account->getId(),
            'teamsIds' => [$teamA->getId()],
        ], [SaveOption::CREATED_BY_ID => $other->getId(), SaveOption::SILENT => true]);

        $childPostAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'secret-child-case.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $childPostNote->getId(),
        ], [SaveOption::CREATED_BY_ID => $other->getId(), SaveOption::SILENT => true]);

        // 2. Non-Email related note on Account pointing to Case (stale NoteTeam=Team A) + attachment
        $relatedCaseNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Related Case note with stale NoteTeam',
            'parentType' => 'Account',
            'parentId' => $account->getId(),
            'relatedType' => 'Case',
            'relatedId' => $case->getId(),
            'teamsIds' => [$teamA->getId()],
        ], [SaveOption::CREATED_BY_ID => $other->getId(), SaveOption::SILENT => true]);

        $relatedCaseAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'secret-related-case.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $relatedCaseNote->getId(),
        ], [SaveOption::CREATED_BY_ID => $other->getId(), SaveOption::SILENT => true]);

        // 3. Direct readable Post note on Account (positive control)
        $directNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Direct Account post',
            'parentType' => 'Account',
            'parentId' => $account->getId(),
        ], [SaveOption::CREATED_BY_ID => $viewer->getId(), SaveOption::SILENT => true]);

        $directAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'direct-account.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $directNote->getId(),
        ], [SaveOption::CREATED_BY_ID => $viewer->getId(), SaveOption::SILENT => true]);

        // Reassign Case from Team A -> Team B (leaving stale NoteTeam=Team A rows intact!)
        $case->set('teamsIds', [$teamB->getId()]);
        $em->saveEntity($case, [SaveOption::SILENT => true]);

        $this->authenticate('wave165_viewer');
        $service = $this->getInjectableFactory()->create(RecordService::class);

        // Audit #7: Both stale child Case TYPE_POST (relatedId IS NULL) and stale related Case note MUST be hidden!
        $streamIds = array_map(
            static fn (Note $n): string => $n->getId(),
            [...$service->find('Account', $account->getId(), SearchParams::create())->getCollection()]
        );
        $this->assertContains($directNote->getId(), $streamIds, 'Positive control: direct Account note must remain visible.');
        $this->assertNotContains($childPostNote->getId(), $streamIds, 'Audit #7: Reassigned child Case TYPE_POST note (relatedId IS NULL) must NOT leak via stale NoteTeam.');
        $this->assertNotContains($relatedCaseNote->getId(), $streamIds, 'Audit #7: Reassigned related Case note must NOT leak via stale NoteTeam.');

        $attRes = $service->findAttachments($account, SearchParams::create());
        $attIds = array_map(static fn (Attachment $a): string => $a->getId(), [...$attRes->getCollection()]);
        $this->assertSame([$directAtt->getId()], $attIds, 'Audit #7: findAttachments() must exclude reassigned child/related Case attachments despite stale NoteTeam.');
        $this->assertSame(1, $attRes->getTotal());

        // Audit #1: isUserFromTeams with unreadable Team B MUST throw Forbidden, and numeric [0] MUST be rejected (BadRequest/Forbidden).
        $threwTeamB = false;
        try {
            $service->find('Account', $account->getId(), SearchParams::fromRaw([
                'where' => [['type' => 'isUserFromTeams', 'attribute' => 'createdBy', 'value' => [$teamB->getId()]]],
            ]));
        } catch (Forbidden) {
            $threwTeamB = true;
        }
        $this->assertTrue($threwTeamB, 'Audit #1: isUserFromTeams(unreadable Team B) MUST throw Forbidden.');

        $threwNumeric = false;
        try {
            $service->find('Account', $account->getId(), SearchParams::fromRaw([
                'where' => [['type' => 'isUserFromTeams', 'attribute' => 'createdBy', 'value' => [0]]],
            ]));
        } catch (Forbidden|\Espo\Core\Exceptions\BadRequest) {
            $threwNumeric = true;
        }
        $this->assertTrue($threwNumeric, 'Audit #1: isUserFromTeams(numeric [0]) MUST be rejected.');

        $teamARes = $service->find('Account', $account->getId(), SearchParams::fromRaw([
            'where' => [['type' => 'isUserFromTeams', 'attribute' => 'createdBy', 'value' => [$teamA->getId()]]],
        ]));
        $this->assertContains(
            $directNote->getId(),
            array_map(static fn (Note $n): string => $n->getId(), [...$teamARes->getCollection()]),
            'Audit #1 positive control: isUserFromTeams(readable Team A) must return viewer note.'
        );

        // Audit #2: findAttachments() orderBy=createdById under User READ=team MUST throw Forbidden!
        $threwOrder = false;
        try {
            $service->findAttachments($account, SearchParams::fromRaw(['orderBy' => 'createdById']));
        } catch (Forbidden) {
            $threwOrder = true;
        }
        $this->assertTrue($threwOrder, 'Audit #2: findAttachments orderBy=createdById under User READ=team MUST throw Forbidden.');
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWave169PortalAttachmentAcl404Vs403UserStreamPostsBypassAndNonSuperAdminOrderBy(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity('Team', ['name' => 'W169 Team A']);
        $teamB = $em->createEntity('Team', ['name' => 'W169 Team B']);

        // Regular non-SuperAdmin user with Account READ=all/STREAM=all, User READ=all, Case READ=team, Lead READ=no!
        $regUser = $this->createUser(
            [
                'userName' => 'wave169_reg_user',
                'teamsIds' => [$teamA->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    Account::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                    User::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                    ],
                    \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                        Table::ACTION_STREAM => Table::LEVEL_TEAM,
                    ],
                    \Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_STREAM => Table::LEVEL_NO,
                    ],
                ],
                'auditPermission' => Table::LEVEL_YES,
            ]
        );

        // Portal fixtures: Portal user with Account READ=account/STREAM=account, Email READ=own!
        $portalAccount = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'W169 Portal Account']);
        $portalContact = $em->createEntity(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, [
            'lastName' => 'W169 Portal Contact',
            'accountId' => $portalAccount->getId(),
        ]);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'W169 Portal',
            'isActive' => true,
        ]);
        $portalUser = $this->createUser(
            [
                'userName' => 'wave169_portal_user',
                'contactId' => $portalContact->getId(),
                'accountsIds' => [$portalAccount->getId()],
                'portalsIds' => [$portal->getId()],
            ],
            [
                'data' => [
                    Account::ENTITY_TYPE => [
                        Table::ACTION_READ => 'account',
                        Table::ACTION_STREAM => 'account',
                    ],
                    Email::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_OWN,
                    ],
                ],
            ],
            isPortal: true
        );

        // Create a secret Email (NOT owned by portalUser) + Email Note on portalAccount + Attachment on that Note!
        $secretEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'W169 Secret Email',
            'assignedUserId' => $regUser->getId(),
        ], [SaveOption::SILENT => true]);
        $secretEmailNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $portalAccount->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $secretEmail->getId(),
            'isInternal' => false,
            'data' => (object) ['emailId' => $secretEmail->getId(), 'emailName' => 'W169 Secret Email'],
        ], [SaveOption::SILENT => true]);
        // Stale NoteUser row linking portalUser to secretEmailNote!
        $em->getRDBRepositoryByClass(Note::class)->getRelation($secretEmailNote, 'users')->relate($portalUser);
        $secretEmailAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'secret-portal-email.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $secretEmailNote->getId(),
        ], [SaveOption::CREATED_BY_ID => $portalUser->getId(), SaveOption::SILENT => true]);

        // Subscribe portalUser to portalAccount stream for UserRecordService test!
        $em->createEntity(\Espo\Entities\StreamSubscription::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'entityId' => $portalAccount->getId(),
            'userId' => $portalUser->getId(),
        ], [SaveOption::SILENT => true]);

        // Also create a Case in Team B with a TYPE_POST note attached to portalAccount (having relatedType=Case) and subscribe regUser to portalAccount!
        $secretCase = $em->createEntity(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, [
            'name' => 'W169 Secret Team B Case',
            'teamsIds' => [$teamB->getId()],
        ], [SaveOption::SILENT => true]);
        $postsBypassNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $portalAccount->getId(),
            'relatedType' => \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE,
            'relatedId' => $secretCase->getId(),
            'post' => 'Team B restricted related post',
        ], [SaveOption::SILENT => true]);
        $em->createEntity(\Espo\Entities\StreamSubscription::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'entityId' => $portalAccount->getId(),
            'userId' => $regUser->getId(),
        ], [SaveOption::SILENT => true]);

        // 1. Regular non-SuperAdmin tests (QA #162 M2, QA #165 HIGH-1, QA #165 HIGH-3):
        $this->authenticate('wave169_reg_user');
        $streamSvc = $this->getInjectableFactory()->create(RecordService::class);
        $userStreamSvc = $this->getInjectableFactory()->create(UserRecordService::class);

        // QA #162 M2: nonexistent Lead (READ=no) MUST throw Forbidden (NOT NotFound)!
        $threwNoScopeForbidden = false;
        try {
            $streamSvc->find(\Espo\Modules\Crm\Entities\Lead::ENTITY_TYPE, 'nonexistent-lead-999', SearchParams::create());
        } catch (Forbidden) {
            $threwNoScopeForbidden = true;
        }
        $this->assertTrue($threwNoScopeForbidden, 'QA #162 M2: Stream find() on READ=no scope with nonexistent ID MUST throw Forbidden (not NotFound).');

        // QA #162 M2: findUpdates(User, nonexistent) for non-admin MUST throw Forbidden (NOT NotFound)!
        $threwUpdatesUserForbidden = false;
        try {
            $streamSvc->findUpdates(User::ENTITY_TYPE, 'nonexistent-user-999', SearchParams::create());
        } catch (Forbidden) {
            $threwUpdatesUserForbidden = true;
        }
        $this->assertTrue($threwUpdatesUserForbidden, 'QA #162 M2: Stream findUpdates(User, nonexistent) for non-admin MUST throw Forbidden.');

        // QA #165 HIGH-1: Non-SuperAdmin with User READ=all MUST still be rejected on findAttachments orderBy=createdByName!
        $threwNonSuperOrderBy = false;
        try {
            $streamSvc->findAttachments($portalAccount, SearchParams::fromRaw(['orderBy' => 'createdByName']));
        } catch (Forbidden) {
            $threwNonSuperOrderBy = true;
        }
        $this->assertTrue($threwNonSuperOrderBy, 'QA #165 HIGH-1: Non-SuperAdmin with User READ=all MUST throw Forbidden on findAttachments orderBy=createdByName.');

        // QA #165 HIGH-3: UserRecordService with primaryFilter=posts MUST NOT bypass buildAccessQueries() for restricted relatedType!
        $postsIds = array_map(
            static fn (Note $n): string => $n->getId(),
            [...$userStreamSvc->find($regUser->getId(), SearchParams::create()->withPrimaryFilter('posts'))->getCollection()]
        );
        $this->assertNotContains(
            $postsBypassNote->getId(),
            $postsIds,
            'QA #165 HIGH-3: UserRecordService primaryFilter=posts MUST NOT leak restricted Team B related Case note.'
        );

        // 2. Portal tests (QA #162 HIGH-1 / BUG-41 & QA #165 HIGH-2):
        $this->auth(userName: 'wave169_portal_user', portalId: $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $portalAcl = $portalApp->getContainer()->getByClass(\Espo\Core\Acl::class);
        $reloadedAtt = $em->getEntityById(Attachment::ENTITY_TYPE, $secretEmailAtt->getId());
        $this->assertNotNull($reloadedAtt);
        $this->assertFalse(
            $portalAcl->checkEntityRead($reloadedAtt),
            'QA #162 HIGH-1 / BUG-41: Portal Attachment AccessChecker MUST deny downloading attachment of unreadable Email Note even if creator matches.'
        );

        $portalUserStreamSvc = $portalApp->getContainer()->getByClass(\Espo\Core\InjectableFactory::class)->create(UserRecordService::class);
        $portalStreamIds = array_map(
            static fn (Note $n): string => $n->getId(),
            [...$portalUserStreamSvc->find($portalUser->getId(), SearchParams::create())->getCollection()]
        );
        $this->assertNotContains(
            $secretEmailNote->getId(),
            $portalStreamIds,
            'QA #165 HIGH-2: Portal UserRecordService must NOT leak unreadable Email note via stale NoteUser.'
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWave170HybridEmailRelatedAclDataEmailIdAttachmentsPortalTargetUsersAndNoteEditDelete(): void
    {
        $em = $this->getEntityManager();
        $otherUser = $this->createUser('wave170_stream_other');
        $portal = $em->createEntity(\Espo\Entities\Portal::ENTITY_TYPE, ['name' => 'W170 Portal']);

        $regUser = $this->createUser('wave170_stream_reg', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $portalUser = $this->createUser(
            [
                'userName' => 'wave170_stream_portal',
                'portalsIds' => [$portal->getId()],
            ],
            [
                'data' => [
                    Account::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                ],
            ],
            isPortal: true
        );

        $ownAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'W170 Stream Own Acc',
            'assignedUserId' => $regUser->getId(),
        ], [SaveOption::SILENT => true]);
        $otherAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'W170 Stream Other Acc',
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::SILENT => true]);

        $ownEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'W170 Stream Own Email',
            'assignedUserId' => $regUser->getId(),
        ], [SaveOption::SILENT => true]);
        $secretEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'W170 Stream Secret Email',
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::SILENT => true]);
        $secretCase = $em->createEntity(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, [
            'name' => 'W170 Stream Secret Case',
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::SILENT => true]);

        // Defect 1: Hybrid Note with readable data->emailId AND forbidden non-Email relatedType=Case!
        $hybridNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $ownAcc->getId(),
            'relatedType' => \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE,
            'relatedId' => $secretCase->getId(),
            'data' => (object) ['emailId' => $ownEmail->getId()],
        ], [SaveOption::SILENT => true]);
        $hybridAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'hybrid-secret.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $hybridNote->getId(),
        ], [SaveOption::SILENT => true]);

        // Defect 2: Post note with data->emailId pointing to FORBIDDEN Email + Attachment on ownAcc!
        $postDataEmailNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $ownAcc->getId(),
            'data' => (object) ['emailId' => $secretEmail->getId()],
        ], [SaveOption::SILENT => true]);
        $postDataEmailAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'data-email-secret.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $postDataEmailNote->getId(),
        ], [SaveOption::SILENT => true]);

        // Positive control: Plain Post note mentioning 'emailId' in text + Attachment on ownAcc -> MUST remain visible!
        $plainPostNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $ownAcc->getId(),
            'data' => (object) ['comment' => 'check emailId field'],
        ], [SaveOption::SILENT => true]);
        $plainPostAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'plain-visible.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $plainPostNote->getId(),
        ], [SaveOption::SILENT => true]);

        // QA #169 M5: Note created by regUser on otherAcc (READ=all, STREAM=own -> regUser cannot stream otherAcc!)
        $revokedParentNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $otherAcc->getId(),
            'post' => 'Own note on non-streamable account',
        ], [SaveOption::CREATED_BY_ID => $regUser->getId(), SaveOption::SILENT => true]);

        // Defect 3 / QA #169 HIGH-2: Parentless TARGET_USERS Post note linked to portalUser in Note.users + Attachment!
        $targetUsersNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_USERS,
            'post' => 'Internal targeted user post',
            'isInternal' => false,
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId(), SaveOption::SILENT => true]);
        $em->getRDBRepositoryByClass(Note::class)->getRelation($targetUsersNote, 'users')->relate($portalUser);
        $targetUsersAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'target-users-portal-leak.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $targetUsersNote->getId(),
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId(), SaveOption::SILENT => true]);

        // 1. CRM regular user checks (run BEFORE Portal auth!):
        $this->authenticate('wave170_stream_reg');
        $crmAcl = $this->getContainer()->getByClass(\Espo\Core\Acl::class);
        $streamSvc = $this->getInjectableFactory()->create(RecordService::class);

        $reloadedHybridNote = $em->getEntityById(Note::ENTITY_TYPE, $hybridNote->getId());
        $reloadedHybridAtt = $em->getEntityById(Attachment::ENTITY_TYPE, $hybridAtt->getId());
        $this->assertNotNull($reloadedHybridNote);
        $this->assertNotNull($reloadedHybridAtt);
        $this->assertFalse($crmAcl->checkEntityRead($reloadedHybridNote), 'Defect 1: CRM Note AccessChecker must deny hybrid email+forbidden-Case note.');
        $this->assertFalse($crmAcl->checkEntityRead($reloadedHybridAtt), 'Defect 1: CRM Attachment AccessChecker must deny attachment on hybrid note.');

        $attList = [...$streamSvc->findAttachments($ownAcc, SearchParams::create())->getCollection()];
        $attIds = array_map(static fn (Attachment $a): string => $a->getId(), $attList);
        $this->assertNotContains($postDataEmailAtt->getId(), $attIds, 'Defect 2: findAttachments() must exclude Post note attachment carrying forbidden data->emailId.');
        $this->assertContains($plainPostAtt->getId(), $attIds, 'Defect 2 positive control: Plain Post note mentioning emailId in non-emailId data must NOT be dropped.');

        $reloadedRevokedNote = $em->getEntityById(Note::ENTITY_TYPE, $revokedParentNote->getId());
        $this->assertNotNull($reloadedRevokedNote);
        $this->assertFalse($crmAcl->checkEntityEdit($reloadedRevokedNote), 'QA #169 M5: Cannot edit own Note when parent STREAM is denied.');
        $this->assertFalse($crmAcl->checkEntityDelete($reloadedRevokedNote), 'QA #169 M5: Cannot delete own Note when parent STREAM is denied.');

        // 2. Portal user checks (Defect 3 / QA #169 HIGH-2):
        $this->auth(userName: 'wave170_stream_portal', portalId: $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $portalAcl = $portalApp->getContainer()->getByClass(\Espo\Core\Acl::class);

        $reloadedTargetUsersNote = $em->getEntityById(Note::ENTITY_TYPE, $targetUsersNote->getId());
        $reloadedTargetUsersAtt = $em->getEntityById(Attachment::ENTITY_TYPE, $targetUsersAtt->getId());
        $this->assertNotNull($reloadedTargetUsersNote);
        $this->assertNotNull($reloadedTargetUsersAtt);
        $this->assertFalse($portalAcl->checkEntityRead($reloadedTargetUsersNote), 'Portal Note AccessChecker denies parentless TARGET_USERS post.');
        $this->assertFalse(
            $portalAcl->checkEntityRead($reloadedTargetUsersAtt),
            'Defect 3 / QA #169 HIGH-2: Portal Attachment AccessChecker must also deny parentless TARGET_USERS post attachment.'
        );
    }

    /**
     * Wave #172: Real MariaDB integration verification for all 4 strict audit findings (#163-#170):
     * - Defect 1: findAttachments() under Email READ=no excludes Post notes carrying data->emailId while keeping plain Post notes mentioning 'emailId'.
     * - Defect 3A/3B: Stream\RecordService::find()/getPinned() and same-user UserRecordService::find() exclude unreadable/soft-deleted data->emailId Post notes with exact count/backfill.
     * - Defect 4: CRM & Portal Note/Attachment AccessCheckers wired via AccessCheckerFactory fail closed on physically hard-deleted mandatory-filter Case related records.
     */
    public function testWave172FindAttachmentsEmailNoRecordStreamSameUserStreamAndMandatoryHardDelete(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(\Espo\Entities\Portal::ENTITY_TYPE, [
            'name' => 'W172 Stream Portal',
            'isActive' => true,
        ], [SaveOption::SILENT => true]);

        $otherUser = $this->createUser(['userName' => 'wave172_other'], []);

        $emailNoUser = $this->createUser([
            'userName' => 'wave172_email_no',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => false,
            ],
        ]);

        $emailOwnUser = $this->createUser([
            'userName' => 'wave172_email_own',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $portalUser = $this->createUser(
            [
                'userName' => 'wave172_portal_user',
                'portalsIds' => [$portal->getId()],
            ],
            [
                'data' => [
                    Account::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                    \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                ],
            ],
            isPortal: true
        );

        $acc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'W172 Shared Account',
            'assignedUserId' => $emailOwnUser->getId(),
        ], [SaveOption::SILENT => true]);

        // Subscribe emailOwnUser to $acc so same-user UserRecordService::find() picks up its stream notes.
        $em->createEntity(\Espo\Entities\StreamSubscription::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'entityId' => $acc->getId(),
            'userId' => $emailOwnUser->getId(),
        ], [SaveOption::SILENT => true]);

        $ownEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'W172 Own Email',
            'assignedUserId' => $emailOwnUser->getId(),
        ], [SaveOption::SILENT => true]);

        $secretEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'W172 Secret Email',
            'assignedUserId' => $otherUser->getId(),
        ], [SaveOption::SILENT => true]);

        $deletedEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'W172 Soft Deleted Email',
            'assignedUserId' => $emailOwnUser->getId(),
        ], [SaveOption::SILENT => true]);
        $em->removeEntity($deletedEmail, [SaveOption::SILENT => true]);

        // 1. Post note with forbidden data->emailId (pinned + attached)
        $secretDataNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc->getId(),
            'isPinned' => true,
            'data' => (object) ['emailId' => $secretEmail->getId()],
        ], [SaveOption::SILENT => true]);
        $secretDataAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'w172-secret-data.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $secretDataNote->getId(),
        ], [SaveOption::SILENT => true]);

        // 1b. R1 Blocker #1 SQL 3VL regression: Post note with relatedType=NULL, relatedId=$secretEmail,
        //     and matching data->emailId=$secretEmail must NOT escape NOT(safeAlreadyVerifiedGuard) via UNKNOWN!
        $nullRelTypeDataNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc->getId(),
            'relatedType' => null,
            'relatedId' => $secretEmail->getId(),
            'isPinned' => true,
            'data' => (object) ['emailId' => $secretEmail->getId()],
        ], [SaveOption::SILENT => true]);

        // 2. Post note with soft-deleted data->emailId (pinned)
        $deletedDataNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc->getId(),
            'isPinned' => true,
            'data' => (object) ['emailId' => $deletedEmail->getId()],
        ], [SaveOption::SILENT => true]);

        // 3. Post note with readable own data->emailId
        $ownDataNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc->getId(),
            'isPinned' => true,
            'data' => (object) ['emailId' => $ownEmail->getId()],
        ], [SaveOption::SILENT => true]);

        // 4. Plain Post note merely mentioning 'emailId' in comment (pinned + attached)
        $plainMentionNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc->getId(),
            'isPinned' => true,
            'data' => (object) ['comment' => 'check emailId field'],
        ], [SaveOption::SILENT => true]);
        $plainMentionAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'w172-plain-mention.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $plainMentionNote->getId(),
        ], [SaveOption::SILENT => true]);

        // 5. Hard-deleted Case (mandatory-filter scope) & hard-deleted Account (non-mandatory scope)
        $tempCase = $em->createEntity(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE, [
            'name' => 'W172 Hard Deleted Case',
        ], [SaveOption::SILENT => true]);
        $hardDeletedCaseId = $tempCase->getId();
        $em->getRDBRepository(\Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE)->deleteFromDb($hardDeletedCaseId);

        $tempAcc = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'W172 Hard Deleted Account',
        ], [SaveOption::SILENT => true]);
        $hardDeletedAccId = $tempAcc->getId();
        $em->getRDBRepository(Account::ENTITY_TYPE)->deleteFromDb($hardDeletedAccId);

        $hardDeletedCaseNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc->getId(),
            'relatedType' => \Espo\Modules\Crm\Entities\CaseObj::ENTITY_TYPE,
            'relatedId' => $hardDeletedCaseId,
            'isInternal' => false,
        ], [SaveOption::SILENT => true]);
        $hardDeletedCaseAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'w172-hd-case.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $hardDeletedCaseNote->getId(),
        ], [SaveOption::SILENT => true]);

        $hardDeletedAccNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc->getId(),
            'relatedType' => Account::ENTITY_TYPE,
            'relatedId' => $hardDeletedAccId,
            'isInternal' => false,
        ], [SaveOption::SILENT => true]);
        $hardDeletedAccAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'w172-hd-acc.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $hardDeletedAccNote->getId(),
        ], [SaveOption::SILENT => true]);

        // --- Check A: Email READ=no CRM user (Defect 1 + Defect 4 CRM) ---
        $this->authenticate('wave172_email_no');
        $streamSvcNo = $this->getInjectableFactory()->create(RecordService::class);
        $attColNo = $streamSvcNo->findAttachments($acc, SearchParams::create());
        $attIdsNo = array_map(static fn (Attachment $a): string => $a->getId(), [...$attColNo->getCollection()]);
        $this->assertNotContains(
            $secretDataAtt->getId(),
            $attIdsNo,
            'Wave #172 Defect 1: Email READ=no must NOT receive attachment from Post note carrying data->emailId.'
        );
        $this->assertContains(
            $plainMentionAtt->getId(),
            $attIdsNo,
            'Wave #172 Defect 1 positive control: plain Post note mentioning emailId in comment must keep its attachment.'
        );

        $crmAclNo = $this->getContainer()->getByClass(\Espo\Core\Acl::class);
        $reloadedHdCaseNote = $em->getEntityById(Note::ENTITY_TYPE, $hardDeletedCaseNote->getId());
        $reloadedHdCaseAtt = $em->getEntityById(Attachment::ENTITY_TYPE, $hardDeletedCaseAtt->getId());
        $reloadedHdAccNote = $em->getEntityById(Note::ENTITY_TYPE, $hardDeletedAccNote->getId());
        $reloadedHdAccAtt = $em->getEntityById(Attachment::ENTITY_TYPE, $hardDeletedAccAtt->getId());
        $this->assertNotNull($reloadedHdCaseNote);
        $this->assertNotNull($reloadedHdCaseAtt);
        $this->assertNotNull($reloadedHdAccNote);
        $this->assertNotNull($reloadedHdAccAtt);
        $this->assertFalse($crmAclNo->checkEntityRead($reloadedHdCaseNote), 'Wave #172 Defect 4: CRM Note ACL fails closed on hard-deleted mandatory-filter Case.');
        $this->assertFalse($crmAclNo->checkEntityRead($reloadedHdCaseAtt), 'Wave #172 Defect 4: CRM Attachment ACL fails closed on hard-deleted mandatory-filter Case.');
        $this->assertTrue($crmAclNo->checkEntityRead($reloadedHdAccNote), 'Wave #172 Defect 4 positive control: CRM Note ACL allows hard-deleted non-mandatory Account when READ=all.');
        $this->assertTrue($crmAclNo->checkEntityRead($reloadedHdAccAtt), 'Wave #172 Defect 4 positive control: CRM Attachment ACL allows hard-deleted non-mandatory Account when READ=all.');

        // --- Check B: Email READ=own CRM user (Defect 3A & 3B) ---
        $this->authenticate('wave172_email_own');
        $streamSvcOwn = $this->getInjectableFactory()->create(RecordService::class);
        $findRes = $streamSvcOwn->find(Account::ENTITY_TYPE, $acc->getId(), SearchParams::create()->withMaxSize(20));
        $findIds = array_map(static fn (Note $n): string => $n->getId(), [...$findRes->getCollection()]);
        $this->assertNotContains($secretDataNote->getId(), $findIds, 'Wave #172 Defect 3A: Stream::find() must exclude forbidden data->emailId Post note.');
        $this->assertNotContains($nullRelTypeDataNote->getId(), $findIds, 'Wave #172 R1 Blocker #1: Stream::find() must exclude relatedType=NULL + matching relatedId/data->emailId Post note (no SQL 3VL UNKNOWN bypass).');
        $this->assertNotContains($deletedDataNote->getId(), $findIds, 'Wave #172 Defect 3A: Stream::find() must exclude soft-deleted data->emailId Post note.');
        $this->assertContains($ownDataNote->getId(), $findIds, 'Wave #172 Defect 3A positive control: readable data->emailId Post note preserved.');
        $this->assertContains($plainMentionNote->getId(), $findIds, 'Wave #172 Defect 3A positive control: plain Post note mentioning emailId preserved.');
        $this->assertSame(count($findIds), $findRes->getTotal(), 'Wave #172 Defect 3A: Stream::find() total must match filtered count without existence oracle.');

        $pinnedIds = array_map(static fn (Note $n): string => $n->getId(), [...$streamSvcOwn->getPinned(Account::ENTITY_TYPE, $acc->getId())]);
        $this->assertNotContains($secretDataNote->getId(), $pinnedIds, 'Wave #172 Defect 3A: getPinned() must exclude forbidden data->emailId Post note.');
        $this->assertNotContains($nullRelTypeDataNote->getId(), $pinnedIds, 'Wave #172 R1 Blocker #1: getPinned() must exclude relatedType=NULL + matching relatedId/data->emailId Post note.');
        $this->assertNotContains($deletedDataNote->getId(), $pinnedIds, 'Wave #172 Defect 3A: getPinned() must exclude soft-deleted data->emailId Post note.');
        $this->assertContains($ownDataNote->getId(), $pinnedIds, 'Wave #172 Defect 3A positive control: getPinned() preserves readable data->emailId Post note.');
        $this->assertContains($plainMentionNote->getId(), $pinnedIds, 'Wave #172 Defect 3A positive control: getPinned() preserves plain Post note.');

        $userStreamSvc = $this->getInjectableFactory()->create(\Espo\Tools\Stream\UserRecordService::class);
        $selfStreamRes = $userStreamSvc->find($emailOwnUser->getId(), SearchParams::create()->withMaxSize(20));
        $selfStreamIds = array_map(static fn (Note $n): string => $n->getId(), [...$selfStreamRes->getCollection()]);
        $this->assertNotContains($secretDataNote->getId(), $selfStreamIds, 'Wave #172 Defect 3B: Same-user UserRecordService::find() must exclude forbidden data->emailId Post note.');
        $this->assertNotContains($deletedDataNote->getId(), $selfStreamIds, 'Wave #172 Defect 3B: Same-user UserRecordService::find() must exclude soft-deleted data->emailId Post note.');
        $this->assertContains($ownDataNote->getId(), $selfStreamIds, 'Wave #172 Defect 3B positive control: Same-user UserRecordService::find() preserves readable data->emailId Post note.');
        $this->assertContains($plainMentionNote->getId(), $selfStreamIds, 'Wave #172 Defect 3B positive control: Same-user UserRecordService::find() preserves plain Post note.');

        // --- Check C: Portal user (Defect 4 Portal — run last after CRM auth!) ---
        $this->auth(userName: 'wave172_portal_user', portalId: $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $portalAcl = $portalApp->getContainer()->getByClass(\Espo\Core\Acl::class);
        $this->assertFalse($portalAcl->checkEntityRead($reloadedHdCaseNote), 'Wave #172 Defect 4: Portal Note ACL fails closed on hard-deleted mandatory-filter Case.');
        $this->assertFalse($portalAcl->checkEntityRead($reloadedHdCaseAtt), 'Wave #172 Defect 4: Portal Attachment ACL fails closed on hard-deleted mandatory-filter Case.');
        $this->assertTrue($portalAcl->checkEntityRead($reloadedHdAccNote), 'Wave #172 Defect 4 positive control: Portal Note ACL allows hard-deleted non-mandatory Account when READ=all.');
        $this->assertTrue($portalAcl->checkEntityRead($reloadedHdAccAtt), 'Wave #172 Defect 4 positive control: Portal Attachment ACL allows hard-deleted non-mandatory Account when READ=all.');
    }

    public function testWave174EmailReadAllSoftDeletedAndUpdateNoteAndDualLinkedAttachment(): void
    {
        $em = $this->getEntityManager();

        $this->createUser([
            'userName' => 'wave174_reader',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                \Espo\Modules\Crm\Entities\Document::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => false,
            ],
            'fieldData' => [
                Email::ENTITY_TYPE => ['from' => ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_NO]],
                \Espo\Modules\Crm\Entities\Document::ENTITY_TYPE => ['file' => ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_NO]],
            ],
        ]);

        $authorUser = $this->createUser([
            'userName' => 'wave174_author',
        ], []);

        $acc = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'W174 Account'], [SaveOption::SILENT => true]);
        $doc = $em->createEntity(\Espo\Modules\Crm\Entities\Document::ENTITY_TYPE, ['name' => 'W174 Doc'], [SaveOption::SILENT => true]);

        $deletedEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'W174 Deleted Email',
            'status' => Email::STATUS_ARCHIVED,
        ], [SaveOption::SILENT => true]);
        $em->removeEntity($deletedEmail, [SaveOption::SILENT => true]);

        $liveEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'W174 Live Email',
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'ceo@w174-secret.test',
        ], [SaveOption::SILENT => true]);

        // 1. Soft-deleted relatedType='Email' with data=NULL under Email READ=all (QA #172 HIGH-1)
        $deletedNullDataNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Linked to deleted email with NULL data',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $deletedEmail->getId(),
            'data' => null,
            'isInternal' => false,
        ], [SaveOption::SILENT => true]);

        // 2. TYPE_UPDATE with data->emailId + fromString + non-system createdById (Defect 3)
        $updateEmailNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_UPDATE,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acc->getId(),
            'data' => (object) [
                'fields' => ['name'],
                'emailId' => $liveEmail->getId(),
                'fromString' => 'ceo@w174-secret.test',
            ],
            'isInternal' => false,
        ], [SaveOption::SILENT => true, SaveOption::CREATED_BY_ID => $authorUser->getId()]);

        // 3. Dual-linked Attachment (parent=Email, related=Document, field='file', role=Attachment) (Defect 2)
        $dualAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'w174-dual.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'file',
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $liveEmail->getId(),
            'relatedType' => \Espo\Modules\Crm\Entities\Document::ENTITY_TYPE,
            'relatedId' => $doc->getId(),
        ], [SaveOption::SILENT => true]);

        $this->authenticate('wave174_reader');

        $streamSvc = $this->getInjectableFactory()->create(RecordService::class);
        $res = $streamSvc->find(Account::ENTITY_TYPE, $acc->getId(), SearchParams::create()->withMaxSize(20));
        $notesById = [];
        foreach ($res->getCollection() as $n) {
            $notesById[$n->getId()] = $n;
        }

        $this->assertArrayNotHasKey(
            $deletedNullDataNote->getId(),
            $notesById,
            'Wave #174 (QA #172 HIGH-1): Stream::find() under Email READ=all must exclude soft-deleted relatedType=Email note even with data=NULL.'
        );
        $this->assertArrayHasKey(
            $updateEmailNote->getId(),
            $notesById,
            'Wave #174 positive control: readable TYPE_UPDATE note with live data->emailId remains in stream.'
        );
        $scrubbedUpdateNote = $notesById[$updateEmailNote->getId()];
        $this->assertFalse(
            property_exists($scrubbedUpdateNote->getData(), 'fromString'),
            'Wave #174 Defect 3: NoteAccessControl must scrub fromString on TYPE_UPDATE note carrying data->emailId when Email.from=no.'
        );
        $this->assertNull(
            $scrubbedUpdateNote->get('createdById'),
            'Wave #174 Defect 3: NoteAccessControl must scrub non-system createdById on email-backed TYPE_UPDATE note when sender scrubbed.'
        );

        $acl = $this->getContainer()->getByClass(\Espo\Core\Acl::class);
        $reloadedDualAtt = $em->getEntityById(Attachment::ENTITY_TYPE, $dualAtt->getId());
        $this->assertNotNull($reloadedDualAtt);
        $this->assertFalse(
            $acl->checkEntityRead($reloadedDualAtt),
            'Wave #174 Defect 2: Dual-linked Attachment (parent=Email, related=Document, field=file) must enforce Document.file field ACL.'
        );
    }
}
