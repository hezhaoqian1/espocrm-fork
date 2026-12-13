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

namespace tests\integration\Espo\QaRegression;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\Field\DateTimeOptional;
use Espo\Core\Name\Field;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\DefaultDateTimeItemTransformer;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Data\DateTime as WhereDateTimeData;
use Espo\Core\Select\Where\Item\Type as WhereType;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Reminder;
use InvalidArgumentException;
use RuntimeException;
use tests\integration\Core\BaseTestCase;

class TimezoneDateFilterRegressionTest extends BaseTestCase
{
    private const array TARGET_TIMEZONES = [
        'UTC',
        'Asia/Tokyo',
        'America/New_York',
    ];

    /**
     * Regression test for commit ea9bff0578: nextXDays must not leak into day N+1 (00:00:00..00:59:59).
     *
     * Previously DefaultDateTimeItemTransformer called $dtTo->setTime(24, 59, 59), which
     * overflowed into day N+1 at 00:59:59 in the target timezone. Verifies across UTC,
     * Asia/Tokyo, and America/New_York that day +2 23:30:00 and 23:59:59 match nextXDays=2
     * while day +3 00:00:00, 00:30:00 (inside the pre-fix leak window), and 01:30:00 do not.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNextXDaysDoesNotLeakIntoDayPlusOneFirstHour(): void
    {
        $utc = new DateTimeZone('UTC');

        foreach (self::TARGET_TIMEZONES as $tzName) {
            $tz = new DateTimeZone($tzName);

            [$matchedIds, $expectedIds, $excludedIds] = $this->runWithoutMidnightRollover(
                $tz,
                function (DateTimeImmutable $nowLocal) use ($tzName, $utc): array {
                    $tag = 'next2-' . preg_replace('/[^a-zA-Z0-9]/', '-', $tzName);

                    $insideLate = $this->createTimedMeeting(
                        "$tag-inside-2330",
                        $nowLocal->modify('+2 day')->setTime(23, 30, 0)->setTimezone($utc)
                    );
                    $insideEnd = $this->createTimedMeeting(
                        "$tag-inside-2359",
                        $nowLocal->modify('+2 day')->setTime(23, 59, 59)->setTimezone($utc)
                    );
                    $leakedMidnight = $this->createTimedMeeting(
                        "$tag-leaked-0000",
                        $nowLocal->modify('+3 day')->setTime(0, 0, 0)->setTimezone($utc)
                    );
                    $leakedHalfPast = $this->createTimedMeeting(
                        "$tag-leaked-0030",
                        $nowLocal->modify('+3 day')->setTime(0, 30, 0)->setTimezone($utc)
                    );
                    $outsideAfter = $this->createTimedMeeting(
                        "$tag-outside-0130",
                        $nowLocal->modify('+3 day')->setTime(1, 30, 0)->setTimezone($utc)
                    );

                    $allCreatedIds = [
                        $insideLate->getId(),
                        $insideEnd->getId(),
                        $leakedMidnight->getId(),
                        $leakedHalfPast->getId(),
                        $outsideAfter->getId(),
                    ];

                    $matched = $this->findMeetingIdsByWhere(
                        WhereItem::fromRaw([
                            'type' => WhereType::AND,
                            'value' => [
                                [
                                    'type' => WhereType::IN,
                                    'attribute' => 'id',
                                    'value' => $allCreatedIds,
                                ],
                                [
                                    'type' => WhereType::NEXT_X_DAYS,
                                    'attribute' => 'dateStart',
                                    'value' => 2,
                                    'dateTime' => true,
                                    'timeZone' => $tzName,
                                ],
                            ],
                        ])
                    );

                    return [
                        $matched,
                        [$insideLate->getId(), $insideEnd->getId()],
                        [$leakedMidnight->getId(), $leakedHalfPast->getId(), $outsideAfter->getId()],
                    ];
                }
            );

            $this->assertEqualsCanonicalizing(
                $expectedIds,
                $matchedIds,
                "nextXDays=2 in timezone $tzName should match day +2 up to 23:59:59 only."
            );

            foreach ($excludedIds as $excludedId) {
                $this->assertNotContains(
                    $excludedId,
                    $matchedIds,
                    "nextXDays=2 in timezone $tzName leaked into day +3."
                );
            }
        }
    }

    /**
     * Verifies nextXDays lower-bound exclusion of past timestamps and the nextXDays=0 boundary
     * across UTC, Asia/Tokyo, and America/New_York:
     * - Timestamps in the past (-1 day 23:59:59 and -1 hour) are excluded by both nextXDays=2 and nextXDays=0.
     * - nextXDays=0 matches today 23:59:59 (local) while excluding tomorrow 00:00:00 and tomorrow 12:00:00.
     * - nextXDays=2 matches today 23:59:59, tomorrow 00:00:00, and tomorrow 12:00:00 while excluding past rows.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNextXDaysExcludesPastTimestampsAndHandlesZeroDaysBoundary(): void
    {
        $utc = new DateTimeZone('UTC');

        foreach (self::TARGET_TIMEZONES as $tzName) {
            $tz = new DateTimeZone($tzName);

            [$matchedZero, $matchedTwo, $pastIds, $todayEndId, $tomorrowIds] = $this->runWithoutMidnightRollover(
                $tz,
                function (DateTimeImmutable $nowLocal) use ($tzName, $utc): array {
                    $tag = 'next0-lb-' . preg_replace('/[^a-zA-Z0-9]/', '-', $tzName);

                    $pastYesterday = $this->createTimedMeeting(
                        "$tag-past-yesterday",
                        $nowLocal->modify('-1 day')->setTime(23, 59, 59)->setTimezone($utc)
                    );
                    $pastOneHour = $this->createTimedMeeting(
                        "$tag-past-1h",
                        $this->subtractRealHoursUtc($nowLocal, 1)
                    );
                    $todayEnd = $this->createTimedMeeting(
                        "$tag-today-235959",
                        $nowLocal->setTime(23, 59, 59)->setTimezone($utc)
                    );
                    $tomorrowMidnight = $this->createTimedMeeting(
                        "$tag-tomorrow-000000",
                        $nowLocal->modify('+1 day')->setTime(0, 0, 0)->setTimezone($utc)
                    );
                    $tomorrowMidday = $this->createTimedMeeting(
                        "$tag-tomorrow-120000",
                        $nowLocal->modify('+1 day')->setTime(12, 0, 0)->setTimezone($utc)
                    );

                    $allCreatedIds = [
                        $pastYesterday->getId(),
                        $pastOneHour->getId(),
                        $todayEnd->getId(),
                        $tomorrowMidnight->getId(),
                        $tomorrowMidday->getId(),
                    ];

                    $queryNext = fn (int $days): array => $this->findMeetingIdsByWhere(
                        WhereItem::fromRaw([
                            'type' => WhereType::AND,
                            'value' => [
                                [
                                    'type' => WhereType::IN,
                                    'attribute' => 'id',
                                    'value' => $allCreatedIds,
                                ],
                                [
                                    'type' => WhereType::NEXT_X_DAYS,
                                    'attribute' => 'dateStart',
                                    'value' => $days,
                                    'dateTime' => true,
                                    'timeZone' => $tzName,
                                ],
                            ],
                        ])
                    );

                    return [
                        $queryNext(0),
                        $queryNext(2),
                        [$pastYesterday->getId(), $pastOneHour->getId()],
                        $todayEnd->getId(),
                        [$tomorrowMidnight->getId(), $tomorrowMidday->getId()],
                    ];
                }
            );

            $this->assertSame(
                [$todayEndId],
                $matchedZero,
                "nextXDays=0 in timezone $tzName must include today 23:59:59 only (excluding past and tomorrow)."
            );

            $this->assertEqualsCanonicalizing(
                array_merge([$todayEndId], $tomorrowIds),
                $matchedTwo,
                "nextXDays=2 in timezone $tzName must include today 23:59:59 and tomorrow while excluding past timestamps."
            );

            foreach ($pastIds as $pastId) {
                $this->assertNotContains($pastId, $matchedZero, "nextXDays=0 in $tzName must exclude past timestamps.");
                $this->assertNotContains($pastId, $matchedTwo, "nextXDays=2 in $tzName must exclude past timestamps.");
            }
            foreach ($tomorrowIds as $tomorrowId) {
                $this->assertNotContains($tomorrowId, $matchedZero, "nextXDays=0 in $tzName must exclude tomorrow timestamps.");
            }
        }
    }

    /**
     * Regression test for commit 1df6b81468 and timezone-aware afterXDays boundaries.
     *
     * Closes the entire 24-hour day +3 window across UTC, Asia/Tokyo (UTC+9), and
     * America/New_York (EST/EDT) by seeding 6 exact local timestamps per timezone:
     *   - day +2 23:59:59
     *   - day +3 00:00:00
     *   - day +3 00:00:01
     *   - day +3 23:59:59
     *   - day +4 00:00:00
     *   - day +4 00:00:01
     *
     * Directly asserts DefaultDateTimeItemTransformer::transform() emits strict GREATER_THAN ('>')
     * with the exact UTC instant for EITHER:
     *   - mode 'midnight-exclusive' (10.1.4 day +3 00:00:00 exclusive '>'):
     *       [day +3 00:00:01, day +3 23:59:59, day +4 00:00:00, day +4 00:00:01]
     *   - mode 'end-of-day-exclusive' (hardened day +3 23:59:59 exclusive '>'):
     *       [day +4 00:00:00, day +4 00:00:01]
     * Never any inclusive ('>=') or off-by-one/timezone-shifted subset, and all 3 timezones
     * must consistently produce the exact same detected boundary mode.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testAfterXDaysUsesExclusiveBoundaryComparison(): void
    {
        $utc = new DateTimeZone('UTC');
        /** @var DefaultDateTimeItemTransformer $transformer */
        $transformer = $this->getInjectableFactory()->create(DefaultDateTimeItemTransformer::class);
        $detectedModes = [];

        foreach (self::TARGET_TIMEZONES as $tzName) {
            $tz = new DateTimeZone($tzName);

            [
                $matchedIds,
                $transformedType,
                $transformedValue,
                $expectedMidnightUtc,
                $expectedEndOfDayUtc,
                $dayPlusTwoEndId,
                $dayPlusThreeMidnightId,
                $dayPlusThreeOneSecId,
                $dayPlusThreeEndId,
                $dayPlusFourStartId,
                $dayPlusFourOneSecId,
            ] = $this->runWithoutMidnightRollover(
                $tz,
                function (DateTimeImmutable $nowLocal) use ($tzName, $utc, $transformer): array {
                    $tag = 'after3-' . preg_replace('/[^a-zA-Z0-9]/', '-', $tzName);

                    $dayPlusThreeMidnightLocal = $nowLocal->modify('+3 day')->setTime(0, 0, 0);
                    $dayPlusThreeEndLocal = $nowLocal->modify('+3 day')->setTime(23, 59, 59);

                    $dayPlusTwoEnd = $this->createTimedMeeting(
                        "$tag-day-plus-2-end",
                        $nowLocal->modify('+2 day')->setTime(23, 59, 59)->setTimezone($utc)
                    );
                    $dayPlusThreeMidnight = $this->createTimedMeeting(
                        "$tag-day-plus-3-midnight",
                        $dayPlusThreeMidnightLocal->setTimezone($utc)
                    );
                    $dayPlusThreeOneSec = $this->createTimedMeeting(
                        "$tag-day-plus-3-000001",
                        $nowLocal->modify('+3 day')->setTime(0, 0, 1)->setTimezone($utc)
                    );
                    $dayPlusThreeEnd = $this->createTimedMeeting(
                        "$tag-day-plus-3-235959",
                        $dayPlusThreeEndLocal->setTimezone($utc)
                    );
                    $dayPlusFourStart = $this->createTimedMeeting(
                        "$tag-day-plus-4-start",
                        $nowLocal->modify('+4 day')->setTime(0, 0, 0)->setTimezone($utc)
                    );
                    $dayPlusFourOneSec = $this->createTimedMeeting(
                        "$tag-day-plus-4-000001",
                        $nowLocal->modify('+4 day')->setTime(0, 0, 1)->setTimezone($utc)
                    );

                    $allCreatedIds = [
                        $dayPlusTwoEnd->getId(),
                        $dayPlusThreeMidnight->getId(),
                        $dayPlusThreeOneSec->getId(),
                        $dayPlusThreeEnd->getId(),
                        $dayPlusFourStart->getId(),
                        $dayPlusFourOneSec->getId(),
                    ];

                    // Verify real DefaultDateTimeItemTransformer::transform() directly so an off-by-one +
                    // inclusive '>=' regression (day+4 00:00:00 >=) can never masquerade as end-of-day '>'.
                    $transformed = $transformer->transform(
                        WhereItem::createBuilder()
                            ->setType(WhereType::AFTER_X_DAYS)
                            ->setAttribute('dateStart')
                            ->setValue(3)
                            ->setData(WhereDateTimeData::create()->withTimeZone($tzName))
                            ->build()
                    );

                    $matched = $this->findMeetingIdsByWhere(
                        WhereItem::fromRaw([
                            'type' => WhereType::AND,
                            'value' => [
                                [
                                    'type' => WhereType::IN,
                                    'attribute' => 'id',
                                    'value' => $allCreatedIds,
                                ],
                                [
                                    'type' => WhereType::AFTER_X_DAYS,
                                    'attribute' => 'dateStart',
                                    'value' => 3,
                                    'dateTime' => true,
                                    'timeZone' => $tzName,
                                ],
                            ],
                        ])
                    );

                    return [
                        $matched,
                        $transformed->getType(),
                        $transformed->getValue(),
                        $dayPlusThreeMidnightLocal->setTimezone($utc)->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT),
                        $dayPlusThreeEndLocal->setTimezone($utc)->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT),
                        $dayPlusTwoEnd->getId(),
                        $dayPlusThreeMidnight->getId(),
                        $dayPlusThreeOneSec->getId(),
                        $dayPlusThreeEnd->getId(),
                        $dayPlusFourStart->getId(),
                        $dayPlusFourOneSec->getId(),
                    ];
                }
            );

            $this->assertSame(
                WhereType::GREATER_THAN,
                $transformedType,
                "DefaultDateTimeItemTransformer::transform(afterXDays=3) in timezone $tzName must emit strict GREATER_THAN ('>'), never '>='."
            );

            $sortedMatched = $matchedIds;
            sort($sortedMatched);

            $midnightExclusiveSet = [
                $dayPlusThreeOneSecId,
                $dayPlusThreeEndId,
                $dayPlusFourStartId,
                $dayPlusFourOneSecId,
            ];
            sort($midnightExclusiveSet);

            $endOfDayExclusiveSet = [
                $dayPlusFourStartId,
                $dayPlusFourOneSecId,
            ];
            sort($endOfDayExclusiveSet);

            if ($transformedValue === $expectedMidnightUtc) {
                $detectedMode = 'midnight-exclusive';
                $this->assertSame(
                    $midnightExclusiveSet,
                    $sortedMatched,
                    "afterXDays=3 in timezone $tzName emitted midnight-exclusive cutoff ($expectedMidnightUtc) and must match exact DB set."
                );
                $expectedExcludedIds = [$dayPlusTwoEndId, $dayPlusThreeMidnightId];
            } elseif ($transformedValue === $expectedEndOfDayUtc) {
                $detectedMode = 'end-of-day-exclusive';
                $this->assertSame(
                    $endOfDayExclusiveSet,
                    $sortedMatched,
                    "afterXDays=3 in timezone $tzName emitted end-of-day-exclusive cutoff ($expectedEndOfDayUtc) and must match exact DB set."
                );
                $expectedExcludedIds = [
                    $dayPlusTwoEndId,
                    $dayPlusThreeMidnightId,
                    $dayPlusThreeOneSecId,
                    $dayPlusThreeEndId,
                ];
            } else {
                $this->fail(sprintf(
                    'afterXDays=3 in timezone %s transformed to unexpected UTC cutoff %s; expected exact day+3 midnight (%s) or day+3 end-of-day (%s).',
                    $tzName,
                    var_export($transformedValue, true),
                    $expectedMidnightUtc,
                    $expectedEndOfDayUtc
                ));
            }

            $detectedModes[$tzName] = $detectedMode;

            foreach ($expectedExcludedIds as $excludedId) {
                $this->assertNotContains(
                    $excludedId,
                    $matchedIds,
                    "afterXDays=3 in timezone $tzName ($detectedMode) must exclude boundary ID $excludedId."
                );
            }
        }

        $this->assertCount(
            1,
            array_unique($detectedModes),
            sprintf(
                'afterXDays=3 must use a consistent boundary mode across all target timezones; detected: %s.',
                var_export($detectedModes, true)
            )
        );
    }

    /**
     * Verifies cross-timezone today filter midnight boundaries using authenticated users'
     * persisted Preferences.timeZone via EspoCRM's real 'todays' primary filter
     * (UserTimeZoneProvider + Meeting\PrimaryFilters\Todays) across UTC, Asia/Tokyo (UTC+9),
     * and America/New_York (EST/EDT), without manually passing timeZone in the query.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testTodayFilterRespectsUserPreferencesTimeZoneMidnightBoundaries(): void
    {
        $em = $this->getEntityManager();
        $utc = new DateTimeZone('UTC');

        $meetingReadRole = [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ];

        $userNamesByTz = [];

        foreach (self::TARGET_TIMEZONES as $index => $tzName) {
            $userName = "tz-user-$index";
            $user = $this->createUser($userName, $meetingReadRole);

            /** @var Preferences $preferences */
            $preferences = $em->getRepositoryByClass(Preferences::class)->getById($user->getId());
            $preferences->set('timeZone', $tzName);
            $em->saveEntity($preferences);

            $userNamesByTz[$tzName] = $userName;
        }

        // 1. Exact per-timezone [-1s, 00:00:00, 23:59:59, +1s] boundary check as authenticated user.
        try {
            foreach (self::TARGET_TIMEZONES as $tzName) {
                $this->authenticate($userNamesByTz[$tzName]);

                $tz = new DateTimeZone($tzName);

                [$matchedIds, $expectedIds] = $this->runWithoutMidnightRollover(
                    $tz,
                    function (DateTimeImmutable $nowLocal) use ($utc): array {
                        $startUtc = $nowLocal->setTime(0, 0, 0)->setTimezone($utc);
                        $endUtc = $nowLocal->setTime(23, 59, 59)->setTimezone($utc);

                        $beforeStart = $this->createTimedMeeting('today-before', $startUtc->modify('-1 second'));
                        $atStart = $this->createTimedMeeting('today-start', $startUtc);
                        $atEnd = $this->createTimedMeeting('today-end', $endUtc);
                        $afterEnd = $this->createTimedMeeting('today-after', $endUtc->modify('+1 second'));

                        $allIds = [
                            $beforeStart->getId(),
                            $atStart->getId(),
                            $atEnd->getId(),
                            $afterEnd->getId(),
                        ];

                        $matched = $this->findMeetingIdsUsingAuthenticatedTodaysFilter($allIds);

                        return [
                            $matched,
                            [$atStart->getId(), $atEnd->getId()],
                        ];
                    }
                );

                $this->assertEqualsCanonicalizing(
                    $expectedIds,
                    $matchedIds,
                    "Authenticated 'todays' filter for user timezone $tzName must match [00:00:00, 23:59:59] local only."
                );
            }

            // 2. Simultaneous cross-timezone isolation between Asia/Tokyo (+09:00) and America/New_York (-05:00/-04:00):
            // At any instant, Tokyo's [00:00:00..23:59:59] UTC window and New York's [00:00:00..23:59:59] UTC window
            // are shifted by 10..14 hours relative to each other (depending on whether they share a calendar date or
            // Tokyo is already on the next date), so each timezone always has an exclusive non-overlapping window.
            $tokyoTz = new DateTimeZone('Asia/Tokyo');
            $nyTz = new DateTimeZone('America/New_York');

            [$tokyoMatched, $nyMatched, $tokyoOnlyId, $nyOnlyId] = $this->runWithoutMidnightRolloverMultiple(
                [$tokyoTz, $nyTz],
                function () use ($tokyoTz, $nyTz, $utc, $userNamesByTz): array {
                    $tokyoNow = new DateTimeImmutable('now', $tokyoTz);
                    $nyNow = new DateTimeImmutable('now', $nyTz);

                    $tokyoStartUtc = $tokyoNow->setTime(0, 0, 0)->setTimezone($utc);
                    $tokyoEndUtc = $tokyoNow->setTime(23, 59, 59)->setTimezone($utc);
                    $nyStartUtc = $nyNow->setTime(0, 0, 0)->setTimezone($utc);
                    $nyEndUtc = $nyNow->setTime(23, 59, 59)->setTimezone($utc);

                    if ($tokyoStartUtc < $nyStartUtc) {
                        $tokyoOnlyUtc = $tokyoStartUtc->modify('+1 hour');
                        $nyOnlyUtc = $nyEndUtc->modify('-1 hour');
                    } else {
                        $nyOnlyUtc = $nyStartUtc->modify('+1 hour');
                        $tokyoOnlyUtc = $tokyoEndUtc->modify('-1 hour');
                    }

                    $tokyoOnlyMeeting = $this->createTimedMeeting('tokyo-exclusive-today', $tokyoOnlyUtc);
                    $nyOnlyMeeting = $this->createTimedMeeting('ny-exclusive-today', $nyOnlyUtc);

                    $pairIds = [$tokyoOnlyMeeting->getId(), $nyOnlyMeeting->getId()];

                    $this->authenticate($userNamesByTz['Asia/Tokyo']);
                    $matchedForTokyo = $this->findMeetingIdsUsingAuthenticatedTodaysFilter($pairIds);

                    $this->authenticate($userNamesByTz['America/New_York']);
                    $matchedForNy = $this->findMeetingIdsUsingAuthenticatedTodaysFilter($pairIds);

                    return [
                        $matchedForTokyo,
                        $matchedForNy,
                        $tokyoOnlyMeeting->getId(),
                        $nyOnlyMeeting->getId(),
                    ];
                }
            );

            $this->assertSame([$tokyoOnlyId], $tokyoMatched);
            $this->assertSame([$nyOnlyId], $nyMatched);
        } finally {
            $this->authenticate(null);
        }
    }

    /**
     * Verifies deterministic cross-timezone date-boundary isolation and America/New_York
     * DST spring-forward (23-hour day on 2026-03-08) handling via real MariaDB queries.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCrossTimezoneDateBoundaryAndDstSpringForwardIsolation(): void
    {
        $utc = new DateTimeZone('UTC');

        // 2026-06-15 16:30:00 UTC is 2026-06-16 01:30:00 in Asia/Tokyo (UTC+9)
        // and 2026-06-15 12:30:00 in America/New_York (EDT, UTC-4).
        $crossDateMeeting = $this->createTimedMeeting(
            'Cross-TZ Midnight Meeting',
            new DateTimeImmutable('2026-06-15 16:30:00', $utc)
        );

        $tokyoJune15 = $this->findMeetingIdsByWhere(
            WhereItem::fromRaw([
                'type' => WhereType::ON,
                'attribute' => 'dateStart',
                'value' => '2026-06-15',
                'dateTime' => true,
                'timeZone' => 'Asia/Tokyo',
            ])
        );
        $tokyoJune16 = $this->findMeetingIdsByWhere(
            WhereItem::fromRaw([
                'type' => WhereType::ON,
                'attribute' => 'dateStart',
                'value' => '2026-06-16',
                'dateTime' => true,
                'timeZone' => 'Asia/Tokyo',
            ])
        );
        $nyJune15 = $this->findMeetingIdsByWhere(
            WhereItem::fromRaw([
                'type' => WhereType::ON,
                'attribute' => 'dateStart',
                'value' => '2026-06-15',
                'dateTime' => true,
                'timeZone' => 'America/New_York',
            ])
        );
        $nyJune16 = $this->findMeetingIdsByWhere(
            WhereItem::fromRaw([
                'type' => WhereType::ON,
                'attribute' => 'dateStart',
                'value' => '2026-06-16',
                'dateTime' => true,
                'timeZone' => 'America/New_York',
            ])
        );

        $this->assertNotContains($crossDateMeeting->getId(), $tokyoJune15);
        $this->assertContains($crossDateMeeting->getId(), $tokyoJune16);
        $this->assertContains($crossDateMeeting->getId(), $nyJune15);
        $this->assertNotContains($crossDateMeeting->getId(), $nyJune16);

        // DST spring-forward in America/New_York: 2026-03-08 spans 23 hours:
        // [2026-03-08 05:00:00 UTC .. 2026-03-09 03:59:59 UTC].
        $beforeDstDay = $this->createTimedMeeting(
            'DST Before',
            new DateTimeImmutable('2026-03-08 04:59:59', $utc)
        );
        $startDstDay = $this->createTimedMeeting(
            'DST Start',
            new DateTimeImmutable('2026-03-08 05:00:00', $utc)
        );
        $endDstDay = $this->createTimedMeeting(
            'DST End',
            new DateTimeImmutable('2026-03-09 03:59:59', $utc)
        );
        $afterDstDay = $this->createTimedMeeting(
            'DST After',
            new DateTimeImmutable('2026-03-09 04:00:00', $utc)
        );

        $dstMatched = $this->findMeetingIdsByWhere(
            WhereItem::fromRaw([
                'type' => WhereType::AND,
                'value' => [
                    [
                        'type' => WhereType::IN,
                        'attribute' => 'id',
                        'value' => [
                            $beforeDstDay->getId(),
                            $startDstDay->getId(),
                            $endDstDay->getId(),
                            $afterDstDay->getId(),
                        ],
                    ],
                    [
                        'type' => WhereType::ON,
                        'attribute' => 'dateStart',
                        'value' => '2026-03-08',
                        'dateTime' => true,
                        'timeZone' => 'America/New_York',
                    ],
                ],
            ])
        );

        $this->assertEqualsCanonicalizing(
            [$startDstDay->getId(), $endDstDay->getId()],
            $dstMatched,
            'America/New_York DST spring-forward day 2026-03-08 must span exactly 23 hours in UTC.'
        );
    }

    /**
     * Verifies America/New_York DST fall-back (25-hour day on 2026-11-01, EDT UTC-4 -> EST UTC-5)
     * through an authenticated non-admin Record\Service::find() query with an explicit `on` dateTime
     * filter, and confirms invalid IANA timezone identifiers fail strictly with BadRequest (HTTP 400)
     * instead of HTTP 500 Error or silently returning unfiltered records.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDstFallBack25HourDayAndAuthenticatedDateFilterBoundaries(): void
    {
        $utc = new DateTimeZone('UTC');
        $prefix = 'dst-fallback-20261101';

        $this->createUser('tz-dst-fallback-user', [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        // America/New_York DST fall-back day 2026-11-01 spans 25 hours in UTC:
        // [2026-11-01 04:00:00 UTC (Nov 1 00:00:00 EDT) .. 2026-11-02 04:59:59 UTC (Nov 1 23:59:59 EST)].
        $beforeDay = $this->createTimedMeeting(
            "$prefix-before-oct31-235959-edt",
            new DateTimeImmutable('2026-11-01 03:59:59', $utc)
        );
        $startOfDay = $this->createTimedMeeting(
            "$prefix-start-nov01-000000-edt",
            new DateTimeImmutable('2026-11-01 04:00:00', $utc)
        );
        $endOfDay = $this->createTimedMeeting(
            "$prefix-end-nov01-235959-est",
            new DateTimeImmutable('2026-11-02 04:59:59', $utc)
        );
        $afterDay = $this->createTimedMeeting(
            "$prefix-after-nov02-000000-est",
            new DateTimeImmutable('2026-11-02 05:00:00', $utc)
        );

        $allSeededIds = [
            $beforeDay->getId(),
            $startOfDay->getId(),
            $endOfDay->getId(),
            $afterDay->getId(),
        ];

        try {
            $this->authenticate('tz-dst-fallback-user');

            $meetingService = $this->getContainer()
                ->getByClass(ServiceContainer::class)
                ->getByClass(Meeting::class);

            $result = $meetingService->find(
                SearchParams::create()->withWhere(
                    WhereItem::fromRaw([
                        'type' => WhereType::AND,
                        'value' => [
                            [
                                'type' => WhereType::IN,
                                'attribute' => 'id',
                                'value' => $allSeededIds,
                            ],
                            [
                                'type' => WhereType::ON,
                                'attribute' => 'dateStart',
                                'value' => '2026-11-01',
                                'dateTime' => true,
                                'timeZone' => 'America/New_York',
                            ],
                        ],
                    ])
                )
            );

            $matchedIds = [];

            foreach ($result->getCollection() as $meeting) {
                $matchedIds[] = $meeting->getId();
            }

            $this->assertEqualsCanonicalizing(
                [$startOfDay->getId(), $endOfDay->getId()],
                $matchedIds,
                'Authenticated Meeting Record\\Service::find() ON 2026-11-01 in America/New_York must include all 25 hours of the DST fall-back day and exclude both outside boundaries.'
            );
            $this->assertNotContains($beforeDay->getId(), $matchedIds);
            $this->assertNotContains($afterDay->getId(), $matchedIds);

            // Negative boundary: invalid IANA timezone must throw BadRequest (HTTP 400) strictly
            // (via DefaultDateTimeItemTransformer) and never return HTTP 500 or silently ignore the filter.
            $invalidTzException = null;

            try {
                $meetingService->find(
                    SearchParams::create()->withWhere(
                        WhereItem::fromRaw([
                            'type' => WhereType::ON,
                            'attribute' => 'dateStart',
                            'value' => '2026-11-01',
                            'dateTime' => true,
                            'timeZone' => 'Mars/Olympus_Mons',
                        ])
                    )
                );
            } catch (BadRequest $e) {
                $invalidTzException = $e;
            }

            $this->assertInstanceOf(
                BadRequest::class,
                $invalidTzException,
                'Invalid IANA timezone Mars/Olympus_Mons must strictly throw BadRequest (HTTP 400) from Record\\Service::find().'
            );
            $this->assertSame(
                400,
                $invalidTzException->getCode(),
                'Invalid IANA timezone BadRequest must carry HTTP status code 400.'
            );
            $this->assertStringContainsString(
                'timezone',
                strtolower($invalidTzException->getMessage()),
                'Invalid IANA timezone BadRequest must report a timezone validation error.'
            );
        } finally {
            $this->authenticate(null);
        }
    }

    /**
     * Deterministically exercises EspoCRM's real DefaultDateTimeItemTransformer and MariaDB
     * Meeting SelectBuilder queries across both America/New_York DST transition days:
     * - Spring-forward 2026-03-08 (23-hour day: 05:00:00Z .. 2026-03-09 03:59:59Z, 82,799s),
     *   proving `on` / `before` / `after` do NOT spill into 2026-03-09 00:00:00 EDT (04:00:00Z).
     * - Fall-back 2026-11-01 (25-hour day: 04:00:00Z .. 2026-11-02 04:59:59Z, 89,999s),
     *   proving `on` / `before` / `after` do NOT drop the 25th hour (23:59:59 EST / 04:59:59Z).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDateTimeFiltersAcrossDstSpringForwardAndFallBackBoundaries(): void
    {
        $utc = new DateTimeZone('UTC');
        $nyName = 'America/New_York';
        $nyData = WhereDateTimeData::create()->withTimeZone($nyName);

        /** @var DefaultDateTimeItemTransformer $transformer */
        $transformer = $this->getInjectableFactory()->create(DefaultDateTimeItemTransformer::class);

        // 1. Verify real DefaultDateTimeItemTransformer exact UTC bounds for 23h spring-forward & 25h fall-back days.
        $springOnTransformed = $transformer->transform(
            WhereItem::createBuilder()
                ->setType(WhereType::ON)
                ->setAttribute('dateStart')
                ->setValue('2026-03-08')
                ->setData($nyData)
                ->build()
        );
        $this->assertSame(WhereType::BETWEEN, $springOnTransformed->getType());
        $this->assertSame(
            ['2026-03-08 05:00:00', '2026-03-09 03:59:59'],
            $springOnTransformed->getValue(),
            'Spring-forward day 2026-03-08 in America/New_York must span exactly 23 hours (05:00:00Z..03:59:59Z).'
        );

        $fallOnTransformed = $transformer->transform(
            WhereItem::createBuilder()
                ->setType(WhereType::ON)
                ->setAttribute('dateStart')
                ->setValue('2026-11-01')
                ->setData($nyData)
                ->build()
        );
        $this->assertSame(WhereType::BETWEEN, $fallOnTransformed->getType());
        $this->assertSame(
            ['2026-11-01 04:00:00', '2026-11-02 04:59:59'],
            $fallOnTransformed->getValue(),
            'Fall-back day 2026-11-01 in America/New_York must span exactly 25 hours (04:00:00Z..04:59:59Z).'
        );

        // 2. End-to-end MariaDB queries straddling exact 1-second boundaries around both DST transitions.
        $springBefore = $this->createTimedMeeting('dst-sf-before', new DateTimeImmutable('2026-03-08 04:59:59', $utc))->getId();
        $springStart = $this->createTimedMeeting('dst-sf-start', new DateTimeImmutable('2026-03-08 05:00:00', $utc))->getId();
        $springPreGap = $this->createTimedMeeting('dst-sf-pre-gap', new DateTimeImmutable('2026-03-08 06:59:59', $utc))->getId();
        $springPostGap = $this->createTimedMeeting('dst-sf-post-gap', new DateTimeImmutable('2026-03-08 07:00:00', $utc))->getId();
        $springEnd = $this->createTimedMeeting('dst-sf-end-23h', new DateTimeImmutable('2026-03-09 03:59:59', $utc))->getId();
        $springAfter = $this->createTimedMeeting('dst-sf-after-23h', new DateTimeImmutable('2026-03-09 04:00:00', $utc))->getId();
        $springPool = [$springBefore, $springStart, $springPreGap, $springPostGap, $springEnd, $springAfter];

        $springOnMatched = $this->findMeetingIdsByWhere(
            WhereItem::fromRaw([
                'type' => WhereType::AND,
                'value' => [
                    ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $springPool],
                    [
                        'type' => WhereType::ON,
                        'attribute' => 'dateStart',
                        'value' => '2026-03-08',
                        'dateTime' => true,
                        'timeZone' => $nyName,
                    ],
                ],
            ])
        );
        $this->assertEqualsCanonicalizing(
            [$springStart, $springPreGap, $springPostGap, $springEnd],
            $springOnMatched,
            'MariaDB ON 2026-03-08 (America/New_York) must include all 23h records and exclude 04:59:59Z & 04:00:00Z+1d.'
        );

        $springBeforeMatched = $this->findMeetingIdsByWhere(
            WhereItem::fromRaw([
                'type' => WhereType::AND,
                'value' => [
                    ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $springPool],
                    [
                        'type' => WhereType::BEFORE,
                        'attribute' => 'dateStart',
                        'value' => '2026-03-08',
                        'dateTime' => true,
                        'timeZone' => $nyName,
                    ],
                ],
            ])
        );
        $this->assertSame([$springBefore], $springBeforeMatched);

        $springAfterMatched = $this->findMeetingIdsByWhere(
            WhereItem::fromRaw([
                'type' => WhereType::AND,
                'value' => [
                    ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $springPool],
                    [
                        'type' => WhereType::AFTER,
                        'attribute' => 'dateStart',
                        'value' => '2026-03-08',
                        'dateTime' => true,
                        'timeZone' => $nyName,
                    ],
                ],
            ])
        );
        $this->assertSame([$springAfter], $springAfterMatched);

        $fallBefore = $this->createTimedMeeting('dst-fb-before', new DateTimeImmutable('2026-11-01 03:59:59', $utc))->getId();
        $fallStart = $this->createTimedMeeting('dst-fb-start', new DateTimeImmutable('2026-11-01 04:00:00', $utc))->getId();
        $fallOverlap = $this->createTimedMeeting('dst-fb-overlap', new DateTimeImmutable('2026-11-01 06:30:00', $utc))->getId();
        $fallEnd25h = $this->createTimedMeeting('dst-fb-end-25h', new DateTimeImmutable('2026-11-02 04:59:59', $utc))->getId();
        $fallAfter = $this->createTimedMeeting('dst-fb-after-25h', new DateTimeImmutable('2026-11-02 05:00:00', $utc))->getId();
        $fallPool = [$fallBefore, $fallStart, $fallOverlap, $fallEnd25h, $fallAfter];

        $fallOnMatched = $this->findMeetingIdsByWhere(
            WhereItem::fromRaw([
                'type' => WhereType::AND,
                'value' => [
                    ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $fallPool],
                    [
                        'type' => WhereType::ON,
                        'attribute' => 'dateStart',
                        'value' => '2026-11-01',
                        'dateTime' => true,
                        'timeZone' => $nyName,
                    ],
                ],
            ])
        );
        $this->assertEqualsCanonicalizing(
            [$fallStart, $fallOverlap, $fallEnd25h],
            $fallOnMatched,
            'MariaDB ON 2026-11-01 (America/New_York) must include the 25th hour (04:59:59Z) and exclude 03:59:59Z & 05:00:00Z.'
        );

        $fallBeforeMatched = $this->findMeetingIdsByWhere(
            WhereItem::fromRaw([
                'type' => WhereType::AND,
                'value' => [
                    ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $fallPool],
                    [
                        'type' => WhereType::BEFORE,
                        'attribute' => 'dateStart',
                        'value' => '2026-11-01',
                        'dateTime' => true,
                        'timeZone' => $nyName,
                    ],
                ],
            ])
        );
        $this->assertSame([$fallBefore], $fallBeforeMatched);

        $fallAfterMatched = $this->findMeetingIdsByWhere(
            WhereItem::fromRaw([
                'type' => WhereType::AND,
                'value' => [
                    ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $fallPool],
                    [
                        'type' => WhereType::AFTER,
                        'attribute' => 'dateStart',
                        'value' => '2026-11-01',
                        'dateTime' => true,
                        'timeZone' => $nyName,
                    ],
                ],
            ])
        );
        $this->assertSame([$fallAfter], $fallAfterMatched);
    }

    /**
     * Verifies `Core\Repositories\Event::beforeSave()` non-DST all-day Meeting UTC conversion
     * under `America/New_York` and `Asia/Tokyo` (restoring system `timeZone` in `finally`), plus
     * `Core\Field\DateTime` and `Core\Field\DateTimeOptional` `fromDateTime()`, `withTimezone()`,
     * and `add()` baselines across non-ambiguous instants and the 1st DST fall-back hour.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testAllDayEventNonDstTimezoneConversionAndDateTimeValueObjectBaselines(): void
    {
        $originalTz = $this->getConfig()->get('timeZone');

        try {
            // 1. All-day Meeting under America/New_York winter (EST, UTC-5): 2026-01-15 -> 05:00:00Z..+1d 05:00:00Z
            $this->setConfigParams(['timeZone' => 'America/New_York']);
            $this->getConfig()->update();
            $this->authenticate(null);

            $nyMeeting = $this->getEntityManager()->createEntity(Meeting::ENTITY_TYPE, [
                Field::NAME => 'QA All-Day Winter NY',
                Meeting::FIELD_IS_ALL_DAY => true,
                Meeting::FIELD_DATE_START_DATE => '2026-01-15',
                Meeting::FIELD_DATE_END_DATE => '2026-01-15',
            ]);
            $reloadedNy = $this->getEntityManager()->getRDBRepositoryByClass(Meeting::class)->getById($nyMeeting->getId());
            $this->assertNotNull($reloadedNy);
            $this->assertSame('2026-01-15 05:00:00', $reloadedNy->get(Meeting::FIELD_DATE_START));
            $this->assertSame('2026-01-16 05:00:00', $reloadedNy->get(Meeting::FIELD_DATE_END));

            // 1b. America/New_York DST spring-forward day (2026-03-08, EST UTC-5 -> EDT UTC-4) + next EDT day (2026-03-09):
            //     dateStart is strictly 05:00:00Z (EST); dateEnd is 04:00:00Z on DST-aware hardening (23h) or
            //     05:00:00Z on unpatched 10.1.4 (UTC +1 day), while post-transition 2026-03-09 is strictly 04:00:00Z..04:00:00Z.
            $nySpringMeeting = $this->getEntityManager()->createEntity(Meeting::ENTITY_TYPE, [
                Field::NAME => 'QA All-Day Spring DST NY',
                Meeting::FIELD_IS_ALL_DAY => true,
                Meeting::FIELD_DATE_START_DATE => '2026-03-08',
                Meeting::FIELD_DATE_END_DATE => '2026-03-08',
            ]);
            $reloadedNySpring = $this->getEntityManager()->getRDBRepositoryByClass(Meeting::class)->getById($nySpringMeeting->getId());
            $this->assertNotNull($reloadedNySpring);
            $this->assertSame('2026-03-08 05:00:00', $reloadedNySpring->get(Meeting::FIELD_DATE_START));
            $springEnd = $reloadedNySpring->get(Meeting::FIELD_DATE_END);
            $this->assertContains(
                $springEnd,
                ['2026-03-09 04:00:00', '2026-03-09 05:00:00'],
                'Spring-forward NY all-day end must be 04:00:00Z (DST-aware hardening) or 05:00:00Z (10.1.4 UTC +1d).'
            );
            $springMode = $springEnd === '2026-03-09 04:00:00' ? 'dst-aware' : 'utc-plus-1d';

            $nyEdtMeeting = $this->getEntityManager()->createEntity(Meeting::ENTITY_TYPE, [
                Field::NAME => 'QA All-Day Post-Spring EDT NY',
                Meeting::FIELD_IS_ALL_DAY => true,
                Meeting::FIELD_DATE_START_DATE => '2026-03-09',
                Meeting::FIELD_DATE_END_DATE => '2026-03-09',
            ]);
            $reloadedNyEdt = $this->getEntityManager()->getRDBRepositoryByClass(Meeting::class)->getById($nyEdtMeeting->getId());
            $this->assertNotNull($reloadedNyEdt);
            $this->assertSame('2026-03-09 04:00:00', $reloadedNyEdt->get(Meeting::FIELD_DATE_START));
            $this->assertSame('2026-03-10 04:00:00', $reloadedNyEdt->get(Meeting::FIELD_DATE_END));

            // 1c. America/New_York DST fall-back day (2026-11-01, EDT UTC-4 -> EST UTC-5) + next EST day (2026-11-02):
            //     dateStart is strictly 04:00:00Z (EDT); dateEnd is 05:00:00Z on DST-aware hardening (25h) or
            //     04:00:00Z on unpatched 10.1.4 (UTC +1 day), while post-transition 2026-11-02 is strictly 05:00:00Z..05:00:00Z.
            $nyFallMeeting = $this->getEntityManager()->createEntity(Meeting::ENTITY_TYPE, [
                Field::NAME => 'QA All-Day Fall DST NY',
                Meeting::FIELD_IS_ALL_DAY => true,
                Meeting::FIELD_DATE_START_DATE => '2026-11-01',
                Meeting::FIELD_DATE_END_DATE => '2026-11-01',
            ]);
            $reloadedNyFall = $this->getEntityManager()->getRDBRepositoryByClass(Meeting::class)->getById($nyFallMeeting->getId());
            $this->assertNotNull($reloadedNyFall);
            $this->assertSame('2026-11-01 04:00:00', $reloadedNyFall->get(Meeting::FIELD_DATE_START));
            $fallEnd = $reloadedNyFall->get(Meeting::FIELD_DATE_END);
            $this->assertContains(
                $fallEnd,
                ['2026-11-02 05:00:00', '2026-11-02 04:00:00'],
                'Fall-back NY all-day end must be 05:00:00Z (DST-aware hardening) or 04:00:00Z (10.1.4 UTC +1d).'
            );
            $fallMode = $fallEnd === '2026-11-02 05:00:00' ? 'dst-aware' : 'utc-plus-1d';
            $this->assertSame(
                $springMode,
                $fallMode,
                'Spring-forward and fall-back all-day DST handling must be symmetric (both dst-aware or both legacy 10.1.4 utc-plus-1d).'
            );

            $nyEstMeeting = $this->getEntityManager()->createEntity(Meeting::ENTITY_TYPE, [
                Field::NAME => 'QA All-Day Post-Fall EST NY',
                Meeting::FIELD_IS_ALL_DAY => true,
                Meeting::FIELD_DATE_START_DATE => '2026-11-02',
                Meeting::FIELD_DATE_END_DATE => '2026-11-02',
            ]);
            $reloadedNyEst = $this->getEntityManager()->getRDBRepositoryByClass(Meeting::class)->getById($nyEstMeeting->getId());
            $this->assertNotNull($reloadedNyEst);
            $this->assertSame('2026-11-02 05:00:00', $reloadedNyEst->get(Meeting::FIELD_DATE_START));
            $this->assertSame('2026-11-03 05:00:00', $reloadedNyEst->get(Meeting::FIELD_DATE_END));

            // 2. All-day Meeting under Asia/Tokyo (UTC+9): 2026-01-15 -> 2026-01-14 15:00:00Z..2026-01-15 15:00:00Z
            $this->setConfigParams(['timeZone' => 'Asia/Tokyo']);
            $this->getConfig()->update();
            $this->authenticate(null);

            $tokyoMeeting = $this->getEntityManager()->createEntity(Meeting::ENTITY_TYPE, [
                Field::NAME => 'QA All-Day Winter Tokyo',
                Meeting::FIELD_IS_ALL_DAY => true,
                Meeting::FIELD_DATE_START_DATE => '2026-01-15',
                Meeting::FIELD_DATE_END_DATE => '2026-01-15',
            ]);
            $reloadedTokyo = $this->getEntityManager()->getRDBRepositoryByClass(Meeting::class)->getById($tokyoMeeting->getId());
            $this->assertNotNull($reloadedTokyo);
            $this->assertSame('2026-01-14 15:00:00', $reloadedTokyo->get(Meeting::FIELD_DATE_START));
            $this->assertSame('2026-01-15 15:00:00', $reloadedTokyo->get(Meeting::FIELD_DATE_END));

            // 2b. Multi-day all-day Meeting (3 days: 2026-01-15..2026-01-17 under Asia/Tokyo)
            $multiDayMeeting = $this->getEntityManager()->createEntity(Meeting::ENTITY_TYPE, [
                Field::NAME => 'QA Multi-Day Tokyo',
                Meeting::FIELD_IS_ALL_DAY => true,
                Meeting::FIELD_DATE_START_DATE => '2026-01-15',
                Meeting::FIELD_DATE_END_DATE => '2026-01-17',
            ]);
            $reloadedMulti = $this->getEntityManager()->getRDBRepositoryByClass(Meeting::class)->getById($multiDayMeeting->getId());
            $this->assertNotNull($reloadedMulti);
            $this->assertSame('2026-01-14 15:00:00', $reloadedMulti->get(Meeting::FIELD_DATE_START));
            $this->assertSame('2026-01-17 15:00:00', $reloadedMulti->get(Meeting::FIELD_DATE_END));

            // 2c. Event::beforeSave() + Reminder\Saver + Event::afterRemove():
            //     isAllDay = false clears dateStartDate/dateEndDate; real DB Reminder rows (with usersIds + future
            //     dateStart) drop 1 -> 0 on status = Held and on removeEntity().
            /** @var User $currentUser */
            $currentUser = $this->getContainer()->getByClass(User::class);
            $futureStart = DateTimeField::createNow()->modify('+1 day');
            $futureEnd = $futureStart->modify('+1 hour');
            $reloadedMulti->set([
                Meeting::FIELD_IS_ALL_DAY => false,
                Meeting::FIELD_DATE_START => $futureStart->toString(),
                Meeting::FIELD_DATE_END => $futureEnd->toString(),
                'usersIds' => [$currentUser->getId()],
                'reminders' => [(object) ['type' => 'Popup', 'seconds' => 300]],
            ]);
            $this->getEntityManager()->saveEntity($reloadedMulti);
            $afterTimed = $this->getEntityManager()->getRDBRepositoryByClass(Meeting::class)->getById($multiDayMeeting->getId());
            $this->assertNotNull($afterTimed);
            $this->assertNull($afterTimed->get(Meeting::FIELD_DATE_START_DATE));
            $this->assertNull($afterTimed->get(Meeting::FIELD_DATE_END_DATE));

            $reminderRepo = $this->getEntityManager()->getRDBRepository(Reminder::ENTITY_TYPE);
            $this->assertSame(
                1,
                $reminderRepo->where([
                    'entityId' => $multiDayMeeting->getId(),
                    'entityType' => Meeting::ENTITY_TYPE,
                ])->count(),
                'Future Meeting with usersIds and reminders must persist 1 DB Reminder row before Held transition.'
            );

            $afterTimed->set(Meeting::FIELD_STATUS, Meeting::STATUS_HELD);
            $this->getEntityManager()->saveEntity($afterTimed);
            $this->assertSame([], $afterTimed->get('reminders'));
            $this->assertSame(
                0,
                $reminderRepo->where([
                    'entityId' => $multiDayMeeting->getId(),
                    'entityType' => Meeting::ENTITY_TYPE,
                ])->count(),
                'Marking Meeting Held must remove persisted DB Reminder rows.'
            );

            $removableMeeting = $this->getEntityManager()->createEntity(Meeting::ENTITY_TYPE, [
                Field::NAME => 'QA Removable Reminder Meeting',
                Meeting::FIELD_DATE_START => $futureStart->toString(),
                Meeting::FIELD_DATE_END => $futureEnd->toString(),
                'usersIds' => [$currentUser->getId()],
                'reminders' => [(object) ['type' => 'Popup', 'seconds' => 300]],
            ]);
            $this->assertSame(
                1,
                $reminderRepo->where([
                    'entityId' => $removableMeeting->getId(),
                    'entityType' => Meeting::ENTITY_TYPE,
                ])->count(),
                'Future removable Meeting must persist 1 DB Reminder row before removeEntity().'
            );
            $this->getEntityManager()->removeEntity($removableMeeting);
            $this->assertSame(
                0,
                $reminderRepo->where([
                    'entityId' => $removableMeeting->getId(),
                    'entityType' => Meeting::ENTITY_TYPE,
                ])->count(),
                'Event::afterRemove() must delete persisted DB Reminder rows.'
            );

            // 2d. Invalid dateEndDate string -> RuntimeException from Event::beforeSave()
            $badEventEx = null;
            try {
                $this->getEntityManager()->createEntity(Meeting::ENTITY_TYPE, [
                    Field::NAME => 'QA Invalid Date Meeting',
                    Meeting::FIELD_IS_ALL_DAY => true,
                    Meeting::FIELD_DATE_START_DATE => '2026-01-15',
                    Meeting::FIELD_DATE_END_DATE => 'not-a-date',
                ]);
            } catch (RuntimeException $e) {
                $badEventEx = $e;
            }
            $this->assertInstanceOf(RuntimeException::class, $badEventEx, 'Malformed dateEndDate must throw RuntimeException.');
            $this->assertStringContainsString('Bad date-time.', $badEventEx->getMessage());
            $this->assertSame(
                0,
                $this->getEntityManager()
                    ->getRDBRepositoryByClass(Meeting::class)
                    ->where([Field::NAME => 'QA Invalid Date Meeting'])
                    ->count(),
                'Rejected invalid-date Meeting must not persist to MariaDB.'
            );
        } finally {
            $this->authenticate(null);
            $this->setConfigParams(['timeZone' => $originalTz]);
            $this->getConfig()->update();
        }

        // 3. Core\Field\DateTime & DateTimeOptional non-ambiguous + 1st DST fall-back hour + invalid string baselines
        $nyTz = new DateTimeZone('America/New_York');
        $tokyoTz = new DateTimeZone('Asia/Tokyo');

        $nyWinter = new DateTimeImmutable('2026-01-15 10:30:00', $nyTz);
        $this->assertSame('2026-01-15 15:30:00', DateTimeField::fromDateTime($nyWinter)->toString());
        $this->assertSame('2026-01-15 15:30:00', DateTimeOptional::fromDateTime($nyWinter)->toString());

        $nySummer = new DateTimeImmutable('2026-06-15 10:30:00', $nyTz);
        $this->assertSame('2026-06-15 14:30:00', DateTimeField::fromDateTime($nySummer)->toString());
        $this->assertSame('2026-06-15 14:30:00', DateTimeOptional::fromDateTime($nySummer)->toString());

        $tokyoWinter = new DateTimeImmutable('2026-01-15 10:30:00', $tokyoTz);
        $this->assertSame('2026-01-15 01:30:00', DateTimeField::fromDateTime($tokyoWinter)->toString());
        $this->assertSame('2026-01-15 01:30:00', DateTimeOptional::fromDateTime($tokyoWinter)->toString());

        // 1st fall-back hour (2026-11-01 05:45:00 UTC = 01:45:00 EDT -04:00)
        $firstFallDt = DateTimeField::fromString('2026-11-01 05:45:00')->withTimezone($nyTz);
        $this->assertSame('2026-11-01 05:45:00', $firstFallDt->toString());
        $this->assertSame('2026-11-01 05:55:00', $firstFallDt->add(new DateInterval('PT10M'))->toString());

        $firstFallDto = DateTimeOptional::fromString('2026-11-01 05:45:00')->withTimezone($nyTz);
        $this->assertSame('2026-11-01 05:45:00', $firstFallDto->toString());
        $this->assertSame('2026-11-01 05:55:00', $firstFallDto->add(new DateInterval('PT10M'))->toString());

        // Invalid value-object inputs -> InvalidArgumentException
        $badDtEx = null;
        try {
            DateTimeField::fromString('invalid-datetime');
        } catch (InvalidArgumentException $e) {
            $badDtEx = $e;
        }
        $this->assertInstanceOf(InvalidArgumentException::class, $badDtEx);
        $this->assertStringContainsString('Bad value.', $badDtEx->getMessage());

        $badDtoEx = null;
        try {
            DateTimeOptional::fromString('not-a-date-or-datetime');
        } catch (InvalidArgumentException $e) {
            $badDtoEx = $e;
        }
        $this->assertInstanceOf(InvalidArgumentException::class, $badDtoEx);
        $this->assertStringContainsString('Bad value.', $badDtoEx->getMessage());
    }

    /**
     * Subtracts an exact number of real elapsed hours in UTC so relative time offsets
     * never collapse inside a local DST spring-forward gap.
     */
    private function subtractRealHoursUtc(DateTimeImmutable $instant, int $hours): DateTimeImmutable
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->modify("-{$hours} hour");
    }

    /**
     * Negative ACL check: Meeting date filter (`between`) executed through Record\Service::find()
     * as a `Meeting read=own` user must return ONLY the caller's own matching Meetings and exclude foreign
     * Meetings inside the exact same date window.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDateFilterEnforcesRecordLevelReadOwnAcl(): void
    {
        $owner = $this->createUser([
            User::FIELD_USER_NAME => 'tz-acl-owner',
            'lastName' => 'TzAclOwner',
        ], [
            'data' => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);
        $other = $this->createUser([
            User::FIELD_USER_NAME => 'tz-acl-other',
            'lastName' => 'TzAclOther',
        ], [
            'data' => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $em = $this->getEntityManager();
        $ownMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
            Field::NAME => 'QA TZ ACL Own Meeting',
            Meeting::FIELD_DATE_START => '2026-06-15 10:00:00',
            Meeting::FIELD_DATE_END => '2026-06-15 11:00:00',
            'assignedUserId' => $owner->getId(),
            'usersIds' => [$owner->getId()],
        ]);
        $foreignMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
            Field::NAME => 'QA TZ ACL Foreign Meeting',
            Meeting::FIELD_DATE_START => '2026-06-15 10:30:00',
            Meeting::FIELD_DATE_END => '2026-06-15 11:30:00',
            'assignedUserId' => $other->getId(),
            'usersIds' => [$other->getId()],
        ]);

        try {
            $this->authenticate('tz-acl-owner');
            $service = $this->getContainer()
                ->getByClass(ServiceContainer::class)
                ->getByClass(Meeting::class);

            $result = $service->find(
                SearchParams::create()->withWhere(
                    WhereItem::fromRaw([
                        'type' => WhereType::AND,
                        'value' => [
                            [
                                'type' => WhereType::IN,
                                'attribute' => 'id',
                                'value' => [$ownMeeting->getId(), $foreignMeeting->getId()],
                            ],
                            [
                                'type' => WhereType::BETWEEN,
                                'attribute' => 'dateStart',
                                'value' => ['2026-06-15 00:00:00', '2026-06-15 23:59:59'],
                                'dateTime' => true,
                                'timeZone' => 'UTC',
                            ],
                        ],
                    ])
                )
            );

            $ids = [];
            foreach ($result->getCollection() as $m) {
                $ids[] = $m->getId();
            }

            $this->assertSame(
                [$ownMeeting->getId()],
                $ids,
                'Meeting read=own date filter must return only caller own Meeting and exclude foreign Meeting.'
            );
        } finally {
            $this->authenticate(null);
        }
    }

    /**
     * Guards against a midnight calendar-day rollover between test record creation and query build.
     *
     * @template T
     * @param callable(DateTimeImmutable): T $callback
     * @return T
     */
    private function runWithoutMidnightRollover(DateTimeZone $tz, callable $callback): mixed
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $nowBefore = new DateTimeImmutable('now', $tz);
            $result = $callback($nowBefore);
            $nowAfter = new DateTimeImmutable('now', $tz);

            if ($nowBefore->format('Y-m-d') === $nowAfter->format('Y-m-d')) {
                return $result;
            }
        }

        throw new RuntimeException(
            "Unable to complete callback without midnight rollover in timezone {$tz->getName()} after 5 attempts."
        );
    }

    /**
     * Guards against a midnight calendar-day rollover across multiple timezones simultaneously.
     *
     * @template T
     * @param DateTimeZone[] $timeZones
     * @param callable(): T $callback
     * @return T
     */
    private function runWithoutMidnightRolloverMultiple(array $timeZones, callable $callback): mixed
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $datesBefore = array_map(
                static fn (DateTimeZone $tz): string => (new DateTimeImmutable('now', $tz))->format('Y-m-d'),
                $timeZones
            );

            $result = $callback();

            $datesAfter = array_map(
                static fn (DateTimeZone $tz): string => (new DateTimeImmutable('now', $tz))->format('Y-m-d'),
                $timeZones
            );

            if ($datesBefore === $datesAfter) {
                return $result;
            }
        }

        throw new RuntimeException('Unable to complete callback without multi-timezone midnight rollover after 5 attempts.');
    }

    /**
     * @param string[] $candidateIds
     * @return string[]
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function findMeetingIdsUsingAuthenticatedTodaysFilter(array $candidateIds): array
    {
        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Meeting::class);

        $result = $service->find(
            SearchParams::create()
                ->withPrimaryFilter('todays')
                ->withWhere(
                    WhereItem::fromRaw([
                        'type' => WhereType::IN,
                        'attribute' => 'id',
                        'value' => $candidateIds,
                    ])
                )
        );

        $ids = [];

        foreach ($result->getCollection() as $meeting) {
            $ids[] = $meeting->getId();
        }

        return $ids;
    }

    private function createTimedMeeting(string $name, DateTimeImmutable $dateStartUtc): Meeting
    {
        $format = DateTimeUtil::SYSTEM_DATE_TIME_FORMAT;
        $dateEndUtc = $dateStartUtc->modify('+1 hour');

        /** @var Meeting $meeting */
        $meeting = $this->getEntityManager()->createEntity(Meeting::ENTITY_TYPE, [
            Field::NAME => $name,
            'dateStart' => $dateStartUtc->format($format),
            'dateEnd' => $dateEndUtc->format($format),
            'isAllDay' => false,
        ]);

        return $meeting;
    }

    /**
     * @return string[]
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function findMeetingIdsByWhere(WhereItem $where): array
    {
        $query = $this->getInjectableFactory()
            ->create(SelectBuilderFactory::class)
            ->create()
            ->from(Meeting::ENTITY_TYPE)
            ->withSearchParams(
                SearchParams::create()->withWhere($where)
            )
            ->build();

        $collection = $this->getEntityManager()
            ->getRDBRepositoryByClass(Meeting::class)
            ->clone($query)
            ->find();

        $ids = [];

        foreach ($collection as $meeting) {
            $ids[] = $meeting->getId();
        }

        return $ids;
    }
}
