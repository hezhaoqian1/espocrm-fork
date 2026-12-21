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

namespace Espo\ORM\DataLoader;

use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Mapper\RDBMapper;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Type\AttributeType;

class RDBLoader implements Loader
{
    public function __construct(
        private EntityManager $entityManager,
    ) {}

    public function load(Entity $entity, array $clearedMap): void
    {
        $loaded = $this->entityManager->getEntityById($entity->getEntityType(), $entity->getId());

        if (
            !$loaded &&
            $entity instanceof BaseEntity &&
            $entity->hasAttribute(Attribute::DELETED) &&
            $entity->getAttributeType(Attribute::DELETED) === AttributeType::BOOL &&
            $entity->hasLoadedAttribute(Attribute::DELETED) &&
            $entity->get(Attribute::DELETED) === true
        ) {
            $mapper = $this->entityManager->getMapper();

            if ($mapper instanceof RDBMapper) {
                $select = SelectBuilder::create()
                    ->from($entity->getEntityType())
                    ->where([Attribute::ID => $entity->getId()])
                    ->withDeleted()
                    ->build();

                $loaded = $mapper->selectOne($select);
            }
        }

        if (!$loaded) {
            return;
        }

        foreach ($loaded->getAttributeList() as $attribute) {
            $loadedHas = $loaded instanceof BaseEntity
                ? $loaded->hasLoadedAttribute($attribute)
                : $loaded->has($attribute);

            if (!$loadedHas) {
                continue;
            }

            $value = $loaded instanceof BaseEntity
                ? $loaded->getLoadedAttributeValue($attribute)
                : $loaded->get($attribute);

            $hasFetched = $entity instanceof BaseEntity
                ? $entity->hasLoadedFetchedAttribute($attribute)
                : $entity->hasFetched($attribute);

            if (!$hasFetched) {
                $entity->setFetched($attribute, $value);
            }

            $hasLoaded = $entity instanceof BaseEntity
                ? $entity->hasLoadedAttribute($attribute)
                : $entity->has($attribute);

            if (!$hasLoaded && !($clearedMap[$attribute] ?? false)) {
                $entity->set($attribute, $value);
            }
        }
    }
}
