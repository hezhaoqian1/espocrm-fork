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
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;
use PDO;
use stdClass;

/**
 * @implements LoaderInterface<Entity>
 * @implements BatchLoader<Entity>
 */
class ListLoader implements LoaderInterface, BatchLoader
{
    private const int BATCH_SIZE = 1000;
    private const string OWNER_ID_ALIAS = '__ownerId';

    /** @var array<string, string[]> */
    private array $fieldListCacheMap = [];

    public function __construct(
        private OrmDefs $ormDefs,
        private EntityManager $entityManager,
    ) {}

    public function process(Entity $entity, Params $params): void
    {
        if (!$entity instanceof CoreEntity) {
            return;
        }

        $entityType = $entity->getEntityType();

        $select = $params->getSelect() ?? [];

        if (count($select) === 0) {
            return;
        }

        foreach ($this->getFieldList($entityType) as $field) {
            if (
                !in_array($field . 'Ids', $select) &&
                !in_array($field . 'Names', $select) &&
                (
                    !$entity->hasAttribute($field . 'Columns') ||
                    !in_array($field . 'Columns', $select)
                )
            ) {
                continue;
            }

            if ($entity->has($field . 'Ids') && $entity->has($field . 'Names')) {
                continue;
            }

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

        $select = $params->getSelect() ?? [];

        if (count($select) === 0) {
            return;
        }

        /** @var array<string, CoreEntity[]> $grouped */
        $grouped = [];

        foreach ($entityList as $entity) {
            if (!$entity instanceof CoreEntity) {
                continue;
            }

            $grouped[$entity->getEntityType()][] = $entity;
        }

        foreach ($grouped as $entityType => $entities) {
            $entityDefs = $this->ormDefs->getEntity($entityType);

            foreach ($this->getFieldList($entityType) as $field) {
                if (
                    !in_array($field . 'Ids', $select) &&
                    !in_array($field . 'Names', $select) &&
                    (
                        !$entityDefs->hasAttribute($field . 'Columns') ||
                        !in_array($field . 'Columns', $select)
                    )
                ) {
                    continue;
                }

                $entitiesToLoad = [];

                foreach ($entities as $entity) {
                    if (
                        !$entity->hasId() ||
                        !$entity->hasLinkMultipleField($field) ||
                        ($entity->has($field . 'Ids') && $entity->has($field . 'Names'))
                    ) {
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

            if ((!is_string($ownerKey) && !is_int($ownerKey)) || $ownerKey === '') {
                continue;
            }

            $ownerKeyStr = (string) $ownerKey;
            $ownerKeyMap[$ownerKeyStr] = $ownerKeyStr;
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

        $foreignKey = $this->resolveForeignKey($entityType, $relationDefs, $relType);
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

        $foreignSeed = $columns !== []
            ? $this->entityManager->getNewEntity($foreignEntityType)
            : null;

        /**
         * @var array<string, array{
         *     ids: string[],
         *     names: stdClass,
         *     types: stdClass,
         *     columns: stdClass,
         * }> $groupedRows
         */
        $groupedRows = [];

        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach (array_chunk(array_values($ownerKeyMap), self::BATCH_SIZE) as $chunk) {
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
                $selectBuilder->order($orderBy, $order);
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

                if (!isset($groupedRows[$ownerId])) {
                    $groupedRows[$ownerId] = [
                        'ids' => [],
                        'names' => (object) [],
                        'types' => (object) [],
                        'columns' => (object) [],
                    ];
                }

                $groupedRows[$ownerId]['ids'][] = $id;
                $groupedRows[$ownerId]['names']->$id = $row[Field::NAME] ?? null;

                if ($hasType) {
                    $groupedRows[$ownerId]['types']->$id = $row['type'] ?? null;
                }

                if ($foreignSeed !== null) {
                    $colValues = [];

                    foreach ($columns as $foreignAttribute) {
                        $colValues[$foreignAttribute] = $row[$foreignAttribute] ?? null;
                    }

                    $foreignSeed->setMultiple($colValues);

                    $colObj = (object) [];

                    foreach ($columns as $column => $foreignAttribute) {
                        $colObj->$column = $foreignSeed->get($foreignAttribute);
                    }

                    $groupedRows[$ownerId]['columns']->$id = $colObj;
                }
            }
        }

        foreach ($entitiesToLoad as $entity) {
            $ownerKey = $entity->get($key);
            $ownerKeyStr = (is_string($ownerKey) || is_int($ownerKey)) && $ownerKey !== ''
                ? (string) $ownerKey
                : null;
            $data = $ownerKeyStr !== null ? ($groupedRows[$ownerKeyStr] ?? null) : null;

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

    private function resolveForeignKey(string $entityType, RelationDefs $relationDefs, string $relType): string
    {
        if ($relType === Entity::MANY_MANY) {
            return $relationDefs->hasForeignKey() ? $relationDefs->getForeignKey() : Attribute::ID;
        }

        if ($relType === Entity::HAS_CHILDREN) {
            if ($relationDefs->hasForeignKey()) {
                return $relationDefs->getForeignKey();
            }

            if ($relationDefs->hasForeignRelationName() && $relationDefs->getForeignRelationName() !== '') {
                return $relationDefs->getForeignRelationName() . 'Id';
            }

            return 'parentId';
        }

        $foreignKey = $relationDefs->hasForeignKey() ? $relationDefs->getForeignKey() : null;

        if (!$foreignKey && $relationDefs->hasForeignRelationName()) {
            $foreignKey = $relationDefs->getForeignRelationName() . 'Id';
        }

        if (!$foreignKey) {
            $foreignKey = lcfirst($entityType) . 'Id';
        }

        return $foreignKey;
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
                    : $value;

                continue;
            }

            if (in_array($key, ['AND', 'OR', 'NOT'], true)) {
                $prefixed[$key] = is_array($value)
                    ? $this->prefixRelationConditions($value, $middleAlias)
                    : $value;

                continue;
            }

            if ($key === 'EXISTS') {
                $prefixed[$key] = $value;

                continue;
            }

            $trimmedKey = ltrim($key);
            $newKey = $key;

            if (str_starts_with($trimmedKey, '@relation.')) {
                $newKey = $middleAlias . '.' . substr($trimmedKey, strlen('@relation.'));
            } else {
                $keyWithoutColon = str_ends_with($trimmedKey, ':')
                    ? substr($trimmedKey, 0, -1)
                    : $trimmedKey;

                [$expr] = QueryComposerUtil::splitWhereKey($keyWithoutColon);

                if ($expr !== '' && !QueryComposerUtil::isComplexExpression($expr)) {
                    $newKey = $middleAlias . '.' . $trimmedKey;
                }
            }

            if (array_key_exists($newKey, $prefixed)) {
                $prefixed[] = [$newKey => $value];

                continue;
            }

            $prefixed[$newKey] = $value;
        }

        return $prefixed;
    }

    private function cloneColumnsData(stdClass $columns): stdClass
    {
        $cloned = (object) [];

        foreach (get_object_vars($columns) as $id => $colObj) {
            $cloned->$id = is_object($colObj) ? clone $colObj : $colObj;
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
                    'order' => (is_string($direction) && $direction !== '') ? $direction : Order::ASC,
                ];
            }
        }

        $relOrderBy = $relationDefs->getParam('orderBy');

        if (is_string($relOrderBy) && $relOrderBy !== '' || is_array($relOrderBy) && $relOrderBy !== []) {
            $relOrder = $relationDefs->getParam('order');

            return [
                'orderBy' => $relOrderBy,
                'order' => is_string($relOrder) ? strtoupper($relOrder) : Order::ASC,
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
            'order' => is_string($colOrder) || is_bool($colOrder) ? $colOrder : Order::ASC,
        ];
    }

    /**
     * @param string|array<mixed> $orderBy
     * @param array<string, string> $attrToMiddleCol
     * @return string|array<int, array{0: string, 1?: string}>
     */
    private function applyRelationAliasToOrderBy(
        string|array $orderBy,
        ?string $middleAlias,
        array $attrToMiddleCol,
    ): string|array {
        $rewrite = static function (string $expr) use ($middleAlias, $attrToMiddleCol): string {
            if ($middleAlias === null) {
                return $expr;
            }

            if (str_contains($expr, '@relation.')) {
                return str_replace('@relation.', $middleAlias . '.', $expr);
            }

            return $attrToMiddleCol[$expr] ?? $expr;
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

            if (!is_array($item) || !array_key_exists(0, $item)) {
                continue;
            }

            $expr = $item[0];

            if ($expr instanceof Expression) {
                $expr = $expr->getValue();
            }

            if (is_string($expr)) {
                $expr = $rewrite($expr);
            } elseif (is_int($expr)) {
                $expr = (string) $expr;
            } else {
                continue;
            }

            if (!array_key_exists(1, $item) || $item[1] === null) {
                $normalized[] = [$expr];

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
