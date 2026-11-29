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
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\DateTime\Clock;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\Export\Format\CellValuePreparatorFactory;

class Factory
{
    public function __construct(
        private InjectableFactory $injectableFactory,
        private AclManager $aclManager,
        private EntityManager $entityManager,
        private ApplicationConfig $applicationConfig,
        private LanguageFactory $languageFactory,
        private Clock $clock,
    ) {}

    public function create(): Export
    {
        return $this->injectableFactory->create(Export::class);
    }

    public function createForUser(User $user): Export
    {
        /** @var ?Preferences $preferences */
        $preferences = $user->hasId() ?
            $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $user->getId()) :
            null;

        $timeZone = $this->resolvePreferenceString($preferences, 'timeZone', $this->applicationConfig->getTimeZone());
        $dateFormat = $this->resolvePreferenceString($preferences, 'dateFormat', $this->applicationConfig->getDateFormat());
        $timeFormat = $this->resolvePreferenceString($preferences, 'timeFormat', $this->applicationConfig->getTimeFormat());
        $languageName = $this->resolvePreferenceString($preferences, 'language', $this->applicationConfig->getLanguage());

        $userLanguage = $this->languageFactory->create($languageName);
        $userDateTime = new DateTimeUtil($dateFormat, $timeFormat, $timeZone, $languageName, $this->clock);
        $userAcl = $this->aclManager->createUserAcl($user);

        $baseBuilder = BindingContainerBuilder::create()
            ->bindInstance(User::class, $user)
            ->bindInstance(Acl::class, $userAcl)
            ->bindInstance(Language::class, $userLanguage)
            ->bindInstance(DateTimeUtil::class, $userDateTime);

        if ($preferences !== null) {
            $baseBuilder->bindInstance(Preferences::class, $preferences);
        }

        $baseBinding = $baseBuilder->build();

        $cellValuePreparatorFactory = $this->injectableFactory->createWith(
            CellValuePreparatorFactory::class,
            ['bindingContainer' => $baseBinding]
        );

        $processorBuilder = BindingContainerBuilder::create()
            ->bindInstance(User::class, $user)
            ->bindInstance(Acl::class, $userAcl)
            ->bindInstance(Language::class, $userLanguage)
            ->bindInstance(DateTimeUtil::class, $userDateTime)
            ->bindInstance(CellValuePreparatorFactory::class, $cellValuePreparatorFactory);

        if ($preferences !== null) {
            $processorBuilder->bindInstance(Preferences::class, $preferences);
        }

        $processorBinding = $processorBuilder->build();

        $processorFactory = $this->injectableFactory->createWith(
            ProcessorFactory::class,
            ['bindingContainer' => $processorBinding]
        );

        $exportBuilder = BindingContainerBuilder::create()
            ->bindInstance(User::class, $user)
            ->bindInstance(Acl::class, $userAcl)
            ->bindInstance(Language::class, $userLanguage)
            ->bindInstance(DateTimeUtil::class, $userDateTime)
            ->bindInstance(ProcessorFactory::class, $processorFactory);

        if ($preferences !== null) {
            $exportBuilder->bindInstance(Preferences::class, $preferences);
        }

        return $this->injectableFactory->createWithBinding(Export::class, $exportBuilder->build());
    }

    private function resolvePreferenceString(?Preferences $preferences, string $attribute, string $fallback): string
    {
        $value = $preferences?->get($attribute);

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return $fallback;
    }
}
