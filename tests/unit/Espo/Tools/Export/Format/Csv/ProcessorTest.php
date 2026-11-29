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

namespace tests\unit\Espo\Tools\Export\Format\Csv;

use ArrayIterator;
use Espo\Core\Utils\Config;
use Espo\Entities\Preferences;
use Espo\ORM\Entity;
use Espo\Tools\Export\Collection;
use Espo\Tools\Export\Format\Csv\Processor;
use Espo\Tools\Export\Processor\Params;
use PHPUnit\Framework\TestCase;

class ProcessorTest extends TestCase
{
    public function testProcessEmitsNoDeprecationAndFormatsCsv(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->with('exportDelimiter')->willReturn(',');

        $preferences = $this->createMock(Preferences::class);
        $preferences->method('get')->with('exportDelimiter')->willReturn(null);

        $entity = $this->createMock(Entity::class);
        $entity->method('get')->willReturnMap([
            ['id', '1'],
            ['name', 'Acme "Test" \\ Co'],
        ]);

        $collection = $this->createMock(Collection::class);
        $collection->method('getIterator')->willReturn(new ArrayIterator([$entity]));

        $params = new Params('export.csv', ['id', 'name'], null);

        $processor = new Processor($config, $preferences);

        $deprecations = [];
        set_error_handler(
            static function (int $errno, string $errstr) use (&$deprecations): bool {
                $deprecations[] = $errstr;

                return true;
            },
            E_DEPRECATED
        );

        try {
            $stream = $processor->process($params, $collection);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
        $this->assertSame(
            "id,name\n1,\"Acme \"\"Test\"\" \\ Co\"\n",
            (string) $stream
        );
    }

    public function testProcessUsesRfc4180EmptyEscapeForNulFollowedByQuote(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->with('exportDelimiter')->willReturn(',');

        $preferences = $this->createMock(Preferences::class);
        $preferences->method('get')->with('exportDelimiter')->willReturn(null);

        $entity = $this->createMock(Entity::class);
        $entity->method('get')->willReturnMap([
            ['name', "Acme\0\",Injected"],
            ['billingAddressCity', 'Berlin'],
        ]);

        $collection = $this->createMock(Collection::class);
        $collection->method('getIterator')->willReturn(new ArrayIterator([$entity]));

        $params = new Params('export.csv', ['name', 'billingAddressCity'], null);

        $processor = new Processor($config, $preferences);
        $stream = $processor->process($params, $collection);

        // Strict RFC 4180 must double the quote even after NUL byte (escape = '').
        $this->assertSame(
            "name,billingAddressCity\n\"Acme\0\"\",Injected\",Berlin\n",
            (string) $stream
        );
    }

    public function testProcessSanitizesFormulaHeaders(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->with('exportDelimiter')->willReturn(',');

        $preferences = $this->createMock(Preferences::class);
        $preferences->method('get')->with('exportDelimiter')->willReturn(null);

        $entity = $this->createMock(Entity::class);
        $entity->method('get')->willReturn('val');

        $collection = $this->createMock(Collection::class);
        $collection->method('getIterator')->willReturn(new ArrayIterator([$entity]));

        $params = new Params('export.csv', ['=SUM(1,2)', '+1+1'], null);

        $processor = new Processor($config, $preferences);
        $stream = $processor->process($params, $collection);

        $this->assertSame(
            "\"'=SUM(1,2)\",'+1+1\nval,val\n",
            (string) $stream
        );
    }
}
