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

namespace Espo\Core\Select\Order;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\ORM\Type\FieldType;
use Espo\Entities\User;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\OrderList;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Select\Order\Item as OrderItem;
use Espo\Core\Select\Order\Params as OrderParams;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\FieldUtil;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as QueryBuilder;
use Espo\ORM\QueryComposer\Util as QueryUtil;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;

use RuntimeException;

class Applier
{
    private const int MAX_FOREIGN_DEPTH = 4;

    public function __construct(
        private string $entityType,
        private MetadataProvider $metadataProvider,
        private ItemConverterFactory $itemConverterFactory,
        private OrdererFactory $ordererFactory,
        private AclManager $aclManager,
        private User $user,
        private Acl\SystemRestriction $systemRestriction,
        private ?FieldUtil $fieldUtil = null,
    ) {}

    /**
     * @throws Forbidden
     * @throws BadRequest
     */
    public function apply(QueryBuilder $queryBuilder, OrderParams $params): void
    {
        if ($params->forceDefault()) {
            $this->applyDefaultOrder($queryBuilder, $params->getOrder(), $params->applyPermissionCheck());

            return;
        }

        $orderBy = $params->getOrderBy();

        if ($orderBy) {
            $this->assertOrderByAllowed($orderBy, $params->applyPermissionCheck());
            $this->applyOrder($queryBuilder, $orderBy, $params->getOrder(), $params->applyPermissionCheck(), false);

            return;
        }

        if ($orderBy === null) {
            $orderBy = $this->metadataProvider->getDefaultOrderBy($this->entityType);
        }

        if (!$orderBy) {
            return;
        }

        try {
            $this->assertOrderByAllowed($orderBy, $params->applyPermissionCheck());
            $this->applyOrder($queryBuilder, $orderBy, $params->getOrder(), $params->applyPermissionCheck(), true);
        } catch (Forbidden) {
            if (!$this->metadataProvider->hasAttribute($this->entityType, Attribute::ID)) {
                return;
            }

            $this->applyOrder($queryBuilder, Attribute::ID, $params->getOrder(), $params->applyPermissionCheck(), true);
        }
    }

    /**
     * @param SearchParams::ORDER_ASC|SearchParams::ORDER_DESC|null $order
     * @throws BadRequest
     */
    private function applyDefaultOrder(
        QueryBuilder $queryBuilder,
        ?string $order,
        bool $applyPermissionCheck = false,
    ): void {
        $orderBy = $this->metadataProvider->getDefaultOrderBy($this->entityType);

        if (!$orderBy) {
            $queryBuilder->order(Attribute::ID, $order);

            return;
        }

        if (!$order) {
            $order = $this->metadataProvider->getDefaultOrder($this->entityType);

            if ($order && strtolower($order) === 'desc') {
                $order = SearchParams::ORDER_DESC;
            } else if ($order && strtolower($order) === 'asc') {
                $order = SearchParams::ORDER_ASC;
            } else if ($order !== null) {
                throw new RuntimeException("Bad default order.");
            }
        }

        /** @var SearchParams::ORDER_ASC|SearchParams::ORDER_DESC|null $order */

        try {
            $this->assertOrderByAllowed($orderBy, $applyPermissionCheck);
            $this->applyOrder($queryBuilder, $orderBy, $order, $applyPermissionCheck, true);
        } catch (Forbidden) {
            if (!$this->metadataProvider->hasAttribute($this->entityType, Attribute::ID)) {
                return;
            }

            $queryBuilder->order(Attribute::ID, $order ?? SearchParams::ORDER_ASC);
        }
    }

    /**
     * @param SearchParams::ORDER_ASC|SearchParams::ORDER_DESC|null $order
     * @throws BadRequest
     * @throws Forbidden
     */
    private function applyOrder(
        QueryBuilder $queryBuilder,
        string $orderBy,
        ?string $order,
        bool $applyPermissionCheck,
        bool $isDefaultOrder,
    ): void {
        if (!$orderBy) {
            throw new RuntimeException("Could not apply empty order.");
        }

        if ($order === null) {
            $order = SearchParams::ORDER_ASC;
        }

        $hasOrderer = $this->ordererFactory->has($this->entityType, $orderBy);

        if ($hasOrderer) {
            $orderer = $this->ordererFactory->create($this->entityType, $orderBy);
            $orderItem = OrderItem::create($orderBy, $order);

            if ($isDefaultOrder) {
                $probeBuilder = QueryBuilder::create()->from($this->entityType);
                $orderer->apply($probeBuilder, $orderItem);
                $this->assertQueryDeltaAllowed($probeBuilder->build(), 0, 0, 0, 0, $applyPermissionCheck, $orderBy);

                $orderer->apply($queryBuilder, $orderItem);
            } else {
                $beforeQuery = $queryBuilder->build();
                $beforeJoins = count($beforeQuery->getJoins());
                $beforeLeftJoins = count($beforeQuery->getLeftJoins());
                $beforeSelect = count($beforeQuery->getSelect());
                $beforeOrder = count($beforeQuery->getOrder());

                $orderer->apply($queryBuilder, $orderItem);

                $this->assertQueryDeltaAllowed(
                    $queryBuilder->build(),
                    $beforeJoins,
                    $beforeLeftJoins,
                    $beforeSelect,
                    $beforeOrder,
                    $applyPermissionCheck,
                    $orderBy,
                );
            }

            if ($orderBy !== Attribute::ID) {
                $queryBuilder->order(Attribute::ID, $order);
            }

            return;
        }

        $resultOrderBy = $orderBy;

        $type = $this->metadataProvider->getFieldType($this->entityType, $orderBy);

        $hasItemConverter = $this->itemConverterFactory->has($this->entityType, $orderBy);

        if ($hasItemConverter) {
            $converter = $this->itemConverterFactory->create($this->entityType, $orderBy);

            $orderList = $converter->convert(
                OrderItem::create($orderBy, $order)
            );

            $this->assertOrderListAllowed($orderList, $applyPermissionCheck, $orderBy);

            $resultOrderBy = $this->orderListToArray($orderList);
        } else if (in_array($type, [FieldType::LINK, FieldType::FILE, FieldType::IMAGE, FieldType::LINK_ONE])) {
            $resultOrderBy .= 'Name';
        } else if ($type === FieldType::LINK_PARENT) {
            $resultOrderBy .= 'Type';
        } else if (
            !$this->metadataProvider->hasAttribute($this->entityType, $orderBy)
        ) {
            throw new BadRequest("Order by non-existing field '$orderBy'.");
        }

        $orderByAttribute = null;

        if (!is_array($resultOrderBy)) {
            $orderByAttribute = $resultOrderBy;

            $resultOrderBy = [
                [$resultOrderBy, $order]
            ];
        }

        if (
            $orderBy !== Attribute::ID &&
            (
                !$orderByAttribute ||
                !$this->metadataProvider->isAttributeParamUniqueTrue($this->entityType, $orderByAttribute)
            ) &&
            $this->metadataProvider->hasAttribute($this->entityType, Attribute::ID)
        ) {
            $resultOrderBy[] = [Attribute::ID, $order];
        }

        $queryBuilder->order($resultOrderBy);
    }

    /**
     * @throws Forbidden
     */
    private function assertOrderListAllowed(OrderList $orderList, bool $applyPermissionCheck, string $label): void
    {
        foreach ($orderList as $orderPart) {
            $expr = $orderPart->getExpression()->getValue();

            foreach (QueryUtil::getAllAttributesFromComplexExpression($expr) as $attr) {
                $this->assertExpressionAttributeAllowed($attr, $applyPermissionCheck, $label, []);
            }
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertQueryDeltaAllowed(
        Select $afterQuery,
        int $beforeJoins,
        int $beforeLeftJoins,
        int $beforeSelect,
        int $beforeOrder,
        bool $applyPermissionCheck,
        string $label,
    ): void {
        $joins = $afterQuery->getJoins();
        $leftJoins = $afterQuery->getLeftJoins();

        /** @var array<string, string> $aliasToEntity */
        $aliasToEntity = [];

        foreach (array_merge($joins, $leftJoins) as $join) {
            $target = $join->getTarget();

            if (!is_string($target) || $target === '') {
                continue;
            }

            $alias = $join->getAlias() ?? $target;
            $relEntity = $this->metadataProvider->getRelationEntityType($this->entityType, $target);
            $aliasToEntity[$alias] = $relEntity ?? $target;
        }

        $newJoins = array_merge(
            array_slice($joins, $beforeJoins),
            array_slice($leftJoins, $beforeLeftJoins),
        );

        foreach ($newJoins as $join) {
            $target = $join->getTarget();

            if (!is_string($target) || $target === '') {
                continue;
            }

            $relEntity = $this->metadataProvider->getRelationEntityType($this->entityType, $target);

            if ($relEntity !== null) {
                $this->assertLinkAllowed($this->entityType, $target, $applyPermissionCheck, $label);

                if ($applyPermissionCheck && !$this->checkScopeRead($relEntity)) {
                    throw new Forbidden("Not access to order by field '$label'.");
                }
            } elseif ($applyPermissionCheck && !$this->checkScopeRead($target)) {
                throw new Forbidden("Not access to order by field '$label'.");
            }
        }

        $fromAlias = $afterQuery->getFromAlias();

        foreach (array_slice($afterQuery->getSelect(), $beforeSelect) as $selection) {
            $expr = $selection->getExpression()->getValue();

            foreach (QueryUtil::getAllAttributesFromComplexExpression($expr) as $attr) {
                $this->assertExpressionAttributeAllowed($attr, $applyPermissionCheck, $label, $aliasToEntity, $fromAlias);
            }
        }

        foreach (array_slice($afterQuery->getOrder(), $beforeOrder) as $orderPart) {
            $expr = $orderPart->getExpression()->getValue();

            foreach (QueryUtil::getAllAttributesFromComplexExpression($expr) as $attr) {
                $this->assertExpressionAttributeAllowed($attr, $applyPermissionCheck, $label, $aliasToEntity, $fromAlias);
            }
        }
    }

    /**
     * @param array<string, string> $aliasToEntity
     * @throws Forbidden
     */
    private function assertExpressionAttributeAllowed(
        string $exprAttr,
        bool $applyPermissionCheck,
        string $label,
        array $aliasToEntity,
        ?string $fromAlias = null,
    ): void {
        if ($exprAttr === '') {
            return;
        }

        if (str_contains($exprAttr, '.')) {
            [$prefix, $foreignAttr] = explode('.', $exprAttr, 2);

            if ($prefix === '' || $foreignAttr === '') {
                throw new Forbidden("Not access to order by field '$label'.");
            }

            if (
                $prefix === $this->entityType ||
                ($fromAlias !== null && $fromAlias !== '' && $prefix === $fromAlias)
            ) {
                $this->assertExpressionAttributeAllowed($foreignAttr, $applyPermissionCheck, $label, $aliasToEntity, $fromAlias);

                return;
            }

            $foreignEntityType = $aliasToEntity[$prefix] ?? null;

            if ($foreignEntityType === null) {
                $relEntity = $this->metadataProvider->getRelationEntityType($this->entityType, $prefix);

                if ($relEntity === null) {
                    throw new Forbidden("Not access to order by field '$label'.");
                }

                $this->assertLinkAllowed($this->entityType, $prefix, $applyPermissionCheck, $label);

                if ($applyPermissionCheck && !$this->checkScopeRead($relEntity)) {
                    throw new Forbidden("Not access to order by field '$label'.");
                }

                $foreignEntityType = $relEntity;
            }

            $owningField = $this->fieldUtil?->getFieldOfAttribute($foreignEntityType, $foreignAttr);
            $fields = [$foreignAttr];

            if ($owningField !== null && $owningField !== $foreignAttr) {
                $fields[] = $owningField;
            }

            $this->assertLocalFieldsAndAttributesAllowed($foreignEntityType, $fields, [$foreignAttr], $applyPermissionCheck, $label);
            $this->assertPersonNameComponentsAllowed($foreignEntityType, $foreignAttr, $applyPermissionCheck, $label, true);
            $this->assertForeignAttributeAllowed($foreignEntityType, $foreignAttr, $applyPermissionCheck, $label, 0);

            return;
        }

        $owningField = $this->fieldUtil?->getFieldOfAttribute($this->entityType, $exprAttr);
        $fields = [$exprAttr];

        if ($owningField !== null && $owningField !== $exprAttr) {
            $fields[] = $owningField;
        }

        $this->assertLocalFieldsAndAttributesAllowed($this->entityType, $fields, [$exprAttr], $applyPermissionCheck, $label);
        $this->assertPersonNameComponentsAllowed($this->entityType, $exprAttr, $applyPermissionCheck, $label, false);
        $this->assertForeignAttributeAllowed($this->entityType, $exprAttr, $applyPermissionCheck, $label, 0);
    }

    /**
     * @throws Forbidden
     */
    private function assertOrderByAllowed(string $orderBy, bool $applyPermissionCheck): void
    {
        if (
            str_contains($orderBy, '.') ||
            str_contains($orderBy, ':')
        ) {
            throw new Forbidden("Complex expressions are forbidden in 'orderBy'.");
        }

        $owningField = $this->fieldUtil?->getFieldOfAttribute($this->entityType, $orderBy);
        $fieldsToCheck = [$orderBy];

        if ($owningField !== null && $owningField !== $orderBy) {
            $fieldsToCheck[] = $owningField;
        }

        foreach ($fieldsToCheck as $fieldName) {
            if ($this->metadataProvider->isFieldOrderDisabled($this->entityType, $fieldName)) {
                throw new Forbidden("Order by the field '$orderBy' is disabled.");
            }

            if ($this->metadataProvider->getFieldType($this->entityType, $fieldName) === FieldType::PASSWORD) {
                throw new Forbidden("Order by field '$orderBy' is not allowed.");
            }
        }

        $this->assertLocalFieldsAndAttributesAllowed($this->entityType, $fieldsToCheck, [$orderBy], $applyPermissionCheck, $orderBy);

        $fieldType = $this->metadataProvider->getFieldType($this->entityType, $orderBy);
        $attributesToCheck = [$orderBy];

        if (in_array($fieldType, [FieldType::LINK, FieldType::FILE, FieldType::IMAGE, FieldType::LINK_ONE], true)) {
            $this->assertLinkAllowed($this->entityType, $orderBy, $applyPermissionCheck, $orderBy);
            $nameAttr = $orderBy . 'Name';
            $this->assertLocalFieldsAndAttributesAllowed($this->entityType, [], [$nameAttr], $applyPermissionCheck, $orderBy);
            $attributesToCheck[] = $nameAttr;
        } elseif ($fieldType === FieldType::LINK_PARENT) {
            $this->assertLinkAllowed($this->entityType, $orderBy, $applyPermissionCheck, $orderBy);
            $typeAttr = $orderBy . 'Type';
            $this->assertLocalFieldsAndAttributesAllowed($this->entityType, [], [$typeAttr], $applyPermissionCheck, $orderBy);
            $attributesToCheck[] = $typeAttr;
        } elseif ($fieldType === FieldType::PERSON_NAME) {
            $this->assertPersonNameComponentsAllowed($this->entityType, $orderBy, $applyPermissionCheck, $orderBy, false);
        } elseif ($fieldType === FieldType::ADDRESS) {
            $addrAttrs = [$orderBy . 'Country', $orderBy . 'City', $orderBy . 'Street'];
            $this->assertLocalFieldsAndAttributesAllowed($this->entityType, $addrAttrs, $addrAttrs, $applyPermissionCheck, $orderBy);
        }

        foreach (array_unique($attributesToCheck) as $attr) {
            $this->assertForeignAttributeAllowed($this->entityType, $attr, $applyPermissionCheck, $orderBy, 0);
        }
    }

    /**
     * @param string[] $fields
     * @param string[] $attributes
     * @throws Forbidden
     */
    private function assertLocalFieldsAndAttributesAllowed(
        string $entityType,
        array $fields,
        array $attributes,
        bool $applyPermissionCheck,
        string $label,
    ): void {
        if ($applyPermissionCheck) {
            $forbiddenFields = $this->aclManager->getScopeForbiddenFieldList($this->user, $entityType);
            $forbiddenAttrs = $this->aclManager->getScopeForbiddenAttributeList($this->user, $entityType);

            foreach ($fields as $fieldName) {
                if (
                    !$this->aclManager->checkField($this->user, $entityType, $fieldName) ||
                    in_array($fieldName, $forbiddenFields, true)
                ) {
                    throw new Forbidden("Not access to order by field '$label'.");
                }
            }

            foreach ($attributes as $attrName) {
                if (in_array($attrName, $forbiddenAttrs, true)) {
                    throw new Forbidden("Not access to order by field '$label'.");
                }
            }

            return;
        }

        foreach ($fields as $fieldName) {
            if (!$this->systemRestriction->checkFieldRead($entityType, $fieldName)) {
                throw new Forbidden("Cannot order by restricted field '$label'.");
            }
        }

        foreach ($attributes as $attrName) {
            if (!$this->systemRestriction->checkAttributeRead($entityType, $attrName)) {
                throw new Forbidden("Cannot order by restricted field '$label'.");
            }
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertLinkAllowed(
        string $entityType,
        string $link,
        bool $applyPermissionCheck,
        string $label,
    ): void {
        if ($applyPermissionCheck) {
            if (
                !$this->aclManager->checkLink($this->user, $entityType, $link) ||
                in_array($link, $this->aclManager->getScopeForbiddenLinkList($this->user, $entityType), true) ||
                in_array($link, $this->aclManager->getScopeForbiddenFieldList($this->user, $entityType), true)
            ) {
                throw new Forbidden("Not access to order by field '$label'.");
            }

            return;
        }

        if (
            !$this->systemRestriction->checkLinkRead($entityType, $link) ||
            !$this->systemRestriction->checkFieldRead($entityType, $link)
        ) {
            throw new Forbidden("Cannot order by restricted field '$label'.");
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertPersonNameComponentsAllowed(
        string $entityType,
        string $field,
        bool $applyPermissionCheck,
        string $label,
        bool $isForeignContext,
    ): void {
        if ($this->metadataProvider->tryGetFieldType($entityType, $field) !== FieldType::PERSON_NAME) {
            return;
        }

        $ucName = ucfirst($field);
        $partList = ['first' . $ucName, 'last' . $ucName];
        $middleAttr = 'middle' . $ucName;

        if ($isForeignContext) {
            $selectForeign = $this->metadataProvider->getAttributeSelectForeignParam($entityType, $field);

            if ($this->expressionParamContainsToken($selectForeign, $middleAttr)) {
                $partList[] = $middleAttr;
            }
        } else {
            $localOrderOrSelect = $this->metadataProvider->getAttributeOrderOrSelectParam($entityType, $field);

            if ($this->expressionParamContainsToken($localOrderOrSelect, $middleAttr)) {
                $partList[] = $middleAttr;
            }
        }

        $this->assertLocalFieldsAndAttributesAllowed($entityType, $partList, $partList, $applyPermissionCheck, $label);
    }

    /**
     * @throws Forbidden
     */
    private function assertForeignAttributeAllowed(
        string $entityType,
        string $attribute,
        bool $applyPermissionCheck,
        string $label,
        int $depth,
    ): void {
        if ($this->metadataProvider->getAttributeType($entityType, $attribute) !== AttributeType::FOREIGN) {
            return;
        }

        if ($depth >= self::MAX_FOREIGN_DEPTH) {
            throw new Forbidden("Not access to order by field '$label'.");
        }

        $link = $this->metadataProvider->getAttributeRelationParam($entityType, $attribute);
        $foreign = $this->metadataProvider->getAttributeForeignParam($entityType, $attribute);

        if ($link === null || $link === '' || $foreign === null) {
            throw new Forbidden("Not access to order by field '$label'.");
        }

        // Preserve curated User.auth2FA (onlyAdmin) projection while keeping User.userData blocked.
        if (
            $entityType === User::ENTITY_TYPE &&
            $attribute === 'auth2FA' &&
            $link === 'userData' &&
            $foreign === 'auth2FA'
        ) {
            $foreignEntityType = $this->metadataProvider->getRelationEntityType($entityType, $link);

            if ($foreignEntityType === null || $foreignEntityType === '') {
                throw new Forbidden("Not access to order by field '$label'.");
            }

            if (!$applyPermissionCheck) {
                if (!$this->systemRestriction->checkAttributeRead($foreignEntityType, $foreign)) {
                    throw new Forbidden("Cannot order by restricted field '$label'.");
                }

                return;
            }

            if (!$this->checkScopeRead($foreignEntityType)) {
                throw new Forbidden("Not access to order by field '$label'.");
            }

            if (in_array($foreign, $this->aclManager->getScopeForbiddenAttributeList($this->user, $foreignEntityType), true)) {
                throw new Forbidden("Not access to order by field '$label'.");
            }

            return;
        }

        $this->assertLinkAllowed($entityType, $link, $applyPermissionCheck, $label);

        $foreignAttrList = [];

        if (is_array($foreign)) {
            foreach ($foreign as $part) {
                if ($part === ' ') {
                    continue;
                }

                if (!is_string($part) || $part === '') {
                    throw new Forbidden("Not access to order by field '$label'.");
                }

                $foreignAttrList[] = $part;
            }
        } elseif ($foreign !== '') {
            $foreignAttrList[] = $foreign;
        }

        if ($foreignAttrList === []) {
            throw new Forbidden("Not access to order by field '$label'.");
        }

        $foreignEntityTypeList = [];

        if ($this->metadataProvider->getRelationType($entityType, $link) === RelationType::BELONGS_TO_PARENT) {
            $foreignEntityTypeList = $this->metadataProvider->getLinkParentEntityList($entityType, $link);
        } else {
            $foreignEntityType = $this->metadataProvider->getRelationEntityType($entityType, $link);

            if ($foreignEntityType !== null && $foreignEntityType !== '') {
                $foreignEntityTypeList = [$foreignEntityType];
            }
        }

        if ($foreignEntityTypeList === []) {
            throw new Forbidden("Not access to order by field '$label'.");
        }

        foreach ($foreignEntityTypeList as $foreignEntityType) {
            if ($applyPermissionCheck && !$this->checkScopeRead($foreignEntityType)) {
                throw new Forbidden("Not access to order by field '$label'.");
            }

            foreach ($foreignAttrList as $foreignAttr) {
                $foreignOwningField = $this->fieldUtil?->getFieldOfAttribute($foreignEntityType, $foreignAttr);
                $foreignFields = [$foreignAttr];

                if ($foreignOwningField !== null && $foreignOwningField !== $foreignAttr) {
                    $foreignFields[] = $foreignOwningField;
                }

                $this->assertLocalFieldsAndAttributesAllowed(
                    $foreignEntityType,
                    $foreignFields,
                    [$foreignAttr],
                    $applyPermissionCheck,
                    $label,
                );
                $this->assertPersonNameComponentsAllowed(
                    $foreignEntityType,
                    $foreignAttr,
                    $applyPermissionCheck,
                    $label,
                    true,
                );
                $this->assertForeignAttributeAllowed(
                    $foreignEntityType,
                    $foreignAttr,
                    $applyPermissionCheck,
                    $label,
                    $depth + 1,
                );
            }
        }
    }

    private function checkScopeRead(string $entityType): bool
    {
        try {
            return $this->aclManager->checkScope($this->user, $entityType, Table::ACTION_READ);
        } catch (NotImplemented) {
            return true;
        }
    }

    private function expressionParamContainsToken(mixed $param, string $token): bool
    {
        if (is_string($param)) {
            return str_contains($param, $token);
        }

        if (is_array($param)) {
            foreach ($param as $item) {
                if ($this->expressionParamContainsToken($item, $token)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<array{string, string}>
     */
    private function orderListToArray(OrderList $orderList): array
    {
        $list = [];

        foreach ($orderList as $order) {
            $list[] = [
                $order->getExpression()->getValue(),
                $order->getDirection(),
            ];
        }

        return $list;
    }
}
