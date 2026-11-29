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

namespace tests\unit\Espo\Hooks\Common;

use Espo\Core\Currency\ConfigDataProvider;
use Espo\Core\Currency\Rates;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Metadata;
use Espo\Hooks\Common\CurrencyConverted;
use Espo\Hooks\Common\CurrencyDefault;
use Espo\Hooks\Common\Formula;
use Espo\ORM\BaseEntity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Type\AttributeType;
use PHPUnit\Framework\TestCase;

class CurrencyConvertedTest extends TestCase
{
    private function createOpportunityEntity(array $values = [], bool $isNew = true): BaseEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'amount' => ['type' => AttributeType::FLOAT],
                'amountCurrency' => ['type' => AttributeType::VARCHAR],
                'amountConverted' => ['type' => AttributeType::FLOAT],
            ],
            'relations' => [],
        ];

        $entityManager = $this->createMock(EntityManager::class);
        $entity = new BaseEntity('Opportunity', $defs, $entityManager);
        $entity->set($values);

        if (!$isNew) {
            $entity->setAsNotNew();
            $entity->updateFetchedValues();
        }

        return $entity;
    }

    private function createHook(
        string $baseCurrency,
        string $defaultCurrency,
        array $ratesAssoc,
        ?int $decimalPlaces = 2,
        ?array $currencyList = null,
    ): CurrencyConverted {
        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('getBaseCurrency')->willReturn($baseCurrency);
        $configDataProvider->method('getDefaultCurrency')->willReturn($defaultCurrency);
        $configDataProvider->method('getCurrencyRates')->willReturn(
            Rates::fromAssoc($ratesAssoc, $baseCurrency)
        );
        $configDataProvider->method('getDecimalPlaces')->willReturn($decimalPlaces);
        $configDataProvider->method('getCurrencyList')->willReturn(
            $currencyList ?? array_values(array_unique(array_merge([$baseCurrency, $defaultCurrency], array_keys($ratesAssoc))))
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['entityDefs', 'Opportunity', 'fields'], [])
            ->willReturn([
                'amount' => ['type' => FieldType::CURRENCY],
                'amountConverted' => ['type' => FieldType::CURRENCY_CONVERTED],
            ]);

        return new CurrencyConverted($configDataProvider, $metadata);
    }

    public function testHookOrder(): void
    {
        $this->assertLessThan(CurrencyConverted::$order, CurrencyDefault::$order);
        $this->assertLessThan(Formula::$order, CurrencyConverted::$order);
    }

    public function testConvertWhenBaseDiffersFromDefault(): void
    {
        $hook = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 0.5, 'GBP' => 1.2],
        );

        $oppEur = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
        ]);
        $hook->beforeSave($oppEur, SaveOptions::fromAssoc([]));
        $this->assertSame(200.0, $oppEur->get('amountConverted'));

        $oppGbp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'GBP',
        ]);
        $hook->beforeSave($oppGbp, SaveOptions::fromAssoc([]));
        $this->assertSame(240.0, $oppGbp->get('amountConverted'));

        $oppUsd = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'USD',
        ]);
        $hook->beforeSave($oppUsd, SaveOptions::fromAssoc([]));
        $this->assertSame(100.0, $oppUsd->get('amountConverted'));
    }

    public function testZeroAndNegativeDefaultRateAndUnlistedCurrencyGuards(): void
    {
        // Zero default rate must NOT fabricate a 1:1 rate; sets converted to null.
        $hookZero = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 0.0, 'GBP' => 1.2],
        );

        $oppZero = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'GBP',
        ]);

        $hookZero->beforeSave($oppZero, SaveOptions::fromAssoc([]));

        $this->assertNull($oppZero->get('amountConverted'));

        // Negative default rate must NOT invert sign; sets converted to null.
        $hookNeg = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => -0.5, 'GBP' => 1.2],
        );

        $oppNeg = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'GBP',
        ]);

        $hookNeg->beforeSave($oppNeg, SaveOptions::fromAssoc([]));

        $this->assertNull($oppNeg->get('amountConverted'));

        // Unlisted / deactivated currency must return 0.0 matching SQL CURRENCY_RATE.
        $hookUnlisted = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 0.5],
            currencyList: ['USD', 'EUR'],
        );

        $oppUnlisted = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'GBP',
        ]);

        $hookUnlisted->beforeSave($oppUnlisted, SaveOptions::fromAssoc([]));

        $this->assertSame(0.0, $oppUnlisted->get('amountConverted'));

        // Corrupted 0.0 non-default currency rate must yield null (not silently zero out amountConverted).
        $hookZeroCurr = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 0.5, 'GBP' => 0.0],
        );

        $oppZeroCurr = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'GBP',
        ]);

        $hookZeroCurr->beforeSave($oppZeroCurr, SaveOptions::fromAssoc([]));

        $this->assertNull($oppZeroCurr->get('amountConverted'));
    }

    public function testRespectsConfiguredDecimalPlaces(): void
    {
        // 100 / 3.0 * 1.0 = 33.333333...
        $hook4 = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 3.0],
            decimalPlaces: 4,
        );
        $opp4 = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
        ]);
        $hook4->beforeSave($opp4, SaveOptions::fromAssoc([]));
        $this->assertSame(33.3333, $opp4->get('amountConverted'));

        $hook0 = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 3.0],
            decimalPlaces: 0,
        );
        $opp0 = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
        ]);
        $hook0->beforeSave($opp0, SaveOptions::fromAssoc([]));
        $this->assertSame(33.0, $opp0->get('amountConverted'));

        $hookNull = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 3.0],
            decimalPlaces: null,
        );
        $oppNull = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
        ]);
        $hookNull->beforeSave($oppNull, SaveOptions::fromAssoc([]));
        $this->assertSame(33.33, $oppNull->get('amountConverted'));
    }

    public function testNullAmountClearsConverted(): void
    {
        $hook = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 0.5],
        );

        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
            'amountConverted' => 200.0,
        ], isNew: false);

        $opp->set('amount', null);
        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertNull($opp->get('amountConverted'));
    }

    public function testZeroAmountConvertsToZero(): void
    {
        $hook = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 0.5],
        );

        $opp = $this->createOpportunityEntity([
            'amount' => 0.0,
            'amountCurrency' => 'EUR',
        ]);
        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame(0.0, $opp->get('amountConverted'));
    }

    public function testDecimalStringAmountConvertsCorrectly(): void
    {
        $hook = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 0.5],
        );

        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'amount' => ['type' => AttributeType::VARCHAR],
                'amountCurrency' => ['type' => AttributeType::VARCHAR],
                'amountConverted' => ['type' => AttributeType::FLOAT],
            ],
            'relations' => [],
        ];

        $entityManager = $this->createMock(EntityManager::class);
        $entity = new BaseEntity('Opportunity', $defs, $entityManager);
        $entity->set([
            'amount' => '100.2500',
            'amountCurrency' => 'EUR',
        ]);

        $hook->beforeSave($entity, SaveOptions::fromAssoc([]));

        $this->assertSame(200.5, $entity->get('amountConverted'));
    }

    public function testSecondBeforeSaveRecomputesWhenRevertedToFetchedAmount(): void
    {
        $hook = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 0.5],
        );

        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
            'amountConverted' => 200.0,
        ], isNew: false);

        // Caller modifies amount, pre-formula computes 500.0.
        $opp->set('amount', 250.0);
        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));
        $this->assertSame(500.0, $opp->get('amountConverted'));

        // Formula reverts amount back to 100.0; post-formula beforeSave must restore 200.0.
        $opp->set('amount', 100.0);
        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));
        $this->assertSame(200.0, $opp->get('amountConverted'));
    }

    public function testPartialExistingEntityWithoutAmountDoesNotCorruptConverted(): void
    {
        $hook = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 0.5],
        );

        $opp = $this->createOpportunityEntity([
            'amountCurrency' => 'USD',
        ], isNew: false);

        $opp->set('amountCurrency', 'EUR');
        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertFalse($opp->has('amountConverted'));
    }

    public function testPartialExistingEntityWithoutCurrencyDoesNotClearConverted(): void
    {
        $hook = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 0.5],
        );

        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
        ], isNew: false);

        $opp->set('amount', 200.0);
        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertFalse($opp->has('amountConverted'));
    }

    public function testExplicitEmptyCurrencyClearsStaleConverted(): void
    {
        $hook = $this->createHook(
            baseCurrency: 'EUR',
            defaultCurrency: 'USD',
            ratesAssoc: ['USD' => 0.5],
        );

        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
            'amountConverted' => 200.0,
        ], isNew: false);

        $opp->set('amountCurrency', null);
        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertNull($opp->get('amountConverted'));
    }
}
