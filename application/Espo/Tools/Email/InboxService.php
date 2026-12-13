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
        $isGroupTarget = $normalizedFolderId !== null && str_starts_with($normalizedFolderId, 'group:');
        $isArchiveTarget = $normalizedFolderId === Folder::ARCHIVE;

        $this->entityManager->getTransactionManager()->run(
            function () use (
                $sortedUniqueIds,
                $normalizedFolderId,
                $isGroupTarget,
                $isArchiveTarget,
                $resolvedUserId,
                $user
            ): void {
                $validatedEmails = $sortedUniqueIds !== []
                    ? $this->loadAndLockEmailsForUser($sortedUniqueIds, $user)
                    : [];

                $targetGroupFolder = null;

                if ($normalizedFolderId !== null && $isGroupTarget) {
                    $targetGroupFolder = $this->getGroupFolderForUser(
                        substr($normalizedFolderId, 6),
                        $user,
                        lockForShare: true
                    );
                } elseif ($normalizedFolderId !== null && !$isArchiveTarget) {
                    $this->assertPersonalFolderAccess(
                        $normalizedFolderId,
                        $resolvedUserId,
                        $user,
                        lockForShare: true
                    );
                }

                if ($validatedEmails === []) {
                    return;
                }

                foreach ($validatedEmails as $email) {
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
                }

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
                ->select([Attribute::ID, 'assignedUserId', Attribute::DELETED])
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
     * @throws BadRequest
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

        $notificationUpdated = false;

        $this->entityManager->getTransactionManager()->run(
            function () use ($sortedUniqueIds, $resolvedUserId, $user, &$notificationUpdated): void {
                $notificationUpdated = false;
                $validatedEmails = $this->loadAndLockEmailsForUser($sortedUniqueIds, $user);

                foreach ($validatedEmails as $email) {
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
                }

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
     * @throws BadRequest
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

        $this->entityManager->getTransactionManager()->run(
            function () use ($sortedUniqueIds, $resolvedUserId, $user): void {
                $validatedEmails = $this->loadAndLockEmailsForUser($sortedUniqueIds, $user);

                foreach ($validatedEmails as $email) {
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
                }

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
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity(Email::ENTITY_TYPE);

        if ($entityDefs === null) {
            return [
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

        return $list !== [] ? $list : [Attribute::ID, 'status', 'groupFolderId', 'groupStatusFolder', 'assignedUserId', 'createdById', Attribute::DELETED];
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
    private function getGroupFolderForUser(
        string $folderId,
        User $user,
        bool $lockForShare = false,
    ): GroupEmailFolder {
        if (!$this->aclManager->checkScope($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("Cannot move to group folder. No access to folder.");
        }

        $repo = $this->entityManager->getRDBRepositoryByClass(GroupEmailFolder::class);

        $folder = $lockForShare
            ? $repo
                ->select([Attribute::ID, 'name', 'skipNotifications', 'order', Attribute::DELETED])
                ->where([Attribute::ID => $folderId])
                ->forShare()
                ->findOne()
            : $repo->getById($folderId);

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
}
