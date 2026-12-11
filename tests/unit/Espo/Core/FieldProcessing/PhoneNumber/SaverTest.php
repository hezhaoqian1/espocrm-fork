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

namespace tests\unit\Espo\Core\FieldProcessing\PhoneNumber;

use Espo\Core\ApplicationState;
use Espo\Core\FieldProcessing\PhoneNumber\AccessChecker;
use Espo\Core\FieldProcessing\PhoneNumber\Loader;
use Espo\Core\FieldProcessing\PhoneNumber\Saver;
use Espo\Core\FieldProcessing\Saver\Params;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Repositories\Database;
use Espo\Core\Utils\Metadata;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\Mapper;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Repositories\PhoneNumber as PhoneNumberRepository;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SaverTest extends TestCase
{
    private EntityManager&MockObject $entityManager;
    private ApplicationState&MockObject $applicationState;
    private AccessChecker&MockObject $accessChecker;
    private Metadata&MockObject $metadata;
    private Loader&MockObject $loader;
    private PhoneNumberRepository&MockObject $phoneNumberRepo;
    private QueryExecutor&MockObject $queryExecutor;
    private Mapper&MockObject $mapper;
    private Saver $saver;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->applicationState = $this->createMock(ApplicationState::class);
        $this->accessChecker = $this->createMock(AccessChecker::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->loader = $this->createMock(Loader::class);
        $this->phoneNumberRepo = $this->createMock(PhoneNumberRepository::class);
        $this->queryExecutor = $this->createMock(QueryExecutor::class);
        $this->mapper = $this->createMock(Mapper::class);

        $entityDefs = EntityDefs::fromRaw([
            'fields' => [
                'phoneNumber' => [
                    'type' => FieldType::PHONE,
                ],
            ],
        ], 'Contact');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($entityDefs);

        $this->metadata->method('get')->willReturn('Mobile');

        $this->entityManager->method('getDefs')->willReturn($defs);
        $this->entityManager->method('getRepository')
            ->with(PhoneNumber::ENTITY_TYPE)
            ->willReturn($this->phoneNumberRepo);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $this->entityManager->method('getMapper')->willReturn($this->mapper);

        $this->saver = new Saver(
            $this->entityManager,
            $this->applicationState,
            $this->accessChecker,
            $this->metadata,
            $this->loader,
        );
    }

    private function createContact(string $id, bool $isNew): BaseEntity
    {
        $entity = new BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'phoneNumber' => ['type' => Entity::VARCHAR],
                'phoneNumberData' => ['type' => Entity::JSON_ARRAY],
                'phoneNumberIsOptedOut' => ['type' => Entity::BOOL],
                'phoneNumberIsInvalid' => ['type' => Entity::BOOL],
            ],
        ]);
        $entity->set('id', $id);

        if (!$isNew) {
            $entity->setAsNotNew();
        }

        return $entity;
    }

    private function createPhoneNumberEntity(
        ?string $id = null,
        ?string $name = null,
        ?string $type = 'Mobile',
        bool $optOut = false,
        bool $invalid = false,
    ): PhoneNumber {
        $entity = new PhoneNumber(PhoneNumber::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
                'optOut' => ['type' => Entity::BOOL],
                'invalid' => ['type' => Entity::BOOL],
            ],
        ]);

        if ($id !== null) {
            $entity->set('id', $id);
        }

        if ($name !== null) {
            $entity->setNumber($name);
        }

        if ($type !== null) {
            $entity->setType($type);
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

    private function createEntityPhoneNumberStub(): BaseEntity
    {
        return new BaseEntity(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER, [
            'attributes' => [
                'entityId' => ['type' => Entity::ID],
                'entityType' => ['type' => Entity::VARCHAR],
                'phoneNumberId' => ['type' => Entity::ID],
                'primary' => ['type' => Entity::BOOL],
                'deleted' => ['type' => Entity::BOOL],
            ],
        ]);
    }

    public function testStoreDataNewEntitySkipsRedundantPrimaryLookupAndUpdates(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+10001', 'type' => 'Mobile', 'primary' => true, 'optOut' => false, 'invalid' => false],
            (object) ['phoneNumber' => '+10002', 'type' => 'Office', 'primary' => false, 'optOut' => false, 'invalid' => false],
        ]);

        $this->phoneNumberRepo
            ->expects($this->exactly(2))
            ->method('getByNumber')
            ->willReturn(null);

        $createdCount = 0;

        $this->entityManager
            ->method('getNewEntity')
            ->willReturnCallback(function (string $entityType): Entity {
                if ($entityType === PhoneNumber::ENTITY_TYPE) {
                    return $this->createPhoneNumberEntity();
                }

                return $this->createEntityPhoneNumberStub();
            });

        $this->entityManager
            ->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity) use (&$createdCount): void {
                $createdCount++;
                $entity->set('id', 'pn-' . $createdCount);
            });

        $upserted = [];

        $this->mapper
            ->expects($this->exactly(2))
            ->method('insertOnDuplicateUpdate')
            ->willReturnCallback(function (Entity $entity, array $cols) use (&$upserted): void {
                $this->assertEquals(['primary', Attribute::DELETED], $cols);
                $upserted[$entity->get('phoneNumberId')] = [
                    'primary' => $entity->get('primary'),
                    'deleted' => $entity->get(Attribute::DELETED),
                ];
            });

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertSame('+10001', $contact->get('phoneNumber'));
        $this->assertSame([
            'pn-1' => ['primary' => true, 'deleted' => false],
            'pn-2' => ['primary' => false, 'deleted' => false],
        ], $upserted);
    }

    public function testStoreDataExistingRecordUnchangedSkipsAccessCheckAndSave(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+1555', 'type' => 'Office', 'primary' => true, 'optOut' => true, 'invalid' => false],
        ]);

        $existing = $this->createPhoneNumberEntity('pn-shared', '+1555', 'Office', true, false);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('getByNumber')
            ->with('+1555')
            ->willReturn($existing);

        $this->applicationState->expects($this->never())->method('hasUser');
        $this->accessChecker->expects($this->never())->method('checkEdit');
        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $this->mapper
            ->expects($this->once())
            ->method('insertOnDuplicateUpdate')
            ->with(
                $this->callback(fn (Entity $e): bool =>
                    $e->get('phoneNumberId') === 'pn-shared' &&
                    $e->get('primary') === true &&
                    $e->get(Attribute::DELETED) === false
                ),
                ['primary', Attribute::DELETED]
            );

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertSame('+1555', $contact->get('phoneNumber'));
    }

    public function testStoreDataExistingRecordChangedChecksAccessAndSaves(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+1555', 'type' => 'Mobile', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);

        $existing = $this->createPhoneNumberEntity('pn-shared', '+1555', 'Office', false, false);
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('getByNumber')
            ->with('+1555')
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
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertSame('Mobile', $existing->getType());
    }

    public function testStoreDataExistingEntityNewPrimaryRunsOnlyUpdate1ExcludingPrimary(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+2', 'type' => 'Mobile', 'primary' => true, 'optOut' => false, 'invalid' => false],
            (object) ['phoneNumber' => '+1', 'type' => 'Mobile', 'primary' => false, 'optOut' => false, 'invalid' => false],
        ]);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('getPhoneNumberData')
            ->with($contact)
            ->willReturn([
                (object) [
                    'phoneNumber' => '+1',
                    'type' => 'Mobile',
                    'primary' => true,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ]);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('getByNumber')
            ->with('+2')
            ->willReturn(null);

        $this->entityManager
            ->method('getNewEntity')
            ->willReturnCallback(function (string $entityType): Entity {
                if ($entityType === PhoneNumber::ENTITY_TYPE) {
                    return $this->createPhoneNumberEntity();
                }

                return $this->createEntityPhoneNumberStub();
            });

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'pn-new');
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
        $this->assertSame('pn-new', $raw['whereClause']['phoneNumberId!=']);
    }

    public function testStoreDataExistingEntityPromoteUpdatedSecondaryReusesUpdatedId(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+2', 'type' => 'Mobile', 'primary' => true, 'optOut' => true, 'invalid' => false],
            (object) ['phoneNumber' => '+1', 'type' => 'Mobile', 'primary' => false, 'optOut' => false, 'invalid' => false],
        ]);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('getPhoneNumberData')
            ->with($contact)
            ->willReturn([
                (object) [
                    'phoneNumber' => '+1',
                    'type' => 'Mobile',
                    'primary' => true,
                    'optOut' => false,
                    'invalid' => false,
                ],
                (object) [
                    'phoneNumber' => '+2',
                    'type' => 'Mobile',
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ]);

        $pn2 = $this->createPhoneNumberEntity('pn-2', '+2', 'Mobile', false, false);
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('getByNumber')
            ->with('+2')
            ->willReturn($pn2);

        $this->applicationState->method('hasUser')->willReturn(true);
        $this->applicationState->method('getUser')->willReturn($user);
        $this->accessChecker->method('checkEdit')->willReturn(true);
        $this->entityManager->expects($this->once())->method('saveEntity')->with($pn2);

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
        $this->assertSame('pn-2', $raw1['whereClause']['phoneNumberId!=']);
        $this->assertSame(['primary' => true], $raw2['set']);
        $this->assertSame('pn-2', $raw2['whereClause']['phoneNumberId']);
    }

    public function testStorePrimaryNewEntitySingleUpsertNoLoaderAndNoRedundantMarkCalls(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumber', '+15551234');
        $contact->set('phoneNumberIsOptedOut', true);
        $contact->set('phoneNumberIsInvalid', true);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('where')
            ->with(['name' => '+15551234'])
            ->willReturn($selectBuilder);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('getNew')
            ->willReturnCallback(fn () => $this->createPhoneNumberEntity());

        $this->phoneNumberRepo->expects($this->never())->method('markNumberOptedOut');
        $this->phoneNumberRepo->expects($this->never())->method('markNumberInvalid');

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'pn-new');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $this->mapper
            ->expects($this->once())
            ->method('insertOnDuplicateUpdate')
            ->with(
                $this->callback(fn (Entity $e): bool =>
                    $e->get('entityId') === 'c1' &&
                    $e->get('entityType') === 'Contact' &&
                    $e->get('phoneNumberId') === 'pn-new' &&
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
                'phoneNumber' => '+15551234',
                'type' => 'Mobile',
                'primary' => true,
                'optOut' => true,
                'invalid' => true,
            ],
        ];

        $this->assertEquals($expected, $contact->get('phoneNumberData'));
        $this->assertSame([], $contact->getFetched('phoneNumberData'));
    }

    public function testStorePrimaryNewEntityWithExistingNumberUpdatesFlagsOnceAndSkipsLoader(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumber', '+15559999');
        $contact->set('phoneNumberIsOptedOut', true);
        $contact->set('phoneNumberIsInvalid', true);

        $existing = $this->createPhoneNumberEntity('pn-exist', '+15559999', 'Office', false, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($existing);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('where')
            ->with(['name' => '+15559999'])
            ->willReturn($selectBuilder);

        $this->phoneNumberRepo->expects($this->never())->method('markNumberOptedOut');
        $this->phoneNumberRepo->expects($this->never())->method('markNumberInvalid');

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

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
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->never())->method('process');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertTrue($existing->isOptedOut());
        $this->assertTrue($existing->isInvalid());
        $this->assertEquals([
            (object) [
                'phoneNumber' => '+15559999',
                'type' => 'Office',
                'primary' => true,
                'optOut' => true,
                'invalid' => true,
            ],
        ], $contact->get('phoneNumberData'));
        $this->assertSame([], $contact->getFetched('phoneNumberData'));
    }

    public function testStorePrimaryNewEntityEmptyNumberPerformsZeroQueries(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumber', '   ');

        $this->loader->expects($this->never())->method('process');
        $this->mapper->expects($this->never())->method('insertOnDuplicateUpdate');
        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertSame([], $contact->get('phoneNumberData'));
        $this->assertSame([], $contact->getFetched('phoneNumberData'));
    }

    public function testStorePrimaryExistingEntityUnchangedWithDataLoadedShortCircuits(): void
    {
        $contact = $this->createContact('c1', false);
        $data = [
            (object) [
                'phoneNumber' => '+1234',
                'type' => 'Mobile',
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
        ];
        $contact->set('phoneNumber', '+1234');
        $contact->set('phoneNumberData', $data);
        $contact->set('phoneNumberIsOptedOut', false);
        $contact->set('phoneNumberIsInvalid', false);
        $contact->setAsFetched();
        $contact->set('phoneNumber', ' +1234 ');

        $this->loader->expects($this->never())->method('process');
        $this->mapper->expects($this->never())->method('insertOnDuplicateUpdate');
        $this->queryExecutor->expects($this->never())->method('execute');
        $this->phoneNumberRepo->expects($this->never())->method('markNumberOptedOut');
        $this->phoneNumberRepo->expects($this->never())->method('markNumberInvalid');

        $this->saver->process($contact, Params::create());
    }

    public function testStorePrimaryExistingEntityUnchangedWithoutDataLoadedDoesNotShortCircuit(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumber', '+1234');
        $contact->setAsFetched();

        $this->loader->expects($this->exactly(2))->method('process');

        $this->saver->process($contact, Params::create());
    }

    public function testStorePrimaryExistingEntityOptOutChangedDoesNotShortCircuit(): void
    {
        $contact = $this->createContact('c1', false);
        $data = [
            (object) [
                'phoneNumber' => '+1234',
                'type' => 'Mobile',
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
        ];
        $contact->set('phoneNumber', '+1234');
        $contact->set('phoneNumberData', $data);
        $contact->set('phoneNumberIsOptedOut', false);
        $contact->setAsFetched();
        $contact->set('phoneNumberIsOptedOut', true);

        $this->loader->expects($this->exactly(2))->method('process');
        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('markNumberOptedOut')
            ->with('+1234', true);

        $this->saver->process($contact, Params::create());
    }

    public function testStoreDataExistingRecordChangedAndForbiddenReverts(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+1555', 'type' => 'Mobile', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);

        $existing = $this->createPhoneNumberEntity('pn-shared', '+1555', 'Office', true, true);
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('getByNumber')
            ->with('+1555')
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
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());
        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $data = $contact->get('phoneNumberData');
        $this->assertSame('Office', $data[0]->type);
        $this->assertTrue($data[0]->optOut);
        $this->assertTrue($data[0]->invalid);
    }

    public function testStoreDataExistingEntityPromoteUnchangedSecondaryFallsBackToLookup(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+2', 'type' => 'Mobile', 'primary' => true, 'optOut' => false, 'invalid' => false],
            (object) ['phoneNumber' => '+1', 'type' => 'Mobile', 'primary' => false, 'optOut' => false, 'invalid' => false],
        ]);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('getPhoneNumberData')
            ->with($contact)
            ->willReturn([
                (object) [
                    'phoneNumber' => '+1',
                    'type' => 'Mobile',
                    'primary' => true,
                    'optOut' => false,
                    'invalid' => false,
                ],
                (object) [
                    'phoneNumber' => '+2',
                    'type' => 'Mobile',
                    'primary' => false,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ]);

        $pn2 = $this->createPhoneNumberEntity('pn-2', '+2', 'Mobile', false, false);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('getByNumber')
            ->with('+2')
            ->willReturn($pn2);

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
        $this->assertSame('pn-2', $executedQueries[0]->getRaw()['whereClause']['phoneNumberId!=']);
        $this->assertSame('pn-2', $executedQueries[1]->getRaw()['whereClause']['phoneNumberId']);
    }

    public function testStorePrimaryNewEntityWithExistingNumberMatchingFlagsDoesNotSave(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumber', '+15559999');
        $contact->set('phoneNumberIsOptedOut', true);
        $contact->set('phoneNumberIsInvalid', false);

        $existing = $this->createPhoneNumberEntity('pn-exist', '+15559999', 'Office', true, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($existing);

        $this->phoneNumberRepo->method('where')->willReturn($selectBuilder);
        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());
        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->never())->method('process');

        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));
    }

    public function testStorePrimaryExistingEntityChangedNumberReplacesPrimaryViaUpsert(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumber', '+111');
        $contact->setAsFetched();
        $contact->set('phoneNumber', '+222');

        $pnOld = $this->createPhoneNumberEntity('pn-old', '+111', 'Mobile', false, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->phoneNumberRepo->method('where')->with(['name' => '+222'])->willReturn($selectBuilder);
        $this->phoneNumberRepo->method('getNew')->willReturnCallback(fn () => $this->createPhoneNumberEntity());
        $this->phoneNumberRepo->expects($this->once())->method('getByNumber')->with('+111')->willReturn($pnOld);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($pnOld, ['skipHooks' => true]);
        $relation->expects($this->never())->method('relate');

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'phoneNumbers')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $e): void {
                $e->set('id', 'pn-new');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $this->mapper
            ->expects($this->once())
            ->method('insertOnDuplicateUpdate')
            ->with(
                $this->callback(fn (Entity $e): bool =>
                    $e->get('phoneNumberId') === 'pn-new' &&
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
                if (!$entity->has('phoneNumberData')) {
                    $entity->set('phoneNumberData', [
                        (object) [
                            'phoneNumber' => '+111',
                            'type' => 'Mobile',
                            'primary' => true,
                            'optOut' => false,
                            'invalid' => false,
                        ],
                    ]);
                }
            });

        $this->saver->process($contact, Params::create());
    }

    public function testStorePrimaryExistingEntityChangedNumberDoesNotWipeSharedFlags(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumber', '+10001');
        $contact->set('phoneNumberIsOptedOut', false);
        $contact->set('phoneNumberIsInvalid', false);
        $contact->setAsFetched();
        $contact->set('phoneNumber', '+19999');

        $pnOld = $this->createPhoneNumberEntity('pn-old', '+10001', 'Mobile', false, false);
        $pnShared = $this->createPhoneNumberEntity('pn-shared', '+19999', 'Office', true, true);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($pnShared);

        $this->phoneNumberRepo->method('where')->with(['name' => '+19999'])->willReturn($selectBuilder);
        $this->phoneNumberRepo->expects($this->once())->method('getByNumber')->with('+10001')->willReturn($pnOld);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($pnOld, ['skipHooks' => true]);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'phoneNumbers')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());
        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->exactly(2))->method('process');

        $this->saver->process($contact, Params::create());

        $this->assertTrue($pnShared->isOptedOut());
        $this->assertTrue($pnShared->isInvalid());
    }

    public function testStorePrimaryExistingEntityWithFlagsChangedNumberDoesNotPoisonCleanSharedRecord(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumber', '+10002');
        $contact->set('phoneNumberIsOptedOut', true);
        $contact->set('phoneNumberIsInvalid', true);
        $contact->setAsFetched();
        $contact->set('phoneNumber', '+18888');

        $pnOld = $this->createPhoneNumberEntity('pn-old', '+10002', 'Mobile', true, true);
        $pnClean = $this->createPhoneNumberEntity('pn-clean', '+18888', 'Office', false, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($pnClean);

        $this->phoneNumberRepo->method('where')->with(['name' => '+18888'])->willReturn($selectBuilder);
        $this->phoneNumberRepo->expects($this->once())->method('getByNumber')->with('+10002')->willReturn($pnOld);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($pnOld, ['skipHooks' => true]);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'phoneNumbers')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());
        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->exactly(2))->method('process');

        $this->saver->process($contact, Params::create());

        $this->assertFalse($pnClean->isOptedOut());
        $this->assertFalse($pnClean->isInvalid());
    }

    public function testStorePrimaryExistingEntityChangedNumberAndExplicitFlagsUpdatesSharedRecord(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumber', '+10001');
        $contact->set('phoneNumberIsOptedOut', false);
        $contact->set('phoneNumberIsInvalid', false);
        $contact->setAsFetched();
        $contact->set('phoneNumber', '+17777');
        $contact->set('phoneNumberIsOptedOut', true);
        $contact->set('phoneNumberIsInvalid', true);

        $pnOld = $this->createPhoneNumberEntity('pn-old', '+10001', 'Mobile', false, false);
        $pnShared = $this->createPhoneNumberEntity('pn-shared', '+17777', 'Office', false, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($pnShared);

        $this->phoneNumberRepo->method('where')->with(['name' => '+17777'])->willReturn($selectBuilder);
        $this->phoneNumberRepo->expects($this->once())->method('getByNumber')->with('+10001')->willReturn($pnOld);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($pnOld, ['skipHooks' => true]);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'phoneNumbers')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $this->applicationState->method('hasUser')->willReturn(true);
        $this->applicationState->method('getUser')->willReturn($user);
        $this->accessChecker->method('checkEdit')->willReturn(true);

        $this->entityManager->expects($this->once())->method('saveEntity')->with($pnShared);
        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());
        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->loader->expects($this->exactly(2))->method('process');

        $this->saver->process($contact, Params::create());

        $this->assertTrue($pnShared->isOptedOut());
        $this->assertTrue($pnShared->isInvalid());
    }

    public function testStoreDataKeepNewSecondSaveDemotesPriorPrimary(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+10001', 'type' => 'Mobile', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);

        $this->phoneNumberRepo->method('getByNumber')->willReturn(null);

        $createdCount = 0;

        $this->entityManager
            ->method('getNewEntity')
            ->willReturnCallback(function (string $entityType): Entity {
                if ($entityType === PhoneNumber::ENTITY_TYPE) {
                    return $this->createPhoneNumberEntity();
                }

                return $this->createEntityPhoneNumberStub();
            });

        $this->entityManager
            ->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity) use (&$createdCount): void {
                $createdCount++;
                $entity->set('id', 'pn-' . $createdCount);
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
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+10002', 'type' => 'Mobile', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $raw = $executedQueries[0]->getRaw();
        $this->assertSame(['primary' => false], $raw['set']);
        $this->assertSame('pn-2', $raw['whereClause']['phoneNumberId!=']);
    }

    public function testStorePrimaryThenStoreDataKeepNewDemotesPriorPrimary(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumber', '+10001');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->phoneNumberRepo->method('where')->with(['name' => '+10001'])->willReturn($selectBuilder);
        $this->phoneNumberRepo->method('getNew')->willReturnCallback(fn () => $this->createPhoneNumberEntity());
        $this->phoneNumberRepo->method('getByNumber')->with('+10002')->willReturn(null);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $createdCount = 0;

        $this->entityManager
            ->method('getNewEntity')
            ->willReturnCallback(function (string $entityType): Entity {
                if ($entityType === PhoneNumber::ENTITY_TYPE) {
                    return $this->createPhoneNumberEntity();
                }

                return $this->createEntityPhoneNumberStub();
            });

        $this->entityManager
            ->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity) use (&$createdCount): void {
                $createdCount++;
                $entity->set('id', 'pn-' . $createdCount);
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

        // Save #1 via scalar phoneNumber (KEEP_NEW keeps isNew() === true).
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));
        $this->assertCount(0, $executedQueries);

        // Save #2 via phoneNumberData while still isNew() === true.
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+10002', 'type' => 'Mobile', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $raw = $executedQueries[0]->getRaw();
        $this->assertSame(['primary' => false], $raw['set']);
        $this->assertSame('pn-2', $raw['whereClause']['phoneNumberId!=']);
    }

    public function testStorePrimaryKeepNewSecondScalarSaveDemotesPriorPrimaryAndReloadsData(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumber', '+10001');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->phoneNumberRepo->method('where')->willReturn($selectBuilder);
        $this->phoneNumberRepo->method('getNew')->willReturnCallback(fn () => $this->createPhoneNumberEntity());

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $createdCount = 0;

        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $this->entityManager
            ->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity) use (&$createdCount): void {
                $createdCount++;
                $entity->set('id', 'pn-' . $createdCount);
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

        // Save #1 via scalar phoneNumber (KEEP_NEW keeps isNew() === true).
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));
        $this->assertCount(0, $executedQueries);

        // Save #2 via scalar phoneNumber while still isNew() === true.
        $contact->clear('phoneNumberData');
        $contact->set('phoneNumber', '+10002');
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $raw = $executedQueries[0]->getRaw();
        $this->assertSame(['primary' => false], $raw['set']);
        $this->assertSame('pn-2', $raw['whereClause']['phoneNumberId!=']);
    }

    public function testStorePrimaryKeepNewNonEmptyThenEmptyScalarSaveReloadsData(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumber', '+10001');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->phoneNumberRepo->method('where')->with(['name' => '+10001'])->willReturn($selectBuilder);
        $this->phoneNumberRepo->method('getNew')->willReturnCallback(fn () => $this->createPhoneNumberEntity());

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'pn-1');
            });

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');

        $this->loader
            ->expects($this->once())
            ->method('process')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('phoneNumberData', [
                    (object) [
                        'phoneNumber' => '+10001',
                        'type' => 'Mobile',
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                ]);
            });

        // Save #1 via scalar phoneNumber (KEEP_NEW keeps isNew() === true).
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        // Save #2 clears scalar phoneNumber while KEEP_NEW keeps isNew() === true and fetched phoneNumber is unset.
        $contact->clear('phoneNumberData');
        $contact->set('phoneNumber', '');
        $this->saver->process($contact, $this->createGeneratedIdParams('c1'));

        $this->assertCount(1, $contact->get('phoneNumberData'));
        $this->assertSame('+10001', $contact->get('phoneNumberData')[0]->phoneNumber);
    }

    public function testUpdateExistingEntityWithFlagsToBrandNewNumberDoesNotPoisonFlags(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumber', '+1111111111');
        $contact->set('phoneNumberIsOptedOut', true);
        $contact->set('phoneNumberIsInvalid', true);
        $contact->setAsFetched();

        // Update only phoneNumber to a brand-new number without touching optOut/invalid flags.
        $contact->set('phoneNumber', '+2222222222');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $createdNumber = $this->createPhoneNumberEntity();
        $oldNumber = $this->createPhoneNumberEntity('pn-old', '+1111111111', 'Mobile', true, true);

        $this->phoneNumberRepo->method('where')->with(['name' => '+2222222222'])->willReturn($selectBuilder);
        $this->phoneNumberRepo->method('getNew')->willReturn($createdNumber);
        $this->phoneNumberRepo->method('getByNumber')->with('+1111111111')->willReturn($oldNumber);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->with($createdNumber)
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'pn-new');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($oldNumber, [SaveOption::SKIP_HOOKS => true]);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'phoneNumbers')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $this->loader
            ->expects($this->exactly(2))
            ->method('process')
            ->willReturnCallback(function (Entity $entity): void {
                if (!$entity->has('phoneNumberData')) {
                    $entity->set('phoneNumberData', [
                        (object) [
                            'phoneNumber' => '+1111111111',
                            'type' => 'Mobile',
                            'primary' => true,
                            'optOut' => true,
                            'invalid' => true,
                        ],
                    ]);
                }
            });

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->saver->process($contact, Params::create());

        $this->assertFalse((bool) $createdNumber->get('optOut'));
        $this->assertFalse((bool) $createdNumber->get('invalid'));
    }

    public function testUpdateExistingEntityWithoutFetchedPrimaryDemotesPriorPrimary(): void
    {
        // Simulate partially loaded existing entity (fetched phoneNumber is absent/null).
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumber', '+2222222222');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $createdNumber = $this->createPhoneNumberEntity();

        $this->phoneNumberRepo->method('where')->with(['name' => '+2222222222'])->willReturn($selectBuilder);
        $this->phoneNumberRepo->method('getNew')->willReturn($createdNumber);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'pn-2');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $this->loader
            ->expects($this->exactly(2))
            ->method('process')
            ->willReturnCallback(function (Entity $entity): void {
                if (!$entity->has('phoneNumberData')) {
                    $entity->set('phoneNumberData', [
                        (object) [
                            'phoneNumber' => '+1111111111',
                            'type' => 'Mobile',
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
        $this->assertSame('pn-2', $raw['whereClause']['phoneNumberId!=']);
    }

    public function testStorePrimaryExistingEntityWithNullPreviousDataAlwaysDemotesEvenWhenOldUnrelated(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumber', '+1111111111');
        $contact->setAsFetched();
        $contact->set('phoneNumber', '+2222222222');

        $oldNumber = $this->createPhoneNumberEntity('pn-old', '+1111111111', 'Mobile', false, false);
        $newNumber = $this->createPhoneNumberEntity('pn-new', '+2222222222', 'Mobile', false, false);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($newNumber);

        $this->phoneNumberRepo->method('where')->with(['name' => '+2222222222'])->willReturn($selectBuilder);
        $this->phoneNumberRepo->method('getByNumber')->with('+1111111111')->willReturn($oldNumber);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('unrelate')->with($oldNumber, [SaveOption::SKIP_HOOKS => true]);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('getRelation')->with($contact, 'phoneNumbers')->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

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

    public function testStorePrimaryExistingEntityDoesNotShortCircuitWhenPhoneNumberDataIsUnfetchedOrEmptyForNonEmptyNumber(): void
    {
        $contact = $this->createContact('c1', false);
        $contact->set('phoneNumber', '+1234');
        $contact->set('phoneNumberData', []);
        $contact->setAsFetched();

        $this->loader->expects($this->exactly(2))->method('process');

        $this->saver->process($contact, Params::create());
    }

    public function testStoreDataNewEntityWithCallerSuppliedIdDemotesPriorPrimary(): void
    {
        $contact = $this->createContact('reused-id', true);
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+15559999', 'type' => 'Mobile', 'primary' => true, 'optOut' => false, 'invalid' => false],
        ]);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('getByNumber')
            ->with('+15559999')
            ->willReturn(null);

        $this->entityManager
            ->method('getNewEntity')
            ->willReturnCallback(function (string $entityType): Entity {
                if ($entityType === PhoneNumber::ENTITY_TYPE) {
                    return $this->createPhoneNumberEntity();
                }

                return $this->createEntityPhoneNumberStub();
            });

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'pn-new');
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
        $this->assertSame('pn-new', $raw['whereClause']['phoneNumberId!=']);
        $this->assertFalse($raw['whereClause'][Attribute::DELETED]);
    }

    public function testStorePrimaryNewEntityWithCallerSuppliedIdDemotesPriorPrimaryAndReloadsData(): void
    {
        $contact = $this->createContact('reused-id', true);
        $contact->set('phoneNumber', '+15559999');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->phoneNumberRepo
            ->expects($this->once())
            ->method('where')
            ->with(['name' => '+15559999'])
            ->willReturn($selectBuilder);
        $this->phoneNumberRepo->method('getNew')->willReturnCallback(fn () => $this->createPhoneNumberEntity());

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'pn-new');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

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
                $entity->set('phoneNumberData', [
                    (object) [
                        'phoneNumber' => '+15559999',
                        'type' => 'Mobile',
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                    (object) [
                        'phoneNumber' => '+15550000',
                        'type' => 'Office',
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
        $this->assertSame('pn-new', $raw['whereClause']['phoneNumberId!=']);

        $data = $contact->get('phoneNumberData');
        $this->assertCount(2, $data);
        $this->assertSame('+15559999', $data[0]->phoneNumber);
        $this->assertTrue($data[0]->primary);
        $this->assertSame('+15550000', $data[1]->phoneNumber);
        $this->assertFalse($data[1]->primary);
        $this->assertSame([], $contact->getFetched('phoneNumberData'));
    }

    public function testStorePrimaryNewEntityWithCallerSuppliedIdAndEmptyNumberReloadsData(): void
    {
        $contact = $this->createContact('reused-id', true);
        $contact->set('phoneNumber', '   ');

        $this->mapper->expects($this->never())->method('insertOnDuplicateUpdate');
        $this->entityManager->expects($this->never())->method('saveEntity');
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader
            ->expects($this->once())
            ->method('process')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('phoneNumberData', [
                    (object) [
                        'phoneNumber' => '+15550000',
                        'type' => 'Office',
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                ]);
            });

        $this->saver->process($contact, Params::create());

        $this->assertCount(1, $contact->get('phoneNumberData'));
        $this->assertSame('+15550000', $contact->get('phoneNumberData')[0]->phoneNumber);
        $this->assertSame([], $contact->getFetched('phoneNumberData'));
    }

    public function testStorePrimaryNewEntityWithMismatchedGeneratedIdDemotesAndReloads(): void
    {
        $contact = $this->createContact('overridden-id', true);
        $contact->set('phoneNumber', '+15559999');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->phoneNumberRepo->method('where')->with(['name' => '+15559999'])->willReturn($selectBuilder);
        $this->phoneNumberRepo->method('getNew')->willReturnCallback(fn () => $this->createPhoneNumberEntity());

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'pn-new');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->queryExecutor->expects($this->once())->method('execute')->willReturn($this->createMock(PDOStatement::class));
        $this->loader->expects($this->once())->method('process');

        $this->saver->process(
            $contact,
            Params::create()->withRawOptions([Database::OPTION_GENERATED_ID => 'original-generated-id'])
        );
    }

    public function testEmptyPrimaryFastPathMarksNewEntityAsProcessedForSubsequentCall(): void
    {
        $contact = $this->createContact('c1', true);
        $contact->set('phoneNumber', '');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $this->phoneNumberRepo->method('where')->with(['name' => '+15551111'])->willReturn($selectBuilder);
        $this->phoneNumberRepo->method('getNew')->willReturnCallback(fn () => $this->createPhoneNumberEntity());

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(PhoneNumber::class)
            ->willReturn($this->phoneNumberRepo);

        $this->entityManager
            ->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $entity): void {
                $entity->set('id', 'pn-2');
            });

        $this->entityManager
            ->method('getNewEntity')
            ->with(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->willReturnCallback(fn () => $this->createEntityPhoneNumberStub());

        $this->mapper->expects($this->once())->method('insertOnDuplicateUpdate');
        $this->queryExecutor->expects($this->once())->method('execute')->willReturn($this->createMock(PDOStatement::class));
        $this->loader->expects($this->once())->method('process');

        $params = $this->createGeneratedIdParams('c1');

        // Call #1: empty primary on freshly generated new entity takes fast path AND marks entity as processed.
        $this->saver->process($contact, $params);
        $this->assertSame([], $contact->get('phoneNumberData'));

        // Call #2: subsequent call on same still-new entity must NOT treat it as first new save.
        $contact->clear('phoneNumberData');
        $contact->set('phoneNumber', '+15551111');
        $this->saver->process($contact, $params);
    }
}
