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

namespace Espo\Classes\FieldValidators\User\DefaultTeam;

use Espo\Core\FieldValidation\Validator;
use Espo\Core\FieldValidation\Validator\Data;
use Espo\Core\FieldValidation\Validator\Failure;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use stdClass;

/**
 * @implements Validator<User>
 */
class IsUserTeam implements Validator
{
    public function __construct(private ?EntityManager $entityManager = null)
    {}

    public function validate(Entity $entity, string $field, Data $data): ?Failure
    {
        $defaultTeam = $entity->getDefaultTeam();

        if (!$defaultTeam) {
            return null;
        }

        $defaultTeamId = $defaultTeam->getId();

        if ($entity->has('teamsIds')) {
            $teamIdList = $entity->get('teamsIds');

            return is_array($teamIdList) && in_array($defaultTeamId, $teamIdList, true)
                ? null
                : Failure::create();
        }

        if ($entity->has('teamsColumns')) {
            $columns = $entity->get('teamsColumns');

            if ($columns instanceof stdClass) {
                $columnTeamIds = array_map(
                    static fn (int|string $id): string => (string) $id,
                    array_keys(get_object_vars($columns))
                );

                if (in_array($defaultTeamId, $columnTeamIds, true)) {
                    return null;
                }
            }
        }

        if (!$entity->isNew()) {
            $existingTeamIdList = $this->getExistingTeamIdList($entity);

            if (in_array($defaultTeamId, $existingTeamIdList, true)) {
                return null;
            }
        }

        return Failure::create();
    }

    /**
     * Fetch existing linked team IDs without mutating `$entity` (calling
     * `User::getTeamIdList()` invokes `loadLinkMultipleField('teams')`, which
     * populates `teamsIds` and overwrites pending `teamsColumns` updates).
     *
     * @return list<string>
     */
    private function getExistingTeamIdList(User $entity): array
    {
        if ($this->entityManager === null) {
            /** @var list<string> */
            return array_values($entity->getTeamIdList());
        }

        if (!$entity->hasId()) {
            return [];
        }

        $collection = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->getRelation($entity, 'teams')
            ->select([Attribute::ID])
            ->find();

        $idList = [];

        foreach ($collection as $item) {
            $idList[] = $item->getId();
        }

        return $idList;
    }
}
