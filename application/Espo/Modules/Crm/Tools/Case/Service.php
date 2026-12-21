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

namespace Espo\Modules\Crm\Tools\Case;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\EmailAddress;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Templates\Entities\Company;
use Espo\Core\Templates\Entities\Person;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Type\RelationType;
use Espo\Tools\Email\EmailAddressEntityPair;
use RuntimeException;

class Service
{
    public function __construct(
        private ServiceContainer $serviceContainer,
        private Acl $acl,
        private EntityManager $entityManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private Metadata $metadata
    ) {}

    /**
     * @throws Forbidden
     * @return EmailAddressEntityPair[]
     */
    public function getEmailAddressList(string $id): array
    {
        if (!$this->acl->checkScope(Email::ENTITY_TYPE, Table::ACTION_CREATE)) {
            throw new Forbidden();
        }

        /** @var ?CaseObj $entity */
        $entity = $this->serviceContainer
            ->get(CaseObj::ENTITY_TYPE)
            ->getEntity($id);

        if (!$entity) {
            return [];
        }

        $list = [];

        if (
            $this->canReadParentLink(CaseObj::ENTITY_TYPE, 'contacts') &&
            $this->acl->checkScope(Contact::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            foreach ($this->getContactEmailAddressList($entity) as $item) {
                $list[] = $item;
            }
        }

        if (
            $list === [] &&
            $this->canReadParentLink(CaseObj::ENTITY_TYPE, 'account') &&
            $this->acl->checkScope(Account::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            $item = $this->getAccountEmailAddress($entity, $list);

            if ($item) {
                $list[] = $item;
            }
        }

        if (
            $list === [] &&
            $this->canReadParentLink(CaseObj::ENTITY_TYPE, 'lead') &&
            $this->acl->checkScope(Lead::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            $item = $this->getLeadEmailAddress($entity, $list);

            if ($item) {
                $list[] = $item;
            }
        }

        if ($list === []) {
            $item = $this->findPersonEmailAddress($entity);

            if ($item) {
                $list[] = $item;
            }
        }

        return $list;
    }

    /**
     * @param EmailAddressEntityPair[] $dataList
     */
    private function getAccountEmailAddress(CaseObj $entity, array $dataList): ?EmailAddressEntityPair
    {
        $account = $entity->getAccount();

        if (!$account) {
            return null;
        }

        $emailAddress = $account->getEmailAddress();

        if (!$emailAddress) {
            return null;
        }

        if (!$this->acl->checkEntityRead($account)) {
            return null;
        }

        if (!$this->canReadForeignField(Account::ENTITY_TYPE, Field::EMAIL_ADDRESS)) {
            return null;
        }

        foreach ($dataList as $item) {
            if (strcasecmp($item->getEmailAddress()->getAddress(), $emailAddress) === 0) {
                return null;
            }
        }

        $pair = new EmailAddressEntityPair(EmailAddress::create($emailAddress), $account);

        return $this->canReadForeignName(Account::ENTITY_TYPE) ? $pair : $pair->withName(null);
    }

    /**
     * @param EmailAddressEntityPair[] $dataList
     */
    private function getLeadEmailAddress(CaseObj $entity, array $dataList): ?EmailAddressEntityPair
    {
        $lead = $entity->getLead();

        if (!$lead) {
            return null;
        }

        $emailAddress = $lead->getEmailAddress();

        if (!$emailAddress) {
            return null;
        }

        if (!$this->acl->checkEntityRead($lead)) {
            return null;
        }

        if (!$this->canReadForeignField(Lead::ENTITY_TYPE, Field::EMAIL_ADDRESS)) {
            return null;
        }

        foreach ($dataList as $item) {
            if (strcasecmp($item->getEmailAddress()->getAddress(), $emailAddress) === 0) {
                return null;
            }
        }

        $pair = new EmailAddressEntityPair(EmailAddress::create($emailAddress), $lead);

        return $this->canReadForeignName(Lead::ENTITY_TYPE, $lead) ? $pair : $pair->withName(null);
    }

    /**
     * @return EmailAddressEntityPair[]
     */
    private function getContactEmailAddressList(CaseObj $entity): array
    {
        $contactsLinkMultiple = $entity->getContacts();

        $contactIdList = $contactsLinkMultiple->getIdList();

        if (!count($contactIdList)) {
            return [];
        }

        if (!$this->canReadForeignField(Contact::ENTITY_TYPE, Field::EMAIL_ADDRESS)) {
            return [];
        }

        $canReadContactName = $this->canReadForeignName(Contact::ENTITY_TYPE);
        $select = $canReadContactName
            ? ['id', 'emailAddress', 'name']
            : ['id', 'emailAddress'];

        $dataList = [];

        $emailAddressList = [];

        try {
            $query = $this->selectBuilderFactory
                ->create()
                ->from(Contact::ENTITY_TYPE)
                ->withStrictAccessControl()
                ->buildQueryBuilder()
                ->select($select)
                ->where([
                    'id' => $contactIdList,
                ])
                ->build();
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }

        /** @var Collection<Contact> $contactCollection */
        $contactCollection = $this->entityManager
            ->getRDBRepositoryByClass(Contact::class)
            ->clone($query)
            ->find();

        foreach ($contactCollection as $contact) {
            $emailAddress = $contact->getEmailAddress();

            if (!$emailAddress) {
                continue;
            }

            $normalizedAddress = strtolower($emailAddress);

            if (in_array($normalizedAddress, $emailAddressList, true)) {
                continue;
            }

            $emailAddressList[] = $normalizedAddress;

            $pair = new EmailAddressEntityPair(EmailAddress::create($emailAddress), $contact);
            $dataList[] = $canReadContactName ? $pair : $pair->withName(null);
        }

        if (!$this->canReadParentLink(CaseObj::ENTITY_TYPE, 'contact')) {
            return $dataList;
        }

        $primaryContact = $entity->getContact();

        if (!$primaryContact) {
            return $dataList;
        }

        usort(
            $dataList,
            function (
                EmailAddressEntityPair $o1,
                EmailAddressEntityPair $o2
            ) use ($primaryContact) {
                if ($o1->getEntity()->getId() === $primaryContact->getId()) {
                    return -1;
                }

                if ($o2->getEntity()->getId() === $primaryContact->getId()) {
                    return 1;
                }

                return 0;
            }
        );

        return $dataList;
    }

    private function findPersonEmailAddress(CaseObj $entity): ?EmailAddressEntityPair
    {
        $relations = $this->entityManager
            ->getDefs()
            ->getEntity(CaseObj::ENTITY_TYPE)
            ->getRelationList();

        foreach ($relations as $relation) {
            if (
                $relation->getType() !== RelationType::BELONGS_TO &&
                $relation->getType() !== RelationType::HAS_ONE
            ) {
                continue;
            }

            if (!$this->canReadParentLink(CaseObj::ENTITY_TYPE, $relation->getName())) {
                continue;
            }

            $foreignEntityType = $relation->getForeignEntityType();

            if (!$this->canReadScope($foreignEntityType)) {
                continue;
            }

            if (
                $this->metadata->get("scopes.$foreignEntityType.type") !== Person::TEMPLATE_TYPE &&
                $this->metadata->get("scopes.$foreignEntityType.type") !== Company::TEMPLATE_TYPE
            ) {
                continue;
            }

            $address = $this->getPersonEmailAddress($entity, $relation->getName());

            if ($address) {
                return $address;
            }
        }

        return null;
    }

    private function getPersonEmailAddress(CaseObj $entity, string $link): ?EmailAddressEntityPair
    {
        if (!$this->canReadParentLink(CaseObj::ENTITY_TYPE, $link)) {
            return null;
        }

        $foreignEntity = $this->entityManager
            ->getRDBRepositoryByClass(CaseObj::class)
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

        return $this->canReadForeignName($foreignEntityType, $foreignEntity) ? $pair : $pair->withName(null);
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

    private function canReadForeignName(string $entityType, ?Entity $entity = null): bool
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

        if ($entityType === User::ENTITY_TYPE && $entity !== null) {
            if (
                $this->isPersonNameUsingFallback($entity) &&
                !$this->canReadForeignField(User::ENTITY_TYPE, 'userName')
            ) {
                return false;
            }
        }

        if ($entityType === Lead::ENTITY_TYPE && $entity !== null) {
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
}
