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

namespace Espo\Classes\AclPortal\Note;

use Espo\Core\Name\Field;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\Core\Acl\AccessEntityCREDChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\Di\MetadataAware;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker;
use Espo\Core\Portal\Acl\Traits\DefaultAccessCheckerDependency;
use Espo\Core\Portal\AclManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;

use DateTime;
use Exception;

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
        $entity = $this->hydrateNoteForAcl($entity);

        if ($entity === null) {
            return false;
        }

        if ($entity->isInternal()) {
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

            return $this->aclManager->tryCheck($user, $parent, Table::ACTION_READ) &&
                $this->aclManager->tryCheck($user, $parent, Table::ACTION_STREAM);
        }

        if ($noteType !== Note::TYPE_POST) {
            return false;
        }

        $creatorId = $entity->getCreatedById();

        if (is_string($creatorId) && $creatorId !== '' && $creatorId === $user->getId()) {
            return true;
        }

        if ($entity->getTargetType() === Note::TARGET_PORTALS) {
            $portalId = $user->getPortalId();

            return is_string($portalId) &&
                $portalId !== '' &&
                in_array($portalId, $entity->getLinkMultipleIdList('portals'), true);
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

        if ($this->hasMandatoryAccessControlFilter($relatedType) || $this->hasCustomPortalAccessChecker($relatedType)) {
            return false;
        }

        return $this->aclManager->tryCheck($user, $relatedType, Table::ACTION_READ) &&
            $this->aclManager->getLevel($user, $relatedType, Table::ACTION_READ) === Table::LEVEL_ALL;
    }

    private function hasMandatoryAccessControlFilter(string $entityType): bool
    {
        if ($this->metadata === null) {
            return true;
        }

        return !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'mandatory'])) ||
            !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'portalAll'])) ||
            !empty($this->metadata->get(['selectDefs', $entityType, 'portalAccessControlFilterResolverClassName']));
    }

    private function hasCustomPortalAccessChecker(string $entityType): bool
    {
        if ($this->metadata === null) {
            return true;
        }

        return !empty($this->metadata->get(['aclDefs', $entityType, 'portalAccessCheckerClassName']));
    }

    /**
     * @param Note $entity
     */
    public function checkEntityEdit(User $user, Entity $entity, ScopeData $data): bool
    {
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
