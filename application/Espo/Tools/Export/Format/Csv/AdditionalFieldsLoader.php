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

namespace Espo\Tools\Export\Format\Csv;

use Espo\Core\FieldProcessing\LinkMultiple\ListLoader as LinkMultipleListLoader;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Entity;
use Espo\Tools\Export\BatchAdditionalFieldsLoader;

/**
 * @noinspection PhpUnused
 */
class AdditionalFieldsLoader implements BatchAdditionalFieldsLoader
{
    public function __construct(
        private Metadata $metadata,
        private ?LinkMultipleListLoader $linkMultipleListLoader = null,
        private ?EntityManager $entityManager = null,
    ) {}

    public function load(Entity $entity, array $fieldList): void
    {
        if (!$entity instanceof CoreEntity) {
            return;
        }

        foreach ($fieldList as $field) {
            $fieldType = $this->metadata
                ->get(['entityDefs', $entity->getEntityType(), 'fields', $field, 'type']);

            if (
                $fieldType === FieldType::LINK_MULTIPLE ||
                $fieldType === FieldType::ATTACHMENT_MULTIPLE
            ) {
                if (!$entity->has($field . 'Ids') && $entity->hasLinkMultipleField($field)) {
                    $entity->loadLinkMultipleField($field);
                }
            }
        }
    }

    public function loadBatch(array $entityList, array $fieldList): void
    {
        if ($entityList === [] || $fieldList === []) {
            return;
        }

        if ($this->linkMultipleListLoader === null && $this->entityManager === null) {
            foreach ($entityList as $entity) {
                $this->load($entity, $fieldList);
            }

            return;
        }

        /** @var array<string, CoreEntity[]> $grouped */
        $grouped = [];

        foreach ($entityList as $entity) {
            if (!$entity instanceof CoreEntity) {
                continue;
            }

            $grouped[$entity->getEntityType()][] = $entity;
        }

        foreach ($grouped as $entityType => $entities) {
            foreach ($fieldList as $field) {
                $fieldType = $this->metadata
                    ->get(['entityDefs', $entityType, 'fields', $field, 'type']);

                if (
                    $fieldType !== FieldType::LINK_MULTIPLE &&
                    $fieldType !== FieldType::ATTACHMENT_MULTIPLE
                ) {
                    continue;
                }

                /** @var CoreEntity[] $pending */
                $pending = [];

                foreach ($entities as $entity) {
                    if (!$entity->has($field . 'Ids') && $entity->hasLinkMultipleField($field)) {
                        $pending[] = $entity;
                    }
                }

                if ($pending === []) {
                    continue;
                }

                $listLoader = $this->getLinkMultipleListLoader();

                if ($listLoader === null) {
                    foreach ($pending as $entity) {
                        $entity->loadLinkMultipleField($field);
                    }

                    continue;
                }

                $listLoader->loadFieldForEntities($entityType, $pending, $field);
            }
        }
    }

    private function getLinkMultipleListLoader(): ?LinkMultipleListLoader
    {
        if ($this->linkMultipleListLoader !== null) {
            return $this->linkMultipleListLoader;
        }

        if ($this->entityManager === null) {
            return null;
        }

        $ormDefs = $this->entityManager->getDefs();

        if (!$ormDefs instanceof OrmDefs) {
            return null;
        }

        $this->linkMultipleListLoader = new LinkMultipleListLoader(
            $ormDefs,
            $this->entityManager,
        );

        return $this->linkMultipleListLoader;
    }
}
