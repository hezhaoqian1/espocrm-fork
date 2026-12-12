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

namespace Espo\Modules\Crm\Classes\AssignmentNotificators;

use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Field\LinkParent;
use Espo\Core\Name\Field;
use Espo\Core\Notification\AssignmentNotificator;
use Espo\Core\Notification\AssignmentNotificator\Params;
use Espo\Core\Notification\DefaultAssignmentNotificator;
use Espo\Core\Notification\UserEnabledChecker;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting as MeetingEntity;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * @implements AssignmentNotificator<MeetingEntity|Call>
 */
class Meeting implements AssignmentNotificator
{
    private const ATTR_USERS_IDS = 'usersIds';
    private const NOTIFICATION_TYPE_EVENT_ATTENDEE = 'EventAttendee';

    public function __construct(
        private DefaultAssignmentNotificator $defaultAssignmentNotificator,
        private UserEnabledChecker $userEnabledChecker,
        private EntityManager $entityManager,
        private User $user,
        private Metadata $metadata,
        private ?AclManager $aclManager = null,
        private ?Config $config = null,
    ) {}

    public function process(Entity $entity, Params $params): void
    {
        // Default assignment notifications not needed if stream is enabled.
        if (!$this->hasStream($entity->getEntityType())) {
            $this->defaultAssignmentNotificator->process($entity, $params);
        }

        if ($entity->getStatus() !== MeetingEntity::STATUS_PLANNED) {
            return;
        }

        if (!$entity->isAttributeChanged(self::ATTR_USERS_IDS)) {
            return;
        }

        /** @var string[] $prevIds */
        $prevIds = $entity->getFetched(self::ATTR_USERS_IDS) ?? [];
        $ids = $entity->getUsers()->getIdList();

        $newIds = array_filter($ids, fn ($id) => !in_array($id, $prevIds));

        $assignedUser = $entity->getAssignedUser();

        if ($assignedUser) {
            $newIds = array_filter($newIds, fn($id) => $id !== $assignedUser->getId());
        }

        $newIds = array_values($newIds);

        foreach ($newIds as $id) {
            $this->processForUser($entity, $id, $params);
        }
    }

    private function processForUser(MeetingEntity|Call $entity, string $userId, Params $params): void
    {
        if (!$this->userEnabledChecker->checkAssignment($entity->getEntityType(), $userId)) {
            return;
        }

        $createdBy = $entity->getCreatedBy();
        $modifiedBy = $entity->getModifiedBy();

        $isSelfAssignment = $entity->isNew() ?
            $createdBy && $userId ===  $createdBy->getId() :
            $modifiedBy && $userId === $modifiedBy->getId();

        if ($isSelfAssignment) {
            return;
        }

        $targetUser = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->getById($userId);

        if (!$targetUser || !$targetUser->isActive() || $targetUser->isPortal()) {
            return;
        }

        if ($this->aclManager && !$this->canReadEntity($targetUser, $entity)) {
            return;
        }

        $data = [
            'entityType' => $entity->getEntityType(),
            'entityId' => $entity->getId(),
            'isNew' => $entity->isNew(),
        ];

        if (!$this->aclManager || $this->canReadEntityName($targetUser, $entity)) {
            $data['entityName'] = $entity->getName();
        }

        $canReadActorRecord = !$this->aclManager ||
            $this->user->isSystem() ||
            $this->canReadEntity($targetUser, $this->user);

        if ($canReadActorRecord) {
            $data['userId'] = $this->user->getId();

            if (
                !$this->aclManager ||
                $this->user->isSystem() ||
                $this->canReadEntityName($targetUser, $this->user)
            ) {
                $data['userName'] = $this->user->getName();
            }
        }

        $notification = $this->entityManager->getRDBRepositoryByClass(Notification::class)->getNew();

        $notification
            ->setType(self::NOTIFICATION_TYPE_EVENT_ATTENDEE)
            ->setUserId($userId)
            ->setRelated(LinkParent::fromEntity($entity))
            // Needed for notification grouping.
            ->setRelatedParent(LinkParent::fromEntity($entity))
            ->setData($data)
            ->setActionId($params->getActionId());

        $this->entityManager->saveEntity($notification);
    }

    private function hasStream(string $entityType): bool
    {
        return (bool) $this->metadata->get(['scopes', $entityType, 'stream']);
    }

    private function canReadEntity(User $user, Entity $entity): bool
    {
        if (!$this->aclManager) {
            return true;
        }

        $entityType = $entity->getEntityType();

        try {
            if (!$this->aclManager->checkScope($user, $entityType, Table::ACTION_READ)) {
                return false;
            }
        } catch (AclNotImplemented) {
            return false;
        }

        return $this->aclManager->tryCheck($user, $entity, Table::ACTION_READ);
    }

    private function canReadEntityName(User $user, Entity $entity): bool
    {
        if (!$this->aclManager) {
            return true;
        }

        $entityType = $entity->getEntityType();

        try {
            if (!$this->aclManager->checkScope($user, $entityType, Table::ACTION_READ)) {
                return false;
            }
        } catch (AclNotImplemented) {
            return false;
        }

        $forbiddenFields = $this->aclManager->getScopeForbiddenFieldList($user, $entityType, Table::ACTION_READ);
        $forbiddenAttrs = $this->aclManager->getScopeForbiddenAttributeList($user, $entityType, Table::ACTION_READ);
        $forbiddenLinks = $this->aclManager->getScopeForbiddenLinkList($user, $entityType, Table::ACTION_READ);

        if (
            !$this->aclManager->checkField($user, $entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        if (
            $this->metadata->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === 'personName' ||
            $entityType === User::ENTITY_TYPE
        ) {
            $requiredParts = ['firstName', 'lastName'];
            $personNameFormat = $this->config?->get('personNameFormat');

            if (!in_array($personNameFormat, ['firstLast', 'lastFirst'], true)) {
                $requiredParts[] = 'middleName';
            }

            foreach ($requiredParts as $part) {
                if (
                    !$this->aclManager->checkField($user, $entityType, $part, Table::ACTION_READ) ||
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }
        }

        $dependees = [];
        $metaDependees = $this->metadata->get(['entityDefs', $entityType, 'fields', Field::NAME, 'dependeeAttributeList']);

        if (is_array($metaDependees)) {
            foreach ($metaDependees as $dep) {
                if (is_string($dep) && $dep !== '') {
                    $dependees[$dep] = true;
                }
            }
        }

        $defs = $this->entityManager->getDefs();

        if ($defs->hasEntity($entityType)) {
            $entityDefs = $defs->getEntity($entityType);

            if ($entityDefs->hasAttribute(Field::NAME)) {
                $depList = $entityDefs->getAttribute(Field::NAME)->getParam(AttributeParam::DEPENDEE_ATTRIBUTE_LIST);

                if (is_array($depList)) {
                    foreach ($depList as $dep) {
                        if (is_string($dep) && $dep !== '') {
                            $dependees[$dep] = true;
                        }
                    }
                }
            }
        }

        if ($entityType === User::ENTITY_TYPE) {
            $dependees['userName'] = true;
        }

        foreach (array_keys($dependees) as $dep) {
            if (
                !$this->aclManager->checkField($user, $entityType, $dep, Table::ACTION_READ) ||
                in_array($dep, $forbiddenFields, true) ||
                in_array($dep, $forbiddenAttrs, true)
            ) {
                return false;
            }

            if ($dep === 'emailAddress') {
                if (
                    in_array('emailAddressData', $forbiddenFields, true) ||
                    in_array('emailAddressData', $forbiddenAttrs, true) ||
                    in_array('emailAddresses', $forbiddenFields, true) ||
                    in_array('emailAddresses', $forbiddenAttrs, true) ||
                    in_array('emailAddresses', $forbiddenLinks, true)
                ) {
                    return false;
                }
            }

            if ($dep === 'phoneNumber') {
                if (
                    in_array('phoneNumberData', $forbiddenFields, true) ||
                    in_array('phoneNumberData', $forbiddenAttrs, true) ||
                    in_array('phoneNumbers', $forbiddenFields, true) ||
                    in_array('phoneNumbers', $forbiddenAttrs, true) ||
                    in_array('phoneNumbers', $forbiddenLinks, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }
}
