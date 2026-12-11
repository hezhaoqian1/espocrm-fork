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

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Select\Helpers\RandomStringGenerator;
use Espo\Core\Select\Where\Converter;
use Espo\Core\Select\Where\DefaultDateTimeItemTransformer;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Select\Where\ItemConverter;
use Espo\Core\Select\Where\ItemConverterFactory;
use Espo\Core\Select\Where\ItemGeneralConverter;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;

use Espo\Entities\User;
use Espo\ORM\Defs as ORMDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata as ormMetadata;
use Espo\ORM\Query\Part\Join\JoinType;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as QueryBuilder;
use Espo\ORM\QueryBuilder as BaseQueryBuilder;
use PHPUnit\Framework\TestCase;

class ConverterTest extends TestCase
{
    private $entityType;
    private $user;
    private $scanner;
    private $itemConverterFactory;
    private $ormDefs;
    private $queryBuilder;
    private $converter;

    protected function setUp() : void
    {
        $this->entityType = 'Test';

        $this->user = $this->createMock(User::class);

        $config = $this->createMock(Config::class);
        $applicationConfig = $this->createMock(Config\ApplicationConfig::class);
        $metadata = $this->createMock(Metadata::class);

        $this->scanner = $this->createMock(Scanner::class);
        $randomStringGenerator = $this->createMock(RandomStringGenerator::class);
        $this->itemConverterFactory = $this->createMock(ItemConverterFactory::class);

        $entityManager = $this->createMock(EntityManager::class);
        $ormMetadata = $this->createMock(ormMetadata::class);

        $baseQueryBuilder = $this->createMock(BaseQueryBuilder::class);

        $entityManager
            ->expects($this->any())
            ->method('getMetadata')
            ->willReturn($ormMetadata);

        $entityManager
            ->expects($this->any())
            ->method('getQueryBuilder')
            ->willReturn($baseQueryBuilder);

        $this->ormDefs = $this->createMock(ORMDefs::class);

        $this->queryBuilder = $this->createMock(QueryBuilder::class);

        $randomStringGenerator
            ->expects($this->any())
            ->method('generate')
            ->willReturn('Random');

        $applicationConfig
            ->expects($this->any())
            ->method('getTimeZone')
            ->willReturn('UTC');

        $dateTimeItemTransformer = new DefaultDateTimeItemTransformer($config, $applicationConfig);

        $itemConverter = new ItemGeneralConverter(
            $this->entityType,
            $this->user,
            $dateTimeItemTransformer,
            $this->scanner,
            $this->itemConverterFactory,
            $randomStringGenerator,
            $this->ormDefs,
            $config,
            $metadata,
            $applicationConfig,
        );

        $this->converter = new Converter(
            $itemConverter,
            $this->scanner
        );
    }

    public function testConvertApplyLeftJoins()
    {
        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
            ],
        ]);

        $this->scanner
            ->expects($this->once())
            ->method('apply')
            ->with($this->queryBuilder, $item);

        $this->converter->convert($this->queryBuilder, $item);
    }

    public function testConvertEquals1()
    {
        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'test',
                    'value' => 'test-value',
                ],
            ],
        ]);

        $whereClause = $this->converter->convert($this->queryBuilder, $item);

        $expected = [
            'test=' => 'test-value',
        ];

        $this->assertEquals($expected, $whereClause->getRaw());
    }

    public function testConvertEquals2()
    {
        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'test1',
                    'value' => 'value1',
                ],
                [
                    'type' => 'equals',
                    'attribute' => 'test2',
                    'value' => 'value2',
                ],
            ],
        ]);

        $whereClause = $this->converter->convert($this->queryBuilder, $item);

        $expected = [
            ['test1=' => 'value1'],
            ['test2=' => 'value2'],
        ];

        $this->assertEquals($expected, $whereClause->getRaw());
    }

    public function testConvertOr()
    {
        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'or',
                    'value' => [
                        [
                            'type' => 'equals',
                            'attribute' => 'test1',
                            'value' => 'value1',
                        ],
                        [
                            'type' => 'notEquals',
                            'attribute' => 'test2',
                            'value' => 'value2',
                        ],
                    ],
                ],

            ],
        ]);

        $whereClause = $this->converter->convert($this->queryBuilder, $item);

        $expected = [
            'OR' => [
                ['test1=' => 'value1'],
                ['test2!=' => 'value2'],
            ],
        ];

        $this->assertEquals($expected, $whereClause->getRaw());
    }

    public function testConvertDateTimeOn1()
    {
        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'on',
                    'attribute' => 'test',
                    'value' => '2020-12-20',
                    'dateTime' => true,
                    'timeZone' => 'Europe/Kyiv',
                ],
            ],
        ]);

        $whereClause = $this->converter->convert($this->queryBuilder, $item);

        $expected = [
            'AND' => [
                'test>=' => '2020-12-19 22:00:00',
                'test<=' => '2020-12-20 21:59:59',
            ],
        ];

        $this->assertEquals($expected, $whereClause->getRaw());
    }

    public function testConvertSubQueryIn()
    {
        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'subQueryIn',
                    'value' => [
                        [
                            'type' => 'equals',
                            'attribute' => 'test1',
                            'value' => 'value1',
                        ],
                    ],
                ],

            ],
        ]);

        $sqItem = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'test1',
                    'value' => 'value1',
                ],
            ],
        ]);

        $c = $this->exactly(2);

        $this->scanner
            ->expects($c)
            ->method('apply')
            ->willReturnCallback(function ($qb, $it) use ($c, $sqItem, $item) {
                if ($c->numberOfInvocations() === 1) {
                    $this->assertEquals($sqItem, $it);
                }

                if ($c->numberOfInvocations() === 2) {
                    $this->assertEquals($item, $it);
                }
            });

        $whereClause = $this->converter->convert($this->queryBuilder, $item);

        $expected = [
            'id=s' => Select::fromRaw([
                'select' => ['id'],
                'from' => $this->entityType,
                'whereClause' => [
                    'AND' => [
                        ['test1=' => 'value1'],
                    ],
                ],
                'leftJoins' => [],
                'joins' => [],
            ]),
        ];

        $this->assertEquals($expected, $whereClause->getRaw());
    }

    public function testConvertLinkedWith1()
    {
        $link = 'test';

        $value = ['value-id'];

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'linkedWith',
                    'attribute' => $link,
                    'value' => $value,
                ],
            ],
        ]);

        $this->ormDefs
            ->expects($this->any())
            ->method('getEntity')
            ->with($this->entityType)
            ->willReturn(
                EntityDefs::fromRaw(
                    [
                        'relations' => [
                            $link => [
                                'type' => Entity::MANY_MANY,
                                'entity' => 'Foreign',
                                'midKeys' => ['localId', 'foreignId'],
                                'relationName' => 'entityEntity'
                            ],
                        ],
                    ],
                    $this->entityType
                )
            );

        $alias = $link . 'LinkedWithFilterRandom';

        $this->queryBuilder
            ->expects($this->never())
            ->method('distinct');


        $expected = [
            'id=s' => Select::fromRaw([
                'select' => ['id'],
                'from' => 'Test',
                'joins' => [
                    [
                        'test',
                        $alias,
                        null,
                        [
                            'onlyMiddle' => true,
                            'type' => JoinType::left,
                        ],
                    ],
                ],
                'whereClause' => [
                    $alias . '.foreignId' => $value,
                ],
            ]),
        ];

        $whereClause = $this->converter->convert($this->queryBuilder, $item);

        $this->assertEquals($expected, $whereClause->getRaw());
    }

    public function testConvertCustomConverter()
    {
        $type = 'testType';
        $attribute = 'testAttribute';

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => $type,
                    'attribute' => $attribute,
                    'value' => 'test-value',
                ],
            ],
        ]);

        $subItem = Item::fromRaw([
            'type' => $type,
            'attribute' => $attribute,
            'value' => 'test-value',
        ]);

        $converter = $this->createMock(ItemConverter::class);

        $converter
            ->expects($this->once())
            ->method('convert')
            ->with($this->queryBuilder, $subItem)
            ->willReturn(
                WhereClause::fromRaw([
                    'testAnother=' => 'test-value',
                ])
            );

        $this->itemConverterFactory
            ->expects($this->once())
            ->method('has')
            ->with($this->entityType, $attribute, $type)
            ->willReturn(true);

        $this->itemConverterFactory
            ->expects($this->once())
            ->method('create')
            ->with($this->entityType, $attribute, $type, $this->user)
            ->willReturn($converter);

        $whereClause = $this->converter->convert($this->queryBuilder, $item);

        $expected = [
            'testAnother=' => 'test-value',
        ];

        $this->assertEquals($expected, $whereClause->getRaw());
    }

    public function testCalendarPeriodDateFiltersHonorDataTimeZoneAndRejectInvalidTimeZone(): void
    {
        $calendarPeriodTypes = [
            Type::CURRENT_MONTH,
            Type::LAST_MONTH,
            Type::NEXT_MONTH,
            Type::CURRENT_QUARTER,
            Type::LAST_QUARTER,
            Type::CURRENT_YEAR,
            Type::LAST_YEAR,
            Type::CURRENT_FISCAL_YEAR,
            Type::LAST_FISCAL_YEAR,
            Type::CURRENT_FISCAL_QUARTER,
            Type::LAST_FISCAL_QUARTER,
        ];

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'fiscalYearShift' ? 3 : $default
        );

        $applicationConfig = $this->createMock(Config\ApplicationConfig::class);
        $applicationConfig->method('getTimeZone')->willReturn('UTC');

        $metadata = $this->createMock(Metadata::class);
        $randomStringGenerator = $this->createMock(RandomStringGenerator::class);

        $dateTimeItemTransformer = new DefaultDateTimeItemTransformer($config, $applicationConfig);
        $itemConverter = new ItemGeneralConverter(
            $this->entityType,
            $this->user,
            $dateTimeItemTransformer,
            $this->scanner,
            $this->itemConverterFactory,
            $randomStringGenerator,
            $this->ormDefs,
            $config,
            $metadata,
            $applicationConfig,
        );
        $converter = new Converter($itemConverter, $this->scanner);

        // 1. Every one of the 11 calendar-period types must invoke getTimeZone($data)
        //    and reject an invalid timezone with BadRequest.
        foreach ($calendarPeriodTypes as $type) {
            $threw = false;

            try {
                $converter->convert(
                    $this->queryBuilder,
                    Item::fromRaw([
                        'type' => $type,
                        'attribute' => 'closeDate',
                        'date' => true,
                        'timeZone' => 'Invalid/Timezone',
                    ])
                );
            } catch (BadRequest) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected BadRequest for invalid timezone on date filter '$type'.");
        }

        // 2. Verify exact [from, to) bounds across non-UTC timezones and system fallback (null/omitted).
        $fiscalYearShift = 3;
        foreach (['Pacific/Kiritimati', 'Pacific/Midway', 'Asia/Tokyo', null] as $tzName) {
            $effectiveTz = new DateTimeZone($tzName ?? 'UTC');

            foreach ($calendarPeriodTypes as $type) {
                $rawSpec = [
                    'type' => $type,
                    'attribute' => 'closeDate',
                    'date' => true,
                ];

                if ($tzName !== null) {
                    $rawSpec['timeZone'] = $tzName;
                }

                $nowBefore = new DateTimeImmutable('now', $effectiveTz);
                $actual = $converter->convert($this->queryBuilder, Item::fromRaw($rawSpec))->getRaw();
                $nowAfter = new DateTimeImmutable('now', $effectiveTz);

                if ($nowBefore->format('Y-m-d') !== $nowAfter->format('Y-m-d')) {
                    $nowBefore = $nowAfter;
                    $actual = $converter->convert($this->queryBuilder, Item::fromRaw($rawSpec))->getRaw();
                }

                [$expectedFrom, $expectedTo] = $this->computeExpectedCalendarPeriodBounds(
                    $type,
                    $nowBefore,
                    $fiscalYearShift
                );

                $this->assertSame(
                    [
                        'AND' => [
                            'closeDate>=' => $expectedFrom,
                            'closeDate<' => $expectedTo,
                        ],
                    ],
                    $actual,
                    "Mismatch for type '$type' in timezone '" . ($tzName ?? 'system(UTC)') . "'."
                );
            }
        }
    }

    /**
     * @return array{string, string}
     */
    private function computeExpectedCalendarPeriodBounds(
        string $type,
        DateTimeImmutable $now,
        int $fiscalYearShift
    ): array {
        $year = (int) $now->format('Y');
        $month = (int) $now->format('n');

        switch ($type) {
            case Type::CURRENT_MONTH:
                $from = $now->modify('first day of this month');
                $to = $from->modify('+1 month');
                break;

            case Type::LAST_MONTH:
                $from = $now->modify('first day of last month');
                $to = $from->modify('+1 month');
                break;

            case Type::NEXT_MONTH:
                $from = $now->modify('first day of next month');
                $to = $from->modify('+1 month');
                break;

            case Type::CURRENT_QUARTER:
                $quarter = (int) ceil($month / 3);
                $from = $now->setDate($year, 1, 1)->modify('+' . (($quarter - 1) * 3) . ' months');
                $to = $from->modify('+3 months');
                break;

            case Type::LAST_QUARTER:
                $quarter = (int) ceil($month / 3) - 1;
                $qYear = $year;
                if ($quarter === 0) {
                    $quarter = 4;
                    $qYear--;
                }
                $from = $now->setDate($qYear, 1, 1)->modify('+' . (($quarter - 1) * 3) . ' months');
                $to = $from->modify('+3 months');
                break;

            case Type::CURRENT_YEAR:
                $from = $now->setDate($year, 1, 1);
                $to = $from->modify('+1 year');
                break;

            case Type::LAST_YEAR:
                $from = $now->setDate($year - 1, 1, 1);
                $to = $from->modify('+1 year');
                break;

            case Type::CURRENT_FISCAL_YEAR:
                $fyYear = $month < ($fiscalYearShift + 1) ? $year - 1 : $year;
                $from = $now->setDate($fyYear, 1, 1)->modify('+' . $fiscalYearShift . ' months');
                $to = $from->modify('+1 year');
                break;

            case Type::LAST_FISCAL_YEAR:
                $fyYear = ($month < ($fiscalYearShift + 1) ? $year - 1 : $year) - 1;
                $from = $now->setDate($fyYear, 1, 1)->modify('+' . $fiscalYearShift . ' months');
                $to = $from->modify('+1 year');
                break;

            case Type::CURRENT_FISCAL_QUARTER:
                $qShift = (int) floor(($month - $fiscalYearShift - 1) / 3);
                $from = $now->setDate($year, 1, 1)
                    ->modify('+' . $fiscalYearShift . ' months')
                    ->modify(($qShift >= 0 ? '+' : '') . ($qShift * 3) . ' months');
                $to = $from->modify('+3 months');
                break;

            case Type::LAST_FISCAL_QUARTER:
                $qShift = (int) floor(($month - $fiscalYearShift - 1) / 3);
                $from = $now->setDate($year, 1, 1)
                    ->modify('+' . $fiscalYearShift . ' months')
                    ->modify(($qShift >= 0 ? '+' : '') . ($qShift * 3) . ' months')
                    ->modify('-3 months');
                $to = $from->modify('+3 months');
                break;

            default:
                throw new \InvalidArgumentException("Unexpected type '$type'.");
        }

        return [$from->format('Y-m-d'), $to->format('Y-m-d')];
    }

    public function testDateTimeTransformerBetweenDstNotOnAndAfterXDays(): void
    {
        $config = $this->createMock(Config::class);
        $applicationConfig = $this->createMock(Config\ApplicationConfig::class);
        $applicationConfig->method('getTimeZone')->willReturn('UTC');

        $transformer = new DefaultDateTimeItemTransformer($config, $applicationConfig);

        // 1. BETWEEN on 25-hour fall-back DST day (America/New_York 2026-11-01):
        //    00:00:00 EDT = 04:00:00 UTC; 23:59:59 EST = 2026-11-02 04:59:59 UTC (NOT 03:59:59 UTC).
        $fallBack = $transformer->transform(Item::fromRaw([
            'type' => Type::BETWEEN,
            'attribute' => 'dateStart',
            'value' => ['2026-11-01', '2026-11-01'],
            'dateTime' => true,
            'timeZone' => 'America/New_York',
        ]));
        $this->assertSame(
            ['2026-11-01 04:00:00', '2026-11-02 04:59:59'],
            $fallBack->getValue()
        );

        // 2. BETWEEN on 23-hour spring-forward DST day (America/New_York 2026-03-08):
        //    00:00:00 EST = 05:00:00 UTC; 23:59:59 EDT = 2026-03-09 03:59:59 UTC (NOT 04:59:59 UTC).
        $springForward = $transformer->transform(Item::fromRaw([
            'type' => Type::BETWEEN,
            'attribute' => 'dateStart',
            'value' => ['2026-03-08', '2026-03-08'],
            'dateTime' => true,
            'timeZone' => 'America/New_York',
        ]));
        $this->assertSame(
            ['2026-03-08 05:00:00', '2026-03-09 03:59:59'],
            $springForward->getValue()
        );

        // 3. NOT_ON must exclude the entire local calendar day in UTC (not dateStart != '2026-03-10').
        $notOn = $transformer->transform(Item::fromRaw([
            'type' => Type::NOT_ON,
            'attribute' => 'dateStart',
            'value' => '2026-03-10',
            'dateTime' => true,
            'timeZone' => 'Asia/Tokyo',
        ]));
        $this->assertSame(Type::OR, $notOn->getType());
        $this->assertSame([
            [
                'type' => Type::LESS_THAN,
                'attribute' => 'dateStart',
                'value' => '2026-03-09 15:00:00',
            ],
            [
                'type' => Type::GREATER_THAN,
                'attribute' => 'dateStart',
                'value' => '2026-03-10 14:59:59',
            ],
        ], $notOn->getRaw()['value']);

        // 4. AFTER_X_DAYS must end at (today + X) 23:59:59 in local timezone -> UTC
        //    (matching ItemGeneralConverter::processAfterXDays and complementing NEXT_X_DAYS).
        $tokyoTz = new DateTimeZone('Asia/Tokyo');
        $utcTz = new DateTimeZone('UTC');
        $nowBefore = new DateTimeImmutable('now', $tokyoTz);
        $afterX = $transformer->transform(Item::fromRaw([
            'type' => Type::AFTER_X_DAYS,
            'attribute' => 'dateStart',
            'value' => 5,
            'dateTime' => true,
            'timeZone' => 'Asia/Tokyo',
        ]));
        $nowAfter = new DateTimeImmutable('now', $tokyoTz);
        if ($nowBefore->format('Y-m-d') !== $nowAfter->format('Y-m-d')) {
            $nowBefore = $nowAfter;
            $afterX = $transformer->transform(Item::fromRaw([
                'type' => Type::AFTER_X_DAYS,
                'attribute' => 'dateStart',
                'value' => 5,
                'dateTime' => true,
                'timeZone' => 'Asia/Tokyo',
            ]));
        }

        $expectedCutoff = $nowBefore->modify('+5 day')->setTime(23, 59, 59)->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $this->assertSame(Type::GREATER_THAN, $afterX->getType());
        $this->assertSame($expectedCutoff, $afterX->getValue());
    }

    public function testDateTimeTransformerMidnightDstSpringForwardAndFallBackBoundaries(): void
    {
        $config = $this->createMock(Config::class);
        $applicationConfig = $this->createMock(Config\ApplicationConfig::class);
        $applicationConfig->method('getTimeZone')->willReturn('UTC');

        $transformer = new DefaultDateTimeItemTransformer($config, $applicationConfig);

        // FINDING-03a: Midnight DST spring-forward (America/Havana 2024-03-10: 00:00 -> 01:00 -04:00).
        // End of 2024-03-10 is 23:59:59 -04:00 = 2024-03-11 03:59:59 UTC (NOT 04:59:59 UTC).
        $havanaBetween = $transformer->transform(Item::fromRaw([
            'type' => Type::BETWEEN,
            'attribute' => 'dateStart',
            'value' => ['2024-03-01', '2024-03-10'],
            'dateTime' => true,
            'timeZone' => 'America/Havana',
        ]));
        $this->assertSame(
            ['2024-03-01 05:00:00', '2024-03-11 03:59:59'],
            $havanaBetween->getValue(),
            'BETWEEN must not spill +1h into next day on midnight spring-forward DST.'
        );

        $havanaNotOn = $transformer->transform(Item::fromRaw([
            'type' => Type::NOT_ON,
            'attribute' => 'dateStart',
            'value' => ' 2024-03-10 ',
            'dateTime' => true,
            'timeZone' => 'America/Havana',
        ]));
        $this->assertSame(
            '2024-03-11 03:59:59',
            $havanaNotOn->getRaw()['value'][1]['value'],
            'NOT_ON must trim whitespace and end at 23:59:59 local on midnight spring-forward DST.'
        );

        // Day before midnight spring-forward (America/Havana 2024-03-09: ends 23:59:59 -05:00 = 2024-03-10 04:59:59 UTC).
        $havanaDayBefore = $transformer->transform(Item::fromRaw([
            'type' => Type::ON,
            'attribute' => 'dateStart',
            'value' => '2024-03-09',
            'dateTime' => true,
            'timeZone' => 'America/Havana',
        ]));
        $this->assertSame(
            ['2024-03-09 05:00:00', '2024-03-10 04:59:59'],
            $havanaDayBefore->getValue()
        );

        // FINDING-03b: 23:00 DST fall-back (America/Santiago 2024-04-06: 23:59:59 -03:00 -> 23:00:00 -04:00).
        // True end of 2024-04-06 is the SECOND 23:59:59 (-04:00) = 2024-04-07 03:59:59 UTC (NOT 02:59:59 UTC).
        $santiagoBetween = $transformer->transform(Item::fromRaw([
            'type' => Type::BETWEEN,
            'attribute' => 'dateStart',
            'value' => ['2024-04-01', '2024-04-06'],
            'dateTime' => true,
            'timeZone' => 'America/Santiago',
        ]));
        $this->assertSame(
            ['2024-04-01 03:00:00', '2024-04-07 03:59:59'],
            $santiagoBetween->getValue(),
            'BETWEEN must include the second 23:00-23:59 hour on 23:00 fall-back DST.'
        );

        $santiagoNotOn = $transformer->transform(Item::fromRaw([
            'type' => Type::NOT_ON,
            'attribute' => 'dateStart',
            'value' => '2024-04-06',
            'dateTime' => true,
            'timeZone' => 'America/Santiago',
        ]));
        $this->assertSame(
            '2024-04-07 03:59:59',
            $santiagoNotOn->getRaw()['value'][1]['value'],
            'NOT_ON must exclude the second 23:00-23:59 hour on 23:00 fall-back DST.'
        );

        $santiagoAfter = $transformer->transform(Item::fromRaw([
            'type' => Type::AFTER,
            'attribute' => 'dateStart',
            'value' => '2024-04-06',
            'dateTime' => true,
            'timeZone' => 'America/Santiago',
        ]));
        $this->assertSame(
            '2024-04-07 03:59:59',
            $santiagoAfter->getValue(),
            'AFTER must start after the second 23:00-23:59 hour on 23:00 fall-back DST.'
        );

        // BLOCKER-1a: Autumn 01:00 -> 00:00 fall-back (America/Havana 2024-11-02 at 12:00:00, e.g. AFTER_X_DAYS).
        // True end of 2024-11-02 is 23:59:59 -04:00 = 2024-11-03 03:59:59 UTC (NOT 04:59:59 UTC).
        $toEndOfDay = new \ReflectionMethod($transformer, 'toEndOfLocalDayByDate');
        /** @var \DateTime $havanaAutumnEnd */
        $havanaAutumnEnd = $toEndOfDay->invoke(
            $transformer,
            '2024-11-02',
            new DateTimeZone('America/Havana')
        );
        $havanaAutumnEnd->setTimezone(new DateTimeZone('UTC'));
        $this->assertSame(
            '2024-11-03 03:59:59',
            $havanaAutumnEnd->format('Y-m-d H:i:s'),
            'toEndOfLocalDay() must not spill +1h into 2024-11-03 on autumn 01:00->00:00 fall-back.'
        );

        // BLOCKER-1b: 24:00 -> 23:00 fall-back (America/Ciudad_Juarez 2022-11-29).
        // True end of 2022-11-29 is the second 23:59:59 (-07:00) = 2022-11-30 06:59:59 UTC (NOT 05:59:59 UTC).
        $juarezBetween = $transformer->transform(Item::fromRaw([
            'type' => Type::BETWEEN,
            'attribute' => 'dateStart',
            'value' => ['2022-11-29', '2022-11-29'],
            'dateTime' => true,
            'timeZone' => 'America/Ciudad_Juarez',
        ]));
        $this->assertSame(
            ['2022-11-29 06:00:00', '2022-11-30 06:59:59'],
            $juarezBetween->getValue(),
            'BETWEEN must include the repeated 23:00 hour on 24:00->23:00 fall-back DST.'
        );

        // BLOCKER-1c: NEXT_X_DAYS and AFTER_X_DAYS must share the exact same end-of-local-day boundary.
        $nextX = $transformer->transform(Item::fromRaw([
            'type' => Type::NEXT_X_DAYS,
            'attribute' => 'dateStart',
            'value' => 3,
            'dateTime' => true,
            'timeZone' => 'America/Santiago',
        ]));
        $afterXSame = $transformer->transform(Item::fromRaw([
            'type' => Type::AFTER_X_DAYS,
            'attribute' => 'dateStart',
            'value' => 3,
            'dateTime' => true,
            'timeZone' => 'America/Santiago',
        ]));
        $this->assertSame(
            $afterXSame->getValue(),
            $nextX->getValue()[1],
            'NEXT_X_DAYS upper bound must match AFTER_X_DAYS cutoff with zero gap.'
        );
    }

    public function testConvertDateTimeDstStartOfDayAndNonMonotonicFallbackAndNuukOverflow(): void
    {
        $config = $this->createMock(Config::class);
        $applicationConfig = $this->createMock(Config\ApplicationConfig::class);
        $applicationConfig->method('getTimeZone')->willReturn('UTC');

        $transformer = new DefaultDateTimeItemTransformer($config, $applicationConfig);

        // 1. FINDING-05a: Start-of-local-day black hole on midnight fall-back transitions:
        //    Asia/Amman 2021-10-29 (00:59:59 +03:00 -> 00:00:00 +02:00):
        //    True start of 2021-10-29 is FIRST 00:00:00 (+03:00) = 2021-10-28 21:00:00 UTC (NOT 22:00:00 UTC!).
        $ammanOn = $transformer->transform(Item::fromRaw([
            'type' => Type::ON,
            'attribute' => 'dateStart',
            'value' => '2021-10-29',
            'dateTime' => true,
            'timeZone' => 'Asia/Amman',
        ]));
        $this->assertSame(
            ['2021-10-28 21:00:00', '2021-10-29 21:59:59'],
            $ammanOn->getValue(),
            'ON must start at the FIRST midnight (21:00:00 UTC) on Asia/Amman 2021-10-29 fall-back.'
        );

        $ammanPrev = $transformer->transform(Item::fromRaw([
            'type' => Type::ON,
            'attribute' => 'dateStart',
            'value' => '2021-10-28',
            'dateTime' => true,
            'timeZone' => 'Asia/Amman',
        ]));
        $this->assertSame(
            '2021-10-28 20:59:59',
            $ammanPrev->getValue()[1],
            'Adjacent days must partition UTC with zero gap on midnight fall-back.'
        );

        //    America/Havana 2025-11-02 (00:59:59 -04:00 -> 00:00:00 -05:00):
        //    True start is FIRST 00:00:00 (-04:00) = 2025-11-02 04:00:00 UTC (NOT 05:00:00 UTC!).
        $havanaFallOn = $transformer->transform(Item::fromRaw([
            'type' => Type::ON,
            'attribute' => 'dateStart',
            'value' => '2025-11-02',
            'dateTime' => true,
            'timeZone' => 'America/Havana',
        ]));
        $this->assertSame(
            ['2025-11-02 04:00:00', '2025-11-03 04:59:59'],
            $havanaFallOn->getValue(),
            'ON must start at FIRST midnight (04:00:00 UTC) on America/Havana 2025-11-02.'
        );

        $havanaBefore = $transformer->transform(Item::fromRaw([
            'type' => Type::BEFORE,
            'attribute' => 'dateStart',
            'value' => '2025-11-02',
            'dateTime' => true,
            'timeZone' => 'America/Havana',
        ]));
        $this->assertSame(
            '2025-11-02 04:00:00',
            $havanaBefore->getValue(),
            'BEFORE date-only on midnight fall-back must align with FIRST midnight.'
        );

        //    Antarctica/Vostok 2023-12-18 (+07:00 -> +05:00 at 02:00 -> 00:00):
        //    True start is FIRST midnight (2023-12-18 00:00:00 +07:00) = 2023-12-17 17:00:00 UTC (NOT 19:00:00 UTC!).
        $vostokOn = $transformer->transform(Item::fromRaw([
            'type' => Type::ON,
            'attribute' => 'dateStart',
            'value' => '2023-12-18',
            'dateTime' => true,
            'timeZone' => 'Antarctica/Vostok',
        ]));
        $this->assertSame(
            ['2023-12-17 17:00:00', '2023-12-18 18:59:59'],
            $vostokOn->getValue(),
            'ON must start at FIRST midnight (17:00:00 UTC) on Antarctica/Vostok 2023-12-18 (+07 -> +05).'
        );

        // 2. FINDING-05b: Non-monotonic 00:01 -> 23:01 fall-back (America/Goose_Bay 2010-11-06 & St_Johns):
        //    Clocks reach 2010-11-07 00:00 -03:00 for 1 minute then jump back to 2010-11-06 23:01 -04:00.
        //    True end of 2010-11-06 is 2010-11-06 23:59:59 -04:00 = 2010-11-07 03:59:59 UTC (NOT 02:59:59 UTC!).
        $gooseBayOn = $transformer->transform(Item::fromRaw([
            'type' => Type::ON,
            'attribute' => 'dateStart',
            'value' => '2010-11-06',
            'dateTime' => true,
            'timeZone' => 'America/Goose_Bay',
        ]));
        $this->assertSame(
            ['2010-11-06 03:00:00', '2010-11-07 03:59:59'],
            $gooseBayOn->getValue(),
            'ON must capture repeated 23:01..23:59 -04:00 on America/Goose_Bay 2010-11-06.'
        );

        // 3. FINDING-05c: America/Nuuk 2026-03-27 23:30:00 -02:00 + 1 day (NEXT_X_DAYS & AFTER_X_DAYS)
        //    must target 2026-03-28 (ends 2026-03-29 00:59:59 UTC), NOT overflow to 2026-03-29!
        //    And America/Havana 2025-11-02 12:00:00 -05:00 TODAY must start at 04:00:00 UTC (NOT 05:00:00 UTC)!
        $nuukClock = new class ($config, $applicationConfig) extends DefaultDateTimeItemTransformer {
            public string $fixedNow = '2026-03-27 23:30:00';

            protected function createNow(DateTimeZone $tz): \DateTime
            {
                return new \DateTime($this->fixedNow, $tz);
            }
        };

        $nuukNext1 = $nuukClock->transform(Item::fromRaw([
            'type' => Type::NEXT_X_DAYS,
            'attribute' => 'dateStart',
            'value' => 1,
            'dateTime' => true,
            'timeZone' => 'America/Nuuk',
        ]));
        $this->assertSame(
            '2026-03-29 00:59:59',
            $nuukNext1->getValue()[1],
            'NEXT_X_DAYS=1 from America/Nuuk 2026-03-27 23:30 must end at 2026-03-28 22:59:59 -02:00 (00:59:59 UTC), not +24h.'
        );

        $nuukAfter1 = $nuukClock->transform(Item::fromRaw([
            'type' => Type::AFTER_X_DAYS,
            'attribute' => 'dateStart',
            'value' => 1,
            'dateTime' => true,
            'timeZone' => 'America/Nuuk',
        ]));
        $this->assertSame(
            '2026-03-29 00:59:59',
            $nuukAfter1->getValue(),
            'AFTER_X_DAYS=1 from America/Nuuk 2026-03-27 23:30 must end at 2026-03-29 00:59:59 UTC.'
        );

        $nuukClock->fixedNow = '2025-11-02 12:00:00';
        $havanaToday = $nuukClock->transform(Item::fromRaw([
            'type' => Type::TODAY,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'America/Havana',
        ]));
        $this->assertSame(
            ['2025-11-02 04:00:00', '2025-11-03 04:59:59'],
            $havanaToday->getValue(),
            'TODAY at America/Havana 2025-11-02 12:00 must start at FIRST midnight (04:00:00 UTC).'
        );
    }

    public function testCalendarPeriodDateTimeFiltersDstTransitionsAndClockSeam(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'fiscalYearShift' ? 9 : $default
        );

        $applicationConfig = $this->createMock(Config\ApplicationConfig::class);
        $applicationConfig->method('getTimeZone')->willReturn('UTC');

        $clockTransformer = new class ($config, $applicationConfig) extends DefaultDateTimeItemTransformer {
            public string $fixedNow = '2037-11-15 12:00:00';

            protected function createNow(DateTimeZone $tz): \DateTime
            {
                return new \DateTime($this->fixedNow, $tz);
            }
        };

        // 1. America/Havana 2037-11-01 has a midnight fall-back (01:00 -> 00:00, -04:00 -> -05:00).
        //    CURRENT_MONTH on 2037-11-15 must start at FIRST midnight (04:00:00 UTC), NOT 05:00:00 UTC!
        $havanaMonth = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::CURRENT_MONTH,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'America/Havana',
        ]));
        $this->assertSame(
            ['2037-11-01 04:00:00', '2037-12-01 04:59:59'],
            $havanaMonth->getValue(),
            'AUDIT-06: CURRENT_MONTH on America/Havana 2037-11-15 must start at FIRST midnight (04:00:00 UTC).'
        );

        // 2. America/Asuncion 2023-10-01 skips midnight (00:00 -> 01:00 -03:00 = 04:00:00 UTC).
        //    CURRENT_MONTH, CURRENT_QUARTER, CURRENT_FISCAL_YEAR (shift=9 -> Oct 1), CURRENT_FISCAL_QUARTER
        //    must NOT spill +1 hour into the next period!
        $clockTransformer->fixedNow = '2023-10-15 12:00:00';

        $asuncionMonth = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::CURRENT_MONTH,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'America/Asuncion',
        ]));
        $this->assertSame(
            ['2023-10-01 04:00:00', '2023-11-01 02:59:59'],
            $asuncionMonth->getValue(),
            'AUDIT-06: CURRENT_MONTH on America/Asuncion 2023-10-15 must not spill +1h into November.'
        );

        $asuncionQuarter = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::CURRENT_QUARTER,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'America/Asuncion',
        ]));
        $this->assertSame(
            ['2023-10-01 04:00:00', '2024-01-01 02:59:59'],
            $asuncionQuarter->getValue(),
            'AUDIT-06: CURRENT_QUARTER on America/Asuncion 2023-10-15 must not spill +1h into 2024.'
        );

        $asuncionFiscalYear = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::CURRENT_FISCAL_YEAR,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'America/Asuncion',
        ]));
        $this->assertSame(
            ['2023-10-01 04:00:00', '2024-10-01 03:59:59'],
            $asuncionFiscalYear->getValue(),
            'AUDIT-06: CURRENT_FISCAL_YEAR on America/Asuncion 2023-10-15 must honor createNow() and not spill +1h.'
        );

        $asuncionFiscalQuarter = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::CURRENT_FISCAL_QUARTER,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'America/Asuncion',
        ]));
        $this->assertSame(
            ['2023-10-01 04:00:00', '2024-01-01 02:59:59'],
            $asuncionFiscalQuarter->getValue(),
            'AUDIT-06: CURRENT_FISCAL_QUARTER on America/Asuncion 2023-10-15 must honor createNow() and not spill +1h.'
        );

        // 3. NEXT_MONTH from America/Asuncion 2023-09-15 = October 2023.
        $clockTransformer->fixedNow = '2023-09-15 12:00:00';
        $asuncionNextMonth = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::NEXT_MONTH,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'America/Asuncion',
        ]));
        $this->assertSame(
            ['2023-10-01 04:00:00', '2023-11-01 02:59:59'],
            $asuncionNextMonth->getValue(),
            'AUDIT-06: NEXT_MONTH from America/Asuncion 2023-09-15 must match exact October 2023 local bounds.'
        );

        // 4. CURRENT_YEAR and LAST_YEAR must use createNow() clock seam (2023 / 2022, not wall-clock year).
        $currentYear = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::CURRENT_YEAR,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'UTC',
        ]));
        $this->assertSame(
            ['2023-01-01 00:00:00', '2023-12-31 23:59:59'],
            $currentYear->getValue(),
            'AUDIT-06: CURRENT_YEAR must honor createNow() clock seam.'
        );

        $lastYear = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::LAST_YEAR,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'UTC',
        ]));
        $this->assertSame(
            ['2022-01-01 00:00:00', '2022-12-31 23:59:59'],
            $lastYear->getValue(),
            'AUDIT-06: LAST_YEAR must honor createNow() clock seam.'
        );

        // 5. LAST_MONTH year rollover (Jan -> Dec), LAST_QUARTER Q1 -> Q4, and fiscal year before shift month (month < fiscalYearShift + 1).
        $clockTransformer->fixedNow = '2024-01-15 12:00:00';
        $lastMonthJanRollover = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::LAST_MONTH,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'UTC',
        ]));
        $this->assertSame(
            ['2023-12-01 00:00:00', '2023-12-31 23:59:59'],
            $lastMonthJanRollover->getValue(),
            'AUDIT-06: LAST_MONTH on January must roll back to December of previous year.'
        );

        $lastQuarterQ1 = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::LAST_QUARTER,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'UTC',
        ]));
        $this->assertSame(
            ['2023-10-01 00:00:00', '2023-12-31 23:59:59'],
            $lastQuarterQ1->getValue(),
            'AUDIT-06: LAST_QUARTER in Q1 must roll back to Q4 of previous year.'
        );

        // fiscalYearShift=9 => fiscal year starts Oct 1; Jan 2024 belongs to FY 2023-10-01..2024-09-30 (Q2 = Jan-Mar).
        $currentFyBeforeShift = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::CURRENT_FISCAL_YEAR,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'America/Asuncion',
        ]));
        $this->assertSame(
            ['2023-10-01 04:00:00', '2024-10-01 03:59:59'],
            $currentFyBeforeShift->getValue(),
            'AUDIT-06: CURRENT_FISCAL_YEAR when month < fiscalYearShift + 1 must anchor to previous calendar year.'
        );

        $lastFyBeforeShift = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::LAST_FISCAL_YEAR,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'UTC',
        ]));
        $this->assertSame(
            ['2022-10-01 00:00:00', '2023-09-30 23:59:59'],
            $lastFyBeforeShift->getValue(),
            'AUDIT-06: LAST_FISCAL_YEAR when month < fiscalYearShift + 1 must cover prior fiscal year.'
        );

        $lastFiscalQuarter = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::LAST_FISCAL_QUARTER,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'America/Asuncion',
        ]));
        $this->assertSame(
            ['2023-10-01 04:00:00', '2024-01-01 02:59:59'],
            $lastFiscalQuarter->getValue(),
            'AUDIT-06: LAST_FISCAL_QUARTER from Jan 2024 must match Oct-Dec 2023 local bounds without DST spill.'
        );

        // 6. LAST_MONTH on Mar 31 of a leap year (2024-03-31 -> Feb 1..Feb 29, no March overflow!).
        $clockTransformer->fixedNow = '2024-03-31 12:00:00';
        $lastMonthLeapFeb = $clockTransformer->transform(Item::fromRaw([
            'type' => Type::LAST_MONTH,
            'attribute' => 'dateStart',
            'dateTime' => true,
            'timeZone' => 'UTC',
        ]));
        $this->assertSame(
            ['2024-02-01 00:00:00', '2024-02-29 23:59:59'],
            $lastMonthLeapFeb->getValue(),
            'AUDIT-06: LAST_MONTH on 2024-03-31 must return leap February 1..29 without overflowing.'
        );
    }

    public function testR14F5bArrayNoneOfIsEmptyAndNotLinkedWithCorrelateForeignAliasAndSnakeCaseTable(): void
    {
        $config = $this->createMock(Config::class);
        $applicationConfig = $this->createMock(Config\ApplicationConfig::class);
        $applicationConfig->method('getTimeZone')->willReturn('UTC');
        $metadata = $this->createMock(Metadata::class);

        $randomStringGenerator = $this->createMock(RandomStringGenerator::class);
        $randomStringGenerator->method('generate')->willReturn('Rnd1');

        $parentAccountRelDefs = $this->createMock(\Espo\ORM\Defs\RelationDefs::class);
        $parentAccountRelDefs->method('getForeignEntityType')->willReturn('Account');
        $parentAccountRelDefs->method('getType')->willReturn(Entity::BELONGS_TO);

        $teamsRelDefs = $this->createMock(\Espo\ORM\Defs\RelationDefs::class);
        $teamsRelDefs->method('getType')->willReturn(Entity::MANY_MANY);
        $teamsRelDefs->method('getForeignMidKey')->willReturn('teamId');

        $childrenRelDefs = $this->createMock(\Espo\ORM\Defs\RelationDefs::class);
        $childrenRelDefs->method('getType')->willReturn(Entity::HAS_MANY);

        $tagsAttrDefs = $this->createMock(\Espo\ORM\Defs\AttributeDefs::class);
        $tagsAttrDefs->method('getType')->willReturn(Entity::JSON_ARRAY);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasRelation')->willReturn(true);
        $entityDefs->method('getRelation')->willReturnMap([
            ['parentAccount', $parentAccountRelDefs],
            ['teams', $teamsRelDefs],
            ['children', $childrenRelDefs],
        ]);
        $entityDefs->method('getAttribute')->willReturnMap([
            ['tags', $tagsAttrDefs],
        ]);

        $ormDefs = $this->createMock(ORMDefs::class);
        $ormDefs->method('getEntity')->with('DocumentFolder')->willReturn($entityDefs);

        $itemConverter = new ItemGeneralConverter(
            'DocumentFolder',
            $this->user,
            new DefaultDateTimeItemTransformer($config, $applicationConfig),
            $this->scanner,
            $this->itemConverterFactory,
            $randomStringGenerator,
            $ormDefs,
            $config,
            $metadata,
            $applicationConfig,
        );

        // 1. Foreign arrayNoneOf must correlate against the LEFT JOIN alias ($arrayAlias.id), NOT account.id.
        $qb1 = QueryBuilder::create()->from('DocumentFolder');
        $whereNoneOf = $itemConverter->convert(
            $qb1,
            Item::fromRaw([
                'type' => Type::ARRAY_NONE_OF,
                'attribute' => 'parentAccount.tags',
                'value' => ['vip'],
            ])
        );
        $subNoneOf = $whereNoneOf->getRaw()['NOT']['EXISTS'];
        $this->assertInstanceOf(Select::class, $subNoneOf);
        $this->assertSame(
            'parentAccountArrayFilterRnd1.id',
            $subNoneOf->getRaw()['whereClause']['entityId:'] ?? null,
            'R14-F5B: Foreign arrayNoneOf must correlate against joined alias parentAccountArrayFilterRnd1.id.'
        );

        // 2. Foreign arrayIsEmpty must correlate against the LEFT JOIN alias ($arrayAlias.id), NOT account.id.
        $qb2 = QueryBuilder::create()->from('DocumentFolder');
        $whereIsEmpty = $itemConverter->convert(
            $qb2,
            Item::fromRaw([
                'type' => Type::ARRAY_IS_EMPTY,
                'attribute' => 'parentAccount.tags',
            ])
        );
        $subIsEmpty = $whereIsEmpty->getRaw()['NOT']['EXISTS'];
        $this->assertInstanceOf(Select::class, $subIsEmpty);
        $this->assertSame(
            'parentAccountArrayFilterRnd1.id',
            $subIsEmpty->getRaw()['whereClause']['entityId:'] ?? null,
            'R14-F5B: Foreign arrayIsEmpty must correlate against joined alias parentAccountArrayFilterRnd1.id.'
        );

        // 3. Direct arrayNoneOf / arrayIsEmpty on multi-word DocumentFolder must pin fromAlias=documentFolder
        //    and correlate against documentFolder.id (matching BaseMapper::addFromAliasToSelectQuery()).
        $qb3 = QueryBuilder::create()->from('DocumentFolder');
        $whereDirectNoneOf = $itemConverter->convert(
            $qb3,
            Item::fromRaw([
                'type' => Type::ARRAY_NONE_OF,
                'attribute' => 'tags',
                'value' => ['vip'],
            ])
        );
        $subDirectNoneOf = $whereDirectNoneOf->getRaw()['NOT']['EXISTS'];
        $this->assertInstanceOf(Select::class, $subDirectNoneOf);
        $this->assertSame(
            'documentFolder',
            $qb3->build()->getFromAlias(),
            'R16-F1: Direct arrayNoneOf must pin fromAlias=documentFolder on outer SelectBuilder.'
        );
        $this->assertSame(
            'documentFolder.id',
            $subDirectNoneOf->getRaw()['whereClause']['entityId:'] ?? null,
            'R16-F1: Direct arrayNoneOf on multi-word entity must correlate against pinned documentFolder.id.'
        );

        // 4. Custom fromAlias must be respected for direct arrayIsEmpty and notLinkedWith.
        $qb4 = QueryBuilder::create()->from('DocumentFolder', 'df');
        $whereAliasIsEmpty = $itemConverter->convert(
            $qb4,
            Item::fromRaw([
                'type' => Type::ARRAY_IS_EMPTY,
                'attribute' => 'tags',
            ])
        );
        $subAliasIsEmpty = $whereAliasIsEmpty->getRaw()['NOT']['EXISTS'];
        $this->assertInstanceOf(Select::class, $subAliasIsEmpty);
        $this->assertSame(
            'df.id',
            $subAliasIsEmpty->getRaw()['whereClause']['entityId:'] ?? null,
            'R14-F5B: Direct arrayIsEmpty must respect custom fromAlias.'
        );

        $qb5 = QueryBuilder::create()->from('DocumentFolder');
        $whereNotLinkedMany = $itemConverter->convert(
            $qb5,
            Item::fromRaw([
                'type' => Type::IS_NOT_LINKED_WITH,
                'attribute' => 'teams',
                'value' => ['team-1'],
            ])
        );
        $subNotLinkedMany = $whereNotLinkedMany->getRaw()['NOT']['EXISTS'];
        $this->assertInstanceOf(Select::class, $subNotLinkedMany);
        $this->assertSame('documentFolder', $qb5->build()->getFromAlias());
        $this->assertStringContainsString(
            'documentFolder.id',
            json_encode($subNotLinkedMany->getRaw()['whereClause'] ?? [], JSON_THROW_ON_ERROR),
            'R16-F1: notLinkedWith MANY_MANY on multi-word entity must correlate against pinned documentFolder.id.'
        );

        $qb6 = QueryBuilder::create()->from('DocumentFolder');
        $whereNotLinkedHasMany = $itemConverter->convert(
            $qb6,
            Item::fromRaw([
                'type' => Type::IS_NOT_LINKED_WITH,
                'attribute' => 'children',
                'value' => ['child-1'],
            ])
        );
        $subNotLinkedHasMany = $whereNotLinkedHasMany->getRaw()['NOT']['EXISTS'];
        $this->assertInstanceOf(Select::class, $subNotLinkedHasMany);
        $this->assertSame('documentFolder', $qb6->build()->getFromAlias());
        $this->assertStringContainsString(
            'documentFolder.id',
            json_encode($subNotLinkedHasMany->getRaw()['whereClause'] ?? [], JSON_THROW_ON_ERROR),
            'R16-F1: notLinkedWith HAS_MANY on multi-word entity must correlate against pinned documentFolder.id.'
        );

        // 5. groupProcessSubQuery (NOT / SUBQUERY_IN / SUBQUERY_NOT_IN) must preserve pinned fromAlias.
        $qb7 = QueryBuilder::create()->from('DocumentFolder');
        $whereNotSub = $itemConverter->convert(
            $qb7,
            Item::fromRaw([
                'type' => Type::NOT,
                'value' => [
                    [
                        'type' => Type::IS_NOT_LINKED_WITH,
                        'attribute' => 'teams',
                        'value' => ['team-1'],
                    ],
                ],
            ])
        );
        $innerSub = $whereNotSub->getRaw()['id!=s'] ?? null;
        $this->assertInstanceOf(Select::class, $innerSub);
        $this->assertSame(
            'documentFolder',
            $innerSub->getFromAlias(),
            'R16-F1: groupProcessSubQuery() must preserve pinned fromAlias on inner subquery.'
        );

        // 6. R19-F3: Outer fromAlias === 'sq' must NOT collide with hardcoded inner 'sq' alias
        //    in processNotLinkedWith() (would otherwise turn correlation into tautological sq.id = sq.id).
        $qbSqMany = QueryBuilder::create()->from('DocumentFolder', 'sq');
        $whereSqMany = $itemConverter->convert(
            $qbSqMany,
            Item::fromRaw([
                'type' => Type::IS_NOT_LINKED_WITH,
                'attribute' => 'teams',
                'value' => ['team-1'],
            ])
        );
        $subSqMany = $whereSqMany->getRaw()['NOT']['EXISTS'];
        $this->assertInstanceOf(Select::class, $subSqMany);
        $this->assertNotSame(
            'sq',
            $subSqMany->getFromAlias(),
            'R19-F3: notLinkedWith MANY_MANY inner subquery alias must not collide with outer alias "sq".'
        );
        $this->assertStringContainsString(
            $subSqMany->getFromAlias() . '.id',
            json_encode($subSqMany->getRaw()['whereClause'] ?? [], JSON_THROW_ON_ERROR)
        );
        $this->assertStringContainsString(
            'sq.id',
            json_encode($subSqMany->getRaw()['whereClause'] ?? [], JSON_THROW_ON_ERROR)
        );

        $qbSqHasMany = QueryBuilder::create()->from('DocumentFolder', 'sq');
        $whereSqHasMany = $itemConverter->convert(
            $qbSqHasMany,
            Item::fromRaw([
                'type' => Type::IS_NOT_LINKED_WITH,
                'attribute' => 'children',
                'value' => ['child-1'],
            ])
        );
        $subSqHasMany = $whereSqHasMany->getRaw()['NOT']['EXISTS'];
        $this->assertInstanceOf(Select::class, $subSqHasMany);
        $this->assertNotSame(
            'sq',
            $subSqHasMany->getFromAlias(),
            'R19-F3: notLinkedWith HAS_MANY inner subquery alias must not collide with outer alias "sq".'
        );
        $this->assertSame(
            'sq.id',
            $subSqHasMany->getRaw()['whereClause'][$subSqHasMany->getFromAlias() . '.id:'] ?? null,
            'R19-F3: notLinkedWith HAS_MANY must correlate innerAlias.id against outer sq.id.'
        );
    }
}
