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

namespace tests\unit\Espo\Modules\Crm\Classes\Select\Meeting\Where;

use Espo\Core\Select\Where\DefaultDateTimeItemTransformer;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Data\Date;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Modules\Crm\Classes\Select\Meeting\Where\DateTimeItemTransformer;
use PHPUnit\Framework\TestCase;

class DateTimeItemTransformerTest extends TestCase
{
    public function testDatePartPreservesDateFlagAndTimeZone(): void
    {
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');

        $defaultTransformer = new DefaultDateTimeItemTransformer($config, $appConfig);
        $transformer = new DateTimeItemTransformer($defaultTransformer);

        foreach ([Type::TODAY, Type::PAST, Type::FUTURE, Type::CURRENT_MONTH, Type::CURRENT_YEAR] as $type) {
            $item = Item::fromRaw([
                'type' => $type,
                'attribute' => 'dateStart',
                'dateTime' => true,
                'timeZone' => 'Asia/Tokyo',
            ]);

            $transformed = $transformer->transform($item);
            $children = $transformed->getItemList();

            $this->assertCount(2, $children);

            $datePart = $children[0];
            $this->assertSame('dateStartDate', $datePart->getAttribute());
            $this->assertSame($type, $datePart->getType());
            $this->assertInstanceOf(Date::class, $datePart->getData());
            $this->assertSame('Asia/Tokyo', $datePart->getData()->getTimeZone());
            $this->assertTrue($datePart->getRaw()['date'] ?? false);
            $this->assertSame('Asia/Tokyo', $datePart->getRaw()['timeZone'] ?? null);
        }
    }
}
