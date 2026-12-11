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

namespace Espo\Core\Notification;

use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Field\LinkParent;
use Espo\Core\Name\Field;
use Espo\Core\Notification\AssignmentNotificator\Params;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * @implements AssignmentNotificator<Entity>
 */
class DefaultAssignmentNotificator implements AssignmentNotificator
{
    public const OPTION_FORCE_ASSIGNED_USER = 'forceAssignedUser';

    private const FIELD_ASSIGNED_USERS = Field::ASSIGNED_USERS;
    private const ATTR_ASSIGNED_USER_ID = 'assignedUserId';

    public function __construct(
        protected User $user,
        protected EntityManager $entityManager,
        protected UserEnabledChecker $userChecker,
        private ?AclManager $aclManager = null,
        private ?Metadata $metadata = null,
        private ?Config $config = null,
    ) {}

    public function process(Entity $entity, Params $params): void
    {
        if (!$entity instanceof CoreEntity) {
            return;
        }

        if (
            $entity->hasLinkMultipleField(self::FIELD_ASSIGNED_USERS) &&
            !$params->getOption(self::OPTION_FORCE_ASSIGNED_USER)
        ) {
            $userIds = $entity->getLinkMultipleIdList(self::FIELD_ASSIGNED_USERS);
            /** @var string[] $fetchedIds */
            $fetchedIds = $entity->getFetched(self::FIELD_ASSIGNED_USERS . 'Ids') ?? [];

            foreach ($userIds as $userId) {
                if (in_array($userId, $fetchedIds)) {
                    continue;
                }

                $this->processForUser($entity, $userId);
            }

            return;
        }

        if (!$entity->get(self::ATTR_ASSIGNED_USER_ID)) {
            return;
        }

        if (!$entity->isAttributeChanged(self::ATTR_ASSIGNED_USER_ID)) {
            return;
        }

        $assignedUserId = $entity->get(self::ATTR_ASSIGNED_USER_ID);

        $this->processForUser($entity, $assignedUserId);
    }

    protected function processForUser(Entity $entity, string $assignedUserId): void
    {
        if (!$this->userChecker->checkAssignment($entity->getEntityType(), $assignedUserId)) {
            return;
        }

        if ($entity->hasAttribute('createdById') && $entity->hasAttribute('modifiedById')) {
            $isSelfAssignment = $entity->isNew() ?
                $assignedUserId === $entity->get('createdById') :
                $assignedUserId === $entity->get('modifiedById');

            if ($isSelfAssignment) {
                return;
            }
        }

        $isSelfAssignment = $assignedUserId === $this->user->getId();

        if ($isSelfAssignment) {
            return;
        }

        $assignedUser = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->getById($assignedUserId);

        if (!$assignedUser || !$assignedUser->isActive() || $assignedUser->isPortal()) {
            return;
        }

        if ($this->aclManager && !$this->canReadEntity($assignedUser, $entity)) {
            return;
        }

        $data = [
            'entityType' => $entity->getEntityType(),
            'entityId' => $entity->getId(),
            'isNew' => $entity->isNew(),
        ];

        if (!$this->aclManager || $this->canReadEntityName($assignedUser, $entity)) {
            $data['relatedName'] = $entity->get(Field::NAME);
        }

        $canReadActorRecord = !$this->aclManager ||
            $this->user->isSystem() ||
            $this->canReadEntity($assignedUser, $this->user);

        if ($canReadActorRecord) {
            $data['userId'] = $this->user->getId();

            if (
                !$this->aclManager ||
                $this->user->isSystem() ||
                $this->canReadEntityName($assignedUser, $this->user)
            ) {
                $data['userName'] = $this->user->getName();
            }
        }

        $notification = $this->entityManager->getRDBRepositoryByClass(Notification::class)->getNew();

        $notification
            ->setType(Notification::TYPE_ASSIGN)
            ->setUserId($assignedUserId)
            ->setData($data)
            ->setRelated(LinkParent::fromEntity($entity));

        $this->entityManager->saveEntity($notification);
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

        if ($entityType === Email::ENTITY_TYPE) {
            if (
                !$this->aclManager->checkField($user, $entityType, 'subject', Table::ACTION_READ) ||
                in_array('subject', $forbiddenFields, true) ||
                in_array('subject', $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        if (
            $this->metadata?->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === 'personName' ||
            $entityType === User::ENTITY_TYPE ||
            $entityType === 'Lead' ||
            $entityType === 'Contact'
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
        $metaDependees = $this->metadata?->get(['entityDefs', $entityType, 'fields', Field::NAME, 'dependeeAttributeList']);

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

        if ($entityType === 'Lead') {
            $dependees['emailAddress'] = true;
            $dependees['phoneNumber'] = true;
            $dependees['accountName'] = true;
        } elseif ($entityType === User::ENTITY_TYPE) {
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
