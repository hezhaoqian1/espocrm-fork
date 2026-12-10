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

namespace Espo\Core\FieldProcessing\LinkParent;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader as LoaderInterface;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;

/**
 * @implements LoaderInterface<Entity>
 * @implements BatchLoader<Entity>
 */
class Loader implements LoaderInterface, BatchLoader
{
    private const int BATCH_SIZE = 1000;

    /** @var array<string, string[]> */
    private array $fieldListCacheMap = [];

    public function __construct(
        private OrmDefs $ormDefs,
        private EntityManager $entityManager,
    ) {}

    public function process(Entity $entity, Params $params): void
    {
        if (!$entity instanceof CoreEntity) {
            return;
        }

        foreach ($this->getFieldList($entity->getEntityType()) as $field) {
            if (!$this->shouldLoadField($field, $params)) {
                continue;
            }

            $entity->loadParentNameField($field);
        }
    }

    /**
     * @param Entity[] $entityList
     */
    public function processBatch(array $entityList, Params $params): void
    {
        if ($entityList === []) {
            return;
        }

        /** @var array<string, CoreEntity[]> $grouped */
        $grouped = [];

        foreach ($entityList as $entity) {
            if (!$entity instanceof CoreEntity) {
                continue;
            }

            $grouped[$entity->getEntityType()][] = $entity;
        }

        foreach ($grouped as $entityType => $entities) {
            foreach ($this->getFieldList($entityType) as $field) {
                if (!$this->shouldLoadField($field, $params)) {
                    continue;
                }

                $this->processFieldBatch($entityType, $entities, $field);
            }
        }
    }

    /**
     * @param CoreEntity[] $entities
     */
    private function processFieldBatch(string $entityType, array $entities, string $field): void
    {
        $idAttribute = $field . 'Id';
        $typeAttribute = $field . 'Type';
        $nameAttribute = $field . 'Name';

        /** @var array<int, array{CoreEntity, string, string, bool}> $pending */
        $pending = [];

        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];

        /** @var CoreEntity[] $unloadedEntities */
        $unloadedEntities = [];

        foreach ($entities as $entity) {
            if (!$entity->hasLinkParentField($field)) {
                continue;
            }

            $hasIdLoaded = $entity->hasLoadedAttribute($idAttribute);
            $hasTypeLoaded = $entity->hasLoadedAttribute($typeAttribute);

            if (!$hasIdLoaded || !$hasTypeLoaded) {
                if (
                    $entity->isNew() ||
                    ($hasIdLoaded && !$entity->get($idAttribute)) ||
                    ($hasTypeLoaded && !$entity->get($typeAttribute))
                ) {
                    $entity->set($nameAttribute, null);

                    if (
                        !$entity->isNew() &&
                        (!$hasIdLoaded || !$entity->isAttributeChanged($idAttribute)) &&
                        (!$hasTypeLoaded || !$entity->isAttributeChanged($typeAttribute))
                    ) {
                        $entity->setFetched($nameAttribute, null);
                    }

                    continue;
                }

                $unloadedEntities[] = $entity;

                continue;
            }

            $this->collectPendingParent(
                $entity,
                $entity->get($idAttribute),
                $entity->get($typeAttribute),
                $nameAttribute,
                !$entity->isNew() &&
                    !$entity->isAttributeChanged($idAttribute) &&
                    !$entity->isAttributeChanged($typeAttribute),
                $pending,
                $idsByType,
            );
        }

        if ($unloadedEntities !== []) {
            $this->collectUnloadedPendingParents(
                $entityType,
                $field,
                $unloadedEntities,
                $idAttribute,
                $typeAttribute,
                $nameAttribute,
                $pending,
                $idsByType,
            );
        }

        if ($pending === []) {
            return;
        }

        /** @var array<string, array<string, mixed>> $nameMap */
        $nameMap = [];

        /** @var array<string, true> $nonRdbParentTypes */
        $nonRdbParentTypes = [];

        foreach ($idsByType as $parentType => $idMap) {
            $repository = $this->entityManager->getRepository($parentType);

            if (!$repository instanceof RDBRepository) {
                $nonRdbParentTypes[$parentType] = true;

                continue;
            }

            $nameAttr = $this->ormDefs->getEntity($parentType)->getAttribute(Field::NAME);
            $canSelectNameOnly =
                !$nameAttr->isNotStorable() ||
                $nameAttr->getType() === Entity::FOREIGN ||
                (bool) $nameAttr->getParam('select');

            foreach (array_chunk(array_values($idMap), self::BATCH_SIZE) as $chunk) {
                $collection = (
                    $canSelectNameOnly
                        ? $repository->select([Attribute::ID, Field::NAME])->where([Attribute::ID => $chunk])
                        : $repository->where([Attribute::ID => $chunk])
                )
                    ->sth()
                    ->find();

                foreach ($collection as $foreignEntity) {
                    $nameMap[$parentType][$foreignEntity->getId()] = $foreignEntity->get(Field::NAME);
                }
            }
        }

        foreach ($pending as [$entity, $parentType, $parentId, $toSetFetched]) {
            if (isset($nonRdbParentTypes[$parentType])) {
                $entity->loadParentNameField($field);

                continue;
            }

            $entityName = $nameMap[$parentType][$parentId] ?? null;

            $entity->set($nameAttribute, $entityName);

            if ($toSetFetched) {
                $entity->setFetched($nameAttribute, $entityName);
            }
        }
    }

    /**
     * @param array<int, array{CoreEntity, string, string, bool}> $pending
     * @param array<string, array<string, string>> $idsByType
     */
    private function collectPendingParent(
        CoreEntity $entity,
        mixed $parentId,
        mixed $parentType,
        string $nameAttribute,
        bool $toSetFetched,
        array &$pending,
        array &$idsByType,
    ): void {
        if (!$parentId || !$parentType) {
            $entity->set($nameAttribute, null);

            if ($toSetFetched) {
                $entity->setFetched($nameAttribute, null);
            }

            return;
        }

        if (
            (!is_string($parentId) && !is_int($parentId)) ||
            !is_string($parentType) ||
            !$this->entityManager->hasRepository($parentType) ||
            !$this->ormDefs->hasEntity($parentType) ||
            !$this->ormDefs->getEntity($parentType)->hasAttribute(Field::NAME)
        ) {
            return;
        }

        $parentIdStr = (string) $parentId;

        $pending[] = [$entity, $parentType, $parentIdStr, $toSetFetched];
        $idsByType[$parentType][$parentIdStr] = $parentIdStr;
    }

    /**
     * @param CoreEntity[] $unloadedEntities
     * @param array<int, array{CoreEntity, string, string, bool}> $pending
     * @param array<string, array<string, string>> $idsByType
     */
    private function collectUnloadedPendingParents(
        string $entityType,
        string $field,
        array $unloadedEntities,
        string $idAttribute,
        string $typeAttribute,
        string $nameAttribute,
        array &$pending,
        array &$idsByType,
    ): void {
        $setUnresolvableNull = static function (CoreEntity $entity) use (
            $idAttribute,
            $typeAttribute,
            $nameAttribute,
        ): void {
            $entity->set($nameAttribute, null);

            if (
                !$entity->isNew() &&
                (!$entity->hasLoadedAttribute($idAttribute) || !$entity->isAttributeChanged($idAttribute)) &&
                (!$entity->hasLoadedAttribute($typeAttribute) || !$entity->isAttributeChanged($typeAttribute))
            ) {
                $entity->setFetched($nameAttribute, null);
            }
        };

        if (!$this->entityManager->hasRepository($entityType)) {
            foreach ($unloadedEntities as $entity) {
                $setUnresolvableNull($entity);
            }

            return;
        }

        /** @var array<int, array{CoreEntity, string}> $withId */
        $withId = [];

        /** @var array<string, string> $ownerIdMap */
        $ownerIdMap = [];

        foreach ($unloadedEntities as $entity) {
            if (!$entity->hasLoadedAttribute(Attribute::ID)) {
                $setUnresolvableNull($entity);

                continue;
            }

            $ownerId = $entity->get(Attribute::ID);

            if (!is_string($ownerId) && !is_int($ownerId)) {
                $setUnresolvableNull($entity);

                continue;
            }

            $ownerIdStr = (string) $ownerId;

            if ($ownerIdStr === '') {
                $setUnresolvableNull($entity);

                continue;
            }

            $withId[] = [$entity, $ownerIdStr];
            $ownerIdMap[$ownerIdStr] = $ownerIdStr;
        }

        if ($ownerIdMap === []) {
            return;
        }

        $repository = $this->entityManager->getRepository($entityType);

        if (!$repository instanceof RDBRepository) {
            foreach ($withId as [$entity]) {
                $entity->loadParentNameField($field);
            }

            return;
        }

        /** @var array<string, array{mixed, mixed}> $hydratedMap */
        $hydratedMap = [];

        foreach (array_chunk(array_values($ownerIdMap), self::BATCH_SIZE) as $chunk) {
            $query = SelectBuilder::create()
                ->from($entityType)
                ->select([Attribute::ID, $idAttribute, $typeAttribute])
                ->where([Attribute::ID => $chunk])
                ->withDeleted()
                ->build();

            $collection = $repository
                ->clone($query)
                ->sth()
                ->find();

            foreach ($collection as $hydrated) {
                $hydratedMap[$hydrated->getId()] = [
                    $hydrated->get($idAttribute),
                    $hydrated->get($typeAttribute),
                ];
            }
        }

        foreach ($withId as [$entity, $ownerIdStr]) {
            [$hydratedParentId, $hydratedParentType] = $hydratedMap[$ownerIdStr] ?? [null, null];

            $parentId = $entity->hasLoadedAttribute($idAttribute)
                ? $entity->get($idAttribute)
                : $hydratedParentId;

            $parentType = $entity->hasLoadedAttribute($typeAttribute)
                ? $entity->get($typeAttribute)
                : $hydratedParentType;

            $toSetFetched = !$entity->isNew() &&
                (!$entity->hasLoadedAttribute($idAttribute) || !$entity->isAttributeChanged($idAttribute)) &&
                (!$entity->hasLoadedAttribute($typeAttribute) || !$entity->isAttributeChanged($typeAttribute));

            $this->collectPendingParent(
                $entity,
                $parentId,
                $parentType,
                $nameAttribute,
                $toSetFetched,
                $pending,
                $idsByType,
            );
        }
    }

    private function shouldLoadField(string $field, Params $params): bool
    {
        if (!$params->hasSelect() || $params->hasInSelect('*')) {
            return true;
        }

        return
            $params->hasInSelect($field . 'Name') ||
            (
                $params->hasInSelect($field . 'Id') &&
                $params->hasInSelect($field . 'Type')
            );
    }

    /**
     * @return string[]
     */
    private function getFieldList(string $entityType): array
    {
        if (array_key_exists($entityType, $this->fieldListCacheMap)) {
            return $this->fieldListCacheMap[$entityType];
        }

        $list = [];

        $entityDefs = $this->ormDefs->getEntity($entityType);

        foreach ($entityDefs->getFieldList() as $fieldDefs) {
            if ($fieldDefs->getType() !== FieldType::LINK_PARENT) {
                continue;
            }

            $name = $fieldDefs->getName();

            $list[] = $name;
        }

        $this->fieldListCacheMap[$entityType] = $list;

        return $list;
    }
}
