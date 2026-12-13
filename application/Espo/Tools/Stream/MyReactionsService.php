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

namespace Espo\Tools\Stream;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\DeleteBuilder;
use Espo\Tools\UserReaction\NotificationService;

class MyReactionsService
{
    public function __construct(
        private Config $config,
        private EntityManager $entityManager,
        private User $user,
        private WebSocketSubmission $webSocketSubmission,
        private NotificationService $notificationService,
        private Acl $acl,
        private Metadata $metadata,
    ) {}

    /**
     * @throws Forbidden
     */
    public function react(Note $note, string $type): void
    {
        if (!$this->isReactionAllowed($type)) {
            throw new Forbidden("Not allowed reaction '$type'.");
        }

        $this->checkNoteAccess($note);

        if ($note->getType() !== Note::TYPE_POST) {
            throw new Forbidden("Cannot react on non-post note.");
        }

        $this->entityManager->getTransactionManager()->run(function () use ($type, $note): void {
            $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->select([Attribute::ID])
                ->where([Attribute::ID => $this->user->getId()])
                ->forUpdate()
                ->findOne();

            $repository = $this->entityManager->getRDBRepositoryByClass(UserReaction::class);

            $existingCollection = $repository
                ->select([Attribute::ID, 'type'])
                ->where([
                    'userId' => $this->user->getId(),
                    'parentType' => Note::ENTITY_TYPE,
                    'parentId' => $note->getId(),
                ])
                ->order(Attribute::ID)
                ->forUpdate()
                ->find();

            /** @var list<UserReaction> $existing */
            $existing = [];

            foreach ($existingCollection as $row) {
                $existing[] = $row;
            }

            if (count($existing) === 1 && $existing[0]->getType() === $type) {
                return;
            }

            $this->deleteAll($note);
            $this->notificationService->removeNoteUnread($note, $this->user);

            $reaction = $repository->getNew();

            $reaction
                ->setParent($note)
                ->setUser($this->user)
                ->setType($type);

            $this->entityManager->saveEntity($reaction);

            $this->notificationService->notifyNote($note, $type);
            $this->webSocketSubmit($note);
        });
    }

    /**
     * @throws Forbidden
     */
    public function unReact(Note $note, string $type): void
    {
        $this->checkNoteAccess($note);

        if ($note->getType() !== Note::TYPE_POST) {
            throw new Forbidden("Cannot un-react on non-post note.");
        }

        if ($type === '') {
            return;
        }

        $this->entityManager->getTransactionManager()->run(function () use ($note, $type): void {
            $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->select([Attribute::ID])
                ->where([Attribute::ID => $this->user->getId()])
                ->forUpdate()
                ->findOne();

            $repository = $this->entityManager->getRDBRepositoryByClass(UserReaction::class);

            $reaction = $repository
                ->select([Attribute::ID, 'type'])
                ->where([
                    'userId' => $this->user->getId(),
                    'parentType' => $note->getEntityType(),
                    'parentId' => $note->getId(),
                    'type' => $type,
                ])
                ->order(Attribute::ID)
                ->forUpdate()
                ->findOne();

            if (!$reaction) {
                return;
            }

            $this->notificationService->removeNoteUnread($note, $this->user, $type);

            $this->entityManager->removeEntity($reaction);

            $this->webSocketSubmit($note);
        });
    }

    /**
     * @throws Forbidden
     */
    private function checkNoteAccess(Note $note): void
    {
        if ($this->user->isPortal() && $note->isInternal()) {
            throw new Forbidden("No read access to internal note.");
        }

        if (!$this->acl->checkEntityRead($note)) {
            throw new Forbidden("No read access to note.");
        }

        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList(Note::ENTITY_TYPE);

        if (
            !$this->acl->checkField(Note::ENTITY_TYPE, Note::FIELD_POST) ||
            in_array(Note::FIELD_POST, $forbiddenAttributeList, true)
        ) {
            throw new Forbidden("No read access to note post.");
        }

        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();
        $hasRelatedType = $relatedType !== null && $relatedType !== '';
        $hasRelatedId = $relatedId !== null && $relatedId !== '';

        if ($hasRelatedType !== $hasRelatedId) {
            throw new Forbidden("Invalid note related entity.");
        }

        if ($hasRelatedType && $hasRelatedId) {
            if (!$this->entityManager->hasRepository($relatedType)) {
                throw new Forbidden("No related entity access.");
            }

            $related = $this->entityManager->getEntityById($relatedType, $relatedId);

            if (!$related || !$this->acl->tryCheck($related, Table::ACTION_READ)) {
                throw new Forbidden("No related entity access.");
            }
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $hasParentType = $parentType !== null && $parentType !== '';
        $hasParentId = $parentId !== null && $parentId !== '';

        if ($hasParentType !== $hasParentId) {
            throw new Forbidden("Invalid note parent.");
        }

        if ($hasParentType && $hasParentId) {
            if (
                !$this->metadata->get(['scopes', $parentType, 'stream']) ||
                !$this->entityManager->hasRepository($parentType)
            ) {
                throw new Forbidden("No parent stream access.");
            }

            $parent = $this->entityManager->getEntityById($parentType, $parentId);

            if (
                !$parent ||
                !$this->acl->tryCheck($parent, Table::ACTION_READ) ||
                !$this->acl->tryCheck($parent, Table::ACTION_STREAM)
            ) {
                throw new Forbidden("No parent access.");
            }
        }
    }

    private function isReactionAllowed(string $type): bool
    {
        if ($type === '') {
            return false;
        }

        $allowedReactions = $this->config->get('availableReactions');

        if (!is_array($allowedReactions)) {
            return false;
        }

        return in_array($type, $allowedReactions, true);
    }

    private function deleteAll(Note $note): void
    {
        $deleteQuery = DeleteBuilder::create()
            ->from(UserReaction::ENTITY_TYPE)
            ->where([
                'userId' => $this->user->getId(),
                'parentType' => Note::ENTITY_TYPE,
                'parentId' => $note->getId(),
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($deleteQuery);
    }

    private function webSocketSubmit(Note $note): void
    {
        if ($note->isInternal()) {
            return;
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $noteId = $note->getId();

        $emit = function () use ($parentType, $parentId, $noteId): void {
            if ($parentType && $parentId) {
                $topic = "streamUpdate.$parentType.$parentId";

                $this->webSocketSubmission->submit($topic, null, ['noteId' => $noteId]);
            }

            $topicUpdate = "recordUpdate.Note.{$noteId}";

            $this->webSocketSubmission->submit($topicUpdate);
        };

        $transactionManager = $this->entityManager->getTransactionManager();

        if ($transactionManager->isStarted()) {
            $transactionManager->addAfterCommitCallback($emit);

            return;
        }

        $emit();
    }
}
