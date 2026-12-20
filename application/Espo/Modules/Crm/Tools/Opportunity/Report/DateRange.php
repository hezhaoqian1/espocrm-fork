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

namespace Espo\Modules\Crm\Tools\Opportunity\Report;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Field\Date;
use Exception;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Immutable.
 */
class DateRange
{
    public const TYPE_BETWEEN = 'between';
    public const TYPE_EVER = 'ever';
    public const TYPE_CURRENT_YEAR = 'currentYear';
    public const TYPE_CURRENT_QUARTER = 'currentQuarter';
    public const TYPE_CURRENT_MONTH = 'currentMonth';
    public const TYPE_CURRENT_FISCAL_YEAR = 'currentFiscalYear';
    public const TYPE_CURRENT_FISCAL_QUARTER = 'currentFiscalQuarter';

    private string $type;
    private ?Date $from;
    private ?Date $to;
    private int $fiscalYearShift;
    private ?DateTimeZone $timeZone = null;
    private ?DateTimeImmutable $referenceNow = null;

    public function __construct(
        string $type,
        ?Date $from = null,
        ?Date $to = null,
        int $fiscalYearShift = 0
    ) {
        if ($type === self::TYPE_BETWEEN && (!$from || !$to)) {
            throw new InvalidArgumentException("Missing range dates.");
        }

        $this->type = $type;
        $this->from = $from;
        $this->to = $to;
        $this->fiscalYearShift = $fiscalYearShift;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getFrom(): ?Date
    {
        return $this->from;
    }

    public function getTo(): ?Date
    {
        return $this->to;
    }

    public function getTimeZone(): ?DateTimeZone
    {
        return $this->timeZone;
    }

    public function withFiscalYearShift(int $fiscalYearShift): self
    {
        $obj = clone $this;
        $obj->fiscalYearShift = $fiscalYearShift;

        return $obj;
    }

    public function withTimeZone(?DateTimeZone $timeZone): self
    {
        $obj = clone $this;
        $obj->timeZone = $timeZone;

        return $obj;
    }

    /**
     * @internal
     */
    public function withReferenceNow(?DateTimeImmutable $referenceNow): self
    {
        $obj = clone $this;
        $obj->referenceNow = $referenceNow;

        return $obj;
    }

    /**
     * @internal
     */
    public function getReferenceNow(?DateTimeZone $timeZone = null): DateTimeImmutable
    {
        $effectiveTz = $timeZone ?? $this->timeZone ?? new DateTimeZone('UTC');

        return $this->referenceNow !== null
            ? $this->referenceNow->setTimezone($effectiveTz)
            : new DateTimeImmutable('now', $effectiveTz);
    }

    public static function resolveTimeZone(mixed $rawTimeZone): DateTimeZone
    {
        if (is_string($rawTimeZone) && $rawTimeZone !== '') {
            try {
                return new DateTimeZone($rawTimeZone);
            } catch (Exception) {
                return new DateTimeZone('UTC');
            }
        }

        return new DateTimeZone('UTC');
    }

    /**
     * @return array{?Date, ?Date}
     */
    public function getRange(?DateTimeZone $timeZone = null): array
    {
        if ($this->type === self::TYPE_EVER) {
            return [null, null];
        }

        if ($this->type === self::TYPE_BETWEEN) {
            return [$this->from, $this->to];
        }

        $effectiveTz = $timeZone ?? $this->timeZone;
        $today = $this->resolveToday($effectiveTz);
        $fiscalYearShift = $this->fiscalYearShift;

        switch ($this->type) {
            case self::TYPE_CURRENT_YEAR:
                $dt = Date::fromString(sprintf('%04d-01-01', $today->getYear()));

                return [
                    $dt,
                    $dt->addYears(1)
                ];

            case self::TYPE_CURRENT_QUARTER:
                $quarter = (int) ceil($today->getMonth() / 3);

                $dt = Date::fromString(sprintf('%04d-01-01', $today->getYear()))
                    ->addMonths(($quarter - 1) * 3);

                return [
                    $dt,
                    $dt->addMonths(3),
                ];

            case self::TYPE_CURRENT_MONTH:
                $dt = Date::fromString(sprintf('%04d-%02d-01', $today->getYear(), $today->getMonth()));

                return [
                    $dt,
                    $dt->addMonths(1),
                ];

            case self::TYPE_CURRENT_FISCAL_YEAR:
                $dt = Date::fromString(sprintf('%04d-01-01', $today->getYear()))
                    ->addMonths($fiscalYearShift);

                if ($today->getMonth() < $fiscalYearShift + 1) {
                    $dt = $dt->addYears(-1);
                }

                return [
                    $dt,
                    $dt->addYears(1)
                ];

            case self::TYPE_CURRENT_FISCAL_QUARTER:
                $dt = Date::fromString(sprintf('%04d-01-01', $today->getYear()))
                    ->addMonths($fiscalYearShift);

                $month = $today->getMonth();

                $quarterShift = (int) floor(($month - $fiscalYearShift - 1) / 3);

                if ($quarterShift) {
                    $dt = $dt->addMonths($quarterShift * 3);
                }

                return [
                    $dt,
                    $dt->add(new DateInterval('P3M'))
                ];
        }

        throw new UnexpectedValueException("Not supported range type");
    }

    private function resolveToday(?DateTimeZone $timeZone): Date
    {
        if ($this->referenceNow !== null) {
            $now = $timeZone !== null
                ? $this->referenceNow->setTimezone($timeZone)
                : $this->referenceNow;

            return Date::fromDateTime($now);
        }

        return Date::createToday($timeZone);
    }
}
