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

namespace Espo\Tools\Email;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Di\ConfigAware;
use Espo\Core\Di\ConfigSetter;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Error\Body;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Exception;
use RuntimeException;

class InboxService implements ConfigAware
{
    use ConfigSetter;

    private const int FOLDER_MAX_COUNT = 100;
    private const int FOLDER_MAX_LIMIT = 1000;
    public const int MAX_BATCH_SIZE = 200;
    private const int MAX_LOCK_RETRY_ATTEMPTS = 2;
    public function __construct(
        private User $user,
        private EntityManager $entityManager,
        private AclManager $aclManager,
        private Log $log,
        private SelectBuilderFactory $selectBuilderFactory,
        private WebSocketSubmission $webSocketSubmission,
        private GroupFolderApplier $groupFolderApplier,
    ) {}

    /**
     * @param string[] $idList
     * @throws BadRequest
     * @throws Conflict
     * @throws Forbidden
     * @throws NotFound
     */
    public function moveToFolderIdList(array $idList, ?string $folderId, ?string $userId = null): void
    {
        $resolvedUserId = $userId ?? $this->user->getId();
        $user = $this->getUser($resolvedUserId);

        if (!$this->aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No read access to Email.");
        }

        $sortedUniqueIds = $this->normalizeBatchIdList($idList);
        $normalizedFolderId = $folderId === Folder::INBOX ? null : $folderId;
        $targetGroupFolderId = $normalizedFolderId !== null && str_starts_with($normalizedFolderId, 'group:')
            ? substr($normalizedFolderId, 6)
            : null;
        $isGroupTarget = $targetGroupFolderId !== null;
        $isArchiveTarget = $normalizedFolderId === Folder::ARCHIVE;

        if ($normalizedFolderId !== null && !$isGroupTarget && !$isArchiveTarget) {
            if (
                $normalizedFolderId === '' ||
                $user->isPortal() ||
                !$this->aclManager->checkScope($user, EmailFolder::ENTITY_TYPE, Table::ACTION_READ)
            ) {
                throw new Forbidden("No access to folder.");
            }
        }

        if ($isGroupTarget && !$this->aclManager->checkScope($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("Cannot move to group folder. No access to folder.");
        }

        $isNestedTx = $this->entityManager->getTransactionManager()->isStarted();
        $candidateGroupFolderIds = $this->collectProvisionalGroupFolderIds($sortedUniqueIds, $targetGroupFolderId, $user);

        for ($attempt = 0; $attempt < self::MAX_LOCK_RETRY_ATTEMPTS; $attempt++) {
            /** @var list<string> $missingGroupFolderIds */
            $missingGroupFolderIds = [];

            $this->entityManager->getTransactionManager()->run(
                function () use (
                    $sortedUniqueIds,
                    $normalizedFolderId,
                    $isGroupTarget,
                    $isArchiveTarget,
                    $targetGroupFolderId,
                    $candidateGroupFolderIds,
                    $resolvedUserId,
                    $user,
                    $isNestedTx,
                    &$missingGroupFolderIds
                ): void {
                    $missingGroupFolderIds = [];

                    // Canonical Parent -> Child lock order:
                    // 1. Target personal EmailFolder (FOR SHARE),
                    // 2. Sorted target + provisional source GroupEmailFolders (ORDER BY id ASC FOR SHARE),
                    // 3. Sorted Email rows (ORDER BY id ASC FOR UPDATE).
                    if ($normalizedFolderId !== null && !$isGroupTarget && !$isArchiveTarget) {
                        $this->assertPersonalFolderAccess(
                            $normalizedFolderId,
                            $resolvedUserId,
                            $user,
                            lockForShare: true
                        );
                    }

                    $lockedGroupFolders = $candidateGroupFolderIds !== []
                        ? $this->lockGroupFoldersForShare($candidateGroupFolderIds)
                        : [];

                    $targetGroupFolder = null;

                    if ($isGroupTarget && $targetGroupFolderId !== null) {
                        $targetGroupFolder = $this->assertTargetGroupFolderAccess(
                            $targetGroupFolderId,
                            $lockedGroupFolders['k:' . $targetGroupFolderId] ?? null,
                            $user
                        );
                    }

                    if ($sortedUniqueIds === []) {
                        return;
                    }

                    $validatedEmails = $this->loadAndLockEmailsForUser($sortedUniqueIds, $user);

                    foreach ($validatedEmails as $email) {
                        $srcGroupFolder = $email->getGroupFolder();

                        if ($srcGroupFolder) {
                            if (!$this->aclManager->checkScope($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
                                throw new Forbidden("No access to current group folder.");
                            }

                            $srcGroupFolderId = $srcGroupFolder->getId();

                            if (!in_array($srcGroupFolderId, $candidateGroupFolderIds, true)) {
                                if ($isNestedTx) {
                                    throw new Conflict("Concurrent group folder change detected.");
                                }

                                $missingGroupFolderIds[] = $srcGroupFolderId;

                                continue;
                            }

                            $this->assertCurrentGroupFolderEntityAccess(
                                $lockedGroupFolders['k:' . $srcGroupFolderId] ?? null,
                                $user
                            );
                        }
                    }

                    if ($missingGroupFolderIds !== []) {
                        return;
                    }

                    foreach ($validatedEmails as $email) {
                        if ($isGroupTarget) {
                            if (!$this->aclManager->checkEntityEdit($user, $email)) {
                                throw Forbidden::createWithBody(
                                    "Cannot move to group folder. No edit access to email.",
                                    Body::create()->withMessageTranslation('groupMoveToNoEditAccess', 'Email')
                                );
                            }
                        } elseif ($isArchiveTarget) {
                            if ($email->getGroupFolder() && !$this->aclManager->checkEntityEdit($user, $email)) {
                                throw Forbidden::createWithBody(
                                    "Cannot move from group folder to Archive. No edit access to email.",
                                    Body::create()->withMessageTranslation('groupMoveToArchiveNoEditAccess', 'Email')
                                );
                            }
                        } elseif ($email->getGroupFolder()) {
                            if (!$this->aclManager->checkEntityEdit($user, $email)) {
                                throw Forbidden::createWithBody(
                                    "Cannot move out from group folder. No edit access to email.",
                                    Body::create()->withMessageTranslation('groupMoveOutNoEditAccess', 'Email')
                                );
                            }
                        }
                    }

                    foreach ($validatedEmails as $email) {
                        if ($isGroupTarget && $targetGroupFolder !== null) {
                            $this->applyMoveToGroupFolder($email, $targetGroupFolder, $user);

                            continue;
                        }

                        if ($isArchiveTarget) {
                            $this->applyMoveToArchive($email, $user, groupFolderVerified: true);

                            continue;
                        }

                        $this->applyMoveToPersonalOrInboxFolder($email, $normalizedFolderId, $resolvedUserId);
                    }
                }
            );

            if ($missingGroupFolderIds === []) {
                return;
            }

            $candidateGroupFolderIds = array_values(array_unique(array_merge(
                $candidateGroupFolderIds,
                $missingGroupFolderIds
            )));
            sort($candidateGroupFolderIds, SORT_STRING);
        }

        throw new Conflict("Concurrent group folder change detected.");
    }

    /**
     * @throws Conflict
     * @throws Forbidden
     * @throws NotFound
     */
    public function moveToFolder(string $id, ?string $folderId, ?string $userId = null): void
    {
        $isGroupTarget = $folderId !== null && str_starts_with($folderId, 'group:');

        try {
            $this->moveToFolderIdList([$id], $folderId, $userId);
        } catch (Exception $e) {
            if ($isGroupTarget) {
                $this->log->debug("Could not move email to group folder.", ['exception' => $e]);
            }

            throw $e;
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertPersonalFolderAccess(
        string $folderId,
        string $userId,
        User $user,
        bool $lockForShare = false,
    ): void {
        if (
            $folderId === '' ||
            $user->isPortal() ||
            !$this->aclManager->checkScope($user, EmailFolder::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            throw new Forbidden("No access to folder.");
        }

        $builder = $this->entityManager
            ->getRDBRepositoryByClass(EmailFolder::class)
            ->where([
                'id' => $folderId,
                'assignedUserId' => $userId,
            ]);

        if ($lockForShare) {
            $builder = $builder
                ->select($this->getOwnStorableAttributeList(EmailFolder::ENTITY_TYPE, [
                    Attribute::ID,
                    'name',
                    'assignedUserId',
                    'createdById',
                    Attribute::DELETED,
                ]))
                ->forShare();
        }

        $personalFolder = $builder->findOne();

        if (!$personalFolder || !$this->aclManager->checkEntityRead($user, $personalFolder)) {
            throw new Forbidden("No access to folder.");
        }
    }

    private function applyMoveToPersonalOrInboxFolder(Email $email, ?string $folderId, string $userId): void
    {
        if ($email->getGroupFolder()) {
            $email
                ->setGroupFolder(null)
                ->setGroupStatusFolder(null);

            $this->entityManager->saveEntity($email, [
                SaveOption::SKIP_MODIFIED_BY => true,
            ]);
        }

        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set([
                'folderId' => $folderId,
                'inTrash' => false,
                'inArchive' => false,
            ])
            ->where([
                Attribute::DELETED => false,
                'userId' => $userId,
                'emailId' => $email->getId(),
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    /**
     * @throws Forbidden
     */
    private function applyMoveToGroupFolder(Email $email, GroupEmailFolder $folder, User $user): void
    {
        $email
            ->setGroupFolder($folder)
            ->setGroupStatusFolder(null);

        $this->groupFolderApplier->apply($email, $folder);

        $this->entityManager->saveEntity($email, [
            SaveOption::SKIP_MODIFIED_BY => true,
        ]);

        $this->applyRetrieveFromArchive($email, $user, groupFolderVerified: true);
    }

    /**
     * @param string[] $idList
     * @throws BadRequest
     * @throws Conflict
     * @throws Forbidden
     * @throws NotFound
     */
    public function moveToTrashIdList(array $idList, ?string $userId = null): bool
    {
        $resolvedUserId = $userId ?? $this->user->getId();
        $user = $this->getUser($resolvedUserId);

        if (!$this->aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No read access to Email.");
        }

        $sortedUniqueIds = $this->normalizeBatchIdList($idList);

        if ($sortedUniqueIds === []) {
            return true;
        }

        $isNestedTx = $this->entityManager->getTransactionManager()->isStarted();
        $candidateGroupFolderIds = $this->collectProvisionalGroupFolderIds($sortedUniqueIds, null, $user);
        $notificationUpdated = false;

        for ($attempt = 0; $attempt < self::MAX_LOCK_RETRY_ATTEMPTS; $attempt++) {
            /** @var list<string> $missingGroupFolderIds */
            $missingGroupFolderIds = [];

            $this->entityManager->getTransactionManager()->run(
                function () use (
                    $sortedUniqueIds,
                    $candidateGroupFolderIds,
                    $resolvedUserId,
                    $user,
                    $isNestedTx,
                    &$notificationUpdated,
                    &$missingGroupFolderIds
                ): void {
                    $notificationUpdated = false;
                    $missingGroupFolderIds = [];

                    $lockedGroupFolders = $candidateGroupFolderIds !== []
                        ? $this->lockGroupFoldersForShare($candidateGroupFolderIds)
                        : [];

                    $validatedEmails = $this->loadAndLockEmailsForUser($sortedUniqueIds, $user);

                    foreach ($validatedEmails as $email) {
                        $srcGroupFolder = $email->getGroupFolder();

                        if ($srcGroupFolder) {
                            if (!$this->aclManager->checkScope($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
                                throw Forbidden::createWithBody(
                                    "Cannot move email from group folder to trash. No access to group folder.",
                                    Body::create()->withMessageTranslation('groupFolderNoAccess', 'Email')
                                );
                            }

                            $srcGroupFolderId = $srcGroupFolder->getId();

                            if (!in_array($srcGroupFolderId, $candidateGroupFolderIds, true)) {
                                if ($isNestedTx) {
                                    throw new Conflict("Concurrent group folder change detected.");
                                }

                                $missingGroupFolderIds[] = $srcGroupFolderId;

                                continue;
                            }

                            try {
                                $this->assertCurrentGroupFolderEntityAccess(
                                    $lockedGroupFolders['k:' . $srcGroupFolderId] ?? null,
                                    $user
                                );
                            } catch (Forbidden) {
                                throw Forbidden::createWithBody(
                                    "Cannot move email from group folder to trash. No access to group folder.",
                                    Body::create()->withMessageTranslation('groupFolderNoAccess', 'Email')
                                );
                            }

                            if (!$this->aclManager->checkEntityEdit($user, $email)) {
                                throw Forbidden::createWithBody(
                                    "Cannot move email from group folder to trash.",
                                    Body::create()->withMessageTranslation('groupMoveToTrashNoEditAccess', 'Email')
                                );
                            }
                        }
                    }

                    if ($missingGroupFolderIds !== []) {
                        return;
                    }

                    foreach ($validatedEmails as $email) {
                        if ($this->applyMoveToTrash($email, $resolvedUserId, submitWebSocket: false)) {
                            $notificationUpdated = true;
                        }
                    }
                }
            );

            if ($missingGroupFolderIds === []) {
                if ($notificationUpdated) {
                    $this->submitNotificationWebSocket($resolvedUserId);
                }

                return true;
            }

            $candidateGroupFolderIds = array_values(array_unique(array_merge(
                $candidateGroupFolderIds,
                $missingGroupFolderIds
            )));
            sort($candidateGroupFolderIds, SORT_STRING);
        }

        throw new Conflict("Concurrent group folder change detected.");
    }

    /**
     * @param string[] $idList
     * @throws BadRequest
     * @throws Conflict
     * @throws Forbidden
     * @throws NotFound
     */
    public function retrieveFromTrashIdList(array $idList, ?string $userId = null): void
    {
        $resolvedUserId = $userId ?? $this->user->getId();
        $user = $this->getUser($resolvedUserId);

        if (!$this->aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No read access to Email.");
        }

        $sortedUniqueIds = $this->normalizeBatchIdList($idList);

        if ($sortedUniqueIds === []) {
            return;
        }

        $isNestedTx = $this->entityManager->getTransactionManager()->isStarted();
        $candidateGroupFolderIds = $this->collectProvisionalGroupFolderIds($sortedUniqueIds, null, $user);

        for ($attempt = 0; $attempt < self::MAX_LOCK_RETRY_ATTEMPTS; $attempt++) {
            /** @var list<string> $missingGroupFolderIds */
            $missingGroupFolderIds = [];

            $this->entityManager->getTransactionManager()->run(
                function () use (
                    $sortedUniqueIds,
                    $candidateGroupFolderIds,
                    $resolvedUserId,
                    $user,
                    $isNestedTx,
                    &$missingGroupFolderIds
                ): void {
                    $missingGroupFolderIds = [];

                    $lockedGroupFolders = $candidateGroupFolderIds !== []
                        ? $this->lockGroupFoldersForShare($candidateGroupFolderIds)
                        : [];

                    $validatedEmails = $this->loadAndLockEmailsForUser($sortedUniqueIds, $user);

                    foreach ($validatedEmails as $email) {
                        $srcGroupFolder = $email->getGroupFolder();

                        if ($srcGroupFolder) {
                            if (!$this->aclManager->checkScope($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
                                throw Forbidden::createWithBody(
                                    "Cannot retrieve email from trash. No access to group folder.",
                                    Body::create()->withMessageTranslation('groupFolderNoAccess', 'Email')
                                );
                            }

                            $srcGroupFolderId = $srcGroupFolder->getId();

                            if (!in_array($srcGroupFolderId, $candidateGroupFolderIds, true)) {
                                if ($isNestedTx) {
                                    throw new Conflict("Concurrent group folder change detected.");
                                }

                                $missingGroupFolderIds[] = $srcGroupFolderId;

                                continue;
                            }

                            try {
                                $this->assertCurrentGroupFolderEntityAccess(
                                    $lockedGroupFolders['k:' . $srcGroupFolderId] ?? null,
                                    $user
                                );
                            } catch (Forbidden) {
                                throw Forbidden::createWithBody(
                                    "Cannot retrieve group folder email from trash. No access to group folder.",
                                    Body::create()->withMessageTranslation('groupFolderNoAccess', 'Email')
                                );
                            }

                            if (!$this->aclManager->checkEntityEdit($user, $email)) {
                                throw Forbidden::createWithBody(
                                    "Cannot retrieve group folder email from trash. No edit to email.",
                                    Body::create()->withMessageTranslation('notEditAccess', 'Email')
                                );
                            }
                        }
                    }

                    if ($missingGroupFolderIds !== []) {
                        return;
                    }

                    foreach ($validatedEmails as $email) {
                        $this->applyRetrieveFromTrash($email, $resolvedUserId);
                    }
                }
            );

            if ($missingGroupFolderIds === []) {
                return;
            }

            $candidateGroupFolderIds = array_values(array_unique(array_merge(
                $candidateGroupFolderIds,
                $missingGroupFolderIds
            )));
            sort($candidateGroupFolderIds, SORT_STRING);
        }

        throw new Conflict("Concurrent group folder change detected.");
    }

    /**
     * @throws Conflict
     * @throws NotFound
     * @throws Forbidden
     */
    public function moveToTrash(string $id, ?string $userId = null): void
    {
        $this->moveToTrashIdList([$id], $userId);
    }

    private function applyMoveToTrash(Email $email, string $userId, bool $submitWebSocket): bool
    {
        if ($email->getGroupFolder()) {
            $email->setGroupStatusFolder(Email::GROUP_STATUS_FOLDER_TRASH);
            $this->entityManager->saveEntity($email, [
                SaveOption::SKIP_MODIFIED_BY => true,
            ]);

            return false;
        }

        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set(['inTrash' => true])
            ->where([
                Attribute::DELETED => false,
                'userId' => $userId,
                'emailId' => $email->getId(),
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);

        return $this->applyMarkNotificationAsRead($email->getId(), $userId, $submitWebSocket);
    }

    /**
     * @throws Conflict
     * @throws Forbidden
     * @throws NotFound
     */
    public function retrieveFromTrash(string $id, ?string $userId = null): void
    {
        $this->retrieveFromTrashIdList([$id], $userId);
    }

    private function applyRetrieveFromTrash(Email $email, string $userId): void
    {
        if ($email->getGroupFolder()) {
            $email->setGroupStatusFolder(null);

            $this->entityManager->saveEntity($email, [
                SaveOption::SKIP_MODIFIED_BY => true,
            ]);

            return;
        }

        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set(['inTrash' => false])
            ->where([
                Attribute::DELETED => false,
                'userId' => $userId,
                'emailId' => $email->getId(),
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    /**
     * @param string[] $idList
     * @throws Forbidden
     * @throws NotFound
     */
    public function markAsReadIdList(array $idList, ?string $userId = null): void
    {
        $resolvedUserId = $userId ?? $this->user->getId();
        $validatedIds = $this->preValidateEmailIdsForUser($idList, $resolvedUserId);

        if ($validatedIds === []) {
            return;
        }

        $notificationUpdated = false;

        $this->entityManager->getTransactionManager()->run(
            function () use ($validatedIds, $resolvedUserId, &$notificationUpdated): void {
                $notificationUpdated = false;

                foreach ($validatedIds as $id) {
                    if ($this->applyMarkAsRead($id, $resolvedUserId, submitWebSocket: false)) {
                        $notificationUpdated = true;
                    }
                }
            }
        );

        if ($notificationUpdated) {
            $this->submitNotificationWebSocket($resolvedUserId);
        }
    }

    /**
     * @param string[] $idList
     * @throws Forbidden
     * @throws NotFound
     */
    public function markAsNotReadIdList(array $idList, ?string $userId = null): void
    {
        $resolvedUserId = $userId ?? $this->user->getId();
        $validatedIds = $this->preValidateEmailIdsForUser($idList, $resolvedUserId);

        if ($validatedIds === []) {
            return;
        }

        $this->entityManager->getTransactionManager()->run(
            function () use ($validatedIds, $resolvedUserId): void {
                foreach ($validatedIds as $id) {
                    $this->applyMarkAsNotRead($id, $resolvedUserId);
                }
            }
        );
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function markAsRead(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();
        $user = $this->getUser($userId);
        $this->getEmailForUser($id, $user);

        $notificationUpdated = false;

        $this->entityManager->getTransactionManager()->run(
            function () use ($id, $userId, &$notificationUpdated): void {
                $notificationUpdated = $this->applyMarkAsRead($id, $userId, submitWebSocket: false);
            }
        );

        if ($notificationUpdated) {
            $this->submitNotificationWebSocket($userId);
        }
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function markAsNotRead(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();
        $user = $this->getUser($userId);
        $this->getEmailForUser($id, $user);

        $this->applyMarkAsNotRead($id, $userId);
    }

    /**
     * @param string[] $idList
     * @throws Forbidden
     * @throws NotFound
     */
    public function markAsImportantIdList(array $idList, ?string $userId = null): void
    {
        $resolvedUserId = $userId ?? $this->user->getId();
        $validatedIds = $this->preValidateEmailIdsForUser($idList, $resolvedUserId);

        if ($validatedIds === []) {
            return;
        }

        $this->entityManager->getTransactionManager()->run(
            function () use ($validatedIds, $resolvedUserId): void {
                foreach ($validatedIds as $id) {
                    $this->applyMarkAsImportant($id, $resolvedUserId);
                }
            }
        );
    }

    /**
     * @param string[] $idList
     * @throws Forbidden
     * @throws NotFound
     */
    public function markAsNotImportantIdList(array $idList, ?string $userId = null): void
    {
        $resolvedUserId = $userId ?? $this->user->getId();
        $validatedIds = $this->preValidateEmailIdsForUser($idList, $resolvedUserId);

        if ($validatedIds === []) {
            return;
        }

        $this->entityManager->getTransactionManager()->run(
            function () use ($validatedIds, $resolvedUserId): void {
                foreach ($validatedIds as $id) {
                    $this->applyMarkAsNotImportant($id, $resolvedUserId);
                }
            }
        );
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function markAsImportant(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();
        $user = $this->getUser($userId);
        $this->getEmailForUser($id, $user);

        $this->applyMarkAsImportant($id, $userId);
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function markAsNotImportant(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();
        $user = $this->getUser($userId);
        $this->getEmailForUser($id, $user);

        $this->applyMarkAsNotImportant($id, $userId);
    }

    /**
     * @param string[] $idList
     * @return list<string>
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     */
    private function preValidateEmailIdsForUser(array $idList, string $userId): array
    {
        $user = $this->getUser($userId);

        if (!$this->aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No read access to Email.");
        }

        $uniqueIds = $this->normalizeBatchIdList($idList);

        foreach ($uniqueIds as $id) {
            $this->getEmailForUser($id, $user);
        }

        return $uniqueIds;
    }

    /**
     * @param string[] $idList
     * @return list<string>
     * @throws BadRequest
     */
    private function normalizeBatchIdList(array $idList): array
    {
        if (count($idList) > self::MAX_BATCH_SIZE) {
            throw new BadRequest("Too many IDs.");
        }

        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<string> $uniqueIds */
        $uniqueIds = [];

        foreach ($idList as $id) {
            $key = 'k:' . $id;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $uniqueIds[] = $id;
        }

        sort($uniqueIds, SORT_STRING);

        return $uniqueIds;
    }

    /**
     * @param list<string> $sortedUniqueIds
     * @return list<Email>
     * @throws Forbidden
     * @throws NotFound
     */
    private function loadAndLockEmailsForUser(array $sortedUniqueIds, User $user): array
    {
        $ownSelect = $this->getOwnEmailStorableAttributeList();

        $collection = $this->entityManager
            ->getRDBRepositoryByClass(Email::class)
            ->select($ownSelect)
            ->where([Attribute::ID => $sortedUniqueIds])
            ->order(Attribute::ID)
            ->forUpdate()
            ->find();

        /** @var array<string, Email> $byKey */
        $byKey = [];

        foreach ($collection as $email) {
            $byKey['k:' . $email->getId()] = $email;
        }

        /** @var list<Email> $result */
        $result = [];

        foreach ($sortedUniqueIds as $id) {
            $email = $byKey['k:' . $id] ?? null;

            if ($email === null) {
                if (!$this->aclManager->checkReadAll($user, Email::ENTITY_TYPE)) {
                    throw new Forbidden("No read access to email.");
                }

                throw new NotFound();
            }

            if (!$this->aclManager->checkEntityRead($user, $email)) {
                throw new Forbidden("No read access to email.");
            }

            $result[] = $email;
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function getOwnEmailStorableAttributeList(): array
    {
        return $this->getOwnStorableAttributeList(Email::ENTITY_TYPE, [
            Attribute::ID,
            'name',
            'status',
            'groupFolderId',
            'groupStatusFolder',
            'assignedUserId',
            'createdById',
            'modifiedById',
            'modifiedAt',
            Attribute::DELETED,
        ]);
    }

    /**
     * Returns own-table storable attributes (excluding foreign/select-join attributes) so
     * FOR UPDATE / FOR SHARE queries avoid LEFT JOINs (PostgreSQL-safe) and never reference
     * columns absent from the target entity schema.
     *
     * @param list<string> $fallback
     * @return list<string>
     */
    private function getOwnStorableAttributeList(string $entityType, array $fallback): array
    {
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        if ($entityDefs === null) {
            return $fallback;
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

        return $list !== [] ? $list : $fallback;
    }

    private function applyMarkAsRead(string $id, string $userId, bool $submitWebSocket = true): bool
    {
        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set(['isRead' => true])
            ->where([
                Attribute::DELETED => false,
                'userId' => $userId,
                'emailId' => $id,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);

        return $this->applyMarkNotificationAsRead($id, $userId, $submitWebSocket);
    }

    private function applyMarkAsNotRead(string $id, string $userId): void
    {
        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set(['isRead' => false])
            ->where([
                Attribute::DELETED => false,
                'userId' => $userId,
                'emailId' => $id,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    private function applyMarkAsImportant(string $id, string $userId): void
    {
        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set(['isImportant' => true])
            ->where([
                Attribute::DELETED => false,
                'userId' => $userId,
                'emailId' => $id,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    private function applyMarkAsNotImportant(string $id, string $userId): void
    {
        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set(['isImportant' => false])
            ->where([
                Attribute::DELETED => false,
                'userId' => $userId,
                'emailId' => $id,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function markAllAsRead(?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();
        $user = $this->getUser($userId);

        if (
            $this->user->isPortal() ||
            $user->isPortal() ||
            !$this->aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            throw new Forbidden("No read access to Email.");
        }

        $this->entityManager->getTransactionManager()->run(
            function () use ($userId): void {
                $update = $this->entityManager
                    ->getQueryBuilder()
                    ->update()
                    ->in(Email::RELATIONSHIP_EMAIL_USER)
                    ->set(['isRead' => true])
                    ->where([
                        Attribute::DELETED => false,
                        'userId' => $userId,
                        'isRead' => false,
                    ])
                    ->build();

                $this->entityManager->getQueryExecutor()->execute($update);

                $update = $this
                    ->entityManager
                    ->getQueryBuilder()
                    ->update()
                    ->in(Notification::ENTITY_TYPE)
                    ->set(['read' => true])
                    ->where([
                        Attribute::DELETED => false,
                        'userId' => $userId,
                        'relatedType' => Email::ENTITY_TYPE,
                        'read' => false,
                        'type' => Notification::TYPE_EMAIL_RECEIVED,
                    ])
                    ->build();

                $this->entityManager->getQueryExecutor()->execute($update);
            }
        );

        $this->submitNotificationWebSocket($userId);
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function markNotificationAsRead(string $id, string $userId): void
    {
        $user = $this->getUser($userId);
        $this->getEmailForUser($id, $user);

        $this->applyMarkNotificationAsRead($id, $userId, submitWebSocket: true);
    }

    private function applyMarkNotificationAsRead(string $id, string $userId, bool $submitWebSocket = true): bool
    {
        $notification = $this->entityManager
            ->getRDBRepositoryByClass(Notification::class)
            ->where([
                'userId' => $userId,
                'relatedType' => Email::ENTITY_TYPE,
                'relatedId' => $id,
                'read' => false,
                'type' => Notification::TYPE_EMAIL_RECEIVED,
            ])
            ->findOne();

        if (!$notification) {
            return false;
        }

        $notification->setRead();
        $this->entityManager->saveEntity($notification);

        if ($submitWebSocket) {
            $this->submitNotificationWebSocket($userId);
        }

        return true;
    }

    private function submitNotificationWebSocket(string $userId): void
    {
        $transactionManager = $this->entityManager->getTransactionManager();

        if ($transactionManager->isStarted()) {
            $transactionManager->addAfterCommitCallback(
                function () use ($userId): void {
                    $this->webSocketSubmission->submit('newNotification', $userId);
                }
            );

            return;
        }

        $this->webSocketSubmission->submit('newNotification', $userId);
    }

    /**
     * @return array<string, int>
     * @throws Forbidden
     */
    public function getFoldersNotReadCounts(): array
    {
        if (!$this->aclManager->checkScope($this->user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No read access to Email.");
        }

        $data = [];

        $selectBuilder = $this->selectBuilderFactory
            ->create()
            ->from(Email::ENTITY_TYPE)
            ->withAccessControlFilter();

        $draftsSelectBuilder = clone $selectBuilder;

        $selectBuilder->withWhere(
            WhereItem::fromRaw([
                'type' => 'isTrue',
                'attribute' => 'isNotRead',
            ])
        );

        $folderIdList = [Folder::INBOX, Folder::DRAFTS];
        $folderLimit = $this->resolveFolderLimit();

        if (
            !$this->user->isPortal() &&
            $this->aclManager->checkScope($this->user, EmailFolder::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            try {
                $emailFolderQuery = $this->selectBuilderFactory
                    ->create()
                    ->from(EmailFolder::ENTITY_TYPE)
                    ->withAccessControlFilter()
                    ->build();

                $emailFolderList = $this->entityManager
                    ->getRDBRepository(EmailFolder::ENTITY_TYPE)
                    ->clone($emailFolderQuery)
                    ->where([
                        'assignedUserId' => $this->user->getId(),
                    ])
                    ->order('order')
                    ->order(Attribute::ID)
                    ->limit(0, $folderLimit)
                    ->find();

                foreach ($emailFolderList as $folder) {
                    if (!$this->aclManager->checkEntityRead($this->user, $folder)) {
                        continue;
                    }

                    $folderIdList[] = $folder->getId();
                }
            } catch (Forbidden|NotAvailable) {
            } catch (BadRequest $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        }

        if (
            !$this->user->isPortal() &&
            $this->aclManager->checkScope($this->user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            try {
                $groupFolderQuery = $this->selectBuilderFactory
                    ->create()
                    ->from(GroupEmailFolder::ENTITY_TYPE)
                    ->withAccessControlFilter()
                    ->build();

                $groupFolderList = $this->entityManager
                    ->getRDBRepositoryByClass(GroupEmailFolder::class)
                    ->clone($groupFolderQuery)
                    ->order('order')
                    ->order(Attribute::ID)
                    ->limit(0, $folderLimit)
                    ->find();

                foreach ($groupFolderList as $folder) {
                    if (!$this->aclManager->checkEntityRead($this->user, $folder)) {
                        continue;
                    }

                    $folderIdList[] = 'group:' . $folder->getId();
                }
            } catch (Forbidden|NotAvailable) {
            } catch (BadRequest $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        }

        foreach ($folderIdList as $folderId) {
            $itemSelectBuilder = clone $selectBuilder;

            if ($folderId === Folder::DRAFTS) {
                $itemSelectBuilder = clone $draftsSelectBuilder;
            }

            $itemSelectBuilder->withWhere(
                WhereItem::fromRaw([
                    'type' => 'inFolder',
                    'attribute' => 'folderId',
                    'value' => $folderId,
                ])
            );

            try {
                $data[$folderId] = $this->entityManager
                    ->getRDBRepository(Email::ENTITY_TYPE)
                    ->clone($itemSelectBuilder->build())
                    ->count();
            } catch (Forbidden $e) {
                throw $e;
            } catch (BadRequest $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        }

        return $data;
    }

    /**
     * @throws Forbidden
     */
    public function moveToArchive(Email $email, User $user): void
    {
        $this->applyMoveToArchive($email, $user, groupFolderVerified: false);
    }

    /**
     * @throws Forbidden
     */
    private function applyMoveToArchive(Email $email, User $user, bool $groupFolderVerified = false): void
    {
        if (!$this->aclManager->checkEntityRead($user, $email)) {
            throw new Forbidden("No read access to email.");
        }

        if ($email->getGroupFolder()) {
            if (!$groupFolderVerified) {
                $this->checkCurrentGroupFolder($email->getGroupFolder()->getId(), $user);
            }

            if (!$this->aclManager->checkEntityEdit($user, $email)) {
                throw Forbidden::createWithBody(
                    "Cannot move from group folder to Archive. No edit access to email.",
                    Body::create()->withMessageTranslation('groupMoveToArchiveNoEditAccess', 'Email')
                );
            }

            $email->setGroupStatusFolder(Email::GROUP_STATUS_FOLDER_ARCHIVE);
            $this->entityManager->saveEntity($email, [
                SaveOption::SKIP_MODIFIED_BY => true,
            ]);

            return;
        }

        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set([
                'folderId' => null,
                'inArchive' => true,
                'inTrash' => false,
            ])
            ->where([
                Attribute::DELETED => false,
                'userId' => $user->getId(),
                'emailId' => $email->getId(),
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    /**
     * @throws Forbidden
     */
    public function retrieveFromArchive(Email $email, User $user): void
    {
        $this->applyRetrieveFromArchive($email, $user, groupFolderVerified: false);
    }

    /**
     * @throws Forbidden
     */
    private function applyRetrieveFromArchive(Email $email, User $user, bool $groupFolderVerified = false): void
    {
        if (!$this->aclManager->checkEntityRead($user, $email)) {
            throw new Forbidden("No read access to email.");
        }

        if ($email->getGroupFolder()) {
            if (!$groupFolderVerified) {
                $this->checkCurrentGroupFolder($email->getGroupFolder()->getId(), $user);
            }

            if ($email->getGroupStatusFolder() === Email::GROUP_STATUS_FOLDER_ARCHIVE) {
                if (!$this->aclManager->checkEntityEdit($user, $email)) {
                    throw new Forbidden("Cannot retrieve group folder email from archive. No edit access to email.");
                }

                $email->setGroupStatusFolder(null);
                $this->entityManager->saveEntity($email, [
                    SaveOption::SKIP_MODIFIED_BY => true,
                ]);
            }
        }

        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set([
                'folderId' => null,
                'inArchive' => false,
            ])
            ->where([
                Attribute::DELETED => false,
                'userId' => $user->getId(),
                'emailId' => $email->getId(),
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    /**
     * @param list<string> $sortedUniqueEmailIds
     * @return list<string>
     */
    private function collectProvisionalGroupFolderIds(
        array $sortedUniqueEmailIds,
        ?string $targetGroupFolderId,
        User $user,
    ): array {
        if (!$this->aclManager->checkScope($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
            return [];
        }

        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<string> $ids */
        $ids = [];

        if ($targetGroupFolderId !== null && $targetGroupFolderId !== '') {
            $seen['k:' . $targetGroupFolderId] = true;
            $ids[] = $targetGroupFolderId;
        }

        if ($sortedUniqueEmailIds !== []) {
            $provisional = $this->entityManager
                ->getRDBRepositoryByClass(Email::class)
                ->select($this->getOwnEmailStorableAttributeList())
                ->where([Attribute::ID => $sortedUniqueEmailIds])
                ->find();

            foreach ($provisional as $email) {
                if (!$this->aclManager->checkEntityRead($user, $email)) {
                    continue;
                }

                $groupFolder = $email->getGroupFolder();

                if (!$groupFolder) {
                    continue;
                }

                $gfId = $groupFolder->getId();

                if ($gfId === '') {
                    continue;
                }

                $key = 'k:' . $gfId;

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $ids[] = $gfId;
            }
        }

        sort($ids, SORT_STRING);

        if (
            $ids !== [] &&
            !$this->aclManager->checkReadAll($user, GroupEmailFolder::ENTITY_TYPE)
        ) {
            $provisionalFolders = $this->entityManager
                ->getRDBRepositoryByClass(GroupEmailFolder::class)
                ->select($this->getOwnStorableAttributeList(GroupEmailFolder::ENTITY_TYPE, [
                    Attribute::ID,
                    'name',
                    'order',
                    'createdById',
                    Attribute::DELETED,
                ]))
                ->where([Attribute::ID => $ids])
                ->find();

            /** @var array<string, GroupEmailFolder> $folderMap */
            $folderMap = [];

            foreach ($provisionalFolders as $folder) {
                $folderMap['k:' . $folder->getId()] = $folder;
            }

            /** @var list<string> $authorizedIds */
            $authorizedIds = [];

            foreach ($ids as $gfId) {
                $folder = $folderMap['k:' . $gfId] ?? null;
                $isTarget = $targetGroupFolderId !== null && $gfId === $targetGroupFolderId;

                if (!$folder || !$this->aclManager->checkEntityRead($user, $folder)) {
                    throw new Forbidden(
                        $isTarget
                            ? "No access to group folder."
                            : "No access to current group folder."
                    );
                }

                $authorizedIds[] = $gfId;
            }

            return $authorizedIds;
        }

        return $ids;
    }

    /**
     * @param list<string> $sortedGroupFolderIds
     * @return array<string, GroupEmailFolder>
     */
    private function lockGroupFoldersForShare(array $sortedGroupFolderIds): array
    {
        $collection = $this->entityManager
            ->getRDBRepositoryByClass(GroupEmailFolder::class)
            ->select($this->getOwnStorableAttributeList(GroupEmailFolder::ENTITY_TYPE, [
                Attribute::ID,
                'name',
                'order',
                'createdById',
                Attribute::DELETED,
            ]))
            ->where([Attribute::ID => $sortedGroupFolderIds])
            ->order(Attribute::ID)
            ->forShare()
            ->find();

        /** @var array<string, GroupEmailFolder> $map */
        $map = [];

        foreach ($collection as $folder) {
            $map['k:' . $folder->getId()] = $folder;
        }

        return $map;
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function assertTargetGroupFolderAccess(
        string $folderId,
        ?GroupEmailFolder $folder,
        User $user,
    ): GroupEmailFolder {
        if (!$this->aclManager->checkScope($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("Cannot move to group folder. No access to folder.");
        }

        if ($folderId === '' || $folder === null) {
            if (!$this->aclManager->checkReadAll($user, GroupEmailFolder::ENTITY_TYPE)) {
                throw new Forbidden("Cannot move to group folder. No access to folder.");
            }

            throw new NotFound("Group folder not found.");
        }

        if (!$this->aclManager->checkEntityRead($user, $folder)) {
            throw new Forbidden("Cannot move to group folder. No access to folder.");
        }

        return $folder;
    }

    /**
     * @throws Forbidden
     */
    private function assertCurrentGroupFolderEntityAccess(?GroupEmailFolder $folder, User $user): void
    {
        if (!$this->aclManager->checkScope($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No access to current group folder.");
        }

        if ($folder === null) {
            if (!$this->aclManager->checkReadAll($user, GroupEmailFolder::ENTITY_TYPE)) {
                throw new Forbidden("No access to current group folder.");
            }

            return;
        }

        if (!$this->aclManager->checkEntityRead($user, $folder)) {
            throw new Forbidden("No access to current group folder.");
        }
    }

    /**
     * @throws Forbidden
     */
    private function checkCurrentGroupFolder(string $folderId, User $user): void
    {
        if (!$this->aclManager->checkScope($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No access to current group folder.");
        }

        /** @var ?GroupEmailFolder $folder */
        $folder = $this->entityManager->getEntityById(GroupEmailFolder::ENTITY_TYPE, $folderId);

        $this->assertCurrentGroupFolderEntityAccess($folder, $user);
    }

    private function resolveFolderLimit(): int
    {
        /** @var ?Config $config */
        $config = $this->config;
        $rawLimit = $config !== null ? $config->get('emailFolderMaxCount') : null;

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
     * @throws NotFound
     */
    private function getUser(string $userId): User
    {
        if ($userId !== $this->user->getId() && !$this->aclManager->checkAdmin($this->user)) {
            throw new Forbidden("No access to modify another user's inbox.");
        }

        $user = $userId === $this->user->getId() ?
            $this->user :
            $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user) {
            throw new NotFound("User not found.");
        }

        return $user;
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function getEmailForUser(string $id, User $user): Email
    {
        if (!$this->aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No read access to Email.");
        }

        $email = $this->entityManager->getRDBRepositoryByClass(Email::class)->getById($id);

        if (!$email) {
            if (!$this->aclManager->checkReadAll($user, Email::ENTITY_TYPE)) {
                throw new Forbidden("No read access to email.");
            }

            throw new NotFound();
        }

        if (!$this->aclManager->checkEntityRead($user, $email)) {
            throw new Forbidden("No read access to email.");
        }

        return $email;
    }
}
