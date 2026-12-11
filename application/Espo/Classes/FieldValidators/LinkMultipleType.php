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

namespace Espo\Classes\FieldValidators;

use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs;
use Espo\ORM\Defs\Params\FieldParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Core\ORM\Entity as CoreEntity;

use stdClass;

/**
 * @noinspection PhpUnused
 */
class LinkMultipleType
{
    private const COLUMN_TYPE_ENUM = 'enum';
    private const COLUMN_TYPE_VARCHAR = 'varchar';
    private const COLUMN_TYPE_BOOL = 'bool';

    public function __construct(
        private Metadata $metadata,
        private Defs $defs,
        private ?EntityManager $entityManager = null,
    ) {}

    public function checkRequired(Entity $entity, string $field): bool
    {
        if (!$entity instanceof CoreEntity) {
            return false;
        }

        if (!$entity->has($field . 'Ids') && $entity->has($field . 'Columns')) {
            $columnsData = $entity->get($field . 'Columns');

            if ($columnsData instanceof stdClass) {
                foreach (array_keys(get_object_vars($columnsData)) as $id) {
                    if ((string) $id !== '') {
                        return true;
                    }
                }
            }

            if (!$entity->isNew()) {
                return count($this->getExistingIdList($entity, $field)) > 0;
            }

            return false;
        }

        /** @var string[] $idList */
        $idList = $entity->getLinkMultipleIdList($field);

        return count($idList) > 0;
    }

    /** @noinspection PhpUnused */
    public function checkPattern(Entity $entity, string $field): bool
    {
        $pattern = $this->metadata->get(['app', 'regExpPatterns', 'id', 'pattern']);
        $preparedPattern = is_string($pattern) && $pattern !== '' ? '/^' . $pattern . '$/' : null;

        $idList = $entity->get($field . 'Ids');

        if ($idList !== null) {
            if (!is_array($idList)) {
                return false;
            }

            foreach ($idList as $id) {
                if (!is_string($id) || $id === '') {
                    return false;
                }

                if ($preparedPattern !== null && !preg_match($preparedPattern, $id)) {
                    return false;
                }
            }
        }

        if ($entity->has($field . 'Columns')) {
            $columnsData = $entity->get($field . 'Columns');

            if ($columnsData !== null) {
                if (!$columnsData instanceof stdClass) {
                    return false;
                }

                foreach (array_keys(get_object_vars($columnsData)) as $id) {
                    $idStr = (string) $id;

                    if ($idStr === '') {
                        return false;
                    }

                    if ($preparedPattern !== null && !preg_match($preparedPattern, $idStr)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /** @noinspection PhpUnused */
    public function checkMaxCount(Entity $entity, string $field, ?int $maxCount): bool
    {
        if ($maxCount === null) {
            return true;
        }

        if ($entity->has($field . 'Ids')) {
            $list = $entity->get($field . 'Ids');

            if ($list === null) {
                return true;
            }

            if (!is_array($list)) {
                return false;
            }

            return count($list) <= $maxCount;
        }

        if ($entity->has($field . 'Columns')) {
            $columnsData = $entity->get($field . 'Columns');

            if ($columnsData === null) {
                return true;
            }

            if (!$columnsData instanceof stdClass) {
                return false;
            }

            $columnIdList = array_map(
                static fn ($id): string => (string) $id,
                array_keys(get_object_vars($columnsData))
            );

            if ($entity->isNew()) {
                return count(array_unique($columnIdList)) <= $maxCount;
            }

            $existingIdList = $this->getExistingIdList($entity, $field);

            return count(array_unique(array_merge($existingIdList, $columnIdList))) <= $maxCount;
        }

        return true;
    }

    /** @noinspection PhpUnused */
    public function rawCheckColumnsValid(stdClass $data, string $field): bool
    {
        $columnsAttribute = $field . 'Columns';

        if (!property_exists($data, $columnsAttribute)) {
            return true;
        }

        $columnsData = $data->$columnsAttribute;

        return $columnsData === null ||
            $columnsData instanceof stdClass ||
            (is_array($columnsData) && ($columnsData === [] || !array_is_list($columnsData)));
    }

    /** @noinspection PhpUnused */
    public function checkColumnsValid(Entity $entity, string $field): bool
    {
        if (!$entity instanceof CoreEntity) {
            return true;
        }

        if (!$entity->has($field . 'Columns')) {
            return true;
        }

        $columnsData = $entity->get($field . 'Columns');

        if ($columnsData === null) {
            return true;
        }

        if (!$columnsData instanceof stdClass) {
            return false;
        }

        $entityDefs = $this->defs->getEntity($entity->getEntityType());
        $fieldDefs = $entityDefs->getField($field);

        if ($fieldDefs->isNotStorable()) {
            return true;
        }

        /** @var ?array<string, string> $columnsMap */
        $columnsMap = $fieldDefs->getParam('columns');

        if ($columnsMap === null || $columnsMap === []) {
            return true;
        }

        if (!$entityDefs->hasRelation($field)) {
            return true;
        }

        $relationDefs = $entityDefs->getRelation($field);

        if (!$relationDefs->hasForeignEntityType()) {
            return true;
        }

        $foreignEntityType = $relationDefs->getForeignEntityType();

        foreach (array_keys(get_object_vars($columnsData)) as $id) {
            $idStr = (string) $id;
            $itemData = $columnsData->$idStr;

            if (!$itemData instanceof stdClass) {
                return false;
            }

            foreach ($columnsMap as $column => $foreignField) {
                if (!property_exists($itemData, $column)) {
                    continue;
                }

                $value = $itemData->$column;

                $result = $this->checkColumnValue($foreignEntityType, $foreignField, $value);

                if (!$result) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Fetch existing linked IDs without mutating `$entity` (calling loadLinkMultipleField
     * or getLinkMultipleIdList would populate `{field}Ids` and drop `{field}Columns` appends).
     *
     * @return string[]
     */
    private function getExistingIdList(Entity $entity, string $field): array
    {
        if (!$this->entityManager || $entity->isNew() || !$entity->hasId()) {
            return [];
        }

        $entityDefs = $this->defs->getEntity($entity->getEntityType());

        if (!$entityDefs->hasRelation($field)) {
            return [];
        }

        $collection = $this->entityManager
            ->getRDBRepository($entity->getEntityType())
            ->getRelation($entity, $field)
            ->select([Attribute::ID])
            ->find();

        $idList = [];

        foreach ($collection as $item) {
            $idList[] = $item->getId();
        }

        return $idList;
    }

    /**
     * @param mixed $value
     */
    private function checkColumnValue(string $entityType, string $field, $value): bool
    {
        $fieldDefs = $this->defs
            ->getEntity($entityType)
            ->getField($field);

        $type = $fieldDefs->getType();

        if ($type === self::COLUMN_TYPE_VARCHAR) {
            return $this->checkColumnValueVarchar($fieldDefs, $value);
        }

        if ($type === self::COLUMN_TYPE_ENUM) {
            return $this->checkColumnValueEnum($fieldDefs, $value);
        }

        if ($type === self::COLUMN_TYPE_BOOL) {
            return is_bool($value);
        }

        return true;
    }

    /**
     * @param mixed $value
     */
    private function checkColumnValueVarchar(Defs\FieldDefs $fieldDefs, $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (!is_string($value)) {
            return false;
        }

        $maxLength = $fieldDefs->getParam(FieldParam::MAX_LENGTH);
        $pattern = $fieldDefs->getParam('pattern');

        if ($maxLength && mb_strlen($value) > $maxLength) {
            return false;
        }

        if ($pattern) {
            if ($pattern[0] === '$') {
                $patternName = substr($pattern, 1);

                $pattern = $this->metadata
                    ->get(['app', 'regExpPatterns', $patternName, 'pattern']) ??
                    $pattern;
            }

            $preparedPattern = '/^' . $pattern . '$/';

            if (!preg_match($preparedPattern, $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param mixed $value
     */
    private function checkColumnValueEnum(Defs\FieldDefs $fieldDefs, $value): bool
    {
        if (!is_string($value) && $value !== null) {
            return false;
        }

        /** @var ?string $path */
        $path = $fieldDefs->getParam('optionsPath');

        /** @var string[]|null|false $optionList */
        $optionList = $path ?
            $this->metadata->get($path) :
            $fieldDefs->getParam('options');

        if ($optionList === null) {
            return true;
        }

        // For bc.
        if ($optionList === false) {
            return true;
        }

        $optionList = array_map(
            fn ($item) => $item === '' ? null : $item,
            $optionList
        );

        return in_array($value, $optionList);
    }
}
