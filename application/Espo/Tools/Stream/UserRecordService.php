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
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Where\AndGroup;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\QueryHelper;

/**
 * @phpstan-type FindQueryContext array{
 *   activePortalIds: ?string[],
 *   notAllEntityTypes: ?string[],
 *   onlyTeamEntityTypes: ?string[],
 *   onlyOwnEntityTypes: ?string[],
 *   portalCanReadEmail: ?bool,
 * }
 */
class UserRecordService
{
    private const string FILTER_POSTS = 'posts';
    private const int ITERATION_LIMIT = 50;
    private const int FILTER_BATCH_MIN_SIZE = 20;
    private const int FILTER_BATCH_MAX_SIZE = 200;
    private const int FILTER_UNBOUNDED_BATCH_SIZE = 100;
    private const int MAX_DENIED_ENTITY_EXCLUSIONS = 200;

    /** @var array<string, array<string|int, mixed>> */
    private array $ignoreWhereClauseCache = [];

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private Acl $acl,
        private Metadata $metadata,
        private UserAclManagerProvider $userAclManagerProvider,
        private NoteAccessControl $noteAccessControl,
        private Helper $helper,
        private QueryHelper $queryHelper,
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
        $this->ignoreWhereClauseCache = [];

        try {
            $user = $this->resolveTargetUser($userId);

            $offset = max(0, $searchParams->getOffset() ?? 0);
            $maxSize = $searchParams->getMaxSize();
            $maxSize = $maxSize !== null ? max(0, $maxSize) : null;

            $baseBuilder = $this->queryHelper->buildBaseQueryBuilder($searchParams)
                ->select($this->queryHelper->getUserQuerySelect())
                ->leftJoin(Field::CREATED_BY)
                ->order('number', Order::DESC);

            $queryContext = $this->buildFindQueryContext($user, $searchParams);

            $needsNoteAclFilter = $user->getId() !== $this->user->getId() && !$this->acl->checkAdmin();

            if (!$needsNoteAclFilter) {
                if ($maxSize !== null) {
                    $baseBuilder->limit(0, $offset + $maxSize + 1);
                }

                $queryList = $this->buildFindQueryList($user, $baseBuilder, $searchParams, false, $queryContext);

                return $this->processQueryList($queryList, $offset, $maxSize);
            }

            $baseBuilder->where($this->getSubscriptionIgnoreWhereClause($this->user));
            $this->applyAllowedStreamParentTypePushdown($baseBuilder);

            return $this->processFilteredQueryList(
                $baseBuilder,
                fn (SelectBuilder $iterationBuilder): array =>
                    $this->buildFindQueryList($user, $iterationBuilder, $searchParams, true, $queryContext),
                $offset,
                $maxSize,
            );
        } finally {
            $this->ignoreWhereClauseCache = [];
        }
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
        $this->ignoreWhereClauseCache = [];

        try {
            $user = $this->resolveTargetUser($userId);

            $offset = max(0, $searchParams->getOffset() ?? 0);
            $maxSize = $searchParams->getMaxSize();
            $maxSize = $maxSize !== null ? max(0, $maxSize) : null;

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

            if ($user->getId() !== $this->user->getId()) {
                $allowedStreamParentTypes = $this->getAllowedStreamParentTypeList();

                $standaloneCondition = AndGroup::create(
                    Cond::equal(Expr::column('parentId'), null),
                    Cond::equal(Expr::column('type'), Note::TYPE_POST),
                    $this->buildRequesterStandaloneCondition(),
                );

                if ($allowedStreamParentTypes !== []) {
                    $baseBuilder->where(
                        OrGroup::create(
                            AndGroup::create(
                                Cond::notEqual(Expr::column('parentId'), null),
                                Cond::in(Expr::column('parentType'), $allowedStreamParentTypes),
                            ),
                            $standaloneCondition,
                        )
                    );
                } else {
                    $baseBuilder->where($standaloneCondition);
                }
            } else {
                $this->applyAllowedStreamParentTypePushdown($baseBuilder);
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
        } finally {
            $this->ignoreWhereClauseCache = [];
        }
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
     * @return FindQueryContext
     */
    private function buildFindQueryContext(User $user, SearchParams $searchParams): array
    {
        if ($user->isPortal()) {
            $aclManager = $this->getUserAclManager($user);

            return [
                'activePortalIds' => $this->queryHelper->getActivePortalIdList($user),
                'notAllEntityTypes' => $this->helper->getNotAllEntityTypeList($user),
                'onlyTeamEntityTypes' => null,
                'onlyOwnEntityTypes' => null,
                'portalCanReadEmail' =>
                    $aclManager !== null &&
                    $aclManager->tryCheck($user, Email::ENTITY_TYPE, Table::ACTION_READ),
            ];
        }

        $needsAccessLists = $searchParams->getPrimaryFilter() !== self::FILTER_POSTS;

        return [
            'activePortalIds' => null,
            'notAllEntityTypes' => null,
            'onlyTeamEntityTypes' => $needsAccessLists ?
                $this->helper->getOnlyTeamEntityTypeList($user) :
                null,
            'onlyOwnEntityTypes' => $needsAccessLists ?
                $this->helper->getOnlyOwnEntityTypeList($user) :
                null,
            'portalCanReadEmail' => null,
        ];
    }

    /**
     * @param FindQueryContext $queryContext
     * @return Select[]
     */
    private function buildFindQueryList(
        User $user,
        SelectBuilder $baseBuilder,
        SearchParams $searchParams,
        bool $applyRequesterStandalonePushdown = false,
        ?array $queryContext = null,
    ): array {
        $queryContext ??= $this->buildFindQueryContext($user, $searchParams);

        $queryList = [];

        $this->buildSubscriptionQueries($user, $baseBuilder, $queryList, $searchParams, $queryContext);
        $this->buildSubscriptionSuperQuery($user, $baseBuilder, $queryList, $searchParams, $queryContext);
        $this->buildPostedToUserQuery($user, $baseBuilder, $queryList, $applyRequesterStandalonePushdown);
        $this->buildPostedToPortalQuery(
            $user,
            $baseBuilder,
            $queryList,
            $applyRequesterStandalonePushdown,
            $queryContext,
        );
        $this->buildPostedToTeamsQuery($user, $baseBuilder, $queryList, $applyRequesterStandalonePushdown);
        $this->buildPostedByUserQuery($user, $baseBuilder, $queryList, $applyRequesterStandalonePushdown);
        $this->buildPostedToGlobalQuery($user, $baseBuilder, $queryList);

        return $queryList;
    }

    /**
     * @return array<string|int, mixed>
     */
    private function getSubscriptionIgnoreWhereClause(User $user): array
    {
        $cacheKey = $user->hasId() ? $user->getId() : spl_object_hash($user);

        if (array_key_exists($cacheKey, $this->ignoreWhereClauseCache)) {
            return $this->ignoreWhereClauseCache[$cacheKey];
        }

        $ignoreScopeList = $this->helper->getIgnoreScopeList($user, true);
        $ignoreRelatedScopeList = $this->helper->getIgnoreScopeList($user);

        if (empty($ignoreScopeList) && empty($ignoreRelatedScopeList)) {
            $this->ignoreWhereClauseCache[$cacheKey] = [];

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

        $this->ignoreWhereClauseCache[$cacheKey] = $whereClause;

        return $whereClause;
    }

    private function loadNoteAdditionalFields(Note $note): void
    {
        if (
            $note->getType() === Note::TYPE_POST ||
            $note->getType() === Note::TYPE_EMAIL_RECEIVED ||
            $note->getType() === Note::TYPE_EMAIL_SENT
        ) {
            $note->loadAttachments();
        }

        if ($note->getParentId() && $note->getParentType() && !$note->has('parentName')) {
            $note->loadParentNameField(Field::PARENT);
        }

        if ($note->getRelatedId() && $note->getRelatedType() && !$note->has('relatedName')) {
            $note->loadParentNameField('related');
        }

        if (
            $note->getType() === Note::TYPE_POST &&
            $note->getParentId() === null &&
            !$note->isGlobal()
        ) {
            $targetType = $note->getTargetType();

            if (
                (!$targetType || $targetType === Note::TARGET_USERS || $targetType === Note::TARGET_SELF) &&
                !$note->has('usersIds')
            ) {
                $note->loadLinkMultipleField('users');
            }

            if ($targetType !== Note::TARGET_USERS && $targetType !== Note::TARGET_SELF) {
                if ((!$targetType || $targetType === Note::TARGET_TEAMS) && !$note->has('teamsIds')) {
                    $note->loadLinkMultipleField(Field::TEAMS);
                } else if ($targetType === Note::TARGET_PORTALS && !$note->has('portalsIds')) {
                    $note->loadLinkMultipleField('portals');
                }
            }
        }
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
     * @param FindQueryContext $queryContext
     */
    private function buildSubscriptionQueriesPortal(
        User $user,
        SelectBuilder $builder,
        array &$queryList,
        array $queryContext,
    ): void {

        if (!$user->isPortal()) {
            return;
        }

        $builder->where([
            'isInternal' => false,
        ]);

        $notAllEntityTypes = $queryContext['notAllEntityTypes'] ?? $this->helper->getNotAllEntityTypeList($user);

        $orGroup = [
            [
                'relatedId' => null,
            ],
            [
                'relatedId!=' => null,
                'relatedType!=' => $notAllEntityTypes,
            ],
        ];

        $canReadEmail = $queryContext['portalCanReadEmail'];

        if ($canReadEmail === null) {
            $aclManager = $this->getUserAclManager($user);
            $canReadEmail = $aclManager !== null && $aclManager->tryCheck($user, Email::ENTITY_TYPE, Table::ACTION_READ);
        }

        if ($canReadEmail) {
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
     * @param FindQueryContext $queryContext
     */
    private function buildSubscriptionQueries(
        User $user,
        SelectBuilder $baseBuilder,
        array &$queryList,
        SearchParams $searchParams,
        array $queryContext,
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
            $this->buildSubscriptionQueriesPortal($user, $builder, $queryList, $queryContext);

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
            onlyTeamEntityTypeList: $queryContext['onlyTeamEntityTypes'],
            onlyOwnEntityTypeList: $queryContext['onlyOwnEntityTypes'],
        );
    }

    /**
     * @param SearchParams $searchParams
     * @param Select[] $queryList
     * @param FindQueryContext $queryContext
     */
    private function buildSubscriptionSuperQuery(
        User $user,
        SelectBuilder $baseBuilder,
        array &$queryList,
        SearchParams $searchParams,
        array $queryContext,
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
            onlyTeamEntityTypeList: $queryContext['onlyTeamEntityTypes'],
            onlyOwnEntityTypeList: $queryContext['onlyOwnEntityTypes'],
        );
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedToUserQuery(
        User $user,
        SelectBuilder $baseBuilder,
        array &$queryList,
        bool $applyRequesterPushdown = false,
    ): void {
        if (!$applyRequesterPushdown) {
            $queryList[] = $this->queryHelper->buildPostedToUserQuery($user, $baseBuilder);

            return;
        }

        $builder = (clone $baseBuilder)->where(
            OrGroup::create(
                Cond::equal(Expr::column('createdById'), $this->user->getId()),
                Cond::in(
                    Expr::column('id'),
                    SelectBuilder::create()
                        ->select('noteId')
                        ->from('NoteUser')
                        ->where(['userId' => $this->user->getId()])
                        ->build()
                ),
            )
        );

        $queryList[] = $this->queryHelper->buildPostedToUserQuery($user, $builder);
    }

    /**
     * @param Select[] $queryList
     * @param FindQueryContext $queryContext
     */
    private function buildPostedToPortalQuery(
        User $user,
        SelectBuilder $baseBuilder,
        array &$queryList,
        bool $applyRequesterPushdown = false,
        ?array $queryContext = null,
    ): void {
        $builder = $baseBuilder;

        if (
            $applyRequesterPushdown &&
            $this->acl->getPermissionLevel(Acl\Permission::PORTAL) !== Table::LEVEL_YES
        ) {
            $builder = (clone $baseBuilder)->where(['createdById' => $this->user->getId()]);
        }

        $query = $this->queryHelper->buildPostedToPortalQuery(
            $user,
            $builder,
            $queryContext['activePortalIds'] ?? null,
        );

        if (!$query) {
            return;
        }

        $queryList[] = $query;
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedToTeamsQuery(
        User $user,
        SelectBuilder $baseBuilder,
        array &$queryList,
        bool $applyRequesterPushdown = false,
    ): void {
        $builder = $baseBuilder;

        if ($applyRequesterPushdown) {
            $viewerTeamIds = $this->user->getTeamIdList();

            if ($viewerTeamIds !== []) {
                $builder = (clone $baseBuilder)->where(
                    OrGroup::create(
                        Cond::equal(Expr::column('createdById'), $this->user->getId()),
                        Cond::in(
                            Expr::column('id'),
                            SelectBuilder::create()
                                ->select('noteId')
                                ->from('NoteTeam')
                                ->where(['teamId' => $viewerTeamIds])
                                ->build()
                        ),
                    )
                );
            } else {
                $builder = (clone $baseBuilder)->where(['createdById' => $this->user->getId()]);
            }
        }

        $query = $this->queryHelper->buildPostedToTeamsQuery($user, $builder);

        if (!$query) {
            return;
        }

        $queryList[] = $query;
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedByUserQuery(
        User $user,
        SelectBuilder $baseBuilder,
        array &$queryList,
        bool $applyRequesterPushdown = false,
    ): void {
        if (!$applyRequesterPushdown) {
            $queryList[] = $this->queryHelper->buildPostedByUserQuery($user, $baseBuilder);

            return;
        }

        $builder = (clone $baseBuilder)->where($this->buildRequesterStandaloneCondition());

        $queryList[] = $this->queryHelper->buildPostedByUserQuery($user, $builder);
    }

    private function buildRequesterStandaloneCondition(): OrGroup
    {
        $orBuilder = OrGroup::createBuilder()
            ->add(Cond::equal(Expr::column('targetType'), Note::TARGET_ALL))
            ->add(
                AndGroup::create(
                    Cond::equal(Expr::column('targetType'), Note::TARGET_USERS),
                    Cond::in(
                        Expr::column('id'),
                        SelectBuilder::create()
                            ->select('noteId')
                            ->from('NoteUser')
                            ->where(['userId' => $this->user->getId()])
                            ->build()
                    ),
                )
            );

        if ($this->acl->getPermissionLevel(Acl\Permission::PORTAL) === Table::LEVEL_YES) {
            $orBuilder->add(Cond::equal(Expr::column('targetType'), Note::TARGET_PORTALS));
        }

        $viewerTeamIds = $this->user->getTeamIdList();

        if ($viewerTeamIds !== []) {
            $orBuilder->add(
                AndGroup::create(
                    Cond::equal(Expr::column('targetType'), Note::TARGET_TEAMS),
                    Cond::in(
                        Expr::column('id'),
                        SelectBuilder::create()
                            ->select('noteId')
                            ->from('NoteTeam')
                            ->where(['teamId' => $viewerTeamIds])
                            ->build()
                    ),
                )
            );
        }

        return $orBuilder->build();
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
        $maxSize = $maxSize !== null ? max(0, $maxSize) : null;
        $needed = $maxSize !== null ? $offset + $maxSize + 1 : null;
        $pageLimit = $maxSize !== null ? $maxSize + 1 : null;
        $batchSize = $needed !== null ?
            min(max($needed, self::FILTER_BATCH_MIN_SIZE), self::FILTER_BATCH_MAX_SIZE) :
            self::FILTER_UNBOUNDED_BATCH_SIZE;

        /** @var Note[] $list */
        $list = [];
        $matchedCount = 0;
        /** @var array<string, bool> $seenIds */
        $seenIds = [];
        /** @var array<string, bool> $parentAccessCache */
        $parentAccessCache = [];
        /** @var array<string, ?string> $parentNameCache */
        $parentNameCache = [];
        /** @var array<string, bool> $relatedAccessCache */
        $relatedAccessCache = [];
        /** @var array<string, ?string> $relatedNameCache */
        $relatedNameCache = [];
        /** @var array<string, array<string, true>> $deniedParentsByType */
        $deniedParentsByType = [];
        /** @var array<string, array<string, true>> $deniedRelatedByType */
        $deniedRelatedByType = [];
        $deniedParentCount = 0;
        $deniedRelatedCount = 0;

        $exhausted = false;
        $filledPage = false;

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
                $exhausted = true;

                break;
            }

            // Capture cursor before filtering.
            $lastNumber = end($subList)->getNumber();

            $prefetchedEntities = $this->prefetchEntitiesForBatch(
                $subList,
                $parentAccessCache,
                $relatedAccessCache,
            );

            foreach ($subList as $note) {
                $noteId = $note->getId();

                if (isset($seenIds[$noteId])) {
                    continue;
                }

                $seenIds[$noteId] = true;

                if ($this->checkNoteAccess(
                    $note,
                    $parentAccessCache,
                    $relatedAccessCache,
                    $parentNameCache,
                    $relatedNameCache,
                    $prefetchedEntities,
                    $deniedParentsByType,
                    $deniedRelatedByType,
                    $deniedParentCount,
                    $deniedRelatedCount,
                )) {
                    $matchedCount++;

                    if ($matchedCount > $offset) {
                        $list[] = $note;

                        if ($pageLimit !== null && count($list) >= $pageLimit) {
                            $filledPage = true;

                            break 2;
                        }
                    }
                }
            }

            if (count($subList) < $batchSize) {
                $exhausted = true;

                break;
            }

            $iterationBuilder = (clone $baseBuilder)
                ->where(['number<' => $lastNumber])
                ->limit(0, $batchSize);

            $this->applyDeniedEntityExclusions(
                $iterationBuilder,
                $deniedParentsByType,
                $deniedRelatedByType,
            );
        }

        /** @var Collection<Note> $collection */
        $collection = $this->entityManager
            ->getCollectionFactory()
            ->create(Note::ENTITY_TYPE, $list);

        $hitIterationLimit = !$exhausted && !$filledPage;
        $forceHasMore = $hitIterationLimit && $maxSize !== null && count($list) > 0 && count($list) <= $maxSize;

        return $this->finalizeCollection($collection, $maxSize, $forceHasMore);
    }

    /**
     * @param Collection<Note> $collection
     * @return RecordCollection<Note>
     */
    private function finalizeCollection(
        Collection $collection,
        ?int $maxSize,
        bool $forceHasMore = false,
    ): RecordCollection {
        foreach ($collection as $e) {
            $this->loadNoteAdditionalFields($e);
        }

        $this->noteAccessControl->applyCollection($collection, $this->user);

        $this->massNotePreparator->prepare($collection);

        if ($forceHasMore) {
            return RecordCollection::create($collection, RecordCollection::TOTAL_HAS_MORE);
        }

        return RecordCollection::createNoCount($collection, $maxSize);
    }

    private function applyAllowedStreamParentTypePushdown(SelectBuilder $builder): void
    {
        $allowedStreamParentTypes = $this->getAllowedStreamParentTypeList();

        if ($allowedStreamParentTypes !== []) {
            $builder->where(
                OrGroup::create(
                    Cond::equal(Expr::column('parentId'), null),
                    Cond::in(Expr::column('parentType'), $allowedStreamParentTypes),
                )
            );

            return;
        }

        $builder->where(Cond::equal(Expr::column('parentId'), null));
    }

    /**
     * @return string[]
     */
    private function getAllowedStreamParentTypeList(): array
    {
        $list = [];

        /** @var array<string, array<string, mixed>> $scopes */
        $scopes = $this->metadata->get('scopes') ?? [];

        foreach ($scopes as $scope => $item) {
            if (
                !($item['entity'] ?? false) ||
                !($item['stream'] ?? false) ||
                !$this->entityManager->hasRepository($scope)
            ) {
                continue;
            }

            if (
                !$this->acl->tryCheck($scope, Table::ACTION_READ) ||
                !$this->acl->tryCheck($scope, Table::ACTION_STREAM)
            ) {
                continue;
            }

            $list[] = $scope;
        }

        return $list;
    }

    /**
     * @param Note[] $subList
     * @param array<string, bool> $parentAccessCache
     * @param array<string, bool> $relatedAccessCache
     * @return array<string, array<string, Entity>>
     */
    private function prefetchEntitiesForBatch(
        array $subList,
        array $parentAccessCache,
        array $relatedAccessCache,
    ): array {
        /** @var array<string, array<string, true>> $idsByType */
        $idsByType = [];

        /** @var array<string, bool> $relatedScopeDeniedCache */
        $relatedScopeDeniedCache = [];
        /** @var array<string, bool> $parentScopeDeniedCache */
        $parentScopeDeniedCache = [];

        foreach ($subList as $note) {
            if ($this->user->isPortal() && $note->isInternal()) {
                continue;
            }

            $relatedType = $note->getRelatedType();
            $relatedId = $note->getRelatedId();
            $parentType = $note->getParentType();
            $parentId = $note->getParentId();

            $hasRelatedType = $relatedType !== null && $relatedType !== '';
            $hasRelatedId = $relatedId !== null && $relatedId !== '';
            $hasParentType = $parentType !== null && $parentType !== '';
            $hasParentId = $parentId !== null && $parentId !== '';

            // Half-broken foreign keys fail closed in checkNoteAccess(); skip prefetching entirely
            // and never send empty string IDs into `WHERE id IN (...)`.
            if ($hasRelatedType !== $hasRelatedId || $hasParentType !== $hasParentId) {
                continue;
            }

            $relatedKnownDenied = false;

            if ($relatedType !== null && $relatedType !== '' && $relatedId !== null && $relatedId !== '') {
                $relatedKey = $relatedType . ':' . $relatedId;

                if (array_key_exists($relatedKey, $relatedAccessCache)) {
                    $relatedKnownDenied = !$relatedAccessCache[$relatedKey];
                } else {
                    if (!array_key_exists($relatedType, $relatedScopeDeniedCache)) {
                        $relatedScopeDeniedCache[$relatedType] =
                            !$this->entityManager->hasRepository($relatedType) ||
                            !$this->acl->tryCheck($relatedType, Table::ACTION_READ);
                    }

                    $relatedKnownDenied = $relatedScopeDeniedCache[$relatedType];
                }
            }

            $parentKnownDenied = false;

            if ($parentType !== null && $parentType !== '' && $parentId !== null && $parentId !== '') {
                $parentKey = $parentType . ':' . $parentId;

                if (array_key_exists($parentKey, $parentAccessCache)) {
                    $parentKnownDenied = !$parentAccessCache[$parentKey];
                } else {
                    if (!array_key_exists($parentType, $parentScopeDeniedCache)) {
                        $parentScopeDeniedCache[$parentType] =
                            !$this->metadata->get(['scopes', $parentType, 'stream']) ||
                            !$this->entityManager->hasRepository($parentType) ||
                            !$this->acl->tryCheck($parentType, Table::ACTION_READ) ||
                            !$this->acl->tryCheck($parentType, Table::ACTION_STREAM);
                    }

                    $parentKnownDenied = $parentScopeDeniedCache[$parentType];
                }
            }

            if ($relatedKnownDenied || $parentKnownDenied) {
                continue;
            }

            if (
                $relatedType !== null &&
                $relatedType !== '' &&
                $relatedId !== null &&
                $relatedId !== '' &&
                !array_key_exists($relatedType . ':' . $relatedId, $relatedAccessCache)
            ) {
                $idsByType[$relatedType][$relatedId] = true;
            }

            if (
                $parentType !== null &&
                $parentType !== '' &&
                $parentId !== null &&
                $parentId !== '' &&
                !array_key_exists($parentType . ':' . $parentId, $parentAccessCache)
            ) {
                $idsByType[$parentType][$parentId] = true;
            }
        }

        /** @var array<string, array<string, Entity>> $prefetched */
        $prefetched = [];

        foreach ($idsByType as $entityType => $idMap) {
            /** @var string[] $ids */
            $ids = array_map(strval(...), array_keys($idMap));
            $repository = $this->entityManager->getRepository($entityType);

            if ($repository instanceof RDBRepository) {
                $collection = $repository
                    ->where([Attribute::ID => $ids])
                    ->find();

                foreach ($collection as $entity) {
                    $prefetched[$entityType][$entity->getId()] = $entity;
                }

                continue;
            }

            foreach ($ids as $id) {
                $entity = $this->entityManager->getEntityById($entityType, $id);

                if ($entity !== null) {
                    $prefetched[$entityType][$id] = $entity;
                }
            }
        }

        return $prefetched;
    }

    /**
     * @param array<string, array<string, true>> $deniedParentsByType
     * @param array<string, array<string, true>> $deniedRelatedByType
     */
    private function applyDeniedEntityExclusions(
        SelectBuilder $builder,
        array $deniedParentsByType,
        array $deniedRelatedByType,
    ): void {
        foreach ($deniedParentsByType as $deniedType => $deniedIdMap) {
            if ($deniedIdMap === []) {
                continue;
            }

            $builder->where(
                OrGroup::create(
                    Cond::equal(Expr::column('parentType'), null),
                    Cond::equal(Expr::column('parentId'), null),
                    Cond::notEqual(Expr::column('parentType'), $deniedType),
                    Cond::notIn(Expr::column('parentId'), array_map(strval(...), array_keys($deniedIdMap))),
                )
            );
        }

        foreach ($deniedRelatedByType as $deniedType => $deniedIdMap) {
            if ($deniedIdMap === []) {
                continue;
            }

            $builder->where(
                OrGroup::create(
                    Cond::equal(Expr::column('relatedType'), null),
                    Cond::equal(Expr::column('relatedId'), null),
                    Cond::notEqual(Expr::column('relatedType'), $deniedType),
                    Cond::notIn(Expr::column('relatedId'), array_map(strval(...), array_keys($deniedIdMap))),
                )
            );
        }
    }

    /**
     * @param array<string, bool> $parentAccessCache
     * @param array<string, bool> $relatedAccessCache
     * @param array<string, ?string> $parentNameCache
     * @param array<string, ?string> $relatedNameCache
     * @param array<string, array<string, Entity>> $prefetchedEntities
     * @param array<string, array<string, true>> $deniedParentsByType
     * @param array<string, array<string, true>> $deniedRelatedByType
     */
    private function checkNoteAccess(
        Note $note,
        array &$parentAccessCache,
        array &$relatedAccessCache,
        array &$parentNameCache,
        array &$relatedNameCache,
        array $prefetchedEntities,
        array &$deniedParentsByType,
        array &$deniedRelatedByType,
        int &$deniedParentCount,
        int &$deniedRelatedCount,
    ): bool {
        if ($this->user->isPortal() && $note->isInternal()) {
            return false;
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();

        $hasParentType = $parentType !== null && $parentType !== '';
        $hasParentId = $parentId !== null && $parentId !== '';
        $hasRelatedType = $relatedType !== null && $relatedType !== '';
        $hasRelatedId = $relatedId !== null && $relatedId !== '';

        if ($hasRelatedType !== $hasRelatedId || $hasParentType !== $hasParentId) {
            return false;
        }

        // Fast-reject known-denied parents BEFORE inspecting uncached $related so skipped prefetches
        // can never poison $relatedAccessCache or $deniedRelatedByType.
        if ($parentType !== null && $parentType !== '' && $parentId !== null && $parentId !== '') {
            if (
                !$this->metadata->get(['scopes', $parentType, 'stream']) ||
                !$this->entityManager->hasRepository($parentType) ||
                !$this->acl->tryCheck($parentType, Table::ACTION_READ) ||
                !$this->acl->tryCheck($parentType, Table::ACTION_STREAM)
            ) {
                return false;
            }

            $parentKey = $parentType . ':' . $parentId;

            if (array_key_exists($parentKey, $parentAccessCache) && !$parentAccessCache[$parentKey]) {
                return false;
            }
        }

        if ($relatedType !== null && $relatedType !== '' && $relatedId !== null && $relatedId !== '') {
            if (
                !$this->entityManager->hasRepository($relatedType) ||
                !$this->acl->tryCheck($relatedType, Table::ACTION_READ)
            ) {
                return false;
            }

            $relatedKey = $relatedType . ':' . $relatedId;

            if (!array_key_exists($relatedKey, $relatedAccessCache)) {
                $related = $prefetchedEntities[$relatedType][$relatedId] ?? null;

                $relatedAccessCache[$relatedKey] =
                    $related !== null &&
                    $this->acl->tryCheck($related, Table::ACTION_READ);

                if ($relatedAccessCache[$relatedKey] && $related !== null && $related->has(Field::NAME)) {
                    $relatedName = $related->get(Field::NAME);
                    $relatedNameCache[$relatedKey] = is_string($relatedName) ? $relatedName : null;
                }
            }

            if (!$relatedAccessCache[$relatedKey]) {
                if (
                    $deniedRelatedCount < self::MAX_DENIED_ENTITY_EXCLUSIONS &&
                    !isset($deniedRelatedByType[$relatedType][$relatedId])
                ) {
                    $deniedRelatedByType[$relatedType][$relatedId] = true;
                    $deniedRelatedCount++;
                }

                return false;
            }

            if (array_key_exists($relatedKey, $relatedNameCache)) {
                $note->set('relatedName', $relatedNameCache[$relatedKey]);
            }
        }

        if ($parentType !== null && $parentType !== '' && $parentId !== null && $parentId !== '') {
            if (
                !$this->metadata->get(['scopes', $parentType, 'stream']) ||
                !$this->entityManager->hasRepository($parentType)
            ) {
                return false;
            }

            $key = $parentType . ':' . $parentId;

            if (!array_key_exists($key, $parentAccessCache)) {
                $parent = $prefetchedEntities[$parentType][$parentId] ?? null;

                $parentAccessCache[$key] =
                    $parent !== null &&
                    $this->acl->tryCheck($parent, Table::ACTION_READ) &&
                    $this->acl->tryCheck($parent, Table::ACTION_STREAM);

                if ($parentAccessCache[$key] && $parent !== null && $parent->has(Field::NAME)) {
                    $parentName = $parent->get(Field::NAME);
                    $parentNameCache[$key] = is_string($parentName) ? $parentName : null;
                }
            }

            if (!$parentAccessCache[$key]) {
                if (
                    $deniedParentCount < self::MAX_DENIED_ENTITY_EXCLUSIONS &&
                    !isset($deniedParentsByType[$parentType][$parentId])
                ) {
                    $deniedParentsByType[$parentType][$parentId] = true;
                    $deniedParentCount++;
                }

                return false;
            }

            if (array_key_exists($key, $parentNameCache)) {
                $note->set('parentName', $parentNameCache[$key]);
            }

            return true;
        }

        return $this->acl->checkEntityRead($note);
    }
}
