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

use Espo\Classes\Select\Email\Helpers\JoinHelper;
use Espo\Classes\Select\Email\Where\ItemConverters\InFolder;
use Espo\Classes\Select\Email\Where\ItemConverters\IsNotReadIsTrue;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Link;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Utils\Log;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Tools\Email\Folder;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\InboxService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class InboxServiceTest extends TestCase
{
    private OrmMetadata $ormMetadata;

    protected function setUp(): void
    {
        $rawDefsMap = [
            Email::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'groupFolderId' => ['type' => AttributeType::FOREIGN_ID],
                    'groupStatusFolder' => ['type' => AttributeType::VARCHAR],
                    'fromEmailAddressId' => ['type' => AttributeType::FOREIGN_ID],
                    'sentById' => ['type' => AttributeType::FOREIGN_ID],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => User::ENTITY_TYPE,
                        'foreign' => 'emails',
                        'relationName' => 'emailUser',
                        'midKeys' => ['emailId', 'userId'],
                        'additionalColumns' => [
                            'isRead' => ['type' => AttributeType::BOOL, 'default' => false],
                            'isImportant' => ['type' => AttributeType::BOOL, 'default' => false],
                            'inTrash' => ['type' => AttributeType::BOOL, 'default' => false],
                            'inArchive' => ['type' => AttributeType::BOOL, 'default' => false],
                            'folderId' => ['type' => AttributeType::FOREIGN_ID],
                        ],
                    ],
                ],
            ],
            Email::RELATIONSHIP_EMAIL_USER => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'emailId' => ['type' => AttributeType::FOREIGN_ID],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'isRead' => ['type' => AttributeType::BOOL, 'default' => false],
                    'isImportant' => ['type' => AttributeType::BOOL, 'default' => false],
                    'inTrash' => ['type' => AttributeType::BOOL, 'default' => false],
                    'inArchive' => ['type' => AttributeType::BOOL, 'default' => false],
                    'folderId' => ['type' => AttributeType::FOREIGN_ID],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
            User::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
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
     * @param array<string|int, mixed> $whereClause
     */
    private static function findWhereValue(array $whereClause, string $key): mixed
    {
        if (array_key_exists($key, $whereClause)) {
            return $whereClause[$key];
        }

        foreach ($whereClause as $k => $v) {
            if (is_int($k) && is_array($v)) {
                $found = self::findWhereValue($v, $key);

                if ($found !== null || array_key_exists($key, $v)) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @param string[] $idList
     * @return EntityCollection<EmailFolder>
     */
    private function createPersonalFolderCollection(array $idList): EntityCollection
    {
        /** @var EmailFolder[] $items */
        $items = [];

        foreach ($idList as $id) {
            $folder = $this->createMock(EmailFolder::class);
            $folder->method('getId')->willReturn($id);
            $items[] = $folder;
        }

        return new EntityCollection($items, EmailFolder::ENTITY_TYPE);
    }

    /**
     * @param string[] $idList
     * @return EntityCollection<GroupEmailFolder>
     */
    private function createGroupFolderCollection(array $idList): EntityCollection
    {
        /** @var GroupEmailFolder[] $items */
        $items = [];

        foreach ($idList as $id) {
            $folder = $this->createMock(GroupEmailFolder::class);
            $folder->method('getId')->willReturn($id);
            $items[] = $folder;
        }

        return new EntityCollection($items, GroupEmailFolder::ENTITY_TYPE);
    }

    /**
     * @param string[] $idList
     * @return EntityCollection<EmailAddress>
     */
    private function createEmailAddressCollection(array $idList): EntityCollection
    {
        /** @var EmailAddress[] $items */
        $items = [];

        foreach ($idList as $id) {
            $address = $this->createMock(EmailAddress::class);
            $address->method('getId')->willReturn($id);
            $items[] = $address;
        }

        return new EntityCollection($items, EmailAddress::ENTITY_TYPE);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function createStatementFromRows(array $rows): PDOStatement
    {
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

    /**
     * @param callable(OrmSelectBuilder, WhereItem[], bool): void $configureBaseBuilder
     */
    private function createFakeSelectBuilder(callable $configureBaseBuilder): SelectBuilder
    {
        return new class ($configureBaseBuilder) extends SelectBuilder {
            /** @var WhereItem[] */
            private array $capturedWhereList = [];
            private bool $hasAcl = false;
            /** @var callable(OrmSelectBuilder, WhereItem[], bool): void */
            private $configureBaseBuilder;

            /**
             * @param callable(OrmSelectBuilder, WhereItem[], bool): void $configureBaseBuilder
             */
            public function __construct(callable $configureBaseBuilder)
            {
                $this->configureBaseBuilder = $configureBaseBuilder;
            }

            public function from(string $entityType): SelectBuilder
            {
                return $this;
            }

            public function withAccessControlFilter(): SelectBuilder
            {
                $this->hasAcl = true;

                return $this;
            }

            public function withWhere(WhereItem $whereItem): SelectBuilder
            {
                $this->capturedWhereList[] = $whereItem;

                return $this;
            }

            public function buildQueryBuilder(): OrmSelectBuilder
            {
                $qb = OrmSelectBuilder::create()->from(Email::ENTITY_TYPE);
                ($this->configureBaseBuilder)($qb, $this->capturedWhereList, $this->hasAcl);

                return $qb;
            }

            public function build(): Select
            {
                return $this->buildQueryBuilder()->build();
            }
        };
    }

    /**
     * @param string[] $personalFolderIds
     * @param string[] $groupFolderIds
     * @param string[] $emailAddressIds
     * @param array<string, int> $perFolderCounts
     * @param callable(Select): array<int, array<string, mixed>> $batchRowResolver
     * @param callable(OrmSelectBuilder, WhereItem[], bool): void $configureBaseBuilder
     * @return array{
     *   service: InboxService,
     *   state: array{
     *     perFolderCountCalls: array<int, string>,
     *     executedQueries: Select[],
     *     emailAddressRelationCalls: int,
     *     emailFolderSelectArgs: array<int, mixed>,
     *     groupFolderSelectArgs: array<int, mixed>,
     *   }
     * }
     */
    private function buildHarness(
        User $user,
        array $personalFolderIds,
        array $groupFolderIds,
        array $emailAddressIds,
        array $perFolderCounts,
        callable $batchRowResolver,
        callable $configureBaseBuilder,
    ): array {
        $state = [
            'perFolderCountCalls' => [],
            'executedQueries' => [],
            'emailAddressRelationCalls' => 0,
            'emailFolderSelectArgs' => [],
            'groupFolderSelectArgs' => [],
        ];

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturnCallback(
            fn (): SelectBuilder => $this->createFakeSelectBuilder($configureBaseBuilder)
        );

        // EmailFolder repo
        $emailFolderSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $emailFolderSelectBuilder->method('select')->willReturnCallback(
            static function (mixed $select) use ($emailFolderSelectBuilder, &$state): RDBSelectBuilder {
                $state['emailFolderSelectArgs'][] = $select;

                return $emailFolderSelectBuilder;
            }
        );
        $emailFolderSelectBuilder->method('where')->willReturn($emailFolderSelectBuilder);
        $emailFolderSelectBuilder->method('find')->willReturn(
            $this->createPersonalFolderCollection($personalFolderIds)
        );

        $emailFolderRepo = $this->createMock(RDBRepository::class);
        $emailFolderRepo->method('select')->willReturnCallback(
            static function (mixed $select) use ($emailFolderSelectBuilder, &$state): RDBSelectBuilder {
                $state['emailFolderSelectArgs'][] = $select;

                return $emailFolderSelectBuilder;
            }
        );
        $emailFolderRepo->method('where')->willReturn($emailFolderSelectBuilder);

        // GroupEmailFolder repo
        $groupFolderSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $groupFolderSelectBuilder->method('select')->willReturnCallback(
            static function (mixed $select) use ($groupFolderSelectBuilder, &$state): RDBSelectBuilder {
                $state['groupFolderSelectArgs'][] = $select;

                return $groupFolderSelectBuilder;
            }
        );
        $groupFolderSelectBuilder->method('distinct')->willReturn($groupFolderSelectBuilder);
        $groupFolderSelectBuilder->method('leftJoin')->willReturn($groupFolderSelectBuilder);
        $groupFolderSelectBuilder->method('where')->willReturn($groupFolderSelectBuilder);
        $groupFolderSelectBuilder->method('find')->willReturn(
            $this->createGroupFolderCollection($groupFolderIds)
        );

        $groupFolderRepo = $this->createMock(RDBRepository::class);
        $groupFolderRepo->method('select')->willReturnCallback(
            static function (mixed $select) use ($groupFolderSelectBuilder, &$state): RDBSelectBuilder {
                $state['groupFolderSelectArgs'][] = $select;

                return $groupFolderSelectBuilder;
            }
        );
        $groupFolderRepo->method('distinct')->willReturn($groupFolderSelectBuilder);

        // Email repo (for per-folder count())
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('clone')->willReturnCallback(
            function (Select $query) use (&$state, $perFolderCounts): RDBSelectBuilder {
                $folderTag = $query->getRaw()['whereClause']['__testFolder'] ?? 'unknown';
                $state['perFolderCountCalls'][] = (string) $folderTag;

                $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
                $rdbSelectBuilder->method('count')->willReturn($perFolderCounts[(string) $folderTag] ?? 0);

                return $rdbSelectBuilder;
            }
        );

        // QueryExecutor (for batched GROUP BY queries)
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$state, $batchRowResolver): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $state['executedQueries'][] = $query;

                return $this->createStatementFromRows($batchRowResolver($query));
            }
        );

        // User emailAddresses relation
        $relationSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relationSelectBuilder->method('find')->willReturn(
            $this->createEmailAddressCollection($emailAddressIds)
        );

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('select')->with([Attribute::ID])->willReturn($relationSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->willReturnCallback(
            static function (string $entityType) use ($emailFolderRepo, $emailRepo): RDBRepository {
                return match ($entityType) {
                    EmailFolder::ENTITY_TYPE => $emailFolderRepo,
                    Email::ENTITY_TYPE => $emailRepo,
                    default => throw new RuntimeException("Unexpected repo: $entityType"),
                };
            }
        );
        $entityManager->method('getRDBRepositoryByClass')->with(GroupEmailFolder::class)->willReturn($groupFolderRepo);
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRelation')->with($user, Link::EMAIL_ADDRESSES)->willReturnCallback(
            static function () use (&$state, $relation): RDBRelation {
                $state['emailAddressRelationCalls']++;

                return $relation;
            }
        );

        $service = new InboxService(
            $user,
            $entityManager,
            $this->createMock(AclManager::class),
            $this->createMock(Log::class),
            $selectBuilderFactory,
            $this->createMock(WebSocketSubmission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        return [
            'service' => $service,
            'state' => &$state,
        ];
    }

    private function createStandardBaseBuilderConfigurator(User $user, ?callable $extra = null): callable
    {
        return static function (OrmSelectBuilder $qb, array $whereList, bool $hasAcl) use ($user, $extra): void {
            $joinHelper = new JoinHelper();
            $isNotReadConverter = new IsNotReadIsTrue($user, $joinHelper);

            foreach ($whereList as $item) {
                if ($item->getType() === 'isTrue' && $item->getAttribute() === 'isNotRead') {
                    $qb->where($isNotReadConverter->convert($qb, $item));
                } elseif ($item->getType() === 'inFolder') {
                    $qb->where(['__testFolder' => (string) $item->getValue()]);
                }
            }

            if ($hasAcl) {
                // Mirror AdditionalAppliers\Main behavior (adds emailUserInbox join + default select columns).
                $joinHelper->joinEmailUser($qb, $user->getId());
                $qb->select('*');
                $qb->select(Email::ALIAS_INBOX . '.' . Email::USERS_COLUMN_IS_READ, Email::USERS_COLUMN_IS_READ);
            }

            if ($extra !== null) {
                $extra($qb, $whereList, $hasAcl);
            }
        };
    }

    public function testGetFoldersNotReadCountsBatchesPersonalAndGroupFolders(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');
        $user->method('isEffectiveAdmin')->willReturn(true);

        $harness = $this->buildHarness(
            user: $user,
            personalFolderIds: ['pf-1', 'pf-zero', '123'],
            groupFolderIds: ['gf-1', 'gf-zero', '456'],
            emailAddressIds: ['ea-1', 'ea-2'],
            perFolderCounts: [
                Folder::INBOX => 7,
                Folder::DRAFTS => 2,
            ],
            batchRowResolver: static function (Select $query): array {
                $group = $query->getGroup();
                $groupExpr = $group[0]->getValue();

                if ($groupExpr === Email::ALIAS_INBOX . '.folderId') {
                    return [
                        ['folderId' => 'pf-1', 'count' => '4'],
                        ['folderId' => 123, 'count' => '9'],
                    ];
                }

                if ($groupExpr === 'groupFolderId') {
                    return [
                        ['folderId' => 'gf-1', 'count' => '3'],
                        ['folderId' => 456, 'count' => 11],
                    ];
                }

                return [];
            },
            configureBaseBuilder: $this->createStandardBaseBuilderConfigurator($user),
        );

        $result = $harness['service']->getFoldersNotReadCounts();
        $state = $harness['state'];

        // Exact key order, pre-seeded zeroes, numeric-string keys, strict int values.
        $this->assertSame([
            Folder::INBOX => 7,
            Folder::DRAFTS => 2,
            'pf-1' => 4,
            'pf-zero' => 0,
            '123' => 9,
            'group:gf-1' => 3,
            'group:gf-zero' => 0,
            'group:456' => 11,
        ], $result);

        // Folder lists fetched with select([Attribute::ID]).
        $this->assertSame([[Attribute::ID]], $state['emailFolderSelectArgs']);
        $this->assertSame([[Attribute::ID]], $state['groupFolderSelectArgs']);

        // Only INBOX and DRAFTS go through per-folder count().
        $this->assertSame([Folder::INBOX, Folder::DRAFTS], $state['perFolderCountCalls']);

        // Only 2 batched SQL queries (1 personal + 1 group) and 1 email address relation fetch.
        $this->assertCount(2, $state['executedQueries']);
        $this->assertSame(1, $state['emailAddressRelationCalls']);

        $mysql = $this->createMysqlComposer();
        $pgsql = $this->createPostgresqlComposer();

        // Personal folders SQL parity (MySQL + PostgreSQL).
        $personalMysql = $mysql->compose($state['executedQueries'][0]);
        $personalPgsql = $pgsql->compose($state['executedQueries'][0]);

        $this->assertSame(1, substr_count($personalMysql, 'AS `emailUserInbox`'));
        $this->assertStringContainsString('SELECT emailUserInbox.folder_id AS `folderId`, COUNT(email.id) AS `count`', $personalMysql);
        $this->assertStringContainsString("emailUserInbox.in_trash = 0", $personalMysql);
        $this->assertStringContainsString("emailUserInbox.in_archive = 0", $personalMysql);
        $this->assertStringContainsString("emailUserInbox.folder_id IN ('pf-1','pf-zero','123')", $personalMysql);
        $this->assertStringContainsString("email.group_folder_id IS NULL", $personalMysql);
        $this->assertStringContainsString("email.status IN ('Archived','Sent')", $personalMysql);
        $this->assertStringContainsString("emailUserInbox.is_read = 0", $personalMysql);
        $this->assertStringContainsString("GROUP BY emailUserInbox.folder_id", $personalMysql);

        $this->assertSame(1, substr_count($personalPgsql, 'AS "emailUserInbox"'));
        $this->assertStringContainsString('SELECT "emailUserInbox"."folder_id" AS "folderId", COUNT("email"."id") AS "count"', $personalPgsql);
        $this->assertStringContainsString('"emailUserInbox"."in_trash" = false', $personalPgsql);
        $this->assertStringContainsString('"emailUserInbox"."in_archive" = false', $personalPgsql);
        $this->assertStringContainsString('"emailUserInbox"."folder_id" IN (\'pf-1\',\'pf-zero\',\'123\')', $personalPgsql);
        $this->assertStringContainsString('"email"."group_folder_id" IS NULL', $personalPgsql);
        $this->assertStringContainsString('"email"."status" IN (\'Archived\',\'Sent\')', $personalPgsql);
        $this->assertStringContainsString('"emailUserInbox"."is_read" = false', $personalPgsql);
        $this->assertStringContainsString('GROUP BY "emailUserInbox"."folder_id"', $personalPgsql);

        // Group folders SQL parity (MySQL + PostgreSQL).
        $groupMysql = $mysql->compose($state['executedQueries'][1]);
        $groupPgsql = $pgsql->compose($state['executedQueries'][1]);

        $this->assertSame(1, substr_count($groupMysql, 'AS `emailUserInbox`'));
        $this->assertStringContainsString('SELECT email.group_folder_id AS `folderId`, COUNT(email.id) AS `count`', $groupMysql);
        $this->assertStringContainsString("email.group_folder_id IN ('gf-1','gf-zero','456')", $groupMysql);
        $this->assertStringContainsString("email.group_status_folder IS NULL", $groupMysql);
        $this->assertStringContainsString("email.from_email_address_id NOT IN ('ea-1','ea-2')", $groupMysql);
        $this->assertStringContainsString("email.status IN ('Archived','Sent')", $groupMysql);
        $this->assertStringContainsString("(email.status = 'Archived' OR email.created_by_id <> 'user-1')", $groupMysql);
        $this->assertStringContainsString("emailUserInbox.is_read = 0", $groupMysql);
        $this->assertStringContainsString("(email.sent_by_id IS NULL OR email.sent_by_id <> 'user-1')", $groupMysql);
        $this->assertStringContainsString("GROUP BY email.group_folder_id", $groupMysql);

        $this->assertSame(1, substr_count($groupPgsql, 'AS "emailUserInbox"'));
        $this->assertStringContainsString('SELECT "email"."group_folder_id" AS "folderId", COUNT("email"."id") AS "count"', $groupPgsql);
        $this->assertStringContainsString('"email"."group_folder_id" IN (\'gf-1\',\'gf-zero\',\'456\')', $groupPgsql);
        $this->assertStringContainsString('"email"."group_status_folder" IS NULL', $groupPgsql);
        $this->assertStringContainsString('"email"."from_email_address_id" NOT IN (\'ea-1\',\'ea-2\')', $groupPgsql);
        $this->assertStringContainsString('"email"."status" IN (\'Archived\',\'Sent\')', $groupPgsql);
        $this->assertStringContainsString('("email"."status" = \'Archived\' OR "email"."created_by_id" <> \'user-1\')', $groupPgsql);
        $this->assertStringContainsString('"emailUserInbox"."is_read" = false', $groupPgsql);
        $this->assertStringContainsString('("email"."sent_by_id" IS NULL OR "email"."sent_by_id" <> \'user-1\')', $groupPgsql);
        $this->assertStringContainsString('GROUP BY "email"."group_folder_id"', $groupPgsql);
    }

    public function testGroupFoldersWithEmptyEmailAddressListMatchesInFolderSemantics(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-2');
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('getTeamIdList')->willReturn(['team-1']);

        $harness = $this->buildHarness(
            user: $user,
            personalFolderIds: [],
            groupFolderIds: ['gf-1'],
            emailAddressIds: [],
            perFolderCounts: [Folder::INBOX => 1, Folder::DRAFTS => 0],
            batchRowResolver: static fn (): array => [['folderId' => 'gf-1', 'count' => '5']],
            configureBaseBuilder: $this->createStandardBaseBuilderConfigurator($user),
        );

        $result = $harness['service']->getFoldersNotReadCounts();
        $state = $harness['state'];

        $this->assertSame([
            Folder::INBOX => 1,
            Folder::DRAFTS => 0,
            'group:gf-1' => 5,
        ], $result);

        $this->assertCount(1, $state['executedQueries']);

        $mysqlSql = $this->createMysqlComposer()->compose($state['executedQueries'][0]);
        $pgsqlSql = $this->createPostgresqlComposer()->compose($state['executedQueries'][0]);

        // Empty array for `fromEmailAddressId!=` produces `1` / `TRUE`, never invalid `NOT IN ()`.
        $this->assertStringNotContainsString('NOT IN ()', $mysqlSql);
        $this->assertStringNotContainsString('NOT IN ()', $pgsqlSql);
        $this->assertStringContainsString("email.group_folder_id IN ('gf-1')", $mysqlSql);
        $this->assertStringContainsString('"email"."group_folder_id" IN (\'gf-1\')', $pgsqlSql);
    }

    public function testDistinctBaseQueryWrapsSubqueryForBothMysqlAndPostgresql(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-distinct');
        $user->method('isEffectiveAdmin')->willReturn(true);

        $harness = $this->buildHarness(
            user: $user,
            personalFolderIds: ['pf-1'],
            groupFolderIds: ['gf-1'],
            emailAddressIds: ['ea-1'],
            perFolderCounts: [Folder::INBOX => 0, Folder::DRAFTS => 0],
            batchRowResolver: static function (Select $query): array {
                $fromQuery = $query->getFromQuery();

                if ($fromQuery instanceof Select) {
                    $where = $fromQuery->getRaw()['whereClause'] ?? [];
                    $groupFolderId = self::findWhereValue($where, 'groupFolderId');

                    return $groupFolderId === null
                        ? [['folderId' => 'pf-1', 'count' => '2']]
                        : [['folderId' => 'gf-1', 'count' => '6']];
                }

                return [];
            },
            configureBaseBuilder: $this->createStandardBaseBuilderConfigurator(
                $user,
                static function (OrmSelectBuilder $qb): void {
                    $qb->distinct();
                    $qb->order('id', 'DESC');
                },
            ),
        );

        $result = $harness['service']->getFoldersNotReadCounts();
        $state = $harness['state'];

        $this->assertSame([
            Folder::INBOX => 0,
            Folder::DRAFTS => 0,
            'pf-1' => 2,
            'group:gf-1' => 6,
        ], $result);

        $this->assertCount(2, $state['executedQueries']);

        $mysql = $this->createMysqlComposer();
        $pgsql = $this->createPostgresqlComposer();

        $personalMysql = $mysql->compose($state['executedQueries'][0]);
        $personalPgsql = $pgsql->compose($state['executedQueries'][0]);
        $groupMysql = $mysql->compose($state['executedQueries'][1]);
        $groupPgsql = $pgsql->compose($state['executedQueries'][1]);

        $this->assertStringContainsString('SELECT asq.folder AS `folderId`, COUNT(asq.id) AS `count` FROM (SELECT DISTINCT email.id AS `id`, emailUserInbox.folder_id AS `folder` FROM `email`', $personalMysql);
        $this->assertStringContainsString(') AS `asq` GROUP BY asq.folder', $personalMysql);
        $this->assertStringNotContainsString('ORDER BY', $personalMysql);

        $this->assertStringContainsString('SELECT "asq"."folder" AS "folderId", COUNT("asq"."id") AS "count" FROM (SELECT DISTINCT "email"."id" AS "id", "emailUserInbox"."folder_id" AS "folder" FROM "email"', $personalPgsql);
        $this->assertStringContainsString(') AS "asq" GROUP BY "asq"."folder"', $personalPgsql);
        $this->assertStringNotContainsString('ORDER BY', $personalPgsql);

        $this->assertStringContainsString('SELECT asq.folder AS `folderId`, COUNT(asq.id) AS `count` FROM (SELECT DISTINCT email.id AS `id`, email.group_folder_id AS `folder` FROM `email`', $groupMysql);
        $this->assertStringContainsString(') AS `asq` GROUP BY asq.folder', $groupMysql);

        $this->assertStringContainsString('SELECT "asq"."folder" AS "folderId", COUNT("asq"."id") AS "count" FROM (SELECT DISTINCT "email"."id" AS "id", "email"."group_folder_id" AS "folder" FROM "email"', $groupPgsql);
        $this->assertStringContainsString(') AS "asq" GROUP BY "asq"."folder"', $groupPgsql);
    }

    public function testFailClosedWhenBaseQueryHasGroupBy(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-group');
        $user->method('isEffectiveAdmin')->willReturn(true);

        $harness = $this->buildHarness(
            user: $user,
            personalFolderIds: ['pf-1'],
            groupFolderIds: ['gf-1'],
            emailAddressIds: ['ea-1'],
            perFolderCounts: [
                Folder::INBOX => 1,
                Folder::DRAFTS => 2,
                'pf-1' => 3,
                'group:gf-1' => 4,
            ],
            batchRowResolver: static fn (): array => [],
            configureBaseBuilder: $this->createStandardBaseBuilderConfigurator(
                $user,
                static function (OrmSelectBuilder $qb): void {
                    $qb->group('assignedUserId');
                },
            ),
        );

        $result = $harness['service']->getFoldersNotReadCounts();
        $state = $harness['state'];

        $this->assertSame([
            Folder::INBOX => 1,
            Folder::DRAFTS => 2,
            'pf-1' => 3,
            'group:gf-1' => 4,
        ], $result);

        // Must fail closed to per-folder count() with zero batched QueryExecutor calls.
        $this->assertSame([], $state['executedQueries']);
        $this->assertSame([Folder::INBOX, Folder::DRAFTS, 'pf-1', 'group:gf-1'], $state['perFolderCountCalls']);
    }

    public function testFailClosedWhenBaseQueryHasHaving(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-having');
        $user->method('isEffectiveAdmin')->willReturn(true);

        $harness = $this->buildHarness(
            user: $user,
            personalFolderIds: ['pf-1'],
            groupFolderIds: [],
            emailAddressIds: [],
            perFolderCounts: [
                Folder::INBOX => 1,
                Folder::DRAFTS => 0,
                'pf-1' => 8,
            ],
            batchRowResolver: static fn (): array => [],
            configureBaseBuilder: $this->createStandardBaseBuilderConfigurator(
                $user,
                static function (OrmSelectBuilder $qb): void {
                    $qb->having(['COUNT:id>' => 0]);
                },
            ),
        );

        $result = $harness['service']->getFoldersNotReadCounts();
        $state = $harness['state'];

        $this->assertSame([
            Folder::INBOX => 1,
            Folder::DRAFTS => 0,
            'pf-1' => 8,
        ], $result);

        $this->assertSame([], $state['executedQueries']);
        $this->assertSame([Folder::INBOX, Folder::DRAFTS, 'pf-1'], $state['perFolderCountCalls']);
    }

    public function testChunkingOverOneThousandFolders(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-chunk');
        $user->method('isEffectiveAdmin')->willReturn(true);

        $personalIds = [];
        for ($i = 1; $i <= 1005; $i++) {
            $personalIds[] = 'pf-' . $i;
        }

        $groupIds = [];
        for ($i = 1; $i <= 1002; $i++) {
            $groupIds[] = 'gf-' . $i;
        }

        $harness = $this->buildHarness(
            user: $user,
            personalFolderIds: $personalIds,
            groupFolderIds: $groupIds,
            emailAddressIds: ['ea-1'],
            perFolderCounts: [Folder::INBOX => 3, Folder::DRAFTS => 1],
            batchRowResolver: static function (Select $query): array {
                $where = $query->getRaw()['whereClause'] ?? [];
                $personalIdsChunk = self::findWhereValue($where, Email::ALIAS_INBOX . '.folderId');

                if (is_array($personalIdsChunk) && $personalIdsChunk !== []) {
                    return [
                        ['folderId' => $personalIdsChunk[0], 'count' => '2'],
                        ['folderId' => $personalIdsChunk[count($personalIdsChunk) - 1], 'count' => '5'],
                    ];
                }

                $groupIdsChunk = self::findWhereValue($where, 'groupFolderId');

                if (is_array($groupIdsChunk) && $groupIdsChunk !== []) {
                    return [
                        ['folderId' => $groupIdsChunk[0], 'count' => '4'],
                        ['folderId' => $groupIdsChunk[count($groupIdsChunk) - 1], 'count' => '7'],
                    ];
                }

                return [];
            },
            configureBaseBuilder: $this->createStandardBaseBuilderConfigurator($user),
        );

        $result = $harness['service']->getFoldersNotReadCounts();
        $state = $harness['state'];

        // 2 personal chunks (1000 + 5) + 2 group chunks (1000 + 2) = 4 batched queries.
        $this->assertCount(4, $state['executedQueries']);
        // User email address IDs fetched ONCE across all group chunks.
        $this->assertSame(1, $state['emailAddressRelationCalls']);
        $this->assertSame([Folder::INBOX, Folder::DRAFTS], $state['perFolderCountCalls']);
        $this->assertCount(2 + 1005 + 1002, $result);

        $this->assertSame(2, $result['pf-1']);
        $this->assertSame(5, $result['pf-1000']);
        $this->assertSame(2, $result['pf-1001']);
        $this->assertSame(5, $result['pf-1005']);
        $this->assertSame(0, $result['pf-500']);

        $this->assertSame(4, $result['group:gf-1']);
        $this->assertSame(7, $result['group:gf-1000']);
        $this->assertSame(4, $result['group:gf-1001']);
        $this->assertSame(7, $result['group:gf-1002']);
        $this->assertSame(0, $result['group:gf-500']);
    }

    public function testNoPersonalOrGroupFoldersRunsOnlyInboxAndDrafts(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-none');
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $harness = $this->buildHarness(
            user: $user,
            personalFolderIds: [],
            groupFolderIds: [],
            emailAddressIds: ['ea-1'],
            perFolderCounts: [Folder::INBOX => 4, Folder::DRAFTS => 2],
            batchRowResolver: static fn (): array => [],
            configureBaseBuilder: $this->createStandardBaseBuilderConfigurator($user),
        );

        $result = $harness['service']->getFoldersNotReadCounts();
        $state = $harness['state'];

        $this->assertSame([Folder::INBOX => 4, Folder::DRAFTS => 2], $result);
        $this->assertSame([Folder::INBOX, Folder::DRAFTS], $state['perFolderCountCalls']);
        $this->assertSame([], $state['executedQueries']);
        $this->assertSame(0, $state['emailAddressRelationCalls']);
    }

    public function testAclFilterPreservedInBatchedQueriesAndEnsuresEmailUserJoinOnce(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-acl');
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('getTeamIdList')->willReturn(['team-1']);

        $harness = $this->buildHarness(
            user: $user,
            personalFolderIds: ['pf-1'],
            groupFolderIds: ['gf-1'],
            emailAddressIds: ['ea-1'],
            perFolderCounts: [Folder::INBOX => 0, Folder::DRAFTS => 0],
            batchRowResolver: static fn (): array => [],
            // Deliberately do NOT join emailUserInbox in base builder, only add an ACL condition.
            configureBaseBuilder: static function (OrmSelectBuilder $qb, array $whereList, bool $hasAcl): void {
                foreach ($whereList as $item) {
                    if ($item->getType() === 'inFolder') {
                        $qb->where(['__testFolder' => (string) $item->getValue()]);
                    }
                }

                if ($hasAcl) {
                    $qb->where(['assignedUserId' => 'user-acl']);
                }
            },
        );

        $harness['service']->getFoldersNotReadCounts();
        $state = $harness['state'];

        $this->assertCount(2, $state['executedQueries']);

        $mysql = $this->createMysqlComposer();
        $pgsql = $this->createPostgresqlComposer();

        foreach ($state['executedQueries'] as $query) {
            $mysqlSql = $mysql->compose($query);
            $pgsqlSql = $pgsql->compose($query);

            $this->assertSame(1, substr_count($mysqlSql, 'AS `emailUserInbox`'));
            $this->assertSame(1, substr_count($pgsqlSql, 'AS "emailUserInbox"'));
            $this->assertStringContainsString("email.assigned_user_id = 'user-acl'", $mysqlSql);
            $this->assertStringContainsString('"email"."assigned_user_id" = \'user-acl\'', $pgsqlSql);
        }
    }

    public function testForbiddenFromBaseSelectBuilderRethrowsAsRuntimeException(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-forbidden');
        $user->method('isEffectiveAdmin')->willReturn(true);

        $callCount = 0;

        $harness = $this->buildHarness(
            user: $user,
            personalFolderIds: ['pf-1'],
            groupFolderIds: [],
            emailAddressIds: [],
            perFolderCounts: [Folder::INBOX => 0, Folder::DRAFTS => 0],
            batchRowResolver: static fn (): array => [],
            configureBaseBuilder: static function (OrmSelectBuilder $qb, array $whereList) use (&$callCount): void {
                $callCount++;

                foreach ($whereList as $item) {
                    if ($item->getType() === 'inFolder') {
                        $qb->where(['__testFolder' => (string) $item->getValue()]);

                        return;
                    }
                }

                throw new Forbidden('No read access.');
            },
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No read access.');

        $harness['service']->getFoldersNotReadCounts();
    }

    public function testBatchedWhereParityMatchesInFolderConverterConditions(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-parity');
        $user->method('isEffectiveAdmin')->willReturn(true);

        $emailAddressCollection = $this->createEmailAddressCollection(['ea-1']);
        $relationSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relationSelectBuilder->method('find')->willReturn($emailAddressCollection);
        $relation = $this->createMock(RDBRelation::class);
        $relation->method('select')->with([Attribute::ID])->willReturn($relationSelectBuilder);
        $inFolderEm = $this->createMock(EntityManager::class);
        $inFolderEm->method('getRelation')->with($user, Link::EMAIL_ADDRESSES)->willReturn($relation);

        $joinHelper = new JoinHelper();
        $inFolder = new InFolder($user, $inFolderEm, $joinHelper);
        $isNotRead = new IsNotReadIsTrue($user, $joinHelper);

        // Build reference queries via real InFolder + IsNotReadIsTrue.
        $refPersonalQb = OrmSelectBuilder::create()->from(Email::ENTITY_TYPE);
        $refPersonalQb->where($isNotRead->convert(
            $refPersonalQb,
            WhereItem::fromRaw(['type' => 'isTrue', 'attribute' => 'isNotRead']),
        ));
        $refPersonalQb->where($inFolder->convert(
            $refPersonalQb,
            WhereItem::fromRaw(['type' => 'inFolder', 'attribute' => 'folderId', 'value' => 'pf-only']),
        ));

        $refGroupQb = OrmSelectBuilder::create()->from(Email::ENTITY_TYPE);
        $refGroupQb->where($isNotRead->convert(
            $refGroupQb,
            WhereItem::fromRaw(['type' => 'isTrue', 'attribute' => 'isNotRead']),
        ));
        $refGroupQb->where($inFolder->convert(
            $refGroupQb,
            WhereItem::fromRaw(['type' => 'inFolder', 'attribute' => 'folderId', 'value' => 'group:gf-only']),
        ));

        $harness = $this->buildHarness(
            user: $user,
            personalFolderIds: ['pf-only'],
            groupFolderIds: ['gf-only'],
            emailAddressIds: ['ea-1'],
            perFolderCounts: [Folder::INBOX => 0, Folder::DRAFTS => 0],
            batchRowResolver: static fn (): array => [],
            configureBaseBuilder: $this->createStandardBaseBuilderConfigurator($user),
        );

        $harness['service']->getFoldersNotReadCounts();
        $state = $harness['state'];
        $this->assertCount(2, $state['executedQueries']);

        $mysql = $this->createMysqlComposer();
        $pgsql = $this->createPostgresqlComposer();

        foreach ([$mysql, $pgsql] as $composer) {
            $refPersonalSql = $composer->compose($refPersonalQb->select(Attribute::ID)->build());
            $batchPersonalSql = $composer->compose($state['executedQueries'][0]);

            $refPersonalWhere = explode(' WHERE ', $refPersonalSql, 2)[1];
            $batchPersonalWhere = explode(' GROUP BY ', explode(' WHERE ', $batchPersonalSql, 2)[1], 2)[0];

            // Single-item IN ('pf-only') is semantically identical to = 'pf-only'; every other predicate matches 1:1.
            $normalizedBatchPersonalWhere = str_replace("IN ('pf-only')", "= 'pf-only'", $batchPersonalWhere);
            $this->assertSame($refPersonalWhere, $normalizedBatchPersonalWhere);

            $refGroupSql = $composer->compose($refGroupQb->select(Attribute::ID)->build());
            $batchGroupSql = $composer->compose($state['executedQueries'][1]);

            $refGroupWhere = explode(' WHERE ', $refGroupSql, 2)[1];
            $batchGroupWhere = explode(' GROUP BY ', explode(' WHERE ', $batchGroupSql, 2)[1], 2)[0];

            $normalizedBatchGroupWhere = str_replace("IN ('gf-only')", "= 'gf-only'", $batchGroupWhere);
            $this->assertSame($refGroupWhere, $normalizedBatchGroupWhere);
        }
    }
}
