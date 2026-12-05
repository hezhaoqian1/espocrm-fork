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

namespace Espo\Tools\CategoryTree;

use Espo\Core\Acl;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Templates\Entities\CategoryTree;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\Option\SaveOption;
use Espo\Tools\CategoryTree\Move\LoopReferenceChecker;
use Espo\Tools\CategoryTree\Move\MoveParams;
use RuntimeException;

class MoveService
{
    private const ATTR_PARENT_ID = 'parentId';
    private const ATTR_ORDER = 'order';
    private const ATTR_NAME = 'name';
    private const FIELD_PARENT = 'parent';
    private const int MAX_REPARENT_RETRIES = 3;

    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
        private LoopReferenceChecker $loopReferenceChecker,
    ) {}

    /**
     * @throws NotFound
     * @throws Forbidden
     * @throws Error
     */
    public function move(CategoryTree $entity, MoveParams $params): void
    {
        $hasOrder = $entity->hasAttribute(self::ATTR_ORDER);

        if (!$hasOrder && $params->type !== MoveParams::TYPE_INTO) {
            throw new Error("Order not supported.");
        }

        $entityType = $entity->getEntityType();

        if (!$this->acl->checkEntityEdit($entity)) {
            throw new Forbidden("No edit access to category.");
        }

        $this->assertParentFieldReadAllowed($entityType);

        if ($hasOrder) {
            $this->assertOrderFieldEditAllowed($entityType);
        }

        $referenceId = ($params->referenceId !== null && $params->referenceId !== '')
            ? $params->referenceId
            : null;

        if ($params->type !== MoveParams::TYPE_INTO && $referenceId === null) {
            throw new Error("No reference.");
        }

        for ($attempt = 0; $attempt < self::MAX_REPARENT_RETRIES; $attempt++) {
            $needsRetry = false;

            $this->entityManager->getTransactionManager()->run(
                function () use ($entity, $entityType, $params, $referenceId, $hasOrder, &$needsRetry): void {
                    $needsRetry = $this->moveInTransaction($entity, $entityType, $params, $referenceId, $hasOrder);
                }
            );

            if (!$needsRetry) {
                return;
            }
        }

        throw new RuntimeException("Concurrent category reparent conflict.");
    }

    /**
     * Returns true if reference parent changed concurrently before lock acquisition and caller should retry.
     *
     * @throws NotFound
     * @throws Forbidden
     * @throws Error
     */
    private function moveInTransaction(
        CategoryTree $entity,
        string $entityType,
        MoveParams $params,
        ?string $referenceId,
        bool $hasOrder,
    ): bool {
        $entityId = $entity->getId();
        $repository = $this->entityManager->getRDBRepository($entityType);

        if ($params->type === MoveParams::TYPE_INTO) {
            $lockIds = ($referenceId !== null && $referenceId !== $entityId)
                ? [$entityId, $referenceId]
                : [$entityId];
            sort($lockIds, SORT_STRING);

            $lockedCollection = $repository
                ->where([Attribute::ID => $lockIds])
                ->order(Attribute::ID)
                ->forUpdate()
                ->find();

            $lockedById = [];

            foreach ($lockedCollection as $lockedItem) {
                $lockedById["\0" . $lockedItem->getId()] = $lockedItem;
            }

            $lockedEntity = $lockedById["\0" . $entityId] ?? null;

            if (!$lockedEntity instanceof CategoryTree) {
                throw new NotFound("Category record not found.");
            }

            if (!$this->acl->checkEntityEdit($lockedEntity)) {
                throw new Forbidden("No edit access to category.");
            }

            $reference = null;

            if ($referenceId !== null) {
                $reference = $lockedById["\0" . $referenceId] ?? null;

                if (!$reference) {
                    throw new NotFound("No reference record found.");
                }

                if (!$this->acl->checkEntityRead($reference)) {
                    throw new Forbidden("No read access to reference category.");
                }
            }

            $this->processInto($reference, $lockedEntity, $entity, $entityType, $hasOrder);

            return false;
        }

        if ($referenceId === null) {
            throw new Error("No reference.");
        }

        if ($referenceId === $entityId) {
            $lockedEntity = $repository
                ->where([Attribute::ID => $entityId])
                ->forUpdate()
                ->findOne();

            if (!$lockedEntity instanceof CategoryTree) {
                throw new NotFound("Category record not found.");
            }

            if (!$this->acl->checkEntityEdit($lockedEntity)) {
                throw new Forbidden("No edit access to category.");
            }

            return false;
        }

        // Read provisional parentId before acquiring locks so the entire lock set
        // (entity, reference, provisional target parent, and all target siblings) is
        // locked in one deterministic ORDER BY id FOR UPDATE query (preventing AB-BA deadlocks).
        $referencePreview = $this->entityManager->getEntityById($entityType, $referenceId);

        if (!$referencePreview) {
            throw new NotFound("No reference record found.");
        }

        if (!$this->acl->checkEntityRead($referencePreview)) {
            throw new Forbidden("No read access to reference category.");
        }

        $provisionalParentId = $this->normalizeParentId($referencePreview->get(self::ATTR_PARENT_ID));

        $lockIds = [$entityId, $referenceId];

        if ($provisionalParentId !== null) {
            $lockIds[] = $provisionalParentId;
        }

        $lockIds = array_values(array_unique($lockIds));
        sort($lockIds, SORT_STRING);

        $parentWhere = $provisionalParentId === null
            ? [
                'OR' => [
                    [self::ATTR_PARENT_ID => null],
                    [self::ATTR_PARENT_ID => ''],
                ],
            ]
            : [self::ATTR_PARENT_ID => $provisionalParentId];

        $lockedCollection = $repository
            ->where([
                'OR' => [
                    [Attribute::ID => $lockIds],
                    $parentWhere,
                ],
            ])
            ->order(Attribute::ID)
            ->forUpdate()
            ->find();

        $lockedById = [];
        $siblings = [];

        foreach ($lockedCollection as $lockedItem) {
            $itemId = $lockedItem->getId();
            $lockedById["\0" . $itemId] = $lockedItem;

            if (
                $itemId !== $entityId &&
                $this->normalizeParentId($lockedItem->get(self::ATTR_PARENT_ID)) === $provisionalParentId
            ) {
                $siblings[] = $lockedItem;
            }
        }

        $lockedEntity = $lockedById["\0" . $entityId] ?? null;

        if (!$lockedEntity instanceof CategoryTree) {
            throw new NotFound("Category record not found.");
        }

        if (!$this->acl->checkEntityEdit($lockedEntity)) {
            throw new Forbidden("No edit access to category.");
        }

        $reference = $lockedById["\0" . $referenceId] ?? null;

        if (!$reference) {
            throw new NotFound("No reference record found.");
        }

        if (!$this->acl->checkEntityRead($reference)) {
            throw new Forbidden("No read access to reference category.");
        }

        $targetParentId = $this->normalizeParentId($reference->get(self::ATTR_PARENT_ID));

        if ($targetParentId !== $provisionalParentId) {
            // Reference was moved to a different parent before we acquired locks;
            // exit cleanly (releasing locks on tx end) and retry with the new parent scope.
            return true;
        }

        $currentParentId = $this->normalizeParentId($lockedEntity->get(self::ATTR_PARENT_ID));

        if ($targetParentId !== $currentParentId) {
            $this->assertParentFieldEditAllowed($entityType);

            if ($targetParentId !== null) {
                $parent = $lockedById["\0" . $targetParentId] ?? null;

                if (!$parent) {
                    throw new NotFound("No target parent found.");
                }

                if (!$this->acl->checkEntityEdit($parent)) {
                    throw new Forbidden("No edit access to target category.");
                }

                $this->checkReferenceNoLoop($parent, $lockedEntity);
            }
        }

        $this->processReorder(
            $reference,
            $lockedEntity,
            $entity,
            $siblings,
            $targetParentId,
            $params->type === MoveParams::TYPE_BEFORE,
        );

        return false;
    }

    /**
     * @throws Forbidden
     */
    private function processInto(
        ?Entity $reference,
        CategoryTree $lockedEntity,
        CategoryTree $originalEntity,
        string $entityType,
        bool $hasOrder,
    ): void {
        $currentParentId = $this->normalizeParentId($lockedEntity->get(self::ATTR_PARENT_ID));
        $targetParentId = $reference?->getId();

        if ($targetParentId !== $currentParentId) {
            $this->assertParentFieldEditAllowed($entityType);
        }

        if ($reference) {
            if (!$this->acl->checkEntityEdit($reference)) {
                throw new Forbidden("No edit access to target category.");
            }

            $this->checkReferenceNoLoop($reference, $lockedEntity);
        }

        $attributes = [
            self::ATTR_PARENT_ID => $targetParentId,
        ];

        if ($hasOrder) {
            $attributes[self::ATTR_ORDER] = null;
        }

        $lockedEntity->setMultiple($attributes);
        $this->entityManager->saveEntity($lockedEntity);

        $originalEntity->set(self::ATTR_PARENT_ID, $lockedEntity->get(self::ATTR_PARENT_ID));

        if ($hasOrder) {
            $originalEntity->set(self::ATTR_ORDER, $lockedEntity->get(self::ATTR_ORDER));
        }
    }

    /**
     * @param Entity[] $siblings
     * @throws Forbidden
     * @throws NotFound
     */
    private function processReorder(
        Entity $reference,
        CategoryTree $lockedEntity,
        CategoryTree $originalEntity,
        array $siblings,
        ?string $targetParentId,
        bool $insertBefore,
    ): void {
        $lockedEntityId = $lockedEntity->getId();
        $referenceId = $reference->getId();

        usort($siblings, static function (Entity $a, Entity $b): int {
            $orderA = $a->get(self::ATTR_ORDER);
            $orderB = $b->get(self::ATTR_ORDER);

            if ($orderA === null && $orderB !== null) {
                return -1;
            }

            if ($orderA !== null && $orderB === null) {
                return 1;
            }

            if ($orderA !== $orderB) {
                return ((int) $orderA) <=> ((int) $orderB);
            }

            if ($a->hasAttribute(self::ATTR_NAME) && $b->hasAttribute(self::ATTR_NAME)) {
                $nameCmp = strcmp((string) ($a->get(self::ATTR_NAME) ?? ''), (string) ($b->get(self::ATTR_NAME) ?? ''));

                if ($nameCmp !== 0) {
                    return $nameCmp;
                }
            }

            return strcmp($a->getId(), $b->getId());
        });

        $ordered = [];
        $inserted = false;

        foreach ($siblings as $sibling) {
            if ($sibling->getId() === $referenceId) {
                if ($insertBefore) {
                    $ordered[] = $lockedEntity;
                    $ordered[] = $sibling;
                } else {
                    $ordered[] = $sibling;
                    $ordered[] = $lockedEntity;
                }

                $inserted = true;

                continue;
            }

            $ordered[] = $sibling;
        }

        if (!$inserted) {
            throw new NotFound("No reference record found.");
        }

        $entityNewOrder = 1;
        /** @var list<array{0: Entity, 1: int}> $siblingUpdates */
        $siblingUpdates = [];

        foreach ($ordered as $index => $item) {
            $newOrder = $index + 1;

            if ($item->getId() === $lockedEntityId) {
                $entityNewOrder = $newOrder;

                continue;
            }

            if ($item->get(self::ATTR_ORDER) !== $newOrder) {
                if (!$this->acl->checkEntityEdit($item)) {
                    throw new Forbidden("No edit access to sibling category.");
                }

                $siblingUpdates[] = [$item, $newOrder];
            }
        }

        $lockedEntity->set(self::ATTR_PARENT_ID, $targetParentId);
        $lockedEntity->set(self::ATTR_ORDER, $entityNewOrder);

        $this->entityManager->saveEntity($lockedEntity);

        foreach ($siblingUpdates as [$sibling, $newOrder]) {
            $sibling->set(self::ATTR_ORDER, $newOrder);

            if ($targetParentId === null && $sibling->get(self::ATTR_PARENT_ID) === '') {
                $sibling->set(self::ATTR_PARENT_ID, null);
            }

            $this->entityManager->saveEntity($sibling, [SaveOption::SKIP_ALL => true]);
        }

        $originalEntity->set(self::ATTR_PARENT_ID, $lockedEntity->get(self::ATTR_PARENT_ID));
        $originalEntity->set(self::ATTR_ORDER, $lockedEntity->get(self::ATTR_ORDER));
    }

    private function normalizeParentId(mixed $rawParentId): ?string
    {
        return (is_string($rawParentId) && $rawParentId !== '') ? $rawParentId : null;
    }

    /**
     * @throws Forbidden
     */
    private function assertParentFieldReadAllowed(string $entityType): void
    {
        if (
            in_array(self::FIELD_PARENT, $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ), true) ||
            in_array(self::ATTR_PARENT_ID, $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ), true)
        ) {
            throw new Forbidden("No read access to 'parent' field.");
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertParentFieldEditAllowed(string $entityType): void
    {
        if (
            in_array(self::FIELD_PARENT, $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_EDIT), true) ||
            in_array(self::ATTR_PARENT_ID, $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_EDIT), true)
        ) {
            throw new Forbidden("No edit access to 'parent' field.");
        }
    }

    /**
     * Enforce READ and EDIT ACL on 'order' while respecting built-in entityDefs-only readOnly: true
     * on KnowledgeBaseCategory/TargetListCategory/EmailTemplateCategory (which are reordered via MoveService).
     *
     * @throws Forbidden
     */
    private function assertOrderFieldEditAllowed(string $entityType): void
    {
        if (
            in_array(self::ATTR_ORDER, $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ), true) ||
            in_array(self::ATTR_ORDER, $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ), true)
        ) {
            throw new Forbidden("No read access to 'order' field.");
        }

        $restrictionTypes = [
            GlobalRestriction::TYPE_FORBIDDEN,
        ];

        if (!$this->acl->checkAdmin()) {
            $restrictionTypes[] = GlobalRestriction::TYPE_ONLY_ADMIN;
            $restrictionTypes[] = GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY;
        }

        if (
            in_array(self::ATTR_ORDER, $this->acl->getScopeRestrictedFieldList($entityType, $restrictionTypes), true) ||
            in_array(self::ATTR_ORDER, $this->acl->getScopeRestrictedAttributeList($entityType, $restrictionTypes), true)
        ) {
            throw new Forbidden("No edit access to 'order' field.");
        }

        $mapData = $this->acl->getMapData();
        $fieldTable = $mapData->fieldTable ?? null;
        $scopeTable = is_object($fieldTable) ? ($fieldTable->$entityType ?? null) : null;
        $fieldRule = is_object($scopeTable) ? ($scopeTable->order ?? null) : null;

        if (is_object($fieldRule) && ($fieldRule->edit ?? null) === Table::LEVEL_NO) {
            throw new Forbidden("No edit access to 'order' field.");
        }
    }

    /**
     * @throws Forbidden
     */
    private function checkReferenceNoLoop(Entity $reference, CategoryTree $entity): void
    {
        $this->loopReferenceChecker->check($entity, $reference, forUpdate: true);
    }
}
