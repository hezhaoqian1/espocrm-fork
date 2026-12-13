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
use Espo\ORM\EntityManager;
use Espo\Core\AclManager;
use Espo\Core\Portal\AclManager as PortalAclManager;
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

        if ($user->isPortal()) {
            $requestPortalId = $this->applicationState->isPortal()
                ? $this->applicationState->getPortal()->getId()
                : '';
            $explicitPortalId = $user->getPortalId() ?? '';

            $key .= ':p:' . $requestPortalId . ':' . $explicitPortalId;
        }

        if (!isset($this->map[$key])) {
            $this->map[$key] = $this->load($user);
        }

        return $this->map[$key];
    }

    public function resolveActivePortal(User $user): ?Portal
    {
        if (!$user->isPortal() || !$user->hasId()) {
            return null;
        }

        $explicitPortalId = $user->getPortalId();

        if (is_string($explicitPortalId) && $explicitPortalId !== '') {
            if (
                $this->applicationState->isPortal() &&
                $this->applicationState->getPortal()->getId() === $explicitPortalId
            ) {
                $portal = $this->applicationState->getPortal();

                if (
                    $portal->isActive() &&
                    (
                        (
                            $this->applicationState->hasUser() &&
                            $this->applicationState->getUser()->getId() === $user->getId()
                        ) ||
                        $this->entityManager
                            ->getRDBRepository(User::ENTITY_TYPE)
                            ->getRelation($user, 'portals')
                            ->isRelated($portal)
                    )
                ) {
                    return $portal;
                }

                return null;
            }

            /** @var ?Portal $explicitPortal */
            $explicitPortal = $this->entityManager
                ->getRDBRepository(User::ENTITY_TYPE)
                ->getRelation($user, 'portals')
                ->where([
                    'id' => $explicitPortalId,
                    'isActive' => true,
                ])
                ->findOne();

            return $explicitPortal;
        }

        if ($this->applicationState->isPortal()) {
            $portal = $this->applicationState->getPortal();
            $isCurrentRequestUser =
                $this->applicationState->hasUser() &&
                $this->applicationState->getUser()->getId() === $user->getId();

            if ($isCurrentRequestUser) {
                return $portal->isActive() ? $portal : null;
            }

            if (
                $portal->isActive() &&
                $this->entityManager
                    ->getRDBRepository(User::ENTITY_TYPE)
                    ->getRelation($user, 'portals')
                    ->isRelated($portal)
            ) {
                return $portal;
            }
        }

        $defaultPortalId = $this->config?->get('defaultPortalId');

        if (is_string($defaultPortalId) && $defaultPortalId !== '') {
            /** @var ?Portal $defaultPortal */
            $defaultPortal = $this->entityManager
                ->getRDBRepository(User::ENTITY_TYPE)
                ->getRelation($user, 'portals')
                ->where([
                    'id' => $defaultPortalId,
                    'isActive' => true,
                ])
                ->findOne();

            if ($defaultPortal) {
                return $defaultPortal;
            }
        }

        /** @var ?Portal */
        return $this->entityManager
            ->getRDBRepository(User::ENTITY_TYPE)
            ->getRelation($user, 'portals')
            ->where(['isActive' => true])
            ->order('id')
            ->findOne();
    }

    /**
     * @throws NotAvailable
     */
    private function load(User $user): AclManager
    {
        if (!$user->isPortal()) {
            if ($this->aclManager instanceof PortalAclManager) {
                return $this->aclManager->getInternalAclManager();
            }

            return $this->aclManager;
        }

        $portal = $this->resolveActivePortal($user);

        if (!$portal) {
            $userLabel = $user->hasId() ? $user->getId() : '(unsaved)';

            throw new NotAvailable("No active portal for portal user '" . $userLabel . "'.");
        }

        if (
            $this->applicationState->isPortal() &&
            $portal->getId() === $this->applicationState->getPortal()->getId()
        ) {
            return $this->aclManager;
        }

        return $this->portalAclManagerContainer->get($portal);
    }
}
