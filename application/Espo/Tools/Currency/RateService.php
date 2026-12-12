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

namespace Espo\Tools\Currency;

use Espo\Core\Acl\Table;
use Espo\Core\Currency\ConfigDataProvider;
use Espo\Core\Currency\Rates;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Acl;
use Espo\Core\Utils\Currency\DatabasePopulator;
use Espo\Core\Utils\DateTime;
use Espo\ORM\EntityManager;
use RuntimeException;

class RateService
{
    private const string SCOPE = 'Currency';
    private const float MIN_RATE = 0.0001;
    private const float MAX_RATE_EXCLUSIVE = 1e12;
    private const int RATE_SCALE = 8;
    private const int MAX_INTEGER_DIGITS = 12;

    public function __construct(
        private Acl $acl,
        private DatabasePopulator $databasePopulator,
        private ConfigDataProvider $configDataProvider,
        private SyncManager $syncManager,
        private RateEntryProvider $rateEntryProvider,
        private DateTime $dateTime,
        private EntityManager $entityManager,
    ) {}

    /**
     * @throws Forbidden
     */
    public function get(): Rates
    {
        $this->checkReadAccess();

        $rates = Rates::create($this->configDataProvider->getBaseCurrency());

        foreach ($this->configDataProvider->getCurrencyList() as $code) {
            $rates = $rates->withRate($code, $this->configDataProvider->getCurrencyRate($code));
        }

        return $rates;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function set(Rates $rates): void
    {
        $this->checkEditAccess();

        $codeList = $this->configDataProvider->getCurrencyList();
        $base = $this->configDataProvider->getBaseCurrency();

        /** @var array<string, numeric-string> $toWrite */
        $toWrite = [];

        foreach ($rates->toAssoc() as $code => $value) {
            if (!in_array($code, $codeList, true) || $code === $base) {
                continue;
            }

            if (!is_finite($value) || $value < self::MIN_RATE || $value >= self::MAX_RATE_EXCLUSIVE) {
                throw new BadRequest("Bad value.");
            }

            $formatted = self::formatRate($value);
            $intPart = explode('.', $formatted, 2)[0];

            if (strlen($intPart) > self::MAX_INTEGER_DIGITS) {
                throw new BadRequest("Bad value.");
            }

            $toWrite[$code] = $formatted;
        }

        if ($toWrite !== []) {
            $this->entityManager
                ->getTransactionManager()
                ->run(function () use ($toWrite): void {
                    foreach ($toWrite as $code => $formattedValue) {
                        $this->writeOne($code, $formattedValue);
                    }
                });
        }

        $this->syncManager->refreshCache();
        $this->databasePopulator->process();
    }

    /**
     * @return numeric-string
     */
    private static function formatRate(float $value): string
    {
        $formatted = number_format($value, self::RATE_SCALE, '.', '');
        $formatted = rtrim($formatted, '0');
        $formatted = rtrim($formatted, '.');

        if (!is_numeric($formatted)) {
            throw new RuntimeException("Failed to format currency rate.");
        }

        return $formatted;
    }

    /**
     * @param numeric-string $formattedValue
     */
    private function writeOne(string $code, string $formattedValue): void
    {
        $date = $this->dateTime->getToday();

        try {
            $rateEntry = $this->rateEntryProvider->getRateEntryOnDate($code, $date) ??
                $this->rateEntryProvider->prepareNew($code, $date);
        } catch (Exceptions\NotEnabled $e) {
            throw new RuntimeException($e->getMessage(), previous: $e);
        }

        $rateEntry->setRate($formattedValue);

        $this->entityManager->saveEntity($rateEntry);
    }

    /**
     * @throws Forbidden
     */
    private function checkReadAccess(): void
    {
        if (!$this->acl->check(self::SCOPE)) {
            throw new Forbidden();
        }

        if ($this->acl->getLevel(self::SCOPE, Table::ACTION_READ) !== Table::LEVEL_YES) {
            throw new Forbidden();
        }
    }

    /**
     * @throws Forbidden
     */
    private function checkEditAccess(): void
    {
        if (!$this->acl->check(self::SCOPE)) {
            throw new Forbidden();
        }

        if ($this->acl->getLevel(self::SCOPE, Table::ACTION_EDIT) !== Table::LEVEL_YES) {
            throw new Forbidden();
        }
    }
}
