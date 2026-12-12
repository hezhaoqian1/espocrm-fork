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
    private const MAX_ALLOWED_NUMBER = 32766;
    private const MAX_INPUT_IDS = 10000;
    private const DEFAULT_MAX_ID_LENGTH = 24;
    private const UUID_ID_LENGTH = 36;
    private const MAX_ID_LENGTH = 255;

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
        $this->group = $group;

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

        $this->maxNumber = max(1, min($maxNumber, self::MAX_ALLOWED_NUMBER));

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

        $normalizedIds = $this->normalizeIds($ids);

        $count = count($normalizedIds);

        if ($count === 0) {
            return;
        }

        assert($this->entityType !== null);
        assert($this->group !== null);
        assert($this->userId !== null);

        $entityType = $this->entityType;
        $userId = $this->userId;
        $group = mb_substr($this->group, 0, self::MAX_GROUP_LENGTH);
        $maxNumber = $this->maxNumber;

        $this->entityManager
            ->getTransactionManager()
            ->run(function () use ($normalizedIds, $count, $entityType, $userId, $group, $maxNumber): void {
                $this->entityManager
                    ->getRDBRepository(User::ENTITY_TYPE)
                    ->forUpdate()
                    ->select([Attribute::ID])
                    ->where([Attribute::ID => $userId])
                    ->findOne();

                $deleteQuery1 = $this->entityManager
                    ->getQueryBuilder()
                    ->delete()
                    ->from(KanbanOrder::ENTITY_TYPE)
                    ->where([
                        'entityType' => $entityType,
                        'userId' => $userId,
                        'entityId' => $normalizedIds,
                    ])
                    ->build();

                $this->entityManager->getQueryExecutor()->execute($deleteQuery1);

                $minOrder = null;

                $first = $this->entityManager
                    ->getRDBRepository(KanbanOrder::ENTITY_TYPE)
                    ->select([Attribute::ID, 'order'])
                    ->where([
                        'entityType' => $entityType,
                        'userId' => $userId,
                        'group' => $group,
                        'order!=' => null,
                    ])
                    ->order('order')
                    ->forUpdate()
                    ->findOne();

                if ($first) {
                    $rawMinOrder = $first->get('order');

                    if (is_int($rawMinOrder)) {
                        $minOrder = $rawMinOrder;
                    } elseif (is_numeric($rawMinOrder)) {
                        $minOrder = (int) $rawMinOrder;
                    }
                }

                if ($minOrder !== null) {
                    $offset = $count - $minOrder;

                    if ($offset > 0) {
                        $overflowDeleteQuery = $this->entityManager
                            ->getQueryBuilder()
                            ->delete()
                            ->from(KanbanOrder::ENTITY_TYPE)
                            ->where([
                                'entityType' => $entityType,
                                'group' => $group,
                                'userId' => $userId,
                                'order>' => $maxNumber - $offset,
                            ])
                            ->build();

                        $this->entityManager->getQueryExecutor()->execute($overflowDeleteQuery);
                    }

                    if ($offset !== 0) {
                        $updateQuery = $this->entityManager
                            ->getQueryBuilder()
                            ->update()
                            ->in(KanbanOrder::ENTITY_TYPE)
                            ->where([
                                'entityType' => $entityType,
                                'group' => $group,
                                'userId' => $userId,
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

                foreach ($normalizedIds as $i => $id) {
                    $item = $this->entityManager->getNewEntity(KanbanOrder::ENTITY_TYPE);

                    $item->set([
                        'id' => $this->idGenerator->generate(),
                        'entityId' => $id,
                        'entityType' => $entityType,
                        'group' => $group,
                        'userId' => $userId,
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
                        'entityType' => $entityType,
                        'group' => $group,
                        'userId' => $userId,
                        'order>' => $maxNumber,
                    ])
                    ->build();

                $this->entityManager->getQueryExecutor()->execute($deleteQuery2);
            });
    }

    /**
     * @param mixed[] $ids
     * @return list<string>
     * @throws BadRequest
     */
    private function normalizeIds(array $ids): array
    {
        $maxInputIds = max(self::MAX_INPUT_IDS, $this->maxNumber);

        if (count($ids) > $maxInputIds) {
            throw new BadRequest("Too many IDs in order list.");
        }

        $maxIdLength = $this->resolveMaxIdLength();
        $normalizedIds = [];
        $seen = [];

        foreach ($ids as $id) {
            if (!is_string($id) || $id === '' || strlen($id) > $maxIdLength) {
                throw new BadRequest("Invalid ID in order list.");
            }

            if (count($normalizedIds) >= $this->maxNumber) {
                continue;
            }

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $normalizedIds[] = $id;
        }

        return $normalizedIds;
    }

    private function resolveMaxIdLength(): int
    {
        if (
            $this->metadata->get(['app', 'recordId', 'dbType']) === 'uuid' ||
            $this->metadata->get(['app', 'recordId', 'type']) === 'uuid4'
        ) {
            return self::UUID_ID_LENGTH;
        }

        $configured = $this->metadata->get(['app', 'recordId', 'length']);

        if (is_int($configured) && $configured > 0) {
            return min($configured, self::MAX_ID_LENGTH);
        }

        return self::DEFAULT_MAX_ID_LENGTH;
    }

    /**
     * @throws Error
     * @throws ForbiddenSilent
     * @throws BadRequest
     */
    private function validate(): void
    {
        if ($this->entityType === null || $this->entityType === '') {
            throw new LogicException("No entity type.");
        }

        if ($this->group === null || $this->group === '') {
            throw new LogicException("No group.");
        }

        if ($this->userId === null || $this->userId === '') {
            throw new LogicException("No user ID.");
        }

        if (!$this->metadata->get(['scopes', $this->entityType, 'object'])) {
            throw new LogicException("Not allowed entity type.");
        }

        $orderDisabled = $this->metadata->get(['scopes', $this->entityType, 'kanbanOrderDisabled']);

        if ($orderDisabled) {
            throw new ForbiddenSilent("Order is disabled.");
        }

        if ($this->isPipeline) {
            return;
        }

        $statusField = $this->metadataProvider->getStatusField($this->entityType);

        if ($statusField === '') {
            throw new LogicException("Not status field.");
        }

        $statusList = $this->metadataProvider->getStatusList($this->entityType);

        if (!in_array($this->group, $statusList, true)) {
            throw new ForbiddenSilent("Group is not available in status list.");
        }
    }
}
