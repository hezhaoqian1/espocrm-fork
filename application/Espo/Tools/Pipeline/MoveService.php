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

namespace Espo\Tools\Pipeline;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Type\AttributeType;
use Throwable;
use WeakReference;

class MoveService
{
    public const string TYPE_TOP = 'top';
    public const string TYPE_BOTTOM = 'bottom';
    public const string TYPE_UP = 'up';
    public const string TYPE_DOWN = 'down';

    public function __construct(
        private EntityManager $entityManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private CacheClearer $cacheClearer,
    ) {}

    /**
     * @param self::TYPE_TOP|self::TYPE_BOTTOM|self::TYPE_UP|self::TYPE_DOWN $type
     * @throws BadRequest
     * @throws Forbidden
     */
    public function move(
        Pipeline $entity,
        string $type,
        SearchParams $searchParams,
    ): void {
        $baseQuery = $this->createSelectBuilder($searchParams, $entity)->build();
        $transactionManager = $this->entityManager->getTransactionManager();

        $transactionManager->run(function () use ($entity, $type, $baseQuery, $transactionManager): void {
            $savedState = $entity->captureSaveState();
            $entityRef = WeakReference::create($entity);

            // Register before any saveEntity()/refreshEntity() so LIFO rollback execution
            // restores S0 last (beats mid-swap repository callbacks and handles outer nested-tx rollbacks).
            $transactionManager->addAfterRollbackCallback(
                static function () use ($entityRef, $savedState): void {
                    $entityRef->get()?->restoreSaveState($savedState);
                }
            );

            try {
                $lockedRows = $this->lockRows($entity::class, null);
                $lockedSelf = null;

                foreach ($lockedRows as $row) {
                    if ($row->getId() === $entity->getId()) {
                        $lockedSelf = $row;

                        break;
                    }
                }

                if ($lockedSelf === null) {
                    return;
                }

                $liveOrder = $lockedSelf->get(Pipeline::FIELD_ORDER);
                $entity->set(Pipeline::FIELD_ORDER, $liveOrder);
                $entity->setFetched(Pipeline::FIELD_ORDER, $liveOrder);

                if ($type === self::TYPE_TOP) {
                    $this->moveToTop($entity, $baseQuery, $lockedRows);
                } else if ($type === self::TYPE_BOTTOM) {
                    $this->moveToBottom($entity, $baseQuery, $lockedRows);
                } else if ($type === self::TYPE_UP) {
                    $this->moveUp($entity, $baseQuery, $lockedRows);
                } else {
                    $this->moveDown($entity, $baseQuery, $lockedRows);
                }

                $sorted = $this->reOrderInternal($entity::class);

                foreach ($sorted as $row) {
                    if ($row->getId() === $entity->getId()) {
                        $finalOrder = $row->get(Pipeline::FIELD_ORDER);
                        $entity->set(Pipeline::FIELD_ORDER, $finalOrder);
                        $entity->setFetched(Pipeline::FIELD_ORDER, $finalOrder);

                        break;
                    }
                }

                $transactionManager->addAfterCommitCallback(fn () => $this->cacheClearer->clear());
            } catch (Throwable $e) {
                $entity->restoreSaveState($savedState);

                throw $e;
            }
        });
    }

    /**
     * @param class-string<Pipeline|PipelineStage> $className
     */
    public function reOrder(string $className, ?string $parentId = null): void
    {
        $this->entityManager
            ->getTransactionManager()
            ->run(fn () => $this->reOrderInternal($className, $parentId));
    }

    /**
     * @param class-string<Pipeline|PipelineStage> $className
     * @return list<Pipeline|PipelineStage>
     */
    private function reOrderInternal(string $className, ?string $parentId = null): array
    {
        $rows = $this->lockRows($className, $parentId);

        usort($rows, static function (Pipeline|PipelineStage $a, Pipeline|PipelineStage $b): int {
            $aRaw = $a->get(Pipeline::FIELD_ORDER);
            $bRaw = $b->get(Pipeline::FIELD_ORDER);
            $aOrder = $aRaw === null ? null : (int) $aRaw;
            $bOrder = $bRaw === null ? null : (int) $bRaw;

            if ($aOrder === null && $bOrder === null) {
                return strcmp($a->getId(), $b->getId());
            }

            if ($aOrder === null) {
                return -1;
            }

            if ($bOrder === null) {
                return 1;
            }

            if ($aOrder !== $bOrder) {
                return $aOrder <=> $bOrder;
            }

            return strcmp($a->getId(), $b->getId());
        });

        /** @var list<Pipeline|PipelineStage> $toSave */
        $toSave = [];

        foreach ($rows as $i => $entity) {
            $order = $i + 1;

            if ($entity->get(Pipeline::FIELD_ORDER) === $order) {
                continue;
            }

            $entity->set(Pipeline::FIELD_ORDER, $order);
            $toSave[] = $entity;
        }

        usort($toSave, static fn (Pipeline|PipelineStage $a, Pipeline|PipelineStage $b): int => strcmp($a->getId(), $b->getId()));

        foreach ($toSave as $entity) {
            $this->entityManager->saveEntity($entity, [SaveOption::SKIP_HOOKS => true]);
        }

        return $rows;
    }

    /**
     * Acquire ascending-id FOR UPDATE locks on direct columns only and drain the lazy SthCollection.
     *
     * @param class-string<Pipeline|PipelineStage> $className
     * @return list<Pipeline|PipelineStage>
     */
    private function lockRows(string $className, ?string $parentId): array
    {
        $builder = $this->entityManager
            ->getRDBRepositoryByClass($className)
            ->select([Attribute::ID, Pipeline::FIELD_ORDER])
            ->order(Attribute::ID)
            ->forUpdate();

        if ($className === PipelineStage::class) {
            $builder->where([
                PipelineStage::ATTR_PIPELINE_ID => $parentId,
            ]);
        }

        /** @var list<Pipeline|PipelineStage> $rows */
        $rows = [];

        foreach ($builder->find() as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function createSelectBuilder(
        SearchParams $searchParams,
        Pipeline $entity,
    ): SelectBuilder {

        /** @noinspection PhpRedundantOptionalArgumentInspection */
        return $this->selectBuilderFactory
            ->create()
            ->from($entity::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withStrictAccessControl()
            ->buildQueryBuilder()
            ->limit(null, null)
            ->order([]);
    }

    /**
     * @param list<Pipeline|PipelineStage> $lockedRows
     */
    private function moveUp(
        Pipeline $entity,
        Select $baseQuery,
        array $lockedRows,
    ): void {
        $targetRow = $this->findNeighborRow($entity, self::TYPE_UP, $baseQuery, $lockedRows);

        if (!$targetRow) {
            return;
        }

        $another = $this->fetchLockedPipelineById($entity::class, $targetRow->getId());

        if (!$another) {
            return;
        }

        $index = $entity->getOrder();
        $targetOrder = (int) $targetRow->get(Pipeline::FIELD_ORDER);

        $entity->set(Pipeline::FIELD_ORDER, $targetOrder);
        $another->set(Pipeline::FIELD_ORDER, $index);

        $this->savePairInIdOrder($entity, $another);
    }

    /**
     * @param list<Pipeline|PipelineStage> $lockedRows
     */
    private function moveDown(
        Pipeline $entity,
        Select $baseQuery,
        array $lockedRows,
    ): void {
        $targetRow = $this->findNeighborRow($entity, self::TYPE_DOWN, $baseQuery, $lockedRows);

        if (!$targetRow) {
            return;
        }

        $another = $this->fetchLockedPipelineById($entity::class, $targetRow->getId());

        if (!$another) {
            return;
        }

        $index = $entity->getOrder();
        $targetOrder = (int) $targetRow->get(Pipeline::FIELD_ORDER);

        $entity->set(Pipeline::FIELD_ORDER, $targetOrder);
        $another->set(Pipeline::FIELD_ORDER, $index);

        $this->savePairInIdOrder($entity, $another);

        $this->entityManager->refreshEntity($entity);
        $this->entityManager->refreshEntity($another);
    }

    /**
     * @param list<Pipeline|PipelineStage> $lockedRows
     */
    private function moveToTop(
        Pipeline $entity,
        Select $baseQuery,
        array $lockedRows,
    ): void {
        $targetRow = $this->findNeighborRow($entity, self::TYPE_TOP, $baseQuery, $lockedRows);

        if (!$targetRow) {
            return;
        }

        $entity->set(Pipeline::FIELD_ORDER, ((int) $targetRow->get(Pipeline::FIELD_ORDER)) - 1);

        $this->entityManager->saveEntity($entity);
    }

    /**
     * @param list<Pipeline|PipelineStage> $lockedRows
     */
    private function moveToBottom(
        Pipeline $entity,
        Select $baseQuery,
        array $lockedRows,
    ): void {
        $targetRow = $this->findNeighborRow($entity, self::TYPE_BOTTOM, $baseQuery, $lockedRows);

        if (!$targetRow) {
            return;
        }

        $entity->set(Pipeline::FIELD_ORDER, ((int) $targetRow->get(Pipeline::FIELD_ORDER)) + 1);

        $this->entityManager->saveEntity($entity);
    }

    /**
     * Compute the target neighbor strictly from FOR UPDATE live-locked rows (avoiding stale
     * REPEATABLE READ T0 snapshots inside nested transactions) intersected with $baseQuery visibility.
     *
     * @param self::TYPE_TOP|self::TYPE_BOTTOM|self::TYPE_UP|self::TYPE_DOWN $type
     * @param list<Pipeline|PipelineStage> $lockedRows
     */
    private function findNeighborRow(
        Pipeline $entity,
        string $type,
        Select $baseQuery,
        array $lockedRows,
    ): ?Pipeline {
        $liveOrderRaw = $entity->get(Pipeline::FIELD_ORDER);

        if ($liveOrderRaw === null) {
            return null;
        }

        $liveOrder = (int) $liveOrderRaw;
        $selfId = $entity->getId();
        $wantLess = $type === self::TYPE_UP || $type === self::TYPE_TOP;
        $wantDesc = $type === self::TYPE_UP || $type === self::TYPE_BOTTOM;

        /** @var list<Pipeline> $candidates */
        $candidates = [];

        foreach ($lockedRows as $row) {
            if (!$row instanceof Pipeline || $row->getId() === $selfId) {
                continue;
            }

            $rowOrderRaw = $row->get(Pipeline::FIELD_ORDER);

            if ($rowOrderRaw === null) {
                continue;
            }

            $rowOrder = (int) $rowOrderRaw;

            if ($wantLess ? ($rowOrder < $liveOrder) : ($rowOrder > $liveOrder)) {
                $candidates[] = $row;
            }
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, static function (Pipeline $a, Pipeline $b) use ($wantDesc): int {
            $aOrder = (int) $a->get(Pipeline::FIELD_ORDER);
            $bOrder = (int) $b->get(Pipeline::FIELD_ORDER);

            if ($aOrder !== $bOrder) {
                return $wantDesc ? ($bOrder <=> $aOrder) : ($aOrder <=> $bOrder);
            }

            return strcmp($a->getId(), $b->getId());
        });

        if ($this->isFilterlessBaseQuery($baseQuery)) {
            return $candidates[0];
        }

        /** @var list<string> $candidateIds */
        $candidateIds = array_map(static fn (Pipeline $r): string => $r->getId(), $candidates);

        $visBuilder = $this->entityManager
            ->getRDBRepositoryByClass($entity::class)
            ->clone($baseQuery)
            ->select([Attribute::ID])
            ->where([Attribute::ID => $candidateIds]);

        if ($this->isJoinFreeScalarQuery($baseQuery)) {
            $visBuilder->forUpdate();
        }

        $visibleCollection = $visBuilder->find();

        /** @var array<string, true> $visibleIdSet */
        $visibleIdSet = [];

        foreach ($visibleCollection as $visRow) {
            $visibleIdSet["\0" . $visRow->getId()] = true;
        }

        foreach ($candidates as $candidate) {
            if (isset($visibleIdSet["\0" . $candidate->getId()])) {
                return $candidate;
            }
        }

        return null;
    }

    private function isFilterlessBaseQuery(Select $query): bool
    {
        $raw = $query->getRaw();

        foreach ([
            'whereClause',
            'joins',
            'leftJoins',
            'havingClause',
            'groupBy',
            'distinct',
            'fromQuery',
            'customWhere',
            'customHaving',
            'customJoin',
            'withRecursive',
        ] as $key) {
            if (!empty($raw[$key])) {
                return false;
            }
        }

        return true;
    }

    private function isJoinFreeScalarQuery(Select $query): bool
    {
        $raw = $query->getRaw();

        foreach ([
            'joins',
            'leftJoins',
            'havingClause',
            'groupBy',
            'distinct',
            'fromQuery',
            'customJoin',
            'customHaving',
            'customWhere',
            'forShare',
            'withRecursive',
        ] as $key) {
            if (!empty($raw[$key])) {
                return false;
            }
        }

        if (isset($raw['whereClause']) && $this->whereClauseContainsSubquery($raw['whereClause'])) {
            return false;
        }

        return true;
    }

    private function whereClauseContainsSubquery(mixed $clause): bool
    {
        if ($clause instanceof Query) {
            return true;
        }

        if ($clause instanceof WhereItem) {
            return $this->whereClauseContainsSubquery($clause->getRaw());
        }

        if (!is_array($clause)) {
            return false;
        }

        foreach ($clause as $key => $value) {
            if (is_string($key)) {
                $normalized = strtolower(trim($key));

                if (
                    $normalized === 'exists' ||
                    str_ends_with($normalized, '=s') ||
                    str_ends_with($normalized, '!=s') ||
                    preg_match('/(?:=|!=|>|<|>=|<=)(?:any|all)$/', $normalized) === 1
                ) {
                    return true;
                }
            }

            if ($this->whereClauseContainsSubquery($value)) {
                return true;
            }
        }

        return false;
    }

    private function savePairInIdOrder(Pipeline $a, Pipeline $b): void
    {
        if (strcmp($a->getId(), $b->getId()) <= 0) {
            $this->entityManager->saveEntity($a);
            $this->entityManager->saveEntity($b);

            return;
        }

        $this->entityManager->saveEntity($b);
        $this->entityManager->saveEntity($a);
    }

    /**
     * Fetch a single already-locked Pipeline row via FOR UPDATE selecting only own-table
     * storable columns (prevents MariaDB LEFT JOIN user lock amplification and PostgreSQL 0A000).
     *
     * @param class-string<Pipeline> $className
     */
    private function fetchLockedPipelineById(string $className, string $id): ?Pipeline
    {
        $builder = $this->entityManager
            ->getRDBRepositoryByClass($className)
            ->where([Attribute::ID => $id])
            ->forUpdate();

        $ownAttrs = $this->getOwnStorableAttributeList($className::ENTITY_TYPE);

        if ($ownAttrs !== []) {
            $builder->select($ownAttrs);
        }

        return $builder->findOne();
    }

    /**
     * @return list<string>
     */
    private function getOwnStorableAttributeList(string $entityType): array
    {
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        if ($entityDefs === null) {
            return [];
        }

        $attrs = [];

        foreach ($entityDefs->getAttributeList() as $attrDefs) {
            if (
                $attrDefs->isNotStorable() ||
                $attrDefs->getType() === AttributeType::FOREIGN ||
                $attrDefs->getParam('select') !== null
            ) {
                continue;
            }

            $source = $attrDefs->getParam('source');

            if (is_string($source) && $source !== '' && $source !== 'db') {
                continue;
            }

            $attrs[] = $attrDefs->getName();
        }

        return $attrs;
    }
}
