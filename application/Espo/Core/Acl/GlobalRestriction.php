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

namespace Espo\Core\Acl;

use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Cache\DataCacheAccess;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;

use stdClass;

/**
 * Lists of restricted fields can be obtained from here. Restricted fields
 * are specified in metadata > entityAcl.
 */
class GlobalRestriction
{
    /** Totally forbidden. */
    public const string TYPE_FORBIDDEN = 'forbidden';
    /** Reading forbidden, writing allowed. */
    public const string TYPE_INTERNAL = 'internal';
    /** Forbidden for non-admin users. */
    public const string TYPE_ONLY_ADMIN = 'onlyAdmin';
    /** Read-only for all users. */
    public const string TYPE_READ_ONLY = 'readOnly';
    /** Read-only for non-admin users. */
    public const string TYPE_NON_ADMIN_READ_ONLY = 'nonAdminReadOnly';

    /**
     * @var array<int, self::TYPE_*>
     */
    private $fieldTypeList = [
        self::TYPE_FORBIDDEN,
        self::TYPE_INTERNAL,
        self::TYPE_ONLY_ADMIN,
        self::TYPE_READ_ONLY,
        self::TYPE_NON_ADMIN_READ_ONLY,
    ];

    /**
     * @var array<int, self::TYPE_*>
     */
    private $linkTypeList = [
        self::TYPE_FORBIDDEN,
        self::TYPE_INTERNAL,
        self::TYPE_ONLY_ADMIN,
        self::TYPE_READ_ONLY,
        self::TYPE_NON_ADMIN_READ_ONLY,
    ];

    /**
     * Types that should also be taken from entityDefs.
     * @var array<int, self::TYPE_*>
     */
    private array $entityDefsTypeList = [
        self::TYPE_READ_ONLY,
    ];

    private string $cacheKey = 'entityAcl';

    public function __construct(
        private Metadata $metadata,
        private FieldUtil $fieldUtil,
        private DataCacheAccess $dataCacheAccess,
    ) {

        $this->dataCacheAccess->init(
            key: $this->cacheKey,
            loader: fn () => $this->buildData(),
        );
    }

    private function buildData(): stdClass
    {
        /** @var string[] $scopeList */
        $scopeList = array_values(array_unique(array_merge(
            array_keys($this->metadata->get(['entityDefs']) ?? []),
            array_keys($this->metadata->get(['entityAcl']) ?? []),
        )));

        $data = (object) [];

        foreach ($scopeList as $scope) {
            /** @var string[] $fieldList */
            $fieldList = array_values(array_unique(array_merge(
                array_keys($this->metadata->get(['entityDefs', $scope, 'fields']) ?? []),
                array_keys($this->metadata->get(['entityAcl', $scope, 'fields']) ?? []),
            )));

            if ($this->metadata->get(['entityDefs', $scope, 'deleteId'])) {
                $fieldList[] = 'deleteId';
                $fieldList = array_values(array_unique($fieldList));
            }
            /** @var string[] $linkList */
            $linkList = array_values(array_unique(array_merge(
                array_keys($this->metadata->get(['entityDefs', $scope, 'links']) ?? []),
                array_keys($this->metadata->get(['entityAcl', $scope, 'links']) ?? []),
            )));

            $isNotEmpty = false;

            $scopeData = (object) [
                'fields' => (object) [],
                'attributes' => (object) [],
                'links' => (object) [],
            ];

            foreach ($this->fieldTypeList as $type) {
                $resultFieldList = [];
                $resultAttributeList = [];

                foreach ($fieldList as $field) {
                    $value = $this->metadata->get(['entityAcl', $scope, 'fields', $field, $type]);

                    if (!$value && in_array($type, $this->entityDefsTypeList)) {
                        $value = $this->metadata->get(['entityDefs', $scope, 'fields', $field, $type]);
                    }

                    if (
                        $type === self::TYPE_FORBIDDEN &&
                        (
                            $this->metadata->get("entityDefs.$scope.fields.$field.disabled") ||
                            ($field === 'deleteId' && $this->metadata->get(['entityDefs', $scope, 'deleteId']))
                        )
                    ) {
                        $value = true;
                    }

                    if (
                        $type === self::TYPE_INTERNAL &&
                        $this->metadata->get("entityDefs.$scope.fields.$field.type") === FieldType::PASSWORD
                    ) {
                        $value = true;
                    }

                    if (!$value) {
                        continue;
                    }

                    $isNotEmpty = true;

                    $resultFieldList[] = $field;

                    $attributeList = $this->fieldUtil->getAttributeList($scope, $field);

                    if ($attributeList === []) {
                        $attributeList = [$field];
                    }

                    foreach ($attributeList as $attribute) {
                        $resultAttributeList[] = $attribute;
                    }
                }

                $scopeData->fields->$type = $resultFieldList;
                $scopeData->attributes->$type = array_values(array_unique($resultAttributeList));
            }

            foreach ($this->linkTypeList as $type) {
                $resultLinkList = [];

                foreach ($linkList as $link) {
                    $value = $this->metadata->get(['entityAcl', $scope, 'links', $link, $type]);

                    if (!$value && in_array($type, $this->entityDefsTypeList)) {
                        $value = $this->metadata->get(['entityDefs', $scope, 'links', $link, $type]);
                    }

                    if (
                        $type === self::TYPE_FORBIDDEN &&
                        $this->metadata->get("entityDefs.$scope.links.$link.disabled")
                    ) {
                        $value = true;
                    }

                    if (!$value) {
                        continue;
                    }

                    $isNotEmpty = true;

                    $resultLinkList[] = $link;
                }

                $scopeData->links->$type = $resultLinkList;
            }

            if ($isNotEmpty) {
                $data->$scope = $scopeData;
            }
        }

        return $data;
    }

    /**
     * @param self::TYPE_* $type
     * @return string[]
     */
    public function getScopeRestrictedFieldList(string $scope, string $type): array
    {
        $data = $this->dataCacheAccess->get();

        return $data->$scope->fields->$type ?? [];
    }

    /**
     * @param self::TYPE_* $type
     * @return string[]
     */
    public function getScopeRestrictedAttributeList(string $scope, string $type): array
    {
        $data = $this->dataCacheAccess->get();

        return $data->$scope->attributes->$type ?? [];
    }

    /**
     * @param self::TYPE_* $type
     * @return string[]
     */
    public function getScopeRestrictedLinkList(string $scope, string $type): array
    {
        $data = $this->dataCacheAccess->get();

        return $data->$scope->links->$type ?? [];
    }
}
