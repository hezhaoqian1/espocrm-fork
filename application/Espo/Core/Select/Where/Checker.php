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

namespace Espo\Core\Select\Where;

use Espo\Classes\FieldConverters\RelationshipRole;
use Espo\Core\Di\ConfigAware;
use Espo\Core\Di\ConfigSetter;
use Espo\Core\Di\MetadataAware;
use Espo\Core\Di\MetadataSetter;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\Helpers\EntityHelper;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\QueryComposer\Util;
use Espo\ORM\QueryComposer\Util as QueryUtil;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\EntityManager;
use Espo\ORM\Entity;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;

/**
 * Checks Where parameters. Throws an exception if anything not allowed is met.
 *
 * @todo Check read access to foreign entity for belongs-to, belongs-to-parent, has-one.
 */
class Checker implements MetadataAware, ConfigAware
{
    use MetadataSetter;
    use ConfigSetter;

    private ?Entity $seed = null;
    /** @var array<string, Entity> */
    private array $foreignSeedMap = [];

    private const TYPE_IN_CATEGORY = 'inCategory';
    private const TYPE_IS_USER_FROM_TEAMS = 'isUserFromTeams';
    private const int MAX_FOREIGN_DEPTH = 4;

    /** @var string[] */
    private $nestingTypeList = [
        Type::OR,
        Type::AND,
        Type::NOT,
        Type::SUBQUERY_IN,
        Type::SUBQUERY_NOT_IN,
    ];

    /** @var string[] */
    private $subQueryTypeList = [
        Type::SUBQUERY_IN,
        Type::SUBQUERY_NOT_IN,
        Type::NOT,
    ];

    /** @var string[] */
    private $linkTypeList = [
        self::TYPE_IN_CATEGORY,
        self::TYPE_IS_USER_FROM_TEAMS,
        Type::IS_LINKED_WITH,
        Type::IS_NOT_LINKED_WITH,
        Type::IS_LINKED_WITH_ALL,
        Type::IS_LINKED_WITH_ANY,
        Type::IS_LINKED_WITH_NONE,
    ];

    /** @var string[] */
    private $linkWithIdsTypeList = [
        self::TYPE_IN_CATEGORY,
        self::TYPE_IS_USER_FROM_TEAMS,
        Type::IS_LINKED_WITH,
        Type::IS_NOT_LINKED_WITH,
        Type::IS_LINKED_WITH_ALL,
    ];

    /** @var string[] */
    private array $columnTypeList = [
        'columnEquals',
        'columnNotEquals',
        'columnLike',
        'columnIn',
        'columnNotIn',
        'columnIsNull',
        'columnIsNotNull',
    ];

    public function __construct(
        private string $entityType,
        private EntityManager $entityManager,
        private Acl $acl,
        private Acl\SystemRestriction $systemRestriction,
        private EntityHelper $entityHelper,
    ) {}

    /**
     * Check.
     *
     * @throws Forbidden
     * @throws BadRequest
     */
    public function check(Item $item, Params $params): void
    {
        $this->checkItem($item, $params);
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function checkItem(Item $item, Params $params): void
    {
        $type = $item->getType();
        $attribute = $item->getAttribute();
        $value = $item->getValue();

        $forbidComplexExpressions = $params->forbidComplexExpressions();
        $checkWherePermission = $params->applyPermissionCheck();

        if ($attribute && str_contains($attribute, '#')) {
            throw new Forbidden("Not allowed character in attribute.");
        }

        if ($forbidComplexExpressions) {
            if (in_array($type, $this->subQueryTypeList)) {
                throw new Forbidden("Sub-queries are forbidden in where.");
            }
        }

        if ($attribute && $forbidComplexExpressions) {
            if (QueryUtil::isComplexExpression($attribute)) {
                throw new Forbidden("Complex expressions are forbidden in where.");
            }
        }

        if ($attribute) {
            $trimmedAttribute = trim($attribute);

            $attributeToCheck = $type === Type::EXPRESSION && str_ends_with($trimmedAttribute, ':') ?
                substr($trimmedAttribute, 0, -1) :
                $trimmedAttribute;

            if (trim($attributeToCheck) === '') {
                throw new BadRequest("Bad attribute in where.");
            }

            $isComplexExpression = QueryUtil::isComplexExpression($attributeToCheck);
            $argumentList = Util::getAllAttributesFromComplexExpression($attributeToCheck);

            foreach ($argumentList as $argument) {
                $this->checkAttributeExistence($argument, $type);

                $this->checkAttributePermission($argument, $type, $value, $checkWherePermission, $isComplexExpression);
            }
        }

        if (in_array($type, $this->nestingTypeList) && is_array($value)) {
            foreach ($value as $subItem) {
                $this->checkItem(Item::fromRaw($subItem), $params);
            }
        }
    }

    /**
     * @throws BadRequest
     */
    private function checkAttributeExistence(string $attribute, string $type): void
    {
        if (str_contains($attribute, '.')) {
            $parts = explode('.', $attribute);

            if (count($parts) !== 2) {
                throw new BadRequest("Invalid attribute path '$attribute' in where.");
            }

            [$link, $foreignAttribute] = $parts;

            if (!$link) {
                throw new BadRequest("Empty relation in path in where.");
            }

            if (!$foreignAttribute) {
                throw new BadRequest("Empty attribute in path in where.");
            }

            if (!$this->getSeed()->hasRelation($link)) {
                return;
            }

            if ($this->getSeed()->getRelationType($link) === RelationType::BELONGS_TO_PARENT) {
                $defs = $this->entityManager->getDefs();
                $entityTypeList = $defs
                    ->tryGetEntity($this->entityType)
                    ?->tryGetField($link)
                    ?->getParam('entityList') ?? [];

                foreach ($entityTypeList as $foreignEntityType) {
                    if (
                        is_string($foreignEntityType) &&
                        $defs->hasEntity($foreignEntityType) &&
                        $this->getForeignSeed($foreignEntityType)->hasAttribute($foreignAttribute)
                    ) {
                        return;
                    }
                }

                throw new BadRequest("Not existing attribute '$attribute' in where.");
            }

            $foreignEntityType = $this->getRelationEntityType($this->getSeed(), $link);

            if (!$foreignEntityType) {
                return;
            }

            if (!$this->getForeignSeed($foreignEntityType)->hasAttribute($foreignAttribute)) {
                throw new BadRequest("Not existing attribute '$attribute' in where.");
            }

            return;
        }

        if (in_array($type, $this->linkTypeList)) {
            if (!$this->getSeed()->hasRelation($attribute)) {
                throw new BadRequest("Not existing relation '$attribute' in where.");
            }

            return;
        }

        if (!$this->getSeed()->hasAttribute($attribute)) {
            throw new BadRequest("Not existing attribute '$attribute' in where.");
        }
    }

    /**
     * @throws Forbidden
     * @throws BadRequest
     */
    private function checkAttributePermission(
        string $attribute,
        string $type,
        mixed $value,
        bool $aclCheck,
        bool $isComplexExpression = false,
    ): void {
        $entityType = $this->entityType;

        $includeMiddleAlways =
            $type === Type::IS_NULL ||
            $type === Type::IS_NOT_NULL ||
            $type === Type::EVER ||
            (
                $value === null &&
                in_array($type, [Type::EQUALS, Type::NOT_EQUALS, Type::ON, Type::NOT_ON], true)
            );

        if (str_contains($attribute, '.')) {
            [$link, $attribute] = explode('.', $attribute);

            $this->checkAttributePermissionWithLink(
                entityType: $entityType,
                aclCheck: $aclCheck,
                link: $link,
                attribute: $attribute,
                includeMiddleAlways: $includeMiddleAlways,
            );

            return;
        }

        if (in_array($type, $this->linkTypeList)) {
            $this->checkLink(
                type: $type,
                entityType: $entityType,
                link: $attribute,
                value: $value,
                aclCheck: $aclCheck,
            );

            return;
        }

        if (in_array($type, $this->columnTypeList, true)) {
            if (!$aclCheck) {
                $this->assertAttributeSystemRead($entityType, $attribute);
            } else if (in_array($attribute, $this->acl->getScopeForbiddenAttributeList($entityType))) {
                throw new Forbidden("Forbidden attribute '$attribute' in where.");
            }

            if (!$this->metadata instanceof Metadata) {
                throw new Forbidden("Cannot verify column where item '$attribute' without metadata.");
            }

            $link = $this->metadata->get(['entityDefs', $entityType, 'fields', $attribute, 'link']);
            $column = $this->metadata->get(['entityDefs', $entityType, 'fields', $attribute, 'column']);

            if (!is_string($link) || $link === '' || !is_string($column) || $column === '') {
                throw new BadRequest("Bad where item 'column'.");
            }

            $this->checkLink(
                type: $type,
                entityType: $entityType,
                link: $link,
                value: null,
                aclCheck: $aclCheck,
            );

            return;
        }

        if (!$aclCheck) {
            $this->assertAttributeSystemRead($entityType, $attribute);
        } elseif (in_array($attribute, $this->acl->getScopeForbiddenAttributeList($entityType))) {
            throw new Forbidden("Forbidden attribute '$attribute' in where.");
        }

        $this->checkPersonNameComponentPermission(
            entityType: $entityType,
            attribute: $attribute,
            aclCheck: $aclCheck,
            includeMiddleAlways: $includeMiddleAlways,
        );

        $this->checkForeignAttributePermission($entityType, $attribute, $aclCheck, $includeMiddleAlways, 0);

        $this->checkCustomWhereAttributePermission($entityType, $attribute, $type, $value, $aclCheck, $isComplexExpression);
    }

    /**
     * Enforces scope, field, link, and target-ID ACL for built-in metadata custom-`where` attributes
     * (and dynamic `RelationshipRole` fields) that query foreign or junction tables without using
     * `AttributeType::FOREIGN` or link where types.
     *
     * @throws Forbidden
     * @throws BadRequest
     */
    private function checkCustomWhereAttributePermission(
        string $entityType,
        string $attribute,
        string $type,
        mixed $value,
        bool $aclCheck,
        bool $isComplexExpression = false,
    ): void {
        $normalizedType = match ($type) {
            Type::ON => Type::EQUALS,
            Type::NOT_ON => Type::NOT_EQUALS,
            Type::EVER => Type::IS_NOT_NULL,
            default => $type,
        };
        $normalizedValue = $type === Type::EVER ? null : $value;

        if ($entityType === 'Contact' && $attribute === 'accountAnyId') {
            $this->assertCustomWhereLinkAccess($entityType, 'accounts', $attribute, $aclCheck);

            if ($isComplexExpression) {
                throw new BadRequest("Complex expressions are not supported for attribute '$attribute' in where.");
            }

            if (
                $normalizedType === Type::IS_NULL ||
                $normalizedType === Type::IS_NOT_NULL ||
                (
                    in_array($normalizedType, [Type::EQUALS, Type::NOT_EQUALS], true) &&
                    $normalizedValue === null
                )
            ) {
                $this->assertCustomWhereLinkAccess($entityType, 'account', $attribute, $aclCheck);

                if (!$aclCheck) {
                    $this->assertAttributeSystemRead($entityType, 'accountId');
                } elseif (in_array('accountId', $this->acl->getScopeForbiddenAttributeList($entityType), true)) {
                    throw new Forbidden("Forbidden attribute '$attribute' in where.");
                }

                return;
            }

            if (in_array($normalizedType, [Type::EQUALS, Type::NOT_EQUALS, Type::IN, Type::NOT_IN], true)) {
                if (($normalizedType === Type::IN || $normalizedType === Type::NOT_IN) && !is_array($normalizedValue)) {
                    throw new BadRequest("Bad where item '$type'.");
                }

                $ids = is_array($normalizedValue) ? $normalizedValue : [$normalizedValue];

                foreach ($ids as $id) {
                    if (!is_string($id)) {
                        throw new BadRequest("Bad where item. Non-string ID.");
                    }

                    $target = $this->entityManager->getEntityById('Account', $id);

                    if (!$target) {
                        throw new Forbidden("Record 'Account' `$id` not found.");
                    }

                    if ($aclCheck && !$this->acl->checkEntityRead($target)) {
                        throw new Forbidden("No access to 'Account' `$id`.");
                    }
                }

                return;
            }

            throw new BadRequest("Unsupported where item type '$type' for attribute '$attribute'.");
        }

        if ($entityType === 'Contact' && $attribute === 'hasPortalUser') {
            $this->assertCustomWhereLinkAccess($entityType, 'portalUser', $attribute, $aclCheck);

            if ($isComplexExpression) {
                throw new BadRequest("Complex expressions are not supported for attribute '$attribute' in where.");
            }

            $this->assertSupportedBoolCustomWhereOperator($type, $normalizedType, $normalizedValue, $attribute);

            return;
        }

        if ($entityType === 'Contact' && $attribute === 'accountIsInactive') {
            $this->assertCustomWhereLinkAccess($entityType, 'accounts', $attribute, $aclCheck);
            $this->assertCustomWhereLinkAccess($entityType, 'account', $attribute, $aclCheck);

            if (!$aclCheck) {
                $this->assertAttributeSystemRead($entityType, 'accountId');
            } elseif (in_array('accountId', $this->acl->getScopeForbiddenAttributeList($entityType), true)) {
                throw new Forbidden("Forbidden attribute '$attribute' in where.");
            }

            if ($isComplexExpression) {
                throw new BadRequest("Complex expressions are not supported for attribute '$attribute' in where.");
            }

            $this->assertSupportedBoolCustomWhereOperator($type, $normalizedType, $normalizedValue, $attribute);

            return;
        }

        if ($entityType === 'Contact' && $attribute === 'title') {
            $this->assertCustomWhereLinkAccess($entityType, 'accounts', $attribute, $aclCheck);

            if ($isComplexExpression) {
                throw new BadRequest("Complex expressions are not supported for attribute '$attribute' in where.");
            }

            $this->assertSupportedMiddleRoleCustomWhereOperator($type, $normalizedType, $normalizedValue, $attribute, false);

            return;
        }

        if ($entityType === User::ENTITY_TYPE && $attribute === 'position') {
            $this->assertCustomWhereLinkAccess($entityType, 'teams', $attribute, $aclCheck);

            if ($isComplexExpression) {
                throw new BadRequest("Complex expressions are not supported for attribute '$attribute' in where.");
            }

            $this->assertSupportedMiddleRoleCustomWhereOperator($type, $normalizedType, $normalizedValue, $attribute, false);

            return;
        }

        if (($entityType === 'Meeting' || $entityType === 'Call') && $attribute === 'acceptanceStatus') {
            $anyAllowed = false;

            foreach (['contacts', 'leads', 'users'] as $attendeeLink) {
                if ($this->canAccessCustomWhereLink($entityType, $attendeeLink, $aclCheck)) {
                    $anyAllowed = true;

                    break;
                }
            }

            if (!$anyAllowed) {
                throw new Forbidden("Forbidden attribute '$attribute' in where.");
            }

            if ($isComplexExpression) {
                throw new BadRequest("Complex expressions are not supported for attribute '$attribute' in where.");
            }

            if (
                !in_array($normalizedType, [Type::EQUALS, Type::NOT_EQUALS, Type::IN, Type::NOT_IN], true) ||
                $normalizedValue === null
            ) {
                throw new BadRequest("Unsupported where item type '$type' for attribute '$attribute'.");
            }

            if (($normalizedType === Type::IN || $normalizedType === Type::NOT_IN) && !is_array($normalizedValue)) {
                throw new BadRequest("Bad where item '$type'.");
            }

            return;
        }

        $roleLink = $this->resolveRelationshipRoleLink($entityType, $attribute);

        if ($roleLink !== null) {
            $this->assertCustomWhereLinkAccess($entityType, $roleLink, $attribute, $aclCheck);

            if ($isComplexExpression) {
                throw new BadRequest("Complex expressions are not supported for attribute '$attribute' in where.");
            }

            $this->assertSupportedMiddleRoleCustomWhereOperator($type, $normalizedType, $normalizedValue, $attribute, true);
        }
    }

    /**
     * @throws BadRequest
     */
    private function assertSupportedBoolCustomWhereOperator(
        string $originalType,
        string $normalizedType,
        mixed $value,
        string $attribute,
    ): void {
        if ($normalizedType === Type::IS_TRUE || $normalizedType === Type::IS_FALSE) {
            return;
        }

        if (
            ($normalizedType === Type::EQUALS || $normalizedType === Type::NOT_EQUALS) &&
            is_bool($value)
        ) {
            return;
        }

        throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
    }

    /**
     * @throws BadRequest
     */
    private function assertSupportedMiddleRoleCustomWhereOperator(
        string $originalType,
        string $normalizedType,
        mixed $value,
        string $attribute,
        bool $allowIn,
    ): void {
        if ($normalizedType === Type::IS_NULL || $normalizedType === Type::IS_NOT_NULL) {
            return;
        }

        if ($normalizedType === Type::EQUALS || $normalizedType === Type::NOT_EQUALS) {
            if (is_array($value) && !$allowIn) {
                throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
            }

            return;
        }

        if ($normalizedType === Type::IN || $normalizedType === Type::NOT_IN) {
            if (!$allowIn) {
                throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
            }

            if (!is_array($value)) {
                throw new BadRequest("Bad where item '$originalType'.");
            }

            return;
        }

        if (
            in_array($normalizedType, [
                Type::LIKE,
                Type::NOT_LIKE,
                Type::STARTS_WITH,
                Type::ENDS_WITH,
                Type::CONTAINS,
                Type::NOT_CONTAINS,
            ], true)
        ) {
            if (!is_string($value)) {
                throw new BadRequest("Bad where item '$originalType'.");
            }

            return;
        }

        throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
    }

    private function resolveRelationshipRoleLink(string $entityType, string $attribute): ?string
    {
        /** @var ?Metadata $metadata */
        $metadata = $this->metadata;

        $converterClass = $metadata?->get(['entityDefs', $entityType, 'fields', $attribute, 'converterClassName']);

        if ($converterClass === RelationshipRole::class) {
            $converterData = $metadata?->get(['entityDefs', $entityType, 'fields', $attribute, 'converterData']);
            $link = is_array($converterData) ? ($converterData['link'] ?? null) : null;

            return is_string($link) && $link !== '' ? $link : null;
        }

        $fieldDefs = $this->entityManager
            ->getDefs()
            ->tryGetEntity($entityType)
            ?->tryGetField($attribute);

        if ($fieldDefs?->getParam('converterClassName') === RelationshipRole::class) {
            $converterData = $fieldDefs->getParam('converterData');
            $link = is_array($converterData) ? ($converterData['link'] ?? null) : null;

            return is_string($link) && $link !== '' ? $link : null;
        }

        if ($entityType === 'Opportunity' && $attribute === 'contactRole') {
            return 'contacts';
        }

        if ($entityType === 'Contact' && $attribute === 'opportunityRole') {
            return 'opportunities';
        }

        return null;
    }

    /**
     * @throws Forbidden
     */
    private function assertCustomWhereLinkAccess(
        string $entityType,
        string $link,
        string $attribute,
        bool $aclCheck,
    ): void {
        if (!$this->canAccessCustomWhereLink($entityType, $link, $aclCheck)) {
            throw new Forbidden("Forbidden attribute '$attribute' in where.");
        }
    }

    private function canAccessCustomWhereLink(string $entityType, string $link, bool $aclCheck): bool
    {
        $seed = $this->getSeed();

        if (!$seed->hasRelation($link)) {
            return false;
        }

        $foreignEntityType = $this->getRelationEntityType($seed, $link);

        if (!$foreignEntityType) {
            return false;
        }

        if ($aclCheck) {
            return !in_array($link, $this->acl->getScopeForbiddenFieldList($entityType), true) &&
                !in_array($link, $this->acl->getScopeForbiddenLinkList($entityType), true) &&
                $this->checkScopeRead($foreignEntityType);
        }

        return $this->systemRestriction->checkLinkRead($entityType, $link) &&
            $this->systemRestriction->checkFieldRead($entityType, $link);
    }

    /**
     * @throws Forbidden
     * @throws BadRequest
     */
    private function checkForeignAttributePermission(
        string $entityType,
        string $attribute,
        bool $aclCheck,
        bool $includeMiddleAlways = false,
        int $depth = 0,
    ): void {
        $attrDefs = $this->entityManager
            ->getDefs()
            ->tryGetEntity($entityType)
            ?->tryGetAttribute($attribute);

        $attrType = $attrDefs?->getType();
        $relation = $attrDefs?->getParam(AttributeParam::RELATION);
        $foreign = $attrDefs?->getParam(AttributeParam::FOREIGN);

        if ($attrType === null && $entityType === $this->entityType) {
            $seed = $this->getSeed();
            $attrType = $seed->getAttributeType($attribute);

            if ($seed instanceof BaseEntity) {
                if (!is_string($relation) || $relation === '') {
                    $relation = $seed->getAttributeParam($attribute, AttributeParam::RELATION);
                }

                if ($foreign === null) {
                    $foreign = $seed->getAttributeParam($attribute, AttributeParam::FOREIGN);
                }
            }
        }

        if ($attrType !== AttributeType::FOREIGN) {
            return;
        }

        if ($depth >= self::MAX_FOREIGN_DEPTH) {
            throw new Forbidden("Forbidden foreign attribute '$attribute' in where.");
        }

        if (!is_string($relation) || $relation === '') {
            throw new Forbidden("Bad foreign attribute '$attribute' in where.");
        }

        // Built-in curated projection User.auth2FA (onlyAdmin) reads UserData.auth2FA while User.userData
        // remains forbidden even for Admins so UserData.auth2FATotpSecret cannot be traversed directly.
        if (
            $entityType === User::ENTITY_TYPE &&
            $attribute === 'auth2FA' &&
            $relation === 'userData' &&
            $foreign === 'auth2FA'
        ) {
            $seed = $entityType === $this->entityType ? $this->getSeed() : $this->getForeignSeed($entityType);
            $foreignEntityType = $this->getRelationEntityType($seed, $relation);

            if (!$foreignEntityType) {
                throw new Forbidden("Bad relation '$relation' in where.");
            }

            if (!$aclCheck) {
                $this->assertAttributeRead($foreignEntityType, $foreign, $relation);

                return;
            }

            if (!$this->checkScopeRead($foreignEntityType)) {
                throw new Forbidden("Forbidden relation '$relation' in where.");
            }

            if (in_array($foreign, $this->acl->getScopeForbiddenAttributeList($foreignEntityType), true)) {
                throw new Forbidden("Forbidden attribute '$relation.$foreign' in where.");
            }

            return;
        }

        $foreignAttrList = [];

        if (is_array($foreign)) {
            foreach ($foreign as $part) {
                if ($part === ' ') {
                    continue;
                }

                if (!is_string($part) || $part === '') {
                    throw new Forbidden("Bad foreign attribute '$attribute' in where.");
                }

                $foreignAttrList[] = $part;
            }
        } elseif (is_string($foreign) && $foreign !== '') {
            $foreignAttrList[] = $foreign;
        }

        if ($foreignAttrList === []) {
            throw new Forbidden("Bad foreign attribute '$attribute' in where.");
        }

        foreach ($foreignAttrList as $foreignAttr) {
            $this->checkAttributePermissionWithLink(
                entityType: $entityType,
                aclCheck: $aclCheck,
                link: $relation,
                attribute: $foreignAttr,
                includeMiddleAlways: $includeMiddleAlways,
                depth: $depth,
            );
        }
    }

    /**
     * @throws Forbidden
     */
    private function checkPersonNameComponentPermission(
        string $entityType,
        string $attribute,
        bool $aclCheck,
        bool $includeMiddleAlways = false,
        ?string $link = null,
    ): void {
        if (!$this->isPersonNameField($entityType, $attribute)) {
            return;
        }

        $ucName = ucfirst($attribute);
        $partList = ['first' . $ucName, 'last' . $ucName];
        $middleAttr = 'middle' . $ucName;

        $includeMiddle = $includeMiddleAlways;

        if (!$includeMiddle) {
            /** @var ?Config $config */
            $config = $this->config;
            $format = $config?->get('personNameFormat');

            if ($format === 'firstMiddleLast' || $format === 'lastFirstMiddle') {
                $includeMiddle = true;
            }
        }

        if (!$includeMiddle) {
            $attrDefs = $this->entityManager
                ->getDefs()
                ->tryGetEntity($entityType)
                ?->tryGetAttribute($attribute);

            if ($attrDefs !== null) {
                foreach (['select', 'selectForeign'] as $paramName) {
                    $paramValue = $attrDefs->getParam($paramName);

                    if ($this->expressionParamContainsToken($paramValue, $middleAttr)) {
                        $includeMiddle = true;

                        break;
                    }
                }
            }
        }

        if ($includeMiddle) {
            $partList[] = $middleAttr;
        }

        $label = $link !== null ? "$link.$attribute" : $attribute;

        if (!$aclCheck) {
            foreach ($partList as $part) {
                if ($link !== null) {
                    $this->assertAttributeRead($entityType, $part, $link);
                } else {
                    $this->assertAttributeSystemRead($entityType, $part);
                }

                $this->assertFieldSystemRead($entityType, $part);
            }

            return;
        }

        $forbiddenAttrList = $this->acl->getScopeForbiddenAttributeList($entityType);
        $forbiddenFieldList = $this->acl->getScopeForbiddenFieldList($entityType);

        foreach ($partList as $part) {
            if (
                in_array($part, $forbiddenAttrList, true) ||
                in_array($part, $forbiddenFieldList, true)
            ) {
                throw new Forbidden("Forbidden attribute '$label' in where.");
            }
        }
    }

    private function isPersonNameField(string $entityType, string $field): bool
    {
        $fieldType = $this->entityManager
            ->getDefs()
            ->tryGetEntity($entityType)
            ?->tryGetField($field)
            ?->getType();

        if ($fieldType === FieldType::PERSON_NAME) {
            return true;
        }

        if ($fieldType !== null) {
            return false;
        }

        /** @var ?Metadata $metadata */
        $metadata = $this->metadata;

        return $metadata?->get(['entityDefs', $entityType, 'fields', $field, 'type']) === FieldType::PERSON_NAME;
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
     * @throws Forbidden
     * @throws BadRequest
     */
    private function checkAttributePermissionWithLink(
        string $entityType,
        bool $aclCheck,
        string $link,
        string $attribute,
        bool $includeMiddleAlways = false,
        int $depth = 0,
    ): void {

        if (!$link) {
            throw new BadRequest("Empty relation in path in where.");
        }

        if (!$attribute) {
            throw new BadRequest("Empty attribute in path in where.");
        }

        $seed = $entityType === $this->entityType
            ? $this->getSeed()
            : $this->getForeignSeed($entityType);

        if (!$seed->hasRelation($link)) {
            // TODO allow alias
            throw new Forbidden("Bad relation '$link' in where.");
        }

        $foreignEntityType = $this->getRelationEntityType($seed, $link);

        if (!$aclCheck) {
            $this->assertLinkSystemRead($entityType, $link);
            $this->assertFieldSystemRead($entityType, $link);

            if ($seed->getRelationType($link) === RelationType::BELONGS_TO_PARENT) {
                $entityTypeList = $this->entityManager
                    ->getDefs()
                    ->tryGetEntity($entityType)
                    ?->tryGetField($link)
                    ?->getParam('entityList') ?? [];

                if ($entityTypeList === []) {
                    throw new Forbidden("Bad relation '$link' in where.");
                }

                foreach ($entityTypeList as $foreignEntityType) {
                    $this->assertAttributeRead($foreignEntityType, $attribute, $link);
                    $this->checkPersonNameComponentPermission($foreignEntityType, $attribute, false, $includeMiddleAlways, $link);
                    $this->checkForeignAttributePermission($foreignEntityType, $attribute, false, $includeMiddleAlways, $depth + 1);
                }

                return;
            }

            if (!$foreignEntityType) {
                throw new Forbidden("Bad relation '$link' in where.");
            }

            $this->assertAttributeRead($foreignEntityType, $attribute, $link);
            $this->checkPersonNameComponentPermission($foreignEntityType, $attribute, false, $includeMiddleAlways, $link);
            $this->checkForeignAttributePermission($foreignEntityType, $attribute, false, $includeMiddleAlways, $depth + 1);

            return;
        }

        if (!$foreignEntityType) {
            throw new Forbidden("Bad relation '$link' in where.");
        }

        if (
            in_array($link, $this->acl->getScopeForbiddenFieldList($entityType)) ||
            !$this->checkScopeRead($foreignEntityType) ||
            in_array($link, $this->acl->getScopeForbiddenLinkList($entityType))
        ) {
            throw new Forbidden("Forbidden relation '$link' in where.");
        }

        if (in_array($attribute, $this->acl->getScopeForbiddenAttributeList($foreignEntityType))) {
            throw new Forbidden("Forbidden attribute '$link.$attribute' in where.");
        }

        $this->checkPersonNameComponentPermission($foreignEntityType, $attribute, true, $includeMiddleAlways, $link);
        $this->checkForeignAttributePermission($foreignEntityType, $attribute, true, $includeMiddleAlways, $depth + 1);
    }

    private function getSeed(): Entity
    {
        $this->seed ??= $this->entityManager->getNewEntity($this->entityType);

        return $this->seed;
    }

    private function getForeignSeed(string $entityType): Entity
    {
        $this->foreignSeedMap[$entityType] ??= $this->entityManager->getNewEntity($entityType);

        return $this->foreignSeedMap[$entityType];
    }

    private function getRelationEntityType(Entity $entity, string $relation): ?string
    {
        return $this->entityHelper->getRelationEntityType($entity, $relation);
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function checkLink(
        string $type,
        string $entityType,
        string $link,
        mixed $value,
        bool $aclCheck,
    ): void {

        if (!$this->getSeed()->hasRelation($link)) {
            throw new Forbidden("Bad relation '$link' in where.");
        }

        $foreignEntityType = $this->getRelationEntityType($this->getSeed(), $link);

        if (!$foreignEntityType) {
            throw new Forbidden("Bad relation '$link' in where, no foreign entity type.");
        }

        $linkForeignEntityType = $foreignEntityType;

        if ($type === self::TYPE_IS_USER_FROM_TEAMS) {
            if ($linkForeignEntityType !== User::ENTITY_TYPE) {
                throw new Forbidden("Bad relation '$link' in where.");
            }

            $foreignEntityType = Team::ENTITY_TYPE;
        }

        if ($aclCheck) {
            if (
                in_array($link, $this->acl->getScopeForbiddenFieldList($entityType)) ||
                !$this->checkScopeRead($linkForeignEntityType) ||
                (
                    $foreignEntityType !== $linkForeignEntityType &&
                    !$this->checkScopeRead($foreignEntityType)
                ) ||
                in_array($link, $this->acl->getScopeForbiddenLinkList($entityType))
            ) {
                throw new Forbidden("Forbidden link '$link' in where.");
            }

            if (
                $type === self::TYPE_IS_USER_FROM_TEAMS &&
                (
                    in_array('teams', $this->acl->getScopeForbiddenFieldList(User::ENTITY_TYPE), true) ||
                    in_array('teams', $this->acl->getScopeForbiddenLinkList(User::ENTITY_TYPE), true) ||
                    in_array('users', $this->acl->getScopeForbiddenLinkList(Team::ENTITY_TYPE), true)
                )
            ) {
                throw new Forbidden("Forbidden link '$link' in where.");
            }
        } else {
            $this->assertLinkSystemRead($entityType, $link);
            $this->assertFieldSystemRead($entityType, $link);
        }

        if (!in_array($type, $this->linkWithIdsTypeList)) {
            return;
        }

        if ($value === null) {
            return;
        }

        if (!is_array($value)) {
            $value = [$value];
        }

        foreach ($value as $it) {
            if (!is_string($it)) {
                throw new BadRequest("Bad where item. Non-string ID.");
            }
        }

        // @todo Use the Select Builder instead. Check the result count equal the input IDs count.

        foreach ($value as $id) {
            $entity = $this->entityManager->getEntityById($foreignEntityType, $id);

            if (!$entity) {
                throw new Forbidden("Record '$foreignEntityType' `$id` not found.");
            }

            if ($aclCheck && !$this->acl->checkEntityRead($entity)) {
                throw new Forbidden("No access to '$foreignEntityType' `$id`.");
            }
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertLinkSystemRead(string $entityType, string $link): void
    {
        if (!$this->systemRestriction->checkLinkRead($entityType, $link)) {
            throw new Forbidden("System restricted link '$link' in where.");
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertFieldSystemRead(string $entityType, string $field): void
    {
        if (!$this->systemRestriction->checkFieldRead($entityType, $field)) {
            throw new Forbidden("System restricted field '$field' in where.");
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertAttributeSystemRead(string $entityType, string $attribute): void
    {
        if (!$this->systemRestriction->checkAttributeRead($entityType, $attribute)) {
            throw new Forbidden("System restricted attribute '$attribute' in where.");
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertAttributeRead(string $entityType, string $attribute, string $link): void
    {
        if (!$this->systemRestriction->checkAttributeRead($entityType, $attribute)) {
            throw new Forbidden("System restricted attribute '$link.$attribute' in where.");
        }
    }

    private function checkScopeRead(string $scope): bool
    {
        try {
            return $this->acl->checkScope($scope, Table::ACTION_READ);
        } catch (NotImplemented) {
            return false;
        }
    }
}
