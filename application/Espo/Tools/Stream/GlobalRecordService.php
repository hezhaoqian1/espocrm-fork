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
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use RuntimeException;

class GlobalRecordService
{
    public const string SCOPE_NAME = 'GlobalStream';
    private const int ITERATION_LIMIT = 50;

    public function __construct(
        private Acl $acl,
        private User $user,
        private Metadata $metadata,
        private EntityManager $entityManager,
        private QueryHelper $queryHelper,
        private NoteAccessControl $noteAccessControl,
        private NoteHelper $noteHelper,
        private MassNotePreparator $massNotePreparator,
    ) {}

    /**
     * @return RecordCollection<Note>
     * @throws Forbidden
     * @throws BadRequest
     */
    public function find(SearchParams $searchParams): RecordCollection
    {
        $this->preCheck($searchParams);

        $maxSize = $searchParams->getMaxSize() ?? 0;
        $entityTypeList = $this->getEntityTypeList();
        $ignoreRelatedScopeList = $this->getIgnoreRelatedScopeList();

        $baseBuilder = $this->queryHelper->buildBaseQueryBuilder($searchParams)
            ->select($this->queryHelper->getUserQuerySelect())
            ->order('number', Order::DESC)
            ->limit(0, $maxSize + 1);

        /** @var array{string, string}[] $ignoreList */
        $ignoreList = [];
        /** @var array{string, string}[] $allowList */
        $allowList = [];
        /** @var array<string, bool> $parentScopeAccessCache */
        $parentScopeAccessCache = [];
        /** @var array<string, bool> $relatedAccessCache */
        $relatedAccessCache = [];
        /** @var array<string, bool> $relatedScopeAccessCache */
        $relatedScopeAccessCache = [];
        /** @var array<string, bool> $hasRepositoryCache */
        $hasRepositoryCache = [];

        $list = [];
        $i = 0;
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

            $collection = $this->fetchCollection($queryList, $maxSize);

            /** @var Note[] $subList */
            $subList = iterator_to_array($collection);

            if ($subList === []) {
                break;
            }

            // Should be obtained before filtering.
            $lastNumber = end($subList)->getNumber();

            $list = array_merge(
                $list,
                $this->filter(
                    $subList,
                    $ignoreList,
                    $allowList,
                    $ignoreRelatedScopeList,
                    $parentScopeAccessCache,
                    $relatedAccessCache,
                    $relatedScopeAccessCache,
                    $hasRepositoryCache,
                ),
            );

            if (count($list) >= $maxSize + 1) {
                break;
            }

            $i ++;

            // @todo Introduce a config parameter 'globalStreamIterationLimits'.
            if ($i === self::ITERATION_LIMIT) {
                break;
            }

            $iterationBuilder = (clone $baseBuilder)->where(['number<' => $lastNumber]);
        }

        $list = array_slice($list, 0, $maxSize + 1);

        /** @var Collection<Note> $collection */
        $collection = $this->entityManager->getCollectionFactory()->create(null, $list);

        foreach ($collection as $note) {
            $note->loadAdditionalFields();
            $this->noteAccessControl->apply($note, $this->user);
            $this->noteHelper->prepare($note);
        }

        $this->massNotePreparator->prepare($collection);

        return RecordCollection::createNoCount($collection, $maxSize);
    }

    /**
     * @param Note[] $noteList
     * @param array{string, string}[] $ignoreList
     * @param array{string, string}[] $allowList
     * @param string[] $ignoreRelatedScopeList
     * @param array<string, bool> $parentScopeAccessCache
     * @param array<string, bool> $relatedAccessCache
     * @param array<string, bool> $relatedScopeAccessCache
     * @param array<string, bool> $hasRepositoryCache
     * @return Note[]
     */
    private function filter(
        array $noteList,
        array &$ignoreList,
        array &$allowList,
        array $ignoreRelatedScopeList,
        array &$parentScopeAccessCache,
        array &$relatedAccessCache,
        array &$relatedScopeAccessCache,
        array &$hasRepositoryCache,
    ): array {
        $prefetchedParents = $this->prefetchParentEntities(
            $noteList,
            $ignoreList,
            $allowList,
            $parentScopeAccessCache,
            $hasRepositoryCache,
        );

        /** @var Note[] $parentAllowedList */
        $parentAllowedList = [];

        foreach ($noteList as $note) {
            if ($this->checkAgainstList($note, $ignoreList)) {
                continue;
            }

            if (!$this->checkAgainstList($note, $allowList)) {
                if (
                    !$this->checkAccess(
                        $note,
                        $parentScopeAccessCache,
                        $hasRepositoryCache,
                        $prefetchedParents,
                    )
                ) {
                    $this->addToList($note, $ignoreList);

                    continue;
                }

                if (
                    $this->hasValue($note->getParentType()) &&
                    $this->hasValue($note->getParentId())
                ) {
                    $this->addToList($note, $allowList);
                }
            }

            $parentAllowedList[] = $note;
        }

        $prefetchedRelated = !$this->user->isEffectiveAdmin() ?
            $this->prefetchRelatedEntities(
                $parentAllowedList,
                $ignoreRelatedScopeList,
                $relatedAccessCache,
                $relatedScopeAccessCache,
                $hasRepositoryCache,
            ) :
            [];

        /** @var Note[] $outputList */
        $outputList = [];

        foreach ($parentAllowedList as $note) {
            if (
                !$this->checkRelatedAccess(
                    $note,
                    $ignoreRelatedScopeList,
                    $relatedAccessCache,
                    $relatedScopeAccessCache,
                    $hasRepositoryCache,
                    $prefetchedRelated,
                )
            ) {
                continue;
            }

            $outputList[] = $note;
        }

        return $outputList;
    }

    /**
     * @param Note[] $noteList
     * @param array{string, string}[] $ignoreList
     * @param array{string, string}[] $allowList
     * @param array<string, bool> $parentScopeAccessCache
     * @param array<string, bool> $hasRepositoryCache
     * @return array<string, array<string, ?Entity>>
     */
    private function prefetchParentEntities(
        array $noteList,
        array $ignoreList,
        array $allowList,
        array &$parentScopeAccessCache,
        array &$hasRepositoryCache,
    ): array {
        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];

        foreach ($noteList as $note) {
            $parentType = $note->getParentType();
            $parentId = $note->getParentId();

            if ($this->hasValue($parentType) !== $this->hasValue($parentId)) {
                continue;
            }

            if (!$this->hasValue($parentType) || !$this->hasValue($parentId)) {
                continue;
            }

            if (
                $this->checkAgainstList($note, $ignoreList) ||
                $this->checkAgainstList($note, $allowList)
            ) {
                continue;
            }

            if (
                !$this->checkParentScopeAccess($parentType, $parentScopeAccessCache) ||
                !$this->hasRepository($parentType, $hasRepositoryCache)
            ) {
                continue;
            }

            $idsByType[$parentType][$parentId] = $parentId;
        }

        return $this->prefetchEntitiesByType($idsByType);
    }

    /**
     * @param Note[] $noteList
     * @param string[] $ignoreRelatedScopeList
     * @param array<string, bool> $relatedAccessCache
     * @param array<string, bool> $relatedScopeAccessCache
     * @param array<string, bool> $hasRepositoryCache
     * @return array<string, array<string, ?Entity>>
     */
    private function prefetchRelatedEntities(
        array $noteList,
        array $ignoreRelatedScopeList,
        array $relatedAccessCache,
        array &$relatedScopeAccessCache,
        array &$hasRepositoryCache,
    ): array {
        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];

        foreach ($noteList as $note) {
            $relatedType = $note->getRelatedType();
            $relatedId = $note->getRelatedId();

            if ($this->hasValue($relatedType) !== $this->hasValue($relatedId)) {
                continue;
            }

            if ($ignoreRelatedScopeList !== []) {
                if ($this->hasValue($relatedType) && in_array($relatedType, $ignoreRelatedScopeList, true)) {
                    continue;
                }

                if (
                    in_array(Email::ENTITY_TYPE, $ignoreRelatedScopeList, true) &&
                    in_array($note->getType(), [Note::TYPE_EMAIL_RECEIVED, Note::TYPE_EMAIL_SENT], true)
                ) {
                    continue;
                }
            }

            if (!$this->hasValue($relatedType) || !$this->hasValue($relatedId)) {
                continue;
            }

            $cacheKey = $relatedType . "\0" . $relatedId;

            if (array_key_exists($cacheKey, $relatedAccessCache)) {
                continue;
            }

            if (
                !$this->checkRelatedScopeAccess($relatedType, $relatedScopeAccessCache) ||
                !$this->hasRepository($relatedType, $hasRepositoryCache)
            ) {
                continue;
            }

            $idsByType[$relatedType][$relatedId] = $relatedId;
        }

        return $this->prefetchEntitiesByType($idsByType);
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
     * @param string[] $ignoreRelatedScopeList
     * @param array<string, bool> $relatedAccessCache
     * @param array<string, bool> $relatedScopeAccessCache
     * @param array<string, bool> $hasRepositoryCache
     * @param array<string, array<string, ?Entity>> $prefetchedEntities
     */
    private function checkRelatedAccess(
        Note $note,
        array $ignoreRelatedScopeList,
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

        if ($ignoreRelatedScopeList !== []) {
            if ($this->hasValue($relatedType) && in_array($relatedType, $ignoreRelatedScopeList, true)) {
                return false;
            }

            if (
                in_array(Email::ENTITY_TYPE, $ignoreRelatedScopeList, true) &&
                in_array($note->getType(), [Note::TYPE_EMAIL_RECEIVED, Note::TYPE_EMAIL_SENT], true)
            ) {
                return false;
            }
        }

        if (!$this->hasValue($relatedType) || !$this->hasValue($relatedId)) {
            return true;
        }

        if ($this->user->isEffectiveAdmin()) {
            return $this->hasRepository($relatedType, $hasRepositoryCache);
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
                $this->acl->checkScope($parentType, Acl\Table::ACTION_READ) &&
                $this->acl->checkScope($parentType, Acl\Table::ACTION_STREAM);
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
            $allowed = $this->acl->checkScope($relatedType, Acl\Table::ACTION_READ);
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

    /**
     * @param array{string, string}[] $list
     */
    private function addToList(Note $note, array &$list): void
    {
        $parentType = $note->getParentType();
        $parentId = $note->getParentId();

        if (!$this->hasValue($parentType) || !$this->hasValue($parentId)) {
            return;
        }

        $list[] = [$parentType, $parentId];
    }

    /**
     * @param array{string, string}[] $list
     */
    private function checkAgainstList(Note $note, array $list): bool
    {
        $parentType = $note->getParentType();
        $parentId = $note->getParentId();

        if (!$this->hasValue($parentType) || !$this->hasValue($parentId)) {
            return false;
        }

        foreach ($list as $it) {
            if ($it[0] === $parentType && $it[1] === $parentId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, bool> $parentScopeAccessCache
     * @param array<string, bool> $hasRepositoryCache
     * @param array<string, array<string, ?Entity>> $prefetchedParents
     */
    private function checkAccess(
        Note $note,
        array &$parentScopeAccessCache,
        array &$hasRepositoryCache,
        array $prefetchedParents,
    ): bool {
        $parentType = $note->getParentType();
        $parentId = $note->getParentId();

        if ($this->hasValue($parentType) !== $this->hasValue($parentId)) {
            return false;
        }

        if (!$this->hasValue($parentType) || !$this->hasValue($parentId)) {
            // Only proper records are fetched.
            return true;
        }

        if (!$this->checkParentScopeAccess($parentType, $parentScopeAccessCache)) {
            return false;
        }

        if (!$this->hasRepository($parentType, $hasRepositoryCache)) {
            return false;
        }

        if (
            isset($prefetchedParents[$parentType]) &&
            array_key_exists($parentId, $prefetchedParents[$parentType])
        ) {
            $parent = $prefetchedParents[$parentType][$parentId];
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
     * @phpstan-assert-if-true non-empty-string $value
     */
    private function hasValue(?string $value): bool
    {
        return $value !== null && $value !== '';
    }

    /**
     * @return string[]
     */
    private function getEntityTypeList(): array
    {
        $list = [];

        /** @var array<string, array<string, mixed>> $scopes */
        $scopes = $this->metadata->get('scopes') ?? [];

        foreach ($scopes as $scope => $item) {
            if (
                !($item['entity'] ?? false) ||
                !($item['stream'] ?? false)
            ) {
                continue;
            }

            try {
                $hasAccess =
                    $this->acl->checkScope($scope, Acl\Table::ACTION_READ) &&
                    $this->acl->checkScope($scope, Acl\Table::ACTION_STREAM);
            } catch (Acl\Exceptions\NotImplemented) {
                $hasAccess = false;
            }

            if (!$hasAccess) {
                continue;
            }

            $list[] = $scope;
        }

        return $list;
    }

    /**
     * @return string[]
     */
    private function getIgnoreRelatedScopeList(): array
    {
        $list = [];

        /** @var array<string, array<string, mixed>> $scopes */
        $scopes = $this->metadata->get('scopes') ?? [];

        foreach ($scopes as $scope => $item) {
            if (
                empty($item['entity']) ||
                empty($item['object'])
            ) {
                continue;
            }

            try {
                $hasAccess = $this->acl->checkScope($scope, Acl\Table::ACTION_READ);
            } catch (Acl\Exceptions\NotImplemented) {
                $hasAccess = false;
            }

            if (!$hasAccess) {
                $list[] = $scope;
            }
        }

        return $list;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function preCheck(SearchParams $searchParams): void
    {
        if ($this->user->isPortal()) {
            throw new Forbidden();
        }

        if (!$this->acl->checkScope(self::SCOPE_NAME)) {
            throw new Forbidden();
        }

        if ($searchParams->getOffset()) {
            throw new BadRequest("Offset is not supported.");
        }
    }

    /**
     * @param Select[] $queryList
     * @param int $maxSize
     * @return SthCollection<Note>
     */
    private function fetchCollection(array $queryList, int $maxSize): SthCollection
    {
        $unionBuilder = $this->entityManager
            ->getQueryBuilder()
            ->union()
            ->all()
            ->order('number', Order::DESC)
            ->limit(0, $maxSize + 1);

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
        array $ignoreRelatedScopeList,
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

            if (in_array(Email::ENTITY_TYPE, $ignoreRelatedScopeList, true)) {
                $baseBuilder->where([
                    'type!=' => [
                        Note::TYPE_EMAIL_RECEIVED,
                        Note::TYPE_EMAIL_SENT,
                    ],
                ]);
            }
        }

        $this->queryHelper->buildAccessQueries(
            user: $this->user,
            baseBuilder: $baseBuilder,
            queryList: $queryList,
        );
    }
}
