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
}
