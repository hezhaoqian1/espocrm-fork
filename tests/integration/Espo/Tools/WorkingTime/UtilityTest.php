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

namespace tests\integration\Espo\Tools\WorkingTime;

use Espo\Core\Field\Date;
use Espo\Core\Field\DateTime;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Entities\Team;
use Espo\Entities\WorkingTimeCalendar;
use Espo\Entities\WorkingTimeRange;
use Espo\Tools\WorkingTime\Calendar\WorkingDate;
use Espo\Tools\WorkingTime\CalendarFactory;
use Espo\Tools\WorkingTime\CalendarUtilityFactory;
use Espo\Tools\WorkingTime\Extractor;
use tests\integration\Core\BaseTestCase;

class UtilityTest extends BaseTestCase
{
    public function testUtilityUser(): void
    {
        $em = $this->getEntityManager();

        $calendar = $em->createEntity(WorkingTimeCalendar::ENTITY_TYPE);

        $user = $this->createUser('test');
        $user->set('workingTimeCalendarId', $calendar->getId());
        $em->saveEntity($user);

        $utility = $this->getInjectableFactory()
            ->create(CalendarUtilityFactory::class)
            ->createForUser($user);

        $this->assertTrue($utility->isWorkingDay(DateTime::fromString('2024-02-23 00:00')));
        $this->assertFalse($utility->isWorkingDay(DateTime::fromString('2024-02-24 00:00')));
        $this->assertFalse($utility->isWorkingDay(DateTime::fromString('2024-02-25 00:00')));
        $this->assertTrue($utility->isWorkingDay(DateTime::fromString('2024-02-26 00:00')));
    }

    public function testUtilityGlobal(): void
    {
        $em = $this->getEntityManager();

        $calendar = $em->createEntity(WorkingTimeCalendar::ENTITY_TYPE);

        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('workingTimeCalendarId', $calendar->getId());
        $configWriter->save();

        $utility = $this->getInjectableFactory()
            ->create(CalendarUtilityFactory::class)
            ->createGlobal();

        $this->assertTrue($utility->isWorkingDay(DateTime::fromString('2024-02-23 00:00')));
        $this->assertFalse($utility->isWorkingDay(DateTime::fromString('2024-02-24 00:00')));
        $this->assertFalse($utility->isWorkingDay(DateTime::fromString('2024-02-25 00:00')));
        $this->assertTrue($utility->isWorkingDay(DateTime::fromString('2024-02-26 00:00')));
    }

    public function testCalendarsFilterRangesByOverlapAndExtractorHonorsMultiDayRanges(): void
    {
        $em = $this->getEntityManager();

        $calendar = $em->createEntity(WorkingTimeCalendar::ENTITY_TYPE, [
            'name' => 'Test Working Calendar',
            'timeZone' => 'UTC',
        ]);

        $team = $em->createEntity(Team::ENTITY_TYPE, [
            'name' => 'Working Time Team',
            'workingTimeCalendarId' => $calendar->getId(),
        ]);

        $user = $this->createUser('wt_user');
        $user->set('workingTimeCalendarId', $calendar->getId());
        $em->saveEntity($user);

        // Out-of-window ranges (years before and after the query window 2026-06-01..2026-06-15).
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'Past Out Of Window',
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => '2020-01-01',
            'dateEnd' => '2020-01-03',
            'calendarsIds' => [$calendar->getId()],
        ]);
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'Future Out Of Window',
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => '2030-12-01',
            'dateEnd' => '2030-12-03',
            'calendarsIds' => [$calendar->getId()],
        ]);
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'Adjacent Before Window',
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => '2026-05-30',
            'dateEnd' => '2026-05-31',
            'calendarsIds' => [$calendar->getId()],
        ]);
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'Adjacent After Window',
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => '2026-06-16',
            'dateEnd' => '2026-06-17',
            'calendarsIds' => [$calendar->getId()],
        ]);

        // In-window calendar holiday (Wed 2026-06-10..Thu 2026-06-11: well past $from + 1 day).
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'Mid-June Holiday',
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => '2026-06-10',
            'dateEnd' => '2026-06-11',
            'calendarsIds' => [$calendar->getId()],
        ]);

        // In-window special working Saturday (Sat 2026-06-13).
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'Working Saturday',
            'type' => WorkingTimeRange::TYPE_WORKING,
            'dateStart' => '2026-06-13',
            'dateEnd' => '2026-06-13',
            'timeRanges' => [['10:00', '14:00']],
            'calendarsIds' => [$calendar->getId()],
        ]);

        // User-specific in-window non-working day (Fri 2026-06-12) and distant out-of-window range.
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'User PTO',
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => '2026-06-12',
            'dateEnd' => '2026-06-12',
            'usersIds' => [$user->getId()],
        ]);
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'User Distant PTO',
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => '2031-05-01',
            'dateEnd' => '2031-05-02',
            'usersIds' => [$user->getId()],
        ]);

        $factory = $this->getInjectableFactory()->create(CalendarFactory::class);
        $specificCalendar = $factory->create($calendar);
        $teamCalendar = $factory->createForTeam($team);
        $userCalendar = $factory->createForUser($user);

        $fromDate = Date::fromString('2026-06-01');
        $toDate = Date::fromString('2026-06-15');

        $toStrings = static fn (array $dates): array => array_map(
            static fn (WorkingDate $d): string => $d->getDate()->toString(),
            $dates
        );

        // Calendar overlap queries must return ONLY overlapping ranges, never 2020/2030/2031/adjacent ranges.
        $this->assertEqualsCanonicalizing(
            ['2026-06-10', '2026-06-11'],
            $toStrings($specificCalendar->getNonWorkingDates($fromDate, $toDate))
        );
        $this->assertEqualsCanonicalizing(
            ['2026-06-13'],
            $toStrings($specificCalendar->getWorkingDates($fromDate, $toDate))
        );

        $this->assertEqualsCanonicalizing(
            ['2026-06-10', '2026-06-11'],
            $toStrings($teamCalendar->getNonWorkingDates($fromDate, $toDate))
        );
        $this->assertEqualsCanonicalizing(
            ['2026-06-13'],
            $toStrings($teamCalendar->getWorkingDates($fromDate, $toDate))
        );

        $this->assertEqualsCanonicalizing(
            ['2026-06-10', '2026-06-11', '2026-06-12'],
            $toStrings($userCalendar->getNonWorkingDates($fromDate, $toDate))
        );
        $this->assertEqualsCanonicalizing(
            ['2026-06-13'],
            $toStrings($userCalendar->getWorkingDates($fromDate, $toDate))
        );

        // Coupled Extractor check: multi-day extract() and extractAllDay() across 2026-06-01..2026-06-15
        // must fetch up to $to (+1 day), NOT $from (+1 day), so 2026-06-10..12 holidays are excluded
        // and working Saturday 2026-06-13 is included.
        $extractor = new Extractor();
        $rangeStart = DateTime::fromString('2026-06-01 00:00:00');
        $rangeEnd = DateTime::fromString('2026-06-15 23:59:59');

        $extractedDays = array_values(array_unique(array_map(
            static fn (array $pair): string => $pair[0]->toDateTime()->format('Y-m-d'),
            $extractor->extract($userCalendar, $rangeStart, $rangeEnd)
        )));

        $this->assertNotContains('2026-06-10', $extractedDays);
        $this->assertNotContains('2026-06-11', $extractedDays);
        $this->assertNotContains('2026-06-12', $extractedDays);
        $this->assertContains('2026-06-13', $extractedDays);
        $this->assertContains('2026-06-15', $extractedDays);

        $extractedAllDays = array_map(
            static fn (array $pair): string => $pair[0]->toDateTime()->format('Y-m-d'),
            $extractor->extractAllDay($userCalendar, $rangeStart, $rangeEnd)
        );

        $this->assertNotContains('2026-06-10', $extractedAllDays);
        $this->assertNotContains('2026-06-11', $extractedAllDays);
        $this->assertNotContains('2026-06-12', $extractedAllDays);
        $this->assertContains('2026-06-13', $extractedAllDays);
        $this->assertContains('2026-06-15', $extractedAllDays);

        // Partial boundary overlap + enclosing range + UserCalendar user-override precedence checks.
        $calendar2 = $em->createEntity(WorkingTimeCalendar::ENTITY_TYPE, [
            'name' => 'Boundary Overlap Calendar',
            'timeZone' => 'UTC',
        ]);
        $user2 = $this->createUser('wt_user_override');
        $user2->set('workingTimeCalendarId', $calendar2->getId());
        $em->saveEntity($user2);

        // Left boundary partial overlap: ends exactly on $from ('2026-06-01').
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'Left Partial Overlap',
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => '2026-05-30',
            'dateEnd' => '2026-06-01',
            'calendarsIds' => [$calendar2->getId()],
        ]);
        // Right boundary partial overlap: starts exactly on $to ('2026-06-15').
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'Right Partial Overlap',
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => '2026-06-15',
            'dateEnd' => '2026-06-17',
            'calendarsIds' => [$calendar2->getId()],
        ]);
        // Enclosing calendar holiday spanning across a sub-window ('2026-06-05'..'2026-06-08').
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'Enclosing Holiday',
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => '2026-06-05',
            'dateEnd' => '2026-06-08',
            'calendarsIds' => [$calendar2->getId()],
        ]);
        // User working override on '2026-06-06' (must override calendar's Enclosing Holiday on that date).
        $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => 'User Working Override',
            'type' => WorkingTimeRange::TYPE_WORKING,
            'dateStart' => '2026-06-06',
            'dateEnd' => '2026-06-06',
            'timeRanges' => [['09:00', '12:00']],
            'usersIds' => [$user2->getId()],
        ]);

        $specific2 = $factory->create($calendar2);
        $userCal2 = $factory->createForUser($user2);

        // Full window query catches left partial, right partial, and inner range (not a strict containment query).
        $specificNonWorking = $toStrings($specific2->getNonWorkingDates($fromDate, $toDate));
        $this->assertContains('2026-06-01', $specificNonWorking);
        $this->assertContains('2026-06-15', $specificNonWorking);
        $this->assertContains('2026-06-06', $specificNonWorking);

        // Tight inner sub-window ('2026-06-06'..'2026-06-07') still matches enclosing range '2026-06-05'..'2026-06-08'
        // and excludes both boundary ranges ('2026-05-30..06-01' and '2026-06-15..17').
        $subNonWorking = $toStrings(
            $specific2->getNonWorkingDates(Date::fromString('2026-06-06'), Date::fromString('2026-06-07'))
        );
        $this->assertEqualsCanonicalizing(['2026-06-05', '2026-06-06', '2026-06-07', '2026-06-08'], $subNonWorking);

        // User working override takes precedence over calendar non-working holiday on '2026-06-06'.
        $userNonWorking = $toStrings(
            $userCal2->getNonWorkingDates(Date::fromString('2026-06-06'), Date::fromString('2026-06-07'))
        );
        $userWorking = $toStrings(
            $userCal2->getWorkingDates(Date::fromString('2026-06-06'), Date::fromString('2026-06-07'))
        );
        $this->assertNotContains('2026-06-06', $userNonWorking);
        $this->assertContains('2026-06-07', $userNonWorking);
        $this->assertSame(['2026-06-06'], $userWorking);
    }
}
