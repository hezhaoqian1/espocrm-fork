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

namespace Espo\Core\Select\Where;

use Espo\Core\Select\Where\Item\Type;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\EntityManager;
use Espo\ORM\Entity;
use Espo\ORM\BaseEntity;
use Espo\ORM\Query\SelectBuilder as QueryBuilder;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;
use Espo\ORM\Type\RelationType;
use RuntimeException;

/**
 * Scans where items.
 */
class Scanner
{
    /** @var array<string, Entity> */
    private array $seedHash = [];

    /** @var string[] */
    private $nestingTypeList = [
        Type::OR,
        Type::AND,
    ];

    /** @var string[] */
    private array $subQueryTypeList = [
        Type::SUBQUERY_IN,
        Type::SUBQUERY_NOT_IN,
        Type::NOT,
    ];

    /** @var string[] */
    private array $arrayTypeList = [
        Type::ARRAY_ANY_OF,
        Type::ARRAY_NONE_OF,
        Type::ARRAY_IS_EMPTY,
        Type::ARRAY_IS_NOT_EMPTY,
        Type::ARRAY_ALL_OF,
    ];

    public function __construct(private EntityManager $entityManager)
    {}

    /**
     * Check whether at least one has-many link appears in the where-clause.
     *
     * @since 9.0.0
     */
    public function hasRelatedMany(string $entityType, Item $item): bool
    {
        $type = $item->getType();

        if (in_array($type, $this->subQueryTypeList)) {
            return false;
        }

        if (in_array($type, $this->nestingTypeList)) {
            foreach ($item->getItemList() as $subItem) {
                if ($this->hasRelatedMany($entityType, $subItem)) {
                    return true;
                }
            }

            return false;
        }

        $attribute = $this->normalizeAttribute($item);

        if (!$attribute) {
            return false;
        }

        $seed = $this->getSeed($entityType);


        foreach (QueryComposerUtil::getAllAttributesFromComplexExpression($attribute) as $expr) {
            if (!str_contains($expr, '.')) {
                continue;
            }

            [$link,] = explode('.', $expr);
            $link = trim($link);

            if ($link === '' || !$seed->hasRelation($link)) {
                continue;
            }

            $isMany = in_array($seed->getRelationType($link), [
                RelationType::HAS_MANY,
                RelationType::MANY_MANY,
                RelationType::HAS_CHILDREN,
            ]);

            if ($isMany) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks whether the attribute is present. Sub-queries are not checked.
     * @return bool
     * @since 10.1.5
     */
    public function hasAttribute(Item $item, string $attribute): bool
    {
        if (in_array($item->getType(), $this->nestingTypeList)) {
            foreach ($item->getItemList() as $subItem) {
                if ($this->hasAttribute($subItem, $attribute)) {
                    return true;
                }
            }

            return false;
        }

        return $item->getAttribute() === $attribute;
    }

    /**
     * Collect deduplicated relation names that `apply()` will left-join for `$item` (top-level, excluding sub-queries).
     *
     * @return list<string>
     */
    public function getJoinedRelationList(string $entityType, Item $item): array
    {
        /** @var array<string, true> $links */
        $links = [];

        $this->collectJoinedRelationsFromItem($item, $entityType, $links);

        return array_keys($links);
    }

    /**
     * Apply needed joins to a query builder.
     *
     * @param ?callable(string, string): ?array<string|int, mixed> $joinConditionResolver
     */
    public function apply(
        QueryBuilder $queryBuilder,
        Item $item,
        ?callable $joinConditionResolver = null,
    ): void {

        $entityType = $queryBuilder->build()->getFrom();

        if (!$entityType) {
            throw new RuntimeException("No entity type.");
        }

        /** @var array<string, true> $processedLinks */
        $processedLinks = [];

        $this->applyLeftJoinsFromItem(
            $queryBuilder,
            $item,
            $entityType,
            $joinConditionResolver,
            $processedLinks,
        );
    }

    /**
     * @param ?callable(string, string): ?array<string|int, mixed> $joinConditionResolver
     * @param array<string, true> $processedLinks
     */
    private function applyLeftJoinsFromItem(
        QueryBuilder $queryBuilder,
        Item $item,
        string $entityType,
        ?callable $joinConditionResolver,
        array &$processedLinks,
    ): void {

        $type = $item->getType();
        $value = $item->getValue();

        if (in_array($type, $this->subQueryTypeList) || in_array($type, $this->arrayTypeList, true)) {
            return;
        }

        if (in_array($type, $this->nestingTypeList)) {
            if (!is_array($value)) {
                return;
            }

            foreach ($value as $subItem) {
                $this->applyLeftJoinsFromItem(
                    $queryBuilder,
                    Item::fromRaw($subItem),
                    $entityType,
                    $joinConditionResolver,
                    $processedLinks,
                );
            }

            return;
        }

        $attribute = $this->normalizeAttribute($item);

        if (!$attribute) {
            return;
        }

        $this->applyLeftJoinsFromAttribute(
            $queryBuilder,
            $attribute,
            $entityType,
            $joinConditionResolver,
            $processedLinks,
        );
    }

    /**
     * @param array<string, true> $links
     */
    private function collectJoinedRelationsFromItem(Item $item, string $entityType, array &$links): void
    {
        $type = $item->getType();
        $value = $item->getValue();

        if (in_array($type, $this->subQueryTypeList) || in_array($type, $this->arrayTypeList, true)) {
            return;
        }

        if (in_array($type, $this->nestingTypeList)) {
            if (!is_array($value)) {
                return;
            }

            foreach ($value as $subItem) {
                $this->collectJoinedRelationsFromItem(Item::fromRaw($subItem), $entityType, $links);
            }

            return;
        }

        $attribute = $this->normalizeAttribute($item);

        if (!$attribute) {
            return;
        }

        $this->collectJoinedRelationsFromAttribute($attribute, $entityType, $links);
    }

    /**
     * @param array<string, true> $links
     */
    private function collectJoinedRelationsFromAttribute(string $attribute, string $entityType, array &$links): void
    {
        if (str_contains($attribute, ':')) {
            $argumentList = QueryComposerUtil::getAllAttributesFromComplexExpression($attribute);

            foreach ($argumentList as $argument) {
                if (str_contains($argument, ':')) {
                    continue;
                }

                $link = $this->resolveLeafAttributeRelation($argument, $entityType);

                if ($link !== null) {
                    $links[$link] = true;
                }
            }

            return;
        }

        $link = $this->resolveLeafAttributeRelation($attribute, $entityType);

        if ($link !== null) {
            $links[$link] = true;
        }
    }

    private function normalizeAttribute(Item $item): ?string
    {
        $attribute = $item->getAttribute();

        if (!$attribute) {
            return null;
        }

        $attribute = trim($attribute);

        if ($item->getType() === Type::EXPRESSION && str_ends_with($attribute, ':')) {
            $attribute = trim(substr($attribute, 0, -1));
        }

        return $attribute !== '' ? $attribute : null;
    }

    /**
     * @param ?callable(string, string): ?array<string|int, mixed> $joinConditionResolver
     * @param array<string, true> $processedLinks
     */
    private function applyLeftJoinsFromAttribute(
        QueryBuilder $queryBuilder,
        string $attribute,
        string $entityType,
        ?callable $joinConditionResolver,
        array &$processedLinks,
    ): void {

        if (str_contains($attribute, ':')) {
            $argumentList = QueryComposerUtil::getAllAttributesFromComplexExpression($attribute);

            foreach ($argumentList as $argument) {
                if (str_contains($argument, ':')) {
                    continue;
                }

                $this->applyLeftJoinsFromLeafAttribute(
                    $queryBuilder,
                    $argument,
                    $entityType,
                    $joinConditionResolver,
                    $processedLinks,
                );
            }

            return;
        }

        $this->applyLeftJoinsFromLeafAttribute(
            $queryBuilder,
            $attribute,
            $entityType,
            $joinConditionResolver,
            $processedLinks,
        );
    }

    /**
     * @param ?callable(string, string): ?array<string|int, mixed> $joinConditionResolver
     * @param array<string, true> $processedLinks
     */
    private function applyLeftJoinsFromLeafAttribute(
        QueryBuilder $queryBuilder,
        string $attribute,
        string $entityType,
        ?callable $joinConditionResolver,
        array &$processedLinks,
    ): void {

        $link = $this->resolveLeafAttributeRelation($attribute, $entityType);

        if ($link === null || isset($processedLinks[$link])) {
            return;
        }

        $processedLinks[$link] = true;

        if ($joinConditionResolver !== null) {
            $conditions = $joinConditionResolver($entityType, $link);

            if ($conditions !== null) {
                $queryBuilder->leftJoin($link, null, $conditions);

                return;
            }
        }

        $queryBuilder->leftJoin($link);
    }

    private function resolveLeafAttributeRelation(string $attribute, string $entityType): ?string
    {
        $attribute = trim($attribute);

        if ($attribute === '') {
            return null;
        }

        $seed = $this->getSeed($entityType);

        if (str_contains($attribute, '.')) {
            [$link,] = explode('.', $attribute);
            $link = trim($link);

            return $link !== '' && $seed->hasRelation($link) ? $link : null;
        }

        $attributeType = $seed->getAttributeType($attribute);

        if ($attributeType === Entity::FOREIGN) {
            $relation = $this->getAttributeParam($seed, $attribute, AttributeParam::RELATION);

            return is_string($relation) && $relation !== '' ? $relation : null;
        }

        return null;
    }

    private function getSeed(string $entityType): Entity
    {
        if (!isset($this->seedHash[$entityType])) {
            $this->seedHash[$entityType] = $this->entityManager->getNewEntity($entityType);
        }

        return $this->seedHash[$entityType];
    }

    /**
     * @return mixed
     * @noinspection PhpSameParameterValueInspection
     */
    private function getAttributeParam(Entity $entity, string $attribute, string $param)
    {
        if ($entity instanceof BaseEntity) {
            return $entity->getAttributeParam($attribute, $param);
        }

        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entity->getEntityType());

        if (!$entityDefs->hasAttribute($attribute)) {
            return null;
        }

        return $entityDefs->getAttribute($attribute)->getParam($param);
    }
}
