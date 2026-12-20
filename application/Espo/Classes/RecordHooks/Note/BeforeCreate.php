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

namespace Espo\Classes\RecordHooks\Note;

use Espo\Core\Acl;
use Espo\Core\Acl\Table as AclTable;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\Hook\SaveHook;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Stream\NoteUtil;

/**
 * @implements SaveHook<Note>
 * @noinspection PhpUnused
 */
class BeforeCreate implements SaveHook
{
    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
        private User $user,
        private NoteUtil $noteUtil,
        private Metadata $metadata,
    ) {}

    public function process(Entity $entity): void
    {
        $this->checkParent($entity);

        if (!$entity->isPost() && !$this->user->isEffectiveAdmin()) {
            throw new Forbidden("Only 'Post' type allowed.");
        }

        if ($this->user->isPortal()) {
            $entity->setIsInternal(false);
        }

        if (
            !$entity->isPost() ||
            !$entity->getParentType() ||
            !$this->metadata->get("streamDefs.{$entity->getParentType()}.allowInternalNotes")
        ) {
            if ($entity->isInternal()) {
                throw new Forbidden("Internal note is not allowed.");
            }

            $entity->setIsInternal(false);
        }

        if ($entity->isPost()) {
            $this->noteUtil->handlePostText($entity);
        }

        $targetType = $entity->getTargetType();
        $hasParent =
            is_string($entity->getParentType()) &&
            $entity->getParentType() !== '' &&
            is_string($entity->getParentId()) &&
            $entity->getParentId() !== '';

        $entity->clear(Note::FIELD_IS_PINNED);
        $entity->clear('isGlobal');

        if ($hasParent) {
            $this->clearLinkMultiple($entity, 'users');
            $this->clearLinkMultiple($entity, 'teams');
            $this->clearLinkMultiple($entity, 'portals');

            return;
        }

        switch ($targetType) {
            case Note::TARGET_ALL:

                $this->clearLinkMultiple($entity, 'users');
                $this->clearLinkMultiple($entity, 'teams');
                $this->clearLinkMultiple($entity, 'portals');
                $entity->set('isGlobal', true);

                break;

            case Note::TARGET_SELF:

                $this->clearLinkMultiple($entity, 'users');
                $this->clearLinkMultiple($entity, 'teams');
                $this->clearLinkMultiple($entity, 'portals');
                $entity->setUsersIds([$this->user->getId()]);
                $entity->set('isForSelf', true);

                break;

            case Note::TARGET_USERS:

                $this->clearLinkMultiple($entity, 'teams');
                $this->clearLinkMultiple($entity, 'portals');

                break;

            case Note::TARGET_TEAMS:

                $this->clearLinkMultiple($entity, 'users');
                $this->clearLinkMultiple($entity, 'portals');

                break;

            case Note::TARGET_PORTALS:

                $this->clearLinkMultiple($entity, 'users');
                $this->clearLinkMultiple($entity, 'teams');

                break;

            default:

                $this->clearLinkMultiple($entity, 'users');
                $this->clearLinkMultiple($entity, 'teams');
                $this->clearLinkMultiple($entity, 'portals');

                break;
        }
    }

    private function clearLinkMultiple(Note $entity, string $link): void
    {
        $entity->clear($link . 'Ids');
        $entity->clear($link . 'Names');
        $entity->clear($link . 'Columns');
    }

    /**
     * @throws Forbidden
     * @throws BadRequest
     */
    private function checkParent(Note $entity): void
    {
        $parentType = $entity->getParentType();
        $parentId = $entity->getParentId();

        if (
            $parentType === null ||
            $parentType === '' ||
            $parentId === null ||
            $parentId === ''
        ) {
            return;
        }

        if ($entity->getTargetType()) {
            throw new BadRequest("Target type is not allowed for notes with a parent.");
        }

        if (
            !$this->entityManager->hasRepository($parentType) ||
            !$this->entityManager->getRepository($parentType) instanceof RDBRepository ||
            !$this->entityManager->getDefs()->hasEntity($parentType) ||
            $this->entityManager->getDefs()->getEntity($parentType)->getParam('skipRebuild')
        ) {
            throw new Forbidden("No access to parent.");
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if ($parent && $this->acl->check($parent, AclTable::ACTION_READ)) {
            return;
        }

        throw new Forbidden("No access to parent.");
    }
}
