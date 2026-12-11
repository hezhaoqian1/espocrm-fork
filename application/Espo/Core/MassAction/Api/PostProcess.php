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

namespace Espo\Core\MassAction\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\Service;
use Espo\Core\MassAction\ServiceParams;
use Espo\Core\MassAction\ServiceResult;
use Espo\Core\Utils\Json;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;

/**
 * Processes mass actions.
 */
class PostProcess implements Action
{
    public function __construct(private Service $service)
    {}

    public function process(Request $request): Response
    {
        $body = $request->getParsedBody();

        $entityType = $body->entityType ?? null;
        $action = $body->action ?? null;
        $params = $body->params ?? null;
        $data = $body->data ?? (object) [];
        $isIdle = $body->idle ?? false;

        if (
            !is_string($entityType) ||
            !is_string($action) ||
            !$params instanceof stdClass ||
            !$data instanceof stdClass ||
            !is_bool($isIdle) ||
            $entityType === '' ||
            $action === '' ||
            trim($entityType) !== $entityType ||
            trim($action) !== $action
        ) {
            throw new BadRequest();
        }

        try {
            $rawParams = $this->prepareMassActionParams($params);
            $massActionParams = Params::fromRaw($rawParams, $entityType);
        } catch (RuntimeException | InvalidArgumentException | JsonException $e) {
            throw new BadRequest($e->getMessage());
        }

        $serviceParams = ServiceParams::create($massActionParams)
            ->withIsIdle($isIdle);

        $result = $this->service->process(
            $entityType,
            $action,
            $serviceParams,
            $data
        );

        $result = $this->convertResult($result);

        return ResponseComposer::json($result);
    }

    /**
     * @return array<string, mixed>
     * @throws BadRequest
     * @throws JsonException
     */
    private function prepareMassActionParams(stdClass $data): array
    {
        $where = $data->where ?? null;
        $searchParams = $data->searchParams ?? $data->selectData ?? null;
        $ids = $data->ids ?? null;

        if ($where !== null && !is_array($where)) {
            throw new BadRequest("Bad 'where'.");
        }

        if ($searchParams !== null && !$searchParams instanceof stdClass) {
            throw new BadRequest("Bad 'searchParams'.");
        }

        if (!is_null($where) || !is_null($searchParams)) {
            if (!is_null($ids)) {
                throw new BadRequest("Can't combine 'ids' and search params.");
            }

            $params = [];

            if (!is_null($where)) {
                $params['where'] = Json::decode(Json::encode($where), true);
            }

            if (!is_null($searchParams)) {
                $params['searchParams'] = Json::decode(Json::encode($searchParams), true);
            }

            return $params;
        }

        if (is_null($ids)) {
            throw new BadRequest("Bad search params for mass action.");
        }

        return ['ids' => $ids];
    }

    /**
     * @throws Error
     */
    private function convertResult(ServiceResult $serviceResult): stdClass
    {
        if (!$serviceResult->hasResult()) {
            return (object) [
                'id' => $serviceResult->getId(),
            ];
        }

        $result = $serviceResult->getResult();

        if (!$result) {
            throw new Error();
        }

        $data = (object) [];

        if ($result->hasCount()) {
            $data->count = $result->getCount();
        }

        if ($result->hasIds()) {
            $data->ids = $result->getIds();
        }

        return $data;
    }
}
