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
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Select\SearchParams;
use Espo\Modules\Crm\Entities\Account;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\Entities\Note;
use Espo\Entities\Email;
use Espo\Core\Acl;
use Espo\Core\AclManager;
use Espo\Core\Acl\Table;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;

class UserRecordService
{
    private const string FILTER_POSTS = 'posts';
    private const int ACCESS_CHECK_ITERATION_LIMIT = 50;
    private const int ACCESS_CHECK_IGNORE_PARENT_LIMIT = 50;
    private const int ACCESS_CHECK_MIN_BATCH_SIZE = 20;
    private const int ACCESS_CHECK_MAX_BATCH_SIZE = 200;
    private const int ACCESS_CHECK_UNBOUNDED_BATCH_SIZE = 200;

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private Acl $acl,
        private UserAclManagerProvider $userAclManagerProvider,
        private NoteAccessControl $noteAccessControl,
        private Helper $helper,
        private QueryHelper $queryHelper,
        private NoteHelper $noteHelper,
        private MassNotePreparator $massNotePreparator,
    ) {}

    /**
     * Find user stream records.
     *
     * @return RecordCollection<Note>
     * @throws Forbidden
     * @throws BadRequest
     * @throws NotFound
     */
    public function find(?string $userId, SearchParams $searchParams): RecordCollection
    {
        $userId ??= $this->user->getId();
        $isSelf = $userId === $this->user->getId();

        if (!$isSelf && $this->user->isPortal()) {
            throw new Forbidden("No access.");
        }

        if (
            !$isSelf &&
            (
                !$this->acl->checkScope(User::ENTITY_TYPE, Table::ACTION_READ) ||
                $this->acl->getPermissionLevel(Acl\Permission::USER) === Table::LEVEL_NO
            )
        ) {
            throw new Forbidden("No access.");
        }

        $user = $isSelf ?
            $this->user :
            $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user) {
            throw new NotFound("User not found.");
        }

        /** @noinspection PhpRedundantOptionalArgumentInspection */
        if (!$this->acl->checkUserPermission($user, Acl\Permission::USER)) {
            throw new Forbidden("No user permission access.");
        }

        if (!$isSelf && !$this->acl->checkEntityRead($user)) {
            throw new Forbidden("No read access.");
        }

        $offset = $searchParams->getOffset() ?? 0;
        $maxSize = $searchParams->getMaxSize();

        if (!$isSelf && !$this->user->isEffectiveAdmin()) {
            return $this->processQueryListWithAccessCheck(
                fn (int $batchSize, ?int $beforeNumber, array $ignoreParentWhere): array =>
                    $this->buildUserQueryList($user, $searchParams, $batchSize, $beforeNumber, $ignoreParentWhere),
                $offset,
                $maxSize,
            );
        }

        $limit = $maxSize !== null ? $offset + $maxSize + 1 : null;
        $queryList = $this->buildUserQueryList($user, $searchParams, $limit);

        return $this->processQueryList($queryList, $offset, $maxSize);
    }

    /**
     * Find notes created by a user.
     *
     * @return RecordCollection<Note>
     * @throws NotFound
     * @throws Forbidden
     * @throws BadRequest
     */
    public function findOwn(string $userId, SearchParams $searchParams): RecordCollection
    {
        if ($this->user->isPortal()) {
            throw new Forbidden("No access.");
        }

        $isSelf = $userId === $this->user->getId();

        if (
            !$isSelf &&
            (
                !$this->acl->checkScope(User::ENTITY_TYPE, Table::ACTION_READ) ||
                $this->acl->getPermissionLevel(Acl\Permission::USER) === Table::LEVEL_NO
            )
        ) {
            throw new Forbidden("No access.");
        }

        $user = $isSelf ?
            $this->user :
            $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user) {
            throw new NotFound("User not found.");
        }

        /** @noinspection PhpRedundantOptionalArgumentInspection */
        if (!$this->acl->checkUserPermission($user, Acl\Permission::USER)) {
            throw new Forbidden("No user permission access.");
        }

        if (!$isSelf && !$this->acl->checkEntityRead($user)) {
            throw new Forbidden("No read access.");
        }

        $offset = $searchParams->getOffset() ?? 0;
        $maxSize = $searchParams->getMaxSize();

        if (!$this->user->isEffectiveAdmin()) {
            return $this->processQueryListWithAccessCheck(
                fn (int $batchSize, ?int $beforeNumber, array $ignoreParentWhere): array =>
                    $this->buildOwnQueryList($user, $searchParams, $batchSize, $beforeNumber, $ignoreParentWhere),
                $offset,
                $maxSize,
            );
        }

        $limit = $maxSize !== null ? $offset + $maxSize + 1 : null;
        $queryList = $this->buildOwnQueryList($user, $searchParams, $limit);

        return $this->processQueryList($queryList, $offset, $maxSize);
    }

    /**
     * @param array<int, array<string, mixed>> $ignoreParentWhere
     * @return Select[]
     */
    private function buildUserQueryList(
        User $user,
        SearchParams $searchParams,
        ?int $limit,
        ?int $beforeNumber = null,
        array $ignoreParentWhere = [],
    ): array {
        $baseBuilder = $this->createBaseBuilder($searchParams, $limit, $beforeNumber, $ignoreParentWhere);

        $queryList = [];

        $this->buildSubscriptionQueries($user, $baseBuilder, $queryList, $searchParams);
        $this->buildSubscriptionSuperQuery($user, $baseBuilder, $queryList, $searchParams);
        $this->buildPostedToUserQuery($user, $baseBuilder, $queryList);
        $this->buildPostedToPortalQuery($user, $baseBuilder, $queryList);
        $this->buildPostedToTeamsQuery($user, $baseBuilder, $queryList);
        $this->buildPostedByUserQuery($user, $baseBuilder, $queryList);
        $this->buildPostedToGlobalQuery($user, $baseBuilder, $queryList);

        return $queryList;
    }

    /**
     * @param array<int, array<string, mixed>> $ignoreParentWhere
     * @return Select[]
     */
    private function buildOwnQueryList(
        User $user,
        SearchParams $searchParams,
        ?int $limit,
        ?int $beforeNumber = null,
        array $ignoreParentWhere = [],
    ): array {
        $baseBuilder = $this->createBaseBuilder($searchParams, $limit, $beforeNumber, $ignoreParentWhere);

        $builder = (clone $baseBuilder)
            ->where(['createdById' => $user->getId()]);

        $ignoreWhereClause = $this->getSubscriptionIgnoreWhereClause($this->user);

        if ($ignoreWhereClause !== []) {
            $builder->where($ignoreWhereClause);
        }

        $queryList = [];

        if ($this->user->isEffectiveAdmin()) {
            $queryList[] = $builder->build();
        } else {
            $this->queryHelper->buildAccessQueries(
                user: $this->user,
                baseBuilder: $builder,
                queryList: $queryList,
            );
        }

        return $queryList;
    }

    /**
     * @param array<int, array<string, mixed>> $ignoreParentWhere
     */
    private function createBaseBuilder(
        SearchParams $searchParams,
        ?int $limit,
        ?int $beforeNumber = null,
        array $ignoreParentWhere = [],
    ): SelectBuilder {
        $baseBuilder = $this->queryHelper->buildBaseQueryBuilder($searchParams)
            ->select($this->queryHelper->getUserQuerySelect())
            ->leftJoin(Field::CREATED_BY)
            ->order('number', Order::DESC);

        if ($limit !== null) {
            $baseBuilder->limit(0, $limit);
        }

        if ($beforeNumber !== null) {
            $baseBuilder->where(['number<' => $beforeNumber]);
        }

        if ($ignoreParentWhere !== []) {
            $baseBuilder->where($ignoreParentWhere);
        }

        return $baseBuilder;
    }

    /**
     * @return array<string|int, mixed>
     */
    private function getSubscriptionIgnoreWhereClause(User $user): array
    {
        $ignoreScopeList = $this->helper->getIgnoreScopeList($user, true);
        $ignoreRelatedScopeList = $this->helper->getIgnoreScopeList($user);

        $whereClause = [];

        if ($ignoreRelatedScopeList !== []) {
            $whereClause[] = [
                'OR' => [
                    'relatedType' => null,
                    'relatedType!=' => $ignoreRelatedScopeList,
                ]
            ];
        }

        if ($ignoreScopeList !== []) {
            $whereClause[] = [
                'OR' => [
                    'parentType' => null,
                    'parentType!=' => $ignoreScopeList,
                ]
            ];
        }

        if (in_array(Email::ENTITY_TYPE, $ignoreRelatedScopeList)) {
            $whereClause[] = [
                'type!=' => [
                    Note::TYPE_EMAIL_RECEIVED,
                    Note::TYPE_EMAIL_SENT,
                ],
            ];
        }

        return $whereClause;
    }

    private function loadNoteAdditionalFields(Note $note): void
    {
        $note->loadAdditionalFields();
    }

    private function getUserAclManager(User $user): ?AclManager
    {
        try {
            return $this->userAclManagerProvider->get($user);
        } catch (Acl\Exceptions\NotAvailable) {
            return null;
        }
    }

    /**
     * @param Select[] $queryList
     */
    private function buildSubscriptionQueriesPortal(
        User $user,
        SelectBuilder $builder,
        array &$queryList
    ): void {

        if (!$user->isPortal()) {
            return;
        }

        $builder->where([
            'isInternal' => false,
        ]);

        $orGroup = [
            [
                'relatedId' => null,
            ],
            [
                'relatedId!=' => null,
                'relatedType!=' => $this->helper->getNotAllEntityTypeList($user),
            ],
        ];

        $aclManager = $this->getUserAclManager($user);

        if ($aclManager && $aclManager->check($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
            $orGroup[] = [
                'relatedId!=' => null,
                'relatedType' => Email::ENTITY_TYPE,
                'noteUser.userId' => $user->getId(),
            ];

            $builder->leftJoin(
                'noteUser',
                'noteUser', [
                    'noteUser.noteId=:' => 'id',
                    'noteUser.deleted' => false,
                    'note.relatedType' => Email::ENTITY_TYPE,
                ]
            );
        }

        $builder->where([
            'OR' => $orGroup,
        ]);

        $queryList[] = $builder->build();
    }

    /**
     * @param SearchParams $searchParams
     * @param Select[] $queryList
     */
    private function buildSubscriptionQueries(
        User $user,
        SelectBuilder $baseBuilder,
        array &$queryList,
        SearchParams $searchParams
    ): void {

        $ignoreWhereClause = $this->getSubscriptionIgnoreWhereClause($this->user);

        $builder = clone $baseBuilder;

        $builder
            ->join(
                StreamSubscription::ENTITY_TYPE,
                'subscription',
                [
                    'entityType:' => 'parentType',
                    'entityId:' => 'parentId',
                    'subscription.userId' => $user->getId(),
                ]
            );

        if ($ignoreWhereClause !== []) {
            $builder->where($ignoreWhereClause);
        }

        if ($user->getId() !== $this->user->getId()) {
            $targetIgnoreWhereClause = $this->getSubscriptionIgnoreWhereClause($user);

            if ($targetIgnoreWhereClause !== []) {
                $builder->where($targetIgnoreWhereClause);
            }
        }

        if ($user->isPortal()) {
            $this->buildSubscriptionQueriesPortal($user, $builder, $queryList);

            return;
        }

        if ($searchParams->getPrimaryFilter() === self::FILTER_POSTS) {
            // No need access control as posts do not have a 'related' link.
            $queryList[] = $builder->build();

            return;
        }

        $accessUser = $this->user->isEffectiveAdmin() ? $user : $this->user;

        $this->queryHelper->buildAccessQueries(
            user: $accessUser,
            baseBuilder: $builder,
            queryList: $queryList,
        );
    }

    /**
     * @param SearchParams $searchParams
     * @param Select[] $queryList
     */
    private function buildSubscriptionSuperQuery(
        User $user,
        SelectBuilder $baseBuilder,
        array &$queryList,
        SearchParams $searchParams
    ): void {

        if ($user->isPortal()) {
            return;
        }

        if ($searchParams->getPrimaryFilter() === self::FILTER_POSTS) {
            // Posts do not have a 'super-parent'.
            // They are not visible to super parent subscribers.
            // Bypassing for a performance reason.
            return;
        }

        $ignoreWhereClause = $this->getSubscriptionIgnoreWhereClause($this->user);

        $builder = clone $baseBuilder;

        $builder
            ->join(
                StreamSubscription::ENTITY_TYPE,
                'subscription',
                [
                    // Improves performance significantly.
                    'entityType' => Account::ENTITY_TYPE,
                    //'entityType:' => 'superParentType',
                    'entityId:' => 'superParentId',
                    'subscription.userId' => $user->getId(),
                ]
            )
            // NOT EXISTS sub-query would perform very slow.
            ->leftJoin(
                StreamSubscription::ENTITY_TYPE,
                'subscriptionExclude',
                [
                    'entityType:' => 'parentType',
                    'entityId:' => 'parentId',
                    'subscriptionExclude.userId' => $user->getId(),
                ]
            )
            ->where([
                'OR' => [
                    'parentId!=:' => 'superParentId',
                    'parentType!=:' => 'superParentType',
                ],
                'subscriptionExclude.id' => null,
            ])
            ->where(['superParentType' => Account::ENTITY_TYPE]);

        if ($ignoreWhereClause !== []) {
            $builder->where($ignoreWhereClause);
        }

        if ($user->getId() !== $this->user->getId()) {
            $targetIgnoreWhereClause = $this->getSubscriptionIgnoreWhereClause($user);

            if ($targetIgnoreWhereClause !== []) {
                $builder->where($targetIgnoreWhereClause);
            }
        }

        $accessUser = $this->user->isEffectiveAdmin() ? $user : $this->user;

        $this->queryHelper->buildAccessQueries(
            user: $accessUser,
            baseBuilder: $builder,
            queryList: $queryList,
            super: true,
        );
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedToUserQuery(User $user, SelectBuilder $baseBuilder, array &$queryList): void
    {
        $queryList[] = $this->queryHelper->buildPostedToUserQuery($user, $baseBuilder);
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedToPortalQuery(User $user, SelectBuilder $baseBuilder, array &$queryList): void
    {
        $query = $this->queryHelper->buildPostedToPortalQuery($user, $baseBuilder);

        if (!$query) {
            return;
        }

        $queryList[] = $query;
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedToTeamsQuery(User $user, SelectBuilder $baseBuilder, array &$queryList): void
    {
        $query = $this->queryHelper->buildPostedToTeamsQuery($user, $baseBuilder);

        if (!$query) {
            return;
        }

        $queryList[] = $query;
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedByUserQuery(User $user, SelectBuilder $baseBuilder, array &$queryList): void
    {
        $queryList[] = $this->queryHelper->buildPostedByUserQuery($user, $baseBuilder);
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedToGlobalQuery(User $user, SelectBuilder $baseBuilder, array &$queryList): void
    {
        $query = $this->queryHelper->buildPostedToGlobalQuery($user, $baseBuilder);

        if (!$query) {
            return;
        }

        $queryList[] = $query;
    }

    /**
     * @param Select[] $queryList
     * @return RecordCollection<Note>
     */
    private function processQueryList(
        array $queryList,
        int $offset,
        ?int $maxSize,
    ): RecordCollection {
        if ($queryList === []) {
            /** @var EntityCollection<Note> $emptyCollection */
            $emptyCollection = $this->entityManager
                ->getCollectionFactory()
                ->create(Note::ENTITY_TYPE, []);

            return RecordCollection::createNoCount($emptyCollection, $maxSize);
        }

        $builder = $this->entityManager
            ->getQueryBuilder()
            ->union()
            ->all()
            ->order('number', Order::DESC);

        if ($maxSize !== null) {
            $builder->limit($offset, $maxSize + 1);
        } else if ($offset > 0) {
            $builder->limit($offset, null);
        }

        foreach ($queryList as $query) {
            $builder->query($query);
        }

        $unionQuery = $builder->build();

        $sql = $this->entityManager
            ->getQueryComposer()
            ->compose($unionQuery);

        $sthCollection = $this->entityManager
            ->getRDBRepositoryByClass(Note::class)
            ->findBySql($sql);

        $collection = $this->entityManager
            ->getCollectionFactory()
            ->createFromSthCollection($sthCollection);

        foreach ($collection as $e) {
            $this->loadNoteAdditionalFields($e);
            $this->noteAccessControl->apply($e, $this->user);
            $this->noteHelper->prepare($e);
        }

        $this->massNotePreparator->prepare($collection);

        return RecordCollection::createNoCount($collection, $maxSize);
    }

    /**
     * @param callable(int, ?int, array<int, array<string, mixed>>): Select[] $queryListProvider
     * @return RecordCollection<Note>
     */
    private function processQueryListWithAccessCheck(
        callable $queryListProvider,
        int $offset,
        ?int $maxSize,
    ): RecordCollection {
        $needed = $maxSize !== null ? $offset + $maxSize + 1 : null;

        $beforeNumber = null;
        /** @var array<string, bool> $parentAccessCache */
        $parentAccessCache = [];
        /** @var array<string, bool> $relatedAccessCache */
        $relatedAccessCache = [];
        /** @var array<string, true> $seenNoteIds */
        $seenNoteIds = [];
        /** @var array<int, array<string, mixed>> $ignoreParentWhere */
        $ignoreParentWhere = [];
        /** @var Note[] $filteredList */
        $filteredList = [];

        for ($iteration = 0; $iteration < self::ACCESS_CHECK_ITERATION_LIMIT; $iteration++) {
            $remaining = $needed !== null
                ? max(0, $needed - count($filteredList))
                : self::ACCESS_CHECK_UNBOUNDED_BATCH_SIZE;
            $batchSize = min(
                max($remaining, self::ACCESS_CHECK_MIN_BATCH_SIZE),
                self::ACCESS_CHECK_MAX_BATCH_SIZE,
            );

            $queryList = $queryListProvider($batchSize, $beforeNumber, $ignoreParentWhere);

            if ($queryList === []) {
                break;
            }

            $builder = $this->entityManager
                ->getQueryBuilder()
                ->union()
                ->all()
                ->order('number', Order::DESC)
                ->limit(0, $batchSize);

            foreach ($queryList as $query) {
                $builder->query($query);
            }

            $unionQuery = $builder->build();

            $sql = $this->entityManager
                ->getQueryComposer()
                ->compose($unionQuery);

            $sthCollection = $this->entityManager
                ->getRDBRepositoryByClass(Note::class)
                ->findBySql($sql);

            $batch = $this->entityManager
                ->getCollectionFactory()
                ->createFromSthCollection($sthCollection);

            $batchCount = count($batch);

            if ($batchCount === 0) {
                break;
            }

            $minNumber = null;

            foreach ($batch as $e) {
                $number = $this->getNoteNumber($e);

                if ($number !== null && ($minNumber === null || $number < $minNumber)) {
                    $minNumber = $number;
                }

                $noteId = $e->getId();

                if ($noteId !== '') {
                    if (isset($seenNoteIds[$noteId])) {
                        continue;
                    }

                    $seenNoteIds[$noteId] = true;
                }

                $parentType = $e->getParentType();
                $parentId = $e->getParentId();

                if ($parentId && !$parentType) {
                    continue;
                }

                if ($parentType && $parentId) {
                    $cacheKey = $parentType . "\0" . $parentId;

                    if (!array_key_exists($cacheKey, $parentAccessCache)) {
                        $parentAllowed = $this->checkParentAccess($parentType, $parentId);
                        $parentAccessCache[$cacheKey] = $parentAllowed;

                        if (!$parentAllowed && count($ignoreParentWhere) < self::ACCESS_CHECK_IGNORE_PARENT_LIMIT) {
                            $ignoreParentWhere[] = [
                                'OR' => [
                                    'parentType!=' => $parentType,
                                    'parentId!=' => $parentId,
                                    'parentType' => null,
                                    'parentId' => null,
                                ],
                            ];
                        }
                    }

                    $allowed = $parentAccessCache[$cacheKey];

                    if ($allowed) {
                        $allowed = $this->checkRelatedAccess($e, $relatedAccessCache);
                    }
                } else {
                    $allowed =
                        $this->checkRelatedAccess($e, $relatedAccessCache) &&
                        $this->checkNoteEntityRead($e);
                }

                if (!$allowed) {
                    continue;
                }

                $filteredList[] = $e;

                if ($needed !== null && count($filteredList) >= $needed) {
                    break 2;
                }
            }

            if ($batchCount < $batchSize || $minNumber === null) {
                break;
            }

            $beforeNumber = $minNumber;
        }

        $pageList = $maxSize !== null
            ? array_slice($filteredList, $offset, $maxSize + 1)
            : array_slice($filteredList, $offset);

        foreach ($pageList as $e) {
            $this->loadNoteAdditionalFields($e);
            $this->noteAccessControl->apply($e, $this->user);
            $this->noteHelper->prepare($e);
        }

        /** @var EntityCollection<Note> $collection */
        $collection = $this->entityManager
            ->getCollectionFactory()
            ->create(Note::ENTITY_TYPE, $pageList);

        $this->massNotePreparator->prepare($collection);

        return RecordCollection::createNoCount($collection, $maxSize);
    }

    private function getNoteNumber(Note $note): ?int
    {
        if (!$note->has(Note::FIELD_NUMBER)) {
            return null;
        }

        $number = $note->get(Note::FIELD_NUMBER);

        if (is_int($number)) {
            return $number;
        }

        if (is_string($number) && preg_match('/^-?\d+$/', $number) === 1) {
            return (int) $number;
        }

        return null;
    }

    private function checkParentAccess(string $parentType, string $parentId): bool
    {
        try {
            if (
                !$this->acl->checkScope($parentType, Table::ACTION_READ) ||
                !$this->acl->checkScope($parentType, Table::ACTION_STREAM)
            ) {
                return false;
            }
        } catch (Acl\Exceptions\NotImplemented) {
            return false;
        }

        if (!$this->entityManager->hasRepository($parentType)) {
            return false;
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if (!$parent) {
            return false;
        }

        try {
            return
                $this->acl->checkEntityRead($parent) &&
                $this->acl->checkEntityStream($parent);
        } catch (Acl\Exceptions\NotImplemented) {
            return false;
        }
    }

    /**
     * @param array<string, bool> $relatedAccessCache
     */
    private function checkRelatedAccess(Note $note, array &$relatedAccessCache): bool
    {
        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();

        if ($relatedId && !$relatedType) {
            return false;
        }

        if (!$relatedType || !$relatedId) {
            return true;
        }

        $cacheKey = $relatedType . "\0" . $relatedId;

        if (array_key_exists($cacheKey, $relatedAccessCache)) {
            return $relatedAccessCache[$cacheKey];
        }

        try {
            if (!$this->acl->checkScope($relatedType, Table::ACTION_READ)) {
                $relatedAccessCache[$cacheKey] = false;

                return false;
            }
        } catch (Acl\Exceptions\NotImplemented) {
            $relatedAccessCache[$cacheKey] = false;

            return false;
        }

        if (!$this->entityManager->hasRepository($relatedType)) {
            $relatedAccessCache[$cacheKey] = false;

            return false;
        }

        $related = $this->entityManager->getEntityById($relatedType, $relatedId);

        try {
            $allowed = $related !== null ?
                $this->acl->checkEntityRead($related) :
                $this->acl->checkReadAll($relatedType);
        } catch (Acl\Exceptions\NotImplemented) {
            $allowed = false;
        }

        $relatedAccessCache[$cacheKey] = $allowed;

        return $allowed;
    }

    private function checkNoteEntityRead(Note $note): bool
    {
        try {
            return $this->acl->checkEntityRead($note);
        } catch (Acl\Exceptions\NotImplemented) {
            return false;
        }
    }
}
