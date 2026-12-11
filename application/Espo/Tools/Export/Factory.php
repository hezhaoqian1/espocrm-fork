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

namespace Espo\Tools\Export;

use Espo\Core\Acl;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\EntityManagerProxy;
use Espo\Core\Portal\Utils\Language as PortalLanguage;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Config\SystemConfig;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\Export\Format\CellValuePreparatorFactory;

class Factory
{
    public function __construct(
        private InjectableFactory $injectableFactory,
        private AclManager $aclManager,
        private ?EntityManager $entityManager = null,
        private ?SystemConfig $systemConfig = null,
    ) {}

    public function create(): Export
    {
        return $this->injectableFactory->create(Export::class);
    }

    public function createForUser(User $user): Export
    {
        $entityManager = $this->entityManager ?? $this->injectableFactory->create(EntityManagerProxy::class);
        $systemConfig = $this->systemConfig ?? $this->injectableFactory->create(SystemConfig::class);
        $userAclManagerProvider = $this->injectableFactory->create(UserAclManagerProvider::class);
        $applicationConfig = $this->injectableFactory->create(ApplicationConfig::class);
        $languageFactory = $this->injectableFactory->create(LanguageFactory::class);

        /** @var ?Preferences $preferences */
        $preferences = $user->hasId() ?
            $entityManager->getEntityById(Preferences::ENTITY_TYPE, $user->getId()) :
            null;

        /** @var Preferences $resolvedPreferences */
        $resolvedPreferences = $preferences ?? $entityManager->getNewEntity(Preferences::ENTITY_TYPE);

        $portal = $user->isPortal() ? $userAclManagerProvider->resolveActivePortal($user) : null;

        $timeZone = $this->resolveUserSetting($preferences, $portal, 'timeZone', $applicationConfig->getTimeZone());
        $dateFormat = $this->resolveUserSetting($preferences, $portal, 'dateFormat', $applicationConfig->getDateFormat());
        $timeFormat = $this->resolveUserSetting($preferences, $portal, 'timeFormat', $applicationConfig->getTimeFormat());
        $languageName = $this->resolveUserSetting($preferences, $portal, 'language', $applicationConfig->getLanguage());

        $userLanguage = $user->isPortal() ?
            $this->injectableFactory->createWith(PortalLanguage::class, [
                'language' => $languageName,
                'useCache' => $systemConfig->useCache(),
            ]) :
            $languageFactory->create($languageName);

        $userDateTime = $this->injectableFactory->createWith(DateTimeUtil::class, [
            'dateFormat' => $dateFormat,
            'timeFormat' => $timeFormat,
            'timeZone' => $timeZone,
            'language' => $languageName,
        ]);
        $aclManager = $user->isPortal() ? $userAclManagerProvider->get($user) : $this->aclManager;
        $userAcl = $aclManager->createUserAcl($user);

        $baseBinding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $user)
            ->bindInstance(Acl::class, $userAcl)
            ->bindInstance(AclManager::class, $aclManager)
            ->bindInstance(Language::class, $userLanguage)
            ->bindInstance(DateTimeUtil::class, $userDateTime)
            ->bindInstance(Preferences::class, $resolvedPreferences)
            ->build();

        $cellValuePreparatorFactory = $this->injectableFactory->createWith(
            CellValuePreparatorFactory::class,
            ['bindingContainer' => $baseBinding]
        );

        $processorBinding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $user)
            ->bindInstance(Acl::class, $userAcl)
            ->bindInstance(AclManager::class, $aclManager)
            ->bindInstance(Language::class, $userLanguage)
            ->bindInstance(DateTimeUtil::class, $userDateTime)
            ->bindInstance(Preferences::class, $resolvedPreferences)
            ->bindInstance(CellValuePreparatorFactory::class, $cellValuePreparatorFactory)
            ->build();

        $processorFactory = $this->injectableFactory->createWith(
            ProcessorFactory::class,
            ['bindingContainer' => $processorBinding]
        );

        $exportBinding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $user)
            ->bindInstance(Acl::class, $userAcl)
            ->bindInstance(AclManager::class, $aclManager)
            ->bindInstance(Language::class, $userLanguage)
            ->bindInstance(DateTimeUtil::class, $userDateTime)
            ->bindInstance(Preferences::class, $resolvedPreferences)
            ->bindInstance(ProcessorFactory::class, $processorFactory)
            ->build();

        return $this->injectableFactory->createWithBinding(Export::class, $exportBinding);
    }

    private function resolveUserSetting(
        ?Preferences $preferences,
        ?Portal $portal,
        string $attribute,
        string $fallback
    ): string {
        $value = $preferences?->get($attribute);

        if (is_string($value) && $value !== '') {
            return $value;
        }

        $portalValue = $portal?->get($attribute);

        if (is_string($portalValue) && $portalValue !== '') {
            return $portalValue;
        }

        return $fallback;
    }
}
