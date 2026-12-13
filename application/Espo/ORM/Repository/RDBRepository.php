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

namespace Espo\ORM\Repository;

use Closure;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Query\Part\Lock\LockWait;
use Espo\ORM\Repository\Option\SaveContext;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\EntityFactory;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Relation\RDBRelations;
use Espo\ORM\Relation\Relations;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\Deprecation\RDBRepositoryDeprecationTrait;
use Espo\ORM\Repository\Option\SaveOption;
use Espo\ORM\SthCollection;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\Mapper\RDBMapper;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Part\Join;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use ReflectionMethod;
use RuntimeException;
use Throwable;
use WeakReference;

/**
 * A relation database repository.
 *
 * @template TEntity of Entity
 * @implements Repository<TEntity>
 */
class RDBRepository implements Repository
{
    /** @phpstan-use RDBRepositoryDeprecationTrait<TEntity> */
    use RDBRepositoryDeprecationTrait;

    protected HookMediator $hookMediator;
    protected RDBTransactionManager $transactionManager;

    /**
     * To save and remove in a DB transaction.
     *
     * @since 10.0.0
     */
    protected bool $transactionalSave = false;

    /** @var array<class-string, class-string> */
    private static array $afterSaveDeclaringClassCache = [];

    /** @var array<class-string, bool> */
    private static array $hookMediatorAfterSaveCache = [];

    /** @var array<class-string, class-string> */
    private static array $afterRemoveDeclaringClassCache = [];

    /** @var array<class-string, class-string> */
    private static array $lateAfterRemoveDeclaringClassCache = [];

    /** @var array<class-string, bool> */
    private static array $hookMediatorAfterRemoveCache = [];

    public function __construct(
        protected string $entityType,
        protected EntityManager $entityManager,
        protected EntityFactory $entityFactory,
        ?HookMediator $hookMediator = null,
        private ?RelationsMap $relationsMap = null,
    ) {
        $this->hookMediator = $hookMediator ?? (new EmptyHookMediator());
        $this->transactionManager = new RDBTransactionManager($entityManager->getTransactionManager());
    }

    public function getEntityType(): string
    {
        return $this->entityType;
    }

    /**
     * Get a new entity.
     *
     * @return TEntity
     */
    public function getNew(): Entity
    {
        $entity = $this->entityFactory->create($this->entityType);

        if ($entity instanceof BaseEntity) {
            $entity->populateDefaults();
        }

        /** @var TEntity */
        return $entity;
    }

    /**
     * Fetch an entity by ID.
     *
     * @return ?TEntity
     */
    public function getById(string $id): ?Entity
    {
        $selectQuery = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($this->entityType)
            ->where([Attribute::ID => $id])
            ->build();

        /** @var ?TEntity $entity */
        $entity = $this->getMapper()->selectOne($selectQuery);

        return $entity;
    }

    protected function processCheckEntity(Entity $entity): void
    {
        if ($entity->getEntityType() !== $this->entityType) {
            throw new RuntimeException("An entity type doesn't match the repository.");
        }
    }

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    public function save(Entity $entity, array $options = []): void
    {
        $this->processCheckEntity($entity);

        if (!isset($options[SaveContext::NAME])) {
            $options[SaveContext::NAME] = new SaveContext();
        }

        if (
            $this->transactionalSave ||
            $this->collectStagedBelongsToHasOneTargets($entity) !== [] ||
            $this->collectStagedHasOneTargets($entity) !== []
        ) {
            $this->entityManager->getTransactionManager()->run(function () use ($entity, $options) {
                $this->saveInternal($entity, $options);
            });
        } else {
            $this->saveInternal($entity, $options);
        }
    }

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    private function saveInternal(Entity $entity, array $options = []): void
    {
        $this->processCheckEntity($entity);

        $context = $options[SaveContext::NAME] ?? null;
        $saveContext = $context instanceof SaveContext ? $context : null;

        $rollbackCallback = $this->createEntityRollbackCallback($entity, $saveContext);
        $transactionManager = $this->entityManager->getTransactionManager();

        if ($transactionManager->isStarted() && $rollbackCallback !== null) {
            $transactionManager->addAfterRollbackCallback($rollbackCallback);
        }

        if ($saveContext !== null) {
            $saveContext->setIsNew($entity->isNew());
        }

        $wasBeingSaved = $entity instanceof BaseEntity && $entity->isBeingSaved();

        if ($entity instanceof BaseEntity) {
            $entity->setAsBeingSaved();
        }

        $dbWriteCompleted = false;

        try {
            $this->prepareSave($entity, $options);

            if (empty($options['skipBeforeSave']) && empty($options[SaveOption::SKIP_ALL])) {
                $this->beforeSave($entity, $options);
            }

            $isSaved = false;

            if ($entity instanceof BaseEntity) {
                $isSaved = $entity->isSaved();
            }

            $isExistingRow = !$entity->isNew() || $isSaved;
            $belongsToHasOneTargets = $this->collectStagedBelongsToHasOneTargets($entity);
            $hasOneTargets = $this->collectStagedHasOneTargets($entity);

            $writeAndRelate = function (bool $setDbWriteFlagInside) use (
                $entity,
                $options,
                $isExistingRow,
                $belongsToHasOneTargets,
                $hasOneTargets,
                $transactionManager,
                &$dbWriteCompleted
            ): void {
                if (($belongsToHasOneTargets !== [] || $hasOneTargets !== []) && $transactionManager->isStarted()) {
                    $this->preLockOneToOneParentAndSelfTargets(
                        $entity,
                        $belongsToHasOneTargets,
                        $hasOneTargets,
                        $isExistingRow,
                    );
                }

                /** @var array<string, mixed> $deferredFkValues */
                $deferredFkValues = [];
                /** @var string[] $writtenFkAttributes */
                $writtenFkAttributes = [];
                $entityDefs = $belongsToHasOneTargets !== []
                    ? $this->entityManager->getDefs()->tryGetEntity($this->entityType)
                    : null;
                $stagedRelations = $belongsToHasOneTargets !== []
                    ? $this->relationsMap?->get($entity)
                    : null;
                $savedRelationsSetData = $stagedRelations instanceof RDBRelations
                    ? $stagedRelations->captureSetData()
                    : null;

                if (!$isExistingRow) {
                    foreach ($belongsToHasOneTargets as $target) {
                        $idAttr = $target['idAttribute'];

                        if (!$entity->has($idAttr) || $entity->get($idAttr) === null) {
                            continue;
                        }

                        $attrDefs = $entityDefs?->tryGetAttribute($idAttr);

                        if ($attrDefs !== null && $attrDefs->getParam('notNull') === true) {
                            continue;
                        }

                        $deferredFkValues[$idAttr] = $entity->get($idAttr);
                        $entity->clear($idAttr);
                    }

                    if ($stagedRelations instanceof RDBRelations && $savedRelationsSetData !== null) {
                        $stagedRelations->restoreSetData($savedRelationsSetData);
                    }

                    $writtenFkAttributes = $this->collectWrittenStagedBelongsToFkAttributes($entity, false);

                    try {
                        $this->getMapper()->insert($entity);
                    } finally {
                        foreach ($deferredFkValues as $idAttr => $stagedVal) {
                            $entity->set($idAttr, $stagedVal);
                        }

                        if ($stagedRelations instanceof RDBRelations && $savedRelationsSetData !== null) {
                            $stagedRelations->restoreSetData($savedRelationsSetData);
                        }
                    }
                } else {
                    if (
                        $entity instanceof BaseEntity &&
                        $entity->isPartiallyLoaded() &&
                        $this->shouldEnsureFullyLoadedBeforeUpdate($entity, $options)
                    ) {
                        $entity->ensureFullyLoaded();
                    }

                    foreach ($belongsToHasOneTargets as $target) {
                        $idAttr = $target['idAttribute'];

                        if (!$entity->has($idAttr) || !$entity->isAttributeChanged($idAttr)) {
                            continue;
                        }

                        $deferredFkValues[$idAttr] = $entity->get($idAttr);

                        if ($entity->hasFetched($idAttr)) {
                            $entity->set($idAttr, $entity->getFetched($idAttr));
                        } else {
                            $entity->clear($idAttr);
                        }
                    }

                    if ($stagedRelations instanceof RDBRelations && $savedRelationsSetData !== null) {
                        $stagedRelations->restoreSetData($savedRelationsSetData);
                    }

                    $writtenFkAttributes = $this->collectWrittenStagedBelongsToFkAttributes($entity, true);

                    try {
                        $this->getMapper()->update($entity);
                    } finally {
                        foreach ($deferredFkValues as $idAttr => $stagedVal) {
                            $entity->set($idAttr, $stagedVal);
                        }

                        if ($stagedRelations instanceof RDBRelations && $savedRelationsSetData !== null) {
                            $stagedRelations->restoreSetData($savedRelationsSetData);
                        }
                    }
                }

                if ($setDbWriteFlagInside) {
                    $dbWriteCompleted = true;
                }

                if ($entity instanceof BaseEntity) {
                    $entity->setAsSaved();
                }

                if ($hasOneTargets !== [] && $transactionManager->isStarted()) {
                    $this->preLockNonSelfHasOneChildTargets($entity, $hasOneTargets);
                }

                $this->saveSetRelations($entity, $writtenFkAttributes, $isExistingRow, true);
            };

            if (($belongsToHasOneTargets !== [] || $hasOneTargets !== []) && !$transactionManager->isStarted()) {
                $transactionManager->run(function () use ($entity, $transactionManager, $writeAndRelate): void {
                    if ($entity instanceof BaseEntity) {
                        $preWriteSnapshot = $entity->captureSaveState();
                        $entityRef = WeakReference::create($entity);
                        $preWriteRel = $this->relationsMap?->get($entity);
                        $preWriteRelRef = $preWriteRel instanceof RDBRelations ? WeakReference::create($preWriteRel) : null;
                        $preWriteSetData = $preWriteRel instanceof RDBRelations ? $preWriteRel->captureSetData() : null;

                        $transactionManager->addAfterRollbackCallback(
                            static function () use ($entityRef, $preWriteSnapshot, $preWriteRelRef, $preWriteSetData): void {
                                $ent = $entityRef->get();

                                if ($ent instanceof BaseEntity) {
                                    $ent->restoreSaveState($preWriteSnapshot);
                                }

                                $rel = $preWriteRelRef?->get();

                                if ($rel instanceof RDBRelations && $preWriteSetData !== null) {
                                    $rel->restoreSetData($preWriteSetData);
                                }
                            }
                        );
                    }

                    $writeAndRelate(false);
                });

                $dbWriteCompleted = true;
            } else {
                $writeAndRelate(true);
            }

            if (
                empty($options['skipAfterSave']) &&
                empty($options[SaveOption::SKIP_ALL])
            ) {
                $this->afterSave($entity, $options);
            }

            if ($entity->isNew()) {
                if (empty($options[SaveOption::KEEP_NEW])) {
                    $entity->setAsNotNew();

                    $entity->updateFetchedValues();
                }
            } else if (empty($options[SaveOption::KEEP_DIRTY])) {
                $entity->updateFetchedValues();
            }

            if (empty($options[SaveOption::KEEP_RELATIONS])) {
                $this->relationsMap?->get($entity)?->resetAll();
            }
        } catch (Throwable $e) {
            if (!$dbWriteCompleted && $rollbackCallback !== null) {
                $rollbackCallback();
            }

            throw $e;
        } finally {
            if ($entity instanceof BaseEntity && !$wasBeingSaved) {
                $entity->setAsNotBeingSaved();
            }
        }

        $this->dispatchLateAfterSave($entity, $options);
    }

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    protected function prepareSave(Entity $entity, array $options = []): void
    {}

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    protected function lateAfterSave(Entity $entity, array $options): void
    {}

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    private function dispatchLateAfterSave(Entity $entity, array $options): void
    {
        $transactionManager = $this->entityManager->getTransactionManager();

        if ($transactionManager->isStarted()) {
            $transactionManager->addAfterCommitCallback(
                function () use ($entity, $options): void {
                    $this->lateAfterSave($entity, $options);
                }
            );

            return;
        }

        $this->lateAfterSave($entity, $options);
    }

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    private function dispatchLateAfterRemove(Entity $entity, array $options): void
    {
        $transactionManager = $this->entityManager->getTransactionManager();

        if ($transactionManager->isStarted()) {
            $transactionManager->addAfterCommitCallback(
                function () use ($entity, $options): void {
                    $this->lateAfterRemove($entity, $options);
                }
            );

            return;
        }

        $this->lateAfterRemove($entity, $options);
    }

    /**
     * @return ?Closure(): void
     */
    private function createEntityRollbackCallback(
        Entity $entity,
        ?SaveContext $context = null
    ): ?Closure {
        $entityRef = $entity instanceof BaseEntity ? WeakReference::create($entity) : null;
        $entityState = $entity instanceof BaseEntity ? $entity->captureSaveState() : null;
        $relations = $this->relationsMap?->get($entity);
        $relationsRef = $relations instanceof RDBRelations ? WeakReference::create($relations) : null;
        $relationsSetData = $relations instanceof RDBRelations ? $relations->captureSetData() : null;
        $contextRef = $context instanceof SaveContext ? WeakReference::create($context) : null;
        $contextState = $context instanceof SaveContext ? $context->captureState() : null;

        if ($entityRef === null && $relationsRef === null && $contextRef === null) {
            return null;
        }

        // Keep this callback idempotent (no one-shot guard): catch() may restore S0 immediately
        // on a pre-write failure while TransactionManager::rollback() later drains callbacks in
        // LIFO order — re-running this outer callback last guarantees clean S0 wins over any
        // inner callback registered after prepareSave()/beforeSave()/beforeRemove().
        return static function () use (
            $entityRef,
            $entityState,
            $relationsRef,
            $relationsSetData,
            $contextRef,
            $contextState,
        ): void {
            $restoredEntity = $entityRef?->get();

            if ($restoredEntity !== null && $entityState !== null) {
                $restoredEntity->restoreSaveState($entityState);
            }

            $restoredRelations = $relationsRef?->get();

            if ($restoredRelations !== null && $relationsSetData !== null) {
                $restoredRelations->restoreSetData($relationsSetData);
            }

            $restoredContext = $contextRef?->get();

            if ($restoredContext !== null && $contextState !== null) {
                $restoredContext->restoreState($contextState);
            }
        };
    }

    private function registerEntityRollbackSnapshot(
        Entity $entity,
        ?SaveContext $context = null
    ): void {
        $transactionManager = $this->entityManager->getTransactionManager();

        if (!$transactionManager->isStarted()) {
            return;
        }

        $rollbackCallback = $this->createEntityRollbackCallback($entity, $context);

        if ($rollbackCallback !== null) {
            $transactionManager->addAfterRollbackCallback($rollbackCallback);
        }
    }

    /**
     * Restore a record flagged as deleted.
     */
    public function restoreDeleted(string $id): void
    {
        $mapper = $this->getMapper();

        if (!$mapper instanceof BaseMapper) {
            throw new RuntimeException("Not supported 'restoreDeleted'.");
        }

        $mapper->restoreDeleted($this->entityType, $id);
    }

    /**
     * Get an access point for a specific relation of a record.
     *
     * @param TEntity $entity
     * @return RDBRelation<Entity>
     */
    public function getRelation(Entity $entity, string $relationName): RDBRelation
    {
        return new RDBRelation(
            $this->entityManager,
            $entity,
            $relationName,
            $this->hookMediator,
            $this->relationsMap
        );
    }

    /**
     * Remove a record (mark as deleted).
     */
    public function remove(Entity $entity, array $options = []): void
    {
        if ($this->transactionalSave) {
            $this->entityManager->getTransactionManager()->run(function () use ($entity, $options) {
                $this->removeInternal($entity, $options);
            });
        } else {
            $this->removeInternal($entity, $options);
        }
    }

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    protected function lateAfterRemove(Entity $entity, array $options): void
    {}

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    private function removeInternal(Entity $entity, array $options = []): void
    {
        $this->processCheckEntity($entity);

        $rollbackCallback = $this->createEntityRollbackCallback($entity);
        $transactionManager = $this->entityManager->getTransactionManager();

        if ($transactionManager->isStarted() && $rollbackCallback !== null) {
            $transactionManager->addAfterRollbackCallback($rollbackCallback);
        }

        $dbDeleteCompleted = false;

        try {
            $this->beforeRemove($entity, $options);

            if ($entity instanceof BaseEntity && $entity->isPartiallyLoaded()) {
                $this->ensureLoadedBeforeRemove($entity, $options);
            }

            $this->getMapper()->delete($entity);

            $dbDeleteCompleted = true;

            $this->cascadeRemoveRelated($entity, $options);
            $this->afterRemove($entity, $options);
        } catch (Throwable $e) {
            if (!$dbDeleteCompleted && $rollbackCallback !== null) {
                $rollbackCallback();
            }

            throw $e;
        }

        $this->dispatchLateAfterRemove($entity, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function shouldEnsureFullyLoadedBeforeUpdate(BaseEntity $entity, array $options): bool
    {
        if (!empty($options[SaveOption::KEEP_DIRTY])) {
            return true;
        }

        if ($this->hasStagedBelongsToWithUnfetchedState($entity)) {
            return true;
        }

        if (!$this->hasAfterSaveObservers($options)) {
            return false;
        }

        return $this->hasUnfetchedWrittenStorableAttribute($entity);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function hasAfterSaveObservers(array $options): bool
    {
        if (!empty($options['skipAfterSave']) || !empty($options[SaveOption::SKIP_ALL])) {
            return false;
        }

        return $this->getAfterSaveDeclaringClass() !== self::class || $this->hasHookMediatorAfterSave();
    }

    /**
     * @return class-string
     */
    protected function getAfterSaveDeclaringClass(): string
    {
        $class = static::class;

        if (!isset(self::$afterSaveDeclaringClassCache[$class])) {
            self::$afterSaveDeclaringClassCache[$class] = (new ReflectionMethod($this, 'afterSave'))
                ->getDeclaringClass()
                ->getName();
        }

        return self::$afterSaveDeclaringClassCache[$class];
    }

    protected function hasHookMediatorAfterSave(): bool
    {
        $class = $this->hookMediator::class;

        if (!isset(self::$hookMediatorAfterSaveCache[$class])) {
            self::$hookMediatorAfterSaveCache[$class] = (new ReflectionMethod($this->hookMediator, 'afterSave'))
                ->getDeclaringClass()
                ->getName() !== EmptyHookMediator::class;
        }

        return self::$hookMediatorAfterSaveCache[$class];
    }

    private function hasUnfetchedWrittenStorableAttribute(BaseEntity $entity): bool
    {
        foreach ($entity->getAttributeList() as $attribute) {
            if ($attribute === Attribute::ID) {
                continue;
            }

            if (!$this->isOwnStorableAttribute($entity, $attribute, includeAutoincrement: false, includeCustomSelect: true)) {
                continue;
            }

            if ($entity->hasLoadedAttribute($attribute) && !$entity->hasLoadedFetchedAttribute($attribute)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function hasAfterRemoveObservers(array $options): bool
    {
        return $this->getAfterRemoveDeclaringClass() !== self::class ||
            $this->getLateAfterRemoveDeclaringClass() !== self::class ||
            $this->hasHookMediatorAfterRemove();
    }

    /**
     * @return class-string
     */
    protected function getAfterRemoveDeclaringClass(): string
    {
        $class = static::class;

        if (!isset(self::$afterRemoveDeclaringClassCache[$class])) {
            self::$afterRemoveDeclaringClassCache[$class] = (new ReflectionMethod($this, 'afterRemove'))
                ->getDeclaringClass()
                ->getName();
        }

        return self::$afterRemoveDeclaringClassCache[$class];
    }

    /**
     * @return class-string
     */
    protected function getLateAfterRemoveDeclaringClass(): string
    {
        $class = static::class;

        if (!isset(self::$lateAfterRemoveDeclaringClassCache[$class])) {
            self::$lateAfterRemoveDeclaringClassCache[$class] = (new ReflectionMethod($this, 'lateAfterRemove'))
                ->getDeclaringClass()
                ->getName();
        }

        return self::$lateAfterRemoveDeclaringClassCache[$class];
    }

    protected function hasHookMediatorAfterRemove(): bool
    {
        $class = $this->hookMediator::class;

        if (!isset(self::$hookMediatorAfterRemoveCache[$class])) {
            self::$hookMediatorAfterRemoveCache[$class] = (new ReflectionMethod($this->hookMediator, 'afterRemove'))
                ->getDeclaringClass()
                ->getName() !== EmptyHookMediator::class;
        }

        return self::$hookMediatorAfterRemoveCache[$class];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function ensureLoadedBeforeRemove(BaseEntity $entity, array $options): void
    {
        if (
            !$this->hasAfterRemoveObservers($options) &&
            !$this->hasHardDeleteCascadeWithUnfetchedKey($entity)
        ) {
            return;
        }

        if (
            !$this->hasEntityBoolDeletedAttribute($entity) ||
            $this->hasUnfetchedOwnStorableAttribute($entity)
        ) {
            $entity->ensureFullyLoaded();
        }
    }

    private function hasHardDeleteCascadeWithUnfetchedKey(BaseEntity $entity): bool
    {
        if ($this->hasEntityBoolDeletedAttribute($entity)) {
            return false;
        }

        $defs = $this->entityManager->getDefs();
        $entityDefs = $defs->tryGetEntity($this->entityType);

        if (!$entityDefs) {
            return false;
        }

        foreach ($entityDefs->getRelationList() as $relation) {
            if (!$relation->getParam(RelationParam::CASCADE_REMOVAL)) {
                continue;
            }

            $foreignEntityType = $relation->tryGetForeignEntityType();
            $foreign = $relation->tryGetForeignRelationName();

            if (!$foreignEntityType || !$foreign) {
                continue;
            }

            $foreignType = $defs
                ->tryGetEntity($foreignEntityType)
                ?->tryGetRelation($foreign)
                ?->getType();

            if (!$foreignType || !Util::isRelationshipEligibleForCascadeRemoval($relation->getType(), $foreignType)) {
                continue;
            }

            $keyParam = $relation->getParam(RelationParam::KEY);
            $defaultKey = $relation->getType() === RelationType::BELONGS_TO ?
                $relation->getName() . 'Id' :
                Attribute::ID;
            $fkAttr = is_string($keyParam) && $keyParam !== '' ? $keyParam : $defaultKey;

            if ($entity->hasAttribute($fkAttr) && !$entity->hasLoadedFetchedAttribute($fkAttr)) {
                return true;
            }
        }

        return false;
    }

    private function hasUnfetchedOwnStorableAttribute(BaseEntity $entity): bool
    {
        foreach ($entity->getAttributeList() as $attribute) {
            if (!$this->isOwnStorableAttribute($entity, $attribute, includeAutoincrement: true, includeCustomSelect: false)) {
                continue;
            }

            if (!$entity->hasLoadedFetchedAttribute($attribute)) {
                return true;
            }
        }

        return false;
    }

    private function isOwnStorableAttribute(
        BaseEntity $entity,
        string $attribute,
        bool $includeAutoincrement = true,
        bool $includeCustomSelect = false,
    ): bool {
        if (
            $entity->getAttributeParam($attribute, AttributeParam::NOT_STORABLE) ||
            $entity->getAttributeType($attribute) === Entity::FOREIGN
        ) {
            return false;
        }

        if (!$includeAutoincrement && $entity->getAttributeParam($attribute, AttributeParam::AUTOINCREMENT)) {
            return false;
        }

        if (!$includeCustomSelect && $entity->getAttributeParam($attribute, 'select') !== null) {
            return false;
        }

        $source = $entity->getAttributeParam($attribute, 'source');

        if (is_string($source) && $source !== '' && $source !== 'db') {
            return false;
        }

        return true;
    }

    private function hasEntityBoolDeletedAttribute(BaseEntity $entity): bool
    {
        return $entity->hasAttribute(Attribute::DELETED) &&
            $entity->getAttributeType(Attribute::DELETED) === AttributeType::BOOL;
    }

    private function hasStagedBelongsToWithUnfetchedState(BaseEntity $entity): bool
    {
        $stagedRelations = $this->relationsMap?->get($entity);

        if (!$stagedRelations instanceof RDBRelations) {
            return false;
        }

        foreach (array_keys($stagedRelations->captureSetData()) as $relation) {
            if ($entity->getRelationType($relation) !== RelationType::BELONGS_TO) {
                continue;
            }

            $keyParam = $entity->getRelationParam($relation, RelationParam::KEY);
            $idAttr = is_string($keyParam) && $keyParam !== '' ? $keyParam : $relation . 'Id';

            if ($entity->hasAttribute($idAttr) && !$entity->hasLoadedFetchedAttribute($idAttr)) {
                return true;
            }

            foreach ($entity->getAttributeList() as $attribute) {
                if (
                    $entity->getAttributeType($attribute) === Entity::FOREIGN &&
                    $entity->getAttributeParam($attribute, AttributeParam::RELATION) === $relation &&
                    !$entity->hasLoadedFetchedAttribute($attribute)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Find records.
     *
     * @return EntityCollection<TEntity>
     */
    public function find(): EntityCollection
    {
        return $this->createBuilder()->find();
    }

    /**
     * Find one record.
     */
    public function findOne(): ?Entity
    {
        $collection = $this->limit(0, 1)->find();

        foreach ($collection as $entity) {
            return $entity;
        }

        return null;
    }

    /**
     * Find records by an SQL query.
     *
     * @return SthCollection<TEntity>
     */
    public function findBySql(string $sql): SthCollection
    {
        $mapper = $this->getMapper();

        if (!$mapper instanceof BaseMapper) {
            throw new RuntimeException("Not supported 'findBySql'.");
        }

        /** @var SthCollection<TEntity> */
        return $mapper->selectBySql($this->entityType, $sql);
    }

    /**
     * Get a number of records.
     */
    public function count(): int
    {
        return $this->createBuilder()->count();
    }

    /**
     * Get a max value.
     *
     * @return int|float
     */
    public function max(string $attribute)
    {
        return $this->createBuilder()->max($attribute);
    }

    /**
     * Get a min value.
     *
     * @return int|float
     */
    public function min(string $attribute)
    {
        return $this->createBuilder()->min($attribute);
    }

    /**
     * Get a sum value.
     *
     * @return int|float
     */
    public function sum(string $attribute)
    {
        return $this->createBuilder()->sum($attribute);
    }

    /**
     * Clone an existing query for a further modification and usage by 'find' or 'count' methods.
     *
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     */
    public function clone(Select $query): RDBSelectBuilder
    {
        if ($this->entityType !== $query->getFrom()) {
            throw new RuntimeException("Can't clone a query of a different entity type.");
        }

        /** @var RDBSelectBuilder<TEntity, EntityCollection<TEntity>> $builder */
        $builder = new RDBSelectBuilder($this->entityManager, $this->entityType, $query);

        return $builder;
    }

    /**
     * Add JOIN.
     *
     * @param Join|string $target
     * A relation name or table. A relation name should be in camelCase, a table in CamelCase.
     * @param string|null $alias An alias.
     * @param WhereItem|array<scalar, mixed>|null $conditions Join conditions.
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     */
    public function join($target, ?string $alias = null, $conditions = null): RDBSelectBuilder
    {
        return $this->createBuilder()->join($target, $alias, $conditions);
    }

    /**
     * Add LEFT JOIN.
     *
     * @param Join|string $target
     * A relation name or table. A relation name should be in camelCase, a table in CamelCase.
     * @param string|null $alias An alias.
     * @param WhereItem|array<scalar, mixed>|null $conditions Join conditions.
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     */
    public function leftJoin($target, ?string $alias = null, $conditions = null): RDBSelectBuilder
    {
        return $this->createBuilder()->leftJoin($target, $alias, $conditions);
    }

    /**
     * Set DISTINCT parameter.
     *
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     */
    public function distinct(): RDBSelectBuilder
    {
        return $this->createBuilder()->distinct();
    }

    /**
     * Lock selected rows. To be used within a transaction.
     *
     * @param LockWait $wait Wait mode. As of v10.2.0.
     * @return RDBSelectBuilder<TEntity, SthCollection<TEntity>>
     */
    public function forUpdate(LockWait $wait = LockWait::Wait): RDBSelectBuilder
    {
        return $this->createBuilder()->forUpdate($wait);
    }

    /**
     * Lock selected rows in share mode. To be used within a transaction.
     *
     * @param LockWait $wait Wait mode. As of v10.2.0.
     * @return RDBSelectBuilder<TEntity, SthCollection<TEntity>>
     *
     * @since 10.2.0
     */
    public function forShare(LockWait $wait = LockWait::Wait): RDBSelectBuilder
    {
        return $this->createBuilder()->forShare($wait);
    }

    /**
     * Set to return STH collection. Recommended fetching large number of records.
     *
     * @return RDBSelectBuilder<TEntity, SthCollection<TEntity>>
     */
    public function sth(): RDBSelectBuilder
    {
        return $this->createBuilder()->sth();
    }

    /**
     * Add a WHERE clause.
     *
     * Usage options:
     * * `where(WhereItem $clause)`
     * * `where(array $clause)`
     * * `where(string $key, string $value)`
     *
     * @param WhereItem|array<scalar, mixed>|string $clause A key or where clause.
     * @param array<int, mixed>|scalar|null $value A value. Should be omitted if the first argument is not string.
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     */
    public function where($clause = [], $value = null): RDBSelectBuilder
    {
        return $this->createBuilder()->where($clause, $value);
    }

    /**
     * Add a HAVING clause.
     *
     * Usage options:
     * * `having(WhereItem $clause)`
     * * `having(array $clause)`
     * * `having(string $key, string $value)`
     *
     * @param WhereItem|array<scalar, mixed>|string $clause A key or where clause.
     * @param array<int, mixed>|scalar|null $value A value. Should be omitted if the first argument is not string.
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     */
    public function having($clause = [], $value = null): RDBSelectBuilder
    {
        return $this->createBuilder()->having($clause, $value);
    }

    /**
     * Apply ORDER. Passing an array will override previously set items.
     * Passing non-array will append an item,
     *
     * Usage options:
     * * `order(Order $expression)
     * * `order([$expr1, $expr2, ...])
     * * `order(string $expression, string $direction)
     *
     * @param Order|Order[]|Expression|string|array<int, string[]>|string[] $orderBy
     *   An attribute to order by or an array or order items.
     *   Passing an array will reset a previously set order.
     * @param (Order::ASC|Order::DESC)|bool|null $direction A direction.
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     */
    public function order($orderBy = Attribute::ID, $direction = null): RDBSelectBuilder
    {
        return $this->createBuilder()->order($orderBy, $direction);
    }

    /**
     * Apply OFFSET and LIMIT.
     *
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     */
    public function limit(?int $offset = null, ?int $limit = null): RDBSelectBuilder
    {
        return $this->createBuilder()->limit($offset, $limit);
    }

    /**
     * Specify SELECT. Columns and expressions to be selected. If not called, then
     * all entity attributes will be selected. Passing an array will reset
     * previously set items. Passing a SelectExpression|Expression|string will append the item.
     *
     * Usage options:
     * * `select(SelectExpression $expression)`
     * * `select([$expr1, $expr2, ...])`
     * * `select(string $expression, string $alias)`
     *
     * @param Selection|Selection[]|Expression|Expression[]|string[]|string|array<int, string[]|string> $select
     *   An array of expressions or one expression.
     * @param string|null $alias An alias. Actual if the first parameter is not an array.
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     */
    public function select($select = [], ?string $alias = null): RDBSelectBuilder
    {
        return $this->createBuilder()->select($select, $alias);
    }

    /**
     * Specify GROUP BY.
     * Passing an array will reset previously set items.
     * Passing a string|Expression will append an item.
     *
     * Usage options:
     * * `groupBy(Expression|string $expression)`
     * * `groupBy([$expr1, $expr2, ...])`
     *
     * @param Expression|Expression[]|string|string[] $groupBy
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     */
    public function group($groupBy): RDBSelectBuilder
    {
        return $this->createBuilder()->group($groupBy);
    }

    /**
     * Eager load related entities.
     *
     * @param string $relation A relation. Belongs-To and Has-One supported.
     * @param string[] $select Attributes to select.
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     *
     * @since 10.2.0
     */
    public function eager(string $relation, array $select): RDBSelectBuilder
    {
        return $this->createBuilder()->eager($relation, $select);
    }

    /**
     * Create a select builder.
     *
     * @return RDBSelectBuilder<TEntity, EntityCollection<TEntity>>
     *
     * @since 9.2.5
     */
    public function createBuilder(): RDBSelectBuilder
    {
        /** @var RDBSelectBuilder<TEntity, EntityCollection<TEntity>> $builder */
        $builder = new RDBSelectBuilder($this->entityManager, $this->entityType);

        return $builder;
    }

    /**
     * @deprecated Use hooks instead.
     * @todo Change signature in v11.0. Add void.
     *
     * @param array<string, mixed> $options
     * @return void
     */
    protected function beforeSave(Entity $entity, array $options = [])
    {
        $this->hookMediator->beforeSave($entity, $options);
    }

    /**
     * @deprecated Use hooks instead.
     * @todo Change signature in v11.0. Add void.
     *
     * @param array<string, mixed> $options
     * @return void
     */
    protected function afterSave(Entity $entity, array $options = [])
    {
        $this->hookMediator->afterSave($entity, $options);
    }

    /**
     * @deprecated Use hooks instead.
     * @todo Change signature in v11.0. Add void.
     *
     * @param array<string, mixed> $options
     * @return void
     */
    protected function beforeRemove(Entity $entity, array $options = [])
    {
        $this->hookMediator->beforeRemove($entity, $options);
    }

    /**
     * @deprecated Use hooks instead.
     * @todo Change signature in v11.0. Add void.
     *
     * @param array<string, mixed> $options
     * @return void
     */
    protected function afterRemove(Entity $entity, array $options = [])
    {
        $this->hookMediator->afterRemove($entity, $options);
    }

    protected function getMapper(): RDBMapper
    {
        $mapper = $this->entityManager->getMapper();

        if (!$mapper instanceof RDBMapper) {
            throw new RuntimeException("Mapper is not RDB.");
        }

        return $mapper;
    }

    /**
     * @deprecated As of v6.0. Use hooks instead.
     * @todo Remove in v11.0.
     * @phpstan-ignore-next-line
     */
    protected function beforeRelate(Entity $entity, $relationName, $foreign, $data = null, array $options = [])
    {}

    /**
     * @deprecated As of v6.0. Use hooks instead.
     * @todo Change signature in v11.0. Add void.
     * @phpstan-ignore-next-line
     */
    protected function afterRelate(Entity $entity, $relationName, $foreign, $data = null, array $options = [])
    {}

    /**
     * @deprecated As of v6.0. Use hooks instead.
     * @todo Remove in v11.0.
     * @phpstan-ignore-next-line
     */
    protected function beforeUnrelate(Entity $entity, $relationName, $foreign, array $options = [])
    {}

    /**
     * @deprecated As of v6.0. Use hooks instead.
     * @todo Change signature in v11.0. Add void.
     * @phpstan-ignore-next-line
     */
    protected function afterUnrelate(Entity $entity, $relationName, $foreign, array $options = [])
    {}

    /**
     * @deprecated As of v6.0. Use hooks instead.
     * @todo Remove in v11.0.
     * @phpstan-ignore-next-line
     */
    protected function beforeMassRelate(Entity $entity, $relationName, array $params = [], array $options = [])
    {}

    /**
     * @deprecated As of v6.0. Use hooks instead.
     * @todo Change signature in v11.0. Add void.
     * @phpstan-ignore-next-line
     */
    protected function afterMassRelate(Entity $entity, $relationName, array $params = [], array $options = [])
    {}

    /**
     * @param TEntity $entity
     * @param string[] $writtenFkAttributes
     */
    private function saveSetRelations(
        Entity $entity,
        array $writtenFkAttributes = [],
        bool $isExistingRow = true,
        bool $fromSaveInternal = false,
    ): void {
        if (!$this->relationsMap) {
            return;
        }

        $relations = $this->relationsMap->get($entity);

        if (!$relations) {
            return;
        }

        foreach ($entity->getRelationList() as $relation) {
            if (!$relations->isSet($relation)) {
                continue;
            }

            $this->saveSetRelation($entity, $relations, $relation, $writtenFkAttributes, $isExistingRow, $fromSaveInternal);
        }
    }

    /**
     * @param TEntity $entity
     * @param string[] $writtenFkAttributes
     */
    private function saveSetRelation(
        Entity $entity,
        Relations $relations,
        string $name,
        array $writtenFkAttributes = [],
        bool $isExistingRow = true,
        bool $fromSaveInternal = false,
    ): void {
        $related = $relations->getSet($name);

        $type = $entity->getRelationType($name);

        if ($type === RelationType::HAS_ONE) {
            $this->saveSetRelationHasOne($entity, $name, $related);
        } else if ($type === RelationType::BELONGS_TO) {
            $this->saveSetRelationBelongsTo($entity, $name, $related, $writtenFkAttributes, $isExistingRow, $fromSaveInternal);
        } else if ($type === RelationType::BELONGS_TO_PARENT) {
            $this->saveSetRelationBelongsToParent($entity, $name, $related);
        }
    }

    /**
     * @param TEntity $entity
     */
    private function saveSetRelationHasOne(Entity $entity, string $name, ?Entity $related): void
    {
        $idAttribute = $name . 'Id';

        $defs = $this->getRelationDefs($name);

        $foreignKey = $defs->getForeignKey();
        $foreignEntityType = $defs->getForeignEntityType();
        $foreign = $defs->tryGetForeignRelationName();

        $previousQuery = $this->entityManager
            ->getRDBRepository($foreignEntityType)
            ->where([$foreignKey => $entity->getId()]);

        if ($this->entityManager->getTransactionManager()->isStarted()) {
            $ownAttrs = $this->getOwnStorableAttributeList($foreignEntityType);

            if ($ownAttrs !== []) {
                $previousQuery->select($ownAttrs);
            }

            $previousQuery->order(Attribute::ID);
            $previousQuery->forUpdate();
        }

        $previous = $previousQuery->findOne();

        if (!$entity->isNew()) {
            $entity->setFetched($idAttribute, $previous?->getId());
        }

        if ($previous) {
            if (!$related) {
                $this->getRelation($entity, $name)->unrelate($previous);

                return;
            }

            if ($previous->getId() === $related->getId()) {
                return;
            }
        }

        if (!$related) {
            return;
        }

        $this->registerEntityRollbackSnapshot($related);

        if (!$this->getRelation($entity, $name)->relateWithResult($related)) {
            $entity->set($idAttribute, $previous?->getId());
            $entity->setFetched($idAttribute, $previous?->getId());
            $entity->clear($name . 'Name');
            $this->relationsMap?->get($entity)?->reset($name);

            return;
        }

        $related->set($foreignKey, $entity->getId());
        $related->setFetched($foreignKey, $entity->getId());

        if ($foreign !== null) {
            $related->clear($foreign . 'Name');
        }
    }

    /**
     * Collect FK attributes for ALL staged non-null BELONGS_TO relations (including non-HAS_ONE)
     * that mapper->insert()/update() will actually write to DB after any 1:1 deferral has been applied.
     *
     * @param TEntity $entity
     * @return string[]
     */
    private function collectWrittenStagedBelongsToFkAttributes(Entity $entity, bool $isExistingRow): array
    {
        if (!$this->relationsMap) {
            return [];
        }

        $relations = $this->relationsMap->get($entity);

        if (!$relations) {
            return [];
        }

        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($this->entityType);
        $written = [];

        foreach ($entity->getRelationList() as $relation) {
            if (!$relations->isSet($relation)) {
                continue;
            }

            if ($entity->getRelationType($relation) !== RelationType::BELONGS_TO) {
                continue;
            }

            if ($relations->getSet($relation) === null) {
                continue;
            }

            $defs = $this->getRelationDefs($relation);
            $idAttr = $defs->hasKey() ? $defs->getKey() : ($relation . 'Id');
            $attrDefs = $entityDefs?->tryGetAttribute($idAttr);

            if (
                $attrDefs === null ||
                $attrDefs->isNotStorable() ||
                $attrDefs->getType() === AttributeType::FOREIGN
            ) {
                continue;
            }

            if (!$isExistingRow) {
                if ($entity->has($idAttr) && $entity->get($idAttr) !== null) {
                    $written[] = $idAttr;
                }
            } elseif ($entity->has($idAttr) && $entity->isAttributeChanged($idAttr)) {
                $written[] = $idAttr;
            }
        }

        return $written;
    }

    /**
     * @param TEntity $entity
     * @return list<array{relation: string, idAttribute: string, foreignEntityType: string, targetId: string}>
     */
    private function collectStagedBelongsToHasOneTargets(Entity $entity): array
    {
        if (!$this->relationsMap) {
            return [];
        }

        $relations = $this->relationsMap->get($entity);

        if (!$relations) {
            return [];
        }

        $targets = [];

        foreach ($entity->getRelationList() as $relation) {
            if (!$relations->isSet($relation)) {
                continue;
            }

            if ($entity->getRelationType($relation) !== RelationType::BELONGS_TO) {
                continue;
            }

            $related = $relations->getSet($relation);

            if ($related === null || !$related->hasId()) {
                continue;
            }

            $defs = $this->getRelationDefs($relation);
            $foreignName = $defs->tryGetForeignRelationName();
            $foreignEntityType = $defs->tryGetForeignEntityType();

            if ($foreignName === null || $foreignEntityType === null) {
                continue;
            }

            $foreignType = $this->entityManager
                ->getDefs()
                ->tryGetEntity($foreignEntityType)
                ?->tryGetRelation($foreignName)
                ?->getType();

            if ($foreignType !== RelationType::HAS_ONE) {
                continue;
            }

            $idAttribute = $defs->hasKey() ? $defs->getKey() : ($relation . 'Id');

            $targets[] = [
                'relation' => $relation,
                'idAttribute' => $idAttribute,
                'foreignEntityType' => $foreignEntityType,
                'targetId' => $related->getId(),
            ];
        }

        return $targets;
    }

    private function hasBoolDeletedAttribute(string $targetEntityType): bool
    {
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($targetEntityType);

        if ($entityDefs === null || !$entityDefs->hasAttribute(Attribute::DELETED)) {
            return false;
        }

        return $entityDefs->getAttribute(Attribute::DELETED)->getType() === AttributeType::BOOL;
    }

    /**
     * Collect own storable DB column names (excluding FOREIGN, notStorable, custom-select, and non-'db' source)
     * so FOR UPDATE queries never emit LEFT JOINs (PostgreSQL error 0A000 / MariaDB join lock amplification).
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
     * @param TEntity $entity
     * @return list<array{relation: string, foreignEntityType: string, foreignKey: string, targetId: ?string}>
     */
    private function collectStagedHasOneTargets(Entity $entity): array
    {
        if (!$this->relationsMap) {
            return [];
        }

        $relations = $this->relationsMap->get($entity);

        if (!$relations) {
            return [];
        }

        $targets = [];

        foreach ($entity->getRelationList() as $relation) {
            if (!$relations->isSet($relation)) {
                continue;
            }

            if ($entity->getRelationType($relation) !== RelationType::HAS_ONE) {
                continue;
            }

            $related = $relations->getSet($relation);

            if ($related !== null && !$related->hasId()) {
                continue;
            }

            $defs = $this->getRelationDefs($relation);
            $foreignEntityType = $defs->tryGetForeignEntityType();
            $foreignKey = $defs->hasForeignKey() ? $defs->getForeignKey() : null;

            if ($foreignEntityType === null || $foreignKey === null) {
                continue;
            }

            $targets[] = [
                'relation' => $relation,
                'foreignEntityType' => $foreignEntityType,
                'foreignKey' => $foreignKey,
                'targetId' => $related?->getId(),
            ];
        }

        return $targets;
    }

    /**
     * Lock Tier 1 (non-self BELONGS_TO -> HAS_ONE parents) FIRST, then Tier 2 (all involved own-table rows:
     * existing entity, self-ref BELONGS_TO targets, self-ref HAS_ONE targets, and current self-ref owners/children)
     * in ONE ascending ORDER BY id FOR UPDATE query BEFORE mapper->insert()/update() so save() obeys the exact
     * global Parent -> Child ascending-ID lock order with zero AB-BA deadlocks.
     *
     * @param TEntity $entity
     * @param list<array{relation: string, idAttribute: string, foreignEntityType: string, targetId: string}> $belongsToHasOneTargets
     * @param list<array{relation: string, foreignEntityType: string, foreignKey: string, targetId: ?string}> $hasOneTargets
     */
    private function preLockOneToOneParentAndSelfTargets(
        Entity $entity,
        array $belongsToHasOneTargets,
        array $hasOneTargets,
        bool $isExistingRow,
    ): void {
        /** @var array<string, string[]> $nonSelfIdsByEntity */
        $nonSelfIdsByEntity = [];
        /** @var string[] $ownDirectIds */
        $ownDirectIds = [];
        /** @var array<string, string[]> $ownFkTargetsByAttr */
        $ownFkTargetsByAttr = [];

        if ($isExistingRow && $entity->hasId()) {
            $ownDirectIds[] = $entity->getId();
        }

        foreach ($belongsToHasOneTargets as $target) {
            $foreignEntityType = $target['foreignEntityType'];

            if ($foreignEntityType === $this->entityType) {
                $ownDirectIds[] = $target['targetId'];
            } else {
                $nonSelfIdsByEntity[$foreignEntityType][] = $target['targetId'];
            }

            $ownFkTargetsByAttr[$target['idAttribute']][] = $target['targetId'];
        }

        foreach ($hasOneTargets as $target) {
            if ($target['foreignEntityType'] !== $this->entityType) {
                continue;
            }

            if ($target['targetId'] !== null) {
                $ownDirectIds[] = $target['targetId'];
            }

            if ($isExistingRow && $entity->hasId()) {
                $ownFkTargetsByAttr[$target['foreignKey']][] = $entity->getId();
            }
        }

        // 1. Lock all non-self parent rows FIRST (sorted by entity type name, then ORDER BY id).
        ksort($nonSelfIdsByEntity);

        foreach ($nonSelfIdsByEntity as $targetEntityType => $idList) {
            $this->lockEntityIdsForUpdate($targetEntityType, $idList);
        }

        // 2. Lock all involved own-table rows in ONE ascending ORDER BY id FOR UPDATE query
        //    before any UPDATE/INSERT touches an own-table row.
        $ownOrClauses = [];

        $ownDirectIds = array_values(array_unique($ownDirectIds));
        sort($ownDirectIds, SORT_STRING);

        if ($ownDirectIds !== []) {
            $ownOrClauses[] = [Attribute::ID => $ownDirectIds];
        }

        ksort($ownFkTargetsByAttr);

        foreach ($ownFkTargetsByAttr as $fkAttr => $fkIds) {
            $fkIds = array_values(array_unique($fkIds));
            sort($fkIds, SORT_STRING);

            if ($fkIds !== []) {
                $ownOrClauses[] = [$fkAttr => $fkIds];
            }
        }

        if ($ownOrClauses === []) {
            return;
        }

        $where = count($ownOrClauses) === 1
            ? $ownOrClauses[0]
            : ['OR' => $ownOrClauses];

        if ($this->hasBoolDeletedAttribute($this->entityType)) {
            $where[Attribute::DELETED] = false;
        }

        $lockQuery = SelectBuilder::create()
            ->select([Attribute::ID])
            ->from($this->entityType)
            ->where($where)
            ->order(Attribute::ID)
            ->forUpdate()
            ->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($lockQuery);
        $sth->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Lock Tier 3 (non-self HAS_ONE child tables) AFTER own-table insert/update, ONE ascending
     * ORDER BY id FOR UPDATE query per child table covering BOTH staged target IDs and current
     * children pointing to $entity, preventing child-swap AB-BA deadlocks across concurrent HAS_ONE updates.
     *
     * @param TEntity $entity
     * @param list<array{relation: string, foreignEntityType: string, foreignKey: string, targetId: ?string}> $hasOneTargets
     */
    private function preLockNonSelfHasOneChildTargets(Entity $entity, array $hasOneTargets): void
    {
        if (!$entity->hasId()) {
            return;
        }

        $entityId = $entity->getId();
        /** @var array<string, array{directIds: string[], fkAttrs: string[]}> $byEntity */
        $byEntity = [];

        foreach ($hasOneTargets as $target) {
            $foreignEntityType = $target['foreignEntityType'];

            if ($foreignEntityType === $this->entityType) {
                continue;
            }

            if (!isset($byEntity[$foreignEntityType])) {
                $byEntity[$foreignEntityType] = ['directIds' => [], 'fkAttrs' => []];
            }

            if ($target['targetId'] !== null) {
                $byEntity[$foreignEntityType]['directIds'][] = $target['targetId'];
            }

            $byEntity[$foreignEntityType]['fkAttrs'][] = $target['foreignKey'];
        }

        ksort($byEntity);

        foreach ($byEntity as $childEntityType => $spec) {
            $orClauses = [];

            $directIds = array_values(array_unique($spec['directIds']));
            sort($directIds, SORT_STRING);

            if ($directIds !== []) {
                $orClauses[] = [Attribute::ID => $directIds];
            }

            $fkAttrs = array_values(array_unique($spec['fkAttrs']));
            sort($fkAttrs, SORT_STRING);

            foreach ($fkAttrs as $fkAttr) {
                $orClauses[] = [$fkAttr => [$entityId]];
            }

            if ($orClauses === []) {
                continue;
            }

            $where = count($orClauses) === 1
                ? $orClauses[0]
                : ['OR' => $orClauses];

            if ($this->hasBoolDeletedAttribute($childEntityType)) {
                $where[Attribute::DELETED] = false;
            }

            $lockQuery = SelectBuilder::create()
                ->select([Attribute::ID])
                ->from($childEntityType)
                ->where($where)
                ->order(Attribute::ID)
                ->forUpdate()
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($lockQuery);
            $sth->fetchAll(\PDO::FETCH_ASSOC);
        }
    }

    /**
     * @param string[] $idList
     */
    private function lockEntityIdsForUpdate(string $targetEntityType, array $idList): void
    {
        $idList = array_values(array_unique($idList));
        sort($idList, SORT_STRING);

        if ($idList === []) {
            return;
        }

        $where = [Attribute::ID => $idList];

        if ($this->hasBoolDeletedAttribute($targetEntityType)) {
            $where[Attribute::DELETED] = false;
        }

        $lockQuery = SelectBuilder::create()
            ->select([Attribute::ID])
            ->from($targetEntityType)
            ->where($where)
            ->order(Attribute::ID)
            ->forUpdate()
            ->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($lockQuery);
        $sth->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Safely revert a non-deferred BELONGS_TO -> HAS_ONE FK without violating 1:1 uniqueness:
     * locks previous parent FOR UPDATE first, then locks all relevant child rows in ascending
     * ORDER BY id FOR UPDATE order, verifying parent is alive and unowned before restoring,
     * otherwise clearing the FK to NULL.
     *
     * @param TEntity $entity
     */
    private function revertBelongsToHasOneFkSafely(
        Entity $entity,
        RelationDefs $defs,
        string $idAttribute,
        string $previousId,
        bool $isNotNull = false,
    ): ?string {
        $entityId = $entity->getId();
        $foreignEntityType = $defs->getForeignEntityType();
        $hasChildDeleted = $this->hasBoolDeletedAttribute($this->entityType);
        $hasParentDeleted = $this->hasBoolDeletedAttribute($foreignEntityType);

        $executeRevert = function () use (
            $entityId,
            $foreignEntityType,
            $idAttribute,
            $previousId,
            $hasChildDeleted,
            $hasParentDeleted,
            $isNotNull,
        ): ?string {
            $canRestorePrevious = false;

            if ($foreignEntityType === $this->entityType) {
                $selfIds = array_values(array_unique([$previousId, $entityId]));
                sort($selfIds, SORT_STRING);

                $where = [
                    'OR' => [
                        [Attribute::ID => $selfIds],
                        [$idAttribute => $previousId],
                    ],
                ];

                if ($hasChildDeleted) {
                    $where[Attribute::DELETED] = false;
                }

                $lockQuery = SelectBuilder::create()
                    ->select([Attribute::ID, $idAttribute])
                    ->from($this->entityType)
                    ->where($where)
                    ->order(Attribute::ID)
                    ->forUpdate()
                    ->build();

                $rows = $this->entityManager->getQueryExecutor()->execute($lockQuery)->fetchAll(\PDO::FETCH_ASSOC);
                $parentAlive = false;
                $claimedByOther = false;

                foreach ($rows as $row) {
                    $rowId = isset($row[Attribute::ID]) ? (string) $row[Attribute::ID] : null;
                    $rowFk = isset($row[$idAttribute]) ? (string) $row[$idAttribute] : null;

                    if ($rowId === $previousId) {
                        $parentAlive = true;
                    }

                    if ($rowId !== null && $rowId !== $entityId && $rowFk === $previousId) {
                        $claimedByOther = true;
                    }
                }

                $canRestorePrevious = $parentAlive && !$claimedByOther;
            } else {
                $parentWhere = [Attribute::ID => $previousId];

                if ($hasParentDeleted) {
                    $parentWhere[Attribute::DELETED] = false;
                }

                $parentLockQuery = SelectBuilder::create()
                    ->select([Attribute::ID])
                    ->from($foreignEntityType)
                    ->where($parentWhere)
                    ->forUpdate()
                    ->build();

                $parentRows = $this->entityManager
                    ->getQueryExecutor()
                    ->execute($parentLockQuery)
                    ->fetchAll(\PDO::FETCH_ASSOC);

                if ($parentRows !== []) {
                    $childWhere = [
                        'OR' => [
                            [Attribute::ID => $entityId],
                            [$idAttribute => $previousId],
                        ],
                    ];

                    if ($hasChildDeleted) {
                        $childWhere[Attribute::DELETED] = false;
                    }

                    $childLockQuery = SelectBuilder::create()
                        ->select([Attribute::ID, $idAttribute])
                        ->from($this->entityType)
                        ->where($childWhere)
                        ->order(Attribute::ID)
                        ->forUpdate()
                        ->build();

                    $childRows = $this->entityManager
                        ->getQueryExecutor()
                        ->execute($childLockQuery)
                        ->fetchAll(\PDO::FETCH_ASSOC);

                    $claimedByOther = false;

                    foreach ($childRows as $row) {
                        $rowId = isset($row[Attribute::ID]) ? (string) $row[Attribute::ID] : null;

                        if ($rowId !== null && $rowId !== $entityId) {
                            $claimedByOther = true;
                            break;
                        }
                    }

                    $canRestorePrevious = !$claimedByOther;
                }
            }

            $targetRevertId = $canRestorePrevious ? $previousId : null;

            if ($targetRevertId === null && $isNotNull) {
                throw new RuntimeException(
                    "Cannot revert non-nullable foreign key '$idAttribute' to NULL on '{$this->entityType}'."
                );
            }

            $revertWhere = [Attribute::ID => $entityId];

            if ($hasChildDeleted) {
                $revertWhere[Attribute::DELETED] = false;
            }

            $revertQuery = UpdateBuilder::create()
                ->in($this->entityType)
                ->set([$idAttribute => $targetRevertId])
                ->where($revertWhere)
                ->build();

            $this->entityManager->getQueryExecutor()->execute($revertQuery);

            return $targetRevertId;
        };

        $tm = $this->entityManager->getTransactionManager();

        if (!$tm->isStarted()) {
            $restored = null;
            $tm->run(static function () use ($executeRevert, &$restored): void {
                $restored = $executeRevert();
            });

            return $restored;
        }

        return $executeRevert();
    }

    /**
     * @param TEntity $entity
     * @param string[] $writtenFkAttributes
     */
    private function saveSetRelationBelongsTo(
        Entity $entity,
        string $name,
        ?Entity $related,
        array $writtenFkAttributes = [],
        bool $isExistingRow = true,
        bool $fromSaveInternal = false,
    ): void {
        $defs = $this->getRelationDefs($name);
        $idAttribute = $defs->hasKey() ? $defs->getKey() : ($name . 'Id');
        $setId = $entity->get($idAttribute);

        if (!$related) {
            if ($setId) {
                $this->registerEntityRollbackSnapshot($entity);
                $this->getRelation($entity, $name)->unrelateById($setId);
            }

            return;
        }

        $foreignType = $defs->tryGetForeignRelationName() ?
            $this->entityManager
                ->getDefs()
                ->getEntity($defs->getForeignEntityType())
                ->getRelation($defs->getForeignRelationName())
                ->getType() :
            null;

        if ($setId === $related->getId() && $foreignType !== RelationType::HAS_ONE) {
            return;
        }

        $hadFetchedFk = $entity->hasFetched($idAttribute);
        $previousId = $hadFetchedFk ? $entity->getFetched($idAttribute) : null;
        $hadFetchedName = $entity->hasFetched($name . 'Name');
        $previousName = $hadFetchedName ? $entity->getFetched($name . 'Name') : null;
        $didWriteFk = $fromSaveInternal
            ? in_array($idAttribute, $writtenFkAttributes, true)
            : ($setId !== $previousId);
        $isNotNull = $this->entityManager
            ->getDefs()
            ->tryGetEntity($this->entityType)
            ?->tryGetAttribute($idAttribute)
            ?->getParam('notNull') === true;

        $this->registerEntityRollbackSnapshot($entity);

        if (!$this->getRelation($entity, $name)->relateWithResult($related)) {
            $restoredId = $previousId;

            if ($didWriteFk && $entity->hasId()) {
                if (
                    $foreignType === RelationType::HAS_ONE &&
                    is_string($previousId) &&
                    $previousId !== ''
                ) {
                    $restoredId = $this->revertBelongsToHasOneFkSafely($entity, $defs, $idAttribute, $previousId, $isNotNull);
                } else {
                    if ($previousId === null && $isNotNull) {
                        throw new RuntimeException(
                            "Cannot revert non-nullable foreign key '$idAttribute' to NULL on '{$this->entityType}'."
                        );
                    }

                    $revertWhere = [Attribute::ID => $entity->getId()];

                    if ($entity->hasAttribute(Attribute::DELETED)) {
                        $revertWhere[Attribute::DELETED] = false;
                    }

                    $revertQuery = UpdateBuilder::create()
                        ->in($this->entityType)
                        ->set([$idAttribute => $previousId])
                        ->where($revertWhere)
                        ->build();

                    $this->entityManager->getQueryExecutor()->execute($revertQuery);
                }
            }

            if ($fromSaveInternal && !$didWriteFk && !$hadFetchedFk && $isExistingRow) {
                $entity->clear($idAttribute);
                $entity->clear($name . 'Name');
            } else {
                $entity->set($idAttribute, $restoredId);
                $entity->setFetched($idAttribute, $restoredId);

                if ($restoredId === $previousId && $hadFetchedName) {
                    $entity->set($name . 'Name', $previousName);
                    $entity->setFetched($name . 'Name', $previousName);
                } else {
                    $entity->clear($name . 'Name');
                }
            }

            $this->relationsMap?->get($entity)?->reset($name);
        }
    }

    private function getRelationDefs(string $relation): RelationDefs
    {
        return $this->entityManager
            ->getDefs()
            ->getEntity($this->entityType)
            ->getRelation($relation);
    }

    /**
     * @param TEntity $entity
     */
    private function saveSetRelationBelongsToParent(Entity $entity, string $name, ?Entity $related): void
    {
        $setId = $entity->get($name . 'Id');
        $setType = $entity->get($name . 'Type');

        if (!$related) {
            if (!$setType && !$setId) {
                return;
            }

            $entity->setMultiple([
                $name . 'Id' => null,
                $name . 'Type' => null,
                $name . 'Name' => null,
            ]);

            if (!$setType || !$setId) {
                return;
            }

            $previous = $this->entityManager->getEntityById($setType, $setId);

            if (!$previous) {
                return;
            }

            $this->getRelation($entity, $name)->unrelate($previous);

            return;
        }

        if ($setType === $related->getEntityType() && $setId === $related->getId()) {
            return;
        }

        $this->getRelation($entity, $name)->relate($related);
    }

    public function deleteFromDb(string $id, bool $onlyDeleted = false): void
    {
        $mapper = $this->getMapper();

        if (!$mapper instanceof BaseMapper) {
            throw new RuntimeException("Not supported 'deleteFromDb'.");
        }

        $mapper->deleteFromDb($this->entityType, $id, $onlyDeleted);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function cascadeRemoveRelated(Entity $entity, array $options): void
    {
        $relations = $this->entityManager
            ->getDefs()
            ->getEntity($this->entityType)
            ->getRelationList();

        foreach ($relations as $relation) {
            if (!$relation->getParam(RelationParam::CASCADE_REMOVAL)) {
                continue;
            }

            $this->cascadeRemoveRelation($entity, $relation, $options);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function cascadeRemoveRelation(Entity $entity, RelationDefs $relation, array $options): void
    {
        $foreignEntityType = $relation->tryGetForeignEntityType();
        $foreign = $relation->tryGetForeignRelationName();

        if (!$foreignEntityType || !$foreign) {
            return;
        }

        $foreignType = $this->entityManager
            ->getDefs()
            ->tryGetEntity($foreignEntityType)
            ?->tryGetRelation($foreign)
            ?->getType();

        if (!$foreignType) {
            return;
        }

        if (!Util::isRelationshipEligibleForCascadeRemoval($relation->getType(), $foreignType)) {
            return;
        }

        $link = $relation->getName();

        $collection = $this->entityManager
            ->getRelation($entity, $link)
            ->sth()
            ->find();

        /** @var list<Entity> $relatedList */
        $relatedList = [];

        foreach ($collection as $relatedEntity) {
            $relatedList[] = $relatedEntity;
        }

        unset($options[SaveContext::NAME]);

        foreach ($relatedList as $relatedEntity) {
            $this->entityManager->removeEntity($relatedEntity, $options);
        }
    }
}
