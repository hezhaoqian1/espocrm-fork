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

namespace Espo\Classes\Record\PortalRole;

use Espo\Core\Acl\Cache\Clearer;
use Espo\Core\DataManager;
use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\Restorer;
use Espo\Entities\PortalRole;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * @implements Restorer<PortalRole>
 * @noinspection PhpUnused
 */
class DeletedRestorer implements Restorer, EntityManagerAware
{
    private ?EntityManager $entityManager = null;

    public function __construct(
        private DefaultRestorer $defaultRestorer,
        private Clearer $clearer,
        private DataManager $dataManager,
    ) {}

    public function setEntityManager(EntityManager $entityManager): void
    {
        $this->entityManager = $entityManager;
    }

    /**
     * @inheritDoc
     */
    public function restore(Entity $entity): void
    {
        $this->defaultRestorer->restore($entity);

        if ($this->entityManager !== null) {
            $txManager = $this->entityManager->getTransactionManager();

            if ($txManager->getLevel() > 0) {
                $txManager->addAfterCommitCallback(function (): void {
                    $this->clearer->clearForAllPortalUsers();
                    $this->dataManager->updateCacheTimestamp();
                });

                return;
            }
        }

        $this->clearer->clearForAllPortalUsers();
        $this->dataManager->updateCacheTimestamp();
    }
}
