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

namespace tests\unit\Espo\Tools\Pdf\Util;

use Espo\Core\Acl;
use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\Attachment;
use Espo\Entities\Template;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Pdf\Util\Validation;
use PHPUnit\Framework\TestCase;

class ValidationTest extends TestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testValidation(): void
    {
        $template = $this->createMock(Template::class);

        $template->expects(self::any())
            ->method('isAttributeChanged')
            ->willReturnMap([
                [Template::FIELD_BODY, true],
                [Template::FIELD_HEADER, false],
                [Template::FIELD_FOOTER, false],
            ]);

        $acl = $this->createMock(Acl::class);

        $entityManager = $this->createMock(EntityManager::class);

        $repo = $this->createMock(RDBRepository::class);

        $entityManager->expects(self::any())
            ->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Attachment::class, $repo],
            ]);

        $template->expects(self::any())
            ->method('get')
            ->willReturnMap([
                [Template::FIELD_BODY, "<img src=\"?entryPoint=attachment&id=test-id\">"],
            ]);

        $template->expects(self::any())
            ->method('getFetched')
            ->willReturnMap([
                [Template::FIELD_BODY, null],
            ]);

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn('test-id');
        $attachment->method('getRole')->willReturn(Attachment::ROLE_INLINE_ATTACHMENT);

        $repo->expects(self::once())
            ->method('getById')
            ->with('test-id')
            ->willReturn($attachment);

        $acl->expects(self::once())
            ->method('checkEntityRead')
            ->with($attachment)
            ->willReturn(true);

        $validation = new Validation(
            acl: $acl,
            entityManager: $entityManager,
        );

        $validation->process($template);
    }

    public function testPromotingCommentReferenceMustNotBypassValidation(): void
    {
        $template = $this->createMock(Template::class);
        $template->method('isAttributeChanged')
            ->willReturnMap([
                [Template::FIELD_BODY, true],
                [Template::FIELD_HEADER, false],
                [Template::FIELD_FOOTER, false],
            ]);
        $template->method('getFetched')
            ->willReturnMap([
                [Template::FIELD_BODY, '<!-- ?entryPoint=attachment&id=secret-id -->'],
            ]);
        $template->method('get')
            ->willReturnMap([
                [Template::FIELD_BODY, '<img src="?entryPoint=attachment&id=secret-id">'],
            ]);

        $secretAttachment = $this->createMock(Attachment::class);
        $secretAttachment->method('getId')->willReturn('secret-id');
        $secretAttachment->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects(self::once())
            ->method('getById')
            ->with('secret-id')
            ->willReturn($secretAttachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Attachment::class, $repo],
            ]);

        $acl = $this->createMock(Acl::class);
        $validation = new Validation(acl: $acl, entityManager: $entityManager);

        $this->expectException(Forbidden::class);
        $validation->process($template);
    }

    public function testPromotingSingleQuotedOrHrefReferenceMustNotBypassValidation(): void
    {
        foreach (
            [
                "<img src='?entryPoint=attachment&id=single-id'>",
                '<a href="?entryPoint=attachment&id=single-id">link</a>',
            ] as $previousMarkup
        ) {
            $template = $this->createMock(Template::class);
            $template->method('isAttributeChanged')
                ->willReturnMap([
                    [Template::FIELD_BODY, true],
                    [Template::FIELD_HEADER, false],
                    [Template::FIELD_FOOTER, false],
                ]);
            $template->method('getFetched')
                ->willReturnMap([
                    [Template::FIELD_BODY, $previousMarkup],
                ]);
            $template->method('get')
                ->willReturnMap([
                    [Template::FIELD_BODY, '<img src="?entryPoint=attachment&id=single-id">'],
                ]);

            $inlineAttachment = $this->createMock(Attachment::class);
            $inlineAttachment->method('getId')->willReturn('single-id');
            $inlineAttachment->method('getRole')->willReturn(Attachment::ROLE_INLINE_ATTACHMENT);

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects(self::once())
                ->method('getById')
                ->with('single-id')
                ->willReturn($inlineAttachment);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->method('getRDBRepositoryByClass')
                ->willReturnMap([
                    [Attachment::class, $repo],
                ]);

            $acl = $this->createMock(Acl::class);
            $acl->expects(self::once())
                ->method('checkEntityRead')
                ->with($inlineAttachment)
                ->willReturn(false);

            $validation = new Validation(acl: $acl, entityManager: $entityManager);

            $thrown = false;
            try {
                $validation->process($template);
            } catch (Forbidden) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Expected Forbidden when promoting: {$previousMarkup}");
        }
    }

    public function testExistingDoubleQuotedInlineImageRemainsExemptOnTextEdit(): void
    {
        $template = $this->createMock(Template::class);
        $template->method('isAttributeChanged')
            ->willReturnMap([
                [Template::FIELD_BODY, true],
                [Template::FIELD_HEADER, false],
                [Template::FIELD_FOOTER, false],
            ]);
        $template->method('getFetched')
            ->willReturnMap([
                [Template::FIELD_BODY, '<p>Old</p><img src="?entryPoint=attachment&amp;id=existing-id">'],
            ]);
        $template->method('get')
            ->willReturnMap([
                [Template::FIELD_BODY, '<p>New</p><img src="?entryPoint=attachment&id=existing-id">'],
            ]);

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects(self::never())->method('getById');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Attachment::class, $repo],
            ]);

        $acl = $this->createMock(Acl::class);
        $validation = new Validation(acl: $acl, entityManager: $entityManager);

        $validation->process($template);
    }

    public function testHtmlEntityEncodedInlineAttachmentReferencesAreValidated(): void
    {
        $payloads = [
            '<img src="&#63;entryPoint=attachment&amp;id=secret-id">',
            '<img src="&#x3f;entryPoint=attachment&amp;id=secret-id">',
            '<img src="&#63entryPoint=attachment&amp;id=secret-id">',
            '<img src="?entryPoint=attachment&#38;id=secret-id">',
            '<img src="?entryPoint=attachment&amp&#105;d=secret-id">',
            '<img src="?entryPoint=attachment&AMP&#105;d=secret-id">',
            '<img src="?entryPoint=attachment&amp;i&#100;=secret-id">',
            '<img src="?entryPoint=attachment&amp;id=sec&#114;et-id">',
            '<img src="&quest;entryPoint&equals;attachment&amp;id=secret-id">',
            '<img src="?entryPoint=attach&#9;ment&amp;id=secret-id">',
            '<img src="?entryPoint=attach&Tab;ment&amp;id=secret-id">',
            "<img src=\"?entryPoint=attach\nment&id=secret-id\">",
            '<img src="?entryPoint=attachment&amp;id=sec&#9;ret-id">',
        ];

        foreach ($payloads as $payload) {
            $template = $this->createMock(Template::class);
            $template->method('isAttributeChanged')
                ->willReturnMap([
                    [Template::FIELD_BODY, true],
                    [Template::FIELD_HEADER, false],
                    [Template::FIELD_FOOTER, false],
                ]);
            $template->method('getFetched')->willReturn(null);
            $template->method('get')
                ->willReturnMap([
                    [Template::FIELD_BODY, $payload],
                ]);

            $inlineAttachment = $this->createMock(Attachment::class);
            $inlineAttachment->method('getId')->willReturn('secret-id');
            $inlineAttachment->method('getRole')->willReturn(Attachment::ROLE_INLINE_ATTACHMENT);

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects(self::once())
                ->method('getById')
                ->with('secret-id')
                ->willReturn($inlineAttachment);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->method('getRDBRepositoryByClass')
                ->willReturnMap([
                    [Attachment::class, $repo],
                ]);

            $acl = $this->createMock(Acl::class);
            $acl->expects(self::once())
                ->method('checkEntityRead')
                ->with($inlineAttachment)
                ->willReturn(false);

            $validation = new Validation(acl: $acl, entityManager: $entityManager);

            $thrown = false;
            try {
                $validation->process($template);
            } catch (Forbidden) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "AUDIT2-F3: Expected Forbidden for entity-encoded payload: {$payload}");
        }
    }

    public function testCommentedOutAndDataSrcReferencesAreNotExemptAsPreviousIds(): void
    {
        $previousMarkups = [
            '<!-- <img src="?entryPoint=attachment&id=hidden-id"> -->',
            '<!-- <img src="?entryPoint=attachment&id=hidden-id">',
            '<div data-src="?entryPoint=attachment&id=hidden-id"></div>',
        ];

        foreach ($previousMarkups as $previousMarkup) {
            $template = $this->createMock(Template::class);
            $template->method('isAttributeChanged')
                ->willReturnMap([
                    [Template::FIELD_BODY, true],
                    [Template::FIELD_HEADER, false],
                    [Template::FIELD_FOOTER, false],
                ]);
            $template->method('getFetched')
                ->willReturnMap([
                    [Template::FIELD_BODY, $previousMarkup],
                ]);
            $template->method('get')
                ->willReturnMap([
                    [Template::FIELD_BODY, '<img src="?entryPoint=attachment&id=hidden-id">'],
                ]);

            $inlineAttachment = $this->createMock(Attachment::class);
            $inlineAttachment->method('getId')->willReturn('hidden-id');
            $inlineAttachment->method('getRole')->willReturn(Attachment::ROLE_INLINE_ATTACHMENT);

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects(self::once())
                ->method('getById')
                ->with('hidden-id')
                ->willReturn($inlineAttachment);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->method('getRDBRepositoryByClass')
                ->willReturnMap([
                    [Attachment::class, $repo],
                ]);

            $acl = $this->createMock(Acl::class);
            $acl->expects(self::once())
                ->method('checkEntityRead')
                ->with($inlineAttachment)
                ->willReturn(false);

            $validation = new Validation(acl: $acl, entityManager: $entityManager);

            $thrown = false;
            try {
                $validation->process($template);
            } catch (Forbidden) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "AUDIT2-F4: Expected Forbidden when promoting: {$previousMarkup}");
        }
    }
}
