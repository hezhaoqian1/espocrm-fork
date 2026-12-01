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
        $arg1 = self::normalizeOperand($arg1);
        $arg2 = self::normalizeOperand($arg2);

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
        $arg1 = self::normalizeOperand($arg1);
        $arg2 = self::normalizeOperand($arg2);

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
        $arg1 = self::normalizeOperand($arg1);
        $arg2 = self::normalizeOperand($arg2);
        $effectiveScale = $scale !== null && $scale >= 0 ? $scale : self::SCALE;

        if (!function_exists('bcmul')) {
            return self::floatToString((float) $arg1 * (float) $arg2, $effectiveScale);
        }

        return bcmul($arg1, $arg2, $effectiveScale);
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
        $arg1 = self::normalizeOperand($arg1);
        $arg2 = self::normalizeOperand($arg2);
        $effectiveScale = $scale !== null && $scale >= 0 ? $scale : self::SCALE;

        if (!function_exists('bcdiv')) {
            $divisor = (float) $arg2;

            if ($divisor == 0.0) {
                throw new DivisionByZeroError();
            }

            return self::floatToString((float) $arg1 / $divisor, $effectiveScale);
        }

        $result = bcdiv($arg1, $arg2, $effectiveScale);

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
        $arg = self::normalizeOperand($arg);

        if ($precision < 0 || !function_exists('bcadd')) {
            return self::floatToString(
                round((float) $arg, $precision)
            );
        }

        $addition = '0.' . str_repeat('0', $precision) . '5';

        if ($arg !== '' && $arg[0] === '-') {
            $addition = '-' . $addition;
        }

        assert(is_numeric($addition));

        return bcadd($arg, $addition, $precision);
    }

    /**
     * Exact arbitrary-precision decimal comparison (no scale-14 truncation or float precision loss).
     *
     * @param numeric-string $arg1
     * @param numeric-string $arg2
     */
    public static function compare(string $arg1, string $arg2): int
    {
        $arg1 = self::normalizeOperand($arg1);
        $arg2 = self::normalizeOperand($arg2);

        $neg1 = $arg1[0] === '-';
        $neg2 = $arg2[0] === '-';

        if ($neg1 !== $neg2) {
            return $neg1 ? -1 : 1;
        }

        $abs1 = $neg1 ? substr($arg1, 1) : $arg1;
        $abs2 = $neg2 ? substr($arg2, 1) : $arg2;

        [$int1, $frac1] = str_contains($abs1, '.') ? explode('.', $abs1, 2) : [$abs1, ''];
        [$int2, $frac2] = str_contains($abs2, '.') ? explode('.', $abs2, 2) : [$abs2, ''];

        $cmp = strlen($int1) <=> strlen($int2);

        if ($cmp === 0) {
            $cmp = strcmp($int1, $int2) <=> 0;
        }

        if ($cmp === 0) {
            $frac1 = rtrim($frac1, '0');
            $frac2 = rtrim($frac2, '0');
            $cmp = strcmp($frac1, $frac2) <=> 0;
        }

        return $neg1 ? -$cmp : $cmp;
    }

    /**
     * Convert a finite float to an exact plain decimal string without scientific notation.
     *
     * @return numeric-string
     * @throws InvalidArgumentException
     */
    public static function floatToDecimalString(float $value): string
    {
        if (!is_finite($value)) {
            throw new InvalidArgumentException("Non-finite float value is not allowed.");
        }

        if ($value == 0.0) {
            return '0';
        }

        return self::normalizeOperand((string) $value);
    }

    /**
     * Normalize a numeric string (including scientific notation) into a plain decimal string.
     *
     * @return numeric-string
     * @throws InvalidArgumentException
     */
    public static function normalizeNumericString(string $arg): string
    {
        return self::normalizeOperand($arg);
    }

    /**
     * @return numeric-string
     */
    private static function normalizeOperand(string $arg): string
    {
        if (str_contains($arg, "\0")) {
            throw new InvalidArgumentException("Invalid numeric operand.");
        }

        $trimmed = trim($arg, " \t\n\r\v\f");

        if ($trimmed === '') {
            throw new InvalidArgumentException("Invalid numeric operand.");
        }

        if (stripos($trimmed, 'e') === false) {
            if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?\z/', $trimmed, $m)) {
                throw new InvalidArgumentException("Invalid numeric operand.");
            }

            $sign = $m[1] === '-' ? '-' : '';
            $intPart = $m[2];
            $fracPart = $m[3] ?? '';

            if ($intPart === '' && $fracPart === '') {
                throw new InvalidArgumentException("Invalid numeric operand.");
            }

            if (ltrim($intPart . $fracPart, '0') === '') {
                return '0';
            }

            $normalizedInt = ltrim($intPart, '0');
            $normalizedInt = $normalizedInt === '' ? '0' : $normalizedInt;

            $plain = $fracPart !== '' ?
                ($normalizedInt . '.' . $fracPart) :
                $normalizedInt;

            $final = $sign . $plain;

            if (!is_numeric($final)) {
                throw new InvalidArgumentException("Invalid numeric operand.");
            }

            return $final;
        }

        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?[eE]([+-]?\d+)\z/', $trimmed, $m)) {
            throw new InvalidArgumentException("Invalid numeric operand.");
        }

        $sign = $m[1] === '-' ? '-' : '';
        $intPart = $m[2];
        $fracPart = $m[3];

        if ($intPart === '' && $fracPart === '') {
            throw new InvalidArgumentException("Invalid numeric operand.");
        }

        $digits = $intPart . $fracPart;

        if (ltrim($digits, '0') === '') {
            return '0';
        }

        $exp = (int) $m[4];

        if ($exp > 1000 || $exp < -1000) {
            throw new InvalidArgumentException("Numeric exponent out of range.");
        }

        $decimalPos = strlen($intPart) + $exp;

        if ($decimalPos <= 0) {
            $result = '0.' . str_repeat('0', -$decimalPos) . $digits;
            $result = rtrim($result, '0');
            $result = rtrim($result, '.');
        } elseif ($decimalPos >= strlen($digits)) {
            $result = $digits . str_repeat('0', $decimalPos - strlen($digits));
            $result = ltrim($result, '0');
        } else {
            $left = ltrim(substr($digits, 0, $decimalPos), '0');
            $left = $left === '' ? '0' : $left;
            $right = rtrim(substr($digits, $decimalPos), '0');
            $result = $right === '' ? $left : ($left . '.' . $right);
        }

        if ($result === '' || $result === '0') {
            return '0';
        }

        $final = $sign . $result;

        if (!is_numeric($final)) {
            throw new InvalidArgumentException("Invalid numeric operand.");
        }

        return $final;
    }

    /**
     * @return numeric-string
     */
    private static function floatToString(float $amount, int $scale = self::SCALE): string
    {
        if (!is_finite($amount)) {
            throw new InvalidArgumentException("Non-finite float value is not allowed.");
        }

        $effectiveScale = max(0, $scale);
        $formatted = sprintf('%.' . $effectiveScale . 'F', $amount);

        if (str_contains($formatted, '.')) {
            $formatted = rtrim(rtrim($formatted, '0'), '.');
        }

        if ($formatted === '' || $formatted === '-0') {
            return '0';
        }

        if (!is_numeric($formatted)) {
            throw new InvalidArgumentException("Invalid numeric value.");
        }

        return $formatted;
    }
}
