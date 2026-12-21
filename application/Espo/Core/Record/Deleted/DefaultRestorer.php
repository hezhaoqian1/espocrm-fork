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

namespace Espo\Core\Record\Deleted;

use Espo\Core\Exceptions\Conflict;
use Espo\Core\Field\DateTime;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Join\JoinType;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\Functions;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;
use Espo\ORM\Repository\Util;
use Espo\ORM\Type\AttributeType;
use PDO;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * @implements Restorer<Entity>
 */
class DefaultRestorer implements Restorer
{
    private const int MAX_ORDER_EXPRESSION_DEPTH = 128;

    /** @var string[] */
    private const array EXTRA_ORM_FUNCTIONS = [
        'ABS',
        'CURRENCY_RATE',
    ];

    /** @var string[] */
    private const array DISALLOWED_ORDER_FUNCTIONS = [
        'ROW',
        'COUNT',
        'SUM',
        'AVG',
        'MAX',
        'MIN',
        'ANY_VALUE',
        'MATCH_BOOLEAN',
        'MATCH_NATURAL_LANGUAGE',
    ];

    /** @var string[] */
    private const array ALLOWED_ORDER_PARAM_KEYS = [
        'order',
        'leftJoins',
        'joins',
        'additionalSelect',
    ];

    /** @var string[] */
    private const array ALLOWED_JOIN_CONDITION_OPERATORS = [
        '=',
        '!=',
        '<',
        '>',
        '<=',
        '>=',
        '*',
        '!*',
    ];

    /** @var string[] */
    private const array EXACT_ONE_ARG_ORM_FUNCTIONS = [
        'ABS',
        'CURRENCY_RATE',
        'IS_NULL',
        'IS_NOT_NULL',
        'NOT',
        'DATE',
        'MONTH',
        'DAY',
        'YEAR',
        'WEEK',
        'WEEK_0',
        'WEEK_1',
        'QUARTER',
        'DAYOFMONTH',
        'DAYOFWEEK',
        'DAYOFWEEK_NUMBER',
        'MONTH_NUMBER',
        'DATE_NUMBER',
        'YEAR_NUMBER',
        'HOUR_NUMBER',
        'HOUR',
        'MINUTE_NUMBER',
        'MINUTE',
        'QUARTER_NUMBER',
        'WEEK_NUMBER',
        'WEEK_NUMBER_0',
        'WEEK_NUMBER_1',
        'LOWER',
        'UPPER',
        'TRIM',
        'LENGTH',
        'CHAR_LENGTH',
        'FLOOR',
        'CEIL',
        'MD5',
        'BINARY',
        'UNIX_TIMESTAMP',
    ];

    /** @var string[] */
    private const array EXACT_TWO_ARG_ORM_FUNCTIONS = [
        'TZ',
        'IFNULL',
        'NULLIF',
        'LEFT',
        'TIMESTAMPDIFF_YEAR',
        'TIMESTAMPDIFF_MONTH',
        'TIMESTAMPDIFF_WEEK',
        'TIMESTAMPDIFF_DAY',
        'TIMESTAMPDIFF_HOUR',
        'TIMESTAMPDIFF_MINUTE',
        'TIMESTAMPDIFF_SECOND',
    ];

    /** @var string[] */
    private const array EXACT_THREE_ARG_ORM_FUNCTIONS = [
        'IF',
        'REPLACE',
    ];

    /** @var string[] */
    private const array MIN_TWO_ARG_ORM_FUNCTIONS = [
        'IN',
        'NOT_IN',
        'SWITCH',
        'GREATEST',
        'LEAST',
        'POSITION_IN_LIST',
    ];

    /** @var string[] */
    private const array MIN_THREE_ARG_ORM_FUNCTIONS = [
        'MAP',
    ];

    /**
     * Active restore-cascade state keyed by EntityManager so diamond graphs
     * traversing custom Restorer intermediaries that delegate back to
     * DefaultRestorer share visited tracking within the same transaction.
     *
     * @var ?WeakMap<EntityManager, array{visited: array<string, true>, inProgress: array<string, true>}>
     */
    private static ?WeakMap $activeRestoreMap = null;

    public function __construct(
        private EntityManager $entityManager,
        private Metadata $metadata,
        private RestorerFactory $restorerFactory,
    ) {}

    public function restore(Entity $entity): void
    {
        $map = self::getActiveRestoreMap();
        $isOuterScope = !isset($map[$this->entityManager]);

        if (!$isOuterScope) {
            $visitKey = $this->buildVisitKey($entity);

            if ($visitKey !== null && isset($map[$this->entityManager]['visited'][$visitKey])) {
                return;
            }
        }

        if (!$entity->get(Attribute::DELETED)) {
            throw new Conflict("Entity is not soft-deleted.");
        }

        $this->entityManager
            ->getTransactionManager()
            ->run(function () use ($entity, $isOuterScope): void {
                $map = self::getActiveRestoreMap();

                if ($isOuterScope) {
                    $map[$this->entityManager] = [
                        'visited' => [],
                        'inProgress' => [],
                    ];

                    try {
                        /** @var array<string, true> $visited */
                        $visited = [];
                        $this->restoreInTransaction($entity, $visited);
                    } finally {
                        unset($map[$this->entityManager]);
                    }

                    return;
                }

                $snapshot = $map[$this->entityManager];

                try {
                    /** @var array<string, true> $visited */
                    $visited = [];
                    $this->restoreInTransaction($entity, $visited);
                } catch (Throwable $e) {
                    $map[$this->entityManager] = $snapshot;

                    throw $e;
                }
            });
    }

    /**
     * @param array<string, true> $visited
     * @throws Conflict
     */
    private function restoreInTransaction(Entity $entity, array &$visited = []): void
    {
        $visitKey = $this->buildVisitKey($entity);

        if ($visitKey !== null) {
            if ($this->isVisited($visitKey, $visited)) {
                return;
            }

            $this->markVisited($visitKey, $visited);
        }

        $modifiedAt = $this->getModifiedAt($entity);

        $repository = $this->entityManager->getRDBRepository($entity->getEntityType());

        $repository->restoreDeleted($entity->getId());

        if (
            $entity->hasAttribute('deleteId') &&
            $this->metadata->get("entityDefs.{$entity->getEntityType()}.deleteId")
        ) {
            $this->entityManager->refreshEntity($entity);

            $entity->set('deleteId', '0');
            $repository->save($entity, [SaveOption::SILENT => true]);
        }

        if ($modifiedAt) {
            $this->restoreRelatedRecords($entity, $modifiedAt, $visited);
        }
    }

    /**
     * @param array<string, true> $visited
     * @throws Conflict
     */
    private function restoreRelatedRecords(Entity $entity, DateTime $modifiedAt, array &$visited = []): void
    {
        $relations = $this->entityManager
            ->getDefs()
            ->getEntity($entity->getEntityType())
            ->getRelationList();

        foreach ($relations as $relation) {
            if (!$relation->getParam(RelationParam::CASCADE_REMOVAL)) {
                continue;
            }

            $this->restoreRelatedLink($entity, $relation, $modifiedAt, $visited);
        }
    }

    /**
     * @param array<string, true> $visited
     * @throws Conflict
     */
    private function restoreRelatedLink(
        Entity $entity,
        RelationDefs $relation,
        DateTime $modifiedAt,
        array &$visited = [],
    ): void {
        $foreignEntityType = $relation->tryGetForeignEntityType();
        $foreign = $relation->tryGetForeignRelationName();

        if (!$foreignEntityType || !$foreign) {
            return;
        }

        $foreignEntityDefs = $this->entityManager
            ->getDefs()
            ->tryGetEntity($foreignEntityType);

        $foreignType = $foreignEntityDefs
            ?->tryGetRelation($foreign)
            ?->getType();

        if (!$foreignType || $foreignEntityDefs === null) {
            return;
        }

        if (!Util::isRelationshipEligibleForCascadeRemoval($relation->getType(), $foreignType)) {
            return;
        }

        $link = $relation->getName();

        $builder = SelectBuilder::create()
            ->from($foreignEntityType, $this->toDbName($foreignEntityType))
            ->withDeleted();

        $orderBy = $relation->getParam(RelationParam::ORDER_BY);
        $validOrderBy = false;

        if (is_string($orderBy) && $orderBy !== '') {
            $attrDefs = $foreignEntityDefs->tryGetAttribute($orderBy);

            if ($attrDefs !== null) {
                $isDbSource = $this->isDbSourceAttribute($attrDefs);
                $orderParam = $attrDefs->getParam('order');
                $hasCustomOrderParam = !empty($orderParam);
                $hasValidCustomOrder = $this->hasValidCustomOrder($orderParam, $foreignEntityDefs);
                $isOrderDisabled = $this->isAttributeOrderDisabled($foreignEntityType, $orderBy, $attrDefs);
                $isOrderable = (!$attrDefs->isNotStorable() || $hasValidCustomOrder) &&
                    (!$hasCustomOrderParam || $hasValidCustomOrder) &&
                    $attrDefs->getType() !== AttributeType::FOREIGN &&
                    $isDbSource &&
                    !$isOrderDisabled;

                if ($isOrderable) {
                    $validOrderBy = true;
                    $rawOrder = $relation->getParam(RelationParam::ORDER);
                    $direction = is_string($rawOrder) && strtoupper($rawOrder) === Order::DESC
                        ? Order::DESC
                        : Order::ASC;

                    $builder->order($orderBy, $direction);
                }
            }
        }

        if (!$validOrderBy || $orderBy !== Attribute::ID) {
            $builder->order(Attribute::ID, Order::ASC);
        }

        $where = [
            Attribute::DELETED => true,
        ];

        $foreignModifiedAtAttr = $foreignEntityDefs->tryGetAttribute(Field::MODIFIED_AT);

        if (
            $foreignModifiedAtAttr !== null &&
            !$foreignModifiedAtAttr->isNotStorable() &&
            $foreignModifiedAtAttr->getType() !== AttributeType::FOREIGN &&
            $this->isDbSourceAttribute($foreignModifiedAtAttr)
        ) {
            $where[Field::MODIFIED_AT . '>='] = $modifiedAt->toString();
        }

        $collection = $this->entityManager
            ->getRelation($entity, $link)
            ->clone($builder->build())
            ->sth()
            ->where($where)
            ->find();

        /** @var list<Entity> $relatedList */
        $relatedList = [];

        foreach ($collection as $relatedEntity) {
            $relatedList[] = $relatedEntity;
        }

        foreach ($relatedList as $relatedEntity) {
            $this->restoreRelated($relatedEntity, $visited);
        }
    }

    /**
     * @param array<string, true> $visited
     * @throws Conflict
     */
    private function restoreRelated(Entity $relatedEntity, array &$visited = []): void
    {
        if (
            !$relatedEntity->hasAttribute(Attribute::DELETED) ||
            !$relatedEntity->get(Attribute::DELETED)
        ) {
            return;
        }

        $visitKey = $this->buildVisitKey($relatedEntity);

        if ($visitKey !== null && ($this->isVisited($visitKey, $visited) || $this->isInProgress($visitKey))) {
            return;
        }

        $restorer = $this->restorerFactory->create($relatedEntity->getEntityType());

        if ($restorer::class === self::class && $restorer->entityManager === $this->entityManager) {
            $restorer->restoreInTransaction($relatedEntity, $visited);

            return;
        }

        if ($visitKey !== null) {
            $this->setInProgress($visitKey, true);
        }

        try {
            $restorer->restore($relatedEntity);
        } finally {
            if ($visitKey !== null) {
                $this->setInProgress($visitKey, false);
            }
        }

        if ($visitKey !== null) {
            $this->markVisited($visitKey, $visited);
        }
    }

    private function isDbSourceAttribute(AttributeDefs $attrDefs): bool
    {
        $source = $attrDefs->getParam('source');

        return $source === null || $source === '' || $source === 'db';
    }

    private function isAttributeOrderDisabled(string $entityType, string $attribute, AttributeDefs $attrDefs): bool
    {
        if (!empty($attrDefs->getParam('orderDisabled'))) {
            return true;
        }

        if ($this->isFieldOrderDisabled($entityType, $attribute)) {
            return true;
        }

        $ownerField = $attrDefs->getParam('field');

        if (is_string($ownerField) && $ownerField !== '' && $this->isFieldOrderDisabled($entityType, $ownerField)) {
            return true;
        }

        foreach ($this->findOwningFieldsForAttribute($entityType, $attribute) as $fieldName) {
            if ($this->isFieldOrderDisabled($entityType, $fieldName)) {
                return true;
            }
        }

        return false;
    }

    private function isFieldOrderDisabled(string $entityType, string $fieldName): bool
    {
        if (!empty($this->metadata->get(['entityDefs', $entityType, 'fields', $fieldName, 'orderDisabled']))) {
            return true;
        }

        $fieldType = $this->metadata->get(['entityDefs', $entityType, 'fields', $fieldName, 'type']);

        if (
            is_string($fieldType) &&
            $fieldType !== '' &&
            (
                !empty($this->metadata->get(['fields', $fieldType, 'orderDisabled'])) ||
                !empty($this->metadata->get(['fields', $fieldType, 'fieldDefs', 'orderDisabled']))
            )
        ) {
            return true;
        }

        return false;
    }

    /**
     * Resolve owning field name(s) from entityDefs/fields metadata (mirroring FieldUtil naming rules).
     *
     * @return list<string>
     */
    private function findOwningFieldsForAttribute(string $entityType, string $attribute): array
    {
        $fields = $this->metadata->get(['entityDefs', $entityType, 'fields']);

        if (!is_array($fields)) {
            return [];
        }

        $matched = [];

        foreach ($fields as $fieldName => $fieldDef) {
            if (!is_string($fieldName) || $fieldName === '' || !is_array($fieldDef)) {
                continue;
            }

            if ($fieldName === $attribute) {
                $matched[] = $fieldName;

                continue;
            }

            $fullNameAdditionalList = $fieldDef['fullNameAdditionalAttributeList'] ?? null;

            if (is_array($fullNameAdditionalList) && in_array($attribute, $fullNameAdditionalList, true)) {
                $matched[] = $fieldName;

                continue;
            }

            $fieldType = $fieldDef['type'] ?? null;

            if (!is_string($fieldType) || $fieldType === '') {
                continue;
            }

            $fieldTypeDefs = $this->metadata->get(['fields', $fieldType]);
            $naming = is_array($fieldTypeDefs) && is_string($fieldTypeDefs['naming'] ?? null)
                ? $fieldTypeDefs['naming']
                : 'suffix';

            $additionalParts = is_array($fieldDef['additionalAttributeList'] ?? null)
                ? $fieldDef['additionalAttributeList']
                : [];

            if (
                $fieldType === 'linkMultiple' &&
                !in_array('columns', $additionalParts, true) &&
                !empty($fieldDef['columns'])
            ) {
                $additionalParts[] = 'columns';
            }

            $partLists = [];

            if ($additionalParts !== []) {
                $partLists[] = $additionalParts;
            }

            if (is_array($fieldTypeDefs)) {
                foreach (['actualFields', 'notActualFields'] as $listKey) {
                    if (is_array($fieldTypeDefs[$listKey] ?? null)) {
                        $partLists[] = $fieldTypeDefs[$listKey];
                    }
                }
            }

            foreach ($partLists as $partList) {
                foreach ($partList as $part) {
                    if (!is_string($part) || $part === '') {
                        continue;
                    }

                    $candidateAttr = $naming === 'prefix'
                        ? $part . ucfirst($fieldName)
                        : $fieldName . ucfirst($part);

                    if ($candidateAttr === $attribute) {
                        $matched[] = $fieldName;

                        break 2;
                    }
                }
            }
        }

        return $matched;
    }

    private function hasValidCustomOrder(mixed $orderParam, EntityDefs $foreignEntityDefs): bool
    {
        // Reject legacy raw SQL strings/keys and any unexpected custom order keys.
        if (!is_array($orderParam) || isset($orderParam['sql'])) {
            return false;
        }

        foreach (array_keys($orderParam) as $key) {
            if (!is_string($key) || !in_array($key, self::ALLOWED_ORDER_PARAM_KEYS, true)) {
                return false;
            }
        }

        // Reject INNER joins: BaseQueryComposer appends `foreign.deleted = 0` on INNER joins,
        // which would silently drop soft-deleted children with NULL FKs or deleted join targets.
        if (
            array_key_exists('joins', $orderParam) &&
            (!is_array($orderParam['joins']) || $orderParam['joins'] !== [])
        ) {
            return false;
        }

        if (empty($orderParam['order']) || !is_array($orderParam['order'])) {
            return false;
        }

        $allowedJoinAliases = $this->extractAllowedJoinAliases($orderParam, $foreignEntityDefs);

        if ($allowedJoinAliases === null) {
            return false;
        }

        foreach ($orderParam['order'] as $item) {
            if (
                !is_array($item) ||
                !isset($item[0]) ||
                !is_string($item[0]) ||
                $item[0] === '' ||
                trim($item[0]) !== $item[0]
            ) {
                return false;
            }

            if (!$this->isValidOrderExpression($item[0], $foreignEntityDefs, $allowedJoinAliases, 0, false)) {
                return false;
            }

            if (array_key_exists(1, $item)) {
                if (!is_string($item[1])) {
                    return false;
                }

                // BaseQueryComposer::getAttributeOrderSql() only forwards '{direction}' (and defaults other values to ASC).
                if ($item[1] !== '{direction}' && strtoupper($item[1]) !== Order::ASC) {
                    return false;
                }
            }
        }

        if (array_key_exists('additionalSelect', $orderParam) && $orderParam['additionalSelect'] !== null) {
            if (!is_array($orderParam['additionalSelect'])) {
                return false;
            }

            foreach ($orderParam['additionalSelect'] as $selectExpr) {
                if (
                    !is_string($selectExpr) ||
                    $selectExpr === '' ||
                    trim($selectExpr) !== $selectExpr ||
                    !$this->isValidOrderExpression($selectExpr, $foreignEntityDefs, $allowedJoinAliases, 0, false)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Extract validated join aliases declared by the custom order spec's leftJoins.
     * Returns null if any join definition, ON condition, or option is malformed or unsafe.
     *
     * @param array<mixed, mixed> $orderParam
     * @return ?array<string, EntityDefs>
     */
    private function extractAllowedJoinAliases(array $orderParam, EntityDefs $foreignEntityDefs): ?array
    {
        /** @var array<string, EntityDefs> $aliases */
        $aliases = [];

        if (!array_key_exists('leftJoins', $orderParam) || $orderParam['leftJoins'] === null) {
            return $aliases;
        }

        $joinList = $orderParam['leftJoins'];

        if (!is_array($joinList)) {
            return null;
        }

        $defs = $this->entityManager->getDefs();
        $fromTable = $this->toDbName($foreignEntityDefs->getName());
        /** @var array<string, true> $usedAliases */
        $usedAliases = [strtolower($fromTable) => true];

        // BaseQueryComposer::getBelongsToJoinsPart() automatically LEFT JOINs every non-noJoin
        // BELONGS_TO / HAS_ONE relation when select is unset; reject case-variant collisions
        // (MariaDB Error 1066) and foreign-alias hijacks against those auto-joined aliases.
        /** @var array<string, string> $autoJoinedByLower */
        $autoJoinedByLower = [];

        foreach ($foreignEntityDefs->getRelationList() as $autoRel) {
            $autoRelType = $autoRel->getType();

            if (
                ($autoRelType === Entity::BELONGS_TO || $autoRelType === Entity::HAS_ONE) &&
                !$autoRel->getParam(RelationParam::NO_JOIN)
            ) {
                $autoJoinedByLower[strtolower($autoRel->getName())] = $autoRel->getName();
            }
        }

        foreach ($joinList as $join) {
            if (is_string($join)) {
                if ($join === '' || !$foreignEntityDefs->hasRelation($join)) {
                    return null;
                }

                $relDefs = $foreignEntityDefs->getRelation($join);

                if ($relDefs->getType() === Entity::BELONGS_TO_PARENT) {
                    return null;
                }

                $lowerJoin = strtolower($join);

                if (isset($usedAliases[$lowerJoin])) {
                    return null;
                }

                if (isset($autoJoinedByLower[$lowerJoin]) && $autoJoinedByLower[$lowerJoin] !== $join) {
                    return null;
                }

                if (
                    $relDefs->getType() === Entity::MANY_MANY &&
                    (
                        !$this->hasValidManyManyJoinMetadata($relDefs) ||
                        isset($usedAliases[$lowerJoin . 'middle']) ||
                        isset($autoJoinedByLower[$lowerJoin . 'middle'])
                    )
                ) {
                    return null;
                }

                $targetType = $relDefs->tryGetForeignEntityType();
                $targetEntityDefs = $targetType !== null ? $defs->tryGetEntity($targetType) : null;

                if ($targetEntityDefs === null) {
                    return null;
                }

                $usedAliases[$lowerJoin] = true;

                if ($relDefs->getType() === Entity::MANY_MANY) {
                    $usedAliases[$lowerJoin . 'middle'] = true;
                }

                $aliases[$join] = $targetEntityDefs;

                continue;
            }

            if (!is_array($join) || !isset($join[0]) || !is_string($join[0]) || $join[0] === '') {
                return null;
            }

            if (array_key_exists(1, $join) && $join[1] !== null && !is_string($join[1])) {
                return null;
            }

            if (array_key_exists(3, $join) && $join[3] !== null) {
                if (!is_array($join[3])) {
                    return null;
                }

                foreach ($join[3] as $optKey => $optValue) {
                    if ($optKey !== 'type' || ($optValue !== 'left' && $optValue !== JoinType::left)) {
                        return null;
                    }
                }
            }

            $target = $join[0];
            $alias = $join[1] ?? $target;

            if (
                !is_string($alias) ||
                $alias === '' ||
                preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $target) !== 1 ||
                preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $alias) !== 1
            ) {
                return null;
            }

            $lowerAlias = strtolower($alias);

            if (isset($usedAliases[$lowerAlias])) {
                return null;
            }

            $relDefs = null;

            if ($foreignEntityDefs->hasRelation($target)) {
                $relDefs = $foreignEntityDefs->getRelation($target);

                if ($relDefs->getType() === Entity::BELONGS_TO_PARENT) {
                    return null;
                }

                if (
                    $relDefs->getType() === Entity::MANY_MANY &&
                    (
                        !$this->hasValidManyManyJoinMetadata($relDefs) ||
                        isset($usedAliases[$lowerAlias . 'middle']) ||
                        isset($autoJoinedByLower[$lowerAlias . 'middle'])
                    )
                ) {
                    return null;
                }

                $targetType = $relDefs->tryGetForeignEntityType();
                $targetEntityDefs = $targetType !== null ? $defs->tryGetEntity($targetType) : null;

                if ($targetEntityDefs === null) {
                    return null;
                }
            } else {
                $targetEntityDefs = $defs->tryGetEntity($target);

                if ($targetEntityDefs === null) {
                    return null;
                }

                // Direct entity LEFT JOIN without ON condition produces invalid SQL.
                if (!array_key_exists(2, $join) || !is_array($join[2]) || $join[2] === []) {
                    return null;
                }
            }

            if (
                isset($autoJoinedByLower[$lowerAlias]) &&
                !($relDefs !== null && $target === $autoJoinedByLower[$lowerAlias] && $alias === $target)
            ) {
                return null;
            }

            $isManyMany = $relDefs !== null && $relDefs->getType() === Entity::MANY_MANY;

            if (array_key_exists(2, $join) && $join[2] !== null) {
                if (!is_array($join[2])) {
                    return null;
                }

                $conditionAliases = $aliases;
                $conditionAliases[$fromTable] = $foreignEntityDefs;

                // MANY_MANY appends join[2] conditions to the middle join BEFORE the distant table
                // alias is introduced, so only the middle alias (not the distant alias) is in scope.
                if (!$isManyMany) {
                    $conditionAliases[$alias] = $targetEntityDefs;
                } else {
                    $relationName = $relDefs->getParam('relationName');

                    if (is_string($relationName) && $relationName !== '') {
                        $middleDefs = $defs->tryGetEntity(ucfirst($relationName));

                        if ($middleDefs !== null) {
                            $conditionAliases[$alias . 'Middle'] = $middleDefs;
                        }
                    }
                }

                if (
                    !$this->isValidJoinConditionMap(
                        $join[2],
                        $foreignEntityDefs,
                        $targetEntityDefs,
                        $relDefs,
                        $conditionAliases,
                        0,
                    )
                ) {
                    return null;
                }
            }

            $usedAliases[$lowerAlias] = true;

            if ($isManyMany) {
                $usedAliases[$lowerAlias . 'middle'] = true;
            }

            $aliases[$alias] = $targetEntityDefs;
        }

        return $aliases;
    }

    private function toDbName(string $name): string
    {
        if ($name === '') {
            return '';
        }

        $name[0] = strtolower($name[0]);

        /** @var string $dbName */
        $dbName = preg_replace_callback(
            '/([A-Z])/',
            static fn (array $matches): string => '_' . strtolower($matches[1]),
            $name
        );

        return $dbName;
    }

    /**
     * @param array<mixed, mixed> $conditions
     * @param array<string, EntityDefs> $conditionAliases
     */
    private function isValidJoinConditionMap(
        array $conditions,
        EntityDefs $foreignEntityDefs,
        EntityDefs $targetEntityDefs,
        ?RelationDefs $relDefs,
        array $conditionAliases,
        int $depth,
    ): bool {
        if ($depth > self::MAX_ORDER_EXPRESSION_DEPTH) {
            return false;
        }

        foreach ($conditions as $leftKey => $right) {
            if (is_int($leftKey) || $leftKey === 'AND' || $leftKey === 'OR' || $leftKey === 'NOT') {
                if (!is_array($right) || $right === []) {
                    return false;
                }

                if (
                    !$this->isValidJoinConditionMap(
                        $right,
                        $foreignEntityDefs,
                        $targetEntityDefs,
                        $relDefs,
                        $conditionAliases,
                        $depth + 1,
                    )
                ) {
                    return false;
                }

                continue;
            }

            if ($leftKey === '' || trim($leftKey) !== $leftKey || $leftKey === 'EXISTS') {
                return false;
            }

            $isNotValue = str_ends_with($leftKey, ':');
            $rawLeft = $isNotValue ? substr($leftKey, 0, -1) : $leftKey;
            [$leftExpr, $operatorOrm] = QueryComposerUtil::splitWhereKey($rawLeft);

            if (
                $leftExpr === '' ||
                !in_array($operatorOrm, self::ALLOWED_JOIN_CONDITION_OPERATORS, true)
            ) {
                return false;
            }

            if (QueryComposerUtil::isComplexExpression($leftExpr)) {
                if (
                    !$this->isValidOrderExpression(
                        $leftExpr,
                        $foreignEntityDefs,
                        $conditionAliases,
                        $depth + 1,
                        false,
                    )
                ) {
                    return false;
                }
            } elseif ($relDefs !== null && $relDefs->getType() === Entity::MANY_MANY) {
                if (!$this->isValidManyManyMiddleColumn($relDefs, $leftExpr)) {
                    return false;
                }
            } elseif (!$this->isValidStorableDbAttribute($targetEntityDefs, $leftExpr)) {
                return false;
            }

            if ($isNotValue) {
                if (
                    !is_string($right) ||
                    $right === '' ||
                    !$this->isValidOrderExpression(
                        $right,
                        $foreignEntityDefs,
                        $conditionAliases,
                        $depth + 1,
                        false,
                    )
                ) {
                    return false;
                }

                continue;
            }

            if (is_array($right)) {
                if ($operatorOrm !== '=' && $operatorOrm !== '!=') {
                    return false;
                }

                foreach ($right as $item) {
                    if (!is_string($item) && !is_int($item) && !is_float($item) && !is_bool($item)) {
                        return false;
                    }
                }

                continue;
            }

            if ($right === null) {
                if ($operatorOrm !== '=' && $operatorOrm !== '!=') {
                    return false;
                }

                continue;
            }

            if (!is_string($right) && !is_int($right) && !is_float($right) && !is_bool($right)) {
                return false;
            }
        }

        return true;
    }

    private function isValidManyManyMiddleColumn(RelationDefs $relDefs, string $column): bool
    {
        if ($column === Attribute::ID || $column === Attribute::DELETED) {
            return true;
        }

        $midKeys = $relDefs->getParam('midKeys');

        if (is_array($midKeys) && in_array($column, $midKeys, true)) {
            return true;
        }

        $additionalColumns = $relDefs->getParam('additionalColumns');

        if (is_array($additionalColumns) && array_key_exists($column, $additionalColumns)) {
            return true;
        }

        $relationName = $relDefs->getParam('relationName');

        if (is_string($relationName) && $relationName !== '') {
            $middleDefs = $this->entityManager->getDefs()->tryGetEntity(ucfirst($relationName));

            if ($middleDefs !== null && $this->isValidStorableDbAttribute($middleDefs, $column)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, EntityDefs> $allowedJoinAliases
     */
    private function isValidOrderExpression(
        string $expr,
        EntityDefs $foreignEntityDefs,
        array $allowedJoinAliases,
        int $depth,
        bool $allowLiteral,
    ): bool {
        if ($depth > self::MAX_ORDER_EXPRESSION_DEPTH) {
            return false;
        }

        $expr = trim($expr);

        if ($expr === '') {
            return false;
        }

        if (
            QueryComposerUtil::isArgumentString($expr) ||
            QueryComposerUtil::isArgumentNumeric($expr) ||
            QueryComposerUtil::isArgumentBoolOrNull($expr)
        ) {
            return $allowLiteral;
        }

        if (str_contains($expr, ':')) {
            $colonPos = strpos($expr, ':');

            if ($colonPos === false || $colonPos === 0) {
                return false;
            }

            $function = substr($expr, 0, $colonPos);
            $rest = substr($expr, $colonPos + 1);

            if (!$this->isAllowedOrmFunction($function)) {
                return false;
            }

            if (!str_starts_with($rest, '(') || !str_ends_with($rest, ')')) {
                return false;
            }

            $inner = substr($rest, 1, -1);

            if (!$this->hasBalancedParentheses($inner)) {
                return false;
            }

            $args = QueryComposerUtil::parseArgumentListFromFunctionContent($inner);

            if (!$this->hasValidOrmFunctionArgs($function, $args)) {
                return false;
            }

            foreach ($args as $arg) {
                if (!$this->isValidOrderExpression($arg, $foreignEntityDefs, $allowedJoinAliases, $depth + 1, true)) {
                    return false;
                }
            }

            return true;
        }

        if (str_contains($expr, '.')) {
            if (substr_count($expr, '.') !== 1) {
                return false;
            }

            [$alias, $column] = explode('.', $expr, 2);

            if ($alias === '' || $column === '' || !array_key_exists($alias, $allowedJoinAliases)) {
                return false;
            }

            return $this->isValidStorableDbAttribute($allowedJoinAliases[$alias], $column);
        }

        return $this->isValidStorableDbAttribute($foreignEntityDefs, $expr);
    }

    /**
     * @param string[] $args
     */
    private function hasValidOrmFunctionArgs(string $function, array $args): bool
    {
        $upper = strtoupper($function);
        $argCount = count($args);

        if ($upper === 'NOW') {
            return $argCount === 0;
        }

        if ($argCount === 0) {
            return false;
        }

        if (
            in_array($upper, self::EXACT_ONE_ARG_ORM_FUNCTIONS, true) ||
            preg_match('/^(?:YEAR|QUARTER)_(?:[0-9]|1[01])$/', $upper) === 1
        ) {
            if ($argCount !== 1) {
                return false;
            }

            if ($upper === 'CURRENCY_RATE') {
                return QueryComposerUtil::isArgumentString(trim($args[0]));
            }

            return true;
        }

        if ($upper === 'ROUND') {
            return $argCount <= 2;
        }

        if (
            (
                in_array($upper, Functions::COMPARISON_FUNCTION_LIST, true) ||
                in_array($upper, self::EXACT_TWO_ARG_ORM_FUNCTIONS, true)
            ) &&
            $argCount !== 2
        ) {
            return false;
        }

        if (in_array($upper, self::EXACT_THREE_ARG_ORM_FUNCTIONS, true) && $argCount !== 3) {
            return false;
        }

        if (
            (
                in_array($upper, Functions::MATH_OPERATION_FUNCTION_LIST, true) ||
                in_array($upper, self::MIN_TWO_ARG_ORM_FUNCTIONS, true)
            ) &&
            $argCount < 2
        ) {
            return false;
        }

        if (in_array($upper, self::MIN_THREE_ARG_ORM_FUNCTIONS, true) && $argCount < 3) {
            return false;
        }

        if ($upper === 'TZ') {
            $offsetRaw = trim($args[1]);

            if (str_starts_with($offsetRaw, '\'') && str_ends_with($offsetRaw, '\'') && strlen($offsetRaw) >= 2) {
                $offsetRaw = substr($offsetRaw, 1, -1);
            }

            if (!is_numeric($offsetRaw)) {
                return false;
            }

            $offset = (float) $offsetRaw;

            if (!is_finite($offset) || abs($offset) > 24) {
                return false;
            }
        }

        return true;
    }

    private function isValidStorableDbAttribute(EntityDefs $entityDefs, string $attribute): bool
    {
        $attrDefs = $entityDefs->tryGetAttribute($attribute);

        return $attrDefs !== null &&
            !$attrDefs->isNotStorable() &&
            $attrDefs->getType() !== AttributeType::FOREIGN &&
            $this->isDbSourceAttribute($attrDefs) &&
            empty($attrDefs->getParam('select')) &&
            empty($attrDefs->getParam('selectForeign'));
    }

    private function isAllowedOrmFunction(string $function): bool
    {
        if (in_array(strtoupper($function), self::DISALLOWED_ORDER_FUNCTIONS, true)) {
            return false;
        }

        // Built-in ORM functions take precedence over converter maps (matching BaseQueryComposer).
        if (in_array($function, Functions::FUNCTION_LIST, true)) {
            return true;
        }

        $platform = $this->resolveCurrentOrmPlatform();

        if ($platform !== null) {
            $platformMap = $this->metadata->get(['app', 'orm', 'platforms', $platform, 'functionConverterClassNameMap']);

            if (is_array($platformMap) && array_key_exists($function, $platformMap)) {
                return $function === strtoupper($function) &&
                    is_string($platformMap[$function]) &&
                    $platformMap[$function] !== '';
            }

            $legacyMap = $this->metadata->get(['app', 'orm', 'functionConverterClassNameMap_' . $platform]);

            if (is_array($legacyMap) && array_key_exists($function, $legacyMap)) {
                return $function === strtoupper($function) &&
                    is_string($legacyMap[$function]) &&
                    $legacyMap[$function] !== '';
            }

            // When a platform/legacy converter map is present, respect removals (e.g. via unset.json)
            // instead of blindly falling back to hardcoded EXTRA_ORM_FUNCTIONS.
            if (is_array($platformMap) || is_array($legacyMap)) {
                return false;
            }
        }

        return in_array($function, self::EXTRA_ORM_FUNCTIONS, true);
    }

    private function hasValidManyManyJoinMetadata(RelationDefs $relDefs): bool
    {
        $relationName = $relDefs->getParam('relationName');

        if (!is_string($relationName) || $relationName === '') {
            return false;
        }

        $midKeys = $relDefs->getParam('midKeys');

        return is_array($midKeys) &&
            count($midKeys) >= 2 &&
            is_string($midKeys[0] ?? null) &&
            $midKeys[0] !== '' &&
            is_string($midKeys[1] ?? null) &&
            $midKeys[1] !== '';
    }

    private function resolveCurrentOrmPlatform(): ?string
    {
        try {
            $pdo = $this->entityManager->getPDO();
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable) {
            return null;
        }

        if (!is_string($driver) || $driver === '') {
            return null;
        }

        return match (strtolower($driver)) {
            'mysql' => 'Mysql',
            'pgsql' => 'Postgresql',
            default => ucfirst(strtolower($driver)),
        };
    }

    private function hasBalancedParentheses(string $content): bool
    {
        $depth = 0;
        $inString = false;
        $isSingleQuote = false;
        $isEscaped = false;
        $len = strlen($content);

        for ($i = 0; $i < $len; $i++) {
            $ch = $content[$i];

            if ($inString) {
                if ($isEscaped) {
                    $isEscaped = false;

                    continue;
                }

                if ($ch === '\\') {
                    $isEscaped = true;

                    continue;
                }

                if (($isSingleQuote && $ch === "'") || (!$isSingleQuote && $ch === '"')) {
                    $inString = false;
                }

                continue;
            }

            if ($ch === "'") {
                $inString = true;
                $isSingleQuote = true;

                continue;
            }

            if ($ch === '"') {
                $inString = true;
                $isSingleQuote = false;

                continue;
            }

            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;

                if ($depth < 0) {
                    return false;
                }
            }
        }

        return !$inString && $depth === 0;
    }

    /**
     * @return WeakMap<EntityManager, array{visited: array<string, true>, inProgress: array<string, true>}>
     */
    private static function getActiveRestoreMap(): WeakMap
    {
        if (self::$activeRestoreMap === null) {
            /** @var WeakMap<EntityManager, array{visited: array<string, true>, inProgress: array<string, true>}> $map */
            $map = new WeakMap();
            self::$activeRestoreMap = $map;
        }

        return self::$activeRestoreMap;
    }

    private function buildVisitKey(Entity $entity): ?string
    {
        if (!$entity->hasId()) {
            return null;
        }

        try {
            $id = $entity->getId();
        } catch (RuntimeException) {
            return null;
        }

        return $id !== '' ? $entity->getEntityType() . ':' . $id : null;
    }

    /**
     * @param array<string, true> $visited
     */
    private function isVisited(string $visitKey, array $visited): bool
    {
        if (isset($visited[$visitKey])) {
            return true;
        }

        $map = self::getActiveRestoreMap();

        return isset($map[$this->entityManager]['visited'][$visitKey]);
    }

    /**
     * @param array<string, true> $visited
     */
    private function markVisited(string $visitKey, array &$visited): void
    {
        $visited[$visitKey] = true;

        $map = self::getActiveRestoreMap();

        if (isset($map[$this->entityManager])) {
            $state = $map[$this->entityManager];
            $state['visited'][$visitKey] = true;
            $map[$this->entityManager] = $state;
        }
    }

    private function isInProgress(string $visitKey): bool
    {
        $map = self::getActiveRestoreMap();

        return isset($map[$this->entityManager]['inProgress'][$visitKey]);
    }

    private function setInProgress(string $visitKey, bool $active): void
    {
        $map = self::getActiveRestoreMap();

        if (!isset($map[$this->entityManager])) {
            return;
        }

        $state = $map[$this->entityManager];

        if ($active) {
            $state['inProgress'][$visitKey] = true;
        } else {
            unset($state['inProgress'][$visitKey]);
        }

        $map[$this->entityManager] = $state;
    }

    private function getModifiedAt(Entity $entity): ?DateTime
    {
        $modifiedAtString = $entity->get(Field::MODIFIED_AT);

        return $modifiedAtString ? DateTime::fromString($modifiedAtString) : null;
    }
}
