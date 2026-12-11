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
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Link;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\JobScheduler;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\MassAction\Actions\MassDelete;
use Espo\Core\MassAction\Actions\MassUpdate;
use Espo\Core\MassAction\Data;
use Espo\Core\MassAction\Jobs\Process;
use Espo\Core\MassAction\MassAction;
use Espo\Core\MassAction\MassActionFactory;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\Result;
use Espo\Core\MassAction\Service;
use Espo\Core\MassAction\ServiceParams;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Metadata;
use Espo\Entities\MassAction as MassActionEntity;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class MassActionSecurityTest extends TestCase
{
    /**
     * @param array<string, mixed> $map
     */
    private function createMetadataMock(array $map): Metadata
    {
        $metadata = $this->createMock(Metadata::class);

        $metadata
            ->method('get')
            ->willReturnCallback(
                static function (array|string $key, mixed $default = null) use ($map): mixed {
                    $path = is_array($key) ? implode('.', $key) : $key;

                    return $map[$path] ?? $default;
                }
            );

        return $metadata;
    }

    /**
     * @return array<string, mixed>
     */
    private function getDefaultMetadataMap(): array
    {
        return [
            'app.massActions.update.implementationClassName' => MassUpdate::class,
            'app.massActions.delete.implementationClassName' => MassDelete::class,
            'scopes.Account.object' => true,
            'scopes.Note.object' => false,
            'scopes.Attachment.object' => false,
            'scopes.Preferences.object' => false,
            'recordDefs.Preferences.actionsDisabled' => true,
        ];
    }

    /**
     * @return User&MockObject
     */
    private function createActiveUserMock(): User
    {
        $user = $this->createMock(User::class);
        $user->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === Attribute::DELETED ? false : null
        );
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);

        return $user;
    }

    public function testCreateForUserBlocksDisabledNoteUpdate(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $user = $this->createActiveUserMock();

        $injectableFactory->expects($this->never())->method('createWithBinding');
        $aclManager->expects($this->never())->method('createUserAcl');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("is disabled");

        $factory->createForUser('update', 'Note', $user);
    }

    public function testCreateForUserBlocksDisabledAttachmentDelete(): void
    {
        $map = $this->getDefaultMetadataMap();
        $map['recordDefs.Attachment.massActions.delete.allowed'] = false;

        $metadata = $this->createMetadataMock($map);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $user = $this->createActiveUserMock();

        $injectableFactory->expects($this->never())->method('createWithBinding');
        $aclManager->expects($this->never())->method('createUserAcl');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("is disabled");

        $factory->createForUser('delete', 'Attachment', $user);
    }

    public function testCreateForUserBlocksExplicitlyDisabledActionEvenWhenAllowed(): void
    {
        $map = $this->getDefaultMetadataMap();
        $map['recordDefs.Attachment.massActions.delete.allowed'] = true;
        $map['recordDefs.Attachment.massActions.delete.disabled'] = true;

        $metadata = $this->createMetadataMock($map);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $user = $this->createActiveUserMock();

        $injectableFactory->expects($this->never())->method('createWithBinding');
        $aclManager->expects($this->never())->method('createUserAcl');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("is disabled");

        $factory->createForUser('delete', 'Attachment', $user);
    }

    public function testCreateForUserBlocksMassActionsDisabledOnObjectEntity(): void
    {
        $map = $this->getDefaultMetadataMap();
        $map['recordDefs.Account.massActionsDisabled'] = true;

        $metadata = $this->createMetadataMock($map);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $user = $this->createActiveUserMock();

        $injectableFactory->expects($this->never())->method('createWithBinding');
        $aclManager->expects($this->never())->method('createUserAcl');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("is disabled");

        $factory->createForUser('update', 'Account', $user);
    }

    public function testCreateForUserBlocksDeletedUser(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);

        $user = $this->createMock(User::class);
        $user->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === Attribute::DELETED ? true : null
        );
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);

        $injectableFactory->expects($this->never())->method('createWithBinding');
        $aclManager->expects($this->never())->method('createUserAcl');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $this->expectException(Forbidden::class);

        $factory->createForUser('update', 'Account', $user);
    }

    public function testCreateForUserBlocksInactiveUser(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);

        $user = $this->createMock(User::class);
        $user->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === Attribute::DELETED ? false : null
        );
        $user->method('isActive')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $injectableFactory->expects($this->never())->method('createWithBinding');
        $aclManager->expects($this->never())->method('createUserAcl');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $this->expectException(Forbidden::class);

        $factory->createForUser('update', 'Account', $user);
    }

    public function testCreateForUserBlocksPortalUser(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);

        $user = $this->createMock(User::class);
        $user->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === Attribute::DELETED ? false : null
        );
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(true);

        $injectableFactory->expects($this->never())->method('createWithBinding');
        $aclManager->expects($this->never())->method('createUserAcl');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $this->expectException(Forbidden::class);

        $factory->createForUser('update', 'Account', $user);
    }

    public function testCreateForUserAllowsActiveSystemUser(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $acl = $this->createMock(Acl::class);
        $massAction = $this->createMock(MassAction::class);

        $user = $this->createMock(User::class);
        $user->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Attribute::DELETED => false,
                User::ATTR_TYPE => User::TYPE_SYSTEM,
                default => null,
            }
        );
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $user->method('isSystem')->willReturn(true);
        $user->method('getType')->willReturn(User::TYPE_SYSTEM);

        $acl->expects($this->once())
            ->method('checkScope')
            ->with('Account')
            ->willReturn(true);

        $aclManager->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($acl);

        $injectableFactory->expects($this->once())
            ->method('createWithBinding')
            ->with(
                MassUpdate::class,
                $this->isInstanceOf(BindingContainer::class)
            )
            ->willReturn($massAction);

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $result = $factory->createForUser('update', 'Account', $user);

        $this->assertSame($massAction, $result);
    }

    public function testCreateForUserBlocksWhenUserLacksScopeAccess(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $acl = $this->createMock(Acl::class);
        $user = $this->createActiveUserMock();

        $acl->expects($this->once())
            ->method('checkScope')
            ->with('Account')
            ->willReturn(false);

        $aclManager->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($acl);

        $injectableFactory->expects($this->never())->method('createWithBinding');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $this->expectException(Forbidden::class);

        $factory->createForUser('update', 'Account', $user);
    }

    public function testCreateForUserThrowsNotFoundForUnknownAction(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $user = $this->createActiveUserMock();

        $injectableFactory->expects($this->never())->method('createWithBinding');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $this->expectException(NotFound::class);

        $factory->createForUser('unknownAction', 'Account', $user);
    }

    public function testCreateForUserSucceedsForAllowedEntityWithScopeAccess(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $acl = $this->createMock(Acl::class);
        $user = $this->createActiveUserMock();
        $massAction = $this->createMock(MassAction::class);

        $acl->expects($this->once())
            ->method('checkScope')
            ->with('Account')
            ->willReturn(true);

        $aclManager->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($acl);

        $injectableFactory->expects($this->once())
            ->method('createWithBinding')
            ->with(
                MassUpdate::class,
                $this->isInstanceOf(BindingContainer::class)
            )
            ->willReturn($massAction);

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $result = $factory->createForUser('update', 'Account', $user);

        $this->assertSame($massAction, $result);
    }

    public function testCreateWithBlocksDisabledAction(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);

        $injectableFactory->expects($this->never())->method('createWith');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("is disabled");

        $factory->createWith('update', 'Note', ['param' => 'value']);
    }

    public function testServiceProcessIdleBlocksDisabledNoteUpdateWithoutScheduling(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with('Note')->willReturn(true);

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('createEntity');

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);

        $service = new Service($factory, $acl, $jobSchedulerFactory, $entityManager, $user);

        $serviceParams = ServiceParams::create(Params::createWithIds('Note', ['note-1']))
            ->withIsIdle(true);

        $this->expectException(Forbidden::class);

        $service->process('Note', 'update', $serviceParams, (object) ['post' => 'modified']);
    }

    public function testServiceProcessIdleBlocksPreferencesWithoutScheduling(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with('Preferences')->willReturn(true);

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('createEntity');

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);

        $service = new Service($factory, $acl, $jobSchedulerFactory, $entityManager, $user);

        $serviceParams = ServiceParams::create(Params::createWithIds('Preferences', ['pref-1']))
            ->withIsIdle(true);

        $this->expectException(Forbidden::class);

        $service->process('Preferences', 'update', $serviceParams, (object) ['language' => 'en_US']);
    }

    public function testServiceProcessIdleBlocksPortalUserWithoutScheduling(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with('Account')->willReturn(true);

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('createEntity');

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(true);

        $service = new Service($factory, $acl, $jobSchedulerFactory, $entityManager, $user);

        $serviceParams = ServiceParams::create(Params::createWithIds('Account', ['acc-1']))
            ->withIsIdle(true);

        $this->expectException(Forbidden::class);

        $service->process('Account', 'update', $serviceParams, (object) ['type' => 'Customer']);
    }

    public function testServiceProcessRejectsEntityTypeMismatchWithoutScheduling(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with('Account')->willReturn(true);

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('createEntity');

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);

        $service = new Service($factory, $acl, $jobSchedulerFactory, $entityManager, $user);

        $serviceParams = ServiceParams::create(Params::createWithIds('Note', ['note-1']))
            ->withIsIdle(true);

        $this->expectException(BadRequest::class);

        $service->process('Account', 'update', $serviceParams, (object) ['post' => 'modified']);
    }

    public function testServiceProcessIdleSchedulesAllowedAccountUpdate(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())
            ->method('checkScope')
            ->with('Account')
            ->willReturn(true);

        $massActionEntity = new MassActionEntity(
            MassActionEntity::ENTITY_TYPE,
            ['attributes' => ['id' => ['type' => 'id']]]
        );
        $massActionEntity->set('id', 'mass-action-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->once())
            ->method('createEntity')
            ->with(
                MassActionEntity::ENTITY_TYPE,
                $this->callback(
                    static fn (array $values): bool =>
                        ($values['entityType'] ?? null) === 'Account' &&
                        ($values['action'] ?? null) === 'update' &&
                        is_string($values['params'] ?? null)
                )
            )
            ->willReturn($massActionEntity);

        $jobScheduler = $this->createMock(JobScheduler::class);
        $jobScheduler->expects($this->once())
            ->method('setClassName')
            ->with(Process::class)
            ->willReturnSelf();
        $jobScheduler->expects($this->once())
            ->method('setData')
            ->with(
                $this->callback(
                    static fn (JobData $jobData): bool =>
                        $jobData->getTargetId() === 'mass-action-1' &&
                        $jobData->getTargetType() === MassActionEntity::ENTITY_TYPE &&
                        $jobData->get(Process::PARAM_USER_SCOPES) === ['Account']
                )
            )
            ->willReturnSelf();
        $jobScheduler->expects($this->once())->method('schedule');

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->once())
            ->method('create')
            ->willReturn($jobScheduler);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);
        $user->method('getScopes')->willReturn(['Account']);

        $service = new Service($factory, $acl, $jobSchedulerFactory, $entityManager, $user);

        $serviceParams = ServiceParams::create(Params::createWithIds('Account', ['acc-1']))
            ->withIsIdle(true);

        $result = $service->process('Account', 'update', $serviceParams, (object) ['type' => 'Customer']);

        $this->assertFalse($result->hasResult());
        $this->assertSame('mass-action-1', $result->getId());
    }

    public function testJobProcessFailsAndNeverExecutesWhenUserIsInactive(): void
    {
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-1');
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('getParams')->willReturn(Params::createWithIds('Account', ['acc-1']));
        $massActionEntity->expects($this->once())
            ->method('setStatus')
            ->with(MassActionEntity::STATUS_FAILED)
            ->willReturnSelf();

        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with('mass-action-1')->willReturn($massActionEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($user);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $action = $this->createMock(MassAction::class);
        $action->expects($this->never())->method('process');

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);

        $job = new Process($entityManager, $factory, $language);

        $this->expectException(RuntimeException::class);

        $job->run(JobData::create()->withTargetId('mass-action-1'));
    }

    public function testJobProcessFailsAndMarksFailedWhenUserNotFound(): void
    {
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-2');
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('deleted-user'));
        $massActionEntity->expects($this->once())
            ->method('setStatus')
            ->with(MassActionEntity::STATUS_FAILED)
            ->willReturnSelf();

        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with('mass-action-2')->willReturn($massActionEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('deleted-user')->willReturn(null);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);

        $job = new Process($entityManager, $factory, $language);

        $this->expectException(RuntimeException::class);

        $job->run(JobData::create()->withTargetId('mass-action-2'));
    }

    public function testJobProcessFailsWhenUserIsSoftDeleted(): void
    {
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-3');
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-del'));
        $massActionEntity->expects($this->once())
            ->method('setStatus')
            ->with(MassActionEntity::STATUS_FAILED)
            ->willReturnSelf();

        $user = $this->createMock(User::class);
        $user->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === Attribute::DELETED ? true : null
        );
        $user->method('isActive')->willReturn(true);

        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with('mass-action-3')->willReturn($massActionEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-del')->willReturn($user);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);

        $job = new Process($entityManager, $factory, $language);

        $this->expectException(RuntimeException::class);

        $job->run(JobData::create()->withTargetId('mass-action-3'));
    }

    public function testJobProcessFailsWhenUserIsPortal(): void
    {
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-portal');
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('portal-user-1'));
        $massActionEntity->expects($this->once())
            ->method('setStatus')
            ->with(MassActionEntity::STATUS_FAILED)
            ->willReturnSelf();

        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(true);

        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with('mass-action-portal')->willReturn($massActionEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('portal-user-1')->willReturn($user);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);

        $job = new Process($entityManager, $factory, $language);

        $this->expectException(RuntimeException::class);

        $job->run(JobData::create()->withTargetId('mass-action-portal'));
    }

    public function testJobProcessDefenseInDepthBlocksDisabledEntityAndMarksFailed(): void
    {
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-4');
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('getTargetEntityType')->willReturn('Note');
        $massActionEntity->method('getParams')->willReturn(Params::createWithIds('Note', ['note-1']));
        $massActionEntity->expects($this->once())
            ->method('setStatus')
            ->with(MassActionEntity::STATUS_FAILED)
            ->willReturnSelf();

        $user = $this->createActiveUserMock();

        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with('mass-action-4')->willReturn($massActionEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($user);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('createWithBinding');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->never())->method('createUserAcl');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);
        $language = $this->createMock(Language::class);

        $job = new Process($entityManager, $factory, $language);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("is disabled");

        $job->run(JobData::create()->withTargetId('mass-action-4'));
    }

    public function testJobProcessBlocksWhenUserScopeRevokedAndMarksFailed(): void
    {
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-5');
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('getTargetEntityType')->willReturn('Account');
        $massActionEntity->method('getParams')->willReturn(Params::createWithIds('Account', ['acc-1']));
        $massActionEntity->expects($this->once())
            ->method('setStatus')
            ->with(MassActionEntity::STATUS_FAILED)
            ->willReturnSelf();

        $user = $this->createActiveUserMock();

        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with('mass-action-5')->willReturn($massActionEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($user);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())
            ->method('checkScope')
            ->with('Account')
            ->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($acl);

        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('createWithBinding');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);
        $language = $this->createMock(Language::class);

        $job = new Process($entityManager, $factory, $language);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("No access to 'Account'.");

        $job->run(JobData::create()->withTargetId('mass-action-5'));
    }

    public function testJobProcessFailsAndMarksFailedWhenEntityTypeMismatches(): void
    {
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-mismatch');
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === 'entityType' ? 'Account' : null
        );
        $massActionEntity->method('getTargetEntityType')->willReturn('Account');
        $massActionEntity->method('getParams')->willReturn(Params::createWithIds('Note', ['note-1']));
        $massActionEntity->expects($this->once())
            ->method('setStatus')
            ->with(MassActionEntity::STATUS_FAILED)
            ->willReturnSelf();

        $user = $this->createActiveUserMock();

        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with('mass-action-mismatch')->willReturn($massActionEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($user);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);

        $job = new Process($entityManager, $factory, $language);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('entity type mismatch');

        $job->run(JobData::create()->withTargetId('mass-action-mismatch'));
    }

    public function testJobProcessFailsAndMarksFailedWhenEntityTypeIsMissing(): void
    {
        $massActionEntity = $this->getMockBuilder(MassActionEntity::class)
            ->setConstructorArgs([
                MassActionEntity::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => 'id'],
                        'entityType' => ['type' => 'varchar'],
                        'action' => ['type' => 'varchar'],
                        'status' => ['type' => 'varchar'],
                        'params' => ['type' => 'text'],
                        'data' => ['type' => 'jsonObject'],
                        'notifyOnFinish' => ['type' => 'bool'],
                    ],
                ],
            ])
            ->onlyMethods(['getCreatedBy'])
            ->getMock();

        $massActionEntity->set('id', 'mass-action-missing-type');
        $massActionEntity->set('entityType', null);
        $massActionEntity->set('action', 'update');
        $massActionEntity->set('params', base64_encode(serialize(Params::createWithIds('Account', ['acc-1']))));
        $massActionEntity->set('data', (object) ['type' => 'Customer']);
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));

        $user = $this->createActiveUserMock();

        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with('mass-action-missing-type')->willReturn($massActionEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($user);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);

        $job = new Process($entityManager, $factory, $language);

        $caught = null;

        try {
            $job->run(JobData::create()->withTargetId('mass-action-missing-type'));
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame(MassActionEntity::STATUS_FAILED, $massActionEntity->getStatus());
    }

    public function testJobProcessFailsAndMarksFailedWhenEntityTypeIsEmpty(): void
    {
        $massActionEntity = $this->getMockBuilder(MassActionEntity::class)
            ->setConstructorArgs([
                MassActionEntity::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => 'id'],
                        'entityType' => ['type' => 'varchar'],
                        'action' => ['type' => 'varchar'],
                        'status' => ['type' => 'varchar'],
                        'params' => ['type' => 'text'],
                        'data' => ['type' => 'jsonObject'],
                        'notifyOnFinish' => ['type' => 'bool'],
                    ],
                ],
            ])
            ->onlyMethods(['getCreatedBy'])
            ->getMock();

        $massActionEntity->set('id', 'mass-action-empty-type');
        $massActionEntity->set('entityType', '');
        $massActionEntity->set('action', 'update');
        $massActionEntity->set('params', base64_encode(serialize(Params::createWithIds('Account', ['acc-1']))));
        $massActionEntity->set('data', (object) ['type' => 'Customer']);
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));

        $user = $this->createActiveUserMock();

        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with('mass-action-empty-type')->willReturn($massActionEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($user);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);

        $job = new Process($entityManager, $factory, $language);

        $caught = null;

        try {
            $job->run(JobData::create()->withTargetId('mass-action-empty-type'));
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame(MassActionEntity::STATUS_FAILED, $massActionEntity->getStatus());
    }

    public function testJobProcessAppliesUserScopesFromJobData(): void
    {
        $params = Params::createWithIds('Account', ['acc-1']);
        $actionData = Data::fromRaw((object) ['type' => 'Customer']);

        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-scopes');
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('getTargetEntityType')->willReturn('Account');
        $massActionEntity->method('getParams')->willReturn($params);
        $massActionEntity->method('getData')->willReturn($actionData);
        $massActionEntity->method('notifyOnFinish')->willReturn(false);

        $statuses = [];
        $massActionEntity->method('setStatus')
            ->willReturnCallback(
                static function (string $status) use (&$statuses, $massActionEntity): MassActionEntity {
                    $statuses[] = $status;

                    return $massActionEntity;
                }
            );
        $massActionEntity->expects($this->once())
            ->method('setProcessedCount')
            ->with(1)
            ->willReturnSelf();

        $user = $this->createActiveUserMock();
        $user->expects($this->once())
            ->method('setScopes')
            ->with(['Account', 'Contact'])
            ->willReturnSelf();

        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with('mass-action-scopes')->willReturn($massActionEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($user);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->exactly(2))
            ->method('saveEntity')
            ->with($massActionEntity);
        $entityManager->expects($this->once())
            ->method('refreshEntity')
            ->with($massActionEntity);

        $action = $this->createMock(MassAction::class);
        $action->expects($this->once())
            ->method('process')
            ->with($params, $actionData)
            ->willReturn(new Result(1, ['acc-1']));

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())
            ->method('checkScope')
            ->with('Account')
            ->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($acl);

        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->once())
            ->method('createWithBinding')
            ->willReturn($action);

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);
        $language = $this->createMock(Language::class);

        $job = new Process($entityManager, $factory, $language);

        $job->run(
            JobData::create([Process::PARAM_USER_SCOPES => ['Account', 'Contact']])
                ->withTargetId('mass-action-scopes')
        );

        $this->assertSame(
            [MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_SUCCESS],
            $statuses
        );
    }

    public function testJobProcessRunsSuccessfullyForActiveUserWithAllowedEntityAndScope(): void
    {
        $params = Params::createWithIds('Account', ['acc-1']);
        $actionData = Data::fromRaw((object) ['type' => 'Customer']);

        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-6');
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('getTargetEntityType')->willReturn('Account');
        $massActionEntity->method('getParams')->willReturn($params);
        $massActionEntity->method('getData')->willReturn($actionData);
        $massActionEntity->method('notifyOnFinish')->willReturn(false);

        $statuses = [];
        $massActionEntity->method('setStatus')
            ->willReturnCallback(
                static function (string $status) use (&$statuses, $massActionEntity): MassActionEntity {
                    $statuses[] = $status;

                    return $massActionEntity;
                }
            );
        $massActionEntity->expects($this->once())
            ->method('setProcessedCount')
            ->with(1)
            ->willReturnSelf();

        $user = $this->createActiveUserMock();
        $user->expects($this->never())->method('setScopes');

        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with('mass-action-6')->willReturn($massActionEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($user);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->exactly(2))
            ->method('saveEntity')
            ->with($massActionEntity);
        $entityManager->expects($this->once())
            ->method('refreshEntity')
            ->with($massActionEntity);

        $action = $this->createMock(MassAction::class);
        $action->expects($this->once())
            ->method('process')
            ->with($params, $actionData)
            ->willReturn(new Result(1, ['acc-1']));

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())
            ->method('checkScope')
            ->with('Account')
            ->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($acl);

        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->once())
            ->method('createWithBinding')
            ->willReturn($action);

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);
        $language = $this->createMock(Language::class);

        $job = new Process($entityManager, $factory, $language);

        $job->run(JobData::create()->withTargetId('mass-action-6'));

        $this->assertSame(
            [MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_SUCCESS],
            $statuses
        );
    }
}
