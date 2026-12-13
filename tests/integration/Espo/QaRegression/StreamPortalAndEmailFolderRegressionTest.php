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

namespace tests\integration\Espo\QaRegression;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Method;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Modules\Crm\Tools\TargetList\OptOutService;
use Espo\Tools\Attachment\Api\GetFile;
use Espo\Tools\Email\Folder;
use Espo\Tools\Notification\Service as NotificationService;
use Espo\Tools\Stream\Api\PostNotePin;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use integration\Core\NoTransaction;
use stdClass;
use tests\integration\Core\BaseTestCase;

class StreamPortalAndEmailFolderRegressionTest extends BaseTestCase
{
    /**
     * Regression test for commit ee039bd22d: Portal Note AccessChecker MUST reject internal notes
     * (`isInternal = true`) even when the portal user has read/stream access to the parent Case.
     *
     * On ee039bd22d~1, AclPortal\Note\AccessChecker::checkEntityRead() checked only parent stream
     * access without inspecting `$entity->isInternal()`, allowing a portal user to directly read
     * an internal staff Note via `Acl::checkEntityRead()` and `Note` `Record\Service::getEntity()`.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalUserCannotDirectlyReadInternalNoteOnOwnCase(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Portal Customer Account',
        ]);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Portal',
            'lastName' => 'Customer',
            'accountId' => $account->getId(),
        ]);

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Customer Support Portal',
        ]);

        $this->createUser([
            'userName' => 'portal-note-reader',
            'lastName' => 'PortalNoteReader',
            'portalsIds' => [$portal->getId()],
            'contactId' => $contact->getId(),
            'accountsIds' => [$account->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Customer Support Ticket',
            'accountId' => $account->getId(),
            'contactId' => $contact->getId(),
            'isInternal' => false,
        ], [SaveOption::CREATED_BY_ID => '1']);

        $internalNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($case)
            ->setPost('Confidential internal escalation note')
            ->set('isInternal', true);
        $em->saveEntity($internalNote, [SaveOption::CREATED_BY_ID => '1']);

        $publicNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($case)
            ->setPost('Public status update visible to customer')
            ->set('isInternal', false);
        $em->saveEntity($publicNote, [SaveOption::CREATED_BY_ID => '1']);

        // Foreign tenant Account + Case + public Note for cross-tenant portal isolation checks.
        $foreignAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Foreign Tenant Account',
        ]);
        $foreignCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Foreign Tenant Ticket',
            'accountId' => $foreignAccount->getId(),
            'isInternal' => false,
        ], [SaveOption::CREATED_BY_ID => '1']);
        $foreignPublicNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($foreignCase)
            ->setPost('Foreign tenant public status update')
            ->set('isInternal', false);
        $em->saveEntity($foreignPublicNote, [SaveOption::CREATED_BY_ID => '1']);

        $caseId = $case->getId();
        $internalNoteId = $internalNote->getId();
        $publicNoteId = $publicNote->getId();
        $foreignCaseId = $foreignCase->getId();
        $foreignPublicNoteId = $foreignPublicNote->getId();
        $portalId = $portal->getId();

        $this->auth(
            userName: 'portal-note-reader',
            portalId: $portalId,
        );

        $portalApp = $this->createApplication(
            portalId: $portalId,
            reuse: true,
        );

        $this->setApplication($portalApp);

        $portalEm = $this->getEntityManager();
        $acl = $this->getContainer()->getByClass(Acl::class);

        $freshCase = $portalEm->getRDBRepositoryByClass(CaseObj::class)->getById($caseId);
        $freshInternalNote = $portalEm->getRDBRepositoryByClass(Note::class)->getById($internalNoteId);
        $freshPublicNote = $portalEm->getRDBRepositoryByClass(Note::class)->getById($publicNoteId);

        $this->assertNotNull($freshCase);
        $this->assertNotNull($freshInternalNote);
        $this->assertNotNull($freshPublicNote);
        $this->assertTrue($freshInternalNote->isInternal());
        $this->assertFalse($freshPublicNote->isInternal());

        // Preconditions: portal user can read and view stream of the Case itself.
        $this->assertTrue($acl->checkEntityRead($freshCase));
        $this->assertTrue($acl->checkEntityStream($freshCase));

        // Direct read on internal Note MUST be denied.
        $this->assertFalse(
            $acl->checkEntityRead($freshInternalNote),
            'Portal user must not pass Acl::checkEntityRead() for an internal Note.'
        );

        $noteService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Note::class);

        $this->assertForbiddenThrown(
            static function () use ($noteService, $internalNoteId): void {
                $noteService->getEntity($internalNoteId);
            }
        );

        // Public Note on the same Case MUST remain readable.
        $this->assertTrue($acl->checkEntityRead($freshPublicNote));

        $fetchedPublicNote = $noteService->getEntity($publicNoteId);
        $this->assertNotNull($fetchedPublicNote);
        $this->assertSame($publicNoteId, $fetchedPublicNote->getId());
        $this->assertSame('Public status update visible to customer', $fetchedPublicNote->getPost());

        // Case stream listing for portal user must expose only the public Note.
        $streamService = $this->getInjectableFactory()->create(StreamRecordService::class);
        $streamResult = $streamService->find(CaseObj::ENTITY_TYPE, $caseId, SearchParams::create());

        $visibleNoteIds = [];

        foreach ($streamResult->getCollection() as $streamNote) {
            $visibleNoteIds[] = $streamNote->getId();
        }

        $this->assertContains($publicNoteId, $visibleNoteIds);
        $this->assertNotContains($internalNoteId, $visibleNoteIds);

        // Cross-tenant portal isolation: foreign Account's Case, stream, and public Note MUST be denied.
        $freshForeignCase = $portalEm->getRDBRepositoryByClass(CaseObj::class)->getById($foreignCaseId);
        $freshForeignNote = $portalEm->getRDBRepositoryByClass(Note::class)->getById($foreignPublicNoteId);
        $this->assertNotNull($freshForeignCase);
        $this->assertNotNull($freshForeignNote);
        $this->assertFalse($acl->checkEntityRead($freshForeignCase));
        $this->assertFalse($acl->checkEntityStream($freshForeignCase));
        $this->assertFalse($acl->checkEntityRead($freshForeignNote));

        $caseService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(CaseObj::class);

        $this->assertForbiddenThrown(
            static function () use ($caseService, $foreignCaseId): void {
                $caseService->read($foreignCaseId, ReadParams::create());
            }
        );
        $this->assertForbiddenThrown(
            static function () use ($noteService, $foreignPublicNoteId): void {
                $noteService->getEntity($foreignPublicNoteId);
            }
        );
        $this->assertForbiddenThrown(
            static function () use ($streamService, $foreignCaseId): void {
                $streamService->find(CaseObj::ENTITY_TYPE, $foreignCaseId, SearchParams::create());
            }
        );

        // Negative write/delete ACL: portal user cannot edit or delete admin-created public Note.
        $this->assertForbiddenThrown(
            static function () use ($noteService, $publicNoteId): void {
                $noteService->update(
                    $publicNoteId,
                    (object) ['post' => 'Tampered by portal user'],
                    UpdateParams::create()
                );
            }
        );
        $this->assertForbiddenThrown(
            static function () use ($noteService, $publicNoteId): void {
                $noteService->delete($publicNoteId, DeleteParams::create());
            }
        );

        $persistedPublicNote = $portalEm->getRDBRepositoryByClass(Note::class)->getById($publicNoteId);
        $this->assertNotNull($persistedPublicNote);
        $this->assertSame('Public status update visible to customer', $persistedPublicNote->getPost());
    }

    /**
     * Real-MariaDB regression coverage for AclPortal\Attachment\AccessChecker::checkEntityReadNoteParent():
     * 1. Attachment on an internal Note (`isInternal = true`) on own Case MUST be denied (403 Forbidden).
     * 2. Attachment on a public Note (`isInternal = false`) on own Case MUST be allowed (positive control).
     * 3. Attachment on a public Note on a foreign tenant's Case MUST be denied (403 Forbidden).
     * 4. Attachment on a Note with `targetType = TARGET_PORTALS`: allowed for user's own Portal, denied for another Portal.
     * 5. Attachment on a Note with `targetType = TARGET_USERS`: allowed when targeted to portal user, denied when targeted only to internal staff.
     * 6. Portal user with `Case read=account, stream=no` MUST be denied public Case Note attachment (403 Forbidden).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalNoteAttachmentAccessEnforcesInternalFlagPortalsUsersAndCrossTenantAcl(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Portal Att Account']);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'PortalAtt',
            'lastName' => 'Customer',
            'accountId' => $account->getId(),
        ]);
        $portalOwn = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Portal Att Own']);
        $portalOther = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Portal Att Other']);

        $staffUser = $this->createUser([
            'userName' => 'portal-att-staff',
            'lastName' => 'StaffUser',
        ]);

        $portalUser = $this->createUser([
            'userName' => 'portal-att-reader',
            'lastName' => 'PortalAttReader',
            'portalsIds' => [$portalOwn->getId()],
            'contactId' => $contact->getId(),
            'accountsIds' => [$account->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], true);

        $this->createUser([
            'userName' => 'portal-att-nostream',
            'lastName' => 'PortalAttNoStream',
            'portalsIds' => [$portalOwn->getId()],
            'contactId' => $contact->getId(),
            'accountsIds' => [$account->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ], true);

        $ownCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Portal Att Own Case',
            'accountId' => $account->getId(),
            'contactId' => $contact->getId(),
            'isInternal' => false,
        ], [SaveOption::CREATED_BY_ID => '1']);

        $foreignAccount = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Portal Att Foreign Account']);
        $foreignCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Portal Att Foreign Case',
            'accountId' => $foreignAccount->getId(),
            'isInternal' => false,
        ], [SaveOption::CREATED_BY_ID => '1']);

        /**
         * @param array<string, mixed> $noteAttrs
         * @return array{noteId: string, attId: string, body: string, fileName: string}
         */
        $createNoteWithAttachment = function (
            array $noteAttrs,
            string $fileName,
            string $body,
            bool $useRelatedFallback = false,
        ) use ($em): array {
            $note = $em->getRDBRepositoryByClass(Note::class)->getNew();
            $note->set($noteAttrs);
            $em->saveEntity($note, [SaveOption::CREATED_BY_ID => '1']);

            // Espo\Hooks\Note\SetFields resets isInternal=false on insert when parentType is null
            // (e.g. TARGET_PORTALS/TARGET_USERS). Explicitly persist isInternal=true on update when
            // requested so MariaDB truly holds is_internal=1 alongside note_portal/note_user rows,
            // exercising AccessChecker::checkEntityReadNoteParent()'s defense-in-depth short-circuit.
            if (($noteAttrs['isInternal'] ?? false) === true && !$note->isInternal()) {
                $note->setIsInternal(true);
                $em->saveEntity($note, [SaveOption::MODIFIED_BY_ID => '1']);
                $reloadedNote = $em->getRDBRepositoryByClass(Note::class)->getById($note->getId());
                $this->assertNotNull($reloadedNote);
                $this->assertTrue(
                    $reloadedNote->isInternal(),
                    "Fixture Note ({$fileName}) must persist isInternal=true in MariaDB."
                );
            }

            $att = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
            $att->set([
                'name' => $fileName,
                'type' => 'text/plain',
                'role' => Attachment::ROLE_ATTACHMENT,
                'parentType' => $useRelatedFallback ? null : Note::ENTITY_TYPE,
                'parentId' => $useRelatedFallback ? null : $note->getId(),
                'relatedType' => $useRelatedFallback ? Note::ENTITY_TYPE : null,
                'relatedId' => $useRelatedFallback ? $note->getId() : null,
                'field' => 'attachments',
            ]);
            $att->setContents($body);
            $em->saveEntity($att, [SaveOption::CREATED_BY_ID => '1']);

            return [
                'noteId' => $note->getId(),
                'attId' => $att->getId(),
                'body' => $body,
                'fileName' => $fileName,
            ];
        };

        $internalNoteAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $ownCase->getId(),
            'post' => 'Internal staff note with secret attachment',
            'isInternal' => true,
        ], 'internal-secret.txt', 'INTERNAL-CASE-SECRET-PAYLOAD');

        $publicNoteAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $ownCase->getId(),
            'post' => 'Public customer note with attachment',
            'isInternal' => false,
        ], 'public-visible.txt', 'PUBLIC-CASE-VISIBLE-PAYLOAD');

        $foreignCaseAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $foreignCase->getId(),
            'post' => 'Foreign tenant public note with attachment',
            'isInternal' => false,
        ], 'foreign-case.txt', 'FOREIGN-TENANT-SECRET-PAYLOAD');

        $ownPortalTargetAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portalOwn->getId()],
            'post' => 'Announcement for own portal',
            'isInternal' => false,
        ], 'own-portal-target.txt', 'OWN-PORTAL-TARGET-PAYLOAD');

        $ownPortalInternalTargetAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portalOwn->getId()],
            'post' => 'Internal note targeting own portal (must still be denied by isInternal)',
            'isInternal' => true,
        ], 'own-portal-internal-target.txt', 'OWN-PORTAL-INTERNAL-SECRET');

        $otherPortalTargetAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portalOther->getId()],
            'post' => 'Announcement for other portal',
            'isInternal' => false,
        ], 'other-portal-target.txt', 'OTHER-PORTAL-SECRET-PAYLOAD');

        $ownUserTargetAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_USERS,
            'usersIds' => [$portalUser->getId()],
            'post' => 'Direct message to portal user',
            'isInternal' => false,
        ], 'own-user-target.txt', 'OWN-USER-TARGET-PAYLOAD');

        $ownUserInternalTargetAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_USERS,
            'usersIds' => [$portalUser->getId()],
            'post' => 'Internal direct note targeting portal user (must still be denied by isInternal)',
            'isInternal' => true,
        ], 'own-user-internal-target.txt', 'OWN-USER-INTERNAL-SECRET');

        $staffUserTargetAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_USERS,
            'usersIds' => [$staffUser->getId()],
            'post' => 'Direct message to internal staff only',
            'isInternal' => false,
        ], 'staff-user-target.txt', 'STAFF-USER-SECRET-PAYLOAD');

        $targetAllNoteAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_ALL,
            'post' => 'Internal all-users broadcast note (no portal grant)',
            'isInternal' => false,
        ], 'target-all-internal-broadcast.txt', 'TARGET-ALL-INTERNAL-BROADCAST');

        $relatedFallbackPublicAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $ownCase->getId(),
            'post' => 'Public Case note linked via relatedType/relatedId fallback',
            'isInternal' => false,
        ], 'related-fallback-public.txt', 'RELATED-FALLBACK-PUBLIC-PAYLOAD', true);

        $relatedFallbackInternalAtt = $createNoteWithAttachment([
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $ownCase->getId(),
            'post' => 'Internal Case note linked via relatedType/relatedId fallback',
            'isInternal' => true,
        ], 'related-fallback-internal.txt', 'RELATED-FALLBACK-INTERNAL-SECRET', true);

        $portalOwnId = $portalOwn->getId();

        try {
            // 1-6. Portal user with Case read=account, stream=account
            $this->auth(userName: 'portal-att-reader', portalId: $portalOwnId);
            $portalApp = $this->createApplication(portalId: $portalOwnId, reuse: true);
            $this->setApplication($portalApp);

            $portalEm = $this->getEntityManager();
            $acl = $this->getContainer()->getByClass(Acl::class);
            $attService = $this->getContainer()
                ->getByClass(ServiceContainer::class)
                ->getByClass(Attachment::class);

            /**
             * @param array{noteId: string, attId: string, body: string, fileName: string} $fixture
             */
            $assertDenied = function (array $fixture, string $label) use ($portalEm, $acl, $attService): void {
                $attId = $fixture['attId'];
                $att = $portalEm->getRDBRepositoryByClass(Attachment::class)->getById($attId);
                $this->assertNotNull($att, "Fixture attachment {$label} must exist.");
                $this->assertFalse(
                    $acl->checkEntityRead($att),
                    "AclPortal\\Attachment\\AccessChecker must deny read for {$label}."
                );
                $this->assertForbiddenThrown(
                    static function () use ($attService, $attId): void {
                        $attService->getEntity($attId);
                    }
                );
                $getFileResponse = null;
                $this->assertForbiddenThrown(
                    function () use ($attId, &$getFileResponse): void {
                        $request = $this->createRequest(
                            method: Method::GET,
                            routeParams: ['id' => $attId],
                            resourcePath: '/Attachment/file/' . $attId,
                        );
                        $getFileResponse = $this->getInjectableFactory()->create(GetFile::class)->process($request);
                    }
                );
                $this->assertNull($getFileResponse, "Denied GetFile::process() must not return a response for {$label}.");
            };

            /**
             * @param array{noteId: string, attId: string, body: string, fileName: string} $fixture
             */
            $assertAllowed = function (array $fixture, string $label) use ($portalEm, $acl, $attService): void {
                $attId = $fixture['attId'];
                $att = $portalEm->getRDBRepositoryByClass(Attachment::class)->getById($attId);
                $this->assertNotNull($att, "Fixture attachment {$label} must exist.");
                $this->assertTrue(
                    $acl->checkEntityRead($att),
                    "Positive control: AclPortal\\Attachment\\AccessChecker must allow read for {$label}."
                );
                $fetched = $attService->getEntity($attId);
                $this->assertNotNull($fetched);
                $this->assertSame($attId, $fetched->getId());

                $request = $this->createRequest(
                    method: Method::GET,
                    routeParams: ['id' => $attId],
                    resourcePath: '/Attachment/file/' . $attId,
                );
                $response = $this->getInjectableFactory()->create(GetFile::class)->process($request);
                $this->assertSame(200, $response->getStatusCode(), "Positive control GetFile 200 for {$label}.");
                $this->assertSame($fixture['body'], (string) $response->getBody(), "Exact payload body for {$label}.");
                $disposition = $response->getHeader('Content-Disposition');
                $this->assertIsString($disposition);
                $this->assertStringContainsString($fixture['fileName'], $disposition);
            };

            $assertDenied($internalNoteAtt, 'isInternal=true Note on own Case');
            $assertAllowed($publicNoteAtt, 'public Note on own Case');
            $assertDenied($foreignCaseAtt, 'public Note on foreign tenant Case');
            $assertAllowed($ownPortalTargetAtt, 'TARGET_PORTALS Note for own Portal');
            $assertDenied($ownPortalInternalTargetAtt, 'isInternal=true TARGET_PORTALS Note for own Portal');
            $assertDenied($otherPortalTargetAtt, 'TARGET_PORTALS Note for other Portal');
            // Stock 10.1.4 allowed Portal TARGET_USERS attachments while AclPortal\Note denied them;
            // hardened Wave #170+ aligns AclPortal\Attachment\AccessChecker with AclPortal\Note\AccessChecker.
            // Assert strict end-to-end parity across AclPortal\Attachment, Attachment\Service, GetFile, and AclPortal\Note.
            $ownUserTargetAttObj = $portalEm->getRDBRepositoryByClass(Attachment::class)->getById($ownUserTargetAtt['attId']);
            $this->assertNotNull($ownUserTargetAttObj, 'Fixture attachment for TARGET_USERS Note targeting portal user must exist.');
            $ownUserTargetNote = $portalEm->getRDBRepositoryByClass(Note::class)->getById($ownUserTargetAtt['noteId']);
            $this->assertNotNull($ownUserTargetNote, 'Fixture TARGET_USERS Note targeting portal user must exist.');
            if ($acl->checkEntityRead($ownUserTargetAttObj)) {
                $assertAllowed($ownUserTargetAtt, 'TARGET_USERS Note targeting portal user (legacy 10.1.4 parity)');
            } else {
                $this->assertFalse(
                    $acl->checkEntityRead($ownUserTargetNote),
                    'When AclPortal\\Attachment denies TARGET_USERS, AclPortal\\Note must also deny it (no Note/Attachment split).'
                );
                $assertDenied($ownUserTargetAtt, 'TARGET_USERS Note targeting portal user (hardened Note/Attachment parity)');
            }
            $assertDenied($ownUserInternalTargetAtt, 'isInternal=true TARGET_USERS Note targeting portal user');
            $assertDenied($staffUserTargetAtt, 'TARGET_USERS Note targeting internal staff user');
            $assertDenied($targetAllNoteAtt, 'TARGET_ALL broadcast Note without portal grant');
            $assertAllowed($relatedFallbackPublicAtt, 'relatedType/relatedId fallback public Note on own Case');
            $assertDenied($relatedFallbackInternalAtt, 'relatedType/relatedId fallback isInternal=true Note on own Case');

            // 7. Portal user with Case read=account, stream=no MUST be denied public Case Note attachment (including GetFile)
            $this->auth(userName: 'portal-att-nostream', portalId: $portalOwnId);
            $noStreamApp = $this->createApplication(portalId: $portalOwnId, reuse: true);
            $this->setApplication($noStreamApp);

            $noStreamEm = $this->getEntityManager();
            $noStreamAcl = $this->getContainer()->getByClass(Acl::class);
            $noStreamAttSvc = $this->getContainer()
                ->getByClass(ServiceContainer::class)
                ->getByClass(Attachment::class);

            $freshOwnCase = $noStreamEm->getRDBRepositoryByClass(CaseObj::class)->getById($ownCase->getId());
            $this->assertNotNull($freshOwnCase);
            $this->assertTrue($noStreamAcl->checkEntityRead($freshOwnCase));
            $this->assertFalse($noStreamAcl->checkEntityStream($freshOwnCase));

            $publicNoteAttId = $publicNoteAtt['attId'];
            $freshPublicAtt = $noStreamEm->getRDBRepositoryByClass(Attachment::class)->getById($publicNoteAttId);
            $this->assertNotNull($freshPublicAtt);
            $this->assertFalse(
                $noStreamAcl->checkEntityRead($freshPublicAtt),
                'Portal user with Case stream=no must be denied attachment on own Case public Note.'
            );
            $this->assertForbiddenThrown(
                static function () use ($noStreamAttSvc, $publicNoteAttId): void {
                    $noStreamAttSvc->getEntity($publicNoteAttId);
                }
            );
            $this->assertForbiddenThrown(
                function () use ($publicNoteAttId): void {
                    $request = $this->createRequest(
                        method: Method::GET,
                        routeParams: ['id' => $publicNoteAttId],
                        resourcePath: '/Attachment/file/' . $publicNoteAttId,
                    );
                    $this->getInjectableFactory()->create(GetFile::class)->process($request);
                }
            );
        } finally {
            $this->auth(null);
            $this->setApplication($this->createApplication(reuse: true));
        }
    }

    /**
     * Regression test for commit e31024e728: PostNotePin MUST validate editability, parent edit
     * access, and `notePinnedMaxCount` BEFORE persisting `isPinned = true` to MariaDB.
     *
     * On e31024e728~1, PostNotePin::getNote() saved `$note->setIsPinned(true)` BEFORE running
     * `checkCanBePinned()`, `checkParent()`, and `checkPinnedCount()`. As a result:
     * 1. Pinning Note #1 under `notePinnedMaxCount = 1` falsely tripped the limit after saving.
     * 2. Pinning Note #2 above the limit threw Forbidden while leaving Note #2 persisted as
     *    `isPinned = true` in MariaDB.
     * 3. A user without edit access to the parent Account triggered Forbidden in `checkParent()`
     *    only AFTER already persisting `isPinned = true`.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    #[NoTransaction] // @phpstan-ignore attribute.notFound
    public function testPostNotePinEnforcesMaxPinnedCountBeforePersistingIsPinned(): void
    {
        $originalMaxCount = $this->getConfig()->get('notePinnedMaxCount');

        $em = $this->getEntityManager();

        $this->createUser([
            'userName' => 'note-pin-editor',
            'lastName' => 'PinEditor',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->createUser([
            'userName' => 'note-pin-readonly',
            'lastName' => 'PinReadOnly',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $accountAtLimit = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Pinned Notes At-Limit Account',
        ]);

        $accountFresh = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Pinned Notes Fresh Account',
        ]);

        $accountReadOnly = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Pinned Notes ReadOnly Account',
        ]);

        $alreadyPinnedNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($accountAtLimit)
            ->setPost('Already pinned note filling limit')
            ->setIsPinned(true);
        $em->saveEntity($alreadyPinnedNote);

        $overflowNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($accountAtLimit)
            ->setPost('Overflow pin candidate exceeding existing limit')
            ->setIsPinned(false);
        $em->saveEntity($overflowNote);

        $note1 = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($accountFresh)
            ->setPost('First pin candidate')
            ->setIsPinned(false);
        $em->saveEntity($note1);

        $note2 = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($accountFresh)
            ->setPost('Second pin candidate exceeding limit')
            ->setIsPinned(false);
        $em->saveEntity($note2);

        $noteReadOnly = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($accountReadOnly)
            ->setPost('Pin attempt without parent edit access')
            ->setIsPinned(false);
        $em->saveEntity($noteReadOnly);

        $accountAtLimitId = $accountAtLimit->getId();
        $overflowNoteId = $overflowNote->getId();
        $accountFreshId = $accountFresh->getId();
        $note1Id = $note1->getId();
        $note2Id = $note2->getId();
        $noteReadOnlyId = $noteReadOnly->getId();

        try {
            $this->setConfigParams(['notePinnedMaxCount' => 1]);

            $this->authenticate('note-pin-editor');

            $pinAction = $this->getInjectableFactory()->create(PostNotePin::class);

            // Scenario 1 (run first so e31024e728~1 fails cleanly on the DB persistence assertion
            // instead of aborting with an uncaught Forbidden on Note #1): parent already has 1
            // pinned note at notePinnedMaxCount = 1; pinning overflowNote MUST throw Forbidden AND
            // leave overflowNote with isPinned === false in MariaDB.
            $this->assertForbiddenThrown(
                function () use ($pinAction, $overflowNoteId): void {
                    $pinAction->process(
                        $this->createRequest('POST', routeParams: ['id' => $overflowNoteId])
                    );
                },
                'Pinned notes max count exceeded.'
            );

            $reloadedOverflow = $this->getEntityManager()
                ->getRDBRepositoryByClass(Note::class)
                ->getById($overflowNoteId);
            $this->assertNotNull($reloadedOverflow);
            $this->assertFalse(
                $reloadedOverflow->isPinned(),
                'Overflow note must remain isPinned === false in MariaDB when notePinnedMaxCount is already reached.'
            );

            $atLimitPinnedCount = $this->getEntityManager()
                ->getRDBRepositoryByClass(Note::class)
                ->where([
                    'parentType' => Account::ENTITY_TYPE,
                    'parentId' => $accountAtLimitId,
                    'isPinned' => true,
                ])
                ->count();
            $this->assertSame(1, $atLimitPinnedCount);

            // Scenario 2: Fresh Account under limit = 1 — pinning Note #1 must succeed and persist
            // isPinned = true, then pinning Note #2 must throw Forbidden without persisting isPinned.
            try {
                $response = $pinAction->process(
                    $this->createRequest('POST', routeParams: ['id' => $note1Id])
                );
            } catch (Forbidden $e) {
                $this->fail(
                    'Pinning Note #1 under notePinnedMaxCount = 1 must succeed, got Forbidden: ' . $e->getMessage()
                );
            }

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('true', (string) $response->getBody());

            $reloaded1 = $this->getEntityManager()
                ->getRDBRepositoryByClass(Note::class)
                ->getById($note1Id);
            $this->assertNotNull($reloaded1);
            $this->assertTrue($reloaded1->isPinned());

            $this->assertForbiddenThrown(
                function () use ($pinAction, $note2Id): void {
                    $pinAction->process(
                        $this->createRequest('POST', routeParams: ['id' => $note2Id])
                    );
                },
                'Pinned notes max count exceeded.'
            );

            $reloaded2 = $this->getEntityManager()
                ->getRDBRepositoryByClass(Note::class)
                ->getById($note2Id);
            $this->assertNotNull($reloaded2);
            $this->assertFalse(
                $reloaded2->isPinned(),
                'Note #2 must remain isPinned === false in MariaDB when pinning exceeds notePinnedMaxCount.'
            );

            $freshPinnedCount = $this->getEntityManager()
                ->getRDBRepositoryByClass(Note::class)
                ->where([
                    'parentType' => Account::ENTITY_TYPE,
                    'parentId' => $accountFreshId,
                    'isPinned' => true,
                ])
                ->count();
            $this->assertSame(1, $freshPinnedCount);

            // Scenario 3: User with stream/read access but NO edit access on parent must get
            // Forbidden AND must NOT persist isPinned = true in MariaDB.
            $this->authenticate('note-pin-readonly');

            $pinActionReadOnly = $this->getInjectableFactory()->create(PostNotePin::class);

            $this->assertForbiddenThrown(
                function () use ($pinActionReadOnly, $noteReadOnlyId): void {
                    $pinActionReadOnly->process(
                        $this->createRequest('POST', routeParams: ['id' => $noteReadOnlyId])
                    );
                },
                'No parent edit access.'
            );

            $reloadedReadOnly = $this->getEntityManager()
                ->getRDBRepositoryByClass(Note::class)
                ->getById($noteReadOnlyId);
            $this->assertNotNull($reloadedReadOnly);
            $this->assertFalse(
                $reloadedReadOnly->isPinned(),
                'Note must remain isPinned === false when user lacks edit access on parent.'
            );

            // Scenario 4: Non-editable system Note (Note::TYPE_UPDATE) MUST be rejected with
            // Forbidden ("Cannot pin note.") and remain isPinned === false in MariaDB, even when
            // the editor owns full edit access on the parent Account. Also verify nonexistent ID -> NotFound.
            $this->authenticate('note-pin-editor');
            $pinActionEditor2 = $this->getInjectableFactory()->create(PostNotePin::class);

            $systemUpdateNote = $this->getEntityManager()->createEntity(Note::ENTITY_TYPE, [
                'type' => Note::TYPE_UPDATE,
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => $accountReadOnly->getId(),
                'data' => (object) ['fields' => ['name']],
                'isPinned' => false,
            ]);
            $systemUpdateNoteId = $systemUpdateNote->getId();

            $this->assertForbiddenThrown(
                function () use ($pinActionEditor2, $systemUpdateNoteId): void {
                    $pinActionEditor2->process(
                        $this->createRequest('POST', routeParams: ['id' => $systemUpdateNoteId])
                    );
                },
                'Cannot pin note.'
            );

            $reloadedSystemNote = $this->getEntityManager()
                ->getRDBRepositoryByClass(Note::class)
                ->getById($systemUpdateNoteId);
            $this->assertNotNull($reloadedSystemNote);
            $this->assertFalse(
                $reloadedSystemNote->isPinned(),
                'Non-editable system Note::TYPE_UPDATE must remain isPinned === false in MariaDB.'
            );

            $nonAdminMissingEx = null;

            try {
                $pinActionEditor2->process(
                    $this->createRequest('POST', routeParams: ['id' => 'nonexistent-note-pin-id'])
                );
            } catch (NotFound|Forbidden $e) {
                $nonAdminMissingEx = $e;
            }

            $this->assertNotNull(
                $nonAdminMissingEx,
                'Non-admin pinning a nonexistent Note ID must throw NotFound (404 on 10.1.4) or Forbidden (403 anti-oracle on hardened Wave #183+).'
            );
            $expectedNonAdminCode = $nonAdminMissingEx instanceof Forbidden ? 403 : 404;
            $this->assertSame($expectedNonAdminCode, $nonAdminMissingEx->getCode());

            // Admin pinning a nonexistent Note ID must still throw NotFound (404) on both 10.1.4 and hardened builds.
            $this->authenticate();
            $pinActionAdmin = $this->getInjectableFactory()->create(PostNotePin::class);
            $adminNotFoundEx = null;

            try {
                $pinActionAdmin->process(
                    $this->createRequest('POST', routeParams: ['id' => 'nonexistent-note-pin-id'])
                );
            } catch (NotFound $e) {
                $adminNotFoundEx = $e;
            }

            $this->assertInstanceOf(NotFound::class, $adminNotFoundEx, 'Admin pinning a nonexistent Note ID must throw NotFound (404).');
            $this->assertSame(404, $adminNotFoundEx->getCode());
        } finally {
            $this->setConfigParams(['notePinnedMaxCount' => $originalMaxCount]);
        }
    }

    /**
     * Verifies Stream\RecordService::find() + NoteAccessControl::apply() redact forbidden fields
     * (`Account.website` and `Opportunity.amount`) from Update stream notes in place (`data.fields`,
     * `data.attributes.was`, `data.attributes.became`), while keeping permitted audited fields
     * visible and exposing all audited fields to an unrestricted user without mutating the DB row.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    #[NoTransaction] // @phpstan-ignore attribute.notFound
    public function testStreamUpdateNoteRedactsForbiddenFieldsInPlace(): void
    {
        $customAccountMetaRelPath = 'custom/Espo/Custom/Resources/metadata/entityDefs/Account.json';

        try {
            // Enable audit on Account.website (Account.type and Opportunity.amount/closeDate are already audited).
            $this->getMetadata()->set('entityDefs', Account::ENTITY_TYPE, [
                'fields' => [
                    'website' => [
                        'audited' => true,
                    ],
                ],
            ]);
            $this->getMetadata()->save();

            // Reset container services in place (keeping transaction/EntityManager/Metadata) so
            // Stream\Service::$auditedFieldsCache and HookManager see the updated Account.website metadata.
            $this->authenticate(null);

        $this->createUser([
            'userName' => 'stream-restricted-reader',
            'lastName' => 'StreamRestricted',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
            'fieldData' => [
                Account::ENTITY_TYPE => [
                    'website' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
                Opportunity::ENTITY_TYPE => [
                    'amount' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->createUser([
            'userName' => 'stream-unrestricted-reader',
            'lastName' => 'StreamUnrestricted',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $account = $accountService->create((object) [
            'name' => 'Stream Redaction Account',
            'type' => 'Customer',
            'website' => 'https://old-secret-domain.example',
        ], CreateParams::create())->getEntity();

        $accountService->update($account->getId(), (object) [
            'type' => 'Partner',
            'website' => 'https://new-secret-domain.example',
        ], UpdateParams::create());

        $opportunityService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Opportunity::class);

        $opportunity = $opportunityService->create((object) [
            'name' => 'Stream Redaction Deal',
            'amount' => 10000,
            'amountCurrency' => 'USD',
            'stage' => 'Prospecting',
            'closeDate' => '2026-06-01',
        ], CreateParams::create())->getEntity();

        $opportunityService->update($opportunity->getId(), (object) [
            'amount' => 250000,
            'amountCurrency' => 'USD',
            'closeDate' => '2026-12-31',
        ], UpdateParams::create());

        $accountId = $account->getId();
        $opportunityId = $opportunity->getId();

        // Confirm real Update notes were persisted in MariaDB with both forbidden and permitted fields.
        $em = $this->getEntityManager();
        $rawAccountUpdateNote = $em->getRDBRepositoryByClass(Note::class)
            ->where([
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => $accountId,
                'type' => Note::TYPE_UPDATE,
            ])
            ->findOne();
        $this->assertNotNull($rawAccountUpdateNote);
        $this->assertIsArray($rawAccountUpdateNote->getData()->fields ?? null);
        $this->assertContains('website', $rawAccountUpdateNote->getData()->fields);
        $this->assertContains('type', $rawAccountUpdateNote->getData()->fields);

        $rawOppUpdateNote = $em->getRDBRepositoryByClass(Note::class)
            ->where([
                'parentType' => Opportunity::ENTITY_TYPE,
                'parentId' => $opportunityId,
                'type' => Note::TYPE_UPDATE,
            ])
            ->findOne();
        $this->assertNotNull($rawOppUpdateNote);
        $this->assertIsArray($rawOppUpdateNote->getData()->fields ?? null);
        $this->assertContains('amount', $rawOppUpdateNote->getData()->fields);
        $this->assertContains('closeDate', $rawOppUpdateNote->getData()->fields);

        // Restricted user: forbidden fields/values MUST be redacted in place from Update notes.
        $this->authenticate('stream-restricted-reader');

        $restrictedStream = $this->getInjectableFactory()->create(StreamRecordService::class);

        $restrictedAccountUpdate = $this->findSingleUpdateNote(
            $restrictedStream,
            Account::ENTITY_TYPE,
            $accountId
        );
        $restrictedAccountData = $restrictedAccountUpdate->getData();
        $this->assertIsArray($restrictedAccountData->fields ?? null);
        $this->assertNotContains('website', $restrictedAccountData->fields);
        $this->assertContains('type', $restrictedAccountData->fields);

        $this->assertInstanceOf(stdClass::class, $restrictedAccountData->attributes ?? null);
        $this->assertInstanceOf(stdClass::class, $restrictedAccountData->attributes->was ?? null);
        $this->assertInstanceOf(stdClass::class, $restrictedAccountData->attributes->became ?? null);
        $this->assertObjectNotHasProperty('website', $restrictedAccountData->attributes->was);
        $this->assertObjectNotHasProperty('website', $restrictedAccountData->attributes->became);
        $this->assertSame('Customer', $restrictedAccountData->attributes->was->type ?? null);
        $this->assertSame('Partner', $restrictedAccountData->attributes->became->type ?? null);

        $serializedAccountData = json_encode($restrictedAccountData);
        $this->assertIsString($serializedAccountData);
        $this->assertStringNotContainsString('old-secret-domain.example', $serializedAccountData);
        $this->assertStringNotContainsString('new-secret-domain.example', $serializedAccountData);

        $restrictedOppUpdate = $this->findSingleUpdateNote(
            $restrictedStream,
            Opportunity::ENTITY_TYPE,
            $opportunityId
        );
        $restrictedOppData = $restrictedOppUpdate->getData();
        $this->assertIsArray($restrictedOppData->fields ?? null);
        $this->assertNotContains('amount', $restrictedOppData->fields);
        $this->assertContains('closeDate', $restrictedOppData->fields);

        $this->assertInstanceOf(stdClass::class, $restrictedOppData->attributes ?? null);
        $this->assertInstanceOf(stdClass::class, $restrictedOppData->attributes->was ?? null);
        $this->assertInstanceOf(stdClass::class, $restrictedOppData->attributes->became ?? null);
        $this->assertObjectNotHasProperty('amount', $restrictedOppData->attributes->was);
        $this->assertObjectNotHasProperty('amountCurrency', $restrictedOppData->attributes->was);
        $this->assertObjectNotHasProperty('amount', $restrictedOppData->attributes->became);
        $this->assertObjectNotHasProperty('amountCurrency', $restrictedOppData->attributes->became);
        $this->assertSame('2026-06-01', $restrictedOppData->attributes->was->closeDate ?? null);
        $this->assertSame('2026-12-31', $restrictedOppData->attributes->became->closeDate ?? null);

        // Unrestricted user: MUST see both previously redacted fields intact (DB row was not mutated).
        $this->authenticate('stream-unrestricted-reader');

        $unrestrictedStream = $this->getInjectableFactory()->create(StreamRecordService::class);

        $unrestrictedAccountUpdate = $this->findSingleUpdateNote(
            $unrestrictedStream,
            Account::ENTITY_TYPE,
            $accountId
        );
        $unrestrictedAccountData = $unrestrictedAccountUpdate->getData();
        $this->assertIsArray($unrestrictedAccountData->fields ?? null);
        $this->assertContains('website', $unrestrictedAccountData->fields);
        $this->assertContains('type', $unrestrictedAccountData->fields);
        $this->assertSame(
            'https://old-secret-domain.example',
            $unrestrictedAccountData->attributes->was->website ?? null
        );
        $this->assertSame(
            'https://new-secret-domain.example',
            $unrestrictedAccountData->attributes->became->website ?? null
        );

        $unrestrictedOppUpdate = $this->findSingleUpdateNote(
            $unrestrictedStream,
            Opportunity::ENTITY_TYPE,
            $opportunityId
        );
        $unrestrictedOppData = $unrestrictedOppUpdate->getData();
        $this->assertIsArray($unrestrictedOppData->fields ?? null);
        $this->assertContains('amount', $unrestrictedOppData->fields);
        $this->assertContains('closeDate', $unrestrictedOppData->fields);
        $wasAmount = $unrestrictedOppData->attributes->was->amount ?? null;
        $becameAmount = $unrestrictedOppData->attributes->became->amount ?? null;
        $this->assertIsNumeric($wasAmount);
        $this->assertIsNumeric($becameAmount);
        $this->assertSame(10000.0, (float) $wasAmount);
        $this->assertSame(250000.0, (float) $becameAmount);
        } finally {
            $this->authenticate();
            $cleanupMeta = $this->getMetadata();
            $cleanupMeta->clearChanges();
            $cleanupMeta->delete('entityDefs', Account::ENTITY_TYPE, ['fields.website']);
            $cleanupMeta->save();
            $this->getDataManager()->clearCache();
        }

        $this->assertFalse(
            $this->getFileManager()->isFile($customAccountMetaRelPath),
            'Temporary custom entityDefs/Account.json override must be cleanly removed after stream redaction test.'
        );
    }

    /**
     * Negative stream ACL boundary: a user granted `Account read=all` but `stream=no` MUST be able
     * to read the Account record while `Acl::checkEntityStream()` and `StreamRecordService::find()`
     * deny stream access with Forbidden.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testStreamRecordServiceDeniesAccessWhenReadAllButStreamNo(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Stream Denied ACL Account',
        ]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($account)
            ->setPost('Confidential stream post on read-only account');
        $em->saveEntity($note);

        $this->createUser('stream-no-reader', [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $accountId = $account->getId();

        $this->authenticate('stream-no-reader');

        $acl = $this->getContainer()->getByClass(Acl::class);
        $reloadedAccount = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->getById($accountId);

        $this->assertNotNull($reloadedAccount);
        $this->assertTrue($acl->checkEntityRead($reloadedAccount));
        $this->assertFalse($acl->checkEntityStream($reloadedAccount));

        // Positive control: direct Account read succeeds.
        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);
        $readEntity = $accountService->read($accountId, ReadParams::create())->getEntity();
        $this->assertSame($accountId, $readEntity->getId());

        // Negative control: stream listing is strictly forbidden.
        $streamService = $this->getInjectableFactory()->create(StreamRecordService::class);
        $this->assertForbiddenThrown(
            static function () use ($streamService, $accountId): void {
                $streamService->find(Account::ENTITY_TYPE, $accountId, SearchParams::create());
            }
        );
    }

    /**
     * Regression test for commit 87494ba91d: Email `inFolder = 'inbox'` filter MUST exclude ALL
     * group folder emails (`groupFolderId IS NULL`), including group folder emails belonging to
     * folders outside the user's own teams.
     *
     * On 87494ba91d~1, InFolder::convertInbox() used
     * `OR(groupFolderId IS NULL, groupFolderId NOT IN $userAccessibleGroupFolderIds)`, which
     * leaked emails placed in any GroupEmailFolder not accessible to the user straight into
     * their personal inbox.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testEmailInboxFilterExcludesGroupFolderEmails(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Email Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Email Team B']);

        $sender = $this->createUser('email-folder-sender');

        $recipient = $this->createUser([
            'userName' => 'email-inbox-recipient',
            'lastName' => 'InboxRecipient',
            'emailAddress' => 'inbox-recipient@example.com',
            'defaultTeamId' => $teamA->getId(),
            'teamsIds' => [$teamA->getId()],
        ], [
            'data' => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $ownTeamGroupFolder = $em->createEntity(GroupEmailFolder::ENTITY_TYPE, [
            'name' => 'Team A Shared Inbox',
            'teamsIds' => [$teamA->getId()],
        ]);

        $otherTeamGroupFolder = $em->createEntity(GroupEmailFolder::ENTITY_TYPE, [
            'name' => 'Team B Shared Inbox',
            'teamsIds' => [$teamB->getId()],
        ]);

        // Email A: true personal inbox email (groupFolderId = null).
        $personalInboxEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Personal Inbox Email',
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'external-customer@example.com',
            'usersIds' => [$recipient->getId()],
            'groupFolderId' => null,
        ], [SaveOption::CREATED_BY_ID => $sender->getId()]);

        // Email B: archived email in another team's GroupEmailFolder (leaked into inbox on 87494ba91d~1).
        $otherTeamGroupEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Other Team Group Folder Email',
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'external-customer@example.com',
            'usersIds' => [$recipient->getId()],
            'groupFolderId' => $otherTeamGroupFolder->getId(),
        ], [SaveOption::CREATED_BY_ID => $sender->getId()]);

        // Email C: archived email in user's own team GroupEmailFolder.
        $ownTeamGroupEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Own Team Group Folder Email',
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'external-customer@example.com',
            'usersIds' => [$recipient->getId()],
            'groupFolderId' => $ownTeamGroupFolder->getId(),
        ], [SaveOption::CREATED_BY_ID => $sender->getId()]);

        $personalEmailId = $personalInboxEmail->getId();
        $otherTeamEmailId = $otherTeamGroupEmail->getId();
        $ownTeamEmailId = $ownTeamGroupEmail->getId();
        $ownTeamFolderId = $ownTeamGroupFolder->getId();

        $this->authenticate('email-inbox-recipient');

        $emailService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Email::class);

        $inboxParams = SearchParams::create()->withWhere(
            WhereItem::fromRaw([
                'type' => 'inFolder',
                'attribute' => 'folderId',
                'value' => Folder::INBOX,
            ])
        );

        $inboxResult = $emailService->find($inboxParams);

        $inboxIds = [];

        foreach ($inboxResult->getCollection() as $email) {
            $inboxIds[] = $email->getId();
        }

        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $inboxResult->getTotal());
        $this->assertCount(1, $inboxIds);
        $this->assertSame([$personalEmailId], $inboxIds);
        $this->assertNotContains(
            $otherTeamEmailId,
            $inboxIds,
            'Group folder email from another team must not leak into personal inbox.'
        );
        $this->assertNotContains(
            $ownTeamEmailId,
            $inboxIds,
            'Group folder email from own team must not appear in personal inbox.'
        );

        // Positive control: querying the user's group folder returns Email C and excludes Email A.
        $groupFolderParams = SearchParams::create()->withWhere(
            WhereItem::fromRaw([
                'type' => 'inFolder',
                'attribute' => 'folderId',
                'value' => 'group:' . $ownTeamFolderId,
            ])
        );

        $groupResult = $emailService->find($groupFolderParams);

        $groupIds = [];

        foreach ($groupResult->getCollection() as $email) {
            $groupIds[] = $email->getId();
        }

        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $groupResult->getTotal());
        $this->assertCount(1, $groupIds);
        $this->assertSame([$ownTeamEmailId], $groupIds);
        $this->assertNotContains($personalEmailId, $groupIds);
    }

    /**
     * Regression test for commit 5be59190cb: TargetList\OptOutService::optOut() and cancelOptOut()
     * MUST enforce read ACL on the target entity (via EntityProvider::get()) in addition to edit
     * ACL on the TargetList.
     *
     * On 5be59190cb~1, both methods fetched the target via `$entityManager->getEntityById()`
     * directly without checking read ACL, allowing a user who could edit TargetList to opt out
     * or cancel opt-out on a Contact they had no read access to.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testTargetListOptOutEnforcesTargetEntityReadAcl(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'TargetList Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'TargetList Team B']);

        $userA = $this->createUser([
            'userName' => 'optout-authorized-a',
            'lastName' => 'AuthorizedA',
            'defaultTeamId' => $teamA->getId(),
            'teamsIds' => [$teamA->getId()],
        ], [
            'data' => [
                TargetList::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->createUser([
            'userName' => 'optout-restricted-b',
            'lastName' => 'RestrictedB',
            'defaultTeamId' => $teamB->getId(),
            'teamsIds' => [$teamB->getId()],
        ], [
            'data' => [
                TargetList::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Private',
            'lastName' => 'TargetContact',
            'assignedUserId' => $userA->getId(),
            'teamsIds' => [$teamA->getId()],
        ], [SaveOption::CREATED_BY_ID => $userA->getId()]);

        $targetList = $em->createEntity(TargetList::ENTITY_TYPE, [
            'name' => 'Marketing Campaign List',
        ], [SaveOption::CREATED_BY_ID => $userA->getId()]);

        $em->getRelation($targetList, 'contacts')->relate($contact);

        $targetListId = $targetList->getId();
        $contactId = $contact->getId();

        $this->assertTrue(
            $em->getRelation($targetList, 'contacts')->isRelated($contact),
            'Precondition: Contact must be linked to TargetList in contact_target_list join table.'
        );
        $this->assertFalse($this->isContactOptedOut($targetListId, $contactId));

        // User B can edit TargetList but has NO read access to Team A's Contact -> optOut MUST throw Forbidden.
        $this->authenticate('optout-restricted-b');

        $aclB = $this->getContainer()->getByClass(Acl::class);
        $freshTargetListB = $this->getEntityManager()
            ->getRDBRepositoryByClass(TargetList::class)
            ->getById($targetListId);
        $freshContactB = $this->getEntityManager()
            ->getRDBRepositoryByClass(Contact::class)
            ->getById($contactId);

        $this->assertNotNull($freshTargetListB);
        $this->assertNotNull($freshContactB);
        $this->assertTrue($aclB->checkEntityEdit($freshTargetListB));
        $this->assertFalse($aclB->checkEntityRead($freshContactB));

        $optOutServiceB = $this->getInjectableFactory()->create(OptOutService::class);

        $this->assertForbiddenThrown(
            static function () use ($optOutServiceB, $targetListId, $contactId): void {
                $optOutServiceB->optOut($targetListId, Contact::ENTITY_TYPE, $contactId);
            }
        );

        $this->assertFalse(
            $this->isContactOptedOut($targetListId, $contactId),
            'Join column optedOut must remain false after unauthorized optOut() attempt.'
        );

        // Authorized User A CAN opt out the Contact cleanly.
        $this->authenticate('optout-authorized-a');

        $optOutServiceA = $this->getInjectableFactory()->create(OptOutService::class);
        $optOutServiceA->optOut($targetListId, Contact::ENTITY_TYPE, $contactId);

        $this->assertTrue(
            $this->isContactOptedOut($targetListId, $contactId),
            'Authorized user must be able to opt out the Contact.'
        );

        // User B MUST also be denied cancelOptOut() on the unreadable Contact, leaving optedOut = true.
        $this->authenticate('optout-restricted-b');

        $optOutServiceBCancel = $this->getInjectableFactory()->create(OptOutService::class);

        $this->assertForbiddenThrown(
            static function () use ($optOutServiceBCancel, $targetListId, $contactId): void {
                $optOutServiceBCancel->cancelOptOut($targetListId, Contact::ENTITY_TYPE, $contactId);
            }
        );

        $this->assertTrue(
            $this->isContactOptedOut($targetListId, $contactId),
            'Join column optedOut must remain true after unauthorized cancelOptOut() attempt.'
        );

        // Authorized User A CAN cancel opt-out cleanly.
        $this->authenticate('optout-authorized-a');

        $optOutServiceACancel = $this->getInjectableFactory()->create(OptOutService::class);
        $optOutServiceACancel->cancelOptOut($targetListId, Contact::ENTITY_TYPE, $contactId);

        $this->assertFalse(
            $this->isContactOptedOut($targetListId, $contactId),
            'Authorized user must be able to cancel opt-out on the Contact.'
        );
    }

    /**
     * Verifies `Tools\Notification\Service::notifyAboutNote()` enforces scope-level `no` denials,
     * inactive user suppression (`isActive = false`), author-self suppression, and Portal
     * non-Email denials on real MariaDB, with positive controls for both active regular users and
     * active portal users on Case-linked Email notes.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNotificationServiceNotifyAboutNoteEnforcesScopeInactiveSelfAndPortalBoundaries(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Notif Baseline Account']);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Notif',
            'lastName' => 'PortalContact',
            'accountId' => $account->getId(),
        ]);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Notif Baseline Portal',
            'isActive' => true,
        ]);
        $caseObj = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Notif Baseline Case',
            'accountId' => $account->getId(),
            'contactId' => $contact->getId(),
        ]);

        $author = $this->createUser([
            'userName' => 'notif-note-author',
            'lastName' => 'Author',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $activeReader = $this->createUser([
            'userName' => 'notif-active-reader',
            'lastName' => 'ActiveReader',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $scopeNoUser = $this->createUser([
            'userName' => 'notif-scope-no-user',
            'lastName' => 'ScopeNoUser',
        ], [
            'data' => [
                Account::ENTITY_TYPE => false,
            ],
        ]);
        $inactiveUser = $this->createUser([
            'userName' => 'notif-inactive-user',
            'lastName' => 'InactiveUser',
            User::ATTR_IS_ACTIVE => false,
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $portalUser = $this->createUser([
            'userName' => 'notif-portal-user',
            'lastName' => 'PortalUser',
            'portalsIds' => [$portal->getId()],
            'contactId' => $contact->getId(),
            'accountsIds' => [$account->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], true);

        $accountNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $accountNote->set([
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'post' => 'Account update note for notification ACL check',
        ]);
        $em->saveEntity($accountNote, [SaveOption::CREATED_BY_ID => $author->getId()]);

        /** @var NotificationService $notificationService */
        $notificationService = $this->getInjectableFactory()->create(NotificationService::class);
        $notificationService->notifyAboutNote(
            [$author->getId(), $activeReader->getId(), $scopeNoUser->getId(), $inactiveUser->getId()],
            $accountNote,
        );

        $countNotifs = static function (string $userId, string $noteId) use ($em): int {
            return $em->getRDBRepositoryByClass(Notification::class)
                ->where([
                    'userId' => $userId,
                    'relatedType' => Note::ENTITY_TYPE,
                    'relatedId' => $noteId,
                ])
                ->count();
        };

        $this->assertSame(1, $countNotifs($activeReader->getId(), $accountNote->getId()), 'Active authorized user must receive Notification.');
        $persistedNotif = $em->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $activeReader->getId(),
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $accountNote->getId(),
            ])
            ->findOne();
        $this->assertNotNull($persistedNotif);
        $this->assertSame(Notification::TYPE_NOTE, $persistedNotif->getType());
        $this->assertSame(Account::ENTITY_TYPE, $persistedNotif->get('relatedParentType'));
        $this->assertSame($account->getId(), $persistedNotif->get('relatedParentId'));
        $notifData = $persistedNotif->get('data');
        $this->assertIsObject($notifData);
        $this->assertSame($accountNote->getId(), $notifData->noteId ?? null);

        $this->assertSame(0, $countNotifs($author->getId(), $accountNote->getId()), 'Note author must not receive self-notification.');
        $this->assertSame(0, $countNotifs($scopeNoUser->getId(), $accountNote->getId()), 'Scope=no user must receive 0 Notifications.');
        $this->assertSame(0, $countNotifs($inactiveUser->getId(), $accountNote->getId()), 'Inactive user must receive 0 Notifications.');

        // Regular user with Account read+stream=all but relatedType (Opportunity) scope=no MUST receive 0 Notifications.
        $noOppReader = $this->createUser([
            'userName' => 'notif-no-opp-reader',
            'lastName' => 'NoOppReader',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => false,
            ],
        ]);
        $opp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Notif Secret Opportunity',
            'accountId' => $account->getId(),
        ]);
        $oppRelatedNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $oppRelatedNote->set([
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'relatedType' => Opportunity::ENTITY_TYPE,
            'relatedId' => $opp->getId(),
        ]);
        $em->saveEntity($oppRelatedNote, [SaveOption::CREATED_BY_ID => $author->getId()]);
        $notificationService->notifyAboutNote([$noOppReader->getId()], $oppRelatedNote);
        $this->assertSame(
            0,
            $countNotifs($noOppReader->getId(), $oppRelatedNote->getId()),
            'Regular user with relatedType scope=no must receive 0 Notifications.'
        );

        // Portal user: non-Email relatedType on Case AND Email relatedType on non-Case (Account) MUST both be denied.
        $nonEmailCaseNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $nonEmailCaseNote->set([
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseObj->getId(),
            'relatedType' => Account::ENTITY_TYPE,
            'relatedId' => $account->getId(),
        ]);
        $em->saveEntity($nonEmailCaseNote, [SaveOption::CREATED_BY_ID => $author->getId()]);
        $notificationService->notifyAboutNote([$portalUser->getId()], $nonEmailCaseNote);
        $this->assertSame(
            0,
            $countNotifs($portalUser->getId(), $nonEmailCaseNote->getId()),
            'Portal user must not receive Notification for non-Email relatedType Note.'
        );

        $caseEmailRoleData = [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ];
        $emailSender = $this->createUser([
            'userName' => 'notif-email-sender',
            'lastName' => 'EmailSender',
        ], $caseEmailRoleData);
        $emailCreator = $this->createUser([
            'userName' => 'notif-email-creator',
            'lastName' => 'EmailCreator',
        ], $caseEmailRoleData);
        $caseEmailReader = $this->createUser([
            'userName' => 'notif-case-email-reader',
            'lastName' => 'CaseEmailReader',
        ], $caseEmailRoleData);
        $staffEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Staff Reply on Case',
            'status' => Email::STATUS_SENT,
            'accountId' => $account->getId(),
            'sentById' => $emailSender->getId(),
            'usersIds' => [
                $portalUser->getId(),
                $emailSender->getId(),
                $emailCreator->getId(),
                $caseEmailReader->getId(),
            ],
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseObj->getId(),
        ], [SaveOption::CREATED_BY_ID => $emailCreator->getId()]);
        $emailCaseNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $emailCaseNote->set([
            'type' => Note::TYPE_EMAIL_SENT,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseObj->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $staffEmail->getId(),
        ]);
        $em->saveEntity($emailCaseNote, [SaveOption::CREATED_BY_ID => '1']);
        // Self-suppression: Email sentById ($emailSender) and createdById ($emailCreator) MUST receive 0 Notifications,
        // while identically-privileged $caseEmailReader (regular positive control) & $portalUser each receive 1.
        $notificationService->notifyAboutNote(
            [$portalUser->getId(), $caseEmailReader->getId(), $emailSender->getId(), $emailCreator->getId()],
            $emailCaseNote
        );
        $this->assertSame(
            1,
            $countNotifs($portalUser->getId(), $emailCaseNote->getId()),
            'Positive control: Portal user must receive Notification for Email-related Case Note.'
        );
        $this->assertSame(
            1,
            $countNotifs($caseEmailReader->getId(), $emailCaseNote->getId()),
            'Positive control: Identically-privileged staff user must receive Notification for Email-related Case Note.'
        );
        $this->assertSame(
            0,
            $countNotifs($emailSender->getId(), $emailCaseNote->getId()),
            'Email sentById user must not receive self-notification.'
        );
        $this->assertSame(
            0,
            $countNotifs($emailCreator->getId(), $emailCaseNote->getId()),
            'Email createdById user must not receive self-notification.'
        );

        // Portal user: Email relatedType on non-Case parent (Account) MUST be denied.
        $emailAccountNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $emailAccountNote->set([
            'type' => Note::TYPE_EMAIL_SENT,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $staffEmail->getId(),
        ]);
        $em->saveEntity($emailAccountNote, [SaveOption::CREATED_BY_ID => '1']);
        $notificationService->notifyAboutNote([$portalUser->getId()], $emailAccountNote);
        $this->assertSame(
            0,
            $countNotifs($portalUser->getId(), $emailAccountNote->getId()),
            'Portal user must not receive Notification for Email-related Note on non-Case parent.'
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function findSingleUpdateNote(
        StreamRecordService $streamService,
        string $scope,
        string $recordId,
    ): Note {
        $result = $streamService->find($scope, $recordId, SearchParams::create());

        $updateNotes = [];

        foreach ($result->getCollection() as $note) {
            if ($note->getType() === Note::TYPE_UPDATE) {
                $updateNotes[] = $note;
            }
        }

        $this->assertCount(1, $updateNotes, "Expected exactly one Update stream note for $scope/$recordId.");

        return $updateNotes[0];
    }

    private function isContactOptedOut(string $targetListId, string $contactId): bool
    {
        $em = $this->getEntityManager();

        $targetList = $em->getRDBRepositoryByClass(TargetList::class)->getById($targetListId);
        $contact = $em->getRDBRepositoryByClass(Contact::class)->getById($contactId);

        $this->assertNotNull($targetList);
        $this->assertNotNull($contact);

        $relation = $em->getRelation($targetList, 'contacts');
        $this->assertTrue($relation->isRelated($contact));

        return (bool) $relation->getColumn($contact, 'optedOut');
    }

    private function assertForbiddenThrown(
        callable $callback,
        ?string $expectedMessageSubstring = null,
    ): Forbidden {
        $caught = null;

        try {
            $callback();
        } catch (Forbidden $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(Forbidden::class, $caught, 'Expected Forbidden (403) to be thrown.');
        $this->assertSame(403, $caught->getCode());

        if ($expectedMessageSubstring !== null) {
            $this->assertStringContainsString($expectedMessageSubstring, $caught->getMessage());
        }

        return $caught;
    }
}
