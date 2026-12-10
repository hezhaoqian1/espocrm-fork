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

namespace Espo\Modules\Crm\Classes\FieldProcessing\TargetList;

use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Core\Utils\Metadata;
use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\EntityManager;
use PDO;

/**
 * @implements Loader<TargetList>
 * @implements BatchLoader<TargetList>
 */
class OptedOutCountLoader implements Loader, BatchLoader
{
    private const int BATCH_SIZE = 1000;
    private const string OWNER_ID_ALIAS = '__ownerId';
    private const string COUNT_ALIAS = '__count';

    /** @var string[] */
    private array $targetLinkList;

    public function __construct(private EntityManager $entityManager, private Metadata $metadata)
    {

        $this->targetLinkList = $this->metadata->get(['scopes', 'TargetList', 'targetLinkList']) ?? [];
    }

    public function process(Entity $entity, Params $params): void
    {
        if (
            $params->hasSelect() &&
            !in_array('optedOutCount', $params->getSelect() ?? [])
        ) {
            return;
        }

        assert($entity instanceof TargetList);

        $count = 0;

        foreach ($this->targetLinkList as $link) {
            $foreignEntityType = $entity->getRelationParam($link, RelationParam::ENTITY);

            $count += $this->entityManager
                ->getRDBRepository($foreignEntityType)
                ->join('targetLists')
                ->where([
                    'targetListsMiddle.targetListId' => $entity->getId(),
                    'targetListsMiddle.optedOut' => true,
                ])
                ->count();
        }

        $entity->set('optedOutCount', $count);
    }

    /**
     * @param TargetList[] $entityList
     */
    public function processBatch(array $entityList, Params $params): void
    {
        if ($entityList === []) {
            return;
        }

        if (
            $params->hasSelect() &&
            !in_array('optedOutCount', $params->getSelect() ?? [])
        ) {
            return;
        }

        /** @var array<int|string, string> $idMap */
        $idMap = [];

        /** @var array<int|string, TargetList> $entityById */
        $entityById = [];

        /** @var array<int|string, int> $counts */
        $counts = [];

        foreach ($entityList as $entity) {
            $rawId = $entity->get(Attribute::ID);

            if (!is_string($rawId) && !is_int($rawId)) {
                continue;
            }

            $idStr = (string) $rawId;

            if ($idStr === '') {
                continue;
            }

            $idMap[$idStr] = $idStr;
            $entityById[$idStr] ??= $entity;
            $counts[$idStr] ??= 0;
        }

        if ($idMap !== [] && $this->targetLinkList !== []) {
            $defs = $this->entityManager->getDefs();
            $targetListDefs = $defs->hasEntity(TargetList::ENTITY_TYPE)
                ? $defs->getEntity(TargetList::ENTITY_TYPE)
                : null;

            $idChunks = array_chunk(array_values($idMap), self::BATCH_SIZE);
            $queryBuilder = $this->entityManager->getQueryBuilder();
            $queryExecutor = $this->entityManager->getQueryExecutor();

            foreach ($this->targetLinkList as $link) {
                $relationDefs = $targetListDefs !== null && $targetListDefs->hasRelation($link)
                    ? $targetListDefs->getRelation($link)
                    : null;

                $foreignEntityType = $relationDefs?->tryGetForeignEntityType();
                $relationName = $relationDefs !== null && $relationDefs->hasRelationshipName()
                    ? $relationDefs->getRelationshipName()
                    : '';

                if (
                    $relationDefs === null ||
                    !$relationDefs->isManyToMany() ||
                    $relationName === '' ||
                    !$foreignEntityType ||
                    ($relationDefs->hasKey() && $relationDefs->getKey() !== Attribute::ID)
                ) {
                    foreach ($entityById as $idStr => $entity) {
                        $fallbackEntityType = $foreignEntityType
                            ?? $entity->getRelationParam($link, RelationParam::ENTITY);

                        if (!is_string($fallbackEntityType) || $fallbackEntityType === '') {
                            continue;
                        }

                        $counts[$idStr] += $this->entityManager
                            ->getRDBRepository($fallbackEntityType)
                            ->join('targetLists')
                            ->where([
                                'targetListsMiddle.targetListId' => $idMap[$idStr],
                                'targetListsMiddle.optedOut' => true,
                            ])
                            ->count();
                    }

                    continue;
                }

                $fromAlias = lcfirst($foreignEntityType);
                $middleAlias = lcfirst($relationName);

                if ($middleAlias === $fromAlias) {
                    $middleAlias .= 'Middle';
                }

                $nearKey = $relationDefs->hasMidKey()
                    ? $relationDefs->getMidKey()
                    : lcfirst(TargetList::ENTITY_TYPE) . 'Id';

                $distantKey = $relationDefs->hasForeignMidKey()
                    ? $relationDefs->getForeignMidKey()
                    : lcfirst($foreignEntityType) . 'Id';

                $foreignKey = $relationDefs->hasForeignKey()
                    ? $relationDefs->getForeignKey()
                    : Attribute::ID;

                $relationConditions = $relationDefs->getParam(RelationParam::CONDITIONS);

                foreach ($idChunks as $chunk) {
                    $joinConditions = [
                        $distantKey . ':' => $foreignKey,
                        $nearKey => $chunk,
                        Attribute::DELETED => false,
                        'optedOut' => true,
                    ];

                    if (is_array($relationConditions) && $relationConditions !== []) {
                        $prefixedConditions = $this->prefixRelationConditions($relationConditions, $middleAlias);

                        if ($prefixedConditions !== []) {
                            $joinConditions[] = $prefixedConditions;
                        }
                    }

                    $targetListAlias = 'targetLists';

                    if ($targetListAlias === $fromAlias || $targetListAlias === $middleAlias) {
                        $targetListAlias .= 'Owner';
                    }

                    $query = $queryBuilder
                        ->select()
                        ->from($foreignEntityType, $fromAlias)
                        ->select([
                            Selection::create(Expression::column($middleAlias . '.' . $nearKey), self::OWNER_ID_ALIAS),
                            Selection::create(
                                Expression::create('COUNT:(' . $fromAlias . '.' . Attribute::ID . ')'),
                                self::COUNT_ALIAS,
                            ),
                        ])
                        ->join(ucfirst($relationName), $middleAlias, $joinConditions)
                        ->join(TargetList::ENTITY_TYPE, $targetListAlias, [
                            Attribute::ID . ':' => $middleAlias . '.' . $nearKey,
                            Attribute::DELETED => false,
                        ])
                        ->group(Expression::column($middleAlias . '.' . $nearKey))
                        ->build();

                    $sth = $queryExecutor->execute($query);

                    while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                        $rawOwnerId = $row[self::OWNER_ID_ALIAS] ?? null;

                        if (!is_string($rawOwnerId) && !is_int($rawOwnerId)) {
                            continue;
                        }

                        $ownerId = (string) $rawOwnerId;

                        if (array_key_exists($ownerId, $counts)) {
                            $counts[$ownerId] += (int) ($row[self::COUNT_ALIAS] ?? 0);
                        }
                    }
                }
            }
        }

        foreach ($entityList as $entity) {
            $rawId = $entity->get(Attribute::ID);
            $idStr = (is_string($rawId) || is_int($rawId)) && (string) $rawId !== ''
                ? (string) $rawId
                : null;

            $entity->set('optedOutCount', $idStr !== null ? ($counts[$idStr] ?? 0) : 0);
        }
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
