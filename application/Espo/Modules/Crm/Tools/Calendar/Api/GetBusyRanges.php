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

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\DateTime;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Modules\Crm\Tools\Calendar\Item as CalendarItem;
use Espo\Modules\Crm\Tools\Calendar\Service;

use Exception;
use stdClass;

/**
 * Busy-ranges.
 */
class GetBusyRanges implements Action
{
    private const MAX_CALENDAR_RANGE = 123;
    private const int MAX_USER_LIST_COUNT = 50;

    public function __construct(
        private Service $calendarService,
        private Acl $acl,
        private Config $config,
        private Metadata $metadata,
    ) {}

    public function process(Request $request): Response
    {
        $entityType = $request->getQueryParam('entityType');

        if (!$this->checkAccess($entityType)) {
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

            if ($userId === '' || !preg_match('/^[A-Za-z0-9_=\-\.]+$/', $userId)) {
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
            $entityType,
            $request->getQueryParam('entityId')
        );

        $result = (object) [];

        foreach ($map as $userId => $itemList) {
            $result->$userId = self::itemListToRaw($itemList);
        }

        return ResponseComposer::json($result);
    }

    private function checkAccess(?string $entityType): bool
    {
        if ($this->acl->check('Calendar')) {
            return true;
        }

        /** @var string[] $calendarEntityList */
        $calendarEntityList = $this->config->get('calendarEntityList', []) ?? [];
        /** @var string[] $busyRangesEntityList */
        $busyRangesEntityList = $this->config->get('busyRangesEntityList', []) ?? [];

        if ($entityType !== null && $entityType !== '') {
            $isCalendarScope =
                in_array($entityType, $calendarEntityList, true) ||
                in_array($entityType, $busyRangesEntityList, true) ||
                (bool) $this->metadata->get(['scopes', $entityType, 'calendar']);

            if (!$isCalendarScope) {
                return false;
            }

            return $this->acl->tryCheck($entityType, Table::ACTION_READ) ||
                $this->acl->tryCheck($entityType, Table::ACTION_CREATE);
        }

        $candidateScopeList = array_values(array_unique(array_merge($calendarEntityList, $busyRangesEntityList)));

        foreach ($candidateScopeList as $scope) {
            if (
                $this->acl->tryCheck($scope, Table::ACTION_READ) ||
                $this->acl->tryCheck($scope, Table::ACTION_CREATE)
            ) {
                return true;
            }
        }

        return false;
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
