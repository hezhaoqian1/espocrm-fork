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

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Email;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\DeleteBuilder;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;

class GroupAllService
{
    private const int ITERATION_LIMIT = 50;
    private const int FILTER_BATCH_MIN_SIZE = 20;
    private const int FILTER_BATCH_MAX_SIZE = 200;
    private const int FILTER_UNBOUNDED_BATCH_SIZE = 100;

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private RecordService $recordService,
        private SelectBuilderFactory $selectBuilderFactory,
        private AccessChecker $accessChecker,
    ) {}

    /**
     * @return RecordCollection<Notification>
     * @throws BadRequest
     * @throws Forbidden
     */
    public function get(string $type, string $groupId, SearchParams $searchParams): RecordCollection
    {
        try {
            $recordCollection = $this->getInternal($type, $groupId, $searchParams);

            $this->markAsRead($recordCollection);

            return $recordCollection;
        } finally {
            $this->accessChecker->clearCache();
            $this->recordService->clearAccessCache();
        }
    }

    /**
     * @return RecordCollection<Notification>
     * @throws BadRequest
     * @throws Forbidden
     */
    private function getInternal(string $type, string $groupId, SearchParams $searchParams): RecordCollection
    {
        if ($type === Notification::GROUP_TYPE_RECORD) {
            return $this->getNote($groupId, $searchParams);
        }

        if ($type === Notification::GROUP_TYPE_EMAIL_RECEIVED) {
            return $this->getEmailReceived($searchParams);
        }

        throw new BadRequest("Bad group.");
    }

    /**
     * @return RecordCollection<Notification>
     * @throws BadRequest
     * @throws Forbidden
     */
    private function getNote(string $groupId, SearchParams $searchParams): RecordCollection
    {
        if (substr_count($groupId, '_') < 2) {
            throw new BadRequest("Bad ID.");
        }

        [, $entityType, $id] = explode('_', $groupId, 3);

        if (
            $entityType === '' ||
            $id === '' ||
            !$this->accessChecker->checkEntityRead($this->user, $entityType, $id)
        ) {
            return $this->createEmptyCollection();
        }

        $baseSearchParams = $searchParams
            ->withOffset(null)
            ->withMaxSize(null)
            ->withSelect(null);

        $builder = $this->prepareBuilder($baseSearchParams)
            ->where([
                Notification::FIELD_TYPE => $this->recordService->getRecordGroupNoteTypes(),
                Notification::ATTR_RELATED_PARENT_TYPE => $entityType,
                Notification::ATTR_RELATED_PARENT_ID => $id,
            ])
            ->order([])
            ->order(Notification::ATTR_NUMBER, Order::DESC);

        return $this->fetchFilteredCollection($builder, $searchParams);
    }

    /**
     * @return RecordCollection<Notification>
     * @throws BadRequest
     * @throws Forbidden
     */
    private function getEmailReceived(SearchParams $searchParams): RecordCollection
    {
        if (!$this->accessChecker->checkScopeRead($this->user, Email::ENTITY_TYPE)) {
            return $this->createEmptyCollection();
        }

        $baseSearchParams = $searchParams
            ->withOffset(null)
            ->withMaxSize(null)
            ->withSelect(null);

        $builder = $this->prepareBuilder($baseSearchParams)
            ->where([
                Notification::FIELD_TYPE => Notification::TYPE_EMAIL_RECEIVED,
            ])
            ->order([])
            ->order(Notification::ATTR_NUMBER, Order::DESC);

        return $this->fetchFilteredCollection($builder, $searchParams);
    }

    /**
     * @return RecordCollection<Notification>
     */
    private function fetchFilteredCollection(
        SelectBuilder $baseBuilder,
        SearchParams $searchParams,
    ): RecordCollection {
        $offset = max(0, $searchParams->getOffset() ?? 0);
        $maxSize = $searchParams->getMaxSize();
        $maxSize = $maxSize !== null ? max(0, $maxSize) : null;
        $needed = $maxSize !== null ? $offset + $maxSize + 1 : null;
        $batchSize = $needed !== null ?
            min(max($needed, self::FILTER_BATCH_MIN_SIZE), self::FILTER_BATCH_MAX_SIZE) :
            self::FILTER_UNBOUNDED_BATCH_SIZE;

        /** @var Notification[] $list */
        $list = [];
        $cursorNumber = null;

        for ($i = 0; $i < self::ITERATION_LIMIT; $i++) {
            $iterationBuilder = (clone $baseBuilder)->limit(0, $batchSize);

            if ($cursorNumber !== null) {
                $iterationBuilder->where([Notification::ATTR_NUMBER . '<' => $cursorNumber]);
            }

            /** @var Notification[] $subList */
            $subList = iterator_to_array($this->runQuery($iterationBuilder->build()));

            if ($subList === []) {
                break;
            }

            $last = end($subList);
            $rawNumber = $last->get(Notification::ATTR_NUMBER);
            $cursorNumber = ($rawNumber !== null && $rawNumber !== '') ? (string) $rawNumber : null;

            $this->recordService->prefetchForNotifications($this->user, $subList);

            foreach ($subList as $entity) {
                if ($this->recordService->checkListItemAccess($entity, $this->user)) {
                    $list[] = $entity;

                    if ($needed !== null && count($list) >= $needed) {
                        break 2;
                    }
                }
            }

            if (count($subList) < $batchSize || $cursorNumber === null) {
                break;
            }
        }

        $slicedList = array_slice($list, $offset, $maxSize !== null ? $maxSize + 1 : null);

        $effectiveMaxSize = $maxSize;

        if (!$this->hasBeforeNumber($searchParams)) {
            $amendedMaxSize = $this->computeAmendedMaxSize($slicedList, $maxSize);

            if ($amendedMaxSize !== null) {
                $effectiveMaxSize = $amendedMaxSize;
                $slicedList = array_slice($slicedList, 0, $effectiveMaxSize + 1);
            }
        }

        $visibleList = $effectiveMaxSize !== null ?
            array_slice($slicedList, 0, $effectiveMaxSize) :
            $slicedList;

        $this->recordService->prepareListItems($visibleList, $this->user);

        /** @var EntityCollection<Notification> $collection */
        $collection = new EntityCollection($slicedList, Notification::ENTITY_TYPE);

        return RecordCollection::createNoCount($collection, $effectiveMaxSize);
    }

    /**
     * @param Notification[] $list
     */
    private function computeAmendedMaxSize(array $list, ?int $maxSize): ?int
    {
        $firstReadIndex = -1;
        $hasNotRead = false;
        $hasNotReadAfterRead = false;

        foreach ($list as $i => $entity) {
            if ($maxSize !== null && $i >= $maxSize) {
                break;
            }

            if ($entity->isRead() && $firstReadIndex === -1) {
                $firstReadIndex = $i;
            }

            if (!$entity->isRead()) {
                $hasNotRead = true;
            }

            if ($firstReadIndex !== -1 && !$entity->isRead()) {
                $hasNotReadAfterRead = true;
            }
        }

        if ($firstReadIndex !== -1 && $hasNotRead && !$hasNotReadAfterRead) {
            return $firstReadIndex;
        }

        return null;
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

    /**
     * @return Collection<Notification>
     */
    private function runQuery(Select $query): Collection
    {
        return $this->entityManager
            ->getRDBRepositoryByClass(Notification::class)
            ->clone($query)
            ->find();
    }

    /**
     * @throws BadRequest
     */
    public function markRead(string $groupId): void
    {
        if (substr_count($groupId, '_') < 1) {
            throw new BadRequest("Bad ID.");
        }

        [$type,] = explode('_', $groupId, 2);

        try {
            if ($type === Notification::GROUP_TYPE_RECORD) {
                $this->markReadNote($groupId);

                return;
            }

            if ($type === Notification::GROUP_TYPE_EMAIL_RECEIVED) {
                $this->markReadEmailReceived();

                return;
            }
        } finally {
            $this->accessChecker->clearCache();
        }

        throw new BadRequest("Bad group type.");
    }

    /**
     * @param string[] $ids
     */
    private function markAsReadByIds(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $query = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Notification::ENTITY_TYPE)
            ->set([Notification::ATTR_READ => true])
            ->where([Notification::ATTR_USER_ID => $this->user->getId()])
            ->where(
                Cond::in(Expr::column(Attribute::ID), $ids)
            )
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);
    }

    /**
     * @param RecordCollection<Notification> $collection
     */
    private function markAsRead(RecordCollection $collection): void
    {
        $ids = [];

        foreach ($collection->getCollection() as $entity) {
            $ids[] = $entity->getId();
        }

        $this->markAsReadByIds($ids);
    }

    /**
     * @return SelectBuilder
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareBuilder(SearchParams $searchParams): SelectBuilder
    {
        return $this->selectBuilderFactory
            ->create()
            ->from(Notification::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withComplexExpressionsForbidden()
            ->buildQueryBuilder()
            ->where([
                Notification::ATTR_USER_ID => $this->user->getId(),
            ]);
    }

    /**
     * @throws BadRequest
     */
    public function remove(string $groupId): void
    {
        if (substr_count($groupId, '_') < 1) {
            throw new BadRequest("Bad ID.");
        }

        [$type,] = explode('_', $groupId, 2);

        try {
            if ($type === Notification::GROUP_TYPE_RECORD) {
                $this->removeNote($groupId);

                return;
            }

            if ($type === Notification::GROUP_TYPE_EMAIL_RECEIVED) {
                $this->removeEmailReceived();

                return;
            }
        } finally {
            $this->accessChecker->clearCache();
        }

        throw new BadRequest("Bad group type.");
    }

    /**
     * @throws BadRequest
     */
    private function removeNote(string $groupId): void
    {
        if (substr_count($groupId, '_') < 2) {
            throw new BadRequest("Bad ID.");
        }

        [, $entityType, $id] = explode('_', $groupId, 3);

        if (
            $entityType === '' ||
            $id === '' ||
            !$this->accessChecker->checkEntityRead($this->user, $entityType, $id)
        ) {
            return;
        }

        $this->removeAccessibleByWhere([
            Notification::FIELD_TYPE => $this->recordService->getRecordGroupNoteTypes(),
            Notification::ATTR_RELATED_PARENT_TYPE => $entityType,
            Notification::ATTR_RELATED_PARENT_ID => $id,
        ]);
    }

    private function removeEmailReceived(): void
    {
        if (!$this->accessChecker->checkScopeRead($this->user, Email::ENTITY_TYPE)) {
            return;
        }

        $this->removeAccessibleByWhere([
            Notification::FIELD_TYPE => Notification::TYPE_EMAIL_RECEIVED,
        ]);
    }

    /**
     * @param array<string, mixed> $where
     */
    private function removeAccessibleByWhere(array $where): void
    {
        $cursorNumber = null;

        for ($i = 0; $i < self::ITERATION_LIMIT; $i++) {
            $queryWhere = array_merge($where, [
                Notification::ATTR_USER_ID => $this->user->getId(),
            ]);

            if ($cursorNumber !== null) {
                $queryWhere[Notification::ATTR_NUMBER . '<'] = $cursorNumber;
            }

            $batch = $this->entityManager
                ->getRDBRepositoryByClass(Notification::class)
                ->where($queryWhere)
                ->order(Notification::ATTR_NUMBER, Order::DESC)
                ->limit(0, self::FILTER_UNBOUNDED_BATCH_SIZE)
                ->find();

            /** @var Notification[] $subList */
            $subList = iterator_to_array($batch);

            if ($subList === []) {
                break;
            }

            $last = end($subList);
            $rawNumber = $last->get(Notification::ATTR_NUMBER);
            $cursorNumber = ($rawNumber !== null && $rawNumber !== '') ? (string) $rawNumber : null;

            $this->accessChecker->prefetchForNotifications($this->user, $subList);

            $ids = [];

            foreach ($subList as $entity) {
                if ($this->accessChecker->check($this->user, $entity)) {
                    $ids[] = $entity->getId();
                }
            }

            if ($ids !== []) {
                $query = DeleteBuilder::create()
                    ->from(Notification::ENTITY_TYPE)
                    ->where([
                        Notification::ATTR_USER_ID => $this->user->getId(),
                    ])
                    ->where(
                        Cond::in(Expr::column(Attribute::ID), $ids)
                    )
                    ->build();

                $this->entityManager->getQueryExecutor()->execute($query);
            }

            if (count($subList) < self::FILTER_UNBOUNDED_BATCH_SIZE || $cursorNumber === null) {
                break;
            }
        }
    }

    /**
     * @throws BadRequest
     */
    private function markReadNote(string $groupId): void
    {
        if (substr_count($groupId, '_') < 2) {
            throw new BadRequest("Bad ID.");
        }

        [, $entityType, $id] = explode('_', $groupId, 3);

        if (
            $entityType === '' ||
            $id === '' ||
            !$this->accessChecker->checkEntityRead($this->user, $entityType, $id)
        ) {
            return;
        }

        $this->markAccessibleUnreadByWhere([
            Notification::FIELD_TYPE => $this->recordService->getRecordGroupNoteTypes(),
            Notification::ATTR_RELATED_PARENT_TYPE => $entityType,
            Notification::ATTR_RELATED_PARENT_ID => $id,
        ]);
    }

    private function markReadEmailReceived(): void
    {
        if (!$this->accessChecker->checkScopeRead($this->user, Email::ENTITY_TYPE)) {
            return;
        }

        $this->markAccessibleUnreadByWhere([
            Notification::FIELD_TYPE => Notification::TYPE_EMAIL_RECEIVED,
        ]);
    }

    /**
     * @param array<string, mixed> $where
     */
    private function markAccessibleUnreadByWhere(array $where): void
    {
        $cursorNumber = null;

        for ($i = 0; $i < self::ITERATION_LIMIT; $i++) {
            $queryWhere = array_merge($where, [
                Notification::ATTR_USER_ID => $this->user->getId(),
                Notification::ATTR_READ => false,
            ]);

            if ($cursorNumber !== null) {
                $queryWhere[Notification::ATTR_NUMBER . '<'] = $cursorNumber;
            }

            $batch = $this->entityManager
                ->getRDBRepositoryByClass(Notification::class)
                ->where($queryWhere)
                ->order(Notification::ATTR_NUMBER, Order::DESC)
                ->limit(0, self::FILTER_UNBOUNDED_BATCH_SIZE)
                ->find();

            /** @var Notification[] $subList */
            $subList = iterator_to_array($batch);

            if ($subList === []) {
                break;
            }

            $last = end($subList);
            $rawNumber = $last->get(Notification::ATTR_NUMBER);
            $cursorNumber = ($rawNumber !== null && $rawNumber !== '') ? (string) $rawNumber : null;

            $this->accessChecker->prefetchForNotifications($this->user, $subList);

            $ids = [];

            foreach ($subList as $entity) {
                if ($this->accessChecker->check($this->user, $entity)) {
                    $ids[] = $entity->getId();
                }
            }

            $this->markAsReadByIds($ids);

            if (count($subList) < self::FILTER_UNBOUNDED_BATCH_SIZE || $cursorNumber === null) {
                break;
            }
        }
    }

    private function hasBeforeNumber(SearchParams $searchParams): bool
    {
        foreach ($searchParams->getWhere()?->getItemList() ?? [] as $item) {
            if ($item->getAttribute() === Notification::ATTR_NUMBER) {
                return true;
            }
        }

        return false;
    }
}
