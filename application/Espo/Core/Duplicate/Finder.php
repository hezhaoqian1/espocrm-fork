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

namespace Espo\Core\Duplicate;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Di;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use RuntimeException;

class Finder implements Di\UserAware, Di\AclAware
{
    private const LIMIT = 5;
    private const int ACL_SCAN_BATCH_SIZE = 20;
    private const int ACL_SCAN_MAX_BATCHES = 10;

    /** @var array<string, ?WhereBuilder<Entity>> */
    private array $whereBuilderMap = [];

    private ?User $user = null;
    private ?Acl $acl = null;

    public function __construct(
        private EntityManager $entityManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private WhereBuilderFactory $whereBuilderFactory
    ) {}

    public function setUser(User $user): void
    {
        $this->user = $user;
        $this->whereBuilderMap = [];
    }

    public function setAcl(Acl $acl): void
    {
        $this->acl = $acl;
        $this->whereBuilderMap = [];
    }

    /**
     * Check whether an entity has a duplicate.
     */
    public function check(Entity $entity): bool
    {
        $where = $this->getWhere($entity);

        if (!$where) {
            return false;
        }

        return $this->checkByWhere($entity, $where);
    }

    /**
     * Find entity duplicates.
     *
     * @return ?Collection<Entity>
     */
    public function find(Entity $entity): ?Collection
    {
        $where = $this->getWhere($entity);

        if (!$where) {
            return null;
        }

        return $this->findByWhere($entity, $where);
    }

    /**
     * The method is public for backward compatibility.
     */
    public function checkByWhere(Entity $entity, WhereItem $where): bool
    {
        $entityType = $entity->getEntityType();

        if ($this->acl !== null && $this->hasForbiddenWhereAttribute($entityType, $where)) {
            return false;
        }

        if ($entity->hasId()) {
            $where = Cond::and(
                $where,
                Cond::notEqual(
                    Cond::column(Attribute::ID),
                    $entity->getId()
                )
            );
        }

        $baseQueryBuilder = $this->buildAccessControlledBaseQuery($entityType);

        if ($baseQueryBuilder === null) {
            return false;
        }

        return $this->findReadableMatches($entityType, $baseQueryBuilder, $where, 1) !== [];
    }

    /**
     * The method is public for backward compatibility.
     *
     * @return ?Collection<Entity>
     */
    public function findByWhere(Entity $entity, WhereItem $where): ?Collection
    {
        $entityType = $entity->getEntityType();

        if ($this->acl !== null && $this->hasForbiddenWhereAttribute($entityType, $where)) {
            return null;
        }

        if ($entity->hasId()) {
            $where = Cond::and(
                $where,
                Cond::notEqual(
                    Cond::column(Attribute::ID),
                    $entity->getId()
                )
            );
        }

        $baseQueryBuilder = $this->buildAccessControlledBaseQuery($entityType);

        if ($baseQueryBuilder === null) {
            return null;
        }

        $matches = $this->findReadableMatches($entityType, $baseQueryBuilder, $where, self::LIMIT);

        if ($matches === []) {
            return null;
        }

        return new EntityCollection($matches, $entityType);
    }

    private function buildAccessControlledBaseQuery(string $entityType): ?OrmSelectBuilder
    {
        try {
            $selectBuilder = $this->selectBuilderFactory
                ->create()
                ->from($entityType);

            if ($this->user !== null) {
                $selectBuilder->forUser($this->user);
            }

            return $selectBuilder
                ->withStrictAccessControl()
                ->buildQueryBuilder()
                ->select([Attribute::ID]);
        } catch (Forbidden) {
            return null;
        } catch (BadRequest $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @return list<Entity>
     */
    private function findReadableMatches(
        string $entityType,
        OrmSelectBuilder $baseQueryBuilder,
        WhereItem $where,
        int $targetCount,
    ): array {
        $repository = $this->entityManager->getRDBRepository($entityType);

        if ($this->acl === null) {
            $query = (clone $baseQueryBuilder)
                ->where($where)
                ->limit(0, $targetCount)
                ->build();

            /** @var list<string> $ids */
            $ids = [];

            foreach ($repository->clone($query)->find() as $candidate) {
                $ids[] = $candidate->getId();
            }

            if ($ids === []) {
                return [];
            }

            $hydrated = $repository
                ->clone((clone $baseQueryBuilder)->limit(0, count($ids))->build())
                ->select(['*'])
                ->where([Attribute::ID => $ids])
                ->find();

            /** @var list<Entity> $list */
            $list = [];

            foreach ($hydrated as $item) {
                $list[] = $item;
            }

            return $list;
        }

        /** @var list<Entity> $readable */
        $readable = [];
        $lastId = null;

        for ($batch = 0; $batch < self::ACL_SCAN_MAX_BATCHES; $batch++) {
            $batchBuilder = (clone $baseQueryBuilder)
                ->where($where)
                ->order(Attribute::ID)
                ->limit(0, self::ACL_SCAN_BATCH_SIZE);

            if ($lastId !== null) {
                $batchBuilder->where([Attribute::ID . '>' => $lastId]);
            }

            $candidateList = $repository->clone($batchBuilder->build())->find();

            /** @var list<string> $ids */
            $ids = [];

            foreach ($candidateList as $candidate) {
                $ids[] = $candidate->getId();
            }

            if ($ids === []) {
                break;
            }

            $lastId = $ids[count($ids) - 1];

            $hydrated = $repository
                ->clone((clone $baseQueryBuilder)->limit(0, count($ids))->build())
                ->select(['*'])
                ->where([Attribute::ID => $ids])
                ->find();

            foreach ($hydrated as $candidate) {
                if ($this->acl->tryCheck($candidate, Table::ACTION_READ)) {
                    $readable[] = $candidate;

                    if (count($readable) >= $targetCount) {
                        return $readable;
                    }
                }
            }

            if (count($ids) < self::ACL_SCAN_BATCH_SIZE) {
                break;
            }
        }

        return $readable;
    }

    private function hasForbiddenWhereAttribute(string $entityType, WhereItem $where): bool
    {
        if ($this->acl === null) {
            return false;
        }

        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList($entityType);
        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType);
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        return $this->rawWhereContainsForbidden($where, $entityType, $forbiddenAttrs, $forbiddenFields, $entityDefs);
    }

    /**
     * @param string[] $forbiddenAttrs
     * @param string[] $forbiddenFields
     */
    private function rawWhereContainsForbidden(
        mixed $node,
        string $entityType,
        array $forbiddenAttrs,
        array $forbiddenFields,
        ?\Espo\ORM\Defs\EntityDefs $entityDefs,
    ): bool {
        if ($node instanceof Expression) {
            return false;
        }

        if ($node instanceof WhereItem) {
            $node = $node->getRaw();
        }

        if (!is_array($node)) {
            return false;
        }

        foreach ($node as $key => $value) {
            if (is_string($key)) {
                $attr = $this->extractWhereKeyAttribute($key);

                if ($attr !== null && $this->isWhereAttributeForbidden($attr, $entityType, $forbiddenAttrs, $forbiddenFields, $entityDefs)) {
                    return true;
                }
            }

            if (is_array($value) || $value instanceof WhereItem) {
                if ($this->rawWhereContainsForbidden($value, $entityType, $forbiddenAttrs, $forbiddenFields, $entityDefs)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function extractWhereKeyAttribute(string $key): ?string
    {
        $trimmed = trim($key);
        $upper = strtoupper($trimmed);

        if ($trimmed === '' || in_array($upper, ['OR', 'AND', 'NOT', 'EXISTS'], true)) {
            return null;
        }

        $stripped = preg_replace('/(?:!=|>=|<=|!\*|[=><*:])$/', '', $trimmed);

        if (!is_string($stripped) || $stripped === '' || $stripped === Attribute::ID) {
            return null;
        }

        return $stripped;
    }

    /**
     * @param string[] $forbiddenAttrs
     * @param string[] $forbiddenFields
     */
    private function isWhereAttributeForbidden(
        string $attr,
        string $entityType,
        array $forbiddenAttrs,
        array $forbiddenFields,
        ?\Espo\ORM\Defs\EntityDefs $entityDefs,
    ): bool {
        assert($this->acl !== null);

        if (str_contains($attr, '.')) {
            [$relation] = explode('.', $attr, 2);

            if ($relation === 'emailAddresses') {
                return in_array('emailAddress', $forbiddenFields, true) ||
                    in_array('emailAddress', $forbiddenAttrs, true) ||
                    !$this->acl->checkField($entityType, 'emailAddress', Table::ACTION_READ);
            }

            if ($relation === 'phoneNumbers') {
                return in_array('phoneNumber', $forbiddenFields, true) ||
                    in_array('phoneNumber', $forbiddenAttrs, true) ||
                    !$this->acl->checkField($entityType, 'phoneNumber', Table::ACTION_READ);
            }

            return in_array($relation, $forbiddenFields, true) ||
                in_array($relation . 'Id', $forbiddenAttrs, true);
        }

        if (in_array($attr, $forbiddenAttrs, true) || in_array($attr, $forbiddenFields, true)) {
            return true;
        }

        if ($entityDefs !== null && $entityDefs->hasField($attr) && !$this->acl->checkField($entityType, $attr, Table::ACTION_READ)) {
            return true;
        }

        return false;
    }

    private function getWhere(Entity $entity): ?WhereItem
    {
        $entityType = $entity->getEntityType();

        if (!array_key_exists($entityType, $this->whereBuilderMap)) {
            $this->whereBuilderMap[$entityType] = $this->loadWhereBuilder($entityType);
        }

        $builder = $this->whereBuilderMap[$entityType];

        return $builder?->build($entity);
    }

    /**
     * @return ?WhereBuilder<Entity>
     */
    private function loadWhereBuilder(string $entityType): ?WhereBuilder
    {
        if (!$this->whereBuilderFactory->has($entityType)) {
            return null;
        }

        if ($this->user !== null || $this->acl !== null) {
            $bindingBuilder = BindingContainerBuilder::create();

            if ($this->user !== null) {
                $bindingBuilder->bindInstance(User::class, $this->user);
            }

            if ($this->acl !== null) {
                $bindingBuilder->bindInstance(Acl::class, $this->acl);
            }

            return $this->whereBuilderFactory->createWithBinding($entityType, $bindingBuilder->build());
        }

        return $this->whereBuilderFactory->create($entityType);
    }
}
