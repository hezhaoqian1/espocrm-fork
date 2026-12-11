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

namespace tests\unit\Espo\Core\Repositories;

use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityFactory as CoreEntityFactory;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\Repositories\Event;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Entity;
use Espo\ORM\Repository\RDBRepository;
use PHPUnit\Framework\TestCase;

class EventTest extends TestCase
{
    private function createRepository(string $timeZone): Event
    {
        $em = $this->createMock(CoreEntityManager::class);
        $ef = $this->createMock(CoreEntityFactory::class);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'timeZone' ? $timeZone : null
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn([]);

        $repo = new class ('Meeting', $em, $ef, $metadata) extends Event {
            public function __construct(
                string $entityType,
                CoreEntityManager $entityManager,
                CoreEntityFactory $entityFactory,
                Metadata $metadata,
            ) {
                RDBRepository::__construct($entityType, $entityManager, $entityFactory);
                $this->metadata = $metadata;
                $this->hooksDisabled = true;
            }

            public function callBeforeSave(Entity $entity): void
            {
                $this->beforeSave($entity, ['skipHooks' => true]);
            }

            protected function processHooks(string $type, Entity $entity, array $options): void {}
        };

        $repo->setConfig($config);

        return $repo;
    }

    private function createEventEntity(array $values): CoreEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'isAllDay' => ['type' => Entity::BOOL],
                'dateStart' => ['type' => Entity::DATETIME],
                'dateEnd' => ['type' => Entity::DATETIME],
                'dateStartDate' => ['type' => Entity::DATE],
                'dateEndDate' => ['type' => Entity::DATE],
                'duration' => ['type' => Entity::INT],
                'reminders' => ['type' => Entity::JSON_ARRAY],
            ],
            'relations' => [],
        ];

        $entity = new CoreEntity('Meeting', $defs);
        $entity->set($values);

        return $entity;
    }

    public function testR17F3AllDayEventDateEndRespectsDstCalendarDaysAndDurationFloor(): void
    {
        $prevTz = date_default_timezone_get();

        try {
            // Simulate non-UTC PHP runtime default timezone to verify host-TZ independence.
            date_default_timezone_set('Asia/Tokyo');

            // 1. Spring-forward DST (America/New_York 2026-03-08, 23h local day):
            //    00:00 EST (05:00 UTC) -> next day 00:00 EDT (04:00 UTC), NOT 05:00 UTC (+1h spillover).
            $nyRepo = $this->createRepository('America/New_York');
            $spring = $this->createEventEntity([
                'isAllDay' => true,
                'dateStartDate' => '2026-03-08',
                'dateEndDate' => '2026-03-08',
            ]);
            $nyRepo->callBeforeSave($spring);
            $this->assertSame('2026-03-08 05:00:00', $spring->get('dateStart'));
            $this->assertSame(
                '2026-03-09 04:00:00',
                $spring->get('dateEnd'),
                'R17-F3: Spring-forward all-day event must end at 00:00 local next day (04:00 UTC), not spill 1h into next day.'
            );

            // 2. Fall-back DST (America/New_York 2026-11-01, 25h local day):
            //    00:00 EDT (04:00 UTC) -> next day 00:00 EST (05:00 UTC), NOT 04:00 UTC (1h truncation).
            $fall = $this->createEventEntity([
                'isAllDay' => true,
                'dateStartDate' => '2026-11-01',
                'dateEndDate' => '2026-11-01',
            ]);
            $nyRepo->callBeforeSave($fall);
            $this->assertSame('2026-11-01 04:00:00', $fall->get('dateStart'));
            $this->assertSame(
                '2026-11-02 05:00:00',
                $fall->get('dateEnd'),
                'R17-F3: Fall-back all-day event must span full 25h local day until 00:00 EST (05:00 UTC).'
            );

            // 3. Midnight-DST spring-forward (America/Havana 2026-03-08):
            //    next day 00:00 CDT = 04:00 UTC, NOT 05:00 UTC.
            $havanaRepo = $this->createRepository('America/Havana');
            $havana = $this->createEventEntity([
                'isAllDay' => true,
                'dateStartDate' => '2026-03-08',
                'dateEndDate' => '2026-03-08',
            ]);
            $havanaRepo->callBeforeSave($havana);
            $this->assertSame(
                '2026-03-09 04:00:00',
                $havana->get('dateEnd'),
                'R17-F3: Midnight-DST spring-forward all-day event must end at 00:00 CDT (04:00 UTC).'
            );

            // 4. Duration < 86400 (and 0 / negative) without dateEndDate must NOT underflow dateEndDate to day-1,
            //    and must compute DST-accurate dateEnd from the resolved dateEndDate.
            foreach ([0, 3600, -3600] as $shortDuration) {
                $shortAllDay = $this->createEventEntity([
                    'isAllDay' => true,
                    'dateStartDate' => '2026-03-08',
                    'duration' => $shortDuration,
                ]);
                $nyRepo->callBeforeSave($shortAllDay);
                $this->assertSame(
                    '2026-03-08',
                    $shortAllDay->get('dateEndDate'),
                    "R17-F3: All-day duration={$shortDuration} must not underflow dateEndDate before dateStartDate."
                );
                $this->assertSame('2026-03-09 04:00:00', $shortAllDay->get('dateEnd'));
            }

            // 5. Multi-day all-day duration (2 days across spring-forward DST).
            $twoDay = $this->createEventEntity([
                'isAllDay' => true,
                'dateStartDate' => '2026-03-08',
                'duration' => 172800,
            ]);
            $nyRepo->callBeforeSave($twoDay);
            $this->assertSame('2026-03-09', $twoDay->get('dateEndDate'));
            $this->assertSame('2026-03-10 04:00:00', $twoDay->get('dateEnd'));

            // 6. Non-all-day BC control: dateStart + duration adds exact seconds.
            $timed = $this->createEventEntity([
                'isAllDay' => false,
                'dateStart' => '2026-03-08 06:00:00',
                'duration' => 3600,
            ]);
            $nyRepo->callBeforeSave($timed);
            $this->assertNull($timed->get('dateStartDate'));
            $this->assertNull($timed->get('dateEndDate'));
            $this->assertSame('2026-03-08 07:00:00', $timed->get('dateEnd'));
        } finally {
            date_default_timezone_set($prevTz);
        }
    }

    public function testR19F6UpdatingExistingEventToAllDayWithoutDateEndDateRecalculatesDateEnd(): void
    {
        $nyRepo = $this->createRepository('America/New_York');

        // Existing timed event converted to all-day on a later date (dateEndDate omitted/null):
        // dateEnd must be recalculated from derived dateEndDate instead of staying stuck at stale 2024-03-10 10:00:00.
        $meeting = $this->createEventEntity([
            'id' => 'm1',
            'isAllDay' => false,
            'dateStart' => '2024-03-10 09:00:00',
            'dateEnd' => '2024-03-10 10:00:00',
            'duration' => 3600,
        ]);
        $meeting->setAsFetched();

        $meeting->set([
            'isAllDay' => true,
            'dateStartDate' => '2024-03-15',
            'dateEndDate' => null,
        ]);

        $nyRepo->callBeforeSave($meeting);

        $this->assertSame('2024-03-15', $meeting->get('dateEndDate'));
        $this->assertSame('2024-03-15 04:00:00', $meeting->get('dateStart'));
        $this->assertSame(
            '2024-03-16 04:00:00',
            $meeting->get('dateEnd'),
            'R19-F6: Derived all-day dateEndDate must unconditionally recalculate dateEnd so it cannot stay stale/inverted.'
        );

        // Moving an existing all-day event's dateStartDate while clearing dateEndDate also recalculates dateEnd.
        $moved = $this->createEventEntity([
            'id' => 'm2',
            'isAllDay' => true,
            'dateStartDate' => '2026-03-08',
            'dateEndDate' => '2026-03-08',
            'dateStart' => '2026-03-08 05:00:00',
            'dateEnd' => '2026-03-09 04:00:00',
            'duration' => 172800,
        ]);
        $moved->setAsFetched();
        $moved->set([
            'dateStartDate' => '2026-11-01',
            'dateEndDate' => null,
        ]);

        $nyRepo->callBeforeSave($moved);

        $this->assertSame('2026-11-02', $moved->get('dateEndDate'));
        $this->assertSame('2026-11-01 04:00:00', $moved->get('dateStart'));
        $this->assertSame('2026-11-03 05:00:00', $moved->get('dateEnd'));
    }

    public function testMultiDaySpringForwardAllDayEventDoesNotTruncateByOneDay(): void
    {
        $nyRepo = $this->createRepository('America/New_York');

        // 1. Existing fetched 2-day spring-forward all-day event (2026-03-08..2026-03-09 in America/New_York)
        //    has real DB TIMESTAMPDIFF_SECOND duration = 169200s (47h), not 172800s (48h).
        //    Moving it to 2026-11-01 while clearing dateEndDate MUST preserve 2 calendar days.
        $fetched2Day = $this->createEventEntity([
            'id' => 'm-dst-2d',
            'isAllDay' => true,
            'dateStartDate' => '2026-03-08',
            'dateEndDate' => '2026-03-09',
            'dateStart' => '2026-03-08 05:00:00',
            'dateEnd' => '2026-03-10 04:00:00',
            'duration' => 169200,
        ]);
        $fetched2Day->setAsFetched();
        $fetched2Day->set([
            'dateStartDate' => '2026-11-01',
            'dateEndDate' => null,
        ]);

        $nyRepo->callBeforeSave($fetched2Day);

        $this->assertSame('2026-11-02', $fetched2Day->get('dateEndDate'));
        $this->assertSame('2026-11-01 04:00:00', $fetched2Day->get('dateStart'));
        $this->assertSame('2026-11-03 05:00:00', $fetched2Day->get('dateEnd'));

        // 2. New/duration-derived 5-day spring-forward duration (428400s = 119h) must round to 5 days, not floor to 4.
        $new5Day = $this->createEventEntity([
            'id' => 'm-dst-5d',
            'isAllDay' => true,
            'dateStartDate' => '2026-03-08',
            'dateEndDate' => null,
            'duration' => 428400,
        ]);

        $nyRepo->callBeforeSave($new5Day);

        $this->assertSame('2026-03-12', $new5Day->get('dateEndDate'));
        $this->assertSame('2026-03-08 05:00:00', $new5Day->get('dateStart'));
        $this->assertSame('2026-03-13 04:00:00', $new5Day->get('dateEnd'));

        // 3. Explicit duration update on an existing all-day event must honor the newly set duration (3 days).
        $resized = $this->createEventEntity([
            'id' => 'm-dst-resize',
            'isAllDay' => true,
            'dateStartDate' => '2026-03-08',
            'dateEndDate' => '2026-03-09',
            'dateStart' => '2026-03-08 05:00:00',
            'dateEnd' => '2026-03-10 04:00:00',
            'duration' => 169200,
        ]);
        $resized->setAsFetched();
        $resized->set([
            'dateStartDate' => '2026-11-01',
            'dateEndDate' => null,
            'duration' => 3 * 86400,
        ]);

        $nyRepo->callBeforeSave($resized);

        $this->assertSame('2026-11-03', $resized->get('dateEndDate'));
        $this->assertSame('2026-11-04 05:00:00', $resized->get('dateEnd'));
    }
}
