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
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\AclManager;
use Espo\Core\Acl\Table;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\InjectableFactory;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select;
use Espo\ORM\EntityCollection;
use Espo\ORM\Query\SelectBuilder;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;

class UserRecordService implements InjectableFactoryAware
{
    private const string FILTER_POSTS = 'posts';
    private const int MIN_FILTER_BATCH_SIZE = 50;
    private const int SEEK_FILTER_BATCH_SIZE = 200;
    private const int MAX_DENIED_SCAN = 2000;
    private const int MAX_OFFSET_FALLBACK_BATCHES = 200;

    private ?InjectableFactory $injectableFactory = null;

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
        private ?NoteBatchLoader $noteBatchLoader = null,
    ) {}

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
    }

    private function getNoteBatchLoader(): ?NoteBatchLoader
    {
        if ($this->noteBatchLoader === null && $this->injectableFactory !== null) {
            $this->noteBatchLoader = $this->injectableFactory->create(NoteBatchLoader::class);
        }

        return $this->noteBatchLoader;
    }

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

        if (
            $userId !== $this->user->getId() &&
            $this->acl->getPermissionLevel(Acl\Permission::USER) === Table::LEVEL_NO
        ) {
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

        $offset = $searchParams->getOffset() ?? 0;
        $maxSize = $searchParams->getMaxSize();
        $isCrossUser = $user->getId() !== $this->user->getId();
        $needsCallerAclFilter = $isCrossUser && !$this->acl->checkAdmin();
        $needsEmailDataFilter = !$needsCallerAclFilter &&
            !($this->user->isEffectiveAdmin() && !$this->user->isPortal() && $this->acl->checkAdmin());

        $baseBuilder = $this->queryHelper->buildBaseQueryBuilder($searchParams)
            ->select($this->queryHelper->getUserQuerySelect())
            ->leftJoin(Field::CREATED_BY)
            ->order('number', Order::DESC);

        if ($needsCallerAclFilter) {
            $callerIgnoreWhere = $this->getSubscriptionIgnoreWhereClause($this->user);

            if ($callerIgnoreWhere !== []) {
                $baseBuilder->where($callerIgnoreWhere);
            }

            if ($this->user->isPortal()) {
                $baseBuilder->where(['isInternal' => false]);
            }
        } elseif (!$needsEmailDataFilter && $maxSize !== null) {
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

        return $this->processQueryList($queryList, $offset, $maxSize, $needsCallerAclFilter, $needsEmailDataFilter);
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
        if (
            $userId !== $this->user->getId() &&
            $this->acl->getPermissionLevel(Acl\Permission::USER) === Table::LEVEL_NO
        ) {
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

        $offset = $searchParams->getOffset() ?? 0;
        $maxSize = $searchParams->getMaxSize();
        $needsCallerAclFilter = !$this->acl->checkAdmin();

        $baseBuilder = $this->queryHelper->buildBaseQueryBuilder($searchParams)
            ->select($this->queryHelper->getUserQuerySelect())
            ->leftJoin(Field::CREATED_BY)
            ->order('number', Order::DESC);

        if ($needsCallerAclFilter) {
            $callerIgnoreWhere = $this->getSubscriptionIgnoreWhereClause($this->user);

            if ($callerIgnoreWhere !== []) {
                $baseBuilder->where($callerIgnoreWhere);
            }

            if ($this->user->isPortal()) {
                $baseBuilder->where(['isInternal' => false]);
            }
        } elseif ($maxSize !== null) {
            $baseBuilder->limit(0, $offset + $maxSize + 1);
        }

        $queryList = [
            (clone $baseBuilder)
                ->where(['createdById' => $user->getId()])
                ->build(),
        ];

        return $this->processQueryList($queryList, $offset, $maxSize, $needsCallerAclFilter);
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

        if (in_array(Email::ENTITY_TYPE, $ignoreRelatedScopeList, true)) {
            $whereClause[] = [
                'OR' => [
                    ['type' => null],
                    [
                        'type!=' => [
                            Note::TYPE_EMAIL_RECEIVED,
                            Note::TYPE_EMAIL_SENT,
                        ],
                    ],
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

        $notAllEntityTypeList = $this->helper->getNotAllEntityTypeList($user);

        $aclManager = $this->getUserAclManager($user);
        $canReadEmail = $aclManager !== null && $aclManager->check($user, Email::ENTITY_TYPE, Table::ACTION_READ);
        $isEmailRestricted = in_array(Email::ENTITY_TYPE, $notAllEntityTypeList, true);

        if ($notAllEntityTypeList !== []) {
            $orGroup = [
                [
                    'relatedId' => null,
                ],
                [
                    'relatedId!=' => null,
                    'relatedType!=' => $notAllEntityTypeList,
                ],
            ];

            if ($canReadEmail && $isEmailRestricted) {
                $readableEmailsQuery = $this->queryHelper->buildPortalReadableEmailSubquery($user);

                if ($readableEmailsQuery !== null) {
                    $orGroup[] = [
                        'relatedId!=' => null,
                        'relatedType' => Email::ENTITY_TYPE,
                        'relatedId=s' => $readableEmailsQuery,
                        'id=s' => SelectBuilder::create()
                            ->from('NoteUser')
                            ->select('noteId')
                            ->where([
                                'userId' => $user->getId(),
                                'deleted' => false,
                            ])
                            ->build(),
                    ];
                }
            }

            $builder->where([
                'OR' => $orGroup,
            ]);
        }

        if ($isEmailRestricted || !$canReadEmail) {
            $builder->where($this->queryHelper->buildRestrictedEmailNoteGuard());
        }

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
        ?int $maxSize,
        bool $needsCallerAclFilter = false,
        bool $needsEmailDataFilter = false,
    ): RecordCollection {
        if ($queryList === []) {
            return RecordCollection::createNoCount(new EntityCollection([], Note::ENTITY_TYPE), $maxSize);
        }

        if (!$needsCallerAclFilter && !$needsEmailDataFilter) {
            $collection = $this->executeUnionQuery($queryList, $offset, $maxSize !== null ? $maxSize + 1 : null);

            return $this->prepareRecordCollection(
                RecordCollection::createNoCount($collection, $maxSize)
            );
        }

        $canReadEmailScope = false;
        $canReadAllEmail = false;
        $hasValidEmailRepo = false;

        if ($needsEmailDataFilter) {
            try {
                $canReadEmailScope = $this->acl->checkScope(Email::ENTITY_TYPE, Table::ACTION_READ);
                $canReadAllEmail = $canReadEmailScope &&
                    $this->acl->getLevel(Email::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL;
            } catch (AclNotImplemented) {
                $canReadEmailScope = false;
                $canReadAllEmail = false;
            }

            $hasValidEmailRepo = $this->queryHelper->isValidRdbEntityType(Email::ENTITY_TYPE);
        }

        $targetReadable = $maxSize !== null ? $offset + $maxSize + 1 : null;
        $minBatch = ($offset > 0 || $maxSize === null)
            ? self::SEEK_FILTER_BATCH_SIZE
            : self::MIN_FILTER_BATCH_SIZE;
        $batchSize = $maxSize !== null ? max($maxSize + 1, $minBatch) : self::SEEK_FILTER_BATCH_SIZE;

        $cursorNumber = null;
        $fallbackOffset = 0;
        $fallbackBatches = 0;
        $seenReadable = 0;
        $deniedCount = 0;
        $stoppedByBudget = false;
        /** @var list<Note> $pageNotes */
        $pageNotes = [];
        $isPortalCaller = $this->user->isPortal();

        while (true) {
            if ($cursorNumber !== null) {
                $boundedQueries = array_map(
                    static fn (Select $q): Select => SelectBuilder::create()
                        ->clone($q)
                        ->where(['number<' => $cursorNumber])
                        ->limit(0, $batchSize)
                        ->build(),
                    $queryList
                );
                $batchCollection = $this->executeUnionQuery($boundedQueries, 0, $batchSize);
            } else {
                $branchLimit = $fallbackOffset + $batchSize;
                $boundedQueries = array_map(
                    static fn (Select $q): Select => SelectBuilder::create()
                        ->clone($q)
                        ->limit(0, $branchLimit)
                        ->build(),
                    $queryList
                );
                $batchCollection = $this->executeUnionQuery($boundedQueries, $fallbackOffset, $batchSize);
            }

            /** @var array<string, Entity> $batchEmailMap */
            $batchEmailMap = [];

            if ($needsEmailDataFilter && $canReadEmailScope && $hasValidEmailRepo) {
                $batchEmailIds = [];

                foreach ($batchCollection as $e) {
                    foreach ($this->extractNoteEmailIds($e) as $emId) {
                        $batchEmailIds[$emId] = true;
                    }
                }

                if ($batchEmailIds !== []) {
                    $emails = $this->entityManager
                        ->getRDBRepository(Email::ENTITY_TYPE)
                        ->where([Attribute::ID => array_map('strval', array_keys($batchEmailIds))])
                        ->find();

                    foreach ($emails as $email) {
                        $batchEmailMap[$email->getId()] = $email;
                    }
                }
            }

            $batchCount = 0;
            $batchLastNumber = null;

            foreach ($batchCollection as $e) {
                $batchCount++;
                $rawNumber = $e->get('number');

                if (is_int($rawNumber) || (is_string($rawNumber) && ctype_digit($rawNumber))) {
                    $num = (int) $rawNumber;

                    if ($batchLastNumber === null || $num < $batchLastNumber) {
                        $batchLastNumber = $num;
                    }
                }

                $isAllowed = $needsCallerAclFilter
                    ? (!($isPortalCaller && $e->isInternal()) && $this->acl->tryCheck($e, Table::ACTION_READ))
                    : $this->isAllowedForSameUserEmailDataFilter(
                        $e,
                        $isPortalCaller,
                        $canReadEmailScope,
                        $canReadAllEmail,
                        $hasValidEmailRepo,
                        $batchEmailMap
                    );

                if (!$isAllowed) {
                    $deniedCount++;

                    if ($deniedCount >= self::MAX_DENIED_SCAN) {
                        $stoppedByBudget = true;

                        break 2;
                    }

                    continue;
                }

                if ($seenReadable >= $offset) {
                    $pageNotes[] = $e;
                }

                $seenReadable++;

                if ($targetReadable !== null && $seenReadable >= $targetReadable) {
                    break 2;
                }
            }

            if ($batchCount < $batchSize) {
                break;
            }

            if ($batchLastNumber !== null) {
                if ($cursorNumber !== null && $batchLastNumber >= $cursorNumber) {
                    break;
                }

                $cursorNumber = $batchLastNumber;
            } else {
                $fallbackBatches++;

                if ($fallbackBatches >= self::MAX_OFFSET_FALLBACK_BATCHES) {
                    $stoppedByBudget = true;

                    break;
                }

                $fallbackOffset += $batchSize;
            }
        }

        /** @var EntityCollection<Note> $collection */
        $collection = new EntityCollection($pageNotes, Note::ENTITY_TYPE);

        $result = ($stoppedByBudget && count($collection) > 0)
            ? RecordCollection::create($collection, RecordCollection::TOTAL_HAS_MORE)
            : RecordCollection::createNoCount($collection, $maxSize);

        return $this->prepareRecordCollection($result);
    }

    /**
     * @param RecordCollection<Note> $result
     * @return RecordCollection<Note>
     */
    private function prepareRecordCollection(RecordCollection $result): RecordCollection
    {
        $resultCollection = $result->getCollection();
        $noteBatchLoader = $this->getNoteBatchLoader();

        if ($noteBatchLoader !== null) {
            $noteBatchLoader->loadAdditionalFields($resultCollection);
        } else {
            foreach ($resultCollection as $e) {
                $this->loadNoteAdditionalFields($e);
            }
        }

        foreach ($resultCollection as $e) {
            $this->noteAccessControl->apply($e, $this->user);
        }

        $this->noteHelper->prepareCollection($resultCollection, $this->acl);
        $this->massNotePreparator->prepare($resultCollection);

        return $result;
    }

    /**
     * @param Select[] $queryList
     * @return EntityCollection<Note>
     */
    private function executeUnionQuery(array $queryList, int $offset, ?int $limit): EntityCollection
    {
        $builder = $this->entityManager
            ->getQueryBuilder()
            ->union()
            ->all()
            ->order('number', Order::DESC);

        if ($limit !== null) {
            $builder->limit($offset, $limit);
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

        return $this->entityManager
            ->getCollectionFactory()
            ->createFromSthCollection($sthCollection);
    }

    /**
     * @return string[]
     */
    private function extractNoteEmailIds(Note $note): array
    {
        $ids = [];

        if ($note->getRelatedType() === Email::ENTITY_TYPE) {
            $relatedId = $note->getRelatedId();

            if (is_string($relatedId) && $relatedId !== '') {
                $ids[$relatedId] = true;
            }
        }

        $dataEmailId = $note->getData()->emailId ?? null;

        if (is_string($dataEmailId) && $dataEmailId !== '') {
            $ids[$dataEmailId] = true;
        }

        return array_map('strval', array_keys($ids));
    }

    /**
     * @param array<string, Entity> $batchEmailMap
     */
    private function isAllowedForSameUserEmailDataFilter(
        Note $note,
        bool $isPortalCaller,
        bool $canReadEmailScope,
        bool $canReadAllEmail,
        bool $hasValidEmailRepo,
        array $batchEmailMap,
    ): bool {
        if ($isPortalCaller && $note->isInternal()) {
            return false;
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $hasParentType = is_string($parentType) && $parentType !== '';
        $hasParentId = is_string($parentId) && $parentId !== '';

        if ($hasParentType !== $hasParentId) {
            return false;
        }

        $hasValidParent = $hasParentType && $hasParentId;

        $emailIds = $this->extractNoteEmailIds($note);
        $relatedType = $note->getRelatedType();
        $hasRelatedType = is_string($relatedType) && $relatedType !== '';
        $isExplicitEmailNote =
            in_array($note->getType(), [Note::TYPE_EMAIL_RECEIVED, Note::TYPE_EMAIL_SENT], true) ||
            $relatedType === Email::ENTITY_TYPE;

        if ($emailIds === []) {
            $allowIdlessExplicitEmail =
                $canReadAllEmail &&
                $this->user->isEffectiveAdmin() &&
                !$isPortalCaller &&
                $this->acl->checkAdmin();

            if ($isExplicitEmailNote && !$allowIdlessExplicitEmail) {
                return false;
            }

            if (
                $hasRelatedType &&
                $relatedType !== Email::ENTITY_TYPE &&
                !$hasValidParent
            ) {
                return $this->acl->tryCheck($note, Table::ACTION_READ);
            }

            return true;
        }

        if (!$canReadEmailScope || !$hasValidEmailRepo) {
            return false;
        }

        foreach ($emailIds as $emailId) {
            $email = $batchEmailMap[$emailId] ?? null;

            if (!$email instanceof Entity || !$this->acl->tryCheck($email, Table::ACTION_READ)) {
                return false;
            }
        }

        if (
            $hasRelatedType &&
            $relatedType !== Email::ENTITY_TYPE &&
            !$hasValidParent
        ) {
            return $this->acl->tryCheck($note, Table::ACTION_READ);
        }

        return true;
    }
}
