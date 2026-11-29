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

namespace Espo\Hooks\Common;

use Espo\Core\Currency\ConfigDataProvider;
use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Entity;
use Espo\ORM\Repository\Option\SaveOptions;

/**
 * @implements BeforeSave<Entity>
 */
class CurrencyConverted implements BeforeSave
{
    public static int $order = 1;

    public function __construct(
        private ConfigDataProvider $configDataProvider,
        private Metadata $metadata,
    ) {}

    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        $fieldDefs = $this->metadata->get(['entityDefs', $entity->getEntityType(), 'fields'], []);

        foreach ($fieldDefs as $fieldName => $defs) {
            if (empty($defs['type']) || $defs['type'] !== FieldType::CURRENCY_CONVERTED) {
                continue;
            }

            $currencyFieldName = substr($fieldName, 0, -9);

            $currencyCurrencyFieldName = $currencyFieldName . 'Currency';

            if (
                !$entity->isAttributeChanged($currencyFieldName) &&
                !$entity->isAttributeChanged($currencyCurrencyFieldName) &&
                !$entity->isAttributeChanged($fieldName)
            ) {
                continue;
            }

            if (empty($fieldDefs[$currencyFieldName])) {
                continue;
            }

            if (!$entity->isNew() && !$entity->has($currencyFieldName)) {
                continue;
            }

            $value = $entity->get($currencyFieldName);

            if ($value === null || $value === '') {
                $entity->set($fieldName, null);

                continue;
            }

            if (!is_numeric($value)) {
                continue;
            }

            if (!$entity->isNew() && !$entity->has($currencyCurrencyFieldName)) {
                continue;
            }

            $currency = $entity->get($currencyCurrencyFieldName);

            if (!$currency || !is_string($currency)) {
                if ($entity->has($fieldName)) {
                    $entity->set($fieldName, null);
                }

                continue;
            }

            $defaultCurrency = $this->configDataProvider->getDefaultCurrency();

            $targetValue = (float) $value;

            if ($defaultCurrency !== $currency) {
                $currencyList = $this->configDataProvider->getCurrencyList();

                if ($currencyList !== [] && !in_array($currency, $currencyList, true)) {
                    $entity->set($fieldName, 0.0);

                    continue;
                }

                $rates = $this->configDataProvider->getCurrencyRates()->toAssoc();
                $defaultRate = $rates[$defaultCurrency] ?? 1.0;

                if (!is_finite($defaultRate) || $defaultRate <= 0.0) {
                    $entity->set($fieldName, null);

                    continue;
                }

                $currencyRate = $rates[$currency] ?? 1.0;

                if (!is_finite($currencyRate) || $currencyRate <= 0.0) {
                    $entity->set($fieldName, null);

                    continue;
                }

                $targetValue = $targetValue / $defaultRate * $currencyRate;

                $decimalPlaces = $this->configDataProvider->getDecimalPlaces() ?? 2;

                $targetValue = round($targetValue, $decimalPlaces);
            }

            $entity->set($fieldName, $targetValue);
        }
    }
}
