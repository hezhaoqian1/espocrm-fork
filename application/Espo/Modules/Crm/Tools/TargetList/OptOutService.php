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

namespace Espo\Modules\Crm\Tools\TargetList;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\Record\Collection;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\FieldUtil;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Select;
use PDO;
use RuntimeException;

class OptOutService
{
    public function __construct(
        private EntityManager $entityManager,
        private MetadataProvider $metadataProvider,
        private EntityProvider $entityProvider,
        private HookManager $hookManager,
        private Acl $acl,
        private ?InjectableFactory $injectableFactory = null,
        private ?User $user = null,
        private ?FieldUtil $fieldUtil = null,
    ) {}

    /**
     * Opt out a target.
     *
     * @throws Forbidden
     * @throws NotFound
     */
    public function optOut(string $id, string $targetType, string $targetId): void
    {
        $targetList = $this->getTargetListForEdit($id);

        $map = $this->metadataProvider->getEntityTypeLinkMap();

        if (empty($map[$targetType])) {
            throw new Forbidden("Not supported target type.");
        }

        $link = $map[$targetType];

        if (
            !$this->acl->checkLink(TargetList::ENTITY_TYPE, $link, Table::ACTION_EDIT) ||
            !$this->acl->checkField(TargetList::ENTITY_TYPE, $link, Table::ACTION_EDIT)
        ) {
            throw new Forbidden("No edit access to link '$link'.");
        }

        if (!$this->acl->checkScope($targetType, Table::ACTION_READ)) {
            throw new Forbidden("No read access to '$targetType'.");
        }

        $target = $this->entityProvider->get($targetType, $targetId);

        $this->entityManager
            ->getRelation($targetList, $link)
            ->relateById($target->getId(), ['optedOut' => true]);

        $hookData = [
            'link' => $link,
            'targetId' => $target->getId(),
            'targetType' => $targetType,
        ];

        $this->hookManager->process(TargetList::ENTITY_TYPE, 'afterOptOut', $targetList, [], $hookData);
    }

    /**
     * Cancel opt-out for a target.
     *
     * @throws Forbidden
     * @throws NotFound
     */
    public function cancelOptOut(string $id, string $targetType, string $targetId): void
    {
        $targetList = $this->getTargetListForEdit($id);

        $map = $this->metadataProvider->getEntityTypeLinkMap();

        if (empty($map[$targetType])) {
            throw new Forbidden("Not supported target type.");
        }

        $link = $map[$targetType];

        if (
            !$this->acl->checkLink(TargetList::ENTITY_TYPE, $link, Table::ACTION_EDIT) ||
            !$this->acl->checkField(TargetList::ENTITY_TYPE, $link, Table::ACTION_EDIT)
        ) {
            throw new Forbidden("No edit access to link '$link'.");
        }

        if (!$this->acl->checkScope($targetType, Table::ACTION_READ)) {
            throw new Forbidden("No read access to '$targetType'.");
        }

        $target = $this->entityProvider->get($targetType, $targetId);

        $this->entityManager
            ->getRelation($targetList, $link)
            ->updateColumnsById($target->getId(), ['optedOut' => false]);

        $hookData = [
            'link' => $link,
            'targetId' => $target->getId(),
            'targetType' => $targetType,
        ];

        $this->hookManager->process(TargetList::ENTITY_TYPE, 'afterCancelOptOut', $targetList, [], $hookData);
    }

    /**
     * Find opted out targets in a target list.
     *
     * @return Collection<Entity>
     * @throws Forbidden
     * @throws NotFound
     */
    public function find(string $id, SearchParams $params): Collection
    {
        $targetList = $this->checkEntity($id);
        $targetListId = $targetList->getId();

        $offset = $params->getOffset() ?? 0;
        $maxSize = $params->getMaxSize() ?? 0;

        $em = $this->entityManager;
        $queryBuilder = $em->getQueryBuilder();

        $queryList = [];

        $targetLinkList = $this->metadataProvider->getTargetLinkList();

        foreach ($targetLinkList as $link) {
            $query = $this->getSelectQueryForLink($targetListId, $link);

            if ($query !== null) {
                $queryList[] = $query;
            }
        }

        if ($queryList === []) {
            /** @var RecordCollection<Entity> */
            return new RecordCollection(
                $this->entityManager->getCollectionFactory()->create(),
                0
            );
        }

        $builder = $queryBuilder
            ->union()
            ->all();

        foreach ($queryList as $query) {
            $builder->query($query);
        }

        $countQuery = $queryBuilder
            ->select()
            ->fromQuery($builder->build(), 'c')
            ->select('COUNT:(c.id)', 'count')
            ->build();

        $row = $em->getQueryExecutor()
            ->execute($countQuery)
            ->fetch(PDO::FETCH_ASSOC);

        $totalCount = (int) ($row['count'] ?? 0);

        $unionQuery = $builder
            ->limit($offset, $maxSize)
            ->order(Field::CREATED_AT, 'DESC')
            ->build();

        $sth = $em->getQueryExecutor()->execute($unionQuery);

        $collection = $this->entityManager
            ->getCollectionFactory()
            ->create();

        /** @var array<string, string[]> $forbiddenAttributeListMap */
        $forbiddenAttributeListMap = [];
        /** @var array<string, bool> $nameReadForbiddenMap */
        $nameReadForbiddenMap = [];

        while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
            $rowEntityType = $row['entityType'];

            if (!is_string($rowEntityType) || $rowEntityType === '') {
                continue;
            }

            $itemEntity = $this->entityManager->getNewEntity($rowEntityType);

            $itemEntity->setMultiple($row);
            $itemEntity->setAsFetched();

            $forbiddenAttributeListMap[$rowEntityType] ??= $this->acl->getScopeForbiddenAttributeList(
                $rowEntityType,
                Table::ACTION_READ
            );
            $nameReadForbiddenMap[$rowEntityType] ??= $this->isNameReadForbidden(
                $rowEntityType,
                $forbiddenAttributeListMap[$rowEntityType]
            );

            foreach ($forbiddenAttributeListMap[$rowEntityType] as $attribute) {
                $itemEntity->clear($attribute);
            }

            if ($nameReadForbiddenMap[$rowEntityType]) {
                $itemEntity->clear(Field::NAME);
            }

            $collection[] = $itemEntity;
        }

        /** @var RecordCollection<Entity> */
        return new RecordCollection($collection, $totalCount);
    }

    private function getSelectQueryForLink(string $id, string $link): ?Select
    {
        if (
            !$this->acl->checkLink(TargetList::ENTITY_TYPE, $link, Table::ACTION_READ) ||
            !$this->acl->checkField(TargetList::ENTITY_TYPE, $link, Table::ACTION_READ)
        ) {
            return null;
        }

        $seed = $this->entityManager->getRDBRepositoryByClass(TargetList::class)->getNew();

        $entityType = $seed->getRelationParam($link, RelationParam::ENTITY);

        if (!$entityType) {
            throw new RuntimeException();
        }

        if (!$this->acl->checkScope($entityType, Table::ACTION_READ)) {
            return null;
        }

        $linkEntityType = ucfirst(
            $seed->getRelationParam($link, RelationParam::RELATION_NAME) ?? ''
        );

        if ($linkEntityType === '') {
            throw new RuntimeException();
        }

        $key = $seed->getRelationParam($link, RelationParam::MID_KEYS)[1] ?? null;

        if (!$key) {
            throw new RuntimeException();
        }

        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList(
            $entityType,
            Table::ACTION_READ
        );

        $nameSelect = $this->isNameReadForbidden($entityType, $forbiddenAttributeList) ?
            Selection::create(Expression::value(null), Field::NAME) :
            Selection::create(Expression::column(Field::NAME));

        $createdAtSelect = in_array(Field::CREATED_AT, $forbiddenAttributeList, true) ?
            Selection::create(Expression::value(null), Field::CREATED_AT) :
            Selection::create(Expression::column(Field::CREATED_AT));

        return $this->getSelectBuilderFactory()
            ->create()
            ->from($entityType)
            ->withStrictAccessControl()
            ->buildQueryBuilder()
            ->select([
                Selection::create(Expression::column(Attribute::ID)),
                $nameSelect,
                $createdAtSelect,
                Selection::create(Expression::value($entityType), 'entityType'),
            ])
            ->join(
                $linkEntityType,
                'targetListOptOutMiddle',
                [
                    "targetListOptOutMiddle.$key:" => Attribute::ID,
                    'targetListOptOutMiddle.deleted' => false,
                    'targetListOptOutMiddle.optedOut' => true,
                    'targetListOptOutMiddle.targetListId' => $id,
                ]
            )
            ->order([])
            ->build();
    }

    /**
     * @param string[] $forbiddenAttributeList
     */
    private function isNameReadForbidden(string $entityType, array $forbiddenAttributeList): bool
    {
        if (in_array(Field::NAME, $forbiddenAttributeList, true)) {
            return true;
        }

        foreach ($this->getFieldUtil()->getAttributeList($entityType, Field::NAME) as $attribute) {
            if (in_array($attribute, $forbiddenAttributeList, true)) {
                return true;
            }
        }

        return false;
    }

    private function getFieldUtil(): FieldUtil
    {
        if ($this->fieldUtil !== null) {
            return $this->fieldUtil;
        }

        if ($this->injectableFactory === null) {
            throw new RuntimeException("FieldUtil or InjectableFactory is required to enforce ACL in OptOutService.");
        }

        $this->fieldUtil = $this->injectableFactory->create(FieldUtil::class);

        return $this->fieldUtil;
    }

    private function getSelectBuilderFactory(): SelectBuilderFactory
    {
        if ($this->injectableFactory === null || $this->user === null) {
            throw new RuntimeException("InjectableFactory and User are required to enforce ACL in OptOutService.");
        }

        return $this->injectableFactory->createWithBinding(
            SelectBuilderFactory::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $this->user)
                ->bindInstance(Acl::class, $this->acl)
                ->build()
        );
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function checkEntity(string $id): TargetList
    {
        return $this->entityProvider->getByClass(TargetList::class, $id);
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function getTargetListForEdit(string $id): TargetList
    {
        $targetList = $this->entityProvider->getByClass(TargetList::class, $id);

        if (!$this->acl->checkEntityEdit($targetList)) {
            throw new Forbidden("No edit access.");
        }

        return $targetList;
    }
}
