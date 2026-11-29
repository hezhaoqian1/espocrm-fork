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

namespace Espo\Core\Select\Where;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Config;
use Espo\Core\Select\Where\Item\Type;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use DateInterval;
use Exception;
use RuntimeException;

class DefaultDateTimeItemTransformer implements DateTimeItemTransformer
{
    public function __construct(
        private Config $config,
        private Config\ApplicationConfig $applicationConfig,
    ) {}

    /**
     * @throws BadRequest
     */
    public function transform(Item $item): Item
    {
        $format = DateTimeUtil::SYSTEM_DATE_TIME_FORMAT;

        $type = $item->getType();
        $value = $item->getValue();
        $attribute = $item->getAttribute();
        $data = $item->getData();

        if (!$data instanceof Item\Data\DateTime) {
            throw new BadRequest("Bad where item.");
        }

        $timeZone = $data->getTimeZone() ?? $this->applicationConfig->getTimeZone();

        if (!$attribute) {
            throw new BadRequest("Bad datetime where item. Empty 'attribute'.");
        }

        if (!$type) {
            throw new BadRequest("Bad datetime where item. Empty 'type'.");
        }

        if (
            empty($value) &&
            in_array(
                $type,
                [
                    Type::ON,
                    Type::NOT_ON,
                    Type::BEFORE,
                    Type::AFTER,
                ]
            )
        ) {
            throw new BadRequest("Bad where item. Empty value.");
        }

        $where = [
            'attribute' => $attribute,
        ];

        try {
            $tz = new DateTimeZone($timeZone);
            $dt = $this->createNow($tz);
        } catch (Exception) {
            throw new BadRequest("Bad timezone");
        }

        switch ($type) {
            case Type::TODAY:
                $where['type'] = Type::BETWEEN;

                $todayDay = $dt->format('Y-m-d');
                $dtFrom = $this->toStartOfLocalDayByDate($todayDay, $tz);
                $dtTo = $this->toEndOfLocalDayByDate($todayDay, $tz);
                $dtFrom->setTimezone(new DateTimeZone('UTC'));
                $dtTo->setTimezone(new DateTimeZone('UTC'));

                $from = $dtFrom->format($format);
                $to = $dtTo->format($format);

                $where['value'] = [$from, $to];

                break;

            case Type::PAST:
                $where['type'] = Type::LESS_THAN_OR_EQUALS;

                $dt->setTimezone(new DateTimeZone('UTC'));

                $where['value'] = $dt->format($format);

                break;

            case Type::FUTURE:
                $where['type'] = Type::AFTER;

                $dt->setTimezone(new DateTimeZone('UTC'));

                $where['value'] = $dt->format($format);

                break;

            case Type::LAST_SEVEN_DAYS:
                $where['type'] = Type::BETWEEN;

                $dtTo = clone $dt;

                $dtTo->setTimezone(new DateTimeZone('UTC'));

                $to = $dtTo->format($format);

                $fromDay = $this->shiftLocalDate($dt, -7);
                $dtFrom = $this->toStartOfLocalDayByDate($fromDay, $tz);
                $dtFrom->setTimezone(new DateTimeZone('UTC'));

                $from = $dtFrom->format($format);

                $where['value'] = [$from, $to];

                break;

            case Type::LAST_X_DAYS:
                $where['type'] = Type::BETWEEN;

                $dtTo = clone $dt;

                $dtTo->setTimezone(new DateTimeZone('UTC'));

                $to = $dtTo->format($format);

                $number = intval($value);

                $fromDay = $this->shiftLocalDate($dt, -$number);
                $dtFrom = $this->toStartOfLocalDayByDate($fromDay, $tz);
                $dtFrom->setTimezone(new DateTimeZone('UTC'));

                $from = $dtFrom->format($format);

                $where['value'] = [$from, $to];

                break;

            case Type::NEXT_X_DAYS:
                $where['type'] = Type::BETWEEN;

                $number = intval($value);
                $targetDay = $this->shiftLocalDate($dt, $number);

                $dt->setTimezone(new DateTimeZone('UTC'));

                $from = $dt->format($format);

                $dtTo = $this->toEndOfLocalDayByDate($targetDay, $tz);
                $dtTo->setTimezone(new DateTimeZone('UTC'));

                $to = $dtTo->format($format);

                $where['value'] = [$from, $to];

                break;

            case Type::OLDER_THAN_X_DAYS:
                $where['type'] = Type::BEFORE;

                $number = intval($value);

                $targetDay = $this->shiftLocalDate($dt, -$number);
                $dt = $this->toStartOfLocalDayByDate($targetDay, $tz);
                $dt->setTimezone(new DateTimeZone('UTC'));

                $where['value'] = $dt->format($format);

                break;

            case Type::AFTER_X_DAYS:
                $where['type'] = Type::GREATER_THAN;

                $number = intval($value);

                $targetDay = $this->shiftLocalDate($dt, $number);
                $dt = $this->toEndOfLocalDayByDate($targetDay, $tz);
                $dt->setTimezone(new DateTimeZone('UTC'));

                $where['value'] = $dt->format($format);

                break;

            case Type::ON:
                $where['type'] = Type::BETWEEN;

                try {
                    $dt = new DateTime($value, $tz);
                } catch (Exception) {
                    throw new BadRequest("Bad date value or timezone.");
                }

                $trimmed = trim((string) $value);

                if (strlen($trimmed) <= 10) {
                    $day = $this->extractCalendarDate($trimmed, $dt);
                    $dt = $this->toStartOfLocalDayByDate($day, $tz);
                    $dtTo = $this->toEndOfLocalDayByDate($day, $tz);
                } else {
                    $dtTo = clone $dt;
                }

                $dt->setTimezone(new DateTimeZone('UTC'));
                $dtTo->setTimezone(new DateTimeZone('UTC'));

                $from = $dt->format($format);
                $to = $dtTo->format($format);

                $where['value'] = [$from, $to];

                break;

            case Type::NOT_ON:
                if (!is_string($value)) {
                    throw new BadRequest("Bad where item. Bad value.");
                }

                try {
                    $dt = new DateTime($value, $tz);
                } catch (Exception) {
                    throw new BadRequest("Bad date value or timezone.");
                }

                $trimmed = trim($value);

                if (strlen($trimmed) <= 10) {
                    $day = $this->extractCalendarDate($trimmed, $dt);
                    $dt = $this->toStartOfLocalDayByDate($day, $tz);
                    $dtTo = $this->toEndOfLocalDayByDate($day, $tz);
                } else {
                    $dtTo = clone $dt;
                }

                $dt->setTimezone(new DateTimeZone('UTC'));
                $dtTo->setTimezone(new DateTimeZone('UTC'));

                $from = $dt->format($format);
                $to = $dtTo->format($format);

                $where = [
                    'type' => Type::OR,
                    'value' => [
                        [
                            'type' => Type::LESS_THAN,
                            'attribute' => $attribute,
                            'value' => $from,
                        ],
                        [
                            'type' => Type::GREATER_THAN,
                            'attribute' => $attribute,
                            'value' => $to,
                        ],
                    ],
                ];

                break;

            case Type::BEFORE:
                $where['type'] = Type::BEFORE;

                try {
                    $dt = new DateTime($value, $tz);
                } catch (Exception) {
                    throw new BadRequest("Bad date value or timezone.");
                }

                $trimmed = trim((string) $value);

                if (strlen($trimmed) <= 10) {
                    $day = $this->extractCalendarDate($trimmed, $dt);
                    $dt = $this->toStartOfLocalDayByDate($day, $tz);
                }

                $dt->setTimezone(new DateTimeZone('UTC'));

                $where['value'] = $dt->format($format);

                break;

            case Type::AFTER:
                $where['type'] = Type::AFTER;

                try {
                    $dt = new DateTime($value, $tz);
                } catch (Exception) {
                    throw new BadRequest("Bad date value or timezone.");
                }

                $trimmed = trim((string) $value);

                if (strlen($trimmed) <= 10) {
                    $day = $this->extractCalendarDate($trimmed, $dt);
                    $dt = $this->toEndOfLocalDayByDate($day, $tz);
                }

                $dt->setTimezone(new DateTimeZone('UTC'));

                $where['value'] = $dt->format($format);

                break;

            case Type::BETWEEN:
                $where['type'] = Type::BETWEEN;

                if (!is_array($value) || count($value) < 2) {
                    throw new BadRequest("Bad where item. Bad value.");
                }

                try {
                    $dt = new DateTime($value[0], $tz);
                } catch (Exception) {
                    throw new BadRequest("Bad date value or timezone.");
                }

                $trimmed0 = trim((string) $value[0]);

                if (strlen($trimmed0) <= 10) {
                    $day0 = $this->extractCalendarDate($trimmed0, $dt);
                    $dt = $this->toStartOfLocalDayByDate($day0, $tz);
                }

                $dt->setTimezone(new DateTimeZone('UTC'));

                $from = $dt->format($format);

                try {
                    $dt = new DateTime($value[1], $tz);
                } catch (Exception) {
                    throw new BadRequest("Bad date value or timezone.");
                }

                $trimmed1 = trim((string) $value[1]);

                if (strlen($trimmed1) <= 10) {
                    $day1 = $this->extractCalendarDate($trimmed1, $dt);
                    $dt = $this->toEndOfLocalDayByDate($day1, $tz);
                }

                $dt->setTimezone(new DateTimeZone('UTC'));

                $to = $dt->format($format);

                $where['value'] = [$from, $to];

                break;

            case Type::CURRENT_MONTH:
            case Type::LAST_MONTH:
            case Type::NEXT_MONTH:
                $where['type'] = Type::BETWEEN;

                $dtFrom = $dt->modify('first day of this month')->setTime(0, 0);

                if ($type == Type::LAST_MONTH) {
                    $dtFrom->modify('-1 month');
                } else if ($type == Type::NEXT_MONTH) {
                    $dtFrom->modify('+1 month');
                }

                $dtTo = clone $dtFrom;
                $dtTo->modify('+1 month')->modify('-1 second');

                $dtFrom->setTimezone(new DateTimeZone('UTC'));
                $dtTo->setTimezone(new DateTimeZone('UTC'));


                $where['value'] = [$dtFrom->format($format), $dtTo->format($format)];

                break;

            case Type::CURRENT_QUARTER:
            case Type::LAST_QUARTER:
                $where['type'] = Type::BETWEEN;

                $dt = $this->createNow($tz);

                $quarter = ceil($dt->format('m') / 3);

                $dtFrom = clone $dt;
                $dtFrom->modify('first day of January this year')->setTime(0, 0);

                if ($type === Type::LAST_QUARTER) {
                    $quarter--;

                    if ($quarter == 0) {
                        $quarter = 4;
                        $dtFrom->modify('-1 year');
                    }
                }

                try {
                    $dtFrom->add(new DateInterval('P' . (($quarter - 1) * 3) . 'M'));
                } catch (Exception) {
                    throw new RuntimeException();
                }

                $dtTo = clone $dtFrom;
                    $dtTo->add(new DateInterval('P3M'))->modify('-1 second');
                    $dtFrom->setTimezone(new DateTimeZone('UTC'));
                    $dtTo->setTimezone(new DateTimeZone('UTC'));

                    $where['value'] = [
                        $dtFrom->format($format),
                        $dtTo->format($format),
                    ];

                break;

            case Type::CURRENT_YEAR:
            case Type::LAST_YEAR:
                $where['type'] = Type::BETWEEN;

                try {
                    $dtFrom = new DateTime('now', new DateTimeZone($timeZone));
                } catch (Exception) {
                    throw new BadRequest("Bad timezone.");
                }

                $dtFrom->modify('first day of January this year')->setTime(0, 0);

                if ($type == Type::LAST_YEAR) {
                    $dtFrom->modify('-1 year');
                }

                $dtTo = clone $dtFrom;
                $dtTo = $dtTo->modify('+1 year')->modify('-1 second');
                $dtFrom->setTimezone(new DateTimeZone('UTC'));
                $dtTo->setTimezone(new DateTimeZone('UTC'));

                $where['value'] = [
                    $dtFrom->format($format),
                    $dtTo->format($format),
                ];

                break;

            case Type::CURRENT_FISCAL_YEAR:
            case Type::LAST_FISCAL_YEAR:
                $where['type'] = Type::BETWEEN;

                try {
                    $dtToday = new DateTime('now', new DateTimeZone($timeZone));
                } catch (Exception) {
                    throw new BadRequest("Bad timezone.");
                }

                $dt = clone $dtToday;
                $fiscalYearShift = $this->config->get('fiscalYearShift', 0);

                $dt
                    ->modify('first day of January this year')
                    ->modify('+' . $fiscalYearShift . ' months')
                    ->setTime(0, 0);

                if (intval($dtToday->format('m')) < $fiscalYearShift + 1) {
                    $dt->modify('-1 year');
                }

                if ($type === Type::LAST_FISCAL_YEAR) {
                    $dt->modify('-1 year');
                }

                $dtFrom = clone $dt;
                $dtTo = clone $dt;
                $dtTo = $dtTo->modify('+1 year')->modify('-1 second');

                $dtFrom->setTimezone(new DateTimeZone('UTC'));
                $dtTo->setTimezone(new DateTimeZone('UTC'));

                $where['value'] = [
                    $dtFrom->format($format),
                    $dtTo->format($format),
                ];

                break;

            case Type::CURRENT_FISCAL_QUARTER:
            case Type::LAST_FISCAL_QUARTER:
                $where['type'] = Type::BETWEEN;

                try {
                    $dtToday = new DateTime('now', new DateTimeZone($timeZone));
                } catch (Exception) {
                    throw new BadRequest("Bad timezone.");
                }

                $dt = clone $dtToday;

                $fiscalYearShift = $this->config->get('fiscalYearShift', 0);

                $dt
                    ->modify('first day of January this year')
                    ->modify('+' . $fiscalYearShift . ' months')
                    ->setTime(0, 0);

                $month = intval($dtToday->format('m'));

                $quarterShift = floor(($month - $fiscalYearShift - 1) / 3);

                if ($quarterShift) {
                    if ($quarterShift >= 0) {
                        try {
                            $dt->add(new DateInterval('P' . ($quarterShift * 3) . 'M'));
                        } catch (Exception) {
                            throw new RuntimeException();
                        }
                    } else {
                        $quarterShift *= -1;

                        try {
                            $dt->sub(new DateInterval('P' . ($quarterShift * 3) . 'M'));
                        } catch (Exception) {
                            throw new RuntimeException();
                        }
                    }
                }

                if ($type === Type::LAST_FISCAL_QUARTER) {
                    $dt->modify('-3 months');
                }

                $dtFrom = clone $dt;
                $dtTo = clone $dt;
                $dtTo = $dtTo->modify('+3 months')->modify('-1 second');

                $dtFrom->setTimezone(new DateTimeZone('UTC'));
                $dtTo->setTimezone(new DateTimeZone('UTC'));

                $where['value'] = [
                    $dtFrom->format($format),
                    $dtTo->format($format),
                ];

                break;

            default:
                $where['type'] = $type;
                $where['value'] = $value;
        }

        return Item::fromRaw($where);
    }

    protected function createNow(DateTimeZone $tz): DateTime
    {
        return new DateTime('now', $tz);
    }

    private function shiftLocalDate(DateTime $dt, int $days): string
    {
        $sign = $days >= 0 ? '+' : '';

        return (new DateTimeImmutable($dt->format('Y-m-d'), new DateTimeZone('UTC')))
            ->modify($sign . $days . ' day')
            ->format('Y-m-d');
    }

    private function extractCalendarDate(string $trimmedValue, DateTime $parsed): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmedValue) === 1) {
            return $trimmedValue;
        }

        return $parsed->format('Y-m-d');
    }

    private function toStartOfLocalDayByDate(string $day, DateTimeZone $tz): DateTime
    {
        $midnight = new DateTime($day . ' 00:00:00', $tz);
        $anchor = $midnight->getTimestamp();
        $winStart = $anchor - 14400;
        $winEnd = $anchor + 14400;
        $transitions = $tz->getTransitions($winStart, $winEnd);

        if (!is_array($transitions) || count($transitions) <= 1) {
            return $midnight;
        }

        $dayStartUtc = (new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $bestExact = null;
        $bestAfter = null;
        $count = count($transitions);

        for ($i = 0; $i < $count; $i++) {
            $segStart = max($winStart, (int) $transitions[$i]['ts']);
            $segEnd = $i + 1 < $count ? min($winEnd, (int) $transitions[$i + 1]['ts'] - 1) : $winEnd;

            if ($segStart > $segEnd) {
                continue;
            }

            $offset = (int) $transitions[$i]['offset'];
            $cand = max($segStart, $dayStartUtc - $offset);

            if ($cand > $segEnd) {
                continue;
            }

            $candDate = gmdate('Y-m-d', $cand + $offset);

            if ($candDate === $day) {
                if ($bestExact === null || $cand < $bestExact) {
                    $bestExact = $cand;
                }
            } elseif ($candDate > $day) {
                if ($bestAfter === null || $cand < $bestAfter) {
                    $bestAfter = $cand;
                }
            }
        }

        $resolvedTs = $bestExact ?? $bestAfter ?? $anchor;

        return (new DateTime("@$resolvedTs"))->setTimezone($tz);
    }

    private function toEndOfLocalDayByDate(string $day, DateTimeZone $tz): DateTime
    {
        $nextDay = (new DateTimeImmutable($day, new DateTimeZone('UTC')))
            ->modify('+1 day')
            ->format('Y-m-d');

        $nextMidnight = new DateTime($nextDay . ' 00:00:00', $tz);
        $anchor = $nextMidnight->getTimestamp() - 1;
        $winStart = $anchor - 14400;
        $winEnd = $anchor + 14400;
        $transitions = $tz->getTransitions($winStart, $winEnd);

        if (!is_array($transitions) || count($transitions) <= 1) {
            return (new DateTime("@$anchor"))->setTimezone($tz);
        }

        $dayEndUtc = (new DateTimeImmutable($day . ' 23:59:59', new DateTimeZone('UTC')))->getTimestamp();
        $bestExact = null;
        $bestBefore = null;
        $count = count($transitions);

        for ($i = 0; $i < $count; $i++) {
            $segStart = max($winStart, (int) $transitions[$i]['ts']);
            $segEnd = $i + 1 < $count ? min($winEnd, (int) $transitions[$i + 1]['ts'] - 1) : $winEnd;

            if ($segStart > $segEnd) {
                continue;
            }

            $offset = (int) $transitions[$i]['offset'];
            $cand = min($segEnd, $dayEndUtc - $offset);

            if ($cand < $segStart) {
                continue;
            }

            $candDate = gmdate('Y-m-d', $cand + $offset);

            if ($candDate === $day) {
                if ($bestExact === null || $cand > $bestExact) {
                    $bestExact = $cand;
                }
            } elseif ($candDate < $day) {
                if ($bestBefore === null || $cand > $bestBefore) {
                    $bestBefore = $cand;
                }
            }
        }

        $resolvedTs = $bestExact ?? $bestBefore ?? $anchor;

        return (new DateTime("@$resolvedTs"))->setTimezone($tz);
    }
}
