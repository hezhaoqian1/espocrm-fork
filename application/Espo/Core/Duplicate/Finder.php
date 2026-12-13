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
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Di;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use RuntimeException;

class Finder implements Di\InjectableFactoryAware, Di\AclManagerAware, Di\AclAware, Di\UserAware
{
    private const LIMIT = 5;
    private const int ACL_SCAN_BATCH_SIZE = 20;
    private const int ACL_SCAN_MAX_BATCHES = 10;

    /** @var array<string, ?WhereBuilder<Entity>> */
    private array $whereBuilderMap = [];

    private ?InjectableFactory $injectableFactory = null;
    private ?UserAclManagerProvider $userAclManagerProvider = null;
    private ?AclManager $aclManager = null;
    private ?User $user = null;
    private ?Acl $acl = null;
    private bool $aclResolutionFailed = false;

    public function __construct(
        private EntityManager $entityManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private WhereBuilderFactory $whereBuilderFactory
    ) {}

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
        $this->userAclManagerProvider = null;

        if ($this->user !== null) {
            $this->setUser($this->user);
        }
    }

    public function setAclManager(AclManager $aclManager): void
    {
        $this->aclManager = $aclManager;

        if ($this->user !== null) {
            $this->setUser($this->user);
        }
    }

    public function setAcl(Acl $acl): void
    {
        if (
            $this->user !== null &&
            $this->user->isPortal() &&
            !$acl instanceof \Espo\Core\Portal\Acl
        ) {
            $this->acl = null;
            $this->aclResolutionFailed = true;
            $this->whereBuilderMap = [];

            return;
        }

        $this->acl = $acl;
        $this->aclResolutionFailed = false;
        $this->whereBuilderMap = [];
    }

    public function setUser(User $user): void
    {
        $this->user = $user;
        $this->aclResolutionFailed = false;
        $this->whereBuilderMap = [];

        if ($this->injectableFactory !== null) {
            try {
                $this->userAclManagerProvider ??= $this->injectableFactory->create(UserAclManagerProvider::class);
                $userAclManager = $this->userAclManagerProvider->get($user);
                $this->acl = $userAclManager->createUserAcl($user);

                return;
            } catch (NotAvailable) {
                $this->acl = null;
                $this->aclResolutionFailed = true;

                return;
            }
        }

        if ($this->aclManager !== null) {
            if ($user->isPortal() && !$this->aclManager instanceof PortalAclManager) {
                $this->acl = null;
                $this->aclResolutionFailed = true;

                return;
            }

            $this->acl = $this->aclManager->createUserAcl($user);

            return;
        }

        $this->acl = null;
        $this->aclResolutionFailed = true;
    }

    /**
     * Check whether an entity has a duplicate.
     */
    public function check(Entity $entity): bool
    {
        if ($this->aclResolutionFailed || ($this->user !== null && $this->acl === null)) {
            return false;
        }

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
        if ($this->aclResolutionFailed || ($this->user !== null && $this->acl === null)) {
            return null;
        }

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
        if ($this->aclResolutionFailed || ($this->user !== null && $this->acl === null)) {
            return false;
        }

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
        if ($this->aclResolutionFailed || ($this->user !== null && $this->acl === null)) {
            return null;
        }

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
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList($entityType);
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        return $this->rawWhereContainsForbidden(
            $where,
            $entityType,
            $forbiddenAttrs,
            $forbiddenFields,
            $forbiddenLinks,
            $entityDefs
        );
    }

    /**
     * @param string[] $forbiddenAttrs
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenLinks
     */
    private function rawWhereContainsForbidden(
        mixed $node,
        string $entityType,
        array $forbiddenAttrs,
        array $forbiddenFields,
        array $forbiddenLinks,
        ?\Espo\ORM\Defs\EntityDefs $entityDefs,
    ): bool {
        if ($node instanceof Expression || $node instanceof Select) {
            // Raw ORM Expression / Select subqueries can reference arbitrary forbidden
            // columns or tables without structured attribute keys — fail closed.
            return true;
        }

        if ($node instanceof WhereItem) {
            $node = $node->getRaw();
        }

        if (!is_array($node)) {
            return false;
        }

        foreach ($node as $key => $value) {
            if ($value instanceof Expression || $value instanceof Select) {
                return true;
            }

            if (is_string($key)) {
                $parsed = $this->parseWhereKey($key);

                if ($parsed === false) {
                    return true;
                }

                if ($parsed !== null) {
                    [$attr, $isColumnComparison] = $parsed;

                    if (
                        $attr !== Attribute::ID &&
                        $this->isWhereAttributeForbidden(
                            $attr,
                            $entityType,
                            $forbiddenAttrs,
                            $forbiddenFields,
                            $forbiddenLinks,
                            $entityDefs
                        )
                    ) {
                        return true;
                    }

                    if ($isColumnComparison) {
                        if (!is_string($value)) {
                            return true;
                        }

                        $rhsAttr = trim($value);

                        if (!$this->isSafeWhereAttribute($rhsAttr)) {
                            return true;
                        }

                        if (
                            $rhsAttr !== Attribute::ID &&
                            $this->isWhereAttributeForbidden(
                                $rhsAttr,
                                $entityType,
                                $forbiddenAttrs,
                                $forbiddenFields,
                                $forbiddenLinks,
                                $entityDefs
                            )
                        ) {
                            return true;
                        }

                        continue;
                    }

                    if (!$this->isSafeLeafWhereValue($value)) {
                        return true;
                    }

                    continue;
                }
            } elseif (!is_array($value) && !$value instanceof WhereItem) {
                // Integer-keyed raw ORM complex expression strings (e.g. [0 => "EQUAL:(secret, 'x')"])
                // are compiled directly by BaseQueryComposer — fail closed.
                return true;
            }

            if (is_array($value) || $value instanceof WhereItem) {
                if (
                    $this->rawWhereContainsForbidden(
                        $value,
                        $entityType,
                        $forbiddenAttrs,
                        $forbiddenFields,
                        $forbiddenLinks,
                        $entityDefs
                    )
                ) {
                    return true;
                }
            } else {
                return true;
            }
        }

        return false;
    }

    private function isSafeLeafWhereValue(mixed $value): bool
    {
        if ($value === null || is_scalar($value)) {
            return true;
        }

        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if ($item !== null && !is_scalar($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Parse an ORM WhereClause key into [attributeName, isColumnToColumnComparison].
     * Returns null for logical combinators (OR/AND/NOT), or false when the key uses
     * disallowed subquery/EXISTS/function/expression syntax (fail closed).
     *
     * @return array{0: string, 1: bool}|false|null
     */
    private function parseWhereKey(string $key): array|false|null
    {
        $trimmed = trim($key);

        if ($trimmed === '') {
            return false;
        }

        $upper = strtoupper($trimmed);

        if (in_array($upper, ['OR', 'AND', 'NOT'], true)) {
            return null;
        }

        if ($upper === 'EXISTS' || $upper === 'NOT EXISTS') {
            return false;
        }

        // Reject ORM subquery/quantifier operators (=s, !=s, =any, !=any, =all, !=all) fail-closed.
        if (preg_match('/(?:!=|=)(?:s|any|all)\z/i', $trimmed)) {
            return false;
        }

        $isColumnComparison = (bool) preg_match('/(?:!=|>=|<=|[=><])?:\z/', $trimmed);
        $stripped = preg_replace('/(?:!=:|>=:|<=:|>:|<:|=:|!\*|!=|>=|<=|[=><*:])$/', '', $trimmed);

        if (!is_string($stripped) || !$this->isSafeWhereAttribute($stripped)) {
            return false;
        }

        return [$stripped, $isColumnComparison];
    }

    private function isSafeWhereAttribute(string $attr): bool
    {
        return (bool) preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)?\z/', $attr);
    }

    /**
     * @param string[] $forbiddenAttrs
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenLinks
     */
    private function isWhereAttributeForbidden(
        string $attr,
        string $entityType,
        array $forbiddenAttrs,
        array $forbiddenFields,
        array $forbiddenLinks,
        ?\Espo\ORM\Defs\EntityDefs $entityDefs,
        int $depth = 0,
    ): bool {
        assert($this->acl !== null);

        if ($entityDefs === null) {
            return true;
        }

        if (str_contains($attr, '.')) {
            [$prefix, $subAttr] = explode('.', $attr, 2);

            // Self-table alias prefix (e.g., contact.secretTaxId): check the underlying attribute on $entityType.
            if ($prefix === lcfirst($entityType) || $prefix === $entityType) {
                if ($subAttr === Attribute::ID) {
                    return false;
                }

                return $this->isWhereAttributeForbidden(
                    $subAttr,
                    $entityType,
                    $forbiddenAttrs,
                    $forbiddenFields,
                    $forbiddenLinks,
                    $entityDefs,
                    $depth
                );
            }

            if ($prefix === 'emailAddresses') {
                if (!in_array($subAttr, [Attribute::ID, 'name', 'lower'], true)) {
                    return true;
                }

                return in_array('emailAddresses', $forbiddenLinks, true) ||
                    in_array('emailAddress', $forbiddenFields, true) ||
                    in_array('emailAddress', $forbiddenAttrs, true) ||
                    !$this->acl->checkField($entityType, 'emailAddress', Table::ACTION_READ);
            }

            if ($prefix === 'phoneNumbers') {
                if (!in_array($subAttr, [Attribute::ID, 'name', 'numeric'], true)) {
                    return true;
                }

                return in_array('phoneNumbers', $forbiddenLinks, true) ||
                    in_array('phoneNumber', $forbiddenFields, true) ||
                    in_array('phoneNumber', $forbiddenAttrs, true) ||
                    !$this->acl->checkField($entityType, 'phoneNumber', Table::ACTION_READ);
            }

            if (
                in_array($prefix, $forbiddenLinks, true) ||
                in_array($prefix, $forbiddenFields, true) ||
                in_array($prefix . 'Id', $forbiddenAttrs, true)
            ) {
                return true;
            }

            if (!$entityDefs->hasRelation($prefix)) {
                return true;
            }

            $relDefs = $entityDefs->getRelation($prefix);

            if (!$relDefs->hasForeignEntityType()) {
                return true;
            }

            $foreignType = $relDefs->getForeignEntityType();

            if (!$this->acl->checkScope($foreignType, Table::ACTION_READ)) {
                return true;
            }

            $foreignDefs = $this->entityManager->getDefs()->tryGetEntity($foreignType);

            if ($foreignDefs === null) {
                return true;
            }

            if ($subAttr === Attribute::ID) {
                return false;
            }

            if ($depth >= 1) {
                return true;
            }

            return $this->isWhereAttributeForbidden(
                $subAttr,
                $foreignType,
                $this->acl->getScopeForbiddenAttributeList($foreignType),
                $this->acl->getScopeForbiddenFieldList($foreignType),
                $this->acl->getScopeForbiddenLinkList($foreignType),
                $foreignDefs,
                $depth + 1
            );
        }

        if ($attr !== Attribute::ID && !$entityDefs->hasAttribute($attr)) {
            return true;
        }

        if (in_array($attr, $forbiddenAttrs, true) || in_array($attr, $forbiddenFields, true)) {
            return true;
        }

        if ($entityDefs->hasField($attr) && !$this->acl->checkField($entityType, $attr, Table::ACTION_READ)) {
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
