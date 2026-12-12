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

namespace tests\unit\Espo\Core\MassAction;

use Espo\Core\Acl;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\InjectableFactory;
use Espo\Core\MassAction\Actions\MassUpdate;
use Espo\Core\MassAction\MassActionFactory;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use PHPUnit\Framework\TestCase;

class MassActionFactoryTest extends TestCase
{
    public function testCreateForUserAndCheckEnforceDisabledRules(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array $path): mixed {
                $key = implode('.', $path);

                return match ($key) {
                    'app.massActions.update.implementationClassName' => MassUpdate::class,
                    'scopes.Attachment.object' => false,
                    'recordDefs.Pipeline.massActions.delete.disabled' => true,
                    'scopes.Pipeline.object' => true,
                    'app.massActions.delete.implementationClassName' => MassUpdate::class,
                    'scopes.ActionDisabledEntity.object' => true,
                    'recordDefs.ActionDisabledEntity.actionsDisabled' => true,
                    'scopes.MassActionDisabledEntity.object' => true,
                    'recordDefs.MassActionDisabledEntity.massActionsDisabled' => true,
                    default => null,
                };
            }
        );

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('createWithBinding');

        $aclManager = $this->createMock(AclManager::class);
        $user = $this->createMock(User::class);

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        // Unknown action throws NotFound.
        $threwNotFound = false;
        try {
            $factory->check('nonExistentAction', 'Account');
        } catch (NotFound) {
            $threwNotFound = true;
        }
        $this->assertTrue($threwNotFound);

        // Disabled rules throw Forbidden in both check() and createForUser().
        foreach ([
            fn () => $factory->check('update', 'Attachment'),
            fn () => $factory->createForUser('update', 'Attachment', $user),
            fn () => $factory->check('delete', 'Pipeline'),
            fn () => $factory->createForUser('delete', 'Pipeline', $user),
            fn () => $factory->check('update', 'ActionDisabledEntity'),
            fn () => $factory->createForUser('update', 'ActionDisabledEntity', $user),
            fn () => $factory->check('update', 'MassActionDisabledEntity'),
            fn () => $factory->createForUser('update', 'MassActionDisabledEntity', $user),
        ] as $call) {
            $threwForbidden = false;
            try {
                $call();
            } catch (Forbidden) {
                $threwForbidden = true;
            }
            $this->assertTrue($threwForbidden);
        }
    }

    public function testCreateForUserPositivePathBindsUserAndAcl(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array $path): mixed {
                $key = implode('.', $path);

                return match ($key) {
                    'app.massActions.update.implementationClassName' => MassUpdate::class,
                    'scopes.Account.object' => true,
                    default => null,
                };
            }
        );

        $user = $this->createMock(User::class);
        $acl = $this->createMock(Acl::class);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($acl);

        $massUpdate = $this->createMock(MassUpdate::class);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->once())
            ->method('createWithBinding')
            ->with(
                MassUpdate::class,
                $this->isInstanceOf(BindingContainer::class)
            )
            ->willReturn($massUpdate);

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $factory->check('update', 'Account');

        $result = $factory->createForUser('update', 'Account', $user);

        $this->assertSame($massUpdate, $result);
    }
}
