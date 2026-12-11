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
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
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
    private const int HYDRATION_CHUNK_SIZE = 500;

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
     */
    public function find(string $filter, ?int $offset = 0, ?int $maxSize = null): Collection
    {
        $entityTypeList = $this->config->get('globalSearchEntityList') ?? [];
        $offset ??= 0;
        $maxSize ??= $this->applicationConfig->getRecordsPerPage();

        $hasFullTextSearch = false;

        $queryList = [];

        foreach ($entityTypeList as $i => $entityType) {
            $query = $this->getEntityTypeQuery(
                entityType: $entityType,
                i: $i,
                filter: $filter,
                offset: $offset,
                maxSize: $maxSize,
                hasFullTextSearch: $hasFullTextSearch,
            );

            if (!$query) {
                continue;
            }

            $queryList[] = $query;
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

        /** @var array<int, array{string, string}> $orderedRows */
        $orderedRows = [];
        /** @var array<string, array<string, string>> $idsByEntityType */
        $idsByEntityType = [];
        /** @var array<string, array<string, int>> $occurrenceCountMap */
        $occurrenceCountMap = [];

        while ($row = $sth->fetch()) {
            $entityType = $row['entityType'] ?? null;

            if (!is_string($entityType)) {
                throw new RuntimeException();
            }

            $id = $row[Attribute::ID] ?? null;

            if (!is_string($id) && !is_int($id)) {
                continue;
            }

            $id = (string) $id;

            if ($id === '') {
                continue;
            }

            $orderedRows[] = [$entityType, $id];
            $idsByEntityType[$entityType][$id] = $id;
            $occurrenceCountMap[$entityType][$id] = ($occurrenceCountMap[$entityType][$id] ?? 0) + 1;
        }

        /** @var array<string, array<string, Entity>> $entityMap */
        $entityMap = [];
        /** @var array<string, array<string, array{values: array<string, mixed>, isPartiallyLoaded: bool}>> $duplicateSnapshotMap */
        $duplicateSnapshotMap = [];
        /** @var array<string, RecordService<Entity>> $recordServiceMap */
        $recordServiceMap = [];

        foreach ($idsByEntityType as $entityType => $idMap) {
            $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
            $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList($entityType);
            $forbiddenFieldList = $this->acl->getScopeForbiddenFieldList($entityType);

            $select = [
                Attribute::ID,
            ];

            if ($this->isNameAllowed($entityDefs, $forbiddenAttributeList, $forbiddenFieldList)) {
                $select[] = Field::NAME;
            }

            $statusField = $this->getStatusField($entityType);

            if (
                $statusField !== null &&
                $this->isStatusAllowed($statusField, $entityDefs, $forbiddenAttributeList, $forbiddenFieldList) &&
                !in_array($statusField, $select, true)
            ) {
                $select[] = $statusField;
            }

            $repository = $this->entityManager->getRDBRepository($entityType);
            $recordService = null;

            foreach (array_chunk(array_values($idMap), self::HYDRATION_CHUNK_SIZE) as $idChunk) {
                $fetchedCollection = $repository
                    ->select($select)
                    ->where([Attribute::ID => $idChunk])
                    ->find();

                if (count($fetchedCollection) === 0) {
                    continue;
                }

                if ($recordService === null) {
                    $recordService = $this->serviceContainer->get($entityType);
                    $recordServiceMap[$entityType] = $recordService;
                }

                foreach ($fetchedCollection as $entity) {
                    $id = $entity->getId();

                    if (($occurrenceCountMap[$entityType][$id] ?? 0) > 1) {
                        $duplicateSnapshotMap[$entityType][$id] = [
                            'values' => get_object_vars($entity->getValueMap()),
                            'isPartiallyLoaded' => $entity instanceof BaseEntity && $entity->isPartiallyLoaded(),
                        ];
                    }

                    $recordService->prepareEntityForOutput($entity);

                    $entityMap[$entityType][$id] = $entity;
                }
            }
        }

        $collection = new EntityCollection();
        /** @var array<string, array<string, true>> $usedMap */
        $usedMap = [];

        foreach ($orderedRows as [$entityType, $id]) {
            $entity = $entityMap[$entityType][$id] ?? null;

            if (!$entity) {
                continue;
            }

            if (isset($usedMap[$entityType][$id])) {
                $snapshot = $duplicateSnapshotMap[$entityType][$id];

                $copy = $this->entityManager->getNewEntity($entityType);
                $copy->reset();
                $copy->setMultiple($snapshot['values']);
                $copy->setAsFetched();

                if ($snapshot['isPartiallyLoaded'] && $copy instanceof BaseEntity) {
                    $copy->setAsPartiallyLoaded();
                }

                $recordServiceMap[$entityType]->prepareEntityForOutput($copy);

                $entity = $copy;
            } else {
                $usedMap[$entityType][$id] = true;
            }

            $collection->append($entity);
        }

        return Collection::createNoCount($collection, $maxSize);
    }

    private function getEntityTypeQuery(
        string $entityType,
        int $i,
        string $filter,
        int $offset,
        int $maxSize,
        bool &$hasFullTextSearch,
    ): ?Select {

        if (!$this->acl->checkScope($entityType, Acl\Table::ACTION_READ)) {
            return null;
        }

        if (!$this->metadata->get("scopes.$entityType")) {
            return null;
        }

        $selectBuilder = $this->selectBuilderFactory
            ->create()
            ->from($entityType)
            ->withStrictAccessControl()
            ->withTextFilter($filter);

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

        $fullTextFilter = mb_strpos($filter, 'ft:') === 0
            ? mb_substr($filter, 3)
            : $filter;

        $fullTextSearchDataComposer = $this->fullTextSearchDataComposerFactory->create($entityType);

        $fullTextSearchData = $fullTextSearchDataComposer->compose(
            $fullTextFilter,
            FullTextSearchDataComposerParams::create()
        );

        if (
            $fullTextSearchData &&
            !$this->isFullTextSearchAllowed($fullTextSearchData, $forbiddenAttributeList, $forbiddenFieldList)
        ) {
            $fullTextSearchData = null;
        }

        // Keep firstName/lastName in UNION branches so SELECT DISTINCT ... ORDER BY first_name, last_name
        // (emitted for personName entities under ACL/textFilter DISTINCT) stays valid on PostgreSQL 17
        // and MariaDB ONLY_FULL_GROUP_BY while maintaining equal UNION column counts across entity types.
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

        if (
            $statusField !== null &&
            $this->isStatusAllowed($statusField, $entityDefs, $forbiddenAttributeList, $forbiddenFieldList)
        ) {
            $selectList[] = [$statusField, 'status'];
        } else {
            $selectList[] = ['VALUE:', 'status'];
        }

        try {
            $query = $selectBuilder->build();
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException("", 0, $e);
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
            !$entityDefs->hasAttribute(Field::NAME) ||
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
            $entityDefs->hasAttribute($statusField) &&
            !in_array($statusField, $forbiddenAttributeList, true) &&
            !in_array($statusField, $forbiddenFieldList, true);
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
