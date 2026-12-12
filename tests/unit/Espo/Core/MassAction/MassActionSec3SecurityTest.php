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
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Currency\CalculatorUtil;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfigDataProvider;
use Espo\Core\Currency\Converter as CurrencyConverter;
use Espo\Core\Currency\Rates as CurrencyRates;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Currency as CurrencyField;
use Espo\Core\Field\Link;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\JobScheduler;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\MassAction\Actions\MassConvertCurrency;
use Espo\Core\MassAction\Actions\MassFollow;
use Espo\Core\MassAction\Actions\MassUnfollow;
use Espo\Core\MassAction\Api\PostProcess;
use Espo\Core\MassAction\Data;
use Espo\Core\MassAction\Jobs\Process as JobProcess;
use Espo\Core\MassAction\MassAction;
use Espo\Core\MassAction\MassActionFactory;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\MassAction\Result;
use Espo\Core\MassAction\Service;
use Espo\Core\MassAction\ServiceParams;
use Espo\Core\MassAction\ServiceResult;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\MassAction as MassActionEntity;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Currency\Conversion\EntityConverter;
use Espo\Tools\Currency\Conversion\EntityConverterFactory;
use Espo\Tools\Stream\Service as StreamService;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

class MassActionSec3SecurityTest extends TestCase
{
    // -------------------------------------------------------------------------
    // 1. MassActionFactory & Service: Disabled mass action bypass via idle:true
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $metaMap
     */
    private function createMetadataFromMap(array $metaMap): Metadata
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static function (array|string $path) use ($metaMap): mixed {
                $key = is_array($path) ? implode('.', $path) : $path;

                return $metaMap[$key] ?? null;
            });

        return $metadata;
    }

    public function testCreateForUserBlocksDisabledMassActions(): void
    {
        $cases = [
            'non-object scope (Role update)' => [
                'entityType' => 'Role',
                'action' => 'update',
                'meta' => [
                    'app.massActions.update.implementationClassName' => MassAction::class,
                    'scopes.Role.object' => false,
                ],
            ],
            'actionsDisabled' => [
                'entityType' => 'Account',
                'action' => 'update',
                'meta' => [
                    'app.massActions.update.implementationClassName' => MassAction::class,
                    'scopes.Account.object' => true,
                    'recordDefs.Account.actionsDisabled' => true,
                ],
            ],
            'massActionsDisabled' => [
                'entityType' => 'Account',
                'action' => 'update',
                'meta' => [
                    'app.massActions.update.implementationClassName' => MassAction::class,
                    'scopes.Account.object' => true,
                    'recordDefs.Account.massActionsDisabled' => true,
                ],
            ],
            'notAllowedActionsDisabled without explicit allow' => [
                'entityType' => 'Account',
                'action' => 'update',
                'meta' => [
                    'app.massActions.update.implementationClassName' => MassAction::class,
                    'scopes.Account.object' => true,
                    'recordDefs.Account.notAllowedActionsDisabled' => true,
                ],
            ],
            'specific massAction disabled' => [
                'entityType' => 'Account',
                'action' => 'delete',
                'meta' => [
                    'app.massActions.delete.implementationClassName' => MassAction::class,
                    'scopes.Account.object' => true,
                    'recordDefs.Account.massActions.delete.disabled' => true,
                ],
            ],
        ];

        foreach ($cases as $label => $case) {
            $metadata = $this->createMetadataFromMap($case['meta']);

            $injectableFactory = $this->createMock(InjectableFactory::class);
            $injectableFactory->expects($this->never())->method('createWithBinding');

            $aclManager = $this->createMock(AclManager::class);
            $user = $this->createMock(User::class);

            $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

            try {
                $factory->createForUser($case['action'], $case['entityType'], $user);
                $this->fail("Expected Forbidden for createForUser case: {$label}");
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testCheckThrowsNotFoundAndForbidden(): void
    {
        $metadata = $this->createMetadataFromMap([
            'app.massActions.update.implementationClassName' => MassAction::class,
            'scopes.Role.object' => false,
            'scopes.Account.object' => true,
        ]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        // Available action passes without throwing.
        $factory->check('update', 'Account');
        $this->addToAssertionCount(1);

        // Unknown action throws NotFound.
        try {
            $factory->check('nonExistent', 'Account');
            $this->fail('Expected NotFound for unknown action.');
        } catch (NotFound) {
            $this->addToAssertionCount(1);
        }

        // Disabled action throws Forbidden.
        try {
            $factory->check('update', 'Role');
            $this->fail('Expected Forbidden for disabled action on Role.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }
    }

    public function testServiceProcessIdleRejectsDisabledAndUnknownActionsBeforeScheduling(): void
    {
        $metadata = $this->createMetadataFromMap([
            'app.massActions.update.implementationClassName' => MassAction::class,
            'scopes.Role.object' => false,
            'scopes.Account.object' => true,
            'recordDefs.Account.massActionsDisabled' => true,
        ]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('createEntity');

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);

        $service = new Service($factory, $acl, $jobSchedulerFactory, $entityManager, $user);

        // Role update (object: false) must fail Forbidden even with idle: true.
        try {
            $service->process(
                'Role',
                'update',
                ServiceParams::create(Params::createWithIds('Role', ['r1']))->withIsIdle(true),
                (object) ['name' => 'x']
            );
            $this->fail('Expected Forbidden for idle Role update.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Account update (massActionsDisabled: true) must fail Forbidden with idle: true.
        try {
            $service->process(
                'Account',
                'update',
                ServiceParams::create(Params::createWithIds('Account', ['a1']))->withIsIdle(true),
                (object) ['name' => 'x']
            );
            $this->fail('Expected Forbidden for idle Account update when massActionsDisabled.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Unknown action must fail NotFound with idle: true.
        try {
            $service->process(
                'Account',
                'doesNotExist',
                ServiceParams::create(Params::createWithIds('Account', ['a1']))->withIsIdle(true),
                (object) []
            );
            $this->fail('Expected NotFound for unknown idle action.');
        } catch (NotFound) {
            $this->addToAssertionCount(1);
        }
    }

    public function testServiceProcessIdleStillSchedulesUserUpdateForTestAcl2Compatibility(): void
    {
        $metadata = $this->createMetadataFromMap([
            'recordDefs.User.massActions.update.implementationClassName' => MassAction::class,
            'scopes.User.object' => true,
        ]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $aclManager = $this->createMock(AclManager::class);
        $factory = new MassActionFactory($metadata, $injectableFactory, $aclManager);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with('User')->willReturn(true);
        $acl->method('tryCheck')->with('User')->willReturn(true);

        $massActionEntity = new MassActionEntity(MassActionEntity::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => 'id'],
            ],
        ]);
        $massActionEntity->set('id', 'ma-user-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->once())
            ->method('createEntity')
            ->with(MassActionEntity::ENTITY_TYPE, $this->anything())
            ->willReturn($massActionEntity);

        $scheduler = $this->createMock(JobScheduler::class);
        $scheduler->method('setClassName')->willReturnSelf();
        $scheduler->method('setData')->willReturnSelf();
        $scheduler->expects($this->once())->method('schedule');

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->once())->method('create')->willReturn($scheduler);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);
        $user->method('getScopes')->willReturn(null);

        $service = new Service($factory, $acl, $jobSchedulerFactory, $entityManager, $user);

        $result = $service->process(
            'User',
            'update',
            ServiceParams::create(Params::createWithSearchParams('User', SearchParams::create()))->withIsIdle(true),
            (object) ['title' => 'Tester']
        );

        $this->assertFalse($result->hasResult());
        $this->assertSame('ma-user-1', $result->getId());
    }

    public function testServiceGetStatusAndSubscribeThrowForbiddenWhenCreatedByIdIsNull(): void
    {
        $factory = $this->createMock(MassActionFactory::class);
        $acl = $this->createMock(Acl::class);
        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);

        $entity = $this->createMock(MassActionEntity::class);
        $entity->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'createdById' => null,
            default => null,
        });
        $entity->method('getCreatedBy')
            ->willThrowException(new RuntimeException("No 'createdBy'."));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(MassActionEntity::ENTITY_TYPE, 'ma-1')
            ->willReturn($entity);
        $entityManager->expects($this->never())->method('saveEntity');

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $service = new Service($factory, $acl, $jobSchedulerFactory, $entityManager, $user);

        try {
            $service->getStatusData('ma-1');
            $this->fail('Expected Forbidden for getStatusData when createdById is null.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->subscribeToNotificationOnSuccess('ma-1');
            $this->fail('Expected Forbidden for subscribeToNotificationOnSuccess when createdById is null.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }
    }

    public function testServiceProcessRejectsEntityTypeMismatch(): void
    {
        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('create');
        $factory->expects($this->once())->method('check')->with('update', 'Account');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with('Account')->willReturn(true);
        $acl->method('tryCheck')->with('Account')->willReturn(true);

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('createEntity');
        $user = $this->createMock(User::class);

        $service = new Service($factory, $acl, $jobSchedulerFactory, $entityManager, $user);

        $this->expectException(BadRequest::class);

        $service->process(
            'Account',
            'update',
            ServiceParams::create(Params::createWithIds('Role', ['r1']))->withIsIdle(true),
            (object) []
        );
    }

    public function testServiceProcessHandlesNotImplementedFromAclWithForbiddenSilent(): void
    {
        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('create');
        $factory->expects($this->never())->method('check');

        $user = $this->createMock(User::class);

        $aclManager = $this->getMockBuilder(AclManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['check', 'checkScope'])
            ->getMock();
        $aclManager->method('check')
            ->with($user, 'UnknownScope', null)
            ->willThrowException(new NotImplemented("Not implemented."));
        $aclManager->method('checkScope')
            ->with($user, 'UnknownScope', null)
            ->willThrowException(new NotImplemented("Not implemented."));

        $acl = new Acl($aclManager, $user);

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $entityManager = $this->createMock(EntityManager::class);

        $service = new Service($factory, $acl, $jobSchedulerFactory, $entityManager, $user);

        $this->expectException(ForbiddenSilent::class);

        $service->process(
            'UnknownScope',
            'update',
            ServiceParams::create(Params::createWithIds('UnknownScope', ['1'])),
            (object) []
        );
    }

    // -------------------------------------------------------------------------
    // 2. Jobs\Process: Idle job user/param re-validation & Failed state handling
    // -------------------------------------------------------------------------

    /**
     * @return array{
     *     entityManager: EntityManager&\PHPUnit\Framework\MockObject\MockObject,
     *     massActionRepo: RDBRepository<MassActionEntity>&\PHPUnit\Framework\MockObject\MockObject,
     *     userRepo: RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject,
     *     notificationRepo: RDBRepository<Notification>&\PHPUnit\Framework\MockObject\MockObject,
     * }
     */
    private function createJobProcessEntityManagerMocks(): array
    {
        /** @var RDBRepository<MassActionEntity>&\PHPUnit\Framework\MockObject\MockObject $massActionRepo */
        $massActionRepo = $this->createMock(RDBRepository::class);
        /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        /** @var RDBRepository<Notification>&\PHPUnit\Framework\MockObject\MockObject $notificationRepo */
        $notificationRepo = $this->createMock(RDBRepository::class);

        $claimStmt = $this->createMock(PDOStatement::class);
        $claimStmt->method('rowCount')->willReturn(1);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($claimStmt);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new OrmQueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(static fn (string $className): RDBRepository => match ($className) {
                MassActionEntity::class => $massActionRepo,
                User::class => $userRepo,
                Notification::class => $notificationRepo,
                default => throw new RuntimeException("Unexpected repo: {$className}"),
            });

        return [
            'entityManager' => $entityManager,
            'massActionRepo' => $massActionRepo,
            'userRepo' => $userRepo,
            'notificationRepo' => $notificationRepo,
        ];
    }

    public function testJobProcessMarksEntityFailedWhenUserMissingOrDeactivatedOrPortal(): void
    {
        $cases = [
            'missing user' => null,
            'inactive user' => (function (): User {
                $u = $this->createMock(User::class);
                $u->method('getId')->willReturn('u-inactive');
                $u->method('isActive')->willReturn(false);
                $u->method('isPortal')->willReturn(false);

                return $u;
            })(),
            'portal user' => (function (): User {
                $u = $this->createMock(User::class);
                $u->method('getId')->willReturn('u-portal');
                $u->method('isActive')->willReturn(true);
                $u->method('isPortal')->willReturn(true);

                return $u;
            })(),
        ];

        foreach ($cases as $label => $targetUser) {
            $mocks = $this->createJobProcessEntityManagerMocks();

            $statuses = [];
            $entity = $this->createMock(MassActionEntity::class);
            $entity->method('getId')->willReturn('ma-1');
            $entity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
            $entity->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
                'createdById' => 'user-1',
                'entityType' => 'Account',
                default => null,
            });
            $entity->method('getCreatedBy')->willReturn(Link::create('user-1'));
            $entity->method('getTargetEntityType')->willReturn('Account');
            $entity->method('getAction')->willReturn('update');
            $entity->method('getParams')->willReturn(Params::createWithIds('Account', ['a1']));
            $entity->method('getData')->willReturn(Data::fromRaw((object) []));
            $entity->method('setStatus')->willReturnCallback(
                static function (string $status) use (&$statuses, $entity): MassActionEntity {
                    $statuses[] = $status;

                    return $entity;
                }
            );

            $mocks['massActionRepo']->method('getById')->with('ma-1')->willReturn($entity);
            $mocks['userRepo']->method('getById')->with('user-1')->willReturn($targetUser);
            $mocks['entityManager']->expects($this->once())
                ->method('saveEntity')
                ->with($entity);

            $factory = $this->createMock(MassActionFactory::class);
            $factory->expects($this->never())->method('createForUser');

            $language = $this->createMock(Language::class);
            $aclManager = $this->createMock(AclManager::class);

            $job = new JobProcess($mocks['entityManager'], $factory, $language, $aclManager);

            $threw = false;

            try {
                $job->run(JobData::create()->withTargetId('ma-1'));
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected RuntimeException for case: {$label}");
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessMarksEntityFailedWhenParamsCorrupted(): void
    {
        $mocks = $this->createJobProcessEntityManagerMocks();

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);

        $statuses = [];
        $entity = $this->createMock(MassActionEntity::class);
        $entity->method('getId')->willReturn('ma-corrupt');
        $entity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $entity->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'createdById' => 'user-1',
            default => null,
        });
        $entity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $entity->method('getParams')->willThrowException(new RuntimeException('Corrupt params'));
        $entity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $entity): MassActionEntity {
                $statuses[] = $status;

                return $entity;
            }
        );

        $mocks['massActionRepo']->method('getById')->with('ma-corrupt')->willReturn($entity);
        $mocks['userRepo']->method('getById')->with('user-1')->willReturn($user);
        $mocks['entityManager']->expects($this->once())->method('saveEntity')->with($entity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);
        $aclManager = $this->createMock(AclManager::class);

        $job = new JobProcess($mocks['entityManager'], $factory, $language, $aclManager);

        try {
            $job->run(JobData::create()->withTargetId('ma-corrupt'));
            $this->fail('Expected RuntimeException for corrupt params.');
        } catch (RuntimeException) {
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessRejectsEntityTypeMismatchAndMarksFailed(): void
    {
        $mocks = $this->createJobProcessEntityManagerMocks();

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);

        $statuses = [];
        $entity = $this->createMock(MassActionEntity::class);
        $entity->method('getId')->willReturn('ma-mismatch');
        $entity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $entity->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'createdById' => 'user-1',
            'entityType' => 'Account',
            default => null,
        });
        $entity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $entity->method('getTargetEntityType')->willReturn('Account');
        $entity->method('getAction')->willReturn('update');
        $entity->method('getParams')->willReturn(Params::createWithIds('Role', ['r1']));
        $entity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $entity): MassActionEntity {
                $statuses[] = $status;

                return $entity;
            }
        );

        $mocks['massActionRepo']->method('getById')->with('ma-mismatch')->willReturn($entity);
        $mocks['userRepo']->method('getById')->with('user-1')->willReturn($user);
        $mocks['entityManager']->expects($this->once())->method('saveEntity')->with($entity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);
        $aclManager = $this->createMock(AclManager::class);

        $job = new JobProcess($mocks['entityManager'], $factory, $language, $aclManager);

        try {
            $job->run(JobData::create()->withTargetId('ma-mismatch'));
            $this->fail('Expected RuntimeException for entityType mismatch.');
        } catch (RuntimeException) {
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessRejectsRevokedScopeAclAndMarksFailed(): void
    {
        $mocks = $this->createJobProcessEntityManagerMocks();

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);

        $statuses = [];
        $entity = $this->createMock(MassActionEntity::class);
        $entity->method('getId')->willReturn('ma-no-scope');
        $entity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $entity->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'createdById' => 'user-1',
            'entityType' => 'Account',
            default => null,
        });
        $entity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $entity->method('getTargetEntityType')->willReturn('Account');
        $entity->method('getAction')->willReturn('update');
        $entity->method('getParams')->willReturn(Params::createWithIds('Account', ['a1']));
        $entity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $entity): MassActionEntity {
                $statuses[] = $status;

                return $entity;
            }
        );

        $mocks['massActionRepo']->method('getById')->with('ma-no-scope')->willReturn($entity);
        $mocks['userRepo']->method('getById')->with('user-1')->willReturn($user);
        $mocks['entityManager']->expects($this->once())->method('saveEntity')->with($entity);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkScope')
            ->with($user, 'Account')
            ->willReturn(false);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);

        $job = new JobProcess($mocks['entityManager'], $factory, $language, $aclManager);

        try {
            $job->run(JobData::create()->withTargetId('ma-no-scope'));
            $this->fail('Expected RuntimeException for revoked scope ACL.');
        } catch (RuntimeException) {
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessRejectsNonStringUserScopesAndMarksFailed(): void
    {
        $mocks = $this->createJobProcessEntityManagerMocks();

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $user->expects($this->never())->method('setScopes');

        $statuses = [];
        $entity = $this->createMock(MassActionEntity::class);
        $entity->method('getId')->willReturn('ma-bad-scopes');
        $entity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $entity->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'createdById' => 'user-1',
            default => null,
        });
        $entity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $entity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $entity): MassActionEntity {
                $statuses[] = $status;

                return $entity;
            }
        );

        $mocks['massActionRepo']->method('getById')->with('ma-bad-scopes')->willReturn($entity);
        $mocks['userRepo']->method('getById')->with('user-1')->willReturn($user);
        $mocks['entityManager']->expects($this->once())->method('saveEntity')->with($entity);

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);
        $aclManager = $this->createMock(AclManager::class);

        $job = new JobProcess($mocks['entityManager'], $factory, $language, $aclManager);

        try {
            $job->run(
                JobData::create([JobProcess::PARAM_USER_SCOPES => ['Account', 123, null]])
                    ->withTargetId('ma-bad-scopes')
            );
            $this->fail('Expected RuntimeException for non-string userScopes.');
        } catch (RuntimeException) {
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessAppliesValidStringUserScopesAndRejectsNonArray(): void
    {
        // Valid string list scopes are forwarded to User::setScopes.
        $mocks = $this->createJobProcessEntityManagerMocks();

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $user->expects($this->once())->method('setScopes')->with(['Account']);

        $entity = $this->createMock(MassActionEntity::class);
        $entity->method('getId')->willReturn('ma-scopes-ok');
        $entity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $entity->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'createdById' => 'user-1',
            'entityType' => 'Account',
            default => null,
        });
        $entity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $entity->method('getTargetEntityType')->willReturn('Account');
        $entity->method('getAction')->willReturn('update');
        $entity->method('getParams')->willReturn(Params::createWithIds('Account', ['a1']));
        $entity->method('getData')->willReturn(Data::fromRaw((object) []));
        $entity->method('notifyOnFinish')->willReturn(false);
        $entity->method('setStatus')->willReturnSelf();
        $entity->method('setProcessedCount')->willReturnSelf();

        $mocks['massActionRepo']->method('getById')->with('ma-scopes-ok')->willReturn($entity);
        $mocks['userRepo']->method('getById')->with('user-1')->willReturn($user);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->with($user, 'Account')->willReturn(true);

        $massAction = $this->createMock(MassAction::class);
        $massAction->expects($this->once())->method('process')->willReturn(new Result(1, ['a1']));

        $factory = $this->createMock(MassActionFactory::class);
        $factory->method('createForUser')->willReturn($massAction);

        $language = $this->createMock(Language::class);

        $job = new JobProcess($mocks['entityManager'], $factory, $language, $aclManager);
        $job->run(
            JobData::create([JobProcess::PARAM_USER_SCOPES => ['Account']])
                ->withTargetId('ma-scopes-ok')
        );

        // Non-array userScopes marks entity Failed.
        $mocks2 = $this->createJobProcessEntityManagerMocks();

        $user2 = $this->createMock(User::class);
        $user2->method('getId')->willReturn('user-1');
        $user2->method('isActive')->willReturn(true);
        $user2->method('isPortal')->willReturn(false);
        $user2->expects($this->never())->method('setScopes');

        $statuses2 = [];
        $entity2 = $this->createMock(MassActionEntity::class);
        $entity2->method('getId')->willReturn('ma-scopes-str');
        $entity2->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $entity2->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'createdById' => 'user-1',
            default => null,
        });
        $entity2->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $entity2->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses2, $entity2): MassActionEntity {
                $statuses2[] = $status;

                return $entity2;
            }
        );

        $mocks2['massActionRepo']->method('getById')->with('ma-scopes-str')->willReturn($entity2);
        $mocks2['userRepo']->method('getById')->with('user-1')->willReturn($user2);
        $mocks2['entityManager']->expects($this->once())->method('saveEntity')->with($entity2);

        $factory2 = $this->createMock(MassActionFactory::class);
        $factory2->expects($this->never())->method('createForUser');

        $job2 = new JobProcess($mocks2['entityManager'], $factory2, $language, $this->createMock(AclManager::class));

        try {
            $job2->run(
                JobData::create([JobProcess::PARAM_USER_SCOPES => 'Account'])
                    ->withTargetId('ma-scopes-str')
            );
            $this->fail('Expected RuntimeException for non-array userScopes.');
        } catch (RuntimeException) {
            $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statuses2);
        }
    }

    public function testJobProcessFailsClosedWhenCreatedByMissingAndNotifiesOnValidFinish(): void
    {
        // Case 1: Missing createdBy fails closed and marks MassAction Failed before invoking factory.
        $mocksFail = $this->createJobProcessEntityManagerMocks();

        $statusesFail = [];
        $entityFail = $this->createMock(MassActionEntity::class);
        $entityFail->method('getId')->willReturn('ma-no-creator');
        $entityFail->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $entityFail->method('getCreatedBy')->willThrowException(new RuntimeException("No 'createdBy'."));
        $entityFail->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statusesFail, $entityFail): MassActionEntity {
                $statusesFail[] = $status;

                return $entityFail;
            }
        );

        $mocksFail['massActionRepo']->method('getById')->with('ma-no-creator')->willReturn($entityFail);
        $mocksFail['entityManager']->expects($this->once())->method('saveEntity')->with($entityFail);

        $factoryFail = $this->createMock(MassActionFactory::class);
        $factoryFail->expects($this->never())->method('createForUser');

        $jobFail = new JobProcess(
            $mocksFail['entityManager'],
            $factoryFail,
            $this->createMock(Language::class),
            $this->createMock(AclManager::class)
        );

        $caughtMissingCreator = false;
        try {
            $jobFail->run(JobData::create()->withTargetId('ma-no-creator'));
        } catch (RuntimeException) {
            $caughtMissingCreator = true;
        }
        $this->assertTrue($caughtMissingCreator);
        $this->assertSame([MassActionEntity::STATUS_RUNNING, MassActionEntity::STATUS_FAILED], $statusesFail);

        // Case 2: Valid creator + notifyOnFinish sends Notification to createdBy user.
        $mocks = $this->createJobProcessEntityManagerMocks();

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);

        $entity = $this->createMock(MassActionEntity::class);
        $entity->method('getId')->willReturn('ma-notify');
        $entity->method('getStatus')->willReturn(MassActionEntity::STATUS_PENDING);
        $entity->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'createdById' => 'user-1',
            'entityType' => 'Account',
            default => null,
        });
        $entity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $entity->method('getTargetEntityType')->willReturn('Account');
        $entity->method('getAction')->willReturn('update');
        $entity->method('getParams')->willReturn(Params::createWithIds('Account', ['a1']));
        $entity->method('getData')->willReturn(Data::fromRaw((object) []));
        $entity->method('notifyOnFinish')->willReturn(true);
        $entity->method('setStatus')->willReturnSelf();
        $entity->method('setProcessedCount')->willReturnSelf();

        $notification = $this->createMock(Notification::class);
        $notification->method('setType')->willReturnSelf();
        $notification->method('setMessage')->willReturnSelf();
        $notification->expects($this->once())->method('setUserId')->with('user-1')->willReturnSelf();

        $mocks['massActionRepo']->method('getById')->with('ma-notify')->willReturn($entity);
        $mocks['userRepo']->method('getById')->with('user-1')->willReturn($user);
        $mocks['notificationRepo']->expects($this->once())->method('getNew')->willReturn($notification);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->with($user, 'Account')->willReturn(true);

        $massAction = $this->createMock(MassAction::class);
        $massAction->expects($this->once())
            ->method('process')
            ->willReturn(new Result(1, ['a1']));

        $factory = $this->createMock(MassActionFactory::class);
        $factory->expects($this->once())
            ->method('createForUser')
            ->with('update', 'Account', $user)
            ->willReturn($massAction);

        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturn('Done');

        $job = new JobProcess($mocks['entityManager'], $factory, $language, $aclManager);
        $job->run(JobData::create()->withTargetId('ma-notify'));
    }

    // -------------------------------------------------------------------------
    // 3. Params: Deserialization hardening & input validation
    // -------------------------------------------------------------------------

    public function testParamsFromRawRejectsInvalidEntityTypeAndIds(): void
    {
        /** @var array<string, array{params: array<string, mixed>, entityType: ?string}> $badCases */
        $badCases = [
            'empty entityType' => ['params' => ['entityType' => '', 'ids' => ['1']], 'entityType' => null],
            'whitespace entityType' => ['params' => ['entityType' => '   ', 'ids' => ['1']], 'entityType' => null],
            'untrimmed entityType' => ['params' => ['entityType' => ' Account ', 'ids' => ['1']], 'entityType' => null],
            'non-string entityType' => ['params' => ['entityType' => 123, 'ids' => ['1']], 'entityType' => null],
            'untrimmed arg entityType' => ['params' => ['ids' => ['1']], 'entityType' => ' Account'],
            'empty ids list' => ['params' => ['ids' => []], 'entityType' => 'Account'],
            'associative ids' => ['params' => ['ids' => ['a' => '1']], 'entityType' => 'Account'],
            'non-string id' => ['params' => ['ids' => [123]], 'entityType' => 'Account'],
            'empty string id' => ['params' => ['ids' => ['']], 'entityType' => 'Account'],
            'whitespace id' => ['params' => ['ids' => ['   ']], 'entityType' => 'Account'],
            'untrimmed id' => ['params' => ['ids' => [' id-1 ']], 'entityType' => 'Account'],
        ];

        foreach ($badCases as $label => $case) {
            $threw = false;

            try {
                /** @phpstan-ignore argument.type */
                Params::fromRaw($case['params'], $case['entityType']);
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected RuntimeException for Params::fromRaw case: {$label}");
        }
    }

    public function testParamsCreateWithSearchParamsRejectsInvalidEntityType(): void
    {
        foreach (['', '   ', ' Account', 'Account ', "\tAccount\n"] as $badEntityType) {
            $threw = false;

            try {
                Params::createWithSearchParams($badEntityType, SearchParams::create());
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertTrue(
                $threw,
                'Expected RuntimeException for createWithSearchParams entityType: ' . var_export($badEntityType, true)
            );
        }
    }

    public function testParamsFromSerializedRawRejectsCorruptAndMaliciousPayloads(): void
    {
        $validSearchParamsSerialized = serialize(SearchParams::create());
        $nullSerialized = serialize(null);

        $craftParamsPayload = static function (array $data): string {
            $inner = serialize($data);
            // Replace 'a:N:{...}' prefix with 'O:27:"Espo\Core\MassAction\Params":N:{...}'
            $rest = substr($inner, 1);

            return base64_encode('O:' . strlen(Params::class) . ':"' . Params::class . '"' . $rest);
        };

        $badPayloads = [
            'invalid base64' => '!!!not-valid-base64!!!',
            'empty string' => '',
            'corrupt serialized' => base64_encode('O:99:"Corrupt'),
            'array payload' => base64_encode(serialize(['entityType' => 'Account'])),
            'string payload' => base64_encode(serialize('Account')),
            'stdClass payload' => base64_encode(serialize(new stdClass())),
            'SearchParams payload' => base64_encode(serialize(SearchParams::create())),
            'empty Params object' => base64_encode('O:' . strlen(Params::class) . ':"' . Params::class . '":0:{}'),
            'untrimmed entityType' => $craftParamsPayload([
                'entityType' => ' Account ',
                'ids' => ['id-1'],
                'searchParams' => $nullSerialized,
            ]),
            'both ids and searchParams' => $craftParamsPayload([
                'entityType' => 'Account',
                'ids' => ['id-1'],
                'searchParams' => $validSearchParamsSerialized,
            ]),
            'neither ids nor searchParams' => $craftParamsPayload([
                'entityType' => 'Account',
                'ids' => null,
                'searchParams' => $nullSerialized,
            ]),
            'empty ids list' => $craftParamsPayload([
                'entityType' => 'Account',
                'ids' => [],
                'searchParams' => $nullSerialized,
            ]),
            'non-string id in serialized' => $craftParamsPayload([
                'entityType' => 'Account',
                'ids' => [123],
                'searchParams' => $nullSerialized,
            ]),
            'corrupt searchParams string' => $craftParamsPayload([
                'entityType' => 'Account',
                'ids' => null,
                'searchParams' => 'O:99:"Corrupt',
            ]),
            'non-SearchParams inner object' => $craftParamsPayload([
                'entityType' => 'Account',
                'ids' => null,
                'searchParams' => serialize(new stdClass()),
            ]),
            'boolean false inner searchParams' => $craftParamsPayload([
                'entityType' => 'Account',
                'ids' => null,
                'searchParams' => serialize(false),
            ]),
            'non-string searchParams field' => $craftParamsPayload([
                'entityType' => 'Account',
                'ids' => ['id-1'],
                'searchParams' => 12345,
            ]),
        ];

        foreach ($badPayloads as $label => $payload) {
            $threw = false;

            try {
                Params::fromSerializedRaw($payload);
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected RuntimeException for serialized payload: {$label}");
        }
    }

    public function testParamsFromSerializedRawRoundTripsIdsAndSearchParams(): void
    {
        $idsParams = Params::createWithIds('Account', ['id-1', 'id-2']);
        $restoredIds = Params::fromSerializedRaw(base64_encode(serialize($idsParams)));

        $this->assertSame('Account', $restoredIds->getEntityType());
        $this->assertTrue($restoredIds->hasIds());
        $this->assertSame(['id-1', 'id-2'], $restoredIds->getIds());

        $spParams = Params::createWithSearchParams('Account', SearchParams::create()->withPrimaryFilter('active'));
        $restoredSp = Params::fromSerializedRaw(base64_encode(serialize($spParams)));

        $this->assertSame('Account', $restoredSp->getEntityType());
        $this->assertFalse($restoredSp->hasIds());
        $this->assertSame('active', $restoredSp->getSearchParams()->getPrimaryFilter());
    }

    public function testParamsFromRawRejectsMalformedWhereAndInvalidLegacyAdjustItems(): void
    {
        /** @var array<string, array<string, mixed>> $badCases */
        $badCases = [
            'associative where' => [
                'where' => ['type' => 'equals', 'attribute' => 'name', 'value' => 'foo'],
            ],
            'non-list where keys' => [
                'where' => [1 => ['type' => 'equals', 'attribute' => 'name', 'value' => 'foo']],
            ],
            'scalar string item in where' => [
                'where' => ['bogus'],
            ],
            'scalar int item in where' => [
                'where' => [123],
            ],
            'null item in where' => [
                'where' => [null],
            ],
            'missing type in where item' => [
                'where' => [['attribute' => 'name', 'value' => 'foo']],
            ],
            'non-string bool type in where item' => [
                'where' => [['type' => true, 'value' => ['onlyMy']]],
            ],
            'empty type in where item' => [
                'where' => [['type' => '', 'value' => 'foo']],
            ],
            'textFilter with array value' => [
                'where' => [['type' => 'textFilter', 'value' => ['bad']]],
            ],
            'textFilter with int value' => [
                'where' => [['type' => 'textFilter', 'value' => 123]],
            ],
            'textFilter with empty string value' => [
                'where' => [['type' => 'textFilter', 'value' => '']],
            ],
            'textFilter with null value' => [
                'where' => [['type' => 'textFilter', 'value' => null]],
            ],
            'primary with array value' => [
                'where' => [['type' => 'primary', 'value' => ['bad']]],
            ],
            'primary with int value' => [
                'where' => [['type' => 'primary', 'value' => 42]],
            ],
            'primary with empty string value' => [
                'where' => [['type' => 'primary', 'value' => '']],
            ],
            'bool with string value' => [
                'where' => [['type' => 'bool', 'value' => 'onlyMy']],
            ],
            'bool with int list item' => [
                'where' => [['type' => 'bool', 'value' => [123]]],
            ],
            'bool with associative array value' => [
                'where' => [['type' => 'bool', 'value' => ['a' => 'onlyMy']]],
            ],
            'bool with empty string item' => [
                'where' => [['type' => 'bool', 'value' => ['']]],
            ],
            'nested searchParams.where scalar item' => [
                'searchParams' => ['where' => ['scalar']],
            ],
            'nested searchParams.where bad textFilter' => [
                'searchParams' => ['where' => [['type' => 'textFilter', 'value' => ['bad']]]],
            ],
            'nested searchParams.where bad bool' => [
                'searchParams' => ['where' => [['type' => 'bool', 'value' => [123]]]],
            ],
            'nested searchParams.where non-array' => [
                'searchParams' => ['where' => 'invalid'],
            ],
        ];

        foreach ($badCases as $label => $raw) {
            $threw = false;

            try {
                /** @phpstan-ignore argument.type */
                Params::fromRaw($raw, 'Account');
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected RuntimeException for malformed where case: {$label}");
        }
    }

    public function testParamsFromRawAcceptsValidLegacyWhereAdjustItems(): void
    {
        $params = Params::fromRaw(
            [
                'where' => [
                    ['type' => 'primary', 'value' => 'active'],
                    ['type' => 'textFilter', 'value' => 'acme'],
                    ['type' => 'bool', 'value' => ['onlyMy', 'followed']],
                    ['type' => 'equals', 'attribute' => 'name', 'value' => 'Test'],
                ],
            ],
            'Account'
        );

        $searchParams = $params->getSearchParams();

        $this->assertSame('active', $searchParams->getPrimaryFilter());
        $this->assertSame('acme', $searchParams->getTextFilter());
        $this->assertSame(['onlyMy', 'followed'], $searchParams->getBoolFilterList());
        $this->assertNotNull($searchParams->getWhere());
    }

    public function testParamsFromSerializedRawRevalidatesAndStripsSelectFromSearchParams(): void
    {
        $craftParamsPayload = static function (array $data): string {
            $inner = serialize($data);
            $rest = substr($inner, 1);

            return base64_encode('O:' . strlen(Params::class) . ':"' . Params::class . '"' . $rest);
        };

        $craftSearchParamsSerialized = static function (mixed $rawParams): string {
            $propName = "\0" . SearchParams::class . "\0rawParams";
            $inner = serialize([$propName => $rawParams]);
            $rest = substr($inner, 1);

            return 'O:' . strlen(SearchParams::class) . ':"' . SearchParams::class . '"' . $rest;
        };

        // 1. Tampered SearchParams with 'select' has 'select' stripped during unserialization.
        $spWithSelect = SearchParams::create()
            ->withSelect(['id', 'password'])
            ->withPrimaryFilter('active');

        $payloadWithSelect = $craftParamsPayload([
            'entityType' => 'Account',
            'ids' => null,
            'searchParams' => serialize($spWithSelect),
        ]);

        $restored = Params::fromSerializedRaw($payloadWithSelect);

        $this->assertNull($restored->getSearchParams()->getSelect());
        $this->assertSame('active', $restored->getSearchParams()->getPrimaryFilter());

        // 2. Tampered SearchParams with invalid rawParams fields or malformed where are rejected.
        $badSearchParamsCases = [
            'invalid order' => $craftSearchParamsSerialized(['order' => 'INVALID']),
            'invalid maxSize' => $craftSearchParamsSerialized(['maxSize' => 'bad']),
            'malformed where scalar item' => $craftSearchParamsSerialized(['where' => ['scalar']]),
            'malformed where textFilter array' => $craftSearchParamsSerialized([
                'where' => [['type' => 'textFilter', 'value' => ['bad']]],
            ]),
            'malformed where bool non-string' => $craftSearchParamsSerialized([
                'where' => [['type' => 'bool', 'value' => [123]]],
            ]),
            'non-array rawParams property' => $craftSearchParamsSerialized('corrupted'),
        ];

        foreach ($badSearchParamsCases as $label => $serializedSp) {
            $payload = $craftParamsPayload([
                'entityType' => 'Account',
                'ids' => null,
                'searchParams' => $serializedSp,
            ]);

            $threw = false;

            try {
                Params::fromSerializedRaw($payload);
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected RuntimeException for tampered serialized SearchParams: {$label}");
        }
    }

    // -------------------------------------------------------------------------
    // 4. Api\PostProcess: Input validation & 500 -> 400 fixes
    // -------------------------------------------------------------------------

    public function testPostProcessRejectsMalformedBodiesWithBadRequest(): void
    {
        $badBodies = [
            'untrimmed entityType' => (object) [
                'entityType' => ' Account ',
                'action' => 'update',
                'params' => (object) ['ids' => ['1']],
            ],
            'whitespace entityType' => (object) [
                'entityType' => '   ',
                'action' => 'update',
                'params' => (object) ['ids' => ['1']],
            ],
            'untrimmed action' => (object) [
                'entityType' => 'Account',
                'action' => ' update ',
                'params' => (object) ['ids' => ['1']],
            ],
            'whitespace action' => (object) [
                'entityType' => 'Account',
                'action' => "\t\n",
                'params' => (object) ['ids' => ['1']],
            ],
            'non-stdClass data (array)' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['ids' => ['1']],
                'data' => ['a', 'b'],
            ],
            'non-stdClass data (string)' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['ids' => ['1']],
                'data' => 'invalid',
            ],
            'non-bool idle (string)' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['ids' => ['1']],
                'idle' => 'true',
            ],
            'non-bool idle (int)' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['ids' => ['1']],
                'idle' => 1,
            ],
            'non-bool idle (array)' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['ids' => ['1']],
                'idle' => ['truthy'],
            ],
            'combined ids and where' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) [
                    'ids' => ['1'],
                    'where' => [],
                ],
            ],
            'combined ids and searchParams' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) [
                    'ids' => ['1'],
                    'searchParams' => (object) ['primaryFilter' => 'all'],
                ],
            ],
            'non-array where' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['where' => 'invalid'],
            ],
            'object where' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['where' => (object) []],
            ],
            'scalar searchParams' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['searchParams' => 'invalid'],
            ],
            'scalar selectData' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['selectData' => 123],
            ],
            'JSON array searchParams (broad-match prevention)' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['searchParams' => ['bogus']],
            ],
            'empty JSON array searchParams' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['searchParams' => []],
            ],
            'JSON array selectData' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['selectData' => ['bogus']],
            ],
            'scalar item in where' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['where' => ['scalar']],
            ],
            'scalar item in searchParams.where' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['searchParams' => (object) ['where' => ['scalar']]],
            ],
            'bad legacy textFilter in where' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['where' => [(object) ['type' => 'textFilter', 'value' => ['bad']]]],
            ],
            'bad legacy bool in searchParams.where' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) [
                    'searchParams' => (object) [
                        'where' => [(object) ['type' => 'bool', 'value' => [123]]],
                    ],
                ],
            ],
            'unencodable where (JsonException -> BadRequest)' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['where' => [['type' => 'equals', 'attribute' => 'amount', 'value' => NAN]]],
            ],
            'invalid searchParams order (InvalidArgumentException -> BadRequest)' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['searchParams' => (object) ['order' => 'INVALID']],
            ],
            'invalid searchParams maxSize' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['searchParams' => (object) ['maxSize' => 'bad']],
            ],
            'empty ids list' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['ids' => []],
            ],
            'non-string id' => (object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['ids' => [123]],
            ],
        ];

        foreach ($badBodies as $label => $body) {
            $service = $this->createMock(Service::class);
            $service->expects($this->never())->method('process');

            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            $action = new PostProcess($service);

            try {
                $action->process($request);
                $this->fail("Expected BadRequest for PostProcess body: {$label}");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPostProcessAcceptsValidRequest(): void
    {
        $service = $this->createMock(Service::class);
        $service->expects($this->once())
            ->method('process')
            ->with(
                'Account',
                'update',
                $this->callback(static fn (ServiceParams $sp): bool => $sp->isIdle() === true),
                $this->isInstanceOf(stdClass::class)
            )
            ->willReturn(ServiceResult::createWithId('job-1'));

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'entityType' => 'Account',
            'action' => 'update',
            'params' => (object) ['ids' => ['id-1']],
            'data' => (object) ['type' => 'Customer'],
            'idle' => true,
        ]);

        $action = new PostProcess($service);
        $response = $action->process($request);

        $this->assertSame('{"id":"job-1"}', (string) $response->getBody());
    }

    // -------------------------------------------------------------------------
    // 5. Actions\MassConvertCurrency: Missing continue; & input validation
    // -------------------------------------------------------------------------

    /**
     * @param Entity[] $entities
     */
    private function createCollectionQueryMocks(
        CoreEntityManager&\PHPUnit\Framework\MockObject\MockObject $entityManager,
        string $entityType,
        array $entities
    ): void {
        $collection = new EntityCollection($entities);

        /** @var RDBSelectBuilder<Entity>&\PHPUnit\Framework\MockObject\MockObject $selectBuilder */
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('sth')->willReturnSelf();
        $selectBuilder->method('find')->willReturn($collection);

        /** @var RDBRepository<Entity>&\PHPUnit\Framework\MockObject\MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($selectBuilder);

        $entityManager->method('getRDBRepository')
            ->with($entityType)
            ->willReturn($repo);
    }

    public function testMassConvertCurrencyDoesNotSaveOrCountEntitiesWhenConverterThrows(): void
    {
        $exceptions = [
            'Forbidden' => new Forbidden('Locked'),
            'BadRequest' => new BadRequest('Bad'),
            'Conflict' => new Conflict('Conflict'),
        ];

        foreach ($exceptions as $label => $exception) {
            $failedEntity = $this->createMock(CoreEntity::class);
            $failedEntity->method('getId')->willReturn('opp-fail');

            $okEntity = $this->createMock(CoreEntity::class);
            $okEntity->method('getId')->willReturn('opp-ok');

            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Opportunity']));

            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->with('Opportunity', Table::ACTION_EDIT)->willReturn(true);
            $acl->method('getPermissionLevel')->with(Permission::MASS_UPDATE)->willReturn(Table::LEVEL_YES);
            $acl->method('checkEntity')->willReturn(true);

            $entityManager = $this->createMock(CoreEntityManager::class);
            $this->createCollectionQueryMocks($entityManager, 'Opportunity', [$failedEntity, $okEntity]);
            $entityManager->expects($this->once())
                ->method('saveEntity')
                ->with($okEntity, $this->anything());

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturn(null);

            $configDataProvider = $this->createMock(CurrencyConfigDataProvider::class);
            $configDataProvider->method('getBaseCurrency')->willReturn('USD');
            $configDataProvider->method('hasCurrency')
                ->willReturnCallback(static fn (string $code): bool => in_array($code, ['USD', 'EUR', 'GBP'], true));
            $configDataProvider->method('getCurrencyRates')
                ->willReturn(CurrencyRates::fromAssoc(['USD' => 1.0, 'EUR' => 0.9, 'GBP' => 0.8], 'USD'));

            /** @var EntityConverter<Entity>&\PHPUnit\Framework\MockObject\MockObject $converter */
            $converter = $this->createMock(EntityConverter::class);
            $converter->method('convert')
                ->willReturnCallback(static function (Entity $e) use ($failedEntity, $exception): void {
                    if ($e === $failedEntity) {
                        throw $exception;
                    }
                });

            $converterFactory = $this->createMock(EntityConverterFactory::class);
            $converterFactory->method('create')->with('Opportunity')->willReturn($converter);

            $user = $this->createMock(User::class);
            $user->method('getId')->willReturn('user-1');

            $log = $this->createMock(Log::class);
            $log->expects($this->once())->method('info');

            $action = new MassConvertCurrency(
                $queryBuilder,
                $acl,
                $entityManager,
                $metadata,
                $configDataProvider,
                $converterFactory,
                $user,
                $log
            );

            $result = $action->process(
                Params::createWithIds('Opportunity', ['opp-fail', 'opp-ok']),
                Data::fromRaw((object) ['targetCurrency' => 'EUR'])
            );

            $this->assertSame(1, $result->getCount(), "Count mismatch for {$label}");
            $this->assertSame(['opp-ok'], $result->getIds(), "IDs mismatch for {$label}");
        }
    }

    public function testMassConvertCurrencyRejectsInvalidTargetCurrencyAndRates(): void
    {
        $badDataList = [
            'non-string targetCurrency (array)' => (object) ['targetCurrency' => ['EUR']],
            'non-string targetCurrency (int)' => (object) ['targetCurrency' => 123],
            'non-string targetCurrency (bool)' => (object) ['targetCurrency' => true],
            'whitespace targetCurrency' => (object) ['targetCurrency' => '   '],
            'untrimmed targetCurrency' => (object) ['targetCurrency' => ' EUR '],
            'string rate value' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => 'abc']],
            'zero rate value' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => 0]],
            'negative rate value' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => -1.5]],
            'NAN rate value' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => NAN]],
            'INF rate value' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => INF]],
            'array rate value' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => [1.0]]],
            'bool rate value' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => true]],
            'numeric currency code key' => (object) ['targetCurrency' => 'USD', 'rates' => (object) ['123' => 1.5]],
            'empty currency code key' => (object) ['targetCurrency' => 'USD', 'rates' => (object) ['   ' => 0.9]],
            'non-object rates (array)' => (object) ['targetCurrency' => 'EUR', 'rates' => ['EUR' => 0.9]],
            'non-object rates (string)' => (object) ['targetCurrency' => 'EUR', 'rates' => '0.9'],
            'missing target currency rate in custom rates' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['GBP' => 0.8]],
            'negative INF rate value' => (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => -INF]],
            'unknown target currency (3-char)' => (object) ['targetCurrency' => 'ZZZ'],
            'invalid target currency length (4-char)' => (object) ['targetCurrency' => 'EURO'],
            'invalid target currency length (2-char)' => (object) ['targetCurrency' => 'EU'],
        ];

        foreach ($badDataList as $label => $rawData) {
            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->expects($this->never())->method('build');

            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturn(true);
            $acl->method('getPermissionLevel')->with(Permission::MASS_UPDATE)->willReturn(Table::LEVEL_YES);

            $entityManager = $this->createMock(CoreEntityManager::class);
            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturn(null);

            $configDataProvider = $this->createMock(CurrencyConfigDataProvider::class);
            $configDataProvider->method('getBaseCurrency')->willReturn('USD');
            $configDataProvider->method('hasCurrency')
                ->willReturnCallback(static fn (string $code): bool => in_array($code, ['USD', 'EUR', 'GBP'], true));
            $configDataProvider->method('getCurrencyRates')
                ->willReturn(CurrencyRates::fromAssoc(['USD' => 1.0, 'EUR' => 0.9, 'GBP' => 0.8], 'USD'));

            $converterFactory = $this->createMock(EntityConverterFactory::class);
            $user = $this->createMock(User::class);
            $log = $this->createMock(Log::class);

            $action = new MassConvertCurrency(
                $queryBuilder,
                $acl,
                $entityManager,
                $metadata,
                $configDataProvider,
                $converterFactory,
                $user,
                $log
            );

            try {
                $action->process(
                    Params::createWithIds('Opportunity', ['opp-1']),
                    Data::fromRaw($rawData)
                );
                $this->fail("Expected BadRequest for MassConvertCurrency case: {$label}");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // -------------------------------------------------------------------------
    // 6. Actions\MassFollow & MassUnfollow: userId validation & target user ACL
    // -------------------------------------------------------------------------

    public function testMassFollowRejectsInvalidUserIdAndNonAdminUserId(): void
    {
        $invalidUserIds = ['', '   ', ' u1 ', 123, 0, false, true, ['u1'], (object) []];

        foreach ($invalidUserIds as $badUserId) {
            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->expects($this->never())->method('build');

            $acl = $this->createMock(Acl::class);
            $streamService = $this->createMock(StreamService::class);
            $entityManager = $this->createMock(CoreEntityManager::class);
            $user = $this->createMock(User::class);
            $user->method('isEffectiveAdmin')->willReturn(true);
            $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);

            $action = $this->createMassFollow(
                $queryBuilder,
                $acl,
                $streamService,
                $entityManager,
                $user,
                $userAclManagerProvider
            );

            try {
                $action->process(
                    Params::createWithIds('Account', ['a1']),
                    Data::fromRaw((object) ['userId' => $badUserId])
                );
                $this->fail('Expected BadRequest for MassFollow userId: ' . var_export($badUserId, true));
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }

        // Non-admin passing '0' (previously falsy bypass!) or normal userId must get Forbidden.
        foreach (['0', 'other-user'] as $nonAdminUserId) {
            $queryBuilder = $this->createMock(QueryBuilder::class);
            $acl = $this->createMock(Acl::class);
            $streamService = $this->createMock(StreamService::class);
            $entityManager = $this->createMock(CoreEntityManager::class);
            $user = $this->createMock(User::class);
            $user->method('isEffectiveAdmin')->willReturn(false);
            $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);

            $action = $this->createMassFollow(
                $queryBuilder,
                $acl,
                $streamService,
                $entityManager,
                $user,
                $userAclManagerProvider
            );

            try {
                $action->process(
                    Params::createWithIds('Account', ['a1']),
                    Data::fromRaw((object) ['userId' => $nonAdminUserId])
                );
                $this->fail("Expected Forbidden for non-admin MassFollow userId: {$nonAdminUserId}");
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMassFollowRejectsMissingInactiveSystemOrUnresolvableTargetUser(): void
    {
        // Missing target user -> NotFound
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->expects($this->never())->method('build');
        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $streamService = $this->createMock(StreamService::class);
        $streamService->expects($this->never())->method('followEntity');

        /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('missing-user')->willReturn(null);

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $admin = $this->createMock(User::class);
        $admin->method('isEffectiveAdmin')->willReturn(true);
        $admin->method('getId')->willReturn('admin-1');

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);

        $action = $this->createMassFollow($queryBuilder, $acl, $streamService, $entityManager, $admin, $userAclManagerProvider);

        try {
            $action->process(
                Params::createWithIds('Account', ['a1']),
                Data::fromRaw((object) ['userId' => 'missing-user'])
            );
            $this->fail('Expected NotFound for missing target user in MassFollow.');
        } catch (NotFound) {
            $this->addToAssertionCount(1);
        }

        // Inactive user -> Forbidden
        $inactiveUser = $this->createMock(User::class);
        $inactiveUser->method('getId')->willReturn('inactive-user');
        $inactiveUser->method('isActive')->willReturn(false);
        $inactiveUser->method('isSystem')->willReturn(false);

        // System user -> Forbidden
        $systemUser = $this->createMock(User::class);
        $systemUser->method('getId')->willReturn('system');
        $systemUser->method('isActive')->willReturn(true);
        $systemUser->method('isSystem')->willReturn(true);

        // Portal user without portal (UserAclManagerProvider throws NotAvailable) -> Forbidden
        $orphanPortalUser = $this->createMock(User::class);
        $orphanPortalUser->method('getId')->willReturn('portal-orphan');
        $orphanPortalUser->method('isActive')->willReturn(true);
        $orphanPortalUser->method('isSystem')->willReturn(false);

        $forbiddenUsers = [
            'inactive' => ['id' => 'inactive-user', 'user' => $inactiveUser, 'notAvailable' => false],
            'system' => ['id' => 'system', 'user' => $systemUser, 'notAvailable' => false],
            'orphan portal' => ['id' => 'portal-orphan', 'user' => $orphanPortalUser, 'notAvailable' => true],
        ];

        foreach ($forbiddenUsers as $label => $cfg) {
            $qb = $this->createMock(QueryBuilder::class);
            $qb->expects($this->never())->method('build');

            /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $repo */
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('getById')->with($cfg['id'])->willReturn($cfg['user']);

            $em = $this->createMock(CoreEntityManager::class);
            $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($repo);

            $provider = $this->createMock(UserAclManagerProvider::class);

            if ($cfg['notAvailable']) {
                $provider->method('get')->with($cfg['user'])->willThrowException(new NotAvailable('No portal'));
            }

            $act = $this->createMassFollow($qb, $acl, $streamService, $em, $admin, $provider);

            try {
                $act->process(
                    Params::createWithIds('Account', ['a1']),
                    Data::fromRaw((object) ['userId' => $cfg['id']])
                );
                $this->fail("Expected Forbidden for MassFollow target user: {$label}");
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMassFollowEnforcesTargetUserAclAndSkipsInaccessibleRecords(): void
    {
        $allowedEntity = $this->createMock(Entity::class);
        $allowedEntity->method('getId')->willReturn('acc-allowed');

        $noStreamEntity = $this->createMock(Entity::class);
        $noStreamEntity->method('getId')->willReturn('acc-no-stream');

        $noReadEntity = $this->createMock(Entity::class);
        $noReadEntity->method('getId')->willReturn('acc-no-read');

        $notImplEntity = $this->createMock(Entity::class);
        $notImplEntity->method('getId')->willReturn('acc-not-impl');

        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('target-user');
        $targetUser->method('isActive')->willReturn(true);
        $targetUser->method('isSystem')->willReturn(false);

        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn('admin-1');
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        // Admin has access to everything.
        $adminAcl = $this->createMock(Acl::class);
        $adminAcl->method('tryCheck')->willReturn(true);

        // Target user passes scope-level stream & read checks, but only has both entity-level stream & read on $allowedEntity.
        $targetAclManager = $this->createMock(AclManager::class);
        $targetAclManager->method('checkScope')
            ->willReturnCallback(static fn (User $u, string $scope, ?string $action): bool =>
                $scope === 'Account' && in_array($action, [Table::ACTION_STREAM, Table::ACTION_READ], true));
        $targetAclManager->method('checkEntityStream')
            ->willReturnCallback(static function (User $u, Entity $e) use ($allowedEntity, $noReadEntity, $notImplEntity): bool {
                if ($e === $notImplEntity) {
                    throw new NotImplemented();
                }

                return $e === $allowedEntity || $e === $noReadEntity;
            });
        $targetAclManager->method('checkEntityRead')
            ->willReturnCallback(static fn (User $u, Entity $e): bool => $e === $allowedEntity);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($targetUser)
            ->willReturn($targetAclManager);

        /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-user')->willReturn($targetUser);

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->createCollectionQueryMocks(
            $entityManager,
            'Account',
            [$allowedEntity, $noStreamEntity, $noReadEntity, $notImplEntity]
        );

        $streamService = $this->createMock(StreamService::class);
        $streamService->expects($this->once())
            ->method('followEntity')
            ->with($allowedEntity, 'target-user', true)
            ->willReturn(true);

        $action = $this->createMassFollow(
            $queryBuilder,
            $adminAcl,
            $streamService,
            $entityManager,
            $admin,
            $userAclManagerProvider
        );

        $result = $action->process(
            Params::createWithIds('Account', ['acc-allowed', 'acc-no-stream', 'acc-no-read', 'acc-not-impl']),
            Data::fromRaw((object) ['userId' => 'target-user'])
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['acc-allowed'], $result->getIds());
    }

    public function testMassFollowSelfFollowUsesCallerAclWithoutExtraLookups(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('acc-1');

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isActive')->willReturn(true);
        $user->method('isSystem')->willReturn(false);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnCallback(static fn (string|Entity $subject, ?string $action): bool =>
                ($subject === 'Account' && $action === Table::ACTION_STREAM) ||
                ($subject === $entity && in_array($action, [Table::ACTION_STREAM, Table::ACTION_READ], true)));

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->createCollectionQueryMocks($entityManager, 'Account', [$entity]);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->expects($this->never())->method('get');

        $streamService = $this->createMock(StreamService::class);
        $streamService->expects($this->once())
            ->method('followEntity')
            ->with($entity, 'user-1', true)
            ->willReturn(true);

        $action = $this->createMassFollow(
            $queryBuilder,
            $acl,
            $streamService,
            $entityManager,
            $user,
            $userAclManagerProvider
        );

        $result = $action->process(
            Params::createWithIds('Account', ['acc-1']),
            Data::fromRaw((object) [])
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['acc-1'], $result->getIds());
    }

    public function testMassFollowHandlesNotImplementedOnScopeAndEntityAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isActive')->willReturn(true);
        $user->method('isSystem')->willReturn(false);

        // 1. Scope-level NotImplemented -> Forbidden (not uncaught 500 NotImplemented).
        $scopeAclManager = $this->getMockBuilder(AclManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['check'])
            ->getMock();
        $scopeAclManager->method('check')
            ->with($user, 'CustomScope', Table::ACTION_STREAM)
            ->willThrowException(new NotImplemented("No stream checker."));

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->expects($this->never())->method('build');

        $action = $this->createMassFollow(
            $queryBuilder,
            new Acl($scopeAclManager, $user),
            $this->createMock(StreamService::class),
            $this->createMock(CoreEntityManager::class),
            $user,
            $this->createMock(UserAclManagerProvider::class)
        );

        try {
            $action->process(
                Params::createWithIds('CustomScope', ['c1']),
                Data::fromRaw((object) [])
            );
            $this->fail('Expected Forbidden when scope stream check throws NotImplemented.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // 2. Entity-level NotImplemented -> entity skipped safely.
        $notImplEntity = $this->createMock(Entity::class);
        $notImplEntity->method('getId')->willReturn('acc-not-impl');

        $okEntity = $this->createMock(Entity::class);
        $okEntity->method('getId')->willReturn('acc-ok');

        $entityAclManager = $this->getMockBuilder(AclManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['check'])
            ->getMock();
        $entityAclManager->method('check')
            ->willReturnCallback(static function (User $u, string|Entity $subject, ?string $action) use ($notImplEntity): bool {
                if ($subject === $notImplEntity) {
                    throw new NotImplemented("No entity checker.");
                }

                return true;
            });

        $qb2 = $this->createMock(QueryBuilder::class);
        $qb2->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $em2 = $this->createMock(CoreEntityManager::class);
        $this->createCollectionQueryMocks($em2, 'Account', [$notImplEntity, $okEntity]);

        $streamService2 = $this->createMock(StreamService::class);
        $streamService2->expects($this->once())
            ->method('followEntity')
            ->with($okEntity, 'user-1', true)
            ->willReturn(true);

        $action2 = $this->createMassFollow(
            $qb2,
            new Acl($entityAclManager, $user),
            $streamService2,
            $em2,
            $user,
            $this->createMock(UserAclManagerProvider::class)
        );

        $result = $action2->process(
            Params::createWithIds('Account', ['acc-not-impl', 'acc-ok']),
            Data::fromRaw((object) [])
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['acc-ok'], $result->getIds());
    }

    public function testMassFollowEnforcesSuperAdminIsolation(): void
    {
        $targetSuperAdmin = $this->createMock(User::class);
        $targetSuperAdmin->method('getId')->willReturn('super-1');
        $targetSuperAdmin->method('isActive')->willReturn(true);
        $targetSuperAdmin->method('isSystem')->willReturn(false);
        $targetSuperAdmin->method('isSuperAdmin')->willReturn(true);

        // Regular admin targeting super-admin -> Forbidden before ACL provider or query.
        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('getId')->willReturn('admin-1');
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isSuperAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('super-1')->willReturn($targetSuperAdmin);

        $em = $this->createMock(CoreEntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $qb = $this->createMock(QueryBuilder::class);
        $qb->expects($this->never())->method('build');

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->never())->method('get');

        $streamService = $this->createMock(StreamService::class);
        $streamService->expects($this->never())->method('followEntity');

        $action = $this->createMassFollow($qb, $acl, $streamService, $em, $regularAdmin, $provider);

        try {
            $action->process(
                Params::createWithIds('Account', ['a1']),
                Data::fromRaw((object) ['userId' => 'super-1'])
            );
            $this->fail('Expected Forbidden when non-super-admin targets super-admin in MassFollow.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Super-admin targeting another super-admin -> Allowed.
        $superAdminCaller = $this->createMock(User::class);
        $superAdminCaller->method('getId')->willReturn('super-caller');
        $superAdminCaller->method('isEffectiveAdmin')->willReturn(true);
        $superAdminCaller->method('isSuperAdmin')->willReturn(true);

        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('a1');

        $targetAclManager = $this->createMock(AclManager::class);
        $targetAclManager->method('checkScope')->willReturn(true);
        $targetAclManager->method('checkEntityStream')->willReturn(true);
        $targetAclManager->method('checkEntityRead')->willReturn(true);

        $provider2 = $this->createMock(UserAclManagerProvider::class);
        $provider2->method('get')->with($targetSuperAdmin)->willReturn($targetAclManager);

        $em2 = $this->createMock(CoreEntityManager::class);
        $em2->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->createCollectionQueryMocks($em2, 'Account', [$entity]);

        $qb2 = $this->createMock(QueryBuilder::class);
        $qb2->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $streamService2 = $this->createMock(StreamService::class);
        $streamService2->expects($this->once())
            ->method('followEntity')
            ->with($entity, 'super-1', true)
            ->willReturn(true);

        $action2 = $this->createMassFollow($qb2, $acl, $streamService2, $em2, $superAdminCaller, $provider2);

        $result = $action2->process(
            Params::createWithIds('Account', ['a1']),
            Data::fromRaw((object) ['userId' => 'super-1'])
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['a1'], $result->getIds());
    }

    public function testMassFollowShortCircuitsWhenTargetLacksScopeAccessOrCallerInactive(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn('admin-1');
        $admin->method('isEffectiveAdmin')->willReturn(true);
        $admin->method('isSuperAdmin')->willReturn(false);

        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('target-1');
        $targetUser->method('isActive')->willReturn(true);
        $targetUser->method('isSystem')->willReturn(false);
        $targetUser->method('isSuperAdmin')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        $scopeDenialCases = [
            'no stream scope' => static fn (User $u, string $scope, ?string $action): bool => $action !== Table::ACTION_STREAM,
            'no read scope' => static fn (User $u, string $scope, ?string $action): bool => $action !== Table::ACTION_READ,
            'scope throws NotImplemented' => static function (): bool {
                throw new NotImplemented();
            },
        ];

        foreach ($scopeDenialCases as $label => $scopeCallback) {
            $qb = $this->createMock(QueryBuilder::class);
            $qb->expects($this->never())->method('build');

            $streamService = $this->createMock(StreamService::class);
            $streamService->expects($this->never())->method('followEntity');

            /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $userRepo */
            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

            $em = $this->createMock(CoreEntityManager::class);
            $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
            $em->expects($this->never())->method('getRDBRepository');

            $targetAclManager = $this->createMock(AclManager::class);
            $targetAclManager->method('checkScope')->willReturnCallback($scopeCallback);

            $provider = $this->createMock(UserAclManagerProvider::class);
            $provider->method('get')->with($targetUser)->willReturn($targetAclManager);

            $action = $this->createMassFollow($qb, $acl, $streamService, $em, $admin, $provider);

            $result = $action->process(
                Params::createWithIds('Account', ['a1']),
                Data::fromRaw((object) ['userId' => 'target-1'])
            );

            $this->assertSame(0, $result->getCount(), "Expected 0 count for {$label}");
            $this->assertSame([], $result->getIds(), "Expected empty IDs for {$label}");
        }

        // Inactive self-follow returns Result(0, []) without scanning table.
        $inactiveCaller = $this->createMock(User::class);
        $inactiveCaller->method('getId')->willReturn('inactive-self');
        $inactiveCaller->method('isActive')->willReturn(false);
        $inactiveCaller->method('isSystem')->willReturn(false);

        $qbSelf = $this->createMock(QueryBuilder::class);
        $qbSelf->expects($this->never())->method('build');

        $emSelf = $this->createMock(CoreEntityManager::class);
        $emSelf->expects($this->never())->method('getRDBRepository');

        $streamServiceSelf = $this->createMock(StreamService::class);
        $streamServiceSelf->expects($this->never())->method('followEntity');

        $actionSelf = $this->createMassFollow(
            $qbSelf,
            $acl,
            $streamServiceSelf,
            $emSelf,
            $inactiveCaller,
            $this->createMock(UserAclManagerProvider::class)
        );

        $selfResult = $actionSelf->process(
            Params::createWithIds('Account', ['a1']),
            Data::fromRaw((object) [])
        );

        $this->assertSame(0, $selfResult->getCount());
        $this->assertSame([], $selfResult->getIds());
    }

    public function testMassUnfollowRejectsInvalidNonAdminMissingInactiveAndSystemUserIds(): void
    {
        $invalidUserIds = ['', '   ', ' u1 ', 123, 0, false, true, ['u1'], (object) []];

        foreach ($invalidUserIds as $badUserId) {
            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->expects($this->never())->method('build');
            $streamService = $this->createMock(StreamService::class);
            $entityManager = $this->createMock(CoreEntityManager::class);
            $admin = $this->createMock(User::class);
            $admin->method('isEffectiveAdmin')->willReturn(true);

            $action = new MassUnfollow($queryBuilder, $streamService, $entityManager, $admin);

            try {
                $action->process(
                    Params::createWithIds('Account', ['a1']),
                    Data::fromRaw((object) ['userId' => $badUserId])
                );
                $this->fail('Expected BadRequest for MassUnfollow userId: ' . var_export($badUserId, true));
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }

        // Non-admin passing '0' or normal userId -> Forbidden
        foreach (['0', 'other-user'] as $nonAdminUserId) {
            $queryBuilder = $this->createMock(QueryBuilder::class);
            $streamService = $this->createMock(StreamService::class);
            $entityManager = $this->createMock(CoreEntityManager::class);
            $user = $this->createMock(User::class);
            $user->method('isEffectiveAdmin')->willReturn(false);

            $action = new MassUnfollow($queryBuilder, $streamService, $entityManager, $user);

            try {
                $action->process(
                    Params::createWithIds('Account', ['a1']),
                    Data::fromRaw((object) ['userId' => $nonAdminUserId])
                );
                $this->fail("Expected Forbidden for non-admin MassUnfollow userId: {$nonAdminUserId}");
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }

        // Admin passing missing user -> NotFound
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->expects($this->never())->method('build');
        $streamService = $this->createMock(StreamService::class);
        $streamService->expects($this->never())->method('unfollowEntity');

        /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $missingRepo */
        $missingRepo = $this->createMock(RDBRepository::class);
        $missingRepo->method('getById')->with('missing-user')->willReturn(null);

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($missingRepo);

        $admin = $this->createMock(User::class);
        $admin->method('isEffectiveAdmin')->willReturn(true);
        $admin->method('getId')->willReturn('admin-1');

        $action = new MassUnfollow($queryBuilder, $streamService, $entityManager, $admin);

        try {
            $action->process(
                Params::createWithIds('Account', ['a1']),
                Data::fromRaw((object) ['userId' => 'missing-user'])
            );
            $this->fail('Expected NotFound for missing target user in MassUnfollow.');
        } catch (NotFound) {
            $this->addToAssertionCount(1);
        }

        // Admin passing system user -> Forbidden ("Cannot unfollow system user.")
        // Non-super-admin targeting super-admin -> Forbidden
        $systemUser = $this->createMock(User::class);
        $systemUser->method('isActive')->willReturn(true);
        $systemUser->method('isSystem')->willReturn(true);
        $systemUser->method('isSuperAdmin')->willReturn(false);

        $superAdminTarget = $this->createMock(User::class);
        $superAdminTarget->method('isActive')->willReturn(true);
        $superAdminTarget->method('isSystem')->willReturn(false);
        $superAdminTarget->method('isSuperAdmin')->willReturn(true);

        $admin->method('isSuperAdmin')->willReturn(false);

        foreach (['system' => $systemUser, 'super-admin' => $superAdminTarget] as $label => $target) {
            /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $repo */
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('getById')->with('target-id')->willReturn($target);

            $em = $this->createMock(CoreEntityManager::class);
            $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($repo);

            $act = new MassUnfollow($queryBuilder, $streamService, $em, $admin);

            try {
                $act->process(
                    Params::createWithIds('Account', ['a1']),
                    Data::fromRaw((object) ['userId' => 'target-id'])
                );
                $this->fail("Expected Forbidden for MassUnfollow target user: {$label}");
            } catch (Forbidden $e) {
                if ($label === 'system') {
                    $this->assertSame('Cannot unfollow system user.', $e->getMessage());
                }

                $this->addToAssertionCount(1);
            }
        }

        // Admin CAN unfollow an inactive departed regular user!
        $inactiveUser = $this->createMock(User::class);
        $inactiveUser->method('getId')->willReturn('inactive-user');
        $inactiveUser->method('isActive')->willReturn(false);
        $inactiveUser->method('isSystem')->willReturn(false);
        $inactiveUser->method('isSuperAdmin')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('acc-1');

        /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $inactiveRepo */
        $inactiveRepo = $this->createMock(RDBRepository::class);
        $inactiveRepo->method('getById')->with('inactive-user')->willReturn($inactiveUser);

        $emInactive = $this->createMock(CoreEntityManager::class);
        $emInactive->method('getRDBRepositoryByClass')->with(User::class)->willReturn($inactiveRepo);
        $this->createCollectionQueryMocks($emInactive, 'Account', [$entity]);

        $qbInactive = $this->createMock(QueryBuilder::class);
        $qbInactive->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $streamServiceInactive = $this->createMock(StreamService::class);
        $streamServiceInactive->expects($this->once())
            ->method('unfollowEntity')
            ->with($entity, 'inactive-user')
            ->willReturn(true);

        $actInactive = new MassUnfollow($qbInactive, $streamServiceInactive, $emInactive, $admin);
        $inactiveResult = $actInactive->process(
            Params::createWithIds('Account', ['acc-1']),
            Data::fromRaw((object) ['userId' => 'inactive-user'])
        );

        $this->assertSame(1, $inactiveResult->getCount());
        $this->assertSame(['acc-1'], $inactiveResult->getIds());

        // Super-admin CAN unfollow another super-admin.
        $superAdminCaller = $this->createMock(User::class);
        $superAdminCaller->method('getId')->willReturn('super-caller');
        $superAdminCaller->method('isEffectiveAdmin')->willReturn(true);
        $superAdminCaller->method('isSuperAdmin')->willReturn(true);

        /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $saRepo */
        $saRepo = $this->createMock(RDBRepository::class);
        $saRepo->method('getById')->with('super-target')->willReturn($superAdminTarget);

        $emSa = $this->createMock(CoreEntityManager::class);
        $emSa->method('getRDBRepositoryByClass')->with(User::class)->willReturn($saRepo);
        $this->createCollectionQueryMocks($emSa, 'Account', [$entity]);

        $qbSa = $this->createMock(QueryBuilder::class);
        $qbSa->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $streamServiceSa = $this->createMock(StreamService::class);
        $streamServiceSa->expects($this->once())
            ->method('unfollowEntity')
            ->with($entity, 'super-target')
            ->willReturn(true);

        $actSa = new MassUnfollow($qbSa, $streamServiceSa, $emSa, $superAdminCaller);
        $saResult = $actSa->process(
            Params::createWithIds('Account', ['acc-1']),
            Data::fromRaw((object) ['userId' => 'super-target'])
        );

        $this->assertSame(1, $saResult->getCount());
        $this->assertSame(['acc-1'], $saResult->getIds());
    }

    public function testMassUnfollowSkipsEntitiesWhenUnfollowReturnsFalse(): void
    {
        $skippedEntity = $this->createMock(Entity::class);
        $skippedEntity->method('getId')->willReturn('acc-skip');

        $okEntity = $this->createMock(Entity::class);
        $okEntity->method('getId')->willReturn('acc-ok');

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $entityManager = $this->createMock(CoreEntityManager::class);
        $this->createCollectionQueryMocks($entityManager, 'Account', [$skippedEntity, $okEntity]);

        $streamService = $this->createMock(StreamService::class);
        $streamService->method('unfollowEntity')
            ->willReturnCallback(static fn (Entity $e): bool => $e === $okEntity);

        $action = new MassUnfollow($queryBuilder, $streamService, $entityManager, $user);

        $result = $action->process(
            Params::createWithIds('Account', ['acc-skip', 'acc-ok']),
            Data::fromRaw((object) [])
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['acc-ok'], $result->getIds());
    }

    public function testMassUnfollowSelfUnfollowWorksWithoutUserLookup(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('acc-1');

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->createCollectionQueryMocks($entityManager, 'Account', [$entity]);

        $streamService = $this->createMock(StreamService::class);
        $streamService->expects($this->once())
            ->method('unfollowEntity')
            ->with($entity, 'user-1')
            ->willReturn(true);

        $action = new MassUnfollow($queryBuilder, $streamService, $entityManager, $user);

        $result = $action->process(
            Params::createWithIds('Account', ['acc-1']),
            Data::fromRaw((object) [])
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['acc-1'], $result->getIds());
    }

    public function testMassConvertCurrencyAcceptsValidCustomRates(): void
    {
        $entity = $this->createMock(CoreEntity::class);
        $entity->method('getId')->willReturn('opp-1');

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Opportunity']));

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::MASS_UPDATE)->willReturn(Table::LEVEL_YES);
        $acl->method('checkEntity')->willReturn(true);

        $entityManager = $this->createMock(CoreEntityManager::class);
        $this->createCollectionQueryMocks($entityManager, 'Opportunity', [$entity]);
        $entityManager->expects($this->once())->method('saveEntity')->with($entity, $this->anything());

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $configDataProvider = $this->createMock(CurrencyConfigDataProvider::class);
        $configDataProvider->method('getBaseCurrency')->willReturn('USD');
        $configDataProvider->method('hasCurrency')
            ->willReturnCallback(static fn (string $code): bool => in_array($code, ['USD', 'EUR', 'GBP'], true));
        $configDataProvider->method('getCurrencyRates')
            ->willReturn(CurrencyRates::fromAssoc(['USD' => 1.0, 'EUR' => 0.9, 'GBP' => 0.8], 'USD'));

        /** @var EntityConverter<Entity>&\PHPUnit\Framework\MockObject\MockObject $converter */
        $converter = $this->createMock(EntityConverter::class);
        $converter->expects($this->once())
            ->method('convert')
            ->with(
                $entity,
                'EUR',
                $this->callback(static fn (CurrencyRates $r): bool =>
                    $r->getRate('EUR') === 0.85 &&
                    $r->getRate('GBP') === 0.8 &&
                    $r->getRate('USD') === 1.0)
            );

        $converterFactory = $this->createMock(EntityConverterFactory::class);
        $converterFactory->method('create')->with('Opportunity')->willReturn($converter);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $log = $this->createMock(Log::class);

        $action = new MassConvertCurrency(
            $queryBuilder,
            $acl,
            $entityManager,
            $metadata,
            $configDataProvider,
            $converterFactory,
            $user,
            $log
        );

        $result = $action->process(
            Params::createWithIds('Opportunity', ['opp-1']),
            Data::fromRaw((object) [
                'targetCurrency' => 'EUR',
                'rates' => (object) ['EUR' => 0.85, 'GBP' => 0.8, 'USD' => 5.0],
            ])
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['opp-1'], $result->getIds());
    }

    // -------------------------------------------------------------------------
    // 7. Regression tests for audit fixes #29-#30 (Defects 2, 3, 4)
    // -------------------------------------------------------------------------

    private function createMassFollow(
        QueryBuilder $queryBuilder,
        Acl $acl,
        StreamService $streamService,
        CoreEntityManager $entityManager,
        User $user,
        UserAclManagerProvider $userAclManagerProvider,
        ?PortalAclManagerContainer $portalAclManagerContainer = null
    ): MassFollow {
        return new MassFollow(
            $queryBuilder,
            $acl,
            $streamService,
            $entityManager,
            $user,
            $userAclManagerProvider,
            $portalAclManagerContainer ?? $this->createMock(PortalAclManagerContainer::class)
        );
    }

    public function testMassFollowDeniesPortalUserWithOnlyDeactivatedPortals(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('acc-1');

        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn('admin-1');
        $admin->method('isEffectiveAdmin')->willReturn(true);
        $admin->method('isSuperAdmin')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('portal-deactivated-user');
        $portalUser->method('isActive')->willReturn(true);
        $portalUser->method('isSystem')->willReturn(false);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $adminAcl = $this->createMock(Acl::class);
        $adminAcl->method('tryCheck')->willReturn(true);

        // Simulate real UserAclManagerProvider returning deactivated portal's allowing ACL manager (the vulnerability).
        $deactivatedPortalAcl = $this->createMock(PortalAclManager::class);
        $deactivatedPortalAcl->method('checkScope')->willReturn(true);
        $deactivatedPortalAcl->method('checkEntityStream')->willReturn(true);
        $deactivatedPortalAcl->method('checkEntityRead')->willReturn(true);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->method('get')->with($portalUser)->willReturn($deactivatedPortalAcl);

        // Case A: SQL where(['isActive' => true]) returns empty collection (all portals are deactivated).
        /** @var RDBRelationSelectBuilder<Entity, EntityCollection<Entity>>&\PHPUnit\Framework\MockObject\MockObject $activePortalsBuilder */
        $activePortalsBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $activePortalsBuilder->method('find')->willReturn(new EntityCollection([]));

        /** @var RDBRelation<Entity>&\PHPUnit\Framework\MockObject\MockObject $portalsRelation */
        $portalsRelation = $this->createMock(RDBRelation::class);
        $portalsRelation->method('where')
            ->with(['isActive' => true])
            ->willReturn($activePortalsBuilder);

        /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('portal-deactivated-user')->willReturn($portalUser);
        $userRepo->method('getRelation')->with($portalUser, User::LINK_PORTALS)->willReturn($portalsRelation);

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->createCollectionQueryMocks($entityManager, 'Account', [$entity]);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $streamService = $this->createMock(StreamService::class);
        $streamService->expects($this->never())->method('followEntity');

        $portalAclManagerContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalAclManagerContainer->expects($this->never())->method('get');

        $action = $this->createMassFollow(
            $queryBuilder,
            $adminAcl,
            $streamService,
            $entityManager,
            $admin,
            $userAclManagerProvider,
            $portalAclManagerContainer
        );

        try {
            $action->process(
                Params::createWithIds('Account', ['acc-1']),
                Data::fromRaw((object) ['userId' => 'portal-deactivated-user'])
            );
            $this->fail('Expected Forbidden for portal user with only deactivated portals.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Case B (defense-in-depth): even if find() returned an inactive Portal object, PHP check skips it.
        $inactivePortal = $this->createMock(Portal::class);
        $inactivePortal->method('hasId')->willReturn(true);
        $inactivePortal->method('getId')->willReturn('portal-inactive');
        $inactivePortal->method('isActive')->willReturn(false);

        /** @var RDBRelationSelectBuilder<Entity, EntityCollection<Entity>>&\PHPUnit\Framework\MockObject\MockObject $inactivePortalsBuilder */
        $inactivePortalsBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $inactivePortalsBuilder->method('find')->willReturn(new EntityCollection([$inactivePortal]));

        /** @var RDBRelation<Entity>&\PHPUnit\Framework\MockObject\MockObject $portalsRelationB */
        $portalsRelationB = $this->createMock(RDBRelation::class);
        $portalsRelationB->method('where')->with(['isActive' => true])->willReturn($inactivePortalsBuilder);

        /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $userRepoB */
        $userRepoB = $this->createMock(RDBRepository::class);
        $userRepoB->method('getById')->with('portal-deactivated-user')->willReturn($portalUser);
        $userRepoB->method('getRelation')->with($portalUser, User::LINK_PORTALS)->willReturn($portalsRelationB);

        $entityManagerB = $this->createMock(CoreEntityManager::class);
        $entityManagerB->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepoB);
        $this->createCollectionQueryMocks($entityManagerB, 'Account', [$entity]);

        $streamServiceB = $this->createMock(StreamService::class);
        $streamServiceB->expects($this->never())->method('followEntity');

        $portalAclManagerContainerB = $this->createMock(PortalAclManagerContainer::class);
        $portalAclManagerContainerB->expects($this->never())->method('get');

        $actionB = $this->createMassFollow(
            $queryBuilder,
            $adminAcl,
            $streamServiceB,
            $entityManagerB,
            $admin,
            $userAclManagerProvider,
            $portalAclManagerContainerB
        );

        try {
            $actionB->process(
                Params::createWithIds('Account', ['acc-1']),
                Data::fromRaw((object) ['userId' => 'portal-deactivated-user'])
            );
            $this->fail('Expected Forbidden when only inactive portal objects are returned.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }
    }

    public function testMassFollowAllowsMultiPortalUserWhenSecondActivePortalGrantsAccess(): void
    {
        $entityAllowedByPortal2 = $this->createMock(Entity::class);
        $entityAllowedByPortal2->method('getId')->willReturn('acc-portal2');

        $entityDeniedByBoth = $this->createMock(Entity::class);
        $entityDeniedByBoth->method('getId')->willReturn('acc-denied');

        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn('admin-1');
        $admin->method('isEffectiveAdmin')->willReturn(true);
        $admin->method('isSuperAdmin')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('portal-multi');
        $portalUser->method('isActive')->willReturn(true);
        $portalUser->method('isSystem')->willReturn(false);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $portal1 = $this->createMock(Portal::class);
        $portal1->method('hasId')->willReturn(true);
        $portal1->method('getId')->willReturn('portal-1');
        $portal1->method('isActive')->willReturn(true);

        $portal2 = $this->createMock(Portal::class);
        $portal2->method('hasId')->willReturn(true);
        $portal2->method('getId')->willReturn('portal-2');
        $portal2->method('isActive')->willReturn(true);

        // Portal 1 denies Account (simulates first portal returned by UserAclManagerProvider::findOne()).
        $portal1Acl = $this->createMock(PortalAclManager::class);
        $portal1Acl->method('checkScope')->willReturn(false);
        $portal1Acl->method('checkEntityStream')->willReturn(false);
        $portal1Acl->method('checkEntityRead')->willReturn(false);

        // Portal 2 allows Account scope and allows $entityAllowedByPortal2 (denies $entityDeniedByBoth).
        $portal2Acl = $this->createMock(PortalAclManager::class);
        $portal2Acl->method('checkScope')
            ->willReturnCallback(static fn (User $u, string $scope, ?string $action): bool =>
                $scope === 'Account' && in_array($action, [Table::ACTION_STREAM, Table::ACTION_READ], true));
        $portal2Acl->method('checkEntityStream')
            ->willReturnCallback(static fn (User $u, Entity $e): bool => $e === $entityAllowedByPortal2);
        $portal2Acl->method('checkEntityRead')
            ->willReturnCallback(static fn (User $u, Entity $e): bool => $e === $entityAllowedByPortal2);

        // UserAclManagerProvider returns portal 1 (legacy single-portal findOne() bug).
        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->method('get')->with($portalUser)->willReturn($portal1Acl);

        $portalAclManagerContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalAclManagerContainer->method('get')
            ->willReturnCallback(static fn (Portal $p): PortalAclManager => match ($p) {
                $portal1 => $portal1Acl,
                $portal2 => $portal2Acl,
                default => throw new RuntimeException('Unexpected portal.'),
            });

        /** @var RDBRelationSelectBuilder<Entity, EntityCollection<Entity>>&\PHPUnit\Framework\MockObject\MockObject $activePortalsBuilder */
        $activePortalsBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $activePortalsBuilder->method('find')->willReturn(new EntityCollection([$portal1, $portal2]));

        /** @var RDBRelation<Entity>&\PHPUnit\Framework\MockObject\MockObject $portalsRelation */
        $portalsRelation = $this->createMock(RDBRelation::class);
        $portalsRelation->method('where')
            ->with(['isActive' => true])
            ->willReturn($activePortalsBuilder);

        /** @var RDBRepository<User>&\PHPUnit\Framework\MockObject\MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('portal-multi')->willReturn($portalUser);
        $userRepo->method('getRelation')->with($portalUser, User::LINK_PORTALS)->willReturn($portalsRelation);

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->createCollectionQueryMocks(
            $entityManager,
            'Account',
            [$entityAllowedByPortal2, $entityDeniedByBoth]
        );

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $adminAcl = $this->createMock(Acl::class);
        $adminAcl->method('tryCheck')->willReturn(true);

        $streamService = $this->createMock(StreamService::class);
        $streamService->expects($this->once())
            ->method('followEntity')
            ->with($entityAllowedByPortal2, 'portal-multi', true)
            ->willReturn(true);

        $action = $this->createMassFollow(
            $queryBuilder,
            $adminAcl,
            $streamService,
            $entityManager,
            $admin,
            $userAclManagerProvider,
            $portalAclManagerContainer
        );

        $result = $action->process(
            Params::createWithIds('Account', ['acc-portal2', 'acc-denied']),
            Data::fromRaw((object) ['userId' => 'portal-multi'])
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['acc-portal2'], $result->getIds());
    }

    public function testMassConvertCurrencyAllowsLowUnitCurrenciesAndConvertsViaRealConverter(): void
    {
        $entity = $this->createMock(CoreEntity::class);
        $entity->method('getId')->willReturn('opp-vnd');

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Opportunity']));

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::MASS_UPDATE)->willReturn(Table::LEVEL_YES);
        $acl->method('checkEntity')->willReturn(true);

        $entityManager = $this->createMock(CoreEntityManager::class);
        $this->createCollectionQueryMocks($entityManager, 'Opportunity', [$entity]);
        $entityManager->expects($this->once())->method('saveEntity')->with($entity, $this->anything());

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $configDataProvider = $this->createMock(CurrencyConfigDataProvider::class);
        $configDataProvider->method('getBaseCurrency')->willReturn('USD');
        $configDataProvider->method('hasCurrency')
            ->willReturnCallback(static fn (string $code): bool => in_array($code, ['USD', 'VND', 'IDR', 'MIN', 'MAX'], true));
        $configDataProvider->method('getCurrencyRates')
            ->willReturn(CurrencyRates::fromAssoc([
                'USD' => 1.0,
                'VND' => 0.000039,
                'IDR' => 0.000062,
                'MIN' => 1e-12,
                'MAX' => 1e12,
            ], 'USD'));

        $realConverter = new CurrencyConverter($configDataProvider);
        $convertedValues = [];

        /** @var EntityConverter<Entity>&\PHPUnit\Framework\MockObject\MockObject $entityConverter */
        $entityConverter = $this->createMock(EntityConverter::class);
        $entityConverter->expects($this->once())
            ->method('convert')
            ->willReturnCallback(static function (Entity $e, string $targetCurrency, CurrencyRates $rates) use ($realConverter, &$convertedValues): void {
                // Run real Currency\Converter::convertWithRates() across low-unit & boundary scientific-notation rates!
                $convertedValues['usdToVnd'] = $realConverter->convertWithRates(
                    CurrencyField::create('100', 'USD'),
                    $targetCurrency,
                    $rates
                );
                $convertedValues['vndToUsd'] = $realConverter->convertWithRates(
                    CurrencyField::create('3900000', 'VND'),
                    'USD',
                    $rates
                );
                $convertedValues['usdToIdr'] = $realConverter->convertWithRates(
                    CurrencyField::create('100', 'USD'),
                    'IDR',
                    $rates
                );
                $convertedValues['usdToMin'] = $realConverter->convertWithRates(
                    CurrencyField::create('1', 'USD'),
                    'MIN',
                    $rates
                );
                $convertedValues['usdToMax'] = $realConverter->convertWithRates(
                    CurrencyField::create('1000000000000', 'USD'),
                    'MAX',
                    $rates
                );
            });

        $converterFactory = $this->createMock(EntityConverterFactory::class);
        $converterFactory->method('create')->with('Opportunity')->willReturn($entityConverter);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $log = $this->createMock(Log::class);

        $action = new MassConvertCurrency(
            $queryBuilder,
            $acl,
            $entityManager,
            $metadata,
            $configDataProvider,
            $converterFactory,
            $user,
            $log
        );

        $result = $action->process(
            Params::createWithIds('Opportunity', ['opp-vnd']),
            Data::fromRaw((object) [
                'targetCurrency' => 'VND',
                'rates' => (object) [
                    'VND' => 0.000039,
                    'IDR' => 0.000062,
                    'MIN' => 1e-12,
                    'MAX' => 1e12,
                ],
            ])
        );

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['opp-vnd'], $result->getIds());
        $this->assertSame('VND', $convertedValues['usdToVnd']->getCode());
        $this->assertEqualsWithDelta(2564102.564102564, $convertedValues['usdToVnd']->getAmount(), 0.0001);
        $this->assertSame('USD', $convertedValues['vndToUsd']->getCode());
        $this->assertEqualsWithDelta(152.1, $convertedValues['vndToUsd']->getAmount(), 0.0001);
        $this->assertSame('IDR', $convertedValues['usdToIdr']->getCode());
        $this->assertEqualsWithDelta(1612903.2258064516, $convertedValues['usdToIdr']->getAmount(), 0.0001);
        $this->assertEqualsWithDelta(1e12, $convertedValues['usdToMin']->getAmount(), 0.0001);
        $this->assertEqualsWithDelta(1.0, $convertedValues['usdToMax']->getAmount(), 0.0001);
    }

    public function testCalculatorUtilFloatToDecimalStringHandlesScientificNotationAndEdgeCases(): void
    {
        $this->assertSame('0', CalculatorUtil::floatToDecimalString(0.0));
        $this->assertSame('0', CalculatorUtil::floatToDecimalString(-0.0));
        $this->assertSame('1', CalculatorUtil::floatToDecimalString(1.0));
        $this->assertSame('10', CalculatorUtil::floatToDecimalString(10.0));
        $this->assertSame('0.000039', CalculatorUtil::floatToDecimalString(0.000039));
        $this->assertSame('0.000062', CalculatorUtil::floatToDecimalString(0.000062));
        $this->assertSame('0.000000000001', CalculatorUtil::floatToDecimalString(1e-12));
        $this->assertSame('1000000000000', CalculatorUtil::floatToDecimalString(1e12));
        $this->assertSame('-0.000039', CalculatorUtil::floatToDecimalString(-0.000039));
    }

    public function testCurrencyFloatToDecimalStringAndConverterPreservePrecisionAtExtremeSmallRatesAndGuardDivisionByZero(): void
    {
        // 1. CalculatorUtil::floatToDecimalString must preserve full float precision without truncating or underflowing to '0'.
        $this->assertSame('0.00000000000123456789', CalculatorUtil::floatToDecimalString(1.23456789e-12));
        $this->assertSame('-0.00000000000123456789', CalculatorUtil::floatToDecimalString(-1.23456789e-12));
        $this->assertSame('0.000000000000001', CalculatorUtil::floatToDecimalString(1e-15));
        $this->assertSame('-0.000000000000001', CalculatorUtil::floatToDecimalString(-1e-15));
        $this->assertSame('0.07', CalculatorUtil::floatToDecimalString(0.07));
        $this->assertStringNotContainsString('E', CalculatorUtil::floatToDecimalString(1e-15));
        $this->assertStringNotContainsString('e', CalculatorUtil::floatToDecimalString(1e-15));

        // 2. Converter::convertWithRates must preserve exact precision across tiny scientific-notation rates.
        $configDataProvider = $this->createMock(CurrencyConfigDataProvider::class);
        $converter = new CurrencyConverter($configDataProvider);

        $rates = CurrencyRates::fromAssoc([
            'USD' => 1.0,
            'MIN' => 1e-12,
            'FRC' => 1.23456789e-12,
            'TNY' => 1e-15,
        ], 'USD');

        $minSmall = $converter->convertWithRates(CurrencyField::create('0.005', 'MIN'), 'MIN', $rates);
        $this->assertSame('0.00500000000000', $minSmall->getAmountAsString());

        $minDecimal = $converter->convertWithRates(CurrencyField::create('1.2345', 'MIN'), 'MIN', $rates);
        $this->assertSame('1.23450000000000', $minDecimal->getAmountAsString());

        $fracSame = $converter->convertWithRates(CurrencyField::create('1.2345', 'FRC'), 'FRC', $rates);
        $this->assertSame('1.23450000000000', $fracSame->getAmountAsString());

        $tinySame = $converter->convertWithRates(CurrencyField::create('0.005', 'TNY'), 'TNY', $rates);
        $this->assertSame('0.00500000000000', $tinySame->getAmountAsString());

        // 3. Invalid rates (<= 0, NAN, INF) must throw RuntimeException and never leak DivisionByZeroError.
        $invalidRateCases = [
            'zero target rate' => ['USD', 'BAD', ['USD' => 1.0, 'BAD' => 0.0]],
            'negative target rate' => ['USD', 'BAD', ['USD' => 1.0, 'BAD' => -1.0]],
            'NAN target rate' => ['USD', 'BAD', ['USD' => 1.0, 'BAD' => NAN]],
            'INF target rate' => ['USD', 'BAD', ['USD' => 1.0, 'BAD' => INF]],
            'zero source rate' => ['BAD', 'USD', ['USD' => 1.0, 'BAD' => 0.0]],
        ];

        foreach ($invalidRateCases as $label => [$from, $to, $assoc]) {
            $threwRuntime = false;

            try {
                $converter->convertWithRates(
                    CurrencyField::create('10', $from),
                    $to,
                    CurrencyRates::fromAssoc($assoc, 'USD')
                );
            } catch (RuntimeException) {
                $threwRuntime = true;
            }

            $this->assertTrue($threwRuntime, "Expected RuntimeException (not DivisionByZeroError) for: {$label}");
        }
    }

    public function testParamsRejectsNestedLegacyFiltersAndMalformedLeafWhereItems(): void
    {
        /** @var array<string, array<int, array<string, mixed>>> $badWhereCases */
        $badWhereCases = [
            'nested bool inside and' => [
                ['type' => 'and', 'value' => [['type' => 'bool', 'value' => ['onlyMy']]]],
            ],
            'nested primary inside or' => [
                ['type' => 'or', 'value' => [['type' => 'primary', 'value' => 'active']]],
            ],
            'nested textFilter inside not' => [
                ['type' => 'not', 'value' => [['type' => 'textFilter', 'value' => 'acme']]],
            ],
            'nested bool inside subQueryIn' => [
                ['type' => 'subQueryIn', 'value' => [['type' => 'bool', 'value' => ['onlyMy']]]],
            ],
            'equals missing attribute' => [
                ['type' => 'equals', 'value' => 'foo'],
            ],
            'equals empty attribute' => [
                ['type' => 'equals', 'attribute' => '', 'value' => 'foo'],
            ],
            'equals non-string attribute (int)' => [
                ['type' => 'equals', 'attribute' => 123, 'value' => 'foo'],
            ],
            'equals non-string attribute (array)' => [
                ['type' => 'equals', 'attribute' => ['name'], 'value' => 'foo'],
            ],
            'equals non-string field' => [
                ['type' => 'equals', 'field' => 456, 'value' => 'foo'],
            ],
            'on non-string timeZone (int)' => [
                ['type' => 'on', 'attribute' => 'createdAt', 'value' => '2026-01-01', 'dateTime' => true, 'timeZone' => 123],
            ],
            'on non-string timeZone without dateTime' => [
                ['type' => 'equals', 'attribute' => 'name', 'value' => 'foo', 'timeZone' => ['UTC']],
            ],
            'on non-bool dateTime' => [
                ['type' => 'on', 'attribute' => 'createdAt', 'value' => '2026-01-01', 'dateTime' => 'true'],
            ],
            'unknown extra key evil' => [
                ['type' => 'equals', 'attribute' => 'name', 'value' => 'foo', 'evil' => 'payload'],
            ],
            'nested equals missing attribute inside and' => [
                ['type' => 'and', 'value' => [['type' => 'equals', 'value' => 'foo']]],
            ],
            'nested unknown key inside or' => [
                ['type' => 'or', 'value' => [['type' => 'equals', 'attribute' => 'name', 'value' => 'foo', 'evil' => 1]]],
            ],
        ];

        foreach ($badWhereCases as $label => $where) {
            $threw = false;

            try {
                Params::fromRaw(['where' => $where], 'Account');
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected RuntimeException for Params::fromRaw case: {$label}");
        }

        // Valid complex nested & legacy/UI where items must still pass cleanly.
        $validWhere = [
            ['type' => 'primary', 'value' => 'active'],
            ['type' => 'textFilter', 'value' => 'acme'],
            ['type' => 'bool', 'value' => ['onlyMy', 'followed']],
            ['type' => 'equals', 'attribute' => 'name', 'value' => 'Acme'],
            ['type' => 'equals', 'field' => 'type', 'value' => 'Customer'],
            ['type' => 'in', 'attribute' => 'industry', 'value' => ['Tech', 'Finance']],
            ['type' => 'on', 'attribute' => 'createdAt', 'value' => '2026-01-01', 'dateTime' => true, 'timeZone' => 'UTC'],
            ['type' => 'linkedWith', 'attribute' => 'teams', 'value' => ['team-1']],
            ['type' => 'isTrue', 'attribute' => 'isActive'],
            [
                'type' => 'and',
                'value' => [
                    [
                        'type' => 'or',
                        'value' => [
                            ['type' => 'equals', 'attribute' => 'name', 'value' => 'A'],
                            ['type' => 'not', 'value' => [['type' => 'equals', 'attribute' => 'name', 'value' => 'B']]],
                        ],
                    ],
                    [
                        'type' => 'subQueryIn',
                        'value' => [
                            ['type' => 'equals', 'attribute' => 'assignedUserId', 'value' => 'u1'],
                        ],
                    ],
                    [
                        'type' => 'subQueryNotIn',
                        'value' => [
                            ['type' => 'equals', 'attribute' => 'assignedUserId', 'value' => 'u2'],
                        ],
                    ],
                ],
            ],
        ];

        $validParams = Params::fromRaw(['where' => $validWhere], 'Account');
        $this->assertSame('active', $validParams->getSearchParams()->getPrimaryFilter());
        $this->assertSame('acme', $validParams->getSearchParams()->getTextFilter());
        $this->assertSame(['onlyMy', 'followed'], $validParams->getSearchParams()->getBoolFilterList());
        $this->assertNotNull($validParams->getSearchParams()->getWhere());
    }

    public function testParamsAndPostProcessRejectEmptyBoolInvalidNestedAndOverlyDeepWhere(): void
    {
        $buildDeepAnd = static function (int $depth): array {
            $node = ['type' => 'equals', 'attribute' => 'name', 'value' => 'leaf'];

            for ($i = 0; $i < $depth; $i++) {
                $node = ['type' => 'and', 'value' => [$node]];
            }

            return [$node];
        };

        // 1. Params::fromRaw rejects empty bool, non-array nested items in and/or/not, and >20 nesting depth.
        $badWhereCases = [
            'empty bool value' => [['type' => 'bool', 'value' => []]],
            'and with scalar nested item' => [['type' => 'and', 'value' => ['scalar']]],
            'or with scalar nested item' => [['type' => 'or', 'value' => ['scalar']]],
            'and with non-array value' => [['type' => 'and', 'value' => 'not-a-list']],
            'and with associative value' => [['type' => 'and', 'value' => ['a' => ['type' => 'equals', 'attribute' => 'name', 'value' => 'x']]]],
            'and with empty bool nested item' => [['type' => 'and', 'value' => [['type' => 'bool', 'value' => []]]]],
            'not with scalar nested item' => [['type' => 'not', 'value' => ['scalar']]],
            'deeply nested and (21 levels)' => $buildDeepAnd(21),
            'deeply nested and (25 levels)' => $buildDeepAnd(25),
        ];

        foreach ($badWhereCases as $label => $where) {
            $threw = false;

            try {
                Params::fromRaw(['where' => $where], 'Account');
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected RuntimeException for Params::fromRaw where case: {$label}");

            // PostProcess must translate every one of these into 400 BadRequest (never 500!).
            $service = $this->createMock(Service::class);
            $service->expects($this->never())->method('process');

            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn((object) [
                'entityType' => 'Account',
                'action' => 'update',
                'params' => (object) ['where' => $where],
            ]);

            $postProcess = new PostProcess($service);

            try {
                $postProcess->process($request);
                $this->fail("Expected BadRequest for PostProcess where case: {$label}");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }

        // 2. Valid nested where up to depth 20 is still accepted cleanly.
        $validNested = Params::fromRaw(['where' => $buildDeepAnd(20)], 'Account');
        $this->assertNotNull($validNested->getSearchParams()->getWhere());
    }
}
