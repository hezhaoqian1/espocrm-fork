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

namespace Espo\ORM\QueryComposer;

use InvalidArgumentException;

class Util
{
    /** @var string[] */
    private const array COMPARISON_OPERATORS = [
        '!=s',
        '=s',
        '!=',
        '!*',
        '*',
        '>=',
        '<=',
        '>',
        '<',
        '=',
        '>=any',
        '<=any',
        '>any',
        '<any',
        '!=any',
        '=any',
        '>=all',
        '<=all',
        '>all',
        '<all',
        '!=all',
        '=all',
    ];

    /**
     * @return array{0: string, 1: string}
     * @internal
     * @since 10.0.0
     */
    public static function splitWhereKey(string $whereKey): array
    {
        try {
            return self::splitWhereKeyThrowing($whereKey);
        } catch (InvalidArgumentException) {}

        return [$whereKey, '='];
    }

    /**
     * @return array{0: string, 1: string}
     * @internal
     * @since 10.0.0
     */
    public static function splitWhereKeyThrowing(string $whereKey): array
    {
        if (preg_match('/^[a-z0-9]+$/i', $whereKey)) {
            return [$whereKey, '='];
        }

        foreach (self::COMPARISON_OPERATORS as $operator) {
            if (!str_ends_with($whereKey, $operator)) {
                continue;
            }

            $expression = trim(substr($whereKey, 0, -strlen($operator)));

            return [$expression, $operator];
        }

        throw new InvalidArgumentException();
    }

    public static function isComplexExpression(string $string): bool
    {
        $string = trim($string);

        if (
           self::isArgumentString($string) ||
           self::isArgumentNumeric($string) ||
           self::isArgumentBoolOrNull($string)
        ) {
            return true;
        }

        if (str_contains($string, '.')) {
            return true;
        }

        if (str_contains($string, ':')) {
            return true;
        }

        if (str_starts_with($string, '#')) {
            return true;
        }

        return false;
    }

    public static function isArgumentString(string $argument): bool
    {
        $len = strlen($argument);

        if ($len < 2) {
            return false;
        }

        $quote = $argument[0];

        if (($quote !== '\'' && $quote !== '"') || $argument[$len - 1] !== $quote) {
            return false;
        }

        $escaped = false;

        for ($i = 1; $i < $len - 1; $i++) {
            if ($escaped) {
                $escaped = false;

                continue;
            }

            if ($argument[$i] === '\\') {
                $escaped = true;

                continue;
            }

            if ($argument[$i] === $quote) {
                return false;
            }
        }

        return !$escaped;
    }

    public static function isArgumentNumeric(string $argument): bool
    {
        return is_numeric($argument);
    }

    public static function isArgumentBoolOrNull(string $argument): bool
    {
        return in_array(strtoupper($argument), ['NULL', 'TRUE', 'FALSE']);
    }

    /**
     * @param string $expression
     * @return string[]
     */
    public static function getAllAttributesFromComplexExpression(string $expression): array
    {
        return self::getAllAttributesFromComplexExpressionImplementation($expression);
    }

    /**
     * @param string[]|null $list
     * @return string[]
     */
    private static function getAllAttributesFromComplexExpressionImplementation(
        string $expression,
        ?array &$list = null
    ): array {

        if (!$list) {
            $list = [];
        }

        $expression = trim($expression);

        if (
            self::isArgumentString($expression) ||
            self::isArgumentNumeric($expression) ||
            self::isArgumentBoolOrNull($expression)
        ) {
            return $list;
        }

        if (!strpos($expression, ':')) {
            if (!self::isAliasArgument($expression)) {
                $list[] = $expression;
            }

            return $list;
        }

        $delimiterPosition = strpos($expression, ':');
        $arguments = substr($expression, $delimiterPosition + 1);

        if (str_starts_with($arguments, '(') && str_ends_with($arguments, ')')) {
            $arguments = substr($arguments, 1, -1);
        }

        $argumentList = self::parseArgumentListFromFunctionContent($arguments);

        foreach ($argumentList as $argument) {
            self::getAllAttributesFromComplexExpressionImplementation($argument, $list);
        }

        return $list ?? [];
    }

    private static function isAliasArgument(string $expression): bool
    {
        if (str_contains($expression, ':')) {
            return false;
        }

        if (str_starts_with($expression, '#')) {
            return true;
        }

        $dotPos = strpos($expression, '.');

        if ($dotPos !== false && $dotPos > 0) {
            return str_starts_with(substr($expression, $dotPos + 1), '#');
        }

        return false;
    }

    /**
     * @return string[]
     */
    static public function parseArgumentListFromFunctionContent(string $functionContent): array
    {
        $functionContent = trim($functionContent);

        $isString = false;
        $isSingleQuote = false;
        $isEscaped = false;

        if ($functionContent === '') {
            return [];
        }

        $commaIndexList = [];
        $braceCounter = 0;
        $len = strlen($functionContent);

        for ($i = 0; $i < $len; $i++) {
            $ch = $functionContent[$i];

            if ($isString) {
                if ($isEscaped) {
                    $isEscaped = false;

                    continue;
                }

                if ($ch === '\\') {
                    $isEscaped = true;

                    continue;
                }

                if (($isSingleQuote && $ch === "'") || (!$isSingleQuote && $ch === '"')) {
                    $isString = false;
                }

                continue;
            }

            if ($ch === "'") {
                $isString = true;
                $isSingleQuote = true;
                $isEscaped = false;

                continue;
            }

            if ($ch === '"') {
                $isString = true;
                $isSingleQuote = false;
                $isEscaped = false;

                continue;
            }

            if ($ch === '(') {
                $braceCounter++;
            } else if ($ch === ')') {
                $braceCounter--;
            } else if ($braceCounter === 0 && $ch === ',') {
                $commaIndexList[] = $i;
            }
        }

        $commaIndexList[] = $len;

        $argumentList = [];

        for ($i = 0; $i < count($commaIndexList); $i++) {
            if ($i > 0) {
                $previousCommaIndex = $commaIndexList[$i - 1] + 1;
            } else {
                $previousCommaIndex = 0;
            }

            $argument = trim(
                substr($functionContent, $previousCommaIndex, $commaIndexList[$i] - $previousCommaIndex)
            );

            $argumentList[] = $argument;
        }

        return $argumentList;
    }
}
