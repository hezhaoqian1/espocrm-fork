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

namespace Espo\Hooks\Pipeline;

use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Entities\Pipeline;
use Espo\Tools\Pipeline\MoveService;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use PDO;

/**
 * @implements BeforeSave<Pipeline>
 * @implements AfterRemove<Pipeline>
 */
class Order implements BeforeSave, AfterRemove
{
    private const int MAX_ORDER_VALUE = 2147483647;

    public function __construct(
        private EntityManager $entityManager,
        private MoveService $moveService,
    ) {}

    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        if (!$entity->isNew()) {
            return;
        }

        $entityType = $entity->get(Pipeline::FIELD_ENTITY_TYPE);

        if (!is_string($entityType) || $entityType === '') {
            return;
        }

        $query = SelectBuilder::create()
            ->from(Pipeline::ENTITY_TYPE)
            ->select(Expr::max(Expr::column(Pipeline::FIELD_ORDER)), 'max')
            ->where([
                Pipeline::FIELD_ENTITY_TYPE => $entityType,
            ])
            ->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($query);

        $row = $sth->fetch(PDO::FETCH_ASSOC);
        $sth->closeCursor();

        $max = is_array($row) && $row['max'] !== null
            ? (int) $row['max']
            : 0;

        if ($max >= self::MAX_ORDER_VALUE) {
            $this->moveService->reOrder(Pipeline::class, $entityType);

            $sth = $this->entityManager->getQueryExecutor()->execute($query);

            $row = $sth->fetch(PDO::FETCH_ASSOC);
            $sth->closeCursor();

            $max = is_array($row) && $row['max'] !== null
                ? (int) $row['max']
                : 0;
        }

        $entity->set(Pipeline::FIELD_ORDER, $max + 1);
    }

    public function afterRemove(Entity $entity, RemoveOptions $options): void
    {
        $targetEntityType = $entity->get(Pipeline::FIELD_ENTITY_TYPE);

        if (!is_string($targetEntityType) || $targetEntityType === '') {
            return;
        }

        $this->moveService->reOrder($entity::class, $targetEntityType);
    }
}
