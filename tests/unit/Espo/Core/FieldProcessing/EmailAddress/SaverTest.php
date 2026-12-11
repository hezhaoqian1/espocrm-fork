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

namespace tests\unit\Espo\Core\FieldProcessing\EmailAddress;

use Espo\Core\ApplicationState;
use Espo\Core\FieldProcessing\EmailAddress\AccessChecker;
use Espo\Core\FieldProcessing\EmailAddress\Loader;
use Espo\Core\FieldProcessing\EmailAddress\Saver;
use Espo\Core\FieldProcessing\Saver\Params;
use Espo\Core\HookManager;
use Espo\Core\ORM\EntityFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Repositories\Database;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\EmailAddress;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\Mapper;
use Espo\ORM\Mapper\RDBMapper;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SaverTest extends TestCase
{
    private EntityManager&MockObject $entityManager;
    private ApplicationState&MockObject $applicationState;
    private AccessChecker&MockObject $accessChecker;
    private Loader&MockObject $loader;
    private EmailAddressRepository&MockObject $emailAddressRepo;
    private QueryExecutor&MockObject $queryExecutor;
    private Mapper&MockObject $mapper;
    private Saver $saver;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->applicationState = $this->createMock(ApplicationState::class);
        $this->accessChecker = $this->createMock(AccessChecker::class);
        $this->loader = $this->createMock(Loader::class);
        $this->emailAddressRepo = $this->createMock(EmailAddressRepository::class);
        $this->queryExecutor = $this->createMock(QueryExecutor::class);
        $this->mapper = $this->createMock(Mapper::class);

        $entityDefs = EntityDefs::fromRaw([
            'fields' => [
                'emailAddress' => [
                    'type' => FieldType::EMAIL,
                ],
            ],
        ], 'Contact');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($entityDefs);

        $this->entityManager->method('getDefs')->willReturn($defs);
        $this->entityManager->method('getRepository')
            ->with(EmailAddress::ENTITY_TYPE)
            ->willReturn($this->emailAddressRepo);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $this->entityManager->method('getMapper')->willReturn($this->mapper);

        $this->saver = new Saver(
            $this->entityManager,
            $this->applicationState,
            $this->accessChecker,
            $this->loader,
        );
    }

    private function createContact(string $id, bool $isNew): BaseEntity
    {
        $entity = new BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'emailAddress' => ['type' => Entity::VARCHAR],
                'emailAddressData' => ['type' => Entity::JSON_ARRAY],
                'emailAddressIsOptedOut' => ['type' => Entity::BOOL],
                'emailAddressIsInvalid' => ['type' => Entity::BOOL],
            ],
        ]);
        $entity->set('id', $id);

        if (!$isNew) {
            $entity->setAsNotNew();
        }

        return $entity;
    }

    private function createEmailAddressEntity(
        ?string $id = null,
        ?string $name = null,
        bool $optOut = false,
        bool $invalid = false,
    ): EmailAddress {
        $entity = new EmailAddress(EmailAddress::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'lower' => ['type' => Entity::VARCHAR],
                'optOut' => ['type' => Entity::BOOL],
                'invalid' => ['type' => Entity::BOOL],
            ],
        ]);

        if ($id !== null) {
            $entity->set('id', $id);
        }

        if ($name !== null) {
            $entity->setAddress($name);
        }

        $entity->setOptedOut($optOut);
        $entity->setInvalid($invalid);

        return $entity;
    }

    private function createGeneratedIdParams(string $id): Params
    {
        return Params::create()->withRawOptions([
            Database::OPTION_GENERATED_ID => $id,
        ]);
    }

    private function createEntityEmailAddressStub(): BaseEntity
    {
        return new BaseEntity(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS, [
            'attributes' => [
                'entityId' => ['type' => Entity::ID],
                'entityType' => ['type' => Entity::VARCHAR],
                'emailAddressId' => ['type' => Entity::ID],
                'primary' => ['type' => Entity::BOOL],
                'deleted' => ['type' => Entity::BOOL],
            ],
        ]);
    }

    public function testStoreDataNewEntitySkipsRedundantPrimaryLookupAndUpdates(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'Primary@Test.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
            (object) ['emailAddress' => 'second@test.com', 'primary' => false, 'optOut' => false, 'invalid' => false],
        ]);

        $this->emailAddressRepo
            ->expects($this->exactly(2))
            ->method('getByAddress')
            ->willReturn(null);

        $createdCount = 0;

        $this->entityManager
            ->method('getNewEntity')
            ->willReturnCallback(function (string $entityType): Entity {
                if ($entityType === EmailAddress::ENTITY_TYPE) {
                    return $this->createEmailAddressEntity();
                }

                return $this->createEntityEmailAddressStub();
            });

        $this->entityManager
            ->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity) use (&$createdCount): void {
                $createdCount++;
                $entity->set('id', 'ea-' . $createdCount);
            });

        $upserted = [];

        $this->mapper
            ->expects($this->exactly(2))
            ->method('insertOnDuplicateUpdate')
            ->willReturnCallback(function (Entity $entity, array $cols) use (&$upserted): void {
                $this->assertEquals(['primary', Attribute::DELETED], $cols);
                $upserted[$entity->get('emailAddressId')] = [
                    'primary' => $entity->get('primary'),
                    'deleted' => $entity->get(Attribute::DELETED),
                ];
            });

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertSame('primary@test.com', $contact->get('emailAddress'));
        $this->assertSame([
            'ea-1' => ['primary' => true, 'deleted' => false],
            'ea-2' => ['primary' => false, 'deleted' => false],
        ], $upserted);
    }

    public function testStoreDataExistingRecordUnchangedSkipsAccessCheckAndSave(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'Shared@Test.com', 'primary' => true, 'optOut' => true, 'invalid' => false],
        ]);

        $existing = $this->createEmailAddressEntity('ea-shared', 'Shared@Test.com', true, false);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('getByAddress')
            ->with('shared@test.com')
            ->willReturn($existing);

        $this->applicationState->expects($this->never())->method('hasUser');
        $this->accessChecker->expects($this->never())->method('checkEdit');
        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $this->mapper
            ->expects($this->once())
            ->method('insertOnDuplicateUpdate')
            ->with(
                $this->callback(fn (Entity $e): bool =>
                    $e->get('emailAddressId') === 'ea-shared' &&
                    $e->get('primary') === true &&
                    $e->get(Attribute::DELETED) === false
                ),
                ['primary', Attribute::DELETED]
            );

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertSame('shared@test.com', $contact->get('emailAddress'));
    }

    public function testStoreDataExistingRecordChangedChecksAccessAndSaves(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'shared@test.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);

        $existing = $this->createEmailAddressEntity('ea-shared', 'Shared@Test.com', false, false);
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('getByAddress')
            ->with('shared@test.com')
            ->willReturn($existing);

        $this->applicationState->method('hasUser')->willReturn(true);
        $this->applicationState->method('getUser')->willReturn($user);
        $this->accessChecker
            ->expects($this->once())
            ->method('checkEdit')
            ->with($user, $existing, $contact)
            ->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $this->applicationState->method('hasUser')->willReturn(true);
        $this->applicationState->method('getUser')->willReturn($user);
        $this->accessChecker->method('checkEdit')->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->with($existing);

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertSame('shared@test.com', $existing->getAddress());
    }

    public function testStoreDataExistingEntityNewPrimaryRunsOnlyUpdate1ExcludingPrimary(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'new@test.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
            (object) ['emailAddress' => 'old@test.com', 'primary' => false, 'optOut' => false, 'invalid' => false],
        ]);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('getEmailAddressData')
            ->with($contact)
            ->willReturn([
                (object) [
                    'emailAddress' => 'old@test.com',
                    'lower' => 'old@test.com',
                    'primary' => true,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ]);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('getByAddress')
            ->with('new@test.com')
            ->willReturn(null);

        $this->entityManager
            ->method('getNewEntity')
            ->willReturnCallback(function (string $entityType): Entity {
                if ($entityType === EmailAddress::ENTITY_TYPE) {
                    return $this->createEmailAddressEntity();
                }

                return $this->createEntityEmailAddressStub();
            });

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'ea-new');
            });

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');

        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            });

        $this->saver->process($contact, Params::create());

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $raw = $executedQueries[0]->getRaw();
        $this->assertSame(['primary' => false], $raw['set']);
        $this->assertSame('ea-new', $raw['whereClause']['emailAddressId!=']);
    }

    public function testStoreDataExistingEntityPromoteUpdatedSecondaryReusesUpdatedId(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'b@test.com', 'primary' => true, 'optOut' => true, 'invalid' => false],
            (object) ['emailAddress' => 'a@test.com', 'primary' => false, 'optOut' => false, 'invalid' => false],
        ]);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('getEmailAddressData')
            ->with($contact)
            ->willReturn([
                (object) [
                    'emailAddress' => 'a@test.com',
                    'lower' => 'a@test.com',
                    'primary' => true,
                    'optOut' => false,
                    'invalid' => false,
                ],
                (object) [
                    'emailAddress' => 'b@test.com',
                    'lower' => 'b@test.com',
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ]);

        $eaB = $this->createEmailAddressEntity('ea-b', 'b@test.com', false, false);
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('getByAddress')
            ->with('b@test.com')
            ->willReturn($eaB);

        $this->applicationState->method('hasUser')->willReturn(true);
        $this->applicationState->method('getUser')->willReturn($user);
        $this->accessChecker->method('checkEdit')->willReturn(true);
        $this->entityManager->expects($this->once())->method('saveEntity')->with($eaB);

        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            });

        $this->saver->process($contact, Params::create());

        $this->assertCount(2, $executedQueries);
        $raw1 = $executedQueries[0]->getRaw();
        $raw2 = $executedQueries[1]->getRaw();
        $this->assertSame(['primary' => false], $raw1['set']);
        $this->assertSame('ea-b', $raw1['whereClause']['emailAddressId!=']);
        $this->assertSame(['primary' => true], $raw2['set']);
        $this->assertSame('ea-b', $raw2['whereClause']['emailAddressId']);
    }

    public function testStorePrimaryNewEntitySingleUpsertNoLoaderAndNoRedundantMarkCalls(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddress', 'New@Test.com');
        $contact->set('emailAddressIsOptedOut', true);
        $contact->set('emailAddressIsInvalid', true);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('where')
            ->with(['lower' => 'new@test.com'])
            ->willReturn($selectBuilder);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('getNew')
            ->willReturnCallback(fn () => $this->createEmailAddressEntity());

        $this->emailAddressRepo->expects($this->never())->method('markAddressOptedOut');
        $this->emailAddressRepo->expects($this->never())->method('markAddressInvalid');

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'ea-new');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $this->mapper
            ->expects($this->once())
            ->method('insertOnDuplicateUpdate')
            ->with(
                $this->callback(fn (Entity $e): bool =>
                    $e->get('entityId') === 'c1' &&
                    $e->get('entityType') === 'Contact' &&
                    $e->get('emailAddressId') === 'ea-new' &&
                    $e->get('primary') === true &&
                    $e->get(Attribute::DELETED) === false
                ),
                ['primary', Attribute::DELETED]
            );

        $this->loader->expects($this->never())->method('process');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $expected = [
            (object) [
                'emailAddress' => 'New@Test.com',
                'lower' => 'new@test.com',
                'primary' => true,
                'optOut' => true,
                'invalid' => true,
            ],
        ];

        $this->assertEquals($expected, $contact->get('emailAddressData'));
        $this->assertSame([], $contact->getFetched('emailAddressData'));
    }

    public function testStorePrimaryNewEntityWithExistingAddressUpdatesFlagsOnceAndSkipsLoader(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddress', 'exist@test.com');
        $contact->set('emailAddressIsOptedOut', true);
        $contact->set('emailAddressIsInvalid', true);

        $existing = $this->createEmailAddressEntity('ea-exist', 'Exist@Test.com', false, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($existing);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('where')
            ->with(['lower' => 'exist@test.com'])
            ->willReturn($selectBuilder);

        $this->emailAddressRepo->expects($this->never())->method('markAddressOptedOut');
        $this->emailAddressRepo->expects($this->never())->method('markAddressInvalid');

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $this->applicationState->method('hasUser')->willReturn(true);
        $this->applicationState->method('getUser')->willReturn($user);
        $this->accessChecker->method('checkEdit')->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->with($existing);

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->never())->method('process');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertTrue($existing->isOptedOut());
        $this->assertTrue($existing->isInvalid());
        $this->assertEquals([
            (object) [
                'emailAddress' => 'Exist@Test.com',
                'lower' => 'exist@test.com',
                'primary' => true,
                'optOut' => true,
                'invalid' => true,
            ],
        ], $contact->get('emailAddressData'));
        $this->assertSame([], $contact->getFetched('emailAddressData'));
    }

    public function testStorePrimaryNewEntityEmptyAddressPerformsZeroQueries(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddress', '   ');

        $this->loader->expects($this->never())->method('process');
        $this->mapper->expects($this->never())->method('insertOnDuplicateUpdate');
        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertSame([], $contact->get('emailAddressData'));
        $this->assertSame([], $contact->getFetched('emailAddressData'));
    }

    public function testStorePrimaryExistingEntityUnchangedWithDataLoadedShortCircuits(): void
    {
        $contact = $this->createContact('c1', false);
        $data = [
            (object) [
                'emailAddress' => 'a@test.com',
                'lower' => 'a@test.com',
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
        ];
        $contact->set('emailAddress', 'a@test.com');
        $contact->set('emailAddressData', $data);
        $contact->set('emailAddressIsOptedOut', false);
        $contact->set('emailAddressIsInvalid', false);
        $contact->setAsFetched();
        $contact->set('emailAddress', ' a@test.com ');

        $this->loader->expects($this->never())->method('process');
        $this->mapper->expects($this->never())->method('insertOnDuplicateUpdate');
        $this->queryExecutor->expects($this->never())->method('execute');
        $this->emailAddressRepo->expects($this->never())->method('markAddressOptedOut');
        $this->emailAddressRepo->expects($this->never())->method('markAddressInvalid');

        $this->saver->process($contact, Params::create());
    }

    public function testStorePrimaryExistingEntityUnchangedWithoutDataLoadedDoesNotShortCircuit(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddress', 'a@test.com');
        $contact->setAsFetched();

        $this->loader->expects($this->exactly(2))->method('process');

        $this->saver->process($contact, Params::create());
    }

    public function testStorePrimaryExistingEntityOptOutChangedDoesNotShortCircuit(): void
    {
        $contact = $this->createContact('c1', false);
        $data = [
            (object) [
                'emailAddress' => 'a@test.com',
                'lower' => 'a@test.com',
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
        ];
        $contact->set('emailAddress', 'a@test.com');
        $contact->set('emailAddressData', $data);
        $contact->set('emailAddressIsOptedOut', false);
        $contact->setAsFetched();
        $contact->set('emailAddressIsOptedOut', true);

        $this->loader->expects($this->exactly(2))->method('process');
        $this->emailAddressRepo
            ->expects($this->once())
            ->method('markAddressOptedOut')
            ->with('a@test.com', true);

        $this->saver->process($contact, Params::create());
    }

    public function testStoreDataExistingRecordChangedAndForbiddenReverts(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'shared@test.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);

        $existing = $this->createEmailAddressEntity('ea-shared', 'shared@test.com', true, true);
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('getByAddress')
            ->with('shared@test.com')
            ->willReturn($existing);

        $this->applicationState->method('hasUser')->willReturn(true);
        $this->applicationState->method('getUser')->willReturn($user);
        $this->accessChecker
            ->expects($this->once())
            ->method('checkEdit')
            ->with($user, $existing, $contact)
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());
        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $data = $contact->get('emailAddressData');
        $this->assertTrue($data[0]->optOut);
        $this->assertTrue($data[0]->invalid);
    }

    public function testStoreDataExistingEntityPromoteUnchangedSecondaryFallsBackToLookup(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'b@test.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
            (object) ['emailAddress' => 'a@test.com', 'primary' => false, 'optOut' => false, 'invalid' => false],
        ]);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('getEmailAddressData')
            ->with($contact)
            ->willReturn([
                (object) [
                    'emailAddress' => 'a@test.com',
                    'lower' => 'a@test.com',
                    'primary' => true,
                    'optOut' => false,
                    'invalid' => false,
                ],
                (object) [
                    'emailAddress' => 'b@test.com',
                    'lower' => 'b@test.com',
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ]);

        $eaB = $this->createEmailAddressEntity('ea-b', 'b@test.com', false, false);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('getByAddress')
            ->with('b@test.com')
            ->willReturn($eaB);

        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            });

        $this->saver->process($contact, Params::create());

        $this->assertCount(2, $executedQueries);
        $this->assertSame('ea-b', $executedQueries[0]->getRaw()['whereClause']['emailAddressId!=']);
        $this->assertSame('ea-b', $executedQueries[1]->getRaw()['whereClause']['emailAddressId']);
    }

    public function testStorePrimaryNewEntityWithExistingAddressMatchingFlagsDoesNotSave(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddress', 'exist@test.com');
        $contact->set('emailAddressIsOptedOut', true);
        $contact->set('emailAddressIsInvalid', false);

        $existing = $this->createEmailAddressEntity('ea-exist', 'exist@test.com', true, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($existing);

        $this->emailAddressRepo->method('where')->willReturn($selectBuilder);
        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());
        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->never())->method('process');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));
    }

    public function testStorePrimaryExistingEntityChangedAddressReplacesPrimaryViaUpsert(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddress', 'old@test.com');
        $contact->setAsFetched();
        $contact->set('emailAddress', 'new@test.com');

        $eaOld = $this->createEmailAddressEntity('ea-old', 'old@test.com', false, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->emailAddressRepo->method('where')->with(['lower' => 'new@test.com'])->willReturn($selectBuilder);
        $this->emailAddressRepo->method('getNew')->willReturnCallback(fn () => $this->createEmailAddressEntity());
        $this->emailAddressRepo->expects($this->once())->method('getByAddress')->with('old@test.com')->willReturn($eaOld);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($eaOld, ['skipHooks' => true]);
        $relation->expects($this->never())->method('relate');

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'emailAddresses')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $e): void {
                $e->set('id', 'ea-new');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $this->mapper
            ->expects($this->once())
            ->method('insertOnDuplicateUpdate')
            ->with(
                $this->callback(fn (Entity $e): bool =>
                    $e->get('emailAddressId') === 'ea-new' &&
                    $e->get('primary') === true &&
                    $e->get(Attribute::DELETED) === false
                ),
                ['primary', Attribute::DELETED]
            );

        $this->queryExecutor->expects($this->never())->method('execute');
        $this->loader
            ->expects($this->exactly(2))
            ->method('process')
            ->willReturnCallback(function (Entity $entity): void {
                if (!$entity->has('emailAddressData')) {
                    $entity->set('emailAddressData', [
                        (object) [
                            'emailAddress' => 'old@test.com',
                            'lower' => 'old@test.com',
                            'primary' => true,
                            'optOut' => false,
                            'invalid' => false,
                        ],
                    ]);
                }
            });

        $this->saver->process($contact, Params::create());
    }

    public function testStorePrimaryExistingEntityChangedAddressDoesNotWipeSharedFlags(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddress', 'old@test.com');
        $contact->set('emailAddressIsOptedOut', false);
        $contact->set('emailAddressIsInvalid', false);
        $contact->setAsFetched();
        $contact->set('emailAddress', 'shared-optedout@test.com');

        $eaOld = $this->createEmailAddressEntity('ea-old', 'old@test.com', false, false);
        $eaShared = $this->createEmailAddressEntity('ea-shared', 'shared-optedout@test.com', true, true);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($eaShared);

        $this->emailAddressRepo->method('where')->with(['lower' => 'shared-optedout@test.com'])->willReturn($selectBuilder);
        $this->emailAddressRepo->expects($this->once())->method('getByAddress')->with('old@test.com')->willReturn($eaOld);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($eaOld, ['skipHooks' => true]);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'emailAddresses')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());
        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->exactly(2))->method('process');

        $this->saver->process($contact, Params::create());

        $this->assertTrue($eaShared->isOptedOut());
        $this->assertTrue($eaShared->isInvalid());
    }

    public function testStorePrimaryExistingEntityWithFlagsChangedAddressDoesNotPoisonCleanSharedRecord(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddress', 'bad@test.com');
        $contact->set('emailAddressIsOptedOut', true);
        $contact->set('emailAddressIsInvalid', true);
        $contact->setAsFetched();
        $contact->set('emailAddress', 'clean-shared@test.com');

        $eaOld = $this->createEmailAddressEntity('ea-old', 'bad@test.com', true, true);
        $eaClean = $this->createEmailAddressEntity('ea-clean', 'clean-shared@test.com', false, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($eaClean);

        $this->emailAddressRepo->method('where')->with(['lower' => 'clean-shared@test.com'])->willReturn($selectBuilder);
        $this->emailAddressRepo->expects($this->once())->method('getByAddress')->with('bad@test.com')->willReturn($eaOld);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($eaOld, ['skipHooks' => true]);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'emailAddresses')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());
        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->exactly(2))->method('process');

        $this->saver->process($contact, Params::create());

        $this->assertFalse($eaClean->isOptedOut());
        $this->assertFalse($eaClean->isInvalid());
    }

    public function testStorePrimaryExistingEntityChangedAddressAndExplicitFlagsUpdatesSharedRecord(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddress', 'old@test.com');
        $contact->set('emailAddressIsOptedOut', false);
        $contact->set('emailAddressIsInvalid', false);
        $contact->setAsFetched();
        $contact->set('emailAddress', 'shared@test.com');
        $contact->set('emailAddressIsOptedOut', true);
        $contact->set('emailAddressIsInvalid', true);

        $eaOld = $this->createEmailAddressEntity('ea-old', 'old@test.com', false, false);
        $eaShared = $this->createEmailAddressEntity('ea-shared', 'shared@test.com', false, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($eaShared);

        $this->emailAddressRepo->method('where')->with(['lower' => 'shared@test.com'])->willReturn($selectBuilder);
        $this->emailAddressRepo->expects($this->once())->method('getByAddress')->with('old@test.com')->willReturn($eaOld);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($eaOld, ['skipHooks' => true]);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'emailAddresses')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $this->applicationState->method('hasUser')->willReturn(true);
        $this->applicationState->method('getUser')->willReturn($user);
        $this->accessChecker->method('checkEdit')->willReturn(true);

        $this->entityManager->expects($this->once())->method('saveEntity')->with($eaShared);
        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());
        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->exactly(2))->method('process');

        $this->saver->process($contact, Params::create());

        $this->assertTrue($eaShared->isOptedOut());
        $this->assertTrue($eaShared->isInvalid());
    }

    public function testStoreDataKeepNewSecondSaveDemotesPriorPrimary(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'first@test.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);

        $this->emailAddressRepo->method('getByAddress')->willReturn(null);

        $createdCount = 0;

        $this->entityManager
            ->method('getNewEntity')
            ->willReturnCallback(function (string $entityType): Entity {
                if ($entityType === EmailAddress::ENTITY_TYPE) {
                    return $this->createEmailAddressEntity();
                }

                return $this->createEntityEmailAddressStub();
            });

        $this->entityManager
            ->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity) use (&$createdCount): void {
                $createdCount++;
                $entity->set('id', 'ea-' . $createdCount);
            });

        $this->mapper->expects($this->exactly(2))->method('insertOnDuplicateUpdate');

        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            });

        // Save #1 (first new save): must NOT run update1.
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));
        $this->assertCount(0, $executedQueries);

        // Save #2 (KEEP_NEW / re-entrant while $contact->isNew() is still true): MUST demote prior primary.
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'second@test.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $raw = $executedQueries[0]->getRaw();
        $this->assertSame(['primary' => false], $raw['set']);
        $this->assertSame('ea-2', $raw['whereClause']['emailAddressId!=']);
    }

    public function testStorePrimaryThenStoreDataKeepNewDemotesPriorPrimary(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddress', 'first@test.com');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->emailAddressRepo->method('where')->with(['lower' => 'first@test.com'])->willReturn($selectBuilder);
        $this->emailAddressRepo->method('getNew')->willReturnCallback(fn () => $this->createEmailAddressEntity());
        $this->emailAddressRepo->method('getByAddress')->with('second@test.com')->willReturn(null);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $createdCount = 0;

        $this->entityManager
            ->method('getNewEntity')
            ->willReturnCallback(function (string $entityType): Entity {
                if ($entityType === EmailAddress::ENTITY_TYPE) {
                    return $this->createEmailAddressEntity();
                }

                return $this->createEntityEmailAddressStub();
            });

        $this->entityManager
            ->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity) use (&$createdCount): void {
                $createdCount++;
                $entity->set('id', 'ea-' . $createdCount);
            });

        $this->mapper->expects($this->exactly(2))->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->never())->method('process');

        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            });

        // Save #1 via scalar emailAddress (KEEP_NEW keeps isNew() === true).
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));
        $this->assertCount(0, $executedQueries);

        // Save #2 via emailAddressData while still isNew() === true.
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'second@test.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $raw = $executedQueries[0]->getRaw();
        $this->assertSame(['primary' => false], $raw['set']);
        $this->assertSame('ea-2', $raw['whereClause']['emailAddressId!=']);
    }

    public function testStorePrimaryKeepNewSecondScalarSaveDemotesPriorPrimaryAndReloadsData(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddress', 'first@test.com');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->emailAddressRepo->method('where')->willReturn($selectBuilder);
        $this->emailAddressRepo->method('getNew')->willReturnCallback(fn () => $this->createEmailAddressEntity());

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $createdCount = 0;

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $this->entityManager
            ->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity) use (&$createdCount): void {
                $createdCount++;
                $entity->set('id', 'ea-' . $createdCount);
            });

        $this->mapper->expects($this->exactly(2))->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->once())->method('process');

        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            });

        // Save #1 via scalar emailAddress (KEEP_NEW keeps isNew() === true).
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));
        $this->assertCount(0, $executedQueries);

        // Save #2 via scalar emailAddress while still isNew() === true.
        $contact->clear('emailAddressData');
        $contact->set('emailAddress', 'second@test.com');
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $raw = $executedQueries[0]->getRaw();
        $this->assertSame(['primary' => false], $raw['set']);
        $this->assertSame('ea-2', $raw['whereClause']['emailAddressId!=']);
    }

    public function testStorePrimaryKeepNewNonEmptyThenEmptyScalarSaveReloadsData(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddress', 'first@test.com');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->emailAddressRepo->method('where')->with(['lower' => 'first@test.com'])->willReturn($selectBuilder);
        $this->emailAddressRepo->method('getNew')->willReturnCallback(fn () => $this->createEmailAddressEntity());

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'ea-1');
            });

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');

        $this->loader
            ->expects($this->once())
            ->method('process')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('emailAddressData', [
                    (object) [
                        'emailAddress' => 'first@test.com',
                        'lower' => 'first@test.com',
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                ]);
            });

        // Save #1 via scalar emailAddress (KEEP_NEW keeps isNew() === true).
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        // Save #2 clears scalar emailAddress while KEEP_NEW keeps isNew() === true and fetched emailAddress is unset.
        $contact->clear('emailAddressData');
        $contact->set('emailAddress', '');
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertCount(1, $contact->get('emailAddressData'));
        $this->assertSame('first@test.com', $contact->get('emailAddressData')[0]->emailAddress);
    }

    public function testUpdateExistingEntityWithFlagsToBrandNewAddressDoesNotPoisonFlags(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddress', 'bounced-old@test.com');
        $contact->set('emailAddressIsOptedOut', true);
        $contact->set('emailAddressIsInvalid', true);
        $contact->setAsFetched();

        // Update only emailAddress to a brand-new address without touching optOut/invalid flags.
        $contact->set('emailAddress', 'brand-new@test.com');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $createdAddress = $this->createEmailAddressEntity();
        $oldAddress = $this->createEmailAddressEntity('ea-old', 'bounced-old@test.com', true, true);

        $this->emailAddressRepo->method('where')->with(['lower' => 'brand-new@test.com'])->willReturn($selectBuilder);
        $this->emailAddressRepo->method('getNew')->willReturn($createdAddress);
        $this->emailAddressRepo->method('getByAddress')->with('bounced-old@test.com')->willReturn($oldAddress);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->with($createdAddress)
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'ea-new');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($oldAddress, [SaveOption::SKIP_HOOKS => true]);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'emailAddresses')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $this->loader
            ->expects($this->exactly(2))
            ->method('process')
            ->willReturnCallback(function (Entity $entity): void {
                if (!$entity->has('emailAddressData')) {
                    $entity->set('emailAddressData', [
                        (object) [
                            'emailAddress' => 'bounced-old@test.com',
                            'lower' => 'bounced-old@test.com',
                            'primary' => true,
                            'optOut' => true,
                            'invalid' => true,
                        ],
                    ]);
                }
            });

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        // Old primary matches unrelated address -> zero extra demote UPDATE needed!
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, Params::create());

        $this->assertFalse((bool) $createdAddress->get('optOut'));
        $this->assertFalse((bool) $createdAddress->get('invalid'));
    }

    public function testUpdateExistingEntityWithoutFetchedPrimaryDemotesPriorPrimary(): void
    {
        // Simulate partially loaded existing entity (fetched emailAddress is absent/null).
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddress', 'second@test.com');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $createdAddress = $this->createEmailAddressEntity();

        $this->emailAddressRepo->method('where')->with(['lower' => 'second@test.com'])->willReturn($selectBuilder);
        $this->emailAddressRepo->method('getNew')->willReturn($createdAddress);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'ea-2');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $this->loader
            ->expects($this->exactly(2))
            ->method('process')
            ->willReturnCallback(function (Entity $entity): void {
                if (!$entity->has('emailAddressData')) {
                    $entity->set('emailAddressData', [
                        (object) [
                            'emailAddress' => 'first@test.com',
                            'lower' => 'first@test.com',
                            'primary' => true,
                            'optOut' => false,
                            'invalid' => false,
                        ],
                    ]);
                }
            });

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');

        $executedQueries = [];
        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            });

        $this->saver->process($contact, Params::create());

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $raw = $executedQueries[0]->getRaw();
        $this->assertSame(['primary' => false], $raw['set']);
        $this->assertSame('ea-2', $raw['whereClause']['emailAddressId!=']);
    }

    public function testStorePrimaryExistingEntityWithNullPreviousDataAlwaysDemotesEvenWhenOldUnrelated(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddress', 'old@test.com');
        $contact->setAsFetched();
        $contact->set('emailAddress', 'new@test.com');

        $oldAddress = $this->createEmailAddressEntity('ea-old', 'old@test.com', false, false);
        $newAddress = $this->createEmailAddressEntity('ea-new', 'new@test.com', false, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($newAddress);

        $this->emailAddressRepo->method('where')->with(['lower' => 'new@test.com'])->willReturn($selectBuilder);
        $this->emailAddressRepo->method('getByAddress')->with('old@test.com')->willReturn($oldAddress);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($oldAddress, [SaveOption::SKIP_HOOKS => true]);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'emailAddresses')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        // Loader does not populate emailAddressData (stays null -> $previousData === null).
        $this->loader->expects($this->exactly(2))->method('process');
        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');

        $executedQueries = [];
        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            });

        $this->saver->process($contact, Params::create());

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
    }

    public function testStorePrimaryExistingEntityDoesNotShortCircuitWhenEmailAddressDataIsUnfetchedOrEmptyForNonEmptyAddress(): void
    {
        // Pre-initialized empty emailAddressData (not dirty, so enters storePrimaryAndPrepareData) while emailAddress is non-empty -> must NOT short-circuit!
        $contact = $this->createContact('c1', false);
        $contact->set('emailAddress', 'a@test.com');
        $contact->set('emailAddressData', []);
        $contact->setAsFetched();

        $this->loader->expects($this->exactly(2))->method('process');

        $this->saver->process($contact, Params::create());
    }

    public function testStoreDataNewEntityWithCallerSuppliedIdDemotesPriorPrimary(): void
    {
        $contact = $this->createContact('reused-id', true);
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'new@test.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('getByAddress')
            ->with('new@test.com')
            ->willReturn(null);

        $this->entityManager
            ->method('getNewEntity')
            ->willReturnCallback(function (string $entityType): Entity {
                if ($entityType === EmailAddress::ENTITY_TYPE) {
                    return $this->createEmailAddressEntity();
                }

                return $this->createEntityEmailAddressStub();
            });

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'ea-new');
            });

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');

        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            });

        $this->saver->process($contact, Params::create());

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $raw = $executedQueries[0]->getRaw();
        $this->assertSame(['primary' => false], $raw['set']);
        $this->assertSame('reused-id', $raw['whereClause']['entityId']);
        $this->assertSame('Contact', $raw['whereClause']['entityType']);
        $this->assertTrue($raw['whereClause']['primary']);
        $this->assertSame('ea-new', $raw['whereClause']['emailAddressId!=']);
        $this->assertFalse($raw['whereClause'][Attribute::DELETED]);
    }

    public function testStorePrimaryNewEntityWithCallerSuppliedIdDemotesPriorPrimaryAndReloadsData(): void
    {
        $contact = $this->createContact('reused-id', true);
        $contact->set('emailAddress', 'new@test.com');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->emailAddressRepo
            ->expects($this->once())
            ->method('where')
            ->with(['lower' => 'new@test.com'])
            ->willReturn($selectBuilder);
        $this->emailAddressRepo->method('getNew')->willReturnCallback(fn () => $this->createEmailAddressEntity());

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'ea-new');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');

        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            });

        $this->loader
            ->expects($this->once())
            ->method('process')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('emailAddressData', [
                    (object) [
                        'emailAddress' => 'new@test.com',
                        'lower' => 'new@test.com',
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                    (object) [
                        'emailAddress' => 'stale@test.com',
                        'lower' => 'stale@test.com',
                        'primary' => false,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                ]);
            });

        $this->saver->process($contact, Params::create());

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $raw = $executedQueries[0]->getRaw();
        $this->assertSame(['primary' => false], $raw['set']);
        $this->assertSame('reused-id', $raw['whereClause']['entityId']);
        $this->assertSame('ea-new', $raw['whereClause']['emailAddressId!=']);

        $data = $contact->get('emailAddressData');
        $this->assertCount(2, $data);
        $this->assertSame('new@test.com', $data[0]->emailAddress);
        $this->assertTrue($data[0]->primary);
        $this->assertSame('stale@test.com', $data[1]->emailAddress);
        $this->assertFalse($data[1]->primary);
        $this->assertSame([], $contact->getFetched('emailAddressData'));
    }

    public function testStorePrimaryNewEntityWithCallerSuppliedIdAndEmptyAddressReloadsData(): void
    {
        $contact = $this->createContact('reused-id', true);
        $contact->set('emailAddress', '   ');

        $this->mapper->expects($this->never())->method('insertOnDuplicateUpdate');
        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader
            ->expects($this->once())
            ->method('process')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('emailAddressData', [
                    (object) [
                        'emailAddress' => 'stale@test.com',
                        'lower' => 'stale@test.com',
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                ]);
            });

        $this->saver->process($contact, Params::create());

        $this->assertCount(1, $contact->get('emailAddressData'));
        $this->assertSame('stale@test.com', $contact->get('emailAddressData')[0]->emailAddress);
        $this->assertSame([], $contact->getFetched('emailAddressData'));
    }

    public function testStorePrimaryNewEntityWithMismatchedGeneratedIdDemotesAndReloads(): void
    {
        $contact = $this->createContact('overridden-id', true);
        $contact->set('emailAddress', 'new@test.com');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->emailAddressRepo->method('where')->with(['lower' => 'new@test.com'])->willReturn($selectBuilder);
        $this->emailAddressRepo->method('getNew')->willReturnCallback(fn () => $this->createEmailAddressEntity());

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'ea-new');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->queryExecutor->expects($this->once())->method('execute')->willReturn($this->createMock(PDOStatement::class));
        $this->loader->expects($this->once())->method('process');

        $this->saver->process(
            $contact,
            Params::create()->withRawOptions([Database::OPTION_GENERATED_ID => 'original-generated-id'])
        );
    }

    public function testDatabaseSaveSetsGeneratedIdOptionOnlyWhenAutoGenerated(): void
    {
        $mapper = $this->createMock(RDBMapper::class);
        $mapper->expects($this->exactly(3))->method('insert');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getTransactionManager')->willReturn($this->createMock(TransactionManager::class));

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(false);

        $capturedAfterSaveOptions = [];
        $hookManager = $this->createMock(HookManager::class);
        $hookManager
            ->method('process')
            ->willReturnCallback(function (
                string $entityType,
                string $type,
                Entity $entity,
                array $options,
            ) use (&$capturedAfterSaveOptions): void {
                if ($type === 'afterSave') {
                    $capturedAfterSaveOptions[] = $options;
                }
            });

        $idGenerator = $this->createMock(RecordIdGenerator::class);
        $idGenerator
            ->expects($this->once())
            ->method('generate')
            ->willReturn('gen-id-1');

        $repository = new Database(
            'Contact',
            $entityManager,
            $this->createMock(EntityFactory::class),
            $metadata,
            $hookManager,
            $this->createMock(ApplicationState::class),
            $idGenerator,
            $this->createMock(SystemUser::class),
            null,
        );

        // 1) New entity without ID -> auto-generates ID and passes OPTION_GENERATED_ID.
        $autoEntity = new BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
            ],
        ]);
        $repository->save($autoEntity);

        $this->assertSame('gen-id-1', $autoEntity->getId());
        $this->assertArrayHasKey(Database::OPTION_GENERATED_ID, $capturedAfterSaveOptions[0]);
        $this->assertSame('gen-id-1', $capturedAfterSaveOptions[0][Database::OPTION_GENERATED_ID]);

        // 2) New entity with caller-supplied ID (and spoofed option) -> strips OPTION_GENERATED_ID.
        $suppliedEntity = new BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
            ],
        ]);
        $suppliedEntity->set('id', 'reused-id-1');
        $repository->save($suppliedEntity, [Database::OPTION_GENERATED_ID => 'reused-id-1']);

        $this->assertSame('reused-id-1', $suppliedEntity->getId());
        $this->assertArrayNotHasKey(Database::OPTION_GENERATED_ID, $capturedAfterSaveOptions[1]);

        // 3) Autoincrement entity without ID -> does NOT generate ID and does NOT set OPTION_GENERATED_ID.
        $autoIncEntity = new BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID, 'autoincrement' => true],
            ],
        ]);
        $repository->save($autoIncEntity, [Database::OPTION_GENERATED_ID => 'spoofed']);

        $this->assertArrayNotHasKey(Database::OPTION_GENERATED_ID, $capturedAfterSaveOptions[2]);
    }

    public function testEmptyPrimaryFastPathMarksNewEntityAsProcessedForSubsequentCall(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('emailAddress', '');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->emailAddressRepo->method('where')->with(['lower' => 'second@test.com'])->willReturn($selectBuilder);
        $this->emailAddressRepo->method('getNew')->willReturnCallback(fn () => $this->createEmailAddressEntity());

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(EmailAddress::class)
            ->willReturn($this->emailAddressRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'ea-2');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->willReturnCallback(fn () => $this->createEntityEmailAddressStub());

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->queryExecutor->expects($this->once())->method('execute')->willReturn($this->createMock(PDOStatement::class));
        $this->loader->expects($this->once())->method('process');

        $params = $this->createGeneratedIdParams('c1');

        // Call #1: empty primary on freshly generated new entity takes fast path AND marks entity as processed.
        $this->saver->process($contact, $params);
        $this->assertSame([], $contact->get('emailAddressData'));

        // Call #2: subsequent call on same still-new entity must NOT treat it as first new save.
        $contact->clear('emailAddressData');
        $contact->set('emailAddress', 'second@test.com');
        $this->saver->process($contact, $params);
    }
}
