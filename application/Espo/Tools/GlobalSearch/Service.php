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

namespace Espo\Tools\GlobalSearch;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Collection;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\Core\Select\Text\FullTextSearch\DataComposerFactory as FullTextSearchDataComposerFactory;
use Espo\Core\Select\Text\FullTextSearch\DataComposer\Params as FullTextSearchDataComposerParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\Repository\RDBRepository;

class Service
{
    private const int DEFAULT_MAX_SIZE_LIMIT = 200;
    private const int MAX_OFFSET = 10000;

    public function __construct(
        private FullTextSearchDataComposerFactory $fullTextSearchDataComposerFactory,
        private SelectBuilderFactory $selectBuilderFactory,
        private EntityManager $entityManager,
        private Metadata $metadata,
        private Acl $acl,
        private Config $config,
        private Config\ApplicationConfig $applicationConfig,
        private ServiceContainer $serviceContainer,
    ) {}

    /**
     * @param string $filter A search query.
     * @param ?int $offset An offset.
     * @param ?int $maxSize A limit.
     * @return Collection<Entity>
     * @throws BadRequest
     * @throws Forbidden
     */
    public function find(string $filter, ?int $offset = 0, ?int $maxSize = null): Collection
    {
        $rawLimit = $this->config->get('recordListMaxSizeLimit');
        $maxSizeLimit = is_int($rawLimit) && $rawLimit > 0 ? $rawLimit : self::DEFAULT_MAX_SIZE_LIMIT;

        $offset ??= 0;
        $maxSize ??= min(max(1, $this->applicationConfig->getRecordsPerPage()), $maxSizeLimit);

        if ($offset < 0 || $maxSize < 0) {
            throw new BadRequest("Invalid offset or maxSize.");
        }

        if ($maxSize > $maxSizeLimit) {
            throw new Forbidden("Max size should not exceed {$maxSizeLimit}.");
        }

        if ($offset > self::MAX_OFFSET || $offset > PHP_INT_MAX - $maxSize - 1) {
            throw new BadRequest("Offset exceeds maximum allowed limit.");
        }

        if ($maxSize === 0 || trim($filter) === '') {
            return new Collection(new EntityCollection(), 0);
        }

        $rawEntityTypeList = $this->config->get('globalSearchEntityList');
        $entityTypeList = [];

        if (is_array($rawEntityTypeList)) {
            $seen = [];

            foreach ($rawEntityTypeList as $item) {
                if (!is_string($item) || $item === '' || isset($seen[$item])) {
                    continue;
                }

                $seen[$item] = true;
                $entityTypeList[] = $item;
            }
        }

        $hasFullTextSearch = false;

        $queryList = [];
        /** @var array<string, string[]> $hydrationSelectMap */
        $hydrationSelectMap = [];

        foreach ($entityTypeList as $i => $entityType) {
            $hydrationSelect = null;

            $query = $this->getEntityTypeQuery(
                entityType: $entityType,
                i: $i,
                filter: $filter,
                offset: $offset,
                maxSize: $maxSize,
                hasFullTextSearch: $hasFullTextSearch,
                hydrationSelect: $hydrationSelect,
            );

            if (!$query || $hydrationSelect === null) {
                continue;
            }

            $queryList[] = $query;
            $hydrationSelectMap[$entityType] = $hydrationSelect;
        }

        if (count($queryList) === 0) {
            return new Collection(new EntityCollection(), 0);
        }

        $builder = UnionBuilder::create()
            ->all()
            ->limit($offset, $maxSize + 1);

        foreach ($queryList as $query) {
            $builder->query($query);
        }

        if ($hasFullTextSearch) {
            $builder->order('relevance', Order::DESC);
        }

        $builder->order('order');
        $builder->order(Field::NAME);

        $unionQuery = $builder->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($unionQuery);

        /** @var list<array{string, string}> $orderedRows */
        $orderedRows = [];
        /** @var array<string, list<string>> $idsByEntityType */
        $idsByEntityType = [];
        /** @var array<string, bool> $seenRows */
        $seenRows = [];

        try {
            while ($row = $sth->fetch()) {
                $entityType = $row['entityType'] ?? null;
                $id = $row[Attribute::ID] ?? null;

                if (
                    !is_string($entityType) ||
                    !isset($hydrationSelectMap[$entityType]) ||
                    !is_string($id) ||
                    $id === ''
                ) {
                    continue;
                }

                $rowKey = $entityType . "\0" . $id;

                if (isset($seenRows[$rowKey])) {
                    continue;
                }

                $seenRows[$rowKey] = true;
                $orderedRows[] = [$entityType, $id];
                $idsByEntityType[$entityType][] = $id;
            }
        } finally {
            $sth->closeCursor();
        }

        /** @var array<string, array<string, Entity>> $entitiesByTypeAndId */
        $entitiesByTypeAndId = [];

        foreach ($idsByEntityType as $entityType => $idList) {
            $hydratedCollection = $this->entityManager
                ->getRDBRepository($entityType)
                ->select($hydrationSelectMap[$entityType])
                ->where([Attribute::ID => $idList])
                ->find();

            foreach ($hydratedCollection as $entity) {
                $entitiesByTypeAndId[$entityType][$entity->getId()] = $entity;
            }
        }

        $collection = new EntityCollection();
        $recordServices = [];

        foreach ($orderedRows as [$entityType, $id]) {
            $entity = $entitiesByTypeAndId[$entityType][$id] ?? null;

            if (!$entity) {
                continue;
            }

            $recordServices[$entityType] ??= $this->serviceContainer->get($entityType);
            $recordServices[$entityType]->prepareEntityForOutput($entity);

            $collection->append($entity);
        }

        return Collection::createNoCount($collection, $maxSize);
    }

    /**
     * @param ?string[] $hydrationSelect
     * @throws BadRequest
     */
    private function getEntityTypeQuery(
        string $entityType,
        int $i,
        string $filter,
        int $offset,
        int $maxSize,
        bool &$hasFullTextSearch,
        ?array &$hydrationSelect,
    ): ?Select {
        if (!$this->acl->tryCheck($entityType, Acl\Table::ACTION_READ)) {
            return null;
        }

        if (
            $this->metadata->get(['scopes', $entityType, 'disabled']) ||
            !$this->metadata->get(['scopes', $entityType, 'entity']) ||
            $this->metadata->get(['entityDefs', $entityType, 'skipRebuild']) ||
            !$this->entityManager->hasRepository($entityType) ||
            !$this->entityManager->getRepository($entityType) instanceof RDBRepository
        ) {
            return null;
        }

        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        if (!$entityDefs) {
            return null;
        }

        $selectBuilder = $this->selectBuilderFactory
            ->create()
            ->from($entityType)
            ->withStrictAccessControl()
            ->withTextFilter($filter);

        try {
            $query = $selectBuilder->build();
        } catch (Forbidden) {
            return null;
        }

        $forbiddenReadFieldList = $this->acl->getScopeForbiddenFieldList($entityType, Acl\Table::ACTION_READ);
        $canSelectName = $this->canSelectName($entityDefs, $forbiddenReadFieldList);

        $isPersonName =
            $canSelectName &&
            $entityDefs->tryGetField(Field::NAME)?->getType() === FieldType::PERSON_NAME &&
            $this->isAttributeSelectable($entityDefs, 'firstName') &&
            $this->isAttributeSelectable($entityDefs, 'lastName');

        $nameSelectItem = $canSelectName ? Field::NAME : [Attribute::ID, Field::NAME];

        $hasCustomNonPersonOrder =
            $canSelectName &&
            !$isPersonName &&
            (bool) $entityDefs->getAttribute(Field::NAME)->getParam('order');

        $orderAttribute = ($canSelectName && (!$query->isDistinct() || !$hasCustomNonPersonOrder))
            ? Field::NAME
            : Attribute::ID;

        $selectList = [
            Attribute::ID,
            $nameSelectItem,
            ['VALUE:' . $entityType, 'entityType'],
            [(string) $i, 'order'],
        ];

        if ($isPersonName) {
            $selectList[] = 'firstName';
            $selectList[] = 'lastName';
        } else {
            $selectList[] = ['VALUE:', 'firstName'];
            $selectList[] = ['VALUE:', 'lastName'];
        }

        $fullTextSearchDataComposer = $this->fullTextSearchDataComposerFactory->create($entityType);

        $fullTextSearchData = $fullTextSearchDataComposer->compose(
            $filter,
            FullTextSearchDataComposerParams::create()
        );

        $queryBuilder = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->clone($query)
            ->limit(0, $offset + $maxSize + 1)
            ->select($selectList)
            ->order([]);

        if ($fullTextSearchData) {
            $hasFullTextSearch = true;

            $expression = $fullTextSearchData->getExpression();

            $queryBuilder
                ->select($expression, 'relevance')
                ->order($expression, Order::DESC);
        } else {
            $queryBuilder->select(Expr::value(1.1), 'relevance');
        }

        $queryBuilder->order($orderAttribute);

        $hydrationSelect = [Attribute::ID];

        if ($canSelectName) {
            $hydrationSelect[] = Field::NAME;
        }

        $statusField = $this->getReadableStatusField($entityType, $entityDefs, $forbiddenReadFieldList);

        if ($statusField !== null) {
            $hydrationSelect[] = $statusField;
        }

        return $queryBuilder->build();
    }

    /**
     * @param string[] $forbiddenReadFieldList
     */
    private function canSelectName(EntityDefs $entityDefs, array $forbiddenReadFieldList): bool
    {
        if (
            !$entityDefs->hasField(Field::NAME) ||
            in_array(Field::NAME, $forbiddenReadFieldList, true)
        ) {
            return false;
        }

        return $this->isAttributeSelectable($entityDefs, Field::NAME);
    }

    /**
     * @param string[] $forbiddenReadFieldList
     */
    private function getReadableStatusField(
        string $entityType,
        EntityDefs $entityDefs,
        array $forbiddenReadFieldList,
    ): ?string {
        $statusField = $this->metadata->get(['scopes', $entityType, 'statusField']);

        if (
            !is_string($statusField) ||
            $statusField === '' ||
            in_array($statusField, $forbiddenReadFieldList, true) ||
            !$entityDefs->hasField($statusField) ||
            !$this->isAttributeSelectable($entityDefs, $statusField)
        ) {
            return null;
        }

        return $statusField;
    }

    private function isAttributeSelectable(EntityDefs $entityDefs, string $attribute): bool
    {
        if (!$entityDefs->hasAttribute($attribute)) {
            return false;
        }

        $attributeDefs = $entityDefs->getAttribute($attribute);

        if ($attributeDefs->getParam('noSelect')) {
            return false;
        }

        $source = $attributeDefs->getParam('source');

        if ($source !== null && $source !== 'db') {
            return false;
        }

        return !$attributeDefs->isNotStorable() || (bool) $attributeDefs->getParam('select');
    }
}
