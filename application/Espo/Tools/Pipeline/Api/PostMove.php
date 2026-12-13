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

namespace Espo\Tools\Pipeline\Api;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Type as WhereType;
use Espo\Core\Utils\Json;
use Espo\Entities\Pipeline;
use Espo\Tools\Pipeline\MoveService;
use InvalidArgumentException;
use JsonException;
use TypeError;

/**
 * @noinspection PhpUnused
 */
class PostMove implements Action
{
    private const int MAX_WHERE_DEPTH = 16;

    public function __construct(
        private EntityProvider $entityProvider,
        private Acl $acl,
        private MoveService $moveService,
    ) {}

    public function process(Request $request): Response
    {
        if (!$this->acl->checkScope(Pipeline::ENTITY_TYPE, Table::ACTION_EDIT)) {
            throw new Forbidden();
        }

        $id = $this->fetchId($request);
        $type = $this->fetchType($request);
        $searchParams = $this->fetchSearchParams($request);
        $entity = $this->getEntity($id);

        $this->moveService->move($entity, $type, $searchParams);

        return ResponseComposer::json(true);
    }

    /**
     * @throws BadRequest
     */
    private function fetchId(Request $request): string
    {
        $id = $request->getRouteParam('id');

        if (!is_string($id) || trim($id) === '') {
            throw new BadRequest("Bad id.");
        }

        return $id;
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function getEntity(string $id): Pipeline
    {
        $entity = $this->entityProvider->getByClass(Pipeline::class, $id);

        if (!$this->acl->checkEntityEdit($entity)) {
            throw new Forbidden();
        }

        return $entity;
    }

    /**
     * @return MoveService::TYPE_TOP|MoveService::TYPE_UP|MoveService::TYPE_DOWN|MoveService::TYPE_BOTTOM
     * @throws BadRequest
     */
    private function fetchType(Request $request): string
    {
        $type = $request->getRouteParam('type') ?? throw new BadRequest();

        if (
            !in_array(
                $type,
                [
                    MoveService::TYPE_TOP,
                    MoveService::TYPE_UP,
                    MoveService::TYPE_DOWN,
                    MoveService::TYPE_BOTTOM,
                ],
                true
            )
        ) {
            throw new BadRequest("Bad type.");
        }

        return $type;
    }

    /**
     * @throws BadRequest
     */
    private function fetchSearchParams(Request $request): SearchParams
    {
        $body = $request->getParsedBody();

        if (!property_exists($body, 'whereGroup') || $body->whereGroup === null) {
            return SearchParams::create();
        }

        if (!is_array($body->whereGroup) || !array_is_list($body->whereGroup)) {
            throw new BadRequest("Bad whereGroup.");
        }

        try {
            $rawWhere = Json::decode(Json::encode($body->whereGroup), true);
        } catch (JsonException) {
            throw new BadRequest("Bad whereGroup.");
        }

        if (!is_array($rawWhere) || !array_is_list($rawWhere)) {
            throw new BadRequest("Bad whereGroup.");
        }

        $this->validateWhereItemList($rawWhere, 0);

        try {
            $searchParams = SearchParams::fromRaw(['where' => $rawWhere]);
            // Validate compiled where structure immediately so malformed items fail with 400.
            $searchParams->getWhere();
        } catch (InvalidArgumentException) {
            throw new BadRequest("Bad whereGroup.");
        }

        return $searchParams;
    }

    /**
     * @param array<int, mixed> $items
     * @throws BadRequest
     */
    private function validateWhereItemList(array $items, int $depth): void
    {
        if ($depth > self::MAX_WHERE_DEPTH) {
            throw new BadRequest("whereGroup nesting too deep.");
        }

        foreach ($items as $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new BadRequest("Bad whereGroup item.");
            }

            $type = $item['type'] ?? null;

            if (!is_string($type) || $type === '') {
                throw new BadRequest("Bad whereGroup item type.");
            }

            if (
                $type === WhereType::AND ||
                $type === WhereType::OR ||
                $type === WhereType::NOT ||
                $type === WhereType::SUBQUERY_IN ||
                $type === WhereType::SUBQUERY_NOT_IN
            ) {
                $value = $item['value'] ?? null;

                if (!is_array($value) || !array_is_list($value)) {
                    throw new BadRequest("Bad {$type} whereGroup item.");
                }

                $this->validateWhereItemStructure($item);
                $this->validateWhereItemList($value, $depth + 1);

                continue;
            }

            if ($type === 'textFilter' || $type === 'primary') {
                if ($depth !== 0) {
                    throw new BadRequest("Nested {$type} whereGroup item is not allowed.");
                }

                $value = $item['value'] ?? null;

                if (!is_string($value) || ($type === 'primary' && !$value)) {
                    throw new BadRequest("Bad {$type} whereGroup item.");
                }

                continue;
            }

            if ($type === 'bool') {
                if ($depth !== 0) {
                    throw new BadRequest("Nested bool whereGroup item is not allowed.");
                }

                $value = $item['value'] ?? null;

                if (!is_array($value) || $value === [] || !array_is_list($value)) {
                    throw new BadRequest("Bad bool whereGroup item.");
                }

                foreach ($value as $filterName) {
                    if (!is_string($filterName) || $filterName === '') {
                        throw new BadRequest("Bad bool filter name.");
                    }
                }

                continue;
            }

            $this->validateWhereItemStructure($item);
        }
    }

    /**
     * @param array<string, mixed> $item
     * @throws BadRequest
     */
    private function validateWhereItemStructure(array $item): void
    {
        if (array_key_exists('attribute', $item) && $item['attribute'] !== null && !is_string($item['attribute'])) {
            throw new BadRequest("Bad attribute in whereGroup item.");
        }

        if (array_key_exists('field', $item) && $item['field'] !== null && !is_string($item['field'])) {
            throw new BadRequest("Bad field in whereGroup item.");
        }

        try {
            WhereItem::fromRaw($item);
        } catch (InvalidArgumentException|TypeError) {
            throw new BadRequest("Bad whereGroup item.");
        }
    }
}
