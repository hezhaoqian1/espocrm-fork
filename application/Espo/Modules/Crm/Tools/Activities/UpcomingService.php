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

namespace Espo\Modules\Crm\Tools\Activities;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\Bool\Filters\OnlyMy;
use Espo\Core\Select\Bool\Filters\Shared;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Modules\Crm\Classes\Select\Meeting\PrimaryFilters\Planned;
use Espo\Modules\Crm\Classes\Select\Task\PrimaryFilters\Actual;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Union;
use Espo\ORM\Repository\RDBRepository;
use Espo\Core\Acl\Table;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\ConverterFactory as WhereConverterFactory;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\ORM\Query\SelectBuilder;

use Exception;
use PDO;
use DateTime;
use RuntimeException;

class UpcomingService
{
    private const UPCOMING_ACTIVITIES_FUTURE_DAYS = 1;
    private const UPCOMING_ACTIVITIES_TASK_FUTURE_DAYS = 7;
    private const int BATCH_SIZE = 200;

    public function __construct(
        private WhereConverterFactory $whereConverterFactory,
        private SelectBuilderFactory $selectBuilderFactory,
        private Config $config,
        private Metadata $metadata,
        private Acl $acl,
        private EntityManager $entityManager,
        private ServiceContainer $serviceContainer,
        private Config\ApplicationConfig $applicationConfig,
    ) {}

    /**
     * Get upcoming activities.
     *
     * @return RecordCollection<Entity>
     * @throws Forbidden
     * @throws NotFound
     * @throws BadRequest
     */
    public function get(string $userId, Params $params): RecordCollection
    {
        /** @var ?User $user */
        $user = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$user) {
            throw new NotFound();
        }

        $this->accessCheck($user);

        $entityTypeList = $params->entityTypeList ?? $this->config->get('activitiesEntityList', []);

        $futureDays = $params->futureDays ??
            $this->config->get('activitiesUpcomingFutureDays', self::UPCOMING_ACTIVITIES_FUTURE_DAYS);

        $queryList = [];
        $timeZone = null;

        foreach ($entityTypeList as $entityType) {
            if (
                !$this->metadata->get(['scopes', $entityType, 'activity']) &&
                $entityType !== Task::ENTITY_TYPE
            ) {
                continue;
            }

            if (
                !$this->acl->checkScope($entityType, Table::ACTION_READ) ||
                !$this->metadata->get(['entityDefs', $entityType, 'fields', 'dateStart']) ||
                !$this->metadata->get(['entityDefs', $entityType, 'fields', 'dateEnd'])
            ) {
                continue;
            }

            $timeZone ??= $this->getUserTimeZone($user);

            $queryList[] = $this->getEntityTypeQuery(
                $entityType,
                $user,
                $futureDays,
                $params->includeShared,
                $timeZone
            );
        }

        if ($queryList === []) {
            return RecordCollection::create(new EntityCollection(), 0);
        }

        $builder = $this->entityManager
            ->getQueryBuilder()
            ->union();

        foreach ($queryList as $query) {
            $builder->query($query);
        }

        $unionCountQuery = $builder->build();

        $offset = $params->offset ?? 0;
        $maxSize = $params->maxSize ?? 0;

        if ($maxSize === 0) {
            $totalCount = $this->executeCountQuery($unionCountQuery);

            /** @var RecordCollection<Entity> */
            return RecordCollection::create(new EntityCollection(), $totalCount);
        }

        $unionQuery = $builder
            ->order('dateEndIsNull')
            ->order('order')
            ->order('dateStart')
            ->order('dateEnd')
            ->order('name')
            ->limit($offset, $maxSize)
            ->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($unionQuery);

        $rows = $sth->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if ($offset === 0 && $maxSize > 0 && count($rows) < $maxSize) {
            $totalCount = count($rows);
        } else {
            $totalCount = $this->executeCountQuery($unionCountQuery);
        }

        if ($rows === []) {
            /** @var RecordCollection<Entity> */
            return RecordCollection::create(new EntityCollection(), $totalCount);
        }

        $items = $this->hydrateEntities($rows);

        $this->loadParentNameFields(
            array_map(static fn (array $item): Entity => $item[1], $items)
        );

        $collection = new EntityCollection();

        /** @var array<string, RecordService<Entity>> $servicesByType */
        $servicesByType = [];

        foreach ($items as [$itemEntityType, $entity]) {
            $servicesByType[$itemEntityType] ??= $this->serviceContainer->get($itemEntityType);
            $servicesByType[$itemEntityType]->prepareEntityForOutput($entity);

            $collection->append($entity);
        }

        /** @var RecordCollection<Entity> */
        return RecordCollection::create($collection, $totalCount);
    }

    private function executeCountQuery(Union $unionCountQuery): int
    {
        $countQuery = $this->entityManager->getQueryBuilder()
            ->select()
            ->fromQuery($unionCountQuery, 'c')
            ->select('COUNT:(c.id)', 'count')
            ->build();

        $countSth = $this->entityManager->getQueryExecutor()->execute($countQuery);

        $row = $countSth->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return 0;
        }

        return (int) ($row['count'] ?? 0);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<array{string, Entity}>
     */
    private function hydrateEntities(array $rows): array
    {
        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];

        /** @var list<array{string, string, string}> $rowRefs */
        $rowRefs = [];

        foreach ($rows as $row) {
            /** @var string $itemEntityType */
            $itemEntityType = $row['entityType'];
            /** @var string|int $rawId */
            $rawId = $row['id'];
            $itemId = (string) $rawId;
            $key = "\0" . $itemId;

            $rowRefs[] = [$itemEntityType, $itemId, $key];
            $idsByType[$itemEntityType][$key] = $itemId;
        }

        /** @var array<string, array<string, Entity>> $hydratedByType */
        $hydratedByType = [];

        foreach ($idsByType as $itemEntityType => $idMap) {
            $repository = $this->entityManager->getRepository($itemEntityType);

            if (!$repository instanceof RDBRepository) {
                foreach ($idMap as $key => $itemId) {
                    $entity = $this->entityManager->getEntityById($itemEntityType, $itemId);

                    if ($entity) {
                        $hydratedByType[$itemEntityType][$key] = $entity;
                    }
                }

                continue;
            }

            foreach (array_chunk(array_values($idMap), self::BATCH_SIZE) as $chunk) {
                $fetched = $repository
                    ->where([Attribute::ID => $chunk])
                    ->sth()
                    ->find();

                foreach ($fetched as $entity) {
                    $hydratedByType[$itemEntityType]["\0" . $entity->getId()] = $entity;
                }
            }
        }

        /** @var list<array{string, Entity}> $items */
        $items = [];

        foreach ($rowRefs as [$itemEntityType, $itemId, $key]) {
            $entity = $hydratedByType[$itemEntityType][$key] ?? null;

            if (!$entity) {
                // @todo Revise.
                $entity = $this->entityManager->getNewEntity($itemEntityType);

                $entity->set('id', $itemId);
            }

            $items[] = [$itemEntityType, $entity];
        }

        return $items;
    }

    /**
     * @param Entity[] $entities
     */
    private function loadParentNameFields(array $entities): void
    {
        $idAttribute = Field::PARENT . 'Id';
        $typeAttribute = Field::PARENT . 'Type';
        $nameAttribute = Field::PARENT . 'Name';

        /** @var list<array{CoreEntity, string, string, bool}> $pending */
        $pending = [];

        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];

        /** @var array<string, bool> $hasRepositoryByType */
        $hasRepositoryByType = [];

        foreach ($entities as $entity) {
            if (
                !$entity instanceof CoreEntity ||
                !$entity->hasLinkParentField(Field::PARENT)
            ) {
                continue;
            }

            $parentId = $entity->get($idAttribute);
            $parentType = $entity->get($typeAttribute);

            $toSetFetched =
                !$entity->isNew() &&
                !$entity->isAttributeChanged($idAttribute) &&
                !$entity->isAttributeChanged($typeAttribute);

            if (!$parentId || !$parentType) {
                $entity->set($nameAttribute, null);

                if ($toSetFetched) {
                    $entity->setFetched($nameAttribute, null);
                }

                continue;
            }

            if (
                !is_string($parentType) ||
                (!is_string($parentId) && !is_int($parentId))
            ) {
                continue;
            }

            $hasRepositoryByType[$parentType] ??= $this->entityManager->hasRepository($parentType);

            if (!$hasRepositoryByType[$parentType]) {
                continue;
            }

            $parentIdStr = (string) $parentId;
            $parentKey = "\0" . $parentIdStr;

            $pending[] = [$entity, $parentType, $parentKey, $toSetFetched];
            $idsByType[$parentType][$parentKey] = $parentIdStr;
        }

        if ($pending === []) {
            return;
        }

        $defs = $this->entityManager->getDefs();

        /** @var array<string, array<string, mixed>> $nameMap */
        $nameMap = [];

        /** @var array<string, true> $fallbackParentTypes */
        $fallbackParentTypes = [];

        foreach ($idsByType as $parentType => $idMap) {
            if (!$defs->hasEntity($parentType)) {
                $fallbackParentTypes[$parentType] = true;

                continue;
            }

            $entityDefs = $defs->getEntity($parentType);

            if (
                !$entityDefs->hasAttribute(Attribute::ID) ||
                !$entityDefs->hasAttribute(Field::NAME)
            ) {
                $fallbackParentTypes[$parentType] = true;

                continue;
            }

            $repository = $this->entityManager->getRepository($parentType);

            if (!$repository instanceof RDBRepository) {
                $fallbackParentTypes[$parentType] = true;

                continue;
            }

            $nameAttr = $entityDefs->getAttribute(Field::NAME);

            $canSelectNameOnly =
                !$nameAttr->isNotStorable() ||
                $nameAttr->getType() === Entity::FOREIGN ||
                (bool) $nameAttr->getParam('select');

            foreach (array_chunk(array_values($idMap), self::BATCH_SIZE) as $chunk) {
                $queryBuilder = $canSelectNameOnly
                    ? $repository->select([Attribute::ID, Field::NAME])->where([Attribute::ID => $chunk])
                    : $repository->where([Attribute::ID => $chunk]);

                $collection = $queryBuilder
                    ->sth()
                    ->find();

                foreach ($collection as $foreignEntity) {
                    $nameMap[$parentType]["\0" . $foreignEntity->getId()] = $foreignEntity->get(Field::NAME);
                }
            }
        }

        foreach ($pending as [$entity, $parentType, $parentKey, $toSetFetched]) {
            if (isset($fallbackParentTypes[$parentType])) {
                $entity->loadParentNameField(Field::PARENT);

                continue;
            }

            $entityName = $nameMap[$parentType][$parentKey] ?? null;

            $entity->set($nameAttribute, $entityName);

            if ($toSetFetched) {
                $entity->setFetched($nameAttribute, $entityName);
            }
        }
    }

    /**
     * @throws Forbidden
     * @throws BadRequest
     */
    private function getEntityTypeQuery(
        string $entityType,
        User $user,
        int $futureDays,
        bool $includeShared,
        string $timeZone
    ): Select {
        try {
            $beforeString = (new DateTime())->modify('+' . $futureDays . ' days')
                ->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);
        } catch (Exception $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        $builder = $this->selectBuilderFactory
            ->create()
            ->from($entityType)
            ->forUser($user)
            ->withBoolFilter(OnlyMy::NAME)
            ->withStrictAccessControl();

        if ($includeShared && $this->metadata->get("scopes.$entityType.collaborators")) {
            $builder->withBoolFilter(Shared::NAME);
        }

        $orderField = 'dateStart';
        $primaryFilter = Planned::NAME;

        if ($entityType === Task::ENTITY_TYPE) {
            $orderField = 'dateEnd';
            $primaryFilter = Actual::NAME;
        }

        $builder->withPrimaryFilter($primaryFilter);

        $queryBuilder = $builder->buildQueryBuilder();

        $this->apply($entityType, $user, $queryBuilder, $beforeString, $timeZone);

        $queryBuilder->select([
            'id',
            'name',
            'dateStart',
            'dateEnd',
            ['"' . $entityType . '"', 'entityType'],
            ['IS_NULL:(dateEnd)', 'dateEndIsNull'],
            [$orderField, 'order'],
        ]);

        return $queryBuilder->build();
    }

    private function getUserTimeZone(User $user): string
    {
        $preferences = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $user->getId());

        if ($preferences) {
            $timeZone = $preferences->get('timeZone');

            if ($timeZone) {
                return $timeZone;
            }
        }

        return $this->applicationConfig->getTimeZone();
    }

    /**
     * @throws Forbidden
     */
    private function accessCheck(Entity $entity): void
    {
        if ($entity instanceof User) {
            if (!$this->acl->checkUserPermission($entity, Acl\Permission::USER_CALENDAR)) {
                throw new Forbidden();
            }

            return;
        }

        if (!$this->acl->check($entity, Table::ACTION_READ)) {
            throw new Forbidden();
        }
    }

    /**
     * @throws BadRequest
     */
    private function applyTask(
        User $user,
        SelectBuilder $queryBuilder,
        string $beforeString,
        string $timeZone
    ): void {

        $converter = $this->whereConverterFactory->create(Task::ENTITY_TYPE, $user);

        $upcomingTaskFutureDays = $this->config->get(
            'activitiesUpcomingTaskFutureDays',
            self::UPCOMING_ACTIVITIES_TASK_FUTURE_DAYS
        );

        $taskBeforeString = (new DateTime())
            ->modify('+' . $upcomingTaskFutureDays . ' days')
            ->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        $queryBuilder->where([
            'OR' => [
                [
                    'dateStart' => null,
                    'OR' => [
                        'dateEnd' => null,
                        $converter->convert(
                            $queryBuilder,
                            WhereItem::fromRaw([
                                'type' => 'before',
                                'attribute' => 'dateEnd',
                                'value' => $taskBeforeString,
                            ])
                        )->getRaw()
                    ]
                ],
                [
                    'dateStart!=' => null,
                    'OR' => [
                        $converter->convert(
                            $queryBuilder,
                            WhereItem::fromRaw([
                                'type' => 'past',
                                'attribute' => 'dateStart',
                                'dateTime' => true,
                                'timeZone' => $timeZone,
                            ])
                        )->getRaw(),
                        $converter->convert(
                            $queryBuilder,
                            WhereItem::fromRaw([
                                'type' => 'today',
                                'attribute' => 'dateStart',
                                'dateTime' => true,
                                'timeZone' => $timeZone,
                            ])
                        )->getRaw(),
                        $converter->convert(
                            $queryBuilder,
                            WhereItem::fromRaw([
                                'type' => 'before',
                                'attribute' => 'dateStart',
                                'value' => $beforeString,
                            ])
                        )->getRaw(),
                    ]
                ],
            ],
        ]);
    }

    /**
     * @throws BadRequest
     */
    private function apply(
        string $entityType,
        User $user,
        SelectBuilder $queryBuilder,
        string $beforeString,
        string $timeZone
    ): void {

        if ($entityType === Task::ENTITY_TYPE) {
            $this->applyTask($user, $queryBuilder, $beforeString, $timeZone);

            return;
        }

        $converter = $this->whereConverterFactory->create($entityType, $user);

        $queryBuilder->where([
            'OR' => [
                $converter->convert(
                    $queryBuilder,
                    WhereItem::fromRaw([
                        'type' => 'today',
                        'attribute' => 'dateStart',
                        'dateTime' => true,
                        'timeZone' => $timeZone,
                    ])
                )->getRaw(),
                [
                    $converter->convert(
                        $queryBuilder,
                        WhereItem::fromRaw([
                            'type' => 'future',
                            'attribute' => 'dateEnd',
                            'dateTime' => true,
                            'timeZone' => $timeZone,
                        ])
                    )->getRaw(),
                    $converter->convert(
                        $queryBuilder,
                        WhereItem::fromRaw([
                            'type' => 'before',
                            'attribute' => 'dateStart',
                            'value' => $beforeString,
                        ])
                    )->getRaw(),
                ],
            ],
        ]);
    }
}
