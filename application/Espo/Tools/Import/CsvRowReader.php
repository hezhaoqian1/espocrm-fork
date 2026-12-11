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

namespace Espo\Tools\Import;

/**
 * Pure-PHP, binary-safe, locale-independent RFC 4180 CSV logical record reader
 * shared by Import and Import\Service::exportErrors().
 */
class CsvRowReader
{
    public const string DEFAULT_DELIMITER = ',';
    public const string DEFAULT_TEXT_QUALIFIER = '"';

    public static function prepareContents(string $contents): string
    {
        $prepared = str_replace(["\r\n", "\r"], "\n", $contents);

        if (str_starts_with($prepared, "\xEF\xBB\xBF")) {
            $prepared = substr($prepared, 3);
        }

        return $prepared;
    }

    public static function resolveDelimiter(Params $params): string
    {
        $delimiter = str_replace('\t', "\t", $params->getDelimiter() ?? self::DEFAULT_DELIMITER);

        if ($delimiter === '') {
            return self::DEFAULT_DELIMITER;
        }

        return $delimiter;
    }

    public static function resolveEnclosure(Params $params): string
    {
        $enclosure = $params->getTextQualifier() ?? self::DEFAULT_TEXT_QUALIFIER;

        if ($enclosure === '') {
            return self::DEFAULT_TEXT_QUALIFIER;
        }

        return $enclosure;
    }

    /**
     * @return ?string[]
     */
    public static function readRow(
        string $contents,
        int &$offset,
        int $length,
        string $separator,
        string $enclosure,
    ): ?array {

        if ($offset >= $length) {
            return null;
        }

        $row = [];
        $stopChars = $separator . "\n";

        while (true) {
            if ($offset >= $length) {
                $row[] = '';

                return $row;
            }

            if ($contents[$offset] === $enclosure) {
                $offset++;
                $field = '';

                while ($offset < $length) {
                    $pos = strpos($contents, $enclosure, $offset);

                    if ($pos === false) {
                        $field .= substr($contents, $offset);
                        $offset = $length;

                        break;
                    }

                    if ($pos > $offset) {
                        $field .= substr($contents, $offset, $pos - $offset);
                    }

                    $offset = $pos + 1;

                    if ($offset < $length && $contents[$offset] === $enclosure) {
                        $field .= $enclosure;
                        $offset++;

                        continue;
                    }

                    break;
                }

                if (
                    $offset < $length &&
                    $contents[$offset] !== $separator &&
                    $contents[$offset] !== "\n"
                ) {
                    $span = strcspn($contents, $stopChars, $offset);

                    if ($span > 0) {
                        $field .= substr($contents, $offset, $span);
                        $offset += $span;
                    }
                }

                $row[] = $field;
            } else {
                $span = strcspn($contents, $stopChars, $offset);
                $row[] = $span === 0 ? '' : substr($contents, $offset, $span);
                $offset += $span;
            }

            if ($offset < $length && $contents[$offset] === $separator) {
                $offset++;

                continue;
            }

            if ($offset < $length && $contents[$offset] === "\n") {
                $offset++;
            }

            return $row;
        }
    }

    /**
     * Read the next raw logical CSV record slice (preserving original quoting and embedded newlines).
     */
    public static function readRawRecord(
        string $contents,
        int &$offset,
        int $length,
        string $separator,
        string $enclosure,
    ): ?string {

        if ($offset >= $length) {
            return null;
        }

        $start = $offset;
        $row = self::readRow($contents, $offset, $length, $separator, $enclosure);

        if ($row === null) {
            return null;
        }

        return substr($contents, $start, $offset - $start);
    }
}
