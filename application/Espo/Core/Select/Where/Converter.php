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

namespace Espo\Core\Select\Where;

use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\Di\InjectableFactorySetter;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Select\Where\Item\Type;
use Espo\Entities\User;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Where\Comparison;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\SelectBuilder;
use InvalidArgumentException;
use RuntimeException;

/**
 * Converts a search where (passed from front-end) to a where clause (for ORM).
 */
class Converter implements InjectableFactoryAware
{
    use InjectableFactorySetter;

    private bool $inAccessControlSubQuery = false;

    public function __construct(
        private ItemConverter $itemConverter,
        private Scanner $scanner,
        private ?User $user = null,
        private ?ForeignAccessControlProvider $foreignAccessControlProvider = null,
    ) {}

    /**
     * @throws BadRequest
     */
    public function convert(SelectBuilder $queryBuilder, Item $item, ?Converter\Params $params = null): WhereItem
    {
        $applyAccessControl = $params?->applyAccessControl() ?? false;

        if ($params && $params->useSubQueryIfMany() && $this->hasRelatedMany($queryBuilder, $item)) {
            return $this->convertSubQuery($queryBuilder, $item, $applyAccessControl);
        }

        if (
            $applyAccessControl &&
            !$this->inAccessControlSubQuery &&
            $this->hasAccessControlledJoin($queryBuilder, $item)
        ) {
            return $this->convertSubQuery($queryBuilder, $item, true);
        }

        $previousApplyAccessControl = null;

        if ($this->itemConverter instanceof ItemGeneralConverter) {
            $previousApplyAccessControl = $this->itemConverter->isApplyAccessControl();
            $this->itemConverter->setApplyAccessControl($applyAccessControl);
        }

        try {
            $whereClause = [];

            foreach ($this->itemToList($item) as $subItemRaw) {
                try {
                    $subItem = Item::fromRaw($subItemRaw);
                } catch (InvalidArgumentException $e) {
                    throw new BadRequest($e->getMessage());
                }

                $part = $this->processItem($queryBuilder, $subItem);

                if ($part === []) {
                    continue;
                }

                $whereClause[] = $part;
            }

            if ($applyAccessControl && ($this->user === null || !$this->user->isSystem())) {
                $this->scanner->apply(
                    $queryBuilder,
                    $item,
                    fn (string $entityType, string $link): ?array => $this->resolveJoinConditions($entityType, $link),
                );
            } else {
                $this->scanner->apply($queryBuilder, $item);
            }

            return WhereClause::fromRaw($whereClause);
        } finally {
            if ($this->itemConverter instanceof ItemGeneralConverter && $previousApplyAccessControl !== null) {
                $this->itemConverter->setApplyAccessControl($previousApplyAccessControl);
            }
        }
    }

    private function hasAccessControlledJoin(SelectBuilder $queryBuilder, Item $item): bool
    {
        if ($this->user !== null && $this->user->isSystem()) {
            return false;
        }

        $entityType = $queryBuilder->build()->getFrom();

        if (!$entityType) {
            return false;
        }

        foreach ($this->scanner->getJoinedRelationList($entityType, $item) as $link) {
            if ($this->resolveJoinConditions($entityType, $link) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string|int, mixed>|null
     */
    private function resolveJoinConditions(string $entityType, string $link): ?array
    {
        if ($this->user !== null && $this->user->isSystem()) {
            return null;
        }

        if ($this->user === null) {
            return [Attribute::ID . '=' => []];
        }

        $provider = $this->getForeignAccessControlProvider();

        if ($provider === null) {
            return [Attribute::ID . '=' => []];
        }

        return $provider->getJoinConditions($entityType, $link, $this->user);
    }

    private function getForeignAccessControlProvider(): ?ForeignAccessControlProvider
    {
        if ($this->foreignAccessControlProvider === null && $this->injectableFactory !== null) {
            $this->foreignAccessControlProvider = $this->injectableFactory
                ->create(ForeignAccessControlProvider::class);
        }

        return $this->foreignAccessControlProvider;
    }

    private function hasRelatedMany(SelectBuilder $queryBuilder, Item $item): bool
    {
        $entityType = $queryBuilder->build()->getFrom();

        if (!$entityType) {
            throw new RuntimeException("No 'from' in queryBuilder.");
        }

        return $this->scanner->hasRelatedMany($entityType, $item);
    }

    /**
     * @return array<int|string, mixed>
     * @throws BadRequest
     */
    private function itemToList(Item $item): array
    {
        if ($item->getType() !== Type::AND) {
            return [
                $item->getRaw(),
            ];
        }

        $list = $item->getValue();

        if (!is_array($list)) {
            throw new BadRequest("Bad where item value.");
        }

        return $list;
    }

    /**
     * @return array<int|string, mixed>
     * @throws BadRequest
     */
    private function processItem(SelectBuilder $queryBuilder, Item $item): array
    {
        return $this->itemConverter->convert($queryBuilder, $item)->getRaw();
    }

    /**
     * @throws BadRequest
     */
    private function convertSubQuery(
        SelectBuilder $queryBuilder,
        Item $item,
        bool $applyAccessControl = false,
    ): Comparison {

        $entityType = $queryBuilder->build()->getFrom() ?? throw new RuntimeException();

        $subQueryBuilder = SelectBuilder::create()
            ->from($entityType)
            ->select(Attribute::ID);

        $previousInAccessControlSubQuery = $this->inAccessControlSubQuery;
        $this->inAccessControlSubQuery = true;

        try {
            $subQueryBuilder->where(
                $this->convert(
                    $subQueryBuilder,
                    $item,
                    $applyAccessControl
                        ? new Converter\Params(useSubQueryIfMany: false, applyAccessControl: true)
                        : null,
                )
            );
        } finally {
            $this->inAccessControlSubQuery = $previousInAccessControlSubQuery;
        }

        return Cond::in(
            Expr::column(Attribute::ID),
            $subQueryBuilder->build()
        );
    }
}
