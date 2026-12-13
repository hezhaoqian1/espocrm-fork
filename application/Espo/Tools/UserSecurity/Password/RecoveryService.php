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

use Espo\Core\Authentication\Ldap\LdapLogin;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Exceptions\Error;
use Espo\Core\ApplicationState;
use Espo\Core\Authentication\Util\MethodProvider as AuthenticationMethodProvider;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\Exceptions\NoSmtp;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Util;
use Espo\Entities\Email;
use Espo\Entities\SystemData;
use Espo\Entities\User;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\Portal;
use Espo\Repositories\Portal as PortalRepository;
use Espo\Core\Field\DateTime;
use Espo\Core\Authentication\Logins\Espo as EspoLogin;
use Espo\Core\Htmlizer\HtmlizerFactory as HtmlizerFactory;
use Espo\Core\Job\QueueName;
use Espo\Core\Mail\EmailSender;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\TemplateFileManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\UserSecurity\Password\Jobs\RemoveRecoveryRequest;
use Espo\Tools\UserSecurity\Password\Recovery\UrlValidator;
use Throwable;

class RecoveryService
{
    /** Milliseconds. */
    private const int REQUEST_DELAY = 3000;
    private const string REQUEST_LIFETIME = '3 hours';
    private const string NEW_USER_REQUEST_LIFETIME = '2 days';
    private const string EXISTING_USER_REQUEST_LIFETIME = '2 days';
    private const string REQUEST_ID_PREFIX_RECOVERY = 'r_';
    private const string REQUEST_ID_PREFIX_NEW_USER = 'n_';
    private const string REQUEST_ID_PREFIX_EXISTING_USER = 'e_';
    private const string INTERNAL_SMTP_INTERVAL_PERIOD = '1 hour';
    private const int BATCH_SIZE = 200;

    public function __construct(
        private EntityManager $entityManager,
        private Config $config,
        private EmailSender $emailSender,
        private HtmlizerFactory $htmlizerFactory,
        private TemplateFileManager $templateFileManager,
        private Log $log,
        private JobSchedulerFactory $jobSchedulerFactory,
        private ApplicationState $applicationState,
        private AuthenticationMethodProvider $authenticationMethodProvider,
        private UrlValidator $urlValidator,
        private ApplicationConfig $applicationConfig,
    ) {}

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    public function getRequest(string $id): PasswordChangeRequest
    {
        $request = $this->entityManager
            ->getRDBRepositoryByClass(PasswordChangeRequest::class)
            ->where([PasswordChangeRequest::FIELD_REQUEST_ID => $id])
            ->findOne();

        if (!$request) {
            throw new NotFound("Password recovery: Request not found by ID.");
        }

        if ($this->isRequestExpired($request)) {
            throw new NotFound("Password recovery: Request expired.");
        }

        if (!$this->isAdminIssuedRequest($request)) {
            $this->assertNotDisabled();
        }

        $userId = $request->getUserId();

        $user = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->getById($userId);

        if (!$user || (bool) $user->get(Attribute::DELETED)) {
            throw new NotFound("Password recovery: User not found.");
        }

        $this->assertRecoveryAllowedForUser($user, $request);

        return $request;
    }

    /**
     * @throws Forbidden
     */
    public function assertRecoveryAllowedForUser(User $user, ?PasswordChangeRequest $request = null): void
    {
        if ($request === null || !$this->isAdminIssuedRequest($request)) {
            $this->assertNotDisabled();
        }

        if (
            !$user->isActive() ||
            $user->isApi() ||
            $user->isSystem() ||
            $user->isSuperAdmin() ||
            !(
                $user->isRegular() ||
                $user->isAdmin() ||
                $user->isPortal()
            )
        ) {
            throw new Forbidden("Password recovery: User is not allowed.");
        }

        if ($request !== null && $this->isAdminIssuedRequest($request)) {
            return;
        }

        if (
            $this->config->get('passwordRecoveryForInternalUsersDisabled') &&
            ($user->isRegular() || $user->isAdmin())
        ) {
            throw new Forbidden("Password recovery: Disabled for internal users.");
        }

        if (
            $this->config->get('passwordRecoveryForAdminDisabled') &&
            $user->isAdmin()
        ) {
            throw new Forbidden("Password recovery: Disabled for admin users.");
        }
    }

    private function isAdminIssuedRequest(PasswordChangeRequest $request): bool
    {
        try {
            $requestId = $request->getRequestId();
        } catch (Throwable) {
            return false;
        }

        return
            str_starts_with($requestId, self::REQUEST_ID_PREFIX_NEW_USER) ||
            str_starts_with($requestId, self::REQUEST_ID_PREFIX_EXISTING_USER);
    }

    public function isRequestExpired(PasswordChangeRequest $request): bool
    {
        $createdAt = $request->get('createdAt');

        if (!is_string($createdAt) || $createdAt === '') {
            return true;
        }

        try {
            $created = DateTime::fromString($createdAt)->toDateTime();
        } catch (Throwable) {
            return true;
        }

        $requestId = '';

        try {
            $requestId = $request->getRequestId();
        } catch (Throwable) {
            $requestId = '';
        }

        if (str_starts_with($requestId, self::REQUEST_ID_PREFIX_RECOVERY)) {
            $lifetimes = [
                $this->config->get('passwordRecoveryRequestLifetime') ?? self::REQUEST_LIFETIME,
            ];
        } elseif (str_starts_with($requestId, self::REQUEST_ID_PREFIX_NEW_USER)) {
            $lifetimes = [
                $this->config->get('passwordChangeRequestNewUserLifetime') ?? self::NEW_USER_REQUEST_LIFETIME,
            ];
        } elseif (str_starts_with($requestId, self::REQUEST_ID_PREFIX_EXISTING_USER)) {
            $lifetimes = [
                $this->config->get('passwordChangeRequestExistingUserLifetime') ?? self::EXISTING_USER_REQUEST_LIFETIME,
            ];
        } else {
            $lifetimes = [
                $this->config->get('passwordRecoveryRequestLifetime') ?? self::REQUEST_LIFETIME,
                $this->config->get('passwordChangeRequestNewUserLifetime') ?? self::NEW_USER_REQUEST_LIFETIME,
                $this->config->get('passwordChangeRequestExistingUserLifetime') ?? self::EXISTING_USER_REQUEST_LIFETIME,
            ];
        }

        $maxExpiry = null;

        foreach ($lifetimes as $lifetime) {
            if (!is_string($lifetime) || trim($lifetime) === '') {
                continue;
            }

            try {
                $candidate = $created->modify('+' . $lifetime);
            } catch (Throwable) {
                continue;
            }

            if ($maxExpiry === null || $candidate > $maxExpiry) {
                $maxExpiry = $candidate;
            }
        }

        if ($maxExpiry === null) {
            return true;
        }

        return DateTime::createNow()->toDateTime() > $maxExpiry;
    }

    public function removeRequest(string $id): void
    {
        $request = $this->entityManager
            ->getRDBRepositoryByClass(PasswordChangeRequest::class)
            ->where([PasswordChangeRequest::FIELD_REQUEST_ID => $id])
            ->findOne();

        if ($request) {
            $this->entityManager->removeEntity($request);
        }
    }

    public function removeRequestsForUser(string $userId): void
    {
        $repository = $this->entityManager->getRDBRepositoryByClass(PasswordChangeRequest::class);
        $inTransaction = $this->entityManager->getTransactionManager()->getLevel() > 0;
        $lastId = null;

        while (true) {
            $where = [PasswordChangeRequest::ATTR_USER_ID => $userId];

            if ($lastId !== null) {
                $where[Attribute::ID . '>'] = $lastId;
            }

            $builder = $repository
                ->where($where)
                ->order(Attribute::ID)
                ->limit(0, self::BATCH_SIZE);

            if ($inTransaction) {
                $builder = $builder->forUpdate();
            }

            $batch = [];

            foreach ($builder->find() as $request) {
                $batch[] = $request;
            }

            $count = count($batch);

            foreach ($batch as $request) {
                $lastId = $request->getId();

                $this->entityManager->removeEntity($request);
            }

            if ($count < self::BATCH_SIZE) {
                break;
            }
        }
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     * @throws Error
     */
    public function request(string $emailAddress, string $userName, ?string $url): bool
    {
        $config = $this->config;

        $noExposure = $config->get('passwordRecoveryNoExposure') ?? false;

        $this->assertNotDisabled();

        if ($url !== null && $url !== '') {
            $this->urlValidator->validate($url);
        }

        $microtime = microtime(true);

        $user = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->where([
                User::FIELD_USER_NAME => $userName,
                Field::EMAIL_ADDRESS => $emailAddress,
            ])
            ->findOne();

        if (!$user) {
            $this->fail("User $emailAddress not found.", 404);

            return false;
        }

        $userId = $user->getId();

        if (!$user->isActive()) {
            $this->fail("User $userId is not active.");

            return false;
        }

        if (
            !$user->isAdmin() &&
            $this->authenticationMethodProvider->get() !== EspoLogin::NAME &&
            !$this->isPortalLdapDisabled()
        ) {
            $this->fail("User $userId is not allowed, authentication method is not 'Espo'.");

            return false;
        }

        if ($user->isApi() || $user->isSystem() || $user->isSuperAdmin()) {
            $this->fail("User $userId is not allowed.");

            return false;
        }

        if ($config->get('passwordRecoveryForInternalUsersDisabled')) {
            if ($user->isRegular() || $user->isAdmin()) {
                $this->fail("User $userId is not allowed, disabled for internal users.");

                return false;
            }
        }

        if ($config->get('passwordRecoveryForAdminDisabled')) {
            if ($user->isAdmin()) {
                $this->fail("User $userId is not allowed, disabled for admin users.");

                return false;
            }
        }

        if ($this->applicationState->isPortal()) {
            if (!$user->isPortal()) {
                $this->fail("User $userId is not allowed, as it's not portal user.");

                return false;
            }

            $portalId = $this->applicationState->getPortalId();

            if (!$user->getPortals()->hasId($portalId)) {
                $this->fail("User $userId is from another portal.");

                return false;
            }
        }

        /** @var array{status: 'ok', request: PasswordChangeRequest}|array{status: 'not_found'|'already_sent'}|array{status: 'forbidden', message: string} $reservation */
        $reservation = $this->entityManager->getTransactionManager()->run(
            function () use ($user, $userId, $url, $config): array {
                $lockedUser = $this->entityManager
                    ->getRDBRepositoryByClass(User::class)
                    ->select([Attribute::ID, Attribute::DELETED, User::ATTR_TYPE, User::FIELD_IS_ACTIVE])
                    ->where([Attribute::ID => $user->getId()])
                    ->forUpdate()
                    ->findOne();

                if (!$lockedUser || (bool) $lockedUser->get(Attribute::DELETED)) {
                    return ['status' => 'not_found'];
                }

                if (!$lockedUser->isActive()) {
                    return ['status' => 'forbidden', 'message' => "User $userId is not active."];
                }

                if (
                    $lockedUser->isApi() ||
                    $lockedUser->isSystem() ||
                    $lockedUser->isSuperAdmin() ||
                    !(
                        $lockedUser->isRegular() ||
                        $lockedUser->isAdmin() ||
                        $lockedUser->isPortal()
                    )
                ) {
                    return ['status' => 'forbidden', 'message' => "User $userId is not allowed."];
                }

                if (
                    !$lockedUser->isAdmin() &&
                    $this->authenticationMethodProvider->get() !== EspoLogin::NAME &&
                    !$this->isPortalLdapDisabled()
                ) {
                    return ['status' => 'forbidden', 'message' => "User $userId is not allowed, authentication method is not 'Espo'."];
                }

                if (
                    $config->get('passwordRecoveryForInternalUsersDisabled') &&
                    ($lockedUser->isRegular() || $lockedUser->isAdmin())
                ) {
                    return ['status' => 'forbidden', 'message' => "User $userId is not allowed, disabled for internal users."];
                }

                if (
                    $config->get('passwordRecoveryForAdminDisabled') &&
                    $lockedUser->isAdmin()
                ) {
                    return ['status' => 'forbidden', 'message' => "User $userId is not allowed, disabled for admin users."];
                }

                if ($this->applicationState->isPortal() && !$lockedUser->isPortal()) {
                    return ['status' => 'forbidden', 'message' => "User $userId is not allowed, as it's not portal user."];
                }

                $existingRequests = [];

                foreach (
                    $this->entityManager
                        ->getRDBRepositoryByClass(PasswordChangeRequest::class)
                        ->where([PasswordChangeRequest::ATTR_USER_ID => $user->getId()])
                        ->order(Attribute::ID)
                        ->forUpdate()
                        ->find() as $existingRequest
                ) {
                    $existingRequests[] = $existingRequest;
                }

                $hasActiveExisting = false;

                foreach ($existingRequests as $existingRequest) {
                    if ($this->isRequestExpired($existingRequest)) {
                        $this->entityManager->removeEntity($existingRequest);

                        continue;
                    }

                    $hasActiveExisting = true;
                }

                if ($hasActiveExisting) {
                    return ['status' => 'already_sent'];
                }

                $request = $this->createRequestNoSave($lockedUser, $url, self::REQUEST_ID_PREFIX_RECOVERY);

                $this->entityManager->saveEntity($request);

                return [
                    'status' => 'ok',
                    'request' => $request,
                ];
            }
        );

        if ($reservation['status'] === 'not_found') {
            $this->fail("User $emailAddress not found.", 404);

            return false;
        }

        if ($reservation['status'] === 'forbidden') {
            $this->fail($reservation['message']);

            return false;
        }

        if ($reservation['status'] === 'already_sent') {
            if (!$noExposure) {
                throw new ForbiddenSilent('Already-Sent');
            }

            $this->fail("Denied for $userId, already sent.");

            return false;
        }

        $request = $reservation['request'];

        try {
            $this->send($request->getRequestId(), $emailAddress, $user);
        } catch (Throwable $e) {
            try {
                $this->entityManager->removeEntity($request);
            } catch (Throwable) {
                // Best-effort cleanup of reserved request on send failure.
            }

            if ($e instanceof SendingError) {
                $message = "Email sending error. " . $e->getMessage();

                $this->log->error($message);

                throw new Error("Email sending error.");
            }

            throw $e;
        }

        $lifetime = $config->get('passwordRecoveryRequestLifetime') ?? self::REQUEST_LIFETIME;

        $this->createCleanupRequestJob($request->getId(), $lifetime);

        $timeDiff = $this->calculateRemainingDelayMs($this->getDelay(), $microtime, microtime(true));

        if ($noExposure && $timeDiff > 0) {
            $this->delay($timeDiff);
        }

        return true;
    }

    /**
     * @throws Error
     */
    private function createRequestNoSave(
        User $user,
        ?string $url = null,
        string $requestIdPrefix = '',
    ): PasswordChangeRequest {
        $this->checkUser($user);

        return $this->entityManager->getRDBRepositoryByClass(PasswordChangeRequest::class)->getNew()
            ->setUserId($user->getId())
            ->setRequestId($requestIdPrefix . Util::generateCryptId())
            ->setUrl($url);
    }

    /**
     * @throws Error
     */
    public function createRequestForNewUser(User $user, ?string $url = null): PasswordChangeRequest
    {
        $this->checkUser($user);

        $entity = $this->createRequestNoSave($user, $url, self::REQUEST_ID_PREFIX_NEW_USER);

        $this->entityManager->saveEntity($entity);

        $lifetime = $this->config->get('passwordChangeRequestNewUserLifetime') ?? self::NEW_USER_REQUEST_LIFETIME;

        $this->createCleanupRequestJob($entity->getId(), $lifetime);

        return $entity;
    }

    /**
     * @throws Error
     * @throws Forbidden
     */
    public function createAndSendRequestForExistingUser(User $user, ?string $url = null): PasswordChangeRequest
    {
        $this->checkUser($user);

        if (!$user->getEmailAddressGroup()->getPrimary()) {
            throw new Error("No email address.");
        }

        $emailAddress = $user->getEmailAddressGroup()->getPrimary()->getAddress();

        $entity = $this->createRequestNoSave($user, $url, self::REQUEST_ID_PREFIX_EXISTING_USER);

        $this->entityManager->saveEntity($entity);

        try {
            $this->send($entity->getRequestId(), $emailAddress, $user);
        } catch (Throwable $e) {
            try {
                $this->entityManager->removeEntity($entity);
            } catch (Throwable) {
                // Best-effort cleanup of persisted request on send failure.
            }

            if ($e instanceof SendingError) {
                $this->log->error("Email sending error. " . $e->getMessage());

                throw new Error("Email sending error.");
            }

            throw $e;
        }

        $lifetime = $this->config->get('passwordChangeRequestExistingUserLifetime') ??
            self::EXISTING_USER_REQUEST_LIFETIME;

        $this->createCleanupRequestJob($entity->getId(), $lifetime);

        return $entity;
    }

    /**
     * @throws Error
     */
    private function checkUser(User $user): void
    {
        if (
            !$user->isActive() ||
            $user->isSystem() ||
            $user->isSuperAdmin() ||
            !(
                $user->isAdmin() ||
                $user->isRegular() ||
                $user->isPortal()
            )
        ) {
            throw new Error("User is not allowed for password change request.");
        }
    }

    private function createCleanupRequestJob(string $id, string $lifetime): void
    {
        $this->jobSchedulerFactory
            ->create()
            ->setClassName(RemoveRecoveryRequest::class)
            ->setData(['id' => $id])
            ->setTime(
                DateTime::createNow()
                    ->modify('+' . $lifetime)
                    ->toDateTime()
            )
            ->setQueue(QueueName::Q1)
            ->schedule();
    }

    private function getDelay(): int
    {
        return $this->config->get('passwordRecoveryRequestDelay') ?? self::REQUEST_DELAY;
    }

    private function calculateRemainingDelayMs(int $delayMs, float $startMicrotime, float $endMicrotime): int
    {
        $elapsedMs = (int) round(max(0.0, $endMicrotime - $startMicrotime) * 1000);

        return max(0, $delayMs - $elapsedMs);
    }

    private function delay(?int $delay = null): void
    {
        if ($delay === null) {
            $delay = $this->getDelay();
        }

        usleep($delay * 1000);
    }

    /**
     * @throws Error
     * @throws SendingError
     * @throws Forbidden
     */
    private function send(string $requestId, string $emailAddress, User $user): void
    {
        if (!$emailAddress) {
            return;
        }

        $email = $this->entityManager->getRDBRepositoryByClass(Email::class)->getNew();

        if (!$this->emailSender->hasSystemSmtp() && !$this->config->get('internalSmtpServer')) {
            throw new Error("Password recovery: SMTP credentials are not defined.");
        }

        $internalSmtpReservation = null;

        if (!$this->emailSender->hasSystemSmtp()) {
            $internalSmtpReservation = $this->reserveInternalSmtpInterval();
        }

        try {
            $sender = $this->emailSender->create()->withoutInlineAttachments();

            $subjectTpl = $this->templateFileManager->getTemplate('passwordChangeLink', 'subject', 'User');
            $bodyTpl = $this->templateFileManager->getTemplate('passwordChangeLink', 'body', 'User');

            $siteUrl = $this->applicationConfig->getSiteUrl();

            if ($user->isPortal()) {
                $portal = $this->entityManager
                    ->getRDBRepositoryByClass(Portal::class)
                    ->distinct()
                    ->join('users')
                    ->where([
                        'isActive' => true,
                        'users.id' => $user->getId(),
                    ])
                    ->findOne();

                if (!$portal) {
                    throw new Error("Portal user does not belong to any portal.");
                }

                $this->getPortalRepository()->loadUrlField($portal);

                $siteUrl = $portal->getUrl();

                if (!$siteUrl) {
                    throw new Error("Portal does not have URL.");
                }
            }

            $data = [];

            $link = $siteUrl . '?entryPoint=changePassword&id=' . $requestId;

            $data['link'] = $link;

            $htmlizer = $this->htmlizerFactory->create(true);

            $subject = $htmlizer->render($user, $subjectTpl, $data, true, true);
            $body = $htmlizer->render($user, $bodyTpl, $data, true, true);

            $email
                ->setSubject($subject)
                ->setBody($body)
                ->addToAddress($emailAddress);

            $email->set([
                'isSystem' => true,
            ]);

            if (!$this->emailSender->hasSystemSmtp()) {
                $server = $this->config->get('internalSmtpServer');
                $port = $this->config->get('internalSmtpPort');

                if (!$server || $port === null) {
                    throw new NoSmtp("No internal SMTP");
                }

                $smtpParams = SmtpParams::create($server, $port)
                    ->withAuth($this->config->get('internalSmtpAuth'))
                    ->withUsername($this->config->get('internalSmtpUsername'))
                    ->withPassword($this->config->get('internalSmtpPassword'))
                    ->withSecurity($this->config->get('internalSmtpSecurity'))
                    ->withFromName(
                        $this->config->get('outboundEmailFromName')
                    );

                $sender->withSmtpParams($smtpParams);
            }

            $sender->send($email);
        } catch (Throwable $e) {
            if ($internalSmtpReservation !== null) {
                try {
                    $this->restoreInternalSmtpInterval(
                        $internalSmtpReservation['previous'],
                        $internalSmtpReservation['reserved']
                    );
                } catch (Throwable) {
                    // Best-effort restore of internal SMTP timestamp on send failure.
                }
            }

            throw $e;
        }

        if ($internalSmtpReservation === null) {
            $this->lastPasswordRecoveryDate();
        }
    }

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    private function fail(?string $msg = null, int $errorCode = 403): void
    {
        $noExposure = $this->config->get('passwordRecoveryNoExposure') ?? false;

        if ($msg) {
            $msg = 'Password recovery: ' . $msg;

            $this->log->warning($msg);
        }

        if (!$noExposure) {
            if ($errorCode === 403) {
                throw new Forbidden();
            }

            if ($errorCode === 404) {
                throw new NotFound();
            }

            throw new Error();
        }

        $this->delay();
    }

    private function getPortalRepository(): PortalRepository
    {
        /** @var PortalRepository */
        return $this->entityManager->getRDBRepository(Portal::ENTITY_TYPE);
    }

    /**
     * @return ?array{previous: ?string, reserved: string}
     * @throws Forbidden
     */
    private function reserveInternalSmtpInterval(): ?array
    {
        /** @var string $period */
        $period = $this->config->get('passwordRecoveryInternalIntervalPeriod') ??
            self::INTERNAL_SMTP_INTERVAL_PERIOD;

        /** @var ?array{previous: ?string, reserved: string} */
        return $this->entityManager->getTransactionManager()->run(
            function () use ($period): ?array {
                $data = $this->entityManager
                    ->getRDBRepositoryByClass(SystemData::class)
                    ->where([Attribute::ID => SystemData::ONLY_ID])
                    ->forUpdate()
                    ->findOne();

                if (!$data) {
                    return null;
                }

                /** @var ?string $lastPasswordRecoveryDate */
                $lastPasswordRecoveryDate = $data->get('lastPasswordRecoveryDate');

                if ($lastPasswordRecoveryDate) {
                    $notPassed = DateTime::fromString($lastPasswordRecoveryDate)
                        ->modify('+' . $period)
                        ->isGreaterThan(DateTime::createNow());

                    if ($notPassed) {
                        throw Forbidden::createWithBody(
                            'Internal password recovery attempt interval failure.',
                            Error\Body::create()
                                ->withMessageTranslation('attemptIntervalFailure')
                                ->encode()
                        );
                    }
                }

                $reservedAt = DateTime::createNow()->toString();

                $data->set('lastPasswordRecoveryDate', $reservedAt);

                $this->entityManager->saveEntity($data);

                return [
                    'previous' => $lastPasswordRecoveryDate,
                    'reserved' => $reservedAt,
                ];
            }
        );
    }

    private function restoreInternalSmtpInterval(?string $previousDate, string $reservedDate): void
    {
        $this->entityManager->getTransactionManager()->run(
            function () use ($previousDate, $reservedDate): void {
                $data = $this->entityManager
                    ->getRDBRepositoryByClass(SystemData::class)
                    ->where([Attribute::ID => SystemData::ONLY_ID])
                    ->forUpdate()
                    ->findOne();

                if (!$data) {
                    return;
                }

                if ($data->get('lastPasswordRecoveryDate') !== $reservedDate) {
                    return;
                }

                $data->set('lastPasswordRecoveryDate', $previousDate);

                $this->entityManager->saveEntity($data);
            }
        );
    }

    private function lastPasswordRecoveryDate(): void
    {
        $data = $this->entityManager->getEntityById(SystemData::ENTITY_TYPE, SystemData::ONLY_ID);

        if (!$data) {
            return;
        }

        $data->set('lastPasswordRecoveryDate', DateTime::createNow()->toString());

        $this->entityManager->saveEntity($data);
    }

    private function isPortalLdapDisabled(): bool
    {
        return $this->applicationState->isPortal() &&
            $this->authenticationMethodProvider->get() === LdapLogin::NAME &&
            !$this->config->get('ldapPortalUserLdapAuth');
    }

    /**
     * @throws Forbidden
     */
    private function assertNotDisabled(): void
    {
        if ($this->config->get('passwordRecoveryDisabled')) {
            throw new Forbidden("Password recovery: Disabled.");
        }
    }
}
