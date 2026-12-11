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

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\User\PreferencesProvider;

class RecordService
{
    private const string COLUMN_GROUP_TYPE = 'groupType';
    private const string COLUMN_GROUP_UNREAD_COUNT = 'groupedUnreadCount';

    private const int ITERATION_LIMIT = 50;
    private const int COUNT_ITERATION_LIMIT = 100;
    private const int FILTER_BATCH_MIN_SIZE = 20;
    private const int FILTER_BATCH_MAX_SIZE = 200;
    private const int FILTER_UNBOUNDED_BATCH_SIZE = 100;
    private const int GROUP_SCAN_BATCH_SIZE = 100;
    private const int MAX_EXCLUDED_GROUPS = 200;

    public function __construct(
        private EntityManager $entityManager,
        private Metadata $metadata,
        private NoteAccessControl $noteAccessControl,
        private SelectBuilderFactory $selectBuilderFactory,
        private Config $config,
        private PreferencesProvider $preferencesProvider,
        private AccessChecker $accessChecker,
        private ?User $user = null,
    ) {}

    /**
     * Get notifications for a user.
     *
     * @return RecordCollection<Notification>
     * @throws Error
     * @throws BadRequest
     * @throws Forbidden
     *
     * @internal
     */
    public function get(User $user, SearchParams $searchParams, ?string $beforeNumber = null): RecordCollection
    {
        try {
            return $this->isGroupingEnabled($user) ?
                $this->getGrouped($user, $searchParams, $beforeNumber) :
                $this->getFlat($user, $searchParams, $beforeNumber);
        } finally {
            $this->accessChecker->clearCache();
        }
    }

    /**
     * @return RecordCollection<Notification>
     * @throws BadRequest
     * @throws Forbidden
     */
    private function getFlat(
        User $user,
        SearchParams $searchParams,
        ?string $beforeNumber,
    ): RecordCollection {
        $offset = max(0, $searchParams->getOffset() ?? 0);
        $limit = $searchParams->getMaxSize();
        $limit = $limit !== null ? max(0, $limit) : null;
        $needed = $limit !== null ? $offset + $limit + 1 : null;
        $batchSize = $needed !== null ?
            min(max($needed, self::FILTER_BATCH_MIN_SIZE), self::FILTER_BATCH_MAX_SIZE) :
            self::FILTER_UNBOUNDED_BATCH_SIZE;

        $baseSearchParams = $searchParams
            ->withOffset(null)
            ->withMaxSize(null)
            ->withSelect(null);

        $actionGroupingEnabled = $this->isActionGroupingEnabled();
        $baseBuilder = $this->prepareQueryBuilder($user, $baseSearchParams, beforeNumber: $beforeNumber);

        /** @var Notification[] $list */
        $list = [];
        /** @var array<string, true> $seenActionIds */
        $seenActionIds = [];
        $cursorNumber = null;

        for ($i = 0; $i < self::ITERATION_LIMIT; $i++) {
            $iterationBuilder = (clone $baseBuilder)->limit(0, $batchSize);

            if ($cursorNumber !== null) {
                $iterationBuilder->where([Notification::ATTR_NUMBER . '<' => $cursorNumber]);
            }

            if ($actionGroupingEnabled && $seenActionIds !== []) {
                $this->applyExcludedActionIds($iterationBuilder, $seenActionIds);
            }

            $batch = $this->entityManager
                ->getRDBRepositoryByClass(Notification::class)
                ->clone($iterationBuilder->build())
                ->find();

            /** @var Notification[] $subList */
            $subList = iterator_to_array($batch);

            if ($subList === []) {
                break;
            }

            $cursorNumber = $this->extractLastCursorNumber($subList);

            $this->accessChecker->prefetchForNotifications($user, $subList);

            foreach ($subList as $entity) {
                $actionId = $actionGroupingEnabled ? $this->normalizeActionId($entity->getActionId()) : null;

                if ($actionId !== null) {
                    if (isset($seenActionIds[$actionId])) {
                        continue;
                    }

                    if (!$this->checkListItemAccess($entity, $user)) {
                        continue;
                    }

                    $seenActionIds[$actionId] = true;

                    if (
                        $beforeNumber !== null &&
                        $beforeNumber !== '' &&
                        $this->hasAccessibleActionSiblingAtOrAbove($user, $baseSearchParams, $actionId, $beforeNumber)
                    ) {
                        continue;
                    }

                    $list[] = $entity;
                } else {
                    if ($this->checkListItemAccess($entity, $user)) {
                        $list[] = $entity;
                    }
                }

                if ($needed !== null && count($list) >= $needed) {
                    break 2;
                }
            }

            if (count($subList) < $batchSize || $cursorNumber === null) {
                break;
            }
        }

        $slicedList = array_slice($list, $offset, $limit !== null ? $limit + 1 : null);
        $visibleList = $limit !== null ? array_slice($slicedList, 0, $limit) : $slicedList;

        $this->prepareListItems($visibleList, $user);

        $visibleActionIds = [];

        foreach ($visibleList as $entity) {
            $actionId = $actionGroupingEnabled ? $this->normalizeActionId($entity->getActionId()) : null;

            if ($actionId !== null) {
                $visibleActionIds[] = $actionId;
            }
        }

        $actionGroupData = $actionGroupingEnabled ?
            $this->getActionGroupedCountMapAndIds($visibleActionIds, $user) :
            ['counts' => [], 'ids' => []];

        $ids = [];

        foreach ($visibleList as $entity) {
            $ids[] = $entity->getId();

            $groupedCount = null;
            $actionId = $actionGroupingEnabled ? $this->normalizeActionId($entity->getActionId()) : null;

            if ($actionId !== null) {
                $groupedCount = $actionGroupData['counts'][$actionId] ?? 1;
            }

            $entity->setGroupedCount($groupedCount);
        }

        $ids = array_values(array_unique(array_merge($ids, $actionGroupData['ids'])));

        /** @var EntityCollection<Notification> $collection */
        $collection = new EntityCollection($slicedList, Notification::ENTITY_TYPE);

        $this->markAsReadByIds($user, $ids);

        return RecordCollection::createNoCount($collection, $limit);
    }

    /**
     * @return RecordCollection<Notification>
     * @throws BadRequest
     * @throws Forbidden
     */
    private function getGrouped(
        User $user,
        SearchParams $searchParams,
        ?string $beforeNumber,
    ): RecordCollection {
        $offset = max(0, $searchParams->getOffset() ?? 0);
        $limit = $searchParams->getMaxSize();
        $limit = $limit !== null ? max(0, $limit) : null;
        $needed = $limit !== null ? $offset + $limit + 1 : null;
        $batchSize = $needed !== null ?
            min(max($needed * 2, self::FILTER_BATCH_MIN_SIZE), self::FILTER_BATCH_MAX_SIZE) :
            self::FILTER_UNBOUNDED_BATCH_SIZE;

        $baseSearchParams = $searchParams
            ->withOffset(null)
            ->withMaxSize(null)
            ->withSelect(null);

        $baseBuilder = $this->prepareQueryBuilder($user, $baseSearchParams, beforeNumber: $beforeNumber);
        $recordGroupNoteTypes = $this->getRecordGroupNoteTypes();
        $canReadEmailScope = $this->accessChecker->checkScopeRead($user, Email::ENTITY_TYPE);

        if (!$canReadEmailScope) {
            $this->excludeEmailReceivedType($baseBuilder);
        }

        /** @var Notification[] $list */
        $list = [];
        /** @var array<string, true> $seenGroups */
        $seenGroups = [];
        /** @var array<string, array<string, true>> $seenRecordParentsByType */
        $seenRecordParentsByType = [];
        $seenRecordParentCount = 0;
        $seenEmailGroup = false;
        /**
         * @var array<string, array{
         *   row: Notification,
         *   groupId: string,
         *   parentType: string,
         *   parentId: string,
         *   maxNumber: ?string,
         * }> $recordGroupMeta
         */
        $recordGroupMeta = [];
        /**
         * @var ?array{
         *   row: Notification,
         *   groupWhere: array<string, mixed>,
         *   maxNumber: ?string,
         * } $emailGroupMeta
         */
        $emailGroupMeta = null;
        $cursorNumber = null;

        for ($i = 0; $i < self::ITERATION_LIMIT; $i++) {
            $iterationBuilder = (clone $baseBuilder)->limit(0, $batchSize);

            if ($cursorNumber !== null) {
                $iterationBuilder->where([Notification::ATTR_NUMBER . '<' => $cursorNumber]);
            }

            $this->applyExcludedRecordGroups(
                $iterationBuilder,
                $recordGroupNoteTypes,
                $seenRecordParentsByType,
                $seenEmailGroup,
            );

            $batch = $this->entityManager
                ->getRDBRepositoryByClass(Notification::class)
                ->clone($iterationBuilder->build())
                ->find();

            /** @var Notification[] $subList */
            $subList = iterator_to_array($batch);

            if ($subList === []) {
                break;
            }

            $cursorNumber = $this->extractLastCursorNumber($subList);

            $this->accessChecker->prefetchForNotifications($user, $subList);

            foreach ($subList as $item) {
                $type = $item->getType();
                $parentType = $item->get(Notification::ATTR_RELATED_PARENT_TYPE);
                $parentId = $item->get(Notification::ATTR_RELATED_PARENT_ID);

                if (
                    is_string($type) &&
                    in_array($type, $recordGroupNoteTypes, true) &&
                    is_string($parentType) &&
                    $parentType !== '' &&
                    is_string($parentId) &&
                    $parentId !== ''
                ) {
                    $groupKey = Notification::GROUP_TYPE_RECORD . '_' . $parentType . '_' . $parentId;

                    if (isset($seenGroups[$groupKey])) {
                        continue;
                    }

                    if (!$this->accessChecker->check($user, $item)) {
                        continue;
                    }

                    $seenGroups[$groupKey] = true;

                    if (
                        $seenRecordParentCount < self::MAX_EXCLUDED_GROUPS &&
                        !isset($seenRecordParentsByType[$parentType][$parentId])
                    ) {
                        $seenRecordParentsByType[$parentType][$parentId] = true;
                        $seenRecordParentCount++;
                    }

                    $groupWhere = [
                        Notification::ATTR_USER_ID => $user->getId(),
                        Notification::FIELD_TYPE => $recordGroupNoteTypes,
                        Notification::ATTR_RELATED_PARENT_TYPE => $parentType,
                        Notification::ATTR_RELATED_PARENT_ID => $parentId,
                    ];

                    if (
                        $beforeNumber !== null &&
                        $beforeNumber !== '' &&
                        $this->hasAccessibleItemAtOrAbove($user, $baseSearchParams, $groupWhere, $beforeNumber)
                    ) {
                        continue;
                    }

                    $newestNumber = $item->get(Notification::ATTR_NUMBER);
                    $row = $this->createRecordGroupRow($item, $parentType, $parentId);
                    $recordGroupMeta[$groupKey] = [
                        'row' => $row,
                        'groupId' => $groupKey,
                        'parentType' => $parentType,
                        'parentId' => $parentId,
                        'maxNumber' => ($newestNumber !== null && $newestNumber !== '') ? (string) $newestNumber : null,
                    ];
                    $list[] = $row;
                } elseif ($type === Notification::TYPE_EMAIL_RECEIVED) {
                    $groupKey = Notification::GROUP_TYPE_EMAIL_RECEIVED . '_';

                    if (isset($seenGroups[$groupKey])) {
                        continue;
                    }

                    if (!$this->accessChecker->check($user, $item)) {
                        continue;
                    }

                    $seenGroups[$groupKey] = true;
                    $seenEmailGroup = true;

                    $groupWhere = [
                        Notification::ATTR_USER_ID => $user->getId(),
                        Notification::FIELD_TYPE => Notification::TYPE_EMAIL_RECEIVED,
                    ];

                    if (
                        $beforeNumber !== null &&
                        $beforeNumber !== '' &&
                        $this->hasAccessibleItemAtOrAbove($user, $baseSearchParams, $groupWhere, $beforeNumber)
                    ) {
                        continue;
                    }

                    $newestNumber = $item->get(Notification::ATTR_NUMBER);
                    $row = $this->createEmailGroupRow($item);
                    $emailGroupMeta = [
                        'row' => $row,
                        'groupWhere' => $groupWhere,
                        'maxNumber' => ($newestNumber !== null && $newestNumber !== '') ? (string) $newestNumber : null,
                    ];
                    $list[] = $row;
                } else {
                    if ($this->checkListItemAccess($item, $user)) {
                        $list[] = $item;
                    }
                }

                if ($needed !== null && count($list) >= $needed) {
                    break 2;
                }
            }

            if (count($subList) < $batchSize || $cursorNumber === null) {
                break;
            }
        }

        $slicedList = array_slice($list, $offset, $limit !== null ? $limit + 1 : null);
        $visibleList = $limit !== null ? array_slice($slicedList, 0, $limit) : $slicedList;

        /**
         * @var list<array{
         *   row: Notification,
         *   groupId: string,
         *   parentType: string,
         *   parentId: string,
         *   maxNumber: ?string,
         * }> $visibleRecordGroups
         */
        $visibleRecordGroups = [];
        $visibleEmailGroup = null;
        /** @var Notification[] $visibleUngrouped */
        $visibleUngrouped = [];

        foreach ($visibleList as $entity) {
            $groupType = $entity->getGroupType();

            if ($groupType === Notification::GROUP_TYPE_RECORD) {
                $groupId = $entity->getId();

                if (isset($recordGroupMeta[$groupId])) {
                    $visibleRecordGroups[] = $recordGroupMeta[$groupId];
                }
            } elseif ($groupType === Notification::GROUP_TYPE_EMAIL_RECEIVED) {
                $visibleEmailGroup = $emailGroupMeta;
            } else {
                $visibleUngrouped[] = $entity;
            }
        }

        if ($visibleRecordGroups !== []) {
            $recordStatsByGroupId = $this->computeRecordGroupsUnreadStats(
                $user,
                $baseSearchParams,
                $recordGroupNoteTypes,
                $visibleRecordGroups,
            );

            foreach ($visibleRecordGroups as $entry) {
                $this->finalizeRecordGroupRow(
                    $entry['row'],
                    $user,
                    $entry['parentType'],
                    $entry['parentId'],
                    $recordStatsByGroupId[$entry['groupId']] ?? ['unreadCount' => 0, 'isFeatured' => false],
                );
            }
        }

        if ($visibleEmailGroup !== null) {
            $emailStats = $this->computeGroupUnreadStats(
                $user,
                $baseSearchParams,
                $visibleEmailGroup['groupWhere'],
                $visibleEmailGroup['maxNumber'],
                checkFeatured: false,
            );
            $this->finalizeEmailGroupRow($visibleEmailGroup['row'], $emailStats);
        }

        if ($visibleUngrouped !== []) {
            $this->prepareListItems($visibleUngrouped, $user);
        }

        $ids = [];

        foreach ($visibleList as $entity) {
            if (!$entity->getGroupType()) {
                $ids[] = $entity->getId();
                $entity->setGroupedCount(null);
            } else {
                $entity->setGroupedCount(-1);
            }
        }

        /** @var EntityCollection<Notification> $collection */
        $collection = new EntityCollection($slicedList, Notification::ENTITY_TYPE);

        $this->markAsReadByIds($user, $ids);

        return RecordCollection::createNoCount($collection, $limit);
    }

    private function createRecordGroupRow(
        Notification $newestItem,
        string $parentType,
        string $parentId,
    ): Notification {
        $row = $this->entityManager->getRDBRepositoryByClass(Notification::class)->getNew();
        $row->set([
            Attribute::ID => Notification::GROUP_TYPE_RECORD . '_' . $parentType . '_' . $parentId,
            self::COLUMN_GROUP_TYPE => Notification::GROUP_TYPE_RECORD,
            Notification::ATTR_NUMBER => $newestItem->get(Notification::ATTR_NUMBER),
            Field::CREATED_AT => $newestItem->get(Field::CREATED_AT),
            Notification::ATTR_RELATED_PARENT_TYPE => $parentType,
            Notification::ATTR_RELATED_PARENT_ID => $parentId,
            self::COLUMN_GROUP_UNREAD_COUNT => 0,
            Notification::ATTR_READ => true,
            Notification::FIELD_IS_FEATURED => false,
        ]);

        return $row;
    }

    /**
     * @param array{unreadCount: int, isFeatured: bool} $unreadStats
     */
    private function finalizeRecordGroupRow(
        Notification $row,
        User $user,
        string $parentType,
        string $parentId,
        array $unreadStats,
    ): void {
        $row->set([
            self::COLUMN_GROUP_UNREAD_COUNT => $unreadStats['unreadCount'],
            Notification::ATTR_READ => $unreadStats['unreadCount'] === 0,
            Notification::FIELD_IS_FEATURED => $unreadStats['isFeatured'],
        ]);
        $row->setAsFetched();

        if ($this->accessChecker->checkEntityNameRead($user, $parentType)) {
            $loadedParent = $this->accessChecker->getLoadedEntity($parentType, $parentId);

            if ($loadedParent !== null && $loadedParent->has(Field::NAME)) {
                $row->set(Notification::FIELD_RELATED_PARENT . 'Name', $loadedParent->get(Field::NAME));
            } else {
                $row->loadParentNameField(Notification::FIELD_RELATED_PARENT);
            }
        } else {
            $row->set(Notification::FIELD_RELATED_PARENT . 'Name', null);
        }
    }

    private function createEmailGroupRow(Notification $newestItem): Notification
    {
        $row = $this->entityManager->getRDBRepositoryByClass(Notification::class)->getNew();
        $row->set([
            Attribute::ID => Notification::GROUP_TYPE_EMAIL_RECEIVED . '_',
            self::COLUMN_GROUP_TYPE => Notification::GROUP_TYPE_EMAIL_RECEIVED,
            Notification::ATTR_NUMBER => $newestItem->get(Notification::ATTR_NUMBER),
            Field::CREATED_AT => $newestItem->get(Field::CREATED_AT),
            Notification::ATTR_RELATED_PARENT_TYPE => null,
            Notification::ATTR_RELATED_PARENT_ID => null,
            self::COLUMN_GROUP_UNREAD_COUNT => 0,
            Notification::ATTR_READ => true,
            Notification::FIELD_IS_FEATURED => false,
        ]);

        return $row;
    }

    /**
     * @param array{unreadCount: int, isFeatured: bool} $unreadStats
     */
    private function finalizeEmailGroupRow(Notification $row, array $unreadStats): void
    {
        $row->set([
            self::COLUMN_GROUP_UNREAD_COUNT => $unreadStats['unreadCount'],
            Notification::ATTR_READ => $unreadStats['unreadCount'] === 0,
            Notification::FIELD_IS_FEATURED => false,
        ]);
        $row->setAsFetched();
    }

    /**
     * Batch-computes unread counts and featured flags for all visible record groups on the current page,
     * grouped by relatedParentType to eliminate per-group N+1 unread stat queries.
     *
     * @param string[] $recordGroupNoteTypes
     * @param list<array{
     *   row: Notification,
     *   groupId: string,
     *   parentType: string,
     *   parentId: string,
     *   maxNumber: ?string,
     * }> $recordGroups
     * @return array<string, array{unreadCount: int, isFeatured: bool}>
     * @throws BadRequest
     * @throws Forbidden
     */
    private function computeRecordGroupsUnreadStats(
        User $user,
        SearchParams $baseSearchParams,
        array $recordGroupNoteTypes,
        array $recordGroups,
    ): array {
        /** @var array<string, array{unreadCount: int, isFeatured: bool}> $stats */
        $stats = [];
        /** @var array<string, array<string, array{groupId: string, parentId: string, maxNumber: ?string}>> $groupsByParentType */
        $groupsByParentType = [];

        foreach ($recordGroups as $entry) {
            $stats[$entry['groupId']] = [
                'unreadCount' => 0,
                'isFeatured' => false,
            ];
            $groupsByParentType[$entry['parentType']][$entry['parentId']] = [
                'groupId' => $entry['groupId'],
                'parentId' => $entry['parentId'],
                'maxNumber' => $entry['maxNumber'],
            ];
        }

        foreach ($groupsByParentType as $parentType => $parentGroups) {
            foreach (array_chunk($parentGroups, self::FILTER_BATCH_MAX_SIZE, true) as $parentGroupChunk) {
                $parentIds = array_map(strval(...), array_keys($parentGroupChunk));

                $baseBuilder = $this->selectBuilderFactory
                    ->create()
                    ->from(Notification::ENTITY_TYPE)
                    ->withSearchParams($baseSearchParams)
                    ->withComplexExpressionsForbidden()
                    ->buildQueryBuilder()
                    ->where([
                        Notification::ATTR_USER_ID => $user->getId(),
                        Notification::FIELD_TYPE => $recordGroupNoteTypes,
                        Notification::ATTR_RELATED_PARENT_TYPE => $parentType,
                        Notification::ATTR_RELATED_PARENT_ID => $parentIds,
                        Notification::ATTR_READ => false,
                    ])
                    ->order([])
                    ->order(Notification::ATTR_NUMBER, Order::DESC);

                $batchMaxNumber = null;
                $allHaveMaxNumber = true;

                foreach ($parentGroupChunk as $groupInfo) {
                    $groupMax = $groupInfo['maxNumber'];

                    if ($groupMax === null || $groupMax === '') {
                        $allHaveMaxNumber = false;
                        $batchMaxNumber = null;

                        break;
                    }

                    if ($batchMaxNumber === null || $this->compareNumberStrings($groupMax, $batchMaxNumber) > 0) {
                        $batchMaxNumber = $groupMax;
                    }
                }

                if ($allHaveMaxNumber && $batchMaxNumber !== null) {
                    $baseBuilder->where([Notification::ATTR_NUMBER . '<=' => $batchMaxNumber]);
                }

                $cursorNumber = null;
                $truncated = false;

                for ($i = 0; $i < self::COUNT_ITERATION_LIMIT; $i++) {
                    $unreadBuilder = (clone $baseBuilder)->limit(0, self::FILTER_BATCH_MAX_SIZE);

                    if ($cursorNumber !== null) {
                        $unreadBuilder->where([Notification::ATTR_NUMBER . '<' => $cursorNumber]);
                    }

                    $batch = $this->entityManager
                        ->getRDBRepositoryByClass(Notification::class)
                        ->clone($unreadBuilder->build())
                        ->find();

                    /** @var Notification[] $subList */
                    $subList = iterator_to_array($batch);

                    if ($subList === []) {
                        break;
                    }

                    $cursorNumber = $this->extractLastCursorNumber($subList);

                    /** @var list<array{item: Notification, groupId: string}> $eligibleItems */
                    $eligibleItems = [];
                    /** @var Notification[] $itemsToPrefetch */
                    $itemsToPrefetch = [];

                    foreach ($subList as $item) {
                        $itemParentId = $item->get(Notification::ATTR_RELATED_PARENT_ID);

                        if (!is_string($itemParentId) || !isset($parentGroupChunk[$itemParentId])) {
                            continue;
                        }

                        $groupInfo = $parentGroupChunk[$itemParentId];
                        $groupMaxNumber = $groupInfo['maxNumber'];

                        if ($groupMaxNumber !== null && $groupMaxNumber !== '') {
                            $rawItemNumber = $item->get(Notification::ATTR_NUMBER);

                            if (
                                $rawItemNumber !== null &&
                                $rawItemNumber !== '' &&
                                $this->compareNumberStrings((string) $rawItemNumber, $groupMaxNumber) > 0
                            ) {
                                continue;
                            }
                        }

                        $eligibleItems[] = [
                            'item' => $item,
                            'groupId' => $groupInfo['groupId'],
                        ];
                        $itemsToPrefetch[] = $item;
                    }

                    if ($itemsToPrefetch !== []) {
                        $this->accessChecker->prefetchForNotifications($user, $itemsToPrefetch);

                        foreach ($eligibleItems as $entry) {
                            $item = $entry['item'];

                            if (!$this->accessChecker->check($user, $item)) {
                                continue;
                            }

                            $groupId = $entry['groupId'];

                            if (isset($stats[$groupId])) {
                                $stats[$groupId]['unreadCount']++;

                                if ($item->get(Notification::FIELD_IS_FEATURED)) {
                                    $stats[$groupId]['isFeatured'] = true;
                                }
                            }
                        }
                    }

                    if (count($subList) < self::FILTER_BATCH_MAX_SIZE || $cursorNumber === null) {
                        break;
                    }

                    if ($i === self::COUNT_ITERATION_LIMIT - 1) {
                        $truncated = true;
                    }
                }

                if ($truncated && $cursorNumber !== null && count($parentGroupChunk) > 1) {
                    foreach ($parentGroupChunk as $groupInfo) {
                        $stats[$groupInfo['groupId']] = $this->computeGroupUnreadStats(
                            $user,
                            $baseSearchParams,
                            [
                                Notification::ATTR_USER_ID => $user->getId(),
                                Notification::FIELD_TYPE => $recordGroupNoteTypes,
                                Notification::ATTR_RELATED_PARENT_TYPE => $parentType,
                                Notification::ATTR_RELATED_PARENT_ID => $groupInfo['parentId'],
                            ],
                            $groupInfo['maxNumber'],
                            checkFeatured: true,
                        );
                    }
                }
            }
        }

        return $stats;
    }

    private function compareNumberStrings(string $a, string $b): int
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');

        $lenDiff = strlen($a) <=> strlen($b);

        if ($lenDiff !== 0) {
            return $lenDiff;
        }

        return strcmp($a, $b);
    }

    /**
     * @param array<string, mixed> $groupWhere
     * @return array{unreadCount: int, isFeatured: bool}
     * @throws BadRequest
     * @throws Forbidden
     */
    private function computeGroupUnreadStats(
        User $user,
        SearchParams $baseSearchParams,
        array $groupWhere,
        ?string $maxNumber,
        bool $checkFeatured,
    ): array {
        $baseBuilder = $this->selectBuilderFactory
            ->create()
            ->from(Notification::ENTITY_TYPE)
            ->withSearchParams($baseSearchParams)
            ->withComplexExpressionsForbidden()
            ->buildQueryBuilder()
            ->where($groupWhere)
            ->where([Notification::ATTR_READ => false])
            ->order([])
            ->order(Notification::ATTR_NUMBER, Order::DESC);

        if ($maxNumber !== null && $maxNumber !== '') {
            $baseBuilder->where([Notification::ATTR_NUMBER . '<=' => $maxNumber]);
        }

        $unreadCount = 0;
        $isFeatured = false;
        $cursorNumber = null;

        for ($i = 0; $i < self::ITERATION_LIMIT; $i++) {
            $unreadBuilder = (clone $baseBuilder)->limit(0, self::GROUP_SCAN_BATCH_SIZE);

            if ($cursorNumber !== null) {
                $unreadBuilder->where([Notification::ATTR_NUMBER . '<' => $cursorNumber]);
            }

            $batch = $this->entityManager
                ->getRDBRepositoryByClass(Notification::class)
                ->clone($unreadBuilder->build())
                ->find();

            /** @var Notification[] $subList */
            $subList = iterator_to_array($batch);

            if ($subList === []) {
                break;
            }

            $cursorNumber = $this->extractLastCursorNumber($subList);

            $this->accessChecker->prefetchForNotifications($user, $subList);

            foreach ($subList as $item) {
                if (!$this->accessChecker->check($user, $item)) {
                    continue;
                }

                $unreadCount++;

                if ($checkFeatured && $item->get(Notification::FIELD_IS_FEATURED)) {
                    $isFeatured = true;
                }
            }

            if (count($subList) < self::GROUP_SCAN_BATCH_SIZE || $cursorNumber === null) {
                break;
            }
        }

        return [
            'unreadCount' => $unreadCount,
            'isFeatured' => $isFeatured,
        ];
    }

    /**
     * @param array<string, mixed> $groupWhere
     * @throws BadRequest
     * @throws Forbidden
     */
    private function hasAccessibleItemAtOrAbove(
        User $user,
        SearchParams $baseSearchParams,
        array $groupWhere,
        string $minNumber,
    ): bool {
        $baseBuilder = $this->selectBuilderFactory
            ->create()
            ->from(Notification::ENTITY_TYPE)
            ->withSearchParams($baseSearchParams)
            ->withComplexExpressionsForbidden()
            ->buildQueryBuilder()
            ->where($groupWhere)
            ->where([Notification::ATTR_NUMBER . '>=' => $minNumber])
            ->order([])
            ->order(Notification::ATTR_NUMBER, Order::DESC);

        $cursorNumber = null;

        for ($i = 0; $i < self::ITERATION_LIMIT; $i++) {
            $iterationBuilder = (clone $baseBuilder)->limit(0, self::FILTER_BATCH_MIN_SIZE);

            if ($cursorNumber !== null) {
                $iterationBuilder->where([Notification::ATTR_NUMBER . '<' => $cursorNumber]);
            }

            $batch = $this->entityManager
                ->getRDBRepositoryByClass(Notification::class)
                ->clone($iterationBuilder->build())
                ->find();

            /** @var Notification[] $subList */
            $subList = iterator_to_array($batch);

            if ($subList === []) {
                return false;
            }

            $cursorNumber = $this->extractLastCursorNumber($subList);

            $this->accessChecker->prefetchForNotifications($user, $subList);

            foreach ($subList as $item) {
                if ($this->accessChecker->check($user, $item)) {
                    return true;
                }
            }

            if (count($subList) < self::FILTER_BATCH_MIN_SIZE || $cursorNumber === null) {
                return false;
            }
        }

        return false;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function hasAccessibleActionSiblingAtOrAbove(
        User $user,
        SearchParams $baseSearchParams,
        string $actionId,
        string $minNumber,
    ): bool {
        return $this->hasAccessibleItemAtOrAbove(
            $user,
            $baseSearchParams,
            [
                Notification::ATTR_USER_ID => $user->getId(),
                Notification::ATTR_ACTION_ID => $actionId,
            ],
            $minNumber,
        );
    }

    /**
     * @param Collection<Notification> $collection
     * @return EntityCollection<Notification>
     */
    public function prepareCollection(Collection $collection, User $user): EntityCollection
    {
        try {
            /** @var Notification[] $items */
            $items = iterator_to_array($collection);

            $this->accessChecker->prefetchForNotifications($user, $items);

            /** @var Notification[] $list */
            $list = [];

            foreach ($items as $entity) {
                if ($this->checkListItemAccess($entity, $user)) {
                    $list[] = $entity;
                }
            }

            $this->prepareListItems($list, $user);

            /** @var EntityCollection<Notification> */
            return new EntityCollection($list, Notification::ENTITY_TYPE);
        } finally {
            $this->accessChecker->clearCache();
        }
    }

    /**
     * @internal
     */
    public function clearAccessCache(): void
    {
        $this->accessChecker->clearCache();
    }

    /**
     * @internal
     * @param iterable<Notification> $notifications
     */
    public function prefetchForNotifications(User $user, iterable $notifications): void
    {
        $this->accessChecker->prefetchForNotifications($user, $notifications);
    }

    /**
     * @internal
     */
    public function checkListItemAccess(Notification $entity, User $user): bool
    {
        $groupType = $entity->getGroupType();

        if ($groupType !== null) {
            if ($groupType === Notification::GROUP_TYPE_RECORD) {
                $parentType = $entity->get(Notification::ATTR_RELATED_PARENT_TYPE);
                $parentId = $entity->get(Notification::ATTR_RELATED_PARENT_ID);

                return is_string($parentType) &&
                    $parentType !== '' &&
                    is_string($parentId) &&
                    $parentId !== '' &&
                    $this->accessChecker->checkEntityRead($user, $parentType, $parentId);
            }

            if ($groupType === Notification::GROUP_TYPE_EMAIL_RECEIVED) {
                return $this->accessChecker->checkScopeRead($user, Email::ENTITY_TYPE);
            }

            return false;
        }

        if ($entity->getUserId() !== $user->getId()) {
            return false;
        }

        if (!$this->accessChecker->check($user, $entity)) {
            if ($this->accessChecker->isNoteMissing($entity) && $entity->hasId()) {
                $this->entityManager->removeEntity($entity);
            }

            return false;
        }

        $noteId = $this->accessChecker->getNoteId($entity);

        if (
            $noteId !== null &&
            in_array($entity->getType(), [
                Notification::TYPE_NOTE,
                Notification::TYPE_MENTION_IN_POST,
                Notification::TYPE_USER_REACTION,
            ], true)
        ) {
            $loadedNote = $this->accessChecker->getLoadedNote($noteId);

            if (!$loadedNote) {
                if ($entity->hasId()) {
                    $this->entityManager->removeEntity($entity);
                }

                return false;
            }
        }

        return true;
    }

    /**
     * Batch-prepares accessible notification items for API output, running NoteAccessControl::applyCollection()
     * once across all Note entities in the batch.
     *
     * @internal
     * @param iterable<Notification> $notifications
     */
    public function prepareListItems(iterable $notifications, User $user): void
    {
        /** @var Notification[] $items */
        $items = [];

        foreach ($notifications as $notification) {
            $items[] = $notification;
        }

        if ($items === []) {
            return;
        }

        $this->accessChecker->prefetchForNotifications($user, $items);
        $this->accessChecker->prefetchForOutput($user, $items);

        /** @var list<array{entity: Notification, note: Note}> $noteItems */
        $noteItems = [];
        /** @var Note[] $notesToProcess */
        $notesToProcess = [];
        /** @var Notification[] $nonGroupItems */
        $nonGroupItems = [];

        foreach ($items as $entity) {
            $groupType = $entity->getGroupType();

            if ($groupType !== null) {
                if ($groupType === Notification::GROUP_TYPE_RECORD) {
                    $parentType = $entity->get(Notification::ATTR_RELATED_PARENT_TYPE);

                    if (
                        !is_string($parentType) ||
                        $parentType === '' ||
                        !$this->accessChecker->checkEntityNameRead($user, $parentType)
                    ) {
                        $entity->set(Notification::FIELD_RELATED_PARENT . 'Name', null);
                    }
                }

                continue;
            }

            $nonGroupItems[] = $entity;

            $this->prepareSetFields($entity, $user);

            $noteId = $this->accessChecker->getNoteId($entity);

            if (
                !$noteId ||
                !in_array($entity->getType(), [
                    Notification::TYPE_NOTE,
                    Notification::TYPE_MENTION_IN_POST,
                    Notification::TYPE_USER_REACTION,
                ], true)
            ) {
                continue;
            }

            $loadedNote = $this->accessChecker->getLoadedNote($noteId);

            if (!$loadedNote) {
                continue;
            }

            $note = clone $loadedNote;
            $this->loadNoteFields($note, $entity, $user);

            $noteItems[] = [
                'entity' => $entity,
                'note' => $note,
            ];
            $notesToProcess[] = $note;
        }

        if ($notesToProcess !== []) {
            $this->noteAccessControl->applyCollection($notesToProcess, $user);

            $forbiddenNoteAttributes = $this->accessChecker->getScopeForbiddenAttributeList($user, Note::ENTITY_TYPE);

            foreach ($noteItems as $noteItem) {
                $entity = $noteItem['entity'];
                $note = $noteItem['note'];

                $noteValueMap = $note->getValueMap();

                foreach ($forbiddenNoteAttributes as $forbiddenAttr) {
                    unset($noteValueMap->$forbiddenAttr);
                }

                $entity->set('noteData', $noteValueMap);

                if ($entity->getType() === Notification::TYPE_USER_REACTION) {
                    $parentType = $entity->get(Notification::ATTR_RELATED_PARENT_TYPE);
                    $parentId = $entity->get(Notification::ATTR_RELATED_PARENT_ID);

                    if (
                        is_string($parentType) &&
                        $parentType !== '' &&
                        is_string($parentId) &&
                        $parentId !== '' &&
                        $this->accessChecker->checkEntityNameRead($user, $parentType)
                    ) {
                        $loadedParent = $this->accessChecker->getLoadedEntity($parentType, $parentId);

                        if ($loadedParent !== null && $loadedParent->has(Field::NAME)) {
                            $entity->set(Notification::FIELD_RELATED_PARENT . 'Name', $loadedParent->get(Field::NAME));
                        } else {
                            $entity->loadParentNameField(Notification::FIELD_RELATED_PARENT);
                        }
                    } else {
                        $entity->set(Notification::FIELD_RELATED_PARENT . 'Name', null);
                    }
                }
            }
        }

        foreach ($nonGroupItems as $entity) {
            $this->accessChecker->sanitizeNotificationOutput($entity, $user);
        }
    }

    /**
     * @internal
     */
    public function prepareListItem(Notification $entity, User $user): bool
    {
        if (!$this->checkListItemAccess($entity, $user)) {
            return false;
        }

        $this->prepareListItems([$entity], $user);

        return true;
    }

    /**
     * @param string[] $ids
     */
    private function markAsReadByIds(User $user, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $query = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Notification::ENTITY_TYPE)
            ->set([Notification::ATTR_READ => true])
            ->where([Notification::ATTR_USER_ID => $user->getId()])
            ->where(
                Cond::in(Expr::column(Attribute::ID), $ids)
            )
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function getNotReadCount(User $user): int
    {
        try {
            return $this->isGroupingEnabled($user) ?
                $this->getNotReadCountGrouped($user) :
                $this->getNotReadCountFlat($user);
        } finally {
            $this->accessChecker->clearCache();
        }
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function getNotReadCountFlat(User $user): int
    {
        $actionGroupingEnabled = $this->isActionGroupingEnabled();
        $baseBuilder = $this->prepareQueryBuilder($user, SearchParams::create(), notRead: true);

        $count = 0;
        /** @var array<string, true> $seenActionIds */
        $seenActionIds = [];
        $cursorNumber = null;

        for ($i = 0; $i < self::COUNT_ITERATION_LIMIT; $i++) {
            $iterationBuilder = (clone $baseBuilder)->limit(0, self::FILTER_UNBOUNDED_BATCH_SIZE);

            if ($cursorNumber !== null) {
                $iterationBuilder->where([Notification::ATTR_NUMBER . '<' => $cursorNumber]);
            }

            if ($actionGroupingEnabled && $seenActionIds !== []) {
                $this->applyExcludedActionIds($iterationBuilder, $seenActionIds);
            }

            $batch = $this->entityManager
                ->getRDBRepositoryByClass(Notification::class)
                ->clone($iterationBuilder->build())
                ->find();

            /** @var Notification[] $subList */
            $subList = iterator_to_array($batch);

            if ($subList === []) {
                break;
            }

            $cursorNumber = $this->extractLastCursorNumber($subList);

            $this->accessChecker->prefetchForNotifications($user, $subList);

            foreach ($subList as $entity) {
                $actionId = $actionGroupingEnabled ? $this->normalizeActionId($entity->getActionId()) : null;

                if ($actionId !== null && isset($seenActionIds[$actionId])) {
                    continue;
                }

                if ($this->accessChecker->check($user, $entity)) {
                    $count++;

                    if ($actionId !== null) {
                        $seenActionIds[$actionId] = true;
                    }
                }
            }

            if (count($subList) < self::FILTER_UNBOUNDED_BATCH_SIZE || $cursorNumber === null) {
                break;
            }
        }

        return $count;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function getNotReadCountGrouped(User $user): int
    {
        $baseBuilder = $this->prepareQueryBuilder($user, SearchParams::create(), notRead: true);
        $recordGroupNoteTypes = $this->getRecordGroupNoteTypes();

        if (!$this->accessChecker->checkScopeRead($user, Email::ENTITY_TYPE)) {
            $this->excludeEmailReceivedType($baseBuilder);
        }

        $count = 0;
        /** @var array<string, true> $countedGroups */
        $countedGroups = [];
        /** @var array<string, array<string, true>> $excludedRecordParentsByType */
        $excludedRecordParentsByType = [];
        $excludedRecordParentCount = 0;
        $countedEmailGroup = false;
        $cursorNumber = null;

        for ($i = 0; $i < self::COUNT_ITERATION_LIMIT; $i++) {
            $iterationBuilder = (clone $baseBuilder)->limit(0, self::FILTER_UNBOUNDED_BATCH_SIZE);

            if ($cursorNumber !== null) {
                $iterationBuilder->where([Notification::ATTR_NUMBER . '<' => $cursorNumber]);
            }

            $this->applyExcludedRecordGroups(
                $iterationBuilder,
                $recordGroupNoteTypes,
                $excludedRecordParentsByType,
                $countedEmailGroup,
            );

            $batch = $this->entityManager
                ->getRDBRepositoryByClass(Notification::class)
                ->clone($iterationBuilder->build())
                ->find();

            /** @var Notification[] $subList */
            $subList = iterator_to_array($batch);

            if ($subList === []) {
                break;
            }

            $cursorNumber = $this->extractLastCursorNumber($subList);

            $this->accessChecker->prefetchForNotifications($user, $subList);

            foreach ($subList as $item) {
                $type = $item->getType();
                $parentType = $item->get(Notification::ATTR_RELATED_PARENT_TYPE);
                $parentId = $item->get(Notification::ATTR_RELATED_PARENT_ID);

                $groupKey = null;
                $isRecordGroup = false;

                if (
                    is_string($type) &&
                    in_array($type, $recordGroupNoteTypes, true) &&
                    is_string($parentType) &&
                    $parentType !== '' &&
                    is_string($parentId) &&
                    $parentId !== ''
                ) {
                    $groupKey = Notification::GROUP_TYPE_RECORD . '_' . $parentType . '_' . $parentId;
                    $isRecordGroup = true;
                } elseif ($type === Notification::TYPE_EMAIL_RECEIVED) {
                    $groupKey = Notification::GROUP_TYPE_EMAIL_RECEIVED . '_';
                }

                if ($groupKey !== null && isset($countedGroups[$groupKey])) {
                    continue;
                }

                if ($this->accessChecker->check($user, $item)) {
                    $count++;

                    if ($groupKey !== null) {
                        $countedGroups[$groupKey] = true;

                        if (
                            $isRecordGroup &&
                            is_string($parentType) &&
                            is_string($parentId) &&
                            $excludedRecordParentCount < self::MAX_EXCLUDED_GROUPS &&
                            !isset($excludedRecordParentsByType[$parentType][$parentId])
                        ) {
                            $excludedRecordParentsByType[$parentType][$parentId] = true;
                            $excludedRecordParentCount++;
                        } elseif ($type === Notification::TYPE_EMAIL_RECEIVED) {
                            $countedEmailGroup = true;
                        }
                    }
                }
            }

            if (count($subList) < self::FILTER_UNBOUNDED_BATCH_SIZE || $cursorNumber === null) {
                break;
            }
        }

        return $count;
    }

    public function markAllRead(string $userId): bool
    {
        $user = ($this->user !== null && $this->user->hasId() && $this->user->getId() === $userId) ?
            $this->user :
            $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user) {
            return true;
        }

        try {
            $cursorNumber = null;

            for ($i = 0; $i < self::COUNT_ITERATION_LIMIT; $i++) {
                $where = [
                    Notification::ATTR_USER_ID => $userId,
                    Notification::ATTR_READ => false,
                ];

                if ($cursorNumber !== null) {
                    $where[Notification::ATTR_NUMBER . '<'] = $cursorNumber;
                }

                $batch = $this->entityManager
                    ->getRDBRepositoryByClass(Notification::class)
                    ->where($where)
                    ->order(Notification::ATTR_NUMBER, Order::DESC)
                    ->limit(0, self::FILTER_UNBOUNDED_BATCH_SIZE)
                    ->find();

                /** @var Notification[] $subList */
                $subList = iterator_to_array($batch);

                if ($subList === []) {
                    break;
                }

                $cursorNumber = $this->extractLastCursorNumber($subList);

                $this->accessChecker->prefetchForNotifications($user, $subList);

                $ids = [];

                foreach ($subList as $entity) {
                    if ($this->accessChecker->check($user, $entity)) {
                        $ids[] = $entity->getId();
                    }
                }

                $this->markAsReadByIds($user, $ids);

                if (count($subList) < self::FILTER_UNBOUNDED_BATCH_SIZE || $cursorNumber === null) {
                    break;
                }
            }
        } finally {
            $this->accessChecker->clearCache();
        }

        return true;
    }

    /**
     * @return string[]
     */
    private function getIgnoreScopeList(User $user): array
    {
        $ignoreScopeList = [];

        $scopes = $this->metadata->get('scopes', []);

        foreach ($scopes as $scope => $item) {
            if (empty($item['entity'])) {
                continue;
            }

            if (empty($item['object'])) {
                continue;
            }

            if (!$this->accessChecker->checkScopeRead($user, $scope)) {
                $ignoreScopeList[] = $scope;
            }
        }

        return $ignoreScopeList;
    }

    private function loadNoteFields(Note $note, Notification $notification, User $user): void
    {
        $parentId = $note->getParentId();
        $parentType = $note->getParentType();

        if ($parentId && $parentType) {
            if ($notification->getType() !== Notification::TYPE_USER_REACTION) {
                if ($this->accessChecker->checkEntityNameRead($user, $parentType)) {
                    $loadedParent = $this->accessChecker->getLoadedEntity($parentType, $parentId);

                    if ($loadedParent !== null && $loadedParent->has(Field::NAME)) {
                        $note->set('parentName', $loadedParent->get(Field::NAME));
                    } else {
                        $note->loadParentNameField(Field::PARENT);
                    }
                } else {
                    $note->set('parentName', null);
                }
            }
        } else if (!$note->isGlobal()) {
            $targetType = $note->getTargetType();

            if (!$targetType || $targetType === Note::TARGET_USERS) {
                $this->loadAclFilteredNoteLinkMultiple($note, 'users', User::ENTITY_TYPE, $user);
            }

            if ($targetType !== Note::TARGET_USERS) {
                if (!$targetType || $targetType === Note::TARGET_TEAMS) {
                    $this->loadAclFilteredNoteLinkMultiple($note, Field::TEAMS, Team::ENTITY_TYPE, $user);
                } else if ($targetType === Note::TARGET_PORTALS) {
                    $this->loadAclFilteredNoteLinkMultiple($note, 'portals', Portal::ENTITY_TYPE, $user);
                }
            }
        }

        $relatedId = $note->getRelatedId();
        $relatedType = $note->getRelatedType();

        if ($relatedId && $relatedType && $notification->getType() !== Notification::TYPE_USER_REACTION) {
            if ($this->accessChecker->checkEntityNameRead($user, $relatedType)) {
                $loadedRelated = $this->accessChecker->getLoadedEntity($relatedType, $relatedId);

                if ($loadedRelated !== null && $loadedRelated->has(Field::NAME)) {
                    $note->set('relatedName', $loadedRelated->get(Field::NAME));
                } else {
                    $note->loadParentNameField(Note::FIELD_RELATED);
                }
            } else {
                $note->set('relatedName', null);
            }
        }

        if ($notification->getType() !== Notification::TYPE_USER_REACTION) {
            $note->loadLinkMultipleField('attachments');
        }
    }

    private function loadAclFilteredNoteLinkMultiple(
        Note $note,
        string $link,
        string $targetEntityType,
        User $user,
    ): void {
        $note->loadLinkMultipleField($link);
        $ids = $note->getLinkMultipleIdList($link);
        $namesAttr = $link . 'Names';

        $note->set($namesAttr, (object) []);

        if (
            $ids === [] ||
            !$this->accessChecker->checkFieldRead($user, Note::ENTITY_TYPE, $link) ||
            !$this->accessChecker->checkScopeRead($user, $targetEntityType) ||
            !$this->accessChecker->checkEntityNameRead($user, $targetEntityType)
        ) {
            return;
        }

        try {
            $query = $this->selectBuilderFactory
                ->create()
                ->from($targetEntityType)
                ->forUser($user)
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID, Field::NAME])
                ->where([Attribute::ID => $ids])
                ->build();
        } catch (Forbidden|BadRequest|NotAvailable) {
            return;
        }

        $collection = $this->entityManager
            ->getRDBRepository($targetEntityType)
            ->clone($query)
            ->find();

        $allowedNames = (object) [];

        foreach ($collection as $entity) {
            $allowedNames->{$entity->getId()} = $entity->get(Field::NAME);
        }

        $note->set($namesAttr, $allowedNames);
    }

    /**
     * @param string[] $actionIds
     * @return array{counts: array<string, int>, ids: string[]}
     */
    private function getActionGroupedCountMapAndIds(array $actionIds, User $user): array
    {
        $actionIds = array_values(array_unique(array_filter(
            $actionIds,
            static fn (string $id): bool => $id !== '',
        )));

        if (!$this->isActionGroupingEnabled() || $actionIds === []) {
            return ['counts' => [], 'ids' => []];
        }

        /** @var array<string, int> $counts */
        $counts = [];
        /** @var string[] $ids */
        $ids = [];
        $cursorNumber = null;

        for ($i = 0; $i < self::ITERATION_LIMIT; $i++) {
            $where = [
                Notification::ATTR_ACTION_ID => $actionIds,
                Notification::ATTR_USER_ID => $user->getId(),
            ];

            if ($cursorNumber !== null) {
                $where[Notification::ATTR_NUMBER . '>'] = $cursorNumber;
            }

            $batch = $this->entityManager
                ->getRDBRepositoryByClass(Notification::class)
                ->where($where)
                ->order(Notification::ATTR_NUMBER, Order::ASC)
                ->limit(0, self::FILTER_BATCH_MAX_SIZE)
                ->find();

            /** @var Notification[] $subList */
            $subList = iterator_to_array($batch);

            if ($subList === []) {
                break;
            }

            $cursorNumber = $this->extractLastCursorNumber($subList);

            $this->accessChecker->prefetchForNotifications($user, $subList);

            foreach ($subList as $item) {
                if (!$this->accessChecker->check($user, $item)) {
                    continue;
                }

                $actionId = $this->normalizeActionId($item->getActionId());

                if ($actionId !== null) {
                    $counts[$actionId] = ($counts[$actionId] ?? 0) + 1;
                }

                $ids[] = $item->getId();
            }

            if (count($subList) < self::FILTER_BATCH_MAX_SIZE || $cursorNumber === null) {
                break;
            }
        }

        return [
            'counts' => $counts,
            'ids' => $ids,
        ];
    }

    private function isActionGroupingEnabled(): bool
    {
        // @todo Param in preferences?
        return (bool) ($this->config->get('notificationGrouping') ?? true);
    }

    private function prepareSetFields(Notification $entity, User $user): void
    {
        $relatedName = $entity->getData()->relatedName ?? null;
        $createdByName = $entity->getData()->createdByName ?? null;

        $related = $entity->getRelated();

        if ($related && $relatedName !== null) {
            if ($this->accessChecker->checkEntityNameRead($user, $related->getEntityType())) {
                $entity->set('relatedName', $relatedName);
            } else {
                $entity->set('relatedName', null);
            }
        }

        $createdBy = $entity->getCreatedBy();

        if ($createdBy && $createdByName !== null) {
            $createdById = $createdBy->getId();
            $canReadCreatedBy = $this->accessChecker->checkActorUserNameRead($user, $createdById);

            if ($canReadCreatedBy) {
                $entity->set('createdByName', $createdByName);
            } else {
                $entity->set('createdByName', null);
            }
        }
    }

    private function isGroupingEnabled(User $user): bool
    {
        return $this->preferencesProvider->tryGet($user->getId())?->get('notificationGrouping') ?? false;
    }

    /**
     * @param RDBSelectBuilder<Notification>|SelectBuilder $builder
     */
    private function applyRelatedAccess(
        RDBSelectBuilder|SelectBuilder $builder,
        User $user,
        bool $includeRelatedType = true,
    ): void {
        $ignoreScopeList = $this->getIgnoreScopeList($user);

        if ($ignoreScopeList === []) {
            return;
        }

        $builder->where([
            'OR' => [
                Notification::ATTR_RELATED_PARENT_TYPE => null,
                Notification::ATTR_RELATED_PARENT_TYPE . '!=' => $ignoreScopeList,
            ],
        ]);

        if ($includeRelatedType) {
            $builder->where([
                'OR' => [
                    Notification::ATTR_RELATED_TYPE => null,
                    Notification::ATTR_RELATED_TYPE . '!=' => $ignoreScopeList,
                ],
            ]);
        }
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareQueryBuilder(
        User $user,
        SearchParams $searchParams,
        bool $notRead = false,
        ?string $beforeNumber = null,
    ): SelectBuilder {
        $builder = $this->selectBuilderFactory
            ->create()
            ->from(Notification::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withComplexExpressionsForbidden()
            ->buildQueryBuilder()
            ->where([Notification::ATTR_USER_ID => $user->getId()])
            ->order([])
            ->order(Notification::ATTR_NUMBER, Order::DESC);

        if ($notRead) {
            $builder->where([Notification::ATTR_READ => false]);
        }

        if ($beforeNumber !== null && $beforeNumber !== '') {
            $builder->where([Notification::ATTR_NUMBER . '<' => $beforeNumber]);
        }

        $this->applyRelatedAccess($builder, $user);

        return $builder;
    }

    /**
     * @param Notification[] $subList
     */
    private function extractLastCursorNumber(array $subList): ?string
    {
        $last = end($subList);

        if (!$last instanceof Notification) {
            return null;
        }

        $raw = $last->get(Notification::ATTR_NUMBER);

        if ($raw === null || $raw === '') {
            return null;
        }

        return (string) $raw;
    }

    private function normalizeActionId(?string $raw): ?string
    {
        return ($raw !== null && $raw !== '') ? $raw : null;
    }

    /**
     * @param array<string, true> $seenActionIds
     */
    private function applyExcludedActionIds(SelectBuilder $builder, array $seenActionIds): void
    {
        $excludedIds = array_slice(
            array_map(strval(...), array_keys($seenActionIds)),
            0,
            self::MAX_EXCLUDED_GROUPS,
        );

        if ($excludedIds === []) {
            return;
        }

        $builder->where(
            OrGroup::create(
                Cond::equal(Expr::column(Notification::ATTR_ACTION_ID), null),
                Cond::notIn(Expr::column(Notification::ATTR_ACTION_ID), $excludedIds),
            )
        );
    }

    /**
     * @param string[] $recordGroupNoteTypes
     * @param array<string, array<string, true>> $excludedRecordParentsByType
     */
    private function applyExcludedRecordGroups(
        SelectBuilder $builder,
        array $recordGroupNoteTypes,
        array $excludedRecordParentsByType,
        bool $excludeEmailGroup,
    ): void {
        if ($excludeEmailGroup) {
            $this->excludeEmailReceivedType($builder);
        }

        foreach ($excludedRecordParentsByType as $excludedType => $excludedIdMap) {
            $builder->where(
                OrGroup::create(
                    Cond::equal(Expr::column(Notification::FIELD_TYPE), null),
                    Cond::notIn(Expr::column(Notification::FIELD_TYPE), $recordGroupNoteTypes),
                    Cond::equal(Expr::column(Notification::ATTR_RELATED_PARENT_TYPE), null),
                    Cond::equal(Expr::column(Notification::ATTR_RELATED_PARENT_ID), null),
                    Cond::notEqual(Expr::column(Notification::ATTR_RELATED_PARENT_TYPE), $excludedType),
                    Cond::notIn(
                        Expr::column(Notification::ATTR_RELATED_PARENT_ID),
                        array_map(strval(...), array_keys($excludedIdMap))
                    ),
                )
            );
        }
    }

    private function excludeEmailReceivedType(SelectBuilder $builder): void
    {
        $builder->where(
            OrGroup::create(
                Cond::equal(Expr::column(Notification::FIELD_TYPE), null),
                Cond::notEqual(Expr::column(Notification::FIELD_TYPE), Notification::TYPE_EMAIL_RECEIVED),
            )
        );
    }

    /**
     * @internal
     * @return string[]
     */
    public function getRecordGroupNoteTypes(): array
    {
        return [
            Notification::TYPE_NOTE,
            Notification::TYPE_USER_REACTION,
            Notification::TYPE_COLLABORATING,
            'EventAttendee',
        ];
    }
}
