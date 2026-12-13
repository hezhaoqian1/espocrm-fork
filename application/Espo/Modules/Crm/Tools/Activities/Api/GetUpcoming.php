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

namespace Espo\Modules\Crm\Tools\Activities\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Entities\User;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params;
use Espo\Modules\Crm\Tools\Activities\UpcomingService;

use const FILTER_VALIDATE_INT;

/**
 * Upcoming activities.
 *
 * @noinspection PhpUnused
 */
class GetUpcoming implements Action
{
    public function __construct(
        private User $user,
        private SearchParamsFetcher $searchParamsFetcher,
        private UpcomingService $service
    ) {}

    public function process(Request $request): Response
    {
        if ($request->hasQueryParam('userId')) {
            $userId = $request->getQueryParam('userId');

            if ($userId === null || $userId === '') {
                throw new BadRequest("Bad userId.");
            }
        } else {
            $userId = $this->user->getId();
        }

        $params = $this->fetchParams($request);

        $result = $this->service->get($userId, $params);

        return ResponseComposer::json($result->toApiOutput());
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function fetchParams(Request $request): Params
    {
        $entityTypeList = $this->fetchEntityTypeList($request);
        $futureDays = $this->fetchFutureDays($request);
        $searchParams = $this->searchParamsFetcher->fetch($request);
        $offset = $searchParams->getOffset();
        $maxSize = $searchParams->getMaxSize();

        if (($offset !== null && $offset < 0) || ($maxSize !== null && $maxSize < 0)) {
            throw new BadRequest("Bad offset or maxSize.");
        }

        return new Params(
            offset: $offset,
            maxSize: $maxSize,
            futureDays: $futureDays,
            entityTypeList: $entityTypeList,
            includeShared: $request->getQueryParam('includeShared') === 'true',
        );
    }

    /**
     * @throws BadRequest
     */
    private function fetchFutureDays(Request $request): ?int
    {
        if (!$request->hasQueryParam('futureDays')) {
            return null;
        }

        $raw = $request->getQueryParam('futureDays');

        if ($raw === '') {
            return null;
        }

        if ($raw === null || preg_match('/\A\d+\z/', $raw) !== 1) {
            throw new BadRequest("Bad futureDays.");
        }

        $value = filter_var($raw, FILTER_VALIDATE_INT);

        if ($value === false || $value < 0 || $value > UpcomingService::MAX_FUTURE_DAYS) {
            throw new BadRequest("Bad futureDays.");
        }

        return $value;
    }

    /**
     * @return ?string[]
     * @throws BadRequest
     */
    private function fetchEntityTypeList(Request $request): ?array
    {
        $entityTypeList = $request->getQueryParams()['entityTypeList'] ?? null;

        if (!is_array($entityTypeList) && $entityTypeList !== null) {
            throw new BadRequest("Bad entityTypeList.");
        }

        foreach ($entityTypeList ?? [] as $it) {
            if (!is_string($it)) {
                throw new BadRequest("Bad item in entityTypeList.");
            }
        }

        return $entityTypeList;
    }
}
