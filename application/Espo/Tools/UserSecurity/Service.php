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

namespace Espo\Tools\UserSecurity;

use Espo\Core\Authentication\TwoFactor\Exceptions\NotConfigured;
use Espo\Core\Exceptions\Error\Body;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Utils\Log;
use Espo\ORM\EntityManager;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\Repositories\UserData as UserDataRepository;
use Espo\Core\Api\RequestNull;
use Espo\Core\Authentication\Login\Data as LoginData;
use Espo\Core\Authentication\LoginFactory;
use Espo\Core\Acl;
use Espo\Core\Authentication\TwoFactor\UserSetupFactory as TwoFactorUserSetupFactory;
use Espo\Core\Utils\Config;

use stdClass;

class Service
{
    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private Config $config,
        private LoginFactory $authLoginFactory,
        private TwoFactorUserSetupFactory $twoFactorUserSetupFactory,
        private Log $log,
        private ?Acl $acl = null,
    ) {}

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function read(string $id): stdClass
    {
        if (!$this->isAdmin() && $id !== $this->user->getId()) {
            throw new Forbidden();
        }

        $user = $this->entityManager->getRepositoryByClass(User::class)->getById($id);

        if (!$user || $user->getId() !== $id) {
            throw new NotFound();
        }

        $this->assertTargetUserAccess($user);

        $userData = $this->getUserDataRepository()->getByUserId($id);

        if (!$userData) {
            throw new NotFound();
        }

        return (object) [
            'auth2FA' => $userData->getAuth2FA(),
            'auth2FAMethod' => $userData->getAuth2FAMethod(),
        ];
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     */
    public function getTwoFactorUserSetupData(string $id, stdClass $data): stdClass
    {
        $this->assertUserWriteAccess($id);

        if (property_exists($data, 'reset') && !is_bool($data->reset)) {
            throw new BadRequest();
        }

        $isReset = $data->reset ?? false;

        $user = $this->entityManager->getRepositoryByClass(User::class)->getById($id);

        if (!$user || $user->getId() !== $id) {
            throw new NotFound();
        }

        if (!$this->config->get('auth2FA')) {
            throw new Forbidden();
        }

        $this->assertTargetUserAccess($user);

        $password = $data->password ?? null;

        if (!is_string($password) || $password === '') {
            throw new Forbidden('Password required.');
        }

        $this->checkPassword($this->user->getId(), $password);

        $auth2FAMethod = $data->auth2FAMethod ?? null;

        if (!is_string($auth2FAMethod) || $auth2FAMethod === '') {
            throw new BadRequest();
        }

        $allowedMethodList = $this->config->get('auth2FAMethodList', []);

        if (!is_array($allowedMethodList) || !in_array($auth2FAMethod, $allowedMethodList, true)) {
            throw new Forbidden('Not allowed 2FA auth method.');
        }

        $existingUserData = $this->getUserDataRepository()->getByUserId($id);

        if (!$existingUserData) {
            throw new NotFound();
        }

        if (
            !$isReset &&
            $existingUserData->getAuth2FA() &&
            $existingUserData->getAuth2FAMethod() === $auth2FAMethod
        ) {
            throw new Forbidden('Two-factor authentication is already enabled with this method. Reset 2FA first.');
        }

        try {
            $clientData = $this->twoFactorUserSetupFactory
                ->create($auth2FAMethod)
                ->getData($user);
        } catch (NotConfigured $e) {
            $this->log->error($e->getMessage());

            throw Forbidden::createWithBody(
                "2FA method '$auth2FAMethod' is not fully configured.",
                Body::create()->withMessageTranslation('2faMethodNotConfigured', 'User')
            );
        }

        if ($isReset) {
            $userData = $this->getUserDataRepository()->getByUserId($id);

            if (!$userData) {
                throw new NotFound();
            }

            $userData->set('auth2FA', false);
            $userData->set('auth2FAMethod', null);

            $this->entityManager->saveEntity($userData);
        }

        return $clientData;
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     * @throws BadRequest
     */
    public function update(string $id, stdClass $data): stdClass
    {
        $this->assertUserWriteAccess($id);

        $user = $this->entityManager->getRepositoryByClass(User::class)->getById($id);

        if (!$user || $user->getId() !== $id) {
            throw new NotFound();
        }

        $this->assertTargetUserAccess($user);

        $userData = $this->getUserDataRepository()->getByUserId($id);

        if (!$userData) {
            throw new NotFound();
        }

        $password = $data->password ?? null;

        if (!is_string($password) || $password === '') {
            throw new Forbidden('Password required.');
        }

        $this->checkPassword($this->user->getId(), $password);

        if (property_exists($data, 'auth2FA')) {
            if (!is_bool($data->auth2FA)) {
                throw new BadRequest();
            }

            $userData->set('auth2FA', $data->auth2FA);
        }

        if (property_exists($data, 'auth2FAMethod')) {
            if ($data->auth2FAMethod !== null && !is_string($data->auth2FAMethod)) {
                throw new BadRequest();
            }

            $userData->set('auth2FAMethod', $data->auth2FAMethod);
        }

        if (!$userData->get('auth2FA')) {
            $userData->set('auth2FAMethod', null);
        }

        if ($userData->get('auth2FA') && $userData->isAttributeChanged('auth2FA')) {
            if (!$this->config->get('auth2FA')) {
                throw new Forbidden('2FA is not enabled.');
            }
        }

        if ($userData->getAuth2FA()) {
            $auth2FAMethod = $userData->getAuth2FAMethod();

            if (!is_string($auth2FAMethod) || $auth2FAMethod === '') {
                throw new BadRequest('2FA method is required.');
            }

            $allowedMethodList = $this->config->get('auth2FAMethodList', []);

            if (!is_array($allowedMethodList) || !in_array($auth2FAMethod, $allowedMethodList, true)) {
                throw new Forbidden('Not allowed 2FA auth method.');
            }

            if (
                ($userData->isAttributeChanged('auth2FA') || $userData->isAttributeChanged('auth2FAMethod')) &&
                (
                    !$user->isPortal() ||
                    $this->config->get('auth2FAInPortal')
                )
            ) {
                $verifyResult = $this->twoFactorUserSetupFactory
                    ->create($auth2FAMethod)
                    ->verifyData($user, $data);

                if (!$verifyResult) {
                    throw new Forbidden('Not verified.');
                }
            }
        }

        $this->entityManager->saveEntity($userData);

        return (object) [
            'auth2FA' => $userData->getAuth2FA(),
            'auth2FAMethod' => $userData->getAuth2FAMethod(),
        ];
    }

    /**
     * @throws Forbidden
     */
    private function checkPassword(string $id, string $password): void
    {
        $user = $this->entityManager->getRepositoryByClass(User::class)->getById($id);

        if (!$user) {
            throw new Forbidden('User is not found.');
        }

        $loginData = LoginData::createBuilder()
            ->setUsername($user->getUserName())
            ->setPassword($password)
            ->build();

        $login = $this->authLoginFactory->createDefault();

        $result = $login->login($loginData, new RequestNull());

        if ($result->isFail()) {
            throw new Forbidden('Password is incorrect.');
        }
    }

    private function getUserDataRepository(): UserDataRepository
    {
        /** @var UserDataRepository */
        return $this->entityManager->getRepository(UserData::ENTITY_TYPE);
    }

    private function isAdmin(): bool
    {
        return $this->acl !== null ?
            $this->acl->checkAdmin() :
            $this->user->isEffectiveAdmin();
    }

    /**
     * @throws Forbidden
     */
    private function assertTargetUserAccess(User $user): void
    {
        if ($user->isSystem() || $user->isApi()) {
            throw new Forbidden();
        }

        if ($user->isSuperAdmin() && !$this->user->isSuperAdmin()) {
            throw new Forbidden();
        }

        $allow =
            $user->isAdmin() ||
            $user->isRegular() ||
            ($user->isPortal() && $this->config->get('auth2FAInPortal'));

        if (!$allow) {
            throw new Forbidden();
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertUserWriteAccess(string $id): void
    {
        if (!$this->isAdmin() && $id !== $this->user->getId()) {
            throw new Forbidden();
        }

        if ($this->user->getScopes() !== null) {
            throw new Forbidden("Allowed only for an interactive user.");
        }
    }
}
