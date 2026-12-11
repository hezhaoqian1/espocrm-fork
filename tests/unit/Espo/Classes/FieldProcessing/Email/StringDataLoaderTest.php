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

namespace tests\unit\Espo\Classes\FieldProcessing\Email;

use Espo\Classes\FieldProcessing\Email\StringDataLoader;
use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\Defs\AttributeParam;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class StringDataLoaderTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $rawDefsMap = [];
    /** @var array<string, EntityDefs> */
    private array $defsMap = [];
    /** @var OrmDefs&MockObject */
    private OrmDefs $ormDefs;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;
    /** @var PDO&MockObject */
    private PDO $pdo;
    private User $user;
    private StringDataLoader $loader;

    protected function setUp(): void
    {
        $this->rawDefsMap = [
            'Email' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                    'fromString' => ['type' => AttributeType::VARCHAR],
                    'fromEmailAddressId' => ['type' => AttributeType::FOREIGN_ID],
                    'fromEmailAddressName' => ['type' => AttributeType::FOREIGN, 'relation' => 'fromEmailAddress', 'foreign' => 'name'],
                    'personStringData' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'toEmailAddressesIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        AttributeParam::IS_LINK_MULTIPLE_ID_LIST => true,
                    ],
                    'toEmailAddressesNames' => [
                        'type' => AttributeType::JSON_OBJECT,
                        'notStorable' => true,
                    ],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'fromEmailAddress' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => 'EmailAddress',
                        'key' => 'fromEmailAddressId',
                        'foreignKey' => 'id',
                    ],
                    'toEmailAddresses' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'EmailAddress',
                        'relationName' => 'emailEmailAddress',
                        'key' => 'id',
                        'foreignKey' => 'id',
                        'midKeys' => ['emailId', 'emailAddressId'],
                        'conditions' => ['addressType' => 'to'],
                    ],
                ],
            ],
            'EmailAddress' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'lower' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'collection' => [
                    'orderBy' => 'name',
                    'order' => 'asc',
                ],
            ],
            'EntityEmailAddress' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'entityId' => ['type' => AttributeType::FOREIGN_ID],
                    'emailAddressId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'primary' => ['type' => AttributeType::BOOL],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'User' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'isActive' => ['type' => AttributeType::BOOL],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'emailAddresses' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'EmailAddress',
                        'relationName' => 'entityEmailAddress',
                        'midKeys' => ['entityId', 'emailAddressId'],
                        'conditions' => ['entityType' => 'User'],
                    ],
                ],
            ],
            'Contact' => [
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
            'Account' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'NoNameEntity' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ];

        $this->rebuildDefs();

        $this->queryExecutor = $this->createMock(QueryExecutor::class);
        $this->pdo = $this->createMock(PDO::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->entityManager->method('getDefs')->willReturnCallback(fn (): OrmDefs => $this->ormDefs);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $this->entityManager->method('getPDO')->willReturnCallback(fn (): PDO => $this->pdo);

        $this->user = $this->createUser('user1', 'Current User', true);

        $this->loader = new StringDataLoader($this->entityManager, $this->user);
    }

    /**
     * @param array<string, array<string, mixed>> $overrides
     */
    private function rebuildDefs(array $overrides = []): void
    {
        foreach ($overrides as $type => $raw) {
            $this->rawDefsMap[$type] = $raw;
        }

        $this->defsMap = [];
        foreach ($this->rawDefsMap as $type => $raw) {
            $this->defsMap[$type] = EntityDefs::fromRaw($raw, $type);
        }

        $this->ormDefs = $this->createMock(OrmDefs::class);
        $this->ormDefs
            ->method('hasEntity')
            ->willReturnCallback(fn (string $type): bool => isset($this->defsMap[$type]));
        $this->ormDefs
            ->method('getEntity')
            ->willReturnCallback(fn (string $type): EntityDefs => $this->defsMap[$type]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createEmail(
        ?string $id,
        array $values = [],
        bool $isNew = false,
        ?EntityManager $em = null,
    ): Email {
        $defs = [
            'attributes' => $this->rawDefsMap['Email']['attributes'],
            'relations' => $this->rawDefsMap['Email']['relations'],
        ];

        $email = new Email('Email', $defs, $em);

        if ($id !== null) {
            $email->set('id', $id);
        }

        if ($values !== []) {
            $email->set($values);
        }

        if (!$isNew) {
            $email->setAsNotNew();
            $email->setAsFetched();
        }

        return $email;
    }

    private function createUser(?string $id, ?string $name = null, bool $isActive = true): User
    {
        $user = new User(
            'User',
            [
                'attributes' => $this->rawDefsMap['User']['attributes'],
                'relations' => $this->rawDefsMap['User']['relations'],
            ],
            $this->entityManager,
            $this->createMock(OrmHelper::class),
        );

        if ($id !== null) {
            $user->set('id', $id);
            $user->setAsNotNew();
        }

        $user->set('name', $name);
        $user->set('isActive', $isActive);
        $user->setAsFetched();

        return $user;
    }

    private function createEmailAddress(string $id, string $address): EmailAddress
    {
        $ea = new EmailAddress('EmailAddress', [
            'attributes' => $this->rawDefsMap['EmailAddress']['attributes'],
        ]);
        $ea->set('id', $id);
        $ea->set('name', $address);
        $ea->setAsNotNew();
        $ea->setAsFetched();

        return $ea;
    }

    private function createEntityEmailAddressRow(
        string $emailAddressId,
        ?string $entityType,
        ?string $entityId,
    ): Entity {
        $e = new BaseEntity('EntityEmailAddress', [
            'attributes' => $this->rawDefsMap['EntityEmailAddress']['attributes'],
        ]);
        $e->set([
            'emailAddressId' => $emailAddressId,
            'entityType' => $entityType,
            'entityId' => $entityId,
        ]);

        return $e;
    }

    private function createForeignEntity(string $entityType, string $id, ?string $name): Entity
    {
        $e = new BaseEntity($entityType, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $e->set(['id' => $id, 'name' => $name]);
        $e->setAsNotNew();
        $e->setAsFetched();

        return $e;
    }

    private function createNoNameEntity(string $id): Entity
    {
        $e = new BaseEntity('NoNameEntity', [
            'attributes' => $this->rawDefsMap['NoNameEntity']['attributes'],
        ]);
        $e->set(['id' => $id]);
        $e->setAsNotNew();
        $e->setAsFetched();

        return $e;
    }

    /**
     * @param array<int, array{email_address_id: string, entity_type: ?string, entity_id: ?string}> $rows
     * @param ?callable(string): void $onPrepare
     * @param ?callable(array<int, mixed>): void $onExecute
     */
    private function mockRankedEntityEmailAddressPdo(
        array $rows,
        string $driver = 'mysql',
        ?callable $onPrepare = null,
        ?callable $onExecute = null,
    ): void {
        $this->pdo = $this->createMock(PDO::class);
        $this->pdo
            ->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn($driver);

        $stmt = $this->createStatement($rows);
        $stmt->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (array $params) use ($onExecute): bool {
                if ($onExecute !== null) {
                    $onExecute($params);
                }

                return true;
            });

        $this->pdo
            ->expects($this->once())
            ->method('prepare')
            ->willReturnCallback(function (string $sql) use ($stmt, $onPrepare): PDOStatement {
                if ($onPrepare !== null) {
                    $onPrepare($sql);
                }

                return $stmt;
            });
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return PDOStatement&MockObject
     */
    private function createStatement(array $rows): PDOStatement
    {
        $stmt = $this->createMock(PDOStatement::class);
        $index = 0;

        $stmt->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturnCallback(function () use ($rows, &$index): array|false {
                if (!isset($rows[$index])) {
                    return false;
                }

                return $rows[$index++];
            });

        $stmt->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn($rows);

        return $stmt;
    }

    /**
     * @param string[] $emailAddressIds
     */
    private function mockUserEmailAddresses(array $emailAddressIds, ?int $expectedCalls = 1): void
    {
        $entities = array_map(
            fn (string $id): EmailAddress => $this->createEmailAddress($id, $id . '@user.test'),
            $emailAddressIds,
        );

        $relSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relSelectBuilder->method('find')->willReturn(new EntityCollection($entities, 'EmailAddress'));

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('select')->with(['id'])->willReturn($relSelectBuilder);

        $expectation = $expectedCalls === null ? $this->any() : $this->exactly($expectedCalls);

        $this->entityManager
            ->expects($expectation)
            ->method('getRelation')
            ->with($this->user, 'emailAddresses')
            ->willReturn($relation);
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer}
     */
    private function createQueryComposers(): array
    {
        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($this->rawDefsMap);
        $ormMetadata = new OrmMetadata($metadataDataProvider);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            fn (string $value): string => "'" . str_replace("'", "\\'", $value) . "'"
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            function (string $type): Entity {
                $defs = [
                    'attributes' => $this->rawDefsMap[$type]['attributes'] ?? [],
                    'relations' => $this->rawDefsMap[$type]['relations'] ?? [],
                ];

                return new BaseEntity($type, $defs);
            }
        );

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata),
        ];
    }

    public function testImplementsBatchLoader(): void
    {
        $this->assertInstanceOf(BatchLoader::class, $this->loader);
    }

    public function testProcessBatchEmptyListDoesNotQuery(): void
    {
        $this->entityManager->expects($this->never())->method('getRelation');
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->entityManager->expects($this->never())->method('getRepository');
        $this->queryExecutor->expects($this->never())->method('execute');
        $this->pdo->expects($this->never())->method('prepare');

        $this->loader->processBatch([], Params::create());
    }

    public function testUserEmailAddressesAreDeduplicatedPerBatchWithoutStaleCrossCallCache(): void
    {
        $userEmailSets = [
            ['userEa1'],
            ['userEa1', 'userEa2'],
            ['userEa1'],
            ['userEa1', 'userEa2'],
        ];
        $callIdx = 0;

        $this->entityManager
            ->expects($this->exactly(4))
            ->method('getRelation')
            ->with($this->user, 'emailAddresses')
            ->willReturnCallback(function () use (&$callIdx, $userEmailSets): RDBRelation {
                $ids = $userEmailSets[$callIdx++];
                $entities = array_map(
                    fn (string $id): EmailAddress => $this->createEmailAddress($id, $id . '@user.test'),
                    $ids,
                );

                $relSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
                $relSelectBuilder->method('find')->willReturn(new EntityCollection($entities, 'EmailAddress'));

                $relation = $this->createMock(RDBRelation::class);
                $relation->method('select')->with(['id'])->willReturn($relSelectBuilder);

                return $relation;
            });

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                ['__emailId' => 'e3', 'id' => 'eaRecipient', 'name' => 'recip@test.com'],
            ]));

        $eeaBuilder = $this->createMock(RDBSelectBuilder::class);
        $eeaBuilder->method('sth')->willReturnSelf();
        $eeaBuilder->method('select')->willReturnSelf();
        $eeaBuilder->method('where')->willReturnSelf();
        $eeaBuilder->method('order')->willReturnSelf();
        $eeaBuilder->method('limit')->with(0, 20)->willReturnSelf();
        $eeaBuilder->method('find')->willReturn(new EntityCollection([], 'EntityEmailAddress'));

        $eeaRepo = $this->createMock(RDBRepository::class);
        $eeaRepo->method('sth')->willReturn($eeaBuilder);
        $this->entityManager->method('getRDBRepository')->with('EntityEmailAddress')->willReturn($eeaRepo);

        $emailAddressRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepo->method('getEntityByAddressId')->willReturn(null);
        $this->entityManager->method('getRepository')->with('EmailAddress')->willReturn($emailAddressRepo);

        // Batch 1: user only owns userEa1 -> both e1 and e2 are received, ONE getRelation() call for the batch
        $e1 = $this->createEmail('e1', ['fromEmailAddressId' => 'userEa2', 'fromEmailAddressName' => 'alias@test.com']);
        $e2 = $this->createEmail('e2', ['fromEmailAddressId' => 'userEa2', 'fromEmailAddressName' => 'alias@test.com']);
        $this->loader->processBatch([$e1, $e2], Params::create());
        $this->assertSame('alias@test.com', $e1->get('personStringData'));
        $this->assertSame('alias@test.com', $e2->get('personStringData'));

        // Batch 2 on SAME loader instance: user now owns userEa2 -> MUST be treated as sent (no stale cache!)
        $e3 = $this->createEmail('e3', ['fromEmailAddressId' => 'userEa2', 'fromEmailAddressName' => 'alias@test.com']);
        $this->loader->processBatch([$e3], Params::create());
        $this->assertSame('To: recip@test.com', $e3->get('personStringData'));

        // Single-entity process() calls also see live user email address changes
        $e4 = $this->createEmail('e4', ['fromEmailAddressId' => 'userEa2', 'fromEmailAddressName' => 'alias@test.com']);
        $this->loader->process($e4, Params::create());
        $this->assertSame('alias@test.com', $e4->get('personStringData'));

        $defs = [
            'attributes' => $this->rawDefsMap['Email']['attributes'],
            'relations' => $this->rawDefsMap['Email']['relations'],
        ];
        $e5 = new class ('Email', $defs) extends Email {
            public function loadLinkMultipleField(string $field, ?array $columns = null): void
            {
                $this->setLinkMultipleFieldData($field, ['eaRecipient'], (object) ['eaRecipient' => 'recip@test.com']);
            }
        };
        $e5->set(['id' => 'e5', 'fromEmailAddressId' => 'userEa2', 'fromEmailAddressName' => 'alias@test.com']);
        $e5->setAsNotNew();
        $e5->setAsFetched();
        $this->loader->process($e5, Params::create());
        $this->assertSame('To: recip@test.com', $e5->get('personStringData'));
    }

    public function testUserWithoutIdSkipsUserEmailAddressQuerySafely(): void
    {
        $namelessUser = $this->createUser(null, null, true);
        $loader = new StringDataLoader($this->entityManager, $namelessUser);

        $this->entityManager->expects($this->never())->method('getRelation');

        $eeaBuilder = $this->createMock(RDBSelectBuilder::class);
        $eeaBuilder->method('sth')->willReturnSelf();
        $eeaBuilder->method('select')->willReturnSelf();
        $eeaBuilder->method('where')->willReturnSelf();
        $eeaBuilder->method('order')->willReturnSelf();
        $eeaBuilder->expects($this->once())->method('limit')->with(0, 20)->willReturnSelf();
        $eeaBuilder->method('find')->willReturn(new EntityCollection([], 'EntityEmailAddress'));

        $eeaRepo = $this->createMock(RDBRepository::class);
        $eeaRepo->method('sth')->willReturn($eeaBuilder);
        $this->entityManager->method('getRDBRepository')->with('EntityEmailAddress')->willReturn($eeaRepo);

        $email = $this->createEmail('e1', [
            'fromEmailAddressId' => 'ea1',
            'fromEmailAddressName' => 'sender@example.com',
            'createdById' => 'user1',
            'status' => Email::STATUS_SENT,
        ]);

        $loader->processBatch([$email], Params::create());

        $this->assertSame('sender@example.com', $email->get('personStringData'));
    }

    public function testProcessBatchPartitionsSentAndReceivedAndBatchesAllQueries(): void
    {
        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);

        // 1. Sent via user's fromEmailAddressId (2 recipients: eaContact1 + eaExternal)
        $eSentFromUser = $this->createEmail('e1', [
            'fromEmailAddressId' => 'userEa1',
            'createdById' => 'otherUser',
            'status' => Email::STATUS_ARCHIVED,
        ]);

        // 2. Sent via createdById === userId && status === Sent (even with non-user fromEmailAddressId)
        $eSentCreatedBy = $this->createEmail('e2', [
            'fromEmailAddressId' => 'sharedMailboxEa',
            'createdById' => 'user1',
            'status' => Email::STATUS_SENT,
        ]);

        // 3. Sent email with NO toEmailAddresses -> must NOT set personStringData
        $eSentEmptyTo = $this->createEmail('e3', [
            'fromEmailAddressId' => 'userEa1',
            'status' => Email::STATUS_SENT,
        ]);

        // 4. Received even though createdById === userId because status !== Sent
        $eReceivedCreatedByArchived = $this->createEmail('e4', [
            'fromEmailAddressId' => 'eaUser2',
            'createdById' => 'user1',
            'status' => Email::STATUS_ARCHIVED,
            'fromEmailAddressName' => 'bob@company.com',
        ]);

        // 5. Received sharing same address as eSentFromUser's recipient (deduplicated!)
        $eReceivedShared = $this->createEmail('e5', [
            'fromEmailAddressId' => 'eaContact1',
            'fromEmailAddressName' => 'alice@client.com',
        ]);

        // 6. Received unresolved -> falls back to fromName parsed from fromString
        $eReceivedFallbackFromName = $this->createEmail('e6', [
            'fromEmailAddressId' => 'eaUnknown1',
            'fromString' => 'Carol Sender <carol@example.com>',
            'fromEmailAddressName' => 'carol@example.com',
        ]);

        // 7. Received unresolved with no fromName -> falls back to fromEmailAddressName
        $eReceivedFallbackAddress = $this->createEmail('e7', [
            'fromEmailAddressId' => 'eaUnknown2',
            'fromString' => 'raw@example.com',
            'fromEmailAddressName' => 'raw@example.com',
        ]);

        // 8. Received with null fromEmailAddressId -> personStringData NOT set
        $eReceivedNoFrom = $this->createEmail('e8', [
            'fromEmailAddressId' => null,
            'fromEmailAddressName' => null,
        ]);

        // Expect ONE batch query for toEmailAddresses across e1, e2, e3
        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $joins = $query->getJoins();
                $this->assertCount(1, $joins);
                $joinCond = $joins[0]->getConditions()?->getRaw();
                $this->assertIsArray($joinCond);
                $this->assertSame(['e1', 'e2', 'e3'], $joinCond['emailId']);

                return $this->createStatement([
                    ['__emailId' => 'e1', 'id' => 'eaContact1', 'name' => 'alice@client.com'],
                    ['__emailId' => 'e1', 'id' => 'eaExternal', 'name' => 'external@example.com'],
                    ['__emailId' => 'e2', 'id' => 'eaUser2', 'name' => 'bob@company.com'],
                ]);
            });

        $capturedEeaIds = [];
        $this->mockRankedEntityEmailAddressPdo(
            rows: [
                ['email_address_id' => 'eaContact1', 'entity_type' => 'Contact', 'entity_id' => 'c1'],
                ['email_address_id' => 'eaUser2', 'entity_type' => 'User', 'entity_id' => 'u2'],
            ],
            onExecute: function (array $params) use (&$capturedEeaIds): void {
                $capturedEeaIds = $params;
            },
        );

        $contactBuilder = $this->createMock(RDBSelectBuilder::class);
        $contactBuilder->expects($this->once())->method('where')->with(['id' => ['c1']])->willReturnSelf();
        $contactBuilder->expects($this->once())->method('sth')->willReturnSelf();
        $contactBuilder->expects($this->once())->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Contact', 'c1', 'Alice Smith'),
        ], 'Contact'));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->once())->method('select')->with(['id', 'name'])->willReturn($contactBuilder);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->expects($this->once())->method('where')->with(['id' => ['u2']])->willReturnSelf();
        $userBuilder->expects($this->once())->method('sth')->willReturnSelf();
        $userBuilder->expects($this->once())->method('find')->willReturn(new EntityCollection([
            $this->createUser('u2', 'Bob User', true),
        ], 'User'));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('select')
            ->with(['id', 'name', 'isActive'])
            ->willReturn($userBuilder);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array($type, ['Contact', 'User'], true));

        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnMap([
                ['Contact', $contactRepo],
                ['User', $userRepo],
            ]);

        $this->loader->processBatch([
            $eSentFromUser,
            $eSentCreatedBy,
            $eSentEmptyTo,
            $eReceivedCreatedByArchived,
            $eReceivedShared,
            $eReceivedFallbackFromName,
            $eReceivedFallbackAddress,
            $eReceivedNoFrom,
        ], Params::create());

        // Deduplicated unique email address IDs across sent + received
        $this->assertSame(
            ['eaContact1', 'eaExternal', 'eaUser2', 'eaUnknown1', 'eaUnknown2'],
            $capturedEeaIds,
        );

        // LinkMultiple data populated matching loadLinkMultipleField('toEmailAddresses')
        $this->assertSame(['eaContact1', 'eaExternal'], $eSentFromUser->get('toEmailAddressesIds'));
        $this->assertEquals(
            (object) ['eaContact1' => 'alice@client.com', 'eaExternal' => 'external@example.com'],
            $eSentFromUser->get('toEmailAddressesNames'),
        );
        $this->assertFalse($eSentFromUser->isAttributeWritten('toEmailAddressesIds'));
        $this->assertFalse($eSentFromUser->isAttributeWritten('toEmailAddressesNames'));
        $this->assertSame(['eaContact1', 'eaExternal'], $eSentFromUser->getFetched('toEmailAddressesIds'));

        $this->assertSame(['eaUser2'], $eSentCreatedBy->get('toEmailAddressesIds'));
        $this->assertSame([], $eSentEmptyTo->get('toEmailAddressesIds'));
        $this->assertEquals((object) [], $eSentEmptyTo->get('toEmailAddressesNames'));

        // Exact personStringData parity
        $this->assertSame('To: Alice Smith, external@example.com', $eSentFromUser->get('personStringData'));
        $this->assertSame('To: Bob User', $eSentCreatedBy->get('personStringData'));
        $this->assertFalse($eSentEmptyTo->has('personStringData'));
        $this->assertSame('Bob User', $eReceivedCreatedByArchived->get('personStringData'));
        $this->assertSame('Alice Smith', $eReceivedShared->get('personStringData'));
        $this->assertSame('Carol Sender', $eReceivedFallbackFromName->get('personStringData'));
        $this->assertSame('raw@example.com', $eReceivedFallbackAddress->get('personStringData'));
        $this->assertFalse($eReceivedNoFrom->has('personStringData'));
    }

    public function testProcessBatchToEmailAddressesQueryComposesValidSqlForMysqlAndPostgresql(): void
    {
        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([]);
            });

        $email = $this->createEmail('e1', ['fromEmailAddressId' => 'userEa1']);

        $this->loader->processBatch([$email], Params::create());

        $select = $executedQueries[0];

        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();

        $mysqlSql = $mysqlComposer->composeSelect($select);
        $this->assertStringContainsString('FROM `email_address` AS `emailAddress`', $mysqlSql);
        $this->assertStringContainsString('JOIN `email_email_address` AS `emailEmailAddress`', $mysqlSql);
        $this->assertStringContainsString('emailEmailAddress.email_address_id = emailAddress.id', $mysqlSql);
        $this->assertStringContainsString("emailEmailAddress.email_id IN ('e1')", $mysqlSql);
        $this->assertStringContainsString('emailEmailAddress.deleted = 0', $mysqlSql);
        $this->assertStringContainsString("emailEmailAddress.address_type = 'to'", $mysqlSql);
        $this->assertStringContainsString('emailAddress.deleted = 0', $mysqlSql);
        $this->assertStringContainsString('ORDER BY emailAddress.name ASC', $mysqlSql);

        $pgSql = $pgComposer->composeSelect($select);
        $this->assertStringContainsString('FROM "email_address" AS "emailAddress"', $pgSql);
        $this->assertStringContainsString('JOIN "email_email_address" AS "emailEmailAddress"', $pgSql);
        $this->assertStringContainsString('"emailEmailAddress"."email_address_id" = "emailAddress"."id"', $pgSql);
        $this->assertStringContainsString('"emailEmailAddress"."email_id" IN (\'e1\')', $pgSql);
        $this->assertStringContainsString('"emailEmailAddress"."deleted" = false', $pgSql);
        $this->assertStringContainsString('"emailEmailAddress"."address_type" = \'to\'', $pgSql);
        $this->assertStringContainsString('"emailAddress"."deleted" = false', $pgSql);
        $this->assertStringContainsString('ORDER BY "emailAddress"."name" ASC', $pgSql);

        // Also verify single-address EntityEmailAddress query with LIMIT 20 composes cleanly for both MariaDB 11.4 and PG 17
        $eeaQuery = (new QueryBuilder())
            ->select()
            ->from('EntityEmailAddress')
            ->select(['emailAddressId', 'entityType', 'entityId'])
            ->where(['emailAddressId' => 'ea1'])
            ->order([
                ['primary', 'DESC'],
                ['LIST:entityType:User,Contact,Lead,Account'],
            ])
            ->limit(0, 20)
            ->build();

        $mysqlEeaSql = $mysqlComposer->composeSelect($eeaQuery);
        $this->assertStringContainsString('entity_email_address.deleted = 0', $mysqlEeaSql);
        $this->assertStringContainsString('FIELD(', $mysqlEeaSql);
        $this->assertStringContainsString('LIMIT 0, 20', $mysqlEeaSql);

        $pgEeaSql = $pgComposer->composeSelect($eeaQuery);
        $this->assertStringContainsString('"entity_email_address"."deleted" = false', $pgEeaSql);
        $this->assertStringContainsString('ORDER BY "entity_email_address"."primary" DESC, CASE WHEN "entity_email_address"."entity_type" =', $pgEeaSql);
        $this->assertStringContainsString('LIMIT 20 OFFSET 0', $pgEeaSql);
    }

    public function testProcessBatchSingleAddressUsesSqlLimit20WithoutWindowQuery(): void
    {
        $this->mockUserEmailAddresses([], expectedCalls: 1);

        $this->pdo->expects($this->never())->method('prepare');

        $eeaBuilder = $this->createMock(RDBSelectBuilder::class);
        $eeaBuilder->method('sth')->willReturnSelf();
        $eeaBuilder->expects($this->once())
            ->method('select')
            ->with(['emailAddressId', 'entityType', 'entityId'])
            ->willReturnSelf();
        $eeaBuilder->expects($this->once())
            ->method('where')
            ->with(['emailAddressId' => 'ea1'])
            ->willReturnSelf();
        $eeaBuilder->expects($this->once())
            ->method('order')
            ->with([
                ['primary', 'DESC'],
                ['LIST:entityType:User,Contact,Lead,Account'],
            ])
            ->willReturnSelf();
        $eeaBuilder->expects($this->once())
            ->method('limit')
            ->with(0, 20)
            ->willReturnSelf();
        $eeaBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([
                $this->createEntityEmailAddressRow('ea1', 'Contact', 'c1'),
            ], 'EntityEmailAddress'));

        $eeaRepo = $this->createMock(RDBRepository::class);
        $eeaRepo->expects($this->once())->method('sth')->willReturn($eeaBuilder);

        $contactBuilder = $this->createMock(RDBSelectBuilder::class);
        $contactBuilder->method('where')->with(['id' => ['c1']])->willReturnSelf();
        $contactBuilder->method('sth')->willReturnSelf();
        $contactBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Contact', 'c1', 'Solo Contact'),
        ], 'Contact'));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('select')->with(['id', 'name'])->willReturn($contactBuilder);

        $this->entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $this->entityManager->method('getRDBRepository')->willReturnMap([
            ['EntityEmailAddress', $eeaRepo],
            ['Contact', $contactRepo],
        ]);

        $email = $this->createEmail('e1', ['fromEmailAddressId' => 'ea1', 'fromEmailAddressName' => 'solo@test.com']);
        $this->loader->processBatch([$email], Params::create());

        $this->assertSame('Solo Contact', $email->get('personStringData'));
    }

    public function testProcessBatchMultiAddressUsesParameterizedRowNumberSqlForMysqlAndPostgresql(): void
    {
        $this->mockUserEmailAddresses([], expectedCalls: 2);

        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $mysqlSql = '';
        $mysqlParams = [];
        $this->mockRankedEntityEmailAddressPdo(
            rows: [],
            driver: 'mysql',
            onPrepare: function (string $sql) use (&$mysqlSql): void {
                $mysqlSql = $sql;
            },
            onExecute: function (array $params) use (&$mysqlParams): void {
                $mysqlParams = $params;
            },
        );

        $e1 = $this->createEmail('e1', ['fromEmailAddressId' => 'ea1', 'fromEmailAddressName' => 'a@test.com']);
        $e2 = $this->createEmail('e2', ['fromEmailAddressId' => 'ea2', 'fromEmailAddressName' => 'b@test.com']);
        $this->loader->processBatch([$e1, $e2], Params::create());

        $this->assertSame(['ea1', 'ea2'], $mysqlParams);
        $this->assertStringContainsString('ROW_NUMBER() OVER (', $mysqlSql);
        $this->assertStringContainsString('PARTITION BY `eea`.`email_address_id`', $mysqlSql);
        $this->assertStringContainsString('ORDER BY `eea`.`primary` DESC,', $mysqlSql);
        $this->assertStringNotContainsString('NULLS LAST', $mysqlSql);
        $this->assertStringContainsString("CASE `eea`.`entity_type` WHEN 'User' THEN 1 WHEN 'Contact' THEN 2 WHEN 'Lead' THEN 3 WHEN 'Account' THEN 4 ELSE 5 END", $mysqlSql);
        $this->assertStringContainsString('FROM `entity_email_address` AS `eea`', $mysqlSql);
        $this->assertStringContainsString('WHERE `eea`.`email_address_id` IN (?, ?) AND `eea`.`deleted` = 0', $mysqlSql);
        $this->assertStringContainsString('WHERE `ranked`.`__rn` <= 20', $mysqlSql);
        $this->assertStringContainsString('ORDER BY `ranked`.`email_address_id`, `ranked`.`__rn`', $mysqlSql);
        $this->assertStringNotContainsString('ea1', $mysqlSql);

        $pgSql = '';
        $pgParams = [];
        $this->mockRankedEntityEmailAddressPdo(
            rows: [],
            driver: 'pgsql',
            onPrepare: function (string $sql) use (&$pgSql): void {
                $pgSql = $sql;
            },
            onExecute: function (array $params) use (&$pgParams): void {
                $pgParams = $params;
            },
        );

        $e3 = $this->createEmail('e3', ['fromEmailAddressId' => 'ea3', 'fromEmailAddressName' => 'c@test.com']);
        $e4 = $this->createEmail('e4', ['fromEmailAddressId' => 'ea4', 'fromEmailAddressName' => 'd@test.com']);
        $this->loader->processBatch([$e3, $e4], Params::create());

        $this->assertSame(['ea3', 'ea4'], $pgParams);
        $this->assertStringContainsString('ROW_NUMBER() OVER (', $pgSql);
        $this->assertStringContainsString('PARTITION BY "eea"."email_address_id"', $pgSql);
        $this->assertStringContainsString('ORDER BY "eea"."primary" DESC NULLS LAST,', $pgSql);
        $this->assertStringContainsString("CASE \"eea\".\"entity_type\" WHEN 'User' THEN 1 WHEN 'Contact' THEN 2 WHEN 'Lead' THEN 3 WHEN 'Account' THEN 4 ELSE 5 END", $pgSql);
        $this->assertStringContainsString('FROM "entity_email_address" AS "eea"', $pgSql);
        $this->assertStringContainsString('WHERE "eea"."email_address_id" IN (?, ?) AND "eea"."deleted" = FALSE', $pgSql);
        $this->assertStringContainsString('WHERE "ranked"."__rn" <= 20', $pgSql);
        $this->assertStringContainsString('ORDER BY "ranked"."email_address_id", "ranked"."__rn"', $pgSql);
        $this->assertStringNotContainsString('ea3', $pgSql);
    }

    public function testProcessBatchHonorsCustomToEmailAddressesMidKeysConditionsAndOrderBy(): void
    {
        $emailRaw = $this->rawDefsMap['Email'];
        $emailRaw['relations']['toEmailAddresses']['midKeys'] = ['customEmailId', 'customAddressId'];
        $emailRaw['relations']['toEmailAddresses']['conditions'] = [
            'addressType' => 'to',
            'OR' => [
                ['scope' => 'primary'],
                ['@relation.scope' => 'secondary'],
            ],
        ];
        $emailRaw['attributes']['toEmailAddressesIds']['orderBy'] = '@relation.id';
        $emailRaw['attributes']['toEmailAddressesIds']['orderDirection'] = 'DESC';

        $this->rebuildDefs(['Email' => $emailRaw]);

        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([]);
            });

        $email = $this->createEmail('e1', ['fromEmailAddressId' => 'userEa1']);
        $this->loader->processBatch([$email], Params::create());

        $select = $executedQueries[0];
        $joinCond = $select->getJoins()[0]->getConditions()?->getRaw();
        $this->assertIsArray($joinCond);

        $this->assertSame('id', $joinCond['customAddressId:']);
        $this->assertSame(['e1'], $joinCond['customEmailId']);
        $this->assertFalse($joinCond['deleted']);
        $this->assertSame('to', $joinCond[0]['emailEmailAddress.addressType']);
        $this->assertSame(
            [['emailEmailAddress.scope' => 'primary'], ['emailEmailAddress.scope' => 'secondary']],
            $joinCond[0]['OR'],
        );

        $orderList = $select->getOrder();
        $this->assertCount(1, $orderList);
        $this->assertSame('emailEmailAddress.id', $orderList[0]->getExpression()->getValue());
        $this->assertSame('DESC', $orderList[0]->getDirection());
    }

    public function testProcessBatchEntityEmailAddressPriorityInactiveUserMissingNullNameAndNoNameEntity(): void
    {
        $this->mockUserEmailAddresses([], expectedCalls: 1);

        // ea1: inactive User (first) -> falls through to active Contact (second)
        $e1 = $this->createEmail('e1', ['fromEmailAddressId' => 'ea1', 'fromEmailAddressName' => 'ea1@test.com']);
        // ea2: active User (first) -> wins over Contact (second)
        $e2 = $this->createEmail('e2', ['fromEmailAddressId' => 'ea2', 'fromEmailAddressName' => 'ea2@test.com']);
        // ea3: deleted/missing Lead (first) + deleted/missing NoNameEntity (second) + unknown repo (third) -> falls through to Account
        $e3 = $this->createEmail('e3', ['fromEmailAddressId' => 'ea3', 'fromEmailAddressName' => 'ea3@test.com']);
        // ea4: active Contact whose name is NULL (first) + Account 'Fallback Corp' (second)
        //      Must stop at first active entity (name=null) and NOT fall through to Account!
        $e4 = $this->createEmail('e4', [
            'fromEmailAddressId' => 'ea4',
            'fromEmailAddressName' => 'ea4@test.com',
        ]);
        // ea5: existing NoNameEntity (first) + Contact 'Lower Contact' (second)
        //      Must stop at existing NoNameEntity (short-circuit!) and NOT fall through to Contact!
        $e5 = $this->createEmail('e5', [
            'fromEmailAddressId' => 'ea5',
            'fromEmailAddressName' => 'ea5@test.com',
        ]);

        $this->mockRankedEntityEmailAddressPdo([
            // ea1 candidates in DB order
            ['email_address_id' => 'ea1', 'entity_type' => 'User', 'entity_id' => 'uInactive'],
            ['email_address_id' => 'ea1', 'entity_type' => 'Contact', 'entity_id' => 'cActive'],
            // ea2 candidates
            ['email_address_id' => 'ea2', 'entity_type' => 'User', 'entity_id' => 'uActive'],
            ['email_address_id' => 'ea2', 'entity_type' => 'Contact', 'entity_id' => 'cOther'],
            // ea3 candidates (missing Lead + missing NoNameEntity + unknown repo -> Account)
            ['email_address_id' => 'ea3', 'entity_type' => '', 'entity_id' => 'bad1'],
            ['email_address_id' => 'ea3', 'entity_type' => 'Lead', 'entity_id' => 'leadMissing'],
            ['email_address_id' => 'ea3', 'entity_type' => 'NoNameEntity', 'entity_id' => 'nnMissing'],
            ['email_address_id' => 'ea3', 'entity_type' => 'UnknownType', 'entity_id' => 'unk1'],
            ['email_address_id' => 'ea3', 'entity_type' => 'Account', 'entity_id' => 'acc1'],
            // ea4 candidates
            ['email_address_id' => 'ea4', 'entity_type' => 'Contact', 'entity_id' => 'cNullName'],
            ['email_address_id' => 'ea4', 'entity_type' => 'Account', 'entity_id' => 'accShouldNotWin'],
            // ea5 candidates (existing NoNameEntity short-circuits lower-priority Contact)
            ['email_address_id' => 'ea5', 'entity_type' => 'NoNameEntity', 'entity_id' => 'nnExisting'],
            ['email_address_id' => 'ea5', 'entity_type' => 'Contact', 'entity_id' => 'cLowerPriority'],
        ]);

        $makeRepo = function (string $type, array $expectedSelect, array $entities): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('where')->willReturnSelf();
            $builder->method('sth')->willReturnSelf();
            $builder->method('find')->willReturn(new EntityCollection($entities, $type));

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects($this->once())->method('select')->with($expectedSelect)->willReturn($builder);

            return $repo;
        };

        $userRepo = $makeRepo('User', ['id', 'name', 'isActive'], [
            $this->createUser('uInactive', 'Inactive User', false),
            $this->createUser('uActive', 'Active User', true),
        ]);
        $contactRepo = $makeRepo('Contact', ['id', 'name'], [
            $this->createForeignEntity('Contact', 'cActive', 'Contact Winner'),
            $this->createForeignEntity('Contact', 'cOther', 'Contact Runner Up'),
            $this->createForeignEntity('Contact', 'cNullName', null),
            $this->createForeignEntity('Contact', 'cLowerPriority', 'Lower Priority Contact'),
        ]);
        $leadRepo = $makeRepo('Lead', ['id', 'name'], []);
        $noNameBuilder = $this->createMock(RDBSelectBuilder::class);
        $noNameBuilder->method('sth')->willReturnSelf();
        $noNameBuilder->method('find')->willReturn(new EntityCollection([
            $this->createNoNameEntity('nnExisting'),
        ], 'NoNameEntity'));
        $noNameRepo = $this->createMock(RDBRepository::class);
        $noNameRepo->expects($this->never())->method('select');
        $noNameRepo->expects($this->once())->method('where')->willReturn($noNameBuilder);
        $accountRepo = $makeRepo('Account', ['id', 'name'], [
            $this->createForeignEntity('Account', 'acc1', 'Acme Corp'),
            $this->createForeignEntity('Account', 'accShouldNotWin', 'Should Not Win'),
        ]);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array(
                $type,
                ['User', 'Contact', 'Lead', 'Account', 'NoNameEntity'],
                true,
            ));

        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnCallback(function (string $type) use ($userRepo, $contactRepo, $leadRepo, $noNameRepo, $accountRepo): RDBRepository {
                return match ($type) {
                    'User' => $userRepo,
                    'Contact' => $contactRepo,
                    'Lead' => $leadRepo,
                    'NoNameEntity' => $noNameRepo,
                    'Account' => $accountRepo,
                    default => $this->fail("Unexpected repository call for $type"),
                };
            });

        $this->loader->processBatch([$e1, $e2, $e3, $e4, $e5], Params::create());

        $this->assertSame('Contact Winner', $e1->get('personStringData'));
        $this->assertSame('Active User', $e2->get('personStringData'));
        $this->assertSame('Acme Corp', $e3->get('personStringData'));
        // Active Contact with name=null stopped resolution -> falls back to fromEmailAddressName
        $this->assertSame('ea4@test.com', $e4->get('personStringData'));
        // Existing NoNameEntity short-circuited priority (did NOT fall through to Lower Priority Contact)
        $this->assertSame('ea5@test.com', $e5->get('personStringData'));
    }

    public function testProcessBatchSentEmailDistinguishesNullNameAndNoNameEntityFromUnresolvedAddress(): void
    {
        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                ['__emailId' => 'eSent', 'id' => 'eaNamed', 'name' => 'alice@test.com'],
                ['__emailId' => 'eSent', 'id' => 'eaNullName', 'name' => 'nullname@test.com'],
                ['__emailId' => 'eSent', 'id' => 'eaNoName', 'name' => 'noname@test.com'],
                ['__emailId' => 'eSent', 'id' => 'eaUnresolved', 'name' => 'external@test.com'],
            ]));

        $this->mockRankedEntityEmailAddressPdo([
            ['email_address_id' => 'eaNamed', 'entity_type' => 'Contact', 'entity_id' => 'c1'],
            ['email_address_id' => 'eaNullName', 'entity_type' => 'Contact', 'entity_id' => 'cNull'],
            ['email_address_id' => 'eaNoName', 'entity_type' => 'NoNameEntity', 'entity_id' => 'nn1'],
            ['email_address_id' => 'eaNoName', 'entity_type' => 'Contact', 'entity_id' => 'cShouldNotWin'],
        ]);

        $contactBuilder = $this->createMock(RDBSelectBuilder::class);
        $contactBuilder->method('where')->willReturnSelf();
        $contactBuilder->method('sth')->willReturnSelf();
        $contactBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Contact', 'c1', 'Alice'),
            $this->createForeignEntity('Contact', 'cNull', null),
            $this->createForeignEntity('Contact', 'cShouldNotWin', 'Should Not Win'),
        ], 'Contact'));
        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->once())->method('select')->with(['id', 'name'])->willReturn($contactBuilder);

        $noNameBuilder = $this->createMock(RDBSelectBuilder::class);
        $noNameBuilder->method('sth')->willReturnSelf();
        $noNameBuilder->method('find')->willReturn(new EntityCollection([
            $this->createNoNameEntity('nn1'),
        ], 'NoNameEntity'));
        $noNameRepo = $this->createMock(RDBRepository::class);
        $noNameRepo->expects($this->never())->method('select');
        $noNameRepo->expects($this->once())->method('where')->willReturn($noNameBuilder);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array($type, ['Contact', 'NoNameEntity'], true));
        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnMap([
                ['Contact', $contactRepo],
                ['NoNameEntity', $noNameRepo],
            ]);

        $sentEmail = $this->createEmail('eSent', ['fromEmailAddressId' => 'userEa1']);
        $this->loader->processBatch([$sentEmail], Params::create());

        // Matching process(): resolved entity with name===null (or NoNameEntity) emits '' (NOT $names->$id),
        // while unresolved address falls back to $names->$id ('external@test.com')!
        $this->assertSame('To: Alice, , , external@test.com', $sentEmail->get('personStringData'));
    }

    public function testProcessBatchCapsCandidatesAt20PerEmailAddressId(): void
    {
        $this->mockUserEmailAddresses([], expectedCalls: 1);

        $e1 = $this->createEmail('e1', ['fromEmailAddressId' => 'ea1', 'fromEmailAddressName' => 'ea1@test.com']);
        $e2 = $this->createEmail('e2', ['fromEmailAddressId' => 'ea2', 'fromEmailAddressName' => 'ea2@test.com']);

        $eeaRows = [];
        for ($i = 1; $i <= 20; $i++) {
            $eeaRows[] = ['email_address_id' => 'ea1', 'entity_type' => 'Contact', 'entity_id' => 'missing' . $i];
        }
        // 21st candidate for ea1 must still be ignored defensively (exceeds LOOKUP_SMALL_MAX_SIZE = 20)
        $eeaRows[] = ['email_address_id' => 'ea1', 'entity_type' => 'Contact', 'entity_id' => 'contact21'];
        // Candidate for ea2 must still be processed
        $eeaRows[] = ['email_address_id' => 'ea2', 'entity_type' => 'Contact', 'entity_id' => 'contactForEa2'];

        $this->mockRankedEntityEmailAddressPdo($eeaRows);

        $queriedContactIds = [];
        $contactBuilder = $this->createMock(RDBSelectBuilder::class);
        $contactBuilder->method('where')->willReturnCallback(
            function (array $where) use (&$queriedContactIds, $contactBuilder): RDBSelectBuilder {
                $queriedContactIds = $where['id'];

                return $contactBuilder;
            }
        );
        $contactBuilder->method('sth')->willReturnSelf();
        $contactBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Contact', 'contactForEa2', 'Found Contact'),
        ], 'Contact'));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('select')->with(['id', 'name'])->willReturn($contactBuilder);

        $this->entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $this->entityManager->method('getRDBRepository')->willReturnMap([
            ['Contact', $contactRepo],
        ]);

        $this->loader->processBatch([$e1, $e2], Params::create());

        $this->assertNotContains('contact21', $queriedContactIds);
        $this->assertContains('contactForEa2', $queriedContactIds);
        $this->assertCount(21, $queriedContactIds); // 20 for ea1 + 1 for ea2
        $this->assertSame('ea1@test.com', $e1->get('personStringData'));
        $this->assertSame('Found Contact', $e2->get('personStringData'));
    }

    public function testProcessBatchDoesNotRetainStaleContactNameCacheAcrossCalls(): void
    {
        $this->mockUserEmailAddresses([], expectedCalls: 2);

        $batchIndex = 0;
        $this->pdo = $this->createMock(PDO::class);
        $this->pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $this->pdo
            ->expects($this->exactly(2))
            ->method('prepare')
            ->willReturnCallback(function () use (&$batchIndex): PDOStatement {
                $rows = $batchIndex === 0
                    ? [
                        ['email_address_id' => 'eaKnown', 'entity_type' => 'Contact', 'entity_id' => 'c1'],
                    ]
                    : [
                        ['email_address_id' => 'eaKnown', 'entity_type' => 'Contact', 'entity_id' => 'c1'],
                        ['email_address_id' => 'eaPreviouslyUnknown', 'entity_type' => 'Contact', 'entity_id' => 'c2'],
                    ];
                $batchIndex++;

                $stmt = $this->createStatement($rows);
                $stmt->expects($this->once())->method('execute')->willReturn(true);

                return $stmt;
            });

        $contactCall = 0;
        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo
            ->expects($this->exactly(2))
            ->method('select')
            ->with(['id', 'name'])
            ->willReturnCallback(function () use (&$contactCall): RDBSelectBuilder {
                $entities = $contactCall === 0
                    ? [
                        $this->createForeignEntity('Contact', 'c1', 'Alice Original'),
                    ]
                    : [
                        $this->createForeignEntity('Contact', 'c1', 'Alice Renamed'),
                        $this->createForeignEntity('Contact', 'c2', 'Bob Newly Linked'),
                    ];
                $contactCall++;

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('where')->willReturnSelf();
                $builder->method('sth')->willReturnSelf();
                $builder->method('find')->willReturn(new EntityCollection($entities, 'Contact'));

                return $builder;
            });

        $this->entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $this->entityManager->method('getRDBRepository')->willReturnMap([
            ['Contact', $contactRepo],
        ]);

        // Batch 1: c1 is 'Alice Original', eaPreviouslyUnknown has no linked entity
        $e1 = $this->createEmail('e1', ['fromEmailAddressId' => 'eaKnown', 'fromEmailAddressName' => 'a@test.com']);
        $e2 = $this->createEmail('e2', ['fromEmailAddressId' => 'eaPreviouslyUnknown', 'fromEmailAddressName' => 'u@test.com']);
        $this->loader->processBatch([$e1, $e2], Params::create());

        // Batch 2 on SAME loader instance: MUST see renamed c1 and newly linked c2 (no stale cache!)
        $e3 = $this->createEmail('e3', ['fromEmailAddressId' => 'eaKnown', 'fromEmailAddressName' => 'a@test.com']);
        $e4 = $this->createEmail('e4', ['fromEmailAddressId' => 'eaPreviouslyUnknown', 'fromEmailAddressName' => 'u2@test.com']);
        $this->loader->processBatch([$e3, $e4], Params::create());

        $this->assertSame('Alice Original', $e1->get('personStringData'));
        $this->assertSame('u@test.com', $e2->get('personStringData'));
        $this->assertSame('Alice Renamed', $e3->get('personStringData'));
        $this->assertSame('Bob Newly Linked', $e4->get('personStringData'));
    }

    public function testProcessSingleEntityDoesNotRetainStaleContactNameCacheAcrossCalls(): void
    {
        $this->mockUserEmailAddresses([], expectedCalls: 2);

        $call = 0;
        $emailAddressRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepo
            ->expects($this->exactly(2))
            ->method('getEntityByAddressId')
            ->with('ea1', null, true)
            ->willReturnCallback(function () use (&$call): Entity {
                return $call++ === 0
                    ? $this->createForeignEntity('Contact', 'c1', 'Alice Before')
                    : $this->createForeignEntity('Contact', 'c1', 'Alice After');
            });

        $this->entityManager->method('getRepository')->with('EmailAddress')->willReturn($emailAddressRepo);

        $e1 = $this->createEmail('e1', ['fromEmailAddressId' => 'ea1', 'fromEmailAddressName' => 'a@test.com']);
        $e2 = $this->createEmail('e2', ['fromEmailAddressId' => 'ea1', 'fromEmailAddressName' => 'a@test.com']);

        $this->loader->process($e1, Params::create());
        $this->loader->process($e2, Params::create());

        $this->assertSame('Alice Before', $e1->get('personStringData'));
        $this->assertSame('Alice After', $e2->get('personStringData'));
    }

    public function testProcessBatchHandlesNumericStringIdsScalarGuardsAndDuplicateEntities(): void
    {
        $this->mockUserEmailAddresses(['1001'], expectedCalls: 1);

        $eSentNumericA = $this->createEmail('12345', ['fromEmailAddressId' => '1001']);
        $eSentNumericB = $this->createEmail('12345', ['fromEmailAddressId' => '1001']);
        $eSentNoId = $this->createEmail(null, ['fromEmailAddressId' => '1001'], isNew: true);
        $eReceivedNumeric = $this->createEmail('12346', ['fromEmailAddressId' => '98765', 'fromEmailAddressName' => 'num@test.com']);
        $eReceivedBadArray = $this->createEmail('12347', ['fromEmailAddressId' => ['bad'], 'fromEmailAddressName' => 'bad@test.com']);
        $eReceivedBadObj = $this->createEmail('12348', ['fromEmailAddressId' => (object) ['x' => 1], 'fromEmailAddressName' => 'bad2@test.com']);

        $queriedSentEmailIds = null;
        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$queriedSentEmailIds): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $queriedSentEmailIds = $query->getJoins()[0]->getConditions()?->getRaw()['emailId'];

                return $this->createStatement([
                    ['__emailId' => 12345, 'id' => 98765, 'name' => 'num@test.com'],
                ]);
            });

        $queriedEeaId = null;
        $eeaBuilder = $this->createMock(RDBSelectBuilder::class);
        $eeaBuilder->method('sth')->willReturnSelf();
        $eeaBuilder->method('select')->willReturnSelf();
        $eeaBuilder->method('where')->willReturnCallback(
            function (array $where) use (&$queriedEeaId, $eeaBuilder): RDBSelectBuilder {
                $queriedEeaId = $where['emailAddressId'];

                return $eeaBuilder;
            }
        );
        $eeaBuilder->method('order')->willReturnSelf();
        $eeaBuilder->expects($this->once())->method('limit')->with(0, 20)->willReturnSelf();
        $eeaBuilder->method('find')->willReturn(new EntityCollection([
            $this->createEntityEmailAddressRow('98765', 'Contact', '54321'),
        ], 'EntityEmailAddress'));

        $eeaRepo = $this->createMock(RDBRepository::class);
        $eeaRepo->method('sth')->willReturn($eeaBuilder);

        $queriedContactIds = null;
        $contactBuilder = $this->createMock(RDBSelectBuilder::class);
        $contactBuilder->method('where')->willReturnCallback(
            function (array $where) use (&$queriedContactIds, $contactBuilder): RDBSelectBuilder {
                $queriedContactIds = $where['id'];

                return $contactBuilder;
            }
        );
        $contactBuilder->method('sth')->willReturnSelf();
        $contactBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Contact', '54321', 'Numeric Contact'),
        ], 'Contact'));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('select')->with(['id', 'name'])->willReturn($contactBuilder);

        $this->entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $this->entityManager->method('getRDBRepository')->willReturnMap([
            ['EntityEmailAddress', $eeaRepo],
            ['Contact', $contactRepo],
        ]);

        $this->loader->processBatch([
            $eSentNumericA,
            $eSentNumericB,
            $eSentNoId,
            $eReceivedNumeric,
            $eReceivedBadArray,
            $eReceivedBadObj,
        ], Params::create());

        // Strict string values (NOT int) for PostgreSQL 17 varchar IN (...) safety
        $this->assertSame(['12345'], $queriedSentEmailIds);
        $this->assertSame('98765', $queriedEeaId);
        $this->assertSame(['54321'], $queriedContactIds);

        $this->assertSame('To: Numeric Contact', $eSentNumericA->get('personStringData'));
        $this->assertSame('To: Numeric Contact', $eSentNumericB->get('personStringData'));
        $this->assertSame('Numeric Contact', $eReceivedNumeric->get('personStringData'));
        $this->assertFalse($eSentNoId->has('personStringData'));
        $this->assertFalse($eReceivedBadArray->has('personStringData'));
        $this->assertFalse($eReceivedBadObj->has('personStringData'));

        // Cloned stdClass across duplicate Email instances sharing the same ID
        /** @var stdClass $namesA */
        $namesA = $eSentNumericA->get('toEmailAddressesNames');
        /** @var stdClass $namesB */
        $namesB = $eSentNumericB->get('toEmailAddressesNames');
        $this->assertNotSame($namesA, $namesB);
        $namesA->{'98765'} = 'Mutated';
        $this->assertSame('num@test.com', $namesB->{'98765'});
    }

    public function testProcessBatchChunksOver1000SentEmailsEmailAddressesAndEntityIds(): void
    {
        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);

        $emails = [];
        for ($i = 1; $i <= 1005; $i++) {
            $emails[] = $this->createEmail('e' . $i, ['fromEmailAddressId' => 'userEa1']);
        }

        $sentChunkSizes = [];
        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$sentChunkSizes): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $emailIds = $query->getJoins()[0]->getConditions()?->getRaw()['emailId'];
                $sentChunkSizes[] = count($emailIds);

                $rows = [];
                foreach ($emailIds as $eid) {
                    $num = substr($eid, 1);
                    $rows[] = ['__emailId' => $eid, 'id' => 'ea' . $num, 'name' => "addr{$num}@test.com"];
                }

                return $this->createStatement($rows);
            });

        $eeaChunkSizes = [];
        $this->pdo = $this->createMock(PDO::class);
        $this->pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $this->pdo
            ->expects($this->exactly(2))
            ->method('prepare')
            ->willReturnCallback(function (string $sql) use (&$eeaChunkSizes): PDOStatement {
                $this->assertStringContainsString('ROW_NUMBER() OVER (', $sql);
                $this->assertStringContainsString('<= 20', $sql);

                $chunkIds = [];
                $rows = [];
                $index = 0;

                $stmt = $this->createMock(PDOStatement::class);
                $stmt->expects($this->once())
                    ->method('execute')
                    ->willReturnCallback(function (array $params) use (&$chunkIds, &$rows, &$eeaChunkSizes): bool {
                        $chunkIds = $params;
                        $eeaChunkSizes[] = count($params);

                        foreach ($chunkIds as $eaId) {
                            $num = substr((string) $eaId, 2);
                            $rows[] = [
                                'email_address_id' => (string) $eaId,
                                'entity_type' => 'Contact',
                                'entity_id' => 'c' . $num,
                            ];
                        }

                        return true;
                    });
                $stmt->method('fetch')
                    ->with(PDO::FETCH_ASSOC)
                    ->willReturnCallback(function () use (&$rows, &$index): array|false {
                        return $rows[$index++] ?? false;
                    });

                return $stmt;
            });

        $contactChunkSizes = [];
        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->exactly(2))
            ->method('select')
            ->with(['id', 'name'])
            ->willReturnCallback(function () use (&$contactChunkSizes): RDBSelectBuilder {
                $chunkIds = [];
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('where')->willReturnCallback(
                    function (array $where) use (&$chunkIds, &$contactChunkSizes, $builder): RDBSelectBuilder {
                        $chunkIds = $where['id'];
                        $contactChunkSizes[] = count($chunkIds);

                        return $builder;
                    }
                );
                $builder->method('sth')->willReturnSelf();
                $builder->method('find')->willReturnCallback(function () use (&$chunkIds): EntityCollection {
                    $entities = [];
                    foreach ($chunkIds as $cid) {
                        $entities[] = $this->createForeignEntity('Contact', $cid, 'Name ' . $cid);
                    }

                    return new EntityCollection($entities, 'Contact');
                });

                return $builder;
            });

        $this->entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $this->entityManager->method('getRDBRepository')->willReturnMap([
            ['Contact', $contactRepo],
        ]);

        $this->loader->processBatch($emails, Params::create());

        $this->assertSame([1000, 5], $sentChunkSizes);
        $this->assertSame([1000, 5], $eeaChunkSizes);
        $this->assertSame([1000, 5], $contactChunkSizes);
        $this->assertSame('To: Name c1', $emails[0]->get('personStringData'));
        $this->assertSame('To: Name c1005', $emails[1004]->get('personStringData'));
    }

    public function testProcessSingleEntityParityWithProcessBatch(): void
    {
        // Compare single-entity process() vs processBatch() on identical fixtures
        // including named entity, entity with name===null, NoNameEntity, and unresolved address
        $makeSingleLoader = function (): StringDataLoader {
            $em = $this->createMock(EntityManager::class);
            $user = $this->createUser('user1', 'Current User', true);

            $relSelect = $this->createMock(RDBRelationSelectBuilder::class);
            $relSelect->method('find')->willReturn(new EntityCollection([
                $this->createEmailAddress('userEa1', 'me@company.com'),
            ], 'EmailAddress'));
            $rel = $this->createMock(RDBRelation::class);
            $rel->method('select')->with(['id'])->willReturn($relSelect);
            $em->method('getRelation')->with($user, 'emailAddresses')->willReturn($rel);

            $eaRepo = $this->createMock(EmailAddressRepository::class);
            $eaRepo->method('getEntityByAddressId')->willReturnCallback(
                function (string $id): ?Entity {
                    return match ($id) {
                        'eaAlice' => $this->createForeignEntity('Contact', 'c1', 'Alice'),
                        'eaNullName' => $this->createForeignEntity('Contact', 'cNull', null),
                        'eaNoName' => $this->createNoNameEntity('nn1'),
                        default => null,
                    };
                }
            );
            $em->method('getRepository')->with('EmailAddress')->willReturn($eaRepo);

            return new StringDataLoader($em, $user);
        };

        $singleLoader = $makeSingleLoader();

        $defs = [
            'attributes' => $this->rawDefsMap['Email']['attributes'],
            'relations' => $this->rawDefsMap['Email']['relations'],
        ];

        $singleSent = new class ('Email', $defs) extends Email {
            public function loadLinkMultipleField(string $field, ?array $columns = null): void
            {
                $this->setLinkMultipleFieldData(
                    $field,
                    ['eaAlice', 'eaNullName', 'eaNoName', 'eaExt'],
                    (object) [
                        'eaAlice' => 'alice@test.com',
                        'eaNullName' => 'null@test.com',
                        'eaNoName' => 'noname@test.com',
                        'eaExt' => 'ext@test.com',
                    ],
                );
            }
        };
        $singleSent->set(['id' => 'e1', 'fromEmailAddressId' => 'userEa1']);
        $singleSent->setAsNotNew();
        $singleSent->setAsFetched();

        $singleRecvKnown = $this->createEmail('e2', [
            'fromEmailAddressId' => 'eaAlice',
            'fromEmailAddressName' => 'alice@test.com',
        ]);
        $singleRecvNullName = $this->createEmail('e3', [
            'fromEmailAddressId' => 'eaNullName',
            'fromString' => 'Null Name Sender <null@test.com>',
            'fromEmailAddressName' => 'null@test.com',
        ]);
        $singleRecvNoName = $this->createEmail('e4', [
            'fromEmailAddressId' => 'eaNoName',
            'fromEmailAddressName' => 'noname@test.com',
        ]);
        $singleRecvFallback = $this->createEmail('e5', [
            'fromEmailAddressId' => 'eaExt',
            'fromString' => 'Ext Person <ext@test.com>',
            'fromEmailAddressName' => 'ext@test.com',
        ]);

        $singleLoader->process($singleSent, Params::create());
        $singleLoader->process($singleRecvKnown, Params::create());
        $singleLoader->process($singleRecvNullName, Params::create());
        $singleLoader->process($singleRecvNoName, Params::create());
        $singleLoader->process($singleRecvFallback, Params::create());

        // Now run identical data through processBatch()
        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);
        $this->queryExecutor->expects($this->once())->method('execute')->willReturn($this->createStatement([
            ['__emailId' => 'e1', 'id' => 'eaAlice', 'name' => 'alice@test.com'],
            ['__emailId' => 'e1', 'id' => 'eaNullName', 'name' => 'null@test.com'],
            ['__emailId' => 'e1', 'id' => 'eaNoName', 'name' => 'noname@test.com'],
            ['__emailId' => 'e1', 'id' => 'eaExt', 'name' => 'ext@test.com'],
        ]));

        $this->mockRankedEntityEmailAddressPdo([
            ['email_address_id' => 'eaAlice', 'entity_type' => 'Contact', 'entity_id' => 'c1'],
            ['email_address_id' => 'eaNullName', 'entity_type' => 'Contact', 'entity_id' => 'cNull'],
            ['email_address_id' => 'eaNoName', 'entity_type' => 'NoNameEntity', 'entity_id' => 'nn1'],
            ['email_address_id' => 'eaNoName', 'entity_type' => 'Contact', 'entity_id' => 'c1'],
        ]);

        $contactBuilder = $this->createMock(RDBSelectBuilder::class);
        $contactBuilder->method('where')->willReturnSelf();
        $contactBuilder->method('sth')->willReturnSelf();
        $contactBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Contact', 'c1', 'Alice'),
            $this->createForeignEntity('Contact', 'cNull', null),
        ], 'Contact'));
        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('select')->with(['id', 'name'])->willReturn($contactBuilder);

        $noNameBuilder = $this->createMock(RDBSelectBuilder::class);
        $noNameBuilder->method('sth')->willReturnSelf();
        $noNameBuilder->method('find')->willReturn(new EntityCollection([
            $this->createNoNameEntity('nn1'),
        ], 'NoNameEntity'));
        $noNameRepo = $this->createMock(RDBRepository::class);
        $noNameRepo->expects($this->never())->method('select');
        $noNameRepo->expects($this->once())->method('where')->willReturn($noNameBuilder);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => in_array($type, ['Contact', 'NoNameEntity'], true));
        $this->entityManager->method('getRDBRepository')->willReturnMap([
            ['Contact', $contactRepo],
            ['NoNameEntity', $noNameRepo],
        ]);

        $batchSent = $this->createEmail('e1', ['fromEmailAddressId' => 'userEa1']);
        $batchRecvKnown = $this->createEmail('e2', [
            'fromEmailAddressId' => 'eaAlice',
            'fromEmailAddressName' => 'alice@test.com',
        ]);
        $batchRecvNullName = $this->createEmail('e3', [
            'fromEmailAddressId' => 'eaNullName',
            'fromString' => 'Null Name Sender <null@test.com>',
            'fromEmailAddressName' => 'null@test.com',
        ]);
        $batchRecvNoName = $this->createEmail('e4', [
            'fromEmailAddressId' => 'eaNoName',
            'fromEmailAddressName' => 'noname@test.com',
        ]);
        $batchRecvFallback = $this->createEmail('e5', [
            'fromEmailAddressId' => 'eaExt',
            'fromString' => 'Ext Person <ext@test.com>',
            'fromEmailAddressName' => 'ext@test.com',
        ]);

        $this->loader->processBatch([
            $batchSent,
            $batchRecvKnown,
            $batchRecvNullName,
            $batchRecvNoName,
            $batchRecvFallback,
        ], Params::create());

        $this->assertSame('To: Alice, , , ext@test.com', $singleSent->get('personStringData'));
        $this->assertSame($singleSent->get('personStringData'), $batchSent->get('personStringData'));
        $this->assertSame($singleSent->get('toEmailAddressesIds'), $batchSent->get('toEmailAddressesIds'));
        $this->assertEquals($singleSent->get('toEmailAddressesNames'), $batchSent->get('toEmailAddressesNames'));
        $this->assertSame($singleSent->getFetched('toEmailAddressesIds'), $batchSent->getFetched('toEmailAddressesIds'));
        $this->assertSame($singleSent->isAttributeWritten('toEmailAddressesIds'), $batchSent->isAttributeWritten('toEmailAddressesIds'));
        $this->assertSame($singleRecvKnown->get('personStringData'), $batchRecvKnown->get('personStringData'));
        $this->assertSame($singleRecvNullName->get('personStringData'), $batchRecvNullName->get('personStringData'));
        $this->assertSame($singleRecvNoName->get('personStringData'), $batchRecvNoName->get('personStringData'));
        $this->assertSame($singleRecvFallback->get('personStringData'), $batchRecvFallback->get('personStringData'));
    }

    public function testProcessBatchLoadsFullEntityForPhpComputedNotStorableOrNoNameEntityAndNarrowsSqlOrRelationName(): void
    {
        $this->rebuildDefs([
            'PhpComputedPerson' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'firstName' => ['type' => AttributeType::VARCHAR],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'name' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'SqlComputedPerson' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => [
                        'type' => AttributeType::VARCHAR,
                        'notStorable' => true,
                        'select' => ['select' => 'CONCAT:(firstName, \' \', lastName)'],
                    ],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'RelationComputedPerson' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => [
                        'type' => AttributeType::FOREIGN,
                        'notStorable' => true,
                        'relation' => 'account',
                        'foreign' => 'name',
                    ],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'CustomNoNamePerson' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'code' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ]);

        $this->mockUserEmailAddresses([], expectedCalls: 1);

        $ePhp = $this->createEmail('e1', ['fromEmailAddressId' => 'eaPhp', 'fromEmailAddressName' => 'php@test.com']);
        $eNoName = $this->createEmail('e2', ['fromEmailAddressId' => 'eaNoName', 'fromEmailAddressName' => 'noname@test.com']);
        $eSql = $this->createEmail('e3', ['fromEmailAddressId' => 'eaSql', 'fromEmailAddressName' => 'sql@test.com']);
        $eRel = $this->createEmail('e4', ['fromEmailAddressId' => 'eaRel', 'fromEmailAddressName' => 'rel@test.com']);

        $this->mockRankedEntityEmailAddressPdo([
            ['email_address_id' => 'eaPhp', 'entity_type' => 'PhpComputedPerson', 'entity_id' => 'p1'],
            ['email_address_id' => 'eaNoName', 'entity_type' => 'CustomNoNamePerson', 'entity_id' => 'cn1'],
            ['email_address_id' => 'eaSql', 'entity_type' => 'SqlComputedPerson', 'entity_id' => 's1'],
            ['email_address_id' => 'eaRel', 'entity_type' => 'RelationComputedPerson', 'entity_id' => 'r1'],
        ]);

        $phpEntity = new class ('PhpComputedPerson', ['attributes' => $this->rawDefsMap['PhpComputedPerson']['attributes']]) extends BaseEntity {
            public function get(string $attribute): mixed
            {
                if ($attribute === 'name') {
                    return trim((string) parent::get('firstName') . ' ' . (string) parent::get('lastName'));
                }

                return parent::get($attribute);
            }
        };
        $phpEntity->set(['id' => 'p1', 'firstName' => 'Ada', 'lastName' => 'Lovelace']);

        $customNoNameEntity = new class ('CustomNoNamePerson', ['attributes' => $this->rawDefsMap['CustomNoNamePerson']['attributes']]) extends BaseEntity {
            public function get(string $attribute): mixed
            {
                if ($attribute === 'name') {
                    return 'Code-' . (string) parent::get('code');
                }

                return parent::get($attribute);
            }
        };
        $customNoNameEntity->set(['id' => 'cn1', 'code' => '42']);

        $makeFullRepo = function (string $type, array $expectedIds, array $entities): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->expects($this->once())->method('sth')->willReturnSelf();
            $builder->expects($this->once())->method('find')->willReturn(new EntityCollection($entities, $type));

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects($this->never())->method('select');
            $repo->expects($this->once())->method('where')->with(['id' => $expectedIds])->willReturn($builder);

            return $repo;
        };

        $makeNarrowRepo = function (string $type, array $expectedSelect, array $entities): RDBRepository {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('where')->willReturnSelf();
            $builder->expects($this->once())->method('sth')->willReturnSelf();
            $builder->expects($this->once())->method('find')->willReturn(new EntityCollection($entities, $type));

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects($this->once())->method('select')->with($expectedSelect)->willReturn($builder);

            return $repo;
        };

        $repos = [
            'PhpComputedPerson' => $makeFullRepo('PhpComputedPerson', ['p1'], [$phpEntity]),
            'CustomNoNamePerson' => $makeFullRepo('CustomNoNamePerson', ['cn1'], [$customNoNameEntity]),
            'SqlComputedPerson' => $makeNarrowRepo('SqlComputedPerson', ['id', 'name'], [
                $this->createForeignEntity('SqlComputedPerson', 's1', 'Grace Hopper'),
            ]),
            'RelationComputedPerson' => $makeNarrowRepo('RelationComputedPerson', ['id', 'name'], [
                $this->createForeignEntity('RelationComputedPerson', 'r1', 'Foreign Corp'),
            ]),
        ];

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => isset($repos[$type]));
        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnCallback(fn (string $type): RDBRepository => $repos[$type]);

        $this->loader->processBatch([$ePhp, $eNoName, $eSql, $eRel], Params::create());

        $this->assertSame('Ada Lovelace', $ePhp->get('personStringData'));
        $this->assertSame('Code-42', $eNoName->get('personStringData'));
        $this->assertSame('Grace Hopper', $eSql->get('personStringData'));
        $this->assertSame('Foreign Corp', $eRel->get('personStringData'));
    }

    public function testProcessBatchToEmailAddressesPrefixRelationConditionsHandlesWhitespaceOrExpressionAndArrayValues(): void
    {
        $emailRaw = $this->rawDefsMap['Email'];
        $emailRaw['relations']['toEmailAddresses']['conditions'] = [
            'addressType' => 'to',
            'OR' => [
                ['scope' => 'primary'],
                ['scope' => 'secondary'],
            ],
            'OR ' => [
                ['tag' => 'vip'],
                ['@relation.tag' => 'internal'],
            ],
            'NOT ' => [
                'archived' => true,
            ],
            'colA' => Expression::column('@relation.colB'),
            'emailAddressId=s' => [
                'from' => 'EmailAddress',
                'select' => ['id'],
                'whereClause' => [
                    'id:' => '@relation.emailAddressId',
                ],
            ],
        ];
        $this->rebuildDefs(['Email' => $emailRaw]);

        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                return $this->createStatement([]);
            });

        $email = $this->createEmail('e1', ['fromEmailAddressId' => 'userEa1']);
        $this->loader->processBatch([$email], Params::create());

        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();

        $mysqlSql = $mysqlComposer->composeSelect($executedQueries[0]);
        $pgSql = $pgComposer->composeSelect($executedQueries[0]);

        $this->assertStringContainsString("(emailEmailAddress.scope = 'primary' OR emailEmailAddress.scope = 'secondary')", $mysqlSql);
        $this->assertStringContainsString("(emailEmailAddress.tag = 'vip' OR emailEmailAddress.tag = 'internal')", $mysqlSql);
        $this->assertStringContainsString('NOT (emailEmailAddress.archived = 1)', $mysqlSql);
        $this->assertStringContainsString('emailEmailAddress.col_a = emailEmailAddress.col_b', $mysqlSql);
        $this->assertStringContainsString('email_address.id = emailEmailAddress.email_address_id', $mysqlSql);
        $this->assertStringNotContainsString('emailEmailAddress.OR', $mysqlSql);
        $this->assertStringNotContainsString('emailEmailAddress.o_r', $mysqlSql);
        $this->assertStringNotContainsString('emailEmailAddress.n_o_t', $mysqlSql);
        $this->assertStringNotContainsString('@relation.', $mysqlSql);

        $this->assertStringContainsString('("emailEmailAddress"."scope" = \'primary\' OR "emailEmailAddress"."scope" = \'secondary\')', $pgSql);
        $this->assertStringContainsString('("emailEmailAddress"."tag" = \'vip\' OR "emailEmailAddress"."tag" = \'internal\')', $pgSql);
        $this->assertStringContainsString('NOT ("emailEmailAddress"."archived" = true)', $pgSql);
        $this->assertStringContainsString('"emailEmailAddress"."col_a" = "emailEmailAddress"."col_b"', $pgSql);
        $this->assertStringContainsString('"email_address"."id" = "emailEmailAddress"."email_address_id"', $pgSql);
        $this->assertStringNotContainsString('"emailEmailAddress"."OR"', $pgSql);
        $this->assertStringNotContainsString('"emailEmailAddress"."o_r"', $pgSql);
        $this->assertStringNotContainsString('"emailEmailAddress"."n_o_t"', $pgSql);
        $this->assertStringNotContainsString('@relation.', $pgSql);
    }

    /**
     * @param array<string, mixed> $values
     * @param string[] $fallbackIds
     * @param array<string, string> $fallbackNames
     * @param array<int, string> $calledFields
     */
    private function createLoadLinkMultipleSpyEmail(
        ?string $id,
        array $values,
        array $fallbackIds,
        array $fallbackNames,
        array &$calledFields,
    ): Email {
        $defs = [
            'attributes' => $this->rawDefsMap['Email']['attributes'],
            'relations' => $this->rawDefsMap['Email']['relations'],
        ];

        $onLoad = static function (string $field) use (&$calledFields): void {
            $calledFields[] = $field;
        };

        $email = new class ($defs, $fallbackIds, $fallbackNames, $onLoad) extends Email {
            /**
             * @param array<string, mixed> $defs
             * @param string[] $fallbackIds
             * @param array<string, string> $fallbackNames
             * @param \Closure(string): void $onLoad
             */
            public function __construct(
                array $defs,
                private array $fallbackIds,
                private array $fallbackNames,
                private \Closure $onLoad,
            ) {
                parent::__construct('Email', $defs);
            }

            public function loadLinkMultipleField(string $field, ?array $columns = null): void
            {
                ($this->onLoad)($field);
                $this->setLinkMultipleFieldData($field, $this->fallbackIds, (object) $this->fallbackNames);
            }
        };

        if ($id !== null) {
            $email->set('id', $id);
        }

        if ($values !== []) {
            $email->set($values);
        }

        $email->setAsNotNew();
        $email->setAsFetched();

        return $email;
    }

    private function mockSingleAddressUnresolvedEntityEmailAddress(): void
    {
        $eeaBuilder = $this->createMock(RDBSelectBuilder::class);
        $eeaBuilder->method('sth')->willReturnSelf();
        $eeaBuilder->method('select')->willReturnSelf();
        $eeaBuilder->method('where')->willReturnSelf();
        $eeaBuilder->method('order')->willReturnSelf();
        $eeaBuilder->method('limit')->with(0, 20)->willReturnSelf();
        $eeaBuilder->method('find')->willReturn(new EntityCollection([], 'EntityEmailAddress'));

        $eeaRepo = $this->createMock(RDBRepository::class);
        $eeaRepo->method('sth')->willReturn($eeaBuilder);
        $this->entityManager->method('getRDBRepository')->with('EntityEmailAddress')->willReturn($eeaRepo);
    }

    public function testProcessBatchFallsBackToLoadLinkMultipleWhenToEmailAddressesTypesExists(): void
    {
        $emailRaw = $this->rawDefsMap['Email'];
        $emailRaw['attributes']['toEmailAddressesTypes'] = [
            'type' => AttributeType::JSON_OBJECT,
            'notStorable' => true,
        ];
        $this->rebuildDefs(['Email' => $emailRaw]);

        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);
        $this->queryExecutor->expects($this->never())->method('execute');
        $this->mockSingleAddressUnresolvedEntityEmailAddress();

        $sentCalls = [];
        $recvCalls = [];

        $sentEmail = $this->createLoadLinkMultipleSpyEmail(
            'e1',
            ['fromEmailAddressId' => 'userEa1'],
            ['eaRecip'],
            ['eaRecip' => 'recip@test.com'],
            $sentCalls,
        );
        $receivedEmail = $this->createLoadLinkMultipleSpyEmail(
            'e2',
            ['fromEmailAddressId' => 'eaRecip', 'fromEmailAddressName' => 'recip@test.com'],
            [],
            [],
            $recvCalls,
        );

        $this->loader->processBatch([$sentEmail, $receivedEmail], Params::create());

        $this->assertSame(['toEmailAddresses'], $sentCalls);
        $this->assertSame([], $recvCalls);
        $this->assertSame('To: recip@test.com', $sentEmail->get('personStringData'));
        $this->assertSame('recip@test.com', $receivedEmail->get('personStringData'));
    }

    public function testProcessBatchFallsBackToLoadLinkMultipleWhenToEmailAddressesFieldHasColumns(): void
    {
        $emailRaw = $this->rawDefsMap['Email'];
        $emailRaw['fields'] = [
            'toEmailAddresses' => [
                'type' => 'linkMultiple',
                'columns' => [
                    'role' => 'addressRole',
                ],
            ],
        ];
        $this->rebuildDefs(['Email' => $emailRaw]);

        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);
        $this->queryExecutor->expects($this->never())->method('execute');
        $this->mockSingleAddressUnresolvedEntityEmailAddress();

        $calledFields = [];
        $sentEmail = $this->createLoadLinkMultipleSpyEmail(
            'e1',
            ['fromEmailAddressId' => 'userEa1'],
            ['eaRecip'],
            ['eaRecip' => 'columns@test.com'],
            $calledFields,
        );

        $this->loader->processBatch([$sentEmail], Params::create());

        $this->assertSame(['toEmailAddresses'], $calledFields);
        $this->assertSame('To: columns@test.com', $sentEmail->get('personStringData'));
    }

    public function testProcessBatchFallsBackToLoadLinkMultipleWhenToEmailAddressesRelationIsNotManyMany(): void
    {
        $emailRaw = $this->rawDefsMap['Email'];
        $emailRaw['relations']['toEmailAddresses'] = [
            'type' => RelationType::HAS_MANY,
            'entity' => 'EmailAddress',
            'foreignKey' => 'emailId',
        ];
        $this->rebuildDefs(['Email' => $emailRaw]);

        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);
        $this->queryExecutor->expects($this->never())->method('execute');
        $this->mockSingleAddressUnresolvedEntityEmailAddress();

        $calledFields = [];
        $sentEmail = $this->createLoadLinkMultipleSpyEmail(
            'e1',
            ['fromEmailAddressId' => 'userEa1'],
            ['eaRecip'],
            ['eaRecip' => 'hasmany@test.com'],
            $calledFields,
        );

        $this->loader->processBatch([$sentEmail], Params::create());

        $this->assertSame(['toEmailAddresses'], $calledFields);
        $this->assertSame('To: hasmany@test.com', $sentEmail->get('personStringData'));
    }

    public function testProcessBatchFallsBackToLoadLinkMultipleWhenToEmailAddressesForeignEntityIsCustomized(): void
    {
        $emailRaw = $this->rawDefsMap['Email'];
        $emailRaw['relations']['toEmailAddresses']['entity'] = 'CustomEmailAddress';
        $this->rebuildDefs(['Email' => $emailRaw]);

        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);
        $this->queryExecutor->expects($this->never())->method('execute');
        $this->mockSingleAddressUnresolvedEntityEmailAddress();

        $calledFields = [];
        $sentEmail = $this->createLoadLinkMultipleSpyEmail(
            'e1',
            ['fromEmailAddressId' => 'userEa1'],
            ['eaRecip'],
            ['eaRecip' => 'custom-entity@test.com'],
            $calledFields,
        );

        $this->loader->processBatch([$sentEmail], Params::create());

        $this->assertSame(['toEmailAddresses'], $calledFields);
        $this->assertSame('To: custom-entity@test.com', $sentEmail->get('personStringData'));
    }

    public function testProcessBatchFallsBackToLoadLinkMultipleWhenToEmailAddressesKeyIsNotId(): void
    {
        $emailRaw = $this->rawDefsMap['Email'];
        $emailRaw['attributes']['customEmailKey'] = ['type' => AttributeType::VARCHAR];
        $emailRaw['relations']['toEmailAddresses']['key'] = 'customEmailKey';
        $this->rebuildDefs(['Email' => $emailRaw]);

        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);
        $this->queryExecutor->expects($this->never())->method('execute');
        $this->mockSingleAddressUnresolvedEntityEmailAddress();

        $calledFields = [];
        $sentEmail = $this->createLoadLinkMultipleSpyEmail(
            'e1',
            ['fromEmailAddressId' => 'userEa1', 'customEmailKey' => 'ck-1'],
            ['eaRecip'],
            ['eaRecip' => 'custom-key@test.com'],
            $calledFields,
        );

        $this->loader->processBatch([$sentEmail], Params::create());

        $this->assertSame(['toEmailAddresses'], $calledFields);
        $this->assertSame('To: custom-key@test.com', $sentEmail->get('personStringData'));
    }

    public function testProcessBatchSkipsEmptyStringInToEmailAddressesIdsAndPreservesNumericZero(): void
    {
        $emailRaw = $this->rawDefsMap['Email'];
        $emailRaw['attributes']['toEmailAddressesTypes'] = [
            'type' => AttributeType::JSON_OBJECT,
            'notStorable' => true,
        ];
        $this->rebuildDefs(['Email' => $emailRaw]);

        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);
        $this->queryExecutor->expects($this->never())->method('execute');

        $capturedEeaIds = [];
        $this->mockRankedEntityEmailAddressPdo(
            rows: [
                ['email_address_id' => 'ea1', 'entity_type' => 'Contact', 'entity_id' => 'c1'],
            ],
            onExecute: function (array $params) use (&$capturedEeaIds): void {
                $capturedEeaIds = $params;
            },
        );

        $contactBuilder = $this->createMock(RDBSelectBuilder::class);
        $contactBuilder->expects($this->once())->method('where')->with(['id' => ['c1']])->willReturnSelf();
        $contactBuilder->expects($this->once())->method('sth')->willReturnSelf();
        $contactBuilder->expects($this->once())->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Contact', 'c1', 'Alice Smith'),
        ], 'Contact'));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->once())->method('select')->with(['id', 'name'])->willReturn($contactBuilder);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => $type === 'Contact');
        $this->entityManager
            ->method('getRDBRepository')
            ->with('Contact')
            ->willReturn($contactRepo);

        $calledFields = [];
        $sentEmail = $this->createLoadLinkMultipleSpyEmail(
            'e1',
            ['fromEmailAddressId' => 'userEa1'],
            ['', '0', 'ea1'],
            ['0' => 'zero@test.com', 'ea1' => 'alice@test.com'],
            $calledFields,
        );

        $this->loader->processBatch([$sentEmail], Params::create());

        $this->assertSame(['toEmailAddresses'], $calledFields);
        $this->assertSame(['0', 'ea1'], $capturedEeaIds);
        $this->assertSame('To: zero@test.com, Alice Smith', $sentEmail->get('personStringData'));
    }

    public function testBatchLoadToEmailAddressesSkipsEmptyStringIdsFromSqlAndPreservesNumericZero(): void
    {
        $this->mockUserEmailAddresses(['userEa1'], expectedCalls: 1);

        $sentEmail = $this->createEmail('0', ['fromEmailAddressId' => 'userEa1']);

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                ['__emailId' => '0', 'id' => '', 'name' => 'empty-id@test.com'],
                ['__emailId' => '', 'id' => 'eaOrphan', 'name' => 'empty-email@test.com'],
                ['__emailId' => '0', 'id' => '0', 'name' => 'zero@test.com'],
                ['__emailId' => '0', 'id' => 'ea1', 'name' => 'alice@test.com'],
            ]));

        $capturedEeaIds = [];
        $this->mockRankedEntityEmailAddressPdo(
            rows: [
                ['email_address_id' => 'ea1', 'entity_type' => 'Contact', 'entity_id' => 'c1'],
            ],
            onExecute: function (array $params) use (&$capturedEeaIds): void {
                $capturedEeaIds = $params;
            },
        );

        $contactBuilder = $this->createMock(RDBSelectBuilder::class);
        $contactBuilder->expects($this->once())->method('where')->with(['id' => ['c1']])->willReturnSelf();
        $contactBuilder->expects($this->once())->method('sth')->willReturnSelf();
        $contactBuilder->expects($this->once())->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Contact', 'c1', 'Alice Smith'),
        ], 'Contact'));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->once())->method('select')->with(['id', 'name'])->willReturn($contactBuilder);

        $this->entityManager
            ->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => $type === 'Contact');
        $this->entityManager
            ->method('getRDBRepository')
            ->with('Contact')
            ->willReturn($contactRepo);

        $this->loader->processBatch([$sentEmail], Params::create());

        $this->assertSame(['0', 'ea1'], $capturedEeaIds);
        $this->assertSame(['0', 'ea1'], $sentEmail->get('toEmailAddressesIds'));
        $this->assertEquals(
            (object) ['0' => 'zero@test.com', 'ea1' => 'alice@test.com'],
            $sentEmail->get('toEmailAddressesNames'),
        );
        $this->assertSame('To: zero@test.com, Alice Smith', $sentEmail->get('personStringData'));
    }
}
