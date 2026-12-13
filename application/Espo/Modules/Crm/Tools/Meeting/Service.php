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
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\HookManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\ORM\BaseEntity;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\ValidationException;
use Espo\ORM\Name\Attribute;
use LogicException;

class Service
{
    public const int MASS_SET_MAX_COUNT = 200;

    private const string NOTE_TYPE_EVENT_CONFIRMATION = 'EventConfirmation';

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
        if (!$this->canCheckScope($entityType, Table::ACTION_READ)) {
            throw new Forbidden();
        }

        $id = trim($id);

        if ($id === '') {
            throw new BadRequest("No id.");
        }

        /** @var mixed $rawStatusList */
        $rawStatusList = $this->entityManager
            ->getDefs()
            ->tryGetEntity($entityType)
            ?->tryGetField('acceptanceStatus')
            ?->getParam('options');

        $statusList = is_array($rawStatusList) ? $rawStatusList : [];

        if (!in_array($status, $statusList, true) || $status === Meeting::ATTENDEE_STATUS_NONE) {
            throw new BadRequest("Acceptance status not allowed.");
        }

        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity) {
            if (!$this->acl->checkAdmin()) {
                throw new Forbidden();
            }

            throw new NotFound();
        }

        if (!$entity instanceof CoreEntity) {
            throw new LogicException();
        }

        if (!$this->acl->checkEntityRead($entity)) {
            throw new Forbidden();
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
        $options = [SaveOption::CREATED_BY_ID => $this->user->getId()];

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
     * @param array<mixed> $ids
     * @throws BadRequest
     * @throws Forbidden
     */
    public function massSetHeld(string $entityType, array $ids): void
    {
        $this->massSetStatus($entityType, $ids, Meeting::STATUS_HELD);
    }

    /**
     * @param array<mixed> $ids
     * @throws BadRequest
     * @throws Forbidden
     */
    public function massSetNotHeld(string $entityType, array $ids): void
    {
        $this->massSetStatus($entityType, $ids, Meeting::STATUS_NOT_HELD);
    }

    /**
     * @param array<mixed> $ids
     * @throws BadRequest
     * @throws Forbidden
     */
    private function massSetStatus(string $entityType, array $ids, string $status): void
    {
        if ($this->acl->getPermissionLevel(Permission::MASS_UPDATE) !== Table::LEVEL_YES) {
            throw new Forbidden("No mass-update permission.");
        }

        if (!$this->canCheckScope($entityType, Table::ACTION_EDIT)) {
            throw new Forbidden();
        }

        $forbiddenEditFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_EDIT);
        $forbiddenEditAttributes = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_EDIT);

        if (
            !$this->acl->checkField($entityType, Meeting::FIELD_STATUS, Table::ACTION_EDIT) ||
            in_array(Meeting::FIELD_STATUS, $forbiddenEditFields, true) ||
            in_array(Meeting::FIELD_STATUS, $forbiddenEditAttributes, true)
        ) {
            throw new Forbidden("No edit access to 'status' field.");
        }

        $normalizedIds = $this->normalizeMassIds($ids);

        $saveOptions = [
            SaveOption::MASS_UPDATE => true,
            SaveOption::MODIFIED_BY_ID => $this->user->getId(),
        ];

        foreach ($normalizedIds as $id) {
            $entity = $this->entityManager->getEntityById($entityType, $id);

            if (!$entity || !$this->acl->checkEntityEdit($entity)) {
                continue;
            }

            $entity->set(Meeting::FIELD_STATUS, $status);

            try {
                $this->entityManager->saveEntity($entity, $saveOptions);
            } catch (ValidationException | ValidationError | Conflict | Forbidden) {
                continue;
            }
        }
    }

    /**
     * @param array<mixed> $ids
     * @return list<string>
     * @throws BadRequest
     */
    private function normalizeMassIds(array $ids): array
    {
        if (!array_is_list($ids)) {
            throw new BadRequest("Invalid `ids`.");
        }

        if (count($ids) > self::MASS_SET_MAX_COUNT) {
            throw new BadRequest("Too many `ids`.");
        }

        $result = [];
        $seen = [];

        foreach ($ids as $id) {
            if (!is_string($id)) {
                throw new BadRequest("Invalid `ids` item.");
            }

            $id = trim($id);

            if ($id === '') {
                throw new BadRequest("Empty `ids` item.");
            }

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $result[] = $id;
        }

        return $result;
    }

    /**
     * Get all attendees.
     *
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     * @return RecordCollection<Entity>
     */
    public function getAttendees(string $entityType, string $id): RecordCollection
    {
        if (!in_array($entityType, [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE], true)) {
            throw new LogicException();
        }

        if (!$this->canCheckScope($entityType, Table::ACTION_READ)) {
            throw new Forbidden();
        }

        $id = trim($id);

        if ($id === '') {
            throw new BadRequest("No id.");
        }

        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity) {
            $readLevel = $this->acl->getLevel($entityType, Table::ACTION_READ);

            if (
                !$this->acl->checkAdmin() &&
                ($readLevel === Table::LEVEL_OWN || $readLevel === Table::LEVEL_TEAM)
            ) {
                throw new Forbidden();
            }

            throw new NotFound();
        }

        if (!$this->acl->checkEntityRead($entity)) {
            throw new Forbidden();
        }

        $linkEntityTypeMap = [
            Meeting::LINK_USERS => User::ENTITY_TYPE,
            Meeting::LINK_CONTACTS => Contact::ENTITY_TYPE,
            Meeting::LINK_LEADS => Lead::ENTITY_TYPE,
        ];

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);
        $forbiddenAttributes = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

        $list = [];

        foreach ($linkEntityTypeMap as $link => $foreignEntityType) {
            if (
                !$this->acl->checkField($entityType, $link, Table::ACTION_READ) ||
                in_array($link, $forbiddenFields, true) ||
                in_array($link, $forbiddenLinks, true) ||
                in_array($link, $forbiddenAttributes, true) ||
                in_array($link . 'Ids', $forbiddenAttributes, true) ||
                in_array($link . 'Names', $forbiddenAttributes, true) ||
                in_array($link . 'Columns', $forbiddenAttributes, true) ||
                !$this->canCheckScope($foreignEntityType, Table::ACTION_READ)
            ) {
                continue;
            }

            $canReadName = $this->canReadAttendeeName($foreignEntityType);
            $canReadEmail = $this->canReadAttendeeEmailAddress($foreignEntityType);

            $itemCollection = $this->entityManager
                ->getRDBRepository($entityType)
                ->getRelation($entity, $link)
                ->order($canReadName ? Field::NAME : Attribute::ID)
                ->find();

            $outputAttrDefs = [
                Attribute::ID => ['type' => Entity::ID],
                'acceptanceStatus' => ['type' => Entity::VARCHAR],
            ];

            if ($canReadName) {
                $outputAttrDefs[Field::NAME] = ['type' => Entity::VARCHAR];
            }

            if ($canReadEmail) {
                $outputAttrDefs[Field::EMAIL_ADDRESS] = ['type' => Entity::VARCHAR];
            }

            foreach ($itemCollection as $e) {
                if (!$this->canReadEntity($e)) {
                    continue;
                }

                // Build a minimal BaseEntity containing only authorized attributes so Lead/User
                // fallback getters cannot synthesize forbidden fields and cached entities are untouched.
                $safe = new BaseEntity($foreignEntityType, ['attributes' => $outputAttrDefs]);
                $safe->set(Attribute::ID, $e->getId());
                $safe->set('acceptanceStatus', $e->get('acceptanceStatus'));

                if ($canReadName) {
                    $safe->set(Field::NAME, $this->resolveAuthorizedAttendeeName($e));
                }

                if ($canReadEmail) {
                    $safe->set(Field::EMAIL_ADDRESS, $e->get(Field::EMAIL_ADDRESS));
                }

                $list[] = $safe;
            }
        }

        /** @var Collection<Entity> $collection */
        $collection = $this->entityManager->getCollectionFactory()->create(null, $list);

        return RecordCollection::create($collection);
    }

    private function canCheckScope(string $entityType, string $action): bool
    {
        try {
            return $this->acl->checkScope($entityType, $action);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function canReadEntity(Entity $entity): bool
    {
        try {
            return $this->acl->checkEntityRead($entity);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function canReadAttendeeEmailAddress(string $entityType): bool
    {
        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttributes = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);

        return
            $this->acl->checkField($entityType, Field::EMAIL_ADDRESS, Table::ACTION_READ) &&
            !in_array(Field::EMAIL_ADDRESS, $forbiddenFields, true) &&
            !in_array(Field::EMAIL_ADDRESS, $forbiddenAttributes, true) &&
            !in_array('emailAddressData', $forbiddenAttributes, true) &&
            !in_array('emailAddresses', $forbiddenFields, true) &&
            !in_array('emailAddresses', $forbiddenLinks, true);
    }

    private function canReadAttendeeName(string $entityType): bool
    {
        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttributes = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

        if (
            !$this->acl->checkField($entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttributes, true)
        ) {
            return false;
        }

        $isPersonName =
            $this->metadata->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === FieldType::PERSON_NAME ||
            in_array($entityType, [User::ENTITY_TYPE, Contact::ENTITY_TYPE, Lead::ENTITY_TYPE], true);

        if ($isPersonName) {
            foreach (['firstName', 'middleName', 'lastName'] as $part) {
                if (
                    !$this->acl->checkField($entityType, $part, Table::ACTION_READ) ||
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttributes, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    private function resolveAuthorizedAttendeeName(Entity $entity): ?string
    {
        $entityType = $entity->getEntityType();

        if ($entity instanceof Lead || $entityType === Lead::ENTITY_TYPE) {
            $clone = clone $entity;
            $clone->clear('accountName');
            $clone->clear('emailAddress');
            $clone->clear('phoneNumber');
            $rawName = $clone->get(Field::NAME);

            if (is_string($rawName) && trim($rawName) !== '') {
                return $rawName;
            }

            foreach (['accountName', 'emailAddress', 'phoneNumber'] as $fallbackField) {
                if (!$this->canReadLeadFallbackField($entityType, $fallbackField)) {
                    continue;
                }

                $val = $entity->get($fallbackField);

                if (is_string($val) && $val !== '') {
                    return $val;
                }
            }

            return null;
        }

        if ($entity instanceof User || $entityType === User::ENTITY_TYPE) {
            $clone = clone $entity;
            $clone->clear('userName');
            $rawName = $clone->get(Field::NAME);

            if (is_string($rawName) && trim($rawName) !== '') {
                return $rawName;
            }

            if ($this->canReadSimpleField($entityType, 'userName')) {
                $val = $entity->get('userName');

                return is_string($val) && $val !== '' ? $val : null;
            }

            return null;
        }

        $name = $entity->get(Field::NAME);

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function canReadLeadFallbackField(string $entityType, string $field): bool
    {
        if ($field === Field::EMAIL_ADDRESS) {
            return $this->canReadAttendeeEmailAddress($entityType);
        }

        if (!$this->canReadSimpleField($entityType, $field)) {
            return false;
        }

        if ($field === 'phoneNumber') {
            $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
            $forbiddenAttributes = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);
            $forbiddenLinks = $this->acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);

            return
                !in_array('phoneNumberData', $forbiddenAttributes, true) &&
                !in_array('phoneNumbers', $forbiddenFields, true) &&
                !in_array('phoneNumbers', $forbiddenLinks, true);
        }

        return true;
    }

    private function canReadSimpleField(string $entityType, string $field): bool
    {
        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttributes = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

        return
            $this->acl->checkField($entityType, $field, Table::ACTION_READ) &&
            !in_array($field, $forbiddenFields, true) &&
            !in_array($field, $forbiddenAttributes, true);
    }
}
