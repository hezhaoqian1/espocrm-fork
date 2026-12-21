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

namespace Espo\Modules\Crm\Tools\Opportunity\Report;

use Espo\Core\Utils\Metadata;
use Espo\Modules\Crm\Entities\Opportunity as OpportunityEntity;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Type\AttributeType;
use PDO;
use Throwable;

class Util
{
    private Metadata $metadata;
    private EntityManager $entityManager;

    public function __construct(
        Metadata $metadata,
        EntityManager $entityManager
    ) {
        $this->metadata = $metadata;
        $this->entityManager = $entityManager;
    }

    /**
     * A grouping-by with distinct will give wrong results. Need to use sub-query.
     *
     * @param array<string|int, mixed> $whereClause
     */
    public function handleDistinctReportQueryBuilder(SelectBuilder $queryBuilder, array $whereClause): void
    {
        $originalQuery = $queryBuilder->build();

        if (!$originalQuery->isDistinct()) {
            return;
        }

        $subQueryBuilder = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->clone($originalQuery)
            ->select([Attribute::ID])
            ->group([])
            ->order([])
            ->limit(null, null);

        if ($whereClause !== []) {
            $missingClause = $this->extractMissingWhereClause(
                $originalQuery->getRaw()['whereClause'] ?? [],
                $whereClause
            );

            if ($missingClause !== []) {
                $subQueryBuilder->where($missingClause);
            }
        }

        $subQueryRaw = $subQueryBuilder->build()->getRaw();
        unset(
            $subQueryRaw['havingClause'],
            $subQueryRaw['customHaving'],
            $subQueryRaw['withRecursive'],
            $subQueryRaw['forUpdate'],
            $subQueryRaw['forShare'],
            $subQueryRaw['lockWait']
        );

        $subQuery = Select::fromRaw($subQueryRaw);

        $raw = $originalQuery->getRaw();
        $outerRaw = [
            'from' => $originalQuery->getFrom() ?? OpportunityEntity::ENTITY_TYPE,
            'whereClause' => [
                'id=s' => $subQuery,
            ],
        ];

        $preservedKeys = [
            'fromAlias',
            'select',
            'groupBy',
            'orderBy',
            'order',
            'havingClause',
            'customHaving',
            'withRecursive',
            'offset',
            'limit',
            'withDeleted',
            'useIndex',
        ];

        foreach ($preservedKeys as $key) {
            if (array_key_exists($key, $raw)) {
                $outerRaw[$key] = $raw[$key];
            }
        }

        $this->retainReferencedOuterJoins($raw, $outerRaw);

        $queryBuilder
            ->reset()
            ->clone(Select::fromRaw($outerRaw));
    }

    /**
     * Retain only joins/leftJoins (and matching joinConditions) whose aliases are referenced
     * by outer select/groupBy/orderBy/havingClause/customHaving (plus transitive ON dependencies),
     * avoiding row-multiplying fan-out from inner-only filter joins.
     *
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $outerRaw
     */
    private function retainReferencedOuterJoins(array $raw, array &$outerRaw): void
    {
        $rawJoins = is_array($raw['joins'] ?? null) ? $raw['joins'] : [];
        $rawLeftJoins = is_array($raw['leftJoins'] ?? null) ? $raw['leftJoins'] : [];

        if ($rawJoins === [] && $rawLeftJoins === []) {
            return;
        }

        /** @var array<string, true> $referencedAliases */
        $referencedAliases = [];
        $outerFrom = is_string($outerRaw['from'] ?? null) ? $outerRaw['from'] : OpportunityEntity::ENTITY_TYPE;
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($outerFrom);

        if (array_key_exists('select', $raw)) {
            $this->collectReferencedAliasesFromSelect($raw['select'], $referencedAliases, $entityDefs);
        }

        if (array_key_exists('groupBy', $raw)) {
            $this->collectReferencedAliases($raw['groupBy'], $referencedAliases, $entityDefs);
        }

        if (array_key_exists('orderBy', $raw)) {
            $this->collectReferencedAliasesFromOrderBy($raw['orderBy'], $referencedAliases, $entityDefs);
        }

        if (array_key_exists('havingClause', $raw)) {
            $this->collectReferencedAliasesFromConditionMap($raw['havingClause'], $referencedAliases, $entityDefs);
        }

        if (array_key_exists('customHaving', $raw)) {
            $this->collectReferencedAliases($raw['customHaving'], $referencedAliases, null);
        }

        if ($referencedAliases === []) {
            return;
        }

        $rawJoinConditions = is_array($raw['joinConditions'] ?? null) ? $raw['joinConditions'] : [];
        $allJoins = array_merge($rawJoins, $rawLeftJoins);

        // Transitively pull in prerequisite joins referenced inside retained joins' ON conditions
        // or LATERAL subquery join definitions (excluding aliases declared locally inside the subquery).
        do {
            $beforeCount = count($referencedAliases);

            foreach ($allJoins as $join) {
                $alias = $this->extractJoinAlias($join);

                if ($alias === null) {
                    continue;
                }

                if (!isset($referencedAliases[$alias]) && !isset($referencedAliases[$alias . 'Middle'])) {
                    continue;
                }

                $referencedAliases[$alias] = true;

                if (
                    is_array($join) &&
                    ($join[0] ?? null) instanceof Select &&
                    !empty($join[3]['isLateral'])
                ) {
                    $this->collectReferencedAliasesFromLateralSubQuery($join[0], $referencedAliases);
                }

                if (is_array($join) && isset($join[2])) {
                    $this->collectReferencedAliasesFromConditionMap($join[2], $referencedAliases, $entityDefs);
                }

                if (array_key_exists($alias, $rawJoinConditions)) {
                    $this->collectReferencedAliasesFromConditionMap($rawJoinConditions[$alias], $referencedAliases, $entityDefs);
                }
            }
        } while (count($referencedAliases) > $beforeCount);

        $keptJoins = [];

        foreach ($rawJoins as $join) {
            $alias = $this->extractJoinAlias($join);

            if ($alias !== null && (isset($referencedAliases[$alias]) || isset($referencedAliases[$alias . 'Middle']))) {
                $keptJoins[] = $join;
            }
        }

        $keptLeftJoins = [];

        foreach ($rawLeftJoins as $join) {
            $alias = $this->extractJoinAlias($join);

            if ($alias !== null && (isset($referencedAliases[$alias]) || isset($referencedAliases[$alias . 'Middle']))) {
                $keptLeftJoins[] = $join;
            }
        }

        if ($keptJoins !== []) {
            $outerRaw['joins'] = $keptJoins;
        }

        if ($keptLeftJoins !== []) {
            $outerRaw['leftJoins'] = $keptLeftJoins;
        }

        if ($rawJoinConditions !== []) {
            $keptConditions = [];

            foreach ($rawJoinConditions as $alias => $cond) {
                if (is_string($alias) && isset($referencedAliases[$alias])) {
                    $keptConditions[$alias] = $cond;
                }
            }

            if ($keptConditions !== []) {
                $outerRaw['joinConditions'] = $keptConditions;
            }
        }
    }

    private function extractJoinAlias(mixed $join): ?string
    {
        if (is_string($join) && $join !== '') {
            return $join;
        }

        if (is_array($join)) {
            $alias = $join[1] ?? $join[0] ?? null;

            if (is_string($alias) && $alias !== '') {
                return $alias;
            }
        }

        return null;
    }

    /**
     * @param array<string, true> $aliases
     */
    private function collectReferencedAliasesFromSelect(
        mixed $select,
        array &$aliases,
        ?EntityDefs $entityDefs,
    ): void {
        if (!is_array($select)) {
            $this->collectReferencedAliases($select, $aliases, $entityDefs);

            return;
        }

        foreach ($select as $item) {
            if ($item instanceof Selection) {
                $this->collectReferencedAliases($item->getExpression(), $aliases, $entityDefs);
            } elseif (is_array($item)) {
                // Tuple [$expression, $outputAlias] — only inspect the expression, never the output alias.
                if (array_key_exists(0, $item)) {
                    $this->collectReferencedAliases($item[0], $aliases, $entityDefs);
                }
            } else {
                $this->collectReferencedAliases($item, $aliases, $entityDefs);
            }
        }
    }

    /**
     * @param array<string, true> $aliases
     */
    private function collectReferencedAliasesFromOrderBy(
        mixed $orderBy,
        array &$aliases,
        ?EntityDefs $entityDefs,
    ): void {
        if (!is_array($orderBy)) {
            $this->collectReferencedAliases($orderBy, $aliases, $entityDefs);

            return;
        }

        foreach ($orderBy as $item) {
            if (is_array($item)) {
                if (array_key_exists(0, $item)) {
                    $this->collectReferencedAliases($item[0], $aliases, $entityDefs);
                }
            } else {
                $this->collectReferencedAliases($item, $aliases, $entityDefs);
            }
        }
    }

    /**
     * @param array<string, true> $aliases
     */
    private function collectReferencedAliasesFromConditionMap(
        mixed $node,
        array &$aliases,
        ?EntityDefs $entityDefs,
        ?string $enclosingFrom = null,
    ): void {
        if ($node instanceof Expression) {
            $this->collectReferencedAliases($node->getValue(), $aliases, $entityDefs);

            return;
        }

        if ($node instanceof WhereItem) {
            $this->collectReferencedAliasesFromConditionMap($node->getRaw(), $aliases, $entityDefs, $enclosingFrom);

            return;
        }

        if ($node instanceof Select) {
            $this->collectReferencedAliasesFromLateralSubQuery($node, $aliases, $enclosingFrom);

            return;
        }

        if (!is_array($node)) {
            return;
        }

        foreach ($node as $key => $value) {
            if (is_int($key)) {
                if (is_string($value)) {
                    $this->collectReferencedAliases($value, $aliases, $entityDefs);
                } else {
                    $this->collectReferencedAliasesFromConditionMap($value, $aliases, $entityDefs, $enclosingFrom);
                }

                continue;
            }

            $upperKey = strtoupper($key);

            if ($upperKey === 'AND' || $upperKey === 'OR' || $upperKey === 'NOT') {
                $this->collectReferencedAliasesFromConditionMap($value, $aliases, $entityDefs, $enclosingFrom);

                continue;
            }

            if ($upperKey === 'EXISTS') {
                if ($value instanceof Select) {
                    $this->collectReferencedAliasesFromLateralSubQuery($value, $aliases, $enclosingFrom);
                } elseif (is_array($value)) {
                    $subRaw = $this->extractRawSubQueryWithFallbackFrom($value, $entityDefs, $enclosingFrom);
                    $this->collectReferencedAliasesFromSubQueryRaw($subRaw, $aliases, $enclosingFrom);
                }

                continue;
            }

            $this->collectReferencedAliases($key, $aliases, $entityDefs);

            $trimmedKey = rtrim($key);

            if ($value instanceof Expression) {
                $this->collectReferencedAliases($value->getValue(), $aliases, $entityDefs);
            } elseif ($value instanceof Select) {
                $this->collectReferencedAliasesFromLateralSubQuery($value, $aliases, $enclosingFrom);
            } elseif ($value instanceof WhereItem) {
                $this->collectReferencedAliasesFromConditionMap($value->getRaw(), $aliases, $entityDefs, $enclosingFrom);
            } elseif (
                is_array($value) &&
                (str_ends_with($trimmedKey, '=s') || str_ends_with($trimmedKey, '!=s'))
            ) {
                $subRaw = $this->extractRawSubQueryWithFallbackFrom($value, $entityDefs, $enclosingFrom);
                $this->collectReferencedAliasesFromSubQueryRaw($subRaw, $aliases, $enclosingFrom);
            } elseif (str_ends_with($trimmedKey, ':')) {
                // Trailing colon denotes a column/expression RHS rather than a scalar SQL literal.
                $this->collectReferencedAliases($value, $aliases, $entityDefs);
            }
        }
    }

    /**
     * Mirrors `BaseQueryComposer::addRightWherePartItem()` when unwrapping legacy `selectParams`
     * raw-array subqueries so `entityType` / enclosing-entity fallback `from` is preserved.
     *
     * @param array<string|int, mixed> $value
     * @return array<string|int, mixed>
     */
    private function extractRawSubQueryWithFallbackFrom(
        array $value,
        ?EntityDefs $entityDefs,
        ?string $enclosingFrom = null,
    ): array {
        $subRaw = !empty($value['selectParams']) && is_array($value['selectParams'])
            ? $value['selectParams']
            : $value;

        if (!isset($subRaw['from']) && !isset($subRaw['fromQuery'])) {
            $fallbackFrom = is_string($value['entityType'] ?? null) && $value['entityType'] !== ''
                ? $value['entityType']
                : ($entityDefs?->getName() ?? $enclosingFrom);

            if ($fallbackFrom !== null && $fallbackFrom !== '') {
                $subRaw['from'] = $fallbackFrom;
            }
        }

        return $subRaw;
    }

    /**
     * @param array<string, true> $aliases
     */
    private function collectReferencedAliasesFromLateralSubQuery(
        Select $subQuery,
        array &$aliases,
        ?string $parentFrom = null,
    ): void {
        $this->collectReferencedAliasesFromSubQueryRaw($subQuery->getRaw(), $aliases, $parentFrom);
    }

    /**
     * @param array<string|int, mixed> $subRaw
     * @param array<string, true> $aliases
     */
    private function collectReferencedAliasesFromSubQueryRaw(
        array $subRaw,
        array &$aliases,
        ?string $parentFrom = null,
    ): void {
        /** @var array<string, true> $localAliases */
        $localAliases = [];

        $fromAlias = $subRaw['fromAlias'] ?? null;
        $subFrom = is_string($subRaw['from'] ?? null) && $subRaw['from'] !== ''
            ? $subRaw['from']
            : $parentFrom;

        if (is_string($fromAlias) && $fromAlias !== '') {
            $localAliases[$fromAlias] = true;
        } else {
            $from = $subRaw['from'] ?? null;

            if (is_string($from) && $from !== '') {
                $snakeFrom = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $from));
                $localAliases[$snakeFrom] = true;
            }
        }

        $subJoins = array_merge(
            is_array($subRaw['joins'] ?? null) ? $subRaw['joins'] : [],
            is_array($subRaw['leftJoins'] ?? null) ? $subRaw['leftJoins'] : [],
        );

        foreach ($subJoins as $subJoin) {
            $subAlias = $this->extractJoinAlias($subJoin);

            if ($subAlias !== null) {
                $localAliases[$subAlias] = true;
                $localAliases[$subAlias . 'Middle'] = true;
            }
        }

        /** @var array<string, true> $subRefs */
        $subRefs = [];

        if (array_key_exists('select', $subRaw)) {
            $this->collectReferencedAliasesFromSelect($subRaw['select'], $subRefs, null);
        }

        if (array_key_exists('whereClause', $subRaw)) {
            $this->collectReferencedAliasesFromConditionMap($subRaw['whereClause'], $subRefs, null, $subFrom);
        }

        if (array_key_exists('havingClause', $subRaw)) {
            $this->collectReferencedAliasesFromConditionMap($subRaw['havingClause'], $subRefs, null, $subFrom);
        }

        if (array_key_exists('groupBy', $subRaw)) {
            $this->collectReferencedAliases($subRaw['groupBy'], $subRefs, null);
        }

        if (array_key_exists('orderBy', $subRaw)) {
            $this->collectReferencedAliasesFromOrderBy($subRaw['orderBy'], $subRefs, null);
        }

        foreach ($subJoins as $subJoin) {
            if (is_array($subJoin) && ($subJoin[0] ?? null) instanceof Select && !empty($subJoin[3]['isLateral'])) {
                $this->collectReferencedAliasesFromLateralSubQuery($subJoin[0], $subRefs, $subFrom);
            }

            if (is_array($subJoin) && isset($subJoin[2])) {
                $this->collectReferencedAliasesFromConditionMap($subJoin[2], $subRefs, null, $subFrom);
            }
        }

        if (is_array($subRaw['joinConditions'] ?? null)) {
            foreach ($subRaw['joinConditions'] as $subJoinCond) {
                $this->collectReferencedAliasesFromConditionMap($subJoinCond, $subRefs, null, $subFrom);
            }
        }

        foreach (['customWhere', 'customHaving', 'customJoin'] as $customKey) {
            if (array_key_exists($customKey, $subRaw)) {
                $this->collectReferencedAliases($subRaw[$customKey], $subRefs, null);
            }
        }

        foreach ($subRefs as $refAlias => $_) {
            if (!isset($localAliases[$refAlias])) {
                $aliases[$refAlias] = true;
            }
        }
    }

    private function stripSqlStringLiterals(string $sql): string
    {
        $driverBackslash = $this->detectDriverBackslashEscapes();
        $preferBackslash = $driverBackslash ?? true;
        [$stripped, $unterminated, $sawPgEscapeString, $usedBackslashQuote] =
            $this->scanSqlStringLiterals($sql, $preferBackslash);

        // If primary dialect scanning leaves an unterminated quote/identifier/comment (e.g.
        // PostgreSQL standard_conforming_strings=on vs MariaDB NO_BACKSLASH_ESCAPES) or
        // encounters a real PostgreSQL `E'...'` escape string outside comments/literals when
        // the PDO driver is unknown, re-scan with the opposite plain-string escaping mode.
        if ($unterminated || ($driverBackslash === null && $preferBackslash && $sawPgEscapeString)) {
            [$stripped] = $this->scanSqlStringLiterals($sql, !$preferBackslash);

            return $stripped;
        }

        // When the PDO driver is unknown and MySQL-mode scanning consumed a `\'` escape inside a
        // plain string (which could alternatively be a PostgreSQL literal ending in `\` that
        // swallowed a subsequent `E'...'`), probe PostgreSQL mode and switch only if it parses
        // cleanly with a genuine outside-comments `E'...'` literal.
        if ($driverBackslash === null && $preferBackslash && $usedBackslashQuote) {
            [$pgStripped, $pgUnterminated, $pgSawPgEscapeString] = $this->scanSqlStringLiterals($sql, false);

            if (!$pgUnterminated && $pgSawPgEscapeString) {
                return $pgStripped;
            }
        }

        return $stripped;
    }

    private function detectDriverBackslashEscapes(): ?bool
    {
        try {
            $driver = $this->entityManager->getPDO()->getAttribute(PDO::ATTR_DRIVER_NAME);

            if (is_string($driver)) {
                $lowerDriver = strtolower($driver);

                if ($lowerDriver === 'pgsql') {
                    return false;
                }

                if ($lowerDriver === 'mysql') {
                    return true;
                }
            }
        } catch (Throwable) {
            // Disconnected or mocked EntityManager without PDO.
        }

        return null;
    }

    /**
     * Single-pass scanner that replaces single-quoted SQL literals (`'...'`, PostgreSQL `E'...'`),
     * double-quoted ORM string literals (`"..."`), and SQL `--` / `/* *\/` comments while
     * preserving backtick identifiers (`` `...` ``) and PostgreSQL double-quoted identifiers
     * (`"alias"."col"`).
     *
     * @return array{string, bool, bool, bool}
     */
    private function scanSqlStringLiterals(string $sql, bool $backslashEscapes): array
    {
        $len = strlen($sql);
        $out = '';
        $i = 0;
        $unterminated = false;
        $sawPgEscapeString = false;
        $usedBackslashQuote = false;

        while ($i < $len) {
            $ch = $sql[$i];

            if (
                $ch === '-' &&
                $i + 1 < $len &&
                $sql[$i + 1] === '-' &&
                (!$backslashEscapes || $i + 2 >= $len || ord($sql[$i + 2]) <= 32)
            ) {
                $i += 2;

                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }

                $out .= ' ';

                continue;
            }

            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $i += 2;
                $depth = 1;

                while ($i < $len && $depth > 0) {
                    if (!$backslashEscapes && $sql[$i] === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                        $depth++;
                        $i += 2;

                        continue;
                    }

                    if ($sql[$i] === '*' && $i + 1 < $len && $sql[$i + 1] === '/') {
                        $depth--;
                        $i += 2;

                        continue;
                    }

                    $i++;
                }

                if ($depth > 0) {
                    $unterminated = true;
                }

                $out .= ' ';

                continue;
            }

            if ($ch === '`') {
                $start = $i;
                $i++;
                $closed = false;

                while ($i < $len) {
                    if ($sql[$i] === '`') {
                        if ($i + 1 < $len && $sql[$i + 1] === '`') {
                            $i += 2;

                            continue;
                        }

                        $i++;
                        $closed = true;
                        break;
                    }

                    $i++;
                }

                if (!$closed) {
                    $unterminated = true;
                }

                $out .= substr($sql, $start, $i - $start);

                continue;
            }

            $isPgEscapeString =
                ($ch === 'E' || $ch === 'e') &&
                $i + 1 < $len &&
                $sql[$i + 1] === "'" &&
                ($i === 0 || !preg_match('/[A-Za-z0-9_]/', $sql[$i - 1]));

            if ($ch === "'" || $isPgEscapeString) {
                if ($isPgEscapeString) {
                    $sawPgEscapeString = true;
                }

                $literalBackslashEscapes = $isPgEscapeString ? true : $backslashEscapes;
                $i += $isPgEscapeString ? 2 : 1;
                $closed = false;

                while ($i < $len) {
                    $c = $sql[$i];

                    if ($literalBackslashEscapes && $c === '\\' && $i + 1 < $len) {
                        if (!$isPgEscapeString && $sql[$i + 1] === "'") {
                            $usedBackslashQuote = true;
                        }

                        $i += 2;

                        continue;
                    }

                    if ($c === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") {
                            $i += 2;

                            continue;
                        }

                        $i++;
                        $closed = true;
                        break;
                    }

                    $i++;
                }

                if (!$closed) {
                    $unterminated = true;
                }

                $out .= "''";

                continue;
            }

            if ($ch === '"') {
                $start = $i;
                $prevTrimmed = rtrim($out);
                $beforeIsDot = $prevTrimmed !== '' && $prevTrimmed[strlen($prevTrimmed) - 1] === '.';
                $allowBackslash = $backslashEscapes && !$beforeIsDot;

                $i++;
                $closed = false;

                while ($i < $len) {
                    $c = $sql[$i];

                    if ($allowBackslash && $c === '\\' && $i + 1 < $len) {
                        $i += 2;

                        continue;
                    }

                    if ($c === '"') {
                        if ($i + 1 < $len && $sql[$i + 1] === '"') {
                            $i += 2;

                            continue;
                        }

                        $i++;
                        $closed = true;
                        break;
                    }

                    $i++;
                }

                if (!$closed) {
                    $unterminated = true;
                }

                $afterIsDot = $this->isDotFollowingIgnoringComments($sql, $i, $backslashEscapes);

                if ($beforeIsDot || $afterIsDot) {
                    $out .= substr($sql, $start, $i - $start);
                } else {
                    $out .= '""';
                }

                continue;
            }

            $out .= $ch;
            $i++;
        }

        return [$out, $unterminated, $sawPgEscapeString, $usedBackslashQuote];
    }

    private function isDotFollowingIgnoringComments(string $sql, int $pos, bool $backslashEscapes): bool
    {
        $len = strlen($sql);
        $j = $pos;

        while ($j < $len) {
            $ch = $sql[$j];

            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                $j++;

                continue;
            }

            if (
                $ch === '-' &&
                $j + 1 < $len &&
                $sql[$j + 1] === '-' &&
                (!$backslashEscapes || $j + 2 >= $len || ord($sql[$j + 2]) <= 32)
            ) {
                $j += 2;

                while ($j < $len && $sql[$j] !== "\n") {
                    $j++;
                }

                continue;
            }

            if ($ch === '/' && $j + 1 < $len && $sql[$j + 1] === '*') {
                $j += 2;
                $depth = 1;

                while ($j < $len && $depth > 0) {
                    if (!$backslashEscapes && $sql[$j] === '/' && $j + 1 < $len && $sql[$j + 1] === '*') {
                        $depth++;
                        $j += 2;

                        continue;
                    }

                    if ($sql[$j] === '*' && $j + 1 < $len && $sql[$j + 1] === '/') {
                        $depth--;
                        $j += 2;

                        continue;
                    }

                    $j++;
                }

                continue;
            }

            return $ch === '.';
        }

        return false;
    }

    /**
     * @param array<string, true> $aliases
     */
    private function collectReferencedAliases(
        mixed $node,
        array &$aliases,
        ?EntityDefs $entityDefs = null,
    ): void {
        if (is_string($node)) {
            $scrubbed = $this->stripSqlStringLiterals($node);

            if (
                preg_match_all(
                    '/(?<![A-Za-z0-9_])(?:`([A-Za-z_][A-Za-z0-9_-]*)`|"([A-Za-z_][A-Za-z0-9_-]*)"|([A-Za-z_][A-Za-z0-9_]*))\s*\./',
                    $scrubbed,
                    $matches,
                    PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
                ) > 0
            ) {
                foreach ($matches as $match) {
                    $alias = $match[1] ?? $match[2] ?? $match[3] ?? null;

                    if (is_string($alias)) {
                        $aliases[$alias] = true;
                    }
                }
            }

            if (
                $entityDefs !== null &&
                preg_match_all('/(?<![A-Za-z0-9_.])([A-Za-z_][A-Za-z0-9_]*)(?![A-Za-z0-9_.(]|:\()/', $scrubbed, $attrMatches) > 0
            ) {
                foreach ($attrMatches[1] as $attrName) {
                    $attrDefs = $entityDefs->tryGetAttribute($attrName);

                    if ($attrDefs !== null && $attrDefs->getType() === AttributeType::FOREIGN) {
                        $relation = $attrDefs->getParam('relation');

                        if (is_string($relation) && $relation !== '') {
                            $aliases[$relation] = true;
                        }
                    }
                }
            }

            return;
        }

        if ($node instanceof Expression) {
            $this->collectReferencedAliases($node->getValue(), $aliases, $entityDefs);

            return;
        }

        if ($node instanceof Select) {
            $this->collectReferencedAliasesFromLateralSubQuery($node, $aliases);

            return;
        }

        if (is_array($node)) {
            foreach ($node as $key => $value) {
                if (is_string($key)) {
                    $this->collectReferencedAliases($key, $aliases, $entityDefs);
                }

                $this->collectReferencedAliases($value, $aliases, $entityDefs);
            }
        }
    }

    /**
     * @param mixed $existingWhereClause
     * @param array<string|int, mixed> $whereClause
     * @return array<string|int, mixed>
     */
    private function extractMissingWhereClause(mixed $existingWhereClause, array $whereClause): array
    {
        if (!is_array($existingWhereClause) || $existingWhereClause === []) {
            return $whereClause;
        }

        if (in_array($whereClause, $existingWhereClause, true)) {
            return [];
        }

        $missing = [];

        foreach ($whereClause as $key => $value) {
            if (is_int($key)) {
                if (!in_array($value, $existingWhereClause, true)) {
                    $missing[] = $value;
                }

                continue;
            }

            if (!array_key_exists($key, $existingWhereClause) || $existingWhereClause[$key] !== $value) {
                $missing[$key] = $value;
            }
        }

        return $missing;
    }

    /**
     * @return string[]
     */
    public function getLostStageList(): array
    {
        $list = [];

        $probabilityMap =  $this->metadata
            ->get(['entityDefs', OpportunityEntity::ENTITY_TYPE, 'fields', 'stage', 'probabilityMap']) ?? [];

        $stageList = $this->metadata->get('entityDefs.Opportunity.fields.stage.options', []);

        foreach ($stageList as $stage) {
            $value = $probabilityMap[$stage] ?? 0;

            if (!$value) {
                $list[] = $stage;
            }
        }

        return $list;
    }

    /**
     * @return string[]
     */
    public function getWonStageList(): array
    {
        $list = [];

        $probabilityMap =  $this->metadata
            ->get(['entityDefs', OpportunityEntity::ENTITY_TYPE, 'fields', 'stage', 'probabilityMap']) ?? [];

        $stageList = $this->metadata->get('entityDefs.Opportunity.fields.stage.options', []);

        foreach ($stageList as $stage) {
            $value = $probabilityMap[$stage] ?? 0;

            if ($value == 100) {
                $list[] = $stage;
            }
        }

        return $list;
    }
}
