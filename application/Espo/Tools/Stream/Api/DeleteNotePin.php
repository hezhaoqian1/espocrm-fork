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
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\EntityManager;

/**
 * @noinspection PhpUnused
 */
class DeleteNotePin implements Action
{
    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
        private User $user,
    ) {}

    /**
     * @inheritDoc
     */
    public function process(Request $request): Response
    {
        if ($this->user->isPortal()) {
            throw new Forbidden("Portal users cannot unpin notes.");
        }

        $id = $request->getRouteParam('id');

        if ($id === null || trim($id) === '') {
            throw new BadRequest();
        }

        try {
            if (!$this->acl->checkScope(Note::ENTITY_TYPE, Table::ACTION_READ)) {
                throw new Forbidden("No read access.");
            }
        } catch (NotImplemented) {
            throw new Forbidden("No read access.");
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
            throw new NotFound();
        }

        try {
            if (!$this->acl->checkEntityRead($note)) {
                throw new Forbidden("No read access.");
            }
        } catch (NotImplemented) {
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

        if (
            $parentType === null ||
            $parentType === '' ||
            $parentId === null ||
            $parentId === ''
        ) {
            throw new Forbidden("No parent.");
        }

        if ($parentType === User::ENTITY_TYPE) {
            throw new Forbidden("Cannot unpin user stream note.");
        }

        if (!$this->entityManager->hasRepository($parentType)) {
            throw new Forbidden("Parent repository not found.");
        }

        $parent = $this->entityManager->getEntityById($parentType, $parentId);

        if (!$parent) {
            throw new Forbidden("Parent not found.");
        }

        try {
            if (
                !$this->acl->checkEntityRead($parent) ||
                !$this->acl->checkEntityStream($parent) ||
                !$this->acl->checkEntityEdit($parent)
            ) {
                throw new Forbidden("No parent edit access.");
            }
        } catch (NotImplemented) {
            throw new Forbidden("No parent edit access.");
        }
    }
}
