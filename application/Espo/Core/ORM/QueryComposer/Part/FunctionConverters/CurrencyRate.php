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

namespace Espo\Core\ORM\QueryComposer\Part\FunctionConverters;

use Espo\Core\Currency\ConfigDataProvider;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\QueryComposer\Part\FunctionConverter;
use Espo\ORM\QueryComposer\Util;
use RuntimeException;

/**
 * @noinspection PhpUnused
 */
class CurrencyRate implements FunctionConverter
{
    private const int PRECISION = 5;

    public function __construct(
        private ConfigDataProvider $config,
    ) {}

    public function convert(string ...$argumentList): string
    {
        $arg = $argumentList[0] ?? null;

        if (!is_string($arg) || !Util::isArgumentString($arg)) {
            throw new RuntimeException("CURRENCY_RATE function accepts only literal string argument.");
        }

        $isSingleQuote = $arg[0] === "'";
        $code = substr($arg, 1, -1);
        $code = $isSingleQuote ?
            strtr($code, ['\\\\' => '\\', "\\'" => "'"]) :
            strtr($code, ['\\\\' => '\\', '\\"' => '"']);

        $baseCurrency = $this->config->getBaseCurrency();
        $defaultCurrency = $this->config->getDefaultCurrency();

        if ($code === $defaultCurrency) {
            return Expression::value(1.0)->getValue();
        }

        if (!in_array($code, $this->config->getCurrencyList(), true)) {
            return Expression::value(0)->getValue();
        }

        $rates = $this->config->getCurrencyRates()->toAssoc();

        if ($defaultCurrency !== $baseCurrency) {
            $defaultNormalRate = $rates[$defaultCurrency] ?? 1.0;

            if (!is_finite($defaultNormalRate) || $defaultNormalRate <= 0.0) {
                return Expression::value(0)->getValue();
            }

            $rates = $this->exchangeRates($baseCurrency, $defaultCurrency, $rates);
        }

        $rate = $rates[$code] ?? 1.0;

        if (!is_finite($rate) || $rate <= 0.0) {
            return Expression::value(0)->getValue();
        }

        return Expression::value($rate)->getValue();
    }

    /**
     * @param array<string, float> $currencyRates
     * @return array<string, float>
     */
    private function exchangeRates(string $baseCurrency, string $defaultCurrency, array $currencyRates): array
    {
        // Not supposed to happen. If the default currency is not listed in the currency list.
        $defaultNormalRate = $currencyRates[$defaultCurrency] ?? 1.0;

        if (!is_finite($defaultNormalRate) || $defaultNormalRate <= 0.0) {
            $exchangedRates = [];

            foreach (array_keys($currencyRates) as $code) {
                $exchangedRates[$code] = 0.0;
            }

            return $exchangedRates;
        }

        $defaultCurrencyRate = round(1 / $defaultNormalRate, self::PRECISION);

        $exchangedRates = [];
        $exchangedRates[$baseCurrency] = $defaultCurrencyRate;

        unset($currencyRates[$baseCurrency], $currencyRates[$defaultCurrency]);

        foreach ($currencyRates as $code => $rate) {
            if (!is_finite($rate) || $rate <= 0.0) {
                $exchangedRates[$code] = 0.0;

                continue;
            }

            $exchangedRates[$code] = round($rate * $defaultCurrencyRate, self::PRECISION);
        }

        return $exchangedRates;
    }
}
