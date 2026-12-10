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

namespace Espo\Core\Select\Applier\AdditionalAppliers;

use Espo\Core\Name\Field;
use Espo\Core\Select\Applier\AdditionalApplier;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Util;
use Espo\Entities\StarSubscription;
use Espo\Entities\User;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\SelectBuilder;

/**
 * @noinspection PhpUnused
 */
class IsStarred implements AdditionalApplier
{
    public function __construct(
        private string $entityType,
        private User $user,
        private Metadata $metadata,
    ) {}

    public function apply(SelectBuilder $queryBuilder, SearchParams $searchParams): void
    {
        if (!$this->metadata->get("scopes.$this->entityType.stars")) {
            return;
        }

        $userId = ($this->user->hasId() && $this->user->get(Attribute::ID) !== '')
            ? $this->user->getId()
            : '';

        if ($userId === '') {
            $queryBuilder->select(Selection::create(Expr::value(false), Field::IS_STARRED));

            return;
        }

        $query = $queryBuilder->build();
        $from = $query->getFrom();

        if ($from === null || $from === '') {
            $from = $this->entityType;
        }

        $fromAlias = $query->getFromAlias();

        if ($fromAlias === null || $fromAlias === '') {
            $fromAlias = Util::toUnderScore($from);
        }

        $subAlias = (
            strcasecmp($fromAlias, 'starSubscription') === 0 ||
            strcasecmp($from, StarSubscription::ENTITY_TYPE) === 0
        )
            ? 'starSubscriptionIsStarred'
            : 'starSubscription';

        $subQuery = SelectBuilder::create()
            ->from(StarSubscription::ENTITY_TYPE, $subAlias)
            ->select(Selection::create(Expr::value(1))->withNoAlias())
            ->where([
                'userId' => $userId,
                'entityType' => $this->entityType,
                'entityId:' => $fromAlias . '.' . Attribute::ID,
            ])
            ->withDeleted()
            ->build();

        $queryBuilder->select(
            Selection::fromExists($subQuery, Field::IS_STARRED)
        );
    }
}
