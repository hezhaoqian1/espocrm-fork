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
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Selection;

/**
 * @template TEntity of Entity
 * @extends Database<Entity>
 */
class CategoryTree extends Database
{
    private const string ATTR_ORDER = 'order';
    private const string ATTR_PARENT_ID = 'parentId';

    private const string PATH_ATTR_ASCENDOR_ID = 'ascendorId';
    private const string PATH_ATTR_DESCENDOR_ID = 'descendorId';

    /**
     * @inheritDoc
     */
    public function save(Entity $entity, array $options = []): void
    {
        $this->entityManager
            ->getTransactionManager()
            ->run(function () use ($entity, $options) {
                $parentId = $entity->get(self::ATTR_PARENT_ID);
                $lockIds = [];

                if (!$entity->isNew() && $entity->isAttributeChanged(self::ATTR_PARENT_ID)) {
                    $lockIds[] = $entity->getId();
                }

                if (
                    ($entity->isNew() || $entity->isAttributeChanged(self::ATTR_PARENT_ID)) &&
                    is_string($parentId) &&
                    $parentId !== ''
                ) {
                    $lockIds[] = $parentId;
                }

                if ($lockIds !== []) {
                    $this->lockPathEntries($lockIds);
                }

                parent::save($entity, $options);
            });
    }

    /**
     * @inheritDoc
     */
    public function remove(Entity $entity, array $options = []): void
    {
        $this->entityManager
            ->getTransactionManager()
            ->run(function () use ($entity, $options) {
                $this->lockPathEntries([$entity->getId()]);

                parent::remove($entity, $options);
            });
    }

    /**
     * @param string[] $idList
     */
    private function lockPathEntries(array $idList): void
    {
        $idList = array_values(array_unique($idList));

        if ($idList === []) {
            return;
        }

        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($this->getPathEntityType())
            ->select([Attribute::ID])
            ->where([
                'OR' => [
                    self::PATH_ATTR_ASCENDOR_ID => $idList,
                    self::PATH_ATTR_DESCENDOR_ID => $idList,
                ],
            ])
            ->order(Attribute::ID)
            ->forUpdate()
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query)->fetchAll();
    }

    protected function beforeSave(Entity $entity, array $options = [])
    {
        if ($entity->get(self::ATTR_ORDER) === null && $entity->hasAttribute(self::ATTR_ORDER)) {
            $this->setOrderToEnd($entity);
        }

        parent::beforeSave($entity, $options);
    }

    /**
     * @param array<string, mixed> $options
     * @return void
     */
    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        $parentId = $entity->get(self::ATTR_PARENT_ID);

        $em = $this->entityManager;

        $pathEntityType = $this->getPathEntityType();

        if ($entity->isNew()) {
            if ($parentId) {
                $idExpression = Expression::value($entity->getId());

                $subSelect1 = $em->getQueryBuilder()
                    ->select()
                    ->from($pathEntityType)
                    ->select([
                        self::PATH_ATTR_ASCENDOR_ID,
                        Selection::create($idExpression, self::PATH_ATTR_DESCENDOR_ID),
                    ])
                    ->where([
                        'descendorId' => $parentId,
                    ])
                    ->build();

                $subSelect2 = $em->getQueryBuilder()
                    ->select()
                    ->select([
                        Selection::create($idExpression, self::PATH_ATTR_ASCENDOR_ID),
                        Selection::create($idExpression, self::PATH_ATTR_DESCENDOR_ID),
                    ])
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
                    'x.ascendorId:' => 'd.ascendorId',
                    'x.descendorId:' => 'a.ascendorId',
                ]
            )
            ->where([
                'd.ascendorId' => $entity->getId(),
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
        $pathRepository = $em->getRDBRepository($pathEntityType);

        $ancestorCollection = $pathRepository
            ->sth()
            ->select([self::PATH_ATTR_ASCENDOR_ID])
            ->where([self::PATH_ATTR_DESCENDOR_ID => $entity->getId()])
            ->find();

        $ancestorIdList = [];

        foreach ($ancestorCollection as $item) {
            $ancestorId = $item->get(self::PATH_ATTR_ASCENDOR_ID);

            if (is_string($ancestorId) && $ancestorId !== '') {
                $ancestorIdList[] = $ancestorId;
            }
        }

        $descendantCollection = $pathRepository
            ->sth()
            ->select([self::PATH_ATTR_DESCENDOR_ID])
            ->where([self::PATH_ATTR_ASCENDOR_ID => $entity->getId()])
            ->find();

        $descendantIdList = [];

        foreach ($descendantCollection as $item) {
            $descendantId = $item->get(self::PATH_ATTR_DESCENDOR_ID);

            if (is_string($descendantId) && $descendantId !== '') {
                $descendantIdList[] = $descendantId;
            }
        }

        if ($ancestorIdList !== [] && $descendantIdList !== []) {
            $deleteTransitive = $em->getQueryBuilder()
                ->delete()
                ->from($pathEntityType)
                ->where([
                    self::PATH_ATTR_ASCENDOR_ID => array_values(array_unique($ancestorIdList)),
                    self::PATH_ATTR_DESCENDOR_ID => array_values(array_unique($descendantIdList)),
                ])
                ->build();

            $em->getQueryExecutor()->execute($deleteTransitive);
        }

        $delete = $em->getQueryBuilder()
            ->delete()
            ->from($pathEntityType)
            ->where([
                'OR' => [
                    self::PATH_ATTR_DESCENDOR_ID => $entity->getId(),
                    self::PATH_ATTR_ASCENDOR_ID => $entity->getId(),
                ],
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
