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

namespace tests\unit\Espo\Modules\Crm\Hooks\Opportunity;

use Espo\Core\Currency\ConfigDataProvider;
use Espo\Hooks\Common\CurrencyConverted;
use Espo\Hooks\Common\Formula;
use Espo\Modules\Crm\Hooks\Opportunity\AmountWeightedConverted;
use Espo\Modules\Crm\Hooks\Opportunity\Probability;
use Espo\ORM\BaseEntity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Type\AttributeType;
use PHPUnit\Framework\TestCase;

class AmountWeightedConvertedTest extends TestCase
{
    public function testHookOrderIsBetweenProbabilityAndFormula(): void
    {
        $this->assertGreaterThan(CurrencyConverted::$order, AmountWeightedConverted::$order);
        $this->assertGreaterThan(Probability::$order, AmountWeightedConverted::$order);
        $this->assertLessThan(Formula::$order, AmountWeightedConverted::$order);
    }

    private function createOpportunityEntity(array $values = [], bool $isNew = true): BaseEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'amount' => ['type' => AttributeType::FLOAT],
                'amountCurrency' => ['type' => AttributeType::VARCHAR],
                'amountConverted' => ['type' => AttributeType::FLOAT],
                'amountWeightedConverted' => ['type' => AttributeType::FLOAT],
                'probability' => ['type' => AttributeType::INT],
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

    private function createHook(?int $decimalPlaces = 2): AmountWeightedConverted
    {
        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('getDecimalPlaces')->willReturn($decimalPlaces);

        return new AmountWeightedConverted($configDataProvider);
    }

    public function testRecalculatesWhenOnlyAmountCurrencyChanges(): void
    {
        $hook = $this->createHook();

        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'USD',
            'amountConverted' => 100.0,
            'amountWeightedConverted' => 50.0,
            'probability' => 50,
        ], isNew: false);

        // Simulate CurrencyConverted updating amountConverted after amountCurrency switched to EUR.
        $opp->set('amountCurrency', 'EUR');
        $opp->set('amountConverted', 200.0);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame(100.0, $opp->get('amountWeightedConverted'));
    }

    public function testRecalculatesWhenOnlyAmountConvertedChanges(): void
    {
        $hook = $this->createHook();

        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
            'amountConverted' => 200.0,
            'amountWeightedConverted' => 100.0,
            'probability' => 50,
        ], isNew: false);

        $opp->set('amountConverted', 300.0);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame(150.0, $opp->get('amountWeightedConverted'));
    }

    public function testSkipsWhenUnrelatedFieldChanges(): void
    {
        $hook = $this->createHook();

        $opp = $this->createOpportunityEntity([
            'name' => 'Old',
            'amount' => 100.0,
            'amountCurrency' => 'USD',
            'amountConverted' => 100.0,
            'amountWeightedConverted' => 50.0,
            'probability' => 50,
        ], isNew: false);

        $opp->set('name', 'New');

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame(50.0, $opp->get('amountWeightedConverted'));
    }

    public function testNullAmountConvertedSetsWeightedToNull(): void
    {
        $hook = $this->createHook();

        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'USD',
            'amountConverted' => 100.0,
            'amountWeightedConverted' => 50.0,
            'probability' => 50,
        ], isNew: false);

        $opp->set('amount', null);
        $opp->set('amountConverted', null);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertNull($opp->get('amountWeightedConverted'));
    }

    public function testNullProbabilitySetsWeightedToNull(): void
    {
        $hook = $this->createHook();

        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'USD',
            'amountConverted' => 100.0,
            'amountWeightedConverted' => 50.0,
            'probability' => 50,
        ], isNew: false);

        $opp->set('probability', null);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertNull($opp->get('amountWeightedConverted'));
    }

    public function testZeroAmountConvertedCalculatesZero(): void
    {
        $hook = $this->createHook();

        $opp = $this->createOpportunityEntity([
            'amount' => 0.0,
            'amountCurrency' => 'USD',
            'amountConverted' => 0.0,
            'probability' => 50,
        ]);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame(0.0, $opp->get('amountWeightedConverted'));
    }

    public function testRespectsConfiguredDecimalPlaces(): void
    {
        // 100 * 33.3333 / 100 -> test 33.3333 * 50 / 100 = 16.66665 -> round(..., 4) = 16.6667
        $hook4 = $this->createHook(decimalPlaces: 4);

        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
            'amountConverted' => 33.3333,
            'probability' => 50,
        ]);

        $hook4->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame(16.6667, $opp->get('amountWeightedConverted'));
    }

    public function testPartialExistingEntityWithoutAmountConvertedDoesNotCorruptWeighted(): void
    {
        $hook = $this->createHook();

        $opp = $this->createOpportunityEntity([
            'probability' => 50,
        ], isNew: false);

        $opp->set('probability', 80);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertFalse($opp->has('amountWeightedConverted'));
    }

    public function testPartialExistingEntityWithoutProbabilityDoesNotCorruptWeighted(): void
    {
        $hook = $this->createHook();

        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
            'amountConverted' => 200.0,
        ], isNew: false);

        $opp->set('amount', 250.0);
        $opp->set('amountConverted', 500.0);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertFalse($opp->has('amountWeightedConverted'));
    }

    public function testRecalculatesWhenFormulaRevertsAmountBackToFetchedValue(): void
    {
        $hook = $this->createHook();

        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'USD',
            'amountConverted' => 100.0,
            'amountWeightedConverted' => 50.0,
            'probability' => 50,
        ], isNew: false);

        // Initial beforeSave pass with amount=200 sets amountConverted=200, amountWeightedConverted=100.
        $opp->set('amount', 200.0);
        $opp->set('amountConverted', 200.0);
        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));
        $this->assertSame(100.0, $opp->get('amountWeightedConverted'));

        // Formula reverts amount back to fetched 100.0, and CurrencyConverted restores amountConverted=100.0.
        // Now amount, amountCurrency, amountConverted, and probability all match fetched values,
        // while only amountWeightedConverted is dirty (100.0 != 50.0).
        $opp->set('amount', 100.0);
        $opp->set('amountConverted', 100.0);
        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame(50.0, $opp->get('amountWeightedConverted'));
    }
}
