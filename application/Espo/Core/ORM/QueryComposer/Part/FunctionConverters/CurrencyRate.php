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

use Espo\Core\Currency\CalculatorUtil;
use Espo\Core\Currency\ConfigDataProvider;
use Espo\ORM\QueryComposer\Part\FunctionConverter;
use Espo\ORM\QueryComposer\Util;
use InvalidArgumentException;
use RuntimeException;

/**
 * @noinspection PhpUnused
 */
class CurrencyRate implements FunctionConverter
{
    private const int MIN_SCALE = 14;
    private const int MAX_SCALE = 30;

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
            return '1';
        }

        if (!in_array($code, $this->config->getCurrencyList(), true)) {
            return '0';
        }

        $rates = $this->config->getCurrencyRates()->toAssoc();
        $rawRate = $code === $baseCurrency ? 1.0 : ($rates[$code] ?? 1.0);

        if (!is_finite($rawRate) || $rawRate <= 0.0) {
            return '0';
        }

        $rateStr = CalculatorUtil::floatToDecimalString($rawRate);

        if ($defaultCurrency !== $baseCurrency) {
            $defaultNormalRate = $rates[$defaultCurrency] ?? 1.0;

            if (!is_finite($defaultNormalRate) || $defaultNormalRate <= 0.0) {
                return '0';
            }

            $defaultRateStr = CalculatorUtil::floatToDecimalString($defaultNormalRate);
            $rateStr = $this->dividePositive($rateStr, $defaultRateStr);
        }

        return $this->formatDecimalRate($rateStr);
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
     * @param numeric-string $value
     */
    private function formatDecimalRate(string $value): string
    {
        $normalized = CalculatorUtil::normalizeNumericString($value);

        if (str_contains($normalized, '.')) {
            $normalized = rtrim(rtrim($normalized, '0'), '.');
        }

        if ($normalized === '' || $normalized === '-0') {
            return '0';
        }

        return $normalized;
    }
}
