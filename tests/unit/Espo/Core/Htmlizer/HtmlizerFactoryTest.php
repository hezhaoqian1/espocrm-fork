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
use Espo\Core\Portal\Utils\Language as PortalLanguage;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Config\SystemConfig;
use Espo\Core\Utils\DateTime;
use Espo\Core\Utils\DateTime\DateTimeFactory;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class HtmlizerFactoryTest extends TestCase
{
    /**
     * @return ApplicationConfig&MockObject
     */
    private function createApplicationConfig(
        string $language = 'en_US',
        string $timeZone = 'UTC',
        string $dateFormat = 'MM/DD/YYYY',
        string $timeFormat = 'hh:mm a',
    ): ApplicationConfig {
        $config = $this->createMock(ApplicationConfig::class);
        $config->method('getLanguage')->willReturn($language);
        $config->method('getTimeZone')->willReturn($timeZone);
        $config->method('getDateFormat')->willReturn($dateFormat);
        $config->method('getTimeFormat')->willReturn($timeFormat);

        return $config;
    }

    public function testCreateForUserUsesUserAclManagerProviderAndPortalLocaleForPortalUser(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn('portal-user-1');
        $user->method('isPortal')->willReturn(true);

        $portal = $this->createMock(Portal::class);
        $portal->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                'language' => 'de_DE',
                'timeZone' => 'Europe/Berlin',
                'dateFormat' => 'DD.MM.YYYY',
                'timeFormat' => 'HH:mm',
                default => null,
            }
        );

        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager
            ->expects($this->once())
            ->method('createUserAcl')
            ->with($user)
            ->willReturn($portalAcl);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider
            ->expects($this->once())
            ->method('resolveActivePortal')
            ->with($user)
            ->willReturn($portal);
        $provider
            ->expects($this->once())
            ->method('get')
            ->with($user)
            ->willReturn($portalAclManager);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->expects($this->once())
            ->method('getEntityById')
            ->with(Preferences::ENTITY_TYPE, 'portal-user-1')
            ->willReturn(null);

        $systemConfig = $this->createMock(SystemConfig::class);
        $systemConfig->method('useCache')->willReturn(true);

        $portalLanguage = $this->createMock(PortalLanguage::class);
        $dateTime = $this->createMock(DateTime::class);
        $expectedHtmlizer = $this->createMock(Htmlizer::class);

        $languageFactory = $this->createMock(LanguageFactory::class);
        $languageFactory->expects($this->never())->method('create');

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->once())
            ->method('create')
            ->with(SystemConfig::class)
            ->willReturn($systemConfig);

        $injectableFactory
            ->expects($this->exactly(3))
            ->method('createWith')
            ->willReturnCallback(
                function (string $className, array $with) use (
                    $portalLanguage,
                    $dateTime,
                    $expectedHtmlizer,
                    $portalAcl,
                    $portalAclManager,
                    $user,
                ): object {
                    if ($className === PortalLanguage::class) {
                        $this->assertSame(['language' => 'de_DE', 'useCache' => true], $with);

                        return $portalLanguage;
                    }

                    if ($className === DateTime::class) {
                        $this->assertSame([
                            'dateFormat' => 'DD.MM.YYYY',
                            'timeFormat' => 'HH:mm',
                            'timeZone' => 'Europe/Berlin',
                            'language' => 'de_DE',
                        ], $with);

                        return $dateTime;
                    }

                    if ($className === Htmlizer::class) {
                        $this->assertSame([
                            'language' => $portalLanguage,
                            'dateTime' => $dateTime,
                            'acl' => $portalAcl,
                            'aclManager' => $portalAclManager,
                            'user' => $user,
                        ], $with);

                        return $expectedHtmlizer;
                    }

                    $this->fail("Unexpected class requested: {$className}");
                }
            );

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $this->createMock(DateTimeFactory::class),
            $provider,
            $languageFactory,
            $entityManager,
            $this->createApplicationConfig(),
        );

        $this->assertSame($expectedHtmlizer, $factory->createForUser($user));
    }

    public function testCreateForUserPrefersPreferencesOverPortalAndApplicationDefaults(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn('portal-user-2');
        $user->method('isPortal')->willReturn(true);

        $preferences = $this->createMock(Preferences::class);
        $preferences->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                'language' => 'fr_FR',
                'timeZone' => 'Europe/Paris',
                default => null,
            }
        );

        $portal = $this->createMock(Portal::class);
        $portal->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                'language' => 'de_DE',
                'dateFormat' => 'DD.MM.YYYY',
                default => null,
            }
        );

        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('createUserAcl')->with($user)->willReturn($portalAcl);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('resolveActivePortal')->with($user)->willReturn($portal);
        $provider->method('get')->with($user)->willReturn($portalAclManager);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(Preferences::ENTITY_TYPE, 'portal-user-2')
            ->willReturn($preferences);

        $systemConfig = $this->createMock(SystemConfig::class);
        $systemConfig->method('useCache')->willReturn(false);

        $portalLanguage = $this->createMock(PortalLanguage::class);
        $dateTime = $this->createMock(DateTime::class);
        $expectedHtmlizer = $this->createMock(Htmlizer::class);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->with(SystemConfig::class)->willReturn($systemConfig);
        $injectableFactory->method('createWith')->willReturnCallback(
            function (string $className, array $with) use ($portalLanguage, $dateTime, $expectedHtmlizer): object {
                if ($className === PortalLanguage::class) {
                    $this->assertSame(['language' => 'fr_FR', 'useCache' => false], $with);

                    return $portalLanguage;
                }

                if ($className === DateTime::class) {
                    $this->assertSame([
                        'dateFormat' => 'DD.MM.YYYY',
                        'timeFormat' => 'hh:mm a',
                        'timeZone' => 'Europe/Paris',
                        'language' => 'fr_FR',
                    ], $with);

                    return $dateTime;
                }

                if ($className === Htmlizer::class) {
                    return $expectedHtmlizer;
                }

                $this->fail("Unexpected class requested: {$className}");
            }
        );

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $this->createMock(DateTimeFactory::class),
            $provider,
            $this->createMock(LanguageFactory::class),
            $entityManager,
            $this->createApplicationConfig(),
        );

        $this->assertSame($expectedHtmlizer, $factory->createForUser($user));
    }

    public function testCreateForUserFailsClosedOnNotAvailableForPortalUser(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('hasId')->willReturn(true);
        $portalUser->method('getId')->willReturn('portal-user-no-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->once())->method('resolveActivePortal')->with($portalUser)->willReturn(null);
        $provider
            ->expects($this->once())
            ->method('get')
            ->with($portalUser)
            ->willThrowException(new NotAvailable('No active portal'));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->willReturn(null);

        $systemConfig = $this->createMock(SystemConfig::class);
        $systemConfig->method('useCache')->willReturn(true);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->with(SystemConfig::class)->willReturn($systemConfig);
        $injectableFactory->method('createWith')->willReturnCallback(
            function (string $className): object {
                if ($className === Htmlizer::class) {
                    $this->fail('Htmlizer must never be created when portal ACL is unavailable.');
                }

                if ($className === PortalLanguage::class) {
                    return $this->createMock(PortalLanguage::class);
                }

                if ($className === DateTime::class) {
                    return $this->createMock(DateTime::class);
                }

                $this->fail("Unexpected class requested: {$className}");
            }
        );

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $this->createMock(DateTimeFactory::class),
            $provider,
            $this->createMock(LanguageFactory::class),
            $entityManager,
            $this->createApplicationConfig(),
        );

        $this->expectException(NotAvailable::class);
        $factory->createForUser($portalUser);
    }

    public function testCreateForUserPropagatesNotAvailableWithoutFallback(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn('user-1');
        $user->method('isPortal')->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider
            ->expects($this->once())
            ->method('get')
            ->with($user)
            ->willThrowException(new NotAvailable('Not available'));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->willReturn(null);

        $languageFactory = $this->createMock(LanguageFactory::class);
        $languageFactory->method('create')->willReturn($this->createMock(Language::class));

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWith')->willReturnCallback(
            function (string $className): object {
                if ($className === Htmlizer::class) {
                    $this->fail('Htmlizer must not be created when UserAclManagerProvider throws NotAvailable.');
                }

                if ($className === DateTime::class) {
                    return $this->createMock(DateTime::class);
                }

                $this->fail("Unexpected class requested: {$className}");
            }
        );

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $this->createMock(DateTimeFactory::class),
            $provider,
            $languageFactory,
            $entityManager,
            $this->createApplicationConfig(),
        );

        $this->expectException(NotAvailable::class);
        $factory->createForUser($user);
    }

    public function testCreateForUserSkipsAclAndNullifiesAmbientDependenciesWhenDisabled(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->never())->method('get');
        $provider->expects($this->never())->method('resolveActivePortal');

        $language = $this->createMock(Language::class);
        $languageFactory = $this->createMock(LanguageFactory::class);
        $languageFactory->expects($this->once())->method('create')->with('en_US')->willReturn($language);

        $expectedHtmlizer = $this->createMock(Htmlizer::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->once())
            ->method('createWith')
            ->with(
                Htmlizer::class,
                [
                    'language' => $language,
                    'acl' => null,
                    'user' => null,
                ]
            )
            ->willReturn($expectedHtmlizer);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $this->createMock(DateTimeFactory::class),
            $provider,
            $languageFactory,
            $entityManager,
            $this->createApplicationConfig(),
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
        $provider->expects($this->never())->method('resolveActivePortal');
        $provider
            ->expects($this->once())
            ->method('get')
            ->with($user)
            ->willReturn($internalAclManager);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $language = $this->createMock(Language::class);
        $languageFactory = $this->createMock(LanguageFactory::class);
        $languageFactory->expects($this->once())->method('create')->with('en_US')->willReturn($language);

        $dateTime = $this->createMock(DateTime::class);
        $expectedHtmlizer = $this->createMock(Htmlizer::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->exactly(2))
            ->method('createWith')
            ->willReturnCallback(
                function (string $className, array $with) use (
                    $language,
                    $dateTime,
                    $expectedHtmlizer,
                    $acl,
                    $internalAclManager,
                    $user,
                ): object {
                    if ($className === DateTime::class) {
                        $this->assertSame([
                            'dateFormat' => 'MM/DD/YYYY',
                            'timeFormat' => 'hh:mm a',
                            'timeZone' => 'UTC',
                            'language' => 'en_US',
                        ], $with);

                        return $dateTime;
                    }

                    if ($className === Htmlizer::class) {
                        $this->assertSame([
                            'language' => $language,
                            'dateTime' => $dateTime,
                            'acl' => $acl,
                            'aclManager' => $internalAclManager,
                            'user' => $user,
                        ], $with);

                        return $expectedHtmlizer;
                    }

                    $this->fail("Unexpected class requested: {$className}");
                }
            );

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $this->createMock(DateTimeFactory::class),
            $provider,
            $languageFactory,
            $entityManager,
            $this->createApplicationConfig(),
        );

        $this->assertSame($expectedHtmlizer, $factory->createForUser($user));
    }

    public function testCreateForUserThrowsNotAvailableForUnsavedPortalUser(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('hasId')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->once())->method('resolveActivePortal')->with($portalUser)->willReturn(null);
        $provider
            ->expects($this->once())
            ->method('get')
            ->with($portalUser)
            ->willThrowException(new NotAvailable('Portal user has no ID.'));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $systemConfig = $this->createMock(SystemConfig::class);
        $systemConfig->method('useCache')->willReturn(true);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->with(SystemConfig::class)->willReturn($systemConfig);
        $injectableFactory->method('createWith')->willReturnCallback(
            function (string $className): object {
                if ($className === Htmlizer::class) {
                    $this->fail('Htmlizer must never be created for unsaved portal user.');
                }

                if ($className === PortalLanguage::class) {
                    return $this->createMock(PortalLanguage::class);
                }

                if ($className === DateTime::class) {
                    return $this->createMock(DateTime::class);
                }

                $this->fail("Unexpected class requested: {$className}");
            }
        );

        $factory = new HtmlizerFactory(
            $injectableFactory,
            $this->createMock(DateTimeFactory::class),
            $provider,
            $this->createMock(LanguageFactory::class),
            $entityManager,
            $this->createApplicationConfig(),
        );

        $this->expectException(NotAvailable::class);
        $factory->createForUser($portalUser);
    }
}
