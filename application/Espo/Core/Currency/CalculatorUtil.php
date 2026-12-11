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

namespace Espo\Core\Currency;

use DivisionByZeroError;
use InvalidArgumentException;

class CalculatorUtil
{
    private const int SCALE = 14;

    /**
     * @param numeric-string $arg1
     * @param numeric-string $arg2
     * @return numeric-string
     */
    public static function add(string $arg1, string $arg2): string
    {
        if (!function_exists('bcadd')) {
            return self::floatToString((float) $arg1 + (float) $arg2);
        }

        return bcadd($arg1, $arg2, self::SCALE);
    }

    /**
     * @param numeric-string $arg1
     * @param numeric-string $arg2
     * @return numeric-string
     */
    public static function subtract(string $arg1, string $arg2): string
    {
        if (!function_exists('bcsub')) {
            return self::floatToString((float) $arg1 - (float) $arg2);
        }

        return bcsub($arg1, $arg2, self::SCALE);
    }

    /**
     * @param numeric-string $arg1
     * @param numeric-string $arg2
     * @return numeric-string
     *
     * @todo For the result, trim right zeros. Then, trim dot.
     */
    public static function multiply(string $arg1, string $arg2, ?int $scale = null): string
    {
        if (!function_exists('bcmul')) {
            return self::floatToString((float) $arg1 * (float) $arg2);
        }

        $actualScale = $scale ?? self::SCALE;

        if ($actualScale < 0) {
            throw new InvalidArgumentException("Scale must be non-negative.");
        }

        return bcmul($arg1, $arg2, $actualScale);
    }

    /**
     * @param numeric-string $arg1
     * @param numeric-string $arg2
     * @return numeric-string
     *
     * @todo For the result, trim right zeros. Then, trim dot.
     */
    public static function divide(string $arg1, string $arg2, ?int $scale = null): string
    {
        if (!function_exists('bcdiv')) {
            return self::floatToString((float) $arg1 / (float) $arg2);
        }

        $actualScale = $scale ?? self::SCALE;

        if ($actualScale < 0) {
            throw new InvalidArgumentException("Scale must be non-negative.");
        }

        $result = bcdiv($arg1, $arg2, $actualScale);

        if ($result === null) { /** @phpstan-ignore-line  */
            throw new DivisionByZeroError();
        }

        return $result;
    }

    /**
     * @param numeric-string $arg
     * @return numeric-string
     */
    public static function round(string $arg, int $precision = 0): string
    {
        if (!function_exists('bcadd')) {
            return self::floatToString(
                round((float) $arg, $precision)
            );
        }

        $addition = '0.' . str_repeat('0', $precision) . '5';

        if ($arg[0] === '-') {
            $addition = '-' . $addition;
        }

        assert(is_numeric($addition));

        return bcadd($arg, $addition, $precision);
    }

    /**
     * @param numeric-string $arg1
     * @param numeric-string $arg2
     */
    public static function compare(string $arg1, string $arg2): int
    {
        if (!function_exists('bccomp')) {
            return (float) $arg1 <=> (float) $arg2;
        }

        return bccomp($arg1, $arg2, self::SCALE);
    }

    /**
     * @return numeric-string
     */
    public static function floatToString(float $amount): string
    {
        if (!is_finite($amount)) {
            throw new InvalidArgumentException("Non-finite float value.");
        }

        if ($amount == 0.0) {
            return '0';
        }

        $formatted = sprintf('%.14E', $amount);

        if (preg_match('/\A(-?)(\d)(?:\.(\d+))?E([+-]?\d+)\z/', $formatted, $matches) !== 1) {
            throw new InvalidArgumentException("Unable to format float value.");
        }

        $sign = $matches[1];
        $digits = rtrim($matches[2] . $matches[3], '0');

        if ($digits === '') {
            return '0';
        }

        $exponent = (int) $matches[4];
        $pointPos = 1 + $exponent;

        if ($pointPos <= 0) {
            $result = $sign . '0.' . str_repeat('0', -$pointPos) . $digits;
        } else if ($pointPos >= strlen($digits)) {
            $result = $sign . $digits . str_repeat('0', $pointPos - strlen($digits));
        } else {
            $result = $sign . substr($digits, 0, $pointPos) . '.' . substr($digits, $pointPos);
        }

        assert(is_numeric($result));

        return $result;
    }
}
