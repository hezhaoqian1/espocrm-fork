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
}
