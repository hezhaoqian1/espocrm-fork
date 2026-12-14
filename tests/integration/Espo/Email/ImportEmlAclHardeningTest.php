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

namespace tests\integration\Espo\Email;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Tools\Email\Api\PostImportEml;
use integration\Core\NoTransaction;
use tests\integration\Core\BaseTestCase;

class ImportEmlAclHardeningTest extends BaseTestCase
{
    #[NoTransaction]
    public function testImportEmlEnforcesParentInReplyToInboxDuplicateAndScopeAcl(): void
    {
        $em = $this->getEntityManager();
        /** @var FileStorageManager $fs */
        $fs = $this->getContainer()->get('fileStorageManager');

        $secretTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Secret Exec Team']);

        $admin = $this->createUser(
            [
                'userName' => 'eml_admin',
                'type' => User::TYPE_ADMIN,
                'emailAddress' => 'exec-admin@importeml-test.example',
            ],
            []
        );

        $victimUser = $this->createUser(
            ['userName' => 'eml_victim', 'emailAddress' => 'victim-inbox@importeml-test.example'],
            [Role::FIELD_DATA => ['Email' => ['read' => 'own', 'create' => 'yes']]]
        );

        $importerUser = $this->createUser(
            ['userName' => 'eml_importer', 'emailAddress' => 'importer@importeml-test.example'],
            [
                Role::FIELD_DATA => [
                    'Import' => true,
                    'Email' => ['create' => 'yes', 'read' => 'own', 'edit' => 'own', 'delete' => 'own'],
                    'Account' => ['read' => 'own'],
                    'Contact' => ['read' => 'own'],
                    'Lead' => ['read' => 'own'],
                    'User' => ['read' => 'no'],
                    'Team' => ['read' => 'no'],
                ],
            ]
        );

        $noCreateUser = $this->createUser(
            ['userName' => 'eml_no_create'],
            [
                Role::FIELD_DATA => [
                    'Import' => true,
                    'Email' => ['create' => 'no', 'read' => 'own'],
                ],
            ]
        );

        $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Top Secret M&A Target',
            'emailAddress' => 'secret-vip@importeml-test.example',
            'assignedUserId' => $admin->getId(),
            'teamsIds' => [$secretTeam->getId()],
        ]);

        $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Secret',
            'lastName' => 'Contact',
            'emailAddress' => 'secret-contact@importeml-test.example',
            'accountId' => $secretAccount->getId(),
            'assignedUserId' => $admin->getId(),
        ]);

        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Importer Own Customer',
            'emailAddress' => 'own-client@importeml-test.example',
            'assignedUserId' => $importerUser->getId(),
        ]);

        $secretEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Confidential Board Minutes',
            'messageId' => '<secret-board-minutes@importeml-test.example>',
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'exec-admin@importeml-test.example',
            'to' => 'victim-inbox@importeml-test.example',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $secretAccount->getId(),
            'teamsIds' => [$secretTeam->getId()],
            'usersIds' => [$admin->getId(), $victimUser->getId()],
        ]);

        /** @var list<Attachment> $createdAttachments */
        $createdAttachments = [];

        $makeUpload = function (string $eml, string $ownerId, bool $isBeingUploaded = false) use ($em, $fs, &$createdAttachments): Attachment {
            /** @var Attachment $att */
            $att = $em->createEntity(Attachment::ENTITY_TYPE, [
                'name' => 'upload.eml',
                'type' => 'message/rfc822',
                'role' => Attachment::ROLE_ATTACHMENT,
                'relatedType' => 'ImportEml',
                'field' => 'file',
                'size' => strlen($eml),
                'isBeingUploaded' => $isBeingUploaded,
                'createdById' => $ownerId,
            ]);
            $fs->putContents($att, $eml);
            $createdAttachments[] = $att;

            return $att;
        };

        try {
            // V5: User with Import=yes + Email:create=no MUST be denied ImportEml create ACL.
            $this->authenticate('eml_no_create');
            /** @var Acl $noCreateAcl */
            $noCreateAcl = $this->getContainer()->get('acl');
            $this->assertFalse(
                $noCreateAcl->checkScope('ImportEml', Table::ACTION_CREATE),
                'BUG-46: ImportEml AccessChecker must deny checkCreate when Email:create=no.'
            );

            // Switch to importerUser for all EML import vectors.
            $this->authenticate('eml_importer');
            $action = $this->getInjectableFactory()->create(PostImportEml::class);

            $runImport = function (Attachment $att) use ($action): array {
                $req = $this->createMock(Request::class);
                $req->method('getParsedBody')->willReturn((object) ['fileId' => $att->getId()]);
                $resp = $action->process($req);
                $decoded = json_decode((string) $resp->getBody(), true);
                $this->assertIsArray($decoded);

                return $decoded;
            };

            // Positive control: Own readable Account resolved by From address; user linked; attachment removed.
            $posAtt = $makeUpload(
                "Message-ID: <pos-own-1@importeml-test.example>\r\n" .
                "From: own-client@importeml-test.example\r\n" .
                "To: importer@importeml-test.example\r\n" .
                "Subject: Legit Own Email\r\n\r\nHello own customer",
                $importerUser->getId()
            );
            $posResp = $runImport($posAtt);
            /** @var ?Email $posEmail */
            $posEmail = $em->getEntityById(Email::ENTITY_TYPE, (string) $posResp['id']);
            $this->assertInstanceOf(Email::class, $posEmail);
            $this->assertSame(Account::ENTITY_TYPE, $posEmail->getParentType());
            $this->assertSame($ownAccount->getId(), $posEmail->getParentId());
            $this->assertSame([$importerUser->getId()], $posEmail->getUsers()->getIdList());
            $this->assertNull($em->getEntityById(Attachment::ENTITY_TYPE, $posAtt->getId()));

            // V1 + V2 + V3 combined: Forged References (secret Account + User), forged In-Reply-To (secret Email),
            // forged From/To/Cc matching admin + victimUser + secret Contact/Account.
            $attackAtt = $makeUpload(
                "Message-ID: <attack-forged-1@importeml-test.example>\r\n" .
                "References: <User/{$admin->getId()}/1667915635/1@espo> <Account/{$secretAccount->getId()}/1667915635/2@espo>\r\n" .
                "In-Reply-To: <secret-board-minutes@importeml-test.example>\r\n" .
                "From: exec-admin@importeml-test.example\r\n" .
                "To: secret-contact@importeml-test.example, victim-inbox@importeml-test.example\r\n" .
                "Cc: secret-vip@importeml-test.example\r\n" .
                "Subject: Forged EML Probe\r\n\r\nProbe body",
                $importerUser->getId()
            );
            $attackResp = $runImport($attackAtt);
            /** @var ?Email $attackEmail */
            $attackEmail = $em->getEntityById(Email::ENTITY_TYPE, (string) $attackResp['id']);
            $this->assertInstanceOf(Email::class, $attackEmail);

            $this->assertNull($attackEmail->getParentType(), 'BUG-46: Forged References/In-Reply-To/Address must NOT attach secret parentType.');
            $this->assertNull($attackEmail->getParentId(), 'BUG-46: Forged References/In-Reply-To/Address must NOT attach secret parentId.');
            $this->assertNull($attackEmail->get('repliedId'), 'BUG-46: Forged In-Reply-To must NOT link unreadable Email.');
            $this->assertNull($attackEmail->get('accountId'), 'BUG-46: Unreadable Account must NOT populate accountId.');
            $this->assertNull($attackEmail->get('sentById'), 'BUG-46: Forged From: admin must NOT spoof sentById.');
            $this->assertSame([], $attackEmail->getTeams()->getIdList(), 'BUG-46: Secret teams must NOT be inherited.');
            $this->assertSame(
                [$importerUser->getId()],
                $attackEmail->getUsers()->getIdList(),
                'BUG-46: Forged From/To/Cc must NOT inject admin or victimUser into email.users (inbox injection).'
            );
            $this->assertSame([], $attackEmail->getAssignedUsers()->getIdList(), 'BUG-46: Forged From/To must NOT populate assignedUsers.');

            // Verify secretEmail was NOT mutated (isReplied remains false, users unchanged).
            /** @var ?Email $freshSecret */
            $freshSecret = $em->getEntityById(Email::ENTITY_TYPE, $secretEmail->getId());
            $this->assertInstanceOf(Email::class, $freshSecret);
            $this->assertFalse((bool) $freshSecret->get('isReplied'));
            $this->assertNotContains($importerUser->getId(), $freshSecret->getUsers()->getIdList());

            // V4: Duplicate secret Email MUST throw Conflict WITHOUT disclosing secret Email ID, and keep attachment intact.
            $dupAtt = $makeUpload(
                "Message-ID: <secret-board-minutes@importeml-test.example>\r\n" .
                "From: importer@importeml-test.example\r\n" .
                "Subject: Dup Probe\r\n\r\nDup body",
                $importerUser->getId()
            );
            $caughtConflict = null;
            try {
                $runImport($dupAtt);
            } catch (Conflict $e) {
                $caughtConflict = $e;
            }
            $this->assertNotNull($caughtConflict, 'BUG-46: Importing duplicate Message-ID must throw Conflict.');
            $this->assertStringNotContainsString(
                $secretEmail->getId(),
                (string) ($caughtConflict->getBody() ?? ''),
                'BUG-46: Duplicate Conflict body must NOT disclose unreadable secret Email ID.'
            );
            $this->assertNotNull(
                $em->getEntityById(Attachment::ENTITY_TYPE, $dupAtt->getId()),
                'BUG-46: Rejected duplicate import must NOT delete uploaded Attachment.'
            );

            // V6: Uploading Attachment with isBeingUploaded=true MUST be rejected with Forbidden.
            $uploadingAtt = $makeUpload(
                "Message-ID: <unfinished-1@importeml-test.example>\r\nSubject: Partial\r\n\r\nPartial",
                $importerUser->getId(),
                isBeingUploaded: true
            );
            $caughtForbidden = false;
            try {
                $runImport($uploadingAtt);
            } catch (Forbidden) {
                $caughtForbidden = true;
            }
            $this->assertTrue($caughtForbidden, 'BUG-46: PostImportEml must reject isBeingUploaded=true Attachment.');
        } finally {
            foreach ($createdAttachments as $att) {
                try {
                    if ($fs->exists($att)) {
                        $fs->unlink($att);
                    }
                } catch (\Throwable) {
                }
            }
        }
    }
}
