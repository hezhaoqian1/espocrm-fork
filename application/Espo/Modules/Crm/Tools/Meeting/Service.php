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

namespace Espo\Modules\Crm\Tools\Meeting;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\HookManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use LogicException;

class Service
{
    private const string NOTE_TYPE_EVENT_CONFIRMATION = 'EventConfirmation';
    private const int MASS_SET_BATCH_SIZE = 200;

    public function __construct(
        private User $user,
        private EntityManager $entityManager,
        private HookManager $hookManager,
        private Acl $acl,
        private Metadata $metadata
    ) {}

    /**
     * Set an acceptance for a current user.
     *
     * @throws BadRequest
     * @throws NotFound
     * @throws Forbidden
     */
    public function setAcceptance(string $entityType, string $id, string $status): void
    {
        /** @var string[] $statusList */
        $statusList = $this->entityManager
            ->getDefs()
            ->getEntity($entityType)
            ->getField('acceptanceStatus')
            ->getParam('options') ?? [];

        if (!in_array($status, $statusList) || $status === Meeting::ATTENDEE_STATUS_NONE) {
            throw new BadRequest("Acceptance status not allowed.");
        }

        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$entity instanceof CoreEntity) {
            throw new LogicException();
        }

        if (!$entity->hasLinkMultipleId(Meeting::LINK_USERS, $this->user->getId())) {
            throw new Forbidden();
        }

        $currentStatus = $this->entityManager
            ->getRDBRepository($entityType)
            ->getRelation($entity, Meeting::LINK_USERS)
            ->getColumn($this->user, 'status');

        if ($currentStatus === $status) {
            return;
        }

        $this->entityManager
            ->getRDBRepository($entityType)
            ->getRelation($entity, Meeting::LINK_USERS)
            ->updateColumnsById($this->user->getId(), ['status' => $status]);

        if ($this->metadata->get(['scopes', $entityType, 'stream'])) {
            $this->createEventConfirmationNote($entity, $status);
        }

        $actionData = [
            'eventName' => $entity->get(Field::NAME),
            'eventType' => $entity->getEntityType(),
            'eventId' => $entity->getId(),
            'dateStart' => $entity->get(Meeting::FIELD_DATE_START),
            'status' => $status,
            'link' => 'users',
            'inviteeType' => User::ENTITY_TYPE,
            'inviteeId' => $this->user->getId(),
        ];

        $this->hookManager->process($entityType, 'afterConfirmation', $entity, [], $actionData);
    }

    private function createEventConfirmationNote(CoreEntity $entity, string $status): void
    {
        $options = ['createdById' => $this->user->getId()];

        $style = $this->metadata
            ->get(['entityDefs', $entity->getEntityType(), 'fields', 'acceptanceStatus', 'style', $status]);

        $this->entityManager->createEntity(Note::ENTITY_TYPE, [
            'type' => self::NOTE_TYPE_EVENT_CONFIRMATION,
            'parentId' => $entity->getId(),
            'parentType' => $entity->getEntityType(),
            'relatedId' => $this->user->getId(),
            'relatedType' => $this->user->getEntityType(),
            'data' => [
                'status' => $status,
                'style' => $style,
            ],
        ], $options);
    }

    /**
     * @param string[] $ids
     * @throws Forbidden
     */
    public function massSetHeld(string $entityType, array $ids): void
    {
        $this->massSetStatus($entityType, $ids, Meeting::STATUS_HELD);
    }

    /**
     * @param string[] $ids
     * @throws Forbidden
     */
    public function massSetNotHeld(string $entityType, array $ids): void
    {
        $this->massSetStatus($entityType, $ids, Meeting::STATUS_NOT_HELD);
    }

    /**
     * @param array<mixed> $ids
     * @throws Forbidden
     */
    private function massSetStatus(string $entityType, array $ids, string $status): void
    {
        if (!$this->acl->checkScope($entityType, Acl\Table::ACTION_EDIT)) {
            throw new Forbidden();
        }

        if (!$this->acl->checkField($entityType, Meeting::FIELD_STATUS, Acl\Table::ACTION_EDIT)) {
            throw new Forbidden("No edit access to 'status' field.");
        }

        if ($ids === []) {
            return;
        }

        $repository = $this->entityManager->getRDBRepository($entityType);

        foreach (array_chunk($ids, self::MASS_SET_BATCH_SIZE) as $idChunk) {
            $uniqueIds = [];
            $seenMap = [];

            foreach ($idChunk as $id) {
                if (!is_string($id) || $id === '') {
                    continue;
                }

                $key = "\0" . $id;

                if (isset($seenMap[$key])) {
                    continue;
                }

                $seenMap[$key] = true;
                $uniqueIds[] = $id;
            }

            if ($uniqueIds === []) {
                continue;
            }

            $collection = $repository
                ->where([
                    Attribute::ID => $uniqueIds,
                ])
                ->find();

            /** @var array<string, Entity> $entityMap */
            $entityMap = [];
            $returnedCount = 0;
            $unmatchedReturnedCount = 0;
            $hasNonPrintableAsciiReturned = false;
            /** @var array<string, true> $returnedFoldedSet */
            $returnedFoldedSet = [];
            /** @var array<string, true> $returnedTrimmedSet */
            $returnedTrimmedSet = [];

            foreach ($collection as $entity) {
                $canonicalId = $entity->getId();
                $exactKey = "\0" . $canonicalId;
                $entityMap[$exactKey] = $entity;
                $returnedCount++;

                if (!isset($seenMap[$exactKey])) {
                    $unmatchedReturnedCount++;
                }

                if (!$hasNonPrintableAsciiReturned && preg_match('/[^\x20-\x7E]/', $canonicalId) === 1) {
                    $hasNonPrintableAsciiReturned = true;
                }

                $returnedFoldedSet["\0" . mb_strtolower($canonicalId, 'UTF-8')] = true;
                $returnedTrimmedSet["\0" . mb_strtolower(rtrim($canonicalId, ' '), 'UTF-8')] = true;
            }

            /** @var array<string, true> $fallbackChecked */
            $fallbackChecked = [];

            foreach ($idChunk as $id) {
                if (!is_string($id) || $id === '') {
                    continue;
                }

                $idKey = "\0" . $id;
                $entity = $entityMap[$idKey] ?? null;

                if (
                    $entity === null &&
                    $returnedCount > 0 &&
                    !isset($fallbackChecked[$idKey]) &&
                    (
                        $unmatchedReturnedCount > 0 ||
                        $hasNonPrintableAsciiReturned ||
                        preg_match('/[^\x20-\x7E]/', $id) === 1 ||
                        isset($returnedFoldedSet["\0" . mb_strtolower($id, 'UTF-8')]) ||
                        isset($returnedTrimmedSet["\0" . mb_strtolower(rtrim($id, ' '), 'UTF-8')])
                    )
                ) {
                    $fallbackChecked[$idKey] = true;
                    $fallbackEntity = $this->entityManager->getEntityById($entityType, $id);

                    if ($fallbackEntity instanceof Entity) {
                        $entityMap[$idKey] = $fallbackEntity;
                        $entity = $fallbackEntity;
                    }
                }

                if (!$entity) {
                    continue;
                }

                if (!$this->acl->checkEntityEdit($entity)) {
                    continue;
                }

                $entity->set(Meeting::FIELD_STATUS, $status);

                $this->entityManager->saveEntity($entity);
            }
        }
    }

    /**
     * Get all attendees.
     *
     * @throws Forbidden
     * @throws NotFound
     * @return RecordCollection<Entity>
     */
    public function getAttendees(string $entityType, string $id): RecordCollection
    {
        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!in_array($entityType, [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE])) {
            throw new LogicException();
        }

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->checkEntityRead($entity)) {
            throw new Forbidden();
        }

        $linkList = [
            Meeting::LINK_USERS,
            Meeting::LINK_CONTACTS,
            Meeting::LINK_LEADS,
        ];

        $linkList = array_filter($linkList, function ($item) use ($entityType) {
            return $this->acl->checkField($item, $entityType);
        });

        $linkList = array_values($linkList);

        $list = [];

        foreach ($linkList as $link) {
            $itemCollection = $this->entityManager
                ->getRDBRepository($entityType)
                ->getRelation($entity, $link)
                ->select([
                    Attribute::ID,
                    Field::NAME,
                    'acceptanceStatus',
                    Field::EMAIL_ADDRESS,
                ])
                ->order(Field::NAME)
                ->find();

            $list = array_merge($list, [...$itemCollection]);
        }

        /** @var Collection<Entity> $collection */
        $collection = $this->entityManager->getCollectionFactory()->create(null, $list);

        foreach ($collection as $e) {
            if (
                $this->acl->checkEntityRead($e) &&
                $this->acl->checkField($e->getEntityType(), Field::EMAIL_ADDRESS)
            ) {
                continue;
            }

            if (!$e->get(Field::EMAIL_ADDRESS)) {
                continue;
            }

            $e->set(Field::EMAIL_ADDRESS, 'dummy@dummy.dummy');
        }

        return RecordCollection::create($collection);
    }
}
