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

namespace Espo\Tools\WorkingTime\Util;

use Espo\Entities\WorkingTimeCalendar;
use Espo\Entities\WorkingTimeRange;
use Espo\Tools\WorkingTime\Calendar\WorkingDate;

class CalendarUtil
{
    private WorkingTimeCalendar $workingTimeCalendar;

    public function __construct(WorkingTimeCalendar $workingTimeCalendar)
    {
        $this->workingTimeCalendar = $workingTimeCalendar;
    }

    /**
     * @param WorkingTimeRange $range
     * @return WorkingDate[]
     */
    public function rangeToDates(WorkingTimeRange $range): array
    {
        $pointer = $range->getDateStart();
        $dateEnd = $range->getDateEnd();

        if ($dateEnd->isLessThan($pointer)) {
            return [];
        }

        $isWorking = $range->getType() === WorkingTimeRange::TYPE_WORKING;

        $timeRanges = [];

        if ($isWorking) {
            $timeRanges = $range->getTimeRanges() ?? $this->workingTimeCalendar->getTimeRanges();
        }

        $list = [];

        while (true) {
            $list[] = new WorkingDate($pointer, $timeRanges);

            if ($pointer->isEqualTo($dateEnd)) {
                break;
            }

            $pointer = $pointer->modify('+1 day');
        }

        return $list;
    }
}
