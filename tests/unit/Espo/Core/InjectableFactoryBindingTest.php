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

namespace tests\unit\Espo\Core;

use Espo\Classes\RecordHooks\Email\AfterUpdate as EmailAfterUpdate;
use Espo\Classes\RecordHooks\Email\BeforeUpdate as EmailBeforeUpdate;
use Espo\Classes\RecordHooks\Email\MarkAsReadBeforeUpdate as EmailMarkAsReadBeforeUpdate;
use Espo\Core\Acl;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Container\Container;
use Espo\Core\Di\AclAware;
use Espo\Core\Di\AclSetter;
use Espo\Core\Di\UserAware;
use Espo\Core\Di\UserSetter;
use Espo\Core\InjectableFactory;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\Email\InboxService;
use Espo\Tools\Email\SendService;
use PHPUnit\Framework\TestCase;

class InjectableFactoryBindingTest extends TestCase
{
    public function testApplyAwareInjectionsPrefersBindingContainerOverRootContainer(): void
    {
        $systemUser = $this->createMock(User::class);
        $systemAcl = $this->createMock(Acl::class);
        $boundUser = $this->createMock(User::class);
        $boundAcl = $this->createMock(Acl::class);

        $container = $this->createMock(Container::class);
        $container->method('get')->willReturnCallback(
            static fn (string $name): mixed => match ($name) {
                'user' => $systemUser,
                'acl' => $systemAcl,
                default => null,
            }
        );

        $factory = new InjectableFactory($container);

        $binding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $boundUser)
            ->bindInstance(Acl::class, $boundAcl)
            ->build();

        $awareObj = $factory->createWithBinding(AwareBindingProbe::class, $binding);
        $this->assertSame($boundUser, $awareObj->getBoundUser());
        $this->assertSame($boundAcl, $awareObj->getBoundAcl());

        $awareViaCreateWith = $factory->createWith(AwareBindingProbe::class, [], $binding);
        $this->assertSame($boundUser, $awareViaCreateWith->getBoundUser());
        $this->assertSame($boundAcl, $awareViaCreateWith->getBoundAcl());

        // Without binding, falls back to container services as before.
        $defaultObj = $factory->create(AwareBindingProbe::class);
        $this->assertSame($systemUser, $defaultObj->getBoundUser());
        $this->assertSame($systemAcl, $defaultObj->getBoundAcl());
    }

    public function testEmailHooksMaintainSingleArgBackwardsCompatibilityAndGuardMassUpdate(): void
    {
        $adminUser = $this->createMock(User::class);
        $adminUser->method('isEffectiveAdmin')->willReturn(true);

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn('email-1');
        $email->method('isRead')->willReturn(false);
        $email->method('getStatus')->willReturn(Email::STATUS_SENDING);
        $email->method('isAttributeChanged')->willReturnCallback(
            static fn (string $attr): bool => $attr === 'status'
        );
        $email->method('getFetched')->willReturnCallback(
            static fn (string $attr): mixed => $attr === 'status' ? Email::STATUS_DRAFT : null
        );

        // 1. Single-arg BC: MarkAsReadBeforeUpdate::process($email) works without 2nd arg.
        $inboxService = $this->createMock(InboxService::class);
        $inboxService->expects($this->once())->method('markAsRead')->with('email-1');
        $markReadHook = new EmailMarkAsReadBeforeUpdate($inboxService);
        $markReadHook->process($email);

        // MassUpdate skips markAsRead.
        $markReadHook->process($email, UpdateParams::create()->withIsMassUpdate());

        // 2. Single-arg BC: AfterUpdate::process($email) works without 2nd arg.
        $sendService = $this->createMock(SendService::class);
        $sendService->expects($this->once())->method('send')->with($email, $adminUser);
        $afterHook = new EmailAfterUpdate($adminUser, $sendService);
        $afterHook->process($email);

        // MassUpdate skips sending.
        $afterHook->process($email, UpdateParams::create()->withIsMassUpdate());

        // 3. Email\BeforeUpdate: during MassUpdate, reverts transition to STATUS_SENDING and does NOT overwrite messageId.
        $em = $this->createMock(EntityManager::class);
        $fieldUtil = $this->createMock(FieldUtil::class);
        $metadata = $this->createMock(Metadata::class);

        $emailMass = $this->createMock(Email::class);
        $emailMass->method('getStatus')->willReturn(Email::STATUS_SENDING);
        $emailMass->method('isAttributeChanged')->willReturnCallback(
            static fn (string $attr): bool => $attr === 'status'
        );
        $emailMass->method('getFetched')->willReturnCallback(
            static fn (string $attr): mixed => $attr === 'status' ? Email::STATUS_DRAFT : null
        );
        $emailMass->expects($this->once())->method('setStatus')->with(Email::STATUS_DRAFT);
        $emailMass->expects($this->never())->method('setMessageId');

        $beforeHook = new EmailBeforeUpdate($adminUser, $em, $fieldUtil, $metadata);
        $beforeHook->process($emailMass, UpdateParams::create()->withIsMassUpdate());
    }
}

/**
 * @internal
 */
class AwareBindingProbe implements UserAware, AclAware
{
    use UserSetter;
    use AclSetter;

    public function getBoundUser(): User
    {
        return $this->user;
    }

    public function getBoundAcl(): Acl
    {
        return $this->acl;
    }
}
