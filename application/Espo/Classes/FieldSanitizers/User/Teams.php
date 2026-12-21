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

namespace Espo\Classes\FieldSanitizers\User;

use Espo\Core\FieldSanitize\Sanitizer;
use Espo\Core\FieldSanitize\Sanitizer\Data;
use stdClass;

/**
 * Normalizes empty-string team position values (`teamsColumns.<teamId>.role = ""`) to `null`
 * without mutating caller-owned objects in place.
 *
 * @noinspection PhpUnused
 */
class Teams implements Sanitizer
{
    public function sanitize(Data $data, string $field): void
    {
        $columnsAttribute = $field . 'Columns';

        if (!$data->has($columnsAttribute)) {
            return;
        }

        $columns = $data->get($columnsAttribute);

        if ($columns instanceof stdClass) {
            $cloned = new stdClass();
            $changed = false;

            foreach (get_object_vars($columns) as $teamId => $entry) {
                $teamKey = (string) $teamId;

                if ($entry instanceof stdClass) {
                    if (property_exists($entry, 'role') && $entry->role === '') {
                        $clonedEntry = clone $entry;
                        $clonedEntry->role = null;
                        $cloned->$teamKey = $clonedEntry;
                        $changed = true;
                    } else {
                        $cloned->$teamKey = $entry;
                    }
                } elseif (is_array($entry) && array_key_exists('role', $entry) && $entry['role'] === '') {
                    $entry['role'] = null;
                    $cloned->$teamKey = $entry;
                    $changed = true;
                } else {
                    $cloned->$teamKey = $entry;
                }
            }

            if ($changed) {
                $data->set($columnsAttribute, $cloned);
            }

            return;
        }

        if (is_array($columns)) {
            $changed = false;

            foreach ($columns as $teamId => $entry) {
                if ($entry instanceof stdClass && property_exists($entry, 'role') && $entry->role === '') {
                    $clonedEntry = clone $entry;
                    $clonedEntry->role = null;
                    $columns[$teamId] = $clonedEntry;
                    $changed = true;
                } elseif (is_array($entry) && array_key_exists('role', $entry) && $entry['role'] === '') {
                    $columns[$teamId]['role'] = null;
                    $changed = true;
                }
            }

            if ($changed) {
                $data->set($columnsAttribute, $columns);
            }
        }
    }
}
