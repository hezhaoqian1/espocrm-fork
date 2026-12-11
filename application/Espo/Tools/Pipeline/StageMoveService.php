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

use Espo\Core\Exceptions\Conflict;
use Espo\Entities\PipelineStage;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Type\AttributeType;
use RuntimeException;
use Throwable;
use UnexpectedValueException;
use WeakReference;

class StageMoveService
{
    public function __construct(
        private EntityManager $entityManager,
        private CacheClearer $cacheClearer,
    ) {}

    /**
     * @throws Conflict
     */
    public function moveUp(PipelineStage $stage): void
    {
        $this->move($stage, -1);
    }

    /**
     * @throws Conflict
     */
    public function moveDown(PipelineStage $column): void
    {
        $this->move($column, 1);
    }

    /**
     * @throws Conflict
     */
    private function move(PipelineStage $stage, int $direction): void
    {
        $transactionManager = $this->entityManager->getTransactionManager();

        $transactionManager->run(function () use ($stage, $direction, $transactionManager): void {
            $savedState = $stage->captureSaveState();
            $stageRef = WeakReference::create($stage);

            $transactionManager->addAfterRollbackCallback(
                static function () use ($stageRef, $savedState): void {
                    $stageRef->get()?->restoreSaveState($savedState);
                }
            );

            try {
                $columns = $this->lockStagesForPipeline($stage);
                $index = $this->getIndex($columns, $stage);

                $liveStage = $columns[$index];
                $anotherColumn = $columns[$index + $direction] ?? null;

                if (!$anotherColumn) {
                    throw new Conflict($direction < 0 ? "Can't move first." : "Can't move last.");
                }

                if ($anotherColumn->getMappedStatus() !== $liveStage->getMappedStatus()) {
                    throw new Conflict("Can't break status order.");
                }

                $modified = $this->computeSwappedStages($columns, $index, $index + $direction);

                usort(
                    $modified,
                    static fn (PipelineStage $a, PipelineStage $b): int => strcmp($a->getId(), $b->getId())
                );

                foreach ($modified as $item) {
                    $this->entityManager->saveEntity($item);
                }

                $finalOrder = $liveStage->get(PipelineStage::FIELD_ORDER);
                $stage->set(PipelineStage::FIELD_ORDER, $finalOrder);
                $stage->setFetched(PipelineStage::FIELD_ORDER, $finalOrder);

                $transactionManager->addAfterCommitCallback(fn () => $this->cacheClearer->clear());
            } catch (Throwable $e) {
                $stage->restoreSaveState($savedState);

                throw $e;
            }
        });
    }

    /**
     * @return list<PipelineStage>
     */
    private function lockStagesForPipeline(PipelineStage $stage): array
    {
        $pipelineId = $this->resolvePipelineId($stage);

        $columns = $pipelineId !== null && $pipelineId !== '' ?
            $this->fetchLockedStagesByPipelineId($pipelineId) :
            [];

        if ($this->findIndex($columns, $stage->getId()) < 0) {
            $lockedSelf = $this->fetchLockedStageById($stage->getId());

            if (!$lockedSelf) {
                throw new RuntimeException("Stage not found.");
            }

            $livePipelineId = $lockedSelf->get(PipelineStage::ATTR_PIPELINE_ID);

            if (!is_string($livePipelineId) || $livePipelineId === '') {
                throw new RuntimeException("Stage not found.");
            }

            $columns = $this->fetchLockedStagesByPipelineId($livePipelineId);
        }

        usort($columns, static function (PipelineStage $a, PipelineStage $b): int {
            $aRaw = $a->get(PipelineStage::FIELD_ORDER);
            $bRaw = $b->get(PipelineStage::FIELD_ORDER);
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

        return $columns;
    }

    private function resolvePipelineId(PipelineStage $stage): ?string
    {
        $raw = $stage->get(PipelineStage::ATTR_PIPELINE_ID);

        if (is_string($raw) && $raw !== '') {
            return $raw;
        }

        try {
            return $stage->getPipeline()->getId();
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    /**
     * @return list<PipelineStage>
     */
    private function fetchLockedStagesByPipelineId(string $pipelineId): array
    {
        $ownAttrs = $this->getOwnStorableAttributeList();
        $builder = $this->entityManager
            ->getRDBRepositoryByClass(PipelineStage::class)
            ->where([PipelineStage::ATTR_PIPELINE_ID => $pipelineId])
            ->order(Attribute::ID, Order::ASC)
            ->forUpdate();

        if ($ownAttrs !== []) {
            $builder->select($ownAttrs);
        }

        return array_values(iterator_to_array($builder->find()));
    }

    private function fetchLockedStageById(string $id): ?PipelineStage
    {
        $ownAttrs = $this->getOwnStorableAttributeList();
        $builder = $this->entityManager
            ->getRDBRepositoryByClass(PipelineStage::class)
            ->where([Attribute::ID => $id])
            ->forUpdate();

        if ($ownAttrs !== []) {
            $builder->select($ownAttrs);
        }

        return $builder->findOne();
    }

    /**
     * @return string[]
     */
    private function getOwnStorableAttributeList(): array
    {
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity(PipelineStage::ENTITY_TYPE);

        if (!$entityDefs) {
            return [];
        }

        $list = [];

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

            $list[] = $attrDefs->getName();
        }

        return $list;
    }

    /**
     * @param list<PipelineStage> $columns
     * @return list<PipelineStage>
     */
    private function computeSwappedStages(array $columns, int $index, int $targetIndex): array
    {
        $liveStage = $columns[$index];
        $anotherColumn = $columns[$targetIndex];

        $liveRaw = $liveStage->get(PipelineStage::FIELD_ORDER);
        $anotherRaw = $anotherColumn->get(PipelineStage::FIELD_ORDER);

        if ($liveRaw !== null && $anotherRaw !== null && (int) $liveRaw !== (int) $anotherRaw) {
            $liveOrder = (int) $liveRaw;
            $anotherOrder = (int) $anotherRaw;
            $hasCollision = false;

            foreach ($columns as $i => $col) {
                if ($i === $index || $i === $targetIndex) {
                    continue;
                }

                $raw = $col->get(PipelineStage::FIELD_ORDER);

                if ($raw !== null && ((int) $raw === $liveOrder || (int) $raw === $anotherOrder)) {
                    $hasCollision = true;

                    break;
                }
            }

            if (!$hasCollision) {
                $liveStage->setOrder($anotherOrder);
                $anotherColumn->setOrder($liveOrder);

                return [$liveStage, $anotherColumn];
            }
        }

        // Duplicate or null order tie: swap in sorted order and renormalize sequentially
        // so moving between equal/null orders is never a silent no-op.
        $baseOrder = null;

        foreach ($columns as $col) {
            $raw = $col->get(PipelineStage::FIELD_ORDER);

            if ($raw !== null) {
                $val = (int) $raw;
                $baseOrder = $baseOrder === null ? $val : min($baseOrder, $val);
            }
        }

        $baseOrder ??= 0;

        $reordered = $columns;
        $reordered[$index] = $anotherColumn;
        $reordered[$targetIndex] = $liveStage;

        $modified = [];

        foreach ($reordered as $pos => $col) {
            $desiredOrder = $baseOrder + $pos;
            $currentRaw = $col->get(PipelineStage::FIELD_ORDER);

            if ($currentRaw === null || (int) $currentRaw !== $desiredOrder) {
                $col->setOrder($desiredOrder);
                $modified[] = $col;
            }
        }

        return $modified;
    }

    /**
     * @param PipelineStage[] $columns
     */
    private function findIndex(array $columns, string $id): int
    {
        foreach ($columns as $i => $it) {
            if ($it->getId() === $id) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * @param PipelineStage[] $columns
     */
    private function getIndex(array $columns, PipelineStage $column): int
    {
        $index = $this->findIndex($columns, $column->getId());

        if ($index < 0) {
            throw new RuntimeException("Stage not found.");
        }

        return $index;
    }
}
