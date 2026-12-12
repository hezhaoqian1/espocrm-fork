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

namespace tests\unit\Espo\Tools\Email;

use Espo\Core\Acl;
use Espo\Core\ApplicationState;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\HookManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityFactory as CoreEntityFactory;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Text\MetadataProvider as TextMetadataProvider;
use Espo\Core\Templates\Entities\Company;
use Espo\Core\Templates\Entities\Person;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\EmailAddress;
use Espo\Entities\InboundEmail;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Tools\Email\AddressService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class AddressServiceTest extends TestCase
{
    private OrmMetadata $ormMetadata;

    protected function setUp(): void
    {
        $rawDefsMap = [
            EmailAddress::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'lower' => ['type' => AttributeType::VARCHAR],
                    'invalid' => ['type' => AttributeType::BOOL, 'default' => false],
                    'optOut' => ['type' => AttributeType::BOOL, 'default' => false],
                    'primary' => ['type' => AttributeType::BOOL, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'entityId' => ['type' => AttributeType::FOREIGN_ID],
                    'emailAddressId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::VARCHAR],
                    'primary' => ['type' => AttributeType::BOOL, 'default' => false],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
        ];

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($rawDefsMap);
        $this->ormMetadata = new OrmMetadata($metadataDataProvider);
    }

    private function createMysqlComposer(): MysqlQueryComposer
    {
        return new MysqlQueryComposer(
            $this->createMockPdo(),
            $this->createTestEntityFactory(),
            $this->ormMetadata,
        );
    }

    private function createPostgresqlComposer(): PostgresqlQueryComposer
    {
        return new PostgresqlQueryComposer(
            $this->createMockPdo(),
            $this->createTestEntityFactory(),
            $this->ormMetadata,
        );
    }

    private function createMockPdo(): PDO
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'"
        );

        return $pdo;
    }

    private function createTestEntityFactory(): EntityFactory
    {
        $ormMetadata = $this->ormMetadata;

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static function (string $entityType) use ($ormMetadata): Entity {
                $defs = $ormMetadata->get($entityType) ?? ['attributes' => [], 'relations' => []];

                return new BaseEntity($entityType, $defs);
            }
        );

        return $entityFactory;
    }

    /**
     * @param callable(Select): list<array<string, mixed>> $rowResolver
     * @param list<Select> $executedQueries
     */
    private function createEmailAddressRepository(
        callable $rowResolver,
        array &$executedQueries,
    ): EmailAddressRepository {
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use ($rowResolver, &$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                $rows = $rowResolver($query);
                $index = 0;

                $sth = $this->createMock(PDOStatement::class);
                $sth->method('fetch')->willReturnCallback(
                    static function () use ($rows, &$index): array|false {
                        if (!array_key_exists($index, $rows)) {
                            return false;
                        }

                        return $rows[$index++];
                    }
                );

                return $sth;
            }
        );

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($this->createMock(TransactionManager::class));
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        return new EmailAddressRepository(
            EmailAddress::ENTITY_TYPE,
            $entityManager,
            $this->createMock(CoreEntityFactory::class),
            $this->createMock(Metadata::class),
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            null,
        );
    }

    private function createAddressBookEntity(
        string $entityType,
        ?string $id,
        ?string $name,
        ?string $emailAddress,
        bool $emailAddressIsOptedOut = false,
    ): BaseEntity {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'emailAddress' => ['type' => AttributeType::VARCHAR],
                'emailAddressIsOptedOut' => ['type' => AttributeType::BOOL, 'default' => false],
            ],
            'relations' => [],
        ];

        $entity = new BaseEntity($entityType, $defs);

        if ($id !== null) {
            $entity->set('id', $id);
        }

        $entity->set('name', $name);
        $entity->set('emailAddress', $emailAddress);
        $entity->set('emailAddressIsOptedOut', $emailAddressIsOptedOut);

        return $entity;
    }

    private function createInboundEmailEntity(string $id, string $name, ?string $emailAddress): InboundEmail
    {
        $entity = $this->createMock(InboundEmail::class);
        $entity->method('getId')->willReturn($id);
        $entity->method('getName')->willReturn($name);
        $entity->method('getEmailAddress')->willReturn($emailAddress);

        return $entity;
    }

    /**
     * @param array<string, list<Entity>> $entitiesByType
     * @param list<InboundEmail> $inboundEmails
     * @param array<string, mixed> $scopesMetadata
     * @param array<string, string> $nameFieldTypes
     * @param list<string> $lookupEntityTypeList
     * @param array<string, bool> $scopeAcl
     * @param array<string, bool> $fieldAcl
     * @param array<string, mixed> $state
     */
    private function buildAddressService(
        EmailAddressRepository $emailAddressRepository,
        array $entitiesByType = [],
        array $inboundEmails = [],
        bool $isPortal = false,
        array $lookupEntityTypeList = [Account::ENTITY_TYPE, Contact::ENTITY_TYPE, Lead::ENTITY_TYPE, User::ENTITY_TYPE],
        array $scopesMetadata = [],
        array $nameFieldTypes = [],
        array $scopeAcl = [],
        array $fieldAcl = [],
        array &$state = [],
    ): AddressService {
        $state['clonedQueriesByType'] = [];
        $state['inboundEmailQueries'] = 0;
        $state['textFiltersByType'] = [];

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static function (string $key) use ($lookupEntityTypeList): mixed {
                return match ($key) {
                    'emailAddressLookupEntityTypeList' => $lookupEntityTypeList,
                    'fullTextSearchMinLength' => 4,
                    default => null,
                };
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => $scopeAcl[$scope] ?? true
        );
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => $fieldAcl[$scope . '.' . $field] ?? true
        );
        $acl->method('getPermissionLevel')->willReturn(\Espo\Core\Acl\Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (string|array $key) use ($scopesMetadata, $nameFieldTypes): mixed {
                if ($key === ['scopes']) {
                    return $scopesMetadata;
                }

                if (
                    is_array($key) &&
                    count($key) === 5 &&
                    $key[0] === 'entityDefs' &&
                    $key[2] === 'fields' &&
                    $key[3] === Field::NAME &&
                    $key[4] === 'type'
                ) {
                    return $nameFieldTypes[$key[1]] ?? FieldType::VARCHAR;
                }

                return null;
            }
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturnCallback(
            function () use (&$state): CoreSelectBuilder {
                $entityType = '';

                $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
                $coreSelectBuilder->method('from')->willReturnCallback(
                    static function (string $type) use (&$entityType, $coreSelectBuilder): CoreSelectBuilder {
                        $entityType = $type;

                        return $coreSelectBuilder;
                    }
                );
                $coreSelectBuilder->method('withAccessControlFilter')->willReturnSelf();
                $coreSelectBuilder->method('withTextFilter')->willReturnCallback(
                    static function (string $textFilter) use (&$entityType, &$state, $coreSelectBuilder): CoreSelectBuilder {
                        $state['textFiltersByType'][$entityType][] = $textFilter;

                        return $coreSelectBuilder;
                    }
                );
                $coreSelectBuilder->method('buildQueryBuilder')->willReturnCallback(
                    static function () use (&$entityType): OrmSelectBuilder {
                        return OrmSelectBuilder::create()->from($entityType);
                    }
                );

                return $coreSelectBuilder;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepository')->willReturnCallback(
            static function (string $entityType) use ($emailAddressRepository): EmailAddressRepository {
                if ($entityType === EmailAddress::ENTITY_TYPE) {
                    return $emailAddressRepository;
                }

                throw new \RuntimeException("Unexpected repository lookup: $entityType");
            }
        );

        $entityManager->method('getRDBRepository')->willReturnCallback(
            function (string $entityType) use ($entitiesByType, $inboundEmails, &$state): RDBRepository {
                $repo = $this->createMock(RDBRepository::class);

                if ($entityType === InboundEmail::ENTITY_TYPE) {
                    $selectBuilder = $this->createMock(RDBSelectBuilder::class);
                    $selectBuilder->method('where')->willReturnSelf();
                    $selectBuilder->method('order')->willReturnSelf();
                    $selectBuilder->method('limit')->willReturnSelf();
                    $selectBuilder->method('find')->willReturnCallback(
                        static function () use ($inboundEmails, &$state): EntityCollection {
                            $state['inboundEmailQueries']++;

                            return new EntityCollection($inboundEmails, InboundEmail::ENTITY_TYPE);
                        }
                    );

                    $repo->method('select')->willReturn($selectBuilder);

                    return $repo;
                }

                $repo->method('clone')->willReturnCallback(
                    function (Select $query) use ($entityType, $entitiesByType, &$state): RDBSelectBuilder {
                        $state['clonedQueriesByType'][$entityType][] = $query;

                        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
                        $selectBuilder->method('find')->willReturn(
                            new EntityCollection($entitiesByType[$entityType] ?? [], $entityType)
                        );

                        return $selectBuilder;
                    }
                );

                return $repo;
            }
        );

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn($isPortal);

        $textMetadataProvider = $this->createMock(TextMetadataProvider::class);
        $textMetadataProvider->method('hasFullTextSearch')->willReturn(false);

        return new AddressService(
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
            $entityManager,
            $user,
            $textMetadataProvider,
        );
    }

    public function testRepositoryBatchQuerySqlForMysqlAndPostgresqlAndNumericStringIds(): void
    {
        $executedQueries = [];

        $repository = $this->createEmailAddressRepository(
            static function (Select $query): array {
                return [
                    [
                        'entityId' => '0123',
                        'name' => 'LeadingZero@example.com',
                        'lower' => 'leadingzero@example.com',
                        'primary' => 1,
                        'optOut' => 0,
                        'invalid' => 0,
                    ],
                    [
                        'entityId' => '0123',
                        'name' => 'secondary-zero@example.com',
                        'lower' => 'secondary-zero@example.com',
                        'primary' => '0',
                        'optOut' => '1',
                        'invalid' => '0',
                    ],
                    [
                        'entityId' => '123',
                        'name' => 'Numeric@example.com',
                        'lower' => 'numeric@example.com',
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => 'true',
                    ],
                    [
                        'entityId' => '0',
                        'name' => 'ZeroId@example.com',
                        'lower' => 'zeroid@example.com',
                        'primary' => '1',
                        'optOut' => null,
                        'invalid' => false,
                    ],
                    [
                        'entityId' => 'pg-str',
                        'name' => 'PgStringBool@example.com',
                        'lower' => 'pgstringbool@example.com',
                        'primary' => 't',
                        'optOut' => 'T',
                        'invalid' => 'f',
                    ],
                    [
                        'entityId' => 'pg-str',
                        'name' => 'PgStringBool2@example.com',
                        'lower' => 'pgstringbool2@example.com',
                        'primary' => 'false',
                        'optOut' => 'TRUE',
                        'invalid' => 't',
                    ],
                ];
            },
            $executedQueries,
        );

        $result = $repository->getEmailAddressDataByEntityIdList(
            Contact::ENTITY_TYPE,
            ['', '0123', '123', '123', '0', '0123', 'pg-str', ''],
        );

        $this->assertCount(1, $executedQueries);

        $raw = $executedQueries[0]->getRaw();
        /** @var array<string, mixed> $whereClause */
        $whereClause = $raw['whereClause'] ?? [];
        $boundIds = $whereClause['ee.entityId'] ?? null;

        // Strict === comparison verifies list<string> bindings (no int coercion for '123'/'0').
        $this->assertSame(['0123', '123', '0', 'pg-str'], $boundIds);

        // Verify distinct grouping for '0123', '123', '0', 'pg-str' and bool normalization (MariaDB + PG 't'/'f').
        $this->assertCount(2, $result['0123']);
        $this->assertSame('LeadingZero@example.com', $result['0123'][0]->emailAddress);
        $this->assertSame('leadingzero@example.com', $result['0123'][0]->lower);
        $this->assertTrue($result['0123'][0]->primary);
        $this->assertFalse($result['0123'][0]->optOut);
        $this->assertFalse($result['0123'][0]->invalid);

        $this->assertSame('secondary-zero@example.com', $result['0123'][1]->emailAddress);
        $this->assertFalse($result['0123'][1]->primary);
        $this->assertTrue($result['0123'][1]->optOut);
        $this->assertFalse($result['0123'][1]->invalid);

        $this->assertCount(1, $result['123']);
        $this->assertSame('Numeric@example.com', $result['123'][0]->emailAddress);
        $this->assertTrue($result['123'][0]->primary);
        $this->assertFalse($result['123'][0]->optOut);
        $this->assertTrue($result['123'][0]->invalid);

        $this->assertCount(1, $result['0']);
        $this->assertSame('ZeroId@example.com', $result['0'][0]->emailAddress);
        $this->assertTrue($result['0'][0]->primary);
        $this->assertNull($result['0'][0]->optOut);
        $this->assertFalse($result['0'][0]->invalid);

        $this->assertCount(2, $result['pg-str']);
        $this->assertTrue($result['pg-str'][0]->primary);
        $this->assertTrue($result['pg-str'][0]->optOut);
        $this->assertFalse($result['pg-str'][0]->invalid);
        $this->assertFalse($result['pg-str'][1]->primary);
        $this->assertTrue($result['pg-str'][1]->optOut);
        $this->assertTrue($result['pg-str'][1]->invalid);

        // Verify real MySQL and PostgreSQL SQL composition (explicit aliases, ON join, and both soft-delete filters).
        $mysqlSql = $this->createMysqlComposer()->compose($executedQueries[0]);
        $pgsqlSql = $this->createPostgresqlComposer()->compose($executedQueries[0]);

        $this->assertStringContainsString('FROM `email_address`', $mysqlSql);
        $this->assertStringContainsString('JOIN `entity_email_address` AS `ee` ON ee.email_address_id = emailAddress.id', $mysqlSql);
        $this->assertStringContainsString("ee.entity_id IN ('0123','123','0','pg-str')", $mysqlSql);
        $this->assertStringContainsString("ee.entity_type = 'Contact'", $mysqlSql);
        $this->assertStringContainsString('ee.deleted = 0', $mysqlSql);
        $this->assertStringContainsString('emailAddress.deleted = 0', $mysqlSql);
        $this->assertStringContainsString('emailAddress.opt_out AS `optOut`', $mysqlSql);
        $this->assertStringContainsString('ee.primary AS `primary`', $mysqlSql);
        $this->assertStringContainsString('ee.entity_id AS `entityId`', $mysqlSql);
        $this->assertStringContainsString('ORDER BY ee.primary DESC', $mysqlSql);

        $this->assertStringContainsString('FROM "email_address"', $pgsqlSql);
        $this->assertStringContainsString('JOIN "entity_email_address" AS "ee" ON "ee"."email_address_id" = "emailAddress"."id"', $pgsqlSql);
        $this->assertStringContainsString('"ee"."entity_id" IN (\'0123\',\'123\',\'0\',\'pg-str\')', $pgsqlSql);
        $this->assertStringContainsString('"ee"."entity_type" = \'Contact\'', $pgsqlSql);
        $this->assertStringContainsString('"ee"."deleted" = false', $pgsqlSql);
        $this->assertStringContainsString('"emailAddress"."deleted" = false', $pgsqlSql);
        $this->assertStringContainsString('"emailAddress"."opt_out" AS "optOut"', $pgsqlSql);
        $this->assertStringContainsString('"ee"."primary" AS "primary"', $pgsqlSql);
        $this->assertStringContainsString('"ee"."entity_id" AS "entityId"', $pgsqlSql);
        $this->assertStringContainsString('ORDER BY "ee"."primary" DESC', $pgsqlSql);
    }

    public function testRepositoryBatchQueryEmptyInputSkipsDatabase(): void
    {
        $executedQueries = [];

        $repository = $this->createEmailAddressRepository(
            static fn (): array => [],
            $executedQueries,
        );

        $this->assertSame([], $repository->getEmailAddressDataByEntityIdList(Contact::ENTITY_TYPE, []));
        $this->assertSame([], $repository->getEmailAddressDataByEntityIdList(Contact::ENTITY_TYPE, ['', '']));
        $this->assertSame([], $repository->getEmailAddressDataByEntityIdList('', ['id-1']));
        $this->assertCount(0, $executedQueries);
    }

    public function testRepositoryBatchQueryChunksOver500EntityIds(): void
    {
        $executedQueries = [];
        $chunkSizes = [];

        $repository = $this->createEmailAddressRepository(
            static function (Select $query) use (&$chunkSizes): array {
                $raw = $query->getRaw();
                /** @var array<string, mixed> $where */
                $where = $raw['whereClause'] ?? [];
                /** @var list<string> $ids */
                $ids = $where['ee.entityId'] ?? [];
                $chunkSizes[] = count($ids);

                $firstId = $ids[0];
                $lastId = $ids[count($ids) - 1];

                return [
                    [
                        'entityId' => $firstId,
                        'name' => "$firstId@example.com",
                        'lower' => "$firstId@example.com",
                        'primary' => 1,
                        'optOut' => 0,
                        'invalid' => 0,
                    ],
                    [
                        'entityId' => $lastId,
                        'name' => "$lastId@example.com",
                        'lower' => "$lastId@example.com",
                        'primary' => 1,
                        'optOut' => 0,
                        'invalid' => 0,
                    ],
                ];
            },
            $executedQueries,
        );

        $ids = [];
        for ($i = 1; $i <= 505; $i++) {
            $ids[] = 'ent-' . $i;
        }
        // Add duplicates to ensure deduplication occurs prior to chunking.
        $ids[] = 'ent-1';
        $ids[] = 'ent-505';

        $result = $repository->getEmailAddressDataByEntityIdList(Account::ENTITY_TYPE, $ids);

        $this->assertSame([500, 5], $chunkSizes);
        $this->assertCount(2, $executedQueries);
        $this->assertSame('ent-1@example.com', $result['ent-1'][0]->emailAddress);
        $this->assertSame('ent-500@example.com', $result['ent-500'][0]->emailAddress);
        $this->assertSame('ent-501@example.com', $result['ent-501'][0]->emailAddress);
        $this->assertSame('ent-505@example.com', $result['ent-505'][0]->emailAddress);
    }

    public function testSearchInAddressBookBatchesPerEntityTypeAndSkipsEmptyEmailEntities(): void
    {
        $batchCalls = [];

        $emailAddressRepository = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepository->expects($this->once())
            ->method('getEmailAddressData')
            ->willReturnCallback(static function (Entity $entity): array {
                if ($entity->getEntityType() === Contact::ENTITY_TYPE && $entity->getId() === 'con-1') {
                    return [
                        (object) [
                            'emailAddress' => 'jane@example.com',
                            'lower' => 'jane@example.com',
                            'primary' => true,
                            'optOut' => false,
                            'invalid' => false,
                        ],
                        (object) [
                            'emailAddress' => 'jane.alt@example.com',
                            'lower' => 'jane.alt@example.com',
                            'primary' => false,
                            'optOut' => false,
                            'invalid' => false,
                        ],
                    ];
                }

                return [];
            });
        $emailAddressRepository->expects($this->once())
            ->method('getEmailAddressDataByEntityIdList')
            ->willReturnCallback(
                static function (string $entityType, array $entityIdList) use (&$batchCalls): array {
                    $batchCalls[] = [$entityType, $entityIdList];

                    if ($entityType === Account::ENTITY_TYPE) {
                        return [
                            'acc-1' => [
                                (object) [
                                    'emailAddress' => 'acme@example.com',
                                    'lower' => 'acme@example.com',
                                    'primary' => true,
                                    'optOut' => false,
                                    'invalid' => false,
                                ],
                                (object) [
                                    'emailAddress' => 'billing@acme.example.com',
                                    'lower' => 'billing@acme.example.com',
                                    'primary' => false,
                                    'optOut' => false,
                                    'invalid' => false,
                                ],
                            ],
                            'acc-2' => [
                                (object) [
                                    'emailAddress' => 'beta@example.com',
                                    'lower' => 'beta@example.com',
                                    'primary' => true,
                                    'optOut' => false,
                                    'invalid' => false,
                                ],
                            ],
                        ];
                    }

                    return [];
                }
            );

        $state = [];
        $service = $this->buildAddressService(
            emailAddressRepository: $emailAddressRepository,
            entitiesByType: [
                Account::ENTITY_TYPE => [
                    $this->createAddressBookEntity(Account::ENTITY_TYPE, 'acc-1', 'Acme', 'acme@example.com'),
                    $this->createAddressBookEntity(Account::ENTITY_TYPE, 'acc-empty', 'No Email Inc', ''),
                    $this->createAddressBookEntity(Account::ENTITY_TYPE, 'acc-null', 'Null Email Inc', null),
                    $this->createAddressBookEntity(Account::ENTITY_TYPE, 'acc-2', 'Beta', 'beta@example.com'),
                ],
                Contact::ENTITY_TYPE => [
                    $this->createAddressBookEntity(Contact::ENTITY_TYPE, 'con-1', 'Jane Doe', 'jane@example.com'),
                ],
                // Lead has only empty-email entities -> MUST NOT trigger batch query!
                Lead::ENTITY_TYPE => [
                    $this->createAddressBookEntity(Lead::ENTITY_TYPE, 'lead-empty', 'Empty Lead', null),
                ],
                // User collection is empty -> MUST NOT trigger batch query!
                User::ENTITY_TYPE => [],
            ],
            nameFieldTypes: [
                Contact::ENTITY_TYPE => FieldType::PERSON_NAME,
            ],
            state: $state,
        );

        $result = $service->searchInAddressBook('example', 20);

        $this->assertSame([
            [Account::ENTITY_TYPE, ['acc-1', 'acc-2']],
        ], $batchCalls);

        $this->assertSame([
            [
                'emailAddress' => 'acme@example.com',
                'entityName' => 'Acme',
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => 'acc-1',
            ],
            [
                'emailAddress' => 'billing@acme.example.com',
                'entityName' => 'Acme',
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => 'acc-1',
            ],
            [
                'emailAddress' => 'beta@example.com',
                'entityName' => 'Beta',
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => 'acc-2',
            ],
            [
                'emailAddress' => 'jane@example.com',
                'entityName' => 'Jane Doe',
                'entityType' => Contact::ENTITY_TYPE,
                'entityId' => 'con-1',
            ],
            [
                'emailAddress' => 'jane.alt@example.com',
                'entityName' => 'Jane Doe',
                'entityType' => Contact::ENTITY_TYPE,
                'entityId' => 'con-1',
            ],
        ], $result);

        // Verify personName selects firstName & lastName and User adds active/type filters.
        /** @var Select $contactQuery */
        $contactQuery = $state['clonedQueriesByType'][Contact::ENTITY_TYPE][0];
        $this->assertContains('firstName', $contactQuery->getRaw()['select']);
        $this->assertContains('lastName', $contactQuery->getRaw()['select']);

        /** @var Select $userQuery */
        $userQuery = $state['clonedQueriesByType'][User::ENTITY_TYPE][0];
        $this->assertTrue($userQuery->getRaw()['whereClause']['isActive']);
    }

    public function testFilteringSemanticsErasedAndOnlyActualTrueAndFalse(): void
    {
        $dataMap = [
            'c-erased-primary' => [
                (object) [
                    'emailAddress' => 'ERASED:primary-hash',
                    'lower' => 'erased:primary-hash',
                    'primary' => true,
                    'optOut' => false,
                    'invalid' => false,
                ],
                (object) [
                    'emailAddress' => 'ERASED:secondary-hash',
                    'lower' => 'erased:secondary-hash',
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => false,
                ],
                (object) [
                    'emailAddress' => 'valid-secondary@example.com',
                    'lower' => 'valid-secondary@example.com',
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ],
            'c-opted-out-primary' => [
                (object) [
                    'emailAddress' => 'optedout-primary@example.com',
                    'lower' => 'optedout-primary@example.com',
                    'primary' => true,
                    'optOut' => true,
                    'invalid' => false,
                ],
                (object) [
                    'emailAddress' => 'optedout-secondary@example.com',
                    'lower' => 'optedout-secondary@example.com',
                    'primary' => false,
                    'optOut' => true,
                    'invalid' => false,
                ],
                (object) [
                    'emailAddress' => 'invalid-secondary@example.com',
                    'lower' => 'invalid-secondary@example.com',
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => true,
                ],
                (object) [
                    'emailAddress' => 'clean-secondary@example.com',
                    'lower' => 'clean-secondary@example.com',
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ],
            'c-invalid-primary' => [
                (object) [
                    'emailAddress' => 'invalid-primary@example.com',
                    'lower' => 'invalid-primary@example.com',
                    'primary' => true,
                    'optOut' => false,
                    'invalid' => true,
                ],
                (object) [
                    'emailAddress' => 'fallback-secondary@example.com',
                    'lower' => 'fallback-secondary@example.com',
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ],
        ];

        $entities = [
            $this->createAddressBookEntity(Contact::ENTITY_TYPE, 'c-erased-primary', 'Erased Primary', 'ERASED:primary-hash'),
            $this->createAddressBookEntity(Contact::ENTITY_TYPE, 'c-opted-out-primary', 'Opted Out', 'optedout-primary@example.com', true),
            $this->createAddressBookEntity(Contact::ENTITY_TYPE, 'c-invalid-primary', 'Invalid Primary', 'invalid-primary@example.com'),
        ];

        $repoActual = $this->createMock(EmailAddressRepository::class);
        $repoActual->expects($this->never())->method('getEmailAddressData');
        $repoActual->expects($this->once())
            ->method('getEmailAddressDataByEntityIdList')
            ->with(Contact::ENTITY_TYPE, ['c-erased-primary', 'c-opted-out-primary', 'c-invalid-primary'])
            ->willReturn($dataMap);

        $serviceActual = $this->buildAddressService(
            emailAddressRepository: $repoActual,
            entitiesByType: [Contact::ENTITY_TYPE => $entities],
            lookupEntityTypeList: [Contact::ENTITY_TYPE],
        );

        $onlyActualResults = $serviceActual->searchInAddressBook('example', 20, true);
        $this->assertSame(
            [
                'valid-secondary@example.com',
                'clean-secondary@example.com',
                'fallback-secondary@example.com',
            ],
            array_column($onlyActualResults, 'emailAddress')
        );

        $repoAll = $this->createMock(EmailAddressRepository::class);
        $repoAll->expects($this->never())->method('getEmailAddressData');
        $repoAll->expects($this->once())
            ->method('getEmailAddressDataByEntityIdList')
            ->willReturn($dataMap);

        $serviceAll = $this->buildAddressService(
            emailAddressRepository: $repoAll,
            entitiesByType: [Contact::ENTITY_TYPE => $entities],
            lookupEntityTypeList: [Contact::ENTITY_TYPE],
        );

        $allResults = $serviceAll->searchInAddressBook('example', 20, false);
        $this->assertSame(
            [
                'valid-secondary@example.com',
                'optedout-primary@example.com',
                'optedout-secondary@example.com',
                'invalid-secondary@example.com',
                'clean-secondary@example.com',
                'invalid-primary@example.com',
                'fallback-secondary@example.com',
            ],
            array_column($allResults, 'emailAddress')
        );
    }

    public function testSearchInAddressBookDeduplicationAtPrefixSortAndInboundEmail(): void
    {
        $emailAddressRepository = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepository->method('getEmailAddressData')
            ->willReturnCallback(static function (Entity $entity): array {
                if ($entity->getEntityType() === Account::ENTITY_TYPE) {
                    return [
                        (object) ['emailAddress' => 'shared@corp.test', 'lower' => 'shared@corp.test', 'primary' => true, 'optOut' => false, 'invalid' => false],
                        (object) ['emailAddress' => 'team.alice@corp.test', 'lower' => 'team.alice@corp.test', 'primary' => false, 'optOut' => false, 'invalid' => false],
                    ];
                }

                if ($entity->getEntityType() === Contact::ENTITY_TYPE) {
                    return [
                        (object) ['emailAddress' => 'shared@corp.test', 'lower' => 'shared@corp.test', 'primary' => true, 'optOut' => false, 'invalid' => false],
                        (object) ['emailAddress' => 'alice@corp.test', 'lower' => 'alice@corp.test', 'primary' => false, 'optOut' => false, 'invalid' => false],
                    ];
                }

                return [];
            });

        $stateNonPortal = [];
        $serviceNonPortal = $this->buildAddressService(
            emailAddressRepository: $emailAddressRepository,
            entitiesByType: [
                Account::ENTITY_TYPE => [
                    $this->createAddressBookEntity(Account::ENTITY_TYPE, 'a-1', 'Corp Account', 'shared@corp.test'),
                ],
                Contact::ENTITY_TYPE => [
                    $this->createAddressBookEntity(Contact::ENTITY_TYPE, 'c-1', 'Alice Contact', 'shared@corp.test'),
                ],
            ],
            inboundEmails: [
                $this->createInboundEmailEntity('inb-dup', 'Shared Inbox', 'shared@corp.test'),
                $this->createInboundEmailEntity('inb-1', 'Alice Inbox', 'alice@corp.test'),
                $this->createInboundEmailEntity('inb-2', 'Alice Support', 'alice@corp.test.support'),
            ],
            isPortal: false,
            lookupEntityTypeList: [Account::ENTITY_TYPE, Contact::ENTITY_TYPE],
            state: $stateNonPortal,
        );

        $results = $serviceNonPortal->searchInAddressBook('alice@corp.test', 20);

        $this->assertSame(1, $stateNonPortal['inboundEmailQueries']);
        // Items starting with 'alice@corp.test' must sort first; duplicates keep FIRST occurrence (Account before Contact/InboundEmail).
        $this->assertSame([
            [
                'emailAddress' => 'alice@corp.test',
                'entityName' => 'Alice Contact',
                'entityType' => Contact::ENTITY_TYPE,
                'entityId' => 'c-1',
            ],
            [
                'emailAddress' => 'alice@corp.test.support',
                'entityName' => 'Alice Support',
                'entityType' => InboundEmail::ENTITY_TYPE,
                'entityId' => 'inb-2',
            ],
            [
                'emailAddress' => 'shared@corp.test',
                'entityName' => 'Corp Account',
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => 'a-1',
            ],
            [
                'emailAddress' => 'team.alice@corp.test',
                'entityName' => 'Corp Account',
                'entityType' => Account::ENTITY_TYPE,
                'entityId' => 'a-1',
            ],
        ], $results);

        // Portal user skips InboundEmail completely.
        $statePortal = [];
        $servicePortal = $this->buildAddressService(
            emailAddressRepository: $emailAddressRepository,
            entitiesByType: [
                Account::ENTITY_TYPE => [
                    $this->createAddressBookEntity(Account::ENTITY_TYPE, 'a-1', 'Corp Account', 'shared@corp.test'),
                ],
            ],
            inboundEmails: [
                $this->createInboundEmailEntity('inb-2', 'Alice Support', 'alice@corp.test.support'),
            ],
            isPortal: true,
            lookupEntityTypeList: [Account::ENTITY_TYPE],
            state: $statePortal,
        );

        $portalResults = $servicePortal->searchInAddressBook('corp', 20);
        $this->assertSame(0, $statePortal['inboundEmailQueries']);
        $this->assertSame(['shared@corp.test', 'team.alice@corp.test'], array_column($portalResults, 'emailAddress'));
    }

    public function testSearchInAddressBookSupportsCustomPersonAndCompanyScopesAndAclChecks(): void
    {
        $singleCalls = [];

        $emailAddressRepository = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepository->method('getEmailAddressData')
            ->willReturnCallback(static function (Entity $entity) use (&$singleCalls): array {
                $singleCalls[] = [$entity->getEntityType(), $entity->getId()];

                return [
                    (object) ['emailAddress' => 'person@custom.test', 'lower' => 'person@custom.test', 'primary' => true, 'optOut' => false, 'invalid' => false],
                ];
            });
        $emailAddressRepository->expects($this->never())->method('getEmailAddressDataByEntityIdList');

        $service = $this->buildAddressService(
            emailAddressRepository: $emailAddressRepository,
            entitiesByType: [
                'CustomPerson' => [
                    $this->createAddressBookEntity('CustomPerson', 'cp-1', 'Custom Person', 'person@custom.test'),
                ],
                'CustomCompany' => [
                    $this->createAddressBookEntity('CustomCompany', 'cc-1', 'Custom Co', 'co@custom.test'),
                ],
                'DisabledPerson' => [
                    $this->createAddressBookEntity('DisabledPerson', 'dp-1', 'Disabled', 'disabled@custom.test'),
                ],
                Account::ENTITY_TYPE => [
                    $this->createAddressBookEntity(Account::ENTITY_TYPE, 'a-denied', 'Denied', 'denied@custom.test'),
                ],
            ],
            lookupEntityTypeList: ['CustomPerson', 'CustomCompany', 'DisabledPerson', Account::ENTITY_TYPE, 'UnknownScope'],
            scopesMetadata: [
                'CustomPerson' => ['type' => Person::TEMPLATE_TYPE, 'disabled' => false],
                'CustomCompany' => ['type' => Company::TEMPLATE_TYPE, 'disabled' => false],
                'DisabledPerson' => ['type' => Person::TEMPLATE_TYPE, 'disabled' => true],
            ],
            scopeAcl: [
                Account::ENTITY_TYPE => false,
            ],
            fieldAcl: [
                'CustomCompany.emailAddress' => false,
            ],
        );

        $results = $service->searchInAddressBook('custom', 20);

        $this->assertSame([['CustomPerson', 'cp-1']], $singleCalls);
        $this->assertSame(['person@custom.test'], array_column($results, 'emailAddress'));
    }

    public function testSearchInEntityTypeBatchesAndEnforcesAclAndNotFound(): void
    {
        $emailAddressRepository = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepository->expects($this->never())->method('getEmailAddressData');
        $emailAddressRepository->expects($this->once())
            ->method('getEmailAddressDataByEntityIdList')
            ->with(Contact::ENTITY_TYPE, ['con-1', 'con-2'])
            ->willReturn([
                'con-1' => [
                    (object) ['emailAddress' => 'one@example.com', 'lower' => 'one@example.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
                    (object) ['emailAddress' => 'one-alt@example.com', 'lower' => 'one-alt@example.com', 'primary' => false, 'optOut' => false, 'invalid' => false],
                ],
                'con-2' => [
                    (object) ['emailAddress' => 'two@example.com', 'lower' => 'two@example.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
                ],
            ]);

        $service = $this->buildAddressService(
            emailAddressRepository: $emailAddressRepository,
            entitiesByType: [
                Contact::ENTITY_TYPE => [
                    $this->createAddressBookEntity(Contact::ENTITY_TYPE, 'con-1', 'One', 'one@example.com'),
                    $this->createAddressBookEntity(Contact::ENTITY_TYPE, 'con-2', 'Two', 'two@example.com'),
                ],
            ],
        );

        $result = $service->searchInEntityType(Contact::ENTITY_TYPE, 'example', 10);
        $this->assertSame(
            ['one@example.com', 'one-alt@example.com', 'two@example.com'],
            array_column($result, 'emailAddress')
        );

        // NotFound for unsupported scope.
        try {
            $service->searchInEntityType('Note', 'test', 10);
            $this->fail('Expected NotFound exception.');
        } catch (NotFound) {
            $this->addToAssertionCount(1);
        }

        // Forbidden when scope read denied.
        $serviceNoScope = $this->buildAddressService(
            emailAddressRepository: $this->createMock(EmailAddressRepository::class),
            scopeAcl: [Contact::ENTITY_TYPE => false],
        );

        try {
            $serviceNoScope->searchInEntityType(Contact::ENTITY_TYPE, 'test', 10);
            $this->fail('Expected Forbidden exception for scope.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Forbidden when emailAddress field denied.
        $serviceNoField = $this->buildAddressService(
            emailAddressRepository: $this->createMock(EmailAddressRepository::class),
            fieldAcl: [Contact::ENTITY_TYPE . '.' . Field::EMAIL_ADDRESS => false],
        );

        try {
            $serviceNoField->searchInEntityType(Contact::ENTITY_TYPE, 'test', 10);
            $this->fail('Expected Forbidden exception for field.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }
    }

    public function testEntityWithoutIdDoesNotTriggerBatchQuery(): void
    {
        $emailAddressRepository = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepository->expects($this->never())->method('getEmailAddressData');
        $emailAddressRepository->expects($this->never())->method('getEmailAddressDataByEntityIdList');

        $service = $this->buildAddressService(
            emailAddressRepository: $emailAddressRepository,
            entitiesByType: [
                Contact::ENTITY_TYPE => [
                    $this->createAddressBookEntity(Contact::ENTITY_TYPE, null, 'Unsaved Contact', 'unsaved@example.com'),
                ],
            ],
            lookupEntityTypeList: [Contact::ENTITY_TYPE],
        );

        $result = $service->searchInAddressBook('unsaved', 10);

        $this->assertSame([
            [
                'emailAddress' => 'unsaved@example.com',
                'entityName' => 'Unsaved Contact',
                'entityType' => Contact::ENTITY_TYPE,
                'entityId' => null,
            ],
        ], $result);
    }

    public function testEndToEndWithRealEmailAddressRepositoryAndNumericStringIds(): void
    {
        $executedQueries = [];

        $repository = $this->createEmailAddressRepository(
            static function (Select $query): array {
                return [
                    [
                        'entityId' => '0123',
                        'name' => 'leadzero@example.com',
                        'lower' => 'leadzero@example.com',
                        'primary' => 1,
                        'optOut' => 0,
                        'invalid' => 0,
                    ],
                    [
                        'entityId' => '0123',
                        'name' => 'leadzero-alt@example.com',
                        'lower' => 'leadzero-alt@example.com',
                        'primary' => 0,
                        'optOut' => 0,
                        'invalid' => 0,
                    ],
                    [
                        'entityId' => '123',
                        'name' => 'plainnum@example.com',
                        'lower' => 'plainnum@example.com',
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                    [
                        'entityId' => '123',
                        'name' => 'plainnum-invalid@example.com',
                        'lower' => 'plainnum-invalid@example.com',
                        'primary' => false,
                        'optOut' => false,
                        'invalid' => true,
                    ],
                ];
            },
            $executedQueries,
        );

        $service = $this->buildAddressService(
            emailAddressRepository: $repository,
            entitiesByType: [
                Contact::ENTITY_TYPE => [
                    $this->createAddressBookEntity(Contact::ENTITY_TYPE, '0123', 'Leading Zero', 'leadzero@example.com'),
                    $this->createAddressBookEntity(Contact::ENTITY_TYPE, '123', 'Plain Numeric', 'plainnum@example.com'),
                    $this->createAddressBookEntity(Contact::ENTITY_TYPE, 'skip-empty', 'No Email', null),
                ],
            ],
            lookupEntityTypeList: [Contact::ENTITY_TYPE],
        );

        $result = $service->searchInAddressBook('example', 20, true);

        // Exactly ONE SQL query executed for all Contacts.
        $this->assertCount(1, $executedQueries);
        $this->assertSame([
            [
                'emailAddress' => 'leadzero@example.com',
                'entityName' => 'Leading Zero',
                'entityType' => Contact::ENTITY_TYPE,
                'entityId' => '0123',
            ],
            [
                'emailAddress' => 'leadzero-alt@example.com',
                'entityName' => 'Leading Zero',
                'entityType' => Contact::ENTITY_TYPE,
                'entityId' => '0123',
            ],
            [
                'emailAddress' => 'plainnum@example.com',
                'entityName' => 'Plain Numeric',
                'entityType' => Contact::ENTITY_TYPE,
                'entityId' => '123',
            ],
        ], $result);
    }

    public function testDeduplicationPreservesCaseDistinctionAndHandlesNullAndEmptySafely(): void
    {
        $emailAddressRepository = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepository->expects($this->never())->method('getEmailAddressData');
        $emailAddressRepository->method('getEmailAddressDataByEntityIdList')
            ->willReturn([
                'c-1' => [
                    (object) ['emailAddress' => 'Alice@example.com', 'lower' => 'alice@example.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
                ],
                'c-2' => [
                    (object) ['emailAddress' => 'alice@example.com', 'lower' => 'alice@example.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
                ],
                'c-3' => [
                    (object) ['emailAddress' => 'alice@example.com', 'lower' => 'alice@example.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
                ],
            ]);

        $service = $this->buildAddressService(
            emailAddressRepository: $emailAddressRepository,
            entitiesByType: [
                Contact::ENTITY_TYPE => [
                    $this->createAddressBookEntity(Contact::ENTITY_TYPE, 'c-1', 'Upper Alice', 'Alice@example.com'),
                    $this->createAddressBookEntity(Contact::ENTITY_TYPE, 'c-2', 'Lower Alice 1', 'alice@example.com'),
                    $this->createAddressBookEntity(Contact::ENTITY_TYPE, 'c-3', 'Lower Alice 2', 'alice@example.com'),
                ],
            ],
            inboundEmails: [
                $this->createInboundEmailEntity('inb-null', 'Null Inbox', null),
                $this->createInboundEmailEntity('inb-empty', 'Empty Inbox', ''),
                $this->createInboundEmailEntity('inb-dup', 'Dup Inbox', 'Alice@example.com'),
            ],
            lookupEntityTypeList: [Contact::ENTITY_TYPE],
        );

        $result = $service->searchInAddressBook('alice', 20);

        // Hardening skips InboundEmail rows with null or empty emailAddress.
        $this->assertSame([
            [
                'emailAddress' => 'Alice@example.com',
                'entityName' => 'Upper Alice',
                'entityType' => Contact::ENTITY_TYPE,
                'entityId' => 'c-1',
            ],
            [
                'emailAddress' => 'alice@example.com',
                'entityName' => 'Lower Alice 1',
                'entityType' => Contact::ENTITY_TYPE,
                'entityId' => 'c-2',
            ],
        ], $result);
    }

    public function testOnlyActualSkipsOptedOutPrimaryEmailEvenWhenEmailAddressIsOptedOutNotSelected(): void
    {
        $entityDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'emailAddress' => ['type' => AttributeType::VARCHAR],
                'emailAddressIsOptedOut' => ['type' => AttributeType::BOOL],
            ],
            'relations' => [],
        ];

        // Mimic real ORM fetch with select(['id', 'emailAddress', 'name']): emailAddressIsOptedOut is NOT populated (null).
        $entity = new BaseEntity(Contact::ENTITY_TYPE, $entityDefs);
        $entity->set('id', 'c-optout-unselected');
        $entity->set('name', 'Opted Out Contact');
        $entity->set('emailAddress', 'primary-optout@example.com');
        $this->assertNull($entity->get('emailAddressIsOptedOut'));

        $dataMap = [
            'c-optout-unselected' => [
                (object) [
                    'emailAddress' => 'primary-optout@example.com',
                    'lower' => 'primary-optout@example.com',
                    'primary' => true,
                    'optOut' => true,
                    'invalid' => false,
                ],
                (object) [
                    'emailAddress' => 'secondary-active@example.com',
                    'lower' => 'secondary-active@example.com',
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ],
        ];

        $repoActual = $this->createMock(EmailAddressRepository::class);
        $repoActual->expects($this->once())
            ->method('getEmailAddressData')
            ->with($entity)
            ->willReturn($dataMap['c-optout-unselected']);
        $repoActual->expects($this->never())->method('getEmailAddressDataByEntityIdList');

        $serviceActual = $this->buildAddressService(
            emailAddressRepository: $repoActual,
            entitiesByType: [Contact::ENTITY_TYPE => [$entity]],
            lookupEntityTypeList: [Contact::ENTITY_TYPE],
        );

        $onlyActualResults = $serviceActual->searchInAddressBook('example', 20, true);
        $this->assertSame(
            ['secondary-active@example.com'],
            array_column($onlyActualResults, 'emailAddress')
        );

        $repoAll = $this->createMock(EmailAddressRepository::class);
        $repoAll->expects($this->once())
            ->method('getEmailAddressData')
            ->with($entity)
            ->willReturn($dataMap['c-optout-unselected']);
        $repoAll->expects($this->never())->method('getEmailAddressDataByEntityIdList');

        $serviceAll = $this->buildAddressService(
            emailAddressRepository: $repoAll,
            entitiesByType: [Contact::ENTITY_TYPE => [$entity]],
            lookupEntityTypeList: [Contact::ENTITY_TYPE],
        );

        $allResults = $serviceAll->searchInAddressBook('example', 20, false);
        $this->assertSame(
            ['primary-optout@example.com', 'secondary-active@example.com'],
            array_column($allResults, 'emailAddress')
        );
    }

    public function testSearchInEntityTypeAppliesZeroStringTextFilter(): void
    {
        $emailAddressRepository = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepository->expects($this->never())->method('getEmailAddressData');
        $emailAddressRepository->expects($this->never())->method('getEmailAddressDataByEntityIdList');

        $state = [];
        $service = $this->buildAddressService(
            emailAddressRepository: $emailAddressRepository,
            entitiesByType: [Contact::ENTITY_TYPE => []],
            state: $state,
        );

        $service->searchInEntityType(Contact::ENTITY_TYPE, '0', 10);
        $service->searchInEntityType(Contact::ENTITY_TYPE, 'abc', 10);
        $service->searchInEntityType(Contact::ENTITY_TYPE, '', 10);

        $this->assertSame(['0', 'abc'], $state['textFiltersByType'][Contact::ENTITY_TYPE] ?? []);
    }

    public function testOnlyActualDoesNotTriggerPartialEntityReloadForEmailAddressIsOptedOut(): void
    {
        $entityDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'emailAddress' => ['type' => AttributeType::VARCHAR],
                'emailAddressIsOptedOut' => [
                    'type' => AttributeType::BOOL,
                    'notStorable' => true,
                    'select' => 'emailAddresses.optOut',
                ],
            ],
            'relations' => [],
        ];

        $entityLoader = $this->createMock(\Espo\ORM\DataLoader\Loader::class);
        $entityLoader->expects($this->never())->method('load');

        $entity1 = new BaseEntity(Contact::ENTITY_TYPE, $entityDefs, null, null, null, $entityLoader);
        $entity1->set(['id' => 'c-partial-1', 'name' => 'Partial Active', 'emailAddress' => 'active@example.com']);
        $entity1->setAsFetched();
        $entity1->setAsPartiallyLoaded();

        $entity2 = new BaseEntity(Contact::ENTITY_TYPE, $entityDefs, null, null, null, $entityLoader);
        $entity2->set(['id' => 'c-partial-2', 'name' => 'Partial OptOut', 'emailAddress' => 'optout@example.com']);
        $entity2->setAsFetched();
        $entity2->setAsPartiallyLoaded();

        $emailAddressRepository = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepository->expects($this->never())->method('getEmailAddressData');
        $emailAddressRepository->expects($this->once())
            ->method('getEmailAddressDataByEntityIdList')
            ->with(Contact::ENTITY_TYPE, ['c-partial-1', 'c-partial-2'])
            ->willReturn([
                'c-partial-1' => [
                    (object) [
                        'emailAddress' => 'active@example.com',
                        'lower' => 'active@example.com',
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                ],
                'c-partial-2' => [
                    (object) [
                        'emailAddress' => 'optout@example.com',
                        'lower' => 'optout@example.com',
                        'primary' => true,
                        'optOut' => true,
                        'invalid' => false,
                    ],
                ],
            ]);

        $service = $this->buildAddressService(
            emailAddressRepository: $emailAddressRepository,
            entitiesByType: [Contact::ENTITY_TYPE => [$entity1, $entity2]],
            lookupEntityTypeList: [Contact::ENTITY_TYPE],
        );

        $results = $service->searchInAddressBook('example', 20, true);

        $this->assertSame(['active@example.com'], array_column($results, 'emailAddress'));
        $this->assertTrue($entity1->isPartiallyLoaded(), 'Entity must remain partially loaded without triggering N+1 reload.');
        $this->assertTrue($entity2->isPartiallyLoaded(), 'Entity must remain partially loaded without triggering N+1 reload.');
    }
}
