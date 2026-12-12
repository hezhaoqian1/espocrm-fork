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

namespace Espo\Tools\EmailFolder;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\User;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Email\Folder;

class Service
{
    /** @var string[] */
    protected $systemFolderList = [
        Folder::INBOX,
        Folder::IMPORTANT,
        Folder::SENT,
    ];
    /** @var string[] */
    protected $systemFolderEndList = [
        Folder::ARCHIVE,
        Folder::DRAFTS,
        Folder::TRASH,
    ];

    private const int FOLDER_MAX_COUNT = 100;
    private const int FOLDER_MAX_LIMIT = 1000;

    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
        private Config $config,
        private User $user,
        private Language $language
    ) {}

    /**
     * @return array<array<string, mixed>>
     * @throws ForbiddenSilent
     * @throws NotFound
     */
    public function listAll(?string $userId = null)
    {
        if (
            !$this->acl->checkScope(EmailFolder::ENTITY_TYPE, Table::ACTION_READ) ||
            !$this->acl->checkScope(Email::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            throw new ForbiddenSilent();
        }

        if ($userId !== null) {
            $userId = trim($userId);

            if ($userId === '') {
                $userId = null;
            }
        }

        if (
            $userId &&
            $userId !== $this->user->getId() &&
            !$this->acl->checkAdmin()
        ) {
            throw new ForbiddenSilent();
        }

        $userId ??= $this->user->getId();

        /** @var ?User $user */
        $user = $userId === $this->user->getId() ?
            $this->user :
            $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$user) {
            throw new NotFound();
        }

        if (
            $userId !== $this->user->getId() &&
            !$this->acl->checkEntityRead($user)
        ) {
            throw new ForbiddenSilent();
        }

        $limit = $this->resolveFolderLimit($this->config->get('emailFolderMaxCount'));

        $folderList = $this->entityManager
            ->getRDBRepositoryByClass(EmailFolder::class)
            ->where(['assignedUserId' => $userId])
            ->order('order')
            ->limit(0, $limit)
            ->find();

        $groupFolderList = [];

        if ($this->acl->checkScope(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
            $teamIdList = $user->isEffectiveAdmin() ? null : $user->getTeamIdList();

            if ($teamIdList === null || $teamIdList !== []) {
                $groupFolderList = $this->entityManager
                    ->getRDBRepositoryByClass(GroupEmailFolder::class)
                    ->distinct()
                    ->leftJoin(Field::TEAMS)
                    ->where(
                        $teamIdList === null ?
                            ['id!=' => null] :
                            ['teams.id' => $teamIdList]
                    )
                    ->order('order')
                    ->limit(0, $limit)
                    ->find();
            }
        }

        /** @var EntityCollection<GroupEmailFolder|EmailFolder> $list */
        $list = new EntityCollection();

        $systemFolderIdMap = [];

        foreach ($this->systemFolderList as $name) {
            $folder = $this->entityManager->getNewEntity(EmailFolder::ENTITY_TYPE);

            $folder->set(Field::NAME, $this->language->translate($name, 'presetFilters', Email::ENTITY_TYPE));
            $folder->set(Field::ID, $name);

            $list[] = $folder;
            $systemFolderIdMap[$name] = true;
        }

        foreach ($folderList as $folder) {
            $list[] = $folder;
        }

        foreach ($groupFolderList as $folder) {
            $list[] = $folder;
        }

        foreach ($this->systemFolderEndList as $name) {
            $folder = $this->entityManager->getNewEntity(EmailFolder::ENTITY_TYPE);

            $folder->set(Field::NAME, $this->language->translate($name, 'presetFilters', Email::ENTITY_TYPE));
            $folder->set(Field::ID, $name);

            $list[] = $folder;
            $systemFolderIdMap[$name] = true;
        }

        $forbiddenEmailFolderAttrList = $this->acl->getScopeForbiddenAttributeList(
            EmailFolder::ENTITY_TYPE,
            Table::ACTION_READ
        );
        $forbiddenGroupFolderAttrList = $this->acl->getScopeForbiddenAttributeList(
            GroupEmailFolder::ENTITY_TYPE,
            Table::ACTION_READ
        );

        $finalList = [];

        foreach ($list as $item) {
            $attributes = get_object_vars($item->getValueMap());

            if ($item instanceof GroupEmailFolder) {
                foreach ($forbiddenGroupFolderAttrList as $forbiddenAttr) {
                    if ($forbiddenAttr !== Attribute::ID) {
                        unset($attributes[$forbiddenAttr]);
                    }
                }

                $attributes['id'] = 'group:' . $item->getId();
            } elseif (!isset($systemFolderIdMap[(string) ($attributes['id'] ?? '')])) {
                foreach ($forbiddenEmailFolderAttrList as $forbiddenAttr) {
                    if ($forbiddenAttr !== Attribute::ID) {
                        unset($attributes[$forbiddenAttr]);
                    }
                }
            }

            $finalList[] = $attributes;
        }

        return $finalList;
    }

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    public function moveUp(string $id): void
    {
        $this->move($id, true);
    }

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    public function moveDown(string $id): void
    {
        $this->move($id, false);
    }

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    private function move(string $id, bool $isUp): void
    {
        if (!$this->acl->checkScope(EmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)) {
            throw new Forbidden();
        }

        $editLevel = $this->acl->getLevel(EmailFolder::ENTITY_TYPE, Table::ACTION_EDIT);

        $this->entityManager->getTransactionManager()->run(
            function () use ($id, $isUp, $editLevel): void {
                $repo = $this->entityManager->getRDBRepositoryByClass(EmailFolder::class);

                $targetWhere = [Attribute::ID => $id];

                if ($editLevel === Table::LEVEL_OWN) {
                    $targetWhere['assignedUserId'] = $this->user->getId();
                }

                $entity = $repo
                    ->where($targetWhere)
                    ->findOne();

                if (!$entity) {
                    throw new NotFound();
                }

                if (!$this->acl->checkEntityEdit($entity)) {
                    throw new Forbidden();
                }

                $currentIndex = $entity->get('order');

                if (!is_int($currentIndex)) {
                    throw new Error();
                }

                $assignedUserId = $entity->get('assignedUserId');

                if (!is_string($assignedUserId) || $assignedUserId === '') {
                    throw new Error();
                }

                $neighborEntity = $repo
                    ->where([
                        ($isUp ? 'order<' : 'order>') => $currentIndex,
                        'assignedUserId' => $assignedUserId,
                    ])
                    ->order('order', $isUp)
                    ->findOne();

                if (!$neighborEntity) {
                    return;
                }

                if (!$this->acl->checkEntityEdit($neighborEntity)) {
                    throw new Forbidden();
                }

                $entityId = $entity->getId();
                $neighborId = $neighborEntity->getId();

                if ($entityId === $neighborId) {
                    return;
                }

                $lockIds = [$entityId, $neighborId];
                sort($lockIds, SORT_STRING);

                $lockedCollection = $repo
                    ->forUpdate()
                    ->where([Attribute::ID => $lockIds])
                    ->order(Attribute::ID)
                    ->find();

                $lockedMap = [];

                foreach ($lockedCollection as $lockedItem) {
                    $lockedMap[$lockedItem->getId()] = $lockedItem;
                }

                $lockedEntity = $lockedMap[$entityId] ?? null;

                if (!$lockedEntity) {
                    throw new NotFound();
                }

                $lockedNeighbor = $lockedMap[$neighborId] ?? null;

                if (!$lockedNeighbor) {
                    return;
                }

                if (
                    !$this->acl->checkEntityEdit($lockedEntity) ||
                    !$this->acl->checkEntityEdit($lockedNeighbor)
                ) {
                    throw new Forbidden();
                }

                if (
                    $lockedEntity->get('assignedUserId') !== $assignedUserId ||
                    $lockedNeighbor->get('assignedUserId') !== $assignedUserId
                ) {
                    return;
                }

                $lockedCurrentIndex = $lockedEntity->get('order');
                $lockedNeighborIndex = $lockedNeighbor->get('order');

                if (!is_int($lockedCurrentIndex) || !is_int($lockedNeighborIndex)) {
                    throw new Error();
                }

                if (
                    ($isUp && $lockedNeighborIndex >= $lockedCurrentIndex) ||
                    (!$isUp && $lockedNeighborIndex <= $lockedCurrentIndex)
                ) {
                    return;
                }

                $lockedEntity->set('order', $lockedNeighborIndex);
                $lockedNeighbor->set('order', $lockedCurrentIndex);

                $this->entityManager->saveEntity($lockedEntity);
                $this->entityManager->saveEntity($lockedNeighbor);
            }
        );
    }

    private function resolveFolderLimit(mixed $rawLimit): int
    {
        if (is_int($rawLimit)) {
            $parsed = $rawLimit;
        } elseif (is_string($rawLimit)) {
            $trimmed = trim($rawLimit);

            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $validated = filter_var($trimmed, FILTER_VALIDATE_INT);
                $parsed = is_int($validated) ? $validated : 0;
            } else {
                $parsed = 0;
            }
        } else {
            $parsed = 0;
        }

        if ($parsed <= 0) {
            return self::FOLDER_MAX_COUNT;
        }

        return min($parsed, self::FOLDER_MAX_LIMIT);
    }
}
