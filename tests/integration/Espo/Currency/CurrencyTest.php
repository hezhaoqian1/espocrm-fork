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

namespace tests\integration\Espo\Currency;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Field\Date;
use Espo\Core\Formula\Manager as FormulaManager;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Hooks\Common\CurrencyConverted;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Tools\Currency\RateEntryProvider;
use Espo\Tools\Currency\RateService;
use Espo\Core\Currency\Rates;
use Espo\Core\Field\Currency;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Tools\Currency\SyncManager;
use integration\Core\NoTransaction;
use tests\integration\Core\BaseTestCase;

class CurrencyTest extends BaseTestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSetCurrencyRates(): void
    {
        $factory = $this->getInjectableFactory();

        $configWriter = $factory->create(ConfigWriter::class);

        $configWriter->set('currencyList', ['USD', 'EUR']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'USD');
        $configWriter->set('currencyRates', [
            'EUR' => 1.2,
        ]);

        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $service = $factory->create(RateService::class);

        $rates = Rates::fromAssoc(['EUR' => 1.3], '___');

        $service->set($rates);

        $newRates = $service->get();

        $this->assertEquals(1.3, $newRates->getRate('EUR'));
    }

    /**
     * @throws Error
     */
    #[NoTransaction]
    public function testDecimal1(): void
    {
        $this->getMetadata()->set('entityDefs', 'Lead', [
            'fields' => [
                'testCurrency' => [
                    'type' => 'currency',
                    'decimal' => true,
                ]
            ]
        ]);

        $this->getMetadata()->save();
        $this->getDataManager()->rebuild();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $value = Currency::create('10.1', 'USD')
            ->add(Currency::create('0.1', 'USD'));

        $lead = $em->getRDBRepositoryByClass(Lead::class)->getNew();

        $lead->setValueObject('testCurrency', $value);

        $value = $lead->getValueObject('testCurrency');
        $this->assertInstanceOf(Currency::class, $value);

        $this->assertEquals('10.2000', $value->getAmountAsString());

        $this->getEntityManager()->saveEntity($lead);

        /** @var Lead $lead */
        $lead = $this->getEntityManager()->getEntityById(Lead::ENTITY_TYPE, $lead->getId());

        $value = $lead->getValueObject('testCurrency');

        $this->assertInstanceOf(Currency::class, $value);
        $this->assertEquals('10.2000', $value->getAmountAsString());
        $this->assertEquals(0, $value->compare(Currency::create('10.2', 'USD')));

        //

        $lead = $em->getRDBRepositoryByClass(Lead::class)->getNew();

        $value = Currency::create('10', 'USD');

        $lead->setValueObject('testCurrency', $value);

        $value = $lead->getValueObject('testCurrency');
        $this->assertInstanceOf(Currency::class, $value);

        $this->assertEquals('10.0000', $value->getAmountAsString());

        //

        $lead = $em->getRDBRepositoryByClass(Lead::class)->getNew();

        $lead->setValueObject('testCurrency', null);

        $value = $lead->getValueObject('testCurrency');

        $this->assertEquals(null, $value);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testFormulaConvert(): void
    {
        $formulaManager = $this->getContainer()->getByClass(FormulaManager::class);
        $em = $this->getEntityManager();

        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyList', ['USD', 'EUR']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'USD');
        $configWriter->save();

        $syncManager = $this->getInjectableFactory()->create(SyncManager::class);

        $syncManager->sync();

        $rate = $this->getInjectableFactory()->create(RateEntryProvider::class)
            ->prepareNew('EUR', Date::createToday()->addDays(-2));

        $rate->setRate('2.0');

        $em->saveEntity($rate);

        $syncManager->refreshCache();

        $script = "ext\\currency\\convert('0.5', 'EUR')";
        $value = $formulaManager->run($script);
        $this->assertEquals(1.0, (float) $value);

        $script = "ext\\currency\\convert('0.5', 'EUR', 'USD')";
        $value = $formulaManager->run($script);
        $this->assertEquals(1.0, (float) $value);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDefaultCurrencyJoinMode(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', false);
        $configWriter->set('currencyList', ['USD', 'EUR']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc([
            'USD' => 0.5,
        ], 'EUR'));

        // Full rebuild caused a problem with the test transaction in PG.
        $this->getDataManager()->rebuildMetadata();

        $this->reCreateApplication(reuse: true);

        $em = $this->getEntityManager();

        $opp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $opp->setAmount(Currency::create('10.0', 'USD'));
        $em->saveEntity($opp);
        $em->refreshEntity($opp);

        $this->assertEquals(10, $opp->get('amountConverted'));

        //

        $opp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $opp->setAmount(Currency::create('10.0', 'EUR'));
        $em->saveEntity($opp);
        $em->refreshEntity($opp);

        $this->assertEquals(20, $opp->get('amountConverted'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDefaultCurrencyNoJoinMode(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', true);
        $configWriter->set('currencyList', ['USD', 'EUR']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc([
            'USD' => 0.5,
        ], 'EUR'));

        // Full rebuild caused a problem with the test transaction in PG.
        $this->getDataManager()->rebuildMetadata();

        $this->reCreateApplication(reuse: true);

        $em = $this->getEntityManager();

        $opp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $opp->setAmount(Currency::create('10.0', 'USD'));
        $em->saveEntity($opp);
        $em->refreshEntity($opp);

        $this->assertEquals(10, $opp->get('amountConverted'));

        //

        $opp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $opp->setAmount(Currency::create('10.0', 'EUR'));
        $em->saveEntity($opp);
        $em->refreshEntity($opp);

        $this->assertEquals(20, $opp->get('amountConverted'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCurrencyConvertedHookWithBaseDifferentFromDefaultAndFormula(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', true);
        $configWriter->set('currencyList', ['USD', 'EUR', 'GBP']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc([
            'USD' => 0.5,
            'GBP' => 1.2,
        ], 'EUR'));

        $this->getMetadata()->set('formula', Opportunity::ENTITY_TYPE, [
            'beforeSaveCustomScript' =>
                "description = string\\concatenate(amountCurrency, ':', amountConverted * 0.1);",
        ]);
        $this->getMetadata()->save();

        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication(reuse: true);

        $em = $this->getEntityManager();

        // 100 EUR -> 100 / 0.5 * 1.0 = 200.0 USD; weighted (50%) = 100.0; commission (10%) = 20.
        $oppEur = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $oppEur->set('name', 'EUR Deal');
        $oppEur->setAmount(Currency::create('100.0', 'EUR'));
        $oppEur->setProbability(50);
        $em->saveEntity($oppEur);

        // Must be accurate immediately in memory without refreshEntity().
        $this->assertEquals(200.0, $oppEur->get('amountConverted'));
        $this->assertEquals(100.0, $oppEur->get('amountWeightedConverted'));

        /** @var Opportunity $reloadedEur */
        $reloadedEur = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppEur->getId());
        $this->assertEquals('EUR:20', $reloadedEur->getDescription());
        $this->assertEquals(200.0, $reloadedEur->get('amountConverted'));
        $this->assertEquals(100.0, $reloadedEur->get('amountWeightedConverted'));

        // 100 GBP -> 100 / 0.5 * 1.2 = 240.0 USD; weighted (50%) = 120.0; commission (10%) = 24.
        $oppGbp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $oppGbp->set('name', 'GBP Deal');
        $oppGbp->setAmount(Currency::create('100.0', 'GBP'));
        $oppGbp->setProbability(50);
        $em->saveEntity($oppGbp);

        $this->assertEquals(240.0, $oppGbp->get('amountConverted'));
        $this->assertEquals(120.0, $oppGbp->get('amountWeightedConverted'));

        /** @var Opportunity $reloadedGbp */
        $reloadedGbp = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppGbp->getId());
        $this->assertEquals('GBP:24', $reloadedGbp->getDescription());
        $this->assertEquals(240.0, $reloadedGbp->get('amountConverted'));
        $this->assertEquals(120.0, $reloadedGbp->get('amountWeightedConverted'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCurrencyDefaultRunsBeforeConvertedAndFormula(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', true);
        $configWriter->set('currencyList', ['USD', 'EUR']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc([
            'USD' => 0.5,
        ], 'EUR'));

        $this->getMetadata()->set('formula', Opportunity::ENTITY_TYPE, [
            'beforeSaveCustomScript' =>
                "description = string\\concatenate(amountCurrency, ':', amountConverted);",
        ]);
        $this->getMetadata()->save();

        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication(reuse: true);

        $em = $this->getEntityManager();

        // Positive amount without explicit amountCurrency.
        $opp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $opp->set('name', 'No Currency Deal');
        $opp->set('amount', 100.0);
        $opp->setProbability(50);
        $em->saveEntity($opp);

        $this->assertEquals('USD', $opp->get('amountCurrency'));
        $this->assertEquals(100.0, $opp->get('amountConverted'));
        $this->assertEquals(50.0, $opp->get('amountWeightedConverted'));

        /** @var Opportunity $reloaded */
        $reloaded = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        $this->assertEquals('USD', $reloaded->get('amountCurrency'));
        $this->assertEquals('USD:100', $reloaded->getDescription());

        // Zero amount without explicit amountCurrency (must not treat 0 as falsy/null).
        $oppZero = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $oppZero->set('name', 'Zero Amount Deal');
        $oppZero->set('amount', 0.0);
        $oppZero->setProbability(50);
        $em->saveEntity($oppZero);

        $this->assertEquals('USD', $oppZero->get('amountCurrency'));
        $this->assertSame(0.0, $oppZero->get('amountConverted'));
        $this->assertSame(0.0, $oppZero->get('amountWeightedConverted'));

        /** @var Opportunity $reloadedZero */
        $reloadedZero = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppZero->getId());
        $this->assertEquals('USD', $reloadedZero->get('amountCurrency'));
        $this->assertEquals('USD:0', $reloadedZero->getDescription());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testFormulaMutatingCurrencyUpdatesDefaultConvertedAndWeighted(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', true);
        $configWriter->set('currencyList', ['USD', 'EUR', 'GBP']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc([
            'USD' => 0.5,
            'GBP' => 1.2,
        ], 'EUR'));

        $script = <<<'FORMULA'
ifThen(name == 'setAmountOnly', amount = 200);
ifThen(name == 'changeAmountAndCurrency', amount = 150; amountCurrency = 'EUR');
ifThen(name == 'revertAmount', amount = 100);
FORMULA;

        $this->getMetadata()->set('formula', Opportunity::ENTITY_TYPE, [
            'beforeSaveCustomScript' => $script,
        ]);
        $this->getMetadata()->save();

        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication(reuse: true);

        $em = $this->getEntityManager();

        // Case 1: Formula sets amount = 200 without amountCurrency -> default currency + converted + weighted.
        $oppSetOnly = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $oppSetOnly->set('name', 'setAmountOnly');
        $oppSetOnly->setProbability(50);
        $em->saveEntity($oppSetOnly);

        $this->assertEquals('USD', $oppSetOnly->get('amountCurrency'));
        $this->assertEquals(200.0, $oppSetOnly->get('amountConverted'));
        $this->assertEquals(100.0, $oppSetOnly->get('amountWeightedConverted'));

        /** @var Opportunity $reloadedSetOnly */
        $reloadedSetOnly = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppSetOnly->getId());
        $this->assertEquals('USD', $reloadedSetOnly->get('amountCurrency'));
        $this->assertEquals(200.0, $reloadedSetOnly->get('amountConverted'));

        // Case 2: Formula modifies both amount (100 -> 150) and amountCurrency ('USD' -> 'EUR').
        $oppChanged = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $oppChanged->set('name', 'changeAmountAndCurrency');
        $oppChanged->setAmount(Currency::create('100.0', 'USD'));
        $oppChanged->setProbability(50);
        $em->saveEntity($oppChanged);

        $this->assertEquals(150.0, $oppChanged->get('amount'));
        $this->assertEquals('EUR', $oppChanged->get('amountCurrency'));
        $this->assertEquals(300.0, $oppChanged->get('amountConverted'));
        $this->assertEquals(150.0, $oppChanged->get('amountWeightedConverted'));

        /** @var Opportunity $reloadedChanged */
        $reloadedChanged = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppChanged->getId());
        $this->assertEquals(300.0, $reloadedChanged->get('amountConverted'));

        // Case 3: Caller updates amount (100 -> 250), Formula reverts amount back to 100.
        $oppRevert = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $oppRevert->set('name', 'initial');
        $oppRevert->setAmount(Currency::create('100.0', 'EUR'));
        $oppRevert->setProbability(50);
        $em->saveEntity($oppRevert);

        /** @var Opportunity $fetchedRevert */
        $fetchedRevert = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppRevert->getId());
        $fetchedRevert->set('name', 'revertAmount');
        $fetchedRevert->set('amount', 250.0);
        $em->saveEntity($fetchedRevert);

        $this->assertEquals(100.0, $fetchedRevert->get('amount'));
        $this->assertEquals(200.0, $fetchedRevert->get('amountConverted'));
        $this->assertEquals(100.0, $fetchedRevert->get('amountWeightedConverted'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testUpdatingOnlyAmountCurrencyRecalculatesConvertedAndWeighted(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', true);
        $configWriter->set('currencyList', ['USD', 'EUR']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc([
            'USD' => 0.5,
        ], 'EUR'));

        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication(reuse: true);

        $em = $this->getEntityManager();

        $opp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $opp->set('name', 'Currency Switch Deal');
        $opp->setAmount(Currency::create('100.0', 'USD'));
        $opp->setProbability(50);
        $em->saveEntity($opp);

        $this->assertEquals(100.0, $opp->get('amountConverted'));
        $this->assertEquals(50.0, $opp->get('amountWeightedConverted'));

        /** @var Opportunity $fetched */
        $fetched = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());

        // Update ONLY amountCurrency (amount and probability unchanged).
        $fetched->set('amountCurrency', 'EUR');
        $em->saveEntity($fetched);

        // Must recalculate immediately in memory without refreshEntity().
        $this->assertEquals(200.0, $fetched->get('amountConverted'));
        $this->assertEquals(100.0, $fetched->get('amountWeightedConverted'));

        // Clearing amount to null must clear both amountConverted and amountWeightedConverted to null.
        /** @var Opportunity $fetchedForClear */
        $fetchedForClear = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        $fetchedForClear->set('amount', null);
        $em->saveEntity($fetchedForClear);

        $this->assertNull($fetchedForClear->get('amountConverted'));
        $this->assertNull($fetchedForClear->get('amountWeightedConverted'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testJoinModeWithBaseDifferentFromDefaultDecimalPlacesAndMultiScriptFormula(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', false);
        $configWriter->set('currencyList', ['USD', 'EUR', 'GBP']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->set('currencyDecimalPlaces', 4);
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc([
            'USD' => 3.0,
            'GBP' => 1.2,
        ], 'EUR'));

        $this->getMetadata()->set('formula', Opportunity::ENTITY_TYPE, [
            'beforeSaveScriptList' => [
                "ifThen(name == 'chainEur', amount = 100; amountCurrency = 'EUR');",
            ],
            'beforeSaveCustomScript' =>
                "description = string\\concatenate(amountCurrency, ':', amountConverted);",
        ]);
        $this->getMetadata()->save();

        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication(reuse: true);

        $em = $this->getEntityManager();

        // Script 1 sets 100 EUR -> 100 / 3.0 = 33.3333 USD; stage 'Proposal' sets probability = 50 -> 16.6667.
        $oppEur = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $oppEur->set('name', 'chainEur');
        $oppEur->set('stage', 'Proposal');
        $em->saveEntity($oppEur);

        $this->assertSame(50, $oppEur->getProbability());
        $this->assertSame(33.3333, $oppEur->get('amountConverted'));
        $this->assertSame(16.6667, $oppEur->get('amountWeightedConverted'));

        /** @var Opportunity $reloadedEur */
        $reloadedEur = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppEur->getId());
        $this->assertEquals('EUR:33.3333', $reloadedEur->getDescription());
        $this->assertEquals(33.3333, round((float) $reloadedEur->get('amountConverted'), 4));
        $this->assertEquals(16.6667, round((float) $reloadedEur->get('amountWeightedConverted'), 4));

        // 100 GBP -> 100 / 3.0 * 1.2 = 40.0 USD; weighted (50%) = 20.0.
        $oppGbp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $oppGbp->set('name', 'Join Mode GBP');
        $oppGbp->setAmount(Currency::create('100.0', 'GBP'));
        $oppGbp->set('stage', 'Proposal');
        $em->saveEntity($oppGbp);

        $this->assertEquals(40.0, $oppGbp->get('amountConverted'));
        $this->assertEquals(20.0, $oppGbp->get('amountWeightedConverted'));

        /** @var Opportunity $reloadedGbp */
        $reloadedGbp = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppGbp->getId());
        $this->assertEquals('GBP:40', $reloadedGbp->getDescription());
        $this->assertEquals(40.0, $reloadedGbp->get('amountConverted'));
        $this->assertEquals(20.0, $reloadedGbp->get('amountWeightedConverted'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPartialEntitySaveDoesNotCorruptConvertedOrWeighted(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', true);
        $configWriter->set('currencyList', ['USD', 'EUR']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc([
            'USD' => 0.5,
        ], 'EUR'));

        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication(reuse: true);

        $em = $this->getEntityManager();

        $opp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $opp->set('name', 'Partial Update Deal');
        $opp->setAmount(Currency::create('100.0', 'USD'));
        $opp->setProbability(50);
        $em->saveEntity($opp);

        // Partial fetch with only probability: lazy-loaded entity computes accurate amountWeightedConverted = 80.0.
        /** @var Opportunity $partialProb */
        $partialProb = $em->getRDBRepositoryByClass(Opportunity::class)
            ->select(['id', 'probability'])
            ->where(['id' => $opp->getId()])
            ->findOne();

        $partialProb->set('probability', 80);
        $em->saveEntity($partialProb);

        $this->assertEquals(80.0, $partialProb->get('amountWeightedConverted'));

        /** @var Opportunity $reloadedAfterProb */
        $reloadedAfterProb = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        $this->assertEquals(100.0, $reloadedAfterProb->get('amountConverted'));
        $this->assertEquals(80.0, $reloadedAfterProb->get('amountWeightedConverted'));

        // Partial fetch with cleared amount/amountConverted (simulating field-level ACL):
        // updating probability must not inject amountWeightedConverted = null.
        /** @var Opportunity $clearedProb */
        $clearedProb = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        $clearedProb->clear('amount');
        $clearedProb->clear('amountConverted');
        $clearedProb->clear('amountWeightedConverted');
        $clearedProb->set('probability', 60);
        $em->saveEntity($clearedProb);

        $this->assertFalse($clearedProb->has('amountWeightedConverted'));

        // Partial fetch with cleared amount (simulating field-level ACL):
        // updating amountCurrency must not inject amountConverted = null or amountWeightedConverted = null.
        /** @var Opportunity $clearedCurr */
        $clearedCurr = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        $clearedCurr->clear('amount');
        $clearedCurr->clear('amountConverted');
        $clearedCurr->clear('amountWeightedConverted');
        $clearedCurr->set('amountCurrency', 'EUR');
        $em->saveEntity($clearedCurr);

        $this->assertFalse($clearedCurr->has('amountConverted'));
        $this->assertFalse($clearedCurr->has('amountWeightedConverted'));

        /** @var Opportunity $reloadedAfterCurr */
        $reloadedAfterCurr = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        $this->assertEquals(200.0, $reloadedAfterCurr->get('amountConverted'));
        $this->assertEquals(120.0, $reloadedAfterCurr->get('amountWeightedConverted'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRecordServiceCreateAndCurrencyOnlyUpdate(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', true);
        $configWriter->set('currencyList', ['USD', 'EUR']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc([
            'USD' => 0.5,
        ], 'EUR'));

        $this->getMetadata()->set('formula', Opportunity::ENTITY_TYPE, [
            'beforeSaveCustomScript' =>
                "description = string\\concatenate(amountCurrency, ':', amountConverted);",
        ]);
        $this->getMetadata()->save();

        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication(reuse: true);

        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Opportunity::class);

        $created = $service->create((object) [
            'name' => 'API Deal',
            'amount' => 100.0,
            'stage' => 'Proposal',
            'closeDate' => '2026-12-31',
        ], CreateParams::create())->getEntity();

        $this->assertEquals('USD', $created->get('amountCurrency'));
        $this->assertEquals(100.0, $created->get('amountConverted'));
        $this->assertEquals(50.0, $created->get('amountWeightedConverted'));
        $this->assertEquals('USD:100', $created->getDescription());

        $updated = $service->update($created->getId(), (object) [
            'amountCurrency' => 'EUR',
        ], UpdateParams::create())->getEntity();

        $this->assertEquals('EUR', $updated->get('amountCurrency'));
        $this->assertEquals(200.0, $updated->get('amountConverted'));
        $this->assertEquals(100.0, $updated->get('amountWeightedConverted'));
        $this->assertEquals('EUR:200', $updated->getDescription());

        /** @var Opportunity $reloaded */
        $reloaded = $this->getEntityManager()->getEntityById(Opportunity::ENTITY_TYPE, $created->getId());
        $this->assertEquals('EUR:200', $reloaded->getDescription());
        $this->assertEquals(200.0, $reloaded->get('amountConverted'));
        $this->assertEquals(100.0, $reloaded->get('amountWeightedConverted'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testFormulaReadsAccurateAmountWeightedConvertedOnCreateAndUpdate(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', true);
        $configWriter->set('currencyList', ['USD', 'EUR']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc(['USD' => 0.5], 'EUR'));

        $this->getMetadata()->set('formula', Opportunity::ENTITY_TYPE, [
            'beforeSaveCustomScript' => "description = string\\concatenate('weighted=', amountWeightedConverted);",
        ]);
        $this->getMetadata()->save();

        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication(reuse: true);

        $em = $this->getEntityManager();

        // Create with stage = 'Proposal' (Probability hook order 7 sets probability = 50).
        // 100 EUR -> amountConverted = 200.0 USD -> amountWeightedConverted = 100.0 before Formula runs.
        $opp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $opp->set('name', 'Weighted Formula Deal');
        $opp->setAmount(Currency::create('100.0', 'EUR'));
        $opp->setStage('Proposal');
        $em->saveEntity($opp);

        $this->assertEquals(100.0, $opp->get('amountWeightedConverted'));
        $this->assertEquals('weighted=100', $opp->getDescription());

        /** @var Opportunity $reloaded */
        $reloaded = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        $this->assertEquals('weighted=100', $reloaded->getDescription());

        // Update amountCurrency -> USD: amountConverted = 100.0, amountWeightedConverted = 50.0 before Formula runs.
        $reloaded->set('amountCurrency', 'USD');
        $em->saveEntity($reloaded);

        $this->assertEquals(50.0, $reloaded->get('amountWeightedConverted'));
        $this->assertEquals('weighted=50', $reloaded->getDescription());

        /** @var Opportunity $reloadedAfter */
        $reloadedAfter = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        $this->assertEquals('weighted=50', $reloadedAfter->getDescription());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCurrencyConvertedSuppressionRespectedByFormula(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', true);
        $configWriter->set('currencyList', ['USD', 'EUR']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc(['USD' => 0.5], 'EUR'));

        $existingSuppressed = $this->getMetadata()->get(['app', 'hook', 'suppressClassNameList']) ?? [];
        $existingSuppressed[] = CurrencyConverted::class;

        $this->getMetadata()->set('app', 'hook', [
            'suppressClassNameList' => array_values(array_unique($existingSuppressed)),
        ]);
        $this->getMetadata()->set('formula', Opportunity::ENTITY_TYPE, [
            'beforeSaveCustomScript' => "amount = 150;",
        ]);
        $this->getMetadata()->save();

        $this->getDataManager()->clearCache();
        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication(reuse: false);

        $em = $this->getEntityManager();

        $opp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $opp->set('name', 'Suppressed Hook Deal');
        $opp->setAmount(Currency::create('100.0', 'EUR'));
        $em->saveEntity($opp);

        // Suppressed CurrencyConverted must not run via HookManager or via Formula.
        $this->assertNull($opp->get('amountConverted'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRateServiceRejectsZeroRateAndUnlistedCurrencyMatchesSql(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('currencyNoJoinMode', true);
        $configWriter->set('currencyList', ['USD', 'EUR', 'CHF']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'EUR');
        $configWriter->save();

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc(['USD' => 0.5, 'CHF' => 0.9], 'EUR'));

        // Valid CHF rate followed by invalid USD=0.0 must be rejected atomically without mutating CHF.
        $threwZero = false;
        try {
            $rateService->set(Rates::fromAssoc(['CHF' => 1.5, 'USD' => 0.0], 'EUR'));
        } catch (BadRequest) {
            $threwZero = true;
        }
        $this->assertTrue($threwZero, 'RateService::set() must reject zero exchange rate.');
        $this->assertEquals(0.9, $rateService->get()->getRate('CHF'));

        $em = $this->getEntityManager();

        // GBP is NOT in currencyList: hook must produce 0.0 matching SQL CURRENCY_RATE no-join mode.
        $opp = $em->getRDBRepositoryByClass(Opportunity::class)->getNew();
        $opp->set('name', 'Unlisted Currency Deal');
        $opp->setAmount(Currency::create('100.0', 'GBP'));
        $em->saveEntity($opp);

        $this->assertSame(0.0, $opp->get('amountConverted'));

        /** @var Opportunity $reloaded */
        $reloaded = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        $this->assertEquals(0.0, $reloaded->get('amountConverted'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRateServiceRefreshesWarmedCacheInConfigAndEnforcesRateBounds(): void
    {
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $configWriter->set('useCache', true);
        $configWriter->set('currencyList', ['USD', 'EUR', 'JPY']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'USD');
        $configWriter->save();

        $this->reCreateApplication(reuse: false);

        $this->getInjectableFactory()->create(SyncManager::class)->sync();

        $rateService = $this->getInjectableFactory()->create(RateService::class);
        $rateService->set(Rates::fromAssoc(['EUR' => 0.9, 'JPY' => 0.0067], 'USD'));

        // Warm both disk cache (currencyRates.php) and in-memory DataCacheAccess via RateService::get().
        $warmed = $rateService->get();
        $this->assertEquals(0.9, $warmed->getRate('EUR'));

        // Now update EUR to 1.25 and JPY to min boundary 0.0001 in the SAME process with warmed cache.
        $rateService->set(Rates::fromAssoc(['EUR' => 1.25, 'JPY' => 0.0001], 'USD'));

        // data/config.php currencyRates MUST reflect the new rates (1.25 / 0.0001), NOT stale 0.9.
        $this->reCreateApplication(reuse: false);
        $configRates = $this->getApplication()->getContainer()->get('config')->get('currencyRates');
        $this->assertIsArray($configRates);
        $this->assertEquals(1.25, $configRates['EUR']);
        $this->assertEquals(0.0001, $configRates['JPY']);

        // Out-of-range rates (underflow 1e-9 -> 0.00000000 and DECIMAL(20,8) overflow 1e15) must throw BadRequest.
        $rateService2 = $this->getInjectableFactory()->create(RateService::class);

        foreach ([1e-9, 0.00009, 1e12, 1e15] as $outOfRange) {
            $threw = false;

            try {
                $rateService2->set(Rates::fromAssoc(['EUR' => $outOfRange], 'USD'));
            } catch (BadRequest) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected BadRequest for out-of-range rate $outOfRange.");
        }

        // Valid EUR rate must remain intact at 1.25.
        $this->assertEquals(1.25, $rateService2->get()->getRate('EUR'));
    }
}
