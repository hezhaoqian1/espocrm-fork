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

namespace tests\unit\Espo\Tools\Export;

use Espo\Core\Acl;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\InjectableFactory;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\ServiceFactory;
use Espo\Entities\User;
use Espo\Tools\Export\Export;
use Espo\Tools\Export\Factory;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class FactoryTest extends TestCase
{
    public function testCreateForUserBindsUserScopedServiceContainerAndListLoadProcessor(): void
    {
        $user = $this->createMock(User::class);
        $userAcl = $this->createMock(Acl::class);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($userAcl);

        $userServiceFactory = $this->createMock(ServiceFactory::class);
        $userListLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $expectedExport = $this->createMock(Export::class);

        /** @var array<string, BindingContainer> $capturedBindings */
        $capturedBindings = [];

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            function (string $className, BindingContainer $binding) use (
                &$capturedBindings,
                $userServiceFactory,
                $userListLoadProcessor,
                $expectedExport
            ): object {
                $capturedBindings[$className] = $binding;

                return match ($className) {
                    ServiceFactory::class => $userServiceFactory,
                    ListLoadProcessor::class => $userListLoadProcessor,
                    Export::class => $expectedExport,
                    default => $this->fail("Unexpected createWithBinding class: $className"),
                };
            }
        );

        $factory = new Factory($injectableFactory, $aclManager);
        $result = $factory->createForUser($user);

        $this->assertSame($expectedExport, $result);

        // ServiceFactory must be created with user + userAcl bindings.
        $this->assertArrayHasKey(ServiceFactory::class, $capturedBindings);
        $sfBinding = $capturedBindings[ServiceFactory::class];
        $this->assertTrue($sfBinding->hasByInterface(User::class));
        $this->assertTrue($sfBinding->hasByInterface(Acl::class));
        $this->assertSame($user, $sfBinding->getByInterface(User::class)->getValue());
        $this->assertSame($userAcl, $sfBinding->getByInterface(Acl::class)->getValue());

        // ListLoadProcessor must be created with user + userAcl bindings.
        $this->assertArrayHasKey(ListLoadProcessor::class, $capturedBindings);
        $llpBinding = $capturedBindings[ListLoadProcessor::class];
        $this->assertSame($user, $llpBinding->getByInterface(User::class)->getValue());
        $this->assertSame($userAcl, $llpBinding->getByInterface(Acl::class)->getValue());

        // Export must receive user-scoped User, Acl, ServiceContainer (wrapping userServiceFactory), and ListLoadProcessor.
        $this->assertArrayHasKey(Export::class, $capturedBindings);
        $exportBinding = $capturedBindings[Export::class];
        $this->assertSame($user, $exportBinding->getByInterface(User::class)->getValue());
        $this->assertSame($userAcl, $exportBinding->getByInterface(Acl::class)->getValue());
        $this->assertTrue($exportBinding->hasByInterface(ServiceContainer::class));
        $this->assertTrue($exportBinding->hasByInterface(ListLoadProcessor::class));
        $this->assertSame($userListLoadProcessor, $exportBinding->getByInterface(ListLoadProcessor::class)->getValue());

        $boundServiceContainer = $exportBinding->getByInterface(ServiceContainer::class)->getValue();
        $this->assertInstanceOf(ServiceContainer::class, $boundServiceContainer);
        $innerFactory = (new ReflectionProperty(ServiceContainer::class, 'serviceFactory'))->getValue($boundServiceContainer);
        $this->assertSame($userServiceFactory, $innerFactory);
    }
}
