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

namespace Espo\Core\Formula\Functions\EntityGroup;

use Espo\Core\Acl\Exceptions\Restricted;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Formula\EvaluatedArgumentList;
use Espo\Core\Formula\Exceptions\BadArgumentType;
use Espo\Core\Formula\Exceptions\Error;
use Espo\Core\Formula\Exceptions\NotAllowedUsage;
use Espo\Core\Formula\Exceptions\NotPassedEntity;
use Espo\Core\Formula\Exceptions\TooFewArguments;
use Espo\Core\Formula\Func;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\ORM\Entity;

/**
 * @noinspection PhpUnused
 */
class AddLinkMultipleIdType implements Func
{
    public function __construct(
        private SystemRestriction $systemRestriction,
        private ?Entity $entity = null,
    ) {}

    public function process(EvaluatedArgumentList $arguments): null
    {
        $entity = $this->entity ?? throw new NotPassedEntity();

        if (!$entity instanceof CoreEntity) {
            throw new Error("Non-core entity.");
        }

        if (count($arguments) < 2) {
            throw TooFewArguments::create(2);
        }

        $link = $arguments[0];
        $id = $arguments[1];

        if (!is_string($link)) {
            throw BadArgumentType::create(1, 'string');
        }

        $entityType = $entity->getEntityType();

        try {
            $this->systemRestriction->assertUpdate($entity);
        } catch (Restricted $e) {
            throw new NotAllowedUsage($e->getMessage(), previous: $e);
        }

        if (
            !$this->systemRestriction->checkFieldWrite($entityType, $link) ||
            !$this->systemRestriction->checkLinkWrite($entityType, $link)
        ) {
            throw new NotAllowedUsage("Cannot write restricted field $entityType.$link.");
        }

        if (is_array($id)) {
            foreach ($id as $item) {
                if (!is_string($item)) {
                    throw BadArgumentType::create(2, 'string[]');
                }
            }
        } else if (!is_string($id)) {
            return null;
        }

        $idsAttribute = $link . 'Ids';
        $columnsAttribute = $link . 'Columns';
        $hasPrevIds = $entity->has($idsAttribute);
        $prevIds = $hasPrevIds ? $entity->get($idsAttribute) : null;
        $hasPrevColumns = $entity->has($columnsAttribute);
        $prevColumns = $hasPrevColumns ? $entity->get($columnsAttribute) : null;

        if (is_array($id)) {
            foreach ($id as $item) {
                $entity->addLinkMultipleId($link, $item);
            }
        } else {
            $entity->addLinkMultipleId($link, $id);
        }

        try {
            $this->systemRestriction->assertUpdate($entity);
        } catch (Restricted $e) {
            if ($hasPrevIds) {
                $entity->set($idsAttribute, $prevIds);
            } else {
                $entity->clear($idsAttribute);
            }

            if ($hasPrevColumns) {
                $entity->set($columnsAttribute, $prevColumns);
            } else {
                $entity->clear($columnsAttribute);
            }

            throw new NotAllowedUsage($e->getMessage(), previous: $e);
        }

        return null;
    }
}
