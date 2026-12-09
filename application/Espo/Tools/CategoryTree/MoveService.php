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
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Repositories\CategoryTree as CategoryTreeRepository;
use Espo\Core\Templates\Entities\CategoryTree;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\Option\SaveOption;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\CategoryTree\Move\LoopReferenceChecker;
use Espo\Tools\CategoryTree\Move\MoveParams;
use PDO;
use Throwable;
use WeakReference;

class MoveService
{
    private const ATTR_PARENT_ID = 'parentId';
    private const ATTR_ORDER = 'order';
    private const ATTR_NAME = 'name';
    private const FIELD_PARENT = 'parent';
    private const string PATH_ATTR_ASCENDOR_ID = 'ascendorId';
    private const string PATH_ATTR_DESCENDOR_ID = 'descendorId';
    private const int MAX_REPARENT_RETRIES = 5;
    private const int MAX_ANCESTOR_DEPTH = 1000;

    /**
     * Built-in CategoryTree entities whose entityDefs.fields.order sets readOnly: true
     * purely to disable direct PATCH editing while still permitting reordering via MoveService.
     *
     * @var list<string>
     */
    private const array BUILTIN_READ_ONLY_ORDER_ENTITIES = [
        'KnowledgeBaseCategory',
        'TargetListCategory',
        'EmailTemplateCategory',
    ];

    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
        LoopReferenceChecker $loopReferenceChecker,
        private ?Metadata $metadata = null,
    ) {
        // $loopReferenceChecker is kept in the constructor signature for BC;
        // ancestor loop verification runs in-memory on the unified FOR UPDATE lock set.
        unset($loopReferenceChecker);
    }

    /**
     * @throws BadRequest
     * @throws Conflict
     * @throws NotFound
     * @throws Forbidden
     * @throws Error
     */
    public function move(CategoryTree $entity, MoveParams $params): void
    {
        if (
            !in_array(
                $params->type,
                [MoveParams::TYPE_INTO, MoveParams::TYPE_BEFORE, MoveParams::TYPE_AFTER],
                true
            )
        ) {
            throw new BadRequest("Invalid move type.");
        }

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

        $transactionManager = $this->entityManager->getTransactionManager();
        $isNestedTx = $transactionManager->isStarted();

        $hasOverrideParentId = false;
        $overrideParentId = null;
        /** @var string[] $extraAncestorIds */
        $extraAncestorIds = [];
        /** @var string[] $extraDescendantIds */
        $extraDescendantIds = [];

        $entityId = $entity->getId();
        $hasPathEntity = $this->hasPathEntity($entityType);

        for ($attempt = 0; $attempt < self::MAX_REPARENT_RETRIES; $attempt++) {
            $needsRetry = false;
            $pendingMissingAncestorId = null;
            $provisionalParentId = null;
            /** @var string[] $provisionalAncestors */
            $provisionalAncestors = [];

            // Run provisional non-locking preview, ancestor & descendant traversals OUTSIDE
            // TransactionManager::run() so InnoDB REPEATABLE READ never pins a stale snapshot T0
            // before FOR UPDATE locks are acquired.
            if ($params->type === MoveParams::TYPE_INTO) {
                if ($referenceId !== null && $referenceId !== $entityId) {
                    $provisionalAncestors = $this->collectProvisionalAncestorIds($entityType, $referenceId);
                }
            } elseif ($referenceId !== null && $referenceId !== $entityId) {
                if ($hasOverrideParentId) {
                    $provisionalParentId = $overrideParentId;
                } else {
                    $referencePreview = $this->entityManager->getEntityById($entityType, $referenceId);

                    if (!$referencePreview) {
                        throw new NotFound("No reference record found.");
                    }

                    if (!$this->acl->checkEntityRead($referencePreview)) {
                        throw new Forbidden("No read access to reference category.");
                    }

                    $provisionalParentId = $this->normalizeParentId($referencePreview->get(self::ATTR_PARENT_ID));
                }

                $provisionalAncestors = $this->collectProvisionalAncestorIds($entityType, $provisionalParentId);
            }

            /** @var string[] $provisionalDescendants */
            $provisionalDescendants = (
                $hasPathEntity &&
                $referenceId !== $entityId &&
                !in_array($entityId, $provisionalAncestors, true)
            )
                ? $this->collectProvisionalDescendantIds($entityType, $entityId)
                : [];

            $transactionManager->run(
                function () use (
                    $entity,
                    $entityType,
                    $params,
                    $referenceId,
                    $hasOrder,
                    $hasPathEntity,
                    $isNestedTx,
                    $provisionalParentId,
                    $provisionalAncestors,
                    $provisionalDescendants,
                    $transactionManager,
                    &$hasOverrideParentId,
                    &$overrideParentId,
                    &$extraAncestorIds,
                    &$extraDescendantIds,
                    &$pendingMissingAncestorId,
                    &$needsRetry,
                ): void {
                    $needsRetry = false;
                    $pendingMissingAncestorId = null;

                    $savedState = $entity->captureSaveState();
                    $entityRef = WeakReference::create($entity);

                    $transactionManager->addAfterRollbackCallback(
                        static function () use ($entityRef, $savedState): void {
                            $entityRef->get()?->restoreSaveState($savedState);
                        }
                    );

                    try {
                        $needsRetry = $this->moveInTransaction(
                            $entity,
                            $entityType,
                            $params,
                            $referenceId,
                            $hasOrder,
                            $hasPathEntity,
                            $isNestedTx,
                            $provisionalParentId,
                            $provisionalAncestors,
                            $provisionalDescendants,
                            $hasOverrideParentId,
                            $overrideParentId,
                            $extraAncestorIds,
                            $extraDescendantIds,
                            $pendingMissingAncestorId,
                        );
                    } catch (Throwable $e) {
                        $entity->restoreSaveState($savedState);

                        throw $e;
                    }
                }
            );

            if (!$needsRetry) {
                return;
            }

            if ($pendingMissingAncestorId !== null) {
                $extraAncestorIds = array_values(array_unique(array_merge(
                    $extraAncestorIds,
                    [$pendingMissingAncestorId],
                    $this->collectProvisionalAncestorIds($entityType, $pendingMissingAncestorId),
                )));
            }
        }

        throw new Conflict("Concurrent category reparent conflict.");
    }

    /**
     * Returns true if reference parent, an ancestor, or a subtree descendant changed concurrently
     * before lock acquisition and caller should retry with updated provisional IDs.
     *
     * @param string[] $provisionalAncestors
     * @param string[] $provisionalDescendants
     * @param string[] $extraAncestorIds
     * @param string[] $extraDescendantIds
     * @throws Conflict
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
        bool $hasPathEntity,
        bool $isNestedTx,
        ?string $provisionalParentId,
        array $provisionalAncestors,
        array $provisionalDescendants,
        bool &$hasOverrideParentId,
        ?string &$overrideParentId,
        array &$extraAncestorIds,
        array &$extraDescendantIds,
        ?string &$pendingMissingAncestorId,
    ): bool {
        $entityId = $entity->getId();
        $repository = $this->entityManager->getRDBRepository($entityType);

        if ($params->type === MoveParams::TYPE_INTO) {
            if ($referenceId === $entityId) {
                $selfLockBuilder = $repository
                    ->where([Attribute::ID => $entityId])
                    ->order(Attribute::ID)
                    ->forUpdate();

                $ownAttrs = $this->getOwnStorableAttributeList($entityType);

                if ($ownAttrs !== []) {
                    $selfLockBuilder->select($ownAttrs);
                }

                $lockedEntity = $selfLockBuilder->findOne();

                if (!$lockedEntity instanceof CategoryTree) {
                    throw new NotFound("Category record not found.");
                }

                if (!$this->acl->checkEntityEdit($lockedEntity)) {
                    throw new Forbidden("No edit access to category.");
                }

                throw new Forbidden("Cannot move. Circle reference.");
            }

            $lockIds = [$entityId];

            if ($referenceId !== null) {
                $lockIds[] = $referenceId;
            }

            foreach ($provisionalAncestors as $ancestorId) {
                $lockIds[] = $ancestorId;
            }

            foreach ($extraAncestorIds as $ancestorId) {
                $lockIds[] = $ancestorId;
            }

            $lockIds = array_values(array_unique($lockIds));
            sort($lockIds, SORT_STRING);

            $requestedLockIdSet = [];

            foreach ($lockIds as $lockId) {
                $requestedLockIdSet["\0" . $lockId] = true;
            }

            $where = $hasOrder
                ? [
                    'OR' => [
                        [Attribute::ID => $lockIds],
                        $this->buildParentWhere($referenceId),
                    ],
                ]
                : [Attribute::ID => $lockIds];

            $intoLockBuilder = $repository
                ->where($where)
                ->order(Attribute::ID)
                ->forUpdate();

            $ownAttrs = $this->getOwnStorableAttributeList($entityType);

            if ($ownAttrs !== []) {
                $intoLockBuilder->select($ownAttrs);
            }

            $lockedCollection = $intoLockBuilder->find();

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

                if (!$this->acl->checkEntityEdit($reference)) {
                    throw new Forbidden("No edit access to target category.");
                }

                $missingAncestorId = $this->verifyLockedAncestorChain(
                    $entityId,
                    $referenceId,
                    $lockedById,
                    $requestedLockIdSet,
                );

                if ($missingAncestorId !== null) {
                    if ($isNestedTx) {
                        throw new Conflict("Concurrent category reparent conflict.");
                    }

                    $pendingMissingAncestorId = $missingAncestorId;

                    return true;
                }
            }

            $currentParentId = $this->normalizeParentId($lockedEntity->get(self::ATTR_PARENT_ID));
            $targetParentId = $reference?->getId();
            $preLockedReparent = false;

            if ($targetParentId !== $currentParentId) {
                $this->assertParentFieldEditAllowed($entityType);

                if ($hasPathEntity) {
                    $pathLockIds = array_values(array_unique(array_merge(
                        [$entityId],
                        $targetParentId !== null ? [$targetParentId] : [],
                        $provisionalDescendants,
                        $extraDescendantIds,
                    )));

                    $missingDescendants = $this->lockPathEntries($entityType, $pathLockIds, $entityId);

                    if ($missingDescendants !== []) {
                        if ($isNestedTx) {
                            throw new Conflict("Concurrent category reparent conflict.");
                        }

                        $extraDescendantIds = array_values(array_unique(array_merge(
                            $extraDescendantIds,
                            $missingDescendants,
                        )));

                        return true;
                    }

                    $preLockedReparent = true;
                }
            }

            $this->processInto(
                $reference,
                $lockedEntity,
                $entity,
                $entityType,
                $hasOrder,
                $preLockedReparent,
                $lockedById,
            );

            return false;
        }

        if ($referenceId === null) {
            throw new Error("No reference.");
        }

        if ($referenceId === $entityId) {
            $noopLockBuilder = $repository
                ->where([Attribute::ID => $entityId])
                ->order(Attribute::ID)
                ->forUpdate();

            $ownAttrs = $this->getOwnStorableAttributeList($entityType);

            if ($ownAttrs !== []) {
                $noopLockBuilder->select($ownAttrs);
            }

            $lockedEntity = $noopLockBuilder->findOne();

            if (!$lockedEntity instanceof CategoryTree) {
                throw new NotFound("Category record not found.");
            }

            if (!$this->acl->checkEntityEdit($lockedEntity)) {
                throw new Forbidden("No edit access to category.");
            }

            return false;
        }

        $lockIds = [$entityId, $referenceId];

        if ($provisionalParentId !== null) {
            $lockIds[] = $provisionalParentId;
        }

        foreach ($provisionalAncestors as $ancestorId) {
            $lockIds[] = $ancestorId;
        }

        foreach ($extraAncestorIds as $ancestorId) {
            $lockIds[] = $ancestorId;
        }

        $lockIds = array_values(array_unique($lockIds));
        sort($lockIds, SORT_STRING);

        $requestedLockIdSet = [];

        foreach ($lockIds as $lockId) {
            $requestedLockIdSet["\0" . $lockId] = true;
        }

        $parentWhere = $this->buildParentWhere($provisionalParentId);

        $siblingLockBuilder = $repository
            ->where([
                'OR' => [
                    [Attribute::ID => $lockIds],
                    $parentWhere,
                ],
            ])
            ->order(Attribute::ID)
            ->forUpdate();

        $ownAttrs = $this->getOwnStorableAttributeList($entityType);

        if ($ownAttrs !== []) {
            $siblingLockBuilder->select($ownAttrs);
        }

        $lockedCollection = $siblingLockBuilder->find();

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
            if ($isNestedTx) {
                throw new Conflict("Concurrent category reparent conflict.");
            }

            // Reference was moved to a different parent before we acquired locks; carry forward
            // the live FOR UPDATE parentId so top-level retries lock the updated target parent.
            $hasOverrideParentId = true;
            $overrideParentId = $targetParentId;
            $extraAncestorIds = [];

            return true;
        }

        $currentParentId = $this->normalizeParentId($lockedEntity->get(self::ATTR_PARENT_ID));
        $preLockedReparent = false;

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

                $missingAncestorId = $this->verifyLockedAncestorChain(
                    $entityId,
                    $targetParentId,
                    $lockedById,
                    $requestedLockIdSet,
                );

                if ($missingAncestorId !== null) {
                    if ($isNestedTx) {
                        throw new Conflict("Concurrent category reparent conflict.");
                    }

                    $hasOverrideParentId = true;
                    $overrideParentId = $targetParentId;
                    $pendingMissingAncestorId = $missingAncestorId;

                    return true;
                }
            }

            if ($hasPathEntity) {
                $pathLockIds = array_values(array_unique(array_merge(
                    [$entityId],
                    $targetParentId !== null ? [$targetParentId] : [],
                    $provisionalDescendants,
                    $extraDescendantIds,
                )));

                $missingDescendants = $this->lockPathEntries($entityType, $pathLockIds, $entityId);

                if ($missingDescendants !== []) {
                    if ($isNestedTx) {
                        throw new Conflict("Concurrent category reparent conflict.");
                    }

                    $hasOverrideParentId = true;
                    $overrideParentId = $targetParentId;
                    $extraDescendantIds = array_values(array_unique(array_merge(
                        $extraDescendantIds,
                        $missingDescendants,
                    )));

                    return true;
                }

                $preLockedReparent = true;
            }
        }

        $this->processReorder(
            $reference,
            $lockedEntity,
            $entity,
            $siblings,
            $targetParentId,
            $params->type === MoveParams::TYPE_BEFORE,
            $preLockedReparent,
        );

        return false;
    }

    /**
     * @param array<string, Entity> $lockedById
     * @throws Forbidden
     */
    private function processInto(
        ?Entity $reference,
        CategoryTree $lockedEntity,
        CategoryTree $originalEntity,
        string $entityType,
        bool $hasOrder,
        bool $preLockedReparent = false,
        array $lockedById = [],
    ): void {
        $currentParentId = $this->normalizeParentId($lockedEntity->get(self::ATTR_PARENT_ID));
        $targetParentId = $reference?->getId();

        if ($targetParentId !== $currentParentId) {
            $this->assertParentFieldEditAllowed($entityType);
        }

        $attributes = [
            self::ATTR_PARENT_ID => $targetParentId,
        ];

        if ($hasOrder) {
            // Compute max(order) + 1 from already FOR UPDATE-locked target siblings to avoid
            // CategoryTree::setOrderToEnd() running a non-locking snapshot read (stale T0 in nested tx).
            $entityId = $lockedEntity->getId();
            $maxOrder = null;

            foreach ($lockedById as $lockedItem) {
                if (
                    $lockedItem->getId() === $entityId ||
                    $this->normalizeParentId($lockedItem->get(self::ATTR_PARENT_ID)) !== $targetParentId
                ) {
                    continue;
                }

                $itemOrder = $lockedItem->get(self::ATTR_ORDER);

                if ($itemOrder === null) {
                    continue;
                }

                $intOrder = (int) $itemOrder;

                if ($maxOrder === null || $intOrder > $maxOrder) {
                    $maxOrder = $intOrder;
                }
            }

            $attributes[self::ATTR_ORDER] = $maxOrder !== null ? ($maxOrder + 1) : 1;
        }

        $lockedEntity->setMultiple($attributes);
        $saveOptions = $preLockedReparent
            ? [CategoryTreeRepository::OPTION_PRE_LOCKED_REPARENT => true]
            : [];
        $this->entityManager->saveEntity($lockedEntity, $saveOptions);

        $newParentId = $lockedEntity->get(self::ATTR_PARENT_ID);
        $originalEntity->set(self::ATTR_PARENT_ID, $newParentId);
        $originalEntity->setFetched(self::ATTR_PARENT_ID, $newParentId);

        if ($hasOrder) {
            $newOrder = $lockedEntity->get(self::ATTR_ORDER);
            $originalEntity->set(self::ATTR_ORDER, $newOrder);
            $originalEntity->setFetched(self::ATTR_ORDER, $newOrder);
        }
    }

    /**
     * Return own-table storable DB attributes so FOR UPDATE queries never emit LEFT JOINs
     * (prevents MariaDB join lock amplification and out-of-order self-join parent locks).
     *
     * @return list<string>
     */
    private function getOwnStorableAttributeList(string $entityType): array
    {
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        if ($entityDefs === null) {
            return [];
        }

        $attrs = [];

        foreach ($entityDefs->getAttributeNameList() as $attrName) {
            $attrDefs = $entityDefs->tryGetAttribute($attrName);

            if ($attrDefs === null) {
                continue;
            }

            if (
                $attrDefs->isNotStorable() ||
                $attrDefs->getType() === AttributeType::FOREIGN ||
                $attrDefs->getParam('select') !== null
            ) {
                continue;
            }

            $source = $attrDefs->getParam('source');

            if ($source !== null && $source !== 'db') {
                continue;
            }

            $attrs[] = $attrName;
        }

        return $attrs;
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
        bool $preLockedReparent = false,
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

        $saveOptions = $preLockedReparent
            ? [CategoryTreeRepository::OPTION_PRE_LOCKED_REPARENT => true]
            : [];
        $this->entityManager->saveEntity($lockedEntity, $saveOptions);

        usort($siblingUpdates, static fn (array $a, array $b): int => strcmp($a[0]->getId(), $b[0]->getId()));

        foreach ($siblingUpdates as [$sibling, $newOrder]) {
            $sibling->set(self::ATTR_ORDER, $newOrder);

            if ($targetParentId === null && $sibling->get(self::ATTR_PARENT_ID) === '') {
                $sibling->set(self::ATTR_PARENT_ID, null);
            }

            $this->entityManager->saveEntity($sibling, [SaveOption::SKIP_ALL => true]);
        }

        $newParentId = $lockedEntity->get(self::ATTR_PARENT_ID);
        $newOrder = $lockedEntity->get(self::ATTR_ORDER);
        $originalEntity->set(self::ATTR_PARENT_ID, $newParentId);
        $originalEntity->setFetched(self::ATTR_PARENT_ID, $newParentId);
        $originalEntity->set(self::ATTR_ORDER, $newOrder);
        $originalEntity->setFetched(self::ATTR_ORDER, $newOrder);
    }

    private function normalizeParentId(mixed $rawParentId): ?string
    {
        return (is_string($rawParentId) && $rawParentId !== '') ? $rawParentId : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildParentWhere(?string $parentId): array
    {
        return $parentId === null
            ? [
                'OR' => [
                    [self::ATTR_PARENT_ID => null],
                    [self::ATTR_PARENT_ID => ''],
                ],
            ]
            : [self::ATTR_PARENT_ID => $parentId];
    }

    /**
     * Walk provisional parent chain via non-locking reads so all candidate ancestor IDs
     * are locked in the single deterministic ORDER BY id FOR UPDATE query.
     *
     * @return string[]
     */
    private function collectProvisionalAncestorIds(string $entityType, ?string $startId): array
    {
        if ($startId === null || $startId === '') {
            return [];
        }

        $ids = [];
        $visited = [];
        $currentId = $startId;
        $depth = 0;

        while ($currentId !== null && $depth < self::MAX_ANCESTOR_DEPTH) {
            if (isset($visited["\0" . $currentId])) {
                break;
            }

            $visited["\0" . $currentId] = true;
            $ids[] = $currentId;

            $node = $this->entityManager->getEntityById($entityType, $currentId);

            if (!$node) {
                break;
            }

            $currentId = $this->normalizeParentId($node->get(self::ATTR_PARENT_ID));
            $depth++;
        }

        return $ids;
    }

    private function hasPathEntity(string $entityType): bool
    {
        return $this->entityManager->getDefs()->hasEntity($entityType . 'Path');
    }

    /**
     * Collect provisional descendant IDs from *_path OUTSIDE TransactionManager::run()
     * so InnoDB REPEATABLE READ never pins a stale snapshot T0 before FOR UPDATE locks.
     *
     * @return string[]
     */
    private function collectProvisionalDescendantIds(string $entityType, string $entityId): array
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($entityType . 'Path')
            ->select([self::PATH_ATTR_DESCENDOR_ID])
            ->where([self::PATH_ATTR_ASCENDOR_ID => $entityId])
            ->build();

        $rows = $this->entityManager
            ->getQueryExecutor()
            ->execute($query)
            ->fetchAll(PDO::FETCH_ASSOC);

        $ids = [];
        $seen = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $descId = $row[self::PATH_ATTR_DESCENDOR_ID] ?? null;

            if (is_string($descId) && $descId !== '' && !isset($seen["\0" . $descId])) {
                $seen["\0" . $descId] = true;
                $ids[] = $descId;
            }
        }

        return $ids;
    }

    /**
     * Acquire ascending ORDER BY id FOR UPDATE locks on all *_path rows touching $idList.
     * Returns any newly discovered descendant IDs of $subtreeRootId not yet covered by $idList.
     *
     * @param string[] $idList
     * @return string[]
     */
    private function lockPathEntries(string $entityType, array $idList, string $subtreeRootId): array
    {
        $idList = array_values(array_unique($idList));

        if ($idList === []) {
            return [];
        }

        sort($idList, SORT_STRING);

        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($entityType . 'Path')
            ->select([Attribute::ID, self::PATH_ATTR_ASCENDOR_ID, self::PATH_ATTR_DESCENDOR_ID])
            ->where([
                'OR' => [
                    self::PATH_ATTR_ASCENDOR_ID => $idList,
                    self::PATH_ATTR_DESCENDOR_ID => $idList,
                ],
            ])
            ->order(Attribute::ID)
            ->forUpdate()
            ->build();

        $rows = $this->entityManager
            ->getQueryExecutor()
            ->execute($query)
            ->fetchAll(PDO::FETCH_ASSOC);

        $coveredSet = [];

        foreach ($idList as $id) {
            $coveredSet["\0" . $id] = true;
        }

        $missingDescendants = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            if (($row[self::PATH_ATTR_ASCENDOR_ID] ?? null) !== $subtreeRootId) {
                continue;
            }

            $descId = $row[self::PATH_ATTR_DESCENDOR_ID] ?? null;

            if (is_string($descId) && $descId !== '' && !isset($coveredSet["\0" . $descId])) {
                $coveredSet["\0" . $descId] = true;
                $missingDescendants[] = $descId;
            }
        }

        sort($missingDescendants, SORT_STRING);

        return $missingDescendants;
    }

    /**
     * Verify the ancestor chain strictly in-memory against rows locked by the unified FOR UPDATE query.
     * Returns the first unlocked ancestor ID if a concurrent reparent moved an ancestor outside
     * $requestedLockIdSet, or null when the entire chain is verified cycle-free.
     *
     * @param array<string, Entity> $lockedById
     * @param array<string, true> $requestedLockIdSet
     * @throws Forbidden
     */
    private function verifyLockedAncestorChain(
        string $entityId,
        string $targetParentId,
        array $lockedById,
        array $requestedLockIdSet,
    ): ?string {
        $visited = ["\0" . $entityId => true];
        $currentId = $targetParentId;
        $depth = 0;

        while ($currentId !== null) {
            if ($depth >= self::MAX_ANCESTOR_DEPTH || isset($visited["\0" . $currentId])) {
                throw new Forbidden("Cannot move. Circle reference.");
            }

            $visited["\0" . $currentId] = true;

            $node = $lockedById["\0" . $currentId] ?? null;

            if ($node === null) {
                if (!isset($requestedLockIdSet["\0" . $currentId])) {
                    return $currentId;
                }

                return null;
            }

            $currentId = $this->normalizeParentId($node->get(self::ATTR_PARENT_ID));
            $depth++;
        }

        return null;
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
     * Explicit entityAcl.<Scope>.{fields,attributes}.order restrictions are always enforced even on built-ins.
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

        $isAdmin = $this->acl->checkAdmin();

        $restrictionTypes = [
            GlobalRestriction::TYPE_FORBIDDEN,
        ];

        if (!in_array($entityType, self::BUILTIN_READ_ONLY_ORDER_ENTITIES, true)) {
            $restrictionTypes[] = GlobalRestriction::TYPE_READ_ONLY;
        }

        if (!$isAdmin) {
            $restrictionTypes[] = GlobalRestriction::TYPE_ONLY_ADMIN;
            $restrictionTypes[] = GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY;
        }

        if (
            in_array(self::ATTR_ORDER, $this->acl->getScopeRestrictedFieldList($entityType, $restrictionTypes), true) ||
            in_array(self::ATTR_ORDER, $this->acl->getScopeRestrictedAttributeList($entityType, $restrictionTypes), true)
        ) {
            throw new Forbidden("No edit access to 'order' field.");
        }

        if ($this->metadata !== null) {
            foreach (['fields', 'attributes'] as $section) {
                $aclRule = $this->metadata->get(['entityAcl', $entityType, $section, self::ATTR_ORDER]);

                if (!is_array($aclRule)) {
                    continue;
                }

                if (
                    !empty($aclRule[GlobalRestriction::TYPE_READ_ONLY]) ||
                    !empty($aclRule[GlobalRestriction::TYPE_FORBIDDEN]) ||
                    (!$isAdmin && !empty($aclRule[GlobalRestriction::TYPE_ONLY_ADMIN])) ||
                    (!$isAdmin && !empty($aclRule[GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY]))
                ) {
                    throw new Forbidden("No edit access to 'order' field.");
                }
            }
        }

        $mapData = $this->acl->getMapData();
        $fieldTable = $mapData->fieldTable ?? null;
        $scopeTable = is_object($fieldTable) ? ($fieldTable->$entityType ?? null) : null;
        $fieldRule = is_object($scopeTable) ? ($scopeTable->order ?? null) : null;

        if (is_object($fieldRule) && ($fieldRule->edit ?? null) === Table::LEVEL_NO) {
            throw new Forbidden("No edit access to 'order' field.");
        }
    }
}
