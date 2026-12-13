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
use Espo\Core\Exceptions\Error\Body;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Link;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SelectBuilder;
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
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Exception;
use PDO;
use RuntimeException;

class InboxService implements ConfigAware
{
    use ConfigSetter;

    private const int FOLDER_MAX_COUNT = 100;
    private const int FOLDER_MAX_LIMIT = 1000;
    private const int BULK_ID_CHUNK_SIZE = 500;
    private const int EMAIL_HYDRATION_CHUNK_SIZE = 100;
    private const int FOLDER_ID_CHUNK_SIZE = 1000;
    private const string FOLDER_ID_ALIAS = 'folderId';
    private const string SUBQUERY_FOLDER_ALIAS = 'folder';
    private const string COUNT_ALIAS = 'count';
    /** @var string[] */
    private const array SPECIAL_FOLDER_ID_LIST = [
        Folder::ALL,
        Folder::INBOX,
        Folder::SENT,
        Folder::DRAFTS,
        Folder::IMPORTANT,
        Folder::ARCHIVE,
        Folder::TRASH,
    ];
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

        $normalizedFolderId = $folderId === Folder::INBOX ? null : $folderId;
        $isGroupTarget = false;
        $isArchiveTarget = $normalizedFolderId === Folder::ARCHIVE;
        $targetGroupFolder = null;

        if ($normalizedFolderId !== null && str_starts_with($normalizedFolderId, 'group:')) {
            $isGroupTarget = true;
            $targetGroupFolder = $this->getGroupFolderForUser(substr($normalizedFolderId, 6), $user);
        } elseif ($normalizedFolderId !== null && !$isArchiveTarget) {
            $this->assertPersonalFolderAccess($normalizedFolderId, $resolvedUserId, $user);
        }

        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<Email> $validatedEmails */
        $validatedEmails = [];

        foreach ($idList as $id) {
            $key = 'k:' . $id;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $email = $this->getEmailForUser($id, $user);

            if ($email->getGroupFolder()) {
                $this->checkCurrentGroupFolder($email->getGroupFolder()->getId(), $user);
            }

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

            $validatedEmails[] = $email;
        }

        if ($validatedEmails === []) {
            return;
        }

        $this->entityManager->getTransactionManager()->run(
            function () use (
                $validatedEmails,
                $normalizedFolderId,
                $isGroupTarget,
                $isArchiveTarget,
                $targetGroupFolder,
                $resolvedUserId,
                $user
            ): void {
                foreach ($validatedEmails as $email) {
                    if ($isGroupTarget && $targetGroupFolder !== null) {
                        $this->applyMoveToGroupFolder($email, $targetGroupFolder, $user);

                        continue;
                    }

                    if ($isArchiveTarget) {
                        $this->moveToArchive($email, $user);

                        continue;
                    }

                    $this->applyMoveToPersonalOrInboxFolder($email, $normalizedFolderId, $resolvedUserId);
                }
            }
        );
    }

    /**
     * @internal
     * @param string[] $idList
     * @throws Forbidden
     * @throws NotFound
     */
    public function moveToFolderIdListWithCount(array $idList, ?string $folderId, ?string $userId = null): int
    {
        $resolvedUserId = $userId ?? $this->user->getId();
        $user = $this->getUser($resolvedUserId);

        if (!$this->aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No read access to Email.");
        }

        $idList = $this->normalizeIdList($idList);

        if ($idList === []) {
            return 0;
        }

        if ($folderId === Folder::INBOX) {
            $folderId = null;
        }

        if ($folderId && str_starts_with($folderId, 'group:')) {
            return $this->moveToGroupFolderIdList($idList, substr($folderId, 6), $user);
        }

        if ($folderId === Folder::ARCHIVE) {
            return $this->moveToArchiveIdList($idList, $user);
        }

        return $this->moveToPersonalFolderIdList($idList, $folderId, $user);
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function moveToFolder(string $id, ?string $folderId, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();

        if ($folderId === Folder::INBOX) {
            $folderId = null;
        }

        $user = $this->getUser($userId);
        $email = $this->getEmailForUser($id, $user);

        if ($email->getGroupFolder()) {
            $this->checkCurrentGroupFolder($email->getGroupFolder()->getId(), $user);
        }

        if ($folderId && str_starts_with($folderId, 'group:')) {
            try {
                $this->moveToGroupFolder($email, substr($folderId, 6), $user);
            } catch (Exception $e) {
                $this->log->debug("Could not move email to group folder.", ['exception' => $e]);

                throw $e;
            }

            return;
        }

        if ($folderId === Folder::ARCHIVE) {
            $this->moveToArchive($email, $user);

            return;
        }

        if ($folderId !== null) {
            $this->assertPersonalFolderAccess($folderId, $userId, $user);
        }

        if ($email->getGroupFolder() && !$this->aclManager->checkEntityEdit($user, $email)) {
            throw Forbidden::createWithBody(
                "Cannot move out from group folder. No edit access to email.",
                Body::create()->withMessageTranslation('groupMoveOutNoEditAccess', 'Email')
            );
        }

        $this->applyMoveToPersonalOrInboxFolder($email, $folderId, $userId);
    }

    /**
     * @throws Forbidden
     */
    private function assertPersonalFolderAccess(string $folderId, string $userId, User $user): void
    {
        if (
            $folderId === '' ||
            $user->isPortal() ||
            !$this->aclManager->checkScope($user, EmailFolder::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            throw new Forbidden("No access to folder.");
        }

        $personalFolder = $this->entityManager
            ->getRDBRepositoryByClass(EmailFolder::class)
            ->where([
                'id' => $folderId,
                'assignedUserId' => $userId,
            ])
            ->findOne();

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
     * @throws NotFound
     */
    private function moveToGroupFolder(Email $email, string $folderId, User $user): void
    {
        $folder = $this->getGroupFolderForUser($folderId, $user);

        if (!$this->aclManager->checkEntityEdit($user, $email)) {
            throw Forbidden::createWithBody(
                "Cannot move to group folder. No edit access to email.",
                Body::create()->withMessageTranslation('groupMoveToNoEditAccess', 'Email')
            );
        }

        $this->applyMoveToGroupFolder($email, $folder, $user);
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

        $this->retrieveFromArchive($email, $user);
    }

    /**
     * @param string[] $idList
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

        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<Email> $validatedEmails */
        $validatedEmails = [];

        foreach ($idList as $id) {
            $key = 'k:' . $id;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $email = $this->getEmailForUser($id, $user);

            if ($email->getGroupFolder()) {
                try {
                    $this->checkCurrentGroupFolder($email->getGroupFolder()->getId(), $user);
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

            $validatedEmails[] = $email;
        }

        if ($validatedEmails === []) {
            return true;
        }

        $notificationUpdated = false;

        $this->entityManager->getTransactionManager()->run(
            function () use ($validatedEmails, $resolvedUserId, &$notificationUpdated): void {
                foreach ($validatedEmails as $email) {
                    if ($this->applyMoveToTrash($email, $resolvedUserId, submitWebSocket: false)) {
                        $notificationUpdated = true;
                    }
                }
            }
        );

        if ($notificationUpdated) {
            $this->submitNotificationWebSocket($resolvedUserId);
        }

        return true;
    }

    /**
     * @param string[] $idList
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

        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<Email> $validatedEmails */
        $validatedEmails = [];

        foreach ($idList as $id) {
            $key = 'k:' . $id;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $email = $this->getEmailForUser($id, $user);

            if ($email->getGroupFolder()) {
                try {
                    $this->checkCurrentGroupFolder($email->getGroupFolder()->getId(), $user);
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

            $validatedEmails[] = $email;
        }

        if ($validatedEmails === []) {
            return;
        }

        $this->entityManager->getTransactionManager()->run(
            function () use ($validatedEmails, $resolvedUserId): void {
                foreach ($validatedEmails as $email) {
                    $this->applyRetrieveFromTrash($email, $resolvedUserId);
                }
            }
        );
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     */
    public function moveToTrash(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();

        $user = $this->getUser($userId);
        $email = $this->getEmailForUser($id, $user);

        if ($email->getGroupFolder()) {
            try {
                $this->checkCurrentGroupFolder($email->getGroupFolder()->getId(), $user);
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

        $this->applyMoveToTrash($email, $userId, submitWebSocket: true);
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
     * @throws Forbidden
     * @throws NotFound
     */
    public function retrieveFromTrash(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();

        $user = $this->getUser($userId);
        $email = $this->getEmailForUser($id, $user);

        if ($email->getGroupFolder()) {
            try {
                $this->checkCurrentGroupFolder($email->getGroupFolder()->getId(), $user);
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

        $this->applyRetrieveFromTrash($email, $userId);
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

        $this->applyMarkAsRead($id, $userId, submitWebSocket: true);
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
     * @throws Forbidden
     * @throws NotFound
     */
    private function preValidateEmailIdsForUser(array $idList, string $userId): array
    {
        $user = $this->getUser($userId);

        if (!$this->aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No read access to Email.");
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
            $this->getEmailForUser($id, $user);
            $uniqueIds[] = $id;
        }

        return $uniqueIds;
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

        $folderLimit = $this->resolveFolderLimit();

        /** @var string[] $personalFolderIdList */
        $personalFolderIdList = [];
        /** @var string[] $specialPersonalFolderIdList */
        $specialPersonalFolderIdList = [];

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

                    $id = $folder->getId();

                    if (
                        $id === '' ||
                        str_starts_with($id, 'group:') ||
                        in_array($id, self::SPECIAL_FOLDER_ID_LIST, true)
                    ) {
                        $specialPersonalFolderIdList[] = $id;

                        continue;
                    }

                    $personalFolderIdList[] = $id;
                }
            } catch (Forbidden|NotAvailable) {
            } catch (BadRequest $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        }

        /** @var string[] $groupFolderIdList */
        $groupFolderIdList = [];
        /** @var string[] $specialGroupFolderIdList */
        $specialGroupFolderIdList = [];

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

                    $id = $folder->getId();

                    if ($id === '') {
                        $specialGroupFolderIdList[] = 'group:';

                        continue;
                    }

                    $groupFolderIdList[] = $id;
                }
            } catch (Forbidden|NotAvailable) {
            } catch (BadRequest $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        }

        foreach ([Folder::INBOX, Folder::DRAFTS] as $folderId) {
            $data[$folderId] = $this->countFolderNotRead(
                $folderId === Folder::DRAFTS ? $draftsSelectBuilder : $selectBuilder,
                $folderId,
            );
        }

        if ($personalFolderIdList === [] && $groupFolderIdList === []) {
            foreach ($specialPersonalFolderIdList as $folderId) {
                $data[$folderId] = $this->countFolderNotRead(
                    $folderId === Folder::DRAFTS ? $draftsSelectBuilder : $selectBuilder,
                    $folderId,
                );
            }

            foreach ($specialGroupFolderIdList as $folderId) {
                $data[$folderId] = $this->countFolderNotRead($selectBuilder, $folderId);
            }

            return $data;
        }

        $baseQueryBuilder = $this->buildNotReadBaseQueryBuilder($selectBuilder);
        $baseQuery = $baseQueryBuilder->build();

        if (!$this->canBatchFolderCounts($baseQuery)) {
            $fallbackFolderIdList = array_merge(
                $personalFolderIdList,
                $specialPersonalFolderIdList,
                array_map(static fn (string $id): string => 'group:' . $id, $groupFolderIdList),
                $specialGroupFolderIdList,
            );

            foreach ($fallbackFolderIdList as $folderId) {
                $data[$folderId] = $this->countFolderNotRead(
                    $folderId === Folder::DRAFTS ? $draftsSelectBuilder : $selectBuilder,
                    $folderId,
                );
            }

            return $data;
        }

        $this->ensureEmailUserJoin($baseQueryBuilder);

        $isDistinct = $baseQuery->isDistinct();
        $cleanBaseQuery = $this->createCleanAggregationBaseQuery($baseQueryBuilder->build());

        if ($personalFolderIdList !== []) {
            foreach ($personalFolderIdList as $id) {
                $data[$id] = 0;
            }

            $rows = $this->countPersonalFoldersBatch(
                $cleanBaseQuery,
                $isDistinct,
                array_values(array_unique($personalFolderIdList)),
            );

            foreach ($rows as [$folderId, $count]) {
                if (array_key_exists($folderId, $data)) {
                    $data[$folderId] = $count;
                }
            }
        }

        foreach ($specialPersonalFolderIdList as $folderId) {
            $data[$folderId] = $this->countFolderNotRead(
                $folderId === Folder::DRAFTS ? $draftsSelectBuilder : $selectBuilder,
                $folderId,
            );
        }

        if ($groupFolderIdList !== []) {
            foreach ($groupFolderIdList as $id) {
                $data['group:' . $id] = 0;
            }

            $emailAddressIdList = $this->getUserEmailAddressIdList();

            $rows = $this->countGroupFoldersBatch(
                $cleanBaseQuery,
                $isDistinct,
                array_values(array_unique($groupFolderIdList)),
                $emailAddressIdList,
            );

            foreach ($rows as [$groupFolderId, $count]) {
                $key = 'group:' . $groupFolderId;

                if (array_key_exists($key, $data)) {
                    $data[$key] = $count;
                }
            }
        }

        foreach ($specialGroupFolderIdList as $folderId) {
            $data[$folderId] = $this->countFolderNotRead($selectBuilder, $folderId);
        }

        return $data;
    }

    private function countFolderNotRead(SelectBuilder $baseSelectBuilder, string $folderId): int
    {
        $itemSelectBuilder = clone $baseSelectBuilder;

        $itemSelectBuilder->withWhere(
            WhereItem::fromRaw([
                'type' => 'inFolder',
                'attribute' => 'folderId',
                'value' => $folderId,
            ])
        );

        try {
            return $this->entityManager
                ->getRDBRepository(Email::ENTITY_TYPE)
                ->clone($itemSelectBuilder->build())
                ->count();
        } catch (Forbidden $e) {
            throw $e;
        } catch (BadRequest $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }
    }

    private function buildNotReadBaseQueryBuilder(SelectBuilder $selectBuilder): OrmSelectBuilder
    {
        try {
            return (clone $selectBuilder)->buildQueryBuilder();
        } catch (Forbidden $e) {
            throw $e;
        } catch (BadRequest $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }
    }

    private function canBatchFolderCounts(Select $baseQuery): bool
    {
        if (
            $baseQuery->getFrom() !== Email::ENTITY_TYPE ||
            $baseQuery->getGroup() !== [] ||
            $baseQuery->getHaving() !== null ||
            $baseQuery->getLimit() !== null ||
            $baseQuery->getOffset() !== null ||
            $baseQuery->getFromQuery() !== null
        ) {
            return false;
        }

        $raw = $baseQuery->getRaw();

        if (!empty($raw['customHaving']) || !empty($raw['withRecursive'])) {
            return false;
        }

        return true;
    }

    private function ensureEmailUserJoin(OrmSelectBuilder $queryBuilder): void
    {
        if ($queryBuilder->hasJoinAlias(Email::ALIAS_INBOX)) {
            return;
        }

        $queryBuilder->leftJoin(Email::RELATIONSHIP_EMAIL_USER, Email::ALIAS_INBOX, [
            Email::ALIAS_INBOX . '.emailId:' => Attribute::ID,
            Email::ALIAS_INBOX . '.deleted' => false,
            Email::ALIAS_INBOX . '.userId' => $this->user->getId(),
        ]);
    }

    private function createCleanAggregationBaseQuery(Select $query): Select
    {
        $raw = $query->getRaw();

        unset($raw['select']);
        unset($raw['orderBy']);
        unset($raw['order']);
        unset($raw['offset']);
        unset($raw['limit']);
        unset($raw['distinct']);
        unset($raw['forShare']);
        unset($raw['forUpdate']);
        unset($raw['lockWait']);

        return Select::fromRaw($raw);
    }

    /**
     * @param string[] $folderIdList
     * @return list<array{string, int}>
     */
    private function countPersonalFoldersBatch(
        Select $cleanBaseQuery,
        bool $isDistinct,
        array $folderIdList,
    ): array {
        $rows = [];
        $groupColumn = Email::ALIAS_INBOX . '.folderId';

        foreach (array_chunk($folderIdList, self::FOLDER_ID_CHUNK_SIZE) as $chunk) {
            $query = $this->buildGroupedCountQuery(
                $cleanBaseQuery,
                $isDistinct,
                $groupColumn,
                [
                    Email::ALIAS_INBOX . '.inTrash' => false,
                    Email::ALIAS_INBOX . '.inArchive' => false,
                    Email::ALIAS_INBOX . '.folderId' => $chunk,
                    'groupFolderId' => null,
                    'status' => [
                        Email::STATUS_ARCHIVED,
                        Email::STATUS_SENT,
                    ],
                ],
            );

            foreach ($this->executeGroupedFolderCountQuery($query) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param string[] $groupFolderIdList
     * @param string[] $emailAddressIdList
     * @return list<array{string, int}>
     */
    private function countGroupFoldersBatch(
        Select $cleanBaseQuery,
        bool $isDistinct,
        array $groupFolderIdList,
        array $emailAddressIdList,
    ): array {
        $rows = [];
        $userId = $this->user->getId();

        foreach (array_chunk($groupFolderIdList, self::FOLDER_ID_CHUNK_SIZE) as $chunk) {
            $query = $this->buildGroupedCountQuery(
                $cleanBaseQuery,
                $isDistinct,
                'groupFolderId',
                [
                    'groupFolderId' => $chunk,
                    'groupStatusFolder' => null,
                    'fromEmailAddressId!=' => $emailAddressIdList,
                    'status' => [
                        Email::STATUS_ARCHIVED,
                        Email::STATUS_SENT,
                    ],
                    'OR' => [
                        'status' => Email::STATUS_ARCHIVED,
                        'createdById!=' => $userId,
                    ],
                ],
            );

            foreach ($this->executeGroupedFolderCountQuery($query) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<string|int, mixed> $folderWhere
     */
    private function buildGroupedCountQuery(
        Select $cleanBaseQuery,
        bool $isDistinct,
        string $groupColumn,
        array $folderWhere,
    ): Select {
        if ($isDistinct) {
            $subQuery = OrmSelectBuilder::create()
                ->clone($cleanBaseQuery)
                ->distinct()
                ->select([
                    Selection::create(Expression::column(Attribute::ID), Attribute::ID),
                    Selection::create(Expression::column($groupColumn), self::SUBQUERY_FOLDER_ALIAS),
                ])
                ->where($folderWhere)
                ->build();

            return OrmSelectBuilder::create()
                ->fromQuery($subQuery, 'asq')
                ->select([
                    Selection::create(
                        Expression::column('asq.' . self::SUBQUERY_FOLDER_ALIAS),
                        self::FOLDER_ID_ALIAS,
                    ),
                    Selection::create(
                        Expression::create('COUNT:(asq.' . Attribute::ID . ')'),
                        self::COUNT_ALIAS,
                    ),
                ])
                ->group(Expression::column('asq.' . self::SUBQUERY_FOLDER_ALIAS))
                ->build();
        }

        return OrmSelectBuilder::create()
            ->clone($cleanBaseQuery)
            ->select([
                Selection::create(Expression::column($groupColumn), self::FOLDER_ID_ALIAS),
                Selection::create(Expression::create('COUNT:(' . Attribute::ID . ')'), self::COUNT_ALIAS),
            ])
            ->where($folderWhere)
            ->group(Expression::column($groupColumn))
            ->build();
    }

    /**
     * @return list<array{string, int}>
     */
    private function executeGroupedFolderCountQuery(Select $query): array
    {
        $sth = $this->entityManager->getQueryExecutor()->execute($query);

        $rows = [];

        while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
            $rawFolderId = $row[self::FOLDER_ID_ALIAS] ?? null;

            if (!is_string($rawFolderId) && !is_int($rawFolderId)) {
                continue;
            }

            $folderId = (string) $rawFolderId;

            if ($folderId === '') {
                continue;
            }

            $rows[] = [$folderId, (int) ($row[self::COUNT_ALIAS] ?? 0)];
        }

        return $rows;
    }

    /**
     * @return string[]
     */
    private function getUserEmailAddressIdList(): array
    {
        $emailAddressList = $this->entityManager
            ->getRelation($this->user, Link::EMAIL_ADDRESSES)
            ->select([Attribute::ID])
            ->find();

        $emailAddressIdList = [];

        foreach ($emailAddressList as $emailAddress) {
            $emailAddressIdList[] = $emailAddress->getId();
        }

        return $emailAddressIdList;
    }

    /**
     * @throws Forbidden
     */
    public function moveToArchive(Email $email, User $user): void
    {
        if (!$this->aclManager->checkEntityRead($user, $email)) {
            throw new Forbidden("No read access to email.");
        }

        if ($email->getGroupFolder()) {
            $this->checkCurrentGroupFolder($email->getGroupFolder()->getId(), $user);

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
        if (!$this->aclManager->checkEntityRead($user, $email)) {
            throw new Forbidden("No read access to email.");
        }

        if ($email->getGroupFolder()) {
            $this->checkCurrentGroupFolder($email->getGroupFolder()->getId(), $user);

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
     * @throws Forbidden
     */
    private function checkCurrentGroupFolder(string $folderId, User $user): void
    {
        if (!$this->aclManager->checkScope($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No access to current group folder.");
        }

        $folder = $this->entityManager->getEntityById(GroupEmailFolder::ENTITY_TYPE, $folderId);

        if (!$folder) {
            if (!$this->aclManager->checkReadAll($user, GroupEmailFolder::ENTITY_TYPE)) {
                throw new Forbidden("No access to current group folder.");
            }

            return;
        }

        if (!$this->aclManager->checkEntityRead($user, $folder)) {
            throw new Forbidden("No access to current group folder.");
        }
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

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function getGroupFolderForUser(string $folderId, User $user): GroupEmailFolder
    {
        if (!$this->aclManager->checkScope($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("Cannot move to group folder. No access to folder.");
        }

        $folder = $this->entityManager->getRDBRepositoryByClass(GroupEmailFolder::class)->getById($folderId);

        if (!$folder) {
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
     * @param list<string> $idList
     */
    private function moveToPersonalFolderIdList(array $idList, ?string $folderId, User $user): int
    {
        if ($folderId !== null) {
            try {
                $this->assertPersonalFolderAccess($folderId, $user->getId(), $user);
            } catch (Forbidden) {
                return 0;
            }
        }

        /** @var list<string> $emailUserUpdateIds */
        $emailUserUpdateIds = [];
        /** @var array<string, ?GroupEmailFolder> $folderCache */
        $folderCache = [];
        $canReadGroupFolderScope = null;
        $canReadAllGroupFolders = null;

        foreach (array_chunk($idList, self::EMAIL_HYDRATION_CHUNK_SIZE) as $chunk) {
            $emailMap = $this->fetchEmailChunkMap($chunk);

            if ($emailMap === []) {
                continue;
            }

            $this->populateGroupFolderCache($emailMap, $folderCache);

            foreach ($chunk as $emailId) {
                $email = $emailMap["\0" . $emailId] ?? null;

                if (!$email || !$this->aclManager->checkEntityRead($user, $email)) {
                    continue;
                }

                try {
                    $currentGroupFolderLink = $email->getGroupFolder();

                    if ($currentGroupFolderLink) {
                        $canReadGroupFolderScope ??= $this->aclManager->checkScope(
                            $user,
                            GroupEmailFolder::ENTITY_TYPE,
                            Table::ACTION_READ
                        );
                        $canReadAllGroupFolders ??= $this->aclManager->checkReadAll(
                            $user,
                            GroupEmailFolder::ENTITY_TYPE
                        );

                        if (
                            !$this->canAccessCurrentGroupFolder(
                                $currentGroupFolderLink->getId(),
                                $user,
                                $folderCache,
                                $canReadGroupFolderScope,
                                $canReadAllGroupFolders
                            )
                        ) {
                            continue;
                        }

                        if (!$this->aclManager->checkEntityEdit($user, $email)) {
                            continue;
                        }

                        $email
                            ->setGroupFolder(null)
                            ->setGroupStatusFolder(null);

                        $this->entityManager->saveEntity($email, [
                            SaveOption::SKIP_MODIFIED_BY => true,
                        ]);
                    }

                    $emailUserUpdateIds[] = $emailId;
                } catch (Exception) {}
            }
        }

        $this->updateEmailUserByIdList($emailUserUpdateIds, $user->getId(), [
            'folderId' => $folderId,
            'inTrash' => false,
            'inArchive' => false,
        ]);

        return count($emailUserUpdateIds);
    }

    /**
     * @param list<string> $idList
     */
    private function moveToArchiveIdList(array $idList, User $user): int
    {
        /** @var array<string, ?GroupEmailFolder> $folderCache */
        $folderCache = [];
        /** @var list<string> $personalArchiveIds */
        $personalArchiveIds = [];
        $savedGroupCount = 0;
        $canReadGroupFolderScope = null;
        $canReadAllGroupFolders = null;

        foreach (array_chunk($idList, self::EMAIL_HYDRATION_CHUNK_SIZE) as $chunk) {
            $emailMap = $this->fetchEmailChunkMap($chunk);

            if ($emailMap === []) {
                continue;
            }

            $this->populateGroupFolderCache($emailMap, $folderCache);

            foreach ($chunk as $emailId) {
                $email = $emailMap["\0" . $emailId] ?? null;

                if (!$email || !$this->aclManager->checkEntityRead($user, $email)) {
                    continue;
                }

                try {
                    $currentGroupFolderLink = $email->getGroupFolder();

                    if ($currentGroupFolderLink) {
                        $canReadGroupFolderScope ??= $this->aclManager->checkScope(
                            $user,
                            GroupEmailFolder::ENTITY_TYPE,
                            Table::ACTION_READ
                        );
                        $canReadAllGroupFolders ??= $this->aclManager->checkReadAll(
                            $user,
                            GroupEmailFolder::ENTITY_TYPE
                        );

                        if (
                            !$this->canAccessCurrentGroupFolder(
                                $currentGroupFolderLink->getId(),
                                $user,
                                $folderCache,
                                $canReadGroupFolderScope,
                                $canReadAllGroupFolders
                            )
                        ) {
                            continue;
                        }

                        if (!$this->aclManager->checkEntityEdit($user, $email)) {
                            continue;
                        }

                        $email->setGroupStatusFolder(Email::GROUP_STATUS_FOLDER_ARCHIVE);
                        $this->entityManager->saveEntity($email, [
                            SaveOption::SKIP_MODIFIED_BY => true,
                        ]);

                        $savedGroupCount++;

                        continue;
                    }

                    $personalArchiveIds[] = $emailId;
                } catch (Exception) {}
            }
        }

        $this->updateEmailUserByIdList($personalArchiveIds, $user->getId(), [
            'folderId' => null,
            'inArchive' => true,
            'inTrash' => false,
        ]);

        return count($personalArchiveIds) + $savedGroupCount;
    }

    /**
     * @param list<string> $idList
     */
    private function moveToGroupFolderIdList(array $idList, string $targetFolderId, User $user): int
    {
        try {
            $targetFolder = $this->getGroupFolderForUser($targetFolderId, $user);
        } catch (Exception $e) {
            $this->log->debug("Could not move email to group folder.", ['exception' => $e]);

            return 0;
        }

        /** @var array<string, ?GroupEmailFolder> $folderCache */
        $folderCache = [];
        /** @var list<string> $succeededIdList */
        $succeededIdList = [];
        $canReadGroupFolderScope = true;
        $canReadAllGroupFolders = null;

        foreach (array_chunk($idList, self::EMAIL_HYDRATION_CHUNK_SIZE) as $chunk) {
            $emailMap = $this->fetchEmailChunkMap($chunk);

            if ($emailMap === []) {
                continue;
            }

            $this->populateGroupFolderCache($emailMap, $folderCache, $targetFolder->getId());

            foreach ($chunk as $emailId) {
                $email = $emailMap["\0" . $emailId] ?? null;

                if (!$email || !$this->aclManager->checkEntityRead($user, $email)) {
                    continue;
                }

                try {
                    $currentGroupFolderLink = $email->getGroupFolder();

                    if ($currentGroupFolderLink && $currentGroupFolderLink->getId() !== $targetFolder->getId()) {
                        $canReadAllGroupFolders ??= $this->aclManager->checkReadAll(
                            $user,
                            GroupEmailFolder::ENTITY_TYPE
                        );

                        if (
                            !$this->canAccessCurrentGroupFolder(
                                $currentGroupFolderLink->getId(),
                                $user,
                                $folderCache,
                                $canReadGroupFolderScope,
                                $canReadAllGroupFolders
                            )
                        ) {
                            continue;
                        }
                    }
                } catch (Exception) {
                    continue;
                }

                try {
                    if (!$this->aclManager->checkEntityEdit($user, $email)) {
                        throw Forbidden::createWithBody(
                            "Cannot move to group folder. No edit access to email.",
                            Body::create()->withMessageTranslation('groupMoveToNoEditAccess', 'Email')
                        );
                    }

                    $email
                        ->setGroupFolder($targetFolder)
                        ->setGroupStatusFolder(null);

                    $this->groupFolderApplier->apply($email, $targetFolder);

                    $this->entityManager->saveEntity($email, [
                        SaveOption::SKIP_MODIFIED_BY => true,
                    ]);

                    $succeededIdList[] = $emailId;
                } catch (Exception $e) {
                    $this->log->debug("Could not move email to group folder.", ['exception' => $e]);
                }
            }
        }

        $this->updateEmailUserByIdList($succeededIdList, $user->getId(), [
            'folderId' => null,
            'inArchive' => false,
        ]);

        return count($succeededIdList);
    }

    /**
     * @param array<string, ?GroupEmailFolder> $folderCache
     */
    private function canAccessCurrentGroupFolder(
        string $folderId,
        User $user,
        array $folderCache,
        bool $canReadGroupFolderScope,
        bool $canReadAllGroupFolders,
    ): bool {
        if (!$canReadGroupFolderScope) {
            return false;
        }

        $folder = $folderCache["\0" . $folderId] ?? null;

        if ($folder === null) {
            return $canReadAllGroupFolders;
        }

        return $this->aclManager->checkEntityRead($user, $folder);
    }

    /**
     * @param string[] $idList
     * @return list<string>
     */
    private function normalizeIdList(array $idList): array
    {
        if ($idList === []) {
            return [];
        }

        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<string> $normalized */
        $normalized = [];

        foreach ($idList as $id) {
            $idStr = (string) $id;

            if ($idStr === '' || isset($seen[$idStr])) {
                continue;
            }

            $seen[$idStr] = true;
            $normalized[] = $idStr;
        }

        return $normalized;
    }

    /**
     * @param list<string> $idList
     * @param array<string, scalar|Expression|null> $set
     */
    private function updateEmailUserByIdList(array $idList, string $userId, array $set): void
    {
        if ($idList === []) {
            return;
        }

        foreach (array_chunk($idList, self::BULK_ID_CHUNK_SIZE) as $chunk) {
            $update = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(Email::RELATIONSHIP_EMAIL_USER)
                ->set($set)
                ->where([
                    Attribute::DELETED => false,
                    'userId' => $userId,
                    'emailId' => $chunk,
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($update);
        }
    }

    /**
     * @param list<string> $chunk
     * @return array<string, Email>
     */
    private function fetchEmailChunkMap(array $chunk): array
    {
        if ($chunk === []) {
            return [];
        }

        /** @var array<string, true> $requestedKeySet */
        $requestedKeySet = [];

        foreach ($chunk as $requestedId) {
            $requestedKeySet["\0" . $requestedId] = true;
        }

        /** @var array<string, Email> $map */
        $map = [];

        $repository = $this->entityManager->getRDBRepositoryByClass(Email::class);
        $collection = $repository
            ->where([Attribute::ID => $chunk])
            ->find();

        $returnedCount = 0;
        $unmatchedReturnedCount = 0;
        $hasNonAsciiReturned = false;
        /** @var array<string, true> $returnedFoldedSet */
        $returnedFoldedSet = [];
        /** @var array<string, true> $returnedTrimmedSet */
        $returnedTrimmedSet = [];

        foreach ($collection as $email) {
            $canonicalId = $email->getId();
            $exactKey = "\0" . $canonicalId;
            $map[$exactKey] = $email;
            $returnedCount++;

            if (!isset($requestedKeySet[$exactKey])) {
                $unmatchedReturnedCount++;
            }

            if (!$hasNonAsciiReturned && preg_match('/[^\x20-\x7E]/', $canonicalId) === 1) {
                $hasNonAsciiReturned = true;
            }

            $returnedFoldedSet["\0" . mb_strtolower($canonicalId, 'UTF-8')] = true;
            $returnedTrimmedSet["\0" . mb_strtolower(rtrim($canonicalId, ' '), 'UTF-8')] = true;
        }

        if ($returnedCount > 0) {
            foreach ($chunk as $requestedId) {
                $requestedKey = "\0" . $requestedId;

                if (isset($map[$requestedKey])) {
                    continue;
                }

                if (
                    !$this->shouldFallbackCollationLookup(
                        $requestedId,
                        $unmatchedReturnedCount,
                        $hasNonAsciiReturned,
                        $returnedFoldedSet,
                        $returnedTrimmedSet,
                    )
                ) {
                    continue;
                }

                $fallbackEmail = $repository->getById($requestedId);

                if ($fallbackEmail instanceof Email) {
                    $map[$requestedKey] = $fallbackEmail;
                    $map["\0" . $fallbackEmail->getId()] = $fallbackEmail;
                }
            }
        }

        return $map;
    }

    /**
     * @param array<string, Email> $emailMap
     * @param array<string, ?GroupEmailFolder> $folderCache
     */
    private function populateGroupFolderCache(
        array $emailMap,
        array &$folderCache,
        ?string $excludeFolderId = null,
    ): void {
        /** @var list<string> $missingFolderIdList */
        $missingFolderIdList = [];

        foreach ($emailMap as $email) {
            $groupFolderLink = $email->getGroupFolder();

            if (!$groupFolderLink) {
                continue;
            }

            $folderId = $groupFolderLink->getId();

            if ($excludeFolderId !== null && $folderId === $excludeFolderId) {
                continue;
            }

            $cacheKey = "\0" . $folderId;

            if (array_key_exists($cacheKey, $folderCache)) {
                continue;
            }

            $folderCache[$cacheKey] = null;
            $missingFolderIdList[] = $folderId;
        }

        if ($missingFolderIdList === []) {
            return;
        }

        foreach ($this->fetchGroupFolderMapByIdList($missingFolderIdList) as $folderKey => $folder) {
            $folderCache[$folderKey] = $folder;
        }
    }

    /**
     * @param list<string> $folderIdList
     * @return array<string, GroupEmailFolder> Keyed by "\0" . $id (canonical and matched requested IDs).
     */
    private function fetchGroupFolderMapByIdList(array $folderIdList): array
    {
        $folderIdList = $this->normalizeIdList($folderIdList);

        if ($folderIdList === []) {
            return [];
        }

        /** @var array<string, GroupEmailFolder> $map */
        $map = [];
        $repository = $this->entityManager->getRDBRepositoryByClass(GroupEmailFolder::class);

        foreach (array_chunk($folderIdList, self::BULK_ID_CHUNK_SIZE) as $chunk) {
            /** @var array<string, true> $requestedKeySet */
            $requestedKeySet = [];

            foreach ($chunk as $requestedId) {
                $requestedKeySet["\0" . $requestedId] = true;
            }

            $collection = $repository
                ->where([Attribute::ID => $chunk])
                ->find();

            $returnedCount = 0;
            $unmatchedReturnedCount = 0;
            $hasNonAsciiReturned = false;
            /** @var array<string, true> $returnedFoldedSet */
            $returnedFoldedSet = [];
            /** @var array<string, true> $returnedTrimmedSet */
            $returnedTrimmedSet = [];

            foreach ($collection as $folder) {
                $canonicalId = $folder->getId();
                $exactKey = "\0" . $canonicalId;
                $map[$exactKey] = $folder;
                $returnedCount++;

                if (!isset($requestedKeySet[$exactKey])) {
                    $unmatchedReturnedCount++;
                }

                if (!$hasNonAsciiReturned && preg_match('/[^\x20-\x7E]/', $canonicalId) === 1) {
                    $hasNonAsciiReturned = true;
                }

                $returnedFoldedSet["\0" . mb_strtolower($canonicalId, 'UTF-8')] = true;
                $returnedTrimmedSet["\0" . mb_strtolower(rtrim($canonicalId, ' '), 'UTF-8')] = true;
            }

            if ($returnedCount === 0) {
                continue;
            }

            foreach ($chunk as $requestedId) {
                $requestedKey = "\0" . $requestedId;

                if (isset($map[$requestedKey])) {
                    continue;
                }

                if (
                    !$this->shouldFallbackCollationLookup(
                        $requestedId,
                        $unmatchedReturnedCount,
                        $hasNonAsciiReturned,
                        $returnedFoldedSet,
                        $returnedTrimmedSet,
                    )
                ) {
                    continue;
                }

                $fallbackFolder = $repository->getById($requestedId);

                if ($fallbackFolder instanceof GroupEmailFolder) {
                    $map[$requestedKey] = $fallbackFolder;
                    $map["\0" . $fallbackFolder->getId()] = $fallbackFolder;
                }
            }
        }

        return $map;
    }

    /**
     * Conservative guard for triggering DB-native single-ID fallback when a batch IN() query
     * returned rows that did not match a requested ID by exact binary key (e.g. MariaDB
     * CI/AI/PAD-SPACE collations). Never guesses in PHP so PostgreSQL CS isolation is preserved.
     *
     * @param array<string, true> $returnedFoldedSet
     * @param array<string, true> $returnedTrimmedSet
     */
    private function shouldFallbackCollationLookup(
        string $requestedId,
        int $unmatchedReturnedCount,
        bool $hasNonAsciiReturned,
        array $returnedFoldedSet,
        array $returnedTrimmedSet,
    ): bool {
        if ($unmatchedReturnedCount > 0 || $hasNonAsciiReturned) {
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
