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

namespace tests\unit\Espo\Core;

use Closure;
use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\ORM\Helper;
use Espo\Core\Record\CreateResult;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Tools\Lead\Convert\Params;
use Espo\Modules\Crm\Tools\Lead\Convert\Values;
use Espo\Modules\Crm\Tools\Lead\ConvertService;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Throwable;

class Wave193AuditFixesTest extends TestCase
{
    private Acl&MockObject $acl;
    private ServiceContainer&MockObject $recordServiceContainer;
    private EntityManager&MockObject $entityManager;
    private User&MockObject $user;
    private StreamService&MockObject $streamService;
    private Metadata&MockObject $metadata;
    private FieldUtil&MockObject $fieldUtil;
    private ConvertService $service;

    protected function setUp(): void
    {
        $this->acl = $this->createMock(Acl::class);
        $this->recordServiceContainer = $this->createMock(ServiceContainer::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->user = $this->createMock(User::class);
        $this->user->method('getId')->willReturn('user-1');
        $this->streamService = $this->createMock(StreamService::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->fieldUtil = $this->createMock(FieldUtil::class);

        $this->service = new ConvertService(
            $this->acl,
            $this->recordServiceContainer,
            $this->entityManager,
            $this->user,
            $this->streamService,
            $this->metadata,
            $this->fieldUtil,
        );
    }

    public function testConvertRunsInsideTransactionAndLocksLeadForUpdateBeforeMutations(): void
    {
        $events = [];
        $lead = $this->createLeadEntity('lead-tx-1', 'In Process');
        $lockedLead = $this->createLeadEntity('lead-tx-1', 'In Process');
        $account = $this->createSimpleEntity(Account::class, Account::ENTITY_TYPE, 'acc-tx-1');
        $contact = $this->createContactEntity('con-tx-1');
        $opportunity = $this->createSimpleEntity(Opportunity::class, Opportunity::ENTITY_TYPE, 'opp-tx-1');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(
            function (Closure $fn) use (&$events): mixed {
                $events[] = 'tx:start';

                try {
                    $result = $fn();
                    $events[] = 'tx:commit';

                    return $result;
                } catch (Throwable $e) {
                    $events[] = 'tx:rollback';

                    throw $e;
                }
            }
        );
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $leadSelectArgs = null;
        $leadWhereArgs = null;
        $forUpdateCalled = false;

        $leadSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $leadSelectBuilder->method('where')->willReturnCallback(
            function (mixed $where) use (&$leadWhereArgs, $leadSelectBuilder): RDBSelectBuilder {
                $leadWhereArgs = $where;

                return $leadSelectBuilder;
            }
        );
        $leadSelectBuilder->method('forUpdate')->willReturnCallback(
            function () use (&$forUpdateCalled, &$events, $leadSelectBuilder): RDBSelectBuilder {
                $forUpdateCalled = true;
                $events[] = 'lead:forUpdate';

                return $leadSelectBuilder;
            }
        );
        $leadSelectBuilder->method('findOne')->willReturn($lockedLead);

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->method('select')->willReturnCallback(
            function (mixed $select) use (&$leadSelectArgs, $leadSelectBuilder): RDBSelectBuilder {
                $leadSelectArgs = $select;

                return $leadSelectBuilder;
            }
        );

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Lead::class, $leadRepo],
        ]);
        $this->entityManager->method('saveEntity')->willReturnCallback(
            function (Entity $entity) use (&$events): void {
                $events[] = 'save:' . $entity->getEntityType();
            }
        );

        $contactRel = $this->createMock(\Espo\ORM\Repository\RDBRelation::class);
        $this->entityManager->method('getRelation')->willReturn($contactRel);

        $getEntityCount = 0;
        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-tx-1')->willReturnCallback(
            function () use (&$getEntityCount, &$events, $lead): Lead {
                $getEntityCount++;
                $events[] = $getEntityCount === 1 ? 'lead:preRead' : 'lead:txRead';

                return $lead;
            }
        );

        $accountService = $this->createMock(RecordService::class);
        $accountService->method('create')->willReturnCallback(
            function () use (&$events, $account): CreateResult {
                $events[] = 'create:Account';

                return new CreateResult($account);
            }
        );

        $contactService = $this->createMock(RecordService::class);
        $contactService->method('create')->willReturnCallback(
            function () use (&$events, $contact): CreateResult {
                $events[] = 'create:Contact';

                return new CreateResult($contact);
            }
        );

        $opportunityService = $this->createMock(RecordService::class);
        $opportunityService->method('create')->willReturnCallback(
            function () use (&$events, $opportunity): CreateResult {
                $events[] = 'create:Opportunity';

                return new CreateResult($opportunity);
            }
        );

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
            [Contact::class, $contactService],
            [Opportunity::class, $opportunityService],
        ]);

        $this->acl->method('checkEntityEdit')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkField')->willReturn(false);
        $this->acl->method('checkLink')->willReturn(false);
        $this->streamService->method('checkIsFollowed')->willReturn(false);

        $records = Values::create()
            ->with(Account::ENTITY_TYPE, (object) ['name' => 'Acme'])
            ->with(Contact::ENTITY_TYPE, (object) ['lastName' => 'Doe'])
            ->with(Opportunity::ENTITY_TYPE, (object) ['name' => 'Deal']);

        $result = $this->service->convert('lead-tx-1', $records, new Params(skipDuplicateCheck: true));

        $this->assertSame(Lead::STATUS_CONVERTED, $result->getStatus());
        $this->assertTrue($forUpdateCalled, 'Convert must acquire FOR UPDATE lock on Lead inside transaction.');
        $this->assertSame([Attribute::ID, Attribute::DELETED, 'status'], $leadSelectArgs, 'Lead FOR UPDATE lock must select only own-table scalar columns (zero LEFT JOINs).');
        $this->assertSame([Attribute::ID => 'lead-tx-1'], $leadWhereArgs);
        $this->assertSame(
            [
                'lead:preRead',
                'tx:start',
                'lead:forUpdate',
                'lead:txRead',
                'create:Account',
                'create:Contact',
                'create:Opportunity',
                'save:Lead',
                'tx:commit',
            ],
            $events,
            'All mutations must run inside TransactionManager::run() after Lead FOR UPDATE lock.'
        );
    }

    public function testConvertRollsBackTransactionWhenDownstreamCreationFails(): void
    {
        $txStarted = false;
        $txRolledBack = false;
        $txCommitted = false;

        $lead = $this->createLeadEntity('lead-rollback', 'In Process');
        $lockedLead = $this->createLeadEntity('lead-rollback', 'In Process');
        $account = $this->createSimpleEntity(Account::class, Account::ENTITY_TYPE, 'acc-orphan');
        $contact = $this->createContactEntity('con-orphan');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(
            function (Closure $fn) use (&$txStarted, &$txRolledBack, &$txCommitted): mixed {
                $txStarted = true;

                try {
                    $result = $fn();
                    $txCommitted = true;

                    return $result;
                } catch (Throwable $e) {
                    $txRolledBack = true;

                    throw $e;
                }
            }
        );
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $leadRepo = $this->createLeadLockRepo($lockedLead);
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Lead::class, $leadRepo],
        ]);
        $this->entityManager->expects($this->never())->method('saveEntity');

        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-rollback')->willReturn($lead);

        $accountService = $this->createMock(RecordService::class);
        $accountService->method('create')->willReturn(new CreateResult($account));

        $contactService = $this->createMock(RecordService::class);
        $contactService->method('create')->willReturn(new CreateResult($contact));

        $opportunityService = $this->createMock(RecordService::class);
        $opportunityService->method('create')->willThrowException(new BadRequest('Invalid opportunity stage.'));

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
            [Contact::class, $contactService],
            [Opportunity::class, $opportunityService],
        ]);

        $this->acl->method('checkEntityEdit')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);

        $records = Values::create()
            ->with(Account::ENTITY_TYPE, (object) ['name' => 'Acme'])
            ->with(Contact::ENTITY_TYPE, (object) ['lastName' => 'Doe'])
            ->with(Opportunity::ENTITY_TYPE, (object) ['name' => 'Bad Deal']);

        $caught = false;

        try {
            $this->service->convert('lead-rollback', $records, new Params(skipDuplicateCheck: true));
        } catch (BadRequest) {
            $caught = true;
        }

        $this->assertTrue($caught, 'Downstream BadRequest must propagate.');
        $this->assertTrue($txStarted, 'Conversion must execute inside TransactionManager::run().');
        $this->assertTrue($txRolledBack, 'Downstream Opportunity failure must roll back Account/Contact writes.');
        $this->assertFalse($txCommitted, 'Failed conversion must never commit.');
    }

    public function testConvertRejectsAlreadyConvertedLeadPreTxWithoutLockAndPostLockRaceWithConflict(): void
    {
        // Case A: Already Converted on pre-tx read -> rejects with Conflict BEFORE starting transaction or locking.
        $alreadyConverted = $this->createLeadEntity('lead-conv-a', Lead::STATUS_CONVERTED);

        $txManagerA = $this->createMock(TransactionManager::class);
        $txManagerA->expects($this->never())->method('run');
        $this->entityManager->method('getTransactionManager')->willReturn($txManagerA);

        $leadServiceA = $this->createMock(RecordService::class);
        $leadServiceA->method('getEntity')->with('lead-conv-a')->willReturn($alreadyConverted);

        $accountServiceA = $this->createMock(RecordService::class);
        $accountServiceA->expects($this->never())->method('create');

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadServiceA],
            [Account::class, $accountServiceA],
        ]);
        $this->acl->method('checkEntityEdit')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);

        $caughtA = false;

        try {
            $this->service->convert(
                'lead-conv-a',
                Values::create()->with(Account::ENTITY_TYPE, (object) ['name' => 'Dup']),
                new Params(skipDuplicateCheck: true)
            );
        } catch (Conflict) {
            $caughtA = true;
        }

        $this->assertTrue($caughtA, 'Already-converted Lead must be rejected with 409 Conflict.');

        // Case B: Concurrent race — Lead is In Process pre-tx, then Converted when FOR UPDATE acquires lock.
        $aclB = $this->createMock(Acl::class);
        $aclB->method('checkEntityEdit')->willReturn(true);
        $aclB->method('checkScope')->willReturn(true);
        $containerB = $this->createMock(ServiceContainer::class);
        $emB = $this->createMock(EntityManager::class);

        $rolledBackB = false;
        $txManagerB = $this->createMock(TransactionManager::class);
        $txManagerB->method('run')->willReturnCallback(
            function (Closure $fn) use (&$rolledBackB): mixed {
                try {
                    return $fn();
                } catch (Throwable $e) {
                    $rolledBackB = true;

                    throw $e;
                }
            }
        );
        $emB->method('getTransactionManager')->willReturn($txManagerB);

        $preLead = $this->createLeadEntity('lead-conv-b', 'In Process');
        $lockedConvertedLead = $this->createLeadEntity('lead-conv-b', Lead::STATUS_CONVERTED);
        $leadRepoB = $this->createLeadLockRepo($lockedConvertedLead);
        $emB->method('getRDBRepositoryByClass')->willReturnMap([
            [Lead::class, $leadRepoB],
        ]);
        $emB->expects($this->never())->method('saveEntity');

        $leadServiceB = $this->createMock(RecordService::class);
        $leadServiceB->method('getEntity')->with('lead-conv-b')->willReturn($preLead);
        $accountServiceB = $this->createMock(RecordService::class);
        $accountServiceB->expects($this->never())->method('create');

        $containerB->method('getByClass')->willReturnMap([
            [Lead::class, $leadServiceB],
            [Account::class, $accountServiceB],
        ]);

        $serviceB = new ConvertService(
            $aclB,
            $containerB,
            $emB,
            $this->user,
            $this->streamService,
            $this->metadata,
            $this->fieldUtil,
        );

        $caughtB = false;

        try {
            $serviceB->convert(
                'lead-conv-b',
                Values::create()->with(Account::ENTITY_TYPE, (object) ['name' => 'Race Dup']),
                new Params(skipDuplicateCheck: true)
            );
        } catch (Conflict) {
            $caughtB = true;
        }

        $this->assertTrue($caughtB, 'Concurrent Lead conversion race must throw Conflict after FOR UPDATE sees Converted.');
        $this->assertTrue($rolledBackB, 'Race Conflict must roll back transaction.');
    }

    public function testConvertRejectsConcurrentlySoftDeletedLeadAfterLockWithNotFound(): void
    {
        $preLead = $this->createLeadEntity('lead-del-race', 'In Process');
        $rolledBack = false;

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(
            function (Closure $fn) use (&$rolledBack): mixed {
                try {
                    return $fn();
                } catch (Throwable $e) {
                    $rolledBack = true;

                    throw $e;
                }
            }
        );
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        // Concurrent delete occurred before FOR UPDATE acquired lock -> findOne() returns null.
        $leadRepo = $this->createLeadLockRepo(null);
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Lead::class, $leadRepo],
        ]);
        $this->entityManager->expects($this->never())->method('saveEntity');

        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-del-race')->willReturn($preLead);

        $accountService = $this->createMock(RecordService::class);
        $accountService->expects($this->never())->method('create');

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
        ]);

        $this->acl->method('checkEntityEdit')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);

        $caught = false;

        try {
            $this->service->convert(
                'lead-del-race',
                Values::create()->with(Account::ENTITY_TYPE, (object) ['name' => 'Ghost']),
                new Params(skipDuplicateCheck: true)
            );
        } catch (NotFound) {
            $caught = true;
        }

        $this->assertTrue($caught, 'Concurrently deleted Lead must fail with NotFound after FOR UPDATE.');
        $this->assertTrue($rolledBack, 'Deleted Lead race must roll back transaction.');
    }

    public function testConvertReChecksEditAclInsideTransactionAfterLock(): void
    {
        $preLead = $this->createLeadEntity('lead-acl-race', 'In Process');
        $reassignedLead = $this->createLeadEntity('lead-acl-race', 'In Process');
        $lockedLead = $this->createLeadEntity('lead-acl-race', 'In Process');
        $rolledBack = false;

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(
            function (Closure $fn) use (&$rolledBack): mixed {
                try {
                    return $fn();
                } catch (Throwable $e) {
                    $rolledBack = true;

                    throw $e;
                }
            }
        );
        $this->entityManager->method('getTransactionManager')->willReturn($txManager);

        $leadRepo = $this->createLeadLockRepo($lockedLead);
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Lead::class, $leadRepo],
        ]);
        $this->entityManager->expects($this->never())->method('saveEntity');

        $leadReadCall = 0;
        $leadService = $this->createMock(RecordService::class);
        $leadService->method('getEntity')->with('lead-acl-race')->willReturnCallback(
            function () use (&$leadReadCall, $preLead, $reassignedLead): Lead {
                $leadReadCall++;

                return $leadReadCall === 1 ? $preLead : $reassignedLead;
            }
        );

        $accountService = $this->createMock(RecordService::class);
        $accountService->expects($this->never())->method('create');

        $this->recordServiceContainer->method('getByClass')->willReturnMap([
            [Lead::class, $leadService],
            [Account::class, $accountService],
        ]);

        // Pre-tx edit check passes, but after FOR UPDATE Lead was reassigned so edit check now fails!
        $this->acl->method('checkEntityEdit')->willReturnCallback(
            fn (Entity $e): bool => $e === $preLead
        );
        $this->acl->method('checkScope')->willReturn(true);

        $caught = false;

        try {
            $this->service->convert(
                'lead-acl-race',
                Values::create()->with(Account::ENTITY_TYPE, (object) ['name' => 'Unauthorized']),
                new Params(skipDuplicateCheck: true)
            );
        } catch (Forbidden) {
            $caught = true;
        }

        $this->assertTrue($caught, 'Edit ACL revoked concurrently before FOR UPDATE must throw Forbidden.');
        $this->assertTrue($rolledBack, 'Post-lock Forbidden must roll back transaction.');
    }

    /**
     * @return RDBRepository<Lead>&MockObject
     */
    private function createLeadLockRepo(?Lead $lockedLead): RDBRepository&MockObject
    {
        $builder = $this->createMock(RDBSelectBuilder::class);
        $builder->method('where')->willReturnSelf();
        $builder->method('forUpdate')->willReturnSelf();
        $builder->method('findOne')->willReturn($lockedLead);

        /** @var RDBRepository<Lead>&MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->willReturn($builder);

        return $repo;
    }

    private function createLeadEntity(string $id, string $status): Lead
    {
        $lead = new Lead(Lead::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'deleted' => ['type' => Entity::BOOL],
                'status' => ['type' => Entity::VARCHAR],
                'title' => ['type' => Entity::VARCHAR],
                'createdAccountId' => ['type' => Entity::FOREIGN_ID],
                'createdContactId' => ['type' => Entity::FOREIGN_ID],
                'createdOpportunityId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ], $this->entityManager, $this->createMock(Helper::class));
        $lead->setMultiple(['id' => $id, 'deleted' => false, 'status' => $status]);
        $lead->setAsFetched();

        return $lead;
    }

    private function createContactEntity(string $id): Contact
    {
        $contact = new Contact(Contact::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ], $this->entityManager, $this->createMock(Helper::class));
        $contact->setMultiple(['id' => $id]);
        $contact->setAsFetched();

        return $contact;
    }

    /**
     * @template T of Entity
     * @param class-string<T> $class
     * @return T
     */
    private function createSimpleEntity(string $class, string $entityType, string $id): Entity
    {
        /** @var T $entity */
        $entity = new $class($entityType, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'originalLeadId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ], $this->entityManager);
        $entity->setMultiple(['id' => $id, 'name' => $entityType . '-' . $id]);
        $entity->setAsFetched();

        return $entity;
    }
}
