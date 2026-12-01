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

namespace Espo\Tools\Currency\Conversion;

use Doctrine\DBAL\Types\Types;
use DivisionByZeroError;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Currency\CalculatorUtil;
use Espo\Core\Currency\Converter;
use Espo\Core\Currency\Rates;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Field\Currency;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Defs\Params\FieldParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Type\AttributeType;
use InvalidArgumentException;
use LogicException;

/**
 * @implements EntityConverter<CoreEntity>
 */
class DefaultEntityConverter implements EntityConverter
{
    private const int DEFAULT_DECIMAL_PRECISION = 13;
    private const int DEFAULT_DECIMAL_SCALE = 4;

    public function __construct(
        private Converter $converter,
        private EntityManager $entityManager,
        private Metadata $metadata,
        private Acl $acl
    ) {}

    /**
     * @param CoreEntity $entity
     */
    public function convert(Entity $entity, string $targetCurrency, Rates $rates): void
    {
        $entityType = $entity->getEntityType();
        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entityType);
        $isNew = $entity->isNew();

        /** @var array<string, Currency> $convertedMap */
        $convertedMap = [];

        foreach ($this->getFieldList($entityType, $isNew) as $field) {
            $disabled = $entityDefs->getField($field)->getParam('conversionDisabled');

            if ($disabled) {
                continue;
            }

            try {
                $value = $entity->getValueObject($field);
            } catch (InvalidArgumentException $e) {
                throw new BadRequest($e->getMessage(), previous: $e);
            }

            if (!$value) {
                continue;
            }

            if (!$value instanceof Currency) {
                throw new LogicException();
            }

            $sourceCurrency = $value->getCode();

            if ($targetCurrency === $sourceCurrency) {
                continue;
            }

            if (!$rates->hasRate($sourceCurrency)) {
                throw new BadRequest("No currency rate for '{$sourceCurrency}'.");
            }

            if (!$rates->hasRate($targetCurrency)) {
                throw new BadRequest("No currency rate for '{$targetCurrency}'.");
            }

            $sourceRate = $rates->getRate($sourceCurrency);
            $targetRate = $rates->getRate($targetCurrency);

            if (!is_finite($sourceRate) || $sourceRate <= 0.0) {
                throw new BadRequest("Invalid currency rate for '{$sourceCurrency}'.");
            }

            if (!is_finite($targetRate) || $targetRate <= 0.0) {
                throw new BadRequest("Invalid currency rate for '{$targetCurrency}'.");
            }

            try {
                $convertedValue = $this->converter->convertWithRates($value, $targetCurrency, $rates);
                $convertedValue = $this->normalizeAndAssertStorageBounds($entityDefs, $field, $convertedValue);
            } catch (InvalidArgumentException | DivisionByZeroError $e) {
                throw new BadRequest($e->getMessage(), previous: $e);
            }

            $convertedMap[$field] = $convertedValue;
        }

        foreach ($convertedMap as $field => $convertedValue) {
            $entity->setValueObject($field, $convertedValue);
        }
    }

    /**
     * @throws BadRequest
     */
    private function normalizeAndAssertStorageBounds(
        EntityDefs $entityDefs,
        string $field,
        Currency $convertedValue,
    ): Currency {
        if (!$entityDefs->hasAttribute($field)) {
            return $convertedValue;
        }

        $fieldDefs = $entityDefs->getField($field);
        $attrDefs = $entityDefs->getAttribute($field);

        $isDecimal =
            (bool) $fieldDefs->getParam(FieldParam::DECIMAL) ||
            $attrDefs->getParam(AttributeParam::DB_TYPE) === Types::DECIMAL;

        if ($isDecimal) {
            $rawPrecision = $attrDefs->getParam(AttributeParam::PRECISION)
                ?? $fieldDefs->getParam(FieldParam::PRECISION)
                ?? self::DEFAULT_DECIMAL_PRECISION;
            $rawScale = $attrDefs->getParam(AttributeParam::SCALE)
                ?? $fieldDefs->getParam(FieldParam::SCALE)
                ?? self::DEFAULT_DECIMAL_SCALE;

            $precision = is_numeric($rawPrecision) ? (int) $rawPrecision : self::DEFAULT_DECIMAL_PRECISION;
            $scale = is_numeric($rawScale) ? (int) $rawScale : self::DEFAULT_DECIMAL_SCALE;
            $effectiveScale = max(0, $scale);
            $maxIntegerDigits = max(0, $precision - $effectiveScale);

            $rounded = CalculatorUtil::round($convertedValue->getAmountAsString(), $effectiveScale);

            if (str_starts_with($rounded, '-') && ltrim($rounded, '-0.') === '') {
                $rounded = substr($rounded, 1);
            }

            if (!is_numeric($rounded)) {
                throw new BadRequest("Converted currency amount for '{$field}' is invalid.");
            }

            $unsigned = ltrim($rounded, '+-');
            $dotPos = strpos($unsigned, '.');
            $intPart = $dotPos === false ? $unsigned : substr($unsigned, 0, $dotPos);
            $intPart = ltrim($intPart, '0');

            if (strlen($intPart) > $maxIntegerDigits) {
                throw new BadRequest("Converted currency amount for '{$field}' is out of range.");
            }

            return Currency::create($rounded, $convertedValue->getCode());
        }

        if ($attrDefs->getType() === AttributeType::FLOAT && !is_finite($convertedValue->getAmount())) {
            throw new BadRequest("Converted currency amount for '{$field}' is out of range.");
        }

        return $convertedValue;
    }

    /**
     * @return string[]
     */
    private function getFieldList(string $entityType, bool $isNew): array
    {
        $resultList = [];

        $fieldDefsList = $this->entityManager
            ->getDefs()
            ->getEntity($entityType)
            ->getFieldList();

        foreach ($fieldDefsList as $fieldDefs) {
            $field = $fieldDefs->getName();
            $type = $fieldDefs->getType();

            if ($type !== FieldType::CURRENCY) {
                continue;
            }

            if (
                $fieldDefs->getParam('notStorable') ||
                $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'notStorable'])
            ) {
                continue;
            }

            if (
                !$isNew &&
                (
                    $fieldDefs->getParam('readOnlyAfterCreate') ||
                    $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'readOnlyAfterCreate'])
                )
            ) {
                continue;
            }

            if (
                !$this->acl->checkField($entityType, $field, Table::ACTION_EDIT) ||
                !$this->acl->checkField($entityType, $field, Table::ACTION_READ)
            ) {
                continue;
            }

            $resultList[] = $field;
        }

        return $resultList;
    }
}
