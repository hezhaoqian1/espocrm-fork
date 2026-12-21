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

namespace Espo\Modules\Crm\Tools\Activities;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\EmailAddress;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Templates\Entities\Company;
use Espo\Core\Templates\Entities\Person;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Type\RelationType;
use Espo\Tools\Email\EmailAddressEntityPair;

class ComposeEmailService
{
    public function __construct(
        private EntityManager $entityManager,
        private  Metadata $metadata,
        private Acl $acl
    ) {}

    /**
     * @return EmailAddressEntityPair[]
     * @throws Forbidden
     */
    public function getEmailAddressList(Entity $entity): array
    {
        if (!$this->acl->checkScope(Email::ENTITY_TYPE, Table::ACTION_CREATE)) {
            throw new Forbidden();
        }

        if (!$this->canReadEntityRecord($entity)) {
            throw new Forbidden();
        }

        $relations = $this->getRelations($entity);

        foreach ($relations as $relation) {
            $address = $this->getPersonEmailAddress($entity, $relation->getName());

            if ($address) {
                return [$address];
            }
        }

        return [];
    }

    private function getPersonEmailAddress(Entity $entity, string $link): ?EmailAddressEntityPair
    {
        $entityType = $entity->getEntityType();

        if (!$this->canReadParentLink($entityType, $link)) {
            return null;
        }

        $foreignEntity = $this->entityManager
            ->getRDBRepository($entityType)
            ->getRelation($entity, $link)
            ->findOne();

        if (!$foreignEntity) {
            return null;
        }

        $foreignEntityType = $foreignEntity->getEntityType();

        if (!$this->canReadScope($foreignEntityType)) {
            return null;
        }

        if (!$this->canReadEntityRecord($foreignEntity)) {
            return null;
        }

        if (!$this->canReadForeignField($foreignEntityType, Field::EMAIL_ADDRESS)) {
            return null;
        }

        /** @var ?string $address */
        $address = $foreignEntity->get(Field::EMAIL_ADDRESS);

        if (!$address) {
            return null;
        }

        $emailAddress = EmailAddress::create($address);
        $pair = new EmailAddressEntityPair($emailAddress, $foreignEntity);

        if (!$this->canReadForeignName($foreignEntityType, $foreignEntity)) {
            return $pair->withName(null);
        }

        return $pair;
    }

    private function canReadScope(string $scope): bool
    {
        try {
            return $this->acl->checkScope($scope, Table::ACTION_READ);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function canReadEntityRecord(Entity $entity): bool
    {
        try {
            return $this->acl->checkEntityRead($entity);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function canReadParentLink(string $entityType, string $link): bool
    {
        if (
            !$this->acl->checkField($entityType, $link, Table::ACTION_READ) ||
            !$this->acl->checkLink($entityType, $link)
        ) {
            return false;
        }

        if (
            in_array($link, $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ), true) ||
            in_array($link, $this->acl->getScopeForbiddenLinkList($entityType), true)
        ) {
            return false;
        }

        return true;
    }

    private function canReadForeignField(string $entityType, string $field): bool
    {
        if (!$this->acl->checkField($entityType, $field, Table::ACTION_READ)) {
            return false;
        }

        if (
            in_array($field, $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ), true) ||
            in_array($field, $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ), true)
        ) {
            return false;
        }

        return true;
    }

    private function canReadForeignName(string $entityType, Entity $entity): bool
    {
        if (!$this->canReadForeignField($entityType, Field::NAME)) {
            return false;
        }

        $isPersonName = $this->metadata->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === FieldType::PERSON_NAME ||
            $this->metadata->get("scopes.$entityType.type") === Person::TEMPLATE_TYPE;

        if ($isPersonName) {
            $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
            $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

            foreach (['firstName', 'middleName', 'lastName'] as $part) {
                if (
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }
        }

        if ($entityType === User::ENTITY_TYPE) {
            if (
                $this->isPersonNameUsingFallback($entity) &&
                !$this->canReadForeignField(User::ENTITY_TYPE, 'userName')
            ) {
                return false;
            }
        }

        if ($entityType === Lead::ENTITY_TYPE) {
            if ($this->isPersonNameUsingFallback($entity)) {
                if ($entity->get('accountName')) {
                    return $this->canReadForeignField(Lead::ENTITY_TYPE, 'accountName');
                }

                if ($entity->get(Field::EMAIL_ADDRESS)) {
                    return $this->canReadForeignField(Lead::ENTITY_TYPE, Field::EMAIL_ADDRESS);
                }

                if ($entity->get(Field::PHONE_NUMBER)) {
                    return $this->canReadForeignField(Lead::ENTITY_TYPE, Field::PHONE_NUMBER);
                }
            }
        }

        return true;
    }

    private function isPersonNameUsingFallback(Entity $entity): bool
    {
        $first = $entity->get('firstName');
        $middle = $entity->get('middleName');
        $last = $entity->get('lastName');

        $firstTrim = is_string($first) ? trim($first) : '';
        $middleTrim = is_string($middle) ? trim($middle) : '';
        $lastTrim = is_string($last) ? trim($last) : '';

        $normalize = static fn (string $v): string => (string) preg_replace('/\s+/', ' ', trim($v));

        $candidates = [
            trim($firstTrim . ' ' . $lastTrim),
            trim($lastTrim . ' ' . $firstTrim),
            implode(' ', array_values(array_filter(
                [$firstTrim, $middleTrim, $lastTrim],
                static fn (string $v): bool => $v !== ''
            ))),
            implode(' ', array_values(array_filter(
                [$lastTrim, $firstTrim, $middleTrim],
                static fn (string $v): bool => $v !== ''
            ))),
        ];

        if ($lastTrim !== '' && $firstTrim !== '') {
            $candidates[] = $lastTrim . ', ' . $firstTrim;
        }

        if ($lastTrim !== '' && ($firstTrim !== '' || $middleTrim !== '')) {
            $candidates[] = $lastTrim . ', ' . trim($firstTrim . ' ' . $middleTrim);
        }

        $allowed = array_values(array_filter(
            array_map($normalize, $candidates),
            static fn (string $v): bool => $v !== '' && $v !== '0'
        ));

        if ($allowed === []) {
            return true;
        }

        $resolvedName = $entity->get(Field::NAME);

        if (!is_string($resolvedName)) {
            return true;
        }

        $normalizedResolved = $normalize($resolvedName);

        if ($normalizedResolved === '' || $normalizedResolved === '0') {
            return true;
        }

        return !in_array($normalizedResolved, $allowed, true);
    }

    /**
     * @return RelationDefs[]
     */
    private function getRelations(Entity $entity): array
    {
        $entityType = $entity->getEntityType();
        $relations = $this->entityManager
            ->getDefs()
            ->getEntity($entityType)
            ->getRelationList();

        $targetRelations = [];

        foreach ($relations as $relation) {
            if (
                $relation->getType() !== RelationType::BELONGS_TO &&
                $relation->getType() !== RelationType::HAS_ONE
            ) {
                continue;
            }

            if (!$this->canReadParentLink($entityType, $relation->getName())) {
                continue;
            }

            $foreignEntityType = $relation->getForeignEntityType();

            if (!$this->canReadScope($foreignEntityType)) {
                continue;
            }

            if (
                $foreignEntityType !== Account::ENTITY_TYPE &&
                $foreignEntityType !== Contact::ENTITY_TYPE &&
                $foreignEntityType !== Lead::ENTITY_TYPE &&
                $this->metadata->get("scopes.$foreignEntityType.type") !== Person::TEMPLATE_TYPE &&
                $this->metadata->get("scopes.$foreignEntityType.type") !== Company::TEMPLATE_TYPE
            ) {
                continue;
            }

            $targetRelations[] = $relation;
        }

        return $this->sortRelations($targetRelations);
    }

    /**
     * @param RelationDefs[] $targetRelations
     * @return RelationDefs[]
     */
    private function sortRelations(array $targetRelations): array
    {
        usort($targetRelations, function (RelationDefs $a, RelationDefs $b) {
            $entityTypeList = [
                Account::ENTITY_TYPE,
                Contact::ENTITY_TYPE,
                Lead::ENTITY_TYPE,
            ];

            $index1 = array_search($a->getForeignEntityType(), $entityTypeList);
            $index2 = array_search($b->getForeignEntityType(), $entityTypeList);

            if ($index1 !== false && $index2 === false) {
                return -1;
            }

            if ($index1 === false && $index2 !== false) {
                return 1;
            }

            if ($index1 !== false && $index2 !== false && $index1 !== $index2) {
                return $index1 - $index2;
            }

            return 0;
        });

        return $targetRelations;
    }
}
