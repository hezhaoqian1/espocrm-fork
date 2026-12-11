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

namespace Espo\Tools\Stream\Jobs;

use Espo\Core\Job\Job;
use Espo\Core\Job\Job\Data;

use Espo\Core\AclManager;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;

use Espo\ORM\EntityManager;

use Espo\ORM\Name\Attribute;
use Espo\Tools\Stream\Service as Service;
use Espo\Entities\User;

/**
 * Unfollows users that don't have access.
 */
class ControlFollowers implements Job
{
    private const int BATCH_SIZE = 500;

    public function __construct(
        private Service $service,
        private AclManager $aclManager,
        private EntityManager $entityManager
    ) {}

    public function run(Data $data): void
    {
        $entityType = $data->get('entityType');
        $entityId = $data->get('entityId');

        if (!is_string($entityId) || $entityId === '' || !is_string($entityType) || $entityType === '') {
            return;
        }

        $entity = $this->entityManager->getEntityById($entityType, $entityId);

        if (!$entity) {
            return;
        }

        $idList = $this->normalizeIdList($this->service->getEntityFollowerIdList($entity));

        if ($idList === []) {
            return;
        }

        $userRepository = $this->entityManager->getRDBRepositoryByClass(User::class);
        /** @var list<string> $toUnfollowUserIdList */
        $toUnfollowUserIdList = [];

        foreach (array_chunk($idList, self::BATCH_SIZE) as $idChunk) {
            $userList = $userRepository
                ->where([Attribute::ID => $idChunk])
                ->find();

            foreach ($userList as $user) {
                $userId = $user->getId();

                if (!$user->isActive()) {
                    $toUnfollowUserIdList[] = $userId;

                    continue;
                }

                if ($user->isPortal()) {
                    continue;
                }

                try {
                    $hasAccess = $this->aclManager->checkEntityStream($user, $entity);
                } catch (AclNotImplemented) {
                    $hasAccess = false;
                }

                if ($hasAccess) {
                    continue;
                }

                $toUnfollowUserIdList[] = $userId;
            }
        }

        if ($toUnfollowUserIdList !== []) {
            $this->service->unfollowEntityMass($entity, $toUnfollowUserIdList);
        }
    }

    /**
     * @param array<mixed> $idList
     * @return list<string>
     */
    private function normalizeIdList(array $idList): array
    {
        $seenIds = [];
        /** @var list<string> $uniqueIdList */
        $uniqueIdList = [];

        foreach ($idList as $id) {
            if (!is_string($id) || $id === '') {
                continue;
            }

            $key = "\0" . $id;

            if (isset($seenIds[$key])) {
                continue;
            }

            $seenIds[$key] = true;
            $uniqueIdList[] = $id;
        }

        return $uniqueIdList;
    }
}
