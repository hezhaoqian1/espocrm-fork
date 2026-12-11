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

use Espo\Core\Acl\AccessEntityCREDChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\Acl\Traits\DefaultAccessCheckerDependency;
use Espo\Core\AclManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;

use DateTime;
use Exception;

/**
 * @implements AccessEntityCREDChecker<Note>
 */
class AccessChecker implements AccessEntityCREDChecker
{
    use DefaultAccessCheckerDependency;

    private const string EDIT_PERIOD = '7 days';
    private const string DELETE_PERIOD = '1 month';

    public function __construct(
        private DefaultAccessChecker $defaultAccessChecker,
        private AclManager $aclManager,
        private EntityManager $entityManager,
        private Config $config,
    ) {}

    /**
     * @param Note $entity
     */
    public function checkEntityCreate(User $user, Entity $entity, ScopeData $data): bool
    {
        if (!$user->isEffectiveAdmin()) {
            $type = $entity->getType();

            if ($type !== null && $type !== Note::TYPE_POST) {
                return false;
            }
        }

        $parentId = $entity->getParentId();
        $parentType = $entity->getParentType();

        $hasParentId = $this->hasValue($parentId);
        $hasParentType = $this->hasValue($parentType);

        if ($hasParentId !== $hasParentType) {
            return false;
        }

        if (!$this->checkRelatedCreateAccess($user, $entity)) {
            return false;
        }

        if (!$hasParentId) {
            return $this->defaultAccessChecker->checkEntityCreate($user, $entity, $data);
        }

        /** @var string $parentType */
        /** @var string $parentId */
        if (!$this->entityManager->hasRepository($parentType)) {
            return false;
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if (!$parent) {
            return false;
        }

        return $this->checkParentAccess($user, $parent);
    }

    /**
     * @param Note $entity
     */
    public function checkEntityRead(User $user, Entity $entity, ScopeData $data): bool
    {
        if ($user->isEffectiveAdmin()) {
            return true;
        }

        if (!$this->checkRelatedReadAccess($user, $entity)) {
            return false;
        }

        $parentId = $entity->getParentId();
        $parentType = $entity->getParentType();

        $hasParentId = $this->hasValue($parentId);
        $hasParentType = $this->hasValue($parentType);

        if ($hasParentId !== $hasParentType) {
            return false;
        }

        if ($hasParentId) {
            /** @var string $parentType */
            if (!$this->entityManager->hasRepository($parentType)) {
                return false;
            }

            $parent = $entity->getParent();

            if (!$parent) {
                return false;
            }

            return $this->checkParentAccess($user, $parent);
        }

        if ($entity->getType() !== Note::TYPE_POST) {
            return false;
        }

        if ($entity->getCreatedById() === $user->getId()) {
            return true;
        }

        if ($entity->getTargetType() === Note::TARGET_ALL) {
            return true;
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
            return in_array($user->getId(), $entity->getLinkMultipleIdList(Note::LINK_USERS), true);
        }

        if ($entity->getTargetType() === Note::TARGET_PORTALS) {
            return $this->aclManager->getPermissionLevel($user, Permission::PORTAL) === Table::LEVEL_YES;
        }

        return false;
    }

    /**
     * @param Note $entity
     */
    public function checkEntityEdit(User $user, Entity $entity, ScopeData $data): bool
    {
        if ($user->isEffectiveAdmin()) {
            return true;
        }

        if ($entity->getType() !== Note::TYPE_POST) {
            return false;
        }

        if (!$this->defaultAccessChecker->checkEntityEdit($user, $entity, $data)) {
            return false;
        }

        if (!$this->aclManager->checkOwnershipOwn($user, $entity)) {
            return false;
        }

        if (!$this->checkParentForWrite($user, $entity)) {
            return false;
        }

        if (!$this->checkRelatedReadAccess($user, $entity)) {
            return false;
        }

        $createdAt = $entity->get(Field::CREATED_AT);

        if (!$createdAt) {
            return true;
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
        if ($user->isEffectiveAdmin()) {
            return true;
        }

        if ($entity->getType() !== Note::TYPE_POST) {
            return false;
        }

        if (!$this->defaultAccessChecker->checkEntityDelete($user, $entity, $data)) {
            return false;
        }

        if (!$this->aclManager->checkOwnershipOwn($user, $entity)) {
            return false;
        }

        if (!$this->checkParentForWrite($user, $entity)) {
            return false;
        }

        if (!$this->checkRelatedReadAccess($user, $entity)) {
            return false;
        }

        $createdAt = $entity->get(Field::CREATED_AT);

        if (!$createdAt) {
            return true;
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

    private function checkParentAccess(User $user, Entity $parent): bool
    {
        try {
            return $this->aclManager->checkEntityRead($user, $parent) &&
                $this->aclManager->checkEntityStream($user, $parent);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function checkParentForWrite(User $user, Note $entity): bool
    {
        $parentId = $entity->getParentId();
        $parentType = $entity->getParentType();

        $hasParentId = $this->hasValue($parentId);
        $hasParentType = $this->hasValue($parentType);

        if (!$hasParentId && !$hasParentType) {
            return true;
        }

        if (!$hasParentId || !$hasParentType) {
            return false;
        }

        /** @var string $parentType */
        if (!$this->entityManager->hasRepository($parentType)) {
            return false;
        }

        $parent = $entity->getParent();

        if (!$parent) {
            return false;
        }

        return $this->checkParentAccess($user, $parent);
    }

    private function checkRelatedCreateAccess(User $user, Note $entity): bool
    {
        $relatedId = $entity->getRelatedId();
        $relatedType = $entity->getRelatedType();

        $hasRelatedId = $this->hasValue($relatedId);
        $hasRelatedType = $this->hasValue($relatedType);

        if (!$hasRelatedId && !$hasRelatedType) {
            return true;
        }

        if (!$hasRelatedId || !$hasRelatedType) {
            return false;
        }

        /** @var string $relatedType */
        /** @var string $relatedId */
        if (!$this->entityManager->hasRepository($relatedType)) {
            return false;
        }

        $related = $this->entityManager->getEntityById($relatedType, $relatedId);

        if (!$related) {
            return false;
        }

        return $this->aclManager->tryCheck($user, $related, Table::ACTION_READ);
    }

    private function checkRelatedReadAccess(User $user, Note $entity): bool
    {
        $relatedId = $entity->getRelatedId();
        $relatedType = $entity->getRelatedType();

        $hasRelatedId = $this->hasValue($relatedId);
        $hasRelatedType = $this->hasValue($relatedType);

        if ($hasRelatedId !== $hasRelatedType) {
            return false;
        }

        if (!$hasRelatedId) {
            $related = $entity->getRelated();

            if ($related !== null) {
                return $this->aclManager->tryCheck($user, $related, Table::ACTION_READ);
            }

            return true;
        }

        /** @var string $relatedType */
        if (!$this->entityManager->hasRepository($relatedType)) {
            return false;
        }

        $related = $entity->getRelated();

        if ($related === null) {
            $repository = $this->entityManager->getRepository($relatedType);
            $entityDefs = $this->entityManager->getDefs()->tryGetEntity($relatedType);

            if (
                $repository instanceof RDBRepository &&
                !($entityDefs?->getParam('skipRebuild'))
            ) {
                /** @var string $relatedId */
                $query = SelectBuilder::create()
                    ->from($relatedType)
                    ->where(['id' => $relatedId])
                    ->withDeleted()
                    ->build();

                $related = $repository
                    ->clone($query)
                    ->findOne();
            }
        }

        if ($related !== null) {
            return $this->aclManager->tryCheck($user, $related, Table::ACTION_READ);
        }

        try {
            return $this->aclManager->checkReadAll($user, $relatedType);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function hasValue(?string $value): bool
    {
        return $value !== null && $value !== '';
    }
}
