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

namespace Espo\Tools\Import\Api;

use Espo\Core\Acl;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\Import;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\Import\Service;
use stdClass;

/**
 * Creates imports.
 */
class Post implements Action
{
    public function __construct(private Service $service, private Acl $acl) {}

    public function process(Request $request): Response
    {
        if (!$this->acl->checkScope(Import::ENTITY_TYPE)) {
            throw new Forbidden();
        }

        $data = $request->getParsedBody();

        $entityType = $data->entityType ?? null;
        $attributeList = $data->attributeList ?? null;
        $attachmentId = $data->attachmentId ?? null;

        if (!is_array($attributeList)) {
            throw new BadRequest("No `attributeList`.");
        }

        foreach ($attributeList as $attribute) {
            if (!is_string($attribute)) {
                throw new BadRequest("Invalid `attributeList` item.");
            }
        }

        if (!is_string($attachmentId) || $attachmentId === '') {
            throw new BadRequest("No `attachmentId`.");
        }

        if (!is_string($entityType) || $entityType === '') {
            throw new BadRequest("No `entityType`.");
        }

        if (isset($data->action)) {
            if (
                !is_string($data->action) ||
                !in_array($data->action, [
                    ImportParams::ACTION_CREATE,
                    ImportParams::ACTION_CREATE_AND_UPDATE,
                    ImportParams::ACTION_UPDATE,
                ], true)
            ) {
                throw new BadRequest("Invalid `action`.");
            }
        }

        if (isset($data->updateBy)) {
            if (!is_array($data->updateBy)) {
                throw new BadRequest("Invalid `updateBy`.");
            }

            foreach ($data->updateBy as $index) {
                if (!is_int($index) || $index < 0) {
                    throw new BadRequest("Invalid `updateBy` index.");
                }
            }
        }

        if (isset($data->defaultValues) && !$data->defaultValues instanceof stdClass) {
            throw new BadRequest("Invalid `defaultValues`.");
        }

        if (isset($data->defaultFieldList)) {
            if (!is_array($data->defaultFieldList)) {
                throw new BadRequest("Invalid `defaultFieldList`.");
            }

            foreach ($data->defaultFieldList as $field) {
                if (!is_string($field)) {
                    throw new BadRequest("Invalid `defaultFieldList` item.");
                }
            }
        }

        foreach (
            [
                'headerRow',
                'idleMode',
                'manualMode',
                'silentMode',
                'skipDuplicateChecking',
                'startFromLastIndex',
            ] as $boolParam
        ) {
            if (isset($data->$boolParam) && !is_bool($data->$boolParam)) {
                throw new BadRequest("Invalid `$boolParam`.");
            }
        }

        foreach (
            [
                'currency',
                'dateFormat',
                'personNameFormat',
                'phoneNumberCountry',
                'textQualifier',
                'timeFormat',
                'timezone',
            ] as $stringParam
        ) {
            if (isset($data->$stringParam) && !is_string($data->$stringParam)) {
                throw new BadRequest("Invalid `$stringParam`.");
            }
        }

        foreach (['decimalMark', 'delimiter'] as $nonEmptyStringParam) {
            if (
                isset($data->$nonEmptyStringParam) &&
                (!is_string($data->$nonEmptyStringParam) || $data->$nonEmptyStringParam === '')
            ) {
                throw new BadRequest("Invalid `$nonEmptyStringParam`.");
            }
        }

        $params = ImportParams::fromRaw($data);

        $result = $this->service->import($entityType, $attributeList, $attachmentId, $params);

        return ResponseComposer::json($result->getValueMap());
    }
}
