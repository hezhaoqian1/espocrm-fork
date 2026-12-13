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

namespace Espo\Tools\Kanban;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Entities\KanbanOrder;
use Espo\Entities\User;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Name\Attribute;
use LogicException;

class OrdererProcessor
{
    private const MAX_GROUP_LENGTH = 100;
    private const DEFAULT_MAX_NUMBER = 50;
    private const MAX_ALLOWED_NUMBER = 10000;

    private ?string $entityType = null;
    private ?string $group = null;
    private ?string $userId = null;
    private bool $isPipeline = false;

    private int $maxNumber = self::DEFAULT_MAX_NUMBER;

    public function __construct(
        private EntityManager $entityManager,
        private Metadata $metadata,
        private RecordIdGenerator $idGenerator,
        private MetadataProvider $metadataProvider,
    ) {}

    /**
     * @since 10.0.0
     */
    public function setIsPipeline(bool $isPipeline): self
    {
        $this->isPipeline = $isPipeline;

        return $this;
    }

    public function setEntityType(string $entityType): self
    {
        $this->entityType = $entityType;

        return $this;
    }

    public function setGroup(string $group): self
    {
        $this->group = mb_substr($group, 0, self::MAX_GROUP_LENGTH);

        return $this;
    }

    public function setUserId(string $userId): self
    {
        $this->userId = $userId;

        return $this;
    }

    public function setMaxNumber(?int $maxNumber): self
    {
        if ($maxNumber === null) {
            $this->maxNumber = self::DEFAULT_MAX_NUMBER;

            return $this;
        }

        $this->maxNumber = $maxNumber;

        return $this;
    }

    /**
     * @param string[] $ids
     *
     * @throws ForbiddenSilent
     * @throws Error
     * @throws BadRequest
     */
    public function order(array $ids): void
    {
        $this->validate();

        if (!array_is_list($ids)) {
            throw new BadRequest("Ids must be a list of non-empty strings.");
        }

        foreach ($ids as $id) {
            if (!is_string($id) || $id === '') {
                throw new BadRequest("Each ID must be a non-empty string.");
            }
        }

        $ids = array_values(array_unique($ids, SORT_STRING));

        if ($this->maxNumber < 0) {
            return;
        }

        $effectiveMaxNumber = min($this->maxNumber, self::MAX_ALLOWED_NUMBER);
        $maxCount = min($effectiveMaxNumber + 1, self::MAX_ALLOWED_NUMBER);

        if (count($ids) > $maxCount) {
            $ids = array_slice($ids, 0, $maxCount);
        }

        $count = count($ids);

        if (!$count) {
            return;
        }

        $this->entityManager
            ->getTransactionManager()
            ->run(function () use ($ids, $count, $effectiveMaxNumber): void {
                // Lock the owning User row first to serialize concurrent order() calls for this user
                // even when 0 KanbanOrder rows currently exist (empty-group / first-insert race on PG & MySQL).
                $this->entityManager
                    ->getRDBRepository(User::ENTITY_TYPE)
                    ->select([Attribute::ID])
                    ->where([Attribute::ID => $this->userId])
                    ->forUpdate()
                    ->findOne();

                // Serialize concurrent order() calls for the same (entityType, userId, group)
                // and overlapping entityIds in deterministic ID order before delete/update/insert.
                $lockedCollection = $this->entityManager
                    ->getRDBRepository(KanbanOrder::ENTITY_TYPE)
                    ->select([Attribute::ID])
                    ->where([
                        'entityType' => $this->entityType,
                        'userId' => $this->userId,
                        'OR' => [
                            'group' => $this->group,
                            'entityId' => $ids,
                        ],
                    ])
                    ->order(Attribute::ID)
                    ->forUpdate()
                    ->find();

                foreach ($lockedCollection as $ignored) {
                    // Drain SthCollection so all matched rows are locked before mutating.
                }

                $deleteQuery1 = $this->entityManager
                    ->getQueryBuilder()
                    ->delete()
                    ->from(KanbanOrder::ENTITY_TYPE)
                    ->where([
                        'entityType' => $this->entityType,
                        'userId' => $this->userId,
                        'entityId' => $ids,
                    ])
                    ->build();

                $this->entityManager->getQueryExecutor()->execute($deleteQuery1);

                $minOrder = null;

                $first = $this->entityManager
                    ->getRDBRepository(KanbanOrder::ENTITY_TYPE)
                    ->select([Attribute::ID, 'order'])
                    ->where([
                        'entityType' => $this->entityType,
                        'userId' => $this->userId,
                        'group' => $this->group,
                    ])
                    ->order('order')
                    ->forUpdate()
                    ->findOne();

                if ($first) {
                    $minOrder = $first->get('order');
                }

                if ($minOrder !== null) {
                    $offset = $count - $minOrder;

                    if ($offset > 0) {
                        // Trim rows that would exceed effectiveMaxNumber after shifting, preventing SMALLINT overflow.
                        $preTrimQuery = $this->entityManager
                            ->getQueryBuilder()
                            ->delete()
                            ->from(KanbanOrder::ENTITY_TYPE)
                            ->where([
                                'entityType' => $this->entityType,
                                'group' => $this->group,
                                'userId' => $this->userId,
                                'order>' => $effectiveMaxNumber - $offset,
                            ])
                            ->build();

                        $this->entityManager->getQueryExecutor()->execute($preTrimQuery);
                    }

                    if ($offset !== 0) {
                        $updateQuery = $this->entityManager
                            ->getQueryBuilder()
                            ->update()
                            ->in(KanbanOrder::ENTITY_TYPE)
                            ->where([
                                'entityType' => $this->entityType,
                                'group' => $this->group,
                                'userId' => $this->userId,
                            ])
                            ->set([
                                'order:' => 'ADD:(order, ' . strval($offset) . ')'
                            ])
                            ->build();

                        $this->entityManager->getQueryExecutor()->execute($updateQuery);
                    }
                }

                $collection = $this->entityManager
                    ->getCollectionFactory()
                    ->create(KanbanOrder::ENTITY_TYPE);

                foreach ($ids as $i => $id) {
                    $item = $this->entityManager->getNewEntity(KanbanOrder::ENTITY_TYPE);

                    $item->set([
                        'id' => $this->idGenerator->generate(),
                        'entityId' => $id,
                        'entityType' => $this->entityType,
                        'group' => $this->group,
                        'userId' => $this->userId,
                        'order' => $i,
                    ]);

                    $collection[] = $item;
                }

                $this->entityManager->getMapper()->massInsert($collection);

                $deleteQuery2 = $this->entityManager
                    ->getQueryBuilder()
                    ->delete()
                    ->from(KanbanOrder::ENTITY_TYPE)
                    ->where([
                        'entityType' => $this->entityType,
                        'group' => $this->group,
                        'userId' => $this->userId,
                        'order>' => $effectiveMaxNumber,
                    ])
                    ->build();

                $this->entityManager->getQueryExecutor()->execute($deleteQuery2);
            });
    }

    /**
     * @throws Error
     * @throws ForbiddenSilent
     * @throws BadRequest
     */
    private function validate(): void
    {
        if (!$this->entityType) {
            throw new LogicException("No entity type.");
        }

        if (!$this->group) {
            throw new LogicException("No group.");
        }

        if (!$this->userId) {
            throw new LogicException("No user ID.");
        }

        if (!$this->metadata->get(['scopes', $this->entityType, 'object'])) {
            throw new LogicException("Not allowed entity type.");
        }

        $orderDisabled = $this->metadata->get(['scopes', $this->entityType, 'kanbanOrderDisabled']);

        if ($orderDisabled) {
            throw new LogicException("Order is disabled.");
        }

        if ($this->isPipeline) {
            return;
        }

        $statusField = $this->metadataProvider->getStatusField($this->entityType);

        if (!$statusField) {
            throw new LogicException("Not status field.");
        }

        $statusList = $this->metadataProvider->getStatusList($this->entityType);

        if (!in_array($this->group, $statusList, true)) {
            throw new ForbiddenSilent("Group is not available in status list.");
        }
    }
}
