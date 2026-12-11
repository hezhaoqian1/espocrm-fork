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
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Permission;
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
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateResult;
use Espo\Core\Utils\Metadata;
use Espo\Entities\EmailAddress;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\Repository;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\RelationType;
use Espo\Tools\Currency\Conversion\EntityConverter;
use Espo\Tools\Currency\Conversion\EntityConverterFactory;
use PDO;
use PDOStatement;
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
            'untrimmed targetCurrency' => (object) ['targetCurrency' => ' EUR '],
            'non-3-char targetCurrency' => (object) ['targetCurrency' => 'EVIL', 'rates' => (object) ['EVIL' => 1.0]],
            'unconfigured 3-char targetCurrency' => (object) ['targetCurrency' => 'ZZZ', 'rates' => (object) ['ZZZ' => 1.0]],
            'non-object rates array' => (object) ['targetCurrency' => 'EUR', 'rates' => ['EUR' => 1.1]],
            'unknown rate currency key' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['ZZZ' => 1.2, 'EUR' => 1.1]],
            'below minimum rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => 1e-15]],
            'scientific huge rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => 1e20]],
            'zero rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => 0]],
            'negative rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => -1.5]],
            'string rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => '1.1']],
            'INF rate' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => INF]],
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

    public function testConvertCurrencySeedsPartialCustomRatesFromConfiguredRatesAndHandlesNotImplemented(): void
    {
        // Case 1: Partial custom rates overlay onto configured rates so omitted source currency EUR remains available.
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
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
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
        $acl->method('tryCheck')->willReturn(true);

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
            Data::fromRaw((object) ['targetCurrency' => 'GBP', 'rates' => (object) ['GBP' => 1.3]])
        );

        $this->assertInstanceOf(CurrencyRates::class, $capturedRates);
        $this->assertTrue($capturedRates->hasRate('EUR'), 'Omitted configured source currency EUR must stay seeded.');
        $this->assertSame(1.1, $capturedRates->getRate('EUR'));
        $this->assertSame(1.3, $capturedRates->getRate('GBP'));
        $this->assertSame(1.0, $capturedRates->getRate('USD'));

        // Case 2: NotImplemented on scope edit check returns Forbidden instead of crashing.
        $aclNotImpl = $this->createMock(Acl::class);
        $aclNotImpl->method('checkScope')->willThrowException(new NotImplemented('No scope'));
        $aclNotImpl->method('tryCheck')->willReturn(false);

        $action2 = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $aclNotImpl,
            $this->createMock(EntityManager::class),
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );

        $this->expectException(Forbidden::class);
        $action2->process(new Params('Unscoped', 'id-1'), Data::fromRaw((object) ['targetCurrency' => 'USD']));
    }

    public function testConvertCurrencyRequiresReadAccessRejectsNonRdbSkipRebuildUntrimmedAndNumericKeysAndAllowsBaseCurrency(): void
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

        // 1. Untrimmed entityType / id -> BadRequest before ACL/DB.
        $aclUntrimmed = $this->createMock(Acl::class);
        $aclUntrimmed->expects($this->never())->method('tryCheck');
        $actionUntrimmed = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $aclUntrimmed,
            $this->createMock(EntityManager::class),
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );

        foreach ([[' Opportunity ', 'opp-1'], ['Opportunity', '   '], ['Opportunity', ' opp-1 ']] as $idx => [$et, $id]) {
            $caught = false;
            try {
                $actionUntrimmed->process(new Params($et, $id), Data::fromRaw((object) ['targetCurrency' => 'USD']));
            } catch (BadRequest) {
                $caught = true;
            }
            $this->assertTrue($caught, "Expected BadRequest for untrimmed ConvertCurrency params #{$idx}.");
        }

        // 2. Scope EDIT without READ -> Forbidden.
        $aclScopeNoRead = $this->createMock(Acl::class);
        $aclScopeNoRead->method('tryCheck')->willReturnCallback(
            static fn (string|Entity $s, ?string $a): bool => $a === Table::ACTION_EDIT
        );
        $emNever = $this->createMock(EntityManager::class);
        $emNever->expects($this->never())->method('getEntityById');
        $actionScopeNoRead = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $aclScopeNoRead,
            $emNever,
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );
        $caughtScopeNoRead = false;
        try {
            $actionScopeNoRead->process(new Params('Opportunity', 'opp-1'), Data::fromRaw((object) ['targetCurrency' => 'USD']));
        } catch (Forbidden) {
            $caughtScopeNoRead = true;
        }
        $this->assertTrue($caughtScopeNoRead, 'ConvertCurrency must require scope READ access.');

        // 3. Required field EDIT without READ -> Forbidden.
        $aclFieldNoRead = $this->createMock(Acl::class);
        $aclFieldNoRead->method('tryCheck')->willReturn(true);
        $aclFieldNoRead->method('checkField')->willReturnCallback(
            static fn (string $s, string $f, string $a): bool => $a === Table::ACTION_EDIT
        );
        $metadataRequired = $this->createMock(Metadata::class);
        $metadataRequired->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', 'Opportunity', 'currencyConversionAccessRequiredFieldList']
                ? ['amount']
                : null
        );
        $emRdb = $this->createMock(EntityManager::class);
        $emRdb->method('hasRepository')->willReturn(true);
        $emRdb->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $emRdb->expects($this->never())->method('getEntityById');

        $actionFieldNoRead = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $aclFieldNoRead,
            $emRdb,
            $metadataRequired,
            $configDataProvider,
            $user,
        );
        $caughtFieldNoRead = false;
        try {
            $actionFieldNoRead->process(new Params('Opportunity', 'opp-1'), Data::fromRaw((object) ['targetCurrency' => 'USD']));
        } catch (Forbidden) {
            $caughtFieldNoRead = true;
        }
        $this->assertTrue($caughtFieldNoRead, 'ConvertCurrency must require READ access to required currency fields.');

        // 4. Entity EDIT without READ -> Forbidden BEFORE saveEntity!
        $oppEntity = $this->createMock(CoreEntity::class);
        $emEntityNoRead = $this->createMock(EntityManager::class);
        $emEntityNoRead->method('hasRepository')->willReturn(true);
        $emEntityNoRead->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $emEntityNoRead->expects($this->once())->method('getEntityById')->with('Opportunity', 'opp-1')->willReturn($oppEntity);
        $emEntityNoRead->expects($this->never())->method('saveEntity');

        $aclEntityNoRead = $this->createMock(Acl::class);
        $aclEntityNoRead->method('tryCheck')->willReturnCallback(
            static function (string|Entity $s, ?string $a) use ($oppEntity): bool {
                if ($s === $oppEntity && $a === Table::ACTION_READ) {
                    return false;
                }

                return true;
            }
        );
        $actionEntityNoRead = new ConvertCurrency(
            $this->createMock(EntityConverterFactory::class),
            $aclEntityNoRead,
            $emEntityNoRead,
            $this->createMock(Metadata::class),
            $configDataProvider,
            $user,
        );
        $caughtEntityNoRead = false;
        try {
            $actionEntityNoRead->process(new Params('Opportunity', 'opp-1'), Data::fromRaw((object) ['targetCurrency' => 'USD']));
        } catch (Forbidden) {
            $caughtEntityNoRead = true;
        }
        $this->assertTrue($caughtEntityNoRead, 'ConvertCurrency must require entity READ access before saveEntity.');

        // 5. Non-RDB (Preferences), missing repository (Stream), and skipRebuild (Settings) -> Forbidden.
        $aclAllow = $this->createMock(Acl::class);
        $aclAllow->method('tryCheck')->willReturn(true);

        $emMissingRepo = $this->createMock(EntityManager::class);
        $emMissingRepo->method('hasRepository')->with('Stream')->willReturn(false);
        $emMissingRepo->expects($this->never())->method('getEntityById');

        $emNonRdb = $this->createMock(EntityManager::class);
        $emNonRdb->method('hasRepository')->with('Preferences')->willReturn(true);
        $emNonRdb->method('getRepository')->with('Preferences')->willReturn($this->createMock(Repository::class));
        $emNonRdb->expects($this->never())->method('getEntityById');

        $emSkipRebuild = $this->createMock(EntityManager::class);
        $emSkipRebuild->method('hasRepository')->with('Settings')->willReturn(true);
        $emSkipRebuild->method('getRepository')->with('Settings')->willReturn($this->createMock(RDBRepository::class));
        $emSkipRebuild->expects($this->never())->method('getEntityById');
        $metadataSkipRebuild = $this->createMock(Metadata::class);
        $metadataSkipRebuild->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['entityDefs', 'Settings', 'skipRebuild'] ? true : null
        );

        foreach ([
            ['Stream', $emMissingRepo, $this->createMock(Metadata::class)],
            ['Preferences', $emNonRdb, $this->createMock(Metadata::class)],
            ['Settings', $emSkipRebuild, $metadataSkipRebuild],
        ] as [$scope, $emCase, $metaCase]) {
            $act = new ConvertCurrency(
                $this->createMock(EntityConverterFactory::class),
                $aclAllow,
                $emCase,
                $metaCase,
                $configDataProvider,
                $user,
            );
            $caught = false;
            try {
                $act->process(new Params($scope, 'id-1'), Data::fromRaw((object) ['targetCurrency' => 'USD']));
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue($caught, "ConvertCurrency must reject unsupported scope '{$scope}' with Forbidden.");
        }

        // 6. Numeric JSON key {"123": 1.1} in rates -> BadRequest.
        $emNumeric = $this->createMock(EntityManager::class);
        $emNumeric->method('hasRepository')->willReturn(true);
        $emNumeric->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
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

        // 7. Base currency USD conversion succeeds without custom rates.
        $baseEntity = $this->createMock(CoreEntity::class);
        $emBase = $this->createMock(EntityManager::class);
        $emBase->method('hasRepository')->willReturn(true);
        $emBase->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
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
        $acl->method('tryCheck')->willReturn(true);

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

    public function testMergeRequiresScopeDeleteAccessAndValidSourceIdList(): void
    {
        // Case 1: Edit granted, Delete denied -> Forbidden.
        $aclNoDelete = $this->createMock(Acl::class);
        $aclNoDelete->method('checkScope')->willReturnMap([
            ['Account', Table::ACTION_EDIT, true],
            ['Account', Table::ACTION_DELETE, false],
        ]);
        $aclNoDelete->method('tryCheck')->willReturnMap([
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

        // Case 2: Invalid sourceIdList payloads -> BadRequest (no TypeError!).
        $aclAllow = $this->createMock(Acl::class);
        $aclAllow->method('tryCheck')->willReturn(true);
        $aclAllow->method('checkScope')->willReturn(true);

        $merge2 = new Merge($aclAllow, $merger);

        $badSourceLists = [
            [],
            ['a' => 'acc-2'],
            [123],
            [''],
            [' acc-2 '],
        ];

        foreach ($badSourceLists as $idx => $badList) {
            $caughtBad = false;
            try {
                $merge2->process(
                    new Params('Account', 'acc-1'),
                    Data::fromRaw((object) ['sourceIdList' => $badList, 'attributes' => (object) []])
                );
            } catch (BadRequest) {
                $caughtBad = true;
            }
            $this->assertTrue($caughtBad, "Expected BadRequest for invalid sourceIdList #{$idx}.");
        }
    }

    public function testMergerRejectsSelfMergeTargetIdAndRequiresTargetReadAccess(): void
    {
        $target = $this->createMock(Entity::class);
        $target->method('getId')->willReturn('acc-1');
        $target->method('getEntityType')->willReturn('Account');

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->expects($this->once())->method('getEntityById')->with('Account', 'acc-1')->willReturn($target);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('delete');
        $recordService->expects($this->never())->method('update');

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        // Case 1: Target in sourceIdList -> BadRequest BEFORE any DB fetch/mutation/delete!
        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('tryCheck')->willReturn(true);
        $aclAll->method('check')->willReturn(true);

        $merger = new Merger($aclAll, $this->createMock(Metadata::class), $em, $serviceContainer);

        $caughtSelf = false;
        try {
            $merger->process(new Params('Account', 'acc-1'), ['acc-1'], (object) []);
        } catch (BadRequest) {
            $caughtSelf = true;
        }
        $this->assertTrue($caughtSelf, 'Self-merge containing target ID in sourceIdList must throw BadRequest.');

        // Case 2: Scope READ+EDIT+DELETE allowed, target has EDIT but lacks READ -> reaches getEntityById and throws Forbidden("No read or edit access.")!
        $aclNoRead = $this->createMock(Acl::class);
        $aclNoRead->method('tryCheck')->willReturnCallback(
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

    public function testMergerSkipsForbiddenLinksDeduplicatesSourcesAndDeduplicatesEmailAddressesAndSkipsForbiddenEmailField(): void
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

        $sourceMeetingsRelation = $this->createMock(RDBRelation::class);
        $sourceMeetingsRelation->method('find')->willReturn(new EntityCollection([$meeting], 'Meeting'));

        $targetMeetingsRelation = $this->createMock(RDBRelation::class);
        $targetMeetingsRelation->expects($this->once())->method('relate')->with($meeting, null);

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

        $updateBuilder = $this->createMock(UpdateBuilder::class);
        $updateBuilder->method('in')->willReturnSelf();
        $updateBuilder->method('set')->willReturnSelf();
        $updateBuilder->method('where')->willReturnSelf();
        $updateBuilder->method('build')->willReturn($this->createMock(Update::class));

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('update')->willReturn($updateBuilder);

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn($queryBuilder);
        $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
        $em->method('getEntityById')->willReturnMap([
            ['Account', 'acc-1', $target],
            ['Account', 'acc-2', $source],
        ]);
        $em->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use (
                $target,
                $source,
                $sourceMeetingsRelation,
                $targetMeetingsRelation,
                $targetEmailRel,
                $sourceEmailRel,
            ): RDBRelation {
                if ($link === 'secretLinks') {
                    $this->fail('Forbidden link secretLinks must NOT be merged.');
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

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('check')->willReturn(true);
        $acl->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link): bool => $link !== 'secretLinks'
        );
        $acl->method('getScopeForbiddenLinkList')->willReturn(['secretLinks']);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $capturedUpdateData = null;
        $recordService = $this->createMock(RecordService::class);
        $recordService->method('checkAssignment')->willReturn(true);
        // Duplicate 'acc-2' in sourceIdList must only be deleted ONCE!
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
        $merger->process(new Params('Account', 'acc-1'), ['acc-2', 'acc-2'], (object) []);

        $this->assertInstanceOf(\stdClass::class, $capturedUpdateData);
        $this->assertObjectHasProperty('emailAddressData', $capturedUpdateData);
        $this->assertIsArray($capturedUpdateData->emailAddressData);
        // Duplicate SHARED@EXAMPLE.COM must be deduplicated -> only 2 unique addresses!
        $this->assertCount(2, $capturedUpdateData->emailAddressData);
    }

    public function testMergerSkipsReadingAndWritingForbiddenEmailAddressField(): void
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
        $entityDefs->method('hasField')->willReturnCallback(
            static fn (string $f): bool => $f === Field::EMAIL_ADDRESS
        );
        $entityDefs->method('getField')->with(Field::EMAIL_ADDRESS)->willReturn($emailFieldDefs);
        $entityDefs->method('getRelationList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
        $defs->method('tryGetEntity')->with('Account')->willReturn($entityDefs);

        $updateBuilder = $this->createMock(UpdateBuilder::class);
        $updateBuilder->method('in')->willReturnSelf();
        $updateBuilder->method('set')->willReturnSelf();
        $updateBuilder->method('where')->willReturnSelf();
        $updateBuilder->method('build')->willReturn($this->createMock(Update::class));

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('update')->willReturn($updateBuilder);

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn($queryBuilder);
        $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
        $em->method('getEntityById')->willReturnMap([
            ['Account', 'acc-1', $target],
            ['Account', 'acc-2', $source],
        ]);
        $em->expects($this->never())->method('getRelation');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturnMap([
            ['Account', Table::ACTION_READ, [Field::EMAIL_ADDRESS]],
            ['Account', Table::ACTION_EDIT, []],
        ]);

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
        $this->assertObjectNotHasProperty('emailAddressData', $capturedUpdateData);
    }

    public function testMergerRejectsNonStringEmailAndPhonePayloadsBeforeAnyMutation(): void
    {
        $target = $this->createMock(Entity::class);
        $target->method('getId')->willReturn('acc-1');
        $target->method('getEntityType')->willReturn('Account');

        $emailFieldDefs = $this->createMock(FieldDefs::class);
        $emailFieldDefs->method('getType')->willReturn(FieldType::EMAIL);

        $phoneFieldDefs = $this->createMock(FieldDefs::class);
        $phoneFieldDefs->method('getType')->willReturn(FieldType::PHONE);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getFieldList')->willReturn([]);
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

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($target);
        $em->expects($this->never())->method('getRelation');

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('checkAssignment')->willReturn(true);
        $recordService->expects($this->never())->method('delete');
        $recordService->expects($this->never())->method('update');

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $merger = new Merger($acl, $this->createMock(Metadata::class), $em, $serviceContainer);

        $malformedPayloads = [
            'emailAddress stdClass' => (object) ['emailAddress' => (object) ['x' => 1]],
            'emailAddress array' => (object) ['emailAddress' => ['a@b.com']],
            'phoneNumber stdClass' => (object) ['phoneNumber' => (object) ['x' => 1]],
            'phoneNumber array' => (object) ['phoneNumber' => ['+15551234567']],
        ];

        foreach ($malformedPayloads as $label => $payload) {
            $caught = false;
            try {
                $merger->process(new Params('Account', 'acc-1'), ['acc-2'], $payload);
            } catch (BadRequest) {
                $caught = true;
            }

            $this->assertTrue($caught, "Merger must reject malformed payload '{$label}' with BadRequest before mutation.");
        }
    }

    public function testMergerEnforcesRoleFieldAclPortalPermissionAssignmentAndForeignRecordAcls(): void
    {
        $target = $this->createMock(Entity::class);
        $target->method('getId')->willReturn('acc-1');
        $target->method('getEntityType')->willReturn('Account');

        $source = $this->createMock(Entity::class);
        $source->method('getId')->willReturn('acc-2');
        $source->method('getEntityType')->willReturn('Account');

        // 1. Role field-ACL forbidden field-backed link (collaborators)
        $forbiddenFieldRel = $this->createMock(RelationDefs::class);
        $forbiddenFieldRel->method('getName')->willReturn(Field::COLLABORATORS);
        $forbiddenFieldRel->method('getType')->willReturn(RelationType::MANY_MANY);
        $forbiddenFieldRel->method('tryGetForeignEntityType')->willReturn(User::ENTITY_TYPE);

        // 2. portalUsers link without portalPermission
        $portalUsersRel = $this->createMock(RelationDefs::class);
        $portalUsersRel->method('getName')->willReturn('portalUsers');
        $portalUsersRel->method('getType')->willReturn(RelationType::MANY_MANY);
        $portalUsersRel->method('tryGetForeignEntityType')->willReturn(User::ENTITY_TYPE);

        // 3. teams link with assignmentPermission = 'team' (1 allowed team, 1 secret team)
        $teamsRel = $this->createMock(RelationDefs::class);
        $teamsRel->method('getName')->willReturn(Field::TEAMS);
        $teamsRel->method('getType')->willReturn(RelationType::MANY_MANY);
        $teamsRel->method('tryGetForeignEntityType')->willReturn(Team::ENTITY_TYPE);

        // 4. HAS_MANY cases link (1 editable case, 1 unauthorized case)
        $casesRel = $this->createMock(RelationDefs::class);
        $casesRel->method('getName')->willReturn('cases');
        $casesRel->method('getType')->willReturn(RelationType::HAS_MANY);
        $casesRel->method('tryGetForeignEntityType')->willReturn('Case');

        // 5. MANY_MANY opportunities link where caller has scope READ=own (1 readable opp, 1 secret opp)
        $oppsRel = $this->createMock(RelationDefs::class);
        $oppsRel->method('getName')->willReturn('opportunities');
        $oppsRel->method('getType')->willReturn(RelationType::MANY_MANY);
        $oppsRel->method('tryGetForeignEntityType')->willReturn('Opportunity');

        // 6. assignedUsers link (1 allowed regular user, 1 portal user, 1 non-assignable user)
        $assignedUsersRel = $this->createMock(RelationDefs::class);
        $assignedUsersRel->method('getName')->willReturn(Field::ASSIGNED_USERS);
        $assignedUsersRel->method('getType')->willReturn(RelationType::MANY_MANY);
        $assignedUsersRel->method('tryGetForeignEntityType')->willReturn(User::ENTITY_TYPE);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getFieldList')->willReturn([]);
        $entityDefs->method('hasField')->willReturnCallback(
            static fn (string $f): bool => in_array($f, [Field::COLLABORATORS, Field::TEAMS, Field::ASSIGNED_USERS], true)
        );
        $entityDefs->method('getRelationList')->willReturn([
            $forbiddenFieldRel,
            $portalUsersRel,
            $teamsRel,
            $casesRel,
            $oppsRel,
            $assignedUsersRel,
        ]);
        $entityDefs->method('tryGetRelation')->willReturnMap([
            [Field::COLLABORATORS, $forbiddenFieldRel],
            ['portalUsers', $portalUsersRel],
            [Field::TEAMS, $teamsRel],
            ['cases', $casesRel],
            ['opportunities', $oppsRel],
            [Field::ASSIGNED_USERS, $assignedUsersRel],
        ]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $t): ?EntityDefs => $t === 'Account' ? $entityDefs : null
        );

        $ownTeam = $this->createMock(Team::class);
        $ownTeam->method('getId')->willReturn('team-own');
        $secretTeam = $this->createMock(Team::class);
        $secretTeam->method('getId')->willReturn('team-secret');

        $allowedCase = $this->createMock(Entity::class);
        $allowedCase->method('getId')->willReturn('case-ok');
        $deniedCase = $this->createMock(Entity::class);
        $deniedCase->method('getId')->willReturn('case-denied');

        $allowedOpp = $this->createMock(Entity::class);
        $allowedOpp->method('getId')->willReturn('opp-ok');
        $deniedOpp = $this->createMock(Entity::class);
        $deniedOpp->method('getId')->willReturn('opp-denied');

        $allowedUser = $this->createMock(User::class);
        $allowedUser->method('getId')->willReturn('user-ok');
        $allowedUser->method('getType')->willReturn(User::TYPE_REGULAR);
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('user-portal');
        $portalUser->method('getType')->willReturn(User::TYPE_PORTAL);
        $deniedUser = $this->createMock(User::class);
        $deniedUser->method('getId')->willReturn('user-denied');
        $deniedUser->method('getType')->willReturn(User::TYPE_REGULAR);

        $relatedByLink = [];
        $makeSourceRel = function (array $items): RDBRelation {
            $rel = $this->createMock(RDBRelation::class);
            $rel->method('find')->willReturn(new EntityCollection($items));

            return $rel;
        };
        $makeTargetRel = function (string $link) use (&$relatedByLink): RDBRelation {
            $rel = $this->createMock(RDBRelation::class);
            $rel->method('relate')->willReturnCallback(
                function (Entity $e) use ($link, &$relatedByLink): void {
                    $relatedByLink[$link][] = $e->getId();
                }
            );

            return $rel;
        };

        $sourceRels = [
            Field::TEAMS => $makeSourceRel([$ownTeam, $secretTeam]),
            'cases' => $makeSourceRel([$allowedCase, $deniedCase]),
            'opportunities' => $makeSourceRel([$allowedOpp, $deniedOpp]),
            Field::ASSIGNED_USERS => $makeSourceRel([$allowedUser, $portalUser, $deniedUser]),
        ];
        $targetRels = [
            Field::TEAMS => $makeTargetRel(Field::TEAMS),
            'cases' => $makeTargetRel('cases'),
            'opportunities' => $makeTargetRel('opportunities'),
            Field::ASSIGNED_USERS => $makeTargetRel(Field::ASSIGNED_USERS),
        ];

        $updateBuilder = $this->createMock(UpdateBuilder::class);
        $updateBuilder->method('in')->willReturnSelf();
        $updateBuilder->method('set')->willReturnSelf();
        $updateBuilder->method('where')->willReturnSelf();
        $updateBuilder->method('build')->willReturn($this->createMock(Update::class));
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('update')->willReturn($updateBuilder);

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn($queryBuilder);
        $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
        $em->method('getEntityById')->willReturnMap([
            ['Account', 'acc-1', $target],
            ['Account', 'acc-2', $source],
        ]);
        $em->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use ($source, $sourceRels, $targetRels): RDBRelation {
                if (in_array($link, [Field::COLLABORATORS, 'portalUsers'], true)) {
                    $this->fail("Link '{$link}' must be skipped by Merger ACL checks.");
                }

                return $e === $source ? $sourceRels[$link] : $targetRels[$link];
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturnMap([
            ['Account', Table::ACTION_READ, []],
            ['Account', Table::ACTION_EDIT, [Field::COLLABORATORS]],
        ]);
        $acl->method('getPermissionLevel')->willReturnMap([
            [Permission::ASSIGNMENT, Table::LEVEL_TEAM],
            [Permission::PORTAL, Table::LEVEL_NO],
        ]);
        $acl->method('checkOwnershipOwn')->willReturnCallback(
            static fn (Entity $e): bool => $e === $ownTeam
        );
        $acl->method('checkAssignmentPermission')->willReturnCallback(
            static fn (User|string $u): bool => $u === $allowedUser
        );
        $acl->method('tryCheck')->willReturnCallback(
            static function (string|Entity $subject, ?string $action) use ($deniedCase, $deniedOpp): bool {
                if ($subject === $deniedCase && $action === Table::ACTION_EDIT) {
                    return false;
                }
                if ($subject === $deniedOpp && $action === Table::ACTION_READ) {
                    return false;
                }

                return true;
            }
        );
        $acl->method('checkField')->willReturn(true);

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('checkAssignment')->willReturn(true);
        $recordService->expects($this->once())->method('delete');
        $recordService->expects($this->once())->method('update')->willReturn($this->createMock(UpdateResult::class));
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        $merger = new Merger($acl, $this->createMock(Metadata::class), $em, $serviceContainer);
        $merger->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);

        $this->assertSame(['team-own'], $relatedByLink[Field::TEAMS] ?? []);
        $this->assertSame(['case-ok'], $relatedByLink['cases'] ?? []);
        $this->assertSame(['opp-ok'], $relatedByLink['opportunities'] ?? []);
        $this->assertSame(['user-ok'], $relatedByLink[Field::ASSIGNED_USERS] ?? []);
    }

    public function testMergerUpdateNotesGuardsStreamEscalationDeletedAndPortalInternalNotes(): void
    {
        $runScenario = function (bool $targetStream, bool $sourceStream, bool $canReadInternal): ?array {
            $target = $this->createMock(Entity::class);
            $target->method('getId')->willReturn('case-1');
            $target->method('getEntityType')->willReturn('Case');

            $source = $this->createMock(Entity::class);
            $source->method('getId')->willReturn('case-2');
            $source->method('getEntityType')->willReturn('Case');

            $entityDefs = $this->createMock(EntityDefs::class);
            $entityDefs->method('getFieldList')->willReturn([]);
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
            $em->method('hasRepository')->willReturn(true);
            $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
            $em->method('getDefs')->willReturn($defs);
            $em->method('getQueryBuilder')->willReturn($queryBuilder);
            $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
            $em->method('getEntityById')->willReturnMap([
                ['Case', 'case-1', $target],
                ['Case', 'case-2', $source],
            ]);

            $acl = $this->createMock(Acl::class);
            $acl->method('getScopeForbiddenFieldList')->willReturn([]);
            $acl->method('getScopeForbiddenLinkList')->willReturn([]);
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
            $acl->method('checkField')->willReturnCallback(
                static fn (string $scope, string $field, string $action): bool =>
                    !($scope === Note::ENTITY_TYPE && $field === 'isInternal' && $action === Table::ACTION_READ) || $canReadInternal
            );

            $recordService = $this->createMock(RecordService::class);
            $recordService->method('checkAssignment')->willReturn(true);
            $recordService->method('update')->willReturn($this->createMock(UpdateResult::class));
            $serviceContainer = $this->createMock(ServiceContainer::class);
            $serviceContainer->method('get')->with('Case')->willReturn($recordService);

            $merger = new Merger($acl, $this->createMock(Metadata::class), $em, $serviceContainer);
            $merger->process(new Params('Case', 'case-1'), ['case-2'], (object) []);

            return $capturedWhere;
        };

        // 1. Escalation: target STREAM=true, source STREAM=false -> updateNotes MUST be skipped!
        $this->assertNull(
            $runScenario(true, false, true),
            'Merger must NOT move stream notes from a source record lacking STREAM access onto a stream-readable target.'
        );

        // 2. Portal user (cannot read Note.isInternal): must restrict to deleted=false AND isInternal=false!
        $portalWhere = $runScenario(true, true, false);
        $this->assertIsArray($portalWhere);
        $this->assertSame(false, $portalWhere['deleted'] ?? null);
        $this->assertSame(false, $portalWhere['isInternal'] ?? null);

        // 3. Regular user with stream=no on both records (ActionTest::testActionMerge1 semantics): moves non-deleted notes.
        $regularWhere = $runScenario(false, false, true);
        $this->assertIsArray($regularWhere);
        $this->assertSame(false, $regularWhere['deleted'] ?? null);
        $this->assertArrayNotHasKey('isInternal', $regularWhere);
    }

    public function testMergerRejectsUntrimmedNonRdbSkipRebuildAndHandlesMissingForeignRelationInColumnMap(): void
    {
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());
        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        // 1. Untrimmed entityType -> BadRequest.
        $emUntrimmed = $this->createMock(EntityManager::class);
        $emUntrimmed->method('getTransactionManager')->willReturn($tx);
        $emUntrimmed->expects($this->never())->method('getEntityById');
        $mergerUntrimmed = new Merger($acl, $this->createMock(Metadata::class), $emUntrimmed, $this->createMock(ServiceContainer::class));
        $caughtUntrimmed = false;
        try {
            $mergerUntrimmed->process(new Params(' Account ', 'acc-1'), ['acc-2'], (object) []);
        } catch (BadRequest) {
            $caughtUntrimmed = true;
        }
        $this->assertTrue($caughtUntrimmed, 'Merger must reject untrimmed entityType with BadRequest.');

        // 2. Stream (no repo), Preferences (non-RDB), Settings (skipRebuild) -> Forbidden.
        $emStream = $this->createMock(EntityManager::class);
        $emStream->method('getTransactionManager')->willReturn($tx);
        $emStream->method('hasRepository')->with('Stream')->willReturn(false);

        $emPref = $this->createMock(EntityManager::class);
        $emPref->method('getTransactionManager')->willReturn($tx);
        $emPref->method('hasRepository')->with('Preferences')->willReturn(true);
        $emPref->method('getRepository')->with('Preferences')->willReturn($this->createMock(Repository::class));

        $emSettings = $this->createMock(EntityManager::class);
        $emSettings->method('getTransactionManager')->willReturn($tx);
        $emSettings->method('hasRepository')->with('Settings')->willReturn(true);
        $emSettings->method('getRepository')->with('Settings')->willReturn($this->createMock(RDBRepository::class));
        $metaSettings = $this->createMock(Metadata::class);
        $metaSettings->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['entityDefs', 'Settings', 'skipRebuild'] ? true : null
        );

        foreach ([
            ['Stream', $emStream, $this->createMock(Metadata::class)],
            ['Preferences', $emPref, $this->createMock(Metadata::class)],
            ['Settings', $emSettings, $metaSettings],
        ] as [$scope, $emCase, $metaCase]) {
            $m = new Merger($acl, $metaCase, $emCase, $this->createMock(ServiceContainer::class));
            $caught = false;
            try {
                $m->process(new Params($scope, 'id-1'), ['id-2'], (object) []);
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue($caught, "Merger must reject unsupported scope '{$scope}' with Forbidden.");
        }

        // 3. Missing foreign entity/relation in getLinkColumnAttributeMap does NOT crash with RuntimeException!
        $target = $this->createMock(Entity::class);
        $target->method('getId')->willReturn('acc-1');
        $target->method('getEntityType')->willReturn('Account');
        $source = $this->createMock(Entity::class);
        $source->method('getId')->willReturn('acc-2');
        $source->method('getEntityType')->willReturn('Account');

        $danglingManyMany = $this->createMock(RelationDefs::class);
        $danglingManyMany->method('getName')->willReturn('customItems');
        $danglingManyMany->method('getType')->willReturn(RelationType::MANY_MANY);
        $danglingManyMany->method('hasForeignEntityType')->willReturn(true);
        $danglingManyMany->method('hasForeignRelationName')->willReturn(true);
        $danglingManyMany->method('getForeignEntityType')->willReturn('MissingForeign');
        $danglingManyMany->method('tryGetForeignEntityType')->willReturn('MissingForeign');
        $danglingManyMany->method('getForeignRelationName')->willReturn('missingReverse');

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getFieldList')->willReturn([]);
        $entityDefs->method('hasField')->willReturn(false);
        $entityDefs->method('getRelationList')->willReturn([$danglingManyMany]);
        $entityDefs->method('tryGetRelation')->with('customItems')->willReturn($danglingManyMany);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            static function (string $t) use ($entityDefs): EntityDefs {
                if ($t === 'Account') {
                    return $entityDefs;
                }

                throw new \RuntimeException("Entity '{$t}' does not exist.");
            }
        );
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $t): ?EntityDefs => $t === 'Account' ? $entityDefs : null
        );

        $relatedItem = $this->createMock(Entity::class);
        $relatedItem->method('getId')->willReturn('item-1');
        $srcRel = $this->createMock(RDBRelation::class);
        $srcRel->method('find')->willReturn(new EntityCollection([$relatedItem]));
        $tgtRel = $this->createMock(RDBRelation::class);
        $tgtRel->expects($this->once())->method('relate')->with($relatedItem, null);

        $updateBuilder = $this->createMock(UpdateBuilder::class);
        $updateBuilder->method('in')->willReturnSelf();
        $updateBuilder->method('set')->willReturnSelf();
        $updateBuilder->method('where')->willReturnSelf();
        $updateBuilder->method('build')->willReturn($this->createMock(Update::class));
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('update')->willReturn($updateBuilder);

        $emMissingForeign = $this->createMock(EntityManager::class);
        $emMissingForeign->method('getTransactionManager')->willReturn($tx);
        $emMissingForeign->method('hasRepository')->willReturn(true);
        $emMissingForeign->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $emMissingForeign->method('getDefs')->willReturn($defs);
        $emMissingForeign->method('getQueryBuilder')->willReturn($queryBuilder);
        $emMissingForeign->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
        $emMissingForeign->method('getEntityById')->willReturnMap([
            ['Account', 'acc-1', $target],
            ['Account', 'acc-2', $source],
        ]);
        $emMissingForeign->method('getRelation')->willReturnCallback(
            static fn (Entity $e): RDBRelation => $e === $source ? $srcRel : $tgtRel
        );

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('tryCheck')->willReturn(true);
        $aclAll->method('checkLink')->willReturn(true);
        $aclAll->method('checkField')->willReturn(true);
        $aclAll->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAll->method('getScopeForbiddenLinkList')->willReturn([]);

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('checkAssignment')->willReturn(true);
        $recordService->expects($this->once())->method('update')->willReturn($this->createMock(UpdateResult::class));
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        $mergerMissing = new Merger($aclAll, $this->createMock(Metadata::class), $emMissingForeign, $serviceContainer);
        $mergerMissing->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);
    }

    public function testMergerMergesEntityDefsReadOnlyHasChildrenWhileSkippingEntityAclAndNonAdminReadOnlyLinks(): void
    {
        $runScenario = function (bool $isAdmin): array {
            $target = $this->createMock(Entity::class);
            $target->method('getId')->willReturn('acc-1');
            $target->method('getEntityType')->willReturn('Account');

            $source = $this->createMock(Entity::class);
            $source->method('getId')->willReturn('acc-2');
            $source->method('getEntityType')->willReturn('Account');

            $meetingsChildrenRel = $this->createMock(RelationDefs::class);
            $meetingsChildrenRel->method('getName')->willReturn('meetingsChildren');
            $meetingsChildrenRel->method('getType')->willReturn(RelationType::HAS_CHILDREN);
            $meetingsChildrenRel->method('tryGetForeignEntityType')->willReturn('Meeting');

            $entityAclReadOnlyRel = $this->createMock(RelationDefs::class);
            $entityAclReadOnlyRel->method('getName')->willReturn('lockedTasks');
            $entityAclReadOnlyRel->method('getType')->willReturn(RelationType::HAS_MANY);
            $entityAclReadOnlyRel->method('tryGetForeignEntityType')->willReturn('Task');

            $nonAdminReadOnlyRel = $this->createMock(RelationDefs::class);
            $nonAdminReadOnlyRel->method('getName')->willReturn('restrictedLinks');
            $nonAdminReadOnlyRel->method('getType')->willReturn(RelationType::MANY_MANY);
            $nonAdminReadOnlyRel->method('tryGetForeignEntityType')->willReturn('CustomItem');

            $entityDefs = $this->createMock(EntityDefs::class);
            $entityDefs->method('getFieldList')->willReturn([]);
            $entityDefs->method('hasField')->willReturn(false);
            $entityDefs->method('getRelationList')->willReturn([
                $meetingsChildrenRel,
                $entityAclReadOnlyRel,
                $nonAdminReadOnlyRel,
            ]);
            $entityDefs->method('tryGetRelation')->willReturnMap([
                ['meetingsChildren', $meetingsChildrenRel],
                ['lockedTasks', $entityAclReadOnlyRel],
                ['restrictedLinks', $nonAdminReadOnlyRel],
            ]);

            $defs = $this->createMock(Defs::class);
            $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
            $defs->method('tryGetEntity')->willReturnCallback(
                static fn (string $t): ?EntityDefs => $t === 'Account' ? $entityDefs : null
            );

            $meeting = $this->createMock(Entity::class);
            $meeting->method('getId')->willReturn('meeting-1');
            $task = $this->createMock(Entity::class);
            $task->method('getId')->willReturn('task-1');
            $customItem = $this->createMock(Entity::class);
            $customItem->method('getId')->willReturn('item-1');

            /** @var array<string, string[]> $relatedByLink */
            $relatedByLink = [];
            $makeSourceRel = function (array $items): RDBRelation {
                $rel = $this->createMock(RDBRelation::class);
                $rel->method('find')->willReturn(new EntityCollection($items));

                return $rel;
            };
            $makeTargetRel = function (string $link) use (&$relatedByLink): RDBRelation {
                $rel = $this->createMock(RDBRelation::class);
                $rel->method('relate')->willReturnCallback(
                    function (Entity $e) use ($link, &$relatedByLink): void {
                        $relatedByLink[$link][] = $e->getId();
                    }
                );

                return $rel;
            };

            $sourceRels = [
                'meetingsChildren' => $makeSourceRel([$meeting]),
                'lockedTasks' => $makeSourceRel([$task]),
                'restrictedLinks' => $makeSourceRel([$customItem]),
            ];
            $targetRels = [
                'meetingsChildren' => $makeTargetRel('meetingsChildren'),
                'lockedTasks' => $makeTargetRel('lockedTasks'),
                'restrictedLinks' => $makeTargetRel('restrictedLinks'),
            ];

            $updateBuilder = $this->createMock(UpdateBuilder::class);
            $updateBuilder->method('in')->willReturnSelf();
            $updateBuilder->method('set')->willReturnSelf();
            $updateBuilder->method('where')->willReturnSelf();
            $updateBuilder->method('build')->willReturn($this->createMock(Update::class));
            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->method('update')->willReturn($updateBuilder);

            $tx = $this->createMock(TransactionManager::class);
            $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($tx);
            $em->method('hasRepository')->willReturn(true);
            $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
            $em->method('getDefs')->willReturn($defs);
            $em->method('getQueryBuilder')->willReturn($queryBuilder);
            $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
            $em->method('getEntityById')->willReturnMap([
                ['Account', 'acc-1', $target],
                ['Account', 'acc-2', $source],
            ]);
            $em->method('getRelation')->willReturnCallback(
                static fn (Entity $e, string $link): RDBRelation =>
                    $e === $source ? $sourceRels[$link] : $targetRels[$link]
            );

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturnCallback(
                static function (array $path): mixed {
                    // meetingsChildren is readOnly in entityDefs (UI-only), NOT in entityAcl.
                    if ($path === ['entityDefs', 'Account', 'links', 'meetingsChildren', 'readOnly']) {
                        return true;
                    }

                    // lockedTasks is explicitly readOnly in entityAcl (security restriction).
                    if ($path === ['entityAcl', 'Account', 'links', 'lockedTasks', 'readOnly']) {
                        return true;
                    }

                    return null;
                }
            );

            $acl = $this->createMock(Acl::class);
            $acl->method('tryCheck')->willReturn(true);
            $acl->method('checkLink')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('checkAdmin')->willReturn($isAdmin);
            $acl->method('getScopeForbiddenFieldList')->willReturn([]);
            // Real AclManager::getScopeForbiddenLinkList($scope, ACTION_EDIT) includes entityDefs.*.links.*.readOnly!
            $acl->method('getScopeForbiddenLinkList')->willReturn(
                $isAdmin
                    ? ['meetingsChildren', 'lockedTasks']
                    : ['meetingsChildren', 'lockedTasks', 'restrictedLinks']
            );
            $acl->method('getScopeRestrictedLinkList')->willReturnCallback(
                static fn (string $scope, string|array $type): array =>
                    $type === GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY ? ['restrictedLinks'] : []
            );

            $recordService = $this->createMock(RecordService::class);
            $recordService->method('checkAssignment')->willReturn(true);
            $recordService->expects($this->once())->method('update')->willReturn($this->createMock(UpdateResult::class));
            $serviceContainer = $this->createMock(ServiceContainer::class);
            $serviceContainer->method('get')->with('Account')->willReturn($recordService);

            $merger = new Merger($acl, $metadata, $em, $serviceContainer);
            $merger->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);

            return $relatedByLink;
        };

        // Non-admin: meetingsChildren MUST merge; lockedTasks (entityAcl readOnly) and restrictedLinks (nonAdminReadOnly) skipped.
        $nonAdminRelated = $runScenario(false);
        $this->assertSame(['meeting-1'], $nonAdminRelated['meetingsChildren'] ?? [], 'meetingsChildren (entityDefs readOnly) must be merged for non-admin.');
        $this->assertArrayNotHasKey('lockedTasks', $nonAdminRelated, 'entityAcl readOnly link must be skipped for non-admin.');
        $this->assertArrayNotHasKey('restrictedLinks', $nonAdminRelated, 'nonAdminReadOnly link must be skipped for non-admin.');

        // Admin: meetingsChildren AND restrictedLinks merge; lockedTasks (entityAcl readOnly) still skipped.
        $adminRelated = $runScenario(true);
        $this->assertSame(['meeting-1'], $adminRelated['meetingsChildren'] ?? [], 'meetingsChildren (entityDefs readOnly) must be merged for admin.');
        $this->assertArrayNotHasKey('lockedTasks', $adminRelated, 'entityAcl readOnly link must be skipped even for admin.');
        $this->assertSame(['item-1'], $adminRelated['restrictedLinks'] ?? [], 'nonAdminReadOnly link must be merged for admin.');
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
            $entityDefs->method('hasField')->willReturn(false);
            $entityDefs->method('getRelationList')->willReturn([$articlesRel]);
            $entityDefs->method('tryGetRelation')->with('articles')->willReturn($articlesRel);

            $defs = $this->createMock(Defs::class);
            $defs->method('getEntity')->with('Case')->willReturn($entityDefs);
            $defs->method('tryGetEntity')->willReturnCallback(
                static fn (string $t): ?EntityDefs => $t === 'Case' ? $entityDefs : null
            );

            $article = $this->createMock(Entity::class);
            $article->method('getId')->willReturn('kb-1');

            /** @var string[] $relatedIds */
            $relatedIds = [];
            $srcRel = $this->createMock(RDBRelation::class);
            $srcRel->method('find')->willReturn(new EntityCollection([$article]));
            $tgtRel = $this->createMock(RDBRelation::class);
            $tgtRel->method('relate')->willReturnCallback(
                static function (Entity $e) use (&$relatedIds): void {
                    $relatedIds[] = $e->getId();
                }
            );

            $updateBuilder = $this->createMock(UpdateBuilder::class);
            $updateBuilder->method('in')->willReturnSelf();
            $updateBuilder->method('set')->willReturnSelf();
            $updateBuilder->method('where')->willReturnSelf();
            $updateBuilder->method('build')->willReturn($this->createMock(Update::class));
            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->method('update')->willReturn($updateBuilder);

            $tx = $this->createMock(TransactionManager::class);
            $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($tx);
            $em->method('hasRepository')->willReturn(true);
            $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
            $em->method('getDefs')->willReturn($defs);
            $em->method('getQueryBuilder')->willReturn($queryBuilder);
            $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
            $em->method('getEntityById')->willReturnMap([
                ['Case', 'case-1', $target],
                ['Case', 'case-2', $source],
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
            $acl->method('checkLink')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('getScopeForbiddenFieldList')->willReturn([]);
            $acl->method('getScopeRestrictedLinkList')->willReturn([]);
            $acl->method('tryCheck')->willReturnCallback(
                static function (string|Entity $subject, ?string $action) use ($article, $hasForeignScopeRead, $canEditRecord): bool {
                    if ($subject === 'KnowledgeBaseArticle') {
                        if ($action === Table::ACTION_READ) {
                            return $hasForeignScopeRead;
                        }

                        if ($action === Table::ACTION_EDIT) {
                            return $hasForeignScopeRead;
                        }
                    }

                    if ($subject === $article) {
                        if ($action === Table::ACTION_READ) {
                            return $hasForeignScopeRead;
                        }

                        if ($action === Table::ACTION_EDIT) {
                            return $canEditRecord;
                        }
                    }

                    return true;
                }
            );

            $recordService = $this->createMock(RecordService::class);
            $recordService->method('checkAssignment')->willReturn(true);
            $recordService->expects($this->once())->method('update')->willReturn($this->createMock(UpdateResult::class));
            $serviceContainer = $this->createMock(ServiceContainer::class);
            $serviceContainer->method('get')->with('Case')->willReturn($recordService);

            $merger = new Merger($acl, $metadata, $em, $serviceContainer);
            $merger->process(new Params('Case', 'case-1'), ['case-2'], (object) []);

            return $relatedIds;
        };

        // Explicit linkRequiredForeignAccess='edit' with NO foreign scope read MUST block linking!
        $this->assertSame(
            [],
            $runScenario(Table::ACTION_EDIT, false, false),
            "MANY_MANY linkRequiredForeignAccess='edit' must be enforced even when foreign scope READ is false."
        );

        // Explicit linkRequiredForeignAccess='read' with NO foreign scope read MUST block linking!
        $this->assertSame(
            [],
            $runScenario(Table::ACTION_READ, false, false),
            "MANY_MANY linkRequiredForeignAccess='read' must be enforced even when foreign scope READ is false."
        );

        // Explicit linkRequiredForeignAccess='edit' WITH foreign scope read + edit record access succeeds.
        $this->assertSame(
            ['kb-1'],
            $runScenario(Table::ACTION_EDIT, true, true),
            "MANY_MANY linkRequiredForeignAccess='edit' should relate when caller has READ and EDIT."
        );

        // Explicit linkRequiredForeignAccess='edit' WITH foreign scope read but NO record EDIT blocks linking.
        $this->assertSame(
            [],
            $runScenario(Table::ACTION_EDIT, true, false),
            "MANY_MANY linkRequiredForeignAccess='edit' must block when caller lacks record EDIT."
        );
    }

    public function testMergerBatchPrefetchesEntityTeamAndCollaboratorsForRelatedCoreEntities(): void
    {
        $target = $this->createMock(Entity::class);
        $target->method('getId')->willReturn('acc-1');
        $target->method('getEntityType')->willReturn('Account');

        $source = $this->createMock(Entity::class);
        $source->method('getId')->willReturn('acc-2');
        $source->method('getEntityType')->willReturn('Account');

        $casesRel = $this->createMock(RelationDefs::class);
        $casesRel->method('getName')->willReturn('cases');
        $casesRel->method('getType')->willReturn(RelationType::HAS_MANY);
        $casesRel->method('tryGetForeignEntityType')->willReturn('Case');

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getFieldList')->willReturn([]);
        $entityDefs->method('hasField')->willReturn(false);
        $entityDefs->method('getRelationList')->willReturn([$casesRel]);
        $entityDefs->method('tryGetRelation')->with('cases')->willReturn($casesRel);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $t): ?EntityDefs => $t === 'Account' ? $entityDefs : null
        );

        $updateBuilder = $this->createMock(UpdateBuilder::class);
        $updateBuilder->method('in')->willReturnSelf();
        $updateBuilder->method('set')->willReturnSelf();
        $updateBuilder->method('where')->willReturnSelf();
        $updateBuilder->method('build')->willReturn($this->createMock(Update::class));
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('update')->willReturn($updateBuilder);

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        /** @var Select[] $executedSelects */
        $executedSelects = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (object $query) use (&$executedSelects): PDOStatement {
                $stmt = $this->createMock(PDOStatement::class);

                if ($query instanceof Select) {
                    $executedSelects[] = $query;

                    if ($query->getFrom() === Team::RELATIONSHIP_ENTITY_TEAM) {
                        $stmt->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([
                            ['entityId' => 'case-1', 'teamId' => 'team-allowed'],
                            ['entityId' => 'case-2', 'teamId' => 'team-other'],
                        ]);
                    } elseif ($query->getFrom() === User::RELATIONSHIP_ENTITY_COLLABORATOR) {
                        $stmt->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([
                            ['entityId' => 'case-1', 'userId' => 'user-1'],
                        ]);
                    } else {
                        $stmt->method('fetchAll')->willReturn([]);
                    }
                }

                return $stmt;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn($queryBuilder);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        // Per-entity loadLinkMultipleField() calls getRDBRepository('Case')->getRelation(...) — MUST NEVER happen!
        $em->expects($this->never())->method('getRDBRepository');
        $em->method('getEntityById')->willReturnMap([
            ['Account', 'acc-1', $target],
            ['Account', 'acc-2', $source],
        ]);

        $caseOrmDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'teamsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true],
                'collaboratorsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true],
            ],
            'relations' => [
                'teams' => ['type' => Entity::MANY_MANY, 'entity' => Team::ENTITY_TYPE, 'relationName' => 'entityTeam'],
                'collaborators' => ['type' => Entity::MANY_MANY, 'entity' => User::ENTITY_TYPE, 'relationName' => 'entityCollaborator'],
            ],
        ];
        $case1 = new CoreEntity('Case', $caseOrmDefs, $em);
        $case1->set('id', 'case-1');
        $case1->setAsNotNew();

        $case2 = new CoreEntity('Case', $caseOrmDefs, $em);
        $case2->set('id', 'case-2');
        $case2->setAsNotNew();

        /** @var string[] $relatedIds */
        $relatedIds = [];
        $srcRel = $this->createMock(RDBRelation::class);
        $srcRel->method('find')->willReturn(new EntityCollection([$case1, $case2], 'Case'));
        $tgtRel = $this->createMock(RDBRelation::class);
        $tgtRel->method('relate')->willReturnCallback(
            static function (Entity $e) use (&$relatedIds): void {
                $relatedIds[] = $e->getId();
            }
        );

        $em->method('getRelation')->willReturnCallback(
            static fn (Entity $e): RDBRelation => $e === $source ? $srcRel : $tgtRel
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', 'Case', 'collaborators'] ? true : null
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeRestrictedLinkList')->willReturn([]);
        $acl->method('tryCheck')->willReturnCallback(
            static function (string|Entity $subject, ?string $action): bool {
                if ($subject instanceof CoreEntity && $subject->getEntityType() === 'Case') {
                    // Mimics DefaultOwnershipChecker::checkTeam() + checkShared() reading link-multiple IDs.
                    $teams = $subject->getLinkMultipleIdList(Field::TEAMS);
                    $collaborators = $subject->getLinkMultipleIdList(Field::COLLABORATORS);

                    return in_array('team-allowed', $teams, true) || in_array('user-1', $collaborators, true);
                }

                return true;
            }
        );

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('checkAssignment')->willReturn(true);
        $recordService->expects($this->once())->method('update')->willReturn($this->createMock(UpdateResult::class));
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        $merger = new Merger($acl, $metadata, $em, $serviceContainer);
        $merger->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);

        $this->assertCount(2, $executedSelects, 'Expected exactly 1 batched EntityTeam + 1 batched EntityCollaborator query.');
        $this->assertSame(Team::RELATIONSHIP_ENTITY_TEAM, $executedSelects[0]->getFrom());
        $this->assertSame(User::RELATIONSHIP_ENTITY_COLLABORATOR, $executedSelects[1]->getFrom());
        $this->assertSame(['team-allowed'], $case1->getLinkMultipleIdList(Field::TEAMS));
        $this->assertSame(['user-1'], $case1->getLinkMultipleIdList(Field::COLLABORATORS));
        $this->assertSame(['team-other'], $case2->getLinkMultipleIdList(Field::TEAMS));
        $this->assertSame([], $case2->getLinkMultipleIdList(Field::COLLABORATORS));
        $this->assertSame(['case-1'], $relatedIds);
    }

    public function testMergerPrefetchSkipsAdminLevelAllAndNullRelationName(): void
    {
        $runScenario = function (bool $isAdmin, string $readLevel, string $editLevel, bool $nullRelationName): array {
            $target = $this->createMock(Entity::class);
            $target->method('getId')->willReturn('acc-1');
            $target->method('getEntityType')->willReturn('Account');

            $source = $this->createMock(Entity::class);
            $source->method('getId')->willReturn('acc-2');
            $source->method('getEntityType')->willReturn('Account');

            $casesRel = $this->createMock(RelationDefs::class);
            $casesRel->method('getName')->willReturn('cases');
            $casesRel->method('getType')->willReturn(RelationType::HAS_MANY);
            $casesRel->method('tryGetForeignEntityType')->willReturn('Case');

            $entityDefs = $this->createMock(EntityDefs::class);
            $entityDefs->method('getFieldList')->willReturn([]);
            $entityDefs->method('hasField')->willReturn(false);
            $entityDefs->method('getRelationList')->willReturn([$casesRel]);
            $entityDefs->method('tryGetRelation')->with('cases')->willReturn($casesRel);

            $defs = $this->createMock(Defs::class);
            $defs->method('getEntity')->with('Account')->willReturn($entityDefs);
            $defs->method('tryGetEntity')->willReturnCallback(
                static fn (string $t): ?EntityDefs => $t === 'Account' ? $entityDefs : null
            );

            $updateBuilder = $this->createMock(UpdateBuilder::class);
            $updateBuilder->method('in')->willReturnSelf();
            $updateBuilder->method('set')->willReturnSelf();
            $updateBuilder->method('where')->willReturnSelf();
            $updateBuilder->method('build')->willReturn($this->createMock(Update::class));
            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->method('update')->willReturn($updateBuilder);

            $tx = $this->createMock(TransactionManager::class);
            $tx->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

            /** @var string[] $selectFroms */
            $selectFroms = [];
            $queryExecutor = $this->createMock(QueryExecutor::class);
            $queryExecutor->method('execute')->willReturnCallback(
                function (object $query) use (&$selectFroms): PDOStatement {
                    $stmt = $this->createMock(PDOStatement::class);

                    if ($query instanceof Select) {
                        $selectFroms[] = (string) $query->getFrom();
                        $stmt->method('fetchAll')->willReturn([]);
                    }

                    return $stmt;
                }
            );

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($tx);
            $em->method('hasRepository')->willReturn(true);
            $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
            $em->method('getDefs')->willReturn($defs);
            $em->method('getQueryBuilder')->willReturn($queryBuilder);
            $em->method('getQueryExecutor')->willReturn($queryExecutor);
            $em->method('getEntityById')->willReturnMap([
                ['Account', 'acc-1', $target],
                ['Account', 'acc-2', $source],
            ]);

            $caseOrmDefs = [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'teamsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true],
                    'collaboratorsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true],
                ],
                'relations' => [
                    'teams' => $nullRelationName
                        ? ['type' => Entity::HAS_MANY, 'entity' => Team::ENTITY_TYPE]
                        : ['type' => Entity::MANY_MANY, 'entity' => Team::ENTITY_TYPE, 'relationName' => 'entityTeam'],
                    'collaborators' => $nullRelationName
                        ? ['type' => Entity::HAS_MANY, 'entity' => User::ENTITY_TYPE]
                        : ['type' => Entity::MANY_MANY, 'entity' => User::ENTITY_TYPE, 'relationName' => 'entityCollaborator'],
                ],
            ];
            $case1 = new CoreEntity('Case', $caseOrmDefs, $em);
            $case1->set('id', 'case-1');
            $case1->setAsNotNew();

            $srcRel = $this->createMock(RDBRelation::class);
            $srcRel->method('find')->willReturn(new EntityCollection([$case1], 'Case'));
            $tgtRel = $this->createMock(RDBRelation::class);

            $em->method('getRelation')->willReturnCallback(
                static fn (Entity $e): RDBRelation => $e === $source ? $srcRel : $tgtRel
            );

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturnCallback(
                static fn (array $path): mixed => $path === ['scopes', 'Case', 'collaborators'] ? true : null
            );

            $acl = $this->createMock(Acl::class);
            $acl->method('checkAdmin')->willReturn($isAdmin);
            $acl->method('checkLink')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('getScopeForbiddenFieldList')->willReturn([]);
            $acl->method('getScopeRestrictedLinkList')->willReturn([]);
            $acl->method('getLevel')->willReturnCallback(
                static fn (string $scope, string $action): string => match ($action) {
                    Table::ACTION_READ => $readLevel,
                    Table::ACTION_EDIT => $editLevel,
                    default => Table::LEVEL_ALL,
                }
            );
            $acl->method('tryCheck')->willReturn(true);

            $recordService = $this->createMock(RecordService::class);
            $recordService->method('checkAssignment')->willReturn(true);
            $recordService->expects($this->once())->method('update')->willReturn($this->createMock(UpdateResult::class));
            $serviceContainer = $this->createMock(ServiceContainer::class);
            $serviceContainer->method('get')->with('Account')->willReturn($recordService);

            $merger = new Merger($acl, $metadata, $em, $serviceContainer);
            $merger->process(new Params('Account', 'acc-1'), ['acc-2'], (object) []);

            return [$selectFroms, $case1->has('teamsIds'), $case1->has('collaboratorsIds')];
        };

        // 1. Admin skips ALL prefetch queries.
        [$adminSelects] = $runScenario(true, Table::LEVEL_TEAM, Table::LEVEL_TEAM, false);
        $this->assertSame([], $adminSelects, 'Admin merge must execute 0 prefetch queries.');

        // 2. Non-admin with LEVEL_ALL for both READ and EDIT skips ALL prefetch queries.
        [$allSelects] = $runScenario(false, Table::LEVEL_ALL, Table::LEVEL_ALL, false);
        $this->assertSame([], $allSelects, 'LEVEL_ALL user must execute 0 prefetch queries.');

        // 3. Non-admin with READ=ALL but EDIT=TEAM prefetches ONLY EntityTeam (not EntityCollaborator, since collaborators only affect READ/STREAM).
        [$editTeamSelects] = $runScenario(false, Table::LEVEL_ALL, Table::LEVEL_TEAM, false);
        $this->assertSame(
            [Team::RELATIONSHIP_ENTITY_TEAM],
            $editTeamSelects,
            'READ=ALL + EDIT=TEAM must prefetch only EntityTeam and skip EntityCollaborator.'
        );

        // 4. Null relationName on non-MANY_MANY teams/collaborators MUST NOT be prefetched or overwritten with [].
        [$nullRelSelects, $hasTeamsIds, $hasCollabIds] = $runScenario(false, Table::LEVEL_TEAM, Table::LEVEL_TEAM, true);
        $this->assertSame([], $nullRelSelects, 'Null relationName must skip EntityTeam/EntityCollaborator prefetch.');
        $this->assertFalse($hasTeamsIds, 'Null relationName must NOT overwrite teamsIds with [].');
        $this->assertFalse($hasCollabIds, 'Null relationName must NOT overwrite collaboratorsIds with [].');
    }
}
