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

namespace Espo\Repositories;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\EmailFilter;
use Espo\Entities\InboundEmail;
use Espo\Entities\User as UserEntity;
use Espo\Modules\Crm\Entities\Account;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Entity;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Repositories\Database;
use Espo\Entities\Email as EmailEntity;
use Espo\ORM\EntityCollection;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Entities\EmailAddress;
use Espo\Core\Di;
use stdClass;

/**
 * @extends Database<EmailEntity>
 * @internal
 */
class Email extends Database implements

    Di\EmailFilterManagerAware
{
    use Di\EmailFilterManagerSetter;

    private const ADDRESS_FROM = EmailEntity::ADDRESS_FROM;
    private const ADDRESS_TO = EmailEntity::ADDRESS_TO;
    private const ADDRESS_CC = EmailEntity::ADDRESS_CC;
    private const ADDRESS_BCC = EmailEntity::ADDRESS_BCC;
    private const ADDRESS_REPLY_TO = EmailEntity::ADDRESS_REPLY_TO;

    private const ATTR_FROM_EMAIL_ADDRESS_ID = 'fromEmailAddressId';
    private const ATTR_FROM_EMAIL_ADDRESS_NAME = 'fromEmailAddressName';

    /**
     * @private string[]
     */
    private const ADDRESS_TYPE_LIST = [
        self::ADDRESS_FROM,
        self::ADDRESS_TO,
        self::ADDRESS_CC,
        self::ADDRESS_BCC,
        self::ADDRESS_REPLY_TO,
    ];

    private function prepareAddresses(
        EmailEntity $entity,
        string $type,
        bool $addAssignedUser = false,
        bool $skipUsers = false,
    ): void {

        if (!$entity->has($type)) {
            return;
        }

        $link = $type . 'EmailAddresses';

        $addressValue = $entity->get($type);

        if (!$addressValue) {
            $entity->setLinkMultipleIdList($link, []);

            return;
        }

        $previousIds = [];

        if (!$entity->isNew()) {
            $previousIds = $entity->getFetchedLinkMultipleIdList($link);
        }

        $addressList = $this->explodeAndPrepareAddressList($addressValue);

        $ids = $this->getEmailAddressRepository()->getIdListFormAddressList($addressList);

        $entity->setLinkMultipleIdList($link, $ids);

        if (
            $skipUsers ||
            array_diff($previousIds, $ids) === array_diff($ids, $previousIds)
        ) {
            return;
        }

        foreach ($ids as $id) {
            $this->addUserByEmailAddressId($entity, $id, $addAssignedUser);
        }
    }

    private function addUserByEmailAddressId(
        EmailEntity $entity,
        string $emailAddressId,
        bool $addAssignedUser = false
    ): void {

        /** @var UserEntity[] $users */
        $users = $this->getEmailAddressRepository()
            ->getEntityListByAddressId($emailAddressId, null, UserEntity::ENTITY_TYPE, true);

        foreach ($users as $user) {
            $entity->addUserId($user->getId());

            if ($addAssignedUser && !$user->isPortal()) {
                $entity->addAssignedUserId($user->getId());
            }
        }
    }

    /**
     * @internal
     */
    public function loadFromField(EmailEntity $entity): void
    {
        $fromEmailAddressName = $entity->get(self::ATTR_FROM_EMAIL_ADDRESS_NAME);

        if ($fromEmailAddressName && !$entity->isAttributeChanged(self::ATTR_FROM_EMAIL_ADDRESS_NAME)) {
            $entity->set(self::ADDRESS_FROM, $fromEmailAddressName);
            $entity->setFetched(self::ADDRESS_FROM, $fromEmailAddressName);

            return;
        }

        $fromEmailAddressId = $entity->get(self::ATTR_FROM_EMAIL_ADDRESS_ID);

        if ($fromEmailAddressId) {
            $emailAddress = $this->getEmailAddressRepository()->getById($fromEmailAddressId);

            if ($emailAddress) {
                $entity->setFromAddress($emailAddress->getAddress());
                $entity->setFetched(self::ADDRESS_FROM, $emailAddress->getAddress());

                return;
            }
        }

        if (!$entity->has(self::ATTR_FROM_EMAIL_ADDRESS_ID)) {
            return;
        }

        $entity->setFromAddress(null);
        $entity->setFetched(self::ADDRESS_FROM, null);
    }

    private function loadAddressMultiField(EmailEntity $entity, string $type): void
    {
        $entity->loadLinkMultipleField($type . 'EmailAddresses');

        /** @var ?stdClass $names */
        $names = $entity->get($type . 'EmailAddressesNames');

        if ($names === null) {
            return;
        }

        $setFetched = !$entity->isAttributeChanged($type . 'EmailAddressesNames');

        $addresses = [];

        foreach (get_object_vars($names) as $address) {
            $addresses[] = $address;
        }

        $value = implode(';', $addresses);

        $entity->set($type, $value);

        if ($setFetched) {
            $entity->setFetched($type, $value);
        }
    }

    /**
     * @internal
     */
    public function loadToField(EmailEntity $entity): void
    {
        $this->loadAddressMultiField($entity, self::ADDRESS_TO);
    }

    /**
     * @internal
     */
    public function loadCcField(EmailEntity $entity): void
    {
        $this->loadAddressMultiField($entity, self::ADDRESS_CC);
    }

    /**
     * @internal
     */
    public function loadBccField(EmailEntity $entity): void
    {
        $this->loadAddressMultiField($entity, self::ADDRESS_BCC);
    }

    /**
     * @internal
     */
    public function loadReplyToField(EmailEntity $entity): void
    {
        $this->loadAddressMultiField($entity, self::ADDRESS_REPLY_TO);
    }

    /**
     * @internal
     * @param string[] $fieldList
     */
    public function loadNameHash(EmailEntity $entity, array $fieldList = self::ADDRESS_TYPE_LIST): void
    {
        $addressList = [];

        if (in_array(self::ADDRESS_FROM, $fieldList) && $entity->get(self::ADDRESS_FROM)) {
            $addressList[] = $entity->get(self::ADDRESS_FROM);
        }

        if (in_array(self::ADDRESS_TO, $fieldList)) {
            $this->addAddresses($entity, self::ADDRESS_TO, $addressList);
        }

        if (in_array(self::ADDRESS_CC, $fieldList)) {
            $this->addAddresses($entity, self::ADDRESS_CC, $addressList);
        }

        if (in_array(self::ADDRESS_BCC, $fieldList)) {
            $this->addAddresses($entity, self::ADDRESS_BCC, $addressList);
        }

        if (in_array(self::ADDRESS_REPLY_TO, $fieldList)) {
            $this->addAddresses($entity, self::ADDRESS_REPLY_TO, $addressList);
        }

        $nameHash = (object) [];
        $typeHash = (object) [];
        $idHash = (object) [];

        $allowedAddressMap = [];
        $populatedLower = [];

        foreach ($addressList as $address) {
            $lowerAddress = "\0" . strtolower($address);

            if (!isset($allowedAddressMap[$lowerAddress])) {
                $allowedAddressMap[$lowerAddress] = $address;
            }

            $related = $this->getEmailAddressRepository()->getEntityByAddress($address);

            if (!$related) {
                $related = $this->entityManager
                    ->getRDBRepositoryByClass(InboundEmail::class)
                    ->where(['emailAddress' => $address])
                    ->findOne();
            }

            if ($related) {
                $nameHash->$address = $related->get(Field::NAME);
                $typeHash->$address = $related->getEntityType();
                $idHash->$address = $related->getId();
                $populatedLower[$lowerAddress] = true;
            }
        }

        $addressNameMap = $entity->get('addressNameMap');

        if (is_object($addressNameMap)) {
            foreach (get_object_vars($addressNameMap) as $key => $value) {
                $lowerKey = "\0" . strtolower((string) $key);

                if (isset($allowedAddressMap[$lowerKey]) && !isset($populatedLower[$lowerKey])) {
                    $canonicalAddress = $allowedAddressMap[$lowerKey];
                    $nameHash->$canonicalAddress = $value;
                    $populatedLower[$lowerKey] = true;
                }
            }
        }

        $entity->set('nameHash', $nameHash);
        $entity->set('typeHash', $typeHash);
        $entity->set('idHash', $idHash);

        $entity->setFetched('nameHash', $nameHash);
        $entity->setFetched('typeHash', $typeHash);
        $entity->setFetched('idHash', $idHash);
    }

    /**
     * @param EmailEntity $entity
     */
    protected function beforeSave(Entity $entity, array $options = [])
    {
        if ($entity->isNew() && !$entity->getMessageId()) {
            $entity->setDummyMessageId();
        }

        if ($entity->has('attachmentsIds')) {
            /** @var string[] $attachmentsIds */
            $attachmentsIds = $entity->get('attachmentsIds') ?? [];

            if ($attachmentsIds !== []) {
                $entity->set('hasAttachment', true);
            }
        }

        $skipAddressUserLinking = !empty($options['skipAddressUserLinking']);
        $importingUserId = is_string($options['importingUserId'] ?? null)
            ? $options['importingUserId']
            : null;

        $this->processBeforeSaveAddresses($entity, $skipAddressUserLinking, $importingUserId);

        if ($entity->getAssignedUser()) {
            $entity->addUserId($entity->getAssignedUser()->getId());
        }

        parent::beforeSave($entity, $options);

        if ($entity->getStatus() === EmailEntity::STATUS_SENDING && $entity->getCreatedBy()) {
            $entity->addUserId($entity->getCreatedBy()->getId());
            $entity->setUserColumnIsRead($entity->getCreatedBy()->getId(), true);
        }

        if ($entity->isNew() || $entity->isAttributeChanged('parentId')) {
            $enforceAccountAcl = !empty($options['enforceImportingAccountAcl']);
            $importingUserAcl = ($options['importingUserAcl'] ?? null) instanceof Acl
                ? $options['importingUserAcl']
                : null;
            $this->fillAccount($entity, $enforceAccountAcl, $importingUserAcl);
        }

        if (
            !empty($options[EmailEntity::SAVE_OPTION_IS_BEING_IMPORTED]) ||
            !empty($options[EmailEntity::SAVE_OPTION_IS_JUST_SENT])
        ) {
            if (!$entity->has(self::ADDRESS_FROM)) {
                $this->loadFromField($entity);
            }

            if (!$entity->has(self::ADDRESS_TO)) {
                $this->loadToField($entity);
            }

            $this->applyUsersFilters($entity);
        }
    }

    /**
     * @internal
     */
    public function fillAccount(
        EmailEntity $entity,
        bool $enforceAccountAcl = false,
        ?Acl $importingUserAcl = null,
    ): void {
        if (!$entity->isNew()) {
            $entity->setAccount(null);
        }

        $parent = $entity->getParent();

        if (!$parent) {
            return;
        }

        $accountId = null;

        if ($parent->getEntityType() == Account::ENTITY_TYPE) {
            $accountId = $parent->getId();
        }

        if (
            !$accountId &&
            $parent->get('accountId') &&
            $parent instanceof CoreEntity &&
            $parent->getRelationParam('account', RelationParam::ENTITY) === Account::ENTITY_TYPE
        ) {
            if (
                $enforceAccountAcl &&
                (
                    $importingUserAcl === null ||
                    !$importingUserAcl->checkScope(Account::ENTITY_TYPE, Table::ACTION_READ) ||
                    !$this->isAccountLinkReadable($importingUserAcl, $parent->getEntityType())
                )
            ) {
                return;
            }

            $accountId = $parent->get('accountId');
        }

        if ($accountId) {
            if (
                $enforceAccountAcl &&
                (
                    $importingUserAcl === null ||
                    !$importingUserAcl->checkScope(Account::ENTITY_TYPE, Table::ACTION_READ) ||
                    !$this->isAccountLinkReadable($importingUserAcl, EmailEntity::ENTITY_TYPE)
                )
            ) {
                return;
            }

            $account = $this->entityManager->getRDBRepositoryByClass(Account::class)->getById($accountId);

            if ($account) {
                if ($enforceAccountAcl && !$importingUserAcl->checkEntityRead($account)) {
                    return;
                }

                $entity->setAccount($account);
            }
        }
    }

    private function isAccountLinkReadable(Acl $acl, string $scope): bool
    {
        if (
            !$acl->checkField($scope, 'account', Table::ACTION_READ) ||
            !$acl->checkLink($scope, 'account', Table::ACTION_READ)
        ) {
            return false;
        }

        if (
            in_array('account', $acl->getScopeForbiddenFieldList($scope, Table::ACTION_READ), true) ||
            in_array('account', $acl->getScopeForbiddenLinkList($scope, Table::ACTION_READ), true)
        ) {
            return false;
        }

        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList($scope, Table::ACTION_READ);

        foreach (['account', 'accountId', 'accountName'] as $attr) {
            if (in_array($attr, $forbiddenAttrs, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @internal
     */
    public function applyUsersFilters(EmailEntity $entity): void
    {
        foreach ($entity->getUsers()->getIdList() as $userId) {
            if (
                $entity->getStatus() === EmailEntity::STATUS_SENT &&
                $entity->getSentBy()?->getId() === $userId
            ) {
                continue;
            }

            $filter = $this->emailFilterManager->getMatchingFilter($entity, $userId);

            if (!$filter) {
                continue;
            }

            if ($filter->getAction() === EmailFilter::ACTION_SKIP) {
                $entity->setUserColumnInTrash($userId, true);
            } else if ($filter->getAction() === EmailFilter::ACTION_MOVE_TO_FOLDER) {
                if ($filter->getEmailFolderId()) {
                    $entity->setUserColumnFolderId($userId, $filter->getEmailFolderId());
                }
            }

            if ($filter->markAsRead()) {
                $entity->setUserColumnIsRead($userId, true);
            }

            if ($filter->skipNotification()) {
                $entity->setUserSkipNotification($userId);
            }
        }
    }

    /**
     * @param EmailEntity $entity
     */
    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        if (
            !$entity->isNew() &&
            $entity->getParentType() &&
            $entity->getParentId() &&
            $entity->isAttributeChanged('parentId')
        ) {
            /** @var EntityCollection<EmailEntity> $replyList */
            $replyList = $this->getRelation($entity, 'replies')
                ->find();

            foreach ($replyList as $reply) {
                if ($reply->getId() === $entity->getId()) {
                    continue;
                }

                if ($reply->getParentId()) {
                    continue;
                }

                $reply->setMultiple([
                    'parentId' => $entity->getParentId(),
                    'parentType' => $entity->getParentType(),
                ]);

                $this->entityManager->saveEntity($reply, [
                    SaveOption::SKIP_MODIFIED_BY => true,
                ]);
            }
        }

        if (
            (
                $entity->getStatus() === EmailEntity::STATUS_ARCHIVED ||
                $entity->getStatus() === EmailEntity::STATUS_SENT
            ) &&
            (
                $entity->isAttributeChanged('status') ||
                $entity->isNew()
            )
        ) {
            $replied = $entity->getReplied();

            if (
                $replied &&
                $replied->getId() !== $entity->getId() &&
                !$replied->isReplied()
            ) {
                $enforceImportingAcl = !empty($options['enforceImportingAccountAcl']) ||
                    array_key_exists('importingUserAcl', $options);
                $importingUserAcl = ($options['importingUserAcl'] ?? null) instanceof Acl
                    ? $options['importingUserAcl']
                    : null;

                if (
                    !$enforceImportingAcl ||
                    (
                        $importingUserAcl !== null &&
                        $importingUserAcl->checkEntityEdit($replied)
                    )
                ) {
                    $replied->setIsReplied();

                    $this->entityManager->saveEntity($replied, [
                        SaveOption::SILENT => true,
                        SaveOption::SKIP_MODIFIED_BY => true,
                    ]);
                }
            }
        }

        if ($entity->get('isBeingImported')) {
            $entity->set('isBeingImported', false);
        }
    }

    private function getEmailAddressRepository(): EmailAddressRepository
    {
        /** @var EmailAddressRepository */
        return $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);
    }

    /**
     * @param string[] $addressList
     */
    private function addAddresses(EmailEntity $entity, string $type, array &$addressList): void
    {
        $value = $entity->get($type) ?? '';

        $splitList = explode(';', $value);

        foreach ($splitList as $address) {
            if (!in_array($address, $addressList)) {
                $addressList[] = $address;
            }
        }
    }

    private function processBeforeSaveAddresses(
        EmailEntity $entity,
        bool $skipAddressUserLinking = false,
        ?string $importingUserId = null,
    ): void {
        $hasOne =
            $entity->has(self::ADDRESS_FROM) ||
            $entity->has(self::ADDRESS_TO) ||
            $entity->has(self::ADDRESS_CC) ||
            $entity->has(self::ADDRESS_BCC) ||
            $entity->has(self::ADDRESS_REPLY_TO);

        if (!$hasOne) {
            return;
        }

        if (!$entity->has('usersIds')) {
            $entity->loadLinkMultipleField('users');
        }

        if ($entity->has(self::ADDRESS_FROM)) {
            $this->processBeforeSaveFrom($entity, $skipAddressUserLinking, $importingUserId);
        }

        if ($entity->has(self::ADDRESS_TO)) {
            $this->prepareAddresses($entity, self::ADDRESS_TO, !$skipAddressUserLinking, $skipAddressUserLinking);
        }

        if ($entity->has(self::ADDRESS_CC)) {
            $this->prepareAddresses($entity, self::ADDRESS_CC, false, $skipAddressUserLinking);
        }

        if ($entity->has(self::ADDRESS_BCC)) {
            $this->prepareAddresses($entity, self::ADDRESS_BCC, false, $skipAddressUserLinking);
        }

        if ($entity->has(self::ADDRESS_REPLY_TO)) {
            $this->prepareAddresses($entity, self::ADDRESS_REPLY_TO, false, true);
        }
    }

    private function processBeforeSaveFrom(
        EmailEntity $entity,
        bool $skipAddressUserLinking = false,
        ?string $importingUserId = null,
    ): void {
        $from = trim($entity->getFromAddress() ?? '');

        if (!$from) {
            $entity->set(self::ATTR_FROM_EMAIL_ADDRESS_ID, null);

            return;
        }

        $ids = $this->getEmailAddressRepository()->getIdListFormAddressList([$from]);

        if ($ids === []) {
            return;
        }

        $entity->set(self::ATTR_FROM_EMAIL_ADDRESS_ID, $ids[0]);
        $entity->set(self::ATTR_FROM_EMAIL_ADDRESS_NAME, $from);

        if (!$skipAddressUserLinking) {
            $this->addUserByEmailAddressId($entity, $ids[0], true);
        }

        if ($entity->getSentBy()) {
            return;
        }

        $user = $this->getEmailAddressRepository()->getEntityByAddressId($ids[0], UserEntity::ENTITY_TYPE, true);

        if (
            $user instanceof UserEntity &&
            $entity->getStatus() !== EmailEntity::STATUS_DRAFT &&
            $user->getType() !== UserEntity::TYPE_PORTAL &&
            (!$skipAddressUserLinking || ($importingUserId !== null && $user->getId() === $importingUserId))
        ) {
            $entity->setSentBy($user);
        }
    }

    /**
     * @return string[]
     */
    private function explodeAndPrepareAddressList(string $addressValue): array
    {
        $addressList = array_map(fn ($item) => trim($item), explode(';', $addressValue));

        return array_filter($addressList, fn ($item) => filter_var($item, FILTER_VALIDATE_EMAIL) !== false);
    }
}
