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

namespace Espo\Modules\Crm\Classes\FieldProcessing\Meeting;

use Espo\Entities\User;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader;
use Espo\Core\FieldProcessing\Loader\Params;

use PDO;

/**
 * @implements Loader<\Espo\Core\ORM\Entity>
 * @implements BatchLoader<\Espo\Core\ORM\Entity>
 */
class AcceptanceStatusLoader implements Loader, BatchLoader
{
    private EntityManager $entityManager;
    private User $user;

    private const ATTR_ACCEPTANCE_STATUS = 'acceptanceStatus';
    private const int BATCH_SIZE = 1000;
    private const string OWNER_ID_ALIAS = '__ownerId';
    private const string STATUS_ALIAS = '__status';

    public function __construct(EntityManager $entityManager, User $user)
    {
        $this->entityManager = $entityManager;
        $this->user = $user;
    }

    public function process(Entity $entity, Params $params): void
    {
        if (!$params->hasInSelect(self::ATTR_ACCEPTANCE_STATUS)) {
            return;
        }

        if ($entity->has(self::ATTR_ACCEPTANCE_STATUS)) {
            return;
        }

        $attribute = self::ATTR_ACCEPTANCE_STATUS;

        $user = $this->entityManager
            ->getRDBRepository($entity->getEntityType())
            ->getRelation($entity, 'users')
            ->where([
                'id' => $this->user->getId(),
            ])
            ->select([$attribute])
            ->findOne();

        $value = null;

        if ($user) {
            $value = $user->get($attribute);
        }

        $entity->set(self::ATTR_ACCEPTANCE_STATUS, $value);
    }

    /**
     * @param \Espo\Core\ORM\Entity[] $entityList
     */
    public function processBatch(array $entityList, Params $params): void
    {
        if (
            $entityList === [] ||
            !$params->hasInSelect(self::ATTR_ACCEPTANCE_STATUS) ||
            !$this->user->hasId()
        ) {
            return;
        }

        /** @var array<string, list<\Espo\Core\ORM\Entity>> $grouped */
        $grouped = [];

        foreach ($entityList as $entity) {
            if ($entity->has(self::ATTR_ACCEPTANCE_STATUS)) {
                continue;
            }

            $grouped[$entity->getEntityType()][] = $entity;
        }

        foreach ($grouped as $entityType => $typeEntities) {
            $this->processEntityTypeBatch($entityType, $typeEntities, $params);
        }
    }

    /**
     * @param list<\Espo\Core\ORM\Entity> $typeEntities
     */
    private function processEntityTypeBatch(string $entityType, array $typeEntities, Params $params): void
    {
        $defs = $this->entityManager->getDefs();

        if (!$defs->hasEntity($entityType)) {
            $this->fallbackPerEntity($typeEntities, $params);

            return;
        }

        $entityDefs = $defs->getEntity($entityType);

        if (!$entityDefs->hasRelation('users')) {
            $this->fallbackPerEntity($typeEntities, $params);

            return;
        }

        $relationDefs = $entityDefs->getRelation('users');
        $foreignEntityType = $relationDefs->tryGetForeignEntityType();
        $relationName = $relationDefs->hasRelationshipName()
            ? $relationDefs->getRelationshipName()
            : '';

        if (
            !$relationDefs->hasParam(RelationParam::TYPE) ||
            !$relationDefs->isManyToMany() ||
            $relationName === '' ||
            !$foreignEntityType ||
            ($relationDefs->hasKey() && $relationDefs->getKey() !== Attribute::ID)
        ) {
            $this->fallbackPerEntity($typeEntities, $params);

            return;
        }

        $foreignEntityDefs = $defs->hasEntity($foreignEntityType)
            ? $defs->getEntity($foreignEntityType)
            : null;

        $statusColumn = $this->resolveStatusColumn($relationDefs, $foreignEntityDefs);

        if ($statusColumn === null) {
            $this->fallbackPerEntity($typeEntities, $params);

            return;
        }

        /** @var array<string, string> $idMap */
        $idMap = [];
        /** @var array<int, ?string> $entityIds */
        $entityIds = [];

        foreach ($typeEntities as $index => $entity) {
            $rawId = $entity->get(Attribute::ID);

            if ((is_string($rawId) || is_int($rawId)) && (string) $rawId !== '') {
                $idStr = (string) $rawId;
                $entityIds[$index] = $idStr;
                $idMap[$idStr] = $idStr;
            } else {
                $entityIds[$index] = null;
            }
        }

        /** @var array<string, mixed> $statusMap */
        $statusMap = [];

        if ($idMap !== []) {
            $fromAlias = lcfirst($foreignEntityType);
            $middleAlias = lcfirst($relationName);

            if ($middleAlias === $fromAlias) {
                $middleAlias .= 'Middle';
            }

            $nearKey = $relationDefs->hasMidKey() && $relationDefs->getMidKey() !== ''
                ? $relationDefs->getMidKey()
                : lcfirst($entityType) . 'Id';

            $distantKey = $relationDefs->hasForeignMidKey() && $relationDefs->getForeignMidKey() !== ''
                ? $relationDefs->getForeignMidKey()
                : lcfirst($foreignEntityType) . 'Id';

            $foreignKey = $relationDefs->hasForeignKey() && $relationDefs->getForeignKey() !== ''
                ? $relationDefs->getForeignKey()
                : Attribute::ID;

            $userId = $this->user->getId();
            $relationConditions = $relationDefs->getParam(RelationParam::CONDITIONS);
            $queryBuilder = $this->entityManager->getQueryBuilder();
            $queryExecutor = $this->entityManager->getQueryExecutor();

            foreach (array_chunk(array_values($idMap), self::BATCH_SIZE) as $chunk) {
                $joinConditions = [
                    $distantKey . ':' => $foreignKey,
                    $nearKey => $chunk,
                    Attribute::DELETED => false,
                ];

                if (is_array($relationConditions) && $relationConditions !== []) {
                    $prefixedConditions = $this->prefixRelationConditions($relationConditions, $middleAlias);

                    if ($prefixedConditions !== []) {
                        $joinConditions[] = $prefixedConditions;
                    }
                }

                $query = $queryBuilder
                    ->select()
                    ->from($foreignEntityType, $fromAlias)
                    ->select([
                        Selection::create(Expression::column($middleAlias . '.' . $nearKey), self::OWNER_ID_ALIAS),
                        Selection::create(Expression::column($middleAlias . '.' . $statusColumn), self::STATUS_ALIAS),
                    ])
                    ->join(ucfirst($relationName), $middleAlias, $joinConditions)
                    ->where([
                        Attribute::ID => $userId,
                    ])
                    ->build();

                $sth = $queryExecutor->execute($query);

                while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                    $rawOwnerId = $row[self::OWNER_ID_ALIAS] ?? null;

                    if (!is_string($rawOwnerId) && !is_int($rawOwnerId)) {
                        continue;
                    }

                    $ownerId = (string) $rawOwnerId;

                    if (!array_key_exists($ownerId, $statusMap)) {
                        $statusMap[$ownerId] = $row[self::STATUS_ALIAS] ?? null;
                    }
                }
            }
        }

        foreach ($typeEntities as $index => $entity) {
            $idStr = $entityIds[$index];
            $entity->set(
                self::ATTR_ACCEPTANCE_STATUS,
                $idStr !== null ? ($statusMap[$idStr] ?? null) : null,
            );
        }
    }

    /**
     * @param list<\Espo\Core\ORM\Entity> $entityList
     */
    private function fallbackPerEntity(array $entityList, Params $params): void
    {
        foreach ($entityList as $entity) {
            $this->process($entity, $params);
        }
    }

    private function resolveStatusColumn(RelationDefs $relationDefs, ?EntityDefs $foreignEntityDefs): ?string
    {
        $foreign = $relationDefs->tryGetForeignRelationName();
        $foreignColMap = null;

        if ($foreign !== null && $foreignEntityDefs !== null && $foreignEntityDefs->hasRelation($foreign)) {
            $rawForeignColMap = $foreignEntityDefs->getRelation($foreign)->getParam('columnAttributeMap');

            if (is_array($rawForeignColMap)) {
                $foreignColMap = $rawForeignColMap;
                $column = array_search(self::ATTR_ACCEPTANCE_STATUS, $foreignColMap, true);

                if (is_string($column) && $column !== '') {
                    return $column;
                }
            }
        }

        $rawNearColMap = $relationDefs->getParam('columnAttributeMap');
        $nearColMap = is_array($rawNearColMap) ? $rawNearColMap : null;

        if ($nearColMap !== null) {
            $column = array_search(self::ATTR_ACCEPTANCE_STATUS, $nearColMap, true);

            if (is_string($column) && $column !== '') {
                return $column;
            }
        }

        if (
            ($foreignColMap !== null && array_key_exists('status', $foreignColMap) && $foreignColMap['status'] !== self::ATTR_ACCEPTANCE_STATUS) ||
            ($nearColMap !== null && array_key_exists('status', $nearColMap) && $nearColMap['status'] !== self::ATTR_ACCEPTANCE_STATUS)
        ) {
            return null;
        }

        $additionalColumns = $relationDefs->getParam(RelationParam::ADDITIONAL_COLUMNS);

        if (is_array($additionalColumns) && array_key_exists('status', $additionalColumns)) {
            return 'status';
        }

        return null;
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
}
