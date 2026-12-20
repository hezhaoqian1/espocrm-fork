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

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\FindParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Export as ExportEntity;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Jobs\Process as ExportProcessJob;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Export\Service as ExportService;
use Espo\Tools\Export\ServiceParams as ExportServiceParams;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use Espo\Tools\Stream\RecordService\QueryHelper as StreamQueryHelper;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use RuntimeException;
use tests\integration\Core\BaseTestCase;

class NoteListAccessTest extends BaseTestCase
{
    /**
     * The generic Note list must not return notes created by other users.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testOtherUsersNotesNotAccessible(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser('tester', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Opportunity::FIELD_AMOUNT => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Test',
            Opportunity::FIELD_AMOUNT => 50000,
            Opportunity::FIELD_AMOUNT . 'Currency' => 'USD',
        ]);

        $opportunity->set(Opportunity::FIELD_AMOUNT, 73000);
        $em->saveEntity($opportunity);

        $updateNote = $em->getRDBRepositoryByClass(Note::class)
            ->where([
                'parentId' => $opportunity->getId(),
                'parentType' => Opportunity::ENTITY_TYPE,
                Note::FIELD_TYPE => Note::TYPE_UPDATE,
            ])
            ->findOne();

        $this->assertNotNull($updateNote);
        $this->assertContains(Opportunity::FIELD_AMOUNT, $updateNote->getData()?->fields ?? []);
        $this->assertNotEquals($user->getId(), $updateNote->getCreatedById());

        $matchingUpdateNote = $em->getRDBRepositoryByClass(Note::class)
            ->where([
                Attribute::ID => $updateNote->getId(),
                Note::FIELD_DATA . '*' => '%"amount":73%',
            ])
            ->findOne();

        $this->assertNotNull($matchingUpdateNote);

        // A note of the user's own, to make sure the list and the search work at all.
        $ownNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $ownNote->setParent($opportunity);
        $ownNote->setType(Note::TYPE_POST);
        $ownNote->setData([Opportunity::FIELD_AMOUNT => 73000]);
        $em->saveEntity($ownNote, [SaveOption::CREATED_BY_ID => $user->getId()]);

        $this->authenticate('tester');

        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Note::class);

        $collection = $service->find(SearchParams::create())->getCollection();

        $idList = array_map(fn ($note) => $note->getId(), iterator_to_array($collection));

        $this->assertContains($ownNote->getId(), $idList);
        $this->assertNotContains($updateNote->getId(), $idList);
    }

    /**
     * BUG-47 end-to-end real-DB regression:
     * 1. Internal user Note::find() & User::findLinked('notes') must exclude own notes whose
     *    parent access was later revoked (including narrow select & blind where-filter oracle),
     *    with accurate readable totals.
     * 2. Export\Service must block Note export (exportDisabled=true) and direct Export::run()
     *    with applyAccessControl=true must skip unreadable notes.
     * 3. Portal user Note::find() must exclude revoked-account notes and isInternal=true notes,
     *    and Portal standalone Note::create() (all/self/null) must throw Forbidden.
     * 4. Portal::link('notes') must throw Forbidden (entityAcl/Note.json portals.readOnly=true).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRevokedParentInternalLinkedAndPortalNoteAccessAndExportBlocked(): void
    {
        $em = $this->getEntityManager();

        $otherUser = $this->createUser('bug47-other-owner', []);

        $internalUser = $this->createUser('bug47-internal', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
            'exportPermission' => Table::LEVEL_YES,
        ]);

        $readableCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Readable Case',
            'assignedUserId' => $internalUser->getId(),
        ], [SaveOption::SILENT => true]);

        $revokedCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Revoked Case',
            'assignedUserId' => $internalUser->getId(),
        ], [SaveOption::SILENT => true]);

        $readableOwnNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $readableOwnNote->setParent($readableCase);
        $readableOwnNote->setType(Note::TYPE_POST);
        $readableOwnNote->setPost('BUG47-READABLE-OWN-POST');
        $em->saveEntity($readableOwnNote, [SaveOption::CREATED_BY_ID => $internalUser->getId(), SaveOption::SILENT => true]);

        $revokedOwnNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $revokedOwnNote->setParent($revokedCase);
        $revokedOwnNote->setType(Note::TYPE_POST);
        $revokedOwnNote->setPost('BUG47-SECRET-REVOKED-POST');
        $em->saveEntity($revokedOwnNote, [SaveOption::CREATED_BY_ID => $internalUser->getId(), SaveOption::SILENT => true]);

        // Also link both notes directly to internalUser via note_user (User.notes relation).
        $em->getRDBRepositoryByClass(User::class)->getRelation($internalUser, 'notes')->relate($readableOwnNote);
        $em->getRDBRepositoryByClass(User::class)->getRelation($internalUser, 'notes')->relate($revokedOwnNote);

        // Revoke internalUser's access to $revokedCase by reassigning it and removing from collaborators.
        $revokedCase->set('assignedUserId', $otherUser->getId());
        $revokedCase->set('collaboratorsIds', [$otherUser->getId()]);
        $em->saveEntity($revokedCase, [SaveOption::SILENT => true]);

        $this->authenticate('bug47-internal');
        $acl = $this->getContainer()->getByClass(Acl::class);
        $this->assertTrue($acl->checkEntityRead($readableCase));
        $this->assertFalse($acl->checkEntityRead($revokedCase));
        $serviceContainer = $this->getContainer()->getByClass(ServiceContainer::class);
        $noteService = $serviceContainer->getByClass(Note::class);

        // 1a. Generic Note::find() returns ONLY readableOwnNote with exact total=1.
        $findRes = $noteService->find(SearchParams::create());
        $findIds = array_map(static fn (Note $n): string => $n->getId(), iterator_to_array($findRes->getCollection()));
        $this->assertSame([$readableOwnNote->getId()], $findIds);
        $this->assertSame(1, $findRes->getTotal());

        // 1b. Narrow select=id,post still enforces checkEntityRead().
        $narrowRes = $noteService->find(SearchParams::create()->withSelect(['id', 'post']));
        $narrowIds = array_map(static fn (Note $n): string => $n->getId(), iterator_to_array($narrowRes->getCollection()));
        $this->assertSame([$readableOwnNote->getId()], $narrowIds);
        $this->assertSame(1, $narrowRes->getTotal());

        // 1c. Blind where-filter oracle against revoked note post returns total=0, list=[].
        $oracleRes = $noteService->find(
            SearchParams::create()->withWhere(WhereItem::fromRaw([
                'type' => 'contains',
                'attribute' => 'post',
                'value' => 'BUG47-SECRET-REVOKED-POST',
            ]))
        );
        $this->assertSame([], iterator_to_array($oracleRes->getCollection()));
        $this->assertSame(0, $oracleRes->getTotal());

        // 1d. Reverse relation GET /User/{selfId}/notes also enforces checkEntityRead().
        $userService = $serviceContainer->getByClass(User::class);
        $linkedRes = $userService->findLinked($internalUser->getId(), 'notes', SearchParams::create());
        $linkedIds = array_map(static fn ($n): string => $n->getId(), iterator_to_array($linkedRes->getCollection()));
        $this->assertSame([$readableOwnNote->getId()], $linkedIds);
        $this->assertSame(1, $linkedRes->getTotal());

        // 2a. Export\Service rejects Note export (exportDisabled=true) even with exportPermission=yes.
        $exportService = $this->getInjectableFactory()->create(ExportService::class);
        $exportBlocked = false;
        try {
            $exportService->process(
                ExportParams::create(Note::ENTITY_TYPE)->withFieldList(['post'])->withFormat('csv'),
                ExportServiceParams::create()
            );
        } catch (Forbidden) {
            $exportBlocked = true;
        }
        $this->assertTrue($exportBlocked, 'BUG-47: ExportService must reject Note export via exportDisabled=true.');

        // 2b. Direct Export::run() with applyAccessControl=true skips revoked-parent Note.
        $exportFactory = $this->getInjectableFactory()->create(ExportFactory::class);
        $exportResult = $exportFactory->createForUser($internalUser)
            ->setParams(
                ExportParams::create(Note::ENTITY_TYPE)
                    ->withFieldList(['post'])
                    ->withFormat('csv')
                    ->withAccessControl(true)
            )
            ->run();

        $emAfter = $this->getEntityManager();
        $expAtt = $emAfter->getRDBRepositoryByClass(Attachment::class)->getById($exportResult->getAttachmentId());
        $this->assertNotNull($expAtt);
        /** @var FileStorageManager $storage */
        $storage = $this->getContainer()->get('fileStorageManager');
        $csv = $storage->getContents($expAtt);
        $this->assertStringContainsString('BUG47-READABLE-OWN-POST', $csv);
        $this->assertStringNotContainsString('BUG47-SECRET-REVOKED-POST', $csv);

        // 3. Portal user: Note::find() hides revoked-account & isInternal=true notes,
        //    and standalone Note::create() (all/self/null) is Forbidden.
        $this->authenticate(null);
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'BUG47 Portal']);
        $accountA = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'BUG47 Account A']);
        $accountB = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'BUG47 Account B']);

        $portalUser = $this->createUser([
            User::FIELD_USER_NAME => 'bug47-portal-user',
            'lastName' => 'Customer',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$accountA->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $portalReadableCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal Readable Case',
            'accountId' => $accountA->getId(),
        ], [SaveOption::SILENT => true]);

        $portalRevokedCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal Revoked Case',
            'accountId' => $accountA->getId(),
        ], [SaveOption::SILENT => true]);

        $portalPublicNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $portalPublicNote->setParent($portalReadableCase);
        $portalPublicNote->setType(Note::TYPE_POST);
        $portalPublicNote->setPost('PORTAL-PUBLIC-OK');
        $em->saveEntity($portalPublicNote, [SaveOption::CREATED_BY_ID => $portalUser->getId(), SaveOption::SILENT => true]);

        $portalInternalNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $portalInternalNote->setParent($portalReadableCase);
        $portalInternalNote->setType(Note::TYPE_POST);
        $portalInternalNote->setPost('PORTAL-INTERNAL-SECRET');
        $portalInternalNote->setIsInternal(true);
        $em->saveEntity($portalInternalNote, [SaveOption::CREATED_BY_ID => $portalUser->getId(), SaveOption::SILENT => true]);

        $portalRevokedNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $portalRevokedNote->setParent($portalRevokedCase);
        $portalRevokedNote->setType(Note::TYPE_POST);
        $portalRevokedNote->setPost('PORTAL-REVOKED-SECRET');
        $em->saveEntity($portalRevokedNote, [SaveOption::CREATED_BY_ID => $portalUser->getId(), SaveOption::SILENT => true]);

        // Move $portalRevokedCase to Account B (revoking portalUser access).
        $portalRevokedCase->set('accountId', $accountB->getId());
        $em->saveEntity($portalRevokedCase, [SaveOption::SILENT => true]);

        // 4. Portal.notes write-link check (even as admin, Note.portals is readOnly).
        $adminPortalService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Portal::class);
        $portalLinkBlocked = false;
        try {
            $adminPortalService->link($portal->getId(), 'notes', $portalPublicNote->getId());
        } catch (Forbidden) {
            $portalLinkBlocked = true;
        }
        $this->assertTrue($portalLinkBlocked, 'POST /Portal/{id}/notes must be Forbidden (Note.portals is readOnly).');

        $this->authenticatePortal('bug47-portal-user', $portal->getId());
        $portalNoteService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Note::class);

        $portalListRes = $portalNoteService->find(SearchParams::create());
        $portalListIds = array_map(static fn (Note $n): string => $n->getId(), iterator_to_array($portalListRes->getCollection()));
        $this->assertSame([$portalPublicNote->getId()], $portalListIds);
        $this->assertSame(1, $portalListRes->getTotal());

        foreach ([Note::TARGET_ALL, Note::TARGET_SELF, null] as $targetType) {
            $payload = (object) [
                'type' => Note::TYPE_POST,
                'post' => 'Unauthorized portal standalone post',
            ];

            if ($targetType !== null) {
                $payload->targetType = $targetType;
            }

            $blocked = false;
            try {
                $portalNoteService->create($payload, CreateParams::create());
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                sprintf('BUG-47: Portal standalone Note::create(targetType=%s) must throw Forbidden.', var_export($targetType, true))
            );
        }
    }

    private function authenticatePortal(string $userName, string $portalId): void
    {
        $this->auth(
            userName: $userName,
            portalId: $portalId,
        );

        $app = $this->createApplication(
            portalId: $portalId,
            reuse: true,
        );

        $this->setApplication($app);
    }

    /**
     * Wave #221 end-to-end real-DB regression covering QA [13:45] Wave #219 red-team:
     * 1. Blind where/orderBy on Note.data and superParentId/superParentType throws Forbidden.
     * 2. POST /api/v1/Note with targetType=null and injected portalsIds/teamsIds/usersIds throws Forbidden.
     * 3. Team::findLinked('notes') filters unreadable notes; regular admin hides super-admin self-post;
     *    pagination offset/maxSize/noTotal works accurately; Export\Jobs\Process rejects Note export.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNoteListBlindOraclesTargetLinkInjectionTeamLinkedRegularAdminAndIdleExport(): void
    {
        $em = $this->getEntityManager();

        $team = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Wave221 Team']);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Wave221 Portal']);
        $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Wave221 Secret Account']);

        $superAdmin = $this->createUser([
            User::FIELD_USER_NAME => 'w221-super-admin',
            'lastName' => 'Super',
            User::FIELD_TYPE => User::TYPE_SUPER_ADMIN,
        ]);
        $regularAdmin = $this->createUser([
            User::FIELD_USER_NAME => 'w221-reg-admin',
            'lastName' => 'RegAdmin',
            User::FIELD_TYPE => User::TYPE_ADMIN,
        ]);

        $staff = $this->createUser([
            User::FIELD_USER_NAME => 'w221-staff',
            'lastName' => 'Staff',
            'teamsIds' => [$team->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                Account::ENTITY_TYPE => false,
                Team::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'messagePermission' => Table::LEVEL_NO,
            'portalPermission' => Table::LEVEL_NO,
            'exportPermission' => Table::LEVEL_YES,
        ]);

        $ownCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'W221 Own Case',
            'assignedUserId' => $staff->getId(),
            'accountId' => $secretAccount->getId(),
        ], [SaveOption::SILENT => true]);

        $secretCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'W221 Secret Case',
            'assignedUserId' => $superAdmin->getId(),
        ], [SaveOption::SILENT => true]);

        $note1 = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $note1->setParent($ownCase);
        $note1->set('superParentType', Account::ENTITY_TYPE);
        $note1->set('superParentId', $secretAccount->getId());
        $note1->setType(Note::TYPE_POST);
        $note1->setPost('W221-NOTE-1');
        $em->saveEntity($note1, [SaveOption::CREATED_BY_ID => $staff->getId(), SaveOption::SILENT => true]);

        $note2 = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $note2->setParent($ownCase);
        $note2->setType(Note::TYPE_POST);
        $note2->setPost('W221-NOTE-2');
        $em->saveEntity($note2, [SaveOption::CREATED_BY_ID => $staff->getId(), SaveOption::SILENT => true]);

        $secretCaseNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $secretCaseNote->setParent($secretCase);
        $secretCaseNote->setType(Note::TYPE_POST);
        $secretCaseNote->setPost('W221-SECRET-CASE-NOTE');
        $em->saveEntity($secretCaseNote, [SaveOption::CREATED_BY_ID => $staff->getId(), SaveOption::SILENT => true]);

        // Link both ownCase note and secretCase note to $team via note_team.
        $em->getRDBRepositoryByClass(Team::class)->getRelation($team, 'notes')->relate($note1);
        $em->getRDBRepositoryByClass(Team::class)->getRelation($team, 'notes')->relate($secretCaseNote);

        // Super-admin private self-post (must NOT be visible to regular admin).
        $superSelfNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $superSelfNote->setType(Note::TYPE_POST);
        $superSelfNote->set('targetType', Note::TARGET_SELF);
        $superSelfNote->setPost('W221-SUPER-ADMIN-SECRET');
        $em->saveEntity($superSelfNote, [SaveOption::CREATED_BY_ID => $superAdmin->getId(), SaveOption::SILENT => true]);

        // 1. Staff blind where/orderBy on data & superParentId must throw Forbidden.
        $this->authenticate('w221-staff');
        $sc = $this->getContainer()->getByClass(ServiceContainer::class);
        $noteService = $sc->getByClass(Note::class);

        foreach ([
            SearchParams::create()->withWhere(WhereItem::fromRaw(['type' => 'contains', 'attribute' => 'data', 'value' => 'amount'])),
            SearchParams::create()->withWhere(WhereItem::fromRaw(['type' => 'equals', 'attribute' => 'superParentId', 'value' => $secretAccount->getId()])),
            SearchParams::create()->withOrderBy('data'),
            SearchParams::create()->withOrderBy('superParentId'),
            SearchParams::create()->withOrderBy('createdById'),
            SearchParams::create()->withOrderBy('modifiedById'),
        ] as $idx => $badParams) {
            $blocked = false;
            try {
                $noteService->find($badParams);
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue($blocked, "Wave #221 HIGH-1: Blind oracle query #$idx must throw Forbidden.");
        }

        // 2. Staff POST /Note with targetType=null and injected portalsIds/teamsIds/usersIds must throw Forbidden.
        foreach ([
            ['portalsIds' => [$portal->getId()]],
            ['teamsIds' => [$team->getId()]],
            ['usersIds' => [$superAdmin->getId()]],
        ] as $injected) {
            $blocked = false;
            try {
                $noteService->create(
                    (object) array_merge([
                        'type' => Note::TYPE_POST,
                        'parentType' => CaseObj::ENTITY_TYPE,
                        'parentId' => $ownCase->getId(),
                        'post' => 'Injected link attempt',
                    ], $injected),
                    CreateParams::create()
                );
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue($blocked, 'Wave #221 HIGH-2: Parented Note with injected target links must throw Forbidden.');
        }

        // 3. Pagination (offset=1, maxSize=1, noTotal=true -> TOTAL_HAS_NO_MORE; offset=0, maxSize=1, noTotal=true -> TOTAL_HAS_MORE).
        $page1 = $noteService->find(SearchParams::create()->withOffset(0)->withMaxSize(1), FindParams::create()->withNoTotal());
        $this->assertCount(1, iterator_to_array($page1->getCollection()));
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $page1->getTotal());

        $page2 = $noteService->find(SearchParams::create()->withOffset(1)->withMaxSize(1), FindParams::create()->withNoTotal());
        $this->assertCount(1, iterator_to_array($page2->getCollection()));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $page2->getTotal());

        // 4. Reverse relation GET /Team/{id}/notes filters out $secretCaseNote.
        $teamService = $sc->getByClass(Team::class);
        $teamNotes = $teamService->findLinked($team->getId(), 'notes', SearchParams::create());
        $teamNoteIds = array_map(static fn ($n): string => $n->getId(), iterator_to_array($teamNotes->getCollection()));
        $this->assertSame([$note1->getId()], $teamNoteIds);
        $this->assertSame(1, $teamNotes->getTotal());

        // 5. Regular admin Note::find() hides super-admin private self-post and rejects orderBy=createdByName.
        $this->authenticate('w221-reg-admin');
        $regAdminNoteService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Note::class);
        $regAdminNotes = $regAdminNoteService->find(SearchParams::create());
        $regAdminIds = array_map(static fn (Note $n): string => $n->getId(), iterator_to_array($regAdminNotes->getCollection()));
        $this->assertNotContains($superSelfNote->getId(), $regAdminIds);

        $regAdminOrderBlocked = false;
        try {
            $regAdminNoteService->find(SearchParams::create()->withOrderBy('createdByName'));
        } catch (Forbidden) {
            $regAdminOrderBlocked = true;
        }
        $this->assertTrue($regAdminOrderBlocked, 'Wave #221 R1 Blocker: Regular admin orderBy=createdByName must throw Forbidden.');

        // 6. Async Export\Jobs\Process rejects Note export (exportDisabled=true).
        $this->authenticate(null);
        $emSys = $this->getEntityManager();
        /** @var ExportEntity $exportEntity */
        $exportEntity = $emSys->getRDBRepositoryByClass(ExportEntity::class)->getNew();
        $exportEntity->set([
            'params' => base64_encode(serialize(ExportParams::create(Note::ENTITY_TYPE)->withFieldList(['post'])->withFormat('csv'))),
            'status' => ExportEntity::STATUS_PENDING,
        ]);
        $emSys->saveEntity($exportEntity, [SaveOption::CREATED_BY_ID => $staff->getId()]);

        $exportJob = $this->getInjectableFactory()->create(ExportProcessJob::class);
        $jobFailed = false;
        try {
            $exportJob->run(JobData::create()->withTargetId($exportEntity->getId()));
        } catch (RuntimeException) {
            $jobFailed = true;
        }
        $this->assertTrue($jobFailed, 'Wave #221: Export\\Jobs\\Process must reject Note export via exportDisabled=true.');
        $reloadedExport = $emSys->getRDBRepositoryByClass(ExportEntity::class)->getById($exportEntity->getId());
        $this->assertNotNull($reloadedExport);
        $this->assertSame(ExportEntity::STATUS_FAILED, $reloadedExport->getStatus());
    }

    /**
     * Wave #224 end-to-end real-DB regression covering QA [16:10] Wave #221 red-team (2H/3M/1L)
     * and multi-batch (>200) (number, id) keyset pagination on MariaDB (note.number is
     * AUTO_INCREMENT NOT NULL on default schema; NULL-number SQL semantics for MariaDB & PostgreSQL
     * are verified in unit test Wave224Qa221AndNoteExportClosureTest).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWave224AttachmentsWhitelistStreamSuperParentSkipOwnAndMultiBatchKeyset(): void
    {
        $em = $this->getEntityManager();
        $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'W224 Secret Account']);

        $regAdmin = $this->createUser([
            User::FIELD_USER_NAME => 'w224-reg-admin',
            'lastName' => 'RegAdmin',
            User::FIELD_TYPE => User::TYPE_ADMIN,
        ]);

        $staff = $this->createUser([
            User::FIELD_USER_NAME => 'w224-staff',
            'lastName' => 'Staff',
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                Account::ENTITY_TYPE => false,
            ],
            Role::FIELD_FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    'from' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $ownCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'W224 Own Case',
            'assignedUserId' => $staff->getId(),
            'accountId' => $secretAccount->getId(),
        ], [SaveOption::SILENT => true]);

        // Create 205 readable notes (spanning ACL_FIND_BATCH_SIZE=200), including 1 old note with
        // createdAt in 2020 to test non-partial cleared-createdAt threshold enforcement.
        $oldNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $oldNote->setParent($ownCase);
        $oldNote->set('superParentType', Account::ENTITY_TYPE);
        $oldNote->set('superParentId', $secretAccount->getId());
        $oldNote->setType(Note::TYPE_POST);
        $oldNote->setPost('W224-OLD-EXPIRED');
        $em->saveEntity($oldNote, [
            SaveOption::CREATED_BY_ID => $staff->getId(),
            SaveOption::SILENT => true,
        ]);
        $em->getPDO()->prepare('UPDATE note SET created_at = :ts WHERE id = :id')
            ->execute([':ts' => '2020-01-01 00:00:00', ':id' => $oldNote->getId()]);

        $extraNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $extraNote->setParent($ownCase);
        $extraNote->setType(Note::TYPE_POST);
        $extraNote->setPost('W224-BATCH-EXTRA');
        $em->saveEntity($extraNote, [
            SaveOption::CREATED_BY_ID => $staff->getId(),
            SaveOption::SILENT => true,
        ]);

        for ($i = 1; $i <= 203; $i++) {
            $n = $em->getRDBRepositoryByClass(Note::class)->getNew();
            $n->setParent($ownCase);
            $n->setType(Note::TYPE_POST);
            $n->setPost('W224-BATCH-' . $i);
            $em->saveEntity($n, [
                SaveOption::CREATED_BY_ID => $staff->getId(),
                SaveOption::SILENT => true,
            ]);
        }

        // 1a. HIGH-1: attachments.storageFilePath is rejected at both Note::find() (BadRequest/Forbidden)
        //     and StreamService::find() (Forbidden), and QueryHelper::applyNoteListSecurityGuards()
        //     strictly rejects attachments.storageFilePath with Forbidden while allowing attachments.name!
        $attProbe = SearchParams::create()->withWhere(WhereItem::fromRaw([
            'type' => 'equals',
            'attribute' => 'attachments.storageFilePath',
            'value' => 'data/upload/secret',
        ]));
        $this->authenticate('w224-reg-admin');
        $adminNoteService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Note::class);
        $adminStreamService = $this->getInjectableFactory()->create(StreamRecordService::class);
        $adminQueryHelper = $this->getInjectableFactory()->create(StreamQueryHelper::class);

        $attNoteBlocked = false;
        try {
            $adminNoteService->find($attProbe);
        } catch (Forbidden | BadRequest) {
            $attNoteBlocked = true;
        }
        $this->assertTrue($attNoteBlocked, 'Wave #224 HIGH-1: Regular admin Note where on attachments.storageFilePath must be rejected.');

        $attStreamBlocked = false;
        try {
            $adminStreamService->find(CaseObj::ENTITY_TYPE, $ownCase->getId(), $attProbe);
        } catch (Forbidden | BadRequest) {
            $attStreamBlocked = true;
        }
        $this->assertTrue($attStreamBlocked, 'Wave #224 HIGH-1: Regular admin Stream where on attachments.storageFilePath must be rejected.');

        $attQhBlocked = false;
        try {
            $adminQueryHelper->applyNoteListSecurityGuards(
                OrmSelectBuilder::create()->from(Note::ENTITY_TYPE),
                $attProbe
            );
        } catch (Forbidden) {
            $attQhBlocked = true;
        }
        $this->assertTrue($attQhBlocked, 'Wave #224 HIGH-1: QueryHelper must reject attachments.storageFilePath with Forbidden.');

        $adminQueryHelper->applyNoteListSecurityGuards(
            OrmSelectBuilder::create()->from(Note::ENTITY_TYPE),
            SearchParams::create()->withWhere(WhereItem::fromRaw([
                'type' => 'equals',
                'attribute' => 'attachments.name',
                'value' => 'nonexistent.pdf',
            ]))
        );

        // 1b. Switch to staff user for HIGH-2, MEDIUM-1, MEDIUM-3, and multi-batch keyset verification.
        $this->authenticate('w224-staff');
        $sc = $this->getContainer()->getByClass(ServiceContainer::class);
        $noteService = $sc->getByClass(Note::class);
        $streamService = $this->getInjectableFactory()->create(StreamRecordService::class);
        $acl = $this->getContainer()->getByClass(Acl::class);

        // 2. HIGH-2: Stream where on superParentId throws Forbidden!
        $spBlocked = false;
        try {
            $streamService->find(
                CaseObj::ENTITY_TYPE,
                $ownCase->getId(),
                SearchParams::create()->withWhere(WhereItem::fromRaw([
                    'type' => 'equals',
                    'attribute' => 'superParentId',
                    'value' => $secretAccount->getId(),
                ]))
            );
        } catch (Forbidden) {
            $spBlocked = true;
        }
        $this->assertTrue($spBlocked, 'Wave #224 HIGH-2: Stream where on superParentId must throw Forbidden.');

        $emailNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $emailNote->setParent($ownCase);
        $emailNote->setType(Note::TYPE_EMAIL_RECEIVED);
        $emailNote->setPost('W224-EMAIL-RECEIVED-NOTE');
        $em->saveEntity($emailNote, [
            SaveOption::CREATED_BY_ID => $regAdmin->getId(),
            SaveOption::SILENT => true,
        ]);

        // 3. MEDIUM-1: boolFilterList=['skipOwn'] when Email.from is forbidden & User:read=own
        //    must exclude the EmailReceived note in SQL (no 1-bit oracle on scrubbed email sender)!
        $skipOwnStream = $streamService->find(
            CaseObj::ENTITY_TYPE,
            $ownCase->getId(),
            SearchParams::create()->withBoolFilterList(['skipOwn'])
        );
        $skipOwnIds = array_map(static fn (Note $n): string => $n->getId(), iterator_to_array($skipOwnStream->getCollection()));
        $this->assertNotContains(
            $emailNote->getId(),
            $skipOwnIds,
            'Wave #224 MEDIUM-1: skipOwn must exclude EmailReceived note when Email.from is forbidden.'
        );

        // 4. MEDIUM-3: Non-partial persisted Note with cleared createdAt must still deny expired edit/delete!
        $freshOld = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getById($oldNote->getId());
        $this->assertNotNull($freshOld);
        $freshOld->clear('createdAt');
        $this->assertFalse($freshOld->isPartiallyLoaded());
        $this->assertFalse($acl->checkEntityEdit($freshOld), 'Wave #224 MEDIUM-3: Expired Note edit must be denied even after clear(createdAt).');
        $this->assertFalse($acl->checkEntityDelete($freshOld), 'Wave #224 MEDIUM-3: Expired Note delete must be denied even after clear(createdAt).');

        // 5. LOW-1: Multi-batch (>200) keyset pagination preserves all 205 notes across ACL_FIND_BATCH_SIZE=200!
        $allRes = $noteService->find(SearchParams::create()->withOffset(200)->withMaxSize(10));
        $tailIds = array_map(static fn (Note $n): string => $n->getId(), iterator_to_array($allRes->getCollection()));
        $this->assertSame(205, $allRes->getTotal(), 'Wave #224: Multi-batch (>200) keyset scan must count all 205 notes without skips/dups.');
        $this->assertCount(5, $tailIds);
        $this->assertContains($oldNote->getId(), $tailIds, 'Wave #224: Oldest note (batch 2 tail) must be returned cleanly by keyset cursor.');
        $this->assertContains($extraNote->getId(), $tailIds, 'Wave #224: Second-oldest note (batch 2 tail) must be returned cleanly by keyset cursor.');
    }
}
