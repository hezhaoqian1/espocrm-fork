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

namespace Espo\Tools\EmailFolder;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Entities\GroupEmailFolder;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;

class GroupFolderService
{
    private EntityManager $entityManager;
    private Acl $acl;

    public function __construct(EntityManager $entityManager, Acl $acl)
    {
        $this->entityManager = $entityManager;
        $this->acl = $acl;
    }

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    public function moveUp(string $id): void
    {
        $this->move($id, true);
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     * @throws Error
     */
    public function moveDown(string $id): void
    {
        $this->move($id, false);
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     * @throws Error
     */
    private function move(string $id, bool $isUp): void
    {
        if (!$this->acl->checkScope(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)) {
            throw new Forbidden();
        }

        $editLevel = $this->acl->getLevel(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_EDIT);
        $isRestrictedEditScope =
            $editLevel === Table::LEVEL_OWN ||
            $editLevel === Table::LEVEL_TEAM;

        $this->entityManager->getTransactionManager()->run(
            function () use ($id, $isUp, $isRestrictedEditScope): void {
                $repo = $this->entityManager->getRDBRepositoryByClass(GroupEmailFolder::class);

                /** @var ?GroupEmailFolder $entity */
                $entity = $repo
                    ->where([Attribute::ID => $id])
                    ->findOne();

                if (!$entity) {
                    if ($isRestrictedEditScope) {
                        throw new Forbidden();
                    }

                    throw new NotFound();
                }

                if (!$this->acl->checkEntityEdit($entity)) {
                    throw new Forbidden();
                }

                $currentIndex = $entity->getOrder();

                if (!is_int($currentIndex)) {
                    throw new Error();
                }

                /** @var ?GroupEmailFolder $neighborEntity */
                $neighborEntity = $repo
                    ->where([
                        ($isUp ? 'order<' : 'order>') => $currentIndex,
                    ])
                    ->order('order', $isUp)
                    ->findOne();

                if (!$neighborEntity) {
                    return;
                }

                if (!$this->acl->checkEntityEdit($neighborEntity)) {
                    throw new Forbidden();
                }

                $entityId = $entity->getId();
                $neighborId = $neighborEntity->getId();

                if ($entityId === $neighborId) {
                    return;
                }

                $lockIds = [$entityId, $neighborId];
                sort($lockIds, SORT_STRING);

                $lockedCollection = $repo
                    ->forUpdate()
                    ->where([Attribute::ID => $lockIds])
                    ->order(Attribute::ID)
                    ->find();

                /** @var array<string, GroupEmailFolder> $lockedMap */
                $lockedMap = [];

                foreach ($lockedCollection as $lockedItem) {
                    $lockedMap[$lockedItem->getId()] = $lockedItem;
                }

                $lockedEntity = $lockedMap[$entityId] ?? null;

                if (!$lockedEntity) {
                    if ($isRestrictedEditScope) {
                        throw new Forbidden();
                    }

                    throw new NotFound();
                }

                $lockedNeighbor = $lockedMap[$neighborId] ?? null;

                if (!$lockedNeighbor) {
                    return;
                }

                if (
                    !$this->acl->checkEntityEdit($lockedEntity) ||
                    !$this->acl->checkEntityEdit($lockedNeighbor)
                ) {
                    throw new Forbidden();
                }

                $lockedCurrentIndex = $lockedEntity->getOrder();
                $lockedNeighborIndex = $lockedNeighbor->getOrder();

                if (!is_int($lockedCurrentIndex) || !is_int($lockedNeighborIndex)) {
                    throw new Error();
                }

                if (
                    ($isUp && $lockedNeighborIndex >= $lockedCurrentIndex) ||
                    (!$isUp && $lockedNeighborIndex <= $lockedCurrentIndex)
                ) {
                    return;
                }

                $lockedEntity->set('order', $lockedNeighborIndex);
                $lockedNeighbor->set('order', $lockedCurrentIndex);

                $this->entityManager->saveEntity($lockedEntity);
                $this->entityManager->saveEntity($lockedNeighbor);
            }
        );
    }
}
