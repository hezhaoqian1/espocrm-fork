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

namespace Espo\Tools\Export;

use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Immutable.
 */
class Params
{
    private string $entityType;
    /** @var ?string[] */
    private $attributeList = null;
    /** @var ?string[] */
    private $fieldList = null;
    private ?string $fileName = null;
    private ?string $format = null;
    private ?string $name = null;
    /** @var array<string, mixed> */
    private array $params = [];
    private ?SearchParams $searchParams = null;
    private bool $applyAccessControl = true;

    public function __construct(string $entityType)
    {
        $this->entityType = $entityType;
    }

    /**
     * @param array<string, mixed> $params
     * @throws RuntimeException
     * @throws InvalidArgumentException
     */
    public static function fromRaw(array $params): self
    {
        $entityType = $params['entityType'] ?? null;

        if (!is_string($entityType) || trim($entityType) === '') {
            throw new RuntimeException("No entityType.");
        }

        if (trim($entityType) !== $entityType) {
            throw new RuntimeException("Bad 'entityType'.");
        }

        $obj = new self($entityType);

        $name = $params['name'] ?? $params['exportName'] ?? null;
        $fileName = $params['fileName'] ?? null;
        $format = $params['format'] ?? null;
        $attributeList = $params['attributeList'] ?? null;
        $fieldList = $params['fieldList'] ?? null;

        if ($name !== null && !is_string($name)) {
            throw new RuntimeException("Bad 'name'.");
        }

        if ($fileName !== null && !is_string($fileName)) {
            throw new RuntimeException("Bad 'fileName'.");
        }

        if ($format !== null && !is_string($format)) {
            throw new RuntimeException("Bad 'format'.");
        }

        if ($attributeList !== null) {
            if (!is_array($attributeList)) {
                throw new RuntimeException("Bad 'attributeList'.");
            }

            foreach ($attributeList as $item) {
                if (!is_string($item)) {
                    throw new RuntimeException("Bad 'attributeList'.");
                }
            }
        }

        if ($fieldList !== null) {
            if (!is_array($fieldList)) {
                throw new RuntimeException("Bad 'fieldList'.");
            }

            foreach ($fieldList as $item) {
                if (!is_string($item)) {
                    throw new RuntimeException("Bad 'fieldList'.");
                }
            }
        }

        $obj->name = $name;
        $obj->fileName = $fileName;
        $obj->format = $format;
        $obj->attributeList = $attributeList;
        $obj->fieldList = $fieldList;

        $where = $params['where'] ?? null;
        $ids = $params['ids'] ?? null;

        $searchParams = $params['searchParams'] ?? null;

        if ($where !== null && !is_array($where)) {
            throw new RuntimeException("Bad 'where'.");
        }

        if ($searchParams !== null && !is_array($searchParams)) {
            throw new RuntimeException("Bad 'searchParams'.");
        }

        if ($ids !== null && !is_array($ids)) {
            throw new RuntimeException("Bad 'ids'.");
        }

        if ($where && $searchParams) {
            $searchParams['where'] = $where;
        }

        if ($where && !$searchParams) {
            $searchParams = [
                'where' => $where,
            ];
        }

        if ($searchParams) {
            if ($ids) {
                throw new RuntimeException("Can't combine 'ids' and search params.");
            }
        } else if ($ids) {
            foreach ($ids as $id) {
                if (!is_string($id)) {
                    throw new RuntimeException("Bad 'ids'.");
                }
            }

            $obj->searchParams = SearchParams
                ::create()
                ->withWhere(
                    WhereItem::fromRaw([
                        'type' => 'equals',
                        'attribute' => 'id',
                        'value' => $ids,
                    ])
                );
        }

        if ($searchParams) {
            $actualSearchParams = $searchParams;

            unset($actualSearchParams['select']);

            $obj->searchParams = SearchParams::fromRaw($actualSearchParams);
        }

        return $obj;
    }

    public static function create(string $entityType): self
    {
        return new self($entityType);
    }

    public function withFormat(?string $format): self
    {
        $obj = clone $this;
        $obj->format = $format;

        return $obj;
    }

    /** @noinspection PhpUnused */
    public function withFileName(?string $fileName): self
    {
        $obj = clone $this;
        $obj->fileName = $fileName;

        return $obj;
    }

    public function withName(?string $name): self
    {
        $obj = clone $this;
        $obj->name = $name;

        return $obj;
    }

    public function withSearchParams(?SearchParams $searchParams): self
    {
        $obj = clone $this;
        $obj->searchParams = $searchParams;

        return $obj;
    }

    public function withParam(string $name, mixed $value): self
    {
        $obj = clone $this;
        $obj->params[$name] = $value;

        return $obj;
    }

    /**
     * @param ?string[] $fieldList
     */
    public function withFieldList(?array $fieldList): self
    {
        $obj = clone $this;
        $obj->fieldList = $fieldList;

        return $obj;
    }

    /**
     * @param ?string[] $attributeList
     */
    public function withAttributeList(?array $attributeList): self
    {
        $obj = clone $this;
        $obj->attributeList = $attributeList;

        return $obj;
    }

    public function withAccessControl(bool $applyAccessControl = true): self
    {
        $obj = clone $this;
        $obj->applyAccessControl = $applyAccessControl;

        return $obj;
    }

    /**
     * Get search params.
     */
    public function getSearchParams(): SearchParams
    {
        $searchParams = $this->searchParams ?? SearchParams::create();

        if ($searchParams->getSelect() !== null) {
            return $searchParams;
        }

        if ($this->getAttributeList()) {
            $searchParams = $searchParams->withSelect($this->getAttributeList());
        } else {
            $searchParams = $searchParams->withSelect(['*']);
        }

        return $searchParams;
    }

    /**
     * Get a target entity type.
     */
    public function getEntityType(): string
    {
        return $this->entityType;
    }

    /**
     * Get a filename for a result export file.
     */
    public function getFileName(): ?string
    {
        return $this->fileName;
    }

    /**
     * Get a name.
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * Get a format.
     */
    public function getFormat(): ?string
    {
        return $this->format;
    }

    /**
     * Get attributes to be exported.
     *
     * @return ?string[]
     */
    public function getAttributeList(): ?array
    {
        return $this->attributeList;
    }

    /**
     * Get fields to be exported.
     *
     * @return ?string[]
     */
    public function getFieldList(): ?array
    {
        return $this->fieldList;
    }

    /**
     * Get a parameter list.
     *
     * @return string[]
     */
    public function getParamList(): array
    {
        return array_keys($this->params);
    }

    /**
     * Get a parameter value.
     */
    public function getParam(string $name): mixed
    {
        return $this->params[$name] ?? null;
    }

    /**
     * Has a parameter.
     */
    public function hasParam(string $name): bool
    {
        return array_key_exists($name, $this->params);
    }

    /**
     * Whether all fields should be exported.
     */
    public function allFields(): bool
    {
        return $this->fieldList === null && $this->attributeList === null;
    }

    /**
     * Whether to apply access control.
     */
    public function applyAccessControl(): bool
    {
        return $this->applyAccessControl;
    }

    /**
     * @internal
     * @throws RuntimeException
     */
    public static function fromSerializedRaw(string $raw): self
    {
        $decoded = base64_decode($raw, true);

        if ($decoded === false) {
            throw new RuntimeException("Invalid base64 in serialized export params.");
        }

        try {
            $params = @unserialize($decoded, [
                'allowed_classes' => [
                    self::class,
                    SearchParams::class,
                ],
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException("Could not unserialize export params.", previous: $e);
        }

        if (!$params instanceof self) {
            throw new RuntimeException("Invalid serialized export params.");
        }

        if (
            !isset($params->entityType) ||
            trim($params->entityType) === '' ||
            trim($params->entityType) !== $params->entityType
        ) {
            throw new RuntimeException("Invalid serialized export params: invalid entityType.");
        }

        return $params;
    }
}
