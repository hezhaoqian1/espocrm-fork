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

namespace tests\integration\Espo\QaRegression;

use Espo\Classes\Jobs\Cleanup;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Entities\Note;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\Name\Attribute;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Tools\Stars\StarService;
use Espo\Tools\Stream\Service as StreamService;
use integration\Core\NoTransaction;
use PDO;
use tests\integration\Core\BaseTestCase;

class CascadeDeleteOrphanRegressionTest extends BaseTestCase
{
    /**
     * Multi-level cascade soft-delete (`Account -> Opportunity -> Task`) with raw MariaDB SQL audit
     * of child, sibling, junction (`account_contact`, `entity_team`, `entity_email_address`),
     * stream (`stream_subscription`, `note`, `attachment`) tables and ORM ghost-link exclusion.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testMultiLevelCascadeDeleteAndRawSqlAuditOfChildAndJunctionTables(): void
    {
        $cascadeMap = [
            Account::ENTITY_TYPE => ['opportunities'],
            Opportunity::ENTITY_TYPE => ['tasks'],
        ];
        $cascadeSaved = false;
        try {
        $this->enableCascadeRemoval($cascadeMap);
        $cascadeSaved = true;

        $em = $this->getEntityManager();

        $team = $em->createEntity(Team::ENTITY_TYPE, [
            Field::NAME => 'Cascade Audit Team',
        ]);

        $follower = $this->createUser('cascade-stream-follower', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $emailAddressValue = 'cascade-audit@example.test';

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Cascade Audit Root Account',
            Field::EMAIL_ADDRESS => $emailAddressValue,
            'teamsIds' => [$team->getId()],
        ]);

        $opp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Cascade Audit Opportunity',
            'accountId' => $account->getId(),
        ]);

        $task = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Cascade Audit Nested Task',
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opp->getId(),
        ]);

        // Non-cascading sibling Contact: `Contact\Accounts` hook also creates an `account_contact` middle row.
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Cascade Sibling Contact',
            Contact::ATTR_ACCOUNT_ID => $account->getId(),
        ]);

        // Stream Post Note + Attachment parented to the Account.
        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($account)
            ->setType(Note::TYPE_POST)
            ->setPost('Cascade audit post on account');
        $em->saveEntity($note);

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('cascade-audit.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('attachments')
            ->setParent($note)
            ->setContents('cascade audit attachment payload');
        $em->saveEntity($attachment);

        /** @var StreamService $streamService */
        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $this->assertTrue($streamService->followEntity($account, $follower->getId()));
        $this->assertTrue($streamService->followEntity($opp, $follower->getId()));
        $this->assertTrue($streamService->followEntity($task, $follower->getId()));

        $accountId = $account->getId();
        $oppId = $opp->getId();
        $taskId = $task->getId();
        $contactId = $contact->getId();
        $teamId = $team->getId();
        $noteId = $note->getId();
        $attachmentId = $attachment->getId();

        // Pre-delete raw SQL & ORM join baseline.
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$accountId' AND contact_id = '$contactId' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_team WHERE entity_type = 'Account' AND entity_id = '$accountId' AND team_id = '$teamId' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Account' AND entity_id = '$accountId' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription WHERE entity_type = 'Account' AND entity_id = '$accountId'"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription WHERE entity_type = 'Opportunity' AND entity_id = '$oppId'"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription WHERE entity_type = 'Task' AND entity_id = '$taskId'"
        ));
        $this->assertSame(
            1,
            $em->getRDBRepositoryByClass(Account::class)
                ->join(Field::TEAMS)
                ->where(['teams.id' => $teamId])
                ->count()
        );
        $this->assertNotNull(
            $em->getRDBRepositoryByClass(Contact::class)
                ->join(Contact::FIELD_ACCOUNTS)
                ->where([Attribute::ID => $contactId])
                ->findOne()
        );

        // Soft-delete root Account through Record\Service.
        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $accountService->delete($accountId, DeleteParams::create());

        // Raw SQL audit of cascaded entities: deleted = 1 and monotonic modified_at for DefaultRestorer.
        $accountRow = $this->fetchDeletedStateRow('account', $accountId);
        $oppRow = $this->fetchDeletedStateRow('opportunity', $oppId);
        $taskRow = $this->fetchDeletedStateRow('task', $taskId);
        $contactRow = $this->fetchDeletedStateRow('contact', $contactId);
        $teamRow = $this->fetchDeletedStateRow('team', $teamId);

        $this->assertSame(1, (int) $accountRow['deleted']);
        $this->assertSame(1, (int) $oppRow['deleted']);
        $this->assertSame(1, (int) $taskRow['deleted']);
        $this->assertSame(0, (int) $contactRow['deleted']);
        $this->assertSame(0, (int) $teamRow['deleted']);

        $this->assertNotEmpty($accountRow['modified_at']);
        $this->assertGreaterThanOrEqual((string) $accountRow['modified_at'], (string) $oppRow['modified_at']);
        $this->assertGreaterThanOrEqual((string) $oppRow['modified_at'], (string) $taskRow['modified_at']);

        // Cascaded entities must be invisible to active ORM lookups.
        $this->assertNull($em->getRDBRepositoryByClass(Account::class)->getById($accountId));
        $this->assertNull($em->getRDBRepositoryByClass(Opportunity::class)->getById($oppId));
        $this->assertNull($em->getRDBRepositoryByClass(Task::class)->getById($taskId));

        // `Hooks\Common\Stream::afterRemove()` immediately hard-deletes `stream_subscription`
        // for the root Account AND every cascaded stream-enabled descendant.
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription WHERE entity_type = 'Account' AND entity_id = '$accountId'"
        ));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription WHERE entity_type = 'Opportunity' AND entity_id = '$oppId'"
        ));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription WHERE entity_type = 'Task' AND entity_id = '$taskId'"
        ));

        // Soft-delete preserves non-BUG-09 junction and note/attachment rows for `restoreDeleted()` reversibility,
        // while `account_contact` may either remain `deleted = 0` (stock 10.1.4) or transition to `deleted = 1`
        // if an ORM-based BUG-09 fix clears `Contact.accountId` (triggering `Hooks\Contact\Accounts::afterSave()`).
        // In all cases, ORM relations and lookups MUST expose ZERO ghost links to the soft-deleted Account.
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$accountId' AND contact_id = '$contactId' AND deleted IN (0, 1)"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_team WHERE entity_type = 'Account' AND entity_id = '$accountId' AND team_id = '$teamId' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Account' AND entity_id = '$accountId' AND deleted = 0"
        ));
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('note', $noteId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('attachment', $attachmentId)['deleted']);

        // Active Contact must NOT see ghost links to the soft-deleted Account through any ORM path.
        $reloadedContact = $em->getRDBRepositoryByClass(Contact::class)->getById($contactId);
        $this->assertNotNull($reloadedContact);
        $this->assertNull($reloadedContact->get('accountName'));
        $this->assertNull($reloadedContact->getAccount());
        $this->assertNull(
            $em->getRDBRepositoryByClass(Contact::class)
                ->join(Contact::FIELD_ACCOUNT)
                ->where([Attribute::ID => $contactId])
                ->findOne()
        );
        $this->assertNull(
            $em->getRDBRepositoryByClass(Contact::class)
                ->join(Contact::FIELD_ACCOUNTS)
                ->where([Attribute::ID => $contactId])
                ->findOne()
        );
        $this->assertCount(0, $em->getRelation($reloadedContact, Contact::FIELD_ACCOUNTS)->find());
        $this->assertNull($em->getRelation($reloadedContact, Contact::FIELD_ACCOUNT)->findOne());

        // Querying Accounts assigned to the surviving Team via `entity_team` MUST yield 0 ghost rows,
        // and EmailAddress lookup MUST NOT resolve to the soft-deleted Account.
        $this->assertSame(
            0,
            $em->getRDBRepositoryByClass(Account::class)
                ->join(Field::TEAMS)
                ->where(['teams.id' => $teamId])
                ->count()
        );

        $emailAddressRepository = $em->getRDBRepositoryByClass(EmailAddress::class);
        $this->assertInstanceOf(EmailAddressRepository::class, $emailAddressRepository);
        $this->assertNull($emailAddressRepository->getEntityByAddress($emailAddressValue));
        } finally {
            if ($cascadeSaved) {
                $this->disableCascadeRemoval($cascadeMap);
            }
        }
    }

    /**
     * `restoreDeleted()` MUST NOT resurrect children that were deleted independently prior to the
     * parent's cascade deletion (`DefaultRestorer` timestamp boundary isolation), and entities with
     * `deleteId: true` (`User`) MUST assign a unique non-zero `delete_id` on soft-delete and reset it
     * to `'0'` on restore.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testRestoreDeletedIsolatesPreviouslyDeletedChildrenAndResetsDeleteId(): void
    {
        $cascadeMap = [
            Account::ENTITY_TYPE => ['opportunities'],
            Opportunity::ENTITY_TYPE => ['tasks'],
        ];
        $cascadeSaved = false;
        try {
        $this->enableCascadeRemoval($cascadeMap);
        $cascadeSaved = true;

        $em = $this->getEntityManager();
        $serviceContainer = $this->getContainer()->getByClass(ServiceContainer::class);
        $accountService = $serviceContainer->getByClass(Account::class);
        $opportunityService = $serviceContainer->getByClass(Opportunity::class);
        $taskService = $serviceContainer->getByClass(Task::class);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Isolation Root Account',
        ]);

        $opp1 = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Pre-Deleted Opportunity 1',
            'accountId' => $account->getId(),
        ]);

        $task1 = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Pre-Deleted Task 1',
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opp1->getId(),
        ]);

        $opp2 = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Cascade-Deleted Opportunity 2',
            'accountId' => $account->getId(),
        ]);

        $task2 = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Cascade-Deleted Task 2',
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opp2->getId(),
        ]);

        // Level-2 pre-deleted child directly under Opp 2 (which WILL be restored with Account A).
        $preDeletedTaskUnderOpp2 = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Pre-Deleted Task Under Restored Opp 2',
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opp2->getId(),
        ]);

        $accountId = $account->getId();
        $opp1Id = $opp1->getId();
        $task1Id = $task1->getId();
        $opp2Id = $opp2->getId();
        $task2Id = $task2->getId();
        $preDeletedTaskUnderOpp2Id = $preDeletedTaskUnderOpp2->getId();

        // Step 1: Delete Opportunity 1 (cascades to Task 1) and pre-delete a Task under Opp 2 independently.
        $opportunityService->delete($opp1Id, DeleteParams::create());
        $taskService->delete($preDeletedTaskUnderOpp2Id, DeleteParams::create());

        $this->assertSame(1, (int) $this->fetchDeletedStateRow('opportunity', $opp1Id)['deleted']);
        $this->assertSame(1, (int) $this->fetchDeletedStateRow('task', $task1Id)['deleted']);
        $this->assertSame(1, (int) $this->fetchDeletedStateRow('task', $preDeletedTaskUnderOpp2Id)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('opportunity', $opp2Id)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('task', $task2Id)['deleted']);

        // Deterministically separate deletion timestamps by 60 seconds (avoiding wall-clock sleep and
        // same-second DATETIME truncation in DefaultRestorer's `modifiedAt >=` predicate).
        $this->backdateModifiedAt('opportunity', $opp1Id, '60 SECOND');
        $this->backdateModifiedAt('task', $task1Id, '60 SECOND');
        $this->backdateModifiedAt('task', $preDeletedTaskUnderOpp2Id, '60 SECOND');

        $opp1DeletedAt = (string) $this->fetchDeletedStateRow('opportunity', $opp1Id)['modified_at'];
        $task1DeletedAt = (string) $this->fetchDeletedStateRow('task', $task1Id)['modified_at'];
        $preDeletedTaskUnderOpp2DeletedAt = (string) $this->fetchDeletedStateRow('task', $preDeletedTaskUnderOpp2Id)['modified_at'];

        // Step 2: Delete Account A (cascades ONLY to active Opp 2 & Task 2; leaves pre-deleted rows untouched).
        $accountService->delete($accountId, DeleteParams::create());

        $accountRowAfterDelete = $this->fetchDeletedStateRow('account', $accountId);
        $opp1RowAfterAccountDelete = $this->fetchDeletedStateRow('opportunity', $opp1Id);
        $task1RowAfterAccountDelete = $this->fetchDeletedStateRow('task', $task1Id);
        $preDeletedTaskUnderOpp2AfterDelete = $this->fetchDeletedStateRow('task', $preDeletedTaskUnderOpp2Id);
        $opp2RowAfterAccountDelete = $this->fetchDeletedStateRow('opportunity', $opp2Id);
        $task2RowAfterAccountDelete = $this->fetchDeletedStateRow('task', $task2Id);

        $this->assertSame(1, (int) $accountRowAfterDelete['deleted']);
        $this->assertSame(1, (int) $opp2RowAfterAccountDelete['deleted']);
        $this->assertSame(1, (int) $task2RowAfterAccountDelete['deleted']);

        $this->assertSame($opp1DeletedAt, (string) $opp1RowAfterAccountDelete['modified_at']);
        $this->assertSame($task1DeletedAt, (string) $task1RowAfterAccountDelete['modified_at']);
        $this->assertSame(
            $preDeletedTaskUnderOpp2DeletedAt,
            (string) $preDeletedTaskUnderOpp2AfterDelete['modified_at']
        );
        $this->assertLessThan((string) $accountRowAfterDelete['modified_at'], $opp1DeletedAt);
        $this->assertLessThan((string) $opp2RowAfterAccountDelete['modified_at'], $preDeletedTaskUnderOpp2DeletedAt);
        $this->assertGreaterThanOrEqual(
            (string) $accountRowAfterDelete['modified_at'],
            (string) $opp2RowAfterAccountDelete['modified_at']
        );
        $this->assertGreaterThanOrEqual(
            (string) $opp2RowAfterAccountDelete['modified_at'],
            (string) $task2RowAfterAccountDelete['modified_at']
        );

        // Negative guard 1: non-admin user MUST be denied restoreDeleted() with Forbidden (403)
        // and the soft-deleted Account + children MUST remain deleted in MariaDB.
        $this->createUser('restore-non-admin', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $this->authenticate('restore-non-admin');

        $nonAdminAccountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $restoreForbidden = false;

        try {
            $nonAdminAccountService->restoreDeleted($accountId);
        } catch (Forbidden) {
            $restoreForbidden = true;
        }

        $this->assertTrue($restoreForbidden, 'Non-admin user calling restoreDeleted() must receive Forbidden.');
        $this->assertSame(1, (int) $this->fetchDeletedStateRow('account', $accountId)['deleted']);
        $this->assertSame(1, (int) $this->fetchDeletedStateRow('opportunity', $opp2Id)['deleted']);

        // Switch back to system/admin user to perform legitimate restoration.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $serviceContainer = $this->getContainer()->getByClass(ServiceContainer::class);
        $accountService = $serviceContainer->getByClass(Account::class);

        // Step 3: Restore Account A -> restores Account A, Opp 2, Task 2 ONLY (level-1 & level-2 isolation).
        $accountService->restoreDeleted($accountId);

        // Negative guard 2: calling restoreDeleted() on an ACTIVE (already-restored) record MUST throw Conflict (409).
        $restoreConflict = false;

        try {
            $accountService->restoreDeleted($accountId);
        } catch (Conflict) {
            $restoreConflict = true;
        }

        $this->assertTrue($restoreConflict, 'Calling restoreDeleted() on an active record must throw Conflict (409).');

        // Restored batch is active via both ORM and raw SQL.
        $this->assertNotNull($em->getRDBRepositoryByClass(Account::class)->getById($accountId));
        $this->assertNotNull($em->getRDBRepositoryByClass(Opportunity::class)->getById($opp2Id));
        $this->assertNotNull($em->getRDBRepositoryByClass(Task::class)->getById($task2Id));

        $this->assertSame(0, (int) $this->fetchDeletedStateRow('account', $accountId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('opportunity', $opp2Id)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('task', $task2Id)['deleted']);

        // Previously deleted Opp 1, Task 1, AND Task under restored Opp 2 MUST remain soft-deleted.
        $this->assertNull($em->getRDBRepositoryByClass(Opportunity::class)->getById($opp1Id));
        $this->assertNull($em->getRDBRepositoryByClass(Task::class)->getById($task1Id));
        $this->assertNull($em->getRDBRepositoryByClass(Task::class)->getById($preDeletedTaskUnderOpp2Id));

        $this->assertSame(1, (int) $this->fetchDeletedStateRow('opportunity', $opp1Id)['deleted']);
        $this->assertSame(1, (int) $this->fetchDeletedStateRow('task', $task1Id)['deleted']);
        $this->assertSame(1, (int) $this->fetchDeletedStateRow('task', $preDeletedTaskUnderOpp2Id)['deleted']);

        // Step 4: Verify `delete_id` lifecycle on an entity that enables `entityDefs.*.deleteId = true` (`User`).
        $user = $this->createUser('delete-id-lifecycle-user');
        $userId = $user->getId();
        $userService = $serviceContainer->getByClass(User::class);

        $userRowActive = $this->fetchUserDeleteIdRow($userId);
        $this->assertSame(0, (int) $userRowActive['deleted']);
        $this->assertSame('0', (string) $userRowActive['delete_id']);

        $userService->delete($userId, DeleteParams::create());

        $userRowDeleted = $this->fetchUserDeleteIdRow($userId);
        $this->assertSame(1, (int) $userRowDeleted['deleted']);
        $this->assertNotSame('0', (string) $userRowDeleted['delete_id']);
        $this->assertNotSame('', (string) $userRowDeleted['delete_id']);

        $userService->restoreDeleted($userId);

        $userRowRestored = $this->fetchUserDeleteIdRow($userId);
        $this->assertSame(0, (int) $userRowRestored['deleted']);
        $this->assertSame('0', (string) $userRowRestored['delete_id']);
        } finally {
            if ($cascadeSaved) {
                $this->disableCascadeRemoval($cascadeMap);
            }
        }
    }

    /**
     * Hard delete (`RDBRepository::deleteFromDb()`) and `Espo\Classes\Jobs\Cleanup` deleted-record
     * purging MUST physically remove expired soft-deleted rows, junction rows, notes, attachments
     * (including disk storage), and orphaned star subscriptions while keeping active records safe.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testHardDeleteFromDbAndCleanupJobPurgeOrphansCleanly(): void
    {
        $cascadeMap = [
            Account::ENTITY_TYPE => ['opportunities'],
            Opportunity::ENTITY_TYPE => ['tasks'],
        ];
        $cascadeSaved = false;
        try {
        $this->enableCascadeRemoval($cascadeMap);
        $cascadeSaved = true;

        $em = $this->getEntityManager();
        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        // Part A: `deleteFromDb($id, onlyDeleted: true)` safety guard & physical deletion.
        $directAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Direct Hard-Delete Account',
        ]);
        $directContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Direct Hard-Delete Contact',
            Contact::ATTR_ACCOUNT_ID => $directAccount->getId(),
        ]);

        $directAccountId = $directAccount->getId();
        $directContactId = $directContact->getId();

        // Calling deleteFromDb(..., onlyDeleted: true) on an ACTIVE record MUST NOT remove it.
        $em->getRDBRepository(Account::ENTITY_TYPE)->deleteFromDb($directAccountId, true);

        $this->assertSame(1, $this->queryCount("SELECT COUNT(*) FROM account WHERE id = '$directAccountId'"));
        $this->assertNotNull($em->getRDBRepositoryByClass(Account::class)->getById($directAccountId));

        // After soft-delete, deleteFromDb(..., onlyDeleted: true) physically removes the row.
        $accountService->delete($directAccountId, DeleteParams::create());
        $em->getRDBRepository(Account::ENTITY_TYPE)->deleteFromDb($directAccountId, true);

        $this->assertSame(0, $this->queryCount("SELECT COUNT(*) FROM account WHERE id = '$directAccountId'"));

        $reloadedDirectContact = $em->getRDBRepositoryByClass(Contact::class)->getById($directContactId);
        $this->assertNotNull($reloadedDirectContact);
        $this->assertNull($reloadedDirectContact->getAccount());
        $this->assertNull(
            $em->getRDBRepositoryByClass(Contact::class)
                ->join(Contact::FIELD_ACCOUNT)
                ->where([Attribute::ID => $directContactId])
                ->findOne()
        );
        $this->assertCount(0, $em->getRelation($reloadedDirectContact, Contact::FIELD_ACCOUNTS)->find());

        // Part B: Full `Cleanup` job purge of expired soft-deleted Account + cascaded tree + orphans.
        $team = $em->createEntity(Team::ENTITY_TYPE, [
            Field::NAME => 'Cleanup Audit Team',
        ]);
        $starUser = $this->createUser('cleanup-star-user', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $purgeEmail = 'cleanup-orphan-audit@example.test';

        $purgeAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Cleanup Purge Root Account',
            Field::EMAIL_ADDRESS => $purgeEmail,
            'teamsIds' => [$team->getId()],
        ]);

        $purgeOpp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Cleanup Purge Opportunity',
            'accountId' => $purgeAccount->getId(),
        ]);

        $purgeTask = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Cleanup Purge Task',
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $purgeOpp->getId(),
        ]);

        $purgeContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Cleanup Surviving Contact',
            Contact::ATTR_ACCOUNT_ID => $purgeAccount->getId(),
        ]);

        $purgeNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($purgeAccount)
            ->setType(Note::TYPE_POST)
            ->setPost('Note to be purged with account');
        $em->saveEntity($purgeNote);

        $purgeAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('cleanup-purge.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('attachments')
            ->setParent($purgeNote)
            ->setContents('file content to be physically purged');
        $em->saveEntity($purgeAttachment);

        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $this->assertTrue($fileStorageManager->exists($purgeAttachment));

        /** @var StarService $starService */
        $starService = $this->getInjectableFactory()->create(StarService::class);
        $starService->star($purgeAccount, $starUser);

        $purgeAccountId = $purgeAccount->getId();
        $purgeOppId = $purgeOpp->getId();
        $purgeTaskId = $purgeTask->getId();
        $purgeContactId = $purgeContact->getId();
        $teamId = $team->getId();
        $purgeNoteId = $purgeNote->getId();
        $purgeAttachmentId = $purgeAttachment->getId();

        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM star_subscription WHERE entity_type = 'Account' AND entity_id = '$purgeAccountId'"
        ));

        // Recently soft-deleted Account within retention window MUST NOT be prematurely purged.
        $freshDeletedAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Fresh Soft-Deleted Retained Account',
        ]);
        $freshDeletedAccountId = $freshDeletedAccount->getId();
        $accountService->delete($freshDeletedAccountId, DeleteParams::create());

        // Soft-delete Account (cascades to Opportunity & Task), then age past cleanupDeletedRecordsPeriod (1 day).
        $accountService->delete($purgeAccountId, DeleteParams::create());

        $this->backdateModifiedAt('account', $purgeAccountId, '3 DAY');
        $this->backdateModifiedAt('opportunity', $purgeOppId, '3 DAY');
        $this->backdateModifiedAt('task', $purgeTaskId, '3 DAY');

        $originalCleanupDeletedRecords = $this->getConfig()->get('cleanupDeletedRecords');
        $originalCleanupDeletedRecordsPeriod = $this->getConfig()->get('cleanupDeletedRecordsPeriod');

        $this->setConfigParams([
            'cleanupDeletedRecords' => true,
            'cleanupDeletedRecordsPeriod' => '1 day',
        ]);

        try {
            $cleanupJob = $this->getInjectableFactory()->create(Cleanup::class);
            $cleanupJob->run();
        } finally {
            $this->setConfigParams([
                'cleanupDeletedRecords' => $originalCleanupDeletedRecords,
                'cleanupDeletedRecordsPeriod' => $originalCleanupDeletedRecordsPeriod,
            ]);
        }

        // Physical removal verified via raw SQL across main, cascaded, junction, stream, and star tables.
        $this->assertSame(0, $this->queryCount("SELECT COUNT(*) FROM account WHERE id = '$purgeAccountId'"));
        $this->assertSame(0, $this->queryCount("SELECT COUNT(*) FROM opportunity WHERE id = '$purgeOppId'"));
        $this->assertSame(0, $this->queryCount("SELECT COUNT(*) FROM task WHERE id = '$purgeTaskId'"));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$purgeAccountId'"
        ));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM entity_team WHERE entity_type = 'Account' AND entity_id = '$purgeAccountId'"
        ));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Account' AND entity_id = '$purgeAccountId'"
        ));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM note WHERE id = '$purgeNoteId' OR (parent_type = 'Account' AND parent_id = '$purgeAccountId')"
        ));
        $this->assertSame(0, $this->queryCount("SELECT COUNT(*) FROM attachment WHERE id = '$purgeAttachmentId'"));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM star_subscription WHERE entity_type = 'Account' AND entity_id = '$purgeAccountId'"
        ));
        $this->assertFalse($fileStorageManager->exists($purgeAttachment));

        // Non-expired soft-deleted Account MUST remain intact in MariaDB for admin restore.
        $this->assertSame(1, (int) $this->fetchDeletedStateRow('account', $freshDeletedAccountId)['deleted']);

        // Non-cascading sibling Contact and Team remain active with zero dangling ORM links.
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('contact', $purgeContactId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('team', $teamId)['deleted']);

        $survivingContact = $em->getRDBRepositoryByClass(Contact::class)->getById($purgeContactId);
        $this->assertNotNull($survivingContact);
        $this->assertNull($survivingContact->getAccount());
        $this->assertCount(0, $em->getRelation($survivingContact, Contact::FIELD_ACCOUNTS)->find());

        $emailAddressRepository = $em->getRDBRepositoryByClass(EmailAddress::class);
        $this->assertInstanceOf(EmailAddressRepository::class, $emailAddressRepository);
        $this->assertNull($emailAddressRepository->getEntityByAddress($purgeEmail));
        } finally {
            if ($cascadeSaved) {
                $this->disableCascadeRemoval($cascadeMap);
            }
        }
    }

    /**
     * Negative ACL boundary with positive `own`-level cascade control: non-admin users with
     * `Account delete=no` or `delete=own` (on an admin-owned Account) MUST be rejected with
     * Forbidden (403) before ANY cascade soft-delete occurs, leaving the admin-owned Account,
     * Opportunity, Task, and junction tables intact (`deleted = 0`) in MariaDB — while
     * `cascade-delete-own` CAN delete its own assigned Account and cascade `deleted = 1` to
     * its child Opportunity.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testUnauthorizedNonAdminDeleteIsBlockedWithoutPartialCascadeOrOrphans(): void
    {
        $cascadeMap = [
            Account::ENTITY_TYPE => ['opportunities'],
            Opportunity::ENTITY_TYPE => ['tasks'],
        ];
        $cascadeSaved = false;
        try {
        $this->enableCascadeRemoval($cascadeMap);
        $cascadeSaved = true;

        $em = $this->getEntityManager();

        $team = $em->createEntity(Team::ENTITY_TYPE, [
            Field::NAME => 'Cascade ACL Guard Team',
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Protected Cascade Root Account',
            'teamsIds' => [$team->getId()],
        ]);

        $opp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Protected Cascade Opportunity',
            'accountId' => $account->getId(),
        ]);

        $task = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Protected Cascade Task',
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opp->getId(),
        ]);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Protected Cascade Contact',
            Contact::ATTR_ACCOUNT_ID => $account->getId(),
        ]);

        $this->createUser('cascade-delete-none', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $ownDeleteUser = $this->createUser('cascade-delete-own', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_OWN,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
            ],
        ]);

        // Positive own-level cascade control fixtures assigned to `cascade-delete-own`.
        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Own Cascade Control Account',
            'assignedUserId' => $ownDeleteUser->getId(),
        ]);

        $ownOpp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Own Cascade Control Opportunity',
            'accountId' => $ownAccount->getId(),
            'assignedUserId' => $ownDeleteUser->getId(),
        ]);

        $accountId = $account->getId();
        $oppId = $opp->getId();
        $taskId = $task->getId();
        $contactId = $contact->getId();
        $teamId = $team->getId();
        $ownAccountId = $ownAccount->getId();
        $ownOppId = $ownOpp->getId();

        // Pre-condition: own control fixtures are active before deletion.
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('account', $ownAccountId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('opportunity', $ownOppId)['deleted']);

        foreach (['cascade-delete-none', 'cascade-delete-own'] as $userName) {
            $this->authenticate($userName);

            $accountService = $this->getContainer()
                ->getByClass(ServiceContainer::class)
                ->getByClass(Account::class);

            $caughtForbidden = null;

            try {
                $accountService->delete($accountId, DeleteParams::create());
            } catch (Forbidden $e) {
                $caughtForbidden = $e;
            }

            $this->assertInstanceOf(
                Forbidden::class,
                $caughtForbidden,
                "User '$userName' without delete permission must receive Forbidden on Account delete."
            );
            $this->assertSame(403, $caughtForbidden->getCode());
        }

        // Positive own-level control: `cascade-delete-own` CAN delete its own Account and cascade to child Opportunity.
        $this->authenticate('cascade-delete-own');

        $ownAccountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $ownAccountService->delete($ownAccountId, DeleteParams::create());

        $this->assertSame(
            1,
            (int) $this->fetchDeletedStateRow('account', $ownAccountId)['deleted'],
            'Own Account delete as cascade-delete-own must soft-delete the own Account.'
        );
        $this->assertSame(
            1,
            (int) $this->fetchDeletedStateRow('opportunity', $ownOppId)['deleted'],
            'Own Account delete as cascade-delete-own must cascade soft-delete to child Opportunity.'
        );

        // Raw MariaDB SQL verification: zero admin-owned rows soft-deleted across root, cascaded children, and junctions.
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('account', $accountId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('opportunity', $oppId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('task', $taskId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('contact', $contactId)['deleted']);
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$accountId' AND contact_id = '$contactId' AND deleted = 0"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_team WHERE entity_type = 'Account' AND entity_id = '$accountId' AND team_id = '$teamId' AND deleted = 0"
        ));
        } finally {
            if ($cascadeSaved) {
                $this->disableCascadeRemoval($cascadeMap);
            }
        }
    }

    /**
     * Negative config boundary: when `cleanupDeletedRecords` is `false`, running `Cleanup::run()`
     * MUST NOT physically purge aged soft-deleted records or their cascaded children even when
     * `modified_at` is well past `cleanupDeletedRecordsPeriod`.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testCleanupJobDoesNotPurgeAgedSoftDeletedRecordsWhenCleanupDeletedRecordsDisabled(): void
    {
        $cascadeMap = [
            Account::ENTITY_TYPE => ['opportunities'],
        ];
        $cascadeSaved = false;
        try {
        $this->enableCascadeRemoval($cascadeMap);
        $cascadeSaved = true;

        $em = $this->getEntityManager();
        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Disabled Cleanup Retained Account',
        ]);
        $opp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Disabled Cleanup Retained Opportunity',
            'accountId' => $account->getId(),
        ]);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Disabled Cleanup Sibling Contact',
            Contact::ATTR_ACCOUNT_ID => $account->getId(),
        ]);

        $accountId = $account->getId();
        $oppId = $opp->getId();
        $contactId = $contact->getId();

        $accountService->delete($accountId, DeleteParams::create());
        $this->backdateModifiedAt('account', $accountId, '10 DAY');
        $this->backdateModifiedAt('opportunity', $oppId, '10 DAY');

        $originalCleanupDeletedRecords = $this->getConfig()->get('cleanupDeletedRecords');
        $originalCleanupDeletedRecordsPeriod = $this->getConfig()->get('cleanupDeletedRecordsPeriod');

        $this->setConfigParams([
            'cleanupDeletedRecords' => false,
            'cleanupDeletedRecordsPeriod' => '1 day',
        ]);

        try {
            $cleanupJob = $this->getInjectableFactory()->create(Cleanup::class);
            $cleanupJob->run();
        } finally {
            $this->setConfigParams([
                'cleanupDeletedRecords' => $originalCleanupDeletedRecords,
                'cleanupDeletedRecordsPeriod' => $originalCleanupDeletedRecordsPeriod,
            ]);
        }

        // Aged soft-deleted rows & junction link MUST NOT be physically purged when cleanupDeletedRecords is false.
        $this->assertSame(1, (int) $this->fetchDeletedStateRow('account', $accountId)['deleted']);
        $this->assertSame(1, (int) $this->fetchDeletedStateRow('opportunity', $oppId)['deleted']);
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$accountId' AND contact_id = '$contactId' AND deleted IN (0, 1)"
        ));
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('contact', $contactId)['deleted']);
        } finally {
            if ($cascadeSaved) {
                $this->disableCascadeRemoval($cascadeMap);
            }
        }
    }

    /**
     * Cascade diamond (`Account -> Opportunity -> Task` converging with `Account -> tasksPrimary -> Task`
     * and `Account -> tasks -> Task`) plus a mutual 2-node cascade cycle (`Account.originalLead` <->
     * `Lead.createdAccount`) MUST terminate cleanly without infinite recursion or partial soft-delete,
     * and `restoreDeleted()` MUST cleanly restore the entire graph.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testCascadeDiamondAndMutualCycleGraphsTerminateCleanlyWithoutPartialDelete(): void
    {
        $cascadeMap = [
            Account::ENTITY_TYPE => ['opportunities', 'tasks', 'tasksPrimary', 'originalLead'],
            Opportunity::ENTITY_TYPE => ['tasks'],
            Lead::ENTITY_TYPE => ['createdAccount'],
        ];
        $cascadeSaved = false;
        try {
        $this->enableCascadeRemoval($cascadeMap);
        $cascadeSaved = true;

        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Diamond & Cycle Root Account',
        ]);

        $opp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Diamond Branch Opportunity',
            'accountId' => $account->getId(),
        ]);

        // `Task\ParentLink` hook auto-populates `task.accountId = $account->getId()`,
        // creating a diamond: Account -> Opportunity -> Task AND Account.tasksPrimary -> Task.
        $diamondTask = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Diamond Converged Task',
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opp->getId(),
        ]);

        // Direct child Task reachable via BOTH `Account.tasks` (hasChildren) AND `Account.tasksPrimary` (hasMany).
        $directTask = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Direct Dual-Path Task',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
        ]);

        // Mutual 2-node cycle: Account.originalLead (hasOne) <-> Lead.createdAccount (belongsTo).
        $originLead = $em->createEntity(Lead::ENTITY_TYPE, [
            'lastName' => 'Mutual Cycle Origin Lead',
            'status' => Lead::STATUS_CONVERTED,
            'createdAccountId' => $account->getId(),
        ]);

        // Non-cascading sibling Contact guard must survive both cycle entry directions.
        $siblingContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Diamond Cycle Non-Cascading Contact',
            Contact::ATTR_ACCOUNT_ID => $account->getId(),
        ]);

        $accountId = $account->getId();
        $oppId = $opp->getId();
        $diamondTaskId = $diamondTask->getId();
        $directTaskId = $directTask->getId();
        $leadId = $originLead->getId();
        $siblingContactId = $siblingContact->getId();

        // Confirm diamond and cycle links are actually materialized in MariaDB before deletion.
        $this->assertSame($accountId, $diamondTask->get('accountId'));
        $this->assertSame($accountId, $directTask->get('accountId'));
        $this->assertSame($accountId, $originLead->get('createdAccountId'));

        $serviceContainer = $this->getContainer()->getByClass(ServiceContainer::class);
        $accountService = $serviceContainer->getByClass(Account::class);
        $leadService = $serviceContainer->getByClass(Lead::class);

        // Phase 1: Enter cycle from `Account` (`hasOne` -> `belongsTo`) + diamond root.
        $accountService->delete($accountId, DeleteParams::create());

        $accountRow = $this->fetchDeletedStateRow('account', $accountId);
        $oppRow = $this->fetchDeletedStateRow('opportunity', $oppId);
        $diamondTaskRow = $this->fetchDeletedStateRow('task', $diamondTaskId);
        $directTaskRow = $this->fetchDeletedStateRow('task', $directTaskId);
        $leadRow = $this->fetchDeletedStateRow('lead', $leadId);

        $this->assertSame(1, (int) $accountRow['deleted']);
        $this->assertSame(1, (int) $oppRow['deleted']);
        $this->assertSame(1, (int) $diamondTaskRow['deleted']);
        $this->assertSame(1, (int) $directTaskRow['deleted']);
        $this->assertSame(1, (int) $leadRow['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('contact', $siblingContactId)['deleted']);

        $rootDeletedAt = (string) $accountRow['modified_at'];
        $this->assertGreaterThanOrEqual($rootDeletedAt, (string) $oppRow['modified_at']);
        $this->assertGreaterThanOrEqual($rootDeletedAt, (string) $diamondTaskRow['modified_at']);
        $this->assertGreaterThanOrEqual($rootDeletedAt, (string) $directTaskRow['modified_at']);
        $this->assertGreaterThanOrEqual($rootDeletedAt, (string) $leadRow['modified_at']);

        // Restore from `Account` MUST traverse the diamond and mutual cycle cleanly without Conflict or looping.
        $accountService->restoreDeleted($accountId);

        $restoredAccount = $em->getRDBRepositoryByClass(Account::class)->getById($accountId);
        $restoredOpp = $em->getRDBRepositoryByClass(Opportunity::class)->getById($oppId);
        $restoredDiamondTask = $em->getRDBRepositoryByClass(Task::class)->getById($diamondTaskId);
        $restoredDirectTask = $em->getRDBRepositoryByClass(Task::class)->getById($directTaskId);
        $restoredLead = $em->getRDBRepositoryByClass(Lead::class)->getById($leadId);

        $this->assertNotNull($restoredAccount);
        $this->assertNotNull($restoredOpp);
        $this->assertNotNull($restoredDiamondTask);
        $this->assertNotNull($restoredDirectTask);
        $this->assertNotNull($restoredLead);

        $this->assertSame(0, (int) $this->fetchDeletedStateRow('account', $accountId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('opportunity', $oppId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('task', $diamondTaskId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('task', $directTaskId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('lead', $leadId)['deleted']);

        $this->assertSame($accountId, $restoredOpp->get('accountId'));
        $this->assertSame($oppId, $restoredDiamondTask->get('parentId'));
        $this->assertSame(Opportunity::ENTITY_TYPE, $restoredDiamondTask->get('parentType'));
        $this->assertSame($accountId, $restoredDiamondTask->get('accountId'));
        $this->assertSame($accountId, $restoredDirectTask->get('parentId'));
        $this->assertSame(Account::ENTITY_TYPE, $restoredDirectTask->get('parentType'));
        $this->assertSame($accountId, $restoredLead->get('createdAccountId'));

        // Phase 2: Enter cycle from the reverse `Lead` side (`belongsTo` -> `hasOne` back-edge + full diamond).
        $leadService->delete($leadId, DeleteParams::create());

        $leadRowReverse = $this->fetchDeletedStateRow('lead', $leadId);
        $accountRowReverse = $this->fetchDeletedStateRow('account', $accountId);
        $oppRowReverse = $this->fetchDeletedStateRow('opportunity', $oppId);
        $diamondTaskRowReverse = $this->fetchDeletedStateRow('task', $diamondTaskId);
        $directTaskRowReverse = $this->fetchDeletedStateRow('task', $directTaskId);

        $this->assertSame(1, (int) $leadRowReverse['deleted']);
        $this->assertSame(1, (int) $accountRowReverse['deleted']);
        $this->assertSame(1, (int) $oppRowReverse['deleted']);
        $this->assertSame(1, (int) $diamondTaskRowReverse['deleted']);
        $this->assertSame(1, (int) $directTaskRowReverse['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('contact', $siblingContactId)['deleted']);

        $leadDeletedAt = (string) $leadRowReverse['modified_at'];
        $this->assertGreaterThanOrEqual($leadDeletedAt, (string) $accountRowReverse['modified_at']);
        $this->assertGreaterThanOrEqual($leadDeletedAt, (string) $oppRowReverse['modified_at']);
        $this->assertGreaterThanOrEqual($leadDeletedAt, (string) $diamondTaskRowReverse['modified_at']);
        $this->assertGreaterThanOrEqual($leadDeletedAt, (string) $directTaskRowReverse['modified_at']);

        // Restore from `Lead` MUST cascade back through `createdAccount` and restore the entire diamond cleanly.
        $leadService->restoreDeleted($leadId);

        $this->assertSame(0, (int) $this->fetchDeletedStateRow('lead', $leadId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('account', $accountId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('opportunity', $oppId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('task', $diamondTaskId)['deleted']);
        $this->assertSame(0, (int) $this->fetchDeletedStateRow('task', $directTaskId)['deleted']);
        $this->assertNotNull($em->getRDBRepositoryByClass(Account::class)->getById($accountId));
        $this->assertNotNull($em->getRDBRepositoryByClass(Opportunity::class)->getById($oppId));
        $this->assertNotNull($em->getRDBRepositoryByClass(Task::class)->getById($diamondTaskId));
        $this->assertNotNull($em->getRDBRepositoryByClass(Task::class)->getById($directTaskId));
        $this->assertNotNull($em->getRDBRepositoryByClass(Lead::class)->getById($leadId));
        } finally {
            if ($cascadeSaved) {
                $this->disableCascadeRemoval($cascadeMap);
            }
        }
    }

    /**
     * @param array<string, string[]> $entityLinksMap
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function enableCascadeRemoval(array $entityLinksMap): void
    {
        $metadata = $this->getMetadata();

        foreach ($entityLinksMap as $entityType => $linkList) {
            $linksData = [];

            foreach ($linkList as $link) {
                $linksData[$link] = [
                    'cascadeRemoval' => true,
                ];
            }

            $metadata->set('entityDefs', $entityType, [
                'links' => $linksData,
            ]);
        }

        $metadata->save();

        $this->getDataManager()->clearCache();
        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication();
    }

    /**
     * @param array<string, string[]> $entityLinksMap
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function disableCascadeRemoval(array $entityLinksMap): void
    {
        $this->authenticate();
        $cleanupMeta = $this->getMetadata();
        $cleanupMeta->clearChanges();

        foreach ($entityLinksMap as $entityType => $linkList) {
            $unsets = [];

            foreach ($linkList as $link) {
                $unsets[] = 'links.' . $link . '.cascadeRemoval';
            }

            if ($unsets !== []) {
                $cleanupMeta->delete('entityDefs', $entityType, $unsets);
            }
        }

        $cleanupMeta->save();
        $this->getDataManager()->clearCache();
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchDeletedStateRow(string $table, string $id): array
    {
        $this->assertSafeIdentifier($table);
        $this->assertSafeId($id);

        $row = $this->getEntityManager()
            ->getSqlExecutor()
            ->execute("SELECT id, deleted, modified_at FROM `$table` WHERE id = '$id'")
            ->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($row, "Expected row '$id' to exist in table '$table'.");

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchUserDeleteIdRow(string $userId): array
    {
        $this->assertSafeId($userId);

        $row = $this->getEntityManager()
            ->getSqlExecutor()
            ->execute("SELECT id, deleted, delete_id FROM `user` WHERE id = '$userId'")
            ->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($row, "Expected user row '$userId' to exist in MariaDB.");

        return $row;
    }

    private function backdateModifiedAt(string $table, string $id, string $intervalExpr): void
    {
        $this->assertSafeIdentifier($table);
        $this->assertSafeId($id);
        $this->assertMatchesRegularExpression('/^[0-9]+ (SECOND|MINUTE|HOUR|DAY)$/', $intervalExpr);

        $this->getEntityManager()
            ->getSqlExecutor()
            ->execute(
                "UPDATE `$table` SET modified_at = DATE_SUB(modified_at, INTERVAL $intervalExpr) WHERE id = '$id'"
            );
    }

    private function queryCount(string $sql): int
    {
        return (int) $this->getEntityManager()
            ->getSqlExecutor()
            ->execute($sql)
            ->fetchColumn();
    }

    private function assertSafeIdentifier(string $identifier): void
    {
        $this->assertMatchesRegularExpression('/^[a-z_]+$/', $identifier);
    }

    private function assertSafeId(string $id): void
    {
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+$/', $id);
    }
}
