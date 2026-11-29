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

namespace Espo\Tools\Import\Jobs;

use Espo\Core\AclManager;
use Espo\Core\Job\Job;
use Espo\Core\Job\Job\Data;
use Espo\Entities\Import as ImportEntity;
use Espo\Tools\Import\ImportFactory;
use Espo\Tools\Import\Params as ImportParams;
use Espo\ORM\EntityManager;
use Espo\Entities\User;
use RuntimeException;
use Throwable;

class RunIdle implements Job
{
    public const string PARAM_USER_SCOPES = 'userScopes';

    public function __construct(
        private ImportFactory $factory,
        private EntityManager $entityManager,
        private ?AclManager $aclManager = null,
    ) {}

    public function run(Data $data): void
    {
        $raw = $data->getRaw();

        $entityType = $raw->entityType ?? throw new RuntimeException();
        $attachmentId = $raw->attachmentId ?? throw new RuntimeException();
        $importId = $raw->importId ?? throw new RuntimeException();
        $importAttributeList = $raw->importAttributeList ?? throw new RuntimeException();
        $userId = $raw->userId ?? throw new RuntimeException();

        try {
            $params = ImportParams::fromRaw($raw->params);

            $user = $this->getUser($userId, $data);

            if (
                $this->aclManager !== null &&
                !$this->aclManager->checkScope($user, ImportEntity::ENTITY_TYPE)
            ) {
                throw new RuntimeException("Import: No access to 'Import' scope.");
            }

            $import = $this->factory
                ->create()
                ->setEntityType($entityType)
                ->setAttributeList($importAttributeList)
                ->setAttachmentId($attachmentId)
                ->setParams($params)
                ->setId($importId)
                ->setUser($user);

            $import->run();
        } catch (Throwable $e) {
            $this->markFailedIfPending($importId);

            throw new RuntimeException("Import error: " . $e->getMessage(), previous: $e);
        }
    }

    private function markFailedIfPending(string $importId): void
    {
        $importEntity = $this->entityManager
            ->getRDBRepositoryByClass(ImportEntity::class)
            ->getById($importId);

        if (!$importEntity) {
            return;
        }

        $status = $importEntity->get('status');

        if ($status === ImportEntity::STATUS_PENDING || $status === ImportEntity::STATUS_IN_PROCESS) {
            $importEntity->set('status', ImportEntity::STATUS_FAILED);

            $this->entityManager->saveEntity($importEntity);
        }
    }

    private function getUser(string $userId, Data $data): User
    {
        $user = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($userId);

        if (!$user) {
            throw new RuntimeException("Import: User not found.");
        }

        if (!$user->isActive()) {
            throw new RuntimeException("Import: User is not active.");
        }

        if ($user->isPortal()) {
            throw new RuntimeException("Import: Idle imports are not allowed for portal users.");
        }

        $userScopes = $data->get(self::PARAM_USER_SCOPES);

        if (is_array($userScopes)) {
            $user->setScopes($userScopes);
        }

        return $user;
    }
}
