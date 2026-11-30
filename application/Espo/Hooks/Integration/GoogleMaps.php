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

namespace Espo\Hooks\Integration;

use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;

use Espo\Entities\Integration;

use Espo\Core\Utils\Config\ConfigWriter;

class GoogleMaps
{
    private ConfigWriter $configWriter;
    private ?EntityManager $entityManager;

    public function __construct(
        ConfigWriter $configWriter,
        ?EntityManager $entityManager = null,
    ) {
        $this->configWriter = $configWriter;
        $this->entityManager = $entityManager;
    }

    /**
     * @param Integration $entity
     */
    public function afterSave(Entity $entity): void
    {
        if ($entity->getId() !== 'GoogleMaps') {
            return;
        }

        if ($this->entityManager !== null) {
            $this->entityManager->getTransactionManager()->addAfterCommitCallback(
                fn () => $this->syncFromDatabase()
            );

            return;
        }

        $apiKey = $entity->get('apiKey');
        $mapId = $entity->get('mapId');

        if (!$entity->isEnabled()) {
            $apiKey = null;
            $mapId = null;
        }

        $this->configWriter->set('googleMapsApiKey', $apiKey);
        $this->configWriter->set('googleMapsMapId', $mapId);

        $this->configWriter->save();
    }

    /**
     * @param Integration $entity
     */
    public function afterRemove(Entity $entity): void
    {
        if ($entity->getId() !== 'GoogleMaps') {
            return;
        }

        if ($this->entityManager !== null) {
            $this->entityManager->getTransactionManager()->addAfterCommitCallback(
                fn () => $this->syncFromDatabase()
            );

            return;
        }

        $this->configWriter->set('googleMapsApiKey', null);
        $this->configWriter->set('googleMapsMapId', null);

        $this->configWriter->save();
    }

    private function syncFromDatabase(): void
    {
        $em = $this->entityManager;

        if ($em === null) {
            return;
        }

        $this->configWriter->runWithLock(function () use ($em): void {
            /** @var ?Integration $persisted */
            $persisted = $em
                ->getRDBRepositoryByClass(Integration::class)
                ->where([Attribute::ID => 'GoogleMaps'])
                ->findOne();

            $apiKey = null;
            $mapId = null;

            if (
                $persisted !== null &&
                !$persisted->isNew() &&
                $persisted->getId() === 'GoogleMaps' &&
                $persisted->isEnabled()
            ) {
                $apiKey = $persisted->get('apiKey');
                $mapId = $persisted->get('mapId');
            }

            $this->configWriter->set('googleMapsApiKey', $apiKey);
            $this->configWriter->set('googleMapsMapId', $mapId);

            $this->configWriter->save();
        });
    }
}
