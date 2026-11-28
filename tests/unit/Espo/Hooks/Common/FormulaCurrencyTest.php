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
use Espo\Core\Formula\Manager as FormulaManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Hooks\Common\CurrencyConverted;
use Espo\Hooks\Common\CurrencyDefault;
use Espo\Hooks\Common\Formula;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Type\AttributeType;
use PHPUnit\Framework\TestCase;

class FormulaCurrencyTest extends TestCase
{
    private function createOpportunityEntity(array $values = [], bool $isNew = true): BaseEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'description' => ['type' => AttributeType::TEXT],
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

    /**
     * @param string[] $scriptList
     */
    private function createFormulaHook(
        array $scriptList,
        ?string $customScript,
        FormulaManager $formulaManager,
    ): Formula {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnMap([
            [['entityDefs', 'Opportunity', 'fields'], [], [
                'amount' => ['type' => FieldType::CURRENCY],
                'amountConverted' => ['type' => FieldType::CURRENCY_CONVERTED],
            ]],
            [['formula', 'Opportunity', 'beforeSaveScriptList'], [], $scriptList],
            [['formula', 'Opportunity', 'beforeSaveCustomScript'], null, $customScript],
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->with('defaultCurrency')->willReturn('USD');

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getFieldByTypeList')
            ->with('Opportunity', FieldType::CURRENCY)
            ->willReturn(['amount']);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('getBaseCurrency')->willReturn('EUR');
        $configDataProvider->method('getDefaultCurrency')->willReturn('USD');
        $configDataProvider->method('getCurrencyRates')->willReturn(
            Rates::fromAssoc(['USD' => 0.5, 'GBP' => 1.2], 'EUR')
        );
        $configDataProvider->method('getDecimalPlaces')->willReturn(2);

        $currencyDefault = new CurrencyDefault($config, $fieldUtil);
        $currencyConverted = new CurrencyConverted($configDataProvider, $metadata);

        return new Formula($metadata, $formulaManager, $currencyDefault, $currencyConverted);
    }

    public function testPreFormulaHookMutationGetsDefaultAndConvertedWithoutFormulaScripts(): void
    {
        $formulaManager = $this->createMock(FormulaManager::class);
        $formulaManager->expects($this->never())->method('run');

        $hook = $this->createFormulaHook([], null, $formulaManager);

        // Simulates a default-order ($order = 9) BeforeSave hook setting amount without currency
        // AFTER CurrencyDefault ($order = 0) and CurrencyConverted ($order = 1) already ran.
        $opp = $this->createOpportunityEntity(['amount' => 500.0]);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame('USD', $opp->get('amountCurrency'));
        $this->assertSame(500.0, $opp->get('amountConverted'));
    }

    public function testPreFormulaHookMutationGetsDefaultAndConvertedWhenSkipFormulaIsTrue(): void
    {
        $formulaManager = $this->createMock(FormulaManager::class);
        $formulaManager->expects($this->never())->method('run');

        $hook = $this->createFormulaHook(['noop'], 'noop', $formulaManager);

        $opp = $this->createOpportunityEntity(['amount' => 500.0]);

        $hook->beforeSave($opp, SaveOptions::fromAssoc(['skipFormula' => true]));

        $this->assertSame('USD', $opp->get('amountCurrency'));
        $this->assertSame(500.0, $opp->get('amountConverted'));
    }

    public function testPreFormulaHookMutationIsVisibleInsideFormulaScript(): void
    {
        $observed = [];

        $formulaManager = $this->createMock(FormulaManager::class);
        $formulaManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(function (string $script, Entity $entity) use (&$observed): void {
                $observed['currency'] = $entity->get('amountCurrency');
                $observed['converted'] = $entity->get('amountConverted');
                $entity->set('description', $observed['currency'] . ':' . $observed['converted']);
            });

        $hook = $this->createFormulaHook([], 'readConverted', $formulaManager);

        // Simulates a default-order ($order = 9) BeforeSave hook mutating amount to 500 EUR
        // AFTER CurrencyConverted ($order = 1) computed 200.0 for initial 100 EUR.
        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
            'amountConverted' => 200.0,
        ], isNew: false);
        $opp->set('amount', 500.0);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame('EUR', $observed['currency']);
        $this->assertSame(1000.0, $observed['converted']);
        $this->assertSame('EUR:1000', $opp->get('description'));
    }

    public function testMultiScriptFormulaChainingRefreshesBetweenScripts(): void
    {
        $formulaManager = $this->createMock(FormulaManager::class);
        $formulaManager->expects($this->exactly(2))
            ->method('run')
            ->willReturnCallback(function (string $script, Entity $entity): void {
                if ($script === 'script1') {
                    $entity->set('amount', 200.0);
                    $entity->set('amountCurrency', 'EUR');

                    return;
                }

                $entity->set('description', $entity->get('amountCurrency') . ':' . $entity->get('amountConverted'));
            });

        $hook = $this->createFormulaHook(['script1'], 'script2', $formulaManager);

        $opp = $this->createOpportunityEntity();

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame('EUR', $opp->get('amountCurrency'));
        $this->assertSame(400.0, $opp->get('amountConverted'));
        $this->assertSame('EUR:400', $opp->get('description'));
    }
}
