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

namespace tests\unit\Espo\Tools\OAuth\Api;

use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\EntityProvider;
use Espo\Entities\OAuthAccount;
use Espo\Tools\OAuth\Api\DeleteConnection;
use Espo\Tools\OAuth\Api\GetAuthorizationData;
use Espo\Tools\OAuth\Api\PostConnection;
use Espo\Tools\OAuth\ConnectionService;
use PHPUnit\Framework\TestCase;

class ConnectionApiAclTest extends TestCase
{
    public function testAllThreeEndpointsRequireAdminBeforeEntityLookup(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('getByClass');

        $service = $this->createMock(ConnectionService::class);
        $service->expects($this->never())->method('connect');
        $service->expects($this->never())->method('disconnect');
        $service->expects($this->never())->method('getAuthorizationData');

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('acc-1');
        $request->method('getParsedBody')->willReturn((object) ['code' => 'c1', 'state' => 's1']);

        $actions = [
            new PostConnection($service, $entityProvider, $acl),
            new DeleteConnection($service, $entityProvider, $acl),
            new GetAuthorizationData($service, $entityProvider, $acl),
        ];

        foreach ($actions as $action) {
            $caught = false;

            try {
                $action->process($request);
            } catch (Forbidden) {
                $caught = true;
            }

            $this->assertTrue($caught, get_class($action) . ' must throw Forbidden when checkAdmin() is false.');
        }
    }

    public function testAllThreeEndpointsRequireEntityEditAccess(): void
    {
        $account = $this->createMock(OAuthAccount::class);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('checkEntityEdit')->with($account)->willReturn(false);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')->with(OAuthAccount::class, 'acc-1')->willReturn($account);

        $service = $this->createMock(ConnectionService::class);
        $service->expects($this->never())->method('connect');
        $service->expects($this->never())->method('disconnect');
        $service->expects($this->never())->method('getAuthorizationData');

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('acc-1');
        $request->method('getParsedBody')->willReturn((object) ['code' => 'c1', 'state' => 's1']);

        $actions = [
            new PostConnection($service, $entityProvider, $acl),
            new DeleteConnection($service, $entityProvider, $acl),
            new GetAuthorizationData($service, $entityProvider, $acl),
        ];

        foreach ($actions as $action) {
            $caught = false;

            try {
                $action->process($request);
            } catch (Forbidden) {
                $caught = true;
            }

            $this->assertTrue($caught, get_class($action) . ' must throw Forbidden when checkEntityEdit() is false.');
        }
    }

    public function testPostConnectionRejectsBlankCodeOrMissingStateBeforeServiceCall(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(true);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->expects($this->never())->method('getByClass');

        $service = $this->createMock(ConnectionService::class);
        $service->expects($this->never())->method('connect');

        $action = new PostConnection($service, $entityProvider, $acl);

        $badBodies = [
            (object) ['code' => '   ', 'state' => 'valid-state'],
            (object) ['code' => 'valid-code'],
            (object) ['code' => 'valid-code', 'state' => ''],
            (object) ['code' => 'valid-code', 'state' => ['not-a-string']],
        ];

        foreach ($badBodies as $idx => $body) {
            $request = $this->createMock(Request::class);
            $request->method('getRouteParam')->with('id')->willReturn('acc-1');
            $request->method('getParsedBody')->willReturn($body);

            $caught = false;

            try {
                $action->process($request);
            } catch (BadRequest) {
                $caught = true;
            }

            $this->assertTrue($caught, "Payload #$idx must throw BadRequest.");
        }
    }

    public function testPostConnectionPassesCodeAndStateToServiceOnAuthorizedAdmin(): void
    {
        $account = $this->createMock(OAuthAccount::class);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('checkEntityEdit')->with($account)->willReturn(true);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')->with(OAuthAccount::class, 'acc-1')->willReturn($account);

        $service = $this->createMock(ConnectionService::class);
        $service->expects($this->once())->method('connect')->with($account, 'auth-code-1', 'csrf-state-1');

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('acc-1');
        $request->method('getParsedBody')->willReturn((object) ['code' => 'auth-code-1', 'state' => 'csrf-state-1']);

        $action = new PostConnection($service, $entityProvider, $acl);
        $response = $action->process($request);

        $this->assertEquals('true', (string) $response->getBody());
    }
}
