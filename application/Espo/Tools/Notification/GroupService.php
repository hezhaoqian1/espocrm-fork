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

namespace Espo\Tools\Notification;

use Espo\Core\Record\Collection as RecordCollection;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;

class GroupService
{
    private const int LIMIT = 100;
    private const int BATCH_SIZE = 100;
    private const int ITERATION_LIMIT = 50;

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private RecordService $recordService,
    ) {}

    /**
     * @return RecordCollection<Notification>
     */
    public function get(Notification $notification): RecordCollection
    {
        $actionId = $notification->getActionId();

        if (
            $actionId === null ||
            $actionId === '' ||
            $notification->getUserId() !== $this->user->getId()
        ) {
            return $this->createEmptyCollection();
        }

        /** @var EntityCollection<Notification> $rootCollection */
        $rootCollection = new EntityCollection([clone $notification], Notification::ENTITY_TYPE);
        $preparedRoot = $this->recordService->prepareCollection($rootCollection, $this->user);

        if (count($preparedRoot) === 0) {
            return $this->createEmptyCollection();
        }

        /** @var Notification[] $list */
        $list = [];
        $cursorNumber = null;

        for ($i = 0; $i < self::ITERATION_LIMIT; $i++) {
            $where = [
                Attribute::ID . '!=' => $notification->getId(),
                Notification::ATTR_ACTION_ID => $actionId,
                Notification::ATTR_USER_ID => $this->user->getId(),
            ];

            if ($cursorNumber !== null) {
                $where[Notification::ATTR_NUMBER . '>'] = $cursorNumber;
            }

            $batch = $this->entityManager
                ->getRDBRepositoryByClass(Notification::class)
                ->where($where)
                ->limit(0, self::BATCH_SIZE)
                ->order(Notification::ATTR_NUMBER, Order::ASC)
                ->find();

            /** @var Notification[] $subList */
            $subList = iterator_to_array($batch);

            if ($subList === []) {
                break;
            }

            $last = end($subList);
            $rawNumber = $last->get(Notification::ATTR_NUMBER);
            $cursorNumber = ($rawNumber !== null && $rawNumber !== '') ? (string) $rawNumber : null;

            /** @var EntityCollection<Notification> $batchCollection */
            $batchCollection = new EntityCollection($subList, Notification::ENTITY_TYPE);
            $preparedBatch = $this->recordService->prepareCollection($batchCollection, $this->user);

            foreach ($preparedBatch as $entity) {
                $list[] = $entity;

                if (count($list) >= self::LIMIT) {
                    break 2;
                }
            }

            if (count($subList) < self::BATCH_SIZE || $cursorNumber === null) {
                break;
            }
        }

        /** @var EntityCollection<Notification> $collection */
        $collection = new EntityCollection($list, Notification::ENTITY_TYPE);

        return RecordCollection::create($collection, count($collection));
    }

    /**
     * @return RecordCollection<Notification>
     */
    private function createEmptyCollection(): RecordCollection
    {
        /** @var Collection<Notification> $collection */
        $collection = $this->entityManager->getCollectionFactory()->create(Notification::ENTITY_TYPE);

        return RecordCollection::create($collection, 0);
    }
}
