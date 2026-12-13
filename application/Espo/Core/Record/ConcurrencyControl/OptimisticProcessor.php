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

namespace Espo\Core\Record\ConcurrencyControl;

use Espo\Core\Acl;
use Espo\Core\Acl\Table as AclTable;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ConcurrencyControl\Optimistic\Result;
use Espo\Core\Record\Output\FilterProvider as OutputFilterProvider;
use Espo\Core\Utils\FieldUtil;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\FieldParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Util as EntityUtil;

/**
 * @internal
 */
class OptimisticProcessor
{
    public function __construct(
        private EntityManager $entityManager,
        private FieldUtil $fieldUtil,
        private Acl $acl,
        private OutputFilterProvider $outputFilterProvider,
    ) {}

    /**
     * @param ?string[] $writtenAttributeList Attributes explicitly submitted by the caller.
     */
    public function process(Entity $entity, int $versionNumber, ?array $writtenAttributeList = null): ?Result
    {
        $previousVersionNumber = $entity->getFetched(Field::VERSION_NUMBER);

        if ($previousVersionNumber === null) {
            return null;
        }

        if ($versionNumber === $previousVersionNumber) {
            return null;
        }

        $entityType = $entity->getEntityType();

        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entityType);

        $canReadEntity = $this->acl->tryCheck($entityType, AclTable::ACTION_READ);
        $fetchedEntity = null;
        $forbiddenAttributeMap = [];

        if ($canReadEntity) {
            $fetchedEntity = $this->createFetchedSnapshot($entity, $entityDefs);
            $canReadEntity = $this->acl->tryCheck($fetchedEntity, AclTable::ACTION_READ);
        }

        if ($canReadEntity && $fetchedEntity !== null) {
            $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList($entityType, AclTable::ACTION_READ);
            $forbiddenAttributeMap = array_fill_keys($forbiddenAttributeList, true);

            foreach ($forbiddenAttributeList as $attribute) {
                $fetchedEntity->clear($attribute);
            }

            foreach ($this->outputFilterProvider->get($entityType) as $filter) {
                $filter->filter($fetchedEntity);
            }
        }

        $writtenAttributeMap = $writtenAttributeList !== null
            ? array_fill_keys($writtenAttributeList, true)
            : null;

        $changedFieldList = [];
        $hasRedactedConflict = false;

        foreach ($entityDefs->getFieldList() as $fieldDefs) {
            $field = $fieldDefs->getName();

            if (
                $fieldDefs->getParam('optimisticConcurrencyControlIgnore') ||
                $fieldDefs->getParam(FieldParam::READ_ONLY) ||
                $fieldDefs->getType() === FieldType::FOREIGN
            ) {
                continue;
            }

            foreach ($this->fieldUtil->getActualAttributeList($entityType, $field) as $attribute) {
                if ($writtenAttributeMap !== null) {
                    if (!isset($writtenAttributeMap[$attribute])) {
                        continue;
                    }
                } else if (
                    $entity instanceof BaseEntity &&
                    !$entity->isAttributeWritten($attribute)
                ) {
                    continue;
                }

                if (!$entity->hasFetched($attribute)) {
                    continue;
                }

                if (!$canReadEntity || $fetchedEntity === null) {
                    $hasRedactedConflict = true;

                    break 2;
                }

                if (isset($forbiddenAttributeMap[$attribute]) || !$fetchedEntity->has($attribute)) {
                    $hasRedactedConflict = true;

                    continue;
                }

                if ($this->isAttributeChangedAgainstFiltered($entity, $fetchedEntity, $attribute)) {
                    $changedFieldList[] = $field;

                    continue 2;
                }
            }
        }

        if ($changedFieldList === [] && !$hasRedactedConflict) {
            return null;
        }

        $values = (object) [];
        $filteredFieldList = [];

        if ($canReadEntity && $fetchedEntity !== null) {
            foreach ($changedFieldList as $field) {
                $fieldHasReadableAttribute = false;

                foreach ($this->fieldUtil->getAttributeList($entityType, $field) as $attribute) {
                    if (isset($forbiddenAttributeMap[$attribute])) {
                        continue;
                    }

                    if ($entity->hasFetched($attribute) && !$fetchedEntity->has($attribute)) {
                        continue;
                    }

                    $values->$attribute = $fetchedEntity->has($attribute)
                        ? $fetchedEntity->get($attribute)
                        : null;

                    $fieldHasReadableAttribute = true;
                }

                if ($fieldHasReadableAttribute) {
                    $filteredFieldList[] = $field;
                }
            }
        }

        return new Result(
            fieldList: $filteredFieldList,
            values: $values,
            versionNumber: $previousVersionNumber,
        );
    }

    private function createFetchedSnapshot(Entity $entity, EntityDefs $entityDefs): Entity
    {
        $fetchedEntity = $this->entityManager
            ->getEntityFactory()
            ->create($entity->getEntityType());

        $fetchedValues = [];

        if ($entity->hasId()) {
            $id = $entity->get(Attribute::ID);

            if (is_string($id) && $id !== '') {
                $fetchedValues[Attribute::ID] = $id;
            }
        }

        foreach ($entityDefs->getAttributeNameList() as $attribute) {
            if ($attribute === Attribute::ID) {
                continue;
            }

            if ($entity->hasFetched($attribute)) {
                $fetchedValues[$attribute] = $entity->getFetched($attribute);
            }
        }

        $fetchedEntity->setMultiple($fetchedValues);
        $fetchedEntity->setAsFetched();

        return $fetchedEntity;
    }

    private function isAttributeChangedAgainstFiltered(
        Entity $entity,
        Entity $fetchedEntity,
        string $attribute,
    ): bool {

        if (!$entity->has($attribute)) {
            return false;
        }

        if (!$fetchedEntity->isAttributeChanged($attribute)) {
            return $entity->isAttributeChanged($attribute);
        }

        $type = $entity->getAttributeType($attribute);

        if ($type === null) {
            return $entity->get($attribute) !== $fetchedEntity->get($attribute);
        }

        $isUnordered = $entity instanceof BaseEntity &&
            (bool) $entity->getAttributeParam($attribute, 'isUnordered');

        return !EntityUtil::areValuesEqual(
            type: $type,
            v1: $entity->get($attribute),
            v2: $fetchedEntity->get($attribute),
            isUnordered: $isUnordered,
        );
    }
}
