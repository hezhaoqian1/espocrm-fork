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

use Espo\Core\Field\Currency;
use Espo\Core\Field\Currency\CurrencyAttributeExtractor;
use Espo\Core\Field\Currency\CurrencyFactory;

use Espo\ORM\Defs;
use Espo\ORM\Defs\DefsData;
use Espo\ORM\Entity;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;

use PHPUnit\Framework\TestCase;
use InvalidArgumentException;

class CurrencyTest extends TestCase
{
    public function testValue1()
    {
        $value = Currency::create(2.0, 'USD');

        $this->assertEquals(2.0, $value->getAmount());
        $this->assertEquals('USD', $value->getCode());
    }

    public function testValue()
    {
        $value = Currency::create(0.5, 'USD');

        $this->assertEquals('0.5', $value->getAmountAsString());
        $this->assertEquals('USD', $value->getCode());
    }

    public function testAdd()
    {
        $value = (new Currency(2.0, 'USD'))->add(
            new Currency(1.0, 'USD')
        );

        $this->assertEquals(3.0, $value->getAmount());
        $this->assertEquals('USD', $value->getCode());
    }

    public function testSubtract()
    {
        $value = (new Currency(2.0, 'USD'))->subtract(
            new Currency(3.0, 'USD')
        );

        $this->assertEquals(-1.0, $value->getAmount());
        $this->assertEquals('USD', $value->getCode());
    }

    public function testMultiply1()
    {
        $value = (new Currency(2.0, 'USD'))->multiply(3.0);

        $this->assertEquals(6.0, $value->getAmount());
        $this->assertEquals('USD', $value->getCode());
    }

    public function testMultiply2()
    {
        $value = (new Currency(2.0, 'USD'))->multiply(0.5);

        $this->assertEquals('1.00000000000000', $value->getAmountAsString());
        $this->assertEquals('USD', $value->getCode());
    }

    public function testDivide1()
    {
        $value = (new Currency(6.0, 'USD'))->divide(3.0);

        $this->assertEquals(2.0, $value->getAmount());
        $this->assertEquals('USD', $value->getCode());
    }

    public function testDivide2()
    {
        $value = (new Currency(6.0, 'USD'))->divide(0.5);

        $this->assertEquals('12.00000000000000', $value->getAmount());
        $this->assertEquals('USD', $value->getCode());
    }

    public function testRound1()
    {
        $value = (new Currency(2.306, 'USD'))->round(2);

        $this->assertEquals(2.31, $value->getAmount());
        $this->assertEquals('USD', $value->getCode());
    }

    public function testRound2()
    {
        $value = (new Currency(2.306, 'USD'))->round(4);

        $this->assertEquals(2.306, $value->getAmount());
    }

    public function testRound3()
    {
        $value = (new Currency(2.306, 'USD'))->round(0);

        $this->assertEquals(2, $value->getAmount());
    }

    public function testRound4()
    {
        $value = (new Currency(-2.306, 'USD'))->round(2);

        $this->assertEquals(-2.31, $value->getAmount());
    }

    public function testRound5()
    {
        $value = (new Currency(-2.5, 'USD'))->round(0);

        $this->assertEquals(-3, $value->getAmount());
    }

    public function testBadAdd()
    {
        $this->expectException(InvalidArgumentException::class);

        (new Currency(2.0, 'USD'))->add(
            new Currency(1.0, 'EUR')
        );
    }

    public function testGetBadCode()
    {
        $this->expectException(InvalidArgumentException::class);

        new Currency(2.0, '');
    }

    public function testCreateFromEntity()
    {
        $entity = $this->createMock(Entity::class);

        $entity
            ->expects($this->any())
            ->method('get')
            ->willReturnMap([
                ['test', 10.0],
                ['testCurrency', 'USD'],
            ]);

        $entity
            ->expects($this->any())
            ->method('has')
            ->willReturnMap([
                ['test', true],
                ['testCurrency', true],
            ]);

        $factory = new CurrencyFactory();

        $value = $factory->createFromEntity($entity, 'test');

        $this->assertEquals(10.0, $value->getAmount());
        $this->assertEquals('USD', $value->getCode());
    }

    public function testCreatableFromEntityTrue()
    {
        $entity = $this->createMock(Entity::class);

        $entity
            ->expects($this->any())
            ->method('get')
            ->willReturnMap([
                ['test', 5],
                ['testCurrency', 'USD'],
            ]);

        $factory = new CurrencyFactory();

        $this->assertTrue(
            $factory->isCreatableFromEntity($entity, 'test')
        );
    }

    public function testCreatableFromEntityFalse()
    {
        $entity = $this->createMock(Entity::class);

        $entity
            ->expects($this->any())
            ->method('get')
            ->willReturnMap([
                ['test', 5.0],
                ['testCurrency', null],
            ]);

        $factory = new CurrencyFactory();

        $this->assertFalse(
            $factory->isCreatableFromEntity($entity, 'test')
        );
    }

    public function testCompare1(): void
    {
        $this->assertEquals(
            1,
            Currency::create(2.0, 'USD')
                ->compare(
                    Currency::create(1.0, 'USD')
                )
        );
    }

    public function testCompare2(): void
    {
        $this->assertEquals(
            0,
            Currency::create(2.1, 'USD')
                ->compare(
                    Currency::create(2.1, 'USD')
                )
        );
    }

    public function testCompare3(): void
    {
        $this->assertEquals(
            -1,
            Currency::create(2.1, 'USD')
                ->compare(
                    Currency::create(3.1, 'USD')
                )
        );
    }

    public function testCompare4(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Currency::create(2.1, 'EUR')
            ->compare(
                Currency::create(2.1, 'USD')
            );
    }

    public function testIsNegative1(): void
    {
        $this->assertTrue(Currency::create(-1.0, 'USD')->isNegative());
    }

    public function testIsNegative2(): void
    {
        $this->assertFalse(Currency::create(1.0, 'USD')->isNegative());
    }

    public function testIsNegative3(): void
    {
        $this->assertFalse(Currency::create(0.0, 'USD')->isNegative());
    }

    public function testCurrencyAttributeExtractorUsesStringForDecimalAttribute(): void
    {
        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn([
            'Opportunity' => [
                'attributes' => [
                    'amount' => [
                        'type' => 'float',
                    ],
                    'amountCurrency' => [
                        'type' => 'varchar',
                    ],
                    'preciseAmount' => [
                        'type' => 'varchar',
                        'dbType' => 'decimal',
                        'precision' => 20,
                        'scale' => 6,
                    ],
                    'preciseAmountCurrency' => [
                        'type' => 'varchar',
                    ],
                ],
                'relations' => [],
                'fields' => [
                    'amount' => [
                        'type' => 'currency',
                    ],
                    'preciseAmount' => [
                        'type' => 'currency',
                        'decimal' => true,
                    ],
                ],
            ],
        ]);

        $defs = new Defs(new DefsData(new OrmMetadata($provider)));
        $extractor = new CurrencyAttributeExtractor('Opportunity', $defs);

        // Decimal currency attribute (AttributeType::VARCHAR) must preserve exact string without float round-trip.
        $smallExtracted = $extractor->extract(Currency::create('0.000039', 'USD'), 'preciseAmount');
        $this->assertSame('0.000039', $smallExtracted->preciseAmount);
        $this->assertSame('USD', $smallExtracted->preciseAmountCurrency);

        $highPrecExtracted = $extractor->extract(Currency::create('12345678901234.5678', 'USD'), 'preciseAmount');
        $this->assertSame('12345678901234.5678', $highPrecExtracted->preciseAmount);

        // Positive BC control: float currency attribute must continue extracting float.
        $floatExtracted = $extractor->extract(Currency::create('10.5', 'USD'), 'amount');
        $this->assertSame(10.5, $floatExtracted->amount);
        $this->assertSame('USD', $floatExtracted->amountCurrency);
    }

    public function testCurrencyTypeRawCheckValidRejectsExtremeExponentAndNonFiniteValues(): void
    {
        $config = $this->createMock(\Espo\Core\Utils\Config::class);
        $validator = new \Espo\Classes\FieldValidators\CurrencyType($config);

        foreach (['1e+1001', ' 1e+1001 ', '-1e+1001', '1e-1001', '1E+999999', '1e-9223372036854775808', INF, -INF, NAN] as $invalid) {
            $this->assertFalse(
                $validator->rawCheckValid((object) ['preciseAmount' => $invalid], 'preciseAmount'),
                'AUDIT3-F1: CurrencyType::rawCheckValid() must reject extreme-exponent/non-finite value.'
            );
        }

        // Positive BC controls: null, empty string, plain numbers, normal scientific notation, and zero-mantissa.
        foreach ([null, '', 0, '0', '123.45', '-99.5', '3.9e-5', '1e+5', 3.9E-5, '0e+1001', '-0.0e-1001'] as $valid) {
            $this->assertTrue(
                $validator->rawCheckValid((object) ['preciseAmount' => $valid], 'preciseAmount'),
                'AUDIT3-F1 BC: CurrencyType::rawCheckValid() must accept valid currency input.'
            );
        }

        // Non-finite floats on float-backed currency fields must fail checkValid() both WITH and WITHOUT *Currency set (LeadCapture path).
        foreach ([INF, -INF, NAN] as $nonFinite) {
            foreach ([true, false] as $hasCurrency) {
                $floatEntity = $this->createMock(\Espo\ORM\Entity::class);
                $floatEntity->method('has')->willReturnCallback(
                    static fn (string $attr): bool => $attr === 'amount' || ($hasCurrency && $attr === 'amountCurrency')
                );
                $floatEntity->method('getAttributeType')->willReturn(\Espo\ORM\Entity::FLOAT);
                $floatEntity->method('get')->willReturnCallback(
                    static fn (string $attr): mixed => match ($attr) {
                        'amount' => $nonFinite,
                        'amountCurrency' => $hasCurrency ? 'USD' : null,
                        default => null,
                    }
                );
                $this->assertFalse(
                    $validator->checkValid($floatEntity, 'amount'),
                    'AUDIT3-F1 R2: checkValid() must reject non-finite float even when amountCurrency is unset.'
                );
            }
        }

        // checkInPermittedRange() must enforce DECIMAL(precision, scale) bounds even when *Currency is unset (LeadCapture path)
        // and reject negative extreme values without multiply(-1) overflow.
        $makeDecimalEntity = static function (string $val, bool $hasCurrency): \Espo\ORM\BaseEntity {
            $e = new \Espo\ORM\BaseEntity('Opportunity', [
                'attributes' => [
                    'preciseAmount' => [
                        'type' => \Espo\ORM\Entity::VARCHAR,
                        'dbType' => \Doctrine\DBAL\Types\Types::DECIMAL,
                        'precision' => 13,
                        'scale' => 4,
                    ],
                    'preciseAmountCurrency' => [
                        'type' => \Espo\ORM\Entity::VARCHAR,
                    ],
                ],
            ]);
            $e->set('preciseAmount', $val);
            if ($hasCurrency) {
                $e->set('preciseAmountCurrency', 'USD');
            }
            return $e;
        };

        $this->assertFalse($validator->checkInPermittedRange($makeDecimalEntity('1e+1000', false), 'preciseAmount'));
        $this->assertFalse($validator->checkInPermittedRange($makeDecimalEntity('-1e+1000', false), 'preciseAmount'));
        $this->assertFalse($validator->checkInPermittedRange($makeDecimalEntity('1000000000.0000', false), 'preciseAmount'));
        $this->assertFalse($validator->checkInPermittedRange($makeDecimalEntity('-1000000000.0000', true), 'preciseAmount'));
        $this->assertTrue($validator->checkInPermittedRange($makeDecimalEntity('999999999.9999', false), 'preciseAmount'));
        $this->assertTrue($validator->checkInPermittedRange($makeDecimalEntity('-999999999.9999', true), 'preciseAmount'));

        // CalculatorUtil::normalizeNumericString() parity for zero-mantissa extreme exponent.
        $this->assertSame('0', \Espo\Core\Currency\CalculatorUtil::normalizeNumericString('0e+1001'));
        $this->assertSame('0', \Espo\Core\Currency\CalculatorUtil::normalizeNumericString('-0.0e-1001'));
    }

    public function testCalculatorUtilComparePreservesArbitraryDecimalPrecision(): void
    {
        // R7-F3: compare() must not truncate past scale 14 or lose precision via float fallback.
        $this->assertSame(1, \Espo\Core\Currency\CalculatorUtil::compare('0.000000000000001', '0'));
        $this->assertSame(-1, \Espo\Core\Currency\CalculatorUtil::compare('-0.000000000000001', '0'));
        $this->assertSame(1, \Espo\Core\Currency\CalculatorUtil::compare('1e-20', '1e-21'));
        $this->assertSame(-1, \Espo\Core\Currency\CalculatorUtil::compare('-1e-20', '-1e-21'));
        $this->assertSame(1, \Espo\Core\Currency\CalculatorUtil::compare('9999.99999999999999999', '9999.9999999999999999'));
        $this->assertSame(-1, \Espo\Core\Currency\CalculatorUtil::compare('-9999.99999999999999999', '-9999.9999999999999999'));
        $this->assertSame(0, \Espo\Core\Currency\CalculatorUtil::compare('9999.9999999999999999000', '9999.9999999999999999'));
        $this->assertSame(0, \Espo\Core\Currency\CalculatorUtil::compare('-0.0000000000000000', '0'));
        $this->assertSame(1, \Espo\Core\Currency\CalculatorUtil::compare('9007199254740993', '9007199254740992'));
        $this->assertSame(1, \Espo\Core\Currency\CalculatorUtil::compare('1e+500', '1e+499'));
        $this->assertSame(-1, \Espo\Core\Currency\CalculatorUtil::compare('-1e+500', '-1e+499'));

        // CurrencyType::checkInPermittedRange() on DECIMAL(20, 16) must reject 17-digit overflow above 9999.9999999999999999.
        $config = $this->createMock(\Espo\Core\Utils\Config::class);
        $validator = new \Espo\Classes\FieldValidators\CurrencyType($config);

        $makeHighScaleEntity = static function (string $val): \Espo\ORM\BaseEntity {
            $e = new \Espo\ORM\BaseEntity('Opportunity', [
                'attributes' => [
                    'microAmount' => [
                        'type' => \Espo\ORM\Entity::VARCHAR,
                        'dbType' => \Doctrine\DBAL\Types\Types::DECIMAL,
                        'precision' => 20,
                        'scale' => 16,
                    ],
                ],
            ]);
            $e->set('microAmount', $val);

            return $e;
        };

        $this->assertFalse(
            $validator->checkInPermittedRange($makeHighScaleEntity('9999.99999999999999999'), 'microAmount'),
            'R7-F3: DECIMAL(20,16) value exceeding 9999.9999999999999999 past scale 14 must be rejected.'
        );
        $this->assertFalse(
            $validator->checkInPermittedRange($makeHighScaleEntity('-9999.99999999999999999'), 'microAmount'),
            'R7-F3: Negative DECIMAL(20,16) overflow past scale 14 must be rejected.'
        );
        $this->assertTrue(
            $validator->checkInPermittedRange($makeHighScaleEntity('9999.9999999999999999'), 'microAmount')
        );
        $this->assertTrue(
            $validator->checkInPermittedRange($makeHighScaleEntity('-9999.9999999999999999'), 'microAmount')
        );
    }

    public function testR18F2CurrencyFloatToStringIsLocaleIndependentAndRejectsNonFiniteAndInvalidValues(): void
    {
        // 1. Reject non-finite floats (INF, -INF, NAN) and invalid strings.
        foreach ([INF, -INF, NAN, 'INF', 'NaN', '12,5', 'abc', ''] as $badAmount) {
            $threw = false;
            try {
                Currency::create($badAmount, 'USD');
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            $this->assertTrue($threw, 'R18-F2: Currency::create() must reject non-finite or invalid numeric amount.');
        }

        // 2. Tiny floats must not collapse to '-0' or '0'; -0.0 maps to '0'.
        $this->assertSame('0', Currency::create(-0.0, 'USD')->getAmountAsString());
        $this->assertSame('0.000000000000001', Currency::create(1e-15, 'USD')->getAmountAsString());
        $this->assertSame('-0.0000000000000001', Currency::create(-1e-16, 'USD')->getAmountAsString());
        $this->assertSame('0.00001', Currency::create('1e-5', 'USD')->getAmountAsString());

        // 3. Locale-independent float formatting under comma-decimal LC_NUMERIC (if installed on OS).
        $prevLocale = setlocale(LC_NUMERIC, '0');
        try {
            $commaLocale = setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'German_Germany.1252', 'fr_FR.UTF-8', 'French_France.1252');
            if ($commaLocale !== false) {
                $val = Currency::create(12.5, 'USD');
                $this->assertSame('12.5', $val->getAmountAsString());
                $this->assertSame('15.00000000000000', $val->add(Currency::create(2.5, 'USD'))->getAmountAsString());
                $this->assertSame('25.00000000000000', $val->multiply(2.0)->getAmountAsString());
            }
        } finally {
            if (is_string($prevLocale)) {
                setlocale(LC_NUMERIC, $prevLocale);
            }
        }
    }
}
