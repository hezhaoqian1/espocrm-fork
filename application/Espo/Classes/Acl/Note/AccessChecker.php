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

namespace Espo\Classes\Acl\Note;

use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Name\Field;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\Core\Acl\AccessEntityCREDChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Traits\DefaultAccessCheckerDependency;
use Espo\Core\AclManager;
use Espo\Core\Di\MetadataAware;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;

use DateTime;
use Exception;
use PDO;

/**
 * @implements AccessEntityCREDChecker<Note>
 */
class AccessChecker implements AccessEntityCREDChecker, MetadataAware
{
    use DefaultAccessCheckerDependency;

    private const string EDIT_PERIOD = '7 days';
    private const string DELETE_PERIOD = '1 month';

    private ?Metadata $metadata = null;

    public function __construct(
        private DefaultAccessChecker $defaultAccessChecker,
        private AclManager $aclManager,
        private EntityManager $entityManager,
        private Config $config,
    ) {}

    public function setMetadata(Metadata $metadata): void
    {
        $this->metadata = $metadata;
    }

    /**
     * @param Note $entity
     */
    public function checkEntityCreate(User $user, Entity $entity, ScopeData $data): bool
    {
        $parentId = $entity->getParentId();
        $parentType = $entity->getParentType();
        $hasParentId = is_string($parentId) && $parentId !== '';
        $hasParentType = is_string($parentType) && $parentType !== '';

        if (!$hasParentId && !$hasParentType) {
            return true;
        }

        if (!$hasParentId || !$hasParentType || !$this->isValidRdbParentType($parentType)) {
            return false;
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if (
            $parent &&
            $this->aclManager->tryCheck($user, $parent, Table::ACTION_READ) &&
            $this->aclManager->tryCheck($user, $parent, Table::ACTION_STREAM)
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param Note $entity
     */
    public function checkEntityRead(User $user, Entity $entity, ScopeData $data): bool
    {
        if ($user->isSuperAdmin() && $user->isEffectiveAdmin() && !$user->isPortal()) {
            return true;
        }

        $entity = $this->hydrateNoteForAcl($entity);

        if ($entity === null) {
            return false;
        }

        $noteType = $entity->getType();
        $dataEmailId = $entity->getData()->emailId ?? null;
        $hasDataEmailId = is_string($dataEmailId) && $dataEmailId !== '';
        $isEmailBacked =
            $noteType === Note::TYPE_EMAIL_SENT ||
            $noteType === Note::TYPE_EMAIL_RECEIVED ||
            $entity->getRelatedType() === Email::ENTITY_TYPE ||
            $hasDataEmailId;

        if ($isEmailBacked) {
            if (!$this->checkEmailNoteRead($user, $entity)) {
                return false;
            }
        }

        if ($entity->getRelatedType() !== Email::ENTITY_TYPE) {
            if (!$this->checkGenericNoteRelatedRead($user, $entity)) {
                return false;
            }
        }

        $parentId = $entity->getParentId();
        $parentType = $entity->getParentType();
        $hasParentId = is_string($parentId) && $parentId !== '';
        $hasParentType = is_string($parentType) && $parentType !== '';

        if ($hasParentId || $hasParentType) {
            if (!$hasParentId || !$hasParentType || !$this->isValidRdbParentType($parentType)) {
                return false;
            }

            $parent = $this->entityManager->getEntityById($parentType, $parentId);

            if (!$parent) {
                return false;
            }

            if (!$this->aclManager->tryCheck($user, $parent, Table::ACTION_READ)) {
                return false;
            }

            if ($user->isEffectiveAdmin() && !$user->isPortal()) {
                return true;
            }

            return $this->aclManager->tryCheck($user, $parent, Table::ACTION_STREAM);
        }

        if ($noteType !== Note::TYPE_POST) {
            return false;
        }

        $creatorId = $this->resolveCreatorId($entity);

        if ($creatorId === $user->getId()) {
            return true;
        }

        if ($user->isEffectiveAdmin() && !$user->isPortal()) {
            $targetType = $entity->getTargetType();

            if ($targetType === Note::TARGET_SELF) {
                if ($creatorId === null) {
                    return false;
                }

                $creator = $this->entityManager->getEntityById(User::ENTITY_TYPE, $creatorId);

                return $creator !== null && $this->aclManager->tryCheck($user, $creator, Table::ACTION_READ);
            }

            if ($targetType === Note::TARGET_USERS) {
                $targetUserIds = $this->getAllTargetUserIds($entity);

                if (in_array($user->getId(), $targetUserIds, true)) {
                    return true;
                }

                if ($creatorId === null) {
                    return false;
                }

                $creator = $this->entityManager->getEntityById(User::ENTITY_TYPE, $creatorId);

                if ($creator === null || !$this->aclManager->tryCheck($user, $creator, Table::ACTION_READ)) {
                    return false;
                }

                if ($targetUserIds === []) {
                    return false;
                }

                foreach ($targetUserIds as $targetUserId) {
                    $targetUser = $this->entityManager->getEntityById(User::ENTITY_TYPE, $targetUserId);

                    if ($targetUser === null || !$this->aclManager->tryCheck($user, $targetUser, Table::ACTION_READ)) {
                        return false;
                    }
                }

                return true;
            }

            if ($targetType === Note::TARGET_ALL) {
                return $entity->isGlobal();
            }

            if ($targetType === Note::TARGET_TEAMS) {
                return $entity->getLinkMultipleIdList(Field::TEAMS) !== [];
            }

            if ($targetType === Note::TARGET_PORTALS) {
                return $entity->getLinkMultipleIdList('portals') !== [];
            }

            return false;
        }

        if ($entity->getTargetType() === Note::TARGET_ALL) {
            return $entity->isGlobal() && !$user->isPortal() && !$user->isApi();
        }

        if ($entity->getTargetType() === Note::TARGET_TEAMS) {
            $targetTeamIdList = $entity->getLinkMultipleIdList(Field::TEAMS);

            foreach ($user->getTeamIdList() as $teamId) {
                if (in_array($teamId, $targetTeamIdList, true)) {
                    return true;
                }
            }

            return false;
        }

        if ($entity->getTargetType() === Note::TARGET_USERS) {
            return in_array($user->getId(), $entity->getLinkMultipleIdList('users'), true);
        }

        if ($entity->getTargetType() === Note::TARGET_PORTALS) {
            return !$user->isPortal() &&
                $this->aclManager->getPermissionLevel($user, Permission::PORTAL) === Table::LEVEL_YES &&
                $entity->getLinkMultipleIdList('portals') !== [];
        }

        return false;
    }

    private function checkEmailNoteRead(User $user, Note $note): bool
    {
        if (
            !$this->aclManager->tryCheck($user, Email::ENTITY_TYPE, Table::ACTION_READ) ||
            !$this->isValidRdbParentType(Email::ENTITY_TYPE)
        ) {
            return false;
        }

        $emailIdList = [];

        if ($note->getRelatedType() === Email::ENTITY_TYPE) {
            $relatedId = $note->getRelatedId();

            if (is_string($relatedId) && $relatedId !== '') {
                $emailIdList[$relatedId] = true;
            }
        }

        $dataEmailId = $note->getData()->emailId ?? null;

        if (is_string($dataEmailId) && $dataEmailId !== '') {
            $emailIdList[$dataEmailId] = true;
        }

        if ($emailIdList === []) {
            return $this->aclManager->getLevel($user, Email::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL;
        }

        foreach (array_map('strval', array_keys($emailIdList)) as $emailId) {
            $email = $this->entityManager->getEntityById(Email::ENTITY_TYPE, $emailId);

            if (!$email || !$this->aclManager->tryCheck($user, $email, Table::ACTION_READ)) {
                return false;
            }
        }

        return true;
    }

    private function checkGenericNoteRelatedRead(User $user, Note $entity): bool
    {
        $relatedId = $entity->getRelatedId();
        $relatedType = $entity->getRelatedType();
        $hasRelatedId = is_string($relatedId) && $relatedId !== '';
        $hasRelatedType = is_string($relatedType) && $relatedType !== '';

        if (!$hasRelatedId && !$hasRelatedType) {
            return true;
        }

        if (!$hasRelatedId || !$hasRelatedType || !$this->isValidRdbParentType($relatedType)) {
            return false;
        }

        $related = $this->entityManager->getEntityById($relatedType, $relatedId);

        if ($related) {
            return $this->aclManager->tryCheck($user, $related, Table::ACTION_READ);
        }

        $repo = $this->entityManager->getRepository($relatedType);

        if (!$repo instanceof RDBRepository) {
            return false;
        }

        $deletedRelated = $repo
            ->clone(
                SelectBuilder::create()
                    ->from($relatedType)
                    ->where([Attribute::ID => $relatedId])
                    ->withDeleted()
                    ->build()
            )
            ->findOne();

        if ($deletedRelated) {
            return $this->aclManager->tryCheck($user, $deletedRelated, Table::ACTION_READ);
        }

        if ($relatedType === User::ENTITY_TYPE) {
            return false;
        }

        $isSuperAdmin = $user->isSuperAdmin() && $user->isEffectiveAdmin() && !$user->isPortal();

        if (
            !$isSuperAdmin &&
            (
                $this->hasMandatoryAccessControlFilter($relatedType, $user) ||
                $this->hasCustomAccessChecker($relatedType, $user)
            )
        ) {
            return false;
        }

        return $this->aclManager->tryCheck($user, $relatedType, Table::ACTION_READ) &&
            $this->aclManager->getLevel($user, $relatedType, Table::ACTION_READ) === Table::LEVEL_ALL;
    }

    private function hasMandatoryAccessControlFilter(string $entityType, User $user): bool
    {
        if ($this->metadata === null) {
            return true;
        }

        $allFilterKey = $user->isPortal() ? 'portalAll' : 'all';
        $resolverKey = $user->isPortal()
            ? 'portalAccessControlFilterResolverClassName'
            : 'accessControlFilterResolverClassName';

        return !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'mandatory'])) ||
            !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', $allFilterKey])) ||
            !empty($this->metadata->get(['selectDefs', $entityType, $resolverKey]));
    }

    private function hasCustomAccessChecker(string $entityType, User $user): bool
    {
        if ($this->metadata === null) {
            return true;
        }

        $checkerKey = $user->isPortal() ? 'portalAccessCheckerClassName' : 'accessCheckerClassName';

        return !empty($this->metadata->get(['aclDefs', $entityType, $checkerKey]));
    }

    /**
     * @param Note $entity
     */
    public function checkEntityEdit(User $user, Entity $entity, ScopeData $data): bool
    {
        if ($user->isEffectiveAdmin() && !$user->isPortal()) {
            if ($user->isSuperAdmin()) {
                return true;
            }

            return $this->canRegularAdminModifyNote($user, $entity, $data);
        }

        $hydrated = $this->hydrateNoteForAcl($entity, true);

        if ($hydrated === null) {
            return false;
        }

        $entity = $hydrated;

        if (!$this->defaultAccessChecker->checkEntityEdit($user, $entity, $data)) {
            return false;
        }

        if (!$this->aclManager->checkOwnershipOwn($user, $entity)) {
            return false;
        }

        if (!$this->checkEntityRead($user, $entity, $data)) {
            return false;
        }

        $createdAt = $entity->get(Field::CREATED_AT);

        if (!$createdAt) {
            return !$entity->hasId() || $entity->getId() === '';
        }

        $noteEditThresholdPeriod =
            '-' .  $this->config->get('noteEditThresholdPeriod', self::EDIT_PERIOD);

        $dt = new DateTime();

        $dt->modify($noteEditThresholdPeriod);

        try {
            if ($dt->format('U') > (new DateTime($createdAt))->format('U')) {
                return false;
            }
        } catch (Exception) {
            return false;
        }

        return true;
    }

    /**
     * @param Note $entity
     */
    public function checkEntityDelete(User $user, Entity $entity, ScopeData $data): bool
    {
        if ($user->isEffectiveAdmin() && !$user->isPortal()) {
            if ($user->isSuperAdmin()) {
                return true;
            }

            return $this->canRegularAdminModifyNote($user, $entity, $data);
        }

        $hydrated = $this->hydrateNoteForAcl($entity, true);

        if ($hydrated === null) {
            return false;
        }

        $entity = $hydrated;

        if (!$this->defaultAccessChecker->checkEntityDelete($user, $entity, $data)) {
            return false;
        }

        if (!$this->aclManager->checkOwnershipOwn($user, $entity)) {
            return false;
        }

        if (!$this->checkEntityRead($user, $entity, $data)) {
            return false;
        }

        $createdAt = $entity->get(Field::CREATED_AT);

        if (!$createdAt) {
            return !$entity->hasId() || $entity->getId() === '';
        }

        $deleteThresholdPeriod =
            '-' . $this->config->get('noteDeleteThresholdPeriod', self::DELETE_PERIOD);

        $dt = new DateTime();

        $dt->modify($deleteThresholdPeriod);

        try {
            if ($dt->format('U') > (new DateTime($createdAt))->format('U')) {
                return false;
            }
        } catch (Exception) {
            return false;
        }

        return true;
    }

    private function canRegularAdminModifyNote(User $user, Note $entity, ScopeData $data): bool
    {
        $hydrated = $this->hydrateNoteForAcl($entity, true);

        if ($hydrated === null) {
            return false;
        }

        if (
            (
                !$hydrated->has(Note::FIELD_TYPE) ||
                !$hydrated->has('targetType') ||
                !$hydrated->has('parentId') ||
                !$hydrated->has('parentType') ||
                !$hydrated->has('relatedId') ||
                !$hydrated->has('relatedType') ||
                !$hydrated->has('isInternal') ||
                !$hydrated->has('isGlobal') ||
                !$hydrated->has('data') ||
                !$hydrated->has('createdById')
            ) &&
            $hydrated->hasId() &&
            $hydrated->getId() !== ''
        ) {
            $loaded = $this->entityManager->getEntityById(Note::ENTITY_TYPE, $hydrated->getId());

            if (!$loaded instanceof Note) {
                return false;
            }

            $hydrated = $loaded;
        }

        if (!$this->checkEntityRead($user, $hydrated, $data)) {
            return false;
        }

        $parentId = $hydrated->getParentId();
        $parentType = $hydrated->getParentType();
        $hasParent = is_string($parentId) && $parentId !== '' && is_string($parentType) && $parentType !== '';
        $creatorId = $this->resolveCreatorId($hydrated);
        $noteType = $hydrated->getType();
        $isPostOrUnknownType = $noteType === null || $noteType === '' || $noteType === Note::TYPE_POST;

        if ($creatorId === null) {
            if (!$hasParent || $isPostOrUnknownType) {
                return false;
            }
        } elseif ($creatorId !== $user->getId()) {
            $creator = $this->entityManager->getEntityById(User::ENTITY_TYPE, $creatorId);

            if ($creator === null) {
                return false;
            }

            if ($creator->isSystem()) {
                if (!$hasParent || $isPostOrUnknownType) {
                    return false;
                }
            } elseif (!$this->aclManager->tryCheck($user, $creator, Table::ACTION_READ)) {
                return false;
            }
        }

        if (!$hasParent && $isPostOrUnknownType) {
            $targetType = $hydrated->getTargetType();

            if (!is_string($targetType) || $targetType === '') {
                return false;
            }

            if ($targetType === Note::TARGET_USERS) {
                $targetUserIds = $this->getAllTargetUserIds($hydrated);

                if ($targetUserIds === []) {
                    return false;
                }

                foreach ($targetUserIds as $targetUserId) {
                    if ($targetUserId === $user->getId()) {
                        continue;
                    }

                    $targetUser = $this->entityManager->getEntityById(User::ENTITY_TYPE, $targetUserId);

                    if ($targetUser === null || !$this->aclManager->tryCheck($user, $targetUser, Table::ACTION_READ)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private function resolveCreatorId(Note $entity): ?string
    {
        $creatorId = $entity->getCreatedById();

        if (is_string($creatorId) && $creatorId !== '') {
            return $creatorId;
        }

        if (!$entity->has('createdById') && $entity->hasId() && $entity->getId() !== '') {
            $loaded = $this->entityManager->getEntityById(Note::ENTITY_TYPE, $entity->getId());

            if ($loaded instanceof Note) {
                $loadedCreatorId = $loaded->getCreatedById();

                return is_string($loadedCreatorId) && $loadedCreatorId !== '' ? $loadedCreatorId : null;
            }
        }

        return null;
    }

    /**
     * Collect all non-deleted recipient user IDs including soft-deleted User rows
     * (which getLinkMultipleIdList('users') omits via user.deleted = 0).
     *
     * @return string[]
     */
    private function getAllTargetUserIds(Note $entity): array
    {
        /** @var array<string, true> $idMap */
        $idMap = [];

        foreach ($entity->getLinkMultipleIdList('users') as $uid) {
            if ($uid !== '') {
                $idMap[$uid] = true;
            }
        }

        if ($entity->hasId() && $entity->getId() !== '') {
            $select = SelectBuilder::create()
                ->from('NoteUser')
                ->select(['userId'])
                ->where([
                    'noteId' => $entity->getId(),
                    Attribute::DELETED => false,
                ])
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($select);

            while (is_array($row = $sth->fetch(PDO::FETCH_NUM))) {
                $uid = $row[0] ?? null;

                if (is_string($uid) && $uid !== '') {
                    $idMap[$uid] = true;
                }
            }
        }

        return array_map('strval', array_keys($idMap));
    }

    private function hydrateNoteForAcl(Note $entity, bool $forModify = false): ?Note
    {
        if (
            !$entity->hasId() ||
            $entity->getId() === ''
        ) {
            return $entity;
        }

        $isPartial = $entity->isPartiallyLoaded();

        if (!$isPartial && $entity->isNew()) {
            return $entity;
        }

        $requiredAttrs = [
            'type',
            'parentId',
            'parentType',
            'relatedId',
            'relatedType',
            'createdById',
            'isInternal',
            'targetType',
            'isGlobal',
            'data',
        ];

        if ($forModify) {
            $requiredAttrs[] = Field::CREATED_AT;
        }

        foreach ($requiredAttrs as $attr) {
            $isMissing = $isPartial
                ? (!$entity->hasLoadedAttribute($attr) || !$entity->hasLoadedFetchedAttribute($attr))
                : ($entity->hasAttribute($attr) && !$entity->has($attr));

            if ($isMissing) {
                $loaded = $this->entityManager->getEntityById(Note::ENTITY_TYPE, $entity->getId());

                return $loaded instanceof Note ? $loaded : null;
            }
        }

        return $entity;
    }

    private function isValidRdbParentType(string $parentType): bool
    {
        return $this->entityManager->hasRepository($parentType) &&
            $this->entityManager->getRepository($parentType) instanceof RDBRepository &&
            $this->entityManager->getDefs()->hasEntity($parentType) &&
            !$this->entityManager->getDefs()->getEntity($parentType)->getParam('skipRebuild');
    }
}
