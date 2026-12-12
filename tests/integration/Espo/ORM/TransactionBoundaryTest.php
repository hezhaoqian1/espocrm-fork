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

namespace tests\integration\Espo\ORM;

use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\DeleteBuilder;
use RuntimeException;
use tests\integration\Core\BaseTestCase;
use tests\integration\Core\NoTransaction;

class TransactionBoundaryTest extends BaseTestCase
{
    #[NoTransaction]
    public function testZeroRowUnrelatePreservesFkAndRollbackInvalidatesManyManyCache(): void
    {
        $em = $this->getEntityManager();
        $tm = $em->getTransactionManager();

        $account1 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'TxBoundaryAcc1']);
        $account2 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'TxBoundaryAcc2']);
        $task = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'TxBoundaryTask',
            'accountId' => $account1->getId(),
            'parentId' => $account1->getId(),
            'parentType' => Account::ENTITY_TYPE,
        ]);
        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'TxBoundaryContact']);

        try {
            // 1. Real DB unrelate() with mismatched account must leave task FK intact in memory AND DB.
            $em->getRDBRepository(Task::ENTITY_TYPE)->getRelation($task, 'account')->unrelate($account2);
            $em->getRDBRepository(Task::ENTITY_TYPE)->getRelation($task, 'parent')->unrelate($account2);

            $this->assertSame($account1->getId(), $task->get('accountId'));
            $this->assertSame($account1->getId(), $task->getFetched('accountId'));
            $this->assertSame($account1->getId(), $task->get('parentId'));
            $this->assertSame(Account::ENTITY_TYPE, $task->get('parentType'));

            $reloadedTask = $em->getEntityById(Task::ENTITY_TYPE, $task->getId());
            $this->assertNotNull($reloadedTask);
            $this->assertSame($account1->getId(), $reloadedTask->get('accountId'));
            $this->assertSame($account1->getId(), $reloadedTask->get('parentId'));

            // Positive control: matching unrelate() clears FK in memory AND DB.
            $em->getRDBRepository(Task::ENTITY_TYPE)->getRelation($task, 'account')->unrelate($account1);
            $this->assertNull($task->get('accountId'));
            $this->assertNull($task->getFetched('accountId'));

            // 2. Rolled-back MANY_MANY relate() inside TransactionManager::run() must invalidate RDBRelations cache.
            $em->refreshEntity($contact);
            $em->refreshEntity($account1);

            try {
                $tm->run(function () use ($em, $contact, $account1): void {
                    $em->getRDBRepository(Contact::ENTITY_TYPE)->getRelation($contact, 'accounts')->relate($account1);
                    // Populate RDBRelations::$data cache via real Contact::getAccounts() inside uncommitted tx.
                    $cachedAccounts = $contact->getAccounts();
                    $cachedIds = array_map(static fn ($e): string => $e->getId(), iterator_to_array($cachedAccounts));
                    $this->assertContains($account1->getId(), $cachedIds);

                    throw new RuntimeException('Abort MANY_MANY relation tx');
                });
                $this->fail('Expected RuntimeException');
            } catch (RuntimeException) {
                // Expected rollback.
            }

            // After rollback, getAccounts() must re-query DB and NOT return the rolled-back account.
            $afterAccounts = $contact->getAccounts();
            $afterIds = array_map(static fn ($e): string => $e->getId(), iterator_to_array($afterAccounts));
            $this->assertNotContains(
                $account1->getId(),
                $afterIds,
                'QA 02:13: Rolled-back MANY_MANY relate() must invalidate cached RDBRelations on Contact.'
            );

            // 3. Rolled-back BaseMapper::unrelateAll() restores BELONGS_TO FK.
            $task->set('accountId', $account1->getId());
            $em->saveEntity($task);
            $em->refreshEntity($task);

            try {
                $tm->run(function () use ($em, $task): void {
                    $em->getMapper()->unrelateAll($task, 'account');
                    $this->assertNull($task->get('accountId'));

                    throw new RuntimeException('Abort unrelateAll');
                });
                $this->fail('Expected RuntimeException');
            } catch (RuntimeException) {
                // Expected rollback.
            }

            $this->assertSame($account1->getId(), $task->get('accountId'));
            $this->assertSame($account1->getId(), $task->getFetched('accountId'));
        } finally {
            foreach (
                [
                    [Task::ENTITY_TYPE, $task->getId()],
                    [Contact::ENTITY_TYPE, $contact->getId()],
                    [Account::ENTITY_TYPE, $account1->getId()],
                    [Account::ENTITY_TYPE, $account2->getId()],
                ] as [$type, $id]
            ) {
                $em->getQueryExecutor()->execute(
                    DeleteBuilder::create()->from($type)->where([Attribute::ID => $id])->build()
                );
            }
        }
    }
}
