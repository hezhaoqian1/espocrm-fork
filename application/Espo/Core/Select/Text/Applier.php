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

namespace Espo\Core\Select\Text;

use Espo\Core\Acl;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\Text\FullTextSearch\Data as FullTextSearchData;
use Espo\Core\Select\Text\FullTextSearch\DataComposerFactory as FullTextSearchDataComposerFactory;
use Espo\Core\Select\Text\FullTextSearch\DataComposer\Params as FullTextSearchDataComposerParams;
use Espo\Core\Select\Text\Filter\Data as FilterData;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Part\Order as OrderExpr;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Type\AttributeType;
use Espo\Entities\User;

class Applier
{
    /** @todo Move to metadata. */
    private ?int $fullTextRelevanceThreshold = null; /** @phpstan-ignore-line */
    /** @todo Move to metadata. */
    private int $fullTextOrderRelevanceDivider = 5; /** @phpstan-ignore-line */

    private const int DEFAULT_FT_ORDER = self::FT_ORDER_COMBINED;
    private const array DEFAULT_ATTRIBUTE_LIST = [Field::NAME];

    private const int FT_ORDER_COMBINED = 0;
    private const int FT_ORDER_RELEVANCE = 1;
    private const int FT_ORDER_ORIGINAL = 3;

    public function __construct(
        private string $entityType,
        private User $user,
        private MetadataProvider $metadataProvider,
        private FullTextSearchDataComposerFactory $fullTextSearchDataComposerFactory,
        private FilterFactory $filterFactory,
        private ConfigProvider $config,
        private Acl $acl,
    ) {}

    /**
     * @noinspection PhpUnusedParameterInspection
     */
    public function apply(SelectBuilder $queryBuilder, string $filter, FilterParams $params): void
    {
        $forceFullText = false;
        $skipFullText = false;

        if (mb_strpos($filter, 'ft:') === 0) {
            $filter = mb_substr($filter, 3);
            $forceFullText = true;
        }

        $fullTextData = $this->composeFullTextSearchData($filter);

        if ($fullTextData && !$this->isFullTextSearchAllowed($fullTextData)) {
            $fullTextData = null;
        }

        if ($fullTextData && !$forceFullText && $this->toSkipFullText($filter)) {
            $skipFullText = true;
        }

        $fullTextWhere = $fullTextData && !$skipFullText ?
            $this->processFullTextSearch($queryBuilder, $fullTextData) : null;

        $fieldList = $this->getFieldList($forceFullText, $fullTextData);
        $filterData = $this->prepareFilterData($filter, $fieldList, $forceFullText, $fullTextWhere);

        $this->applyFilter($queryBuilder, $filterData);
    }

    private function composeFullTextSearchData(string $filter): ?FullTextSearchData
    {
        $composer = $this->fullTextSearchDataComposerFactory->create($this->entityType);

        $params = FullTextSearchDataComposerParams::create();

        return $composer->compose($filter, $params);
    }

    private function processFullTextSearch(SelectBuilder $queryBuilder, FullTextSearchData $data): WhereItem
    {
        $expression = $data->getExpression();

        $orderType = self::DEFAULT_FT_ORDER;

        $orderTypeMap = [
            'combined' => self::FT_ORDER_COMBINED,
            'relevance' => self::FT_ORDER_RELEVANCE,
            'original' => self::FT_ORDER_ORIGINAL,
        ];

        $mOrderType = $this->metadataProvider->getFullTextSearchOrderType($this->entityType);

        if ($mOrderType) {
            $orderType = $orderTypeMap[$mOrderType];
        }

        $previousOrderBy = $queryBuilder->build()->getOrder();

        $hasOrderBy = !empty($previousOrderBy);

        if (!$hasOrderBy || $orderType === self::FT_ORDER_RELEVANCE) {
            $queryBuilder->order([
                OrderExpr::create($expression)->withDesc()
            ]);
        } else if ($orderType === self::FT_ORDER_COMBINED) {
            $orderExpression =
                Expr::round(
                    Expr::divide($expression, $this->fullTextOrderRelevanceDivider)
                );

            $newOrderBy = array_merge(
                [OrderExpr::create($orderExpression)->withDesc()],
                $previousOrderBy
            );

            $queryBuilder->order($newOrderBy);
        }

        if ($this->fullTextRelevanceThreshold) {
            return Expr::greaterOrEqual(
                $expression,
                $this->fullTextRelevanceThreshold
            );
        }

        return Expr::notEqual($expression, 0);
    }

    private function toSkipFullText(string $filter): bool
    {
        $min = $this->config->getFullTextSearchMinLength();

        if ($min === null || strlen($filter) >= $min) {
            return false;
        }

        return
            !str_contains($filter, '*') &&
            !str_contains($filter, '"') &&
            !str_contains($filter, '+') &&
            !str_contains($filter, '-');
    }

    /**
     * @return string[]
     */
    private function getFieldList(bool $forceFullTextSearch, ?FullTextSearchData $fullTextData): array
    {
        if ($forceFullTextSearch) {
            return [];
        }

        $fullTextFieldList = $fullTextData ? $fullTextData->getFieldList() : [];

        $list = $this->metadataProvider->getTextFilterAttributeList($this->entityType) ?? self::DEFAULT_ATTRIBUTE_LIST;

        $list = array_diff($list, $fullTextFieldList);

        $list = array_values($list);

        return $this->accessFilterAttributeList($list);
    }

    /**
     * @param string[] $fieldList
     * @param ?WhereItem $fullTextWhere
     */
    private function prepareFilterData(
        string $filter,
        array $fieldList,
        bool $forceFullTextSearch,
        ?WhereItem $fullTextWhere,
    ): FilterData {

        $skipWildcards = false;

        if (mb_strpos($filter, '*') !== false) {
            $skipWildcards = true;
            $filter = str_replace('*', '%', $filter);
        }

        return FilterData::create($filter, $fieldList)
            ->withSkipWildcards($skipWildcards)
            ->withForceFullTextSearch($forceFullTextSearch)
            ->withFullTextSearchWhereItem($fullTextWhere);
    }

    private function applyFilter(SelectBuilder $queryBuilder, FilterData $filterData): void
    {
        $filterObj = $this->filterFactory->create($this->entityType, $this->user);

        $filterObj->apply($queryBuilder, $filterData);
    }

    private function isFullTextSearchAllowed(FullTextSearchData $data): bool
    {
        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList($this->entityType);
        $forbiddenFieldList = $this->acl->getScopeForbiddenFieldList($this->entityType);

        if ($forbiddenAttributeList === [] && $forbiddenFieldList === []) {
            return true;
        }

        foreach ($data->getFieldList() as $field) {
            if (
                in_array($field, $forbiddenFieldList, true) ||
                in_array($field, $forbiddenAttributeList, true)
            ) {
                return false;
            }
        }

        foreach ($data->getColumnList() as $column) {
            if (
                in_array($column, $forbiddenAttributeList, true) ||
                in_array($column, $forbiddenFieldList, true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string[] $list
     * @return string[]
     */
    private function accessFilterAttributeList(array $list): array
    {
        $list = array_filter($list, function ($it) {
            $entityType = $this->entityType;
            $attribute = $it;
            $isDotted = str_contains($it, '.');

            if ($isDotted) {
                [$link, $attribute] = explode('.', $it, 2);

                if (
                    !$this->acl->checkLink($this->entityType, $link) ||
                    in_array($link, $this->acl->getScopeForbiddenFieldList($this->entityType), true) ||
                    in_array($link, $this->acl->getScopeForbiddenLinkList($this->entityType), true)
                ) {
                    return false;
                }

                $entityType = $this->metadataProvider->getRelationEntityType($this->entityType, $link);

                if (!$entityType) {
                    // Intentionally. The error will be thrown down the line.
                    return true;
                }

                if (!$this->acl->tryCheck($entityType, Acl\Table::ACTION_READ)) {
                    return false;
                }
            }

            if (!$this->isAttributeAllowedForEntity($entityType, $attribute)) {
                return false;
            }

            if ($this->getSafeAttributeType($entityType, $attribute) === AttributeType::FOREIGN) {
                return $this->isForeignAttributeAllowed($entityType, $attribute, 0);
            }

            return true;
        });

        return array_values($list);
    }

    private function isAttributeAllowedForEntity(string $entityType, string $attribute): bool
    {
        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList($entityType);
        $forbiddenFieldList = $this->acl->getScopeForbiddenFieldList($entityType);

        if (
            in_array($attribute, $forbiddenAttributeList, true) ||
            in_array($attribute, $forbiddenFieldList, true)
        ) {
            return false;
        }

        if ($this->metadataProvider->getFieldType($entityType, $attribute) === FieldType::PERSON_NAME) {
            $ucName = ucfirst($attribute);
            $partList = ['first' . $ucName, 'last' . $ucName];
            $format = $this->config->getPersonNameFormat();

            if (
                $format === 'firstMiddleLast' ||
                $format === 'lastFirstMiddle'
            ) {
                $partList[] = 'middle' . $ucName;
            }

            foreach ($partList as $part) {
                if (
                    in_array($part, $forbiddenAttributeList, true) ||
                    in_array($part, $forbiddenFieldList, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    private function getSafeAttributeType(string $entityType, string $attribute): ?string
    {
        $type = $this->metadataProvider->tryGetAttributeType($entityType, $attribute);

        if ($type !== null) {
            return $type;
        }

        try {
            return $this->metadataProvider->getAttributeType($entityType, $attribute);
        } catch (\RuntimeException) {
            return null;
        }
    }

    private function isForeignAttributeAllowed(string $entityType, string $attribute, int $depth = 0): bool
    {
        if ($depth >= 4) {
            return false;
        }

        $link = $this->metadataProvider->getAttributeRelationParam($entityType, $attribute);

        if ($link === null || $link === '') {
            return false;
        }

        if (
            !$this->acl->checkLink($entityType, $link) ||
            in_array($link, $this->acl->getScopeForbiddenFieldList($entityType), true) ||
            in_array($link, $this->acl->getScopeForbiddenLinkList($entityType), true)
        ) {
            return false;
        }

        $foreignEntityType = $this->metadataProvider->getRelationEntityType($entityType, $link);

        if ($foreignEntityType === null || $foreignEntityType === '') {
            return false;
        }

        if (!$this->acl->tryCheck($foreignEntityType, Acl\Table::ACTION_READ)) {
            return false;
        }

        $foreign = $this->metadataProvider->getAttributeForeignParam($entityType, $attribute);
        $foreignAttrList = [];

        if (is_array($foreign)) {
            foreach ($foreign as $part) {
                if ($part === ' ') {
                    continue;
                }

                if (!is_string($part) || $part === '') {
                    return false;
                }

                $foreignAttrList[] = $part;
            }
        } elseif (is_string($foreign) && $foreign !== '') {
            $foreignAttrList[] = $foreign;
        }

        if ($foreignAttrList === []) {
            return false;
        }

        foreach ($foreignAttrList as $foreignAttr) {
            if (!$this->isAttributeAllowedForEntity($foreignEntityType, $foreignAttr)) {
                return false;
            }

            if (
                $this->getSafeAttributeType($foreignEntityType, $foreignAttr) === AttributeType::FOREIGN &&
                !$this->isForeignAttributeAllowed($foreignEntityType, $foreignAttr, $depth + 1)
            ) {
                return false;
            }
        }

        return true;
    }
}
