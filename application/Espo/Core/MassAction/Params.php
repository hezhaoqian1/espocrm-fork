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

namespace Espo\Core\MassAction;

use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use TypeError;

/**
 * Immutable.
 */
class Params
{
    private const int MAX_WHERE_DEPTH = 20;

    private string $entityType;
    /** @var ?string[] */
    private ?array $ids = null;
    private ?SearchParams $searchParams = null;

    private function __construct() {}

    public function getEntityType(): string
    {
        return $this->entityType;
    }

    /**
     * @return string[]
     * @throws RuntimeException
     */
    public function getIds(): array
    {
        if (!$this->ids) {
            throw new RuntimeException("No IDs.");
        }

        return $this->ids;
    }

    public function getSearchParams(): SearchParams
    {
        if (!$this->searchParams) {
            throw new RuntimeException("No search params.");
        }

        return $this->searchParams;
    }

    public function hasIds(): bool
    {
        return !is_null($this->ids);
    }

    /**
     * @param string[] $ids
     */
    public static function createWithIds(string $entityType, array $ids): self
    {
        return self::fromRaw([
            'entityType' => $entityType,
            'ids' => $ids,
        ]);
    }

    public static function createWithSearchParams(string $entityType, SearchParams $searchParams): self
    {
        $entityType = self::assertValidEntityType($entityType);

        $obj = new self();

        $obj->entityType = $entityType;
        $obj->searchParams = $searchParams;

        return $obj;
    }

    /**
     * Create from raw params.
     *
     * @param array{
     *   entityType?: string,
     *   where?: array<int, array<string, mixed>>,
     *   ids?: ?string[],
     *   searchParams?: ?array<string, mixed>,
     * } $params
     * @throws RuntimeException
     * @throws InvalidArgumentException
     */
    public static function fromRaw(array $params, ?string $entityType = null): self
    {
        /** @var array<string, mixed> $params */

        $obj = new self();

        $passedEntityType = $entityType ?? $params['entityType'] ?? null;

        if ($passedEntityType === null || $passedEntityType === '') {
            throw new RuntimeException("No 'entityType'.");
        }

        $obj->entityType = self::assertValidEntityType($passedEntityType);

        $where = $params['where'] ?? null;
        $ids = $params['ids'] ?? null;

        $searchParams = $params['searchParams'] ?? $params['selectData'] ?? null;

        if ($where !== null && !is_array($where)) {
            throw new RuntimeException("Bad 'where'.");
        }

        if ($searchParams !== null && !is_array($searchParams)) {
            throw new RuntimeException("Bad 'searchParams'.");
        }

        if ($where !== null && $searchParams !== null) {
            $searchParams['where'] = $where;
        }

        if ($where !== null && $searchParams === null) {
            $searchParams = [
                'where' => $where,
            ];
        }

        if ($searchParams !== null) {
            if ($ids !== null) {
                throw new RuntimeException("Can't combine 'ids' and search params.");
            }
        } else if ($ids !== null) {
            $obj->ids = self::assertValidIds($ids);
        } else {
            throw new RuntimeException("Bad mass action params.");
        }

        if ($searchParams !== null) {
            $actualSearchParams = $searchParams;

            unset($actualSearchParams['select']);

            if (array_key_exists('where', $actualSearchParams) && $actualSearchParams['where'] !== null) {
                self::assertValidWhere($actualSearchParams['where']);
            }

            $obj->searchParams = SearchParams::fromRaw($actualSearchParams);
        }

        return $obj;
    }

    /**
     * @return void
     */
    public function __clone()
    {
        if ($this->searchParams) {
            $this->searchParams = clone $this->searchParams;
        }
    }

    /**
     * @return array{
     *   entityType: string,
     *   ids: ?string[],
     *   searchParams: string,
     * }
     */
    public function __serialize(): array
    {
        return [
            'entityType' => $this->entityType,
            'ids' => $this->ids,
            'searchParams' => serialize($this->searchParams),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        if (
            !array_key_exists('entityType', $data) ||
            !array_key_exists('ids', $data) ||
            !array_key_exists('searchParams', $data)
        ) {
            throw new RuntimeException("Invalid serialized mass action params.");
        }

        $entityType = self::assertValidEntityType($data['entityType']);

        $ids = $data['ids'];

        if ($ids !== null) {
            $ids = self::assertValidIds($ids);
        }

        $rawSearchParams = $data['searchParams'];

        if (!is_string($rawSearchParams) || $rawSearchParams === '') {
            throw new RuntimeException("Invalid serialized mass action params: bad 'searchParams'.");
        }

        set_error_handler(static fn (): bool => true);

        try {
            $searchParams = unserialize($rawSearchParams, [
                'allowed_classes' => [SearchParams::class],
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException(
                "Invalid serialized mass action params: bad 'searchParams'.",
                previous: $e
            );
        } finally {
            restore_error_handler();
        }

        if ($searchParams !== null && !$searchParams instanceof SearchParams) {
            throw new RuntimeException("Invalid serialized mass action params: bad 'searchParams'.");
        }

        if ($searchParams instanceof SearchParams) {
            try {
                $raw = $searchParams->getRaw();

                unset($raw['select']);

                if (array_key_exists('where', $raw) && $raw['where'] !== null) {
                    self::assertValidWhere($raw['where']);
                }

                $searchParams = SearchParams::fromRaw($raw);
            } catch (Throwable $e) {
                throw new RuntimeException(
                    "Invalid serialized mass action params: bad 'searchParams'.",
                    previous: $e
                );
            }
        }

        if (($ids === null) === ($searchParams === null)) {
            throw new RuntimeException(
                "Invalid serialized mass action params: must have either 'ids' or 'searchParams'."
            );
        }

        $this->entityType = $entityType;
        $this->ids = $ids;
        $this->searchParams = $searchParams;
    }

    /**
     * @internal
     * @throws RuntimeException
     */
    public static function fromSerializedRaw(string $raw): self
    {
        $decoded = base64_decode($raw, true);

        if ($decoded === false || $decoded === '') {
            throw new RuntimeException("Invalid serialized mass action params.");
        }

        set_error_handler(static fn (): bool => true);

        try {
            $params = unserialize($decoded, [
                'allowed_classes' => [self::class],
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException("Invalid serialized mass action params.", previous: $e);
        } finally {
            restore_error_handler();
        }

        if (!$params instanceof self) {
            throw new RuntimeException("Invalid serialized mass action params.");
        }

        return $params;
    }

    private static function assertValidEntityType(mixed $entityType): string
    {
        if (!is_string($entityType) || $entityType === '' || trim($entityType) !== $entityType) {
            throw new RuntimeException("Bad 'entityType'.");
        }

        return $entityType;
    }

    /**
     * @return non-empty-list<string>
     */
    private static function assertValidIds(mixed $ids): array
    {
        if (!is_array($ids) || $ids === [] || !array_is_list($ids)) {
            throw new RuntimeException("Bad 'ids'.");
        }

        $validated = [];

        foreach ($ids as $id) {
            if (!is_string($id) || $id === '' || trim($id) !== $id) {
                throw new RuntimeException("Bad 'ids'.");
            }

            $validated[] = $id;
        }

        return $validated;
    }

    private static function assertValidWhere(mixed $where, int $depth = 0): void
    {
        if ($depth > self::MAX_WHERE_DEPTH) {
            throw new RuntimeException("Bad 'where'.");
        }

        if (!is_array($where) || !array_is_list($where)) {
            throw new RuntimeException("Bad 'where'.");
        }

        foreach ($where as $item) {
            if (!is_array($item)) {
                throw new RuntimeException("Bad 'where'.");
            }

            $type = $item['type'] ?? null;

            if (!is_string($type) || $type === '') {
                throw new RuntimeException("Bad 'where'.");
            }

            $value = $item['value'] ?? null;

            if ($type === 'textFilter' || $type === 'primary') {
                if ($depth > 0 || !is_string($value) || $value === '') {
                    throw new RuntimeException("Bad 'where'.");
                }

                continue;
            }

            if ($type === 'bool') {
                if ($depth > 0 || !is_array($value) || $value === [] || !array_is_list($value)) {
                    throw new RuntimeException("Bad 'where'.");
                }

                foreach ($value as $boolFilter) {
                    if (!is_string($boolFilter) || $boolFilter === '') {
                        throw new RuntimeException("Bad 'where'.");
                    }
                }

                continue;
            }

            self::assertValidWhereItem($item);

            if (in_array($type, ['and', 'or', 'not', 'subQueryIn', 'subQueryNotIn'], true)) {
                self::assertValidWhere($value, $depth + 1);
            }
        }
    }

    /**
     * @param array<int|string, mixed> $item
     */
    private static function assertValidWhereItem(array $item): void
    {
        foreach (array_keys($item) as $key) {
            if (!is_string($key)) {
                throw new RuntimeException("Bad 'where'.");
            }
        }

        foreach (['attribute', 'field', 'timeZone'] as $stringKey) {
            if (array_key_exists($stringKey, $item) && $item[$stringKey] !== null && !is_string($item[$stringKey])) {
                throw new RuntimeException("Bad 'where'.");
            }
        }

        foreach (['dateTime', 'date'] as $boolKey) {
            if (array_key_exists($boolKey, $item) && $item[$boolKey] !== null && !is_bool($item[$boolKey])) {
                throw new RuntimeException("Bad 'where'.");
            }
        }

        /** @var array<string, mixed> $item */
        try {
            WhereItem::fromRaw($item);
        } catch (InvalidArgumentException | TypeError $e) {
            throw new RuntimeException("Bad 'where'.", previous: $e);
        }
    }
}
