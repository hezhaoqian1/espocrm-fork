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

use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Hooks\Common\CurrencyDefault;
use Espo\ORM\BaseEntity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Type\AttributeType;
use PHPUnit\Framework\TestCase;

class CurrencyDefaultTest extends TestCase
{
    private function createOpportunityEntity(array $values = [], bool $isNew = true): BaseEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'amount' => ['type' => AttributeType::FLOAT],
                'amountCurrency' => ['type' => AttributeType::VARCHAR],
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

    private function createHook(string $defaultCurrency = 'USD'): CurrencyDefault
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->with('defaultCurrency')->willReturn($defaultCurrency);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getFieldByTypeList')
            ->with('Opportunity', FieldType::CURRENCY)
            ->willReturn(['amount']);

        return new CurrencyDefault($config, $fieldUtil);
    }

    public function testNewEntityWithZeroAmountGetsDefaultCurrency(): void
    {
        $hook = $this->createHook('USD');
        $opp = $this->createOpportunityEntity(['amount' => 0.0]);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame('USD', $opp->get('amountCurrency'));
    }

    public function testNewEntityWithNullAmountDoesNotSetCurrency(): void
    {
        $hook = $this->createHook('USD');
        $opp = $this->createOpportunityEntity(['amount' => null]);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertNull($opp->get('amountCurrency'));
    }

    public function testNewEntityPreservesExplicitCurrency(): void
    {
        $hook = $this->createHook('USD');
        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
        ]);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame('EUR', $opp->get('amountCurrency'));
    }

    public function testExistingEntityClearingAmountDoesNotPopulateCurrency(): void
    {
        $hook = $this->createHook('USD');
        $opp = $this->createOpportunityEntity([
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
        ], isNew: false);

        $opp->set('amount', null);
        $opp->set('amountCurrency', null);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertNull($opp->get('amountCurrency'));
    }

    public function testExistingEntityWithoutFetchedCurrencyIsNotOverwritten(): void
    {
        $hook = $this->createHook('USD');
        $opp = $this->createOpportunityEntity(['amount' => 100.0], isNew: false);

        $opp->set('amount', 200.0);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertFalse($opp->has('amountCurrency'));
    }

    public function testExistingEntityWithNullCurrencyGetsDefaultWhenAmountSet(): void
    {
        $hook = $this->createHook('USD');
        $opp = $this->createOpportunityEntity([
            'amount' => null,
            'amountCurrency' => null,
        ], isNew: false);

        $opp->set('amount', 0.0);

        $hook->beforeSave($opp, SaveOptions::fromAssoc([]));

        $this->assertSame('USD', $opp->get('amountCurrency'));
    }
}
