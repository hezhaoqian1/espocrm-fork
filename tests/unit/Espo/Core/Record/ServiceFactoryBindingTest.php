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

    public function testLegacyConstructorBackwardsCompatibilityForPublicExtensibleServices(): void
    {
        $entityManager = $this->createMock(CoreEntityManager::class);
        $aclManager = $this->createMock(AclManager::class);
        $portalAclManagerContainer = $this->createMock(\Espo\Core\Portal\AclManagerContainer::class);
        $applicationState = $this->createMock(\Espo\Core\ApplicationState::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);

        // 1. UserAclManagerProvider legacy 4-arg constructor (10.1.4 signature).
        $provider = new UserAclManagerProvider(
            $entityManager,
            $aclManager,
            $portalAclManagerContainer,
            $applicationState,
        );
        $this->assertInstanceOf(UserAclManagerProvider::class, $provider);

        // 2. Record\ServiceFactory legacy 5-arg constructor (10.1.4 signature) + memoization across calls.
        $coreSvcMock = $this->createMock(CoreServiceFactory::class);
        $memoizedProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclForMemo = $this->createMock(Acl::class);
        $aclManagerForMemo = $this->createMock(AclManager::class);
        $aclManagerForMemo->method('createUserAcl')->willReturn($userAclForMemo);
        $memoizedProvider->method('get')->willReturn($aclManagerForMemo);
        $coreSvcMock->expects($this->once())
            ->method('createInstance')
            ->with(UserAclManagerProvider::class)
            ->willReturn($memoizedProvider);
        $dummyRecordSvc = $this->createMock(RecordService::class);
        $coreSvcMock->method('checkExists')->willReturn(true);
        $coreSvcMock->method('createWith')->willReturn($dummyRecordSvc);

        $memoTargetUser = $this->createMock(User::class);
        $memoTargetUser->method('hasId')->willReturn(true);
        $memoTargetUser->method('getId')->willReturn('u-memo-1');

        $metadataMock = $this->createMock(Metadata::class);
        $metadataMock->method('get')->willReturnCallback(
            static fn (array $path): mixed => match ($path) {
                ['scopes', 'Account', 'entity'] => true,
                default => null,
            }
        );

        $recordFactory = new RecordServiceFactory(
            $coreSvcMock,
            $metadataMock,
            $this->createMock(User::class),
            $this->createMock(Acl::class),
            $aclManager,
        );
        $this->assertInstanceOf(RecordServiceFactory::class, $recordFactory);
        $recordFactory->createForUser('Account', $memoTargetUser);
        $recordFactory->createForUser('Account', $memoTargetUser);

        // 3. Export\Factory legacy 2-arg constructor (10.1.4 signature) resolves Preferences & SystemConfig lazily.
        $exportUser = $this->createMock(User::class);
        $exportUser->method('hasId')->willReturn(true);
        $exportUser->method('getId')->willReturn('u-export-legacy');
        $exportUser->method('isPortal')->willReturn(false);

        $exportPrefs = $this->createMock(Preferences::class);
        $exportPrefs->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                'timeZone' => 'Asia/Tokyo',
                'dateFormat' => 'YYYY-MM-DD',
                'timeFormat' => 'HH:mm',
                'language' => 'en_US',
                default => null,
            }
        );
        $emProxyMock = $this->createMock(\Espo\Core\ORM\EntityManagerProxy::class);
        $emProxyMock->expects($this->once())
            ->method('getEntityById')
            ->with(Preferences::ENTITY_TYPE, 'u-export-legacy')
            ->willReturn($exportPrefs);
        $sysConfigMock = $this->createMock(\Espo\Core\Utils\Config\SystemConfig::class);
        $appConfigMock = $this->createMock(\Espo\Core\Utils\Config\ApplicationConfig::class);
        $langMock = $this->createMock(\Espo\Core\Utils\Language::class);
        $langFactoryMock = $this->createMock(\Espo\Core\Utils\Language\LanguageFactory::class);
        $langFactoryMock->method('create')->with('en_US')->willReturn($langMock);
        $dtMock = $this->createMock(\Espo\Core\Utils\DateTime::class);
        $aclForExport = $this->createMock(Acl::class);
        $aclManager->method('createUserAcl')->with($exportUser)->willReturn($aclForExport);
        $exportMock = $this->createMock(\Espo\Tools\Export\Export::class);

        $capturedExportBinding = null;
        $exportInjectable = $this->createMock(InjectableFactory::class);
        $exportInjectable->method('create')->willReturnCallback(
            static fn (string $className): object => match ($className) {
                \Espo\Core\ORM\EntityManagerProxy::class => $emProxyMock,
                \Espo\Core\Utils\Config\SystemConfig::class => $sysConfigMock,
                UserAclManagerProvider::class => $provider,
                \Espo\Core\Utils\Config\ApplicationConfig::class => $appConfigMock,
                \Espo\Core\Utils\Language\LanguageFactory::class => $langFactoryMock,
                default => throw new RuntimeException("Unexpected create($className)"),
            }
        );
        $capturedDateTimeWith = null;
        $exportInjectable->method('createWith')->willReturnCallback(
            function (string $className, array $with) use ($dtMock, &$capturedDateTimeWith): object {
                if ($className === \Espo\Core\Utils\DateTime::class) {
                    $capturedDateTimeWith = $with;

                    return $dtMock;
                }
                if ($className === \Espo\Tools\Export\Format\CellValuePreparatorFactory::class) {
                    return $this->createMock(\Espo\Tools\Export\Format\CellValuePreparatorFactory::class);
                }
                if ($className === \Espo\Tools\Export\ProcessorFactory::class) {
                    return $this->createMock(\Espo\Tools\Export\ProcessorFactory::class);
                }

                throw new RuntimeException("Unexpected createWith($className)");
            }
        );
        $exportInjectable->method('createWithBinding')->willReturnCallback(
            static function (string $className, \Espo\Core\Binding\BindingContainer $binding) use ($exportMock, &$capturedExportBinding): object {
                $capturedExportBinding = $binding;

                return $exportMock;
            }
        );

        $exportFactory = new \Espo\Tools\Export\Factory(
            $exportInjectable,
            $aclManager,
        );
        $this->assertInstanceOf(\Espo\Tools\Export\Factory::class, $exportFactory);
        $this->assertSame($exportMock, $exportFactory->createForUser($exportUser));
        $this->assertNotNull($capturedExportBinding);
        $this->assertSame(
            $exportPrefs,
            $capturedExportBinding->getByInterface(Preferences::class)->getValue(),
            'Legacy 2-arg Export\Factory::createForUser() must resolve and bind user Preferences via EntityManagerProxy.'
        );
        $this->assertSame('Asia/Tokyo', $capturedDateTimeWith['timeZone'] ?? null);

        // 4. EmailNotification\Processor legacy 11-arg constructor (10.1.4 signature).
        $injectableFactory->method('create')->willReturnCallback(
            fn (string $className): object => match ($className) {
                UserAclManagerProvider::class => $provider,
                \Espo\Core\Utils\Language\LanguageFactory::class => $this->createMock(\Espo\Core\Utils\Language\LanguageFactory::class),
                default => throw new RuntimeException("Unexpected create($className)"),
            }
        );
        $processor = new \Espo\Tools\EmailNotification\Processor(
            $entityManager,
            $this->createMock(\Espo\Core\Htmlizer\HtmlizerFactory::class),
            $this->createMock(\Espo\Core\Mail\EmailSender::class),
            $this->createMock(\Espo\Core\Utils\Config::class),
            $injectableFactory,
            $this->createMock(\Espo\Core\Utils\TemplateFileManager::class),
            $this->createMock(Metadata::class),
            $this->createMock(\Espo\Core\Utils\Language::class),
            $this->createMock(\Espo\Core\Utils\Log::class),
            $this->createMock(\Espo\Tools\Stream\NoteAccessControl::class),
            $this->createMock(\Espo\Core\Utils\Config\ApplicationConfig::class),
        );
        $this->assertInstanceOf(\Espo\Tools\EmailNotification\Processor::class, $processor);

        // 5. Campaign\MailMergeService legacy 4-arg constructor (10.1.4 signature).
        $mailMerge = new \Espo\Modules\Crm\Tools\Campaign\MailMergeService(
            $entityManager,
            $this->createMock(Acl::class),
            $this->createMock(\Espo\Core\Utils\Language::class),
            $this->createMock(\Espo\Modules\Crm\Tools\Campaign\MailMergeGenerator::class),
        );
        $this->assertInstanceOf(\Espo\Modules\Crm\Tools\Campaign\MailMergeService::class, $mailMerge);

        // 6. FINDING-07: Restore 10.1.4 constructor BC on all 8 public classes from a3ff83aa40.
        $massEmailQueueCreator = new \Espo\Modules\Crm\Tools\MassEmail\QueueCreator(
            $entityManager,
            $this->createMock(Metadata::class),
            $this->createMock(\Espo\Core\Utils\Log::class),
        );
        $this->assertInstanceOf(\Espo\Modules\Crm\Tools\MassEmail\QueueCreator::class, $massEmailQueueCreator);

        $massEmailSendingProcessor = new \Espo\Modules\Crm\Tools\MassEmail\SendingProcessor(
            $this->createMock(Config::class),
            $entityManager,
            $this->createMock(\Espo\Core\Utils\Language::class),
            $this->createMock(\Espo\Core\Mail\EmailSender::class),
            $this->createMock(\Espo\Core\Utils\Log::class),
            $this->createMock(\Espo\Core\Mail\Account\GroupAccount\AccountFactory::class),
            $this->createMock(\Espo\Modules\Crm\Tools\Campaign\LogService::class),
            $this->createMock(\Espo\Modules\Crm\Tools\MassEmail\MessageHeadersPreparator::class),
            $this->createMock(\Espo\Tools\EmailTemplate\Processor::class),
            $this->createMock(\Espo\Core\Mail\ConfigDataProvider::class),
            $this->createMock(\Espo\Core\Utils\Config\ApplicationConfig::class),
        );
        $this->assertInstanceOf(\Espo\Modules\Crm\Tools\MassEmail\SendingProcessor::class, $massEmailSendingProcessor);

        $massEmailService = new \Espo\Modules\Crm\Tools\MassEmail\Service(
            $entityManager,
            $this->createMock(Acl::class),
            $massEmailQueueCreator,
            $massEmailSendingProcessor,
        );
        $this->assertInstanceOf(\Espo\Modules\Crm\Tools\MassEmail\Service::class, $massEmailService);

        $emailTemplateProcessor = new \Espo\Tools\EmailTemplate\Processor(
            $this->createMock(\Espo\Tools\EmailTemplate\Formatter::class),
            $entityManager,
            $aclManager,
            $this->createMock(ServiceContainer::class),
            $this->createMock(Config::class),
            $this->createMock(\Espo\Core\FileStorage\Manager::class),
            $this->createMock(User::class),
            $this->createMock(\Espo\Core\Htmlizer\HtmlizerFactory::class),
            $this->createMock(\Espo\Tools\EmailTemplate\PlaceholdersProvider::class),
            $this->createMock(\Espo\Tools\EmailTemplate\EntityMapProvider::class),
        );
        $this->assertInstanceOf(\Espo\Tools\EmailTemplate\Processor::class, $emailTemplateProcessor);

        $notificationService = new \Espo\Tools\Notification\Service(
            $entityManager,
            $aclManager,
            $this->createMock(\Espo\Core\WebSocket\Submission::class),
            $this->createMock(\Espo\Core\Utils\Id\RecordIdGenerator::class),
        );
        $this->assertInstanceOf(\Espo\Tools\Notification\Service::class, $notificationService);

        $autoFollow = new \Espo\Tools\Stream\Jobs\AutoFollow(
            $this->createMock(\Espo\Tools\Stream\Service::class),
            $notificationService,
            $aclManager,
            $entityManager,
        );
        $this->assertInstanceOf(\Espo\Tools\Stream\Jobs\AutoFollow::class, $autoFollow);

        $controlFollowers = new \Espo\Tools\Stream\Jobs\ControlFollowers(
            $this->createMock(\Espo\Tools\Stream\Service::class),
            $aclManager,
            $entityManager,
        );
        $this->assertInstanceOf(\Espo\Tools\Stream\Jobs\ControlFollowers::class, $controlFollowers);

        $runIdle = new \Espo\Tools\Import\Jobs\RunIdle(
            $this->createMock(\Espo\Tools\Import\ImportFactory::class),
            $entityManager,
        );
        $this->assertInstanceOf(\Espo\Tools\Import\Jobs\RunIdle::class, $runIdle);
    }

    public function testMailMergeServiceBindsUserToSelectBuilderUnderCreateWithBinding(): void
    {
        $ambientUser = $this->createMock(User::class);
        $ambientUser->method('getId')->willReturn('ambient-user');
        $boundUser = $this->createMock(User::class);
        $boundUser->method('getId')->willReturn('bound-user');

        $boundAcl = $this->createMock(Acl::class);
        $boundAcl->method('check')->willReturn(true);
        $boundAcl->method('checkEntityRead')->willReturn(true);

        $forUserCaptured = null;
        $selectBuilder = $this->createMock(\Espo\Core\Select\SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('forUser')->willReturnCallback(
            function (User $u) use (&$forUserCaptured, $selectBuilder) {
                $forUserCaptured = $u;

                return $selectBuilder;
            }
        );
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn(
            \Espo\ORM\Query\SelectBuilder::create()->from('Contact')->build()
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $campaign = $this->createMock(\Espo\Modules\Crm\Entities\Campaign::class);
        $campaign->method('getRelationParam')->willReturn('Contact');
        $campaign->method('getType')->willReturn(\Espo\Modules\Crm\Entities\Campaign::TYPE_MAIL);
        $campaign->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === 'contactsTemplateId' ? 'tpl-1' : null
        );
        $campaign->method('getLinkMultipleIdList')->willReturn(['tl-1']);

        $template = $this->createMock(\Espo\Entities\Template::class);
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn('Contact');

        $relBuilder = $this->createMock(\Espo\ORM\Repository\RDBRelationSelectBuilder::class);
        $relBuilder->method('sth')->willReturnSelf();
        $relBuilder->method('find')->willReturn(new \Espo\ORM\EntityCollection([]));

        $emptyRel = $this->createMock(\Espo\ORM\Repository\RDBRelation::class);
        $emptyRel->method('select')->willReturn($relBuilder);
        $emptyRel->method('find')->willReturn(new \Espo\ORM\EntityCollection([]));

        $repo = $this->createMock(\Espo\ORM\Repository\RDBRepository::class);
        $repo->method('getRelation')->willReturn($emptyRel);

        $em = $this->createMock(CoreEntityManager::class);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ($type) {
                \Espo\Modules\Crm\Entities\Campaign::ENTITY_TYPE => $campaign,
                \Espo\Entities\Template::ENTITY_TYPE => $template,
                default => null,
            }
        );
        $em->method('getRDBRepository')->willReturn($repo);

        $defaultLanguage = $this->createMock(\Espo\Core\Utils\Language::class);
        $generator = $this->createMock(\Espo\Modules\Crm\Tools\Campaign\MailMergeGenerator::class);

        $container = $this->createMock(Container::class);
        $rootFactory = null;
        $container->method('get')->willReturnCallback(
            static function (string $name) use (
                $ambientUser,
                $em,
                $defaultLanguage,
                $generator,
                &$rootFactory,
            ): object {
                return match ($name) {
                    'user' => $ambientUser,
                    'entityManager' => $em,
                    'defaultLanguage' => $defaultLanguage,
                    'injectableFactory' => $rootFactory ?? throw new RuntimeException('Not initialized'),
                    default => throw new RuntimeException("Unexpected service '$name'"),
                };
            }
        );

        $baseBinding = BindingContainerBuilder::create()
            ->bindService(User::class, 'user')
            ->bindService(EntityManager::class, 'entityManager')
            ->bindService(CoreEntityManager::class, 'entityManager')
            ->bindService(\Espo\Core\Utils\Language::class, 'defaultLanguage')
            ->bindInstance(\Espo\Modules\Crm\Tools\Campaign\MailMergeGenerator::class, $generator)
            ->bindInstance(SelectBuilderFactory::class, $selectBuilderFactory)
            ->build();

        // Simulate real container where SelectBuilderFactory is NOT bound in baseBinding (resolved via rootFactory->create)
        $rootFactoryMock = $this->createMock(InjectableFactory::class);
        $rootFactoryMock->method('create')
            ->with(SelectBuilderFactory::class)
            ->willReturn($selectBuilderFactory);
        $rootFactory = $rootFactoryMock;

        $baseBindingNoSbf = BindingContainerBuilder::create()
            ->bindService(User::class, 'user')
            ->bindService(EntityManager::class, 'entityManager')
            ->bindService(CoreEntityManager::class, 'entityManager')
            ->bindService(\Espo\Core\Utils\Language::class, 'defaultLanguage')
            ->bindInstance(\Espo\Modules\Crm\Tools\Campaign\MailMergeGenerator::class, $generator)
            ->build();

        $injectableFactory = new InjectableFactory($container, $baseBindingNoSbf);

        $userBinding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $boundUser)
            ->bindInstance(Acl::class, $boundAcl)
            ->build();

        $mailMergeService = $injectableFactory->createWithBinding(
            \Espo\Modules\Crm\Tools\Campaign\MailMergeService::class,
            $userBinding
        );

        try {
            $mailMergeService->generate('camp-1', 'contacts', true);
        } catch (\Espo\Core\Exceptions\Error) {
            // Expected "No targets available for mail merge." after building targetSelectQuery.
        }

        $this->assertSame(
            $boundUser,
            $forUserCaptured,
            'FINDING-03: MailMergeService created via createWithBinding(User) must call SelectBuilder::forUser($boundUser).'
        );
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
