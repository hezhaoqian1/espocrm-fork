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
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use stdClass;

class NoteHelper implements Di\AclAware, Di\ConfigAware, Di\MetadataAware
{
    use Di\AclSetter;
    use Di\ConfigSetter;
    use Di\MetadataSetter;

    private const int BATCH_SIZE = 1000;

    /**
     * Built-in scopes that ship custom AccessChecker implementations which may inspect
     * attributes beyond `id`/`name` even when READ level is `ALL`.
     *
     * @var array<string, true>
     */
    private const array CUSTOM_ACCESS_CHECKER_SCOPES = [
        'Attachment' => true,
        'AuthenticationProvider' => true,
        'AuthToken' => true,
        'Call' => true,
        'Case' => true,
        'CurrencyRecordRate' => true,
        'DashboardTemplate' => true,
        'Email' => true,
        'EmailAccount' => true,
        'ExternalAccount' => true,
        'Import' => true,
        'ImportEml' => true,
        'Integration' => true,
        'KnowledgeBaseArticle' => true,
        'MassEmail' => true,
        'Meeting' => true,
        'Note' => true,
        'Pipeline' => true,
        'PipelineStage' => true,
        'Portal' => true,
        'Preferences' => true,
        'ScheduledJob' => true,
        'User' => true,
        'Webhook' => true,
    ];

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

    /**
     * Batch equivalent of calling `prepare()` on each note.
     *
     * @param iterable<Note> $notes
     */
    public function prepareCollection(iterable $notes, ?Acl $acl = null): void
    {
        $defs = $this->entityManager->getDefs();

        /** @var ?Acl $injectedAcl */
        $injectedAcl = $this->acl;
        $effectiveAcl = $acl ?? ($injectedAcl instanceof Acl ? $injectedAcl : null);

        /** @var array<int, array{Note, stdClass}> $notesToUpdate */
        $notesToUpdate = [];

        /** @var array<int, array{stdClass, string, string, string[]}> $pendingFields */
        $pendingFields = [];

        /** @var array<string, array<string, string>> $idsByForeignType */
        $idsByForeignType = [];

        /** @var array<string, bool> $allowedScopeMap */
        $allowedScopeMap = [];

        $index = 0;

        foreach ($notes as $note) {
            $currentIndex = $index++;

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

                $rawIds = $was->{$field . 'Ids'} ?? null;

                if (!is_array($rawIds)) {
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

                if ($effectiveAcl === null) {
                    $pendingFields[] = [$was, $field, $foreignEntityType, []];

                    continue;
                }

                if (!array_key_exists($foreignEntityType, $allowedScopeMap)) {
                    $allowedScopeMap[$foreignEntityType] =
                        $effectiveAcl->tryCheck($foreignEntityType, Table::ACTION_READ) &&
                        $this->canReadEntityName($effectiveAcl, $foreignEntityType);
                }

                if (!$allowedScopeMap[$foreignEntityType]) {
                    $pendingFields[] = [$was, $field, $foreignEntityType, []];

                    continue;
                }

                /** @var array<string, string> $normalizedIds */
                $normalizedIds = [];

                foreach ($rawIds as $rawId) {
                    if (!is_string($rawId) || $rawId === '') {
                        continue;
                    }

                    $normalizedIds[$rawId] = $rawId;
                    $idsByForeignType[$foreignEntityType][$rawId] = $rawId;
                }

                $pendingFields[] = [$was, $field, $foreignEntityType, array_values($normalizedIds)];
            }
        }

        if ($notesToUpdate === []) {
            return;
        }

        /** @var array<string, array<string, mixed>> $nameMap */
        $nameMap = [];

        if ($effectiveAcl !== null) {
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

                [$hasNameAttr, $canSelectNameOnly] = $this->resolveForeignNameSelectCapabilities(
                    $defs,
                    $foreignEntityType,
                );

                // Only narrow SELECT when READ level is ALL and scope uses DefaultAccessChecker;
                // non-ALL levels and custom AccessChecker scopes may inspect additional columns during tryCheck().
                $canNarrowSelect = $this->canNarrowSelectUnderLevelAll($effectiveAcl, $foreignEntityType);

                foreach (array_chunk(array_values($idMap), self::BATCH_SIZE) as $chunk) {
                    if ($canNarrowSelect) {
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

                        $collection = $builder->find();
                    } else {
                        $collection = $repository
                            ->where([Attribute::ID => $chunk])
                            ->find();
                    }

                    foreach ($collection as $entity) {
                        if (!$effectiveAcl->tryCheck($entity, Table::ACTION_READ)) {
                            continue;
                        }

                        $nameMap[$foreignEntityType][$entity->getId()] = $hasNameAttr
                            ? $entity->get(Field::NAME)
                            : null;
                    }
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

        $defs = $this->entityManager->getDefs();
        $hasForeignDefs = $defs->hasEntity($foreignEntityType);
        [$hasNameAttr, $canSelectNameOnly] = $hasForeignDefs
            ? $this->resolveForeignNameSelectCapabilities($defs, $foreignEntityType)
            : [true, false];

        $builder = $this->entityManager
            ->getRDBRepository($foreignEntityType)
            ->where([Attribute::ID => $ids]);

        // Only narrow SELECT when READ level is ALL and scope uses DefaultAccessChecker;
        // non-ALL levels and custom AccessChecker scopes may inspect additional columns during tryCheck().
        if ($hasForeignDefs && $this->canNarrowSelectUnderLevelAll($effectiveAcl, $foreignEntityType)) {
            if ($hasNameAttr && $canSelectNameOnly) {
                $builder->select([Attribute::ID, Field::NAME]);
            } elseif (!$hasNameAttr) {
                $builder->select([Attribute::ID]);
            }
        }

        $collection = $builder->find();

        foreach ($collection as $entity) {
            if (!$effectiveAcl->tryCheck($entity, Table::ACTION_READ)) {
                continue;
            }

            $names->{$entity->getId()} = $hasNameAttr
                ? $entity->get(Field::NAME)
                : null;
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

    private function canNarrowSelectUnderLevelAll(Acl $acl, string $entityType): bool
    {
        if ($acl->getLevel($entityType, Table::ACTION_READ) !== Table::LEVEL_ALL) {
            return false;
        }

        if (isset(self::CUSTOM_ACCESS_CHECKER_SCOPES[$entityType])) {
            return false;
        }

        /** @var ?Metadata $metadata */
        $metadata = $this->metadata;

        if (!$metadata instanceof Metadata) {
            return false;
        }

        if (
            $metadata->get(['aclDefs', $entityType, 'accessCheckerClassName']) ||
            $metadata->get(['aclPortalDefs', $entityType, 'accessCheckerClassName'])
        ) {
            return false;
        }

        return true;
    }

    /**
     * @return array{bool, bool} [hasNameAttr, canSelectNameOnly]
     */
    private function resolveForeignNameSelectCapabilities(
        \Espo\ORM\Defs\Defs $defs,
        string $foreignEntityType,
    ): array {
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

        return [$hasNameAttr, $canSelectNameOnly];
    }
}
