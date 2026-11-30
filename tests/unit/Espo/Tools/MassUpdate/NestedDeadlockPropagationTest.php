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

namespace tests\unit\Espo\Tools\MassUpdate;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\FieldProcessing\LinkMultiple\ListLoader as LinkMultipleLoader;
use Espo\Core\MassAction\Actions\MassDelete;
use Espo\Core\MassAction\Data as MassActionData;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\ORM\EntityCollection;
use Espo\ORM\Repository\RDBRepository;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceFactory;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\MassUpdate\Data;
use Espo\Tools\MassUpdate\Processor;
use Espo\Tools\MassUpdate\ValueMapPreparator;
use PDOException;
use PHPUnit\Framework\TestCase;

class NestedDeadlockPropagationTest extends TestCase
{
    public function testMassUpdateProcessorRethrowsDeadlockInsideOuterTransaction(): void
    {
        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(true);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getFieldList')->willReturn([]);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $entity = new CoreEntity('Account', [
            'attributes' => [
                'id' => ['type' => 'id'],
                'type' => ['type' => 'varchar'],
            ],
        ], $em);
        $entity->set('id', 'acc001');
        $entity->setAsFetched();

        $collection = new \Espo\ORM\EntityCollection([$entity], 'Account');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('sth')->willReturnSelf();
        $selectBuilder->method('find')->willReturn($collection);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($selectBuilder);

        $em->method('getRDBRepository')->willReturn($repo);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('saveEntity')->willThrowException(new DeadlockException(previous: new PDOException('Deadlock')));

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('getPermissionLevel')->willReturn(Table::LEVEL_YES);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $service = $this->createMock(RecordService::class);
        $service->method('checkAssignment')->willReturn(true);
        $serviceFactory = $this->createMock(ServiceFactory::class);
        $serviceFactory->method('createForUser')->willReturn($service);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $preparator = $this->createMock(ValueMapPreparator::class);
        $preparator->method('prepare')->willReturn((object) ['type' => 'Customer']);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user001');

        $processor = new Processor(
            $preparator,
            $queryBuilder,
            $acl,
            $serviceFactory,
            $em,
            $this->createMock(FieldUtil::class),
            $user,
            $this->createMock(LinkCheck::class),
            $this->createMock(LinkMultipleLoader::class),
            $this->createMock(Log::class),
        );

        $caughtDeadlock = false;
        try {
            $processor->process(
                Params::createWithIds('Account', ['acc001']),
                Data::create()->with('type', 'Customer')
            );
        } catch (DeadlockException) {
            $caughtDeadlock = true;
        }

        $this->assertTrue(
            $caughtDeadlock,
            'B1i/QA-MEDIUM-3: MassUpdate\\Processor must rethrow DeadlockException when executing inside an outer transaction.'
        );
    }

    public function testMassDeleteRethrowsDeadlockInsideOuterTransactionAndSkipsStandalone(): void
    {
        foreach ([true, false] as $inTransaction) {
            $tm = $this->createMock(TransactionManager::class);
            $tm->method('isStarted')->willReturn($inTransaction);

            $em = $this->createMock(EntityManager::class);
            $entity = new CoreEntity('Account', [
                'attributes' => [
                    'id' => ['type' => 'id'],
                ],
            ], $em);
            $entity->set('id', 'acc002');
            $entity->setAsFetched();

            $collection = new EntityCollection([$entity], 'Account');

            $selectBuilder = $this->createMock(RDBSelectBuilder::class);
            $selectBuilder->method('sth')->willReturnSelf();
            $selectBuilder->method('find')->willReturn($collection);

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('clone')->willReturn($selectBuilder);
            $repo->method('remove')->willThrowException(new DeadlockException(previous: new PDOException('Deadlock')));

            $em->method('getRDBRepository')->willReturn($repo);
            $em->method('getTransactionManager')->willReturn($tm);

            $acl = $this->createMock(Acl::class);
            $acl->method('check')->willReturn(true);
            $acl->method('checkEntityDelete')->willReturn(true);
            $acl->method('getPermissionLevel')->willReturn(Table::LEVEL_YES);

            $service = $this->createMock(RecordService::class);
            $serviceFactory = $this->createMock(ServiceFactory::class);
            $serviceFactory->method('createForUser')->willReturn($service);

            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

            $user = $this->createMock(User::class);
            $user->method('getId')->willReturn('user001');

            $massDelete = new MassDelete(
                $queryBuilder,
                $acl,
                $serviceFactory,
                $em,
                $user,
                $this->createMock(Log::class),
            );

            $caughtDeadlock = false;
            $result = null;
            try {
                $result = $massDelete->process(
                    Params::createWithIds('Account', ['acc002']),
                    MassActionData::fromRaw((object) [])
                );
            } catch (DeadlockException) {
                $caughtDeadlock = true;
            }

            if ($inTransaction) {
                $this->assertTrue(
                    $caughtDeadlock,
                    'B1i/QA-MEDIUM-3: Core\\MassAction\\Actions\\MassDelete must rethrow DeadlockException inside an outer transaction.'
                );
            } else {
                $this->assertFalse($caughtDeadlock);
                $this->assertSame(0, $result?->getCount());
            }
        }
    }

    public function testMoveToFolderRethrowsDeadlockInsideOuterTransactionAndSkipsStandalone(): void
    {
        foreach ([true, false] as $inTransaction) {
            $tm = $this->createMock(TransactionManager::class);
            $tm->method('isStarted')->willReturn($inTransaction);

            $em = $this->createMock(EntityManager::class);
            $email = new CoreEntity('Email', [
                'attributes' => [
                    'id' => ['type' => 'id'],
                ],
            ], $em);
            $email->set('id', 'email001');
            $email->setAsFetched();

            $collection = new EntityCollection([$email], 'Email');

            $selectBuilder = $this->createMock(RDBSelectBuilder::class);
            $selectBuilder->method('sth')->willReturnSelf();
            $selectBuilder->method('select')->willReturnSelf();
            $selectBuilder->method('find')->willReturn($collection);

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('clone')->willReturn($selectBuilder);

            $em->method('getRDBRepositoryByClass')->willReturn($repo);
            $em->method('getTransactionManager')->willReturn($tm);

            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Email']));

            $inboxService = $this->createMock(\Espo\Tools\Email\InboxService::class);
            $inboxService->method('moveToFolder')
                ->willThrowException(new DeadlockException(previous: new PDOException('Deadlock')));

            $user = $this->createMock(User::class);
            $user->method('getId')->willReturn('user001');

            $action = new \Espo\Classes\MassAction\Email\MoveToFolder(
                $queryBuilder,
                $em,
                $inboxService,
                $user,
            );

            $caughtDeadlock = false;
            $result = null;
            try {
                $result = $action->process(
                    Params::createWithIds('Email', ['email001']),
                    MassActionData::fromRaw((object) ['folderId' => \Espo\Tools\Email\Folder::INBOX])
                );
            } catch (DeadlockException) {
                $caughtDeadlock = true;
            }

            if ($inTransaction) {
                $this->assertTrue(
                    $caughtDeadlock,
                    'B1k/QA-MED-4: MoveToFolder must rethrow DeadlockException inside an outer transaction.'
                );
            } else {
                $this->assertFalse($caughtDeadlock);
                $this->assertSame(0, $result?->getCount());
            }
        }
    }
}
