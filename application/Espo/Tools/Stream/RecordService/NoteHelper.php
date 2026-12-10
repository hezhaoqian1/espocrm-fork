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

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\FieldUtil;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use stdClass;

class NoteHelper
{
    public function __construct(
        private EntityManager $entityManager,
        private FieldUtil $fieldUtil,
        private User $user,
        private UserAclManagerProvider $userAclManagerProvider,
        private SelectBuilderFactory $selectBuilderFactory,
    ) {}

    public function prepare(Note $note, ?User $user = null): void
    {
        if ($note->getType() === Note::TYPE_UPDATE) {
            $this->prepareNoteUpdate($note, $user ?? $this->user);
        }
    }

    private function prepareNoteUpdate(Note $note, User $user): void
    {
        $data = $note->getData();

        /** @var mixed $fieldList */
        $fieldList = $data->fields ?? null;
        $attributes = $data->attributes ?? null;

        if (!$attributes instanceof stdClass) {
            return;
        }

        $was = $attributes->was ?? null;
        $became = $attributes->became ?? null;

        if (!$was instanceof stdClass && !$became instanceof stdClass) {
            return;
        }

        if (!is_array($fieldList)) {
            return;
        }

        foreach ($fieldList as $field) {
            if (!is_string($field) || $field === '') {
                continue;
            }

            if ($this->loadNoteUpdateForField(
                $note,
                $field,
                $was instanceof stdClass ? $was : null,
                $became instanceof stdClass ? $became : null,
                $user,
            )) {
                $note->setData($data);
            }
        }
    }

    private function loadNoteUpdateForField(
        Note $note,
        string $field,
        ?stdClass $was,
        ?stdClass $became,
        User $user,
    ): bool {
        if (!$note->getParentType()) {
            return false;
        }

        $type = $this->fieldUtil->getFieldType($note->getParentType(), $field);

        if ($type === FieldType::LINK_MULTIPLE) {
            $this->loadNoteUpdateForFieldLinkMultiple($note, $field, $was, $became, $user);

            return true;
        }

        return false;
    }

    private function loadNoteUpdateForFieldLinkMultiple(
        Note $note,
        string $field,
        ?stdClass $was,
        ?stdClass $became,
        User $user,
    ): void {
        $idsAttribute = $field . 'Ids';
        $namesAttribute = $field . 'Names';

        $wasIds = $was !== null ? ($was->{$idsAttribute} ?? null) : null;
        $becameIds = $became !== null ? ($became->{$idsAttribute} ?? null) : null;

        $hasWasIds = is_array($wasIds);
        $hasBecameIds = is_array($becameIds);

        if ($was !== null) {
            if ($hasWasIds || property_exists($was, $namesAttribute)) {
                $was->{$namesAttribute} = (object) [];
            }
        }

        if ($became !== null) {
            if ($hasBecameIds || property_exists($became, $namesAttribute)) {
                $became->{$namesAttribute} = (object) [];
            }
        }

        if (!$hasWasIds && !$hasBecameIds) {
            return;
        }

        $entityType = $note->getParentType();

        if (!$entityType) {
            return;
        }

        $defs = $this->entityManager->getDefs();

        if (!$defs->hasEntity($entityType)) {
            return;
        }

        try {
            $aclManager = $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            return;
        }

        if (
            !$aclManager->checkField($user, $entityType, $field) ||
            !$aclManager->checkLink($user, $entityType, $field)
        ) {
            return;
        }

        $foreignEntityType = $defs
            ->getEntity($entityType)
            ->tryGetRelation($field)
            ?->tryGetForeignEntityType();

        if (
            !$foreignEntityType ||
            !$defs->hasEntity($foreignEntityType) ||
            !$this->entityManager->hasRepository($foreignEntityType) ||
            !$this->entityManager->getRepository($foreignEntityType) instanceof RDBRepository ||
            !$defs->getEntity($foreignEntityType)->hasAttribute(Field::NAME)
        ) {
            return;
        }

        if (!$aclManager->tryCheck($user, $foreignEntityType, Table::ACTION_READ)) {
            return;
        }

        if (in_array(Field::NAME, $aclManager->getScopeForbiddenAttributeList($user, $foreignEntityType), true)) {
            return;
        }

        $filterIds = static fn (array $rawIds): array => array_values(
            array_unique(
                array_filter(
                    $rawIds,
                    static fn (mixed $id): bool => is_string($id) && $id !== ''
                )
            )
        );

        /** @var string[] $filteredWasIds */
        $filteredWasIds = $hasWasIds ? $filterIds($wasIds) : [];
        /** @var string[] $filteredBecameIds */
        $filteredBecameIds = $hasBecameIds ? $filterIds($becameIds) : [];

        $allIds = array_values(array_unique(array_merge($filteredWasIds, $filteredBecameIds)));

        if ($allIds === []) {
            return;
        }

        try {
            $query = $this->selectBuilderFactory
                ->create()
                ->from($foreignEntityType)
                ->forUser($user)
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID, Field::NAME])
                ->where([Attribute::ID => $allIds])
                ->build();
        } catch (Forbidden|BadRequest|NotAvailable) {
            return;
        }

        $collection = $this->entityManager
            ->getRDBRepository($foreignEntityType)
            ->clone($query)
            ->find();

        /** @var array<string, mixed> $allowedNameMap */
        $allowedNameMap = [];

        foreach ($collection as $entity) {
            $allowedNameMap[$entity->getId()] = $entity->get(Field::NAME);
        }

        if ($was !== null && $hasWasIds) {
            $wasNames = (object) [];

            foreach ($filteredWasIds as $id) {
                if (array_key_exists($id, $allowedNameMap)) {
                    $wasNames->{$id} = $allowedNameMap[$id];
                }
            }

            $was->{$namesAttribute} = $wasNames;
        }

        if ($became !== null && $hasBecameIds) {
            $becameNames = (object) [];

            foreach ($filteredBecameIds as $id) {
                if (array_key_exists($id, $allowedNameMap)) {
                    $becameNames->{$id} = $allowedNameMap[$id];
                }
            }

            $became->{$namesAttribute} = $becameNames;
        }
    }
}
