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

namespace Espo\Core\Mail\Importer;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Di\AclManagerAware;
use Espo\Core\Mail\Message;
use Espo\Core\Name\Field;
use Espo\Core\Templates\Entities\Company;
use Espo\Core\Templates\Entities\Person;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Repositories\EmailAddress as EmailAddressRepository;

class DefaultParentFinder implements ParentFinder, AclManagerAware
{
    /** @var string[] */
    private array $entityTypeList;
    private ?AclManager $aclManager = null;

    public function __construct(
        private EntityManager $entityManager,
        private Config $config,
        private Metadata $metadata
    ) {
        $this->entityTypeList = $this->entityManager
            ->getDefs()
            ->getEntity(Email::ENTITY_TYPE)
            ->getField(Field::PARENT)
            ->getParam('entityList') ?? [];
    }

    public function setAclManager(AclManager $aclManager): void
    {
        $this->aclManager = $aclManager;
    }

    public function find(Email $email, Message $message): ?Entity
    {
        return $this->findInternal($email, $message, null);
    }

    public function findForUser(Email $email, Message $message, User $user): ?Entity
    {
        if ($this->aclManager === null) {
            return null;
        }

        $acl = $this->aclManager->createUserAcl($user);

        return $this->findInternal($email, $message, $acl);
    }

    private function findInternal(Email $email, Message $message, ?Acl $acl): ?Entity
    {
        return
            $this->getByReferences($message, $acl) ??
            $this->getFromReplied($email, $acl) ??
            $this->getByFromAddress($email, $acl) ??
            $this->getByReplyToAddress($email, $acl) ??
            $this->getByToAddress($email, $acl);
    }

    private function isEntityTypeAllowed(string $entityType): bool
    {
        return in_array($entityType, $this->entityTypeList, true);
    }

    private function canLinkParent(Entity $parent, ?Acl $acl): bool
    {
        if (!$this->isEntityTypeAllowed($parent->getEntityType())) {
            return false;
        }

        if ($acl !== null && !$acl->checkEntityRead($parent)) {
            return false;
        }

        return true;
    }

    private function getByFromAddress(Email $email, ?Acl $acl): ?Entity
    {
        $from = $email->getFromAddress();

        if (!$from) {
            return null;
        }

        return $this->getByAddress($from, $acl);
    }

    private function getByReplyToAddress(Email $email, ?Acl $acl): ?Entity
    {
        $list = $email->getReplyToAddressList();

        if ($list === []) {
            return null;
        }

        return $this->getByAddress($list[0], $acl);
    }

    private function getByToAddress(Email $email, ?Acl $acl): ?Entity
    {
        $list = $email->getToAddressList();

        if ($list === []) {
            return null;
        }

        return $this->getByAddress($list[0], $acl);
    }

    private function getByAddress(string $emailAddress, ?Acl $acl): ?Entity
    {
        if ($acl !== null) {
            return $this->getByAddressForAcl($emailAddress, $acl);
        }

        $contact = $this->entityManager
            ->getRDBRepositoryByClass(Contact::class)
            ->where(['emailAddress' => $emailAddress])
            ->findOne();

        if ($contact) {
            if (
                !$this->config->get('b2cMode') &&
                $this->isEntityTypeAllowed(Account::ENTITY_TYPE) &&
                $contact->getAccount()
            ) {
                return $contact->getAccount();
            }

            if ($this->isEntityTypeAllowed(Contact::ENTITY_TYPE)) {
                return $contact;
            }
        }

        if ($this->isEntityTypeAllowed(Account::ENTITY_TYPE)) {
            $account = $this->entityManager
                ->getRDBRepositoryByClass(Account::class)
                ->where(['emailAddress' => $emailAddress])
                ->findOne();

            if ($account) {
                return $account;
            }
        }

        if ($this->isEntityTypeAllowed(Lead::ENTITY_TYPE)) {
            $lead = $this->entityManager
                ->getRDBRepositoryByClass(Lead::class)
                ->where(['emailAddress' => $emailAddress])
                ->findOne();

            if ($lead) {
                return $lead;
            }
        }

        $entityTypeList = $this->getCustomPersonOrCompanyEntityTypeList();

        /** @var EmailAddressRepository $emailAddressRepository */
        $emailAddressRepository = $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);

        foreach ($entityTypeList as $entityType) {
            $entity = $emailAddressRepository->getEntityByAddress($emailAddress, $entityType);

            if ($entity) {
                return $entity;
            }
        }

        return null;
    }

    private const int ADDRESS_LOOKUP_BATCH_SIZE = 50;

    private function getByAddressForAcl(string $emailAddress, Acl $acl): ?Entity
    {
        if (
            $acl->checkScope(Contact::ENTITY_TYPE, Table::ACTION_READ) &&
            $this->isEmailAddressFieldAllowed($acl, Contact::ENTITY_TYPE)
        ) {
            $lastId = null;

            while (true) {
                $builder = $this->entityManager
                    ->getRDBRepositoryByClass(Contact::class)
                    ->where(['emailAddress' => $emailAddress]);

                if ($lastId !== null) {
                    $builder = $builder->where([Attribute::ID . '>' => $lastId]);
                }

                $contacts = $builder
                    ->order(Attribute::ID)
                    ->limit(0, self::ADDRESS_LOOKUP_BATCH_SIZE)
                    ->find();

                $count = 0;

                foreach ($contacts as $contact) {
                    $count++;
                    $lastId = $contact->getId();

                    if (!$acl->checkEntityRead($contact)) {
                        continue;
                    }

                    if (
                        !$this->config->get('b2cMode') &&
                        $this->isEntityTypeAllowed(Account::ENTITY_TYPE) &&
                        $acl->checkScope(Account::ENTITY_TYPE, Table::ACTION_READ) &&
                        $this->isLinkFieldAllowed($acl, Contact::ENTITY_TYPE, 'account', Table::ACTION_READ)
                    ) {
                        $contactAccount = $contact->getAccount();

                        if ($contactAccount !== null) {
                            $fullAccount = $this->entityManager->getEntityById(
                                Account::ENTITY_TYPE,
                                $contactAccount->getId()
                            );

                            if ($fullAccount !== null && $acl->checkEntityRead($fullAccount)) {
                                return $fullAccount;
                            }
                        }
                    }

                    if ($this->isEntityTypeAllowed(Contact::ENTITY_TYPE)) {
                        return $contact;
                    }
                }

                if ($count < self::ADDRESS_LOOKUP_BATCH_SIZE) {
                    break;
                }
            }
        }

        if (
            $this->isEntityTypeAllowed(Account::ENTITY_TYPE) &&
            $acl->checkScope(Account::ENTITY_TYPE, Table::ACTION_READ) &&
            $this->isEmailAddressFieldAllowed($acl, Account::ENTITY_TYPE)
        ) {
            $lastId = null;

            while (true) {
                $builder = $this->entityManager
                    ->getRDBRepositoryByClass(Account::class)
                    ->where(['emailAddress' => $emailAddress]);

                if ($lastId !== null) {
                    $builder = $builder->where([Attribute::ID . '>' => $lastId]);
                }

                $accounts = $builder
                    ->order(Attribute::ID)
                    ->limit(0, self::ADDRESS_LOOKUP_BATCH_SIZE)
                    ->find();

                $count = 0;

                foreach ($accounts as $account) {
                    $count++;
                    $lastId = $account->getId();

                    if ($acl->checkEntityRead($account)) {
                        return $account;
                    }
                }

                if ($count < self::ADDRESS_LOOKUP_BATCH_SIZE) {
                    break;
                }
            }
        }

        if (
            $this->isEntityTypeAllowed(Lead::ENTITY_TYPE) &&
            $acl->checkScope(Lead::ENTITY_TYPE, Table::ACTION_READ) &&
            $this->isEmailAddressFieldAllowed($acl, Lead::ENTITY_TYPE)
        ) {
            $lastId = null;

            while (true) {
                $builder = $this->entityManager
                    ->getRDBRepositoryByClass(Lead::class)
                    ->where(['emailAddress' => $emailAddress]);

                if ($lastId !== null) {
                    $builder = $builder->where([Attribute::ID . '>' => $lastId]);
                }

                $leads = $builder
                    ->order(Attribute::ID)
                    ->limit(0, self::ADDRESS_LOOKUP_BATCH_SIZE)
                    ->find();

                $count = 0;

                foreach ($leads as $lead) {
                    $count++;
                    $lastId = $lead->getId();

                    if ($acl->checkEntityRead($lead)) {
                        return $lead;
                    }
                }

                if ($count < self::ADDRESS_LOOKUP_BATCH_SIZE) {
                    break;
                }
            }
        }

        $entityTypeList = $this->getCustomPersonOrCompanyEntityTypeList();

        if ($entityTypeList !== []) {
            /** @var EmailAddressRepository $emailAddressRepository */
            $emailAddressRepository = $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);
            $emailAddressEntity = $emailAddressRepository->getByAddress($emailAddress);

            if ($emailAddressEntity !== null) {
                foreach ($entityTypeList as $entityType) {
                    if (
                        !$acl->checkScope($entityType, Table::ACTION_READ) ||
                        !$this->isEmailAddressFieldAllowed($acl, $entityType)
                    ) {
                        continue;
                    }

                    $candidates = $emailAddressRepository->getEntityListByAddressId(
                        $emailAddressEntity->getId(),
                        null,
                        $entityType
                    );

                    usort(
                        $candidates,
                        static fn (Entity $a, Entity $b): int => strcmp(
                            $a->hasId() ? $a->getId() : '',
                            $b->hasId() ? $b->getId() : ''
                        )
                    );

                    foreach ($candidates as $candidate) {
                        if ($acl->checkEntityRead($candidate)) {
                            return $candidate;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    private function getCustomPersonOrCompanyEntityTypeList(): array
    {
        return array_values(array_filter(
            $this->entityTypeList,
            function (string $entityType): bool {
                return
                    !in_array(
                        $entityType,
                        [Account::ENTITY_TYPE, Contact::ENTITY_TYPE, Lead::ENTITY_TYPE],
                        true
                    ) &&
                    in_array(
                        $this->metadata->get(['scopes', $entityType, 'type']),
                        [Company::TEMPLATE_TYPE, Person::TEMPLATE_TYPE],
                        true
                    );
            }
        ));
    }

    private function getFromReplied(Email $email, ?Acl $acl): ?Entity
    {
        $replied = $email->getReplied();

        if (!$replied) {
            return null;
        }

        if (
            $acl !== null &&
            (
                !$acl->checkEntityRead($replied) ||
                !$this->isLinkFieldAllowed($acl, Email::ENTITY_TYPE, 'replied', Table::ACTION_READ) ||
                !$this->isLinkFieldAllowed($acl, Email::ENTITY_TYPE, Field::PARENT, Table::ACTION_READ)
            )
        ) {
            return null;
        }

        $parent = $replied->getParent();

        if (!$parent) {
            return null;
        }

        if (
            !$this->isEntityTypeAllowed($parent->getEntityType()) ||
            !$this->entityManager->hasRepository($parent->getEntityType())
        ) {
            return null;
        }

        if ($acl !== null && $parent->hasId()) {
            $fullParent = $this->entityManager->getEntityById($parent->getEntityType(), $parent->getId());

            if ($fullParent === null) {
                return null;
            }

            $parent = $fullParent;
        }

        if (!$this->canLinkParent($parent, $acl)) {
            return null;
        }

        return $parent;
    }

    private function getByReferences(Message $message, ?Acl $acl): ?Entity
    {
        $references = $message->getHeader('References');

        if (!$references) {
            return null;
        }

        $delimiter = strpos($references, '>,') ? ',' : ' ';

        foreach (explode($delimiter, $references) as $reference) {
            $reference = str_replace(['/', '@'], ' ', trim(trim($reference), '<>'));

            $parent = $this->getByReferencesItem($reference, $acl);

            if ($parent) {
                return $parent;
            }
        }

        return null;
    }

    private function getByReferencesItem(string $reference, ?Acl $acl): ?Entity
    {
        $parentType = null;
        $parentId = null;
        $number = null;
        $emailSent = PHP_INT_MAX;

        $n = sscanf($reference, '%s %s %d %d espo', $parentType, $parentId, $emailSent, $number);

        if ($n !== 4) {
            $n = sscanf($reference, '%s %s %d %d espo-system', $parentType, $parentId, $emailSent, $number);
        }

        if ($n !== 4 || $emailSent >= time()) {
            return null;
        }

        if (!$parentType || !$parentId) {
            return null;
        }

        if (!is_string($parentType) || !is_string($parentId)) {
            return null;
        }

        if (!$this->isEntityTypeAllowed($parentType) || !$this->entityManager->hasRepository($parentType)) {
            return null;
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if ($parent === null) {
            return null;
        }

        if ($acl !== null && !$acl->checkEntityRead($parent)) {
            return null;
        }

        if ($parent instanceof Lead) {
            $converted = $this->getFromLead($parent, $acl);

            if ($converted !== null && $this->canLinkParent($converted, $acl)) {
                return $converted;
            }

            return $parent;
        }

        return $parent;
    }

    private function getFromLead(Lead $lead, ?Acl $acl = null): ?Entity
    {
        if ($acl !== null && !$this->isFieldAllowed($acl, Lead::ENTITY_TYPE, 'status', Table::ACTION_READ)) {
            return null;
        }

        if ($lead->getStatus() !== Lead::STATUS_CONVERTED) {
            return null;
        }

        if ($acl === null || $this->isLinkFieldAllowed($acl, Lead::ENTITY_TYPE, 'createdAccount', Table::ACTION_READ)) {
            $createdAccount = $lead->getCreatedAccount();

            if ($createdAccount !== null) {
                $candidateAccount = $createdAccount;

                if ($acl !== null && $createdAccount->hasId()) {
                    $candidateAccount = $this->entityManager->getEntityById(
                        Account::ENTITY_TYPE,
                        $createdAccount->getId()
                    );
                }

                if ($candidateAccount !== null && $this->canLinkParent($candidateAccount, $acl)) {
                    return $candidateAccount;
                }
            }
        }

        if (
            $this->config->get('b2cMode') &&
            ($acl === null || $this->isLinkFieldAllowed($acl, Lead::ENTITY_TYPE, 'createdContact', Table::ACTION_READ))
        ) {
            $createdContact = $lead->getCreatedContact();

            if ($createdContact !== null) {
                $candidateContact = $createdContact;

                if ($acl !== null && $createdContact->hasId()) {
                    $candidateContact = $this->entityManager->getEntityById(
                        Contact::ENTITY_TYPE,
                        $createdContact->getId()
                    );
                }

                if ($candidateContact !== null && $this->canLinkParent($candidateContact, $acl)) {
                    return $candidateContact;
                }
            }
        }

        return null;
    }

    private function isEmailAddressFieldAllowed(Acl $acl, string $scope): bool
    {
        if (!$this->isFieldAllowed($acl, $scope, 'emailAddress', Table::ACTION_READ)) {
            return false;
        }

        if (in_array('emailAddresses', $acl->getScopeForbiddenLinkList($scope, Table::ACTION_READ), true)) {
            return false;
        }

        return !in_array('emailAddressData', $acl->getScopeForbiddenAttributeList($scope, Table::ACTION_READ), true);
    }

    /**
     * @param Table::ACTION_READ|Table::ACTION_EDIT $action
     */
    private function isFieldAllowed(Acl $acl, string $scope, string $field, string $action): bool
    {
        if (!$acl->checkField($scope, $field, $action)) {
            return false;
        }

        if (in_array($field, $acl->getScopeForbiddenFieldList($scope, $action), true)) {
            return false;
        }

        return !in_array($field, $acl->getScopeForbiddenAttributeList($scope, $action), true);
    }

    /**
     * @param Table::ACTION_READ|Table::ACTION_EDIT $action
     */
    private function isLinkFieldAllowed(Acl $acl, string $scope, string $field, string $action): bool
    {
        if (!$acl->checkField($scope, $field, $action)) {
            return false;
        }

        if (
            in_array($field, $acl->getScopeForbiddenFieldList($scope, $action), true) ||
            in_array($field, $acl->getScopeForbiddenLinkList($scope, $action), true)
        ) {
            return false;
        }

        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList($scope, $action);

        foreach ([
            $field,
            $field . 'Id',
            $field . 'Ids',
            $field . 'Type',
            $field . 'Name',
            $field . 'Names',
        ] as $attr) {
            if (in_array($attr, $forbiddenAttrs, true)) {
                return false;
            }
        }

        return true;
    }
}
