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

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Tools\Stream\RecordService\NoteHelper;
use stdClass;

class NoteAccessControl
{
    public function __construct(
        private UserAclManagerProvider $userAclManagerProvider,
        private Metadata $metadata,
        private NoteHelper $noteHelper,
    ) {}

    public function apply(Note $note, User $user): void
    {
        $this->applyCollection([$note], $user);
    }

    /**
     * @param iterable<Note> $notes
     */
    public function applyCollection(iterable $notes, User $user): void
    {
        /** @var Note[] $applicableNotes */
        $applicableNotes = [];

        foreach ($notes as $note) {
            $type = $note->getType();

            if (
                ($type === Note::TYPE_UPDATE || $type === Note::TYPE_CREATE) &&
                $note->getParentType()
            ) {
                $applicableNotes[] = $note;
            }
        }

        if ($applicableNotes === []) {
            return;
        }

        try {
            $aclManager = $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            foreach ($applicableNotes as $note) {
                $this->scrubFailClosed($note);
            }

            return;
        }

        /** @var array<string, string[]> $forbiddenFieldsByScope */
        $forbiddenFieldsByScope = [];
        /** @var array<string, string[]> $forbiddenAttributesByScope */
        $forbiddenAttributesByScope = [];
        /** @var array<string, bool> $statusForbiddenByScope */
        $statusForbiddenByScope = [];
        /** @var Note[] $updateNotes */
        $updateNotes = [];

        foreach ($applicableNotes as $note) {
            $parentType = (string) $note->getParentType();

            if (!array_key_exists($parentType, $forbiddenFieldsByScope)) {
                $forbiddenFieldsByScope[$parentType] = $aclManager
                    ->getScopeForbiddenFieldList($user, $parentType);
            }

            $forbiddenFieldList = $forbiddenFieldsByScope[$parentType];

            if ($note->getType() === Note::TYPE_UPDATE) {
                if (!array_key_exists($parentType, $forbiddenAttributesByScope)) {
                    $forbiddenAttributesByScope[$parentType] = $aclManager
                        ->getScopeForbiddenAttributeList($user, $parentType);
                }

                if (!array_key_exists($parentType, $statusForbiddenByScope)) {
                    /** @var ?string $statusField */
                    $statusField = $this->metadata->get("scopes.{$parentType}.statusField");

                    $statusForbiddenByScope[$parentType] =
                        is_string($statusField) &&
                        $statusField !== '' &&
                        !$aclManager->checkField($user, $parentType, $statusField);
                }

                $data = $note->getData();

                /** @var mixed $rawFields */
                $rawFields = $data->fields ?? [];
                /** @var string[] $fields */
                $fields = is_array($rawFields) ?
                    array_values(array_filter($rawFields, static fn (mixed $f): bool => is_string($f))) :
                    [];

                $attributes = ($data->attributes ?? null) instanceof stdClass ?
                    $data->attributes :
                    (object) [];

                $was = ($attributes->was ?? null) instanceof stdClass ?
                    $attributes->was :
                    (object) [];

                $became = ($attributes->became ?? null) instanceof stdClass ?
                    $attributes->became :
                    (object) [];

                $attributes->was = $was;
                $attributes->became = $became;
                $data->attributes = $attributes;

                $data->fields = array_values(array_diff($fields, $forbiddenFieldList));

                foreach ($forbiddenAttributesByScope[$parentType] as $attribute) {
                    unset($was->$attribute);
                    unset($became->$attribute);
                }

                if ($statusForbiddenByScope[$parentType]) {
                    unset($data->value);
                }

                $note->setData($data);

                $updateNotes[] = $note;

                continue;
            }

            if ($note->getType() === Note::TYPE_CREATE) {
                $data = $note->getData();

                /** @var mixed $field */
                $field = $data->statusField ?? null;

                if (is_string($field) && in_array($field, $forbiddenFieldList, true)) {
                    $data->statusValue = null;
                    $data->statusStyle = null; // Legacy.
                }

                $note->setData($data);
            }
        }

        if ($updateNotes !== []) {
            $this->noteHelper->prepareCollection($updateNotes, $user);
        }
    }

    private function scrubFailClosed(Note $note): void
    {
        $data = $note->getData();

        if ($note->getType() === Note::TYPE_UPDATE) {
            $data->fields = [];
            $data->attributes = (object) [
                'was' => (object) [],
                'became' => (object) [],
            ];
            unset($data->value);
            $note->setData($data);

            return;
        }

        if ($note->getType() === Note::TYPE_CREATE) {
            $data->statusValue = null;
            $data->statusStyle = null;
            $note->setData($data);
        }
    }
}
