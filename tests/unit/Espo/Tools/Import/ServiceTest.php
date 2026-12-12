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

namespace tests\unit\Espo\Tools\Import;

use DateTimeImmutable;
use Espo\Core\Acl;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\ActionHistory\Action;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportEntity as ImportEntityEntity;
use Espo\ORM\BaseEntity;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Metadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\Repository;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Import\ImportFactory;
use Espo\Tools\Import\Service;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

class ServiceTest extends TestCase
{
    /**
     * @param array<string, list<array<string, mixed>>> $tables
     * @param array<string, mixed> $options
     * @return array{
     *     service: Service,
     *     import: ImportEntity,
     *     queries: array<int, array{
     *         type: 'select'|'delete',
     *         from: string,
     *         where: array<int|string, mixed>,
     *         mysqlSql: string,
     *         pgSql: string,
     *     }>,
     *     events: list<string>,
     *     removedEntities: list<array{entityType: string, id: string, options: array<string, mixed>}>,
     *     actionHistory: list<array{action: string, id: string}>,
     *     customDeletedFromDbIds: list<string>,
     *     importEntityRowsFetched: int,
     *     maxFetchedBeforeFirstBatchQuery: int,
     *     tables: array<string, list<array<string, mixed>>>,
     * }
     */
    private function createHarness(array $tables, array $options = []): array
    {
        $ormDefs = [
            ImportEntity::ENTITY_TYPE => [
                'attributes' => [
                    Attribute::ID => ['type' => AttributeType::ID],
                    Field::CREATED_AT => ['type' => AttributeType::DATETIME],
                    Attribute::DELETED => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            ImportEntityEntity::ENTITY_TYPE => [
                'attributes' => [
                    Attribute::ID => ['type' => AttributeType::ID],
                    'importId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::VARCHAR],
                    'entityId' => ['type' => AttributeType::FOREIGN_ID],
                    'isImported' => ['type' => AttributeType::BOOL, 'default' => false],
                    'isDuplicate' => ['type' => AttributeType::BOOL, 'default' => false],
                    Attribute::DELETED => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            'Contact' => [
                'attributes' => [
                    Attribute::ID => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    Attribute::DELETED => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [
                    'teams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                        'midKeys' => ['entityId', 'teamId'],
                        'conditions' => ['entityType' => 'Contact'],
                    ],
                    'opportunities' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Opportunity',
                        'relationName' => 'contactOpportunity',
                        'midKeys' => ['contactId', 'opportunityId'],
                    ],
                    'account' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => 'Account',
                        'key' => 'accountId',
                        'foreignKey' => 'id',
                    ],
                    'notes' => [
                        'type' => RelationType::HAS_MANY,
                        'entity' => 'Note',
                        'foreignKey' => 'parentId',
                    ],
                ],
            ],
            'BrokenRelEntity' => [
                'attributes' => [
                    Attribute::ID => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    Attribute::DELETED => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [
                    'missingRelName' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'midKeys' => ['entityId', 'teamId'],
                    ],
                    'emptyRelName' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => '',
                        'midKeys' => ['entityId', 'teamId'],
                    ],
                    'missingMidKeys' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                    ],
                    'emptyMidKey' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                        'midKeys' => ['', 'teamId'],
                    ],
                    'validTeams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                        'midKeys' => ['entityId', 'teamId'],
                        'conditions' => ['entityType' => 'BrokenRelEntity'],
                    ],
                ],
            ],
            'Account' => [
                'attributes' => [
                    Attribute::ID => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    Attribute::DELETED => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [
                    'teams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                        'midKeys' => ['entityId', 'teamId'],
                        'conditions' => [
                            'entityType' => 'Account',
                            'deleted' => false,
                            'role' => null,
                        ],
                    ],
                ],
            ],
            'CollidingEntity' => [
                'attributes' => [
                    Attribute::ID => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    Attribute::DELETED => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [
                    'teams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                        'relationName' => 'entityTeam',
                        'midKeys' => ['entityId', 'teamId'],
                        'conditions' => [
                            'entityId' => 'special-only',
                            'entityType' => 'CollidingEntity',
                        ],
                    ],
                ],
            ],
            'CustomDeleteEntity' => [
                'attributes' => [
                    Attribute::ID => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    Attribute::DELETED => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            'EntityTeam' => [
                'attributes' => [
                    Attribute::ID => ['type' => AttributeType::ID],
                    'entityId' => ['type' => AttributeType::FOREIGN_ID],
                    'teamId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::VARCHAR],
                    'role' => ['type' => AttributeType::VARCHAR],
                    Attribute::DELETED => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            'ContactOpportunity' => [
                'attributes' => [
                    Attribute::ID => ['type' => AttributeType::ID],
                    'contactId' => ['type' => AttributeType::FOREIGN_ID],
                    'opportunityId' => ['type' => AttributeType::FOREIGN_ID],
                    Attribute::DELETED => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
        ];

        $metadataProvider = new class ($ormDefs) implements MetadataDataProvider {
            /**
             * @param array<string, array<string, mixed>> $defs
             */
            public function __construct(private array $defs)
            {}

            /**
             * @return array<string, array<string, mixed>>
             */
            public function get(): array
            {
                return $this->defs;
            }
        };

        $metadata = new Metadata($metadataProvider);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')
            ->willReturnCallback(static function (string $value): string {
                return "'" . str_replace("'", "\\'", $value) . "'";
            });

        $entityManager = $this->createMock(EntityManager::class);

        $entityFactory = new class ($ormDefs, $entityManager) implements EntityFactory {
            /**
             * @param array<string, array<string, mixed>> $defs
             */
            public function __construct(
                private array $defs,
                private EntityManager $entityManager,
            ) {}

            public function create(string $entityType): Entity
            {
                $def = $this->defs[$entityType] ?? [
                    'attributes' => [
                        Attribute::ID => ['type' => AttributeType::ID],
                        Attribute::DELETED => ['type' => AttributeType::BOOL, 'default' => false],
                    ],
                    'relations' => [],
                ];

                if ($entityType === ImportEntity::ENTITY_TYPE) {
                    return new ImportEntity($entityType, $def, $this->entityManager);
                }

                if ($entityType === ImportEntityEntity::ENTITY_TYPE) {
                    return new ImportEntityEntity($entityType, $def, $this->entityManager);
                }

                return new BaseEntity($entityType, $def, $this->entityManager);
            }

            public function setEntityManager(EntityManager $entityManager): void
            {
                $this->entityManager = $entityManager;
            }

            public function setValueAccessorFactory(ValueAccessorFactory $valueAccessorFactory): void
            {}
        };

        $mysqlComposer = new MysqlQueryComposer($pdo, $entityFactory, $metadata);
        $pgComposer = new PostgresqlQueryComposer($pdo, $entityFactory, $metadata);

        $state = [
            'queries' => [],
            'events' => [],
            'removedEntities' => [],
            'actionHistory' => [],
            'customDeletedFromDbIds' => [],
            'importEntityRowsFetched' => 0,
            'maxFetchedBeforeFirstBatchQuery' => 0,
            'tables' => $tables,
        ];

        $reverseSelectOrder = (bool) ($options['reverseSelectOrder'] ?? false);
        /** @var list<string> $ciPadTables */
        $ciPadTables = is_array($options['caseInsensitivePadSpaceTables'] ?? null)
            ? $options['caseInsensitivePadSpaceTables']
            : [];

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')
            ->willReturnCallback(function (Query $query) use (
                &$state,
                $mysqlComposer,
                $pgComposer,
                $reverseSelectOrder,
                $ciPadTables,
            ): PDOStatement {
                $mysqlSql = $mysqlComposer->compose($query);
                $pgSql = $pgComposer->compose($query);

                if ($query instanceof Select) {
                    $raw = $query->getRaw();
                    $from = (string) ($raw['from'] ?? '');
                    /** @var array<int|string, mixed> $where */
                    $where = is_array($raw['whereClause'] ?? null) ? $raw['whereClause'] : [];

                    $state['queries'][] = [
                        'type' => 'select',
                        'from' => $from,
                        'where' => $where,
                        'mysqlSql' => $mysqlSql,
                        'pgSql' => $pgSql,
                    ];
                    $state['events'][] = "select:{$from}";

                    if ($from !== ImportEntityEntity::ENTITY_TYPE && $state['maxFetchedBeforeFirstBatchQuery'] === 0) {
                        $state['maxFetchedBeforeFirstBatchQuery'] = $state['importEntityRowsFetched'];
                    }

                    $useCiPad = in_array($from, $ciPadTables, true);
                    $rows = $this->filterRows($state['tables'][$from] ?? [], $where, includeDeleted: false, caseInsensitivePadSpace: $useCiPad);

                    if ($reverseSelectOrder && $from !== ImportEntityEntity::ENTITY_TYPE) {
                        $rows = array_reverse($rows);
                    }

                    $limit = $raw['limit'] ?? null;

                    if (is_int($limit)) {
                        $rows = array_slice($rows, 0, $limit);
                    }

                    $index = 0;
                    $isImportEntitySelect = $from === ImportEntityEntity::ENTITY_TYPE;

                    $sth = $this->createMock(PDOStatement::class);
                    $sth->method('fetch')
                        ->willReturnCallback(static function () use ($rows, &$index, $isImportEntitySelect, &$state) {
                            if (!isset($rows[$index])) {
                                return false;
                            }

                            $row = $rows[$index];
                            $index++;

                            if ($isImportEntitySelect) {
                                $state['importEntityRowsFetched']++;
                            }

                            return $row;
                        });
                    $sth->method('execute')
                        ->willReturnCallback(static function () use (&$index): bool {
                            $index = 0;

                            return true;
                        });

                    return $sth;
                }

                if ($query instanceof Delete) {
                    $raw = $query->getRaw();
                    $from = (string) ($raw['from'] ?? '');
                    /** @var array<int|string, mixed> $where */
                    $where = is_array($raw['whereClause'] ?? null) ? $raw['whereClause'] : [];

                    $state['queries'][] = [
                        'type' => 'delete',
                        'from' => $from,
                        'where' => $where,
                        'mysqlSql' => $mysqlSql,
                        'pgSql' => $pgSql,
                    ];
                    $state['events'][] = "delete:{$from}";

                    if (isset($state['tables'][$from])) {
                        $useCiPad = in_array($from, $ciPadTables, true);
                        $remaining = [];

                        foreach ($state['tables'][$from] as $row) {
                            if (!$this->rowMatchesWhere($row, $where, $useCiPad)) {
                                $remaining[] = $row;
                            }
                        }

                        $state['tables'][$from] = $remaining;
                    }

                    return $this->createMock(PDOStatement::class);
                }

                $this->fail('Unexpected query class: ' . get_class($query));
            });

        $relationsMap = new RelationsMap();
        $collectionFactory = new CollectionFactory($entityManager, $relationsMap);
        $baseMapper = new BaseMapper($pdo, $entityFactory, $collectionFactory, $metadata, $queryExecutor);
        $transactionManager = $this->createMock(TransactionManager::class);

        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getMapper')->willReturn($baseMapper);
        $entityManager->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getEntityFactory')->willReturn($entityFactory);
        $entityManager->method('getDefs')->willReturn($metadata->getDefs());

        $repositories = [];

        foreach (array_keys($ormDefs) as $type) {
            if ($type === 'CustomDeleteEntity') {
                $customRepo = new class ($type, $entityManager, $entityFactory, $state) extends RDBRepository {
                    /** @var array<string, mixed> */
                    private array $stateRef;

                    /**
                     * @param array<string, mixed> $stateRef
                     */
                    public function __construct(
                        string $entityType,
                        EntityManager $entityManager,
                        EntityFactory $entityFactory,
                        array &$stateRef,
                    ) {
                        parent::__construct($entityType, $entityManager, $entityFactory);
                        $this->stateRef = &$stateRef;
                    }

                    public function deleteFromDb(string $id, bool $onlyDeleted = false): void
                    {
                        $this->stateRef['customDeletedFromDbIds'][] = $id;
                        $this->stateRef['events'][] = "customDeleteFromDb:{$this->entityType}:{$id}";
                    }
                };

                $repositories[$type] = $customRepo;

                continue;
            }

            if ($type === 'Account') {
                // Subclass inheriting RDBRepository::deleteFromDb() without overriding it
                // (mirrors Espo\Core\Repositories\Database and entity repositories).
                $repositories[$type] = new class ($type, $entityManager, $entityFactory) extends RDBRepository {};

                continue;
            }

            $repositories[$type] = new RDBRepository($type, $entityManager, $entityFactory);
        }

        /** @var list<string> $nonRdbEntityTypes */
        $nonRdbEntityTypes = is_array($options['nonRdbEntityTypes'] ?? null)
            ? $options['nonRdbEntityTypes']
            : [];

        foreach ($nonRdbEntityTypes as $nonRdbType) {
            $repositories[$nonRdbType] = $this->createMock(Repository::class);
        }

        $import = $entityFactory->create(ImportEntity::ENTITY_TYPE);
        assert($import instanceof ImportEntity);
        $importId = (string) ($options['importId'] ?? 'imp-1');
        $import->set(Attribute::ID, $importId);

        if (array_key_exists('createdAt', $options)) {
            if ($options['createdAt'] !== null) {
                $import->set(Field::CREATED_AT, $options['createdAt']);
            }
        } else {
            $import->set(
                Field::CREATED_AT,
                (new DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s'),
            );
        }

        $importExists = (bool) ($options['importExists'] ?? true);

        $entityManager->method('getEntityById')
            ->willReturnCallback(
                static fn (string $entityType, string $id): ?Entity =>
                    $importExists && $entityType === ImportEntity::ENTITY_TYPE && $id === $importId
                        ? $import
                        : null,
            );

        $entityManager->method('hasRepository')
            ->willReturnCallback(static fn (string $entityType): bool => isset($repositories[$entityType]));

        $entityManager->method('getRepository')
            ->willReturnCallback(static fn (string $entityType): Repository => $repositories[$entityType]);

        $entityManager->method('getRDBRepository')
            ->willReturnCallback(static function (string $entityType) use ($repositories): RDBRepository {
                $repo = $repositories[$entityType] ?? null;

                if (!$repo instanceof RDBRepository) {
                    throw new RuntimeException("Repository '{$entityType}' is not RDBRepository.");
                }

                return $repo;
            });

        /** @var array<string, Throwable> $throwOnRemoveEntity */
        $throwOnRemoveEntity = is_array($options['throwOnRemoveEntity'] ?? null)
            ? $options['throwOnRemoveEntity']
            : [];

        $entityManager->method('removeEntity')
            ->willReturnCallback(static function (Entity $entity, array $removeOptions = []) use (&$state, $throwOnRemoveEntity): void {
                $entityType = $entity->getEntityType();
                $id = $entity->getId();
                $key = "{$entityType}:{$id}";

                if (isset($throwOnRemoveEntity[$key])) {
                    $state['events'][] = "removeEntityThrow:{$entityType}:{$id}";

                    throw $throwOnRemoveEntity[$key];
                }

                $state['removedEntities'][] = [
                    'entityType' => $entityType,
                    'id' => $id,
                    'options' => $removeOptions,
                ];
                $state['events'][] = "removeEntity:{$entityType}:{$id}";

                if (isset($state['tables'][$entityType])) {
                    foreach ($state['tables'][$entityType] as &$row) {
                        if (($row[Attribute::ID] ?? null) === $id) {
                            $row[Attribute::DELETED] = true;
                        }
                    }
                    unset($row);
                }
            });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturn((bool) ($options['scopeAccess'] ?? true));
        $acl->method('checkEntityDelete')
            ->willReturn((bool) ($options['deleteAccess'] ?? true));

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('processActionHistoryRecord')
            ->willReturnCallback(static function (string $action, Entity $entity) use (&$state): void {
                $state['actionHistory'][] = [
                    'action' => $action,
                    'id' => $entity->getId(),
                ];
                $state['events'][] = "actionHistory:{$action}:{$entity->getId()}";
            });

        $recordServiceContainer = $this->createMock(ServiceContainer::class);
        $recordServiceContainer->method('get')
            ->with(ImportEntity::ENTITY_TYPE)
            ->willReturn($recordService);

        $service = new Service(
            $this->createMock(ImportFactory::class),
            $recordServiceContainer,
            $entityManager,
            $acl,
            $this->createMock(FileStorageManager::class),
        );

        return [
            'service' => $service,
            'import' => $import,
            'queries' => &$state['queries'],
            'events' => &$state['events'],
            'removedEntities' => &$state['removedEntities'],
            'actionHistory' => &$state['actionHistory'],
            'customDeletedFromDbIds' => &$state['customDeletedFromDbIds'],
            'importEntityRowsFetched' => &$state['importEntityRowsFetched'],
            'maxFetchedBeforeFirstBatchQuery' => &$state['maxFetchedBeforeFirstBatchQuery'],
            'tables' => &$state['tables'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int|string, mixed> $where
     * @return list<array<string, mixed>>
     */
    private function filterRows(
        array $rows,
        array $where,
        bool $includeDeleted,
        bool $caseInsensitivePadSpace = false,
    ): array {
        $matched = [];

        foreach ($rows as $row) {
            if (!$includeDeleted && !empty($row[Attribute::DELETED])) {
                continue;
            }

            if ($this->rowMatchesWhere($row, $where, $caseInsensitivePadSpace)) {
                $matched[] = $row;
            }
        }

        return $matched;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int|string, mixed> $where
     */
    private function rowMatchesWhere(array $row, array $where, bool $caseInsensitivePadSpace = false): bool
    {
        foreach ($where as $key => $expected) {
            if (is_int($key) && is_array($expected)) {
                if (!$this->rowMatchesWhere($row, $expected, $caseInsensitivePadSpace)) {
                    return false;
                }

                continue;
            }

            if (!is_string($key)) {
                continue;
            }

            $actual = $row[$key] ?? null;

            if (is_array($expected)) {
                $matched = false;

                foreach ($expected as $candidate) {
                    if ($this->valuesMatch($actual, $candidate, $caseInsensitivePadSpace)) {
                        $matched = true;

                        break;
                    }
                }

                if (!$matched) {
                    return false;
                }

                continue;
            }

            if (!$this->valuesMatch($actual, $expected, $caseInsensitivePadSpace)) {
                return false;
            }
        }

        return true;
    }

    private function valuesMatch(mixed $actual, mixed $expected, bool $caseInsensitivePadSpace): bool
    {
        if ($actual === $expected) {
            return true;
        }

        if ($caseInsensitivePadSpace && is_string($actual) && is_string($expected)) {
            return strtolower(rtrim($actual, ' ')) === strtolower(rtrim($expected, ' '));
        }

        return false;
    }

    public function testRevertRecentImportBatchesSelectsRelationsAndHardDeletes(): void
    {
        $importEntities = [];
        $contacts = [];

        foreach (['c1', 'c2', 'c3', 'c4', 'c5'] as $idx => $id) {
            $importEntities[] = [
                'id' => 'ie-' . ($idx + 1),
                'importId' => 'imp-1',
                'entityType' => 'Contact',
                'entityId' => $id,
                'isImported' => true,
                'isDuplicate' => false,
                'deleted' => false,
            ];
            $contacts[] = ['id' => $id, 'name' => "Contact {$id}", 'deleted' => false];
        }

        $h = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => $importEntities,
                'Contact' => $contacts,
                'EntityTeam' => [
                    ['id' => 'et1', 'entityId' => 'c1', 'teamId' => 't1', 'entityType' => 'Contact', 'deleted' => false],
                    ['id' => 'et2', 'entityId' => 'c1', 'teamId' => 't1', 'entityType' => 'Account', 'deleted' => false],
                    ['id' => 'et3', 'entityId' => 'c5', 'teamId' => 't2', 'entityType' => 'Contact', 'deleted' => false],
                ],
                'ContactOpportunity' => [
                    ['id' => 'co1', 'contactId' => 'c2', 'opportunityId' => 'o1', 'deleted' => false],
                    ['id' => 'co2', 'contactId' => 'keep', 'opportunityId' => 'o2', 'deleted' => false],
                ],
            ],
            [
                'reverseSelectOrder' => true,
            ],
        );

        $h['service']->revert('imp-1');

        $contactSelects = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'select' && $q['from'] === 'Contact',
        ));
        $entityTeamDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'EntityTeam',
        ));
        $contactOppDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'ContactOpportunity',
        ));
        $contactHardDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'Contact',
        ));

        // 1 batched SELECT instead of 5 single-row SELECTs.
        $this->assertCount(1, $contactSelects);
        // 1 batched DELETE per MANY_MANY relation instead of 5 * 2 = 10 DELETEs.
        $this->assertCount(1, $entityTeamDeletes);
        $this->assertCount(1, $contactOppDeletes);
        // 1 batched hard DELETE instead of 5 single-row DELETEs.
        $this->assertCount(1, $contactHardDeletes);

        // Verify MariaDB 11.4 and PostgreSQL 17 SQL parity.
        $this->assertSame(
            "DELETE FROM `entity_team` WHERE entity_team.entity_id IN ('c1','c2','c3','c4','c5') AND entity_team.entity_type = 'Contact'",
            $entityTeamDeletes[0]['mysqlSql'],
        );
        $this->assertSame(
            'DELETE FROM "entity_team" WHERE "entity_team"."entity_id" IN (\'c1\',\'c2\',\'c3\',\'c4\',\'c5\') AND "entity_team"."entity_type" = \'Contact\'',
            $entityTeamDeletes[0]['pgSql'],
        );

        $this->assertSame(
            "DELETE FROM `contact_opportunity` WHERE contact_opportunity.contact_id IN ('c1','c2','c3','c4','c5')",
            $contactOppDeletes[0]['mysqlSql'],
        );
        $this->assertSame(
            'DELETE FROM "contact_opportunity" WHERE "contact_opportunity"."contact_id" IN (\'c1\',\'c2\',\'c3\',\'c4\',\'c5\')',
            $contactOppDeletes[0]['pgSql'],
        );

        $this->assertSame(
            "DELETE FROM `contact` WHERE contact.id IN ('c1','c2','c3','c4','c5')",
            $contactHardDeletes[0]['mysqlSql'],
        );
        $this->assertSame(
            'DELETE FROM "contact" WHERE "contact"."id" IN (\'c1\',\'c2\',\'c3\',\'c4\',\'c5\')',
            $contactHardDeletes[0]['pgSql'],
        );

        // Verify exact execution order:
        // SELECT ImportEntity -> SELECT Contact -> removeEntity x5 (first-seen order!) -> DELETE relations -> DELETE Contact -> removeEntity Import -> actionHistory
        $this->assertSame(
            [
                'select:ImportEntity',
                'select:Contact',
                'removeEntity:Contact:c1',
                'removeEntity:Contact:c2',
                'removeEntity:Contact:c3',
                'removeEntity:Contact:c4',
                'removeEntity:Contact:c5',
                'delete:EntityTeam',
                'delete:ContactOpportunity',
                'delete:Contact',
                'delete:ImportEntity',
                'removeEntity:Import:imp-1',
                'actionHistory:delete:imp-1',
            ],
            $h['events'],
        );

        // Verify exact SaveOption flags on every removed Contact entity.
        $expectedOptions = [
            SaveOption::NO_STREAM => true,
            SaveOption::NO_NOTIFICATIONS => true,
            SaveOption::SILENT => true,
            SaveOption::IMPORT => true,
        ];

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($expectedOptions, $h['removedEntities'][$i]['options']);
        }

        // Verify Account's EntityTeam row and unrelated ContactOpportunity row were preserved.
        $this->assertCount(1, $h['tables']['EntityTeam']);
        $this->assertSame('et2', $h['tables']['EntityTeam'][0]['id']);
        $this->assertCount(1, $h['tables']['ContactOpportunity']);
        $this->assertSame('co2', $h['tables']['ContactOpportunity'][0]['id']);
        $this->assertSame([], $h['tables']['Contact']);
    }

    public function testRevertOldImportSkipsRelationAndHardDeletesButBatchesSelect(): void
    {
        $importEntities = [];
        $contacts = [];

        foreach (['c1', 'c2', 'c3', 'c4'] as $idx => $id) {
            $importEntities[] = [
                'id' => 'ie-' . ($idx + 1),
                'importId' => 'imp-old',
                'entityType' => 'Contact',
                'entityId' => $id,
                'isImported' => true,
                'isDuplicate' => false,
                'deleted' => false,
            ];
            $contacts[] = ['id' => $id, 'name' => "Contact {$id}", 'deleted' => false];
        }

        $h = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => $importEntities,
                'Contact' => $contacts,
            ],
            [
                'importId' => 'imp-old',
                'createdAt' => (new DateTimeImmutable('-5 days'))->format('Y-m-d H:i:s'),
            ],
        );

        $h['service']->revert('imp-old');

        $contactSelects = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'select' && $q['from'] === 'Contact',
        ));
        $nonImportEntityDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] !== ImportEntityEntity::ENTITY_TYPE,
        ));
        $importEntityDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === ImportEntityEntity::ENTITY_TYPE,
        ));

        $this->assertCount(1, $contactSelects);
        $this->assertCount(0, $nonImportEntityDeletes);
        $this->assertCount(1, $importEntityDeletes);
        $this->assertCount(5, $h['removedEntities']); // 4 Contacts + 1 Import
        $this->assertSame([['action' => Action::DELETE, 'id' => 'imp-old']], $h['actionHistory']);
    }

    public function testRemoveDuplicatesStreamsInChunksOf200WithBoundedMemory(): void
    {
        $importEntities = [];
        $contacts = [];

        for ($i = 1; $i <= 450; $i++) {
            $id = 'dup-' . $i;
            $importEntities[] = [
                'id' => 'ie-' . $i,
                'importId' => 'imp-dup',
                'entityType' => 'Contact',
                'entityId' => $id,
                'isImported' => false,
                'isDuplicate' => true,
                'deleted' => false,
            ];
            $contacts[] = ['id' => $id, 'name' => "Dup {$i}", 'deleted' => false];
        }

        $h = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => $importEntities,
                'Contact' => $contacts,
            ],
            [
                'importId' => 'imp-dup',
            ],
        );

        $h['service']->removeDuplicates('imp-dup');

        // Bounded streaming: first batch query fires after fetching 200 rows, NOT after all 450!
        $this->assertSame(200, $h['maxFetchedBeforeFirstBatchQuery']);
        $this->assertSame(450, $h['importEntityRowsFetched']);

        $contactSelects = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'select' && $q['from'] === 'Contact',
        ));
        $entityTeamDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'EntityTeam',
        ));
        $contactOppDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'ContactOpportunity',
        ));
        $contactHardDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'Contact',
        ));

        // 450 records -> 3 chunks (200 + 200 + 50):
        // SELECTs: 3 (down from 450)
        // Relation DELETEs: 6 (down from 900)
        // Hard DELETEs: 3 (down from 450)
        $this->assertCount(3, $contactSelects);
        $this->assertCount(3, $entityTeamDeletes);
        $this->assertCount(3, $contactOppDeletes);
        $this->assertCount(3, $contactHardDeletes);

        // Verify chunk sizes: 200, 200, 50.
        $this->assertIsArray($contactSelects[0]['where'][Attribute::ID]);
        $this->assertIsArray($contactSelects[1]['where'][Attribute::ID]);
        $this->assertIsArray($contactSelects[2]['where'][Attribute::ID]);
        $this->assertCount(200, $contactSelects[0]['where'][Attribute::ID]);
        $this->assertCount(200, $contactSelects[1]['where'][Attribute::ID]);
        $this->assertCount(50, $contactSelects[2]['where'][Attribute::ID]);

        // All 450 entities had removeEntity() called; Import itself is NOT removed in removeDuplicates().
        $this->assertCount(450, $h['removedEntities']);
        $this->assertSame([], $h['actionHistory']);
        $this->assertSame([], $h['tables']['Contact']);
    }

    public function testDeduplicatesWithinAndAcrossChunksGroupsMixedTypesAndSkipsMissing(): void
    {
        $importEntities = [
            // Chunk 1: mixed Contact + Account, intra-chunk duplicate c1, missing c-missing.
            ['id' => 'ie-1', 'importId' => 'imp-mix', 'entityType' => 'Contact', 'entityId' => 'c1', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
            ['id' => 'ie-2', 'importId' => 'imp-mix', 'entityType' => 'Account', 'entityId' => 'a1', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
            ['id' => 'ie-3', 'importId' => 'imp-mix', 'entityType' => 'Contact', 'entityId' => 'c1', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
            ['id' => 'ie-4', 'importId' => 'imp-mix', 'entityType' => 'Contact', 'entityId' => 'c-missing', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
            ['id' => 'ie-5', 'importId' => 'imp-mix', 'entityType' => 'Account', 'entityId' => 'a2', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
        ];

        $contacts = [
            ['id' => 'c1', 'name' => 'C1', 'deleted' => false],
        ];
        $accounts = [
            ['id' => 'a1', 'name' => 'A1', 'deleted' => false],
            ['id' => 'a2', 'name' => 'A2', 'deleted' => false],
        ];

        // Fill remaining 196 unique entries in chunk 1 with missing contacts so chunk 1 hits 200 unique items.
        for ($i = 1; $i <= 196; $i++) {
            $importEntities[] = [
                'id' => 'ie-pad-' . $i,
                'importId' => 'imp-mix',
                'entityType' => 'Contact',
                'entityId' => 'missing-pad-' . $i,
                'isImported' => true,
                'isDuplicate' => false,
                'deleted' => false,
            ];
        }

        // Chunk 2: cross-chunk duplicate c1 (already deleted in chunk 1) + another missing ID -> all-missing chunk!
        $importEntities[] = [
            'id' => 'ie-chunk2-1',
            'importId' => 'imp-mix',
            'entityType' => 'Contact',
            'entityId' => 'c1',
            'isImported' => true,
            'isDuplicate' => false,
            'deleted' => false,
        ];
        $importEntities[] = [
            'id' => 'ie-chunk2-2',
            'importId' => 'imp-mix',
            'entityType' => 'Contact',
            'entityId' => 'c-never-existed',
            'isImported' => true,
            'isDuplicate' => false,
            'deleted' => false,
        ];

        $h = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => $importEntities,
                'Contact' => $contacts,
                'Account' => $accounts,
            ],
            [
                'importId' => 'imp-mix',
            ],
        );

        $h['service']->revert('imp-mix');

        $contactSelects = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'select' && $q['from'] === 'Contact',
        ));
        $accountSelects = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'select' && $q['from'] === 'Account',
        ));
        $contactDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'Contact',
        ));
        $accountDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'Account',
        ));

        // 2 Contact SELECTs (chunk 1 + chunk 2), 1 Account SELECT (chunk 1).
        $this->assertCount(2, $contactSelects);
        $this->assertCount(1, $accountSelects);

        // Chunk 2 found 0 contacts -> ZERO relation DELETEs and ZERO hard DELETEs in chunk 2!
        $this->assertCount(1, $contactDeletes);
        $this->assertCount(1, $accountDeletes);

        // Only found IDs are passed to DELETE queries (NOT missing IDs!).
        $this->assertSame(['c1'], $contactDeletes[0]['where'][Attribute::ID]);
        $this->assertSame(['a1', 'a2'], $accountDeletes[0]['where'][Attribute::ID]);

        // Verify Account's relation DELETE with string, bool, and null conditions on both dialects.
        $accountEntityTeamDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool =>
                $q['type'] === 'delete' &&
                $q['from'] === 'EntityTeam' &&
                ($q['where']['entityType'] ?? null) === 'Account',
        ));
        $this->assertCount(1, $accountEntityTeamDeletes);
        $this->assertSame(
            "DELETE FROM `entity_team` WHERE entity_team.entity_id IN ('a1','a2') AND entity_team.entity_type = 'Account' AND entity_team.deleted = 0 AND entity_team.role IS NULL",
            $accountEntityTeamDeletes[0]['mysqlSql'],
        );
        $this->assertSame(
            'DELETE FROM "entity_team" WHERE "entity_team"."entity_id" IN (\'a1\',\'a2\') AND "entity_team"."entity_type" = \'Account\' AND "entity_team"."deleted" = false AND "entity_team"."role" IS NULL',
            $accountEntityTeamDeletes[0]['pgSql'],
        );

        // Entities removed exactly once in order: Contact:c1, Account:a1, Account:a2, Import:imp-mix.
        $removedPairs = array_map(
            static fn (array $r): string => "{$r['entityType']}:{$r['id']}",
            $h['removedEntities'],
        );
        $this->assertSame(
            ['Contact:c1', 'Account:a1', 'Account:a2', 'Import:imp-mix'],
            $removedPairs,
        );
    }

    public function testPreservesZeroAndNumericStringIdsAndSkipsInvalidEntries(): void
    {
        $h = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => [
                    ['id' => 'ie-1', 'importId' => 'imp-zero', 'entityType' => 'Contact', 'entityId' => '0', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                    ['id' => 'ie-2', 'importId' => 'imp-zero', 'entityType' => 'Contact', 'entityId' => '123', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                    ['id' => 'ie-3', 'importId' => 'imp-zero', 'entityType' => 'Contact', 'entityId' => '', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                    ['id' => 'ie-4', 'importId' => 'imp-zero', 'entityType' => 'Contact', 'entityId' => null, 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                    ['id' => 'ie-5', 'importId' => 'imp-zero', 'entityType' => 'Contact', 'entityId' => 456, 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                    ['id' => 'ie-6', 'importId' => 'imp-zero', 'entityType' => '', 'entityId' => 'c1', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                    ['id' => 'ie-7', 'importId' => 'imp-zero', 'entityType' => null, 'entityId' => 'c1', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                    ['id' => 'ie-8', 'importId' => 'imp-zero', 'entityType' => 789, 'entityId' => 'c1', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                    ['id' => 'ie-9', 'importId' => 'imp-zero', 'entityType' => 'NoSuchEntity', 'entityId' => 'c1', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                ],
                'Contact' => [
                    ['id' => '0', 'name' => 'Zero', 'deleted' => false],
                    ['id' => '123', 'name' => 'NumericString', 'deleted' => false],
                    ['id' => 'alpha', 'name' => 'Unrelated', 'deleted' => false],
                ],
            ],
            [
                'importId' => 'imp-zero',
            ],
        );

        $h['service']->removeDuplicates('imp-zero');

        $contactSelects = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'select' && $q['from'] === 'Contact',
        ));
        $contactDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'Contact',
        ));
        $entityTeamDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'EntityTeam',
        ));

        $this->assertCount(1, $contactSelects);
        $this->assertCount(1, $contactDeletes);
        $this->assertCount(1, $entityTeamDeletes);

        // Strict string types preserved (NEVER cast to int 0 or int 123!).
        $this->assertSame(['0', '123'], $contactSelects[0]['where'][Attribute::ID]);
        $this->assertSame(['0', '123'], $contactDeletes[0]['where'][Attribute::ID]);

        // Both MariaDB 11.4 and PostgreSQL 17 MUST quote '0' and '123' as string literals!
        $this->assertStringContainsString("IN ('0','123')", $contactSelects[0]['mysqlSql']);
        $this->assertStringContainsString("IN ('0','123')", $contactSelects[0]['pgSql']);
        $this->assertSame(
            "DELETE FROM `contact` WHERE contact.id IN ('0','123')",
            $contactDeletes[0]['mysqlSql'],
        );
        $this->assertSame(
            'DELETE FROM "contact" WHERE "contact"."id" IN (\'0\',\'123\')',
            $contactDeletes[0]['pgSql'],
        );
        $this->assertSame(
            "DELETE FROM `entity_team` WHERE entity_team.entity_id IN ('0','123') AND entity_team.entity_type = 'Contact'",
            $entityTeamDeletes[0]['mysqlSql'],
        );
        $this->assertSame(
            'DELETE FROM "entity_team" WHERE "entity_team"."entity_id" IN (\'0\',\'123\') AND "entity_team"."entity_type" = \'Contact\'',
            $entityTeamDeletes[0]['pgSql'],
        );

        // Unrelated record 'alpha' untouched.
        $this->assertCount(1, $h['tables']['Contact']);
        $this->assertSame('alpha', $h['tables']['Contact'][0]['id']);
    }

    public function testRelationConditionCollidingWithMidKeyPreservesBothPredicates(): void
    {
        $h = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => [
                    ['id' => 'ie-1', 'importId' => 'imp-col', 'entityType' => 'CollidingEntity', 'entityId' => 'x1', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                    ['id' => 'ie-2', 'importId' => 'imp-col', 'entityType' => 'CollidingEntity', 'entityId' => 'x2', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                ],
                'CollidingEntity' => [
                    ['id' => 'x1', 'name' => 'X1', 'deleted' => false],
                    ['id' => 'x2', 'name' => 'X2', 'deleted' => false],
                ],
            ],
            [
                'importId' => 'imp-col',
            ],
        );

        $h['service']->removeDuplicates('imp-col');

        $entityTeamDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'EntityTeam',
        ));

        $this->assertCount(1, $entityTeamDeletes);

        // Both the relation condition AND the batched midKey IN (...) must be present in both dialects!
        $this->assertSame(
            "DELETE FROM `entity_team` WHERE entity_team.entity_id = 'special-only' AND entity_team.entity_type = 'CollidingEntity' AND (entity_team.entity_id IN ('x1','x2'))",
            $entityTeamDeletes[0]['mysqlSql'],
        );
        $this->assertSame(
            'DELETE FROM "entity_team" WHERE "entity_team"."entity_id" = \'special-only\' AND "entity_team"."entity_type" = \'CollidingEntity\' AND ("entity_team"."entity_id" IN (\'x1\',\'x2\'))',
            $entityTeamDeletes[0]['pgSql'],
        );
    }

    public function testCustomRepositoryOverridingDeleteFromDbFallsBackSafely(): void
    {
        $h = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => [
                    ['id' => 'ie-1', 'importId' => 'imp-custom', 'entityType' => 'CustomDeleteEntity', 'entityId' => 'k1', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                    ['id' => 'ie-2', 'importId' => 'imp-custom', 'entityType' => 'CustomDeleteEntity', 'entityId' => 'k2', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                    ['id' => 'ie-3', 'importId' => 'imp-custom', 'entityType' => 'CustomDeleteEntity', 'entityId' => 'k3', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                ],
                'CustomDeleteEntity' => [
                    ['id' => 'k1', 'name' => 'K1', 'deleted' => false],
                    ['id' => 'k2', 'name' => 'K2', 'deleted' => false],
                    ['id' => 'k3', 'name' => 'K3', 'deleted' => false],
                ],
            ],
            [
                'importId' => 'imp-custom',
            ],
        );

        $h['service']->revert('imp-custom');

        $customSelects = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'select' && $q['from'] === 'CustomDeleteEntity',
        ));
        $directHardDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'CustomDeleteEntity',
        ));

        // Batch SELECT is still used (1 SELECT instead of 3).
        $this->assertCount(1, $customSelects);
        // Must NOT bypass custom deleteFromDb() with a raw Delete query.
        $this->assertCount(0, $directHardDeletes);
        // Custom deleteFromDb() invoked per found ID in first-seen order after removeEntity().
        $this->assertSame(['k1', 'k2', 'k3'], $h['customDeletedFromDbIds']);
    }

    public function testDeleteRelationsSkipsMalformedManyManyRelations(): void
    {
        $h = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => [
                    ['id' => 'ie-1', 'importId' => 'imp-malformed', 'entityType' => 'BrokenRelEntity', 'entityId' => 'b1', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                    ['id' => 'ie-2', 'importId' => 'imp-malformed', 'entityType' => 'BrokenRelEntity', 'entityId' => 'b2', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                ],
                'BrokenRelEntity' => [
                    ['id' => 'b1', 'name' => 'B1', 'deleted' => false],
                    ['id' => 'b2', 'name' => 'B2', 'deleted' => false],
                ],
            ],
            [
                'importId' => 'imp-malformed',
            ],
        );

        $h['service']->removeDuplicates('imp-malformed');

        $entityTeamDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'EntityTeam',
        ));
        $entityHardDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'BrokenRelEntity',
        ));

        // Only the 1 valid MANY_MANY relation executes a DELETE; malformed ones are safely skipped.
        $this->assertCount(1, $entityTeamDeletes);
        $this->assertCount(1, $entityHardDeletes);
        $this->assertSame(
            "DELETE FROM `entity_team` WHERE entity_team.entity_id IN ('b1','b2') AND entity_team.entity_type = 'BrokenRelEntity'",
            $entityTeamDeletes[0]['mysqlSql'],
        );
        $this->assertSame(
            'DELETE FROM "entity_team" WHERE "entity_team"."entity_id" IN (\'b1\',\'b2\') AND "entity_team"."entity_type" = \'BrokenRelEntity\'',
            $entityTeamDeletes[0]['pgSql'],
        );
    }

    public function testEmptyImportRevertAndRemoveDuplicatesEmitNoExtraQueries(): void
    {
        $hRevert = $this->createHarness(
            [ImportEntityEntity::ENTITY_TYPE => []],
            ['importId' => 'imp-empty'],
        );

        $hRevert['service']->revert('imp-empty');

        $this->assertCount(1, $hRevert['queries']);
        $this->assertSame('select', $hRevert['queries'][0]['type']);
        $this->assertSame(ImportEntityEntity::ENTITY_TYPE, $hRevert['queries'][0]['from']);
        $this->assertCount(1, $hRevert['removedEntities']);
        $this->assertSame(ImportEntity::ENTITY_TYPE, $hRevert['removedEntities'][0]['entityType']);
        $this->assertSame([['action' => Action::DELETE, 'id' => 'imp-empty']], $hRevert['actionHistory']);

        $hDup = $this->createHarness(
            [ImportEntityEntity::ENTITY_TYPE => []],
            ['importId' => 'imp-empty-dup'],
        );

        $hDup['service']->removeDuplicates('imp-empty-dup');

        $this->assertCount(1, $hDup['queries']);
        $this->assertSame('select', $hDup['queries'][0]['type']);
        $this->assertSame([], $hDup['removedEntities']);
        $this->assertSame([], $hDup['actionHistory']);
    }

    public function testAclAndNotFoundGuardsForRevertAndRemoveDuplicates(): void
    {
        $noScope = $this->createHarness([], ['scopeAccess' => false]);

        try {
            $noScope['service']->revert('imp-1');
            $this->fail('Expected Forbidden for revert without scope access.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        try {
            $noScope['service']->removeDuplicates('imp-1');
            $this->fail('Expected Forbidden for removeDuplicates without scope access.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        $notFound = $this->createHarness([], ['importExists' => false]);

        try {
            $notFound['service']->revert('imp-1');
            $this->fail('Expected NotFound for revert with missing import.');
        } catch (NotFound) {
            $this->addToAssertionCount(1);
        }

        try {
            $notFound['service']->removeDuplicates('imp-1');
            $this->fail('Expected NotFound for removeDuplicates with missing import.');
        } catch (NotFound) {
            $this->addToAssertionCount(1);
        }

        $noDelete = $this->createHarness([], ['deleteAccess' => false]);

        try {
            $noDelete['service']->revert('imp-1');
            $this->fail('Expected Forbidden for revert without delete access.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        try {
            $noDelete['service']->removeDuplicates('imp-1');
            $this->fail('Expected Forbidden for removeDuplicates without delete access.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }
    }

    public function testPartialRemoveFailureCleansOnlySucceededEntitiesAndPreservesRemainingRelations(): void
    {
        $h = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => [
                    ['id' => 'ie-1', 'importId' => 'imp-partial', 'entityType' => 'Contact', 'entityId' => 'c1', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                    ['id' => 'ie-2', 'importId' => 'imp-partial', 'entityType' => 'Contact', 'entityId' => 'c2', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                    ['id' => 'ie-3', 'importId' => 'imp-partial', 'entityType' => 'Contact', 'entityId' => 'c3', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                ],
                'Contact' => [
                    ['id' => 'c1', 'name' => 'C1', 'deleted' => false],
                    ['id' => 'c2', 'name' => 'C2', 'deleted' => false],
                    ['id' => 'c3', 'name' => 'C3', 'deleted' => false],
                ],
                'EntityTeam' => [
                    ['id' => 'et1', 'entityId' => 'c1', 'teamId' => 't1', 'entityType' => 'Contact', 'deleted' => false],
                    ['id' => 'et2', 'entityId' => 'c2', 'teamId' => 't1', 'entityType' => 'Contact', 'deleted' => false],
                    ['id' => 'et3', 'entityId' => 'c3', 'teamId' => 't1', 'entityType' => 'Contact', 'deleted' => false],
                ],
                'ContactOpportunity' => [
                    ['id' => 'co1', 'contactId' => 'c1', 'opportunityId' => 'o1', 'deleted' => false],
                    ['id' => 'co2', 'contactId' => 'c2', 'opportunityId' => 'o2', 'deleted' => false],
                    ['id' => 'co3', 'contactId' => 'c3', 'opportunityId' => 'o3', 'deleted' => false],
                ],
            ],
            [
                'importId' => 'imp-partial',
                'throwOnRemoveEntity' => [
                    'Contact:c2' => new RuntimeException('Simulated hook failure on c2'),
                ],
            ],
        );

        try {
            $h['service']->revert('imp-partial');
            $this->fail('Expected RuntimeException from removeEntity on Contact:c2.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated hook failure on c2', $e->getMessage());
        }

        // Exact event order: c1 succeeded, c2 threw, finally cleaned ONLY c1's relations & DB row.
        $this->assertSame(
            [
                'select:ImportEntity',
                'select:Contact',
                'removeEntity:Contact:c1',
                'removeEntityThrow:Contact:c2',
                'delete:EntityTeam',
                'delete:ContactOpportunity',
                'delete:Contact',
                'delete:ImportEntity',
            ],
            $h['events'],
        );

        // c1 was fully removed; c2 and c3 retained 100% of their rows AND MANY_MANY relations!
        $this->assertSame(['c2', 'c3'], array_column($h['tables']['Contact'], 'id'));
        $this->assertSame(['et2', 'et3'], array_column($h['tables']['EntityTeam'], 'id'));
        $this->assertSame(['co2', 'co3'], array_column($h['tables']['ContactOpportunity'], 'id'));

        // Also verify failure on the very first entity triggers 0 DELETE queries.
        $hFirstFail = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => [
                    ['id' => 'ie-1', 'importId' => 'imp-first-fail', 'entityType' => 'Contact', 'entityId' => 'c1', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                    ['id' => 'ie-2', 'importId' => 'imp-first-fail', 'entityType' => 'Contact', 'entityId' => 'c2', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                ],
                'Contact' => [
                    ['id' => 'c1', 'name' => 'C1', 'deleted' => false],
                    ['id' => 'c2', 'name' => 'C2', 'deleted' => false],
                ],
                'EntityTeam' => [
                    ['id' => 'et1', 'entityId' => 'c1', 'teamId' => 't1', 'entityType' => 'Contact', 'deleted' => false],
                    ['id' => 'et2', 'entityId' => 'c2', 'teamId' => 't1', 'entityType' => 'Contact', 'deleted' => false],
                ],
            ],
            [
                'importId' => 'imp-first-fail',
                'throwOnRemoveEntity' => [
                    'Contact:c1' => new RuntimeException('Simulated hook failure on c1'),
                ],
            ],
        );

        try {
            $hFirstFail['service']->revert('imp-first-fail');
            $this->fail('Expected RuntimeException from removeEntity on Contact:c1.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated hook failure on c1', $e->getMessage());
        }

        $deletesOnFirstFail = array_values(array_filter(
            $hFirstFail['queries'],
            static fn (array $q): bool => $q['type'] === 'delete',
        ));
        $this->assertCount(0, $deletesOnFirstFail);
        $this->assertSame(['et1', 'et2'], array_column($hFirstFail['tables']['EntityTeam'], 'id'));
    }

    public function testSkipsNonRdbRepositoryWithoutThrowing(): void
    {
        $h = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => [
                    ['id' => 'ie-1', 'importId' => 'imp-nonrdb', 'entityType' => 'NonRdbEntity', 'entityId' => 'nr-1', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                    ['id' => 'ie-2', 'importId' => 'imp-nonrdb', 'entityType' => 'Contact', 'entityId' => 'c1', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                ],
                'Contact' => [
                    ['id' => 'c1', 'name' => 'C1', 'deleted' => false],
                ],
            ],
            [
                'importId' => 'imp-nonrdb',
                'nonRdbEntityTypes' => ['NonRdbEntity'],
            ],
        );

        $h['service']->revert('imp-nonrdb');

        $removedPairs = array_map(
            static fn (array $r): string => "{$r['entityType']}:{$r['id']}",
            $h['removedEntities'],
        );
        $this->assertSame(['Contact:c1', 'Import:imp-nonrdb'], $removedPairs);
        $this->assertSame([], $h['tables']['Contact']);
    }

    public function testRevertAndRemoveDuplicatesResolveCaseAndPadSpaceMismatchedIdsViaDbNativeGetById(): void
    {
        // Case A: revert() under MariaDB CI/PAD-SPACE where import_entity.entity_id differs in case/padding
        // (and includes both 'acc3' and 'ACC3' pointing to the same canonical 'acc3').
        $hRevert = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => [
                    ['id' => 'ie-1', 'importId' => 'imp-ci', 'entityType' => 'Account', 'entityId' => 'ACC1', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                    ['id' => 'ie-2', 'importId' => 'imp-ci', 'entityType' => 'Account', 'entityId' => 'acc2  ', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                    ['id' => 'ie-3', 'importId' => 'imp-ci', 'entityType' => 'Account', 'entityId' => 'acc3', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                    ['id' => 'ie-4', 'importId' => 'imp-ci', 'entityType' => 'Account', 'entityId' => 'ACC3', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                ],
                'Account' => [
                    ['id' => 'acc1', 'name' => 'Acc 1', 'deleted' => false],
                    ['id' => 'acc2', 'name' => 'Acc 2', 'deleted' => false],
                    ['id' => 'acc3', 'name' => 'Acc 3', 'deleted' => false],
                ],
                'EntityTeam' => [
                    ['id' => 'et-1', 'entityId' => 'acc1', 'teamId' => 't1', 'entityType' => 'Account', 'role' => null, 'deleted' => false],
                    ['id' => 'et-2', 'entityId' => 'acc2', 'teamId' => 't1', 'entityType' => 'Account', 'role' => null, 'deleted' => false],
                    ['id' => 'et-3', 'entityId' => 'acc3', 'teamId' => 't1', 'entityType' => 'Account', 'role' => null, 'deleted' => false],
                ],
            ],
            [
                'importId' => 'imp-ci',
                'caseInsensitivePadSpaceTables' => ['Account'],
            ],
        );

        $hRevert['service']->revert('imp-ci');

        $removedPairs = array_map(
            static fn (array $r): string => "{$r['entityType']}:{$r['id']}",
            $hRevert['removedEntities'],
        );
        // Each canonical Account entity must be removed exactly ONCE, followed by Import.
        $this->assertSame(['Account:acc1', 'Account:acc2', 'Account:acc3', 'Import:imp-ci'], $removedPairs);
        $this->assertSame([], $hRevert['tables']['Account']);
        $this->assertSame([], $hRevert['tables']['EntityTeam']);
        $this->assertSame([], $hRevert['tables'][ImportEntityEntity::ENTITY_TYPE]);

        $accountDeletes = array_values(array_filter(
            $hRevert['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'Account',
        ));
        $entityTeamDeletes = array_values(array_filter(
            $hRevert['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === 'EntityTeam',
        ));
        $importEntityDeletes = array_values(array_filter(
            $hRevert['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === ImportEntityEntity::ENTITY_TYPE,
        ));

        $this->assertCount(1, $accountDeletes);
        $this->assertSame(['acc1', 'acc2', 'acc3'], $accountDeletes[0]['where'][Attribute::ID]);
        $this->assertCount(1, $entityTeamDeletes);
        $this->assertSame(['acc1', 'acc2', 'acc3'], $entityTeamDeletes[0]['where']['entityId']);
        $this->assertCount(1, $importEntityDeletes);
        $deletedImportEntityIds = $importEntityDeletes[0]['where']['entityId'];
        $this->assertIsArray($deletedImportEntityIds);
        $this->assertContains('acc1', $deletedImportEntityIds);
        $this->assertContains('ACC1', $deletedImportEntityIds);
        $this->assertContains('acc2', $deletedImportEntityIds);
        $this->assertContains('acc2  ', $deletedImportEntityIds);
        $this->assertContains('acc3', $deletedImportEntityIds);
        $this->assertContains('ACC3', $deletedImportEntityIds);

        // Case B: removeDuplicates() under MariaDB CI/PAD-SPACE.
        $hDup = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => [
                    ['id' => 'ie-dup-1', 'importId' => 'imp-dup-ci', 'entityType' => 'Account', 'entityId' => 'ACC1', 'isImported' => false, 'isDuplicate' => true, 'deleted' => false],
                ],
                'Account' => [
                    ['id' => 'acc1', 'name' => 'Acc 1', 'deleted' => false],
                ],
                'EntityTeam' => [
                    ['id' => 'et-dup-1', 'entityId' => 'acc1', 'teamId' => 't1', 'entityType' => 'Account', 'role' => null, 'deleted' => false],
                ],
            ],
            [
                'importId' => 'imp-dup-ci',
                'caseInsensitivePadSpaceTables' => ['Account'],
            ],
        );

        $hDup['service']->removeDuplicates('imp-dup-ci');

        $dupRemovedPairs = array_map(
            static fn (array $r): string => "{$r['entityType']}:{$r['id']}",
            $hDup['removedEntities'],
        );
        $this->assertSame(['Account:acc1'], $dupRemovedPairs);
        $this->assertSame([], $hDup['tables']['Account']);
        $this->assertSame([], $hDup['tables']['EntityTeam']);
        $this->assertSame([], $hDup['tables'][ImportEntityEntity::ENTITY_TYPE]);
    }

    public function testRevertPreservesPostgresqlCaseSensitiveSafetyWithoutCrossContamination(): void
    {
        $h = $this->createHarness(
            [
                ImportEntityEntity::ENTITY_TYPE => [
                    ['id' => 'ie-1', 'importId' => 'imp-pg-cs', 'entityType' => 'Account', 'entityId' => 'acc1', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                    ['id' => 'ie-2', 'importId' => 'imp-pg-cs', 'entityType' => 'Account', 'entityId' => 'ACC1', 'isImported' => true, 'isDuplicate' => false, 'deleted' => false],
                ],
                'Account' => [
                    ['id' => 'acc1', 'name' => 'Acc 1', 'deleted' => false],
                ],
            ],
            [
                'importId' => 'imp-pg-cs',
            ],
        );

        $h['service']->revert('imp-pg-cs');

        $removedPairs = array_map(
            static fn (array $r): string => "{$r['entityType']}:{$r['id']}",
            $h['removedEntities'],
        );
        $this->assertSame(['Account:acc1', 'Import:imp-pg-cs'], $removedPairs);
        $this->assertSame([], $h['tables']['Account']);

        $importEntityDeletes = array_values(array_filter(
            $h['queries'],
            static fn (array $q): bool => $q['type'] === 'delete' && $q['from'] === ImportEntityEntity::ENTITY_TYPE,
        ));
        $this->assertCount(1, $importEntityDeletes);
        $this->assertSame(['acc1'], $importEntityDeletes[0]['where']['entityId']);
        // Under PG CS, 'ACC1' did not match 'acc1', so its import_entity row was not cross-contaminated.
        $this->assertSame(['ie-2'], array_column($h['tables'][ImportEntityEntity::ENTITY_TYPE], 'id'));
    }
}
