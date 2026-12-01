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

namespace tests\integration\Espo\Tools\Pdf;

use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\Attachment;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\Template;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\KnowledgeBaseArticle;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Modules\Crm\Tools\Campaign\MailMergeService;
use Espo\Tools\Pdf\Data;
use Espo\Tools\Pdf\Dompdf\HtmlComposer;
use Espo\Tools\Pdf\MassService;
use Espo\Tools\Pdf\Params;
use Espo\Tools\Pdf\Service as PdfService;
use Espo\Tools\Pdf\TemplateWrapper;
use tests\integration\Core\BaseTestCase;
use ZipArchive;

class PdfAclHardeningTest extends BaseTestCase
{
    public function testHtmlizerEnforcesAclOnLinkMultipleAndRoleForbiddenLinks(): void
    {
        $em = $this->getEntityManager();

        $userOwn = $this->createUser('pdfuser_own', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                KnowledgeBaseArticle::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Template::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    'account' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->createUser('pdfuser_nocontact', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
                Template::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $otherUser = $this->createUser('pdfuser_other');

        $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'HiddenAccountCorp',
            'website' => 'https://hidden-account.example.test',
        ]);

        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice',
            'lastName' => 'AllowedOwn',
            Field::DESCRIPTION => 'OWN-CONTACT-OK',
            'accountId' => $secretAccount->getId(),
            'assignedUserId' => $userOwn->getId(),
        ]);

        $otherContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bob',
            'lastName' => 'SecretOther',
            Field::DESCRIPTION => 'OTHER-CONTACT-SECRET',
            'assignedUserId' => $otherUser->getId(),
        ]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Big Deal',
            'stage' => 'Prospecting',
            'contactsIds' => [$ownContact->getId(), $otherContact->getId()],
        ]);

        $oppTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Opp Contacts',
            Template::FIELD_ENTITY_TYPE => Opportunity::ENTITY_TYPE,
            Template::FIELD_BODY => '{{#each contacts}}[{{name}}|{{description}}]{{/each}}',
        ]);

        $contactTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Contact Account',
            Template::FIELD_ENTITY_TYPE => Contact::ENTITY_TYPE,
            Template::FIELD_BODY => 'Contact={{name}};Account={{account.name}}|{{account.website}}',
        ]);

        $article = $em->createEntity(KnowledgeBaseArticle::ENTITY_TYPE, [
            Field::NAME => 'Public KB',
        ]);

        $kbAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $kbAttachment
            ->setName('kb-handbook.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setContents('handbook')
            ->set('parentId', $article->getId())
            ->set('parentType', KnowledgeBaseArticle::ENTITY_TYPE)
            ->setTargetField('attachments');
        $em->saveEntity($kbAttachment, [SaveOption::CREATED_BY_ID => $otherUser->getId()]);

        $kbTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'KB Attachments',
            Template::FIELD_ENTITY_TYPE => KnowledgeBaseArticle::ENTITY_TYPE,
            Template::FIELD_BODY => '{{#each attachments}}[{{name}}]{{/each}}',
        ]);

        // 1. User with Contact read=own and Contact.account field read=no.
        $this->authenticate('pdfuser_own');

        $em = $this->getEntityManager();
        $composer = $this->getInjectableFactory()->create(HtmlComposer::class);

        $oppLoaded = $em->getEntityById(Opportunity::ENTITY_TYPE, $opportunity->getId());
        $oppTplLoaded = $em->getRDBRepositoryByClass(Template::class)->getById($oppTemplate->getId());
        $this->assertNotNull($oppLoaded);
        $this->assertNotNull($oppTplLoaded);

        $htmlOwn = $composer->composeMain(
            new TemplateWrapper($oppTplLoaded),
            $oppLoaded,
            Params::create()->withAcl(),
            Data::create()
        );

        $this->assertStringContainsString('AllowedOwn', $htmlOwn);
        $this->assertStringContainsString('OWN-CONTACT-OK', $htmlOwn);
        $this->assertStringNotContainsString(
            'SecretOther',
            $htmlOwn,
            'Htmlizer must not leak unauthorized Contact records via linkMultiple.'
        );
        $this->assertStringNotContainsString('OTHER-CONTACT-SECRET', $htmlOwn);

        // Role-forbidden belongsTo link (Contact.account) must not leak via {{account.name}}.
        $ownContactLoaded = $em->getEntityById(Contact::ENTITY_TYPE, $ownContact->getId());
        $contactTplLoaded = $em->getRDBRepositoryByClass(Template::class)->getById($contactTemplate->getId());
        $this->assertNotNull($ownContactLoaded);
        $this->assertNotNull($contactTplLoaded);

        $htmlContact = $composer->composeMain(
            new TemplateWrapper($contactTplLoaded),
            $ownContactLoaded,
            Params::create()->withAcl(),
            Data::create()
        );

        $this->assertStringContainsString('AllowedOwn', $htmlContact);
        $this->assertStringNotContainsString(
            'HiddenAccountCorp',
            $htmlContact,
            'Role-forbidden belongsTo link field must not leak nested entity attributes.'
        );
        $this->assertStringNotContainsString('hidden-account.example.test', $htmlContact);

        // Positive control: valid Attachment uploaded by another user on a readable parent remains accessible.
        $articleLoaded = $em->getEntityById(KnowledgeBaseArticle::ENTITY_TYPE, $article->getId());
        $kbTplLoaded = $em->getRDBRepositoryByClass(Template::class)->getById($kbTemplate->getId());
        $this->assertNotNull($articleLoaded);
        $this->assertNotNull($kbTplLoaded);

        $htmlKb = $composer->composeMain(
            new TemplateWrapper($kbTplLoaded),
            $articleLoaded,
            Params::create()->withAcl(),
            Data::create()
        );

        $this->assertStringContainsString('kb-handbook.txt', $htmlKb);

        // 2. User with Contact read=no must see ZERO contacts.
        $this->authenticate('pdfuser_nocontact');

        $em = $this->getEntityManager();
        $composerNoContact = $this->getInjectableFactory()->create(HtmlComposer::class);

        $oppLoaded2 = $em->getEntityById(Opportunity::ENTITY_TYPE, $opportunity->getId());
        $oppTplLoaded2 = $em->getRDBRepositoryByClass(Template::class)->getById($oppTemplate->getId());
        $this->assertNotNull($oppLoaded2);
        $this->assertNotNull($oppTplLoaded2);

        $htmlNoContact = $composerNoContact->composeMain(
            new TemplateWrapper($oppTplLoaded2),
            $oppLoaded2,
            Params::create()->withAcl(),
            Data::create()
        );

        $this->assertStringNotContainsString('AllowedOwn', $htmlNoContact);
        $this->assertStringNotContainsString('SecretOther', $htmlNoContact);
    }

    public function testCampaignMailMergeEnforcesAclOnTargetsTargetListsAndTemplates(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser('mm_user', [
            Role::FIELD_DATA => [
                Campaign::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                TargetList::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                Template::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $otherUser = $this->createUser('mm_other');

        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Own',
            'lastName' => 'Allowed',
            'addressStreet' => '100 Allowed Way',
            'assignedUserId' => $user->getId(),
        ]);

        $excludedOwnContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Own',
            'lastName' => 'ExcludedByAdmin',
            'addressStreet' => '200 Excluded Ave',
            'assignedUserId' => $user->getId(),
        ]);

        $otherContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Other',
            'lastName' => 'ForbiddenContact',
            'addressStreet' => '300 Secret Blvd',
            'assignedUserId' => $otherUser->getId(),
        ]);

        $secretListContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'OwnInSecretList',
            'lastName' => 'ForbiddenList',
            'addressStreet' => '400 Hidden Rd',
            'assignedUserId' => $user->getId(),
        ]);

        $ownList = $em->createEntity(TargetList::ENTITY_TYPE, [
            Field::NAME => 'Own TargetList',
            'assignedUserId' => $user->getId(),
        ]);
        $em->getRDBRepository(TargetList::ENTITY_TYPE)->getRelation($ownList, 'contacts')->relate($ownContact);
        $em->getRDBRepository(TargetList::ENTITY_TYPE)->getRelation($ownList, 'contacts')->relate($excludedOwnContact);
        $em->getRDBRepository(TargetList::ENTITY_TYPE)->getRelation($ownList, 'contacts')->relate($otherContact);

        $forbiddenList = $em->createEntity(TargetList::ENTITY_TYPE, [
            Field::NAME => 'Other TargetList',
            'assignedUserId' => $otherUser->getId(),
        ]);
        $em->getRDBRepository(TargetList::ENTITY_TYPE)->getRelation($forbiddenList, 'contacts')->relate($secretListContact);

        // Exclusion list owned by otherUser (not readable by $user) must STILL exclude targets.
        $excludingList = $em->createEntity(TargetList::ENTITY_TYPE, [
            Field::NAME => 'Legal Do Not Mail',
            'assignedUserId' => $otherUser->getId(),
        ]);
        $em->getRDBRepository(TargetList::ENTITY_TYPE)->getRelation($excludingList, 'contacts')->relate($excludedOwnContact);

        $ownTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Own Mail Template',
            Template::FIELD_ENTITY_TYPE => Contact::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>Hello {{name}}</p>',
            'status' => 'Active',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $inactiveTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Inactive Mail Template',
            Template::FIELD_ENTITY_TYPE => Contact::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>Inactive</p>',
            'status' => 'Inactive',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $otherTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Other User Template',
            Template::FIELD_ENTITY_TYPE => Contact::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>Other</p>',
            'status' => 'Active',
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId()]);

        $campaign = $em->createEntity(Campaign::ENTITY_TYPE, [
            Field::NAME => 'Spring Mail',
            'type' => Campaign::TYPE_MAIL,
            'contactsTemplateId' => $ownTemplate->getId(),
            'targetListsIds' => [$ownList->getId(), $forbiddenList->getId()],
            'excludingTargetListsIds' => [$excludingList->getId()],
        ]);

        $campaignInactiveTpl = $em->createEntity(Campaign::ENTITY_TYPE, [
            Field::NAME => 'Inactive Tpl Campaign',
            'type' => Campaign::TYPE_MAIL,
            'contactsTemplateId' => $inactiveTemplate->getId(),
            'targetListsIds' => [$ownList->getId()],
        ]);

        $campaignOtherTpl = $em->createEntity(Campaign::ENTITY_TYPE, [
            Field::NAME => 'Other Tpl Campaign',
            'type' => Campaign::TYPE_MAIL,
            'contactsTemplateId' => $otherTemplate->getId(),
            'targetListsIds' => [$ownList->getId()],
        ]);

        $this->authenticate('mm_user');

        $em = $this->getEntityManager();
        $service = $this->getInjectableFactory()->create(MailMergeService::class);
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');

        // 1. Valid campaign: ZIP must contain ONLY $ownContact (not $otherContact, $secretListContact, or excluded).
        $attachmentId = $service->generate($campaign->getId(), 'contacts');
        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);
        $this->assertNotNull($attachment);

        $tmpZip = tempnam(sys_get_temp_dir(), 'espo-test-mm-');
        $this->assertNotFalse($tmpZip);

        try {
            file_put_contents($tmpZip, $fileStorageManager->getContents($attachment));

            $archive = new ZipArchive();
            $this->assertTrue($archive->open($tmpZip) === true);

            $entries = [];
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $entries[] = $archive->getNameIndex($i);
            }
            $archive->close();

            $this->assertSame(
                [$ownContact->getId() . '.pdf'],
                $entries,
                'MailMerge ZIP must include only ACL-permitted, non-excluded targets from readable TargetLists.'
            );
        } finally {
            @unlink($tmpZip);
        }

        // 2. Unknown campaign ID -> NotFound (not TypeError).
        $threwNotFound = false;
        try {
            $service->generate('nonexistent-campaign-id', 'contacts');
        } catch (NotFound) {
            $threwNotFound = true;
        }
        $this->assertTrue($threwNotFound, 'Unknown campaign ID must throw NotFound.');

        // 3. Invalid link -> BadRequest (not TypeError).
        $threwBadRequest = false;
        try {
            $service->generate($campaign->getId(), 'invalidLink');
        } catch (BadRequest) {
            $threwBadRequest = true;
        }
        $this->assertTrue($threwBadRequest, 'Invalid target link must throw BadRequest.');

        // 4. Unauthorized template -> Forbidden.
        $threwOtherTpl = false;
        try {
            $service->generate($campaignOtherTpl->getId(), 'contacts');
        } catch (Forbidden) {
            $threwOtherTpl = true;
        }
        $this->assertTrue($threwOtherTpl, 'Mail merge with forbidden template must throw Forbidden.');

        // 5. Inactive template -> Forbidden.
        $threwInactiveTpl = false;
        try {
            $service->generate($campaignInactiveTpl->getId(), 'contacts');
        } catch (Forbidden) {
            $threwInactiveTpl = true;
        }
        $this->assertTrue($threwInactiveTpl, 'Mail merge with inactive template must throw Forbidden.');
    }

    public function testPdfMassServiceAndPdfServiceEnforceTemplateActiveTypeReadAclAndNoOracle(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser('pdfmass_user', [
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
                Template::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $otherUser = $this->createUser('pdfmass_other');

        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Own',
            'lastName' => 'Contact',
            'assignedUserId' => $user->getId(),
        ]);

        $otherContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Other',
            'lastName' => 'Contact',
            'assignedUserId' => $otherUser->getId(),
        ]);

        $inactiveOwnTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Inactive Contact Tpl',
            Template::FIELD_ENTITY_TYPE => Contact::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>{{name}}</p>',
            'status' => 'Inactive',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $wrongTypeTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Account Tpl',
            Template::FIELD_ENTITY_TYPE => Account::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>{{name}}</p>',
            'status' => 'Active',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $activeContactTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Active Contact Tpl',
            Template::FIELD_ENTITY_TYPE => Contact::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>{{name}}</p>',
            'status' => 'Active',
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $otherInactiveTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Other Inactive Tpl',
            Template::FIELD_ENTITY_TYPE => Contact::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>{{name}}</p>',
            'status' => 'Inactive',
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId()]);

        $this->authenticate('pdfmass_user');

        $massService = $this->getInjectableFactory()->create(MassService::class);
        $pdfService = $this->getInjectableFactory()->create(PdfService::class);

        // 1. MassService rejects inactive template.
        $threwInactive = false;
        try {
            $massService->generate(Contact::ENTITY_TYPE, [$ownContact->getId()], $inactiveOwnTemplate->getId());
        } catch (Forbidden) {
            $threwInactive = true;
        }
        $this->assertTrue($threwInactive, 'MassService must reject inactive template.');

        // 2. MassService rejects mismatched template entityType.
        $threwMismatch = false;
        try {
            $massService->generate(Contact::ENTITY_TYPE, [$ownContact->getId()], $wrongTypeTemplate->getId());
        } catch (Error) {
            $threwMismatch = true;
        }
        $this->assertTrue($threwMismatch, 'MassService must reject template with mismatched entityType.');

        // 3. MassService rejects scope with read=no.
        $threwNoRead = false;
        try {
            $massService->generate(Account::ENTITY_TYPE, ['nonexistent'], $wrongTypeTemplate->getId());
        } catch (Forbidden) {
            $threwNoRead = true;
        }
        $this->assertTrue($threwNoRead, 'MassService must require ACTION_READ on target scope.');

        // 4. MassService throws NotFound (not 0-byte zip) when all requested IDs are inaccessible.
        $threwEmpty = false;
        try {
            $massService->generate(Contact::ENTITY_TYPE, [$otherContact->getId()], $activeContactTemplate->getId());
        } catch (NotFound) {
            $threwEmpty = true;
        }
        $this->assertTrue($threwEmpty, 'MassService must not create empty zip when no accessible records match.');

        // 5. PdfService prevents inactive-template oracle on unauthorized template.
        $oracleMsg = null;
        try {
            $pdfService->generate(Contact::ENTITY_TYPE, $ownContact->getId(), $otherInactiveTemplate->getId());
        } catch (Forbidden $e) {
            $oracleMsg = $e->getMessage();
        }
        $this->assertSame(
            'No access to template.',
            $oracleMsg,
            'PdfService must check template read ACL before disclosing inactive state.'
        );

        // 6. PdfService prevents non-existent ID oracle when scope read=no.
        $threwScopeForbidden = false;
        try {
            $pdfService->generate(Account::ENTITY_TYPE, 'nonexistent-account-id', $wrongTypeTemplate->getId());
        } catch (Forbidden) {
            $threwScopeForbidden = true;
        }
        $this->assertTrue($threwScopeForbidden, 'PdfService must fail with Forbidden on read=no scope before DB lookup.');
    }

    public function testCampaignMailMergeAppliesSqlTeamAclFilter(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'MailMerge Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'MailMerge Team B']);

        $this->createUser(
            [
                'userName' => 'mm_team_user',
                'teamsIds' => [$teamA->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    Campaign::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                    TargetList::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                    Contact::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_TEAM],
                    Template::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                ],
            ]
        );

        $teamAContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'TeamA',
            'lastName' => 'Allowed',
            'addressStreet' => '10 Team A Rd',
            'teamsIds' => [$teamA->getId()],
        ]);

        $teamBContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'TeamB',
            'lastName' => 'Denied',
            'addressStreet' => '20 Team B Rd',
            'teamsIds' => [$teamB->getId()],
        ]);

        $targetList = $em->createEntity(TargetList::ENTITY_TYPE, [Field::NAME => 'Shared Team List']);
        $em->getRDBRepository(TargetList::ENTITY_TYPE)->getRelation($targetList, 'contacts')->relate($teamAContact);
        $em->getRDBRepository(TargetList::ENTITY_TYPE)->getRelation($targetList, 'contacts')->relate($teamBContact);

        $template = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Team Mail Tpl',
            Template::FIELD_ENTITY_TYPE => Contact::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>{{name}}</p>',
            'status' => 'Active',
        ]);

        $campaign = $em->createEntity(Campaign::ENTITY_TYPE, [
            Field::NAME => 'Team Mail Campaign',
            'type' => Campaign::TYPE_MAIL,
            'contactsTemplateId' => $template->getId(),
            'targetListsIds' => [$targetList->getId()],
        ]);

        $this->authenticate('mm_team_user');

        $em = $this->getEntityManager();
        $service = $this->getInjectableFactory()->create(MailMergeService::class);
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');

        $attachmentId = $service->generate($campaign->getId(), 'contacts');
        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);
        $this->assertNotNull($attachment);

        $tmpZip = tempnam(sys_get_temp_dir(), 'espo-test-mm-team-');
        $this->assertNotFalse($tmpZip);

        try {
            file_put_contents($tmpZip, $fileStorageManager->getContents($attachment));

            $archive = new ZipArchive();
            $this->assertTrue($archive->open($tmpZip) === true);

            $entries = [];
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $entries[] = $archive->getNameIndex($i);
            }
            $archive->close();

            $this->assertSame(
                [$teamAContact->getId() . '.pdf'],
                $entries,
                'LEVEL_TEAM SQL ACL filter must include only Team A contacts.'
            );
        } finally {
            @unlink($tmpZip);
        }
    }

    public function testB1lPdfFilenameTodayPlaceholderUsesIsoDateNotCarbonMinuteWeekday(): void
    {
        $em = $this->getEntityManager();
        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'B1l Pdf Date Co',
        ]);
        $template = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'B1l Today Filename Template',
            Template::FIELD_ENTITY_TYPE => Account::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>{{name}} {{today_RAW}}</p>',
            'filename' => 'Invoice_{{today}}',
            'status' => 'Active',
        ]);

        $pdfService = $this->getInjectableFactory()->create(\Espo\Tools\Pdf\Service::class);
        $result = $pdfService->generate(Account::ENTITY_TYPE, $account->getId(), $template->getId());
        $expectedToday = $this->getContainer()->getByClass(\Espo\Core\Utils\DateTime::class)->getToday()->toString();

        $this->assertSame(
            'Invoice_' . $expectedToday . '.pdf',
            $result->getFilename(),
            'B1l/DEFECT-2: PDF {{today}} filename placeholder must render valid ISO YYYY-MM-DD.'
        );
    }

    public function testB1mPdfImageSourceProviderTemplateValidationAndRendererHardenInlineAttachments(): void
    {
        $em = $this->getEntityManager();
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
        );

        $validPng = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'b1m-valid.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'size' => strlen($pngBytes),
        ]);
        $fileStorageManager->putContents($validPng, $pngBytes);

        $uploadingPng = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'b1m-uploading.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'isBeingUploaded' => true,
            'size' => strlen($pngBytes),
        ]);
        $fileStorageManager->putContents($uploadingPng, $pngBytes);

        $exportPng = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'b1m-export.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_EXPORT_FILE,
            'size' => strlen($pngBytes),
        ]);
        $fileStorageManager->putContents($exportPng, $pngBytes);

        $forgedPng = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'b1m-forged.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'size' => 17,
        ]);
        $fileStorageManager->putContents($forgedPng, 'NOT-A-REAL-IMAGE!');

        // 1. Dompdf\ImageSourceProvider checks: uploading, non-canonical case ID, disallowed role, forged magic bytes.
        $provider = $this->getInjectableFactory()->create(\Espo\Tools\Pdf\Dompdf\ImageSourceProvider::class);

        $this->assertNull(
            $provider->get($uploadingPng->getId()),
            'B1m/MED-5: ImageSourceProvider must reject isBeingUploaded attachment.'
        );
        $this->assertNull(
            $provider->get(strtoupper($validPng->getId())),
            'B1m/MED-5: ImageSourceProvider must reject non-canonical case-variant ID.'
        );
        $this->assertNull(
            $provider->get($exportPng->getId()),
            'B1m/MED-5: ImageSourceProvider must reject non-image/system roles (ROLE_EXPORT_FILE).'
        );
        $this->assertNull(
            $provider->get($forgedPng->getId()),
            'B1m/MED-5: ImageSourceProvider must reject forged image/png with non-image magic bytes.'
        );
        $this->assertStringStartsWith(
            'data:image/png;base64,',
            (string) $provider->get($validPng->getId()),
            'B1m/MED-5 positive control: Valid uploaded inline PNG remains renderable.'
        );

        // 2. Pdf\Util\Validation: single-quoted src, uploading, non-inline role, non-canonical ID must be rejected.
        $validation = $this->getInjectableFactory()->create(\Espo\Tools\Pdf\Util\Validation::class);
        foreach ([
            "<img src='?entryPoint=attachment&id={$exportPng->getId()}'>",
            "<img src=\"?entryPoint=attachment&id={$uploadingPng->getId()}\">",
            "<img src=\"?entryPoint=attachment&id=" . strtoupper($validPng->getId()) . "\">",
        ] as $badBody) {
            $badTpl = $em->getRDBRepositoryByClass(Template::class)->getNew();
            $badTpl->set('body', $badBody);
            $rejected = false;
            try {
                $validation->process($badTpl);
            } catch (\Espo\Core\Exceptions\Forbidden | \Espo\Core\Exceptions\BadRequest) {
                $rejected = true;
            }
            $this->assertTrue(
                $rejected,
                "B1m/MED-5: Pdf\\Util\\Validation must reject unsafe inline attachment reference: {$badBody}"
            );
        }

        // 3. TemplateRenderer default skipInlineAttachmentHandling must be true (must NOT rewrite to filesystem path).
        $renderer = $this->getInjectableFactory()->create(\Espo\Core\Htmlizer\TemplateRenderer::class);
        $rendered = $renderer->renderTemplate('?entryPoint=attachment&id=' . $validPng->getId());
        $this->assertSame(
            '?entryPoint=attachment&id=' . $validPng->getId(),
            $rendered,
            'B1m/MED-5: TemplateRenderer must default skipInlineAttachmentHandling to true.'
        );
    }

    public function testR9F1PdfServicePrepareFilenameStripsGlobalRestrictedAttributesAndBlocksSecretEntities(): void
    {
        $em = $this->getEntityManager();
        /** @var \Espo\Tools\Pdf\Service $pdfService */
        $pdfService = $this->getInjectableFactory()->create(\Espo\Tools\Pdf\Service::class);

        $targetUser = $em->createEntity(\Espo\Entities\User::ENTITY_TYPE, [
            'userName' => 'r9f1_pdf_user',
            'lastName' => 'PdfTarget',
            'apiKey' => 'R9F1_SECRET_API_KEY_123',
            'secretKey' => 'R9F1_SECRET_HMAC_KEY_456',
            'type' => \Espo\Entities\User::TYPE_API,
        ]);

        $userTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'R9F1 User Secret Filename Tpl',
            Template::FIELD_ENTITY_TYPE => \Espo\Entities\User::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>{{userName}}</p>',
            'filename' => 'user_{{userName}}_{{apiKey}}_{{secretKey}}',
            'status' => 'Active',
        ]);

        // 1. Even with applyAcl=false (Formula / background job path), TYPE_ONLY_ADMIN / TYPE_FORBIDDEN / TYPE_INTERNAL
        //    attributes must NEVER be interpolated into the PDF filename.
        $noAclResult = $pdfService->generate(
            \Espo\Entities\User::ENTITY_TYPE,
            $targetUser->getId(),
            $userTemplate->getId(),
            Params::create()->withAcl(false),
        );
        $this->assertNotNull($noAclResult->getFilename());
        $this->assertStringContainsString('r9f1_pdf_user', $noAclResult->getFilename());
        $this->assertStringNotContainsString(
            'R9F1_SECRET_API_KEY_123',
            $noAclResult->getFilename(),
            'R9-F1: prepareFilename() must strip TYPE_ONLY_ADMIN apiKey when applyAcl=false.'
        );
        $this->assertStringNotContainsString(
            'R9F1_SECRET_HMAC_KEY_456',
            $noAclResult->getFilename(),
            'R9-F1: prepareFilename() must strip TYPE_ONLY_ADMIN secretKey when applyAcl=false.'
        );

        // 2. AppSecret.value (TYPE_INTERNAL, varchar/text, not Entity::PASSWORD) must never leak into filename.
        $secret = $em->createEntity(\Espo\Entities\AppSecret::ENTITY_TYPE, [
            'name' => 'r9f1_secret_name',
            'value' => 'R9F1_APP_SECRET_PLAINTEXT_789',
        ]);
        $secretTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'R9F1 AppSecret Filename Tpl',
            Template::FIELD_ENTITY_TYPE => \Espo\Entities\AppSecret::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>secret</p>',
            'filename' => 'sec_{{name}}_{{value}}',
            'status' => 'Active',
        ]);
        $secretResult = $pdfService->generate(
            \Espo\Entities\AppSecret::ENTITY_TYPE,
            $secret->getId(),
            $secretTemplate->getId(),
            Params::create()->withAcl(false),
        );
        $this->assertNotNull($secretResult->getFilename());
        $this->assertStringNotContainsString(
            'R9F1_APP_SECRET_PLAINTEXT_789',
            $secretResult->getFilename(),
            'R9-F1: prepareFilename() must strip TYPE_INTERNAL AppSecret.value.'
        );

        // 3. Second-order placeholder expansion: an attribute value containing '{{today}}' must not re-expand.
        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Literal_{{today}}_Acct',
            'description' => 'SecondOrderDesc',
        ]);
        $acctTemplate = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'R9F1 Second Order Tpl',
            Template::FIELD_ENTITY_TYPE => Account::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>{{name}}</p>',
            'filename' => '{{name}}',
            'status' => 'Active',
        ]);
        $acctResult = $pdfService->generate(
            Account::ENTITY_TYPE,
            $account->getId(),
            $acctTemplate->getId(),
            Params::create()->withAcl(false),
        );
        $this->assertSame('Literal___today___Acct.pdf', $acctResult->getFilename());

        // 4. Integration / ExternalAccount must be blocked unconditionally even when applyAcl=false.
        $integration = $em->getEntityById(\Espo\Entities\Integration::ENTITY_TYPE, 'GoogleMaps');
        $this->assertNotNull($integration);
        $integrationTpl = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'R9F1 Integration Tpl',
            Template::FIELD_ENTITY_TYPE => \Espo\Entities\Integration::ENTITY_TYPE,
            Template::FIELD_BODY => '<p>x</p>',
            'status' => 'Active',
        ]);
        $blocked = false;
        try {
            $pdfService->generate(
                \Espo\Entities\Integration::ENTITY_TYPE,
                'GoogleMaps',
                $integrationTpl->getId(),
                Params::create()->withAcl(false),
            );
        } catch (Forbidden) {
            $blocked = true;
        }
        $this->assertTrue($blocked, 'R9-F1: Integration must be blocked in Pdf\\Service::generate() even when applyAcl=false.');
    }
}
