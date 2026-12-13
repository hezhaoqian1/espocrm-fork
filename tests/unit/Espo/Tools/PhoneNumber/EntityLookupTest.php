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

namespace tests\unit\Espo\Tools\PhoneNumber;

use Espo\Entities\PhoneNumber;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\Repositories\PhoneNumber as PhoneNumberRepository;
use Espo\Tools\PhoneNumber\EntityLookup;
use Espo\Tools\PhoneNumber\Repository;
use PHPUnit\Framework\TestCase;

class EntityLookupTest extends TestCase
{
    public function testFindOneWithExplicitOrderReturnsOrderedEntityWithoutSecondQuery(): void
    {
        $phoneNumber = $this->createMock(PhoneNumber::class);
        $phoneNumber->method('getId')->willReturn('pn-1');

        $orderedEntity = $this->createMock(Entity::class);

        $repository = $this->createMock(Repository::class);
        $repository
            ->method('getByNumber')
            ->with('+15551234567')
            ->willReturn($phoneNumber);

        $internalRepo = $this->createMock(PhoneNumberRepository::class);
        $internalRepo
            ->expects($this->once())
            ->method('getEntityByPhoneNumberId')
            ->with('pn-1', null, ['Contact', 'Lead'])
            ->willReturn($orderedEntity);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->method('getRDBRepository')
            ->with(PhoneNumber::ENTITY_TYPE)
            ->willReturn($internalRepo);

        $lookup = new EntityLookup($repository, $entityManager);

        $this->assertSame($orderedEntity, $lookup->findOne('+15551234567', ['Contact', 'Lead']));
    }

    public function testFindOneWithExplicitOrderReturnsNullWithoutFallbackQuery(): void
    {
        $phoneNumber = $this->createMock(PhoneNumber::class);
        $phoneNumber->method('getId')->willReturn('pn-1');

        $repository = $this->createMock(Repository::class);
        $repository->method('getByNumber')->with('+15550000000')->willReturn($phoneNumber);

        $internalRepo = $this->createMock(PhoneNumberRepository::class);
        $internalRepo
            ->expects($this->once())
            ->method('getEntityByPhoneNumberId')
            ->with('pn-1', null, ['Account'])
            ->willReturn(null);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->method('getRDBRepository')
            ->with(PhoneNumber::ENTITY_TYPE)
            ->willReturn($internalRepo);

        $lookup = new EntityLookup($repository, $entityManager);

        $this->assertNull($lookup->findOne('+15550000000', ['Account']));
    }

    public function testFindOneReturnsNullWhenPhoneNumberMissing(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->method('getByNumber')->with('+19999999999')->willReturn(null);

        $internalRepo = $this->createMock(PhoneNumberRepository::class);
        $internalRepo->expects($this->never())->method('getEntityByPhoneNumberId');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->method('getRDBRepository')
            ->with(PhoneNumber::ENTITY_TYPE)
            ->willReturn($internalRepo);

        $lookup = new EntityLookup($repository, $entityManager);

        $this->assertNull($lookup->findOne('+19999999999', ['Contact']));
    }
}
