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

namespace Espo\Tools\Notification;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\User\PreferencesProvider;
use PDO;
use stdClass;
use UnexpectedValueException;

class RecordService
{
    private const int BATCH_SIZE = 1000;
    private const string OWNER_ID_ALIAS = '__ownerId';
    private const string COLUMN_GROUP_TYPE = 'groupType';
    private const string COLUMN_GROUP_UNREAD_COUNT = 'groupedUnreadCount';

    /** @var string[] */
    private array $noGroupAttributes = [
        Attribute::DELETED,
        Field::CREATED_BY . 'Id',
        Notification::ATTR_ACTION_ID,
        Notification::FIELD_DATA,
        Notification::FIELD_MESSAGE,
        Notification::FIELD_TYPE,
        Notification::ATTR_RELATED_ID,
        Notification::ATTR_RELATED_TYPE,
    ];

    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
        private Metadata $metadata,
        private NoteAccessControl $noteAccessControl,
        private SelectBuilderFactory $selectBuilderFactory,
        private Config $config,
        private PreferencesProvider $preferencesProvider,
    ) {}

    /**
     * Get notifications for a user.
     *
     * @return RecordCollection<Notification>
     * @throws Error
     * @throws BadRequest
     * @throws Forbidden
     *
     * @internal
     */
    public function get(User $user, SearchParams $searchParams, ?string $beforeNumber = null): RecordCollection
    {
        $isGroupingEnabled = $this->isGroupingEnabled($user);

        $queryBuilder = $isGroupingEnabled ?
            $this->prepareGroupingQueryBuilder($user, $searchParams, beforeNumber: $beforeNumber) :
            $this->prepareQueryBuilder($user, $searchParams, beforeNumber: $beforeNumber);

        $offset = $searchParams->getOffset();
        $limit = $searchParams->getMaxSize();

        if ($limit) {
            $queryBuilder->limit($offset, $limit + 1);
        }

        $query = $queryBuilder->build();

        if ($query instanceof Union) {
            $collection = $this->fetchAndPrepareCollectionFromUnion($query);
        } else {
            $collection = $this->entityManager
                ->getRDBRepositoryByClass(Notification::class)
                ->clone($query)
                ->find();
        }

        if (!$collection instanceof EntityCollection) {
            throw new Error("Collection is not instance of EntityCollection.");
        }

        $collection = $this->prepareCollection($collection, $user);

        $groupedCountMap = !$isGroupingEnabled ?
            $this->getActionGroupedCountMap($collection, $user->getId()) :
            [];

        $ids = [];
        $actionIds = [];
        $groupedEntities = [];

        foreach ($collection as $i => $entity) {
            if ($i === $limit) {
                break;
            }

            if (!$entity->getGroupType()) {
                $ids[] = $entity->getId();
            }

            $groupedCount = null;

            if ($isGroupingEnabled && $entity->getGroupType()) {
                $groupedCount = -1;

                $groupedEntities[] = $entity;
            }

            $actionId = $entity->getActionId();

            if ($actionId !== null && $actionId !== '' && $this->isActionGroupingEnabled() && !$isGroupingEnabled) {
                $actionIds[] = $actionId;

                $groupedCount = $groupedCountMap[$actionId] ?? 0;
            }

            $entity->setGroupedCount($groupedCount);
        }

        if ($groupedEntities !== []) {
            $this->loadParentNamesBatch([
                [Notification::FIELD_RELATED_PARENT, $groupedEntities],
            ]);
        }

        $collection = new EntityCollection([...$collection], Notification::ENTITY_TYPE);

        $this->markAsRead($user, $ids, $actionIds);

        return RecordCollection::createNoCount($collection, $limit);
    }

    /**
     * @param Collection<Notification> $collection
     * @return EntityCollection<Notification>
     */
    public function prepareCollection(Collection $collection, User $user): EntityCollection
    {
        $entities = [...$collection];

        if ($entities === []) {
            /** @var EntityCollection<Notification> */
            return new EntityCollection([], Notification::ENTITY_TYPE);
        }

        /** @var Notification[] $keptEntities */
        $keptEntities = [];

        foreach (array_chunk($entities, self::BATCH_SIZE) as $entityChunk) {
            foreach ($this->prepareEntityChunk($entityChunk, $user) as $keptEntity) {
                $keptEntities[] = $keptEntity;
            }
        }

        /** @var EntityCollection<Notification> */
        return new EntityCollection($keptEntities, Notification::ENTITY_TYPE);
    }

    /**
     * @param Notification[] $entities
     * @return Notification[]
     */
    private function prepareEntityChunk(array $entities, User $user): array
    {
        /** @var array<int, string> $noteIdByIndex */
        $noteIdByIndex = [];
        /** @var array<string, string> $noteIdMap */
        $noteIdMap = [];
        /** @var array<string, int> $noteRefCounts */
        $noteRefCounts = [];

        foreach ($entities as $index => $entity) {
            $this->prepareSetFields($entity);

            $noteId = $this->getNoteId($entity);

            if (!$noteId) {
                continue;
            }

            if (
                !in_array(
                    $entity->getType(),
                    [
                        Notification::TYPE_NOTE,
                        Notification::TYPE_MENTION_IN_POST,
                        Notification::TYPE_USER_REACTION,
                    ],
                    true,
                )
            ) {
                continue;
            }

            $noteIdByIndex[$index] = $noteId;
            $noteIdMap[$noteId] = $noteId;
            $noteRefCounts[$noteId] = ($noteRefCounts[$noteId] ?? 0) + 1;
        }

        $noteMap = $this->loadNotesByIds($noteIdMap);

        /** @var Notification[] $keptEntities */
        $keptEntities = [];
        /** @var array<int, array{Notification, Note}> $preparedNoteItems */
        $preparedNoteItems = [];
        /** @var Note[] $noteParentEntities */
        $noteParentEntities = [];
        /** @var Note[] $noteRelatedEntities */
        $noteRelatedEntities = [];
        /** @var Notification[] $reactionRelatedParentEntities */
        $reactionRelatedParentEntities = [];
        /** @var Note[] $attachmentNotes */
        $attachmentNotes = [];
        /** @var Note[] $usersNotes */
        $usersNotes = [];
        /** @var Note[] $teamsNotes */
        $teamsNotes = [];
        /** @var Note[] $portalsNotes */
        $portalsNotes = [];

        foreach ($entities as $index => $entity) {
            if (!isset($noteIdByIndex[$index])) {
                $keptEntities[] = $entity;

                continue;
            }

            $noteId = $noteIdByIndex[$index];

            if (!isset($noteMap[$noteId])) {
                $this->entityManager->removeEntity($entity);

                continue;
            }

            $note = $noteRefCounts[$noteId] > 1
                ? clone $noteMap[$noteId]
                : $noteMap[$noteId];

            $this->noteAccessControl->apply($note, $user);

            $keptEntities[] = $entity;
            $preparedNoteItems[] = [$entity, $note];

            $isUserReaction = $entity->getType() === Notification::TYPE_USER_REACTION;

            $parentId = $note->getParentId();
            $parentType = $note->getParentType();

            if ($parentId && $parentType) {
                if (!$isUserReaction) {
                    $noteParentEntities[] = $note;
                }
            } elseif (!$note->isGlobal()) {
                $targetType = $note->getTargetType();

                if (!$targetType || $targetType === Note::TARGET_USERS) {
                    $usersNotes[] = $note;
                }

                if ($targetType !== Note::TARGET_USERS) {
                    if (!$targetType || $targetType === Note::TARGET_TEAMS) {
                        $teamsNotes[] = $note;
                    } elseif ($targetType === Note::TARGET_PORTALS) {
                        $portalsNotes[] = $note;
                    }
                }
            }

            $relatedId = $note->getRelatedId();
            $relatedType = $note->getRelatedType();

            if ($relatedId && $relatedType && !$isUserReaction) {
                $noteRelatedEntities[] = $note;
            }

            if (!$isUserReaction) {
                $attachmentNotes[] = $note;
            } else {
                $reactionRelatedParentEntities[] = $entity;
            }
        }

        $this->loadParentNamesBatch([
            [Field::PARENT, $noteParentEntities],
            [Note::FIELD_RELATED, $noteRelatedEntities],
            [Notification::FIELD_RELATED_PARENT, $reactionRelatedParentEntities],
        ]);

        if ($attachmentNotes !== []) {
            $this->loadNoteLinkMultipleBatch($attachmentNotes, Note::FIELD_ATTACHMENTS);
        }

        if ($usersNotes !== []) {
            $this->loadNoteLinkMultipleBatch($usersNotes, Note::LINK_USERS);
        }

        if ($teamsNotes !== []) {
            $this->loadNoteLinkMultipleBatch($teamsNotes, Field::TEAMS);
        }

        if ($portalsNotes !== []) {
            $this->loadNoteLinkMultipleBatch($portalsNotes, Note::LINK_PORTALS);
        }

        foreach ($preparedNoteItems as [$entity, $note]) {
            $entity->set('noteData', $note->getValueMap());
        }

        return $keptEntities;
    }

    /**
     * @param string[] $ids
     * @param string[] $actionIds
     */
    private function markAsRead(User $user, array $ids, array $actionIds): void
    {
        if ($ids === [] && $actionIds === []) {
            return;
        }

        $ids = array_values(array_unique($ids, SORT_STRING));
        $actionIds = array_values(array_unique($actionIds, SORT_STRING));

        $idChunks = array_chunk($ids, self::BATCH_SIZE);
        $actionIdChunks = array_chunk($actionIds, self::BATCH_SIZE);
        $chunkCount = max(count($idChunks), count($actionIdChunks));

        for ($i = 0; $i < $chunkCount; $i++) {
            $idChunk = $idChunks[$i] ?? [];
            $actionIdChunk = $actionIdChunks[$i] ?? [];

            $condition = match (true) {
                $idChunk !== [] && $actionIdChunk !== [] => Cond::or(
                    Cond::in(Expr::column(Attribute::ID), $idChunk),
                    Cond::in(Expr::column(Notification::ATTR_ACTION_ID), $actionIdChunk),
                ),
                $idChunk !== [] => Cond::in(Expr::column(Attribute::ID), $idChunk),
                default => Cond::in(Expr::column(Notification::ATTR_ACTION_ID), $actionIdChunk),
            };

            $query = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(Notification::ENTITY_TYPE)
                ->set([Notification::ATTR_READ => true])
                ->where([Notification::ATTR_USER_ID => $user->getId()])
                ->where($condition)
                ->build();

            $this->entityManager->getQueryExecutor()->execute($query);
        }
    }

    /**
     * @param array<string, string> $noteIdMap
     * @return array<string, Note>
     */
    private function loadNotesByIds(array $noteIdMap): array
    {
        if ($noteIdMap === []) {
            return [];
        }

        /** @var array<string, Note> $noteMap */
        $noteMap = [];

        $noteRepository = $this->entityManager->getRDBRepositoryByClass(Note::class);

        foreach (array_chunk(array_values($noteIdMap), self::BATCH_SIZE) as $chunk) {
            $notes = $noteRepository
                ->where([Attribute::ID => $chunk])
                ->find();

            foreach ($notes as $note) {
                $noteMap[(string) $note->getId()] = $note;
            }
        }

        return $noteMap;
    }

    /**
     * @param array<int, array{string, CoreEntity[]}> $fieldEntityGroups
     */
    private function loadParentNamesBatch(array $fieldEntityGroups): void
    {
        $defs = $this->entityManager->getDefs();

        /** @var array<int, array{CoreEntity, string, string, string, string, bool}> $pending */
        $pending = [];
        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];
        /** @var array<int, array{CoreEntity, string}> $fallbackItems */
        $fallbackItems = [];

        foreach ($fieldEntityGroups as [$field, $entities]) {
            if ($entities === []) {
                continue;
            }

            $idAttribute = $field . 'Id';
            $typeAttribute = $field . 'Type';
            $nameAttribute = $field . 'Name';

            foreach ($entities as $entity) {
                if (!$entity->hasLinkParentField($field)) {
                    $fallbackItems[] = [$entity, $field];

                    continue;
                }

                $parentId = $entity->get($idAttribute);
                $parentType = $entity->get($typeAttribute);
                $toSetFetched = !$entity->isNew() &&
                    !$entity->isAttributeChanged($idAttribute) &&
                    !$entity->isAttributeChanged($typeAttribute);

                if (!$parentId || !$parentType) {
                    $entity->set($nameAttribute, null);

                    if ($toSetFetched) {
                        $entity->setFetched($nameAttribute, null);
                    }

                    continue;
                }

                if ((!is_string($parentId) && !is_int($parentId)) || !is_string($parentType)) {
                    continue;
                }

                if (!$this->entityManager->hasRepository($parentType)) {
                    continue;
                }

                if (!$defs->hasEntity($parentType)) {
                    $fallbackItems[] = [$entity, $field];

                    continue;
                }

                $entityDefs = $defs->getEntity($parentType);

                if (
                    !$entityDefs->hasAttribute(Attribute::ID) ||
                    !$entityDefs->hasAttribute(Field::NAME)
                ) {
                    $fallbackItems[] = [$entity, $field];

                    continue;
                }

                $parentIdStr = (string) $parentId;
                $pending[] = [$entity, $field, $nameAttribute, $parentType, $parentIdStr, $toSetFetched];
                $idsByType[$parentType][$parentIdStr] = $parentIdStr;
            }
        }

        /** @var array<string, array<string, mixed>> $nameMap */
        $nameMap = [];
        /** @var array<string, true> $nonRdbTypes */
        $nonRdbTypes = [];

        foreach ($idsByType as $parentType => $idMap) {
            $repository = $this->entityManager->getRepository($parentType);

            if (!$repository instanceof RDBRepository) {
                $nonRdbTypes[$parentType] = true;

                continue;
            }

            $nameAttr = $defs->getEntity($parentType)->getAttribute(Field::NAME);
            $canSelectNameOnly =
                !$nameAttr->isNotStorable() ||
                $nameAttr->getType() === Entity::FOREIGN ||
                (bool) $nameAttr->getParam('select');

            foreach (array_chunk(array_values($idMap), self::BATCH_SIZE) as $chunk) {
                $collection = (
                    $canSelectNameOnly
                        ? $repository->select([Attribute::ID, Field::NAME])->where([Attribute::ID => $chunk])
                        : $repository->where([Attribute::ID => $chunk])
                )->find();

                foreach ($collection as $foreignEntity) {
                    $nameMap[$parentType][(string) $foreignEntity->getId()] = $foreignEntity->get(Field::NAME);
                }
            }
        }

        foreach ($fallbackItems as [$entity, $field]) {
            $entity->loadParentNameField($field);
        }

        foreach ($pending as [$entity, $field, $nameAttribute, $parentType, $parentIdStr, $toSetFetched]) {
            if (isset($nonRdbTypes[$parentType])) {
                $entity->loadParentNameField($field);

                continue;
            }

            $entityName = $nameMap[$parentType][$parentIdStr] ?? null;

            $entity->set($nameAttribute, $entityName);

            if ($toSetFetched) {
                $entity->setFetched($nameAttribute, $entityName);
            }
        }
    }

    /**
     * @param Note[] $notes
     */
    private function loadNoteLinkMultipleBatch(array $notes, string $field): void
    {
        if ($notes === []) {
            return;
        }

        $ormDefs = $this->entityManager->getDefs();

        if (!$ormDefs->hasEntity(Note::ENTITY_TYPE)) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $noteDefs = $ormDefs->getEntity(Note::ENTITY_TYPE);

        if (!$noteDefs->hasRelation($field)) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $rawColumns = $noteDefs->tryGetField($field)?->getParam('columns');

        if (is_array($rawColumns) && $rawColumns !== []) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $relationDefs = $noteDefs->getRelation($field);
        $relType = $relationDefs->getType();
        $foreignEntityType = $relationDefs->tryGetForeignEntityType();

        if (
            !$foreignEntityType ||
            !$ormDefs->hasEntity($foreignEntityType) ||
            !in_array($relType, [Entity::MANY_MANY, Entity::HAS_MANY, Entity::HAS_CHILDREN], true)
        ) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $foreignEntityDefs = $ormDefs->getEntity($foreignEntityType);

        if (
            !$foreignEntityDefs->hasAttribute(Attribute::ID) ||
            !$foreignEntityDefs->hasAttribute(Field::NAME) ||
            $this->isPhpComputedAttribute($foreignEntityDefs, Field::NAME)
        ) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $hasType = $noteDefs->hasAttribute($field . 'Types');

        if (
            $hasType &&
            (
                !$foreignEntityDefs->hasAttribute('type') ||
                $this->isPhpComputedAttribute($foreignEntityDefs, 'type')
            )
        ) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $middleName = null;
        $relationConditions = $relationDefs->getParam(RelationParam::CONDITIONS);

        if ($relType === Entity::MANY_MANY) {
            $rawMiddleName = $relationDefs->getParam(RelationParam::RELATION_NAME);

            if (!is_string($rawMiddleName) || $rawMiddleName === '') {
                $this->fallbackLoadNoteLinkMultiple($notes, $field);

                return;
            }

            if (is_array($relationConditions) && $relationConditions !== []) {
                $this->fallbackLoadNoteLinkMultiple($notes, $field);

                return;
            }

            $foreign = $relationDefs->tryGetForeignRelationName();

            if ($foreign !== null && $foreignEntityDefs->hasRelation($foreign)) {
                $colAttrMap = $foreignEntityDefs->getRelation($foreign)->getParam('columnAttributeMap');

                if (is_array($colAttrMap) && $colAttrMap !== []) {
                    $this->fallbackLoadNoteLinkMultiple($notes, $field);

                    return;
                }
            }

            $middleName = $rawMiddleName;
        }

        $key = $relationDefs->hasKey() ? $relationDefs->getKey() : Attribute::ID;

        /** @var array<string, string> $ownerKeyMap */
        $ownerKeyMap = [];

        foreach ($notes as $note) {
            if (!$note->hasLinkMultipleField($field)) {
                $this->fallbackLoadNoteLinkMultiple($notes, $field);

                return;
            }

            $ownerKey = $note->get($key);

            if ((!is_string($ownerKey) && !is_int($ownerKey)) || $ownerKey === '') {
                continue;
            }

            $ownerKeyStr = (string) $ownerKey;
            $ownerKeyMap[$ownerKeyStr] = $ownerKeyStr;
        }

        if ($ownerKeyMap === []) {
            foreach ($notes as $note) {
                $note->setLinkMultipleFieldData(
                    $field,
                    [],
                    (object) [],
                    $hasType ? (object) [] : null,
                );
            }

            return;
        }

        $orderParams = $this->getRelationOrderParams($noteDefs, $relationDefs, $foreignEntityDefs, $field);
        $orderBy = $orderParams['orderBy'] ?? null;
        $order = $orderParams['order'] ?? null;

        if ($this->hasRelationAliasOrder($orderBy)) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $selectAttributes = [Attribute::ID, Field::NAME];

        if ($hasType) {
            $selectAttributes[] = 'type';
        }

        /** @var string[] $orderColumns */
        $orderColumns = [];

        if (is_string($orderBy)) {
            $orderColumns[] = $orderBy;
        } elseif ($orderBy instanceof Order) {
            $col = $orderBy->getExpression()->getValue();

            if ($col !== '') {
                $orderColumns[] = $col;
            }
        } elseif ($orderBy instanceof Expr) {
            $col = $orderBy->getValue();

            if ($col !== '') {
                $orderColumns[] = $col;
            }
        } elseif (is_array($orderBy)) {
            foreach ($orderBy as $item) {
                $col = null;

                if (is_string($item)) {
                    $col = $item;
                } elseif ($item instanceof Order) {
                    $col = $item->getExpression()->getValue();
                } elseif ($item instanceof Expr) {
                    $col = $item->getValue();
                } elseif (is_array($item) && isset($item[0])) {
                    $col = match (true) {
                        $item[0] instanceof Order => $item[0]->getExpression()->getValue(),
                        $item[0] instanceof Expr => $item[0]->getValue(),
                        default => $item[0],
                    };
                }

                if (is_string($col) && $col !== '') {
                    $orderColumns[] = $col;
                }
            }
        }

        foreach ($orderColumns as $col) {
            if (str_contains($col, '.')) {
                continue;
            }

            if ($this->isPhpComputedAttribute($foreignEntityDefs, $col)) {
                $this->fallbackLoadNoteLinkMultiple($notes, $field);

                return;
            }

            if (
                !in_array($col, $selectAttributes, true) &&
                $foreignEntityDefs->hasAttribute($col)
            ) {
                $selectAttributes[] = $col;
            }
        }

        $fromAlias = lcfirst($foreignEntityType);
        $middleAlias = $middleName !== null ? lcfirst($middleName) : '';

        if ($middleName !== null && $middleAlias === $fromAlias) {
            $middleAlias .= 'Middle';
        }

        $foreignKey = $this->resolveForeignKey($relationDefs, $relType, $foreignEntityDefs);
        $foreignType = $this->resolveForeignType($relationDefs);
        $nearKey = $relationDefs->hasMidKey() ? $relationDefs->getMidKey() : lcfirst(Note::ENTITY_TYPE) . 'Id';
        $distantKey = $relationDefs->hasForeignMidKey()
            ? $relationDefs->getForeignMidKey()
            : lcfirst($foreignEntityType) . 'Id';

        /** @var array<int, Selection|string> $selectItems */
        $selectItems = [];

        foreach ($selectAttributes as $attr) {
            $selectItems[] = $attr;
        }

        $selectItems[] = $relType === Entity::MANY_MANY
            ? Selection::create(Expr::column($middleAlias . '.' . $nearKey), self::OWNER_ID_ALIAS)
            : Selection::create(Expr::column($foreignKey), self::OWNER_ID_ALIAS);

        $foreignPrototype = $this->entityManager->getEntityFactory()->create($foreignEntityType);
        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        /**
         * @var array<string, array{
         *     ids: string[],
         *     names: stdClass,
         *     types: stdClass,
         * }> $groupedRows
         */
        $groupedRows = [];

        foreach (array_chunk(array_values($ownerKeyMap), self::BATCH_SIZE) as $chunk) {
            $selectBuilder = $queryBuilder
                ->select()
                ->from($foreignEntityType, $fromAlias)
                ->select($selectItems);

            if ($relType === Entity::MANY_MANY) {
                $selectBuilder->join(
                    ucfirst((string) $middleName),
                    $middleAlias,
                    [
                        $middleAlias . '.' . $distantKey . ':' => $fromAlias . '.' . $foreignKey,
                        $middleAlias . '.' . $nearKey => $chunk,
                        $middleAlias . '.' . Attribute::DELETED => false,
                    ],
                );
            } else {
                $selectBuilder->where([$foreignKey => $chunk]);

                if ($relType === Entity::HAS_CHILDREN) {
                    $selectBuilder->where([$foreignType => Note::ENTITY_TYPE]);
                }

                if (is_array($relationConditions) && $relationConditions !== []) {
                    $selectBuilder->where($relationConditions);
                }
            }

            if ($orderBy !== null && $orderBy !== []) {
                /** @var Order|Expr|string|array<int, string[]>|string[] $orderByParam */
                $orderByParam = $orderBy;
                $selectBuilder->order($orderByParam, $order);
            }

            $sth = $queryExecutor->execute($selectBuilder->build());

            while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                $rawOwnerId = $row[self::OWNER_ID_ALIAS] ?? null;
                $rawId = $row[Attribute::ID] ?? null;

                if (
                    (!is_string($rawOwnerId) && !is_int($rawOwnerId)) ||
                    $rawOwnerId === '' ||
                    (!is_string($rawId) && !is_int($rawId)) ||
                    $rawId === ''
                ) {
                    continue;
                }

                $ownerId = (string) $rawOwnerId;
                $id = (string) $rawId;

                unset($row[self::OWNER_ID_ALIAS]);
                $row[Attribute::ID] = $id;

                $rowEntity = clone $foreignPrototype;
                $rowEntity->setMultiple($row);
                $rowEntity->setAsFetched();

                if (!isset($groupedRows[$ownerId])) {
                    $groupedRows[$ownerId] = [
                        'ids' => [],
                        'names' => (object) [],
                        'types' => (object) [],
                    ];
                }

                $groupedRows[$ownerId]['ids'][] = $id;
                $groupedRows[$ownerId]['names']->$id = $rowEntity->get(Field::NAME);

                if ($hasType) {
                    $groupedRows[$ownerId]['types']->$id = $rowEntity->get('type');
                }
            }
        }

        foreach ($notes as $note) {
            $ownerKey = $note->get($key);
            $ownerKeyStr = (is_string($ownerKey) || is_int($ownerKey)) && $ownerKey !== ''
                ? (string) $ownerKey
                : null;
            $data = $ownerKeyStr !== null ? ($groupedRows[$ownerKeyStr] ?? null) : null;

            $ids = $data['ids'] ?? [];
            $names = $data !== null ? clone $data['names'] : (object) [];
            $types = $hasType ? ($data !== null ? clone $data['types'] : (object) []) : null;

            $note->setLinkMultipleFieldData($field, $ids, $names, $types);
        }
    }

    /**
     * @param Note[] $notes
     */
    private function fallbackLoadNoteLinkMultiple(array $notes, string $field): void
    {
        foreach ($notes as $note) {
            $note->loadLinkMultipleField($field);
        }
    }

    private function isPhpComputedAttribute(EntityDefs $entityDefs, string $attribute): bool
    {
        if (!$entityDefs->hasAttribute($attribute)) {
            return false;
        }

        $attrDefs = $entityDefs->getAttribute($attribute);

        return
            $attrDefs->isNotStorable() &&
            $attrDefs->getType() !== Entity::FOREIGN &&
            !$attrDefs->getParam('select');
    }

    /**
     * @return ?array{
     *     orderBy: Order|Expr|string|array<mixed>,
     *     order: (Order::ASC|Order::DESC)|null,
     * }
     */
    private function getRelationOrderParams(
        EntityDefs $entityDefs,
        RelationDefs $relationDefs,
        EntityDefs $foreignEntityDefs,
        string $field,
    ): ?array {
        $idsAttribute = $field . 'Ids';

        if ($entityDefs->hasAttribute($idsAttribute)) {
            $idsAttrDefs = $entityDefs->getAttribute($idsAttribute);
            $attrOrderBy = $idsAttrDefs->getParam('orderBy');

            if ($this->isValidOrderBy($attrOrderBy)) {
                /** @var Order|Expr|string|array<mixed> $attrOrderBy */
                $direction = $this->normalizeOrderDirection($idsAttrDefs->getParam('orderDirection'));

                return [
                    'orderBy' => $attrOrderBy,
                    'order' => $attrOrderBy instanceof Order ? $direction : ($direction ?? Order::ASC),
                ];
            }
        }

        $relOrderBy = $relationDefs->getParam('orderBy');

        if ($this->isValidOrderBy($relOrderBy)) {
            /** @var Order|Expr|string|array<mixed> $relOrderBy */
            $direction = $this->normalizeOrderDirection($relationDefs->getParam('order'));

            return [
                'orderBy' => $relOrderBy,
                'order' => $relOrderBy instanceof Order ? $direction : ($direction ?? Order::ASC),
            ];
        }

        $collectionDefs = $foreignEntityDefs->getParam('collection');

        if (!is_array($collectionDefs)) {
            return null;
        }

        $colOrderBy = $collectionDefs['orderBy'] ?? null;
        $colOrder = $collectionDefs['order'] ?? Order::ASC;

        if (!is_string($colOrderBy) || $colOrderBy === '' || !$foreignEntityDefs->hasAttribute($colOrderBy)) {
            return null;
        }

        return [
            'orderBy' => $colOrderBy,
            'order' => $this->normalizeOrderDirection($colOrder) ?? Order::ASC,
        ];
    }

    private function isValidOrderBy(mixed $orderBy): bool
    {
        if (is_string($orderBy)) {
            return $orderBy !== '';
        }

        if (is_array($orderBy)) {
            return $orderBy !== [];
        }

        if ($orderBy instanceof Order) {
            return $orderBy->getExpression()->getValue() !== '';
        }

        if ($orderBy instanceof Expr) {
            return $orderBy->getValue() !== '';
        }

        return false;
    }

    /**
     * @param Order|Expr|string|array<mixed>|null $orderBy
     */
    private function hasRelationAliasOrder(Order|Expr|string|array|null $orderBy): bool
    {
        if (is_string($orderBy)) {
            return str_contains($orderBy, '@relation.');
        }

        if ($orderBy instanceof Order) {
            return str_contains($orderBy->getExpression()->getValue(), '@relation.');
        }

        if ($orderBy instanceof Expr) {
            return str_contains($orderBy->getValue(), '@relation.');
        }

        if (!is_array($orderBy)) {
            return false;
        }

        foreach ($orderBy as $item) {
            if (is_string($item) && str_contains($item, '@relation.')) {
                return true;
            }

            if ($item instanceof Order && str_contains($item->getExpression()->getValue(), '@relation.')) {
                return true;
            }

            if ($item instanceof Expr && str_contains($item->getValue(), '@relation.')) {
                return true;
            }

            if (is_array($item) && isset($item[0])) {
                $expr = match (true) {
                    $item[0] instanceof Order => $item[0]->getExpression()->getValue(),
                    $item[0] instanceof Expr => $item[0]->getValue(),
                    default => $item[0],
                };

                if (is_string($expr) && str_contains($expr, '@relation.')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return (Order::ASC|Order::DESC)|null
     */
    private function normalizeOrderDirection(mixed $direction): ?string
    {
        if (is_bool($direction)) {
            return $direction ? Order::DESC : Order::ASC;
        }

        if (!is_string($direction) || $direction === '') {
            return null;
        }

        return strtoupper($direction) === Order::DESC ? Order::DESC : Order::ASC;
    }

    private function resolveForeignKey(
        RelationDefs $relationDefs,
        string $relType,
        EntityDefs $foreignEntityDefs,
    ): string {
        if ($relType === Entity::MANY_MANY) {
            $foreignKey = $relationDefs->hasForeignKey() ? $relationDefs->getForeignKey() : '';

            return $foreignKey !== '' ? $foreignKey : Attribute::ID;
        }

        if ($relType === Entity::HAS_CHILDREN) {
            if ($relationDefs->hasForeignKey() && $relationDefs->getForeignKey() !== '') {
                return $relationDefs->getForeignKey();
            }

            if ($relationDefs->hasForeignRelationName() && $relationDefs->getForeignRelationName() !== '') {
                return $relationDefs->getForeignRelationName() . 'Id';
            }

            return 'parentId';
        }

        $foreignKey = $relationDefs->hasForeignKey() ? $relationDefs->getForeignKey() : '';

        if ($foreignKey !== '') {
            return $foreignKey;
        }

        if ($relationDefs->hasForeignRelationName()) {
            $foreignRelName = $relationDefs->getForeignRelationName();

            if ($foreignRelName !== '') {
                if (
                    $foreignEntityDefs->hasRelation($foreignRelName) &&
                    $foreignEntityDefs->getRelation($foreignRelName)->getType() === Entity::BELONGS_TO &&
                    $foreignEntityDefs->getRelation($foreignRelName)->hasKey()
                ) {
                    $inverseKey = $foreignEntityDefs->getRelation($foreignRelName)->getKey();

                    if ($inverseKey !== '') {
                        return $inverseKey;
                    }
                }

                return $foreignRelName . 'Id';
            }
        }

        return lcfirst(Note::ENTITY_TYPE) . 'Id';
    }

    private function resolveForeignType(RelationDefs $relationDefs): string
    {
        $foreignType = $relationDefs->getParam('foreignType');

        if (is_string($foreignType) && $foreignType !== '') {
            return $foreignType;
        }

        if ($relationDefs->hasForeignRelationName() && $relationDefs->getForeignRelationName() !== '') {
            return $relationDefs->getForeignRelationName() . 'Type';
        }

        return 'parentType';
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function getNotReadCount(User $user): int
    {
        $searchParams = SearchParams::create();

        $queryBuilder = $this->isGroupingEnabled($user) ?
            $this->prepareGroupingQueryBuilder($user, $searchParams, true) :
            $this->prepareQueryBuilder($user, $searchParams, true);

        $countQuery = $this->entityManager->getQueryBuilder()
            ->select()
            ->fromQuery($queryBuilder->build(), 'q')
            ->select('COUNT:(q.id)', 'c')
            ->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($countQuery);

        $row = $sth->fetch(PDO::FETCH_ASSOC);

        $count = $row['c'] ?? null;

        if (is_string($count) && is_numeric($count)) {
            $count = (int) $count;
        }

        if (!is_int($count)) {
            throw new UnexpectedValueException();
        }

        return $count;
    }

    public function markAllRead(string $userId): bool
    {
        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Notification::ENTITY_TYPE)
            ->set(['read' => true])
            ->where([
                'userId' => $userId,
                'read' => false,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);

        return true;
    }

    /**
     * @return string[]
     */
    private function getIgnoreScopeList(): array
    {
        $ignoreScopeList = [];

        $scopes = $this->metadata->get('scopes', []);

        foreach ($scopes as $scope => $item) {
            if (empty($item['entity'])) {
                continue;
            }

            if (empty($item['object'])) {
                continue;
            }

            if (!$this->acl->checkScope($scope)) {
                $ignoreScopeList[] = $scope;
            }
        }

        return $ignoreScopeList;
    }

    private function getNoteId(Notification $entity): ?string
    {
        $noteId = null;

        $data = $entity->getData();

        if ($data) {
            $noteId = $data->noteId ?? null;
        }

        if ($entity->getRelated()?->getEntityType() === Note::ENTITY_TYPE) {
            $noteId = $entity->getRelated()->getId();
        }

        return $noteId;
    }

    private function getActionIdWhere(string $userId): WhereItem
    {
        return Cond::or(
            Expr::isNull(Expr::column('actionId')),
            Cond::and(
                Expr::isNotNull(Expr::column('actionId')),
                Cond::not(
                    Cond::exists(
                        SelectBuilder::create()
                            ->from(Notification::ENTITY_TYPE, 'sub')
                            ->select('id')
                            ->where(
                                Cond::equal(
                                    Expr::column('sub.actionId'),
                                    Expr::column('notification.actionId')
                                )
                            )
                            ->where(
                                Cond::less(
                                    Expr::column('sub.number'),
                                    Expr::column('notification.number')
                                )
                            )
                            ->where([Notification::ATTR_USER_ID => $userId])
                            ->build()
                    )
                )
            )
        );
    }

    /**
     * @param EntityCollection<Notification> $collection
     * @return array<int|string, int>
     */
    private function getActionGroupedCountMap(EntityCollection $collection, string $userId): array
    {
        if (!$this->isActionGroupingEnabled()) {
            return [];
        }

        /** @var array<string, string> $actionIdMap */
        $actionIdMap = [];

        foreach ($collection as $notification) {
            $actionId = $notification->getActionId();

            if ($actionId !== null && $actionId !== '') {
                $actionIdMap[$actionId] = $actionId;
            }
        }

        if ($actionIdMap === []) {
            return [];
        }

        /** @var array<int|string, int> $groupedCountMap */
        $groupedCountMap = [];

        foreach (array_chunk(array_values($actionIdMap), self::BATCH_SIZE) as $chunk) {
            $countsQuery = SelectBuilder::create()
                ->from(Notification::ENTITY_TYPE)
                ->select(Expr::count(Expr::column(Attribute::ID)), 'count')
                ->select(Expr::column(Notification::ATTR_ACTION_ID))
                ->where([
                    Notification::ATTR_ACTION_ID => $chunk,
                    Notification::ATTR_USER_ID => $userId,
                ])
                ->group(Expr::column(Notification::ATTR_ACTION_ID))
                ->build();

            $rows = $this->entityManager->getQueryExecutor()->execute($countsQuery)->fetchAll();

            foreach ($rows as $row) {
                $actionId = $row[Notification::ATTR_ACTION_ID] ?? null;

                if ((!is_string($actionId) && !is_int($actionId)) || $actionId === '') {
                    continue;
                }

                $groupedCountMap[(string) $actionId] = (int) ($row['count'] ?? 0);
            }
        }

        return $groupedCountMap;
    }

    private function isActionGroupingEnabled(): bool
    {
        // @todo Param in preferences?
        return (bool) ($this->config->get('notificationGrouping') ?? true);
    }

    private function prepareSetFields(Notification $entity): void
    {
        $relatedName = $entity->getData()->relatedName ?? null;
        $createdByName = $entity->getData()->createdByName ?? null;

        if ($entity->getRelated() && $relatedName !== null) {
            $entity->set('relatedName', $relatedName);
        }

        if ($entity->getCreatedBy() && $createdByName !== null) {
            $entity->set('createdByName', $createdByName);
        }
    }

    private function isGroupingEnabled(User $user): bool
    {
        return $this->preferencesProvider->tryGet($user->getId())?->get('notificationGrouping') ?? false;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareGroupingQueryBuilder(
        User $user,
        SearchParams $searchParams,
        bool $notRead = false,
        ?string $beforeNumber = null,
    ): UnionBuilder {

        $noteGroupBuilder = $this->prepareNoteGroupBuilder(
            searchParams: $searchParams,
            user: $user,
            notRead: $notRead,
            beforeNumber: $beforeNumber,
        );

        $emailGroupBuilder = $this->prepareEmailGroupBuilder(
            searchParams: $searchParams,
            user: $user,
            notRead: $notRead,
            beforeNumber: $beforeNumber,
        );

        $restBuilder = $this->prepareRestBuilder(
            searchParams: $searchParams,
            user: $user,
            notRead: $notRead,
            beforeNumber: $beforeNumber,
        );

        return UnionBuilder::create()
            ->query($noteGroupBuilder->build())
            ->query($emailGroupBuilder->build())
            ->query($restBuilder->build())
            ->order(Notification::ATTR_NUMBER, Order::DESC);
    }

    /**
     * @param RDBSelectBuilder<Notification>|SelectBuilder $builder
     */
    private function applyRelatedAccess(RDBSelectBuilder|SelectBuilder $builder): void
    {
        $ignoreScopeList = $this->getIgnoreScopeList();

        if ($ignoreScopeList === []) {
            return;
        }

        $builder->where([
            'OR' => [
                Notification::ATTR_RELATED_PARENT_TYPE => null,
                Notification::ATTR_RELATED_PARENT_TYPE . '!=' => $ignoreScopeList,
            ],
        ]);
    }

    /**
     * @return EntityCollection<Notification>
     */
    private function fetchAndPrepareCollectionFromUnion(Union $query): EntityCollection
    {
        $sth = $this->entityManager->getQueryExecutor()->execute($query);

        /** @var EntityCollection<Notification> $collection */
        $collection = $this->entityManager->getCollectionFactory()->create(Notification::ENTITY_TYPE);

        while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
            $entity = $this->entityManager->getRDBRepositoryByClass(Notification::class)->getNew();

            $entity->setMultiple($row);
            $entity->setAsFetched();

            $collection[] = $entity;
        }

        return $collection;
    }

    /**
     * @return Selection[]
     */
    private function getNullNoGroupSelections(): array
    {
        return array_map(function ($attribute) {
            $raw = null;

            if ($attribute === Attribute::DELETED) {
                $raw = false;
            }

            return Selection::create(Expr::value($raw), $attribute);
        }, $this->noGroupAttributes);
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareQueryBuilder(
        User $user,
        SearchParams $searchParams,
        bool $notRead = false,
        ?string $beforeNumber = null,
    ): SelectBuilder {

        $builder = $this->selectBuilderFactory
            ->create()
            ->from(Notification::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withComplexExpressionsForbidden()
            ->buildQueryBuilder()
            ->where([Notification::ATTR_USER_ID => $user->getId()])
            ->order(Notification::ATTR_NUMBER, SearchParams::ORDER_DESC);

        if ($notRead) {
            $builder->where([Notification::ATTR_READ => false]);
        }

        if ($beforeNumber) {
            $builder->where([Notification::ATTR_NUMBER . '<' => $beforeNumber]);
        }

        $this->applyRelatedAccess($builder);

        if ($this->isActionGroupingEnabled()) {
            $builder->where($this->getActionIdWhere($user->getId()));
        }

        return $builder;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareNoteGroupBuilder(
        SearchParams $searchParams,
        User $user,
        bool $notRead,
        ?string $beforeNumber,
    ): SelectBuilder {

        if ($searchParams->getMaxSize() !== null) {
            $searchParams = $searchParams->withMaxSize($searchParams->getMaxSize() + 1);
        }

        $builder = $this->selectBuilderFactory
            ->create()
            ->from(Notification::ENTITY_TYPE)
            ->withComplexExpressionsForbidden()
            ->withSearchParams($searchParams)
            ->buildQueryBuilder()
            ->select([
                Selection::create(
                    Expr::value(Notification::GROUP_TYPE_RECORD),
                    self::COLUMN_GROUP_TYPE
                ),
                Selection::create(
                    Expr::concat(
                        Expr::value(Notification::GROUP_TYPE_RECORD),
                        Expr::value('_'),
                        Expr::column(Notification::ATTR_RELATED_PARENT_TYPE),
                        Expr::value('_'),
                        Expr::column(Notification::ATTR_RELATED_PARENT_ID),
                    ),
                    Attribute::ID
                ),
                Selection::create(
                    $this->getMaxNumberExpr(),
                    Notification::ATTR_NUMBER
                ),
                Notification::ATTR_RELATED_PARENT_ID,
                Notification::ATTR_RELATED_PARENT_TYPE,
                Selection::create(
                    Expr::switch(
                        Expr::greater(
                            Expr::sum(
                                Expr::switch(
                                    Expr::column(Notification::ATTR_READ),
                                    Expr::value(0),
                                    Expr::value(1),
                                ),
                            ),
                            0
                        ),
                        Expr::value(false),
                        Expr::value(true),
                    ),
                    Notification::ATTR_READ
                ),
                Selection::create(
                    Expr::sum(
                        Expr::switch(
                            Expr::column(Notification::ATTR_READ),
                            Expr::value(0),
                            Expr::value(1),
                        ),
                    ),
                    self::COLUMN_GROUP_UNREAD_COUNT
                ),
                Selection::create(
                    Expr::max(Expr::column(Field::CREATED_AT)),
                    Field::CREATED_AT,
                ),
                Selection::create(
                    Expr::switch(
                        Expr::greater(
                            Expr::sum(
                                Expr::switch(
                                    Expr::and(
                                        Expr::not(Expr::column(Notification::ATTR_READ)),
                                        Expr::column(Notification::FIELD_IS_FEATURED),
                                    ),
                                    Expr::value(1),
                                    Expr::value(0),
                                ),
                            ),
                            0
                        ),
                        true,
                        false,
                    ),
                    Notification::FIELD_IS_FEATURED
                ),
                ...$this->getNullNoGroupSelections(),
            ])
            ->where([
                Notification::ATTR_RELATED_PARENT_ID . '!=' => null,
                Notification::FIELD_TYPE => $this->getRecordGroupNoteTypes(),
            ])
            ->where([Notification::ATTR_USER_ID => $user->getId()])
            ->group(Notification::ATTR_RELATED_PARENT_ID)
            ->group(Notification::ATTR_RELATED_PARENT_TYPE)
            ->order([])
            ->order($this->getMaxNumberExpr(), Order::DESC);

        if ($beforeNumber) {
            $builder->having(
                Cond::less(
                    $this->getMaxNumberExpr(),
                    Expr::value($beforeNumber)
                )
            );
        }

        $this->applyRelatedAccess($builder);

        if ($notRead) {
            $builder->where([Notification::ATTR_READ => false]);
        }

        return $builder;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareEmailGroupBuilder(
        SearchParams $searchParams,
        User $user,
        bool $notRead,
        ?string $beforeNumber,
    ): SelectBuilder {

        if ($searchParams->getMaxSize() !== null) {
            $searchParams = $searchParams->withMaxSize($searchParams->getMaxSize() + 1);
        }

        $builder = $this->selectBuilderFactory
            ->create()
            ->from(Notification::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withComplexExpressionsForbidden()
            ->buildQueryBuilder()
            ->select([
                Selection::create(
                    Expr::value(Notification::GROUP_TYPE_EMAIL_RECEIVED),
                    self::COLUMN_GROUP_TYPE
                ),
                Selection::create(
                    Expr::concat(
                        Expr::value(Notification::GROUP_TYPE_EMAIL_RECEIVED),
                        Expr::value('_'),
                    ),
                    Attribute::ID
                ),
                Selection::create(
                    $this->getMaxNumberExpr(),
                    Notification::ATTR_NUMBER
                ),
                Selection::create(
                    Expr::value(null),
                    Notification::ATTR_RELATED_PARENT_ID,
                ),
                Selection::create(
                    Expr::value(null),
                    Notification::ATTR_RELATED_PARENT_TYPE,
                ),
                Selection::create(
                    Expr::switch(
                        Expr::greater(
                            Expr::sum(
                                Expr::switch(
                                    Expr::column(Notification::ATTR_READ),
                                    Expr::value(0),
                                    Expr::value(1),
                                ),
                            ),
                            0
                        ),
                        Expr::value(false),
                        Expr::value(true),
                    ),
                    Notification::ATTR_READ
                ),
                Selection::create(
                    Expr::sum(
                        Expr::switch(
                            Expr::column(Notification::ATTR_READ),
                            Expr::value(0),
                            Expr::value(1),
                        ),
                    ),
                    self::COLUMN_GROUP_UNREAD_COUNT
                ),
                Selection::create(
                    Expr::max(Expr::column(Field::CREATED_AT)),
                    Field::CREATED_AT,
                ),
                Selection::create(
                    Expr::value(false),
                    Notification::FIELD_IS_FEATURED,
                ),
                ...$this->getNullNoGroupSelections(),
            ])
            ->where([
                Notification::FIELD_TYPE => Notification::TYPE_EMAIL_RECEIVED,
            ])
            ->where([Notification::ATTR_USER_ID => $user->getId()])
            ->group(Notification::FIELD_TYPE)
            ->order([])
            ->order($this->getMaxNumberExpr(), Order::DESC);

        if ($beforeNumber) {
            $builder->having(
                Cond::less(
                    $this->getMaxNumberExpr(),
                    Expr::value($beforeNumber)
                )
            );
        }

        if ($notRead) {
            $builder->where([Notification::ATTR_READ => false]);
        }

        return $builder;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareRestBuilder(
        SearchParams $searchParams,
        User $user,
        bool $notRead,
        ?string $beforeNumber,
    ): SelectBuilder {

        if ($searchParams->getMaxSize() !== null) {
            $searchParams = $searchParams->withMaxSize($searchParams->getMaxSize() + 1);
        }

        $builder = $this->selectBuilderFactory
            ->create()
            ->from(Notification::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withComplexExpressionsForbidden()
            ->buildQueryBuilder()
            ->select([
                Selection::create(
                    Expr::value(null),
                    self::COLUMN_GROUP_TYPE,
                ),
                Attribute::ID,
                Notification::ATTR_NUMBER,
                Notification::ATTR_RELATED_PARENT_ID,
                Notification::ATTR_RELATED_PARENT_TYPE,
                Notification::ATTR_READ,
                Selection::create(
                    Expr::switch(
                        Expr::column(Notification::ATTR_READ),
                        Expr::value(0),
                        Expr::value(1),
                    ),
                    self::COLUMN_GROUP_UNREAD_COUNT
                ),
                Field::CREATED_AT,
                Selection::create(
                    Expr::value(null),
                    Notification::FIELD_IS_FEATURED,
                ),
                ...$this->noGroupAttributes,
            ])
            ->where([
                [
                    'OR' => [
                        Notification::FIELD_TYPE . '!=' => $this->getRecordGroupNoteTypes(),
                        Notification::ATTR_RELATED_PARENT_ID => null,
                    ],
                ],
                Notification::FIELD_TYPE . '!=' => Notification::TYPE_EMAIL_RECEIVED,
            ])
            ->where([Notification::ATTR_USER_ID => $user->getId()])
            ->order([])
            ->order(Notification::ATTR_NUMBER, Order::DESC);

        if ($notRead) {
            $builder->where([Notification::ATTR_READ => false]);
        }

        if ($beforeNumber) {
            $builder->where([Notification::ATTR_NUMBER . '<' => $beforeNumber]);
        }

        return $builder;
    }

    private function getMaxNumberExpr(): Expr
    {
        return Expr::max(Expr::column(Notification::ATTR_NUMBER));
    }

    /**
     * @internal
     * @return string[]
     */
    public function getRecordGroupNoteTypes(): array
    {
        return [
            Notification::TYPE_NOTE,
            Notification::TYPE_USER_REACTION,
            Notification::TYPE_COLLABORATING,
            'EventAttendee',
        ];
    }
}
