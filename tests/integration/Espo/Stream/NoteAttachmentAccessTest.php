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
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Tools\Stream\RecordService;
use tests\integration\Core\BaseTestCase;

class NoteAttachmentAccessTest extends BaseTestCase
{
    /**
     * An attachment of a stream post must require stream access to the post's parent,
     * not only read access.
     */
    public function testStreamAccessRequired(): void
    {
        $em = $this->getEntityManager();

        $poster = $this->createUser('poster');

        $noStreamUser = $this->createUser('noStream', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $streamUser = $this->createUser('stream', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Test']);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($account)
            ->setType(Note::TYPE_POST)
            ->setPost('Test.');
        $em->saveEntity($note, [SaveOption::CREATED_BY_ID => $poster->getId()]);

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('test.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField(Note::FIELD_ATTACHMENTS)
            ->setParent($note);
        $em->saveEntity($attachment, [SaveOption::CREATED_BY_ID => $poster->getId()]);

        $noStreamUser = $em->getRDBRepositoryByClass(User::class)->getById($noStreamUser->getId());
        $streamUser = $em->getRDBRepositoryByClass(User::class)->getById($streamUser->getId());

        $this->assertNotNull($noStreamUser);
        $this->assertNotNull($streamUser);

        $aclManager = $this->getContainer()->getByClass(AclManager::class);

        $this->assertTrue($aclManager->checkEntityRead($noStreamUser, $account));
        $this->assertFalse($aclManager->checkEntityStream($noStreamUser, $account));

        $this->assertFalse($aclManager->checkEntityRead($noStreamUser, $note));
        $this->assertFalse($aclManager->checkEntityRead($noStreamUser, $attachment));

        $this->assertTrue($aclManager->checkEntityRead($streamUser, $note));
        $this->assertTrue($aclManager->checkEntityRead($streamUser, $attachment));
    }

    /**
     * Attachments on EmailReceived notes must require Email read and Email.attachments field ACL.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testEmailNoteAttachmentRequiresEmailReadAndFieldAcl(): void
    {
        $em = $this->getEntityManager();

        $poster = $this->createUser('email-note-poster');

        $noEmailReadUser = $this->createUser('no-email-read', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
            ],
        ]);

        $noEmailAttachmentsFieldUser = $this->createUser('no-email-attachments-field', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    'attachments' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $allowedUser = $this->createUser('email-attachments-allowed', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [Field::NAME => 'Email Attachment Case']);

        $email = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Sensitive Email',
            'status' => Email::STATUS_ARCHIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ]);

        $emailNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($case)
            ->setRelated($email)
            ->setType(Note::TYPE_EMAIL_RECEIVED)
            ->setPost('Email content');
        $em->saveEntity($emailNote, [SaveOption::CREATED_BY_ID => $poster->getId()]);

        $emailAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('invoice.pdf')
            ->setType('application/pdf')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField(Note::FIELD_ATTACHMENTS)
            ->setParent($emailNote);
        $em->saveEntity($emailAttachment, [SaveOption::CREATED_BY_ID => $poster->getId()]);

        $noEmailReadUser = $em->getRDBRepositoryByClass(User::class)->getById($noEmailReadUser->getId());
        $noEmailAttachmentsFieldUser = $em->getRDBRepositoryByClass(User::class)->getById($noEmailAttachmentsFieldUser->getId());
        $allowedUser = $em->getRDBRepositoryByClass(User::class)->getById($allowedUser->getId());

        $this->assertNotNull($noEmailReadUser);
        $this->assertNotNull($noEmailAttachmentsFieldUser);
        $this->assertNotNull($allowedUser);

        $aclManager = $this->getContainer()->getByClass(AclManager::class);

        $this->assertFalse($aclManager->checkEntityRead($noEmailReadUser, $emailNote));
        $this->assertFalse($aclManager->checkEntityRead($noEmailReadUser, $emailAttachment));

        $this->assertTrue($aclManager->checkEntityRead($noEmailAttachmentsFieldUser, $emailNote));
        $this->assertFalse($aclManager->checkEntityRead($noEmailAttachmentsFieldUser, $emailAttachment));

        $this->assertTrue($aclManager->checkEntityRead($allowedUser, $emailNote));
        $this->assertTrue($aclManager->checkEntityRead($allowedUser, $emailAttachment));

        // Stream findAttachments() must enforce the same Email read and Email.attachments field ACL.
        $this->auth(userName: 'no-email-read');
        $this->reCreateApplication(reuse: true);
        $noEmailReadResult = $this->getInjectableFactory()
            ->create(RecordService::class)
            ->findAttachments($case, SearchParams::create());
        $this->assertSame(0, $noEmailReadResult->getTotal());
        $this->assertCount(0, $noEmailReadResult->getCollection());

        $this->auth(userName: 'no-email-attachments-field');
        $this->reCreateApplication(reuse: true);
        $noFieldResult = $this->getInjectableFactory()
            ->create(RecordService::class)
            ->findAttachments($case, SearchParams::create());
        $this->assertSame(0, $noFieldResult->getTotal());
        $this->assertCount(0, $noFieldResult->getCollection());

        $this->auth(userName: 'email-attachments-allowed');
        $this->reCreateApplication(reuse: true);
        $allowedResult = $this->getInjectableFactory()
            ->create(RecordService::class)
            ->findAttachments($case, SearchParams::create());
        $this->assertSame(1, $allowedResult->getTotal());
        $this->assertSame([$emailAttachment->getId()], $this->extractAttachmentIds($allowedResult->getCollection()));
    }

    /**
     * Denying Note.attachments field ACL blocks direct Attachment read and stream findAttachments().
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNoteAttachmentsFieldAclBlocksAccessAndFindAttachments(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('note-attachments-field-viewer', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [Field::NAME => 'Note Field ACL Case']);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($case)
            ->setType(Note::TYPE_POST)
            ->setPost('Post with attachment');
        $em->saveEntity($note);

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('confidential.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField(Note::FIELD_ATTACHMENTS)
            ->setParent($note);
        $em->saveEntity($attachment);

        $this->getMetadata()->set('app', 'acl', [
            'mandatory' => [
                'scopeFieldLevel' => [
                    Note::ENTITY_TYPE => [
                        Note::FIELD_ATTACHMENTS => false,
                    ],
                ],
            ],
        ]);
        $this->getMetadata()->save();

        try {
            $this->reCreateApplication(reuse: true);

            // Admin positive control.
            $adminRecordService = $this->getInjectableFactory()->create(RecordService::class);
            $adminResult = $adminRecordService->findAttachments($case, SearchParams::create());
            $this->assertSame(1, $adminResult->getTotal());
            $this->assertSame([$attachment->getId()], $this->extractAttachmentIds($adminResult->getCollection()));
            $this->assertTrue($this->getContainer()->getByClass(Acl::class)->checkEntityRead($attachment));

            // Non-admin with Note.attachments forbidden.
            $this->auth(userName: 'note-attachments-field-viewer');
            $this->reCreateApplication(reuse: true);

            $this->assertFalse($this->getContainer()->getByClass(Acl::class)->checkEntityRead($attachment));

            $viewerResult = $this->getInjectableFactory()
                ->create(RecordService::class)
                ->findAttachments($case, SearchParams::create());
            $this->assertSame(0, $viewerResult->getTotal());
            $this->assertCount(0, $viewerResult->getCollection());
        } finally {
            $this->auth(userName: 'admin');
            $this->reCreateApplication(reuse: true);
            $this->getMetadata()->delete('app', 'acl', ['mandatory.scopeFieldLevel.Note']);
            $this->getMetadata()->save();
        }
    }

    /**
     * Revoking access to a parent Case/Account must revoke the original uploader's attachment access.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRevokedParentAccessDoesNotFallthroughToUploader(): void
    {
        $em = $this->getEntityManager();

        $uploader = $this->createUser('revoked-uploader', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);
        $otherOwner = $this->createUser('other-owner');

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Reassigned Case',
            'assignedUserId' => $uploader->getId(),
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Reassigned Account',
            'assignedUserId' => $uploader->getId(),
        ]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($case)
            ->setType(Note::TYPE_POST)
            ->setPost('Uploader note');
        $em->saveEntity($note, [SaveOption::CREATED_BY_ID => $uploader->getId()]);

        $caseAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('case-doc.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('attachments')
            ->setParent($case);
        $em->saveEntity($caseAttachment, [SaveOption::CREATED_BY_ID => $uploader->getId()]);

        $accountAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('account-doc.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setRelated($account);
        $em->saveEntity($accountAttachment, [SaveOption::CREATED_BY_ID => $uploader->getId()]);

        $noteAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('note-doc.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField(Note::FIELD_ATTACHMENTS)
            ->setParent($note);
        $em->saveEntity($noteAttachment, [SaveOption::CREATED_BY_ID => $uploader->getId()]);

        $uploader = $em->getRDBRepositoryByClass(User::class)->getById($uploader->getId());
        $this->assertNotNull($uploader);

        $aclManager = $this->getContainer()->getByClass(AclManager::class);

        // Positive control while uploader still owns the parent records.
        $this->assertTrue($aclManager->checkEntityRead($uploader, $caseAttachment));
        $this->assertTrue($aclManager->checkEntityRead($uploader, $accountAttachment));
        $this->assertTrue($aclManager->checkEntityRead($uploader, $noteAttachment));

        // Revoke ownership by reassigning Case (and clearing auto-added collaborators) and Account to another user.
        $case->set('assignedUserId', $otherOwner->getId());
        $case->set('collaboratorsIds', []);
        $em->saveEntity($case);

        $account->set('assignedUserId', $otherOwner->getId());
        $em->saveEntity($account);

        $this->assertFalse($aclManager->checkEntityRead($uploader, $case));
        $this->assertFalse($aclManager->checkEntityRead($uploader, $account));

        $this->assertFalse($aclManager->checkEntityRead($uploader, $caseAttachment));
        $this->assertFalse($aclManager->checkEntityRead($uploader, $accountAttachment));
        $this->assertFalse($aclManager->checkEntityRead($uploader, $noteAttachment));
    }

    /**
     * Portal user session isolates TARGET_PORTALS attachments by active portalId,
     * blocks internal notes, redacts internal staff createdByName in findAttachments(),
     * and enforces Note.attachments field ACL.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalCrossPortalAttachmentIsolationAndFindAttachmentsSanitization(): void
    {
        $em = $this->getEntityManager();

        $staffUser = $this->createUser([
            User::FIELD_USER_NAME => 'staff-secret-author',
            'firstName' => 'Secret',
            'lastName' => 'StaffAgent',
        ]);

        $this->createUser('restricted-internal-viewer', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $this->createUser('full-internal-viewer', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $portalA = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Portal A',
            'isActive' => true,
        ], [SaveOption::SILENT => true]);

        $portalB = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Portal B',
            'isActive' => true,
        ], [SaveOption::SILENT => true]);

        $inactivePortal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Inactive Portal C',
            'isActive' => false,
        ], [SaveOption::SILENT => true]);

        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            Field::NAME => 'Portal Attachment Role',
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => 'account',
                    Table::ACTION_STREAM => 'account',
                ],
            ],
        ], [SaveOption::SILENT => true]);

        $em->getRDBRepositoryByClass(Portal::class)->getRelation($portalA, 'portalRoles')->relate($portalRole);
        $em->getRDBRepositoryByClass(Portal::class)->getRelation($portalB, 'portalRoles')->relate($portalRole);
        $em->getRDBRepositoryByClass(Portal::class)->getRelation($inactivePortal, 'portalRoles')->relate($portalRole);

        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Portal Client Account']);
        $otherAccount = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Other Client Account']);

        $portalUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal-attachment-user',
            'firstName' => 'Portal',
            'lastName' => 'Customer',
            'portalsIds' => [$portalA->getId(), $portalB->getId(), $inactivePortal->getId()],
            'accountsIds' => [$account->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => 'account',
                    Table::ACTION_STREAM => 'account',
                ],
            ],
        ], isPortal: true);

        // Standalone TARGET_PORTALS notes and attachments.
        $portalANote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $portalANote->setType(Note::TYPE_POST);
        $portalANote->set([
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portalA->getId()],
            'isInternal' => false,
            'post' => 'Portal A Announcement',
        ]);
        $em->saveEntity($portalANote, [SaveOption::CREATED_BY_ID => $staffUser->getId()]);

        $portalAAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('portal-a.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField(Note::FIELD_ATTACHMENTS)
            ->setParent($portalANote);
        $em->saveEntity($portalAAttachment, [SaveOption::CREATED_BY_ID => $staffUser->getId()]);

        $portalBNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $portalBNote->setType(Note::TYPE_POST);
        $portalBNote->set([
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portalB->getId()],
            'isInternal' => false,
            'post' => 'Portal B Announcement',
        ]);
        $em->saveEntity($portalBNote, [SaveOption::CREATED_BY_ID => $staffUser->getId()]);

        $portalBAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('portal-b.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField(Note::FIELD_ATTACHMENTS)
            ->setParent($portalBNote);
        $em->saveEntity($portalBAttachment, [SaveOption::CREATED_BY_ID => $staffUser->getId()]);

        $inactivePortalNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $inactivePortalNote->setType(Note::TYPE_POST);
        $inactivePortalNote->set([
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$inactivePortal->getId()],
            'isInternal' => false,
            'post' => 'Inactive Portal Announcement',
        ]);
        $em->saveEntity($inactivePortalNote, [SaveOption::CREATED_BY_ID => $staffUser->getId()]);

        $inactivePortalAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('portal-c.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField(Note::FIELD_ATTACHMENTS)
            ->setParent($inactivePortalNote);
        $em->saveEntity($inactivePortalAttachment, [SaveOption::CREATED_BY_ID => $staffUser->getId()]);

        // Case stream notes: staff public, staff internal, portal own.
        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal Stream Case',
            'accountId' => $account->getId(),
        ]);

        $staffPublicNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($case)
            ->setType(Note::TYPE_POST)
            ->setPost('Public staff reply');
        $em->saveEntity($staffPublicNote, [SaveOption::CREATED_BY_ID => $staffUser->getId()]);

        $staffPublicAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('staff-public.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField(Note::FIELD_ATTACHMENTS)
            ->setParent($staffPublicNote);
        $em->saveEntity($staffPublicAttachment, [SaveOption::CREATED_BY_ID => $staffUser->getId()]);

        $staffInternalNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($case)
            ->setType(Note::TYPE_POST)
            ->setIsInternal(true)
            ->setPost('Internal staff note');
        $em->saveEntity($staffInternalNote, [SaveOption::CREATED_BY_ID => $staffUser->getId()]);

        $staffInternalAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('staff-internal.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField(Note::FIELD_ATTACHMENTS)
            ->setParent($staffInternalNote);
        $em->saveEntity($staffInternalAttachment, [SaveOption::CREATED_BY_ID => $staffUser->getId()]);

        $portalOwnNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($case)
            ->setType(Note::TYPE_POST)
            ->setPost('Portal customer reply');
        $em->saveEntity($portalOwnNote, [SaveOption::CREATED_BY_ID => $portalUser->getId()]);

        $portalOwnAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('portal-own.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField(Note::FIELD_ATTACHMENTS)
            ->setParent($portalOwnNote);
        $em->saveEntity($portalOwnAttachment, [SaveOption::CREATED_BY_ID => $portalUser->getId()]);

        // Revoked Case attachment uploaded by portalUser.
        $revokedCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Moved Away Case',
            'accountId' => $otherAccount->getId(),
        ]);
        $revokedCaseAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('moved-case.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('attachments')
            ->setParent($revokedCase);
        $em->saveEntity($revokedCaseAttachment, [SaveOption::CREATED_BY_ID => $portalUser->getId()]);

        // Authenticate portal user on Portal A session.
        $this->auth(userName: 'portal-attachment-user', portalId: $portalA->getId());
        $portalApp = $this->createApplication(portalId: $portalA->getId(), reuse: true);
        $this->setApplication($portalApp);

        $portalAcl = $this->getContainer()->getByClass(Acl::class);

        // Active-session cross-portal isolation + internal note + revoked Case checks.
        $this->assertTrue($portalAcl->checkEntityRead($portalAAttachment));
        $this->assertFalse($portalAcl->checkEntityRead($portalBAttachment));
        $this->assertFalse($portalAcl->checkEntityRead($inactivePortalAttachment));
        $this->assertFalse($portalAcl->checkEntityRead($staffInternalAttachment));
        $this->assertFalse($portalAcl->checkEntityRead($revokedCaseAttachment));
        $this->assertTrue($portalAcl->checkEntityRead($staffPublicAttachment));
        $this->assertTrue($portalAcl->checkEntityRead($portalOwnAttachment));

        // Portal findAttachments(): redacts internal staff createdByName, preserves own name, hides internal note attachment.
        $portalStreamService = $this->getInjectableFactory()->create(RecordService::class);
        $portalAttachmentsResult = $portalStreamService->findAttachments($case, SearchParams::create());

        $this->assertSame(2, $portalAttachmentsResult->getTotal());

        $byId = [];

        foreach ($portalAttachmentsResult->getCollection() as $item) {
            $byId[$item->getId()] = $item;
        }

        $this->assertArrayHasKey($staffPublicAttachment->getId(), $byId);
        $this->assertArrayHasKey($portalOwnAttachment->getId(), $byId);
        $this->assertArrayNotHasKey($staffInternalAttachment->getId(), $byId);

        $this->assertNull($byId[$staffPublicAttachment->getId()]->get('createdByName'));
        $this->assertSame('Portal Customer', $byId[$portalOwnAttachment->getId()]->get('createdByName'));

        // Restricted internal user (User.read = own) must also have staff createdByName redacted.
        $this->auth(userName: 'restricted-internal-viewer');
        $this->reCreateApplication(reuse: true);

        $restrictedResult = $this->getInjectableFactory()
            ->create(RecordService::class)
            ->findAttachments($case, SearchParams::create());
        $restrictedById = [];

        foreach ($restrictedResult->getCollection() as $item) {
            $restrictedById[$item->getId()] = $item;
        }

        $this->assertArrayHasKey($staffPublicAttachment->getId(), $restrictedById);
        $this->assertNull($restrictedById[$staffPublicAttachment->getId()]->get('createdByName'));

        // Full internal user positive control: sees staff createdByName.
        $this->auth(userName: 'full-internal-viewer');
        $this->reCreateApplication(reuse: true);

        $fullResult = $this->getInjectableFactory()
            ->create(RecordService::class)
            ->findAttachments($case, SearchParams::create());
        $fullById = [];

        foreach ($fullResult->getCollection() as $item) {
            $fullById[$item->getId()] = $item;
        }

        $this->assertArrayHasKey($staffPublicAttachment->getId(), $fullById);
        $this->assertSame('Secret StaffAgent', $fullById[$staffPublicAttachment->getId()]->get('createdByName'));

        // Portal Note.attachments field ACL hides attachments in portal findAttachments() and direct read.
        $this->auth(userName: 'admin');
        $this->reCreateApplication(reuse: true);
        $this->getMetadata()->set('app', 'aclPortal', [
            'mandatory' => [
                'scopeFieldLevel' => [
                    Note::ENTITY_TYPE => [
                        Note::FIELD_ATTACHMENTS => false,
                    ],
                ],
            ],
        ]);
        $this->getMetadata()->save();

        try {
            $this->auth(userName: 'portal-attachment-user', portalId: $portalA->getId());
            $portalApp2 = $this->createApplication(portalId: $portalA->getId(), reuse: true);
            $this->setApplication($portalApp2);

            $this->assertFalse($this->getContainer()->getByClass(Acl::class)->checkEntityRead($staffPublicAttachment));

            $portalNoFieldResult = $this->getInjectableFactory()
                ->create(RecordService::class)
                ->findAttachments($case, SearchParams::create());
            $this->assertSame(0, $portalNoFieldResult->getTotal());
            $this->assertCount(0, $portalNoFieldResult->getCollection());
        } finally {
            $this->auth(userName: 'admin');
            $this->reCreateApplication(reuse: true);
            $this->getMetadata()->delete('app', 'aclPortal', ['mandatory.scopeFieldLevel.Note.' . Note::FIELD_ATTACHMENTS]);
            $this->getMetadata()->save();
        }
    }

    /**
     * findAttachments() must block SQL where/orderBy side-channels targeting redacted createdByName
     * and arbitrary createdBy.* User attributes, while preserving legitimate filtering/sorting for authorized users.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testFindAttachmentsBlocksCreatedByWhereAndOrderBySideChannels(): void
    {
        $em = $this->getEntityManager();

        $this->createUser([
            User::FIELD_USER_NAME => 'att-sidechannel-admin',
            User::FIELD_TYPE => User::TYPE_ADMIN,
        ]);

        $activeStaffA = $this->createUser([
            User::FIELD_USER_NAME => 'att-sidechannel-staff-a',
            'firstName' => 'Aaa',
            'lastName' => 'VisibleStaff',
            'isActive' => true,
        ]);

        $superAdmin = $this->createUser([
            User::FIELD_USER_NAME => 'att-sidechannel-superadmin',
            'firstName' => 'Bbb',
            'lastName' => 'SuperAdmin',
            User::FIELD_TYPE => User::TYPE_SUPER_ADMIN,
            'isActive' => true,
        ]);

        $inactiveStaff = $this->createUser([
            User::FIELD_USER_NAME => 'att-sidechannel-inactive',
            'firstName' => 'Mmm',
            'lastName' => 'InactiveStaff',
            'isActive' => false,
        ]);

        $activeStaffZ = $this->createUser([
            User::FIELD_USER_NAME => 'att-sidechannel-staff-z',
            'firstName' => 'Zzz',
            'lastName' => 'VisibleStaff',
            'isActive' => true,
        ]);

        $this->createUser('att-own-user-viewer', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $this->createUser('att-all-user-no-name', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Field::NAME => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->createUser('att-all-user-viewer', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'SideChannel Account']);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'SideChannel Portal']);

        $this->createUser([
            User::FIELD_USER_NAME => 'att-sidechannel-portal',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$account->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'SideChannel Case',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        $createNoteAttachment = static function (User $author, string $fileName) use ($em, $case): Attachment {
            $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
                ->setParent($case)
                ->setType(Note::TYPE_POST)
                ->setPost("Note for {$fileName}");
            $em->saveEntity($note, [SaveOption::CREATED_BY_ID => $author->getId(), SaveOption::SILENT => true]);

            $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
                ->setName($fileName)
                ->setType('text/plain')
                ->setRole(Attachment::ROLE_ATTACHMENT)
                ->setTargetField(Note::FIELD_ATTACHMENTS)
                ->setParent($note);
            $em->saveEntity($attachment, [SaveOption::CREATED_BY_ID => $author->getId()]);

            return $attachment;
        };

        $staffAAttachment = $createNoteAttachment($activeStaffA, 'staff-a-report.txt');
        $superAdminAttachment = $createNoteAttachment($superAdmin, 'superadmin-report.txt');
        $inactiveAttachment = $createNoteAttachment($inactiveStaff, 'inactive-report.txt');
        $staffZAttachment = $createNoteAttachment($activeStaffZ, 'staff-z-report.txt');

        $whereCreatedByName = SearchParams::create()->withWhere(
            Item::fromRaw(['type' => 'startsWith', 'attribute' => 'createdByName', 'value' => 'Zzz'])
        );
        $whereNestedOr = SearchParams::create()->withWhere(
            Item::fromRaw([
                'type' => 'or',
                'value' => [
                    ['type' => 'startsWith', 'attribute' => 'createdByName', 'value' => 'Zzz'],
                ],
            ])
        );
        $whereNestedAnd = SearchParams::create()->withWhere(
            Item::fromRaw([
                'type' => 'and',
                'value' => [
                    ['type' => 'startsWith', 'attribute' => 'createdByName', 'value' => 'Zzz'],
                ],
            ])
        );
        $whereNestedNot = SearchParams::create()->withWhere(
            Item::fromRaw([
                'type' => 'not',
                'value' => [
                    ['type' => 'startsWith', 'attribute' => 'createdByName', 'value' => 'Zzz'],
                ],
            ])
        );
        $whereNestedSubQueryIn = SearchParams::create()->withWhere(
            Item::fromRaw([
                'type' => 'subQueryIn',
                'value' => [
                    ['type' => 'startsWith', 'attribute' => 'createdByName', 'value' => 'Zzz'],
                ],
            ])
        );
        $whereNestedSubQueryNotIn = SearchParams::create()->withWhere(
            Item::fromRaw([
                'type' => 'subQueryNotIn',
                'value' => [
                    ['type' => 'startsWith', 'attribute' => 'createdByName', 'value' => 'Zzz'],
                ],
            ])
        );
        $whereCreatedByUserName = SearchParams::create()->withWhere(
            Item::fromRaw(['type' => 'equals', 'attribute' => 'createdBy.userName', 'value' => 'att-sidechannel-staff-z'])
        );
        $whereCreatedByFirstName = SearchParams::create()->withWhere(
            Item::fromRaw(['type' => 'equals', 'attribute' => 'createdBy.firstName', 'value' => 'Zzz'])
        );
        $whereLegacyFieldCreatedByName = SearchParams::create()->withWhere(
            Item::fromRaw([
                'type' => 'and',
                'value' => [
                    ['type' => 'startsWith', 'field' => 'createdByName', 'value' => 'Bbb'],
                ],
            ])
        );
        $whereLegacyFieldCreatedByUserName = SearchParams::create()->withWhere(
            Item::fromRaw([
                'type' => 'and',
                'value' => [
                    ['type' => 'equals', 'field' => 'createdBy.userName', 'value' => 'att-sidechannel-superadmin'],
                ],
            ])
        );
        $orderByCreatedByAsc = SearchParams::create()->withOrderBy('createdBy')->withOrder(SearchParams::ORDER_ASC);
        $orderByCreatedByDesc = SearchParams::create()->withOrderBy('createdBy')->withOrder(SearchParams::ORDER_DESC);
        $orderByCreatedByNameAsc = SearchParams::create()->withOrderBy('createdByName')->withOrder(SearchParams::ORDER_ASC);

        $assertForbidden = function (RecordService $service, SearchParams $params, string $msg) use ($case): void {
            $threw = false;

            try {
                $service->findAttachments($case, $params);
            } catch (Forbidden) {
                $threw = true;
            }

            $this->assertTrue($threw, $msg);
        };

        // 1. Portal user: all createdByName (incl. and/or/not/subQuery*) / createdBy.* filters and orderBy MUST throw Forbidden.
        $this->auth(userName: 'att-sidechannel-portal', portalId: $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($portalApp);

        $portalService = $this->getInjectableFactory()->create(RecordService::class);
        $assertForbidden($portalService, $whereCreatedByName, 'Portal must not filter attachments by createdByName.');
        $assertForbidden($portalService, $whereNestedOr, 'Portal must not nest or(createdByName) filter.');
        $assertForbidden($portalService, $whereNestedAnd, 'Portal must not nest and(createdByName) filter.');
        $assertForbidden($portalService, $whereNestedNot, 'Portal must not nest not(createdByName) filter.');
        $assertForbidden($portalService, $whereNestedSubQueryIn, 'Portal must not nest subQueryIn(createdByName) filter.');
        $assertForbidden($portalService, $whereNestedSubQueryNotIn, 'Portal must not nest subQueryNotIn(createdByName) filter.');
        $assertForbidden($portalService, $whereCreatedByUserName, 'Portal must not filter by createdBy.userName.');
        $assertForbidden($portalService, $whereCreatedByFirstName, 'Portal must not filter by createdBy.firstName.');
        $assertForbidden($portalService, $whereLegacyFieldCreatedByName, 'Portal must not bypass via legacy field=createdByName.');
        $assertForbidden($portalService, $whereLegacyFieldCreatedByUserName, 'Portal must not bypass via legacy field=createdBy.userName.');
        $assertForbidden($portalService, $orderByCreatedByAsc, 'Portal must not order attachments by createdBy.');
        $assertForbidden($portalService, $orderByCreatedByNameAsc, 'Portal must not order attachments by createdByName.');

        // 2. Internal User.read=own: all createdByName / createdBy.* filters and createdBy orderBy MUST throw Forbidden.
        $this->auth(userName: 'att-own-user-viewer');
        $this->reCreateApplication(reuse: true);
        $ownService = $this->getInjectableFactory()->create(RecordService::class);
        $assertForbidden($ownService, $whereCreatedByName, 'User.read=own must not filter by createdByName.');
        $assertForbidden($ownService, $whereNestedNot, 'User.read=own must not nest not(createdByName).');
        $assertForbidden($ownService, $whereCreatedByUserName, 'User.read=own must not filter by createdBy.userName.');
        $assertForbidden($ownService, $whereLegacyFieldCreatedByName, 'User.read=own must not bypass via legacy field=createdByName.');
        $assertForbidden($ownService, $orderByCreatedByAsc, 'User.read=own must not order by createdBy.');

        // 3. Internal User.read=all with User.name=no: blocked on createdByName / createdBy.* / orderBy=createdBy.
        $this->auth(userName: 'att-all-user-no-name');
        $this->reCreateApplication(reuse: true);
        $noNameService = $this->getInjectableFactory()->create(RecordService::class);
        $assertForbidden($noNameService, $whereCreatedByName, 'User.name=no must not filter by createdByName.');
        $assertForbidden($noNameService, $whereCreatedByFirstName, 'User.name=no must not filter by createdBy.firstName.');
        $assertForbidden($noNameService, $whereLegacyFieldCreatedByName, 'User.name=no must not bypass via legacy field=createdByName.');
        $assertForbidden($noNameService, $orderByCreatedByAsc, 'User.name=no must not order by createdBy.');

        // 4. Internal User.read=all with User.name=yes:
        //    - createdBy.* relation filter blocked;
        //    - createdByName filter finds active staff but MUST NOT oracle-probe inactive or super-admin;
        //    - orderBy=createdBy / createdByName MUST keep all 4 attachments AND sort redacted authors as NULL
        //      (never interleaved between Aaa and Zzz!).
        $this->auth(userName: 'att-all-user-viewer');
        $this->reCreateApplication(reuse: true);
        $allService = $this->getInjectableFactory()->create(RecordService::class);
        $assertForbidden($allService, $whereCreatedByUserName, 'Non-admin must not filter by createdBy.userName.');
        $assertForbidden($allService, $whereLegacyFieldCreatedByUserName, 'Non-admin must not bypass via legacy field=createdBy.userName.');

        $allLegacyFieldProbe = $allService->findAttachments($case, $whereLegacyFieldCreatedByName);
        $this->assertSame(0, $allLegacyFieldProbe->getTotal(), 'User.read=all must not probe super-admin via legacy field=createdByName.');
        $this->assertSame([], $this->extractAttachmentIds($allLegacyFieldProbe->getCollection()));

        $activeFound = $allService->findAttachments($case, $whereCreatedByName);
        $this->assertSame([$staffZAttachment->getId()], $this->extractAttachmentIds($activeFound->getCollection()));

        foreach (['Mmm', 'Bbb'] as $redactedPrefix) {
            $probe = $allService->findAttachments(
                $case,
                SearchParams::create()->withWhere(
                    Item::fromRaw(['type' => 'startsWith', 'attribute' => 'createdByName', 'value' => $redactedPrefix])
                )
            );
            $this->assertSame(0, $probe->getTotal(), "Must not probe redacted user prefix {$redactedPrefix}.");
            $this->assertSame([], $this->extractAttachmentIds($probe->getCollection()));
        }

        foreach ([$orderByCreatedByAsc, $orderByCreatedByNameAsc] as $ascOrderParams) {
            $orderedAsc = $allService->findAttachments($case, $ascOrderParams);
            $this->assertSame(4, $orderedAsc->getTotal());
            $ascIds = $this->extractAttachmentIds($orderedAsc->getCollection());
            $this->assertCount(4, $ascIds);
            // Redacted authors (superAdmin Bbb + inactive Mmm) MUST sort together as NULL (first 2 in ASC),
            // NEVER interleaved between Aaa and Zzz!
            $this->assertSame($staffAAttachment->getId(), $ascIds[2]);
            $this->assertSame($staffZAttachment->getId(), $ascIds[3]);
            $this->assertEqualsCanonicalizing(
                [$superAdminAttachment->getId(), $inactiveAttachment->getId()],
                [$ascIds[0], $ascIds[1]]
            );
        }

        $orderedDesc = $allService->findAttachments($case, $orderByCreatedByDesc);
        $this->assertSame(4, $orderedDesc->getTotal());
        $descIds = $this->extractAttachmentIds($orderedDesc->getCollection());
        // In DESC, visible authors sort first (Zzz, Aaa) and redacted NULLs sort last (indices 2..3).
        $this->assertSame($staffZAttachment->getId(), $descIds[0]);
        $this->assertSame($staffAAttachment->getId(), $descIds[1]);
        $this->assertEqualsCanonicalizing(
            [$superAdminAttachment->getId(), $inactiveAttachment->getId()],
            [$descIds[2], $descIds[3]]
        );

        // 5. Regular Admin (non-super-admin):
        //    - Positive control: sees active + inactive regular staff via createdByName;
        //    - Security check: MUST NOT probe super-admin via where[createdByName] or orderBy=createdBy!
        $this->auth(userName: 'att-sidechannel-admin');
        $this->reCreateApplication(reuse: true);
        $adminService = $this->getInjectableFactory()->create(RecordService::class);

        $adminActive = $adminService->findAttachments($case, $whereCreatedByName);
        $this->assertSame([$staffZAttachment->getId()], $this->extractAttachmentIds($adminActive->getCollection()));

        $adminInactive = $adminService->findAttachments(
            $case,
            SearchParams::create()->withWhere(
                Item::fromRaw(['type' => 'startsWith', 'attribute' => 'createdByName', 'value' => 'Mmm'])
            )
        );
        $this->assertSame([$inactiveAttachment->getId()], $this->extractAttachmentIds($adminInactive->getCollection()));

        $adminSuperProbe = $adminService->findAttachments(
            $case,
            SearchParams::create()->withWhere(
                Item::fromRaw(['type' => 'startsWith', 'attribute' => 'createdByName', 'value' => 'Bbb'])
            )
        );
        $this->assertSame(0, $adminSuperProbe->getTotal(), 'Regular admin must not probe super-admin createdByName.');
        $this->assertSame([], $this->extractAttachmentIds($adminSuperProbe->getCollection()));

        $adminLegacyFieldSuperProbe = $adminService->findAttachments($case, $whereLegacyFieldCreatedByName);
        $this->assertSame(0, $adminLegacyFieldSuperProbe->getTotal(), 'Regular admin must not probe super-admin via legacy field=createdByName.');
        $this->assertSame([], $this->extractAttachmentIds($adminLegacyFieldSuperProbe->getCollection()));
        $assertForbidden($adminService, $whereLegacyFieldCreatedByUserName, 'Regular admin must not bypass via legacy field=createdBy.userName.');

        $adminOrderedAsc = $adminService->findAttachments($case, $orderByCreatedByAsc);
        $this->assertSame(4, $adminOrderedAsc->getTotal());
        $adminAscIds = $this->extractAttachmentIds($adminOrderedAsc->getCollection());
        // For regular admin, superAdmin (Bbb) is redacted -> sorts first as NULL, then Aaa, Mmm, Zzz!
        $this->assertSame(
            [
                $superAdminAttachment->getId(),
                $staffAAttachment->getId(),
                $inactiveAttachment->getId(),
                $staffZAttachment->getId(),
            ],
            $adminAscIds
        );
    }

    /**
     * When a Note's related entity is deleted (so $note->getRelated() returns null),
     * attachment read ACL must fail closed for both internal and portal users.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNoteAttachmentWithDeletedRelatedEntityFailsClosed(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Deleted Related Account']);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Deleted Related Portal']);

        $internalUser = $this->createUser('att-del-rel-internal', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $portalUser = $this->createUser([
            User::FIELD_USER_NAME => 'att-del-rel-portal',
            'portalsIds' => [$portal->getId()],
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
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Deleted Related Case',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        $email = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Soon Deleted Email',
            'status' => Email::STATUS_ARCHIVED,
            'accountId' => $account->getId(),
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ], [SaveOption::SILENT => true]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($case)
            ->setRelated($email)
            ->setType(Note::TYPE_EMAIL_RECEIVED);
        $em->saveEntity($note, [SaveOption::SILENT => true]);

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('orphan-email-att.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField(Note::FIELD_ATTACHMENTS)
            ->setParent($note);
        $em->saveEntity($attachment, [SaveOption::CREATED_BY_ID => $internalUser->getId()]);

        // Positive control before Email deletion: internal user can read the attachment.
        $fetchedInternalUser = $em->getRDBRepositoryByClass(User::class)->getById($internalUser->getId());
        $this->assertNotNull($fetchedInternalUser);
        $aclManager = $this->getContainer()->getByClass(AclManager::class);
        $this->assertTrue($aclManager->checkEntityRead($fetchedInternalUser, $attachment));

        // Soft-delete the related Email.
        $em->removeEntity($email);

        // Internal user MUST now be denied (fail-closed, not falling through to uploader).
        $this->assertFalse($aclManager->checkEntityRead($fetchedInternalUser, $attachment));

        // Portal user MUST also be denied.
        $this->auth(userName: $portalUser->getUserName(), portalId: $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($portalApp);

        $portalAcl = $this->getContainer()->getByClass(Acl::class);
        $this->assertFalse($portalAcl->checkEntityRead($attachment));
    }

    /**
     * @param iterable<Attachment> $collection
     * @return string[]
     */
    private function extractAttachmentIds(iterable $collection): array
    {
        $ids = [];

        foreach ($collection as $attachment) {
            $ids[] = $attachment->getId();
        }

        return $ids;
    }
}
