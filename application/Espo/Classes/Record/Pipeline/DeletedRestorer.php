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

namespace Espo\Classes\Record\Pipeline;

use Espo\Classes\Record\PipelineStage\DeletedRestorer as PipelineStageDeletedRestorer;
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
 * @implements Restorer<Pipeline>
 * @noinspection PhpUnused
 */
class DeletedRestorer implements Restorer, EntityManagerAware
{
    private ?EntityManager $entityManager = null;

    public function __construct(
        private DefaultRestorer $defaultRestorer,
        private CacheClearer $cacheClearer,
        private MoveService $moveService,
    ) {}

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
            throw new RuntimeException('EntityManager is required to restore Pipeline atomically.');
        }

        $txManager = $entityManager->getTransactionManager();

        $txManager->run(function () use ($entity, $entityManager, $txManager): void {
            // Lock all Pipeline rows (including soft-deleted) in ascending-ID order BEFORE restoring
            // so concurrent restores serialize even when 0 active rows exist (zero AB-BA inversion,
            // zero 0-row PostgreSQL duplicate-order race).
            $lockedRows = $entityManager
                ->getRDBRepositoryByClass(Pipeline::class)
                ->clone(
                    SelectBuilder::create()
                        ->from(Pipeline::ENTITY_TYPE)
                        ->select([Attribute::ID, Pipeline::FIELD_ORDER, Attribute::DELETED])
                        ->withDeleted()
                        ->order(Attribute::ID)
                        ->forUpdate()
                        ->build()
                )
                ->find();

            $targetFound = false;
            $alreadyActive = false;
            $liveOrder = $entity->get(Pipeline::FIELD_ORDER);
            /** @var array<int, true> $activeOrderSet */
            $activeOrderSet = [];
            $activeCount = 0;
            $hasSiblingAnomaly = false;

            foreach ($lockedRows as $row) {
                $isDeleted = (bool) $row->get(Attribute::DELETED);

                if ($row->getId() === $entity->getId()) {
                    $targetFound = true;
                    $alreadyActive = !$isDeleted;
                    $liveOrder = $row->get(Pipeline::FIELD_ORDER);

                    continue;
                }

                if ($isDeleted) {
                    continue;
                }

                $activeCount++;
                $rowOrder = $row->get(Pipeline::FIELD_ORDER);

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
                throw new Conflict('Cannot restore a pipeline that does not exist.');
            }

            if ($alreadyActive) {
                $this->syncEntityAttributes(
                    $entity,
                    [
                        Attribute::DELETED => false,
                        Pipeline::FIELD_ORDER => $liveOrder,
                    ],
                    $txManager
                );

                return;
            }

            $needsReorder = $hasSiblingAnomaly ||
                $liveOrder === null ||
                !is_numeric($liveOrder) ||
                (int) $liveOrder < 0 ||
                (int) $liveOrder > $activeCount ||
                isset($activeOrderSet[(int) $liveOrder]);

            if (!$needsReorder && $activeOrderSet !== []) {
                $combinedMax = max((int) $liveOrder, max(array_keys($activeOrderSet)));

                if ($combinedMax > $activeCount) {
                    $needsReorder = true;
                }
            }

            $pipelineId = $entity->getId();
            PipelineStageDeletedRestorer::beginCascadeRestore($pipelineId);
            $restoredStageCount = 0;

            try {
                $this->defaultRestorer->restore($entity);
            } finally {
                $restoredStageCount = PipelineStageDeletedRestorer::endCascadeRestore($pipelineId);
            }

            if ($restoredStageCount > 0) {
                $activeStages = $entityManager
                    ->getRDBRepositoryByClass(PipelineStage::class)
                    ->clone(
                        SelectBuilder::create()
                            ->from(PipelineStage::ENTITY_TYPE)
                            ->select([Attribute::ID, PipelineStage::FIELD_ORDER])
                            ->where([PipelineStage::ATTR_PIPELINE_ID => $pipelineId])
                            ->order(Attribute::ID)
                            ->forUpdate()
                            ->build()
                    )
                    ->find();

                $stageOrders = [];

                foreach ($activeStages as $activeStage) {
                    $stageOrders[] = $activeStage->get(PipelineStage::FIELD_ORDER);
                }

                if (!PipelineStageDeletedRestorer::isValidContiguousOrderList($stageOrders)) {
                    $this->moveService->reOrder(PipelineStage::class, $pipelineId);
                }
            }

            if ($needsReorder) {
                $this->moveService->reOrder(Pipeline::class);

                $refreshed = $entityManager
                    ->getRDBRepositoryByClass(Pipeline::class)
                    ->select([Attribute::ID, Pipeline::FIELD_ORDER])
                    ->where([Attribute::ID => $entity->getId()])
                    ->findOne();

                $syncAttrs = [Attribute::DELETED => false];

                if ($refreshed !== null) {
                    $syncAttrs[Pipeline::FIELD_ORDER] = $refreshed->get(Pipeline::FIELD_ORDER);
                }

                $this->syncEntityAttributes($entity, $syncAttrs, $txManager);
            } else {
                $this->syncEntityAttributes(
                    $entity,
                    [
                        Attribute::DELETED => false,
                        Pipeline::FIELD_ORDER => $liveOrder,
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
