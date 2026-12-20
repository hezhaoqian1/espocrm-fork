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
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\Functions;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;
use Espo\ORM\Repository\Util;
use Espo\ORM\Type\AttributeType;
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
            ->from($foreignEntityType)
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

            $fieldType = $fieldDef['type'] ?? null;

            if (!is_string($fieldType) || $fieldType === '') {
                continue;
            }

            $fieldTypeDefs = $this->metadata->get(['fields', $fieldType]);

            if (!is_array($fieldTypeDefs)) {
                continue;
            }

            $naming = is_string($fieldTypeDefs['naming'] ?? null)
                ? $fieldTypeDefs['naming']
                : 'suffix';

            foreach (['actualFields', 'notActualFields'] as $listKey) {
                $partList = $fieldTypeDefs[$listKey] ?? null;

                if (!is_array($partList)) {
                    continue;
                }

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
        // Reject legacy raw SQL strings/keys; BaseQueryComposer interpolates them verbatim.
        if (!is_array($orderParam) || isset($orderParam['sql'])) {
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

        return true;
    }

    /**
     * Extract validated join aliases declared by the custom order spec's leftJoins / joins.
     * Returns null if any join definition is malformed or references an unjoinable/missing target.
     *
     * @param array<mixed, mixed> $orderParam
     * @return ?array<string, EntityDefs>
     */
    private function extractAllowedJoinAliases(array $orderParam, EntityDefs $foreignEntityDefs): ?array
    {
        /** @var array<string, EntityDefs> $aliases */
        $aliases = [];
        $defs = $this->entityManager->getDefs();

        foreach (['leftJoins', 'joins'] as $joinKey) {
            if (!array_key_exists($joinKey, $orderParam)) {
                continue;
            }

            $joinList = $orderParam[$joinKey];

            if (!is_array($joinList)) {
                return null;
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

                    $targetType = $relDefs->tryGetForeignEntityType();
                    $targetEntityDefs = $targetType !== null ? $defs->tryGetEntity($targetType) : null;

                    if ($targetEntityDefs === null) {
                        return null;
                    }

                    $aliases[$join] = $targetEntityDefs;

                    continue;
                }

                if (!is_array($join) || !isset($join[0]) || !is_string($join[0]) || $join[0] === '') {
                    return null;
                }

                if (isset($join[3]) && is_array($join[3]) && !empty($join[3]['onlyMiddle'])) {
                    return null;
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

                if ($foreignEntityDefs->hasRelation($target)) {
                    $relDefs = $foreignEntityDefs->getRelation($target);

                    if ($relDefs->getType() === Entity::BELONGS_TO_PARENT) {
                        return null;
                    }

                    $targetType = $relDefs->tryGetForeignEntityType();
                    $targetEntityDefs = $targetType !== null ? $defs->tryGetEntity($targetType) : null;

                    if ($targetEntityDefs === null) {
                        return null;
                    }

                    $aliases[$alias] = $targetEntityDefs;

                    continue;
                }

                $targetEntityDefs = $defs->tryGetEntity($target);

                if ($targetEntityDefs === null) {
                    return null;
                }

                $aliases[$alias] = $targetEntityDefs;
            }
        }

        return $aliases;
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

            if ($args === []) {
                return $function === 'NOW';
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

    private function isValidStorableDbAttribute(EntityDefs $entityDefs, string $attribute): bool
    {
        $attrDefs = $entityDefs->tryGetAttribute($attribute);

        return $attrDefs !== null &&
            !$attrDefs->isNotStorable() &&
            $attrDefs->getType() !== AttributeType::FOREIGN &&
            $this->isDbSourceAttribute($attrDefs);
    }

    private function isAllowedOrmFunction(string $function): bool
    {
        if (
            in_array($function, Functions::FUNCTION_LIST, true) ||
            in_array($function, self::EXTRA_ORM_FUNCTIONS, true)
        ) {
            return true;
        }

        $platforms = $this->metadata->get(['app', 'orm', 'platforms']);

        if (is_array($platforms)) {
            foreach ($platforms as $platformConfig) {
                if (
                    is_array($platformConfig) &&
                    isset($platformConfig['functionConverterClassNameMap']) &&
                    is_array($platformConfig['functionConverterClassNameMap']) &&
                    array_key_exists($function, $platformConfig['functionConverterClassNameMap'])
                ) {
                    return true;
                }
            }
        }

        return false;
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
