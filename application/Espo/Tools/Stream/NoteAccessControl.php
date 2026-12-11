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

namespace Espo\Tools\Stream;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use RuntimeException;
use stdClass;

class NoteAccessControl
{
    private const int PREFETCH_CHUNK_SIZE = 200;

    public function __construct(
        private UserAclManagerProvider $userAclManagerProvider,
        private Metadata $metadata,
        private EntityManager $entityManager,
    ) {}

    /**
     * Apply access control to a batch of notes, batch-prefetching distinct email person
     * entities (including soft-deleted records) and sharing a short-lived per-batch
     * person-read verdict cache to avoid N+1 lookups without retaining stale state.
     *
     * @param iterable<Note> $noteList
     */
    public function applyList(iterable $noteList, User $user): void
    {
        /** @var Note[] $notes */
        $notes = is_array($noteList) ? $noteList : iterator_to_array($noteList, false);

        if ($notes === []) {
            return;
        }

        /** @var array<string, bool> $personReadCache */
        $personReadCache = [];
        $prefetchedPersons = $user->isEffectiveAdmin()
            ? []
            : $this->prefetchPersonEntities($notes, $user);

        foreach ($notes as $note) {
            $this->applyInternal($note, $user, $personReadCache, $prefetchedPersons);
        }
    }

    public function apply(Note $note, User $user): void
    {
        /** @var array<string, bool> $personReadCache */
        $personReadCache = [];

        $this->applyInternal($note, $user, $personReadCache, []);
    }

    /**
     * @param array<string, bool> $personReadCache
     * @param array<string, array<string, ?Entity>> $prefetchedPersons
     */
    private function applyInternal(
        Note $note,
        User $user,
        array &$personReadCache,
        array $prefetchedPersons,
    ): void {
        $type = $note->getType();
        $parentType = $note->getParentType();

        if ($type === Note::TYPE_UPDATE && $parentType) {
            $this->applyUpdate($note, $user, $parentType);

            return;
        }

        if ($type === Note::TYPE_STATUS && $parentType) {
            $this->applyStatus($note, $user, $parentType);

            return;
        }

        if ($type === Note::TYPE_ASSIGN && $parentType) {
            $this->applyAssign($note, $user, $parentType);

            return;
        }

        if ($type === Note::TYPE_CREATE && $parentType) {
            $this->applyCreate($note, $user, $parentType);

            return;
        }

        if (
            $type === Note::TYPE_EMAIL_RECEIVED ||
            $type === Note::TYPE_EMAIL_SENT
        ) {
            $this->applyEmail($note, $user, $personReadCache, $prefetchedPersons);
        }
    }

    private function applyUpdate(Note $note, User $user, string $parentType): void
    {
        $data = clone $note->getData();

        $fields = is_array($data->fields ?? null)
            ? array_values(array_filter($data->fields, 'is_string'))
            : [];

        $attributes = isset($data->attributes) && $data->attributes instanceof stdClass
            ? clone $data->attributes
            : (object) [];
        $attributes->was = isset($attributes->was) && $attributes->was instanceof stdClass
            ? clone $attributes->was
            : (object) [];
        $attributes->became = isset($attributes->became) && $attributes->became instanceof stdClass
            ? clone $attributes->became
            : (object) [];

        $data->attributes = $attributes;

        $aclManager = $this->getAclManager($user);

        if (!$aclManager) {
            $data->fields = [];
            $data->attributes->was = (object) [];
            $data->attributes->became = (object) [];
            unset($data->value);
            unset($data->style);

            $note->setData($data);

            return;
        }

        $forbiddenFieldList = $aclManager->getScopeForbiddenFieldList($user, $parentType);
        $forbiddenAttributeList = $aclManager->getScopeForbiddenAttributeList($user, $parentType);

        $data->fields = array_values(array_diff($fields, $forbiddenFieldList));

        foreach ($forbiddenAttributeList as $attribute) {
            unset($data->attributes->was->$attribute);
            unset($data->attributes->became->$attribute);
        }

        foreach ($this->getStatusFieldList($parentType) as $statusField) {
            if (!$aclManager->checkField($user, $parentType, $statusField, Table::ACTION_READ)) {
                unset($data->value);
                unset($data->style);

                break;
            }
        }

        $note->setData($data);
    }

    private function applyStatus(Note $note, User $user, string $parentType): void
    {
        $data = clone $note->getData();
        $aclManager = $this->getAclManager($user);

        $statusFieldList = $this->getStatusFieldList($parentType, $data->field ?? null);

        if (!$aclManager) {
            unset($data->field);
            unset($data->value);
            unset($data->style);

            $note->setData($data);

            return;
        }

        foreach ($statusFieldList as $statusField) {
            if (!$aclManager->checkField($user, $parentType, $statusField, Table::ACTION_READ)) {
                unset($data->field);
                unset($data->value);
                unset($data->style);

                break;
            }
        }

        $note->setData($data);
    }

    private function applyAssign(Note $note, User $user, string $parentType): void
    {
        $data = clone $note->getData();
        $aclManager = $this->getAclManager($user);

        if (
            (
                property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_ID) ||
                property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_NAME)
            ) &&
            (
                !$aclManager ||
                !$aclManager->checkField($user, $parentType, Field::ASSIGNED_USER, Table::ACTION_READ)
            )
        ) {
            unset($data->{Note::DATA_ATTR_ASSIGNED_USER_ID});
            unset($data->{Note::DATA_ATTR_ASSIGNED_USER_NAME});
        }

        if (
            (
                property_exists($data, Note::DATA_ATTR_ADDED_ASSIGNED_USERS) ||
                property_exists($data, Note::DATA_ATTR_REMOVED_ASSIGNED_USERS)
            ) &&
            (
                !$aclManager ||
                !$aclManager->checkField($user, $parentType, Field::ASSIGNED_USERS, Table::ACTION_READ)
            )
        ) {
            unset($data->{Note::DATA_ATTR_ADDED_ASSIGNED_USERS});
            unset($data->{Note::DATA_ATTR_REMOVED_ASSIGNED_USERS});
        }

        $note->setData($data);
    }

    private function applyCreate(Note $note, User $user, string $parentType): void
    {
        $data = clone $note->getData();
        $aclManager = $this->getAclManager($user);

        $statusFieldList = $this->getStatusFieldList($parentType, $data->{Note::DATA_ATTR_STATUS_FIELD} ?? null);

        if (!$aclManager) {
            unset($data->{Note::DATA_ATTR_STATUS_VALUE});
            unset($data->{Note::DATA_ATTR_STATUS_FIELD});
            unset($data->statusStyle); // Legacy.
        } else {
            foreach ($statusFieldList as $statusField) {
                if (!$aclManager->checkField($user, $parentType, $statusField, Table::ACTION_READ)) {
                    unset($data->{Note::DATA_ATTR_STATUS_VALUE});
                    unset($data->{Note::DATA_ATTR_STATUS_FIELD});
                    unset($data->statusStyle); // Legacy.

                    break;
                }
            }
        }

        if (
            (
                property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_ID) ||
                property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_NAME)
            ) &&
            (
                !$aclManager ||
                !$aclManager->checkField($user, $parentType, Field::ASSIGNED_USER, Table::ACTION_READ)
            )
        ) {
            unset($data->{Note::DATA_ATTR_ASSIGNED_USER_ID});
            unset($data->{Note::DATA_ATTR_ASSIGNED_USER_NAME});
        }

        $assignedUsersIdsAttr = Field::ASSIGNED_USERS . 'Ids';
        $assignedUsersNamesAttr = Field::ASSIGNED_USERS . 'Names';

        if (
            (
                property_exists($data, Note::DATA_ATTR_ASSIGNED_USERS) ||
                property_exists($data, $assignedUsersIdsAttr) ||
                property_exists($data, $assignedUsersNamesAttr)
            ) &&
            (
                !$aclManager ||
                !$aclManager->checkField($user, $parentType, Field::ASSIGNED_USERS, Table::ACTION_READ)
            )
        ) {
            unset($data->{Note::DATA_ATTR_ASSIGNED_USERS});
            unset($data->{$assignedUsersIdsAttr});
            unset($data->{$assignedUsersNamesAttr});
        }

        $note->setData($data);
    }

    /**
     * @param array<string, bool> $personReadCache
     * @param array<string, array<string, ?Entity>> $prefetchedPersons
     */
    private function applyEmail(
        Note $note,
        User $user,
        array &$personReadCache,
        array $prefetchedPersons,
    ): void {
        $data = clone $note->getData();

        if (
            !property_exists($data, Note::DATA_ATTR_PERSON_TYPE) &&
            !property_exists($data, Note::DATA_ATTR_PERSON_ID) &&
            !property_exists($data, Note::DATA_ATTR_PERSON_NAME)
        ) {
            return;
        }

        if ($user->isEffectiveAdmin()) {
            return;
        }

        $personEntityType = $data->{Note::DATA_ATTR_PERSON_TYPE} ?? null;
        $personEntityId = $data->{Note::DATA_ATTR_PERSON_ID} ?? null;

        if (!is_string($personEntityType) || $personEntityType === '') {
            unset($data->{Note::DATA_ATTR_PERSON_TYPE});
            unset($data->{Note::DATA_ATTR_PERSON_ID});
            unset($data->{Note::DATA_ATTR_PERSON_NAME});

            $note->setData($data);

            return;
        }

        $aclManager = $this->getAclManager($user);

        if (!$aclManager) {
            unset($data->{Note::DATA_ATTR_PERSON_TYPE});
            unset($data->{Note::DATA_ATTR_PERSON_ID});
            unset($data->{Note::DATA_ATTR_PERSON_NAME});

            $note->setData($data);

            return;
        }

        $hasReadAccess = $aclManager->tryCheck($user, $personEntityType, Table::ACTION_READ);

        if ($hasReadAccess) {
            if (!$this->entityManager->hasRepository($personEntityType)) {
                $hasReadAccess = false;
            } else if (is_string($personEntityId) && $personEntityId !== '') {
                $hasReadAccess = $this->checkPersonEntityReadAccess(
                    $user,
                    $aclManager,
                    $personEntityType,
                    $personEntityId,
                    $personReadCache,
                    $prefetchedPersons,
                );
            } else {
                $hasReadAccess = $aclManager->checkReadAll($user, $personEntityType);
            }
        }

        if (!$hasReadAccess) {
            unset($data->{Note::DATA_ATTR_PERSON_TYPE});
            unset($data->{Note::DATA_ATTR_PERSON_ID});
            unset($data->{Note::DATA_ATTR_PERSON_NAME});
        } else if (!$aclManager->checkField($user, $personEntityType, Field::NAME, Table::ACTION_READ)) {
            unset($data->{Note::DATA_ATTR_PERSON_NAME});
        }

        $note->setData($data);
    }

    /**
     * @param Note[] $notes
     * @return array<string, array<string, ?Entity>>
     */
    private function prefetchPersonEntities(array $notes, User $user): array
    {
        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];
        /** @var array<string, bool> $scopeReadCache */
        $scopeReadCache = [];
        /** @var array<string, bool> $hasRepoCache */
        $hasRepoCache = [];
        $aclManager = null;
        $aclManagerLoaded = false;

        foreach ($notes as $note) {
            $type = $note->getType();

            if ($type !== Note::TYPE_EMAIL_RECEIVED && $type !== Note::TYPE_EMAIL_SENT) {
                continue;
            }

            $data = $note->getData();
            $personEntityType = $data->{Note::DATA_ATTR_PERSON_TYPE} ?? null;
            $personEntityId = $data->{Note::DATA_ATTR_PERSON_ID} ?? null;

            if (
                !is_string($personEntityType) ||
                $personEntityType === '' ||
                !is_string($personEntityId) ||
                $personEntityId === ''
            ) {
                continue;
            }

            if (!$aclManagerLoaded) {
                $aclManager = $this->getAclManager($user);
                $aclManagerLoaded = true;
            }

            if ($aclManager === null) {
                return [];
            }

            if (!array_key_exists($personEntityType, $scopeReadCache)) {
                $scopeReadCache[$personEntityType] = $aclManager->tryCheck(
                    $user,
                    $personEntityType,
                    Table::ACTION_READ
                );
            }

            if (!$scopeReadCache[$personEntityType]) {
                continue;
            }

            if (!array_key_exists($personEntityType, $hasRepoCache)) {
                $hasRepoCache[$personEntityType] = $this->entityManager->hasRepository($personEntityType);
            }

            if (!$hasRepoCache[$personEntityType]) {
                continue;
            }

            $idsByType[$personEntityType][$personEntityId] = $personEntityId;
        }

        /** @var array<string, array<string, ?Entity>> $prefetched */
        $prefetched = [];

        foreach ($idsByType as $personEntityType => $idMap) {
            $ids = array_values($idMap);

            /** @var array<string, ?Entity> $map */
            $map = [];

            foreach ($ids as $id) {
                $map[$id] = null;
            }

            $rdbRepository = $this->getWithDeletedRDBRepository($personEntityType);

            if ($rdbRepository !== null) {
                foreach (array_chunk($ids, self::PREFETCH_CHUNK_SIZE) as $chunkIds) {
                    $query = SelectBuilder::create()
                        ->from($personEntityType)
                        ->where([Attribute::ID => $chunkIds])
                        ->withDeleted()
                        ->build();

                    try {
                        $collection = $rdbRepository
                            ->clone($query)
                            ->find();
                    } catch (RuntimeException) {
                        foreach ($chunkIds as $id) {
                            $map[$id] = $this->safeGetEntityById($personEntityType, $id);
                        }

                        continue;
                    }

                    foreach ($collection as $entity) {
                        $entityId = $entity->hasId() ? $entity->getId() : '';

                        if ($entityId !== '') {
                            $map[$entityId] = $entity;
                        }
                    }
                }

                $prefetched[$personEntityType] = $map;

                continue;
            }

            foreach ($ids as $id) {
                $map[$id] = $this->safeGetEntityById($personEntityType, $id);
            }

            $prefetched[$personEntityType] = $map;
        }

        return $prefetched;
    }

    /**
     * @param array<string, bool> $personReadCache
     * @param array<string, array<string, ?Entity>> $prefetchedPersons
     */
    private function checkPersonEntityReadAccess(
        User $user,
        AclManager $aclManager,
        string $personEntityType,
        string $personEntityId,
        array &$personReadCache,
        array $prefetchedPersons,
    ): bool {
        $cacheKey = $personEntityType . "\0" . $personEntityId;

        if (array_key_exists($cacheKey, $personReadCache)) {
            return $personReadCache[$cacheKey];
        }

        if (
            isset($prefetchedPersons[$personEntityType]) &&
            array_key_exists($personEntityId, $prefetchedPersons[$personEntityType])
        ) {
            $personEntity = $prefetchedPersons[$personEntityType][$personEntityId];
        } else {
            $personEntity = $this->loadPersonEntityWithDeleted($personEntityType, $personEntityId);
        }

        $hasReadAccess = $personEntity
            ? $aclManager->tryCheck($user, $personEntity, Table::ACTION_READ)
            : $aclManager->checkReadAll($user, $personEntityType);

        $personReadCache[$cacheKey] = $hasReadAccess;

        return $hasReadAccess;
    }

    private function loadPersonEntityWithDeleted(string $personEntityType, string $personEntityId): ?Entity
    {
        $rdbRepository = $this->getWithDeletedRDBRepository($personEntityType);

        if ($rdbRepository !== null) {
            $query = SelectBuilder::create()
                ->from($personEntityType)
                ->where([Attribute::ID => $personEntityId])
                ->withDeleted()
                ->build();

            try {
                return $rdbRepository
                    ->clone($query)
                    ->findOne();
            } catch (RuntimeException) {
                return $this->safeGetEntityById($personEntityType, $personEntityId);
            }
        }

        return $this->safeGetEntityById($personEntityType, $personEntityId);
    }

    /**
     * @return ?RDBRepository<Entity>
     */
    private function getWithDeletedRDBRepository(string $entityType): ?RDBRepository
    {
        try {
            $repository = $this->entityManager->getRepository($entityType);
        } catch (RuntimeException) {
            return null;
        }

        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        if (
            $repository instanceof RDBRepository &&
            !($entityDefs?->getParam('skipRebuild'))
        ) {
            return $repository;
        }

        return null;
    }

    private function safeGetEntityById(string $entityType, string $entityId): ?Entity
    {
        try {
            return $this->entityManager->getEntityById($entityType, $entityId);
        } catch (RuntimeException) {
            return null;
        }
    }

    private function getAclManager(User $user): ?AclManager
    {
        try {
            return $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            return null;
        }
    }

    /**
     * @return string[]
     */
    private function getStatusFieldList(string $parentType, mixed $dataField = null): array
    {
        $list = [];

        if (is_string($dataField) && $dataField !== '') {
            $list[] = $dataField;
        }

        $metaStatusField = $this->metadata->get("scopes.{$parentType}.statusField");

        if (is_string($metaStatusField) && $metaStatusField !== '') {
            $list[] = $metaStatusField;
        }

        return array_values(array_unique($list));
    }
}
