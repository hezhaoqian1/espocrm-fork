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

namespace tests\unit\Espo\Core\Field\Currency;

use Espo\Core\{
    Field\Currency,
    Currency\CalculatorUtil,
    Currency\Converter as CurrencyConverter,
    Currency\ConfigDataProvider as CurrencyConfigDataProvider,
    Currency\Rates as CurrencyRates,
};
use InvalidArgumentException;
use ReflectionMethod;

class CurrencyConverterTest extends \PHPUnit\Framework\TestCase
{
    public function testConvert1()
    {
        $currencyConfigDataProvider = $this->createMock(CurrencyConfigDataProvider::class);

        $currencyConfigDataProvider
            ->expects($this->any())
            ->method('hasCurrency')
            ->with('EUR')
            ->willReturn(true);

        $currencyConfigDataProvider
            ->expects($this->any())
            ->method('getCurrencyRate')
            ->willReturnMap([
                ['USD', 1.0],
                ['EUR', 1.2],
            ]);

        $value = new Currency(2.0, 'USD');

        $converter = new CurrencyConverter($currencyConfigDataProvider);

        $convertedValue = $converter->convert($value, 'EUR');

        $this->assertEquals('EUR', $convertedValue->getCode());

        $this->assertEquals(round(2.0 / 1.2, 10), round($convertedValue->getAmount(), 10));
    }

    public function testConvert2()
    {
        $currencyConfigDataProvider = $this->createMock(CurrencyConfigDataProvider::class);

        $currencyConfigDataProvider
            ->expects($this->any())
            ->method('hasCurrency')
            ->with('EUR')
            ->willReturn(true);

        $currencyConfigDataProvider
            ->expects($this->any())
            ->method('getCurrencyRate')
            ->willReturnMap([
                ['USD', 1.0],
                ['EUR', 1.2],
                ['UAH', 0.035],
            ]);

        $value = new Currency(2.0, 'UAH');

        $converter = new CurrencyConverter($currencyConfigDataProvider);

        $convertedValue = $converter->convert($value, 'EUR');

        $this->assertEquals('EUR', $convertedValue->getCode());

        $this->assertEquals(round(2.0 * 0.035 / 1.2, 10), round($convertedValue->getAmount(), 10));
    }

    public function testConvertToDefault()
    {
        $currencyConfigDataProvider = $this->createMock(CurrencyConfigDataProvider::class);

        $currencyConfigDataProvider
            ->expects($this->any())
            ->method('getDefaultCurrency')
            ->willReturn('USD');

        $currencyConfigDataProvider
            ->expects($this->any())
            ->method('hasCurrency')
            ->with('USD')
            ->willReturn(true);

        $currencyConfigDataProvider
            ->expects($this->any())
            ->method('getCurrencyRate')
            ->willReturnMap([
                ['USD', 1.0],
                ['EUR', 1.2],
            ]);

        $value = new Currency(2.0, 'EUR');

        $converter = new CurrencyConverter($currencyConfigDataProvider);

        $convertedValue = $converter->convertToDefault($value);

        $this->assertEquals('USD', $convertedValue->getCode());

        $this->assertEquals(round(2.0 * 1.2, 10), round($convertedValue->getAmount(), 10));
    }

    public function testConvertWithRates()
    {
        $currencyConfigDataProvider = $this->createMock(CurrencyConfigDataProvider::class);

        $rates = CurrencyRates::fromAssoc([
            'USD' => 1.0,
            'EUR' => 1.2,
            'UAH' => 0.035,
        ]);

        $value = new Currency(2.0, 'UAH');

        $converter = new CurrencyConverter($currencyConfigDataProvider);

        $convertedValue = $converter->convertWithRates($value, 'EUR', $rates);

        $this->assertEquals('EUR', $convertedValue->getCode());

        $this->assertEquals(round(2.0 * 0.035 / 1.2, 10), round($convertedValue->getAmount(), 10));
    }

    public function testConvertSmallScientificNotationRates(): void
    {
        $currencyConfigDataProvider = $this->createMock(CurrencyConfigDataProvider::class);

        $currencyConfigDataProvider
            ->method('hasCurrency')
            ->willReturn(true);

        $currencyConfigDataProvider
            ->method('getCurrencyRate')
            ->willReturnMap([
                ['USD', 1.0],
                ['VND', 0.000039],
                ['IDR', 0.000062],
                ['BTC', 1e-8],
                ['ETH', 1e-7],
            ]);

        $converter = new CurrencyConverter($currencyConfigDataProvider);

        // 1,000,000 VND @ 0.000039 (PHP stringifies float as '3.9E-5') -> 39.0 USD.
        $vndToUsd = $converter->convert(Currency::create('1000000', 'VND'), 'USD');
        $this->assertSame('USD', $vndToUsd->getCode());
        $this->assertEquals(39.0, round($vndToUsd->getAmount(), 6));

        // 39 USD -> 1,000,000 VND.
        $usdToVnd = $converter->convert(Currency::create('39', 'USD'), 'VND');
        $this->assertSame('VND', $usdToVnd->getCode());
        $this->assertEquals(1000000.0, round($usdToVnd->getAmount(), 2));

        // Cross-conversion between two scientific-notation currencies (VND -> IDR).
        $rates = CurrencyRates::fromAssoc([
            'USD' => 1.0,
            'VND' => 0.000039,
            'IDR' => 0.000062,
            'BTC' => 1e-8,
            'ETH' => 1e-7,
        ], 'USD');

        $vndToIdr = $converter->convertWithRates(Currency::create('62000', 'VND'), 'IDR', $rates);
        $this->assertSame('IDR', $vndToIdr->getCode());
        $this->assertEquals(39000.0, round($vndToIdr->getAmount(), 4));

        // True sub-1e-14 intermediate product (1e-7 * 1e-8 = 1e-15, which truncates to 0 at fixed scale 14)
        // must NOT underflow when converting between two tiny-rate currencies.
        $tinyToTiny = $converter->convertWithRates(Currency::create('0.0000001', 'BTC'), 'ETH', $rates);
        $this->assertSame('ETH', $tinyToTiny->getCode());
        $this->assertSame('0.00000001000000', $tinyToTiny->getAmountAsString());
        $this->assertEquals(0.00000001, round($tinyToTiny->getAmount(), 10));
    }

    public function testCalculatorUtilEdgeCases(): void
    {
        // Scale 0 must preserve significant integer zeros (both bcmath and non-bcmath floatToString fallback).
        $this->assertSame('100', CalculatorUtil::multiply('10', '10', 0));
        $this->assertSame('1000', CalculatorUtil::divide('2000', '2', 0));

        $floatToString = new ReflectionMethod(CalculatorUtil::class, 'floatToString');
        $this->assertSame('100', $floatToString->invoke(null, 100.0, 0));
        $this->assertSame('1000', $floatToString->invoke(null, 1000.0, 0));
        $this->assertSame('250', $floatToString->invoke(null, 250.0, 0));
        $this->assertSame('1.5', $floatToString->invoke(null, 1.5, 14));
        $this->assertSame('0', $floatToString->invoke(null, -0.0, 14));

        // Form-feed whitespace (\f) must be stripped cleanly without PHP 8.4 bcmath ValueError.
        $this->assertSame('3.00000000000000', CalculatorUtil::add("\f1.5", "1.5\f"));
        $this->assertSame(0, CalculatorUtil::compare("\f2.5\f", '2.5'));

        // All negative-zero forms must normalize to '0'.
        foreach (['-0', '-0.0', '-0.00', '-0.000', '-0.', '-.0', '-0e-5'] as $negZero) {
            $this->assertSame('0', CalculatorUtil::normalizeNumericString($negZero));
        }

        // NUL bytes, trailing newline injection, non-finite floats, and huge exponents must be rejected.
        foreach (["\01.5", "1.5\0", "1.5\x00", "1e1001", "1e-1001", "1e999999999999999999999", "0x10", "abc"] as $bad) {
            try {
                CalculatorUtil::normalizeNumericString($bad);
                $this->fail('Expected InvalidArgumentException for operand: ' . bin2hex($bad));
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        foreach ([INF, -INF, NAN] as $nonFinite) {
            try {
                CalculatorUtil::floatToDecimalString($nonFinite);
                $this->fail('Expected InvalidArgumentException for non-finite float.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testConvertRejectsZeroNegativeAndNonFiniteRates(): void
    {
        $currencyConfigDataProvider = $this->createMock(CurrencyConfigDataProvider::class);
        $converter = new CurrencyConverter($currencyConfigDataProvider);

        foreach ([0.0, -1.2, INF, -INF, NAN] as $badRate) {
            $ratesBadSource = CurrencyRates::fromAssoc([
                'USD' => 1.0,
                'EUR' => $badRate,
            ], 'USD');

            try {
                $converter->convertWithRates(Currency::create('100', 'EUR'), 'USD', $ratesBadSource);
                $this->fail('Expected RuntimeException for invalid source rate: ' . var_export($badRate, true));
            } catch (\RuntimeException $e) {
                $this->assertNotEmpty($e->getMessage());
            }

            try {
                $converter->convertWithRates(Currency::create('100', 'USD'), 'EUR', $ratesBadSource);
                $this->fail('Expected RuntimeException for invalid target rate: ' . var_export($badRate, true));
            } catch (\RuntimeException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }
}
