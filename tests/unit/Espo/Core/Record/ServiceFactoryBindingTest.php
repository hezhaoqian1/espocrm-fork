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

namespace tests\unit\Espo\Core\Record;

use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Container\Container;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\ServiceFactory as CoreServiceFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\ClassFinder;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ServiceFactoryBindingTest extends TestCase
{
    public function testCreateForUserBindsUserAclAndPreferencesDuringConstruction(): void
    {
        $systemUser = $this->createMock(User::class);
        $systemUser->method('hasId')->willReturn(true);
        $systemUser->method('getId')->willReturn('system');

        $systemAcl = $this->createMock(Acl::class);
        $systemPrefs = $this->createMock(Preferences::class);

        $targetUser = $this->createMock(User::class);
        $targetUser->method('hasId')->willReturn(true);
        $targetUser->method('getId')->willReturn('user-42');

        $targetAcl = $this->createMock(Acl::class);
        $targetPrefs = $this->createMock(Preferences::class);

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $entityType, string $id): ?Preferences => match ([$entityType, $id]) {
                [Preferences::ENTITY_TYPE, 'user-42'] => $targetPrefs,
                [Preferences::ENTITY_TYPE, 'system'] => $systemPrefs,
                default => null,
            }
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $config = $this->createMock(Config::class);
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', 'ProbeEntity', 'entity'] ? true : null
        );
        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldValidationManager = $this->createMock(FieldValidationManager::class);
        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $assignmentCheckerManager = $this->createMock(AssignmentCheckerManager::class);

        /** @var ?InjectableFactory $injectableFactory */
        $injectableFactory = null;
        /** @var ?CoreServiceFactory $coreServiceFactory */
        $coreServiceFactory = null;

        $container = $this->createMock(Container::class);
        $container->method('get')->willReturnCallback(
            static function (string $name) use (
                $systemUser,
                $systemAcl,
                $systemPrefs,
                $entityManager,
                $selectBuilderFactory,
                $config,
                $metadata,
                $fieldUtil,
                $fieldValidationManager,
                $recordServiceContainer,
                $assignmentCheckerManager,
                &$injectableFactory,
                &$coreServiceFactory,
            ): object {
                return match ($name) {
                    'user' => $systemUser,
                    'acl' => $systemAcl,
                    'preferences' => $systemPrefs,
                    'entityManager' => $entityManager,
                    'selectBuilderFactory' => $selectBuilderFactory,
                    'config' => $config,
                    'metadata' => $metadata,
                    'fieldUtil' => $fieldUtil,
                    'fieldValidationManager' => $fieldValidationManager,
                    'recordServiceContainer' => $recordServiceContainer,
                    'assignmentCheckerManager' => $assignmentCheckerManager,
                    'injectableFactory' => $injectableFactory ?? throw new RuntimeException('Not initialized'),
                    'serviceFactory' => $coreServiceFactory ?? throw new RuntimeException('Not initialized'),
                    default => throw new RuntimeException("Unexpected service '$name'"),
                };
            }
        );

        $baseBinding = BindingContainerBuilder::create()
            ->bindService(User::class, 'user')
            ->bindService(Acl::class, 'acl')
            ->bindService(Preferences::class, 'preferences')
            ->bindService(EntityManager::class, 'entityManager')
            ->bindService(CoreEntityManager::class, 'entityManager')
            ->bindInstance(SelectBuilderFactory::class, $selectBuilderFactory)
            ->build();

        $injectableFactory = new InjectableFactory($container, $baseBinding);

        $classFinder = $this->createMock(ClassFinder::class);
        $classFinder->method('find')->with('Services', 'ProbeEntity')->willReturn(ConstructorCapturedRecordService::class);

        $coreServiceFactory = new CoreServiceFactory($classFinder, $injectableFactory);

        $aclManager = $this->createMock(AclManager::class);
        $portalAclManager = $this->createMock(AclManager::class);
        $portalAclManager->method('createUserAcl')->with($targetUser)->willReturn($targetAcl);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($targetUser)
            ->willReturn($portalAclManager);

        $recordServiceFactory = new RecordServiceFactory(
            $coreServiceFactory,
            $metadata,
            $systemUser,
            $systemAcl,
            $aclManager,
            $userAclManagerProvider,
        );

        /** @var ConstructorCapturedRecordService $service */
        $service = $recordServiceFactory->createForUser('ProbeEntity', $targetUser);

        $this->assertInstanceOf(ConstructorCapturedRecordService::class, $service);
        $this->assertSame($targetUser, $service->ctorUser, 'Constructor must receive bound target User, not system.');
        $this->assertSame($targetAcl, $service->ctorAcl, 'Constructor must receive bound target Acl, not system.');
        $this->assertSame($portalAclManager, $service->ctorAclManager, 'Constructor must receive resolved AclManager.');
        $this->assertSame($targetPrefs, $service->ctorPreferences, 'Constructor must receive bound target Preferences.');
        $this->assertSame($targetUser, $service->ctorHelper->user, 'Nested constructor dependency must receive bound User.');
        $this->assertSame($targetAcl, $service->ctorHelper->acl, 'Nested constructor dependency must receive bound Acl.');
    }
}

/**
 * @internal
 */
class ConstructorCapturedHelper
{
    public function __construct(
        public User $user,
        public Acl $acl,
    ) {}
}

/**
 * @internal
 * @extends RecordService<Entity>
 */
class ConstructorCapturedRecordService extends RecordService
{
    public User $ctorUser;
    public Acl $ctorAcl;
    public AclManager $ctorAclManager;
    public Preferences $ctorPreferences;
    public ConstructorCapturedHelper $ctorHelper;

    public function __construct(
        SelectBuilderFactory $selectBuilderFactory,
        User $user,
        Acl $acl,
        AclManager $aclManager,
        Preferences $preferences,
        ConstructorCapturedHelper $helper,
        string $entityType = 'ProbeEntity',
    ) {
        parent::__construct($selectBuilderFactory, $entityType);

        $this->ctorUser = $user;
        $this->ctorAcl = $acl;
        $this->ctorAclManager = $aclManager;
        $this->ctorPreferences = $preferences;
        $this->ctorHelper = $helper;
    }
}
