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

use Espo\Core\Acl\Exceptions\Restricted;
use Espo\Core\Utils\Metadata;
use Espo\Entities\AppLogRecord;
use Espo\Entities\ArrayValue;
use Espo\Entities\EmailAddress;
use Espo\Entities\Extension;
use Espo\Entities\ExternalAccount;
use Espo\Entities\Integration;
use Espo\Entities\MassAction;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\PhoneNumber;
use Espo\Entities\SystemData;
use Espo\Entities\TwoFactorCode;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;

/**
 * @since 10.0.0
 */
class SystemRestriction
{
    /** @var string[] */
    private array $writeForbiddenEntityTypeList = [
        Extension::ENTITY_TYPE,
        AppLogRecord::ENTITY_TYPE,
        PasswordChangeRequest::ENTITY_TYPE,
        TwoFactorCode::ENTITY_TYPE,
        SystemData::ENTITY_TYPE,
        MassAction::ENTITY_TYPE,
        ArrayValue::ENTITY_TYPE,
    ];

    public function __construct(
        private Metadata $metadata,
        private GlobalRestriction $globalRestriction,
        private ?EntityManager $entityManager = null,
    ) {}

    /**
     * @throws Restricted
     */
    public function assertUpdate(Entity $entity): void
    {
        $entityType = $entity->getEntityType();

        if (!$this->checkEntityTypeWrite($entity->getEntityType())) {
            throw new Restricted("Cannot write '$entityType' entity.");
        }

        if ($entity instanceof User) {
            $this->assertUserUpdate($entity);
        }

        if (
            $entityType === EmailAddress::ENTITY_TYPE ||
            $entityType === PhoneNumber::ENTITY_TYPE
        ) {
            $this->assertEmailOrPhoneWrite($entity);
        }
    }

    /**
     * @throws Restricted
     */
    public function assertRemoval(Entity $entity): void
    {
        $entityType = $entity->getEntityType();

        if (!$this->checkEntityTypeWrite($entity->getEntityType())) {
            throw new Restricted("Cannot remove '$entityType' entity.");
        }

        if ($entity instanceof User) {
            $this->assertRemovalUser($entity);
        }

        if (
            $entityType === EmailAddress::ENTITY_TYPE ||
            $entityType === PhoneNumber::ENTITY_TYPE
        ) {
            $this->assertEmailOrPhoneWrite($entity);
        }
    }

    /**
     * @throws Restricted
     */
    private function assertEmailOrPhoneWrite(Entity $entity): void
    {
        if (!$entity->hasId()) {
            return;
        }

        $entityType = $entity->getEntityType();

        if ($this->entityManager === null) {
            throw new Restricted("Cannot write '$entityType' entity without entity manager verification.");
        }

        $relationEntityType = $entityType === EmailAddress::ENTITY_TYPE ?
            'EntityEmailAddress' :
            'EntityPhoneNumber';
        $foreignKey = $entityType === EmailAddress::ENTITY_TYPE ?
            'emailAddressId' :
            'phoneNumberId';

        $links = $this->entityManager
            ->getRDBRepository($relationEntityType)
            ->select(['entityId'])
            ->where([
                $foreignKey => $entity->getId(),
                'entityType' => User::ENTITY_TYPE,
                Attribute::DELETED => false,
            ])
            ->find();

        $userIdList = [];

        foreach ($links as $linkRow) {
            $uid = $linkRow->get('entityId');

            if (is_string($uid) && $uid !== '') {
                $userIdList[] = $uid;
            }
        }

        if ($userIdList === []) {
            return;
        }

        $userQuery = $this->entityManager
            ->getQueryBuilder()
            ->select([Attribute::ID, User::ATTR_TYPE])
            ->from(User::ENTITY_TYPE)
            ->where([
                Attribute::ID => array_values(array_unique($userIdList)),
            ])
            ->withDeleted()
            ->build();

        $linkedUsers = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->clone($userQuery)
            ->find();

        foreach ($linkedUsers as $linkedUser) {
            if (self::isRestrictedUserType($linkedUser->getType())) {
                throw new Restricted(
                    "Cannot modify '$entityType' linked to a super-admin or system user."
                );
            }
        }
    }

    public function checkEntityTypeWrite(string $entityType): bool
    {
        if (in_array($entityType, $this->writeForbiddenEntityTypeList)) {
            return false;
        }

        if ($this->metadata->get("entityAcl.$entityType.systemWriteForbidden")) {
            return false;
        }

        if ($this->metadata->get(['entityDefs', $entityType]) === null) {
            return false;
        }

        return true;
    }

    /**
     * @return string[]
     */
    private static function getUserRestrictedTypeList(): array
    {
        return [
            User::TYPE_SUPER_ADMIN,
            User::TYPE_SYSTEM,
        ];
    }

    private static function isRestrictedUserType(mixed $type): bool
    {
        return is_string($type) &&
            in_array(strtolower(trim($type)), self::getUserRestrictedTypeList(), true);
    }

    /**
     * @throws Restricted
     */
    private function assertUserUpdate(User $entity): void
    {
        if (
            self::isRestrictedUserType($entity->getFetched(User::ATTR_TYPE)) ||
            self::isRestrictedUserType($entity->getType())
        ) {
            throw new Restricted("Cannot update a super-admin or system user.");
        }
    }

    /**
     * @throws Restricted
     */
    private function assertRemovalUser(User $entity): void
    {
        if (
            self::isRestrictedUserType($entity->getFetched(User::ATTR_TYPE)) ||
            self::isRestrictedUserType($entity->getType())
        ) {
            throw new Restricted("Cannot remove {$entity->getId()} user.");
        }
    }

    /**
     * @return string[]
     */
    public function getReadRestrictedAttributeList(string $entityType): array
    {
        $list1 = $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        $list2 = $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_INTERNAL);

        $list = array_merge($list1, $list2);
        $list = array_unique($list);

        return array_values($list);
    }

    /**
     * @return string[]
     */
    public function getWriteRestrictedAttributeList(string $entityType): array
    {
        return $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_FORBIDDEN);
    }

    public function checkLinkWrite(string $entityType, string $link): bool
    {
        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedLinkList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !in_array($link, $forbiddenList);
    }

    public function checkLinkRead(string $entityType, string $link): bool
    {
        $internalList = $this->globalRestriction
            ->getScopeRestrictedLinkList($entityType, GlobalRestriction::TYPE_INTERNAL);

        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedLinkList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !in_array($link, $internalList) && !in_array($link, $forbiddenList);
    }

    public function checkAttributeRead(string $entityType, string $attribute): bool
    {
        if (
            ($entityType === Integration::ENTITY_TYPE || $entityType === ExternalAccount::ENTITY_TYPE) &&
            $attribute !== Attribute::ID &&
            $attribute !== Attribute::DELETED &&
            !array_key_exists($attribute, $this->metadata->get(['entityDefs', $entityType, 'fields']) ?? [])
        ) {
            return false;
        }

        $internalList = $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_INTERNAL);

        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !self::isAttributeInList($attribute, $internalList) &&
            !self::isAttributeInList($attribute, $forbiddenList);
    }

    /**
     * @param string[] $list
     */
    private static function isAttributeInList(string $attribute, array $list): bool
    {
        if (in_array($attribute, $list, true)) {
            return true;
        }

        $normalized = self::normalizeAttributeName($attribute);

        foreach ($list as $item) {
            if (self::normalizeAttributeName($item) === $normalized) {
                return true;
            }
        }

        return false;
    }

    private static function normalizeAttributeName(string $attribute): string
    {
        return str_replace('_', '', strtolower($attribute));
    }

    public function checkFieldRead(string $entityType, string $field): bool
    {
        $internalList = $this->globalRestriction
            ->getScopeRestrictedFieldList($entityType, GlobalRestriction::TYPE_INTERNAL);

        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedFieldList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !in_array($field, $internalList) && !in_array($field, $forbiddenList);
    }

    public function checkFieldWrite(string $entityType, string $field): bool
    {
        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedFieldList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !in_array($field, $forbiddenList);
    }

    public function checkAttributeWrite(string $entityType, string $attribute): bool
    {
        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !in_array($attribute, $forbiddenList);
    }
}
