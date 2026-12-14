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

namespace Espo\Classes\Record\PipelineStage;

use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\Restorer;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Pipeline\CacheClearer;
use Espo\Tools\Pipeline\MoveService;
use RuntimeException;
use WeakReference;

/**
 * @implements Restorer<PipelineStage>
 * @noinspection PhpUnused
 */
class DeletedRestorer implements Restorer, EntityManagerAware
{
    /** @var array<string, int> */
    private static array $cascadeRestoreDepth = [];

    /** @var array<string, int> */
    private static array $cascadeRestoredCount = [];

    private ?EntityManager $entityManager = null;

    public function __construct(
        private DefaultRestorer $defaultRestorer,
        private CacheClearer $cacheClearer,
        private MoveService $moveService,
    ) {}

    /**
     * @internal
     */
    public static function beginCascadeRestore(string $pipelineId): void
    {
        self::$cascadeRestoreDepth[$pipelineId] = (self::$cascadeRestoreDepth[$pipelineId] ?? 0) + 1;

        if (self::$cascadeRestoreDepth[$pipelineId] === 1) {
            self::$cascadeRestoredCount[$pipelineId] = 0;
        }
    }

    /**
     * @internal
     * @return int Number of PipelineStage rows restored during the cascade scope.
     */
    public static function endCascadeRestore(string $pipelineId): int
    {
        $depth = (self::$cascadeRestoreDepth[$pipelineId] ?? 0) - 1;

        if ($depth <= 0) {
            $count = self::$cascadeRestoredCount[$pipelineId] ?? 0;
            unset(self::$cascadeRestoreDepth[$pipelineId], self::$cascadeRestoredCount[$pipelineId]);

            return $count;
        }

        self::$cascadeRestoreDepth[$pipelineId] = $depth;

        return self::$cascadeRestoredCount[$pipelineId] ?? 0;
    }

    /**
     * Whether raw active orders form a valid contiguous 0-based [0..N-1] or 1-based [1..N] sequence.
     *
     * @internal
     * @param list<mixed> $rawOrders
     */
    public static function isValidContiguousOrderList(array $rawOrders): bool
    {
        $count = count($rawOrders);

        if ($count === 0) {
            return true;
        }

        /** @var array<int, true> $seen */
        $seen = [];
        $min = PHP_INT_MAX;
        $max = PHP_INT_MIN;

        foreach ($rawOrders as $raw) {
            if ($raw === null || !is_numeric($raw)) {
                return false;
            }

            $val = (int) $raw;

            if ($val < 0 || isset($seen[$val])) {
                return false;
            }

            $seen[$val] = true;

            if ($val < $min) {
                $min = $val;
            }

            if ($val > $max) {
                $max = $val;
            }
        }

        return ($min === 0 && $max === $count - 1) || ($min === 1 && $max === $count);
    }

    public function setEntityManager(EntityManager $entityManager): void
    {
        $this->entityManager = $entityManager;
    }

    /**
     * @inheritDoc
     */
    public function restore(Entity $entity): void
    {
        $entityManager = $this->entityManager;

        if ($entityManager === null) {
            throw new RuntimeException('EntityManager is required to restore PipelineStage atomically.');
        }

        $txManager = $entityManager->getTransactionManager();

        $txManager->run(function () use ($entity, $entityManager, $txManager): void {
            $pipelineId = $entity->get('pipelineId');

            if (!is_string($pipelineId) || $pipelineId === '') {
                throw new Conflict('Cannot restore a pipeline stage without a parent pipeline.');
            }

            // Lock active parent Pipeline row FIRST: blocks restoring an orphan stage under a
            // soft-deleted Pipeline AND serializes concurrent restores even when 0 active
            // sibling stages exist (zero MariaDB gap-lock deadlock, zero PG 0-row race).
            $parentPipeline = $entityManager
                ->getRDBRepositoryByClass(Pipeline::class)
                ->select([Attribute::ID])
                ->where([Attribute::ID => $pipelineId])
                ->forUpdate()
                ->findOne();

            if ($parentPipeline === null) {
                throw new Conflict('Cannot restore a pipeline stage whose parent pipeline is deleted or missing.');
            }

            // Lock all sibling stages (including soft-deleted target) in ascending-ID order BEFORE
            // restoring to match MoveService::lockRows() (zero AB-BA lock inversion, zero TOCTOU).
            $lockedRows = $entityManager
                ->getRDBRepositoryByClass(PipelineStage::class)
                ->clone(
                    SelectBuilder::create()
                        ->from(PipelineStage::ENTITY_TYPE)
                        ->select([Attribute::ID, PipelineStage::FIELD_ORDER, Attribute::DELETED])
                        ->where(['pipelineId' => $pipelineId])
                        ->withDeleted()
                        ->order(Attribute::ID)
                        ->forUpdate()
                        ->build()
                )
                ->find();

            $targetFound = false;
            $alreadyActive = false;
            $liveOrder = $entity->get(PipelineStage::FIELD_ORDER);
            /** @var array<int, true> $activeOrderSet */
            $activeOrderSet = [];
            $hasSiblingAnomaly = false;

            foreach ($lockedRows as $row) {
                $isDeleted = (bool) $row->get(Attribute::DELETED);

                if ($row->getId() === $entity->getId()) {
                    $targetFound = true;
                    $alreadyActive = !$isDeleted;
                    $liveOrder = $row->get(PipelineStage::FIELD_ORDER);

                    continue;
                }

                if ($isDeleted) {
                    continue;
                }

                $rowOrder = $row->get(PipelineStage::FIELD_ORDER);

                if ($rowOrder === null || !is_numeric($rowOrder) || (int) $rowOrder < 0) {
                    $hasSiblingAnomaly = true;
                } else {
                    $intRowOrder = (int) $rowOrder;

                    if (isset($activeOrderSet[$intRowOrder])) {
                        $hasSiblingAnomaly = true;
                    }

                    $activeOrderSet[$intRowOrder] = true;
                }
            }

            if (!$targetFound) {
                throw new Conflict('Cannot restore a pipeline stage that does not exist under the locked parent pipeline.');
            }

            if ($alreadyActive) {
                $this->syncEntityAttributes(
                    $entity,
                    [
                        Attribute::DELETED => false,
                        PipelineStage::FIELD_ORDER => $liveOrder,
                    ],
                    $txManager
                );

                return;
            }

            $inCascadeRestore = (self::$cascadeRestoreDepth[$pipelineId] ?? 0) > 0;

            $this->defaultRestorer->restore($entity);

            if ($inCascadeRestore) {
                self::$cascadeRestoredCount[$pipelineId] = (self::$cascadeRestoredCount[$pipelineId] ?? 0) + 1;

                $this->syncEntityAttributes(
                    $entity,
                    [
                        Attribute::DELETED => false,
                        PipelineStage::FIELD_ORDER => $liveOrder,
                    ],
                    $txManager
                );

                $txManager->addAfterCommitCallback(function (): void {
                    $this->cacheClearer->clear();
                });

                return;
            }

            $combinedOrders = array_keys($activeOrderSet);
            $combinedOrders[] = $liveOrder;

            $needsReorder = $hasSiblingAnomaly ||
                !self::isValidContiguousOrderList($combinedOrders) ||
                ($activeOrderSet !== [] && min(array_keys($activeOrderSet)) >= 1 && (int) $liveOrder === 0);

            if ($needsReorder) {
                $this->moveService->reOrder(PipelineStage::class, $pipelineId);

                $refreshed = $entityManager
                    ->getRDBRepositoryByClass(PipelineStage::class)
                    ->select([Attribute::ID, PipelineStage::FIELD_ORDER])
                    ->where([Attribute::ID => $entity->getId()])
                    ->findOne();

                $syncAttrs = [Attribute::DELETED => false];

                if ($refreshed !== null) {
                    $syncAttrs[PipelineStage::FIELD_ORDER] = $refreshed->get(PipelineStage::FIELD_ORDER);
                }

                $this->syncEntityAttributes($entity, $syncAttrs, $txManager);
            } else {
                $this->syncEntityAttributes(
                    $entity,
                    [
                        Attribute::DELETED => false,
                        PipelineStage::FIELD_ORDER => $liveOrder,
                    ],
                    $txManager
                );
            }

            $txManager->addAfterCommitCallback(function (): void {
                $this->cacheClearer->clear();
            });
        });
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function syncEntityAttributes(Entity $entity, array $attributes, TransactionManager $txManager): void
    {
        $needsSync = false;

        foreach ($attributes as $attr => $value) {
            if (
                !$entity->has($attr) ||
                $entity->get($attr) !== $value ||
                !$entity->hasFetched($attr) ||
                $entity->getFetched($attr) !== $value
            ) {
                $needsSync = true;

                break;
            }
        }

        if (!$needsSync) {
            return;
        }

        $entityRef = WeakReference::create($entity);

        if ($entity instanceof BaseEntity) {
            $saveState = $entity->captureSaveState();

            $txManager->addAfterRollbackCallback(
                static function () use ($entityRef, $saveState): void {
                    $target = $entityRef->get();

                    if ($target instanceof BaseEntity) {
                        $target->restoreSaveState($saveState);
                    }
                }
            );
        } else {
            $prev = [];

            foreach (array_keys($attributes) as $attr) {
                $had = $entity->has($attr);
                $hadFetched = $entity->hasFetched($attr);
                $prev[$attr] = [
                    'has' => $had,
                    'value' => $had ? $entity->get($attr) : null,
                    'hasFetched' => $hadFetched,
                    'fetched' => $hadFetched ? $entity->getFetched($attr) : null,
                ];
            }

            $txManager->addAfterRollbackCallback(
                static function () use ($entityRef, $prev): void {
                    $target = $entityRef->get();

                    if ($target === null) {
                        return;
                    }

                    foreach ($prev as $attr => $state) {
                        if ($state['has']) {
                            $target->set($attr, $state['value']);
                        } elseif ($target->has($attr)) {
                            $target->clear($attr);
                        }

                        if ($state['hasFetched']) {
                            $target->setFetched($attr, $state['fetched']);
                        }
                    }
                }
            );
        }

        foreach ($attributes as $attr => $value) {
            $entity->set($attr, $value);
            $entity->setFetched($attr, $value);
        }
    }
}
