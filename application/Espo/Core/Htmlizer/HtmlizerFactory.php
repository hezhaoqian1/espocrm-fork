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

namespace Espo\Core\Htmlizer;

use Espo\Core\InjectableFactory;
use Espo\Core\Portal\Utils\Language as PortalLanguage;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Config\SystemConfig;
use Espo\Core\Utils\DateTime;
use Espo\Core\Utils\DateTime\DateTimeFactory;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;

/**
 * Not for direct use. Use `TemplateRenderer`.
 * @internal
 */
class HtmlizerFactory
{
    public function __construct(
        private InjectableFactory $injectableFactory,
        private DateTimeFactory $dateTimeFactory,
        private UserAclManagerProvider $userAclManagerProvider,
        private LanguageFactory $languageFactory,
        private EntityManager $entityManager,
        private ApplicationConfig $applicationConfig,
    ) {}

    public function create(bool $skipAcl = false, ?string $timeZone = null): Htmlizer
    {
        $with = [];

        if ($skipAcl) {
            $with['acl'] = null;
            $with['user'] = null;
        }

        if ($timeZone) {
            $with['dateTime'] = $this->dateTimeFactory->createWithTimeZone($timeZone);
        }

        return $this->injectableFactory->createWith(Htmlizer::class, $with);
    }

    public function createNoAcl(): Htmlizer
    {
        return $this->create(true);
    }

    public function createForUser(User $user, ?CreateForUserParams $params = null): Htmlizer
    {
        if (!$params) {
            $params = new CreateForUserParams();
            $params->useUserTimezone = true;
            $params->applyAcl = true;
        }

        $deps = [];

        /** @var ?Preferences $preferences */
        $preferences = $user->hasId() ?
            $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $user->getId()) :
            null;

        $portal = $user->isPortal() ? $this->userAclManagerProvider->resolveActivePortal($user) : null;

        $languageName = $this->resolveUserSetting(
            $preferences,
            $portal,
            'language',
            $this->applicationConfig->getLanguage()
        );

        if ($user->isPortal()) {
            $systemConfig = $this->injectableFactory->create(SystemConfig::class);
            $deps['language'] = $this->injectableFactory->createWith(PortalLanguage::class, [
                'language' => $languageName,
                'useCache' => $systemConfig->useCache(),
            ]);
        } else {
            $deps['language'] = $this->languageFactory->create($languageName);
        }

        if ($params->useUserTimezone) {
            $timeZone = $this->resolveUserSetting(
                $preferences,
                $portal,
                'timeZone',
                $this->applicationConfig->getTimeZone()
            );
            $dateFormat = $this->resolveUserSetting(
                $preferences,
                $portal,
                'dateFormat',
                $this->applicationConfig->getDateFormat()
            );
            $timeFormat = $this->resolveUserSetting(
                $preferences,
                $portal,
                'timeFormat',
                $this->applicationConfig->getTimeFormat()
            );

            $deps['dateTime'] = $this->injectableFactory->createWith(DateTime::class, [
                'dateFormat' => $dateFormat,
                'timeFormat' => $timeFormat,
                'timeZone' => $timeZone,
                'language' => $languageName,
            ]);
        }

        if ($params->applyAcl) {
            $aclManager = $this->userAclManagerProvider->get($user);

            $deps['acl'] = $aclManager->createUserAcl($user);
            $deps['aclManager'] = $aclManager;
            $deps['user'] = $user;
        } else {
            $deps['acl'] = null;
            $deps['user'] = null;
        }

        return $this->injectableFactory->createWith(Htmlizer::class, $deps);
    }

    private function resolveUserSetting(
        ?Preferences $preferences,
        ?Portal $portal,
        string $attribute,
        string $default,
    ): string {
        $prefValue = $preferences?->get($attribute);

        if (is_string($prefValue) && $prefValue !== '') {
            return $prefValue;
        }

        $portalValue = $portal?->get($attribute);

        if (is_string($portalValue) && $portalValue !== '') {
            return $portalValue;
        }

        return $default;
    }
}
