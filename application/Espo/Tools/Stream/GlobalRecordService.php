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

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;

class GlobalRecordService implements InjectableFactoryAware
{
    public const string SCOPE_NAME = 'GlobalStream';
    private const int ITERATION_LIMIT = 50;
    private const int MIN_BATCH_SIZE = 50;

    private ?InjectableFactory $injectableFactory = null;

    public function __construct(
        private Acl $acl,
        private User $user,
        private Metadata $metadata,
        private EntityManager $entityManager,
        private QueryHelper $queryHelper,
        private NoteAccessControl $noteAccessControl,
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
     * @return RecordCollection<Note>
     * @throws Forbidden
     * @throws BadRequest
     */
    public function find(SearchParams $searchParams): RecordCollection
    {
        $this->preCheck($searchParams);

        $rawMaxSize = $searchParams->getMaxSize();

        if ($rawMaxSize !== null && $rawMaxSize <= 0) {
            /** @var Collection<Note> $emptyCollection */
            $emptyCollection = $this->entityManager->getCollectionFactory()->create(null, []);

            return RecordCollection::createNoCount($emptyCollection, 0);
        }

        $hasMaxSize = $rawMaxSize !== null;
        $maxSize = $rawMaxSize ?? 0;
        $fetchLimit = $hasMaxSize ? max($maxSize + 1, self::MIN_BATCH_SIZE) : self::MIN_BATCH_SIZE;
        $entityTypeList = $this->getEntityTypeList();
        $ignoreRelatedScopeList = $this->getIgnoreRelatedScopeList();

        $baseBuilder = $this->queryHelper->buildBaseQueryBuilder($searchParams)
            ->select($this->queryHelper->getUserQuerySelect())
            ->order('number', Order::DESC)
            ->limit(0, $fetchLimit);

        /** @var array{string, string}[] $ignoreList */
        $ignoreList = [];
        /** @var array{string, string}[] $allowList */
        $allowList = [];

        $list = [];
        $i = 0;
        $stoppedByBudget = false;
        $iterationBuilder = (clone $baseBuilder);

        while (true) {
            $queryList = [];

            $this->buildBelongToParentQuery(
                $iterationBuilder,
                $queryList,
                $entityTypeList,
                $ignoreList,
                $ignoreRelatedScopeList,
            );
            $this->buildPostedToUserQuery($iterationBuilder, $queryList);
            $this->buildPostedToPortalQuery($iterationBuilder, $queryList);
            $this->buildPostedToTeamsQuery($iterationBuilder, $queryList);
            $this->buildPostedByUserQuery($iterationBuilder, $queryList);
            $this->buildPostedToGlobalQuery($iterationBuilder, $queryList);

            $collection = $this->fetchCollection($queryList, $fetchLimit);

            /** @var Note[] $subList */
            $subList = iterator_to_array($collection);

            if ($subList === []) {
                break;
            }

            // Should be obtained before filtering.
            $lastNumber = end($subList)->getNumber();

            $list = array_merge(
                $list,
                $this->filter($subList, $ignoreList, $allowList),
            );

            if ($hasMaxSize && count($list) >= $maxSize + 1) {
                break;
            }

            if (count($subList) < $fetchLimit || $lastNumber === null) {
                break;
            }

            $i++;

            // @todo Introduce a config parameter 'globalStreamIterationLimits'.
            if ($i === self::ITERATION_LIMIT) {
                $stoppedByBudget = true;

                break;
            }

            $iterationBuilder = (clone $baseBuilder)->where(['number<' => $lastNumber]);
        }

        if ($hasMaxSize) {
            $list = array_slice($list, 0, $maxSize + 1);
        }

        /** @var Collection<Note> $collection */
        $collection = $this->entityManager->getCollectionFactory()->create(null, $list);

        $result = ($stoppedByBudget && $list !== [])
            ? RecordCollection::create($collection, RecordCollection::TOTAL_HAS_MORE)
            : RecordCollection::createNoCount($collection, $hasMaxSize ? $maxSize : null);
        $resultCollection = $result->getCollection();

        $noteBatchLoader = $this->getNoteBatchLoader();

        if ($noteBatchLoader !== null) {
            $noteBatchLoader->loadAdditionalFields($resultCollection);
        } else {
            foreach ($resultCollection as $note) {
                $note->loadAdditionalFields();
            }
        }

        foreach ($resultCollection as $note) {
            $this->noteAccessControl->apply($note, $this->user);
        }

        $this->noteHelper->prepareCollection($resultCollection, $this->acl);
        $this->massNotePreparator->prepare($resultCollection);

        return $result;
    }

    /**
     * @param Note[] $noteList
     * @param array{string, string}[] $ignoreList
     * @param array{string, string}[] $allowList
     * @return Note[]
     */
    private function filter(array $noteList, array &$ignoreList, array &$allowList): array
    {
        /** @var Note[] $outputList */
        $outputList = [];

        foreach ($noteList as $note) {
            if ($this->checkAgainstList($note, $ignoreList)) {
                continue;
            }

            if (!$this->checkAgainstList($note, $allowList)) {
                if (!$this->checkParentAccess($note)) {
                    $this->addToList($note, $ignoreList);

                    continue;
                }

                if ($note->getParentType() && $note->getParentId()) {
                    $this->addToList($note, $allowList);
                }
            }

            if (!$this->checkRelatedAccess($note)) {
                continue;
            }

            $outputList[] = $note;
        }

        return $outputList;
    }

    /**
     * @param array{string, string}[] $list
     */
    private function addToList(Note $note, array &$list): void
    {
        if (!$note->getParentType() || !$note->getParentId()) {
            return;
        }

        $list[] = [$note->getParentType(), $note->getParentId()];
    }

    /**
     * @param array{string, string}[] $list
     */
    private function checkAgainstList(Note $note, array $list): bool
    {
        if (!$note->getParentType() || !$note->getParentId()) {
            return false;
        }

        return
            array_filter($list, function ($it) use ($note) {
                return
                    $it[0] === $note->getParentType() &&
                    $it[1] === $note->getParentId();
            }) !== [];
    }

    private function checkParentAccess(Note $note): bool
    {
        $parentType = $note->getParentType();
        $parentId = $note->getParentId();

        if (!$parentType) {
            // Only proper records are fetched.
            return true;
        }

        if (!$parentId) {
            return false;
        }

        if (
            !$this->canReadScope($parentType) ||
            !$this->canStreamScope($parentType) ||
            !$this->isValidRdbEntityType($parentType)
        ) {
            return false;
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if (!$parent) {
            return false;
        }

        return $this->acl->tryCheck($parent, Acl\Table::ACTION_STREAM) &&
            $this->acl->tryCheck($parent, Acl\Table::ACTION_READ);
    }

    private function checkRelatedAccess(Note $note): bool
    {
        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();
        $rawEmailId = $note->getData()->emailId ?? null;
        $hasDataEmailId = is_string($rawEmailId) && $rawEmailId !== '';
        $isEmailNote =
            in_array($note->getType(), [Note::TYPE_EMAIL_RECEIVED, Note::TYPE_EMAIL_SENT], true) ||
            $relatedType === Email::ENTITY_TYPE ||
            $hasDataEmailId;

        if ($isEmailNote) {
            if (!$this->canReadScope(Email::ENTITY_TYPE)) {
                return false;
            }

            $emailIdList = [];

            if ($relatedType === Email::ENTITY_TYPE && $relatedId !== null && $relatedId !== '') {
                $emailIdList[] = $relatedId;
            }

            if ($hasDataEmailId && !in_array($rawEmailId, $emailIdList, true)) {
                $emailIdList[] = $rawEmailId;
            }

            if ($emailIdList === []) {
                if (!$this->canReadMissingRelatedScope(Email::ENTITY_TYPE)) {
                    return false;
                }
            } elseif (!$this->isValidRdbEntityType(Email::ENTITY_TYPE)) {
                if (!$this->isEffectiveCrmAdmin()) {
                    return false;
                }
            } else {
                foreach ($emailIdList as $emailId) {
                    $email = $this->entityManager->getEntityById(Email::ENTITY_TYPE, $emailId);

                    if (!$email) {
                        if (!$this->isEffectiveCrmAdmin()) {
                            return false;
                        }

                        continue;
                    }

                    if (!$this->acl->tryCheck($email, Acl\Table::ACTION_READ)) {
                        return false;
                    }
                }
            }
        }

        if ($relatedType === null || $relatedType === '') {
            return true;
        }

        if ($relatedType === Email::ENTITY_TYPE) {
            return true;
        }

        if (!$this->canReadScope($relatedType)) {
            return false;
        }

        if ($relatedType === User::ENTITY_TYPE) {
            $isEffectiveSuperAdmin =
                $this->user->isSuperAdmin() &&
                $this->user->isEffectiveAdmin() &&
                $this->acl->checkAdmin() &&
                $this->hasAllReadLevel(User::ENTITY_TYPE);

            if ($relatedId === null || $relatedId === '' || !$this->isValidRdbEntityType(User::ENTITY_TYPE)) {
                return $isEffectiveSuperAdmin;
            }

            $related = $this->entityManager->getEntityById(User::ENTITY_TYPE, $relatedId);

            if (!$related) {
                /** @var RDBRepository<User> $userRepo */
                $userRepo = $this->entityManager->getRepository(User::ENTITY_TYPE);
                $related = $userRepo
                    ->clone(
                        SelectBuilder::create()
                            ->from(User::ENTITY_TYPE)
                            ->where([Attribute::ID => $relatedId])
                            ->withDeleted()
                            ->build()
                    )
                    ->findOne();
            }

            if (!$related) {
                return $isEffectiveSuperAdmin;
            }

            return $this->acl->tryCheck($related, Acl\Table::ACTION_READ);
        }

        if ($relatedId === null || $relatedId === '') {
            return $this->canReadMissingRelatedScope($relatedType);
        }

        if (!$this->isValidRdbEntityType($relatedType)) {
            return $this->canReadMissingRelatedScope($relatedType);
        }

        $related = $this->entityManager->getEntityById($relatedType, $relatedId);

        if ($related) {
            return $this->acl->tryCheck($related, Acl\Table::ACTION_READ);
        }

        $repo = $this->entityManager->getRepository($relatedType);

        if ($repo instanceof RDBRepository) {
            $deletedRelated = $repo
                ->clone(
                    SelectBuilder::create()
                        ->from($relatedType)
                        ->where([Attribute::ID => $relatedId])
                        ->withDeleted()
                        ->build()
                )
                ->findOne();

            if ($deletedRelated) {
                return $this->acl->tryCheck($deletedRelated, Acl\Table::ACTION_READ);
            }
        }

        return $this->canReadMissingRelatedScope($relatedType);
    }

    private function isEffectiveCrmAdmin(): bool
    {
        return $this->user->isEffectiveAdmin() &&
            !$this->user->isPortal() &&
            $this->acl->checkAdmin();
    }

    private function hasMandatoryAccessControlFilter(string $entityType): bool
    {
        return !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'mandatory']));
    }

    private function canReadMissingRelatedScope(string $scope): bool
    {
        if ($this->isEffectiveCrmAdmin()) {
            return true;
        }

        if (!$this->hasAllReadLevel($scope)) {
            return false;
        }

        if ($this->hasMandatoryAccessControlFilter($scope)) {
            return false;
        }

        return true;
    }

    private function hasAllReadLevel(string $scope): bool
    {
        try {
            return $this->acl->getLevel($scope, Acl\Table::ACTION_READ) === Acl\Table::LEVEL_ALL;
        } catch (AclNotImplemented) {
            return false;
        }
    }

    private function isValidRdbEntityType(string $entityType): bool
    {
        if ($this->metadata->get(['scopes', $entityType, 'skipRebuild'])) {
            return false;
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            return false;
        }

        return $this->entityManager->getRepository($entityType) instanceof RDBRepository;
    }

    private function canReadScope(string $scope): bool
    {
        try {
            return $this->acl->checkScope($scope, Acl\Table::ACTION_READ);
        } catch (AclNotImplemented) {
            return false;
        }
    }

    private function canStreamScope(string $scope): bool
    {
        try {
            return $this->acl->checkScope($scope, Acl\Table::ACTION_STREAM);
        } catch (AclNotImplemented) {
            return false;
        }
    }

    /**
     * @return string[]
     */
    private function getIgnoreRelatedScopeList(): array
    {
        $ignoreList = [];

        /** @var array<string, array<string, mixed>> $scopes */
        $scopes = $this->metadata->get('scopes') ?? [];

        foreach ($scopes as $scope => $item) {
            if (empty($item['entity']) || empty($item['object'])) {
                continue;
            }

            if (!$this->canReadScope($scope)) {
                $ignoreList[] = $scope;
            }
        }

        return $ignoreList;
    }

    /**
     * @return string[]
     */
    private function getEntityTypeList(): array
    {
        $list = [];

        /** @var array<string, array<string, mixed>> $scopes */
        $scopes = $this->metadata->get('scopes');

        foreach ($scopes as $scope => $item) {
            if (
                !($item['entity'] ?? false) ||
                !($item['stream'] ?? false) ||
                !empty($item['skipRebuild'])
            ) {
                continue;
            }

            if (
                !$this->canReadScope($scope) ||
                !$this->canStreamScope($scope) ||
                !$this->isValidRdbEntityType($scope)
            ) {
                continue;
            }

            $list[] = $scope;
        }

        return $list;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function preCheck(SearchParams $searchParams): void
    {
        if (!$this->acl->checkScope(self::SCOPE_NAME)) {
            throw new Forbidden();
        }

        if ($searchParams->getOffset()) {
            throw new BadRequest("Offset is not supported.");
        }
    }

    /**
     * @param Select[] $queryList
     * @param int $limit
     * @return SthCollection<Note>
     */
    private function fetchCollection(array $queryList, int $limit): SthCollection
    {
        $unionBuilder = $this->entityManager
            ->getQueryBuilder()
            ->union()
            ->all()
            ->order('number', Order::DESC)
            ->limit(0, $limit);

        foreach ($queryList as $query) {
            $unionBuilder->query($query);
        }

        $unionQuery = $unionBuilder->build();

        $sql = $this->entityManager
            ->getQueryComposer()
            ->compose($unionQuery);

        /** @var SthCollection<Note> */
        return $this->entityManager
            ->getRDBRepositoryByClass(Note::class)
            ->findBySql($sql);
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedToUserQuery(SelectBuilder $baseBuilder, array &$queryList): void
    {
        $queryList[] = $this->queryHelper->buildPostedToUserQuery($this->user, $baseBuilder);
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedToPortalQuery(SelectBuilder $baseBuilder, array &$queryList): void
    {
        $query = $this->queryHelper->buildPostedToPortalQuery($this->user, $baseBuilder);

        if (!$query) {
            return;
        }

        $queryList[] = $query;
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedToTeamsQuery(SelectBuilder $baseBuilder, array &$queryList): void
    {
        $query = $this->queryHelper->buildPostedToTeamsQuery($this->user, $baseBuilder);

        if (!$query) {
            return;
        }

        $queryList[] = $query;
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedByUserQuery(SelectBuilder $baseBuilder, array &$queryList): void
    {
        $queryList[] = $this->queryHelper->buildPostedByUserQuery($this->user, $baseBuilder);
    }

    /**
     * @param Select[] $queryList
     */
    private function buildPostedToGlobalQuery(SelectBuilder $baseBuilder, array &$queryList): void
    {
        $query = $this->queryHelper->buildPostedToGlobalQuery($this->user, $baseBuilder);

        if (!$query) {
            return;
        }

        $queryList[] = $query;
    }

    /**
     * @param Select[] $queryList
     * @param string[] $entityTypeList
     * @param array{string, string}[] $ignoreList
     * @param string[] $ignoreRelatedScopeList
     */
    private function buildBelongToParentQuery(
        SelectBuilder $builder,
        array &$queryList,
        array $entityTypeList,
        array $ignoreList,
        array $ignoreRelatedScopeList = [],
    ): void {
        if ($entityTypeList === []) {
            return;
        }

        $ignoreWhere = [];

        foreach ($ignoreList as $it) {
            $ignoreWhere[] = [
                'OR' => [
                    'parentType!=' => $it[0],
                    'parentId!=' => $it[1]
                ]
            ];
        }

        $baseBuilder = (clone $builder)
            ->where(['parentType' => $entityTypeList])
            ->where($ignoreWhere);

        if ($ignoreRelatedScopeList !== []) {
            $baseBuilder->where([
                'OR' => [
                    'relatedType' => null,
                    'relatedType!=' => $ignoreRelatedScopeList,
                ],
            ]);
        }

        if (in_array(Email::ENTITY_TYPE, $ignoreRelatedScopeList, true)) {
            $baseBuilder->where([
                'OR' => [
                    ['type' => null],
                    [
                        'type!=' => [
                            Note::TYPE_EMAIL_RECEIVED,
                            Note::TYPE_EMAIL_SENT,
                        ],
                    ],
                ],
            ]);
        }

        $this->queryHelper->buildAccessQueries(
            user: $this->user,
            baseBuilder: $baseBuilder,
            queryList: $queryList,
        );
    }
}
