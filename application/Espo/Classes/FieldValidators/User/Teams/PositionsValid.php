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

namespace Espo\Classes\FieldValidators\User\Teams;

use Espo\Core\FieldValidation\Validator;
use Espo\Core\FieldValidation\Validator\Data;
use Espo\Core\FieldValidation\Validator\Failure;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use stdClass;

/**
 * Validates that every assigned or modified `User.teamsColumns.<teamId>.role` value is present
 * in the target `Team`'s configured `positionList` (matching `PutTeamUserPosition`).
 *
 * @implements Validator<User>
 * @noinspection PhpUnused
 */
class PositionsValid implements Validator
{
    public function __construct(private EntityManager $entityManager)
    {}

    public function validate(Entity $entity, string $field, Data $data): ?Failure
    {
        $columnsAttribute = $field . 'Columns';

        if (!$entity->has($columnsAttribute)) {
            return null;
        }

        $columns = $entity->get($columnsAttribute);

        if (!$columns instanceof stdClass) {
            return null;
        }

        $fetchedIds = !$entity->isNew() && $entity->hasFetched($field . 'Ids')
            ? $entity->getFetched($field . 'Ids')
            : null;
        $fetchedColumns = !$entity->isNew() && $entity->hasFetched($columnsAttribute)
            ? $entity->getFetched($columnsAttribute)
            : null;

        /** @var ?array<string, ?string> $existingTeamRoleMap */
        $existingTeamRoleMap = null;
        $hasFetchedTeamData = is_array($fetchedIds) && $fetchedColumns instanceof stdClass;

        /** @var array<string, string> $rolesToValidate */
        $rolesToValidate = [];

        foreach (get_object_vars($columns) as $teamId => $entry) {
            $teamIdStr = (string) $teamId;

            if (!$entry instanceof stdClass || !property_exists($entry, 'role')) {
                continue;
            }

            $role = $entry->role;

            if ($role === null) {
                continue;
            }

            if (!is_string($role)) {
                return Failure::create();
            }

            // Preserve backward compatibility for unchanged legacy team positions on existing users.
            if (!$entity->isNew()) {
                if ($hasFetchedTeamData) {
                    if (
                        in_array($teamIdStr, $fetchedIds, true) &&
                        property_exists($fetchedColumns, $teamIdStr) &&
                        $fetchedColumns->$teamIdStr instanceof stdClass &&
                        property_exists($fetchedColumns->$teamIdStr, 'role') &&
                        $fetchedColumns->$teamIdStr->role === $role
                    ) {
                        continue;
                    }
                } elseif ($entity->hasId()) {
                    $existingTeamRoleMap ??= $this->loadExistingTeamRoleMap($entity, $field);

                    if (
                        array_key_exists($teamIdStr, $existingTeamRoleMap) &&
                        $existingTeamRoleMap[$teamIdStr] === $role
                    ) {
                        continue;
                    }
                }
            }

            $rolesToValidate[$teamIdStr] = $role;
        }

        if ($rolesToValidate === []) {
            return null;
        }

        // Cast array keys to strings so numeric Team IDs (e.g. "123") never coerce to int
        // (avoids PostgreSQL SQLSTATE 42883 and MariaDB string-to-number index defeat).
        $teamIdList = array_map(
            static fn (int|string $id): string => (string) $id,
            array_keys($rolesToValidate)
        );

        $teamCollection = $this->entityManager
            ->getRDBRepositoryByClass(Team::class)
            ->where(['id' => $teamIdList])
            ->find();

        /** @var array<string, Team> $teamMap */
        $teamMap = [];

        foreach ($teamCollection as $team) {
            $teamMap[$team->getId()] = $team;
        }

        foreach ($rolesToValidate as $teamId => $role) {
            $team = $teamMap[$teamId] ?? null;

            if ($team === null) {
                return Failure::create();
            }

            if (!in_array($role, $team->getPositionList(), true)) {
                return Failure::create();
            }
        }

        return null;
    }

    /**
     * Fetch existing linked teams and their persisted `role` column read-only
     * without mutating `$entity` (`teamsIds`/`teamsColumns`).
     *
     * @return array<string, ?string>
     */
    private function loadExistingTeamRoleMap(User $entity, string $field): array
    {
        $collection = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->getRelation($entity, $field)
            ->select([Attribute::ID, 'userRole'])
            ->find();

        /** @var array<string, ?string> $map */
        $map = [];

        foreach ($collection as $team) {
            $role = $team->get('userRole');
            $map[$team->getId()] = is_string($role) ? $role : null;
        }

        return $map;
    }
}
