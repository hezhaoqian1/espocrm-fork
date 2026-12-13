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

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error\Body as ErrorBody;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\Collection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\DeleteBuilder;
use Espo\ORM\Repository\RDBRepository;

class FollowerRecordService
{
    public const int MAX_BATCH_SIZE = 200;

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private Acl $acl,
        private Metadata $metadata,
        private Service $service,
        private UserAclManagerProvider $userAclManagerProvider,
        private SystemUser $systemUser,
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
        if ($this->user->isPortal()) {
            throw new Forbidden();
        }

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
     * Add multiple users to followers atomically after validating access for every target user.
     *
     * @param string[] $userIds
     * @throws BadRequest
     * @throws NotFound
     * @throws Forbidden
     */
    public function linkMultiple(string $entityType, string $id, array $userIds): void
    {
        if ($this->user->isPortal()) {
            throw new Forbidden();
        }

        $this->checkEditAccess($entityType);
        $this->checkBatchSize($userIds);

        $entity = $this->getEntityForEdit($entityType, $id);
        $users = $this->resolveTargetUsers($userIds);

        foreach ($users as $user) {
            $this->assertTargetCanFollow($entity, $user);
        }

        if ($users === []) {
            return;
        }

        if (count($users) === 1) {
            $this->follow($entity, $users[0]);

            return;
        }

        $targetUserIds = array_map(
            static fn (User $user): string => $user->getId(),
            $users
        );

        $this->entityManager->getTransactionManager()->run(function () use ($entity, $targetUserIds): void {
            $this->service->followEntityMass($entity, $targetUserIds, true);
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
     * Remove multiple users from followers after validating access for every target user.
     *
     * @param string[] $userIds
     * @throws BadRequest
     * @throws NotFound
     * @throws Forbidden
     */
    public function unlinkMultiple(string $entityType, string $id, array $userIds): void
    {
        if ($this->user->isPortal()) {
            throw new Forbidden();
        }

        $this->checkEditAccess($entityType);
        $this->checkBatchSize($userIds);

        $entity = $this->getEntityForEdit($entityType, $id);
        $users = $this->resolveTargetUsers($userIds);

        if ($users === []) {
            return;
        }

        if (count($users) === 1) {
            $this->service->unfollowEntity($entity, $users[0]->getId());

            return;
        }

        $targetUserIds = array_map(
            static fn (User $user): string => $user->getId(),
            $users
        );

        $this->entityManager->getTransactionManager()->run(function () use ($entity, $targetUserIds): void {
            $delete = DeleteBuilder::create()
                ->from(StreamSubscription::ENTITY_TYPE)
                ->where([
                    'userId' => $targetUserIds,
                    'entityId' => $entity->getId(),
                    'entityType' => $entity->getEntityType(),
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($delete);
        });
    }

    /**
     * @param string[] $userIds
     * @throws BadRequest
     */
    private function checkBatchSize(array $userIds): void
    {
        if (count($userIds) > self::MAX_BATCH_SIZE) {
            throw new BadRequest("Too many ids.");
        }
    }

    /**
     * @param string[] $userIds
     * @return list<User>
     * @throws Forbidden
     */
    private function resolveTargetUsers(array $userIds): array
    {
        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<string> $uniqueIds */
        $uniqueIds = [];

        foreach ($userIds as $userId) {
            $key = 'k:' . $userId;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $uniqueIds[] = $userId;
        }

        if ($uniqueIds === []) {
            return [];
        }

        $callerId = $this->user->getId();
        $followerManagementLevel = $this->acl->getPermissionLevel(Acl\Permission::FOLLOWER_MANAGEMENT);
        $portalLevel = $this->acl->getPermissionLevel(Acl\Permission::PORTAL);

        if (
            $followerManagementLevel === Acl\Table::LEVEL_NO &&
            $portalLevel !== Acl\Table::LEVEL_YES
        ) {
            foreach ($uniqueIds as $userId) {
                if ($callerId !== $userId) {
                    throw new Forbidden("No 'followerManagement' permission.");
                }
            }
        }

        $usersByKey = $this->loadUsersByIds($uniqueIds);

        /** @var list<User> $users */
        $users = [];

        foreach ($uniqueIds as $userId) {
            $user = $usersByKey['k:' . $userId] ?? null;

            if (!$user) {
                throw new Forbidden("No access to user.");
            }

            $this->assertTargetUserAccess(
                $user,
                $callerId === $userId,
                $followerManagementLevel,
                $portalLevel
            );

            $users[] = $user;
        }

        return $users;
    }

    /**
     * @param non-empty-list<string> $uniqueIds
     * @return array<string, User>
     */
    private function loadUsersByIds(array $uniqueIds): array
    {
        $repository = $this->entityManager->getRDBRepositoryByClass(User::class);

        if (count($uniqueIds) === 1) {
            $user = $repository->getById($uniqueIds[0]);

            if (!$user) {
                return [];
            }

            return ['k:' . $user->getId() => $user];
        }

        $collection = $repository
            ->where([
                Attribute::ID => $uniqueIds,
            ])
            ->find();

        /** @var array<string, User> $usersByKey */
        $usersByKey = [];

        foreach ($collection as $user) {
            $usersByKey['k:' . $user->getId()] = $user;
        }

        return $usersByKey;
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
        if (!$this->acl->tryCheck($entityType, Acl\Table::ACTION_READ)) {
            throw new Forbidden("No 'read' access to $entityType scope.");
        }

        if (!$this->acl->tryCheck($entityType, Acl\Table::ACTION_STREAM)) {
            throw new Forbidden("No 'stream' access to $entityType scope.");
        }

        if (!$this->hasStream($entityType)) {
            throw new NotFound("No stream.");
        }
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function checkEditAccess(string $entityType): void
    {
        if (!$this->acl->tryCheck($entityType, Acl\Table::ACTION_EDIT)) {
            throw new Forbidden("No 'edit' access to $entityType scope.");
        }

        if (!$this->acl->tryCheck($entityType, Acl\Table::ACTION_STREAM)) {
            throw new Forbidden("No 'stream' access to $entityType scope.");
        }

        if (!$this->hasStream($entityType)) {
            throw new NotFound("No stream.");
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertTargetCanFollow(Entity $entity, User $user): void
    {
        if ($user->getId() === $this->systemUser->getId() || $user->isSystem()) {
            $this->throwCannotAddFollower($user);
        }

        if (!$user->isActive()) {
            $this->throwCannotAddFollower($user);
        }

        try {
            $aclManager = $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            $this->throwCannotAddFollower($user);
        }

        if (
            !$aclManager->tryCheck($user, $entity, Acl\Table::ACTION_READ) ||
            !$aclManager->tryCheck($user, $entity, Acl\Table::ACTION_STREAM)
        ) {
            $this->throwCannotAddFollower($user);
        }
    }

    /**
     * @throws Forbidden
     */
    private function follow(Entity $entity, User $user): void
    {
        $result = $this->service->followEntity($entity, $user->getId(), true);

        if ($result) {
            return;
        }

        $this->throwCannotAddFollower($user);
    }

    /**
     * @throws Forbidden
     */
    private function throwCannotAddFollower(User $user): never
    {
        $canReadUserName =
            $this->acl->checkField(User::ENTITY_TYPE, User::FIELD_USER_NAME) &&
            !in_array(
                User::FIELD_USER_NAME,
                $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE),
                true
            );

        throw Forbidden::createWithBody(
            "Could not add user to followers.",
            ErrorBody::create()->withMessageTranslation(
                'couldNotAddFollowerUserHasNoAccessToStream',
                'Stream',
                ['userName' => $canReadUserName ? ($user->getUserName() ?? '') : '']
            )
        );
    }

    /**
     * @throws NotFound
     */
    private function loadEntityOrNull(string $entityType, string $id): ?Entity
    {
        if (!$this->entityManager->hasRepository($entityType)) {
            throw new NotFound("Record not found.");
        }

        $repository = $this->entityManager->getRepository($entityType);

        if (!$repository instanceof RDBRepository) {
            throw new NotFound("Record not found.");
        }

        return $repository->getById($id);
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     */
    private function getEntity(string $entityType, string $id): Entity
    {
        $entity = $this->loadEntityOrNull($entityType, $id);

        if (!$entity) {
            if ($this->hasCustomAccessRestrictionForNonAdmin($entityType)) {
                throw new Forbidden("No 'read' access.");
            }

            if ($this->metadata->get(['scopes', $entityType, 'acl']) === 'boolean') {
                if (!$this->acl->checkScope($entityType, Acl\Table::ACTION_READ)) {
                    throw new Forbidden("No 'read' access.");
                }

                if (!$this->acl->checkScope($entityType, Acl\Table::ACTION_STREAM)) {
                    throw new Forbidden("No 'stream' access.");
                }
            } else {
                if ($this->acl->getLevel($entityType, Acl\Table::ACTION_READ) !== Acl\Table::LEVEL_ALL) {
                    throw new Forbidden("No 'read' access.");
                }

                if ($this->acl->getLevel($entityType, Acl\Table::ACTION_STREAM) !== Acl\Table::LEVEL_ALL) {
                    throw new Forbidden("No 'stream' access.");
                }
            }

            throw new NotFound("Record not found.");
        }

        if (!$this->acl->tryCheck($entity, Acl\Table::ACTION_READ)) {
            throw new Forbidden("No 'read' access.");
        }

        if (!$this->acl->tryCheck($entity, Acl\Table::ACTION_STREAM)) {
            throw new Forbidden("No 'stream' access.");
        }

        return $entity;
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     */
    private function getEntityForEdit(string $entityType, string $id): Entity
    {
        $entity = $this->loadEntityOrNull($entityType, $id);

        if (!$entity) {
            if ($this->hasCustomAccessRestrictionForNonAdmin($entityType)) {
                throw new Forbidden("No 'edit' access.");
            }

            if ($this->metadata->get(['scopes', $entityType, 'acl']) === 'boolean') {
                if (!$this->acl->checkScope($entityType, Acl\Table::ACTION_EDIT)) {
                    throw new Forbidden("No 'edit' access.");
                }

                if (!$this->acl->checkScope($entityType, Acl\Table::ACTION_STREAM)) {
                    throw new Forbidden("No 'stream' access.");
                }
            } else {
                if ($this->acl->getLevel($entityType, Acl\Table::ACTION_EDIT) !== Acl\Table::LEVEL_ALL) {
                    throw new Forbidden("No 'edit' access.");
                }

                if ($this->acl->getLevel($entityType, Acl\Table::ACTION_STREAM) !== Acl\Table::LEVEL_ALL) {
                    throw new Forbidden("No 'stream' access.");
                }
            }

            throw new NotFound("Record not found.");
        }

        if (!$this->acl->tryCheck($entity, Acl\Table::ACTION_EDIT)) {
            throw new Forbidden("No 'edit' access.");
        }

        if (!$this->acl->tryCheck($entity, Acl\Table::ACTION_STREAM)) {
            throw new Forbidden("No 'stream' access.");
        }

        return $entity;
    }

    private function hasCustomAccessRestrictionForNonAdmin(string $entityType): bool
    {
        if ($this->user->isEffectiveAdmin()) {
            return false;
        }

        if ($this->metadata->get(['aclDefs', $entityType, 'accessCheckerClassName'])) {
            return true;
        }

        if ($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'mandatory'])) {
            return true;
        }

        return false;
    }

    /**
     * @throws Forbidden
     */
    private function assertTargetUserAccess(
        User $user,
        bool $isSelf,
        string $followerManagementLevel,
        string $portalLevel,
    ): void {
        if (!$this->acl->tryCheck($user, Acl\Table::ACTION_READ)) {
            throw new Forbidden("No access to user.");
        }

        if ($user->isPortal()) {
            if (
                $portalLevel !== Acl\Table::LEVEL_YES ||
                (!$this->user->isEffectiveAdmin() && !$user->isActive())
            ) {
                throw new Forbidden("No access to user.");
            }

            return;
        }

        if (
            !$isSelf &&
            (
                $followerManagementLevel === Acl\Table::LEVEL_NO ||
                !$this->acl->checkUserPermission($user, Acl\Permission::FOLLOWER_MANAGEMENT)
            )
        ) {
            throw new Forbidden("No access to user.");
        }
    }
}
