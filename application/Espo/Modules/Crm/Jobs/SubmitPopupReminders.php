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

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\AclManager;
use Espo\Core\Job\JobDataLess;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Log;
use Espo\Core\WebSocket\ConfigDataProvider;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\Task;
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
        private UserAclManagerProvider $userAclManagerProvider,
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
        /** @var array<string, string> $userIdMap */
        $userIdMap = [];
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

            $userIdMap["\0" . $userId] = $userId;
        }

        /** @var array<string, array{userId: string, list: list<array{id: string, data: \stdClass}>}> $submitDataByUserKey */
        $submitDataByUserKey = [];
        /** @var array<string, string> $reminderIdsToSubmit */
        $reminderIdsToSubmit = [];

        if ($entries !== []) {
            $usersByKey = $this->loadUsers($userIdMap);

            /** @var list<array{reminderId: string, userId: string, entityType: string, entityId: string}> $activeEntries */
            $activeEntries = [];
            /** @var array<string, array<string, string>> $activeTargetIdsByType */
            $activeTargetIdsByType = [];
            /** @var array<string, ?AclManager> $aclManagerByUserKey */
            $aclManagerByUserKey = [];

            foreach ($entries as $entry) {
                $userKey = "\0" . $entry['userId'];
                $user = $usersByKey[$userKey] ?? null;

                if (!$user || !$user->isActive() || $user->isPortal()) {
                    $reminderIdsToDelete["\0" . $entry['reminderId']] = $entry['reminderId'];

                    continue;
                }

                $canonicalUserKey = "\0" . $user->getId();

                if (!array_key_exists($canonicalUserKey, $aclManagerByUserKey)) {
                    try {
                        $aclManagerByUserKey[$canonicalUserKey] = $this->userAclManagerProvider->get($user);
                    } catch (NotAvailable) {
                        $aclManagerByUserKey[$canonicalUserKey] = null;
                    }
                }

                if ($aclManagerByUserKey[$canonicalUserKey] === null) {
                    $reminderIdsToDelete["\0" . $entry['reminderId']] = $entry['reminderId'];

                    continue;
                }

                $activeEntries[] = $entry;
                $activeTargetIdsByType[$entry['entityType']]["\0" . $entry['entityId']] = $entry['entityId'];
            }

            $entitiesByType = $activeTargetIdsByType !== [] ?
                $this->loadTargetEntities($activeTargetIdsByType) :
                [];

            /** @var list<array{reminderId: string, userId: string, user: User, aclManager: AclManager, entityType: string, entityId: string, entity: Entity}> $authorizedEntries */
            $authorizedEntries = [];
            /** @var array<string, array<string, string>> $statusEntityIdsByType */
            $statusEntityIdsByType = [];
            /** @var array<string, array<string, array<string, string>>> $userIdsByEntityByType */
            $userIdsByEntityByType = [];

            foreach ($activeEntries as $entry) {
                $reminderId = $entry['reminderId'];
                $userKey = "\0" . $entry['userId'];
                $entityType = $entry['entityType'];
                $entityKey = "\0" . $entry['entityId'];
                $entity = $entitiesByType[$entityType][$entityKey] ?? null;

                if ($entity === null) {
                    $reminderIdsToDelete["\0" . $reminderId] = $reminderId;

                    continue;
                }

                $user = $usersByKey[$userKey];
                $canonicalUserId = $user->getId();
                $canonicalUserKey = "\0" . $canonicalUserId;
                $aclManager = $aclManagerByUserKey[$canonicalUserKey] ?? null;

                if ($aclManager === null) {
                    $reminderIdsToDelete["\0" . $reminderId] = $reminderId;

                    continue;
                }

                try {
                    $hasAccess = $aclManager->checkEntityRead($user, $entity);
                } catch (NotImplemented) {
                    $hasAccess = false;
                }

                if (!$hasAccess) {
                    $reminderIdsToDelete["\0" . $reminderId] = $reminderId;

                    continue;
                }

                $canonicalEntityId = $entity->getId();
                $canonicalEntityKey = "\0" . $canonicalEntityId;

                $authorizedEntries[] = [
                    'reminderId' => $reminderId,
                    'userId' => $canonicalUserId,
                    'user' => $user,
                    'aclManager' => $aclManager,
                    'entityType' => $entityType,
                    'entityId' => $canonicalEntityId,
                    'entity' => $entity,
                ];

                if (
                    $entity instanceof CoreEntity &&
                    $entity->hasLinkMultipleField(self::FIELD_USERS) &&
                    $entity->hasAttribute(self::ATTR_USERS_COLUMNS) &&
                    !$entity->has(self::ATTR_USERS_COLUMNS) &&
                    !$entity->isNew()
                ) {
                    $statusEntityIdsByType[$entityType][$canonicalEntityKey] = $canonicalEntityId;
                    $userIdsByEntityByType[$entityType][$canonicalEntityKey][$canonicalUserKey] = $canonicalUserId;
                }
            }

            $statusMapsByType = $this->loadUsersStatusMaps($statusEntityIdsByType, $userIdsByEntityByType);

            /** @var array<string, string> $dateFieldCache */
            $dateFieldCache = [];

            foreach ($authorizedEntries as $entry) {
                $reminderId = $entry['reminderId'];
                $userId = $entry['userId'];
                $user = $entry['user'];
                $aclManager = $entry['aclManager'];
                $entityType = $entry['entityType'];
                $entityId = $entry['entityId'];
                $entity = $entry['entity'];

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
                $canReadName = $aclManager->checkField($user, $entityType, Field::NAME);
                $canReadDate = $aclManager->checkField($user, $entityType, $dateField);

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
                        'name' => $canReadName ? $entity->get(Field::NAME) : null,
                        'dateField' => $dateField,
                        'attributes' => (object) [
                            $dateField => $canReadDate ? $entity->get($dateField) : null,
                            $dateField . 'Date' => $canReadDate ? $entity->get($dateField . 'Date') : null,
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
     * @param array<string, string> $userIdMap
     * @return array<string, User>
     */
    private function loadUsers(array $userIdMap): array
    {
        if ($userIdMap === []) {
            return [];
        }

        $repository = $this->entityManager->getRDBRepositoryByClass(User::class);

        return $this->loadEntitiesByRdbBatch($repository, array_values($userIdMap));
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

            $entitiesByType[$entityType] = $this->loadEntitiesByRdbBatch($repository, $idList);
        }

        return $entitiesByType;
    }

    /**
     * @template TEntity of Entity
     * @param RDBRepository<TEntity> $repository
     * @param list<string> $idList
     * @return array<string, TEntity>
     */
    private function loadEntitiesByRdbBatch(RDBRepository $repository, array $idList): array
    {
        /** @var array<string, TEntity> $entitiesByKey */
        $entitiesByKey = [];

        foreach (array_chunk($idList, self::ENTITY_BATCH_SIZE) as $chunk) {
            /** @var array<string, true> $chunkSet */
            $chunkSet = [];

            foreach ($chunk as $requestedId) {
                $chunkSet["\0" . $requestedId] = true;
            }

            $collection = $repository
                ->where([Attribute::ID => $chunk])
                ->sth()
                ->find();

            $hasReturnedRows = false;
            $hasUnmatchedReturnedRow = false;
            $hasNonAsciiReturnedRow = false;
            /** @var array<string, true> $returnedFoldedSet */
            $returnedFoldedSet = [];

            foreach ($collection as $entity) {
                $storedId = $entity->getId();
                $storedKey = "\0" . $storedId;
                $hasReturnedRows = true;

                if (isset($chunkSet[$storedKey])) {
                    $entitiesByKey[$storedKey] = $entity;
                } else {
                    $hasUnmatchedReturnedRow = true;
                }

                $returnedFoldedSet["\0" . strtolower(rtrim($storedId, ' '))] = true;

                if (!$hasNonAsciiReturnedRow && preg_match('/[^\x20-\x7E]/', $storedId) === 1) {
                    $hasNonAsciiReturnedRow = true;
                }
            }

            if (!$hasReturnedRows) {
                continue;
            }

            // Under non-binary collations (e.g. MariaDB CI/AI/PAD-SPACE or ICU), a requested FK ID
            // may match a row whose stored ID differs in case/spacing/accents. Fall back at most once
            // per distinct unmatched ID via getById() so the DB's native collation is authoritative.
            foreach ($chunk as $requestedId) {
                $requestedKey = "\0" . $requestedId;

                if (isset($entitiesByKey[$requestedKey])) {
                    continue;
                }

                if (
                    !$hasUnmatchedReturnedRow &&
                    !isset($returnedFoldedSet["\0" . strtolower(rtrim($requestedId, ' '))]) &&
                    !$hasNonAsciiReturnedRow &&
                    preg_match('/[^\x20-\x7E]/', $requestedId) !== 1
                ) {
                    continue;
                }

                $entity = $repository->getById($requestedId);

                if ($entity !== null) {
                    $entitiesByKey[$requestedKey] = $entity;
                }
            }
        }

        return $entitiesByKey;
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
            $hasUnmappedStatusRow = false;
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
                    /** @var array<string, true> $scopedEntitySet */
                    $scopedEntitySet = [];

                    foreach ($entityIdChunk as $entityId) {
                        foreach ($userIdsByEntity["\0" . $entityId] as $userKey => $unused) {
                            if (isset($userChunkSet[$userKey])) {
                                $scopedEntityIds[] = $entityId;
                                $scopedEntitySet["\0" . $entityId] = true;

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

                    /** @var array<string, list<string>>|null $foldedEntityIds */
                    $foldedEntityIds = null;
                    /** @var array<string, list<string>>|null $foldedUserIds */
                    $foldedUserIds = null;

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

                        if (isset($scopedEntitySet["\0" . $eId])) {
                            $matchedEntityIds = [$eId];
                        } else {
                            $foldedEntityIds ??= $this->buildFoldedIdLookup($scopedEntityIds);
                            $matchedEntityIds = $foldedEntityIds["\0" . mb_strtolower(rtrim($eId, ' '), 'UTF-8')] ?? [];
                        }

                        if (isset($userChunkSet["\0" . $uId])) {
                            $matchedUserIds = [$uId];
                        } else {
                            $foldedUserIds ??= $this->buildFoldedIdLookup($userIdChunk);
                            $matchedUserIds = $foldedUserIds["\0" . mb_strtolower(rtrim($uId, ' '), 'UTF-8')] ?? [];
                        }

                        if ($matchedEntityIds === [] || $matchedUserIds === []) {
                            $hasUnmappedStatusRow = true;

                            continue;
                        }

                        foreach ($matchedEntityIds as $matchedEId) {
                            foreach ($matchedUserIds as $matchedUId) {
                                if (!isset($userIdsByEntity["\0" . $matchedEId]["\0" . $matchedUId])) {
                                    continue;
                                }

                                $statusMap["\0" . $matchedEId . "\0" . $matchedUId] = $row['status'] ?? null;
                            }
                        }
                    }
                }
            }

            if (!$hasUnmappedStatusRow) {
                $statusMapsByType[$entityType] = $statusMap;
            }
        }

        return $statusMapsByType;
    }

    /**
     * @param list<string> $idList
     * @return array<string, list<string>>
     */
    private function buildFoldedIdLookup(array $idList): array
    {
        $map = [];

        foreach ($idList as $id) {
            $map["\0" . mb_strtolower(rtrim($id, ' '), 'UTF-8')][] = $id;
        }

        return $map;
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

        $dateField = $entityType === Task::ENTITY_TYPE ?
            'dateEnd' :
            'dateStart';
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
