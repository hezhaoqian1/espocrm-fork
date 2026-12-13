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

namespace Espo\Tools\Stream\Api;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;

/**
 * @noinspection PhpUnused
 */
class DeleteNotePin implements Action
{
    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
        private Metadata $metadata,
        private User $user,
    ) {}

    /**
     * @inheritDoc
     */
    public function process(Request $request): Response
    {
        $id = $request->getRouteParam('id');

        if (!$id) {
            throw new BadRequest();
        }

        $note = $this->getNote($id);

        $this->checkParent($note);

        if ($note->isPinned()) {
            $note->setIsPinned(false);
            $this->entityManager->saveEntity($note);
        }

        return ResponseComposer::json(true);
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function getNote(string $id): Note
    {
        $note = $this->entityManager->getRDBRepositoryByClass(Note::class)->getById($id);

        if (!$note) {
            if (!$this->user->isEffectiveAdmin()) {
                throw new Forbidden("No read access.");
            }

            throw new NotFound();
        }

        $parentType = $note->getParentType();

        if (
            $parentType &&
            !$this->user->isEffectiveAdmin() &&
            !$this->isValidParentType($parentType)
        ) {
            throw new Forbidden("No read access.");
        }

        if (!$this->acl->checkEntityRead($note)) {
            throw new Forbidden("No read access.");
        }

        return $note;
    }

    /**
     * @throws Forbidden
     */
    private function checkParent(Note $note): void
    {
        $parentType = $note->getParentType();
        $parentId = $note->getParentId();

        if (!$parentType || !$parentId) {
            throw new Forbidden("No parent.");
        }

        if (!$this->metadata->get(['scopes', $parentType, 'stream'])) {
            throw new Forbidden("No parent stream.");
        }

        if (
            !$this->entityManager->hasRepository($parentType) ||
            !$this->entityManager->getRepository($parentType) instanceof RDBRepository
        ) {
            throw new Forbidden("Parent not found.");
        }

        $parent = $note->getParent() ?? $this->entityManager->getEntityById($parentType, $parentId);

        if (!$parent) {
            throw new Forbidden("Parent not found.");
        }

        if (!$this->acl->tryCheck($parent, Table::ACTION_EDIT)) {
            throw new Forbidden("No parent edit access.");
        }

        if (!$this->acl->tryCheck($parent, Table::ACTION_STREAM)) {
            throw new Forbidden("No parent stream access.");
        }
    }

    private function isValidParentType(string $parentType): bool
    {
        return (bool) $this->metadata->get(['scopes', $parentType, 'stream']) &&
            $this->entityManager->hasRepository($parentType) &&
            $this->entityManager->getRepository($parentType) instanceof RDBRepository;
    }
}
