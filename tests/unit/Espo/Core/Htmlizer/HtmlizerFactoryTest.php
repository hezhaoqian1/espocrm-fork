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

namespace tests\unit\Espo\Core\Htmlizer;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\AclManager;
use Espo\Core\Htmlizer\CreateForUserParams;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\DateTime;
use Espo\Core\Utils\DateTime\DateTimeFactory;
use Espo\Entities\User;
use PHPUnit\Framework\TestCase;

class HtmlizerFactoryTest extends TestCase
{
    public function testCreateForUserUsesUserAclManagerProviderForPortalUser(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager
            ->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($portalAcl);

        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->expects($this->never())->method('createUserAcl');

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider
            ->expects($this->once())
            ->method('get')
            ->with($user)
            ->willReturn($portalAclManager);

        $dateTime = $this->createMock(DateTime::class);
        $dateTimeFactory = $this->createMock(DateTimeFactory::class);
        $dateTimeFactory
            ->expects($this->once())
            ->method('createWithUserTimeZone')
            ->with($user)
            ->willReturn($dateTime);

        $expectedHtmlizer = $this->createMock(Htmlizer::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->once())
            ->method('createWith')
            ->with(
                Htmlizer::class,
                [
                    'dateTime' => $dateTime,
                    'acl' => $portalAcl,
                    'aclManager' => $portalAclManager,
                    'user' => $user,
                ]
            )
            ->willReturn($expectedHtmlizer);

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $dateTimeFactory,
            $internalAclManager,
            $provider,
        );

        $this->assertSame($expectedHtmlizer, $factory->createForUser($user));
    }

    public function testCreateForUserFallsBackGracefullyOnNotAvailableForNonPortalUser(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $fallbackAcl = $this->createMock(Acl::class);

        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager
            ->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($fallbackAcl);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider
            ->expects($this->once())
            ->method('get')
            ->with($user)
            ->willThrowException(new NotAvailable('Not available'));

        $dateTime = $this->createMock(DateTime::class);
        $dateTimeFactory = $this->createMock(DateTimeFactory::class);
        $dateTimeFactory
            ->method('createWithUserTimeZone')
            ->with($user)
            ->willReturn($dateTime);

        $expectedHtmlizer = $this->createMock(Htmlizer::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->once())
            ->method('createWith')
            ->with(
                Htmlizer::class,
                [
                    'dateTime' => $dateTime,
                    'acl' => $fallbackAcl,
                    'aclManager' => $internalAclManager,
                    'user' => $user,
                ]
            )
            ->willReturn($expectedHtmlizer);

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $dateTimeFactory,
            $internalAclManager,
            $provider,
        );

        $this->assertSame($expectedHtmlizer, $factory->createForUser($user));
    }

    public function testCreateForUserFailsClosedOnNotAvailableForPortalUser(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);

        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->expects($this->never())->method('createUserAcl');

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider
            ->expects($this->once())
            ->method('get')
            ->with($portalUser)
            ->willThrowException(new NotAvailable('No active portal'));

        $dateTimeFactory = $this->createMock(DateTimeFactory::class);
        $dateTimeFactory->method('createWithUserTimeZone')->willReturn($this->createMock(DateTime::class));

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('createWith');

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $dateTimeFactory,
            $internalAclManager,
            $provider,
        );

        $this->expectException(NotAvailable::class);
        $factory->createForUser($portalUser);
    }

    public function testCreateForUserSkipsAclWhenDisabled(): void
    {
        $user = $this->createMock(User::class);

        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->expects($this->never())->method('createUserAcl');

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->never())->method('get');

        $dateTimeFactory = $this->createMock(DateTimeFactory::class);
        $dateTimeFactory->expects($this->never())->method('createWithUserTimeZone');

        $expectedHtmlizer = $this->createMock(Htmlizer::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->once())
            ->method('createWith')
            ->with(Htmlizer::class, [])
            ->willReturn($expectedHtmlizer);

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $dateTimeFactory,
            $internalAclManager,
            $provider,
        );

        $params = new CreateForUserParams();
        $params->applyAcl = false;
        $params->useUserTimezone = false;

        $this->assertSame($expectedHtmlizer, $factory->createForUser($user, $params));
    }

    public function testCreateForUserHandlesUnsavedInternalUserWithoutCrashing(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager
            ->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($acl);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider
            ->expects($this->once())
            ->method('get')
            ->with($user)
            ->willReturn($internalAclManager);

        $dateTimeFactory = $this->createMock(DateTimeFactory::class);
        $dateTimeFactory->expects($this->never())->method('createWithUserTimeZone');

        $expectedHtmlizer = $this->createMock(Htmlizer::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->once())
            ->method('createWith')
            ->with(
                Htmlizer::class,
                [
                    'acl' => $acl,
                    'aclManager' => $internalAclManager,
                    'user' => $user,
                ]
            )
            ->willReturn($expectedHtmlizer);

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $dateTimeFactory,
            $internalAclManager,
            $provider,
        );

        $this->assertSame($expectedHtmlizer, $factory->createForUser($user));
    }

    public function testCreateForUserThrowsNotAvailableForUnsavedPortalUser(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('hasId')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->expects($this->never())->method('createUserAcl');

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider
            ->expects($this->once())
            ->method('get')
            ->with($portalUser)
            ->willThrowException(new NotAvailable('Portal user has no ID.'));

        $dateTimeFactory = $this->createMock(DateTimeFactory::class);
        $dateTimeFactory->expects($this->never())->method('createWithUserTimeZone');

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('createWith');

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $dateTimeFactory,
            $internalAclManager,
            $provider,
        );

        $this->expectException(NotAvailable::class);
        $factory->createForUser($portalUser);
    }

    public function testCreateForUserUsesExplicitAclManagerWhenProvided(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('isPortal')->willReturn(true);

        $portalAcl = $this->createMock(PortalAcl::class);
        $explicitPortalAclManager = $this->createMock(PortalAclManager::class);
        $explicitPortalAclManager
            ->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($portalAcl);

        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->expects($this->never())->method('createUserAcl');

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->never())->method('get');

        $dateTime = $this->createMock(DateTime::class);
        $dateTimeFactory = $this->createMock(DateTimeFactory::class);
        $dateTimeFactory
            ->expects($this->once())
            ->method('createWithUserTimeZone')
            ->with($user)
            ->willReturn($dateTime);

        $expectedHtmlizer = $this->createMock(Htmlizer::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->once())
            ->method('createWith')
            ->with(
                Htmlizer::class,
                [
                    'acl' => $portalAcl,
                    'aclManager' => $explicitPortalAclManager,
                    'user' => $user,
                    'dateTime' => $dateTime,
                ]
            )
            ->willReturn($expectedHtmlizer);

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $dateTimeFactory,
            $internalAclManager,
            $provider,
        );

        $this->assertSame($expectedHtmlizer, $factory->createForUser($user, null, $explicitPortalAclManager));
    }
}
