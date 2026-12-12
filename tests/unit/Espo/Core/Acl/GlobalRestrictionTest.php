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

namespace tests\unit\Espo\Core\Acl;

use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Utils\Cache\DataCacheAccess;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use PHPUnit\Framework\TestCase;

class GlobalRestrictionTest extends TestCase
{
    public function testB1m2aGlobalRestrictionIncludesEntityAclOnlyOrmDefsAttributes(): void
    {
        $entityDefs = [
            'User' => [
                'fields' => [
                    'userName' => ['type' => 'varchar'],
                ],
                'links' => [],
            ],
            'OAuthAuthorizationCode' => [
                'fields' => [
                    'id' => ['type' => 'id'],
                ],
                'links' => [],
            ],
            'Attachment' => [
                'fields' => [
                    'name' => ['type' => 'varchar'],
                ],
                'links' => [],
            ],
        ];

        $entityAcl = [
            'User' => [
                'fields' => [
                    'deleteId' => ['forbidden' => true],
                ],
            ],
            'OAuthAuthorizationCode' => [
                'fields' => [
                    'identifier' => ['forbidden' => true],
                ],
            ],
            'Preferences' => [
                'fields' => [
                    'data' => ['forbidden' => true],
                ],
            ],
            'Attachment' => [
                'fields' => [
                    'sourceId' => ['readOnly' => true],
                ],
            ],
        ];

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static function (array|string $path) use ($entityDefs, $entityAcl): mixed {
                $keys = is_string($path) ? explode('.', $path) : $path;
                $root = match ($keys[0] ?? null) {
                    'entityDefs' => $entityDefs,
                    'entityAcl' => $entityAcl,
                    default => null,
                };
                if ($root === null) {
                    return null;
                }
                $cursor = $root;
                for ($i = 1; $i < count($keys); $i++) {
                    if (!is_array($cursor) || !array_key_exists($keys[$i], $cursor)) {
                        return null;
                    }
                    $cursor = $cursor[$keys[$i]];
                }

                return $cursor;
            });

        $fieldUtil = new FieldUtil($metadata);
        $capturedLoader = null;
        $dataCacheAccess = $this->createMock(DataCacheAccess::class);
        $dataCacheAccess->method('init')
            ->willReturnCallback(static function (string $key, callable $loader) use (&$capturedLoader): void {
                $capturedLoader = $loader;
            });
        $dataCacheAccess->method('get')
            ->willReturnCallback(static function () use (&$capturedLoader): mixed {
                return $capturedLoader !== null ? $capturedLoader() : null;
            });

        $restriction = new GlobalRestriction($metadata, $fieldUtil, $dataCacheAccess);

        $this->assertContains(
            'deleteId',
            $restriction->getScopeRestrictedAttributeList('User', GlobalRestriction::TYPE_FORBIDDEN),
            'B1m-2a/MED-4: User.deleteId (entityAcl-only) must be included in TYPE_FORBIDDEN attributes.'
        );
        $this->assertContains(
            'identifier',
            $restriction->getScopeRestrictedAttributeList('OAuthAuthorizationCode', GlobalRestriction::TYPE_FORBIDDEN),
            'B1m-2a/MED-4: OAuthAuthorizationCode.identifier (entityAcl-only) must be included in TYPE_FORBIDDEN.'
        );
        $this->assertContains(
            'data',
            $restriction->getScopeRestrictedAttributeList('Preferences', GlobalRestriction::TYPE_FORBIDDEN),
            'B1m-2a/MED-4: Preferences.data (entityAcl-only scope & field) must be included in TYPE_FORBIDDEN.'
        );
        $this->assertContains(
            'sourceId',
            $restriction->getScopeRestrictedAttributeList('Attachment', GlobalRestriction::TYPE_READ_ONLY),
            'B1m-2a/MED-4: Attachment.sourceId (entityAcl-only) must be included in TYPE_READ_ONLY.'
        );
    }

    public function testDeleteIdFlagMarksDeleteIdForbiddenWithoutEntityAclEntry(): void
    {
        $entityDefs = [
            'CustomDeleteIdWithField' => [
                'deleteId' => true,
                'fields' => [
                    'name' => ['type' => 'varchar'],
                    'deleteId' => ['type' => 'varchar'],
                ],
                'links' => [],
            ],
            'CustomDeleteIdWithoutField' => [
                'deleteId' => true,
                'fields' => [
                    'name' => ['type' => 'varchar'],
                ],
                'links' => [],
            ],
            'CustomWithoutDeleteId' => [
                'fields' => [
                    'name' => ['type' => 'varchar'],
                    'deleteId' => ['type' => 'varchar'],
                ],
                'links' => [],
            ],
        ];

        $entityAcl = [];

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static function (array|string $path) use ($entityDefs, $entityAcl): mixed {
                $keys = is_string($path) ? explode('.', $path) : $path;
                $root = match ($keys[0] ?? null) {
                    'entityDefs' => $entityDefs,
                    'entityAcl' => $entityAcl,
                    default => null,
                };
                if ($root === null) {
                    return null;
                }
                $cursor = $root;
                for ($i = 1; $i < count($keys); $i++) {
                    if (!is_array($cursor) || !array_key_exists($keys[$i], $cursor)) {
                        return null;
                    }
                    $cursor = $cursor[$keys[$i]];
                }

                return $cursor;
            });

        $fieldUtil = new FieldUtil($metadata);
        $capturedLoader = null;
        $dataCacheAccess = $this->createMock(DataCacheAccess::class);
        $dataCacheAccess->method('init')
            ->willReturnCallback(static function (string $key, callable $loader) use (&$capturedLoader): void {
                $capturedLoader = $loader;
            });
        $dataCacheAccess->method('get')
            ->willReturnCallback(static function () use (&$capturedLoader): mixed {
                return $capturedLoader !== null ? $capturedLoader() : null;
            });

        $restriction = new GlobalRestriction($metadata, $fieldUtil, $dataCacheAccess);

        foreach (['CustomDeleteIdWithField', 'CustomDeleteIdWithoutField'] as $scope) {
            $this->assertContains(
                'deleteId',
                $restriction->getScopeRestrictedFieldList($scope, GlobalRestriction::TYPE_FORBIDDEN),
                "AUDIT-F5: {$scope}.deleteId must be in TYPE_FORBIDDEN fields even with no entityAcl entry."
            );
            $this->assertContains(
                'deleteId',
                $restriction->getScopeRestrictedAttributeList($scope, GlobalRestriction::TYPE_FORBIDDEN),
                "AUDIT-F5: {$scope}.deleteId must be in TYPE_FORBIDDEN attributes even with no entityAcl entry."
            );
            $this->assertNotContains(
                'name',
                $restriction->getScopeRestrictedAttributeList($scope, GlobalRestriction::TYPE_FORBIDDEN),
                "AUDIT-F5: {$scope}.name must remain unrestricted."
            );
        }

        // Negative control: entity without entityDefs.<Scope>.deleteId = true must not auto-forbid deleteId.
        $this->assertNotContains(
            'deleteId',
            $restriction->getScopeRestrictedFieldList('CustomWithoutDeleteId', GlobalRestriction::TYPE_FORBIDDEN),
            'AUDIT-F5: Scope without entityDefs.deleteId=true must not auto-forbid deleteId field.'
        );
        $this->assertNotContains(
            'deleteId',
            $restriction->getScopeRestrictedAttributeList('CustomWithoutDeleteId', GlobalRestriction::TYPE_FORBIDDEN),
            'AUDIT-F5: Scope without entityDefs.deleteId=true must not auto-forbid deleteId attribute.'
        );
    }

    public function testRound32GlobalRestrictionPropagatesCurrencyConvertedAndDependentFields(): void
    {
        $realCurrencyFieldDefs = json_decode(
            (string) file_get_contents('application/Espo/Resources/metadata/fields/currency.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $entityDefs = [
            'Lead' => [
                'fields' => [
                    'opportunityAmount' => ['type' => 'currency', 'disabled' => true],
                    'opportunityAmountConverted' => ['type' => 'currencyConverted'],
                    'opportunityAmountCurrency' => ['type' => 'enum'],
                ],
                'links' => [],
            ],
            'CustomInvoice' => [
                'fields' => [
                    'budget' => ['type' => 'currency'],
                    'budgetConverted' => ['type' => 'currencyConverted'],
                    'budgetCurrency' => ['type' => 'enum'],
                ],
                'links' => [],
            ],
            'Opportunity' => [
                'fields' => [
                    'amount' => ['type' => 'currency'],
                    'amountConverted' => ['type' => 'currencyConverted'],
                    'amountWeightedConverted' => ['type' => 'currencyConverted'],
                ],
                'links' => [],
            ],
            'Email' => [
                'fields' => [
                    'bcc' => ['type' => 'varchar'],
                    'bccEmailAddresses' => ['type' => 'linkMultiple'],
                    'addressNameMap' => ['type' => 'jsonObject'],
                    'body' => ['type' => 'text'],
                    'bodyPlain' => ['type' => 'text'],
                ],
                'links' => [
                    'bccEmailAddresses' => ['type' => 'hasMany', 'entity' => 'EmailAddress'],
                ],
            ],
        ];

        $entityAcl = [
            'CustomInvoice' => [
                'fields' => [
                    'budget' => ['onlyAdmin' => true],
                ],
            ],
            'Opportunity' => [
                'fields' => [
                    'amount' => ['onlyAdmin' => true],
                ],
            ],
            'Email' => [
                'fields' => [
                    'bcc' => ['onlyAdmin' => true],
                    'body' => ['onlyAdmin' => true],
                ],
            ],
        ];

        $fieldsMeta = [
            'currency' => $realCurrencyFieldDefs,
            'currencyConverted' => ['actualFields' => ['']],
            'enum' => ['actualFields' => ['']],
            'varchar' => ['actualFields' => ['']],
            'text' => ['actualFields' => ['']],
            'jsonObject' => ['actualFields' => ['']],
            'linkMultiple' => ['actualFields' => ['ids', 'names']],
        ];

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static function (array|string $path) use ($entityDefs, $entityAcl, $fieldsMeta): mixed {
                $keys = is_string($path) ? explode('.', $path) : $path;
                $root = match ($keys[0] ?? null) {
                    'entityDefs' => $entityDefs,
                    'entityAcl' => $entityAcl,
                    'fields' => $fieldsMeta,
                    default => null,
                };
                if ($root === null) {
                    return null;
                }
                $cursor = $root;
                for ($i = 1; $i < count($keys); $i++) {
                    if (!is_array($cursor) || !array_key_exists($keys[$i], $cursor)) {
                        return null;
                    }
                    $cursor = $cursor[$keys[$i]];
                }

                return $cursor;
            });

        $fieldUtil = new FieldUtil($metadata);
        $capturedLoader = null;
        $dataCacheAccess = $this->createMock(DataCacheAccess::class);
        $dataCacheAccess->method('init')->willReturnCallback(static function (string $key, callable $loader) use (&$capturedLoader): void {
            $capturedLoader = $loader;
        });
        $dataCacheAccess->method('get')->willReturnCallback(static function () use (&$capturedLoader): mixed {
            return $capturedLoader !== null ? $capturedLoader() : null;
        });

        $restriction = new GlobalRestriction($metadata, $fieldUtil, $dataCacheAccess);

        // 1. Disabled Lead.opportunityAmount -> Lead.opportunityAmountConverted & opportunityAmountCurrency forbidden.
        $this->assertContains(
            'opportunityAmountConverted',
            $restriction->getScopeRestrictedFieldList('Lead', GlobalRestriction::TYPE_FORBIDDEN),
            'R32-MH5: Disabled Lead.opportunityAmount must propagate TYPE_FORBIDDEN to opportunityAmountConverted field.'
        );
        $this->assertContains(
            'opportunityAmountConverted',
            $restriction->getScopeRestrictedAttributeList('Lead', GlobalRestriction::TYPE_FORBIDDEN),
            'R32-MH5: Disabled Lead.opportunityAmount must propagate TYPE_FORBIDDEN to opportunityAmountConverted attribute.'
        );
        $this->assertContains(
            'opportunityAmountCurrency',
            $restriction->getScopeRestrictedFieldList('Lead', GlobalRestriction::TYPE_FORBIDDEN),
            'QA M1: Disabled Lead.opportunityAmount must propagate TYPE_FORBIDDEN to opportunityAmountCurrency field.'
        );

        // 2. onlyAdmin CustomInvoice.budget -> budgetConverted & budgetCurrency onlyAdmin.
        $this->assertContains(
            'budgetConverted',
            $restriction->getScopeRestrictedFieldList('CustomInvoice', GlobalRestriction::TYPE_ONLY_ADMIN),
            'R32-MH5: onlyAdmin CustomInvoice.budget must propagate to budgetConverted field.'
        );
        $this->assertContains(
            'budgetConverted',
            $restriction->getScopeRestrictedAttributeList('CustomInvoice', GlobalRestriction::TYPE_ONLY_ADMIN),
            'R32-MH5: onlyAdmin CustomInvoice.budget must propagate to budgetConverted attribute.'
        );
        $this->assertContains(
            'budgetCurrency',
            $restriction->getScopeRestrictedFieldList('CustomInvoice', GlobalRestriction::TYPE_ONLY_ADMIN),
            'QA M1: onlyAdmin CustomInvoice.budget must propagate to budgetCurrency field.'
        );

        // 3. onlyAdmin Opportunity.amount -> BOTH amountConverted and amountWeightedConverted onlyAdmin.
        $this->assertContains('amountConverted', $restriction->getScopeRestrictedFieldList('Opportunity', GlobalRestriction::TYPE_ONLY_ADMIN));
        $this->assertContains('amountWeightedConverted', $restriction->getScopeRestrictedFieldList('Opportunity', GlobalRestriction::TYPE_ONLY_ADMIN));
        $this->assertContains('amountWeightedConverted', $restriction->getScopeRestrictedAttributeList('Opportunity', GlobalRestriction::TYPE_ONLY_ADMIN));

        // 4. onlyAdmin Email.bcc -> bccEmailAddresses (field, attr, link) + addressNameMap; Email.body -> bodyPlain.
        $this->assertContains('bccEmailAddresses', $restriction->getScopeRestrictedFieldList('Email', GlobalRestriction::TYPE_ONLY_ADMIN));
        $this->assertContains('addressNameMap', $restriction->getScopeRestrictedFieldList('Email', GlobalRestriction::TYPE_ONLY_ADMIN));
        $this->assertContains('addressNameMap', $restriction->getScopeRestrictedAttributeList('Email', GlobalRestriction::TYPE_ONLY_ADMIN));
        $this->assertContains('bccEmailAddresses', $restriction->getScopeRestrictedLinkList('Email', GlobalRestriction::TYPE_ONLY_ADMIN));
        $this->assertContains('bodyPlain', $restriction->getScopeRestrictedFieldList('Email', GlobalRestriction::TYPE_ONLY_ADMIN));
        $this->assertContains('bodyPlain', $restriction->getScopeRestrictedAttributeList('Email', GlobalRestriction::TYPE_ONLY_ADMIN));
    }
}
