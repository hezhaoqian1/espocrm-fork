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

namespace Espo\Classes\Select\Email\Where\ItemConverters;

use Espo\Classes\Select\Email\Helpers\EmailAddressHelper;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\ItemConverter;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Part\WhereItem as WhereClauseItem;
use Espo\ORM\Query\SelectBuilder as QueryBuilder;

class FromEquals implements ItemConverter
{
    public function __construct(
        private EmailAddressHelper $emailAddressHelper,
        private User $user,
        private UserAclManagerProvider $userAclManagerProvider,
    ) {}

    public function convert(QueryBuilder $queryBuilder, Item $item): WhereClauseItem
    {
        $value = $item->getValue();

        if (!is_string($value) || $value === '') {
            return WhereClause::fromRaw([
                Attribute::ID => null,
            ]);
        }

        try {
            $acl = $this->userAclManagerProvider->get($this->user)->createUserAcl($this->user);
        } catch (NotAvailable) {
            return WhereClause::fromRaw([
                Attribute::ID => null,
            ]);
        }

        $forbiddenFields = $acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE);
        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE);
        $forbiddenLinks = $acl->getScopeForbiddenLinkList(Email::ENTITY_TYPE);

        if (
            in_array('from', $forbiddenFields, true) ||
            in_array('from', $forbiddenAttrs, true) ||
            in_array('fromString', $forbiddenFields, true) ||
            in_array('fromString', $forbiddenAttrs, true) ||
            in_array('fromAddress', $forbiddenFields, true) ||
            in_array('fromAddress', $forbiddenAttrs, true) ||
            in_array('fromEmailAddress', $forbiddenFields, true) ||
            in_array('fromEmailAddress', $forbiddenLinks, true) ||
            in_array('fromEmailAddressId', $forbiddenAttrs, true)
        ) {
            return WhereClause::fromRaw([
                Attribute::ID => null,
            ]);
        }

        $emailAddressId = $this->emailAddressHelper->getEmailAddressIdByValue($value);

        if (!$emailAddressId) {
            return WhereClause::fromRaw([
                Attribute::ID => null,
            ]);
        }

        return WhereClause::fromRaw([
            'fromEmailAddressId' => $emailAddressId,
        ]);
    }
}
