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

use Espo\Core\Action\Actions\ConvertCurrency;
use Espo\Core\Action\Data as ActionData;
use Espo\Core\Action\Params as ActionParams;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Currency\Rates;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Field\Currency;
use Espo\Core\Field\Date;
use Espo\Core\Formula\Manager as FormulaManager;
use Espo\Core\MassAction\Actions\MassConvertCurrency;
use Espo\Core\MassAction\Data as MassActionData;
use Espo\Core\MassAction\Params as MassActionParams;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\Entity;
use Espo\Tools\Currency\Conversion\DefaultEntityConverter;
use Espo\Tools\Currency\Conversion\EntityConverter;
use Espo\Tools\Currency\Conversion\EntityConverterFactory;
use Espo\Tools\Currency\RateEntryProvider;
use Espo\Tools\Currency\SyncManager;
use integration\Core\NoTransaction;
use tests\integration\Core\BaseTestCase;

class CurrencyConversionHardeningTest extends BaseTestCase
{
    public function testMassConvertSkipsFailedEntityWithoutSavingOrCounting(): void
    {
        $factory = $this->getInjectableFactory();
        $em = $this->getEntityManager();

        $configWriter = $factory->create(ConfigWriter::class);
        $configWriter->set('currencyList', ['USD', 'EUR', 'GBP']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'USD');
        $configWriter->set('currencyRates', ['EUR' => 1.25, 'GBP' => 1.5]);
        $configWriter->save();

        $factory->create(SyncManager::class)->sync();

        $oppGood = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Good Opp',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
            'amount' => 100.0,
            'amountCurrency' => 'USD',
        ]);

        $oppConflict = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Conflict Opp',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
            'amount' => 250.0,
            'amountCurrency' => 'USD',
        ]);

        $oppMissingRate = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Missing Rate Opp',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
            'amount' => 300.0,
            'amountCurrency' => 'GBP',
        ]);

        // 1. Custom converter that mutates a field then throws Conflict on $oppConflict.
        $realConverter = $factory->create(DefaultEntityConverter::class);
        $conflictId = $oppConflict->getId();

        $customConverter = new class ($realConverter, $conflictId) implements EntityConverter {
            public function __construct(
                private DefaultEntityConverter $inner,
                private string $conflictId,
            ) {}

            public function convert(Entity $entity, string $targetCurrency, Rates $rates): void
            {
                if ($entity->getId() === $this->conflictId) {
                    // Simulate partial mutation before aborting with Conflict.
                    $entity->set('description', 'MUST_NOT_BE_SAVED');

                    throw new Conflict('Simulated conversion conflict.');
                }

                $this->inner->convert($entity, $targetCurrency, $rates);
            }
        };

        $mockFactory = $this->createMock(EntityConverterFactory::class);
        $mockFactory->method('create')->willReturn($customConverter);

        $massAction = $factory->createWithBinding(
            MassConvertCurrency::class,
            BindingContainerBuilder::create()
                ->bindInstance(EntityConverterFactory::class, $mockFactory)
                ->build()
        );

        $result = $massAction->process(
            MassActionParams::createWithIds(
                Opportunity::ENTITY_TYPE,
                [$oppGood->getId(), $oppConflict->getId(), $oppMissingRate->getId()]
            ),
            MassActionData::fromRaw((object) [
                'targetCurrency' => 'EUR',
                'rates' => (object) ['EUR' => 1.25],
            ])
        );

        // Only $oppGood should be counted and saved; both $oppConflict and $oppMissingRate must be skipped.
        $this->assertSame(1, $result->getCount());
        $this->assertSame([$oppGood->getId()], $result->getIds());

        /** @var Opportunity $reloadedGood */
        $reloadedGood = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppGood->getId());
        $this->assertSame('EUR', $reloadedGood->get('amountCurrency'));
        $this->assertEquals(80.0, round((float) $reloadedGood->get('amount'), 4));

        /** @var Opportunity $reloadedConflict */
        $reloadedConflict = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppConflict->getId());
        $this->assertSame('USD', $reloadedConflict->get('amountCurrency'));
        $this->assertEquals(250.0, round((float) $reloadedConflict->get('amount'), 4));
        $this->assertNull($reloadedConflict->get('description'));

        /** @var Opportunity $reloadedMissing */
        $reloadedMissing = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppMissingRate->getId());
        $this->assertSame('GBP', $reloadedMissing->get('amountCurrency'));
        $this->assertEquals(300.0, round((float) $reloadedMissing->get('amount'), 4));
    }

    public function testConvertAndMassConvertValidateCurrencyRatesAndSupportScientificRates(): void
    {
        $factory = $this->getInjectableFactory();
        $em = $this->getEntityManager();

        $configWriter = $factory->create(ConfigWriter::class);
        $configWriter->set('currencyList', ['USD', 'EUR', 'VND']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'USD');
        $configWriter->set('currencyRates', ['EUR' => 1.25, 'VND' => 0.000039]);
        $configWriter->save();

        $syncManager = $factory->create(SyncManager::class);
        $syncManager->sync();

        $vndRate = $factory->create(RateEntryProvider::class)
            ->prepareNew('VND', Date::createToday()->addDays(-1));
        $vndRate->setRate('0.000039');
        $em->saveEntity($vndRate);
        $syncManager->refreshCache();

        $oppUsd = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'USD Validation Deal',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
            'amount' => 100.0,
            'amountCurrency' => 'USD',
        ]);

        $opp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'VND Deal',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
            'amount' => 1000000.0,
            'amountCurrency' => 'VND',
        ]);

        $convertAction = $factory->create(ConvertCurrency::class);
        $massAction = $factory->create(MassConvertCurrency::class);

        $invalidPayloads = [
            // Unknown target currency even when caller injects a fake rate for it.
            (object) ['targetCurrency' => 'ZZZ', 'rates' => (object) ['ZZZ' => 1.0]],
            // Zero rate (would divide by zero / 500).
            (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => 0]],
            // Negative rate (would silently invert deal amount to negative).
            (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => -1.25]],
            // Non-numeric rate string.
            (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => 'invalid']],
            // Non-object rates payload.
            (object) ['targetCurrency' => 'EUR', 'rates' => ['EUR' => 1.25]],
            // Invalid baseCurrency rate inside rates payload.
            (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['USD' => -1.0, 'EUR' => 1.25]],
            // Numeric property key coerced to int by get_object_vars().
            (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['123' => 1.5, 'EUR' => 1.25]],
        ];

        foreach ($invalidPayloads as $index => $payload) {
            try {
                $convertAction->process(
                    new ActionParams(Opportunity::ENTITY_TYPE, $oppUsd->getId()),
                    ActionData::fromRaw($payload)
                );
                $this->fail("ConvertCurrency accepted invalid payload #$index.");
            } catch (BadRequest $e) {
                $this->assertNotEmpty($e->getMessage());
            }

            try {
                $massAction->process(
                    MassActionParams::createWithIds(Opportunity::ENTITY_TYPE, [$oppUsd->getId()]),
                    MassActionData::fromRaw($payload)
                );
                $this->fail("MassConvertCurrency accepted invalid payload #$index.");
            } catch (BadRequest $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        // Verify invalid attempts left the DB row untouched.
        /** @var Opportunity $unchanged */
        $unchanged = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppUsd->getId());
        $this->assertSame('USD', $unchanged->get('amountCurrency'));
        $this->assertEquals(100.0, round((float) $unchanged->get('amount'), 2));

        // Extreme subnormal rate ('1e-309') overflows float-backed Opportunity.amount to INF:
        // ConvertCurrency must reject with BadRequest (never 500 PDOException or silent 0.0)
        // and MassConvertCurrency must skip without saving or counting.
        try {
            $convertAction->process(
                new ActionParams(Opportunity::ENTITY_TYPE, $oppUsd->getId()),
                ActionData::fromRaw((object) [
                    'targetCurrency' => 'EUR',
                    'rates' => (object) ['EUR' => '1e-309'],
                ])
            );
            $this->fail('Expected BadRequest when float currency overflows to INF.');
        } catch (BadRequest $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $overflowMassResult = $massAction->process(
            MassActionParams::createWithIds(Opportunity::ENTITY_TYPE, [$oppUsd->getId()]),
            MassActionData::fromRaw((object) [
                'targetCurrency' => 'EUR',
                'rates' => (object) ['EUR' => '1e-309'],
            ])
        );
        $this->assertSame(0, $overflowMassResult->getCount());
        $this->assertSame([], $overflowMassResult->getIds());

        /** @var Opportunity $afterOverflow */
        $afterOverflow = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppUsd->getId());
        $this->assertSame('USD', $afterOverflow->get('amountCurrency'));
        $this->assertEquals(100.0, round((float) $afterOverflow->get('amount'), 2));

        // Positive control: formula ext\currency\convert with scientific-notation VND rate (3.9E-5).
        $formulaManager = $this->getContainer()->getByClass(FormulaManager::class);
        $formulaValue = $formulaManager->run("ext\\currency\\convert('1000000', 'VND', 'USD')");
        $this->assertEquals(39.0, round((float) $formulaValue, 4));

        // Positive control: ConvertCurrency with scientific-notation VND -> USD.
        $convertAction->process(
            new ActionParams(Opportunity::ENTITY_TYPE, $opp->getId()),
            ActionData::fromRaw((object) [
                'targetCurrency' => 'USD',
                'rates' => (object) ['VND' => 0.000039],
            ])
        );

        /** @var Opportunity $convertedUsd */
        $convertedUsd = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        $this->assertSame('USD', $convertedUsd->get('amountCurrency'));
        $this->assertEquals(39.0, round((float) $convertedUsd->get('amount'), 4));

        // Positive control: MassConvertCurrency back to VND (dividing by 3.9E-5).
        $massResult = $massAction->process(
            MassActionParams::createWithIds(Opportunity::ENTITY_TYPE, [$opp->getId()]),
            MassActionData::fromRaw((object) [
                'targetCurrency' => 'VND',
                'rates' => (object) ['VND' => 0.000039],
            ])
        );

        $this->assertSame(1, $massResult->getCount());

        /** @var Opportunity $convertedVnd */
        $convertedVnd = $em->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        $this->assertSame('VND', $convertedVnd->get('amountCurrency'));
        $this->assertEquals(1000000.0, round((float) $convertedVnd->get('amount'), 2));
    }

    #[NoTransaction]
    public function testDefaultEntityConverterEnforcesFieldEditAclAndAtomicConversion(): void
    {
        $this->getMetadata()->set('entityDefs', Opportunity::ENTITY_TYPE, [
            'fields' => [
                'costAmount' => [
                    'type' => 'currency',
                ],
                'secretAmount' => [
                    'type' => 'currency',
                ],
                'bonusAmount' => [
                    'type' => 'currency',
                ],
                'lockedAmount' => [
                    'type' => 'currency',
                    'readOnlyAfterCreate' => true,
                ],
                'preciseAmount' => [
                    'type' => 'currency',
                    'decimal' => true,
                ],
            ],
        ]);
        $this->getMetadata()->save();
        $this->getDataManager()->rebuild();
        $this->reCreateApplication();

        $factory = $this->getInjectableFactory();
        $configWriter = $factory->create(ConfigWriter::class);
        $configWriter->set('currencyList', ['USD', 'EUR', 'GBP']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'USD');
        $configWriter->set('currencyRates', ['EUR' => 1.25, 'GBP' => 1.5]);
        $configWriter->save();
        $factory->create(SyncManager::class)->sync();

        $em = $this->getEntityManager();

        $this->createUser('currency_acl_rep', [
            'massUpdatePermission' => 'yes',
            'data' => [
                Opportunity::ENTITY_TYPE => [
                    'create' => 'all',
                    'read' => 'all',
                    'edit' => 'all',
                    'delete' => 'no',
                ],
            ],
            'fieldData' => [
                Opportunity::ENTITY_TYPE => [
                    'amount' => [
                        'read' => 'yes',
                        'edit' => 'yes',
                    ],
                    'costAmount' => [
                        'read' => 'yes',
                        'edit' => 'no',
                    ],
                    'secretAmount' => [
                        'read' => 'no',
                        'edit' => 'no',
                    ],
                    'bonusAmount' => [
                        'read' => 'yes',
                        'edit' => 'yes',
                    ],
                    'lockedAmount' => [
                        'read' => 'yes',
                        'edit' => 'yes',
                    ],
                    'preciseAmount' => [
                        'read' => 'yes',
                        'edit' => 'yes',
                    ],
                ],
            ],
        ]);

        $opp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'ACL Currency Deal',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
            'amount' => 100.0,
            'amountCurrency' => 'USD',
            'costAmount' => 500.0,
            'costAmountCurrency' => 'USD',
            'secretAmount' => 900.0,
            'secretAmountCurrency' => 'USD',
            'bonusAmount' => 50.0,
            'bonusAmountCurrency' => 'USD',
            'lockedAmount' => 700.0,
            'lockedAmountCurrency' => 'USD',
            'preciseAmount' => '20.0000',
            'preciseAmountCurrency' => 'USD',
        ]);

        $this->authenticate('currency_acl_rep');

        // 1. Even though Opportunity defines currencyConversionAccessRequiredFieldList=['amount'],
        //    ConvertCurrency with attacker-supplied rates must NOT overwrite edit=no, read=no, or readOnlyAfterCreate fields.
        $convertAction = $this->getInjectableFactory()->create(ConvertCurrency::class);
        $convertAction->process(
            new ActionParams(Opportunity::ENTITY_TYPE, $opp->getId()),
            ActionData::fromRaw((object) [
                'targetCurrency' => 'EUR',
                'rates' => (object) ['EUR' => 0.01],
            ])
        );

        /** @var Opportunity $reloaded */
        $reloaded = $this->getEntityManager()->getEntityById(Opportunity::ENTITY_TYPE, $opp->getId());
        // Editable fields converted: 100 / 0.01 = 10000 EUR, 50 / 0.01 = 5000 EUR, 20 / 0.01 = 2000 EUR.
        $this->assertSame('EUR', $reloaded->get('amountCurrency'));
        $this->assertEquals(10000.0, round((float) $reloaded->get('amount'), 2));
        $this->assertSame('EUR', $reloaded->get('bonusAmountCurrency'));
        $this->assertEquals(5000.0, round((float) $reloaded->get('bonusAmount'), 2));
        $this->assertSame('EUR', $reloaded->get('preciseAmountCurrency'));
        $this->assertEquals(2000.0, round((float) $reloaded->get('preciseAmount'), 2));

        // Restricted & readOnlyAfterCreate fields MUST remain completely untouched.
        $this->assertSame('USD', $reloaded->get('costAmountCurrency'));
        $this->assertEquals(500.0, round((float) $reloaded->get('costAmount'), 2));
        $this->assertSame('USD', $reloaded->get('secretAmountCurrency'));
        $this->assertEquals(900.0, round((float) $reloaded->get('secretAmount'), 2));
        $this->assertSame('USD', $reloaded->get('lockedAmountCurrency'));
        $this->assertEquals(700.0, round((float) $reloaded->get('lockedAmount'), 2));

        // 2. DECIMAL(13, 4) overflow (max 9 integer digits): 2000 EUR / 1e-10 = 2e13 overflows DECIMAL(13,4).
        //    Must throw BadRequest without mutating earlier fields in memory or causing 500 PDOException.
        $reloaded->setValueObject('amount', Currency::create('100', 'USD'));
        $reloaded->setValueObject('bonusAmount', Currency::create('50', 'USD'));
        $reloaded->setValueObject('preciseAmount', Currency::create('2000.0000', 'USD'));

        $converter = $this->getInjectableFactory()->create(DefaultEntityConverter::class);

        try {
            $converter->convert(
                $reloaded,
                'EUR',
                Rates::fromAssoc(['USD' => 1.0, 'EUR' => 1e-10], 'USD')
            );
            $this->fail('Expected BadRequest on DECIMAL(13,4) storage overflow.');
        } catch (BadRequest $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $this->assertSame('USD', $reloaded->get('amountCurrency'));
        $this->assertEquals(100.0, round((float) $reloaded->get('amount'), 2));
        $this->assertSame('USD', $reloaded->get('preciseAmountCurrency'));

        // 3. Atomic multi-field conversion: if bonusAmount fails (GBP rate missing),
        //    amount (already computed earlier in the loop) must NOT be mutated in memory.
        $reloaded->setValueObject('amount', Currency::create('100', 'USD'));
        $reloaded->setValueObject('bonusAmount', Currency::create('75', 'GBP'));
        $reloaded->setValueObject('preciseAmount', Currency::create('20.0000', 'USD'));

        try {
            $converter->convert(
                $reloaded,
                'EUR',
                Rates::fromAssoc(['USD' => 1.0, 'EUR' => 1.25], 'USD')
            );
            $this->fail('Expected BadRequest when a currency field lacks a rate.');
        } catch (BadRequest $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $this->assertSame('USD', $reloaded->get('amountCurrency'));
        $this->assertEquals(100.0, round((float) $reloaded->get('amount'), 2));
        $this->assertSame('GBP', $reloaded->get('bonusAmountCurrency'));
        $this->assertEquals(75.0, round((float) $reloaded->get('bonusAmount'), 2));
    }

    #[NoTransaction]
    public function testAudit2DecimalCurrencyPrecisionSmallRateAndInvalidBatchGracefulSkip(): void
    {
        $this->getMetadata()->set('entityDefs', Opportunity::ENTITY_TYPE, [
            'fields' => [
                'preciseAmount' => [
                    'type' => 'currency',
                    'decimal' => true,
                ],
                'microAmount' => [
                    'type' => 'currency',
                    'decimal' => true,
                    'precision' => 18,
                    'scale' => 6,
                ],
                'largePreciseAmount' => [
                    'type' => 'currency',
                    'decimal' => true,
                    'precision' => 20,
                    'scale' => 4,
                ],
            ],
        ]);
        $this->getMetadata()->save();
        $this->getDataManager()->rebuild();
        $this->reCreateApplication();

        $factory = $this->getInjectableFactory();
        $configWriter = $factory->create(ConfigWriter::class);
        $configWriter->set('currencyList', ['USD', 'EUR', 'VND']);
        $configWriter->set('defaultCurrency', 'USD');
        $configWriter->set('baseCurrency', 'USD');
        $configWriter->set('currencyRates', ['EUR' => 1.0, 'VND' => 0.000039]);
        $configWriter->save();
        $factory->create(SyncManager::class)->sync();

        $em = $this->getEntityManager();

        // 1. AUDIT2-F1: Convert DECIMAL(13,4), DECIMAL(18,6) with tiny VND rate (3.9E-5)
        //    and DECIMAL(20,4) with >14 significant digits; must persist exact decimal strings without PDOException/corruption.
        $oppDecimal = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Audit2 Decimal Currency Opp',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
            'preciseAmount' => '1.0000',
            'preciseAmountCurrency' => 'VND',
            'microAmount' => '1.000000',
            'microAmountCurrency' => 'VND',
            'largePreciseAmount' => '12345678901234.5678',
            'largePreciseAmountCurrency' => 'EUR',
        ]);

        $convertAction = $factory->create(ConvertCurrency::class);
        $convertAction->process(
            new ActionParams(Opportunity::ENTITY_TYPE, $oppDecimal->getId()),
            ActionData::fromRaw((object) [
                'targetCurrency' => 'USD',
                'rates' => (object) ['VND' => 0.000039, 'EUR' => 1.0],
            ])
        );

        /** @var Opportunity $reloadedDec */
        $reloadedDec = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppDecimal->getId());
        $this->assertSame('USD', $reloadedDec->get('preciseAmountCurrency'));
        $this->assertSame('0.0000', $reloadedDec->get('preciseAmount'));
        $this->assertSame('USD', $reloadedDec->get('microAmountCurrency'));
        $this->assertSame('0.000039', $reloadedDec->get('microAmount'));
        $this->assertSame('USD', $reloadedDec->get('largePreciseAmountCurrency'));
        $this->assertSame('12345678901234.5678', $reloadedDec->get('largePreciseAmount'));

        // Also verify MassConvertCurrency on a tiny-rate DECIMAL record succeeds without aborting.
        $oppMassDec = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Audit2 Mass Decimal Opp',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
            'preciseAmount' => '1.0000',
            'preciseAmountCurrency' => 'VND',
            'microAmount' => '2.000000',
            'microAmountCurrency' => 'VND',
        ]);

        // 2. AUDIT2-F5: Dirty legacy record (amountCurrency = '') must throw BadRequest in ConvertCurrency
        //    and be skipped gracefully (not crash mid-batch) in MassConvertCurrency.
        $oppDirty = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Audit2 Dirty Empty Currency Opp',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
            'amount' => 100.0,
            'amountCurrency' => 'EUR',
        ]);
        // Bypass save hooks to persist an actual dirty legacy/imported empty currency code in DB.
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(Opportunity::ENTITY_TYPE)
                ->set(['amountCurrency' => ''])
                ->where(['id' => $oppDirty->getId()])
                ->build()
        );
        $preDirty = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppDirty->getId());
        $this->assertNotNull($preDirty);
        $this->assertSame('', $preDirty->get('amountCurrency'));

        $dirtyBadRequest = false;
        try {
            $convertAction->process(
                new ActionParams(Opportunity::ENTITY_TYPE, $oppDirty->getId()),
                ActionData::fromRaw((object) [
                    'targetCurrency' => 'USD',
                    'rates' => (object) ['EUR' => 1.0, 'VND' => 0.000039],
                ])
            );
        } catch (BadRequest) {
            $dirtyBadRequest = true;
        }
        $this->assertTrue(
            $dirtyBadRequest,
            'AUDIT2-F5: ConvertCurrency on record with empty amountCurrency must throw BadRequest (not 500 InvalidArgumentException).'
        );

        $massAction = $factory->create(MassConvertCurrency::class);
        $massResult = $massAction->process(
            MassActionParams::createWithIds(Opportunity::ENTITY_TYPE, [$oppDirty->getId(), $oppMassDec->getId()]),
            MassActionData::fromRaw((object) [
                'targetCurrency' => 'USD',
                'rates' => (object) ['EUR' => 1.0, 'VND' => 0.000039],
            ])
        );
        $this->assertSame(1, $massResult->getCount());
        $this->assertSame([$oppMassDec->getId()], $massResult->getIds());

        /** @var Opportunity $reloadedMassDec */
        $reloadedMassDec = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppMassDec->getId());
        $this->assertSame('USD', $reloadedMassDec->get('preciseAmountCurrency'));
        $this->assertSame('0.0000', $reloadedMassDec->get('preciseAmount'));
        $this->assertSame('USD', $reloadedMassDec->get('microAmountCurrency'));
        $this->assertSame('0.000078', $reloadedMassDec->get('microAmount'));

        /** @var Opportunity $reloadedDirty */
        $reloadedDirty = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppDirty->getId());
        $this->assertSame('', $reloadedDirty->get('amountCurrency'));

        // 3. AUDIT2-F5: DefaultEntityConverter must translate InvalidArgumentException from Converter
        //    (e.g., no-ext-bcmath floatToString(INF)) into BadRequest without partial mutation.
        $throwingConverter = $this->createMock(\Espo\Core\Currency\Converter::class);
        $throwingConverter->method('convertWithRates')
            ->willThrowException(new \InvalidArgumentException('Non-finite float value is not allowed.'));

        $entityConverterWithMock = $factory->createWithBinding(
            DefaultEntityConverter::class,
            BindingContainerBuilder::create()
                ->bindInstance(\Espo\Core\Currency\Converter::class, $throwingConverter)
                ->build()
        );

        $probeOpp = $em->getNewEntity(Opportunity::ENTITY_TYPE);
        $probeOpp->set(['amount' => 100.0, 'amountCurrency' => 'EUR']);

        $converterBadRequest = false;
        try {
            $entityConverterWithMock->convert($probeOpp, 'USD', Rates::fromAssoc(['USD' => 1.0, 'EUR' => 1.0], 'USD'));
        } catch (BadRequest) {
            $converterBadRequest = true;
        }
        $this->assertTrue(
            $converterBadRequest,
            'AUDIT2-F5: DefaultEntityConverter must convert InvalidArgumentException from Converter into BadRequest.'
        );
        $this->assertSame('EUR', $probeOpp->get('amountCurrency'));

        // 4. AUDIT3-F1: REST Record\Service::update() with extreme scientific exponent ("1e+1001" / "1e-1001")
        //    on a DECIMAL currency field must fail validation (BadRequest) and NEVER silently wipe the DB value to NULL.
        $oppApiDec = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Audit3 Decimal API Validation Opp',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
            'preciseAmount' => '5000.0000',
            'preciseAmountCurrency' => 'USD',
        ]);

        $oppService = $this->getContainer()
            ->getByClass(\Espo\Core\Record\ServiceContainer::class)
            ->get(Opportunity::ENTITY_TYPE);

        foreach (['1e+1001', ' 1e+1001 ', '-1e+1001', '1e-1001'] as $badScientific) {
            $rejected = false;
            try {
                $oppService->update($oppApiDec->getId(), (object) [
                    'preciseAmount' => $badScientific,
                    'preciseAmountCurrency' => 'USD',
                ]);
            } catch (BadRequest) {
                $rejected = true;
            }
            $this->assertTrue(
                $rejected,
                "AUDIT3-F1: Record\\Service::update() must reject extreme exponent '{$badScientific}' with BadRequest."
            );

            $reloadedApiDec = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppApiDec->getId());
            $this->assertNotNull($reloadedApiDec);
            $this->assertSame(
                '5000.0000',
                $reloadedApiDec->get('preciseAmount'),
                "AUDIT3-F1: Rejected '{$badScientific}' must not silently wipe persisted preciseAmount to NULL."
            );
        }

        // Positive BC control: '0e+1001' (exact zero) normalizes to '0.0000' cleanly.
        $oppService->update($oppApiDec->getId(), (object) [
            'preciseAmount' => '0e+1001',
            'preciseAmountCurrency' => 'USD',
        ]);
        $reloadedZero = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppApiDec->getId());
        $this->assertNotNull($reloadedZero);
        $this->assertSame('0.0000', $reloadedZero->get('preciseAmount'));

        // 5. AUDIT3-F1 R2: Float-backed Opportunity.amount overflow ('1e+309' / '-1e+309') and
        //    DECIMAL(13,4) integer-digit overflow ('1e+9' / '1e+1000') must fail with BadRequest
        //    (never 500 PDOException) and preserve existing persisted amounts.
        $oppFloat = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Audit3 Float Overflow Opp',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
            'amount' => 250.0,
            'amountCurrency' => 'USD',
            'preciseAmount' => '1234.5678',
            'preciseAmountCurrency' => 'USD',
        ]);

        foreach (['1e+309', '-1e+309'] as $overflowFloat) {
            $rejectedFloat = false;
            try {
                $oppService->update($oppFloat->getId(), (object) [
                    'amount' => $overflowFloat,
                    'amountCurrency' => 'USD',
                ]);
            } catch (BadRequest) {
                $rejectedFloat = true;
            }
            $this->assertTrue(
                $rejectedFloat,
                "AUDIT3-F1 R2: Float-backed amount '{$overflowFloat}' must throw BadRequest (not 500 PDOException)."
            );
        }

        foreach (['1e+9', '1e+1000', '-1e+1000'] as $overflowDec) {
            $rejectedDec = false;
            try {
                $oppService->update($oppFloat->getId(), (object) [
                    'preciseAmount' => $overflowDec,
                    'preciseAmountCurrency' => 'USD',
                ]);
            } catch (BadRequest) {
                $rejectedDec = true;
            }
            $this->assertTrue(
                $rejectedDec,
                "AUDIT3-F1 R2: DECIMAL(13,4) overflow '{$overflowDec}' must throw BadRequest (not 500 PDOException)."
            );
        }

        $reloadedFloat = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppFloat->getId());
        $this->assertNotNull($reloadedFloat);
        $this->assertEquals(250.0, (float) $reloadedFloat->get('amount'));
        $this->assertSame('1234.5678', $reloadedFloat->get('preciseAmount'));
    }
}
