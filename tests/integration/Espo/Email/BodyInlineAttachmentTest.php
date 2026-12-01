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

namespace tests\integration\Espo\Email;

use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\DateTime;
use Espo\Core\FieldProcessing\Wysiwyg\Saver;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\Service;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\InlineAttachment\InlineAttachmentUtil;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Role;
use Espo\Entities\User;
use tests\integration\Core\BaseTestCase;

/**
 * Inline attachment check in the email body: new emails, replies and duplicates (used by forward).
 *
 * Emails fetched from a mailbox may reference 'Attachment'-role records in the body (legacy).
 */
class BodyInlineAttachmentTest extends BaseTestCase
{
    private const string FIELD_BODY = 'body';
    private const string FIELD_ATTACHMENTS = 'attachments';

    private const string USER_ADDRESS = 'test@test.com';
    private const string OTHER_ADDRESS = 'other@test.com';
    private const string SENDER_ADDRESS = 'sender@test.com';

    private const string MESSAGE_NOT_INLINE = 'Not inline attachment record';
    private const string MESSAGE_NO_ACCESS = 'No access to inline attachment';

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNew(): void
    {
        $user = $this->createTestUser();
        $otherUser = $this->createUser('other');

        $source = $this->createReceivedEmail(readable: true, userId: $user->getId());

        $notInlineId = $this->createAttachment(Attachment::ROLE_ATTACHMENT, $user->getId());
        $noAccessId = $this->createAttachment(Attachment::ROLE_INLINE_ATTACHMENT, $otherUser->getId());
        $allowedId = $this->createAttachment(Attachment::ROLE_INLINE_ATTACHMENT, $user->getId());

        $this->authenticate('test');

        $service = $this->getEmailService();

        $this->assertForbidden(function () use ($service, $notInlineId) {
            $service->create($this->composeDraftData($this->composeContents($notInlineId)), CreateParams::create());
        }, self::MESSAGE_NOT_INLINE);

        $this->assertForbidden(function () use ($service, $noAccessId) {
            $service->create($this->composeDraftData($this->composeContents($noAccessId)), CreateParams::create());
        }, self::MESSAGE_NO_ACCESS);

        $this->assertForbidden(function () use ($service, $allowedId, $noAccessId) {
            $service->create(
                $this->composeDraftData($this->composeContents($allowedId, $noAccessId)),
                CreateParams::create()
            );
        }, self::MESSAGE_NO_ACCESS);

        // Quoting a readable received email without being a reply to it is not exempted.
        $this->assertForbidden(function () use ($service, $source) {
            $service->create($this->composeDraftData($this->composeQuote($source)), CreateParams::create());
        }, self::MESSAGE_NOT_INLINE);

        $this->assertNotRelated($notInlineId);
        $this->assertNotRelated($noAccessId);
        $this->assertNotRelated($allowedId);

        $contents = $this->composeContents($allowedId);

        $email = $service->create($this->composeDraftData($contents), CreateParams::create())->getEntity();

        $this->assertBodyEquals($email->getId(), $contents);
        $this->assertRelated($allowedId, $email->getId());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testReply(): void
    {
        $user = $this->createTestUser();

        $source = $this->createReceivedEmail(readable: true, userId: $user->getId());
        $notReadable = $this->createReceivedEmail(readable: false, userId: $user->getId());

        $notInlineId = $this->createAttachment(Attachment::ROLE_ATTACHMENT, $user->getId());

        $sourceIds = $this->parseIds($source->getBody() ?? '');

        $this->assertCount(2, $sourceIds);

        $this->authenticate('test');

        $service = $this->getEmailService();

        // A reply to an email not readable by the user.
        $this->assertForbidden(function () use ($service, $notReadable) {
            $service->create(
                $this->composeDraftData($this->composeQuote($notReadable), $notReadable->getId()),
                CreateParams::create()
            );
        });

        // Only IDs from the replied email are exempted, not from another email.
        $this->assertForbidden(function () use ($service, $source, $notReadable) {
            $service->create(
                $this->composeDraftData($this->composeQuote($notReadable), $source->getId()),
                CreateParams::create()
            );
        }, self::MESSAGE_NOT_INLINE);

        // An additional not-inline attachment next to the quoted contents.
        $this->assertForbidden(function () use ($service, $source, $notInlineId) {
            $service->create(
                $this->composeDraftData(
                    $this->composeQuote($source) . $this->composeContents($notInlineId),
                    $source->getId()
                ),
                CreateParams::create()
            );
        }, self::MESSAGE_NOT_INLINE);

        $contents = $this->composeQuote($source);

        $reply = $service
            ->create($this->composeDraftData($contents, $source->getId()), CreateParams::create())
            ->getEntity();

        $this->assertBodyEquals($reply->getId(), $contents);
        $this->assertEquals($source->getId(), $reply->getReplied()?->getId());

        // Attachments of the replied email are not re-related to the reply.
        foreach ($sourceIds as $id) {
            $this->assertNotRelated($id);
        }

        // Editing the draft keeps working.
        $contents = '<p>Edited</p>' . $contents;

        $service->update($reply->getId(), (object) [
            self::FIELD_BODY => $contents,
        ], UpdateParams::create());

        $this->assertBodyEquals($reply->getId(), $contents);

        $replyId = $reply->getId();

        $this->assertForbidden(function () use ($service, $replyId, $contents, $notInlineId) {
            $service->update($replyId, (object) [
                self::FIELD_BODY => $contents . $this->composeContents($notInlineId),
            ], UpdateParams::create());
        }, self::MESSAGE_NOT_INLINE);

        $this->assertBodyEquals($replyId, $contents);
    }

    /**
     * A reply to an imported email exempts only attachments belonging to the replied email.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testReplyToImported(): void
    {
        $user = $this->createTestUser();
        $otherUser = $this->createUser('other');

        $noAccessId = $this->createAttachment(Attachment::ROLE_INLINE_ATTACHMENT, $otherUser->getId());
        $notInlineId = $this->createAttachment(Attachment::ROLE_ATTACHMENT, $otherUser->getId());

        $sourceEmail = $this->createReceivedEmail(
            readable: true,
            userId: $user->getId(),
            imported: true,
        );

        $noAccessEmail = $this->createReceivedEmail(
            readable: true,
            userId: $user->getId(),
            imported: true,
            foreignIds: [$noAccessId],
        );

        $withNotInlineEmail = $this->createReceivedEmail(
            readable: true,
            userId: $user->getId(),
            imported: true,
            foreignIds: [$notInlineId],
        );

        $this->assertCount(2, $this->parseIds($sourceEmail->getBody() ?? ''));

        $this->authenticate('test');

        $service = $this->getEmailService();

        // A foreign inline attachment referenced in the imported body is checked.
        $this->assertForbidden(function () use ($service, $noAccessEmail) {
            $service->create(
                $this->composeDraftData($this->composeQuote($noAccessEmail), $noAccessEmail->getId()),
                CreateParams::create()
            );
        }, self::MESSAGE_NO_ACCESS);

        // A foreign not-inline attachment referenced in the imported body is checked.
        $this->assertForbidden(function () use ($service, $withNotInlineEmail) {
            $service->create(
                $this->composeDraftData($this->composeQuote($withNotInlineEmail), $withNotInlineEmail->getId()),
                CreateParams::create()
            );
        }, self::MESSAGE_NOT_INLINE);

        $this->assertNotRelated($noAccessId);
        $this->assertNotRelated($notInlineId);

        // Own attachments are exempted: the related inline one and the legacy 'Attachment'-role one (parent).
        $contents = $this->composeQuote($sourceEmail);

        $reply = $service
            ->create($this->composeDraftData($contents, $sourceEmail->getId()), CreateParams::create())
            ->getEntity();

        $this->assertBodyEquals($reply->getId(), $contents);
        $this->assertEquals($sourceEmail->getId(), $reply->getReplied()?->getId());
    }

    /**
     * Forward obtains the body from duplicate attributes.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDuplicate(): void
    {
        $user = $this->createTestUser();

        $source = $this->createReceivedEmail(readable: true, userId: $user->getId());

        $sourceIds = $this->parseIds($source->getBody() ?? '');

        $this->assertCount(2, $sourceIds);

        $this->authenticate('test');

        $service = $this->getEmailService();

        $attributes = $service->getDuplicateAttributes($source->getId());

        $this->assertIsString($attributes->body ?? null);

        $body = $attributes->body;
        $copiedIds = $this->parseIds($body);

        $this->assertCount(2, $copiedIds);
        $this->assertEmpty(array_intersect($copiedIds, $sourceIds), 'Body IDs are not replaced with copies.');

        foreach ($copiedIds as $id) {
            $attachment = $this->getAttachment($id);

            $this->assertEquals(Attachment::ROLE_INLINE_ATTACHMENT, $attachment->getRole());
            $this->assertEquals(self::FIELD_BODY, $attachment->getTargetField());
            $this->assertEquals($user->getId(), $attachment->getCreatedBy()?->getId());
            $this->assertNull($attachment->getRelatedId());
            $this->assertNull($attachment->getParent());
        }

        $contents = '<p>Forwarded</p>' . $body;

        $email = $service->create($this->composeDraftData($contents), CreateParams::create())->getEntity();

        $this->assertBodyEquals($email->getId(), $contents);

        foreach ($copiedIds as $id) {
            $this->assertRelated($id, $email->getId());
        }

        foreach ($sourceIds as $id) {
            $this->assertNotRelated($id);
        }
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testB1n1ReplyToNonImportedOrSystemEmailBlocksPrivateNonEmailInlineAttachment(): void
    {
        $user = $this->createTestUser();
        $em = $this->getEntityManager();

        // Create a private Note (unreadable by 'test' user) owning an inline attachment.
        $privateNote = $em->createEntity(\Espo\Entities\Note::ENTITY_TYPE, [
            'type' => \Espo\Entities\Note::TYPE_POST,
            'post' => 'Private admin note',
        ]);
        $secretAtt = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $secretAtt
            ->setName('secret-note.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_INLINE_ATTACHMENT)
            ->setContents('SECRET-NOTE-BYTES')
            ->setTargetField('post')
            ->setRelated($privateNote);
        $em->saveEntity($secretAtt);

        // Case A: Non-imported Espo HTML email mentioning the secret ID in plain text.
        $plainRefEmail = $em->getRDBRepositoryByClass(Email::class)->getNew();
        $plainRefEmail
            ->setSubject('Plain ref email')
            ->setStatus(Email::STATUS_SENT)
            ->setIsHtml()
            ->setFromAddress(self::SENDER_ADDRESS)
            ->setToAddressList([self::USER_ADDRESS])
            ->setDateSent(DateTime::createNow())
            ->setIsImported(false)
            ->setBody('<p>Ref: ?entryPoint=attachment&amp;id=' . $secretAtt->getId() . '</p>');
        $plainRefEmail->addUserId($user->getId());
        $em->saveEntity($plainRefEmail, [Saver::SAVE_OPTION_SKIP_INLINE_ATTACHMENTS => true]);

        // Case B: System HTML email containing <img src="...?id=secret"> directly.
        $systemEmail = $em->getRDBRepositoryByClass(Email::class)->getNew();
        $systemEmail
            ->setSubject('System notification')
            ->setStatus(Email::STATUS_SENT)
            ->setIsHtml()
            ->set('isSystem', true)
            ->setFromAddress(self::SENDER_ADDRESS)
            ->setToAddressList([self::USER_ADDRESS])
            ->setDateSent(DateTime::createNow())
            ->setIsImported(false)
            ->setBody('<p><img src="?entryPoint=attachment&amp;id=' . $secretAtt->getId() . '"></p>');
        $systemEmail->addUserId($user->getId());
        $em->saveEntity($systemEmail, [Saver::SAVE_OPTION_SKIP_INLINE_ATTACHMENTS => true]);

        // Positive control: Espo-sent HTML email with a legitimate EmailTemplate inline image
        // (even though 'test' user has no EmailTemplate scope access).
        $tpl = $em->createEntity(\Espo\Entities\EmailTemplate::ENTITY_TYPE, [
            'name' => 'B1n1 Tpl',
            'subject' => 'Hi',
            'body' => '<p>Logo</p>',
            'isHtml' => true,
        ]);
        $tplLogoAtt = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $tplLogoAtt
            ->setName('tpl-logo.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_INLINE_ATTACHMENT)
            ->setContents('TPL-LOGO')
            ->setTargetField('body')
            ->setRelated($tpl);
        $em->saveEntity($tplLogoAtt);

        $tplSentEmail = $em->getRDBRepositoryByClass(Email::class)->getNew();
        $tplSentEmail
            ->setSubject('Promo with logo')
            ->setStatus(Email::STATUS_SENT)
            ->setIsHtml()
            ->setFromAddress(self::SENDER_ADDRESS)
            ->setToAddressList([self::USER_ADDRESS])
            ->setDateSent(DateTime::createNow())
            ->setIsImported(false)
            ->setBody('<p><img src="?entryPoint=attachment&amp;id=' . $tplLogoAtt->getId() . '"></p>');
        $tplSentEmail->addUserId($user->getId());
        $em->saveEntity($tplSentEmail, [Saver::SAVE_OPTION_SKIP_INLINE_ATTACHMENTS => true]);

        $this->authenticate('test');
        $service = $this->getEmailService();
        $attackBody = '<p>Reply</p><img src="?entryPoint=attachment&amp;id=' . $secretAtt->getId() . '">';

        // Replying to Case A (non-imported plain-text mention) must throw Forbidden.
        $blockedPlain = false;
        try {
            $service->create($this->composeDraftData($attackBody, $plainRefEmail->getId()), CreateParams::create());
        } catch (Forbidden) {
            $blockedPlain = true;
        }
        $this->assertTrue(
            $blockedPlain,
            'B1n-1/DEFECT-1: Replying to non-imported email mentioning private Note attachment must throw Forbidden.'
        );

        // Replying to Case B (isSystem email) must throw Forbidden.
        $blockedSystem = false;
        try {
            $service->create($this->composeDraftData($attackBody, $systemEmail->getId()), CreateParams::create());
        } catch (Forbidden) {
            $blockedSystem = true;
        }
        $this->assertTrue(
            $blockedSystem,
            'B1n-1/DEFECT-1: Replying to isSystem email referencing private Note attachment must throw Forbidden.'
        );

        // Positive control: Replying to Espo-sent email with legitimate EmailTemplate inline logo still succeeds.
        $okBody = '<p>Thanks</p><img src="?entryPoint=attachment&amp;id=' . $tplLogoAtt->getId() . '">';
        $okReply = $service
            ->create($this->composeDraftData($okBody, $tplSentEmail->getId()), CreateParams::create())
            ->getEntity();
        $this->assertBodyEquals($okReply->getId(), $okBody);

        // R1 BLOCKER-2: Updating an editable HTML draft to promote a plain-text mention of an inaccessible
        // EmailTemplate inline attachment into <img src="..."> must throw Forbidden.
        $this->authenticate(null);
        $plainDraft = $em->getRDBRepositoryByClass(Email::class)->getNew();
        $plainDraft
            ->setSubject('Shared Draft')
            ->setStatus(Email::STATUS_DRAFT)
            ->setIsHtml()
            ->set('createdById', $user->getId())
            ->set('assignedUserId', $user->getId())
            ->setBody('<p>See template logo: ?entryPoint=attachment&amp;id=' . $tplLogoAtt->getId() . '</p>');
        $plainDraft->addUserId($user->getId());
        $em->saveEntity($plainDraft, [Saver::SAVE_OPTION_SKIP_INLINE_ATTACHMENTS => true]);

        $this->authenticate('test');
        $service2 = $this->getEmailService();
        $promoteBlocked = false;
        try {
            $service2->update(
                $plainDraft->getId(),
                (object) ['body' => '<p><img src="?entryPoint=attachment&amp;id=' . $tplLogoAtt->getId() . '"></p>'],
                \Espo\Core\Record\UpdateParams::create()
            );
        } catch (Forbidden) {
            $promoteBlocked = true;
        }
        $this->assertTrue(
            $promoteBlocked,
            'B1n-1/R1-BLOCKER-2: Promoting plain-text attachment mention in draft update to <img src> must throw Forbidden.'
        );

        // R1 BLOCKER-3: Multi-hop reply chain (E1 -> E2 -> E3) quoting E1 inline image must succeed in BodyCheck & Email::getInlineAttachmentList(),
        // while breaking the chain (soft-deleting E1 -> R1 BLOCKER-1) must fail closed in Email::getInlineAttachmentList().
        $this->authenticate(null);
        $e1 = $this->createReceivedEmail(readable: true, userId: $user->getId(), imported: true);
        $e1Ids = $this->parseIds($e1->getBody() ?? '');
        $e1InlineId = $e1Ids[1]; // inline-role attachment related to $e1

        $this->authenticate('test');
        $service3 = $this->getEmailService();
        $e2Body = $this->composeQuote($e1);
        $e2 = $service3->create($this->composeDraftData($e2Body, $e1->getId()), CreateParams::create())->getEntity();

        $e3Body = $this->composeQuote($e2);
        $e3 = $service3->create($this->composeDraftData($e3Body, $e2->getId()), CreateParams::create())->getEntity();
        $this->assertBodyEquals($e3->getId(), $e3Body);

        $e3Reloaded = $em->getRDBRepositoryByClass(Email::class)->getById($e3->getId());
        $e3InlineIds = array_map(static fn (Attachment $a): string => $a->getId(), $e3Reloaded->getInlineAttachmentList());
        $this->assertContains(
            $e1InlineId,
            $e3InlineIds,
            'B1n-1/R1-BLOCKER-3: Multi-hop reply E3 must still resolve E1 inline attachment through valid ancestor chain.'
        );

        // R1 BLOCKER-1: Soft-deleting E1 breaks the ancestor chain -> E3 must fail CLOSED and no longer extract $e1InlineId.
        $this->authenticate(null);
        $em->removeEntity($e1);
        $e3AfterDelete = $em->getRDBRepositoryByClass(Email::class)->getById($e3->getId());
        $e3InlineIdsAfterDelete = array_map(
            static fn (Attachment $a): string => $a->getId(),
            $e3AfterDelete->getInlineAttachmentList()
        );
        $this->assertNotContains(
            $e1InlineId,
            $e3InlineIdsAfterDelete,
            'B1n-1/R1-BLOCKER-1: Soft-deleted ancestor E1 must fail closed in Email::getInlineAttachmentList().'
        );

        // R2 BLOCKER-2: Built-in KnowledgeBaseArticle "Send in Email" copies body inline images verbatim:
        // - Authorized user (admin or user with KB read) MUST be able to compose an email referencing bound KB inline image.
        // - Unauthorized user (no KB read) MUST receive Forbidden when referencing a private KB inline image.
        $this->authenticate(null);
        $kbArticle = $em->createEntity('KnowledgeBaseArticle', [
            'name' => 'KB Send-in-Email Article',
            'status' => 'Published',
        ]);
        $kbInline = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'kb-guide.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'relatedType' => 'KnowledgeBaseArticle',
            'relatedId' => $kbArticle->getId(),
            'field' => 'body',
            'contents' => 'PNGDATA',
        ]);
        $kbInlineId = $kbInline->getId();
        $kbBody = '<p>KB guide</p><img src="?entryPoint=attachment&amp;id=' . $kbInlineId . '">';

        // Unauthorized user ('test' has no KnowledgeBaseArticle read access) -> Forbidden.
        $this->authenticate('test');
        $serviceUnauthKb = $this->getEmailService();
        $kbBlocked = false;
        try {
            $serviceUnauthKb->create($this->composeDraftData($kbBody), CreateParams::create());
        } catch (Forbidden) {
            $kbBlocked = true;
        }
        $this->assertTrue(
            $kbBlocked,
            'B1n-1/R2-BLOCKER-2: Unauthorized user without KnowledgeBaseArticle read access must NOT embed KB inline attachment.'
        );

        // Authorized admin -> succeeds AND Email::getInlineAttachmentList() includes $kbInlineId.
        $this->authenticate(null);
        $serviceAuthKb = $this->getEmailService();
        $kbEmail = $serviceAuthKb->create($this->composeDraftData($kbBody), CreateParams::create())->getEntity();
        $this->assertBodyEquals($kbEmail->getId(), $kbBody);
        $kbEmailReloaded = $em->getRDBRepositoryByClass(Email::class)->getById($kbEmail->getId());
        $kbInlineIds = array_map(
            static fn (Attachment $a): string => $a->getId(),
            $kbEmailReloaded->getInlineAttachmentList()
        );
        $this->assertContains(
            $kbInlineId,
            $kbInlineIds,
            'B1n-1/R2-BLOCKER-2: Authorized KB Send-in-Email must preserve bound KnowledgeBaseArticle inline image.'
        );
    }

    public function testAudit2EmailBodyCheckBlocksEntityEncodedTabObfuscatedAndCommentedAttachments(): void
    {
        $em = $this->getEntityManager();
        $user = $this->createTestUser();
        $otherUser = $this->createUser('audit2_email_other');

        $privateInlineId = $this->createAttachment(Attachment::ROLE_INLINE_ATTACHMENT, $otherUser->getId());

        // Create a readable received Email whose body only mentions $privateInlineId inside an HTML comment.
        $repliedEmail = $em->getRDBRepositoryByClass(Email::class)->getNew();
        $repliedEmail
            ->setSubject('Commented Received Email')
            ->setStatus(Email::STATUS_ARCHIVED)
            ->setIsHtml()
            ->setFromAddress(self::SENDER_ADDRESS)
            ->setToAddressList([self::USER_ADDRESS])
            ->setDateSent(DateTime::createNow())
            ->setBody("<!-- <img src=\"?entryPoint=attachment&id=$privateInlineId\"> -->");
        $repliedEmail->addUserId($user->getId());
        $em->saveEntity($repliedEmail, [Saver::SAVE_OPTION_SKIP_INLINE_ATTACHMENTS => true]);

        // Email::getInlineAttachmentList() must NOT resolve commented-out inline images.
        $this->assertSame(
            [],
            $repliedEmail->getInlineAttachmentList(),
            'AUDIT2-F4/BLOCKER-4: Email::getInlineAttachmentList() must ignore commented-out <img> tags.'
        );

        // Also create an existing Draft owned by $user containing $privateInlineId inside an HTML comment.
        $draftEmail = $em->getRDBRepositoryByClass(Email::class)->getNew();
        $draftEmail
            ->setSubject('Commented Draft')
            ->setStatus(Email::STATUS_DRAFT)
            ->setIsHtml()
            ->setFromAddress(self::USER_ADDRESS)
            ->setToAddressList([self::SENDER_ADDRESS])
            ->setBody("<!-- <img src=\"?entryPoint=attachment&id=$privateInlineId\"> -->");
        $draftEmail->set('createdById', $user->getId());
        $draftEmail->addUserId($user->getId());
        $em->saveEntity($draftEmail, [Saver::SAVE_OPTION_SKIP_INLINE_ATTACHMENTS => true]);

        $this->authenticate('test');
        $service = $this->getEmailService();

        // 1. AUDIT2-F3/BLOCKER-4: Entity-encoded, semicolon-less &amp, and tab/newline payloads must throw Forbidden in Email\BodyCheck.
        foreach (
            [
                "<img src=\"&#63;entryPoint=attachment&amp;id=$privateInlineId\">",
                "<img src=\"?entryPoint=attachment&amp&#105;d=$privateInlineId\">",
                "<img src=\"?entryPoint=attach&#9;ment&amp;id=$privateInlineId\">",
                "<img src=\"?entryPoint=attach\tment&id=$privateInlineId\">",
            ] as $payload
        ) {
            $blocked = false;
            try {
                $service->create($this->composeDraftData($payload), CreateParams::create());
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue($blocked, "AUDIT2-F3/BLOCKER-4: Email\\BodyCheck must reject obfuscated payload: {$payload}");
        }

        // 2. AUDIT2-F4/BLOCKER-4: Uncommenting a commented attachment in an existing draft or replied email must throw Forbidden.
        $uncommentDraftBlocked = false;
        try {
            $service->update(
                $draftEmail->getId(),
                (object) [self::FIELD_BODY => "<img src=\"?entryPoint=attachment&id=$privateInlineId\">"],
                UpdateParams::create()
            );
        } catch (Forbidden) {
            $uncommentDraftBlocked = true;
        }
        $this->assertTrue(
            $uncommentDraftBlocked,
            'AUDIT2-F4/BLOCKER-4: Email\\BodyCheck must not exempt commented-out $previousContents inline attachments.'
        );

        $replyCommentBlocked = false;
        try {
            $service->create(
                $this->composeDraftData("<img src=\"?entryPoint=attachment&id=$privateInlineId\">", $repliedEmail->getId()),
                CreateParams::create()
            );
        } catch (Forbidden) {
            $replyCommentBlocked = true;
        }
        $this->assertTrue(
            $replyCommentBlocked,
            'AUDIT2-F4/BLOCKER-4: Email\\BodyCheck must not exempt commented-out replied email inline attachments.'
        );
    }

    private function createTestUser(): User
    {
        return $this->createUser([
            User::FIELD_USER_NAME => 'test',
            Field::EMAIL_ADDRESS => self::USER_ADDRESS,
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);
    }

    /**
     * Mimics an email fetched from a mailbox: the body references an image stored with the 'Attachment' role
     * (also listed in the attachments field) and a regular inline image.
     *
     * If imported, the inline image is related to the email, as the importer does.
     *
     * @param string[] $foreignIds IDs of attachments not belonging to the email, referenced in the body.
     */
    private function createReceivedEmail(
        bool $readable,
        string $userId,
        bool $imported = false,
        array $foreignIds = [],
    ): Email {

        $em = $this->getEntityManager();

        $email = $em->getRDBRepositoryByClass(Email::class)->getNew();

        $email
            ->setSubject('Received')
            ->setStatus(Email::STATUS_ARCHIVED)
            ->setIsHtml()
            ->setFromAddress(self::SENDER_ADDRESS)
            ->setToAddressList($readable ? [self::USER_ADDRESS] : [self::OTHER_ADDRESS])
            ->setDateSent(DateTime::createNow())
            ->setIsImported($imported);

        if ($readable) {
            $email->addUserId($userId);
        }

        $em->saveEntity($email);

        $attachmentRoleId = $this->createAttachment(
            role: Attachment::ROLE_ATTACHMENT,
            createdById: null,
            parent: $email,
            targetField: self::FIELD_ATTACHMENTS,
        );

        $inlineRoleId = $imported ?
            $this->createAttachment(Attachment::ROLE_INLINE_ATTACHMENT, null, related: $email) :
            $this->createAttachment(Attachment::ROLE_INLINE_ATTACHMENT, null, $email);

        $email->addLinkMultipleId(self::FIELD_ATTACHMENTS, $attachmentRoleId);
        $email->setBody('<p>Hello</p>' . $this->composeContents($attachmentRoleId, $inlineRoleId, ...$foreignIds));

        $em->saveEntity($email, [
            Saver::SAVE_OPTION_SKIP_INLINE_ATTACHMENTS => true,
        ]);

        $this->assertEquals(Attachment::ROLE_ATTACHMENT, $this->getAttachment($attachmentRoleId)->getRole());

        return $email;
    }

    private function createAttachment(
        string $role,
        ?string $createdById,
        ?Email $parent = null,
        string $targetField = self::FIELD_BODY,
        ?Email $related = null,
    ): string {

        $attachment = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getNew();

        $attachment
            ->setName('test.png')
            ->setType('image/png')
            ->setRole($role)
            ->setContents('test')
            ->setTargetField($targetField);

        if ($parent) {
            $attachment->setParent($parent);
        }

        if ($related) {
            $attachment->setRelated($related);
        }

        $this->getEntityManager()->saveEntity($attachment, [SaveOption::CREATED_BY_ID => $createdById]);

        return $attachment->getId();
    }

    private function composeDraftData(string $body, ?string $repliedId = null): object
    {
        $data = (object) [
            Field::NAME => 'Test',
            'status' => Email::STATUS_DRAFT,
            'isHtml' => true,
            'from' => self::USER_ADDRESS,
            'to' => self::SENDER_ADDRESS,
            self::FIELD_BODY => $body,
        ];

        if ($repliedId) {
            $data->repliedId = $repliedId;
        }

        return $data;
    }

    private function composeQuote(Email $email): string
    {
        return '<p data-quote-start="true"><br></p><p>Wrote:</p><blockquote>' . $email->getBody() . '</blockquote>';
    }

    /**
     * @noinspection HtmlRequiredAltAttribute
     */
    private function composeContents(string ...$ids): string
    {
        $contents = '';

        foreach ($ids as $id) {
            $contents .= "<img src=\"?entryPoint=attachment&amp;id=$id\">";
        }

        return $contents;
    }

    /**
     * @return string[]
     */
    private function parseIds(string $contents): array
    {
        return InlineAttachmentUtil::extractIds($contents);
    }

    /**
     * @return Service<Email>
     */
    private function getEmailService(): Service
    {
        return $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Email::class);
    }

    private function getAttachment(string $id): Attachment
    {
        $attachment = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($id);

        $this->assertNotNull($attachment);

        return $attachment;
    }

    private function assertForbidden(callable $callback, ?string $messagePart = null): void
    {
        $exception = null;

        try {
            $callback();
        } catch (Forbidden $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception, 'Forbidden is not thrown.');

        if ($messagePart !== null) {
            $this->assertStringContainsString($messagePart, $exception->getMessage());
        }
    }

    private function assertBodyEquals(string $id, string $expected): void
    {
        $email = $this->getEntityManager()->getRDBRepositoryByClass(Email::class)->getById($id);

        $this->assertNotNull($email);
        $this->assertEquals($expected, $email->getBody());
    }

    private function assertRelated(string $attachmentId, string $emailId): void
    {
        $attachment = $this->getAttachment($attachmentId);

        $this->assertEquals(Email::ENTITY_TYPE, $attachment->getRelated()?->getEntityType());
        $this->assertEquals($emailId, $attachment->getRelated()?->getId());
    }

    private function assertNotRelated(string $attachmentId): void
    {
        $this->assertNull($this->getAttachment($attachmentId)->getRelatedId());
    }
}
