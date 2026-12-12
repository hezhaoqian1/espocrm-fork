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

namespace Espo\Tools\Kanban\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Api\Route\ContentType;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Utils\Json;
use Espo\Tools\Kanban\KanbanService;
use JsonException;
use stdClass;

class PutOrder implements Action
{
    private const MAX_IDS_COUNT = 10000;
    private const MAX_ID_LENGTH = 255;

    public function __construct(private KanbanService $service)
    {}

    public function process(Request $request): Response
    {
        $data = null;
        $contentType = $request->getContentType();

        if (
            $contentType !== null &&
            strtolower(trim(explode(';', $contentType)[0])) === ContentType::APPLICATION_JSON
        ) {
            $rawBody = $request->getBodyContents();

            if ($rawBody !== null && $rawBody !== '') {
                try {
                    $decoded = Json::decode($rawBody);
                } catch (JsonException) {
                    throw new BadRequest("Invalid JSON body.");
                }

                if (!$decoded instanceof stdClass) {
                    throw new BadRequest("Body must be a JSON object.");
                }

                $data = $decoded;
            }
        }

        $data ??= $request->getParsedBody();

        $entityType = $data->entityType ?? null;
        $group = $data->group ?? null;
        $ids = $data->ids ?? null;

        if (!is_string($entityType) || $entityType === '') {
            throw new BadRequest();
        }

        if (!is_string($group) || $group === '') {
            throw new BadRequest();
        }

        if (!is_array($ids) || !array_is_list($ids)) {
            throw new BadRequest();
        }

        if (count($ids) > self::MAX_IDS_COUNT) {
            throw new BadRequest("Too many IDs in order list.");
        }

        $validIds = [];

        foreach ($ids as $id) {
            if (!is_string($id) || $id === '' || strlen($id) > self::MAX_ID_LENGTH) {
                throw new BadRequest();
            }

            $validIds[] = $id;
        }

        $this->service->order($entityType, $group, $validIds);

        return ResponseComposer::json(true);
    }
}
