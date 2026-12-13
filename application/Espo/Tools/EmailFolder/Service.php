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
use Espo\Core\Acl\Exceptions\NotAvailable;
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
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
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
    private const int MAX_FILTER_PAGES = 10;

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

        if ($user->isPortal()) {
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
        if ($targetUser->isPortal()) {
            return [];
        }

        $isOtherUser = $targetUser->getId() !== $this->user->getId();

        /** @var ?AclManager $aclManager */
        $aclManager = $this->aclManager;

        if ($isOtherUser) {
            if ($aclManager === null) {
                return [];
            }

            if (!$aclManager->checkScope($targetUser, EmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
                return [];
            }
        }

        $repo = $this->entityManager->getRDBRepositoryByClass(EmailFolder::class);

        /** @var ?InjectableFactory $injectableFactory */
        $injectableFactory = $this->injectableFactory;

        $selectQuery = null;

        if ($injectableFactory !== null) {
            try {
                $selectQuery = $injectableFactory
                    ->createWithBinding(
                        SelectBuilder::class,
                        BindingContainerBuilder::create()
                            ->bindInstance(User::class, $targetUser)
                            ->build()
                    )
                    ->from(EmailFolder::ENTITY_TYPE)
                    ->withAccessControlFilter()
                    ->build();
            } catch (Forbidden|NotAvailable) {
                return [];
            } catch (BadRequest $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        }

        $result = [];
        /** @var array<string, true> $seenIds */
        $seenIds = [];
        $offset = 0;

        for ($page = 0; $page < self::MAX_FILTER_PAGES && count($result) < $limit; $page++) {
            $rawList = $selectQuery !== null ?
                $repo
                    ->clone($selectQuery)
                    ->where(['assignedUserId' => $targetUser->getId()])
                    ->order('order')
                    ->order(Attribute::ID)
                    ->limit($offset, $limit)
                    ->find() :
                $repo
                    ->where(['assignedUserId' => $targetUser->getId()])
                    ->order('order')
                    ->order(Attribute::ID)
                    ->limit($offset, $limit)
                    ->find();

            $batchCount = 0;
            $sawNewId = false;

            foreach ($rawList as $folder) {
                $batchCount++;
                $folderId = $folder->getId();
                $seenKey = 'k:' . $folderId;

                if (isset($seenIds[$seenKey])) {
                    continue;
                }

                $seenIds[$seenKey] = true;
                $sawNewId = true;

                if (!$this->acl->checkEntityRead($folder)) {
                    continue;
                }

                if ($isOtherUser && $aclManager !== null && !$aclManager->checkEntityRead($targetUser, $folder)) {
                    continue;
                }

                $result[] = $folder;

                if (count($result) >= $limit) {
                    break;
                }
            }

            if ($batchCount < $limit || !$sawNewId) {
                break;
            }

            $offset += $batchCount;
        }

        return $result;
    }

    /**
     * @return list<GroupEmailFolder>
     */
    private function fetchGroupFolders(User $targetUser, int $limit): array
    {
        if ($targetUser->isPortal()) {
            return [];
        }

        if (!$this->acl->checkScope(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
            return [];
        }

        $isOtherUser = $targetUser->getId() !== $this->user->getId();

        /** @var ?AclManager $aclManager */
        $aclManager = $this->aclManager;

        if ($isOtherUser) {
            if ($aclManager === null) {
                return [];
            }

            if (!$aclManager->checkScope($targetUser, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
                return [];
            }
        }

        $repo = $this->entityManager->getRDBRepositoryByClass(GroupEmailFolder::class);

        /** @var ?InjectableFactory $injectableFactory */
        $injectableFactory = $this->injectableFactory;

        $selectQuery = null;
        /** @var ?list<string> $teamIdList */
        $teamIdList = null;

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
            } catch (Forbidden|NotAvailable) {
                return [];
            } catch (BadRequest $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        } else {
            $teamIdList = $targetUser->isEffectiveAdmin() ? null : $targetUser->getTeamIdList();

            if ($teamIdList !== null && $teamIdList === []) {
                return [];
            }
        }

        $result = [];
        /** @var array<string, true> $seenIds */
        $seenIds = [];
        $offset = 0;

        for ($page = 0; $page < self::MAX_FILTER_PAGES && count($result) < $limit; $page++) {
            $rawList = $selectQuery !== null ?
                $repo
                    ->clone($selectQuery)
                    ->order('order')
                    ->order(Attribute::ID)
                    ->limit($offset, $limit)
                    ->find() :
                $repo
                    ->distinct()
                    ->leftJoin(Field::TEAMS)
                    ->where(
                        $teamIdList === null ?
                            ['id!=' => null] :
                            ['teams.id' => $teamIdList]
                    )
                    ->order('order')
                    ->order(Attribute::ID)
                    ->limit($offset, $limit)
                    ->find();

            $batchCount = 0;
            $sawNewId = false;

            foreach ($rawList as $folder) {
                $batchCount++;
                $folderId = $folder->getId();
                $seenKey = 'k:' . $folderId;

                if (isset($seenIds[$seenKey])) {
                    continue;
                }

                $seenIds[$seenKey] = true;
                $sawNewId = true;

                if (!$this->acl->checkEntityRead($folder)) {
                    continue;
                }

                if ($isOtherUser && $aclManager !== null && !$aclManager->checkEntityRead($targetUser, $folder)) {
                    continue;
                }

                $result[] = $folder;

                if (count($result) >= $limit) {
                    break;
                }
            }

            if ($batchCount < $limit || !$sawNewId) {
                break;
            }

            $offset += $batchCount;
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
        if (
            $this->user->isPortal() ||
            !$this->acl->checkScope(EmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)
        ) {
            throw new Forbidden();
        }

        if ($id === '') {
            if (!$this->acl->checkReadAll(EmailFolder::ENTITY_TYPE)) {
                throw new Forbidden();
            }

            throw new NotFound();
        }

        /** @var ?EmailFolder $provisional */
        $provisional = $this->entityManager->getEntityById(EmailFolder::ENTITY_TYPE, $id);

        if (!$provisional) {
            if (!$this->acl->checkReadAll(EmailFolder::ENTITY_TYPE)) {
                throw new Forbidden();
            }

            throw new NotFound();
        }

        if (!$this->acl->checkEntityEdit($provisional)) {
            throw new Forbidden();
        }

        if (!is_int($provisional->get('order'))) {
            throw new Error();
        }

        $assignedUserId = $provisional->get('assignedUserId');
        $ownSelect = $this->getOwnStorableAttributeList();

        $this->entityManager->getTransactionManager()->run(
            function () use ($id, $assignedUserId, $isUp, $ownSelect): void {
                $repo = $this->entityManager->getRDBRepositoryByClass(EmailFolder::class);

                $lockedCollection = $repo
                    ->select($ownSelect)
                    ->where(['assignedUserId' => $assignedUserId])
                    ->order(Attribute::ID)
                    ->forUpdate()
                    ->find();

                /** @var list<EmailFolder> $lockedRows */
                $lockedRows = [];
                /** @var ?EmailFolder $entity */
                $entity = null;

                foreach ($lockedCollection as $row) {
                    $lockedRows[] = $row;

                    if ($row->getId() === $id) {
                        $entity = $row;
                    }
                }

                if ($entity === null) {
                    $fresh = $this->entityManager->getEntityById(EmailFolder::ENTITY_TYPE, $id);

                    if (!$fresh) {
                        if (!$this->acl->checkReadAll(EmailFolder::ENTITY_TYPE)) {
                            throw new Forbidden();
                        }

                        throw new NotFound();
                    }

                    throw new Forbidden();
                }

                if (!$this->acl->checkEntityEdit($entity)) {
                    throw new Forbidden();
                }

                $currentIndex = $entity->get('order');

                if (!is_int($currentIndex)) {
                    throw new Error();
                }

                /** @var ?EmailFolder $sibling */
                $sibling = null;
                /** @var ?int $siblingIndex */
                $siblingIndex = null;

                foreach ($lockedRows as $row) {
                    if ($row->getId() === $id) {
                        continue;
                    }

                    $rowOrder = $row->get('order');

                    if (!is_int($rowOrder)) {
                        continue;
                    }

                    if ($isUp) {
                        if ($rowOrder < $currentIndex && ($siblingIndex === null || $rowOrder > $siblingIndex)) {
                            $sibling = $row;
                            $siblingIndex = $rowOrder;
                        }
                    } else {
                        if ($rowOrder > $currentIndex && ($siblingIndex === null || $rowOrder < $siblingIndex)) {
                            $sibling = $row;
                            $siblingIndex = $rowOrder;
                        }
                    }
                }

                if ($sibling === null || $siblingIndex === null) {
                    return;
                }

                if (!$this->acl->checkEntityEdit($sibling)) {
                    throw new Forbidden();
                }

                $entity->set('order', $siblingIndex);
                $sibling->set('order', $currentIndex);

                if (strcmp($entity->getId(), $sibling->getId()) <= 0) {
                    $this->entityManager->saveEntity($entity);
                    $this->entityManager->saveEntity($sibling);
                } else {
                    $this->entityManager->saveEntity($sibling);
                    $this->entityManager->saveEntity($entity);
                }
            }
        );
    }

    /**
     * @return list<string>
     */
    private function getOwnStorableAttributeList(): array
    {
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity(EmailFolder::ENTITY_TYPE);

        if ($entityDefs === null) {
            return [
                Attribute::ID,
                'name',
                'order',
                'assignedUserId',
                'skipNotifications',
                'createdAt',
                'modifiedAt',
                'createdById',
                'modifiedById',
                Attribute::DELETED,
            ];
        }

        /** @var list<string> $list */
        $list = [];

        foreach ($entityDefs->getAttributeList() as $attr) {
            if (
                $attr->isNotStorable() ||
                $attr->getType() === Entity::FOREIGN ||
                $attr->getParam('select') !== null
            ) {
                continue;
            }

            $list[] = $attr->getName();
        }

        return $list !== [] ? $list : [Attribute::ID, 'order', 'assignedUserId', Attribute::DELETED];
    }
}
