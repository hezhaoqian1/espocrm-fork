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

namespace tests\unit\Espo\Tools\Currency;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Currency\ConfigDataProvider;
use Espo\Core\Currency\Rates;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Field\Date;
use Espo\Core\ORM\QueryComposer\Part\FunctionConverters\CurrencyRate;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\Config\SystemConfig;
use Espo\Core\Utils\Currency\DatabasePopulator;
use Espo\Core\Utils\DataCache;
use Espo\Core\Utils\DateTime;
use Espo\Core\Utils\Event\EventDispatcher;
use Espo\Entities\Currency;
use Espo\Entities\CurrencyRecordRate;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\DeleteBuilder;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Currency\Api\PutUpdate;
use Espo\Tools\Currency\Events\CurrencyRateUpdate;
use Espo\Tools\Currency\RateEntryProvider;
use Espo\Tools\Currency\RateService;
use Espo\Tools\Currency\SyncManager;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class RateServiceAndCurrencyRateTest extends TestCase
{
    public function testCurrencyRateConverterHandlesDefaultZeroNanInfAndNegative(): void
    {
        $makeConverter = function (array $currencyList, string $base, string $default, array $rates): CurrencyRate {
            $config = $this->createMock(ConfigDataProvider::class);
            $config->method('getCurrencyList')->willReturn($currencyList);
            $config->method('getBaseCurrency')->willReturn($base);
            $config->method('getDefaultCurrency')->willReturn($default);
            $config->method('getCurrencyRates')->willReturn(Rates::fromAssoc($rates, $base));

            return new CurrencyRate($config);
        };

        // Default currency always converts 1:1 even when its configured rate is corrupted to 0.0 / NAN / INF.
        $convZeroDefault = $makeConverter(['USD', 'EUR'], 'EUR', 'USD', ['USD' => 0.0]);
        $this->assertSame('1', $convZeroDefault->convert("'USD'"));
        $this->assertSame('0', $convZeroDefault->convert("'EUR'"));

        $convNanDefault = $makeConverter(['USD', 'EUR'], 'EUR', 'USD', ['USD' => NAN]);
        $this->assertSame('1', $convNanDefault->convert("'USD'"));
        $this->assertSame('0', $convNanDefault->convert("'EUR'"));

        $convInfDefault = $makeConverter(['USD', 'EUR'], 'EUR', 'USD', ['USD' => INF]);
        $this->assertSame('1', $convInfDefault->convert("'USD'"));
        $this->assertSame('0', $convInfDefault->convert("'EUR'"));

        // Negative / NAN / INF non-default currency rates map to 0 (matching DatabasePopulator).
        $convNegative = $makeConverter(
            ['USD', 'EUR', 'GBP', 'CHF'],
            'EUR',
            'USD',
            ['USD' => 0.5, 'GBP' => -1.2, 'CHF' => NAN]
        );
        $this->assertSame('2', $convNegative->convert("'EUR'"));
        $this->assertSame('0', $convNegative->convert("'GBP'"));
        $this->assertSame('0', $convNegative->convert("'CHF'"));
        $this->assertSame('0', $convNegative->convert("'JPY'"));

        // Same-base mode also rejects negative / NAN non-default rate.
        $convSameBase = $makeConverter(['USD', 'GBP'], 'USD', 'USD', ['GBP' => -0.5]);
        $this->assertSame('1', $convSameBase->convert("'USD'"));
        $this->assertSame('0', $convSameBase->convert("'GBP'"));
    }

    public function testDatabasePopulatorHandlesZeroNanInfAndNegativeRates(): void
    {
        $runPopulator = function (string $base, string $default, array $currencyList, array $entryRates): array {
            $inserted = [];

            $deleteBuilder = $this->createMock(DeleteBuilder::class);
            $deleteBuilder->method('from')->willReturnSelf();
            $deleteBuilder->method('build')->willReturn($this->createMock(Delete::class));

            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->method('delete')->willReturn($deleteBuilder);

            $queryExecutor = $this->createMock(QueryExecutor::class);
            $queryExecutor->expects($this->once())->method('execute');

            $txManager = $this->createMock(TransactionManager::class);
            $txManager->expects($this->once())->method('run')->willReturnCallback(function (callable $fn): void {
                $fn();
            });

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($txManager);
            $em->method('getQueryBuilder')->willReturn($queryBuilder);
            $em->method('getQueryExecutor')->willReturn($queryExecutor);
            $em->method('createEntity')->willReturnCallback(
                function (string $entityType, array $data) use (&$inserted): Currency {
                    $inserted[$data['id']] = $data[Currency::FIELD_RATE];

                    return $this->createMock(Currency::class);
                }
            );

            $config = $this->createMock(ConfigDataProvider::class);
            $config->method('getBaseCurrency')->willReturn($base);
            $config->method('getDefaultCurrency')->willReturn($default);
            $config->method('getCurrencyList')->willReturn($currencyList);

            $provider = $this->createMock(RateEntryProvider::class);
            $provider->method('getRate')->willReturnCallback(
                fn (string $code): ?string => $entryRates[$code] ?? null
            );

            $populator = new DatabasePopulator($em, $config, $provider);
            $populator->process();

            return $inserted;
        };

        // Zero / negative default rate zeroes exchanged currencies while keeping defaultCurrency = 1.0.
        $resZeroDefault = $runPopulator('EUR', 'USD', ['USD', 'EUR', 'GBP'], ['USD' => '0', 'EUR' => '1', 'GBP' => '1.2']);
        $this->assertSame(1.0, $resZeroDefault['USD']);
        $this->assertSame(0.0, $resZeroDefault['EUR']);
        $this->assertSame(0.0, $resZeroDefault['GBP']);

        // Negative non-default currency stored as 0.0 (not negative).
        $resNegative = $runPopulator('EUR', 'USD', ['USD', 'EUR', 'GBP'], ['USD' => '0.5', 'EUR' => '1', 'GBP' => '-1.2']);
        $this->assertSame(1.0, $resNegative['USD']);
        $this->assertSame(2.0, $resNegative['EUR']);
        $this->assertSame(0.0, $resNegative['GBP']);

        // Same-base mode also zeroes negative rate.
        $resSameBase = $runPopulator('USD', 'USD', ['USD', 'GBP'], ['USD' => '1', 'GBP' => '-0.8']);
        $this->assertSame(1.0, $resSameBase['USD']);
        $this->assertSame(0.0, $resSameBase['GBP']);
    }

    public function testPutUpdateRejectsNonNumericPayloadsWithBadRequest(): void
    {
        $service = $this->createMock(RateService::class);
        $service->expects($this->never())->method('set');

        $action = new PutUpdate($service);

        foreach ([
            (object) ['EUR' => null],
            (object) ['EUR' => 'abc'],
            (object) ['EUR' => []],
            (object) ['EUR' => 1.2, 'USD' => null],
        ] as $badBody) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($badBody);

            $threw = false;

            try {
                $action->process($request);
            } catch (BadRequest) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Expected BadRequest for non-numeric rate payload.');
        }
    }

    public function testPutUpdateAcceptsNumericPayloadAndDelegatesToService(): void
    {
        $captured = null;
        $service = $this->createMock(RateService::class);
        $service->expects($this->once())->method('set')->willReturnCallback(
            function (Rates $rates) use (&$captured): void {
                $captured = $rates->toAssoc();
            }
        );

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) ['EUR' => 2, 'GBP' => 1.25]);

        $action = new PutUpdate($service);
        $action->process($request);

        $this->assertIsArray($captured);
        $this->assertSame(2.0, $captured['EUR']);
        $this->assertSame(1.25, $captured['GBP']);
    }

    public function testRateServiceSkipsIgnoredUnlistedKeysAndRunsWritesInTransaction(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('check')->with('Currency')->willReturn(true);
        $acl->method('getLevel')->with('Currency', Table::ACTION_EDIT)->willReturn(Table::LEVEL_YES);

        $populator = $this->createMock(DatabasePopulator::class);
        $populator->expects($this->once())->method('process');

        $config = $this->createMock(ConfigDataProvider::class);
        $config->method('getCurrencyList')->willReturn(['USD', 'EUR']);
        $config->method('getBaseCurrency')->willReturn('USD');

        $syncManager = $this->createMock(SyncManager::class);
        $syncManager->expects($this->once())->method('refreshCache');

        $entry = $this->createMock(CurrencyRecordRate::class);
        $entry->expects($this->once())->method('setRate')->with('1.3');

        $today = Date::fromString('2026-11-29');

        $rateEntryProvider = $this->createMock(RateEntryProvider::class);
        $rateEntryProvider->method('getRateEntryOnDate')->with('EUR', $today)->willReturn($entry);

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('getToday')->willReturn($today);

        $txCalled = false;
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            function (callable $fn) use (&$txCalled): void {
                $txCalled = true;
                $fn();
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->expects($this->once())->method('saveEntity')->with($entry);

        $service = new RateService($acl, $populator, $config, $syncManager, $rateEntryProvider, $dateTime, $em);

        // OLD_REMOVED=0 and USD=0 (base) must be ignored rather than failing valid EUR=1.3.
        $service->set(Rates::fromAssoc(['EUR' => 1.3, 'OLD_REMOVED' => 0.0, 'USD' => 0.0], '___'));

        $this->assertTrue($txCalled);
    }

    public function testRateServiceRejectsNonFiniteRateBeforeOpeningTransaction(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('check')->with('Currency')->willReturn(true);
        $acl->method('getLevel')->with('Currency', Table::ACTION_EDIT)->willReturn(Table::LEVEL_YES);

        $populator = $this->createMock(DatabasePopulator::class);
        $populator->expects($this->never())->method('process');

        $config = $this->createMock(ConfigDataProvider::class);
        $config->method('getCurrencyList')->willReturn(['USD', 'EUR', 'GBP']);
        $config->method('getBaseCurrency')->willReturn('USD');

        $syncManager = $this->createMock(SyncManager::class);
        $syncManager->expects($this->never())->method('refreshCache');

        $rateEntryProvider = $this->createMock(RateEntryProvider::class);
        $dateTime = $this->createMock(DateTime::class);

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getTransactionManager');
        $em->expects($this->never())->method('saveEntity');

        $service = new RateService($acl, $populator, $config, $syncManager, $rateEntryProvider, $dateTime, $em);

        foreach ([0.0, -1.5, NAN, INF, 0.000000001, 0.00009, 1e12, 1e15] as $badRate) {
            $threw = false;

            try {
                $service->set(Rates::fromAssoc(['EUR' => 1.3, 'GBP' => $badRate], 'USD'));
            } catch (BadRequest) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Expected BadRequest for invalid or out-of-range currency rate.');
        }
    }

    public function testRateServiceFormatsSmallRateWithoutScientificNotation(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('check')->with('Currency')->willReturn(true);
        $acl->method('getLevel')->with('Currency', Table::ACTION_EDIT)->willReturn(Table::LEVEL_YES);

        $populator = $this->createMock(DatabasePopulator::class);
        $populator->expects($this->once())->method('process');

        $config = $this->createMock(ConfigDataProvider::class);
        $config->method('getCurrencyList')->willReturn(['USD', 'JPY']);
        $config->method('getBaseCurrency')->willReturn('USD');

        $syncManager = $this->createMock(SyncManager::class);
        $syncManager->expects($this->once())->method('refreshCache');

        $entry = $this->createMock(CurrencyRecordRate::class);
        $entry->expects($this->once())->method('setRate')->with('0.0001');

        $today = Date::fromString('2026-11-29');

        $rateEntryProvider = $this->createMock(RateEntryProvider::class);
        $rateEntryProvider->method('getRateEntryOnDate')->with('JPY', $today)->willReturn($entry);

        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('getToday')->willReturn($today);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn) => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->expects($this->once())->method('saveEntity')->with($entry);

        $service = new RateService($acl, $populator, $config, $syncManager, $rateEntryProvider, $dateTime, $em);
        $service->set(Rates::fromAssoc(['JPY' => 0.0001], 'USD'));
    }

    public function testSyncManagerRefreshCacheClearsCacheBeforeReadingAndExecutesForUpdateLock(): void
    {
        $events = [];

        $selectQuery = $this->createMock(Select::class);
        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('where')->willReturnSelf();
        $selectBuilder->method('order')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($selectQuery);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('select')->willReturn($selectBuilder);

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())->method('fetchAll')->willReturnCallback(function () use (&$events): array {
            $events[] = 'lockFetchAll';

            return [];
        });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())->method('execute')->with($selectQuery)->willReturn($stmt);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(function (callable $fn) use (&$events): void {
            $events[] = 'txBegin';
            $fn();
            $events[] = 'txEnd';
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn($queryBuilder);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getTransactionManager')->willReturn($txManager);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->expects($this->once())->method('getCurrencyRates')->willReturnCallback(
            function () use (&$events): Rates {
                $events[] = 'readRates';

                return Rates::fromAssoc(['EUR' => 1.25], 'USD');
            }
        );

        $configWriter = $this->createMock(ConfigWriter::class);
        $configWriter->expects($this->once())->method('set')->with('currencyRates', ['EUR' => 1.25, 'USD' => 1.0]);
        $configWriter->expects($this->once())->method('save')->willReturnCallback(function () use (&$events): void {
            $events[] = 'saveConfig';
        });

        $rateEntryProvider = $this->createMock(RateEntryProvider::class);

        $dataCache = $this->createMock(DataCache::class);
        $dataCache->method('clear')->with('currencyRates')->willReturnCallback(function () use (&$events): void {
            $events[] = 'clearCache';
        });

        $systemConfig = $this->createMock(SystemConfig::class);
        $systemConfig->method('useCache')->willReturn(true);

        $eventDispatcher = $this->createMock(EventDispatcher::class);
        $eventDispatcher->method('dispatch')->with($this->isInstanceOf(CurrencyRateUpdate::class))
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'dispatchEvent';
            });

        $syncManager = new SyncManager(
            $configDataProvider,
            $em,
            $configWriter,
            $rateEntryProvider,
            $dataCache,
            $systemConfig,
            $eventDispatcher
        );

        $syncManager->refreshCache();

        $readIndex = array_search('readRates', $events, true);
        $lockIndex = array_search('lockFetchAll', $events, true);
        $firstClearIndex = array_search('clearCache', $events, true);
        $firstDispatchIndex = array_search('dispatchEvent', $events, true);

        $this->assertIsInt($readIndex);
        $this->assertIsInt($lockIndex);
        $this->assertIsInt($firstClearIndex);
        $this->assertIsInt($firstDispatchIndex);
        $this->assertLessThan($readIndex, $lockIndex, 'FOR UPDATE lock must execute eagerly before reading rates.');
        $this->assertLessThan($readIndex, $firstClearIndex, 'Disk cache must be cleared before reading rates.');
        $this->assertLessThan($readIndex, $firstDispatchIndex, 'In-memory cache event must fire before reading rates.');
    }

    public function testR17F2CurrencyRateAndDatabasePopulatorPreservePrecisionAndAvoidScientificNotation(): void
    {
        $makeConverter = function (array $currencyList, string $base, string $default, array $rates): CurrencyRate {
            $config = $this->createMock(ConfigDataProvider::class);
            $config->method('getCurrencyList')->willReturn($currencyList);
            $config->method('getBaseCurrency')->willReturn($base);
            $config->method('getDefaultCurrency')->willReturn($default);
            $config->method('getCurrencyRates')->willReturn(Rates::fromAssoc($rates, $base));

            return new CurrencyRate($config);
        };

        // 1. IDR -> USD (16000) -> EUR (17280): exact ratio is 17280 / 16000 = 1.08 (not 1.0368 from 5-decimal reciprocal).
        $convIdr = $makeConverter(['IDR', 'USD', 'EUR'], 'IDR', 'USD', ['USD' => 16000.0, 'EUR' => 17280.0]);
        $this->assertSame('1.08', $convIdr->convert("'EUR'"));
        $this->assertSame('0.0000625', $convIdr->convert("'IDR'"));
        $this->assertStringNotContainsString('E', strtoupper($convIdr->convert("'IDR'")));

        // 2. IRR -> USD (250000) -> EUR (270000): exact ratio is 1.08 (not 0 from round(1/250000, 5)).
        $convIrr = $makeConverter(['IRR', 'USD', 'EUR'], 'IRR', 'USD', ['USD' => 250000.0, 'EUR' => 270000.0]);
        $this->assertSame('1.08', $convIrr->convert("'EUR'"));
        $this->assertSame('0.000004', $convIrr->convert("'IRR'"));

        // 3. USD -> BTC (90000) -> EUR (1.08): exact ratio is 0.000012 (not 1.0E-5 scientific notation).
        $convBtc = $makeConverter(['USD', 'BTC', 'EUR'], 'USD', 'BTC', ['BTC' => 90000.0, 'EUR' => 1.08]);
        $this->assertSame('0.000012', $convBtc->convert("'EUR'"));
        $this->assertStringNotContainsString('E', strtoupper($convBtc->convert("'EUR'")));

        // 4. Same-base small rate USD -> VND (0.00004): must emit plain decimal '0.00004', never '4.0E-5'.
        $convVnd = $makeConverter(['USD', 'VND'], 'USD', 'USD', ['VND' => 0.00004]);
        $this->assertSame('0.00004', $convVnd->convert("'VND'"));
        $this->assertStringNotContainsString('E', strtoupper($convVnd->convert("'VND'")));

        // 5. DatabasePopulator twin: IDR/IRR cross-currency exchange rates must not lose precision or zero out.
        $runPopulator = function (string $base, string $default, array $currencyList, array $entryRates): array {
            $inserted = [];

            $deleteBuilder = $this->createMock(DeleteBuilder::class);
            $deleteBuilder->method('from')->willReturnSelf();
            $deleteBuilder->method('build')->willReturn($this->createMock(Delete::class));

            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->method('delete')->willReturn($deleteBuilder);

            $queryExecutor = $this->createMock(QueryExecutor::class);
            $queryExecutor->expects($this->once())->method('execute');

            $txManager = $this->createMock(TransactionManager::class);
            $txManager->expects($this->once())->method('run')->willReturnCallback(static function (callable $fn): void {
                $fn();
            });

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($txManager);
            $em->method('getQueryBuilder')->willReturn($queryBuilder);
            $em->method('getQueryExecutor')->willReturn($queryExecutor);
            $em->method('createEntity')->willReturnCallback(
                function (string $entityType, array $data) use (&$inserted): Currency {
                    $inserted[$data['id']] = $data[Currency::FIELD_RATE];

                    return $this->createMock(Currency::class);
                }
            );

            $config = $this->createMock(ConfigDataProvider::class);
            $config->method('getBaseCurrency')->willReturn($base);
            $config->method('getDefaultCurrency')->willReturn($default);
            $config->method('getCurrencyList')->willReturn($currencyList);

            $provider = $this->createMock(RateEntryProvider::class);
            $provider->method('getRate')->willReturnCallback(
                static fn (string $code): ?string => $entryRates[$code] ?? null
            );

            (new DatabasePopulator($em, $config, $provider))->process();

            return $inserted;
        };

        $popIdr = $runPopulator('IDR', 'USD', ['IDR', 'USD', 'EUR'], ['IDR' => '1', 'USD' => '16000', 'EUR' => '17280']);
        $this->assertSame(1.0, $popIdr['USD']);
        $this->assertEqualsWithDelta(1.08, $popIdr['EUR'], 1e-12, 'DatabasePopulator must not corrupt IDR->USD->EUR to 1.08864.');
        $this->assertEqualsWithDelta(0.0000625, $popIdr['IDR'], 1e-12);

        $popIrr = $runPopulator('IRR', 'USD', ['IRR', 'USD', 'EUR'], ['IRR' => '1', 'USD' => '2500000', 'EUR' => '2700000']);
        $this->assertSame(1.0, $popIrr['USD']);
        $this->assertEqualsWithDelta(1.08, $popIrr['EUR'], 1e-12, 'DatabasePopulator must not zero out IRR->USD->EUR.');
        $this->assertEqualsWithDelta(0.0000004, $popIrr['IRR'], 1e-12);

        // 6. R17-F2 R1 blocker #1: missing currency in $rates when default != base must use 1 / defaultRate (matching DatabasePopulator/Converter).
        $convMissing = $makeConverter(['IDR', 'USD', 'GBP'], 'IDR', 'USD', ['USD' => 16000.0]);
        $this->assertSame('0.0000625', $convMissing->convert("'GBP'"));
        $this->assertSame('0.0000625', $convMissing->convert("'IDR'"));

        // 7. R17-F2 R1 blocker #2: extreme cross-rates within RateService bounds (and programmatic 1e-10/1e11) must NOT zero out at scale 14.
        $convExtreme = $makeConverter(['USD', 'BIG', 'SML', 'TNY'], 'USD', 'BIG', [
            'BIG' => 1e11,
            'SML' => 0.0001,
            'TNY' => 1e-10,
        ]);
        $this->assertSame('0.000000000000001', $convExtreme->convert("'SML'"));
        $this->assertSame('0.000000000000000000001', $convExtreme->convert("'TNY'"));

        $convSigFigs = $makeConverter(['USD', 'BIG'], 'USD', 'BIG', ['BIG' => 1.23456789e11]);
        $this->assertStringStartsWith('0.0000000000081000000737', $convSigFigs->convert("'USD'"));

        $popExtreme = $runPopulator('USD', 'BIG', ['USD', 'BIG', 'SML', 'TNY'], [
            'USD' => '1',
            'BIG' => '100000000000',
            'SML' => '0.0001',
            'TNY' => '1e-10',
        ]);
        $this->assertEqualsWithDelta(1e-15, $popExtreme['SML'], 1e-26);
        $this->assertEqualsWithDelta(1e-21, $popExtreme['TNY'], 1e-30);

        // 8. DatabasePopulator normalizePositiveRate adversarial inputs (NAN, INF, 1e-7, 1e309, 1e-400, whitespace, invalid, missing default).
        $popAdv = $runPopulator(
            'USD',
            'USD',
            ['USD', 'NAN', 'INF', 'SCI', 'OVF', 'UND', 'WSP', 'BAD', 'NUL'],
            [
                'USD' => '1',
                'NAN' => 'NAN',
                'INF' => 'INF',
                'SCI' => '1e-7',
                'OVF' => '1e309',
                'UND' => '1e-400',
                'WSP' => '  1.5  ',
                'BAD' => 'abc',
                'NUL' => null,
            ]
        );
        $this->assertSame(1.0, $popAdv['USD']);
        $this->assertSame(0.0, $popAdv['NAN']);
        $this->assertSame(0.0, $popAdv['INF']);
        $this->assertEqualsWithDelta(1e-7, $popAdv['SCI'], 1e-18);
        $this->assertSame(0.0, $popAdv['OVF']);
        $this->assertSame(0.0, $popAdv['UND']);
        $this->assertSame(1.5, $popAdv['WSP']);
        $this->assertSame(0.0, $popAdv['BAD']);
        $this->assertSame(1.0, $popAdv['NUL']);

        // Missing default currency entry in exchange mode zeroes others while keeping default = 1.0.
        $popMissingDefault = $runPopulator('EUR', 'USD', ['EUR', 'GBP'], ['EUR' => '1', 'GBP' => '1.2']);
        $this->assertSame(1.0, $popMissingDefault['USD']);
        $this->assertSame(0.0, $popMissingDefault['EUR']);
        $this->assertSame(0.0, $popMissingDefault['GBP']);
    }
}
