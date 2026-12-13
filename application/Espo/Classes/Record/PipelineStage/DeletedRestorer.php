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
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\Restorer;
use Espo\Entities\PipelineStage;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Pipeline\CacheClearer;
use Espo\Tools\Pipeline\MoveService;

/**
 * @implements Restorer<PipelineStage>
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
            $this->defaultRestorer->restore($entity);
            $this->cacheClearer->clear();

            return;
        }

        $txManager = $entityManager->getTransactionManager();

        $txManager->run(function () use ($entity, $entityManager, $txManager): void {
            $pipelineId = $entity->get('pipelineId');
            $order = $entity->get(PipelineStage::FIELD_ORDER);
            $needsReorder = false;

            if (is_string($pipelineId) && $pipelineId !== '') {
                // Lock active sibling stages in ascending-ID order BEFORE restoring to match
                // MoveService::lockRows() (zero AB-BA lock inversion, zero unlocked TOCTOU).
                $lockedRows = $entityManager
                    ->getRDBRepositoryByClass(PipelineStage::class)
                    ->select([Attribute::ID, PipelineStage::FIELD_ORDER])
                    ->where(['pipelineId' => $pipelineId])
                    ->order(Attribute::ID)
                    ->forUpdate()
                    ->find();

                $needsReorder = $order === null;

                foreach ($lockedRows as $row) {
                    if (
                        !$needsReorder &&
                        $row->getId() !== $entity->getId() &&
                        $row->get(PipelineStage::FIELD_ORDER) !== null &&
                        (int) $row->get(PipelineStage::FIELD_ORDER) === (int) $order
                    ) {
                        $needsReorder = true;
                    }
                }
            }

            $this->defaultRestorer->restore($entity);

            if ($needsReorder && is_string($pipelineId) && $pipelineId !== '') {
                $this->moveService->reOrder(PipelineStage::class, $pipelineId);
            }

            $txManager->addAfterCommitCallback(function (): void {
                $this->cacheClearer->clear();
            });
        });
    }
}
