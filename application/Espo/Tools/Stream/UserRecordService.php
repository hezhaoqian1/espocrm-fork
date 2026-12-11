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
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;

class UserRecordService
{
    private const string FILTER_POSTS = 'posts';
    private const int FILTERED_FIRST_BATCH_MIN_SIZE = 20;
    private const int FILTERED_OFFSET_MIN_BATCH_SIZE = 50;
    private const int FILTERED_MAX_BATCH_SIZE = 100;
    private const int FILTERED_DEFAULT_BATCH_SIZE = 100;
    private const int FILTERED_MAX_BATCHES = 50;
    private const int FILTERED_MAX_UNCACHED_ACL_CHECKS = 500;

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

        if ($this->user->isPortal() && $userId !== $this->user->getId()) {
            throw new Forbidden("No user permission access.");
        }

        $user = $userId === $this->user->getId() ?
            $this->user :
            $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user) {
            throw new NotFound("User not found.");
        }

        /** @noinspection PhpRedundantOptionalArgumentInspection */
        if (!$this->acl->checkUserPermission($user, Acl\Permission::USER)) {
            throw new Forbidden("No user permission access.");
        }

        $offset = max(0, $searchParams->getOffset() ?? 0);
        $maxSize = $searchParams->getMaxSize();

        if ($maxSize !== null) {
            $maxSize = max(0, $maxSize);
        }

        $baseBuilder = $this->queryHelper->buildBaseQueryBuilder($searchParams)
            ->select($this->queryHelper->getUserQuerySelect())
            ->leftJoin(Field::CREATED_BY)
            ->order('number', Order::DESC);

        $isCrossUserNonAdmin =
            $user->getId() !== $this->user->getId() &&
            !$this->user->isEffectiveAdmin();

        if ($isCrossUserNonAdmin) {
            $baseBuilder->where($this->getSubscriptionIgnoreWhereClause($this->user));

            return $this->findFilteredForRequester(
                offset: $offset,
                maxSize: $maxSize,
                batchFetcher: function (?int $beforeNumber, int $batchSize) use ($user, $baseBuilder, $searchParams): array {
                    $iterBuilder = (clone $baseBuilder)->limit(0, $batchSize);

                    if ($beforeNumber !== null) {
                        $iterBuilder->where(['number<' => $beforeNumber]);
                    }

                    $queryList = [];

                    $this->buildSubscriptionQueries($user, $iterBuilder, $queryList, $searchParams);
                    $this->buildSubscriptionSuperQuery($user, $iterBuilder, $queryList, $searchParams);
                    $this->buildPostedToUserQuery($user, $iterBuilder, $queryList);
                    $this->buildPostedToPortalQuery($user, $iterBuilder, $queryList);
                    $this->buildPostedToTeamsQuery($user, $iterBuilder, $queryList);
                    $this->buildPostedByUserQuery($user, $iterBuilder, $queryList);
                    $this->buildPostedToGlobalQuery($user, $iterBuilder, $queryList);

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

                    $sth = $this->entityManager
                        ->getRDBRepositoryByClass(Note::class)
                        ->findBySql($sql);

                    /** @var Note[] */
                    return iterator_to_array($sth);
                },
            );
        }

        if ($maxSize !== null) {
            $baseBuilder->limit(0, $offset + $maxSize + 1);
        }

        $queryList = [];

        $this->buildSubscriptionQueries($user, $baseBuilder, $queryList, $searchParams);
        $this->buildSubscriptionSuperQuery($user, $baseBuilder, $queryList, $searchParams);
        $this->buildPostedToUserQuery($user, $baseBuilder, $queryList);
        $this->buildPostedToPortalQuery($user, $baseBuilder, $queryList);
        $this->buildPostedToTeamsQuery($user, $baseBuilder, $queryList);
        $this->buildPostedByUserQuery($user, $baseBuilder, $queryList);
        $this->buildPostedToGlobalQuery($user, $baseBuilder, $queryList);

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
        if ($this->user->isPortal() && $userId !== $this->user->getId()) {
            throw new Forbidden("No user permission access.");
        }

        $user = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user) {
            throw new NotFound("User not found.");
        }

        /** @noinspection PhpRedundantOptionalArgumentInspection */
        if (!$this->acl->checkUserPermission($user, Acl\Permission::USER)) {
            throw new Forbidden("No user permission access.");
        }

        $offset = max(0, $searchParams->getOffset() ?? 0);
        $maxSize = $searchParams->getMaxSize();

        if ($maxSize !== null) {
            $maxSize = max(0, $maxSize);
        }

        $baseBuilder = $this->queryHelper->buildBaseQueryBuilder($searchParams)
            ->select($this->queryHelper->getUserQuerySelect())
            ->leftJoin(Field::CREATED_BY)
            ->where(['createdById' => $user->getId()])
            ->where($this->getSubscriptionIgnoreWhereClause($this->user))
            ->order('number', Order::DESC);

        if ($this->user->isPortal()) {
            $baseBuilder->where(['isInternal' => false]);
        }

        if ($this->user->isEffectiveAdmin()) {
            $adminBuilder = clone $baseBuilder;

            if ($maxSize !== null) {
                $adminBuilder->limit(0, $offset + $maxSize + 1);
            }

            return $this->processQueryList([$adminBuilder->build()], $offset, $maxSize);
        }

        return $this->findFilteredForRequester(
            offset: $offset,
            maxSize: $maxSize,
            batchFetcher: function (?int $beforeNumber, int $batchSize) use ($baseBuilder): array {
                $iterBuilder = (clone $baseBuilder)->limit(0, $batchSize);

                if ($beforeNumber !== null) {
                    $iterBuilder->where(['number<' => $beforeNumber]);
                }

                $batchCollection = $this->entityManager
                    ->getRDBRepositoryByClass(Note::class)
                    ->clone($iterBuilder->build())
                    ->find();

                /** @var Note[] */
                return iterator_to_array($batchCollection);
            },
        );
    }

    /**
     * @param callable(?int, int): Note[] $batchFetcher
     * @return RecordCollection<Note>
     */
    private function findFilteredForRequester(
        int $offset,
        ?int $maxSize,
        callable $batchFetcher,
    ): RecordCollection {
        if ($maxSize === null) {
            $firstBatchSize = self::FILTERED_DEFAULT_BATCH_SIZE;
        } else if ($offset === 0) {
            $firstBatchSize = min(
                max($maxSize + 1, self::FILTERED_FIRST_BATCH_MIN_SIZE),
                self::FILTERED_MAX_BATCH_SIZE,
            );
        } else {
            $firstBatchSize = min(
                max($offset + $maxSize + 1, self::FILTERED_OFFSET_MIN_BATCH_SIZE),
                self::FILTERED_MAX_BATCH_SIZE,
            );
        }

        $needed = $maxSize !== null ? $maxSize + 1 : null;

        /** @var Note[] $pageList */
        $pageList = [];
        /** @var array<string, bool> $aclCache */
        $aclCache = [];
        $skippedCount = 0;
        $uncachedAclChecks = 0;
        $beforeNumber = null;

        for ($batchIndex = 0; $batchIndex < self::FILTERED_MAX_BATCHES; $batchIndex++) {
            $currentBatchSize = $batchIndex === 0 ? $firstBatchSize : self::FILTERED_MAX_BATCH_SIZE;

            $batch = $batchFetcher($beforeNumber, $currentBatchSize);

            if ($batch === []) {
                break;
            }

            $lastNumber = end($batch)->getNumber();

            foreach ($batch as $note) {
                $allowed = $this->checkNoteReadForRequester($note, $aclCache, $uncachedAclChecks);

                if ($allowed === null) {
                    break 2;
                }

                if (!$allowed) {
                    continue;
                }

                if ($skippedCount < $offset) {
                    $skippedCount++;

                    continue;
                }

                $pageList[] = $note;

                if ($needed !== null && count($pageList) >= $needed) {
                    break 2;
                }
            }

            if (count($batch) < $currentBatchSize) {
                break;
            }

            $beforeNumber = $lastNumber;
        }

        /** @var \Espo\ORM\Collection<Note> $collection */
        $collection = $this->entityManager
            ->getCollectionFactory()
            ->create(Note::ENTITY_TYPE, $pageList);

        foreach ($collection as $e) {
            $this->loadNoteAdditionalFields($e);
            $this->noteAccessControl->apply($e, $this->user);
            $this->noteHelper->prepare($e);
        }

        $this->massNotePreparator->prepare($collection);

        return RecordCollection::createNoCount($collection, $maxSize);
    }

    /**
     * @param array<string, bool> $aclCache
     * @return ?bool Null when the per-request uncached ACL check budget is exhausted.
     */
    private function checkNoteReadForRequester(Note $note, array &$aclCache, int &$uncachedAclChecks): ?bool
    {
        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();

        // Only cache notes anchored to a parent entity (standalone posts have per-note targets/creators).
        $cacheKey = null;

        if ($parentType && $parentId) {
            $internalFlag = $this->user->isPortal() && $note->isInternal() ? '1' : '0';
            $cacheKey = $internalFlag . '|' . $parentType . '|' . $parentId . '|' .
                ($relatedType ?? '') . '|' . ($relatedId ?? '');

            if (array_key_exists($cacheKey, $aclCache)) {
                return $aclCache[$cacheKey];
            }
        }

        if ($uncachedAclChecks >= self::FILTERED_MAX_UNCACHED_ACL_CHECKS) {
            return null;
        }

        $uncachedAclChecks++;
        $allowed = $this->acl->tryCheck($note, Table::ACTION_READ);

        if ($cacheKey !== null) {
            $aclCache[$cacheKey] = $allowed;
        }

        return $allowed;
    }

    /**
     * @return array<string|int, mixed>
     */
    private function getSubscriptionIgnoreWhereClause(User $user): array
    {
        $ignoreScopeList = $this->helper->getIgnoreScopeList($user, true);
        $ignoreRelatedScopeList = $this->helper->getIgnoreScopeList($user);

        if ($ignoreScopeList === [] && $ignoreRelatedScopeList === []) {
            return [];
        }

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

        if (in_array(Email::ENTITY_TYPE, $ignoreRelatedScopeList, true)) {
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
}
