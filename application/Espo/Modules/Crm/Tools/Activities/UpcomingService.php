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

namespace Espo\Modules\Crm\Tools\Activities;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\Bool\Filters\OnlyMy;
use Espo\Core\Select\Bool\Filters\Shared;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Modules\Crm\Classes\Select\Meeting\BoolFilters\OnlyMy as MeetingOnlyMy;
use Espo\Modules\Crm\Classes\Select\Meeting\PrimaryFilters\Planned;
use Espo\Modules\Crm\Classes\Select\Task\PrimaryFilters\Actual;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Entity;
use Espo\ORM\Query\Select;
use Espo\Core\Acl\Table;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\ConverterFactory as WhereConverterFactory;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;

use Exception;
use PDO;
use DateTime;
use RuntimeException;

class UpcomingService
{
    public const int MAX_FUTURE_DAYS = 3650;

    private const UPCOMING_ACTIVITIES_FUTURE_DAYS = 1;
    private const UPCOMING_ACTIVITIES_TASK_FUTURE_DAYS = 7;
    private const int MAX_BACKFILL_PAGES = 10;
    private const int MAX_SCAN_BATCH_SIZE = 50;
    private const int ZERO_MAX_SIZE_BATCH_SIZE = 20;
    private const int MAX_PRE_OFFSET_SCAN = 100;
    private const int MAX_HYDRATION_OVERHEAD = 150;
    private const int MAX_DIRECT_HYDRATION_BUDGET = 400;

    public function __construct(
        private WhereConverterFactory $whereConverterFactory,
        private SelectBuilderFactory $selectBuilderFactory,
        private Config $config,
        private Metadata $metadata,
        private Acl $acl,
        private EntityManager $entityManager,
        private ServiceContainer $serviceContainer,
        private Config\ApplicationConfig $applicationConfig,
    ) {}

    /**
     * Get upcoming activities.
     *
     * @return RecordCollection<Entity>
     * @throws Forbidden
     * @throws NotFound
     * @throws BadRequest
     */
    public function get(string $userId, Params $params): RecordCollection
    {
        /** @var ?User $user */
        $user = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$user) {
            throw new NotFound();
        }

        $this->accessCheck($user);

        $rawEntityTypeList = $params->entityTypeList ?? $this->config->get('activitiesEntityList', []);
        $entityTypeList = [];

        if (is_array($rawEntityTypeList)) {
            foreach ($rawEntityTypeList as $item) {
                if (is_string($item) && $item !== '') {
                    $entityTypeList[] = $item;
                }
            }
        }

        $entityTypeList = array_values(array_unique($entityTypeList));

        $futureDays = $params->futureDays ??
            $this->config->get('activitiesUpcomingFutureDays', self::UPCOMING_ACTIVITIES_FUTURE_DAYS);

        if (!is_int($futureDays) || $futureDays < 0 || $futureDays > self::MAX_FUTURE_DAYS) {
            throw new BadRequest("Invalid futureDays.");
        }

        $offset = $params->offset ?? 0;
        $maxSize = $params->maxSize ?? 0;

        if ($offset < 0 || $maxSize < 0) {
            throw new BadRequest("Invalid pagination parameters.");
        }

        $queryList = [];
        $activeEntityTypeList = [];

        foreach ($entityTypeList as $entityType) {
            if (
                !$this->metadata->get(['scopes', $entityType, 'activity']) &&
                $entityType !== Task::ENTITY_TYPE
            ) {
                continue;
            }

            if (
                !$this->acl->tryCheck($entityType, Table::ACTION_READ) ||
                !$this->metadata->get(['entityDefs', $entityType, 'fields', 'dateStart']) ||
                !$this->metadata->get(['entityDefs', $entityType, 'fields', 'dateEnd']) ||
                !$this->canReadRequiredUpcomingFields($entityType, $user)
            ) {
                continue;
            }

            $activeEntityTypeList[] = $entityType;
            $queryList[] = $this->getEntityTypeQuery($entityType, $user, $futureDays, $params->includeShared);
        }

        if ($queryList === []) {
            return RecordCollection::create(new EntityCollection(), 0);
        }

        $builder = $this->entityManager
            ->getQueryBuilder()
            ->union();

        foreach ($queryList as $query) {
            $builder->query($query);
        }

        $unionCountQuery = $builder->build();

        $countQuery = $this->entityManager->getQueryBuilder()
            ->select()
            ->fromQuery($unionCountQuery, 'c')
            ->select('COUNT:(c.id)', 'count')
            ->build();

        $countSth = $this->entityManager->getQueryExecutor()->execute($countQuery);

        $row = $countSth->fetch(PDO::FETCH_ASSOC);

        $totalCount = is_array($row) && isset($row['count']) ? (int) $row['count'] : 0;

        $orderedBuilder = $builder
            ->order('dateEndIsNull')
            ->order('order')
            ->order('dateStart')
            ->order('dateEnd')
            ->order('name')
            ->order('id');

        $collection = new EntityCollection();

        if ($totalCount <= 0) {
            /** @var RecordCollection<Entity> */
            return RecordCollection::create($collection, 0);
        }

        $hasCustomAccessChecker = $this->hasCustomRestrictingAccessChecker($activeEntityTypeList);

        if ($maxSize === 0) {
            /** @var array<string, true> $seenKeys */
            $seenKeys = [];
            $rawOffset = 0;
            $seenReadable = 0;
            $deniedCount = 0;
            $reachedEnd = false;
            $maxZeroScanRows = self::MAX_BACKFILL_PAGES * self::ZERO_MAX_SIZE_BATCH_SIZE;

            for ($page = 0; $page < self::MAX_BACKFILL_PAGES; $page++) {
                $unionQuery = (clone $orderedBuilder)
                    ->limit($rawOffset, self::ZERO_MAX_SIZE_BATCH_SIZE)
                    ->build();

                $sth = $this->entityManager->getQueryExecutor()->execute($unionQuery);
                $rows = $sth->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $batchCount = count($rows);

                if ($batchCount === 0) {
                    $reachedEnd = true;

                    break;
                }

                $sawNewRow = false;

                foreach ($rows as $row) {
                    /** @var string $itemEntityType */
                    $itemEntityType = $row['entityType'];
                    /** @var string $itemId */
                    $itemId = $row['id'];
                    $rowKey = $itemEntityType . ':' . $itemId;

                    if (isset($seenKeys[$rowKey])) {
                        continue;
                    }

                    $seenKeys[$rowKey] = true;
                    $sawNewRow = true;

                    $entity = $this->entityManager->getEntityById($itemEntityType, $itemId);

                    if (!$entity || !$this->acl->tryCheck($entity, Table::ACTION_READ)) {
                        $deniedCount++;

                        continue;
                    }

                    $seenReadable++;
                }

                $rawOffset += $batchCount;

                // Only fast-return SQL totalCount when no custom restricting PHP accessChecker
                // is configured and zero rows in the first probe batch were denied/deleted.
                if (
                    !$hasCustomAccessChecker &&
                    $page === 0 &&
                    $totalCount > $maxZeroScanRows &&
                    $deniedCount === 0 &&
                    $seenReadable > 0
                ) {
                    /** @var RecordCollection<Entity> */
                    return RecordCollection::create($collection, $totalCount);
                }

                if ($batchCount < self::ZERO_MAX_SIZE_BATCH_SIZE || $rawOffset >= $totalCount || !$sawNewRow) {
                    $reachedEnd = $batchCount < self::ZERO_MAX_SIZE_BATCH_SIZE || $rawOffset >= $totalCount;

                    break;
                }
            }

            $effectiveTotal = $reachedEnd
                ? $seenReadable
                : ($seenReadable > 0 ? RecordCollection::TOTAL_HAS_MORE : 0);

            /** @var RecordCollection<Entity> */
            return RecordCollection::create($collection, $effectiveTotal);
        }

        if ($offset >= $totalCount) {
            /** @var RecordCollection<Entity> */
            return RecordCollection::create(
                $collection,
                $hasCustomAccessChecker ? RecordCollection::TOTAL_HAS_NO_MORE : $totalCount
            );
        }

        // Fast direct-offset path for deep offsets (> MAX_PRE_OFFSET_SCAN) when SQL strict
        // access control aligns with PHP ACL (no custom restricting accessCheckerClassName):
        // avoids hard 1,000-row truncation and prevents 4,000-query N+1 DoS.
        if (!$hasCustomAccessChecker && $offset > self::MAX_PRE_OFFSET_SCAN) {
            /** @var array<string, true> $seenKeys */
            $seenKeys = [];
            $rawOffset = $offset;
            $deniedCount = 0;
            $hydratedCount = 0;
            $hasMoreReadable = false;
            $reachedEnd = false;
            $batchSize = min(max($maxSize + 1, 20), self::MAX_SCAN_BATCH_SIZE);
            $maxHydrations = min($maxSize + 1 + self::MAX_HYDRATION_OVERHEAD, self::MAX_DIRECT_HYDRATION_BUDGET);

            while ($hydratedCount < $maxHydrations) {
                $remainingBudget = $maxHydrations - $hydratedCount;
                $limit = min($batchSize, $remainingBudget);

                $unionQuery = (clone $orderedBuilder)
                    ->limit($rawOffset, $limit)
                    ->build();

                $sth = $this->entityManager->getQueryExecutor()->execute($unionQuery);
                $rows = $sth->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $batchCount = count($rows);

                if ($batchCount === 0) {
                    $reachedEnd = true;

                    break;
                }

                $sawNewRow = false;

                foreach ($rows as $row) {
                    /** @var string $itemEntityType */
                    $itemEntityType = $row['entityType'];
                    /** @var string $itemId */
                    $itemId = $row['id'];
                    $rowKey = $itemEntityType . ':' . $itemId;

                    if (isset($seenKeys[$rowKey])) {
                        continue;
                    }

                    $seenKeys[$rowKey] = true;
                    $sawNewRow = true;
                    $hydratedCount++;

                    $entity = $this->entityManager->getEntityById($itemEntityType, $itemId);

                    if (!$entity || !$this->acl->tryCheck($entity, Table::ACTION_READ)) {
                        $deniedCount++;

                        continue;
                    }

                    if (count($collection) < $maxSize) {
                        if (
                            $entity instanceof CoreEntity &&
                            $entity->hasLinkParentField(Field::PARENT)
                        ) {
                            $this->loadParentNameSafely($entity, $itemEntityType);
                        }

                        $this->serviceContainer->get($itemEntityType)->prepareEntityForOutput($entity);

                        $collection->append($entity);
                    } else {
                        $hasMoreReadable = true;

                        break 2;
                    }
                }

                $rawOffset += $batchCount;

                if ($batchCount < $limit || $rawOffset >= $totalCount || !$sawNewRow) {
                    $reachedEnd = $batchCount < $limit || $rawOffset >= $totalCount;

                    break;
                }
            }

            if ($deniedCount === 0) {
                $effectiveTotal = $totalCount;
            } elseif ($reachedEnd) {
                $effectiveTotal = RecordCollection::TOTAL_HAS_NO_MORE;
            } elseif ($hasMoreReadable || count($collection) > 0) {
                $effectiveTotal = RecordCollection::TOTAL_HAS_MORE;
            } else {
                $effectiveTotal = RecordCollection::TOTAL_HAS_NO_MORE;
            }

            /** @var RecordCollection<Entity> */
            return RecordCollection::create($collection, $effectiveTotal);
        }

        if ($offset >= self::MAX_DIRECT_HYDRATION_BUDGET) {
            /** @var RecordCollection<Entity> */
            return RecordCollection::create($collection, RecordCollection::TOTAL_HAS_NO_MORE);
        }

        /** @var array<string, true> $seenKeys */
        $seenKeys = [];
        $targetReadable = $offset + $maxSize + 1;
        $batchSize = min(max($maxSize + 1, 20), self::MAX_SCAN_BATCH_SIZE);
        $maxHydrations = min($targetReadable + self::MAX_HYDRATION_OVERHEAD, self::MAX_DIRECT_HYDRATION_BUDGET);
        $rawOffset = 0;
        $seenReadable = 0;
        $hydratedCount = 0;
        $hasMoreReadable = false;
        $reachedEnd = false;

        while ($hydratedCount < $maxHydrations) {
            $remainingBudget = $maxHydrations - $hydratedCount;
            $limit = min($batchSize, $remainingBudget);

            $unionQuery = (clone $orderedBuilder)
                ->limit($rawOffset, $limit)
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($unionQuery);

            $rows = $sth->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $batchCount = count($rows);

            if ($batchCount === 0) {
                $reachedEnd = true;

                break;
            }

            $sawNewRow = false;

            foreach ($rows as $row) {
                /** @var string $itemEntityType */
                $itemEntityType = $row['entityType'];
                /** @var string $itemId */
                $itemId = $row['id'];
                $rowKey = $itemEntityType . ':' . $itemId;

                if (isset($seenKeys[$rowKey])) {
                    continue;
                }

                $seenKeys[$rowKey] = true;
                $sawNewRow = true;
                $hydratedCount++;

                $entity = $this->entityManager->getEntityById($itemEntityType, $itemId);

                if (!$entity || !$this->acl->tryCheck($entity, Table::ACTION_READ)) {
                    continue;
                }

                if ($seenReadable >= $offset && count($collection) < $maxSize) {
                    if (
                        $entity instanceof CoreEntity &&
                        $entity->hasLinkParentField(Field::PARENT)
                    ) {
                        $this->loadParentNameSafely($entity, $itemEntityType);
                    }

                    $this->serviceContainer->get($itemEntityType)->prepareEntityForOutput($entity);

                    $collection->append($entity);
                }

                $seenReadable++;

                if ($seenReadable >= $targetReadable) {
                    $hasMoreReadable = true;

                    break 2;
                }
            }

            $rawOffset += $batchCount;

            if ($batchCount < $limit || $rawOffset >= $totalCount || !$sawNewRow) {
                $reachedEnd = $batchCount < $limit || $rawOffset >= $totalCount;

                break;
            }
        }

        if ($reachedEnd) {
            $effectiveTotal = $seenReadable;
        } elseif ($hasMoreReadable) {
            $effectiveTotal = count($collection) > 0
                ? RecordCollection::TOTAL_HAS_MORE
                : ($seenReadable > 0 ? RecordCollection::TOTAL_HAS_NO_MORE : 0);
        } elseif (
            count($collection) > 0 &&
            (
                !$hasCustomAccessChecker ||
                (
                    ($offset + count($collection)) < self::MAX_DIRECT_HYDRATION_BUDGET &&
                    $hydratedCount < self::MAX_DIRECT_HYDRATION_BUDGET
                )
            )
        ) {
            $effectiveTotal = RecordCollection::TOTAL_HAS_MORE;
        } else {
            $effectiveTotal = $seenReadable > 0 ? RecordCollection::TOTAL_HAS_NO_MORE : 0;
        }

        /** @var RecordCollection<Entity> */
        return RecordCollection::create($collection, $effectiveTotal);
    }

    /**
     * @param string[] $entityTypeList
     */
    private function hasCustomRestrictingAccessChecker(array $entityTypeList): bool
    {
        $sqlAlignedBuiltInCheckers = [
            'Espo\\Modules\\Crm\\Classes\\Acl\\Meeting\\AccessChecker',
            'Espo\\Modules\\Crm\\Classes\\Acl\\Call\\AccessChecker',
        ];

        foreach ($entityTypeList as $entityType) {
            $checkerClass = $this->metadata->get(['aclDefs', $entityType, 'accessCheckerClassName']);

            if (
                is_string($checkerClass) &&
                $checkerClass !== '' &&
                !in_array($checkerClass, $sqlAlignedBuiltInCheckers, true)
            ) {
                return true;
            }

            $ownershipCheckerClass = $this->metadata->get(['aclDefs', $entityType, 'ownershipCheckerClassName']);

            if (is_string($ownershipCheckerClass) && $ownershipCheckerClass !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws Forbidden
     * @throws BadRequest
     */
    private function getEntityTypeQuery(string $entityType, User $user, int $futureDays, bool $includeShared): Select
    {
        try {
            $beforeString = (new DateTime())->modify('+' . $futureDays . ' days')
                ->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);
        } catch (Exception $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        $targetBuilder = $this->selectBuilderFactory
            ->create()
            ->from($entityType)
            ->forUser($user)
            ->withBoolFilter(OnlyMy::NAME);

        if (
            $includeShared &&
            $this->metadata->get("scopes.$entityType.collaborators") &&
            $this->acl->checkField($entityType, Field::COLLABORATORS, Table::ACTION_READ) &&
            $this->acl->checkLink($entityType, Field::COLLABORATORS, Table::ACTION_READ)
        ) {
            $targetBuilder->withBoolFilter(Shared::NAME);
        }

        $orderField = 'dateStart';
        $primaryFilter = Planned::NAME;

        if ($entityType === Task::ENTITY_TYPE) {
            $orderField = 'dateEnd';
            $primaryFilter = Actual::NAME;
        }

        $targetBuilder->withPrimaryFilter($primaryFilter);

        $targetQuery = $targetBuilder->build();

        $queryBuilder = $this->selectBuilderFactory
            ->create()
            ->from($entityType)
            ->clone($targetQuery)
            ->withStrictAccessControl()
            ->buildQueryBuilder();

        $this->apply($entityType, $user, $queryBuilder, $beforeString);

        $nameSelect = $this->acl->checkField($entityType, Field::NAME, Table::ACTION_READ)
            ? Field::NAME
            : ['null', Field::NAME];

        $queryBuilder->select([
            'id',
            $nameSelect,
            'dateStart',
            'dateEnd',
            ['"' . $entityType . '"', 'entityType'],
            ['IS_NULL:(dateEnd)', 'dateEndIsNull'],
            [$orderField, 'order'],
        ]);

        return $queryBuilder->build();
    }

    private function canReadRequiredUpcomingFields(string $entityType, User $targetUser): bool
    {
        foreach (['dateStart', 'dateEnd', 'status'] as $field) {
            if (!$this->acl->checkField($entityType, $field, Table::ACTION_READ)) {
                return false;
            }
        }

        foreach (['dateStartDate', 'dateEndDate'] as $utilityDateField) {
            if (
                $this->metadata->get(['entityDefs', $entityType, 'fields', $utilityDateField]) &&
                !$this->acl->checkField($entityType, $utilityDateField, Table::ACTION_READ)
            ) {
                return false;
            }
        }

        return $this->canReadOnlyMyOwnershipField($entityType, $targetUser);
    }

    private function canReadOnlyMyOwnershipField(string $entityType, User $targetUser): bool
    {
        $onlyMyClass = $this->metadata->get(['selectDefs', $entityType, 'boolFilterClassNameMap', OnlyMy::NAME]);

        if (
            $onlyMyClass === MeetingOnlyMy::class ||
            $entityType === Meeting::ENTITY_TYPE ||
            $entityType === Call::ENTITY_TYPE
        ) {
            return $this->acl->checkField($entityType, 'users', Table::ACTION_READ) &&
                $this->acl->checkLink($entityType, 'users', Table::ACTION_READ);
        }

        if ($targetUser->isPortal()) {
            $ownerField = 'createdBy';
        } elseif ($this->metadata->get(['entityDefs', $entityType, 'fields', Field::ASSIGNED_USERS])) {
            $ownerField = Field::ASSIGNED_USERS;
        } elseif ($this->metadata->get(['entityDefs', $entityType, 'fields', Field::ASSIGNED_USER])) {
            $ownerField = Field::ASSIGNED_USER;
        } else {
            $ownerField = 'createdBy';
        }

        return $this->acl->checkField($entityType, $ownerField, Table::ACTION_READ) &&
            $this->acl->checkLink($entityType, $ownerField, Table::ACTION_READ);
    }

    private function loadParentNameSafely(CoreEntity $entity, string $entityType): void
    {
        if (!$this->acl->checkField($entityType, Field::PARENT, Table::ACTION_READ)) {
            $entity->clear(Field::PARENT . 'Name');

            return;
        }

        $parentType = $entity->get(Field::PARENT . 'Type');
        $parentId = $entity->get(Field::PARENT . 'Id');

        if (!is_string($parentType) || $parentType === '' || !is_string($parentId) || $parentId === '') {
            return;
        }

        if (
            !$this->entityManager->hasRepository($parentType) ||
            !$this->entityManager->getRepository($parentType) instanceof RDBRepository ||
            !$this->entityManager->getDefs()->hasEntity($parentType) ||
            $this->entityManager->getDefs()->getEntity($parentType)->getParam('skipRebuild') ||
            !$this->acl->tryCheck($parentType, Table::ACTION_READ) ||
            !$this->acl->checkField($parentType, Field::NAME, Table::ACTION_READ)
        ) {
            $entity->clear(Field::PARENT . 'Name');

            return;
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if (!$parent || !$this->acl->tryCheck($parent, Table::ACTION_READ)) {
            $entity->clear(Field::PARENT . 'Name');

            return;
        }

        $parentName = $parent->get(Field::NAME);

        $entity->set(Field::PARENT . 'Name', is_string($parentName) ? $parentName : null);
    }

    private function getUserTimeZone(User $user): string
    {
        $preferences = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $user->getId());

        if ($preferences) {
            $timeZone = $preferences->get('timeZone');

            if ($timeZone) {
                return $timeZone;
            }
        }

        return $this->applicationConfig->getTimeZone();
    }

    /**
     * @throws Forbidden
     */
    private function accessCheck(Entity $entity): void
    {
        if ($entity instanceof User) {
            if (!$this->acl->checkUserPermission($entity, Acl\Permission::USER_CALENDAR)) {
                throw new Forbidden();
            }

            return;
        }

        if (!$this->acl->check($entity, Table::ACTION_READ)) {
            throw new Forbidden();
        }
    }

    /**
     * @throws BadRequest
     */
    private function applyTask(
        User $user,
        SelectBuilder $queryBuilder,
        string $beforeString
    ): void {

        $converter = $this->whereConverterFactory->create(Task::ENTITY_TYPE, $user);
        $timeZone = $this->getUserTimeZone($user);

        $rawTaskFutureDays = $this->config->get(
            'activitiesUpcomingTaskFutureDays',
            self::UPCOMING_ACTIVITIES_TASK_FUTURE_DAYS
        );

        $upcomingTaskFutureDays = is_int($rawTaskFutureDays)
            ? max(0, min(self::MAX_FUTURE_DAYS, $rawTaskFutureDays))
            : self::UPCOMING_ACTIVITIES_TASK_FUTURE_DAYS;

        $taskBeforeString = (new DateTime())
            ->modify('+' . $upcomingTaskFutureDays . ' days')
            ->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        $queryBuilder->where([
            'OR' => [
                [
                    'dateStart' => null,
                    'OR' => [
                        'dateEnd' => null,
                        $converter->convert(
                            $queryBuilder,
                            WhereItem::fromRaw([
                                'type' => 'before',
                                'attribute' => 'dateEnd',
                                'value' => $taskBeforeString,
                            ])
                        )->getRaw()
                    ]
                ],
                [
                    'dateStart!=' => null,
                    'OR' => [
                        $converter->convert(
                            $queryBuilder,
                            WhereItem::fromRaw([
                                'type' => 'past',
                                'attribute' => 'dateStart',
                                'dateTime' => true,
                                'timeZone' => $timeZone,
                            ])
                        )->getRaw(),
                        $converter->convert(
                            $queryBuilder,
                            WhereItem::fromRaw([
                                'type' => 'today',
                                'attribute' => 'dateStart',
                                'dateTime' => true,
                                'timeZone' => $timeZone,
                            ])
                        )->getRaw(),
                        $converter->convert(
                            $queryBuilder,
                            WhereItem::fromRaw([
                                'type' => 'before',
                                'attribute' => 'dateStart',
                                'value' => $beforeString,
                            ])
                        )->getRaw(),
                    ]
                ],
            ],
        ]);
    }

    /**
     * @throws BadRequest
     */
    private function apply(
        string $entityType,
        User $user,
        SelectBuilder $queryBuilder,
        string $beforeString
    ): void {

        if ($entityType === Task::ENTITY_TYPE) {
            $this->applyTask($user, $queryBuilder, $beforeString);

            return;
        }

        $converter = $this->whereConverterFactory->create($entityType, $user);
        $timeZone = $this->getUserTimeZone($user);

        $queryBuilder->where([
            'OR' => [
                $converter->convert(
                    $queryBuilder,
                    WhereItem::fromRaw([
                        'type' => 'today',
                        'attribute' => 'dateStart',
                        'dateTime' => true,
                        'timeZone' => $timeZone,
                    ])
                )->getRaw(),
                [
                    $converter->convert(
                        $queryBuilder,
                        WhereItem::fromRaw([
                            'type' => 'future',
                            'attribute' => 'dateEnd',
                            'dateTime' => true,
                            'timeZone' => $timeZone,
                        ])
                    )->getRaw(),
                    $converter->convert(
                        $queryBuilder,
                        WhereItem::fromRaw([
                            'type' => 'before',
                            'attribute' => 'dateStart',
                            'value' => $beforeString,
                        ])
                    )->getRaw(),
                ],
            ],
        ]);
    }
}
