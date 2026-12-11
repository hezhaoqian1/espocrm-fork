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

namespace Espo\Tools\Email\Api;

use Espo\Core\Acl;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Mail\Account\Util\AddressUtil;
use Espo\Core\Mail\Exceptions\NoSmtp;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\Utils\Security\HostCheck;
use Espo\Entities\Email;
use Espo\Entities\EmailAccount;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\Email\SendService;
use Espo\Tools\Email\TestSendData;

/**
 * Sends test emails.
 */
class PostSendTest implements Action
{
    public function __construct(
        private SendService $sendService,
        private Acl $acl,
        private HostCheck $hostCheck,
        private AddressUtil $addressUtil,
        private User $user,
        private EntityManager $entityManager,
    ) {}

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws Error
     * @throws NoSmtp
     * @throws NotFound
     */
    public function process(Request $request): Response
    {
        if ($this->user->isPortal()) {
            throw new Forbidden();
        }

        if (!$this->acl->checkScope(Email::ENTITY_TYPE)) {
            throw new Forbidden();
        }

        $data = $request->getParsedBody();

        $type = $data->type ?? null;
        $id = $data->id ?? null;
        $server = $data->server ?? null;
        $port = $data->port ?? null;
        $username = $data->username ?? null;
        $password = $data->password ?? null;
        $auth = $data->auth ?? false;
        $authMechanism = $data->authMechanism ?? null;
        $security = $data->security ?? null;
        $userId = $data->userId ?? null;
        $fromAddress = $data->fromAddress ?? null;
        $fromName = $data->fromName ?? null;
        $emailAddress = $data->emailAddress ?? null;

        if (!is_string($server)) {
            throw new BadRequest("No `server`");
        }

        if (!is_int($port)) {
            throw new BadRequest("No or bad `port`.");
        }

        if (!is_string($emailAddress)) {
            throw new BadRequest("No `emailAddress`.");
        }

        if ($type !== null && !is_string($type)) {
            throw new BadRequest("Bad `type`.");
        }

        if ($id !== null && !is_string($id)) {
            throw new BadRequest("Bad `id`.");
        }

        if ($userId !== null && !is_string($userId)) {
            throw new BadRequest("Bad `userId`.");
        }

        if ($username !== null && !is_string($username)) {
            throw new BadRequest("Bad `username`.");
        }

        if ($password !== null && !is_string($password)) {
            throw new BadRequest("Bad `password`.");
        }

        if ($authMechanism !== null && !is_string($authMechanism)) {
            throw new BadRequest("Bad `authMechanism`.");
        }

        if ($security !== null && !is_string($security)) {
            throw new BadRequest("Bad `security`.");
        }

        if ($fromAddress !== null && !is_string($fromAddress)) {
            throw new BadRequest("Bad `fromAddress`.");
        }

        if ($fromName !== null && !is_string($fromName)) {
            throw new BadRequest("Bad `fromName`.");
        }

        $this->checkAccess($type, $id, $userId);

        $auth = (bool) $auth;

        $smtpParams = SmtpParams
            ::create($server, $port)
            ->withSecurity($security)
            ->withFromName($fromName)
            ->withFromAddress($fromAddress)
            ->withAuth($auth);

        if ($auth) {
            $smtpParams = $smtpParams
                ->withUsername($username)
                ->withPassword($password)
                ->withAuthMechanism($authMechanism);
        }

        if (
            !$this->addressUtil->isAllowedAddress($smtpParams) &&
            !$this->hostCheck->isHostAndNotInternal($server)
        ) {
            throw new Forbidden("Not allowed internal host.");
        }

        $testSendData = new TestSendData($emailAddress, $type, $id, $userId);

        $this->sendService->sendTestEmail($smtpParams, $testSendData);

        return ResponseComposer::json(true);
    }

    /**
     * @throws Forbidden
     */
    private function checkAccess(?string $type, ?string $id, ?string $userId): void
    {
        if (
            $userId !== null &&
            $userId !== '' &&
            $userId !== $this->user->getId() &&
            !$this->user->isEffectiveAdmin()
        ) {
            throw new Forbidden();
        }

        if ($type === null || $type === '') {
            if (!$this->user->isEffectiveAdmin()) {
                throw new Forbidden();
            }

            return;
        }

        if ($type === 'inboundEmail') {
            if (!$this->user->isEffectiveAdmin()) {
                throw new Forbidden();
            }

            return;
        }

        if ($type === 'emailAccount') {
            if (
                !$this->acl->checkScope(EmailAccount::ENTITY_TYPE) ||
                !$this->acl->checkScope('EmailAccountScope')
            ) {
                throw new Forbidden();
            }

            if ($id === null || $id === '') {
                return;
            }

            /** @var ?EmailAccount $emailAccount */
            $emailAccount = $this->entityManager->getEntityById(EmailAccount::ENTITY_TYPE, $id);

            if (!$emailAccount) {
                throw new Forbidden();
            }

            $assignedUserId = $emailAccount->get('assignedUserId');

            if (
                !$this->user->isEffectiveAdmin() &&
                (
                    !is_string($assignedUserId) ||
                    $assignedUserId === '' ||
                    $assignedUserId !== $this->user->getId()
                )
            ) {
                throw new Forbidden();
            }

            return;
        }

        throw new Forbidden("Invalid test email type.");
    }
}
