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

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Entities\Attachment;
use Espo\Entities\Role;
use Espo\Entities\Template;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\KnowledgeBaseArticle;
use Espo\Tools\Pdf\Data;
use Espo\Tools\Pdf\Dompdf\HtmlComposer;
use Espo\Tools\Pdf\Params;
use Espo\Tools\Pdf\TemplateWrapper;
use tests\integration\Core\BaseTestCase;

class InlineAttachmentAclTest extends BaseTestCase
{
    private const string OWN_IMAGE =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC';
    private const string OTHER_IMAGE =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgYPgPAAEDAQAIicLsAAAAAElFTkSuQmCC';

    private const string TEMPLATE_IMAGE =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNg+M8AAAICAQB7CYF4AAAAAElFTkSuQmCC';

    /**
     * An inline attachment reference that did not pass the save-time check (here, from a text field
     * output with triple braces) must not be embedded when the PDF is generated with ACL applied.
     *
     * @noinspection HtmlRequiredAltAttribute
     */
    public function testImageNotEmbeddedWithoutAccess(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createTestUser();
        $otherUser = $this->createUser('other');

        $ownId = $this->createAttachment($user->getId(), self::OWN_IMAGE);
        $otherId = $this->createAttachment($otherUser->getId(), self::OTHER_IMAGE);

        $article = $em->createEntity(KnowledgeBaseArticle::ENTITY_TYPE, [
            Field::NAME => 'Test',
            KnowledgeBaseArticle::FIELD_BODY => "<img src=\"?entryPoint=attachment&amp;id=$ownId\">",
            Field::DESCRIPTION => "<img src=\"?entryPoint=attachment&id=$otherId\">",
        ]);

        $template = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Test',
            Template::FIELD_ENTITY_TYPE => KnowledgeBaseArticle::ENTITY_TYPE,
            Template::FIELD_BODY => '{{{body}}}{{{description}}}',
        ]);

        $this->authenticate('test');

        $acl = $this->getContainer()->getByClass(Acl::class);

        $ownAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getById($ownId);
        $otherAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getById($otherId);

        $this->assertNotNull($ownAttachment);
        $this->assertNotNull($otherAttachment);
        $this->assertTrue($acl->checkEntityRead($ownAttachment));
        $this->assertFalse($acl->checkEntityRead($otherAttachment));

        $article = $em->getEntityById(KnowledgeBaseArticle::ENTITY_TYPE, $article->getId());
        $template = $em->getRDBRepositoryByClass(Template::class)->getById($template->getId());

        $this->assertNotNull($article);
        $this->assertNotNull($template);

        $composer = $this->getInjectableFactory()->create(HtmlComposer::class);

        $compose = fn (Params $params) => $composer->composeMain(
            template: new TemplateWrapper($template),
            entity: $article,
            params: $params,
            data: Data::create(),
        );

        $html = $compose(Params::create()->withAcl());

        $this->assertStringContainsString(self::OWN_IMAGE, $html, 'Accessible image is not embedded.');
        $this->assertStringNotContainsString(self::OTHER_IMAGE, $html, 'Inaccessible image is embedded.');

        // Without ACL (e.g. formula), both are embedded.
        $html = $compose(Params::create());

        $this->assertStringContainsString(self::OWN_IMAGE, $html);
        $this->assertStringContainsString(self::OTHER_IMAGE, $html);
    }

    public function testTemplateImageEmbeddedWithoutAccess(): void
    {
        $this->createTestUser();
        $otherUser = $this->createUser('other');

        $templateImageId = $this->createAttachment($otherUser->getId(), self::TEMPLATE_IMAGE);
        $otherId = $this->createAttachment($otherUser->getId(), self::OTHER_IMAGE);

        $article = $this->getEntityManager()->createEntity(KnowledgeBaseArticle::ENTITY_TYPE, [
            Field::NAME => 'Test',
            Field::DESCRIPTION => "<img src=\"?entryPoint=attachment&id=$otherId\">",
        ]);

        $templateImage = "<img src=\"?entryPoint=attachment&amp;id=$templateImageId\">";

        $template = $this->getEntityManager()->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Test',
            Template::FIELD_ENTITY_TYPE => KnowledgeBaseArticle::ENTITY_TYPE,
            Template::FIELD_BODY => $templateImage . '{{{description}}}',
            Template::FIELD_HEADER => $templateImage,
            'printHeader' => true,
        ]);

        $this->authenticate('test');

        $em = $this->getEntityManager();
        $acl = $this->getContainer()->getByClass(Acl::class);

        $templateAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getById($templateImageId);

        // To make it not accessible for the user.
        $templateAttachment->setRelated(null);
        $em->saveEntity($templateAttachment);

        $this->assertNotNull($templateAttachment);
        $this->assertFalse($acl->checkEntityRead($templateAttachment));

        $em->refreshEntity($article);
        $template = $em->getRDBRepositoryByClass(Template::class)->getById($template->getId());

        $this->assertNotNull($article);
        $this->assertNotNull($template);

        $composer = $this->getInjectableFactory()->create(HtmlComposer::class);

        $params = Params::create()->withAcl();

        $main = $composer->composeMain(new TemplateWrapper($template), $article, $params, Data::create());

        $this->assertStringContainsString(self::TEMPLATE_IMAGE, $main, 'Template image is not embedded in body.');
        $this->assertStringNotContainsString(self::OTHER_IMAGE, $main, 'Inaccessible record image is embedded.');

        $headerFooter = $composer->composeHeaderFooter(
            template: new TemplateWrapper($template),
            entity: $article,
            params: $params,
            data: Data::create(),
        );

        $this->assertStringContainsString(
            self::TEMPLATE_IMAGE,
            $headerFooter,
            'Template image is not embedded in header.'
        );
    }

    public function testPromotingCommentOrSingleQuotedAttachmentIdInTemplateOrWysiwygIsBlocked(): void
    {
        $em = $this->getEntityManager();

        $pdfEditor = $this->createUser('pdf_editor', [
            Role::FIELD_DATA => [
                KnowledgeBaseArticle::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Template::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $otherUser = $this->createUser('pdf_secret_owner');

        // 1. Private ROLE_ATTACHMENT image (e.g., another user's private avatar/file) and private ROLE_INLINE_ATTACHMENT.
        $privateAvatar = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $privateAvatar
            ->setName('secret-avatar.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setContents(base64_decode(self::OTHER_IMAGE))
            ->setTargetField('avatar')
            ->set('relatedType', User::ENTITY_TYPE)
            ->set('relatedId', $otherUser->getId());
        $em->saveEntity($privateAvatar, [SaveOption::CREATED_BY_ID => $otherUser->getId()]);
        $privateAvatarId = $privateAvatar->getId();

        $privateInlineId = $this->createAttachment($otherUser->getId(), self::TEMPLATE_IMAGE);
        $existingAllowedInlineId = $this->createAttachment($otherUser->getId(), self::OWN_IMAGE);
        $kbExistingInlineId = $this->createAttachment($otherUser->getId(), self::OWN_IMAGE);

        // Own readable inline attachment with explicit lowercase ASCII letters in ID for canonical-ID test.
        $ownCaseAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $ownCaseAttachment
            ->set('id', 'a1b2c3d4e5f6a7b8c')
            ->setName('own-case.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_INLINE_ATTACHMENT)
            ->setContents(base64_decode(self::OWN_IMAGE))
            ->setTargetField('body');
        $em->saveEntity($ownCaseAttachment, [SaveOption::CREATED_BY_ID => $pdfEditor->getId()]);
        $ownCaseId = $ownCaseAttachment->getId();
        $this->assertNotSame(strtoupper($ownCaseId), $ownCaseId);

        // Template initially contains:
        // - valid existing double-quoted <img src="..."> (already rendered by HtmlComposer),
        // - non-rendered HTML comment mentioning $privateAvatarId,
        // - single-quoted src='...' mentioning $privateInlineId (NOT matched by Pdf\Util\RegExp::INLINE_ATTACHMENT).
        $template = $em->createEntity(Template::ENTITY_TYPE, [
            Field::NAME => 'Editable Template',
            Template::FIELD_ENTITY_TYPE => KnowledgeBaseArticle::ENTITY_TYPE,
            Template::FIELD_BODY =>
                "<p>Intro</p>" .
                "<img src=\"?entryPoint=attachment&amp;id=$existingAllowedInlineId\">" .
                "<!-- ?entryPoint=attachment&id=$privateAvatarId -->" .
                "<img src='?entryPoint=attachment&id=$privateInlineId'>",
        ]);

        // HTML KnowledgeBaseArticle (isHtml = true) initially has an existing rendered <img> plus a commented $privateInlineId.
        $article = $em->createEntity(KnowledgeBaseArticle::ENTITY_TYPE, [
            Field::NAME => 'Editable HTML KB',
            Field::IS_HTML => true,
            KnowledgeBaseArticle::FIELD_BODY =>
                "<p>Note <img src=\"?entryPoint=attachment&amp;id=$kbExistingInlineId\"></p>" .
                "<!-- ?entryPoint=attachment&id=$privateInlineId -->",
        ]);

        // Plain-text KnowledgeBaseArticle (isHtml = false) containing literal <img src="..."> markup
        // that must NOT be exempted when toggling isHtml false -> true.
        $plainArticle = $em->createEntity(KnowledgeBaseArticle::ENTITY_TYPE, [
            Field::NAME => 'Editable Plain KB',
            Field::IS_HTML => false,
            KnowledgeBaseArticle::FIELD_BODY => "<img src=\"?entryPoint=attachment&id=$privateInlineId\">",
        ]);

        // Detach related link so pdf_editor has NO direct read access to these attachments (matching testTemplateImageEmbeddedWithoutAccess).
        foreach ([$privateInlineId, $existingAllowedInlineId, $kbExistingInlineId] as $detachId) {
            $att = $em->getRDBRepositoryByClass(Attachment::class)->getById($detachId);
            $this->assertNotNull($att);
            $att->setRelated(null);
            $em->saveEntity($att);
        }

        $this->authenticate('pdf_editor');

        $acl = $this->getContainer()->getByClass(Acl::class);
        $privateAvatarCheck = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($privateAvatarId);
        $privateInlineCheck = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($privateInlineId);
        $existingAllowedCheck = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($existingAllowedInlineId);
        $kbExistingCheck = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($kbExistingInlineId);
        $ownCaseCheck = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($ownCaseId);
        $this->assertNotNull($privateAvatarCheck);
        $this->assertNotNull($privateInlineCheck);
        $this->assertNotNull($existingAllowedCheck);
        $this->assertNotNull($kbExistingCheck);
        $this->assertNotNull($ownCaseCheck);
        $this->assertFalse($acl->checkEntityRead($privateAvatarCheck));
        $this->assertFalse($acl->checkEntityRead($privateInlineCheck));
        $this->assertFalse($acl->checkEntityRead($existingAllowedCheck));
        $this->assertFalse($acl->checkEntityRead($kbExistingCheck));
        $this->assertTrue($acl->checkEntityRead($ownCaseCheck));

        $templateService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Template::class);

        // 1a. Promoting HTML-commented private ROLE_ATTACHMENT ID to <img src="..."> MUST be blocked.
        $commentPromotionBlocked = false;
        try {
            $templateService->update(
                $template->getId(),
                (object) [
                    Template::FIELD_BODY =>
                        "<img src=\"?entryPoint=attachment&amp;id=$existingAllowedInlineId\">" .
                        "<img src=\"?entryPoint=attachment&id=$privateAvatarId\">",
                ],
                UpdateParams::create()
            );
        } catch (Forbidden) {
            $commentPromotionBlocked = true;
        }
        $this->assertTrue(
            $commentPromotionBlocked,
            'AUDIT-F1: Promoting non-src HTML comment attachment ID into Template <img src="..."> must throw Forbidden.'
        );

        // 1b. Promoting single-quoted private ROLE_INLINE_ATTACHMENT ID to double-quoted <img src="..."> MUST be blocked.
        $singleQuotePromotionBlocked = false;
        try {
            $templateService->update(
                $template->getId(),
                (object) [
                    Template::FIELD_BODY =>
                        "<img src=\"?entryPoint=attachment&amp;id=$existingAllowedInlineId\">" .
                        "<img src=\"?entryPoint=attachment&id=$privateInlineId\">",
                ],
                UpdateParams::create()
            );
        } catch (Forbidden) {
            $singleQuotePromotionBlocked = true;
        }
        $this->assertTrue(
            $singleQuotePromotionBlocked,
            'AUDIT-F1: Promoting single-quoted attachment ID into Template double-quoted <img src="..."> must throw Forbidden.'
        );

        // 1c. Positive control: editing unrelated text while preserving the already-rendered double-quoted <img> MUST succeed.
        $updatedTemplate = $templateService->update(
            $template->getId(),
            (object) [
                Template::FIELD_BODY =>
                    "<p>Updated text</p><img src=\"?entryPoint=attachment&amp;id=$existingAllowedInlineId\">",
            ],
            UpdateParams::create()
        )->getEntity();
        $this->assertStringContainsString('Updated text', (string) $updatedTemplate->get(Template::FIELD_BODY));

        // 2a. WysiwygCheck (isHtml = true): promoting a commented attachment ID into <img src="..."> MUST throw Forbidden
        //     (uniquely exercises extractAttributeIds() on an already-HTML record).
        $kbService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(KnowledgeBaseArticle::class);

        $wysiwygPromotionBlocked = false;
        try {
            $kbService->update(
                $article->getId(),
                (object) [
                    KnowledgeBaseArticle::FIELD_BODY =>
                        "<p><img src=\"?entryPoint=attachment&amp;id=$kbExistingInlineId\">" .
                        "<img src=\"?entryPoint=attachment&id=$privateInlineId\"></p>",
                ],
                UpdateParams::create()
            );
        } catch (Forbidden) {
            $wysiwygPromotionBlocked = true;
        }
        $this->assertTrue(
            $wysiwygPromotionBlocked,
            'AUDIT-F1: Promoting commented attachment ID into HTML WYSIWYG <img src="..."> must throw Forbidden.'
        );

        // 2b. WysiwygCheck (isHtml = false -> true): switching a plain-text record containing literal <img src="...">
        //     to HTML without editing body MUST throw Forbidden (uniquely exercises the hasPlain && !getFetched(isHtml) guard).
        $plainToHtmlBlocked = false;
        try {
            $kbService->update(
                $plainArticle->getId(),
                (object) [
                    Field::IS_HTML => true,
                ],
                UpdateParams::create()
            );
        } catch (Forbidden) {
            $plainToHtmlBlocked = true;
        }
        $this->assertTrue(
            $plainToHtmlBlocked,
            'AUDIT-F1: Toggling isHtml false -> true on plain-text KB referencing inaccessible attachment must throw Forbidden.'
        );

        // 2c. WysiwygCheck canonical ID check: non-canonical uppercase variant of an otherwise-readable
        //     inline attachment MUST throw Forbidden (uniquely exercises $attachment->getId() !== $id).
        $upperCaseId = strtoupper($ownCaseId);
        $nonCanonicalBlocked = false;
        try {
            $kbService->update(
                $article->getId(),
                (object) [
                    KnowledgeBaseArticle::FIELD_BODY =>
                        "<p><img src=\"?entryPoint=attachment&amp;id=$kbExistingInlineId\">" .
                        "<img src=\"?entryPoint=attachment&id=$upperCaseId\"></p>",
                ],
                UpdateParams::create()
            );
        } catch (Forbidden) {
            $nonCanonicalBlocked = true;
        }
        $this->assertTrue(
            $nonCanonicalBlocked,
            'AUDIT-F1: Non-canonical case variant of readable inline attachment ID in WysiwygCheck must throw Forbidden.'
        );

        // 2d. Positive BC control: editing unrelated text on HTML KB preserving existing <img> + adding own canonical ID succeeds.
        $updatedKb = $kbService->update(
            $article->getId(),
            (object) [
                KnowledgeBaseArticle::FIELD_BODY =>
                    "<p>Updated KB <img src=\"?entryPoint=attachment&amp;id=$kbExistingInlineId\">" .
                    "<img src=\"?entryPoint=attachment&id=$ownCaseId\"></p>",
            ],
            UpdateParams::create()
        )->getEntity();
        $this->assertStringContainsString('Updated KB', (string) $updatedKb->get(KnowledgeBaseArticle::FIELD_BODY));
    }

    private function createAttachment(string $createdById, string $base64Contents): string
    {
        $em = $this->getEntityManager();

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();

        $attachment
            ->setName('test.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_INLINE_ATTACHMENT)
            ->setContents(base64_decode($base64Contents))
            ->setTargetField('body');

        $em->saveEntity($attachment, [SaveOption::CREATED_BY_ID => $createdById]);

        return $attachment->getId();
    }

    private function createTestUser(): User
    {
        return $this->createUser('test', [
            Role::FIELD_DATA => [
                KnowledgeBaseArticle::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Template::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);
    }
}

