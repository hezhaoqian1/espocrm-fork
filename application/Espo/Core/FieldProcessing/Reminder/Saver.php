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

namespace Espo\Core\FieldProcessing\Reminder;

use Espo\Core\Field\DateTime;
use Espo\Core\Name\Field;
use Espo\Core\Utils\DateTime\Clock;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\Entity;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\FieldProcessing\Saver as SaverInterface;
use Espo\Core\FieldProcessing\Saver\Params;
use Espo\Core\ORM\EntityManager;
use InvalidArgumentException;
use stdClass;

/**
 * @internal This class should not be removed as it's used by custom entities.
 *
 * @implements SaverInterface<CoreEntity>
 */
class Saver implements SaverInterface
{
    /** Maximum signed 32-bit INT value accepted by MariaDB strict mode and PostgreSQL INTEGER. */
    public const int MAX_SECONDS = 2147483647;

    protected string $dateAttribute = 'dateStart';

    public function __construct(
        private EntityManager $entityManager,
        private RecordIdGenerator $idGenerator,
        private User $user,
        private Metadata $metadata,
        private Clock $clock,
    ) {}

    public function process(Entity $entity, Params $params): void
    {
        $entityType = $entity->getEntityType();

        if (!$this->hasRemindersField($entityType)) {
            return;
        }

        $dateAttribute = $this->getDateAttribute($entityType);

        if ($this->toRemove($entity)) {
            if (!$entity->isNew()) {
                $this->deleteAll($entity);
            }

            return;
        }

        if ($this->isIgnoredStatus($entity)) {
            if (!$entity->isNew() && $this->toProcess($entity, $dateAttribute)) {
                $this->deleteAll($entity);
            }

            return;
        }

        if (!$this->toProcess($entity, $dateAttribute)) {
            return;
        }

        $typeList = $this->getTypeList();

        $onlyRemindersFieldChanged = $this->onlyRemindersFieldChanged($entity, $dateAttribute);

        if ($onlyRemindersFieldChanged) {
            $userIdList = $this->getUserIdList($entity, $params);

            if (!in_array($this->user->getId(), $userIdList, true)) {
                return;
            }

            if (!$entity->isNew()) {
                $this->deleteAllForUser($entity);
            }

            $startString = $this->getStartString($entity, $dateAttribute);

            if (!$startString) {
                return;
            }

            $start = DateTime::fromString($startString);
            $reminderList = $this->getReminderList($entity, $typeList);

            $this->createReminders($reminderList, $entity, $this->user->getId(), $start);

            return;
        }

        $startString = $this->getStartString($entity, $dateAttribute);

        /** @var list<string> $userIdList */
        $userIdList = [];

        foreach ($this->getUserIdList($entity, $params) as $rawId) {
            /** @var mixed $rawId */
            if (is_string($rawId) && $rawId !== '' && !in_array($rawId, $userIdList, true)) {
                $userIdList[] = $rawId;
            }
        }

        $canPreserveExisting =
            !$entity->isNew() &&
            !$this->toReCreate($entity) &&
            !$this->hadEmptyPreviousDate($entity, $dateAttribute);

        $existingReminderMap = $canPreserveExisting ?
            $this->getExistingReminderDataMap($entity, $typeList) :
            [];

        $previousUserIdMap = $canPreserveExisting ?
            $this->getPreviousUserIdMap($entity, $existingReminderMap, $params) :
            [];

        $isDateChanged = $entity->isAttributeChanged($dateAttribute);
        $isRemindersExplicitlyWritten =
            $entity->has('reminders') &&
            $entity->isAttributeWritten('reminders');
        $isRemindersExplicitlyChanged =
            $isRemindersExplicitlyWritten ||
            ($entity->has('reminders') && ($entity->isNew() || $entity->isAttributeChanged('reminders')));

        if ($canPreserveExisting && !$isDateChanged) {
            if (!$startString || $userIdList === []) {
                $this->deleteAll($entity);

                return;
            }

            $this->deleteAllExceptUsers($entity, $userIdList);

            $start = DateTime::fromString($startString);

            foreach ($userIdList as $userId) {
                $isExistingUser = isset($previousUserIdMap[$userId]);
                $shouldOverwriteCurrentUser = $isExistingUser
                    ? ($entity->has('reminders') && $entity->isAttributeChanged('reminders'))
                    : $isRemindersExplicitlyChanged;

                if ($userId === $this->user->getId() && $shouldOverwriteCurrentUser) {
                    $this->deleteAllForUser($entity);
                    $this->createReminders($this->getReminderList($entity, $typeList), $entity, $userId, $start);

                    continue;
                }

                if ($isExistingUser) {
                    continue;
                }

                $reminderList = $this->getPreferencesReminderList($typeList, $userId, $entityType);
                $this->createReminders($reminderList, $entity, $userId, $start);
            }

            return;
        }

        if (!$entity->isNew()) {
            $this->deleteAll($entity);
        }

        if (!$startString || $userIdList === []) {
            return;
        }

        $start = DateTime::fromString($startString);

        foreach ($userIdList as $userId) {
            $isExistingUser = $canPreserveExisting && isset($previousUserIdMap[$userId]);
            $shouldOverwriteCurrentUser = $isExistingUser
                ? ($entity->has('reminders') && $entity->isAttributeChanged('reminders'))
                : $isRemindersExplicitlyChanged;

            if ($userId === $this->user->getId()) {
                if ($shouldOverwriteCurrentUser) {
                    $reminderList = $this->getReminderList($entity, $typeList);
                } elseif ($isExistingUser) {
                    $reminderList = $existingReminderMap[$userId] ?? [];
                } else {
                    $reminderList = $this->getPreferencesReminderList($typeList, $userId, $entityType);
                }
            } elseif ($isExistingUser) {
                $reminderList = $existingReminderMap[$userId] ?? [];
            } else {
                $reminderList = $this->getPreferencesReminderList($typeList, $userId, $entityType);
            }

            $this->createReminders($reminderList, $entity, $userId, $start);
        }
    }

    /**
     * @param string[] $typeList
     * @return array<string, array{seconds: int, type: string}[]>
     */
    private function getExistingReminderDataMap(CoreEntity $entity, array $typeList): array
    {
        $map = [];
        $seen = [];

        /** @var iterable<Reminder> $collection */
        $collection = $this->entityManager
            ->getRDBRepository(Reminder::ENTITY_TYPE)
            ->select(['userId', 'seconds', 'type'])
            ->where([
                'entityType' => $entity->getEntityType(),
                'entityId' => $entity->getId(),
            ])
            ->order('seconds')
            ->order('type')
            ->find();

        foreach ($collection as $reminder) {
            $userId = $reminder->get('userId');
            $type = $reminder->get('type');

            if (!is_string($userId) || $userId === '' || !is_string($type) || !in_array($type, $typeList, true)) {
                continue;
            }

            $rawSeconds = $reminder->get('seconds');

            if ($rawSeconds === null) {
                $seconds = 0;
            } elseif (
                (is_int($rawSeconds) && $rawSeconds >= 0) ||
                (is_string($rawSeconds) && preg_match('/^\d+$/', $rawSeconds) === 1)
            ) {
                $seconds = (int) $rawSeconds;
            } else {
                continue;
            }

            $dedupKey = $userId . "\0" . $type . "\0" . $seconds;

            if (isset($seen[$dedupKey])) {
                continue;
            }

            $seen[$dedupKey] = true;

            $map[$userId][] = [
                'seconds' => $seconds,
                'type' => $type,
            ];
        }

        return $map;
    }

    /**
     * @param array<string, array{seconds: int, type: string}[]> $existingReminderMap
     * @return array<string, true>
     */
    private function getPreviousUserIdMap(CoreEntity $entity, array $existingReminderMap, Params $params): array
    {
        $map = [];

        foreach (array_keys($existingReminderMap) as $userId) {
            $map[$userId] = true;
        }

        if ($entity->hasLinkMultipleField('users')) {
            $sourceList = $this->resolvePreviousLinkMultipleUserIdList($entity, 'users', $params);
        } elseif ($entity->hasLinkMultipleField(Field::ASSIGNED_USERS)) {
            $sourceList = $this->resolvePreviousLinkMultipleUserIdList($entity, Field::ASSIGNED_USERS, $params);
        } else {
            if (!$entity->isAttributeChanged('assignedUserId')) {
                $sourceList = $this->getUserIdList($entity, $params);
            } else {
                $fetched = $entity->getFetched('assignedUserId');
                $sourceList = is_string($fetched) && $fetched !== '' ? [$fetched] : [];
            }
        }

        foreach ($sourceList as $id) {
            if (is_string($id) && $id !== '') {
                $map[$id] = true;
            }
        }

        return $map;
    }

    /**
     * @return mixed[]
     */
    private function resolvePreviousLinkMultipleUserIdList(CoreEntity $entity, string $link, Params $params): array
    {
        $idListAttr = $link . 'Ids';

        if (!$entity->isAttributeChanged($idListAttr)) {
            return $this->getUserIdList($entity, $params);
        }

        if ($entity->has($idListAttr)) {
            $specified = $entity->get($idListAttr);

            // LinkMultipleSaver no-ops when specified ID list is non-array (e.g. null).
            if (!is_array($specified)) {
                return !$entity->isNew()
                    ? $this->fetchPersistedRelationUserIdList($entity, $link)
                    : [];
            }

            $fetched = $entity->getFetched($idListAttr);
            $previous = is_array($fetched) ? $fetched : [];

            if (!$entity->isNew()) {
                if ((bool) $params->getOption('skipLinkMultipleCreate')) {
                    // LinkMultipleSaver could not have created any new relation rows; every
                    // persisted attendee in DB is guaranteed to be pre-existing.
                    $previous = array_merge($previous, $this->fetchPersistedRelationUserIdList($entity, $link));
                } elseif ((bool) $params->getOption('skipLinkMultipleRemove')) {
                    $specifiedStringIds = $this->filterNonEmptyStringIds($specified);
                    $persisted = $this->fetchPersistedRelationUserIdList($entity, $link);
                    $guaranteedPreExisting = array_values(array_diff($persisted, $specifiedStringIds));
                    $previous = array_merge($previous, $guaranteedPreExisting);
                }
            }

            return $previous;
        }

        $fetched = $entity->getFetched($idListAttr);

        return is_array($fetched) ? $fetched : [];
    }

    private function hadEmptyPreviousDate(CoreEntity $entity, string $dateAttribute): bool
    {
        if (!$entity->hasFetched($dateAttribute)) {
            return false;
        }

        $fetchedDate = $entity->getFetched($dateAttribute);

        return $fetchedDate === null || $fetchedDate === '';
    }

    private function getDateAttribute(string $entityType): string
    {
        return $this->entityManager
            ->getDefs()
            ->getEntity($entityType)
            ->getField('reminders')
            ->getParam('dateField') ??
            $this->dateAttribute;
    }

    private function hasRemindersField(string $entityType): bool
    {
        return $this->entityManager
            ->getDefs()
            ->getEntity($entityType)
            ->hasField('reminders');
    }

    private function isNewOrChanged(CoreEntity $entity, string $dateAttribute): bool
    {
        return $entity->isNew() ||
            $this->toReCreate($entity) ||
            $entity->isAttributeChanged('assignedUserId') ||
            (
                $entity->hasLinkMultipleField(Field::ASSIGNED_USERS) &&
                $entity->isAttributeChanged(Field::ASSIGNED_USERS . 'Ids')
            ) ||
            ($entity->hasLinkMultipleField('users') && $entity->isAttributeChanged('usersIds')) ||
            $entity->isAttributeChanged($dateAttribute);
    }

    private function toProcess(CoreEntity $entity, string $dateAttribute): bool
    {
        return $this->isNewOrChanged($entity, $dateAttribute) ||
            ($entity->has('reminders') && $entity->isAttributeChanged('reminders'));
    }

    private function onlyRemindersFieldChanged(CoreEntity $entity, string $dateAttribute): bool
    {
        if ($this->isNewOrChanged($entity, $dateAttribute)) {
            return false;
        }

        return $entity->has('reminders') && $entity->isAttributeChanged('reminders');
    }

    /**
     * @return string[]
     */
    private function getTypeList(): array
    {
        return $this->entityManager
            ->getDefs()
            ->getEntity(Reminder::ENTITY_TYPE)
            ->getField('type')
            ->getParam('options') ?? [];
    }

    private function deleteAll(CoreEntity $entity): void
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->delete()
            ->from(Reminder::ENTITY_TYPE)
            ->where([
                'entityId' => $entity->getId(),
                'entityType' => $entity->getEntityType(),
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);
    }

    private function deleteAllForUser(CoreEntity $entity): void
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->delete()
            ->from(Reminder::ENTITY_TYPE)
            ->where([
                'entityId' => $entity->getId(),
                'entityType' => $entity->getEntityType(),
                'userId' => $this->user->getId(),
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);
    }

    /**
     * @param string[] $keepUserIdList
     */
    private function deleteAllExceptUsers(CoreEntity $entity, array $keepUserIdList): void
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->delete()
            ->from(Reminder::ENTITY_TYPE)
            ->where([
                'entityId' => $entity->getId(),
                'entityType' => $entity->getEntityType(),
                'OR' => [
                    ['userId!=' => $keepUserIdList],
                    ['userId' => null],
                ],
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);
    }

    /**
     * @return string[]
     */
    private function getUserIdList(CoreEntity $entity, Params $params): array
    {
        if ($entity->hasLinkMultipleField('users')) {
            return $this->resolveLinkMultipleUserIdList($entity, 'users', $params);
        }

        if ($entity->hasLinkMultipleField(Field::ASSIGNED_USERS)) {
            return $this->resolveLinkMultipleUserIdList($entity, Field::ASSIGNED_USERS, $params);
        }

        $userIdList = [];

        if ($entity->get('assignedUserId')) {
            $userIdList[] = $entity->get('assignedUserId');
        }

        return $userIdList;
    }

    /**
     * @return string[]
     */
    private function resolveLinkMultipleUserIdList(CoreEntity $entity, string $link, Params $params): array
    {
        $idListAttr = $link . 'Ids';
        $skipLinkMultipleRemove = (bool) $params->getOption('skipLinkMultipleRemove');
        $skipLinkMultipleCreate = (bool) $params->getOption('skipLinkMultipleCreate');

        if ($entity->has($idListAttr)) {
            $specified = $entity->get($idListAttr);

            // LinkMultipleSaver no-ops when specified ID list is non-array (e.g. null);
            // preserve persisted DB attendees on existing entities instead of wiping all reminders.
            if (!is_array($specified)) {
                return !$entity->isNew()
                    ? $this->fetchPersistedRelationUserIdList($entity, $link)
                    : [];
            }

            $specifiedStringIds = $this->filterNonEmptyStringIds($specified);

            if ($skipLinkMultipleCreate) {
                if ($entity->isNew() || $skipLinkMultipleRemove) {
                    return $this->fetchPersistedRelationUserIdList($entity, $link);
                }

                return array_values(array_intersect(
                    $specifiedStringIds,
                    $this->fetchPersistedRelationUserIdList($entity, $link)
                ));
            }

            if ($skipLinkMultipleRemove && !$entity->isNew()) {
                return array_values(array_unique(array_merge(
                    $this->fetchPersistedRelationUserIdList($entity, $link),
                    $specifiedStringIds
                )));
            }

            return $specifiedStringIds;
        }

        return $entity->getLinkMultipleIdList($link);
    }

    /**
     * @param mixed[] $rawList
     * @return list<string>
     */
    private function filterNonEmptyStringIds(array $rawList): array
    {
        $result = [];

        foreach ($rawList as $rawId) {
            if (is_string($rawId) && $rawId !== '' && !in_array($rawId, $result, true)) {
                $result[] = $rawId;
            }
        }

        return $result;
    }

    /**
     * @return string[]
     */
    private function fetchPersistedRelationUserIdList(CoreEntity $entity, string $link): array
    {
        $idList = [];

        $collection = $this->entityManager
            ->getRDBRepository($entity->getEntityType())
            ->getRelation($entity, $link)
            ->select(['id'])
            ->find();

        foreach ($collection as $related) {
            if ($related->hasId()) {
                $id = $related->getId();

                if ($id !== '' && !in_array($id, $idList, true)) {
                    $idList[] = $id;
                }
            }
        }

        return $idList;
    }

    private function getStartString(CoreEntity $entity, string $dateAttribute): ?string
    {
        $dateValue = $entity->get($dateAttribute);

        if (!$entity->has($dateAttribute)) {
            $reloadedEntity = $this->entityManager->getEntityById($entity->getEntityType(), $entity->getId());

            if ($reloadedEntity) {
                $dateValue = $reloadedEntity->get($dateAttribute);
            }

        }
        return $dateValue;
    }

    /**
     * @param string[] $typeList
     * @return array{seconds: int, type: string}[]
     */
    private function getReminderList(CoreEntity $entity, array $typeList): array
    {
        if ($entity->has('reminders')) {
            $list = $entity->get('reminders');

            if (!is_array($list)) {
                return [];
            }

            return $this->sanitizeList($list, $typeList);
        }

        return [];
    }

    /**
     * @param string[] $typeList
     * @return array{seconds: int, type: string}[]
     */
    private function getPreferencesReminderList(array $typeList, string $userId, string $entityType): array
    {
        $preferences = $this->entityManager->getRepositoryByClass(Preferences::class)->getById($userId);

        if (!$preferences) {
            return [];
        }

        $param = 'defaultReminders';

        // @todo Refactor.
        if ($entityType === Task::ENTITY_TYPE) {
            $param = 'defaultRemindersTask';
        }

        $list = $preferences->get($param) ?? [];

        if (!is_array($list)) {
            return [];
        }

        return $this->sanitizeList($list, $typeList);
    }

    /**
     * @param mixed[] $list
     * @param string[] $typeList
     * @return array{seconds: int, type: string}[]
     */
    private function sanitizeList(array $list, array $typeList): array
    {
        $result = [];
        /** @var array<string, true> $seen */
        $seen = [];

        foreach ($list as $item) {
            if (!$item instanceof stdClass) {
                continue;
            }

            $seconds = $item->seconds ?? null;
            $type = $item->type ?? null;

            if (
                !is_int($seconds) ||
                $seconds < 0 ||
                $seconds > self::MAX_SECONDS ||
                !is_string($type) ||
                !in_array($type, $typeList, true)
            ) {
                continue;
            }

            $dedupKey = $type . "\0" . $seconds;

            if (isset($seen[$dedupKey])) {
                continue;
            }

            $seen[$dedupKey] = true;

            $result[] = [
                'seconds' => $seconds,
                'type' => $type,
            ];
        }

        return $result;
    }

    /**
     * @param array{seconds: int|null, type: string} $item
     */
    private function createReminder(
        CoreEntity $entity,
        string $userId,
        DateTime $start,
        array $item,
    ): bool {

        $seconds = $item['seconds'];
        $type = $item['type'];

        $now = DateTime::fromDateTime($this->clock->now());

        if ($seconds !== null) {
            try {
                $remindAt = $start->addSeconds(- $seconds);
            } catch (InvalidArgumentException) {
                return false;
            }

            if ($remindAt->isLessThan($now)) {
                return false;
            }
        } else {
            $remindAt = $now;
        }

        $query = $this->entityManager
            ->getQueryBuilder()
            ->insert()
            ->into(Reminder::ENTITY_TYPE)
            ->columns([
                'id',
                'entityId',
                'entityType',
                'type',
                'userId',
                'remindAt',
                'startAt',
                'seconds',
            ])
            ->values([
                'id' => $this->idGenerator->generate(),
                'entityId' => $entity->getId(),
                'entityType' => $entity->getEntityType(),
                'type' => $type,
                'userId' => $userId,
                'remindAt' => $remindAt->toString(),
                'startAt' => $start->toString(),
                'seconds' => $seconds,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);

        return true;
    }

    private function toRemove(CoreEntity $entity): bool
    {
        if (!$entity->isAttributeChanged('status')) {
            return false;
        }

        return $this->isIgnoredStatus($entity);
    }

    private function isIgnoredStatus(CoreEntity $entity): bool
    {
        $entityType = $entity->getEntityType();
        $status = $entity->get('status');

        $ignoreStatusList = [
            ...($this->metadata->get("scopes.$entityType.completedStatusList") ?? []),
            ...($this->metadata->get("scopes.$entityType.canceledStatusList") ?? []),
        ];

        return is_string($status) && in_array($status, $ignoreStatusList, true);
    }

    private function toReCreate(CoreEntity $entity): bool
    {
        if (!$entity->isAttributeChanged('status')) {
            return false;
        }

        $entityType = $entity->getEntityType();

        $statusFetched = $entity->getFetched('status');
        $status = $entity->get('status');

        $ignoreStatusList = [
            ...($this->metadata->get("scopes.$entityType.completedStatusList") ?? []),
            ...($this->metadata->get("scopes.$entityType.canceledStatusList") ?? []),
        ];

        return is_string($statusFetched) &&
            in_array($statusFetched, $ignoreStatusList, true) &&
            (!is_string($status) || !in_array($status, $ignoreStatusList, true));
    }

    /**
     * @param array{seconds: int, type: string}[] $list
     */
    private function createReminders(
        array $list,
        CoreEntity $entity,
        string $userId,
        DateTime $start,
    ): void {

        if ($list === []) {
            return;
        }

        /** @var array<string, bool> $hasTypeMap */
        $hasTypeMap = [];

        /** @var array<string, bool> $createdTypeMap */
        $createdTypeMap = [];

        foreach ($list as $item) {
            $type = $item['type'];
            $hasTypeMap[$type] = true;

            $isCreated = $this->createReminder(
                entity: $entity,
                userId: $userId,
                start: $start,
                item: $item,
            );

            if (!$isCreated) {
                continue;
            }

            $createdTypeMap[$type] = true;
        }

        foreach (array_keys($hasTypeMap) as $type) {
            if ($createdTypeMap[$type] ?? false) {
                continue;
            }

            $this->createReminder(
                entity: $entity,
                userId: $userId,
                start: $start,
                item: [
                    'type' => $type,
                    'seconds' => null,
                ],
            );
        }
    }
}
