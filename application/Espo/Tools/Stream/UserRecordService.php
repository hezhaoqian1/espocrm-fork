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
use Espo\ORM\Entity;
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
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use RuntimeException;

class UserRecordService
{
    private const string FILTER_POSTS = 'posts';
    private const int ACCESS_CHECK_ITERATION_LIMIT = 50;
    private const int ACCESS_CHECK_IGNORE_PARENT_LIMIT = 50;
    private const int ACCESS_CHECK_MIN_BATCH_SIZE = 20;
    private const int ACCESS_CHECK_MAX_BATCH_SIZE = 200;
    private const int ACCESS_CHECK_UNBOUNDED_BATCH_SIZE = 200;
    private const int ACCESS_CHECK_MAX_OFFSET = 5000;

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
            $callerIgnoreWhereClause = null;
            $targetIgnoreWhereClause = null;
            /** @var array<string, array{team: string[], own: string[]}> $accessTypeListsCache */
            $accessTypeListsCache = [];

            return $this->processQueryListWithAccessCheck(
                function (int $batchSize, ?int $beforeNumber, array $ignoreParentWhere) use (
                    $user,
                    $searchParams,
                    &$callerIgnoreWhereClause,
                    &$targetIgnoreWhereClause,
                    &$accessTypeListsCache,
                ): array {
                    $callerIgnoreWhereClause ??= $this->getSubscriptionIgnoreWhereClause($this->user);
                    $targetIgnoreWhereClause ??= $this->getSubscriptionIgnoreWhereClause($user);

                    return $this->buildUserQueryList(
                        $user,
                        $searchParams,
                        $batchSize,
                        $beforeNumber,
                        $ignoreParentWhere,
                        $callerIgnoreWhereClause,
                        $targetIgnoreWhereClause,
                        $accessTypeListsCache,
                    );
                },
                $offset,
                $maxSize,
            );
        }

        $callerIgnoreWhereClause = $this->getSubscriptionIgnoreWhereClause($this->user);
        $targetIgnoreWhereClause = !$isSelf ?
            $this->getSubscriptionIgnoreWhereClause($user) :
            [];

        $limit = $maxSize !== null ? $offset + $maxSize + 1 : null;
        $queryList = $this->buildUserQueryList(
            $user,
            $searchParams,
            $limit,
            null,
            [],
            $callerIgnoreWhereClause,
            $targetIgnoreWhereClause,
        );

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
            $callerIgnoreWhereClause = null;

            return $this->processQueryListWithAccessCheck(
                function (int $batchSize, ?int $beforeNumber, array $ignoreParentWhere) use (
                    $user,
                    $searchParams,
                    &$callerIgnoreWhereClause,
                ): array {
                    $callerIgnoreWhereClause ??= $this->getSubscriptionIgnoreWhereClause($this->user);

                    return $this->buildOwnQueryList(
                        $user,
                        $searchParams,
                        $batchSize,
                        $beforeNumber,
                        $ignoreParentWhere,
                        $callerIgnoreWhereClause,
                    );
                },
                $offset,
                $maxSize,
            );
        }

        $callerIgnoreWhereClause = $this->getSubscriptionIgnoreWhereClause($this->user);
        $limit = $maxSize !== null ? $offset + $maxSize + 1 : null;
        $queryList = $this->buildOwnQueryList(
            $user,
            $searchParams,
            $limit,
            null,
            [],
            $callerIgnoreWhereClause,
        );

        return $this->processQueryList($queryList, $offset, $maxSize);
    }

    /**
     * @param array<int, array<string, mixed>> $ignoreParentWhere
     * @param array<string|int, mixed> $callerIgnoreWhereClause
     * @param array<string|int, mixed> $targetIgnoreWhereClause
     * @param array<string, array{team: string[], own: string[]}> $accessTypeListsCache
     * @return Select[]
     */
    private function buildUserQueryList(
        User $user,
        SearchParams $searchParams,
        ?int $limit,
        ?int $beforeNumber = null,
        array $ignoreParentWhere = [],
        array $callerIgnoreWhereClause = [],
        array $targetIgnoreWhereClause = [],
        array &$accessTypeListsCache = [],
    ): array {
        $baseBuilder = $this->createBaseBuilder($searchParams, $limit, $beforeNumber);

        $queryList = [];

        $this->buildSubscriptionQueries(
            $user,
            $baseBuilder,
            $queryList,
            $searchParams,
            $callerIgnoreWhereClause,
            $targetIgnoreWhereClause,
            $ignoreParentWhere,
            $accessTypeListsCache,
        );
        $this->buildSubscriptionSuperQuery(
            $user,
            $baseBuilder,
            $queryList,
            $searchParams,
            $callerIgnoreWhereClause,
            $targetIgnoreWhereClause,
            $ignoreParentWhere,
            $accessTypeListsCache,
        );
        $this->buildPostedToUserQuery($user, $baseBuilder, $queryList);
        $this->buildPostedToPortalQuery($user, $baseBuilder, $queryList);
        $this->buildPostedToTeamsQuery($user, $baseBuilder, $queryList);
        $this->buildPostedByUserQuery($user, $baseBuilder, $queryList);
        $this->buildPostedToGlobalQuery($user, $baseBuilder, $queryList);

        return $queryList;
    }

    /**
     * @param array<int, array<string, mixed>> $ignoreParentWhere
     * @param array<string|int, mixed> $callerIgnoreWhereClause
     * @return Select[]
     */
    private function buildOwnQueryList(
        User $user,
        SearchParams $searchParams,
        ?int $limit,
        ?int $beforeNumber = null,
        array $ignoreParentWhere = [],
        array $callerIgnoreWhereClause = [],
    ): array {
        $baseBuilder = $this->createBaseBuilder($searchParams, $limit, $beforeNumber);

        $builder = (clone $baseBuilder)
            ->where(['createdById' => $user->getId()]);

        if ($callerIgnoreWhereClause !== []) {
            $builder->where($callerIgnoreWhereClause);
        }

        if ($ignoreParentWhere !== []) {
            $builder->where($ignoreParentWhere);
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

    private function createBaseBuilder(
        SearchParams $searchParams,
        ?int $limit,
        ?int $beforeNumber = null,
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
     * @param array<string|int, mixed> $callerIgnoreWhereClause
     * @param array<string|int, mixed> $targetIgnoreWhereClause
     * @param array<int, array<string, mixed>> $ignoreParentWhere
     * @param array<string, array{team: string[], own: string[]}> $accessTypeListsCache
     */
    private function buildSubscriptionQueries(
        User $user,
        SelectBuilder $baseBuilder,
        array &$queryList,
        SearchParams $searchParams,
        array $callerIgnoreWhereClause = [],
        array $targetIgnoreWhereClause = [],
        array $ignoreParentWhere = [],
        array &$accessTypeListsCache = [],
    ): void {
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

        if ($callerIgnoreWhereClause !== []) {
            $builder->where($callerIgnoreWhereClause);
        }

        if ($targetIgnoreWhereClause !== []) {
            $builder->where($targetIgnoreWhereClause);
        }

        if ($ignoreParentWhere !== []) {
            $builder->where($ignoreParentWhere);
        }

        if ($user->isPortal()) {
            /** @var Select[] $portalQueryList */
            $portalQueryList = [];
            $this->buildSubscriptionQueriesPortal($user, $builder, $portalQueryList);

            if ($user->getId() !== $this->user->getId() && !$this->user->isEffectiveAdmin()) {
                foreach ($portalQueryList as $portalQuery) {
                    $this->queryHelper->buildAccessQueries(
                        user: $this->user,
                        baseBuilder: SelectBuilder::create()->clone($portalQuery),
                        queryList: $queryList,
                    );
                }

                return;
            }

            foreach ($portalQueryList as $portalQuery) {
                $queryList[] = $portalQuery;
            }

            return;
        }

        if ($searchParams->getPrimaryFilter() === self::FILTER_POSTS) {
            // No need access control as posts do not have a 'related' link.
            $queryList[] = $builder->build();

            return;
        }

        $this->appendAccessQueries(
            user: $user,
            builder: $builder,
            queryList: $queryList,
            super: false,
            accessTypeListsCache: $accessTypeListsCache,
        );
    }

    /**
     * @param SearchParams $searchParams
     * @param Select[] $queryList
     * @param array<string|int, mixed> $callerIgnoreWhereClause
     * @param array<string|int, mixed> $targetIgnoreWhereClause
     * @param array<int, array<string, mixed>> $ignoreParentWhere
     * @param array<string, array{team: string[], own: string[]}> $accessTypeListsCache
     */
    private function buildSubscriptionSuperQuery(
        User $user,
        SelectBuilder $baseBuilder,
        array &$queryList,
        SearchParams $searchParams,
        array $callerIgnoreWhereClause = [],
        array $targetIgnoreWhereClause = [],
        array $ignoreParentWhere = [],
        array &$accessTypeListsCache = [],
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

        if ($callerIgnoreWhereClause !== []) {
            $builder->where($callerIgnoreWhereClause);
        }

        if ($targetIgnoreWhereClause !== []) {
            $builder->where($targetIgnoreWhereClause);
        }

        if ($ignoreParentWhere !== []) {
            $builder->where($ignoreParentWhere);
        }

        $this->appendAccessQueries(
            user: $user,
            builder: $builder,
            queryList: $queryList,
            super: true,
            accessTypeListsCache: $accessTypeListsCache,
        );
    }

    /**
     * @param Select[] $queryList
     * @param array<string, array{team: string[], own: string[]}> $accessTypeListsCache
     */
    private function appendAccessQueries(
        User $user,
        SelectBuilder $builder,
        array &$queryList,
        bool $super = false,
        array &$accessTypeListsCache = [],
    ): void {
        $isSelf = $user->getId() === $this->user->getId();

        if ($isSelf || $this->user->isEffectiveAdmin()) {
            $this->queryHelper->buildAccessQueries(
                user: $user,
                baseBuilder: $builder,
                queryList: $queryList,
                super: $super,
            );

            return;
        }

        if ($user->isEffectiveAdmin()) {
            $this->queryHelper->buildAccessQueries(
                user: $this->user,
                baseBuilder: $builder,
                queryList: $queryList,
                super: $super,
            );

            return;
        }

        $targetLists = $this->getAccessEntityTypeLists($user, $accessTypeListsCache);
        $callerLists = $this->getAccessEntityTypeLists($this->user, $accessTypeListsCache);

        $targetTeam = $targetLists['team'];
        $targetOwn = $targetLists['own'];
        $callerTeam = $callerLists['team'];
        $callerOwn = $callerLists['own'];

        $targetRestricted = array_values(array_merge($targetTeam, $targetOwn));
        $callerRestricted = array_values(array_merge($callerTeam, $callerOwn));
        $allRestricted = array_values(array_unique(array_merge($targetRestricted, $callerRestricted)));

        // (all, all) bucket: entity types unrestricted for both target and caller
        // (plus relatedId IS NULL when !$super, or relatedId IS NULL AND parentType NOT IN allRestricted when $super).
        $allBuilder = clone $builder;

        $orWhere = [
            [
                'relatedId!=' => null,
                'relatedType!=' => $allRestricted,
            ],
        ];

        $orWhere[] = $super ?
            [
                'relatedId=' => null,
                'parentType!=' => $allRestricted,
            ] :
            ['relatedId=' => null];

        $allBuilder->where(['OR' => $orWhere]);

        $queryList[] = $allBuilder->build();

        // Remaining 8 (targetBucket, callerBucket) partitions: emit ONLY non-empty intersections
        // to avoid quadratic 3x3 UNION ALL expansion and contradictory SQL predicates.
        /** @var list<array{types: string[], targetMode: 'all'|'team'|'own', callerMode: 'all'|'team'|'own'}> $buckets */
        $buckets = [
            [
                'types' => array_values(array_diff($targetTeam, $callerRestricted)),
                'targetMode' => 'team',
                'callerMode' => 'all',
            ],
            [
                'types' => array_values(array_diff($targetOwn, $callerRestricted)),
                'targetMode' => 'own',
                'callerMode' => 'all',
            ],
            [
                'types' => array_values(array_diff($callerTeam, $targetRestricted)),
                'targetMode' => 'all',
                'callerMode' => 'team',
            ],
            [
                'types' => array_values(array_diff($callerOwn, $targetRestricted)),
                'targetMode' => 'all',
                'callerMode' => 'own',
            ],
            [
                'types' => array_values(array_intersect($targetTeam, $callerTeam)),
                'targetMode' => 'team',
                'callerMode' => 'team',
            ],
            [
                'types' => array_values(array_intersect($targetTeam, $callerOwn)),
                'targetMode' => 'team',
                'callerMode' => 'own',
            ],
            [
                'types' => array_values(array_intersect($targetOwn, $callerTeam)),
                'targetMode' => 'own',
                'callerMode' => 'team',
            ],
            [
                'types' => array_values(array_intersect($targetOwn, $callerOwn)),
                'targetMode' => 'own',
                'callerMode' => 'own',
            ],
        ];

        foreach ($buckets as $bucket) {
            if ($bucket['types'] === []) {
                continue;
            }

            $bucketBuilder = clone $builder;

            $bucketOrWhere = [
                ['relatedType=' => $bucket['types']],
            ];

            if ($super) {
                $bucketOrWhere[] = [
                    'relatedId=' => null,
                    'parentType=' => $bucket['types'],
                ];
            }

            $bucketBuilder->where(['OR' => $bucketOrWhere]);

            if ($bucket['targetMode'] === 'team') {
                $this->applyTeamAccessCondition($bucketBuilder, $user);
            } else if ($bucket['targetMode'] === 'own') {
                $this->applyOwnAccessCondition($bucketBuilder, $user);
            }

            if ($bucket['callerMode'] === 'team') {
                $this->applyTeamAccessCondition($bucketBuilder, $this->user);
            } else if ($bucket['callerMode'] === 'own') {
                $this->applyOwnAccessCondition($bucketBuilder, $this->user);
            }

            $queryList[] = $bucketBuilder->build();
        }
    }

    /**
     * @param array<string, array{team: string[], own: string[]}> $cache
     * @return array{team: string[], own: string[]}
     */
    private function getAccessEntityTypeLists(User $user, array &$cache): array
    {
        $key = $user->hasId() ? 'id:' . $user->getId() : 'obj:' . spl_object_id($user);

        if (!isset($cache[$key])) {
            $own = array_values(array_unique($this->helper->getOnlyOwnEntityTypeList($user)));
            $team = array_values(array_diff(
                array_values(array_unique($this->helper->getOnlyTeamEntityTypeList($user))),
                $own,
            ));

            $cache[$key] = [
                'team' => $team,
                'own' => $own,
            ];
        }

        return $cache[$key];
    }

    private function applyTeamAccessCondition(SelectBuilder $builder, User $user): void
    {
        $teamIdList = $user->getTeamIdList();

        if ($teamIdList === []) {
            $this->applyOwnAccessCondition($builder, $user);

            return;
        }

        $builder->where(
            OrGroup::create(
                Cond::in(
                    Expr::column(Attribute::ID),
                    SelectBuilder::create()
                        ->from('NoteTeam')
                        ->select('noteId')
                        ->where(['teamId' => $teamIdList])
                        ->build()
                ),
                Cond::in(
                    Expr::column(Attribute::ID),
                    SelectBuilder::create()
                        ->from('NoteUser')
                        ->select('noteId')
                        ->where(['userId' => $user->getId()])
                        ->build()
                ),
            )
        );
    }

    private function applyOwnAccessCondition(SelectBuilder $builder, User $user): void
    {
        $builder->where(
            Cond::in(
                Expr::column(Attribute::ID),
                SelectBuilder::create()
                    ->from('NoteUser')
                    ->select('noteId')
                    ->where(['userId' => $user->getId()])
                    ->build()
            )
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
        }

        $this->noteAccessControl->applyList($collection, $this->user);

        foreach ($collection as $e) {
            $this->noteHelper->prepare($e);
        }

        $this->massNotePreparator->prepare($collection);

        return RecordCollection::createNoCount($collection, $maxSize);
    }

    /**
     * @param callable(int, ?int, array<int, array<string, mixed>>): Select[] $queryListProvider
     * @return RecordCollection<Note>
     * @throws BadRequest
     */
    private function processQueryListWithAccessCheck(
        callable $queryListProvider,
        int $offset,
        ?int $maxSize,
    ): RecordCollection {
        if ($offset < 0) {
            $offset = 0;
        }

        if ($offset > self::ACCESS_CHECK_MAX_OFFSET) {
            throw new BadRequest("Offset is too large.");
        }

        $effectiveMaxSize = $maxSize !== null ? max(0, $maxSize) : null;
        $needed = $effectiveMaxSize !== null ? $offset + $effectiveMaxSize + 1 : null;
        $pageLimit = $effectiveMaxSize !== null ? $effectiveMaxSize + 1 : null;

        $currentBatchSize = min(
            max($needed ?? self::ACCESS_CHECK_UNBOUNDED_BATCH_SIZE, self::ACCESS_CHECK_MIN_BATCH_SIZE),
            self::ACCESS_CHECK_MAX_BATCH_SIZE,
        );

        $beforeNumber = null;
        $skipped = 0;
        /** @var array<string, bool> $parentAccessCache */
        $parentAccessCache = [];
        /** @var array<string, bool> $relatedAccessCache */
        $relatedAccessCache = [];
        /** @var array<string, bool> $parentScopeAccessCache */
        $parentScopeAccessCache = [];
        /** @var array<string, bool> $relatedScopeAccessCache */
        $relatedScopeAccessCache = [];
        /** @var array<string, bool> $hasRepositoryCache */
        $hasRepositoryCache = [];
        /** @var array<string, true> $seenNoteIds */
        $seenNoteIds = [];
        /** @var array<int, array<string, mixed>> $ignoreParentWhere */
        $ignoreParentWhere = [];
        /** @var Note[] $pageList */
        $pageList = [];

        for ($iteration = 0; $iteration < self::ACCESS_CHECK_ITERATION_LIMIT; $iteration++) {
            $batchSize = $currentBatchSize;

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

            $parentIdsByType = $this->collectBatchParentIds(
                $batch,
                $parentAccessCache,
                $seenNoteIds,
                $parentScopeAccessCache,
                $hasRepositoryCache,
            );
            $prefetchedParents = $this->prefetchEntitiesByType($parentIdsByType);

            $minNumber = null;
            $deniedInBatch = 0;
            /** @var array<int, array{note: Note, hasParent: bool}> $parentApprovedCandidates */
            $parentApprovedCandidates = [];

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

                if ($this->hasValue($parentType) !== $this->hasValue($parentId)) {
                    $deniedInBatch++;

                    continue;
                }

                if ($this->hasValue($parentType) && $this->hasValue($parentId)) {
                    $cacheKey = $parentType . "\0" . $parentId;

                    if (!array_key_exists($cacheKey, $parentAccessCache)) {
                        $parentAllowed = $this->checkParentAccess(
                            $parentType,
                            $parentId,
                            $parentScopeAccessCache,
                            $hasRepositoryCache,
                            $prefetchedParents,
                        );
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

                    if (!$parentAccessCache[$cacheKey]) {
                        $deniedInBatch++;

                        continue;
                    }

                    $parentApprovedCandidates[] = ['note' => $e, 'hasParent' => true];
                } else {
                    $parentApprovedCandidates[] = ['note' => $e, 'hasParent' => false];
                }
            }

            $relatedIdsByType = $this->collectBatchRelatedIds(
                $parentApprovedCandidates,
                $relatedAccessCache,
                $relatedScopeAccessCache,
                $hasRepositoryCache,
            );
            $prefetchedRelated = $this->prefetchEntitiesByType($relatedIdsByType);

            foreach ($parentApprovedCandidates as $candidate) {
                $e = $candidate['note'];

                if ($candidate['hasParent']) {
                    $allowed = $this->checkRelatedAccess(
                        $e,
                        $relatedAccessCache,
                        $relatedScopeAccessCache,
                        $hasRepositoryCache,
                        $prefetchedRelated,
                    );
                } else {
                    $allowed =
                        $this->checkRelatedAccess(
                            $e,
                            $relatedAccessCache,
                            $relatedScopeAccessCache,
                            $hasRepositoryCache,
                            $prefetchedRelated,
                        ) &&
                        $this->checkNoteEntityRead($e);
                }

                if (!$allowed) {
                    $deniedInBatch++;

                    continue;
                }

                if ($skipped < $offset) {
                    $skipped++;

                    continue;
                }

                $pageList[] = $e;

                if ($pageLimit !== null && count($pageList) >= $pageLimit) {
                    break 2;
                }
            }

            if ($batchCount < $batchSize || $minNumber === null) {
                break;
            }

            $beforeNumber = $minNumber;

            if ($deniedInBatch > 0) {
                $currentBatchSize = min($currentBatchSize * 2, self::ACCESS_CHECK_MAX_BATCH_SIZE);
            } elseif ($needed !== null) {
                $remaining = max(0, $needed - ($skipped + count($pageList)));
                $currentBatchSize = min(
                    max($remaining, self::ACCESS_CHECK_MIN_BATCH_SIZE),
                    self::ACCESS_CHECK_MAX_BATCH_SIZE,
                );
            }
        }

        foreach ($pageList as $e) {
            $this->loadNoteAdditionalFields($e);
        }

        $this->noteAccessControl->applyList($pageList, $this->user);

        foreach ($pageList as $e) {
            $this->noteHelper->prepare($e);
        }

        /** @var EntityCollection<Note> $collection */
        $collection = $this->entityManager
            ->getCollectionFactory()
            ->create(Note::ENTITY_TYPE, $pageList);

        $this->massNotePreparator->prepare($collection);

        return RecordCollection::createNoCount($collection, $effectiveMaxSize);
    }

    /**
     * @param iterable<Note> $batch
     * @param array<string, bool> $parentAccessCache
     * @param array<string, true> $seenNoteIds
     * @param array<string, bool> $parentScopeAccessCache
     * @param array<string, bool> $hasRepositoryCache
     * @return array<string, array<string, string>>
     */
    private function collectBatchParentIds(
        iterable $batch,
        array $parentAccessCache,
        array $seenNoteIds,
        array &$parentScopeAccessCache,
        array &$hasRepositoryCache,
    ): array {
        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];

        foreach ($batch as $e) {
            $noteId = $e->getId();

            if ($noteId !== '' && isset($seenNoteIds[$noteId])) {
                continue;
            }

            $parentType = $e->getParentType();
            $parentId = $e->getParentId();

            if ($this->hasValue($parentType) !== $this->hasValue($parentId)) {
                continue;
            }

            if (!$this->hasValue($parentType) || !$this->hasValue($parentId)) {
                continue;
            }

            $parentCacheKey = $parentType . "\0" . $parentId;

            if (array_key_exists($parentCacheKey, $parentAccessCache)) {
                continue;
            }

            if (
                $this->checkParentScopeAccess($parentType, $parentScopeAccessCache) &&
                $this->hasRepository($parentType, $hasRepositoryCache)
            ) {
                $idsByType[$parentType][$parentId] = $parentId;
            }
        }

        return $idsByType;
    }

    /**
     * @param array<int, array{note: Note, hasParent: bool}> $candidates
     * @param array<string, bool> $relatedAccessCache
     * @param array<string, bool> $relatedScopeAccessCache
     * @param array<string, bool> $hasRepositoryCache
     * @return array<string, array<string, string>>
     */
    private function collectBatchRelatedIds(
        array $candidates,
        array $relatedAccessCache,
        array &$relatedScopeAccessCache,
        array &$hasRepositoryCache,
    ): array {
        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];

        foreach ($candidates as $candidate) {
            $e = $candidate['note'];
            $relatedType = $e->getRelatedType();
            $relatedId = $e->getRelatedId();

            if ($this->hasValue($relatedType) !== $this->hasValue($relatedId)) {
                continue;
            }

            if (!$this->hasValue($relatedType) || !$this->hasValue($relatedId)) {
                continue;
            }

            $relatedCacheKey = $relatedType . "\0" . $relatedId;

            if (array_key_exists($relatedCacheKey, $relatedAccessCache)) {
                continue;
            }

            if (
                $this->checkRelatedScopeAccess($relatedType, $relatedScopeAccessCache) &&
                $this->hasRepository($relatedType, $hasRepositoryCache)
            ) {
                $idsByType[$relatedType][$relatedId] = $relatedId;
            }
        }

        return $idsByType;
    }

    /**
     * @param array<string, array<string, string>> $idsByType
     * @return array<string, array<string, ?Entity>>
     */
    private function prefetchEntitiesByType(array $idsByType): array
    {
        /** @var array<string, array<string, ?Entity>> $prefetched */
        $prefetched = [];

        foreach ($idsByType as $entityType => $idMap) {
            $ids = array_values($idMap);

            if ($ids === []) {
                continue;
            }

            try {
                $collection = $this->entityManager
                    ->getRDBRepository($entityType)
                    ->where(['id' => $ids])
                    ->find();
            } catch (RuntimeException) {
                continue;
            }

            /** @var array<string, ?Entity> $map */
            $map = [];

            foreach ($ids as $id) {
                $map[$id] = null;
            }

            foreach ($collection as $entity) {
                $entityId = $entity->getId();

                if ($entityId !== '') {
                    $map[$entityId] = $entity;
                }
            }

            $prefetched[$entityType] = $map;
        }

        return $prefetched;
    }

    /**
     * @param array<string, bool> $parentScopeAccessCache
     */
    private function checkParentScopeAccess(string $parentType, array &$parentScopeAccessCache): bool
    {
        if (array_key_exists($parentType, $parentScopeAccessCache)) {
            return $parentScopeAccessCache[$parentType];
        }

        try {
            $allowed =
                $this->acl->checkScope($parentType, Table::ACTION_READ) &&
                $this->acl->checkScope($parentType, Table::ACTION_STREAM);
        } catch (Acl\Exceptions\NotImplemented) {
            $allowed = false;
        }

        $parentScopeAccessCache[$parentType] = $allowed;

        return $allowed;
    }

    /**
     * @param array<string, bool> $relatedScopeAccessCache
     */
    private function checkRelatedScopeAccess(string $relatedType, array &$relatedScopeAccessCache): bool
    {
        if (array_key_exists($relatedType, $relatedScopeAccessCache)) {
            return $relatedScopeAccessCache[$relatedType];
        }

        try {
            $allowed = $this->acl->checkScope($relatedType, Table::ACTION_READ);
        } catch (Acl\Exceptions\NotImplemented) {
            $allowed = false;
        }

        $relatedScopeAccessCache[$relatedType] = $allowed;

        return $allowed;
    }

    /**
     * @param array<string, bool> $hasRepositoryCache
     */
    private function hasRepository(string $entityType, array &$hasRepositoryCache): bool
    {
        if (array_key_exists($entityType, $hasRepositoryCache)) {
            return $hasRepositoryCache[$entityType];
        }

        $has = $this->entityManager->hasRepository($entityType);
        $hasRepositoryCache[$entityType] = $has;

        return $has;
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

    /**
     * @param array<string, bool> $parentScopeAccessCache
     * @param array<string, bool> $hasRepositoryCache
     * @param array<string, array<string, ?Entity>> $prefetchedEntities
     */
    private function checkParentAccess(
        string $parentType,
        string $parentId,
        array &$parentScopeAccessCache,
        array &$hasRepositoryCache,
        array $prefetchedEntities,
    ): bool {
        if (!$this->checkParentScopeAccess($parentType, $parentScopeAccessCache)) {
            return false;
        }

        if (!$this->hasRepository($parentType, $hasRepositoryCache)) {
            return false;
        }

        if (
            isset($prefetchedEntities[$parentType]) &&
            array_key_exists($parentId, $prefetchedEntities[$parentType])
        ) {
            $parent = $prefetchedEntities[$parentType][$parentId];
        } else {
            $parent = $this->entityManager->getEntityById($parentType, $parentId);
        }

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
     * @param array<string, bool> $relatedScopeAccessCache
     * @param array<string, bool> $hasRepositoryCache
     * @param array<string, array<string, ?Entity>> $prefetchedEntities
     */
    private function checkRelatedAccess(
        Note $note,
        array &$relatedAccessCache,
        array &$relatedScopeAccessCache,
        array &$hasRepositoryCache,
        array $prefetchedEntities,
    ): bool {
        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();

        if ($this->hasValue($relatedType) !== $this->hasValue($relatedId)) {
            return false;
        }

        if (!$this->hasValue($relatedType) || !$this->hasValue($relatedId)) {
            return true;
        }

        $cacheKey = $relatedType . "\0" . $relatedId;

        if (array_key_exists($cacheKey, $relatedAccessCache)) {
            return $relatedAccessCache[$cacheKey];
        }

        if (!$this->checkRelatedScopeAccess($relatedType, $relatedScopeAccessCache)) {
            $relatedAccessCache[$cacheKey] = false;

            return false;
        }

        if (!$this->hasRepository($relatedType, $hasRepositoryCache)) {
            $relatedAccessCache[$cacheKey] = false;

            return false;
        }

        if (
            isset($prefetchedEntities[$relatedType]) &&
            array_key_exists($relatedId, $prefetchedEntities[$relatedType])
        ) {
            $related = $prefetchedEntities[$relatedType][$relatedId];
        } else {
            $related = $this->entityManager->getEntityById($relatedType, $relatedId);
        }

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

    /**
     * @phpstan-assert-if-true non-empty-string $value
     */
    private function hasValue(?string $value): bool
    {
        return $value !== null && $value !== '';
    }
}
