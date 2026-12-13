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

use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\Restorer;
use Espo\Entities\Pipeline;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\Tools\Pipeline\CacheClearer;
use Espo\Tools\Pipeline\MoveService;
use RuntimeException;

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
            $order = $entity->get(Pipeline::FIELD_ORDER);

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

            $needsReorder = $order === null;

            foreach ($lockedRows as $row) {
                if (
                    !$needsReorder &&
                    !(bool) $row->get(Attribute::DELETED) &&
                    $row->getId() !== $entity->getId() &&
                    $row->get(Pipeline::FIELD_ORDER) !== null &&
                    (int) $row->get(Pipeline::FIELD_ORDER) === (int) $order
                ) {
                    $needsReorder = true;
                }
            }

            $this->defaultRestorer->restore($entity);

            if ($needsReorder) {
                $this->moveService->reOrder(Pipeline::class);

                $refreshed = $entityManager
                    ->getRDBRepositoryByClass(Pipeline::class)
                    ->select([Attribute::ID, Pipeline::FIELD_ORDER])
                    ->where([Attribute::ID => $entity->getId()])
                    ->findOne();

                if ($refreshed !== null) {
                    $refreshedOrder = $refreshed->get(Pipeline::FIELD_ORDER);
                    $entity->set(Pipeline::FIELD_ORDER, $refreshedOrder);
                    $entity->setFetched(Pipeline::FIELD_ORDER, $refreshedOrder);
                }
            }

            $txManager->addAfterCommitCallback(function (): void {
                $this->cacheClearer->clear();
            });
        });
    }
}
