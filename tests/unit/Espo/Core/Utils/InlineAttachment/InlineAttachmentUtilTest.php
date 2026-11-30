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

namespace tests\unit\Espo\Core\Utils\InlineAttachment;

use Espo\Core\Utils\InlineAttachment\InlineAttachmentUtil;
use PHPUnit\Framework\TestCase;

class InlineAttachmentUtilTest extends TestCase
{
    public function testExtractIds(): void
    {
        $content =
            '<img src="?entryPoint=attachment&amp;id=a1">' .
            '<img src="?entryPoint=attachment&id=a2">' .
            '<img src="?entryPoint=attachment&amp;id=a1">' .
            '<a href="?entryPoint=download&amp;id=b1">';

        $this->assertEquals(['a1', 'a2'], InlineAttachmentUtil::extractIds($content));
        $this->assertEquals([], InlineAttachmentUtil::extractIds('no attachments'));
    }

    public function testReplaceIds(): void
    {
        $content =
            '<img src="?entryPoint=attachment&amp;id=a1">' .
            '<img src="?entryPoint=attachment&id=a1">' .
            '<img src="?entryPoint=attachment&amp;id=a12">' .
            '<img src="?entryPoint=attachment&amp;id=a2">';

        $expected =
            '<img src="?entryPoint=attachment&amp;id=c1">' .
            '<img src="?entryPoint=attachment&id=c1">' .
            '<img src="?entryPoint=attachment&amp;id=a12">' .
            '<img src="?entryPoint=attachment&amp;id=a2">';

        $this->assertEquals($expected, InlineAttachmentUtil::replaceIds($content, ['a1' => 'c1']));
        $this->assertEquals($content, InlineAttachmentUtil::replaceIds($content, []));
    }

    public function testReplace(): void
    {
        $content =
            '<img src="?entryPoint=attachment&amp;id=a1">' .
            "<img src='?entryPoint=attachment&id=a1'>" .
            '<img src="https://host/?entryPoint=attachment&amp;id=a1">' .
            '<img src=?entryPoint=attachment&amp;id=a1>' .
            '<img src="?entryPoint=attachment&amp;id=a2">';

        $expected =
            '<img src="cid:a1@espo">' .
            "<img src='cid:a1@espo'>" .
            '<img src="https://host/?entryPoint=attachment&amp;id=a1">' .
            '<img src=?entryPoint=attachment&amp;id=a1>' .
            '<img src="?entryPoint=attachment&amp;id=a2">';

        $replacer = fn (string $id) => $id === 'a1' ? "cid:$id@espo" : null;

        $this->assertEquals($expected, InlineAttachmentUtil::replace($content, $replacer));
    }

    public function testReplaceAtStart(): void
    {
        $content = '?entryPoint=attachment&amp;id=a1"';

        $this->assertEquals($content, InlineAttachmentUtil::replace($content, fn () => 'x'));
    }

    public function testReplaceNotQuoted(): void
    {
        $content =
            '<img src=?entryPoint=attachment&amp;id=a1>';

        $expected =
            "<img src=cid:a1@espo>";

        $replacer = fn (string $id) => $id === 'a1' ? "cid:$id@espo" : null;

        $this->assertEquals($expected, InlineAttachmentUtil::replace($content, $replacer, onlyQuoted: false));
    }

    public function testNeutralizeEncoded(): void
    {
        $neutralized = '<img src="?entryPoint=%61ttachment&amp;id=a1">';

        $encodedList = [
            '<img src="?entryPoint&#61;attachment&amp;id=a1">',
            '<img src="?entryPoint&#x3D;attachment&amp;id=a1">',
            '<img src="?entryPoint&#X3d;attachment&amp;id=a1">',
            '<img src="?entryPoint&#0061;attachment&amp;id=a1">',
            '<img src="?entryPoint&#61attachment&amp;id=a1">',
            '<img src="?entryPoint&equals;attachment&amp;id=a1">',
            '<img src="?&#101;ntryPoint=attachment&amp;id=a1">',
            '<img src="&quest;entryPoint=attachment&amp;id=a1">',
            '<img src="&#63;&#101;&#110;&#116;&#114;&#121;&#80;&#111;&#105;&#110;&#116;&#61;attachment&amp;id=a1">',
        ];

        foreach ($encodedList as $encoded) {
            $this->assertEquals($neutralized, InlineAttachmentUtil::neutralizeEncoded($encoded), $encoded);
        }

        $unchangedList = [
            // Literal.
            '<img src="?entryPoint=attachment&amp;id=a1">',
            // A different character, not '='.
            '<img src="?entryPoint&#615;attachment&amp;id=a1">',
            '<img src="?entryPoint&#x3D0;attachment&amp;id=a1">',
            // Not decoded by browsers into a live reference.
            '<img src="?entryPoint=%61ttachment&amp;id=a1">',
            // Other references are not touched.
            '<p>&#169; &#61; &#60;b&#62; &amp;#61;</p>',
            '<style>p::after { content: "&#61;"; }</style>',
        ];

        foreach ($unchangedList as $content) {
            $this->assertSame($content, InlineAttachmentUtil::neutralizeEncoded($content), $content);
        }
    }

    public function testNeutralizeEncodedPerformance(): void
    {
        $content = str_repeat('&#0000', 1_000_000) . str_repeat('?&#101;ntryPoint&#61', 100_000);

        $start = microtime(true);

        InlineAttachmentUtil::neutralizeEncoded($content);

        $this->assertLessThan(2.0, microtime(true) - $start);
    }

    public function testB1mAttributeCaseSensitivityAndSuffixEntityNeutralization(): void
    {
        // BLOCKER-1: extractAttributeIds() must be strictly case-sensitive on URL query token (subset of extractIds()),
        // while allowing case-insensitive HTML attribute names (SRC/HREF).
        $html =
            '<IMG SRC="?entryPoint=attachment&amp;id=ok1">' .
            "<A HREF='?entryPoint=attachment&id=ok2'>" .
            '<img src="?entrypoint=attachment&id=bad1">' .
            '<img src="?entryPoint=Attachment&id=bad2">' .
            '<img src="?entryPoint=attachment&ID=bad3">' .
            '<img src="?entryPoint=attachment&AMP;id=bad4">';

        $this->assertSame(['ok1', 'ok2'], InlineAttachmentUtil::extractAttributeIds($html));

        // BLOCKER-3: neutralizeEncoded() must neutralize entity-encoded separator, `id=`, and ID characters.
        $bypassList = [
            '<img src="?entryPoint=attachment&#38;id=secret1">',
            '<img src="?entryPoint=attachment&#x26;id=secret2">',
            '<img src="?entryPoint=attachment&AMP;id=secret3">',
            '<img src="?entryPoint=attachment&amp;&#105;d=secret4">',
            '<img src="?entryPoint=attachment&amp;i&#100;=secret5">',
            '<img src="?entryPoint=attachment&amp;id&#61;secret6">',
            '<img src="?entryPoint=attachment&amp;id&equals;secret7">',
            '<img src="?entryPoint=attachment&amp;id=&#97;bc123">',
            '<img src="?entryPoint=attachment&amp;id=a&#98;c123">',
        ];

        foreach ($bypassList as $payload) {
            $out = InlineAttachmentUtil::neutralizeEncoded($payload);
            $this->assertStringContainsString(
                '?entryPoint=%61ttachment',
                $out,
                "B1m/BLOCKER-3: neutralizeEncoded() must neutralize suffix/ID entity bypass: {$payload}"
            );
        }

        // Positive controls: exact literal forms (including extra query params) remain intact for allowlist checking.
        foreach ([
            '<img src="?entryPoint=attachment&amp;id=ok1">',
            '<img src="?entryPoint=attachment&id=ok2">',
            '<img src="?entryPoint=attachment&amp;id=ok1&amp;size=small">',
        ] as $literal) {
            $this->assertSame($literal, InlineAttachmentUtil::neutralizeEncoded($literal));
        }
    }
}
