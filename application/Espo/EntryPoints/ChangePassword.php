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

namespace Espo\EntryPoints;

use Espo\Core\Di;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\InjectableFactory;
use Espo\Entities\PasswordChangeRequest;
use Espo\Core\Utils\Client\ActionRenderer;
use Espo\Core\EntryPoint\EntryPoint;
use Espo\Core\EntryPoint\Traits\NoAuth;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\ORM\EntityManager;
use Espo\Tools\UserSecurity\Password\ConfigProvider;
use Espo\Tools\UserSecurity\Password\RecoveryService;

/**
 * @noinspection PhpUnused
 */
class ChangePassword implements EntryPoint, Di\InjectableFactoryAware
{
    use NoAuth;

    private ?InjectableFactory $injectableFactory = null;

    public function __construct(
        private EntityManager $entityManager,
        private ActionRenderer $actionRenderer,
        private ConfigProvider $configProvider,
    ) {}

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
    }

    public function run(Request $request, Response $response): void
    {
        $requestId = $request->getQueryParam('id');

        if (!$requestId) {
            throw new BadRequest("No request ID.");
        }

        $notFound = true;

        if ($this->injectableFactory !== null) {
            try {
                $this->injectableFactory
                    ->create(RecoveryService::class)
                    ->getRequest($requestId);

                $notFound = false;
            } catch (NotFound|Forbidden) {
                $notFound = true;
            }
        } else {
            $passwordChangeRequest = $this->entityManager
                ->getRDBRepositoryByClass(PasswordChangeRequest::class)
                ->where([
                    PasswordChangeRequest::FIELD_REQUEST_ID => $requestId,
                ])
                ->findOne();

            $notFound = !$passwordChangeRequest;
        }

        $strengthParams = [
            'passwordGenerateLength' => $this->configProvider->getGenerateLength(),
            'passwordGenerateLetterCount' => $this->configProvider->getGenerateLetterCount(),
            'generateNumberCount' => $this->configProvider->getGenerateNumberCount(),
            'passwordStrengthLength' => $this->configProvider->getStrengthLength(),
            'passwordStrengthLetterCount' => $this->configProvider->getStrengthLetterCount(),
            'passwordStrengthNumberCount' => $this->configProvider->getStrengthNumberCount(),
            'passwordStrengthBothCases' => $this->configProvider->getStrengthBothCases(),
            'passwordStrengthSpecialCharacterCount' => $this->configProvider->getStrengthSpecialCharacterCount(),
        ];

        $options = [
            'id' => $requestId,
            'strengthParams' => $strengthParams,
            'notFound' => $notFound,
        ];

        $params = new ActionRenderer\Params('controllers/password-change-request', 'passwordChange', $options);

        $this->actionRenderer->write($response, $params);
    }
}
