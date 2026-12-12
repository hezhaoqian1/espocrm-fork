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

namespace tests\unit\Espo\Tools\WorkingTime;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Field\Date;
use Espo\Core\Field\DateTime;
use Espo\Core\Field\Link;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Entities\WorkingTimeCalendar;
use Espo\Entities\WorkingTimeRange;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\WorkingTime\Calendar;
use Espo\Tools\WorkingTime\Calendar\Time;
use Espo\Tools\WorkingTime\Calendar\TimeRange;
use Espo\Tools\WorkingTime\Calendar\WorkingDate;
use Espo\Tools\WorkingTime\Calendar\WorkingWeekday;
use Espo\Tools\WorkingTime\CalendarUtility;
use Espo\Tools\WorkingTime\Extractor;
use Espo\Tools\WorkingTime\SpecificCalendar;
use Espo\Tools\WorkingTime\TeamCalendar;
use Espo\Tools\WorkingTime\UserCalendar;
use Espo\Tools\WorkingTime\Util\CalendarUtil;
use PHPUnit\Framework\TestCase;
use Throwable;

class WorkingTimeHardeningTest extends TestCase
{
    private function createMonFriCalendar(string $timezone = 'UTC'): Calendar
    {
        $calendar = $this->createMock(Calendar::class);
        $calendar->method('getTimezone')->willReturn(new DateTimeZone($timezone));
        $calendar->method('getWorkingDates')->willReturn([]);
        $calendar->method('getNonWorkingDates')->willReturn([]);

        $ranges = [new TimeRange(new Time(9, 0), new Time(17, 0))];

        $calendar->method('getWorkingWeekdays')->willReturn([
            new WorkingWeekday(1, $ranges),
            new WorkingWeekday(2, $ranges),
            new WorkingWeekday(3, $ranges),
            new WorkingWeekday(4, $ranges),
            new WorkingWeekday(5, $ranges),
        ]);

        return $calendar;
    }

    public function testAddWorkingDaysDoesNotDoubleCountChunkBoundary(): void
    {
        $calendar = $this->createMonFriCalendar('UTC');
        $utility = new CalendarUtility($calendar, new Extractor());

        // 2023-01-01 is Sunday; 25 Mon-Fri working days from 2023-01-02 lands on Fri 2023-02-03.
        // Chunk 1 ends on Wed 2023-02-01 (a working day); chunk 2 must NOT count 2023-02-01 again.
        $result25 = $utility->addWorkingDays(DateTime::fromString('2023-01-01 00:00:00'), 25);
        $this->assertNotNull($result25);
        $this->assertSame('2023-02-03 00:00:00', $result25->toString());

        // 50 Mon-Fri working days = 10 full weeks from Mon 2023-01-02 -> Fri 2023-03-10.
        $result50 = $utility->addWorkingDays(DateTime::fromString('2023-01-01 00:00:00'), 50);
        $this->assertNotNull($result50);
        $this->assertSame('2023-03-10 00:00:00', $result50->toString());

        // Non-UTC timezone across chunk boundary: 2023-01-01 00:00 UTC is 2023-01-01 09:00 Asia/Tokyo (Sun).
        // 25 working days from Mon 2023-01-02 -> Fri 2023-02-03 00:00 Asia/Tokyo (= 2023-02-02 15:00 UTC).
        $tokyoUtility = new CalendarUtility($this->createMonFriCalendar('Asia/Tokyo'), new Extractor());
        $resultTokyo = $tokyoUtility->addWorkingDays(DateTime::fromString('2023-01-01 00:00:00'), 25);
        $this->assertNotNull($resultTokyo);
        $this->assertSame('2023-02-03', $resultTokyo->toDateTime()->format('Y-m-d'));
    }

    public function testAddWorkingDaysBoundsStepAndClampsToMaxPeriodOnLargeDays(): void
    {
        $calendar = $this->createMock(Calendar::class);
        $calendar->method('getTimezone')->willReturn(new DateTimeZone('UTC'));

        $time = DateTime::fromString('2023-01-01 00:00:00');
        $max = $time->modify('+2 years');

        $capturedTo = [];
        $extractor = $this->createMock(Extractor::class);
        $extractor
            ->expects($this->atLeastOnce())
            ->method('extractAllDay')
            ->willReturnCallback(function (Calendar $cal, DateTime $from, DateTime $to) use (&$capturedTo): array {
                $capturedTo[] = $to;

                return [];
            });

        $utility = new CalendarUtility($calendar, $extractor);
        $result = $utility->addWorkingDays($time, 100000);

        $this->assertNull($result);
        $this->assertCount(1, $capturedTo);
        foreach ($capturedTo as $to) {
            $this->assertTrue(
                $to->isLessThanOrEqualTo($max),
                'extractAllDay $to (' . $to->toString() . ') exceeded MAX_YEARS_PERIOD (' . $max->toString() . ').'
            );
        }
    }

    public function testAddWorkingDaysReturnsNullWhenDaysExceedMaxYearsPeriod(): void
    {
        $calendar = $this->createMonFriCalendar('UTC');
        $utility = new CalendarUtility($calendar, new Extractor());

        // 2 years (2023-01-01..2025-01-01) has ~522 Mon-Fri working days, so 600 must return null.
        $result = $utility->addWorkingDays(DateTime::fromString('2023-01-01 00:00:00'), 600);

        $this->assertNull($result);
    }

    public function testAddWorkingDaysDoesNotCrashOnPhpIntMax(): void
    {
        $calendar = $this->createMonFriCalendar('UTC');
        $utility = new CalendarUtility($calendar, new Extractor());

        $thrown = null;
        $result = null;

        try {
            $result = $utility->addWorkingDays(DateTime::fromString('2023-01-01 00:00:00'), PHP_INT_MAX);
        } catch (Throwable $e) {
            $thrown = $e;
        }

        $this->assertNull(
            $thrown,
            $thrown ? 'Unexpected exception on PHP_INT_MAX: ' . $thrown::class . ': ' . $thrown->getMessage() : ''
        );
        $this->assertNull($result);
    }

    public function testFindClosestWorkingTimeClampsToMaxPeriod(): void
    {
        $tz = new DateTimeZone('America/New_York');
        // 2023-03-02 02:30 + 10 days hits 2023-03-12 02:30 (US DST spring-forward gap -> shifts to 03:30),
        // causing the 20th +10d step to overshoot $time->modify('+200 days') by 1 hour unless clamped.
        $time = DateTime::fromDateTime(new DateTimeImmutable('2023-03-02 02:30:00', $tz));
        $max = $time->modify('+200 days');

        $calendar = $this->createMock(Calendar::class);
        $calendar->method('getTimezone')->willReturn($tz);

        $capturedTo = [];
        $extractor = $this->createMock(Extractor::class);
        $extractor
            ->expects($this->atLeastOnce())
            ->method('extract')
            ->willReturnCallback(function (Calendar $cal, DateTime $from, DateTime $to) use (&$capturedTo): array {
                $capturedTo[] = $to;

                return [];
            });

        $utility = new CalendarUtility($calendar, $extractor);
        $result = $utility->findClosestWorkingTime($time);

        $this->assertNull($result);
        foreach ($capturedTo as $to) {
            $this->assertTrue(
                $to->isLessThanOrEqualTo($max),
                'extract $to (' . $to->toDateTime()->format('c') . ') exceeded max (' . $max->toDateTime()->format('c') . ').'
            );
        }
    }

    public function testExtractShortCircuitsWhenFromIsGreaterThanTo(): void
    {
        $calendar = $this->createMock(Calendar::class);
        $calendar->method('getTimezone')->willReturn(new DateTimeZone('UTC'));
        $calendar->expects($this->never())->method('getWorkingDates');
        $calendar->expects($this->never())->method('getNonWorkingDates');

        $extractor = new Extractor();

        $this->assertSame([], $extractor->extract(
            $calendar,
            DateTime::fromString('2022-01-10 00:00:00'),
            DateTime::fromString('2022-01-05 00:00:00')
        ));
        $this->assertSame([], $extractor->extract(
            $calendar,
            DateTime::fromString('2022-01-03 15:00:00'),
            DateTime::fromString('2022-01-03 11:00:00')
        ));
    }

    public function testExtractAllDayShortCircuitsWhenFromIsGreaterThanTo(): void
    {
        $calendar = $this->createMock(Calendar::class);
        $calendar->method('getTimezone')->willReturn(new DateTimeZone('UTC'));
        $calendar->method('getWorkingWeekdays')->willReturn([
            new WorkingWeekday(1, [new TimeRange(new Time(9, 0), new Time(17, 0))]),
        ]);
        $calendar->expects($this->never())->method('getWorkingDates');
        $calendar->expects($this->never())->method('getNonWorkingDates');

        $extractor = new Extractor();

        // Same-day inverted (Mon 15:00 > Mon 11:00) and cross-day inverted must both return [].
        $this->assertSame([], $extractor->extractAllDay(
            $calendar,
            DateTime::fromString('2022-01-03 15:00:00'),
            DateTime::fromString('2022-01-03 11:00:00')
        ));
        $this->assertSame([], $extractor->extractAllDay(
            $calendar,
            DateTime::fromString('2022-01-10 00:00:00'),
            DateTime::fromString('2022-01-05 00:00:00')
        ));
    }

    public function testExtractInversionReturnsEmptyWhenFromIsGreaterThanTo(): void
    {
        $calendar = $this->createMock(Calendar::class);
        $calendar->method('getTimezone')->willReturn(new DateTimeZone('UTC'));
        $calendar->expects($this->never())->method('getWorkingDates');
        $calendar->expects($this->never())->method('getNonWorkingDates');

        $extractor = new Extractor();

        $this->assertSame([], $extractor->extractInversion(
            $calendar,
            DateTime::fromString('2022-01-10 00:00:00'),
            DateTime::fromString('2022-01-05 00:00:00')
        ));
        $this->assertSame([], $extractor->extractInversion(
            $calendar,
            DateTime::fromString('2022-01-03 15:00:00'),
            DateTime::fromString('2022-01-03 11:00:00')
        ));
    }

    public function testExtractAllDayInversionReturnsEmptyWhenFromIsGreaterThanTo(): void
    {
        $calendar = $this->createMock(Calendar::class);
        $calendar->method('getTimezone')->willReturn(new DateTimeZone('UTC'));
        $calendar->method('getWorkingWeekdays')->willReturn([
            new WorkingWeekday(1, [new TimeRange(new Time(9, 0), new Time(17, 0))]),
        ]);
        $calendar->expects($this->never())->method('getWorkingDates');
        $calendar->expects($this->never())->method('getNonWorkingDates');

        $extractor = new Extractor();

        $this->assertSame([], $extractor->extractAllDayInversion(
            $calendar,
            DateTime::fromString('2022-01-10 00:00:00'),
            DateTime::fromString('2022-01-05 00:00:00')
        ));
        $this->assertSame([], $extractor->extractAllDayInversion(
            $calendar,
            DateTime::fromString('2022-01-03 15:00:00'),
            DateTime::fromString('2022-01-03 11:00:00')
        ));
    }

    public function testExtractorPreIndexesDatesAndWeekdaysOncePerExtractCall(): void
    {
        $workingDate = $this->createMock(WorkingDate::class);
        $workingDate->expects($this->once())->method('getDate')->willReturn(new Date('2022-01-05'));
        $workingDate->method('getRanges')->willReturn([
            new TimeRange(new Time(10, 0), new Time(12, 0)),
        ]);

        $nonWorkingDate = $this->createMock(WorkingDate::class);
        $nonWorkingDate->expects($this->once())->method('getDate')->willReturn(new Date('2022-01-06'));

        $weekday = $this->createMock(WorkingWeekday::class);
        $weekday->expects($this->once())->method('getWeekday')->willReturn(1);
        $weekday->method('getRanges')->willReturn([
            new TimeRange(new Time(9, 0), new Time(17, 0)),
        ]);

        $calendar = $this->createMock(Calendar::class);
        $calendar->method('getTimezone')->willReturn(new DateTimeZone('UTC'));
        $calendar->method('getWorkingDates')->willReturn([$workingDate]);
        $calendar->method('getNonWorkingDates')->willReturn([$nonWorkingDate]);
        $calendar->method('getWorkingWeekdays')->willReturn([$weekday]);

        $extractor = new Extractor();
        $list = $extractor->extract(
            $calendar,
            DateTime::fromString('2022-01-03 00:00:00'),
            DateTime::fromString('2022-01-12 23:59:59')
        );

        // Mon Jan 3, Wed Jan 5 (working date), Mon Jan 10 -> 3 ranges.
        $this->assertCount(3, $list);
        $this->assertSame('2022-01-03 09:00:00', $list[0][0]->toString());
        $this->assertSame('2022-01-05 10:00:00', $list[1][0]->toString());
        $this->assertSame('2022-01-10 09:00:00', $list[2][0]->toString());
    }

    public function testExtractorPreIndexesDatesAndWeekdaysOncePerExtractAllDayCall(): void
    {
        $workingDate = $this->createMock(WorkingDate::class);
        $workingDate->expects($this->once())->method('getDate')->willReturn(new Date('2022-01-05'));

        $nonWorkingDate = $this->createMock(WorkingDate::class);
        $nonWorkingDate->expects($this->once())->method('getDate')->willReturn(new Date('2022-01-06'));

        $weekday = $this->createMock(WorkingWeekday::class);
        $weekday->expects($this->once())->method('getWeekday')->willReturn(1);

        $calendar = $this->createMock(Calendar::class);
        $calendar->method('getTimezone')->willReturn(new DateTimeZone('UTC'));
        $calendar->method('getWorkingDates')->willReturn([$workingDate]);
        $calendar->method('getNonWorkingDates')->willReturn([$nonWorkingDate]);
        $calendar->method('getWorkingWeekdays')->willReturn([$weekday]);

        $extractor = new Extractor();
        $list = $extractor->extractAllDay(
            $calendar,
            DateTime::fromString('2022-01-03 00:00:00'),
            DateTime::fromString('2022-01-12 23:59:59')
        );

        $this->assertCount(3, $list);
        $this->assertSame('2022-01-03 00:00:00', $list[0][0]->toString());
        $this->assertSame('2022-01-05 00:00:00', $list[1][0]->toString());
        $this->assertSame('2022-01-10 00:00:00', $list[2][0]->toString());
    }

    public function testExtractorPreservesFirstMatchSemanticsAndNonUtcTimezoneMatching(): void
    {
        $calendar = $this->createMock(Calendar::class);
        $calendar->method('getTimezone')->willReturn(new DateTimeZone('Asia/Tokyo'));
        $calendar->method('getWorkingDates')->willReturn([
            new WorkingDate(new Date('2022-01-05'), [new TimeRange(new Time(8, 0), new Time(10, 0))]),
            new WorkingDate(new Date('2022-01-05'), [new TimeRange(new Time(14, 0), new Time(16, 0))]),
        ]);
        $calendar->method('getNonWorkingDates')->willReturn([
            new WorkingDate(new Date('2022-01-04')),
        ]);
        $calendar->method('getWorkingWeekdays')->willReturn([
            new WorkingWeekday(1, [new TimeRange(new Time(9, 0), new Time(12, 0))]),
            new WorkingWeekday(1, [new TimeRange(new Time(13, 0), new Time(17, 0))]),
            new WorkingWeekday(2, [new TimeRange(new Time(9, 0), new Time(17, 0))]),
        ]);

        $extractor = new Extractor();

        // In Asia/Tokyo (+09:00):
        // 2022-01-03 00:00 JST = 2022-01-02 15:00 UTC (Monday -> first weekday 1: 09:00-12:00 JST)
        // 2022-01-04 00:00 JST = 2022-01-03 15:00 UTC (Tuesday, but non-working date 2022-01-04!)
        // 2022-01-05 00:00 JST = 2022-01-04 15:00 UTC (Wednesday -> first working date 2022-01-05: 08:00-10:00 JST)
        $from = DateTime::fromDateTime(new DateTimeImmutable('2022-01-03 00:00:00', new DateTimeZone('Asia/Tokyo')));
        $to = DateTime::fromDateTime(new DateTimeImmutable('2022-01-05 23:59:59', new DateTimeZone('Asia/Tokyo')));

        $list = $extractor->extract($calendar, $from, $to);

        $this->assertCount(2, $list);
        $this->assertSame('2022-01-03 09:00:00', $list[0][0]->toDateTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2022-01-03 12:00:00', $list[0][1]->toDateTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2022-01-05 08:00:00', $list[1][0]->toDateTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2022-01-05 10:00:00', $list[1][1]->toDateTime()->format('Y-m-d H:i:s'));

        $allDay = $extractor->extractAllDay($calendar, $from, $to);
        $this->assertSame(
            ['2022-01-03', '2022-01-05'],
            array_map(static fn (array $pair): string => $pair[0]->toDateTime()->format('Y-m-d'), $allDay)
        );
    }

    public function testExtractAllDayPreservesEqualFromAndToForIsWorkingDay(): void
    {
        $calendar = $this->createMonFriCalendar('UTC');
        $extractor = new Extractor();
        $utility = new CalendarUtility($calendar, $extractor);

        // Mon 2023-01-02 is working; Sun 2023-01-01 is non-working.
        $mon = DateTime::fromString('2023-01-02 00:00:00');
        $sun = DateTime::fromString('2023-01-01 00:00:00');

        $this->assertCount(1, $extractor->extractAllDay($calendar, $mon, $mon));
        $this->assertSame([], $extractor->extractAllDay($calendar, $sun, $sun));
        $this->assertTrue($utility->isWorkingDay(DateTime::fromString('2023-01-02 15:30:00')));
        $this->assertFalse($utility->isWorkingDay(DateTime::fromString('2023-01-01 15:30:00')));
    }

    public function testCalendarUtilRangeToDatesGuardsInvertedRange(): void
    {
        $calendarEntity = $this->createMock(WorkingTimeCalendar::class);
        $calendarEntity->expects($this->never())->method('getTimeRanges');

        $range = $this->createMock(WorkingTimeRange::class);
        $range->method('getDateStart')->willReturn(Date::fromString('2026-06-10'));
        $range->method('getDateEnd')->willReturn(Date::fromString('2026-06-05'));
        $range->expects($this->never())->method('getTimeRanges');

        $util = new CalendarUtil($calendarEntity);

        $this->assertSame([], $util->rangeToDates($range));
    }

    public function testCalendarUtilRangeToDatesHoistsGetTimeRangesOutsideLoop(): void
    {
        $customRanges = [new TimeRange(new Time(10, 0), new Time(14, 0))];

        $calendarEntity = $this->createMock(WorkingTimeCalendar::class);
        $calendarEntity->expects($this->never())->method('getTimeRanges');

        $range = $this->createMock(WorkingTimeRange::class);
        $range->method('getType')->willReturn(WorkingTimeRange::TYPE_WORKING);
        $range->method('getDateStart')->willReturn(Date::fromString('2026-06-01'));
        $range->method('getDateEnd')->willReturn(Date::fromString('2026-06-10'));
        $range->expects($this->once())->method('getTimeRanges')->willReturn($customRanges);

        $util = new CalendarUtil($calendarEntity);
        $dates = $util->rangeToDates($range);

        $this->assertCount(10, $dates);
        $this->assertSame('2026-06-01', $dates[0]->getDate()->toString());
        $this->assertSame('2026-06-10', $dates[9]->getDate()->toString());
        $this->assertSame($customRanges, $dates[0]->getRanges());
        $this->assertSame($customRanges, $dates[9]->getRanges());
    }

    public function testCalendarUtilRangeToDatesFallsBackToDefaultTimeRangesOnce(): void
    {
        $defaultRanges = [new TimeRange(new Time(9, 0), new Time(17, 0))];

        $calendarEntity = $this->createMock(WorkingTimeCalendar::class);
        $calendarEntity->expects($this->once())->method('getTimeRanges')->willReturn($defaultRanges);

        $range = $this->createMock(WorkingTimeRange::class);
        $range->method('getType')->willReturn(WorkingTimeRange::TYPE_WORKING);
        $range->method('getDateStart')->willReturn(Date::fromString('2026-06-01'));
        $range->method('getDateEnd')->willReturn(Date::fromString('2026-06-05'));
        $range->expects($this->once())->method('getTimeRanges')->willReturn(null);

        $util = new CalendarUtil($calendarEntity);
        $dates = $util->rangeToDates($range);

        $this->assertCount(5, $dates);
        $this->assertSame($defaultRanges, $dates[0]->getRanges());
        $this->assertSame($defaultRanges, $dates[4]->getRanges());
    }

    public function testCalendarUtilRangeToDatesNonWorkingSkipsTimeRangesLookup(): void
    {
        $calendarEntity = $this->createMock(WorkingTimeCalendar::class);
        $calendarEntity->expects($this->never())->method('getTimeRanges');

        $range = $this->createMock(WorkingTimeRange::class);
        $range->method('getType')->willReturn(WorkingTimeRange::TYPE_NON_WORKING);
        $range->method('getDateStart')->willReturn(Date::fromString('2026-06-05'));
        $range->method('getDateEnd')->willReturn(Date::fromString('2026-06-08'));
        $range->expects($this->never())->method('getTimeRanges');

        $util = new CalendarUtil($calendarEntity);
        $dates = $util->rangeToDates($range);

        $this->assertSame(
            ['2026-06-05', '2026-06-06', '2026-06-07', '2026-06-08'],
            array_map(static fn (WorkingDate $d): string => $d->getDate()->toString(), $dates)
        );
        foreach ($dates as $d) {
            $this->assertSame([], $d->getRanges());
        }
    }

    /**
     * @param TimeRange[]|null $timeRanges
     */
    private function createMockRange(
        string $type,
        string $start,
        string $end,
        ?array $timeRanges = null
    ): WorkingTimeRange {
        $range = $this->createMock(WorkingTimeRange::class);
        $range->method('getType')->willReturn($type);
        $range->method('getDateStart')->willReturn(Date::fromString($start));
        $range->method('getDateEnd')->willReturn(Date::fromString($end));
        $range->method('getTimeRanges')->willReturn($timeRanges);

        return $range;
    }

    public function testSpecificTeamAndUserCalendarsAppendMultipleRangesAndPreserveOverrides(): void
    {
        $defaultRanges = [new TimeRange(new Time(9, 0), new Time(17, 0))];

        $calendarEntity = $this->createMock(WorkingTimeCalendar::class);
        $calendarEntity->method('getId')->willReturn('cal-1');
        $calendarEntity->method('getTimeZone')->willReturn(new DateTimeZone('UTC'));
        $calendarEntity->method('getTimeRanges')->willReturn($defaultRanges);

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');

        $config = $this->createMock(Config::class);

        $calRanges = [
            $this->createMockRange(WorkingTimeRange::TYPE_NON_WORKING, '2026-06-05', '2026-06-08'),
            $this->createMockRange(WorkingTimeRange::TYPE_NON_WORKING, '2026-06-10', '2026-06-11'),
            $this->createMockRange(WorkingTimeRange::TYPE_WORKING, '2026-06-13', '2026-06-14', $defaultRanges),
        ];

        $userRanges = [
            $this->createMockRange(WorkingTimeRange::TYPE_WORKING, '2026-06-06', '2026-06-06', $defaultRanges),
            $this->createMockRange(WorkingTimeRange::TYPE_NON_WORKING, '2026-06-13', '2026-06-13'),
        ];

        $calBuilder = $this->createMock(RDBSelectBuilder::class);
        $calBuilder->method('where')->willReturnSelf();
        $calBuilder->method('find')->willReturn(new EntityCollection($calRanges));

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->method('where')->willReturnSelf();
        $userBuilder->method('find')->willReturn(new EntityCollection($userRanges));

        $rangeRepo = $this->createMock(RDBRepository::class);
        $rangeRepo->method('leftJoin')->willReturnCallback(
            static fn (string $relation) => $relation === 'users' ? $userBuilder : $calBuilder
        );

        $calRepo = $this->createMock(RDBRepository::class);
        $calRepo->method('getById')->with('cal-1')->willReturn($calendarEntity);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(WorkingTimeRange::class)->willReturn($rangeRepo);
        $em->method('getRepositoryByClass')->with(WorkingTimeCalendar::class)->willReturn($calRepo);

        $toStrings = static fn (array $dates): array => array_map(
            static fn (WorkingDate $d): string => $d->getDate()->toString(),
            $dates
        );

        $from = Date::fromString('2026-06-06');
        $to = Date::fromString('2026-06-07');

        // SpecificCalendar: preserves full unclamped dates across multiple ranges.
        $specific = new SpecificCalendar($em, $calendarEntity, $appConfig);
        $this->assertSame(
            ['2026-06-05', '2026-06-06', '2026-06-07', '2026-06-08', '2026-06-10', '2026-06-11'],
            $toStrings($specific->getNonWorkingDates($from, $to))
        );
        $this->assertSame(
            ['2026-06-13', '2026-06-14'],
            $toStrings($specific->getWorkingDates($from, $to))
        );

        // TeamCalendar: appends multiple ranges cleanly.
        $team = $this->createMock(Team::class);
        $team->method('getWorkingTimeCalendar')->willReturn(Link::create('cal-1'));

        $teamCalendar = new TeamCalendar($team, $em, $config, $appConfig);
        $this->assertSame(
            ['2026-06-05', '2026-06-06', '2026-06-07', '2026-06-08', '2026-06-10', '2026-06-11'],
            $toStrings($teamCalendar->getNonWorkingDates($from, $to))
        );
        $this->assertSame(
            ['2026-06-13', '2026-06-14'],
            $toStrings($teamCalendar->getWorkingDates($from, $to))
        );

        // UserCalendar: user working override on 2026-06-06 overrides calendar holiday;
        // user non-working override on 2026-06-13 overrides calendar working day.
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('getWorkingTimeCalendar')->willReturn(Link::create('cal-1'));

        $userCalendar = new UserCalendar($user, $em, $config, $appConfig);
        $this->assertSame(
            ['2026-06-13', '2026-06-05', '2026-06-07', '2026-06-08', '2026-06-10', '2026-06-11'],
            $toStrings($userCalendar->getNonWorkingDates($from, $to))
        );
        $this->assertSame(
            ['2026-06-06', '2026-06-14'],
            $toStrings($userCalendar->getWorkingDates($from, $to))
        );
    }

    public function testW1MidnightDstSpringForwardDoesNotDriftOffMidnightAndFallBackDoesNotDoubleCount(): void
    {
        $havanaTz = new DateTimeZone('America/Havana');
        $ranges = [new TimeRange(new Time(9, 0), new Time(17, 0))];

        $allDaysWeek = [];
        for ($d = 0; $d <= 6; $d++) {
            $allDaysWeek[] = new WorkingWeekday($d, $ranges);
        }

        $calendar = $this->createMock(Calendar::class);
        $calendar->method('getTimezone')->willReturn($havanaTz);
        $calendar->method('getWorkingDates')->willReturn([]);
        $calendar->method('getNonWorkingDates')->willReturn([]);
        $calendar->method('getWorkingWeekdays')->willReturn($allDaysWeek);

        $extractor = new Extractor();

        // 1. America/Havana springs forward at 2026-03-08 00:00 -> 01:00.
        //    Subsequent day 2026-03-09 MUST reset to 00:00:00 (not permanently drift to 01:00:00!).
        $allDay = $extractor->extractAllDay(
            $calendar,
            DateTime::fromString('2026-03-07 12:00:00')->withTimezone($havanaTz),
            DateTime::fromString('2026-03-10 12:00:00')->withTimezone($havanaTz),
            $havanaTz,
        );

        $byDate = [];
        foreach ($allDay as [$start, $end]) {
            $byDate[$start->toDateTime()->format('Y-m-d')] = $start->toDateTime()->format('H:i:s');
        }

        $this->assertSame('00:00:00', $byDate['2026-03-07'] ?? null);
        $this->assertSame(
            '00:00:00',
            $byDate['2026-03-09'] ?? null,
            'W1: Day after midnight DST spring-forward must reset to 00:00:00 instead of drifting to 01:00:00.'
        );
        $this->assertSame(
            '00:00:00',
            $byDate['2026-03-10'] ?? null,
            'W1: Subsequent days after midnight DST spring-forward must stay at 00:00:00.'
        );

        // 2. Fall-back midnight ambiguity: chunk 1 emits 2026-11-01 00:00:00 -04:00 (ts T1),
        //    chunk 2 emits 2026-11-01 00:00:00 -05:00 (ts T1 + 3600) -> must NOT double-count 2026-11-01!
        $mockExtractor = $this->createMock(Extractor::class);
        $call = 0;
        $mockExtractor->method('extractAllDay')->willReturnCallback(
            function () use (&$call, $havanaTz): array {
                $call++;
                if ($call === 1) {
                    $oct31 = DateTime::fromDateTime(new \DateTimeImmutable('2026-10-31 00:00:00-04:00'))->withTimezone($havanaTz);
                    $nov1Early = DateTime::fromDateTime(new \DateTimeImmutable('2026-11-01 00:00:00-04:00'))->withTimezone($havanaTz);
                    $nov2 = DateTime::fromDateTime(new \DateTimeImmutable('2026-11-02 00:00:00-05:00'))->withTimezone($havanaTz);

                    return [
                        [$oct31, $nov1Early],
                        [$nov1Early, $nov2],
                    ];
                }

                $nov1Late = DateTime::fromDateTime(new \DateTimeImmutable('2026-11-01 00:00:00-05:00'))->withTimezone($havanaTz);
                $nov2 = DateTime::fromDateTime(new \DateTimeImmutable('2026-11-02 00:00:00-05:00'))->withTimezone($havanaTz);
                $nov3 = DateTime::fromDateTime(new \DateTimeImmutable('2026-11-03 00:00:00-05:00'))->withTimezone($havanaTz);

                return [
                    [$nov1Late, $nov2],
                    [$nov2, $nov3],
                ];
            }
        );

        $utility = new CalendarUtility($calendar, $mockExtractor);
        $res = $utility->addWorkingDays(
            DateTime::fromDateTime(new \DateTimeImmutable('2026-10-01 12:00:00-04:00')),
            3,
        );

        $this->assertNotNull($res);
        $this->assertSame(
            '2026-11-02',
            $res->toDateTime()->format('Y-m-d'),
            'W1: Date-based chunk dedup must not double-count fall-back midnight date 2026-11-01.'
        );
    }

    public function testW2CalendarUtilRangeToDatesHandlesMaxSqlDate99991231WithoutOverflow(): void
    {
        $calendarEntity = $this->createMock(WorkingTimeCalendar::class);
        $calendarEntity->method('getTimeRanges')->willReturn([]);

        $range = $this->createMockRange(WorkingTimeRange::TYPE_NON_WORKING, '9999-12-30', '9999-12-31');

        $util = new CalendarUtil($calendarEntity);
        $dates = $util->rangeToDates($range);

        $this->assertSame(
            ['9999-12-30', '9999-12-31'],
            array_map(static fn (WorkingDate $d): string => $d->getDate()->toString(), $dates),
            'W2: rangeToDates() must handle dateEnd=9999-12-31 without Date::modify(+1 day) overflow.'
        );
    }

    public function testW3CalendarsReturnEmptyWithoutDbQueryWhenFromIsGreaterThanTo(): void
    {
        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');

        $config = $this->createMock(Config::class);

        $calendarEntity = $this->createMock(WorkingTimeCalendar::class);
        $calendarEntity->method('getId')->willReturn('cal-1');
        $calendarEntity->method('getTimeZone')->willReturn(new DateTimeZone('UTC'));

        $calRepo = $this->createMock(RDBRepository::class);
        $calRepo->method('getById')->with('cal-1')->willReturn($calendarEntity);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRepositoryByClass')->with(WorkingTimeCalendar::class)->willReturn($calRepo);
        $em->expects($this->never())->method('getRDBRepositoryByClass');

        $later = Date::fromString('2026-06-20');
        $earlier = Date::fromString('2026-06-10');

        $specific = new SpecificCalendar($em, $calendarEntity, $appConfig);
        $this->assertSame([], $specific->getWorkingDates($later, $earlier));
        $this->assertSame([], $specific->getNonWorkingDates($later, $earlier));

        $team = $this->createMock(Team::class);
        $team->method('getWorkingTimeCalendar')->willReturn(Link::create('cal-1'));
        $teamCal = new TeamCalendar($team, $em, $config, $appConfig);
        $this->assertSame([], $teamCal->getWorkingDates($later, $earlier));
        $this->assertSame([], $teamCal->getNonWorkingDates($later, $earlier));

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('getWorkingTimeCalendar')->willReturn(Link::create('cal-1'));
        $userCal = new UserCalendar($user, $em, $config, $appConfig);
        $this->assertSame([], $userCal->getWorkingDates($later, $earlier));
        $this->assertSame([], $userCal->getNonWorkingDates($later, $earlier));
    }
}
