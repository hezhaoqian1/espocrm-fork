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
use Espo\Core\Exceptions\Error\Body;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;

/**
 * @noinspection PhpUnused
 */
class PostNotePin implements Action
{
    private const PINNED_MAX_COUNT = 5;

    public function __construct(
        private Config $config,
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

        $this->checkCanBePinned($note);
        $this->checkParent($note);
        $this->checkPinnedCount($note);

        $note->setIsPinned(true);
        $this->entityManager->saveEntity($note);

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
    private function checkPinnedCount(Note $entity): void
    {
        $maxCount = $this->config->get('notePinnedMaxCount') ?? self::PINNED_MAX_COUNT;

        $where = [
            'parentId' => $entity->getParentId(),
            'parentType' => $entity->getParentType(),
            'isPinned' => true,
        ];

        if ($this->user->isPortal()) {
            $where[Note::FIELD_IS_INTERNAL] = false;
        }

        $count = $this->entityManager
            ->getRDBRepositoryByClass(Note::class)
            ->where($where)
            ->count();

        if ($count < $maxCount) {
            return;
        }

        throw Forbidden::createWithBody(
            'Pinned notes max count exceeded.',
            Body::create()->withMessageTranslation('pinnedMaxCountExceeded', 'Note', ['count' => (string) $count])
        );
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

    /**
     * @throws Forbidden
     */
    private function checkCanBePinned(Note $note): void
    {
        if (!$this->isEditableType($note)) {
            throw new Forbidden("Cannot pin note.");
        }
    }

    private function isEditableType(Note $entity): bool
    {
        return in_array($entity->getType(), [
            Note::TYPE_POST,
            Note::TYPE_EMAIL_RECEIVED,
            Note::TYPE_EMAIL_SENT,
        ]);
    }
}
