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
use Espo\Core\Select\SelectBuilderFactory;

use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Where\AndGroup;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Part\WhereItem;
use RuntimeException;

class Finder
{
    private const LIMIT = 5;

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

        foreach ($this->splitOrBranches($where) as $branch) {
            $branchWhere = $this->withExcludedIds($branch, $excludedIds);

            $duplicate = $repository
                ->where($branchWhere)
                ->select(Attribute::ID)
                ->findOne();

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

        $ids = [];
        $excludedIds = $entity->hasId() ? [$entity->getId()] : [];

        foreach ($this->splitOrBranches($where) as $branch) {
            $remaining = self::LIMIT - count($ids);

            if ($remaining <= 0) {
                break;
            }

            $branchWhere = $this->withExcludedIds($branch, $excludedIds);

            $branchCollection = $repository
                ->clone($baseQuery)
                ->select([Attribute::ID])
                ->where($branchWhere)
                ->distinct()
                ->limit(0, $remaining)
                ->find();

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

        $collection = $repository
            ->clone($baseQuery)
            ->where([Attribute::ID => $ids])
            ->find();

        return count($collection) > 0 ? $collection : null;
    }

    /**
     * Split a top-level OR disjunction into individual branch WhereItems so each
     * branch can use its own index instead of forcing a full-table scan across
     * LEFT JOINs.
     *
     * @return WhereItem[]
     */
    private function splitOrBranches(WhereItem $where): array
    {
        $rawOr = $this->extractTopLevelOr($where);

        if ($rawOr === null || count($rawOr) <= 1) {
            return [$where];
        }

        $branches = [];

        foreach ($rawOr as $key => $value) {
            if (is_int($key)) {
                if (!is_array($value)) {
                    return [$where];
                }

                while (count($value) === 1 && array_key_exists(0, $value) && is_array($value[0])) {
                    $value = $value[0];
                }

                if (
                    !$this->isNonEmptyWhereArray($value) ||
                    (count($value) === 1 && array_key_exists(0, $value) && !is_array($value[0]))
                ) {
                    return [$where];
                }

                $branches[] = AndGroup::fromRaw($value);

                continue;
            }

            if ($key === 'AND' || $key === 'OR' || $key === 'NOT') {
                if (!is_array($value) || !$this->isNonEmptyWhereArray($value)) {
                    return [$where];
                }
            }

            $branches[] = AndGroup::fromRaw([$key => $value]);
        }

        return $branches;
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
            if (is_int($key)) {
                if (is_array($value) && $this->isNonEmptyWhereArray($value)) {
                    return true;
                }

                continue;
            }

            if ($key === 'AND' || $key === 'OR' || $key === 'NOT') {
                if (is_array($value) && $this->isNonEmptyWhereArray($value)) {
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
