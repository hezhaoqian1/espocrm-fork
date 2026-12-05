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

namespace Espo\Services;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Name\Field;
use Espo\Core\Record\LinkResult;
use Espo\Core\Record\MassLinkResult;
use Espo\Core\Record\UnlinkResult;
use Espo\Core\Record\UpdateResult;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Templates\Entities\CategoryTree;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\Core\Acl\Table as AclTable;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Acl\Exceptions\NotImplemented;

use ArrayAccess;
use Espo\Tools\CategoryTree\Move\LoopReferenceChecker;
use Espo\Tools\CategoryTree\Record\ReadTreeParams;
use stdClass;

/**
 * @template TEntity of Entity
 * @extends Record<TEntity>
 */
class RecordTree extends Record
{
    private const MAX_DEPTH = 2;

    private ?Entity $seed = null;

    /**
     * @var ?string
     * @todo Add native type in v9.3.
     */
    protected $subjectEntityType = null;

    /**
     * @var ?string
     * @todo Add native type in v9.3.
     */
    protected $categoryField = null;

    /**
     * @return ?Collection<Entity>
     * @throws Forbidden
     * @throws BadRequest
     */
    public function getTree(ReadTreeParams $params): ?Collection
    {
        if (!$this->acl->check($this->entityType, Table::ACTION_READ)) {
            throw new Forbidden();
        }

        $this->checkParentReadAccess($params->parentId);

        $path = $params->currentId ? $this->getTreeItemPath($params->currentId) : null;

        return $this->getTreeInternal($params->parentId, $params, $path);
    }

    /**
     * @param ?string[] $path
     * @param array<string, true> $visited
     * @return ?Collection<Entity>
     * @throws BadRequest
     * @throws Forbidden
     */
    private function getTreeInternal(
        ?string $parentId,
        ReadTreeParams $params,
        ?array $path,
        int $level = 0,
        array $visited = [],
    ): ?Collection {
        $maxDepth = max(0, $params->maxDepth ?? self::MAX_DEPTH);

        if ($level >= $maxDepth) {
            if ($path === null || !in_array($parentId, $path, true)) {
                return null;
            }
        }

        if ($parentId !== null) {
            if (isset($visited[$parentId])) {
                return null;
            }

            $visited[$parentId] = true;
        }

        $isParentForbidden = $this->isParentFieldForbidden();
        $isNameForbidden = $this->isNameFieldForbidden();
        $isOrderForbidden = $this->isFieldOrAttributeForbidden('order', 'order');

        $searchParams = SearchParams::create();

        if ($params->where) {
            $searchParams = $searchParams->withWhere($params->where);
        }

        $selectBuilder = $this->createUserSelectBuilder()
            ->from($this->entityType)
            ->withStrictAccessControl()
            ->withSearchParams($searchParams)
            ->buildQueryBuilder();

        if (!$isParentForbidden) {
            $selectBuilder->where(['parentId' => $parentId]);
        }

        $selectBuilder->order([]);

        if ($this->hasOrder() && !$isOrderForbidden) {
            $selectBuilder->order('order', Order::ASC);
        }

        if (!$isNameForbidden) {
            $selectBuilder->order(Field::NAME, Order::ASC);
        } else {
            $selectBuilder->order(Attribute::ID, Order::ASC);
        }

        $filterItems = false;

        if ($this->checkFilterOnlyNotEmpty()) {
            $filterItems = true;
        }

        $collection = $this->getRepository()
            ->clone($selectBuilder->build())
            ->find();

        if (
            ($params->onlyNotEmpty || $filterItems) &&
            $collection instanceof ArrayAccess
        ) {
            foreach ($collection as $i => $entity) {
                if ($this->checkItemIsEmpty($entity)) {
                    unset($collection[$i]);
                }
            }
        }

        foreach ($collection as $entity) {
            $childList = $isParentForbidden
                ? null
                : $this->getTreeInternal($entity->getId(), $params, $path, $level + 1, $visited);

            $this->prepareEntityForOutput($entity);

            if ($isNameForbidden) {
                $entity->clear('parentName');
            }

            $entity->set('childList', $childList?->getValueMapList());
        }

        return $collection;
    }

    protected function checkFilterOnlyNotEmpty(): bool
    {
        try {
            if (!$this->acl->checkScope($this->getSubjectEntityType(), Table::ACTION_CREATE)) {
                return true;
            }
        } catch (NotImplemented) {
            return false;
        }

        return false;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    protected function checkItemIsEmpty(Entity $entity): bool
    {
        return $this->checkItemIsEmptyInternal($entity, applyAccessControl: true);
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function checkItemIsEmptyInternal(Entity $entity, bool $applyAccessControl): bool
    {
        $entityType = $this->getSubjectEntityType();

        // If used without an actual subject entity.
        if (!$this->entityManager->hasRepository($entityType)) {
            return true;
        }

        $builder = $this->createUserSelectBuilder()
            ->from($entityType);

        if ($applyAccessControl) {
            $builder->withStrictAccessControl();
        }

        $query = $builder
            ->withWhere(
                WhereItem::fromRaw([
                    'type' => 'inCategory',
                    'attribute' => $this->getCategoryField(),
                    'value' => $entity->getId(),
                ])
            )
            ->build();

        $one = $this->entityManager
            ->getRDBRepository($entityType)
            ->clone($query)
            ->select([Attribute::ID])
            ->findOne();

        if ($one) {
            return false;
        }

        return true;
    }

    private function createUserSelectBuilder(): SelectBuilder
    {
        return $this->injectableFactory
            ->createWithBinding(
                SelectBuilderFactory::class,
                BindingContainerBuilder::create()
                    ->bindInstance(User::class, $this->user)
                    ->bindInstance(Acl::class, $this->acl)
                    ->build()
            )
            ->create();
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function getCategoryData(?string $id): ?stdClass
    {
        if (!$this->acl->check($this->entityType, AclTable::ACTION_READ)) {
            throw new Forbidden();
        }

        if ($id === null) {
            return null;
        }

        $category = $this->entityManager->getEntityById($this->entityType, $id);

        if (!$category) {
            throw new NotFound();
        }

        if (!$this->acl->check($category, AclTable::ACTION_READ)) {
            throw new Forbidden();
        }

        $isParentForbidden = $this->isParentFieldForbidden();
        $isNameForbidden = $this->isNameFieldForbidden();
        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList($this->entityType);

        $upperId = null;
        $upperName = null;

        if (!$isParentForbidden) {
            $rawUpperId = $category->get('parentId');

            if (is_string($rawUpperId) && $rawUpperId !== '') {
                $upper = $this->entityManager->getEntityById($this->entityType, $rawUpperId);

                if ($upper && $this->acl->check($upper, AclTable::ACTION_READ)) {
                    $upperId = $rawUpperId;
                    $upperName = ($isNameForbidden || in_array('parentName', $forbiddenAttributeList, true))
                        ? null
                        : $category->get('parentName');
                }
            }
        }

        $name = $isNameForbidden ? null : $category->get(Field::NAME);

        return (object) [
            'upperId' => $upperId,
            'upperName' => $upperName,
            'id' => $id,
            'name' => $name,
        ];
    }

    /**
     * @return string[]
     * @throws Forbidden
     */
    public function getTreeItemPath(?string $parentId = null): array
    {
        if (!$this->acl->check($this->entityType, AclTable::ACTION_READ)) {
            throw new Forbidden();
        }

        $isParentForbidden = $this->isParentFieldForbidden();

        $arr = [];
        $visited = [];

        while ($parentId !== null && $parentId !== '') {
            if (isset($visited[$parentId])) {
                break;
            }

            $visited[$parentId] = true;

            $parent = $this->entityManager->getEntityById($this->entityType, $parentId);

            if (!$parent || !$this->acl->check($parent, AclTable::ACTION_READ)) {
                break;
            }

            array_unshift($arr, $parent->getId());

            if ($isParentForbidden) {
                break;
            }

            $nextParentId = $parent->get('parentId');
            $parentId = is_string($nextParentId) ? $nextParentId : null;
        }

        return $arr;
    }

    /**
     * @throws Forbidden
     */
    private function checkParentReadAccess(?string $parentId): void
    {
        if ($parentId === null || $parentId === '') {
            return;
        }

        if ($this->isParentFieldForbidden()) {
            throw new Forbidden("No read access to 'parent' field.");
        }

        $parent = $this->entityManager->getEntityById($this->entityType, $parentId);

        if ($parent && !$this->acl->check($parent, Table::ACTION_READ)) {
            throw new Forbidden();
        }
    }

    private function isParentFieldForbidden(): bool
    {
        return $this->isFieldOrAttributeForbidden('parent', 'parentId');
    }

    private function isNameFieldForbidden(): bool
    {
        return $this->isFieldOrAttributeForbidden(Field::NAME, Field::NAME);
    }

    private function isFieldOrAttributeForbidden(string $field, string $attribute): bool
    {
        return
            in_array($field, $this->acl->getScopeForbiddenFieldList($this->entityType), true) ||
            in_array($attribute, $this->acl->getScopeForbiddenAttributeList($this->entityType), true);
    }

    private function getSeed(): Entity
    {
        if (empty($this->seed)) {
            $this->seed = $this->entityManager->getNewEntity($this->entityType);
        }

        return $this->seed;
    }

    private function hasOrder(): bool
    {
        $seed = $this->getSeed();

        if ($seed->hasAttribute('order')) {
            return true;
        }

        return false;
    }

    /**
     * @throws Forbidden
     * @throws Error
     * @todo Refactor.
     */
    protected function beforeCreateEntity(Entity $entity, stdClass $data): void
    {
        parent::beforeCreateEntity($entity, $data);

        if (!empty($data->parentId)) {
            $parent = $this->entityManager->getEntityById($this->entityType, $data->parentId);

            if (!$parent) {
                throw new Error("Tried to create tree item entity with not existing parent.");
            }

            if (!$this->acl->check($parent, Table::ACTION_EDIT)) {
                throw new Forbidden();
            }
        }
    }

    /**
     * @throws Forbidden
     * @throws BadRequest
     */
    protected function beforeDeleteEntity(Entity $entity): void
    {
        parent::beforeDeleteEntity($entity);

        $childCategory = $this->entityManager
            ->getRelation($entity, 'children')
            ->findOne();

        if ($childCategory) {
            throw Forbidden::createWithBody(
                'cannotRemoveCategoryWithChildCategory',
                Error\Body::create()->withMessageTranslation('cannotRemoveCategoryWithChildCategory')
            );
        }

        if (!$this->checkItemIsEmptyInternal($entity, applyAccessControl: false)) {
            throw Forbidden::createWithBody(
                'cannotRemoveNotEmptyCategory',
                Error\Body::create()->withMessageTranslation('cannotRemoveNotEmptyCategory')
            );
        }
    }

    /**
     * @throws Forbidden
     */
    protected function beforeUpdateEntity(Entity $entity, stdClass $data): void
    {
        parent::beforeUpdateEntity($entity, $data);

        if (
            !$entity->isNew() &&
            $entity->isAttributeChanged('parentId') &&
            $entity->get('parentId') &&
            $entity instanceof CategoryTree
        ) {
            $parentId = $entity->get('parentId');

            if ($parentId === $entity->getId()) {
                throw new Forbidden();
            }

            $parent = $this->entityManager->getEntityById($this->entityType, $parentId);

            if (!$parent) {
                throw new Forbidden("Tried to move tree item entity to not existing parent.");
            }

            if (!$this->acl->check($parent, Table::ACTION_EDIT)) {
                throw new Forbidden("No edit access to parent.");
            }

            $this->injectableFactory->create(LoopReferenceChecker::class)
                ->check($entity, $parent);
        }
    }

    public function update(string $id, stdClass $data, UpdateParams $params = new UpdateParams()): UpdateResult
    {
        if (!empty($data->parentId) && $data->parentId === $id) {
            throw new Forbidden();
        }

        return parent::update($id, $data, $params);
    }

    public function link(string $id, string $link, string $foreignId): LinkResult
    {
        if ($link === 'children') {
            throw new Forbidden("Cannot link 'children' directly.");
        }

        if ($id === $foreignId) {
            throw new Forbidden();
        }

        return parent::link($id, $link, $foreignId);
    }

    public function unlink(string $id, string $link, string $foreignId): UnlinkResult
    {
        if ($link === 'children') {
            throw new Forbidden("Cannot unlink 'children' directly.");
        }

        return parent::unlink($id, $link, $foreignId);
    }

    public function massLink(string $id, string $link, SearchParams $searchParams): MassLinkResult
    {
        if ($link === 'children') {
            throw new Forbidden("Cannot link 'children' directly.");
        }

        return parent::massLink($id, $link, $searchParams);
    }

    /**
     * @return string[]
     * @throws Forbidden
     * @throws BadRequest
     */
    public function getLastChildrenIdList(?string $parentId = null): array
    {
        if (!$this->acl->check($this->entityType, Table::ACTION_READ)) {
            throw new Forbidden();
        }

        if ($this->isParentFieldForbidden()) {
            throw new Forbidden("No read access to 'parent' field.");
        }

        $this->checkParentReadAccess($parentId);

        $query = $this->createUserSelectBuilder()
            ->from($this->entityType)
            ->withStrictAccessControl()
            ->buildQueryBuilder()
            ->where([
                'parentId' => $parentId,
            ])
            ->build();

        $idList = [];

        $includingRecords = false;

        if ($this->checkFilterOnlyNotEmpty()) {
            $includingRecords = true;
        }

        $collection = $this->getRepository()
            ->clone($query)
            ->select([Attribute::ID])
            ->find();

        foreach ($collection as $entity) {
            $subQuery = $this->createUserSelectBuilder()
                ->from($this->entityType)
                ->withStrictAccessControl()
                ->buildQueryBuilder()
                ->where([
                    'parentId' => $entity->getId(),
                ])
                ->build();

            $count = $this->getRepository()
                ->clone($subQuery)
                ->count();

            if (!$count) {
                $idList[] = $entity->getId();

                continue;
            }

            if ($includingRecords) {
                $isNotEmpty = false;

                $subCollection = $this->getRepository()
                    ->clone($subQuery)
                    ->find();

                foreach ($subCollection as $subEntity) {
                    if (!$this->checkItemIsEmpty($subEntity)) {
                        $isNotEmpty = true;

                        break;
                    }
                }

                if (!$isNotEmpty) {
                    $idList[] = $entity->getId();
                }
            }
        }

        return $idList;
    }

    private function getSubjectEntityType(): string
    {
        return $this->metadata->get("scopes.$this->entityType.categoryParentEntityType") ??
            $this->subjectEntityType ??
            substr($this->entityType, 0, strlen($this->entityType) - 8);
    }

    private function getCategoryField(): string
    {
        return $this->metadata->get("scopes.$this->entityType.categoryField") ??
            $this->categoryField ??
            'category';
    }
}
