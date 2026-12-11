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

namespace tests\unit\Espo\Tools\Email\Api;

use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Mail\Account\Util\AddressUtil;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\Utils\Security\HostCheck;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\Tools\Email\Api\PostSendTest;
use Espo\Tools\Email\SendService;
use Espo\Tools\Email\TestSendData;
use PHPUnit\Framework\TestCase;

class PostSendTestTest extends TestCase
{
    public function testProcessRejectsMalformedOptionalTypesAndOutOfRangePortsWithBadRequest(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(Email::ENTITY_TYPE)->willReturn(true);

        $addressUtil = $this->createMock(AddressUtil::class);
        $addressUtil->method('isAllowedAddress')->willReturn(true);

        $hostCheck = $this->createMock(HostCheck::class);
        $hostCheck->method('isHostAndNotInternal')->willReturn(true);

        $sendService = $this->createMock(SendService::class);
        $sendService->expects($this->never())->method('sendTestEmail');

        $admin = $this->createMock(User::class);
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $action = new PostSendTest($sendService, $acl, $hostCheck, $addressUtil, $admin);

        $base = [
            'server' => 'smtp.example.org',
            'port' => 587,
            'emailAddress' => 'test@example.org',
            'auth' => true,
        ];

        $badPayloads = [
            'non-string type' => array_merge($base, ['type' => ['emailAccount']]),
            'non-string id' => array_merge($base, ['id' => 123]),
            'non-string username' => array_merge($base, ['username' => ['u']]),
            'non-string password' => array_merge($base, ['password' => ['p']]),
            'non-bool auth' => array_merge($base, ['auth' => 'yes']),
            'non-string authMechanism' => array_merge($base, ['authMechanism' => 42]),
            'non-string security' => array_merge($base, ['security' => true]),
            'non-string userId' => array_merge($base, ['userId' => 99]),
            'non-string fromAddress' => array_merge($base, ['fromAddress' => []]),
            'non-string fromName' => array_merge($base, ['fromName' => (object) []]),
            'port zero' => array_merge($base, ['port' => 0]),
            'port above 65535' => array_merge($base, ['port' => 70000]),
            'empty server' => array_merge($base, ['server' => '']),
            'empty emailAddress' => array_merge($base, ['emailAddress' => '']),
        ];

        foreach ($badPayloads as $label => $payload) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn((object) $payload);

            try {
                $action->process($request);
                $this->fail("Expected BadRequest for '$label'.");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testProcessDefaultsOmittedAuthToFalseWithoutTypeError(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(Email::ENTITY_TYPE)->willReturn(true);

        $addressUtil = $this->createMock(AddressUtil::class);
        $addressUtil->method('isAllowedAddress')->willReturn(true);

        $hostCheck = $this->createMock(HostCheck::class);
        $hostCheck->method('isHostAndNotInternal')->willReturn(true);

        $capturedAuth = null;
        $sendService = $this->createMock(SendService::class);
        $sendService->expects($this->once())
            ->method('sendTestEmail')
            ->willReturnCallback(function (SmtpParams $params, TestSendData $data) use (&$capturedAuth): void {
                $capturedAuth = $params->useAuth();
            });

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'server' => 'smtp.example.org',
            'port' => 25,
            'emailAddress' => 'test@example.org',
        ]);

        $admin = $this->createMock(User::class);
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $action = new PostSendTest($sendService, $acl, $hostCheck, $addressUtil, $admin);
        $action->process($request);

        $this->assertFalse($capturedAuth);
    }

    public function testProcessBlocksUnauthorizedEmailAccountScopeBeforeHostCheck(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            fn (string $scope): bool => $scope === Email::ENTITY_TYPE
        );

        $hostCheck = $this->createMock(HostCheck::class);
        $hostCheck->expects($this->never())->method('isHostAndNotInternal');

        $addressUtil = $this->createMock(AddressUtil::class);
        $addressUtil->expects($this->never())->method('isAllowedAddress');

        $sendService = $this->createMock(SendService::class);
        $sendService->expects($this->never())->method('sendTestEmail');

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'server' => 'internal.corp.local',
            'port' => 587,
            'emailAddress' => 'test@example.org',
            'type' => 'emailAccount',
        ]);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);

        $action = new PostSendTest($sendService, $acl, $hostCheck, $addressUtil, $regularUser);

        $this->expectException(Forbidden::class);

        $action->process($request);
    }

    public function testProcessBlocksNonAdminNonEmailAccountTypesBeforeAddressUtilAndHostCheck(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            fn (string $scope): bool => $scope === Email::ENTITY_TYPE
        );

        $regularUser = $this->createMock(User::class);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);

        foreach ([null, 'inboundEmail', 'unknownType'] as $type) {
            $hostCheck = $this->createMock(HostCheck::class);
            $hostCheck->expects($this->never())->method('isHostAndNotInternal');

            $addressUtil = $this->createMock(AddressUtil::class);
            $addressUtil->expects($this->never())->method('isAllowedAddress');

            $sendService = $this->createMock(SendService::class);
            $sendService->expects($this->never())->method('sendTestEmail');

            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn((object) [
                'server' => '10.0.0.5',
                'port' => 25,
                'emailAddress' => 'test@example.org',
                'type' => $type,
            ]);

            $action = new PostSendTest($sendService, $acl, $hostCheck, $addressUtil, $regularUser);

            try {
                $action->process($request);
                $this->fail('Expected Forbidden for non-admin type: ' . var_export($type, true));
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
