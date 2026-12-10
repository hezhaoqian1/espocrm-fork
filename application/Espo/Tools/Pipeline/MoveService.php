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

namespace Espo\Tools\Pipeline;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\UpdateBuilder;
use InvalidArgumentException;
use PDO;

class MoveService
{
    public const string TYPE_TOP = 'top';
    public const string TYPE_BOTTOM = 'bottom';
    public const string TYPE_UP = 'up';
    public const string TYPE_DOWN = 'down';

    public function __construct(
        private EntityManager $entityManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private CacheClearer $cacheClearer,
    ) {}

    /**
     * @param self::TYPE_TOP|self::TYPE_BOTTOM|self::TYPE_UP|self::TYPE_DOWN $type
     * @throws BadRequest
     * @throws Forbidden
     */
    public function move(
        Pipeline $entity,
        string $type,
        SearchParams $searchParams,
    ): void {

        if (
            !in_array($type, [
                self::TYPE_TOP,
                self::TYPE_BOTTOM,
                self::TYPE_UP,
                self::TYPE_DOWN,
            ], true)
        ) {
            throw new InvalidArgumentException("Unsupported move type '$type'.");
        }

        $baseQuery = $this->createSelectBuilder($searchParams, $entity)
            ->select([Attribute::ID])
            ->build();

        $entityId = $entity->getId();
        $entityType = $this->entityManager
            ->getRDBRepositoryByClass($entity::class)
            ->getEntityType();
        $rawTargetEntityType = $entity->get(Pipeline::FIELD_ENTITY_TYPE);
        $hasTargetEntityType = is_string($rawTargetEntityType) && $rawTargetEntityType !== '';
        $scopeKey = $hasTargetEntityType ? $rawTargetEntityType : null;
        $scopeEmptyPipelineEntityType = !$hasTargetEntityType;

        /** @var array{changed: bool, newOrder: ?int} $result */
        $result = $this->entityManager
            ->getTransactionManager()
            ->run(function () use (
                $entity,
                $entityId,
                $entityType,
                $scopeKey,
                $scopeEmptyPipelineEntityType,
                $type,
                $baseQuery
            ): array {
                $rows = $this->lockAndFetchRows(
                    $entity::class,
                    $entityType,
                    $scopeKey,
                    $scopeEmptyPipelineEntityType
                );

                $entityIndex = $this->findRowIndex($rows, $entityId);

                if ($entityIndex === null) {
                    return ['changed' => false, 'newOrder' => null];
                }

                $matchedIdMap = $this->fetchMatchedIdMap($baseQuery, $rows);

                if (!isset($matchedIdMap[$entityId])) {
                    return ['changed' => false, 'newOrder' => null];
                }

                $rows = $this->applyMove($rows, $entityIndex, $type, $matchedIdMap);

                $changed = $this->persistOrders($entityType, $rows);
                $newIndex = $this->findRowIndex($rows, $entityId);

                return [
                    'changed' => $changed,
                    'newOrder' => $newIndex !== null ? $newIndex + 1 : null,
                ];
            });

        if ($result['newOrder'] !== null) {
            $entity->set(Pipeline::FIELD_ORDER, $result['newOrder']);
            $entity->setFetched(Pipeline::FIELD_ORDER, $result['newOrder']);
        }

        if ($result['changed']) {
            $this->cacheClearer->clear();
        }
    }

    /**
     * @param class-string<Pipeline|PipelineStage> $className
     */
    public function reOrder(string $className, ?string $parentId = null): void
    {
        $entityType = $this->entityManager
            ->getRDBRepositoryByClass($className)
            ->getEntityType();
        $startOrder = is_a($className, PipelineStage::class, true) ? 0 : 1;

        $this->entityManager
            ->getTransactionManager()
            ->run(function () use ($className, $entityType, $parentId, $startOrder): void {
                $rows = $this->lockAndFetchRows($className, $entityType, $parentId);

                $this->persistOrders($entityType, $rows, $startOrder);
            });
    }

    /**
     * Locks matching rows in deterministic `ORDER BY id ASC FOR UPDATE` order and
     * returns the current-read `[id, order]` pairs sorted by `(order ASC NULLS LAST, id ASC)`.
     *
     * @param class-string<Pipeline|PipelineStage> $className
     * @return list<array{id: string, order: ?int}>
     */
    private function lockAndFetchRows(
        string $className,
        string $entityType,
        ?string $parentId = null,
        bool $scopeEmptyPipelineEntityType = false,
    ): array {
        $builder = SelectBuilder::create()
            ->from($entityType)
            ->select([Attribute::ID, Pipeline::FIELD_ORDER])
            ->order(Attribute::ID)
            ->forUpdate();

        if (is_a($className, PipelineStage::class, true)) {
            $builder->where([
                PipelineStage::ATTR_PIPELINE_ID => $parentId,
            ]);
        } else if ($parentId !== null) {
            $builder->where([
                Pipeline::FIELD_ENTITY_TYPE => $parentId,
            ]);
        } else if ($scopeEmptyPipelineEntityType) {
            $builder->where([
                'OR' => [
                    [Pipeline::FIELD_ENTITY_TYPE => null],
                    [Pipeline::FIELD_ENTITY_TYPE => ''],
                ],
            ]);
        }

        $sth = $this->entityManager
            ->getQueryExecutor()
            ->execute($builder->build());

        $rows = [];

        while (($row = $sth->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rawOrder = $row[Pipeline::FIELD_ORDER] ?? null;

            $rows[] = [
                'id' => (string) $row[Attribute::ID],
                'order' => $rawOrder === null ? null : (int) $rawOrder,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            if ($a['order'] === null && $b['order'] === null) {
                return strcmp($a['id'], $b['id']);
            }

            if ($a['order'] === null) {
                return 1;
            }

            if ($b['order'] === null) {
                return -1;
            }

            $cmp = $a['order'] <=> $b['order'];

            return $cmp !== 0 ? $cmp : strcmp($a['id'], $b['id']);
        });

        return $rows;
    }

    /**
     * @param list<array{id: string, order: ?int}> $rows
     * @return array<string, true>
     */
    private function fetchMatchedIdMap(Select $baseQuery, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $raw = $baseQuery->getRaw();

        if (
            $baseQuery->getWhere() === null &&
            $baseQuery->getJoins() === [] &&
            $baseQuery->getLeftJoins() === [] &&
            $baseQuery->getHaving() === null &&
            $baseQuery->getFromQuery() === null &&
            empty($raw['withRecursive']) &&
            empty($raw['customWhere']) &&
            empty($raw['customJoin']) &&
            empty($raw['customHaving']) &&
            empty($raw['withDeleted'])
        ) {
            $map = [];

            foreach ($rows as $row) {
                $map[$row['id']] = true;
            }

            return $map;
        }

        $canLock =
            $baseQuery->getJoins() === [] &&
            $baseQuery->getLeftJoins() === [] &&
            !$baseQuery->isDistinct() &&
            !$baseQuery->isForShare() &&
            $baseQuery->getGroup() === [] &&
            $baseQuery->getHaving() === null &&
            $baseQuery->getFromQuery() === null &&
            empty($raw['withRecursive']) &&
            empty($raw['customJoin']) &&
            empty($raw['customHaving']);

        $builder = SelectBuilder::create()->clone($baseQuery);
        $from = $baseQuery->getFrom();

        if ($from !== null && $baseQuery->getFromAlias() === null) {
            $builder->from($from, lcfirst($from));
        }

        if ($from !== null) {
            $builder->where([Attribute::ID => array_column($rows, 'id')]);
        }

        if ($canLock) {
            $composedSql = $this->entityManager
                ->getQueryComposer()
                ->compose($builder->build());

            if (
                preg_match('/\bJOIN\b/i', $composedSql) === 1 ||
                preg_match('/^\s*SELECT\s+DISTINCT\b/i', $composedSql) === 1
            ) {
                $canLock = false;
            }
        }

        if ($canLock) {
            $builder
                ->order([Attribute::ID])
                ->forUpdate();
        }

        $sth = $this->entityManager
            ->getQueryExecutor()
            ->execute($builder->build());

        $map = [];

        while (($row = $sth->fetch(PDO::FETCH_ASSOC)) !== false) {
            $map[(string) $row[Attribute::ID]] = true;
        }

        return $map;
    }

    /**
     * @param list<array{id: string, order: ?int}> $rows
     * @param self::TYPE_TOP|self::TYPE_BOTTOM|self::TYPE_UP|self::TYPE_DOWN $type
     * @param array<string, true> $matchedIdMap
     * @return list<array{id: string, order: ?int}>
     */
    private function applyMove(array $rows, int $entityIndex, string $type, array $matchedIdMap): array
    {
        $count = count($rows);

        if ($type === self::TYPE_UP) {
            for ($i = $entityIndex - 1; $i >= 0; $i--) {
                if (isset($matchedIdMap[$rows[$i]['id']])) {
                    [$rows[$i], $rows[$entityIndex]] = [$rows[$entityIndex], $rows[$i]];

                    break;
                }
            }

            return array_values($rows);
        }

        if ($type === self::TYPE_DOWN) {
            for ($i = $entityIndex + 1; $i < $count; $i++) {
                if (isset($matchedIdMap[$rows[$i]['id']])) {
                    [$rows[$i], $rows[$entityIndex]] = [$rows[$entityIndex], $rows[$i]];

                    break;
                }
            }

            return array_values($rows);
        }

        if ($type === self::TYPE_TOP) {
            for ($i = 0; $i < $entityIndex; $i++) {
                if (isset($matchedIdMap[$rows[$i]['id']])) {
                    $moved = array_splice($rows, $entityIndex, 1);
                    array_splice($rows, $i, 0, $moved);

                    break;
                }
            }

            return array_values($rows);
        }

        for ($i = $count - 1; $i > $entityIndex; $i--) {
            if (isset($matchedIdMap[$rows[$i]['id']])) {
                $moved = array_splice($rows, $entityIndex, 1);
                array_splice($rows, $i, 0, $moved);

                break;
            }
        }

        return array_values($rows);
    }

    /**
     * @param list<array{id: string, order: ?int}> $rows
     */
    private function persistOrders(string $entityType, array $rows, int $startOrder = 1): bool
    {
        $changed = false;

        foreach ($rows as $i => $row) {
            $newOrder = $i + $startOrder;

            if ($row['order'] === $newOrder) {
                continue;
            }

            $update = UpdateBuilder::create()
                ->in($entityType)
                ->set([Pipeline::FIELD_ORDER => $newOrder])
                ->where([
                    Attribute::ID => $row['id'],
                    Attribute::DELETED => false,
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($update);

            $changed = true;
        }

        return $changed;
    }

    /**
     * @param list<array{id: string, order: ?int}> $rows
     */
    private function findRowIndex(array $rows, string $id): ?int
    {
        foreach ($rows as $i => $row) {
            if ($row['id'] === $id) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function createSelectBuilder(
        SearchParams $searchParams,
        Pipeline $entity,
    ): SelectBuilder {

        /** @noinspection PhpRedundantOptionalArgumentInspection */
        return $this->selectBuilderFactory
            ->create()
            ->from($entity::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withStrictAccessControl()
            ->buildQueryBuilder()
            ->limit(null, null)
            ->order([]);
    }
}
