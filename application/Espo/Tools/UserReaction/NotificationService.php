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

namespace Espo\Tools\UserReaction;

use Espo\Core\Field\LinkParent;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\Notification\AccessChecker as NotificationAccessChecker;
use Espo\Tools\Stream\Service;

class NotificationService
{
    /** @var array<string, ?Preferences>  */
    private array $preferencesMap = [];

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private Service $streamService,
        private NotificationAccessChecker $accessChecker,
    ) {}

    public function notifyNote(Note $note, string $type): void
    {
        $recipientId = $note->getCreatedById();

        if (!$recipientId || $recipientId === $this->user->getId()) {
            return;
        }

        $recipient = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->getById($recipientId);

        if (
            !$recipient ||
            !$recipient->isActive() ||
            (bool) $recipient->get('deleted') ||
            $recipient->isSystem() ||
            $recipient->isApi()
        ) {
            return;
        }

        if (!$this->isEnabledForUser($recipientId)) {
            return;
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $hasParentType = $parentType !== null && $parentType !== '';
        $hasParentId = $parentId !== null && $parentId !== '';

        if ($hasParentType !== $hasParentId) {
            return;
        }

        $parent = null;
        $canReadParentName = false;
        $canReadActorName = false;
        $canReadActorRecord = false;

        try {
            if (!$this->accessChecker->checkNote($recipient, $note)) {
                return;
            }

            $noteForbiddenAttributes = $this->accessChecker->getScopeForbiddenAttributeList(
                $recipient,
                Note::ENTITY_TYPE,
            );

            if (
                !$this->accessChecker->checkFieldRead($recipient, Note::ENTITY_TYPE, Note::FIELD_POST) ||
                in_array(Note::FIELD_POST, $noteForbiddenAttributes, true)
            ) {
                return;
            }

            if ($hasParentType && $hasParentId) {
                $parent = $this->accessChecker->getLoadedEntity($parentType, $parentId)
                    ?? $this->entityManager->getEntityById($parentType, $parentId);

                if (!$parent) {
                    return;
                }

                if (
                    !$this->isEnabledForUserForNotFollowed($recipientId) &&
                    !$this->streamService->checkIsFollowed($parent, $recipientId)
                ) {
                    return;
                }

                $parentForbiddenAttributes = $this->accessChecker->getScopeForbiddenAttributeList(
                    $recipient,
                    $parentType,
                );

                $canReadParentName =
                    $this->accessChecker->checkEntityNameRead($recipient, $parentType) &&
                    !in_array(Field::NAME, $parentForbiddenAttributes, true);
            }

            $canReadActorName = $this->accessChecker->checkActorUserNameRead(
                $recipient,
                $this->user->getId(),
            );
            $canReadActorRecord = $canReadActorName ||
                $this->accessChecker->checkActorUserRecordRead(
                    $recipient,
                    $this->user->getId(),
                );
        } finally {
            $this->accessChecker->clearCache();
        }

        $notification = $this->entityManager->getRDBRepositoryByClass(Notification::class)->getNew();

        $data = [
            'type' => $type,
        ];

        if ($canReadActorRecord) {
            $data['userId'] = $this->user->getId();

            if ($canReadActorName) {
                $data['userName'] = $this->user->getName();
            }
        }

        $notification
            ->setType(Notification::TYPE_USER_REACTION)
            ->setUserId($recipientId)
            ->setRelated(LinkParent::fromEntity($note));

        if ($parent instanceof Entity) {
            $notification->setRelatedParent($parent);

            if ($canReadParentName) {
                $data['entityName'] = $parent->get(Field::NAME);
            }
        }

        $notification->setData($data);

        $this->entityManager->saveEntity($notification);
    }

    private function isEnabledForUser(string $recipientId): bool
    {
        $recipientPreferences = $this->getPreferences($recipientId);

        return $recipientPreferences && $recipientPreferences->get('reactionNotifications');
    }

    private function isEnabledForUserForNotFollowed(string $recipientId): bool
    {
        $recipientPreferences = $this->getPreferences($recipientId);

        return $recipientPreferences && $recipientPreferences->get('reactionNotificationsNotFollowed');
    }

    public function removeNoteUnread(Note $note, User $user, ?string $type = null): void
    {
        $notifications = $this->entityManager
            ->getRDBRepositoryByClass(Notification::class)
            ->where([
                'read' => false,
                'createdById' => $user->getId(),
                'type' => Notification::TYPE_USER_REACTION,
                'relatedId' => $note->getId(),
                'relatedType' => $note->getEntityType(),
            ])
            ->find();

        foreach ($notifications as $notification) {
            if ($type && $notification->getData()?->type !== $type) {
                continue;
            }

            $this->entityManager->removeEntity($notification);
        }
    }

    private function getPreferences(string $id): ?Preferences
    {
        if (!array_key_exists($id, $this->preferencesMap)) {
            $this->preferencesMap[$id] = $this->entityManager->getRepositoryByClass(Preferences::class)->getById($id);
        }

        return $this->preferencesMap[$id];
    }
}
