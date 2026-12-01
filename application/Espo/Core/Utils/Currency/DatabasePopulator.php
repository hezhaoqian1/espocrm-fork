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

namespace Espo\Core\Utils\Currency;

use Espo\Core\Currency\CalculatorUtil;
use Espo\Core\Currency\ConfigDataProvider;
use Espo\Entities\Currency;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Currency\RateEntryProvider;
use Espo\Tools\Currency\Exceptions\NotEnabled;
use InvalidArgumentException;

/**
 * Populates currency rates into database.
 */
class DatabasePopulator
{
    private const int MIN_SCALE = 14;
    private const int MAX_SCALE = 30;

    public function __construct(
        private EntityManager $entityManager,
        private ConfigDataProvider $configDataProvider,
        private RateEntryProvider $rateEntryProvider,
    ) {}

    public function process(): void
    {
        $defaultCurrency = $this->configDataProvider->getDefaultCurrency();
        $baseCurrency = $this->configDataProvider->getBaseCurrency();

        $currencyRates = $this->prepareRates($defaultCurrency, $baseCurrency);

        $this->entityManager
            ->getTransactionManager()
            ->run(fn () => $this->processInTransaction($currencyRates));
    }

    /**
     * @param array<string, numeric-string> $currencyRates
     * @return array<string, numeric-string>
     */
    private function exchangeRates(string $baseCurrency, string $defaultCurrency, array $currencyRates): array
    {
        $defaultRate = $currencyRates[$defaultCurrency] ?? '0';

        if (CalculatorUtil::compare($defaultRate, '0') <= 0) {
            $exchangedRates = [];

            foreach (array_keys($currencyRates) as $currencyName) {
                $exchangedRates[$currencyName] = '0';
            }

            return $exchangedRates;
        }

        $exchangedRates = [];
        $exchangedRates[$baseCurrency] = $this->dividePositive('1', $defaultRate);

        unset($currencyRates[$baseCurrency], $currencyRates[$defaultCurrency]);

        foreach ($currencyRates as $currencyName => $rate) {
            if (CalculatorUtil::compare($rate, '0') <= 0) {
                $exchangedRates[$currencyName] = '0';

                continue;
            }

            $exchangedRates[$currencyName] = $this->dividePositive($rate, $defaultRate);
        }

        return $exchangedRates;
    }

    /**
     * @param numeric-string $numerator
     * @param numeric-string $denominator
     * @return numeric-string
     */
    private function dividePositive(string $numerator, string $denominator): string
    {
        $orderDiff = $this->decimalOrderOfMagnitude($numerator) - $this->decimalOrderOfMagnitude($denominator);
        $scale = min(self::MAX_SCALE, max(self::MIN_SCALE, (self::MIN_SCALE + 1) - $orderDiff));

        try {
            return CalculatorUtil::divide($numerator, $denominator, $scale);
        } catch (InvalidArgumentException) {
            return '0';
        }
    }

    private function decimalOrderOfMagnitude(string $positiveDecimal): int
    {
        [$intPart, $fracPart] = str_contains($positiveDecimal, '.') ?
            explode('.', $positiveDecimal, 2) :
            [$positiveDecimal, ''];

        $intPart = ltrim($intPart, '0');

        if ($intPart !== '') {
            return strlen($intPart) - 1;
        }

        $trimmedFrac = ltrim($fracPart, '0');

        if ($trimmedFrac === '') {
            return 0;
        }

        return -(strlen($fracPart) - strlen($trimmedFrac) + 1);
    }

    /**
     * @return array<string, float>
     */
    private function prepareRates(string $defaultCurrency, string $baseCurrency): array
    {
        /** @var array<string, numeric-string> $currencyRates */
        $currencyRates = [];

        foreach ($this->configDataProvider->getCurrencyList() as $itCode) {
            try {
                $rawRate = $this->rateEntryProvider->getRate($itCode) ?? '1';
                $currencyRates[$itCode] = $this->normalizePositiveRate($rawRate);
            } catch (NotEnabled) {
                continue;
            }
        }

        if ($defaultCurrency !== $baseCurrency) {
            $currencyRates = $this->exchangeRates($baseCurrency, $defaultCurrency, $currencyRates);
        }

        $result = [];

        foreach ($currencyRates as $code => $rateStr) {
            $floatRate = (float) $rateStr;
            $result[$code] = (!is_finite($floatRate) || $floatRate <= 0.0) ? 0.0 : $floatRate;
        }

        $result[$defaultCurrency] = 1.00;

        return $result;
    }

    /**
     * @return numeric-string
     */
    private function normalizePositiveRate(string $rawRate): string
    {
        try {
            $normalized = CalculatorUtil::normalizeNumericString($rawRate);
        } catch (InvalidArgumentException) {
            return '0';
        }

        if (CalculatorUtil::compare($normalized, '0') <= 0) {
            return '0';
        }

        $floatRate = (float) $normalized;

        if (!is_finite($floatRate) || $floatRate <= 0.0) {
            return '0';
        }

        return $normalized;
    }

    /**
     * @param array<string, float> $currencyRates
     */
    private function processInTransaction(array $currencyRates): void
    {
        $delete = $this->entityManager->getQueryBuilder()
            ->delete()
            ->from(Currency::ENTITY_TYPE)
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);

        foreach ($currencyRates as $currencyName => $rate) {
            $this->entityManager->createEntity(Currency::ENTITY_TYPE, [
                Attribute::ID => $currencyName,
                Currency::FIELD_RATE => $rate,
            ]);
        }
    }
}
