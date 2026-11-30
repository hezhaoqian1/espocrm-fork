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

namespace Espo\Tools\UserSecurity\TwoFactor;

use Espo\Core\Authentication\TwoFactor\Email\EmailLogin;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Acl;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Utils\Config;
use Espo\Core\Authentication\TwoFactor\Email\Util;
use Espo\ORM\EntityManager;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\Repositories\UserData as UserDataRepository;

class EmailService
{
    public function __construct(
        private Util $util,
        private User $user,
        private EntityManager $entityManager,
        private Config $config,
        private ?Acl $acl = null,
    ) {}

    /**
     * @throws Forbidden
     * @throws NotFound
     * @throws SendingError
     */
    public function sendCode(string $userId, string $emailAddress): void
    {
        $isAdmin = $this->acl !== null ?
            $this->acl->checkAdmin() :
            $this->user->isEffectiveAdmin();

        if (!$isAdmin && $userId !== $this->user->getId()) {
            throw new Forbidden();
        }

        if ($this->user->getScopes() !== null) {
            throw new Forbidden("Allowed only for an interactive user.");
        }

        $this->checkAllowed();

        /** @var ?User $user */
        $user = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$user || $user->getId() !== $userId) {
            throw new NotFound();
        }

        if ($user->isSystem() || $user->isApi()) {
            throw new Forbidden();
        }

        if ($user->isSuperAdmin() && !$this->user->isSuperAdmin()) {
            throw new Forbidden();
        }

        if ($user->isPortal() && !$this->config->get('auth2FAInPortal')) {
            throw new Forbidden("2FA is not enabled in portals.");
        }

        if (!$user->isAdmin() && !$user->isRegular() && !$user->isPortal()) {
            throw new Forbidden();
        }

        /** @var UserDataRepository $userDataRepository */
        $userDataRepository = $this->entityManager->getRepository(UserData::ENTITY_TYPE);
        $userData = $userDataRepository->getByUserId($user->getId());

        if (
            $userData instanceof UserData &&
            $userData->getAuth2FA() &&
            $userData->getAuth2FAMethod() === EmailLogin::NAME
        ) {
            throw new Forbidden('Two-factor authentication is already enabled with this method. Reset 2FA first.');
        }

        $this->util->sendCode($user, $emailAddress);
        $this->util->storeEmailAddress($user, $emailAddress);
    }

    /**
     * @throws Forbidden
     */
    private function checkAllowed(): void
    {
        if (!$this->config->get('auth2FA')) {
            throw new Forbidden("2FA is not enabled.");
        }

        if ($this->user->isPortal() && !$this->config->get('auth2FAInPortal')) {
            throw new Forbidden("2FA is not enabled in portals.");
        }

        $methodList = $this->config->get('auth2FAMethodList') ?? [];

        if (!in_array(EmailLogin::NAME, $methodList)) {
            throw new Forbidden("Email 2FA is not allowed.");
        }
    }
}
