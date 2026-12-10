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

        /** @var array<string, array<int, array{\Espo\Core\ORM\Entity, string}>> $grouped */
        $grouped = [];

        foreach ($entityList as $entity) {
            if ($entity->has(self::ATTR_ACCEPTANCE_STATUS)) {
                continue;
            }

            $rawId = $entity->get(Attribute::ID);

            if (!is_string($rawId) && !is_int($rawId)) {
                continue;
            }

            $idStr = (string) $rawId;

            if ($idStr === '') {
                continue;
            }

            $grouped[$entity->getEntityType()][] = [$entity, $idStr];
        }

        foreach ($grouped as $entityType => $pending) {
            $this->processEntityTypeBatch($entityType, $pending, $params);
        }
    }

    /**
     * @param array<int, array{\Espo\Core\ORM\Entity, string}> $pending
     */
    private function processEntityTypeBatch(string $entityType, array $pending, Params $params): void
    {
        $defs = $this->entityManager->getDefs();

        if (!$defs->hasEntity($entityType)) {
            $this->fallbackPerEntity($pending, $params);

            return;
        }

        $entityDefs = $defs->getEntity($entityType);

        if (!$entityDefs->hasRelation('users')) {
            $this->fallbackPerEntity($pending, $params);

            return;
        }

        $relationDefs = $entityDefs->getRelation('users');
        $foreignEntityType = $relationDefs->tryGetForeignEntityType();
        $relationName = $relationDefs->hasRelationshipName()
            ? $relationDefs->getRelationshipName()
            : '';

        if (
            !$relationDefs->isManyToMany() ||
            $relationName === '' ||
            !$foreignEntityType ||
            ($relationDefs->hasKey() && $relationDefs->getKey() !== Attribute::ID)
        ) {
            $this->fallbackPerEntity($pending, $params);

            return;
        }

        $fromAlias = lcfirst($foreignEntityType);
        $middleAlias = lcfirst($relationName);

        if ($middleAlias === $fromAlias) {
            $middleAlias .= 'Middle';
        }

        $nearKey = $relationDefs->hasMidKey()
            ? $relationDefs->getMidKey()
            : lcfirst($entityType) . 'Id';

        $distantKey = $relationDefs->hasForeignMidKey()
            ? $relationDefs->getForeignMidKey()
            : lcfirst($foreignEntityType) . 'Id';

        $foreignKey = $relationDefs->hasForeignKey()
            ? $relationDefs->getForeignKey()
            : Attribute::ID;

        $foreignEntityDefs = $defs->hasEntity($foreignEntityType)
            ? $defs->getEntity($foreignEntityType)
            : null;

        $statusColumn = $this->resolveStatusColumn($relationDefs, $foreignEntityDefs);

        /** @var array<string, string> $idMap */
        $idMap = [];

        foreach ($pending as [, $idStr]) {
            $idMap[$idStr] = $idStr;
        }

        $userId = $this->user->getId();
        $relationConditions = $relationDefs->getParam(RelationParam::CONDITIONS);
        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        /** @var array<string, mixed> $statusMap */
        $statusMap = [];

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

        foreach ($pending as [$entity, $idStr]) {
            $entity->set(self::ATTR_ACCEPTANCE_STATUS, $statusMap[$idStr] ?? null);
        }
    }

    /**
     * @param array<int, array{\Espo\Core\ORM\Entity, string}> $pending
     */
    private function fallbackPerEntity(array $pending, Params $params): void
    {
        foreach ($pending as [$entity]) {
            $this->process($entity, $params);
        }
    }

    private function resolveStatusColumn(RelationDefs $relationDefs, ?EntityDefs $foreignEntityDefs): string
    {
        $foreign = $relationDefs->tryGetForeignRelationName();

        if ($foreign !== null && $foreignEntityDefs !== null && $foreignEntityDefs->hasRelation($foreign)) {
            $foreignColMap = $foreignEntityDefs->getRelation($foreign)->getParam('columnAttributeMap');

            if (is_array($foreignColMap)) {
                $column = array_search(self::ATTR_ACCEPTANCE_STATUS, $foreignColMap, true);

                if (is_string($column) && $column !== '') {
                    return $column;
                }
            }
        }

        $nearColMap = $relationDefs->getParam('columnAttributeMap');

        if (is_array($nearColMap)) {
            $column = array_search(self::ATTR_ACCEPTANCE_STATUS, $nearColMap, true);

            if (is_string($column) && $column !== '') {
                return $column;
            }
        }

        return 'status';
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
            $rtrimmedKey = rtrim($trimmedKey);
            $newKey = $key;
            $newValue = $value;

            if (str_contains($trimmedKey, '@relation.')) {
                $newKey = str_replace('@relation.', $middleAlias . '.', $trimmedKey);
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
                    $newKey = $middleAlias . '.' . $trimmedKey;
                }
            }

            if (
                str_ends_with($rtrimmedKey, ':') &&
                is_string($newValue) &&
                str_contains($newValue, '@relation.')
            ) {
                $newValue = str_replace('@relation.', $middleAlias . '.', $newValue);
            }

            if (array_key_exists($newKey, $prefixed)) {
                $prefixed[] = [$newKey => $newValue];

                continue;
            }

            $prefixed[$newKey] = $newValue;
        }

        return $prefixed;
    }
}
