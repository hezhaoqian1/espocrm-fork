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

use DateTimeZone;
use Espo\Classes\FieldConverters\RelationshipRole;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\Di\InjectableFactorySetter;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Field\DateTime;
use Espo\Core\Select\Where\Item\Data;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Select\Where\ItemConverters\InCategory;
use Espo\Core\Select\Helpers\RandomStringGenerator;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\ArrayValue;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Defs as ORMDefs;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Join;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Part\WhereItem as WhereClauseItem;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;

use Exception;
use RuntimeException;

/**
 * Converts a where item to a where clause (for ORM).
 */
class ItemGeneralConverter implements ItemConverter, InjectableFactoryAware
{
    use InjectableFactorySetter;

    private bool $applyAccessControl = false;

    public function __construct(
        private string $entityType,
        private User $user,
        private DateTimeItemTransformer $dateTimeItemTransformer,
        private Scanner $scanner,
        private ItemConverterFactory $itemConverterFactory,
        private RandomStringGenerator $randomStringGenerator,
        private ORMDefs $ormDefs,
        private Config $config,
        private Metadata $metadata,
        private Config\ApplicationConfig $applicationConfig,
        private ?ForeignAccessControlProvider $foreignAccessControlProvider = null,
    ) {}

    public function setApplyAccessControl(bool $applyAccessControl): void
    {
        $this->applyAccessControl = $applyAccessControl;
    }

    public function isApplyAccessControl(): bool
    {
        return $this->applyAccessControl;
    }

    /**
     * @throws BadRequest
     */
    public function convert(SelectBuilder $queryBuilder, Item $item): WhereClauseItem
    {
        $type = $item->getType();
        $value = $item->getValue();
        $attribute = $item->getAttribute();
        $data = $item->getData();

        if ($attribute !== null) {
            $attribute = trim($attribute);
        }

        if ($data instanceof Item\Data\DateTime) {
            return $this->convert(
                $queryBuilder,
                $this->dateTimeItemTransformer->transform($item)
            );
        }

        if (!$type) {
            throw new BadRequest("Bad where item. No 'type'.");
        }

        if (
            $attribute &&
            $this->itemConverterFactory->has($this->entityType, $attribute, $type)
        ) {

            $converter = $this->itemConverterFactory->create(
                $this->entityType,
                $attribute,
                $type,
                $this->user
            );

            if ($converter instanceof InCategory) {
                $converter->setApplyAccessControl($this->applyAccessControl);
            }

            return $converter->convert($queryBuilder, $item);
        }

        switch ($type) {
            case Type::OR:
            case Type::AND:
                return WhereClause::fromRaw($this->groupProcessAndOr($queryBuilder, $type, $value));

            case Type::NOT:
            case Type::SUBQUERY_NOT_IN:
            case Type::SUBQUERY_IN:
                return WhereClause::fromRaw($this->groupProcessSubQuery($type, $value));
        }

        if (!$attribute) {
            throw new BadRequest("Bad where item. No 'attribute'.");
        }

        switch ($type) {
            // @todo Revise. Maybe to use regular like, in, etc. types?
            case 'columnLike':
            case 'columnIn':
            case 'columnNotIn':
            case 'columnIsNull':
            case 'columnIsNotNull':
            case 'columnEquals':
            case 'columnNotEquals':
                return WhereClause::fromRaw($this->groupProcessColumn($type, $attribute, $value));

            case Type::ARRAY_ANY_OF:
            case Type::ARRAY_NONE_OF:
            case Type::ARRAY_IS_EMPTY:
            case Type::ARRAY_ALL_OF:
            case Type::ARRAY_IS_NOT_EMPTY:
                return WhereClause::fromRaw($this->groupProcessArray($queryBuilder, $type, $attribute, $value));
        }

        if ($this->applyAccessControl && !$this->user->isSystem()) {
            $customWhere = $this->tryConvertAccessControlledCustomWhere($type, $attribute, $value);

            if ($customWhere !== null) {
                return WhereClause::fromRaw($customWhere);
            }
        }

        if ($type === Type::IN) {
            return WhereClause::fromRaw($this->processIn($attribute, $value));
        }

        if ($type === Type::NOT_IN) {
            return WhereClause::fromRaw($this->processNotIn($attribute, $value));
        }

        if ($type === Type::IS_LINKED_WITH) {
            return WhereClause::fromRaw($this->processLinkedWith($attribute, $value));
        }

        if ($type === Type::IS_NOT_LINKED_WITH) {
            return WhereClause::fromRaw($this->processNotLinkedWith($queryBuilder, $attribute, $value));
        }

        if ($type === Type::IS_LINKED_WITH_ALL) {
            return WhereClause::fromRaw($this->processLinkedWithAll($attribute, $value));
        }

        if ($type === Type::IS_LINKED_WITH_ANY) {
            return WhereClause::fromRaw($this->processIsLinked($attribute));
        }

        if ($type === Type::IS_LINKED_WITH_NONE) {
            return WhereClause::fromRaw($this->processIsNotLinked($attribute));
        }

        if ($type === Type::EXPRESSION) {
            return WhereClause::fromRaw($this->processExpression($attribute));
        }

        if ($type === Type::EQUALS) {
            return WhereClause::fromRaw($this->processEquals($attribute, $value));
        }

        if ($type === Type::NOT_EQUALS) {
            return WhereClause::fromRaw($this->processNotEquals($attribute, $value));
        }

        if ($type === Type::ON) {
            return WhereClause::fromRaw($this->processOn($attribute, $value));
        }

        if ($type === Type::NOT_ON) {
            return WhereClause::fromRaw($this->processNotOn($attribute, $value));
        }

        if ($type === Type::EVER) {
            return WhereClause::fromRaw($this->processEver($attribute));
        }

        if ($type === Type::TODAY) {
            return WhereClause::fromRaw($this->processToday($attribute, $item->getData()));
        }

        if ($type === Type::PAST) {
            return WhereClause::fromRaw($this->processPast($attribute, $item->getData()));
        }

        if ($type === Type::FUTURE) {
            return WhereClause::fromRaw($this->processFuture($attribute, $item->getData()));
        }

        if ($type === Type::LAST_SEVEN_DAYS) {
            return WhereClause::fromRaw($this->processLastSevenDays($attribute, $item->getData()));
        }

        if ($type === Type::LAST_X_DAYS) {
            return WhereClause::fromRaw($this->processLastXDays($attribute, $value, $item->getData()));
        }

        if ($type === Type::NEXT_X_DAYS) {
            return WhereClause::fromRaw($this->processNextXDays($attribute, $value, $item->getData()));
        }

        if ($type === Type::OLDER_THAN_X_DAYS) {
            return WhereClause::fromRaw($this->processOlderThanXDays($attribute, $value, $item->getData()));
        }

        if ($type === Type::AFTER_X_DAYS) {
            return WhereClause::fromRaw($this->processAfterXDays($attribute, $value, $item->getData()));
        }

        if ($type === Type::CURRENT_MONTH) {
            return WhereClause::fromRaw($this->processCurrentMonth($attribute, $item->getData()));
        }

        if ($type === Type::LAST_MONTH) {
            return WhereClause::fromRaw($this->processLastMonth($attribute, $item->getData()));
        }

        if ($type === Type::NEXT_MONTH) {
            return WhereClause::fromRaw($this->processNextMonth($attribute, $item->getData()));
        }

        if ($type === Type::CURRENT_QUARTER) {
            return WhereClause::fromRaw($this->processCurrentQuarter($attribute, $item->getData()));
        }

        if ($type === Type::LAST_QUARTER) {
            return WhereClause::fromRaw($this->processLastQuarter($attribute, $item->getData()));
        }

        if ($type === Type::CURRENT_YEAR) {
            return WhereClause::fromRaw($this->processCurrentYear($attribute, $item->getData()));
        }

        if ($type === Type::LAST_YEAR) {
            return WhereClause::fromRaw($this->processLastYear($attribute, $item->getData()));
        }

        if ($type === Type::CURRENT_FISCAL_YEAR) {
            return WhereClause::fromRaw($this->processCurrentFiscalYear($attribute, $item->getData()));
        }

        if ($type === Type::LAST_FISCAL_YEAR) {
            return WhereClause::fromRaw($this->processLastFiscalYear($attribute, $item->getData()));
        }

        if ($type === Type::CURRENT_FISCAL_QUARTER) {
            return WhereClause::fromRaw($this->processCurrentFiscalQuarter($attribute, $item->getData()));
        }

        if ($type === Type::LAST_FISCAL_QUARTER) {
            return WhereClause::fromRaw($this->processLastFiscalQuarter($attribute, $item->getData()));
        }

        if ($type === Type::BEFORE) {
            return WhereClause::fromRaw($this->processBefore($attribute, $value));
        }

        if ($type === Type::AFTER) {
            return WhereClause::fromRaw($this->processAfter($attribute, $value));
        }

        if ($type === Type::BETWEEN) {
            return WhereClause::fromRaw($this->processBetween($attribute, $value));
        }

        if ($type === Type::LIKE) {
            return WhereClause::fromRaw($this->processLike($attribute, $value));
        }

        if ($type === Type::NOT_LIKE) {
            return WhereClause::fromRaw($this->processNotLike($attribute, $value));
        }

        if ($type === Type::IS_NULL) {
            return WhereClause::fromRaw($this->processIsNull($attribute));
        }

        if ($type === Type::NONE) {
            return WhereClause::fromRaw($this->processNone());
        }

        if ($type === Type::ANY) {
            return WhereClause::fromRaw($this->processAny());
        }

        if ($type === Type::IS_NOT_NULL) {
            return WhereClause::fromRaw($this->processIsNotNull($attribute));
        }

        if ($type === Type::IS_TRUE) {
            return WhereClause::fromRaw($this->processIsTrue($attribute));
        }

        if ($type === Type::IS_FALSE) {
            return WhereClause::fromRaw($this->processIsFalse($attribute));
        }

        if ($type === Type::STARTS_WITH) {
            return WhereClause::fromRaw($this->processStartsWith($attribute, $value));
        }

        if ($type === Type::ENDS_WITH) {
            return WhereClause::fromRaw($this->processEndsWith($attribute, $value));
        }

        if ($type === Type::CONTAINS) {
            return WhereClause::fromRaw($this->processContains($attribute, $value));
        }

        if ($type === Type::NOT_CONTAINS) {
            return WhereClause::fromRaw($this->processNotContains($attribute, $value));
        }

        if ($type === Type::GREATER_THAN) {
            return WhereClause::fromRaw($this->processGreaterThan($attribute, $value));
        }

        if ($type === Type::LESS_THAN) {
            return WhereClause::fromRaw($this->processLessThan($attribute, $value));
        }

        if ($type === Type::GREATER_THAN_OR_EQUALS) {
            return WhereClause::fromRaw($this->processGreaterThanOrEquals($attribute, $value));
        }

        if ($type === Type::LESS_THAN_OR_EQUALS) {
            return WhereClause::fromRaw($this->processLessThanOrEquals($attribute, $value));
        }

        if (!$this->itemConverterFactory->hasForType($type)) {
            throw new BadRequest("Unknown where item type '$type'.");
        }

        $converter = $this->itemConverterFactory->createForType($type, $this->entityType, $this->user);

        if ($converter instanceof InCategory) {
            $converter->setApplyAccessControl($this->applyAccessControl);
        }

        return $converter->convert($queryBuilder, $item);
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function groupProcessAndOr(SelectBuilder $queryBuilder, string $type, $value): array
    {
        if (!is_array($value)) {
            throw new BadRequest("Bad where item.");
        }

        $whereClause = [];

        foreach ($value as $item) {
            $subPart = $this->convert($queryBuilder, Item::fromRaw($item))->getRaw();

            foreach ($subPart as $left => $right) {
                $isEmptyLogicalGroup = is_array($right) && $right === [] &&
                    (is_int($left) || in_array(strtoupper($left), ['AND', 'OR', 'NOT'], true));

                if (!$isEmptyLogicalGroup) {
                    $whereClause[] = [
                        $left => $right,
                    ];
                }
            }
        }

        return [
            strtoupper($type) => $whereClause,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function groupProcessSubQuery(string $type, $value): array
    {
        if (!is_array($value)) {
            throw new BadRequest("Bad where item.");
        }

        $sqQueryBuilder = SelectBuilder::create()
            ->from($this->entityType);

        $whereItem = Item::fromRaw([
            'type' => Type::AND,
            'value' => $value,
        ]);

        $whereClause = $this->convert($sqQueryBuilder, $whereItem)->getRaw();

        if ($this->applyAccessControl && !$this->user->isSystem()) {
            $this->scanner->apply(
                $sqQueryBuilder,
                $whereItem,
                fn (string $entityType, string $link): ?array => $this->resolveForeignJoinConditions($entityType, $link),
            );
        } else {
            $this->scanner->apply($sqQueryBuilder, $whereItem);
        }

        $rawParams = $sqQueryBuilder->build()->getRaw();

        $key = $type === Type::SUBQUERY_IN ? 'id=s' : 'id!=s';

        $subQueryRaw = [
            'select' => [Attribute::ID],
            'from' => $this->entityType,
            'whereClause' => $whereClause,
            'leftJoins' => $rawParams['leftJoins'] ?? [],
            'joins' => $rawParams['joins'] ?? [],
        ];

        if (!empty($rawParams['fromAlias'])) {
            $subQueryRaw['fromAlias'] = $rawParams['fromAlias'];
        }

        return [
            $key => Select::fromRaw($subQueryRaw),
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function groupProcessColumn(
        string $type,
        string $attribute,
        mixed $value
    ): array {

        $link = $this->metadata->get(['entityDefs', $this->entityType, 'fields', $attribute, 'link']);
        $column = $this->metadata->get(['entityDefs', $this->entityType, 'fields', $attribute, 'column']);

        if (!$column || !$link) {
            throw new BadRequest("Bad where item 'column'.");
        }

        $subQueryBuilder = SelectBuilder::create()
            ->from($this->entityType)
            ->select(Attribute::ID);

        $joinConditions = $this->resolveForeignJoinConditions($this->entityType, $link);

        if ($joinConditions !== null) {
            $subQueryBuilder->leftJoin($link, null, $joinConditions);
        } else {
            $subQueryBuilder->leftJoin($link);
        }

        $alias = $link;
        $expr = "{$alias}Middle.$column";

        if ($type === 'columnLike') {
            $where = [$expr . '*' => $value];
        } else if ($type === 'columnIn') {
            $where = [$expr . '=' => $value];
        } else if ($type === 'columnEquals') {
            $where = [$expr . '=' => $value];
        } else if ($type === 'columnNotEquals') {
            $where = [$expr . '!=' => $value];
        } else if ($type === 'columnNotIn') {
            $where = [$expr . '!=' => $value];
        } else if ($type === 'columnIsNull') {
            $where = [$expr . '=' => null];
        } else if ($type === 'columnIsNotNull') {
            $where = [$expr . '!=' => null];
        } else {
            throw new BadRequest("Bad where item 'column'.");
        }

        return Cond::in(
            Cond::column(Attribute::ID),
            $subQueryBuilder
                ->where($where)
                ->build()
        )->getRaw();
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function groupProcessArray(
        SelectBuilder $queryBuilder,
        string $type,
        string $attribute,
        $value
    ): array {

        $arrayAttribute = $attribute;
        $arrayEntityType = $this->entityType;
        $idPart = Attribute::ID;

        $isForeign = str_contains($attribute, '.');

        $isForeignType = false;

        $entityDefs = $this->ormDefs->getEntity($this->entityType);

        if (!$isForeign) {
            $isForeignType = $entityDefs->getAttribute($attribute)->getType() === Entity::FOREIGN;
            $isForeign = $isForeignType;
        }

        if ($isForeign) {
            if ($isForeignType) {
                $arrayLink = $entityDefs->getAttribute($attribute)->getParam(AttributeParam::RELATION);
                $arrayAttribute = $entityDefs->getAttribute($attribute)->getParam(AttributeParam::FOREIGN);
            } else {
                [$arrayLink, $arrayAttribute] = explode('.', $attribute);
                $arrayLink = trim($arrayLink);
                $arrayAttribute = trim($arrayAttribute);
            }

            if (!$arrayLink || !$arrayAttribute) {
                throw new BadRequest("Bad where item.");
            }

            $relationDefs = $entityDefs->getRelation($arrayLink);
            $arrayEntityType = $relationDefs->getForeignEntityType();
            $arrayAlias = "{$arrayLink}ArrayFilter{$this->randomStringGenerator->generate()}";
            $idPart = "$arrayAlias.id";

            $joinConditions = $this->resolveForeignJoinConditions($this->entityType, $arrayLink);

            $isManyRelation = in_array($relationDefs->getType(), [
                Entity::MANY_MANY,
                Entity::HAS_MANY,
                Entity::HAS_CHILDREN,
            ], true);

            // For 1:N foreign relations, row-level LEFT JOIN + NOT EXISTS evaluates per related
            // row (returning a parent whenever ANY other related row lacks the value). Emit
            // set-level negation instead so ACL-filtered related rows are checked across the
            // entire relation without row fan-out.
            if ($isManyRelation && ($type === Type::ARRAY_NONE_OF || $type === Type::ARRAY_IS_EMPTY)) {
                if ($type === Type::ARRAY_NONE_OF && !$value && !is_array($value)) {
                    throw new BadRequest("Bad where item 'array'. No value.");
                }

                $arrayValueWhere = [
                    'entityType' => $arrayEntityType,
                    'attribute' => $arrayAttribute,
                ];

                if ($type === Type::ARRAY_NONE_OF) {
                    $arrayValueWhere['value'] = $value;
                }

                $arrayValueSubQuery = SelectBuilder::create()
                    ->select('entityId')
                    ->from(ArrayValue::ENTITY_TYPE)
                    ->where($arrayValueWhere)
                    ->build();

                $matchingParentsQuery = SelectBuilder::create()
                    ->select(Attribute::ID)
                    ->from($this->entityType);

                if ($joinConditions !== null) {
                    $matchingParentsQuery->join($arrayLink, $arrayAlias, $joinConditions);
                } else {
                    $matchingParentsQuery->join($arrayLink, $arrayAlias);
                }

                $matchingParentsQuery->where([
                    "$arrayAlias.id=s" => $arrayValueSubQuery,
                ]);

                return [Attribute::ID . '!=s' => $matchingParentsQuery->build()];
            }

            if ($joinConditions !== null) {
                $queryBuilder->leftJoin($arrayLink, $arrayAlias, $joinConditions);
            } else {
                $queryBuilder->leftJoin($arrayLink, $arrayAlias);
            }
        }

        if ($type === Type::ARRAY_ANY_OF) {
            if (!$value && !is_array($value)) {
                throw new BadRequest("Bad where item. No value.");
            }

            $subQuery = SelectBuilder::create()
                ->select('entityId')
                ->from(ArrayValue::ENTITY_TYPE)
                ->where([
                    'entityType' => $arrayEntityType,
                    'attribute' => $arrayAttribute,
                    'value' => $value,
                ])
                ->build();

            return [$idPart . '=s' => $subQuery->getRaw()];
        }

        if ($type === Type::ARRAY_NONE_OF) {
            if (!$value && !is_array($value)) {
                throw new BadRequest("Bad where item 'array'. No value.");
            }

            $correlatedId = $isForeign ? $idPart : $this->getOuterEntityIdColumn($queryBuilder);

            return Cond::not(
                Cond::exists(
                    SelectBuilder::create()
                        ->select('entityId')
                        ->from(ArrayValue::ENTITY_TYPE)
                        ->where([
                            'entityType' => $arrayEntityType,
                            'attribute' => $arrayAttribute,
                            'value' => $value,
                            'entityId:' => $correlatedId,
                        ])
                        ->build()
                )
            )->getRaw();
        }

        if ($type === Type::ARRAY_IS_EMPTY) {
            $correlatedId = $isForeign ? $idPart : $this->getOuterEntityIdColumn($queryBuilder);

            return Cond::not(
                Cond::exists(
                    SelectBuilder::create()
                        ->select('entityId')
                        ->from(ArrayValue::ENTITY_TYPE)
                        ->where([
                            'entityType' => $arrayEntityType,
                            'attribute' => $arrayAttribute,
                            'entityId:' => $correlatedId,
                        ])
                        ->build()
                )
            )->getRaw();
        }

        if ($type === Type::ARRAY_IS_NOT_EMPTY) {
            $subQuery = SelectBuilder::create()
                ->select('entityId')
                ->from(ArrayValue::ENTITY_TYPE)
                ->where([
                    'entityType' => $arrayEntityType,
                    'attribute' => $arrayAttribute,
                ])
                ->build();

            return [$idPart . '=s' => $subQuery];
        }

        if ($type === Type::ARRAY_ALL_OF) {
            if (!$value && !is_array($value)) {
                throw new BadRequest("Bad where item 'array'. No value.");
            }

            if (!is_array($value)) {
                $value = [$value];
            }

            $whereList = [];

            foreach ($value as $arrayValue) {
                $whereList[] = [
                    $idPart .'=s' => SelectBuilder::create()
                        ->from(ArrayValue::ENTITY_TYPE)
                        ->select('entityId')
                        ->where([
                            'value' => $arrayValue,
                            'attribute' => $arrayAttribute,
                            'entityType' => $arrayEntityType,
                            Attribute::DELETED => false,
                        ])
                        ->build()
                ];
            }

            return $whereList;
        }

        throw new BadRequest("Bad where item 'array'.");
    }

    /**
     * A complex expression w/o a value.
     *
     * @return array<string|int, mixed>
     */
    private function processExpression(string $attribute): array
    {
        $key = $attribute;

        if (!str_ends_with($key, ':')) {
            $key .= ':';
        }

        return [
            $key => null,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processLike(string $attribute, $value): array
    {
        return [
            $attribute . '*' => $value,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processNotLike(string $attribute, $value): array
    {
        return [
            $attribute . '!*' => $value,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processEquals(string $attribute, $value): array
    {
        return [
            $attribute . '=' => $value,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processOn(string $attribute, $value): array
    {
        return $this->processEquals($attribute, $value);
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processNotEquals(string $attribute, $value): array
    {
        return [
            $attribute . '!=' => $value,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processNotOn(string $attribute, $value): array
    {
        return $this->processNotEquals($attribute, $value);
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processStartsWith(string $attribute, $value): array
    {
        return [
            $attribute . '*' => $value . '%',
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processEndsWith(string $attribute, $value): array
    {
        return [
            $attribute . '*' => '%' . $value,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processContains(string $attribute, $value): array
    {
        return [
            $attribute . '*' => '%' . $value . '%',
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processNotContains(string $attribute, $value): array
    {
        return [
            $attribute . '!*' => '%' . $value . '%',
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processGreaterThan(string $attribute, $value): array
    {
        return [
            $attribute . '>' => $value,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processAfter(string $attribute, $value): array
    {
        return $this->processGreaterThan($attribute, $value);
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processLessThan(string $attribute, $value): array
    {
        return [
            $attribute . '<' => $value,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processBefore(string $attribute, $value): array
    {
        return $this->processLessThan($attribute, $value);
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processGreaterThanOrEquals(string $attribute, $value): array
    {
        return [
            $attribute . '>=' => $value,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     */
    private function processLessThanOrEquals(string $attribute, $value): array
    {
        return [
            $attribute . '<=' => $value,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processIn(string $attribute, $value): array
    {
        if (!is_array($value)) {
            throw new BadRequest("Bad where item 'in'.");
        }

        return [
            $attribute . '=' => $value,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processNotIn(string $attribute, $value): array
    {
        if (!is_array($value)) {
            throw new BadRequest("Bad where item 'notIn'.");
        }

        return [
            $attribute . '!=' => $value,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processBetween(string $attribute, $value): array
    {
        if (!is_array($value) || count($value) < 2) {
            throw new BadRequest("Bad where item 'between'.");
        }

        return [
            'AND' => [
                $attribute . '>=' => $value[0],
                $attribute . '<=' => $value[1],
            ]
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function processAny(): array
    {
        return [
            'true:' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function processNone(): array
    {
        return [
            'false:' => null,
        ];
    }

    /**
     * @return array<string|int, mixed>
     */
    private function processIsNull(string $attribute): array
    {
        return [
            $attribute . '=' => null,
        ];
    }

    /**
     * @return array<string|int, mixed>
     */
    private function processIsNotNull(string $attribute): array
    {
        return [
            $attribute . '!=' => null,
        ];
    }

    /**
     * @return array<string|int, mixed>
     */
    private function processEver(string $attribute): array
    {
        return $this->processIsNotNull($attribute);
    }

    /**
     * @return array<string|int, mixed>
     */
    private function processIsTrue(string $attribute): array
    {
        return [
            $attribute . '=' => true,
        ];
    }

    /**
     * @return array<string|int, mixed>
     */
    private function processIsFalse(string $attribute): array
    {
        return [
            $attribute . '=' => false,
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processToday(string $attribute, ?Data $data): array
    {
        $timeZone = $this->getTimeZone($data);
        $today = DateTime::createNow()->withTimezone($timeZone);

        return [
            $attribute . '=' => $today->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processPast(string $attribute, ?Data $data): array
    {
        $timeZone = $this->getTimeZone($data);
        $today = DateTime::createNow()->withTimezone($timeZone);

        return [
            $attribute . '<' => $today->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processFuture(string $attribute, ?Data $data): array
    {
        $timeZone = $this->getTimeZone($data);
        $today = DateTime::createNow()->withTimezone($timeZone);

        return [
            $attribute . '>' => $today->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processLastSevenDays(string $attribute, ?Data $data): array
    {
        $timeZone = $this->getTimeZone($data);
        $today = DateTime::createNow()->withTimezone($timeZone);

        $from = $today->addDays(-7);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<=' => $today->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processLastXDays(string $attribute, mixed $value, ?Data $data): array
    {
        $timeZone = $this->getTimeZone($data);
        $today = DateTime::createNow()->withTimezone($timeZone);

        $number = intval($value);

        $from = $today->addDays(- $number);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<=' => $today->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processNextXDays(string $attribute, mixed $value, ?Data $data): array
    {
        $timeZone = $this->getTimeZone($data);
        $today = DateTime::createNow()->withTimezone($timeZone);

        $number = intval($value);

        $to = $today->addDays($number);

        return [
            'AND' => [
                $attribute . '>=' => $today->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<=' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processOlderThanXDays(string $attribute, mixed $value, ?Data $data): array
    {
        $timeZone = $this->getTimeZone($data);
        $today = DateTime::createNow()->withTimezone($timeZone);

        $number = intval($value);

        $date = $today->addDays(- $number);

        return [
            $attribute . '<' =>  $date->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processAfterXDays(string $attribute, mixed $value, ?Data $data): array
    {
        $timeZone = $this->getTimeZone($data);
        $today = DateTime::createNow()->withTimezone($timeZone);

        $number = intval($value);

        $date = $today->addDays($number);

        return [
            $attribute . '>' => $date->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processCurrentMonth(string $attribute, ?Data $data): array
    {
        $from = DateTime::createNow()
            ->withTimezone($this->getTimeZone($data))
            ->modify('first day of this month');

        $to = $from->addMonths(1);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processLastMonth(string $attribute, ?Data $data): array
    {
        $from = DateTime::createNow()
            ->withTimezone($this->getTimeZone($data))
            ->modify('first day of last month');

        $to = $from->addMonths(1);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processNextMonth(string $attribute, ?Data $data): array
    {
        $from = DateTime::createNow()
            ->withTimezone($this->getTimeZone($data))
            ->modify('first day of next month');

        $to = $from->addMonths(1);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processCurrentQuarter(string $attribute, ?Data $data): array
    {
        $now = DateTime::createNow()
            ->withTimezone($this->getTimeZone($data));

        $quarter = intval(ceil($now->getMonth() / 3));

        $from = $now
            ->modify('first day of January this year')
            ->addMonths(($quarter - 1) * 3);

        $to = $from->addMonths(3);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processLastQuarter(string $attribute, ?Data $data): array
    {
        $now = DateTime::createNow()
            ->withTimezone($this->getTimeZone($data));

        $quarter = intval(ceil($now->getMonth() / 3));

        $from = $now->modify('first day of January this year');

        $quarter--;

        if ($quarter == 0) {
            $quarter = 4;

            $from = $from->addYears(-1);
        }

        $from = $from->addMonths(($quarter - 1) * 3);
        $to = $from->addMonths(3);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processCurrentYear(string $attribute, ?Data $data): array
    {
        $from = DateTime::createNow()
            ->withTimezone($this->getTimeZone($data))
            ->modify('first day of January this year');

        $to = $from->addYears(1);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processLastYear(string $attribute, ?Data $data): array
    {
        $from = DateTime::createNow()
            ->withTimezone($this->getTimeZone($data))
            ->modify('first day of January last year');

        $to = $from->addYears(1);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processCurrentFiscalYear(string $attribute, ?Data $data): array
    {
        $fiscalYearShift = $this->config->get('fiscalYearShift', 0);

        $now = DateTime::createNow()
            ->withTimezone($this->getTimeZone($data));

        $from = $now
            ->modify('first day of January this year')
            ->addMonths($fiscalYearShift);

        if ($now->getMonth() < $fiscalYearShift + 1) {
            $from = $from->addYears(-1);
        }

        $to = $from->addYears(1);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processLastFiscalYear(string $attribute, ?Data $data): array
    {
        $fiscalYearShift = $this->config->get('fiscalYearShift', 0);

        $now = DateTime::createNow()
            ->withTimezone($this->getTimeZone($data));

        $from = $now
            ->modify('first day of January this year')
            ->addMonths($fiscalYearShift)
            ->addYears(-1);

        if ($now->getMonth() < $fiscalYearShift + 1) {
            $from = $from->addYears(-1);
        }

        $to = $from->addYears(1);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processCurrentFiscalQuarter(string $attribute, ?Data $data): array
    {
        $fiscalYearShift = $this->config->get('fiscalYearShift', 0);

        $now = DateTime::createNow()
            ->withTimezone($this->getTimeZone($data));

        $quarterShift = (int) floor(($now->getMonth() - $fiscalYearShift - 1) / 3);

        $from = $now
            ->modify('first day of January this year')
            ->addMonths($fiscalYearShift)
            ->addMonths($quarterShift * 3);

        $to = $from->addMonths(3);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processLastFiscalQuarter(string $attribute, ?Data $data): array
    {
        $fiscalYearShift = $this->config->get('fiscalYearShift', 0);

        $now = DateTime::createNow()
            ->withTimezone($this->getTimeZone($data));

        $quarterShift = (int) floor(($now->getMonth() - $fiscalYearShift - 1) / 3);

        $from = $now
            ->modify('first day of January this year')
            ->addMonths($fiscalYearShift)
            ->addMonths($quarterShift * 3);

        $from = $from->addMonths(-3);
        $to = $from->addMonths(3);

        return [
            'AND' => [
                $attribute . '>=' => $from->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
                $attribute . '<' => $to->toDateTime()->format(DateTimeUtil::SYSTEM_DATE_FORMAT),
            ]
        ];
    }

    /**
     * @return array<string|int, mixed>
     */
    private function processIsNotLinked(string $attribute): array
    {
        $link = $attribute;
        $alias = $link . 'IsLinkedFilter' . $this->randomStringGenerator->generate();

        $defs = $this->ormDefs->getEntity($this->entityType)->getRelation($link);

        $relationType = $defs->getType();

        if ($relationType == Entity::MANY_MANY) {
            $key = $defs->getForeignMidKey();
            $nearKey = $defs->getMidKey();
            $middleEntityType = ucfirst($defs->getRelationshipName());

            $conditions = [
                "$alias.$nearKey:" => Attribute::ID,
                "$alias.deleted" => false,
            ];

            foreach ($defs->getConditions() as $k => $v) {
                $conditions["$alias.$k"] = $v;
            }

            // The foreign table is not joined as it would perform much slower.
            // Trade off is that if a foreign record is deleted but the middle table
            // is not yet deleted, it will give a non-actual result.
            if ($this->applyAccessControl && !$this->user->isSystem()) {
                if ($defs->getForeignEntityType() === Attachment::ENTITY_TYPE) {
                    $joinConds = $this->resolveForeignJoinConditions($this->entityType, $link);

                    if ($joinConds !== null) {
                        foreach ($joinConds as $condKey => $condValue) {
                            $conditions[] = is_int($condKey) ? $condValue : [$condKey => $condValue];
                        }
                    }
                } else {
                    $selectAttr = $defs->hasForeignKey() ? $defs->getForeignKey() : Attribute::ID;
                    $includeSystemUser = $this->entityType === Note::ENTITY_TYPE && $link === 'users';
                    $allowed = $this->resolveForeignAllowedIdSubQuery(
                        $defs->getForeignEntityType(),
                        $selectAttr,
                        $includeSystemUser
                    );

                    if ($allowed === false) {
                        $conditions[] = ["$key=" => []];
                    } elseif ($allowed instanceof Select) {
                        $conditions[] = ["$key=s" => $allowed];
                    }
                }
            }

            $subQuery = SelectBuilder::create()
                ->select(Attribute::ID)
                ->from($this->entityType)
                ->leftJoin($middleEntityType, $alias, $conditions)
                ->where(["$alias.$key" => null])
                ->build();

            return ['id=s' =>  $subQuery];
        }

        if (
            $relationType == Entity::HAS_MANY ||
            $relationType == Entity::HAS_ONE ||
            $relationType == Entity::BELONGS_TO ||
            $relationType === Entity::HAS_CHILDREN
        ) {
            $joinConditions = $this->resolveForeignJoinConditions($this->entityType, $link);

            $subQueryBuilder = SelectBuilder::create()
                ->select(Attribute::ID)
                ->from($this->entityType);

            if ($joinConditions !== null) {
                $subQueryBuilder->leftJoin($link, $alias, $joinConditions);
            } else {
                $subQueryBuilder->leftJoin($link, $alias);
            }

            $subQuery = $subQueryBuilder
                ->where([$alias . '.id' => null])
                ->build();

            return ['id=s' =>  $subQuery];
        }

        throw new RuntimeException("Bad where item. Not supported relation type.");
    }

    /**
     * @return array<string|int, mixed>
     */
    private function processIsLinked(string $attribute): array
    {
        $link = $attribute;
        $alias = $link . 'IsLinkedFilter' . $this->randomStringGenerator->generate();

        $defs = $this->ormDefs->getEntity($this->entityType)->getRelation($link);

        $relationType = $defs->getType();

        if ($relationType == Entity::MANY_MANY) {
            $key = $defs->getForeignMidKey();
            $nearKey = $defs->getMidKey();
            $middleEntityType = ucfirst($defs->getRelationshipName());

            $conditions = [
                "$alias.$nearKey:" => Attribute::ID,
                "$alias.deleted" => false,
            ];

            foreach ($defs->getConditions() as $k => $v) {
                $conditions["$alias.$k"] = $v;
            }

            // The foreign table is not joined as it would perform much slower.
            // Trade off is that if a foreign record is deleted but the middle table
            // is not yet deleted, it will give a non-actual result.
            if ($this->applyAccessControl && !$this->user->isSystem()) {
                if ($defs->getForeignEntityType() === Attachment::ENTITY_TYPE) {
                    $joinConds = $this->resolveForeignJoinConditions($this->entityType, $link);

                    if ($joinConds !== null) {
                        foreach ($joinConds as $condKey => $condValue) {
                            $conditions[] = is_int($condKey) ? $condValue : [$condKey => $condValue];
                        }
                    }
                } else {
                    $selectAttr = $defs->hasForeignKey() ? $defs->getForeignKey() : Attribute::ID;
                    $includeSystemUser = $this->entityType === Note::ENTITY_TYPE && $link === 'users';
                    $allowed = $this->resolveForeignAllowedIdSubQuery(
                        $defs->getForeignEntityType(),
                        $selectAttr,
                        $includeSystemUser
                    );

                    if ($allowed === false) {
                        $conditions[] = ["$key=" => []];
                    } elseif ($allowed instanceof Select) {
                        $conditions[] = ["$key=s" => $allowed];
                    }
                }
            }

            $subQuery = SelectBuilder::create()
                ->select(Attribute::ID)
                ->from($this->entityType)
                ->leftJoin($middleEntityType, $alias, $conditions)
                ->where(["$alias.$key!=" => null])
                ->build();

            return ['id=s' =>  $subQuery];
        }

        if (
            $relationType == Entity::HAS_MANY ||
            $relationType == Entity::HAS_ONE ||
            $relationType == Entity::BELONGS_TO ||
            $relationType == Entity::HAS_CHILDREN
        ) {
            $joinConditions = $this->resolveForeignJoinConditions($this->entityType, $link);

            $subQueryBuilder = SelectBuilder::create()
                ->select(Attribute::ID)
                ->from($this->entityType);

            if ($joinConditions !== null) {
                $subQueryBuilder->leftJoin($link, $alias, $joinConditions);
            } else {
                $subQueryBuilder->leftJoin($link, $alias);
            }

            $subQuery = $subQueryBuilder
                ->where([$alias . '.id!=' => null])
                ->build();

            return ['id=s' =>  $subQuery];
        }

        throw new RuntimeException("Bad where item. Not supported relation type.");
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processLinkedWith(string $attribute, $value): array
    {
        $link = $attribute;

        if (!$this->ormDefs->getEntity($this->entityType)->hasRelation($link)) {
            throw new BadRequest("Not existing link '$link' in where item.");
        }

        $defs = $this->ormDefs->getEntity($this->entityType)->getRelation($link);

        $alias = $link . 'LinkedWithFilter' . $this->randomStringGenerator->generate();

        if (!is_array($value)) {
            $value = [$value];
        }

        foreach ($value as $it) {
            if (!is_string($it) && !is_int($it)) {
                throw new BadRequest("Bad where item. Bad array item.");
            }
        }

        $relationType = $defs->getType();

        if ($relationType == Entity::MANY_MANY) {
            $key = $defs->getForeignMidKey();

            // IN-sub-query performs faster than EXISTS on MariaDB when multiple IDs.
            // Left-join performs faster than inner-join.
            // Not joining a foreign table as it affects performance in MySQL.
            // MariaDB and PostgreSQL perform fast, MySQL – slow.
            return Cond::in(
                Cond::column(Attribute::ID),
                SelectBuilder::create()
                    ->select(Attribute::ID)
                    ->from($this->entityType)
                    ->leftJoin(
                        Join::create($link, $alias)
                            ->withOnlyMiddle()
                    )
                    ->where(["$alias.$key" => $value])
                    ->build()
            )->getRaw();
        }

        if (
            $relationType == Entity::HAS_MANY ||
            $relationType == Entity::HAS_ONE
        ) {
            $subQuery = SelectBuilder::create()
                ->select(Attribute::ID)
                ->from($this->entityType)
                ->leftJoin($link, $alias)
                ->where([$alias . '.id' => $value])
                ->build();

            return ['id=s' => $subQuery];
        }

        if ($relationType == Entity::BELONGS_TO) {
            $key = $defs->getKey();

            return [$key => $value];
        }

        throw new BadRequest("Bad where item. Not supported relation type.");
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processNotLinkedWith(SelectBuilder $queryBuilder, string $attribute, $value): array
    {
        $link = $attribute;

        if (!$this->ormDefs->getEntity($this->entityType)->hasRelation($link)) {
            throw new BadRequest("Not existing link '$link' in where item.");
        }

        $defs = $this->ormDefs->getEntity($this->entityType)->getRelation($link);

        $alias = $link . 'NotLinkedWithFilter' . $this->randomStringGenerator->generate();

        if (!is_array($value)) {
            $value = [$value];
        }

        foreach ($value as $it) {
            if (!is_string($it) && !is_int($it)) {
                throw new BadRequest("Bad where item. Bad array item.");
            }
        }

        $relationType = $defs->getType();

        if ($relationType == Entity::MANY_MANY) {
            $key = $defs->getForeignMidKey();
            $outerEntityIdColumn = $this->getOuterEntityIdColumn($queryBuilder);
            $subQueryAlias = 'sq' . $this->randomStringGenerator->generate();

            // MariaDB and MySQL perform slow, PostgreSQL – fast.
            return Cond::not(
                Cond::exists(
                    SelectBuilder::create()
                        ->from($this->entityType, $subQueryAlias)
                        ->join(
                            Join::create($link, $alias)
                                ->withOnlyMiddle()
                        )
                        ->where(["$alias.$key" => $value])
                        ->where(
                            Cond::equal(
                                Cond::column("$subQueryAlias.id"),
                                Expression::create($outerEntityIdColumn)
                            )
                        )
                        ->build()
                )
            )->getRaw();
        }

        if (
            $relationType == Entity::HAS_MANY ||
            $relationType == Entity::HAS_ONE
        ) {
            $outerEntityIdColumn = $this->getOuterEntityIdColumn($queryBuilder);
            $subQueryAlias = 'sq' . $this->randomStringGenerator->generate();

            return Cond::not(
                Cond::exists(
                    SelectBuilder::create()
                        ->select(Attribute::ID)
                        ->from($this->entityType, $subQueryAlias)
                        ->join($link, $alias)
                        ->where(["$alias.id" => $value])
                        ->where(["$subQueryAlias.id:" => $outerEntityIdColumn])
                        ->build()
                )
            )->getRaw();
        }

        if ($relationType == Entity::BELONGS_TO) {
            $key = $defs->getKey();

            return [$key . '!=' => $value];
        }

        throw new BadRequest("Bad where item. Not supported relation type.");
    }

    /**
     * @param mixed $value
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function processLinkedWithAll(string $attribute, $value): array
    {
        $link = $attribute;

        if (!$this->ormDefs->getEntity($this->entityType)->hasRelation($link)) {
            throw new BadRequest("Not existing link '$link' in where item.");
        }

        if (!$value && !is_array($value)) {
            throw new BadRequest("Bad where item. Empty value.");
        }

        if (!is_array($value)) {
            $value = [$value];
        }

        foreach ($value as $it) {
            if (!is_string($it) && !is_int($it)) {
                throw new BadRequest("Bad where item. Bad array item.");
            }
        }

        $defs = $this->ormDefs->getEntity($this->entityType)->getRelation($link);

        $relationType = $defs->getType();

        if ($relationType === Entity::MANY_MANY) {
            $key = $defs->getForeignMidKey();

            $whereList = [];

            foreach ($value as $targetId) {
                // Only-middle join performs slower on MariaDB.
                $sq = SelectBuilder::create()
                    ->from($this->entityType)
                    ->select(Attribute::ID)
                    ->leftJoin($link)
                    ->where([
                        $link . 'Middle.' . $key => $targetId,
                    ])
                    ->build();

                $whereList[] = [Attribute::ID . '=s' => $sq];
            }

            return $whereList;
        }

        if ($relationType === Entity::HAS_MANY) {
            $whereList = [];

            foreach ($value as $targetId) {
                $sq = SelectBuilder::create()
                    ->from($this->entityType)
                    ->select(Attribute::ID)
                    ->leftJoin($link)
                    ->where([$link . '.id' => $targetId])
                    ->build();

                $whereList[] = [Attribute::ID . '=s' => $sq];
            }

            return $whereList;
        }

        throw new BadRequest("Bad where item. Not supported relation type.");
    }

    private function getSystemTimeZone(): DateTimeZone
    {
        $timeZone = $this->applicationConfig->getTimeZone();

        try {
            return new DateTimeZone($timeZone);
        } catch (Exception $e) {
            throw new RuntimeException($e->getMessage());
        }
    }

    /**
     * @throws BadRequest
     */
    private function getTimeZone(?Data $data): DateTimeZone
    {
        $timeZone = $data instanceof Data\Date ? $data->getTimeZone() : null;

        if (!$timeZone) {
            return $this->getSystemTimeZone();
        }

        try {
            return new DateTimeZone($timeZone);
        } catch (Exception $e) {
            throw new BadRequest($e->getMessage());
        }
    }

    private function getOuterEntityIdColumn(SelectBuilder $queryBuilder): string
    {
        $select = $queryBuilder->build();
        $fromAlias = $select->getFromAlias();

        if ($fromAlias !== null && $fromAlias !== '') {
            return $fromAlias . '.' . Attribute::ID;
        }

        $defaultAlias = lcfirst($this->entityType);

        if ($select->getFrom() !== null && $select->getFromQuery() === null) {
            $queryBuilder->from($select->getFrom(), $defaultAlias);
        }

        return $defaultAlias . '.' . Attribute::ID;
    }

    /**
     * @return array<string|int, mixed>|null
     */
    private function resolveForeignJoinConditions(string $entityType, string $link): ?array
    {
        if (!$this->applyAccessControl || $this->user->isSystem()) {
            return null;
        }

        $provider = $this->getForeignAccessControlProvider();

        if ($provider === null) {
            return [Attribute::ID . '=' => []];
        }

        return $provider->getJoinConditions($entityType, $link, $this->user);
    }

    private function resolveForeignAllowedIdSubQuery(
        string $foreignEntityType,
        string $selectAttribute = Attribute::ID,
        bool $includeSystemUser = false,
    ): Select|false|null {

        if (!$this->applyAccessControl || $this->user->isSystem()) {
            return null;
        }

        $provider = $this->getForeignAccessControlProvider();

        if ($provider === null) {
            return false;
        }

        return $provider->getAllowedIdSubQuery(
            $foreignEntityType,
            $this->user,
            $selectAttribute,
            $includeSystemUser
        );
    }

    /**
     * Compiles built-in metadata custom-`where` attributes (and `RelationshipRole` fields) with
     * foreign record-level READ ACL when `$this->applyAccessControl` is enabled.
     *
     * Never falls through to unrestricted metadata `where` definitions for recognized attributes;
     * unsupported operators throw `BadRequest`.
     *
     * @return array<string|int, mixed>|null
     * @throws BadRequest
     */
    private function tryConvertAccessControlledCustomWhere(
        string $type,
        string $attribute,
        mixed $value,
    ): ?array {
        $targetAttribute = trim($attribute);

        if ($type === Type::EXPRESSION) {
            $exprAttr = str_ends_with($targetAttribute, ':')
                ? substr($targetAttribute, 0, -1)
                : $targetAttribute;

            [$exprAttr] = QueryComposerUtil::splitWhereKey($exprAttr);
            $targetAttribute = trim($exprAttr);
        }

        if (QueryComposerUtil::isComplexExpression($targetAttribute)) {
            foreach (QueryComposerUtil::getAllAttributesFromComplexExpression($targetAttribute) as $arg) {
                if ($this->isBuiltInCustomWhereAttribute($arg)) {
                    throw new BadRequest("Complex expressions are not supported for attribute '$arg' in where.");
                }

                $relName = null;
                $attrPart = $arg;

                if (strpos($arg, '.') && !str_starts_with($arg, '#')) {
                    [$relName, $attrPart] = explode('.', $arg);

                    if ($relName) {
                        $relName = preg_replace('/[^A-Za-z0-9_]+/', '', $relName) ?? '';
                    }
                }

                if (!$relName && !str_starts_with($attrPart, '#')) {
                    $sanitizedArg = preg_replace('/[^A-Za-z0-9_]+/', '', $attrPart) ?? '';

                    if ($sanitizedArg !== '' && $this->isBuiltInCustomWhereAttribute($sanitizedArg)) {
                        throw new BadRequest("Complex expressions are not supported for attribute '$arg' in where.");
                    }
                }
            }

            return null;
        }

        $normalizedType = match ($type) {
            Type::ON => Type::EQUALS,
            Type::NOT_ON => Type::NOT_EQUALS,
            Type::EVER => Type::IS_NOT_NULL,
            default => $type,
        };
        $normalizedValue = $type === Type::EVER ? null : $value;

        if ($this->entityType === 'Contact' && $targetAttribute === 'accountAnyId') {
            return $this->convertAccessControlledAccountAnyId($type, $normalizedType, $normalizedValue, $targetAttribute);
        }

        if ($this->entityType === 'Contact' && $targetAttribute === 'hasPortalUser') {
            return $this->convertAccessControlledHasPortalUser($type, $normalizedType, $normalizedValue, $targetAttribute);
        }

        if ($this->entityType === 'Contact' && $targetAttribute === 'accountIsInactive') {
            return $this->convertAccessControlledAccountIsInactive($type, $normalizedType, $normalizedValue, $targetAttribute);
        }

        if ($this->entityType === 'Contact' && $targetAttribute === 'title') {
            return $this->convertAccessControlledMiddleRole(
                originalType: $type,
                type: $normalizedType,
                value: $normalizedValue,
                attribute: $targetAttribute,
                link: 'accounts',
                midEntity: 'AccountContact',
                nearKey: 'contactId',
                foreignMidKey: 'accountId',
                column: 'role',
                foreignEntityType: 'Account',
                allowIn: false,
                excludeEmptyOnNullCheck: true,
            );
        }

        if ($this->entityType === User::ENTITY_TYPE && $targetAttribute === 'position') {
            return $this->convertAccessControlledMiddleRole(
                originalType: $type,
                type: $normalizedType,
                value: $normalizedValue,
                attribute: $targetAttribute,
                link: 'teams',
                midEntity: 'TeamUser',
                nearKey: 'userId',
                foreignMidKey: 'teamId',
                column: 'role',
                foreignEntityType: 'Team',
                allowIn: false,
                excludeEmptyOnNullCheck: false,
            );
        }

        if (($this->entityType === 'Meeting' || $this->entityType === 'Call') && $targetAttribute === 'acceptanceStatus') {
            return $this->convertAccessControlledAcceptanceStatus($type, $normalizedType, $normalizedValue, $targetAttribute);
        }

        $roleDef = $this->resolveRelationshipRoleSpec($targetAttribute);

        if ($roleDef !== null) {
            return $this->convertAccessControlledMiddleRole(
                originalType: $type,
                type: $normalizedType,
                value: $normalizedValue,
                attribute: $targetAttribute,
                link: $roleDef['link'],
                midEntity: $roleDef['midEntity'],
                nearKey: $roleDef['nearKey'],
                foreignMidKey: $roleDef['foreignMidKey'],
                column: $roleDef['column'],
                foreignEntityType: $roleDef['foreignEntityType'],
                allowIn: true,
                excludeEmptyOnNullCheck: false,
            );
        }

        return null;
    }

    private function isBuiltInCustomWhereAttribute(string $attribute): bool
    {
        if (
            $this->entityType === 'Contact' &&
            in_array($attribute, ['accountAnyId', 'hasPortalUser', 'accountIsInactive', 'title'], true)
        ) {
            return true;
        }

        if ($this->entityType === User::ENTITY_TYPE && $attribute === 'position') {
            return true;
        }

        if (($this->entityType === 'Meeting' || $this->entityType === 'Call') && $attribute === 'acceptanceStatus') {
            return true;
        }

        return $this->resolveRelationshipRoleSpec($attribute) !== null;
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function convertAccessControlledAccountAnyId(
        string $originalType,
        string $type,
        mixed $value,
        string $attribute,
    ): array {
        $allowed = $this->resolveForeignAllowedIdSubQuery('Account');

        if ($type === Type::IS_NULL || ($type === Type::EQUALS && $value === null)) {
            if ($allowed === null) {
                return ['accountId' => null];
            }

            if ($allowed === false) {
                return ['true:' => null];
            }

            return [
                'OR' => [
                    ['accountId=' => null],
                    ['accountId!=s' => $allowed],
                ],
            ];
        }

        if ($type === Type::IS_NOT_NULL || ($type === Type::NOT_EQUALS && $value === null)) {
            if ($allowed === null) {
                return ['accountId!=' => null];
            }

            if ($allowed === false) {
                return ['false:' => null];
            }

            return ['accountId=s' => $allowed];
        }

        $isPositive = $type === Type::EQUALS || $type === Type::IN;
        $isNegated = $type === Type::NOT_EQUALS || $type === Type::NOT_IN;

        if (!$isPositive && !$isNegated) {
            throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
        }

        if (($type === Type::IN || $type === Type::NOT_IN) && !is_array($value)) {
            throw new BadRequest("Bad where item '$originalType'.");
        }

        if ($allowed === false) {
            return $isPositive ? ['false:' => null] : ['true:' => null];
        }

        $where = [
            Attribute::DELETED => false,
            'accountId' => $value,
        ];

        if ($isNegated) {
            $where['contactId!='] = null;
        }

        if ($allowed instanceof Select) {
            $where['accountId=s'] = $allowed;
        }

        $subQuery = SelectBuilder::create()
            ->from('AccountContact')
            ->select(['contactId'])
            ->where($where)
            ->build();

        return [$isPositive ? 'id=s' : 'id!=s' => $subQuery];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function convertAccessControlledHasPortalUser(
        string $originalType,
        string $type,
        mixed $value,
        string $attribute,
    ): array {
        $expectTrue = $this->resolveBoolCustomWhereExpectation($type, $value);

        if ($expectTrue === null) {
            throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
        }

        $alias = 'portalUserHasFilter' . $this->randomStringGenerator->generate();
        $joinConditions = $this->resolveForeignJoinConditions($this->entityType, 'portalUser');

        $subQueryBuilder = SelectBuilder::create()
            ->select(Attribute::ID)
            ->from($this->entityType);

        if ($joinConditions !== null) {
            $subQueryBuilder->leftJoin('portalUser', $alias, $joinConditions);
        } else {
            $subQueryBuilder->leftJoin('portalUser', $alias);
        }

        $subQuery = $subQueryBuilder
            ->where([$alias . '.id' . ($expectTrue ? '!=' : '=') => null])
            ->build();

        return [Attribute::ID . '=s' => $subQuery];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function convertAccessControlledAccountIsInactive(
        string $originalType,
        string $type,
        mixed $value,
        string $attribute,
    ): array {
        $expectTrue = $this->resolveBoolCustomWhereExpectation($type, $value);

        if ($expectTrue === null) {
            throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
        }

        $alias = 'accountContactFilterIsInactive' . $this->randomStringGenerator->generate();
        $joinConditions = [
            "$alias.contactId:" => Attribute::ID,
            "$alias.accountId:" => 'accountId',
            "$alias.deleted" => false,
        ];

        $allowed = $this->resolveForeignAllowedIdSubQuery('Account');

        if ($allowed === false) {
            $joinConditions["$alias.accountId="] = [];
        } elseif ($allowed instanceof Select) {
            $joinConditions["$alias.accountId=s"] = $allowed;
        }

        $where = $expectTrue
            ? ["$alias.isInactive" => true]
            : [
                'OR' => [
                    ["$alias.isInactive!=" => true],
                    ["$alias.isInactive=" => null],
                ],
            ];

        $subQuery = SelectBuilder::create()
            ->select(Attribute::ID)
            ->from($this->entityType)
            ->leftJoin('AccountContact', $alias, $joinConditions)
            ->where($where)
            ->build();

        return [Attribute::ID . '=s' => $subQuery];
    }

    private function resolveBoolCustomWhereExpectation(string $type, mixed $value): ?bool
    {
        if ($type === Type::IS_TRUE) {
            return true;
        }

        if ($type === Type::IS_FALSE) {
            return false;
        }

        if ($type === Type::EQUALS && is_bool($value)) {
            return $value;
        }

        if ($type === Type::NOT_EQUALS && is_bool($value)) {
            return !$value;
        }

        return null;
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function convertAccessControlledMiddleRole(
        string $originalType,
        string $type,
        mixed $value,
        string $attribute,
        string $link,
        string $midEntity,
        string $nearKey,
        string $foreignMidKey,
        string $column,
        string $foreignEntityType,
        bool $allowIn,
        bool $excludeEmptyOnNullCheck,
    ): array {
        $relationDefs = $this->ormDefs->tryGetEntity($this->entityType)?->tryGetRelation($link);
        $selectAttr = $relationDefs !== null && $relationDefs->hasForeignKey()
            ? $relationDefs->getForeignKey()
            : Attribute::ID;
        $allowed = $this->resolveForeignAllowedIdSubQuery($foreignEntityType, $selectAttr);

        $isNullCheck = $type === Type::IS_NULL || ($type === Type::EQUALS && $value === null);
        $isNotNullCheck = $type === Type::IS_NOT_NULL || ($type === Type::NOT_EQUALS && $value === null);

        if ($isNullCheck || $isNotNullCheck) {
            if ($allowed === false) {
                return $isNullCheck ? ['true:' => null] : ['false:' => null];
            }

            $where = [
                Attribute::DELETED => false,
                [$column . '!=' => null],
            ];

            if ($excludeEmptyOnNullCheck) {
                $where[] = [$column . '!=' => ''];
            }

            if ($isNullCheck) {
                $where[] = [$nearKey . '!=' => null];
            }

            if ($relationDefs !== null) {
                foreach ($relationDefs->getConditions() as $condKey => $condValue) {
                    $where[] = is_int($condKey) ? $condValue : [$condKey => $condValue];
                }
            }

            if ($allowed instanceof Select) {
                $where[$foreignMidKey . '=s'] = $allowed;
            }

            $subQuery = SelectBuilder::create()
                ->from($midEntity)
                ->select([$nearKey])
                ->where($where)
                ->build();

            return [$isNotNullCheck ? 'id=s' : 'id!=s' => $subQuery];
        }

        $isPositive = false;
        $isLike = false;
        $matchValue = $value;

        switch ($type) {
            case Type::EQUALS:
                if (is_array($value) && !$allowIn) {
                    throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
                }
                $isPositive = true;
                break;

            case Type::NOT_EQUALS:
                if (is_array($value) && !$allowIn) {
                    throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
                }
                $isPositive = false;
                break;

            case Type::IN:
                if (!$allowIn) {
                    throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
                }
                if (!is_array($value)) {
                    throw new BadRequest("Bad where item '$originalType'.");
                }
                $isPositive = true;
                break;

            case Type::NOT_IN:
                if (!$allowIn) {
                    throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
                }
                if (!is_array($value)) {
                    throw new BadRequest("Bad where item '$originalType'.");
                }
                $isPositive = false;
                break;

            case Type::LIKE:
                if (!is_string($value)) {
                    throw new BadRequest("Bad where item '$originalType'.");
                }
                $isPositive = true;
                $isLike = true;
                break;

            case Type::NOT_LIKE:
                if (!is_string($value)) {
                    throw new BadRequest("Bad where item '$originalType'.");
                }
                $isPositive = false;
                $isLike = true;
                break;

            case Type::STARTS_WITH:
                if (!is_string($value)) {
                    throw new BadRequest("Bad where item '$originalType'.");
                }
                $isPositive = true;
                $isLike = true;
                $matchValue = $value . '%';
                break;

            case Type::ENDS_WITH:
                if (!is_string($value)) {
                    throw new BadRequest("Bad where item '$originalType'.");
                }
                $isPositive = true;
                $isLike = true;
                $matchValue = '%' . $value;
                break;

            case Type::CONTAINS:
                if (!is_string($value)) {
                    throw new BadRequest("Bad where item '$originalType'.");
                }
                $isPositive = true;
                $isLike = true;
                $matchValue = '%' . $value . '%';
                break;

            case Type::NOT_CONTAINS:
                if (!is_string($value)) {
                    throw new BadRequest("Bad where item '$originalType'.");
                }
                $isPositive = false;
                $isLike = true;
                $matchValue = '%' . $value . '%';
                break;

            default:
                throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
        }

        if ($allowed === false) {
            return $isPositive ? ['false:' => null] : ['true:' => null];
        }

        $where = [
            Attribute::DELETED => false,
            ($isLike ? $column . '*' : $column) => $matchValue,
        ];

        if (!$isPositive) {
            $where[] = [$nearKey . '!=' => null];
        }

        if ($relationDefs !== null) {
            foreach ($relationDefs->getConditions() as $condKey => $condValue) {
                $where[] = is_int($condKey) ? $condValue : [$condKey => $condValue];
            }
        }

        if ($allowed instanceof Select) {
            $where[] = [$foreignMidKey . '=s' => $allowed];
        }

        $subQuery = SelectBuilder::create()
            ->from($midEntity)
            ->select([$nearKey])
            ->where($where)
            ->build();

        return [$isPositive ? 'id=s' : 'id!=s' => $subQuery];
    }

    /**
     * @return array<string|int, mixed>
     * @throws BadRequest
     */
    private function convertAccessControlledAcceptanceStatus(
        string $originalType,
        string $type,
        mixed $value,
        string $attribute,
    ): array {
        $isPositive = $type === Type::EQUALS || $type === Type::IN;
        $isNegated = $type === Type::NOT_EQUALS || $type === Type::NOT_IN;

        if ((!$isPositive && !$isNegated) || $value === null) {
            throw new BadRequest("Unsupported where item type '$originalType' for attribute '$attribute'.");
        }

        if (($type === Type::IN || $type === Type::NOT_IN) && !is_array($value)) {
            throw new BadRequest("Bad where item '$originalType'.");
        }

        $provider = $this->getForeignAccessControlProvider();

        if ($provider === null) {
            return $isPositive ? ['false:' => null] : ['true:' => null];
        }

        $nearKey = $this->entityType === 'Meeting' ? 'meetingId' : 'callId';
        $branchDefs = $this->entityType === 'Meeting'
            ? [
                ['link' => 'contacts', 'mid' => 'ContactMeeting', 'foreignKey' => 'contactId', 'entity' => 'Contact'],
                ['link' => 'leads', 'mid' => 'LeadMeeting', 'foreignKey' => 'leadId', 'entity' => 'Lead'],
                ['link' => 'users', 'mid' => 'MeetingUser', 'foreignKey' => 'userId', 'entity' => User::ENTITY_TYPE],
            ]
            : [
                ['link' => 'contacts', 'mid' => 'CallContact', 'foreignKey' => 'contactId', 'entity' => 'Contact'],
                ['link' => 'leads', 'mid' => 'CallLead', 'foreignKey' => 'leadId', 'entity' => 'Lead'],
                ['link' => 'users', 'mid' => 'CallUser', 'foreignKey' => 'userId', 'entity' => User::ENTITY_TYPE],
            ];

        $branches = [];

        foreach ($branchDefs as $spec) {
            if (!$provider->isLinkReadable($this->entityType, $spec['link'], $this->user)) {
                continue;
            }

            $allowed = $provider->getAllowedIdSubQuery($spec['entity'], $this->user, Attribute::ID);

            if ($allowed === false) {
                continue;
            }

            $where = [
                Attribute::DELETED => false,
                'status' => $value,
            ];

            if ($isNegated) {
                $where[$nearKey . '!='] = null;
            }

            if ($allowed instanceof Select) {
                $where[$spec['foreignKey'] . '=s'] = $allowed;
            }

            $branches[] = [
                ($isPositive ? 'id=s' : 'id!=s') => SelectBuilder::create()
                    ->from($spec['mid'])
                    ->select([$nearKey])
                    ->where($where)
                    ->build(),
            ];
        }

        if ($branches === []) {
            return $isPositive ? ['false:' => null] : ['true:' => null];
        }

        return [
            ($isPositive ? 'OR' : 'AND') => $branches,
        ];
    }

    /**
     * @return ?array{link: string, midEntity: string, nearKey: string, foreignMidKey: string, column: string, foreignEntityType: string}
     */
    private function resolveRelationshipRoleSpec(string $attribute): ?array
    {
        $converterClass = $this->metadata->get([
            'entityDefs',
            $this->entityType,
            'fields',
            $attribute,
            'converterClassName',
        ]);

        $data = null;

        if ($converterClass === RelationshipRole::class) {
            $rawData = $this->metadata->get([
                'entityDefs',
                $this->entityType,
                'fields',
                $attribute,
                'converterData',
            ]);

            if (is_array($rawData)) {
                $data = $rawData;
            }
        } else {
            $fieldDefs = $this->ormDefs->tryGetEntity($this->entityType)?->tryGetField($attribute);

            if ($fieldDefs?->getParam('converterClassName') === RelationshipRole::class) {
                $rawData = $fieldDefs->getParam('converterData');

                if (is_array($rawData)) {
                    $data = $rawData;
                }
            } elseif ($this->entityType === 'Opportunity' && $attribute === 'contactRole') {
                $data = [
                    'column' => 'role',
                    'link' => 'contacts',
                    'relationName' => 'contactOpportunity',
                    'nearKey' => 'opportunityId',
                ];
            } elseif ($this->entityType === 'Contact' && $attribute === 'opportunityRole') {
                $data = [
                    'column' => 'role',
                    'link' => 'opportunities',
                    'relationName' => 'contactOpportunity',
                    'nearKey' => 'contactId',
                ];
            }
        }

        if ($data === null) {
            return null;
        }

        $column = $data['column'] ?? null;
        $link = $data['link'] ?? null;
        $relationName = $data['relationName'] ?? null;
        $nearKey = $data['nearKey'] ?? null;

        if (
            !is_string($column) || $column === '' ||
            !is_string($link) || $link === '' ||
            !is_string($relationName) || $relationName === '' ||
            !is_string($nearKey) || $nearKey === ''
        ) {
            return null;
        }

        $relationDefs = $this->ormDefs->tryGetEntity($this->entityType)?->tryGetRelation($link);

        if (
            $relationDefs === null ||
            !$relationDefs->hasForeignEntityType() ||
            !$relationDefs->hasForeignMidKey()
        ) {
            return null;
        }

        return [
            'link' => $link,
            'midEntity' => ucfirst($relationName),
            'nearKey' => $nearKey,
            'foreignMidKey' => $relationDefs->getForeignMidKey(),
            'column' => $column,
            'foreignEntityType' => $relationDefs->getForeignEntityType(),
        ];
    }

    private function getForeignAccessControlProvider(): ?ForeignAccessControlProvider
    {
        if ($this->foreignAccessControlProvider === null && $this->injectableFactory !== null) {
            $this->foreignAccessControlProvider = $this->injectableFactory
                ->create(ForeignAccessControlProvider::class);
        }

        return $this->foreignAccessControlProvider;
    }
}
