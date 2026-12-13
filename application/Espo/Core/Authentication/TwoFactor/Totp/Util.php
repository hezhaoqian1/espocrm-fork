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

use Espo\Core\Field\DateTime;
use Espo\Core\Name\Field;
use Espo\Entities\TwoFactorCode;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use RobThree\Auth\TwoFactorAuth;
use RobThree\Auth\TwoFactorAuthException;
use RuntimeException;

class Util
{
    private const int BITS = 160;

    public function verifyCode(string $secret, string $code): bool
    {
        $impl = new TwoFactorAuth();

        return $impl->verifyCode($secret, $code);
    }

    public function verifyCodeWithTimeSlice(string $secret, string $code, ?int $time = null): ?int
    {
        $impl = new TwoFactorAuth();

        $timeSlice = 0;

        $ok = $impl->verifyCode($secret, $code, 1, $time, $timeSlice);

        return $ok && $timeSlice > 0 ? $timeSlice : null;
    }

    /**
     * Atomically verify monotonicity and record a consumed TOTP time slice.
     * Caller MUST execute inside a transaction holding the canonical User FOR UPDATE lock.
     */
    public function consumeTimeSlice(
        EntityManager $entityManager,
        string $userId,
        string $secret,
        int $timeSlice
    ): bool {
        if ($timeSlice <= 0) {
            return false;
        }

        $secretPrefix = substr(hash('sha256', $secret), 0, 16);
        $expectedPrefix = $secretPrefix . ':';

        $collection = $entityManager
            ->getRDBRepositoryByClass(TwoFactorCode::class)
            ->where([
                'userId' => $userId,
                'method' => TotpLogin::NAME,
            ])
            ->order([
                [Field::CREATED_AT, Order::DESC],
                [Attribute::ID, Order::DESC],
            ])
            ->forUpdate()
            ->find();

        /** @var TwoFactorCode[] $rows */
        $rows = [];

        foreach ($collection as $row) {
            $rows[] = $row;
        }

        foreach ($rows as $row) {
            $storedCode = $row->getCode();

            if (!str_starts_with($storedCode, $expectedPrefix)) {
                continue;
            }

            $slicePart = substr($storedCode, 17);

            if (preg_match('/\A[1-9]\d*\z/', $slicePart) !== 1) {
                return false;
            }

            if ($timeSlice <= (int) $slicePart) {
                return false;
            }
        }

        $now = DateTime::createNow()->toString();
        $newCode = $expectedPrefix . $timeSlice;

        if ($rows !== []) {
            $primary = $rows[0];
            $primary->setMultiple([
                'code' => $newCode,
                'isActive' => false,
                'attemptsLeft' => 0,
                Field::CREATED_AT => $now,
            ]);

            $entityManager->saveEntity($primary);

            $count = count($rows);

            for ($i = 1; $i < $count; $i++) {
                $entityManager->removeEntity($rows[$i]);
            }

            return true;
        }

        $entityManager->createEntity(TwoFactorCode::ENTITY_TYPE, [
            'userId' => $userId,
            'method' => TotpLogin::NAME,
            'code' => $newCode,
            'isActive' => false,
            'attemptsLeft' => 0,
            Field::CREATED_AT => $now,
        ]);

        return true;
    }

    public function createSecret(): string
    {
        $impl = new TwoFactorAuth();

        try {
            return $impl->createSecret(self::BITS);
        } catch (TwoFactorAuthException $e) {
            throw new RuntimeException($e->getMessage());
        }
    }
}
