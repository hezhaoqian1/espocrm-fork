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

namespace Espo\Classes\Acl\Common\Pipeline;

use Espo\Core\Acl;
use Espo\Core\Acl\LinkChecker;
use Espo\Core\Name\Field;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\User;
use Espo\ORM\Entity;
use UnexpectedValueException;

/**
 * @implements LinkChecker<Entity, PipelineStage>
 */
class PipelineStageLinkChecker implements LinkChecker
{
    public function __construct(
        private ?Acl $acl = null,
    ) {}

    public function check(User $user, Entity $entity, Entity $foreignEntity): bool
    {
        $pipelineId = $entity->get(Field::PIPELINE . 'Id');

        if (!is_string($pipelineId) || $pipelineId === '') {
            return false;
        }

        try {
            $pipeline = $foreignEntity->getPipeline();
        } catch (UnexpectedValueException) {
            return false;
        }

        if ($pipelineId !== $pipeline->getId()) {
            return false;
        }

        $targetEntityType = $pipeline->get(Pipeline::FIELD_ENTITY_TYPE);

        if (!is_string($targetEntityType) || $targetEntityType !== $entity->getEntityType()) {
            return false;
        }

        if ($user->isEffectiveAdmin()) {
            return true;
        }

        if ($this->acl !== null && !$this->acl->checkEntityRead($foreignEntity)) {
            return false;
        }

        if ((bool) $pipeline->get(Pipeline::FIELD_IS_AVAILABLE_FOR_ALL)) {
            return true;
        }

        if ($user->isPortal()) {
            return false;
        }

        return array_intersect($user->getTeamIdList(), $pipeline->getTeams()->getIdList()) !== [];
    }
}
