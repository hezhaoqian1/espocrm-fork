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

use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\FieldUtil;
use Espo\Entities\Note;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use stdClass;

class NoteHelper
{
    private const int BATCH_SIZE = 1000;

    public function __construct(
        private EntityManager $entityManager,
        private FieldUtil $fieldUtil
    ) {}

    public function prepare(Note $note): void
    {
        if ($note->getType() === Note::TYPE_UPDATE) {
            $this->prepareNoteUpdate($note);
        }
    }

    /**
     * Batch equivalent of calling `prepare($note)` on each note in a collection.
     *
     * @param iterable<Note> $notes
     */
    public function prepareCollection(iterable $notes): void
    {
        $defs = $this->entityManager->getDefs();

        /** @var array<string, array<string, string>> $idsByForeignType */
        $idsByForeignType = [];

        /** @var array<int, array{stdClass, string, string, string[]}> $pendingFields */
        $pendingFields = [];

        /** @var array<int, array{Note, stdClass}> $notesToUpdate */
        $notesToUpdate = [];

        $noteIndex = 0;

        foreach ($notes as $note) {
            $currentIndex = $noteIndex++;

            if ($note->getType() !== Note::TYPE_UPDATE) {
                continue;
            }

            $parentType = $note->getParentType();
            $parentId = $note->getParentId();

            if (!$parentType || !$parentId) {
                continue;
            }

            $data = $note->getData();

            /** @var ?array<mixed> $fieldList */
            $fieldList = $data->fields ?? null;
            $attributes = $data->attributes ?? null;

            if (!$attributes instanceof stdClass) {
                continue;
            }

            $was = $attributes->was ?? null;

            if (!$was instanceof stdClass) {
                continue;
            }

            if (!is_array($fieldList)) {
                continue;
            }

            foreach ($fieldList as $field) {
                if (!is_string($field)) {
                    continue;
                }

                $type = $this->fieldUtil->getFieldType($parentType, $field);

                if ($type !== FieldType::LINK_MULTIPLE) {
                    continue;
                }

                $notesToUpdate[$currentIndex] = [$note, $data];

                $ids = $was->{$field . 'Ids'} ?? null;

                if (!is_array($ids)) {
                    continue;
                }

                if (!$defs->hasEntity($parentType)) {
                    continue;
                }

                $foreignEntityType = $defs
                    ->getEntity($parentType)
                    ->tryGetRelation($field)
                    ?->tryGetForeignEntityType();

                if (!$foreignEntityType) {
                    continue;
                }

                /** @var array<string, string> $normalizedIds */
                $normalizedIds = [];

                foreach ($ids as $rawId) {
                    if (!is_string($rawId) && !is_int($rawId)) {
                        continue;
                    }

                    $idStr = (string) $rawId;

                    if ($idStr === '') {
                        continue;
                    }

                    $normalizedIds[$idStr] = $idStr;
                    $idsByForeignType[$foreignEntityType][$idStr] = $idStr;
                }

                $pendingFields[] = [$was, $field, $foreignEntityType, array_values($normalizedIds)];
            }
        }

        if ($notesToUpdate === []) {
            return;
        }

        /** @var array<string, array<string, mixed>> $nameMap */
        $nameMap = [];

        foreach ($idsByForeignType as $foreignEntityType => $idMap) {
            if (
                !$this->entityManager->hasRepository($foreignEntityType) ||
                !$defs->hasEntity($foreignEntityType)
            ) {
                continue;
            }

            $repository = $this->entityManager->getRepository($foreignEntityType);

            if (!$repository instanceof RDBRepository) {
                continue;
            }

            $foreignDefs = $defs->getEntity($foreignEntityType);
            $hasNameAttr = $foreignDefs->hasAttribute(Field::NAME);
            $canSelectNameOnly = false;

            if ($hasNameAttr) {
                $nameAttr = $foreignDefs->getAttribute(Field::NAME);
                $canSelectNameOnly =
                    !$nameAttr->isNotStorable() ||
                    $nameAttr->getType() === Entity::FOREIGN ||
                    (bool) $nameAttr->getParam('select');
            }

            foreach (array_chunk(array_values($idMap), self::BATCH_SIZE) as $chunk) {
                $builder = match (true) {
                    $hasNameAttr && $canSelectNameOnly => $repository
                        ->select([Attribute::ID, Field::NAME])
                        ->where([Attribute::ID => $chunk]),
                    $hasNameAttr => $repository
                        ->where([Attribute::ID => $chunk]),
                    default => $repository
                        ->select([Attribute::ID])
                        ->where([Attribute::ID => $chunk]),
                };

                $collection = $builder->sth()->find();

                foreach ($collection as $entity) {
                    $nameMap[$foreignEntityType][$entity->getId()] = $hasNameAttr
                        ? $entity->get(Field::NAME)
                        : null;
                }
            }
        }

        foreach ($pendingFields as [$was, $field, $foreignEntityType, $normalizedIds]) {
            $names = (object) [];
            $foreignMap = $nameMap[$foreignEntityType] ?? [];

            foreach ($normalizedIds as $idStr) {
                if (array_key_exists($idStr, $foreignMap)) {
                    $names->$idStr = $foreignMap[$idStr];
                }
            }

            $was->{$field . 'Names'} = $names;
        }

        foreach ($notesToUpdate as [$note, $data]) {
            $note->setData($data);
        }
    }

    private function prepareNoteUpdate(Note $note): void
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
            if ($this->loadNoteUpdateWasForField($note, $field, $was)) {
                $note->setData($data);
            }
        }
    }

    private function loadNoteUpdateWasForField(Note $note, string $field, stdClass $was): bool
    {
        if (!$note->getParentType() || !$note->getParentId()) {
            return false;
        }

        $type = $this->fieldUtil->getFieldType($note->getParentType(), $field);

        if ($type === FieldType::LINK_MULTIPLE) {
            $this->loadNoteUpdateWasForFieldLinkMultiple($note, $field, $was);

            return true;
        }

        return false;
    }

    private function loadNoteUpdateWasForFieldLinkMultiple(Note $note, string $field, stdClass $was): void
    {
        /** @var ?string[] $ids */
        $ids = $was->{$field . 'Ids'} ?? null;

        $names = (object) [];

        if (!is_array($ids)) {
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

        $collection = $this->entityManager
            ->getRDBRepository($foreignEntityType)
            ->select([Attribute::ID, Field::NAME])
            ->where([Attribute::ID => $ids])
            ->find();

        foreach ($collection as $entity) {
            $names->{$entity->getId()} = $entity->get(Field::NAME);
        }

        $was->{$field . 'Names'} = $names;
    }
}
