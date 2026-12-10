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

use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\Text\Filter\Data;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Part\Where\AndGroup;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Part\Where\OrGroupBuilder;
use Espo\ORM\Query\Part\Where\Comparison as Cmp;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Entity;
use PDO;
use RuntimeException;

class DefaultFilter implements Filter
{
    private const string PERSON_NAME_FORMAT_LAST_FIRST = 'lastFirst';
    private const string PERSON_NAME_FORMAT_LAST_FIRST_MIDDLE = 'lastFirstMiddle';
    private const string PERSON_NAME_FORMAT_FIRST_MIDDLE_LAST = 'firstMiddleLast';
    private const int PRE_RESOLVE_LIMIT = 1000;

    public function __construct(
        private string $entityType,
        private MetadataProvider $metadataProvider,
        private ConfigProvider $config,
        private ?EntityManager $entityManager = null,
    ) {}

    public function apply(SelectBuilder $queryBuilder, Data $data): void
    {
        $orGroupBuilder = OrGroup::createBuilder();

        foreach ($data->getAttributeList() as $attribute) {
            $this->applyAttribute($queryBuilder, $orGroupBuilder, $attribute, $data);
        }

        if ($data->getFullTextSearchWhereItem()) {
            $orGroupBuilder->add(
                $data->getFullTextSearchWhereItem()
            );
        }

        $orGroup = $orGroupBuilder->build();

        if ($orGroup->getItemCount() === 0) {
            $queryBuilder->where([Attribute::ID => null]);

            return;
        }

        $queryBuilder->where($orGroup);
    }

    /**
     * @todo AttributeFilterFactory.
     */
    private function applyAttribute(
        SelectBuilder $queryBuilder,
        OrGroupBuilder $orGroupBuilder,
        string $attribute,
        Data $data,
    ): void {

        $filter = $data->getFilter();
        $skipWildcards = $data->skipWildcards();

        $attributeType = $this->getAttributeTypeAndApplyJoin($queryBuilder, $attribute);

        if ($attributeType === Entity::INT) {
            if (is_numeric($filter)) {
                $orGroupBuilder->add(
                    Cmp::equal(
                        Expr::column($attribute),
                        intval($filter)
                    )
                );
            }

            return;
        }

        $isDirectAttribute = !str_contains($attribute, '.');
        $fieldType = $isDirectAttribute ?
            $this->metadataProvider->getFieldType($this->entityType, $attribute) :
            null;

        if (
            $fieldType === FieldType::EMAIL &&
            str_contains($filter, ' ')
        ) {
            return;
        }

        if ($fieldType === FieldType::PHONE) {
            if (!preg_match("#[0-9()\-+% ]+$#", $filter)) {
                return;
            }

            $hasPlus = str_starts_with($filter, '+');

            if ($this->config->usePhoneNumberNumericSearch()) {
                $attribute = $attribute . 'Numeric';

                $filter = preg_replace('/[^0-9%]/', '', $filter);
            }

            if (!$filter) {
                return;
            }

            if (
                $this->config->usePhoneNumberNumericSearch() &&
                $this->config->isPhoneNumberInternational() &&
                !$skipWildcards
            ) {
                $expression = $filter . '%';
                $patterns = [$expression];

                if (!$hasPlus) {
                    $preferredCodes = $this->config->getPreferredPhoneNumberCountryCodes();

                    foreach ($preferredCodes as $code) {
                        $patterns[] = $code . $expression;
                    }
                }

                if (
                    $attribute === 'phoneNumberNumeric' &&
                    $this->canPreResolve($data)
                ) {
                    $ids = $this->preResolvePhoneEntityIds($attribute, 'numeric', $patterns);

                    if ($ids !== null) {
                        if ($ids !== []) {
                            $orGroupBuilder->add(
                                Cmp::in(Expr::column(Attribute::ID), $ids)
                            );
                        }

                        return;
                    }
                }

                foreach ($patterns as $pattern) {
                    $orGroupBuilder->add(
                        Cmp::like(Expr::column($attribute), $pattern)
                    );
                }

                return;
            }
        }

        $expression = $filter;
        $useContains = false;

        if (!$skipWildcards) {
            $useContains = $this->checkWhetherToUseContains($attribute, $filter, $attributeType);

            $expression = $useContains ?
                '%' . $filter . '%' :
                $filter . '%';
        }

        $expression = addslashes($expression);

        if (
            $fieldType === FieldType::EMAIL &&
            $attribute === 'emailAddress' &&
            $this->canPreResolve($data)
        ) {
            $ids = $this->preResolveEmailEntityIds($expression);

            if ($ids !== null) {
                if ($ids !== []) {
                    $orGroupBuilder->add(
                        Cmp::in(Expr::column(Attribute::ID), $ids)
                    );
                }

                return;
            }
        }

        if (
            $fieldType === FieldType::PHONE &&
            ($attribute === 'phoneNumber' || $attribute === 'phoneNumberNumeric') &&
            $this->canPreResolve($data)
        ) {
            $column = $attribute === 'phoneNumberNumeric' ? 'numeric' : 'name';
            $ids = $this->preResolvePhoneEntityIds($attribute, $column, [$expression]);

            if ($ids !== null) {
                if ($ids !== []) {
                    $orGroupBuilder->add(
                        Cmp::in(Expr::column(Attribute::ID), $ids)
                    );
                }

                return;
            }
        }

        if (
            $isDirectAttribute &&
            $fieldType === FieldType::PERSON_NAME &&
            !$skipWildcards &&
            !$useContains &&
            $filter !== '' &&
            preg_match('/[\s\p{Z}]/u', $filter) === 0 &&
            !str_contains($filter, '%') &&
            !str_contains($filter, '_')
        ) {
            $personNameAttributeList = $this->getPersonNameAttributeList($attribute);

            if (
                $personNameAttributeList !== [] &&
                $this->hasStandardPersonNameLikeWhere($attribute, $personNameAttributeList, true)
            ) {
                foreach ($personNameAttributeList as $subAttribute) {
                    $orGroupBuilder->add(
                        Cmp::like(
                            Expr::column($subAttribute),
                            $expression
                        )
                    );
                }

                return;
            }
        }

        if (
            $isDirectAttribute &&
            $fieldType === FieldType::PERSON_NAME &&
            !$skipWildcards &&
            !$useContains &&
            !in_array(
                $this->config->getPersonNameFormat(),
                [
                    self::PERSON_NAME_FORMAT_FIRST_MIDDLE_LAST,
                    self::PERSON_NAME_FORMAT_LAST_FIRST_MIDDLE,
                ],
                true
            ) &&
            preg_match('/\A([^\s\p{Z}%_\\\\]+) ([^\s\p{Z}%_\\\\]+)\z/u', $filter, $matches) === 1
        ) {
            $suffix = ucfirst($attribute);
            $firstName = 'first' . $suffix;
            $lastName = 'last' . $suffix;

            if (
                $this->metadataProvider->hasAttribute($this->entityType, $firstName) &&
                $this->metadataProvider->hasAttribute($this->entityType, $lastName) &&
                $this->hasStandardPersonNameLikeWhere($attribute, [$firstName, $lastName], false)
            ) {
                $t1Expression = addslashes($matches[1]);
                $t2PrefixExpression = addslashes($matches[2] . '%');

                $orGroupBuilder->add(
                    Cmp::like(Expr::column($firstName), $expression)
                );
                $orGroupBuilder->add(
                    Cmp::like(Expr::column($lastName), $expression)
                );
                $orGroupBuilder->add(
                    AndGroup::create(
                        Cmp::like(Expr::column($firstName), $t1Expression),
                        Cmp::like(Expr::column($lastName), $t2PrefixExpression),
                    )
                );
                $orGroupBuilder->add(
                    AndGroup::create(
                        Cmp::like(Expr::column($lastName), $t1Expression),
                        Cmp::like(Expr::column($firstName), $t2PrefixExpression),
                    )
                );

                return;
            }
        }

        $orGroupBuilder->add(
            Cmp::like(
                Expr::column($attribute),
                $expression
            )
        );
    }

    /**
     * @return string[]
     */
    private function getPersonNameAttributeList(string $attribute): array
    {
        $suffix = ucfirst($attribute);

        $firstName = 'first' . $suffix;
        $lastName = 'last' . $suffix;
        $middleName = 'middle' . $suffix;

        $candidateList = match ($this->config->getPersonNameFormat()) {
            self::PERSON_NAME_FORMAT_LAST_FIRST => [$lastName, $firstName],
            self::PERSON_NAME_FORMAT_LAST_FIRST_MIDDLE => [$lastName, $firstName, $middleName],
            self::PERSON_NAME_FORMAT_FIRST_MIDDLE_LAST => [$firstName, $middleName, $lastName],
            default => [$firstName, $lastName],
        };

        return array_values(
            array_filter(
                $candidateList,
                fn (string $subAttribute): bool =>
                    $this->metadataProvider->hasAttribute($this->entityType, $subAttribute)
            )
        );
    }

    private function getAttributeTypeAndApplyJoin(SelectBuilder $queryBuilder, string $attribute): string
    {
        if (str_contains($attribute, '.')) {
            [$link, $foreignField] = explode('.', $attribute);

            $foreignEntityType = $this->metadataProvider->getRelationEntityType($this->entityType, $link);

            if (!$foreignEntityType) {
                throw new RuntimeException("Bad relation in text filter field '$attribute'.");
            }

            if ($this->metadataProvider->getRelationType($this->entityType, $link) === Entity::HAS_MANY) {
                $queryBuilder->distinct();
            }

            $queryBuilder->leftJoin($link);

            return $this->metadataProvider->getAttributeType($foreignEntityType, $foreignField);
        }

        $attributeType = $this->metadataProvider->getAttributeType($this->entityType, $attribute);

        if ($attributeType === Entity::FOREIGN) {
            $link = $this->metadataProvider->getAttributeRelationParam($this->entityType, $attribute);

            if ($link) {
                $queryBuilder->leftJoin($link);
            }
        }

        return $attributeType;
    }

    private function checkWhetherToUseContains(string $attribute, string $filter, string $attributeType): bool
    {
        if (mb_strlen($filter) < $this->config->getMinLengthForContentSearch()) {
            return false;
        }

        if ($attributeType === Entity::TEXT) {
            return true;
        }

        if (in_array($attribute, $this->metadataProvider->getUseContainsAttributeList($this->entityType))) {
            return true;
        }

        if (
            $attributeType === Entity::VARCHAR &&
            $this->config->useContainsForVarchar()
        ) {
            return true;
        }

        return false;
    }

    private function canPreResolve(Data $data): bool
    {
        return $this->entityManager !== null &&
            (
                count($data->getAttributeList()) > 1 ||
                $data->getFullTextSearchWhereItem() !== null
            );
    }

    private function isPrefixOnlyPattern(string $pattern): bool
    {
        return $pattern !== '' &&
            !str_starts_with($pattern, '%') &&
            !str_starts_with($pattern, '_');
    }

    /**
     * @return ?string[]
     */
    private function preResolveEmailEntityIds(string $expression): ?array
    {
        if (
            $this->entityManager === null ||
            !$this->isPrefixOnlyPattern($expression)
        ) {
            return null;
        }

        $defs = $this->entityManager->getDefs();

        if (
            !$defs->hasEntity($this->entityType) ||
            !$defs->hasEntity('EntityEmailAddress') ||
            !$defs->hasEntity('EmailAddress') ||
            !$defs->getEntity('EntityEmailAddress')->hasAttribute(Attribute::DELETED)
        ) {
            return null;
        }

        $entityDefs = $defs->getEntity($this->entityType);

        if (
            !$entityDefs->hasAttribute(Attribute::ID) ||
            !$entityDefs->hasAttribute('emailAddress') ||
            !$entityDefs->hasRelation('emailAddresses')
        ) {
            return null;
        }

        $attrDefs = $entityDefs->getAttribute('emailAddress');

        if (
            !$attrDefs->isNotStorable() ||
            $attrDefs->getType() === Entity::FOREIGN ||
            !$this->hasStandardEmailLikeWhere($attrDefs->getParam('where'))
        ) {
            return null;
        }

        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from('EntityEmailAddress', 'eea')
            ->distinct()
            ->select(['entityId'])
            ->join(
                'EmailAddress',
                'emailAddress',
                [
                    'emailAddress.id:' => 'eea.emailAddressId',
                    'emailAddress.deleted' => false,
                ]
            )
            ->where([
                'eea.entityType' => $this->entityType,
            ])
            ->where(
                Cmp::like(
                    Expr::column('emailAddress.lower'),
                    Expr::lowerCase(Expr::value($expression))
                )
            )
            ->limit(0, self::PRE_RESOLVE_LIMIT + 1)
            ->build();

        return $this->executePreResolveQuery($query);
    }

    /**
     * @param non-empty-list<string> $patterns
     * @return ?string[]
     */
    private function preResolvePhoneEntityIds(
        string $attribute,
        string $column,
        array $patterns,
    ): ?array {
        if ($this->entityManager === null) {
            return null;
        }

        foreach ($patterns as $pattern) {
            if (!$this->isPrefixOnlyPattern($pattern)) {
                return null;
            }
        }

        $defs = $this->entityManager->getDefs();

        if (
            !$defs->hasEntity($this->entityType) ||
            !$defs->hasEntity('EntityPhoneNumber') ||
            !$defs->hasEntity('PhoneNumber') ||
            !$defs->getEntity('EntityPhoneNumber')->hasAttribute(Attribute::DELETED)
        ) {
            return null;
        }

        $entityDefs = $defs->getEntity($this->entityType);

        if (
            !$entityDefs->hasAttribute(Attribute::ID) ||
            !$entityDefs->hasAttribute($attribute) ||
            !$entityDefs->hasRelation('phoneNumbers')
        ) {
            return null;
        }

        $attrDefs = $entityDefs->getAttribute($attribute);

        if (
            !$attrDefs->isNotStorable() ||
            $attrDefs->getType() === Entity::FOREIGN ||
            !$this->hasStandardPhoneLikeWhere($attrDefs->getParam('where'), $column)
        ) {
            return null;
        }

        $queryBuilder = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from('EntityPhoneNumber', 'epn')
            ->distinct()
            ->select(['entityId'])
            ->join(
                'PhoneNumber',
                'phoneNumber',
                [
                    'phoneNumber.id:' => 'epn.phoneNumberId',
                    'phoneNumber.deleted' => false,
                ]
            )
            ->where([
                'epn.entityType' => $this->entityType,
            ]);

        if (count($patterns) === 1) {
            $queryBuilder->where(
                Cmp::like(Expr::column('phoneNumber.' . $column), $patterns[0])
            );
        } else {
            $orItems = [];

            foreach ($patterns as $pattern) {
                $orItems[] = Cmp::like(Expr::column('phoneNumber.' . $column), $pattern);
            }

            $queryBuilder->where(OrGroup::create(...$orItems));
        }

        $query = $queryBuilder
            ->limit(0, self::PRE_RESOLVE_LIMIT + 1)
            ->build();

        return $this->executePreResolveQuery($query);
    }

    /**
     * @return ?string[]
     */
    private function executePreResolveQuery(Select $query): ?array
    {
        if ($this->entityManager === null) {
            return null;
        }

        $sth = $this->entityManager->getQueryExecutor()->execute($query);

        /** @var array<int|string, string> $idMap */
        $idMap = [];
        $rowCount = 0;

        while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }

            $rowCount++;

            if ($rowCount > self::PRE_RESOLVE_LIMIT) {
                $sth->closeCursor();

                return null;
            }

            $rawId = $row['entityId'] ?? null;

            if (!is_string($rawId) && !is_int($rawId)) {
                continue;
            }

            $idStr = (string) $rawId;

            if ($idStr === '') {
                continue;
            }

            $idMap[$idStr] = $idStr;
        }

        return array_values($idMap);
    }

    /**
     * @param string[] $subAttributeList
     */
    private function hasStandardPersonNameLikeWhere(
        string $attribute,
        array $subAttributeList,
        bool $allowMiddleFormats,
    ): bool {
        if ($this->entityManager === null) {
            return true;
        }

        $defs = $this->entityManager->getDefs();

        if (!$defs->hasEntity($this->entityType)) {
            return false;
        }

        $entityDefs = $defs->getEntity($this->entityType);

        if (!$entityDefs->hasAttribute($attribute)) {
            return false;
        }

        $attrDefs = $entityDefs->getAttribute($attribute);

        if (
            !$attrDefs->isNotStorable() ||
            $attrDefs->getType() === Entity::FOREIGN
        ) {
            return false;
        }

        $suffix = ucfirst($attribute);
        $firstName = 'first' . $suffix;
        $lastName = 'last' . $suffix;
        $middleName = 'middle' . $suffix;

        $format = $this->config->getPersonNameFormat();
        $isMiddleFormat = $format === self::PERSON_NAME_FORMAT_FIRST_MIDDLE_LAST ||
            $format === self::PERSON_NAME_FORMAT_LAST_FIRST_MIDDLE;

        if ($isMiddleFormat && !$allowMiddleFormats) {
            return false;
        }

        $requiredSubAttributes = $isMiddleFormat ?
            [$firstName, $middleName, $lastName] :
            [$firstName, $lastName];

        foreach ($requiredSubAttributes as $subAttribute) {
            if (!in_array($subAttribute, $subAttributeList, true)) {
                return false;
            }

            if (!$entityDefs->hasAttribute($subAttribute)) {
                return false;
            }

            $subAttrDefs = $entityDefs->getAttribute($subAttribute);

            if (
                $subAttrDefs->isNotStorable() ||
                $subAttrDefs->getType() === Entity::FOREIGN
            ) {
                return false;
            }
        }

        $expectedOr = [
            $firstName . '*' => '{value}',
            $lastName . '*' => '{value}',
            "CONCAT:($firstName, ' ', $lastName)*" => '{value}',
            "CONCAT:($lastName, ' ', $firstName)*" => '{value}',
        ];

        if ($format === self::PERSON_NAME_FORMAT_FIRST_MIDDLE_LAST) {
            $expectedOr[$middleName . '*'] = '{value}';
            $expectedOr["CONCAT:($firstName, ' ', $middleName, ' ', $lastName)*"] = '{value}';
        } elseif ($format === self::PERSON_NAME_FORMAT_LAST_FIRST_MIDDLE) {
            $expectedOr[$middleName . '*'] = '{value}';
            $expectedOr["CONCAT:($lastName, ' ', $firstName, ' ', $middleName)*"] = '{value}';
        }

        return $this->matchesStandardLikeWhere(
            $attrDefs->getParam('where'),
            ['OR' => $expectedOr]
        );
    }

    private function hasStandardEmailLikeWhere(mixed $whereParam): bool
    {
        return $this->matchesStandardLikeWhere(
            $whereParam,
            [
                'id=s' => [
                    'from' => 'EntityEmailAddress',
                    'select' => ['entityId'],
                    'joins' => [
                        [
                            'emailAddress',
                            'emailAddress',
                            [
                                'emailAddress.id:' => 'emailAddressId',
                                'emailAddress.deleted' => false,
                            ],
                        ],
                    ],
                    'whereClause' => [
                        Attribute::DELETED => false,
                        'entityType' => $this->entityType,
                        'LIKE:(emailAddress.lower, LOWER:({value})):' => null,
                    ],
                ],
            ]
        );
    }

    private function hasStandardPhoneLikeWhere(mixed $whereParam, string $column): bool
    {
        return $this->matchesStandardLikeWhere(
            $whereParam,
            [
                'id=s' => [
                    'from' => 'EntityPhoneNumber',
                    'select' => ['entityId'],
                    'joins' => [
                        [
                            'phoneNumber',
                            'phoneNumber',
                            [
                                'phoneNumber.id:' => 'phoneNumberId',
                                'phoneNumber.deleted' => false,
                            ],
                        ],
                    ],
                    'whereClause' => [
                        Attribute::DELETED => false,
                        'entityType' => $this->entityType,
                        'phoneNumber.' . $column . '*' => '{value}',
                    ],
                ],
            ]
        );
    }

    /**
     * @param array<int|string, mixed> $expectedWhereClause
     */
    private function matchesStandardLikeWhere(
        mixed $whereParam,
        array $expectedWhereClause,
    ): bool {
        if (!is_array($whereParam)) {
            return false;
        }

        $likeDefs = $whereParam['LIKE'] ?? null;

        if (!is_array($likeDefs)) {
            return false;
        }

        if (
            !empty($likeDefs['sql']) ||
            !empty($likeDefs['customJoin']) ||
            !empty($likeDefs['joins']) ||
            !empty($likeDefs['leftJoins']) ||
            !empty($likeDefs['distinct'])
        ) {
            return false;
        }

        $allowedKeys = [
            'whereClause' => true,
            'sql' => true,
            'customJoin' => true,
            'joins' => true,
            'leftJoins' => true,
            'distinct' => true,
        ];

        if (array_diff_key($likeDefs, $allowedKeys) !== []) {
            return false;
        }

        return $this->matchesArrayStrictly($likeDefs['whereClause'] ?? null, $expectedWhereClause);
    }

    /**
     * @param array<int|string, mixed> $expected
     */
    private function matchesArrayStrictly(mixed $actual, array $expected): bool
    {
        if (!is_array($actual) || count($actual) !== count($expected)) {
            return false;
        }

        foreach ($expected as $key => $expectedValue) {
            if (!array_key_exists($key, $actual)) {
                return false;
            }

            $actualValue = $actual[$key];

            if (is_array($expectedValue)) {
                if (!$this->matchesArrayStrictly($actualValue, $expectedValue)) {
                    return false;
                }

                continue;
            }

            if ($actualValue !== $expectedValue) {
                return false;
            }
        }

        return true;
    }
}
