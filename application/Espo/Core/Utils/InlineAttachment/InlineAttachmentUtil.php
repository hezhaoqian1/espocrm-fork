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

namespace Espo\Core\Utils\InlineAttachment;

use Dom\Element;
use Dom\HTMLDocument;

/**
 * @since 10.2.0
 * @internal
 */
class InlineAttachmentUtil
{
    private const string REG_EXP = "/\?entryPoint=attachment(?:&|&amp;)id=([A-Za-z0-9\-]+)/";
    private const string ATTRIBUTE_REG_EXP =
        '/(?:^|[\s<])(?i:src|href)\s*=\s*(["\'])\?entryPoint=attachment(?:&|&amp;)id=([A-Za-z0-9\-]+)\1/';

    private const string HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';
    private const string MATHML_NAMESPACE = 'http://www.w3.org/1998/Math/MathML';
    private const string UTF8_BOM = "\xEF\xBB\xBF";

    private const int MAX_DOM_HTML_BYTES = 4_000_000;
    private const int MAX_DOM_LT_COUNT = 25_000;
    private const int MAX_DOM_NON_TAG_LT = 10_000;
    private const int MAX_DOM_NON_VOID_START_TAGS = 2_500;
    private const int MAX_DOM_VOID_START_TAGS = 10_000;
    private const int MAX_DOM_END_TAGS = 3_500;
    private const int MAX_DOM_FORMATTING_START_TAGS = 300;
    private const int MAX_DOM_AFE_CLONE_UNITS = 50_000;
    private const int MAX_DOM_AFE_CLONE_BYTES = 4_000_000;
    private const int MAX_DOM_ATTRS_PER_TAG = 200;
    private const int MAX_DOM_TOTAL_ATTRS = 4_000;
    private const int MAX_DOM_SCAN_STEPS = 20_000;
    private const int MAX_DOM_REWIND_COUNT = 32;
    private const int MAX_DOM_REWIND_BYTES = 8_192;
    private const int MAX_DOM_TOKENIZER_ERRORS = 25_000;
    private const int MAX_TEMPLATE_RECURSION = 8;
    private const int MAX_TEMPLATE_SOURCE_BYTES = 256_000;
    private const int MAX_TEMPLATE_AFE_CLONE_BYTES = 256_000;
    private const int MAX_PENDING_TEMPLATE_BYTES = 1_000_000;
    private const int MAX_DECODED_DOM_PARSES = 12;
    private const int MAX_DECODED_DOM_BYTES = 8_000_000;

    /**
     * HTML void elements that are also WHATWG HTML5 §13.2.6.5 foreign-content breakout tags
     * AND do not trigger O(depth) button-scope stack walks (excludes `<hr>`), so they can
     * never push onto Lexbor's stack of open elements or trigger O(depth^2) walks.
     *
     * @var array<string, true>
     */
    private const array ALWAYS_VOID_TAGS = [
        'br' => true,
        'embed' => true,
        'img' => true,
        'meta' => true,
    ];

    /**
     * HTML5 formatting elements participating in the Adoption Agency & AFE reconstruction
     * algorithms (WHATWG HTML5 §13.2.6.4.7).
     *
     * @var array<string, true>
     */
    private const array FORMATTING_TAGS = [
        'a' => true,
        'b' => true,
        'big' => true,
        'code' => true,
        'em' => true,
        'font' => true,
        'i' => true,
        'nobr' => true,
        's' => true,
        'small' => true,
        'strike' => true,
        'strong' => true,
        'tt' => true,
        'u' => true,
    ];

    /**
     * Document-wrapper HTML elements whose own `src`/`href` attributes are ignored
     * while their rendered child subtrees are still traversed.
     *
     * @var array<string, true>
     */
    private const array WRAPPER_HTML_TAGS = [
        'body' => true,
        'html' => true,
    ];

    /**
     * Inert / non-rendered HTML elements whose own attributes AND child subtrees
     * must not receive `$previousIds` or PDF template exemption credit.
     *
     * @var array<string, true>
     */
    private const array INERT_HTML_SUBTREE_TAGS = [
        'base' => true,
        'basefont' => true,
        'bgsound' => true,
        'datalist' => true,
        'head' => true,
        'link' => true,
        'meta' => true,
        'noembed' => true,
        'noframes' => true,
        'noscript' => true,
        'param' => true,
        'plaintext' => true,
        'script' => true,
        'style' => true,
        'template' => true,
        'textarea' => true,
        'title' => true,
        'xmp' => true,
    ];

    /**
     * Non-rendered foreign (SVG/MathML) elements (matched case-insensitively via lowercase keys)
     * whose own attributes AND child subtrees must not receive `$previousIds` or PDF template
     * exemption credit. Lowercase matching covers both SVG camelCase `localName` values
     * (`clipPath`, `linearGradient`, `feImage`) and unadjusted MathML/foreign lowercase names
     * (`<math><clipPath>` -> `clippath`).
     *
     * @var array<string, true>
     */
    private const array INERT_FOREIGN_SUBTREE_TAGS = [
        'altglyphdef' => true,
        'altglyphitem' => true,
        'animate' => true,
        'animatecolor' => true,
        'animatemotion' => true,
        'animatetransform' => true,
        'annotation' => true,
        'clippath' => true,
        'color-profile' => true,
        'cursor' => true,
        'definition-src' => true,
        'defs' => true,
        'desc' => true,
        'discard' => true,
        'feblend' => true,
        'fecolormatrix' => true,
        'fecomponenttransfer' => true,
        'fecomposite' => true,
        'feconvolvematrix' => true,
        'fediffuselighting' => true,
        'fedisplacementmap' => true,
        'fedistantlight' => true,
        'fedropshadow' => true,
        'feflood' => true,
        'fefunca' => true,
        'fefuncb' => true,
        'fefuncg' => true,
        'fefuncr' => true,
        'fegaussianblur' => true,
        'feimage' => true,
        'femerge' => true,
        'femergenode' => true,
        'femorphology' => true,
        'feoffset' => true,
        'fepointlight' => true,
        'fespecularlighting' => true,
        'fespotlight' => true,
        'fetile' => true,
        'feturbulence' => true,
        'filter' => true,
        'font' => true,
        'font-face' => true,
        'font-face-format' => true,
        'font-face-name' => true,
        'font-face-src' => true,
        'font-face-uri' => true,
        'glyph' => true,
        'glyphref' => true,
        'hatch' => true,
        'hatchpath' => true,
        'hkern' => true,
        'lineargradient' => true,
        'marker' => true,
        'mask' => true,
        'mesh' => true,
        'meshgradient' => true,
        'meshpatch' => true,
        'meshrow' => true,
        'metadata' => true,
        'missing-glyph' => true,
        'mpath' => true,
        'pattern' => true,
        'radialgradient' => true,
        'script' => true,
        'set' => true,
        'solidcolor' => true,
        'stop' => true,
        'style' => true,
        'symbol' => true,
        'template' => true,
        'title' => true,
        'view' => true,
        'vkern' => true,
    ];

    private const string TOKEN = '?entryPoint=attachment';
    /** @noinspection SpellCheckingInspection */
    private const string NEUTRALIZED_TOKEN = '?entryPoint=%61ttachment';

    /**
     * @internal
     * @return string[]
     */
    public static function extractIds(string $body): array
    {
        if (!preg_match_all(self::REG_EXP, $body, $matches)) {
            return [];
        }

        return array_values(array_unique($matches[1]));
    }

    /**
     * Extract attachment IDs from both HTML-character-reference-decoded text (including
     * decimal/hexadecimal with or without trailing semicolon, HTML5 semicolon-less &amp/&AMP,
     * HTML5 named references, ASCII tab/newline URL obfuscation, and quoted/unquoted tag
     * attribute literal tabs/newlines) and literal text.
     *
     * Uses PHP 8.4's WHATWG HTML5 `\Dom\HTMLDocument` parser (guarded by strict amortized O(N)
     * complexity bounds, covering body-fragment, standalone document, `<template>`, and dual
     * `<noscript>` scripting-off/on modes) combined with a strict O(N) raw tag-attribute scan and
     * fail-closed fallback so neither JS-enabled browsers nor non-JS renderers can bypass checks.
     *
     * @internal
     * @return string[]
     */
    public static function extractDecodedIds(string $body): array
    {
        $rawIds = self::extractIds($body);
        $hasAmp = str_contains($body, '&');
        $hasTabOrNewline = strpbrk($body, "\t\n\r") !== false;

        if (!$hasAmp && !$hasTabOrNewline) {
            return $rawIds;
        }

        /** @var string[] $extracted */
        $extracted = [];
        $decodedBody = null;

        if (str_contains($body, '<')) {
            $allowTemplateSerialization = false;
            $domSafe = self::isSafeForDomParser($body, $allowTemplateSerialization);
            $needFailClosedCollapse = !$domSafe;

            if ($domSafe) {
                $domIncomplete = false;
                $domParseBudget = self::MAX_DECODED_DOM_PARSES;
                $domByteBudget = self::MAX_DECODED_DOM_BYTES;
                /** @var array<string, true> $seenTemplates */
                $seenTemplates = [];

                foreach (
                    self::extractDecodedIdsFromDom(
                        $body,
                        0,
                        $allowTemplateSerialization,
                        $domParseBudget,
                        $domByteBudget,
                        $seenTemplates,
                        $domIncomplete,
                    ) as $id
                ) {
                    $extracted[] = $id;
                }

                if ($domIncomplete) {
                    $needFailClosedCollapse = true;
                }
            }

            foreach (self::extractDecodedIdsFromRawTags($body) as $id) {
                $extracted[] = $id;
            }

            if ($needFailClosedCollapse && $hasTabOrNewline) {
                $decodedBody = $hasAmp ? self::decodeHtmlCharReferences($body) : $body;
                $collapsed = str_replace(["\t", "\n", "\r"], '', $decodedBody);

                foreach (self::extractIds($collapsed) as $id) {
                    $extracted[] = $id;
                }
            }
        }

        if ($hasAmp) {
            $decodedBody ??= self::decodeHtmlCharReferences($body);

            if ($decodedBody !== $body) {
                foreach (self::extractIds($decodedBody) as $id) {
                    $extracted[] = $id;
                }
            }
        }

        return array_values(array_unique(array_merge($extracted, $rawIds)));
    }

    /**
     * Extract attachment IDs strictly from real rendered, literally quoted `src` or `href`
     * attributes on closed HTML/SVG/MathML elements using DoS-guarded WHATWG HTML5
     * `\Dom\HTMLDocument` + per-call CSPRNG sentinel verification.
     *
     * Strictly fail-closed: intersects body-fragment and standalone document DOMs (with WHATWG
     * leading UTF-8 BOM stripping and scripting-enabled DOM intersection when `<noscript` is
     * present) and returns `[]` on inputs exceeding DOM complexity/memory bounds.
     *
     * @internal
     * @return string[]
     */
    public static function extractAttributeIds(string $body): array
    {
        return self::extractTagAttributeIds($body, onlyLowercaseDoubleQuotedSrc: false);
    }

    /**
     * Extract attachment IDs strictly from whitespace-preceded, lowercase, compact double-quoted
     * `src="..."` attributes on real rendered elements (matching PDF `HtmlComposer` rules).
     *
     * @internal
     * @return string[]
     */
    public static function extractDoubleQuotedSrcIds(string $body): array
    {
        return self::extractTagAttributeIds($body, onlyLowercaseDoubleQuotedSrc: true);
    }

    /**
     * @return string[]
     */
    private static function extractTagAttributeIds(string $body, bool $onlyLowercaseDoubleQuotedSrc): array
    {
        if (!str_contains($body, '?entryPoint=attachment') || !str_contains($body, '<')) {
            return [];
        }

        if (!self::isSafeForDomParser($body)) {
            return [];
        }

        do {
            $sentinel = 'a' . bin2hex(random_bytes(16));
        } while (stripos($body, $sentinel) !== false);

        $literalAttrPattern = $onlyLowercaseDoubleQuotedSrc
            ? '/(?<=[ \t\n\r\f])src="\?entryPoint=attachment(?:&|&amp;)id=[A-Za-z0-9\-]++\"/'
            : '/(?<=[ \t\n\r\f\/"\'])(?i:src|href)[ \t\n\r\f]*+=[ \t\n\r\f]*+(["\'])\?entryPoint=attachment(?:&|&amp;)id=[A-Za-z0-9\-]++\1/';

        $matchedCount = 0;
        $masked = preg_replace_callback(
            $literalAttrPattern,
            static function (array $m) use ($sentinel, &$matchedCount): string {
                $matchedCount++;

                return str_replace('?entryPoint=attachment', '?entryPoint=' . $sentinel, $m[0]);
            },
            $body,
        );

        if ($masked === null || $matchedCount === 0) {
            return [];
        }

        $sentinelValuePattern = '/^\?entryPoint=' . $sentinel . '&id=([A-Za-z0-9\-]+)\z/';
        // Strip at most one leading UTF-8 BOM for standalone document parses to match WHATWG / Chrome.
        $standaloneMasked = self::stripLeadingUtf8Bom($masked);

        $bodyHasHtmlNoscript = false;
        $bodyIds = self::extractSentinelIdsFromDom(
            '<!DOCTYPE html><body>' . $masked,
            $sentinelValuePattern,
            $onlyLowercaseDoubleQuotedSrc,
            $bodyHasHtmlNoscript,
        );

        if ($bodyIds === []) {
            return [];
        }

        $docHasHtmlNoscript = false;
        $docIds = self::extractSentinelIdsFromDom(
            $standaloneMasked,
            $sentinelValuePattern,
            $onlyLowercaseDoubleQuotedSrc,
            $docHasHtmlNoscript,
        );

        $ids = array_values(array_intersect($bodyIds, $docIds));

        if ($ids === []) {
            return [];
        }

        // Also check raw `<noscript` so `<template><noscript>...</template><img>` (invisible to
        // scripting-off DOM traversal because `<template>` content is inert) still runs JS-on intersection.
        if ($bodyHasHtmlNoscript || $docHasHtmlNoscript || stripos($masked, '<noscript') !== false) {
            $scriptingMasked = self::buildScriptingEnabledHtml($masked);

            if ($scriptingMasked === null) {
                return [];
            }

            $standaloneScriptingMasked = self::stripLeadingUtf8Bom($scriptingMasked);
            $unused = false;
            $jsBodyIds = self::extractSentinelIdsFromDom(
                '<!DOCTYPE html><body>' . $scriptingMasked,
                $sentinelValuePattern,
                $onlyLowercaseDoubleQuotedSrc,
                $unused,
            );
            $jsDocIds = self::extractSentinelIdsFromDom(
                $standaloneScriptingMasked,
                $sentinelValuePattern,
                $onlyLowercaseDoubleQuotedSrc,
                $unused,
            );

            $ids = array_values(array_intersect($ids, $jsBodyIds, $jsDocIds));
        }

        return $ids;
    }

    /**
     * Strict O(N) iterative pre-order DOM traversal that skips HTML `<noscript>` subtrees
     * without O(depth) parent walks and ignores inert/non-rendered elements' own attributes.
     *
     * @return string[]
     */
    private static function extractSentinelIdsFromDom(
        string $html,
        string $sentinelValuePattern,
        bool $onlyLowercaseDoubleQuotedSrc,
        bool &$hasHtmlNoscript,
    ): array {
        $doc = HTMLDocument::createFromString($html, \LIBXML_NOERROR, 'UTF-8');
        $root = $doc->documentElement;

        if (!$root instanceof Element) {
            return [];
        }

        /** @var string[] $ids */
        $ids = [];
        /** @var list<Element> $stack */
        $stack = [$root];

        while ($stack !== []) {
            $el = array_pop($stack);
            $localName = $el->localName;
            $isHtml = $el->namespaceURI === self::HTML_NAMESPACE;

            if ($isHtml && $localName === 'noscript') {
                $hasHtmlNoscript = true;

                continue;
            }

            if ($isHtml && isset(self::INERT_HTML_SUBTREE_TAGS[$localName])) {
                continue;
            }

            if (!$isHtml && isset(self::INERT_FOREIGN_SUBTREE_TAGS[strtolower($localName)])) {
                continue;
            }

            if (!$isHtml && $localName === 'annotation-xml') {
                if ($el->namespaceURI !== self::MATHML_NAMESPACE) {
                    continue;
                }

                $encoding = strtolower($el->getAttribute('encoding') ?? '');

                if ($encoding !== 'text/html' && $encoding !== 'application/xhtml+xml') {
                    continue;
                }
            }

            for ($child = $el->lastElementChild; $child !== null; $child = $child->previousElementSibling) {
                $stack[] = $child;
            }

            if (
                ($isHtml && isset(self::WRAPPER_HTML_TAGS[$localName])) ||
                ($el->namespaceURI === self::MATHML_NAMESPACE && $localName === 'annotation-xml')
            ) {
                continue;
            }

            if ($el->attributes->length === 0) {
                continue;
            }

            if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9\-]*\z/', $localName)) {
                continue;
            }

            foreach ($el->attributes as $attr) {
                $attrName = $attr->name;

                if ($onlyLowercaseDoubleQuotedSrc) {
                    if ($attrName !== 'src') {
                        continue;
                    }
                } elseif (!$isHtml) {
                    // Foreign SVG/MathML attribute names are case-sensitive in browsers.
                    if ($attrName !== 'src' && $attrName !== 'href') {
                        continue;
                    }
                } else {
                    $lowerName = strtolower($attrName);

                    if ($lowerName !== 'src' && $lowerName !== 'href') {
                        continue;
                    }
                }

                if (preg_match($sentinelValuePattern, $attr->value, $m)) {
                    $ids[] = $m[1];
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param array<string, true> $seenTemplates
     * @return string[]
     */
    private static function extractDecodedIdsFromDom(
        string $html,
        int $depth,
        bool $allowTemplateSerialization,
        int &$domParseBudget,
        int &$domByteBudget,
        array &$seenTemplates,
        bool &$incomplete,
    ): array {
        if ($depth > self::MAX_TEMPLATE_RECURSION) {
            $incomplete = true;

            return [];
        }

        /** @var string[] $ids */
        $ids = [];
        $standaloneHtml = self::stripLeadingUtf8Bom($html);

        $hasHtmlNoscript = false;
        self::collectDecodedDomIds(
            '<!DOCTYPE html><body>' . $html,
            $depth,
            $allowTemplateSerialization,
            $domParseBudget,
            $domByteBudget,
            $seenTemplates,
            $ids,
            $hasHtmlNoscript,
            $incomplete,
        );
        self::collectDecodedDomIds(
            $standaloneHtml,
            $depth,
            $allowTemplateSerialization,
            $domParseBudget,
            $domByteBudget,
            $seenTemplates,
            $ids,
            $hasHtmlNoscript,
            $incomplete,
        );

        if ($hasHtmlNoscript || stripos($html, '<noscript') !== false) {
            $scriptingHtml = self::buildScriptingEnabledHtml($html);

            if ($scriptingHtml === null) {
                $incomplete = true;
            } else {
                $standaloneScriptingHtml = self::stripLeadingUtf8Bom($scriptingHtml);
                $unused = false;
                self::collectDecodedDomIds(
                    '<!DOCTYPE html><body>' . $scriptingHtml,
                    $depth,
                    $allowTemplateSerialization,
                    $domParseBudget,
                    $domByteBudget,
                    $seenTemplates,
                    $ids,
                    $unused,
                    $incomplete,
                );
                self::collectDecodedDomIds(
                    $standaloneScriptingHtml,
                    $depth,
                    $allowTemplateSerialization,
                    $domParseBudget,
                    $domByteBudget,
                    $seenTemplates,
                    $ids,
                    $unused,
                    $incomplete,
                );
            }
        }

        return $ids;
    }

    /**
     * @param array<string, true> $seenTemplates
     * @param string[] $ids
     */
    private static function collectDecodedDomIds(
        string $html,
        int $depth,
        bool $allowTemplateSerialization,
        int &$domParseBudget,
        int &$domByteBudget,
        array &$seenTemplates,
        array &$ids,
        bool &$hasHtmlNoscript,
        bool &$incomplete,
    ): void {
        $htmlLen = strlen($html);

        if ($domParseBudget <= 0 || $htmlLen > $domByteBudget) {
            $incomplete = true;

            return;
        }

        $domParseBudget--;
        $domByteBudget -= $htmlLen;

        $doc = HTMLDocument::createFromString($html, \LIBXML_NOERROR, 'UTF-8');
        $root = $doc->documentElement;

        if (!$root instanceof Element) {
            return;
        }

        /** @var list<Element> $stack */
        $stack = [$root];
        /** @var string[] $pendingTemplates */
        $pendingTemplates = [];
        $pendingTemplateBytes = 0;

        while ($stack !== []) {
            $el = array_pop($stack);

            for ($child = $el->lastElementChild; $child !== null; $child = $child->previousElementSibling) {
                $stack[] = $child;
            }

            $localName = $el->localName;
            $isHtml = $el->namespaceURI === self::HTML_NAMESPACE;

            if ($isHtml && $localName === 'noscript') {
                $hasHtmlNoscript = true;
            }

            if ($el->attributes->length > 0) {
                foreach ($el->attributes as $attr) {
                    $val = $attr->value;

                    if (strpbrk($val, "\t\n\r") !== false) {
                        $val = str_replace(["\t", "\n", "\r"], '', $val);
                    }

                    if (str_contains($val, '?entryPoint=attachment')) {
                        foreach (self::extractIds($val) as $id) {
                            $ids[] = $id;
                        }
                    }
                }
            }

            if ($isHtml && $localName === 'template') {
                if (!$allowTemplateSerialization) {
                    // Skip `$el->innerHTML` on large or high-AFE-clone documents to prevent 6x `&quot;` OOM;
                    // `$incomplete = true` triggers fail-closed raw + collapsed scanning.
                    $incomplete = true;

                    continue;
                }

                $tplHtml = $el->innerHTML;
                $tplLen = strlen($tplHtml);

                if ($tplLen > 0 && (str_contains($tplHtml, '&') || strpbrk($tplHtml, "\t\n\r") !== false)) {
                    if ($tplLen > $domByteBudget || $pendingTemplateBytes + $tplLen > self::MAX_PENDING_TEMPLATE_BYTES) {
                        $incomplete = true;

                        continue;
                    }

                    $tplKey = hash('xxh3', $tplHtml) . ':' . $tplLen;

                    if (!isset($seenTemplates[$tplKey])) {
                        $seenTemplates[$tplKey] = true;
                        $pendingTemplates[] = $tplHtml;
                        $pendingTemplateBytes += $tplLen;
                    }
                }
            }
        }

        // Release current DOM tree before recursing into nested `<template>` fragments to keep peak RAM flat.
        unset($root, $doc, $stack);

        foreach ($pendingTemplates as $tplHtml) {
            if ($domParseBudget <= 0 || strlen($tplHtml) > $domByteBudget) {
                $incomplete = true;

                continue;
            }

            $tplAllowSerialization = false;

            if (self::isSafeForDomParser($tplHtml, $tplAllowSerialization)) {
                foreach (
                    self::extractDecodedIdsFromDom(
                        $tplHtml,
                        $depth + 1,
                        $tplAllowSerialization,
                        $domParseBudget,
                        $domByteBudget,
                        $seenTemplates,
                        $incomplete,
                    ) as $id
                ) {
                    $ids[] = $id;
                }
            } else {
                $incomplete = true;
            }
        }
    }

    /**
     * Strip at most one leading UTF-8 BOM per WHATWG Encoding Standard so standalone
     * `\Dom\HTMLDocument` matches browsers (e.g., BOM + `<frameset>`).
     */
    private static function stripLeadingUtf8Bom(string $html): string
    {
        return str_starts_with($html, self::UTF8_BOM) ? substr($html, 3) : $html;
    }

    /**
     * Rewrite HTML `<noscript>` start/end tags to `<noframes>` when neither `noframes`,
     * `template`, nor `frameset` appears in `$html` (eliminating all WHATWG HTML5 §13.2.6.4.18
     * `in template` and §13.2.6.4.20–22 `frameset` insertion-mode differentials between
     * `<noframes>` and scripting-enabled `<noscript>`). Returns `null` so callers fail closed.
     */
    private static function buildScriptingEnabledHtml(string $html): ?string
    {
        if (
            stripos($html, 'noframes') !== false ||
            stripos($html, 'template') !== false ||
            stripos($html, 'frameset') !== false
        ) {
            return null;
        }

        return preg_replace('/<(\/?)noscript(?=[\t\n\f\r \/>])/i', '<$1noframes', $html);
    }

    /**
     * Strict amortized O(N) monotonic complexity bound guaranteeing `\Dom\HTMLDocument` (Lexbor)
     * cannot exhibit O(depth^2), O(attrs^2), O(formatting^2) Adoption Agency CPU blowup, or AFE
     * reconstruction cloning OOM. Uses monotonic high-water marks across every delimiter scan so
     * no rewind past `$nextLt` can ever rescan the same byte twice.
     */
    private static function isSafeForDomParser(string $html, bool &$allowTemplateSerialization = false): bool
    {
        $allowTemplateSerialization = false;
        $len = strlen($html);

        if ($len > self::MAX_DOM_HTML_BYTES) {
            return false;
        }

        $ltTotal = substr_count($html, '<');

        if ($ltTotal > self::MAX_DOM_LT_COUNT) {
            return false;
        }

        // Bound Lexbor `tkz->parse_errors` memory (~240B/error, recorded even with LIBXML_NOERROR):
        // NUL bytes and non-common `&` character references (up to 2 errors per `&`).
        $tokenizerErrors = substr_count($html, "\0");

        if ($tokenizerErrors > self::MAX_DOM_TOKENIZER_ERRORS) {
            return false;
        }

        $ampCount = substr_count($html, '&');

        if ($ampCount > 0) {
            $safeAmpCount =
                substr_count($html, '&nbsp;') +
                substr_count($html, '&amp;') +
                substr_count($html, '&lt;') +
                substr_count($html, '&gt;') +
                substr_count($html, '&quot;') +
                substr_count($html, '&#39;') +
                substr_count($html, '& ');
            $suspiciousAmps = max(0, $ampCount - $safeAmpCount);
            $tokenizerErrors += $suspiciousAmps * 2;

            if ($tokenizerErrors > self::MAX_DOM_TOKENIZER_ERRORS) {
                return false;
            }
        }

        $nonVoidStartTags = 0;
        $voidStartTags = 0;
        $endTags = 0;
        $nonTagLt = 0;
        $formattingStartTags = 0;
        $formattingAttrCount = 0;
        $formattingAttrBytes = 0;
        $totalAttrs = 0;
        $scanSteps = 0;
        $rewindCount = 0;
        $rewindBytes = 0;

        // Monotonic high-water marks guarantee strict amortized O(N) scanning; reset on bounded rewind.
        $cachedNextLt = -1;
        $cachedNextDoubleQuote = -1;
        $cachedNextSingleQuote = -1;
        $tagNameEnd = 0;
        $attrNameEnd = 0;
        $unquotedValEnd = 0;
        $pos = 0;

        while ($pos < $len) {
            $lt = strpos($html, '<', $pos);

            if ($lt === false || $lt + 1 >= $len) {
                break;
            }

            $next = $html[$lt + 1];
            $isEndTag = $next === '/' && $lt + 2 < $len && self::isAsciiAlpha($html[$lt + 2]);
            $isStartTag = !$isEndTag && self::isAsciiAlpha($next);

            if (!$isStartTag && !$isEndTag) {
                $nonTagLt++;

                if ($nonTagLt > self::MAX_DOM_NON_TAG_LT) {
                    return false;
                }

                $pos = $lt + 1;

                continue;
            }

            $nameStart = $isEndTag ? $lt + 2 : $lt + 1;

            if ($nameStart < $tagNameEnd) {
                $nameLen = $tagNameEnd - $nameStart;
            } else {
                $nameLen = strcspn($html, " \t\n\r\f/>", $nameStart);
                $tagNameEnd = $nameStart + $nameLen;
            }

            $afterName = $nameStart + $nameLen;
            $isFormattingTag = false;

            if ($isEndTag) {
                $endTags++;

                if ($endTags > self::MAX_DOM_END_TAGS) {
                    return false;
                }

                $afeTriggers = $nonVoidStartTags + $endTags;

                if (
                    ($formattingStartTags + $formattingAttrCount) * $afeTriggers > self::MAX_DOM_AFE_CLONE_UNITS ||
                    $formattingAttrBytes * $afeTriggers > self::MAX_DOM_AFE_CLONE_BYTES
                ) {
                    return false;
                }

                // Fast path for standard attribute-free end tags like `</div>` (no `<` possible before `>`).
                if ($afterName < $len && $html[$afterName] === '>') {
                    if ($cachedNextLt !== \PHP_INT_MAX && $nameStart > $cachedNextLt) {
                        $foundLt = strpos($html, '<', $nameStart);
                        $cachedNextLt = $foundLt === false ? \PHP_INT_MAX : $foundLt;
                    }

                    if ($cachedNextLt === \PHP_INT_MAX) {
                        break;
                    }

                    if ($cachedNextLt < $afterName) {
                        $rewindCount++;
                        $rewindBytes += max(1, $afterName - $cachedNextLt);

                        if (
                            $rewindCount > self::MAX_DOM_REWIND_COUNT ||
                            $rewindBytes > self::MAX_DOM_REWIND_BYTES
                        ) {
                            return false;
                        }

                        $cachedNextDoubleQuote = -1;
                        $cachedNextSingleQuote = -1;
                        $tagNameEnd = 0;
                        $attrNameEnd = 0;
                        $unquotedValEnd = 0;
                        $pos = $cachedNextLt;
                    } else {
                        $pos = $afterName + 1;
                    }

                    continue;
                }
            } else {
                // Only materialize short tag names (longest entry in ALWAYS_VOID_TAGS / FORMATTING_TAGS is 6 bytes).
                $tagName = $nameLen <= 16 ? strtolower(substr($html, $nameStart, $nameLen)) : '';

                if (isset(self::ALWAYS_VOID_TAGS[$tagName])) {
                    $voidStartTags++;

                    if ($voidStartTags > self::MAX_DOM_VOID_START_TAGS) {
                        return false;
                    }
                } else {
                    $nonVoidStartTags++;

                    if ($nonVoidStartTags > self::MAX_DOM_NON_VOID_START_TAGS) {
                        return false;
                    }
                }

                $isFormattingTag = isset(self::FORMATTING_TAGS[$tagName]);

                if ($isFormattingTag) {
                    $formattingStartTags++;

                    if ($formattingStartTags > self::MAX_DOM_FORMATTING_START_TAGS) {
                        return false;
                    }
                }
            }

            if ($cachedNextLt !== \PHP_INT_MAX && $nameStart > $cachedNextLt) {
                $foundLt = strpos($html, '<', $nameStart);
                $cachedNextLt = $foundLt === false ? \PHP_INT_MAX : $foundLt;
            }

            // Count attributes on both start tags and non-trivial end tags (HTML5 §13.2.5 tokenizes both).
            $i = $afterName;
            $attrsOnTag = 0;
            $unclosedQuote = false;

            while ($i < $len) {
                $scanSteps++;

                if ($scanSteps > self::MAX_DOM_SCAN_STEPS) {
                    return false;
                }

                $i += strspn($html, " \t\n\r\f", $i);

                if ($i >= $len) {
                    break;
                }

                $ch = $html[$i];

                if ($ch === '>') {
                    $i++;

                    break;
                }

                if ($ch === '/') {
                    $i++;

                    if ($i < $len && $html[$i] === '>') {
                        $i++;

                        break;
                    }

                    continue;
                }

                $attrsOnTag++;
                $totalAttrs++;

                if ($attrsOnTag > self::MAX_DOM_ATTRS_PER_TAG || $totalAttrs > self::MAX_DOM_TOTAL_ATTRS) {
                    return false;
                }

                if ($i < $attrNameEnd) {
                    $attrNameLen = $attrNameEnd - $i;
                } else {
                    $attrNameLen = strcspn($html, " \t\n\r\f/=>", $i);

                    if ($attrNameLen === 0) {
                        $attrNameLen = 1 + strcspn($html, " \t\n\r\f/=>", $i + 1);
                    }

                    $attrNameEnd = $i + $attrNameLen;

                    // Quotes inside attribute names emit `unexpected-character-in-attribute-name` per byte in Lexbor.
                    $tokenizerErrors +=
                        substr_count($html, '"', $i, $attrNameLen) +
                        substr_count($html, "'", $i, $attrNameLen);

                    if ($tokenizerErrors > self::MAX_DOM_TOKENIZER_ERRORS) {
                        return false;
                    }
                }

                $i += $attrNameLen;
                $i += strspn($html, " \t\n\r\f", $i);

                if ($i >= $len || $html[$i] !== '=') {
                    continue;
                }

                $i++; // consume '='
                $i += strspn($html, " \t\n\r\f", $i);

                if ($i >= $len) {
                    break;
                }

                $valChar = $html[$i];

                if ($valChar === '>') {
                    $i++;

                    break;
                }

                if ($valChar === '"' || $valChar === "'") {
                    $searchFrom = $i + 1;

                    if ($valChar === '"') {
                        if ($cachedNextDoubleQuote !== \PHP_INT_MAX && $searchFrom > $cachedNextDoubleQuote) {
                            $found = strpos($html, '"', $searchFrom);
                            $cachedNextDoubleQuote = $found === false ? \PHP_INT_MAX : $found;
                        }

                        $close = $cachedNextDoubleQuote;
                    } else {
                        if ($cachedNextSingleQuote !== \PHP_INT_MAX && $searchFrom > $cachedNextSingleQuote) {
                            $found = strpos($html, "'", $searchFrom);
                            $cachedNextSingleQuote = $found === false ? \PHP_INT_MAX : $found;
                        }

                        $close = $cachedNextSingleQuote;
                    }

                    if ($close === \PHP_INT_MAX) {
                        $unclosedQuote = true;

                        break;
                    }

                    $i = $close + 1;

                    continue;
                }

                if ($i < $unquotedValEnd) {
                    $i = $unquotedValEnd;
                } else {
                    $valLen = strcspn($html, " \t\n\r\f>", $i);
                    $unquotedValEnd = $i + $valLen;

                    // Quotes, backticks, and `=` inside unquoted attribute values emit parse errors per byte in Lexbor.
                    if ($valLen > 0) {
                        $tokenizerErrors +=
                            substr_count($html, '"', $i, $valLen) +
                            substr_count($html, "'", $i, $valLen) +
                            substr_count($html, '`', $i, $valLen) +
                            substr_count($html, '=', $i, $valLen);

                        if ($tokenizerErrors > self::MAX_DOM_TOKENIZER_ERRORS) {
                            return false;
                        }
                    }

                    $i = $unquotedValEnd;
                }
            }

            if ($isFormattingTag && !$unclosedQuote) {
                $formattingAttrCount += $attrsOnTag;

                if ($i > $afterName) {
                    $formattingAttrBytes += ($i - $afterName);
                }
            }

            if (!$isEndTag) {
                $afeTriggers = $nonVoidStartTags + $endTags;

                if (
                    ($formattingStartTags + $formattingAttrCount) * $afeTriggers > self::MAX_DOM_AFE_CLONE_UNITS ||
                    $formattingAttrBytes * $afeTriggers > self::MAX_DOM_AFE_CLONE_BYTES
                ) {
                    return false;
                }
            }

            if ($cachedNextLt === \PHP_INT_MAX) {
                break;
            }

            if ($unclosedQuote || $cachedNextLt < $i) {
                $rewindCount++;
                $rewindBytes += max(1, $i - $cachedNextLt);

                if (
                    $rewindCount > self::MAX_DOM_REWIND_COUNT ||
                    $rewindBytes > self::MAX_DOM_REWIND_BYTES
                ) {
                    return false;
                }

                // Reset all forward scan caches on rewind so a prior tag's offset can never poison subsequent tags.
                $cachedNextDoubleQuote = -1;
                $cachedNextSingleQuote = -1;
                $tagNameEnd = 0;
                $attrNameEnd = 0;
                $unquotedValEnd = 0;
                $pos = $cachedNextLt;
            } else {
                $pos = $i;
            }
        }

        $finalAfeCloneBytes = $formattingAttrBytes * ($nonVoidStartTags + $endTags);
        $allowTemplateSerialization =
            $len <= self::MAX_TEMPLATE_SOURCE_BYTES &&
            $finalAfeCloneBytes <= self::MAX_TEMPLATE_AFE_CLONE_BYTES;

        return true;
    }

    /**
     * Strict O(N) raw tag-attribute scanner complementing `\Dom\HTMLDocument` in `extractDecodedIds()`
     * (catches unclosed EOF tags, `<template>` contents, and inputs exceeding DOM complexity bounds).
     *
     * @return string[]
     */
    private static function extractDecodedIdsFromRawTags(string $content): array
    {
        $len = strlen($content);
        $pos = 0;
        /** @var string[] $ids */
        $ids = [];

        while ($pos < $len) {
            $lt = strpos($content, '<', $pos);

            if ($lt === false || $lt + 1 >= $len) {
                break;
            }

            $next = $content[$lt + 1];

            if ($next === '!' && substr_compare($content, '<!--', $lt, 4) === 0) {
                $pos = self::skipHtmlComment($content, $lt, $len);

                continue;
            }

            if (self::isAsciiAlpha($next)) {
                $tag = self::scanHtmlTag($content, $lt, $len);
                $pos = $tag['endPos'];

                foreach ($tag['values'] as $attrValue) {
                    if (str_contains($attrValue, '&') || strpbrk($attrValue, "\t\n\r") !== false) {
                        $decodedValue = self::decodeHtmlCharReferences($attrValue);
                        $collapsedValue = str_replace(["\t", "\n", "\r"], '', $decodedValue);

                        foreach (self::extractIds($collapsedValue) as $id) {
                            $ids[] = $id;
                        }
                    }
                }

                continue;
            }

            $pos = $lt + 1;
        }

        return $ids;
    }

    private static function isAsciiAlpha(string $ch): bool
    {
        return ($ch >= 'a' && $ch <= 'z') || ($ch >= 'A' && $ch <= 'Z');
    }

    /**
     * Advance past an HTML5 comment starting at `$lt` (`<!--`) in strict O(N) time.
     */
    private static function skipHtmlComment(string $content, int $lt, int $len): int
    {
        $cPos = $lt + 4;

        if ($cPos < $len && $content[$cPos] === '>') {
            return $cPos + 1;
        }

        if ($cPos + 1 < $len && $content[$cPos] === '-' && $content[$cPos + 1] === '>') {
            return $cPos + 2;
        }

        $search = $cPos;

        while ($search < $len) {
            $dash = strpos($content, '--', $search);

            if ($dash === false) {
                return $len;
            }

            $afterDashes = $dash + strspn($content, '-', $dash);

            if ($afterDashes >= $len) {
                return $len;
            }

            $ch = $content[$afterDashes];

            if ($ch === '>') {
                return $afterDashes + 1;
            }

            if ($ch === '!' && $afterDashes + 1 < $len && $content[$afterDashes + 1] === '>') {
                return $afterDashes + 2;
            }

            $search = $afterDashes;
        }

        return $len;
    }

    /**
     * Strict O(N) WHATWG HTML5 §13.2.5 start-tag attribute-value scanner.
     * Guarantees `endPos > $lt` strictly on every call.
     *
     * @return array{endPos: int, values: string[]}
     */
    private static function scanHtmlTag(string $content, int $lt, int $len): array
    {
        $i = $lt + 1;
        $i += strcspn($content, " \t\n\r\f/>", $i);

        /** @var string[] $values */
        $values = [];

        while ($i < $len) {
            $i += strspn($content, " \t\n\r\f", $i);

            if ($i >= $len) {
                break;
            }

            if ($content[$i] === '/') {
                $i++;

                if ($i < $len && $content[$i] === '>') {
                    $i++;

                    break;
                }

                continue;
            }

            if ($content[$i] === '>') {
                $i++;

                break;
            }

            $nameLen = strcspn($content, " \t\n\r\f/=>", $i);

            if ($nameLen === 0) {
                $nameLen = 1 + strcspn($content, " \t\n\r\f/=>", $i + 1);
            }

            $i += $nameLen;
            $i += strspn($content, " \t\n\r\f", $i);

            if ($i >= $len || $content[$i] !== '=') {
                continue;
            }

            $i++; // consume '='
            $i += strspn($content, " \t\n\r\f", $i);

            if ($i >= $len) {
                break;
            }

            $valChar = $content[$i];

            if ($valChar === '>') {
                $i++;

                break;
            }

            if ($valChar === '"' || $valChar === "'") {
                $close = strpos($content, $valChar, $i + 1);

                if ($close === false) {
                    $values[] = substr($content, $i + 1);
                    $i = $len;

                    break;
                }

                $values[] = substr($content, $i + 1, $close - $i - 1);
                $i = $close + 1;

                continue;
            }

            $valLen = strcspn($content, " \t\n\r\f>", $i);
            $values[] = substr($content, $i, $valLen);
            $i += $valLen;
        }

        return [
            'endPos' => $i,
            'values' => $values,
        ];
    }

    private static function decodeHtmlCharReferences(string $content): string
    {
        if (!str_contains($content, '&')) {
            return $content;
        }

        return preg_replace_callback(
            '/&#(?:0*+([0-9]{1,7})(?:;|(?![0-9]))|[xX]0*+([0-9a-fA-F]{1,6})(?:;|(?![0-9a-fA-F])))|&(amp|AMP)(?:;|(?![a-zA-Z0-9=]))|&([a-zA-Z][a-zA-Z0-9]{1,31});/',
            static function (array $matches): string {
                $dec = $matches[1] ?? '';
                $hex = $matches[2] ?? '';

                if ($dec !== '' || $hex !== '') {
                    $code = $dec !== '' ? (int) $dec : (int) hexdec($hex);

                    if ($code === 9 || $code === 10 || $code === 13) {
                        return '';
                    }

                    if ($code >= 32 && $code <= 126) {
                        return chr($code);
                    }

                    return $matches[0];
                }

                if (($matches[3] ?? '') !== '') {
                    return '&';
                }

                $decoded = html_entity_decode($matches[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if ($decoded === "\t" || $decoded === "\n" || $decoded === "\r") {
                    return '';
                }

                return $decoded;
            },
            $content
        ) ?? $content;
    }

    /**
     * Replace attachment URLs strictly inside quoted HTML src/href attributes.
     *
     * @internal
     * @param callable(string $id): ?string $replacer
     */
    public static function replaceAttribute(string $content, callable $replacer): string
    {
        $result = preg_replace_callback(
            pattern: self::ATTRIBUTE_REG_EXP,
            callback: function (array $matches) use ($replacer): string {
                $whole = $matches[0];
                $quote = $matches[1];
                $id = $matches[2];
                $replacement = $replacer($id);

                if ($replacement === null) {
                    return $whole;
                }

                $urlPos = strpos($whole, $quote . '?entryPoint=attachment');

                if ($urlPos === false) {
                    return $whole;
                }

                return substr($whole, 0, $urlPos + 1) . $replacement . $quote;
            },
            subject: $content,
        );

        return $result ?? $content;
    }

    /**
     * @internal
     * @param array<string, string> $map Old ID => new ID.
     */
    public static function replaceIds(string $content, array $map): string
    {
        if (!$map) {
            return $content;
        }

        $result = preg_replace_callback(self::REG_EXP, function ($matches) use ($map): string {
            $id = $matches[1];

            if (!isset($map[$id])) {
                return $matches[0];
            }

            return substr($matches[0], 0, -strlen($id)) . $map[$id];
        }, $content);

        return $result ?? $content;
    }

    /**
     * @internal
     * @param callable(string $id): ?string $replacer
     */
    public static function replace(string $content, callable $replacer, bool $onlyQuoted = true): string
    {
        $result = preg_replace_callback(
            pattern: self::REG_EXP,
            callback: function ($matches) use ($content, $replacer, $onlyQuoted): string {
                [$whole, $offset] = $matches[0];

                if ($onlyQuoted) {
                    $before = $offset > 0 ? $content[$offset - 1] : '';
                    $after = $content[$offset + strlen($whole)] ?? '';

                    $isQuoted = ($before === '"' || $before === "'") && $before === $after;

                    if (!$isQuoted) {
                        return $whole;
                    }
                }

                return $replacer($matches[1][0]) ?? $whole;
            },
            subject: $content,
            flags: PREG_OFFSET_CAPTURE,
        );

        return $result ?? $content;
    }

    /**
     * Neutralizes entity-encoded or WHATWG URL-whitespace-obfuscated inline attachment references
     * that a browser (and editor) would decode into a live reference.
     * Clean literal references are left unchanged.
     *
     * Implemented as a strict O(N) monotonic PHP scanner (no PCRE backtracking limits or fail-open).
     * When literal tab/LF/CR splits an ID inside a document containing `<`, PHP 8.4's WHATWG HTML5
     * `\Dom\HTMLDocument` (Lexbor, DoS-guarded and fail-closed) resolves whether each candidate lies
     * inside a quoted attribute value, avoiding both hand-rolled HTML tokenizer desyncs and false
     * positives on plain text or unquoted attribute wrapping.
     *
     * @internal
     */
    public static function neutralizeEncoded(string $content): string
    {
        $len = strlen($content);

        if ($len < 22) {
            return $content;
        }

        if (
            !str_contains($content, '?') &&
            !str_contains($content, '&#') &&
            !str_contains($content, '&quest;')
        ) {
            return $content;
        }

        $tokenLen = strlen(self::TOKEN);
        $hasLt = str_contains($content, '<');
        /** @var list<array{int, int}> $forcedRanges */
        $forcedRanges = [];
        /** @var list<array{int, int}> $pendingWsCandidates */
        $pendingWsCandidates = [];
        $pos = 0;

        while ($pos < $len) {
            $skip = strcspn($content, '?&', $pos);
            $pos += $skip;

            if ($pos >= $len) {
                break;
            }

            $tokenMatch = self::matchEncodedToken($content, $pos, $len);

            if (!$tokenMatch['matched']) {
                $pos = max($pos + 1, $tokenMatch['nextPos']);

                continue;
            }

            $tokenEnd = $tokenMatch['end'];
            $isExactToken =
                ($tokenEnd - $pos) === $tokenLen &&
                substr_compare($content, self::TOKEN, $pos, $tokenLen) === 0;

            if (!$isExactToken) {
                $forcedRanges[] = [$pos, $tokenEnd];
                $pos = $tokenEnd;

                continue;
            }

            $suffix = self::inspectLiteralTokenSuffix($content, $tokenEnd, $len, $hasLt);

            if ($suffix['action'] === 'neutralize') {
                $forcedRanges[] = [$pos, $tokenEnd];
            } elseif ($suffix['action'] === 'candidate_ws') {
                $pendingWsCandidates[] = [$pos, $tokenEnd];
            }

            $pos = max($tokenEnd, $suffix['nextPos']);
        }

        /** @var list<array{int, int}> $quotedRanges */
        $quotedRanges = $pendingWsCandidates !== []
            ? self::resolveQuotedAttributeCandidates($content, $pendingWsCandidates)
            : [];

        if ($forcedRanges === [] && $quotedRanges === []) {
            return $content;
        }

        $ranges = self::mergeSortedRanges($forcedRanges, $quotedRanges);

        $out = '';
        $copyFrom = 0;

        foreach ($ranges as [$start, $end]) {
            $out .= substr($content, $copyFrom, $start - $copyFrom);
            $out .= self::NEUTRALIZED_TOKEN;
            $copyFrom = $end;
        }

        return $out . substr($content, $copyFrom);
    }

    /**
     * Match `?entryPoint=attachment` allowing HTML char refs and WHATWG URL-stripped
     * tab/LF/CR (literal, numeric, or `&Tab;`/`&NewLine;`) between characters.
     * Because `'?'` and its entities never appear inside chars 1..21 or ignorable whitespace,
     * any failure at `$p` guarantees no new match starts in `[$pos + 1, $p - 1]`.
     *
     * @return array{matched: bool, end: int, nextPos: int}
     */
    private static function matchEncodedToken(string $s, int $pos, int $len): array
    {
        $p = self::matchCharOrEntity($s, $pos, $len, '?');

        if ($p === null) {
            return ['matched' => false, 'end' => $pos, 'nextPos' => $pos + 1];
        }

        $token = self::TOKEN;
        $tokenLen = strlen($token);

        for ($i = 1; $i < $tokenLen; $i++) {
            $p = self::skipIgnorableUrlWs($s, $p, $len);
            $next = self::matchCharOrEntity($s, $p, $len, $token[$i]);

            if ($next === null) {
                return ['matched' => false, 'end' => $pos, 'nextPos' => $p];
            }

            $p = $next;
        }

        return ['matched' => true, 'end' => $p, 'nextPos' => $p];
    }

    /**
     * Inspect the suffix immediately following a literal `?entryPoint=attachment` token for
     * obfuscated `&`, `id=`, or obfuscated/whitespace-split ID values.
     *
     * @return array{action: 'none'|'neutralize'|'candidate_ws', nextPos: int}
     */
    private static function inspectLiteralTokenSuffix(
        string $s,
        int $tokenEnd,
        int $len,
        bool $hasLt,
    ): array {
        $ampStart = self::skipIgnorableUrlWs($s, $tokenEnd, $len);
        $afterAmp = self::matchAmp($s, $ampStart, $len);

        if ($afterAmp === null) {
            return ['action' => 'none', 'nextPos' => $ampStart];
        }

        $p = self::skipIgnorableUrlWs($s, $afterAmp, $len);
        $afterI = self::matchCharOrEntity($s, $p, $len, 'i');

        if ($afterI === null) {
            // If matchAmp fell back to single-byte '&', re-test $ampStart as a possible &#63;/&quest; token start.
            return ['action' => 'none', 'nextPos' => ($afterAmp === $ampStart + 1) ? $ampStart : $p];
        }

        $p = self::skipIgnorableUrlWs($s, $afterI, $len);
        $afterD = self::matchCharOrEntity($s, $p, $len, 'd');

        if ($afterD === null) {
            return ['action' => 'none', 'nextPos' => $p];
        }

        $p = self::skipIgnorableUrlWs($s, $afterD, $len);
        $afterEq = self::matchCharOrEntity($s, $p, $len, '=');

        if ($afterEq === null) {
            return ['action' => 'none', 'nextPos' => $p];
        }

        $valStart = self::skipIgnorableUrlWs($s, $afterEq, $len);
        $suffixLen = $valStart - $tokenEnd;
        $isExactLiteralSuffix =
            ($suffixLen === 4 && substr_compare($s, '&id=', $tokenEnd, 4) === 0) ||
            ($suffixLen === 8 && substr_compare($s, '&amp;id=', $tokenEnd, 8) === 0);

        if (!$isExactLiteralSuffix) {
            return ['action' => 'neutralize', 'nextPos' => $valStart];
        }

        $q = $valStart + strspn(
            $s,
            'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-',
            $valStart
        );

        if ($q >= $len) {
            return ['action' => 'none', 'nextPos' => $q];
        }

        if (self::isObfuscatingEntityAt($s, $q, $len)) {
            return ['action' => 'neutralize', 'nextPos' => $q];
        }

        $ch = $s[$q];

        if ($hasLt && ($ch === "\t" || $ch === "\n" || $ch === "\r")) {
            $afterWs = $q + strspn($s, "\t\n\r", $q);

            if (
                $afterWs < $len &&
                (
                    self::isAsciiIdChar($s[$afterWs]) ||
                    self::isObfuscatingEntityAt($s, $afterWs, $len)
                )
            ) {
                return ['action' => 'candidate_ws', 'nextPos' => $afterWs];
            }
        }

        return ['action' => 'none', 'nextPos' => $q];
    }

    /**
     * Resolve which literal whitespace-split ID candidates lie inside quoted HTML/SVG/MathML
     * attribute values using PHP 8.4's WHATWG HTML5 `\Dom\HTMLDocument` (Lexbor).
     * Strictly fail-closed: if the masked document exceeds DOM DoS/memory/budget bounds or
     * `<noscript>` scripting-enabled reconstruction cannot run safely, all candidates are
     * returned for neutralization.
     *
     * @param list<array{int, int}> $candidates
     * @return list<array{int, int}>
     */
    private static function resolveQuotedAttributeCandidates(string $content, array $candidates): array
    {
        if (strlen($content) > self::MAX_DOM_HTML_BYTES) {
            return $candidates;
        }

        do {
            $sentinel = 's' . bin2hex(random_bytes(5));
        } while (stripos($content, $sentinel) !== false);

        $masked = '';
        $copyFrom = 0;

        foreach ($candidates as $idx => [$start, $end]) {
            $masked .= substr($content, $copyFrom, $start - $copyFrom);
            $masked .= '?entryPoint=' . $sentinel . '_' . base_convert((string) $idx, 10, 36) . '_';
            $copyFrom = $end;
        }

        $masked .= substr($content, $copyFrom);

        $allowTemplateSerialization = false;

        if (!self::isSafeForDomParser($masked, $allowTemplateSerialization)) {
            return $candidates;
        }

        $pattern = '/\?entryPoint=' . $sentinel . '_([0-9a-z]+)_&id=[A-Za-z0-9\-]+[\t\n\r]/';
        $domParseBudget = self::MAX_DECODED_DOM_PARSES;
        $domByteBudget = self::MAX_DECODED_DOM_BYTES;
        /** @var array<string, true> $seenTemplates */
        $seenTemplates = [];
        /** @var array<int, true> $flagged */
        $flagged = [];
        $incomplete = false;

        self::collectQuotedCandidatesFromDomVariants(
            $masked,
            $sentinel,
            $pattern,
            0,
            $allowTemplateSerialization,
            $domParseBudget,
            $domByteBudget,
            $seenTemplates,
            $flagged,
            $incomplete,
        );

        if ($incomplete) {
            return $candidates;
        }

        if ($flagged === []) {
            return [];
        }

        /** @var list<array{int, int}> $result */
        $result = [];

        foreach ($candidates as $idx => $range) {
            if (isset($flagged[$idx])) {
                $result[] = $range;
            }
        }

        return $result;
    }

    /**
     * @param array<string, true> $seenTemplates
     * @param array<int, true> $flagged
     */
    private static function collectQuotedCandidatesFromDomVariants(
        string $html,
        string $sentinel,
        string $pattern,
        int $depth,
        bool $allowTemplateSerialization,
        int &$domParseBudget,
        int &$domByteBudget,
        array &$seenTemplates,
        array &$flagged,
        bool &$incomplete,
    ): void {
        if ($depth > self::MAX_TEMPLATE_RECURSION) {
            $incomplete = true;

            return;
        }

        // Append `x"'>` so truncated-EOF unclosed start tags across all 10 WHATWG start-tag states
        // (including `before attribute value` like `x=`) are closed and inspected without altering
        // already-closed tags or plain text.
        $closedHtml = $html . "x\"'>";
        $standaloneHtml = self::stripLeadingUtf8Bom($closedHtml);

        $hasHtmlNoscript = false;
        self::collectQuotedCandidatesFromSingleDom(
            '<!DOCTYPE html><body>' . $closedHtml,
            $sentinel,
            $pattern,
            $depth,
            $allowTemplateSerialization,
            $domParseBudget,
            $domByteBudget,
            $seenTemplates,
            $flagged,
            $hasHtmlNoscript,
            $incomplete,
        );

        if ($incomplete) {
            return;
        }

        self::collectQuotedCandidatesFromSingleDom(
            $standaloneHtml,
            $sentinel,
            $pattern,
            $depth,
            $allowTemplateSerialization,
            $domParseBudget,
            $domByteBudget,
            $seenTemplates,
            $flagged,
            $hasHtmlNoscript,
            $incomplete,
        );

        if ($incomplete) {
            return;
        }

        if ($hasHtmlNoscript || stripos($html, '<noscript') !== false) {
            $scriptingHtml = self::buildScriptingEnabledHtml($closedHtml);

            if ($scriptingHtml === null) {
                $incomplete = true;

                return;
            }

            $standaloneScriptingHtml = self::stripLeadingUtf8Bom($scriptingHtml);
            $unused = false;
            self::collectQuotedCandidatesFromSingleDom(
                '<!DOCTYPE html><body>' . $scriptingHtml,
                $sentinel,
                $pattern,
                $depth,
                $allowTemplateSerialization,
                $domParseBudget,
                $domByteBudget,
                $seenTemplates,
                $flagged,
                $unused,
                $incomplete,
            );

            if ($incomplete) {
                return;
            }

            self::collectQuotedCandidatesFromSingleDom(
                $standaloneScriptingHtml,
                $sentinel,
                $pattern,
                $depth,
                $allowTemplateSerialization,
                $domParseBudget,
                $domByteBudget,
                $seenTemplates,
                $flagged,
                $unused,
                $incomplete,
            );
        }
    }

    /**
     * @param array<string, true> $seenTemplates
     * @param array<int, true> $flagged
     */
    private static function collectQuotedCandidatesFromSingleDom(
        string $html,
        string $sentinel,
        string $pattern,
        int $depth,
        bool $allowTemplateSerialization,
        int &$domParseBudget,
        int &$domByteBudget,
        array &$seenTemplates,
        array &$flagged,
        bool &$hasHtmlNoscript,
        bool &$incomplete,
    ): void {
        $htmlLen = strlen($html);

        if ($domParseBudget <= 0 || $htmlLen > $domByteBudget) {
            $incomplete = true;

            return;
        }

        $domParseBudget--;
        $domByteBudget -= $htmlLen;

        $doc = HTMLDocument::createFromString($html, \LIBXML_NOERROR, 'UTF-8');
        $root = $doc->documentElement;

        if (!$root instanceof Element) {
            return;
        }

        /** @var list<Element> $stack */
        $stack = [$root];
        /** @var string[] $pendingTemplates */
        $pendingTemplates = [];
        $pendingTemplateBytes = 0;

        while ($stack !== []) {
            $el = array_pop($stack);

            for ($child = $el->lastElementChild; $child !== null; $child = $child->previousElementSibling) {
                $stack[] = $child;
            }

            $localName = $el->localName;
            $isHtml = $el->namespaceURI === self::HTML_NAMESPACE;

            if ($isHtml && $localName === 'noscript') {
                $hasHtmlNoscript = true;
            }

            if ($el->attributes->length > 0) {
                foreach ($el->attributes as $attr) {
                    $val = $attr->value;

                    if (
                        str_contains($val, $sentinel) &&
                        strpbrk($val, "\t\n\r") !== false &&
                        preg_match_all($pattern, $val, $matches)
                    ) {
                        foreach ($matches[1] as $b36Idx) {
                            $flagged[(int) base_convert($b36Idx, 36, 10)] = true;
                        }
                    }
                }
            }

            if ($isHtml && $localName === 'template') {
                if (!$allowTemplateSerialization) {
                    $incomplete = true;

                    return;
                }

                $tplHtml = $el->innerHTML;
                $tplLen = strlen($tplHtml);

                if ($tplLen > 0 && str_contains($tplHtml, $sentinel)) {
                    // Fail closed if `<template>` contains table-interior elements (WHATWG §13.2.6.4.18)
                    // that HTML5 `in body`/standalone modes silently discard when re-parsing `$tplHtml`.
                    if (
                        preg_match(
                            '/<(?:td|th|tr|tbody|thead|tfoot|col|colgroup|caption)(?=[\t\n\f\r \/>])/i',
                            $tplHtml
                        ) === 1
                    ) {
                        $incomplete = true;

                        return;
                    }

                    if ($tplLen > $domByteBudget || $pendingTemplateBytes + $tplLen > self::MAX_PENDING_TEMPLATE_BYTES) {
                        $incomplete = true;

                        return;
                    }

                    $tplKey = hash('xxh3', $tplHtml) . ':' . $tplLen;

                    if (!isset($seenTemplates[$tplKey])) {
                        $seenTemplates[$tplKey] = true;
                        $pendingTemplates[] = $tplHtml;
                        $pendingTemplateBytes += $tplLen;
                    }
                }
            }
        }

        unset($root, $doc, $stack);

        foreach ($pendingTemplates as $tplHtml) {
            if ($domParseBudget <= 0 || strlen($tplHtml) > $domByteBudget) {
                $incomplete = true;

                return;
            }

            $tplAllowSerialization = false;

            if (!self::isSafeForDomParser($tplHtml, $tplAllowSerialization)) {
                $incomplete = true;

                return;
            }

            self::collectQuotedCandidatesFromDomVariants(
                $tplHtml,
                $sentinel,
                $pattern,
                $depth + 1,
                $tplAllowSerialization,
                $domParseBudget,
                $domByteBudget,
                $seenTemplates,
                $flagged,
                $incomplete,
            );

            if ($incomplete) {
                return;
            }
        }
    }

    /**
     * Merge two strictly ascending, disjoint `[start, end]` range lists in O(K).
     *
     * @param list<array{int, int}> $a
     * @param list<array{int, int}> $b
     * @return list<array{int, int}>
     */
    private static function mergeSortedRanges(array $a, array $b): array
    {
        if ($a === []) {
            return $b;
        }

        if ($b === []) {
            return $a;
        }

        /** @var list<array{int, int}> $merged */
        $merged = [];
        $i = 0;
        $j = 0;
        $aLen = count($a);
        $bLen = count($b);

        while ($i < $aLen && $j < $bLen) {
            if ($a[$i][0] <= $b[$j][0]) {
                $merged[] = $a[$i++];
            } else {
                $merged[] = $b[$j++];
            }
        }

        while ($i < $aLen) {
            $merged[] = $a[$i++];
        }

        while ($j < $bLen) {
            $merged[] = $b[$j++];
        }

        return $merged;
    }

    /**
     * Check whether `$s[$pos]` starts a numeric character reference (`&#`) or a WHATWG URL-stripped
     * named whitespace entity (`&Tab;` / `&NewLine;`). No other HTML5 named entity decodes to
     * ASCII `[A-Za-z0-9\-\t\n\r]`, avoiding false positives on `&nbsp;`, `&gt;`, `&quot;`, etc.
     */
    private static function isObfuscatingEntityAt(string $s, int $pos, int $len): bool
    {
        if ($pos + 1 >= $len || $s[$pos] !== '&') {
            return false;
        }

        if ($s[$pos + 1] === '#') {
            return true;
        }

        return ($pos + 5 <= $len && substr_compare($s, '&Tab;', $pos, 5) === 0) ||
            ($pos + 9 <= $len && substr_compare($s, '&NewLine;', $pos, 9) === 0);
    }

    private static function matchCharOrEntity(string $s, int $pos, int $len, string $expected): ?int
    {
        if ($pos >= $len) {
            return null;
        }

        if ($s[$pos] === $expected) {
            return $pos + 1;
        }

        if ($s[$pos] !== '&') {
            return null;
        }

        if ($expected === '?' && $pos + 7 <= $len && substr_compare($s, '&quest;', $pos, 7) === 0) {
            return $pos + 7;
        }

        if ($expected === '=' && $pos + 8 <= $len && substr_compare($s, '&equals;', $pos, 8) === 0) {
            return $pos + 8;
        }

        return self::matchNumericEntity($s, $pos, $len, ord($expected));
    }

    private static function matchAmp(string $s, int $pos, int $len): ?int
    {
        if ($pos >= $len || $s[$pos] !== '&') {
            return null;
        }

        if ($pos + 4 <= $len && substr_compare($s, 'amp', $pos + 1, 3, true) === 0) {
            if ($pos + 4 < $len && $s[$pos + 4] === ';') {
                return $pos + 5;
            }

            if ($pos + 4 >= $len || !self::isAsciiAlnum($s[$pos + 4])) {
                return $pos + 4;
            }
        }

        $numeric = self::matchNumericEntity($s, $pos, $len, 38);

        if ($numeric !== null) {
            return $numeric;
        }

        return $pos + 1;
    }

    private static function matchNumericEntity(string $s, int $pos, int $len, int $expectedOrd): ?int
    {
        if ($pos + 2 >= $len || $s[$pos] !== '&' || $s[$pos + 1] !== '#') {
            return null;
        }

        $third = $s[$pos + 2];

        if ($third === 'x' || $third === 'X') {
            $q = $pos + 3;
            $q += strspn($s, '0', $q);
            $hexLen = strspn($s, '0123456789abcdefABCDEF', $q);

            if ($hexLen === 0 || $hexLen > 2) {
                return null;
            }

            if ((int) hexdec(substr($s, $q, $hexLen)) !== $expectedOrd) {
                return null;
            }

            $end = $q + $hexLen;

            if ($end < $len && $s[$end] === ';') {
                $end++;
            }

            return $end;
        }

        $q = $pos + 2;
        $q += strspn($s, '0', $q);
        $decLen = strspn($s, '0123456789', $q);

        if ($decLen === 0 || $decLen > 3) {
            return null;
        }

        if ((int) substr($s, $q, $decLen) !== $expectedOrd) {
            return null;
        }

        $end = $q + $decLen;

        if ($end < $len && $s[$end] === ';') {
            $end++;
        }

        return $end;
    }

    private static function skipIgnorableUrlWs(string $s, int $pos, int $len): int
    {
        while ($pos < $len) {
            $ws = strspn($s, "\t\n\r", $pos);

            if ($ws > 0) {
                $pos += $ws;

                continue;
            }

            if ($s[$pos] !== '&') {
                break;
            }

            if ($pos + 5 <= $len && substr_compare($s, '&Tab;', $pos, 5) === 0) {
                $pos += 5;

                continue;
            }

            if ($pos + 9 <= $len && substr_compare($s, '&NewLine;', $pos, 9) === 0) {
                $pos += 9;

                continue;
            }

            if ($pos + 2 < $len && $s[$pos + 1] === '#') {
                $third = $s[$pos + 2];

                if ($third === 'x' || $third === 'X') {
                    $q = $pos + 3;
                    $q += strspn($s, '0', $q);
                    $hexLen = strspn($s, '0123456789abcdefABCDEF', $q);

                    if ($hexLen === 1) {
                        $c = $s[$q];

                        if ($c === '9' || $c === 'a' || $c === 'A' || $c === 'd' || $c === 'D') {
                            $end = $q + 1;

                            if ($end < $len && $s[$end] === ';') {
                                $end++;
                            }

                            $pos = $end;

                            continue;
                        }
                    }
                } else {
                    $q = $pos + 2;
                    $q += strspn($s, '0', $q);
                    $decLen = strspn($s, '0123456789', $q);

                    if ($decLen === 1 || $decLen === 2) {
                        $num = substr($s, $q, $decLen);

                        if ($num === '9' || $num === '10' || $num === '13') {
                            $end = $q + $decLen;

                            if ($end < $len && $s[$end] === ';') {
                                $end++;
                            }

                            $pos = $end;

                            continue;
                        }
                    }
                }
            }

            break;
        }

        return $pos;
    }

    private static function isAsciiAlnum(string $ch): bool
    {
        return ($ch >= 'a' && $ch <= 'z') ||
            ($ch >= 'A' && $ch <= 'Z') ||
            ($ch >= '0' && $ch <= '9');
    }

    private static function isAsciiIdChar(string $ch): bool
    {
        return self::isAsciiAlnum($ch) || $ch === '-';
    }
}
