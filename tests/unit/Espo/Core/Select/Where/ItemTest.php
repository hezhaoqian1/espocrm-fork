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

namespace tests\unit\Espo\Core\Select\Where;

use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Data\Date;
use Espo\Core\Select\Where\Item\Data\DateTime;

use InvalidArgumentException;

class ItemTest extends \PHPUnit\Framework\TestCase
{
    protected function setUp(): void
    {
    }

    public function testFromArray()
    {
        $item = Item::createBuilder()
            ->setType('equals')
            ->setAttribute('test')
            ->setValue('testValue')
            ->build();

        $this->assertEquals('equals', $item->getType());
        $this->assertEquals('test', $item->getAttribute());
        $this->assertEquals('testValue', $item->getValue());
        $this->assertNull($item->getData());

        $item1 = Item::createBuilder()
            ->setType('equals')
            ->setAttribute('test')
            ->setValue(1)
            ->build();

        $this->assertEquals('equals', $item1->getType());
        $this->assertEquals('test', $item1->getAttribute());
        $this->assertEquals(1, $item1->getValue());

        $item2 = Item::createBuilder()
            ->setType('equals')
            ->setAttribute('test')
            ->setValue('testValue')
            ->setData(
                DateTime::create()->withTimeZone('Europe/London')
            )
            ->build();

        $this->assertNotNull($item2->getData());
        $this->assertEquals('Europe/London', $item2->getData()->getTimeZone());
    }

    public function testEmpty()
    {
        $this->expectException(InvalidArgumentException::class);

        $item = Item::fromRaw([]);
    }

    public function testEmptyAttribute1()
    {
        $this->expectException(InvalidArgumentException::class);

        $item = Item::fromRaw([
            'type' => 'equals',
        ]);
    }

    public function testEmptyAttribute2()
    {
        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [],
        ]);

        $this->assertNotNull($item);
    }

    public function testEmptyType()
    {
        $this->expectException(InvalidArgumentException::class);

        $item = Item::fromRaw([
            'attribute' => 'test',
        ]);
    }

    public function testNonExistingParam()
    {
        $this->expectException(InvalidArgumentException::class);

        $params = Item::fromRaw([
            'bad' => 'd',
        ]);
    }

    public function testGetRaw1()
    {
        $raw = [
            'type' => 'and',
            'value' => [],
        ];

        $item = Item::fromRaw($raw);

        $result = $item->getRaw();

        $this->assertEquals($raw, $result);
    }

    public function testGetRaw2()
    {
        $raw = [
            'type' => 'euqls',
            'attribute' => 'test',
            'value' => '2020-12-12',
            'dateTime' => true,
            'timeZone' => 'UTC',
        ];

        $item = Item::fromRaw($raw);

        $result = $item->getRaw();

        $this->assertEquals($raw, $result);
    }

    public function testGetItemList1()
    {
        $raw = [
            'type' => 'and',
            'value' => [
                [
                    'type' => 'or',
                    'value' => [],
                ],
                [
                    'type' => 'or',
                    'value' => [],
                ],
            ],
        ];

        $item = Item::fromRaw($raw);

        $this->assertEquals('or', $item->getItemList()[0]->getType());
    }

    public function testGetItemList2()
    {
        $item = Item::createBuilder()
            ->setType('and')
            ->setItemList([
                Item::createBuilder()
                    ->setType('or')
                    ->setItemList([])
                    ->build(),
                Item::createBuilder()
                    ->setType('or')
                    ->setItemList([])
                    ->build(),
            ])
            ->build();

        $this->assertEquals('or', $item->getItemList()[0]->getType());
    }

    public function testDateDataRoundTripPreservesDateFlagAndTimeZone(): void
    {
        $raw = [
            'type' => 'today',
            'attribute' => 'closeDate',
            'value' => null,
            'date' => true,
            'timeZone' => 'Asia/Tokyo',
        ];

        $item = Item::fromRaw($raw);
        $this->assertInstanceOf(Date::class, $item->getData());
        $this->assertSame('Asia/Tokyo', $item->getData()->getTimeZone());
        $this->assertEquals($raw, $item->getRaw());

        // Round-trip through getRaw() -> fromRaw() (used by ItemBuilder::setItemList()).
        $roundTripped = Item::fromRaw($item->getRaw());
        $this->assertInstanceOf(Date::class, $roundTripped->getData());
        $this->assertSame('Asia/Tokyo', $roundTripped->getData()->getTimeZone());

        // Passing timeZone without dateTime/date also constructs Data\Date rather than discarding timeZone.
        $implicitDate = Item::fromRaw([
            'type' => 'today',
            'attribute' => 'dateStartDate',
            'timeZone' => 'Pacific/Kiritimati',
        ]);
        $this->assertInstanceOf(Date::class, $implicitDate->getData());
        $this->assertSame('Pacific/Kiritimati', $implicitDate->getData()->getTimeZone());
    }

    public function testInvalidNonStringTimeZoneThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Item::fromRaw([
            'type' => 'today',
            'attribute' => 'closeDate',
            'date' => true,
            'timeZone' => ['bad'],
        ]);
    }

    public function testQueryStringBoolCoercionAndEmptyTimeZoneNormalization(): void
    {
        // Query-string dateTime='false' with date='true' must construct Data\Date, NOT Data\DateTime.
        $dateFromQueryStrings = Item::fromRaw([
            'type' => 'today',
            'attribute' => 'closeDate',
            'dateTime' => 'false',
            'date' => 'true',
            'timeZone' => 'Asia/Tokyo',
        ]);
        $this->assertInstanceOf(Date::class, $dateFromQueryStrings->getData());
        $this->assertSame('Asia/Tokyo', $dateFromQueryStrings->getData()->getTimeZone());

        // Numeric string '1'/'0' and case-insensitive 'TRUE'/'FALSE'.
        $dtFromQueryString = Item::fromRaw([
            'type' => 'today',
            'attribute' => 'createdAt',
            'dateTime' => '1',
            'date' => '0',
            'timeZone' => 'America/New_York',
        ]);
        $this->assertInstanceOf(DateTime::class, $dtFromQueryString->getData());
        $this->assertSame('America/New_York', $dtFromQueryString->getData()->getTimeZone());

        // Explicit date=false / 'false' / 0 must NOT be overridden into Data\Date even if timeZone is present.
        foreach ([false, 'false', 'FALSE', 0, '0'] as $falseVal) {
            $item = Item::fromRaw([
                'type' => 'today',
                'attribute' => 'closeDate',
                'date' => $falseVal,
                'timeZone' => 'Asia/Tokyo',
            ]);
            $this->assertNull($item->getData());
        }

        // Empty string timeZone normalizes to null for both Data\DateTime and Data\Date (idempotent round-trip).
        $dtEmptyTz = Item::fromRaw([
            'type' => 'today',
            'attribute' => 'createdAt',
            'dateTime' => true,
            'timeZone' => '',
        ]);
        $this->assertInstanceOf(DateTime::class, $dtEmptyTz->getData());
        $this->assertNull($dtEmptyTz->getData()->getTimeZone());
        $this->assertEquals($dtEmptyTz->getRaw(), Item::fromRaw($dtEmptyTz->getRaw())->getRaw());

        $dateEmptyTz = Item::fromRaw([
            'type' => 'today',
            'attribute' => 'closeDate',
            'date' => true,
            'timeZone' => '',
        ]);
        $this->assertInstanceOf(Date::class, $dateEmptyTz->getData());
        $this->assertNull($dateEmptyTz->getData()->getTimeZone());
        $this->assertEquals($dateEmptyTz->getRaw(), Item::fromRaw($dateEmptyTz->getRaw())->getRaw());

        // Empty dateTime/date strings with empty timeZone produce null data.
        $emptyItem = Item::fromRaw([
            'type' => 'today',
            'attribute' => 'closeDate',
            'dateTime' => '',
            'date' => '',
            'timeZone' => '',
        ]);
        $this->assertNull($emptyItem->getData());

        // Invalid date/dateTime types must throw InvalidArgumentException.
        foreach ([
            ['date' => ['bad']],
            ['date' => 'invalid'],
            ['date' => 2],
            ['dateTime' => ['bad']],
            ['dateTime' => 'yes'],
            ['dateTime' => 2],
        ] as $badParam) {
            $threw = false;

            try {
                Item::fromRaw(array_merge([
                    'type' => 'today',
                    'attribute' => 'closeDate',
                ], $badParam));
            } catch (InvalidArgumentException) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Expected InvalidArgumentException for bad bool param.');
        }
    }
}
