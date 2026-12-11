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

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error\Body as ErrorBody;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\Collection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Entities\User;
use Espo\Core\Acl;

class FollowerRecordService
{
    public const int USER_FETCH_CHUNK_SIZE = 200;

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private Acl $acl,
        private Metadata $metadata,
        private Service $service
    ) {}

    /**
     * Find followers.
     *
     * @return Collection<User>
     * @throws Forbidden
     * @throws NotFound
     * @throws BadRequest
     */
    public function find(string $entityType, string $id, SearchParams $params): Collection
    {
        $this->checkReadAccess($entityType);

        $entity = $this->getEntity($entityType, $id);

        return $this->service->findEntityFollowers($entity, $params);
    }

    /**
     * Add a user to followers.
     *
     * @throws NotFound
     * @throws Forbidden
     */
    public function link(string $entityType, string $id, string $userId): void
    {
        $this->linkMultiple($entityType, $id, [$userId]);
    }

    /**
     * Add multiple users to followers.
     *
     * @param string[] $userIdList
     * @throws NotFound
     * @throws Forbidden
     */
    public function linkMultiple(string $entityType, string $id, array $userIdList): void
    {
        $this->checkEditAccess($entityType);

        $entity = $this->getEntityForEdit($entityType, $id);

        $uniqueUserIdList = array_values(array_unique($userIdList, SORT_STRING));

        if ($uniqueUserIdList === []) {
            return;
        }

        $users = $this->loadAndAuthorizeUsers($uniqueUserIdList);

        foreach ($users as $user) {
            if (!$user->isActive() || $user->isSystem()) {
                throw $this->createCannotAddFollowerException($user);
            }
        }

        $accessMap = $this->service->checkUsersCanFollowEntity($entity, $users);

        foreach ($users as $user) {
            if (!($accessMap[$user->getId()] ?? false)) {
                throw $this->createCannotAddFollowerException($user);
            }
        }

        $targetUserIdList = array_map(
            static fn (User $user): string => $user->getId(),
            $users
        );

        $this->entityManager
            ->getTransactionManager()
            ->run(function () use ($entity, $targetUserIdList): void {
                $this->service->followEntityMass($entity, $targetUserIdList, true);
            });
    }

    /**
     * Remove a user from followers.
     *
     * @throws NotFound
     * @throws Forbidden
     */
    public function unlink(string $entityType, string $id, string $userId): void
    {
        $this->unlinkMultiple($entityType, $id, [$userId]);
    }

    /**
     * Remove multiple users from followers.
     *
     * @param string[] $userIdList
     * @throws NotFound
     * @throws Forbidden
     */
    public function unlinkMultiple(string $entityType, string $id, array $userIdList): void
    {
        $this->checkEditAccess($entityType);

        $entity = $this->getEntityForEdit($entityType, $id);

        $uniqueUserIdList = array_values(array_unique($userIdList, SORT_STRING));

        if ($uniqueUserIdList === []) {
            return;
        }

        $users = $this->loadAndAuthorizeUsers($uniqueUserIdList);

        $targetUserIdList = array_map(
            static fn (User $user): string => $user->getId(),
            $users
        );

        $this->entityManager
            ->getTransactionManager()
            ->run(function () use ($entity, $targetUserIdList): void {
                $this->service->unfollowEntityMass($entity, $targetUserIdList);
            });
    }

    private function hasStream(string $entityType): bool
    {
        return (bool) $this->metadata->get(['scopes', $entityType, 'stream']);
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function checkReadAccess(string $entityType): void
    {
        try {
            if (!$this->acl->check($entityType, Acl\Table::ACTION_READ)) {
                throw new Forbidden("No 'read' access to $entityType scope.");
            }
        } catch (Acl\Exceptions\NotImplemented) {
            throw new Forbidden("No 'read' access to $entityType scope.");
        }

        if (!$this->hasStream($entityType)) {
            throw new NotFound("No stream.");
        }

        try {
            if (!$this->acl->check($entityType, Acl\Table::ACTION_STREAM)) {
                throw new Forbidden("No 'stream' access to $entityType scope.");
            }
        } catch (Acl\Exceptions\NotImplemented) {
            throw new Forbidden("No 'stream' access to $entityType scope.");
        }
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function checkEditAccess(string $entityType): void
    {
        try {
            if (!$this->acl->check($entityType, Acl\Table::ACTION_READ)) {
                throw new Forbidden("No 'read' access to $entityType scope.");
            }

            if (!$this->acl->check($entityType, Acl\Table::ACTION_EDIT)) {
                throw new Forbidden("No 'edit' access to $entityType scope.");
            }
        } catch (Acl\Exceptions\NotImplemented) {
            throw new Forbidden("No access to $entityType scope.");
        }

        if (!$this->hasStream($entityType)) {
            throw new NotFound("No stream.");
        }

        try {
            if (!$this->acl->check($entityType, Acl\Table::ACTION_STREAM)) {
                throw new Forbidden("No 'stream' access to $entityType scope.");
            }
        } catch (Acl\Exceptions\NotImplemented) {
            throw new Forbidden("No 'stream' access to $entityType scope.");
        }
    }

    private function createCannotAddFollowerException(User $user): Forbidden
    {
        return Forbidden::createWithBody(
            "Could not add user to followers.",
            ErrorBody::create()->withMessageTranslation(
                'couldNotAddFollowerUserHasNoAccessToStream',
                'Stream',
                ['userName' => $user->getUserName() ?? '']
            )
        );
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     */
    private function getEntity(string $entityType, string $id): Entity
    {
        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity) {
            throw new NotFound("Record not found.");
        }

        try {
            if (!$this->acl->check($entity, Acl\Table::ACTION_READ)) {
                throw new Forbidden("No 'read' access.");
            }

            if (!$this->acl->check($entity, Acl\Table::ACTION_STREAM)) {
                throw new Forbidden("No 'stream' access.");
            }
        } catch (Acl\Exceptions\NotImplemented) {
            throw new Forbidden("No access.");
        }

        return $entity;
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     */
    private function getEntityForEdit(string $entityType, string $id): Entity
    {
        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity) {
            throw new NotFound("Record not found.");
        }

        try {
            if (!$this->acl->check($entity, Acl\Table::ACTION_READ)) {
                throw new Forbidden("No 'read' access.");
            }

            if (!$this->acl->check($entity, Acl\Table::ACTION_EDIT)) {
                throw new Forbidden("No 'edit' access.");
            }

            if (!$this->acl->check($entity, Acl\Table::ACTION_STREAM)) {
                throw new Forbidden("No 'stream' access.");
            }
        } catch (Acl\Exceptions\NotImplemented) {
            throw new Forbidden("No access.");
        }

        return $entity;
    }

    /**
     * @param string[] $userIdList
     * @return User[]
     * @throws Forbidden
     * @throws NotFound
     */
    private function loadAndAuthorizeUsers(array $userIdList): array
    {
        /** @var array<string, User> $usersById */
        $usersById = [];
        $userRepository = $this->entityManager->getRDBRepositoryByClass(User::class);

        foreach (array_chunk($userIdList, self::USER_FETCH_CHUNK_SIZE) as $chunk) {
            $userCollection = $userRepository
                ->where([
                    Attribute::ID => $chunk,
                ])
                ->find();

            foreach ($userCollection as $user) {
                $usersById[$user->getId()] = $user;
            }
        }

        /** @var User[] $authorizedUsers */
        $authorizedUsers = [];

        foreach ($userIdList as $userId) {
            $user = $usersById[$userId] ?? null;

            if (!$user) {
                throw new NotFound("User $userId not found.");
            }

            $this->authorizeUser($user, $userId);

            $authorizedUsers[] = $user;
        }

        return $authorizedUsers;
    }

    /**
     * @throws Forbidden
     */
    private function authorizeUser(User $user, string $userId): void
    {
        try {
            if (!$user->isPortal() && !$this->acl->check($user, Acl\Table::ACTION_READ)) {
                throw new Forbidden("No 'read' access to user $userId.");
            }

            if ($user->isPortal() && $this->acl->getPermissionLevel(Acl\Permission::PORTAL) !== Acl\Table::LEVEL_YES) {
                throw new Forbidden("No 'portal' permission.");
            }

            if (
                !$user->isPortal() &&
                $this->user->getId() !== $user->getId() &&
                !$this->acl->checkUserPermission($user, Acl\Permission::FOLLOWER_MANAGEMENT)
            ) {
                throw new Forbidden("No 'followerManagement' permission.");
            }
        } catch (Acl\Exceptions\NotImplemented) {
            throw new Forbidden("No access to user $userId.");
        }
    }
}
