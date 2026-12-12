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

namespace Espo\Tools\Stream\Jobs;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\AclManager;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\Job;
use Espo\Core\Job\Job\Data;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Util;
use Espo\Entities\Note;
use Espo\Entities\StreamSubscription;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Notification\HookProcessor\Params;
use Espo\Tools\Stream\Service as Service;
use Espo\Tools\Notification\Service as NotificationService;
use Espo\Entities\User;

/**
 * Handles auto-follow.
 */
class AutoFollow implements Job, InjectableFactoryAware
{
    private const int BATCH_SIZE = 500;

    private ?InjectableFactory $injectableFactory = null;

    public function __construct(
        private Service $service,
        private NotificationService $notificationService,
        private AclManager $aclManager,
        private EntityManager $entityManager,
        private ?UserAclManagerProvider $userAclManagerProvider = null,
    ) {}

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
    }

    public function run(Data $data): void
    {
        $entityType = $data->get('entityType');
        $entityId = $data->get('entityId');

        if (!is_string($entityId) || $entityId === '' || !is_string($entityType) || $entityType === '') {
            return;
        }

        $rawUserIdList = $data->get('userIdList');

        if (!is_array($rawUserIdList)) {
            return;
        }

        $userIdList = $this->normalizeIdList($rawUserIdList);

        if ($userIdList === []) {
            return;
        }

        if (
            !$this->service->checkIsEnabled($entityType) ||
            !$this->entityManager->hasRepository($entityType)
        ) {
            return;
        }

        $entity = $this->entityManager->getEntityById($entityType, $entityId);

        if (!$entity) {
            return;
        }

        $userRepository = $this->entityManager->getRDBRepositoryByClass(User::class);
        /** @var list<string> $eligibleUserIdList */
        $eligibleUserIdList = [];
        /** @var array<string, true> $seenCanonicalUserIds */
        $seenCanonicalUserIds = [];

        foreach (array_chunk($userIdList, self::BATCH_SIZE) as $userIdChunk) {
            /** @var array<string, true> $requestedKeySet */
            $requestedKeySet = [];

            foreach ($userIdChunk as $requestedId) {
                $requestedKeySet["\0" . $requestedId] = true;
            }

            $userCollection = $userRepository
                ->where([
                    Attribute::ID => $userIdChunk,
                    User::ATTR_IS_ACTIVE => true,
                ])
                ->find();

            /** @var array<string, User> $usersById */
            $usersById = [];
            $returnedCount = 0;
            $unmatchedReturnedCount = 0;
            $hasNonPrintableAsciiReturned = false;
            /** @var array<string, true> $returnedFoldedSet */
            $returnedFoldedSet = [];
            /** @var array<string, true> $returnedTrimmedSet */
            $returnedTrimmedSet = [];

            foreach ($userCollection as $user) {
                $canonicalId = $user->getId();
                $exactKey = "\0" . $canonicalId;
                $usersById[$exactKey] = $user;
                $returnedCount++;

                if (!isset($requestedKeySet[$exactKey])) {
                    $unmatchedReturnedCount++;
                }

                if (!$hasNonPrintableAsciiReturned && preg_match('/[^\x20-\x7E]/', $canonicalId) === 1) {
                    $hasNonPrintableAsciiReturned = true;
                }

                $returnedFoldedSet["\0" . mb_strtolower($canonicalId, 'UTF-8')] = true;
                $returnedTrimmedSet["\0" . mb_strtolower(rtrim($canonicalId, ' '), 'UTF-8')] = true;
            }

            foreach ($userIdChunk as $userId) {
                $user = $usersById["\0" . $userId] ?? null;

                if (
                    $user === null &&
                    $returnedCount > 0 &&
                    $this->shouldFallbackCollationLookup(
                        $userId,
                        $unmatchedReturnedCount,
                        $hasNonPrintableAsciiReturned,
                        $returnedFoldedSet,
                        $returnedTrimmedSet,
                    )
                ) {
                    $fallbackUser = $userRepository
                        ->where([
                            Attribute::ID => $userId,
                            User::ATTR_IS_ACTIVE => true,
                        ])
                        ->findOne();

                    if ($fallbackUser instanceof User) {
                        $user = $fallbackUser;
                    }
                }

                if (!$user || !$user->isActive() || $user->isSystem()) {
                    continue;
                }

                $canonicalUserId = $user->getId();
                $canonicalUserKey = "\0" . $canonicalUserId;

                if (isset($seenCanonicalUserIds[$canonicalUserKey])) {
                    continue;
                }

                $seenCanonicalUserIds[$canonicalUserKey] = true;

                try {
                    $aclManager = $this->resolveUserAclManager($user);
                    $hasAccess = $aclManager->checkEntityStream($user, $entity) &&
                        $aclManager->checkEntityRead($user, $entity);
                } catch (NotAvailable|AclNotImplemented) {
                    $hasAccess = false;
                }

                if ($hasAccess) {
                    $eligibleUserIdList[] = $canonicalUserId;
                }
            }
        }

        if ($eligibleUserIdList === []) {
            return;
        }

        $subscriptionRepository = $this->entityManager->getRDBRepository(StreamSubscription::ENTITY_TYPE);
        /** @var list<string> $toFollowUserIdList */
        $toFollowUserIdList = [];

        foreach (array_chunk($eligibleUserIdList, self::BATCH_SIZE) as $userIdChunk) {
            /** @var array<string, true> $requestedKeySet */
            $requestedKeySet = [];

            foreach ($userIdChunk as $requestedId) {
                $requestedKeySet["\0" . $requestedId] = true;
            }

            $existingCollection = $subscriptionRepository
                ->select(['userId'])
                ->where([
                    'entityType' => $entityType,
                    'entityId' => $entityId,
                    'userId' => $userIdChunk,
                ])
                ->find();

            /** @var array<string, true> $existingSet */
            $existingSet = [];
            $returnedCount = 0;
            $unmatchedReturnedCount = 0;
            $hasNonPrintableAsciiReturned = false;
            /** @var array<string, true> $returnedFoldedSet */
            $returnedFoldedSet = [];
            /** @var array<string, true> $returnedTrimmedSet */
            $returnedTrimmedSet = [];

            foreach ($existingCollection as $existing) {
                $existingUserId = $existing->get('userId');

                if (is_string($existingUserId) || is_int($existingUserId)) {
                    $existingStr = (string) $existingUserId;
                    $exactKey = "\0" . $existingStr;
                    $existingSet[$exactKey] = true;
                    $returnedCount++;

                    if (!isset($requestedKeySet[$exactKey])) {
                        $unmatchedReturnedCount++;
                    }

                    if (!$hasNonPrintableAsciiReturned && preg_match('/[^\x20-\x7E]/', $existingStr) === 1) {
                        $hasNonPrintableAsciiReturned = true;
                    }

                    $returnedFoldedSet["\0" . mb_strtolower($existingStr, 'UTF-8')] = true;
                    $returnedTrimmedSet["\0" . mb_strtolower(rtrim($existingStr, ' '), 'UTF-8')] = true;
                }
            }

            foreach ($userIdChunk as $userId) {
                if (isset($existingSet["\0" . $userId])) {
                    continue;
                }

                if (
                    $returnedCount > 0 &&
                    $this->shouldFallbackCollationLookup(
                        $userId,
                        $unmatchedReturnedCount,
                        $hasNonPrintableAsciiReturned,
                        $returnedFoldedSet,
                        $returnedTrimmedSet,
                    ) &&
                    $this->service->checkIsFollowed($entity, $userId)
                ) {
                    continue;
                }

                $toFollowUserIdList[] = $userId;
            }
        }

        if ($toFollowUserIdList === []) {
            return;
        }

        $this->service->followEntityMass($entity, $toFollowUserIdList, true);

        $notes = $this->entityManager
            ->getRDBRepositoryByClass(Note::class)
            ->where([
                'parentType' => $entityType,
                'parentId' => $entityId,
            ])
            ->order('number')
            ->find();

        // Group all notifications.
        $params = new Params(Util::generateId());

        foreach ($notes as $note) {
            $this->notificationService->notifyAboutNote($toFollowUserIdList, $note, $params);
        }
    }

    /**
     * @param array<mixed> $idList
     * @return list<string>
     */
    private function normalizeIdList(array $idList): array
    {
        $seenIds = [];
        /** @var list<string> $uniqueIdList */
        $uniqueIdList = [];

        foreach ($idList as $id) {
            if (!is_string($id) || $id === '') {
                continue;
            }

            $key = "\0" . $id;

            if (isset($seenIds[$key])) {
                continue;
            }

            $seenIds[$key] = true;
            $uniqueIdList[] = $id;
        }

        return $uniqueIdList;
    }

    /**
     * @throws NotAvailable
     */
    private function resolveUserAclManager(User $user): AclManager
    {
        if ($this->userAclManagerProvider === null && $this->injectableFactory !== null) {
            $this->userAclManagerProvider = $this->injectableFactory->create(UserAclManagerProvider::class);
        }

        if ($this->userAclManagerProvider !== null) {
            return $this->userAclManagerProvider->get($user);
        }

        if ($user->isPortal()) {
            throw new NotAvailable('UserAclManagerProvider is not available for portal user.');
        }

        return $this->aclManager;
    }

    /**
     * Conservative guard for triggering DB-native single-ID fallback when a batch IN() query
     * returned rows that did not match a requested ID by exact binary key (e.g. MariaDB
     * CI/AI/PAD-SPACE/UCA collations). Never guesses in PHP so PostgreSQL CS isolation is preserved.
     *
     * @param array<string, true> $returnedFoldedSet
     * @param array<string, true> $returnedTrimmedSet
     */
    private function shouldFallbackCollationLookup(
        string $requestedId,
        int $unmatchedReturnedCount,
        bool $hasNonPrintableAsciiReturned,
        array $returnedFoldedSet,
        array $returnedTrimmedSet,
    ): bool {
        if ($unmatchedReturnedCount > 0 || $hasNonPrintableAsciiReturned) {
            return true;
        }

        if (preg_match('/[^\x20-\x7E]/', $requestedId) === 1) {
            return true;
        }

        if (isset($returnedFoldedSet["\0" . mb_strtolower($requestedId, 'UTF-8')])) {
            return true;
        }

        return isset($returnedTrimmedSet["\0" . mb_strtolower(rtrim($requestedId, ' '), 'UTF-8')]);
    }
}
