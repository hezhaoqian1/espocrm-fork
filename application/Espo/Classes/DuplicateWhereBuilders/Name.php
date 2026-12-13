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

namespace Espo\Classes\DuplicateWhereBuilders;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Di;
use Espo\Core\Duplicate\WhereBuilder;

use Espo\Core\Name\Field;
use Espo\ORM\Entity;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\WhereItem;

/**
 * @implements WhereBuilder<Entity>
 */
class Name implements WhereBuilder, Di\AclAware
{
    private ?Acl $acl = null;

    public function setAcl(Acl $acl): void
    {
        $this->acl = $acl;
    }

    public function build(Entity $entity): ?WhereItem
    {
        if ($this->acl !== null) {
            $entityType = $entity->getEntityType();
            $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
            $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

            if (
                !$this->acl->tryCheck($entityType, Table::ACTION_READ) ||
                !$this->acl->checkField($entityType, Field::NAME, Table::ACTION_READ) ||
                in_array(Field::NAME, $forbiddenFields, true) ||
                in_array(Field::NAME, $forbiddenAttrs, true)
            ) {
                return null;
            }
        }

        if ($entity->get(Field::NAME)) {
            return Cond::equal(
                Cond::column(Field::NAME),
                $entity->get(Field::NAME)
            );
        }

        return null;
    }
}
