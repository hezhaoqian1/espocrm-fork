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

namespace Espo\Tools\UserSecurity\Password;

use Espo\Core\ApplicationState;
use Espo\Core\Authentication\Ldap\LdapLogin;
use Espo\Core\Authentication\Logins\Espo;
use Espo\Core\Authentication\Util\MethodProvider as AuthenticationMethodProvider;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\PasswordHash;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\ORM\Defs\Params\FieldParam;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;
use Espo\Core\Acl;
use SensitiveParameter;
use Throwable;

class Service
{
    public function __construct(
        private User $user,
        private ServiceContainer $serviceContainer,
        private EmailSender $emailSender,
        private Config $config,
        private Generator $generator,
        private Sender $sender,
        private PasswordHash $passwordHash,
        private EntityManager $entityManager,
        private RecoveryService $recovery,
        private FieldValidationManager $fieldValidationManager,
        private Checker $checker,
        private AuthenticationMethodProvider $authenticationMethodProvider,
        private ApplicationState $applicationState,
        private RevokeAuthenticationTokensService $revokeAuthenticationTokensService,
        private ?Acl $acl = null,
    ) {}

    /**
     * Create and send a password recovery link in an email. Only for admin.
     *
     * @throws Forbidden
     * @throws NotFound
     * @throws Error
     */
    public function createAndSendPasswordRecovery(string $id): void
    {
        if (!$this->isAdmin()) {
            throw new Forbidden();
        }

        $user = $this->entityManager->getRepositoryByClass(User::class)->getById($id);

        if (!$user || $user->getId() !== $id) {
            throw new NotFound();
        }

        if (!$user->isActive()) {
            throw new Forbidden("User is not active.");
        }

        if ($user->isSuperAdmin() || $user->isSystem()) {
            throw new Forbidden();
        }

        if (
            !$user->isRegular() &&
            !$user->isAdmin() &&
            !$user->isPortal()
        ) {
            throw new Forbidden();
        }

        $this->recovery->createAndSendRequestForExistingUser($user);
    }

    /**
     * Change a password by a recovery request.
     *
     * @param string $requestId A request ID.
     * @param string $password A new password.
     *
     * @return ?string A URL to suggest to a user.
     * @throws Error
     * @throws Forbidden
     * @throws NotFound
     */
    public function changePasswordByRecovery(string $requestId, #[SensitiveParameter] string $password): ?string
    {
        $initialRequest = $this->recovery->getRequest($requestId);
        $initialUserId = $initialRequest->getUserId();

        /** @var ?string $url */
        $url = $this->entityManager->getTransactionManager()->run(
            function () use ($requestId, $initialUserId, $password): ?string {
                $lockedUser = $this->entityManager
                    ->getRDBRepositoryByClass(User::class)
                    ->select([Attribute::ID, User::ATTR_TYPE, User::FIELD_IS_ACTIVE])
                    ->where([Attribute::ID => $initialUserId])
                    ->forUpdate()
                    ->findOne();

                if (!$lockedUser) {
                    throw new NotFound("Password recovery: User not found.");
                }

                $request = $this->entityManager
                    ->getRDBRepositoryByClass(PasswordChangeRequest::class)
                    ->where([PasswordChangeRequest::FIELD_REQUEST_ID => $requestId])
                    ->forUpdate()
                    ->findOne();

                if (!$request || $request->getUserId() !== $initialUserId) {
                    throw new NotFound("Password recovery: Request not found by ID.");
                }

                if ($this->recovery->isRequestExpired($request)) {
                    throw new NotFound("Password recovery: Request expired.");
                }

                $this->recovery->assertRecoveryAllowedForUser($lockedUser, $request);

                $this->changePassword($initialUserId, $password);

                $this->recovery->removeRequestsForUser($initialUserId);

                $this->revokeAuthenticationTokensService->revokeAll($initialUserId);

                return $request->getUrl();
            }
        );

        return $url;
    }

    /**
     * Change a password with a current password check.
     *
     * @throws Forbidden
     * @throws NotFound
     * @throws Error
     */
    public function changePasswordWithCheck(
        string $userId,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $currentPassword
    ): void {
        $this->entityManager->getTransactionManager()->run(
            function () use ($userId, $password, $currentPassword): void {
                $this->entityManager
                    ->getRDBRepositoryByClass(User::class)
                    ->select([Attribute::ID])
                    ->where([Attribute::ID => $userId])
                    ->forUpdate()
                    ->findOne();

                $this->changePasswordInternal($userId, $password, true, $currentPassword);

                $this->recovery->removeRequestsForUser($userId);

                $this->revokeAuthenticationTokensService->revokeAll($userId);
            }
        );
    }

    /**
     * Change a password.
     *
     * @throws Forbidden
     * @throws NotFound
     * @throws Error
     */
    private function changePassword(string $userId, #[SensitiveParameter] string $password): void
    {
        $this->changePasswordInternal($userId, $password);
    }

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    private function changePasswordInternal(
        string $userId,
        #[SensitiveParameter] string $password,
        bool $checkCurrentPassword = false,
        #[SensitiveParameter] ?string $currentPassword = null
    ): void {

        $user = $this->entityManager->getRepositoryByClass(User::class)->getById($userId);

        if (!$user) {
            throw new NotFound();
        }

        if (
            !$user->isActive() ||
            $user->isApi() ||
            $user->isSystem()
        ) {
            throw new Forbidden();
        }

        if (
            $user->isSuperAdmin() &&
            !$this->user->isSuperAdmin()
        ) {
            throw new Forbidden();
        }

        $authenticationMethod = $this->authenticationMethodProvider->get();

        if (
            !$user->isAdmin() &&
            $authenticationMethod !== Espo::NAME &&
            !$this->isPortalLdapDisabled()
        ) {
            throw new Forbidden("Authentication method is not `Espo`.");
        }

        if (empty($password)) {
            throw new Error("Password can't be empty.");
        }

        if ($checkCurrentPassword) {
            $userFound = $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->getById($user->getId());

            if (!$userFound) {
                throw new NotFound("User not found");
            }

            if (!$this->passwordHash->verify($currentPassword ?? '', $userFound->getPassword())) {
                throw new Forbidden("Wrong password.");
            }
        }

        if (!$this->checker->checkStrength($password)) {
            throw new Forbidden("Password is weak.");
        }

        $validLength = $this->fieldValidationManager->check(
            entity: $user,
            field: User::FIELD_PASSWORD,
            type: FieldParam::MAX_LENGTH,
            data: (object) [User::FIELD_PASSWORD => $password],
        );

        if (!$validLength) {
            throw new Forbidden("Password exceeds max length.");
        }

        $this->savePassword($user, $password);
    }

    /**
     * Send access info for a new user.
     *
     * @throws Error
     * @throws SendingError
     */
    public function sendAccessInfoForNewUser(User $user): void
    {
        $fetchedType = $user->getFetched(User::ATTR_TYPE);
        $normalizedFetchedType = is_string($fetchedType) ? strtolower(trim($fetchedType)) : '';

        if (
            $user->isSuperAdmin() ||
            $user->isSystem() ||
            $user->isApi() ||
            in_array($normalizedFetchedType, [User::TYPE_SUPER_ADMIN, User::TYPE_SYSTEM, User::TYPE_API], true)
        ) {
            throw new Error("Can't send access info for user '{$user->getId()}'. User type is not allowed.");
        }

        $emailAddress = $user->getEmailAddress();

        if ($emailAddress === null) {
            throw new Error("Can't send access info for user '{$user->getId()}' w/o email address.");
        }

        if (!$this->isSmtpConfigured()) {
            throw new Error("Can't send access info. SMTP is not configured.");
        }

        $request = $this->recovery->createRequestForNewUser($user);

        if (
            !$user->isActive() ||
            !($user->isRegular() || $user->isAdmin() || $user->isPortal())
        ) {
            $this->entityManager->removeEntity($request);

            throw new Error("Can't send access info for user '{$user->getId()}'. User is not active or type is not allowed.");
        }

        $stubPassword = $this->generator->generate();

        try {
            $this->savePasswordSilent($user, $stubPassword);
        } catch (Throwable $e) {
            $this->entityManager->removeEntity($request);

            throw $e;
        }

        $this->sender->sendAccessInfo($user, $request);
    }

    /**
     * Generate a new password and send it in an email. Only for admin.
     *
     * @throws Forbidden
     * @throws NotFound
     * @throws Error
     */
    public function generateAndSendNewPasswordForUser(string $id): void
    {
        if (!$this->isAdmin()) {
            throw new Forbidden();
        }

        $user = $this->serviceContainer->getByClass(User::class)->getEntity($id);

        if (!$user || $user->getId() !== $id) {
            throw new NotFound();
        }

        if (!$user->isActive()) {
            throw new Forbidden("User is not active.");
        }

        if ($user->isApi()) {
            throw new Forbidden();
        }

        if ($user->isSuperAdmin()) {
            throw new Forbidden();
        }

        if ($user->isSystem()) {
            throw new Forbidden();
        }

        if (!$user->getEmailAddress()) {
            throw new Forbidden("Generate new password: Can't process because user doesn't have email address.");
        }

        if (!$this->isSmtpConfigured()) {
            throw new Forbidden("Generate new password: Can't process because SMTP is not configured.");
        }

        $password = $this->generator->generate();
        $transactionManager = $this->entityManager->getTransactionManager();

        /** @var User $freshUser */
        $freshUser = $transactionManager->run(
            function () use ($id, $password): User {
                $lockedUser = $this->entityManager
                    ->getRDBRepositoryByClass(User::class)
                    ->select([Attribute::ID, Attribute::DELETED, User::ATTR_TYPE, User::FIELD_IS_ACTIVE])
                    ->where([Attribute::ID => $id])
                    ->forUpdate()
                    ->findOne();

                if (!$lockedUser || (bool) $lockedUser->get(Attribute::DELETED)) {
                    throw new NotFound();
                }

                if (
                    !$lockedUser->isActive() ||
                    $lockedUser->isApi() ||
                    $lockedUser->isSuperAdmin() ||
                    $lockedUser->isSystem()
                ) {
                    throw new Forbidden("User is not active.");
                }

                $freshUser = $this->entityManager
                    ->getRDBRepositoryByClass(User::class)
                    ->getById($id) ?? $lockedUser;

                if (!$freshUser->getEmailAddress()) {
                    throw new Forbidden("Generate new password: Can't process because user doesn't have email address.");
                }

                if ($freshUser->isPortal() && !$this->hasActivePortalForUser($id)) {
                    throw new Forbidden("Generate new password: Can't process because portal user has no active portals.");
                }

                $this->savePassword($freshUser, $password);

                $this->recovery->removeRequestsForUser($id);

                $this->revokeAuthenticationTokensService->revokeAll($id);

                return $freshUser;
            }
        );

        $sendPassword = function () use ($freshUser, $password): void {
            try {
                $this->sender->sendPassword($freshUser, $password);
            } catch (SendingError) {
                throw new Error("Email sending error.");
            }
        };

        if ($transactionManager->isStarted()) {
            $transactionManager->addAfterCommitCallback($sendPassword);

            return;
        }

        $sendPassword();
    }

    private function hasActivePortalForUser(string $userId): bool
    {
        $portal = $this->entityManager
            ->getRDBRepositoryByClass(Portal::class)
            ->distinct()
            ->join('users')
            ->where([
                'isActive' => true,
                'users.id' => $userId,
            ])
            ->findOne();

        return $portal !== null;
    }

    private function savePassword(User $user, #[SensitiveParameter] string $password): void
    {
        $this->setPassword($user, $password);

        $this->entityManager->saveEntity($user);
    }

    private function savePasswordSilent(User $user, #[SensitiveParameter] string $password): void
    {
        $this->setPassword($user, $password);

        $this->entityManager->saveEntity($user, [SaveOption::SILENT => true]);
    }

    private function isAdmin(): bool
    {
        return $this->acl !== null ?
            $this->acl->checkAdmin() :
            $this->user->isEffectiveAdmin();
    }

    private function isSmtpConfigured(): bool
    {
        return $this->emailSender->hasSystemSmtp();
    }

    private function isPortalLdapDisabled(): bool
    {
        return $this->applicationState->isPortal() &&
            $this->authenticationMethodProvider->get() === LdapLogin::NAME &&
            !$this->config->get('ldapPortalUserLdapAuth');
    }

    private function setPassword(User $user, #[SensitiveParameter] string $password): void
    {
        $user->set(User::FIELD_PASSWORD, $this->passwordHash->hash($password));
    }
}
