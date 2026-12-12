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
use Espo\ORM\Entity;
use Espo\Core\FieldProcessing\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\EntityManager;
use Espo\Repositories\Email as EmailRepository;
use Espo\Entities\Email;
use stdClass;

/**
 * @implements Loader<Email>
 */
class AddressDataLoader implements Loader
{
    public function __construct(
        private EntityManager $entityManager,
        private ?Acl $acl = null,
    ) {}

    /**
     * @param Email $entity
     */
    public function process(Entity $entity, Params $params): void
    {
        /** @var EmailRepository $repository */
        $repository = $this->entityManager->getRepository(Email::ENTITY_TYPE);

        $fieldList = [
            Email::ADDRESS_FROM,
            Email::ADDRESS_TO,
            Email::ADDRESS_CC,
            Email::ADDRESS_BCC,
            Email::ADDRESS_REPLY_TO,
        ];

        if ($this->acl !== null) {
            $acl = $this->acl;
            $forbiddenFields = $acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE);
            $forbiddenAttrs = $acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE);
            $forbiddenLinks = $acl->getScopeForbiddenLinkList(Email::ENTITY_TYPE);

            $fieldList = array_values(array_filter(
                $fieldList,
                static function (string $field) use ($acl, $forbiddenFields, $forbiddenAttrs, $forbiddenLinks): bool {
                    if (
                        !$acl->checkField(Email::ENTITY_TYPE, $field, Table::ACTION_READ) ||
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

                    if (
                        in_array($link, $forbiddenFields, true) ||
                        in_array($link, $forbiddenLinks, true) ||
                        in_array($link . 'Ids', $forbiddenAttrs, true)
                    ) {
                        return false;
                    }

                    if ($field === Email::ADDRESS_REPLY_TO) {
                        return
                            !in_array('replyToString', $forbiddenFields, true) &&
                            !in_array('replyToString', $forbiddenAttrs, true) &&
                            !in_array('replyToName', $forbiddenFields, true) &&
                            !in_array('replyToName', $forbiddenAttrs, true) &&
                            !in_array('replyToAddress', $forbiddenFields, true) &&
                            !in_array('replyToAddress', $forbiddenAttrs, true);
                    }

                    return true;
                }
            ));
        }

        $repository->loadNameHash($entity, $fieldList);

        if ($this->acl !== null) {
            $this->filterNameHashesByAcl($entity, $this->acl);
        }
    }

    private function filterNameHashesByAcl(Email $entity, Acl $acl): void
    {
        $rawTypeHash = $entity->get('typeHash');
        $rawIdHash = $entity->get('idHash');
        $rawNameHash = $entity->get('nameHash');

        $typeHash = $rawTypeHash instanceof stdClass ? clone $rawTypeHash : (object) [];
        $idHash = $rawIdHash instanceof stdClass ? clone $rawIdHash : null;
        $nameHash = $rawNameHash instanceof stdClass ? clone $rawNameHash : null;

        $emailForbiddenFields = $acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $emailForbiddenAttrs = $acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $canReadAddressNameMap =
            $acl->checkField(Email::ENTITY_TYPE, 'addressNameMap', Table::ACTION_READ) &&
            !in_array('addressNameMap', $emailForbiddenFields, true) &&
            !in_array('addressNameMap', $emailForbiddenAttrs, true);
        $addressNameMap = $canReadAddressNameMap ? $entity->get('addressNameMap') : null;
        /** @var array<string, string> $lowerAddressNameMap */
        $lowerAddressNameMap = [];

        if ($addressNameMap instanceof stdClass) {
            foreach (get_object_vars($addressNameMap) as $mapKey => $mapValue) {
                if (is_string($mapValue)) {
                    $lowerKey = "\0" . strtolower((string) $mapKey);

                    if (!isset($lowerAddressNameMap[$lowerKey])) {
                        $lowerAddressNameMap[$lowerKey] = $mapValue;
                    }
                }
            }
        }

        $modified = false;
        /** @var array<string, true> $allowedEntityAddresses */
        $allowedEntityAddresses = [];

        foreach (get_object_vars($typeHash) as $address => $targetType) {
            $addressStr = (string) $address;
            $lowerAddress = "\0" . strtolower($addressStr);
            $targetId = ($idHash instanceof stdClass && isset($idHash->$addressStr) && is_string($idHash->$addressStr))
                ? $idHash->$addressStr
                : null;

            $allowed = false;

            if (is_string($targetType) && $targetType !== '' && $targetId !== null && $targetId !== '') {
                if ($acl->checkScope($targetType, Table::ACTION_READ)) {
                    $targetEntity = $this->entityManager->getEntityById($targetType, $targetId);

                    if (
                        $targetEntity !== null &&
                        $acl->checkEntityRead($targetEntity) &&
                        $this->canReadEntityName($targetEntity, $acl)
                    ) {
                        $allowed = true;
                    }
                }
            }

            if ($allowed) {
                $allowedEntityAddresses[$lowerAddress] = true;

                continue;
            }

            $modified = true;
            unset($typeHash->$addressStr);

            if ($idHash instanceof stdClass) {
                unset($idHash->$addressStr);
            }

            if ($nameHash instanceof stdClass) {
                if (isset($lowerAddressNameMap[$lowerAddress])) {
                    $nameHash->$addressStr = $lowerAddressNameMap[$lowerAddress];
                } else {
                    unset($nameHash->$addressStr);
                }
            }
        }

        if (!$canReadAddressNameMap && $nameHash instanceof stdClass) {
            foreach (array_keys(get_object_vars($nameHash)) as $address) {
                $addressStr = (string) $address;

                if (!isset($allowedEntityAddresses["\0" . strtolower($addressStr)])) {
                    unset($nameHash->$addressStr);
                    $modified = true;
                }
            }
        }

        if (!$modified) {
            return;
        }

        if ($rawTypeHash instanceof stdClass) {
            $entity->set('typeHash', $typeHash);
            $entity->setFetched('typeHash', $typeHash);
        }

        if ($idHash instanceof stdClass) {
            $entity->set('idHash', $idHash);
            $entity->setFetched('idHash', $idHash);
        }

        if ($nameHash instanceof stdClass) {
            $entity->set('nameHash', $nameHash);
            $entity->setFetched('nameHash', $nameHash);
        }
    }

    private function canReadEntityName(Entity $targetEntity, Acl $acl): bool
    {
        $entityType = $targetEntity->getEntityType();
        $forbiddenFields = $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);
        $forbiddenLinks = $acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);

        if (
            !$acl->checkField($entityType, 'emailAddress', Table::ACTION_READ) ||
            in_array('emailAddress', $forbiddenFields, true) ||
            in_array('emailAddress', $forbiddenAttrs, true) ||
            in_array('emailAddressData', $forbiddenAttrs, true) ||
            in_array('emailAddresses', $forbiddenLinks, true) ||
            in_array('emailAddresses', $forbiddenFields, true)
        ) {
            return false;
        }

        if (
            !$acl->checkField($entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        foreach (['firstName', 'middleName', 'lastName'] as $namePart) {
            if (!$targetEntity->hasAttribute($namePart)) {
                continue;
            }

            if (
                !$acl->checkField($entityType, $namePart, Table::ACTION_READ) ||
                in_array($namePart, $forbiddenFields, true) ||
                in_array($namePart, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return true;
    }
}
