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
 ************************************************************************/

namespace tests\unit\Espo\Tools\EmailAddress;

use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Tools\Email\AddressService;
use Espo\Tools\EmailAddress\Api\GetSearch;
use Espo\Tools\EmailAddress\EntityLookup;
use Espo\Tools\EmailAddress\Repository;
use PHPUnit\Framework\TestCase;

class EntityLookupAndGetSearchTest extends TestCase
{
    public function testFindOneWithExplicitOrderReturnsOrderedEntityWithoutSecondQuery(): void
    {
        $orderedEntity = $this->createMock(Entity::class);

        $internalRepo = $this->createMock(EmailAddressRepository::class);
        $internalRepo
            ->expects($this->once())
            ->method('getEntityByAddress')
            ->with('alice@example.com', null, ['Contact', 'Lead'])
            ->willReturn($orderedEntity);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->method('getRDBRepository')
            ->with(EmailAddress::ENTITY_TYPE)
            ->willReturn($internalRepo);

        $lookup = new EntityLookup(
            $this->createMock(Repository::class),
            $entityManager,
        );

        $result = $lookup->findOne('alice@example.com', ['Contact', 'Lead']);

        $this->assertSame($orderedEntity, $result);
    }

    public function testFindOneWithExplicitOrderReturnsNullWithoutFallbackQuery(): void
    {
        $internalRepo = $this->createMock(EmailAddressRepository::class);
        $internalRepo
            ->expects($this->once())
            ->method('getEntityByAddress')
            ->with('missing@example.com', null, ['Contact'])
            ->willReturn(null);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->method('getRDBRepository')
            ->with(EmailAddress::ENTITY_TYPE)
            ->willReturn($internalRepo);

        $lookup = new EntityLookup(
            $this->createMock(Repository::class),
            $entityManager,
        );

        $this->assertNull($lookup->findOne('missing@example.com', ['Contact']));
    }

    public function testFindOneWithoutOrderUsesDefaultLookup(): void
    {
        $defaultEntity = $this->createMock(Entity::class);

        $internalRepo = $this->createMock(EmailAddressRepository::class);
        $internalRepo
            ->expects($this->once())
            ->method('getEntityByAddress')
            ->with('alice@example.com')
            ->willReturn($defaultEntity);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->method('getRDBRepository')
            ->with(EmailAddress::ENTITY_TYPE)
            ->willReturn($internalRepo);

        $lookup = new EntityLookup(
            $this->createMock(Repository::class),
            $entityManager,
        );

        $this->assertSame($defaultEntity, $lookup->findOne('alice@example.com'));
    }

    public function testGetSearchClampsNegativeMaxSizeToDefaultRecordsPerPage(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $config = $this->createMock(ApplicationConfig::class);
        $config->method('getRecordsPerPage')->willReturn(20);

        $service = $this->createMock(AddressService::class);
        $service
            ->expects($this->once())
            ->method('searchInAddressBook')
            ->with('alice', 20, false)
            ->willReturn([['emailAddress' => 'alice@example.com']]);

        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnMap([
            ['entityType', null],
            ['q', 'alice'],
            ['onlyActual', null],
            ['maxSize', '-5'],
        ]);

        $action = new GetSearch($service, $acl, $config);
        $response = $action->process($request);

        $this->assertSame('[{"emailAddress":"alice@example.com"}]', (string) $response->getBody());
    }

    public function testGetSearchRejectsZeroStringQueryConsistentWithDownstreamFilters(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnMap([
            [Email::ENTITY_TYPE, null, true],
            [Email::ENTITY_TYPE, Acl\Table::ACTION_CREATE, true],
        ]);

        $config = $this->createMock(ApplicationConfig::class);
        $service = $this->createMock(AddressService::class);
        $service->expects($this->never())->method('searchInAddressBook');
        $service->expects($this->never())->method('searchInEntityType');

        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnMap([
            ['entityType', null],
            ['q', '0'],
            ['onlyActual', null],
            ['maxSize', '10'],
        ]);

        $action = new GetSearch($service, $acl, $config);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    public function testGetSearchCapsDefaultRecordsPerPageToAddressMaxSize(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $config = $this->createMock(ApplicationConfig::class);
        $config->method('getRecordsPerPage')->willReturn(200);

        $service = $this->createMock(AddressService::class);
        $service
            ->expects($this->once())
            ->method('searchInEntityType')
            ->with('Contact', 'alice', 50)
            ->willReturn([]);

        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnMap([
            ['entityType', 'Contact'],
            ['q', 'alice'],
            ['onlyActual', null],
            ['maxSize', '999'],
        ]);

        $action = new GetSearch($service, $acl, $config);
        $action->process($request);
    }

    public function testGetSearchRejectsWhitespaceOnlyQuery(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnMap([
            [Email::ENTITY_TYPE, null, true],
            [Email::ENTITY_TYPE, Acl\Table::ACTION_CREATE, true],
        ]);

        $config = $this->createMock(ApplicationConfig::class);
        $service = $this->createMock(AddressService::class);
        $service->expects($this->never())->method('searchInAddressBook');
        $service->expects($this->never())->method('searchInEntityType');

        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnMap([
            ['entityType', null],
            ['q', '   '],
            ['onlyActual', null],
            ['maxSize', null],
        ]);

        $action = new GetSearch($service, $acl, $config);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    public function testGetSearchDoesNotTreatZeroStringEntityTypeAsEmpty(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnMap([
            [Email::ENTITY_TYPE, null, true],
            [Email::ENTITY_TYPE, Acl\Table::ACTION_CREATE, true],
            ['0', Acl\Table::ACTION_READ, false],
        ]);

        $config = $this->createMock(ApplicationConfig::class);
        $service = $this->createMock(AddressService::class);
        $service->expects($this->never())->method('searchInAddressBook');
        $service->expects($this->never())->method('searchInEntityType');

        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnMap([
            ['entityType', '0'],
            ['q', 'alice'],
            ['onlyActual', null],
            ['maxSize', '10'],
        ]);

        $action = new GetSearch($service, $acl, $config);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("No 'read' access for entity type.");
        $action->process($request);
    }

    public function testGetSearchFallsBackToMaxSizeWhenConfiguredRecordsPerPageNonPositive(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $config = $this->createMock(ApplicationConfig::class);
        $config->method('getRecordsPerPage')->willReturn(0);

        $service = $this->createMock(AddressService::class);
        $service
            ->expects($this->once())
            ->method('searchInAddressBook')
            ->with('alice', 50, true)
            ->willReturn([]);

        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnMap([
            ['entityType', null],
            ['q', 'alice'],
            ['onlyActual', 'true'],
            ['maxSize', '-1'],
        ]);

        $action = new GetSearch($service, $acl, $config);
        $action->process($request);
    }
}
