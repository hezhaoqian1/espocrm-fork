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

namespace Espo\ORM\Mapper;

use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Entity;
use Espo\ORM\BaseEntity;
use Espo\ORM\Collection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\DeleteBuilder;
use Espo\ORM\Query\InsertBuilder;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Join\JoinType;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Part\Where\Exists;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Union;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;
use Espo\ORM\SthCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Metadata;
use Espo\ORM\Query\Select;
use Espo\ORM\Relation\RDBRelations;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use PDO;
use LogicException;
use RuntimeException;
use Throwable;
use WeakReference;

/**
 * Abstraction for DB. Mapping of Entity to DB. Supposed to be used only internally. Use repositories instead.
 *
 * @todo Use entityDefs. Don't use methods of BaseEntity.
 */
class BaseMapper implements RDBMapper
{
    private const string ATTR_ID = Attribute::ID;
    private const string ATTR_DELETED = Attribute::DELETED;
    private const string FUNC_COUNT = 'COUNT';

    private Helper $helper;

    public function __construct(
        private PDO $pdo,
        private EntityFactory $entityFactory,
        private CollectionFactory $collectionFactory,
        private Metadata $metadata,
        private QueryExecutor $queryExecutor,
        private ?TransactionManager $transactionManager = null,
        private ?RelationsMap $relationsMap = null,
    ) {
        $this->helper = new Helper($metadata);
    }

    /**
     * {@inheritdoc}
     */
    public function selectOne(Select $select): ?Entity
    {
        $entityType = $select->getFrom();

        if ($entityType === null) {
            throw new RuntimeException("No entity type.");
        }

        $select = $this->addFromAliasToSelectQuery($select);
        $entity = $this->entityFactory->create($entityType);

        $sth = $this->queryExecutor->execute($select);

        $row = $sth->fetch();

        if (!$row) {
            return null;
        }

        $this->populateEntityFromRow($entity, $row);
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * {@inheritdoc}
     * @return SthCollection<Entity>
     */
    public function select(Select $select): SthCollection
    {
        $select = $this->addFromAliasToSelectQuery($select);

        return $this->collectionFactory->createFromQuery($select);
    }

    /**
     * {@inheritdoc}
     */
    public function count(Select $select): int
    {
        return (int) $this->aggregate($select, self::FUNC_COUNT, Attribute::ID);
    }

    public function max(Select $select, string $attribute): int|float
    {
         $value =  $this->aggregate($select, 'MAX', $attribute);

         return $this->castToNumber($value);
    }

    public function min(Select $select, string $attribute): int|float
    {
        $value = $this->aggregate($select, 'MIN', $attribute);

        return $this->castToNumber($value);
    }

    public function sum(Select $select, string $attribute): int|float
    {
        $value = $this->aggregate($select, 'SUM', $attribute);

        return $this->castToNumber($value);
    }

    private function castToNumber(mixed $value): int|float
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return 0;
        }

        if (str_contains($value, '.')) {
            return (float) $value;
        }

        return (int) $value;
    }

    private function addFromAliasToSelectQuery(Select $select): Select
    {
        if ($select->getFromAlias() || !$select->getFrom()) {
            return $select;
        }

        return SelectBuilder::create()
            ->clone($select)
            ->from($select->getFrom(), lcfirst($select->getFrom()))
            ->build();
    }

    /**
     * Select entities from DB by aт SQL query.
     *
     * @return SthCollection<Entity>
     */
    public function selectBySql(string $entityType, string $sql): SthCollection
    {
        return $this->collectionFactory->createFromSql($entityType, $sql);
    }

    private function aggregate(Select $select, string $aggregation, string $aggregationBy): mixed
    {
        $entityType = $select->getFrom();

        if ($entityType === null) {
            throw new RuntimeException("No entity type.");
        }

        $entity = $this->entityFactory->create($entityType);

        if (!$aggregation || !$entity->hasAttribute($aggregationBy)) {
            throw new RuntimeException();
        }

        $select = $this->addFromAliasToSelectQuery($select);
        $selectAggregation = $this->convertSelectQueryToAggregation($select, $aggregation, $aggregationBy, $entity);

        $sth = $this->queryExecutor->execute($selectAggregation);
        $row = $sth->fetch();

        if (!$row) {
            return null;
        }

        return $row['value'] ?? null;
    }

    private function convertSelectQueryToAggregation(
        Select $select,
        string $aggregation,
        string $aggregationBy = Attribute::ID,
        ?Entity $entity = null,
    ): Select {

        $expression = "$aggregation:($aggregationBy)";

        $raw = $select->getRaw();

        unset($raw['select']);
        unset($raw['orderBy']);
        unset($raw['order']);
        unset($raw['offset']);
        unset($raw['limit']);
        unset($raw['distinct']);
        unset($raw['forShare']);
        unset($raw['forUpdate']);

        if ($aggregation === self::FUNC_COUNT && $aggregationBy === Attribute::ID) {
            $entityType = $select->getFrom();

            if ($entity === null && $entityType !== null) {
                $entity = $this->entityFactory->create($entityType);
            }

            if ($entity !== null) {
                $groupBy = $raw['groupBy'] ?? [];

                if (is_array($groupBy)) {
                    $raw = $this->stripUnusedLeftJoinsForCount(
                        $entity,
                        $raw,
                        $select->isDistinct(),
                        $groupBy,
                    );
                }
            }
        }

        $selectAggregation = SelectBuilder::create()
            ->clone(Select::fromRaw($raw))
            ->select($expression, 'value')
            ->build();

        $wrap = $aggregation === self::FUNC_COUNT && (
            $select->isDistinct() || $select->getGroup()
        );

        if (!$wrap) {
            return $selectAggregation;
        }

        $expression = "$aggregation:(asq.$aggregationBy)";

        $subQueryBuilder = SelectBuilder::create()
            ->clone($selectAggregation)
            ->select([])
            ->select(Attribute::ID);

        if ($select->isDistinct()) {
            $subQueryBuilder->distinct();
        }

        return SelectBuilder::create()
            ->select($expression, 'value')
            ->fromQuery($subQueryBuilder->build(), 'asq')
            ->build();
    }

    /**
     * Strip explicit LEFT JOINs that cannot affect COUNT(*) results.
     * Fails closed (returns $raw unchanged) on any ambiguity.
     *
     * @param array<string, mixed> $raw
     * @param array<int, mixed> $groupBy
     * @return array<string, mixed>
     */
    private function stripUnusedLeftJoinsForCount(
        Entity $entity,
        array $raw,
        bool $isDistinct,
        array $groupBy,
    ): array {

        if (
            !empty($raw['fromQuery']) ||
            !empty($raw['customWhere']) ||
            !empty($raw['customHaving']) ||
            !empty($raw['customJoin']) ||
            !empty($raw['with']) ||
            !empty($raw['withRecursive']) ||
            !empty($raw['additionalSelectColumns']) ||
            !empty($raw['extraAdditionalSelect'])
        ) {
            return $raw;
        }

        $joins = $raw['joins'] ?? [];
        $leftJoins = $raw['leftJoins'] ?? [];

        if (!is_array($joins) || !is_array($leftJoins)) {
            return $raw;
        }

        if ($joins === [] && $leftJoins === []) {
            return $raw;
        }

        $joinConditions = $raw['joinConditions'] ?? [];

        if (!is_array($joinConditions)) {
            return $raw;
        }

        $havingClause = $raw['havingClause'] ?? [];
        $allowAnyLeftJoin = $isDistinct && $groupBy === [] && empty($havingClause);

        /**
         * @var list<array{
         *   source: 'joins'|'leftJoins',
         *   item: mixed,
         *   target: string|Select,
         *   alias: string,
         *   providedAliases: list<string>,
         *   joinConditionKeys: list<string>,
         *   conditions: list<array{condition: mixed, isRelationCondition: bool}>,
         *   kept: bool,
         * }> $entries
         */
        $entries = [];
        /** @var array<string, true> $seenAliases */
        $seenAliases = [];
        /** @var array<string, true> $matchedJoinConditionKeys */
        $matchedJoinConditionKeys = [];
        /** @var array<string, array{target: ?string, isTable: bool}> $aliasTargetMap */
        $aliasTargetMap = [];
        $hasEligible = false;

        foreach (['joins' => false, 'leftJoins' => true] as $source => $isLegacyLeft) {
            $sourceList = $source === 'joins' ? $joins : $leftJoins;

            foreach ($sourceList as $item) {
                $itemConditions = null;
                $itemParams = [];
                $isLeft = $isLegacyLeft;

                if (is_string($item)) {
                    $target = $item;
                    $alias = $item;
                } elseif (is_array($item) && array_key_exists(0, $item)) {
                    $target = $item[0];

                    if (!is_string($target) && !$target instanceof Select) {
                        return $raw;
                    }

                    $alias = (count($item) > 1 && $item[1] !== null) ?
                        $item[1] :
                        (is_string($target) ? $target : null);

                    if (count($item) > 2) {
                        $itemConditions = $item[2];
                    }

                    if (count($item) > 3 && $item[3] !== null) {
                        if (!is_array($item[3])) {
                            return $raw;
                        }

                        $itemParams = $item[3];
                    }

                    if (($itemParams['type'] ?? null) === JoinType::left) {
                        $isLeft = true;
                    }
                } else {
                    return $raw;
                }

                $rawAlias = is_string($alias) ? $alias : null;

                if ($alias === '' && is_string($target) && $entity->hasRelation($target)) {
                    $alias = $target;
                }

                if (!is_string($alias) || $alias === '') {
                    return $raw;
                }

                if (
                    $itemConditions !== null &&
                    !is_array($itemConditions) &&
                    !$itemConditions instanceof WhereItem
                ) {
                    return $raw;
                }

                $isLateral = !empty($itemParams['isLateral']);
                $isOnlyMiddle = !empty($itemParams['onlyMiddle']);

                $providedAliases = [$alias];
                $sanitizedAlias = $this->sanitizeJoinAlias($alias);

                if ($sanitizedAlias === '') {
                    return $raw;
                }

                if ($sanitizedAlias !== $alias) {
                    $providedAliases[] = $sanitizedAlias;
                }

                $entryAliases = $providedAliases;
                $midAlias = null;
                $sanitizedMidAlias = '';

                if (
                    is_string($target) &&
                    $entity->hasRelation($target) &&
                    $entity->getRelationType($target) === Entity::MANY_MANY &&
                    !$isOnlyMiddle
                ) {
                    $midAlias = $alias . 'Middle';
                    $providedAliases[] = $midAlias;
                    $sanitizedMidAlias = $this->sanitizeJoinAlias($midAlias);

                    if ($sanitizedMidAlias !== '' && $sanitizedMidAlias !== $midAlias) {
                        $providedAliases[] = $sanitizedMidAlias;
                    }
                }

                $providedAliases = array_values(array_unique($providedAliases));

                foreach ($providedAliases as $providedAlias) {
                    if (isset($seenAliases[$providedAlias])) {
                        return $raw;
                    }

                    $seenAliases[$providedAlias] = true;
                }

                if ($target instanceof Select) {
                    foreach ($entryAliases as $entryAlias) {
                        $aliasTargetMap[$entryAlias] = ['target' => null, 'isTable' => false];
                    }
                } elseif ($entity->hasRelation($target)) {
                    if ($entity->getRelationType($target) === Entity::MANY_MANY) {
                        $midEntity = $this->getRelationParam($entity, $target, RelationParam::RELATION_NAME);
                        $midMapEntry = [
                            'target' => is_string($midEntity) && $midEntity !== '' ? $midEntity : null,
                            'isTable' => true,
                        ];

                        if ($isOnlyMiddle) {
                            foreach ($entryAliases as $entryAlias) {
                                $aliasTargetMap[$entryAlias] = $midMapEntry;
                            }
                        } else {
                            foreach ($entryAliases as $entryAlias) {
                                $aliasTargetMap[$entryAlias] = ['target' => $target, 'isTable' => false];
                            }

                            if ($midAlias !== null) {
                                $aliasTargetMap[$midAlias] = $midMapEntry;

                                if ($sanitizedMidAlias !== '' && $sanitizedMidAlias !== $midAlias) {
                                    $aliasTargetMap[$sanitizedMidAlias] = $midMapEntry;
                                }
                            }
                        }
                    } else {
                        foreach ($entryAliases as $entryAlias) {
                            $aliasTargetMap[$entryAlias] = ['target' => $target, 'isTable' => false];
                        }
                    }
                } else {
                    foreach ($entryAliases as $entryAlias) {
                        $aliasTargetMap[$entryAlias] = ['target' => $target, 'isTable' => true];
                    }
                }

                $eligible = $isLeft &&
                    is_string($target) &&
                    !$isLateral &&
                    !$isOnlyMiddle &&
                    (
                        $allowAnyLeftJoin ||
                        $this->isCardinalitySafeBelongsToRelation($entity, $target)
                    );

                if ($eligible) {
                    $hasEligible = true;
                }

                /** @var list<array{condition: mixed, isRelationCondition: bool}> $condBlocks */
                $condBlocks = [];

                if ($itemConditions !== null && $itemConditions !== []) {
                    $condBlocks[] = ['condition' => $itemConditions, 'isRelationCondition' => false];
                }

                $joinConditionKeys = $providedAliases;

                if ($rawAlias !== null && !in_array($rawAlias, $joinConditionKeys, true)) {
                    array_unshift($joinConditionKeys, $rawAlias);
                }

                foreach ($joinConditionKeys as $condKey) {
                    if (!array_key_exists($condKey, $joinConditions)) {
                        continue;
                    }

                    $matchedJoinConditionKeys[$condKey] = true;

                    if (!empty($joinConditions[$condKey])) {
                        $condBlocks[] = ['condition' => $joinConditions[$condKey], 'isRelationCondition' => false];
                    }
                }

                if (is_string($target) && $entity->hasRelation($target)) {
                    $relConditions = $this->getRelationParam($entity, $target, RelationParam::CONDITIONS);

                    if (!empty($relConditions)) {
                        $condBlocks[] = ['condition' => $relConditions, 'isRelationCondition' => true];
                    }
                }

                $entries[] = [
                    'source' => $source,
                    'item' => $item,
                    'target' => $target,
                    'alias' => $alias,
                    'providedAliases' => $providedAliases,
                    'joinConditionKeys' => $joinConditionKeys,
                    'conditions' => $condBlocks,
                    'kept' => !$eligible,
                ];
            }
        }

        if (!$hasEligible) {
            return $raw;
        }

        /** @var array<string, true> $referencedAliases */
        $referencedAliases = [];

        foreach ($joinConditions as $condKey => $condValue) {
            if (isset($matchedJoinConditionKeys[$condKey]) || empty($condValue)) {
                continue;
            }

            if (
                !$this->collectReferencedAliasesFromWhere(
                    $entity,
                    $condValue,
                    $referencedAliases,
                    aliasTargetMap: $aliasTargetMap,
                )
            ) {
                return $raw;
            }
        }

        if (
            !$this->collectReferencedAliasesFromWhere(
                $entity,
                $raw['whereClause'] ?? [],
                $referencedAliases,
                aliasTargetMap: $aliasTargetMap,
            ) ||
            !$this->collectReferencedAliasesFromWhere(
                $entity,
                $havingClause,
                $referencedAliases,
                aliasTargetMap: $aliasTargetMap,
            ) ||
            !$this->collectReferencedAliasesFromGroupBy(
                $entity,
                $groupBy,
                $referencedAliases,
                $aliasTargetMap,
            )
        ) {
            return $raw;
        }

        /** @var array<int, true> $scannedEntries */
        $scannedEntries = [];

        $changed = true;

        while ($changed) {
            $changed = false;

            foreach ($entries as &$entry) {
                if ($entry['kept']) {
                    continue;
                }

                foreach ($entry['providedAliases'] as $providedAlias) {
                    if (isset($referencedAliases[$providedAlias])) {
                        $entry['kept'] = true;
                        $changed = true;

                        break;
                    }
                }
            }
            unset($entry);

            foreach ($entries as $idx => $entry) {
                if (!$entry['kept'] || isset($scannedEntries[$idx])) {
                    continue;
                }

                $scannedEntries[$idx] = true;
                $beforeCount = count($referencedAliases);

                if ($entry['target'] instanceof Select) {
                    if (
                        !$this->collectReferencedAliasesFromNestedSelect(
                            $entry['target']->getRaw(),
                            $referencedAliases,
                        )
                    ) {
                        return $raw;
                    }
                }

                foreach ($entry['conditions'] as $condBlock) {
                    if (
                        !$this->collectReferencedAliasesFromWhere(
                            $entity,
                            $condBlock['condition'],
                            $referencedAliases,
                            isJoinCondition: $condBlock['isRelationCondition'],
                            aliasTargetMap: $aliasTargetMap,
                        )
                    ) {
                        return $raw;
                    }
                }

                if (count($referencedAliases) > $beforeCount) {
                    $changed = true;
                }
            }
        }

        $anyDropped = false;

        foreach ($entries as $entry) {
            if (!$entry['kept']) {
                $anyDropped = true;

                break;
            }
        }

        if (!$anyDropped) {
            return $raw;
        }

        $keptJoins = [];
        $keptLeftJoins = [];
        /** @var array<string, true> $keptJoinConditionKeys */
        $keptJoinConditionKeys = [];
        /** @var list<string> $droppedJoinConditionKeys */
        $droppedJoinConditionKeys = [];

        foreach ($entries as $entry) {
            if ($entry['kept']) {
                foreach ($entry['joinConditionKeys'] as $condKey) {
                    $keptJoinConditionKeys[$condKey] = true;
                }

                if ($entry['source'] === 'joins') {
                    $keptJoins[] = $entry['item'];
                } else {
                    $keptLeftJoins[] = $entry['item'];
                }

                continue;
            }

            foreach ($entry['joinConditionKeys'] as $condKey) {
                $droppedJoinConditionKeys[] = $condKey;
            }
        }

        if (array_key_exists('joins', $raw)) {
            if ($keptJoins === []) {
                unset($raw['joins']);
            } else {
                $raw['joins'] = $keptJoins;
            }
        }

        if (array_key_exists('leftJoins', $raw)) {
            if ($keptLeftJoins === []) {
                unset($raw['leftJoins']);
            } else {
                $raw['leftJoins'] = $keptLeftJoins;
            }
        }

        if ($joinConditions !== []) {
            foreach ($droppedJoinConditionKeys as $droppedKey) {
                if (!isset($keptJoinConditionKeys[$droppedKey])) {
                    unset($joinConditions[$droppedKey]);
                }
            }

            if ($joinConditions === []) {
                unset($raw['joinConditions']);
            } else {
                $raw['joinConditions'] = $joinConditions;
            }
        }

        return $raw;
    }

    private function isCardinalitySafeBelongsToRelation(Entity $entity, string $target): bool
    {
        if (
            !$entity->hasRelation($target) ||
            $entity->getRelationType($target) !== Entity::BELONGS_TO
        ) {
            return false;
        }

        $entityDefs = $this->metadata->getDefs()->tryGetEntity($entity->getEntityType());

        if ($entityDefs === null || !$entityDefs->hasRelation($target)) {
            return false;
        }

        $keySet = $this->helper->getRelationKeys($entity, $target);

        return $keySet['foreignKey'] === Attribute::ID;
    }

    /**
     * @param array<string, true> $referencedAliases
     * @param array<string, array{target: ?string, isTable: bool}> $aliasTargetMap
     * @param array<string, true> $visitedAttributes
     */
    private function collectReferencedAliasesFromWhere(
        ?Entity $entity,
        mixed $node,
        array &$referencedAliases,
        bool $isJoinCondition = false,
        bool $noCustomWhere = false,
        array $aliasTargetMap = [],
        array $visitedAttributes = [],
    ): bool {

        if ($node === null || $node === []) {
            return true;
        }

        if ($node instanceof Expression) {
            return $this->collectReferencedAliasesFromExpression(
                $entity,
                $node->getValue(),
                $referencedAliases,
                $visitedAttributes,
                $aliasTargetMap,
            );
        }

        if ($node instanceof Exists) {
            return $this->collectReferencedAliasesFromNestedSelect(
                $node->getRawValue()->getRaw(),
                $referencedAliases,
            );
        }

        if ($node instanceof WhereItem) {
            return $this->collectReferencedAliasesFromWhere(
                $entity,
                $node->getRaw(),
                $referencedAliases,
                $isJoinCondition,
                $noCustomWhere,
                $aliasTargetMap,
                $visitedAttributes,
            );
        }

        if (!is_array($node)) {
            return false;
        }

        foreach ($node as $leftKey => $right) {
            if (is_int($leftKey) && is_string($right)) {
                if (
                    !$this->collectReferencedAliasesFromExpression(
                        $entity,
                        $right,
                        $referencedAliases,
                        $visitedAttributes,
                        $aliasTargetMap,
                    )
                ) {
                    return false;
                }

                continue;
            }

            $trimmedKey = is_int($leftKey) ? null : trim($leftKey);

            if ($trimmedKey === null || $trimmedKey === 'AND' || $trimmedKey === 'OR' || $trimmedKey === 'NOT') {
                if ($right === null || $right === []) {
                    continue;
                }

                if (!is_array($right) && !$right instanceof WhereItem) {
                    return false;
                }

                if (
                    !$this->collectReferencedAliasesFromWhere(
                        $entity,
                        $right,
                        $referencedAliases,
                        $isJoinCondition,
                        $noCustomWhere,
                        $aliasTargetMap,
                        $visitedAttributes,
                    )
                ) {
                    return false;
                }

                continue;
            }

            if ($trimmedKey === 'EXISTS') {
                if ($right instanceof Select) {
                    if (!$this->collectReferencedAliasesFromNestedSelect($right->getRaw(), $referencedAliases)) {
                        return false;
                    }

                    continue;
                }

                if (is_array($right)) {
                    if (!$this->collectReferencedAliasesFromNestedSelect($right, $referencedAliases)) {
                        return false;
                    }

                    continue;
                }

                return false;
            }

            $left = $trimmedKey;
            $isNotValue = false;

            if (str_ends_with($left, ':')) {
                $left = trim(substr($left, 0, -1));
                $isNotValue = true;
            }

            [$leftExpr, $operatorOrm] = QueryComposerUtil::splitWhereKey($left);

            if (QueryComposerUtil::isComplexExpression($leftExpr)) {
                if (
                    !$this->collectReferencedAliasesFromExpression(
                        $entity,
                        $leftExpr,
                        $referencedAliases,
                        $visitedAttributes,
                        $aliasTargetMap,
                    )
                ) {
                    return false;
                }
            } elseif (!$isJoinCondition && $entity !== null) {
                if (
                    !$this->collectReferencedAliasesFromEntityAttribute(
                        $entity,
                        $leftExpr,
                        $operatorOrm,
                        $right,
                        $referencedAliases,
                        $noCustomWhere,
                        $aliasTargetMap,
                        $visitedAttributes,
                    )
                ) {
                    return false;
                }
            }

            if ($operatorOrm === '=s' || $operatorOrm === '!=s') {
                if ($right instanceof Select) {
                    if (!$this->collectReferencedAliasesFromNestedSelect($right->getRaw(), $referencedAliases)) {
                        return false;
                    }

                    continue;
                }

                if (is_array($right)) {
                    $subParams = !empty($right['selectParams']) ? $right['selectParams'] : $right;

                    if (
                        !is_array($subParams) ||
                        !$this->collectReferencedAliasesFromNestedSelect($subParams, $referencedAliases)
                    ) {
                        return false;
                    }

                    continue;
                }

                return false;
            }

            if ($right instanceof Select) {
                if (!$this->collectReferencedAliasesFromNestedSelect($right->getRaw(), $referencedAliases)) {
                    return false;
                }

                continue;
            }

            if ($right instanceof Expression) {
                if (
                    !$this->collectReferencedAliasesFromExpression(
                        $entity,
                        $right->getValue(),
                        $referencedAliases,
                        $visitedAttributes,
                        $aliasTargetMap,
                    )
                ) {
                    return false;
                }

                continue;
            }

            if (is_array($right)) {
                foreach ($right as $item) {
                    if ($isNotValue) {
                        if ($item instanceof Expression) {
                            $item = $item->getValue();
                        }

                        if (
                            !is_string($item) ||
                            !$this->collectReferencedAliasesFromExpression(
                                $entity,
                                $item,
                                $referencedAliases,
                                $visitedAttributes,
                                $aliasTargetMap,
                            )
                        ) {
                            return false;
                        }

                        continue;
                    }

                    if ($item !== null && !is_scalar($item)) {
                        return false;
                    }
                }

                continue;
            }

            if ($isNotValue) {
                if ($right === null) {
                    continue;
                }

                if (is_string($right)) {
                    if (
                        !$this->collectReferencedAliasesFromExpression(
                            $entity,
                            $right,
                            $referencedAliases,
                            $visitedAttributes,
                            $aliasTargetMap,
                        )
                    ) {
                        return false;
                    }

                    continue;
                }

                return false;
            }

            if ($right !== null && !is_scalar($right)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $referencedAliases
     * @param array<string, array{target: ?string, isTable: bool}> $aliasTargetMap
     * @param array<string, true> $visitedAttributes
     */
    private function collectReferencedAliasesFromEntityAttribute(
        Entity $entity,
        string $attribute,
        string $operatorOrm,
        mixed $value,
        array &$referencedAliases,
        bool $noCustomWhere,
        array $aliasTargetMap = [],
        array $visitedAttributes = [],
    ): bool {

        if (!$entity->hasAttribute($attribute)) {
            return true;
        }

        if (
            !$this->collectReferencedAliasesFromAttributeRelation(
                $entity,
                $attribute,
                $referencedAliases,
                $aliasTargetMap,
                $visitedAttributes,
            )
        ) {
            return false;
        }

        if (!$noCustomWhere) {
            $whereParam = $this->getAttributeParam($entity, $attribute, 'where');

            if ($whereParam !== null) {
                if (!is_array($whereParam)) {
                    return false;
                }

                if ($whereParam !== []) {
                    $operatorKey = $this->resolveWhereOperatorKey(
                        $operatorOrm,
                        $value,
                        $entity->getAttributeType($attribute),
                    );

                    if (!isset($whereParam[$operatorKey])) {
                        return false;
                    }

                    $whereVisitKey = '@where:' . $attribute;

                    if (isset($visitedAttributes[$whereVisitKey])) {
                        return true;
                    }

                    $whereDefs = $whereParam[$operatorKey];

                    if (!is_array($whereDefs)) {
                        return false;
                    }

                    if (!empty($whereDefs['sql']) || !empty($whereDefs['customJoin'])) {
                        return false;
                    }

                    $nextVisited = $visitedAttributes;
                    $nextVisited[$whereVisitKey] = true;
                    $localAliasTargetMap = $aliasTargetMap;

                    if (
                        !$this->collectReferencedAliasesFromCustomDefs(
                            $entity,
                            $whereDefs,
                            $referencedAliases,
                            $localAliasTargetMap,
                            visitedAttributes: $nextVisited,
                        )
                    ) {
                        return false;
                    }

                    if (!empty($whereDefs['whereClause'])) {
                        if (
                            !$this->collectReferencedAliasesFromWhere(
                                $entity,
                                $whereDefs['whereClause'],
                                $referencedAliases,
                                noCustomWhere: true,
                                aliasTargetMap: $localAliasTargetMap,
                                visitedAttributes: $nextVisited,
                            )
                        ) {
                            return false;
                        }
                    }

                    return true;
                }
            }
        }

        return $this->collectReferencedAliasesFromAttributeSelect(
            $entity,
            $attribute,
            $referencedAliases,
            $visitedAttributes,
            $aliasTargetMap,
        );
    }

    /**
     * @param array<string, true> $referencedAliases
     * @param array<string, true> $visitedAttributes
     * @param array<string, array{target: ?string, isTable: bool}> $aliasTargetMap
     */
    private function collectReferencedAliasesFromAttributeSelect(
        Entity $entity,
        string $attribute,
        array &$referencedAliases,
        array $visitedAttributes = [],
        array $aliasTargetMap = [],
    ): bool {

        if (isset($visitedAttributes[$attribute])) {
            return true;
        }

        $selectParam = $this->getAttributeParam($entity, $attribute, 'select');

        if ($selectParam === null) {
            return true;
        }

        if (!is_array($selectParam) || !empty($selectParam['sql']) || !empty($selectParam['customJoin'])) {
            return false;
        }

        $nextVisited = $visitedAttributes;
        $nextVisited[$attribute] = true;
        $localAliasTargetMap = $aliasTargetMap;

        if (
            !$this->collectReferencedAliasesFromCustomDefs(
                $entity,
                $selectParam,
                $referencedAliases,
                $localAliasTargetMap,
                visitedAttributes: $nextVisited,
            )
        ) {
            return false;
        }

        if (!empty($selectParam['select'])) {
            if (!is_string($selectParam['select'])) {
                return false;
            }

            if (
                !$this->collectReferencedAliasesFromExpression(
                    $entity,
                    $selectParam['select'],
                    $referencedAliases,
                    $nextVisited,
                    $localAliasTargetMap,
                )
            ) {
                return false;
            }
        }

        return true;
    }

    private function resolveWhereOperatorKey(string $operatorOrm, mixed $value, ?string $attributeType): string
    {
        $operator = match ($operatorOrm) {
            '!=' => '<>',
            '=s' => 'IN',
            '!=s' => 'NOT IN',
            '*' => 'LIKE',
            '!*' => 'NOT LIKE',
            '>=any' => '>= ANY',
            '<=any' => '<= ANY',
            '>any' => '> ANY',
            '<any' => '< ANY',
            '!=any' => '<> ANY',
            '=any' => '= ANY',
            '>=all' => '>= ALL',
            '<=all' => '<= ALL',
            '>all' => '> ALL',
            '<all' => '< ALL',
            '!=all' => '<> ALL',
            '=all' => '= ALL',
            default => $operatorOrm,
        };

        $operatorKey = $operator;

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
        } elseif ($value === null) {
            if ($operator === '=') {
                return 'IS NULL';
            }

            if ($operator === '<>') {
                return 'IS NOT NULL';
            }
        }

        return $operatorKey;
    }

    /**
     * @param array<string, true> $referencedAliases
     * @param array<string, true> $visitedAttributes
     * @param array<string, array{target: ?string, isTable: bool}> $aliasTargetMap
     */
    private function collectReferencedAliasesFromExpression(
        ?Entity $entity,
        string $expression,
        array &$referencedAliases,
        array $visitedAttributes = [],
        array $aliasTargetMap = [],
        bool $resolveRootAttributes = true,
    ): bool {

        $expression = trim($expression);

        if ($expression === '') {
            return true;
        }

        $attributes = $this->extractExpressionTokens($expression);

        foreach ($attributes as $attr) {
            $attr = trim($attr);

            if ($attr === '') {
                continue;
            }

            $isRawAlias = str_contains($attr, '#');
            $normalizedAttr = str_replace('#', '', $attr);

            if (str_contains($normalizedAttr, '.')) {
                [$alias, $col] = explode('.', $normalizedAttr, 2);

                $this->addReferencedAlias($alias, $referencedAliases);

                if (
                    !$isRawAlias &&
                    $entity !== null &&
                    $col !== '' &&
                    !$this->collectReferencedAliasesFromSelectForeign(
                        $entity,
                        $alias,
                        $col,
                        $referencedAliases,
                        $aliasTargetMap,
                        $visitedAttributes,
                    )
                ) {
                    return false;
                }

                continue;
            }

            if ($isRawAlias) {
                continue;
            }

            if (!$resolveRootAttributes || $entity === null || !$entity->hasAttribute($attr)) {
                continue;
            }

            if (
                !$this->collectReferencedAliasesFromAttributeRelation(
                    $entity,
                    $attr,
                    $referencedAliases,
                    $aliasTargetMap,
                    $visitedAttributes,
                )
            ) {
                return false;
            }

            if (
                !$this->collectReferencedAliasesFromAttributeSelect(
                    $entity,
                    $attr,
                    $referencedAliases,
                    $visitedAttributes,
                    $aliasTargetMap,
                )
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string[] $list
     * @return string[]
     */
    private function extractExpressionTokens(string $expression, array &$list = []): array
    {
        $expression = trim($expression);

        if (
            $expression === '' ||
            QueryComposerUtil::isArgumentString($expression) ||
            QueryComposerUtil::isArgumentNumeric($expression) ||
            QueryComposerUtil::isArgumentBoolOrNull($expression)
        ) {
            return $list;
        }

        if (str_starts_with($expression, 'LIST:') && substr_count($expression, ':') >= 2) {
            $expression = trim(explode(':', $expression, 3)[1]);
        }

        $delimiterPosition = strpos($expression, ':');

        if ($delimiterPosition === false || $delimiterPosition === 0) {
            if (
                $expression !== '' &&
                !QueryComposerUtil::isArgumentString($expression) &&
                !QueryComposerUtil::isArgumentNumeric($expression) &&
                !QueryComposerUtil::isArgumentBoolOrNull($expression)
            ) {
                $list[] = $expression;
            }

            return $list;
        }

        $arguments = trim(substr($expression, $delimiterPosition + 1));

        if (str_starts_with($arguments, '(') && str_ends_with($arguments, ')')) {
            $arguments = substr($arguments, 1, -1);
        }

        foreach (QueryComposerUtil::parseArgumentListFromFunctionContent($arguments) as $argument) {
            $this->extractExpressionTokens($argument, $list);
        }

        return $list;
    }

    /**
     * @param array<string, true> $referencedAliases
     * @param array<string, array{target: ?string, isTable: bool}> $aliasTargetMap
     * @param array<string, true> $visitedAttributes
     */
    private function collectReferencedAliasesFromAttributeRelation(
        Entity $entity,
        string $attribute,
        array &$referencedAliases,
        array $aliasTargetMap = [],
        array $visitedAttributes = [],
    ): bool {
        $relation = $this->getAttributeParam($entity, $attribute, AttributeParam::RELATION);

        if (!is_string($relation) || $relation === '') {
            return true;
        }

        $this->addReferencedAlias($relation, $referencedAliases);

        $foreign = $this->getAttributeParam($entity, $attribute, AttributeParam::FOREIGN);

        if (is_string($foreign)) {
            return $this->collectReferencedAliasesFromSelectForeign(
                $entity,
                $relation,
                $foreign,
                $referencedAliases,
                $aliasTargetMap,
                $visitedAttributes,
            );
        }

        if (is_array($foreign)) {
            foreach ($foreign as $foreignItem) {
                if (!is_string($foreignItem)) {
                    return false;
                }

                if (
                    trim($foreignItem) !== '' &&
                    !$this->collectReferencedAliasesFromSelectForeign(
                        $entity,
                        $relation,
                        $foreignItem,
                        $referencedAliases,
                        $aliasTargetMap,
                        $visitedAttributes,
                    )
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $defs
     * @param array<string, true> $referencedAliases
     * @param array<string, array{target: ?string, isTable: bool}> $aliasTargetMap
     * @param array<string, true> $visitedAttributes
     */
    private function collectReferencedAliasesFromCustomDefs(
        Entity $entity,
        array $defs,
        array &$referencedAliases,
        array &$aliasTargetMap,
        ?string $aliasReplacement = null,
        array $visitedAttributes = [],
    ): bool {

        /** @var list<mixed> $pendingJoinConditions */
        $pendingJoinConditions = [];

        foreach (['joins', 'leftJoins'] as $key) {
            if (empty($defs[$key])) {
                continue;
            }

            if (!is_array($defs[$key])) {
                return false;
            }

            foreach ($defs[$key] as $joinItem) {
                if (is_string($joinItem)) {
                    if ($joinItem === '') {
                        return false;
                    }

                    $joinAlias = $aliasReplacement !== null ?
                        str_replace('{alias}', $aliasReplacement, $joinItem) :
                        $joinItem;

                    if ($joinAlias === '' || $this->sanitizeJoinAlias($joinAlias) === '') {
                        return false;
                    }

                    $this->addReferencedAlias($joinAlias, $referencedAliases);
                    $this->registerCustomJoinAliasTarget($entity, $joinAlias, $joinAlias, [], $aliasTargetMap);

                    continue;
                }

                if (!is_array($joinItem) || !array_key_exists(0, $joinItem)) {
                    return false;
                }

                $joinTarget = $joinItem[0];

                if ($joinTarget instanceof Select) {
                    if (!$this->collectReferencedAliasesFromNestedSelect($joinTarget->getRaw(), $referencedAliases)) {
                        return false;
                    }
                } elseif (is_string($joinTarget)) {
                    if ($aliasReplacement !== null) {
                        $joinTarget = str_replace('{alias}', $aliasReplacement, $joinTarget);
                    }

                    if ($joinTarget === '') {
                        return false;
                    }
                } else {
                    return false;
                }

                if (array_key_exists(1, $joinItem) && $joinItem[1] !== null && !is_string($joinItem[1])) {
                    return false;
                }

                $joinAlias = (isset($joinItem[1]) && is_string($joinItem[1]) && $joinItem[1] !== '') ?
                    $joinItem[1] :
                    (is_string($joinTarget) ? $joinTarget : null);

                if (!is_string($joinAlias)) {
                    return false;
                }

                if ($aliasReplacement !== null) {
                    $joinAlias = str_replace('{alias}', $aliasReplacement, $joinAlias);
                }

                if ($this->sanitizeJoinAlias($joinAlias) === '') {
                    return false;
                }

                $joinParams = [];

                if (array_key_exists(3, $joinItem) && $joinItem[3] !== null) {
                    if (!is_array($joinItem[3])) {
                        return false;
                    }

                    $joinParams = $joinItem[3];
                }

                $this->addReferencedAlias($joinAlias, $referencedAliases);
                $this->registerCustomJoinAliasTarget($entity, $joinTarget, $joinAlias, $joinParams, $aliasTargetMap);

                if (array_key_exists(2, $joinItem) && $joinItem[2] !== null && $joinItem[2] !== []) {
                    $pendingJoinConditions[] = $aliasReplacement !== null ?
                        $this->replaceAliasPlaceholderInWhere($joinItem[2], $aliasReplacement) :
                        $joinItem[2];
                }
            }
        }

        foreach ($pendingJoinConditions as $joinCondition) {
            if (
                !$this->collectReferencedAliasesFromWhere(
                    $entity,
                    $joinCondition,
                    $referencedAliases,
                    isJoinCondition: false,
                    aliasTargetMap: $aliasTargetMap,
                    visitedAttributes: $visitedAttributes,
                )
            ) {
                return false;
            }
        }

        if (!empty($defs['additionalSelect'])) {
            if (!is_array($defs['additionalSelect'])) {
                return false;
            }

            foreach ($defs['additionalSelect'] as $selectItem) {
                if (!is_string($selectItem)) {
                    return false;
                }

                if ($aliasReplacement !== null) {
                    $selectItem = str_replace('{alias}', $aliasReplacement, $selectItem);
                }

                if (
                    !$this->collectReferencedAliasesFromExpression(
                        $entity,
                        $selectItem,
                        $referencedAliases,
                        $visitedAttributes,
                        $aliasTargetMap,
                        resolveRootAttributes: $aliasReplacement === null,
                    )
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<mixed> $joinParams
     * @param array<string, array{target: ?string, isTable: bool}> $aliasTargetMap
     */
    private function registerCustomJoinAliasTarget(
        Entity $entity,
        string|Select $target,
        string $alias,
        array $joinParams,
        array &$aliasTargetMap,
    ): void {
        $entryAliases = [$alias];
        $sanitizedAlias = $this->sanitizeJoinAlias($alias);

        if ($sanitizedAlias !== '' && $sanitizedAlias !== $alias) {
            $entryAliases[] = $sanitizedAlias;
        }

        if ($target instanceof Select) {
            $mapEntry = ['target' => null, 'isTable' => false];

            foreach ($entryAliases as $entryAlias) {
                if (!isset($aliasTargetMap[$entryAlias])) {
                    $aliasTargetMap[$entryAlias] = $mapEntry;
                }
            }

            return;
        }

        if ($target === '') {
            return;
        }

        if ($entity->hasRelation($target)) {
            if ($entity->getRelationType($target) === Entity::MANY_MANY) {
                $isOnlyMiddle = !empty($joinParams['onlyMiddle']);
                $midEntity = $this->getRelationParam($entity, $target, RelationParam::RELATION_NAME);
                $midMapEntry = [
                    'target' => is_string($midEntity) && $midEntity !== '' ? $midEntity : null,
                    'isTable' => true,
                ];

                if ($isOnlyMiddle) {
                    foreach ($entryAliases as $entryAlias) {
                        if (!isset($aliasTargetMap[$entryAlias])) {
                            $aliasTargetMap[$entryAlias] = $midMapEntry;
                        }
                    }

                    return;
                }

                foreach ($entryAliases as $entryAlias) {
                    if (!isset($aliasTargetMap[$entryAlias])) {
                        $aliasTargetMap[$entryAlias] = ['target' => $target, 'isTable' => false];
                    }
                }

                $midAlias = $alias . 'Middle';

                if (!isset($aliasTargetMap[$midAlias])) {
                    $aliasTargetMap[$midAlias] = $midMapEntry;
                }

                $sanitizedMidAlias = $this->sanitizeJoinAlias($midAlias);

                if (
                    $sanitizedMidAlias !== '' &&
                    $sanitizedMidAlias !== $midAlias &&
                    !isset($aliasTargetMap[$sanitizedMidAlias])
                ) {
                    $aliasTargetMap[$sanitizedMidAlias] = $midMapEntry;
                }

                return;
            }

            foreach ($entryAliases as $entryAlias) {
                if (!isset($aliasTargetMap[$entryAlias])) {
                    $aliasTargetMap[$entryAlias] = ['target' => $target, 'isTable' => false];
                }
            }

            return;
        }

        foreach ($entryAliases as $entryAlias) {
            if (!isset($aliasTargetMap[$entryAlias])) {
                $aliasTargetMap[$entryAlias] = ['target' => $target, 'isTable' => true];
            }
        }
    }

    private function replaceAliasPlaceholderInWhere(mixed $node, string $aliasReplacement): mixed
    {
        if (is_string($node)) {
            return str_replace('{alias}', $aliasReplacement, $node);
        }

        if (!is_array($node)) {
            return $node;
        }

        $result = [];

        foreach ($node as $key => $value) {
            $newKey = is_string($key) ? str_replace('{alias}', $aliasReplacement, $key) : $key;
            $result[$newKey] = $this->replaceAliasPlaceholderInWhere($value, $aliasReplacement);
        }

        return $result;
    }

    /**
     * @param array<string, true> $referencedAliases
     * @param array<string, array{target: ?string, isTable: bool}> $aliasTargetMap
     * @param array<string, true> $visitedAttributes
     */
    private function collectReferencedAliasesFromSelectForeign(
        Entity $entity,
        string $relation,
        string $attribute,
        array &$referencedAliases,
        array $aliasTargetMap = [],
        array $visitedAttributes = [],
    ): bool {

        $sanitizedAlias = $this->sanitizeJoinAlias($relation);

        if ($sanitizedAlias === '') {
            return true;
        }

        $visitKey = '@foreign:' . $sanitizedAlias . '.' . $attribute;

        if (isset($visitedAttributes[$visitKey])) {
            return true;
        }

        $foreignEntityType = null;
        $isTable = false;
        $mapped = $aliasTargetMap[$relation] ?? $aliasTargetMap[$sanitizedAlias] ?? null;

        if ($mapped !== null) {
            if ($mapped['target'] === null) {
                return true;
            }

            if ($mapped['isTable']) {
                $foreignEntityType = $mapped['target'];
                $isTable = true;
            } elseif ($entity->hasRelation($mapped['target'])) {
                $foreignEntityType = $this->getRelationParam($entity, $mapped['target'], RelationParam::ENTITY);
            }
        } elseif ($entity->hasRelation($sanitizedAlias)) {
            $foreignEntityType = $this->getRelationParam($entity, $sanitizedAlias, RelationParam::ENTITY);
        }

        if (!is_string($foreignEntityType) || $foreignEntityType === '') {
            return true;
        }

        $foreignDefs = $this->metadata->getDefs()->tryGetEntity($foreignEntityType);

        if ($foreignDefs === null && $isTable) {
            $foreignDefs = $this->metadata->getDefs()->tryGetEntity(ucfirst($foreignEntityType));
        }

        if ($foreignDefs === null || !$foreignDefs->hasAttribute($attribute)) {
            return true;
        }

        $selectForeign = $foreignDefs->getAttribute($attribute)->getParam('selectForeign');

        if ($selectForeign === null) {
            return true;
        }

        if (!is_array($selectForeign)) {
            return false;
        }

        if (!empty($selectForeign['sql']) || !empty($selectForeign['customJoin'])) {
            return false;
        }

        $nextVisited = $visitedAttributes;
        $nextVisited[$visitKey] = true;
        $localAliasTargetMap = $aliasTargetMap;

        if (
            !$this->collectReferencedAliasesFromCustomDefs(
                $entity,
                $selectForeign,
                $referencedAliases,
                $localAliasTargetMap,
                $sanitizedAlias,
                $nextVisited,
            )
        ) {
            return false;
        }

        if (!empty($selectForeign['select'])) {
            if (!is_string($selectForeign['select'])) {
                return false;
            }

            $expr = str_replace('{alias}', $sanitizedAlias, $selectForeign['select']);

            if (
                !$this->collectReferencedAliasesFromExpression(
                    $entity,
                    $expr,
                    $referencedAliases,
                    $nextVisited,
                    $localAliasTargetMap,
                    resolveRootAttributes: false,
                )
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, mixed> $groupBy
     * @param array<string, true> $referencedAliases
     * @param array<string, array{target: ?string, isTable: bool}> $aliasTargetMap
     */
    private function collectReferencedAliasesFromGroupBy(
        Entity $entity,
        array $groupBy,
        array &$referencedAliases,
        array $aliasTargetMap = [],
    ): bool {

        foreach ($groupBy as $item) {
            if ($item instanceof Expression) {
                $item = $item->getValue();
            }

            if (!is_string($item)) {
                return false;
            }

            if (
                !$this->collectReferencedAliasesFromExpression(
                    $entity,
                    $item,
                    $referencedAliases,
                    aliasTargetMap: $aliasTargetMap,
                )
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string|int, mixed> $subRaw
     * @param array<string, true> $referencedAliases
     */
    private function collectReferencedAliasesFromNestedSelect(array $subRaw, array &$referencedAliases): bool
    {
        if (
            !empty($subRaw['customWhere']) ||
            !empty($subRaw['customHaving']) ||
            !empty($subRaw['customJoin']) ||
            !empty($subRaw['with']) ||
            !empty($subRaw['withRecursive']) ||
            !empty($subRaw['additionalSelectColumns']) ||
            !empty($subRaw['extraAdditionalSelect'])
        ) {
            return false;
        }

        if (!empty($subRaw['fromQuery'])) {
            $fromQuery = $subRaw['fromQuery'];

            if ($fromQuery instanceof Select) {
                if (!$this->collectReferencedAliasesFromNestedSelect($fromQuery->getRaw(), $referencedAliases)) {
                    return false;
                }
            } elseif ($fromQuery instanceof Union) {
                $queries = $fromQuery->getRaw()['queries'] ?? [];

                if (!is_array($queries)) {
                    return false;
                }

                foreach ($queries as $q) {
                    if (
                        !$q instanceof Select ||
                        !$this->collectReferencedAliasesFromNestedSelect($q->getRaw(), $referencedAliases)
                    ) {
                        return false;
                    }
                }
            } else {
                return false;
            }
        }

        if (!empty($subRaw['select'])) {
            if (!is_array($subRaw['select'])) {
                return false;
            }

            foreach ($subRaw['select'] as $sel) {
                if (is_string($sel)) {
                    if (!$this->collectReferencedAliasesFromExpression(null, $sel, $referencedAliases)) {
                        return false;
                    }

                    continue;
                }

                if ($sel instanceof Expression) {
                    if (!$this->collectReferencedAliasesFromExpression(null, $sel->getValue(), $referencedAliases)) {
                        return false;
                    }

                    continue;
                }

                if ($sel instanceof Exists) {
                    if (
                        !$this->collectReferencedAliasesFromNestedSelect(
                            $sel->getRawValue()->getRaw(),
                            $referencedAliases,
                        )
                    ) {
                        return false;
                    }

                    continue;
                }

                if ($sel instanceof Selection) {
                    $exists = $sel->getExists();

                    if ($exists !== null) {
                        if (
                            !$this->collectReferencedAliasesFromNestedSelect(
                                $exists->getRawValue()->getRaw(),
                                $referencedAliases,
                            )
                        ) {
                            return false;
                        }

                        continue;
                    }

                    if (
                        !$this->collectReferencedAliasesFromExpression(
                            null,
                            $sel->getExpression()->getValue(),
                            $referencedAliases,
                        )
                    ) {
                        return false;
                    }

                    continue;
                }

                if (is_array($sel) && array_key_exists(0, $sel)) {
                    $first = $sel[0];

                    if (is_string($first)) {
                        if (!$this->collectReferencedAliasesFromExpression(null, $first, $referencedAliases)) {
                            return false;
                        }

                        continue;
                    }

                    if ($first instanceof Expression) {
                        if (
                            !$this->collectReferencedAliasesFromExpression(
                                null,
                                $first->getValue(),
                                $referencedAliases,
                            )
                        ) {
                            return false;
                        }

                        continue;
                    }

                    if ($first instanceof Exists) {
                        if (
                            !$this->collectReferencedAliasesFromNestedSelect(
                                $first->getRawValue()->getRaw(),
                                $referencedAliases,
                            )
                        ) {
                            return false;
                        }

                        continue;
                    }
                }

                return false;
            }
        }

        if (
            !$this->collectReferencedAliasesFromWhere(null, $subRaw['whereClause'] ?? [], $referencedAliases) ||
            !$this->collectReferencedAliasesFromWhere(null, $subRaw['havingClause'] ?? [], $referencedAliases)
        ) {
            return false;
        }

        if (!empty($subRaw['groupBy'])) {
            if (!is_array($subRaw['groupBy'])) {
                return false;
            }

            foreach ($subRaw['groupBy'] as $groupItem) {
                if ($groupItem instanceof Expression) {
                    $groupItem = $groupItem->getValue();
                }

                if (
                    !is_string($groupItem) ||
                    !$this->collectReferencedAliasesFromExpression(null, $groupItem, $referencedAliases)
                ) {
                    return false;
                }
            }
        }

        if (
            !empty($subRaw['orderBy']) &&
            !$this->collectReferencedAliasesFromOrderBy($subRaw['orderBy'], $referencedAliases)
        ) {
            return false;
        }

        foreach (['joins', 'leftJoins'] as $key) {
            if (empty($subRaw[$key])) {
                continue;
            }

            if (!is_array($subRaw[$key])) {
                return false;
            }

            foreach ($subRaw[$key] as $joinItem) {
                if (is_string($joinItem)) {
                    continue;
                }

                if (!is_array($joinItem) || !array_key_exists(0, $joinItem)) {
                    return false;
                }

                if ($joinItem[0] instanceof Select) {
                    if (
                        !$this->collectReferencedAliasesFromNestedSelect(
                            $joinItem[0]->getRaw(),
                            $referencedAliases,
                        )
                    ) {
                        return false;
                    }
                } elseif (!is_string($joinItem[0])) {
                    return false;
                }

                if (count($joinItem) > 2 && $joinItem[2] !== null && $joinItem[2] !== []) {
                    if (
                        !$this->collectReferencedAliasesFromWhere(
                            null,
                            $joinItem[2],
                            $referencedAliases,
                            isJoinCondition: true,
                        )
                    ) {
                        return false;
                    }
                }
            }
        }

        if (!empty($subRaw['joinConditions'])) {
            if (!is_array($subRaw['joinConditions'])) {
                return false;
            }

            foreach ($subRaw['joinConditions'] as $cond) {
                if (
                    !$this->collectReferencedAliasesFromWhere(
                        null,
                        $cond,
                        $referencedAliases,
                        isJoinCondition: true,
                    )
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $referencedAliases
     */
    private function collectReferencedAliasesFromOrderBy(mixed $orderBy, array &$referencedAliases): bool
    {
        if (is_int($orderBy)) {
            return true;
        }

        if ($orderBy instanceof Expression) {
            return $this->collectReferencedAliasesFromExpression(null, $orderBy->getValue(), $referencedAliases);
        }

        if ($orderBy instanceof Order) {
            return $this->collectReferencedAliasesFromExpression(
                null,
                $orderBy->getExpression()->getValue(),
                $referencedAliases,
            );
        }

        if (is_string($orderBy)) {
            if (str_starts_with($orderBy, 'LIST:') && substr_count($orderBy, ':') >= 2) {
                $orderBy = explode(':', $orderBy, 3)[1];
            }

            return $this->collectReferencedAliasesFromExpression(null, $orderBy, $referencedAliases);
        }

        if (is_array($orderBy)) {
            foreach ($orderBy as $item) {
                if (is_array($item)) {
                    if (
                        !array_key_exists(0, $item) ||
                        !$this->collectReferencedAliasesFromOrderBy($item[0], $referencedAliases)
                    ) {
                        return false;
                    }

                    continue;
                }

                if (!$this->collectReferencedAliasesFromOrderBy($item, $referencedAliases)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * @param array<string, true> $referencedAliases
     */
    private function addReferencedAlias(string $alias, array &$referencedAliases): void
    {
        if ($alias === '') {
            return;
        }

        $referencedAliases[$alias] = true;

        $sanitized = $this->sanitizeJoinAlias($alias);

        if ($sanitized !== '') {
            $referencedAliases[$sanitized] = true;
        }
    }

    private function sanitizeJoinAlias(string $alias): string
    {
        return preg_replace('/[^A-Za-z0-9_]+/', '', $alias) ?? '';
    }

    /**
     * {@inheritDoc}
     *
     * @return Collection<Entity>|Entity|null
     */
    public function selectRelated(Entity $entity, string $relationName, ?Select $select = null): Collection|Entity|null
    {
        $result = $this->selectRelatedInternal($entity, $relationName, $select);

        if (is_int($result)) {
            throw new LogicException();
        }

        return $result;
    }

    /**
     * @return Collection<Entity>|Entity|int|null
     */
    private function selectRelatedInternal(
        Entity $entity,
        string $relationName,
        ?Select $select = null,
        bool $returnTotalCount = false
    ): Collection|Entity|int|null {

        $params = [];

        $builder = new SelectBuilder();

        if ($select) {
            $params = $select->getRaw();

            $builder->clone($select);
        }

        $entityType = $entity->getEntityType();
        $relType = $entity->getRelationType($relationName);

        $relEntityType = $this->getRelationParam($entity, $relationName, RelationParam::ENTITY);

        $relEntity = null;

        if (!$relType) {
            throw new LogicException(
                "Missing 'type' in definition for relationship '$relationName' in {entityType} entity.");
        }

        if ($relType !== Entity::BELONGS_TO_PARENT) {
            if (!$relEntityType) {
                throw new LogicException(
                    "Missing 'entity' in definition for relationship '$relationName' in {entityType} entity.");
            }

            $relEntity = $this->entityFactory->create($relEntityType);
        }

        $params['whereClause'] ??= [];

        $keySet = $this->helper->getRelationKeys($entity, $relationName);

        $key = $keySet['key'];
        $foreignKey = $keySet['foreignKey'];

        switch ($relType) {
            case Entity::BELONGS_TO:
                /** @var Entity $relEntity */

                $alias = $select?->getFromAlias() ?? lcfirst($relEntityType);

                $builder
                    ->from($relEntityType, $alias)
                    ->limit(0, 1)
                    ->where([$foreignKey => $entity->get($key)]);

                $select = $builder->build();

                if ($returnTotalCount) {
                    $select = $this->convertSelectQueryToAggregation($select, self::FUNC_COUNT, Attribute::ID, $relEntity);

                    $sth = $this->queryExecutor->execute($select);
                    $row = $sth->fetch();

                    if (!$row) {
                        return 0;
                    }

                    return (int) $row['value'];
                }

                $sth = $this->queryExecutor->execute($select);
                $row = $sth->fetch();

                if (!$row) {
                    return null;
                }

                $this->populateEntityFromRow($relEntity, $row);
                $relEntity->setAsFetched();

                return $relEntity;

            case Entity::HAS_MANY:
            case Entity::HAS_CHILDREN:
            case Entity::HAS_ONE:
                /** @var Entity $relEntity */

                $alias = $select?->getFromAlias() ?? lcfirst($relEntityType);

                $builder
                    ->from($relEntityType, $alias)
                    ->where([$foreignKey => $entity->get($key)]);

                if ($relType === Entity::HAS_CHILDREN) {
                    $foreignType = $keySet['foreignType'] ?? null;

                    if ($foreignType === null) {
                        throw new RuntimeException("Bad relation key.");
                    }

                    $builder->where([$foreignType => $entity->getEntityType()]);
                }

                $relConditions = $this->getRelationParam($entity, $relationName, RelationParam::CONDITIONS);

                if ($relConditions) {
                    $builder->where($relConditions);
                }

                if ($relType === Entity::HAS_ONE) {
                    $builder->limit(0, 1);
                }

                $select = $builder->build();

                if ($returnTotalCount) {
                    $select = $this->convertSelectQueryToAggregation($select, self::FUNC_COUNT, Attribute::ID, $relEntity);

                    $sth = $this->queryExecutor->execute($select);
                    $row = $sth->fetch();

                    if (!$row) {
                        return 0;
                    }

                    return (int) $row['value'];
                }

                if ($relType === Entity::HAS_ONE) {
                    $sth = $this->queryExecutor->execute($select);
                    $row = $sth->fetch();

                    if (!$row) {
                        return null;
                    }

                    $this->populateEntityFromRow($relEntity, $row);
                    $relEntity->setAsFetched();

                    return $relEntity;
                }

                return $this->collectionFactory->createFromQuery($select);

            case Entity::MANY_MANY:
                /** @var Entity $relEntity */

                $alias = $select?->getFromAlias() ?? lcfirst($relEntityType);

                $join = $this->getManyManyJoin($entity, $relationName);

                $selections = $this->getModifiedSelectForManyToMany(
                    $entity,
                    $relationName,
                    $select ? $select->getSelect() : []
                );

                $builder
                    ->from($relEntityType, $alias)
                    ->join($join[0], $join[1], $join[2])
                    ->select($selections);

                $select = $builder->build();

                if ($returnTotalCount) {
                    $select = $this->convertSelectQueryToAggregation($select, self::FUNC_COUNT, Attribute::ID, $relEntity);

                    $sth = $this->queryExecutor->execute($select);
                    $row = $sth->fetch();

                    if (!$row) {
                        return 0;
                    }

                    return (int) $row['value'];
                }

                return $this->collectionFactory->createFromQuery($select);

            case Entity::BELONGS_TO_PARENT:
                $typeKey = $keySet['typeKey'] ?? null;

                if ($typeKey === null) {
                    throw new RuntimeException("Bad relation key.");
                }

                $foreignEntityType = $entity->get($typeKey);
                $foreignEntityId = $entity->get($key);

                if (!$foreignEntityType || !$foreignEntityId) {
                    return null;
                }

                $alias = $select?->getFromAlias() ?? lcfirst($foreignEntityType);

                $builder
                    ->from($foreignEntityType, $alias)
                    ->limit(0, 1)
                    ->where([$foreignKey => $foreignEntityId]);

                $relEntity = $this->entityFactory->create($foreignEntityType);

                $select = $builder->build();

                if ($returnTotalCount) {
                    $select = $this->convertSelectQueryToAggregation($select, self::FUNC_COUNT, Attribute::ID, $relEntity);

                    $sth = $this->queryExecutor->execute($select);
                    $row = $sth->fetch();

                    if (!$row) {
                        return 0;
                    }

                    return (int) $row['value'];
                }

                $sth = $this->queryExecutor->execute($select);
                $row = $sth->fetch();

                if (!$row) {
                    return null;
                }

                $this->populateEntityFromRow($relEntity, $row);
                $relEntity->setAsFetched();

                return $relEntity;
        }

        throw new LogicException(
            "Bad type '$relType' in definition for relationship '$relationName' in '$entityType' entity.");
    }

    /**
     * {@inheritDoc}
     */
    public function countRelated(Entity $entity, string $relationName, ?Select $select = null): int
    {
        /** @var int|null $result */
        $result = $this->selectRelatedInternal($entity, $relationName, $select, true);

        return (int) $result;
    }

    /**
     * {@inheritDoc}
     */
    public function relate(
        Entity $entity,
        string $relationName,
        Entity $foreignEntity,
        ?array $columnData = null
    ): bool {

        return $this->addRelation($entity, $relationName, null, $foreignEntity, $columnData);
    }

    /**
     * {@inheritDoc}
     */
    public function unrelate(Entity $entity, string $relationName, Entity $foreignEntity): void
    {
        $this->removeRelation($entity, $relationName, null, false, $foreignEntity);
    }

    /**
     * {@inheritDoc}
     */
    public function relateById(Entity $entity, string $relationName, string $id, ?array $columnData = null): bool
    {
        return $this->addRelation($entity, $relationName, $id, null, $columnData);
    }

    /**
     * {@inheritDoc}
     */
    public function unrelateById(Entity $entity, string $relationName, string $id): void
    {
        $this->removeRelation($entity, $relationName, $id);
    }

    /**
     * Unrelate all related entities.
     */
    public function unrelateAll(Entity $entity, string $relationName): void
    {
        $this->removeRelation($entity, $relationName, null, true);
    }

    /**
     * {@inheritDoc}
     */
    public function updateRelationColumns(
        Entity $entity,
        string $relationName,
        string $id,
        array $columnData
    ): void {

        if (empty($id) || empty($relationName)) {
            throw new RuntimeException("Can't update relation, empty ID or relation name.");
        }

        if (empty($columnData)) {
            return;
        }

        $keySet = $this->helper->getRelationKeys($entity, $relationName);

        $relType =  $entity->getRelationType($relationName);

        switch ($relType) {
            case Entity::MANY_MANY:

                $middleName = ucfirst($this->getRelationParam($entity, $relationName, RelationParam::RELATION_NAME));

                $nearKey = $keySet['nearKey'] ?? null;
                $distantKey = $keySet['distantKey'] ?? null;

                if ($nearKey === null || $distantKey === null) {
                    throw new RuntimeException("Bad relation key.");
                }

                $update = array_map(fn ($value) => $value, $columnData);

                /** @phpstan-ignore-next-line */
                if (empty($update)) {
                    return;
                }

                $where = [
                    $nearKey => $entity->getId(),
                    $distantKey => $id,
                    self::ATTR_DELETED => false,
                ];

                $conditions = $this->getRelationParam($entity, $relationName, RelationParam::CONDITIONS) ?? [];

                foreach ($conditions as $k => $value) {
                    $where[$k] = $value;
                }

                $query = UpdateBuilder::create()
                    ->in($middleName)
                    ->where($where)
                    ->set($update)
                    ->build();

                $this->queryExecutor->execute($query);

                return;
        }

        throw new LogicException("Relation type '$relType' is not supported.");
    }

    /**
     * {@inheritDoc}
     */
    public function getRelationColumn(
        Entity $entity,
        string $relationName,
        string $id,
        string $column
    ): string|int|float|bool|null {

        $type = $entity->getRelationType($relationName);

        if ($type !== Entity::MANY_MANY) {
            throw new RuntimeException("'getRelationColumn' works only on many-to-many relations.");
        }

        if (!$id) {
            throw new RuntimeException("Empty ID passed to 'getRelationColumn'.");
        }

        $middleName = ucfirst($this->getRelationParam($entity, $relationName, RelationParam::RELATION_NAME));

        $keySet = $this->helper->getRelationKeys($entity, $relationName);

        $nearKey = $keySet['nearKey'] ?? null;
        $distantKey = $keySet['distantKey'] ?? null;

        if ($nearKey === null || $distantKey === null) {
            throw new RuntimeException("Bad relation key.");
        }

        $additionalColumns = $this->getRelationParam($entity, $relationName, RelationParam::ADDITIONAL_COLUMNS) ?? [];

        if (!isset($additionalColumns[$column])) {
            return null;
        }

        $columnType = $additionalColumns[$column][AttributeParam::TYPE] ?? Entity::VARCHAR;

        $where = [
            $nearKey => $entity->getId(),
            $distantKey => $id,
            self::ATTR_DELETED => false,
        ];

        $conditions = $this->getRelationParam($entity, $relationName, RelationParam::CONDITIONS) ?? [];

        foreach ($conditions as $k => $value) {
            $where[$k] = $value;
        }

        $query = SelectBuilder::create()
            ->from($middleName)
            ->select($column, 'value')
            ->where($where)
            ->build();

        $sth = $this->queryExecutor->execute($query);
        $row = $sth->fetch();

        if (!$row) {
            return null;
        }

        $value = $row['value'];

        if ($columnType === Entity::BOOL) {
            return (bool) $value;
        }

        if ($columnType === Entity::INT) {
            return (int) $value;
        }

        if ($columnType === Entity::FLOAT) {
            return (float) $value;
        }

        return $value;
    }

    /**
     * Mass relate.
     */
    public function massRelate(Entity $entity, string $relationName, Select $select): void
    {
        if (!$entity->hasId()) {
            throw new RuntimeException("Entity w/o ID.");
        }

        if (empty($relationName)) {
            throw new RuntimeException("Empty relation name.");
        }

        $relType = $entity->getRelationType($relationName);

        $foreignEntityType = $this->getRelationParam($entity, $relationName, RelationParam::ENTITY);

        if (!$foreignEntityType || !$relType) {
            throw new LogicException(
                "Not appropriate definition for relationship '$relationName' in '" .
                $entity->getEntityType() . "' entity.");
        }

        $keySet = $this->helper->getRelationKeys($entity, $relationName);

        switch ($relType) {
            case Entity::MANY_MANY:
                $nearKey = $keySet['nearKey'] ?? null;
                $distantKey = $keySet['distantKey'] ?? null;

                if ($nearKey === null || $distantKey === null) {
                    throw new RuntimeException("Bad relation key.");
                }

                $middleName = ucfirst($this->getRelationParam($entity, $relationName, RelationParam::RELATION_NAME));

                $valueList = [];
                $valueList[] = $entity->getId();

                $conditions = $this->getRelationParam($entity, $relationName, RelationParam::CONDITIONS) ?? [];

                $columns = [$nearKey];

                foreach ($conditions as $left => $value) {
                    $columns[] = $left;
                    $valueList[] = $value;
                }

                $columns[] = $distantKey;

                $selectColumns = [];

                foreach ($valueList as $i => $value) {
                   $selectColumns[] = ["VALUE:$value", "v$i"];
                }

                $selectColumns[] = Attribute::ID;

                $subQuery = SelectBuilder::create()
                    ->clone($select)
                    ->select($selectColumns)
                    ->order([])
                    ->build();

                $query = InsertBuilder::create()
                    ->into($middleName)
                    ->columns($columns)
                    ->valuesQuery($subQuery)
                    ->updateSet([self::ATTR_DELETED => false])
                    ->build();

                $this->queryExecutor->execute($query);

                return;
        }

        throw new LogicException("Relation type '$relType' is not supported for mass relate.");
    }

    /**
     * @param ?array<string, mixed> $data
     */
    private function addRelation(
        Entity $entity,
        string $relationName,
        ?string $id = null,
        ?Entity $relEntity = null,
        ?array $data = null
    ): bool {

        $entityType = $entity->getEntityType();

        if ($relEntity) {
            $id = $relEntity->getId();
        }

        if (empty($id) || empty($relationName) || !$entity->get(Attribute::ID)) {
            throw new RuntimeException("Can't relate an empty entity or relation name.");
        }

        if (!$entity->hasRelation($relationName)) {
            throw new RuntimeException("Relation '$relationName' does not exist in '$entityType'.");
        }

        $relType = $entity->getRelationType($relationName);

        if ($relType === Entity::BELONGS_TO_PARENT && !$relEntity) {
            throw new RuntimeException("Bad foreign passed.");
        }

        $foreignEntityType = $this->getRelationParam($entity, $relationName, RelationParam::ENTITY);

        if (!$relType || !$foreignEntityType && $relType !== Entity::BELONGS_TO_PARENT) {
            throw new LogicException(
                "Not appropriate definition for relationship $relationName in '$entityType' entity.");
        }

        if (is_null($relEntity)) {
            $relEntity = $this->entityFactory->create($foreignEntityType);

            $relEntity->set(Attribute::ID, $id);
        }

        $keySet = $this->helper->getRelationKeys($entity, $relationName);

        switch ($relType) {
            case Entity::BELONGS_TO:
                $key = $keySet['key'] ?? ($relationName . 'Id');
                $foreignRelationName = $this->getRelationParam($entity, $relationName, RelationParam::FOREIGN);
                $isForeignHasOne =
                    $foreignRelationName &&
                    $this->getRelationParam($relEntity, $foreignRelationName, RelationParam::TYPE) === Entity::HAS_ONE;

                $where = [self::ATTR_ID => $entity->getId()];

                if (self::hasDeletedAttribute($entity)) {
                    $where[self::ATTR_DELETED] = false;
                }

                $query = UpdateBuilder::create()
                    ->in($entityType)
                    ->where($where)
                    ->set([$key => $relEntity->getId()])
                    ->build();

                if ($isForeignHasOne) {
                    $where0 = [
                        self::ATTR_ID . '!=' => $entity->getId(),
                        $key => $id,
                    ];

                    if (self::hasDeletedAttribute($entity)) {
                        $where0[self::ATTR_DELETED] = false;
                    }

                    $query0 = UpdateBuilder::create()
                        ->in($entityType)
                        ->where($where0)
                        ->set([$key => null])
                        ->build();

                    if ($this->transactionManager !== null) {
                        $foreignEntityType = $relEntity->getEntityType();
                        $isSelfReferencing = $entityType === $foreignEntityType;

                        $startLevel = $this->transactionManager->getLevel();
                        $this->transactionManager->start();

                        try {
                            $targetRow = null;

                            if ($isSelfReferencing) {
                                $lockIds = [$entity->getId(), $id];
                                $lockIds = array_values(array_unique($lockIds));
                                sort($lockIds, SORT_STRING);

                                $selectAll = SelectBuilder::create()
                                    ->from($entityType)
                                    ->select([self::ATTR_ID, $key])
                                    ->where([
                                        'OR' => [
                                            [self::ATTR_ID => $lockIds],
                                            [$key => $id],
                                        ],
                                    ])
                                    ->order(self::ATTR_ID)
                                    ->forUpdate()
                                    ->build();

                                $allRows = $this->queryExecutor->execute($selectAll)->fetchAll(PDO::FETCH_ASSOC);
                                $parentFound = false;

                                foreach ($allRows as $row) {
                                    if (!is_array($row) || !array_key_exists(self::ATTR_ID, $row)) {
                                        continue;
                                    }

                                    $rowId = (string) $row[self::ATTR_ID];

                                    if ($rowId === $id) {
                                        $parentFound = true;
                                    }

                                    if ($rowId === $entity->getId()) {
                                        $targetRow = $row;
                                    }
                                }

                                if (!$parentFound || !is_array($targetRow)) {
                                    $this->transactionManager->rollback();

                                    return false;
                                }
                            } else {
                                $selectParent = SelectBuilder::create()
                                    ->from($foreignEntityType)
                                    ->select([self::ATTR_ID])
                                    ->where([self::ATTR_ID => $id])
                                    ->forUpdate()
                                    ->build();

                                $parentSth = $this->queryExecutor->execute($selectParent);
                                $parentRow = $parentSth->fetch(PDO::FETCH_ASSOC);
                                $parentSth->closeCursor();

                                if (!is_array($parentRow)) {
                                    $this->transactionManager->rollback();

                                    return false;
                                }

                                $selectChildren = SelectBuilder::create()
                                    ->from($entityType)
                                    ->select([self::ATTR_ID, $key])
                                    ->where([
                                        'OR' => [
                                            [self::ATTR_ID => $entity->getId()],
                                            [$key => $id],
                                        ],
                                    ])
                                    ->order(self::ATTR_ID)
                                    ->forUpdate()
                                    ->build();

                                $childrenRows = $this->queryExecutor->execute($selectChildren)->fetchAll(PDO::FETCH_ASSOC);

                                foreach ($childrenRows as $row) {
                                    if (
                                        is_array($row) &&
                                        array_key_exists(self::ATTR_ID, $row) &&
                                        (string) $row[self::ATTR_ID] === $entity->getId()
                                    ) {
                                        $targetRow = $row;

                                        break;
                                    }
                                }

                                if (!is_array($targetRow)) {
                                    $this->transactionManager->rollback();

                                    return false;
                                }
                            }

                            $currentKey = $targetRow[$key] ?? null;

                            if (
                                (is_string($currentKey) || is_int($currentKey)) &&
                                (string) $currentKey === $relEntity->getId()
                            ) {
                                $this->queryExecutor->execute($query0);
                                $this->transactionManager->commit();

                                $entity->set($key, $relEntity->getId());
                                $entity->setFetched($key, $relEntity->getId());

                                return true;
                            }

                            $this->queryExecutor->execute($query0);
                            $sth = $this->queryExecutor->execute($query);

                            if ($sth->rowCount() === 0) {
                                $this->transactionManager->rollback();

                                return false;
                            }

                            $this->transactionManager->commit();

                            $entity->set($key, $relEntity->getId());
                            $entity->setFetched($key, $relEntity->getId());

                            return true;
                        } catch (Throwable $e) {
                            while ($this->transactionManager->getLevel() > $startLevel) {
                                try {
                                    $this->transactionManager->rollback();
                                } catch (Throwable) {
                                    break;
                                }
                            }

                            throw $e;
                        }
                    }

                    $this->queryExecutor->execute($query0);
                }

                $this->queryExecutor->execute($query);

                $entity->set($key, $relEntity->getId());
                $entity->setFetched($key, $relEntity->getId());

                return true;

            case Entity::BELONGS_TO_PARENT:
                $key = $relationName . 'Id';
                $typeKey = $relationName . 'Type';

                $where = [self::ATTR_ID => $entity->getId()];

                if (self::hasDeletedAttribute($entity)) {
                    $where[self::ATTR_DELETED] = false;
                }

                $query = UpdateBuilder::create()
                    ->in($entityType)
                    ->where($where)
                    ->set([
                        $key => $relEntity->getId(),
                        $typeKey => $relEntity->getEntityType(),
                    ])
                    ->build();

                $this->queryExecutor->execute($query);

                $entity->set($key, $relEntity->getId());
                $entity->set($typeKey, $relEntity->getEntityType());
                $entity->setFetched($key, $relEntity->getId());
                $entity->setFetched($typeKey, $relEntity->getEntityType());

                return true;

            case Entity::HAS_ONE:
                $foreignKey = $keySet['foreignKey'];

                if ($this->transactionManager !== null) {
                    $where1 = [
                        $foreignKey => $entity->getId(),
                        self::ATTR_ID . '!=' => $id,
                    ];
                    $where2 = [self::ATTR_ID => $id];

                    if (self::hasDeletedAttribute($relEntity)) {
                        $where1[self::ATTR_DELETED] = false;
                        $where2[self::ATTR_DELETED] = false;
                    }

                    $query1 = UpdateBuilder::create()
                        ->in($relEntity->getEntityType())
                        ->where($where1)
                        ->set([$foreignKey => null])
                        ->build();

                    $query2 = UpdateBuilder::create()
                        ->in($relEntity->getEntityType())
                        ->where($where2)
                        ->set([$foreignKey => $entity->getId()])
                        ->build();

                    $foreignEntityType = $relEntity->getEntityType();
                    $isSelfReferencing = $entityType === $foreignEntityType;

                    $startLevel = $this->transactionManager->getLevel();
                    $this->transactionManager->start();

                    try {
                        $targetRow = null;

                        if ($isSelfReferencing) {
                            $lockIds = [$entity->getId(), $id];
                            $lockIds = array_values(array_unique($lockIds));
                            sort($lockIds, SORT_STRING);

                            $selectAll = SelectBuilder::create()
                                ->from($entityType)
                                ->select([self::ATTR_ID, $foreignKey])
                                ->where([
                                    'OR' => [
                                        [self::ATTR_ID => $lockIds],
                                        [$foreignKey => $entity->getId()],
                                    ],
                                ])
                                ->order(self::ATTR_ID)
                                ->forUpdate()
                                ->build();

                            $allRows = $this->queryExecutor->execute($selectAll)->fetchAll(PDO::FETCH_ASSOC);
                            $parentFound = false;

                            foreach ($allRows as $row) {
                                if (!is_array($row) || !array_key_exists(self::ATTR_ID, $row)) {
                                    continue;
                                }

                                $rowId = (string) $row[self::ATTR_ID];

                                if ($rowId === $entity->getId()) {
                                    $parentFound = true;
                                }

                                if ($rowId === $id) {
                                    $targetRow = $row;
                                }
                            }

                            if (!$parentFound || !is_array($targetRow)) {
                                $this->transactionManager->rollback();

                                return false;
                            }
                        } else {
                            $selectParent = SelectBuilder::create()
                                ->from($entityType)
                                ->select([self::ATTR_ID])
                                ->where([self::ATTR_ID => $entity->getId()])
                                ->forUpdate()
                                ->build();

                            $parentSth = $this->queryExecutor->execute($selectParent);
                            $parentRow = $parentSth->fetch(PDO::FETCH_ASSOC);
                            $parentSth->closeCursor();

                            if (!is_array($parentRow)) {
                                $this->transactionManager->rollback();

                                return false;
                            }

                            $selectChildren = SelectBuilder::create()
                                ->from($foreignEntityType)
                                ->select([self::ATTR_ID, $foreignKey])
                                ->where([
                                    'OR' => [
                                        [self::ATTR_ID => $id],
                                        [$foreignKey => $entity->getId()],
                                    ],
                                ])
                                ->order(self::ATTR_ID)
                                ->forUpdate()
                                ->build();

                            $childrenRows = $this->queryExecutor->execute($selectChildren)->fetchAll(PDO::FETCH_ASSOC);

                            foreach ($childrenRows as $row) {
                                if (
                                    is_array($row) &&
                                    array_key_exists(self::ATTR_ID, $row) &&
                                    (string) $row[self::ATTR_ID] === $id
                                ) {
                                    $targetRow = $row;

                                    break;
                                }
                            }

                            if (!is_array($targetRow)) {
                                $this->transactionManager->rollback();

                                return false;
                            }
                        }

                        $currentForeignKey = $targetRow[$foreignKey] ?? null;

                        if (
                            (is_string($currentForeignKey) || is_int($currentForeignKey)) &&
                            (string) $currentForeignKey === $entity->getId()
                        ) {
                            $this->queryExecutor->execute($query1);
                            $this->transactionManager->commit();

                            return true;
                        }

                        $this->queryExecutor->execute($query1);
                        $sth = $this->queryExecutor->execute($query2);

                        if ($sth->rowCount() === 0) {
                            $this->transactionManager->rollback();

                            return false;
                        }

                        $this->transactionManager->commit();

                        return true;
                    } catch (Throwable $e) {
                        while ($this->transactionManager->getLevel() > $startLevel) {
                            try {
                                $this->transactionManager->rollback();
                            } catch (Throwable) {
                                break;
                            }
                        }

                        throw $e;
                    }
                }

                $selectForCount = SelectBuilder::create()
                    ->from($relEntity->getEntityType())
                    ->where([self::ATTR_ID => $id])
                    ->build();

                if ($this->count($selectForCount) === 0) {
                    return false;
                }

                $where1 = [$foreignKey => $entity->getId()];
                $where2 = [self::ATTR_ID => $id];

                if (self::hasDeletedAttribute($relEntity)) {
                    $where1[self::ATTR_DELETED] = false;
                    $where2[self::ATTR_DELETED] = false;
                }

                $query1 = UpdateBuilder::create()
                    ->in($relEntity->getEntityType())
                    ->where($where1)
                    ->set([$foreignKey => null])
                    ->build();

                $query2 = UpdateBuilder::create()
                    ->in($relEntity->getEntityType())
                    ->where($where2)
                    ->set([$foreignKey => $entity->getId()])
                    ->build();

                $this->queryExecutor->execute($query1);
                $sth = $this->queryExecutor->execute($query2);

                if ($sth->rowCount() === 0) {
                    return false;
                }

                return true;

            case Entity::HAS_CHILDREN:
            case Entity::HAS_MANY:
                $foreignKey = $keySet['foreignKey'];

                $selectForCount = SelectBuilder::create()
                    ->from($relEntity->getEntityType())
                    ->where([self::ATTR_ID => $id])
                    ->build();

                if ($this->count($selectForCount) === 0) {
                    return false;
                }

                $set = [$foreignKey => $entity->getId()];

                if ($relType === Entity::HAS_CHILDREN) {
                    $foreignType = $keySet['foreignType'] ?? null;

                    if ($foreignType === null) {
                        throw new RuntimeException("Bad relation key.");
                    }

                    $set[$foreignType] = $entity->getEntityType();
                }

                $where = [self::ATTR_ID => $id];

                if (self::hasDeletedAttribute($relEntity)) {
                    $where[self::ATTR_DELETED] = false;
                }

                $query = UpdateBuilder::create()
                    ->in($relEntity->getEntityType())
                    ->where($where)
                    ->set($set)
                    ->build();

                $sth = $this->queryExecutor->execute($query);

                if ($sth->rowCount() === 0) {
                    return false;
                }

                return true;

            case Entity::MANY_MANY:
                $nearKey = $keySet['nearKey'] ?? null;
                $distantKey = $keySet['distantKey'] ?? null;

                if ($nearKey === null || $distantKey === null) {
                    throw new RuntimeException("Bad relation key.");
                }

                $selectForCount = SelectBuilder::create()
                    ->from($relEntity->getEntityType())
                    ->where([self::ATTR_ID => $id])
                    ->build();

                if ($this->count($selectForCount) === 0) {
                    return false;
                }

                if (!$this->getRelationParam($entity, $relationName, RelationParam::RELATION_NAME)) {
                    throw new LogicException("Bad relation '$relationName' in '$entityType'.");
                }

                $middleName = ucfirst($this->getRelationParam($entity, $relationName, RelationParam::RELATION_NAME));
                /** @var array<string, ?scalar> $conditions */
                $conditions = $this->getRelationParam($entity, $relationName, RelationParam::CONDITIONS) ?? [];

                $data = $data ?? [];

                $where = [
                    $nearKey => $entity->getId(),
                    $distantKey => $relEntity->getId(),
                ];

                foreach ($conditions as $f => $v) {
                    $where[$f] = $v;
                }

                $selectQuery = SelectBuilder::create()
                    ->from($middleName)
                    ->select([Attribute::ID])
                    ->where($where)
                    ->withDeleted()
                    ->build();

                $sth = $this->queryExecutor->execute($selectQuery);

                $update = [
                    self::ATTR_DELETED => false,
                    ...$data,
                ];

                // @todo Leave one INSERT for better performance.

                if ($sth->rowCount() === 0) {
                    $values = $where;
                    $columns = array_keys($values);

                    foreach ($data as $column => $value) {
                        $columns[] = $column;
                        $values[$column] = $value;
                    }

                    $insertQuery = InsertBuilder::create()
                        ->into($middleName)
                        ->columns($columns)
                        ->values($values)
                        ->updateSet($update)
                        ->build();

                    $this->queryExecutor->execute($insertQuery);

                    return true;
                }

                $updateQuery = UpdateBuilder::create()
                    ->in($middleName)
                    ->where($where)
                    ->set($update)
                    ->build();

                $sth = $this->queryExecutor->execute($updateQuery);

                if ($sth->rowCount() === 0) {
                    return false;
                }

                return true;
        }

        throw new LogicException("Relation type '$relType' is not supported.");
    }

    private function removeRelation(
        Entity $entity,
        string $relationName,
        ?string $id = null,
        bool $all = false,
        ?Entity $relEntity = null
    ): void {

        if ($relEntity) {
            $id = $relEntity->getId();
        }

        $entityType = $entity->getEntityType();

        if (empty($id) && empty($all) || empty($relationName)) {
            throw new RuntimeException("Can't unrelate an empty entity or relation name.");
        }

        if (!$entity->hasRelation($relationName)) {
            throw new RuntimeException("Relation '$relationName' does not exist in '$entityType'.");
        }

        $relType = $entity->getRelationType($relationName);

        if ($relType === Entity::BELONGS_TO_PARENT && !$relEntity && !$all) {
            throw new RuntimeException("Bad foreign passed.");
        }

        $foreignEntityType = $this->getRelationParam($entity, $relationName, RelationParam::ENTITY);

        if ($relType === Entity::BELONGS_TO_PARENT && $relEntity) {
            $foreignEntityType = $relEntity->getEntityType();
        }

        if (!$relType || !$foreignEntityType && $relType !== Entity::BELONGS_TO_PARENT) {
            throw new LogicException(
                "Not appropriate definition for relationship $relationName in " .
                $entity->getEntityType() . " entity.");
        }

        if (is_null($relEntity) && $relType !== Entity::BELONGS_TO_PARENT) {
            $relEntity = $this->entityFactory->create($foreignEntityType);

            $relEntity->set(Attribute::ID, $id);
        }

        $keySet = $this->helper->getRelationKeys($entity, $relationName);

        if ($all) {
            $this->registerUnrelateAllRollbackSnapshot($entity, $relType);
        }

        switch ($relType) {
            case Entity::BELONGS_TO:
            case Entity::BELONGS_TO_PARENT:
                $key = $relationName . 'Id';

                $update = [
                    $key => null,
                ];

                $where = [
                    Attribute::ID => $entity->getId(),
                ];

                if (!$all) {
                    $where[$key] = $id;
                }

                if ($relType === Entity::BELONGS_TO_PARENT) {
                    $typeKey = $relationName . 'Type';
                    $update[$typeKey] = null;

                    if (!$all) {
                        $where[$typeKey] = $foreignEntityType;
                    }
                }

                if (self::hasDeletedAttribute($entity)) {
                    $where[self::ATTR_DELETED] = false;
                }

                $query = UpdateBuilder::create()
                    ->in($entityType)
                    ->where($where)
                    ->set($update)
                    ->build();

                $sth = $this->queryExecutor->execute($query);

                if (!$all && $sth->rowCount() === 0) {
                    return;
                }

                $entity->set($key, null);
                $entity->setFetched($key, null);

                if ($relType === Entity::BELONGS_TO_PARENT) {
                    $typeKey = $relationName . 'Type';

                    $entity->set($typeKey, null);
                    $entity->setFetched($typeKey, null);
                }

                return;

            case Entity::HAS_ONE:
            case Entity::HAS_MANY:
            case Entity::HAS_CHILDREN:
                $foreignKey = $keySet['foreignKey'];

                $update = [
                    $foreignKey => null,
                ];

                $where = [];

                if (!$all && $relType !== Entity::HAS_ONE) {
                    $where[self::ATTR_ID] = $id;
                }

                $where[$foreignKey] = $entity->getId();

                if ($relType === Entity::HAS_CHILDREN) {
                    $foreignType = $keySet['foreignType'] ?? null;

                    if ($foreignType === null) {
                        throw new RuntimeException("Bad relation key.");
                    }

                    $where[$foreignType] = $entity->getEntityType();
                    $update[$foreignType] = null;
                }

                /** @var Entity $relEntity */

                if (self::hasDeletedAttribute($relEntity)) {
                    $where[self::ATTR_DELETED] = false;
                }

                $query = UpdateBuilder::create()
                    ->in($relEntity->getEntityType())
                    ->where($where)
                    ->set($update)
                    ->build();

                $this->queryExecutor->execute($query);

                return;

            case Entity::MANY_MANY:
                $nearKey = $keySet['nearKey'] ?? null;
                $distantKey = $keySet['distantKey'] ?? null;

                if ($nearKey === null || $distantKey === null) {
                    throw new RuntimeException("Bad relation key.");
                }

                if (!$this->getRelationParam($entity, $relationName, RelationParam::RELATION_NAME)) {
                    throw new LogicException("Bad relation '$relationName' in '$entityType'.");
                }

                $middleName = ucfirst($this->getRelationParam($entity, $relationName, RelationParam::RELATION_NAME));
                $conditions = $this->getRelationParam($entity, $relationName, RelationParam::CONDITIONS) ?? [];

                $where = [$nearKey => $entity->getId()];

                if (!$all) {
                    $where[$distantKey] = $id;
                }

                foreach ($conditions as $f => $v) {
                    $where[$f] = $v;
                }

                $query = UpdateBuilder::create()
                    ->in($middleName)
                    ->where($where)
                    ->set([self::ATTR_DELETED => true])
                    ->build();

                $this->queryExecutor->execute($query);

                return;
        }

        throw new LogicException("Relation type '$relType' is not supported for un-relate.");
    }

    /**
     * Insert an entity into DB.
     *
     * @todo Set 'id' if auto-increment (as fetched).
     */
    public function insert(Entity $entity): void
    {
        $this->insertInternal($entity);
    }

    /**
     * Insert an entity into DB, on duplicate key update specified attributes.
     */
    public function insertOnDuplicateUpdate(Entity $entity, array $onDuplicateUpdateAttributeList): void
    {
        $this->insertInternal($entity, $onDuplicateUpdateAttributeList);
    }

    /**
     * @param string[]|null $onDuplicateUpdateAttributeList
     */
    private function insertInternal(Entity $entity, ?array $onDuplicateUpdateAttributeList = null): void
    {
        $update = null;

        if ($onDuplicateUpdateAttributeList !== null && count($onDuplicateUpdateAttributeList)) {
            $update = $this->getInsertOnDuplicateSetMap($entity, $onDuplicateUpdateAttributeList);
        }

        $query = InsertBuilder::create()
            ->into($entity->getEntityType())
            ->columns($this->getInsertColumnList($entity))
            ->values($this->getInsertValueMap($entity))
            ->updateSet($update ?? [])
            ->build();

        $this->queryExecutor->execute($query);

        if ($this->getAttributeParam($entity, Attribute::ID, AttributeParam::AUTOINCREMENT)) {
            $this->setLastInsertIdWithinConnection($entity);
        }
    }

    private function setLastInsertIdWithinConnection(Entity $entity): void
    {
        $id = $this->pdo->lastInsertId();

        /** @noinspection PhpConditionAlreadyCheckedInspection */
        if ($id === '' || $id === null) { /** @phpstan-ignore-line */
            return;
        }

        if ($entity->getAttributeType(Attribute::ID) === Entity::INT) {
            $id = (int) $id;
        }

        $entity->set(Attribute::ID, $id);
        $entity->setFetched(Attribute::ID, $id);
    }

    /**
     * {@inheritdoc}
     */
    public function massInsert(Collection $collection): void
    {
        /** @noinspection PhpParamsInspection */
        $count = is_countable($collection) ?
            count($collection) :
            iterator_count($collection);

        if ($count === 0) {
            return;
        }

        $values = [];

        $entityType = null;
        $firstEntity = null;

        foreach ($collection as $entity) {
            if ($firstEntity === null) {
                $firstEntity = $entity;
                $entityType = $entity->getEntityType();
            }

            $values[] = $this->getInsertValueMap($entity);
        }

        if (!$entityType) {
            throw new LogicException();
        }

        /** @var Entity $firstEntity */

        $query = InsertBuilder::create()
            ->into($entityType)
            ->columns($this->getInsertColumnList($firstEntity))
            ->values($values)
            ->build();

        $this->queryExecutor->execute($query);
    }

    /**
     * @return string[]
     */
    private function getInsertColumnList(Entity $entity): array
    {
        $columnList = [];

        $dataList = $this->toValueMap($entity);

        foreach ($dataList as $attribute => $value) {
            $columnList[] = $attribute;
        }

        return $columnList;
    }

    /**
     * @return array<string, ?scalar>
     */
    private function getInsertValueMap(Entity $entity): array
    {
        $map = [];

        foreach ($this->toValueMap($entity) as $attribute => $value) {
            $type = $entity->getAttributeType($attribute);

            $map[$attribute] = $this->prepareValueForInsert($type, $value);
        }

        return $map;
    }

    /**
     * @param string[] $attributeList
     * @return string[]
     */
    private function getInsertOnDuplicateSetMap(Entity $entity, array $attributeList)
    {
        $list = [];

        foreach ($attributeList as $attribute) {
            $type = $entity->getAttributeType($attribute);

            $list[$attribute] = $this->prepareValueForInsert($type, $entity->get($attribute));
        }

        return $list;
    }

    /**
     * @return array<string, mixed>
     */
    private function getValueMapForUpdate(Entity $entity): array
    {
        $valueMap = [];
        $isPartiallyLoaded = $entity instanceof BaseEntity && $entity->isPartiallyLoaded();

        foreach ($this->toValueMap($entity, true, true) as $attribute => $value) {
            if ($attribute === Attribute::ID) {
                continue;
            }

            $type = $entity->getAttributeType($attribute);

            if ($type === Entity::FOREIGN) {
                continue;
            }

            if (
                !($isPartiallyLoaded && !$entity->hasLoadedFetchedAttribute($attribute)) &&
                !$entity->isAttributeChanged($attribute)
            ) {
                continue;
            }

            $valueMap[$attribute] = $this->prepareValueForInsert($type, $value);
        }

        return $valueMap;
    }

    /**
     * {@inheritdoc}
     */
    public function update(Entity $entity): void
    {
        $valueMap = $this->getValueMapForUpdate($entity);

        if (count($valueMap) === 0) {
            return;
        }

        $where = [self::ATTR_ID => $entity->getId()];

        if (self::hasDeletedAttribute($entity)) {
            $where[self::ATTR_DELETED] = false;
        }

        $query = UpdateBuilder::create()
            ->in($entity->getEntityType())
            ->set($valueMap)
            ->where($where)
            ->build();

        $this->queryExecutor->execute($query);
    }

    private function prepareValueForInsert(?string $type, mixed $value): mixed
    {
        return Util::prepareValue($type, $value);
    }

    /**
     * Delete an entity from DB.
     */
    public function deleteFromDb(string $entityType, string $id, bool $onlyDeleted = false): void
    {
        if (empty($entityType) || empty($id)) {
            throw new RuntimeException("Can't delete an empty entity type or ID from DB.");
        }

        $whereClause = [self::ATTR_ID => $id];

        if ($onlyDeleted) {
            $whereClause[self::ATTR_DELETED] = true;
        }

        $query = DeleteBuilder::create()
            ->from($entityType)
            ->where($whereClause)
            ->build();

        $this->queryExecutor->execute($query);
    }

    /**
     * Unmark an entity as deleted in DB.
     */
    public function restoreDeleted(string $entityType, string $id): void
    {
        if (empty($entityType) || empty($id)) {
            throw new RuntimeException("Can't restore an empty entity type or ID.");
        }

        $query = UpdateBuilder::create()
            ->in($entityType)
            ->where([self::ATTR_ID => $id])
            ->set([self::ATTR_DELETED => false])
            ->build();

        $this->queryExecutor->execute($query);
    }

    /**
     * {@inheritdoc}
     */
    public function delete(Entity $entity): void
    {
        if (!self::hasDeletedAttribute($entity)) {
            $this->deleteFromDb($entity->getEntityType(), $entity->getId());

            return;
        }

        $valueMap = $this->getValueMapForUpdate($entity);

        $isFetchedDeleted =
            !($entity instanceof BaseEntity && $entity->isPartiallyLoaded() && !$entity->hasLoadedFetchedAttribute(self::ATTR_DELETED)) &&
            $entity->hasFetched(self::ATTR_DELETED) &&
            $entity->getFetched(self::ATTR_DELETED) === true;

        if (
            !$this->getAttributeParam($entity, self::ATTR_DELETED, AttributeParam::NOT_STORABLE) &&
            !$isFetchedDeleted
        ) {
            $valueMap[self::ATTR_DELETED] = $this->prepareValueForInsert(
                $entity->getAttributeType(self::ATTR_DELETED),
                true
            );
        } else {
            unset($valueMap[self::ATTR_DELETED]);
        }

        if (count($valueMap) > 0) {
            $query = UpdateBuilder::create()
                ->in($entity->getEntityType())
                ->set($valueMap)
                ->where([
                    self::ATTR_ID => $entity->getId(),
                    self::ATTR_DELETED => false,
                ])
                ->build();

            $this->queryExecutor->execute($query);
        }

        $entity->set(self::ATTR_DELETED, true);
    }

    /**
     * @return array<string, mixed>
     * @noinspection PhpSameParameterValueInspection
     */
    private function toValueMap(Entity $entity, bool $onlyStorable = true, bool $skipUnloaded = false): array
    {
        $data = [];
        $isPartiallyLoaded = $skipUnloaded && $entity instanceof BaseEntity && $entity->isPartiallyLoaded();

        foreach ($entity->getAttributeList() as $attribute) {
            if (
                $onlyStorable &&
                (
                    $this->getAttributeParam($entity, $attribute, AttributeParam::NOT_STORABLE) ||
                    $this->getAttributeParam($entity, $attribute, AttributeParam::AUTOINCREMENT) ||
                    (
                        $this->getAttributeParam($entity, $attribute, 'source') &&
                        $this->getAttributeParam($entity, $attribute, 'source') !== 'db'
                    )
                )
            ) {
                continue;
            }

            if ($onlyStorable && $entity->getAttributeType($attribute) === Entity::FOREIGN) {
                continue;
            }

            if ($isPartiallyLoaded && !$entity->hasLoadedAttribute($attribute)) {
                continue;
            }

            if (!$entity->has($attribute)) {
                continue;
            }

            $data[$attribute] = $entity->get($attribute);
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function populateEntityFromRow(Entity $entity, $data): void
    {
        $entity->setMultiple($data);
    }

    /**
     * @param Selection[] $select
     * @return array<int, Selection|array{string, string}>
     */
    private function getModifiedSelectForManyToMany(Entity $entity, string $relationName, array $select): array
    {
        $additionalSelect = $this->getManyManyAdditionalSelect($entity, $relationName);

        if ($additionalSelect === []) {
            return $select;
        }

        if ($select === []) {
            $select[] = Selection::fromString('*');
        }

        if ($select[0]->getExpression()->getValue() === '*') {
            return array_merge($select, $additionalSelect);
        }

        foreach ($additionalSelect as $item) {
            $index = false;

            foreach ($select as $i => $it) {
                if (
                    $it instanceof Selection &&
                    $it->getExpression()->getValue() === $item[1]
                ) {
                    $index = $i;

                    break;
                }
            }

            if ($index !== false) {
                $select[$index] = $item;
            }
        }

        return $select;
    }

    /**
     * @param array<string, mixed>|null $conditions
     * @return array{string, string, array<string|int, mixed>}
     * @noinspection PhpSameParameterValueInspection
     */
    private function getManyManyJoin(Entity $entity, string $relationName, ?array $conditions = null): array
    {
        $middleName = $this->getRelationParam($entity, $relationName, RelationParam::RELATION_NAME);

        $keySet = $this->helper->getRelationKeys($entity, $relationName);

        $key = $keySet['key'];
        $foreignKey = $keySet['foreignKey'];
        $nearKey = $keySet['nearKey'] ?? null;
        $distantKey = $keySet['distantKey'] ?? null;

        if (!$middleName) {
            throw new RuntimeException("No 'relationName' parameter for '$relationName' relationship.");
        }

        if ($nearKey === null || $distantKey === null) {
            throw new RuntimeException("Bad relation key.");
        }

        $alias = lcfirst($middleName);

        $where = [
            "$distantKey:" => $foreignKey,
            $nearKey => $entity->get($key),
            self::ATTR_DELETED => false, // @todo Check 'deleted' exists.
        ];

        $conditions = $conditions ?? [];

        $relationConditions = $this->getRelationParam($entity, $relationName, RelationParam::CONDITIONS);

        if ($relationConditions) {
            $conditions = array_merge($conditions, $relationConditions);
        }

        $where = array_merge($where, $conditions);

        return [ucfirst($middleName), $alias, $where];
    }

    /**
     * @return array<array{string, string}>
     */
    private function getManyManyAdditionalSelect(Entity $entity, string $relationName): array
    {
        $foreign = $this->getRelationParam($entity, $relationName, RelationParam::FOREIGN);
        $foreignEntityType = $this->getRelationParam($entity, $relationName, RelationParam::ENTITY);

        $middleName = lcfirst($this->getRelationParam($entity, $relationName, RelationParam::RELATION_NAME));

        if (!$foreign || !$foreignEntityType) {
            return [];
        }

        $foreignEntity = $this->entityFactory->create($foreignEntityType);

        $map = $this->getRelationParam($foreignEntity, $foreign, 'columnAttributeMap') ?? [];

        $select = [];

        foreach ($map as $column => $attribute) {
            $select[] = [
                $middleName . '.' . $column,
                $attribute
            ];
        }

        return $select;
    }

    /**
     * @return mixed
     */
    private function getAttributeParam(Entity $entity, string $attribute, string $param)
    {
        if ($entity instanceof BaseEntity) {
            return $entity->getAttributeParam($attribute, $param);
        }

        $entityDefs = $this->metadata
            ->getDefs()
            ->getEntity($entity->getEntityType());

        if (!$entityDefs->hasAttribute($attribute)) {
            return null;
        }

        return $entityDefs->getAttribute($attribute)->getParam($param);
    }

    private function getRelationParam(Entity $entity, string $relation, string $param): mixed
    {
        if ($entity instanceof BaseEntity) {
            return $entity->getRelationParam($relation, $param);
        }

        $entityDefs = $this->metadata
            ->getDefs()
            ->getEntity($entity->getEntityType());

        if (!$entityDefs->hasRelation($relation)) {
            return null;
        }

        return $entityDefs->getRelation($relation)->getParam($param);
    }

    private static function hasDeletedAttribute(Entity $entity): bool
    {
        return $entity->hasAttribute(self::ATTR_DELETED) &&
            $entity->getAttributeType(self::ATTR_DELETED) === AttributeType::BOOL;
    }

    private function registerUnrelateAllRollbackSnapshot(Entity $entity, string $relType): void
    {
        if ($this->transactionManager === null || !$this->transactionManager->isStarted()) {
            return;
        }

        $mutatesEntityAttributes =
            $relType === Entity::BELONGS_TO ||
            $relType === Entity::BELONGS_TO_PARENT;

        $entityRef = $entity instanceof BaseEntity ? WeakReference::create($entity) : null;
        $entityState = ($mutatesEntityAttributes && $entity instanceof BaseEntity) ?
            $entity->captureSaveState() :
            null;

        $relations = $this->relationsMap?->get($entity);
        $relationsRef = $relations instanceof RDBRelations ? WeakReference::create($relations) : null;
        $relationsSetData = ($mutatesEntityAttributes && $relations instanceof RDBRelations) ?
            $relations->captureSetData() :
            null;

        if ($entityRef === null && $relationsRef === null) {
            return;
        }

        $this->transactionManager->addAfterRollbackCallback(
            static function () use (
                $mutatesEntityAttributes,
                $entityRef,
                $entityState,
                $relationsRef,
                $relationsSetData,
            ): void {
                $restoredEntity = $entityRef?->get();

                if ($restoredEntity !== null) {
                    if ($mutatesEntityAttributes && $entityState !== null) {
                        $restoredEntity->restoreSaveState($entityState);
                    } else {
                        $restoredEntity->clearLoadedRelations();
                    }
                }

                $restoredRelations = $relationsRef?->get();

                if ($restoredRelations !== null) {
                    if ($mutatesEntityAttributes && $relationsSetData !== null) {
                        $restoredRelations->restoreSetData($relationsSetData);
                    } else {
                        $restoredRelations->clearLoadedData();
                    }
                }
            }
        );
    }
}
