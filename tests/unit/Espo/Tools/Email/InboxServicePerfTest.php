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
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Link as FieldLink;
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
use Espo\Entities\Notification;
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
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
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

class InboxServicePerfTest extends TestCase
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
            Notification::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'read' => ['type' => AttributeType::BOOL, 'default' => false],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::VARCHAR],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'type' => ['type' => AttributeType::VARCHAR],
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
            private string $fromEntityType = Email::ENTITY_TYPE;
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
                $this->fromEntityType = $entityType;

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
                $qb = OrmSelectBuilder::create()->from($this->fromEntityType);

                if ($this->fromEntityType === Email::ENTITY_TYPE) {
                    ($this->configureBaseBuilder)($qb, $this->capturedWhereList, $this->hasAcl);
                }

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
     *     emailFolderLimits: list<array{?int, ?int}>,
     *     groupFolderLimits: list<array{?int, ?int}>,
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
            'emailFolderLimits' => [],
            'groupFolderLimits' => [],
        ];

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturnCallback(
            fn (): SelectBuilder => $this->createFakeSelectBuilder($configureBaseBuilder)
        );

        // EmailFolder repo (Wave #187: SelectBuilderFactory + clone + where + order + limit + checkEntityRead)
        $emailFolderSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $emailFolderSelectBuilder->method('where')->willReturn($emailFolderSelectBuilder);
        $emailFolderSelectBuilder->method('order')->willReturn($emailFolderSelectBuilder);
        $emailFolderSelectBuilder->method('limit')->willReturnCallback(
            static function (?int $offset, ?int $limit) use ($emailFolderSelectBuilder, &$state): RDBSelectBuilder {
                $state['emailFolderLimits'][] = [$offset, $limit];

                return $emailFolderSelectBuilder;
            }
        );
        $emailFolderSelectBuilder->method('find')->willReturn(
            $this->createPersonalFolderCollection($personalFolderIds)
        );

        $emailFolderRepo = $this->createMock(RDBRepository::class);
        $emailFolderRepo->method('clone')->willReturn($emailFolderSelectBuilder);
        $emailFolderRepo->method('where')->willReturn($emailFolderSelectBuilder);

        // GroupEmailFolder repo (Wave #187: SelectBuilderFactory + clone + order + limit + checkEntityRead)
        $groupFolderSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $groupFolderSelectBuilder->method('distinct')->willReturn($groupFolderSelectBuilder);
        $groupFolderSelectBuilder->method('leftJoin')->willReturn($groupFolderSelectBuilder);
        $groupFolderSelectBuilder->method('where')->willReturn($groupFolderSelectBuilder);
        $groupFolderSelectBuilder->method('order')->willReturn($groupFolderSelectBuilder);
        $groupFolderSelectBuilder->method('limit')->willReturnCallback(
            static function (?int $offset, ?int $limit) use ($groupFolderSelectBuilder, &$state): RDBSelectBuilder {
                $state['groupFolderLimits'][] = [$offset, $limit];

                return $groupFolderSelectBuilder;
            }
        );
        $groupFolderSelectBuilder->method('find')->willReturn(
            $this->createGroupFolderCollection($groupFolderIds)
        );

        $groupFolderRepo = $this->createMock(RDBRepository::class);
        $groupFolderRepo->method('distinct')->willReturn($groupFolderSelectBuilder);
        $groupFolderRepo->method('clone')->willReturn($groupFolderSelectBuilder);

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

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('checkEntityRead')->willReturn(true);

        $service = new InboxService(
            $user,
            $entityManager,
            $aclManager,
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

        // Both EmailFolder and GroupEmailFolder enforce bounded limit (default 100) + ACL filter (Wave #187).
        $this->assertSame([[0, 100]], $state['emailFolderLimits']);
        $this->assertSame([[0, 100]], $state['groupFolderLimits']);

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

        $this->expectException(Forbidden::class);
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

    /**
     * @param array<string, array<string, ?string>> $mutations
     */
    private function createBulkEmailMock(
        string $id,
        ?string $groupFolderId = null,
        array &$mutations = [],
    ): Email {
        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn($id);
        $email->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Attribute::ID => $id,
                'groupFolderId' => $groupFolderId,
                default => null,
            }
        );

        $currentGroupFolder = $groupFolderId !== null && $groupFolderId !== ''
            ? FieldLink::create($groupFolderId)
            : null;

        $email->method('getGroupFolder')->willReturnCallback(
            static function () use (&$currentGroupFolder): ?FieldLink {
                return $currentGroupFolder;
            }
        );

        $email->method('setGroupFolder')->willReturnCallback(
            static function (FieldLink|GroupEmailFolder|null $folder) use (
                $email,
                $id,
                &$currentGroupFolder,
                &$mutations,
            ): Email {
                $newId = $folder?->getId();
                $currentGroupFolder = $newId !== null ? FieldLink::create($newId) : null;
                $mutations[$id]['groupFolderId'] = $newId;

                return $email;
            }
        );

        $email->method('setGroupStatusFolder')->willReturnCallback(
            static function (?string $statusFolder) use ($email, $id, &$mutations): Email {
                $mutations[$id]['groupStatusFolder'] = $statusFolder;

                return $email;
            }
        );

        return $email;
    }

    /**
     * @param array<int|string, Email> $emailsById
     * @param array<int|string, GroupEmailFolder> $groupFoldersById
     * @param array<int|string, User> $usersById
     * @param ?callable(Query): int $updateRowCountResolver
     * @param ?callable(Email): void $onSaveEntity
     * @param ?callable(User, Entity): bool $checkEntityRead
     * @param ?callable(User, Entity): bool $checkEntityEdit
     * @param ?callable(Email, GroupEmailFolder|FieldLink): bool $onGroupFolderApply
     * @return array{
     *   service: InboxService,
     *   state: array{
     *     executedQueries: Query[],
     *     selectQueries: Select[],
     *     updateQueries: Update[],
     *     emailBatchWhereCalls: array<int, mixed>,
     *     emailGetByIdCalls: string[],
     *     groupFolderBatchWhereCalls: array<int, mixed>,
     *     groupFolderGetByIdCalls: string[],
     *     userGetByIdCalls: string[],
     *     savedEmailIds: string[],
     *     appliedGroupFolders: list<array{string, string}>,
     *     webSocketCalls: list<array{string, string}>,
     *     debugLogs: string[],
     *     notificationFindOneCalls: int,
     *   }
     * }
     */
    private function buildBulkHarness(
        User $currentUser,
        array $emailsById = [],
        array $groupFoldersById = [],
        array $usersById = [],
        ?callable $updateRowCountResolver = null,
        ?callable $onSaveEntity = null,
        ?callable $checkEntityRead = null,
        ?callable $checkEntityEdit = null,
        ?callable $onGroupFolderApply = null,
        bool $simulateCiPadSpace = false,
    ): array {
        $lookupByCollation = static function (array $map, string $id) use ($simulateCiPadSpace): mixed {
            if (array_key_exists($id, $map)) {
                return $map[$id];
            }

            if (!$simulateCiPadSpace) {
                return null;
            }

            $normalizeUca = static function (string $value): string {
                $stripped = preg_replace('/[\x00-\x08\x0E-\x1F\x7F]/', '', $value) ?? $value;

                return mb_strtolower(rtrim($stripped, ' '), 'UTF-8');
            };

            $needle = $normalizeUca($id);

            foreach ($map as $key => $value) {
                if ($normalizeUca((string) $key) === $needle) {
                    return $value;
                }
            }

            return null;
        };
        $state = [
            'executedQueries' => [],
            'selectQueries' => [],
            'updateQueries' => [],
            'emailBatchWhereCalls' => [],
            'emailGetByIdCalls' => [],
            'groupFolderBatchWhereCalls' => [],
            'groupFolderGetByIdCalls' => [],
            'userGetByIdCalls' => [],
            'savedEmailIds' => [],
            'appliedGroupFolders' => [],
            'webSocketCalls' => [],
            'debugLogs' => [],
            'notificationFindOneCalls' => 0,
        ];

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$state, $emailsById, $updateRowCountResolver, $lookupByCollation): PDOStatement {
                $state['executedQueries'][] = $query;

                if ($query instanceof Select) {
                    $state['selectQueries'][] = $query;

                    $where = $query->getRaw()['whereClause'] ?? [];
                    $idFilter = self::findWhereValue($where, Attribute::ID);
                    $rows = [];
                    $seen = [];

                    $idsToCheck = is_array($idFilter)
                        ? $idFilter
                        : (is_string($idFilter) || is_int($idFilter) ? [$idFilter] : []);

                    foreach ($idsToCheck as $id) {
                        $idStr = (string) $id;
                        $email = $lookupByCollation($emailsById, $idStr);

                        if ($email instanceof Email && !isset($seen["\0" . $email->getId()])) {
                            $seen["\0" . $email->getId()] = true;
                            $rows[] = [
                                Attribute::ID => $email->getId(),
                                'groupFolderId' => $email->getGroupFolder()?->getId(),
                            ];
                        }
                    }

                    return $this->createStatementFromRows($rows);
                }

                if ($query instanceof Update) {
                    $state['updateQueries'][] = $query;
                }

                $sth = $this->createMock(PDOStatement::class);
                $rowCount = $updateRowCountResolver !== null ? $updateRowCountResolver($query) : 1;
                $sth->method('rowCount')->willReturn($rowCount);

                return $sth;
            }
        );

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getById')->willReturnCallback(
            static function (string $id) use (&$state, $emailsById, $lookupByCollation): ?Email {
                $state['emailGetByIdCalls'][] = $id;
                $found = $lookupByCollation($emailsById, $id);

                return $found instanceof Email ? $found : null;
            }
        );
        $emailRepo->method('where')->willReturnCallback(
            function (mixed $where) use (&$state, $emailsById, $lookupByCollation): RDBSelectBuilder {
                $state['emailBatchWhereCalls'][] = $where;

                $items = [];
                $seen = [];

                if (is_array($where) && isset($where[Attribute::ID]) && is_array($where[Attribute::ID])) {
                    foreach ($where[Attribute::ID] as $id) {
                        $idStr = (string) $id;
                        $found = $lookupByCollation($emailsById, $idStr);

                        if ($found instanceof Email && !isset($seen["\0" . $found->getId()])) {
                            $seen["\0" . $found->getId()] = true;
                            $items[] = $found;
                        }
                    }
                }

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection($items, Email::ENTITY_TYPE));

                return $builder;
            }
        );

        $groupFolderRepo = $this->createMock(RDBRepository::class);
        $groupFolderRepo->method('getById')->willReturnCallback(
            static function (string $id) use (&$state, $groupFoldersById, $lookupByCollation): ?GroupEmailFolder {
                $state['groupFolderGetByIdCalls'][] = $id;
                $found = $lookupByCollation($groupFoldersById, $id);

                return $found instanceof GroupEmailFolder ? $found : null;
            }
        );
        $groupFolderRepo->method('where')->willReturnCallback(
            function (mixed $where) use (&$state, $groupFoldersById, $lookupByCollation): RDBSelectBuilder {
                $state['groupFolderBatchWhereCalls'][] = $where;

                $items = [];
                $seen = [];

                if (is_array($where) && isset($where[Attribute::ID]) && is_array($where[Attribute::ID])) {
                    foreach ($where[Attribute::ID] as $id) {
                        $idStr = (string) $id;
                        $found = $lookupByCollation($groupFoldersById, $idStr);

                        if ($found instanceof GroupEmailFolder && !isset($seen["\0" . $found->getId()])) {
                            $seen["\0" . $found->getId()] = true;
                            $items[] = $found;
                        }
                    }
                }

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection($items, GroupEmailFolder::ENTITY_TYPE));

                return $builder;
            }
        );

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturnCallback(
            static function (string $id) use (&$state, $usersById): ?User {
                $state['userGetByIdCalls'][] = $id;

                return $usersById[$id] ?? null;
            }
        );

        $notificationRepo = $this->createMock(RDBRepository::class);
        $notificationRepo->method('where')->willReturnCallback(
            function () use (&$state): RDBSelectBuilder {
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('findOne')->willReturnCallback(
                    static function () use (&$state): ?Notification {
                        $state['notificationFindOneCalls']++;

                        return null;
                    }
                );

                return $builder;
            }
        );

        $emailFolderRepo = $this->createMock(RDBRepository::class);
        $emailFolderRepo->method('where')->willReturnCallback(
            function (mixed $where): RDBSelectBuilder {
                $builder = $this->createMock(RDBSelectBuilder::class);
                $folderId = is_array($where) ? ($where['id'] ?? null) : null;
                $folder = is_string($folderId) && $folderId !== '' ? $this->createMock(EmailFolder::class) : null;
                $builder->method('findOne')->willReturn($folder);

                return $builder;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturnCallback(
            static fn (): QueryBuilder => new QueryBuilder()
        );
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            static function (string $className) use (
                $emailRepo,
                $emailFolderRepo,
                $groupFolderRepo,
                $userRepo,
                $notificationRepo,
            ): RDBRepository {
                return match ($className) {
                    Email::class => $emailRepo,
                    EmailFolder::class => $emailFolderRepo,
                    GroupEmailFolder::class => $groupFolderRepo,
                    User::class => $userRepo,
                    Notification::class => $notificationRepo,
                    default => throw new RuntimeException("Unexpected repo class: $className"),
                };
            }
        );
        $entityManager->method('getEntityById')->willReturnCallback(
            static function (string $entityType, string $id) use (&$state, $groupFoldersById): ?Entity {
                if ($entityType === GroupEmailFolder::ENTITY_TYPE) {
                    $state['groupFolderGetByIdCalls'][] = $id;

                    return $groupFoldersById[$id] ?? null;
                }

                return null;
            }
        );
        $entityManager->method('saveEntity')->willReturnCallback(
            static function (Entity $entity) use (&$state, $onSaveEntity): void {
                if ($entity instanceof Email) {
                    if ($onSaveEntity !== null) {
                        $onSaveEntity($entity);
                    }

                    $state['savedEmailIds'][] = $entity->getId();
                }
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('checkAdmin')->willReturn(true);
        $aclManager->method('checkReadAll')->willReturn(true);
        $aclManager->method('checkEntityRead')->willReturnCallback(
            static fn (User $u, Entity $e): bool => $checkEntityRead !== null ? $checkEntityRead($u, $e) : true
        );
        $aclManager->method('checkEntityEdit')->willReturnCallback(
            static fn (User $u, Entity $e): bool => $checkEntityEdit !== null ? $checkEntityEdit($u, $e) : true
        );

        $log = $this->createMock(Log::class);
        $log->method('debug')->willReturnCallback(
            static function (string $msg) use (&$state): void {
                $state['debugLogs'][] = $msg;
            }
        );

        $webSocketSubmission = $this->createMock(WebSocketSubmission::class);
        $webSocketSubmission->method('submit')->willReturnCallback(
            static function (string $topic, string $userId) use (&$state): void {
                $state['webSocketCalls'][] = [$topic, $userId];
            }
        );

        $groupFolderApplier = $this->createMock(GroupFolderApplier::class);
        $groupFolderApplier->method('apply')->willReturnCallback(
            static function (Email $email, GroupEmailFolder|FieldLink $folder) use (&$state, $onGroupFolderApply): bool {
                $state['appliedGroupFolders'][] = [$email->getId(), $folder->getId()];

                return $onGroupFolderApply !== null ? $onGroupFolderApply($email, $folder) : true;
            }
        );

        $service = new InboxService(
            $currentUser,
            $entityManager,
            $aclManager,
            $log,
            $this->createMock(SelectBuilderFactory::class),
            $webSocketSubmission,
            $groupFolderApplier,
        );

        return [
            'service' => $service,
            'state' => &$state,
        ];
    }

    public function testMoveToFolderIdListWithCountPersonalAndInboxTargetBatchesAndHandlesGroupMoveOut(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $gfAllowed = $this->createMock(GroupEmailFolder::class);
        $gfAllowed->method('getId')->willReturn('gf-allowed');

        $gfDenied = $this->createMock(GroupEmailFolder::class);
        $gfDenied->method('getId')->willReturn('gf-denied');

        $mutations = [];
        $emails = [
            'p1' => $this->createBulkEmailMock('p1', null, $mutations),
            '321' => $this->createBulkEmailMock('321', null, $mutations),
            'g-ok' => $this->createBulkEmailMock('g-ok', 'gf-allowed', $mutations),
            'g-orphan-ok' => $this->createBulkEmailMock('g-orphan-ok', 'gf-deleted', $mutations),
            'g-no-folder-read' => $this->createBulkEmailMock('g-no-folder-read', 'gf-denied', $mutations),
            'g-no-edit' => $this->createBulkEmailMock('g-no-edit', 'gf-allowed', $mutations),
            'g-throw' => $this->createBulkEmailMock('g-throw', 'gf-allowed', $mutations),
        ];

        $harness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: $emails,
            groupFoldersById: [
                'gf-allowed' => $gfAllowed,
                'gf-denied' => $gfDenied,
            ],
            onSaveEntity: static function (Email $email): void {
                if ($email->getId() === 'g-throw') {
                    throw new RuntimeException('Save error');
                }
            },
            checkEntityRead: static fn (User $u, Entity $e): bool => $e->getId() !== 'gf-denied',
            checkEntityEdit: static fn (User $u, Entity $e): bool => $e->getId() !== 'g-no-edit',
        );

        // Move to INBOX (must normalize to folderId = null).
        $movedCount = $harness['service']->moveToFolderIdListWithCount(
            ['p1', 'missing-1', '321', 'g-ok', 'g-orphan-ok', 'g-no-folder-read', 'g-no-edit', 'g-throw'],
            Folder::INBOX,
        );
        $state = $harness['state'];

        $this->assertSame(4, $movedCount);
        $this->assertSame([], $state['emailGetByIdCalls']);
        $this->assertSame([], $state['groupFolderGetByIdCalls']);
        $this->assertCount(1, $state['emailBatchWhereCalls']);
        $this->assertCount(1, $state['groupFolderBatchWhereCalls']);
        $this->assertSame(['g-ok', 'g-orphan-ok'], $state['savedEmailIds']);
        $this->assertArrayHasKey('g-ok', $mutations);
        $this->assertArrayHasKey('g-orphan-ok', $mutations);
        $this->assertSame(['groupFolderId' => null, 'groupStatusFolder' => null], $mutations['g-ok']);
        $this->assertSame(['groupFolderId' => null, 'groupStatusFolder' => null], $mutations['g-orphan-ok']);

        // email_user updated for personal + succeeded group move-out IDs ONLY.
        $this->assertGreaterThanOrEqual(1, count($state['updateQueries']));
        $this->assertLessThanOrEqual(2, count($state['updateQueries']));

        $updatedIds = [];
        $mysql = $this->createMysqlComposer();
        $pgsql = $this->createPostgresqlComposer();

        foreach ($state['updateQueries'] as $update) {
            $chunk = self::findWhereValue($update->getRaw()['whereClause'] ?? [], 'emailId');
            $this->assertIsArray($chunk);

            foreach ($chunk as $id) {
                $updatedIds[] = $id;
            }

            $mysqlSql = $mysql->compose($update);
            $pgsqlSql = $pgsql->compose($update);
            $this->assertStringContainsString("UPDATE `email_user` SET email_user.folder_id = NULL, email_user.in_trash = 0, email_user.in_archive = 0 WHERE email_user.deleted = 0 AND email_user.user_id = 'user-1'", $mysqlSql);
            $this->assertStringContainsString('UPDATE "email_user" SET "folder_id" = NULL, "in_trash" = false, "in_archive" = false WHERE "email_user"."deleted" = false AND "email_user"."user_id" = \'user-1\'', $pgsqlSql);
        }

        $this->assertSame(['p1', '321', 'g-ok', 'g-orphan-ok'], $updatedIds);

        // Personal folder target with all-personal emails batches Email ACL fetch and skips GroupEmailFolder fetch.
        $personalHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: [
                'p1' => $this->createBulkEmailMock('p1'),
                'p2' => $this->createBulkEmailMock('p2'),
            ],
        );
        $this->assertSame(2, $personalHarness['service']->moveToFolderIdListWithCount(['p1', 'p2'], 'pf-custom'));
        $this->assertCount(1, $personalHarness['state']['emailBatchWhereCalls']);
        $this->assertSame([], $personalHarness['state']['groupFolderBatchWhereCalls']);
        $this->assertCount(1, $personalHarness['state']['updateQueries']);
        $this->assertStringContainsString("SET email_user.folder_id = 'pf-custom', email_user.in_trash = 0, email_user.in_archive = 0", $mysql->compose($personalHarness['state']['updateQueries'][0]));
        $this->assertStringContainsString('SET "folder_id" = \'pf-custom\', "in_trash" = false, "in_archive" = false', $pgsql->compose($personalHarness['state']['updateQueries'][0]));

        // Empty list does 0 email queries; missing explicit userId throws NotFound; valid explicit userId is fetched ONCE.
        $otherUser = $this->createMock(User::class);
        $otherUser->method('getId')->willReturn('user-other');

        $explicitHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: [
                'p1' => $this->createBulkEmailMock('p1'),
                'p2' => $this->createBulkEmailMock('p2'),
            ],
            usersById: ['user-other' => $otherUser],
        );
        $this->assertSame(0, $explicitHarness['service']->moveToFolderIdListWithCount([], 'pf-custom'));
        $this->assertSame([], $explicitHarness['state']['executedQueries']);

        try {
            $explicitHarness['service']->moveToFolderIdListWithCount(['p1'], 'pf-custom', 'missing-user');
            $this->fail('Expected NotFound for missing user.');
        } catch (NotFound) {
            $this->assertSame(['missing-user'], $explicitHarness['state']['userGetByIdCalls']);
        }

        $this->assertSame(2, $explicitHarness['service']->moveToFolderIdListWithCount(['p1', 'p2'], 'pf-custom', 'user-other'));
        $this->assertSame(['missing-user', 'user-other'], $explicitHarness['state']['userGetByIdCalls']);
        $this->assertCount(1, $explicitHarness['state']['updateQueries']);
        $this->assertStringContainsString("email_user.user_id = 'user-other'", $mysql->compose($explicitHarness['state']['updateQueries'][0]));
    }

    public function testMoveToFolderIdListWithCountArchiveTargetChecksReadAclAndBatchesPersonalEmails(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $gfAllowed = $this->createMock(GroupEmailFolder::class);
        $gfAllowed->method('getId')->willReturn('gf-allowed');

        $gfDenied = $this->createMock(GroupEmailFolder::class);
        $gfDenied->method('getId')->willReturn('gf-denied');

        $mutations = [];
        $emails = [
            'p-ok' => $this->createBulkEmailMock('p-ok', null, $mutations),
            'p-no-read' => $this->createBulkEmailMock('p-no-read', null, $mutations),
            '999' => $this->createBulkEmailMock('999', null, $mutations),
            'g-ok' => $this->createBulkEmailMock('g-ok', 'gf-allowed', $mutations),
            'g-orphan-ok' => $this->createBulkEmailMock('g-orphan-ok', 'gf-deleted', $mutations),
            'g-no-folder-read' => $this->createBulkEmailMock('g-no-folder-read', 'gf-denied', $mutations),
            'g-no-read' => $this->createBulkEmailMock('g-no-read', 'gf-allowed', $mutations),
            'g-no-edit' => $this->createBulkEmailMock('g-no-edit', 'gf-allowed', $mutations),
            'g-throw' => $this->createBulkEmailMock('g-throw', 'gf-allowed', $mutations),
        ];

        $harness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: $emails,
            groupFoldersById: [
                'gf-allowed' => $gfAllowed,
                'gf-denied' => $gfDenied,
            ],
            onSaveEntity: static function (Email $email): void {
                if ($email->getId() === 'g-throw') {
                    throw new RuntimeException('Archive save failed');
                }
            },
            checkEntityRead: static fn (User $u, Entity $e): bool => !in_array($e->getId(), ['p-no-read', 'g-no-read', 'gf-denied'], true),
            checkEntityEdit: static fn (User $u, Entity $e): bool => $e->getId() !== 'g-no-edit',
        );

        $archivedCount = $harness['service']->moveToFolderIdListWithCount(
            ['p-ok', 'p-no-read', 'missing-1', '999', 'g-ok', 'g-orphan-ok', 'g-no-folder-read', 'g-no-read', 'g-no-edit', 'g-throw'],
            Folder::ARCHIVE,
        );
        $state = $harness['state'];

        $this->assertSame(4, $archivedCount);
        $this->assertSame([], $state['emailGetByIdCalls']);
        $this->assertSame([], $state['groupFolderGetByIdCalls']);
        $this->assertCount(1, $state['emailBatchWhereCalls']);
        $this->assertCount(1, $state['groupFolderBatchWhereCalls']);
        $this->assertSame(['g-ok', 'g-orphan-ok'], $state['savedEmailIds']);
        $this->assertSame(Email::GROUP_STATUS_FOLDER_ARCHIVE, $mutations['g-ok']['groupStatusFolder'] ?? null);
        $this->assertSame(Email::GROUP_STATUS_FOLDER_ARCHIVE, $mutations['g-orphan-ok']['groupStatusFolder'] ?? null);

        // 1 batched UPDATE email_user ONLY for permitted personal emails ['p-ok', '999'] (NOT group emails!).
        $this->assertCount(1, $state['updateQueries']);

        $mysql = $this->createMysqlComposer();
        $pgsql = $this->createPostgresqlComposer();
        $this->assertStringContainsString("UPDATE `email_user` SET email_user.folder_id = NULL, email_user.in_archive = 1, email_user.in_trash = 0 WHERE email_user.deleted = 0 AND email_user.user_id = 'user-1' AND email_user.email_id IN ('p-ok','999')", $mysql->compose($state['updateQueries'][0]));
        $this->assertStringContainsString('UPDATE "email_user" SET "folder_id" = NULL, "in_archive" = true, "in_trash" = false WHERE "email_user"."deleted" = false AND "email_user"."user_id" = \'user-1\' AND "email_user"."email_id" IN (\'p-ok\',\'999\')', $pgsql->compose($state['updateQueries'][0]));
    }

    public function testMoveToFolderIdListWithCountGroupTargetLoadsTargetOnceAndBatchesEmailUserUpdate(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $gfTarget = $this->createMock(GroupEmailFolder::class);
        $gfTarget->method('getId')->willReturn('gf-target');

        $gfOther = $this->createMock(GroupEmailFolder::class);
        $gfOther->method('getId')->willReturn('gf-other');

        $gfDenied = $this->createMock(GroupEmailFolder::class);
        $gfDenied->method('getId')->willReturn('gf-denied');

        // Case 1: Missing target group folder -> 1 lookup, 0 email queries, 0 updates.
        $missingTargetHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: ['p1' => $this->createBulkEmailMock('p1')],
            groupFoldersById: [],
        );
        $this->assertSame(0, $missingTargetHarness['service']->moveToFolderIdListWithCount(['p1', 'p2'], 'group:gf-missing'));
        $this->assertSame(['gf-missing'], $missingTargetHarness['state']['groupFolderGetByIdCalls']);
        $this->assertSame([], $missingTargetHarness['state']['emailBatchWhereCalls']);
        $this->assertSame([], $missingTargetHarness['state']['emailGetByIdCalls']);
        $this->assertSame([], $missingTargetHarness['state']['updateQueries']);
        $this->assertCount(1, $missingTargetHarness['state']['debugLogs']);

        // Case 2: Forbidden target group folder -> 1 lookup, 0 email queries, 0 updates.
        $forbiddenTargetHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: ['p1' => $this->createBulkEmailMock('p1')],
            groupFoldersById: ['gf-target' => $gfTarget],
            checkEntityRead: static fn (): bool => false,
        );
        $this->assertSame(0, $forbiddenTargetHarness['service']->moveToFolderIdListWithCount(['p1', 'p2'], 'group:gf-target'));
        $this->assertSame(['gf-target'], $forbiddenTargetHarness['state']['groupFolderGetByIdCalls']);
        $this->assertSame([], $forbiddenTargetHarness['state']['emailBatchWhereCalls']);
        $this->assertSame([], $forbiddenTargetHarness['state']['updateQueries']);
        $this->assertCount(1, $forbiddenTargetHarness['state']['debugLogs']);

        // Case 3: Permitted target group folder with mixed batch.
        $mutations = [];
        $emails = [
            'p-ok' => $this->createBulkEmailMock('p-ok', null, $mutations),
            'p-no-edit' => $this->createBulkEmailMock('p-no-edit', null, $mutations),
            'g-other-ok' => $this->createBulkEmailMock('g-other-ok', 'gf-other', $mutations),
            'g-same-ok' => $this->createBulkEmailMock('g-same-ok', 'gf-target', $mutations),
            'g-forb-cur' => $this->createBulkEmailMock('g-forb-cur', 'gf-denied', $mutations),
            'p-throw' => $this->createBulkEmailMock('p-throw', null, $mutations),
        ];

        $harness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: $emails,
            groupFoldersById: [
                'gf-target' => $gfTarget,
                'gf-other' => $gfOther,
                'gf-denied' => $gfDenied,
            ],
            onSaveEntity: static function (Email $email): void {
                if ($email->getId() === 'p-throw') {
                    throw new RuntimeException('Save error');
                }
            },
            checkEntityRead: static fn (User $u, Entity $e): bool => $e->getId() !== 'gf-denied',
            checkEntityEdit: static fn (User $u, Entity $e): bool => $e->getId() !== 'p-no-edit',
        );

        $movedGroupCount = $harness['service']->moveToFolderIdListWithCount(
            ['p-ok', 'p-no-edit', 'missing-1', 'g-other-ok', 'g-same-ok', 'g-forb-cur', 'p-throw'],
            'group:gf-target',
        );
        $state = $harness['state'];

        // Target group folder loaded ONCE via getById; emails & other current folders batch-fetched ONCE.
        $this->assertSame(3, $movedGroupCount);
        $this->assertSame(['gf-target'], $state['groupFolderGetByIdCalls']);
        $this->assertSame([], $state['emailGetByIdCalls']);
        $this->assertCount(1, $state['emailBatchWhereCalls']);
        $this->assertCount(1, $state['groupFolderBatchWhereCalls']);
        $this->assertSame(['p-ok', 'g-other-ok', 'g-same-ok'], $state['savedEmailIds']);
        $this->assertSame([
            ['p-ok', 'gf-target'],
            ['g-other-ok', 'gf-target'],
            ['g-same-ok', 'gf-target'],
            ['p-throw', 'gf-target'],
        ], $state['appliedGroupFolders']);
        $this->assertArrayHasKey('p-ok', $mutations);
        $this->assertSame(['groupFolderId' => 'gf-target', 'groupStatusFolder' => null], $mutations['p-ok']);

        // 1 batched UPDATE email_user matching retrieveFromArchive() fields: folder_id = NULL, in_archive = false.
        $this->assertCount(1, $state['updateQueries']);

        $mysql = $this->createMysqlComposer();
        $pgsql = $this->createPostgresqlComposer();
        $this->assertStringContainsString("UPDATE `email_user` SET email_user.folder_id = NULL, email_user.in_archive = 0 WHERE email_user.deleted = 0 AND email_user.user_id = 'user-1' AND email_user.email_id IN ('p-ok','g-other-ok','g-same-ok')", $mysql->compose($state['updateQueries'][0]));
        $this->assertStringContainsString('UPDATE "email_user" SET "folder_id" = NULL, "in_archive" = false WHERE "email_user"."deleted" = false AND "email_user"."user_id" = \'user-1\' AND "email_user"."email_id" IN (\'p-ok\',\'g-other-ok\',\'g-same-ok\')', $pgsql->compose($state['updateQueries'][0]));
    }

    public function testFullEmailHydrationProcessesBounded100ChunksAndCachesGroupFoldersAcrossChunks(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-mem');

        $gfShared = $this->createMock(GroupEmailFolder::class);
        $gfShared->method('getId')->willReturn('gf-shared');

        $ids = [];
        $emails = [];
        $mutations = [];

        // 250 emails across 3 bounded hydration chunks (100 + 100 + 50):
        // - Index 1, 101, 201 belong to 'gf-shared' (must be fetched ONCE across all 3 chunks)
        // - Index 2, 102 belong to missing 'gf-orphan' (negative-cached, fetched ONCE)
        // - Remaining 245 are personal emails (1 batched UPDATE email_user at end)
        for ($i = 1; $i <= 250; $i++) {
            $id = 'e-' . $i;
            $ids[] = $id;
            $folderId = match ($i) {
                1, 101, 201 => 'gf-shared',
                2, 102 => 'gf-orphan',
                default => null,
            };
            $emails[$id] = $this->createBulkEmailMock($id, $folderId, $mutations);
        }

        $timeline = [];

        $harness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: $emails,
            groupFoldersById: ['gf-shared' => $gfShared],
            onSaveEntity: static function (Email $email) use (&$timeline): void {
                $timeline[] = 'save:' . $email->getId();
            },
        );

        $this->assertSame(250, $harness['service']->moveToFolderIdListWithCount($ids, Folder::ARCHIVE));
        $state = $harness['state'];

        // Strictly 3 bounded full-Email hydration chunks: 100, 100, 50.
        $chunkSizes = array_map(
            static fn (array $where): int => count($where[Attribute::ID] ?? []),
            $state['emailBatchWhereCalls'],
        );
        $this->assertSame([100, 100, 50], $chunkSizes);

        // Both 'gf-shared' and missing 'gf-orphan' fetched ONCE in chunk 1, cached across chunks 2 & 3.
        $this->assertCount(1, $state['groupFolderBatchWhereCalls']);
        $this->assertSame(['gf-shared', 'gf-orphan'], $state['groupFolderBatchWhereCalls'][0][Attribute::ID]);

        // All 5 group-folder emails saved in order; 245 personal emails updated in 1 batched UPDATE.
        $this->assertSame(['e-1', 'e-2', 'e-101', 'e-102', 'e-201'], $state['savedEmailIds']);
        $this->assertCount(1, $state['updateQueries']);
        $this->assertSame(['save:e-1', 'save:e-2', 'save:e-101', 'save:e-102', 'save:e-201'], $timeline);
    }

    public function testMoveToFolderIdListWithCountReturnsExactCountForPersonalInboxArchiveAndGroupTargets(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $gfAllowed = $this->createMock(GroupEmailFolder::class);
        $gfAllowed->method('getId')->willReturn('gf-allowed');

        $gfTarget = $this->createMock(GroupEmailFolder::class);
        $gfTarget->method('getId')->willReturn('gf-target');

        $gfDenied = $this->createMock(GroupEmailFolder::class);
        $gfDenied->method('getId')->willReturn('gf-denied');

        // 1. Empty list -> 0; missing explicit userId throws NotFound.
        $emptyHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: ['p1' => $this->createBulkEmailMock('p1')],
        );
        $this->assertSame(0, $emptyHarness['service']->moveToFolderIdListWithCount([], Folder::INBOX));
        $this->assertSame(0, $emptyHarness['service']->moveToFolderIdListWithCount(['', ''], 'pf-1'));
        $this->assertSame([], $emptyHarness['state']['executedQueries']);

        try {
            $emptyHarness['service']->moveToFolderIdListWithCount(['p1'], 'pf-1', 'missing-user');
            $this->fail('Expected NotFound for missing user.');
        } catch (NotFound) {
            $this->assertSame(['missing-user'], $emptyHarness['state']['userGetByIdCalls']);
        }

        // 2. Personal / INBOX target: 2 personal ('p1', '321') + 2 succeeded group move-outs ('g-ok', 'g-orphan-ok') = 4.
        //    Excluded: 'missing-1', duplicate 'p1', 'g-no-folder-read', 'g-no-edit', 'g-throw'.
        $personalHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: [
                'p1' => $this->createBulkEmailMock('p1'),
                '321' => $this->createBulkEmailMock('321'),
                'g-ok' => $this->createBulkEmailMock('g-ok', 'gf-allowed'),
                'g-orphan-ok' => $this->createBulkEmailMock('g-orphan-ok', 'gf-deleted'),
                'g-no-folder-read' => $this->createBulkEmailMock('g-no-folder-read', 'gf-denied'),
                'g-no-edit' => $this->createBulkEmailMock('g-no-edit', 'gf-allowed'),
                'g-throw' => $this->createBulkEmailMock('g-throw', 'gf-allowed'),
            ],
            groupFoldersById: [
                'gf-allowed' => $gfAllowed,
                'gf-denied' => $gfDenied,
            ],
            onSaveEntity: static function (Email $email): void {
                if ($email->getId() === 'g-throw') {
                    throw new RuntimeException('Save failure');
                }
            },
            checkEntityRead: static fn (User $u, Entity $e): bool => $e->getId() !== 'gf-denied',
            checkEntityEdit: static fn (User $u, Entity $e): bool => $e->getId() !== 'g-no-edit',
        );

        $personalCount = $personalHarness['service']->moveToFolderIdListWithCount(
            ['p1', 'p1', 'missing-1', '321', 'g-ok', 'g-orphan-ok', 'g-no-folder-read', 'g-no-edit', 'g-throw'],
            Folder::INBOX,
            'user-1',
        );
        $this->assertSame(4, $personalCount);

        // 3. Archive target: 2 permitted personal ('p-ok', '999') + 2 saved group ('g-ok', 'g-orphan-ok') = 4.
        //    Excluded: 'p-no-read', 'missing-1', 'g-no-folder-read', 'g-no-read', 'g-no-edit', 'g-throw'.
        $archiveHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: [
                'p-ok' => $this->createBulkEmailMock('p-ok'),
                'p-no-read' => $this->createBulkEmailMock('p-no-read'),
                '999' => $this->createBulkEmailMock('999'),
                'g-ok' => $this->createBulkEmailMock('g-ok', 'gf-allowed'),
                'g-orphan-ok' => $this->createBulkEmailMock('g-orphan-ok', 'gf-deleted'),
                'g-no-folder-read' => $this->createBulkEmailMock('g-no-folder-read', 'gf-denied'),
                'g-no-read' => $this->createBulkEmailMock('g-no-read', 'gf-allowed'),
                'g-no-edit' => $this->createBulkEmailMock('g-no-edit', 'gf-allowed'),
                'g-throw' => $this->createBulkEmailMock('g-throw', 'gf-allowed'),
            ],
            groupFoldersById: [
                'gf-allowed' => $gfAllowed,
                'gf-denied' => $gfDenied,
            ],
            onSaveEntity: static function (Email $email): void {
                if ($email->getId() === 'g-throw') {
                    throw new RuntimeException('Archive save failed');
                }
            },
            checkEntityRead: static fn (User $u, Entity $e): bool => !in_array($e->getId(), ['p-no-read', 'g-no-read', 'gf-denied'], true),
            checkEntityEdit: static fn (User $u, Entity $e): bool => $e->getId() !== 'g-no-edit',
        );

        $archiveCount = $archiveHarness['service']->moveToFolderIdListWithCount(
            ['p-ok', 'p-no-read', 'missing-1', '999', 'g-ok', 'g-orphan-ok', 'g-no-folder-read', 'g-no-read', 'g-no-edit', 'g-throw'],
            Folder::ARCHIVE,
            'user-1',
        );
        $this->assertSame(4, $archiveCount);

        // 4. Group target: missing target -> 0; forbidden target -> 0; valid target -> exact succeeded count (3).
        $missingGroupHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: ['p1' => $this->createBulkEmailMock('p1')],
            groupFoldersById: [],
        );
        $this->assertSame(0, $missingGroupHarness['service']->moveToFolderIdListWithCount(['p1'], 'group:gf-missing'));

        $forbiddenGroupHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: ['p1' => $this->createBulkEmailMock('p1')],
            groupFoldersById: ['gf-target' => $gfTarget],
            checkEntityRead: static fn (): bool => false,
        );
        $this->assertSame(0, $forbiddenGroupHarness['service']->moveToFolderIdListWithCount(['p1'], 'group:gf-target'));

        $groupHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: [
                'p-ok' => $this->createBulkEmailMock('p-ok'),
                'p-no-edit' => $this->createBulkEmailMock('p-no-edit'),
                'g-other-ok' => $this->createBulkEmailMock('g-other-ok', 'gf-allowed'),
                'g-same-ok' => $this->createBulkEmailMock('g-same-ok', 'gf-target'),
                'g-forb-cur' => $this->createBulkEmailMock('g-forb-cur', 'gf-denied'),
                'p-throw' => $this->createBulkEmailMock('p-throw'),
            ],
            groupFoldersById: [
                'gf-target' => $gfTarget,
                'gf-allowed' => $gfAllowed,
                'gf-denied' => $gfDenied,
            ],
            onSaveEntity: static function (Email $email): void {
                if ($email->getId() === 'p-throw') {
                    throw new RuntimeException('Save error');
                }
            },
            checkEntityRead: static fn (User $u, Entity $e): bool => $e->getId() !== 'gf-denied',
            checkEntityEdit: static fn (User $u, Entity $e): bool => $e->getId() !== 'p-no-edit',
        );

        $groupCount = $groupHarness['service']->moveToFolderIdListWithCount(
            ['p-ok', 'p-no-edit', 'missing-1', 'g-other-ok', 'g-same-ok', 'g-forb-cur', 'p-throw'],
            'group:gf-target',
            'user-1',
        );
        $this->assertSame(3, $groupCount);
    }

    public function testBulkMoveEnforcesGroupFolderAclAndCollationFallbackUnderMariaDbCiPadSpace(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $gfDenied = $this->createMock(GroupEmailFolder::class);
        $gfDenied->method('getId')->willReturn('gf-denied');

        $gfAllowed = $this->createMock(GroupEmailFolder::class);
        $gfAllowed->method('getId')->willReturn('gf-allowed');

        $gfTarget = $this->createMock(GroupEmailFolder::class);
        $gfTarget->method('getId')->willReturn('gf-target');

        $checkRead = static fn (User $u, Entity $e): bool => $e->getId() !== 'gf-denied';

        // 1. Personal folder move: MUST NOT bypass GroupEmailFolder ACL when FK case/padding differs from PK.
        $personalHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: [
                'e-case' => $this->createBulkEmailMock('e-case', 'GF-DENIED'),
                'e-pad' => $this->createBulkEmailMock('e-pad', 'gf-denied '),
            ],
            groupFoldersById: ['gf-denied' => $gfDenied],
            checkEntityRead: $checkRead,
            checkEntityEdit: static fn (): bool => true,
            simulateCiPadSpace: true,
        );
        $this->assertSame(
            0,
            $personalHarness['service']->moveToFolderIdListWithCount(['e-case', 'e-pad'], 'pf-personal'),
            'Must not bypass restricted GroupEmailFolder read ACL under MariaDB CI/PAD-SPACE on personal move'
        );
        $this->assertSame([], $personalHarness['state']['savedEmailIds']);

        // 2. Archive move: MUST NOT bypass GroupEmailFolder ACL under MariaDB CI/PAD-SPACE.
        $archiveHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: [
                'e-case' => $this->createBulkEmailMock('e-case', 'GF-DENIED'),
                'e-pad' => $this->createBulkEmailMock('e-pad', 'gf-denied '),
            ],
            groupFoldersById: ['gf-denied' => $gfDenied],
            checkEntityRead: $checkRead,
            checkEntityEdit: static fn (): bool => true,
            simulateCiPadSpace: true,
        );
        $this->assertSame(
            0,
            $archiveHarness['service']->moveToFolderIdListWithCount(['e-case', 'e-pad'], Folder::ARCHIVE),
            'Must not bypass restricted GroupEmailFolder read ACL under MariaDB CI/PAD-SPACE on archive move'
        );
        $this->assertSame([], $archiveHarness['state']['savedEmailIds']);

        // 3. Group folder move: MUST NOT bypass current GroupEmailFolder ACL under MariaDB CI/PAD-SPACE.
        $groupHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: [
                'e-case' => $this->createBulkEmailMock('e-case', 'GF-DENIED'),
                'e-pad' => $this->createBulkEmailMock('e-pad', 'gf-denied '),
            ],
            groupFoldersById: [
                'gf-denied' => $gfDenied,
                'gf-target' => $gfTarget,
            ],
            checkEntityRead: $checkRead,
            checkEntityEdit: static fn (): bool => true,
            simulateCiPadSpace: true,
        );
        $this->assertSame(
            0,
            $groupHarness['service']->moveToFolderIdListWithCount(['e-case', 'e-pad'], 'group:gf-target'),
            'Must not bypass restricted GroupEmailFolder read ACL under MariaDB CI/PAD-SPACE on group move'
        );
        $this->assertSame([], $groupHarness['state']['savedEmailIds']);

        // 4. Case/padding-variant Email IDs and readable GroupEmailFolder IDs must NOT be silently dropped.
        $allowedMutations = [];
        $allowedHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: [
                'e-allow' => $this->createBulkEmailMock('e-allow', 'GF-ALLOWED', $allowedMutations),
                'e-pers' => $this->createBulkEmailMock('e-pers', null, $allowedMutations),
            ],
            groupFoldersById: ['gf-allowed' => $gfAllowed],
            checkEntityRead: $checkRead,
            checkEntityEdit: static fn (): bool => true,
            simulateCiPadSpace: true,
        );
        $this->assertSame(
            2,
            $allowedHarness['service']->moveToFolderIdListWithCount(['E-ALLOW', 'e-pers '], 'pf-personal'),
            'Case/padding-variant Email IDs must resolve via DB-native fallback instead of being dropped'
        );
        $this->assertSame(['e-allow'], $allowedHarness['state']['savedEmailIds']);

        // 5. UCA-ignorable ASCII control byte in same chunk as canonical 'gf-denied' must NOT bypass ACL!
        $ucaControlHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: [
                'e-exact-denied' => $this->createBulkEmailMock('e-exact-denied', 'gf-denied'),
                'e-ctrl-denied' => $this->createBulkEmailMock('e-ctrl-denied', "gf-denied\x01"),
            ],
            groupFoldersById: ['gf-denied' => $gfDenied],
            checkEntityRead: $checkRead,
            checkEntityEdit: static fn (): bool => true,
            simulateCiPadSpace: true,
        );
        $this->assertSame(
            0,
            $ucaControlHarness['service']->moveToFolderIdListWithCount(['e-exact-denied', 'e-ctrl-denied'], 'pf-personal'),
            'Must not bypass GroupEmailFolder ACL when UCA-ignorable control byte shares chunk with exact canonical ID'
        );
        $this->assertSame([], $ucaControlHarness['state']['savedEmailIds']);

        // 7. PostgreSQL CS safety: requesting both 'gf-denied' and missing 'GF-DENIED' must NOT cross-contaminate.
        $pgCsHarness = $this->buildBulkHarness(
            currentUser: $user,
            emailsById: [
                'e-existing-denied' => $this->createBulkEmailMock('e-existing-denied', 'gf-denied'),
                'e-orphan-upper' => $this->createBulkEmailMock('e-orphan-upper', 'GF-DENIED'),
            ],
            groupFoldersById: ['gf-denied' => $gfDenied],
            checkEntityRead: $checkRead,
            checkEntityEdit: static fn (): bool => true,
            simulateCiPadSpace: false,
        );
        $this->assertSame(
            1,
            $pgCsHarness['service']->moveToFolderIdListWithCount(['e-existing-denied', 'e-orphan-upper'], 'pf-personal'),
            'On case-sensitive DB, missing GF-DENIED must not be cross-matched to gf-denied'
        );
        $this->assertSame(['e-orphan-upper'], $pgCsHarness['state']['savedEmailIds']);
    }
}
