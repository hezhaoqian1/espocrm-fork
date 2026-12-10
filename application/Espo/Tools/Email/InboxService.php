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

use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error\Body;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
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

class InboxService
{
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
     */
    public function moveToFolderIdList(array $idList, ?string $folderId, ?string $userId = null): void
    {
        foreach ($idList as $id) {
            try {
                $this->moveToFolder($id, $folderId, $userId);
            } catch (Exception) {}
        }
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

        $email = $this->getEmail($id);
        $user = $this->getUser($userId);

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

        if ($email->getGroupFolder()) {
            if (!$this->aclManager->checkEntityEdit($user, $email)) {
                throw Forbidden::createWithBody(
                    "Cannot move out from group folder. No edit access to email.",
                    Body::create()->withMessageTranslation('groupMoveOutNoEditAccess', 'Email')
                );
            }

            $email
                ->setGroupFolder(null)
                ->setGroupStatusFolder(null);

            $this->entityManager->saveEntity($email);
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
                'emailId' => $id,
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
        $folder = $this->getGroupFolder($folderId);

        if (!$this->aclManager->checkEntityRead($user, $folder)) {
            throw new Forbidden("Cannot move to group folder. No access to folder.");
        }

        if (!$this->aclManager->checkEntityEdit($user, $email)) {
            throw Forbidden::createWithBody(
                "Cannot move to group folder. No edit access to email.",
                Body::create()->withMessageTranslation('groupMoveToNoEditAccess', 'Email')
            );
        }

        $email
            ->setGroupFolder($folder)
            ->setGroupStatusFolder(null);

        $this->groupFolderApplier->apply($email, $folder);

        $this->entityManager->saveEntity($email);

        $this->retrieveFromArchive($email, $user);
    }

    /**
     * @param string[] $idList
     */
    public function moveToTrashIdList(array $idList, ?string $userId = null): bool
    {
        foreach ($idList as $id) {
            try {
                $this->moveToTrash($id, $userId);
            } catch (Exception) {}
        }

        return true;
    }

    /**
     * @param string[] $idList
     */
    public function retrieveFromTrashIdList(array $idList, ?string $userId = null): void
    {
        foreach ($idList as $id) {
            try {
                $this->retrieveFromTrash($id, $userId);
            } catch (Exception) {}
        }
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     */
    public function moveToTrash(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();

        $email = $this->getEmail($id);
        $user = $this->getUser($userId);

        if ($email->getGroupFolder()) {
            $folder = $this->getGroupFolder($email->getGroupFolder()->getId());

            if (!$this->aclManager->checkEntityRead($user, $folder)) {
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

            $email->setGroupStatusFolder(Email::GROUP_STATUS_FOLDER_TRASH);
            $this->entityManager->saveEntity($email);

            return;
        }

        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::RELATIONSHIP_EMAIL_USER)
            ->set(['inTrash' => true])
            ->where([
                Attribute::DELETED => false,
                'userId' => $userId,
                'emailId' => $id,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);

        $this->markNotificationAsRead($id, $userId);
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function retrieveFromTrash(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();

        $email = $this->getEmail($id);
        $user = $this->getUser($userId);

        if ($email->getGroupFolder()) {
            $folder = $this->getGroupFolder($email->getGroupFolder()->getId());

            if (!$this->aclManager->checkEntityEdit($user, $email)) {
                throw Forbidden::createWithBody(
                    "Cannot retrieve group folder email from trash. No edit to email.",
                    Body::create()->withMessageTranslation('notEditAccess', 'Email')
                );
            }

            if (!$this->aclManager->checkEntityRead($user, $folder)) {
                throw Forbidden::createWithBody(
                    "Cannot retrieve group folder email from trash. No access to group folder.",
                    Body::create()->withMessageTranslation('groupFolderNoAccess', 'Email')
                );
            }

            $email->setGroupStatusFolder(null);

            $this->entityManager->saveEntity($email);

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
                'emailId' => $id,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    /**
     * @param string[] $idList
     */
    public function markAsReadIdList(array $idList, ?string $userId = null): void
    {
        foreach ($idList as $id) {
            $this->markAsRead($id, $userId);
        }
    }

    /**
     * @param string[] $idList
     */
    public function markAsNotReadIdList(array $idList, ?string $userId = null): void
    {
        foreach ($idList as $id) {
            $this->markAsNotRead($id, $userId);
        }
    }

    public function markAsRead(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();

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

        $this->markNotificationAsRead($id, $userId);
    }

    public function markAsNotRead(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();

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

    /**
     * @param string[] $idList
     */
    public function markAsImportantIdList(array $idList, ?string $userId = null): void
    {
        foreach ($idList as $id) {
            $this->markAsImportant($id, $userId);
        }
    }

    /**
     * @param string[] $idList
     */
    public function markAsNotImportantIdList(array $idList, ?string $userId = null): void
    {
        foreach ($idList as $id) {
            $this->markAsNotImportant($id, $userId);
        }
    }

    public function markAsImportant(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();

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

    public function markAsNotImportant(string $id, ?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();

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

    public function markAllAsRead(?string $userId = null): void
    {
        $userId = $userId ?? $this->user->getId();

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

    public function markNotificationAsRead(string $id, string $userId): void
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
            return;
        }

        $notification->setRead();
        $this->entityManager->saveEntity($notification);

        $this->submitNotificationWebSocket($userId);
    }

    private function submitNotificationWebSocket(string $userId): void
    {
        $this->webSocketSubmission->submit('newNotification', $userId);
    }

    /**
     * @return array<string, int>
     */
    public function getFoldersNotReadCounts(): array
    {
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

        $emailFolderList = $this->entityManager
            ->getRDBRepository(EmailFolder::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->where([
                'assignedUserId' => $this->user->getId(),
            ])
            ->find();

        /** @var string[] $personalFolderIdList */
        $personalFolderIdList = [];
        /** @var string[] $specialPersonalFolderIdList */
        $specialPersonalFolderIdList = [];

        foreach ($emailFolderList as $folder) {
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

        $groupFolderList = $this->entityManager
            ->getRDBRepositoryByClass(GroupEmailFolder::class)
            ->select([Attribute::ID])
            ->distinct()
            ->leftJoin(Field::TEAMS)
            ->where(
                $this->user->isEffectiveAdmin() ?
                    ['id!=' => null] :
                    ['teams.id' => $this->user->getTeamIdList()]
            )
            ->find();

        /** @var string[] $groupFolderIdList */
        $groupFolderIdList = [];
        /** @var string[] $specialGroupFolderIdList */
        $specialGroupFolderIdList = [];

        foreach ($groupFolderList as $folder) {
            $id = $folder->getId();

            if ($id === '') {
                $specialGroupFolderIdList[] = 'group:';

                continue;
            }

            $groupFolderIdList[] = $id;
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
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }
    }

    private function buildNotReadBaseQueryBuilder(SelectBuilder $selectBuilder): OrmSelectBuilder
    {
        try {
            return (clone $selectBuilder)->buildQueryBuilder();
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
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
            if (!$this->aclManager->checkEntityEdit($user, $email)) {
                throw Forbidden::createWithBody(
                    "Cannot move from group folder to Archive. No edit access to email.",
                    Body::create()->withMessageTranslation('groupMoveToArchiveNoEditAccess', 'Email')
                );
            }

            $email->setGroupStatusFolder(Email::GROUP_STATUS_FOLDER_ARCHIVE);
            $this->entityManager->saveEntity($email);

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

    public function retrieveFromArchive(Email $email, User $user): void
    {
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
        $folder = $this->entityManager->getEntityById(GroupEmailFolder::ENTITY_TYPE, $folderId);

        if ($folder && !$this->aclManager->checkEntityRead($user, $folder)) {
            throw new Forbidden("No access to current group folder.");
        }
    }

    /**
     * @throws NotFound
     */
    private function getUser(string $userId): User
    {
        $user = $userId === $this->user->getId() ?
            $this->user :
            $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user) {
            throw new NotFound("User not found.");
        }

        return $user;
    }

    /**
     * @throws NotFound
     */
    private function getEmail(string $id): Email
    {
        $email = $this->entityManager->getRDBRepositoryByClass(Email::class)->getById($id);

        if (!$email) {
            throw new NotFound();
        }

        return $email;
    }

    /**
     * @throws NotFound
     */
    private function getGroupFolder(string $folderId): GroupEmailFolder
    {
        $folder = $this->entityManager->getRDBRepositoryByClass(GroupEmailFolder::class)->getById($folderId);

        if (!$folder) {
            throw new NotFound("Group folder not found.");
        }

        return $folder;
    }
}
