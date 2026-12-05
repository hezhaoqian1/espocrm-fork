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
use Espo\ORM\Entity;
use Espo\Core\FieldProcessing\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\EntityManager;
use Espo\Repositories\Email as EmailRepository;
use Espo\Entities\Email;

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
                            !in_array('fromAddress', $forbiddenFields, true) &&
                            !in_array('fromAddress', $forbiddenAttrs, true) &&
                            !in_array('fromEmailAddress', $forbiddenFields, true) &&
                            !in_array('fromEmailAddress', $forbiddenLinks, true) &&
                            !in_array('fromEmailAddressId', $forbiddenAttrs, true);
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
                            !in_array('replyToAddress', $forbiddenFields, true) &&
                            !in_array('replyToAddress', $forbiddenAttrs, true);
                    }

                    return true;
                }
            ));
        }

        $repository->loadNameHash($entity, $fieldList);
    }
}
