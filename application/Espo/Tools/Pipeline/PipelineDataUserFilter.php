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

namespace Espo\Tools\Pipeline;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\User;
use Espo\Tools\Pipeline\Data\PipelineData;

class PipelineDataUserFilter
{
    public function __construct(
        private Acl $acl,
        private User $user,
    ) {}

    /**
     * @param array<string, PipelineData[]> $data
     * @return array<string, PipelineData[]>
     */
    public function filter(array $data): array
    {
        if ($this->user->isEffectiveAdmin()) {
            return $data;
        }

        if (!$this->canReadScope(Pipeline::ENTITY_TYPE)) {
            return [];
        }

        $canReadStages = $this->canReadScope(PipelineStage::ENTITY_TYPE);

        foreach ($data as $entityType => $pipelines) {
            if (!$this->hasTargetEntityAccess($entityType)) {
                unset($data[$entityType]);

                continue;
            }

            $filtered = [];

            foreach ($pipelines as $pipelineData) {
                $allowed = $pipelineData->isAvailableForAll ||
                    (
                        !$this->user->isPortal() &&
                        array_intersect($pipelineData->teamIds, $this->user->getTeamIdList()) !== []
                    );

                if (!$allowed) {
                    continue;
                }

                if (!$canReadStages && $pipelineData->stages !== []) {
                    $pipelineData = new PipelineData(
                        id: $pipelineData->id,
                        name: $pipelineData->name,
                        entityType: $pipelineData->entityType,
                        stages: [],
                        isAvailableForAll: $pipelineData->isAvailableForAll,
                        teamIds: $pipelineData->teamIds,
                        color: $pipelineData->color,
                    );
                }

                $filtered[] = $pipelineData;
            }

            $data[$entityType] = $filtered;
        }

        return $data;
    }

    private function canReadScope(string $scope): bool
    {
        try {
            return $this->acl->checkScope($scope, Table::ACTION_READ);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function hasTargetEntityAccess(string $entityType): bool
    {
        foreach ([Table::ACTION_READ, Table::ACTION_CREATE, Table::ACTION_EDIT] as $action) {
            try {
                if ($this->acl->checkScope($entityType, $action)) {
                    return true;
                }
            } catch (NotImplemented) {
                continue;
            }
        }

        return false;
    }
}
