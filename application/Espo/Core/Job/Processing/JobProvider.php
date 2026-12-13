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

namespace Espo\Core\Job\Processing;

use Espo\Core\Job\Job\Status;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\System;
use Espo\Entities\Job;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\UpdateBuilder;
use Exception;

class JobProvider
{
    public function __construct(
        private EntityManager $entityManager,
    ) {}

    /**
     * @throws Exception
     */
    public function get(string $id): Job
    {
        $this->entityManager
            ->getTransactionManager()
            ->run(function () use ($id): void {
                $job = $this->entityManager
                    ->getRDBRepositoryByClass(Job::class)
                    ->select([Attribute::ID, Job::FIELD_STATUS, 'startedAt'])
                    ->forUpdate()
                    ->where([Attribute::ID => $id])
                    ->findOne();

                if (!$job) {
                    throw new Exception("Job $id not found.");
                }

                if ($job->getStatus() !== Status::READY) {
                    throw new Exception("Job $id is not in status Ready.");
                }

                $now = DateTimeUtil::getSystemNowString();

                $set = [
                    Job::FIELD_STATUS => Status::RUNNING,
                    'pid' => System::getPid(),
                    'modifiedAt' => $now,
                ];

                if (!$job->getStartedAt()) {
                    $set['startedAt'] = $now;
                }

                $update = UpdateBuilder::create()
                    ->in(Job::ENTITY_TYPE)
                    ->set($set)
                    ->where([
                        Attribute::ID => $id,
                        Attribute::DELETED => false,
                    ])
                    ->build();

                $this->entityManager->getQueryExecutor()->execute($update);
            });

        $job = $this->entityManager
            ->getRDBRepositoryByClass(Job::class)
            ->getById($id);

        if (!$job) {
            throw new Exception("Job $id not found.");
        }

        return $job;
    }
}
