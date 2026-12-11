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

namespace Espo\Classes\FieldProcessing\Email;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Core\FieldProcessing\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\EntityManager;
use Espo\Entities\Email;
use Espo\Entities\User;

/**
 * @implements Loader<Email>
 */
class StringDataLoader implements Loader
{
    private const LINK_EMAIL_ADDRESSES = Link::EMAIL_ADDRESSES;

    /** @var array<string, ?string> */
    private $fromEmailAddressNameCache = [];

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private ?Acl $acl = null,
    ) {}

    public function process(Entity $entity, Params $params): void
    {
        /** @var Email $entity */

        if (!$this->canReadPersonStringData()) {
            return;
        }

        $canReadFrom = $this->canReadEmailAddressField(Email::ADDRESS_FROM);
        $canReadTo = $this->canReadEmailAddressField(Email::ADDRESS_TO);

        if (!$canReadFrom && !$canReadTo) {
            return;
        }

        $userEmailAddressIdList = [];

        if ($canReadFrom) {
            $emailAddressCollection = $this->entityManager
                ->getRelation($this->user, self::LINK_EMAIL_ADDRESSES)
                ->select([Attribute::ID])
                ->find();

            foreach ($emailAddressCollection as $emailAddress) {
                $userEmailAddressIdList[] = $emailAddress->getId();
            }
        }

        $onlyName = $this->acl === null;

        if (
            ($canReadFrom && in_array($entity->get('fromEmailAddressId'), $userEmailAddressIdList)) ||
            $entity->get('createdById') === $this->user->getId() &&
            $entity->getStatus() === Email::STATUS_SENT
        ) {
            if (!$canReadTo) {
                return;
            }

            $entity->loadLinkMultipleField('toEmailAddresses');

            $idList = $entity->get('toEmailAddressesIds');
            $names = $entity->get('toEmailAddressesNames');

            if (empty($idList)) {
                return;
            }

            $list = [];

            foreach ($idList as $emailAddressId) {
                $person = $this->getEmailAddressRepository()->getEntityByAddressId($emailAddressId, null, $onlyName);

                if ($person !== null && $this->canReadPersonName($person)) {
                    $list[] = $person->get(Field::NAME);
                } else {
                    $list[] = $names->$emailAddressId;
                }
            }

            $entity->set('personStringData', 'To: ' . implode(', ', $list));

            return;
        }

        if (!$canReadFrom) {
            return;
        }

        /** @var ?string $fromEmailAddressId */
        $fromEmailAddressId = $entity->get('fromEmailAddressId');

        if (!$fromEmailAddressId) {
            return;
        }

        if (!array_key_exists($fromEmailAddressId, $this->fromEmailAddressNameCache)) {
            $person = $this->getEmailAddressRepository()->getEntityByAddressId($fromEmailAddressId, null, $onlyName);

            $fromName = ($person !== null && $this->canReadPersonName($person))
                ? $person->get(Field::NAME)
                : null;

            $this->fromEmailAddressNameCache[$fromEmailAddressId] = is_string($fromName) ? $fromName : null;
        }

        $fromName =
            $this->fromEmailAddressNameCache[$fromEmailAddressId] ??
            $entity->get('fromName') ??
            $entity->get('fromEmailAddressName');

        $entity->set('personStringData', $fromName);
    }

    private function canReadPersonStringData(): bool
    {
        if ($this->acl === null) {
            return true;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE);

        return
            $this->acl->checkField(Email::ENTITY_TYPE, 'personStringData', Table::ACTION_READ) &&
            !in_array('personStringData', $forbiddenFields, true) &&
            !in_array('personStringData', $forbiddenAttrs, true);
    }

    private function canReadEmailAddressField(string $field): bool
    {
        if ($this->acl === null) {
            return true;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList(Email::ENTITY_TYPE);

        if (
            !$this->acl->checkField(Email::ENTITY_TYPE, $field, Table::ACTION_READ) ||
            in_array($field, $forbiddenFields, true) ||
            in_array($field, $forbiddenAttrs, true)
        ) {
            return false;
        }

        if ($field === Email::ADDRESS_FROM) {
            return
                !in_array('fromString', $forbiddenFields, true) &&
                !in_array('fromString', $forbiddenAttrs, true) &&
                !in_array('fromName', $forbiddenFields, true) &&
                !in_array('fromName', $forbiddenAttrs, true) &&
                !in_array('fromAddress', $forbiddenFields, true) &&
                !in_array('fromAddress', $forbiddenAttrs, true) &&
                !in_array('fromEmailAddress', $forbiddenFields, true) &&
                !in_array('fromEmailAddress', $forbiddenLinks, true) &&
                !in_array('fromEmailAddressId', $forbiddenAttrs, true) &&
                !in_array('fromEmailAddressName', $forbiddenAttrs, true);
        }

        $link = $field . 'EmailAddresses';

        return
            !in_array($link, $forbiddenFields, true) &&
            !in_array($link, $forbiddenLinks, true) &&
            !in_array($link . 'Ids', $forbiddenAttrs, true) &&
            !in_array($link . 'Names', $forbiddenAttrs, true);
    }

    private function canReadPersonName(Entity $person): bool
    {
        if ($this->acl === null) {
            return true;
        }

        $entityType = $person->getEntityType();

        if (!$this->acl->checkEntityRead($person)) {
            return false;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);

        if (
            !$this->acl->checkField($entityType, 'emailAddress', Table::ACTION_READ) ||
            in_array('emailAddress', $forbiddenFields, true) ||
            in_array('emailAddress', $forbiddenAttrs, true) ||
            in_array('emailAddressData', $forbiddenAttrs, true) ||
            in_array('emailAddresses', $forbiddenLinks, true) ||
            in_array('emailAddresses', $forbiddenFields, true)
        ) {
            return false;
        }

        if (
            !$this->acl->checkField($entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        foreach (['firstName', 'middleName', 'lastName'] as $namePart) {
            if (!$person->hasAttribute($namePart)) {
                continue;
            }

            if (
                !$this->acl->checkField($entityType, $namePart, Table::ACTION_READ) ||
                in_array($namePart, $forbiddenFields, true) ||
                in_array($namePart, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return true;
    }

    private function getEmailAddressRepository(): EmailAddressRepository
    {
        /** @var EmailAddressRepository */
        return $this->entityManager->getRepository('EmailAddress');
    }
}
