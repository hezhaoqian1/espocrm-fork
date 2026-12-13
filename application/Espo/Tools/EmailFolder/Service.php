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
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Di\AclManagerAware;
use Espo\Core\Di\AclManagerSetter;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\Di\InjectableFactorySetter;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\User;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\Tools\Email\Folder;
use RuntimeException;

class Service implements InjectableFactoryAware, AclManagerAware
{
    use InjectableFactorySetter;
    use AclManagerSetter;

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
            $this->user->isPortal() ||
            !$this->acl->checkScope(Email::ENTITY_TYPE, Table::ACTION_READ) ||
            !$this->acl->checkScope(EmailFolder::ENTITY_TYPE, Table::ACTION_READ)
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
            $userId !== null &&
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

        $folderList = $this->fetchPersonalFolders($user, $limit);
        $groupFolderList = $this->fetchGroupFolders($user, $limit);

        /** @var EntityCollection<GroupEmailFolder|EmailFolder> $list */
        $list = new EntityCollection();
        /** @var array<string, true> $systemFolderIdMap */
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
                foreach ($forbiddenGroupFolderAttrList as $attr) {
                    unset($attributes[$attr]);
                }

                $attributes['id'] = 'group:' . $item->getId();
            } else {
                $itemId = $item->hasId() ? $item->getId() : null;

                if ($itemId === null || !isset($systemFolderIdMap[$itemId])) {
                    foreach ($forbiddenEmailFolderAttrList as $attr) {
                        unset($attributes[$attr]);
                    }
                }
            }

            $finalList[] = $attributes;
        }

        return $finalList;
    }

    /**
     * @return list<EmailFolder>
     */
    private function fetchPersonalFolders(User $targetUser, int $limit): array
    {
        $repo = $this->entityManager->getRDBRepositoryByClass(EmailFolder::class);

        /** @var ?InjectableFactory $injectableFactory */
        $injectableFactory = $this->injectableFactory;

        if ($injectableFactory !== null) {
            try {
                $selectQuery = $injectableFactory
                    ->createWithBinding(
                        SelectBuilder::class,
                        BindingContainerBuilder::create()
                            ->bindInstance(User::class, $this->user)
                            ->build()
                    )
                    ->from(EmailFolder::ENTITY_TYPE)
                    ->withAccessControlFilter()
                    ->build();

                $rawList = $repo
                    ->clone($selectQuery)
                    ->where(['assignedUserId' => $targetUser->getId()])
                    ->order('order')
                    ->limit(0, $limit)
                    ->find();
            } catch (Forbidden) {
                return [];
            } catch (BadRequest $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        } else {
            $rawList = $repo
                ->where(['assignedUserId' => $targetUser->getId()])
                ->order('order')
                ->limit(0, $limit)
                ->find();
        }

        $result = [];

        foreach ($rawList as $folder) {
            if (!$this->acl->checkEntityRead($folder)) {
                continue;
            }

            $result[] = $folder;
        }

        return $result;
    }

    /**
     * @return list<GroupEmailFolder>
     */
    private function fetchGroupFolders(User $targetUser, int $limit): array
    {
        if (!$this->acl->checkScope(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
            return [];
        }

        $isOtherUser = $targetUser->getId() !== $this->user->getId();

        /** @var ?AclManager $aclManager */
        $aclManager = $this->aclManager;

        if (
            $isOtherUser &&
            $aclManager !== null &&
            !$aclManager->checkScope($targetUser, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            return [];
        }

        $repo = $this->entityManager->getRDBRepositoryByClass(GroupEmailFolder::class);

        /** @var ?InjectableFactory $injectableFactory */
        $injectableFactory = $this->injectableFactory;

        if ($injectableFactory !== null) {
            try {
                $selectQuery = $injectableFactory
                    ->createWithBinding(
                        SelectBuilder::class,
                        BindingContainerBuilder::create()
                            ->bindInstance(User::class, $targetUser)
                            ->build()
                    )
                    ->from(GroupEmailFolder::ENTITY_TYPE)
                    ->withAccessControlFilter()
                    ->build();

                $rawList = $repo
                    ->clone($selectQuery)
                    ->order('order')
                    ->limit(0, $limit)
                    ->find();
            } catch (Forbidden) {
                return [];
            } catch (BadRequest $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        } else {
            $teamIdList = $targetUser->isEffectiveAdmin() ? null : $targetUser->getTeamIdList();

            if ($teamIdList !== null && $teamIdList === []) {
                return [];
            }

            $rawList = $repo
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

        $result = [];

        foreach ($rawList as $folder) {
            if (!$this->acl->checkEntityRead($folder)) {
                continue;
            }

            if ($isOtherUser && $aclManager !== null && !$aclManager->checkEntityRead($targetUser, $folder)) {
                continue;
            }

            $result[] = $folder;
        }

        return $result;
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

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    public function moveUp(string $id): void
    {
        $entity = $this->entityManager->getEntityById(EmailFolder::ENTITY_TYPE, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->check($entity, 'edit')) {
            throw new Forbidden();
        }

        $currentIndex = $entity->get('order');

        if (!is_int($currentIndex)) {
            throw new Error();
        }

        $previousEntity = $this->entityManager
            ->getRDBRepositoryByClass(EmailFolder::class)
            ->where([
                'order<' => $currentIndex,
                'assignedUserId' => $entity->get('assignedUserId'),
            ])
            ->order('order', true)
            ->findOne();

        if (!$previousEntity) {
            return;
        }

        $entity->set('order', $previousEntity->get('order'));
        $previousEntity->set('order', $currentIndex);

        $this->entityManager->saveEntity($entity);
        $this->entityManager->saveEntity($previousEntity);
    }

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    public function moveDown(string $id): void
    {
        $entity = $this->entityManager->getEntityById(EmailFolder::ENTITY_TYPE, $id);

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

        $nextEntity = $this->entityManager
            ->getRDBRepositoryByClass(EmailFolder::class)
            ->where([
                'order>' => $currentIndex,
                'assignedUserId' => $entity->get('assignedUserId'),
            ])
            ->order('order', false)
            ->findOne();

        if (!$nextEntity) {
            return;
        }

        $entity->set('order', $nextEntity->get('order'));
        $nextEntity->set('order', $currentIndex);

        $this->entityManager->saveEntity($entity);
        $this->entityManager->saveEntity($nextEntity);
    }
}
