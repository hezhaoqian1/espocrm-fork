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

namespace Espo\Classes\MassAction\Email;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Di\AclAware;
use Espo\Core\Di\AclSetter;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\MassAction\Data;
use Espo\Core\MassAction\MassAction;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\MassAction\Result;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Email\Folder;
use Espo\Tools\Email\InboxService as EmailService;
use Exception;

class MoveToFolder implements MassAction, AclAware
{
    use AclSetter;

    private const int CHUNK_SIZE = 500;

    public function __construct(
        private QueryBuilder $queryBuilder,
        private EntityManager $entityManager,
        private EmailService $service,
        private User $user
    ) {}

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function process(Params $params, Data $data): Result
    {
        $folderId = $data->get('folderId');

        if (!is_string($folderId)) {
            throw new BadRequest("No folder ID.");
        }

        if ($folderId === '') {
            throw new Forbidden("Folder not found.");
        }

        if ($folderId === 'group:') {
            throw new Forbidden("Group folder not found.");
        }

        if (
            $folderId !== Folder::INBOX &&
            $folderId !== Folder::ARCHIVE &&
            !str_starts_with($folderId, 'group:')
        ) {
            /** @var ?Acl $acl */
            $acl = $this->acl;

            if (
                $this->user->isPortal() ||
                $acl === null ||
                !$acl->checkScope(EmailFolder::ENTITY_TYPE, Table::ACTION_READ)
            ) {
                throw new Forbidden("Folder not found.");
            }

            $folder = $this->entityManager
                ->getRDBRepositoryByClass(EmailFolder::class)
                ->where([
                    'assignedUserId' => $this->user->getId(),
                    'id' => $folderId,
                ])
                ->findOne();

            if (!$folder || !$acl->checkEntityRead($folder)) {
                throw new Forbidden("Folder not found.");
            }
        }

        if (str_starts_with($folderId, 'group:')) {
            /** @var ?Acl $acl */
            $acl = $this->acl;

            if ($acl === null || !$acl->checkScope(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)) {
                throw new Forbidden("Group folder not found.");
            }

            $folder = $this->entityManager
                ->getRDBRepositoryByClass(GroupEmailFolder::class)
                ->where([Attribute::ID => substr($folderId, 6)])
                ->findOne();

            if (!$folder || !$acl->checkEntityRead($folder)) {
                throw new Forbidden("Group folder not found.");
            }
        }

        $query = $this->queryBuilder->build($params);

        $selectBuilder = $this->entityManager
            ->getRDBRepositoryByClass(Email::class)
            ->clone($query);

        $hasOrder = $query->getOrder() !== [];
        $isUnbounded = $query->getLimit() === null && $query->getOffset() === null;

        if ($hasOrder && $isUnbounded) {
            $selectBuilder->order([]);
            $hasOrder = false;
        }

        if (!$query->isDistinct() || !$hasOrder) {
            $selectBuilder->select([Attribute::ID]);
        }

        $collection = $selectBuilder
            ->sth()
            ->find();

        $count = 0;

        if ($this->entityManager->getTransactionManager()->isStarted()) {
            foreach ($collection as $email) {
                try {
                    $this->service->moveToFolder($email->getId(), $folderId, $this->user->getId());
                } catch (Exception $e) {
                    if ($e instanceof DeadlockException) {
                        throw $e;
                    }

                    continue;
                }

                $count++;
            }

            return new Result($count);
        }

        /** @var list<string> $buffer */
        $buffer = [];

        foreach ($collection as $email) {
            $buffer[] = $email->getId();

            if (count($buffer) >= self::CHUNK_SIZE) {
                $count += $this->service->moveToFolderIdListWithCount(
                    $buffer,
                    $folderId,
                    $this->user->getId()
                );
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            $count += $this->service->moveToFolderIdListWithCount(
                $buffer,
                $folderId,
                $this->user->getId()
            );
        }

        return new Result($count);
    }
}
