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

namespace tests\unit\Espo\Core\Action;

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Action\ActionFactory;
use Espo\Core\Action\Actions\ConvertCurrency;
use Espo\Core\Action\Actions\Merge;
use Espo\Core\Action\Actions\Merge\Merger;
use Espo\Core\Action\Api\PostProcess;
use Espo\Core\Action\Data;
use Espo\Core\Action\Params;
use Espo\Core\Action\Service;
use Espo\Core\Api\Request;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfigDataProvider;
use Espo\Core\Currency\Rates as CurrencyRates;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\DeleteResult;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateResult;
use Espo\Core\Utils\Metadata;
use Espo\Entities\EmailAddress;
use Espo\Entities\Note;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\RelationType;
use Espo\Tools\Currency\Conversion\EntityConverter;
use Espo\Tools\Currency\Conversion\EntityConverterFactory;
use PHPUnit\Framework\TestCase;

class ActionSecurityTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Core\Action\Api\PostProcess
    // -------------------------------------------------------------------------

    public function testPostProcessRejectsNonStringUntrimmedAndNonObjectPayloadsWithBadRequest(): void
    {
        $service = $this->createMock(Service::class);
        $service->expects($this->never())->method('process');

        $action = new PostProcess($service);

        $invalidBodies = [
            (object) ['entityType' => ['Account'], 'action' => 'merge', 'id' => '1', 'data' => (object) []],
            (object) ['entityType' => ' Account ', 'action' => 'merge', 'id' => '1', 'data' => (object) []],
            (object) ['entityType' => 'Account', 'action' => ['merge'], 'id' => '1', 'data' => (object) []],
            (object) ['entityType' => 'Account', 'action' => ' merge ', 'id' => '1', 'data' => (object) []],
            (object) ['entityType' => 'Account', 'action' => 'merge', 'id' => 123, 'data' => (object) []],
            (object) ['entityType' => 'Account', 'action' => 'merge', 'id' => ' 1 ', 'data' => (object) []],
            (object) ['entityType' => 'Account', 'action' => 'merge', 'id' => '1', 'data' => ['not-an-object']],
            (object) ['entityType' => 'Account', 'action' => 'merge', 'id' => '1', 'data' => 'scalar'],
        ];

        foreach ($invalidBodies as $idx => $body) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            $caught = false;

            try {
                $action->process($request);
            } catch (BadRequest) {
                $caught = true;
            }

            $this->assertTrue($caught, "Expected BadRequest for PostProcess payload #{$idx}.");
        }
    }

    // -------------------------------------------------------------------------
    // Core\Action\Service
    // -------------------------------------------------------------------------

    public function testServiceHandlesNotImplementedScopeAclAsForbiddenSilent(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willThrowException(new NotImplemented('No scope'));
        $acl->method('tryCheck')->with('UnknownScope')->willReturn(false);

        $factory = $this->createMock(ActionFactory::class);
        $factory->expects($this->never())->method('create');

        $service = new Service($factory, $acl, $this->createMock(ServiceContainer::class));

        $this->expectException(ForbiddenSilent::class);

        $service->process('UnknownScope', 'merge', 'id-1', (object) []);
    }

    public function testServiceRejectsEmptyAndUntrimmedArgumentsWithBadRequest(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('tryCheck');

        $factory = $this->createMock(ActionFactory::class);
        $factory->expects($this->never())->method('create');

        $service = new Service($factory, $acl, $this->createMock(ServiceContainer::class));

        $cases = [
            ['', 'merge', 'id-1'],
            [' Account ', 'merge', 'id-1'],
            ['Account', '', 'id-1'],
            ['Account', ' merge ', 'id-1'],
            ['Account', 'merge', ''],
            ['Account', 'merge', ' id-1 '],
        ];

        foreach ($cases as $idx => [$entityType, $actionName, $id]) {
            $caught = false;
            try {
                $service->process($entityType, $actionName, $id, (object) []);
            } catch (BadRequest) {
                $caught = true;
            }

            $this->assertTrue($caught, "Expected BadRequest for Service::process invalid args #{$idx}.");
        }
    }

    // -------------------------------------------------------------------------
    // Core\Action\Actions\ConvertCurrency
    // -------------------------------------------------------------------------

    public function testConvertCurrencyRejectsUnconfiguredNon3CharScientificAndNonObjectRates(): void
    {
        $configDataProvider = $this->createMock(CurrencyConfigDataProvider::class);
        $configDataProvider->method('getBaseCurrency')->willReturn('USD');
        $configDataProvider->method('hasCurrency')->willReturnCallback(
            static fn (string $c): bool => in_array($c, ['USD', 'EUR', 'GBP'], true)
        );
        $configDataProvider->method('getCurrencyRates')->willReturn(
            CurrencyRates::fromAssoc(['USD' => 1.0, 'EUR' => 1.1, 'GBP' => 1.25], 'USD')
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->expects($this->never())->method('getEntityById');
        $em->expects($this->never())->method('saveEntity');

        $action = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $acl,
            $em,
            $this->createMock(Metadata::class),
            $configDataProvider,
            $this->createMock(User::class),
        );

        $cases = [
            'non-string targetCurrency' => (object) ['targetCurrency' => ['EUR']],
            'empty targetCurrency' => (object) ['targetCurrency' => ''],
            'untrimmed targetCurrency' => (object) ['targetCurrency' => ' EUR '],
            'non-3-char targetCurrency' => (object) ['targetCurrency' => 'EVIL', 'rates' => (object) ['EVIL' => 1.0]],
            'unconfigured 3-char targetCurrency' => (object) ['targetCurrency' => 'ZZZ', 'rates' => (object) ['ZZZ' => 1.0]],
            'non-object rates array' => (object) ['targetCurrency' => 'EUR', 'rates' => ['EUR' => 1.1]],
            'empty rate currency key' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['   ' => 1.2, 'EUR' => 1.1]],
            'numeric rate currency key' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['123' => 1.2, 'EUR' => 1.1]],
            'missing target rate in custom rates' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['GBP' => 1.25]],
            'zero rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => 0]],
            'negative rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => -1.5]],
            'non-numeric string rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => 'not-a-number']],
            'array rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => [1.1]]],
            'INF rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => INF]],
            'NAN rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => NAN]],
        ];

        foreach ($cases as $label => $raw) {
            $caught = false;

            try {
                $action->process(new Params('Opportunity', 'opp-1'), Data::fromRaw($raw));
            } catch (BadRequest) {
                $caught = true;
            }

            $this->assertTrue($caught, "Expected BadRequest for ConvertCurrency case: {$label}");
        }
    }

    public function testConvertCurrencyAppliesCustomRatesWithBaseCurrencyAndEnforcesScopeEdit(): void
    {
        // Case 1: Custom rates include caller-provided rates and always anchor base currency at 1.0.
        $configDataProvider = $this->createMock(CurrencyConfigDataProvider::class);
        $configDataProvider->method('getBaseCurrency')->willReturn('USD');
        $configDataProvider->method('hasCurrency')->willReturnCallback(
            static fn (string $c): bool => in_array($c, ['USD', 'EUR', 'GBP'], true)
        );
        $configDataProvider->method('getCurrencyRates')->willReturn(
            CurrencyRates::fromAssoc(['USD' => 1.0, 'EUR' => 1.1, 'GBP' => 1.25], 'USD')
        );

        $entity = $this->createMock(CoreEntity::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with('Opportunity', 'opp-1')->willReturn($entity);
        $em->expects($this->once())->method('saveEntity')->with($entity, $this->anything());

        $capturedRates = null;
        $converter = $this->createMock(EntityConverter::class);
        $converter->expects($this->once())
            ->method('convert')
            ->willReturnCallback(function (CoreEntity $e, string $target, CurrencyRates $r) use (&$capturedRates): void {
                $capturedRates = $r;
            });

        $converterFactory = $this->createMock(EntityConverterFactory::class);
        $converterFactory->method('create')->with('Opportunity')->willReturn($converter);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with('Opportunity', Table::ACTION_EDIT)->willReturn(true);
        $acl->method('checkEntityEdit')->with($entity)->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $action = new ConvertCurrency(
            $converterFactory,
            $acl,
            $em,
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );

        $action->process(
            new Params('Opportunity', 'opp-1'),
            Data::fromRaw((object) ['targetCurrency' => 'GBP', 'rates' => (object) ['GBP' => 1.3, 'EUR' => '1.1']])
        );

        $this->assertInstanceOf(CurrencyRates::class, $capturedRates);
        $this->assertSame(1.1, $capturedRates->getRate('EUR'));
        $this->assertSame(1.3, $capturedRates->getRate('GBP'));
        $this->assertSame(1.0, $capturedRates->getRate('USD'));

        // Case 2: Scope edit denied throws Forbidden before any DB read.
        $aclDenied = $this->createMock(Acl::class);
        $aclDenied->method('checkScope')->with('Unscoped', Table::ACTION_EDIT)->willReturn(false);

        $emNever = $this->createMock(EntityManager::class);
        $emNever->expects($this->never())->method('getEntityById');

        $action2 = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $aclDenied,
            $emNever,
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );

        $this->expectException(Forbidden::class);
        $action2->process(new Params('Unscoped', 'id-1'), Data::fromRaw((object) ['targetCurrency' => 'USD']));
    }

    public function testConvertCurrencyEnforcesScopeFieldEntityEditRejectsNumericKeysAndAllowsBaseCurrency(): void
    {
        $configDataProvider = $this->createMock(CurrencyConfigDataProvider::class);
        $configDataProvider->method('getBaseCurrency')->willReturn('USD');
        $configDataProvider->method('hasCurrency')->willReturnCallback(
            static fn (string $c): bool => in_array($c, ['USD', 'EUR'], true)
        );
        $configDataProvider->method('getCurrencyRates')->willReturn(
            CurrencyRates::fromAssoc(['USD' => 1.0, 'EUR' => 1.1], 'USD')
        );

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        // 1. Scope EDIT denied -> Forbidden before DB access.
        $aclScopeNoEdit = $this->createMock(Acl::class);
        $aclScopeNoEdit->method('checkScope')->with('Opportunity', Table::ACTION_EDIT)->willReturn(false);
        $emNever = $this->createMock(EntityManager::class);
        $emNever->expects($this->never())->method('getEntityById');
        $actionScopeNoEdit = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $aclScopeNoEdit,
            $emNever,
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );
        $caughtScopeNoEdit = false;
        try {
            $actionScopeNoEdit->process(new Params('Opportunity', 'opp-1'), Data::fromRaw((object) ['targetCurrency' => 'USD']));
        } catch (Forbidden) {
            $caughtScopeNoEdit = true;
        }
        $this->assertTrue($caughtScopeNoEdit, 'ConvertCurrency must require scope EDIT access.');

        // 2. Required currency field EDIT denied -> Forbidden before DB access.
        $aclFieldNoEdit = $this->createMock(Acl::class);
        $aclFieldNoEdit->method('checkScope')->with('Opportunity', Table::ACTION_EDIT)->willReturn(true);
        $aclFieldNoEdit->method('checkField')->with('Opportunity', 'amount', Table::ACTION_EDIT)->willReturn(false);
        $metadataRequired = $this->createMock(Metadata::class);
        $metadataRequired->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', 'Opportunity', 'currencyConversionAccessRequiredFieldList']
                ? ['amount']
                : null
        );
        $emFieldNoEdit = $this->createMock(EntityManager::class);
        $emFieldNoEdit->expects($this->never())->method('getEntityById');

        $actionFieldNoEdit = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $aclFieldNoEdit,
            $emFieldNoEdit,
            $metadataRequired,
            $configDataProvider,
            $user,
        );
        $caughtFieldNoEdit = false;
        try {
            $actionFieldNoEdit->process(new Params('Opportunity', 'opp-1'), Data::fromRaw((object) ['targetCurrency' => 'USD']));
        } catch (Forbidden) {
            $caughtFieldNoEdit = true;
        }
        $this->assertTrue($caughtFieldNoEdit, 'ConvertCurrency must require EDIT access to required currency fields.');

        // 3. Entity EDIT denied -> Forbidden BEFORE saveEntity!
        $oppEntity = $this->createMock(CoreEntity::class);
        $emEntityNoEdit = $this->createMock(EntityManager::class);
        $emEntityNoEdit->expects($this->once())->method('getEntityById')->with('Opportunity', 'opp-1')->willReturn($oppEntity);
        $emEntityNoEdit->expects($this->never())->method('saveEntity');

        $aclEntityNoEdit = $this->createMock(Acl::class);
        $aclEntityNoEdit->method('checkScope')->with('Opportunity', Table::ACTION_EDIT)->willReturn(true);
        $aclEntityNoEdit->method('checkEntityEdit')->with($oppEntity)->willReturn(false);
        $actionEntityNoEdit = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $aclEntityNoEdit,
            $emEntityNoEdit,
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );
        $caughtEntityNoEdit = false;
        try {
            $actionEntityNoEdit->process(new Params('Opportunity', 'opp-1'), Data::fromRaw((object) ['targetCurrency' => 'USD']));
        } catch (Forbidden) {
            $caughtEntityNoEdit = true;
        }
        $this->assertTrue($caughtEntityNoEdit, 'ConvertCurrency must require entity EDIT access before saveEntity.');

        // 4. Non-CoreEntity rejected with RuntimeException before conversion/save.
        $nonCoreEntity = $this->createMock(Entity::class);
        $emNonCore = $this->createMock(EntityManager::class);
        $emNonCore->expects($this->once())->method('getEntityById')->with('Opportunity', 'opp-noncore')->willReturn($nonCoreEntity);
        $emNonCore->expects($this->never())->method('saveEntity');

        $aclAllow = $this->createMock(Acl::class);
        $aclAllow->method('checkScope')->willReturn(true);
        $aclAllow->method('checkEntityEdit')->willReturn(true);

        $actionNonCore = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $aclAllow,
            $emNonCore,
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );
        $caughtNonCore = false;
        try {
            $actionNonCore->process(new Params('Opportunity', 'opp-noncore'), Data::fromRaw((object) ['targetCurrency' => 'USD']));
        } catch (\RuntimeException) {
            $caughtNonCore = true;
        }
        $this->assertTrue($caughtNonCore, 'ConvertCurrency must reject non-CoreEntity.');

        // 5. Numeric JSON key {"123": 1.1} in rates -> BadRequest.
        $emNumeric = $this->createMock(EntityManager::class);
        $emNumeric->expects($this->never())->method('getEntityById');

        $actionNumeric = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $aclAllow,
            $emNumeric,
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );
        $numericRates = json_decode('{"targetCurrency":"EUR","rates":{"123":1.1,"EUR":1.1}}');
        $this->assertInstanceOf(\stdClass::class, $numericRates);
        $caughtNumeric = false;
        try {
            $actionNumeric->process(new Params('Opportunity', 'opp-1'), Data::fromRaw($numericRates));
        } catch (BadRequest) {
            $caughtNumeric = true;
        }
        $this->assertTrue($caughtNumeric, 'ConvertCurrency must reject integer-like numeric rate keys.');

        // 6. Base currency USD conversion succeeds without custom rates.
        $baseEntity = $this->createMock(CoreEntity::class);
        $emBase = $this->createMock(EntityManager::class);
        $emBase->expects($this->once())->method('getEntityById')->with('Opportunity', 'opp-base')->willReturn($baseEntity);
        $emBase->expects($this->once())->method('saveEntity')->with($baseEntity, $this->anything());

        $converterBase = $this->createMock(EntityConverter::class);
        $converterBase->expects($this->once())->method('convert')->with($baseEntity, 'USD', $this->isInstanceOf(CurrencyRates::class));
        $factoryBase = $this->createMock(EntityConverterFactory::class);
        $factoryBase->method('create')->with('Opportunity')->willReturn($converterBase);

        $actionBase = new ConvertCurrency(
            $factoryBase,
            $aclAllow,
            $emBase,
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );
        $actionBase->process(new Params('Opportunity', 'opp-base'), Data::fromRaw((object) ['targetCurrency' => 'USD']));
    }

    public function testConvertCurrencyAcceptsLowUnitCurrenciesVndAndIdr(): void
    {
        $configDataProvider = $this->createMock(CurrencyConfigDataProvider::class);
        $configDataProvider->method('getBaseCurrency')->willReturn('USD');
        $configDataProvider->method('hasCurrency')->willReturnCallback(
            static fn (string $c): bool => in_array($c, ['USD', 'VND', 'IDR'], true)
        );
        $configDataProvider->method('getCurrencyRates')->willReturn(
            CurrencyRates::fromAssoc(['USD' => 1.0, 'VND' => 0.000039, 'IDR' => 0.000062], 'USD')
        );

        $entity = $this->createMock(CoreEntity::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getEntityById')->with('Opportunity', 'opp-low')->willReturn($entity);
        $em->expects($this->exactly(2))->method('saveEntity')->with($entity, $this->anything());

        /** @var array<int, array{target: string, rates: CurrencyRates}> $captured */
        $captured = [];
        $converter = $this->createMock(EntityConverter::class);
        $converter->expects($this->exactly(2))
            ->method('convert')
            ->willReturnCallback(function (CoreEntity $e, string $target, CurrencyRates $r) use (&$captured): void {
                $captured[] = ['target' => $target, 'rates' => $r];
            });

        $converterFactory = $this->createMock(EntityConverterFactory::class);
        $converterFactory->method('create')->with('Opportunity')->willReturn($converter);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with('Opportunity', Table::ACTION_EDIT)->willReturn(true);
        $acl->method('checkEntityEdit')->with($entity)->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $action = new ConvertCurrency(
            $converterFactory,
            $acl,
            $em,
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );

        $action->process(
            new Params('Opportunity', 'opp-low'),
            Data::fromRaw((object) ['targetCurrency' => 'VND', 'rates' => (object) ['VND' => 0.000039]])
        );

        $action->process(
            new Params('Opportunity', 'opp-low'),
            Data::fromRaw((object) ['targetCurrency' => 'IDR', 'rates' => (object) ['IDR' => 0.000062]])
        );

        $this->assertCount(2, $captured);
        $this->assertSame('VND', $captured[0]['target']);
        $this->assertSame(0.000039, $captured[0]['rates']->getRate('VND'));
        $this->assertSame('IDR', $captured[1]['target']);
        $this->assertSame(0.000062, $captured[1]['rates']->getRate('IDR'));
    }

    // -------------------------------------------------------------------------
    // Core\Action\Actions\Merge & Merger
    // -------------------------------------------------------------------------

    /**
     * @param Entity[] $entities
     */
    private function createLockedRepositoryMock(array $entities, string $entityType): RDBRepository
    {
        $byId = [];
        foreach ($entities as $e) {
            $byId[$e->getId()] = $e;
        }

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturnCallback(
            function (array $where) use ($byId, $entityType): RDBSelectBuilder {
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('select')->willReturnSelf();
                $sb->method('order')->willReturnSelf();
                $sb->method('forUpdate')->willReturnSelf();
                $sb->method('where')->willReturnSelf();
                $sb->method('find')->willReturnCallback(
                    static function () use ($where, $byId, $entityType): EntityCollection {
                        $ids = $where['id'] ?? null;
                        if (is_array($ids)) {
                            $matched = [];
                            foreach ($ids as $id) {
                                if (is_string($id) && isset($byId[$id])) {
                                    $matched[] = $byId[$id];
                                }
                            }

                            return new EntityCollection($matched, $entityType);
                        }

                        return new EntityCollection(array_values($byId), $entityType);
                    }
                );
                $sb->method('findOne')->willReturnCallback(
                    static function () use ($where, $byId): ?Entity {
                        $id = $where['id'] ?? null;

                        return is_string($id) ? ($byId[$id] ?? null) : null;
                    }
                );

                return $sb;
            }
        );

        return $repo;
    }

    /**
     * @param array<string, Entity[]> $notesByParentId
     */
    private function createNotesRepositoryMock(array $notesByParentId = []): RDBRepository
    {
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturnCallback(
            function (array $where) use ($notesByParentId): RDBSelectBuilder {
                $parentId = is_string($where['parentId'] ?? null) ? $where['parentId'] : '';
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('find')->willReturn(
                    new EntityCollection($notesByParentId[$parentId] ?? [], Note::ENTITY_TYPE)
                );

                return $sb;
            }
        );

        return $repo;
    }

    public function testMergeRequiresScopeDeleteAccessAndValidSourceIdList(): void
    {
        // Case 1: Read + Edit granted, Delete denied -> Forbidden.
        $aclNoDelete = $this->createMock(Acl::class);
        $aclNoDelete->method('checkScope')->willReturnMap([
            ['Account', Table::ACTION_READ, true],
            ['Account', Table::ACTION_EDIT, true],
            ['Account', Table::ACTION_DELETE, false],
        ]);

        $merger = $this->createMock(Merger::class);
        $merger->expects($this->never())->method('process');

        $merge = new Merge($aclNoDelete, $merger);

        $caughtForbidden = false;
        try {
            $merge->process(
                new Params('Account', 'acc-1'),
                Data::fromRaw((object) ['sourceIdList' => ['acc-2'], 'attributes' => (object) []])
            );
        } catch (Forbidden) {
            $caughtForbidden = true;
        }
        $this->assertTrue($caughtForbidden, 'Merge must require scope DELETE permission.');

        // Case 2: Invalid sourceIdList or attributes payloads -> BadRequest (no TypeError!).
        $aclAllow = $this->createMock(Acl::class);
        $aclAllow->method('checkScope')->willReturn(true);

        $merge2 = new Merge($aclAllow, $merger);

        $badPayloads = [
            (object) ['sourceIdList' => [], 'attributes' => (object) []],
            (object) ['sourceIdList' => 'acc-2', 'attributes' => (object) []],
            (object) ['sourceIdList' => [123], 'attributes' => (object) []],
            (object) ['sourceIdList' => [''], 'attributes' => (object) []],
            (object) ['sourceIdList' => [null], 'attributes' => (object) []],
            (object) ['sourceIdList' => ['acc-2'], 'attributes' => ['not-an-object']],
        ];

        foreach ($badPayloads as $idx => $badPayload) {
            $caughtBad = false;
            try {
                $merge2->process(
                    new Params('Account', 'acc-1'),
                    Data::fromRaw($badPayload)
                );
            } catch (BadRequest) {
                $caughtBad = true;
            }
            $this->assertTrue($caughtBad, "Expected BadRequest for invalid Merge payload #{$idx}.");
        }
    }

    public function testMergerRejectsSelfMergeTargetIdAndRequiresTargetReadAccess(): void
    {
        $target = $this->createMock(Entity::class);
        $target->method('getId')->willReturn('acc-1');
        $target->method('getEntityType')->willReturn('Account');

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getRelationList')->willReturn([]);
        $entityDefs->method('getAttributeNameList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
        $defs->method('tryGetEntity')->with('Account')->willReturn($entityDefs);

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $accountRepo = $this->createLockedRepositoryMock([$target], 'Account');

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('Account')->willReturn($accountRepo);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('delete');
        $recordService->expects($this->never())->method('update');

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        // Case 1: Target in sourceIdList -> BadRequest BEFORE any DB fetch/mutation/delete!
        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('check')->willReturn(true);

        $merger = new Merger($aclAll, $this->createMock(Metadata::class), $em, $serviceContainer);

        $caughtSelf = false;
        try {
            $merger->process(new Params('Account', 'acc-1'), ['acc-1'], (object) []);
        } catch (BadRequest) {
            $caughtSelf = true;
        }
        $this->assertTrue($caughtSelf, 'Self-merge containing target ID in sourceIdList must throw BadRequest.');

        // Case 2: Target has EDIT but lacks READ -> throws Forbidden("No read or edit access.")!
        $aclNoRead = $this->createMock(Acl::class);
        $aclNoRead->method('check')->willReturnCallback(
            static function (string|Entity $s, ?string $a) use ($target): bool {
                if ($s === $target && $a === Table::ACTION_READ) {
                    return false;
                }

                return in_array($a, [Table::ACTION_READ, Table::ACTION_EDIT, Table::ACTION_DELETE], true);
            }
        );

        $merger2 = new Merger($aclNoRead, $this->createMock(Metadata::class), $em, $serviceContainer);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No read or edit access.');
        $merger2->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);
    }

    public function testMergerRejectsDuplicateSourcesAndForbiddenLinksAndDeduplicatesEmailAddresses(): void
    {
        $target = $this->createMock(Entity::class);
        $target->method('getId')->willReturn('acc-1');
        $target->method('getEntityType')->willReturn('Account');

        $source = $this->createMock(Entity::class);
        $source->method('getId')->willReturn('acc-2');
        $source->method('getEntityType')->willReturn('Account');

        $allowedRel = $this->createMock(RelationDefs::class);
        $allowedRel->method('getName')->willReturn('meetings');
        $allowedRel->method('getType')->willReturn(Entity::HAS_MANY);
        $allowedRel->method('tryGetForeignEntityType')->willReturn('Meeting');

        $forbiddenRel = $this->createMock(RelationDefs::class);
        $forbiddenRel->method('getName')->willReturn('secretLinks');
        $forbiddenRel->method('getType')->willReturn(Entity::HAS_MANY);
        $forbiddenRel->method('tryGetForeignEntityType')->willReturn('SecretItem');

        $emailFieldDefs = $this->createMock(FieldDefs::class);
        $emailFieldDefs->method('getType')->willReturn(FieldType::EMAIL);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getFieldList')->willReturn([]);
        $entityDefs->method('getAttributeNameList')->willReturn([]);
        $entityDefs->method('hasField')->willReturnCallback(
            static fn (string $f): bool => $f === Field::EMAIL_ADDRESS
        );
        $entityDefs->method('getField')->with(Field::EMAIL_ADDRESS)->willReturn($emailFieldDefs);
        $entityDefs->method('getRelationList')->willReturn([$allowedRel, $forbiddenRel]);
        $entityDefs->method('tryGetRelation')->willReturnMap([
            ['meetings', $allowedRel],
            ['secretLinks', $forbiddenRel],
        ]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
        $defs->method('tryGetEntity')->with('Account')->willReturn($entityDefs);

        $meeting = $this->createMock(Entity::class);
        $meeting->method('getId')->willReturn('m-1');
        $meeting->method('getEntityType')->willReturn('Meeting');

        $secretItem = $this->createMock(Entity::class);
        $secretItem->method('getId')->willReturn('s-1');
        $secretItem->method('getEntityType')->willReturn('SecretItem');

        $email1 = $this->createMock(EmailAddress::class);
        $email1->method('getAddress')->willReturn('shared@example.com');
        $email1->method('isOptedOut')->willReturn(false);
        $email1->method('isInvalid')->willReturn(false);

        $emailDup = $this->createMock(EmailAddress::class);
        $emailDup->method('getAddress')->willReturn('SHARED@EXAMPLE.COM');
        $emailDup->method('isOptedOut')->willReturn(false);
        $emailDup->method('isInvalid')->willReturn(false);

        $email2 = $this->createMock(EmailAddress::class);
        $email2->method('getAddress')->willReturn('second@example.com');
        $email2->method('isOptedOut')->willReturn(false);
        $email2->method('isInvalid')->willReturn(false);

        $targetEmailBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $targetEmailBuilder->method('find')->willReturn(new EntityCollection([$email1], EmailAddress::ENTITY_TYPE));
        $targetEmailRel = $this->createMock(RDBRelation::class);
        $targetEmailRel->method('order')->willReturn($targetEmailBuilder);

        $sourceEmailBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $sourceEmailBuilder->method('find')->willReturn(new EntityCollection([$emailDup, $email2], EmailAddress::ENTITY_TYPE));
        $sourceEmailRel = $this->createMock(RDBRelation::class);
        $sourceEmailRel->method('order')->willReturn($sourceEmailBuilder);

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $accountRepo = $this->createLockedRepositoryMock([$target, $source], 'Account');
        $notesRepo = $this->createNotesRepositoryMock();

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link): bool => $link !== 'secretLinks'
        );

        // Case 1: Duplicate source ID is rejected with BadRequest before any mutation.
        $emDup = $this->createMock(EntityManager::class);
        $emDup->expects($this->never())->method('getTransactionManager');
        $recordServiceNever = $this->createMock(RecordService::class);
        $recordServiceNever->expects($this->never())->method('delete');
        $recordServiceNever->expects($this->never())->method('update');
        $scNever = $this->createMock(ServiceContainer::class);
        $scNever->method('get')->with('Account')->willReturn($recordServiceNever);

        $mergerDup = new Merger($acl, $this->createMock(Metadata::class), $emDup, $scNever);
        $caughtDup = false;
        try {
            $mergerDup->process(new Params('Account', 'acc-1'), ['acc-2', 'acc-2'], (object) []);
        } catch (BadRequest $e) {
            $caughtDup = str_contains($e->getMessage(), 'Duplicate');
        }
        $this->assertTrue($caughtDup, 'Duplicate source ID must be rejected with BadRequest.');

        // Case 2: Forbidden link with related source items fails closed with Forbidden before any relate/delete/update.
        $sourceMeetingsRelForbid = $this->createMock(RDBRelation::class);
        $sourceMeetingsRelForbid->method('find')->willReturn(new EntityCollection([$meeting], 'Meeting'));
        $sourceSecretRel = $this->createMock(RDBRelation::class);
        $sourceSecretRel->method('find')->willReturn(new EntityCollection([$secretItem], 'SecretItem'));
        $targetNeverRel = $this->createMock(RDBRelation::class);
        $targetNeverRel->expects($this->never())->method('relate');

        $emForbid = $this->createMock(EntityManager::class);
        $emForbid->method('getTransactionManager')->willReturn($tx);
        $emForbid->method('getDefs')->willReturn($defs);
        $emForbid->method('getRDBRepository')->willReturnMap([
            ['Account', $accountRepo],
            [Note::ENTITY_TYPE, $notesRepo],
        ]);
        $emForbid->method('getRelation')->willReturnCallback(
            static fn (Entity $e, string $link): RDBRelation => match (true) {
                $e === $source && $link === 'meetings' => $sourceMeetingsRelForbid,
                $e === $source && $link === 'secretLinks' => $sourceSecretRel,
                default => $targetNeverRel,
            }
        );

        $recordServiceForbid = $this->createMock(RecordService::class);
        $recordServiceForbid->method('checkAssignment')->willReturn(true);
        $recordServiceForbid->expects($this->never())->method('delete');
        $recordServiceForbid->expects($this->never())->method('update');
        $scForbid = $this->createMock(ServiceContainer::class);
        $scForbid->method('get')->with('Account')->willReturn($recordServiceForbid);

        $mergerForbid = new Merger($acl, $this->createMock(Metadata::class), $emForbid, $scForbid);
        $caughtForbidden = false;
        try {
            $mergerForbid->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);
        } catch (Forbidden) {
            $caughtForbidden = true;
        }
        $this->assertTrue($caughtForbidden, 'Forbidden link with related records must fail closed with Forbidden.');

        // Case 3: Allowed link + empty forbidden link + case-insensitive duplicate email addresses deduplicate to 2.
        $sourceMeetingsRelation = $this->createMock(RDBRelation::class);
        $sourceMeetingsRelation->method('find')->willReturn(new EntityCollection([$meeting], 'Meeting'));
        $sourceEmptySecretRelation = $this->createMock(RDBRelation::class);
        $sourceEmptySecretRelation->method('find')->willReturn(new EntityCollection([], 'SecretItem'));

        $targetMeetingsRelation = $this->createMock(RDBRelation::class);
        $targetMeetingsRelation->expects($this->once())->method('relate')->with($meeting, null);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->willReturnMap([
            ['Account', $accountRepo],
            [Note::ENTITY_TYPE, $notesRepo],
        ]);
        $em->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use (
                $target,
                $source,
                $sourceMeetingsRelation,
                $sourceEmptySecretRelation,
                $targetMeetingsRelation,
                $targetEmailRel,
                $sourceEmailRel,
            ): RDBRelation {
                if ($link === 'secretLinks') {
                    return $sourceEmptySecretRelation;
                }

                if ($link === 'meetings') {
                    return $e === $source ? $sourceMeetingsRelation : $targetMeetingsRelation;
                }

                if ($link === \Espo\Core\Name\Link::EMAIL_ADDRESSES) {
                    return $e === $target ? $targetEmailRel : $sourceEmailRel;
                }

                $this->fail("Unexpected link access: {$link}");
            }
        );

        $capturedUpdateData = null;
        $recordService = $this->createMock(RecordService::class);
        $recordService->method('checkAssignment')->willReturn(true);
        $recordService->expects($this->once())->method('delete')->with('acc-2', $this->anything());
        $recordService->expects($this->once())
            ->method('update')
            ->willReturnCallback(function (string $id, \stdClass $d) use (&$capturedUpdateData): UpdateResult {
                $capturedUpdateData = $d;

                return $this->createMock(UpdateResult::class);
            });

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        $merger = new Merger($acl, $this->createMock(Metadata::class), $em, $serviceContainer);
        $merger->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);

        $this->assertInstanceOf(\stdClass::class, $capturedUpdateData);
        $this->assertObjectHasProperty('emailAddressData', $capturedUpdateData);
        $this->assertIsArray($capturedUpdateData->emailAddressData);
        // Duplicate SHARED@EXAMPLE.COM must be deduplicated -> only 2 unique addresses!
        $this->assertCount(2, $capturedUpdateData->emailAddressData);
    }

    public function testMergerFailsClosedWhenEmailAddressFieldReadIsForbidden(): void
    {
        $target = $this->createMock(Entity::class);
        $target->method('getId')->willReturn('acc-1');
        $target->method('getEntityType')->willReturn('Account');

        $source = $this->createMock(Entity::class);
        $source->method('getId')->willReturn('acc-2');
        $source->method('getEntityType')->willReturn('Account');

        $emailFieldDefs = $this->createMock(FieldDefs::class);
        $emailFieldDefs->method('getType')->willReturn(FieldType::EMAIL);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getFieldList')->willReturn([]);
        $entityDefs->method('getAttributeNameList')->willReturn([]);
        $entityDefs->method('hasField')->willReturnCallback(
            static fn (string $f): bool => $f === Field::EMAIL_ADDRESS
        );
        $entityDefs->method('getField')->with(Field::EMAIL_ADDRESS)->willReturn($emailFieldDefs);
        $entityDefs->method('getRelationList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
        $defs->method('tryGetEntity')->with('Account')->willReturn($entityDefs);

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->willReturnMap([
            ['Account', $this->createLockedRepositoryMock([$target, $source], 'Account')],
            [Note::ENTITY_TYPE, $this->createNotesRepositoryMock()],
        ]);
        $em->expects($this->never())->method('getRelation');

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action): bool =>
                !($field === Field::EMAIL_ADDRESS && $action === Table::ACTION_READ)
        );

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('checkAssignment')->willReturn(true);
        $recordService->expects($this->never())->method('delete');
        $recordService->expects($this->never())->method('update');

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        $merger = new Merger($acl, $this->createMock(Metadata::class), $em, $serviceContainer);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("No field access to merge 'emailAddress'.");
        $merger->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);
    }

    public function testMergerSafelyHandlesNonStringEmailAndPhonePayloadsWithoutTypeError(): void
    {
        $target = $this->createMock(Entity::class);
        $target->method('getId')->willReturn('acc-1');
        $target->method('getEntityType')->willReturn('Account');

        $source = $this->createMock(Entity::class);
        $source->method('getId')->willReturn('acc-2');
        $source->method('getEntityType')->willReturn('Account');

        $emailFieldDefs = $this->createMock(FieldDefs::class);
        $emailFieldDefs->method('getType')->willReturn(FieldType::EMAIL);

        $phoneFieldDefs = $this->createMock(FieldDefs::class);
        $phoneFieldDefs->method('getType')->willReturn(FieldType::PHONE);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getFieldList')->willReturn([]);
        $entityDefs->method('getAttributeNameList')->willReturn([]);
        $entityDefs->method('hasField')->willReturnCallback(
            static fn (string $f): bool => in_array($f, [Field::EMAIL_ADDRESS, Field::PHONE_NUMBER], true)
        );
        $entityDefs->method('getField')->willReturnMap([
            [Field::EMAIL_ADDRESS, $emailFieldDefs],
            [Field::PHONE_NUMBER, $phoneFieldDefs],
        ]);
        $entityDefs->method('getRelationList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
        $defs->method('tryGetEntity')->with('Account')->willReturn($entityDefs);

        $emptyRelBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $emptyRelBuilder->method('find')->willReturn(new EntityCollection([]));
        $emptyRel = $this->createMock(RDBRelation::class);
        $emptyRel->method('order')->willReturn($emptyRelBuilder);

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->willReturnMap([
            ['Account', $this->createLockedRepositoryMock([$target, $source], 'Account')],
            [Note::ENTITY_TYPE, $this->createNotesRepositoryMock()],
        ]);
        $em->method('getRelation')->willReturn($emptyRel);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturn(true);

        $malformedPayloads = [
            'emailAddress stdClass' => (object) ['emailAddress' => (object) ['x' => 1]],
            'emailAddress array' => (object) ['emailAddress' => ['a@b.com']],
            'phoneNumber stdClass' => (object) ['phoneNumber' => (object) ['x' => 1]],
            'phoneNumber array' => (object) ['phoneNumber' => ['+15551234567']],
        ];

        foreach ($malformedPayloads as $label => $payload) {
            $recordService = $this->createMock(RecordService::class);
            $recordService->method('checkAssignment')->willReturn(true);
            $recordService->expects($this->once())->method('update')->willThrowException(new BadRequest("Validation failed for {$label}"));

            $serviceContainer = $this->createMock(ServiceContainer::class);
            $serviceContainer->method('get')->with('Account')->willReturn($recordService);

            $merger = new Merger($acl, $this->createMock(Metadata::class), $em, $serviceContainer);

            $caught = false;
            try {
                $merger->process(new Params('Account', 'acc-1'), ['acc-2'], $payload);
            } catch (BadRequest) {
                $caught = true;
            }

            $this->assertTrue($caught, "Merger must handle malformed payload '{$label}' without TypeError.");
        }
    }

    public function testMergerEnforcesRoleFieldAclLinkAclMergedAssignmentAndForeignRecordAcls(): void
    {
        $runSingleLinkScenario = function (
            string $linkName,
            string $relType,
            string $foreignType,
            ?string $fieldType,
            Entity $relatedEntity,
            array $aclOverrides = [],
            bool $checkAssignmentAllows = true,
        ): array {
            $target = $this->createMock(Entity::class);
            $target->method('getId')->willReturn('acc-1');
            $target->method('getEntityType')->willReturn('Account');

            $source = $this->createMock(Entity::class);
            $source->method('getId')->willReturn('acc-2');
            $source->method('getEntityType')->willReturn('Account');

            $relDefs = $this->createMock(RelationDefs::class);
            $relDefs->method('getName')->willReturn($linkName);
            $relDefs->method('getType')->willReturn($relType);
            $relDefs->method('tryGetForeignEntityType')->willReturn($foreignType);

            $fieldDefs = null;
            if ($fieldType !== null) {
                $fieldDefs = $this->createMock(FieldDefs::class);
                $fieldDefs->method('getName')->willReturn($linkName);
                $fieldDefs->method('getType')->willReturn($fieldType);
            }

            $entityDefs = $this->createMock(EntityDefs::class);
            $entityDefs->method('getFieldList')->willReturn([]);
            $entityDefs->method('getAttributeNameList')->willReturn([]);
            $entityDefs->method('hasField')->willReturnCallback(
                static fn (string $f): bool => $fieldDefs !== null && $f === $linkName
            );
            $entityDefs->method('getField')->willReturnCallback(
                static fn (string $f): FieldDefs => $fieldDefs
            );
            $entityDefs->method('tryGetField')->willReturnCallback(
                static fn (string $f): ?FieldDefs => ($fieldDefs !== null && $f === $linkName) ? $fieldDefs : null
            );
            $entityDefs->method('getRelationList')->willReturn([$relDefs]);
            $entityDefs->method('tryGetRelation')->willReturnCallback(
                static fn (string $name): ?RelationDefs => $name === $linkName ? $relDefs : null
            );

            $defs = $this->createMock(Defs::class);
            $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
            $defs->method('tryGetEntity')->willReturnCallback(
                static fn (string $t): ?EntityDefs => $t === 'Account' ? $entityDefs : null
            );

            $relatedIds = [];
            $sourceRel = $this->createMock(RDBRelation::class);
            $sourceRel->method('find')->willReturn(new EntityCollection([$relatedEntity], $foreignType));

            $targetRel = $this->createMock(RDBRelation::class);
            $targetRel->method('isRelated')->willReturn(false);
            $targetRel->method('find')->willReturn(new EntityCollection([], $foreignType));
            $targetRel->method('relate')->willReturnCallback(
                static function (Entity $e) use (&$relatedIds): void {
                    $relatedIds[] = $e->getId();
                }
            );

            $tx = $this->createMock(TransactionManager::class);
            $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($tx);
            $em->method('getDefs')->willReturn($defs);
            $em->method('getRDBRepository')->willReturnMap([
                ['Account', $this->createLockedRepositoryMock([$target, $source], 'Account')],
                [Note::ENTITY_TYPE, $this->createNotesRepositoryMock()],
            ]);
            $em->method('getRelation')->willReturnCallback(
                static fn (Entity $e): RDBRelation => $e === $source ? $sourceRel : $targetRel
            );

            $acl = $this->createMock(Acl::class);
            $acl->method('check')->willReturn(true);
            $acl->method('checkLink')->willReturnCallback(
                $aclOverrides['checkLink'] ?? static fn (): bool => true
            );
            $acl->method('checkField')->willReturnCallback(
                $aclOverrides['checkField'] ?? static fn (): bool => true
            );
            $acl->method('tryCheck')->willReturnCallback(
                $aclOverrides['tryCheck'] ?? static fn (): bool => true
            );

            $deleted = false;
            $updated = false;
            $assignmentCallCount = 0;
            $recordService = $this->createMock(RecordService::class);
            $recordService->method('checkAssignment')->willReturnCallback(
                static function () use (&$assignmentCallCount, $checkAssignmentAllows): bool {
                    $assignmentCallCount++;
                    // First call is on stagedEntity (empty update); second call is assertMergedAssignmentAllowed.
                    return $assignmentCallCount === 1 ? true : $checkAssignmentAllows;
                }
            );
            $recordService->method('delete')->willReturnCallback(
                function () use (&$deleted): DeleteResult {
                    $deleted = true;

                    return $this->createMock(DeleteResult::class);
                }
            );
            $recordService->method('update')->willReturnCallback(
                function () use (&$updated): UpdateResult {
                    $updated = true;

                    return $this->createMock(UpdateResult::class);
                }
            );

            $serviceContainer = $this->createMock(ServiceContainer::class);
            $serviceContainer->method('get')->with('Account')->willReturn($recordService);

            $merger = new Merger($acl, $this->createMock(Metadata::class), $em, $serviceContainer);
            $forbidden = false;
            try {
                $merger->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);
            } catch (Forbidden) {
                $forbidden = true;
            }

            return ['forbidden' => $forbidden, 'related' => $relatedIds, 'deleted' => $deleted, 'updated' => $updated];
        };

        $userEntity = $this->createMock(Entity::class);
        $userEntity->method('getId')->willReturn('user-1');
        $userEntity->method('getEntityType')->willReturn(User::ENTITY_TYPE);

        $teamEntity = $this->createMock(Entity::class);
        $teamEntity->method('getId')->willReturn('team-secret');
        $teamEntity->method('getEntityType')->willReturn(Team::ENTITY_TYPE);

        $caseEntity = $this->createMock(Entity::class);
        $caseEntity->method('getId')->willReturn('case-1');
        $caseEntity->method('getEntityType')->willReturn('Case');

        $oppEntity = $this->createMock(Entity::class);
        $oppEntity->method('getId')->willReturn('opp-1');
        $oppEntity->method('getEntityType')->willReturn('Opportunity');

        // 1. Role field-ACL forbidden field-backed link (collaborators) -> Forbidden before any mutation.
        $res1 = $runSingleLinkScenario(
            Field::COLLABORATORS,
            RelationType::MANY_MANY,
            User::ENTITY_TYPE,
            FieldType::LINK_MULTIPLE,
            $userEntity,
            ['checkField' => static fn (string $s, string $f, string $a): bool => !($f === Field::COLLABORATORS && $a === Table::ACTION_EDIT)],
        );
        $this->assertTrue($res1['forbidden']);
        $this->assertSame([], $res1['related']);
        $this->assertFalse($res1['deleted']);
        $this->assertFalse($res1['updated']);

        // 2. Non-field MANY_MANY link without link EDIT ACL (portalUsers) -> Forbidden before any mutation.
        $res2 = $runSingleLinkScenario(
            'portalUsers',
            RelationType::MANY_MANY,
            User::ENTITY_TYPE,
            null,
            $userEntity,
            ['checkLink' => static fn (string $s, string $l, string $a): bool => !($l === 'portalUsers' && $a === Table::ACTION_EDIT)],
        );
        $this->assertTrue($res2['forbidden']);
        $this->assertSame([], $res2['related']);
        $this->assertFalse($res2['deleted']);

        // 3. Merged assignment link (teams) denied by checkAssignment -> Forbidden before any mutation.
        $res3 = $runSingleLinkScenario(
            Field::TEAMS,
            RelationType::MANY_MANY,
            Team::ENTITY_TYPE,
            FieldType::LINK_MULTIPLE,
            $teamEntity,
            [],
            checkAssignmentAllows: false,
        );
        $this->assertTrue($res3['forbidden']);
        $this->assertSame([], $res3['related']);
        $this->assertFalse($res3['deleted']);

        // 4. HAS_MANY (cases) with foreign record EDIT denied -> Forbidden before any mutation.
        $res4 = $runSingleLinkScenario(
            'cases',
            RelationType::HAS_MANY,
            'Case',
            null,
            $caseEntity,
            ['tryCheck' => static fn (string|Entity $s, ?string $a): bool => !($s === $caseEntity && $a === Table::ACTION_EDIT)],
        );
        $this->assertTrue($res4['forbidden']);
        $this->assertSame([], $res4['related']);
        $this->assertFalse($res4['deleted']);

        // 5. MANY_MANY linkMultiple (opportunities) with foreign record READ denied -> Forbidden before any mutation.
        $res5 = $runSingleLinkScenario(
            'opportunities',
            RelationType::MANY_MANY,
            'Opportunity',
            FieldType::LINK_MULTIPLE,
            $oppEntity,
            ['tryCheck' => static fn (string|Entity $s, ?string $a): bool => !($s === $oppEntity && $a === Table::ACTION_READ)],
        );
        $this->assertTrue($res5['forbidden']);
        $this->assertSame([], $res5['related']);
        $this->assertFalse($res5['deleted']);

        // 6. Authorized HAS_MANY record succeeds and relates.
        $res6 = $runSingleLinkScenario(
            'cases',
            RelationType::HAS_MANY,
            'Case',
            null,
            $caseEntity,
        );
        $this->assertFalse($res6['forbidden']);
        $this->assertSame(['case-1'], $res6['related']);
        $this->assertTrue($res6['deleted']);
        $this->assertTrue($res6['updated']);
    }

    public function testMergerUpdateNotesGuardsStreamEscalationDeletedAndUnreadableNotes(): void
    {
        $runScenario = function (bool $targetStream, bool $sourceStream, bool $canReadNote, bool $hasSourceNote = true): array {
            $target = $this->createMock(Entity::class);
            $target->method('getId')->willReturn('case-1');
            $target->method('getEntityType')->willReturn('Case');

            $source = $this->createMock(Entity::class);
            $source->method('getId')->willReturn('case-2');
            $source->method('getEntityType')->willReturn('Case');

            $note = $this->createMock(Note::class);
            $note->method('getId')->willReturn('note-1');

            $entityDefs = $this->createMock(EntityDefs::class);
            $entityDefs->method('getFieldList')->willReturn([]);
            $entityDefs->method('getAttributeNameList')->willReturn([]);
            $entityDefs->method('hasField')->willReturn(false);
            $entityDefs->method('getRelationList')->willReturn([]);

            $defs = $this->createMock(Defs::class);
            $defs->method('getEntity')->with('Case')->willReturn($entityDefs);
            $defs->method('tryGetEntity')->with('Case')->willReturn($entityDefs);

            $capturedWhere = null;
            $updateBuilder = $this->createMock(UpdateBuilder::class);
            $updateBuilder->method('in')->willReturnSelf();
            $updateBuilder->method('set')->willReturnSelf();
            $updateBuilder->method('where')->willReturnCallback(
                function (array $w) use (&$capturedWhere, $updateBuilder): UpdateBuilder {
                    $capturedWhere = $w;

                    return $updateBuilder;
                }
            );
            $updateBuilder->method('build')->willReturn($this->createMock(Update::class));

            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->method('update')->willReturn($updateBuilder);

            $tx = $this->createMock(TransactionManager::class);
            $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($tx);
            $em->method('getDefs')->willReturn($defs);
            $em->method('getQueryBuilder')->willReturn($queryBuilder);
            $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
            $em->method('getRDBRepository')->willReturnMap([
                ['Case', $this->createLockedRepositoryMock([$target, $source], 'Case')],
                [Note::ENTITY_TYPE, $this->createNotesRepositoryMock($hasSourceNote ? ['case-2' => [$note]] : [])],
            ]);

            $acl = $this->createMock(Acl::class);
            $acl->method('check')->willReturn(true);
            $acl->method('tryCheck')->willReturnCallback(
                static function (string|Entity $s, ?string $a) use ($target, $source, $targetStream, $sourceStream): bool {
                    if ($a === Table::ACTION_STREAM) {
                        if ($s === $target) {
                            return $targetStream;
                        }
                        if ($s === $source) {
                            return $sourceStream;
                        }
                    }

                    return true;
                }
            );
            $acl->method('checkEntityRead')->with($note)->willReturn($canReadNote);

            $recordService = $this->createMock(RecordService::class);
            $recordService->method('checkAssignment')->willReturn(true);
            $recordService->method('update')->willReturn($this->createMock(UpdateResult::class));
            $serviceContainer = $this->createMock(ServiceContainer::class);
            $serviceContainer->method('get')->with('Case')->willReturn($recordService);

            $merger = new Merger($acl, $this->createMock(Metadata::class), $em, $serviceContainer);
            $forbidden = false;
            try {
                $merger->process(new Params('Case', 'case-1'), ['case-2'], (object) []);
            } catch (Forbidden) {
                $forbidden = true;
            }

            return ['forbidden' => $forbidden, 'where' => $capturedWhere];
        };

        // 1. Escalation: target STREAM=true, source STREAM=false with source note -> Forbidden and NO updateNotes!
        $res1 = $runScenario(true, false, true);
        $this->assertTrue($res1['forbidden'], 'Merger must fail closed when source lacks STREAM access and has notes.');
        $this->assertNull($res1['where']);

        // 2. Target STREAM=false, source STREAM=true with source note -> Forbidden and NO updateNotes!
        $res2 = $runScenario(false, true, true);
        $this->assertTrue($res2['forbidden'], 'Merger must fail closed when target lacks STREAM access and source has notes.');
        $this->assertNull($res2['where']);

        // 3. Unreadable source note (e.g. portal internal note failing checkEntityRead) -> Forbidden and NO updateNotes!
        $res3 = $runScenario(true, true, false);
        $this->assertTrue($res3['forbidden'], 'Merger must fail closed when caller lacks read access to a source note.');
        $this->assertNull($res3['where']);

        // 4. Authorized stream + readable note -> updates ONLY authorized note IDs with deleted=false.
        $res4 = $runScenario(true, true, true);
        $this->assertFalse($res4['forbidden']);
        $this->assertIsArray($res4['where']);
        $this->assertSame(['note-1'], $res4['where']['id'] ?? null);
        $this->assertSame(['case-2'], $res4['where']['parentId'] ?? null);
        $this->assertSame(false, $res4['where']['deleted'] ?? null);

        // 5. No source notes when stream=false on both records -> succeeds without running updateNotes.
        $res5 = $runScenario(false, false, true, hasSourceNote: false);
        $this->assertFalse($res5['forbidden']);
        $this->assertNull($res5['where']);
    }

    public function testMergerValidatesIdsAndRejectsLockedTargetOrSourceRecords(): void
    {
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        // 1. Empty sourceIdList / non-string / empty / duplicate source ID -> BadRequest before DB access.
        $emNever = $this->createMock(EntityManager::class);
        $emNever->expects($this->never())->method('getTransactionManager');
        $mergerInvalid = new Merger($this->createMock(Acl::class), $this->createMock(Metadata::class), $emNever, $this->createMock(ServiceContainer::class));

        foreach ([
            ['acc-1', []],
            ['acc-1', ['']],
            ['acc-1', [123]],
            ['acc-1', ['acc-2', 'acc-2']],
        ] as $idx => [$targetId, $sourceIds]) {
            $caught = false;
            try {
                $mergerInvalid->process(new Params('Account', $targetId), $sourceIds, (object) []);
            } catch (BadRequest) {
                $caught = true;
            }
            $this->assertTrue($caught, "Expected BadRequest for invalid Merger IDs case #{$idx}.");
        }

        // 2. Locked target record -> Conflict before any mutation/delete.
        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getFieldList')->willReturn([]);
        $entityDefs->method('getAttributeNameList')->willReturn([]);
        $entityDefs->method('getRelationList')->willReturn([]);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
        $defs->method('tryGetEntity')->with('Account')->willReturn($entityDefs);

        $lockedTarget = $this->createMock(Entity::class);
        $lockedTarget->method('getId')->willReturn('acc-1');
        $lockedTarget->method('getEntityType')->willReturn('Account');
        $lockedTarget->method('hasAttribute')->with(Field::IS_LOCKED)->willReturn(true);
        $lockedTarget->method('get')->with(Field::IS_LOCKED)->willReturn(true);

        $unlockedSource = $this->createMock(Entity::class);
        $unlockedSource->method('getId')->willReturn('acc-2');
        $unlockedSource->method('getEntityType')->willReturn('Account');
        $unlockedSource->method('hasAttribute')->with(Field::IS_LOCKED)->willReturn(true);
        $unlockedSource->method('get')->with(Field::IS_LOCKED)->willReturn(false);

        $emLockedTarget = $this->createMock(EntityManager::class);
        $emLockedTarget->method('getTransactionManager')->willReturn($tx);
        $emLockedTarget->method('getDefs')->willReturn($defs);
        $emLockedTarget->method('getRDBRepository')->with('Account')->willReturn(
            $this->createLockedRepositoryMock([$lockedTarget, $unlockedSource], 'Account')
        );

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('check')->willReturn(true);

        $recordServiceNever = $this->createMock(RecordService::class);
        $recordServiceNever->expects($this->never())->method('delete');
        $recordServiceNever->expects($this->never())->method('update');
        $scNever = $this->createMock(ServiceContainer::class);
        $scNever->method('get')->with('Account')->willReturn($recordServiceNever);

        $caughtLockedTarget = false;
        try {
            (new Merger($aclAll, $this->createMock(Metadata::class), $emLockedTarget, $scNever))
                ->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);
        } catch (Conflict) {
            $caughtLockedTarget = true;
        }
        $this->assertTrue($caughtLockedTarget, 'Locked target record must throw Conflict.');

        // 3. Locked source record -> Conflict before any mutation/delete.
        $unlockedTarget = $this->createMock(Entity::class);
        $unlockedTarget->method('getId')->willReturn('acc-1');
        $unlockedTarget->method('getEntityType')->willReturn('Account');
        $unlockedTarget->method('hasAttribute')->with(Field::IS_LOCKED)->willReturn(true);
        $unlockedTarget->method('get')->with(Field::IS_LOCKED)->willReturn(false);

        $lockedSource = $this->createMock(Entity::class);
        $lockedSource->method('getId')->willReturn('acc-2');
        $lockedSource->method('getEntityType')->willReturn('Account');
        $lockedSource->method('hasAttribute')->with(Field::IS_LOCKED)->willReturn(true);
        $lockedSource->method('get')->with(Field::IS_LOCKED)->willReturn(true);

        $emLockedSource = $this->createMock(EntityManager::class);
        $emLockedSource->method('getTransactionManager')->willReturn($tx);
        $emLockedSource->method('getDefs')->willReturn($defs);
        $emLockedSource->method('getRDBRepository')->with('Account')->willReturn(
            $this->createLockedRepositoryMock([$unlockedTarget, $lockedSource], 'Account')
        );

        $recordServiceCheckAssign = $this->createMock(RecordService::class);
        $recordServiceCheckAssign->method('checkAssignment')->willReturn(true);
        $recordServiceCheckAssign->expects($this->never())->method('delete');
        $recordServiceCheckAssign->expects($this->never())->method('update');
        $scCheckAssign = $this->createMock(ServiceContainer::class);
        $scCheckAssign->method('get')->with('Account')->willReturn($recordServiceCheckAssign);

        $caughtLockedSource = false;
        try {
            (new Merger($aclAll, $this->createMock(Metadata::class), $emLockedSource, $scCheckAssign))
                ->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);
        } catch (Conflict) {
            $caughtLockedSource = true;
        }
        $this->assertTrue($caughtLockedSource, 'Locked source record must throw Conflict.');
    }

    public function testMergerMergesEntityDefsReadOnlyHasChildrenWhileBlockingEntityAclAndNonAdminReadOnlyLinks(): void
    {
        $runSingleHasChildren = function (string $linkName, bool $isAdmin, array $metadataMap): array {
            $target = $this->createMock(Entity::class);
            $target->method('getId')->willReturn('acc-1');
            $target->method('getEntityType')->willReturn('Account');

            $source = $this->createMock(Entity::class);
            $source->method('getId')->willReturn('acc-2');
            $source->method('getEntityType')->willReturn('Account');

            $rel = $this->createMock(RelationDefs::class);
            $rel->method('getName')->willReturn($linkName);
            $rel->method('getType')->willReturn(RelationType::HAS_CHILDREN);
            $rel->method('tryGetForeignEntityType')->willReturn('Meeting');
            $rel->method('tryGetForeignRelationName')->willReturn(Field::PARENT);

            $entityDefs = $this->createMock(EntityDefs::class);
            $entityDefs->method('getFieldList')->willReturn([]);
            $entityDefs->method('getAttributeNameList')->willReturn([]);
            $entityDefs->method('hasField')->willReturn(false);
            $entityDefs->method('getRelationList')->willReturn([$rel]);
            $entityDefs->method('tryGetRelation')->willReturnCallback(
                static fn (string $name): ?RelationDefs => $name === $linkName ? $rel : null
            );

            $foreignDefs = $this->createMock(EntityDefs::class);
            $foreignDefs->method('hasField')->with(Field::PARENT)->willReturn(true);

            $defs = $this->createMock(Defs::class);
            $defs->method('getEntity')->willReturnMap([
                ['Account', $entityDefs],
                ['Meeting', $foreignDefs],
            ]);
            $defs->method('tryGetEntity')->willReturnCallback(
                static fn (string $t): ?EntityDefs => match ($t) {
                    'Account' => $entityDefs,
                    'Meeting' => $foreignDefs,
                    default => null,
                }
            );

            $meeting = $this->createMock(Entity::class);
            $meeting->method('getId')->willReturn('meeting-1');
            $meeting->method('getEntityType')->willReturn('Meeting');

            $relatedIds = [];
            $srcRel = $this->createMock(RDBRelation::class);
            $srcRel->method('find')->willReturn(new EntityCollection([$meeting], 'Meeting'));
            $tgtRel = $this->createMock(RDBRelation::class);
            $tgtRel->method('relate')->willReturnCallback(
                static function (Entity $e) use (&$relatedIds): void {
                    $relatedIds[] = $e->getId();
                }
            );

            $tx = $this->createMock(TransactionManager::class);
            $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($tx);
            $em->method('getDefs')->willReturn($defs);
            $em->method('getRDBRepository')->willReturnMap([
                ['Account', $this->createLockedRepositoryMock([$target, $source], 'Account')],
                [Note::ENTITY_TYPE, $this->createNotesRepositoryMock()],
            ]);
            $em->method('getRelation')->willReturnCallback(
                static fn (Entity $e): RDBRelation => $e === $source ? $srcRel : $tgtRel
            );

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturnCallback(
                static fn (array $path): mixed => $metadataMap[implode('.', $path)] ?? null
            );

            $acl = $this->createMock(Acl::class);
            $acl->method('check')->willReturn(true);
            $acl->method('tryCheck')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('checkAdmin')->willReturn($isAdmin);
            // entityDefs.*.links.*.readOnly makes checkLink(..., ACTION_EDIT) return false,
            // while checkLink(..., ACTION_READ) and foreign parent link/field remain allowed.
            $acl->method('checkLink')->willReturnCallback(
                static fn (string $scope, string $link, string $action): bool =>
                    !($scope === 'Account' && $action === Table::ACTION_EDIT)
            );

            $recordService = $this->createMock(RecordService::class);
            $recordService->method('checkAssignment')->willReturn(true);
            $recordService->method('update')->willReturn($this->createMock(UpdateResult::class));
            $serviceContainer = $this->createMock(ServiceContainer::class);
            $serviceContainer->method('get')->with('Account')->willReturn($recordService);

            $merger = new Merger($acl, $metadata, $em, $serviceContainer);
            $forbidden = false;
            try {
                $merger->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);
            } catch (Forbidden) {
                $forbidden = true;
            }

            return ['forbidden' => $forbidden, 'related' => $relatedIds];
        };

        $meta = [
            'entityDefs.Account.links.meetingsChildren.readOnly' => true,
            'entityAcl.Account.links.lockedChildren' => ['readOnly' => true],
            'entityAcl.Account.links.restrictedChildren' => ['nonAdminReadOnly' => true],
        ];

        // 1. meetingsChildren (entityDefs readOnly only, parent-mirror HAS_CHILDREN) merges for non-admin and admin.
        $resNonAdminOk = $runSingleHasChildren('meetingsChildren', false, $meta);
        $this->assertFalse($resNonAdminOk['forbidden']);
        $this->assertSame(['meeting-1'], $resNonAdminOk['related']);

        $resAdminOk = $runSingleHasChildren('meetingsChildren', true, $meta);
        $this->assertFalse($resAdminOk['forbidden']);
        $this->assertSame(['meeting-1'], $resAdminOk['related']);

        // 2. entityAcl readOnly link fails closed with Forbidden for BOTH non-admin and admin.
        $resNonAdminLocked = $runSingleHasChildren('lockedChildren', false, $meta);
        $this->assertTrue($resNonAdminLocked['forbidden']);
        $this->assertSame([], $resNonAdminLocked['related']);

        $resAdminLocked = $runSingleHasChildren('lockedChildren', true, $meta);
        $this->assertTrue($resAdminLocked['forbidden']);
        $this->assertSame([], $resAdminLocked['related']);

        // 3. entityAcl nonAdminReadOnly link fails closed for non-admin, succeeds for admin.
        $resNonAdminRestricted = $runSingleHasChildren('restrictedChildren', false, $meta);
        $this->assertTrue($resNonAdminRestricted['forbidden']);
        $this->assertSame([], $resNonAdminRestricted['related']);

        $resAdminRestricted = $runSingleHasChildren('restrictedChildren', true, $meta);
        $this->assertFalse($resAdminRestricted['forbidden']);
        $this->assertSame(['meeting-1'], $resAdminRestricted['related']);
    }

    public function testMergerEnforcesExplicitLinkRequiredForeignAccessOnManyManyWithoutForeignScopeRead(): void
    {
        $runScenario = function (string $requiredForeignAction, bool $hasForeignScopeRead, bool $canEditRecord): array {
            $target = $this->createMock(Entity::class);
            $target->method('getId')->willReturn('case-1');
            $target->method('getEntityType')->willReturn('Case');

            $source = $this->createMock(Entity::class);
            $source->method('getId')->willReturn('case-2');
            $source->method('getEntityType')->willReturn('Case');

            $articlesRel = $this->createMock(RelationDefs::class);
            $articlesRel->method('getName')->willReturn('articles');
            $articlesRel->method('getType')->willReturn(RelationType::MANY_MANY);
            $articlesRel->method('tryGetForeignEntityType')->willReturn('KnowledgeBaseArticle');

            $entityDefs = $this->createMock(EntityDefs::class);
            $entityDefs->method('getFieldList')->willReturn([]);
            $entityDefs->method('getAttributeNameList')->willReturn([]);
            $entityDefs->method('hasField')->willReturn(false);
            $entityDefs->method('getRelationList')->willReturn([$articlesRel]);
            $entityDefs->method('tryGetRelation')->willReturnCallback(
                static fn (string $name): ?RelationDefs => $name === 'articles' ? $articlesRel : null
            );

            $defs = $this->createMock(Defs::class);
            $defs->method('getEntity')->with('Case')->willReturn($entityDefs);
            $defs->method('tryGetEntity')->willReturnCallback(
                static fn (string $t): ?EntityDefs => $t === 'Case' ? $entityDefs : null
            );

            $article = $this->createMock(Entity::class);
            $article->method('getId')->willReturn('kb-1');
            $article->method('getEntityType')->willReturn('KnowledgeBaseArticle');

            /** @var string[] $relatedIds */
            $relatedIds = [];
            $srcRel = $this->createMock(RDBRelation::class);
            $srcRel->method('find')->willReturn(new EntityCollection([$article], 'KnowledgeBaseArticle'));
            $tgtRel = $this->createMock(RDBRelation::class);
            $tgtRel->method('isRelated')->willReturn(false);
            $tgtRel->method('relate')->willReturnCallback(
                static function (Entity $e) use (&$relatedIds): void {
                    $relatedIds[] = $e->getId();
                }
            );

            $tx = $this->createMock(TransactionManager::class);
            $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($tx);
            $em->method('getDefs')->willReturn($defs);
            $em->method('getRDBRepository')->willReturnMap([
                ['Case', $this->createLockedRepositoryMock([$target, $source], 'Case')],
                [Note::ENTITY_TYPE, $this->createNotesRepositoryMock()],
            ]);
            $em->method('getRelation')->willReturnCallback(
                static fn (Entity $e): RDBRelation => $e === $source ? $srcRel : $tgtRel
            );

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturnCallback(
                static fn (array $path): mixed =>
                    $path === ['recordDefs', 'Case', 'relationships', 'articles', 'linkRequiredForeignAccess']
                        ? $requiredForeignAction
                        : null
            );

            $acl = $this->createMock(Acl::class);
            $acl->method('check')->willReturn(true);
            $acl->method('checkLink')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('tryCheck')->willReturnCallback(
                static function (string|Entity $subject, ?string $action) use ($article, $hasForeignScopeRead, $canEditRecord): bool {
                    if ($subject === $article) {
                        if ($action === Table::ACTION_READ) {
                            return $hasForeignScopeRead;
                        }

                        if ($action === Table::ACTION_EDIT) {
                            return $hasForeignScopeRead && $canEditRecord;
                        }
                    }

                    return true;
                }
            );

            $recordService = $this->createMock(RecordService::class);
            $recordService->method('checkAssignment')->willReturn(true);
            $recordService->method('update')->willReturn($this->createMock(UpdateResult::class));
            $serviceContainer = $this->createMock(ServiceContainer::class);
            $serviceContainer->method('get')->with('Case')->willReturn($recordService);

            $merger = new Merger($acl, $metadata, $em, $serviceContainer);
            $forbidden = false;
            try {
                $merger->process(new Params('Case', 'case-1'), ['case-2'], (object) []);
            } catch (Forbidden) {
                $forbidden = true;
            }

            return ['forbidden' => $forbidden, 'related' => $relatedIds];
        };

        // Explicit linkRequiredForeignAccess='edit' with NO foreign access MUST block linking with Forbidden!
        $res1 = $runScenario(Table::ACTION_EDIT, false, false);
        $this->assertTrue($res1['forbidden']);
        $this->assertSame([], $res1['related']);

        // Explicit linkRequiredForeignAccess='read' with NO foreign read MUST block linking with Forbidden!
        $res2 = $runScenario(Table::ACTION_READ, false, false);
        $this->assertTrue($res2['forbidden']);
        $this->assertSame([], $res2['related']);

        // Explicit linkRequiredForeignAccess='edit' WITH foreign read + edit record access succeeds.
        $res3 = $runScenario(Table::ACTION_EDIT, true, true);
        $this->assertFalse($res3['forbidden']);
        $this->assertSame(['kb-1'], $res3['related']);

        // Explicit linkRequiredForeignAccess='edit' WITH foreign read but NO record EDIT blocks linking with Forbidden.
        $res4 = $runScenario(Table::ACTION_EDIT, true, false);
        $this->assertTrue($res4['forbidden']);
        $this->assertSame([], $res4['related']);
    }
}
