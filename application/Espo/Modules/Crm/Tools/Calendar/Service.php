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

namespace Espo\Modules\Crm\Tools\Calendar;

use DateTimeZone;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\Helpers\RelationQueryHelper;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Tools\Calendar\FreeBusy\FetchParams as FetchBusyParams;
use Espo\Modules\Crm\Tools\Calendar\Items\BusyRange;
use Espo\Modules\Crm\Tools\Calendar\Items\Event;
use Espo\Modules\Crm\Tools\Calendar\Items\NonWorkingRange;
use Espo\Modules\Crm\Tools\Calendar\Items\WorkingRange;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Select;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Tools\WorkingTime\Calendar as WorkingCalendar;
use Espo\Tools\WorkingTime\CalendarFactory as WorkingCalendarFactory;
use Espo\Core\ServiceFactory;
use Espo\Tools\WorkingTime\Extractor;

use PDO;
use Exception;
use RuntimeException;

class Service
{
    private const BUSY_RANGES_MAX_RANGE_DAYS = 20;
    private const BATCH_SIZE = 1000;
    private const USER_ID_CHUNK_SIZE = 200;
    private const CALENDAR_USER_ID_ALIAS = '_calendarUserId';

    /** @var array<string, string[]> */
    private array $entityTypeCanceledStatusListCacheMap = [];
    /** @var array<string, string> */
    private array $userTimezoneStringCache = [];
    /** @var array<string, bool> */
    private array $scopeHasCustomCalendarQueryCache = [];
    /** @var array<string, object> */
    private array $customCalendarQueryServiceCache = [];

    public function __construct(
        private EntityManager $entityManager,
        private Config $config,
        private WorkingCalendarFactory $workingCalendarFactory,
        private Acl $acl,
        private Metadata $metadata,
        private SelectBuilderFactory $selectBuilderFactory,
        private User $user,
        private ServiceFactory $serviceFactory,
        private RelationQueryHelper $relationQueryHelper,
        private Config\ApplicationConfig $applicationConfig,
    ) {}

    /**
     * Fetch events and ranges.
     *
     * @return (Event|NonWorkingRange|WorkingRange)[]
     * @throws NotFound
     * @throws Forbidden
     */
    public function fetch(string $userId, FetchParams $fetchParams): array
    {
        $user = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user) {
            throw new NotFound();
        }

        return $this->fetchInternal($user, $fetchParams);

    }

    /**
     * Fetch events and ranges.
     *
     * @return (Event|NonWorkingRange|WorkingRange)[]
     * @throws Forbidden
     */
    private function fetchInternal(User $user, FetchParams $fetchParams, bool $skipAccessCheck = false): array
    {
        $from = $fetchParams->getFrom()->toString();
        $to = $fetchParams->getTo()->toString();
        $skipAcl = $fetchParams->skipAcl();

        if (!$skipAccessCheck) {
            $this->accessCheck($user);
        }

        $workingRangeItemList = $this->fetchWorkingRangeListForUser($user, $fetchParams);
        $allowedScopeList = $this->resolveAllowedScopeList($fetchParams->getScopeList());

        $queryList = [];

        foreach ($allowedScopeList as $scope) {
            $queryList[] = $this->getCalendarQuery($scope, $user->getId(), $from, $to, $skipAcl);
        }

        if ($queryList === []) {
            return $workingRangeItemList;
        }

        $rowList = $this->executeUnionQueries($queryList);

        $eventList = [];

        foreach ($rowList as $row) {
            $eventList[] = $this->createEventFromRow($row);
        }

        return array_merge($eventList, $workingRangeItemList);
    }

    /**
     * @return (NonWorkingRange|WorkingRange)[]
     */
    private function fetchWorkingRangeListForUser(User $user, FetchParams $fetchParams): array
    {
        if (!$fetchParams->workingTimeRanges() && !$fetchParams->workingTimeRangesInverted()) {
            return [];
        }

        $workingCalendar = $this->workingCalendarFactory->createForUser($user);

        $workingRangeItemList = $workingCalendar->isAvailable() ?
            $this->getWorkingRangeList($workingCalendar, $fetchParams) : [];

        if (
            $workingCalendar->isAvailable() &&
            !$fetchParams->workingTimeRangesInverted() &&
            $workingRangeItemList === []
        ) {
            // Empty range for fullcalendar. The whole range is non-working.
            $workingRangeItemList = [
                new WorkingRange($fetchParams->getFrom(), $fetchParams->getFrom())
            ];
        }

        return $workingRangeItemList;
    }

    /**
     * @param ?string[] $scopeList
     * @return string[]
     */
    private function resolveAllowedScopeList(?array $scopeList): array
    {
        $calendarEntityList = $this->config->get('calendarEntityList', []);

        if (is_null($scopeList)) {
            $scopeList = $calendarEntityList;
        }

        $allowedScopeList = [];

        foreach ($scopeList as $scope) {
            if (!in_array($scope, $calendarEntityList)) {
                continue;
            }

            if (!$this->acl->checkScope($scope)) {
                continue;
            }

            if (!$this->metadata->get(['scopes', $scope, 'calendar'])) {
                continue;
            }

            $allowedScopeList[] = $scope;
        }

        return array_values(array_unique($allowedScopeList));
    }

    /**
     * @param Select[] $queryList
     * @return array<int, array<string, mixed>>
     */
    private function executeUnionQueries(array $queryList): array
    {
        $builder = $this->entityManager
            ->getQueryBuilder()
            ->union();

        foreach ($queryList as $query) {
            $builder->query($query);
        }

        $unionQuery = $builder->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($unionQuery);

        /** @var array<int, array<string, mixed>> */
        return $sth->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function createEventFromRow(array $row): Event
    {
        $dateStart = is_string($row['dateStart'] ?? null) && $row['dateStart'] !== '' ?
            DateTimeField::fromString($row['dateStart']) : null;
        $dateEnd = is_string($row['dateEnd'] ?? null) && $row['dateEnd'] !== '' ?
            DateTimeField::fromString($row['dateEnd']) : null;
        $scope = is_string($row['scope'] ?? null) ? $row['scope'] : '';

        return new Event($dateStart, $dateEnd, $scope, $row);
    }

    /**
     * @param string[] $userIdList
     * @return array<string, User>
     */
    private function fetchUsersByIdList(array $userIdList): array
    {
        $uniqueIdList = array_values(array_unique(
            array_map(static fn ($id): string => (string) $id, $userIdList)
        ));

        if ($uniqueIdList === []) {
            return [];
        }

        $userMap = [];
        $repository = $this->entityManager->getRDBRepositoryByClass(User::class);

        foreach (array_chunk($uniqueIdList, self::BATCH_SIZE) as $chunk) {
            $users = $repository
                ->where([Attribute::ID => $chunk])
                ->find();

            foreach ($users as $user) {
                $userMap[(string) $user->getId()] = $user;
            }
        }

        return $userMap;
    }

    private function hasCustomCalendarQuery(string $scope): bool
    {
        if (array_key_exists($scope, $this->scopeHasCustomCalendarQueryCache)) {
            return $this->scopeHasCustomCalendarQueryCache[$scope];
        }

        if (!$this->serviceFactory->checkExists($scope)) {
            $this->scopeHasCustomCalendarQueryCache[$scope] = false;

            return false;
        }

        $service = $this->serviceFactory->create($scope);
        $has = method_exists($service, 'getCalenderQuery');

        $this->scopeHasCustomCalendarQueryCache[$scope] = $has;

        if ($has) {
            $this->customCalendarQueryServiceCache[$scope] = $service;
        }

        return $has;
    }

    private function isTaskAssignedUsersEnabled(): bool
    {
        return
            $this->metadata->get(['entityDefs', Task::ENTITY_TYPE, 'fields', Field::ASSIGNED_USERS, 'type']) ===
                FieldType::LINK_MULTIPLE &&
            !$this->metadata->get(['entityDefs', Task::ENTITY_TYPE, 'fields', Field::ASSIGNED_USERS, 'disabled']);
    }

    private function canBatchScope(string $scope): bool
    {
        if ($this->hasCustomCalendarQuery($scope)) {
            return false;
        }

        if ($scope === Meeting::ENTITY_TYPE || $scope === Call::ENTITY_TYPE) {
            return true;
        }

        if ($scope === Task::ENTITY_TYPE) {
            return !$this->isTaskAssignedUsersEnabled();
        }

        return false;
    }

    /**
     * @param string[] $userIdList
     */
    private function getBatchCalendarQuery(
        string $scope,
        array $userIdList,
        string $from,
        string $to,
        bool $skipAcl
    ): ?Select {
        if ($this->hasCustomCalendarQuery($scope)) {
            return null;
        }

        if ($scope === Meeting::ENTITY_TYPE) {
            return $this->buildCalendarMeetingQuery($userIdList, $from, $to, $skipAcl, true);
        }

        if ($scope === Call::ENTITY_TYPE) {
            return $this->buildCalendarCallQuery($userIdList, $from, $to, $skipAcl, true);
        }

        if ($scope === Task::ENTITY_TYPE && !$this->isTaskAssignedUsersEnabled()) {
            return $this->buildCalendarTaskQuery($userIdList, $from, $to, $skipAcl, true);
        }

        return null;
    }

    /**
     * @param string[] $userIdList
     * @return array<string, Event[]>
     */
    private function fetchEventsForUserIdList(array $userIdList, FetchParams $fetchParams): array
    {
        $uniqueUserIdList = array_values(array_unique(
            array_map(static fn ($id): string => (string) $id, $userIdList)
        ));

        if ($uniqueUserIdList === []) {
            return [];
        }

        /** @var array<string, Event[]> $eventsByUserId */
        $eventsByUserId = [];

        foreach ($uniqueUserIdList as $userId) {
            $eventsByUserId[$userId] = [];
        }

        $allowedScopeList = $this->resolveAllowedScopeList($fetchParams->getScopeList());

        if ($allowedScopeList === []) {
            return $eventsByUserId;
        }

        $batchScopeList = [];
        $fallbackScopeList = [];

        foreach ($allowedScopeList as $scope) {
            if ($this->canBatchScope($scope)) {
                $batchScopeList[] = $scope;

                continue;
            }

            $fallbackScopeList[] = $scope;
        }

        $from = $fetchParams->getFrom()->toString();
        $to = $fetchParams->getTo()->toString();
        $skipAcl = $fetchParams->skipAcl();

        if ($batchScopeList !== []) {
            foreach (array_chunk($uniqueUserIdList, self::USER_ID_CHUNK_SIZE) as $chunk) {
                $queryList = [];

                foreach ($batchScopeList as $scope) {
                    $query = $this->getBatchCalendarQuery($scope, $chunk, $from, $to, $skipAcl);

                    if ($query !== null) {
                        $queryList[] = $query;
                    }
                }

                if ($queryList === []) {
                    continue;
                }

                $rowList = $this->executeUnionQueries($queryList);

                foreach ($rowList as $row) {
                    $calendarUserId = isset($row[self::CALENDAR_USER_ID_ALIAS]) ?
                        (string) $row[self::CALENDAR_USER_ID_ALIAS] : null;

                    unset($row[self::CALENDAR_USER_ID_ALIAS]);

                    if ($calendarUserId === null || !array_key_exists($calendarUserId, $eventsByUserId)) {
                        continue;
                    }

                    $eventsByUserId[$calendarUserId][] = $this->createEventFromRow($row);
                }
            }
        }

        if ($fallbackScopeList !== []) {
            foreach ($uniqueUserIdList as $userId) {
                $queryList = [];

                foreach ($fallbackScopeList as $scope) {
                    $queryList[] = $this->getCalendarQuery($scope, $userId, $from, $to, $skipAcl);
                }

                $rowList = $this->executeUnionQueries($queryList);

                foreach ($rowList as $row) {
                    $eventsByUserId[$userId][] = $this->createEventFromRow($row);
                }
            }
        }

        return $eventsByUserId;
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

    private function getCalendarQuery(
        string $scope,
        string $userId,
        string $from,
        string $to,
        bool $skipAcl = false
    ): Select {

        if ($this->hasCustomCalendarQuery($scope)) {
            // For backward compatibility.
            $service = $this->customCalendarQueryServiceCache[$scope];

            if (method_exists($service, 'getCalenderQuery')) {
                return $service->getCalenderQuery($userId, $from, $to, $skipAcl);
            }
        }

        if ($scope === Meeting::ENTITY_TYPE) {
            return $this->getCalendarMeetingQuery($userId, $from, $to, $skipAcl);
        }

        if ($scope === Call::ENTITY_TYPE) {
            return $this->getCalendarCallQuery($userId, $from, $to, $skipAcl);
        }

        if ($scope === Task::ENTITY_TYPE) {
            return $this->getCalendarTaskQuery($userId, $from, $to, $skipAcl);
        }

        return $this->getCalenderBaseQuery($scope, $userId, $from, $to, $skipAcl);
    }

    protected function getCalenderBaseQuery(
        string $scope,
        string $userId,
        string $from,
        string $to,
        bool $skipAcl = false
    ): Select {

        $builder = $this->selectBuilderFactory
            ->create()
            ->from($scope);

        if (!$skipAcl) {
            $builder->withStrictAccessControl();
        }

        $seed = $this->entityManager->getNewEntity($scope);

        if ($seed->getAttributeType('dateStart') === AttributeType::DATE) {
            $dateStartSelect = ['null', 'dateStart'];
            $dateEndSelect = ['null', 'dateEnd'];
            $dateStartDateSelect = ['dateStart', 'dateStartDate'];
            $dateEndDateSelect = ['dateEnd', 'dateEndDate'];

        } else {
            $dateStartSelect = ['dateStart', 'dateStart'];
            $dateEndSelect = ['dateEnd', 'dateEnd'];
            $dateStartDateSelect = ($seed->hasAttribute('dateStartDate') ?
                ['dateStartDate', 'dateStartDate'] : ['null', 'dateStartDate']);
            $dateEndDateSelect = ($seed->hasAttribute('dateEndDate') ?
                ['dateEndDate', 'dateEndDate'] : ['null', 'dateEndDate']);
        }

        $select = [
            ['"' . $scope . '"', 'scope'],
            'id',
            'name',
            $dateStartSelect,
            $dateEndSelect,
            ($seed->hasAttribute('status') ? ['status', 'status'] : ['null', 'status']),
            $dateStartDateSelect,
            $dateEndDateSelect,
            ($seed->hasAttribute('parentType') ? ['parentType', 'parentType'] : ['null', 'parentType']),
            ($seed->hasAttribute('parentId') ? ['parentId', 'parentId'] : ['null', 'parentId']),
            Field::CREATED_AT,
        ];

        $additionalAttributeList = $this->metadata->get(['app', 'calendar', 'additionalAttributeList']) ?? [];

        foreach ($additionalAttributeList as $attribute) {
            $select[] = $seed->hasAttribute($attribute) ?
                [$attribute, $attribute] :
                ['null', $attribute];
        }

        $hasAssignedUsers = $seed->hasRelation(Field::ASSIGNED_USERS);

        try {
            $queryBuilder = $builder->buildQueryBuilder();
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }

        $orBuilder = OrGroup::createBuilder();

        if ($hasAssignedUsers) {
            $orBuilder->add(
                $this->relationQueryHelper->prepareAssignedUsersWhere($scope, $userId)
            );
        } else {
            $orBuilder->add(
                Cond::equal(Expr::column('assignedUserId'), $userId)
            );
        }

        // @todo Introduce a metadata scopes parameter 'usersLink'. Populate in an upgrade script.
        $usersLink = 'users';

        $usersRelation = $this->entityManager
            ->getDefs()
            ->getEntity($scope)
            ->tryGetRelation($usersLink);

        if (
            $usersRelation &&
            $usersRelation->getType() === RelationType::MANY_MANY &&
            $usersRelation->getForeignEntityType() === User::ENTITY_TYPE
        ) {
            $whereItem = $this->relationQueryHelper->prepareLinkWhereMany($scope, $usersLink, $userId);

            $orBuilder->add($whereItem);
        }

        $queryBuilder
            ->select($select)
            ->where($orBuilder->build())
            ->where([
                [
                    'OR' => [
                        [
                            'dateEnd' => null,
                            'dateStart>=' => $from,
                            'dateStart<' => $to,
                        ],
                        [
                            'dateStart>=' => $from,
                            'dateStart<' => $to,
                        ],
                        [
                            'dateEnd>=' => $from,
                            'dateEnd<' => $to,
                        ],
                        [
                            'dateStart<=' => $from,
                            'dateEnd>=' => $to,
                        ],
                        [
                            'dateEndDate!=' => null,
                            'dateEndDate>=' => $from,
                            'dateEndDate<' => $to,
                        ],
                    ],
                ],
            ]);

        return $queryBuilder->build();
    }

    protected function getCalendarMeetingQuery(string $userId, string $from, string $to, bool $skipAcl): Select
    {
        return $this->buildCalendarMeetingQuery($userId, $from, $to, $skipAcl, false);
    }

    /**
     * @param string|string[] $userId
     */
    private function buildCalendarMeetingQuery(
        string|array $userId,
        string $from,
        string $to,
        bool $skipAcl,
        bool $includeCalendarUserId
    ): Select {
        $builder = $this->selectBuilderFactory
            ->create()
            ->from(Meeting::ENTITY_TYPE);

        if (!$skipAcl) {
            $builder->withStrictAccessControl();
        }

        $select = [
            ['"Meeting"', 'scope'],
            'id',
            'name',
            ['dateStart', 'dateStart'],
            ['dateEnd', 'dateEnd'],
            'status',
            ['dateStartDate', 'dateStartDate'],
            ['dateEndDate', 'dateEndDate'],
            'parentType',
            'parentId',
            Field::CREATED_AT,
        ];

        $seed = $this->entityManager->getNewEntity(Meeting::ENTITY_TYPE);

        $additionalAttributeList = $this->metadata->get(
            ['app', 'calendar', 'additionalAttributeList']
        ) ?? [];

        foreach ($additionalAttributeList as $attribute) {
            $select[] = $seed->hasAttribute($attribute) ?
                [$attribute, $attribute] :
                ['null', $attribute];
        }

        if ($includeCalendarUserId) {
            $select[] = ['usersMiddle.userId', self::CALENDAR_USER_ID_ALIAS];
        }

        try {
            return $builder
                ->buildQueryBuilder()
                ->select($select)
                ->leftJoin('users')
                ->where([
                    'usersMiddle.userId' => $userId,
                    'usersMiddle.status!=' => Meeting::ATTENDEE_STATUS_DECLINED,
                    'OR' => [
                        [
                            'dateStart>=' => $from,
                            'dateStart<' => $to,
                        ],
                        [
                            'dateEnd>=' => $from,
                            'dateEnd<' => $to,
                        ],
                        [
                            'dateStart<=' => $from,
                            'dateEnd>=' => $to,
                        ],
                    ],
                ])
                ->build();
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }
    }

    protected function getCalendarCallQuery(string $userId, string $from, string $to, bool $skipAcl): Select
    {
        return $this->buildCalendarCallQuery($userId, $from, $to, $skipAcl, false);
    }

    /**
     * @param string|string[] $userId
     */
    private function buildCalendarCallQuery(
        string|array $userId,
        string $from,
        string $to,
        bool $skipAcl,
        bool $includeCalendarUserId
    ): Select {
        $builder = $this->selectBuilderFactory
            ->create()
            ->from(Call::ENTITY_TYPE);

        if (!$skipAcl) {
            $builder->withStrictAccessControl();
        }

        $select = [
            ['"Call"', 'scope'],
            'id',
            'name',
            ['dateStart', 'dateStart'],
            ['dateEnd', 'dateEnd'],
            'status',
            ['null', 'dateStartDate'],
            ['null', 'dateEndDate'],
            'parentType',
            'parentId',
            Field::CREATED_AT,
        ];

        $seed = $this->entityManager->getNewEntity(Call::ENTITY_TYPE);

        $additionalAttributeList = $this->metadata->get(
            ['app', 'calendar', 'additionalAttributeList']
        ) ?? [];

        foreach ($additionalAttributeList as $attribute) {
            $select[] = $seed->hasAttribute($attribute) ?
                [$attribute, $attribute] :
                ['null', $attribute];
        }

        if ($includeCalendarUserId) {
            $select[] = ['usersMiddle.userId', self::CALENDAR_USER_ID_ALIAS];
        }

        try {
            return $builder
                ->buildQueryBuilder()
                ->select($select)
                ->leftJoin('users')
                ->where([
                    'usersMiddle.userId' => $userId,
                    'usersMiddle.status!=' => Meeting::ATTENDEE_STATUS_DECLINED,
                    'OR' => [
                        [
                            'dateStart>=' => $from,
                            'dateStart<' => $to,
                        ],
                        [
                            'dateEnd>=' => $from,
                            'dateEnd<' => $to,
                        ],
                        [
                            'dateStart<=' => $from,
                            'dateEnd>=' => $to,
                        ],
                    ],
                ])
                ->build();
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }
    }

    protected function getCalendarTaskQuery(string $userId, string $from, string $to, bool $skipAcl): Select
    {
        return $this->buildCalendarTaskQuery($userId, $from, $to, $skipAcl, false);
    }

    /**
     * @param string|string[] $userId
     */
    private function buildCalendarTaskQuery(
        string|array $userId,
        string $from,
        string $to,
        bool $skipAcl,
        bool $includeCalendarUserId
    ): Select {
        $builder = $this->selectBuilderFactory
            ->create()
            ->from(Task::ENTITY_TYPE);

        if (!$skipAcl) {
            $builder->withStrictAccessControl();
        }

        $select = [
            ['"Task"', 'scope'],
            'id',
            'name',
            ['dateStart', 'dateStart'],
            ['dateEnd', 'dateEnd'],
            'status',
            ['dateStartDate', 'dateStartDate'],
            ['dateEndDate', 'dateEndDate'],
            'parentType',
            'parentId',
            Field::CREATED_AT,
        ];

        $seed = $this->entityManager->getNewEntity(Task::ENTITY_TYPE);

        $additionalAttributeList = $this->metadata->get(
            ['app', 'calendar', 'additionalAttributeList']
        ) ?? [];

        foreach ($additionalAttributeList as $attribute) {
            $select[] = $seed->hasAttribute($attribute) ?
                [$attribute, $attribute] :
                ['null', $attribute];
        }

        if ($includeCalendarUserId) {
            $select[] = ['assignedUserId', self::CALENDAR_USER_ID_ALIAS];
        }

        try {
            $queryBuilder = $builder
                ->buildQueryBuilder()
                ->select($select)
                ->where([
                    'OR' => [
                        [
                            'dateEnd' => null,
                            'dateStart>=' => $from,
                            'dateStart<' => $to,
                        ],
                        [
                            'dateEnd>=' => $from,
                            'dateEnd<' => $to,
                        ],
                        [
                            'dateEndDate!=' => null,
                            'dateEndDate>=' => $from,
                            'dateEndDate<' => $to,
                        ],
                    ],
                ]);
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }

        if (is_array($userId)) {
            $queryBuilder->where([
                'assignedUserId' => $userId,
            ]);
        } elseif ($this->isTaskAssignedUsersEnabled()) {
            $queryBuilder->where(
                $this->relationQueryHelper->prepareAssignedUsersWhere(Task::ENTITY_TYPE, $userId)
            );
        } else {
            $queryBuilder->where([
                'assignedUserId' => $userId,
            ]);
        }

        return $queryBuilder->build();
    }

    /**
     * @param string[] $userIdList
     * @return array<string,Item[]>
     */
    public function fetchTimelineForUsers(array $userIdList, FetchParams $fetchParams): array
    {
        if ($userIdList === []) {
            return [];
        }

        $scopeList = $fetchParams->getScopeList();

        $brScopeList = $this->getBusyRangesEntityList();

        if ($scopeList) {
            foreach ($scopeList as $s) {
                if (!in_array($s, $brScopeList)) {
                    $brScopeList[] = $s;
                }
            }
        }

        $itemFetchParams = $fetchParams
            ->withIsAgenda()
            ->withWorkingTimeRangesInverted();

        $userMap = $this->fetchUsersByIdList($userIdList);

        /** @var array<int, array{string, User}> $permittedUserList */
        $permittedUserList = [];
        /** @var string[] $permittedUserIdList */
        $permittedUserIdList = [];
        /** @var array<string, bool> $checkedUserAccessMap */
        $checkedUserAccessMap = [];

        foreach ($userIdList as $userId) {
            $userId = (string) $userId;
            $user = $userMap[$userId] ?? null;

            if (!$user) {
                $e = new NotFound("User $userId not found.");

                throw new RuntimeException($e->getMessage(), (int) $e->getCode(), $e);
            }

            if (array_key_exists($userId, $checkedUserAccessMap)) {
                continue;
            }

            try {
                $this->accessCheck($user);
                $checkedUserAccessMap[$userId] = true;
            } catch (Forbidden) {
                $checkedUserAccessMap[$userId] = false;

                continue;
            }

            $permittedUserList[] = [$userId, $user];
            $permittedUserIdList[] = $userId;
        }

        if ($permittedUserList === []) {
            return [];
        }

        try {
            $eventsByUserId = $this->fetchEventsForUserIdList($permittedUserIdList, $itemFetchParams);
            $busyEventsByUserId = $this->fetchEventsForUserIdList(
                $permittedUserIdList,
                $fetchParams
                    ->withScopeList($brScopeList)
                    ->withSkipAcl()
            );
        } catch (Exception $e) {
            throw new RuntimeException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $resultData = [];

        foreach ($permittedUserList as [$userId, $user]) {
            try {
                $userEventList = $eventsByUserId[$userId] ?? [];
                $workingRangeItemList = $this->fetchWorkingRangeListForUser($user, $itemFetchParams);
                $busyRangeList = $this->buildBusyRangesFromEvents(
                    $busyEventsByUserId[$userId] ?? [],
                    $userEventList
                );
            } catch (Exception $e) {
                if ($e instanceof Forbidden) {
                    continue;
                }

                throw new RuntimeException($e->getMessage(), (int) $e->getCode(), $e);
            }

            $resultData[$userId] = array_merge($userEventList, $workingRangeItemList, $busyRangeList);
        }

        return $resultData;
    }

    /**
     * @param string[] $teamIdList
     * @return Item[]
     * @throws Forbidden
     * @throws NotFound
     */
    public function fetchForTeams(array $teamIdList, FetchParams $fetchParams): array
    {
        if ($this->acl->getPermissionLevel(Acl\Permission::USER_CALENDAR) === Table::LEVEL_NO) {
            throw new Forbidden("User Calendar Permission not allowing to view calendars of other users.");
        }

        if ($this->acl->getPermissionLevel(Acl\Permission::USER_CALENDAR) === Table::LEVEL_TEAM) {
            $userTeamIdList = $this->user->getLinkMultipleIdList(Field::TEAMS);

            foreach ($teamIdList as $teamId) {
                if (!in_array($teamId, $userTeamIdList)) {
                    throw new Forbidden("User Calendar Permission not allowing to view calendars of other teams.");
                }
            }
        }

        $userIdList = [];

        $users = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->where(['isActive' => true])
            ->where(
                $this->relationQueryHelper->prepareLinkWhereMany(User::ENTITY_TYPE, 'teams', $teamIdList)
            )
            ->find();

        $userNames = [];

        foreach ($users as $user) {
            $this->accessCheck($user);

            $userId = (string) $user->getId();
            $userIdList[] = $userId;
            $userNames[$userId] = $user->getName();
        }

        $eventsByUserId = $userIdList !== [] ?
            $this->fetchEventsForUserIdList($userIdList, $fetchParams) : [];

        /** @var Event[] $eventList */
        $eventList = [];
        /** @var array<string, int> $eventIndexMap */
        $eventIndexMap = [];

        foreach ($userIdList as $userId) {
            foreach ($eventsByUserId[$userId] ?? [] as $event) {
                $key = $event->getEntityType() . "\0" . $event->getId();

                if (isset($eventIndexMap[$key])) {
                    $index = $eventIndexMap[$key];
                    $eventList[$index] = $eventList[$index]->withUserIdAdded($userId);

                    continue;
                }

                $eventIndexMap[$key] = count($eventList);
                $eventList[] = $event->withUserIdAdded($userId);
            }
        }

        foreach ($eventList as $i => $event) {
            $eventUserNames = [];

            foreach ($event->getUserIdList() as $userId) {
                $name = $userNames[$userId] ?? null;

                if ($name !== null) {
                    $eventUserNames[$userId] = $name;
                }
            }

            $eventList[$i] = $event->withUserNameMap($eventUserNames);
        }

        return array_merge(
            $eventList,
            $this->fetchWorkingRangeListForTeams($teamIdList, $fetchParams)
        );
    }

    /**
     * @param string[] $teamIdList
     * @param FetchParams $fetchParams
     * @return NonWorkingRange[]
     */
    private function fetchWorkingRangeListForTeams(array $teamIdList, FetchParams $fetchParams): array
    {
        $teamList = iterator_to_array(
            $this->entityManager
                ->getRDBRepositoryByClass(Team::class)
                ->where([Attribute::ID => $teamIdList])
                ->find()
        );

        if (!count($teamList)) {
            return [];
        }

        $workingTimeCalendarIdList = [];

        foreach ($teamList as $team) {
            $workingTimeCalendarLink = $team->getWorkingTimeCalendar();

            $workingTimeCalendarId = $workingTimeCalendarLink ? $workingTimeCalendarLink->getId() : null;

            if ($workingTimeCalendarId) {
                $workingTimeCalendarIdList[] = $workingTimeCalendarId;
            }
        }

        if (
            count($workingTimeCalendarIdList) !== count($teamList) ||
            count(array_unique($workingTimeCalendarIdList)) !== 1
        ) {
            return [];
        }

        $workingCalendar = $this->workingCalendarFactory->createForTeam($teamList[0]);

        if (!$workingCalendar->isAvailable()) {
            return [];
        }

        /** @var NonWorkingRange[] */
        return $this->getWorkingRangeList($workingCalendar, $fetchParams);
    }

    /**
     * Fetch for users.
     *
     * @param string[] $userIdList
     * @return Item[]
     */
    public function fetchForUsers(array $userIdList, FetchParams $fetchParams): array
    {
        if ($userIdList === []) {
            return [];
        }

        $userMap = $this->fetchUsersByIdList($userIdList);

        /** @var string[] $permittedUserIdList */
        $permittedUserIdList = [];
        /** @var array<string, bool> $checkedUserAccessMap */
        $checkedUserAccessMap = [];

        foreach ($userIdList as $userId) {
            $userId = (string) $userId;
            $user = $userMap[$userId] ?? null;

            if (!$user) {
                $e = new NotFound();

                throw new RuntimeException($e->getMessage(), (int) $e->getCode(), $e);
            }

            if (!array_key_exists($userId, $checkedUserAccessMap)) {
                try {
                    $this->accessCheck($user);
                    $checkedUserAccessMap[$userId] = true;
                } catch (Forbidden) {
                    $checkedUserAccessMap[$userId] = false;
                }
            }

            if (!$checkedUserAccessMap[$userId]) {
                continue;
            }

            $permittedUserIdList[] = $userId;
        }

        if ($permittedUserIdList === []) {
            return [];
        }

        try {
            $eventsByUserId = $this->fetchEventsForUserIdList($permittedUserIdList, $fetchParams);
        } catch (Exception $e) {
            throw new RuntimeException($e->getMessage(), (int) $e->getCode(), $e);
        }

        $itemList = [];

        foreach ($permittedUserIdList as $userId) {
            foreach ($eventsByUserId[$userId] ?? [] as $event) {
                $itemList[] = $event->withAttribute('userId', $userId);
            }
        }

        return $itemList;
    }

    /**
     * @internal Use FreeBusy/Service instead.
     *
     * @return BusyRange[]
     * @throws Forbidden
     */
    public function fetchBusyRanges(User $user, FetchBusyParams $params, FetchParams $fetchParams): array
    {
        $fetchParams = $fetchParams
            ->withFrom($params->from)
            ->withTo($params->to)
            ->withWorkingTimeRanges(false)
            ->withWorkingTimeRangesInverted(false);

        if ($fetchParams->getScopeList() === null) {
            $fetchParams = $fetchParams->withScopeList($this->getBusyRangesEntityList());
        }

        $eventList = $this->fetchInternal($user, $fetchParams->withSkipAcl(), !$params->accessCheck);

        return $this->buildBusyRangesFromEvents($eventList, $params->ignoreEventList);
    }

    /**
     * @param Item[] $eventList
     * @param Event[] $ignoreEventList
     * @return BusyRange[]
     */
    private function buildBusyRangesFromEvents(array $eventList, array $ignoreEventList = []): array
    {
        $rangeList = [];
        /** @var array<string, true> $ignoreIdMap */
        $ignoreIdMap = [];

        foreach ($ignoreEventList as $event) {
            $id = $event->getId();

            if ($id !== null && $id !== '') {
                $ignoreIdMap[$id] = true;
            }
        }

        foreach ($eventList as $event) {
            if (!$event instanceof Event) {
                continue;
            }

            $start = $event->getStart();
            $end = $event->getEnd();
            $status = $event->getAttribute('status');
            $id = $event->getId();

            if (!$start || !$end) {
                continue;
            }

            if (in_array($status, $this->getEntityTypeCanceledStatusList($event->getEntityType()))) {
                continue;
            }

            if (isset($ignoreIdMap[$id])) {
                continue;
            }

            try {
                foreach ($rangeList as $range) {
                    if (
                        $start->toTimestamp() < $range->start->toTimestamp() &&
                        $end->toTimestamp() > $range->end->toTimestamp()
                    ) {
                        $range->dateStart = $start->toString();
                        $range->start = $start;
                        $range->dateEnd = $end->toString();
                        $range->end = $end;

                        continue 2;
                    }

                    if (
                        $start->toTimestamp() < $range->start->toTimestamp() &&
                        $end->toTimestamp() > $range->start->toTimestamp()
                    ) {
                        $range->dateStart = $start->toString();
                        $range->start = $start;

                        if ($end->toTimestamp() > $range->end->toTimestamp()) {
                            $range->dateEnd = $end->toString();
                            $range->end = $end;
                        }

                        continue 2;
                    }

                    if (
                        $start->toTimestamp() < $range->end->toTimestamp() &&
                        $end->toTimestamp() > $range->end->toTimestamp()
                    ) {
                        $range->dateEnd = $end->toString();
                        $range->end = $end;

                        if ($start->toTimestamp() < $range->start->toTimestamp()) {
                            $range->dateStart = $start->toString();
                            $range->start = $start;
                        }

                        continue 2;
                    }
                }

                $busyItem = (object) [
                    'dateStart' => $start->toString(),
                    'dateEnd' => $end->toString(),
                    'start' => $start,
                    'end' => $end,
                ];

                $rangeList[] = $busyItem;
            } catch (Exception) {}
        }

        return array_map(
            function ($item) {
                return new BusyRange(
                    DateTimeField::fromString($item->dateStart),
                    DateTimeField::fromString($item->dateEnd)
                );
            },
            $rangeList
        );
    }

    /**
     * @return string[]
     */
    private function getEntityTypeCanceledStatusList(string $entityType): array
    {
        $this->entityTypeCanceledStatusListCacheMap[$entityType] ??=
            $this->metadata->get(['scopes', $entityType, 'canceledStatusList']) ?? [];

        return $this->entityTypeCanceledStatusListCacheMap[$entityType];
    }

    /**
     * @return array<int, WorkingRange|NonWorkingRange>
     */
    private function getWorkingRangeList(WorkingCalendar $calendar, FetchParams $fetchParams): array
    {
        $from = $fetchParams->getFrom();
        $to = $fetchParams->getTo();

        $timezone = !$fetchParams->isAgenda() ?
            $this->getCurrentUserTimezone() : null;

        $extractor = new Extractor();

        $itemList = $fetchParams->workingTimeRangesInverted() ?
            (
            $fetchParams->isAgenda() ?
                $extractor->extractInversion($calendar, $from, $to) :
                $extractor->extractAllDayInversion($calendar, $from, $to, $timezone)
            ) :
            (
            $fetchParams->isAgenda() ?
                $extractor->extract($calendar, $from, $to) :
                $extractor->extractAllDay($calendar, $from, $to, $timezone)
            );

        $list = [];

        foreach ($itemList as $item) {
            if ($fetchParams->workingTimeRangesInverted()) {
                $list[] = new NonWorkingRange($item[0], $item[1]);

                continue;
            }

            $list[] = new WorkingRange($item[0], $item[1]);
        }

        return $list;
    }

    /**
     * @param string[] $userIdList
     * @return array<string, (BusyRange|NonWorkingRange)[]>
     * @throws Forbidden
     * @throws Error
     */
    public function fetchBusyRangesForUsers(
        array $userIdList,
        DateTimeField $from,
        DateTimeField $to,
        ?string $entityType = null,
        ?string $ignoreId = null
    ): array {
        if ($this->user->isPortal()) {
            throw new Forbidden();
        }

        $scopeList = $this->getBusyRangesEntityList();

        if ($entityType) {
            if (
                !$this->metadata->get(['scopes', $entityType, 'calendar']) ||
                !$this->acl->check($entityType)
            ) {
                throw new Forbidden();
            }

            if (!in_array($entityType, $scopeList)) {
                $scopeList[] = $entityType;
            }
        }

        $hasCalendarAccess = $this->acl->check('Calendar');

        if (!$hasCalendarAccess) {
            foreach ($scopeList as $scope) {
                if (
                    $this->metadata->get(['scopes', $scope, 'calendar']) &&
                    $this->acl->check($scope)
                ) {
                    $hasCalendarAccess = true;

                    break;
                }
            }
        }

        if (!$hasCalendarAccess) {
            throw new Forbidden();
        }

        $toReturn = true;

        try {
            $diff = $to->toDateTime()->diff($from->toDateTime(), true);

            if ($diff->days > $this->config->get('busyRangesMaxRange', self::BUSY_RANGES_MAX_RANGE_DAYS)) {
                $toReturn = false;
            }
        } catch (Exception) {
            throw new Error("BusyRanges: Bad date range.");
        }

        $ignoreList = [];

        if ($entityType && $ignoreId) {
            $ignoreList[] = new Event(
                DateTimeField::createNow(),
                DateTimeField::createNow(),
                $entityType,
                ['id' => $ignoreId]
            );
        }

        if ($userIdList === []) {
            return [];
        }

        $result = [];

        $fetchParams = FetchParams
            ::create($from, $to)
            ->withScopeList($scopeList);

        $workingRangeFetchParams = $fetchParams
            ->withWorkingTimeRangesInverted()
            ->withIsAgenda();

        $userMap = $this->fetchUsersByIdList($userIdList);

        /** @var array<int, array{string, User}> $permittedUserList */
        $permittedUserList = [];
        /** @var string[] $permittedUserIdList */
        $permittedUserIdList = [];
        /** @var array<string, bool> $checkedUserAccessMap */
        $checkedUserAccessMap = [];

        foreach ($userIdList as $userId) {
            $userId = (string) $userId;
            $user = $userMap[$userId] ?? null;

            if (!$user) {
                continue;
            }

            if (array_key_exists($userId, $checkedUserAccessMap)) {
                continue;
            }

            try {
                $this->accessCheck($user);
                $checkedUserAccessMap[$userId] = true;
            } catch (Forbidden) {
                $checkedUserAccessMap[$userId] = false;

                continue;
            }

            $permittedUserList[] = [$userId, $user];
            $permittedUserIdList[] = $userId;
        }

        if ($permittedUserList === []) {
            return [];
        }

        $busyEventsByUserId = [];

        if ($toReturn) {
            try {
                $busyEventsByUserId = $this->fetchEventsForUserIdList(
                    $permittedUserIdList,
                    $fetchParams->withSkipAcl()
                );
            } catch (Exception $e) {
                throw new RuntimeException($e->getMessage(), (int) $e->getCode(), $e);
            }
        }

        foreach ($permittedUserList as [$userId, $user]) {
            $workingCalendar = $this->workingCalendarFactory->createForUser($user);

            /** @var NonWorkingRange[] $workingRangeItemList */
            $workingRangeItemList = $workingCalendar->isAvailable() ?
                $this->getWorkingRangeList($workingCalendar, $workingRangeFetchParams) :
                [];

            $busyRangeList = $toReturn ?
                $this->buildBusyRangesFromEvents($busyEventsByUserId[$userId] ?? [], $ignoreList) : [];

            $result[$userId] = array_merge($busyRangeList, $workingRangeItemList);
        }

        return $result;
    }

    private function getCurrentUserTimezone(): DateTimeZone
    {
        try {
            return new DateTimeZone($this->getCurrentUserTimezoneString());
        } catch (Exception $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @todo Move to a separate class.
     */
    private function getCurrentUserTimezoneString(): string
    {
        $userId = $this->user->getId();

        if (array_key_exists($userId, $this->userTimezoneStringCache)) {
            return $this->userTimezoneStringCache[$userId];
        }

        $preferences = $this->entityManager
            ->getRepositoryByClass(Preferences::class)
            ->getById($userId);

        $timezone = ($preferences && $preferences->getTimeZone()) ?
            $preferences->getTimeZone() :
            $this->applicationConfig->getTimeZone();

        $this->userTimezoneStringCache[$userId] = $timezone;

        return $timezone;
    }

    /**
     * @return string[]
     */
    private function getBusyRangesEntityList(): array
    {
        return $this->config->get('busyRangesEntityList') ?? [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE];
    }
}
