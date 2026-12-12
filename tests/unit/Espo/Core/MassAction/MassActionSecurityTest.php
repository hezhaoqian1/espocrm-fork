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
use Espo\Core\Exceptions\ForbiddenSilent;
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
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use PDOStatement;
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

    /**
     * @return EntityManager&MockObject
     */
    private function createEntityManagerWithClaim(
        ?MassActionEntity $massActionEntity,
        string $massActionId,
        ?User $user = null,
        ?string $userId = null,
        int $claimRowCount = 1,
        bool $expectClaim = true,
    ): EntityManager {
        /** @var RDBRepository<MassActionEntity>&MockObject $massActionRepo */
        $massActionRepo = $this->createMock(RDBRepository::class);
        $massActionRepo->method('getById')->with($massActionId)->willReturn($massActionEntity);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);

        if ($userId !== null) {
            $userRepo->method('getById')->with($userId)->willReturn($user);
        }

        $statement = $this->createMock(PDOStatement::class);
        $statement->method('rowCount')->willReturn($claimRowCount);

        $queryExecutor = $this->createMock(QueryExecutor::class);

        if ($expectClaim) {
            $queryExecutor->expects($this->once())->method('execute')->willReturn($statement);
        } else {
            $queryExecutor->expects($this->never())->method('execute');
        }

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [MassActionEntity::class, $massActionRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        return $entityManager;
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
        $this->expectExceptionMessage('is disabled');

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
        $this->expectExceptionMessage('is disabled');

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
        $this->expectExceptionMessage('is disabled');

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
        $this->expectExceptionMessage('is disabled');

        $factory->createForUser('update', 'Account', $user);
    }

    public function testCheckBlocksDisabledActionAndThrowsNotFoundForUnknownAction(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        try {
            $factory->check('update', 'Note');
            $this->fail('Expected Forbidden for disabled Note update.');
        } catch (Forbidden $e) {
            $this->assertStringContainsString('is disabled', $e->getMessage());
        }

        $this->expectException(NotFound::class);

        $factory->check('unknownAction', 'Account');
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

    public function testCreateForUserSucceedsForAllowedEntity(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $acl = $this->createMock(Acl::class);
        $user = $this->createActiveUserMock();
        $massAction = $this->createMock(MassAction::class);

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

    public function testServiceProcessBlocksWhenUserLacksScopeAccess(): void
    {
        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())->method('checkScope')->with('Account')->willReturn(false);

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('createEntity');

        $user = $this->createMock(User::class);

        $service = new Service($factory, $acl, $jobSchedulerFactory, $entityManager, $user);

        $serviceParams = ServiceParams::create(Params::createWithIds('Account', ['acc-1']))
            ->withIsIdle(true);

        $this->expectException(ForbiddenSilent::class);

        $service->process('Account', 'update', $serviceParams, (object) ['type' => 'Customer']);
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

    public function testJobProcessRejectsNonPendingStatusWithoutClaimOrExecution(): void
    {
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-running');
        $massActionEntity->method('getStatus')->willReturn(MassActionEntity::STATUS_RUNNING);
        $massActionEntity->expects($this->never())->method('setStatus');

        $entityManager = $this->createEntityManagerWithClaim(
            massActionEntity: $massActionEntity,
            massActionId: 'mass-action-running',
            expectClaim: false,
        );
        $entityManager->expects($this->never())->method('saveEntity');

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("expected 'Pending'");

        $job->run(JobData::create()->withTargetId('mass-action-running'));
    }

    public function testJobProcessRejectsWhenAtomicClaimLosesRace(): void
    {
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-raced');
        $massActionEntity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $massActionEntity->expects($this->never())->method('setStatus');

        $entityManager = $this->createEntityManagerWithClaim(
            massActionEntity: $massActionEntity,
            massActionId: 'mass-action-raced',
            claimRowCount: 0,
            expectClaim: true,
        );
        $entityManager->expects($this->never())->method('saveEntity');

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('could not be claimed');

        $job->run(JobData::create()->withTargetId('mass-action-raced'));
    }

    public function testJobProcessFailsAndNeverExecutesWhenUserIsInactive(): void
    {
        $statuses = [];
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-1');
        $massActionEntity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('getParams')->willReturn(Params::createWithIds('Account', ['acc-1']));
        $massActionEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $massActionEntity): MassActionEntity {
                $statuses[] = $status;

                return $massActionEntity;
            }
        );

        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $entityManager = $this->createEntityManagerWithClaim(
            massActionEntity: $massActionEntity,
            massActionId: 'mass-action-1',
            user: $user,
            userId: 'user-1',
        );
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        try {
            $job->run(JobData::create()->withTargetId('mass-action-1'));
            $this->fail('Expected RuntimeException for inactive user.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('user is not active', $e->getMessage());
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessFailsAndMarksFailedWhenUserNotFound(): void
    {
        $statuses = [];
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-2');
        $massActionEntity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('deleted-user'));
        $massActionEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $massActionEntity): MassActionEntity {
                $statuses[] = $status;

                return $massActionEntity;
            }
        );

        $entityManager = $this->createEntityManagerWithClaim(
            massActionEntity: $massActionEntity,
            massActionId: 'mass-action-2',
            user: null,
            userId: 'deleted-user',
        );
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        try {
            $job->run(JobData::create()->withTargetId('mass-action-2'));
            $this->fail('Expected RuntimeException when user is not found.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('user not found', $e->getMessage());
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessFailsWhenUserIsPortal(): void
    {
        $statuses = [];
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-portal');
        $massActionEntity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('portal-user-1'));
        $massActionEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $massActionEntity): MassActionEntity {
                $statuses[] = $status;

                return $massActionEntity;
            }
        );

        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(true);

        $entityManager = $this->createEntityManagerWithClaim(
            massActionEntity: $massActionEntity,
            massActionId: 'mass-action-portal',
            user: $user,
            userId: 'portal-user-1',
        );
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        try {
            $job->run(JobData::create()->withTargetId('mass-action-portal'));
            $this->fail('Expected RuntimeException when user is portal.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('portal users', $e->getMessage());
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessDefenseInDepthBlocksDisabledEntityAndMarksFailed(): void
    {
        $statuses = [];
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-4');
        $massActionEntity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === 'entityType' ? 'Note' : null
        );
        $massActionEntity->method('getParams')->willReturn(Params::createWithIds('Note', ['note-1']));
        $massActionEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $massActionEntity): MassActionEntity {
                $statuses[] = $status;

                return $massActionEntity;
            }
        );

        $user = $this->createActiveUserMock();

        $entityManager = $this->createEntityManagerWithClaim(
            massActionEntity: $massActionEntity,
            massActionId: 'mass-action-4',
            user: $user,
            userId: 'user-1',
        );
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $metadata = $this->createMetadataMock($this->getDefaultMetadataMap());
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('createWithBinding');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->never())->method('createUserAcl');

        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);
        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        try {
            $job->run(JobData::create()->withTargetId('mass-action-4'));
            $this->fail('Expected RuntimeException for disabled Note update.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('is disabled', $e->getMessage());
            $this->assertInstanceOf(Forbidden::class, $e->getPrevious());
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessBlocksWhenUserScopeRevokedAndMarksFailed(): void
    {
        $statuses = [];
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-5');
        $massActionEntity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === 'entityType' ? 'Account' : null
        );
        $massActionEntity->method('getParams')->willReturn(Params::createWithIds('Account', ['acc-1']));
        $massActionEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $massActionEntity): MassActionEntity {
                $statuses[] = $status;

                return $massActionEntity;
            }
        );

        $user = $this->createActiveUserMock();

        $entityManager = $this->createEntityManagerWithClaim(
            massActionEntity: $massActionEntity,
            massActionId: 'mass-action-5',
            user: $user,
            userId: 'user-1',
        );
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkScope')
            ->with($user, 'Account')
            ->willReturn(false);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class), $aclManager);

        try {
            $job->run(JobData::create()->withTargetId('mass-action-5'));
            $this->fail('Expected RuntimeException when user scope is revoked.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("No access to scope 'Account'.", $e->getMessage());
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessFailsAndMarksFailedWhenEntityTypeMismatches(): void
    {
        $statuses = [];
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-mismatch');
        $massActionEntity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === 'entityType' ? 'Account' : null
        );
        $massActionEntity->method('getParams')->willReturn(Params::createWithIds('Note', ['note-1']));
        $massActionEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $massActionEntity): MassActionEntity {
                $statuses[] = $status;

                return $massActionEntity;
            }
        );

        $user = $this->createActiveUserMock();

        $entityManager = $this->createEntityManagerWithClaim(
            massActionEntity: $massActionEntity,
            massActionId: 'mass-action-mismatch',
            user: $user,
            userId: 'user-1',
        );
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($massActionEntity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        try {
            $job->run(JobData::create()->withTargetId('mass-action-mismatch'));
            $this->fail('Expected RuntimeException for entityType mismatch.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('entityType mismatch', $e->getMessage());
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessAppliesUserScopesFromJobData(): void
    {
        $params = Params::createWithIds('Account', ['acc-1']);
        $actionData = Data::fromRaw((object) ['type' => 'Customer']);

        $statuses = [];
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-scopes');
        $massActionEntity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === 'entityType' ? 'Account' : null
        );
        $massActionEntity->method('getParams')->willReturn($params);
        $massActionEntity->method('getData')->willReturn($actionData);
        $massActionEntity->method('notifyOnFinish')->willReturn(false);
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

        $entityManager = $this->createEntityManagerWithClaim(
            massActionEntity: $massActionEntity,
            massActionId: 'mass-action-scopes',
            user: $user,
            userId: 'user-1',
        );
        $entityManager->expects($this->once())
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
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkScope')
            ->with($user, 'Account')
            ->willReturn(true);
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
        $job = new Process($entityManager, $factory, $this->createMock(Language::class), $aclManager);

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

        $statuses = [];
        $massActionEntity = $this->createMock(MassActionEntity::class);
        $massActionEntity->method('getId')->willReturn('mass-action-6');
        $massActionEntity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $massActionEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $massActionEntity->method('getAction')->willReturn('update');
        $massActionEntity->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === 'entityType' ? 'Account' : null
        );
        $massActionEntity->method('getParams')->willReturn($params);
        $massActionEntity->method('getData')->willReturn($actionData);
        $massActionEntity->method('notifyOnFinish')->willReturn(false);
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

        $entityManager = $this->createEntityManagerWithClaim(
            massActionEntity: $massActionEntity,
            massActionId: 'mass-action-6',
            user: $user,
            userId: 'user-1',
        );
        $entityManager->expects($this->once())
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
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkScope')
            ->with($user, 'Account')
            ->willReturn(true);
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
        $job = new Process($entityManager, $factory, $this->createMock(Language::class), $aclManager);

        $job->run(JobData::create()->withTargetId('mass-action-6'));

        $this->assertSame(
            [MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_SUCCESS],
            $statuses
        );
    }
}
