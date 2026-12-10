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
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\ObjectUtil;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use stdClass;

class AccessChecker
{
    /** @var string[] */
    private const array ENTITY_BOUND_TYPES = [
        Notification::TYPE_ASSIGN,
        Notification::TYPE_COLLABORATING,
        'EventAttendee',
        Notification::TYPE_EMAIL_RECEIVED,
        'EmailInbox',
    ];

    /** @var array<string, ?AclManager> */
    private array $aclManagerCache = [];
    /** @var array<string, ?Entity> */
    private array $entityCache = [];
    /** @var array<string, bool> */
    private array $scopeReadCache = [];
    /** @var array<string, bool> */
    private array $entityReadCache = [];
    /** @var array<string, bool> */
    private array $parentStreamCache = [];
    /** @var array<string, bool> */
    private array $noteAccessCache = [];
    /** @var array<string, bool> */
    private array $fieldReadCache = [];
    /** @var array<string, string[]> */
    private array $forbiddenAttributesCache = [];

    public function __construct(
        private EntityManager $entityManager,
        private Metadata $metadata,
        private UserAclManagerProvider $userAclManagerProvider,
    ) {}

    public function clearCache(): void
    {
        $this->aclManagerCache = [];
        $this->entityCache = [];
        $this->scopeReadCache = [];
        $this->entityReadCache = [];
        $this->parentStreamCache = [];
        $this->noteAccessCache = [];
        $this->fieldReadCache = [];
        $this->forbiddenAttributesCache = [];
    }

    public function check(User $user, Notification $notification, ?AclManager $aclManager = null): bool
    {
        $aclManager ??= $this->getAclManager($user);

        if (!$aclManager) {
            return false;
        }

        if ($notification->getType() === Notification::TYPE_ENTITY_REMOVED) {
            return $this->checkEntityRemoved($user, $notification, $aclManager);
        }

        if ($this->isNoteNotification($notification)) {
            return $this->checkNoteNotification($user, $notification, $aclManager);
        }

        return $this->checkOtherNotification($user, $notification, $aclManager);
    }

    public function checkNote(User $user, Note $note, ?AclManager $aclManager = null): bool
    {
        $aclManager ??= $this->getAclManager($user);

        if (!$aclManager) {
            return false;
        }

        return $this->checkNoteInternal($user, $note, $aclManager);
    }

    public function checkEntityRead(
        User $user,
        string $entityType,
        string $entityId,
        ?AclManager $aclManager = null,
    ): bool {
        $aclManager ??= $this->getAclManager($user);

        if (!$aclManager) {
            return false;
        }

        return $this->checkEntityReadInternal($user, $entityType, $entityId, $aclManager);
    }

    public function checkScopeRead(User $user, string $scope, ?AclManager $aclManager = null): bool
    {
        $aclManager ??= $this->getAclManager($user);

        if (!$aclManager) {
            return false;
        }

        return $this->checkScopeReadInternal($user, $scope, $aclManager);
    }

    public function checkFieldRead(
        User $user,
        string $scope,
        string $field,
        ?AclManager $aclManager = null,
    ): bool {
        $aclManager ??= $this->getAclManager($user);

        if (!$aclManager) {
            return false;
        }

        return $this->checkFieldReadInternal($user, $scope, $field, $aclManager);
    }

    public function checkEntityNameRead(
        User $user,
        string $scope,
        ?AclManager $aclManager = null,
    ): bool {
        $aclManager ??= $this->getAclManager($user);

        if (!$aclManager) {
            return false;
        }

        return $this->checkEntityNameReadInternal($user, $scope, $aclManager);
    }

    /**
     * @return string[]
     */
    public function getScopeForbiddenAttributeList(
        User $user,
        string $scope,
        ?AclManager $aclManager = null,
    ): array {
        $aclManager ??= $this->getAclManager($user);

        if (!$aclManager) {
            return [];
        }

        $key = $this->getContextKey($user, $aclManager) . ':' . $scope;

        if (!array_key_exists($key, $this->forbiddenAttributesCache)) {
            $this->forbiddenAttributesCache[$key] = $aclManager->getScopeForbiddenAttributeList($user, $scope);
        }

        return $this->forbiddenAttributesCache[$key];
    }

    public function getLoadedNote(string $noteId): ?Note
    {
        return $this->loadNote($noteId);
    }

    public function getLoadedEntity(string $entityType, string $entityId): ?Entity
    {
        return $this->loadEntity($entityType, $entityId);
    }

    /**
     * Scrubs field-level forbidden names and raw snapshot attributes from a Notification before API output.
     */
    public function sanitizeNotificationOutput(
        Notification $entity,
        User $user,
        ?AclManager $aclManager = null,
    ): void {
        $aclManager ??= $this->getAclManager($user);

        if (!$aclManager) {
            $entity->set(Notification::FIELD_RELATED_PARENT . 'Name', null);
            $entity->set('relatedName', null);
            $entity->set('createdByName', null);
            $entity->set('data', (object) []);

            return;
        }

        $relatedParentType = $entity->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $canReadRelatedParentName = true;

        if (is_string($relatedParentType) && $relatedParentType !== '') {
            $canReadRelatedParentName = $this->checkEntityNameReadInternal(
                $user,
                $relatedParentType,
                $aclManager,
            );

            if (!$canReadRelatedParentName) {
                $entity->set(Notification::FIELD_RELATED_PARENT . 'Name', null);
            }
        }

        $relatedType = $entity->get(Notification::ATTR_RELATED_TYPE);
        $rawData = $entity->getData();
        $dataEntityTypeFromRaw = $rawData instanceof stdClass ? ($rawData->entityType ?? null) : null;

        if (is_string($relatedType) && $relatedType !== '' && $relatedType !== Note::ENTITY_TYPE) {
            if (!$this->checkEntityNameReadInternal($user, $relatedType, $aclManager)) {
                $entity->set('relatedName', null);
            }
        } elseif ($relatedType !== Note::ENTITY_TYPE && $entity->get('relatedName') !== null) {
            if (
                !is_string($dataEntityTypeFromRaw) ||
                $dataEntityTypeFromRaw === '' ||
                $dataEntityTypeFromRaw === Note::ENTITY_TYPE ||
                !$this->checkEntityNameReadInternal($user, $dataEntityTypeFromRaw, $aclManager)
            ) {
                $entity->set('relatedName', null);
            }
        }

        $createdById = $entity->get('createdById');
        $canReadCreatedByName = false;

        if (is_string($createdById) && $createdById !== '') {
            if ($createdById === $user->getId()) {
                $canReadCreatedByName = true;
            } else {
                $canReadCreatedByName =
                    $this->checkEntityReadInternal($user, User::ENTITY_TYPE, $createdById, $aclManager) &&
                    $this->checkFieldReadInternal($user, User::ENTITY_TYPE, Field::NAME, $aclManager);
            }
        } elseif (
            $user->isEffectiveAdmin() ||
            (
                $aclManager->getLevel($user, User::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL &&
                $this->checkFieldReadInternal($user, User::ENTITY_TYPE, Field::NAME, $aclManager)
            )
        ) {
            $canReadCreatedByName = true;
        }

        if (!$canReadCreatedByName) {
            $entity->set('createdByName', null);
        }

        if (!$rawData instanceof stdClass) {
            return;
        }

        $data = ObjectUtil::clone($rawData);
        $dataModified = false;

        if (property_exists($data, 'relatedName')) {
            $dataEntityType = $data->entityType ?? null;
            $relatedNameScope = null;

            if (is_string($relatedType) && $relatedType !== '' && $relatedType !== Note::ENTITY_TYPE) {
                $relatedNameScope = $relatedType;
            } elseif (is_string($dataEntityType) && $dataEntityType !== '' && $dataEntityType !== Note::ENTITY_TYPE) {
                $relatedNameScope = $dataEntityType;
            }

            $canReadDataRelatedName =
                $relatedNameScope !== null &&
                $this->checkEntityNameReadInternal($user, $relatedNameScope, $aclManager);

            if (
                $canReadDataRelatedName &&
                is_string($dataEntityType) &&
                $dataEntityType !== '' &&
                $dataEntityType !== Note::ENTITY_TYPE &&
                $dataEntityType !== $relatedNameScope
            ) {
                $canReadDataRelatedName = $this->checkEntityNameReadInternal($user, $dataEntityType, $aclManager);
            }

            if (!$canReadDataRelatedName) {
                unset($data->relatedName);
                $dataModified = true;
            }
        }

        if (!$canReadCreatedByName && property_exists($data, 'createdByName')) {
            unset($data->createdByName);
            $dataModified = true;
        }

        if (property_exists($data, 'userName')) {
            $dataUserId = $data->userId ?? null;
            $canReadDataUserName = false;

            if (is_string($dataUserId) && $dataUserId !== '') {
                $canReadDataUserName = $dataUserId === $user->getId() || (
                    $this->checkEntityReadInternal($user, User::ENTITY_TYPE, $dataUserId, $aclManager) &&
                    $this->checkFieldReadInternal($user, User::ENTITY_TYPE, Field::NAME, $aclManager)
                );
            }

            if (!$canReadDataUserName) {
                unset($data->userName);
                $dataModified = true;
            }
        }

        if (property_exists($data, 'entityName')) {
            $dataEntityType = $data->entityType ?? null;
            $entityNameScope = is_string($dataEntityType) && $dataEntityType !== ''
                ? $dataEntityType
                : (is_string($relatedParentType) && $relatedParentType !== '' ? $relatedParentType : null);

            $canReadEntityName = $entityNameScope !== null &&
                $this->checkEntityNameReadInternal($user, $entityNameScope, $aclManager);

            if (!$canReadEntityName || !$canReadRelatedParentName) {
                unset($data->entityName);
                $dataModified = true;
            }
        }

        if (property_exists($data, 'emailName')) {
            if (!$this->checkEntityNameReadInternal($user, Email::ENTITY_TYPE, $aclManager)) {
                unset($data->emailName);
                $dataModified = true;
            }
        }

        if (
            property_exists($data, 'personEntityName') ||
            property_exists($data, 'personEntityType') ||
            property_exists($data, 'personEntityId')
        ) {
            $personType = $data->personEntityType ?? null;
            $personId = $data->personEntityId ?? null;
            $canReadPerson =
                $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'from', $aclManager) &&
                $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'fromName', $aclManager) &&
                is_string($personType) &&
                $personType !== '' &&
                is_string($personId) &&
                $personId !== '' &&
                $this->checkEntityReadInternal($user, $personType, $personId, $aclManager) &&
                $this->checkEntityNameReadInternal($user, $personType, $aclManager);

            if (!$canReadPerson) {
                unset($data->personEntityName, $data->personEntityType, $data->personEntityId);
                $dataModified = true;
            }
        }

        if (property_exists($data, 'fromString')) {
            $canReadFromString =
                $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'from', $aclManager) &&
                $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'fromString', $aclManager);

            if (!$canReadFromString) {
                unset($data->fromString);
                $dataModified = true;
            }
        }

        if ($dataModified) {
            $entity->set('data', $data);
        }
    }

    public function isNoteNotification(Notification $notification): bool
    {
        $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);

        if ($relatedType === Note::ENTITY_TYPE) {
            return true;
        }

        return in_array($notification->getType(), [
            Notification::TYPE_NOTE,
            Notification::TYPE_MENTION_IN_POST,
            Notification::TYPE_USER_REACTION,
        ], true);
    }

    public function getNoteId(Notification $notification): ?string
    {
        $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);
        $relatedId = $notification->get(Notification::ATTR_RELATED_ID);

        if ($relatedType === Note::ENTITY_TYPE && is_string($relatedId) && $relatedId !== '') {
            return $relatedId;
        }

        $data = $notification->getData();
        $noteId = $data !== null ? ($data->noteId ?? null) : null;

        return is_string($noteId) && $noteId !== '' ? $noteId : null;
    }

    /**
     * Returns true only when the notification references a Note whose DB row is genuinely missing.
     */
    public function isNoteMissing(Notification $notification): bool
    {
        if (!$this->isNoteNotification($notification)) {
            return false;
        }

        $noteId = $this->getNoteId($notification);

        if ($noteId === null) {
            return false;
        }

        return $this->loadNote($noteId) === null;
    }

    private function checkEntityRemoved(User $user, Notification $notification, AclManager $aclManager): bool
    {
        $checkedAny = false;

        $data = $notification->getData();
        $dataEntityType = $data !== null ? ($data->entityType ?? null) : null;

        if (is_string($dataEntityType) && $dataEntityType !== '') {
            $checkedAny = true;

            if (!$this->checkScopeReadInternal($user, $dataEntityType, $aclManager)) {
                return false;
            }
        }

        $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);

        if (is_string($relatedType) && $relatedType !== '') {
            $checkedAny = true;

            if (!$this->checkScopeReadInternal($user, $relatedType, $aclManager)) {
                return false;
            }
        }

        $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);

        if (is_string($relatedParentType) && $relatedParentType !== '') {
            $checkedAny = true;

            if (!$this->checkScopeReadInternal($user, $relatedParentType, $aclManager)) {
                return false;
            }
        }

        return $checkedAny;
    }

    private function checkNoteNotification(User $user, Notification $notification, AclManager $aclManager): bool
    {
        $noteId = $this->getNoteId($notification);

        if ($noteId === null) {
            return false;
        }

        $note = $this->loadNote($noteId);

        if ($note === null) {
            return false;
        }

        if (!$this->checkNoteInternal($user, $note, $aclManager)) {
            return false;
        }

        $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $relatedParentId = $notification->get(Notification::ATTR_RELATED_PARENT_ID);

        if (is_string($relatedParentType) && $relatedParentType !== '') {
            if (!is_string($relatedParentId) || $relatedParentId === '') {
                return false;
            }

            if ($this->metadata->get(['scopes', $relatedParentType, 'stream'])) {
                if (!$this->checkParentStreamInternal($user, $relatedParentType, $relatedParentId, $aclManager)) {
                    return false;
                }
            } elseif (!$this->checkEntityReadInternal($user, $relatedParentType, $relatedParentId, $aclManager)) {
                return false;
            }
        }

        return true;
    }

    private function checkOtherNotification(User $user, Notification $notification, AclManager $aclManager): bool
    {
        $checkedAny = false;
        $type = $notification->getType();

        $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);
        $relatedId = $notification->get(Notification::ATTR_RELATED_ID);

        if (is_string($relatedType) && $relatedType !== '') {
            if (!is_string($relatedId) || $relatedId === '') {
                return false;
            }

            $checkedAny = true;

            if (!$this->checkEntityReadInternal($user, $relatedType, $relatedId, $aclManager)) {
                return false;
            }
        }

        $data = $notification->getData();
        $dataEntityType = $data !== null ? ($data->entityType ?? null) : null;
        $dataEntityId = $data !== null ? ($data->entityId ?? null) : null;

        if (is_string($dataEntityType) && $dataEntityType !== '') {
            if (!is_string($dataEntityId) || $dataEntityId === '') {
                return false;
            }

            $checkedAny = true;

            if (!$this->checkEntityReadInternal($user, $dataEntityType, $dataEntityId, $aclManager)) {
                return false;
            }
        }

        if (in_array($type, [Notification::TYPE_EMAIL_RECEIVED, 'EmailInbox'], true)) {
            $dataEmailId = $data !== null ? ($data->emailId ?? null) : null;

            if (is_string($dataEmailId) && $dataEmailId !== '') {
                $checkedAny = true;

                if (!$this->checkEntityReadInternal($user, Email::ENTITY_TYPE, $dataEmailId, $aclManager)) {
                    return false;
                }
            }
        }

        $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $relatedParentId = $notification->get(Notification::ATTR_RELATED_PARENT_ID);

        if (is_string($relatedParentType) && $relatedParentType !== '') {
            if (!is_string($relatedParentId) || $relatedParentId === '') {
                return false;
            }

            $checkedAny = true;

            if (!$this->checkEntityReadInternal($user, $relatedParentType, $relatedParentId, $aclManager)) {
                return false;
            }
        }

        if (!$checkedAny && is_string($type) && in_array($type, self::ENTITY_BOUND_TYPES, true)) {
            return false;
        }

        return true;
    }

    private function checkNoteInternal(User $user, Note $note, AclManager $aclManager): bool
    {
        $cacheKey = $note->hasId() ?
            $this->getContextKey($user, $aclManager) . ':' . $note->getId() :
            null;

        if ($cacheKey !== null && array_key_exists($cacheKey, $this->noteAccessCache)) {
            return $this->noteAccessCache[$cacheKey];
        }

        $allowed = $this->evaluateNoteAccess($user, $note, $aclManager);

        if ($cacheKey !== null) {
            $this->noteAccessCache[$cacheKey] = $allowed;
        }

        return $allowed;
    }

    private function evaluateNoteAccess(User $user, Note $note, AclManager $aclManager): bool
    {
        if ($user->isPortal() && $note->isInternal()) {
            return false;
        }

        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();

        if ($relatedType !== null && $relatedType !== '') {
            if ($relatedId === null || $relatedId === '') {
                return false;
            }

            if (!$this->checkEntityReadInternal($user, $relatedType, $relatedId, $aclManager)) {
                return false;
            }
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();

        if ($parentType !== null && $parentType !== '') {
            if ($parentId === null || $parentId === '') {
                return false;
            }

            if (!$this->checkParentStreamInternal($user, $parentType, $parentId, $aclManager)) {
                return false;
            }

            // Parent stream & related read already verified using cached entities;
            // checking scope-level Note read avoids redundant uncached $note->getParent()/$note->getRelated() queries.
            return $this->checkScopeReadInternal($user, Note::ENTITY_TYPE, $aclManager);
        }

        return $aclManager->tryCheck($user, $note, Table::ACTION_READ);
    }

    private function checkParentStreamInternal(
        User $user,
        string $parentType,
        string $parentId,
        AclManager $aclManager,
    ): bool {
        $contextKey = $this->getContextKey($user, $aclManager);
        $key = $contextKey . ':' . $parentType . ':' . $parentId;

        if (array_key_exists($key, $this->parentStreamCache)) {
            return $this->parentStreamCache[$key];
        }

        if (
            !$this->metadata->get(['scopes', $parentType, 'stream']) ||
            !$this->entityManager->hasRepository($parentType)
        ) {
            $this->parentStreamCache[$key] = false;

            return false;
        }

        $parent = $this->loadEntity($parentType, $parentId);

        if ($parent === null) {
            $this->parentStreamCache[$key] = false;

            return false;
        }

        if (!array_key_exists($key, $this->entityReadCache)) {
            $this->entityReadCache[$key] = $aclManager->tryCheck($user, $parent, Table::ACTION_READ);
        }

        $allowed =
            $this->entityReadCache[$key] &&
            $aclManager->tryCheck($user, $parent, Table::ACTION_STREAM);

        $this->parentStreamCache[$key] = $allowed;

        return $allowed;
    }

    private function checkEntityReadInternal(
        User $user,
        string $entityType,
        string $entityId,
        AclManager $aclManager,
    ): bool {
        $key = $this->getContextKey($user, $aclManager) . ':' . $entityType . ':' . $entityId;

        if (array_key_exists($key, $this->entityReadCache)) {
            return $this->entityReadCache[$key];
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            $this->entityReadCache[$key] = false;

            return false;
        }

        $entity = $this->loadEntity($entityType, $entityId);

        $allowed =
            $entity !== null &&
            $aclManager->tryCheck($user, $entity, Table::ACTION_READ);

        $this->entityReadCache[$key] = $allowed;

        return $allowed;
    }

    private function checkScopeReadInternal(User $user, string $scope, AclManager $aclManager): bool
    {
        $key = $this->getContextKey($user, $aclManager) . ':' . $scope;

        if (array_key_exists($key, $this->scopeReadCache)) {
            return $this->scopeReadCache[$key];
        }

        $allowed = $aclManager->tryCheck($user, $scope, Table::ACTION_READ);

        $this->scopeReadCache[$key] = $allowed;

        return $allowed;
    }

    private function checkFieldReadInternal(
        User $user,
        string $scope,
        string $field,
        AclManager $aclManager,
    ): bool {
        $key = $this->getContextKey($user, $aclManager) . ':' . $scope . ':' . $field;

        if (array_key_exists($key, $this->fieldReadCache)) {
            return $this->fieldReadCache[$key];
        }

        $allowed = $aclManager->checkField($user, $scope, $field);

        $this->fieldReadCache[$key] = $allowed;

        return $allowed;
    }

    private function checkEntityNameReadInternal(
        User $user,
        string $scope,
        AclManager $aclManager,
    ): bool {
        if (!$this->checkFieldReadInternal($user, $scope, Field::NAME, $aclManager)) {
            return false;
        }

        if ($scope === Email::ENTITY_TYPE) {
            return $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'subject', $aclManager);
        }

        return true;
    }

    private function loadNote(string $noteId): ?Note
    {
        $entity = $this->loadEntity(Note::ENTITY_TYPE, $noteId);

        return $entity instanceof Note ? $entity : null;
    }

    private function loadEntity(string $entityType, string $entityId): ?Entity
    {
        $key = $entityType . ':' . $entityId;

        if (!array_key_exists($key, $this->entityCache)) {
            if (!$this->entityManager->hasRepository($entityType)) {
                $this->entityCache[$key] = null;
            } else {
                $this->entityCache[$key] = $this->entityManager->getEntityById($entityType, $entityId);
            }
        }

        return $this->entityCache[$key];
    }

    private function getAclManager(User $user): ?AclManager
    {
        $key = $this->getUserKey($user);

        if (!array_key_exists($key, $this->aclManagerCache)) {
            try {
                $this->aclManagerCache[$key] = $this->userAclManagerProvider->get($user);
            } catch (NotAvailable) {
                $this->aclManagerCache[$key] = null;
            }
        }

        return $this->aclManagerCache[$key];
    }

    private function getContextKey(User $user, AclManager $aclManager): string
    {
        return $this->getUserKey($user) . '#' . spl_object_id($aclManager);
    }

    private function getUserKey(User $user): string
    {
        $base = $user->hasId() ? $user->getId() : spl_object_hash($user);
        $portalId = $user->getPortalId();
        $scopes = $user->getScopes();

        if ($portalId !== null && $portalId !== '') {
            $base .= '@p:' . $portalId;
        }

        if ($scopes !== null) {
            $sorted = $scopes;
            sort($sorted);
            $base .= '@s:' . implode(',', $sorted);
        }

        return $base;
    }
}
