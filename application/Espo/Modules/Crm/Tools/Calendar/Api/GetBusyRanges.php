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

namespace Espo\Modules\Crm\Tools\Calendar\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\DateTime;
use Espo\Entities\User;
use Espo\Modules\Crm\Tools\Calendar\Item as CalendarItem;
use Espo\Modules\Crm\Tools\Calendar\Service;

use Exception;
use stdClass;

/**
 * Busy-ranges.
 */
class GetBusyRanges implements Action
{
    private const int MAX_CALENDAR_RANGE = 123;
    private const int MAX_USER_LIST_COUNT = 50;

    public function __construct(
        private Service $calendarService,
        private ?User $user = null,
    ) {}

    public function process(Request $request): Response
    {
        if ($this->user?->isPortal()) {
            throw new Forbidden();
        }

        $from = $request->getQueryParam('from');
        $to = $request->getQueryParam('to');
        $userIdListString = $request->getQueryParam('userIdList');

        if (
            $from === null ||
            $from === '' ||
            $to === null ||
            $to === '' ||
            $userIdListString === null ||
            $userIdListString === ''
        ) {
            throw new BadRequest();
        }

        try {
            $fromDateTime = DateTime::fromString($from);
            $toDateTime = DateTime::fromString($to);
        } catch (Exception) {
            throw new BadRequest('Invalid date range.');
        }

        if ($toDateTime->isLessThan($fromDateTime)) {
            throw new BadRequest('Invalid date range.');
        }

        if ($toDateTime->toTimestamp() - $fromDateTime->toTimestamp() > self::MAX_CALENDAR_RANGE * 24 * 3600) {
            throw new Forbidden('Too long range.');
        }

        $userIdList = [];

        foreach (explode(',', $userIdListString) as $rawUserId) {
            $userId = trim($rawUserId);

            if ($userId === '' || preg_match('/\A[A-Za-z0-9_=\-\.]+\z/', $userId) !== 1) {
                throw new BadRequest('Invalid userIdList.');
            }

            $userIdList[] = $userId;
        }

        $userIdList = array_values(array_unique($userIdList));

        if (count($userIdList) > self::MAX_USER_LIST_COUNT) {
            throw new Forbidden('Too many users.');
        }

        $map = $this->calendarService->fetchBusyRangesForUsers(
            $userIdList,
            $fromDateTime,
            $toDateTime,
            $request->getQueryParam('entityType'),
            $request->getQueryParam('entityId')
        );

        $result = (object) [];

        foreach ($map as $userId => $itemList) {
            $result->$userId = self::itemListToRaw($itemList);
        }

        return ResponseComposer::json($result);
    }

    /**
     * @param CalendarItem[] $itemList
     * @return stdClass[]
     */
    private static function itemListToRaw(array $itemList): array
    {
        return array_map(fn (CalendarItem $item) => $item->getRaw(), $itemList);
    }
}
