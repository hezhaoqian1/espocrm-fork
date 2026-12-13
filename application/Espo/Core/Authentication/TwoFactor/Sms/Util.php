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

namespace Espo\Core\Authentication\TwoFactor\Sms;

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Config;
use Espo\Core\Sms\SmsSender;
use Espo\Core\Sms\SmsFactory;
use Espo\Core\Utils\Language;
use Espo\Core\Field\DateTime;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Order;
use Espo\Entities\User;
use Espo\Entities\Sms;
use Espo\Entities\TwoFactorCode;
use Espo\Entities\UserData;
use Espo\Repositories\UserData as UserDataRepository;

use RuntimeException;
use Throwable;

use const STR_PAD_LEFT;

class Util
{
    private const METHOD = SmsLogin::NAME;

    /**
     * A lifetime of a code.
     */
    private const CODE_LIFETIME_PERIOD = '10 minutes';
    /**
     * A max number of attempts to try a single code.
     */
    private const CODE_ATTEMPTS_COUNT = 5;
    /**
     * A length of a code.
     */
    private const CODE_LENGTH = 6;
    /**
     * A max number of codes tried by a user in a period defined by `CODE_LIMIT_PERIOD`.
     */
    private const CODE_LIMIT = 5;
    /**
     * A period for limiting trying to too many codes.
     */
    private const CODE_LIMIT_PERIOD = '20 minutes';

    public function __construct(
        private EntityManager $entityManager,
        private Config $config,
        private SmsSender $smsSender,
        private Language $language,
        private SmsFactory $smsFactory
    ) {}

    /**
     * @throws Forbidden
     */
    public function storePhoneNumber(User $user, string $phoneNumber): void
    {
        $this->checkPhoneNumberIsUsers($user, $phoneNumber);

        $userData = $this->getUserDataRepository()->getByUserId($user->getId());

        if (!$userData) {
            throw new RuntimeException();
        }

        $userData->set('auth2FASmsPhoneNumber', $phoneNumber);

        $this->entityManager->saveEntity($userData);
    }

    public function verifyCode(User $user, string $code): bool
    {
        /** @var bool $verified */
        $verified = $this->entityManager->getTransactionManager()->run(
            function () use ($user, $code): bool {
                $this->lockUser($user);

                $codeEntity = $this->findCodeEntityForUpdate($user);

                if (!$codeEntity) {
                    return false;
                }

                if ($codeEntity->getAttemptsLeft() <= 0 || !$this->isCodeValidByLifetime($codeEntity)) {
                    $this->inactivateExistingCodeRecords($user);

                    return false;
                }

                if (!hash_equals($codeEntity->getCode(), $code)) {
                    $this->decrementAttemptsLeft($codeEntity);

                    return false;
                }

                if (!$this->consumeCodeRecord($codeEntity)) {
                    return false;
                }

                $this->inactivateExistingCodeRecords($user);

                return true;
            }
        );

        return $verified;
    }

    /**
     * @throws Forbidden
     */
    public function sendCode(User $user, ?string $phoneNumber = null): void
    {
        if ($phoneNumber === null) {
            $phoneNumber = $this->getPhoneNumber($user);
        }

        $this->checkPhoneNumberIsUsers($user, $phoneNumber);

        $code = $this->generateCode();

        /** @var TwoFactorCode $codeEntity */
        $codeEntity = $this->entityManager->getTransactionManager()->run(
            function () use ($user, $code): TwoFactorCode {
                $this->lockUser($user);
                $this->checkCodeLimit($user);
                $this->inactivateExistingCodeRecords($user);

                return $this->createCodeRecord($user, $code);
            }
        );

        try {
            $sms = $this->createSms($code, $phoneNumber);

            $this->smsSender->send($sms);
        } catch (Throwable $e) {
            try {
                $this->consumeCodeRecord($codeEntity);
            } catch (Throwable) {
                // Best-effort inactivation on send failure; keep row for rate-limit accounting.
            }

            throw $e;
        }
    }

    private function isCodeValidByLifetime(TwoFactorCode $codeEntity): bool
    {
        $period = $this->config->get('auth2FASmsCodeLifetimePeriod') ?? self::CODE_LIFETIME_PERIOD;

        $validUntil = $codeEntity->getCreatedAt()->modify($period);

        if (DateTime::createNow()->diff($validUntil)->invert) {
            return false;
        }

        return true;
    }

    private function lockUser(User $user): void
    {
        $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->select([Attribute::ID])
            ->where([Attribute::ID => $user->getId()])
            ->forUpdate()
            ->findOne();
    }

    private function findCodeEntityForUpdate(User $user): ?TwoFactorCode
    {
        return $this->entityManager
            ->getRDBRepositoryByClass(TwoFactorCode::class)
            ->where([
                'method' => self::METHOD,
                'userId' => $user->getId(),
                'isActive' => true,
            ])
            ->order([
                [Field::CREATED_AT, Order::DESC],
                [Attribute::ID, Order::DESC],
            ])
            ->forUpdate()
            ->findOne();
    }

    /**
     * @throws Forbidden
     */
    private function getPhoneNumber(User $user): string
    {
        $userData = $this->getUserDataRepository()->getByUserId($user->getId());

        if (!$userData) {
            throw new RuntimeException("UserData not found.");
        }

        $phoneNumber = $userData->get('auth2FASmsPhoneNumber');

        if ($phoneNumber) {
            return $phoneNumber;
        }

        if ($user->getPhoneNumberGroup()->getCount() === 0) {
            throw new Forbidden("User does not have phone number.");
        }

        /** @var string */
        return $user->getPhoneNumberGroup()->getPrimaryNumber();
    }

    /**
     * @throws Forbidden
     */
    private function checkPhoneNumberIsUsers(User $user, string $phoneNumber): void
    {
        $userNumberList = array_map(
            function (string $item) {
                return strtolower($item);
            },
            $user->getPhoneNumberGroup()->getNumberList()
        );

        if (!in_array(strtolower($phoneNumber), $userNumberList)) {
            throw new Forbidden("Phone number is not one of user's.");
        }
    }

    /**
     * @throws Forbidden
     */
    private function checkCodeLimit(User $user): void
    {
        $limit = $this->config->get('auth2FASmsCodeLimit') ?? self::CODE_LIMIT;
        $period = $this->config->get('auth2FASmsCodeLimitPeriod') ?? self::CODE_LIMIT_PERIOD;

        $from = DateTime::createNow()
            ->modify('-' . $period)
            ->toString();

        $count = $this->entityManager
            ->getRDBRepositoryByClass(TwoFactorCode::class)
            ->where(
                Cond::and(
                    Cond::equal(Cond::column('method'), self::METHOD),
                    Cond::equal(Cond::column('userId'), $user->getId()),
                    Cond::greaterOrEqual(Cond::column(Field::CREATED_AT), $from),
                )
            )
            ->count();

        if ($count >= $limit) {
            throw new Forbidden("Max code count exceeded.");
        }
    }

    private function generateCode(): string
    {
        $codeLength = $this->config->get('auth2FASmsCodeLength') ?? self::CODE_LENGTH;

        $max = pow(10, $codeLength) - 1;

        /** @noinspection PhpUnhandledExceptionInspection */
        return str_pad(
            (string) random_int(0, $max),
            $codeLength,
            '0',
            STR_PAD_LEFT
        );
    }

    private function createSms(string $code, string $phoneNumber): Sms
    {
        $fromNumber = $this->config->get('outboundSmsFromNumber');

        $bodyTpl = $this->language->translateLabel('yourAuthenticationCode', 'messages', 'User');

        $body = str_replace('{code}', $code, $bodyTpl);

        $sms = $this->smsFactory->create();

        $sms->setFromNumber($fromNumber);
        $sms->setBody($body);
        $sms->addToNumber($phoneNumber);

        return $sms;
    }

    private function consumeCodeRecord(TwoFactorCode $codeEntity): bool
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(TwoFactorCode::ENTITY_TYPE)
            ->where([
                Attribute::ID => $codeEntity->getId(),
                'isActive' => true,
            ])
            ->set([
                'isActive' => false,
            ])
            ->build();

        $sth = $this->entityManager
            ->getQueryExecutor()
            ->execute($query);

        return $sth->rowCount() === 1;
    }

    private function inactivateExistingCodeRecords(User $user): void
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(TwoFactorCode::ENTITY_TYPE)
            ->where([
                'userId' => $user->getId(),
                'method' => self::METHOD,
                'isActive' => true,
            ])
            ->set([
                'isActive' => false,
            ])
            ->build();

        $this->entityManager
            ->getQueryExecutor()
            ->execute($query);
    }

    private function createCodeRecord(User $user, string $code): TwoFactorCode
    {
        /** @var TwoFactorCode */
        return $this->entityManager->createEntity(TwoFactorCode::ENTITY_TYPE, [
            'code' => $code,
            'userId' => $user->getId(),
            'method' => self::METHOD,
            'attemptsLeft' => $this->getCodeAttemptsCount(),
            'isActive' => true,
        ]);
    }

    private function getUserDataRepository(): UserDataRepository
    {
        /** @var UserDataRepository */
        return $this->entityManager->getRepository(UserData::ENTITY_TYPE);
    }

    private function decrementAttemptsLeft(TwoFactorCode $codeEntity): void
    {
        $attemptsLeft = max(0, $codeEntity->getAttemptsLeft() - 1);

        $codeEntity->set('attemptsLeft', $attemptsLeft);

        if ($attemptsLeft === 0) {
            $codeEntity->setInactive();
        }

        $this->entityManager->saveEntity($codeEntity);
    }

    private function getCodeAttemptsCount(): int
    {
        return $this->config->get('auth2FASmsCodeAttemptsCount') ?? self::CODE_ATTEMPTS_COUNT;
    }
}
