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

namespace Espo\Tools\Export\Format\Xlsx;

use Espo\Core\FieldProcessing\LinkMultiple\ListLoader as LinkMultipleListLoader;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Export\BatchAdditionalFieldsLoader;

/**
 * @noinspection PhpUnused
 */
class AdditionalFieldsLoader implements BatchAdditionalFieldsLoader
{
    private const int BATCH_SIZE = 1000;

    public function __construct(
        private Metadata $metadata,
        private ?LinkMultipleListLoader $linkMultipleListLoader = null,
        private ?EntityManager $entityManager = null,
    ) {}

    public function load(Entity $entity, array $fieldList): void
    {
        if (!$entity instanceof CoreEntity) {
            return;
        }

        foreach ($entity->getRelationList() as $link) {
            if (!in_array($link, $fieldList)) {
                continue;
            }

            if ($entity->getRelationType($link) === Entity::BELONGS_TO_PARENT) {
                if (!$entity->get($link . 'Name')) {
                    $entity->loadParentNameField($link);
                }
            } else if (
                (
                    (
                        $entity->getRelationType($link) === Entity::BELONGS_TO &&
                        $entity->getRelationParam($link, RelationParam::NO_JOIN)
                    ) ||
                    $entity->getRelationType($link) === Entity::HAS_ONE
                ) &&
                $entity->hasAttribute($link . 'Name')
            ) {
                if (!$entity->get($link . 'Name') || !$entity->get($link . 'Id')) {
                    $entity->loadLinkField($link);
                }
            }
        }

        foreach ($fieldList as $field) {
            $fieldType = $this->metadata
                ->get(['entityDefs', $entity->getEntityType(), 'fields', $field, 'type']);

            if ($fieldType === FieldType::LINK_MULTIPLE || $fieldType === FieldType::ATTACHMENT_MULTIPLE) {
                if (!$entity->has($field . 'Ids') && $entity->hasLinkMultipleField($field)) {
                    $entity->loadLinkMultipleField($field);
                }
            }
        }
    }

    public function loadBatch(array $entityList, array $fieldList): void
    {
        if ($entityList === [] || $fieldList === []) {
            return;
        }

        if ($this->linkMultipleListLoader === null && $this->entityManager === null) {
            foreach ($entityList as $entity) {
                $this->load($entity, $fieldList);
            }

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

        /** @var list<string> $uniqueFieldList */
        $uniqueFieldList = [];
        /** @var array<string, true> $seenFields */
        $seenFields = [];

        foreach ($fieldList as $field) {
            $fieldKey = "\0" . $field;

            if (isset($seenFields[$fieldKey])) {
                continue;
            }

            $seenFields[$fieldKey] = true;
            $uniqueFieldList[] = $field;
        }

        foreach ($grouped as $entityType => $entities) {
            foreach ($uniqueFieldList as $link) {
                /** @var CoreEntity[] $pendingParent */
                $pendingParent = [];
                /** @var CoreEntity[] $pendingBelongsTo */
                $pendingBelongsTo = [];
                /** @var CoreEntity[] $pendingHasOne */
                $pendingHasOne = [];

                foreach ($entities as $entity) {
                    if (!$entity->hasRelation($link)) {
                        continue;
                    }

                    $relType = $entity->getRelationType($link);

                    if ($relType === Entity::BELONGS_TO_PARENT) {
                        if (!$entity->get($link . 'Name')) {
                            $pendingParent[] = $entity;
                        }

                        continue;
                    }

                    if (
                        (
                            (
                                $relType === Entity::BELONGS_TO &&
                                $entity->getRelationParam($link, RelationParam::NO_JOIN)
                            ) ||
                            $relType === Entity::HAS_ONE
                        ) &&
                        $entity->hasAttribute($link . 'Name') &&
                        (!$entity->get($link . 'Name') || !$entity->get($link . 'Id'))
                    ) {
                        if ($relType === Entity::BELONGS_TO) {
                            $pendingBelongsTo[] = $entity;
                        } else {
                            $pendingHasOne[] = $entity;
                        }
                    }
                }

                if ($pendingParent !== []) {
                    $this->loadParentNameFieldBatch($pendingParent, $link);
                }

                if ($pendingBelongsTo !== []) {
                    $this->loadLinkFieldBatch($entityType, $pendingBelongsTo, $link, Entity::BELONGS_TO);
                }

                if ($pendingHasOne !== []) {
                    $this->loadLinkFieldBatch($entityType, $pendingHasOne, $link, Entity::HAS_ONE);
                }
            }

            foreach ($uniqueFieldList as $field) {
                $fieldType = $this->metadata
                    ->get(['entityDefs', $entityType, 'fields', $field, 'type']);

                if (
                    $fieldType !== FieldType::LINK_MULTIPLE &&
                    $fieldType !== FieldType::ATTACHMENT_MULTIPLE
                ) {
                    continue;
                }

                /** @var CoreEntity[] $pending */
                $pending = [];

                foreach ($entities as $entity) {
                    if (!$entity->has($field . 'Ids') && $entity->hasLinkMultipleField($field)) {
                        $pending[] = $entity;
                    }
                }

                if ($pending === []) {
                    continue;
                }

                $listLoader = $this->getLinkMultipleListLoader();

                if ($listLoader === null) {
                    foreach ($pending as $entity) {
                        $entity->loadLinkMultipleField($field);
                    }

                    continue;
                }

                $listLoader->loadFieldForEntities($entityType, $pending, $field);
            }
        }
    }

    /**
     * @param CoreEntity[] $entities
     */
    private function loadParentNameFieldBatch(array $entities, string $link): void
    {
        if ($this->entityManager === null) {
            foreach ($entities as $entity) {
                $entity->loadParentNameField($link);
            }

            return;
        }

        $idAttribute = $link . 'Id';
        $typeAttribute = $link . 'Type';
        $nameAttribute = $link . 'Name';

        /** @var list<array{CoreEntity, string, string, bool}> $pending */
        $pending = [];
        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];
        /** @var array<string, bool> $hasRepositoryByType */
        $hasRepositoryByType = [];

        foreach ($entities as $entity) {
            if (!$entity->hasLinkParentField($link)) {
                $entity->loadParentNameField($link);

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

            $parentDefs = $defs->getEntity($parentType);

            if (
                !$parentDefs->hasAttribute(Attribute::ID) ||
                !$parentDefs->hasAttribute(Field::NAME)
            ) {
                $fallbackParentTypes[$parentType] = true;

                continue;
            }

            $repository = $this->entityManager->getRepository($parentType);

            if (!$repository instanceof RDBRepository) {
                $fallbackParentTypes[$parentType] = true;

                continue;
            }

            $nameAttr = $parentDefs->getAttribute(Field::NAME);

            $canSelectNameOnly =
                !$nameAttr->isNotStorable() ||
                $nameAttr->getType() === Entity::FOREIGN ||
                (bool) $nameAttr->getParam('select');

            foreach (array_chunk(array_values($idMap), self::BATCH_SIZE) as $chunk) {
                $selectBuilder = SelectBuilder::create()
                    ->from($parentType)
                    ->where([Attribute::ID => $chunk]);

                if ($canSelectNameOnly) {
                    $selectBuilder->select([Attribute::ID, Field::NAME]);
                }

                $collection = $repository
                    ->clone($selectBuilder->build())
                    ->sth()
                    ->find();

                foreach ($collection as $foreignEntity) {
                    $nameMap[$parentType]["\0" . $foreignEntity->getId()] = $foreignEntity->get(Field::NAME);
                }
            }
        }

        foreach ($pending as [$entity, $parentType, $parentKey, $toSetFetched]) {
            if (isset($fallbackParentTypes[$parentType])) {
                $entity->loadParentNameField($link);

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
     * @param CoreEntity[] $entities
     */
    private function loadLinkFieldBatch(
        string $entityType,
        array $entities,
        string $link,
        string $relType,
    ): void {
        if ($this->entityManager === null) {
            $this->fallbackLinkFieldPerEntity($entities, $link);

            return;
        }

        $defs = $this->entityManager->getDefs();

        if (!$defs->hasEntity($entityType)) {
            $this->fallbackLinkFieldPerEntity($entities, $link);

            return;
        }

        $entityDefs = $defs->getEntity($entityType);

        if (!$entityDefs->hasRelation($link)) {
            $this->fallbackLinkFieldPerEntity($entities, $link);

            return;
        }

        $relationDefs = $entityDefs->getRelation($link);
        $foreignEntityType = $relationDefs->tryGetForeignEntityType();

        if (
            !$foreignEntityType ||
            !$this->entityManager->hasRepository($foreignEntityType) ||
            !$defs->hasEntity($foreignEntityType)
        ) {
            $this->fallbackLinkFieldPerEntity($entities, $link);

            return;
        }

        $foreignEntityDefs = $defs->getEntity($foreignEntityType);

        if (
            !$foreignEntityDefs->hasAttribute(Attribute::ID) ||
            !$foreignEntityDefs->hasAttribute(Field::NAME)
        ) {
            $this->fallbackLinkFieldPerEntity($entities, $link);

            return;
        }

        $repository = $this->entityManager->getRepository($foreignEntityType);

        if (!$repository instanceof RDBRepository) {
            $this->fallbackLinkFieldPerEntity($entities, $link);

            return;
        }

        $conditions = null;

        if ($relType === Entity::BELONGS_TO) {
            $key = $relationDefs->hasKey() ? $relationDefs->getKey() : $link . 'Id';
            $foreignKey = $relationDefs->hasForeignKey() ? $relationDefs->getForeignKey() : Attribute::ID;
        } else {
            $key = $relationDefs->hasKey() ? $relationDefs->getKey() : Attribute::ID;
            $foreign = $relationDefs->hasForeignRelationName() ? $relationDefs->getForeignRelationName() : null;
            $foreignKey = $relationDefs->hasForeignKey() ? $relationDefs->getForeignKey() : null;

            if (!$foreignKey && $foreign) {
                $foreignKey = $foreign . 'Id';
            }

            if (!$foreignKey) {
                $foreignKey = lcfirst($entityType) . 'Id';
            }

            $rawConditions = $relationDefs->getParam(RelationParam::CONDITIONS);

            if ($rawConditions !== null) {
                if (!is_array($rawConditions)) {
                    $this->fallbackLinkFieldPerEntity($entities, $link);

                    return;
                }

                $conditions = $rawConditions;
            }
        }

        if (!$foreignEntityDefs->hasAttribute($foreignKey)) {
            $this->fallbackLinkFieldPerEntity($entities, $link);

            return;
        }

        $foreignKeyAttr = $foreignEntityDefs->getAttribute($foreignKey);

        if (
            $foreignKeyAttr->getParam('noSelect') ||
            (
                $foreignKeyAttr->isNotStorable() &&
                $foreignKeyAttr->getType() !== Entity::FOREIGN &&
                !$foreignKeyAttr->getParam('select')
            )
        ) {
            $this->fallbackLinkFieldPerEntity($entities, $link);

            return;
        }

        $nameAttr = $foreignEntityDefs->getAttribute(Field::NAME);

        $canSelectNameOnly =
            !$nameAttr->isNotStorable() ||
            $nameAttr->getType() === Entity::FOREIGN ||
            (bool) $nameAttr->getParam('select');

        $idAttribute = $link . 'Id';
        $nameAttribute = $link . 'Name';

        /** @var list<array{CoreEntity, string, bool, bool}> $pending */
        $pending = [];
        /** @var array<string, string> $keyMap */
        $keyMap = [];

        foreach ($entities as $entity) {
            if (!$entity->hasLinkField($link)) {
                $entity->loadLinkField($link);

                continue;
            }

            $lookupValue = $entity->get($key);
            $hasId = $entity->has($idAttribute);
            $toSetFetched = !$entity->isNew() && !$entity->hasFetched($idAttribute);

            if ($hasId && !$toSetFetched) {
                continue;
            }

            if ($lookupValue === null) {
                if ($foreignKey === Attribute::ID) {
                    $this->applyLinkFieldResult($entity, $idAttribute, $nameAttribute, null, null, $toSetFetched, $hasId);

                    continue;
                }

                $entity->loadLinkField($link);

                continue;
            }

            if (!is_string($lookupValue) && !is_int($lookupValue)) {
                $entity->loadLinkField($link);

                continue;
            }

            $lookupStr = (string) $lookupValue;
            $lookupKey = "\0" . $lookupStr;

            $pending[] = [$entity, $lookupKey, $toSetFetched, $hasId];
            $keyMap[$lookupKey] = $lookupStr;
        }

        if ($pending === []) {
            return;
        }

        $select = [Attribute::ID, Field::NAME];

        if (!in_array($foreignKey, $select, true)) {
            $select[] = $foreignKey;
        }

        /** @var array<string, array{string, mixed}> $matchedMap */
        $matchedMap = [];

        foreach (array_chunk(array_values($keyMap), self::BATCH_SIZE) as $chunk) {
            $selectBuilder = SelectBuilder::create()
                ->from($foreignEntityType)
                ->where([$foreignKey => $chunk]);

            if ($canSelectNameOnly) {
                $selectBuilder->select($select);
            }

            if ($conditions !== null && $conditions !== []) {
                $selectBuilder->where($conditions);
            }

            $collection = $repository
                ->clone($selectBuilder->build())
                ->sth()
                ->find();

            foreach ($collection as $foreignEntity) {
                $rawForeignKeyValue = $foreignEntity->get($foreignKey);

                if (!is_string($rawForeignKeyValue) && !is_int($rawForeignKeyValue)) {
                    continue;
                }

                $matchKey = "\0" . (string) $rawForeignKeyValue;

                if (!array_key_exists($matchKey, $matchedMap)) {
                    $matchedMap[$matchKey] = [
                        $foreignEntity->getId(),
                        $foreignEntity->get(Field::NAME),
                    ];
                }
            }
        }

        foreach ($pending as [$entity, $lookupKey, $toSetFetched, $hasId]) {
            [$entityId, $entityName] = $matchedMap[$lookupKey] ?? [null, null];

            $this->applyLinkFieldResult(
                $entity,
                $idAttribute,
                $nameAttribute,
                $entityId,
                $entityName,
                $toSetFetched,
                $hasId,
            );
        }
    }

    private function applyLinkFieldResult(
        CoreEntity $entity,
        string $idAttribute,
        string $nameAttribute,
        ?string $entityId,
        mixed $entityName,
        bool $toSetFetched,
        bool $hasId,
    ): void {
        if ($toSetFetched) {
            $entity->setFetched($idAttribute, $entityId);
            $entity->setFetched($nameAttribute, $entityName);
        }

        if ($hasId) {
            return;
        }

        $entity->set($idAttribute, $entityId);
        $entity->set($nameAttribute, $entityName);
    }

    /**
     * @param CoreEntity[] $entities
     */
    private function fallbackLinkFieldPerEntity(array $entities, string $link): void
    {
        foreach ($entities as $entity) {
            $entity->loadLinkField($link);
        }
    }

    private function getLinkMultipleListLoader(): ?LinkMultipleListLoader
    {
        if ($this->linkMultipleListLoader !== null) {
            return $this->linkMultipleListLoader;
        }

        if ($this->entityManager === null) {
            return null;
        }

        $ormDefs = $this->entityManager->getDefs();

        if (!$ormDefs instanceof OrmDefs) {
            return null;
        }

        $this->linkMultipleListLoader = new LinkMultipleListLoader(
            $ormDefs,
            $this->entityManager,
        );

        return $this->linkMultipleListLoader;
    }
}
