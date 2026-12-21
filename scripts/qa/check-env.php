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

declare(strict_types=1);

function qaIniGetSafe(string $option): string|false
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!function_exists('ini_get')) {
        return false;
    }

    return ini_get($option);
}

function qaExtensionLoadedSafe(string $extension): bool
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!function_exists('extension_loaded')) {
        return false;
    }

    return extension_loaded($extension);
}

function qaClassExistsSafe(string $class, bool $autoload = false): bool
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!function_exists('class_exists')) {
        return false;
    }

    return class_exists($class, $autoload);
}

/**
 * Safe array_key_exists() wrapper that survives disable_functions=array_key_exists.
 *
 * @param array<int|string, mixed> $arr
 */
function qaArrayKeyExistsSafe(int|string $key, array $arr): bool
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('array_key_exists')) {
        return array_key_exists($key, $arr);
    }
    if (isset($arr[$key])) {
        return true;
    }
    $targetKeyStr = (string) $key;
    foreach ($arr as $existingKey => $_) {
        if ((string) $existingKey === $targetKeyStr) {
            return true;
        }
    }

    return false;
}

$rawDisplayErrorsAtStart = qaIniGetSafe('display_errors');
$rawDisplayStartupErrorsAtStart = qaIniGetSafe('display_startup_errors');
/** @phpstan-ignore function.alreadyNarrowedType */
if (function_exists('ini_set')) {
    @ini_set('display_errors', '0');
}

/**
 * Standalone EspoCRM QA PHP runtime & optional live DB environment self-check.
 * Zero dependency on vendor/autoload.php so it runs cleanly before `composer install`.
 */

/**
 * Normalize and deduplicate required QA schema names, falling back to the 5 default QA schemas.
 *
 * @param array<int|string, mixed>|null $requiredSchemas
 * @return non-empty-list<string>
 */
function normalizeRequiredDbSchemas(?array $requiredSchemas = null): array
{
    $defaultSchemas = [
        'espocrm_qa_test',
        'espocrm_qa_test_w1',
        'espocrm_qa_test_w2',
        'espocrm_qa_install',
        'espocrm_qa_repro',
    ];

    if ($requiredSchemas === null) {
        return $defaultSchemas;
    }

    $normalized = [];
    $seen = [];
    foreach ($requiredSchemas as $raw) {
        if (!is_string($raw)) {
            continue;
        }
        foreach (explode(',', $raw) as $tok) {
            $trimmed = trim($tok);
            if ($trimmed === '') {
                continue;
            }
            $lower = strtolower($trimmed);
            if (!isset($seen[$lower])) {
                $seen[$lower] = true;
                $normalized[] = $trimmed;
            }
        }
    }

    return count($normalized) > 0 ? $normalized : $defaultSchemas;
}

/**
 * Pure-ASCII schema-name guard (`[A-Za-z0-9_]+`) that does not rely on `preg_match`.
 */
function qaIsSafeDbName(string $name): bool
{
    $len = strlen($name);
    if ($len === 0) {
        return false;
    }
    for ($i = 0; $i < $len; $i++) {
        $ch = $name[$i];
        $isValid = ($ch >= 'a' && $ch <= 'z')
            || ($ch >= 'A' && $ch <= 'Z')
            || ($ch >= '0' && $ch <= '9')
            || $ch === '_';
        if (!$isValid) {
            return false;
        }
    }

    return true;
}

/**
 * Pure-PHP closure-free IPv4 dotted-quad validator (0..255, no leading zeros except '0').
 */
function qaIsValidIpv4Literal(string $ip): bool
{
    $parts = explode('.', $ip);
    if (count($parts) !== 4) {
        return false;
    }
    foreach ($parts as $oct) {
        $len = strlen($oct);
        if ($len === 0 || $len > 3) {
            return false;
        }
        if ($len > 1 && $oct[0] === '0') {
            return false;
        }
        for ($i = 0; $i < $len; $i++) {
            if ($oct[$i] < '0' || $oct[$i] > '9') {
                return false;
            }
        }
        if ((int) $oct > 255) {
            return false;
        }
    }

    return true;
}

/**
 * Pure-PHP closure-free RFC 4291 IPv6 literal validator (supports `::` compression and
 * optional trailing embedded IPv4 dotted-quad; rejects `%zone`, ports, and malformed groups).
 */
function qaIsValidIpv6Literal(string $ip): bool
{
    $len = strlen($ip);
    if ($len < 2 || $len > 45 || !qaStrContainsSafe($ip, ':')) {
        return false;
    }
    for ($i = 0; $i < $len; $i++) {
        $ch = $ip[$i];
        $ok = ($ch >= '0' && $ch <= '9')
            || ($ch >= 'a' && $ch <= 'f')
            || ($ch >= 'A' && $ch <= 'F')
            || $ch === ':'
            || $ch === '.';
        if (!$ok) {
            return false;
        }
    }
    if (qaStrContainsSafe($ip, ':::')) {
        return false;
    }

    $dcPos = qaFindSubstringOffset($ip, '::');
    $hasDoubleColon = $dcPos !== false;
    if ($hasDoubleColon) {
        if (qaFindSubstringOffset($ip, '::', $dcPos + 2) !== false) {
            return false;
        }
        $leftRaw = substr($ip, 0, $dcPos);
        $rightRaw = substr($ip, $dcPos + 2);
        if (
            ($leftRaw !== '' && ($leftRaw[0] === ':' || $leftRaw[strlen($leftRaw) - 1] === ':'))
            || ($rightRaw !== '' && ($rightRaw[0] === ':' || $rightRaw[strlen($rightRaw) - 1] === ':'))
        ) {
            return false;
        }
        $leftGroups = $leftRaw === '' ? [] : explode(':', $leftRaw);
        $rightGroups = $rightRaw === '' ? [] : explode(':', $rightRaw);
    } else {
        if ($ip[0] === ':' || $ip[$len - 1] === ':') {
            return false;
        }
        $leftGroups = explode(':', $ip);
        $rightGroups = [];
    }

    $allGroups = [...$leftGroups, ...$rightGroups];
    $totalHextets = 0;
    $groupCount = count($allGroups);
    for ($gi = 0; $gi < $groupCount; $gi++) {
        $grp = $allGroups[$gi];
        if (qaStrContainsSafe($grp, '.')) {
            if ($gi !== $groupCount - 1) {
                return false;
            }
            if ($hasDoubleColon && count($rightGroups) === 0) {
                return false;
            }
            if (!qaIsValidIpv4Literal($grp)) {
                return false;
            }
            $totalHextets += 2;
            continue;
        }
        $gLen = strlen($grp);
        if ($gLen < 1 || $gLen > 4) {
            return false;
        }
        for ($j = 0; $j < $gLen; $j++) {
            $c = $grp[$j];
            $isHex = ($c >= '0' && $c <= '9')
                || ($c >= 'a' && $c <= 'f')
                || ($c >= 'A' && $c <= 'F');
            if (!$isHex) {
                return false;
            }
        }
        $totalHextets++;
    }

    return $hasDoubleColon ? ($totalHextets <= 7) : ($totalHextets === 8);
}

/**
 * Pure-ASCII RFC 1123 hostname/IPv4 + RFC 4291 IPv6 (bracketed or unbracketed) DB host guard
 * without `preg_match`, `filter_var`, or `Closure`.
 */
function qaIsSafeDbHost(string $host): bool
{
    $len = strlen($host);
    if ($len === 0) {
        return false;
    }
    if ($host[0] === '[') {
        if ($len < 4 || $host[$len - 1] !== ']') {
            return false;
        }

        return qaIsValidIpv6Literal(substr($host, 1, $len - 2));
    }
    if (qaStrContainsSafe($host, ':')) {
        return qaIsValidIpv6Literal($host);
    }
    if ($len > 253) {
        return false;
    }

    $labels = explode('.', $host);
    foreach ($labels as $label) {
        $lLen = strlen($label);
        if ($lLen === 0 || $lLen > 63) {
            return false;
        }
        if ($label[0] === '-' || $label[$lLen - 1] === '-') {
            return false;
        }
        for ($i = 0; $i < $lLen; $i++) {
            $ch = $label[$i];
            $isOk = ($ch >= 'a' && $ch <= 'z')
                || ($ch >= 'A' && $ch <= 'Z')
                || ($ch >= '0' && $ch <= '9')
                || $ch === '-';
            if (!$isOk) {
                return false;
            }
        }
    }

    $lastLabel = $labels[count($labels) - 1];
    $lastAllDigits = true;
    for ($di = 0, $dLen = strlen($lastLabel); $di < $dLen; $di++) {
        if ($lastLabel[$di] < '0' || $lastLabel[$di] > '9') {
            $lastAllDigits = false;
            break;
        }
    }
    if ($lastAllDigits) {
        return qaIsValidIpv4Literal($host);
    }

    return true;
}

function qaIsAsciiWhitespace(string $ch): bool
{
    return $ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r" || $ch === "\f" || $ch === "\v";
}

/**
 * Returns true if $tok is '--' or a known long option token (--<opt> or --<opt>=...)
 * without using Closure (safe under disable_classes=Closure) or str_starts_with/strpos.
 *
 * @param list<string> $knownBoolOpts
 * @param list<string> $knownValueOpts
 */
function qaCheckEnvIsKnownLongOptToken(string $tok, array $knownBoolOpts, array $knownValueOpts): bool
{
    if ($tok === '--') {
        return true;
    }
    if (!qaStrStartsWithSafe($tok, '--')) {
        return false;
    }
    $eqPos = qaFindSubstringOffset($tok, '=');
    $tokName = $eqPos !== false ? substr($tok, 2, $eqPos - 2) : substr($tok, 2);

    return in_array($tokName, $knownBoolOpts, true) || in_array($tokName, $knownValueOpts, true);
}

function qaStripParenthesizedBlocks(string $text): string
{
    $len = strlen($text);
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        if ($text[$i] === '(') {
            $close = qaFindSubstringOffset($text, ')', $i + 1);
            if ($close !== false) {
                $i = $close;
                continue;
            }
        }
        $out .= $text[$i];
    }

    return $out;
}

function qaCollapseAsciiWhitespace(string $text, string $replacement = ' '): string
{
    $len = strlen($text);
    $out = '';
    $inWs = false;
    for ($i = 0; $i < $len; $i++) {
        $ch = $text[$i];
        if (qaIsAsciiWhitespace($ch)) {
            if (!$inWs) {
                $out .= $replacement;
                $inWs = true;
            }
        } else {
            $out .= $ch;
            $inWs = false;
        }
    }

    return $out;
}

/**
 * Pure-PHP parser matching `/^(GRANT|REVOKE)\s+(.+?)\s+ON\s+(.+?)\s+(TO|FROM)\s+/i` without PCRE.
 *
 * @return array{isRevoke: bool, privSection: string, targetSection: string}|null
 */
function qaParseGrantOrRevokeLine(string $line): ?array
{
    $len = strlen($line);
    $isRevoke = false;
    $pos = 0;
    if ($len > 6 && qaStrcasecmpSafe(substr($line, 0, 5), 'GRANT') === 0 && qaIsAsciiWhitespace($line[5])) {
        $isRevoke = false;
        $pos = 6;
    } elseif ($len > 7 && qaStrcasecmpSafe(substr($line, 0, 6), 'REVOKE') === 0 && qaIsAsciiWhitespace($line[6])) {
        $isRevoke = true;
        $pos = 7;
    } else {
        return null;
    }

    while ($pos < $len && qaIsAsciiWhitespace($line[$pos])) {
        $pos++;
    }
    $privStart = $pos;

    $onPos = -1;
    $onEnd = -1;
    for ($i = $privStart + 1; $i + 3 <= $len; $i++) {
        if (
            qaIsAsciiWhitespace($line[$i - 1])
            && qaStrcasecmpSafe(substr($line, $i, 2), 'ON') === 0
            && ($i + 2) < $len
            && qaIsAsciiWhitespace($line[$i + 2])
        ) {
            $onPos = $i;
            $onEnd = $i + 3;
            break;
        }
    }
    if ($onPos < 0) {
        return null;
    }
    $privSection = trim(substr($line, $privStart, $onPos - $privStart), " \t\n\r\f\v");
    if ($privSection === '') {
        return null;
    }

    $targetStart = $onEnd;
    while ($targetStart < $len && qaIsAsciiWhitespace($line[$targetStart])) {
        $targetStart++;
    }

    $kw = $isRevoke ? 'FROM' : 'TO';
    $kwLen = strlen($kw);
    $kwPos = -1;
    for ($i = $targetStart + 1; $i + $kwLen + 1 <= $len; $i++) {
        if (
            qaIsAsciiWhitespace($line[$i - 1])
            && qaStrcasecmpSafe(substr($line, $i, $kwLen), $kw) === 0
            && ($i + $kwLen) < $len
            && qaIsAsciiWhitespace($line[$i + $kwLen])
        ) {
            $kwPos = $i;
            break;
        }
    }
    if ($kwPos < 0) {
        return null;
    }
    $targetSection = trim(substr($line, $targetStart, $kwPos - $targetStart), " \t\n\r\f\v");
    if ($targetSection === '') {
        return null;
    }

    return [
        'isRevoke' => $isRevoke,
        'privSection' => $privSection,
        'targetSection' => $targetSection,
    ];
}

/**
 * Closure-free helper reading a backtick-quoted, single-quoted, or unquoted SQL identifier token.
 */
function qaReadGrantTargetIdent(string $s, int &$idx, int $n): ?string
{
    if ($idx >= $n) {
        return null;
    }
    $ch = $s[$idx];
    if ($ch === '`' || $ch === '\'') {
        $quote = $ch;
        $end = qaFindSubstringOffset($s, $quote, $idx + 1);
        if ($end === false || $end === $idx + 1) {
            return null;
        }
        $val = substr($s, $idx + 1, $end - ($idx + 1));
        $idx = $end + 1;

        return $val;
    }
    $start = $idx;
    while ($idx < $n) {
        $c = $s[$idx];
        if (qaIsAsciiWhitespace($c) || $c === '.' || $c === '`' || $c === '\'') {
            break;
        }
        $idx++;
    }
    if ($idx === $start) {
        return null;
    }

    return substr($s, $start, $idx - $start);
}

/**
 * Pure-PHP parser for GRANT/REVOKE target `<db>.<table>` where each part is backtick-quoted,
 * single-quoted, or unquoted non-whitespace/non-dot/non-quote (closure-free for `disable_classes=Closure`).
 *
 * @return array{db: string, table: string}|null
 */
function qaParseGrantTargetSpec(string $targetSection): ?array
{
    $len = strlen($targetSection);
    $pos = 0;

    $dbPart = qaReadGrantTargetIdent($targetSection, $pos, $len);
    if ($dbPart === null) {
        return null;
    }
    while ($pos < $len && qaIsAsciiWhitespace($targetSection[$pos])) {
        $pos++;
    }
    if ($pos >= $len || $targetSection[$pos] !== '.') {
        return null;
    }
    $pos++;
    while ($pos < $len && qaIsAsciiWhitespace($targetSection[$pos])) {
        $pos++;
    }
    $tablePart = qaReadGrantTargetIdent($targetSection, $pos, $len);
    if ($tablePart === null || $pos !== $len) {
        return null;
    }

    return ['db' => $dbPart, 'table' => $tablePart];
}

/**
 * Pure-PHP iterative case-insensitive SQL LIKE matcher supporting `%`, `_`, and `\%`/`\_`/`\\` escapes.
 */
function qaMatchSqlLikeAsciiCI(string $pattern, string $subject): bool
{
    $pLow = strtolower($pattern);
    $sLow = strtolower($subject);
    $pLen = strlen($pLow);
    /** @var list<array{kind: string, ch: string}> $tokens */
    $tokens = [];
    for ($i = 0; $i < $pLen; $i++) {
        $ch = $pLow[$i];
        if ($ch === '\\' && ($i + 1) < $pLen) {
            $nextCh = $pLow[$i + 1];
            if ($nextCh === '_' || $nextCh === '%' || $nextCh === '\\') {
                $tokens[] = ['kind' => 'lit', 'ch' => $nextCh];
                $i++;
                continue;
            }
        }
        if ($ch === '%') {
            $tokens[] = ['kind' => 'star', 'ch' => '%'];
        } elseif ($ch === '_') {
            $tokens[] = ['kind' => 'any', 'ch' => '_'];
        } else {
            $tokens[] = ['kind' => 'lit', 'ch' => $ch];
        }
    }

    $tCount = count($tokens);
    $sLen = strlen($sLow);
    $ti = 0;
    $si = 0;
    $starTi = -1;
    $starSi = 0;

    while ($si < $sLen) {
        if ($ti < $tCount && $tokens[$ti]['kind'] === 'star') {
            $starTi = $ti;
            $starSi = $si;
            $ti++;
        } elseif (
            $ti < $tCount
            && ($tokens[$ti]['kind'] === 'any' || $tokens[$ti]['ch'] === $sLow[$si])
        ) {
            $ti++;
            $si++;
        } elseif ($starTi !== -1) {
            $starSi++;
            $si = $starSi;
            $ti = $starTi + 1;
        } else {
            return false;
        }
    }
    while ($ti < $tCount && $tokens[$ti]['kind'] === 'star') {
        $ti++;
    }

    return $ti === $tCount;
}

function qaIsSignedAsciiDigits(string $s): bool
{
    $len = strlen($s);
    if ($len === 0) {
        return false;
    }
    $start = ($s[0] === '+' || $s[0] === '-') ? 1 : 0;
    if ($start >= $len) {
        return false;
    }
    for ($i = $start; $i < $len; $i++) {
        if ($s[$i] < '0' || $s[$i] > '9') {
            return false;
        }
    }

    return true;
}

/**
 * Closure-free helper reading a contiguous span of ASCII digits `[0-9]*`.
 */
function qaReadAsciiDigitsSpan(string $s, int &$idx, int $n): string
{
    $start = $idx;
    while ($idx < $n && $s[$idx] >= '0' && $s[$idx] <= '9') {
        $idx++;
    }

    return substr($s, $start, $idx - $start);
}

function qaExtractLeadingVersionTuple(string $verRaw): string
{
    $len = strlen($verRaw);
    $i = 0;

    $major = qaReadAsciiDigitsSpan($verRaw, $i, $len);
    if ($major === '' || $i >= $len || $verRaw[$i] !== '.') {
        return '0.0.0';
    }
    $i++;
    $minor = qaReadAsciiDigitsSpan($verRaw, $i, $len);
    if ($minor === '') {
        return '0.0.0';
    }
    if ($i < $len && $verRaw[$i] === '.') {
        $j = $i + 1;
        $patch = qaReadAsciiDigitsSpan($verRaw, $j, $len);
        if ($patch !== '') {
            return $major . '.' . $minor . '.' . $patch;
        }
    }

    return $major . '.' . $minor;
}

function qaIsZeroTimeDiff(string $s): bool
{
    $len = strlen($s);
    $pos = ($len > 0 && $s[0] === '-') ? 1 : 0;
    if ($len - $pos < 8 || substr($s, $pos, 8) !== '00:00:00') {
        return false;
    }
    $pos += 8;
    if ($pos === $len) {
        return true;
    }
    if ($s[$pos] !== '.' || $pos + 1 >= $len) {
        return false;
    }
    for ($i = $pos + 1; $i < $len; $i++) {
        if ($s[$i] !== '0') {
            return false;
        }
    }

    return true;
}

/**
 * Parse `--db-names` CLI option value (string or repeated string[]) into a normalized list of schema names.
 *
 * @return list<string>
 */
function parseDbNamesCliOption(mixed $raw): array
{
    $items = [];
    if (is_string($raw)) {
        $items[] = $raw;
    } elseif (is_array($raw)) {
        foreach ($raw as $entry) {
            if (is_string($entry)) {
                $items[] = $entry;
            }
        }
    }

    $result = [];
    $seen = [];
    foreach ($items as $item) {
        foreach (explode(',', $item) as $tok) {
            $trimmed = trim($tok);
            if ($trimmed === '') {
                continue;
            }
            $lower = strtolower($trimmed);
            if (!isset($seen[$lower])) {
                $seen[$lower] = true;
                $result[] = $trimmed;
            }
        }
    }

    return $result;
}

/**
 * Pure evaluator checking whether SHOW GRANTS FOR CURRENT_USER() lines confer the full operational
 * DML/DDL privileges (ALL PRIVILEGES, or SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX)
 * covering the target QA schemas (defaulting to the 5 QA schemas when omitted/empty).
 *
 * @param list<string> $grantLines
 * @param list<string>|null $requiredSchemas
 */
function evaluateDbCreateDropGrants(array $grantLines, ?array $requiredSchemas = null): bool
{
    $effectiveSchemas = normalizeRequiredDbSchemas($requiredSchemas);
    $requiredPrivileges = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER', 'INDEX'];

    $coverage = [];
    foreach ($effectiveSchemas as $schema) {
        $privMap = [];
        foreach ($requiredPrivileges as $rpInit) {
            $privMap[$rpInit] = false;
        }
        $coverage[$schema] = $privMap;
    }

    foreach ($grantLines as $rawLine) {
        $line = trim($rawLine);
        if ($line === '') {
            continue;
        }
        $parsedLine = qaParseGrantOrRevokeLine($line);
        if ($parsedLine === null) {
            continue;
        }
        $isRevoke = $parsedLine['isRevoke'];
        $privSection = qaStripParenthesizedBlocks($parsedLine['privSection']);
        $targetSection = $parsedLine['targetSection'];

        $grantedPrivs = [];
        foreach (explode(',', $privSection) as $rawTok) {
            $trimmedTok = strtoupper(trim($rawTok));
            $tok = qaCollapseAsciiWhitespace($trimmedTok, ' ');
            if ($tok === 'ALL PRIVILEGES' || $tok === 'ALL') {
                foreach ($requiredPrivileges as $rp) {
                    $grantedPrivs[$rp] = true;
                }
            } elseif (in_array($tok, $requiredPrivileges, true)) {
                $grantedPrivs[$tok] = true;
            }
        }
        if ($grantedPrivs === []) {
            continue;
        }

        $parsedTarget = qaParseGrantTargetSpec($targetSection);
        if ($parsedTarget === null) {
            continue;
        }

        $dbPattern = $parsedTarget['db'];
        $tablePart = $parsedTarget['table'];

        if ($tablePart !== '*') {
            continue;
        }

        $matchedSchemas = [];
        if ($dbPattern === '*') {
            $matchedSchemas = $effectiveSchemas;
        } else {
            foreach ($effectiveSchemas as $schema) {
                if (qaMatchSqlLikeAsciiCI($dbPattern, $schema)) {
                    $matchedSchemas[] = $schema;
                }
            }
        }

        foreach ($matchedSchemas as $schema) {
            foreach ($grantedPrivs as $privName => $_) {
                $coverage[$schema][$privName] = !$isRevoke;
            }
        }
    }

    foreach ($effectiveSchemas as $schema) {
        foreach ($requiredPrivileges as $rp) {
            if (!$coverage[$schema][$rp]) {
                return false;
            }
        }
    }

    return true;
}

/**
 * Resolve session transaction isolation from `SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')`.
 * Prefers `transaction_isolation` (MariaDB 11.1+ / MySQL 8.0+) and falls back to `tx_isolation` (MariaDB 10.6-11.0).
 *
 * @param list<array<string, mixed>> $varRows
 */
function resolveDbTransactionIsolation(array $varRows): string
{
    $found = [];
    foreach ($varRows as $varRow) {
        $name = strtolower(trim((string) ($varRow['Variable_name'] ?? '')));
        $val = trim((string) ($varRow['Value'] ?? ''));
        if ($name !== '' && $val !== '') {
            $found[$name] = $val;
        }
    }
    if (isset($found['transaction_isolation'])) {
        return $found['transaction_isolation'];
    }
    if (isset($found['tx_isolation'])) {
        return $found['tx_isolation'];
    }

    return '';
}

/**
 * Pure evaluator for live MariaDB/MySQL requirements (version, charset, UTC timezone,
 * max_allowed_packet >= 16M, InnoDB engine support, compatible sql_mode, and DML/DDL grants).
 * Testable directly without CLI side effects.
 *
 * @param array<string, mixed> $probe
 * @param list<string>|null $requiredSchemas
 * @return array{
 *     dbInfo: array<string, mixed>,
 *     checks: list<array{name: string, category: string, status: string, value: string, required: string, remediation: string}>
 * }
 */
function evaluateLiveDbRequirements(array $probe, string $mariaToolsHint, ?array $requiredSchemas = null): array
{
    $verRaw = (string) ($probe['ver'] ?? '');
    $tz = (string) ($probe['tz'] ?? '');
    $globalTz = (string) ($probe['global_tz'] ?? '');
    $sysTz = (string) ($probe['sys_tz'] ?? '');
    $tzDiff = (string) ($probe['tz_diff'] ?? '');
    $tzOffsetSec = null;
    $tzOffsetInvalid = false;
    if (qaArrayKeyExistsSafe('tz_offset_sec', $probe)) {
        $rawOffset = $probe['tz_offset_sec'];
        if (qaIsIntSafe($rawOffset)) {
            $tzOffsetSec = (int) $rawOffset;
        } elseif (is_string($rawOffset)) {
            $trimmedOffset = trim($rawOffset);
            if ($trimmedOffset !== '') {
                if (qaIsSignedAsciiDigits($trimmedOffset)) {
                    $tzOffsetSec = (int) $trimmedOffset;
                } else {
                    $tzOffsetInvalid = true;
                }
            }
        } elseif ($rawOffset !== null) {
            $tzOffsetInvalid = true;
        }
    }
    $cs = (string) ($probe['cs'] ?? '');
    $col = (string) ($probe['col'] ?? '');
    $maxPacketBytes = qaArrayKeyExistsSafe('max_packet', $probe) && qaIsNumericSafe($probe['max_packet'])
        ? (int) $probe['max_packet']
        : 0;
    $innoDbSupport = strtoupper(trim((string) ($probe['innoDbSupport'] ?? 'MISSING')));
    $defaultStorageEngine = trim((string) ($probe['default_storage_engine'] ?? ''));
    $defaultEngineOk = $defaultStorageEngine === '' || qaStrcasecmpSafe($defaultStorageEngine, 'InnoDB') === 0;
    $innoDbOk = $innoDbSupport === 'DEFAULT' && $defaultEngineOk;

    $txIsolationRaw = trim((string) ($probe['transaction_isolation'] ?? ''));
    $txIsolationNorm = strtoupper(qaCollapseAsciiWhitespace($txIsolationRaw, '-'));
    $txIsolationOk = in_array($txIsolationNorm, ['REPEATABLE-READ', 'READ-COMMITTED'], true);

    $sqlModeRaw = trim((string) ($probe['sql_mode'] ?? ''));
    $sqlModeTokens = [];
    foreach (explode(',', $sqlModeRaw) as $modeTok) {
        $normMode = strtoupper(trim($modeTok));
        if ($normMode !== '') {
            $sqlModeTokens[] = $normMode;
        }
    }
    $badSqlModes = [];
    foreach (['ANSI_QUOTES', 'NO_BACKSLASH_ESCAPES'] as $badCand) {
        if (in_array($badCand, $sqlModeTokens, true)) {
            $badSqlModes[] = $badCand;
        }
    }
    $hasStrictSqlMode = false;
    foreach (['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL'] as $strictCand) {
        if (in_array($strictCand, $sqlModeTokens, true)) {
            $hasStrictSqlMode = true;
            break;
        }
    }
    $sqlModeOk = count($badSqlModes) === 0 && $hasStrictSqlMode;

    $grantLines = [];
    if (qaArrayKeyExistsSafe('grants', $probe) && is_array($probe['grants'])) {
        foreach ($probe['grants'] as $gLine) {
            if (is_string($gLine) && trim($gLine) !== '') {
                $grantLines[] = trim($gLine);
            }
        }
    }

    /** @var array<int|string, mixed>|null $rawRequiredSchemas */
    $rawRequiredSchemas = $requiredSchemas;
    if (
        ($rawRequiredSchemas === null || count($rawRequiredSchemas) === 0)
        && qaArrayKeyExistsSafe('requiredSchemas', $probe)
        && is_array($probe['requiredSchemas'])
    ) {
        $rawRequiredSchemas = $probe['requiredSchemas'];
    }
    $effectiveRequiredSchemas = normalizeRequiredDbSchemas($rawRequiredSchemas);
    $hasCreateDropGrants = evaluateDbCreateDropGrants($grantLines, $effectiveRequiredSchemas);
    $schemaListStr = implode(', ', $effectiveRequiredSchemas);
    $grantTargetParts = [];
    foreach ($effectiveRequiredSchemas as $reqSchemaName) {
        $grantTargetParts[] = "`{$reqSchemaName}`.*";
    }
    $grantTargetsHint = implode(', ', $grantTargetParts);

    $isMariaDb = qaStriposSafe($verRaw, 'mariadb') !== false;
    $verNum = qaExtractLeadingVersionTuple($verRaw);
    $verNumNormalized = count(explode('.', $verNum)) === 2 ? $verNum . '.0' : $verNum;
    $minVer = $isMariaDb ? '10.6.0' : '8.0.0';
    $engine = $isMariaDb ? 'MariaDB' : 'MySQL';
    $verOk = qaCompareVersionTuple($verNumNormalized, $minVer) >= 0;

    $fixedUtcZones = ['UTC', '+00:00', 'ETC/UTC', 'Z'];
    $tzUpper = strtoupper(trim($tz));
    $sysTzUpper = strtoupper(trim($sysTz));
    $zoneIsFixedUtc = in_array($tzUpper, $fixedUtcZones, true)
        || ($tzUpper === 'SYSTEM' && in_array($sysTzUpper, $fixedUtcZones, true));
    $diffTrim = trim($tzDiff);
    $diffIsZero = qaIsZeroTimeDiff($diffTrim);
    $offsetIsZero = !$tzOffsetInvalid
        && ($tzOffsetSec !== null
            ? ($tzOffsetSec === 0 && ($diffTrim === '' || $diffIsZero))
            : $diffIsZero);
    $tzIsUtc = $zoneIsFixedUtc && $offsetIsZero;

    $minMaxPacketBytes = 16 * 1024 * 1024;
    $maxPacketOk = $maxPacketBytes >= $minMaxPacketBytes;
    $csOk = qaStriposSafe($cs, 'utf8mb4') === 0;

    $dbInfo = [
        'engine' => $engine,
        'version' => $verRaw,
        'numericVersion' => $verNum,
        'timeZone' => $tz,
        'globalTimeZone' => $globalTz,
        'systemTimeZone' => $sysTz,
        'timeZoneDiff' => $tzDiff,
        'timeZoneOffsetSeconds' => $tzOffsetSec,
        'timeZoneIsUtc' => $tzIsUtc,
        'characterSetServer' => $cs,
        'collationServer' => $col,
        'maxAllowedPacket' => $maxPacketBytes,
        'innoDbSupport' => $innoDbSupport,
        'defaultStorageEngine' => $defaultStorageEngine,
        'transactionIsolation' => $txIsolationNorm,
        'sqlMode' => $sqlModeRaw,
        'requiredSchemas' => $effectiveRequiredSchemas,
        'hasCreateDropGrants' => $hasCreateDropGrants,
    ];

    $sqlModeRemParts = [];
    if (count($badSqlModes) > 0) {
        $sqlModeRemParts[] = 'Remove ' . implode(', ', $badSqlModes) . ' from MariaDB/MySQL sql_mode (incompatible with EspoCRM SQL quoting/escaping)';
    }
    if (!$hasStrictSqlMode) {
        $sqlModeRemParts[] = 'Enable STRICT_TRANS_TABLES (or STRICT_ALL_TABLES / TRADITIONAL) in MariaDB/MySQL sql_mode so VARCHAR/NOT NULL/range checks fail instead of silently truncating';
    }
    $grantPreview = [];
    $grantLineCount = count($grantLines);
    for ($gi = 0; $gi < $grantLineCount && $gi < 3; $gi++) {
        $grantPreview[] = $grantLines[$gi];
    }
    $checks = [
        [
            'name' => 'Live Database Version',
            'category' => 'database',
            'status' => $verOk ? 'PASS' : 'FAIL',
            'value' => "{$engine} {$verRaw}",
            'required' => 'MariaDB >=10.6.0 or MySQL >=8.0.0',
            'remediation' => $verOk
                ? ''
                : "Upgrade {$engine} to >= {$minVer} (expected MariaDB 10.6+ in {$mariaToolsHint}, or set \$env:ESPO_MARIADB_BIN_DIR / \$env:ESPO_QA_TOOLS_ROOT).",
        ],
        [
            'name' => 'Live Database Charset',
            'category' => 'database',
            'status' => $csOk ? 'PASS' : 'FAIL',
            'value' => "charset={$cs}, collation={$col}",
            'required' => 'utf8mb4',
            'remediation' => $csOk
                ? ''
                : 'Start MariaDB/MySQL with --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci (handled automatically by Start-QaMariaDb when -UseExistingDb is omitted).',
        ],
        [
            'name' => 'Live Database Timezone',
            'category' => 'database',
            'status' => $tzIsUtc ? 'PASS' : 'FAIL',
            'value' => "tz={$tz}, global={$globalTz}, sys={$sysTz}, diff={$tzDiff}",
            'required' => 'Fixed non-DST UTC (+00:00 / UTC / Etc/UTC / Z, or SYSTEM with UTC host; offset 00:00:00)',
            'remediation' => $tzIsUtc
                ? ''
                : 'Start MariaDB/MySQL with --default-time-zone=+00:00 (or SET GLOBAL time_zone = \'+00:00\'), or omit -UseExistingDb so QA scripts manage an isolated UTC MariaDB instance.',
        ],
        [
            'name' => 'Live Database Max Allowed Packet',
            'category' => 'database',
            'status' => $maxPacketOk ? 'PASS' : 'FAIL',
            'value' => function_exists('sprintf')
                ? sprintf('%d bytes (%.1fM)', $maxPacketBytes, $maxPacketBytes / (1024 * 1024))
                : $maxPacketBytes . ' bytes (' . (function_exists('round') ? round($maxPacketBytes / (1024 * 1024), 1) : qaIntDivSafe($maxPacketBytes, 1024 * 1024)) . 'M)',
            'required' => '>=16M (16777216 bytes)',
            'remediation' => $maxPacketOk
                ? ''
                : 'Configure max_allowed_packet >= 16M (QA managed MariaDB uses 64M) in my.ini/my.cnf or omit -UseExistingDb.',
        ],
        [
            'name' => 'Live Database InnoDB Engine',
            'category' => 'database',
            'status' => $innoDbOk ? 'PASS' : 'FAIL',
            'value' => $defaultStorageEngine !== ''
                ? "InnoDB={$innoDbSupport}, default_storage_engine={$defaultStorageEngine}"
                : "InnoDB={$innoDbSupport}",
            'required' => 'DEFAULT (default_storage_engine=InnoDB; EspoCRM Schema\\Builder omits ENGINE=InnoDB)',
            'remediation' => $innoDbOk
                ? ''
                : 'Configure default-storage-engine=InnoDB on MariaDB/MySQL (EspoCRM omits ENGINE=InnoDB on CREATE TABLE so non-default InnoDB silently creates non-transactional tables) or omit -UseExistingDb.',
        ],
        [
            'name' => 'Live Database Transaction Isolation',
            'category' => 'database',
            'status' => $txIsolationOk ? 'PASS' : 'FAIL',
            'value' => $txIsolationNorm !== '' ? $txIsolationNorm : '(empty)',
            'required' => 'REPEATABLE-READ or READ-COMMITTED (recommend REPEATABLE-READ)',
            'remediation' => $txIsolationOk
                ? ''
                : 'Configure transaction-isolation=REPEATABLE-READ (or READ-COMMITTED) on MariaDB/MySQL (SERIALIZABLE causes shared-lock deadlocks and READ-UNCOMMITTED breaks MVCC isolation) or omit -UseExistingDb.',
        ],
        [
            'name' => 'Live Database SQL Mode',
            'category' => 'database',
            'status' => $sqlModeOk ? 'PASS' : 'FAIL',
            'value' => $sqlModeRaw !== '' ? $sqlModeRaw : '(empty)',
            'required' => 'Strict mode (STRICT_TRANS_TABLES, STRICT_ALL_TABLES, or TRADITIONAL) and no ANSI_QUOTES or NO_BACKSLASH_ESCAPES',
            'remediation' => $sqlModeOk
                ? ''
                : implode('; ', $sqlModeRemParts) . ', or omit -UseExistingDb.',
        ],
        [
            'name' => 'Live Database CREATE/DROP Privileges',
            'category' => 'database',
            'status' => $hasCreateDropGrants ? 'PASS' : 'FAIL',
            'value' => $hasCreateDropGrants
                ? 'Verified SELECT/INSERT/UPDATE/DELETE/CREATE/DROP/ALTER/INDEX on [' . $schemaListStr . '] (' . count($grantLines) . ' grant row(s))'
                : (count($grantLines) === 0
                    ? "No grant rows returned from SHOW GRANTS FOR CURRENT_USER() (required: {$schemaListStr})"
                    : "Missing required DML/DDL privileges (SELECT/INSERT/UPDATE/DELETE/CREATE/DROP/ALTER/INDEX) on [{$schemaListStr}]: " . implode(' | ', $grantPreview)),
            'required' => "ALL PRIVILEGES (or SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX) covering {$schemaListStr}",
            'remediation' => $hasCreateDropGrants
                ? ''
                : "Grant ALL PRIVILEGES (or SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX) on *.* or target schema(s) ({$grantTargetsHint}), or omit -UseExistingDb.",
        ],
    ];

    return [
        'dbInfo' => $dbInfo,
        'checks' => $checks,
    ];
}

/**
 * Helper for inherited max_input_time evaluation (named function so check-env.php runs cleanly
 * even under disable_classes=Closure).
 *
 * @param ?array{name: string, category: string, status: string, value: string, required: string, remediation: string} $fallbackExecCheck
 * @return array{name: string, category: string, status: string, value: string, required: string, remediation: string}
 */
function qaBuildInheritedInputTimeoutResult(
    string $prefix,
    string $name,
    int $minSeconds,
    string $iniLabel,
    string $requiredLabel,
    ?array $fallbackExecCheck,
): array {
    $execOk = is_array($fallbackExecCheck) && ($fallbackExecCheck['status'] ?? '') === 'PASS';
    $execVal = is_array($fallbackExecCheck) && is_string($fallbackExecCheck['value'] ?? null) && $fallbackExecCheck['value'] !== ''
        ? $fallbackExecCheck['value']
        : '30s default';

    return [
        'name' => $name,
        'category' => 'php-ini',
        'status' => $execOk ? 'PASS' : 'WARN',
        'value' => "{$prefix} (inherits max_execution_time={$execVal})",
        'required' => $requiredLabel,
        'remediation' => $execOk
            ? ''
            : "Set max_execution_time = {$minSeconds} (or 0 for unlimited) or explicitly set max_input_time = {$minSeconds} (or 0 for unlimited) in {$iniLabel}.",
    ];
}

/**
 * Pure evaluator for php.ini web/built-in server timeout directives
 * (`max_execution_time`, `max_input_time`) read via `get_cfg_var()`, since PHP CLI
 * overrides `ini_get('max_execution_time')` to `'0'` and `ini_get('max_input_time')` to `'-1'`.
 *
 * @param ?array{name: string, category: string, status: string, value: string, required: string, remediation: string} $fallbackExecCheck
 * @return array{name: string, category: string, status: string, value: string, required: string, remediation: string}
 */
function evaluatePhpWebTimeoutIni(
    string|false $rawValue,
    string $name,
    int $minSeconds,
    string $iniLabel,
    bool $unsetIsWarning = true,
    ?array $fallbackExecCheck = null,
): array {
    $isInputTime = qaStrContainsSafe($name, 'max_input_time');
    $directive = $isInputTime ? 'max_input_time' : 'max_execution_time';
    $requiredLabel = $isInputTime ? "0, -1 (with max_execution_time>={$minSeconds}/0), or >={$minSeconds}" : "0 or >={$minSeconds}";

    if ($rawValue === false) {
        if ($isInputTime) {
            return qaBuildInheritedInputTimeoutResult('(unset in php.ini; -1)', $name, $minSeconds, $iniLabel, $requiredLabel, $fallbackExecCheck);
        }

        $status = $unsetIsWarning ? 'WARN' : 'PASS';
        $defaultLabel = $unsetIsWarning ? '30s web default' : '0 (unlimited default)';

        return [
            'name' => $name,
            'category' => 'php-ini',
            'status' => $status,
            'value' => "(unset in php.ini; {$defaultLabel})",
            'required' => $requiredLabel,
            'remediation' => $status === 'PASS'
                ? ''
                : "Set {$directive} = {$minSeconds} (or 0 for unlimited) in {$iniLabel}.",
        ];
    }

    $trimmed = trim($rawValue);
    $sec = qaParseIniSignedInt($trimmed);
    if ($sec === null) {
        return [
            'name' => $name,
            'category' => 'php-ini',
            'status' => 'WARN',
            'value' => $trimmed !== '' ? "{$trimmed} (invalid)" : '(empty)',
            'required' => $requiredLabel,
            'remediation' => "Set {$directive} = {$minSeconds} (or 0 for unlimited) in {$iniLabel}.",
        ];
    }

    if ($isInputTime && $sec === -1) {
        return qaBuildInheritedInputTimeoutResult('-1', $name, $minSeconds, $iniLabel, $requiredLabel, $fallbackExecCheck);
    }

    if ($sec < 0) {
        return [
            'name' => $name,
            'category' => 'php-ini',
            'status' => 'WARN',
            'value' => "{$trimmed} (invalid)",
            'required' => $requiredLabel,
            'remediation' => "Set {$directive} = {$minSeconds} (or 0 for unlimited) in {$iniLabel}.",
        ];
    }

    $isUnlimited = ($sec === 0);
    $ok = $isUnlimited || ($sec >= $minSeconds);

    return [
        'name' => $name,
        'category' => 'php-ini',
        'status' => $ok ? 'PASS' : 'WARN',
        'value' => $isUnlimited ? "{$trimmed} (unlimited)" : "{$trimmed}s",
        'required' => $requiredLabel,
        'remediation' => $ok ? '' : "Set {$directive} = {$minSeconds} (or 0 for unlimited) in {$iniLabel}.",
    ];
}

function qaParseBoolIni(string|false $raw): bool
{
    if (function_exists('filter_var')) {
        return filter_var($raw, FILTER_VALIDATE_BOOL);
    }
    if ($raw === false) {
        return false;
    }

    return in_array(strtolower(trim($raw)), ['1', 'true', 'on', 'yes'], true);
}

function qaIsAsciiDigits(string $s): bool
{
    $len = strlen($s);
    if ($len === 0) {
        return false;
    }
    for ($i = 0; $i < $len; $i++) {
        $ch = $s[$i];
        if ($ch < '0' || $ch > '9') {
            return false;
        }
    }

    return true;
}

/**
 * Byte-value lookup safe even when `ord` is in `disable_functions` (zero closures).
 */
function qaOrdSafe(string $ch): int
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('ord')) {
        return ord($ch);
    }
    if ($ch === '') {
        return 0;
    }
    static $byteTable = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
        . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F"
        . "\x20\x21\x22\x23\x24\x25\x26\x27\x28\x29\x2A\x2B\x2C\x2D\x2E\x2F"
        . "\x30\x31\x32\x33\x34\x35\x36\x37\x38\x39\x3A\x3B\x3C\x3D\x3E\x3F"
        . "\x40\x41\x42\x43\x44\x45\x46\x47\x48\x49\x4A\x4B\x4C\x4D\x4E\x4F"
        . "\x50\x51\x52\x53\x54\x55\x56\x57\x58\x59\x5A\x5B\x5C\x5D\x5E\x5F"
        . "\x60\x61\x62\x63\x64\x65\x66\x67\x68\x69\x6A\x6B\x6C\x6D\x6E\x6F"
        . "\x70\x71\x72\x73\x74\x75\x76\x77\x78\x79\x7A\x7B\x7C\x7D\x7E\x7F"
        . "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8A\x8B\x8C\x8D\x8E\x8F"
        . "\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9A\x9B\x9C\x9D\x9E\x9F"
        . "\xA0\xA1\xA2\xA3\xA4\xA5\xA6\xA7\xA8\xA9\xAA\xAB\xAC\xAD\xAE\xAF"
        . "\xB0\xB1\xB2\xB3\xB4\xB5\xB6\xB7\xB8\xB9\xBA\xBB\xBC\xBD\xBE\xBF"
        . "\xC0\xC1\xC2\xC3\xC4\xC5\xC6\xC7\xC8\xC9\xCA\xCB\xCC\xCD\xCE\xCF"
        . "\xD0\xD1\xD2\xD3\xD4\xD5\xD6\xD7\xD8\xD9\xDA\xDB\xDC\xDD\xDE\xDF"
        . "\xE0\xE1\xE2\xE3\xE4\xE5\xE6\xE7\xE8\xE9\xEA\xEB\xEC\xED\xEE\xEF"
        . "\xF0\xF1\xF2\xF3\xF4\xF5\xF6\xF7\xF8\xF9\xFA\xFB\xFC\xFD\xFE\xFF";
    $b = $ch[0];
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('strpos')) {
        $pos = strpos($byteTable, $b);

        return $pos !== false ? $pos : 0;
    }
    for ($bi = 0; $bi < 256; $bi++) {
        if ($byteTable[$bi] === $b) {
            return $bi;
        }
    }

    return 0;
}

/**
 * Exact non-negative integer division safe even when `intdiv` is in `disable_functions`
 * (uses bit-shift long division so 64-bit PHP_INT_MAX boundaries never suffer float rounding).
 */
function qaIntDivSafe(int $dividend, int $divisor): int
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('intdiv')) {
        return intdiv($dividend, $divisor);
    }
    if ($divisor <= 0 || $dividend < 0) {
        return (int) (($dividend - ($dividend % $divisor)) / $divisor);
    }
    $quotient = 0;
    $remainder = $dividend;
    while ($remainder >= $divisor) {
        $shifted = $divisor;
        $multiple = 1;
        while ($shifted <= ($remainder >> 1)) {
            $shifted <<= 1;
            $multiple <<= 1;
        }
        $remainder -= $shifted;
        $quotient += $multiple;
    }

    return $quotient;
}

/**
 * Parse an unsigned decimal, hex (0x), octal (0o), or binary (0b) ASCII integer safely
 * without float overflow (returns null on invalid digits or overflow beyond PHP_INT_MAX).
 */
function qaParseIniUnsignedInt(string $raw): ?int
{
    $len = strlen($raw);
    if ($len === 0) {
        return null;
    }
    $base = 10;
    $start = 0;
    if ($len >= 2 && $raw[0] === '0') {
        $prefix = $raw[1];
        if ($prefix === 'x' || $prefix === 'X') {
            $base = 16;
            $start = 2;
        } elseif ($prefix === 'o' || $prefix === 'O') {
            $base = 8;
            $start = 2;
        } elseif ($prefix === 'b' || $prefix === 'B') {
            $base = 2;
            $start = 2;
        } else {
            $base = 8;
            $start = 1;
        }
    }
    if ($start >= $len) {
        return null;
    }
    $value = 0;
    for ($i = $start; $i < $len; $i++) {
        $ch = $raw[$i];
        $digit = -1;
        if ($ch >= '0' && $ch <= '9') {
            $digit = qaOrdSafe($ch) - 48;
        } elseif ($ch >= 'a' && $ch <= 'f') {
            $digit = qaOrdSafe($ch) - 87;
        } elseif ($ch >= 'A' && $ch <= 'F') {
            $digit = qaOrdSafe($ch) - 55;
        }
        if ($digit < 0 || $digit >= $base) {
            return null;
        }
        if ($value > qaIntDivSafe(PHP_INT_MAX - $digit, $base)) {
            return null;
        }
        $value = $value * $base + $digit;
    }

    return $value;
}

/**
 * Parse a signed INI integer (supporting decimal, PHP 8.2+ 0x/0o/0b/leading-zero octal,
 * and PHP 8.4 OnUpdateLong K/M/G shorthand quantities) safely.
 */
function qaParseIniSignedInt(string $raw): ?int
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return null;
    }
    $neg = false;
    $body = $trimmed;
    if ($trimmed[0] === '-' || $trimmed[0] === '+') {
        $neg = ($trimmed[0] === '-');
        $body = substr($trimmed, 1);
    }
    if ($body === '') {
        return null;
    }
    $mult = 1;
    $lastCh = $body[strlen($body) - 1];
    if ($lastCh === 'k' || $lastCh === 'K') {
        $mult = 1024;
        $body = rtrim(substr($body, 0, -1));
    } elseif ($lastCh === 'm' || $lastCh === 'M') {
        $mult = 1024 * 1024;
        $body = rtrim(substr($body, 0, -1));
    } elseif ($lastCh === 'g' || $lastCh === 'G') {
        $mult = 1024 * 1024 * 1024;
        $body = rtrim(substr($body, 0, -1));
    }
    $unsigned = qaParseIniUnsignedInt($body);
    if ($unsigned === null) {
        if (!$neg || $mult !== 1) {
            return null;
        }
        $bLen = strlen($body);
        if ($bLen === 0) {
            return null;
        }
        $base = 10;
        $start = 0;
        if ($bLen >= 2 && $body[0] === '0') {
            $prefix = $body[1];
            if ($prefix === 'x' || $prefix === 'X') {
                $base = 16;
                $start = 2;
            } elseif ($prefix === 'o' || $prefix === 'O') {
                $base = 8;
                $start = 2;
            } elseif ($prefix === 'b' || $prefix === 'B') {
                $base = 2;
                $start = 2;
            } else {
                $base = 8;
                $start = 1;
            }
        }
        if ($start >= $bLen) {
            return null;
        }
        $maxQ = qaIntDivSafe(PHP_INT_MAX, $base);
        $maxR = PHP_INT_MAX % $base;
        $carryMin = ($maxR + 1 === $base);
        $val = 0;
        for ($i = $start; $i < $bLen; $i++) {
            $ch = $body[$i];
            $digit = -1;
            if ($ch >= '0' && $ch <= '9') {
                $digit = qaOrdSafe($ch) - 48;
            } elseif ($ch >= 'a' && $ch <= 'f') {
                $digit = qaOrdSafe($ch) - 87;
            } elseif ($ch >= 'A' && $ch <= 'F') {
                $digit = qaOrdSafe($ch) - 55;
            }
            if ($digit < 0 || $digit >= $base) {
                return null;
            }
            if ($i === $bLen - 1) {
                if ($carryMin) {
                    return ($val === $maxQ + 1 && $digit === 0) ? PHP_INT_MIN : null;
                }

                return ($val === $maxQ && $digit === $maxR + 1) ? PHP_INT_MIN : null;
            }
            if ($val > qaIntDivSafe(PHP_INT_MAX - $digit, $base)) {
                return null;
            }
            $val = $val * $base + $digit;
        }

        return null;
    }
    if ($mult > 1) {
        $maxQ = qaIntDivSafe(PHP_INT_MAX, $mult);
        if ($neg && $unsigned === $maxQ + 1) {
            return PHP_INT_MIN;
        }
        if ($unsigned > $maxQ) {
            return null;
        }
        $unsigned *= $mult;
    }

    return $neg ? -$unsigned : $unsigned;
}

function qaIsClassDisabledInIni(string $className): bool
{
    $raw = qaIniGetSafe('disable_classes');
    if (!is_string($raw) || trim($raw) === '') {
        return false;
    }
    $needle = strtolower(ltrim(trim($className), '\\'));
    if ($needle === '') {
        return false;
    }
    foreach (explode(',', $raw) as $entry) {
        if (strtolower(ltrim(trim($entry), '\\')) === $needle) {
            return true;
        }
    }

    return false;
}

function qaPregQuoteSafe(string $str, string $delimiter = '/'): string
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('preg_quote')) {
        return preg_quote($str, $delimiter);
    }
    $special = '.\\+*?[^]$(){}=!<>|:-#';
    if ($delimiter !== '' && !qaStrContainsSafe($special, $delimiter)) {
        $special .= $delimiter;
    }
    $out = '';
    $len = strlen($str);
    for ($i = 0; $i < $len; $i++) {
        $ch = $str[$i];
        if (qaStrContainsSafe($special, $ch)) {
            $out .= '\\' . $ch;
        } else {
            $out .= $ch;
        }
    }

    return $out;
}

function qaFindSubstringOffset(string $haystack, string $needle, int $offset = 0): int|false
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('strpos')) {
        return strpos($haystack, $needle, $offset);
    }
    $hLen = strlen($haystack);
    $nLen = strlen($needle);
    if ($nLen === 0) {
        return $offset <= $hLen ? $offset : false;
    }
    $limit = $hLen - $nLen;
    for ($i = $offset; $i <= $limit; $i++) {
        if (substr($haystack, $i, $nLen) === $needle) {
            return $i;
        }
    }

    return false;
}

function qaStrStartsWithSafe(string $haystack, string $needle): bool
{
    $nLen = strlen($needle);
    if ($nLen === 0) {
        return true;
    }

    return strlen($haystack) >= $nLen && substr($haystack, 0, $nLen) === $needle;
}

function qaStrContainsSafe(string $haystack, string $needle): bool
{
    return qaFindSubstringOffset($haystack, $needle) !== false;
}

function qaStrrposSafe(string $haystack, string $needle): int|false
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('strrpos')) {
        return strrpos($haystack, $needle);
    }
    $hLen = strlen($haystack);
    $nLen = strlen($needle);
    if ($nLen === 0) {
        return $hLen;
    }
    if ($nLen > $hLen) {
        return false;
    }
    for ($i = $hLen - $nLen; $i >= 0; $i--) {
        if (substr($haystack, $i, $nLen) === $needle) {
            return $i;
        }
    }

    return false;
}

function qaStriposSafe(string $haystack, string $needle): int|false
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('stripos')) {
        return stripos($haystack, $needle);
    }

    return qaFindSubstringOffset(strtolower($haystack), strtolower($needle));
}

function qaStrcasecmpSafe(string $a, string $b): int
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('strcasecmp')) {
        return strcasecmp($a, $b);
    }
    $la = strtolower($a);
    $lb = strtolower($b);
    if ($la === $lb) {
        return 0;
    }
    $aLen = strlen($la);
    $bLen = strlen($lb);
    $minLen = $aLen < $bLen ? $aLen : $bLen;
    for ($i = 0; $i < $minLen; $i++) {
        $ba = qaOrdSafe($la[$i]);
        $bb = qaOrdSafe($lb[$i]);
        if ($ba !== $bb) {
            return $ba <=> $bb;
        }
    }

    return $aLen <=> $bLen;
}

function qaCountSubstringOccurrences(string $haystack, string $needle): int
{
    $needleLen = strlen($needle);
    if ($needleLen === 0) {
        return 0;
    }
    $count = 0;
    $cursor = 0;
    while (true) {
        $pos = qaFindSubstringOffset($haystack, $needle, $cursor);
        if ($pos === false) {
            break;
        }
        $count++;
        $cursor = $pos + $needleLen;
    }

    return $count;
}

/**
 * Extract all complete X.509 PEM certificate blocks without PCRE backtracking
 * so low pcre.backtrack_limit cannot misdiagnose a healthy CA bundle as corrupt.
 *
 * @return list<string>
 */
function qaExtractPemCertBlocks(string $raw): array
{
    $beginMarker = '-----BEGIN CERTIFICATE-----';
    $endMarker = '-----END CERTIFICATE-----';
    $beginLen = strlen($beginMarker);
    $endLen = strlen($endMarker);
    $blocks = [];
    $cursor = 0;
    while (true) {
        $start = qaFindSubstringOffset($raw, $beginMarker, $cursor);
        if ($start === false) {
            break;
        }
        $end = qaFindSubstringOffset($raw, $endMarker, $start + $beginLen);
        if ($end === false) {
            break;
        }
        $blockLen = ($end + $endLen) - $start;
        if ($blockLen > ($beginLen + $endLen)) {
            $blocks[] = substr($raw, $start, $blockLen);
        }
        $cursor = $end + $endLen;
    }

    return $blocks;
}

function qaIsSignedIntString(string $trimmed): bool
{
    return qaParseIniSignedInt($trimmed) !== null;
}

function qaNormalizePathForCompare(string $p): string
{
    $p = str_replace('\\', '/', $p);
    $isDrivePath = strlen($p) >= 2
        && (($p[0] >= 'A' && $p[0] <= 'Z') || ($p[0] >= 'a' && $p[0] <= 'z'))
        && $p[1] === ':';
    if (!qaStrStartsWithSafe($p, '/') && !$isDrivePath && function_exists('getcwd')) {
        $cwd = getcwd();
        if (is_string($cwd)) {
            $p = rtrim(str_replace('\\', '/', $cwd), '/') . '/' . $p;
            $isDrivePath = strlen($p) >= 2
                && (($p[0] >= 'A' && $p[0] <= 'Z') || ($p[0] >= 'a' && $p[0] <= 'z'))
                && $p[1] === ':';
        }
    }
    $prefix = '';
    $rest = $p;
    if ($isDrivePath) {
        $prefix = substr($p, 0, 2) . '/';
        $rest = ltrim(substr($p, 2), '/');
    } elseif (qaStrStartsWithSafe($p, '/')) {
        $prefix = '/';
        $rest = ltrim($p, '/');
    }
    $segs = [];
    $segCount = 0;
    foreach (explode('/', $rest) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            if ($segCount > 0) {
                unset($segs[--$segCount]);
            }
            continue;
        }
        $segs[$segCount++] = $seg;
    }
    $normalized = $prefix . implode('/', $segs);

    return PHP_OS_FAMILY === 'Windows' ? strtolower($normalized) : $normalized;
}

function qaResolvePathSafe(string $p): string|false
{
    return function_exists('realpath') ? realpath($p) : $p;
}

function qaIsDirSafe(string $path): bool
{
    return function_exists('is_dir') && @is_dir($path);
}

function qaGetenvSafe(string $name): string|false
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    return function_exists('getenv') ? getenv($name) : false;
}

function qaStrictAcceptInt(int $v): string
{
    return (string) $v;
}

function qaStrictAcceptFloat(float $v): string
{
    $str = (string) $v;
    /** @phpstan-ignore identical.alwaysFalse */
    if ($str === 'NAN') {
        return 'null';
    }
    if ($v === INF || $v === -INF) {
        return 'null';
    }

    return $str;
}

function qaStrictAcceptObject(object $v): bool
{
    unset($v);

    return true;
}

/**
 * @phpstan-assert-if-true resource $v
 */
function qaIsResourceSafe(mixed $v): bool
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('is_resource')) {
        return is_resource($v);
    }
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('gettype')) {
        return gettype($v) === 'resource';
    }
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('get_debug_type')) {
        $dt = get_debug_type($v);
        return qaStrStartsWithSafe($dt, 'resource (') && $dt !== 'resource (closed)';
    }
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('get_resource_type')) {
        try {
            /** @phpstan-ignore argument.type */
            return get_resource_type($v) !== 'Unknown';
        } catch (TypeError) {
            return false;
        }
    }
    if ($v === null || $v === true || $v === false || is_string($v) || is_array($v)) {
        return false;
    }
    try {
        /** @phpstan-ignore argument.type */
        qaStrictAcceptFloat($v);
        return false;
    } catch (TypeError) {
        // Not int or float.
    }
    try {
        /** @phpstan-ignore argument.type */
        return !qaStrictAcceptObject($v);
    } catch (TypeError) {
        // Remaining PHP runtime value is a resource.
    }
    return true;
}

function qaIsIntSafe(mixed $v): bool
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('is_int')) {
        return is_int($v);
    }
    try {
        /** @phpstan-ignore argument.type */
        qaStrictAcceptInt($v);
        return true;
    } catch (TypeError) {
        return false;
    }
}

function qaIsNumericSafe(mixed $v): bool
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('is_numeric')) {
        return is_numeric($v);
    }
    if (!is_string($v)) {
        if ($v === null || $v === true || $v === false || is_array($v)) {
            return false;
        }
        try {
            /** @phpstan-ignore argument.type */
            qaStrictAcceptFloat($v);
            return true;
        } catch (TypeError) {
            return false;
        }
    }
    $trimmed = trim($v, " \t\n\r\v\f");
    if ($trimmed === '') {
        return false;
    }
    if (qaIsSignedAsciiDigits($trimmed)) {
        return true;
    }
    // Pure-PHP ASCII decimal/scientific grammar: [+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)? (zero preg_match dependency).
    $len = strlen($trimmed);
    $idx = 0;
    if ($trimmed[$idx] === '+' || $trimmed[$idx] === '-') {
        $idx++;
        if ($idx >= $len) {
            return false;
        }
    }
    $intDigits = 0;
    while ($idx < $len && $trimmed[$idx] >= '0' && $trimmed[$idx] <= '9') {
        $intDigits++;
        $idx++;
    }
    $fracDigits = 0;
    if ($idx < $len && $trimmed[$idx] === '.') {
        $idx++;
        while ($idx < $len && $trimmed[$idx] >= '0' && $trimmed[$idx] <= '9') {
            $fracDigits++;
            $idx++;
        }
    }
    if ($intDigits === 0 && $fracDigits === 0) {
        return false;
    }
    if ($idx < $len && ($trimmed[$idx] === 'e' || $trimmed[$idx] === 'E')) {
        $idx++;
        if ($idx < $len && ($trimmed[$idx] === '+' || $trimmed[$idx] === '-')) {
            $idx++;
        }
        $expDigits = 0;
        while ($idx < $len && $trimmed[$idx] >= '0' && $trimmed[$idx] <= '9') {
            $expDigits++;
            $idx++;
        }
        if ($expDigits === 0) {
            return false;
        }
    }
    return $idx === $len;
}

function qaDirnameSafe(string $path, int $levels = 1): string
{
    $safeLevels = $levels > 1 ? $levels : 1;
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('dirname')) {
        return dirname($path, $safeLevels);
    }
    $cur = $path;
    for ($i = 0; $i < $safeLevels; $i++) {
        $trimmed = rtrim($cur, '/\\');
        if ($trimmed === '') {
            return qaStrStartsWithSafe($cur, '\\') ? '\\' : '/';
        }
        $posFwd = qaStrrposSafe($trimmed, '/');
        $posBwd = qaStrrposSafe($trimmed, '\\');
        $pos = ($posFwd === false) ? $posBwd : (($posBwd === false) ? $posFwd : ($posFwd >= $posBwd ? $posFwd : $posBwd));
        if ($pos === false) {
            return '.';
        }
        if ($pos === 0) {
            $cur = $trimmed[0];
        } elseif ($pos === 2 && strlen($trimmed) >= 3 && $trimmed[1] === ':') {
            $cur = substr($trimmed, 0, 3);
        } else {
            $cur = substr($trimmed, 0, $pos);
        }
    }

    return $cur;
}

function qaCompareVersionTuple(string $a, string $b): int
{
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('version_compare')) {
        return version_compare($a, $b);
    }
    $pa = explode('.', $a);
    $pb = explode('.', $b);
    $countA = count($pa);
    $countB = count($pb);
    $max = $countA >= $countB ? $countA : $countB;
    if ($max < 3) {
        $max = 3;
    }
    for ($i = 0; $i < $max; $i++) {
        $va = isset($pa[$i]) ? (int) $pa[$i] : 0;
        $vb = isset($pb[$i]) ? (int) $pb[$i] : 0;
        if ($va !== $vb) {
            return $va <=> $vb;
        }
    }

    return 0;
}

if (function_exists('defined')) {
    if (
        defined('QA_CHECK_ENV_LIB_ONLY')
        /** @phpstan-ignore constant.notFound */
        && QA_CHECK_ENV_LIB_ONLY === true
    ) {
        return;
    }
} else {
    try {
        /** @phpstan-ignore constant.notFound */
        if (QA_CHECK_ENV_LIB_ONLY === true) {
            return;
        }
    /** @phpstan-ignore catch.neverThrown */
    } catch (\Error) {
        // Constant not defined when invoked directly as CLI with defined() disabled.
    }
}

$thisFileNorm = qaNormalizePathForCompare(__FILE__);
$includedFiles = function_exists('get_included_files') ? get_included_files() : [];
$scriptFilename = isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])
    ? $_SERVER['SCRIPT_FILENAME']
    : null;
$isDirectCliExecution = ($scriptFilename !== null && (qaResolvePathSafe($scriptFilename) === __FILE__ || qaNormalizePathForCompare($scriptFilename) === $thisFileNorm))
    || ($scriptFilename === null && isset($includedFiles[0]) && (qaResolvePathSafe($includedFiles[0]) === __FILE__ || qaNormalizePathForCompare($includedFiles[0]) === $thisFileNorm))
    || ($scriptFilename === null && !function_exists('get_included_files') && PHP_SAPI === 'cli');
if (!$isDirectCliExecution) {
    return;
}

$cliArgs = isset($argv) ? $argv : [];
$knownBoolOpts = ['check-live-db', 'no-db-password', 'json'];
$knownValueOpts = ['db-host', 'db-port', 'db-user', 'db-password', 'db-names', 'tools-root'];
$nonEmptyValueOpts = ['db-host', 'db-port', 'db-user', 'db-names', 'tools-root'];
$cliArgIssues = [];
$seenSingleOpts = [];
$explicitEmptyDbPassword = false;
$parsedFallbackOptions = [];

for ($ai = 1, $ac = count($cliArgs); $ai < $ac; $ai++) {
    $arg = (string) $cliArgs[$ai];
    if ($arg === '--') {
        for ($pi = $ai + 1; $pi < $ac; $pi++) {
            $posArg = (string) $cliArgs[$pi];
            $cliArgIssues[] = "Unexpected positional argument '{$posArg}' is not allowed.";
        }
        break;
    }
    if (!qaStrStartsWithSafe($arg, '-')) {
        $cliArgIssues[] = "Unexpected positional argument '{$arg}' is not allowed.";
        continue;
    }
    if (!qaStrStartsWithSafe($arg, '--') || $arg === '-') {
        $cliArgIssues[] = "Unknown option '{$arg}' is not allowed.";
        continue;
    }
    $eqPos = qaFindSubstringOffset($arg, '=');
    $optName = $eqPos !== false ? substr($arg, 2, $eqPos - 2) : substr($arg, 2);
    if (in_array($optName, $knownBoolOpts, true)) {
        if ($eqPos !== false) {
            $cliArgIssues[] = "Option --{$optName} does not take a value.";
            continue;
        }
        if (isset($seenSingleOpts[$optName])) {
            $cliArgIssues[] = "Duplicate --{$optName} option is not allowed.";
        } else {
            $seenSingleOpts[$optName] = true;
            $parsedFallbackOptions[$optName] = false;
        }
        continue;
    }
    if (in_array($optName, $knownValueOpts, true)) {
        if ($eqPos !== false) {
            $optVal = substr($arg, $eqPos + 1);
        } elseif (($ai + 1) < $ac) {
            $nextArg = (string) $cliArgs[$ai + 1];
            $nextIsUnexpectedFlag = $optName === 'db-password'
                ? qaCheckEnvIsKnownLongOptToken($nextArg, $knownBoolOpts, $knownValueOpts)
                : qaStrStartsWithSafe($nextArg, '--');
            if ($nextIsUnexpectedFlag) {
                $cliArgIssues[] = "Missing value for --{$optName} option.";
                continue;
            }
            $optVal = $nextArg;
            $ai++;
        } else {
            $cliArgIssues[] = "Missing value for --{$optName} option.";
            continue;
        }
        if ($optName !== 'db-names') {
            if (isset($seenSingleOpts[$optName])) {
                $cliArgIssues[] = "Duplicate --{$optName} option is not allowed.";
                continue;
            }
            $seenSingleOpts[$optName] = true;
        }
        if ($optVal === '') {
            if ($optName === 'db-password') {
                $explicitEmptyDbPassword = true;
                $parsedFallbackOptions['db-password'] = '';
            } elseif (in_array($optName, $nonEmptyValueOpts, true)) {
                $cliArgIssues[] = "Invalid --{$optName} value: must not be empty.";
            }
            continue;
        }
        if ($optName !== 'db-password' && in_array($optName, $nonEmptyValueOpts, true) && trim($optVal) === '') {
            $cliArgIssues[] = "Invalid --{$optName} value: must not be empty or whitespace-only.";
            continue;
        }
        if ($optName === 'db-host') {
            if (!qaIsSafeDbHost($optVal)) {
                $cliArgIssues[] = "Invalid --db-host value '{$optVal}': must be a valid RFC 1123 hostname, IPv4, or IPv6 address (without port).";
                continue;
            }
        }
        if ($optName === 'db-names') {
            if (qaStrContainsSafe($optVal, "\r") || qaStrContainsSafe($optVal, "\n")) {
                $cliArgIssues[] = 'Invalid --db-names value: schema names must match [A-Za-z0-9_]+ without newlines.';
                continue;
            }
            $invalidSchemaFound = false;
            foreach (explode(',', $optVal) as $rawTok) {
                $tok = trim($rawTok, " \t");
                if ($tok === '') {
                    continue;
                }
                if (!qaIsSafeDbName($tok)) {
                    $invalidSchemaFound = true;
                    break;
                }
            }
            if ($invalidSchemaFound) {
                $cliArgIssues[] = 'Invalid --db-names value: schema names must match [A-Za-z0-9_]+.';
                continue;
            }
            if (parseDbNamesCliOption($optVal) === []) {
                $cliArgIssues[] = 'Invalid --db-names value: must contain at least one non-empty schema name.';
                continue;
            }
        }
        if ($optName === 'db-names') {
            if (!qaArrayKeyExistsSafe('db-names', $parsedFallbackOptions)) {
                $parsedFallbackOptions['db-names'] = $optVal;
            } elseif (is_array($parsedFallbackOptions['db-names'])) {
                $parsedFallbackOptions['db-names'][] = $optVal;
            } else {
                $parsedFallbackOptions['db-names'] = [$parsedFallbackOptions['db-names'], $optVal];
            }
        } else {
            $parsedFallbackOptions[$optName] = $optVal;
        }
        continue;
    }
    $cliArgIssues[] = "Unknown option '{$arg}' is not allowed.";
}

if (count($cliArgIssues) === 0 && function_exists('getopt')) {
    $rawOptions = getopt('', [
        'check-live-db',
        'no-db-password',
        'json',
        'db-host:',
        'db-port:',
        'db-user:',
        'db-password:',
        'db-names:',
        'tools-root:',
    ]);
    $options = is_array($rawOptions) ? $rawOptions : [];
} else {
    $options = $parsedFallbackOptions;
}

$checkLiveDb = qaArrayKeyExistsSafe('check-live-db', $options);
$dbHost = isset($options['db-host']) && is_string($options['db-host']) ? $options['db-host'] : '127.0.0.1';
$dbPort = 3307;
if (isset($options['db-port']) && is_string($options['db-port']) && $options['db-port'] !== '') {
    $rawDbPort = trim($options['db-port']);
    if (!qaIsAsciiDigits($rawDbPort) || (int) $rawDbPort < 1 || (int) $rawDbPort > 65535) {
        $cliArgIssues[] = "Invalid --db-port value '{$options['db-port']}': must be an integer between 1 and 65535.";
    } else {
        $dbPort = (int) $rawDbPort;
    }
}
$dbUser = isset($options['db-user']) && is_string($options['db-user']) ? $options['db-user'] : 'root';
$cliDbNames = qaArrayKeyExistsSafe('db-names', $options) ? parseDbNamesCliOption($options['db-names']) : [];
$effectiveCliSchemas = count($cliDbNames) > 0 ? $cliDbNames : null;

$toolsRoot = '';
$envToolsRoot = qaGetenvSafe('ESPO_QA_TOOLS_ROOT');
if (isset($options['tools-root']) && is_string($options['tools-root']) && trim($options['tools-root']) !== '') {
    $toolsRoot = rtrim(trim($options['tools-root']), "\\/");
} elseif ($envToolsRoot !== false && trim($envToolsRoot) !== '') {
    $toolsRoot = rtrim(trim($envToolsRoot), "\\/");
} elseif (qaIsDirSafe('D:\\learn-data')) {
    $toolsRoot = 'D:\\learn-data\\tools';
} else {
    $toolsRoot = qaDirnameSafe(__DIR__, 2) . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . '.qa-local' . DIRECTORY_SEPARATOR . 'tools';
}
$phpToolsHint = $toolsRoot . DIRECTORY_SEPARATOR . 'php';
$mariaToolsHint = $toolsRoot . DIRECTORY_SEPARATOR . 'mariadb';
$envTmpRoot = qaGetenvSafe('ESPO_QA_TMP_ROOT');
if ($envTmpRoot !== false && trim($envTmpRoot) !== '') {
    $tmpRootHint = str_replace('\\', '/', rtrim(trim($envTmpRoot), "\\/"));
} elseif (qaIsDirSafe('D:\\learn-data')) {
    $tmpRootHint = 'D:/learn-data/.tmp';
} else {
    $tmpRootHint = str_replace('\\', '/', qaDirnameSafe(__DIR__, 2) . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . '.qa-local' . DIRECTORY_SEPARATOR . '.tmp');
}

$dbPassword = '';
$envQaDbPwd = qaGetenvSafe('ESPO_QA_DB_PASSWORD');
$envMysqlPwd = qaGetenvSafe('MYSQL_PWD');
if (isset($options['db-password']) && is_string($options['db-password'])) {
    $dbPassword = $options['db-password'];
} elseif (
    qaArrayKeyExistsSafe('no-db-password', $options)
    || $explicitEmptyDbPassword
) {
    $dbPassword = '';
} elseif ($envQaDbPwd !== false) {
    $dbPassword = $envQaDbPwd;
} elseif ($envMysqlPwd !== false) {
    $dbPassword = $envMysqlPwd;
}

/**
 * Convert PHP shorthand byte notation (e.g. 256M, 1G, 512K, 0x40000000, 0o10000, 0b1000000000000) into bytes.
 * Returns -1 for unlimited (-1), or null if unparseable or overflowing PHP_INT_MAX.
 */
function parseIniBytes(string $raw): ?int
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return null;
    }
    if ($trimmed[0] === '-') {
        return qaParseIniSignedInt($trimmed) === -1 ? -1 : null;
    }
    if ($trimmed[0] === '+') {
        $trimmed = substr($trimmed, 1);
        if ($trimmed === '' || in_array($trimmed[0], ['+', '-', ' ', "\t", "\r", "\n"], true)) {
            return null;
        }
    }
    $upper = strtoupper($trimmed);
    $uLen = strlen($upper);
    $unit = '';
    if ($uLen >= 1 && in_array($upper[$uLen - 1], ['K', 'M', 'G'], true)) {
        $unit = $upper[$uLen - 1];
        $upper = trim(substr($upper, 0, -1));
    }
    $value = qaParseIniUnsignedInt($upper);
    if ($value === null) {
        return null;
    }
    $mult = match ($unit) {
        'K' => 1024,
        'M' => 1024 * 1024,
        'G' => 1024 * 1024 * 1024,
        default => 1,
    };
    if ($mult > 1 && $value > qaIntDivSafe(PHP_INT_MAX, $mult)) {
        return null;
    }

    return $value * $mult;
}

$phpIniPath = function_exists('php_ini_loaded_file') ? php_ini_loaded_file() : false;
$iniLabel = is_string($phpIniPath) ? $phpIniPath : 'php.ini';

$checks = [];

if (count($cliArgIssues) > 0) {
    $checks[] = [
        'name' => 'PHP CLI Arguments',
        'category' => 'cli',
        'status' => 'FAIL',
        'value' => implode('; ', $cliArgIssues),
        'required' => 'Valid non-duplicate CLI options (--check-live-db, --no-db-password, --json, --db-host, --db-port=1..65535, --db-user, --db-password, --db-names, --tools-root) without stray positional arguments',
        'remediation' => 'Fix or remove invalid, duplicate, empty, or unexpected positional CLI arguments passed to scripts/qa/check-env.php.',
    ];
}

// 1. PHP Version (>= 8.4.0 && < 8.6.0)
$phpVersionOk = qaCompareVersionTuple(PHP_VERSION, '8.4.0') >= 0 && qaCompareVersionTuple(PHP_VERSION, '8.6.0') < 0;
$checks[] = [
    'name' => 'PHP Version',
    'category' => 'php',
    'status' => $phpVersionOk ? 'PASS' : 'FAIL',
    'value' => PHP_VERSION,
    'required' => '>=8.4.0 <8.6.0',
    'remediation' => $phpVersionOk
        ? ''
        : "Install 64-bit PHP 8.4.x or 8.5.x into {$phpToolsHint} (or set \$env:ESPO_PHP_BIN / \$env:ESPO_QA_TOOLS_ROOT).",
];

// 1b. PHP Architecture (64-bit required by composer.lock -> maennchen/zipstream-php php-64bit)
$is64Bit = PHP_INT_SIZE === 8;
$checks[] = [
    'name' => 'PHP Architecture (64-bit)',
    'category' => 'php',
    'status' => $is64Bit ? 'PASS' : 'FAIL',
    'value' => (PHP_INT_SIZE * 8) . '-bit (PHP_INT_SIZE=' . PHP_INT_SIZE . ')',
    'required' => '64-bit (PHP_INT_SIZE === 8 / php-64bit)',
    'remediation' => $is64Bit
        ? ''
        : "Install a 64-bit (x64) PHP 8.4.x or 8.5.x build into {$phpToolsHint} (or set \$env:ESPO_PHP_BIN / \$env:ESPO_QA_TOOLS_ROOT); required by composer.lock php-64bit.",
];

// 2. Required PHP Extensions
// Aligns with composer.json, systemConfig.php, pdo_mysql, ALL non-provided composer.lock hard requirements
// (ext-sodium, ext-sockets, ext-xmlwriter, ext-xmlreader, ext-simplexml, ext-libxml, ext-zlib, ext-filter,
// ext-phar, ext-tokenizer, ext-hash), ext-fileinfo, ext-bcmath (hard-required by BUG-43 currency radar:
// without bcdiv/bcmul, CalculatorUtil silently falls back to float arithmetic), and ext-session
// (called unconditionally by Espo\Core\Session\DefaultSession::__construct()).
$requiredExtensions = [
    'json',
    'openssl',
    'mbstring',
    'zip',
    'gd',
    'iconv',
    'xml',
    'dom',
    'curl',
    'exif',
    'pdo',
    'pdo_mysql',
    'ctype',
    'sodium',
    'fileinfo',
    'sockets',
    'xmlwriter',
    'xmlreader',
    'simplexml',
    'libxml',
    'zlib',
    'filter',
    'phar',
    'tokenizer',
    'hash',
    'bcmath',
    'session',
];

$missingRequired = [];
foreach ($requiredExtensions as $ext) {
    if (!qaExtensionLoadedSafe($ext)) {
        $missingRequired[] = $ext;
    }
}

$missingRequiredRemediations = [];
foreach ($missingRequired as $ext) {
    if ($ext === 'sodium') {
        $missingRequiredRemediations[] = "Add extension=sodium to {$iniLabel} — required by composer.lock -> league/oauth2-server -> lcobucci/jwt";
    } elseif ($ext === 'fileinfo') {
        $missingRequiredRemediations[] = "Add extension=fileinfo to {$iniLabel} — disabled by default in Windows PHP zip; required for Attachment MIME sniffing & QA security suites";
    } elseif ($ext === 'sockets') {
        $missingRequiredRemediations[] = "Add extension=sockets to {$iniLabel} — disabled by default in Windows PHP zip; required by composer.lock -> php-amqplib/php-amqplib";
    } elseif ($ext === 'xmlwriter') {
        $missingRequiredRemediations[] = "Add extension=xmlwriter to {$iniLabel} — required by composer.lock (phpoffice/phpspreadsheet, phpunit/phpunit)";
    } elseif ($ext === 'bcmath') {
        $missingRequiredRemediations[] = "Enable extension=bcmath in {$iniLabel} — required by EspoCRM high-precision currency math & BUG-43 live radar (without bcdiv, CalculatorUtil silently falls back to float)";
    } elseif ($ext === 'session') {
        $missingRequiredRemediations[] = "Enable extension=session in {$iniLabel} — required unconditionally by EspoCRM Core\\Session\\DefaultSession (session_start/session_status)";
    } else {
        $missingRequiredRemediations[] = "Enable extension={$ext} in {$iniLabel}";
    }
}

$checks[] = [
    'name' => 'PHP Required Extensions',
    'category' => 'php',
    'status' => count($missingRequired) === 0 ? 'PASS' : 'FAIL',
    'value' => count($missingRequired) === 0
        ? 'All ' . count($requiredExtensions) . ' loaded'
        : 'Missing: ' . implode(', ', $missingRequired),
    'required' => implode(', ', $requiredExtensions),
    'remediation' => implode('; ', $missingRequiredRemediations),
];

// 2b. Required PHP Extension Capabilities (BCMath + GD FreeType/PNG + cURL for Avatar/BUG-40, Currency/BUG-43 & ApiClient)
$missingCapabilities = [];
$capabilityRemediations = [];
$requiredBcMathFuncs = ['bcadd', 'bcsub', 'bcmul', 'bcdiv', 'bccomp'];
$missingBcMathFuncs = [];
if (!qaExtensionLoadedSafe('bcmath')) {
    $missingBcMathFuncs = $requiredBcMathFuncs;
} else {
    foreach ($requiredBcMathFuncs as $bcFunc) {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (!function_exists($bcFunc)) {
            $missingBcMathFuncs[] = $bcFunc;
        }
    }
}
if (count($missingBcMathFuncs) > 0) {
    $missingList = implode('/', $missingBcMathFuncs);
    $missingCapabilities[] = "bcmath({$missingList})";
    $capabilityRemediations[] = "Ensure ext-bcmath is enabled and {$missingList} are not in disable_functions in {$iniLabel} (required by CalculatorUtil & BUG-43 currency radar)";
}
/** @phpstan-ignore function.alreadyNarrowedType */
if (!qaExtensionLoadedSafe('gd') || !function_exists('imagettftext')) {
    $missingCapabilities[] = 'gd(FreeType/imagettftext)';
    $capabilityRemediations[] = "Ensure PHP GD extension is built with FreeType support and imagettftext is not in disable_functions in {$iniLabel} (required by EntryPoints\\Avatar & BUG-40 live radar)";
}
/** @phpstan-ignore function.alreadyNarrowedType */
if (!qaExtensionLoadedSafe('gd') || !function_exists('imagepng') || !function_exists('imagecreatetruecolor') || !function_exists('imagetypes') || (imagetypes() & IMG_PNG) === 0) {
    $missingCapabilities[] = 'gd(PNG/imagepng/imagecreatetruecolor)';
    $capabilityRemediations[] = "Ensure PHP GD extension is built with PNG (libpng / IMG_PNG) support and imagepng/imagecreatetruecolor are not in disable_functions in {$iniLabel} (required by EntryPoints\\Avatar & BUG-40 live radar)";
}
/** @phpstan-ignore function.alreadyNarrowedType */
if (!qaExtensionLoadedSafe('gd') || !function_exists('imagetypes')) {
    $missingCapabilities[] = 'gd(JPG/GIF/WEBP)';
    $capabilityRemediations[] = "Ensure PHP GD extension supports JPEG, GIF, and WebP (IMG_JPG/IMG_GIF/IMG_WEBP) in {$iniLabel} (required by EntryPoints\\Image)";
} else {
    $gdFormats = [
        'JPG' => IMG_JPG,
        'GIF' => IMG_GIF,
        'WEBP' => IMG_WEBP,
    ];
    $missingGdFormats = [];
    $gdMask = imagetypes();
    foreach ($gdFormats as $fmtName => $fmtBit) {
        if (($gdMask & $fmtBit) === 0) {
            $missingGdFormats[] = $fmtName;
        }
    }
    if (count($missingGdFormats) > 0) {
        $missingGdFmtStr = implode('/', $missingGdFormats);
        $missingCapabilities[] = "gd({$missingGdFmtStr})";
        $capabilityRemediations[] = "Ensure PHP GD extension is built with {$missingGdFmtStr} image format support in {$iniLabel} (required by EntryPoints\\Image)";
    }
    $requiredGdCodecFuncs = [
        'imagecreatefrompng',
        'imagecreatefromjpeg',
        'imagecreatefromgif',
        'imagecreatefromwebp',
        'imagejpeg',
        'imagegif',
        'imagewebp',
        'imagesavealpha',
        'imagecolorallocatealpha',
        'imagefill',
        'imagecolordeallocate',
        'imagedestroy',
        'imagealphablending',
        'imagettfbbox',
        'imagecopyresampled',
        'imagerotate',
        'imagefilledrectangle',
    ];
    $missingGdCodecFuncs = [];
    foreach ($requiredGdCodecFuncs as $gdCodecFunc) {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (!function_exists($gdCodecFunc)) {
            $missingGdCodecFuncs[] = $gdCodecFunc;
        }
    }
    if (count($missingGdCodecFuncs) > 0) {
        $missingGdCodecStr = implode('/', $missingGdCodecFuncs);
        $missingCapabilities[] = "gd({$missingGdCodecStr})";
        $capabilityRemediations[] = "Ensure {$missingGdCodecStr} are not in disable_functions in {$iniLabel} (required by EntryPoints\\Image & image regression tests)";
    }
}
/** @phpstan-ignore function.alreadyNarrowedType */
if (!qaExtensionLoadedSafe('exif') || !function_exists('exif_read_data')) {
    $missingCapabilities[] = 'exif(exif_read_data)';
    $capabilityRemediations[] = "Ensure ext-exif is enabled and exif_read_data is not in disable_functions in {$iniLabel} (required by Image orientation/EXIF handling)";
}
$disabledClassesRaw = qaIniGetSafe('disable_classes');
$disabledClasses = [];
if (is_string($disabledClassesRaw) && trim($disabledClassesRaw) !== '') {
    foreach (explode(',', $disabledClassesRaw) as $dc) {
        $dcNorm = strtolower(ltrim(trim($dc), '\\'));
        if ($dcNorm !== '') {
            $disabledClasses[] = $dcNorm;
        }
    }
}
if (!qaExtensionLoadedSafe('zip') || !qaClassExistsSafe('ZipArchive', false) || in_array('ziparchive', $disabledClasses, true)) {
    $missingCapabilities[] = 'zip(ZipArchive)';
    $capabilityRemediations[] = "Ensure ext-zip provides \\ZipArchive and ZipArchive is not in disable_classes in {$iniLabel} (required by Pdf\\MassService ZIP verification & AttachmentAndSettingsSecurityRegressionTest)";
}
/** @phpstan-ignore function.alreadyNarrowedType */
$hasFileinfoConst = function_exists('defined') && defined('FILEINFO_MIME_TYPE');
if (!qaExtensionLoadedSafe('fileinfo') || !qaClassExistsSafe('finfo', false) || in_array('finfo', $disabledClasses, true) || !$hasFileinfoConst) {
    $missingCapabilities[] = 'fileinfo(finfo/FILEINFO_MIME_TYPE)';
    $capabilityRemediations[] = "Ensure ext-fileinfo provides \\finfo (not in disable_classes) and FILEINFO_MIME_TYPE in {$iniLabel} (required by Attachment MIME sniffing & AttachmentAndSettingsSecurityRegressionTest)";
}
/** @phpstan-ignore function.alreadyNarrowedType */
$hasDomHtmlCreate = function_exists('method_exists') && method_exists('Dom\\HTMLDocument', 'createFromString');
if (!qaClassExistsSafe('Dom\\HTMLDocument', false) || in_array('dom\\htmldocument', $disabledClasses, true) || !$hasDomHtmlCreate) {
    $missingCapabilities[] = 'dom(Dom\\HTMLDocument::createFromString)';
    $capabilityRemediations[] = "Ensure PHP 8.4+ ext-dom with Lexbor HTML5 \\Dom\\HTMLDocument::createFromString() (not in disable_classes) is available in {$iniLabel} (required by InlineAttachmentUtil HTML5 parser)";
}
if (!qaExtensionLoadedSafe('pdo') || !qaClassExistsSafe('PDO', false) || in_array('pdo', $disabledClasses, true)) {
    $missingCapabilities[] = 'pdo(PDO)';
    $capabilityRemediations[] = "Ensure ext-pdo provides \\PDO and PDO is not in disable_classes in {$iniLabel} (required by install-app.php, ORM, and all database tests)";
}
if (!qaExtensionLoadedSafe('pdo') || !qaClassExistsSafe('PDOStatement', false) || in_array('pdostatement', $disabledClasses, true)) {
    $missingCapabilities[] = 'pdo(PDOStatement)';
    $capabilityRemediations[] = "Ensure ext-pdo provides \\PDOStatement and PDOStatement is not in disable_classes in {$iniLabel} (required by EspoCRM ORM queries and check-env.php --check-live-db)";
}
if (!qaExtensionLoadedSafe('dom') || !qaClassExistsSafe('DOMDocument', false) || in_array('domdocument', $disabledClasses, true)) {
    $missingCapabilities[] = 'dom(DOMDocument)';
    $capabilityRemediations[] = "Ensure ext-dom provides \\DOMDocument and DOMDocument is not in disable_classes in {$iniLabel} (required by PHPUnit JUnit, Dompdf, and HTML/XML processing)";
}
if (!qaExtensionLoadedSafe('simplexml') || !qaClassExistsSafe('SimpleXMLElement', false) || in_array('simplexmlelement', $disabledClasses, true)) {
    $missingCapabilities[] = 'simplexml(SimpleXMLElement)';
    $capabilityRemediations[] = "Ensure ext-simplexml provides \\SimpleXMLElement and SimpleXMLElement is not in disable_classes in {$iniLabel} (required by PhpSpreadsheet & XML parsing)";
}
if (!qaExtensionLoadedSafe('phar') || !qaClassExistsSafe('Phar', false) || in_array('phar', $disabledClasses, true)) {
    $missingCapabilities[] = 'phar(Phar)';
    $capabilityRemediations[] = "Ensure ext-phar provides \\Phar and Phar is not in disable_classes in {$iniLabel} (required by Composer .phar execution & package archives)";
}
if (!qaExtensionLoadedSafe('xmlwriter') || !qaClassExistsSafe('XMLWriter', false) || in_array('xmlwriter', $disabledClasses, true)) {
    $missingCapabilities[] = 'xmlwriter(XMLWriter)';
    $capabilityRemediations[] = "Ensure ext-xmlwriter provides \\XMLWriter and XMLWriter is not in disable_classes in {$iniLabel} (required by PHPUnit JUnit, PhpSpreadsheet & XML export)";
}
if (!qaExtensionLoadedSafe('xmlreader') || !qaClassExistsSafe('XMLReader', false) || in_array('xmlreader', $disabledClasses, true)) {
    $missingCapabilities[] = 'xmlreader(XMLReader)';
    $capabilityRemediations[] = "Ensure ext-xmlreader provides \\XMLReader and XMLReader is not in disable_classes in {$iniLabel} (required by PhpSpreadsheet & streaming XML parsing)";
}
if (!qaExtensionLoadedSafe('dom') || !qaClassExistsSafe('DOMXPath', false) || in_array('domxpath', $disabledClasses, true)) {
    $missingCapabilities[] = 'dom(DOMXPath)';
    $capabilityRemediations[] = "Ensure ext-dom provides \\DOMXPath and DOMXPath is not in disable_classes in {$iniLabel} (required by Dompdf & XML/HTML querying)";
}
if (!qaClassExistsSafe('DateTimeZone', false) || in_array('datetimezone', $disabledClasses, true)) {
    $missingCapabilities[] = 'date(DateTimeZone)';
    $capabilityRemediations[] = "Ensure DateTimeZone is not in disable_classes in {$iniLabel} (required by EspoCRM date/timezone handling and check-env.php)";
}
if (!qaClassExistsSafe('DateTimeImmutable', false) || in_array('datetimeimmutable', $disabledClasses, true)) {
    $missingCapabilities[] = 'date(DateTimeImmutable)';
    $capabilityRemediations[] = "Ensure DateTimeImmutable is not in disable_classes in {$iniLabel} (required by EspoCRM Core\\Field\\DateTime, WorkingTime & OAuth2 JWT)";
}
if (!qaClassExistsSafe('DateTime', false) || in_array('datetime', $disabledClasses, true)) {
    $missingCapabilities[] = 'date(DateTime)';
    $capabilityRemediations[] = "Ensure DateTime is not in disable_classes in {$iniLabel} (required by Carbon/EspoCRM date handling and PHPUnit)";
}
if (!qaClassExistsSafe('DateInterval', false) || in_array('dateinterval', $disabledClasses, true)) {
    $missingCapabilities[] = 'date(DateInterval)';
    $capabilityRemediations[] = "Ensure DateInterval is not in disable_classes in {$iniLabel} (required by EspoCRM DateTime/WorkingTime/OAuth2 TTL)";
}
if (!qaClassExistsSafe('ReflectionClass', false) || in_array('reflectionclass', $disabledClasses, true)) {
    $missingCapabilities[] = 'reflection(ReflectionClass)';
    $capabilityRemediations[] = "Ensure ReflectionClass is not in disable_classes in {$iniLabel} (required by EspoCRM DI Container & PHPUnit)";
}
foreach ([
    'ReflectionMethod' => ['reflection', 'PHPUnit, BaseTestCase, and EspoCRM DI/metadata inspection'],
    'ReflectionProperty' => ['reflection', 'PHPUnit, Tester, and EspoCRM InjectableFactory'],
    'ReflectionObject' => ['reflection', 'PHPUnit assertions and EspoCRM DI/ORM reflection'],
    'ReflectionFunction' => ['reflection', 'PHPUnit and EspoCRM callable/closure DI binding'],
    'RecursiveDirectoryIterator' => ['spl', 'Tester.php, File\\Manager, and PHPUnit file discovery'],
    'RecursiveIteratorIterator' => ['spl', 'Tester.php, File\\Manager, and PHPUnit file discovery'],
    'FilesystemIterator' => ['spl', 'Tester.php and File\\Manager directory traversal'],
    'SplFileInfo' => ['spl', 'EspoCRM File\\Manager, Symfony Finder, and PHPUnit'],
    'Closure' => ['core', 'EspoCRM, PHPUnit, Composer, and PHP anonymous functions'],
    'OpenSSLCertificate' => ['openssl', 'OpenSSL X.509 certificate verification (check-env.php CA validation, S/MIME, and OAuth)'],
    'OpenSSLAsymmetricKey' => ['openssl', 'OpenSSL asymmetric keys and OAuth2 JWT signing'],
    'PDOException' => ['pdo', 'PDO database error handling and check-env.php --check-live-db'],
    'RuntimeException' => ['spl', 'PHP/EspoCRM runtime exceptions and PDOException inheritance'],
    'GdImage' => ['gd', 'PHP 8.4 GD image objects (EntryPoints\\Image, EntryPoints\\Avatar, and BUG-40)'],
    'CurlHandle' => ['curl', 'PHP 8.4 cURL handles (HttpClient and ApiClient)'],
    'Socket' => ['sockets', 'PHP 8.4 socket handles (ext-sockets / php-amqplib)'],
    'InflateContext' => ['zlib', 'PHP 8.4 zlib streaming inflate handles'],
    'DeflateContext' => ['zlib', 'PHP 8.4 zlib streaming deflate handles'],
    'InvalidArgumentException' => ['spl', 'CLI/argument validation across EspoCRM, install-app.php, and verify-live-bugs.php'],
    'LogicException' => ['spl', 'SPL logic exceptions across EspoCRM and PHPUnit'],
    'ValueError' => ['core', 'PHP 8 value validation exceptions (incl. BCMath/BUG-43 scientific notation)'],
    'DivisionByZeroError' => ['core', 'PHP 8 arithmetic division-by-zero exceptions (incl. BCMath/BUG-43)'],
    'TypeError' => ['core', 'PHP 8 strict type enforcement and check-env.php fallback JSON encoding'],
    'ErrorException' => ['core', 'PHP error-to-exception conversion in EspoCRM and PHPUnit'],
    'UnexpectedValueException' => ['spl', 'SPL unexpected value exceptions across EspoCRM and Composer'],
    'DomainException' => ['spl', 'SPL domain exceptions across EspoCRM'],
    'RangeException' => ['spl', 'SPL range exceptions across EspoCRM'],
    'OutOfBoundsException' => ['spl', 'SPL bounds exceptions across EspoCRM'],
    'SplFileObject' => ['spl', 'SPL file object iteration across EspoCRM and Csv/Import tools'],
    'DirectoryIterator' => ['spl', 'SPL directory iteration across EspoCRM File\\Manager'],
    'DOMElement' => ['dom', 'PHPUnit --log-junit XML generation and HTML/XML processing (disabling segfaults PHP 8.4)'],
    'DOMAttr' => ['dom', 'PHPUnit --log-junit XML attribute creation (JunitXmlLogger) and DOM processing (disabling segfaults PHP 8.4)'],
    'DOMCharacterData' => ['dom', 'DOM text/comment/CDATA base class in PHPUnit and Dompdf'],
    'DOMText' => ['dom', 'DOM text node creation in PHPUnit JUnit XML and Dompdf'],
    'DOMDocumentFragment' => ['dom', 'DOM HTML/XML fragment manipulation in Dompdf and EspoCRM'],
    'DOMNode' => ['dom', 'DOM XML/HTML node manipulation in PHPUnit and Dompdf'],
    'DOMNodeList' => ['dom', 'DOM XPath/node list traversal in Dompdf and XML processing'],
    'DOMException' => ['dom', 'DOM exception handling in PHPUnit and XML/HTML parsing'],
    'ReflectionParameter' => ['reflection', 'EspoCRM DI/InjectableFactory and PHPUnit (disabling corrupts PHP 8.4 heap)'],
    'ReflectionNamedType' => ['reflection', 'EspoCRM DI autowiring and PHPUnit (disabling segfaults PHP 8.4)'],
    'ReflectionUnionType' => ['reflection', 'EspoCRM DI union-type inspection and PHPUnit'],
    'ReflectionIntersectionType' => ['reflection', 'PHP 8.1+ intersection-type reflection in PHPUnit and EspoCRM DI'],
    'ReflectionClassConstant' => ['reflection', 'Composer Enum/reflection inspection and EspoCRM DI'],
    'ReflectionAttribute' => ['reflection', 'PHPUnit attribute metadata (#[NoTransaction], #[Test]) and EspoCRM DI'],
    'ReflectionException' => ['reflection', 'Reflection error handling across EspoCRM DI and PHPUnit'],
    'JsonException' => ['json', 'JSON_THROW_ON_ERROR handling in EspoCRM Core\\Utils\\Json and PHPUnit'],
    'stdClass' => ['core', 'EspoCRM metadata, API payloads, and JSON object decoding'],
    'Exception' => ['core', 'Base exception class across PHP, EspoCRM, Composer, and PHPUnit'],
    'Error' => ['core', 'Base engine error class across PHP 8, EspoCRM, and PHPUnit'],
    'AssertionError' => ['core', 'PHP 8 assertion failures across EspoCRM, Composer, and PHPUnit'],
    'Attribute' => ['core', 'PHP 8 attribute declarations across EspoCRM and PHPUnit'],
    'Directory' => ['core', 'PHP dir() directory handle objects across EspoCRM and dependencies'],
    'BadMethodCallException' => ['spl', 'SPL bad-method-call exceptions across EspoCRM and PHPUnit'],
    'ArrayIterator' => ['spl', 'SPL array iteration across EspoCRM, Symfony, and PHPUnit'],
    'ArrayObject' => ['spl', 'SPL array object containers across EspoCRM and dependencies'],
    'EmptyIterator' => ['spl', 'SPL empty iterator across Symfony, PHPUnit, and EspoCRM'],
    'SplFixedArray' => ['spl', 'SPL fixed-size arrays across Symfony, PHPUnit, and Composer internals'],
    'SplObjectStorage' => ['spl', 'SPL object identity maps across PHPUnit and EspoCRM'],
    'WeakMap' => ['core', 'PHP 8 weak object caches across EspoCRM ORM/DI and PHPUnit'],
    'WeakReference' => ['core', 'PHP 8 weak references across TransactionManager rollback callbacks and ORM'],
    'Generator' => ['core', 'EspoCRM ORM SthCollection and Export Collection generators (disabling corrupts Zend heap)'],
    'FilterIterator' => ['spl', 'PHPUnit php-file-iterator test discovery (disabling crashes phpunit exit=255)'],
    'RecursiveFilterIterator' => ['spl', 'PHPUnit php-file-iterator ExcludeIterator (disabling crashes phpunit exit=255)'],
    'IteratorIterator' => ['spl', 'SPL iterator wrappers across PHPUnit, Symfony, and EspoCRM'],
    'AppendIterator' => ['spl', 'PHPUnit php-file-iterator directory discovery (disabling crashes phpunit exit=255)'],
    'RegexIterator' => ['spl', 'EspoCRM Core\\Utils\\Preload class discovery'],
    'RecursiveRegexIterator' => ['spl', 'EspoCRM Core\\Utils\\Preload recursive class discovery'],
    'SplTempFileObject' => ['spl', 'SPL in-memory temp file streams across EspoCRM and dependencies'],
    'DatePeriod' => ['date', 'EspoCRM WorkingTime/Calendar date range iteration'],
    'DateInvalidTimeZoneException' => ['date', 'PHP 8.3+ timezone validation exception thrown by DateTimeZone'],
    'DateMalformedStringException' => ['date', 'PHP 8.3+ date parsing exception thrown by DateTime/DateTimeImmutable'],
    'DateMalformedIntervalStringException' => ['date', 'PHP 8.3+ interval parsing exception thrown by DateInterval'],
    'Random\\RandomException' => ['random', 'PHP 8.2+ CSPRNG failure exception thrown by random_bytes()/random_int()'],
    'ReflectionEnum' => ['reflection', 'PHP 8.1+ enum reflection across EspoCRM and PHPUnit'],
    'ReflectionEnumUnitCase' => ['reflection', 'PHP 8.1+ unit enum case reflection'],
    'ReflectionEnumBackedCase' => ['reflection', 'PHP 8.1+ backed enum case reflection'],
    'Dom\\HTMLElement' => ['dom', 'PHP 8.4 Lexbor HTML5 element nodes (disabling segfaults PHP 8.4 0xC0000005)'],
    'Dom\\NodeList' => ['dom', 'PHP 8.4 Lexbor HTML5 node lists (disabling segfaults PHP 8.4 0xC0000005)'],
    'Dom\\Attr' => ['dom', 'PHP 8.4 Lexbor HTML5 attributes (disabling segfaults PHP 8.4 0xC0000005)'],
    'Dom\\NamedNodeMap' => ['dom', 'PHP 8.4 Lexbor HTML5 attribute maps (disabling segfaults PHP 8.4 0xC0000005)'],
    'Dom\\HTMLCollection' => ['dom', 'PHP 8.4 Lexbor HTML5 collections (disabling segfaults PHP 8.4 0xC0000005)'],
    'Dom\\Text' => ['dom', 'PHP 8.4 Lexbor HTML5 text nodes (disabling segfaults PHP 8.4 0xC0000005)'],
    'Dom\\Comment' => ['dom', 'PHP 8.4 Lexbor HTML5 comment nodes (disabling segfaults PHP 8.4 0xC0000005)'],
    'Dom\\DocumentFragment' => ['dom', 'PHP 8.4 Lexbor HTML5 fragments (disabling segfaults PHP 8.4 0xC0000005)'],
] as $reqCoreClass => [$reqCoreGroup, $reqCoreReason]) {
    if (!qaClassExistsSafe($reqCoreClass, false) || in_array(strtolower($reqCoreClass), $disabledClasses, true)) {
        $missingCapabilities[] = "{$reqCoreGroup}({$reqCoreClass})";
        $capabilityRemediations[] = "Ensure {$reqCoreClass} is not in disable_classes in {$iniLabel} (required by {$reqCoreReason})";
    }
}
/** @phpstan-ignore function.alreadyNarrowedType */
$canCheckInterfaceExists = function_exists('interface_exists');
foreach ([
    'ArrayAccess' => ['core', 'repro-bootstrap.php missingClasses wrapper, EspoCRM ORM/Collection, Symfony, and PHPUnit'],
    'Iterator' => ['core', 'EspoCRM ORM Collection/SthCollection, SPL iterators, and PHPUnit'],
    'IteratorAggregate' => ['core', 'EspoCRM ORM collections, Symfony, and PHPUnit'],
    'Countable' => ['core', 'EspoCRM ORM Collection count(), Symfony, and PHPUnit'],
    'Traversable' => ['core', 'PHP foreach iteration across EspoCRM ORM collections and PHPUnit'],
    'JsonSerializable' => ['json', 'EspoCRM JSON serialization, metadata payloads, and PHPUnit'],
    'BackedEnum' => ['core', 'PHP 8.1+ backed enums across EspoCRM (e.g. HttpClient\\Protocol) and PHPUnit'],
    'UnitEnum' => ['core', 'PHP 8.1+ unit enums across EspoCRM (e.g. ConnectErrorReason) and PHPUnit'],
    'Stringable' => ['core', 'PHP 8+ stringable objects across EspoCRM, Symfony, and PHPUnit'],
    'SessionHandlerInterface' => ['session', 'EspoCRM session handling, Symfony, and PHPUnit'],
] as $reqCoreInterface => [$reqIfaceGroup, $reqIfaceReason]) {
    if (($canCheckInterfaceExists && !interface_exists($reqCoreInterface, false)) || in_array(strtolower($reqCoreInterface), $disabledClasses, true)) {
        $missingCapabilities[] = "{$reqIfaceGroup}({$reqCoreInterface})";
        $capabilityRemediations[] = "Ensure {$reqCoreInterface} is not in disable_classes in {$iniLabel} (required by {$reqIfaceReason})";
    }
}
$requiredCurlFuncs = [
    'curl_init',
    'curl_setopt',
    'curl_setopt_array',
    'curl_exec',
    'curl_errno',
    'curl_error',
    'curl_getinfo',
    'curl_reset',
    'curl_close',
    'curl_version',
];
$missingCurlFuncs = [];
if (!qaExtensionLoadedSafe('curl')) {
    $missingCurlFuncs = $requiredCurlFuncs;
} else {
    foreach ($requiredCurlFuncs as $curlFunc) {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (!function_exists($curlFunc)) {
            $missingCurlFuncs[] = $curlFunc;
        }
    }
}
if (count($missingCurlFuncs) > 0) {
    $missingCurlList = implode('/', $missingCurlFuncs);
    $missingCapabilities[] = "curl({$missingCurlList})";
    $capabilityRemediations[] = "Ensure ext-curl is enabled and {$missingCurlList} are not in disable_functions in {$iniLabel} (required by ApiClient.php and HTTP integration tests)";
}
/** @phpstan-ignore function.alreadyNarrowedType */
if (!function_exists('dns_get_record')) {
    $missingCapabilities[] = 'dns(dns_get_record)';
    $capabilityRemediations[] = "Ensure dns_get_record is not in disable_functions in {$iniLabel} (required by Core\\Utils\\Security\\HostCheck SSRF guard & UploadUrlService tests)";
}
$requiredOpenSslFuncs = [
    'openssl_encrypt',
    'openssl_decrypt',
    'openssl_random_pseudo_bytes',
    'openssl_pkey_get_private',
    'openssl_pkey_get_public',
    'openssl_pkey_get_details',
    'openssl_sign',
    'openssl_verify',
    'openssl_x509_read',
    'openssl_x509_parse',
    'openssl_get_cert_locations',
    'openssl_error_string',
];
$missingOpenSslFuncs = [];
if (!qaExtensionLoadedSafe('openssl')) {
    $missingOpenSslFuncs = $requiredOpenSslFuncs;
} else {
    foreach ($requiredOpenSslFuncs as $osslFunc) {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (!function_exists($osslFunc)) {
            $missingOpenSslFuncs[] = $osslFunc;
        }
    }
}
if (count($missingOpenSslFuncs) > 0) {
    $missingOsslList = implode('/', $missingOpenSslFuncs);
    $missingCapabilities[] = "openssl({$missingOsslList})";
    $capabilityRemediations[] = "Ensure ext-openssl is enabled and {$missingOsslList} are not in disable_functions in {$iniLabel} (required by Core\\Utils\\Crypt & OAuth2/JWT key signing/verification)";
}
$requiredNetFuncs = ['inet_pton', 'inet_ntop'];
$missingNetFuncs = [];
foreach ($requiredNetFuncs as $netFunc) {
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!function_exists($netFunc)) {
        $missingNetFuncs[] = $netFunc;
    }
}
if (count($missingNetFuncs) > 0) {
    $missingNetList = implode('/', $missingNetFuncs);
    $missingCapabilities[] = "net({$missingNetList})";
    $capabilityRemediations[] = "Ensure {$missingNetList} are not in disable_functions in {$iniLabel} (required by Core\\Utils\\Security\\HostCheck IPv4/IPv6 CIDR SSRF checks)";
}
$requiredPasswordFuncs = ['password_hash', 'password_verify'];
$missingPasswordFuncs = [];
foreach ($requiredPasswordFuncs as $pwFunc) {
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!function_exists($pwFunc)) {
        $missingPasswordFuncs[] = $pwFunc;
    }
}
if (count($missingPasswordFuncs) > 0) {
    $missingPwList = implode('/', $missingPasswordFuncs);
    $missingCapabilities[] = "password({$missingPwList})";
    $capabilityRemediations[] = "Ensure {$missingPwList} are not in disable_functions in {$iniLabel} (required by Core\\Utils\\PasswordHash authentication & installer)";
}
$requiredRandomFuncs = ['random_bytes', 'random_int'];
$missingRandomFuncs = [];
foreach ($requiredRandomFuncs as $rndFunc) {
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!function_exists($rndFunc)) {
        $missingRandomFuncs[] = $rndFunc;
    }
}
if (count($missingRandomFuncs) > 0) {
    $missingRndList = implode('/', $missingRandomFuncs);
    $missingCapabilities[] = "random({$missingRndList})";
    $capabilityRemediations[] = "Ensure {$missingRndList} are not in disable_functions in {$iniLabel} (required by OAuth2, CSRF/2FA tokens, and session probes)";
}
$requiredCoreRuntimeFuncs = [
    'getopt',
    'php_ini_loaded_file',
    'get_cfg_var',
    'json_encode',
    'json_decode',
    'preg_replace_callback',
    'flock',
    'ini_set',
    'mb_convert_encoding',
    'hash_hmac',
    'get_included_files',
    'realpath',
    'is_dir',
    'preg_match',
    'fclose',
    'filter_var',
    'is_file',
    'is_readable',
    'filesize',
    'file_get_contents',
    'is_writable',
    'file_put_contents',
    'unlink',
    'sys_get_temp_dir',
    'preg_replace',
    'set_error_handler',
    'getenv',
    'fopen',
    'fread',
    'fwrite',
    'mkdir',
    'rmdir',
    'rename',
    'copy',
    'scandir',
    'getcwd',
    'preg_match_all',
    'stream_context_create',
    'spl_autoload_register',
    'php_uname',
    'date_default_timezone_get',
    'version_compare',
    'defined',
    'method_exists',
    'dirname',
    'array_is_list',
    'chr',
    'mb_strlen',
    'mb_check_encoding',
    'mb_strtolower',
    'mb_substr',
    'spl_autoload_unregister',
    'preg_split',
    'preg_quote',
    'restore_error_handler',
    'ctype_digit',
    'ctype_alpha',
    'hash_equals',
    'hash_file',
    'mb_strpos',
    'mb_strtoupper',
    'mb_stripos',
    'mb_trim',
    'mb_str_split',
    'mb_str_pad',
    'mb_ereg_replace',
    'intdiv',
    'chdir',
    'set_include_path',
    'hrtime',
    'ob_start',
    'ob_get_level',
    'ob_end_clean',
    'ob_get_clean',
    'hash',
    'bin2hex',
    'clearstatcache',
    'file_exists',
    'filemtime',
    'parse_url',
    'http_response_code',
    'ord',
    'sprintf',
    'base64_encode',
    'base64_decode',
    'parse_str',
    'http_build_query',
    'header',
    'readfile',
    'pathinfo',
    'basename',
    'fputcsv',
    'fgetcsv',
    'serialize',
    'unserialize',
    'tmpfile',
    'stream_get_meta_data',
    'var_export',
    'gmdate',
    'md5',
    'uniqid',
    'strtr',
    'time',
    'microtime',
    'set_exception_handler',
    'restore_exception_handler',
    'rawurldecode',
    'round',
    'php_ini_scanned_files',
    'usleep',
    'libxml_use_internal_errors',
    'json_last_error',
    'urlencode',
    'urldecode',
    'glob',
    'memory_get_usage',
    'memory_get_peak_usage',
    'class_alias',
    'class_implements',
    'property_exists',
    'call_user_func',
    'error_reporting',
    'libxml_clear_errors',
    'libxml_get_errors',
    'stream_select',
    'stream_set_blocking',
    'fseek',
    'fflush',
    'ftruncate',
    'register_shutdown_function',
    'error_get_last',
    'vsprintf',
    'file',
    'iterator_to_array',
    'rewind',
    'sleep',
    'dir',
    'usort',
    'ksort',
    'str_ends_with',
    'filter_has_var',
    'str_starts_with',
    'str_contains',
    'interface_exists',
    'trait_exists',
    'enum_exists',
    'define',
    'strpos',
    'strrpos',
    'stripos',
    'strcasecmp',
    'get_class',
    'is_scalar',
    'substr_count',
    'get_declared_classes',
    'get_declared_interfaces',
    'get_declared_traits',
    'ini_get',
    'class_exists',
    'extension_loaded',
    'array_map',
    'array_merge',
    'array_filter',
    'array_keys',
    'array_values',
    'array_slice',
    'array_unique',
    'array_diff',
    'array_reverse',
    'array_shift',
    'array_pop',
    'is_subclass_of',
    'str_repeat',
    'sort',
    'array_key_exists',
    'array_fill_keys',
    'array_search',
    'array_unshift',
    'array_intersect',
    'array_walk',
    'spl_object_id',
    'get_object_vars',
    'is_callable',
    'array_flip',
    'array_replace_recursive',
    'array_push',
    'spl_autoload_functions',
    'ucfirst',
    'krsort',
    'func_num_args',
    'lcfirst',
    'htmlspecialchars',
    'array_splice',
    'array_intersect_key',
    'constant',
    'date_default_timezone_set',
    'spl_object_hash',
    'max',
    'get_loaded_extensions',
    'gettype',
    'stream_get_wrappers',
    'abs',
    'chmod',
    'floor',
    'ceil',
    'min',
    'php_sapi_name',
    'strtotime',
    'is_resource',
    'is_int',
    'is_numeric',
    'is_float',
    'is_bool',
    'is_object',
    'is_null',
    'feof',
    'range',
    'end',
    'date',
    'ucwords',
    'func_get_args',
    'intval',
    'strval',
    'floatval',
    'array_merge_recursive',
    'mt_rand',
    'str_pad',
    'pow',
    'hexdec',
    'octdec',
    'str_split',
    'array_reduce',
    'rawurlencode',
    'base_convert',
    'array_diff_key',
    'number_format',
    'nl2br',
    'asort',
    'fgets',
    'touch',
    'uksort',
    'stat',
    'phpversion',
    'dechex',
    'get_debug_type',
    'array_find',
    'array_find_key',
    'iterator_count',
    'is_countable',
    'getimagesize',
    'ob_get_contents',
    'ob_clean',
    'long2ip',
    'crypt',
    'strcmp',
    'sscanf',
    'get_class_methods',
    'mt_getrandmax',
    'addslashes',
    'trigger_error',
    'print_r',
    'filter_input',
    'gethostname',
];
$missingCoreRuntimeFuncs = [];
foreach ($requiredCoreRuntimeFuncs as $coreFn) {
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!function_exists($coreFn)) {
        $missingCoreRuntimeFuncs[] = $coreFn;
    }
}
if (count($missingCoreRuntimeFuncs) > 0) {
    $missingCoreFnList = implode('/', $missingCoreRuntimeFuncs);
    $missingCapabilities[] = "runtime({$missingCoreFnList})";
    $capabilityRemediations[] = "Ensure {$missingCoreFnList} are not in disable_functions in {$iniLabel} (required by EspoCRM, Composer, PHPUnit, and check-env.php)";
}
$requiredSessionFuncs = ['session_start', 'session_status', 'session_unset', 'session_cache_limiter', 'session_cache_expire', 'session_destroy', 'session_id', 'session_write_close'];
$missingSessionFuncs = [];
if (!qaExtensionLoadedSafe('session')) {
    $missingSessionFuncs = $requiredSessionFuncs;
} else {
    foreach ($requiredSessionFuncs as $sessionFunc) {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (!function_exists($sessionFunc)) {
            $missingSessionFuncs[] = $sessionFunc;
        }
    }
}
if (count($missingSessionFuncs) > 0) {
    $missingSessionList = implode('/', $missingSessionFuncs);
    $missingCapabilities[] = "session({$missingSessionList})";
    $capabilityRemediations[] = "Ensure ext-session is enabled and {$missingSessionList} are not in disable_functions in {$iniLabel} (required by EspoCRM Core\\Session\\DefaultSession)";
}

$checks[] = [
    'name' => 'PHP Extension Capabilities (BCMath + GD FreeType/PNG/JPG/GIF/WEBP + Core Classes + cURL/DNS/OpenSSL/Net/Password/Random + Session)',
    'category' => 'php',
    'status' => count($missingCapabilities) === 0 ? 'PASS' : 'FAIL',
    'value' => count($missingCapabilities) === 0
        ? 'bcmath(bcadd/bcsub/bcmul/bcdiv/bccomp) + gd FreeType/PNG/JPG/GIF/WEBP(imagettftext/imagepng/imagecreatetruecolor/imagecreatefrompng/imagecreatefromjpeg/imagecreatefromgif/imagecreatefromwebp/imagejpeg/imagegif/imagewebp/imagesavealpha/imagecolorallocatealpha/imagefill/imagecolordeallocate/imagedestroy/imagealphablending/imagettfbbox/imagecopyresampled/imagerotate/imagefilledrectangle) + exif(exif_read_data) + classes(ZipArchive/finfo/FILEINFO_MIME_TYPE/Dom\\HTMLDocument/Dom\\HTMLElement/Dom\\NodeList/Dom\\Attr/Dom\\NamedNodeMap/Dom\\HTMLCollection/Dom\\Text/Dom\\Comment/Dom\\DocumentFragment/PDO/PDOStatement/DOMDocument/DOMXPath/SimpleXMLElement/Phar/XMLWriter/XMLReader/DateTimeZone/DateTimeImmutable/DateTime/DateInterval/DatePeriod/DateInvalidTimeZoneException/DateMalformedStringException/DateMalformedIntervalStringException/Random\\RandomException/ReflectionClass/ReflectionMethod/ReflectionProperty/ReflectionObject/ReflectionFunction/RecursiveDirectoryIterator/RecursiveIteratorIterator/FilesystemIterator/SplFileInfo/Closure/OpenSSLCertificate/OpenSSLAsymmetricKey/PDOException/RuntimeException/GdImage/CurlHandle/Socket/InflateContext/DeflateContext/InvalidArgumentException/LogicException/ValueError/DivisionByZeroError/TypeError/ErrorException/UnexpectedValueException/DomainException/RangeException/OutOfBoundsException/SplFileObject/SplTempFileObject/DirectoryIterator/FilterIterator/RecursiveFilterIterator/IteratorIterator/AppendIterator/RegexIterator/RecursiveRegexIterator/DOMElement/DOMAttr/DOMCharacterData/DOMText/DOMDocumentFragment/DOMNode/DOMNodeList/DOMException/ReflectionParameter/ReflectionNamedType/ReflectionUnionType/ReflectionIntersectionType/ReflectionClassConstant/ReflectionAttribute/ReflectionException/ReflectionEnum/ReflectionEnumUnitCase/ReflectionEnumBackedCase/JsonException/stdClass/Exception/Error/AssertionError/Attribute/Directory/BadMethodCallException/ArrayIterator/ArrayObject/EmptyIterator/SplFixedArray/SplObjectStorage/WeakMap/WeakReference/Generator) + interfaces(ArrayAccess/Iterator/IteratorAggregate/Countable/Traversable/JsonSerializable/BackedEnum/UnitEnum/Stringable/SessionHandlerInterface) + curl(curl_init/curl_setopt/curl_setopt_array/curl_exec/curl_errno/curl_error/curl_getinfo/curl_reset/curl_close/curl_version) + dns(dns_get_record) + openssl(openssl_encrypt/openssl_decrypt/openssl_random_pseudo_bytes/openssl_pkey_get_private/openssl_pkey_get_public/openssl_pkey_get_details/openssl_sign/openssl_verify/openssl_x509_read/openssl_x509_parse/openssl_get_cert_locations/openssl_error_string) + net(inet_pton/inet_ntop) + password(password_hash/password_verify) + random(random_bytes/random_int) + runtime(getopt/php_ini_loaded_file/get_cfg_var/json_encode/json_decode/preg_replace_callback/flock/ini_set/mb_convert_encoding/hash_hmac/get_included_files/realpath/is_dir/preg_match/fclose/filter_var/is_file/is_readable/filesize/file_get_contents/is_writable/file_put_contents/unlink/sys_get_temp_dir/preg_replace/set_error_handler/getenv/fopen/fread/fwrite/mkdir/rmdir/rename/copy/scandir/getcwd/preg_match_all/stream_context_create/spl_autoload_register/php_uname/date_default_timezone_get/version_compare/defined/method_exists/dirname/array_is_list/chr/mb_strlen/mb_check_encoding/mb_strtolower/mb_substr/spl_autoload_unregister/preg_split/preg_quote/restore_error_handler/ctype_digit/ctype_alpha/hash_equals/hash_file/mb_strpos/mb_strtoupper/mb_stripos/mb_trim/mb_str_split/mb_str_pad/mb_ereg_replace/intdiv/chdir/set_include_path/hrtime/ob_start/ob_get_level/ob_end_clean/ob_get_clean/hash/bin2hex/clearstatcache/file_exists/filemtime/parse_url/http_response_code/ord/sprintf/base64_encode/base64_decode/parse_str/http_build_query/header/readfile/pathinfo/basename/fputcsv/fgetcsv/serialize/unserialize/tmpfile/stream_get_meta_data/var_export/gmdate/md5/uniqid/strtr/time/microtime/set_exception_handler/restore_exception_handler/rawurldecode/round/php_ini_scanned_files/usleep/libxml_use_internal_errors/json_last_error/urlencode/urldecode/glob/memory_get_usage/memory_get_peak_usage/class_alias/class_implements/property_exists/call_user_func/error_reporting/libxml_clear_errors/libxml_get_errors/stream_select/stream_set_blocking/fseek/fflush/ftruncate/register_shutdown_function/error_get_last/vsprintf/file/iterator_to_array/rewind/sleep/dir/usort/ksort/str_ends_with/filter_has_var/str_starts_with/str_contains/interface_exists/trait_exists/enum_exists/define/strpos/strrpos/stripos/strcasecmp/get_class/is_scalar/substr_count/get_declared_classes/get_declared_interfaces/get_declared_traits/ini_get/class_exists/extension_loaded/array_map/array_merge/array_filter/array_keys/array_values/array_slice/array_unique/array_diff/array_reverse/array_shift/array_pop/is_subclass_of/str_repeat/sort/array_key_exists/array_fill_keys/array_search/array_unshift/array_intersect/array_walk/spl_object_id/get_object_vars/is_callable/array_flip/array_replace_recursive/array_push/spl_autoload_functions/ucfirst/krsort/func_num_args/lcfirst/htmlspecialchars/array_splice/array_intersect_key/constant/date_default_timezone_set/spl_object_hash/max/get_loaded_extensions/gettype/stream_get_wrappers/abs/chmod/floor/ceil/min/php_sapi_name/strtotime/is_resource/is_int/is_numeric/is_float/is_bool/is_object/is_null/feof/range/end/date/ucwords/func_get_args/intval/strval/floatval/array_merge_recursive/mt_rand/str_pad/pow/hexdec/octdec/str_split/array_reduce/rawurlencode/base_convert/array_diff_key/number_format/nl2br/asort/fgets/touch/uksort/stat/phpversion/dechex/get_debug_type/array_find/array_find_key/iterator_count/is_countable/getimagesize/ob_get_contents/ob_clean/long2ip/crypt/strcmp/sscanf/get_class_methods/mt_getrandmax/addslashes/trigger_error/print_r/filter_input/gethostname) + session(session_start/session_status/session_unset/session_cache_limiter/session_cache_expire/session_destroy/session_id/session_write_close) available'
        : 'Missing: ' . implode(', ', $missingCapabilities),
    'required' => 'bcadd, bcsub, bcmul, bcdiv, bccomp, gd FreeType/PNG/JPG/GIF/WEBP (imagettftext, imagepng, imagecreatetruecolor, imagecreatefrompng/jpeg/gif/webp, imagejpeg/gif/webp, imagesavealpha, imagecolorallocatealpha, imagefill, imagecolordeallocate, imagedestroy, imagealphablending, imagettfbbox, imagecopyresampled, imagerotate, imagefilledrectangle), exif_read_data, ZipArchive, finfo/FILEINFO_MIME_TYPE, Dom\\HTMLDocument::createFromString, Dom\\HTMLElement, Dom\\NodeList, Dom\\Attr, Dom\\NamedNodeMap, Dom\\HTMLCollection, Dom\\Text, Dom\\Comment, Dom\\DocumentFragment, PDO, PDOStatement, DOMDocument, DOMXPath, SimpleXMLElement, Phar, XMLWriter, XMLReader, DateTimeZone, DateTimeImmutable, DateTime, DateInterval, DatePeriod, DateInvalidTimeZoneException, DateMalformedStringException, DateMalformedIntervalStringException, Random\\RandomException, ReflectionClass, ReflectionMethod, ReflectionProperty, ReflectionObject, ReflectionFunction, RecursiveDirectoryIterator, RecursiveIteratorIterator, FilesystemIterator, SplFileInfo, Closure, OpenSSLCertificate, OpenSSLAsymmetricKey, PDOException, RuntimeException, GdImage, CurlHandle, Socket, InflateContext, DeflateContext, InvalidArgumentException, LogicException, ValueError, DivisionByZeroError, TypeError, ErrorException, UnexpectedValueException, DomainException, RangeException, OutOfBoundsException, SplFileObject, SplTempFileObject, DirectoryIterator, FilterIterator, RecursiveFilterIterator, IteratorIterator, AppendIterator, RegexIterator, RecursiveRegexIterator, DOMElement, DOMAttr, DOMCharacterData, DOMText, DOMDocumentFragment, DOMNode, DOMNodeList, DOMException, ReflectionParameter, ReflectionNamedType, ReflectionUnionType, ReflectionIntersectionType, ReflectionClassConstant, ReflectionAttribute, ReflectionException, ReflectionEnum, ReflectionEnumUnitCase, ReflectionEnumBackedCase, JsonException, stdClass, Exception, Error, AssertionError, Attribute, Directory, BadMethodCallException, ArrayIterator, ArrayObject, EmptyIterator, SplFixedArray, SplObjectStorage, WeakMap, WeakReference, Generator, ArrayAccess, Iterator, IteratorAggregate, Countable, Traversable, JsonSerializable, BackedEnum, UnitEnum, Stringable, SessionHandlerInterface, curl_init/setopt/setopt_array/exec/errno/error/getinfo/reset/close/version, dns_get_record, openssl_encrypt/decrypt/random_pseudo_bytes/pkey_get_private/pkey_get_public/pkey_get_details/sign/verify, openssl_x509_read, openssl_x509_parse, openssl_get_cert_locations, openssl_error_string, inet_pton, inet_ntop, password_hash, password_verify, random_bytes, random_int, getopt, php_ini_loaded_file, get_cfg_var, json_encode, json_decode, preg_replace_callback, flock, ini_set, mb_convert_encoding, hash_hmac, get_included_files, realpath, is_dir, preg_match, fclose, filter_var, is_file, is_readable, filesize, file_get_contents, is_writable, file_put_contents, unlink, sys_get_temp_dir, preg_replace, set_error_handler, getenv, fopen, fread, fwrite, mkdir, rmdir, rename, copy, scandir, getcwd, preg_match_all, stream_context_create, spl_autoload_register, php_uname, date_default_timezone_get, version_compare, defined, method_exists, dirname, array_is_list, chr, mb_strlen, mb_check_encoding, mb_strtolower, mb_substr, spl_autoload_unregister, preg_split, preg_quote, restore_error_handler, ctype_digit, ctype_alpha, hash_equals, hash_file, mb_strpos, mb_strtoupper, mb_stripos, mb_trim, mb_str_split, mb_str_pad, mb_ereg_replace, intdiv, chdir, set_include_path, hrtime, ob_start, ob_get_level, ob_end_clean, ob_get_clean, hash, bin2hex, clearstatcache, file_exists, filemtime, parse_url, http_response_code, ord, sprintf, base64_encode, base64_decode, parse_str, http_build_query, header, readfile, pathinfo, basename, fputcsv, fgetcsv, serialize, unserialize, tmpfile, stream_get_meta_data, var_export, gmdate, md5, uniqid, strtr, time, microtime, set_exception_handler, restore_exception_handler, rawurldecode, round, php_ini_scanned_files, usleep, libxml_use_internal_errors, json_last_error, urlencode, urldecode, glob, memory_get_usage, memory_get_peak_usage, class_alias, class_implements, property_exists, call_user_func, error_reporting, libxml_clear_errors, libxml_get_errors, stream_select, stream_set_blocking, fseek, fflush, ftruncate, register_shutdown_function, error_get_last, vsprintf, file, iterator_to_array, rewind, sleep, dir, usort, ksort, str_ends_with, filter_has_var, str_starts_with, str_contains, interface_exists, trait_exists, enum_exists, define, strpos, strrpos, stripos, strcasecmp, get_class, is_scalar, substr_count, get_declared_classes, get_declared_interfaces, get_declared_traits, ini_get, class_exists, extension_loaded, array_map, array_merge, array_filter, array_keys, array_values, array_slice, array_unique, array_diff, array_reverse, array_shift, array_pop, is_subclass_of, str_repeat, sort, array_key_exists, array_fill_keys, array_search, array_unshift, array_intersect, array_walk, spl_object_id, get_object_vars, is_callable, array_flip, array_replace_recursive, array_push, spl_autoload_functions, ucfirst, krsort, func_num_args, lcfirst, htmlspecialchars, array_splice, array_intersect_key, constant, date_default_timezone_set, spl_object_hash, max, get_loaded_extensions, gettype, stream_get_wrappers, abs, chmod, floor, ceil, min, php_sapi_name, strtotime, is_resource, is_int, is_numeric, is_float, is_bool, is_object, is_null, feof, range, end, date, ucwords, func_get_args, intval, strval, floatval, array_merge_recursive, mt_rand, str_pad, pow, hexdec, octdec, str_split, array_reduce, rawurlencode, base_convert, array_diff_key, number_format, nl2br, asort, fgets, touch, uksort, stat, phpversion, dechex, get_debug_type, array_find, array_find_key, iterator_count, is_countable, getimagesize, ob_get_contents, ob_clean, long2ip, crypt, strcmp, sscanf, get_class_methods, mt_getrandmax, addslashes, trigger_error, print_r, filter_input, gethostname, session_start/status/unset/cache_limiter/cache_expire/destroy/id/write_close',
    'remediation' => implode('; ', $capabilityRemediations),
];

// 3. Recommended PHP Extensions
$recommendedExtensions = ['intl'];
$missingRecommended = [];
foreach ($recommendedExtensions as $ext) {
    if (!qaExtensionLoadedSafe($ext)) {
        $missingRecommended[] = $ext;
    }
}

$missingRecommendedDirectives = [];
foreach ($missingRecommended as $recExt) {
    $missingRecommendedDirectives[] = "extension={$recExt}";
}
$checks[] = [
    'name' => 'PHP Recommended Extensions',
    'category' => 'php',
    'status' => count($missingRecommended) === 0 ? 'PASS' : 'WARN',
    'value' => count($missingRecommended) === 0
        ? 'All ' . count($recommendedExtensions) . ' loaded'
        : 'Missing: ' . implode(', ', $missingRecommended),
    'required' => implode(', ', $recommendedExtensions),
    'remediation' => count($missingRecommended) === 0
        ? ''
        : 'Enable ' . implode(', ', $missingRecommendedDirectives) . " in {$iniLabel}.",
];

// 3b. Required PHP process & env functions (used by Symfony Process / multi-process QA suite, Windows Tester robocopy mirror & NO_PROXY loopback isolation)
$requiredProcFunctions = ['proc_open', 'proc_close', 'proc_get_status', 'proc_terminate', 'getmypid', 'escapeshellarg', 'putenv'];
$missingProcFunctions = [];
foreach ($requiredProcFunctions as $fn) {
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!function_exists($fn)) {
        $missingProcFunctions[] = $fn;
    }
}
$allProcEnabled = count($missingProcFunctions) === 0;
$checks[] = [
    'name' => 'PHP Process Functions (proc_*, getmypid, escapeshellarg, putenv)',
    'category' => 'php',
    'status' => $allProcEnabled ? 'PASS' : 'FAIL',
    'value' => $allProcEnabled
        ? 'All ' . count($requiredProcFunctions) . ' enabled (' . implode(', ', $requiredProcFunctions) . ')'
        : 'Disabled: ' . implode(', ', $missingProcFunctions),
    'required' => implode(', ', $requiredProcFunctions) . ' enabled',
    'remediation' => $allProcEnabled
        ? ''
        : 'Remove ' . implode(', ', $missingProcFunctions)
            . " from disable_functions in {$iniLabel} (required by Symfony Process / multi-process concurrency tests, Tester.php, and NO_PROXY loopback env isolation).",
];

// 3c. Required PHP loopback socket functions & ephemeral 127.0.0.1 bind+connect probe
//     (used by real loopback HttpClient::send() SSRF/redirect/timeout tests & T53/T55 harness probes)
$requiredLoopbackSocketFunctions = [
    'stream_socket_server',
    'stream_socket_accept',
    'stream_socket_get_name',
    'fsockopen',
    'stream_set_timeout',
    'stream_get_contents',
];
$missingLoopbackSocketFunctions = [];
foreach ($requiredLoopbackSocketFunctions as $fn) {
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!function_exists($fn)) {
        $missingLoopbackSocketFunctions[] = $fn;
    }
}
$loopbackBindOk = false;
$loopbackBindDetail = '';
if (count($missingLoopbackSocketFunctions) === 0) {
    $lbErrno = 0;
    $lbErrstr = '';
    $lbSock = @stream_socket_server('tcp://127.0.0.1:0', $lbErrno, $lbErrstr);
    if (qaIsResourceSafe($lbSock)) {
        try {
            $lbName = @stream_socket_get_name($lbSock, false);
            if (is_string($lbName) && qaStrContainsSafe($lbName, ':')) {
                $lbColonPos = qaStrrposSafe($lbName, ':');
                $lbPort = $lbColonPos !== false ? (int) substr($lbName, $lbColonPos + 1) : 0;
                $cErrno = 0;
                $cErrstr = '';
                $cSock = @fsockopen('127.0.0.1', $lbPort, $cErrno, $cErrstr, 0.5);
                if (qaIsResourceSafe($cSock)) {
                    @stream_set_timeout($cSock, 0, 200_000);
                    if (function_exists('fclose')) {
                        @fclose($cSock);
                    }
                    $loopbackBindOk = true;
                    $loopbackBindDetail = $lbName;
                } else {
                    $loopbackBindDetail = "loopback fsockopen(127.0.0.1:{$lbPort}) failed (errno={$cErrno}: " . ($cErrstr !== '' ? $cErrstr : 'unknown error') . ')';
                }
            } else {
                $loopbackBindDetail = 'stream_socket_get_name() failed to resolve bound ephemeral loopback address';
            }
        } finally {
            if (function_exists('fclose')) {
                @fclose($lbSock);
            }
        }
    } else {
        $loopbackBindDetail = "tcp://127.0.0.1:0 bind failed (errno={$lbErrno}: " . ($lbErrstr !== '' ? $lbErrstr : 'unknown error') . ')';
    }
}
$loopbackSocketOk = count($missingLoopbackSocketFunctions) === 0 && $loopbackBindOk;
$checks[] = [
    'name' => 'PHP Loopback Socket Functions (stream_socket_server, stream_socket_accept, stream_socket_get_name, fsockopen, stream_set_timeout, stream_get_contents)',
    'category' => 'php',
    'status' => $loopbackSocketOk ? 'PASS' : 'FAIL',
    'value' => count($missingLoopbackSocketFunctions) > 0
        ? 'Disabled: ' . implode(', ', $missingLoopbackSocketFunctions)
        : ($loopbackBindOk
            ? 'All ' . count($requiredLoopbackSocketFunctions) . " enabled + ephemeral bind/connect OK ({$loopbackBindDetail})"
            : 'Bind/connect probe failed: ' . $loopbackBindDetail),
    'required' => implode(', ', $requiredLoopbackSocketFunctions) . ' enabled & tcp://127.0.0.1:0 bindable/connectable',
    'remediation' => count($missingLoopbackSocketFunctions) > 0
        ? 'Remove ' . implode(', ', $missingLoopbackSocketFunctions)
            . " from disable_functions in {$iniLabel} (required by real loopback HttpClient::send() SSRF/redirect tests and T53/T55 harness probes)."
        : ($loopbackBindOk
            ? ''
            : 'Allow PHP to bind and connect to ephemeral local loopback sockets (tcp://127.0.0.1:0) in OS firewall/sandbox (required by real loopback HttpClient::send() tests); also ensure NO_PROXY/no_proxy includes 127.0.0.1,localhost when HTTP_PROXY is set.'),
];

// 4. php.ini: memory_limit
$rawMemoryLimit = (string) qaIniGetSafe('memory_limit');
$memoryBytes = parseIniBytes($rawMemoryLimit);
$minMemoryBytes = 256 * 1024 * 1024;
$recMemoryBytes = 1024 * 1024 * 1024;

if ($memoryBytes === -1 || ($memoryBytes !== null && $memoryBytes >= $recMemoryBytes)) {
    $memStatus = 'PASS';
    $memRemediation = '';
} elseif ($memoryBytes !== null && $memoryBytes >= $minMemoryBytes) {
    $memStatus = 'WARN';
    $memRemediation = "Set memory_limit = 1024M in {$iniLabel} for full PHPUnit integration suites (minimum 256M is met).";
} else {
    $memStatus = 'FAIL';
    $memRemediation = "Set memory_limit = 1024M (minimum 256M) in {$iniLabel}.";
}

$checks[] = [
    'name' => 'PHP memory_limit',
    'category' => 'php-ini',
    'status' => $memStatus,
    'value' => $rawMemoryLimit !== '' ? $rawMemoryLimit : '(unset)',
    'required' => '>=256M (recommend 1024M)',
    'remediation' => $memRemediation,
];

// 5. php.ini: post_max_size
$rawPostMax = (string) qaIniGetSafe('post_max_size');
$postMaxBytes = parseIniBytes($rawPostMax);
$minPostBytes = 20 * 1024 * 1024;
$postOk = ($postMaxBytes === 0) || ($postMaxBytes !== null && $postMaxBytes >= $minPostBytes);

$checks[] = [
    'name' => 'PHP post_max_size',
    'category' => 'php-ini',
    'status' => $postOk ? 'PASS' : 'WARN',
    'value' => $rawPostMax !== '' ? $rawPostMax : '(unset)',
    'required' => '>=20M',
    'remediation' => $postOk ? '' : "Set post_max_size = 50M (minimum 20M) in {$iniLabel}.",
];

// 6. php.ini: upload_max_filesize (unlike post_max_size, 0 means 0 bytes allowed, not unlimited)
$rawUploadMax = (string) qaIniGetSafe('upload_max_filesize');
$uploadMaxBytes = parseIniBytes($rawUploadMax);
$minUploadBytes = 20 * 1024 * 1024;
$uploadOk = ($uploadMaxBytes !== null && $uploadMaxBytes >= $minUploadBytes);

$checks[] = [
    'name' => 'PHP upload_max_filesize',
    'category' => 'php-ini',
    'status' => $uploadOk ? 'PASS' : 'WARN',
    'value' => $rawUploadMax !== '' ? $rawUploadMax : '(unset)',
    'required' => '>=20M',
    'remediation' => $uploadOk ? '' : "Set upload_max_filesize = 50M (minimum 20M) in {$iniLabel}.",
];

// 6b. php.ini: max_execution_time & max_input_time (read via get_cfg_var() because CLI overrides ini_get)
$cfgExecTime = function_exists('get_cfg_var') ? get_cfg_var('max_execution_time') : false;
$execTimeCheck = evaluatePhpWebTimeoutIni(
    is_string($cfgExecTime) ? $cfgExecTime : false,
    'PHP max_execution_time (php.ini)',
    180,
    $iniLabel,
    true,
);
$checks[] = $execTimeCheck;
$cfgInputTime = function_exists('get_cfg_var') ? get_cfg_var('max_input_time') : false;
$checks[] = evaluatePhpWebTimeoutIni(
    is_string($cfgInputTime) ? $cfgInputTime : false,
    'PHP max_input_time (php.ini)',
    180,
    $iniLabel,
    false,
    $execTimeCheck,
);

// 7. php.ini: date.timezone (explicitly set, valid IANA identifier, UTC recommended)
$rawTimezone = trim((string) qaIniGetSafe('date.timezone'));
$dateTimeZoneAvailable = qaClassExistsSafe('DateTimeZone', false) && !in_array('datetimezone', $disabledClasses, true);
$validIdentifiers = $dateTimeZoneAvailable ? DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC) : [];
if (!$dateTimeZoneAvailable) {
    $tzStatus = 'FAIL';
    $tzValue = ($rawTimezone !== '' ? "{$rawTimezone} " : '') . '(DateTimeZone disabled)';
    $tzRemediation = "Remove DateTimeZone from disable_classes in {$iniLabel} so IANA timezone validation and EspoCRM date handling work.";
} elseif ($rawTimezone === '') {
    $tzStatus = 'WARN';
    $effectiveTzLabel = function_exists('date_default_timezone_get')
        ? date_default_timezone_get()
        : 'unknown (date_default_timezone_get disabled)';
    $tzValue = "(unset; effective={$effectiveTzLabel})";
    $tzRemediation = "Explicitly set date.timezone = UTC in {$iniLabel} (see docs/WINDOWS.md).";
} elseif (in_array($rawTimezone, $validIdentifiers, true)) {
    $isUtcTz = in_array(strtoupper($rawTimezone), ['UTC', 'ETC/UTC'], true);
    if ($isUtcTz) {
        $tzStatus = 'PASS';
        $tzValue = $rawTimezone;
        $tzRemediation = '';
    } else {
        $tzStatus = 'WARN';
        $tzValue = "{$rawTimezone} (non-UTC)";
        $tzRemediation = "Set date.timezone = UTC in {$iniLabel} (see docs/WINDOWS.md) to avoid timezone-sensitive test drift.";
    }
} else {
    $tzStatus = 'FAIL';
    $tzValue = $rawTimezone;
    $tzRemediation = "Invalid IANA timezone '{$rawTimezone}'. Set date.timezone = UTC in {$iniLabel}.";
}

$checks[] = [
    'name' => 'PHP date.timezone',
    'category' => 'php-ini',
    'status' => $tzStatus,
    'value' => $tzValue,
    'required' => 'UTC (explicit valid IANA timezone; non-UTC warns)',
    'remediation' => $tzRemediation,
];

// 7a. php.ini: allow_url_fopen (required by Composer HTTPS/Packagist transport)
$rawAllowUrlFopen = qaIniGetSafe('allow_url_fopen');
$allowUrlFopenOn = qaParseBoolIni($rawAllowUrlFopen);
$checks[] = [
    'name' => 'PHP allow_url_fopen',
    'category' => 'php-ini',
    'status' => $allowUrlFopenOn ? 'PASS' : 'FAIL',
    'value' => $allowUrlFopenOn ? 'On' : 'Off (' . (is_string($rawAllowUrlFopen) && $rawAllowUrlFopen !== '' ? $rawAllowUrlFopen : '0') . ')',
    'required' => 'On (required by Composer)',
    'remediation' => $allowUrlFopenOn ? '' : "Set allow_url_fopen = On in {$iniLabel} (required by Composer).",
];

// 7a2. php.ini: file_uploads, max_file_uploads & enable_post_data_reading (required for HTTP multipart uploads & form POST)
$rawFileUploads = qaIniGetSafe('file_uploads');
$fileUploadsOn = qaParseBoolIni($rawFileUploads);
$rawMaxFileUploads = trim((string) qaIniGetSafe('max_file_uploads'));
$maxFileUploadsVal = qaParseIniSignedInt($rawMaxFileUploads);
$maxFileUploadsOk = $maxFileUploadsVal !== null && $maxFileUploadsVal >= 20;
$rawEnablePostReading = qaIniGetSafe('enable_post_data_reading');
$enablePostReadingOn = qaParseBoolIni($rawEnablePostReading);
$uploadIniIssues = [];
if (!$fileUploadsOn) {
    $uploadIniIssues[] = 'file_uploads=Off (' . (is_string($rawFileUploads) && $rawFileUploads !== '' ? $rawFileUploads : '0') . ')';
}
if (!$maxFileUploadsOk) {
    $uploadIniIssues[] = 'max_file_uploads=' . ($rawMaxFileUploads !== '' ? $rawMaxFileUploads : '0') . ' (expected >= 20)';
}
if (!$enablePostReadingOn) {
    $uploadIniIssues[] = 'enable_post_data_reading=Off (' . (is_string($rawEnablePostReading) && $rawEnablePostReading !== '' ? $rawEnablePostReading : '0') . ')';
}
$fileUploadsAllOk = count($uploadIniIssues) === 0;
$checks[] = [
    'name' => 'PHP file_uploads',
    'category' => 'php-ini',
    'status' => $fileUploadsAllOk ? 'PASS' : 'FAIL',
    'value' => $fileUploadsAllOk ? "On (max_file_uploads={$rawMaxFileUploads}, enable_post_data_reading=On)" : implode('; ', $uploadIniIssues),
    'required' => 'file_uploads = On, max_file_uploads >= 20, and enable_post_data_reading = On (required for HTTP multipart uploads & form POST)',
    'remediation' => $fileUploadsAllOk ? '' : "Set file_uploads = On, max_file_uploads = 20 (or higher), and enable_post_data_reading = On in {$iniLabel} (required for HTTP file uploads and Slim ServerRequestFactory).",
];

// 7a3. php.ini: CLI & cli-server OPcache (restrict_api emits un-silenced E_WARNING on opcache_invalidate()
//      even when enable=0/enable_cli=0; enable_cli=1 + validate_timestamps=0 / file_cache_only breaks cache invalidation)
$opcacheLoaded = qaExtensionLoadedSafe('Zend OPcache');
$rawOpcacheEnable = $opcacheLoaded ? qaIniGetSafe('opcache.enable') : false;
$rawOpcacheCli = $opcacheLoaded ? qaIniGetSafe('opcache.enable_cli') : false;
$rawOpcacheValidate = $opcacheLoaded ? qaIniGetSafe('opcache.validate_timestamps') : false;
$rawOpcacheRestrictApi = $opcacheLoaded ? trim((string) qaIniGetSafe('opcache.restrict_api')) : '';
$rawOpcacheFileCacheOnly = $opcacheLoaded ? qaIniGetSafe('opcache.file_cache_only') : false;
$opcacheEnabled = $opcacheLoaded && qaParseBoolIni($rawOpcacheEnable);
$opcacheCliSettingOn = $opcacheLoaded && qaParseBoolIni($rawOpcacheCli);
$opcacheCliActive = $opcacheEnabled && $opcacheCliSettingOn;
$opcacheValidateOn = $opcacheLoaded && qaParseBoolIni($rawOpcacheValidate);
$opcacheFileCacheOnlyOn = $opcacheLoaded && qaParseBoolIni($rawOpcacheFileCacheOnly);
$opcacheRestrictApiSet = $opcacheLoaded && $rawOpcacheRestrictApi !== '';
$opcacheUnsafeReasons = [];
if ($opcacheRestrictApiSet) {
    $opcacheUnsafeReasons[] = "restrict_api={$rawOpcacheRestrictApi}";
}
if ($opcacheEnabled) {
    if (!$opcacheValidateOn) {
        $opcacheUnsafeReasons[] = 'validate_timestamps=Off';
    }
    if ($opcacheFileCacheOnlyOn) {
        $opcacheUnsafeReasons[] = 'file_cache_only=On';
    }
}
if ($opcacheRestrictApiSet) {
    $opCliStatus = 'FAIL';
    $opCliPrefix = $opcacheCliActive
        ? 'enable_cli=On'
        : ($opcacheEnabled ? 'enable=On, enable_cli=Off' : ('enable=Off, enable_cli=' . ($opcacheCliSettingOn ? 'On' : 'Off')));
    $opCliValue = $opCliPrefix . ', ' . implode(', ', $opcacheUnsafeReasons);
    $opCliRemediation = "Clear opcache.restrict_api = '' in {$iniLabel}; PHP's Zend OPcache emits un-silenced PHP Warning on EspoCRM's opcache_invalidate() calls even when opcache.enable = 0 / opcache.enable_cli = 0 (QA runners also pass -d opcache.restrict_api=).";
} elseif (!$opcacheCliActive) {
    if ($opcacheEnabled && $opcacheUnsafeReasons !== []) {
        $opCliStatus = 'WARN';
        $opCliValue = 'enable=On, enable_cli=Off, ' . implode(', ', $opcacheUnsafeReasons);
        $opCliRemediation = 'Zend OPcache is disabled on CLI but enabled for web/cli-server with ' . implode(', ', $opcacheUnsafeReasons) . " in {$iniLabel}; QA php -S injects -d opcache.enable=0 -d opcache.restrict_api=, and for manual runs ensure opcache.validate_timestamps = 1, opcache.restrict_api = '', and opcache.file_cache_only = 0.";
    } else {
        $opCliStatus = 'PASS';
        $opCliValue = $opcacheLoaded
            ? ($opcacheEnabled ? 'Zend OPcache loaded (enable_cli=Off)' : 'Zend OPcache loaded (enable=Off)')
            : 'Zend OPcache not loaded on CLI';
        $opCliRemediation = '';
    }
} elseif ($opcacheUnsafeReasons !== []) {
    $opCliStatus = 'FAIL';
    $opCliValue = 'enable_cli=On, ' . implode(', ', $opcacheUnsafeReasons);
    $opCliRemediation = "Set opcache.enable_cli = 0 (or ensure opcache.validate_timestamps = 1, opcache.restrict_api = '', and opcache.file_cache_only = 0) in {$iniLabel}; otherwise OPcache invalidation fails and serves stale data/config.php across test resets.";
} else {
    $opCliStatus = 'WARN';
    $opCliValue = 'enable_cli=On, validate_timestamps=On';
    $opCliRemediation = "Set opcache.enable_cli = 0 in {$iniLabel} to avoid opcache.file_update_protection staleness on rapid config writes during CLI integration tests.";
}
$checks[] = [
    'name' => 'PHP CLI OPcache',
    'category' => 'php-ini',
    'status' => $opCliStatus,
    'value' => $opCliValue,
    'required' => 'opcache.enable_cli=Off and opcache.restrict_api empty (non-empty restrict_api always fails; enable_cli=On with validate_timestamps=Off or file_cache_only=On fails; enable_cli=On with validate_timestamps=On or enable=On/enable_cli=Off with unsafe flags warns)',
    'remediation' => $opCliRemediation,
];

// 7b. php.ini / TLS CA Bundle (openssl.cafile / curl.cainfo / SSL_CERT_FILE / default cert locations)
function qaValidatePemCaBundleFile(string $path): ?string
{
    if (!function_exists('is_file') || !function_exists('is_readable') || !function_exists('filesize') || !function_exists('file_get_contents')) {
        return 'cannot inspect CA bundle file (is_file/is_readable/filesize/file_get_contents disabled)';
    }
    if (!@is_file($path) || !@is_readable($path)) {
        return 'not found or unreadable';
    }

    $size = @filesize($path);
    if ($size === false || $size <= 0) {
        return 'file is empty (0 bytes)';
    }

    $raw = @file_get_contents($path);
    if (!is_string($raw) || trim($raw) === '') {
        return 'file is empty or unreadable';
    }

    if (!qaStrContainsSafe($raw, '-----BEGIN CERTIFICATE-----')) {
        return 'does not contain a PEM certificate (-----BEGIN CERTIFICATE-----)';
    }

    $beginCount = qaCountSubstringOccurrences($raw, '-----BEGIN CERTIFICATE-----');
    $endCount = qaCountSubstringOccurrences($raw, '-----END CERTIFICATE-----');
    $pemBlocks = qaExtractPemCertBlocks($raw);
    if (count($pemBlocks) === 0) {
        return 'does not contain a complete PEM certificate block';
    }
    if ($beginCount !== $endCount || $beginCount !== count($pemBlocks)) {
        return "contains truncated or malformed PEM certificate block(s) (BEGIN={$beginCount}, END={$endCount}, complete=" . count($pemBlocks) . ')';
    }

    if (qaExtensionLoadedSafe('openssl')) {
        if (!function_exists('openssl_x509_read')) {
            return 'cannot validate X.509 PEM certificate (openssl_x509_read is disabled)';
        }
        if (qaIsClassDisabledInIni('OpenSSLCertificate') || !qaClassExistsSafe('OpenSSLCertificate', false)) {
            return 'cannot validate X.509 PEM certificate (OpenSSLCertificate class is disabled)';
        }
        foreach ($pemBlocks as $idx => $pemBlock) {
            if (@openssl_x509_read($pemBlock) === false) {
                $blockNum = $idx + 1;
                return "contains an invalid/unparseable X.509 PEM certificate (block #{$blockNum})";
            }
        }
    }

    return null;
}

/**
 * Pure-PHP closure-free parser for OpenSSL subject-hashed CA filenames `<8-hex>.0`.
 */
function qaParseHashedCaFilename(string $entry, bool $caseInsensitive): ?string
{
    if (strlen($entry) !== 10 || $entry[8] !== '.' || $entry[9] !== '0') {
        return null;
    }
    for ($i = 0; $i < 8; $i++) {
        $ch = $entry[$i];
        $ok = ($ch >= '0' && $ch <= '9')
            || ($ch >= 'a' && $ch <= 'f')
            || ($caseInsensitive && $ch >= 'A' && $ch <= 'F');
        if (!$ok) {
            return null;
        }
    }

    return strtolower(substr($entry, 0, 8));
}

function qaValidatePemCaBundleDir(string $dir): ?string
{
    if (!function_exists('is_dir') || !function_exists('is_readable') || !function_exists('scandir') || !function_exists('is_file') || !function_exists('file_get_contents')) {
        return 'cannot inspect CA bundle directory (filesystem functions disabled)';
    }
    if (!@is_dir($dir) || !@is_readable($dir)) {
        return 'directory not found or unreadable';
    }

    $dirEntries = @scandir($dir);
    if (!is_array($dirEntries)) {
        return 'directory could not be scanned';
    }

    if (qaExtensionLoadedSafe('openssl') && !function_exists('openssl_x509_parse')) {
        return 'cannot verify X.509 subject hashes (openssl_x509_parse is disabled)';
    }
    $hasOpenSslParse = qaExtensionLoadedSafe('openssl') && function_exists('openssl_x509_parse');
    // OpenSSL X509_LOOKUP_hash_dir (crypto/x509/by_dir.c) probes "%08lx.%d" starting at k=0 and
    // stops immediately if .0 is missing; lowercase hex is required on case-sensitive POSIX filesystems.
    $hashCaseInsensitive = PHP_OS_FAMILY === 'Windows';
    foreach ($dirEntries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $expectedHash = qaParseHashedCaFilename($entry, $hashCaseInsensitive);
        if ($expectedHash === null) {
            continue;
        }
        $fullPath = $dir . DIRECTORY_SEPARATOR . $entry;
        if (!@is_file($fullPath) || qaValidatePemCaBundleFile($fullPath) !== null) {
            continue;
        }
        if ($hasOpenSslParse) {
            $raw = @file_get_contents($fullPath);
            $certBlocks = is_string($raw) ? qaExtractPemCertBlocks($raw) : [];
            if (count($certBlocks) === 0) {
                continue;
            }
            $hashMatched = false;
            foreach ($certBlocks as $pemBlock) {
                $parsed = @openssl_x509_parse($pemBlock);
                $subjectHash = is_array($parsed) && is_string($parsed['hash'] ?? null) ? $parsed['hash'] : '';
                if ($subjectHash !== '' && strtolower($subjectHash) === $expectedHash) {
                    $hashMatched = true;
                    break;
                }
            }
            if (!$hashMatched) {
                continue;
            }
        }
        return null;
    }

    return 'contains no OpenSSL subject-hashed X.509 PEM certificate (<8-hex>.0; run openssl rehash or set SSL_CERT_FILE / openssl.cafile / curl.cainfo)';
}

$rawOpenSslCaFile = trim((string) qaIniGetSafe('openssl.cafile'));
$rawOpenSslCaPath = trim((string) qaIniGetSafe('openssl.capath'));
$rawCurlCaInfo = trim((string) qaIniGetSafe('curl.cainfo'));
$envSslCertFile = qaGetenvSafe('SSL_CERT_FILE');
$rawSslCertFile = is_string($envSslCertFile) ? trim($envSslCertFile) : '';
$envSslCertDir = qaGetenvSafe('SSL_CERT_DIR');
$rawSslCertDir = is_string($envSslCertDir) ? trim($envSslCertDir) : '';

$caErrors = [];
$hasValidOpenSslCa = false;
$hasValidCurlCa = false;
$resolvedCaSource = '';

if ($rawOpenSslCaFile !== '') {
    $openSslErr = qaValidatePemCaBundleFile($rawOpenSslCaFile);
    if ($openSslErr === null) {
        $hasValidOpenSslCa = true;
        $hasValidCurlCa = true; // PHP 8.x cURL falls back to openssl.cafile when curl.cainfo is empty
        $resolvedCaSource = "openssl.cafile={$rawOpenSslCaFile}";
    } else {
        $caErrors[] = "openssl.cafile='{$rawOpenSslCaFile}' {$openSslErr}";
    }
}

if ($rawOpenSslCaPath !== '') {
    $openSslCaPathErr = qaValidatePemCaBundleDir($rawOpenSslCaPath);
    if ($openSslCaPathErr === null) {
        $hasValidOpenSslCa = true;
        // Note: On Windows, php_curl.dll only falls back to openssl.cafile (it ignores openssl.capath),
        // so openssl.capath alone MUST NOT mark $hasValidCurlCa = true.
        $resolvedCaSource = $resolvedCaSource !== ''
            ? "{$resolvedCaSource}, openssl.capath={$rawOpenSslCaPath}"
            : "openssl.capath={$rawOpenSslCaPath}";
    } else {
        $caErrors[] = "openssl.capath='{$rawOpenSslCaPath}' {$openSslCaPathErr}";
    }
}

if ($rawCurlCaInfo !== '') {
    $curlErr = qaValidatePemCaBundleFile($rawCurlCaInfo);
    if ($curlErr === null) {
        $hasValidCurlCa = true;
        if ($resolvedCaSource !== '') {
            $resolvedCaSource .= ", curl.cainfo={$rawCurlCaInfo}";
        } else {
            $resolvedCaSource = "curl.cainfo={$rawCurlCaInfo}";
        }
    } else {
        $caErrors[] = "curl.cainfo='{$rawCurlCaInfo}' {$curlErr}";
    }
}

if ($rawSslCertFile !== '') {
    $envCaErr = qaValidatePemCaBundleFile($rawSslCertFile);
    if ($envCaErr === null) {
        $hasValidOpenSslCa = true;
        $hasValidCurlCa = true;
        $resolvedCaSource = $resolvedCaSource !== ''
            ? "{$resolvedCaSource}, SSL_CERT_FILE={$rawSslCertFile}"
            : "SSL_CERT_FILE={$rawSslCertFile}";
    } else {
        $caErrors[] = "SSL_CERT_FILE='{$rawSslCertFile}' {$envCaErr}";
    }
}

if ($rawSslCertDir !== '') {
    $dirParts = [];
    foreach (explode(PATH_SEPARATOR, $rawSslCertDir) as $rawDirPart) {
        $trimmedDirPart = trim($rawDirPart);
        if ($trimmedDirPart !== '') {
            $dirParts[] = $trimmedDirPart;
        }
    }
    if ($dirParts === []) {
        $caErrors[] = "SSL_CERT_DIR='{$rawSslCertDir}' contains no directory paths";
    } else {
        $validDirs = [];
        foreach ($dirParts as $dirPart) {
            $envCaDirErr = qaValidatePemCaBundleDir($dirPart);
            if ($envCaDirErr === null) {
                $validDirs[] = $dirPart;
            } else {
                $caErrors[] = "SSL_CERT_DIR='{$dirPart}' {$envCaDirErr}";
            }
        }
        if ($validDirs !== []) {
            $hasValidOpenSslCa = true;
            $hasValidCurlCa = true;
            $dirJoined = implode(PATH_SEPARATOR, $validDirs);
            $resolvedCaSource = $resolvedCaSource !== ''
                ? "{$resolvedCaSource}, SSL_CERT_DIR={$dirJoined}"
                : "SSL_CERT_DIR={$dirJoined}";
        }
    }
}

$defaultCaFileExists = false;
$defaultCaDirExists = false;
$defaultCaFile = '';
if (qaExtensionLoadedSafe('openssl') && function_exists('openssl_get_cert_locations')) {
    $certLoc = openssl_get_cert_locations();
    $defaultCaFile = is_string($certLoc['default_cert_file'] ?? null) ? $certLoc['default_cert_file'] : '';
    $defaultCaFileExists = $defaultCaFile !== '' && qaValidatePemCaBundleFile($defaultCaFile) === null;
    $defaultCaDir = is_string($certLoc['default_cert_dir'] ?? null) ? $certLoc['default_cert_dir'] : '';
    $defaultCaDirExists = $defaultCaDir !== '' && qaValidatePemCaBundleDir($defaultCaDir) === null;
    if ($defaultCaFileExists || $defaultCaDirExists) {
        $hasValidOpenSslCa = true;
        $hasValidCurlCa = true;
        if ($resolvedCaSource === '') {
            $resolvedCaSource = $defaultCaFileExists ? "default={$defaultCaFile}" : "default_dir={$defaultCaDir}";
        }
    }
}

if ($caErrors !== []) {
    $caStatus = 'FAIL';
    $caValue = implode('; ', $caErrors);
    $caRemediation = "Download cacert.pem (https://curl.se/ca/cacert.pem) and set valid readable paths for openssl.cafile and curl.cainfo in {$iniLabel} (see docs/WINDOWS.md).";
} elseif (!$hasValidOpenSslCa || (PHP_OS_FAMILY === 'Windows' && !$hasValidCurlCa)) {
    $caStatus = 'FAIL';
    $curlCapathNote = ($hasValidOpenSslCa && PHP_OS_FAMILY === 'Windows' && !$hasValidCurlCa && $rawOpenSslCaPath !== '')
        ? ' [Windows php_curl.dll ignores openssl.capath; configure curl.cainfo, openssl.cafile, or SSL_CERT_FILE]'
        : '';
    $caValue = 'missing (openssl.cafile=' . ($rawOpenSslCaFile !== '' ? $rawOpenSslCaFile : '(unset)')
        . ', openssl.capath=' . ($rawOpenSslCaPath !== '' ? $rawOpenSslCaPath : '(unset)')
        . ', curl.cainfo=' . ($rawCurlCaInfo !== '' ? $rawCurlCaInfo : '(unset)')
        . ', default_cert_file=' . ($defaultCaFile !== '' ? $defaultCaFile : '(none)') . ' missing)' . $curlCapathNote;
    $caRemediation = PHP_OS_FAMILY === 'Windows'
        ? "Windows PHP zip ships without a default CA bundle and php_curl.dll ignores openssl.capath; Composer and HTTPS cURL calls will fail TLS verification. Download cacert.pem (https://curl.se/ca/cacert.pem) to <php-dir>/extras/ssl/cacert.pem and set openssl.cafile and curl.cainfo in {$iniLabel} (see docs/WINDOWS.md)."
        : "No readable TLS CA bundle found; Composer and HTTPS cURL calls will fail TLS verification. Install system ca-certificates or download cacert.pem (https://curl.se/ca/cacert.pem) and set openssl.cafile / curl.cainfo in {$iniLabel} (or SSL_CERT_FILE).";
} else {
    $caStatus = 'PASS';
    $caValue = $resolvedCaSource;
    $caRemediation = '';
}

$checks[] = [
    'name' => 'PHP TLS CA Bundle',
    'category' => 'php-ini',
    'status' => $caStatus,
    'value' => $caValue,
    'required' => 'Readable CA bundle (openssl.cafile / openssl.capath / curl.cainfo / SSL_CERT_FILE / SSL_CERT_DIR or system default)',
    'remediation' => $caRemediation,
];

// 7c. PHP Temp Directory (sys_get_temp_dir / sys_temp_dir / upload_tmp_dir)
function qaProbePhpTempDir(string $dir, string $label): ?string
{
    $trimmed = trim($dir);
    if ($trimmed === '') {
        return "{$label} resolved to empty path";
    }
    if (!function_exists('is_dir') || !function_exists('is_writable') || !function_exists('file_put_contents') || !function_exists('unlink') || !function_exists('is_file')) {
        return "{$label}='{$trimmed}' cannot be probed (filesystem functions disabled)";
    }
    if (!@is_dir($trimmed)) {
        return "{$label}='{$trimmed}' directory does not exist (PHP does not auto-create it)";
    }
    if (!@is_writable($trimmed)) {
        return "{$label}='{$trimmed}' directory is not writable";
    }
    $resolvedDir = function_exists('realpath') ? realpath($trimmed) : $trimmed;
    $expectedDir = $resolvedDir !== false ? rtrim($resolvedDir, '/\\') : rtrim($trimmed, '/\\');
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!function_exists('tempnam')) {
        return "{$label}='{$trimmed}' tempnam() is disabled in disable_functions";
    }
    $probeFile = @tempnam($expectedDir, 'qa_env_');
    if ($probeFile === false) {
        return "{$label}='{$trimmed}' tempnam() failed";
    }
    try {
        $resolvedProbe = function_exists('realpath') ? realpath($probeFile) : $probeFile;
        $actualDir = rtrim(qaDirnameSafe($resolvedProbe !== false ? $resolvedProbe : $probeFile), '/\\');
        $normActualDir = str_replace('\\', '/', $actualDir);
        $normExpectedDir = str_replace('\\', '/', $expectedDir);
        $sameDir = PHP_OS_FAMILY === 'Windows'
            ? qaStrcasecmpSafe($normActualDir, $normExpectedDir) === 0
            : $normActualDir === $normExpectedDir;
        if (!$sameDir) {
            return "{$label}='{$trimmed}' tempnam() fell back to '{$actualDir}' (target dir not writable)";
        }
        $written = @file_put_contents($probeFile, '1');
        if ($written !== 1) {
            return "{$label}='{$trimmed}' failed to write temp probe file";
        }
    } finally {
        if (@is_file($probeFile)) {
            @unlink($probeFile);
        }
    }

    return null;
}

$rawSysTempDirIni = trim((string) qaIniGetSafe('sys_temp_dir'));
$resolvedSysTempDir = function_exists('sys_get_temp_dir') ? trim(sys_get_temp_dir()) : '';
$rawUploadTempDirIni = trim((string) qaIniGetSafe('upload_tmp_dir'));
$tempErrors = [];
$tempDetails = [];

if (!function_exists('sys_get_temp_dir')) {
    $tempErrors[] = 'sys_get_temp_dir() is disabled in disable_functions';
}

if ($rawSysTempDirIni !== '') {
    $sysIniErr = qaProbePhpTempDir($rawSysTempDirIni, 'sys_temp_dir');
    if ($sysIniErr !== null) {
        $tempErrors[] = $sysIniErr;
    } else {
        $tempDetails[] = "sys_temp_dir={$rawSysTempDirIni}";
    }
}

$sysTmpSameAsIni = $rawSysTempDirIni !== '' && $resolvedSysTempDir !== '' && (
    PHP_OS_FAMILY === 'Windows'
        ? qaStrcasecmpSafe(str_replace('\\', '/', rtrim($resolvedSysTempDir, '/\\')), str_replace('\\', '/', rtrim($rawSysTempDirIni, '/\\'))) === 0
        : str_replace('\\', '/', rtrim($resolvedSysTempDir, '/\\')) === str_replace('\\', '/', rtrim($rawSysTempDirIni, '/\\'))
);
if ($resolvedSysTempDir !== '' && !$sysTmpSameAsIni) {
    $sysTmpErr = qaProbePhpTempDir($resolvedSysTempDir, 'sys_get_temp_dir()');
    if ($sysTmpErr !== null) {
        $tempErrors[] = $sysTmpErr;
    } else {
        $tempDetails[] = "sys_get_temp_dir={$resolvedSysTempDir}";
    }
}

if ($rawUploadTempDirIni !== '') {
    $uploadTmpErr = qaProbePhpTempDir($rawUploadTempDirIni, 'upload_tmp_dir');
    if ($uploadTmpErr !== null) {
        $tempErrors[] = $uploadTmpErr;
    } else {
        $tempDetails[] = "upload_tmp_dir={$rawUploadTempDirIni}";
    }
}

$rawSessionHandler = strtolower(trim((string) qaIniGetSafe('session.save_handler')));
$rawSessionSavePath = trim((string) qaIniGetSafe('session.save_path'));
if (($rawSessionHandler === '' || $rawSessionHandler === 'files') && $rawSessionSavePath !== '') {
    // Strip optional PHP session.save_path "N;" or "N;MODE;" prefix before probing directory.
    if (function_exists('preg_replace')) {
        $sessionDir = (string) preg_replace('/^\d+(?:;\d+)?;(.*)$/', '$1', $rawSessionSavePath);
    } else {
        $parts = explode(';', $rawSessionSavePath);
        if (count($parts) >= 2 && qaIsAsciiDigits($parts[0])) {
            $skipParts = (count($parts) >= 3 && qaIsAsciiDigits($parts[1])) ? 2 : 1;
            $dirParts = [];
            for ($pi = $skipParts; $pi < count($parts); $pi++) {
                $dirParts[] = $parts[$pi];
            }
            $sessionDir = implode(';', $dirParts);
        } else {
            $sessionDir = $rawSessionSavePath;
        }
    }
    $sessionPathErr = qaProbePhpTempDir($sessionDir, 'session.save_path');
    if ($sessionPathErr !== null) {
        $tempErrors[] = $sessionPathErr;
    } else {
        $tempDetails[] = "session.save_path={$sessionDir}";
    }
}

$checks[] = [
    'name' => 'PHP Temp Directory',
    'category' => 'php-ini',
    'status' => $tempErrors === [] ? 'PASS' : 'FAIL',
    'value' => $tempErrors === [] ? implode(', ', $tempDetails) : implode('; ', $tempErrors),
    'required' => 'Existing, writable sys_get_temp_dir() (plus upload_tmp_dir and files session.save_path when configured)',
    'remediation' => $tempErrors === []
        ? ''
        : "Create the configured temp/session directory (PHP does not auto-create sys_temp_dir/upload_tmp_dir/session.save_path) or point sys_temp_dir / upload_tmp_dir / session.save_path in {$iniLabel} to an existing writable directory (e.g. {$tmpRootHint}).",
];

// 7e. Isolated PHP Session Runtime probe (catches invalid/unloaded session.save_handler AND uninitialized N>0 session.save_path subdirs)
function qaCaptureSessionWarning(int $errno, string $errstr): bool
{
    if (!isset($GLOBALS['__qaCapturedSessWarnings']) || !is_array($GLOBALS['__qaCapturedSessWarnings'])) {
        $GLOBALS['__qaCapturedSessWarnings'] = [];
    }
    $GLOBALS['__qaCapturedSessWarnings'][] = $errstr;

    return true;
}

/**
 * @return list<string>
 */
function qaGetCapturedSessionWarnings(): array
{
    $raw = $GLOBALS['__qaCapturedSessWarnings'] ?? null;
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $entry) {
        if (is_string($entry)) {
            $out[] = $entry;
        }
    }

    return $out;
}

function qaSessionIsActive(): bool
{
    return session_status() === PHP_SESSION_ACTIVE;
}

function qaReadSessionProbeValue(string $key): mixed
{
    return $_SESSION[$key] ?? null;
}

$sessionRuntimeOk = false;
$sessionRuntimeDetail = '';
$effectiveSessionHandler = $rawSessionHandler !== '' ? $rawSessionHandler : 'files';
if (
    !qaExtensionLoadedSafe('session')
    || !function_exists('session_start')
    || !function_exists('session_status')
    || !function_exists('session_destroy')
    || !function_exists('session_id')
    || !function_exists('session_write_close')
) {
    $sessionRuntimeDetail = 'ext-session or required session_* functions unavailable';
} else {
    $GLOBALS['__qaCapturedSessWarnings'] = [];
    $sessErrHandlerInstalled = false;
    if (function_exists('set_error_handler')) {
        set_error_handler('qaCaptureSessionWarning');
        $sessErrHandlerInstalled = true;
    }
    $probeOpts = [
        'use_cookies' => 0,
        'use_trans_sid' => 0,
        'cache_limiter' => '',
        'gc_probability' => 0,
    ];
    try {
        if (qaSessionIsActive()) {
            if (@session_destroy() !== true) {
                @session_write_close();
            }
        }
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (function_exists('random_bytes') && function_exists('bin2hex')) {
            $probeSid = bin2hex(random_bytes(16));
        } elseif (function_exists('md5') && function_exists('uniqid')) {
            /** @phpstan-ignore function.alreadyNarrowedType */
            $probeSid = md5(uniqid('qa_sess_', true));
        } else {
            /** @phpstan-ignore function.alreadyNarrowedType */
            $pidPart = function_exists('getmypid') ? (string) ((int) @getmypid()) : '0';
            /** @phpstan-ignore function.alreadyNarrowedType */
            $tickPart = function_exists('hrtime')
                ? (string) hrtime(true)
                : (function_exists('time') ? (string) time() : '1');
            $probeSid = 'qasess' . $pidPart . 't' . $tickPart;
        }
        @session_id($probeSid);
        $probeStarted = @session_start($probeOpts);
        if (!$probeStarted) {
            $capturedSessWarnings = qaGetCapturedSessionWarnings();
            $warnMsg = $capturedSessWarnings !== [] ? implode(' | ', $capturedSessWarnings) : 'session_start() returned false';
            $sessionRuntimeDetail = "handler={$effectiveSessionHandler}: {$warnMsg}";
        } else {
            $activeSid = @session_id();
            if (!is_string($activeSid) || $activeSid === '') {
                $capturedSessWarnings = qaGetCapturedSessionWarnings();
                $warnMsg = $capturedSessWarnings !== [] ? implode(' | ', $capturedSessWarnings) : 'session_id() returned empty after session_start()';
                $sessionRuntimeDetail = "handler={$effectiveSessionHandler}: {$warnMsg}";
            } else {
                $_SESSION['__qa_probe'] = $probeSid;
                $written = @session_write_close() === true;
                if (!$written) {
                    $capturedSessWarnings = qaGetCapturedSessionWarnings();
                    $warnMsg = $capturedSessWarnings !== [] ? implode(' | ', $capturedSessWarnings) : 'session_write_close() returned false';
                    $sessionRuntimeDetail = "handler={$effectiveSessionHandler}: {$warnMsg}";
                } else {
                    $_SESSION = [];
                    @session_id($activeSid);
                    $reopened = @session_start($probeOpts);
                    $readBack = $reopened ? qaReadSessionProbeValue('__qa_probe') : null;
                    $destroyed = $reopened ? (@session_destroy() === true) : false;
                    if ($reopened && $readBack === $probeSid && $destroyed) {
                        $sessionRuntimeOk = true;
                        $sessionRuntimeDetail = "handler={$effectiveSessionHandler}" . ($rawSessionSavePath !== '' ? ", save_path={$rawSessionSavePath}" : '');
                    } else {
                        $capturedSessWarnings = qaGetCapturedSessionWarnings();
                        $warnMsg = $capturedSessWarnings !== []
                            ? implode(' | ', $capturedSessWarnings)
                            : (!$reopened ? 'reopen session_start() returned false' : ($readBack !== $probeSid ? 'session readback mismatch' : 'session_destroy() returned false'));
                        $sessionRuntimeDetail = "handler={$effectiveSessionHandler}: {$warnMsg}";
                    }
                }
            }
        }
    } catch (Throwable $e) {
        $sessionRuntimeDetail = "handler={$effectiveSessionHandler}: " . $e->getMessage();
    } finally {
        if (qaSessionIsActive()) {
            if (@session_destroy() !== true) {
                @session_write_close();
            }
        }
        if ($sessErrHandlerInstalled && function_exists('restore_error_handler')) {
            restore_error_handler();
        }
        unset($GLOBALS['__qaCapturedSessWarnings']);
    }
}

$checks[] = [
    'name' => 'PHP Session Runtime',
    'category' => 'php-ini',
    'status' => $sessionRuntimeOk ? 'PASS' : 'FAIL',
    'value' => $sessionRuntimeDetail,
    'required' => 'Operable session.save_handler & session.save_path (session_start + write_close + reopen readback + session_destroy)',
    'remediation' => $sessionRuntimeOk
        ? ''
        : "Set session.save_handler to an installed handler (default: files) and ensure session.save_path in {$iniLabel} points to an existing writable directory (if using N;path depth > 0, pre-create hashed subdirectories or drop the N; prefix).",
];

// 7e. PHP open_basedir & auto_prepend_file / auto_append_file checks
$openBasedirRaw = qaIniGetSafe('open_basedir');
$openBasedirVal = is_string($openBasedirRaw) ? trim($openBasedirRaw) : '';
$openBasedirStatus = 'PASS';
$openBasedirDisplay = 'none (unrestricted)';
$openBasedirRem = '';
if ($openBasedirVal !== '') {
    $repoAccessible = qaIsDirSafe(qaDirnameSafe(__DIR__, 2));
    $sysTmpAccessible = function_exists('sys_get_temp_dir') && qaIsDirSafe(sys_get_temp_dir());
    $openBasedirStatus = ($repoAccessible && $sysTmpAccessible) ? 'WARN' : 'FAIL';
    $openBasedirDisplay = $openBasedirVal . ($openBasedirStatus === 'FAIL' ? ' (blocks repo or temp dir)' : ' (active)');
    $openBasedirRem = "Clear open_basedir in {$iniLabel} (or include the repo root, {$tmpRootHint}, tools root, and TLS CA bundle paths) so PHPUnit, Composer, and CA bundle probes are not blocked.";
}
$checks[] = [
    'name' => 'PHP open_basedir',
    'category' => 'php-ini',
    'status' => $openBasedirStatus,
    'value' => $openBasedirDisplay,
    'required' => 'Empty / unrestricted (non-empty warns if repo+tmp accessible, fails if repo or temp dir blocked)',
    'remediation' => $openBasedirRem,
];

$autoPrependRaw = qaIniGetSafe('auto_prepend_file');
$autoAppendRaw = qaIniGetSafe('auto_append_file');
$autoPrependVal = is_string($autoPrependRaw) ? trim($autoPrependRaw) : '';
$autoAppendVal = is_string($autoAppendRaw) ? trim($autoAppendRaw) : '';
$autoPrependOk = ($autoPrependVal === '' && $autoAppendVal === '');
$checks[] = [
    'name' => 'PHP Auto Prepend/Append',
    'category' => 'php-ini',
    'status' => $autoPrependOk ? 'PASS' : 'FAIL',
    'value' => $autoPrependOk
        ? 'none'
        : 'auto_prepend_file=' . ($autoPrependVal !== '' ? $autoPrependVal : '(empty)') . '; auto_append_file=' . ($autoAppendVal !== '' ? $autoAppendVal : '(empty)'),
    'required' => 'auto_prepend_file and auto_append_file must both be empty in host php.ini',
    'remediation' => $autoPrependOk
        ? ''
        : "Clear auto_prepend_file and auto_append_file in {$iniLabel} so host hooks do not inject code or collide with QA repro-bootstrap.php.",
];

// 7f. PHP CLI Runtime INI (variables_order includes GPCS & register_argc_argv = On)
$variablesOrderRaw = trim((string) qaIniGetSafe('variables_order'));
$missingVarOrderChars = [];
foreach (['G', 'P', 'C', 'S'] as $reqVoChar) {
    if (qaStriposSafe($variablesOrderRaw, $reqVoChar) === false) {
        $missingVarOrderChars[] = $reqVoChar;
    }
}
$regArgvRaw = qaIniGetSafe('register_argc_argv');
$regArgvOn = qaParseBoolIni($regArgvRaw);
$cliRuntimeIniIssues = [];
if (count($missingVarOrderChars) > 0) {
    $cliRuntimeIniIssues[] = 'variables_order=' . ($variablesOrderRaw !== '' ? $variablesOrderRaw : '(empty)') . ' (missing ' . implode('', $missingVarOrderChars) . ')';
}
if (!$regArgvOn) {
    $cliRuntimeIniIssues[] = 'register_argc_argv=' . (is_string($regArgvRaw) && trim($regArgvRaw) !== '' ? trim($regArgvRaw) : 'Off') . ' (must be On)';
}
$cliRuntimeIniOk = count($cliRuntimeIniIssues) === 0;
$checks[] = [
    'name' => 'PHP CLI Runtime INI (variables_order / register_argc_argv)',
    'category' => 'php-ini',
    'status' => $cliRuntimeIniOk ? 'PASS' : 'FAIL',
    'value' => $cliRuntimeIniOk
        ? "variables_order={$variablesOrderRaw}; register_argc_argv=On"
        : implode('; ', $cliRuntimeIniIssues),
    'required' => 'variables_order includes G, P, C, S (e.g. GPCS or EGPCS) and register_argc_argv = On',
    'remediation' => $cliRuntimeIniOk
        ? ''
        : "Set variables_order = \"GPCS\" (or \"EGPCS\") and register_argc_argv = On in {$iniLabel} so PHPUnit, Composer, getopt(), and \$_SERVER work cleanly.",
];

// 7g. PHP Charset & Query Encoding (default_charset = UTF-8, arg_separator.output = &, arg_separator.input includes &)
$defaultCharsetRaw = trim((string) qaIniGetSafe('default_charset'));
$argSepOutRaw = (string) qaIniGetSafe('arg_separator.output');
$argSepInRaw = (string) qaIniGetSafe('arg_separator.input');
$charsetEncodingIssues = [];
if (qaStrcasecmpSafe($defaultCharsetRaw, 'UTF-8') !== 0) {
    $charsetEncodingIssues[] = 'default_charset=' . ($defaultCharsetRaw !== '' ? $defaultCharsetRaw : '(empty)') . ' (expected UTF-8)';
}
if ($argSepOutRaw !== '&') {
    $charsetEncodingIssues[] = 'arg_separator.output=' . ($argSepOutRaw !== '' ? $argSepOutRaw : '(empty)') . ' (expected &)';
}
if (!qaStrContainsSafe($argSepInRaw, '&')) {
    $charsetEncodingIssues[] = 'arg_separator.input=' . ($argSepInRaw !== '' ? $argSepInRaw : '(empty)') . ' (must contain &)';
}
$charsetEncodingOk = count($charsetEncodingIssues) === 0;
$checks[] = [
    'name' => 'PHP Charset & Query Encoding (default_charset / arg_separator)',
    'category' => 'php-ini',
    'status' => $charsetEncodingOk ? 'PASS' : 'FAIL',
    'value' => $charsetEncodingOk
        ? "default_charset={$defaultCharsetRaw}; arg_separator.output={$argSepOutRaw}; arg_separator.input={$argSepInRaw}"
        : implode('; ', $charsetEncodingIssues),
    'required' => 'default_charset = UTF-8, arg_separator.output = &, and arg_separator.input contains &',
    'remediation' => $charsetEncodingOk
        ? ''
        : "Set default_charset = \"UTF-8\", arg_separator.output = \"&\", and arg_separator.input = \"&\" in {$iniLabel} (otherwise EspoCRM Core unit tests, http_build_query, and \$_GET query parsing fail).",
];

// 7h. PHP Float Precision (precision = -1 or >= 14 & serialize_precision = -1 or >= 14)
$precisionRaw = trim((string) qaIniGetSafe('precision'));
$serPrecisionRaw = trim((string) qaIniGetSafe('serialize_precision'));
$precisionVal = qaParseIniSignedInt($precisionRaw);
$serPrecisionVal = qaParseIniSignedInt($serPrecisionRaw);
$precisionOk = $precisionVal !== null && ($precisionVal === -1 || $precisionVal >= 14);
$serPrecisionOk = $serPrecisionVal !== null && ($serPrecisionVal === -1 || $serPrecisionVal >= 14);
$floatPrecisionIssues = [];
if (!$precisionOk) {
    $floatPrecisionIssues[] = 'precision=' . ($precisionRaw !== '' ? $precisionRaw : '(empty)') . ' (expected -1 or >= 14)';
}
if (!$serPrecisionOk) {
    $floatPrecisionIssues[] = 'serialize_precision=' . ($serPrecisionRaw !== '' ? $serPrecisionRaw : '(empty)') . ' (expected -1 or >= 14)';
}
$floatPrecisionOk = count($floatPrecisionIssues) === 0;
$checks[] = [
    'name' => 'PHP Float Precision (precision / serialize_precision)',
    'category' => 'php-ini',
    'status' => $floatPrecisionOk ? 'PASS' : 'FAIL',
    'value' => $floatPrecisionOk
        ? "precision={$precisionRaw}; serialize_precision={$serPrecisionRaw}"
        : implode('; ', $floatPrecisionIssues),
    'required' => 'precision = -1 (or >= 14) and serialize_precision = -1 (or >= 14)',
    'remediation' => $floatPrecisionOk
        ? ''
        : "Set precision = 14 (or -1) and serialize_precision = -1 in {$iniLabel} so float formatting and json_encode() do not truncate precision in EspoCRM tests.",
];

// 7i. PHP filter.default (must be empty or unsafe_raw; non-raw filters silently HTML-encode $_GET/$_POST/$_COOKIE)
$rawFilterDefault = trim((string) qaIniGetSafe('filter.default'));
$filterDefaultOk = ($rawFilterDefault === '' || qaStrcasecmpSafe($rawFilterDefault, 'unsafe_raw') === 0);
$checks[] = [
    'name' => 'PHP filter.default',
    'category' => 'php-ini',
    'status' => $filterDefaultOk ? 'PASS' : 'FAIL',
    'value' => $rawFilterDefault !== '' ? $rawFilterDefault : 'unsafe_raw (default)',
    'required' => 'empty or unsafe_raw',
    'remediation' => $filterDefaultOk
        ? ''
        : "Set filter.default = unsafe_raw (or remove filter.default) in {$iniLabel} so PHP does not silently encode or corrupt HTTP request inputs.",
];

// 7j. PHP Runtime Safety INI (zlib.output_compression, short_open_tag, unserialize_max_depth, max_input_vars, pcre.recursion_limit, pcre.backtrack_limit)
$rawZlibComp = qaIniGetSafe('zlib.output_compression');
$zlibCompTrim = is_string($rawZlibComp) ? trim($rawZlibComp) : '';
$zlibCompLow = strtolower($zlibCompTrim);
$zlibExplicitOff = $zlibCompTrim === '' || in_array($zlibCompLow, ['off', 'false', 'no'], true);
$zlibCompBytes = $zlibExplicitOff ? 0 : parseIniBytes($zlibCompTrim);
$zlibCompOn = !$zlibExplicitOff && (qaParseBoolIni($rawZlibComp) || $zlibCompBytes === null || $zlibCompBytes !== 0);
$rawShortOpen = qaIniGetSafe('short_open_tag');
$shortOpenOn = qaParseBoolIni($rawShortOpen);
$rawUnserializeDepth = trim((string) qaIniGetSafe('unserialize_max_depth'));
$unserializeDepthVal = qaParseIniSignedInt($rawUnserializeDepth);
$unserializeDepthOk = $unserializeDepthVal !== null && ($unserializeDepthVal === 0 || $unserializeDepthVal >= 1024);
$rawMaxInputVars = trim((string) qaIniGetSafe('max_input_vars'));
$maxInputVarsVal = qaParseIniSignedInt($rawMaxInputVars);
$maxInputVarsOk = $maxInputVarsVal !== null && $maxInputVarsVal >= 1000;
$rawMaxInputNesting = trim((string) qaIniGetSafe('max_input_nesting_level'));
$maxInputNestingVal = qaParseIniSignedInt($rawMaxInputNesting);
$maxInputNestingOk = $maxInputNestingVal !== null && $maxInputNestingVal >= 16;
$rawPcreRec = trim((string) qaIniGetSafe('pcre.recursion_limit'));
$pcreRecVal = qaParseIniSignedInt($rawPcreRec);
$pcreRecOk = $pcreRecVal !== null && $pcreRecVal >= 10000;
$rawPcreBacktrack = trim((string) qaIniGetSafe('pcre.backtrack_limit'));
$pcreBacktrackVal = qaParseIniSignedInt($rawPcreBacktrack);
$pcreBacktrackOk = $pcreBacktrackVal !== null && $pcreBacktrackVal >= 100000;
$safetyIniIssues = [];
if ($zlibCompOn) {
    $safetyIniIssues[] = 'zlib.output_compression=' . ($zlibCompTrim !== '' ? $zlibCompTrim : 'On') . ' (must be Off)';
}
if ($shortOpenOn) {
    $safetyIniIssues[] = 'short_open_tag=' . (is_string($rawShortOpen) && trim($rawShortOpen) !== '' ? trim($rawShortOpen) : 'On') . ' (must be Off)';
}
if (!$unserializeDepthOk) {
    $safetyIniIssues[] = 'unserialize_max_depth=' . ($rawUnserializeDepth !== '' ? $rawUnserializeDepth : '(empty)') . ' (expected 0 or >= 1024)';
}
if (!$maxInputVarsOk) {
    $safetyIniIssues[] = 'max_input_vars=' . ($rawMaxInputVars !== '' ? $rawMaxInputVars : '(empty)') . ' (expected >= 1000)';
}
if (!$maxInputNestingOk) {
    $safetyIniIssues[] = 'max_input_nesting_level=' . ($rawMaxInputNesting !== '' ? $rawMaxInputNesting : '(empty)') . ' (expected >= 16)';
}
if (!$pcreRecOk) {
    $safetyIniIssues[] = 'pcre.recursion_limit=' . ($rawPcreRec !== '' ? $rawPcreRec : '(empty)') . ' (expected >= 10000)';
}
if (!$pcreBacktrackOk) {
    $safetyIniIssues[] = 'pcre.backtrack_limit=' . ($rawPcreBacktrack !== '' ? $rawPcreBacktrack : '(empty)') . ' (expected >= 100000)';
}
$safetyIniOk = count($safetyIniIssues) === 0;
$checks[] = [
    'name' => 'PHP Runtime Safety INI (zlib.output_compression / short_open_tag / unserialize_max_depth / max_input_vars / max_input_nesting_level / pcre.recursion_limit / pcre.backtrack_limit)',
    'category' => 'php-ini',
    'status' => $safetyIniOk ? 'PASS' : 'FAIL',
    'value' => $safetyIniOk
        ? "zlib.output_compression=Off; short_open_tag=Off; unserialize_max_depth={$rawUnserializeDepth}; max_input_vars={$rawMaxInputVars}; max_input_nesting_level={$rawMaxInputNesting}; pcre.recursion_limit={$rawPcreRec}; pcre.backtrack_limit={$rawPcreBacktrack}"
        : implode('; ', $safetyIniIssues),
    'required' => 'zlib.output_compression=Off, short_open_tag=Off, unserialize_max_depth=0 or >=1024, max_input_vars>=1000, max_input_nesting_level>=16, pcre.recursion_limit>=10000, pcre.backtrack_limit>=100000',
    'remediation' => $safetyIniOk
        ? ''
        : "Set zlib.output_compression = Off, short_open_tag = Off, unserialize_max_depth = 4096 (or 0), max_input_vars = 1000+, max_input_nesting_level = 64, pcre.recursion_limit = 100000, and pcre.backtrack_limit = 1000000 in {$iniLabel}.",
];

// 7k. php.ini: display_errors & display_startup_errors (WARN if enabled so php.ini-development noise is surfaced while QA runners also pass -d display_errors=0 -d display_startup_errors=0)
$dispErrTrim = is_string($rawDisplayErrorsAtStart) ? trim($rawDisplayErrorsAtStart) : '';
$dispErrLow = strtolower($dispErrTrim);
$dispErrOff = $dispErrTrim === '' || in_array($dispErrLow, ['0', 'off', 'false', 'no'], true);
$dispStartupOn = qaParseBoolIni($rawDisplayStartupErrorsAtStart);
$dispStartupTrim = is_string($rawDisplayStartupErrorsAtStart) ? trim($rawDisplayStartupErrorsAtStart) : '';
$dispErrIssues = [];
if (!$dispErrOff) {
    $dispErrIssues[] = 'display_errors=' . $dispErrTrim;
}
if ($dispStartupOn) {
    $dispErrIssues[] = 'display_startup_errors=' . ($dispStartupTrim !== '' ? $dispStartupTrim : 'On');
}
$dispErrOk = count($dispErrIssues) === 0;
$checks[] = [
    'name' => 'PHP display_errors / display_startup_errors',
    'category' => 'php-ini',
    'status' => $dispErrOk ? 'PASS' : 'WARN',
    'value' => $dispErrOk
        ? 'display_errors=Off; display_startup_errors=Off'
        : implode('; ', $dispErrIssues),
    'required' => 'display_errors=Off and display_startup_errors=Off (prevents PHP warnings/notices from corrupting CLI JSON and HTTP API responses)',
    'remediation' => $dispErrOk
        ? ''
        : "Set display_errors = Off and display_startup_errors = Off in {$iniLabel} (QA runners also enforce -d display_errors=0 -d display_startup_errors=0).",
];

// 8. Optional Live DB connectivity, version, charset, timezone, max_allowed_packet, and InnoDB check
$dbInfo = null;
if ($checkLiveDb && count($cliArgIssues) === 0) {
    $disabledPdoClasses = [];
    if (in_array('pdo', $disabledClasses, true) || (qaExtensionLoadedSafe('pdo') && !qaClassExistsSafe('PDO', false))) {
        $disabledPdoClasses[] = 'PDO';
    }
    if (in_array('pdostatement', $disabledClasses, true) || (qaExtensionLoadedSafe('pdo') && !qaClassExistsSafe('PDOStatement', false))) {
        $disabledPdoClasses[] = 'PDOStatement';
    }
    if (in_array('pdoexception', $disabledClasses, true) || (qaExtensionLoadedSafe('pdo') && !qaClassExistsSafe('PDOException', false))) {
        $disabledPdoClasses[] = 'PDOException';
    }
    if (in_array('runtimeexception', $disabledClasses, true) || !qaClassExistsSafe('RuntimeException', false)) {
        $disabledPdoClasses[] = 'RuntimeException';
    }
    $pdoDisabled = count($disabledPdoClasses) > 0;
    $disabledPdoLabel = implode('/', $disabledPdoClasses);
    if (!qaExtensionLoadedSafe('pdo') || !qaExtensionLoadedSafe('pdo_mysql') || $pdoDisabled) {
        $missingDbExt = !qaExtensionLoadedSafe('pdo') ? 'pdo' : 'pdo_mysql';
        $checks[] = [
            'name' => 'Live Database Connection',
            'category' => 'database',
            'status' => 'FAIL',
            'value' => $pdoDisabled
                ? "{$disabledPdoLabel} class disabled (disable_classes)"
                : "{$missingDbExt} not loaded",
            'required' => 'MariaDB >=10.6.0 or MySQL >=8.0.0 with PDO, PDOStatement, PDOException, RuntimeException & pdo_mysql',
            'remediation' => $pdoDisabled
                ? "Remove {$disabledPdoLabel} from disable_classes in {$iniLabel}."
                : "Enable extension={$missingDbExt} in {$iniLabel}.",
        ];
    } else {
        $dsn = "mysql:host={$dbHost};port={$dbPort};charset=utf8mb4";
        try {
            $pdo = new PDO($dsn, $dbUser, $dbPassword, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);

            $stmt = $pdo->query(
                'SELECT VERSION() AS ver, @@session.time_zone AS tz, @@global.time_zone AS global_tz, ' .
                '@@system_time_zone AS sys_tz, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS tz_diff, ' .
                'TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) AS tz_offset_sec, ' .
                '@@character_set_server AS cs, @@collation_server AS col, ' .
                '@@max_allowed_packet AS max_packet, @@session.sql_mode AS sql_mode, ' .
                '@@default_storage_engine AS default_storage_engine'
            );
            $row = $stmt !== false ? ($stmt->fetch(PDO::FETCH_ASSOC) ?: []) : [];

            $txVarRows = [];
            $txStmt = $pdo->query("SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')");
            if ($txStmt !== false) {
                while (($txRow = $txStmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if (is_array($txRow)) {
                        $txVarRows[] = $txRow;
                    }
                }
            }
            $txIsolationVal = resolveDbTransactionIsolation($txVarRows);

            $innoDbSupport = 'MISSING';
            $enginesStmt = $pdo->query('SHOW ENGINES');
            if ($enginesStmt !== false) {
                while (($engineRow = $enginesStmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if (is_array($engineRow) && qaStrcasecmpSafe((string) ($engineRow['Engine'] ?? ''), 'InnoDB') === 0) {
                        $innoDbSupport = strtoupper(trim((string) ($engineRow['Support'] ?? '')));
                        break;
                    }
                }
            }

            $grantLines = [];
            $grantsStmt = $pdo->query('SHOW GRANTS FOR CURRENT_USER()');
            if ($grantsStmt !== false) {
                while (($grantVal = $grantsStmt->fetchColumn(0)) !== false) {
                    if (is_string($grantVal) && trim($grantVal) !== '') {
                        $grantLines[] = trim($grantVal);
                    }
                }
            }

            $evalDb = evaluateLiveDbRequirements(
                [
                    ...$row,
                    'innoDbSupport' => $innoDbSupport,
                    'transaction_isolation' => $txIsolationVal,
                    'grants' => $grantLines,
                ],
                $mariaToolsHint,
                $effectiveCliSchemas
            );
            $dbInfo = $evalDb['dbInfo'];
            foreach ($evalDb['checks'] as $dbCheck) {
                $checks[] = $dbCheck;
            }
        } catch (Throwable $e) {
            $checks[] = [
                'name' => 'Live Database Connection',
                'category' => 'database',
                'status' => 'FAIL',
                'value' => "{$dbHost}:{$dbPort} ({$e->getMessage()})",
                'required' => 'Reachable MariaDB/MySQL server',
                'remediation' => "Ensure MariaDB is listening on {$dbHost}:{$dbPort} with user \"{$dbUser}\", or omit -CheckLiveDb and let scripts/qa/run-regression.ps1 manage an isolated instance.",
            ];
        }
    }
}

$hasFail = false;
foreach ($checks as $c) {
    if ($c['status'] === 'FAIL') {
        $hasFail = true;
        break;
    }
}

$payload = [
    'ok' => !$hasFail,
    'phpVersion' => PHP_VERSION,
    'phpBinary' => PHP_BINARY,
    'phpIniPath' => is_string($phpIniPath) ? $phpIniPath : null,
    'sapi' => PHP_SAPI,
    'requiredDbSchemas' => normalizeRequiredDbSchemas($effectiveCliSchemas),
    'database' => $dbInfo,
    'checks' => $checks,
];

/**
 * Minimal pure-PHP RFC 8259 JSON encoder used when json_encode() is disabled or returns false
 * (named functions with zero closures and zero dependency on is_bool/is_int/is_float/is_finite;
 * qaStrictAcceptInt/qaStrictAcceptFloat are defined earlier so QA_CHECK_ENV_LIB_ONLY helpers share them).
 */

/**
 * Pure-PHP RFC 3629 UTF-8 validator replacing any ill-formed byte with U+FFFD ("\xEF\xBF\xBD")
 * without preg_* or mb_* dependencies, so fallback JSON encoding always emits valid UTF-8.
 */
function qaScrubUtf8ForJson(string $s): string
{
    $len = strlen($s);
    $out = '';
    $i = 0;
    while ($i < $len) {
        $b0 = qaOrdSafe($s[$i]);
        if ($b0 < 0x80) {
            $out .= $s[$i];
            $i++;
            continue;
        }
        if ($b0 >= 0xC2 && $b0 <= 0xDF && ($i + 1) < $len) {
            $b1 = qaOrdSafe($s[$i + 1]);
            if ($b1 >= 0x80 && $b1 <= 0xBF) {
                $out .= substr($s, $i, 2);
                $i += 2;
                continue;
            }
        } elseif ($b0 >= 0xE0 && $b0 <= 0xEF && ($i + 2) < $len) {
            $b1 = qaOrdSafe($s[$i + 1]);
            $b2 = qaOrdSafe($s[$i + 2]);
            $b1Ok = ($b0 === 0xE0 && $b1 >= 0xA0 && $b1 <= 0xBF)
                || ($b0 === 0xED && $b1 >= 0x80 && $b1 <= 0x9F)
                || ($b0 !== 0xE0 && $b0 !== 0xED && $b1 >= 0x80 && $b1 <= 0xBF);
            if ($b1Ok && $b2 >= 0x80 && $b2 <= 0xBF) {
                $out .= substr($s, $i, 3);
                $i += 3;
                continue;
            }
        } elseif ($b0 >= 0xF0 && $b0 <= 0xF4 && ($i + 3) < $len) {
            $b1 = qaOrdSafe($s[$i + 1]);
            $b2 = qaOrdSafe($s[$i + 2]);
            $b3 = qaOrdSafe($s[$i + 3]);
            $b1Ok = ($b0 === 0xF0 && $b1 >= 0x90 && $b1 <= 0xBF)
                || ($b0 === 0xF4 && $b1 >= 0x80 && $b1 <= 0x8F)
                || ($b0 >= 0xF1 && $b0 <= 0xF3 && $b1 >= 0x80 && $b1 <= 0xBF);
            if ($b1Ok && $b2 >= 0x80 && $b2 <= 0xBF && $b3 >= 0x80 && $b3 <= 0xBF) {
                $out .= substr($s, $i, 4);
                $i += 4;
                continue;
            }
        }
        $out .= "\xEF\xBF\xBD";
        $i++;
    }

    return $out;
}

/**
 * @param list<string> $jsonCtrlFrom
 * @param list<string> $jsonCtrlTo
 */
function qaFallbackJsonEncode(mixed $v, array $jsonCtrlFrom, array $jsonCtrlTo): string
{
    if ($v === null) {
        return 'null';
    }
    if ($v === true || $v === false) {
        return $v ? 'true' : 'false';
    }
    if (is_string($v)) {
        return '"' . str_replace($jsonCtrlFrom, $jsonCtrlTo, qaScrubUtf8ForJson($v)) . '"';
    }
    if (is_array($v)) {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (function_exists('array_is_list')) {
            $isList = array_is_list($v);
        } else {
            $isList = true;
            $expectedIdx = 0;
            foreach ($v as $k => $_unused) {
                if ($k !== $expectedIdx++) {
                    $isList = false;
                    break;
                }
            }
        }
        $parts = [];
        foreach ($v as $k => $item) {
            $enc = qaFallbackJsonEncode($item, $jsonCtrlFrom, $jsonCtrlTo);
            $parts[] = $isList ? $enc : (qaFallbackJsonEncode((string) $k, $jsonCtrlFrom, $jsonCtrlTo) . ':' . $enc);
        }

        return $isList ? ('[' . implode(',', $parts) . ']') : ('{' . implode(',', $parts) . '}');
    }
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('is_int') && is_int($v)) {
        return (string) $v;
    }
    /** @phpstan-ignore function.alreadyNarrowedType */
    if (function_exists('is_float') && is_float($v)) {
        return qaStrictAcceptFloat($v);
    }
    try {
        /** @phpstan-ignore argument.type */
        return qaStrictAcceptInt($v);
    } catch (TypeError) {
        // Not a strict int; check strict float below.
    }
    try {
        /** @phpstan-ignore argument.type */
        return qaStrictAcceptFloat($v);
    } catch (TypeError) {
        return 'null';
    }
}

$encodedJson = false;
if (function_exists('json_encode')) {
    $encodedJson = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}
if ($encodedJson !== false) {
    echo $encodedJson . PHP_EOL;
} else {
    $jsonCtrlFrom = [
        "\\", "\"",
        "\x00", "\x01", "\x02", "\x03", "\x04", "\x05", "\x06", "\x07",
        "\x08", "\x09", "\x0a", "\x0b", "\x0c", "\x0d", "\x0e", "\x0f",
        "\x10", "\x11", "\x12", "\x13", "\x14", "\x15", "\x16", "\x17",
        "\x18", "\x19", "\x1a", "\x1b", "\x1c", "\x1d", "\x1e", "\x1f",
    ];
    $jsonCtrlTo = [
        "\\\\", "\\\"",
        "\\u0000", "\\u0001", "\\u0002", "\\u0003", "\\u0004", "\\u0005", "\\u0006", "\\u0007",
        "\\b", "\\t", "\\n", "\\u000b", "\\f", "\\r", "\\u000e", "\\u000f",
        "\\u0010", "\\u0011", "\\u0012", "\\u0013", "\\u0014", "\\u0015", "\\u0016", "\\u0017",
        "\\u0018", "\\u0019", "\\u001a", "\\u001b", "\\u001c", "\\u001d", "\\u001e", "\\u001f",
    ];
    echo qaFallbackJsonEncode($payload, $jsonCtrlFrom, $jsonCtrlTo) . PHP_EOL;
}
exit($hasFail ? 1 : 0);
