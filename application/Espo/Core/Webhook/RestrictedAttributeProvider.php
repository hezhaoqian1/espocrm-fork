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

namespace Espo\Core\Webhook;

use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\AclManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\FieldUtil;
use Espo\Entities\User;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Defs\Params\FieldParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Provides restricted and sensitive attributes/fields that must never be emitted in webhooks.
 *
 * @internal
 */
class RestrictedAttributeProvider
{
    /** @var string[] */
    private const array GLOBAL_SENSITIVE_ATTRIBUTE_LIST = [
        'deleteId',
    ];

    /** @var string[] */
    private const array USER_SENSITIVE_ATTRIBUTE_LIST = [
        'password',
        'passwordConfirm',
        'passwordVersion',
        'token',
        'authTokenId',
        'authLogRecordId',
        'apiKey',
        'secretKey',
        'auth2FA',
        'auth2FAMethod',
        'scopes',
    ];

    /** @var array<string, array<string, true>> */
    private array $sensitiveAttributeMapCache = [];

    /** @var array<string, array<string, true>> */
    private array $restrictedAttributeMapCache = [];

    /** @var array<string, array<string, true>> */
    private array $passwordFieldMapCache = [];

    public function __construct(
        private EntityManager $entityManager,
        private ?AclManager $aclManager = null,
        private ?FieldUtil $fieldUtil = null,
    ) {}

    /**
     * Returns sensitive attributes (global + User-scoped + `type: password` fields/attributes) as an O(1) map.
     *
     * @return array<string, true>
     */
    public function getSensitiveAttributeMap(string $entityType): array
    {
        if (array_key_exists($entityType, $this->sensitiveAttributeMapCache)) {
            return $this->sensitiveAttributeMapCache[$entityType];
        }

        $map = [];

        foreach (self::GLOBAL_SENSITIVE_ATTRIBUTE_LIST as $attribute) {
            $map[$attribute] = true;
        }

        if ($entityType === User::ENTITY_TYPE) {
            foreach (self::USER_SENSITIVE_ATTRIBUTE_LIST as $attribute) {
                $map[$attribute] = true;
            }
        }

        foreach ($this->getPasswordAttributeList($entityType) as $attribute) {
            $map[$attribute] = true;
        }

        $this->sensitiveAttributeMapCache[$entityType] = $map;

        return $map;
    }

    /**
     * @return string[]
     */
    public function getSensitiveAttributeList(string $entityType): array
    {
        return array_keys($this->getSensitiveAttributeMap($entityType));
    }

    /**
     * Returns globally restricted (forbidden/internal) + sensitive attributes as an O(1) map.
     *
     * @return array<string, true>
     */
    public function getRestrictedAttributeMap(string $entityType): array
    {
        if (array_key_exists($entityType, $this->restrictedAttributeMapCache)) {
            return $this->restrictedAttributeMapCache[$entityType];
        }

        $map = $this->getSensitiveAttributeMap($entityType);

        if ($this->aclManager !== null && $entityType !== '') {
            $restrictedList = $this->aclManager->getScopeRestrictedAttributeList($entityType, [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
            ]);

            foreach ($restrictedList as $attribute) {
                $map[$attribute] = true;
            }
        }

        $this->restrictedAttributeMapCache[$entityType] = $map;

        return $map;
    }

    /**
     * @return string[]
     */
    public function getRestrictedAttributeList(string $entityType): array
    {
        return array_keys($this->getRestrictedAttributeMap($entityType));
    }

    public function isSensitiveField(string $entityType, string $field): bool
    {
        if (in_array($field, self::GLOBAL_SENSITIVE_ATTRIBUTE_LIST, true)) {
            return true;
        }

        if ($entityType === User::ENTITY_TYPE && in_array($field, self::USER_SENSITIVE_ATTRIBUTE_LIST, true)) {
            return true;
        }

        $passwordFieldMap = $this->getPasswordFieldMap($entityType);

        return isset($passwordFieldMap[$field]);
    }

    public function isGloballyRestrictedField(string $entityType, string $field): bool
    {
        if ($this->isSensitiveField($entityType, $field)) {
            return true;
        }

        if ($this->aclManager === null || $entityType === '') {
            return false;
        }

        $restrictedFieldList = $this->aclManager->getScopeRestrictedFieldList($entityType, [
            GlobalRestriction::TYPE_FORBIDDEN,
            GlobalRestriction::TYPE_INTERNAL,
        ]);

        return in_array($field, $restrictedFieldList, true);
    }

    /**
     * @return array<string, true>
     */
    private function getPasswordFieldMap(string $entityType): array
    {
        if (array_key_exists($entityType, $this->passwordFieldMapCache)) {
            return $this->passwordFieldMapCache[$entityType];
        }

        $map = [];

        if ($entityType !== '') {
            $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

            if ($entityDefs !== null) {
                foreach ($entityDefs->getFieldList() as $fieldDefs) {
                    if ($fieldDefs->getParam(FieldParam::TYPE) === FieldType::PASSWORD) {
                        $map[$fieldDefs->getName()] = true;
                    }
                }
            }
        }

        $this->passwordFieldMapCache[$entityType] = $map;

        return $map;
    }

    /**
     * @return string[]
     */
    private function getPasswordAttributeList(string $entityType): array
    {
        if ($entityType === '') {
            return [];
        }

        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        if ($entityDefs === null) {
            return [];
        }

        $list = [];

        foreach ($this->getPasswordFieldMap($entityType) as $fieldName => $_) {
            $list[] = $fieldName;

            if ($this->fieldUtil !== null) {
                foreach ($this->fieldUtil->getAttributeList($entityType, $fieldName) as $attribute) {
                    $list[] = $attribute;
                }
            }
        }

        foreach ($entityDefs->getAttributeList() as $attributeDefs) {
            if ($attributeDefs->getParam(AttributeParam::TYPE) === Entity::PASSWORD) {
                $list[] = $attributeDefs->getName();
            }
        }

        return $list;
    }
}
