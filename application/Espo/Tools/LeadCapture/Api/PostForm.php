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

namespace Espo\Tools\LeadCapture\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Api\Route\ContentType;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Utils\Json;
use Espo\Tools\LeadCapture\CaptureService;
use JsonException;
use stdClass;

/**
 * @noinspection PhpUnused
 */
class PostForm implements Action
{
    public function __construct(
        private CaptureService $service,
    ) {}

    public function process(Request $request): Response
    {
        $id = $request->getRouteParam('id');

        if ($id === null || $id === '' || trim($id) !== $id) {
            throw new BadRequest("No or bad 'id'.");
        }

        $data = null;

        if ($request->getContentType() === ContentType::APPLICATION_JSON) {
            $rawBody = $request->getBodyContents();

            if ($rawBody !== null && $rawBody !== '') {
                try {
                    $decoded = Json::decode($rawBody);
                } catch (JsonException) {
                    throw new BadRequest("Invalid JSON body.");
                }

                if (!$decoded instanceof stdClass) {
                    throw new BadRequest("Body must be a JSON object.");
                }

                $data = $decoded;
            }
        }

        $data ??= $request->getParsedBody();
        $captchaToken = $request->getHeader('X-Captcha-Token');

        $result = $this->service->captureForm($id, $data, $captchaToken);

        return ResponseComposer::json([
            'redirectUrl' => $result->redirectUrl,
        ]);
    }
}
