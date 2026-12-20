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
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Type\AttributeType;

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

        foreach (['select', 'groupBy', 'orderBy', 'havingClause', 'customHaving'] as $clauseKey) {
            if (array_key_exists($clauseKey, $raw)) {
                $resolveForeign = $clauseKey !== 'customHaving' ? $entityDefs : null;
                $this->collectReferencedAliases($raw[$clauseKey], $referencedAliases, $resolveForeign);
            }
        }

        if ($referencedAliases === []) {
            return;
        }

        $rawJoinConditions = is_array($raw['joinConditions'] ?? null) ? $raw['joinConditions'] : [];
        $allJoins = array_merge($rawJoins, $rawLeftJoins);

        // Transitively pull in prerequisite joins referenced inside retained joins' ON conditions
        // or LATERAL / subquery join definitions.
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

                if (is_array($join) && ($join[0] ?? null) instanceof Select) {
                    $this->collectReferencedAliases($join[0], $referencedAliases);
                }

                if (is_array($join) && isset($join[2])) {
                    $this->collectReferencedAliases($join[2], $referencedAliases);
                }

                if (array_key_exists($alias, $rawJoinConditions)) {
                    $this->collectReferencedAliases($rawJoinConditions[$alias], $referencedAliases);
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
    private function collectReferencedAliases(
        mixed $node,
        array &$aliases,
        ?EntityDefs $entityDefs = null,
    ): void {
        if (is_string($node)) {
            if (
                preg_match_all(
                    '/(?<![A-Za-z0-9_])(?:`([A-Za-z][A-Za-z0-9_]*)`|"([A-Za-z][A-Za-z0-9_]*)"|([A-Za-z][A-Za-z0-9_]*))\s*\./',
                    $node,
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
                preg_match_all('/(?<![A-Za-z0-9_.])([A-Za-z][A-Za-z0-9_]*)(?![A-Za-z0-9_.(]|:\()/', $node, $attrMatches) > 0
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
            $this->collectReferencedAliases($node->getRaw(), $aliases);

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
