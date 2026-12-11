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

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type as WhereItemType;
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
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\Repository\RDBRepository;
use InvalidArgumentException;

class GroupAllService
{
    private const int MAX_LOOKAHEAD_BATCHES = 20;
    private const int MARK_READ_BATCH_SIZE = 500;

    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
        private User $user,
        private RecordService $recordService,
        private SelectBuilderFactory $selectBuilderFactory,
    ) {}

    /**
     * @return RecordCollection<Notification>
     * @throws BadRequest
     * @throws Forbidden
     */
    public function get(string $type, string $groupId, SearchParams $searchParams): RecordCollection
    {
        $recordCollection = $this->getInternal($type, $groupId, $searchParams);

        $recordCollection = $this->sliceUnread($recordCollection, $searchParams);

        $this->markAsRead($recordCollection);

        return $recordCollection;
    }

    /**
     * @return RecordCollection<Notification>
     * @throws BadRequest
     * @throws Forbidden
     */
    private function getInternal(string $type, string $groupId, SearchParams $searchParams): RecordCollection
    {
        $collection = null;

        if ($type == Notification::GROUP_TYPE_RECORD) {
            $collection = $this->getNote($groupId, $searchParams);
        } else if ($type == Notification::GROUP_TYPE_EMAIL_RECEIVED) {
            $collection = $this->getEmailReceived($searchParams);
        }

        if (!$collection) {
            throw new BadRequest("Bad group.");
        }

        return $collection;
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

        if (!$this->canReadRecordGroup($entityType, $id)) {
            /** @var Collection<Notification> $collection */
            $collection = $this->entityManager->getCollectionFactory()->create(Notification::ENTITY_TYPE);

            return RecordCollection::create($collection, 0);
        }

        $maxSize = $searchParams->getMaxSize();

        return $this->fetchPreparedGroup(
            $searchParams,
            $maxSize,
            function (SearchParams $batchParams, ?string $beforeNumber) use ($entityType, $id): Select {
                $builder = $this->prepareBuilder($batchParams, $beforeNumber)
                    ->where([
                        Notification::FIELD_TYPE => $this->recordService->getRecordGroupNoteTypes(),
                        Notification::ATTR_RELATED_PARENT_TYPE => $entityType,
                        Notification::ATTR_RELATED_PARENT_ID => $id,
                    ]);

                foreach ($this->recordService->getNoteGroupPartitionWhere($this->user) as $whereItem) {
                    $builder->where($whereItem);
                }

                return $builder->build();
            }
        );
    }

    /**
     * @return RecordCollection<Notification>
     * @throws BadRequest
     * @throws Forbidden
     */
    private function getEmailReceived(SearchParams $searchParams): RecordCollection
    {
        if (!$this->canReadScope(Email::ENTITY_TYPE)) {
            /** @var Collection<Notification> $collection */
            $collection = $this->entityManager->getCollectionFactory()->create(Notification::ENTITY_TYPE);

            return RecordCollection::create($collection, 0);
        }

        $maxSize = $searchParams->getMaxSize();

        return $this->fetchPreparedGroup(
            $searchParams,
            $maxSize,
            function (SearchParams $batchParams, ?string $beforeNumber): Select {
                $builder = $this->prepareBuilder($batchParams, $beforeNumber)
                    ->where([
                        Notification::FIELD_TYPE => Notification::TYPE_EMAIL_RECEIVED,
                    ]);

                foreach ($this->recordService->getEmailGroupPartitionWhere($this->user) as $whereItem) {
                    $builder->where($whereItem);
                }

                return $builder->build();
            }
        );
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

        if ($type == Notification::GROUP_TYPE_RECORD) {
            $this->markReadNote($groupId);

            return;
        }

        if ($type == Notification::GROUP_TYPE_EMAIL_RECEIVED) {
            $this->markReadEmailReceived();

            return;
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

        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();
        $userId = $this->user->getId();

        foreach (array_chunk($ids, self::MARK_READ_BATCH_SIZE) as $chunk) {
            $query = $queryBuilder
                ->update()
                ->in(Notification::ENTITY_TYPE)
                ->set([Notification::ATTR_READ => true])
                ->where([
                    Notification::ATTR_USER_ID => $userId,
                    Notification::ATTR_READ => false,
                ])
                ->where(
                    Cond::in(Expr::column(Attribute::ID), $chunk)
                )
                ->build();

            $queryExecutor->execute($query);
        }
    }

    /**
     * @param RecordCollection<Notification> $collection
     */
    private function markAsRead(RecordCollection $collection): void
    {
        $ids = [];

        foreach ($collection->getCollection() as $entity) {
            if ($entity->isRead()) {
                continue;
            }

            $id = $entity->get(Attribute::ID);

            if ((!is_string($id) && !is_int($id)) || (string) $id === '') {
                continue;
            }

            $ids[] = (string) $id;
        }

        $this->markAsReadByIds($ids);
    }

    /**
     * @return SelectBuilder
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareBuilder(SearchParams $searchParams, ?string $beforeNumber = null): SelectBuilder
    {
        $builder = $this->selectBuilderFactory
            ->create()
            ->from(Notification::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withComplexExpressionsForbidden()
            ->buildQueryBuilder()
            ->where([
                Notification::ATTR_USER_ID => $this->user->getId(),
            ]);

        if ($beforeNumber !== null && $beforeNumber !== '') {
            if (!RecordService::isValidBeforeNumber($beforeNumber)) {
                throw new BadRequest("Invalid beforeNumber cursor.");
            }

            $builder->where([Notification::ATTR_NUMBER . '<' => $beforeNumber]);
        }

        return $builder;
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

        if ($type == Notification::GROUP_TYPE_RECORD) {
            $this->removeNote($groupId);

            return;
        }

        if ($type == Notification::GROUP_TYPE_EMAIL_RECEIVED) {
            $this->removeEmailReceived();

            return;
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

        $builder = DeleteBuilder::create()
            ->from(Notification::ENTITY_TYPE)
            ->where([
                Notification::ATTR_USER_ID => $this->user->getId(),
            ])
            ->where([
                Notification::FIELD_TYPE => $this->recordService->getRecordGroupNoteTypes(),
                Notification::ATTR_RELATED_PARENT_TYPE => $entityType,
                Notification::ATTR_RELATED_PARENT_ID => $id,
            ]);

        foreach ($this->recordService->getNoteGroupPartitionWhere($this->user) as $whereItem) {
            $builder->where($whereItem);
        }

        $query = $builder->build();

        $this->entityManager->getQueryExecutor()->execute($query);
    }

    private function removeEmailReceived(): void
    {
        $builder = DeleteBuilder::create()
            ->from(Notification::ENTITY_TYPE)
            ->where([
                Notification::ATTR_USER_ID => $this->user->getId(),
            ])
            ->where([
                Notification::FIELD_TYPE => Notification::TYPE_EMAIL_RECEIVED,
            ]);

        foreach ($this->recordService->getEmailGroupPartitionWhere($this->user) as $whereItem) {
            $builder->where($whereItem);
        }

        $query = $builder->build();

        $this->entityManager->getQueryExecutor()->execute($query);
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

        $builder = UpdateBuilder::create()
            ->in(Notification::ENTITY_TYPE)
            ->where([
                Notification::ATTR_USER_ID => $this->user->getId(),
            ])
            ->where([
                Notification::FIELD_TYPE => $this->recordService->getRecordGroupNoteTypes(),
                Notification::ATTR_RELATED_PARENT_TYPE => $entityType,
                Notification::ATTR_RELATED_PARENT_ID => $id,
                Notification::ATTR_READ => false,
            ])
            ->set([
                Notification::ATTR_READ => true,
            ]);

        foreach ($this->recordService->getNoteGroupPartitionWhere($this->user) as $whereItem) {
            $builder->where($whereItem);
        }

        $query = $builder->build();

        $this->entityManager->getQueryExecutor()->execute($query);
    }

    private function markReadEmailReceived(): void
    {
        $builder = UpdateBuilder::create()
            ->in(Notification::ENTITY_TYPE)
            ->where([
                Notification::ATTR_USER_ID => $this->user->getId(),
            ])
            ->where([
                Notification::FIELD_TYPE => Notification::TYPE_EMAIL_RECEIVED,
                Notification::ATTR_READ => false,
            ])
            ->set([
                Notification::ATTR_READ => true,
            ]);

        foreach ($this->recordService->getEmailGroupPartitionWhere($this->user) as $whereItem) {
            $builder->where($whereItem);
        }

        $query = $builder->build();

        $this->entityManager->getQueryExecutor()->execute($query);
    }

    private function hasBeforeNumber(SearchParams $searchParams): bool
    {
        $where = $searchParams->getWhere();

        if (!$where) {
            return false;
        }

        return $this->hasBeforeNumberItem($where);
    }

    private function hasBeforeNumberItem(Item $item): bool
    {
        $type = $item->getType();

        if (in_array($type, [WhereItemType::AND, WhereItemType::OR], true)) {
            $value = $item->getValue();

            if (!is_array($value)) {
                return false;
            }

            foreach ($value as $subRaw) {
                $subItem = $this->normalizeWhereSubItem($subRaw);

                if ($subItem !== null && $this->hasBeforeNumberItem($subItem)) {
                    return true;
                }
            }

            return false;
        }

        if (in_array($type, [WhereItemType::NOT, WhereItemType::SUBQUERY_IN, WhereItemType::SUBQUERY_NOT_IN], true)) {
            $value = $item->getValue();

            if ($value instanceof Item) {
                return $this->hasBeforeNumberItem($value);
            }

            if (!is_array($value)) {
                return false;
            }

            $single = $this->normalizeWhereSubItem($value);

            if ($single !== null) {
                return $this->hasBeforeNumberItem($single);
            }

            foreach ($value as $subRaw) {
                $subItem = $this->normalizeWhereSubItem($subRaw);

                if ($subItem !== null && $this->hasBeforeNumberItem($subItem)) {
                    return true;
                }
            }

            return false;
        }

        return $item->getAttribute() === Notification::ATTR_NUMBER;
    }

    /**
     * @param callable(SearchParams, ?string): Select $buildQuery
     * @return RecordCollection<Notification>
     */
    private function fetchPreparedGroup(SearchParams $searchParams, ?int $maxSize, callable $buildQuery): RecordCollection
    {
        if ($maxSize !== null && $maxSize <= 0) {
            /** @var EntityCollection<Notification> $empty */
            $empty = new EntityCollection([], Notification::ENTITY_TYPE);

            return new RecordCollection($empty, RecordCollection::TOTAL_HAS_NO_MORE);
        }

        $hasLimit = $maxSize !== null;
        $batchParams = $hasLimit ? $searchParams->withMaxSize($maxSize + 1) : $searchParams;

        $offset = $searchParams->getOffset();
        $orderBy = $searchParams->getOrderBy();
        $order = $searchParams->getOrder();
        $isNumberDesc = ($orderBy === null && $order === null) ||
            ($orderBy === Notification::ATTR_NUMBER && $order === SearchParams::ORDER_DESC);
        $canLookahead = $hasLimit && ($offset === null || $offset === 0) && $isNumberDesc;

        $kept = [];
        $cursorBeforeNumber = $this->extractInitialBeforeNumber($searchParams);
        $nextCursorParam = null;
        $rawHasMore = false;
        $batches = 0;

        while (true) {
            $batches++;

            $query = $buildQuery($batchParams, $nextCursorParam);
            $rawCollection = $this->runQuery($query);
            $rawList = [...$rawCollection];
            $batchRawHasMore = $hasLimit && count($rawList) > $maxSize;
            $rawHasMore = $batchRawHasMore;

            $prepared = $this->recordService->prepareCollection(
                new EntityCollection($rawList, Notification::ENTITY_TYPE),
                $this->user,
            );

            foreach ($prepared as $item) {
                $kept[] = $item;
            }

            if (!$canLookahead || !$batchRawHasMore || count($kept) >= $maxSize) {
                break;
            }

            $lastNumber = $this->extractCursorNumber($rawList);

            if ($lastNumber === null || !$this->isStrictlyBeforeCursor($lastNumber, $cursorBeforeNumber)) {
                break;
            }

            if ($batches >= self::MAX_LOOKAHEAD_BATCHES) {
                break;
            }

            $cursorBeforeNumber = $lastNumber;
            $nextCursorParam = $lastNumber;
        }

        if ($hasLimit) {
            $hasMore = count($kept) > $maxSize ||
                ($rawHasMore && count($kept) > 0);

            if (count($kept) > $maxSize) {
                $kept = array_slice($kept, 0, $maxSize);
            }

            /** @var EntityCollection<Notification> $wrapped */
            $wrapped = new EntityCollection($kept, Notification::ENTITY_TYPE);

            return new RecordCollection(
                $wrapped,
                $hasMore ? RecordCollection::TOTAL_HAS_MORE : RecordCollection::TOTAL_HAS_NO_MORE,
            );
        }

        /** @var EntityCollection<Notification> $wrapped */
        $wrapped = new EntityCollection($kept, Notification::ENTITY_TYPE);

        return RecordCollection::createNoCount($wrapped, $maxSize);
    }

    private function extractInitialBeforeNumber(SearchParams $searchParams): ?string
    {
        $where = $searchParams->getWhere();

        if (!$where) {
            return null;
        }

        return $this->extractBeforeNumberFromItem($where);
    }

    private function extractBeforeNumberFromItem(Item $item): ?string
    {
        $type = $item->getType();

        // Only descend AND groups (never OR/NOT/SUBQUERY) so the extracted value is a true upper bound.
        if ($type === WhereItemType::AND) {
            $value = $item->getValue();

            if (!is_array($value)) {
                return null;
            }

            $tightest = null;

            foreach ($value as $subRaw) {
                $subItem = $this->normalizeWhereSubItem($subRaw);

                if ($subItem === null) {
                    continue;
                }

                $candidate = $this->extractBeforeNumberFromItem($subItem);

                if (
                    $candidate !== null &&
                    ($tightest === null || $this->isStrictlyBeforeCursor($candidate, $tightest))
                ) {
                    $tightest = $candidate;
                }
            }

            return $tightest;
        }

        if ($item->getAttribute() === Notification::ATTR_NUMBER && $type === WhereItemType::LESS_THAN) {
            $val = $item->getValue();

            if (is_int($val)) {
                return $val >= 0 ? (string) $val : null;
            }

            if (is_string($val) && RecordService::isValidBeforeNumber($val)) {
                return $val;
            }
        }

        return null;
    }

    private function normalizeWhereSubItem(mixed $raw): ?Item
    {
        if ($raw instanceof Item) {
            return $raw;
        }

        if (!is_array($raw) || !isset($raw['type']) || !is_string($raw['type'])) {
            return null;
        }

        try {
            return Item::fromRaw($raw);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param Notification[] $rawList
     */
    private function extractCursorNumber(array $rawList): ?string
    {
        $last = $rawList[count($rawList) - 1] ?? null;

        if (!$last instanceof Notification) {
            return null;
        }

        $num = $last->get(Notification::ATTR_NUMBER);

        if (is_int($num)) {
            return (string) $num;
        }

        if (is_string($num) && $num !== '' && ctype_digit($num)) {
            return $num;
        }

        return null;
    }

    private function isStrictlyBeforeCursor(string $candidate, ?string $previous): bool
    {
        if ($previous === null || $previous === '') {
            return true;
        }

        if (!ctype_digit($previous)) {
            return $candidate !== $previous;
        }

        $a = ltrim($candidate, '0');
        $b = ltrim($previous, '0');
        $a = $a === '' ? '0' : $a;
        $b = $b === '' ? '0' : $b;

        if (strlen($a) !== strlen($b)) {
            return strlen($a) < strlen($b);
        }

        return strcmp($a, $b) < 0;
    }

    /**
     * @param RecordCollection<Notification> $recordCollection
     * @return RecordCollection<Notification>
     */
    private function sliceUnread(RecordCollection $recordCollection, SearchParams $searchParams): RecordCollection
    {
        $offset = $searchParams->getOffset();
        $orderBy = $searchParams->getOrderBy();
        $order = $searchParams->getOrder();
        $isNumberDesc = ($orderBy === null && $order === null) ||
            ($orderBy === Notification::ATTR_NUMBER && $order === SearchParams::ORDER_DESC);

        if (
            $this->hasBeforeNumber($searchParams) ||
            ($offset !== null && $offset > 0) ||
            !$isNumberDesc
        ) {
            return $recordCollection;
        }

        $items = [...$recordCollection->getCollection()];
        $firstReadIndex = -1;
        $hasNotRead = false;
        $hasNotReadAfterRead = false;

        foreach ($items as $i => $entity) {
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
            /** @var EntityCollection<Notification> $sliced */
            $sliced = new EntityCollection(
                array_slice($items, 0, $firstReadIndex),
                Notification::ENTITY_TYPE,
            );

            return new RecordCollection($sliced, RecordCollection::TOTAL_HAS_MORE);
        }

        return $recordCollection;
    }

    private function canReadScope(string $scope): bool
    {
        try {
            return $this->acl->checkScope($scope, Table::ACTION_READ);
        } catch (AclNotImplemented) {
            return false;
        }
    }

    private function canReadRecordGroup(string $entityType, string $id): bool
    {
        if (!$this->canReadScope($entityType)) {
            return false;
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            return false;
        }

        $repository = $this->entityManager->getRepository($entityType);

        if (!$repository instanceof RDBRepository) {
            return false;
        }

        $record = $this->entityManager->getEntityById($entityType, $id);

        if ($record) {
            return $this->acl->tryCheck($record, Table::ACTION_READ);
        }

        return $this->recordService->canReadMissingRecord($entityType, $this->user);
    }
}
