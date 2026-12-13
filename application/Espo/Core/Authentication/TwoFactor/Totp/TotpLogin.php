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

namespace Espo\Core\Authentication\TwoFactor\Totp;

use Espo\Core\Authentication\HeaderKey;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\Core\Authentication\TwoFactor\Login;
use Espo\Core\Authentication\Result;
use Espo\Core\Authentication\Result\Data as ResultData;
use Espo\Core\Authentication\Result\FailReason;
use Espo\Core\Api\Request;

use RuntimeException;

/**
 * @noinspection PhpUnused
 */
class TotpLogin implements Login
{
    public const string NAME = 'Totp';

    private const int CODE_LENGTH = 6;

    public function __construct(
        private EntityManager $entityManager,
        private Util $totp
    ) {}

    public function login(Result $result, Request $request): Result
    {
        $code = $request->getHeader(HeaderKey::AUTHORIZATION_CODE);

        $user = $result->getUser();

        if (!$user) {
            throw new RuntimeException("No user.");
        }

        if (!$code) {
            return Result::secondStepRequired($user, $this->getResultData());
        }

        if ($this->verifyCode($user, $code)) {
            return $result;
        }

        return Result::fail(FailReason::CODE_NOT_VERIFIED);
    }

    private function getResultData(): ResultData
    {
        return ResultData::createWithMessage('enterTotpCode')
            ->withDataItem(Result\Data::PARAM_CODE_LENGTH, self::CODE_LENGTH);
    }

    private function verifyCode(User $user, string $code): bool
    {
        /** @var bool $verified */
        $verified = $this->entityManager->getTransactionManager()->run(
            function () use ($user, $code): bool {
                $lockedUser = $this->entityManager
                    ->getRDBRepositoryByClass(User::class)
                    ->select([Attribute::ID])
                    ->where([Attribute::ID => $user->getId()])
                    ->forUpdate()
                    ->findOne();

                if (!$lockedUser) {
                    return false;
                }

                $userData = $this->entityManager
                    ->getRDBRepositoryByClass(UserData::class)
                    ->select([Attribute::ID, 'auth2FA', 'auth2FAMethod', 'auth2FATotpSecret'])
                    ->where(['userId' => $user->getId()])
                    ->forUpdate()
                    ->findOne();

                if (!$userData) {
                    return false;
                }

                if (!$userData->get('auth2FA')) {
                    return false;
                }

                if ($userData->get('auth2FAMethod') !== self::NAME) {
                    return false;
                }

                $secret = $userData->get('auth2FATotpSecret');

                if (!is_string($secret) || $secret === '') {
                    return false;
                }

                $timeSlice = $this->totp->verifyCodeWithTimeSlice($secret, $code);

                if ($timeSlice === null) {
                    return false;
                }

                return $this->totp->consumeTimeSlice($this->entityManager, $user->getId(), $secret, $timeSlice);
            }
        );

        return $verified;
    }
}
