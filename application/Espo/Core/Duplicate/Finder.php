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

namespace Espo\Core\Duplicate;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\SelectBuilderFactory;

use Espo\ORM\Collection;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Part\Where\AndGroup;
use Espo\ORM\Query\Part\Where\Exists;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBSelectBuilder;
use RuntimeException;

class Finder
{
    private const LIMIT = 5;
    private const MAX_SPLIT_BRANCHES = 16;
    private const MAX_WHERE_INSPECTION_DEPTH = 8;

    /** @var string[] */
    private const array COMPARISON_OPERATORS = [
        '!=s',
        '=s',
        '!=',
        '!*',
        '*',
        '>=',
        '<=',
        '>',
        '<',
        '=',
        '>=any',
        '<=any',
        '>any',
        '<any',
        '!=any',
        '=any',
        '>=all',
        '<=all',
        '>all',
        '<all',
        '!=all',
        '=all',
    ];

    /** @var array<string, ?WhereBuilder<Entity>> */
    private array $whereBuilderMap = [];

    public function __construct(
        private EntityManager $entityManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private WhereBuilderFactory $whereBuilderFactory
    ) {}

    /**
     * Check whether an entity has a duplicate.
     */
    public function check(Entity $entity): bool
    {
        $where = $this->getWhere($entity);

        if (!$where) {
            return false;
        }

        return $this->checkByWhere($entity, $where);
    }

    /**
     * Find entity duplicates.
     *
     * @return ?Collection<Entity>
     */
    public function find(Entity $entity): ?Collection
    {
        $where = $this->getWhere($entity);

        if (!$where) {
            return null;
        }

        return $this->findByWhere($entity, $where);
    }

    /**
     * The method is public for backward compatibility.
     */
    public function checkByWhere(Entity $entity, WhereItem $where): bool
    {
        $entityType = $entity->getEntityType();
        $excludedIds = $entity->hasId() ? [$entity->getId()] : [];
        $repository = $this->entityManager->getRDBRepository($entityType);
        $entityDefs = $this->tryGetEntityDefs($entityType);
        $knownAliases = [$this->toDbTableName($entityType) => true];

        foreach ($this->prepareBranches($entityType, $where) as $branch) {
            $branchWhere = $this->withExcludedIds($branch, $excludedIds);

            $builder = $repository->where($branchWhere);

            if (!$this->whereClauseRequiresImplicitJoin($branch->getRaw(), $entityDefs, $knownAliases)) {
                $builder->select(Attribute::ID);
            }

            $duplicate = $builder->findOne();

            if ($duplicate) {
                return true;
            }
        }

        return false;
    }

    /**
     * The method is public for backward compatibility.
     *
     * @return ?Collection<Entity>
     */
    public function findByWhere(Entity $entity, WhereItem $where): ?Collection
    {
        $entityType = $entity->getEntityType();

        try {
            $baseQuery = $this->selectBuilderFactory
                ->create()
                ->from($entityType)
                ->withStrictAccessControl()
                ->buildQueryBuilder()
                ->limit(0, self::LIMIT)
                ->build();
        } catch (Forbidden|BadRequest $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        $repository = $this->entityManager->getRDBRepository($entityType);
        $excludedIds = $entity->hasId() ? [$entity->getId()] : [];
        $rawBase = $baseQuery->getRaw();

        $canSplit =
            $baseQuery->getOrder() === [] &&
            $baseQuery->getGroup() === [] &&
            $baseQuery->getHaving() === null &&
            empty($rawBase['customHaving']) &&
            empty($rawBase['customWhere']) &&
            empty($rawBase['customJoin']) &&
            !$baseQuery->isForUpdate() &&
            !$baseQuery->isForShare() &&
            !$this->requiresImplicitJoin($entityType, $baseQuery, $where);

        $branches = $canSplit ?
            $this->prepareBranches($entityType, $where) :
            [$where];

        if (count($branches) === 1) {
            $builder = $repository
                ->clone($baseQuery)
                ->where($this->withExcludedIds($branches[0], $excludedIds));

            $this->ensureSelectAll($builder, $baseQuery);

            $collection = $builder->find();

            return count($collection) > 0 ? $collection : null;
        }

        $ids = [];

        foreach ($branches as $branch) {
            $remaining = self::LIMIT - count($ids);

            if ($remaining <= 0) {
                break;
            }

            $branchWhere = $this->withExcludedIds($branch, $excludedIds);

            $branchBuilder = $repository
                ->clone($baseQuery)
                ->select([Attribute::ID])
                ->where($branchWhere)
                ->limit(0, $remaining);

            if ($this->queryMayMultiplyRows($entityType, $baseQuery, $branch)) {
                $branchBuilder->distinct();
            }

            $branchCollection = $branchBuilder->find();

            foreach ($branchCollection as $item) {
                $id = $item->getId();

                if (in_array($id, $ids, true)) {
                    continue;
                }

                $ids[] = $id;
                $excludedIds[] = $id;

                if (count($ids) >= self::LIMIT) {
                    break;
                }
            }
        }

        if ($ids === []) {
            return null;
        }

        $finalBuilder = $repository
            ->clone($baseQuery)
            ->where([Attribute::ID => $ids]);

        $this->ensureSelectAll($finalBuilder, $baseQuery);

        $collection = $finalBuilder->find();

        return count($collection) > 0 ? $collection : null;
    }

    /**
     * Guarantee that all base entity columns (including `id`) are selected even when
     * an AdditionalApplier appended custom select items without a leading `*`.
     *
     * @param RDBSelectBuilder<Entity, EntityCollection<Entity>> $builder
     */
    private function ensureSelectAll(RDBSelectBuilder $builder, Select $baseQuery): void
    {
        $baseSelect = $baseQuery->getRaw()['select'] ?? [];

        if (!is_array($baseSelect) || $baseSelect === []) {
            return;
        }

        $first = $baseSelect[0] ?? null;

        if ($first === '*' || (is_array($first) && ($first[0] ?? null) === '*')) {
            return;
        }

        $hasWildcard = false;
        $filtered = [];

        foreach ($baseSelect as $item) {
            if ($item === '*' || (is_array($item) && ($item[0] ?? null) === '*')) {
                $hasWildcard = true;

                continue;
            }

            $filtered[] = $item;
        }

        if ($baseQuery->getGroup() !== [] && !$hasWildcard) {
            return;
        }

        /** @var array<int, string[]|string> $selectList */
        $selectList = array_merge(['*'], $filtered);

        $builder->select($selectList);
    }

    /**
     * Split a top-level OR disjunction into index-friendly branches, coalescing repeated
     * single-attribute equality predicates and keeping unindexed same-table predicates
     * grouped into a single scan at the end.
     *
     * @return WhereItem[]
     */
    private function prepareBranches(string $entityType, WhereItem $where): array
    {
        $rawBranches = $this->extractRawBranches($where);

        if ($rawBranches === null) {
            return [$where];
        }

        $entityDefs = $this->tryGetEntityDefs($entityType);

        if ($entityDefs !== null) {
            $rawBranches = $this->coalesceEqualityBranches($rawBranches, $entityDefs);
            $branches = $this->groupBranchesByIndexability($rawBranches, $entityDefs);
        } else {
            $branches = array_map(
                static fn (array $rawBranch): WhereItem => AndGroup::fromRaw($rawBranch),
                $rawBranches
            );
        }

        if (count($branches) > self::MAX_SPLIT_BRANCHES) {
            return [$where];
        }

        return $branches;
    }

    /**
     * @return ?array<int, array<string|int, mixed>>
     */
    private function extractRawBranches(WhereItem $where): ?array
    {
        $rawOr = $this->extractTopLevelOr($where);

        if ($rawOr === null || count($rawOr) <= 1) {
            return null;
        }

        $rawBranches = [];

        foreach ($rawOr as $key => $value) {
            if (is_int($key)) {
                if (!is_array($value)) {
                    return null;
                }

                while (count($value) === 1 && array_key_exists(0, $value) && is_array($value[0])) {
                    $value = $value[0];
                }

                if (
                    !$this->isNonEmptyWhereArray($value) ||
                    (count($value) === 1 && array_key_exists(0, $value) && !is_array($value[0]))
                ) {
                    return null;
                }

                $rawBranches[] = $value;

                continue;
            }

            if ($key === 'AND' || $key === 'OR' || $key === 'NOT') {
                if (!is_array($value) || !$this->isNonEmptyWhereArray($value)) {
                    return null;
                }
            }

            $rawBranches[] = [$key => $value];
        }

        return $rawBranches;
    }

    /**
     * Coalesce repeated single-predicate equality branches on the same attribute into a
     * single IN predicate while preserving order of first appearance and strict equality.
     *
     * @param array<int, array<string|int, mixed>> $rawBranches
     * @return array<int, array<string|int, mixed>>
     */
    private function coalesceEqualityBranches(array $rawBranches, EntityDefs $entityDefs): array
    {
        /**
         * @var array<int, array{
         *     type: 'raw',
         *     branch: array<string|int, mixed>,
         * }|array{
         *     type: 'group',
         *     attr: string,
         *     values: list<string|int>,
         *     count: int,
         *     firstRaw: array<string|int, mixed>,
         * }> $slots
         */
        $slots = [];
        /** @var array<string, int> $groupSlotIndexByAttr */
        $groupSlotIndexByAttr = [];

        foreach ($rawBranches as $rawBranch) {
            $coalesceItem = $this->tryExtractCoalesceableEquality($rawBranch, $entityDefs);

            if ($coalesceItem === null) {
                $slots[] = [
                    'type' => 'raw',
                    'branch' => $rawBranch,
                ];

                continue;
            }

            [$attr, $normalizedValue] = $coalesceItem;

            if (!isset($groupSlotIndexByAttr[$attr])) {
                $groupSlotIndexByAttr[$attr] = count($slots);
                $slots[] = [
                    'type' => 'group',
                    'attr' => $attr,
                    'values' => [$normalizedValue],
                    'count' => 1,
                    'firstRaw' => $rawBranch,
                ];

                continue;
            }

            $slotIndex = $groupSlotIndexByAttr[$attr];

            /** @var array{type: 'group', attr: string, values: list<string|int>, count: int, firstRaw: array<string|int, mixed>} $slot */
            $slot = $slots[$slotIndex];
            $slot['count']++;

            if (!in_array($normalizedValue, $slot['values'], true)) {
                $slot['values'][] = $normalizedValue;
            }

            $slots[$slotIndex] = $slot;
        }

        $result = [];

        foreach ($slots as $slot) {
            if ($slot['type'] === 'raw') {
                $result[] = $slot['branch'];

                continue;
            }

            if ($slot['count'] === 1) {
                $result[] = $slot['firstRaw'];

                continue;
            }

            $value = count($slot['values']) === 1 ?
                $slot['values'][0] :
                $slot['values'];

            $result[] = [$slot['attr'] . '=' => $value];
        }

        return $result;
    }

    /**
     * @param array<string|int, mixed> $rawBranch
     * @return ?array{0: string, 1: string|int}
     */
    private function tryExtractCoalesceableEquality(array $rawBranch, EntityDefs $entityDefs): ?array
    {
        if (count($rawBranch) !== 1) {
            return null;
        }

        $key = array_key_first($rawBranch);

        if (
            !is_string($key) ||
            $key === 'AND' ||
            $key === 'OR' ||
            $key === 'NOT' ||
            $key === 'EXISTS'
        ) {
            return null;
        }

        $value = $rawBranch[$key];

        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        [$attr, $opOrm] = $this->splitWhereKey($key);

        if (
            $opOrm !== '=' ||
            str_contains($attr, '.') ||
            str_contains($attr, ':') ||
            str_starts_with($attr, '#') ||
            !$entityDefs->hasAttribute($attr)
        ) {
            return null;
        }

        $attrDefs = $entityDefs->getAttribute($attr);
        $customWhere = $attrDefs->getParam('where');

        if (is_array($customWhere)) {
            $fieldType = $attrDefs->getParam('fieldType');

            if ($fieldType === FieldType::EMAIL && isset($customWhere['IN'])) {
                if (!is_string($value) || preg_match('/^[\x00-\x7F]*$/', $value) !== 1) {
                    return null;
                }

                return [$attr, strtolower($value)];
            }

            if ($fieldType === FieldType::PHONE) {
                if (!isset($customWhere['IN']) || !is_string($value)) {
                    return null;
                }

                return [$attr, $value];
            }

            if ($this->hasIdenticalIdSubqueryEqualAndIn($customWhere)) {
                return [$attr, $value];
            }

            return null;
        }

        $attrType = $this->getAttributeType($attrDefs);

        if (
            $attrDefs->isNotStorable() ||
            $attrType === Entity::FOREIGN ||
            $attrType === Entity::BOOL
        ) {
            return null;
        }

        return [$attr, $value];
    }

    /**
     * @param array<string, mixed> $customWhere
     */
    private function hasIdenticalIdSubqueryEqualAndIn(array $customWhere): bool
    {
        $eqDef = $customWhere['='] ?? null;
        $inDef = $customWhere['IN'] ?? null;

        if (!is_array($eqDef) || !is_array($inDef) || $eqDef !== $inDef) {
            return false;
        }

        $whereClause = $eqDef['whereClause'] ?? null;

        return is_array($whereClause) &&
            count($whereClause) === 1 &&
            array_key_exists('id=s', $whereClause) &&
            empty($eqDef['joins']) &&
            empty($eqDef['leftJoins']);
    }

    /**
     * Keep indexable/join/subquery branches individually first (for fast short-circuit seeks)
     * and collapse all remaining unindexed same-table branches into a single trailing scan.
     *
     * @param array<int, array<string|int, mixed>> $rawBranches
     * @return WhereItem[]
     */
    private function groupBranchesByIndexability(array $rawBranches, EntityDefs $entityDefs): array
    {
        $indexedLeadingAttrs = $this->getIndexedLeadingAttributes($entityDefs);

        $indexable = [];
        $unindexed = [];

        foreach ($rawBranches as $rawBranch) {
            if ($this->isIndexableOrJoinBranch($rawBranch, $entityDefs, $indexedLeadingAttrs)) {
                $indexable[] = $rawBranch;
            } else {
                $unindexed[] = $rawBranch;
            }
        }

        $branches = [];

        foreach ($indexable as $rawBranch) {
            $branches[] = AndGroup::fromRaw($rawBranch);
        }

        if (count($unindexed) === 1) {
            $branches[] = AndGroup::fromRaw($unindexed[0]);
        } else if (count($unindexed) > 1) {
            $branches[] = AndGroup::fromRaw(['OR' => $unindexed]);
        }

        return $branches;
    }

    /**
     * @return array<string, true>
     */
    private function getIndexedLeadingAttributes(EntityDefs $entityDefs): array
    {
        $indexed = [Attribute::ID => true];

        foreach ($entityDefs->getIndexList() as $indexDefs) {
            if (in_array('fulltext', $indexDefs->getFlagList(), true)) {
                continue;
            }

            $columns = $indexDefs->getColumnList();

            if ($columns === []) {
                continue;
            }

            $indexed[$columns[0]] = true;

            if ($columns[0] === Attribute::DELETED && isset($columns[1])) {
                $indexed[$columns[1]] = true;
            }
        }

        return $indexed;
    }

    /**
     * @param array<string|int, mixed> $clause
     * @param array<string, true> $indexedLeadingAttrs
     */
    private function isIndexableOrJoinBranch(
        array $clause,
        EntityDefs $entityDefs,
        array $indexedLeadingAttrs
    ): bool {
        foreach ($clause as $key => $value) {
            if (is_int($key)) {
                if (
                    is_array($value) &&
                    $this->isIndexableOrJoinBranch($value, $entityDefs, $indexedLeadingAttrs)
                ) {
                    return true;
                }

                continue;
            }

            if ($key === 'AND') {
                if (
                    is_array($value) &&
                    $this->isIndexableOrJoinBranch($value, $entityDefs, $indexedLeadingAttrs)
                ) {
                    return true;
                }

                continue;
            }

            if ($key === 'OR' || $key === 'NOT') {
                continue;
            }

            if ($key === 'EXISTS') {
                return true;
            }

            [$expr, $opOrm] = $this->splitWhereKey($key);

            if ($opOrm === '=s' || $opOrm === '!=s' || str_contains($expr, '.')) {
                return true;
            }

            if (
                str_contains($expr, ':') ||
                str_starts_with($expr, '#') ||
                !$entityDefs->hasAttribute($expr)
            ) {
                continue;
            }

            $attrDefs = $entityDefs->getAttribute($expr);

            if (
                is_array($attrDefs->getParam('where')) ||
                $this->getAttributeType($attrDefs) === Entity::FOREIGN
            ) {
                return true;
            }

            if (
                $opOrm === '=' &&
                isset($indexedLeadingAttrs[$expr]) &&
                (is_scalar($value) || (is_array($value) && $value !== []))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether `$baseQuery` or `$where` relies on an implicit BELONGS_TO / HAS_ONE
     * join that `BaseQueryComposer` only auto-attaches when `select` is empty / wildcard.
     */
    private function requiresImplicitJoin(string $entityType, Select $baseQuery, WhereItem $where): bool
    {
        $baseAlias = $baseQuery->getFromAlias() ?? $this->toDbTableName($entityType);
        $knownAliases = [
            $baseAlias => true,
        ];

        $joins = $baseQuery->getJoins();

        foreach ($joins as $join) {
            $alias = $join->getAlias() ?? $join->getTarget();

            if (is_string($alias)) {
                $knownAliases[$alias] = true;
            }
        }

        $rawBase = $baseQuery->getRaw();
        $rawLeftJoins = $rawBase['leftJoins'] ?? [];

        if (is_array($rawLeftJoins)) {
            $knownAliases = $this->collectRawJoinAliases($rawLeftJoins, $knownAliases);
        }

        $entityDefs = $this->tryGetEntityDefs($entityType);

        foreach ($joins as $join) {
            $joinConditions = $join->getConditions();

            if (
                $joinConditions !== null &&
                $this->whereClauseRequiresImplicitJoin($joinConditions->getRaw(), $entityDefs, $knownAliases, 0, false)
            ) {
                return true;
            }

            $joinTarget = $join->getTarget();

            if (
                $joinTarget instanceof Select &&
                $this->subQueryRequiresOuterImplicitJoin($joinTarget->getRaw(), $entityDefs, $knownAliases)
            ) {
                return true;
            }
        }

        if (is_array($rawLeftJoins)) {
            foreach ($rawLeftJoins as $joinItem) {
                if (!is_string($joinItem) && !is_array($joinItem)) {
                    return true;
                }

                if (!is_array($joinItem)) {
                    continue;
                }

                if (isset($joinItem[2])) {
                    $joinCond = $joinItem[2] instanceof WhereItem ? $joinItem[2]->getRaw() : $joinItem[2];

                    if (
                        !is_array($joinCond) ||
                        $this->whereClauseRequiresImplicitJoin($joinCond, $entityDefs, $knownAliases, 0, false)
                    ) {
                        return true;
                    }
                }

                if (
                    ($joinItem[0] ?? null) instanceof Select &&
                    $this->subQueryRequiresOuterImplicitJoin($joinItem[0]->getRaw(), $entityDefs, $knownAliases)
                ) {
                    return true;
                }
            }
        }

        $rawJoinConditions = $rawBase['joinConditions'] ?? null;

        if ($rawJoinConditions !== null) {
            if (!is_array($rawJoinConditions)) {
                return true;
            }

            foreach ($rawJoinConditions as $joinCond) {
                if ($joinCond === null) {
                    continue;
                }

                if ($joinCond instanceof WhereItem) {
                    $joinCond = $joinCond->getRaw();
                }

                if (
                    !is_array($joinCond) ||
                    $this->whereClauseRequiresImplicitJoin($joinCond, $entityDefs, $knownAliases, 0, false)
                ) {
                    return true;
                }
            }
        }

        $baseWhere = $baseQuery->getWhere();

        if (
            $baseWhere !== null &&
            $this->whereClauseRequiresImplicitJoin($baseWhere->getRaw(), $entityDefs, $knownAliases)
        ) {
            return true;
        }

        return $this->whereClauseRequiresImplicitJoin($where->getRaw(), $entityDefs, $knownAliases);
    }

    /**
     * @param array<string|int, mixed> $clause
     * @param array<string, true> $knownAliases
     */
    private function whereClauseRequiresImplicitJoin(
        array $clause,
        ?EntityDefs $entityDefs,
        array $knownAliases,
        int $depth = 0,
        bool $allowDynamicJoins = true
    ): bool {
        if ($depth > self::MAX_WHERE_INSPECTION_DEPTH) {
            return true;
        }

        foreach ($clause as $key => $value) {
            if (is_int($key)) {
                if ($value instanceof WhereItem) {
                    $value = $value->getRaw();
                }

                if (is_array($value)) {
                    if ($this->whereClauseRequiresImplicitJoin($value, $entityDefs, $knownAliases, $depth + 1, $allowDynamicJoins)) {
                        return true;
                    }
                } else if (is_string($value)) {
                    if ($this->expressionRequiresImplicitJoin($value, $entityDefs, $knownAliases)) {
                        return true;
                    }
                } else {
                    return true;
                }

                continue;
            }

            $trimmedKey = trim($key);

            if ($trimmedKey === 'AND' || $trimmedKey === 'OR' || $trimmedKey === 'NOT') {
                if ($value instanceof WhereItem) {
                    $value = $value->getRaw();
                }

                if (
                    !is_array($value) ||
                    $this->whereClauseRequiresImplicitJoin($value, $entityDefs, $knownAliases, $depth + 1, $allowDynamicJoins)
                ) {
                    return true;
                }

                continue;
            }

            if ($trimmedKey === 'EXISTS') {
                if ($value instanceof Select) {
                    if (
                        $this->subQueryRequiresOuterImplicitJoin(
                            $value->getRaw(),
                            $entityDefs,
                            $knownAliases,
                            $depth + 1
                        )
                    ) {
                        return true;
                    }
                } else if (is_array($value)) {
                    if ($this->subQueryRequiresOuterImplicitJoin($value, $entityDefs, $knownAliases, $depth + 1)) {
                        return true;
                    }
                } else {
                    return true;
                }

                continue;
            }

            $isNotValue = str_ends_with($trimmedKey, ':');
            $cleanKey = $isNotValue ? substr($trimmedKey, 0, -1) : $trimmedKey;
            [$expr, $opOrm] = $this->splitWhereKey($cleanKey);

            $hasMatchedCustomWhere = false;
            $matchedWhereDefs = [];

            if ($entityDefs !== null && $entityDefs->hasAttribute($expr)) {
                $attrDefs = $entityDefs->getAttribute($expr);
                $customWhere = $attrDefs->getParam('where');

                if (is_array($customWhere)) {
                    if ($value === '{value}') {
                        foreach ($customWhere as $whereDef) {
                            if ($whereDef !== null) {
                                $matchedWhereDefs[] = $whereDef;
                            }
                        }
                    } else {
                        $operatorKey = $this->resolveWhereOperatorKey($opOrm, $value, $this->getAttributeType($attrDefs));

                        if (array_key_exists($operatorKey, $customWhere) && $customWhere[$operatorKey] !== null) {
                            $hasMatchedCustomWhere = true;
                            $matchedWhereDefs[] = $customWhere[$operatorKey];
                        }
                    }
                }
            }

            if (
                !$hasMatchedCustomWhere &&
                $this->expressionRequiresImplicitJoin($expr, $entityDefs, $knownAliases)
            ) {
                return true;
            }

            if ($opOrm === '=s' || $opOrm === '!=s') {
                if ($value instanceof Select) {
                    if (
                        $this->subQueryRequiresOuterImplicitJoin(
                            $value->getRaw(),
                            $entityDefs,
                            $knownAliases,
                            $depth + 1
                        )
                    ) {
                        return true;
                    }
                } else if (is_array($value)) {
                    $nestedSubRaw = $this->normalizeRawSubQueryParams($value, $entityDefs?->getName());

                    if (
                        $this->subQueryRequiresOuterImplicitJoin(
                            $nestedSubRaw,
                            $entityDefs,
                            $knownAliases,
                            $depth + 1
                        )
                    ) {
                        return true;
                    }
                } else {
                    return true;
                }
            } else if ($value instanceof Select) {
                if ($this->subQueryRequiresOuterImplicitJoin($value->getRaw(), $entityDefs, $knownAliases, $depth + 1)) {
                    return true;
                }
            } else if ($value instanceof Expression) {
                if ($this->expressionRequiresImplicitJoin($value->getValue(), $entityDefs, $knownAliases)) {
                    return true;
                }
            } else if ($isNotValue) {
                if (is_string($value)) {
                    if ($this->expressionRequiresImplicitJoin($value, $entityDefs, $knownAliases)) {
                        return true;
                    }
                } else if (is_array($value)) {
                    foreach ($value as $item) {
                        if ($item instanceof Expression) {
                            if ($this->expressionRequiresImplicitJoin($item->getValue(), $entityDefs, $knownAliases)) {
                                return true;
                            }

                            continue;
                        }

                        if (!is_string($item)) {
                            return true;
                        }

                        if ($this->expressionRequiresImplicitJoin($item, $entityDefs, $knownAliases)) {
                            return true;
                        }
                    }
                } else if ($value !== null) {
                    return true;
                }
            }

            if ($matchedWhereDefs === []) {
                continue;
            }

            foreach ($matchedWhereDefs as $whereDef) {
                if (is_string($whereDef)) {
                    if ($this->expressionRequiresImplicitJoin($whereDef, $entityDefs, $knownAliases)) {
                        return true;
                    }

                    continue;
                }

                if (!is_array($whereDef)) {
                    return true;
                }

                $localKnownAliases = $knownAliases;

                if ($allowDynamicJoins) {
                    $rawCustomJoins = $whereDef['joins'] ?? null;
                    $rawCustomLeftJoins = $whereDef['leftJoins'] ?? null;

                    if (
                        ($rawCustomJoins !== null && !is_array($rawCustomJoins)) ||
                        ($rawCustomLeftJoins !== null && !is_array($rawCustomLeftJoins))
                    ) {
                        return true;
                    }

                    $customJoins = is_array($rawCustomJoins) ? $rawCustomJoins : [];
                    $customLeftJoins = is_array($rawCustomLeftJoins) ? $rawCustomLeftJoins : [];

                    if ($customJoins !== []) {
                        $localKnownAliases = $this->collectRawJoinAliases($customJoins, $localKnownAliases);
                    }

                    if ($customLeftJoins !== []) {
                        $localKnownAliases = $this->collectRawJoinAliases($customLeftJoins, $localKnownAliases);
                    }

                    foreach ([$customJoins, $customLeftJoins] as $customJoinList) {
                        foreach ($customJoinList as $joinItem) {
                            if (!is_string($joinItem) && !is_array($joinItem)) {
                                return true;
                            }

                            if (!is_array($joinItem)) {
                                continue;
                            }

                            $joinTarget = $joinItem[0] ?? null;

                            if ($joinTarget instanceof Select) {
                                if (
                                    $this->subQueryRequiresOuterImplicitJoin(
                                        $joinTarget->getRaw(),
                                        $entityDefs,
                                        $localKnownAliases,
                                        $depth + 1
                                    )
                                ) {
                                    return true;
                                }
                            } else if (!is_string($joinTarget)) {
                                return true;
                            }

                            if (isset($joinItem[2])) {
                                $joinCond = $joinItem[2] instanceof WhereItem ? $joinItem[2]->getRaw() : $joinItem[2];

                                if (
                                    !is_array($joinCond) ||
                                    $this->whereClauseRequiresImplicitJoin(
                                        $joinCond,
                                        $entityDefs,
                                        $localKnownAliases,
                                        $depth + 1,
                                        false
                                    )
                                ) {
                                    return true;
                                }
                            }
                        }
                    }
                }

                if (isset($whereDef['customJoin'])) {
                    if (
                        !is_string($whereDef['customJoin']) ||
                        $this->dotExpressionRequiresImplicitJoin($whereDef['customJoin'], $entityDefs, $localKnownAliases)
                    ) {
                        return true;
                    }
                }

                if (!empty($whereDef['sql'])) {
                    if (
                        !is_string($whereDef['sql']) ||
                        $this->expressionRequiresImplicitJoin($whereDef['sql'], $entityDefs, $localKnownAliases)
                    ) {
                        return true;
                    }

                    continue;
                }

                if (isset($whereDef['whereClause'])) {
                    $customWhereClause = $whereDef['whereClause'] instanceof WhereItem ?
                        $whereDef['whereClause']->getRaw() :
                        $whereDef['whereClause'];

                    if (
                        !is_array($customWhereClause) ||
                        $this->whereClauseRequiresImplicitJoin(
                            $customWhereClause,
                            $entityDefs,
                            $localKnownAliases,
                            $depth + 1,
                            $allowDynamicJoins
                        )
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Inspect a subquery for references to outer implicit BELONGS_TO / HAS_ONE / select-join
     * aliases that are not shadowed by inner FROM / JOIN aliases.
     *
     * @param array<string|int, mixed> $subRaw
     * @param array<string, true> $outerKnownAliases
     */
    private function subQueryRequiresOuterImplicitJoin(
        array $subRaw,
        ?EntityDefs $entityDefs,
        array $outerKnownAliases,
        int $depth = 0
    ): bool {
        if ($depth > self::MAX_WHERE_INSPECTION_DEPTH) {
            return true;
        }

        $fallbackEntityType = is_string($subRaw['entityType'] ?? null) && $subRaw['entityType'] !== '' ?
            $subRaw['entityType'] :
            null;

        if (!empty($subRaw['selectParams']) && is_array($subRaw['selectParams'])) {
            $subRaw = $subRaw['selectParams'];
        }

        $subEntityType = is_string($subRaw['from'] ?? null) && $subRaw['from'] !== '' ?
            $subRaw['from'] :
            (
                is_string($subRaw['entityType'] ?? null) && $subRaw['entityType'] !== '' ?
                    $subRaw['entityType'] :
                    $fallbackEntityType
            );

        $subEntityDefs = !isset($subRaw['fromQuery']) && $subEntityType !== null ?
            $this->tryGetEntityDefs($subEntityType) :
            null;

        $innerKnownAliases = $outerKnownAliases;

        $fromAlias = $subRaw['fromAlias'] ?? null;

        if (is_string($fromAlias) && $fromAlias !== '') {
            $innerKnownAliases[$fromAlias] = true;
        } else if ($subEntityType !== null) {
            $innerKnownAliases[$this->toDbTableName($subEntityType)] = true;
        }

        $rawInnerJoins = $subRaw['joins'] ?? null;
        $rawInnerLeftJoins = $subRaw['leftJoins'] ?? null;

        if (
            ($rawInnerJoins !== null && !is_array($rawInnerJoins)) ||
            ($rawInnerLeftJoins !== null && !is_array($rawInnerLeftJoins))
        ) {
            return true;
        }

        $innerJoins = is_array($rawInnerJoins) ? $rawInnerJoins : [];
        $innerLeftJoins = is_array($rawInnerLeftJoins) ? $rawInnerLeftJoins : [];

        if ($innerJoins !== []) {
            $innerKnownAliases = $this->collectRawJoinAliases($innerJoins, $innerKnownAliases);
        }

        if ($innerLeftJoins !== []) {
            $innerKnownAliases = $this->collectRawJoinAliases($innerLeftJoins, $innerKnownAliases);
        }

        if (isset($subRaw['fromQuery'])) {
            if (!$subRaw['fromQuery'] instanceof Select) {
                return true;
            }

            if (
                $this->subQueryRequiresOuterImplicitJoin(
                    $subRaw['fromQuery']->getRaw(),
                    $entityDefs,
                    $outerKnownAliases,
                    $depth + 1
                )
            ) {
                return true;
            }
        }

        foreach (['customWhere', 'customHaving', 'customJoin'] as $rawSqlKey) {
            $rawSql = $subRaw[$rawSqlKey] ?? null;

            if ($rawSql === null) {
                continue;
            }

            if (
                !is_string($rawSql) ||
                $this->dotExpressionRequiresImplicitJoin($rawSql, $entityDefs, $innerKnownAliases)
            ) {
                return true;
            }
        }

        $selectItems = $subRaw['select'] ?? null;

        if ($selectItems !== null) {
            if (!is_array($selectItems)) {
                return true;
            }

            foreach ($selectItems as $item) {
                if (
                    $this->subQuerySelectItemRequiresOuterImplicitJoin(
                        $item,
                        $entityDefs,
                        $innerKnownAliases,
                        $subEntityDefs,
                        $depth
                    )
                ) {
                    return true;
                }
            }
        }

        foreach ([$innerJoins, $innerLeftJoins] as $joinList) {
            foreach ($joinList as $joinItem) {
                if (!is_string($joinItem) && !is_array($joinItem)) {
                    return true;
                }

                if (!is_array($joinItem)) {
                    continue;
                }

                $joinTarget = $joinItem[0] ?? null;

                if ($joinTarget instanceof Select) {
                    if (
                        $this->subQueryRequiresOuterImplicitJoin(
                            $joinTarget->getRaw(),
                            $entityDefs,
                            $innerKnownAliases,
                            $depth + 1
                        )
                    ) {
                        return true;
                    }
                } else if (!is_string($joinTarget)) {
                    return true;
                }

                if (isset($joinItem[2])) {
                    $joinCond = $joinItem[2] instanceof WhereItem ? $joinItem[2]->getRaw() : $joinItem[2];

                    if (
                        !is_array($joinCond) ||
                        $this->subQueryWhereRequiresOuterImplicitJoin(
                            $joinCond,
                            $entityDefs,
                            $innerKnownAliases,
                            $depth + 1,
                            $subEntityDefs,
                            $subEntityType,
                            false
                        )
                    ) {
                        return true;
                    }
                }
            }
        }

        $joinConditions = $subRaw['joinConditions'] ?? null;

        if ($joinConditions !== null) {
            if (!is_array($joinConditions)) {
                return true;
            }

            foreach ($joinConditions as $condClause) {
                if ($condClause === null) {
                    continue;
                }

                if ($condClause instanceof WhereItem) {
                    $condClause = $condClause->getRaw();
                }

                if (
                    !is_array($condClause) ||
                    $this->subQueryWhereRequiresOuterImplicitJoin(
                        $condClause,
                        $entityDefs,
                        $innerKnownAliases,
                        $depth + 1,
                        $subEntityDefs,
                        $subEntityType,
                        false
                    )
                ) {
                    return true;
                }
            }
        }

        foreach (['whereClause', 'havingClause'] as $clauseKey) {
            $clause = $subRaw[$clauseKey] ?? null;

            if ($clause === null) {
                continue;
            }

            if ($clause instanceof WhereItem) {
                $clause = $clause->getRaw();
            }

            if (
                !is_array($clause) ||
                $this->subQueryWhereRequiresOuterImplicitJoin(
                    $clause,
                    $entityDefs,
                    $innerKnownAliases,
                    $depth + 1,
                    $subEntityDefs,
                    $subEntityType
                )
            ) {
                return true;
            }
        }

        $groupByItems = $subRaw['groupBy'] ?? null;

        if ($groupByItems !== null) {
            if (!is_array($groupByItems)) {
                return true;
            }

            foreach ($groupByItems as $groupExpr) {
                if ($groupExpr instanceof Expression) {
                    $groupExpr = $groupExpr->getValue();
                }

                if (
                    !is_string($groupExpr) ||
                    $this->subQueryExpressionRequiresOuterImplicitJoin(
                        $groupExpr,
                        $entityDefs,
                        $innerKnownAliases,
                        $subEntityDefs,
                        [],
                        $depth + 1,
                        false
                    )
                ) {
                    return true;
                }
            }
        }

        $orderByItems = $subRaw['orderBy'] ?? null;

        if ($orderByItems !== null && $orderByItems !== []) {
            if (is_int($orderByItems)) {
                return false;
            }

            if ($orderByItems instanceof Expression) {
                $orderByItems = $orderByItems->getValue();
            }

            if (is_string($orderByItems)) {
                if (
                    $this->subQueryOrderExprRequiresOuterImplicitJoin(
                        $orderByItems,
                        $entityDefs,
                        $innerKnownAliases,
                        $subEntityDefs,
                        $depth
                    )
                ) {
                    return true;
                }
            } else if (is_array($orderByItems)) {
                foreach ($orderByItems as $orderItem) {
                    $orderExpr = is_array($orderItem) ? ($orderItem[0] ?? null) : $orderItem;

                    if (is_int($orderExpr)) {
                        continue;
                    }

                    if ($orderExpr instanceof Expression) {
                        $orderExpr = $orderExpr->getValue();
                    }

                    if (
                        !is_string($orderExpr) ||
                        $this->subQueryOrderExprRequiresOuterImplicitJoin(
                            $orderExpr,
                            $entityDefs,
                            $innerKnownAliases,
                            $subEntityDefs,
                            $depth
                        )
                    ) {
                        return true;
                    }
                }
            } else {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string|int, mixed> $raw
     * @return array<string|int, mixed>
     */
    private function normalizeRawSubQueryParams(array $raw, ?string $defaultEntityType): array
    {
        $subParams = !empty($raw['selectParams']) && is_array($raw['selectParams']) ?
            $raw['selectParams'] :
            $raw;

        if (!isset($subParams['from']) && !isset($subParams['fromQuery'])) {
            $entityType = is_string($raw['entityType'] ?? null) && $raw['entityType'] !== '' ?
                $raw['entityType'] :
                $defaultEntityType;

            if ($entityType !== null && $entityType !== '') {
                $subParams['from'] = $entityType;
            }
        }

        return $subParams;
    }

    /**
     * @param array<string, true> $knownAliases
     */
    private function subQuerySelectItemRequiresOuterImplicitJoin(
        mixed $item,
        ?EntityDefs $outerEntityDefs,
        array $knownAliases,
        ?EntityDefs $subEntityDefs,
        int $depth
    ): bool {
        if (is_array($item)) {
            if (!array_key_exists(0, $item)) {
                return true;
            }

            $item = $item[0];

            if (is_array($item)) {
                return true;
            }
        }

        if ($item instanceof Exists) {
            return $this->subQueryRequiresOuterImplicitJoin(
                $item->getRawValue()->getRaw(),
                $outerEntityDefs,
                $knownAliases,
                $depth + 1
            );
        }

        if ($item instanceof Selection) {
            $exists = $item->getExists();

            if ($exists !== null) {
                return $this->subQueryRequiresOuterImplicitJoin(
                    $exists->getRawValue()->getRaw(),
                    $outerEntityDefs,
                    $knownAliases,
                    $depth + 1
                );
            }

            $item = $item->getExpression()->getValue();
        } else if ($item instanceof Expression) {
            $item = $item->getValue();
        }

        if (!is_string($item)) {
            return true;
        }

        if ($item === '*' || stripos($item, 'VALUE:') === 0) {
            return false;
        }

        return $this->subQueryExpressionRequiresOuterImplicitJoin(
            $item,
            $outerEntityDefs,
            $knownAliases,
            $subEntityDefs,
            [],
            $depth + 1
        );
    }

    /**
     * @param array<string, true> $knownAliases
     */
    private function subQueryOrderExprRequiresOuterImplicitJoin(
        string $orderExpr,
        ?EntityDefs $outerEntityDefs,
        array $knownAliases,
        ?EntityDefs $subEntityDefs,
        int $depth
    ): bool {
        if (str_starts_with($orderExpr, 'LIST:') && substr_count($orderExpr, ':') === 2) {
            $orderExpr = explode(':', $orderExpr)[1];
        }

        if (
            $subEntityDefs !== null &&
            $subEntityDefs->hasAttribute($orderExpr) &&
            $subEntityDefs->getAttribute($orderExpr)->getParam('order') !== null
        ) {
            return true;
        }

        return $this->subQueryExpressionRequiresOuterImplicitJoin(
            $orderExpr,
            $outerEntityDefs,
            $knownAliases,
            $subEntityDefs,
            [],
            $depth + 1
        );
    }

    /**
     * @param array<string|int, mixed> $clause
     * @param array<string, true> $knownAliases
     */
    private function subQueryWhereRequiresOuterImplicitJoin(
        array $clause,
        ?EntityDefs $entityDefs,
        array $knownAliases,
        int $depth,
        ?EntityDefs $subEntityDefs = null,
        ?string $subEntityType = null,
        bool $allowDynamicJoins = true
    ): bool {
        if ($depth > self::MAX_WHERE_INSPECTION_DEPTH) {
            return true;
        }

        foreach ($clause as $key => $value) {
            if (is_int($key)) {
                if ($value instanceof WhereItem) {
                    $value = $value->getRaw();
                }

                if (is_array($value)) {
                    if (
                        $this->subQueryWhereRequiresOuterImplicitJoin(
                            $value,
                            $entityDefs,
                            $knownAliases,
                            $depth + 1,
                            $subEntityDefs,
                            $subEntityType,
                            $allowDynamicJoins
                        )
                    ) {
                        return true;
                    }
                } else if (is_string($value)) {
                    if (
                        $this->subQueryExpressionRequiresOuterImplicitJoin(
                            $value,
                            $entityDefs,
                            $knownAliases,
                            $subEntityDefs,
                            [],
                            $depth + 1,
                            $allowDynamicJoins
                        )
                    ) {
                        return true;
                    }
                } else {
                    return true;
                }

                continue;
            }

            $trimmedKey = trim($key);

            if ($trimmedKey === 'AND' || $trimmedKey === 'OR' || $trimmedKey === 'NOT') {
                if ($value instanceof WhereItem) {
                    $value = $value->getRaw();
                }

                if (
                    !is_array($value) ||
                    $this->subQueryWhereRequiresOuterImplicitJoin(
                        $value,
                        $entityDefs,
                        $knownAliases,
                        $depth + 1,
                        $subEntityDefs,
                        $subEntityType,
                        $allowDynamicJoins
                    )
                ) {
                    return true;
                }

                continue;
            }

            if ($trimmedKey === 'EXISTS') {
                if ($value instanceof Select) {
                    if (
                        $this->subQueryRequiresOuterImplicitJoin(
                            $value->getRaw(),
                            $entityDefs,
                            $knownAliases,
                            $depth + 1
                        )
                    ) {
                        return true;
                    }
                } else if (is_array($value)) {
                    if ($this->subQueryRequiresOuterImplicitJoin($value, $entityDefs, $knownAliases, $depth + 1)) {
                        return true;
                    }
                } else {
                    return true;
                }

                continue;
            }

            $isNotValue = str_ends_with($trimmedKey, ':');
            $cleanKey = $isNotValue ? substr($trimmedKey, 0, -1) : $trimmedKey;
            [$expr, $opOrm] = $this->splitWhereKey($cleanKey);

            $hasMatchedCustomWhere = false;
            $matchedWhereDefs = [];

            if ($subEntityDefs !== null && $subEntityDefs->hasAttribute($expr)) {
                $subAttrDefs = $subEntityDefs->getAttribute($expr);
                $customWhere = $subAttrDefs->getParam('where');

                if (is_array($customWhere)) {
                    if ($value === '{value}') {
                        foreach ($customWhere as $whereDef) {
                            if ($whereDef !== null) {
                                $matchedWhereDefs[] = $whereDef;
                            }
                        }
                    } else {
                        $operatorKey = $this->resolveWhereOperatorKey(
                            $opOrm,
                            $value,
                            $this->getAttributeType($subAttrDefs)
                        );

                        if (array_key_exists($operatorKey, $customWhere) && $customWhere[$operatorKey] !== null) {
                            $hasMatchedCustomWhere = true;
                            $matchedWhereDefs[] = $customWhere[$operatorKey];
                        }
                    }
                }
            }

            if (
                !$hasMatchedCustomWhere &&
                $this->subQueryExpressionRequiresOuterImplicitJoin(
                    $expr,
                    $entityDefs,
                    $knownAliases,
                    $subEntityDefs,
                    [],
                    $depth + 1,
                    $allowDynamicJoins
                )
            ) {
                return true;
            }

            if ($opOrm === '=s' || $opOrm === '!=s') {
                if ($value instanceof Select) {
                    if (
                        $this->subQueryRequiresOuterImplicitJoin(
                            $value->getRaw(),
                            $entityDefs,
                            $knownAliases,
                            $depth + 1
                        )
                    ) {
                        return true;
                    }
                } else if (is_array($value)) {
                    $nestedSubRaw = $this->normalizeRawSubQueryParams($value, $subEntityType);

                    if (
                        $this->subQueryRequiresOuterImplicitJoin(
                            $nestedSubRaw,
                            $entityDefs,
                            $knownAliases,
                            $depth + 1
                        )
                    ) {
                        return true;
                    }
                } else {
                    return true;
                }
            } else if ($value instanceof Select) {
                if ($this->subQueryRequiresOuterImplicitJoin($value->getRaw(), $entityDefs, $knownAliases, $depth + 1)) {
                    return true;
                }
            } else if ($value instanceof Expression) {
                if (
                    $this->subQueryExpressionRequiresOuterImplicitJoin(
                        $value->getValue(),
                        $entityDefs,
                        $knownAliases,
                        $subEntityDefs,
                        [],
                        $depth + 1,
                        $allowDynamicJoins
                    )
                ) {
                    return true;
                }
            } else if ($isNotValue) {
                if (is_string($value)) {
                    if (
                        $this->subQueryExpressionRequiresOuterImplicitJoin(
                            $value,
                            $entityDefs,
                            $knownAliases,
                            $subEntityDefs,
                            [],
                            $depth + 1,
                            $allowDynamicJoins
                        )
                    ) {
                        return true;
                    }
                } else if (is_array($value)) {
                    foreach ($value as $item) {
                        if ($item instanceof Expression) {
                            if (
                                $this->subQueryExpressionRequiresOuterImplicitJoin(
                                    $item->getValue(),
                                    $entityDefs,
                                    $knownAliases,
                                    $subEntityDefs,
                                    [],
                                    $depth + 1,
                                    $allowDynamicJoins
                                )
                            ) {
                                return true;
                            }

                            continue;
                        }

                        if (!is_string($item)) {
                            return true;
                        }

                        if (
                            $this->subQueryExpressionRequiresOuterImplicitJoin(
                                $item,
                                $entityDefs,
                                $knownAliases,
                                $subEntityDefs,
                                [],
                                $depth + 1,
                                $allowDynamicJoins
                            )
                        ) {
                            return true;
                        }
                    }
                } else if ($value !== null) {
                    return true;
                }
            }

            if ($matchedWhereDefs === []) {
                continue;
            }

            foreach ($matchedWhereDefs as $whereDef) {
                if (
                    $this->subQueryCustomWhereDefRequiresOuterImplicitJoin(
                        $whereDef,
                        $entityDefs,
                        $knownAliases,
                        $depth,
                        $subEntityDefs,
                        $subEntityType,
                        $allowDynamicJoins
                    )
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, true> $knownAliases
     */
    private function subQueryCustomWhereDefRequiresOuterImplicitJoin(
        mixed $whereDef,
        ?EntityDefs $outerEntityDefs,
        array $knownAliases,
        int $depth,
        ?EntityDefs $subEntityDefs,
        ?string $subEntityType,
        bool $allowDynamicJoins = true
    ): bool {
        if (is_string($whereDef)) {
            return $this->subQueryExpressionRequiresOuterImplicitJoin(
                $whereDef,
                $outerEntityDefs,
                $knownAliases,
                $subEntityDefs,
                [],
                $depth + 1,
                $allowDynamicJoins
            );
        }

        if (!is_array($whereDef)) {
            return true;
        }

        $localKnownAliases = $knownAliases;

        if ($allowDynamicJoins) {
            $rawCustomJoins = $whereDef['joins'] ?? null;
            $rawCustomLeftJoins = $whereDef['leftJoins'] ?? null;

            if (
                ($rawCustomJoins !== null && !is_array($rawCustomJoins)) ||
                ($rawCustomLeftJoins !== null && !is_array($rawCustomLeftJoins))
            ) {
                return true;
            }

            $customJoins = is_array($rawCustomJoins) ? $rawCustomJoins : [];
            $customLeftJoins = is_array($rawCustomLeftJoins) ? $rawCustomLeftJoins : [];

            if ($customJoins !== []) {
                $localKnownAliases = $this->collectRawJoinAliases($customJoins, $localKnownAliases);
            }

            if ($customLeftJoins !== []) {
                $localKnownAliases = $this->collectRawJoinAliases($customLeftJoins, $localKnownAliases);
            }

            foreach ([$customJoins, $customLeftJoins] as $customJoinList) {
                foreach ($customJoinList as $joinItem) {
                    if (!is_string($joinItem) && !is_array($joinItem)) {
                        return true;
                    }

                    if (!is_array($joinItem)) {
                        continue;
                    }

                    $joinTarget = $joinItem[0] ?? null;

                    if ($joinTarget instanceof Select) {
                        if (
                            $this->subQueryRequiresOuterImplicitJoin(
                                $joinTarget->getRaw(),
                                $outerEntityDefs,
                                $localKnownAliases,
                                $depth + 1
                            )
                        ) {
                            return true;
                        }
                    } else if (!is_string($joinTarget)) {
                        return true;
                    }

                    if (isset($joinItem[2])) {
                        $joinCond = $joinItem[2] instanceof WhereItem ? $joinItem[2]->getRaw() : $joinItem[2];

                        if (
                            !is_array($joinCond) ||
                            $this->subQueryWhereRequiresOuterImplicitJoin(
                                $joinCond,
                                $outerEntityDefs,
                                $localKnownAliases,
                                $depth + 1,
                                $subEntityDefs,
                                $subEntityType,
                                false
                            )
                        ) {
                            return true;
                        }
                    }
                }
            }
        }

        if (isset($whereDef['customJoin'])) {
            if (
                !is_string($whereDef['customJoin']) ||
                $this->dotExpressionRequiresImplicitJoin($whereDef['customJoin'], $outerEntityDefs, $localKnownAliases)
            ) {
                return true;
            }
        }

        if (!empty($whereDef['sql'])) {
            return !is_string($whereDef['sql']) ||
                $this->subQueryExpressionRequiresOuterImplicitJoin(
                    $whereDef['sql'],
                    $outerEntityDefs,
                    $localKnownAliases,
                    $subEntityDefs,
                    [],
                    $depth + 1,
                    $allowDynamicJoins
                );
        }

        if (isset($whereDef['whereClause'])) {
            $customWhereClause = $whereDef['whereClause'] instanceof WhereItem ?
                $whereDef['whereClause']->getRaw() :
                $whereDef['whereClause'];

            if (
                !is_array($customWhereClause) ||
                $this->subQueryWhereRequiresOuterImplicitJoin(
                    $customWhereClause,
                    $outerEntityDefs,
                    $localKnownAliases,
                    $depth + 1,
                    $subEntityDefs,
                    $subEntityType,
                    $allowDynamicJoins
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, true> $knownAliases
     * @param array<string, true> $visitedAttributes
     */
    private function subQueryExpressionRequiresOuterImplicitJoin(
        string $expr,
        ?EntityDefs $outerEntityDefs,
        array $knownAliases,
        ?EntityDefs $subEntityDefs,
        array $visitedAttributes = [],
        int $depth = 0,
        bool $allowSelectParamJoins = true
    ): bool {
        if ($depth > self::MAX_WHERE_INSPECTION_DEPTH) {
            return true;
        }

        $trimmed = rtrim(trim($expr), ':');

        if ($subEntityDefs !== null && $subEntityDefs->hasAttribute($trimmed)) {
            return $this->subQueryAttributeRequiresOuterImplicitJoin(
                $trimmed,
                $outerEntityDefs,
                $knownAliases,
                $subEntityDefs,
                $visitedAttributes,
                $depth,
                $allowSelectParamJoins
            );
        }

        if ($subEntityDefs !== null) {
            foreach ($this->stripSqlStringLiteralsVariants($trimmed) as $withoutLiterals) {
                $stripped = preg_replace('/\bVALUE:[a-zA-Z0-9_.]*/', '', $withoutLiterals) ?? $withoutLiterals;

                if (
                    preg_match_all(
                        '/(?<![a-zA-Z0-9_.])([a-zA-Z_][a-zA-Z0-9_]*+)(?!(?:\s*\(|:(?!:)))/',
                        $stripped,
                        $matches
                    )
                ) {
                    foreach ($matches[1] as $token) {
                        if (
                            $subEntityDefs->hasAttribute($token) &&
                            $this->subQueryAttributeRequiresOuterImplicitJoin(
                                $token,
                                $outerEntityDefs,
                                $knownAliases,
                                $subEntityDefs,
                                $visitedAttributes,
                                $depth,
                                $allowSelectParamJoins
                            )
                        ) {
                            return true;
                        }
                    }
                }
            }
        }

        return $this->dotExpressionRequiresImplicitJoin($expr, $outerEntityDefs, $knownAliases);
    }

    /**
     * @param array<string, true> $knownAliases
     * @param array<string, true> $visitedAttributes
     */
    private function subQueryAttributeRequiresOuterImplicitJoin(
        string $attribute,
        ?EntityDefs $outerEntityDefs,
        array $knownAliases,
        EntityDefs $subEntityDefs,
        array $visitedAttributes = [],
        int $depth = 0,
        bool $allowSelectParamJoins = true
    ): bool {
        if (isset($visitedAttributes[$attribute])) {
            return false;
        }

        $visitedAttributes[$attribute] = true;
        $attrDefs = $subEntityDefs->getAttribute($attribute);

        if ($this->getAttributeType($attrDefs) === Entity::FOREIGN) {
            $relation = $attrDefs->getParam('relation');

            if (!is_string($relation) || $relation === '') {
                return true;
            }

            return $this->aliasRequiresImplicitJoin($relation, $outerEntityDefs, $knownAliases);
        }

        $selectParam = $attrDefs->getParam('select');

        if (is_string($selectParam)) {
            return $this->subQueryExpressionRequiresOuterImplicitJoin(
                $selectParam,
                $outerEntityDefs,
                $knownAliases,
                $subEntityDefs,
                $visitedAttributes,
                $depth + 1,
                $allowSelectParamJoins
            );
        }

        if (is_array($selectParam)) {
            $localKnownAliases = $knownAliases;

            if ($allowSelectParamJoins) {
                foreach (['joins', 'leftJoins'] as $joinKey) {
                    $joinList = $selectParam[$joinKey] ?? null;

                    if ($joinList === null) {
                        continue;
                    }

                    if (!is_array($joinList)) {
                        return true;
                    }

                    if ($joinList !== []) {
                        $localKnownAliases = $this->collectRawJoinAliases($joinList, $localKnownAliases);
                    }
                }

                foreach (['joins', 'leftJoins'] as $joinKey) {
                    $joinList = $selectParam[$joinKey] ?? null;

                    if (!is_array($joinList)) {
                        continue;
                    }

                    foreach ($joinList as $joinItem) {
                        if (!is_string($joinItem) && !is_array($joinItem)) {
                            return true;
                        }

                        if (!is_array($joinItem)) {
                            continue;
                        }

                        $joinTarget = $joinItem[0] ?? null;

                        if ($joinTarget instanceof Select) {
                            if (
                                $this->subQueryRequiresOuterImplicitJoin(
                                    $joinTarget->getRaw(),
                                    $outerEntityDefs,
                                    $localKnownAliases,
                                    $depth + 1
                                )
                            ) {
                                return true;
                            }
                        } else if (!is_string($joinTarget)) {
                            return true;
                        }

                        if (isset($joinItem[2])) {
                            $joinCond = $joinItem[2] instanceof WhereItem ? $joinItem[2]->getRaw() : $joinItem[2];

                            if (
                                !is_array($joinCond) ||
                                $this->subQueryWhereRequiresOuterImplicitJoin(
                                    $joinCond,
                                    $outerEntityDefs,
                                    $localKnownAliases,
                                    $depth + 1,
                                    $subEntityDefs,
                                    $subEntityDefs->getName(),
                                    false
                                )
                            ) {
                                return true;
                            }
                        }
                    }
                }
            }

            $selectSql = $selectParam['sql'] ?? null;

            if ($selectSql !== null) {
                if (!is_string($selectSql)) {
                    return true;
                }

                if (
                    $selectSql !== '' &&
                    $this->subQueryExpressionRequiresOuterImplicitJoin(
                        $selectSql,
                        $outerEntityDefs,
                        $localKnownAliases,
                        $subEntityDefs,
                        $visitedAttributes,
                        $depth + 1,
                        $allowSelectParamJoins
                    )
                ) {
                    return true;
                }
            }

            $selectExpr = $selectParam['select'] ?? null;

            if ($selectExpr !== null) {
                if (!is_string($selectExpr)) {
                    return true;
                }

                if (
                    $selectExpr !== '' &&
                    $this->subQueryExpressionRequiresOuterImplicitJoin(
                        $selectExpr,
                        $outerEntityDefs,
                        $localKnownAliases,
                        $subEntityDefs,
                        $visitedAttributes,
                        $depth + 1,
                        $allowSelectParamJoins
                    )
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, true> $knownAliases
     * @param array<string, true> $visitedAttributes
     */
    private function expressionRequiresImplicitJoin(
        string $expr,
        ?EntityDefs $entityDefs,
        array $knownAliases,
        array $visitedAttributes = []
    ): bool {
        $trimmed = rtrim(trim($expr), ':');

        if ($entityDefs !== null && $entityDefs->hasAttribute($trimmed)) {
            return $this->attributeRequiresImplicitJoin($trimmed, $entityDefs, $knownAliases, $visitedAttributes);
        }

        if ($entityDefs !== null) {
            foreach ($this->stripSqlStringLiteralsVariants($trimmed) as $withoutLiterals) {
                $stripped = preg_replace('/\bVALUE:[a-zA-Z0-9_.]*/', '', $withoutLiterals) ?? $withoutLiterals;

                if (
                    preg_match_all(
                        '/(?<![a-zA-Z0-9_.])([a-zA-Z_][a-zA-Z0-9_]*+)(?!(?:\s*\(|:(?!:)))/',
                        $stripped,
                        $matches
                    )
                ) {
                    foreach ($matches[1] as $token) {
                        if (
                            $entityDefs->hasAttribute($token) &&
                            $this->attributeRequiresImplicitJoin($token, $entityDefs, $knownAliases, $visitedAttributes)
                        ) {
                            return true;
                        }
                    }
                }
            }
        }

        return $this->dotExpressionRequiresImplicitJoin($expr, $entityDefs, $knownAliases);
    }

    /**
     * @param array<string, true> $knownAliases
     * @param array<string, true> $visitedAttributes
     */
    private function attributeRequiresImplicitJoin(
        string $attribute,
        EntityDefs $entityDefs,
        array $knownAliases,
        array $visitedAttributes = []
    ): bool {
        if (isset($visitedAttributes[$attribute])) {
            return false;
        }

        $visitedAttributes[$attribute] = true;
        $attrDefs = $entityDefs->getAttribute($attribute);

        if ($this->getAttributeType($attrDefs) === Entity::FOREIGN) {
            $relation = $attrDefs->getParam('relation');

            return !is_string($relation) || !isset($knownAliases[$relation]);
        }

        $selectParam = $attrDefs->getParam('select');

        if (is_string($selectParam)) {
            return $this->expressionRequiresImplicitJoin(
                $selectParam,
                $entityDefs,
                $knownAliases,
                $visitedAttributes
            );
        }

        if (is_array($selectParam)) {
            // In BaseQueryComposer, an attribute's select['joins'] / select['leftJoins'] are ONLY
            // attached when the attribute is in SELECT (e.g. wildcard SELECT), NOT when SELECT is
            // narrowed to ['id']. If any declared select join alias is missing from $knownAliases,
            // narrowing SELECT would drop that join and break SQL compilation.
            foreach (['joins', 'leftJoins'] as $joinKey) {
                $joinList = $selectParam[$joinKey] ?? null;

                if ($joinList === null) {
                    continue;
                }

                if (!is_array($joinList)) {
                    return true;
                }

                if ($joinList === []) {
                    continue;
                }

                foreach ($joinList as $joinItem) {
                    $itemAliases = $this->collectRawJoinAliases([$joinItem], []);

                    if ($itemAliases === [] || array_diff_key($itemAliases, $knownAliases) !== []) {
                        return true;
                    }
                }
            }

            $selectSql = $selectParam['sql'] ?? null;

            if ($selectSql !== null) {
                if (!is_string($selectSql)) {
                    return true;
                }

                if (
                    $selectSql !== '' &&
                    $this->expressionRequiresImplicitJoin(
                        $selectSql,
                        $entityDefs,
                        $knownAliases,
                        $visitedAttributes
                    )
                ) {
                    return true;
                }
            }

            $selectExpr = $selectParam['select'] ?? null;

            if ($selectExpr !== null) {
                if (!is_string($selectExpr)) {
                    return true;
                }

                if (
                    $selectExpr !== '' &&
                    $this->expressionRequiresImplicitJoin(
                        $selectExpr,
                        $entityDefs,
                        $knownAliases,
                        $visitedAttributes
                    )
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, true> $knownAliases
     */
    private function aliasRequiresImplicitJoin(
        string $alias,
        ?EntityDefs $entityDefs,
        array $knownAliases
    ): bool {
        if (isset($knownAliases[$alias])) {
            return false;
        }

        return $entityDefs === null ||
            $this->isAutoJoinedRelation($entityDefs, $alias) ||
            $this->isSelectJoinAlias($entityDefs, $alias);
    }

    /**
     * @param array<string, true> $knownAliases
     */
    private function dotExpressionRequiresImplicitJoin(
        string $expr,
        ?EntityDefs $entityDefs,
        array $knownAliases
    ): bool {
        if (!str_contains($expr, '.')) {
            return false;
        }

        foreach ($this->stripSqlStringLiteralsVariants($expr) as $withoutLiterals) {
            if (preg_match_all('/(?:(?<![a-zA-Z0-9_])|[`"])([a-zA-Z_][a-zA-Z0-9_]*)[`"]?\./', $withoutLiterals, $matches)) {
                foreach ($matches[1] as $prefix) {
                    if ($this->aliasRequiresImplicitJoin($prefix, $entityDefs, $knownAliases)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Strip single-quoted SQL literals under both SQL-standard/PostgreSQL (''-only) and
     * MariaDB/MySQL (backslash-escape) quoting rules so neither dialect can hide an identifier.
     *
     * @return string[]
     */
    private function stripSqlStringLiteralsVariants(string $expr): array
    {
        if (!str_contains($expr, "'")) {
            return [$expr];
        }

        $standard = preg_replace("/'(?:''|[^'])*'/", '', $expr) ?? $expr;
        $backslash = preg_replace("/'(?:\\\\.|''|[^'\\\\])*'/", '', $expr) ?? $expr;

        if ($standard === $backslash) {
            return [$standard];
        }

        return [$standard, $backslash];
    }

    private function toDbTableName(string $entityType): string
    {
        return strtolower((string) preg_replace('/([A-Z])/', '_$1', lcfirst($entityType)));
    }

    private function isAutoJoinedRelation(EntityDefs $entityDefs, string $relation): bool
    {
        if (!$entityDefs->hasRelation($relation)) {
            return false;
        }

        $type = $entityDefs->getRelation($relation)->getParam('type');

        return $type === Entity::BELONGS_TO || $type === Entity::HAS_ONE;
    }

    private function isSelectJoinAlias(EntityDefs $entityDefs, string $alias): bool
    {
        foreach ($entityDefs->getAttributeList() as $attrDefs) {
            $selectParam = $attrDefs->getParam('select');

            if (!is_array($selectParam)) {
                continue;
            }

            foreach (['joins', 'leftJoins'] as $joinKey) {
                $joinList = $selectParam[$joinKey] ?? null;

                if (!is_array($joinList) || $joinList === []) {
                    continue;
                }

                $declaredAliases = $this->collectRawJoinAliases($joinList, []);

                if (isset($declaredAliases[$alias])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int|string, mixed> $joins
     * @param array<string, true> $aliases
     * @return array<string, true>
     */
    private function collectRawJoinAliases(array $joins, array $aliases): array
    {
        foreach ($joins as $joinItem) {
            if (is_string($joinItem)) {
                $aliases[$joinItem] = true;

                continue;
            }

            if (is_array($joinItem)) {
                $explicitAlias = $joinItem[1] ?? null;

                if (is_string($explicitAlias) && $explicitAlias !== '') {
                    $aliases[$explicitAlias] = true;
                } elseif (isset($joinItem[0]) && is_string($joinItem[0]) && $joinItem[0] !== '') {
                    $aliases[$joinItem[0]] = true;
                    $aliases[lcfirst($joinItem[0])] = true;
                }
            }
        }

        return $aliases;
    }

    /**
     * Determine whether a branch ID query can produce duplicate outer rows (via joins),
     * so DISTINCT is applied only when needed.
     */
    private function queryMayMultiplyRows(string $entityType, Select $baseQuery, WhereItem $branch): bool
    {
        $rawBase = $baseQuery->getRaw();

        if (
            $baseQuery->getJoins() !== [] ||
            !empty($rawBase['leftJoins']) ||
            !empty($rawBase['customJoin']) ||
            !empty($rawBase['fromQuery'])
        ) {
            return true;
        }

        $entityDefs = $this->tryGetEntityDefs($entityType);

        if ($entityDefs === null) {
            return true;
        }

        $baseWhere = $baseQuery->getWhere();

        if ($baseWhere !== null && $this->whereClauseMayMultiplyRows($baseWhere->getRaw(), $entityDefs)) {
            return true;
        }

        return $this->whereClauseMayMultiplyRows($branch->getRaw(), $entityDefs);
    }

    /**
     * @param array<string|int, mixed> $clause
     */
    private function whereClauseMayMultiplyRows(
        array $clause,
        EntityDefs $entityDefs,
        int $depth = 0,
        bool $hasBoundValue = false,
        mixed $boundValue = null
    ): bool {
        if ($depth > self::MAX_WHERE_INSPECTION_DEPTH) {
            return true;
        }

        foreach ($clause as $key => $value) {
            if (is_int($key)) {
                if ($value instanceof WhereItem) {
                    $value = $value->getRaw();
                }

                if (
                    !is_array($value) ||
                    $this->whereClauseMayMultiplyRows($value, $entityDefs, $depth + 1, $hasBoundValue, $boundValue)
                ) {
                    return true;
                }

                continue;
            }

            if ($key === 'AND' || $key === 'OR' || $key === 'NOT') {
                if ($value instanceof WhereItem) {
                    $value = $value->getRaw();
                }

                if (
                    !is_array($value) ||
                    $this->whereClauseMayMultiplyRows($value, $entityDefs, $depth + 1, $hasBoundValue, $boundValue)
                ) {
                    return true;
                }

                continue;
            }

            if ($key === 'EXISTS') {
                continue;
            }

            if ($value instanceof Expression) {
                return true;
            }

            [$expr, $opOrm] = $this->splitWhereKey($key);

            if (
                str_contains($expr, '.') ||
                str_contains($expr, ':') ||
                str_starts_with($expr, '#') ||
                !$entityDefs->hasAttribute($expr)
            ) {
                return true;
            }

            $attrDefs = $entityDefs->getAttribute($expr);

            if (
                $this->attributeConditionMayMultiplyRows(
                    $attrDefs,
                    $opOrm,
                    $value,
                    $entityDefs,
                    $depth,
                    $hasBoundValue,
                    $boundValue
                )
            ) {
                return true;
            }
        }

        return false;
    }

    private function attributeConditionMayMultiplyRows(
        AttributeDefs $attrDefs,
        string $opOrm,
        mixed $value,
        EntityDefs $entityDefs,
        int $depth,
        bool $hasBoundValue = false,
        mixed $boundValue = null
    ): bool {
        $customWhere = $attrDefs->getParam('where');

        if ($customWhere !== null && !is_array($customWhere)) {
            return true;
        }

        if (is_array($customWhere)) {
            $effectiveValue = ($hasBoundValue && $value === '{value}') ? $boundValue : $value;
            $operatorKey = $this->resolveWhereOperatorKey($opOrm, $effectiveValue, $this->getAttributeType($attrDefs));
            $whereDef = $customWhere[$operatorKey] ?? null;

            return $this->customWhereDefMayMultiplyRows($whereDef, $entityDefs, $depth, $effectiveValue);
        }

        return $attrDefs->isNotStorable() || $this->getAttributeType($attrDefs) === Entity::FOREIGN;
    }

    private function customWhereDefMayMultiplyRows(
        mixed $whereDef,
        EntityDefs $entityDefs,
        int $depth,
        mixed $boundValue = null
    ): bool {
        if (
            !is_array($whereDef) ||
            !empty($whereDef['joins']) ||
            !empty($whereDef['leftJoins']) ||
            !empty($whereDef['customJoin']) ||
            !empty($whereDef['sql']) ||
            !isset($whereDef['whereClause'])
        ) {
            return true;
        }

        $nestedWhere = $whereDef['whereClause'];

        if ($nestedWhere instanceof WhereItem) {
            $nestedWhere = $nestedWhere->getRaw();
        }

        if (!is_array($nestedWhere)) {
            return true;
        }

        return $this->whereClauseMayMultiplyRows($nestedWhere, $entityDefs, $depth + 1, true, $boundValue);
    }

    private function getAttributeType(AttributeDefs $attrDefs): ?string
    {
        $type = $attrDefs->getParam('type');

        return is_string($type) ? $type : null;
    }

    private function resolveWhereOperatorKey(string $opOrm, mixed $value, ?string $attributeType): string
    {
        $operator = match ($opOrm) {
            '!=' => '<>',
            '*' => 'LIKE',
            '!*' => 'NOT LIKE',
            '=s' => 'IN',
            '!=s' => 'NOT IN',
            default => $opOrm,
        };

        if (
            is_bool($value) &&
            ($operator === '=' || $operator === '<>') &&
            $attributeType === Entity::BOOL
        ) {
            if ($value) {
                return $operator === '=' ? '= TRUE' : '= FALSE';
            }

            return $operator === '=' ? '= FALSE' : '= TRUE';
        }

        if (is_array($value)) {
            if ($operator === '=') {
                return 'IN';
            }

            if ($operator === '<>') {
                return 'NOT IN';
            }
        }

        if ($value === null) {
            if ($operator === '=') {
                return 'IS NULL';
            }

            if ($operator === '<>') {
                return 'IS NOT NULL';
            }
        }

        return $operator;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitWhereKey(string $whereKey): array
    {
        if (preg_match('/^[a-z0-9]+$/i', $whereKey)) {
            return [$whereKey, '='];
        }

        foreach (self::COMPARISON_OPERATORS as $operator) {
            if (!str_ends_with($whereKey, $operator)) {
                continue;
            }

            return [trim(substr($whereKey, 0, -strlen($operator))), $operator];
        }

        return [$whereKey, '='];
    }

    private function tryGetEntityDefs(string $entityType): ?EntityDefs
    {
        return $this->entityManager->getDefs()->tryGetEntity($entityType);
    }

    /**
     * @return ?array<string|int, mixed>
     */
    private function extractTopLevelOr(WhereItem $where): ?array
    {
        if ($where instanceof OrGroup) {
            return $where->getRawValue();
        }

        $raw = $where->getRaw();

        if (count($raw) === 1 && array_key_exists('OR', $raw) && is_array($raw['OR'])) {
            return $raw['OR'];
        }

        return null;
    }

    /**
     * @param array<string|int, mixed> $clause
     */
    private function isNonEmptyWhereArray(array $clause): bool
    {
        if ($clause === []) {
            return false;
        }

        foreach ($clause as $key => $value) {
            $isGroupKey = is_int($key);

            if (!$isGroupKey) {
                $trimmedKey = trim($key);
                $isGroupKey = $trimmedKey === 'AND' || $trimmedKey === 'OR' || $trimmedKey === 'NOT';
            }

            if ($isGroupKey) {
                if ($value instanceof WhereItem) {
                    $value = $value->getRaw();
                }

                if (is_array($value)) {
                    if ($this->isNonEmptyWhereArray($value)) {
                        return true;
                    }

                    continue;
                }

                if (is_string($value)) {
                    if (trim($value) !== '') {
                        return true;
                    }

                    continue;
                }

                if ($value !== null) {
                    return true;
                }

                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * @param string[] $excludedIds
     */
    private function withExcludedIds(WhereItem $where, array $excludedIds): WhereItem
    {
        if ($excludedIds === []) {
            return $where;
        }

        $exclusion = count($excludedIds) === 1 ?
            Cond::notEqual(Cond::column(Attribute::ID), $excludedIds[0]) :
            Cond::notIn(Cond::column(Attribute::ID), $excludedIds);

        return Cond::and($where, $exclusion);
    }

    private function getWhere(Entity $entity): ?WhereItem
    {
        $entityType = $entity->getEntityType();

        if (!array_key_exists($entityType, $this->whereBuilderMap)) {
            $this->whereBuilderMap[$entityType] = $this->loadWhereBuilder($entityType);
        }

        $builder = $this->whereBuilderMap[$entityType];

        return $builder?->build($entity);
    }

    /**
     * @return ?WhereBuilder<Entity>
     */
    private function loadWhereBuilder(string $entityType): ?WhereBuilder
    {
        if (!$this->whereBuilderFactory->has($entityType)) {
            return null;
        }

        return $this->whereBuilderFactory->create($entityType);
    }
}
