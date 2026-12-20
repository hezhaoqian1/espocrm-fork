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
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Export\Service as ExportService;
use Espo\Tools\Export\ServiceParams as ExportServiceParams;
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
}
