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

namespace tests\unit\Espo\Tools\App;

use Espo\Controllers\Preferences as PreferencesController;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Repositories\Preferences as PreferencesRepository;
use Espo\Tools\App\PreferencesService;
use PHPUnit\Framework\TestCase;

class PreferencesServiceTest extends TestCase
{
    public function testReadRejectsWhenAclReadLevelIsNo(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')
            ->with(Preferences::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(Table::LEVEL_NO);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $service = new PreferencesService(
            $entityManager,
            $user,
            $acl,
            $this->createMock(Config::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(Metadata::class),
        );

        $this->expectException(Forbidden::class);

        $service->read('u1');
    }

    public function testResetToDefaultsRejectsWhenAclEditLevelIsNo(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')
            ->with(Preferences::ENTITY_TYPE, Table::ACTION_EDIT)
            ->willReturn(Table::LEVEL_NO);

        $repo = $this->createMock(PreferencesRepository::class);
        $repo->expects($this->never())->method('resetToDefaults');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepository')->willReturn($repo);

        $service = new PreferencesService(
            $entityManager,
            $user,
            $acl,
            $this->createMock(Config::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(Metadata::class),
        );

        $this->expectException(Forbidden::class);

        $service->resetToDefaults('u1');
    }

    public function testUpdateRejectsMismatchedBodyIdBeforeSaving(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getLevel')
            ->with(Preferences::ENTITY_TYPE, Table::ACTION_EDIT)
            ->willReturn(Table::LEVEL_OWN);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = new PreferencesService(
            $entityManager,
            $user,
            $acl,
            $this->createMock(Config::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(Metadata::class),
        );

        $payload = (object) [
            'id' => '1',
            'timeZone' => 'UTC',
        ];

        $this->expectException(Forbidden::class);

        $service->update('u1', $payload);
    }

    public function testControllerResetDashboardRejectsNonStringIdWithBadRequest(): void
    {
        $service = $this->createMock(PreferencesService::class);
        $service->expects($this->never())->method('resetDashboard');

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) ['id' => ['1']]);

        $controller = new PreferencesController($service);

        $this->expectException(BadRequest::class);

        $controller->postActionResetDashboard($request);
    }

    public function testProcessAccessCheckRespectsAclCheckAdminNotRawEffectiveAdmin(): void
    {
        $adminWithoutScope = $this->createMock(User::class);
        $adminWithoutScope->method('getId')->willReturn('admin_scoped');
        $adminWithoutScope->method('isEffectiveAdmin')->willReturn(true);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $service = new PreferencesService(
            $entityManager,
            $adminWithoutScope,
            $acl,
            $this->createMock(Config::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(Metadata::class),
        );

        $this->expectException(Forbidden::class);

        $service->read('victim_user');
    }
}
