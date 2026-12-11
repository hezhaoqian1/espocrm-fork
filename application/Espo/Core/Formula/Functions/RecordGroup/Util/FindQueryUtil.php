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

namespace Espo\Core\Formula\Functions\RecordGroup\Util;

use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Formula\Exceptions\BadArgumentType;
use Espo\Core\Formula\Exceptions\BadArgumentValue;
use Espo\Core\Formula\Exceptions\Error;
use Espo\Core\Formula\Exceptions\NotAllowedUsage;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\Where\Item;
use Espo\Core\Utils\Json;
use Espo\ORM\Defs;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\QueryComposer\Util;
use InvalidArgumentException;
use stdClass;

class FindQueryUtil
{
    /** @var string[] */
    private const array ALLOWED_OPERATORS = [
        '=',
        '!=',
        '*',
        '!*',
        '>',
        '<',
        '>=',
        '<=',
    ];

    /** @var string[] */
    private const array FORBIDDEN_LOGICAL_KEYS = [
        'AND',
        'OR',
        'NOT',
        'EXISTS',
    ];

    public function __construct(
        private SystemRestriction $systemRestriction,
        private ?Defs $ormDefs = null,
    ) {}

    /**
     * @throws Error
     * @throws BadArgumentType
     */
    public function applyFilter(SelectBuilder $builder, mixed $filter, int $position): void
    {
        if (is_string($filter)) {
            $builder->withPrimaryFilter($filter);

            return;
        }

        if ($filter instanceof stdClass) {
            $rawWhere = Json::decode(Json::encode($filter), true);

            try {
                $where = Item::fromRaw($rawWhere);
            } catch (InvalidArgumentException $e) {
                throw new Error($e->getMessage(), 0, $e);
            }

            $builder
                ->withComplexExpressionsForbidden()
                ->withWhere($where);

            return;
        }

        if ($filter) {
            throw BadArgumentType::create($position, 'string|object');
        }
    }

    /**
     * @throws BadArgumentValue
     */
    public function applyOrder(
        SelectBuilder $builder,
        ?string $orderBy,
        string|bool|null $order,
        int $orderPosition,
    ): void {

        if (is_bool($order)) {
            $order = $order ? Order::DESC : Order::ASC;
        }

        if (is_string($order)) {
            $order = strtoupper($order);

            if ($order !== Order::ASC && $order !== Order::DESC) {
                throw BadArgumentValue::create($orderPosition, "Order must be 'ASC'|'DESC'|bool|null.");
            }
        }

        if ($orderBy) {
            $builder->withSearchParams(
                SearchParams::create()
                    ->withOrderBy($orderBy)
                    ->withOrder($order)
            );

            return;
        }

        if ($order !== null) {
            $builder->withSearchParams(
                SearchParams::create()
                    ->withOrder($order)
            );
        }

        $builder->withDefaultOrder();
    }

    /**
     * @throws NotAllowedUsage
     */
    public function assertWhereClauseKeyValid(string $entityType, string $key): void
    {
        try {
            [$expression, $operator] = Util::splitWhereKeyThrowing($key);
        } catch (InvalidArgumentException) {
            throw new NotAllowedUsage("Not allowed where key expression '$key'");
        }

        if (!in_array($operator, self::ALLOWED_OPERATORS, true)) {
            throw new NotAllowedUsage("Not allowed operator in where key '$key'.");
        }

        if (Util::isComplexExpression($expression)) {
            throw new NotAllowedUsage("Not allowed expression is where key '$key'");
        }

        $attribute = $expression;

        if (
            preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $attribute) !== 1 ||
            in_array(strtoupper($attribute), self::FORBIDDEN_LOGICAL_KEYS, true)
        ) {
            throw new NotAllowedUsage("Not allowed attribute in where key '$key'.");
        }

        if ($this->ormDefs !== null) {
            $entityDefs = $this->ormDefs->tryGetEntity($entityType);

            if (!$entityDefs || !$entityDefs->hasAttribute($attribute)) {
                throw new NotAllowedUsage("Unknown attribute in where key '$key'.");
            }
        }

        if (!$this->systemRestriction->checkAttributeRead($entityType, $attribute)) {
            throw new NotAllowedUsage("Cannot use restricted attribute in where key '$key'.");
        }
    }

    /**
     * @throws NotAllowedUsage
     */
    public function assertWhereClauseValueValid(mixed $value): void
    {
        if ($value === null || is_scalar($value)) {
            return;
        }

        if (is_array($value) && array_is_list($value)) {
            foreach ($value as $item) {
                if ($item !== null && !is_scalar($item)) {
                    throw new NotAllowedUsage("Not allowed non-scalar item in where clause value.");
                }
            }

            return;
        }

        throw new NotAllowedUsage("Not allowed value type in where clause.");
    }
}
