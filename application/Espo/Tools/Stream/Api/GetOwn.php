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

namespace Espo\Tools\Stream\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Tools\Stream\UserRecordService;

/**
 * @noinspection PhpUnused
 */
class GetOwn implements Action
{
    public function __construct(
        private SearchParamsFetcher $searchParamsFetcher,
        private UserRecordService $service
    ) {}

    public function process(Request $request): Response
    {
        $userId = $request->getRouteParam('id');

        if (!$userId) {
            throw new BadRequest();
        }

        $searchParams = $this->fetchSearchParams($request);

        $collection = $this->service->findOwn($userId, $searchParams);

        return ResponseComposer::json($collection->toApiOutput());
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function fetchSearchParams(Request $request): SearchParams
    {
        $searchParams = $this->searchParamsFetcher->fetch($request);

        $beforeNumber = $request->getQueryParam('beforeNumber');

        if ($beforeNumber !== null && $beforeNumber !== '') {
            $normalized = ltrim($beforeNumber, '0');

            if (
                !ctype_digit($beforeNumber) ||
                strlen($normalized) > 19 ||
                (strlen($normalized) === 19 && strcmp($normalized, '9223372036854775807') > 0)
            ) {
                throw new BadRequest("Bad `beforeNumber`.");
            }

            $searchParams = $searchParams
                ->withWhereAdded(
                    WhereItem::createBuilder()
                        ->setAttribute('number')
                        ->setType(WhereItem\Type::LESS_THAN)
                        ->setValue((int) $beforeNumber)
                        ->build()
                );
        }

        return $searchParams;
    }
}
