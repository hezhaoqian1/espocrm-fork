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

use Espo\Core\Authentication\ConfigDataProvider;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\EntryPoint\EntryPoint;
use Espo\Core\EntryPoint\Traits\NoAuth;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Utils\Client\ActionRenderer;

class LoginAs implements EntryPoint
{
    use NoAuth;

    private const int MAX_USERNAME_LENGTH = 255;

    public function __construct(
        private ActionRenderer $actionRenderer,
        private ConfigDataProvider $configDataProvider,
    ) {}

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function run(Request $request, Response $response): void
    {
        if ($this->configDataProvider->isAnotherUserDisabled()) {
            throw new Forbidden("Another user is disabled.");
        }

        $anotherUser = $request->getQueryParam('anotherUser');

        if (!$anotherUser) {
            throw new BadRequest("No anotherUser.");
        }

        if (!$this->isValidParam($anotherUser)) {
            throw new BadRequest("Invalid anotherUser.");
        }

        $username = $request->getQueryParam('username');

        if ($username !== null && $username !== '' && !$this->isValidParam($username)) {
            throw new BadRequest("Invalid username.");
        }

        $this->actionRenderer->write(
            $response,
            ActionRenderer\Params::create('controllers/login-as', 'login')
                ->withData([
                    'anotherUser' => $anotherUser,
                    'username' => $username,
                ])
                ->withUserRouter()
                ->withInitAuth()
        );

        $response
            ->setHeader('Cache-Control', 'no-store')
            ->setHeader('Pragma', 'no-cache')
            ->setHeader('Referrer-Policy', 'no-referrer');
    }

    private function isValidParam(string $value): bool
    {
        if (strlen($value) > self::MAX_USERNAME_LENGTH) {
            return false;
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            return false;
        }

        return preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }
}
