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

namespace tests\unit\Espo\Tools\Notification;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Field\Link;
use Espo\Core\Field\LinkParent;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Defs\AttributeParam;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\ORM\Value\ValueAccessor;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Notification\RecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\User\PreferencesProvider;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class RecordServiceTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $rawDefsMap = [];
    /** @var array<string, EntityDefs> */
    private array $defsMap = [];
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var OrmDefs&MockObject */
    private OrmDefs $ormDefs;
    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;
    /** @var EntityFactory&MockObject */
    private EntityFactory $entityFactory;
    /** @var Acl&MockObject */
    private Acl $acl;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var NoteAccessControl&MockObject */
    private NoteAccessControl $noteAccessControl;
    /** @var SelectBuilderFactory&MockObject */
    private SelectBuilderFactory $selectBuilderFactory;
    /** @var Config&MockObject */
    private Config $config;
    /** @var PreferencesProvider&MockObject */
    private PreferencesProvider $preferencesProvider;
    private RecordService $service;

    protected function setUp(): void
    {
        $this->rawDefsMap = [
            Notification::ENTITY_TYPE => [
                'fields' => [
                    'related' => ['type' => FieldType::LINK_PARENT],
                    'relatedParent' => ['type' => FieldType::LINK_PARENT],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'number' => ['type' => AttributeType::INT],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'read' => ['type' => AttributeType::BOOL],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'actionId' => ['type' => AttributeType::VARCHAR],
                    'data' => ['type' => AttributeType::JSON_OBJECT],
                    'noteData' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'message' => ['type' => AttributeType::TEXT],
                    'createdAt' => ['type' => AttributeType::DATETIME],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                    'createdByName' => ['type' => AttributeType::FOREIGN, 'notStorable' => true],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'relatedName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'relatedParentId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedParentType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'relatedParentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'groupType' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'groupedCount' => ['type' => AttributeType::INT, 'notStorable' => true],
                    'groupedUnreadCount' => ['type' => AttributeType::INT, 'notStorable' => true],
                    'isFeatured' => ['type' => AttributeType::BOOL],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'createdBy' => ['type' => RelationType::BELONGS_TO, 'entity' => User::ENTITY_TYPE],
                    'related' => ['type' => RelationType::BELONGS_TO_PARENT],
                    'relatedParent' => ['type' => RelationType::BELONGS_TO_PARENT],
                ],
            ],
            Note::ENTITY_TYPE => [
                'fields' => [
                    'parent' => ['type' => FieldType::LINK_PARENT],
                    'related' => ['type' => FieldType::LINK_PARENT],
                    'attachments' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
                    'users' => ['type' => FieldType::LINK_MULTIPLE],
                    'teams' => ['type' => FieldType::LINK_MULTIPLE],
                    'portals' => ['type' => FieldType::LINK_MULTIPLE],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'post' => ['type' => AttributeType::TEXT],
                    'data' => ['type' => AttributeType::JSON_OBJECT],
                    'targetType' => ['type' => AttributeType::VARCHAR],
                    'isGlobal' => ['type' => AttributeType::BOOL],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'parentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'relatedName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'attachmentsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                        'orderBy' => [
                            [Field::CREATED_AT, Order::ASC],
                            [Field::NAME, Order::ASC],
                        ],
                    ],
                    'attachmentsNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'attachmentsTypes' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'usersIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'usersNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'teamsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'teamsNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'portalsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'portalsNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'parent' => ['type' => RelationType::BELONGS_TO_PARENT],
                    'related' => ['type' => RelationType::BELONGS_TO_PARENT],
                    'attachments' => [
                        'type' => RelationType::HAS_CHILDREN,
                        'entity' => Attachment::ENTITY_TYPE,
                        'foreignKey' => 'parentId',
                        'foreignType' => 'parentType',
                        'foreign' => 'parent',
                        'conditions' => [
                            'OR' => [
                                ['field' => null],
                                ['field' => 'attachments'],
                            ],
                        ],
                    ],
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => User::ENTITY_TYPE,
                        'relationName' => 'noteUser',
                        'key' => 'id',
                        'foreignKey' => 'id',
                        'midKeys' => ['noteId', 'userId'],
                        'foreign' => 'notes',
                    ],
                    'teams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => Team::ENTITY_TYPE,
                        'relationName' => 'noteTeam',
                        'key' => 'id',
                        'foreignKey' => 'id',
                        'midKeys' => ['noteId', 'teamId'],
                        'foreign' => 'notes',
                    ],
                    'portals' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => Portal::ENTITY_TYPE,
                        'relationName' => 'notePortal',
                        'key' => 'id',
                        'foreignKey' => 'id',
                        'midKeys' => ['noteId', 'portalId'],
                        'foreign' => 'notes',
                    ],
                ],
            ],
            Attachment::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'field' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'createdAt' => ['type' => AttributeType::DATETIME],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'parent' => ['type' => RelationType::BELONGS_TO_PARENT],
                ],
                'collection' => [
                    'orderBy' => 'createdAt',
                    'order' => 'desc',
                ],
            ],
            User::ENTITY_TYPE => [
                'fields' => [
                    'teams' => ['type' => FieldType::LINK_MULTIPLE],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'userName' => ['type' => AttributeType::VARCHAR],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'teamsIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'name' => [
                        'type' => AttributeType::VARCHAR,
                        'notStorable' => true,
                        'select' => [
                            'select' => "NULLIF:(TRIM:(CONCAT:(IFNULL:(firstName, ''), ' ', IFNULL:(lastName, ''))), '')",
                        ],
                        'dependeeAttributeList' => ['userName'],
                    ],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'notes' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => Note::ENTITY_TYPE,
                        'relationName' => 'noteUser',
                        'foreign' => 'users',
                    ],
                ],
                'collection' => [
                    'orderBy' => 'userName',
                    'order' => 'asc',
                ],
            ],
            Team::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'notes' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => Note::ENTITY_TYPE,
                        'relationName' => 'noteTeam',
                        'foreign' => 'teams',
                    ],
                ],
                'collection' => [
                    'orderBy' => 'name',
                    'order' => 'asc',
                ],
            ],
            Portal::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'notes' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => Note::ENTITY_TYPE,
                        'relationName' => 'notePortal',
                        'foreign' => 'portals',
                    ],
                ],
                'collection' => [
                    'orderBy' => 'name',
                    'order' => 'asc',
                ],
            ],
            'Account' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'Case' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'Lead' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'PhpComputedParent' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'code' => ['type' => AttributeType::VARCHAR],
                    'name' => [
                        'type' => AttributeType::VARCHAR,
                        'notStorable' => true,
                    ],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'NamelessParent' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'NonRdbParent' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'NoteUser' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'noteId' => ['type' => AttributeType::FOREIGN_ID],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'NoteTeam' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'noteId' => ['type' => AttributeType::FOREIGN_ID],
                    'teamId' => ['type' => AttributeType::FOREIGN_ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'NotePortal' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'noteId' => ['type' => AttributeType::FOREIGN_ID],
                    'portalId' => ['type' => AttributeType::FOREIGN_ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ];

        $this->rebuildDefs();

        $this->ormDefs = $this->createMock(OrmDefs::class);
        $this->ormDefs
            ->method('hasEntity')
            ->willReturnCallback(fn (string $type): bool => isset($this->defsMap[$type]));
        $this->ormDefs
            ->method('getEntity')
            ->willReturnCallback(fn (string $type): EntityDefs => $this->defsMap[$type]);

        $this->queryExecutor = $this->createMock(QueryExecutor::class);
        $this->entityFactory = $this->createMock(EntityFactory::class);
        $this->entityFactory
            ->method('create')
            ->willReturnCallback(fn (string $entityType): CoreEntity => $this->createPrototypeEntity($entityType));

        $this->entityManager = $this->createMock(EntityManager::class);
        $this->entityManager->method('getDefs')->willReturn($this->ormDefs);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $this->entityManager->method('getEntityFactory')->willReturn($this->entityFactory);

        $this->acl = $this->createMock(Acl::class);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('tryCheck')->willReturn(true);
        $this->acl->method('checkField')->willReturn(true);
        $this->acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $this->acl->method('checkAdmin')->willReturn(false);

        $this->metadata = $this->createMock(Metadata::class);
        $this->metadata->method('get')->willReturn([]);
        $this->noteAccessControl = $this->createMock(NoteAccessControl::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $this->config = $this->createMock(Config::class);
        $this->preferencesProvider = $this->createMock(PreferencesProvider::class);

        $this->service = new RecordService(
            $this->entityManager,
            $this->acl,
            $this->metadata,
            $this->noteAccessControl,
            $this->selectBuilderFactory,
            $this->config,
            $this->preferencesProvider,
        );
    }

    private function rebuildDefs(): void
    {
        $this->defsMap = [];

        foreach ($this->rawDefsMap as $type => $raw) {
            $this->defsMap[$type] = EntityDefs::fromRaw($raw, $type);
        }
    }

    private function createPrototypeEntity(string $entityType): CoreEntity
    {
        $defs = $this->rawDefsMap[$entityType] ?? ['attributes' => ['id' => ['type' => AttributeType::ID]]];

        return match ($entityType) {
            User::ENTITY_TYPE => new User(
                User::ENTITY_TYPE,
                $defs,
                $this->entityManager,
                $this->createMock(OrmHelper::class),
            ),
            Team::ENTITY_TYPE => new Team(Team::ENTITY_TYPE, $defs, $this->entityManager),
            Portal::ENTITY_TYPE => new Portal(Portal::ENTITY_TYPE, $defs, $this->entityManager),
            Attachment::ENTITY_TYPE => new Attachment(Attachment::ENTITY_TYPE, $defs, $this->entityManager),
            Note::ENTITY_TYPE => new Note(Note::ENTITY_TYPE, $defs, $this->entityManager),
            Notification::ENTITY_TYPE => new Notification(
                Notification::ENTITY_TYPE,
                $defs,
                $this->entityManager,
                $this->createNotificationValueAccessorFactory(),
            ),
            default => new CoreEntity($entityType, $defs, $this->entityManager),
        };
    }

    private function createNotificationValueAccessorFactory(): ValueAccessorFactory
    {
        $factory = $this->createMock(ValueAccessorFactory::class);
        $factory
            ->method('create')
            ->willReturnCallback(function (Entity $entity): ValueAccessor {
                $accessor = $this->createMock(ValueAccessor::class);
                $accessor
                    ->method('get')
                    ->willReturnCallback(static function (string $field) use ($entity): mixed {
                        if ($field === 'related') {
                            $id = $entity->get('relatedId');
                            $type = $entity->get('relatedType');

                            if (!is_string($id) || !is_string($type) || $id === '' || $type === '') {
                                return null;
                            }

                            $name = $entity->get('relatedName');
                            $linkParent = LinkParent::create($type, $id);

                            return is_string($name) ? $linkParent->withName($name) : $linkParent;
                        }

                        if ($field === 'relatedParent') {
                            $id = $entity->get('relatedParentId');
                            $type = $entity->get('relatedParentType');

                            if (!is_string($id) || !is_string($type) || $id === '' || $type === '') {
                                return null;
                            }

                            $name = $entity->get('relatedParentName');
                            $linkParent = LinkParent::create($type, $id);

                            return is_string($name) ? $linkParent->withName($name) : $linkParent;
                        }

                        if ($field === 'createdBy') {
                            $id = $entity->get('createdById');

                            if (!is_string($id) || $id === '') {
                                return null;
                            }

                            $name = $entity->get('createdByName');

                            return Link::create($id, is_string($name) ? $name : null);
                        }

                        return null;
                    });

                return $accessor;
            });

        return $factory;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createNotification(string $id, array $values = []): Notification
    {
        $entity = new Notification(
            Notification::ENTITY_TYPE,
            $this->rawDefsMap[Notification::ENTITY_TYPE],
            $this->entityManager,
            $this->createNotificationValueAccessorFactory(),
        );
        $entity->set('id', $id);
        $entity->setMultiple($values);
        $entity->setAsNotNew();
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createNote(string $id, array $values = []): Note
    {
        $note = new Note(
            Note::ENTITY_TYPE,
            $this->rawDefsMap[Note::ENTITY_TYPE],
            $this->entityManager,
        );
        $note->set('id', $id);
        $note->setMultiple($values);
        $note->setAsNotNew();
        $note->setAsFetched();

        return $note;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createGenericEntity(string $entityType, string $id, array $values = []): CoreEntity
    {
        $entity = $this->createPrototypeEntity($entityType);
        $entity->set('id', $id);
        $entity->setMultiple($values);
        $entity->setAsNotNew();
        $entity->setAsFetched();

        return $entity;
    }

    private function createUser(string $id = 'user1'): User
    {
        $user = new User(
            User::ENTITY_TYPE,
            $this->rawDefsMap[User::ENTITY_TYPE],
            $this->entityManager,
            $this->createMock(OrmHelper::class),
        );
        $user->set('id', $id);
        $user->set('userName', $id);
        $user->set('teamsIds', []);
        $user->setAsNotNew();
        $user->setAsFetched();

        return $user;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return PDOStatement<mixed>&MockObject
     */
    private function createStatementFromRows(array $rows): PDOStatement
    {
        $index = 0;

        /** @var PDOStatement<mixed>&MockObject $sth */
        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')
            ->willReturnCallback(static function () use ($rows, &$index): array|false {
                if (!isset($rows[$index])) {
                    return false;
                }

                return $rows[$index++];
            });
        $sth->method('fetchAll')->willReturn($rows);

        return $sth;
    }

    /**
     * @param array<string, CoreEntity> $recordsById
     * @param array<string, mixed> $stats
     * @param-out array{findCalls: int, getByIdCalls: int, selectArgs: array<int, mixed>, whereIdBatches: array<int, string[]>} $stats
     * @return RDBRepository<CoreEntity>&MockObject
     */
    private function createRecordRepository(string $entityType, array $recordsById, array &$stats): RDBRepository
    {
        $stats = [
            'findCalls' => 0,
            'getByIdCalls' => 0,
            'selectArgs' => [],
            'whereIdBatches' => [],
        ];

        /** @var RDBRepository<CoreEntity>&MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);

        $repo->method('getById')
            ->willReturnCallback(static function (string $id) use ($recordsById, &$stats): ?CoreEntity {
                $stats['getByIdCalls']++;

                return $recordsById[$id] ?? null;
            });

        $createBuilder = function (?array $initialSelect = null, ?array $initialWhere = null) use (
            $entityType,
            $recordsById,
            &$stats
        ): RDBSelectBuilder {
            $selected = $initialSelect;
            $whereIds = [];

            if (is_array($initialWhere) && array_key_exists(Attribute::ID, $initialWhere)) {
                $rawIds = $initialWhere[Attribute::ID];
                $whereIds = is_array($rawIds) ? $rawIds : [$rawIds];
            }

            /** @var RDBSelectBuilder<CoreEntity>&MockObject $builder */
            $builder = $this->createMock(RDBSelectBuilder::class);

            $builder->method('select')
                ->willReturnCallback(static function (mixed $arg) use (&$selected, $builder): RDBSelectBuilder {
                    $selected = is_array($arg) ? $arg : [$arg];

                    return $builder;
                });

            $builder->method('where')
                ->willReturnCallback(static function (mixed $clause) use (&$whereIds, $builder): RDBSelectBuilder {
                    if (is_array($clause) && array_key_exists(Attribute::ID, $clause)) {
                        $rawIds = $clause[Attribute::ID];
                        $whereIds = is_array($rawIds) ? $rawIds : [$rawIds];
                    }

                    return $builder;
                });

            $builder->method('sth')->willReturnSelf();

            $builder->method('find')
                ->willReturnCallback(static function () use (
                    $entityType,
                    $recordsById,
                    &$selected,
                    &$whereIds,
                    &$stats
                ): EntityCollection {
                    $stats['findCalls']++;
                    $stats['selectArgs'][] = $selected;
                    $stats['whereIdBatches'][] = array_values(array_map('strval', $whereIds));

                    $matched = [];

                    foreach ($whereIds as $id) {
                        $idStr = (string) $id;

                        if (isset($recordsById[$idStr])) {
                            $matched[] = $recordsById[$idStr];
                        }
                    }

                    return new EntityCollection($matched, $entityType);
                });

            $builder->method('findOne')
                ->willReturnCallback(static function () use ($recordsById, &$selected, &$whereIds, &$stats): ?CoreEntity {
                    $stats['findCalls']++;
                    $stats['selectArgs'][] = $selected;
                    $stats['whereIdBatches'][] = array_values(array_map('strval', $whereIds));

                    foreach ($whereIds as $id) {
                        $idStr = (string) $id;

                        if (isset($recordsById[$idStr])) {
                            return $recordsById[$idStr];
                        }
                    }

                    return null;
                });

            return $builder;
        };

        $repo->method('select')
            ->willReturnCallback(static function (mixed $arg) use ($createBuilder): RDBSelectBuilder {
                return $createBuilder(is_array($arg) ? $arg : [$arg], null);
            });

        $repo->method('where')
            ->willReturnCallback(static function (mixed $clause) use ($createBuilder): RDBSelectBuilder {
                return $createBuilder(null, is_array($clause) ? $clause : null);
            });

        return $repo;
    }

    /**
     * @return array{mysql: string, pgsql: string}
     */
    private function assertCompilesForMysqlAndPostgres(Select $query): array
    {
        $dataProvider = $this->createMock(MetadataDataProvider::class);
        $dataProvider->method('get')->willReturn($this->rawDefsMap);
        $ormMetadata = new OrmMetadata($dataProvider);

        $mysqlPdo = $this->createMock(PDO::class);
        $mysqlPdo->method('quote')
            ->willReturnCallback(static fn (string $v): string => "'" . str_replace(
                ['\\', "\0", "\n", "\r", "'", '"', "\x1a"],
                ['\\\\', '\\0', '\\n', '\\r', "\\'", '\\"', '\\Z'],
                $v,
            ) . "'");

        $pgPdo = $this->createMock(PDO::class);
        $pgPdo->method('quote')
            ->willReturnCallback(static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'");

        $mysqlComposer = new MysqlQueryComposer($mysqlPdo, $this->entityFactory, $ormMetadata);
        $pgComposer = new PostgresqlQueryComposer($pgPdo, $this->entityFactory, $ormMetadata);

        $mysqlSql = $mysqlComposer->compose($query);
        $pgSql = $pgComposer->compose($query);

        $this->assertNotSame('', $mysqlSql);
        $this->assertNotSame('', $pgSql);

        return [
            'mysql' => $mysqlSql,
            'pgsql' => $pgSql,
        ];
    }

    /**
     * @return string[]
     */
    private function getSelectedExpressions(Select $query): array
    {
        return array_map(
            static fn (Selection $selection): string => $selection->getExpression()->getValue(),
            $query->getSelect(),
        );
    }

    public function testPrepareCollectionBatchLoadsTwentyNotificationsInConstantQueries(): void
    {
        $user = $this->createUser('u-viewer');

        $notesById = [];
        $accountsById = [];
        $casesById = [];
        $notifications = [];

        // 12 TYPE_NOTE notifications: accounts, cases, related accounts, attachments (0..2 each).
        for ($i = 1; $i <= 12; $i++) {
            $accId = 'acc-' . $i;
            $accountsById[$accId] = $this->createGenericEntity('Account', $accId, ['name' => 'Account ' . $i]);

            $parentType = $i <= 8 ? 'Account' : 'Case';
            $parentId = $i <= 8 ? $accId : 'case-' . $i;

            if ($parentType === 'Case') {
                $casesById[$parentId] = $this->createGenericEntity('Case', $parentId, ['name' => 'Case ' . $i]);
            }

            $relatedId = $i % 3 === 0 ? 'acc-rel-' . $i : null;

            if ($relatedId !== null) {
                $accountsById[$relatedId] = $this->createGenericEntity('Account', $relatedId, [
                    'name' => 'Related Account ' . $i,
                ]);
            }

            $noteId = 'note-' . $i;
            $notesById[$noteId] = $this->createNote($noteId, [
                'type' => Note::TYPE_POST,
                'post' => 'Post #' . $i,
                'parentType' => $parentType,
                'parentId' => $parentId,
                'relatedType' => $relatedId !== null ? 'Account' : null,
                'relatedId' => $relatedId,
            ]);

            $notifValues = [
                'type' => Notification::TYPE_NOTE,
            ];

            if ($i % 2 === 0) {
                $notifValues['relatedType'] = Note::ENTITY_TYPE;
                $notifValues['relatedId'] = $noteId;
            } else {
                $notifValues['data'] = (object) ['noteId' => $noteId];
            }

            $notifications[] = $this->createNotification('notif-' . $i, $notifValues);
        }

        // 4 TYPE_MENTION_IN_POST parentless non-global notes covering users, teams, portals, and null targetType.
        $notesById['note-13'] = $this->createNote('note-13', [
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'targetType' => Note::TARGET_USERS,
        ]);
        $notesById['note-14'] = $this->createNote('note-14', [
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'targetType' => Note::TARGET_TEAMS,
        ]);
        $notesById['note-15'] = $this->createNote('note-15', [
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'targetType' => Note::TARGET_PORTALS,
        ]);
        $notesById['note-16'] = $this->createNote('note-16', [
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'targetType' => null,
        ]);

        for ($i = 13; $i <= 16; $i++) {
            $notifications[] = $this->createNotification('notif-' . $i, [
                'type' => Notification::TYPE_MENTION_IN_POST,
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => 'note-' . $i,
            ]);
        }

        // 3 TYPE_USER_REACTION notifications (should load notification.relatedParentName, NOT note parentName/attachments).
        for ($i = 17; $i <= 19; $i++) {
            $accId = 'acc-react-' . $i;
            $accountsById[$accId] = $this->createGenericEntity('Account', $accId, ['name' => 'React Account ' . $i]);

            $noteId = 'note-' . $i;
            $notesById[$noteId] = $this->createNote($noteId, [
                'type' => Note::TYPE_POST,
                'parentType' => 'Account',
                'parentId' => $accId,
                'relatedType' => 'Account',
                'relatedId' => $accId,
            ]);

            $notifications[] = $this->createNotification('notif-' . $i, [
                'type' => Notification::TYPE_USER_REACTION,
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $noteId,
                'relatedParentType' => 'Account',
                'relatedParentId' => $accId,
            ]);
        }

        // 1 non-note TYPE_ASSIGN notification with data->relatedName & data->createdByName.
        $notifications[] = $this->createNotification('notif-20', [
            'type' => Notification::TYPE_ASSIGN,
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'createdById' => 'u-creator',
            'data' => (object) [
                'relatedName' => 'Assigned Account',
                'createdByName' => 'Alice Creator',
            ],
        ]);

        $noteStats = [];
        $accountStats = [];
        $caseStats = [];
        $attachmentStats = [];
        $userStats = [];
        $teamStats = [];
        $portalStats = [];

        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, $notesById, $noteStats);
        $accountRepo = $this->createRecordRepository('Account', $accountsById, $accountStats);
        $caseRepo = $this->createRecordRepository('Case', $casesById, $caseStats);
        $attachmentRepo = $this->createRecordRepository(Attachment::ENTITY_TYPE, [], $attachmentStats);
        $userRepo = $this->createRecordRepository(User::ENTITY_TYPE, [], $userStats);
        $teamRepo = $this->createRecordRepository(Team::ENTITY_TYPE, [], $teamStats);
        $portalRepo = $this->createRecordRepository(Portal::ENTITY_TYPE, [], $portalStats);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(Note::class)
            ->willReturn($noteRepo);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(static fn (string $type): bool => in_array($type, [
                'Account',
                'Case',
                Attachment::ENTITY_TYPE,
                User::ENTITY_TYPE,
                Team::ENTITY_TYPE,
                Portal::ENTITY_TYPE,
            ], true));

        $this->entityManager
            ->method('getRepository')
            ->willReturnCallback(static fn (string $type): RDBRepository => match ($type) {
                'Account' => $accountRepo,
                'Case' => $caseRepo,
                Attachment::ENTITY_TYPE => $attachmentRepo,
                User::ENTITY_TYPE => $userRepo,
                Team::ENTITY_TYPE => $teamRepo,
                Portal::ENTITY_TYPE => $portalRepo,
                default => throw new \RuntimeException("Unexpected repository $type"),
            });

        $usersById = [
            'u-1' => $this->createUser('u-1'),
            'u-2' => $this->createUser('u-2'),
            'u-creator' => $this->createUser('u-creator'),
        ];

        $accountGetByIdCalls = 0;
        $caseGetByIdCalls = 0;

        $this->entityManager
            ->method('getEntityById')
            ->willReturnCallback(static function (string $type, string $id) use (
                $accountsById,
                $casesById,
                $usersById,
                &$accountGetByIdCalls,
                &$caseGetByIdCalls,
            ): ?CoreEntity {
                if ($type === 'Account') {
                    $accountGetByIdCalls++;

                    return $accountsById[$id] ?? null;
                }

                if ($type === 'Case') {
                    $caseGetByIdCalls++;

                    return $casesById[$id] ?? null;
                }

                return $type === User::ENTITY_TYPE ? ($usersById[$id] ?? null) : null;
            });

        $executedQueries = [];

        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $compiled = $this->assertCompilesForMysqlAndPostgres($query);
                $selectedExpressions = $this->getSelectedExpressions($query);

                $from = $query->getFrom();
                $executedQueries[$from] = ($executedQueries[$from] ?? 0) + 1;

                if ($from === Attachment::ENTITY_TYPE) {
                    $this->assertContains(Field::CREATED_AT, $selectedExpressions);
                    $this->assertStringContainsString("attachment.parent_type = 'Note'", $compiled['mysql']);
                    $this->assertStringContainsString('attachment.deleted = 0', $compiled['mysql']);
                    $this->assertStringContainsString('"attachment"."parent_type" = \'Note\'', $compiled['pgsql']);
                    $this->assertStringContainsString('"attachment"."deleted" = false', $compiled['pgsql']);

                    return $this->createStatementFromRows([
                        [
                            'id' => 'att-1',
                            'name' => 'alpha.pdf',
                            'type' => 'application/pdf',
                            '__ownerId' => 'note-1',
                        ],
                        [
                            'id' => 'att-2',
                            'name' => 'beta.png',
                            'type' => 'image/png',
                            '__ownerId' => 'note-1',
                        ],
                        [
                            'id' => 'att-3',
                            'name' => 'gamma.txt',
                            'type' => 'text/plain',
                            '__ownerId' => 'note-13',
                        ],
                    ]);
                }

                if ($from === User::ENTITY_TYPE) {
                    $joins = $query->getRaw()['joins'] ?? [];
                    $this->assertCount(1, $joins);
                    $this->assertSame('NoteUser', $joins[0][0]);
                    $this->assertSame('noteUser', $joins[0][1]);
                    $this->assertSame(
                        [
                            'noteUser.userId:' => 'user.id',
                            'noteUser.noteId' => ['note-13', 'note-16'],
                            'noteUser.deleted' => false,
                        ],
                        $joins[0][2],
                    );

                    $this->assertStringContainsString('noteUser.user_id = user.id', $compiled['mysql']);
                    $this->assertStringContainsString("noteUser.note_id IN ('note-13','note-16')", $compiled['mysql']);
                    $this->assertStringContainsString('noteUser.deleted = 0', $compiled['mysql']);
                    $this->assertStringContainsString('user.user_name AS `userName`', $compiled['mysql']);

                    $this->assertStringContainsString('"noteUser"."user_id" = "user"."id"', $compiled['pgsql']);
                    $this->assertStringContainsString('"noteUser"."note_id" IN (\'note-13\',\'note-16\')', $compiled['pgsql']);
                    $this->assertStringContainsString('"noteUser"."deleted" = false', $compiled['pgsql']);
                    $this->assertStringContainsString('"user"."user_name" AS "userName"', $compiled['pgsql']);

                    $userRows = [
                        [
                            'id' => 'u-1',
                            'name' => 'John Doe',
                            '__ownerId' => 'note-13',
                        ],
                        [
                            'id' => 'u-2',
                            'name' => null,
                            '__ownerId' => 'note-16',
                        ],
                    ];

                    if (in_array('userName', $selectedExpressions, true)) {
                        $userRows[0]['userName'] = 'jdoe';
                        $userRows[1]['userName'] = 'fallback_user';
                    }

                    $this->assertContains('userName', $selectedExpressions, 'User query must select userName');

                    return $this->createStatementFromRows($userRows);
                }

                if ($from === Team::ENTITY_TYPE) {
                    $joins = $query->getRaw()['joins'] ?? [];
                    $this->assertCount(1, $joins);
                    $this->assertSame(
                        [
                            'noteTeam.teamId:' => 'team.id',
                            'noteTeam.noteId' => ['note-14', 'note-16'],
                            'noteTeam.deleted' => false,
                        ],
                        $joins[0][2],
                    );

                    $this->assertStringContainsString('noteTeam.team_id = team.id', $compiled['mysql']);
                    $this->assertStringContainsString("noteTeam.note_id IN ('note-14','note-16')", $compiled['mysql']);
                    $this->assertStringContainsString('noteTeam.deleted = 0', $compiled['mysql']);

                    $this->assertStringContainsString('"noteTeam"."team_id" = "team"."id"', $compiled['pgsql']);
                    $this->assertStringContainsString('"noteTeam"."note_id" IN (\'note-14\',\'note-16\')', $compiled['pgsql']);
                    $this->assertStringContainsString('"noteTeam"."deleted" = false', $compiled['pgsql']);

                    return $this->createStatementFromRows([
                        [
                            'id' => 't-1',
                            'name' => 'Sales Team',
                            '__ownerId' => 'note-14',
                        ],
                        [
                            'id' => 't-2',
                            'name' => 'Support Team',
                            '__ownerId' => 'note-16',
                        ],
                    ]);
                }

                if ($from === Portal::ENTITY_TYPE) {
                    $joins = $query->getRaw()['joins'] ?? [];
                    $this->assertCount(1, $joins);
                    $this->assertSame(
                        [
                            'notePortal.portalId:' => 'portal.id',
                            'notePortal.noteId' => ['note-15'],
                            'notePortal.deleted' => false,
                        ],
                        $joins[0][2],
                    );

                    $this->assertStringContainsString('notePortal.portal_id = portal.id', $compiled['mysql']);
                    $this->assertStringContainsString("notePortal.note_id IN ('note-15')", $compiled['mysql']);
                    $this->assertStringContainsString('notePortal.deleted = 0', $compiled['mysql']);

                    $this->assertStringContainsString('"notePortal"."portal_id" = "portal"."id"', $compiled['pgsql']);
                    $this->assertStringContainsString('"notePortal"."note_id" IN (\'note-15\')', $compiled['pgsql']);
                    $this->assertStringContainsString('"notePortal"."deleted" = false', $compiled['pgsql']);

                    return $this->createStatementFromRows([
                        [
                            'id' => 'p-1',
                            'name' => 'Customer Portal',
                            '__ownerId' => 'note-15',
                        ],
                    ]);
                }

                throw new \RuntimeException("Unexpected query from $from");
            });

        $this->noteAccessControl
            ->expects($this->exactly(19))
            ->method('apply');

        $result = $this->service->prepareCollection(
            new EntityCollection($notifications, Notification::ENTITY_TYPE),
            $user,
        );

        $this->assertCount(20, $result);

        // Constant O(1) query counts (not 3 + 3N..4N!).
        $this->assertSame(0, $noteStats['getByIdCalls'], 'Notes must be batch-loaded, not via getById N+1');
        $this->assertSame(0, $accountGetByIdCalls, 'Account ACL checks must be batched, not via getEntityById N+1');
        $this->assertSame(0, $caseGetByIdCalls, 'Case ACL checks must be batched, not via getEntityById N+1');
        $this->assertSame(1, $noteStats['findCalls'], 'All 19 notes must load in 1 batch query');
        $this->assertSame(
            3,
            $accountStats['findCalls'],
            'Account: 1 notification ACL preload + 1 note related ACL preload + 1 parentName batch (reusing preloaded Accounts)',
        );
        $this->assertSame(1, $caseStats['findCalls'], 'All Case parent names must load in 1 batch query');
        $this->assertSame([Attribute::ID, Field::NAME], $accountStats['selectArgs'][2]);
        $this->assertSame(
            ['acc-2', 'acc-3', 'acc-4', 'acc-5', 'acc-6', 'acc-7', 'acc-8'],
            $accountStats['whereIdBatches'][2],
            'loadParentNamesBatch must reuse already-preloaded Account entities (acc-1, acc-rel-*, acc-react-*)',
        );
        $this->assertSame([Attribute::ID, Field::NAME], $caseStats['selectArgs'][0]);

        $this->assertSame(
            [
                Attachment::ENTITY_TYPE => 1,
                User::ENTITY_TYPE => 1,
                Team::ENTITY_TYPE => 1,
                Portal::ENTITY_TYPE => 1,
            ],
            $executedQueries,
            'Attachments, users, teams, and portals must each execute at most 1 batch query',
        );

        // Verify functional parity on note-1 (attachments + parentName + fetched flags).
        $items = [...$result];
        $notif1 = $items[0];
        /** @var stdClass $noteData1 */
        $noteData1 = $notif1->get('noteData');
        $this->assertSame('Account 1', $noteData1->parentName);
        $this->assertSame(['att-1', 'att-2'], $noteData1->attachmentsIds);
        $this->assertSame('alpha.pdf', $noteData1->attachmentsNames->{'att-1'});
        $this->assertSame('beta.png', $noteData1->attachmentsNames->{'att-2'});
        $this->assertSame('application/pdf', $noteData1->attachmentsTypes->{'att-1'});
        $this->assertSame('image/png', $noteData1->attachmentsTypes->{'att-2'});
        $this->assertSame('Account 1', $notesById['note-1']->getFetched('parentName'));
        $this->assertSame(['att-1', 'att-2'], $notesById['note-1']->getFetched('attachmentsIds'));

        // Verify note-2 (0 attachments gets empty array/objects).
        $notif2 = $items[1];
        /** @var stdClass $noteData2 */
        $noteData2 = $notif2->get('noteData');
        $this->assertSame([], $noteData2->attachmentsIds);
        $this->assertEquals((object) [], $noteData2->attachmentsNames);
        $this->assertEquals((object) [], $noteData2->attachmentsTypes);

        // Verify note-3 (relatedName populated).
        $notif3 = $items[2];
        /** @var stdClass $noteData3 */
        $noteData3 = $notif3->get('noteData');
        $this->assertSame('Related Account 3', $noteData3->relatedName);

        // Verify note-9 (Case parentName populated).
        $notif9 = $items[8];
        /** @var stdClass $noteData9 */
        $noteData9 = $notif9->get('noteData');
        $this->assertSame('Case 9', $noteData9->parentName);

        // Verify parentless target links (users, teams, portals, and targetType=null -> users+teams + userName fallback).
        /** @var stdClass $noteData13 */
        $noteData13 = $items[12]->get('noteData');
        $this->assertSame(['u-1'], $noteData13->usersIds);
        $this->assertSame('John Doe', $noteData13->usersNames->{'u-1'});
        $this->assertSame(['att-3'], $noteData13->attachmentsIds);

        /** @var stdClass $noteData14 */
        $noteData14 = $items[13]->get('noteData');
        $this->assertSame(['t-1'], $noteData14->teamsIds);
        $this->assertSame('Sales Team', $noteData14->teamsNames->{'t-1'});

        /** @var stdClass $noteData15 */
        $noteData15 = $items[14]->get('noteData');
        $this->assertSame(['p-1'], $noteData15->portalsIds);
        $this->assertSame('Customer Portal', $noteData15->portalsNames->{'p-1'});

        /** @var stdClass $noteData16 */
        $noteData16 = $items[15]->get('noteData');
        $this->assertSame(['u-2'], $noteData16->usersIds);
        $this->assertSame('fallback_user', $noteData16->usersNames->{'u-2'});
        $this->assertSame(['t-2'], $noteData16->teamsIds);
        $this->assertSame('Support Team', $noteData16->teamsNames->{'t-2'});

        // Verify TYPE_USER_REACTION loads notification.relatedParentName, skips note parentName/relatedName/attachments.
        $notif17 = $items[16];
        $this->assertSame('React Account 17', $notif17->get('relatedParentName'));
        $this->assertSame('React Account 17', $notif17->getFetched('relatedParentName'));
        /** @var stdClass $noteData17 */
        $noteData17 = $notif17->get('noteData');
        $this->assertObjectNotHasProperty('parentName', $noteData17);
        $this->assertObjectNotHasProperty('relatedName', $noteData17);
        $this->assertObjectNotHasProperty('attachmentsIds', $noteData17);

        // Verify non-note notification set fields via prepareSetFields.
        $notif20 = $items[19];
        $this->assertSame('Assigned Account', $notif20->get('relatedName'));
        $this->assertSame('Alice Creator', $notif20->get('createdByName'));
        $this->assertNull($notif20->get('noteData'));
    }

    public function testPrepareCollectionRemovesMissingNoteNotificationsAndPreservesRemaining(): void
    {
        $user = $this->createUser();

        $note2 = $this->createNote('note-2', [
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-2',
        ]);
        $note4 = $this->createNote('note-4', [
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-4',
        ]);

        $notifMissing1 = $this->createNotification('notif-1', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-missing-1',
        ]);
        $notifValid2 = $this->createNotification('notif-2', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-2',
        ]);
        $notifMissing3 = $this->createNotification('notif-3', [
            'type' => Notification::TYPE_MENTION_IN_POST,
            'data' => (object) ['noteId' => 'note-missing-3'],
        ]);
        $notifValid4 = $this->createNotification('notif-4', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-4',
        ]);

        $noteStats = [];
        $accountStats = [];

        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, ['note-2' => $note2, 'note-4' => $note4], $noteStats);
        $accountRepo = $this->createRecordRepository(
            'Account',
            [
                'acc-2' => $this->createGenericEntity('Account', 'acc-2', ['name' => 'Acc 2']),
                'acc-4' => $this->createGenericEntity('Account', 'acc-4', ['name' => 'Acc 4']),
            ],
            $accountStats,
        );

        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->willReturnMap([
            ['Account', $accountRepo],
            [Attachment::ENTITY_TYPE, $this->createMock(RDBRepository::class)],
        ]);
        $this->queryExecutor->method('execute')->willReturn($this->createStatementFromRows([]));

        $removedIds = [];
        $this->entityManager
            ->expects($this->exactly(2))
            ->method('removeEntity')
            ->willReturnCallback(static function (Entity $entity) use (&$removedIds): void {
                $removedIds[] = $entity->getId();
            });

        $result = $this->service->prepareCollection(
            new EntityCollection([$notifMissing1, $notifValid2, $notifMissing3, $notifValid4], Notification::ENTITY_TYPE),
            $user,
        );

        $items = [...$result];

        $this->assertSame(['notif-1', 'notif-3'], $removedIds);
        $this->assertCount(2, $items);
        $this->assertSame('notif-2', $items[0]->getId());
        $this->assertSame('notif-4', $items[1]->getId());
        $this->assertSame('Acc 2', $items[0]->get('noteData')->parentName);
        $this->assertSame('Acc 4', $items[1]->get('noteData')->parentName);
        $this->assertSame(1, $noteStats['findCalls']);
    }

    public function testPrepareCollectionIsolatesSharedNoteAcrossNotificationTypes(): void
    {
        $user = $this->createUser();

        $sharedNote = $this->createNote('note-shared', [
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
        ]);

        $notifReaction = $this->createNotification('notif-react', [
            'type' => Notification::TYPE_USER_REACTION,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-shared',
            'relatedParentType' => 'Account',
            'relatedParentId' => 'acc-1',
        ]);
        $notifNote = $this->createNotification('notif-note', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-shared',
        ]);

        $noteStats = [];
        $accountStats = [];

        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, ['note-shared' => $sharedNote], $noteStats);
        $accountRepo = $this->createRecordRepository(
            'Account',
            ['acc-1' => $this->createGenericEntity('Account', 'acc-1', ['name' => 'Shared Acc'])],
            $accountStats,
        );

        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->willReturnMap([
            ['Account', $accountRepo],
            [Attachment::ENTITY_TYPE, $this->createMock(RDBRepository::class)],
        ]);
        $this->queryExecutor
            ->method('execute')
            ->willReturn($this->createStatementFromRows([
                [
                    'id' => 'att-1',
                    'name' => 'doc.pdf',
                    'type' => 'application/pdf',
                    '__ownerId' => 'note-shared',
                ],
            ]));

        $this->noteAccessControl->expects($this->exactly(2))->method('apply');

        $result = $this->service->prepareCollection(
            new EntityCollection([$notifReaction, $notifNote], Notification::ENTITY_TYPE),
            $user,
        );

        $items = [...$result];

        $this->assertSame(1, $noteStats['findCalls']);
        $this->assertSame(['note-shared'], $noteStats['whereIdBatches'][0]);
        $this->assertSame(1, $accountStats['findCalls']);

        /** @var stdClass $reactionNoteData */
        $reactionNoteData = $items[0]->get('noteData');
        $this->assertSame('Shared Acc', $items[0]->get('relatedParentName'));
        $this->assertObjectNotHasProperty('parentName', $reactionNoteData);
        $this->assertObjectNotHasProperty('attachmentsIds', $reactionNoteData);

        /** @var stdClass $noteData */
        $noteData = $items[1]->get('noteData');
        $this->assertSame('Shared Acc', $noteData->parentName);
        $this->assertSame(['att-1'], $noteData->attachmentsIds);
    }

    public function testPrepareCollectionParentNameSqlSelectabilityAndFallbacks(): void
    {
        $user = $this->createUser();

        // 1. Storable name + deleted parent (overwrites stale parentName with null).
        $noteStorable = $this->createNote('note-1', [
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-deleted',
            'parentName' => 'Stale Name',
        ]);
        // 2. Non-storable with SQL select param (User): uses ->select(['id', 'name']).
        $noteSelectParam = $this->createNote('note-2', [
            'type' => Note::TYPE_POST,
            'parentType' => User::ENTITY_TYPE,
            'parentId' => 'u-parent',
        ]);
        // 3. PHP-computed non-storable name (no select param, not foreign): omits ->select(...).
        $notePhpComputed = $this->createNote('note-3', [
            'type' => Note::TYPE_POST,
            'parentType' => 'PhpComputedParent',
            'parentId' => 'php-1',
        ]);
        // 4. Nameless entity: falls back to loadParentNameField.
        $noteNameless = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([Note::ENTITY_TYPE, $this->rawDefsMap[Note::ENTITY_TYPE], $this->entityManager])
            ->onlyMethods(['loadParentNameField'])
            ->getMock();
        $noteNameless->setMultiple([
            'id' => 'note-4',
            'type' => Note::TYPE_POST,
            'parentType' => 'NamelessParent',
            'parentId' => 'nl-1',
        ]);
        $noteNameless->setAsNotNew();
        $noteNameless->setAsFetched();
        $noteNameless->expects($this->once())->method('loadParentNameField')->with(Field::PARENT);

        // 5. Non-RDB repository: falls back to loadParentNameField.
        $noteNonRdb = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([Note::ENTITY_TYPE, $this->rawDefsMap[Note::ENTITY_TYPE], $this->entityManager])
            ->onlyMethods(['loadParentNameField'])
            ->getMock();
        $noteNonRdb->setMultiple([
            'id' => 'note-5',
            'type' => Note::TYPE_POST,
            'parentType' => 'NonRdbParent',
            'parentId' => 'nr-1',
        ]);
        $noteNonRdb->setAsNotNew();
        $noteNonRdb->setAsFetched();
        $noteNonRdb->expects($this->once())->method('loadParentNameField')->with(Field::PARENT);

        // 6. Missing from ORM defs: falls back to loadParentNameField.
        $noteMissingDefs = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([Note::ENTITY_TYPE, $this->rawDefsMap[Note::ENTITY_TYPE], $this->entityManager])
            ->onlyMethods(['loadParentNameField'])
            ->getMock();
        $noteMissingDefs->setMultiple([
            'id' => 'note-6',
            'type' => Note::TYPE_POST,
            'parentType' => 'UnknownDefsParent',
            'parentId' => 'uk-1',
        ]);
        $noteMissingDefs->setAsNotNew();
        $noteMissingDefs->setAsFetched();
        $noteMissingDefs->expects($this->once())->method('loadParentNameField')->with(Field::PARENT);

        $phpComputedEntity = new class ('PhpComputedParent', $this->rawDefsMap['PhpComputedParent'], $this->entityManager) extends CoreEntity {
            protected function _getName(): string
            {
                return 'Computed:' . (string) $this->get('code');
            }
        };
        $phpComputedEntity->setMultiple(['id' => 'php-1', 'code' => 'XYZ']);
        $phpComputedEntity->setAsNotNew();
        $phpComputedEntity->setAsFetched();

        $userParent = $this->createGenericEntity(User::ENTITY_TYPE, 'u-parent', [
            'name' => null,
            'userName' => 'u_parent_login',
        ]);

        $noteStats = [];
        $accountStats = [];
        $userStats = [];
        $phpStats = [];

        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, [
            'note-1' => $noteStorable,
            'note-2' => $noteSelectParam,
            'note-3' => $notePhpComputed,
            'note-4' => $noteNameless,
            'note-5' => $noteNonRdb,
            'note-6' => $noteMissingDefs,
        ], $noteStats);
        $accountRepo = $this->createRecordRepository('Account', [], $accountStats);
        $userRepo = $this->createRecordRepository(User::ENTITY_TYPE, ['u-parent' => $userParent], $userStats);
        $phpRepo = $this->createRecordRepository('PhpComputedParent', ['php-1' => $phpComputedEntity], $phpStats);
        $nonRdbRepo = $this->createMock(Repository::class);

        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')
            ->willReturnCallback(static fn (string $type): Repository => match ($type) {
                'Account' => $accountRepo,
                User::ENTITY_TYPE => $userRepo,
                'PhpComputedParent' => $phpRepo,
                'NonRdbParent' => $nonRdbRepo,
                default => throw new \RuntimeException("Unexpected repository $type"),
            });
        $this->queryExecutor->method('execute')->willReturn($this->createStatementFromRows([]));

        $notifications = [];
        for ($i = 1; $i <= 6; $i++) {
            $notifications[] = $this->createNotification('notif-' . $i, [
                'type' => Notification::TYPE_NOTE,
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => 'note-' . $i,
            ]);
        }

        $result = $this->service->prepareCollection(
            new EntityCollection($notifications, Notification::ENTITY_TYPE),
            $user,
        );

        $items = [...$result];

        // Deleted parent -> overwritten to null (and fetched null).
        $this->assertNull($items[0]->get('noteData')->parentName);
        $this->assertNull($noteStorable->getFetched('parentName'));

        // User (has select param) -> select(['id', 'name']) used.
        $this->assertSame([Attribute::ID, Field::NAME], $userStats['selectArgs'][0]);
        $this->assertSame('u_parent_login', $items[1]->get('noteData')->parentName);

        // PhpComputedParent (non-storable, no select param) -> full select (null selectArgs).
        $this->assertNull($phpStats['selectArgs'][0]);
        $this->assertSame('Computed:XYZ', $items[2]->get('noteData')->parentName);
    }

    public function testPrepareCollectionDoesNotQueryMiddleTablesWhenNoParentlessNotes(): void
    {
        $user = $this->createUser();
        $notesById = [];
        $accountsById = [];
        $notifications = [];

        for ($i = 1; $i <= 10; $i++) {
            $noteId = 'note-' . $i;
            $isGlobal = $i === 10;

            if (!$isGlobal) {
                $accountsById['acc-' . $i] = $this->createGenericEntity('Account', 'acc-' . $i, ['name' => 'A' . $i]);
            }

            $notesById[$noteId] = $this->createNote($noteId, [
                'type' => Note::TYPE_POST,
                'isGlobal' => $isGlobal,
                'parentType' => $isGlobal ? null : 'Account',
                'parentId' => $isGlobal ? null : 'acc-' . $i,
            ]);
            $notifications[] = $this->createNotification('notif-' . $i, [
                'type' => Notification::TYPE_NOTE,
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $noteId,
            ]);
        }

        $noteStats = [];
        $accountStats = [];
        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, $notesById, $noteStats);
        $accountRepo = $this->createRecordRepository('Account', $accountsById, $accountStats);

        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->willReturnMap([
            ['Account', $accountRepo],
            [Attachment::ENTITY_TYPE, $this->createMock(RDBRepository::class)],
        ]);

        $executedFroms = [];
        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedFroms): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedFroms[] = $query->getFrom();

                return $this->createStatementFromRows([]);
            });

        $this->service->prepareCollection(new EntityCollection($notifications, Notification::ENTITY_TYPE), $user);

        // Only Attachment queried — zero queries to User/Team/Portal!
        $this->assertSame([Attachment::ENTITY_TYPE], $executedFroms);
    }

    public function testPrepareCollectionChunksOver1000NoteAndParentIds(): void
    {
        $user = $this->createUser();
        $notesById = [];
        $accountsById = [];
        $notifications = [];

        for ($i = 1; $i <= 1005; $i++) {
            $noteId = 'n-' . $i;
            $accId = 'a-' . $i;

            $accountsById[$accId] = $this->createGenericEntity('Account', $accId, ['name' => 'Account ' . $i]);
            $notesById[$noteId] = $this->createNote($noteId, [
                'type' => Note::TYPE_POST,
                'parentType' => 'Account',
                'parentId' => $accId,
            ]);
            $notifications[] = $this->createNotification('notif-' . $i, [
                'type' => Notification::TYPE_NOTE,
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $noteId,
            ]);
        }

        $noteStats = [];
        $accountStats = [];
        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, $notesById, $noteStats);
        $accountRepo = $this->createRecordRepository('Account', $accountsById, $accountStats);

        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->willReturnMap([
            ['Account', $accountRepo],
            [Attachment::ENTITY_TYPE, $this->createMock(RDBRepository::class)],
        ]);

        $attachmentQueryCount = 0;
        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$attachmentQueryCount): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $this->assertSame(Attachment::ENTITY_TYPE, $query->getFrom());
                $attachmentQueryCount++;

                return $this->createStatementFromRows([]);
            });

        $result = $this->service->prepareCollection(
            new EntityCollection($notifications, Notification::ENTITY_TYPE),
            $user,
        );

        $items = [...$result];

        $this->assertCount(1005, $items);
        $this->assertSame(2, $noteStats['findCalls']);
        $this->assertCount(1000, $noteStats['whereIdBatches'][0]);
        $this->assertCount(5, $noteStats['whereIdBatches'][1]);
        $this->assertSame(2, $accountStats['findCalls']);
        $this->assertCount(1000, $accountStats['whereIdBatches'][0]);
        $this->assertCount(5, $accountStats['whereIdBatches'][1]);
        $this->assertSame(2, $attachmentQueryCount);
        $this->assertSame('Account 1', $items[0]->get('noteData')->parentName);
        $this->assertSame('Account 1005', $items[1004]->get('noteData')->parentName);
    }

    public function testPrepareCollectionPreservesNoteAccessControlOrderBeforeLoadingFields(): void
    {
        $user = $this->createUser();

        $note = $this->createNote('note-1', [
            'type' => Note::TYPE_UPDATE,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) ['fields' => ['secretField']],
        ]);
        $notif = $this->createNotification('notif-1', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-1',
        ]);

        $events = [];

        $this->noteAccessControl
            ->expects($this->once())
            ->method('apply')
            ->willReturnCallback(function (Note $appliedNote, User $appliedUser) use (&$events, $user): void {
                $this->assertSame($user, $appliedUser);
                // Hardening canonical order: NoteAccessControl::apply() runs AFTER batched field loading
                // (so email relatedName/attachments can be scrubbed) and BEFORE noteData serialization.
                $this->assertSame('Acc 1', $appliedNote->get('parentName'));
                $this->assertSame([], $appliedNote->get('attachmentsIds'));
                $appliedNote->setData((object) ['fields' => []]);
                $events[] = 'acl';
            });

        $noteStats = [];
        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, ['note-1' => $note], $noteStats);
        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $this->entityManager->method('hasRepository')->willReturn(true);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountBuilder = $this->createMock(RDBSelectBuilder::class);
        $accountBuilder->method('where')->willReturnSelf();
        $accountBuilder->method('sth')->willReturnSelf();
        $accountBuilder->method('find')->willReturnCallback(function () use (&$events): EntityCollection {
            $events[] = 'parent';

            return new EntityCollection(
                [$this->createGenericEntity('Account', 'acc-1', ['name' => 'Acc 1'])],
                'Account',
            );
        });
        $accountRepo->method('select')->willReturn($accountBuilder);
        $this->entityManager->method('getRepository')->with('Account')->willReturn($accountRepo);

        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function () use (&$events): PDOStatement {
                $events[] = 'attachments';

                return $this->createStatementFromRows([]);
            });

        $result = $this->service->prepareCollection(new EntityCollection([$notif], Notification::ENTITY_TYPE), $user);

        $items = [...$result];

        $this->assertSame('acl', end($events));
        $this->assertContains('parent', $events);
        $this->assertContains('attachments', $events);
        $this->assertSame([], $items[0]->get('noteData')->data->fields);
    }

    public function testPrepareCollectionCustomLinkMultipleMetadataFallsBackPerNote(): void
    {
        // Add custom columns metadata to Note.users so batch loader falls back cleanly per note.
        $this->rawDefsMap[Note::ENTITY_TYPE]['fields']['users']['columns'] = ['role' => 'userName'];
        $this->rebuildDefs();

        $user = $this->createUser();

        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([Note::ENTITY_TYPE, $this->rawDefsMap[Note::ENTITY_TYPE], $this->entityManager])
            ->onlyMethods(['loadLinkMultipleField'])
            ->getMock();
        $note->setMultiple([
            'id' => 'note-custom',
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'targetType' => Note::TARGET_USERS,
        ]);
        $note->setAsNotNew();
        $note->setAsFetched();
        $note->expects($this->once())->method('loadLinkMultipleField')->with('users');

        $notif = $this->createNotification('notif-custom', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-custom',
        ]);

        $noteStats = [];
        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, ['note-custom' => $note], $noteStats);
        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $executedFroms = [];
        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedFroms): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedFroms[] = $query->getFrom();

                return $this->createStatementFromRows([]);
            });

        $this->service->prepareCollection(new EntityCollection([$notif], Notification::ENTITY_TYPE), $user);

        // Attachments still batched; User not batch-queried because Note.users fell back.
        $this->assertSame([Attachment::ENTITY_TYPE], $executedFroms);
    }

    public function testGetSkipsActionGroupedCountQueryWhenNoActionIds(): void
    {
        $user = $this->createUser('u-1');

        $this->preferencesProvider->method('tryGet')->willReturn(null);
        $this->config->method('get')->with('notificationGrouping')->willReturn(true);

        $coreBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreBuilder->method('from')->willReturnSelf();
        $coreBuilder->method('withSearchParams')->willReturnSelf();
        $coreBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $coreBuilder->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from(Notification::ENTITY_TYPE));
        $this->selectBuilderFactory->method('create')->willReturn($coreBuilder);

        $notif1 = $this->createNotification('n1', ['type' => Notification::TYPE_ASSIGN, 'actionId' => null]);
        $notif2 = $this->createNotification('n2', ['type' => Notification::TYPE_ASSIGN, 'actionId' => null]);

        $notifSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $notifSelectBuilder->method('find')->willReturn(new EntityCollection([$notif1, $notif2], Notification::ENTITY_TYPE));

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturn($notifSelectBuilder);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(Notification::class)
            ->willReturn($notifRepo);

        $executedQueryClasses = [];
        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueryClasses): PDOStatement {
                $executedQueryClasses[] = $query::class;

                return $this->createStatementFromRows([]);
            });

        $result = $this->service->get($user, SearchParams::create()->withMaxSize(10));

        $this->assertCount(2, $result->getCollection());
        // Only markAsRead UPDATE should be executed — ZERO SELECT COUNT(...) GROUP BY actionId queries!
        $this->assertSame([Update::class], $executedQueryClasses);
    }

    public function testGetBatchLoadsRelatedParentNameForGroupedItemsInConstantQueries(): void
    {
        $user = $this->createUser('u-grouped');

        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->with('notificationGrouping')->willReturn(true);
        $this->preferencesProvider->method('tryGet')->with('u-grouped')->willReturn($prefs);
        $this->config->method('get')->with('notificationGrouping')->willReturn(true);

        $coreBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreBuilder->method('from')->willReturnSelf();
        $coreBuilder->method('withSearchParams')->willReturnSelf();
        $coreBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $coreBuilder->method('buildQueryBuilder')
            ->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Notification::ENTITY_TYPE));
        $this->selectBuilderFactory->method('create')->willReturn($coreBuilder);

        // 21 union rows (maxSize=20 -> 21st overflow row must NOT be loaded!):
        // - 10 Record groups on Account (1 deleted)
        // - 9 Record groups on Case
        // - 1 EmailReceived group (null relatedParentId/Type)
        // - 1 overflow Record group on Lead (index 20 === limit -> must NOT trigger Lead query!)
        $unionRows = [];
        $accountsById = [];
        $casesById = [];

        for ($i = 1; $i <= 10; $i++) {
            $accId = 'acc-' . $i;
            if ($i < 10) {
                $accountsById[$accId] = $this->createGenericEntity('Account', $accId, ['name' => 'Grouped Account ' . $i]);
            }

            $unionRows[] = [
                'id' => 'Record_Account_' . $accId,
                'groupType' => Notification::GROUP_TYPE_RECORD,
                'relatedParentType' => 'Account',
                'relatedParentId' => $accId,
                'number' => 100 - $i,
                'read' => false,
                'groupedUnreadCount' => 3,
                'actionId' => null,
                'type' => null,
            ];
        }

        for ($i = 1; $i <= 9; $i++) {
            $caseId = 'case-' . $i;
            $casesById[$caseId] = $this->createGenericEntity('Case', $caseId, ['name' => 'Grouped Case ' . $i]);

            $unionRows[] = [
                'id' => 'Record_Case_' . $caseId,
                'groupType' => Notification::GROUP_TYPE_RECORD,
                'relatedParentType' => 'Case',
                'relatedParentId' => $caseId,
                'number' => 50 - $i,
                'read' => false,
                'groupedUnreadCount' => 2,
                'actionId' => null,
                'type' => null,
            ];
        }

        $unionRows[] = [
            'id' => 'EmailReceived_',
            'groupType' => Notification::GROUP_TYPE_EMAIL_RECEIVED,
            'relatedParentType' => null,
            'relatedParentId' => null,
            'number' => 10,
            'read' => false,
            'groupedUnreadCount' => 5,
            'actionId' => null,
            'type' => null,
        ];

        // 21st overflow item on Lead (index 20 === limit).
        $unionRows[] = [
            'id' => 'Record_Lead_lead-overflow',
            'groupType' => Notification::GROUP_TYPE_RECORD,
            'relatedParentType' => 'Lead',
            'relatedParentId' => 'lead-overflow',
            'number' => 1,
            'read' => false,
            'groupedUnreadCount' => 1,
            'actionId' => null,
            'type' => null,
        ];

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory
            ->method('create')
            ->with(Notification::ENTITY_TYPE)
            ->willReturnCallback(static fn (): EntityCollection => new EntityCollection([], Notification::ENTITY_TYPE));
        $this->entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo
            ->method('getNew')
            ->willReturnCallback(fn (): Notification => new Notification(
                Notification::ENTITY_TYPE,
                $this->rawDefsMap[Notification::ENTITY_TYPE],
                $this->entityManager,
                $this->createNotificationValueAccessorFactory(),
            ));

        $accountStats = [];
        $caseStats = [];
        $leadStats = [];
        $accountRepo = $this->createRecordRepository('Account', $accountsById, $accountStats);
        $caseRepo = $this->createRecordRepository('Case', $casesById, $caseStats);
        $leadRepo = $this->createRecordRepository('Lead', [], $leadStats);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(Notification::class)
            ->willReturn($notifRepo);
        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(static fn (string $type): bool => in_array($type, ['Account', 'Case', 'Lead'], true));
        $this->entityManager
            ->method('getRepository')
            ->willReturnCallback(static fn (string $type): RDBRepository => match ($type) {
                'Account' => $accountRepo,
                'Case' => $caseRepo,
                'Lead' => $leadRepo,
                default => throw new \RuntimeException("Repository $type must not be queried"),
            });
        // Prevent fallback per-entity getRDBRepository calls from succeeding silently.
        $this->entityManager
            ->expects($this->never())
            ->method('getRDBRepository');

        $unionExecuted = 0;
        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$unionExecuted, $unionRows): PDOStatement {
                if ($query instanceof Union) {
                    $unionExecuted++;

                    return $this->createStatementFromRows($unionRows);
                }

                throw new \RuntimeException('Unexpected extra query: ' . $query::class);
            });

        $recordCollection = $this->service->get($user, SearchParams::create()->withMaxSize(20));
        $items = [...$recordCollection->getCollection()];

        $this->assertSame(1, $unionExecuted);
        $this->assertSame(1, $accountStats['findCalls'], '10 grouped Account items must load in 1 batch query (ACL preload reused for relatedParentName)');
        $this->assertSame(1, $caseStats['findCalls'], '9 grouped Case items must load in 1 batch query (ACL preload reused for relatedParentName)');
        $this->assertSame(1, $leadStats['findCalls'], 'Overflow Lead group runs at most 1 ACL preload check');
        $this->assertNotContains(
            [Attribute::ID, Field::NAME],
            $leadStats['selectArgs'],
            'Overflow Lead group must not load relatedParentName',
        );
        $this->assertCount(20, $items);

        // Verify Account items (1..9 found, 10 deleted -> null).
        $this->assertSame('Grouped Account 1', $items[0]->get('relatedParentName'));
        $this->assertSame('Grouped Account 9', $items[8]->get('relatedParentName'));
        $this->assertNull($items[9]->get('relatedParentName'));
        $this->assertSame(-1, $items[0]->get('groupedCount'));

        // Verify Case items.
        $this->assertSame('Grouped Case 1', $items[10]->get('relatedParentName'));
        $this->assertSame('Grouped Case 9', $items[18]->get('relatedParentName'));

        // Verify EmailReceived group (null relatedParentName).
        $this->assertNull($items[19]->get('relatedParentName'));
        $this->assertSame(-1, $items[19]->get('groupedCount'));
    }

    public function testPrepareCollectionEmptyCollectionIsNoOp(): void
    {
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getRepository');
        $this->queryExecutor->expects($this->never())->method('execute');
        $this->noteAccessControl->expects($this->never())->method('apply');

        $result = $this->service->prepareCollection(
            new EntityCollection([], Notification::ENTITY_TYPE),
            $this->createUser(),
        );

        $this->assertCount(0, $result);
    }

    public function testGetActionGroupedCountMapPopulatesCountsInSingleBatch(): void
    {
        $user = $this->createUser('u-act');

        $this->preferencesProvider->method('tryGet')->willReturn(null);
        $this->config->method('get')->with('notificationGrouping')->willReturn(true);

        $coreBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreBuilder->method('from')->willReturnSelf();
        $coreBuilder->method('withSearchParams')->willReturnSelf();
        $coreBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $coreBuilder->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from(Notification::ENTITY_TYPE));
        $this->selectBuilderFactory->method('create')->willReturn($coreBuilder);

        $notif1 = $this->createNotification('n1', ['type' => Notification::TYPE_ASSIGN, 'actionId' => 'act-1']);
        $notif2 = $this->createNotification('n2', ['type' => Notification::TYPE_ASSIGN, 'actionId' => 'act-2']);
        $notif3 = $this->createNotification('n3', ['type' => Notification::TYPE_ASSIGN, 'actionId' => 'act-1']);

        $notifSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $notifSelectBuilder->method('find')->willReturn(
            new EntityCollection([$notif1, $notif2, $notif3], Notification::ENTITY_TYPE),
        );

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturn($notifSelectBuilder);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(Notification::class)
            ->willReturn($notifRepo);

        $countQueries = 0;
        $updateQueries = 0;

        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$countQueries, &$updateQueries): PDOStatement {
                if ($query instanceof Select) {
                    $compiled = $this->assertCompilesForMysqlAndPostgres($query);
                    $this->assertStringContainsString('COUNT(notification.id) AS `count`', $compiled['mysql']);
                    $this->assertStringContainsString('GROUP BY notification.action_id', $compiled['mysql']);
                    $this->assertStringContainsString('COUNT("notification"."id") AS "count"', $compiled['pgsql']);
                    $this->assertStringContainsString('GROUP BY "notification"."action_id"', $compiled['pgsql']);
                    $countQueries++;

                    return $this->createStatementFromRows([
                        ['actionId' => 'act-1', 'count' => '4'],
                        ['actionId' => 'act-2', 'count' => 2],
                    ]);
                }

                if ($query instanceof Update) {
                    $updateQueries++;

                    return $this->createStatementFromRows([]);
                }

                throw new \RuntimeException('Unexpected query: ' . $query::class);
            });

        $recordCollection = $this->service->get($user, SearchParams::create()->withMaxSize(10));
        $items = [...$recordCollection->getCollection()];

        $this->assertSame(1, $countQueries);
        $this->assertSame(1, $updateQueries);
        $this->assertSame(4, $items[0]->get('groupedCount'));
        $this->assertSame(2, $items[1]->get('groupedCount'));
        $this->assertSame(4, $items[2]->get('groupedCount'));
    }

    public function testGetActionGroupedCountMapAcceptsIntegerActionIdFromDatabase(): void
    {
        $user = $this->createUser('u-int-act');

        $this->preferencesProvider->method('tryGet')->willReturn(null);
        $this->config->method('get')->with('notificationGrouping')->willReturn(true);

        $coreBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreBuilder->method('from')->willReturnSelf();
        $coreBuilder->method('withSearchParams')->willReturnSelf();
        $coreBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $coreBuilder->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from(Notification::ENTITY_TYPE));
        $this->selectBuilderFactory->method('create')->willReturn($coreBuilder);

        $notif1 = $this->createNotification('n1', ['type' => Notification::TYPE_ASSIGN, 'actionId' => '1001']);
        $notif2 = $this->createNotification('n2', ['type' => Notification::TYPE_ASSIGN, 'actionId' => '2002']);
        $notif3 = $this->createNotification('n3', ['type' => Notification::TYPE_ASSIGN, 'actionId' => '1001']);

        $notifSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $notifSelectBuilder->method('find')->willReturn(
            new EntityCollection([$notif1, $notif2, $notif3], Notification::ENTITY_TYPE),
        );

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturn($notifSelectBuilder);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(Notification::class)
            ->willReturn($notifRepo);

        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query): PDOStatement {
                if ($query instanceof Select) {
                    $this->assertCompilesForMysqlAndPostgres($query);

                    return $this->createStatementFromRows([
                        ['actionId' => 1001, 'count' => '5'],
                        ['actionId' => 2002, 'count' => 3],
                        ['actionId' => '', 'count' => 99],
                    ]);
                }

                if ($query instanceof Update) {
                    return $this->createStatementFromRows([]);
                }

                throw new \RuntimeException('Unexpected query: ' . $query::class);
            });

        $recordCollection = $this->service->get($user, SearchParams::create()->withMaxSize(10));
        $items = [...$recordCollection->getCollection()];

        $this->assertSame(5, $items[0]->get('groupedCount'));
        $this->assertSame(3, $items[1]->get('groupedCount'));
        $this->assertSame(5, $items[2]->get('groupedCount'));
    }

    public function testPrepareCollectionAttachmentQueryFiltersAndOrdersCorrectly(): void
    {
        $user = $this->createUser();
        $note = $this->createNote('note-1', ['type' => Note::TYPE_POST, 'isGlobal' => true]);
        $notif = $this->createNotification('notif-1', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-1',
        ]);

        $noteStats = [];
        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, ['note-1' => $note], $noteStats);
        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $capturedQuery = null;
        $capturedCompiled = null;
        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQuery, &$capturedCompiled): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedCompiled = $this->assertCompilesForMysqlAndPostgres($query);
                $capturedQuery = $query;

                return $this->createStatementFromRows([]);
            });

        $this->service->prepareCollection(new EntityCollection([$notif], Notification::ENTITY_TYPE), $user);

        $this->assertInstanceOf(Select::class, $capturedQuery);
        $this->assertIsArray($capturedCompiled);
        $this->assertContains(Field::CREATED_AT, $this->getSelectedExpressions($capturedQuery));

        $this->assertStringContainsString("attachment.parent_id IN ('note-1')", $capturedCompiled['mysql']);
        $this->assertStringContainsString("attachment.parent_type = 'Note'", $capturedCompiled['mysql']);
        $this->assertStringContainsString('attachment.deleted = 0', $capturedCompiled['mysql']);
        $this->assertStringContainsString('ORDER BY attachment.created_at ASC, attachment.name ASC', $capturedCompiled['mysql']);

        $this->assertStringContainsString('"attachment"."parent_id" IN (\'note-1\')', $capturedCompiled['pgsql']);
        $this->assertStringContainsString('"attachment"."parent_type" = \'Note\'', $capturedCompiled['pgsql']);
        $this->assertStringContainsString('"attachment"."deleted" = false', $capturedCompiled['pgsql']);
        $this->assertStringContainsString('ORDER BY "attachment"."created_at" ASC, "attachment"."name" ASC', $capturedCompiled['pgsql']);

        $raw = $capturedQuery->getRaw();
        $this->assertSame(Attachment::ENTITY_TYPE, $capturedQuery->getFrom());
        $this->assertSame(
            [
                [Field::CREATED_AT, Order::ASC],
                [Field::NAME, Order::ASC],
            ],
            $raw['orderBy'],
        );
        $this->assertEquals(
            [
                'parentId' => ['note-1'],
                'parentType' => Note::ENTITY_TYPE,
                'OR' => [
                    ['field' => null],
                    ['field' => 'attachments'],
                ],
            ],
            $raw['whereClause'],
        );
    }

    public function testPrepareCollectionArrayOrderByWithPhpComputedAttributeFallsBackPerNote(): void
    {
        $this->rawDefsMap[Attachment::ENTITY_TYPE]['attributes']['computedSortKey'] = [
            'type' => AttributeType::VARCHAR,
            'notStorable' => true,
        ];
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['attachmentsIds']['orderBy'] = [
            ['computedSortKey', Order::ASC],
            [Field::NAME, Order::ASC],
        ];
        $this->rawDefsMap[Team::ENTITY_TYPE]['attributes']['computedRank'] = [
            'type' => AttributeType::INT,
            'notStorable' => true,
        ];
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['teamsIds']['orderBy'] = [
            ['computedRank', Order::DESC],
        ];
        $this->rebuildDefs();

        $user = $this->createUser();

        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([Note::ENTITY_TYPE, $this->rawDefsMap[Note::ENTITY_TYPE], $this->entityManager])
            ->onlyMethods(['loadLinkMultipleField'])
            ->getMock();
        $note->setMultiple([
            'id' => 'note-computed-order',
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'targetType' => Note::TARGET_TEAMS,
        ]);
        $note->setAsNotNew();
        $note->setAsFetched();

        $fallbackFields = [];
        $note->expects($this->exactly(2))
            ->method('loadLinkMultipleField')
            ->willReturnCallback(static function (string $field) use (&$fallbackFields): void {
                $fallbackFields[] = $field;
            });

        $notif = $this->createNotification('notif-computed-order', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-computed-order',
        ]);

        $noteStats = [];
        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, ['note-computed-order' => $note], $noteStats);
        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->service->prepareCollection(new EntityCollection([$notif], Notification::ENTITY_TYPE), $user);

        $this->assertSame([Note::FIELD_ATTACHMENTS, Field::TEAMS], $fallbackFields);
    }

    public function testPrepareCollectionManyManyJoinConditionsAreExplicitlyQualified(): void
    {
        $user = $this->createUser();
        $noteId = "note'\\1";
        $note = $this->createNote($noteId, [
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'targetType' => Note::TARGET_USERS,
        ]);
        $notif = $this->createNotification('notif-mm', [
            'type' => Notification::TYPE_USER_REACTION,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $noteId,
        ]);

        $noteStats = [];
        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, [$noteId => $note], $noteStats);
        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $capturedQuery = null;
        $capturedCompiled = null;
        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQuery, &$capturedCompiled): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedCompiled = $this->assertCompilesForMysqlAndPostgres($query);
                $capturedQuery = $query;

                return $this->createStatementFromRows([]);
            });

        $this->service->prepareCollection(new EntityCollection([$notif], Notification::ENTITY_TYPE), $user);

        $this->assertInstanceOf(Select::class, $capturedQuery);
        $this->assertIsArray($capturedCompiled);
        $this->assertSame(User::ENTITY_TYPE, $capturedQuery->getFrom());

        $joins = $capturedQuery->getRaw()['joins'] ?? [];
        $this->assertCount(1, $joins);
        $this->assertSame('NoteUser', $joins[0][0]);
        $this->assertSame('noteUser', $joins[0][1]);
        $this->assertSame(
            [
                'noteUser.userId:' => 'user.id',
                'noteUser.noteId' => [$noteId],
                'noteUser.deleted' => false,
            ],
            $joins[0][2],
        );

        $this->assertStringContainsString('noteUser.user_id = user.id', $capturedCompiled['mysql']);
        $this->assertStringContainsString("noteUser.note_id IN ('note\\'\\\\1')", $capturedCompiled['mysql']);
        $this->assertStringContainsString('noteUser.deleted = 0', $capturedCompiled['mysql']);

        $this->assertStringContainsString('"noteUser"."user_id" = "user"."id"', $capturedCompiled['pgsql']);
        $this->assertStringContainsString('"noteUser"."note_id" IN (\'note\'\'\\1\')', $capturedCompiled['pgsql']);
        $this->assertStringContainsString('"noteUser"."deleted" = false', $capturedCompiled['pgsql']);
    }

    public function testPrepareCollectionChunksOuterNotificationsToBoundHeap(): void
    {
        $user = $this->createUser();
        $notesById = [];
        $accountsById = [];
        $notifications = [];

        for ($i = 1; $i <= 1005; $i++) {
            $noteId = 'n-' . $i;
            $accId = 'a-' . $i;

            $accountsById[$accId] = $this->createGenericEntity('Account', $accId, ['name' => 'Account ' . $i]);
            $notesById[$noteId] = $this->createNote($noteId, [
                'type' => Note::TYPE_POST,
                'parentType' => 'Account',
                'parentId' => $accId,
            ]);
            $notifications[] = $this->createNotification('notif-' . $i, [
                'type' => Notification::TYPE_NOTE,
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $noteId,
            ]);
        }

        $events = [];

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('where')
            ->willReturnCallback(function (mixed $clause) use ($notesById, &$events): RDBSelectBuilder {
                $ids = is_array($clause) && is_array($clause[Attribute::ID] ?? null)
                    ? $clause[Attribute::ID]
                    : [];

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturnCallback(function () use ($ids, $notesById, &$events): EntityCollection {
                    $events[] = 'note:' . count($ids);
                    $matched = [];

                    foreach ($ids as $id) {
                        $idStr = (string) $id;

                        if (isset($notesById[$idStr])) {
                            $matched[] = $notesById[$idStr];
                        }
                    }

                    return new EntityCollection($matched, Note::ENTITY_TYPE);
                });

                return $builder;
            });

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('select')
            ->willReturnCallback(function () use ($accountsById, &$events): RDBSelectBuilder {
                $ids = [];
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('where')->willReturnCallback(static function (mixed $clause) use (&$ids, $builder): RDBSelectBuilder {
                    if (is_array($clause) && is_array($clause[Attribute::ID] ?? null)) {
                        $ids = $clause[Attribute::ID];
                    }

                    return $builder;
                });
                $builder->method('find')->willReturnCallback(function () use (&$ids, $accountsById, &$events): EntityCollection {
                    $events[] = 'account:' . count($ids);
                    $matched = [];

                    foreach ($ids as $id) {
                        $idStr = (string) $id;

                        if (isset($accountsById[$idStr])) {
                            $matched[] = $accountsById[$idStr];
                        }
                    }

                    return new EntityCollection($matched, 'Account');
                });

                return $builder;
            });

        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->willReturnMap([
            ['Account', $accountRepo],
            [Attachment::ENTITY_TYPE, $this->createMock(RDBRepository::class)],
        ]);

        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$events): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $this->assertSame(Attachment::ENTITY_TYPE, $query->getFrom());
                $parentIds = $query->getRaw()['whereClause']['parentId'] ?? [];
                $events[] = 'attachment:' . count(is_array($parentIds) ? $parentIds : []);

                return $this->createStatementFromRows([]);
            });

        $result = $this->service->prepareCollection(
            new EntityCollection($notifications, Notification::ENTITY_TYPE),
            $user,
        );

        $items = [...$result];

        $this->assertCount(1005, $items);
        $this->assertSame('notif-1', $items[0]->getId());
        $this->assertSame('notif-1005', $items[1004]->getId());
        $this->assertSame('Account 1', $items[0]->get('noteData')->parentName);
        $this->assertSame('Account 1005', $items[1004]->get('noteData')->parentName);
        // Chunk 1's Note + Account + Attachment batch MUST finish before Chunk 2's Note query fires.
        $this->assertSame(
            ['note:1000', 'account:1000', 'attachment:1000', 'note:5', 'account:5', 'attachment:5'],
            $events,
        );
    }

    public function testGetChunksMarkAsReadOver1000IdsAndActionIds(): void
    {
        $user = $this->createUser('u-bulk-read');

        $this->preferencesProvider->method('tryGet')->willReturn(null);
        $this->config->method('get')->with('notificationGrouping')->willReturn(true);

        $coreBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreBuilder->method('from')->willReturnSelf();
        $coreBuilder->method('withSearchParams')->willReturnSelf();
        $coreBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $coreBuilder->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from(Notification::ENTITY_TYPE));
        $this->selectBuilderFactory->method('create')->willReturn($coreBuilder);

        $notifications = [];

        for ($i = 1; $i <= 1005; $i++) {
            $notifications[] = $this->createNotification('n-' . $i, [
                'type' => Notification::TYPE_ASSIGN,
                'actionId' => 'act-' . $i,
            ]);
        }

        $notifSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $notifSelectBuilder->method('find')->willReturn(
            new EntityCollection($notifications, Notification::ENTITY_TYPE),
        );

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturn($notifSelectBuilder);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(Notification::class)
            ->willReturn($notifRepo);

        /** @var Update[] $updateQueries */
        $updateQueries = [];
        $selectCount = 0;

        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$updateQueries, &$selectCount): PDOStatement {
                if ($query instanceof Select) {
                    $selectCount++;

                    return $this->createStatementFromRows([]);
                }

                if ($query instanceof Update) {
                    $updateQueries[] = $query;

                    return $this->createStatementFromRows([]);
                }

                throw new \RuntimeException('Unexpected query: ' . $query::class);
            });

        $result = $this->service->get($user, SearchParams::create());

        $this->assertCount(1005, $result->getCollection());
        $this->assertSame(2, $selectCount);
        $this->assertCount(2, $updateQueries);

        $idChunkSizes = [];
        $actionIdChunkSizes = [];

        foreach ($updateQueries as $update) {
            $rawWhere = $update->getRaw()['whereClause'] ?? [];
            $orClause = $rawWhere['OR'] ?? [];
            $this->assertIsArray($orClause);

            foreach ($orClause as $itemKey => $item) {
                if (is_array($item)) {
                    $idKey = Attribute::ID . '=';
                    $actionIdKey = Notification::ATTR_ACTION_ID . '=';

                    if (isset($item[$idKey]) && is_array($item[$idKey])) {
                        $idChunkSizes[] = count($item[$idKey]);
                    } elseif ($itemKey === $idKey || $itemKey === Attribute::ID) {
                        $idChunkSizes[] = count($item);
                    }

                    if (isset($item[$actionIdKey]) && is_array($item[$actionIdKey])) {
                        $actionIdChunkSizes[] = count($item[$actionIdKey]);
                    } elseif ($itemKey === $actionIdKey || $itemKey === Notification::ATTR_ACTION_ID) {
                        $actionIdChunkSizes[] = count($item);
                    }
                }
            }
        }

        $this->assertSame([1000, 5], $idChunkSizes);
        $this->assertSame([1000, 5], $actionIdChunkSizes);
    }

    public function testPrepareCollectionBareOrderAndExprHandlePhpComputedAndStorableColumns(): void
    {
        // Bare Order on PHP-computed attr (attachments) and bare Expr on PHP-computed attr (teams) -> fallback.
        $this->rawDefsMap[Attachment::ENTITY_TYPE]['attributes']['computedAttr'] = [
            'type' => AttributeType::VARCHAR,
            'notStorable' => true,
        ];
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['attachmentsIds']['orderBy'] =
            Order::fromString('computedAttr');

        $this->rawDefsMap[Team::ENTITY_TYPE]['attributes']['computedRank'] = [
            'type' => AttributeType::INT,
            'notStorable' => true,
        ];
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['teamsIds']['orderBy'] =
            Expr::column('computedRank');

        // Bare Order::withDesc() on storable column (users) -> batched, selects column, preserves DESC.
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['usersIds']['orderBy'] =
            Order::fromString('userName')->withDesc();

        // Bare Expr on storable column (portals) -> batched, selects column, uses ASC.
        $this->rawDefsMap[Portal::ENTITY_TYPE]['attributes']['createdAt'] = [
            'type' => AttributeType::DATETIME,
        ];
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['portalsIds']['orderBy'] =
            Expr::column('createdAt');

        $this->rebuildDefs();

        $user = $this->createUser();

        $note1 = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([Note::ENTITY_TYPE, $this->rawDefsMap[Note::ENTITY_TYPE], $this->entityManager])
            ->onlyMethods(['loadLinkMultipleField'])
            ->getMock();
        $note1->setMultiple([
            'id' => 'note-bare-1',
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'targetType' => null,
        ]);
        $note1->setAsNotNew();
        $note1->setAsFetched();

        $fallbackFields = [];
        $note1->expects($this->exactly(2))
            ->method('loadLinkMultipleField')
            ->willReturnCallback(static function (string $field) use (&$fallbackFields): void {
                $fallbackFields[] = $field;
            });

        $note2 = $this->createNote('note-bare-2', [
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'targetType' => Note::TARGET_PORTALS,
        ]);

        $notif1 = $this->createNotification('notif-bare-1', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-bare-1',
        ]);
        $notif2 = $this->createNotification('notif-bare-2', [
            'type' => Notification::TYPE_USER_REACTION,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-bare-2',
        ]);

        $noteStats = [];
        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, [
            'note-bare-1' => $note1,
            'note-bare-2' => $note2,
        ], $noteStats);
        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        /** @var array<string, Select> $queriesByFrom */
        $queriesByFrom = [];
        /** @var array<string, array{mysql: string, pgsql: string}> $compiledByFrom */
        $compiledByFrom = [];

        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$queriesByFrom, &$compiledByFrom): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $from = (string) $query->getFrom();
                $queriesByFrom[$from] = $query;
                $compiledByFrom[$from] = $this->assertCompilesForMysqlAndPostgres($query);

                return $this->createStatementFromRows([]);
            });

        $this->service->prepareCollection(
            new EntityCollection([$notif1, $notif2], Notification::ENTITY_TYPE),
            $user,
        );

        $this->assertSame([Note::FIELD_ATTACHMENTS, Field::TEAMS], $fallbackFields);
        $this->assertSame([User::ENTITY_TYPE, Portal::ENTITY_TYPE], array_keys($queriesByFrom));

        // User query selected userName and preserved DESC from bare Order.
        $this->assertContains('userName', $this->getSelectedExpressions($queriesByFrom[User::ENTITY_TYPE]));
        $this->assertStringContainsString('ORDER BY user.user_name DESC', $compiledByFrom[User::ENTITY_TYPE]['mysql']);
        $this->assertStringContainsString('ORDER BY "user"."user_name" DESC', $compiledByFrom[User::ENTITY_TYPE]['pgsql']);

        // Portal query selected createdAt and ordered ASC from bare Expr.
        $this->assertContains('createdAt', $this->getSelectedExpressions($queriesByFrom[Portal::ENTITY_TYPE]));
        $this->assertStringContainsString('ORDER BY portal.created_at ASC', $compiledByFrom[Portal::ENTITY_TYPE]['mysql']);
        $this->assertStringContainsString('ORDER BY "portal"."created_at" ASC', $compiledByFrom[Portal::ENTITY_TYPE]['pgsql']);
    }

    public function testPrepareCollectionRelationAliasOrderInBareAndArrayOrderOrExprFallsBackPerNote(): void
    {
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['usersIds']['orderBy'] =
            Expr::column('@relation.pos');
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['teamsIds']['orderBy'] =
            Order::fromString('@relation.pos');
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['portalsIds']['orderBy'] = [
            Order::fromString('@relation.pos'),
        ];
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['attachmentsIds']['orderBy'] = [
            Expr::column('@relation.pos'),
        ];
        $this->rebuildDefs();

        $user = $this->createUser();

        $note1 = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([Note::ENTITY_TYPE, $this->rawDefsMap[Note::ENTITY_TYPE], $this->entityManager])
            ->onlyMethods(['loadLinkMultipleField'])
            ->getMock();
        $note1->setMultiple([
            'id' => 'note-rel-alias-1',
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'targetType' => null,
        ]);
        $note1->setAsNotNew();
        $note1->setAsFetched();

        $note2 = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([Note::ENTITY_TYPE, $this->rawDefsMap[Note::ENTITY_TYPE], $this->entityManager])
            ->onlyMethods(['loadLinkMultipleField'])
            ->getMock();
        $note2->setMultiple([
            'id' => 'note-rel-alias-2',
            'type' => Note::TYPE_POST,
            'isGlobal' => false,
            'targetType' => Note::TARGET_PORTALS,
        ]);
        $note2->setAsNotNew();
        $note2->setAsFetched();

        $fallbackFields = [];
        $note1->expects($this->exactly(3))
            ->method('loadLinkMultipleField')
            ->willReturnCallback(static function (string $field) use (&$fallbackFields): void {
                $fallbackFields[] = 'n1:' . $field;
            });
        $note2->expects($this->once())
            ->method('loadLinkMultipleField')
            ->willReturnCallback(static function (string $field) use (&$fallbackFields): void {
                $fallbackFields[] = 'n2:' . $field;
            });

        $notif1 = $this->createNotification('notif-rel-1', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-rel-alias-1',
        ]);
        $notif2 = $this->createNotification('notif-rel-2', [
            'type' => Notification::TYPE_USER_REACTION,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-rel-alias-2',
        ]);

        $noteStats = [];
        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, [
            'note-rel-alias-1' => $note1,
            'note-rel-alias-2' => $note2,
        ], $noteStats);
        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->service->prepareCollection(
            new EntityCollection([$notif1, $notif2], Notification::ENTITY_TYPE),
            $user,
        );

        $this->assertSame(
            ['n1:attachments', 'n1:users', 'n1:teams', 'n2:portals'],
            $fallbackFields,
        );
    }

    public function testPrepareCollectionSkipsEmptyStringIdsInLinkMultipleBatchRowsWithoutCrash(): void
    {
        $user = $this->createUser();
        $note = $this->createNote('note-empty-row', ['type' => Note::TYPE_POST, 'isGlobal' => true]);
        $notif = $this->createNotification('notif-empty-row', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-empty-row',
        ]);

        $noteStats = [];
        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, ['note-empty-row' => $note], $noteStats);
        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->willReturn($this->createMock(RDBRepository::class));

        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);

                if ($query->getFrom() === Attachment::ENTITY_TYPE) {
                    return $this->createStatementFromRows([
                        [
                            '__ownerId' => 'note-empty-row',
                            'id' => '',
                            'name' => 'Broken Empty Id',
                            'type' => 'text/plain',
                        ],
                        [
                            '__ownerId' => '',
                            'id' => 'att-empty-owner',
                            'name' => 'Broken Empty Owner',
                            'type' => 'text/plain',
                        ],
                        [
                            '__ownerId' => 'note-empty-row',
                            'id' => '0',
                            'name' => 'Zero Id Attachment',
                            'type' => 'text/plain',
                        ],
                        [
                            '__ownerId' => 'note-empty-row',
                            'id' => 'att-valid',
                            'name' => 'Valid Attachment',
                            'type' => 'image/png',
                        ],
                    ]);
                }

                return $this->createStatementFromRows([]);
            });

        $result = $this->service->prepareCollection(
            new EntityCollection([$notif], Notification::ENTITY_TYPE),
            $user,
        );

        $this->assertCount(1, $result);
        /** @var stdClass $noteData */
        $noteData = $notif->get('noteData');
        $this->assertSame(['0', 'att-valid'], $noteData->attachmentsIds);
        $this->assertEquals((object) ['0' => 'Zero Id Attachment', 'att-valid' => 'Valid Attachment'], $noteData->attachmentsNames);
        $this->assertEquals((object) ['0' => 'text/plain', 'att-valid' => 'image/png'], $noteData->attachmentsTypes);
    }

    public function testGetHandlesZeroStringActionIdForGroupedCountsAndMarkAsRead(): void
    {
        $user = $this->createUser('u-zero-act');

        $this->preferencesProvider->method('tryGet')->willReturn(null);
        $this->config->method('get')->with('notificationGrouping')->willReturn(true);

        $coreBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreBuilder->method('from')->willReturnSelf();
        $coreBuilder->method('withSearchParams')->willReturnSelf();
        $coreBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $coreBuilder->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from(Notification::ENTITY_TYPE));
        $this->selectBuilderFactory->method('create')->willReturn($coreBuilder);

        $notifZero = $this->createNotification('n-zero', ['type' => Notification::TYPE_ASSIGN, 'actionId' => '0']);
        $notifEmpty = $this->createNotification('n-empty', ['type' => Notification::TYPE_ASSIGN, 'actionId' => '']);

        $notifSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $notifSelectBuilder->method('find')->willReturn(
            new EntityCollection([$notifZero, $notifEmpty], Notification::ENTITY_TYPE),
        );

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('clone')->willReturn($notifSelectBuilder);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(Notification::class)
            ->willReturn($notifRepo);

        $selectQueries = [];
        $updateQueries = [];

        $this->queryExecutor
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$selectQueries, &$updateQueries): PDOStatement {
                if ($query instanceof Select) {
                    $selectQueries[] = $query;
                    $this->assertCompilesForMysqlAndPostgres($query);

                    return $this->createStatementFromRows([
                        ['actionId' => '0', 'count' => '3'],
                    ]);
                }

                if ($query instanceof Update) {
                    $updateQueries[] = $query;

                    return $this->createStatementFromRows([]);
                }

                throw new \RuntimeException('Unexpected query: ' . $query::class);
            });

        $recordCollection = $this->service->get($user, SearchParams::create()->withMaxSize(10));
        $items = [...$recordCollection->getCollection()];

        $this->assertCount(1, $selectQueries, 'Action grouped count query must be executed for actionId "0"');
        /** @var array<string, mixed> $selectWhere */
        $selectWhere = $selectQueries[0]->getRaw()['whereClause'] ?? [];
        $this->assertSame(['0'], $selectWhere[Notification::ATTR_ACTION_ID] ?? null);

        $this->assertSame(3, $items[0]->get('groupedCount'));
        $this->assertNull($items[1]->get('groupedCount'));

        $this->assertCount(1, $updateQueries);
        $rawUpdateWhere = $updateQueries[0]->getRaw()['whereClause'] ?? [];
        $this->assertStringContainsString('"0"', json_encode($rawUpdateWhere, JSON_THROW_ON_ERROR));
    }

    public function testPrepareCollectionBatchesAndCachesAclChecksAcrossTwentyNotifications(): void
    {
        $viewer = $this->createUser('u-viewer');

        $sharedCase = $this->createGenericEntity('Case', 'case-shared', ['name' => 'Shared Case']);
        $relatedCase = $this->createGenericEntity('Case', 'case-rel', ['name' => 'Related Case']);
        $attAllowed = $this->createGenericEntity(Attachment::ENTITY_TYPE, 'att-ok', ['name' => 'ok.pdf', 'type' => 'application/pdf']);
        $attDenied = $this->createGenericEntity(Attachment::ENTITY_TYPE, 'att-secret', ['name' => 'secret.pdf', 'type' => 'application/pdf']);
        $targetUserOk = $this->createUser('u-target-ok');
        $targetUserDenied = $this->createUser('u-target-denied');

        $notesById = [];
        $notifications = [];

        for ($i = 1; $i <= 20; $i++) {
            $noteId = 'note-f4-' . $i;
            $isParentless = $i > 10;

            $notesById[$noteId] = $this->createNote($noteId, [
                'type' => Note::TYPE_POST,
                'isGlobal' => false,
                'parentType' => $isParentless ? null : 'Case',
                'parentId' => $isParentless ? null : 'case-shared',
                'targetType' => $isParentless ? Note::TARGET_USERS : null,
                'relatedType' => $i <= 10 ? 'Case' : null,
                'relatedId' => $i <= 10 ? 'case-rel' : null,
            ]);

            $notifications[] = $this->createNotification('notif-f4-' . $i, [
                'type' => Notification::TYPE_NOTE,
                'relatedType' => Note::ENTITY_TYPE,
                'relatedId' => $noteId,
                'relatedParentType' => 'Case',
                'relatedParentId' => 'case-shared',
            ]);
        }

        $noteStats = [];
        $caseStats = [];
        $attachmentStats = [];
        $userStats = [];

        $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, $notesById, $noteStats);
        $caseRepo = $this->createRecordRepository('Case', [
            'case-shared' => $sharedCase,
            'case-rel' => $relatedCase,
        ], $caseStats);
        $attachmentRepo = $this->createRecordRepository(Attachment::ENTITY_TYPE, [
            'att-ok' => $attAllowed,
            'att-secret' => $attDenied,
        ], $attachmentStats);
        $userRepo = $this->createRecordRepository(User::ENTITY_TYPE, [
            'u-target-ok' => $targetUserOk,
            'u-target-denied' => $targetUserDenied,
        ], $userStats);

        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => match ($type) {
                'Case' => $caseRepo,
                Attachment::ENTITY_TYPE => $attachmentRepo,
                User::ENTITY_TYPE => $userRepo,
                default => throw new \RuntimeException("Unexpected repository $type"),
            }
        );

        // Must batch-load via repositories, NEVER N+1 / N*M getEntityById() calls!
        $this->entityManager->expects($this->never())->method('getEntityById');

        $tryCheckCounts = [];
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('tryCheck')->willReturnCallback(
            static function (mixed $subject) use (&$tryCheckCounts): bool {
                if ($subject instanceof Entity) {
                    $key = $subject->getEntityType() . ':' . $subject->getId();
                    $tryCheckCounts[$key] = ($tryCheckCounts[$key] ?? 0) + 1;

                    return !in_array($subject->getId(), ['att-secret', 'u-target-denied'], true);
                }

                return true;
            }
        );

        $this->queryExecutor->method('execute')->willReturnCallback(function (Query $query): PDOStatement {
            $this->assertInstanceOf(Select::class, $query);

            if ($query->getFrom() === Attachment::ENTITY_TYPE) {
                $rows = [];

                for ($i = 1; $i <= 20; $i++) {
                    $rows[] = ['id' => 'att-ok', 'name' => 'ok.pdf', 'type' => 'application/pdf', '__ownerId' => 'note-f4-' . $i];
                    $rows[] = ['id' => 'att-secret', 'name' => 'secret.pdf', 'type' => 'application/pdf', '__ownerId' => 'note-f4-' . $i];
                }

                return $this->createStatementFromRows($rows);
            }

            if ($query->getFrom() === User::ENTITY_TYPE) {
                $rows = [];

                for ($i = 11; $i <= 20; $i++) {
                    $rows[] = ['id' => 'u-target-ok', 'name' => 'Allowed User', 'userName' => 'ok', '__ownerId' => 'note-f4-' . $i];
                    $rows[] = ['id' => 'u-target-denied', 'name' => 'Denied User', 'userName' => 'denied', '__ownerId' => 'note-f4-' . $i];
                }

                return $this->createStatementFromRows($rows);
            }

            return $this->createStatementFromRows([]);
        });

        $service = new RecordService(
            $this->entityManager,
            $acl,
            $this->metadata,
            $this->noteAccessControl,
            $this->selectBuilderFactory,
            $this->config,
            $this->preferencesProvider,
        );

        $result = $service->prepareCollection(
            new EntityCollection($notifications, Notification::ENTITY_TYPE),
            $viewer,
        );

        $items = [...$result];
        $this->assertCount(20, $items);

        // Cached per-chunk ACL checks: each unique entity checked ONCE, not 20x / 10x!
        $this->assertSame(1, $tryCheckCounts['Case:case-shared'] ?? 0);
        $this->assertSame(1, $tryCheckCounts['Case:case-rel'] ?? 0);
        $this->assertSame(1, $tryCheckCounts['Attachment:att-ok'] ?? 0);
        $this->assertSame(1, $tryCheckCounts['Attachment:att-secret'] ?? 0);
        $this->assertSame(1, $tryCheckCounts['User:u-target-ok'] ?? 0);
        $this->assertSame(1, $tryCheckCounts['User:u-target-denied'] ?? 0);

        // Batched repository queries (0 getByIdCalls, O(1) findCalls, NO duplicate loadParentNamesBatch re-fetch for preloaded Case!).
        $this->assertSame(0, $caseStats['getByIdCalls']);
        $this->assertSame(2, $caseStats['findCalls'], 'Case: 1 preload for relatedParent + 1 preload for note related, 0 duplicate loadParentNamesBatch fetch!');
        $this->assertSame(1, $attachmentStats['findCalls'], 'All Attachment records preloaded in 1 batch query');
        $this->assertSame(1, $userStats['findCalls'], 'All User records preloaded in 1 batch query');

        // Functional parity: parentName + relatedName reused from preloaded Case entities, unauthorized attachments/users stripped.
        /** @var stdClass $noteData1 */
        $noteData1 = $items[0]->get('noteData');
        $this->assertSame('Shared Case', $noteData1->parentName);
        $this->assertSame('Related Case', $noteData1->relatedName);
        $this->assertSame(['att-ok'], $noteData1->attachmentsIds);
        $this->assertObjectNotHasProperty('att-secret', $noteData1->attachmentsNames);

        /** @var stdClass $noteData11 */
        $noteData11 = $items[10]->get('noteData');
        $this->assertSame(['u-target-ok'], $noteData11->usersIds);
        $this->assertObjectNotHasProperty('u-target-denied', $noteData11->usersNames);
        $this->assertSame(['att-ok'], $noteData11->attachmentsIds);
    }

    public function testPrepareCollectionDeliversCaseMismatchedNoteWithoutDeletingNotification(): void
    {
        $user = $this->createUser();

        // Simulate MariaDB CI collation: Notification.relatedId is 'NOTE1' while DB Note.id is 'note1'
        // -> DB native collation via getEntityById('NOTE1') returns 'note1' (NOT deleted!).
        $noteLower = $this->createNote('note1', [
            'type' => Note::TYPE_POST,
            'post' => 'Live note with lowercase ID',
            'isGlobal' => true,
        ]);

        // Simulate PostgreSQL CS collation: 'pgnote' exists, while 'PGNOTE' is genuinely missing
        // -> DB native collation via getEntityById('PGNOTE') returns null (deleted, ZERO cross-contamination with 'pgnote'!).
        $notePg = $this->createNote('pgnote', [
            'type' => Note::TYPE_POST,
            'post' => 'PG live note',
            'isGlobal' => true,
        ]);

        // Unrelated missing note 'missing-unrelated' must NOT trigger any extra getEntityById() when no unmatched IDs returned.
        $notifUpper = $this->createNotification('notif-upper', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'NOTE1',
        ]);
        $notifLower = $this->createNotification('notif-lower', [
            'type' => Notification::TYPE_USER_REACTION,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note1',
        ]);
        $notifPgLive = $this->createNotification('notif-pg-live', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'pgnote',
        ]);
        $notifPgMissing = $this->createNotification('notif-pg-missing', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'PGNOTE',
        ]);
        $notifUnrelatedMissing = $this->createNotification('notif-unrelated-missing', [
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'missing-unrelated',
        ]);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteBuilder = $this->createMock(RDBSelectBuilder::class);
        $noteBuilder->method('find')->willReturn(new EntityCollection(
            [$noteLower, $notePg],
            Note::ENTITY_TYPE,
        ));
        $noteRepo->method('where')->willReturn($noteBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->willReturn($this->createMock(RDBRepository::class));

        $fallbackLookups = [];
        $this->entityManager
            ->method('getEntityById')
            ->willReturnCallback(static function (string $entityType, string $id) use (
                &$fallbackLookups,
                $noteLower,
            ): ?Entity {
                $fallbackLookups[] = [$entityType, $id];

                if ($entityType === Note::ENTITY_TYPE && $id === 'NOTE1') {
                    return $noteLower;
                }

                return null;
            });

        $removedIds = [];
        $this->entityManager
            ->method('removeEntity')
            ->willReturnCallback(static function (Entity $entity) use (&$removedIds): void {
                $removedIds[] = $entity->getId();
            });
        $this->queryExecutor->method('execute')->willReturn($this->createStatementFromRows([]));

        $result = $this->service->prepareCollection(
            new EntityCollection(
                [$notifUpper, $notifLower, $notifPgLive, $notifPgMissing, $notifUnrelatedMissing],
                Notification::ENTITY_TYPE,
            ),
            $user,
        );

        $items = [...$result];
        $this->assertCount(3, $items);
        $this->assertSame('notif-upper', $items[0]->getId());
        $this->assertSame('Live note with lowercase ID', $items[0]->get('noteData')->post);
        $this->assertSame('notif-lower', $items[1]->getId());
        $this->assertSame('Live note with lowercase ID', $items[1]->get('noteData')->post);
        // Shared note across 'NOTE1' (TYPE_NOTE) and 'note1' (TYPE_USER_REACTION) must remain isolated via clone!
        $this->assertObjectHasProperty('attachmentsIds', $items[0]->get('noteData'));
        $this->assertObjectNotHasProperty('attachmentsIds', $items[1]->get('noteData'));
        $this->assertSame('notif-pg-live', $items[2]->getId());
        $this->assertSame('PG live note', $items[2]->get('noteData')->post);

        // Native DB collation fallback runs ONLY for case-colliding IDs ('NOTE1', 'PGNOTE'), NOT 'missing-unrelated'!
        $this->assertSame([
            [Note::ENTITY_TYPE, 'NOTE1'],
            [Note::ENTITY_TYPE, 'PGNOTE'],
        ], $fallbackLookups);
        // Only genuinely missing notifications deleted; 'notif-upper' preserved; 'notif-pg-missing' NEVER cross-contaminated with 'pgnote'!
        $this->assertSame(['notif-pg-missing', 'notif-unrelated-missing'], $removedIds);
    }

    /**
     * @param array<string, CoreEntity> $liveRecordsById
     * @param array<string, CoreEntity> $deletedRecordsById
     * @param array<string, mixed> $stats
     * @param-out array{
     *   findCalls: int,
     *   withDeletedFindCalls: int,
     *   findOneCalls: int,
     *   getByIdCalls: int,
     *   whereIdBatches: array<int, string[]>,
     *   withDeletedWhereIdBatches: array<int, string[]>,
     * } $stats
     * @return RDBRepository<CoreEntity>&MockObject
     */
    private function createRecordRepositoryWithDeleted(
        string $entityType,
        array $liveRecordsById,
        array $deletedRecordsById,
        array &$stats,
    ): RDBRepository {
        $stats = [
            'findCalls' => 0,
            'withDeletedFindCalls' => 0,
            'findOneCalls' => 0,
            'getByIdCalls' => 0,
            'whereIdBatches' => [],
            'withDeletedWhereIdBatches' => [],
        ];

        $allRecordsById = $liveRecordsById + $deletedRecordsById;

        /** @var RDBRepository<CoreEntity>&MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);

        $repo->method('getById')
            ->willReturnCallback(static function (string $id) use ($liveRecordsById, &$stats): ?CoreEntity {
                $stats['getByIdCalls']++;

                return $liveRecordsById[$id] ?? null;
            });

        $createBuilder = function (
            ?array $initialWhere = null,
            bool $withDeleted = false,
        ) use ($entityType, $liveRecordsById, $allRecordsById, &$stats): RDBSelectBuilder {
            $whereIds = [];

            if (is_array($initialWhere) && array_key_exists(Attribute::ID, $initialWhere)) {
                $rawIds = $initialWhere[Attribute::ID];
                $whereIds = is_array($rawIds) ? $rawIds : [$rawIds];
            }

            /** @var RDBSelectBuilder<CoreEntity>&MockObject $builder */
            $builder = $this->createMock(RDBSelectBuilder::class);

            $builder->method('select')->willReturnSelf();
            $builder->method('sth')->willReturnSelf();

            $builder->method('where')
                ->willReturnCallback(static function (mixed $clause) use (&$whereIds, $builder): RDBSelectBuilder {
                    if (is_array($clause) && array_key_exists(Attribute::ID, $clause)) {
                        $rawIds = $clause[Attribute::ID];
                        $whereIds = is_array($rawIds) ? $rawIds : [$rawIds];
                    }

                    return $builder;
                });

            $builder->method('find')
                ->willReturnCallback(static function () use (
                    $entityType,
                    $liveRecordsById,
                    $allRecordsById,
                    $withDeleted,
                    &$whereIds,
                    &$stats,
                ): EntityCollection {
                    $ids = array_values(array_map('strval', $whereIds));

                    if ($withDeleted) {
                        $stats['withDeletedFindCalls']++;
                        $stats['withDeletedWhereIdBatches'][] = $ids;
                    } else {
                        $stats['findCalls']++;
                        $stats['whereIdBatches'][] = $ids;
                    }

                    $pool = $withDeleted ? $allRecordsById : $liveRecordsById;
                    $matched = [];

                    foreach ($ids as $id) {
                        if (isset($pool[$id])) {
                            $matched[] = $pool[$id];
                        }
                    }

                    return new EntityCollection($matched, $entityType);
                });

            $builder->method('findOne')
                ->willReturnCallback(static function () use (
                    $liveRecordsById,
                    $allRecordsById,
                    $withDeleted,
                    &$whereIds,
                    &$stats,
                ): ?CoreEntity {
                    $stats['findOneCalls']++;
                    $pool = $withDeleted ? $allRecordsById : $liveRecordsById;

                    foreach ($whereIds as $id) {
                        $idStr = (string) $id;

                        if (isset($pool[$idStr])) {
                            return $pool[$idStr];
                        }
                    }

                    return null;
                });

            return $builder;
        };

        $repo->method('select')
            ->willReturnCallback(static fn (): RDBSelectBuilder => $createBuilder(null, false));

        $repo->method('where')
            ->willReturnCallback(static fn (mixed $clause): RDBSelectBuilder => $createBuilder(
                is_array($clause) ? $clause : null,
                false,
            ));

        $repo->method('clone')
            ->willReturnCallback(static function (Select $query) use ($createBuilder): RDBSelectBuilder {
                $raw = $query->getRaw();
                $where = is_array($raw['whereClause'] ?? null) ? $raw['whereClause'] : null;
                $withDeleted = !empty($raw['withDeleted']);

                return $createBuilder($where, $withDeleted);
            });

        return $repo;
    }

    public function testPrepareCollectionAvoidsMissingRecordNPlusOneForDeletedCasesAndNoteLinkMultipleAttachments(): void
    {
        foreach ([Table::LEVEL_ALL, Table::LEVEL_TEAM] as $aclLevel) {
            $viewer = $this->createUser('u-missing-' . $aclLevel);
            $notesById = [];
            $notifications = [];

            // 10 TYPE_ASSIGN notifications referencing 10 distinct deleted Cases + 10 TYPE_NOTE notifications
            // referencing 10 distinct deleted Cases (both relatedParent and note related) + 10 deleted Attachments,
            // plus 1 TYPE_ENTITY_REMOVED referencing a completely-missing (hard-deleted) Case.
            for ($i = 1; $i <= 10; $i++) {
                $notifications[] = $this->createNotification('notif-assign-del-' . $i, [
                    'type' => Notification::TYPE_ASSIGN,
                    'relatedType' => 'Case',
                    'relatedId' => 'case-del-assign-' . $i,
                ]);
            }

            for ($i = 1; $i <= 10; $i++) {
                $noteId = 'note-del-case-' . $i;
                $notesById[$noteId] = $this->createNote($noteId, [
                    'type' => Note::TYPE_POST,
                    'isGlobal' => false,
                    'parentType' => 'Case',
                    'parentId' => 'case-del-parent-' . $i,
                    'relatedType' => 'Case',
                    'relatedId' => 'case-del-rel-' . $i,
                ]);

                $notifications[] = $this->createNotification('notif-note-del-' . $i, [
                    'type' => Notification::TYPE_NOTE,
                    'relatedType' => Note::ENTITY_TYPE,
                    'relatedId' => $noteId,
                    'relatedParentType' => 'Case',
                    'relatedParentId' => 'case-del-parent-' . $i,
                ]);
            }

            $notifications[] = $this->createNotification('notif-removed-hard-del', [
                'type' => Notification::TYPE_ENTITY_REMOVED,
                'relatedType' => 'Case',
                'relatedId' => 'case-hard-deleted-1',
            ]);

            $noteStats = [];
            $caseStats = [];
            $attachmentStats = [];
            $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, $notesById, $noteStats);
            $caseRepo = $this->createRecordRepositoryWithDeleted('Case', [], [], $caseStats);
            $attachmentRepo = $this->createRecordRepositoryWithDeleted(Attachment::ENTITY_TYPE, [], [], $attachmentStats);

            $queryExecutor = $this->createMock(QueryExecutor::class);
            $queryExecutor->method('execute')->willReturnCallback(function (Query $query): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);

                if ($query->getFrom() === Attachment::ENTITY_TYPE) {
                    $rows = [];

                    for ($i = 1; $i <= 10; $i++) {
                        $rows[] = [
                            'id' => 'att-del-' . $i,
                            'name' => 'deleted-' . $i . '.pdf',
                            'type' => 'application/pdf',
                            '__ownerId' => 'note-del-case-' . $i,
                        ];
                    }

                    return $this->createStatementFromRows($rows);
                }

                return $this->createStatementFromRows([]);
            });

            $em = $this->createMock(EntityManager::class);
            $em->method('getDefs')->willReturn($this->ormDefs);
            $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
            $em->method('getQueryExecutor')->willReturn($queryExecutor);
            $em->method('getEntityFactory')->willReturn($this->entityFactory);
            $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
            $em->method('hasRepository')->willReturn(true);
            $em->method('getRepository')->willReturnCallback(
                static fn (string $type): RDBRepository => match ($type) {
                    'Case' => $caseRepo,
                    Attachment::ENTITY_TYPE => $attachmentRepo,
                    default => throw new \RuntimeException("Unexpected repository $type"),
                }
            );
            // ZERO N+1 getEntityById() calls for any deleted Case or deleted Attachment!
            $em->expects($this->never())->method('getEntityById');

            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturn(true);
            $acl->method('tryCheck')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('getLevel')->willReturn($aclLevel);
            $acl->method('getScopeForbiddenFieldList')->willReturn([]);
            $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
            $acl->method('getScopeForbiddenLinkList')->willReturn([]);
            $acl->method('checkAdmin')->willReturn(false);

            $service = new RecordService(
                $em,
                $acl,
                $this->metadata,
                $this->noteAccessControl,
                $this->selectBuilderFactory,
                $this->config,
                $this->preferencesProvider,
            );

            $result = $service->prepareCollection(
                new EntityCollection($notifications, Notification::ENTITY_TYPE),
                $viewer,
            );

            $items = [...$result];

            $this->assertSame(0, $caseStats['findOneCalls'], 'No single-row withDeleted()->findOne() fallback for missing Cases');
            $this->assertSame(1, $caseStats['withDeletedFindCalls'], 'TYPE_ENTITY_REMOVED preloads missing Case in 1 batch');

            if ($aclLevel === Table::LEVEL_ALL) {
                $this->assertCount(21, $items, 'LEVEL_ALL canReadMissingRecord() keeps missing-record notifications');
                $this->assertSame(2, $caseStats['findCalls'], '1 preload for notification Cases + 1 preload for note related Cases, 0 duplicate parentName re-query');
                $this->assertSame(1, $attachmentStats['findCalls'], 'All 10 deleted Attachments preloaded in 1 batch query');

                /** @var stdClass $noteData */
                $noteData = $items[10]->get('noteData');
                $this->assertSame(['att-del-1'], $noteData->attachmentsIds);
                $this->assertNull($noteData->parentName ?? null);
                $this->assertNull($noteData->relatedName ?? null);
            } else {
                $this->assertCount(0, $items, 'LEVEL_TEAM canReadMissingRecord() denies all missing-record notifications');
                $this->assertSame(1, $caseStats['findCalls'], 'All 20 notification Cases checked in 1 batch query');
                $this->assertSame(0, $attachmentStats['findCalls']);
            }
        }
    }

    public function testPrepareCollectionAvoidsDeletedUserActorNPlusOneAndPreservesSoftDeletedVsMissingSemantics(): void
    {
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['createdById'] = ['type' => AttributeType::FOREIGN_ID];
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['createdByName'] = ['type' => AttributeType::VARCHAR];
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['createdByGender'] = ['type' => AttributeType::VARCHAR];
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['modifiedById'] = ['type' => AttributeType::FOREIGN_ID];
        $this->rawDefsMap[Note::ENTITY_TYPE]['attributes']['modifiedByName'] = ['type' => AttributeType::VARCHAR];
        $this->rebuildDefs();

        $softDeletedAllowed = $this->createUser('u-soft-ok');
        $softDeletedAllowed->set('deleted', true);
        $softDeletedDenied = $this->createUser('u-soft-denied');
        $softDeletedDenied->set('deleted', true);
        $softDeletedSystem = $this->createUser('u-soft-system');
        $softDeletedSystem->set('type', User::TYPE_SYSTEM);
        $softDeletedSystem->set('deleted', true);

        $liveCase = $this->createGenericEntity('Case', 'case-live-1', ['name' => 'Live Case']);

        $scenarios = [
            'regular' => [
                'viewerType' => User::TYPE_REGULAR,
                'checkAdmin' => false,
                'expectMissingReadable' => false,
            ],
            'non_super_admin' => [
                'viewerType' => User::TYPE_ADMIN,
                'checkAdmin' => true,
                'expectMissingReadable' => false,
            ],
            'super_admin' => [
                'viewerType' => User::TYPE_SUPER_ADMIN,
                'checkAdmin' => true,
                'expectMissingReadable' => true,
            ],
        ];

        foreach ($scenarios as $scenarioName => $cfg) {
            $viewer = $this->createUser('u-viewer-' . $scenarioName);
            $viewer->set('type', $cfg['viewerType']);

            $noteSoftOk = $this->createNote('note-u-soft-ok', [
                'type' => Note::TYPE_POST,
                'isGlobal' => false,
                'targetType' => Note::TARGET_USERS,
                'createdById' => 'u-soft-ok',
                'createdByName' => 'Soft OK',
                'modifiedById' => 'u-missing-actor',
                'modifiedByName' => 'Missing Mod',
            ]);
            $noteSoftSys = $this->createNote('note-u-soft-sys', [
                'type' => Note::TYPE_POST,
                'isGlobal' => true,
                'createdById' => 'u-soft-system',
                'createdByName' => 'System Bot',
            ]);

            $notifications = [
                // Soft-deleted readable User actor
                $this->createNotification('n-soft-ok', [
                    'type' => Notification::TYPE_ASSIGN,
                    'relatedType' => 'Case',
                    'relatedId' => 'case-live-1',
                    'createdById' => 'u-soft-ok',
                    'data' => (object) [
                        'userId' => 'u-soft-ok',
                        'userName' => 'Soft OK',
                        'createdByName' => 'Soft OK',
                    ],
                ]),
                // Soft-deleted denied User actor (MUST be denied even for super-admin when tryCheck denies!)
                $this->createNotification('n-soft-denied', [
                    'type' => Notification::TYPE_ASSIGN,
                    'relatedType' => 'Case',
                    'relatedId' => 'case-live-1',
                    'createdById' => 'u-soft-denied',
                    'data' => (object) [
                        'userId' => 'u-soft-denied',
                        'userName' => 'Soft Denied',
                        'createdByName' => 'Soft Denied',
                    ],
                ]),
                // Soft-deleted system User actor (MUST resolve to 'system' -> preserved for ALL viewers!)
                $this->createNotification('n-soft-sys', [
                    'type' => Notification::TYPE_ASSIGN,
                    'relatedType' => 'Case',
                    'relatedId' => 'case-live-1',
                    'createdById' => 'u-soft-system',
                    'data' => (object) [
                        'userId' => 'u-soft-system',
                        'userName' => 'System Bot',
                        'createdByName' => 'System Bot',
                    ],
                ]),
                // Completely-missing (hard-deleted) User actor
                $this->createNotification('n-hard-missing', [
                    'type' => Notification::TYPE_ASSIGN,
                    'relatedType' => 'Case',
                    'relatedId' => 'case-live-1',
                    'createdById' => 'u-missing-actor',
                    'data' => (object) [
                        'userId' => 'u-missing-actor',
                        'userName' => 'Ghost User',
                        'createdByName' => 'Ghost User',
                    ],
                ]),
                // Related User record notifications (soft-deleted vs completely-missing)
                $this->createNotification('n-rel-user-soft-ok', [
                    'type' => Notification::TYPE_ASSIGN,
                    'relatedType' => User::ENTITY_TYPE,
                    'relatedId' => 'u-soft-ok',
                ]),
                $this->createNotification('n-rel-user-missing', [
                    'type' => Notification::TYPE_ASSIGN,
                    'relatedType' => User::ENTITY_TYPE,
                    'relatedId' => 'u-missing-rel',
                ]),
                // Notes with deleted User authors + deleted User link-multiple targets
                $this->createNotification('n-note-soft-ok', [
                    'type' => Notification::TYPE_NOTE,
                    'relatedType' => Note::ENTITY_TYPE,
                    'relatedId' => 'note-u-soft-ok',
                ]),
                $this->createNotification('n-note-soft-sys', [
                    'type' => Notification::TYPE_NOTE,
                    'relatedType' => Note::ENTITY_TYPE,
                    'relatedId' => 'note-u-soft-sys',
                ]),
            ];

            $noteStats = [];
            $caseStats = [];
            $userStats = [];
            $noteRepo = $this->createRecordRepository(Note::ENTITY_TYPE, [
                'note-u-soft-ok' => $noteSoftOk,
                'note-u-soft-sys' => $noteSoftSys,
            ], $noteStats);
            $caseRepo = $this->createRecordRepositoryWithDeleted('Case', ['case-live-1' => $liveCase], [], $caseStats);
            $userRepo = $this->createRecordRepositoryWithDeleted(
                User::ENTITY_TYPE,
                [],
                [
                    'u-soft-ok' => $softDeletedAllowed,
                    'u-soft-denied' => $softDeletedDenied,
                    'u-soft-system' => $softDeletedSystem,
                ],
                $userStats,
            );

            $queryExecutor = $this->createMock(QueryExecutor::class);
            $queryExecutor->method('execute')->willReturnCallback(function (Query $query): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);

                if ($query->getFrom() === User::ENTITY_TYPE) {
                    return $this->createStatementFromRows([
                        ['id' => 'u-soft-ok', 'name' => 'Soft OK', 'userName' => 'softok', '__ownerId' => 'note-u-soft-ok'],
                        ['id' => 'u-soft-denied', 'name' => 'Soft Denied', 'userName' => 'softden', '__ownerId' => 'note-u-soft-ok'],
                        ['id' => 'u-soft-system', 'name' => 'System Bot', 'userName' => 'sysbot', '__ownerId' => 'note-u-soft-ok'],
                        ['id' => 'u-missing-link', 'name' => 'Missing Link', 'userName' => 'missinglink', '__ownerId' => 'note-u-soft-ok'],
                    ]);
                }

                return $this->createStatementFromRows([]);
            });

            $em = $this->createMock(EntityManager::class);
            $em->method('getDefs')->willReturn($this->ormDefs);
            $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
            $em->method('getQueryExecutor')->willReturn($queryExecutor);
            $em->method('getEntityFactory')->willReturn($this->entityFactory);
            $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
            $em->method('hasRepository')->willReturn(true);
            $em->method('getRepository')->willReturnCallback(
                static fn (string $type): RDBRepository => match ($type) {
                    'Case' => $caseRepo,
                    User::ENTITY_TYPE => $userRepo,
                    Attachment::ENTITY_TYPE => $caseRepo,
                    default => throw new \RuntimeException("Unexpected repository $type"),
                }
            );

            // MUST NOT trigger any N+1 getEntityById() or 2N+1 withDeleted()->findOne() calls!
            $em->expects($this->never())->method('getEntityById');

            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
            $acl->method('getScopeForbiddenFieldList')->willReturn([]);
            $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
            $acl->method('getScopeForbiddenLinkList')->willReturn([]);
            $acl->method('checkAdmin')->willReturn($cfg['checkAdmin']);
            $acl->method('tryCheck')->willReturnCallback(
                static fn (mixed $subject): bool => !($subject instanceof Entity && $subject->getId() === 'u-soft-denied')
            );

            $service = new RecordService(
                $em,
                $acl,
                $this->metadata,
                $this->noteAccessControl,
                $this->selectBuilderFactory,
                $this->config,
                $this->preferencesProvider,
            );
            $service->setUser($viewer);

            $result = $service->prepareCollection(
                new EntityCollection($notifications, Notification::ENTITY_TYPE),
                $viewer,
            );

            $byId = [];

            foreach ($result as $item) {
                $byId[$item->getId()] = $item;
            }

            $this->assertSame(0, $userStats['findOneCalls'], "[$scenarioName] Must not run per-user withDeleted()->findOne()");
            $this->assertLessThanOrEqual(2, $userStats['findCalls'], "[$scenarioName] Batched live User preloads only");
            $this->assertLessThanOrEqual(2, $userStats['withDeletedFindCalls'], "[$scenarioName] Batched withDeleted User preloads only");

            // 1. Soft-deleted readable User actor -> readable for ALL viewers (regular, admin, super-admin).
            $this->assertSame('u-soft-ok', $byId['n-soft-ok']->get('createdById'), "[$scenarioName] Soft-deleted readable User preserved");
            $this->assertSame('Soft OK', $byId['n-soft-ok']->get('createdByName'), "[$scenarioName] Soft-deleted readable User name preserved");
            $this->assertSame('u-soft-ok', $byId['n-soft-ok']->getData()->userId ?? null);

            // 2. Soft-deleted denied User actor -> denied for ALL viewers (including super-admin!).
            $this->assertNull($byId['n-soft-denied']->get('createdById'), "[$scenarioName] Soft-deleted denied User scrubbed");
            $this->assertObjectNotHasProperty('userId', $byId['n-soft-denied']->getData());

            // 3. Soft-deleted system User actor -> 'system' for ALL viewers!
            $this->assertSame('u-soft-system', $byId['n-soft-sys']->get('createdById'), "[$scenarioName] Soft-deleted system User preserved");
            $this->assertSame('u-soft-system', $byId['n-soft-sys']->getData()->userId ?? null);

            // 4. Completely-missing User actor -> readable ONLY for effective super-admin!
            if ($cfg['expectMissingReadable']) {
                $this->assertSame('u-missing-actor', $byId['n-hard-missing']->get('createdById'), "[$scenarioName] Super-admin keeps missing User actor");
                $this->assertSame('u-missing-actor', $byId['n-hard-missing']->getData()->userId ?? null);
                $this->assertArrayHasKey('n-rel-user-missing', $byId, "[$scenarioName] Super-admin keeps missing related User notification");
            } else {
                $this->assertNull($byId['n-hard-missing']->get('createdById'), "[$scenarioName] Non-super-admin scrubs missing User actor");
                $this->assertObjectNotHasProperty('userId', $byId['n-hard-missing']->getData());
                $this->assertArrayNotHasKey('n-rel-user-missing', $byId, "[$scenarioName] Non-super-admin drops missing related User notification");
            }

            // 5. Soft-deleted readable related User notification -> kept for ALL viewers!
            $this->assertArrayHasKey('n-rel-user-soft-ok', $byId, "[$scenarioName] Soft-deleted readable related User kept");

            // 6. Note link-multiple usersIds & note author scrubbing match exact resolveUserActorAccess() semantics!
            /** @var stdClass $noteDataOk */
            $noteDataOk = $byId['n-note-soft-ok']->get('noteData');
            $this->assertSame('u-soft-ok', $noteDataOk->createdById ?? null, "[$scenarioName] Note soft-deleted author kept");

            if ($cfg['expectMissingReadable']) {
                $this->assertSame('u-missing-actor', $noteDataOk->modifiedById ?? null);
                $this->assertSame(['u-soft-ok', 'u-missing-link'], $noteDataOk->usersIds);
            } else {
                $this->assertObjectNotHasProperty('modifiedById', $noteDataOk);
                $this->assertSame(['u-soft-ok'], $noteDataOk->usersIds);
            }

            /** @var stdClass $noteDataSys */
            $noteDataSys = $byId['n-note-soft-sys']->get('noteData');
            $this->assertSame('u-soft-system', $noteDataSys->createdById ?? null, "[$scenarioName] Note soft-deleted system author kept");
        }
    }

    public function testPrepareCollectionCollationGuardDoesNotBlindlyTrustPreloadedAbsentForUnmatchedOrNonAsciiIds(): void
    {
        $viewer = $this->createUser('u-collation');

        // Sub-case A: Unmatched returned row (MariaDB CI: requested 'CASE-CI', batch returned 'case-ci') ->
        // neither 'CASE-CI' nor 'case-other-missing' in that batch may be marked absent; DB-native fallback MUST run.
        $caseCi = $this->createGenericEntity('Case', 'case-ci', ['name' => 'Case CI']);
        $caseExact = $this->createGenericEntity('Case', 'case-1', ['name' => 'Case One']);
        $caseAccent = $this->createGenericEntity('Case', 'cafe', ['name' => 'Cafe Case']);
        $caseRemovedAccent = $this->createGenericEntity('Case', 'cafe-del', ['name' => 'Cafe Deleted']);

        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('where')->willReturnCallback(function (mixed $clause) use ($caseCi, $caseExact): RDBSelectBuilder {
            $ids = is_array($clause) && is_array($clause[Attribute::ID] ?? null) ? $clause[Attribute::ID] : [];
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('find')->willReturnCallback(static function () use ($ids, $caseCi, $caseExact): EntityCollection {
                $matched = [];

                if (in_array('CASE-CI', $ids, true)) {
                    $matched[] = $caseCi; // Unmatched lowercase row triggers $hasUnmatchedReturnedId!
                }

                if (in_array('case-1', $ids, true)) {
                    $matched[] = $caseExact;
                }

                return new EntityCollection($matched, 'Case');
            });

            return $sb;
        });

        $withDeletedFindOneIds = [];
        $caseRepo->method('clone')->willReturnCallback(function (Select $query) use ($caseRemovedAccent, &$withDeletedFindOneIds): RDBSelectBuilder {
            $raw = $query->getRaw();
            $idClause = $raw['whereClause'][Attribute::ID] ?? null;
            $sb = $this->createMock(RDBSelectBuilder::class);
            // Batch withDeleted()->find() returns empty for non-ASCII 'café-del' (simulating driver/accent edge).
            $sb->method('find')->willReturn(new EntityCollection([], 'Case'));
            // DB-native fallback findOne() resolves 'café-del' to $caseRemovedAccent!
            $sb->method('findOne')->willReturnCallback(static function () use ($idClause, $caseRemovedAccent, &$withDeletedFindOneIds): ?CoreEntity {
                $idStr = is_string($idClause) ? $idClause : '';
                $withDeletedFindOneIds[] = $idStr;

                return $idStr === 'café-del' ? $caseRemovedAccent : null;
            });

            return $sb;
        });

        // Batch 1: unmatched returned ID ('CASE-CI' -> returns 'case-ci') -> DB-native fallback MUST run!
        $fallbackLookupsA = [];
        $emA = $this->createMock(EntityManager::class);
        $emA->method('getDefs')->willReturn($this->ormDefs);
        $emA->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emA->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $emA->method('getEntityFactory')->willReturn($this->entityFactory);
        $emA->method('hasRepository')->willReturn(true);
        $emA->method('getRepository')->willReturn($caseRepo);
        $emA->method('getEntityById')->willReturnCallback(static function (string $t, string $id) use (&$fallbackLookupsA, $caseCi): ?Entity {
            $fallbackLookupsA[] = [$t, $id];

            return $t === 'Case' && $id === 'CASE-CI' ? $caseCi : null;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkAdmin')->willReturn(false);

        $serviceA = new RecordService(
            $emA,
            $acl,
            $this->metadata,
            $this->noteAccessControl,
            $this->selectBuilderFactory,
            $this->config,
            $this->preferencesProvider,
        );

        $resA = $serviceA->prepareCollection(
            new EntityCollection([
                $this->createNotification('n-ci', [
                    'type' => Notification::TYPE_ASSIGN,
                    'relatedType' => 'Case',
                    'relatedId' => 'CASE-CI',
                ]),
            ], Notification::ENTITY_TYPE),
            $viewer,
        );

        $this->assertCount(1, $resA, 'Unmatched CI row must NOT be falsely marked absent');
        $this->assertSame([['Case', 'CASE-CI']], $fallbackLookupsA);

        // Batch 2: exact returned 'case-1' + case-colliding 'CASE-1' + non-ASCII 'café' + clean ASCII 'case-truly-absent'
        // + TYPE_ENTITY_REMOVED with non-ASCII 'café-del' and clean ASCII 'case-hard-absent'.
        $fallbackLookupsB = [];
        $emB = $this->createMock(EntityManager::class);
        $emB->method('getDefs')->willReturn($this->ormDefs);
        $emB->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emB->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $emB->method('getEntityFactory')->willReturn($this->entityFactory);
        $emB->method('hasRepository')->willReturn(true);
        $emB->method('getRepository')->willReturn($caseRepo);
        $emB->method('getEntityById')->willReturnCallback(static function (string $t, string $id) use (
            &$fallbackLookupsB,
            $caseExact,
            $caseAccent,
        ): ?Entity {
            $fallbackLookupsB[] = [$t, $id];

            if ($t === 'Case' && $id === 'CASE-1') {
                return $caseExact; // MariaDB CI match
            }

            if ($t === 'Case' && $id === 'café') {
                return $caseAccent; // MariaDB AI match
            }

            return null;
        });

        $serviceB = new RecordService(
            $emB,
            $acl,
            $this->metadata,
            $this->noteAccessControl,
            $this->selectBuilderFactory,
            $this->config,
            $this->preferencesProvider,
        );

        $resB = $serviceB->prepareCollection(
            new EntityCollection([
                $this->createNotification('n-exact', ['type' => Notification::TYPE_ASSIGN, 'relatedType' => 'Case', 'relatedId' => 'case-1']),
                $this->createNotification('n-case-collide', ['type' => Notification::TYPE_ASSIGN, 'relatedType' => 'Case', 'relatedId' => 'CASE-1']),
                $this->createNotification('n-non-ascii', ['type' => Notification::TYPE_ASSIGN, 'relatedType' => 'Case', 'relatedId' => 'café']),
                $this->createNotification('n-clean-absent', ['type' => Notification::TYPE_ASSIGN, 'relatedType' => 'Case', 'relatedId' => 'case-truly-absent']),
                $this->createNotification('n-rem-non-ascii', ['type' => Notification::TYPE_ENTITY_REMOVED, 'relatedType' => 'Case', 'relatedId' => 'café-del']),
                $this->createNotification('n-rem-clean-absent', ['type' => Notification::TYPE_ENTITY_REMOVED, 'relatedType' => 'Case', 'relatedId' => 'case-hard-absent']),
            ], Notification::ENTITY_TYPE),
            $viewer,
        );

        $keptIdsB = array_map(static fn (Notification $n): string => $n->getId(), [...$resB]);
        $this->assertSame(['n-exact', 'n-case-collide', 'n-non-ascii', 'n-rem-non-ascii'], $keptIdsB);

        // DB-native fallback runs ONLY for 'CASE-1', 'café', and 'café-del' — NEVER for clean ASCII absent IDs!
        $this->assertSame([
            ['Case', 'CASE-1'],
            ['Case', 'café'],
            ['Case', 'café-del'],
        ], $fallbackLookupsB);
        $this->assertSame(['café-del'], $withDeletedFindOneIds);
    }

    public function testGetGroupedLookaheadSkipsAlreadyKnownPreloadedAbsentIdsAcrossBatches(): void
    {
        $viewer = $this->createUser('u-lookahead-absent');

        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->with('notificationGrouping')->willReturn(true);
        $this->preferencesProvider->method('tryGet')->with('u-lookahead-absent')->willReturn($prefs);
        $this->config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'notificationGrouping' ? true : null
        );

        $coreBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreBuilder->method('from')->willReturnSelf();
        $coreBuilder->method('withSearchParams')->willReturnSelf();
        $coreBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $coreBuilder->method('buildQueryBuilder')
            ->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Notification::ENTITY_TYPE));
        $this->selectBuilderFactory->method('create')->willReturn($coreBuilder);

        $liveCase = $this->createGenericEntity('Case', 'case-live-ok', ['name' => 'Live Case OK']);

        // Batch 1 (maxSize=2 -> fetchLimit=3): 3 rows all referencing missing 'case-gone-shared' + missing User 'u-gone-shared'.
        // Under LEVEL_TEAM, all 3 are dropped -> triggers lookahead Batch 2!
        $batch1Rows = [
            [
                'id' => 'n-b1-1',
                'groupType' => null,
                'relatedParentType' => 'Case',
                'relatedParentId' => 'case-gone-shared',
                'relatedType' => 'Case',
                'relatedId' => 'case-gone-shared',
                'createdById' => 'u-gone-shared',
                'number' => 100,
                'read' => false,
                'groupedUnreadCount' => 1,
                'actionId' => null,
                'type' => Notification::TYPE_ASSIGN,
            ],
            [
                'id' => 'n-b1-2',
                'groupType' => null,
                'relatedParentType' => 'Case',
                'relatedParentId' => 'case-gone-shared',
                'relatedType' => 'Case',
                'relatedId' => 'case-gone-shared',
                'createdById' => 'u-gone-shared',
                'number' => 99,
                'read' => false,
                'groupedUnreadCount' => 1,
                'actionId' => null,
                'type' => Notification::TYPE_ASSIGN,
            ],
            [
                'id' => 'n-b1-3',
                'groupType' => null,
                'relatedParentType' => 'Case',
                'relatedParentId' => 'case-gone-shared',
                'relatedType' => 'Case',
                'relatedId' => 'case-gone-shared',
                'createdById' => 'u-gone-shared',
                'number' => 98,
                'read' => false,
                'groupedUnreadCount' => 1,
                'actionId' => null,
                'type' => Notification::TYPE_ASSIGN,
            ],
        ];

        // Batch 2: references the SAME missing 'case-gone-shared' & 'u-gone-shared' plus live 'case-live-ok'.
        $batch2Rows = [
            [
                'id' => 'n-b2-1',
                'groupType' => null,
                'relatedParentType' => 'Case',
                'relatedParentId' => 'case-gone-shared',
                'relatedType' => 'Case',
                'relatedId' => 'case-gone-shared',
                'createdById' => 'u-gone-shared',
                'number' => 97,
                'read' => false,
                'groupedUnreadCount' => 1,
                'actionId' => null,
                'type' => Notification::TYPE_ASSIGN,
            ],
            [
                'id' => 'n-b2-2',
                'groupType' => Notification::GROUP_TYPE_RECORD,
                'relatedParentType' => 'Case',
                'relatedParentId' => 'case-live-ok',
                'createdById' => 'u-gone-shared',
                'number' => 96,
                'read' => false,
                'groupedUnreadCount' => 1,
                'actionId' => null,
                'type' => null,
            ],
        ];

        $caseStats = [];
        $userStats = [];
        $caseRepo = $this->createRecordRepositoryWithDeleted('Case', ['case-live-ok' => $liveCase], [], $caseStats);
        $userRepo = $this->createRecordRepositoryWithDeleted(User::ENTITY_TYPE, [], [], $userStats);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory
            ->method('create')
            ->with(Notification::ENTITY_TYPE)
            ->willReturnCallback(static fn (): EntityCollection => new EntityCollection([], Notification::ENTITY_TYPE));

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo
            ->method('getNew')
            ->willReturnCallback(fn (): Notification => new Notification(
                Notification::ENTITY_TYPE,
                $this->rawDefsMap[Notification::ENTITY_TYPE],
                $this->entityManager,
                $this->createNotificationValueAccessorFactory(),
            ));

        $unionBatch = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(function (Query $query) use (&$unionBatch, $batch1Rows, $batch2Rows): PDOStatement {
            if ($query instanceof Union) {
                $unionBatch++;

                return $this->createStatementFromRows($unionBatch === 1 ? $batch1Rows : $batch2Rows);
            }

            return $this->createStatementFromRows([]);
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($this->ormDefs);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getEntityFactory')->willReturn($this->entityFactory);
        $em->method('getCollectionFactory')->willReturn($collectionFactory);
        $em->method('getRDBRepositoryByClass')->with(Notification::class)->willReturn($notifRepo);
        $em->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => in_array($type, ['Case', User::ENTITY_TYPE], true)
        );
        $em->method('getRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => match ($type) {
                'Case' => $caseRepo,
                User::ENTITY_TYPE => $userRepo,
                default => throw new \RuntimeException("Unexpected repository $type"),
            }
        );
        $em->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('checkAdmin')->willReturn(false);

        $service = new RecordService(
            $em,
            $acl,
            $this->metadata,
            $this->noteAccessControl,
            $this->selectBuilderFactory,
            $this->config,
            $this->preferencesProvider,
        );

        $recordCollection = $service->get($viewer, SearchParams::create()->withMaxSize(2));
        $items = [...$recordCollection->getCollection()];

        $this->assertSame(2, $unionBatch, 'Grouped lookahead must run 2 batches');
        $this->assertCount(1, $items);
        $this->assertSame('n-b2-2', $items[0]->getId());
        $this->assertSame('Live Case OK', $items[0]->get('relatedParentName'));

        // Batch 1 queries ['case-gone-shared']; Batch 2 MUST skip 'case-gone-shared' and query ONLY ['case-live-ok']!
        $this->assertSame([
            ['case-gone-shared'],
            ['case-live-ok'],
        ], $caseStats['whereIdBatches'], 'Grouped lookahead must NOT re-query already-known absent Case IDs');

        // Batch 1 queries ['u-gone-shared'] once live + once withDeleted; Batch 2 MUST NOT re-query it!
        $this->assertSame([['u-gone-shared']], $userStats['whereIdBatches']);
        $this->assertSame([['u-gone-shared']], $userStats['withDeletedWhereIdBatches']);
        $this->assertSame(0, $userStats['findOneCalls']);
    }
}
