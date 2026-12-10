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

namespace Espo\Core\Utils\Acl;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Utils\Config;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\Core\AclManager;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\ApplicationState;

/**
 * @todo Use WeakMap (User as a key).
 */
class UserAclManagerProvider
{
    /** @var array<string, AclManager> */
    private $map = [];

    public function __construct(
        private EntityManager $entityManager,
        private AclManager $aclManager,
        private PortalAclManagerContainer $portalAclManagerContainer,
        private ApplicationState $applicationState,
        private ?Config $config = null,
    ) {}

    /**
     * @throws NotAvailable
     */
    public function get(User $user): AclManager
    {
        $key = $user->hasId() ? $user->getId() : spl_object_hash($user);

        if (!isset($this->map[$key])) {
            $this->map[$key] = $this->load($user);
        }

        return $this->map[$key];
    }

    /**
     * @throws NotAvailable
     */
    private function load(User $user): AclManager
    {
        $aclManager = $this->aclManager;

        if ($user->isPortal() && !$this->applicationState->isPortal()) {
            if (!$user->hasId()) {
                throw new NotAvailable("Portal user has no ID.");
            }

            /** @var Collection<Portal> $portalList */
            $portalList = $this->entityManager
                ->getRDBRepository(User::ENTITY_TYPE)
                ->getRelation($user, User::LINK_PORTALS)
                ->where(['isActive' => true])
                ->order(Attribute::ID, Order::ASC)
                ->find();

            $defaultPortalId = $this->config?->get('defaultPortalId');
            $portal = null;

            foreach ($portalList as $item) {
                if ($portal === null) {
                    $portal = $item;
                }

                if ($defaultPortalId && $item->getId() === $defaultPortalId) {
                    $portal = $item;

                    break;
                }
            }

            if (!$portal) {
                throw new NotAvailable("No active portal for portal user '" . $user->getId() . "'.");
            }

            $aclManager = $this->portalAclManagerContainer->get($portal);
        }

        return $aclManager;
    }
}
