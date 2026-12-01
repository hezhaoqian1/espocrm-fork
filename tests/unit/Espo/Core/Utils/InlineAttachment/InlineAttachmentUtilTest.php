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

    public function testExtractDecodedIdsHandlesHtml5EntitiesSemicolonLessAmpAndTabNewlineObfuscation(): void
    {
        $cases = [
            // BLOCKER-1: HTML5 semicolon-less &amp / &AMP followed by another character reference.
            ['<img src="?entryPoint=attachment&amp&#105;d=secret1">', 'secret1'],
            ['<img src="?entryPoint=attachment&AMP&#105;d=secret2">', 'secret2'],
            ['<img src="?entryPoint=attachment&amp&#x69;d=secret24">', 'secret24'],
            ['<img src="?entryPoint=attachment&amp&#105d=secret26">', 'secret26'],
            // BLOCKER-2: HTML5 ASCII tab/newline URL obfuscation (numeric, named, literal inside quotes).
            ['<img src="?entryPoint=attach&#9;ment&amp;id=secret4">', 'secret4'],
            ['<img src="?entryPoint=attach&#10;ment&amp;id=secret5">', 'secret5'],
            ['<img src="?entryPoint=attach&#13;ment&amp;id=secret6">', 'secret6'],
            ['<img src="?entryPoint=attach&Tab;ment&amp;id=secret7">', 'secret7'],
            ['<img src="?entryPoint=attach&NewLine;ment&amp;id=secret8">', 'secret8'],
            ['<img src="?entryPoint=attach&#x9ment&amp;id=secret18">', 'secret18'],
            ["<img src=\"?entryPoint=attach\tment&id=secret9\">", 'secret9'],
            ["<img src='?entryPoint=attach\nment&id=secret10'>", 'secret10'],
            ["<p>Don't break</p><img alt=\"a&quot;b\" src=\"?entryPoint=attach\r\nment&amp;id=sec&#9;ret12\">", 'secret12'],
            ['<img src=?entryPoint=attach&#9;ment&amp&#105;d=secret14>', 'secret14'],
            // Leading zeros & mid-ID entity encoding.
            ['<img src="&#0000000063;entryPoint=attachment&amp;id=sec&#114;et15">', 'secret15'],
        ];

        foreach ($cases as [$payload, $expectedId]) {
            $ids = InlineAttachmentUtil::extractDecodedIds($payload);
            $this->assertNotEmpty($ids, "Expected decoded ID '{$expectedId}' for payload: {$payload}");
            $this->assertSame(
                $expectedId,
                $ids[0],
                "Decoded ID '{$expectedId}' must be extracted first for payload: {$payload}"
            );
        }

        // Plain-text newline outside quotes must NOT glue adjacent words onto the ID.
        $plainWithNewline = "<p>?entryPoint=attachment&id=valid-id\nNextWord</p>";
        $this->assertSame(['valid-id'], InlineAttachmentUtil::extractDecodedIds($plainWithNewline));

        // Single-pass decoding must NOT double-decode `&amp;#63;` (browsers decode once to literal `&#63;`).
        $doubleEncoded = '<img src="&amp;#63;entryPoint=attachment&amp;id=double1">';
        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($doubleEncoded));
    }

    public function testHtml5DomExtractionHandlesCommentsAndLargeInputsWithoutBacktrackFailOpen(): void
    {
        // Standard closed and unclosed comments must not receive $previousIds credit.
        $this->assertSame(
            ['keep1'],
            InlineAttachmentUtil::extractAttributeIds(
                '<img src="?entryPoint=attachment&id=keep1"><!-- <img src="?entryPoint=attachment&id=hidden1"> -->'
            )
        );
        $this->assertSame(
            ['keep2'],
            InlineAttachmentUtil::extractAttributeIds(
                '<img src="?entryPoint=attachment&id=keep2"><!-- <img src="?entryPoint=attachment&id=hidden2">'
            )
        );

        // HTML5 abruptly-closed comments <!--> and <!---> and bang-closed --!> must NOT swallow live markup after them.
        $this->assertSame(
            ['id4'],
            InlineAttachmentUtil::extractAttributeIds('<!--><img src="?entryPoint=attachment&id=id4">')
        );
        $this->assertSame(
            ['id5'],
            InlineAttachmentUtil::extractAttributeIds('<!---><img src="?entryPoint=attachment&id=id5">')
        );
        $this->assertSame(
            ['id3'],
            InlineAttachmentUtil::extractAttributeIds('<!-- foo --!><img src="?entryPoint=attachment&id=id3">')
        );

        // Quoted attribute containing '<!--' must NOT eat subsequent live images or Handlebars markup.
        $withAttrComment = '<div title="<!--">x</div><table>{{#each list}}<tr><td><img src="?entryPoint=attachment&id=id6"></td></tr>{{/each}}</table>';
        $this->assertSame(['id6'], InlineAttachmentUtil::extractAttributeIds($withAttrComment));
        $this->assertSame(['id6'], InlineAttachmentUtil::extractDoubleQuotedSrcIds($withAttrComment));

        // BLOCKER-3: >1 MB comments (exceeding default pcre.backtrack_limit = 1,000,000) must not fail open.
        $hugeUnclosed = '<!--' . str_repeat('a', 1_100_000) . '<img src="?entryPoint=attachment&id=secret-big-1">';
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($hugeUnclosed));
        $this->assertSame([], InlineAttachmentUtil::extractDoubleQuotedSrcIds($hugeUnclosed));

        $hugeClosed = '<!--' . str_repeat('a', 1_100_000) . '<img src="?entryPoint=attachment&id=secret-big-2"> --><img src="?entryPoint=attachment&id=after-big">';
        $this->assertSame(['after-big'], InlineAttachmentUtil::extractAttributeIds($hugeClosed));
        $this->assertSame(['after-big'], InlineAttachmentUtil::extractDoubleQuotedSrcIds($hugeClosed));
    }

    public function testHtml5TokenizerNoInfiniteLoopsAndStrictLinearTimeOnAdversarialMarkup(): void
    {
        // R2 BLOCKER-A: all 5 infinite-loop DoS PoCs + malformed EOF sequences must terminate immediately.
        $eofAndMalformed = [
            '&<a',
            '<a src="&"',
            '<!-- --><a',
            '<!-- --><a ""',
            '<!-- --><a<',
            '<a',
            '<a ',
            '<a =',
            '<a ="',
            "<a ='",
            '<a /',
            '<',
            '</',
            '</a',
            '</a ',
            '<!',
            '<?',
            '<!--',
            '<style>',
            '<style></style',
            '<script><!--<script>',
            '<plaintext>',
            '<svg><![CDATA[',
        ];

        $start = microtime(true);

        foreach ($eofAndMalformed as $input) {
            $this->assertIsArray(InlineAttachmentUtil::extractDecodedIds($input));
            $this->assertIsArray(InlineAttachmentUtil::extractAttributeIds($input));
            $this->assertIsArray(InlineAttachmentUtil::extractDoubleQuotedSrcIds($input));
        }

        // Strict bounded performance on adversarial quotes, 50k nested divs, 40k comments (--> and --!>),
        // scope barriers, script dashes, and unmatched foreign end tags (no Lexbor O(depth^2) blowup).
        $advQuotes = str_repeat('<a "', 50_000) . str_repeat("<a '<a \"", 25_000);
        $advDeepDivs = str_repeat('<div>', 50_000) . '<img src="?entryPoint=attachment&id=deep-div">';
        $advDeepDivsObf = str_repeat('<div>', 50_000) . "<img src=\"?entryPoint=attach\nment&id=deep-obf\">";
        $advForeignUnmatched = str_repeat('<svg>', 50_000) . str_repeat('</math>', 50_000);
        $advScopeBarrier = '<svg><foreignObject><table>' . str_repeat('<div>', 50_000) .
            str_repeat('</foreignObject>', 50_000) . '</table></foreignObject></svg>';
        $advComments5k = str_repeat('<!---->', 5_000) . '<img src="?entryPoint=attachment&id=after-5k">';
        $advBangComments5k = str_repeat('<!----!>', 5_000) . '<img src="?entryPoint=attachment&id=after-5kb">';
        $advComments40k = str_repeat('<!---->', 40_000) . '<img src="?entryPoint=attachment&id=after-40k">';
        $advBangComments40k = str_repeat('<!----!>', 40_000) . '<img src="?entryPoint=attachment&id=after-40kb">';
        $advScript = '<script><!-- <script>' . str_repeat('a-', 100_000) . '</script>--></script>' .
            '<img src="?entryPoint=attachment&id=after-script">';

        // R5 Blocker 4 & 5 DoS PoCs: nested <template> recursion, 40k unique boolean attrs,
        // quote-desynced comment hiding 40k attrs, 1245 unique-attr Adoption Agency, and 2498 <div> + 9999 <br>.
        $tplCore = str_repeat('<div>', 2_400) . str_repeat('</x>', 3_400) . '&amp;';
        $advTplExp = str_repeat('<template>', 6) . '<noscript></noscript>' . $tplCore . str_repeat('</template>', 6);
        $manyAttrs = '';
        for ($i = 0; $i < 40_000; $i++) {
            $manyAttrs .= " a$i";
        }
        $advUniqueAttrs = "<noscript></noscript><img$manyAttrs src=\"?entryPoint=attachment&id=attr-dos\">";
        $advDesyncAttrs = "<!-- <a title=\" --><img alt=\">\"$manyAttrs src=\"?entryPoint=attachment&id=desync-dos\">";
        $advAa = '<noscript></noscript>';
        for ($i = 0; $i < 1_245; $i++) {
            $advAa .= "<b x$i><div>";
        }
        $advAa .= str_repeat('</b>', 1_245) . '<img src="?entryPoint=attachment&id=aa-dos">';
        $advDeepBr = '<noscript></noscript>' . str_repeat('<div>', 2_498) . str_repeat('<br>', 9_999) .
            '<img src="?entryPoint=attachment&id=deep-br">';
        $advDeepNsImgs = '<noscript>' . str_repeat('<div>', 2_498) .
            str_repeat('<img src="?entryPoint=attachment&id=deep-ns">', 9_999) . '</noscript>';

        // R6 Blocker 3 & 4 DoS PoCs: AFE cloning OOM (150KB attr on <b> x 2490 <p>, 3500 </p>, 300 unique <b> x 2190 <p>)
        // and O(N^2) unquoted/attr-name/tag-name strcspn tail rescanning.
        $advAfeOom = '<p><b x="' . str_repeat('A', 150_000) . '">a</p>' . str_repeat('<p>a', 2_490) .
            '<img src="?entryPoint=attachment&id=afe-oom">';
        $advAfeEndTagOom = '<p><b x="' . str_repeat('A', 150_000) . '">a</p>' . str_repeat('<img src=x></p>', 3_400) .
            '<img src="?entryPoint=attachment&id=afe-end-oom">';
        $b300 = '';
        for ($i = 0; $i < 300; $i++) {
            $b300 .= "<b x$i>";
        }
        $advAfeNodes = "<noscript></noscript><p>{$b300}a</p>" . str_repeat('<p>a', 2_190) .
            '<img src="?entryPoint=attachment&id=afe-nodes">';
        $advUnquotedRescan = str_repeat('<br/x=', 4_000) . str_repeat('a', 3_950_000) . '>&amp;';
        $advTplUnquotedRescan = '<template><template>' . $advUnquotedRescan . '</template></template>';
        $advTagNameRescan = str_repeat('<a', 2_400) . str_repeat('a', 3_950_000) . '&amp;';

        // R7 PoCs A1-A4 (rewind cache poisoning) & PoC B/B2 (tiny-attr-node AFE cloning OOM).
        $advPoisonAttrName = "<!-- <a x=' --><noscript></noscript><img{$manyAttrs} src=\"?entryPoint=attachment&id=poison-attr\">' zzzzz>";
        $advPoisonUnquoted = "<!-- <a x=' --><noscript></noscript><img q=1{$manyAttrs} src=\"?entryPoint=attachment&id=poison-unq\">' y=zzzzz>";
        $advPoisonAfe = "<!-- <a x=' -->{$advAfeOom}' z>";
        $tinyAttrs = [];
        for ($c = 1; $c <= 127; $c++) {
            $ch = chr($c);
            if (in_array($ch, [' ', "\t", "\n", "\r", "\f", '/', '=', '>'], true) || ($c >= 65 && $c <= 90)) {
                continue;
            }
            $tinyAttrs[] = $ch;
        }
        $tinyAttrStr = ' ' . implode(' ', $tinyAttrs);
        $tinyBs = '';
        for ($k = 0; $k < 20; $k++) {
            $tinyBs .= '<b' . $tinyAttrStr . " k$k>";
        }
        $advTinyAttrAfeAttr = "<p>{$tinyBs}a</p>" . str_repeat('<p>a', 2_138) . '<img src="?entryPoint=attachment&id=tiny-afe">';
        $advTinyAttrAfeDec = "<p>{$tinyBs}a</p>" . str_repeat('<p>a', 1_800) . '&amp;';

        // R8 Blockers 1-3: end-tag attributes OOM/O(N^2), interleaved bogus-comment flood OOM, and <hr> button-scope DoS.
        $advEndTagUnique = "<noscript></noscript></div{$manyAttrs}><img src=\"?entryPoint=attachment&id=end-uniq\">";
        $advEndTagOomAttr = '<noscript></noscript></div' . str_repeat(' a', 1_500_000) . '><img src="?entryPoint=attachment&id=end-oom">';
        $advEndTagOomDec = '</div' . str_repeat(' a', 1_500_000) . '>&amp;';
        $advEndTagRewind = "<!-- </div x=' --><img{$manyAttrs} src=\"?entryPoint=attachment&id=end-rew\">' z>";
        $advBogusFloodAttr = str_repeat('a<!>', 99_990) . '<img src="?entryPoint=attachment&id=bogus-flood">';
        $advBogusFloodDec = str_repeat('a<!>', 99_990) . '&amp;';
        $advHrAttr = '<noscript></noscript>' . str_repeat('<span>', 2_495) . str_repeat('<hr>', 9_995) .
            '<img src="?entryPoint=attachment&id=hr-dos">';
        $advHrTplDec = str_repeat('<template>', 5) . str_repeat('<span>', 2_480) . str_repeat('<hr>', 9_995) .
            '&amp;' . str_repeat('</template>', 5);

        // R9 Blocker: Lexbor tkz->parse_errors OOM families (500k unquoted/attr-name quotes/equals/backticks,
        // 500k malformed/unknown entities, 500k NUL bytes) must fail closed under memory_limit=128M, while
        // legitimate large `&nbsp;` tables stay live.
        $advErrUnqQuote = '<div a=x' . str_repeat('"', 500_000) . '><img src="?entryPoint=attachment&id=err-uq">';
        $advErrAttrName = '<div ' . str_repeat('"', 500_000) . '><img src="?entryPoint=attachment&id=err-an">';
        $advErrUnqEq = '<div a=x' . str_repeat('=', 500_000) . '>&amp;';
        $advErrBadEntity = str_repeat('&#;', 500_000) . '<img src="?entryPoint=attachment&id=err-ent1">';
        $advErrUnknownEntity = str_repeat('&x;', 500_000) . '<a></a>';
        $advErrNulFlood = '<div>' . str_repeat("\x00", 500_000) . '</div><img src="?entryPoint=attachment&id=err-nul">';
        $validNbspTable = '<div>' . str_repeat('&nbsp;', 100_000) . '</div><img src="?entryPoint=attachment&id=ok-nbsp">';

        // R10 Blocker: `<template>` 6x `$el->innerHTML` quote-escape amplification (AFE + 3.98MB single-quoted `"`).
        $advTplQuoteAmp = "<template><p><b x='" . str_repeat('"', 1_992) . "'>a</p>"
            . str_repeat('<p>a', 1_992)
            . "<div x='" . str_repeat('"', 3_978_000) . "'>&amp;</div>"
            . "<img src=\"?entryPoint=attach\nment&id=tpl-amp-caught\"></template>";

        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($advQuotes));
        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($advTplExp));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advUniqueAttrs));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advDesyncAttrs));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advPoisonAttrName));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advPoisonUnquoted));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advPoisonAfe));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advTinyAttrAfeAttr));
        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($advTinyAttrAfeDec));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advEndTagUnique));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advEndTagOomAttr));
        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($advEndTagOomDec));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advEndTagRewind));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advBogusFloodAttr));
        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($advBogusFloodDec));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advHrAttr));
        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($advHrTplDec));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advErrUnqQuote));
        $this->assertSame([], InlineAttachmentUtil::extractDoubleQuotedSrcIds($advErrAttrName));
        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($advErrUnqEq));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advErrBadEntity));
        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($advErrUnknownEntity));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advErrNulFlood));
        $this->assertSame(['ok-nbsp'], InlineAttachmentUtil::extractAttributeIds($validNbspTable));
        $this->assertSame(['tpl-amp-caught'], InlineAttachmentUtil::extractDecodedIds($advTplQuoteAmp));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advAa));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advAfeOom));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advAfeEndTagOom));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advAfeNodes));
        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($advUnquotedRescan));
        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($advTplUnquotedRescan));
        $this->assertSame([], InlineAttachmentUtil::extractDecodedIds($advTagNameRescan));
        $this->assertSame(['deep-br'], InlineAttachmentUtil::extractAttributeIds($advDeepBr));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advDeepNsImgs));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advDeepDivs));
        $this->assertContains('deep-obf', InlineAttachmentUtil::extractDecodedIds($advDeepDivsObf));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advForeignUnmatched));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advScopeBarrier));
        $this->assertSame(['after-5k'], InlineAttachmentUtil::extractAttributeIds($advComments5k));
        $this->assertSame(['after-5kb'], InlineAttachmentUtil::extractAttributeIds($advBangComments5k));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advComments40k));
        $this->assertSame([], InlineAttachmentUtil::extractAttributeIds($advBangComments40k));
        $this->assertSame(['after-script'], InlineAttachmentUtil::extractAttributeIds($advScript));
        $this->assertLessThan(2.0, microtime(true) - $start);
    }

    public function testHtml5AttributeCommentRawTextAndForeignContentParity(): void
    {
        // R2 BLOCKER-B + R3 BLOCKER-3/4/5: unquoted attributes / attribute names containing quotes or '<',
        // comments before tags, foreign CDATA desync bombs, SVG/MathML namespace separation, MathML <mglyph>,
        // <noscript> dual-mode (JS-on & JS-off), foreign breakout tags, and trailing EOF tags.
        $attrBypasses = [
            ["<img alt=x\" src=\"?entryPoint=attach\nment&id=secret-u1\">", 'secret-u1'],
            ["<img \" src=\"?entryPoint=attach\nment&id=secret-u2\">", 'secret-u2'],
            ["<img ' src='?entryPoint=attach\tment&id=secret-u3'>", 'secret-u3'],
            ["<img alt=< src=\"?entryPoint=attach\nment&id=secret-u4\">", 'secret-u4'],
            ["<img < src=\"?entryPoint=attach\nment&id=secret-u5\">", 'secret-u5'],
            ["<img src=\"?entryPoint=attach\nment&id=secret-u6\" alt=x\"", 'secret-u6'],
            ["<img alt=a\" src=\"?entryPoint=attachment&id=sec\tret-u7\">", 'secret-u7'],
            ["<!-- <a alt=\" --><img src=\"?entryPoint=attach\nment&id=secret-u8\">", 'secret-u8'],
            ["<svg><foreignObject><div><![CDATA[ > <img src=\"?entryPoint=attach\nment&id=secret-u9\"> ]]></div></foreignObject></svg>", 'secret-u9'],
            ["<svg><div><![CDATA[ > <img src=\"?entryPoint=attach\nment&id=secret-u10\"> ]]>", 'secret-u10'],
            ["<img = src=\"?entryPoint=attach\nment&id=secret-u11\">", 'secret-u11'],
            ["<img/src=\"?entryPoint=attach\nment&id=secret-u12\"/>", 'secret-u12'],
            ["<img alt=\"x\"src=\"?entryPoint=attach\nment&id=secret-u13\">", 'secret-u13'],
            // R3 BLOCKER-3: foreign CDATA desync bombs.
            ["<svg><![CDATA[ > <!-- ]]><img src=\"?entryPoint=attach\nment&id=bomb-1\">-->", 'bomb-1'],
            ["<svg><![CDATA[ > <a alt=\" ]]><img src=\"?entryPoint=attach\nment&id=bomb-2\">\"", 'bomb-2'],
            ["<svg><![CDATA[ > <a alt=' ]]><img src='?entryPoint=attach\nment&id=bomb-3'>'", 'bomb-3'],
            ["<svg><![CDATA[ > <div><plaintext> ]]><img src=\"?entryPoint=attach\nment&id=bomb-4\">", 'bomb-4'],
            ["<svg><![CDATA[ > </svg><plaintext> ]]><img src=\"?entryPoint=attach\nment&id=bomb-5\">", 'bomb-5'],
            ["<svg><![CDATA[ > </svg><style> ]]><img src=\"?entryPoint=attach\nment&id=bomb-6\"></style>", 'bomb-6'],
            ["<math><![CDATA[ > <!-- ]]><img src=\"?entryPoint=attach\nment&id=bomb-8\">-->", 'bomb-8'],
            ["<svg><foreignObject><![CDATA[ > <!-- ]]><img src=\"?entryPoint=attach\nment&id=bomb-9\">--></foreignObject></svg>", 'bomb-9'],
            // R3 BLOCKER-4: SVG vs MathML namespace separation & <mglyph> MathML exception.
            ["<svg><mi><plaintext><img src=\"?entryPoint=attach\nment&id=ns-s1\">", 'ns-s1'],
            ["<svg><mi><style><img src=\"?entryPoint=attach\nment&id=ns-s2\"></style></mi></svg>", 'ns-s2'],
            ["<math><foreignObject><plaintext><img src=\"?entryPoint=attach\nment&id=ns-m1\">", 'ns-m1'],
            ["<math><desc><style><img src=\"?entryPoint=attach\nment&id=ns-m2\"></style></desc></math>", 'ns-m2'],
            ["<math><title><style><img src=\"?entryPoint=attach\nment&id=ns-m3\"></style></title></math>", 'ns-m3'],
            ["<math><svg><foreignObject><plaintext><img src=\"?entryPoint=attach\nment&id=ns-m4\">", 'ns-m4'],
            ["<svg><math><mi><style><img src=\"?entryPoint=attach\nment&id=ns-s3\"></style></mi></math></svg>", 'ns-s3'],
            ["<math><mi><mglyph><style><img src=\"?entryPoint=attach\nment&id=ns-m5\"></style></mglyph></mi></math>", 'ns-m5'],
            // R3 BLOCKER-5 + R5 Blocker 1: <noscript> dual-mode including `noframes`/`noembed` alias collision.
            ["<noscript><!--</noscript><img src=\"?entryPoint=attach\nment&id=ns-js-on\">-->", 'ns-js-on'],
            ["<noscript><img src=\"?entryPoint=attach\nment&id=ns-js-off\"></noscript>", 'ns-js-off'],
            ["<svg><foreignObject><p><noscript>noframes noembed<!--</noscript><![CDATA[ > <img src=\"?entryPoint=attach\nment&id=r5-b1\"> ]]>--></foreignObject></svg>", 'r5-b1'],
            // R6 Blocker 1a: <noframes> vs <noscript> in WHATWG HTML5 "in template" insertion mode (§13.2.6.4.18).
            ["<template><noscript></template><style><!--</noscript><td><svg></td><![CDATA[ > </template><style> ]]></svg></template><img src=\"?entryPoint=attach\nment&id=r6-b1a\"></style>-->", 'r6-b1a'],
        ];

        foreach ($attrBypasses as [$payload, $expectedId]) {
            $ids = InlineAttachmentUtil::extractDecodedIds($payload);
            $this->assertContains(
                $expectedId,
                $ids,
                "extractDecodedIds() must extract '{$expectedId}' from: {$payload}"
            );
        }

        // R2 BLOCKER-C + R3 BLOCKER-2/4/5: non-rendered comments, mXSS splice sequences, bogus comments,
        // DOCTYPE, end-tag attrs, RAWTEXT/RCDATA/script/noscript/plaintext/template, foreign CDATA,
        // SVG/MathML namespace & integration-point boundaries, <font color|face|size>, foreign </p>/</br>,
        // HTML scope barriers, NUL tag names, non-ASCII tag bytes, duplicate attributes, non-src/href values,
        // and unclosed EOF tags must NOT receive $previousIds credit.
        $nonRendered = [
            '<div alt=x"><!-- <img src="?entryPoint=attachment&id=hidden-1"> -->"</div>',
            "<div alt=x'><!-- <img src=\"?entryPoint=attachment&id=hidden-2\"> -->'</div>",
            "<div '><!-- <img src=\"?entryPoint=attachment&id=hidden-3\"> -->'</div>",
            '<textarea><!-- <img src="?entryPoint=attachment&id=hidden-4"> --></textarea>',
            '<textarea><img src="?entryPoint=attachment&id=hidden-4b"></textarea>',
            '<! <img src="?entryPoint=attachment&id=hidden-6"> >',
            '<?xml <img src="?entryPoint=attachment&id=hidden-7"> ?>',
            '</ <img src="?entryPoint=attachment&id=hidden-8"> >',
            '<!DOCTYPE html PUBLIC "<img src=\"?entryPoint=attachment&id=hidden-9\">">',
            '</div src="?entryPoint=attachment&id=hidden-10">',
            '<svg><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-11"> ]]></svg>',
            '<svg><svg></svg><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-11b"> ]]></svg>',
            '<math><annotation-xml><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12"> ]]></annotation-xml></math>',
            '<math><annotation-xml encoding="text/html"><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12b"> ]]></annotation-xml></math>',
            '<math><annotation-xml encoding="text&#47;html"><style><img src="?entryPoint=attachment&id=hidden-12c"></style></annotation-xml></math>',
            '<math><annotation-xml encoding="application&#47;xhtml+xml"><style><img src="?entryPoint=attachment&id=hidden-12d"></style></annotation-xml></math>',
            '<svg><foreignObject><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12e"> ]]></foreignObject></svg>',
            '<svg><foreignObject><br><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12f"> ]]></foreignObject></svg>',
            '<svg><foreignObject><div></div><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12g"> ]]></foreignObject></svg>',
            '<svg><foreignObject><svg></svg><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12h"> ]]></foreignObject></svg>',
            '<svg><foreignObject></p><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12i"> ]]></svg>',
            '<svg><foreignObject></br><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12j"> ]]></svg>',
            '<svg><mi><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12k"> ]]></mi></svg>',
            '<math><foreignObject><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12l"> ]]></foreignObject></math>',
            '<svg><annotation-xml encoding="text/html"><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12m"> ]]></annotation-xml></svg>',
            '<math><title><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12n"> ]]></title></math>',
            '<math><mi><mglyph><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12o"> ]]></mglyph></mi></math>',
            '<math><mi><malignmark><![CDATA[ > <img src="?entryPoint=attachment&id=hidden-12p"> ]]></malignmark></mi></math>',
            '<svg><font color=1><style><img src="?entryPoint=attachment&id=hidden-12q"></style></svg>',
            '<svg><font COLOR><style><img src="?entryPoint=attachment&id=hidden-12r"></style></svg>',
            '<svg><font face=a><style><img src="?entryPoint=attachment&id=hidden-12s"></style></svg>',
            '<svg><font size=1><style><img src="?entryPoint=attachment&id=hidden-12t"></style></svg>',
            '<svg></p><style><img src="?entryPoint=attachment&id=hidden-12u"></style></svg>',
            '<svg></br><style><img src="?entryPoint=attachment&id=hidden-12v"></style></svg>',
            '<math></p><style><img src="?entryPoint=attachment&id=hidden-12w"></style></math>',
            '<svg><foreignObject><table></foreignObject><style><img src="?entryPoint=attachment&id=hidden-12x"></style></table></foreignObject></svg>',
            '<svg><foreignObject><template></foreignObject><style><img src="?entryPoint=attachment&id=hidden-12y"></style></template></foreignObject></svg>',
            '<template><img src="?entryPoint=attachment&id=hidden-12z"></template>',
            '<template><svg><template></template><img src="?entryPoint=attachment&id=hidden-12z2"></svg></template>',
            '<noscript><img src="?entryPoint=attachment&id=hidden-ns"></noscript>',
            '<noscript><!--</noscript><img src="?entryPoint=attachment&id=hidden-ns-comment">--></noscript>',
            '<noscript><a title="</noscript><style>"></a></noscript><img src="?entryPoint=attachment&id=hidden-ns-style"></style>',
            '<div><noscript></div><img src="?entryPoint=attachment&id=hidden-ns-div"></noscript>',
            '<noscript src="?entryPoint=attachment&id=hidden-ns-self"></noscript>',
            "<img\x00 src=\"?entryPoint=attachment&id=hidden-nul\">",
            "<\xE9 src=\"?entryPoint=attachment&id=hidden-cp1252\">",
            '<script><!-- <script> var x = "</script><img src=\'?entryPoint=attachment&id=hidden-13\'>"; --> </script>',
            '<plaintext><img src="?entryPoint=attachment&id=hidden-14"></plaintext><img src="?entryPoint=attachment&id=hidden-15">',
            '<img src="https://safe.example/x.png" src="?entryPoint=attachment&id=hidden-16">',
            "<div title='x src=\"?entryPoint=attachment&id=hidden-17\"'></div>",
            '<p> src="?entryPoint=attachment&id=hidden-18"</p>',
            '<img src="?entryPoint=attachment&id=hidden-19"',
            // R3 BLOCKER-2: mXSS token-splicing sequences must return [].
            '<<!-- -->img src="?entryPoint=attachment&id=mxss-1">',
            '<<!-->img src="?entryPoint=attachment&id=mxss-2">',
            '<<!x>img src="?entryPoint=attachment&id=mxss-3">',
            '<<?x>img src="?entryPoint=attachment&id=mxss-4">',
            '<</>img src="?entryPoint=attachment&id=mxss-5">',
            '<</!>img src="?entryPoint=attachment&id=mxss-6">',
            '<<!DOCTYPE html>img src="?entryPoint=attachment&id=mxss-7">',
            '<svg><<![CDATA[]]>img src="?entryPoint=attachment&id=mxss-8"></svg>',
            '<<!-- -->a href="?entryPoint=attachment&id=mxss-9">x</a>',
            // R4/R5 full WHATWG HTML5 tree-construction differentials (foster parenting, frameset, adoption agency,
            // foreign breakout/closing, and hidden-literal + live-entity collision).
            '<head></head><frameset><img src="?entryPoint=attachment&id=r4-frameset1"></frameset>',
            '<frameset><img src="?entryPoint=attachment&id=r4-frameset2"></frameset>',
            '<table><svg><g><![CDATA[ > <img src="?entryPoint=attachment&id=r4-foster-cdata"> ]]></g></svg></table>',
            '<svg><foreignObject><p><svg><g><![CDATA[ > <img src="?entryPoint=attachment&id=r4-fo-p-svg"> ]]></g></svg></foreignObject></svg>',
            '<svg><script><!--</script><img src="?entryPoint=attachment&id=r4-svg-script">--></svg>',
            '<div><svg></div><![CDATA[<img src="?entryPoint=attachment&id=r4-div-svg-bogus">]]>',
            '<svg><![CDATA[<img src="?entryPoint=attachment&id=r5-case-d">]]></svg><img src="&#63;entryPoint=attachment&id=r5-case-d">',
            '<!-- <img src="?entryPoint=attachment&id=r5-case-d2"> --><img src=?entryPoint=attachment&id=r5-case-d2>',
            '<img src="?entryPoint=attachment&amp;amp;id=r5-double-amp">',
            '<svg><a xlink:href="?entryPoint=attachment&id=r5-xlink"></a></svg>',
            // R5 Blocker 2, Blocker 3, and inert HTML elements carrying src/href.
            '<template><noscript></template><img src="?entryPoint=attachment&id=r5-b2">',
            '<head><noscript>noframes noembed</noscript></head><frameset><img src="?entryPoint=attachment&id=r5-b3a"></frameset>',
            '<head><noscript>noframes noembed xmp</noscript></head><frameset><img src="?entryPoint=attachment&id=r5-b3b"></frameset>',
            '<style src="?entryPoint=attachment&id=r5-inert-style"></style>',
            '<script src="?entryPoint=attachment&id=r5-inert-script"></script>',
            '<template src="?entryPoint=attachment&id=r5-inert-tpl"></template>',
            '<meta src="?entryPoint=attachment&id=r5-inert-meta">',
            '<body src="?entryPoint=attachment&id=r5-inert-body"></body>',
            // R6 Blocker 1b, Blocker 2 (leading UTF-8 BOM + <frameset>), and inert foreign elements.
            '<template><noscript></template><a title="</noscript><td><svg></td><![CDATA[ > </template> ]]></svg>"></a><img src="?entryPoint=attachment&id=r6-b1b">',
            "\xEF\xBB\xBF<frameset><img src=\"?entryPoint=attachment&id=r6-bom-frameset\"></frameset>",
            '<svg><script src="?entryPoint=attachment&id=r6-svg-script"></script></svg>',
            '<svg><style src="?entryPoint=attachment&id=r6-svg-style"></style></svg>',
        ];

        foreach ($nonRendered as $markup) {
            $this->assertSame(
                [],
                InlineAttachmentUtil::extractAttributeIds($markup),
                "extractAttributeIds() must return [] for non-rendered markup: {$markup}"
            );
            $this->assertSame(
                [],
                InlineAttachmentUtil::extractDoubleQuotedSrcIds($markup),
                "extractDoubleQuotedSrcIds() must return [] for non-rendered markup: {$markup}"
            );
        }

        // Positive live-markup parity controls verified against PHP 8.4 \Dom\HTMLDocument.
        $liveControls = [
            ['<style>/* <!-- */ </style><img src="?entryPoint=attachment&id=live-1">', ['live-1']],
            ['<script><!-- <script> var x = "</script>"; --> </script><img src="?entryPoint=attachment&id=live-2">', ['live-2']],
            ['<iframe><img src="?entryPoint=attachment&id=nope"></iframe><img src="?entryPoint=attachment&id=live-3">', ['live-3']],
            ['<title><img src="?entryPoint=attachment&id=nope"></title><img src="?entryPoint=attachment&id=live-4">', ['live-4']],
            ['<![CDATA[ > <img src="?entryPoint=attachment&id=live-5"> ]]>', ['live-5']],
            ['<svg><style><img src="?entryPoint=attachment&id=live-6"></style></svg>', ['live-6']],
            ['<math><annotation-xml encoding="text/html"><div><![CDATA[ > <img src="?entryPoint=attachment&id=live-7"> ]]></div></annotation-xml></math>', ['live-7']],
            ['<svg><foreignObject><div><![CDATA[ > <img src="?entryPoint=attachment&id=live-8"> ]]></div></foreignObject></svg>', ['live-8']],
            ['<svg><font id=x><style><img src="?entryPoint=attachment&id=live-9"></style></svg>', ['live-9']],
            ['<svg><script><img src="?entryPoint=attachment&id=live-10"></script></svg>', ['live-10']],
            ['<template><img src="?entryPoint=attachment&id=nope"></template><img src="?entryPoint=attachment&id=live-11">', ['live-11']],
            ['<template><svg></template><img src="?entryPoint=attachment&id=live-12">', ['live-12']],
            ['<noscript>fallback</noscript><img src="?entryPoint=attachment&id=live-13">', ['live-13']],
            // R4/R5 tree-construction positive controls.
            ['<div><svg></div><![CDATA[ > <img src="?entryPoint=attachment&id=live-14"> ]]>', ['live-14']],
            ['<table><td></table><img src="?entryPoint=attachment&id=live-15">', ['live-15']],
            ['<b><i></b><img src="?entryPoint=attachment&id=live-16"></i>', ['live-16']],
            ['<svg><foreignObject><p><hr><img src="?entryPoint=attachment&id=live-17"></foreignObject></svg>', ['live-17']],
            ['<meta charset="utf-16"><img src="?entryPoint=attachment&id=live-18">', ['live-18']],
        ];

        foreach ($liveControls as [$markup, $expected]) {
            $this->assertSame(
                $expected,
                InlineAttachmentUtil::extractAttributeIds($markup),
                "Live control failed for extractAttributeIds: {$markup}"
            );
            $this->assertSame(
                $expected,
                InlineAttachmentUtil::extractDoubleQuotedSrcIds($markup),
                "Live control failed for extractDoubleQuotedSrcIds: {$markup}"
            );
        }

        // PDF compact-src parity: whitespace around '=' or '/src=' or single quotes is not replaced by HtmlComposer
        // so must not be credited by extractDoubleQuotedSrcIds().
        $this->assertSame([], InlineAttachmentUtil::extractDoubleQuotedSrcIds('<img src = "?entryPoint=attachment&id=pdf-space">'));
        $this->assertSame([], InlineAttachmentUtil::extractDoubleQuotedSrcIds('<img/src="?entryPoint=attachment&id=pdf-slash">'));
        $this->assertSame([], InlineAttachmentUtil::extractDoubleQuotedSrcIds('<svg><![CDATA[<img src="?entryPoint=attachment&id=pdf-c">]]></svg><img src = "?entryPoint=attachment&id=pdf-c">'));
        $this->assertSame(['pdf-slash'], InlineAttachmentUtil::extractAttributeIds('<img/src="?entryPoint=attachment&id=pdf-slash">'));
        $this->assertSame(['pdf-space'], InlineAttachmentUtil::extractAttributeIds('<img src = "?entryPoint=attachment&id=pdf-space">'));
    }

    public function testR7F1NeutralizeEncodedBlocksWhitespaceAndNamedTabNewlineObfuscation(): void
    {
        $payloads = [
            'literal_tab_in_token' => "<img src=\"?entryPoint=attach\tment&id=SECRET1\">",
            'literal_lf_in_token' => "<img src=\"?entryPoint=attach\nment&id=SECRET2\">",
            'literal_cr_in_token' => "<img src=\"?entryPoint=attach\rment&id=SECRET2B\">",
            'dec_tab_in_token' => '<img src="?entryPoint=attach&#9;ment&id=SECRET3">',
            'hex_lf_in_token' => '<img src="?entryPoint=attach&#x0a;ment&id=SECRET4">',
            'named_tab_in_token' => '<img src="?entryPoint=attach&Tab;ment&id=SECRET5">',
            'named_nl_in_token' => '<img src="?entryPoint=attach&NewLine;ment&id=SECRET6">',
            'tab_before_amp' => "<img src=\"?entryPoint=attachment\t&id=SECRET7\">",
            'dec_tab_in_id_key' => '<img src="?entryPoint=attachment&i&#9;d=SECRET8">',
            'named_tab_after_eq' => '<img src="?entryPoint=attachment&amp;id=&Tab;SECRET9">',
            'amp_no_semi_in_suffix' => '<img src="?entryPoint=attachment&amp&#9;id=SECRET10">',
            'id_split_named_tab' => '<img src="?entryPoint=attachment&amp;id=SEC&Tab;RET11">',
            'id_split_literal_tab' => "<img src=\"?entryPoint=attachment&amp;id=SEC\tRET12\">",
            'id_split_literal_lf' => "<img src=\"?entryPoint=attachment&amp;id=SEC\nRET13\">",
            // R3 Blocker 1: entity-encoded token immediately after a literal token.
            'adjacent_dec_quest' => '<img src="?entryPoint=attachment&#63;entryPoint=attach&#9;ment&id=VICTIM1">',
            'adjacent_named_quest' => '<img src="?entryPoint=attachment&quest;entryPoint=attachment&id=VICTIM2">',
            'adjacent_hex_quest' => '<img src="?entryPoint=attachment&#x3f;entryPoint=attach&#9;ment&id=VICTIM3">',
            // R3 Blocker 2: quoted attribute URLs with >4096 prefix, '=', '<', or opposite quote before '?'.
            'quoted_long_prefix' => '<img src="' . str_repeat(' ', 4_100) . "?entryPoint=attachment&id=LEGIT\tVICTIM4\">",
            'quoted_path_equals' => "<img src=\"./a=b/../?entryPoint=attachment&id=LEGIT\tVICTIM5\">",
            'quoted_path_lt' => "<img src=\"</../?entryPoint=attachment&id=LEGIT\tVICTIM6\">",
            'quoted_path_sq' => "<img src=\"'/../?entryPoint=attachment&id=LEGIT\tVICTIM7\">",
            // R4: HTML5 RCDATA/RAWTEXT/bogus-comment/foreign-CDATA/script-escaped/noscript/template/EOF-unclosed bypasses.
            'textarea_unclosed_quote' => "<textarea><a x=\"</textarea><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM8\">",
            'title_unclosed_quote' => "<title><a x=\"</title><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM9\">",
            'xmp_unclosed_quote' => "<xmp><a x=\"</xmp><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM10\">",
            'iframe_unclosed_quote' => "<iframe><a x=\"</iframe><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM11\">",
            'noembed_unclosed_quote' => "<noembed><a x=\"</noembed><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM12\">",
            'noframes_unclosed_quote' => "<noframes><a x=\"</noframes><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM13\">",
            'bogus_pi_unclosed_quote' => "<?<a x=\"><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM14\">",
            'bogus_bang_unclosed_quote' => "<!<a x=\"><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM15\">",
            'bogus_endtag_unclosed_quote' => "</1<a x=\"><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM16\">",
            'doctype_unclosed_quote' => "<!DOCTYPE html PUBLIC \"<a x=\"><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM17\">",
            'attr_name_eq_quote' => "<a =\"x><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM18\">",
            'attr_slash_eq_quote' => "<a/=\"x><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM19\">",
            'attr_after_quoted_eq_quote' => "<a b=\"\"=\"x><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM20\">",
            'svg_self_closing_script' => "<svg><script/><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM21\"></svg>",
            'svg_self_closing_style' => "<svg><style/><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM22\"></svg>",
            'svg_cdata_unclosed_quote' => "<svg><![CDATA[<a x=\"]]><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM23\"></svg>",
            'script_fake_close_tag' => "<script>/* </scriptx><a x=\" */</script><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM24\">",
            'style_fake_close_tag' => "<style>/* </stylex><a x=\" */</style><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM25\">",
            'script_escaped_comment' => "<script><!-- <script>/* </script><a x=\" */</script><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM26\">",
            'noscript_js_on' => "<noscript><a x=\"</noscript><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM27\">",
            'template_quoted_ws' => "<template><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM28\"></template>",
            'eof_unclosed_dq_attr' => "<img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM29",
            'eof_unclosed_sq_attr' => "<img src='?entryPoint=attachment&id=LEGIT\tVICTIM30",
            // R5 Blocker 1: EOF before-attribute-value (`x=`, `x=   `, single-quoted, after `<noscript>`).
            'eof_before_attr_val' => "<img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM31\" x=",
            'eof_before_attr_val_ws' => "<img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM32\" x=   ",
            'eof_before_attr_val_sq' => "<img src='?entryPoint=attachment&id=LEGIT\tVICTIM33' x=",
            'eof_before_attr_val_noscript' => "<noscript><a x=\"</noscript><img src=\"?entryPoint=attachment&id=LEGIT\tVICTIM34\" x=",
            // R5 Blocker 2: `<template>` table-interior elements (WHATWG §13.2.6.4.18) discarded by `in body` re-parse.
            'template_td_bg' => "<template><td background=\"?entryPoint=attachment&id=LEGIT\tVICTIM35\"></td></template>",
            'template_th_bg' => "<template><th background=\"?entryPoint=attachment&id=LEGIT\tVICTIM36\"></th></template>",
            'template_tr_src' => "<template><tr src=\"?entryPoint=attachment&id=LEGIT\tVICTIM37\"></tr></template>",
            'template_tbody_src' => "<template><tbody src=\"?entryPoint=attachment&id=LEGIT\tVICTIM38\"></tbody></template>",
            'template_thead_src' => "<template><thead src=\"?entryPoint=attachment&id=LEGIT\tVICTIM39\"></thead></template>",
            'template_tfoot_src' => "<template><tfoot src=\"?entryPoint=attachment&id=LEGIT\tVICTIM40\"></tfoot></template>",
            'template_col_src' => "<template><col src=\"?entryPoint=attachment&id=LEGIT\tVICTIM41\"></template>",
            'template_colgroup_src' => "<template><colgroup src=\"?entryPoint=attachment&id=LEGIT\tVICTIM42\"></colgroup></template>",
            'template_caption_src' => "<template><caption src=\"?entryPoint=attachment&id=LEGIT\tVICTIM43\"></caption></template>",
        ];

        foreach ($payloads as $label => $html) {
            $neutralized = InlineAttachmentUtil::neutralizeEncoded($html);
            $this->assertSame(
                [],
                InlineAttachmentUtil::extractDecodedIds($neutralized),
                "R7-F1 ({$label}): neutralizeEncoded() must neutralize obfuscated reference. Got: {$neutralized}"
            );
        }

        // R2/R3/R4: >1 MB adversarial &#xD, \t, and repeated `?entryPoint=attachment&id=a\nb`
        // (plain, trailing `<`, unclosed quote, closed quote) must stay strictly linear and fast.
        $poc1a = '<!-- ?' . str_repeat('&#xD', 250_000) . 'X --><img src="?entryPoint=attach&#9;ment&id=SECRET14">';
        $poc1b = '<!-- ?entryPoint=attachment' . str_repeat('&#xD', 250_000) . 'X --><img src="?entryPoint=attachment&amp;id=&#9;SECRET15">';
        $poc1c = '<!-- ?' . str_repeat("\t", 1_000_050) . 'X --><img src="?entryPoint=attach&#9;ment&id=SECRET16">';
        $u = "?entryPoint=attachment&id=a\nb";
        $poc3 = str_repeat($u, intdiv(1_000_000, strlen($u)));
        $poc3TrailingLt = $poc3 . '<';
        $poc3UnclosedQuote = '<a x="' . $poc3;
        $poc3ClosedQuote = '<a x="' . $poc3 . '"';

        $start = microtime(true);
        foreach ([$poc1a, $poc1b, $poc1c] as $idx => $adv) {
            $neutralized = InlineAttachmentUtil::neutralizeEncoded($adv);
            $this->assertStringContainsString(
                '?entryPoint=%61ttachment',
                $neutralized,
                "R7-F1 R2 PoC {$idx}: large adversarial prefix must never fail open."
            );
            $this->assertSame(
                [],
                InlineAttachmentUtil::extractDecodedIds(substr($neutralized, -120)),
                "R7-F1 R2 PoC {$idx}: trailing obfuscated reference must be neutralized."
            );
        }
        $this->assertSame($poc3, InlineAttachmentUtil::neutralizeEncoded($poc3));
        $this->assertStringContainsString('?entryPoint=%61ttachment', InlineAttachmentUtil::neutralizeEncoded($poc3TrailingLt));
        $this->assertStringContainsString('?entryPoint=%61ttachment', InlineAttachmentUtil::neutralizeEncoded($poc3UnclosedQuote));
        $this->assertStringContainsString('?entryPoint=%61ttachment', InlineAttachmentUtil::neutralizeEncoded($poc3ClosedQuote));
        $this->assertLessThan(2.5, microtime(true) - $start, 'O(N) neutralizeEncoded scanner must stay fast on >1 MB adversarial inputs.');

        // Positive BC controls: clean literal references (including multi-param URLs, quoted multi-line,
        // unquoted attribute wrapping, plain-text lines, and non-obfuscating HTML entities) must remain untouched.
        $literal1 = '<img src="?entryPoint=attachment&id=legit-1">';
        $literal2 = '<img src="?entryPoint=attachment&amp;id=legit-2">';
        $literal3 = '<img src="?entryPoint=attachment&amp;id=legit-3&amp;size=medium">';
        $literal4 = "<img src=\"?entryPoint=attachment&id=legit-4\"\nalt=\"ok\">";
        $literal5 = "<img src=?entryPoint=attachment&id=legit-5\nalt=\"ok\">";
        $literal6 = "<p>?entryPoint=attachment&id=legit-6\nThanks</p>";
        $literal7 = "<img alt=\"foo=\" src=?entryPoint=attachment&id=legit-7\nalt=\"ok\">";
        $literal8 = "data=\"x=\" ?entryPoint=attachment&id=legit-8\nThanks";
        $literal9 = '<p>?entryPoint=attachment&amp;id=legit-9&nbsp;ok</p>';
        $literal10 = '&lt;?entryPoint=attachment&amp;id=legit-10&gt;';
        foreach ([$literal1, $literal2, $literal3, $literal4, $literal5, $literal6, $literal7, $literal8, $literal9, $literal10] as $lit) {
            $this->assertSame($lit, InlineAttachmentUtil::neutralizeEncoded($lit));
        }
    }

    public function testR7F2InertHtmlAndForeignSubtreesAreNotTraversedForPreviousIds(): void
    {
        $inertSubtrees = [
            '<head><link href="?entryPoint=attachment&id=inert-head"></head>',
            '<p>hi</p><base href="?entryPoint=attachment&id=inert-html-base">',
            '<p>hi</p><base src="?entryPoint=attachment&id=inert-html-base-src">',
            '<p>hi</p><link href="?entryPoint=attachment&id=inert-html-link-href">',
            '<p>hi</p><link src="?entryPoint=attachment&id=inert-html-link-src">',
            '<p>hi</p><basefont src="?entryPoint=attachment&id=inert-html-basefont">',
            '<p>hi</p><bgsound src="?entryPoint=attachment&id=inert-html-bgsound">',
            '<datalist><option src="?entryPoint=attachment&id=inert-html-datalist"></option></datalist>',
            '<object><param src="?entryPoint=attachment&id=inert-html-param"></object>',
            '<svg><definition-src href="?entryPoint=attachment&id=inert-svg-defsrc"/></svg>',
            '<svg><metadata><image href="?entryPoint=attachment&id=inert-svg-meta"/></metadata></svg>',
            '<svg><metadata><x src="?entryPoint=attachment&id=inert-svg-meta-src"/></metadata></svg>',
            '<svg><desc><a href="?entryPoint=attachment&id=inert-svg-desc">x</a></desc></svg>',
            '<svg><title><a href="?entryPoint=attachment&id=inert-svg-title">x</a></title></svg>',
            '<svg><defs><image href="?entryPoint=attachment&id=inert-svg-defs"/></defs></svg>',
            '<svg><symbol><image href="?entryPoint=attachment&id=inert-svg-symbol"/></symbol></svg>',
            '<svg><template><x src="?entryPoint=attachment&id=inert-svg-tpl"/></template></svg>',
            '<svg><style><image href="?entryPoint=attachment&id=inert-svg-style"/></style></svg>',
            '<svg><script><image href="?entryPoint=attachment&id=inert-svg-script"/></script></svg>',
            '<svg><annotation-xml encoding="text/html"><x src="?entryPoint=attachment&id=inert-svg-annxml"/></annotation-xml></svg>',
            '<svg><clipPath><x src="?entryPoint=attachment&id=inert-svg-clip"/></clipPath></svg>',
            '<svg><mask><x src="?entryPoint=attachment&id=inert-svg-mask"/></mask></svg>',
            '<svg><marker><x src="?entryPoint=attachment&id=inert-svg-marker"/></marker></svg>',
            '<svg><pattern><x src="?entryPoint=attachment&id=inert-svg-pattern"/></pattern></svg>',
            '<svg><filter><x src="?entryPoint=attachment&id=inert-svg-filter"/></filter></svg>',
            '<svg><feImage href="?entryPoint=attachment&id=inert-svg-feimage"/></svg>',
            '<svg><feBlend><x src="?entryPoint=attachment&id=inert-svg-feblend"/></feBlend></svg>',
            '<svg><linearGradient><x src="?entryPoint=attachment&id=inert-svg-lg"/></linearGradient></svg>',
            '<svg><radialGradient><x src="?entryPoint=attachment&id=inert-svg-rg"/></radialGradient></svg>',
            '<svg><solidColor><x src="?entryPoint=attachment&id=inert-svg-sc"/></solidColor></svg>',
            '<svg><meshGradient><x src="?entryPoint=attachment&id=inert-svg-mg"/></meshGradient></svg>',
            '<svg><view><x src="?entryPoint=attachment&id=inert-svg-vw"/></view></svg>',
            '<svg><animate><x src="?entryPoint=attachment&id=inert-svg-an"/></animate></svg>',
            '<svg><animateMotion><x src="?entryPoint=attachment&id=inert-svg-am"/></animateMotion></svg>',
            '<svg><color-profile><x src="?entryPoint=attachment&id=inert-svg-cp"/></color-profile></svg>',
            '<svg><font><glyph><x src="?entryPoint=attachment&id=inert-svg-fnt"/></glyph></font></svg>',
            '<svg><altGlyphItem><x src="?entryPoint=attachment&id=inert-svg-agi"/></altGlyphItem></svg>',
            '<svg><glyphRef href="?entryPoint=attachment&id=inert-svg-gr"/></svg>',
            '<math><annotation><x src="?entryPoint=attachment&id=inert-math-ann"/></annotation></math>',
            '<math><annotation-xml><x src="?entryPoint=attachment&id=inert-math-annxml"/></annotation-xml></math>',
            '<math><clipPath><x src="?entryPoint=attachment&id=inert-math-clippath"/></clipPath></math>',
        ];

        foreach ($inertSubtrees as $markup) {
            $this->assertSame(
                [],
                InlineAttachmentUtil::extractAttributeIds($markup),
                "R7-F2: extractAttributeIds() must not credit inert subtree: {$markup}"
            );
            $this->assertSame(
                [],
                InlineAttachmentUtil::extractDoubleQuotedSrcIds($markup),
                "R7-F2: extractDoubleQuotedSrcIds() must not credit inert subtree: {$markup}"
            );
        }
    }
}
