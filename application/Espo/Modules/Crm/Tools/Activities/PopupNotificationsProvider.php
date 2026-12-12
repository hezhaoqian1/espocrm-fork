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

use DateInterval;
use DateTime;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\PopupNotification\Item;
use Espo\Tools\PopupNotification\Provider;
use Exception;
use PDO;

class PopupNotificationsProvider implements Provider
{
    private const REMINDER_PAST_HOURS = 24;
    private const int ENTITY_BATCH_SIZE = 200;
    private const int REMINDER_DELETE_BATCH_SIZE = 500;
    private const string FIELD_USERS = 'users';
    private const string COLUMN_STATUS = 'status';
    private const string ATTR_USERS_COLUMNS = 'usersColumns';

    public function __construct(
        private Config $config,
        private EntityManager $entityManager,
        private UserAclManagerProvider $userAclManagerProvider,
    ) {}

    /**
     * @return Item[]
     * @throws Exception
     */
    public function get(User $user): array
    {
        if (!$user->isActive() || $user->isPortal()) {
            return [];
        }

        try {
            $aclManager = $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            return [];
        }

        $userId = $user->getId();

        $dt = new DateTime();

        $pastHours = $this->config->get('reminderPastHours', self::REMINDER_PAST_HOURS);

        $now = $dt->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        $nowShifted = $dt
            ->sub(new DateInterval('PT' . $pastHours . 'H'))
            ->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        /** @var iterable<Reminder> $reminderCollection */
        $reminderCollection = $this->entityManager
            ->getRDBRepositoryByClass(Reminder::class)
            ->select([
                'id',
                'entityType',
                'entityId',
            ])
            ->where([
                'type' => Reminder::TYPE_POPUP,
                'userId' => $userId,
                'remindAt<=' => $now,
                'startAt>' => $nowShifted,
            ])
            ->find();

        /** @var list<array{reminderId: string, entityType: string, entityId: string}> $entries */
        $entries = [];
        /** @var array<string, array<string, string>> $targetIdsByType */
        $targetIdsByType = [];
        /** @var array<string, string> $reminderIdsToDelete */
        $reminderIdsToDelete = [];
        /** @var array<string, bool> $hasRepositoryCache */
        $hasRepositoryCache = [];

        foreach ($reminderCollection as $reminder) {
            $reminderId = $reminder->getId();
            $entityType = $reminder->getTargetEntityType();
            $entityId = $reminder->getTargetEntityId();

            if (
                $entityId === null ||
                $entityId === '' ||
                $entityType === null ||
                $entityType === ''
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
                'entityType' => $entityType,
                'entityId' => $entityId,
            ];

            $targetIdsByType[$entityType]["\0" . $entityId] = $entityId;
        }

        if ($entries === []) {
            if ($reminderIdsToDelete !== []) {
                $this->removeReminders(array_values($reminderIdsToDelete));
            }

            return [];
        }

        $entitiesByType = $this->loadTargetEntities($targetIdsByType);

        /** @var array<string, array<string, bool>> $accessByType */
        $accessByType = [];
        /** @var array<string, array<string, string>> $statusTargetIdsByType */
        $statusTargetIdsByType = [];

        foreach ($entitiesByType as $entityType => $entityMap) {
            foreach ($entityMap as $entity) {
                $canonicalEntityId = $entity->getId();
                $canonicalEntityKey = "\0" . $canonicalEntityId;

                if (!array_key_exists($canonicalEntityKey, $accessByType[$entityType] ?? [])) {
                    try {
                        $hasAccess = $aclManager->checkEntityRead($user, $entity);
                    } catch (NotImplemented) {
                        $hasAccess = false;
                    }

                    $accessByType[$entityType][$canonicalEntityKey] = $hasAccess;
                } else {
                    $hasAccess = $accessByType[$entityType][$canonicalEntityKey];
                }

                if (
                    $hasAccess &&
                    $entity instanceof CoreEntity &&
                    $entity->hasLinkMultipleField(self::FIELD_USERS) &&
                    $entity->hasAttribute(self::ATTR_USERS_COLUMNS) &&
                    !$entity->has(self::ATTR_USERS_COLUMNS) &&
                    !$entity->isNew()
                ) {
                    $statusTargetIdsByType[$entityType][$canonicalEntityKey] = $canonicalEntityId;
                }
            }
        }

        $statusMapsByType = $this->loadUsersStatusMaps($statusTargetIdsByType, $userId);

        $resultList = [];

        foreach ($entries as $entry) {
            $reminderId = $entry['reminderId'];
            $entityType = $entry['entityType'];
            $entityKey = "\0" . $entry['entityId'];
            $entity = $entitiesByType[$entityType][$entityKey] ?? null;

            if ($entity === null) {
                $reminderIdsToDelete["\0" . $reminderId] = $reminderId;

                continue;
            }

            $canonicalEntityId = $entity->getId();
            $canonicalEntityKey = "\0" . $canonicalEntityId;

            if (!($accessByType[$entityType][$canonicalEntityKey] ?? false)) {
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
                    $status = $statusMapsByType[$entityType][$canonicalEntityKey] ?? null;
                } else {
                    $status = $entity->getLinkMultipleColumn(self::FIELD_USERS, self::COLUMN_STATUS, $userId);
                }

                if ($status === Meeting::ATTENDEE_STATUS_DECLINED) {
                    $reminderIdsToDelete["\0" . $reminderId] = $reminderId;

                    continue;
                }
            }

            $dateField = $entityType === Task::ENTITY_TYPE ?
                'dateEnd' :
                'dateStart';

            $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

            if ($entityDefs->hasField('reminders')) {
                $dateField = $entityDefs
                    ->getField('reminders')
                    ->getParam('dateField') ?? $dateField;
            }

            $canReadName = $aclManager->checkField($user, $entityType, Field::NAME);
            $canReadDate = $aclManager->checkField($user, $entityType, $dateField);

            $data = (object) [
                'id' => $entity->getId(),
                'entityType' => $entityType,
                'name' => $canReadName ? $entity->get(Field::NAME) : null,
                'dateField' => $dateField,
                'attributes' => (object) [
                    $dateField => $canReadDate ? $entity->get($dateField) : null,
                    $dateField . 'Date' => $canReadDate ? $entity->get($dateField . 'Date') : null,
                ],
            ];

            $resultList[] = new Item($reminderId, $data);
        }

        if ($reminderIdsToDelete !== []) {
            $this->removeReminders(array_values($reminderIdsToDelete));
        }

        return $resultList;
    }

    /**
     * @param array<string, array<string, string>> $targetIdsByType
     * @return array<string, array<string, Entity>>
     */
    private function loadTargetEntities(array $targetIdsByType): array
    {
        $entitiesByType = [];

        foreach ($targetIdsByType as $entityType => $idMap) {
            if (!$this->entityManager->hasRepository($entityType)) {
                continue;
            }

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
                        $entitiesByType[$entityType][$storedKey] = $entity;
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

                    if (isset($entitiesByType[$entityType][$requestedKey])) {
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
                        $entitiesByType[$entityType][$requestedKey] = $entity;
                    }
                }
            }
        }

        return $entitiesByType;
    }

    /**
     * @param array<string, array<string, string>> $targetIdsByType
     * @return array<string, array<string, mixed>>
     */
    private function loadUsersStatusMaps(array $targetIdsByType, string $userId): array
    {
        $statusMapsByType = [];

        if ($targetIdsByType === []) {
            return $statusMapsByType;
        }

        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach ($targetIdsByType as $entityType => $idMap) {
            $relation = $this->resolveUsersStatusRelation($entityType);

            if ($relation === null) {
                continue;
            }

            /** @var array<string, mixed> $statusMap */
            $statusMap = [];
            $hasUnmappedStatusRow = false;

            foreach (array_chunk(array_values($idMap), self::ENTITY_BATCH_SIZE) as $chunk) {
                /** @var array<string, true> $chunkSet */
                $chunkSet = [];

                foreach ($chunk as $entityId) {
                    $chunkSet["\0" . $entityId] = true;
                }

                $where = [
                    $relation['distantKey'] => $userId,
                    $relation['nearKey'] => $chunk,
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
                        Selection::create(Expression::column($relation['statusColumn']), 'status'),
                    ])
                    ->where($where)
                    ->build();

                $sth = $queryExecutor->execute($query);

                /** @var array<string, list<string>>|null $foldedEntityIds */
                $foldedEntityIds = null;

                while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                    $rawEntityId = $row['entityId'] ?? null;

                    if (!is_string($rawEntityId) && !is_int($rawEntityId)) {
                        continue;
                    }

                    $eId = (string) $rawEntityId;

                    if (isset($chunkSet["\0" . $eId])) {
                        $matchedEntityIds = [$eId];
                    } else {
                        $foldedEntityIds ??= $this->buildFoldedIdLookup($chunk);
                        $matchedEntityIds = $foldedEntityIds["\0" . mb_strtolower(rtrim($eId, ' '), 'UTF-8')] ?? [];
                    }

                    if ($matchedEntityIds === []) {
                        $hasUnmappedStatusRow = true;

                        continue;
                    }

                    foreach ($matchedEntityIds as $matchedEId) {
                        $statusMap["\0" . $matchedEId] = $row['status'] ?? null;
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
        if (!$this->entityManager->hasRepository($entityType)) {
            return null;
        }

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
     * @param list<string> $idList
     */
    private function removeReminders(array $idList): void
    {
        if ($idList === []) {
            return;
        }
        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach (array_chunk($idList, self::REMINDER_DELETE_BATCH_SIZE) as $chunk) {
            $deleteQuery = $queryBuilder
                ->delete()
                ->from(Reminder::ENTITY_TYPE)
                ->where([Attribute::ID => $chunk])
                ->build();

            $queryExecutor->execute($deleteQuery);
        }
    }
}
