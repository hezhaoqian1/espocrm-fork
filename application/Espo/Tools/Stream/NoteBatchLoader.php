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

use Espo\Core\FieldProcessing\LinkMultiple\ListLoader as LinkMultipleListLoader;
use Espo\Core\FieldProcessing\LinkParent\Loader as LinkParentLoader;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\Name\Field;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use PDO;

/**
 * Batch-loads Note additional fields (attachments, parentName, relatedName, standalone post targets)
 * to eliminate per-note N+1 queries in stream endpoints.
 *
 * @internal
 */
class NoteBatchLoader
{
    private const int BATCH_SIZE = 1000;

    public function __construct(
        private EntityManager $entityManager,
        private LinkMultipleListLoader $linkMultipleListLoader,
        private LinkParentLoader $linkParentLoader,
    ) {}

    /**
     * Batch equivalent of calling `$note->loadAdditionalFields()` on each note.
     *
     * @param iterable<Note> $notes
     */
    public function loadAdditionalFields(iterable $notes): void
    {
        $noteList = $this->toList($notes);

        if ($noteList === []) {
            return;
        }

        $this->loadAttachmentsBatch($noteList);

        $parentNotes = [];
        $relatedNotes = [];
        $usersNotes = [];
        $teamsNotes = [];
        $portalsNotes = [];

        foreach ($noteList as $note) {
            $parentId = $note->getParentId();
            $parentType = $note->getParentType();

            if (
                $parentId !== null &&
                $parentId !== '' &&
                $parentType !== null &&
                $parentType !== ''
            ) {
                $parentNotes[] = $note;
            }

            $relatedId = $note->getRelatedId();
            $relatedType = $note->getRelatedType();

            if (
                $relatedId !== null &&
                $relatedId !== '' &&
                $relatedType !== null &&
                $relatedType !== ''
            ) {
                $relatedNotes[] = $note;
            }

            if (
                $note->getType() === Note::TYPE_POST &&
                $note->getParentId() === null &&
                !$note->isGlobal()
            ) {
                $targetType = $note->getTargetType();

                if (
                    !$targetType ||
                    $targetType === Note::TARGET_USERS ||
                    $targetType === Note::TARGET_SELF
                ) {
                    $usersNotes[] = $note;
                }

                if (
                    $targetType !== Note::TARGET_USERS &&
                    $targetType !== Note::TARGET_SELF
                ) {
                    if (!$targetType || $targetType === Note::TARGET_TEAMS) {
                        $teamsNotes[] = $note;
                    } elseif ($targetType === Note::TARGET_PORTALS) {
                        $portalsNotes[] = $note;
                    }
                }
            }
        }

        $this->loadParentAndRelatedBatch($parentNotes, $relatedNotes);

        if ($usersNotes !== []) {
            $this->linkMultipleListLoader->loadFieldForEntities(
                Note::ENTITY_TYPE,
                $usersNotes,
                Note::LINK_USERS,
            );
        }

        if ($teamsNotes !== []) {
            $this->linkMultipleListLoader->loadFieldForEntities(
                Note::ENTITY_TYPE,
                $teamsNotes,
                Field::TEAMS,
            );
        }

        if ($portalsNotes !== []) {
            $this->linkMultipleListLoader->loadFieldForEntities(
                Note::ENTITY_TYPE,
                $portalsNotes,
                Note::LINK_PORTALS,
            );
        }
    }

    /**
     * Batch equivalent of the field-loading part of `RecordService::prepareNote()`.
     *
     * @param iterable<Note> $notes
     */
    public function loadForRecord(iterable $notes, string $scope, string $id): void
    {
        $noteList = $this->toList($notes);

        if ($noteList === []) {
            return;
        }

        $this->loadAttachmentsBatch($noteList);

        $parentNotes = [];
        $relatedNotes = [];

        foreach ($noteList as $note) {
            $parentId = $note->getParentId();
            $parentType = $note->getParentType();

            if (
                $parentId !== null &&
                $parentId !== '' &&
                $parentType !== null &&
                $parentType !== '' &&
                ($parentId !== $id || $parentType !== $scope)
            ) {
                $parentNotes[] = $note;
            }

            $relatedId = $note->getRelatedId();
            $relatedType = $note->getRelatedType();

            if (
                $relatedId !== null &&
                $relatedId !== '' &&
                $relatedType !== null &&
                $relatedType !== ''
            ) {
                $relatedNotes[] = $note;
            }
        }

        $this->loadParentAndRelatedBatch($parentNotes, $relatedNotes);
    }

    /**
     * @param iterable<Note> $notes
     * @return Note[]
     */
    private function toList(iterable $notes): array
    {
        if (is_array($notes)) {
            return array_values($notes);
        }

        $list = [];

        foreach ($notes as $note) {
            $list[] = $note;
        }

        return $list;
    }

    /**
     * @param Note[] $parentNotes
     * @param Note[] $relatedNotes
     */
    private function loadParentAndRelatedBatch(array $parentNotes, array $relatedNotes): void
    {
        if ($parentNotes !== []) {
            $this->linkParentLoader->processBatch(
                $parentNotes,
                LoaderParams::create()->withSelect(['parentName']),
            );
        }

        if ($relatedNotes !== []) {
            $this->linkParentLoader->processBatch(
                $relatedNotes,
                LoaderParams::create()->withSelect(['relatedName']),
            );
        }
    }

    /**
     * @param Note[] $notes
     */
    private function loadAttachmentsBatch(array $notes): void
    {
        /** @var Note[] $hasChildrenNotes */
        $hasChildrenNotes = [];

        /** @var array<int, array{Note, array<mixed>}> $dataIdNotes */
        $dataIdNotes = [];

        foreach ($notes as $note) {
            $type = $note->getType();

            if (
                $type !== Note::TYPE_POST &&
                $type !== Note::TYPE_EMAIL_RECEIVED &&
                $type !== Note::TYPE_EMAIL_SENT
            ) {
                continue;
            }

            $data = $note->get('data');

            if (
                !is_object($data) ||
                empty($data->attachmentsIds) ||
                !is_array($data->attachmentsIds)
            ) {
                $hasChildrenNotes[] = $note;

                continue;
            }

            $dataIdNotes[] = [$note, $data->attachmentsIds];
        }

        if ($hasChildrenNotes !== []) {
            $this->linkMultipleListLoader->loadFieldForEntities(
                Note::ENTITY_TYPE,
                $hasChildrenNotes,
                Note::FIELD_ATTACHMENTS,
            );
        }

        if ($dataIdNotes !== []) {
            $this->loadDataAttachmentsBatch($dataIdNotes);
        }
    }

    /**
     * @param array<int, array{Note, array<mixed>}> $dataIdNotes
     */
    private function loadDataAttachmentsBatch(array $dataIdNotes): void
    {
        /** @var array<string, string> $uniqueIdMap */
        $uniqueIdMap = [];

        /** @var array<int, array{Note, string[]}> $noteRequests */
        $noteRequests = [];

        foreach ($dataIdNotes as [$note, $rawIds]) {
            /** @var array<string, string> $requestedSet */
            $requestedSet = [];

            foreach ($rawIds as $rawId) {
                if (!is_string($rawId) && !is_int($rawId)) {
                    continue;
                }

                $idStr = (string) $rawId;

                if ($idStr === '') {
                    continue;
                }

                $requestedSet[$idStr] = $idStr;
                $uniqueIdMap[$idStr] = $idStr;
            }

            $noteRequests[] = [$note, array_values($requestedSet)];
        }

        if ($uniqueIdMap === []) {
            foreach ($noteRequests as [$note]) {
                $note->set('attachmentsIds', []);
                $note->set('attachmentsNames', (object) []);
                $note->set('attachmentsTypes', (object) []);
            }

            return;
        }

        /**
         * @var array<string, array{
         *     id: string,
         *     name: mixed,
         *     type: mixed,
         *     createdAt: ?string,
         * }> $attachmentMap
         */
        $attachmentMap = [];
        $chunks = array_chunk(array_values($uniqueIdMap), self::BATCH_SIZE);
        $repository = $this->entityManager->getRDBRepository(Attachment::ENTITY_TYPE);

        foreach ($chunks as $chunk) {
            $collection = $repository
                ->select([Attribute::ID, Field::NAME, 'type', Field::CREATED_AT])
                ->order(Field::CREATED_AT)
                ->where([Attribute::ID => $chunk])
                ->sth()
                ->find();

            foreach ($collection as $attachment) {
                $id = $attachment->getId();

                if (isset($attachmentMap[$id])) {
                    continue;
                }

                $rawCreatedAt = $attachment->get(Field::CREATED_AT);

                $attachmentMap[$id] = [
                    'id' => $id,
                    'name' => $attachment->get(Field::NAME),
                    'type' => $attachment->get('type'),
                    'createdAt' => is_string($rawCreatedAt) ? $rawCreatedAt : null,
                ];
            }
        }

        if (count($chunks) > 1) {
            $isNullsLast = $this->isNullsLastPlatform();

            uasort(
                $attachmentMap,
                static function (array $a, array $b) use ($isNullsLast): int {
                    if ($a['createdAt'] === null && $b['createdAt'] === null) {
                        return strcmp($a['id'], $b['id']);
                    }

                    if ($a['createdAt'] === null) {
                        return $isNullsLast ? 1 : -1;
                    }

                    if ($b['createdAt'] === null) {
                        return $isNullsLast ? -1 : 1;
                    }

                    return strcmp($a['createdAt'], $b['createdAt']) ?: strcmp($a['id'], $b['id']);
                },
            );
        }

        /** @var array<string, int> $orderRank */
        $orderRank = [];
        $rank = 0;

        foreach ($attachmentMap as $item) {
            $orderRank[$item['id']] = $rank++;
        }

        foreach ($noteRequests as [$note, $requestedIds]) {
            /** @var string[] $matchedIds */
            $matchedIds = [];

            foreach ($requestedIds as $idStr) {
                if (isset($attachmentMap[$idStr])) {
                    $matchedIds[] = $attachmentMap[$idStr]['id'];
                }
            }

            if (count($matchedIds) > 1) {
                usort(
                    $matchedIds,
                    static fn (string $a, string $b): int => $orderRank[$a] <=> $orderRank[$b],
                );
            }

            $names = (object) [];
            $types = (object) [];

            foreach ($matchedIds as $id) {
                $names->$id = $attachmentMap[$id]['name'];
                $types->$id = $attachmentMap[$id]['type'];
            }

            $note->set('attachmentsIds', $matchedIds);
            $note->set('attachmentsNames', $names);
            $note->set('attachmentsTypes', $types);
        }
    }

    private function isNullsLastPlatform(): bool
    {
        /** @noinspection PhpDeprecationInspection */
        return $this->entityManager->getPDO()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }
}
