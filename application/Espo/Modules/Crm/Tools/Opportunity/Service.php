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

namespace Espo\Modules\Crm\Tools\Opportunity;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\EmailAddress;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\Collection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Email\EmailAddressEntityPair;
use RuntimeException;

class Service
{
    public function __construct(
        private ServiceContainer $serviceContainer,
        private Acl $acl,
        private EntityManager $entityManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private ?Metadata $metadata = null,
    ) {}

    /**
     * @return EmailAddressEntityPair[]
     * @throws Forbidden
     */
    public function getEmailAddressList(string $id): array
    {
        if (!$this->acl->checkScope(Email::ENTITY_TYPE, Table::ACTION_CREATE)) {
            throw new Forbidden();
        }

        $entity = $this->serviceContainer->getByClass(Opportunity::class)->getEntity($id);

        if (!$entity) {
            return [];
        }

        $list = [];

        if (
            $this->canReadParentLink(Opportunity::ENTITY_TYPE, 'contacts') &&
            $this->acl->checkScope(Contact::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            foreach ($this->getContactEmailAddressList($entity) as $item) {
                $list[] = $item;
            }
        }

        if (
            $list === [] &&
            $this->canReadParentLink(Opportunity::ENTITY_TYPE, 'account') &&
            $this->acl->checkScope(Account::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            $item = $this->getAccountEmailAddress($entity, $list);

            if ($item) {
                $list[] = $item;
            }
        }

        return $list;
    }

    /**
     * @param EmailAddressEntityPair[] $dataList
     */
    private function getAccountEmailAddress(Opportunity $entity, array $dataList): ?EmailAddressEntityPair
    {
        $accountLink = $entity->getAccount();

        if (!$accountLink) {
            return null;
        }

        /** @var ?Account $account */
        $account = $this->entityManager->getEntityById(Account::ENTITY_TYPE, $accountLink->getId());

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
     * @return EmailAddressEntityPair[]
     */
    private function getContactEmailAddressList(Opportunity $entity): array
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
            ? [Attribute::ID, Field::EMAIL_ADDRESS, Field::NAME]
            : [Attribute::ID, Field::EMAIL_ADDRESS];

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
                    Attribute::ID => $contactIdList,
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

        if (!$this->canReadParentLink(Opportunity::ENTITY_TYPE, 'contact')) {
            return $dataList;
        }

        $contact = $entity->getContact();

        if (!$contact) {
            return $dataList;
        }

        usort(
            $dataList,
            function (
                EmailAddressEntityPair $o1,
                EmailAddressEntityPair $o2
            ) use ($contact) {
                if ($o1->getEntity()->getId() === $contact->getId()) {
                    return -1;
                }

                if ($o2->getEntity()->getId() === $contact->getId()) {
                    return 1;
                }

                return 0;
            }
        );

        return $dataList;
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

    private function canReadForeignName(string $entityType): bool
    {
        if (!$this->canReadForeignField($entityType, Field::NAME)) {
            return false;
        }

        $isPersonName = $entityType === Contact::ENTITY_TYPE ||
            $this->metadata?->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === FieldType::PERSON_NAME;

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

        return true;
    }
}
