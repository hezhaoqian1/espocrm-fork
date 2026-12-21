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

namespace Espo\ORM;

use Doctrine\DBAL\Types\Types;
use Espo\ORM\DataLoader\EmptyLoader;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Defs\Params\EntityParam;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Entity\EmptyValue;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Relation\EmptyRelations;
use Espo\ORM\Relation\RDBRelations;
use Espo\ORM\Relation\Relations;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\ORM\Value\ValueAccessor;
use stdClass;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;
use Throwable;
use UnitEnum;

use const JSON_THROW_ON_ERROR;

class BaseEntity implements Entity
{
    /** @var string */
    protected $entityType;

    private bool $isNotNew = false;
    private bool $isSaved = false;
    private bool $isFetched = false;
    private bool $isBeingSaved = false;

    protected ?EntityManager $entityManager;
    private ?ValueAccessorFactory $valueAccessorFactory = null;
    private ?ValueAccessor $valueAccessor = null;
    protected Relations $relations;
    readonly private Loader $loader;

    /** @var array<string, bool> */
    private array $writtenMap = [];
    /** @var array<string, array<string, mixed>> */
    private array $attributesDefs = [];
    /** @var array<string, array<string, mixed>> */
    private array $relationsDefs = [];
    /** @var array<string, mixed> */
    private array $fetchedValuesContainer = [];
    /** @var array<string, mixed> */
    private array $valuesContainer = [];
    /** @var array<string, true>  */
    private array $clearedMap = [];

    private bool $isPartiallyLoaded = false;
    private bool $suppressPartialLoad = false;

    /**
     * An ID.
     */
    protected ?string $id = null;

    /**
     * @param array{
     *   attributes?: array<string, array<string, mixed>>,
     *   relations?: array<string, array<string, mixed>>,
     *   fields?: array<string, array<string, mixed>>
     * } $defs
     */
    public function __construct(
        string $entityType,
        array $defs,
        ?EntityManager $entityManager = null,
        ?ValueAccessorFactory $valueAccessorFactory = null,
        ?Relations $relations = null,
        ?Loader $loader = null,
    ) {
        $this->entityType = $entityType;
        $this->entityManager = $entityManager;

        $this->attributesDefs = $defs['attributes'] ?? $this->attributesDefs;
        $this->relationsDefs = $defs[EntityParam::RELATIONS] ?? $this->relationsDefs;

        $this->valueAccessorFactory = $valueAccessorFactory;

        if ($valueAccessorFactory) {
            $this->valueAccessor = $valueAccessorFactory->create($this);
        }

        $this->relations = $relations ?? new EmptyRelations();
        $this->loader = $loader ?? new EmptyLoader();
    }

    public function __clone(): void
    {
        $this->isBeingSaved = false;
        $this->valuesContainer = $this->cloneStateContainer($this->valuesContainer);
        $this->fetchedValuesContainer = $this->cloneStateContainer($this->fetchedValuesContainer);

        if ($this->valueAccessorFactory !== null) {
            $this->valueAccessor = $this->valueAccessorFactory->create($this);
        } elseif ($this->valueAccessor !== null) {
            $this->valueAccessor = null;
        }

        if ($this->relations instanceof RDBRelations) {
            $relations = clone $this->relations;
            $relations->setEntity($this);
            $relations->registerInMap($this);
            $this->relations = $relations;
        }
    }

    /**
     * Get an entity ID.
     */
    public function getId(): string
    {
        /** @var ?string $id */
        $id = $this->get(Attribute::ID);

        if ($id === null) {
            throw new RuntimeException("Entity ID is not set.");
        }

        if ($id === '') {
            throw new RuntimeException("Entity ID is empty.");
        }

        return $id;
    }

    public function hasId(): bool
    {
        return $this->id !== null;
    }

    /**
     * Clear an attribute value.
     */
    public function clear(string $attribute): void
    {
        unset($this->valuesContainer[$attribute]);

        $this->clearedMap[$attribute] = true;

        $this->resetRelationForAttribute($attribute);
    }

    /**
     * Reset all attributes (empty an entity).
     */
    public function reset(): void
    {
        $this->valuesContainer = [];
        $this->clearedMap = [];
        $this->isPartiallyLoaded = false;

        $this->relations->resetAll();
    }

    /**
     * Set an attribute value or multiple attribute values.
     *
     * Two usage options:
     * * `set(string $attribute, mixed $value)`
     * * `set(array|object $valueMap)`
     *
     * @param string|stdClass|array<string, mixed> $attribute
     * @param mixed $value
     */
    public function set($attribute, $value = new EmptyValue()): static
    {
        $arg = $attribute;

        /**
         * @var mixed $arg
         */

        if (is_array($arg) || is_object($arg)) {
            if (is_object($arg)) {
                $arg = get_object_vars($arg);
            }

            $this->populateFromArray($arg, false);

            return $this;
        }

        if (is_string($arg)) {
            $name = $arg;

            if ($value instanceof EmptyValue) {
                $value = null;
            }

            if ($name === Attribute::ID) {
                $this->id = $value;
            }

            if (!$this->hasAttribute($name)) {
                return $this;
            }

            $method = '_set' . ucfirst($name);

            if (method_exists($this, $method)) {
                $this->$method($value);

                return $this;
            }

            $this->populateFromArray([
                $name => $value,
            ]);

            return $this;
        }

        throw new InvalidArgumentException();
    }

    /**
     * Set multiple attributes.
     *
     * @param array<string, mixed>|stdClass $valueMap Values.
     * @since 8.1.0.
     */
    public function setMultiple(array|stdClass $valueMap): static
    {
        return $this->set($valueMap);
    }

    /**
     * Get an attribute value.
     *
     * @retrun mixed
     */
    public function get(string $attribute): mixed
    {
        if ($attribute === Attribute::ID) {
            return $this->id;
        }

        // Legacy.
        $method = '_get' . ucfirst($attribute);

        if (method_exists($this, $method)) {
            if ($this->isPartiallyLoaded && !$this->suppressPartialLoad) {
                $this->loadPartiallyLoaded();
            }

            return $this->$method();
        }

        if ($this->checkAttributeToFullyLoad($attribute)) {
            $this->loadPartiallyLoaded();
        }

        if ($this->hasAttribute($attribute) && $this->hasInContainer($attribute)) {
            return $this->getFromContainer($attribute);
        }

        return null;
    }

    /**
     * Set a value in the container. To be used wisely. Use `set` instead.
     */
    protected function setInContainer(string $attribute, mixed $value): void
    {
        $this->valuesContainer[$attribute] = $value;

        $this->writtenMap[$attribute] = true;
        unset($this->clearedMap[$attribute]);
    }

    /**
     * Not to be used. To be used internally for lazy-loading purpose.
     *
     * @internal
     * @since 9.1.0
     */
    protected function setInContainerNotWritten(string $attribute, mixed $value): void
    {
        $this->valuesContainer[$attribute] = $value;

        unset($this->writtenMap[$attribute]);
        unset($this->clearedMap[$attribute]);
    }

    protected function isAttributeCleared(string $attribute): bool
    {
        return isset($this->clearedMap[$attribute]);
    }

    protected function unsetAttributeCleared(string $attribute): void
    {
        unset($this->clearedMap[$attribute]);
    }

    /**
     * Whether an attribute is set in the container.
     */
    protected function hasInContainer(string $attribute): bool
    {
        return array_key_exists($attribute, $this->valuesContainer);
    }

    /**
     * Get a value from the container.
     */
    protected function getFromContainer(string $attribute): mixed
    {
        if (!$this->hasInContainer($attribute)) {
            return null;
        }

        $value = $this->valuesContainer[$attribute] ?? null;

        if ($value === null) {
            return null;
        }

        $type = $this->getAttributeType($attribute);

        if ($type === self::JSON_ARRAY) {
            return $this->cloneArray($value);
        }

        if ($type === self::JSON_OBJECT) {
            return $this->cloneObject($value);
        }

        return $value;
    }

    /**
     * whether an attribute is set in the fetched-container.
     */
    protected function hasInFetchedContainer(string $attribute): bool
    {
        return array_key_exists($attribute, $this->fetchedValuesContainer);
    }

    /**
     * Get a value from the fetched-container.
     */
    protected function getFromFetchedContainer(string $attribute): mixed
    {
        if (!$this->hasInFetchedContainer($attribute)) {
            return null;
        }

        $value = $this->fetchedValuesContainer[$attribute] ?? null;

        if ($value === null) {
            return null;
        }

        $type = $this->getAttributeType($attribute);

        if ($type === self::JSON_ARRAY) {
            return $this->cloneArray($value);
        }

        if ($type === self::JSON_OBJECT) {
            return $this->cloneObject($value);
        }

        return $value;
    }

    /**
     * Whether an attribute value is set.
     */
    public function has(string $attribute): bool
    {
        if ($attribute === Attribute::ID) {
            return (bool) $this->id;
        }

        // Legacy.
        $method = '_has' . ucfirst($attribute);

        if (method_exists($this, $method)) {
            if ($this->isPartiallyLoaded && !$this->suppressPartialLoad) {
                $this->loadPartiallyLoaded();
            }

            return (bool) $this->$method();
        }

        if ($this->checkAttributeToFullyLoad($attribute)) {
            $this->loadPartiallyLoaded();
        }

        return $this->hasInContainer($attribute);
    }

    /**
     * Whether a value object for a field can be gotten.
     */
    public function isValueObjectGettable(string $field): bool
    {
        if (!$this->valueAccessor) {
            throw new RuntimeException("No ValueAccessor.");
        }

        return $this->valueAccessor->isGettable($field);
    }

    /**
     * Get a value object for a field. NULL can be returned.
     */
    public function getValueObject(string $field): ?object
    {
        if (!$this->valueAccessor) {
            throw new RuntimeException("No ValueAccessor.");
        }

        return $this->valueAccessor->get($field);
    }

    /**
     * Set a value object for a field. NULL can be set.
     *
     * @throws RuntimeException
     */
    public function setValueObject(string $field, ?object $value): static
    {
        if (!$this->valueAccessor) {
            throw new RuntimeException("No ValueAccessor.");
        }

        $this->valueAccessor->set($field, $value);

        return $this;
    }

    private function populateFromArrayItem(string $attribute, mixed $value): void
    {
        $preparedValue = $this->prepareAttributeValue($attribute, $value);

        // Legacy.
        $method = '_set' . ucfirst($attribute);

        if (method_exists($this, $method)) {
            $this->$method($preparedValue);

            return;
        }

        $this->setInContainer($attribute, $preparedValue);

        $this->resetRelationForAttribute($attribute);
    }

    private function resetRelationForAttribute(string $attribute): void
    {
        $type = $this->getAttributeType($attribute);
        $isHasOneForeignId = $this->isAttributeHasOneForeignId($attribute);

        if (
            $type === AttributeType::FOREIGN_ID ||
            $isHasOneForeignId
            // @todo Move the logic for hasOne to Espo\Core\ORM\Entity ?
        ) {
            if (str_ends_with($attribute, 'Id')) {
                $this->relations->reset(substr($attribute, 0, -2));
            }

            if ($isHasOneForeignId) {
                $relation = $this->getAttributeParam($attribute, AttributeParam::RELATION);

                if (is_string($relation) && $relation !== '') {
                    $this->relations->reset($relation);
                }
            }
        } elseif ($type === AttributeType::FOREIGN_TYPE && str_ends_with($attribute, 'Type')) {
            $this->relations->reset(substr($attribute, 0, -4));
        }

        foreach ($this->relationsDefs as $relationName => $relationDefs) {
            if (($relationDefs[RelationParam::KEY] ?? null) === $attribute) {
                $this->relations->reset($relationName);
            }
        }
    }

    private function isAttributeHasOneForeignId(string $attribute): bool
    {
        $type = $this->getAttributeType($attribute);

        if ($type !== AttributeType::FOREIGN && $type !== AttributeType::VARCHAR) {
            return false;
        }

        $relation = $this->getAttributeParam($attribute, AttributeParam::RELATION);

        if (
            !is_string($relation) ||
            $relation === '' ||
            $this->getAttributeParam($attribute, AttributeParam::FOREIGN) !== Attribute::ID
        ) {
            return false;
        }

        if (str_ends_with($attribute, 'Id') && $relation === substr($attribute, 0, -2)) {
            return true;
        }

        if ($this->getRelationType($relation) !== self::HAS_ONE) {
            return false;
        }

        return in_array($attribute, $this->getHasOneForeignIdAttributeList($relation), true);
    }

    protected function prepareAttributeValue(string $attribute, mixed $value): mixed
    {
        if (is_null($value)) {
            return null;
        }

        $attributeType = $this->getAttributeType($attribute);

        if (
            $attributeType === self::VARCHAR &&
            $this->getAttributeParam($attribute, AttributeParam::DB_TYPE) === Types::DECIMAL
        ) {
            return $this->prepareAttributeValueDecimal($attribute, $value);
        }

        if ($attributeType === self::FOREIGN) {
            $attributeType = $this->getForeignAttributeType($attribute) ?? $attributeType;
        }

        switch ($attributeType) {
            case self::VARCHAR:
            case self::TEXT:
                if (is_object($value)) {
                    // Prevents an error.
                    // @todo Remove in v11.0.
                    return 'Object';
                }

                if (is_array($value)) {
                    // Prevents an error.
                    // @todo Remove in v11.0.
                    return 'Array';
                }

                return strval($value);

            case self::BOOL:
                return ($value === 1 || $value === '1' || $value === true || $value === 'true');

            case self::INT:
                return intval($value);

            case self::FLOAT:
                return floatval($value);

            case self::JSON_ARRAY:
                return $this->prepareArrayAttributeValue($value);

            case self::JSON_OBJECT:
                return $this->prepareObjectAttributeValue($value);

            default:
                break;
        }

        return $value;
    }

    /**
     * @param mixed $value
     * @return mixed[]|null
     */
    private function prepareArrayAttributeValue($value): ?array
    {
        if (is_string($value)) {
            $preparedValue = json_decode($value);

            if (!is_array($preparedValue)) {
                return null;
            }

            return $preparedValue;
        }

        if (!is_array($value)) {
            return null;
        }

        return $this->cloneArray($value);
    }

    /**
     * @param mixed $value
     */
    private function prepareObjectAttributeValue($value): ?stdClass
    {
        if (is_string($value)) {
            $preparedValue = json_decode($value);

            if (!$preparedValue instanceof stdClass) {
                return null;
            }

            return $preparedValue;
        }

        $preparedValue = $value;

        if (is_array($value)) {
            if ($value === []) {
                return (object) [];
            }

            $preparedValue = json_decode(json_encode($value, JSON_THROW_ON_ERROR));

            if ($preparedValue instanceof stdClass) {
                return $preparedValue;
            }
        }

        if (!$preparedValue instanceof stdClass) {
            return null;
        }

        return $this->cloneObject($preparedValue);
    }

    private function getForeignAttributeType(string $attribute): ?string
    {
        if (!$this->entityManager) {
            return null;
        }

        $defs = $this->entityManager->getDefs();

        $entityDefs = $defs->getEntity($this->entityType);

        // This should not be removed for compatibility reasons.
        if (!$entityDefs->hasAttribute($attribute)) {
            return null;
        }

        $relation = $entityDefs->getAttribute($attribute)->getParam(AttributeParam::RELATION);
        $foreign = $entityDefs->getAttribute($attribute)->getParam(AttributeParam::FOREIGN);

        if (!$relation) {
            return null;
        }

        if (!$foreign) {
            return null;
        }

        if (!is_string($foreign)) {
            return self::VARCHAR;
        }

        if (!$entityDefs->getRelation($relation)->hasForeignEntityType()) {
            return null;
        }

        $entityType = $entityDefs->getRelation($relation)->getForeignEntityType();

        if (!$defs->hasEntity($entityType)) {
            return null;
        }

        $foreignEntityDefs = $defs->getEntity($entityType);

        if (!$foreignEntityDefs->hasAttribute($foreign)) {
            return null;
        }

        return $foreignEntityDefs->getAttribute($foreign)->getType();
    }

    /**
     * Whether an entity is new.
     */
    public function isNew(): bool
    {
        return !$this->isNotNew;
    }

    /**
     * Set as not new. Meaning the entity is fetched or already saved.
     */
    public function setAsNotNew(): void
    {
        $this->isNotNew = true;
    }

    /**
     * Whether an entity has been saved. An entity can be already saved but not yet set as not-new.
     * To prevent inserting second time if save is called in an after-save hook.
     */
    public function isSaved(): bool
    {
        return $this->isSaved;
    }

    /**
     * Set as saved.
     */
    public function setAsSaved(): void
    {
        $this->isSaved = true;
    }

    /**
     * Get an entity type.
     */
    public final function getEntityType(): string
    {
        return $this->entityType;
    }

    /**
     * Whether an entity type has an attribute defined.
     */
    public function hasAttribute(string $attribute): bool
    {
        return isset($this->attributesDefs[$attribute]);
    }

    /**
     * Whether an entity type has a relation defined.
     */
    public function hasRelation(string $relation): bool
    {
        return isset($this->relationsDefs[$relation]);
    }

    /**
     * Get attribute list defined for an entity type.
     */
    public function getAttributeList(): array
    {
        return array_keys($this->attributesDefs);
    }

    /**
     * Get relation list defined for an entity type.
     */
    public function getRelationList(): array
    {
        return array_keys($this->relationsDefs);
    }

    /**
     * Get values.
     *
     * If the entity is partially loaded and the value is not set, the attribute will be omitted.
     */
    public function getValueMap(): stdClass
    {
        $map = [];

        if (isset($this->id)) {
            $map[Attribute::ID] = $this->id;
        }

        $wasPartiallyLoaded = $this->isPartiallyLoaded;
        $initialLoadedMap = $wasPartiallyLoaded ?
            array_fill_keys(array_keys($this->valuesContainer), true) :
            null;
        $previousSuppress = $this->suppressPartialLoad;

        if ($wasPartiallyLoaded) {
            $this->suppressPartialLoad = true;
        }

        try {
            foreach ($this->getAttributeList() as $attribute) {
                if ($attribute === Attribute::ID) {
                    continue;
                }

                if ($wasPartiallyLoaded && !isset($initialLoadedMap[$attribute])) {
                    continue;
                }

                if ($this->has($attribute)) {
                    $map[$attribute] = $this->get($attribute);
                }
            }
        } finally {
            $this->suppressPartialLoad = $previousSuppress;
        }

        return (object) $map;
    }

    /**
     * Get an attribute type.
     */
    public function getAttributeType(string $attribute): ?string
    {
        if (!isset($this->attributesDefs[$attribute])) {
            return null;
        }

        return $this->attributesDefs[$attribute][AttributeParam::TYPE] ?? null;
    }

    /**
     * Get a relation type.
     */
    public function getRelationType(string $relation): ?string
    {
        if (!isset($this->relationsDefs[$relation])) {
            return null;
        }

        return $this->relationsDefs[$relation][RelationParam::TYPE] ?? null;
    }

    /**
     * Get an attribute parameter.
     *
     * @return mixed
     */
    public function getAttributeParam(string $attribute, string $name)
    {
        if (!isset($this->attributesDefs[$attribute])) {
            return null;
        }

        return $this->attributesDefs[$attribute][$name] ?? null;
    }

    /**
     * Get a relation parameter.
     *
     * @return mixed
     */
    public function getRelationParam(string $relation, string $name)
    {
        if (!isset($this->relationsDefs[$relation])) {
            return null;
        }

        return $this->relationsDefs[$relation][$name] ?? null;
    }

    /**
     * Whether is fetched from DB.
     */
    public function isFetched(): bool
    {
        return $this->isFetched;
    }
    /**
     * Whether an attribute was changed (since syncing with DB).
     */
    public function isAttributeChanged(string $name): bool
    {
        if (!$this->has($name)) {
            return false;
        }

        if (!$this->hasFetched($name)) {
            return true;
        }

        /** @var string $type */
        $type = $this->getAttributeType($name);

        return !Util::areValuesEqual(
            type: $type,
            v1: $this->get($name),
            v2: $this->getFetched($name),
            isUnordered: $this->getAttributeParam($name, 'isUnordered') ?? false,
        );
    }

    /**
     * Whether an attribute was written (since syncing with DB) regardless of being changed.
     */
    public function isAttributeWritten(string $name): bool
    {
        return $this->writtenMap[$name] ?? false;
    }

    /**
     * Set a fetched value for a specific attribute.
     */
    public function setFetched(string $attribute, $value): static
    {
        $preparedValue = $this->prepareAttributeValue($attribute, $value);

        $this->fetchedValuesContainer[$attribute] = $preparedValue;

        return $this;
    }

    /**
     * Get a fetched value of a specific attribute.
     *
     * @return mixed
     */
    public function getFetched(string $attribute)
    {
        if ($attribute === Attribute::ID) {
            return $this->id;
        }

        $this->prepareFetched($attribute);

        if ($this->hasInFetchedContainer($attribute)) {
            return $this->getFromFetchedContainer($attribute);
        }

        return null;
    }

    /**
     * Whether a fetched value is set for a specific attribute.
     */
    public function hasFetched(string $attribute): bool
    {
        if ($attribute === Attribute::ID) {
            return !is_null($this->id);
        }

        $this->prepareFetched($attribute);

        return $this->hasInFetchedContainer($attribute);
    }

    /**
     * Clear all set fetched values.
     */
    public function resetFetchedValues(): void
    {
        $this->fetchedValuesContainer = [];
    }

    /**
     * Copy all current values to fetched values. All current attribute values will be set as those
     * that are fetched from DB.
     */
    public function updateFetchedValues(): void
    {
        $this->fetchedValuesContainer = $this->valuesContainer;

        foreach ($this->fetchedValuesContainer as $attribute => $value) {
            $this->setFetched($attribute, $value);
        }

        $this->writtenMap = [];
    }

    /**
     * Set as partially loaded. For internal use.
     *
     * @internal
     * @since 9.0.0
     */
    public function setAsPartiallyLoaded(): void
    {
        $this->isPartiallyLoaded = true;

        $this->clearedMap = [];
    }

    /**
     * Set as not partially loaded. For internal use.
     *
     * @internal
     * @since 10.2.0
     */
    public function setAsNotPartiallyLoaded(): void
    {
        $this->isPartiallyLoaded = false;

        $this->clearedMap = [];
    }

    /**
     * Whether an attribute is currently loaded in this entity's container without triggering partial loading.
     *
     * @internal
     */
    public function hasLoadedAttribute(string $attribute): bool
    {
        if ($attribute === Attribute::ID) {
            return $this->id !== null;
        }

        return $this->hasInContainer($attribute);
    }

    /**
     * Get a currently loaded attribute value directly from the container without triggering
     * partial loading or computed fallback getters.
     *
     * @internal
     */
    public function getLoadedAttributeValue(string $attribute): mixed
    {
        if ($attribute === Attribute::ID) {
            return $this->id;
        }

        return $this->getFromContainer($attribute);
    }

    /**
     * Whether an attribute's fetched value is currently loaded without triggering partial loading.
     *
     * @internal
     */
    public function hasLoadedFetchedAttribute(string $attribute): bool
    {
        if ($attribute === Attribute::ID) {
            return $this->id !== null;
        }

        return $this->hasInFetchedContainer($attribute);
    }

    /**
     * Restore a loaded attribute value without marking it as written by the caller.
     *
     * @internal
     */
    public function restoreLoadedAttributeNotWritten(string $attribute, mixed $value): void
    {
        if (!$this->hasAttribute($attribute)) {
            return;
        }

        $preparedValue = $this->prepareAttributeValue($attribute, $value);

        $this->setInContainerNotWritten($attribute, $preparedValue);
        $this->resetRelationForAttribute($attribute);
    }

    /**
     * Unload an attribute from both current and fetched containers without marking it as explicitly cleared.
     *
     * @internal
     */
    public function clearLoadedAttributeAndFetched(string $attribute): void
    {
        unset($this->valuesContainer[$attribute]);
        unset($this->fetchedValuesContainer[$attribute]);
        unset($this->writtenMap[$attribute]);
        unset($this->clearedMap[$attribute]);

        $this->resetRelationForAttribute($attribute);
    }

    /**
     * Unload an attribute from the fetched container without touching current container values.
     *
     * @internal
     */
    public function unsetLoadedFetchedAttribute(string $attribute): void
    {
        unset($this->fetchedValuesContainer[$attribute]);
    }

    /**
     * Get foreign ID attribute names defined for a HAS_ONE relation (including noJoin: true VARCHAR).
     *
     * @internal
     * @return string[]
     */
    public function getHasOneForeignIdAttributeList(string $relation): array
    {
        $list = [];

        foreach (array_keys($this->attributesDefs) as $attribute) {
            $type = $this->getAttributeType($attribute);

            if (
                ($type === AttributeType::FOREIGN || $type === AttributeType::VARCHAR) &&
                $this->getAttributeParam($attribute, AttributeParam::RELATION) === $relation &&
                $this->getAttributeParam($attribute, AttributeParam::FOREIGN) === Attribute::ID
            ) {
                $list[] = $attribute;
            }
        }

        if (count($list) > 1) {
            $nameAttribute = $relation . 'Name';
            $filtered = array_values(array_filter(
                $list,
                static fn (string $attribute): bool => $attribute !== $nameAttribute
            ));

            if ($filtered !== []) {
                return $filtered;
            }
        }

        return $list;
    }

    /**
     * Whether a HAS_ONE relation's foreign ID attribute was explicitly cleared via `clear()`
     * or explicitly written to `null` via `set()`.
     *
     * @internal
     */
    public function hasClearedHasOneRelation(string $relation): bool
    {
        $idAttributes = $this->getHasOneForeignIdAttributeList($relation);

        if ($idAttributes === []) {
            $idAttributes = [$relation . 'Id'];
        }

        $hasCleared = false;

        foreach ($idAttributes as $attribute) {
            if (
                !isset($this->clearedMap[$attribute]) &&
                $this->hasInContainer($attribute) &&
                $this->valuesContainer[$attribute] !== null
            ) {
                return false;
            }

            if (isset($this->clearedMap[$attribute])) {
                $hasCleared = true;

                continue;
            }

            if (
                $this->isAttributeWritten($attribute) &&
                $this->hasInContainer($attribute) &&
                $this->valuesContainer[$attribute] === null
            ) {
                $hasCleared = true;
            }
        }

        return $hasCleared;
    }

    /**
     * Is partially loaded.
     *
     * @internal
     * @since 10.2.0
     */
    public function isPartiallyLoaded(): bool
    {
        return $this->isPartiallyLoaded;
    }

    /**
     * Ensure is fully loaded.
     *
     * @internal
     * @since 10.2.0
     */
    public function ensureFullyLoaded(): void
    {
        if (!$this->isPartiallyLoaded || $this->suppressPartialLoad) {
            return;
        }

        $this->loadPartiallyLoaded();
    }

    /**
     * Set an entity as fetched. All current attribute values will be set as those that are fetched
     * from DB.
     */
    public function setAsFetched(): void
    {
        $this->isFetched = true;

        $this->setAsNotNew();

        $this->updateFetchedValues();
    }

    /**
     * Whether an entity is being saved.
     */
    public function isBeingSaved(): bool
    {
        return $this->isBeingSaved;
    }

    public function setAsBeingSaved(): void
    {
        $this->isBeingSaved = true;
    }

    public function setAsNotBeingSaved(): void
    {
        $this->isBeingSaved = false;
    }

    /**
     * Capture persistence state for transactional rollback restoration.
     *
     * @internal
     * @return array{
     *     isNotNew: bool,
     *     isSaved: bool,
     *     isFetched: bool,
     *     isPartiallyLoaded: bool,
     *     id: ?string,
     *     valuesContainer: array<string, mixed>,
     *     fetchedValuesContainer: array<string, mixed>,
     *     writtenMap: array<string, bool>,
     *     clearedMap: array<string, true>,
     *     relationsSetData: ?array<string, ?Entity>,
     * }
     */
    public function captureSaveState(): array
    {
        return [
            'isNotNew' => $this->isNotNew,
            'isSaved' => $this->isSaved,
            'isFetched' => $this->isFetched,
            'isPartiallyLoaded' => $this->isPartiallyLoaded,
            'id' => $this->id,
            'valuesContainer' => $this->cloneStateContainer($this->valuesContainer),
            'fetchedValuesContainer' => $this->cloneStateContainer($this->fetchedValuesContainer),
            'writtenMap' => $this->writtenMap,
            'clearedMap' => $this->clearedMap,
            'relationsSetData' => $this->relations instanceof RDBRelations ?
                $this->relations->captureSetData() :
                null,
        ];
    }

    /**
     * Restore persistence state captured before a rolled-back save.
     *
     * @internal
     * @param array{
     *     isNotNew: bool,
     *     isSaved: bool,
     *     isFetched: bool,
     *     isPartiallyLoaded: bool,
     *     id: ?string,
     *     valuesContainer: array<string, mixed>,
     *     fetchedValuesContainer: array<string, mixed>,
     *     writtenMap: array<string, bool>,
     *     clearedMap: array<string, true>,
     *     relationsSetData?: ?array<string, ?Entity>,
     * } $state
     */
    public function restoreSaveState(array $state): void
    {
        $this->isNotNew = $state['isNotNew'];
        $this->isSaved = $state['isSaved'];
        $this->isFetched = $state['isFetched'];
        $this->isPartiallyLoaded = $state['isPartiallyLoaded'];
        $this->id = $state['id'];
        $this->valuesContainer = $this->cloneStateContainer($state['valuesContainer']);
        $this->fetchedValuesContainer = $this->cloneStateContainer($state['fetchedValuesContainer']);
        $this->writtenMap = $state['writtenMap'];
        $this->clearedMap = $state['clearedMap'];

        $relationsSetData = $state['relationsSetData'] ?? null;

        if ($this->relations instanceof RDBRelations && $relationsSetData !== null) {
            $this->relations->restoreSetData($relationsSetData);
        } else {
            $this->relations->resetAll();
        }
    }

    /**
     * Invalidate cached loaded relation data without discarding staged set-relation assignments
     * or entity attributes.
     *
     * @internal
     */
    public function clearLoadedRelations(): void
    {
        if ($this->relations instanceof RDBRelations) {
            $this->relations->clearLoadedData();

            return;
        }

        $this->relations->resetAll();
    }

    /**
     * @param array<string, mixed> $container
     * @return array<string, mixed>
     */
    private function cloneStateContainer(array $container): array
    {
        $copy = [];

        foreach ($container as $key => $value) {
            $copy[$key] = $this->cloneStateValue($value);
        }

        return $copy;
    }

    private function cloneStateValue(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $copy = (object) [];

            foreach (get_object_vars($value) as $key => $item) {
                $copy->$key = $this->cloneStateValue($item);
            }

            return $copy;
        }

        if (is_array($value)) {
            $copy = [];

            foreach ($value as $key => $item) {
                $copy[$key] = $this->cloneStateValue($item);
            }

            return $copy;
        }

        if ($value instanceof UnitEnum) {
            return $value;
        }

        if (is_object($value)) {
            return (new ReflectionClass($value))->isCloneable() ? clone $value : $value;
        }

        return $value;
    }

    /**
     * Set defined default values.
     */
    public function populateDefaults(): void
    {
        foreach ($this->attributesDefs as $attribute => $defs) {
            if (!array_key_exists(AttributeParam::DEFAULT, $defs)) {
                continue;
            }

            $wasSet = $this->hasInContainer($attribute);

            $this->setInContainer($attribute, $defs[AttributeParam::DEFAULT]);

            $this->writtenMap[$attribute] = $wasSet;
        }
    }

    /**
     * Clone an array value.
     *
     * @param mixed[]|null $value
     * @return mixed[]
     */
    protected function cloneArray(?array $value): ?array
    {
        if ($value === null) {
            return null;
        }

        $toClone = false;

        foreach ($value as $item) {
            if (is_object($item) || is_array($item)) {
                $toClone = true;

                break;
            }
        }

        if (!$toClone) {
            return $value;
        }

        $copy = [];

        /** @var array<int, stdClass|mixed[]|scalar|null> $value */

        foreach ($value as $i => $item) {
            if (is_object($item)) {
                $copy[$i] = $this->cloneObject($item);

                continue;
            }

            if (is_array($item)) {
                if (!array_is_list($item)) {
                    $copy[$i] = $this->cloneObject((object) $item);

                    continue;
                }

                $copy[$i] = $this->cloneArray($item);

                continue;
            }

            $copy[$i] = $item;
        }

        return $copy;
    }

    /**
     * Clone an object value.
     */
    protected function cloneObject(?stdClass $value): ?stdClass
    {
        if ($value === null) {
            return null;
        }

        $copy = (object) [];

        foreach (get_object_vars($value) as $key => $item) {
            /** @var stdClass|mixed[]|scalar|null $item */

            if (is_object($item)) {
                $copy->$key = $this->cloneObject($item);

                continue;
            }

            if (is_array($item)) {
                $copy->$key = $this->cloneArray($item);

                continue;
            }

            $copy->$key = $item;
        }

        return $copy;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function populateFromArray(array $data, bool $onlyAccessible = true): void
    {
        foreach ($this->getAttributeList() as $attribute) {
            if (!array_key_exists($attribute, $data)) {
                continue;
            }

            if ($attribute === Attribute::ID) {
                $this->id = $data[$attribute];

                continue;
            }

            // @todo Revise. To remove?
            if ($onlyAccessible && $this->getAttributeParam($attribute, 'notAccessible')) {
                continue;
            }

            $value = $data[$attribute];

            $this->populateFromArrayItem($attribute, $value);
        }
    }

    /**
     * @return array<string, true>
     */
    protected function getPartialLoadClearedMap(): array
    {
        return $this->clearedMap;
    }

    private function checkAttributeToFullyLoad(string $attribute): bool
    {
        if ($this->suppressPartialLoad) {
            return false;
        }

        if (
            $this->getAttributeType($attribute) !== self::FOREIGN &&
            $this->getAttributeParam($attribute, AttributeParam::NOT_STORABLE) &&
            $this->getAttributeParam($attribute, 'select') === null
        ) {
            return false;
        }

        return
            !$this->isNew() &&
            $this->isPartiallyLoaded &&
            $this->hasAttribute($attribute) &&
            !$this->hasInContainer($attribute) &&
            !($this->getPartialLoadClearedMap()[$attribute] ?? false);
    }

    private function checkAttributeFetchedToFullyLoad(string $attribute): bool
    {
        if ($this->suppressPartialLoad) {
            return false;
        }

        if (
            $this->getAttributeType($attribute) !== self::FOREIGN &&
            $this->getAttributeParam($attribute, AttributeParam::NOT_STORABLE) &&
            $this->getAttributeParam($attribute, 'select') === null
        ) {
            return false;
        }

        return
            !$this->isNew() &&
            $this->isPartiallyLoaded &&
            $this->hasAttribute($attribute) &&
            !$this->hasInFetchedContainer($attribute);
    }

    /**
     * Fully load the entity. Cleared attributes are skipped which establishes access control filtering
     * with `clear` – after clearing attributes won't be re-loaded.
     */
    private function loadPartiallyLoaded(): void
    {
        $previous = $this->isPartiallyLoaded;
        $clearedSnapshot = $this->clearedMap;
        $writtenSnapshot = $this->writtenMap;
        $partialLoadClearedMap = $this->getPartialLoadClearedMap();
        $stagedRelationsSetData = $this->relations instanceof RDBRelations ?
            $this->relations->captureSetData() :
            null;

        $this->isPartiallyLoaded = false;

        try {
            $this->loader->load($this, $partialLoadClearedMap);
        } catch (Throwable $e) {
            $this->isPartiallyLoaded = $previous;

            throw $e;
        } finally {
            $this->writtenMap = $writtenSnapshot;

            if ($clearedSnapshot !== []) {
                $this->clearedMap = array_merge($this->clearedMap, $clearedSnapshot);
            }

            if (
                $this->relations instanceof RDBRelations &&
                $stagedRelationsSetData !== null &&
                $stagedRelationsSetData !== []
            ) {
                $this->relations->restoreSetData($stagedRelationsSetData, clearLoadedData: false);
            }
        }
    }

    private function prepareAttributeValueDecimal(string $attribute, mixed $value): ?string
    {
        if (!is_scalar($value) || !is_numeric($value)) {
            return null;
        }

        if (is_float($value) && !is_finite($value)) {
            return null;
        }

        $rawScale = $this->getAttributeParam($attribute, AttributeParam::SCALE);
        $hasScale = is_int($rawScale) && $rawScale >= 0;
        $scale = $hasScale ? $rawScale : 0;

        $normalized = $this->normalizeDecimalString(
            is_float($value) ? (string) $value : trim((string) $value, " \t\n\r\v\f")
        );

        if ($normalized === null) {
            return null;
        }

        if ($hasScale) {
            $parts = explode('.', $normalized, 2);

            $left = $parts[0];
            $right = rtrim($parts[1] ?? '', '0');

            if ($scale > 0) {
                if (strlen($right) < $scale) {
                    $right = str_pad($right, $scale, '0');
                }

                $normalized = $left . '.' . $right;
            } else {
                $normalized = $right !== '' ? ($left . '.' . $right) : $left;
            }
        }

        return $normalized;
    }

    private function normalizeDecimalString(string $value): ?string
    {
        if ($value === '' || str_contains($value, "\0")) {
            return null;
        }

        if (stripos($value, 'e') === false) {
            if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?\z/', $value, $m)) {
                return null;
            }

            $sign = $m[1] === '-' ? '-' : '';
            $intPart = $m[2];
            $fracPart = $m[3] ?? '';

            if ($intPart === '' && $fracPart === '') {
                return null;
            }

            if (ltrim($intPart . $fracPart, '0') === '') {
                $sign = '';
            }

            $intPart = ltrim($intPart, '0');
            $intPart = $intPart === '' ? '0' : $intPart;

            return $fracPart !== '' ?
                ($sign . $intPart . '.' . $fracPart) :
                ($sign . $intPart);
        }

        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?[eE]([+-]?\d+)\z/', $value, $m)) {
            return null;
        }

        $sign = $m[1] === '-' ? '-' : '';
        $intPart = $m[2];
        $fracPart = $m[3];

        if ($intPart === '' && $fracPart === '') {
            return null;
        }

        $digits = $intPart . $fracPart;

        if (ltrim($digits, '0') === '') {
            return '0';
        }

        $exp = (int) $m[4];

        if ($exp > 1000 || $exp < -1000) {
            return null;
        }

        $decimalPos = strlen($intPart) + $exp;

        if ($decimalPos <= 0) {
            $right = rtrim(str_repeat('0', -$decimalPos) . $digits, '0');

            return $right !== '' ? ($sign . '0.' . $right) : '0';
        }

        if ($decimalPos >= strlen($digits)) {
            $left = ltrim($digits . str_repeat('0', $decimalPos - strlen($digits)), '0');

            return $left !== '' ? ($sign . $left) : '0';
        }

        $left = ltrim(substr($digits, 0, $decimalPos), '0');
        $left = $left === '' ? '0' : $left;
        $right = rtrim(substr($digits, $decimalPos), '0');

        return $right !== '' ? ($sign . $left . '.' . $right) : ($sign . $left);
    }

    private function prepareFetched(string $attribute): void
    {
        if (!$this->checkAttributeFetchedToFullyLoad($attribute)) {
            return;
        }

        $this->loadPartiallyLoaded();
    }
}
