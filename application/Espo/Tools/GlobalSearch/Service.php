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
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Collection;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\Core\Select\Text\FullTextSearch\Data as FullTextSearchData;
use Espo\Core\Select\Text\FullTextSearch\DataComposerFactory as FullTextSearchDataComposerFactory;
use Espo\Core\Select\Text\FullTextSearch\DataComposer\Params as FullTextSearchDataComposerParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Query\UnionBuilder;
use RuntimeException;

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
        $parsedLimit = is_int($rawLimit)
            ? $rawLimit
            : (
                is_string($rawLimit) && ctype_digit(trim($rawLimit))
                    ? filter_var(trim($rawLimit), FILTER_VALIDATE_INT)
                    : false
            );
        $maxSizeLimit = is_int($parsedLimit) && $parsedLimit > 0
            ? $parsedLimit
            : self::DEFAULT_MAX_SIZE_LIMIT;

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
        $rawRowCount = 0;

        try {
            while ($row = $sth->fetch()) {
                $rawRowCount++;

                $entityType = $row['entityType'] ?? null;
                $id = $row[Attribute::ID] ?? null;

                if (is_int($id)) {
                    $id = (string) $id;
                }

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

        $hasMore = $rawRowCount > $maxSize;

        /** @var array<string, array<string, Entity>> $entitiesByTypeAndId */
        $entitiesByTypeAndId = [];

        foreach ($idsByEntityType as $entityType => $idList) {
            $select = $hydrationSelectMap[$entityType];

            if (count($idList) === 1) {
                $entity = $this->entityManager
                    ->getRDBRepository($entityType)
                    ->select($select)
                    ->where([Attribute::ID => $idList[0]])
                    ->findOne();

                if ($entity) {
                    $entitiesByTypeAndId[$entityType][$idList[0]] = $entity;
                }

                continue;
            }

            $hydratedCollection = $this->entityManager
                ->getRDBRepository($entityType)
                ->select($select)
                ->where([Attribute::ID => $idList])
                ->find();

            foreach ($hydratedCollection as $entity) {
                $entitiesByTypeAndId[$entityType][$entity->getId()] = $entity;
            }
        }

        $collection = new EntityCollection();
        $recordServices = [];

        foreach ($orderedRows as [$entityType, $id]) {
            if (count($collection) >= $maxSize) {
                break;
            }

            $entity = $entitiesByTypeAndId[$entityType][$id] ?? null;

            if (!$entity || !$this->acl->checkEntityRead($entity)) {
                continue;
            }

            $recordServices[$entityType] ??= $this->serviceContainer->get($entityType);
            $recordServices[$entityType]->prepareEntityForOutput($entity);

            $collection->append($entity);
        }

        return new Collection(
            $collection,
            $hasMore ? Collection::TOTAL_HAS_MORE : Collection::TOTAL_HAS_NO_MORE
        );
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

        try {
            if (!$this->acl->checkScope($entityType, Acl\Table::ACTION_READ)) {
                return null;
            }
        } catch (NotImplemented) {
            return null;
        }

        $scopeDefs = $this->metadata->get("scopes.$entityType");

        if (
            !$scopeDefs ||
            (
                is_array($scopeDefs) &&
                (
                    !empty($scopeDefs['disabled']) ||
                    (array_key_exists('entity', $scopeDefs) && !$scopeDefs['entity'])
                )
            )
        ) {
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

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList($entityType);
        $forbiddenFieldList = $this->acl->getScopeForbiddenFieldList($entityType);

        $isNameAllowed = $this->isNameAllowed($entityDefs, $forbiddenAttributeList, $forbiddenFieldList);
        $nameSelect = $isNameAllowed ? Field::NAME : [Attribute::ID, Field::NAME];
        $nameOrderAttribute = $isNameAllowed ? Field::NAME : Attribute::ID;

        $selectList = [
            Attribute::ID,
            $nameSelect,
            ['VALUE:' . $entityType, 'entityType'],
            [(string) $i, 'order'],
        ];

        $forceFullText = false;
        $fullTextFilter = $filter;

        if (mb_strpos($filter, 'ft:') === 0) {
            $fullTextFilter = mb_substr($filter, 3);
            $forceFullText = true;
        }

        $fullTextSearchData = null;

        if ($forceFullText || !$this->toSkipFullText($fullTextFilter)) {
            $fullTextSearchDataComposer = $this->fullTextSearchDataComposerFactory->create($entityType);

            $fullTextSearchData = $fullTextSearchDataComposer->compose(
                $fullTextFilter,
                FullTextSearchDataComposerParams::create()
            );
        }

        if (
            $fullTextSearchData &&
            !$this->isFullTextSearchAllowed($fullTextSearchData, $forbiddenAttributeList, $forbiddenFieldList)
        ) {
            $fullTextSearchData = null;
        }

        $isPerson = $this->isPerson($entityDefs);
        $isPersonNameFieldAllowed =
            $isPerson &&
            !in_array(Field::NAME, $forbiddenFieldList, true) &&
            !in_array(Field::NAME, $forbiddenAttributeList, true);

        if (
            $isPersonNameFieldAllowed &&
            !in_array('firstName', $forbiddenAttributeList, true) &&
            !in_array('firstName', $forbiddenFieldList, true)
        ) {
            $selectList[] = 'firstName';
        } else {
            $selectList[] = ['VALUE:', 'firstName'];
        }

        if (
            $isPersonNameFieldAllowed &&
            !in_array('lastName', $forbiddenAttributeList, true) &&
            !in_array('lastName', $forbiddenFieldList, true)
        ) {
            $selectList[] = 'lastName';
        } else {
            $selectList[] = ['VALUE:', 'lastName'];
        }

        $statusField = $this->getStatusField($entityType);
        $isStatusAllowed =
            $statusField !== null &&
            $this->isStatusAllowed($statusField, $entityDefs, $forbiddenAttributeList, $forbiddenFieldList);

        if ($isStatusAllowed) {
            $selectList[] = [$statusField, 'status'];
        } else {
            $selectList[] = ['VALUE:', 'status'];
        }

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

        $queryBuilder->order($nameOrderAttribute);

        $hydrationSelect = [Attribute::ID];

        if ($isNameAllowed) {
            $hydrationSelect[] = Field::NAME;
        }

        if ($isStatusAllowed) {
            $hydrationSelect[] = $statusField;
        }

        return $queryBuilder->build();
    }

    /**
     * @param string[] $forbiddenAttributeList
     * @param string[] $forbiddenFieldList
     */
    private function isFullTextSearchAllowed(
        FullTextSearchData $data,
        array $forbiddenAttributeList,
        array $forbiddenFieldList,
    ): bool {
        if ($forbiddenAttributeList === [] && $forbiddenFieldList === []) {
            return true;
        }

        foreach ($data->getFieldList() as $field) {
            if (
                in_array($field, $forbiddenFieldList, true) ||
                in_array($field, $forbiddenAttributeList, true)
            ) {
                return false;
            }
        }

        foreach ($data->getColumnList() as $column) {
            if (
                in_array($column, $forbiddenAttributeList, true) ||
                in_array($column, $forbiddenFieldList, true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string[] $forbiddenAttributeList
     * @param string[] $forbiddenFieldList
     */
    private function isNameAllowed(
        EntityDefs $entityDefs,
        array $forbiddenAttributeList,
        array $forbiddenFieldList,
    ): bool {
        if (
            !$entityDefs->hasField(Field::NAME) ||
            !$this->isAttributeSqlSelectable($entityDefs, Field::NAME) ||
            in_array(Field::NAME, $forbiddenAttributeList, true) ||
            in_array(Field::NAME, $forbiddenFieldList, true)
        ) {
            return false;
        }

        if ($this->isPerson($entityDefs)) {
            $partList = ['firstName', 'lastName'];
            $format = $this->config->get('personNameFormat');

            if (
                $format === 'firstMiddleLast' ||
                $format === 'lastFirstMiddle'
            ) {
                $partList[] = 'middleName';
            }

            foreach ($partList as $part) {
                if (
                    in_array($part, $forbiddenAttributeList, true) ||
                    in_array($part, $forbiddenFieldList, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param string[] $forbiddenAttributeList
     * @param string[] $forbiddenFieldList
     */
    private function isStatusAllowed(
        string $statusField,
        EntityDefs $entityDefs,
        array $forbiddenAttributeList,
        array $forbiddenFieldList,
    ): bool {
        return
            $this->isAttributeSqlSelectable($entityDefs, $statusField) &&
            !in_array($statusField, $forbiddenAttributeList, true) &&
            !in_array($statusField, $forbiddenFieldList, true);
    }

    private function isAttributeSqlSelectable(EntityDefs $entityDefs, string $attribute): bool
    {
        if (!$entityDefs->hasAttribute($attribute)) {
            return false;
        }

        $attributeDefs = $entityDefs->getAttribute($attribute);

        if ($attributeDefs->getParam('noSelect')) {
            return false;
        }

        return !$attributeDefs->isNotStorable() ||
            $attributeDefs->getType() === AttributeType::FOREIGN ||
            $attributeDefs->getParam('select') !== null;
    }

    private function toSkipFullText(string $filter): bool
    {
        $min = $this->config->get('fullTextSearchMinLength');

        if (!is_int($min) || strlen($filter) >= $min) {
            return false;
        }

        return
            !str_contains($filter, '*') &&
            !str_contains($filter, '"') &&
            !str_contains($filter, '+') &&
            !str_contains($filter, '-');
    }

    private function isPerson(EntityDefs $entityDefs): bool
    {
        return $entityDefs->tryGetField(Field::NAME)?->getType() === FieldType::PERSON_NAME;
    }

    private function getStatusField(string $entityType): ?string
    {
        return $this->metadata->get("scopes.$entityType.statusField");
    }
}
