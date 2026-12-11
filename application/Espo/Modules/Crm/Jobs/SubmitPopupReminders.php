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

namespace Espo\Modules\Crm\Jobs;

use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\WebSocket\ConfigDataProvider;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Core\Job\JobDataLess;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Log;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Repository\RDBRepository;

use PDO;
use Throwable;
use DateTime;

/**
 * @noinspection PhpUnused
 */
class SubmitPopupReminders implements JobDataLess
{
    private const REMINDER_PAST_HOURS = 24;
    private const int ENTITY_BATCH_SIZE = 200;
    private const int REMINDER_WRITE_BATCH_SIZE = 500;
    private const string FIELD_USERS = 'users';
    private const string COLUMN_STATUS = 'status';
    private const string ATTR_USERS_COLUMNS = 'usersColumns';

    public function __construct(
        private EntityManager $entityManager,
        private Config $config,
        private WebSocketSubmission $webSocketSubmission,
        private Log $log,
        private ConfigDataProvider $webSocketConfig,
    ) {}

    public function run(): void
    {
        if (!$this->webSocketConfig->isEnabled()) {
            return;
        }

        $dt = new DateTime();
        $now = $dt->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        $pastHours = $this->config->get('reminderPastHours', self::REMINDER_PAST_HOURS);

        $nowShifted = $dt
            ->modify('-' . $pastHours . ' hours')
            ->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        $reminderList = $this->entityManager
            ->getRDBRepositoryByClass(Reminder::class)
            ->where([
                'type' => Reminder::TYPE_POPUP,
                'remindAt<=' => $now,
                'startAt>' => $nowShifted,
                'isSubmitted' => false,
            ])
            ->find();

        /** @var list<array{reminderId: string, userId: string, entityType: string, entityId: string}> $entries */
        $entries = [];
        /** @var array<string, array<string, string>> $targetIdsByType */
        $targetIdsByType = [];
        /** @var array<string, string> $reminderIdsToDelete */
        $reminderIdsToDelete = [];
        /** @var array<string, bool> $hasRepositoryCache */
        $hasRepositoryCache = [];

        foreach ($reminderList as $reminder) {
            $reminderId = $reminder->getId();
            $userId = $reminder->getUserId();
            $entityType = $reminder->getTargetEntityType();
            $entityId = $reminder->getTargetEntityId();

            if (
                $userId === null ||
                $userId === '' ||
                $entityType === null ||
                $entityType === '' ||
                $entityId === null ||
                $entityId === ''
            ) {
                $reminderIdsToDelete["\0" . $reminderId] = $reminderId;

                continue;
            }

            if (!array_key_exists($entityType, $hasRepositoryCache)) {
                $hasRepositoryCache[$entityType] = $this->entityManager->hasRepository($entityType);
            }

            if (!$hasRepositoryCache[$entityType]) {
                $reminderIdsToDelete["\0" . $reminderId] = $reminderId;

                continue;
            }

            $entries[] = [
                'reminderId' => $reminderId,
                'userId' => $userId,
                'entityType' => $entityType,
                'entityId' => $entityId,
            ];

            $targetIdsByType[$entityType]["\0" . $entityId] = $entityId;
        }

        /** @var array<string, array{userId: string, list: list<array{id: string, data: \stdClass}>}> $submitDataByUserKey */
        $submitDataByUserKey = [];
        /** @var array<string, string> $reminderIdsToSubmit */
        $reminderIdsToSubmit = [];

        if ($entries !== []) {
            $entitiesByType = $this->loadTargetEntities($targetIdsByType);

            /** @var array<string, array<string, string>> $statusEntityIdsByType */
            $statusEntityIdsByType = [];
            /** @var array<string, array<string, array<string, string>>> $userIdsByEntityByType */
            $userIdsByEntityByType = [];

            foreach ($entries as $entry) {
                $entityType = $entry['entityType'];
                $entityId = $entry['entityId'];
                $entityKey = "\0" . $entityId;
                $entity = $entitiesByType[$entityType][$entityKey] ?? null;

                if (
                    !$entity instanceof CoreEntity ||
                    !$entity->hasLinkMultipleField(self::FIELD_USERS) ||
                    !$entity->hasAttribute(self::ATTR_USERS_COLUMNS) ||
                    $entity->has(self::ATTR_USERS_COLUMNS) ||
                    $entity->isNew()
                ) {
                    continue;
                }

                $statusEntityIdsByType[$entityType][$entityKey] = $entityId;
                $userIdsByEntityByType[$entityType][$entityKey]["\0" . $entry['userId']] = $entry['userId'];
            }

            $statusMapsByType = $this->loadUsersStatusMaps($statusEntityIdsByType, $userIdsByEntityByType);

            /** @var array<string, string> $dateFieldCache */
            $dateFieldCache = [];

            foreach ($entries as $entry) {
                $reminderId = $entry['reminderId'];
                $userId = $entry['userId'];
                $entityType = $entry['entityType'];
                $entityId = $entry['entityId'];
                $entityKey = "\0" . $entityId;
                $entity = $entitiesByType[$entityType][$entityKey] ?? null;

                if ($entity === null) {
                    $reminderIdsToDelete["\0" . $reminderId] = $reminderId;

                    continue;
                }

                if (
                    $entity instanceof CoreEntity &&
                    $entity->hasLinkMultipleField(self::FIELD_USERS) &&
                    $entity->hasAttribute(self::ATTR_USERS_COLUMNS)
                ) {
                    if (
                        !$entity->has(self::ATTR_USERS_COLUMNS) &&
                        !$entity->isNew() &&
                        array_key_exists($entityType, $statusMapsByType)
                    ) {
                        $status = $statusMapsByType[$entityType]["\0" . $entityId . "\0" . $userId] ?? null;
                    } else {
                        $status = $entity->getLinkMultipleColumn(self::FIELD_USERS, self::COLUMN_STATUS, $userId);
                    }

                    if ($status === Meeting::ATTENDEE_STATUS_DECLINED) {
                        $reminderIdsToDelete["\0" . $reminderId] = $reminderId;

                        continue;
                    }
                }

                $dateField = $this->resolveDateField($entityType, $dateFieldCache);

                $userKey = "\0" . $userId;
                $submitDataByUserKey[$userKey] ??= [
                    'userId' => $userId,
                    'list' => [],
                ];

                $submitDataByUserKey[$userKey]['list'][] = [
                    'id' => $reminderId,
                    'data' => (object) [
                        'id' => $entity->getId(),
                        'entityType' => $entityType,
                        'name' => $entity->get(Field::NAME),
                        'dateField' => $dateField,
                        'attributes' => (object) [
                            $dateField => $entity->get($dateField),
                            $dateField . 'Date' => $entity->get($dateField . 'Date'),
                        ],
                    ],
                ];

                $reminderIdsToSubmit["\0" . $reminderId] = $reminderId;
            }
        }

        if ($reminderIdsToDelete !== []) {
            $this->deleteReminders(array_values($reminderIdsToDelete));
        }

        if ($reminderIdsToSubmit !== []) {
            $this->markRemindersSubmitted(array_values($reminderIdsToSubmit));
        }

        foreach ($submitDataByUserKey as $item) {
            try {
                $this->webSocketSubmission->submit(
                    'popupNotifications.event',
                    $item['userId'],
                    ['list' => $item['list']],
                );
            } catch (Throwable $e) {
                $this->log->error('Job SubmitPopupReminders: [' . $e->getCode() . '] ' . $e->getMessage());
            }
        }
    }

    /**
     * @param array<string, array<string, string>> $targetIdsByType
     * @return array<string, array<string, Entity>>
     */
    private function loadTargetEntities(array $targetIdsByType): array
    {
        $entitiesByType = [];

        foreach ($targetIdsByType as $entityType => $idMap) {
            $repository = $this->entityManager->getRepository($entityType);
            $idList = array_values($idMap);

            if (!$repository instanceof RDBRepository) {
                foreach ($idList as $entityId) {
                    $entity = $this->entityManager->getEntityById($entityType, $entityId);

                    if ($entity !== null) {
                        $entitiesByType[$entityType]["\0" . $entityId] = $entity;
                    }
                }

                continue;
            }

            foreach (array_chunk($idList, self::ENTITY_BATCH_SIZE) as $chunk) {
                $collection = $repository
                    ->where([Attribute::ID => $chunk])
                    ->sth()
                    ->find();

                foreach ($collection as $entity) {
                    $entitiesByType[$entityType]["\0" . $entity->getId()] = $entity;
                }
            }
        }

        return $entitiesByType;
    }

    /**
     * @param array<string, array<string, string>> $entityIdsByType
     * @param array<string, array<string, array<string, string>>> $userIdsByEntityByType
     * @return array<string, array<string, mixed>>
     */
    private function loadUsersStatusMaps(array $entityIdsByType, array $userIdsByEntityByType): array
    {
        $statusMapsByType = [];

        if ($entityIdsByType === []) {
            return $statusMapsByType;
        }

        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach ($entityIdsByType as $entityType => $entityIdMap) {
            $relation = $this->resolveUsersStatusRelation($entityType);

            if ($relation === null) {
                continue;
            }

            /** @var array<string, mixed> $statusMap */
            $statusMap = [];
            $userIdsByEntity = $userIdsByEntityByType[$entityType];

            foreach (array_chunk(array_values($entityIdMap), self::ENTITY_BATCH_SIZE) as $entityIdChunk) {
                /** @var array<string, string> $chunkUserIdMap */
                $chunkUserIdMap = [];

                foreach ($entityIdChunk as $entityId) {
                    foreach ($userIdsByEntity["\0" . $entityId] as $userKey => $userId) {
                        $chunkUserIdMap[$userKey] = $userId;
                    }
                }

                foreach (array_chunk(array_values($chunkUserIdMap), self::ENTITY_BATCH_SIZE) as $userIdChunk) {
                    /** @var array<string, true> $userChunkSet */
                    $userChunkSet = [];

                    foreach ($userIdChunk as $uId) {
                        $userChunkSet["\0" . $uId] = true;
                    }

                    /** @var list<string> $scopedEntityIds */
                    $scopedEntityIds = [];

                    foreach ($entityIdChunk as $entityId) {
                        foreach ($userIdsByEntity["\0" . $entityId] as $userKey => $unused) {
                            if (isset($userChunkSet[$userKey])) {
                                $scopedEntityIds[] = $entityId;

                                break;
                            }
                        }
                    }

                    if ($scopedEntityIds === []) {
                        continue;
                    }

                    $where = [
                        $relation['nearKey'] => $scopedEntityIds,
                        $relation['distantKey'] => $userIdChunk,
                        Attribute::DELETED => false,
                    ];

                    foreach ($relation['conditions'] as $k => $v) {
                        $where[$k] = $v;
                    }

                    $query = $queryBuilder
                        ->select()
                        ->from($relation['middleEntityType'])
                        ->select([
                            Selection::create(Expression::column($relation['nearKey']), 'entityId'),
                            Selection::create(Expression::column($relation['distantKey']), 'userId'),
                            Selection::create(Expression::column($relation['statusColumn']), 'status'),
                        ])
                        ->where($where)
                        ->build();

                    $sth = $queryExecutor->execute($query);

                    while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                        $rawEntityId = $row['entityId'] ?? null;
                        $rawUserId = $row['userId'] ?? null;

                        if (
                            (!is_string($rawEntityId) && !is_int($rawEntityId)) ||
                            (!is_string($rawUserId) && !is_int($rawUserId))
                        ) {
                            continue;
                        }

                        $eId = (string) $rawEntityId;
                        $uId = (string) $rawUserId;

                        if (!isset($userIdsByEntity["\0" . $eId]["\0" . $uId])) {
                            continue;
                        }

                        $statusMap["\0" . $eId . "\0" . $uId] = $row['status'] ?? null;
                    }
                }
            }

            $statusMapsByType[$entityType] = $statusMap;
        }

        return $statusMapsByType;
    }

    /**
     * @return ?array{
     *     middleEntityType: string,
     *     nearKey: string,
     *     distantKey: string,
     *     statusColumn: string,
     *     conditions: array<string, scalar|null>,
     * }
     */
    private function resolveUsersStatusRelation(string $entityType): ?array
    {
        if (!$this->entityManager->getRepository($entityType) instanceof RDBRepository) {
            return null;
        }

        $defs = $this->entityManager->getDefs();

        if (!$defs->hasEntity($entityType)) {
            return null;
        }

        $entityDefs = $defs->getEntity($entityType);

        if (!$entityDefs->hasRelation(self::FIELD_USERS)) {
            return null;
        }

        $relationDefs = $entityDefs->getRelation(self::FIELD_USERS);

        if (
            !$relationDefs->hasParam(RelationParam::TYPE) ||
            !$relationDefs->isManyToMany() ||
            !$relationDefs->hasRelationshipName()
        ) {
            return null;
        }

        $relationName = $relationDefs->getRelationshipName();

        if (
            $relationName === '' ||
            ($relationDefs->hasKey() && $relationDefs->getKey() !== Attribute::ID) ||
            ($relationDefs->hasForeignKey() && $relationDefs->getForeignKey() !== Attribute::ID)
        ) {
            return null;
        }

        $middleEntityType = ucfirst($relationName);

        if (!$defs->hasEntity($middleEntityType)) {
            return null;
        }

        $middleEntityDefs = $defs->getEntity($middleEntityType);

        $nearKey = $relationDefs->hasMidKey()
            ? $relationDefs->getMidKey()
            : lcfirst($entityType) . 'Id';

        $foreignEntityType = $relationDefs->tryGetForeignEntityType();

        if ($relationDefs->hasForeignMidKey()) {
            $distantKey = $relationDefs->getForeignMidKey();
        } elseif ($foreignEntityType !== null && $foreignEntityType !== '') {
            $distantKey = lcfirst($foreignEntityType) . 'Id';
        } else {
            return null;
        }

        $statusColumn = $this->resolveStatusColumn($entityDefs, $relationDefs, $middleEntityDefs, $defs);

        if (
            $statusColumn === null ||
            !$middleEntityDefs->hasAttribute($nearKey) ||
            !$middleEntityDefs->hasAttribute($distantKey) ||
            !$middleEntityDefs->hasAttribute($statusColumn) ||
            !$middleEntityDefs->hasAttribute(Attribute::DELETED) ||
            $middleEntityDefs->getAttribute($nearKey)->isNotStorable() ||
            $middleEntityDefs->getAttribute($distantKey)->isNotStorable() ||
            $middleEntityDefs->getAttribute($statusColumn)->isNotStorable() ||
            $middleEntityDefs->getAttribute(Attribute::DELETED)->isNotStorable()
        ) {
            return null;
        }

        /** @var array<string, scalar|null> $conditions */
        $conditions = [];
        $rawConditions = $relationDefs->getParam(RelationParam::CONDITIONS);

        if ($rawConditions !== null) {
            if (!is_array($rawConditions)) {
                return null;
            }

            foreach ($rawConditions as $key => $value) {
                if (
                    !is_string($key) ||
                    $key === '' ||
                    (!is_scalar($value) && $value !== null) ||
                    str_contains($key, '@relation.') ||
                    preg_match('/[^a-zA-Z0-9_]/', $key) === 1 ||
                    $key === $nearKey ||
                    $key === $distantKey ||
                    $key === Attribute::DELETED ||
                    !$middleEntityDefs->hasAttribute($key) ||
                    $middleEntityDefs->getAttribute($key)->isNotStorable()
                ) {
                    return null;
                }

                $conditions[$key] = $value;
            }
        }

        return [
            'middleEntityType' => $middleEntityType,
            'nearKey' => $nearKey,
            'distantKey' => $distantKey,
            'statusColumn' => $statusColumn,
            'conditions' => $conditions,
        ];
    }

    private function resolveStatusColumn(
        EntityDefs $entityDefs,
        RelationDefs $relationDefs,
        EntityDefs $middleEntityDefs,
        Defs $defs,
    ): ?string {
        $fieldColumns =
            $entityDefs->tryGetField(self::FIELD_USERS)?->getParam('columns') ??
            $entityDefs->tryGetAttribute(self::ATTR_USERS_COLUMNS)?->getParam('columns');

        if (!is_array($fieldColumns)) {
            return null;
        }

        $foreignAttribute = $fieldColumns[self::COLUMN_STATUS] ?? null;

        if (!is_string($foreignAttribute) || $foreignAttribute === '') {
            return null;
        }

        $foreignEntityType = $relationDefs->tryGetForeignEntityType();
        $foreignRelationName = $relationDefs->tryGetForeignRelationName();
        $foreignEntityDefs = null;

        if (
            $foreignEntityType !== null &&
            $defs->hasEntity($foreignEntityType)
        ) {
            $foreignEntityDefs = $defs->getEntity($foreignEntityType);

            if (!$foreignEntityDefs->hasAttribute($foreignAttribute)) {
                return null;
            }

            if ($foreignRelationName !== null && $foreignEntityDefs->hasRelation($foreignRelationName)) {
                $foreignColMap = $foreignEntityDefs->getRelation($foreignRelationName)->getParam('columnAttributeMap');

                if (is_array($foreignColMap)) {
                    $column = array_search($foreignAttribute, $foreignColMap, true);

                    if (is_string($column) && $column !== '') {
                        return $column;
                    }
                }
            }
        }

        $nearColMap = $relationDefs->getParam('columnAttributeMap');

        if (is_array($nearColMap)) {
            $column = array_search($foreignAttribute, $nearColMap, true);

            if (is_string($column) && $column !== '') {
                return $column;
            }
        }

        $additionalColumns = $relationDefs->getParam(RelationParam::ADDITIONAL_COLUMNS);

        if (
            $foreignAttribute === self::COLUMN_STATUS &&
            $foreignEntityDefs !== null &&
            $foreignEntityDefs->getAttribute($foreignAttribute)->isNotStorable() &&
            is_array($additionalColumns) &&
            array_key_exists(self::COLUMN_STATUS, $additionalColumns) &&
            $middleEntityDefs->hasAttribute(self::COLUMN_STATUS)
        ) {
            return self::COLUMN_STATUS;
        }

        return null;
    }

    /**
     * @param array<string, string> $dateFieldCache
     */
    private function resolveDateField(string $entityType, array &$dateFieldCache): string
    {
        if (array_key_exists($entityType, $dateFieldCache)) {
            return $dateFieldCache[$entityType];
        }

        $dateField = 'dateStart';
        $defs = $this->entityManager->getDefs();

        if ($defs->hasEntity($entityType)) {
            $entityDefs = $defs->getEntity($entityType);

            if ($entityDefs->hasField('reminders')) {
                $param = $entityDefs->getField('reminders')->getParam('dateField');

                if (is_string($param) && $param !== '') {
                    $dateField = $param;
                }
            }
        }

        $dateFieldCache[$entityType] = $dateField;

        return $dateField;
    }

    /**
     * @param list<string> $idList
     */
    private function deleteReminders(array $idList): void
    {
        if ($idList === []) {
            return;
        }

        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach (array_chunk($idList, self::REMINDER_WRITE_BATCH_SIZE) as $chunk) {
            $deleteQuery = $queryBuilder
                ->delete()
                ->from(Reminder::ENTITY_TYPE)
                ->where([Attribute::ID => $chunk])
                ->build();

            $queryExecutor->execute($deleteQuery);
        }
    }

    /**
     * @param list<string> $idList
     */
    private function markRemindersSubmitted(array $idList): void
    {
        if ($idList === []) {
            return;
        }
        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach (array_chunk($idList, self::REMINDER_WRITE_BATCH_SIZE) as $chunk) {
            $updateQuery = $queryBuilder
                ->update()
                ->in(Reminder::ENTITY_TYPE)
                ->set(['isSubmitted' => true])
                ->where([Attribute::ID => $chunk])
                ->build();

            $queryExecutor->execute($updateQuery);
        }
    }
}
