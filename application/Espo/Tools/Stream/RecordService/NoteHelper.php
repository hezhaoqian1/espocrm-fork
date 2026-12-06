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

namespace Espo\Tools\Stream\RecordService;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Di;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use stdClass;

class NoteHelper implements Di\AclAware, Di\ConfigAware
{
    use Di\AclSetter;
    use Di\ConfigSetter;

    public function __construct(
        private EntityManager $entityManager,
        private FieldUtil $fieldUtil
    ) {}

    public function prepare(Note $note, ?Acl $acl = null): void
    {
        if ($note->getType() === Note::TYPE_UPDATE) {
            $this->prepareNoteUpdate($note, $acl);
        }
    }

    private function prepareNoteUpdate(Note $note, ?Acl $acl = null): void
    {
        $data = $note->getData();

        /** @var ?string[] $fieldList */
        $fieldList = $data->fields ?? null;
        $attributes = $data->attributes ?? null;

        if (!$attributes instanceof stdClass) {
            return;
        }

        $was = $attributes->was ?? null;

        if (!$was instanceof stdClass) {
            return;
        }

        if (!is_array($fieldList)) {
            return;
        }

        foreach ($fieldList as $field) {
            if ($this->loadNoteUpdateWasForField($note, $field, $was, $acl)) {
                $note->setData($data);
            }
        }
    }

    private function loadNoteUpdateWasForField(Note $note, string $field, stdClass $was, ?Acl $acl = null): bool
    {
        if (!$note->getParentType() || !$note->getParentId()) {
            return false;
        }

        $type = $this->fieldUtil->getFieldType($note->getParentType(), $field);

        if ($type === FieldType::LINK_MULTIPLE) {
            $this->loadNoteUpdateWasForFieldLinkMultiple($note, $field, $was, $acl);

            return true;
        }

        return false;
    }

    private function loadNoteUpdateWasForFieldLinkMultiple(
        Note $note,
        string $field,
        stdClass $was,
        ?Acl $acl = null
    ): void {
        /** @var ?array<mixed> $rawIds */
        $rawIds = $was->{$field . 'Ids'} ?? null;

        $names = (object) [];

        if (!is_array($rawIds)) {
            return;
        }

        $entityType = $note->getParentType();

        if (!$entityType) {
            return;
        }

        $foreignEntityType = $this->entityManager
            ->getDefs()
            ->getEntity($entityType)
            ->tryGetRelation($field)
            ?->tryGetForeignEntityType();

        if (!$foreignEntityType) {
            return;
        }

        /** @var ?Acl $injectedAcl */
        $injectedAcl = $this->acl;
        $effectiveAcl = $acl ?? ($injectedAcl instanceof Acl ? $injectedAcl : null);

        if ($effectiveAcl === null) {
            $was->{$field . 'Names'} = $names;

            return;
        }

        if (
            !$effectiveAcl->tryCheck($foreignEntityType, Table::ACTION_READ) ||
            !$this->canReadEntityName($effectiveAcl, $foreignEntityType)
        ) {
            $was->{$field . 'Names'} = $names;

            return;
        }

        $ids = array_values(array_unique(array_filter(
            $rawIds,
            static fn (mixed $id): bool => is_string($id) && $id !== ''
        )));

        if ($ids === []) {
            $was->{$field . 'Names'} = $names;

            return;
        }

        $builder = $this->entityManager
            ->getRDBRepository($foreignEntityType)
            ->where([Attribute::ID => $ids]);

        // Only narrow SELECT when user has LEVEL_ALL read; non-ALL levels require owner/team/account fields for tryCheck().
        if ($effectiveAcl->getLevel($foreignEntityType, Table::ACTION_READ) === Table::LEVEL_ALL) {
            $builder->select([Attribute::ID, Field::NAME]);
        }

        $collection = $builder->find();

        foreach ($collection as $entity) {
            if (!$effectiveAcl->tryCheck($entity, Table::ACTION_READ)) {
                continue;
            }

            $names->{$entity->getId()} = $entity->get(Field::NAME);
        }

        $was->{$field . 'Names'} = $names;
    }

    private function canReadEntityName(Acl $acl, string $entityType): bool
    {
        $forbiddenFields = $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

        if (
            !$acl->checkField($entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        if (
            $entityType === Email::ENTITY_TYPE &&
            (
                !$acl->checkField($entityType, 'subject', Table::ACTION_READ) ||
                in_array('subject', $forbiddenFields, true) ||
                in_array('subject', $forbiddenAttrs, true)
            )
        ) {
            return false;
        }

        if ($this->fieldUtil->getFieldType($entityType, Field::NAME) === FieldType::PERSON_NAME) {
            /** @var ?Config $config */
            $config = $this->config;
            $format = $config instanceof Config ? $config->get('personNameFormat') : null;
            $nameParts = ($format === 'firstLast' || $format === 'lastFirst')
                ? ['firstName', 'lastName']
                : ['firstName', 'middleName', 'lastName'];

            foreach ($nameParts as $part) {
                if (
                    !$acl->checkField($entityType, $part, Table::ACTION_READ) ||
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }
}
