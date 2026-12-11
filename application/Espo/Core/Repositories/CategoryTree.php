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

namespace Espo\Core\Repositories;

use Espo\ORM\Entity;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\SelectBuilder;

/**
 * @template TEntity of Entity
 * @extends Database<Entity>
 */
class CategoryTree extends Database
{
    protected bool $transactionalSave = true;

    private const string ATTR_ORDER = 'order';
    private const string ATTR_PARENT_ID = 'parentId';

    private const string PATH_ATTR_ASCENDOR_ID = 'ascendorId';
    private const string PATH_ATTR_DESCENDOR_ID = 'descendorId';

    private function lockPathEntries(Entity $entity, bool $includeParent = true): void
    {
        $entityId = !$entity->isNew() && $entity->hasId() ? $entity->getId() : null;
        $rawParentId = $includeParent ? $entity->get(self::ATTR_PARENT_ID) : null;
        $parentId = is_string($rawParentId) && $rawParentId !== '' ? $rawParentId : null;

        if ($entityId === null && $parentId === null) {
            return;
        }

        if ($entityId === null) {
            $where = [
                self::PATH_ATTR_DESCENDOR_ID => $parentId,
            ];
        } else if ($parentId === null || $parentId === $entityId) {
            $where = [
                'OR' => [
                    self::PATH_ATTR_ASCENDOR_ID => $entityId,
                    self::PATH_ATTR_DESCENDOR_ID => $entityId,
                ],
            ];
        } else {
            $descendorIds = [$entityId, $parentId];
            sort($descendorIds, SORT_STRING);

            $where = [
                'OR' => [
                    self::PATH_ATTR_ASCENDOR_ID => $entityId,
                    self::PATH_ATTR_DESCENDOR_ID => $descendorIds,
                ],
            ];
        }

        $query = SelectBuilder::create()
            ->from($this->getPathEntityType())
            ->select([Attribute::ID])
            ->where($where)
            ->order(Attribute::ID)
            ->forUpdate()
            ->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($query);

        try {
            while ($sth->fetch() !== false) {
            }
        } finally {
            $sth->closeCursor();
        }
    }

    protected function beforeSave(Entity $entity, array $options = [])
    {
        if ($entity->get(self::ATTR_ORDER) === null && $entity->hasAttribute(self::ATTR_ORDER)) {
            $this->setOrderToEnd($entity);
        }

        parent::beforeSave($entity, $options);

        $parentId = $entity->get(self::ATTR_PARENT_ID);
        $hasParentId = is_string($parentId) && $parentId !== '';

        if (
            ($entity->isNew() && $hasParentId) ||
            (!$entity->isNew() && $entity->isAttributeChanged(self::ATTR_PARENT_ID))
        ) {
            $this->lockPathEntries($entity);
        }
    }

    protected function beforeRemove(Entity $entity, array $options = [])
    {
        parent::beforeRemove($entity, $options);

        $this->lockPathEntries($entity, includeParent: false);
    }

    /**
     * @param array<string, mixed> $options
     * @return void
     */
    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        $parentId = $entity->get(self::ATTR_PARENT_ID);
        $hasParentId = is_string($parentId) && $parentId !== '';

        if (
            !empty($options['skipBeforeSave']) &&
            (
                ($entity->isNew() && $hasParentId) ||
                (!$entity->isNew() && $entity->isAttributeChanged(self::ATTR_PARENT_ID))
            )
        ) {
            $this->lockPathEntries($entity);
        }

        $em = $this->entityManager;

        $pathEntityType = $this->getPathEntityType();

        if ($entity->isNew()) {
            if ($parentId) {
                $subSelect1 = $em->getQueryBuilder()
                    ->select()
                    ->from($pathEntityType)
                    ->select(['ascendorId', "'" . $entity->getId() . "'"])
                    ->where([
                        'descendorId' => $parentId,
                    ])
                    ->build();

                $subSelect2 = $em->getQueryBuilder()
                    ->select()
                    ->select(["'" . $entity->getId() . "'", "'" . $entity->getId() . "'"])
                    ->build();

                $select = $em->getQueryBuilder()
                    ->union()
                    ->all()
                    ->query($subSelect1)
                    ->query($subSelect2)
                    ->build();

                $insert = $em->getQueryBuilder()
                    ->insert()
                    ->into($pathEntityType)
                    ->columns(['ascendorId', 'descendorId'])
                    ->valuesQuery($select)
                    ->build();

                $em->getQueryExecutor()->execute($insert);

                return;
            }

            $insert = $em->getQueryBuilder()
                ->insert()
                ->into($pathEntityType)
                ->columns(['ascendorId', 'descendorId'])
                ->values([
                    'ascendorId' => $entity->getId(),
                    'descendorId' => $entity->getId(),
                ])
                ->build();

            $em->getQueryExecutor()->execute($insert);

            return;
        }

        if (!$entity->isAttributeChanged(self::ATTR_PARENT_ID)) {
            return;
        }

        $delete = $em->getQueryBuilder()
            ->delete()
            ->from($pathEntityType, 'a')
            ->join(
                $pathEntityType,
                'd',
                [
                    'd.descendorId:' => 'a.descendorId',
                ]
            )
            ->leftJoin(
                $pathEntityType,
                'x',
                [
                    'x.ascendorId:' => 'd.descendorId',
                    'x.descendorId:' => 'a.ascendorId',
                ]
            )
            ->where([
                'd.descendorId' => $entity->getId(),
                'x.ascendorId' => null,
            ])
            ->build();

        $em->getQueryExecutor()->execute($delete);

        if (!empty($parentId)) {
            $select = $em->getQueryBuilder()
                ->select()
                ->from($pathEntityType)
                ->select(['ascendorId', 's.descendorId'])
                ->join($pathEntityType, 's')
                ->where([
                    's.ascendorId' => $entity->getId(),
                    'descendorId' => $parentId,
                ])
                ->build();

            $insert = $em->getQueryBuilder()
                ->insert()
                ->into($pathEntityType)
                ->columns(['ascendorId', 'descendorId'])
                ->valuesQuery($select)
                ->build();

            $em->getQueryExecutor()->execute($insert);
        }
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        $pathEntityType = $this->getPathEntityType();

        $em = $this->entityManager;

        $delete = $em->getQueryBuilder()
            ->delete()
            ->from($pathEntityType)
            ->where([
                'descendorId' => $entity->getId(),
            ])
            ->build();

        $em->getQueryExecutor()->execute($delete);

        $mapper = $em->getMapper();

        if (!$mapper instanceof BaseMapper) {
            return;
        }

        $mapper->deleteFromDb($entity->getEntityType(), $entity->getId());
    }

    private function setOrderToEnd(Entity $entity): void
    {
        $parentId = $entity->get(self::ATTR_PARENT_ID);

        $where = [self::ATTR_PARENT_ID => $parentId];

        if (!$entity->isNew()) {
            $where[Attribute::ID . '!='] = $entity->getId();
        }

        $last = $this
            ->where($where)
            ->order(self::ATTR_ORDER, Order::DESC)
            ->findOne();

        $order = $last ? ($last->get(self::ATTR_ORDER) + 1) : 1;

        $entity->set(self::ATTR_ORDER, $order);
    }

    private function getPathEntityType(): string
    {
        return $this->entityType . 'Path';
    }
}
