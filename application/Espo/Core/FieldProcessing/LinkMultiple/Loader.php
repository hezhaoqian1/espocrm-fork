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

namespace Espo\Core\FieldProcessing\LinkMultiple;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader as LoaderInterface;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;
use Espo\ORM\Type\AttributeType;
use PDO;
use stdClass;

/**
 * @implements LoaderInterface<Entity>
 * @implements BatchLoader<Entity>
 */
class Loader implements LoaderInterface, BatchLoader
{
    private const int BATCH_SIZE = 500;
    private const string OWNER_ID_ALIAS = '__ownerId';

    /** @var array<string, string[]> */
    private array $fieldListCacheMap = [];

    public function __construct(
        private OrmDefs $ormDefs,
        private ?EntityManager $entityManager = null,
    ) {}

    public function process(Entity $entity, Params $params): void
    {
        if (!$entity instanceof CoreEntity) {
            return;
        }

        $entityType = $entity->getEntityType();

        foreach ($this->getFieldList($entityType) as $field) {
            $entity->loadLinkMultipleField($field);
        }
    }

    /**
     * @param Entity[] $entityList
     */
    public function processBatch(array $entityList, Params $params): void
    {
        if ($entityList === []) {
            return;
        }

        if ($this->entityManager === null) {
            foreach ($entityList as $entity) {
                $this->process($entity, $params);
            }

            return;
        }

        /** @var array<string, list<CoreEntity>> $grouped */
        $grouped = [];

        foreach ($entityList as $entity) {
            if (!$entity instanceof CoreEntity) {
                continue;
            }

            $grouped[$entity->getEntityType()][] = $entity;
        }

        foreach ($grouped as $entityType => $entities) {
            if (!$this->ormDefs->hasEntity($entityType)) {
                continue;
            }

            $entityDefs = $this->ormDefs->getEntity($entityType);

            foreach ($this->getFieldList($entityType) as $field) {
                /** @var list<CoreEntity> $entitiesToLoad */
                $entitiesToLoad = [];

                foreach ($entities as $entity) {
                    if (!$entity->hasId() || !$entity->hasLinkMultipleField($field)) {
                        continue;
                    }

                    $rawId = $entity->get(Attribute::ID);

                    if ((!is_string($rawId) && !is_int($rawId)) || (string) $rawId === '') {
                        continue;
                    }

                    $entitiesToLoad[] = $entity;
                }

                if ($entitiesToLoad === []) {
                    continue;
                }

                $this->loadFieldBatch($entityDefs, $entitiesToLoad, $field);
            }
        }
    }

    /**
     * @param CoreEntity[] $entitiesToLoad
     */
    private function loadFieldBatch(EntityDefs $entityDefs, array $entitiesToLoad, string $field): void
    {
        if ($this->entityManager === null) {
            $this->fallbackPerEntity($entitiesToLoad, $field);

            return;
        }

        $entityType = $entityDefs->getName();
        $relationDefs = $entityDefs->getRelation($field);
        $relType = $relationDefs->getType();
        $foreignEntityType = $relationDefs->tryGetForeignEntityType();

        if (
            !$foreignEntityType ||
            !$this->ormDefs->hasEntity($foreignEntityType) ||
            !in_array($relType, [Entity::MANY_MANY, Entity::HAS_MANY, Entity::HAS_CHILDREN], true)
        ) {
            $this->fallbackPerEntity($entitiesToLoad, $field);

            return;
        }

        $middleName = null;

        if ($relType === Entity::MANY_MANY) {
            $rawMiddleName = $relationDefs->getParam(RelationParam::RELATION_NAME);

            if (!is_string($rawMiddleName) || $rawMiddleName === '') {
                $this->fallbackPerEntity($entitiesToLoad, $field);

                return;
            }

            $middleName = $rawMiddleName;
        }

        $foreignEntityDefs = $this->ormDefs->getEntity($foreignEntityType);

        $key = $relationDefs->hasKey() ? $relationDefs->getKey() : Attribute::ID;

        /** @var array<string, string> $ownerKeyMap */
        $ownerKeyMap = [];

        foreach ($entitiesToLoad as $entity) {
            $ownerKey = $entity->get($key);

            if ((!is_string($ownerKey) && !is_int($ownerKey)) || (string) $ownerKey === '') {
                continue;
            }

            $ownerKeyStr = (string) $ownerKey;
            $ownerKeyMapKey = "\0" . $ownerKeyStr;

            if (!isset($ownerKeyMap[$ownerKeyMapKey])) {
                $ownerKeyMap[$ownerKeyMapKey] = $ownerKeyStr;
            }
        }

        $hasType = $entityDefs->hasAttribute($field . 'Types');
        $columns = $this->getColumnsFromDefs($entityDefs, $foreignEntityDefs, $field);

        if ($ownerKeyMap === []) {
            foreach ($entitiesToLoad as $entity) {
                $entity->setLinkMultipleFieldData(
                    $field,
                    [],
                    (object) [],
                    $hasType ? (object) [] : null,
                    $columns !== [] ? (object) [] : null,
                );
            }

            return;
        }

        $fromAlias = lcfirst($foreignEntityType);
        $middleAlias = $middleName !== null ? lcfirst($middleName) : '';

        if ($middleName !== null && $middleAlias === $fromAlias) {
            $middleAlias .= 'Middle';
        }

        /** @var array<string, string> $attrToMiddleCol */
        $attrToMiddleCol = [];

        if ($relType === Entity::MANY_MANY) {
            $foreign = $relationDefs->tryGetForeignRelationName();

            if ($foreign !== null && $foreignEntityDefs->hasRelation($foreign)) {
                $colAttrMap = $foreignEntityDefs->getRelation($foreign)->getParam('columnAttributeMap');

                if (is_array($colAttrMap)) {
                    foreach ($colAttrMap as $col => $attr) {
                        if (is_string($col) && is_string($attr)) {
                            $attrToMiddleCol[$attr] = $middleAlias . '.' . $col;
                        }
                    }
                }
            }
        }

        $dependeeAttributes = $this->collectDependeeAttributes($foreignEntityDefs, $hasType, $columns, $attrToMiddleCol);

        if (
            $this->hasPhpComputedSelectAttribute(
                $foreignEntityDefs,
                $hasType,
                $columns,
                $dependeeAttributes,
                $attrToMiddleCol,
            )
        ) {
            $this->fallbackPerEntity($entitiesToLoad, $field);

            return;
        }

        $selectAttributes = [Attribute::ID];

        if ($foreignEntityDefs->hasAttribute(Field::NAME)) {
            $selectAttributes[] = Field::NAME;
        }

        if ($hasType) {
            $selectAttributes[] = 'type';
        }

        foreach ($columns as $foreignAttribute) {
            if (!in_array($foreignAttribute, $selectAttributes, true)) {
                $selectAttributes[] = $foreignAttribute;
            }
        }

        $orderParams = $this->getRelationOrderParams($entityDefs, $relationDefs, $foreignEntityDefs, $field);
        $orderBy = $orderParams['orderBy'] ?? null;
        $order = $orderParams['order'] ?? null;

        if (is_string($order)) {
            $order = strtoupper($order);

            if ($order !== Order::ASC && $order !== Order::DESC) {
                $order = Order::ASC;
            }
        }

        if ($orderBy !== null) {
            $orderBy = $this->applyRelationAliasToOrderBy(
                $orderBy,
                $relType === Entity::MANY_MANY ? $middleAlias : null,
                $relType === Entity::MANY_MANY ? $attrToMiddleCol : [],
            );
        }

        if (
            is_string($orderBy) &&
            !in_array($orderBy, $selectAttributes, true) &&
            !str_contains($orderBy, '.') &&
            $foreignEntityDefs->hasAttribute($orderBy)
        ) {
            $selectAttributes[] = $orderBy;
        }

        /** @var array<int, Selection|string> $selectItems */
        $selectItems = [];

        foreach ($selectAttributes as $attr) {
            if ($relType === Entity::MANY_MANY && isset($attrToMiddleCol[$attr])) {
                $selectItems[] = Selection::create(Expression::column($attrToMiddleCol[$attr]), $attr);

                continue;
            }

            $selectItems[] = $attr;
        }

        $foreignKey = $this->resolveForeignKey($entityType, $relationDefs, $relType, $foreignEntityDefs);
        $foreignType = $this->resolveForeignType($relationDefs);
        $nearKey = $relationDefs->hasMidKey() ? $relationDefs->getMidKey() : lcfirst($entityType) . 'Id';
        $distantKey = $relationDefs->hasForeignMidKey()
            ? $relationDefs->getForeignMidKey()
            : lcfirst($foreignEntityType) . 'Id';

        $ownerSelectExpr = $relType === Entity::MANY_MANY
            ? Selection::create(Expression::column($middleAlias . '.' . $nearKey), self::OWNER_ID_ALIAS)
            : Selection::create(Expression::column($foreignKey), self::OWNER_ID_ALIAS);

        $selectItems[] = $ownerSelectExpr;

        $relationConditions = $relationDefs->getParam(RelationParam::CONDITIONS);

        $foreignPrototype = $this->entityManager->getEntityFactory()->create($foreignEntityType);

        /** @var array<string, true> $boolAttrMap */
        $boolAttrMap = [];
        $hydrateAttrs = array_values(array_unique(array_merge(
            [Field::NAME],
            $hasType ? ['type'] : [],
            array_values($columns),
            $dependeeAttributes,
        )));

        foreach ($hydrateAttrs as $attr) {
            if (
                $foreignEntityDefs->hasAttribute($attr) &&
                $foreignEntityDefs->getAttribute($attr)->getType() === AttributeType::BOOL
            ) {
                $boolAttrMap[$attr] = true;
            }
        }

        /**
         * @var array<string, array{
         *     ids: list<string>,
         *     names: stdClass,
         *     types: stdClass,
         *     columns: stdClass,
         * }> $groupedRows
         */
        $groupedRows = [];

        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach (array_chunk(array_values($ownerKeyMap), self::BATCH_SIZE) as $chunk) {
            /** @var array<string, string> $chunkOwnerKeyMap */
            $chunkOwnerKeyMap = [];
            /** @var array<string, list<string>> $chunkFoldedOwnerKeyMap */
            $chunkFoldedOwnerKeyMap = [];

            foreach ($chunk as $chunkOwnerKey) {
                $chunkOwnerKeyMap["\0" . $chunkOwnerKey] = $chunkOwnerKey;
                $chunkFoldedOwnerKeyMap["\0" . mb_strtolower(rtrim($chunkOwnerKey, ' '), 'UTF-8')][] = $chunkOwnerKey;
            }

            $selectBuilder = $queryBuilder
                ->select()
                ->from($foreignEntityType, $fromAlias)
                ->select($selectItems);

            if ($relType === Entity::MANY_MANY) {
                $joinWhere = [
                    $distantKey . ':' => $foreignKey,
                    $nearKey => $chunk,
                    Attribute::DELETED => false,
                ];

                if (is_array($relationConditions) && $relationConditions !== []) {
                    $prefixedConditions = $this->prefixRelationConditions($relationConditions, $middleAlias);

                    if ($prefixedConditions !== []) {
                        $joinWhere[] = $prefixedConditions;
                    }
                }

                $selectBuilder->join(ucfirst((string) $middleName), $middleAlias, $joinWhere);
            } else {
                $selectBuilder->where([$foreignKey => $chunk]);

                if ($relType === Entity::HAS_CHILDREN) {
                    $selectBuilder->where([$foreignType => $entityType]);
                }

                if (is_array($relationConditions) && $relationConditions !== []) {
                    $selectBuilder->where($relationConditions);
                }
            }

            if ($orderBy !== null && $orderBy !== []) {
                /** @var string|non-empty-array<int, string[]> $orderByParam */
                $orderByParam = $orderBy;
                $selectBuilder->order($orderByParam, $order);
            }

            $sth = $queryExecutor->execute($selectBuilder->build());

            while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                $rawOwnerId = $row[self::OWNER_ID_ALIAS] ?? null;
                $rawId = $row[Attribute::ID] ?? null;

                if (
                    (!is_string($rawOwnerId) && !is_int($rawOwnerId)) ||
                    (!is_string($rawId) && !is_int($rawId))
                ) {
                    continue;
                }

                $ownerId = (string) $rawOwnerId;
                $id = (string) $rawId;

                if ($ownerId === '' || $id === '') {
                    continue;
                }

                $matchedOwnerKey = $this->resolveMatchedEntityKey($ownerId, $chunkOwnerKeyMap, $chunkFoldedOwnerKeyMap);

                if ($matchedOwnerKey === null) {
                    continue;
                }

                if (!isset($groupedRows[$matchedOwnerKey])) {
                    $groupedRows[$matchedOwnerKey] = [
                        'ids' => [],
                        'names' => (object) [],
                        'types' => (object) [],
                        'columns' => (object) [],
                    ];
                }

                $rowEntity = clone $foreignPrototype;
                $rowValues = [Attribute::ID => $id];

                foreach ($hydrateAttrs as $attr) {
                    if (!array_key_exists($attr, $row)) {
                        continue;
                    }

                    $value = $row[$attr];

                    if (isset($boolAttrMap[$attr])) {
                        $value = self::normalizeBool($value);
                    }

                    $rowValues[$attr] = $value;
                }

                $rowEntity->setMultiple($rowValues);
                $rowEntity->setAsFetched();

                $groupedRows[$matchedOwnerKey]['ids'][] = $id;
                $groupedRows[$matchedOwnerKey]['names']->$id = $rowEntity->get(Field::NAME);

                if ($hasType) {
                    $groupedRows[$matchedOwnerKey]['types']->$id = $rowEntity->get('type');
                }

                if ($columns !== []) {
                    $colObj = (object) [];

                    foreach ($columns as $column => $foreignAttribute) {
                        $colObj->$column = $rowEntity->get($foreignAttribute);
                    }

                    $groupedRows[$matchedOwnerKey]['columns']->$id = $colObj;
                }
            }
        }

        foreach ($entitiesToLoad as $entity) {
            $ownerKey = $entity->get($key);
            $ownerKeyStr = (is_string($ownerKey) || is_int($ownerKey)) && (string) $ownerKey !== ''
                ? (string) $ownerKey
                : null;
            $data = $ownerKeyStr !== null ? ($groupedRows["\0" . $ownerKeyStr] ?? null) : null;

            $ids = $data['ids'] ?? [];
            $names = $data !== null ? clone $data['names'] : (object) [];
            $types = $hasType ? ($data !== null ? clone $data['types'] : (object) []) : null;
            $columnsData = $columns !== []
                ? ($data !== null ? $this->cloneColumnsData($data['columns']) : (object) [])
                : null;

            $entity->setLinkMultipleFieldData($field, $ids, $names, $types, $columnsData);
        }
    }

    /**
     * @param CoreEntity[] $entities
     */
    private function fallbackPerEntity(array $entities, string $field): void
    {
        foreach ($entities as $entity) {
            $entity->loadLinkMultipleField($field);
        }
    }

    /**
     * @param array<string, string> $columns
     * @param array<string, string> $attrToMiddleCol
     * @return list<string>
     */
    private function collectDependeeAttributes(
        EntityDefs $foreignEntityDefs,
        bool $hasType,
        array $columns,
        array $attrToMiddleCol,
    ): array {
        $attributes = [];

        if ($foreignEntityDefs->hasAttribute(Field::NAME)) {
            $attributes[] = Field::NAME;
        }

        if ($hasType && $foreignEntityDefs->hasAttribute('type')) {
            $attributes[] = 'type';
        }

        foreach ($columns as $foreignAttribute) {
            $attributes[] = $foreignAttribute;
        }

        /** @var array<string, string> $dependeeMap */
        $dependeeMap = [];

        foreach ($attributes as $attr) {
            if (isset($attrToMiddleCol[$attr]) || !$foreignEntityDefs->hasAttribute($attr)) {
                continue;
            }

            $depList = $foreignEntityDefs->getAttribute($attr)->getParam(AttributeParam::DEPENDEE_ATTRIBUTE_LIST);

            if (!is_array($depList)) {
                continue;
            }

            foreach ($depList as $depAttr) {
                if (is_string($depAttr) && $depAttr !== '') {
                    $dependeeMap[$depAttr] = $depAttr;
                }
            }
        }

        return array_values($dependeeMap);
    }

    /**
     * @param array<string, string> $columns
     * @param list<string> $dependeeAttributes
     * @param array<string, string> $attrToMiddleCol
     */
    private function hasPhpComputedSelectAttribute(
        EntityDefs $foreignEntityDefs,
        bool $hasType,
        array $columns,
        array $dependeeAttributes,
        array $attrToMiddleCol,
    ): bool {
        $attributes = [];

        if ($foreignEntityDefs->hasAttribute(Field::NAME)) {
            $attributes[] = Field::NAME;
        }

        if ($hasType && $foreignEntityDefs->hasAttribute('type')) {
            $attributes[] = 'type';
        }

        foreach ($columns as $foreignAttribute) {
            $attributes[] = $foreignAttribute;
        }

        foreach ($dependeeAttributes as $depAttr) {
            $attributes[] = $depAttr;
        }

        foreach ($attributes as $attr) {
            if (isset($attrToMiddleCol[$attr])) {
                continue;
            }

            if ($this->isPhpComputedAttribute($foreignEntityDefs, $attr)) {
                return true;
            }
        }

        return false;
    }

    private function isPhpComputedAttribute(EntityDefs $entityDefs, string $attribute): bool
    {
        if (!$entityDefs->hasAttribute($attribute)) {
            return false;
        }

        $attrDefs = $entityDefs->getAttribute($attribute);

        return
            $attrDefs->isNotStorable() &&
            $attrDefs->getType() !== Entity::FOREIGN &&
            !$attrDefs->getParam('select');
    }

    /**
     * @return array<string, string>
     */
    private function getColumnsFromDefs(
        EntityDefs $entityDefs,
        EntityDefs $foreignEntityDefs,
        string $field,
    ): array {
        $rawColumns = $entityDefs->tryGetField($field)?->getParam('columns');

        if (!is_array($rawColumns)) {
            return [];
        }

        $columns = [];

        foreach ($rawColumns as $column => $attribute) {
            if (is_string($column) && is_string($attribute) && $foreignEntityDefs->hasAttribute($attribute)) {
                $columns[$column] = $attribute;
            }
        }

        return $columns;
    }

    private function resolveForeignKey(
        string $entityType,
        RelationDefs $relationDefs,
        string $relType,
        EntityDefs $foreignEntityDefs,
    ): string {
        if ($relType === Entity::MANY_MANY) {
            $foreignKey = $relationDefs->hasForeignKey() ? $relationDefs->getForeignKey() : '';

            return $foreignKey !== '' ? $foreignKey : Attribute::ID;
        }

        if ($relType === Entity::HAS_CHILDREN) {
            if ($relationDefs->hasForeignKey() && $relationDefs->getForeignKey() !== '') {
                return $relationDefs->getForeignKey();
            }

            if ($relationDefs->hasForeignRelationName() && $relationDefs->getForeignRelationName() !== '') {
                return $relationDefs->getForeignRelationName() . 'Id';
            }

            return 'parentId';
        }

        $foreignKey = $relationDefs->hasForeignKey() ? $relationDefs->getForeignKey() : '';

        if ($foreignKey !== '') {
            return $foreignKey;
        }

        if ($relationDefs->hasForeignRelationName()) {
            $foreignRelName = $relationDefs->getForeignRelationName();

            if ($foreignRelName !== '') {
                if (
                    $foreignEntityDefs->hasRelation($foreignRelName) &&
                    $foreignEntityDefs->getRelation($foreignRelName)->getType() === Entity::BELONGS_TO &&
                    $foreignEntityDefs->getRelation($foreignRelName)->hasKey()
                ) {
                    $inverseKey = $foreignEntityDefs->getRelation($foreignRelName)->getKey();

                    if ($inverseKey !== '') {
                        return $inverseKey;
                    }
                }

                return $foreignRelName . 'Id';
            }
        }

        return lcfirst($entityType) . 'Id';
    }

    private function resolveForeignType(RelationDefs $relationDefs): string
    {
        $foreignType = $relationDefs->getParam('foreignType');

        if (is_string($foreignType) && $foreignType !== '') {
            return $foreignType;
        }

        if ($relationDefs->hasForeignRelationName() && $relationDefs->getForeignRelationName() !== '') {
            return $relationDefs->getForeignRelationName() . 'Type';
        }

        return 'parentType';
    }

    /**
     * @param array<int|string, mixed> $conditions
     * @return array<int|string, mixed>
     */
    private function prefixRelationConditions(array $conditions, string $middleAlias): array
    {
        $prefixed = [];

        foreach ($conditions as $key => $value) {
            if (is_int($key)) {
                $prefixed[] = is_array($value)
                    ? $this->prefixRelationConditions($value, $middleAlias)
                    : $this->rewriteRelationAliasValue($value, $middleAlias, true);

                continue;
            }

            $trimmedKey = trim($key);

            if (in_array($trimmedKey, ['AND', 'OR', 'NOT'], true)) {
                $nestedValue = is_array($value)
                    ? $this->prefixRelationConditions($value, $middleAlias)
                    : $this->rewriteRelationAliasValue($value, $middleAlias, false);

                if (array_key_exists($trimmedKey, $prefixed)) {
                    $prefixed[] = [$trimmedKey => $nestedValue];

                    continue;
                }

                $prefixed[$trimmedKey] = $nestedValue;

                continue;
            }

            if ($trimmedKey === 'EXISTS') {
                $rewrittenValue = $this->rewriteRelationAliasSubquery($value, $middleAlias);

                if (array_key_exists($trimmedKey, $prefixed)) {
                    $prefixed[] = [$trimmedKey => $rewrittenValue];

                    continue;
                }

                $prefixed[$trimmedKey] = $rewrittenValue;

                continue;
            }

            $ltrimmedKey = ltrim($key);
            $rtrimmedKey = rtrim($ltrimmedKey);
            $newKey = $key;

            if (str_contains($ltrimmedKey, '@relation.')) {
                $newKey = str_replace('@relation.', $middleAlias . '.', $ltrimmedKey);
            } else {
                $keyWithoutColon = str_ends_with($rtrimmedKey, ':')
                    ? substr($rtrimmedKey, 0, -1)
                    : $rtrimmedKey;

                [$expr] = QueryComposerUtil::splitWhereKey($keyWithoutColon);

                if (
                    $expr !== '' &&
                    !str_contains($expr, '.') &&
                    !QueryComposerUtil::isComplexExpression($expr)
                ) {
                    $newKey = $middleAlias . '.' . $ltrimmedKey;
                }
            }

            $newValue = str_ends_with($rtrimmedKey, '=s')
                ? $this->rewriteRelationAliasSubquery($value, $middleAlias)
                : $this->rewriteRelationAliasValue($value, $middleAlias, str_ends_with($rtrimmedKey, ':'));

            if (array_key_exists($newKey, $prefixed)) {
                $prefixed[] = [$newKey => $newValue];

                continue;
            }

            $prefixed[$newKey] = $newValue;
        }

        return $prefixed;
    }

    private function rewriteRelationAliasValue(mixed $value, string $middleAlias, bool $rewriteStrings): mixed
    {
        if ($value instanceof Expression) {
            $expr = $value->getValue();

            return str_contains($expr, '@relation.')
                ? Expression::create(str_replace('@relation.', $middleAlias . '.', $expr))
                : $value;
        }

        if (is_string($value)) {
            return $rewriteStrings && str_contains($value, '@relation.')
                ? str_replace('@relation.', $middleAlias . '.', $value)
                : $value;
        }

        if (is_array($value)) {
            $rewritten = [];

            foreach ($value as $k => $v) {
                $rewritten[$k] = $this->rewriteRelationAliasValue($v, $middleAlias, $rewriteStrings);
            }

            return $rewritten;
        }

        return $value;
    }

    private function rewriteRelationAliasSubquery(mixed $value, string $middleAlias): mixed
    {
        if (!is_array($value)) {
            return $this->rewriteRelationAliasValue($value, $middleAlias, false);
        }

        $rewritten = [];

        foreach ($value as $k => $v) {
            if (!is_string($k)) {
                $rewritten[$k] = is_array($v)
                    ? $this->rewriteRelationAliasSubquery($v, $middleAlias)
                    : $this->rewriteRelationAliasValue($v, $middleAlias, true);

                continue;
            }

            $trimmedK = trim($k);
            $rtrimmedK = rtrim($k);
            $newK = str_contains($k, '@relation.')
                ? str_replace('@relation.', $middleAlias . '.', $k)
                : $k;

            if ($trimmedK === 'joinConditions' && is_array($v)) {
                $rewrittenConds = [];

                foreach ($v as $joinAlias => $joinCond) {
                    $rewrittenConds[$joinAlias] = $this->rewriteRelationAliasSubquery($joinCond, $middleAlias);
                }

                $rewritten[$newK] = $rewrittenConds;

                continue;
            }

            if (
                $trimmedK === 'EXISTS' ||
                str_ends_with($rtrimmedK, '=s') ||
                in_array(
                    $trimmedK,
                    [
                        'whereClause',
                        'havingClause',
                        'conditions',
                        'selectParams',
                        'fromQuery',
                        'joins',
                        'leftJoins',
                        'AND',
                        'OR',
                        'NOT',
                    ],
                    true,
                )
            ) {
                $rewritten[$newK] = $this->rewriteRelationAliasSubquery($v, $middleAlias);

                continue;
            }

            if (
                str_ends_with($rtrimmedK, ':') ||
                in_array($trimmedK, ['select', 'groupBy', 'orderBy'], true)
            ) {
                $rewritten[$newK] = $this->rewriteRelationAliasValue($v, $middleAlias, true);

                continue;
            }

            $rewritten[$newK] = $this->rewriteRelationAliasValue($v, $middleAlias, false);
        }

        return $rewritten;
    }

    private function cloneColumnsData(stdClass $columns): stdClass
    {
        $cloned = (object) [];

        foreach (get_object_vars($columns) as $id => $colObj) {
            $prop = (string) $id;
            $cloned->$prop = is_object($colObj) ? clone $colObj : $colObj;
        }

        return $cloned;
    }

    /**
     * @return ?array{
     *     orderBy: string|array<mixed>,
     *     order: string|bool|null,
     * }
     */
    private function getRelationOrderParams(
        EntityDefs $entityDefs,
        RelationDefs $relationDefs,
        EntityDefs $foreignEntityDefs,
        string $field,
    ): ?array {
        $idsAttribute = $field . 'Ids';

        if ($entityDefs->hasAttribute($idsAttribute)) {
            $idsAttrDefs = $entityDefs->getAttribute($idsAttribute);
            $attrOrderBy = $idsAttrDefs->getParam('orderBy');

            if (is_string($attrOrderBy) && $attrOrderBy !== '' || is_array($attrOrderBy) && $attrOrderBy !== []) {
                $direction = $idsAttrDefs->getParam('orderDirection');

                return [
                    'orderBy' => $attrOrderBy,
                    'order' => $this->normalizeOrderDirection($direction) ?? Order::ASC,
                ];
            }
        }

        $relOrderBy = $relationDefs->getParam('orderBy');

        if (is_string($relOrderBy) && $relOrderBy !== '' || is_array($relOrderBy) && $relOrderBy !== []) {
            $relOrder = $relationDefs->getParam('order');

            return [
                'orderBy' => $relOrderBy,
                'order' => $this->normalizeOrderDirection($relOrder) ?? Order::ASC,
            ];
        }

        $collectionDefs = $foreignEntityDefs->getParam('collection');

        if (!is_array($collectionDefs)) {
            return null;
        }

        $colOrderBy = $collectionDefs['orderBy'] ?? null;
        $colOrder = $collectionDefs['order'] ?? Order::ASC;

        if (!is_string($colOrderBy) || $colOrderBy === '' || !$foreignEntityDefs->hasAttribute($colOrderBy)) {
            return null;
        }

        return [
            'orderBy' => $colOrderBy,
            'order' => $this->normalizeOrderDirection($colOrder) ?? Order::ASC,
        ];
    }

    /**
     * @param string|array<mixed> $orderBy
     * @param array<string, string> $attrToMiddleCol
     * @return string|array<int, array{0: string|int, 1?: string|array<mixed>}>
     */
    private function applyRelationAliasToOrderBy(
        string|array $orderBy,
        ?string $middleAlias,
        array $attrToMiddleCol,
    ): string|array {
        $rewriteToken = static function (string $token) use ($middleAlias, $attrToMiddleCol): string {
            if ($middleAlias === null) {
                return $token;
            }

            if (str_contains($token, '@relation.')) {
                return str_replace('@relation.', $middleAlias . '.', $token);
            }

            return $attrToMiddleCol[$token] ?? $token;
        };

        $rewrite = static function (string $expr) use ($rewriteToken): string {
            if (str_starts_with($expr, 'LIST:')) {
                $rest = substr($expr, 5);
                $colonPos = strpos($rest, ':');

                if ($colonPos !== false) {
                    $fieldPart = substr($rest, 0, $colonPos);
                    $listPart = substr($rest, $colonPos + 1);

                    return 'LIST:' . $rewriteToken($fieldPart) . ':' . $listPart;
                }

                return 'LIST:' . $rewriteToken($rest);
            }

            return $rewriteToken($expr);
        };

        if (is_string($orderBy)) {
            return $rewrite($orderBy);
        }

        $normalized = [];

        foreach ($orderBy as $item) {
            if (is_string($item)) {
                $normalized[] = [$rewrite($item)];

                continue;
            }

            if (is_int($item)) {
                $normalized[] = [$item];

                continue;
            }

            if (!is_array($item) || !array_key_exists(0, $item)) {
                continue;
            }

            $expr = $item[0];

            if ($expr instanceof Expression) {
                $expr = $expr->getValue();
            }

            if (is_string($expr)) {
                $expr = $rewrite($expr);
            } elseif (!is_int($expr)) {
                continue;
            }

            if (!array_key_exists(1, $item) || $item[1] === null) {
                $normalized[] = [$expr];

                continue;
            }

            if (is_array($item[1])) {
                $normalized[] = [$expr, $item[1]];

                continue;
            }

            $direction = $this->normalizeOrderDirection($item[1]);

            $normalized[] = $direction !== null ? [$expr, $direction] : [$expr];
        }

        return $normalized;
    }

    /**
     * @return (Order::ASC|Order::DESC)|null
     */
    private function normalizeOrderDirection(mixed $direction): ?string
    {
        if (is_bool($direction)) {
            return $direction ? Order::DESC : Order::ASC;
        }

        if (!is_string($direction) || $direction === '') {
            return null;
        }

        $upper = strtoupper($direction);

        return $upper === Order::DESC ? Order::DESC : Order::ASC;
    }

    /**
     * @param array<string, string> $requestedIdMap
     * @param array<string, list<string>> $foldedRequestedMap
     */
    private function resolveMatchedEntityKey(
        string $returnedId,
        array $requestedIdMap,
        array $foldedRequestedMap,
    ): ?string {
        $exactKey = "\0" . $returnedId;

        if (isset($requestedIdMap[$exactKey])) {
            return $exactKey;
        }

        $foldedKey = "\0" . mb_strtolower(rtrim($returnedId, ' '), 'UTF-8');
        $candidates = $foldedRequestedMap[$foldedKey] ?? [];

        if (count($candidates) === 1) {
            return "\0" . $candidates[0];
        }

        return null;
    }

    private static function normalizeBool(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 't'], true);
        }

        return (bool) $value;
    }

    /**
     * @return string[]
     */
    private function getFieldList(string $entityType): array
    {
        if (array_key_exists($entityType, $this->fieldListCacheMap)) {
            return $this->fieldListCacheMap[$entityType];
        }

        $list = [];

        $entityDefs = $this->ormDefs->getEntity($entityType);

        foreach ($entityDefs->getFieldList() as $fieldDefs) {
            if (
                $fieldDefs->getType() !== FieldType::LINK_MULTIPLE &&
                $fieldDefs->getType() !== FieldType::ATTACHMENT_MULTIPLE
            ) {
                continue;
            }

            if ($fieldDefs->getParam('noLoad')) {
                continue;
            }

            if ($fieldDefs->isNotStorable()) {
                continue;
            }

            $name = $fieldDefs->getName();

            if (!$entityDefs->hasRelation($name)) {
                continue;
            }

            $list[] = $name;
        }

        $this->fieldListCacheMap[$entityType] = $list;

        return $list;
    }
}
