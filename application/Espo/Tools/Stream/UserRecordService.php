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
use Espo\Core\Utils\Metadata;
use Espo\ORM\Collection;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;

class UserRecordService
{
    private const string FILTER_POSTS = 'posts';
    private const int ITERATION_LIMIT = 50;
    private const int FILTER_BATCH_MIN_SIZE = 20;
    private const int FILTER_BATCH_MAX_SIZE = 200;
    private const int FILTER_UNBOUNDED_BATCH_SIZE = 100;

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private Acl $acl,
        private Metadata $metadata,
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
        $user = $this->resolveTargetUser($userId);

        $offset = max(0, $searchParams->getOffset() ?? 0);
        $maxSize = $searchParams->getMaxSize();

        $baseBuilder = $this->queryHelper->buildBaseQueryBuilder($searchParams)
            ->select($this->queryHelper->getUserQuerySelect())
            ->leftJoin(Field::CREATED_BY)
            ->order('number', Order::DESC);

        $needsNoteAclFilter = $user->getId() !== $this->user->getId() && !$this->acl->checkAdmin();

        if (!$needsNoteAclFilter) {
            if ($maxSize !== null) {
                $baseBuilder->limit(0, $offset + $maxSize + 1);
            }

            $queryList = $this->buildFindQueryList($user, $baseBuilder, $searchParams);

            return $this->processQueryList($queryList, $offset, $maxSize);
        }

        $baseBuilder->where($this->getSubscriptionIgnoreWhereClause($this->user));

        return $this->processFilteredQueryList(
            $baseBuilder,
            fn (SelectBuilder $iterationBuilder): array =>
                $this->buildFindQueryList($user, $iterationBuilder, $searchParams),
            $offset,
            $maxSize,
        );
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
        $user = $this->resolveTargetUser($userId);

        $offset = max(0, $searchParams->getOffset() ?? 0);
        $maxSize = $searchParams->getMaxSize();

        $baseBuilder = $this->queryHelper->buildBaseQueryBuilder($searchParams)
            ->select($this->queryHelper->getUserQuerySelect())
            ->leftJoin(Field::CREATED_BY)
            ->order('number', Order::DESC);

        $needsNoteAclFilter = !$this->acl->checkAdmin();

        if (!$needsNoteAclFilter) {
            if ($maxSize !== null) {
                $baseBuilder->limit(0, $offset + $maxSize + 1);
            }

            $queryList = [
                (clone $baseBuilder)
                    ->where(['createdById' => $user->getId()])
                    ->build(),
            ];

            return $this->processQueryList($queryList, $offset, $maxSize);
        }

        $baseBuilder->where($this->getSubscriptionIgnoreWhereClause($this->user));

        if ($this->user->isPortal()) {
            $baseBuilder->where(['isInternal' => false]);
        }

        return $this->processFilteredQueryList(
            $baseBuilder,
            fn (SelectBuilder $iterationBuilder): array => [
                (clone $iterationBuilder)
                    ->where(['createdById' => $user->getId()])
                    ->build(),
            ],
            $offset,
            $maxSize,
        );
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     */
    private function resolveTargetUser(?string $userId): User
    {
        $userId ??= $this->user->getId();

        if ($userId === $this->user->getId()) {
            return $this->user;
        }

        if ($this->user->isPortal()) {
            throw new Forbidden("No access to another user's stream.");
        }

        $user = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user) {
            throw new NotFound("User not found.");
        }

        if (!$this->acl->checkEntityRead($user)) {
            throw new Forbidden("No read access to user.");
        }

        if (!$this->acl->checkAdmin() && $user->isApi()) {
            throw new Forbidden("No access to API user stream.");
        }

        /** @noinspection PhpRedundantOptionalArgumentInspection */
        if (!$this->acl->checkUserPermission($user, Acl\Permission::USER)) {
            throw new Forbidden("No user permission access.");
        }

        return $user;
    }

    /**
     * @return Select[]
     */
    private function buildFindQueryList(
        User $user,
        SelectBuilder $baseBuilder,
        SearchParams $searchParams,
    ): array {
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
     * @return array<string|int, mixed>
     */
    private function getSubscriptionIgnoreWhereClause(User $user): array
    {
        $ignoreScopeList = $this->helper->getIgnoreScopeList($user, true);
        $ignoreRelatedScopeList = $this->helper->getIgnoreScopeList($user);

        if (empty($ignoreScopeList) && empty($ignoreRelatedScopeList)) {
            return [];
        }

        $whereClause = [];

        if (!empty($ignoreRelatedScopeList)) {
            $whereClause[] = [
                'OR' => [
                    'relatedType' => null,
                    'relatedType!=' => $ignoreRelatedScopeList,
                ]
            ];
        }

        if (!empty($ignoreScopeList)) {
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

        $ignoreWhereClause = $this->getSubscriptionIgnoreWhereClause($user);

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
            )
            ->where($ignoreWhereClause);

        if ($user->isPortal()) {
            $this->buildSubscriptionQueriesPortal($user, $builder, $queryList);

            return;
        }

        if ($searchParams->getPrimaryFilter() === self::FILTER_POSTS) {
            // No need access control as posts do not have a 'related' link.
            $queryList[] = $builder->build();

            return;
        }

        $this->queryHelper->buildAccessQueries(
            user: $user,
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

        $ignoreWhereClause = $this->getSubscriptionIgnoreWhereClause($user);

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
            ->where(['superParentType' => Account::ENTITY_TYPE])
            ->where($ignoreWhereClause);

        $this->queryHelper->buildAccessQueries(
            user: $user,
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
        ?int $maxSize
    ): RecordCollection {
        $builder = $this->entityManager
            ->getQueryBuilder()
            ->union()
            ->all()
            ->order('number', Order::DESC);

        if ($maxSize !== null) {
            $builder->limit($offset, $maxSize + 1);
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

        if ($maxSize === null && $offset > 0) {
            $list = array_slice(iterator_to_array($sthCollection), $offset);

            /** @var Collection<Note> $collection */
            $collection = $this->entityManager
                ->getCollectionFactory()
                ->create(Note::ENTITY_TYPE, $list);
        } else {
            $collection = $this->entityManager
                ->getCollectionFactory()
                ->createFromSthCollection($sthCollection);
        }

        return $this->finalizeCollection($collection, $maxSize);
    }

    /**
     * @param callable(SelectBuilder): Select[] $queryListFactory
     * @return RecordCollection<Note>
     */
    private function processFilteredQueryList(
        SelectBuilder $baseBuilder,
        callable $queryListFactory,
        int $offset,
        ?int $maxSize,
    ): RecordCollection {
        $offset = max(0, $offset);
        $needed = $maxSize !== null ? $offset + $maxSize + 1 : null;
        $batchSize = $needed !== null ?
            min(max($needed, self::FILTER_BATCH_MIN_SIZE), self::FILTER_BATCH_MAX_SIZE) :
            self::FILTER_UNBOUNDED_BATCH_SIZE;

        /** @var Note[] $list */
        $list = [];
        /** @var array<string, bool> $seenIds */
        $seenIds = [];
        /** @var array<string, bool> $parentAccessCache */
        $parentAccessCache = [];
        /** @var array<string, bool> $relatedAccessCache */
        $relatedAccessCache = [];

        $iterationBuilder = (clone $baseBuilder)->limit(0, $batchSize);

        for ($i = 0; $i < self::ITERATION_LIMIT; $i++) {
            $queryList = $queryListFactory($iterationBuilder);

            $unionBuilder = $this->entityManager
                ->getQueryBuilder()
                ->union()
                ->all()
                ->order('number', Order::DESC)
                ->limit(0, $batchSize);

            foreach ($queryList as $query) {
                $unionBuilder->query($query);
            }

            $sql = $this->entityManager
                ->getQueryComposer()
                ->compose($unionBuilder->build());

            $sthCollection = $this->entityManager
                ->getRDBRepositoryByClass(Note::class)
                ->findBySql($sql);

            /** @var Note[] $subList */
            $subList = iterator_to_array($sthCollection);

            if ($subList === []) {
                break;
            }

            // Capture cursor before filtering.
            $lastNumber = end($subList)->getNumber();

            foreach ($subList as $note) {
                $noteId = $note->getId();

                if (isset($seenIds[$noteId])) {
                    continue;
                }

                $seenIds[$noteId] = true;

                if ($this->checkNoteAccess($note, $parentAccessCache, $relatedAccessCache)) {
                    $list[] = $note;
                }
            }

            if ($needed !== null && count($list) >= $needed) {
                break;
            }

            if (count($subList) < $batchSize) {
                break;
            }

            $iterationBuilder = (clone $baseBuilder)
                ->where(['number<' => $lastNumber])
                ->limit(0, $batchSize);
        }

        $slicedList = array_slice($list, $offset, $maxSize !== null ? $maxSize + 1 : null);

        /** @var Collection<Note> $collection */
        $collection = $this->entityManager
            ->getCollectionFactory()
            ->create(Note::ENTITY_TYPE, $slicedList);

        return $this->finalizeCollection($collection, $maxSize);
    }

    /**
     * @param Collection<Note> $collection
     * @return RecordCollection<Note>
     */
    private function finalizeCollection(Collection $collection, ?int $maxSize): RecordCollection
    {
        foreach ($collection as $e) {
            $this->loadNoteAdditionalFields($e);
            $this->noteAccessControl->apply($e, $this->user);
            $this->noteHelper->prepare($e);
        }

        $this->massNotePreparator->prepare($collection);

        return RecordCollection::createNoCount($collection, $maxSize);
    }

    /**
     * @param array<string, bool> $parentAccessCache
     * @param array<string, bool> $relatedAccessCache
     */
    private function checkNoteAccess(
        Note $note,
        array &$parentAccessCache,
        array &$relatedAccessCache,
    ): bool {
        if ($this->user->isPortal() && $note->isInternal()) {
            return false;
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();

        if ($relatedType !== null && $relatedId !== null) {
            $relatedKey = $relatedType . ':' . $relatedId;

            if (!array_key_exists($relatedKey, $relatedAccessCache)) {
                $related = $this->entityManager->hasRepository($relatedType) ?
                    $note->getRelated() :
                    null;

                $relatedAccessCache[$relatedKey] =
                    $related !== null &&
                    $this->acl->tryCheck($related, Table::ACTION_READ);
            }

            if (!$relatedAccessCache[$relatedKey]) {
                return false;
            }
        }

        if ($parentType !== null && $parentId !== null) {
            if (
                !$this->metadata->get(['scopes', $parentType, 'stream']) ||
                !$this->entityManager->hasRepository($parentType)
            ) {
                return false;
            }

            $key = $parentType . ':' . $parentId;

            if (!array_key_exists($key, $parentAccessCache)) {
                $parent = $note->getParent();

                $parentAccessCache[$key] =
                    $parent !== null &&
                    $this->acl->tryCheck($parent, Table::ACTION_READ) &&
                    $this->acl->tryCheck($parent, Table::ACTION_STREAM);
            }

            return $parentAccessCache[$key];
        }

        return $this->acl->checkEntityRead($note);
    }
}
