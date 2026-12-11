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

use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Utils\SystemUser;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Entity;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\RDBRepository;
use Espo\Core\ORM\EntityFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\HookMediator;
use Espo\Core\ApplicationState;
use Espo\Core\HookManager;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use stdClass;
use WeakMap;

/**
 * A database repository. Extending is not recommended. Use hooks, field saver framework instead.
 *
 * @template TEntity of Entity
 * @extends RDBRepository<TEntity>
 */
class Database extends RDBRepository
{
    /** @internal */
    public const string OPTION_GENERATED_ID = '_generatedId';

    private const string ATTR_ID = 'id';
    private const string ATTR_CREATED_BY_ID = Field::CREATED_BY . 'Id';
    private const string ATTR_MODIFIED_BY_ID =  Field::MODIFIED_BY . 'Id';
    private const string ATTR_MODIFIED_BY_NAME = Field::MODIFIED_BY . 'Name';
    private const string ATTR_CREATED_AT = Field::CREATED_AT;
    private const string ATTR_MODIFIED_AT = Field::MODIFIED_AT;

    /**
     * Disables hook processing.
     * @var bool
     */
    protected $hooksDisabled = false;

    /** @var ?array<string, mixed> */
    private $restoreData = null;
    /** @var Metadata */
    protected $metadata;
    /** @var HookManager */
    protected $hookManager;
    /** @var ApplicationState  */
    protected $applicationState;
    /** @var RecordIdGenerator */
    protected $recordIdGenerator;

    /** @var WeakMap<Entity, string> */
    private WeakMap $generatedIds;

    public function __construct(
        string $entityType,
        EntityManager $entityManager,
        EntityFactory $entityFactory,
        Metadata $metadata,
        HookManager $hookManager,
        ApplicationState $applicationState,
        RecordIdGenerator $recordIdGenerator,
        private SystemUser $systemUser,
        ?RelationsMap $relationsMap,
    ) {
        $this->metadata = $metadata;
        $this->hookManager = $hookManager;
        $this->applicationState = $applicationState;
        $this->recordIdGenerator = $recordIdGenerator;
        $this->generatedIds = new WeakMap();

        $this->hooksDisabled = $this->hooksDisabled || $metadata->get("entityDefs.$entityType.hooksDisabled");
        $this->transactionalSave = $this->transactionalSave ||
            $metadata->get("entityDefs.$entityType.transactionalSave");

        $hookMediator = null;

        if (!$this->hooksDisabled) {
            $hookMediator = new HookMediator($hookManager);
        }

        parent::__construct($entityType, $entityManager, $entityFactory, $hookMediator, $relationsMap);
    }

    /**
     * @deprecated Use `$this->metadata`.
     */
    protected function getMetadata() /** @phpstan-ignore-line */
    {
        return $this->metadata;
    }

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    public function save(Entity $entity, array $options = []): void
    {
        unset($options[self::OPTION_GENERATED_ID]);
        unset($this->generatedIds[$entity]);

        try {
            parent::save($entity, $options);
        } finally {
            unset($this->generatedIds[$entity]);
        }
    }

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    protected function prepareSave(Entity $entity, array $options = []): void
    {
        unset($this->generatedIds[$entity]);

        if (
            $entity->isNew() &&
            !$entity->has(self::ATTR_ID) &&
            !$this->getAttributeParam($entity, self::ATTR_ID, AttributeParam::AUTOINCREMENT)
        ) {
            $id = $this->recordIdGenerator->generate();

            $entity->set(self::ATTR_ID, $id);
            $this->generatedIds[$entity] = $id;
        }

        if (empty($options[SaveOption::SKIP_ALL])) {
            $this->processCreatedAndModifiedFieldsSave($entity, $options);
        }

        $this->restoreData = [];
    }

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    final protected function lateAfterSave(Entity $entity, array $options): void
    {
        if (!$this->hooksDisabled && empty($options[SaveOption::SKIP_HOOKS])) {
            $this->hookManager->process($this->entityType, 'lateAfterSave', $entity, $options);
        }
    }

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    final protected function lateAfterRemove(Entity $entity, array $options): void
    {
        if (!$this->hooksDisabled && empty($options[SaveOption::SKIP_HOOKS])) {
            $this->hookManager->process($this->entityType, 'lateAfterRemove', $entity, $options);
        }
    }

    /**
     * @deprecated Do not extend. Use hooks.
     *
     * @param TEntity $entity
     * @param array<string, mixed> $options
     * @return void
     *
     * @todo Add final in v11.0.
     */
    protected function beforeRemove(Entity $entity, array $options = [])
    {
        parent::beforeRemove($entity, $options);

        if (!$this->hooksDisabled && empty($options[SaveOption::SKIP_HOOKS])) {
            $this->hookManager->process($this->entityType, 'beforeRemove', $entity, $options);
        }

        $nowString = DateTimeUtil::getSystemNowString();

        if ($entity->hasAttribute(self::ATTR_MODIFIED_AT)) {
            $entity->set(self::ATTR_MODIFIED_AT, $nowString);
        }

        if ($entity->hasAttribute(self::ATTR_MODIFIED_BY_ID)) {
            $modifiedById = $options[SaveOption::MODIFIED_BY_ID] ?? null;

            if ($modifiedById === SystemUser::NAME) {
                // For bc.
                $modifiedById = $this->systemUser->getId();
            }

            if (!$modifiedById && $this->applicationState->hasUser()) {
                $modifiedById = $this->applicationState->getUser()->getId();
            }

            if ($modifiedById) {
                $entity->set(self::ATTR_MODIFIED_BY_ID, $modifiedById);
            }
        }
    }

    /**
     * @deprecated Do not extend. Use hooks.
     *
     * @param TEntity $entity
     * @param array<string, mixed> $options
     * @return void
     *
     * @todo Add final in v11.0.
     */
    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        if (!$this->hooksDisabled && empty($options[SaveOption::SKIP_HOOKS])) {
            $this->hookManager->process($this->entityType, 'afterRemove', $entity, $options);
        }
    }

    /**
     * @deprecated Do not extend.
     *
     * @param TEntity $entity
     * @param string $relationName
     * @param array<string, mixed> $params
     * @param array<string, mixed> $options
     * @return void
     *
     * @todo Add final in v11.0.
     */
    protected function afterMassRelate(Entity $entity, $relationName, array $params = [], array $options = [])
    {
        if ($this->hooksDisabled || !empty($options[SaveOption::SKIP_HOOKS])) {
            return;
        }

        $hookData = [
            'relationName' => $relationName,
            'relationParams' => $params,
        ];

        $this->hookManager->process(
            $this->entityType,
            'afterMassRelate',
            $entity,
            $options,
            $hookData
        );
    }

    /**
     * @deprecated Do not extend. Use hooks.
     *
     * @param TEntity $entity
     * @param string $relationName
     * @param Entity|string $foreign
     * @param stdClass|array<string, mixed>|null $data
     * @param array<string, mixed> $options
     * @return void
     */
    protected function afterRelate(Entity $entity, $relationName, $foreign, $data = null, array $options = [])
    {
        if ($this->hooksDisabled || !empty($options[SaveOption::SKIP_HOOKS])) {
            return;
        }

        if (is_string($foreign)) {
            $foreignId = $foreign;

            $foreignEntityType = $this->getRelationParam($entity, $relationName, RelationParam::ENTITY);

            if ($foreignEntityType) {
                $foreign = $this->entityManager->getNewEntity($foreignEntityType);

                $foreign->set(self::ATTR_ID, $foreignId);
                $foreign->setAsFetched();

                if ($foreign instanceof BaseEntity) {
                    $foreign->setAsPartiallyLoaded();
                }
            }
        }

        if ($foreign instanceof Entity) {
            if (is_object($data)) {
                $data = (array) $data;
            }

            $this->hookMediator->afterRelate($entity, $relationName, $foreign, $data, $options);
        }
    }

    /**
     * @deprecated Do not extend. Use hooks.
     *
     * @param TEntity $entity
     * @param string $relationName
     * @param Entity|string $foreign
     * @param array<string, mixed> $options
     * @return void
     */
    protected function afterUnrelate(Entity $entity, $relationName, $foreign, array $options = [])
    {
        if ($this->hooksDisabled || !empty($options[SaveOption::SKIP_HOOKS])) {
            return;
        }

        if (is_string($foreign)) {
            $foreignId = $foreign;

            $foreignEntityType = $this->getRelationParam($entity, $relationName, RelationParam::ENTITY);

            if ($foreignEntityType) {
                $foreign = $this->entityManager->getNewEntity($foreignEntityType);

                $foreign->set(self::ATTR_ID, $foreignId);
                $foreign->setAsFetched();

                if ($foreign instanceof BaseEntity) {
                    $foreign->setAsPartiallyLoaded();
                }
            }
        }

        if ($foreign instanceof Entity) {
            $this->hookMediator->afterUnrelate($entity, $relationName, $foreign, $options);
        }
    }

    /**
     * @deprecated Do not extend. Use hooks.
     *
     * @param TEntity $entity
     * @param array<string, mixed> $options
     * @return void
     */
    protected function beforeSave(Entity $entity, array $options = [])
    {
        parent::beforeSave($entity, $options);

        if (!$this->hooksDisabled && empty($options[SaveOption::SKIP_HOOKS])) {
            $this->hookManager->process($this->entityType, 'beforeSave', $entity, $options);
        }
    }

    /**
     * @deprecated Do not extend. Use hooks.
     *
     * @param TEntity $entity
     * @param array<string, mixed> $options
     * @return void
     */
    protected function afterSave(Entity $entity, array $options = [])
    {
        $generatedId = $this->generatedIds[$entity] ?? null;
        unset($this->generatedIds[$entity]);

        if (
            $generatedId !== null &&
            $entity->isNew() &&
            $entity->get(self::ATTR_ID) === $generatedId
        ) {
            $options[self::OPTION_GENERATED_ID] = $generatedId;
        }

        if (!empty($this->restoreData)) {
            $entity->setMultiple($this->restoreData);

            $this->restoreData = null;
        }

        parent::afterSave($entity, $options);

        if (!$this->hooksDisabled && empty($options[SaveOption::SKIP_HOOKS])) {
            $this->hookManager->process($this->entityType, 'afterSave', $entity, $options);
        }
    }

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    private function processCreatedAndModifiedFieldsSave(Entity $entity, array $options): void
    {
        if ($entity->isNew()) {
            $this->processCreatedAndModifiedFieldsSaveNew($entity, $options);

            return;
        }

        $nowString = DateTimeUtil::getSystemNowString();

        if (
            !empty($options[SaveOption::SILENT]) ||
            !empty($options[SaveOption::SKIP_MODIFIED_BY])
        ) {
            return;
        }

        $isChanged = false;
        $isPartiallyLoaded = $entity instanceof BaseEntity && $entity->isPartiallyLoaded();

        foreach ($entity->getAttributeList() as $attribute) {
            if ($isPartiallyLoaded) {
                if (!$entity->hasLoadedAttribute($attribute)) {
                    continue;
                }

                if (
                    $entity->getAttributeType($attribute) === Entity::FOREIGN &&
                    !$entity->hasLoadedFetchedAttribute($attribute)
                ) {
                    continue;
                }
            }

            if (
                ($isPartiallyLoaded && !$entity->hasLoadedFetchedAttribute($attribute)) ||
                $entity->isAttributeChanged($attribute)
            ) {
                $isChanged = true;

                break;
            }
        }

        if (!$isChanged && empty($options[SaveOption::MODIFIED_BY_ID])) {
            return;
        }

        if ($entity->hasAttribute(self::ATTR_MODIFIED_AT)) {
            $entity->set(self::ATTR_MODIFIED_AT, $nowString);
        }

        if ($entity->hasAttribute(self::ATTR_MODIFIED_BY_ID)) {
            $modifiedById = $options[SaveOption::MODIFIED_BY_ID] ?? null;

            if ($modifiedById === SystemUser::NAME) {
                // For bc.
                $modifiedById = $this->systemUser->getId();
            }

            if ($modifiedById) {
                $entity->set(self::ATTR_MODIFIED_BY_ID, $modifiedById);
            } else if ($this->applicationState->hasUser()) {
                $user = $this->applicationState->getUser();

                $entity->set(self::ATTR_MODIFIED_BY_ID, $user->getId());
                $entity->set(self::ATTR_MODIFIED_BY_NAME, $user->getName());
            }
        }
    }

    /**
     * @param TEntity $entity
     * @param array<string, mixed> $options
     */
    private function processCreatedAndModifiedFieldsSaveNew(Entity $entity, array $options): void
    {
        $nowString = DateTimeUtil::getSystemNowString();

        if (
            $entity->hasAttribute(self::ATTR_CREATED_AT) &&
            (empty($options[SaveOption::IMPORT]) || !$entity->has(self::ATTR_CREATED_AT))
        ) {
            $entity->set(self::ATTR_CREATED_AT, $nowString);
        }

        if ($entity->hasAttribute(self::ATTR_MODIFIED_AT)) {
            $entity->set(self::ATTR_MODIFIED_AT, $nowString);
        }

        if ($entity->hasAttribute(self::ATTR_CREATED_BY_ID)) {
            $createdById = $options[SaveOption::CREATED_BY_ID] ?? null;

            if ($createdById) {
                if ($createdById === SystemUser::NAME) {
                    // For bc.
                    $createdById = $this->systemUser->getId();
                }

                $entity->set(self::ATTR_CREATED_BY_ID, $createdById);
            } else if (
                empty($options[SaveOption::SKIP_CREATED_BY]) &&
                (empty($options[SaveOption::IMPORT]) || !$entity->has(self::ATTR_CREATED_BY_ID)) &&
                $this->applicationState->hasUser()
            ) {
                $entity->set(self::ATTR_CREATED_BY_ID, $this->applicationState->getUser()->getId());
            }
        }
    }

    /**
     * @pparam TEntity $entity
     * @return mixed
     * @noinspection PhpSameParameterValueInspection
     */
    private function getAttributeParam(Entity $entity, string $attribute, string $param)
    {
        if ($entity instanceof BaseEntity) {
            return $entity->getAttributeParam($attribute, $param);
        }

        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entity->getEntityType());

        if (!$entityDefs->hasAttribute($attribute)) {
            return null;
        }

        return $entityDefs->getAttribute($attribute)->getParam($param);
    }

    /**
     * @param TEntity $entity
     * @return mixed
     * @noinspection PhpSameParameterValueInspection
     */
    private function getRelationParam(Entity $entity, string $relation, string $param)
    {
        if ($entity instanceof BaseEntity) {
            return $entity->getRelationParam($relation, $param);
        }

        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entity->getEntityType());

        if (!$entityDefs->hasRelation($relation)) {
            return null;
        }

        return $entityDefs->getRelation($relation)->getParam($param);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function shouldEnsureFullyLoadedBeforeUpdate(BaseEntity $entity, array $options): bool
    {
        if (parent::shouldEnsureFullyLoadedBeforeUpdate($entity, $options)) {
            return true;
        }

        if (
            !$this->hooksDisabled &&
            empty($options['skipAfterSave']) &&
            empty($options[SaveOption::SKIP_ALL]) &&
            empty($options[SaveOption::SKIP_HOOKS]) &&
            empty($options[SaveOption::SILENT])
        ) {
            $isObjectScope = (bool) $this->metadata->get(['scopes', $this->entityType, 'object']);
            $needsAuditedForeign = empty($options[SaveOption::NO_STREAM]) &&
                empty($options[SaveOption::SKIP_AUDITED]);

            if (
                ($isObjectScope || $needsAuditedForeign) &&
                $this->hasChangedFkWithUnfetchedForeignAttribute($entity, onlyAudited: !$isObjectScope)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function hasAfterSaveObservers(array $options): bool
    {
        if (!empty($options['skipAfterSave']) || !empty($options[SaveOption::SKIP_ALL])) {
            return false;
        }

        if (!$this->hooksDisabled && empty($options[SaveOption::SKIP_HOOKS])) {
            return true;
        }

        return $this->getAfterSaveDeclaringClass() !== self::class || $this->hasHookMediatorAfterSave();
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function hasAfterRemoveObservers(array $options): bool
    {
        if (!$this->hooksDisabled && empty($options[SaveOption::SKIP_HOOKS])) {
            return true;
        }

        return $this->getAfterRemoveDeclaringClass() !== self::class || $this->hasHookMediatorAfterRemove();
    }

    private function hasChangedFkWithUnfetchedForeignAttribute(BaseEntity $entity, bool $onlyAudited): bool
    {
        foreach ($entity->getAttributeList() as $attribute) {
            if (
                $entity->getAttributeType($attribute) !== Entity::FOREIGN ||
                $entity->hasLoadedFetchedAttribute($attribute)
            ) {
                continue;
            }

            $relation = $entity->getAttributeParam($attribute, AttributeParam::RELATION);

            if (!is_string($relation) || $relation === '') {
                continue;
            }

            if ($entity->getRelationType($relation) !== Entity::BELONGS_TO) {
                continue;
            }

            if ($onlyAudited) {
                $isAudited =
                    (bool) $this->metadata->get(['entityDefs', $this->entityType, 'fields', $relation, 'audited']) ||
                    (bool) $this->metadata->get(['entityDefs', $this->entityType, 'fields', $attribute, 'audited']);

                if (!$isAudited) {
                    continue;
                }
            }

            $keyParam = $entity->getRelationParam($relation, RelationParam::KEY);
            $fkAttr = is_string($keyParam) && $keyParam !== '' ? $keyParam : $relation . 'Id';

            if (
                $entity->hasAttribute($fkAttr) &&
                $entity->hasLoadedAttribute($fkAttr) &&
                $entity->hasLoadedFetchedAttribute($fkAttr) &&
                $entity->isAttributeChanged($fkAttr)
            ) {
                return true;
            }
        }

        return false;
    }
}
