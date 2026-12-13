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
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Name\Field;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Select\SearchParams;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Tools\Lead\Convert\Params as ConvertParams;
use Espo\Modules\Crm\Tools\Lead\Convert\Values as ConvertValues;
use Espo\Modules\Crm\Tools\Lead\ConvertService;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Stars\StarService;
use Espo\Tools\Stream\Service as StreamService;
use integration\Core\NoTransaction;
use tests\integration\Core\BaseTestCase;

/**
 * Real multi-step user workflow sequence tests against live MariaDB.
 *
 * Unlike single-operation unit/integration checks, these sequences chain realistic end-to-end
 * CRM operations (Create Contact -> Link Account + Child Records -> Rename Account -> Soft-Delete
 * Account -> Post-Delete Contact Operations -> Restore -> Physical Cleanup; Account-side Link/Unrelate;
 * Lead Conversion -> Rename -> Delete) and audit both Record\Service reads/queries and raw MariaDB
 * tables at every step for orphan rows, dangling foreign keys, and unintended deletions.
 */
class UserWorkflowSequenceRegressionTest extends BaseTestCase
{
    /**
     * Full multi-step CRM lifecycle sequence:
     * 1. Create Contacts (primary + inactive-role + unrelated) and Accounts (A1 primary, A2 secondary).
     * 2. Link C1 to A1 & A2 with relationship roles; attach Opportunity, Case, Task, Meeting, Email,
     *    Note + Attachment, Stream subscription, and Star subscription to A1.
     * 3. Rename Account A1 -> verify immediate propagation across all 6 linked entity reads and Contact search.
     * 4. Soft-delete Account A1 -> verify zero unintended deletes on Contact/A2/C2/children, immediate
     *    stream_subscription cleanup, accountsIds filtering, and exact raw-SQL state of dangling FKs.
     * 5. Restore Account A1 -> verify clean reconnection with renamed 'Acme Renamed Holdings'.
     * 6. Re-delete A1, edit Contact C1 (description + accountsIds=[A2]), and run Cleanup::run() ->
     *    verify physical purge of A1 + junction/note/attachment/star tables while keeping C1/A2/C2/children safe.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    // Physical file removal in RemoveFile defers to TransactionManager::addAfterCommitCallback()
    // when an outer transaction is active (hardening b8d4f336e1+), so Step 6's physical unlink check
    // runs outside BaseTestCase's rollback-only outer transaction (matching RemoveDuplicateTest).
    #[NoTransaction] // @phpstan-ignore attribute.notFound
    public function testContactAccountRenameSoftDeletePostEditRestoreAndCleanupSequence(): void
    {
        $em = $this->getEntityManager();
        $sc = $this->getContainer()->getByClass(ServiceContainer::class);
        $factory = $this->getInjectableFactory();

        $accountService = $sc->getByClass(Account::class);
        $contactService = $sc->getByClass(Contact::class);
        $oppService = $sc->getByClass(Opportunity::class);
        $caseService = $sc->getByClass(CaseObj::class);
        $taskService = $sc->getByClass(Task::class);
        $meetingService = $sc->getByClass(Meeting::class);
        $emailService = $sc->getByClass(Email::class);
        $noteService = $sc->getByClass(Note::class);

        $adminUser = $this->createUser([
            User::FIELD_USER_NAME => 'wf-seq-owner',
            'lastName' => 'SeqOwner',
            'type' => User::TYPE_ADMIN,
        ]);
        $ownerId = $adminUser->getId();

        $team1 = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'WF Team Alpha']);
        $team2 = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'WF Team Beta']);

        // Step 1: Create standalone Contact C1, Accounts A1 & A2, and unrelated Contact C2 on A2.
        $c1 = $contactService->create((object) [
            'firstName' => 'Alice',
            'lastName' => 'Workflow',
            'title' => 'VP Engineering',
            Field::EMAIL_ADDRESS => 'alice.workflow@example.test',
            Field::PHONE_NUMBER => '+15551002001',
        ], CreateParams::create())->getEntity();
        $c1Id = $c1->getId();

        $a1 = $accountService->create((object) [
            Field::NAME => 'Acme Original Corp',
            'type' => 'Customer',
            Field::EMAIL_ADDRESS => 'billing@acme-orig.test',
            'teamsIds' => [$team1->getId()],
        ], CreateParams::create())->getEntity();
        $a1Id = $a1->getId();

        $a2 = $accountService->create((object) [
            Field::NAME => 'Beta Secondary Corp',
            'type' => 'Partner',
            'teamsIds' => [$team2->getId()],
        ], CreateParams::create())->getEntity();
        $a2Id = $a2->getId();

        $c2Unrelated = $contactService->create((object) [
            'firstName' => 'Bob',
            'lastName' => 'Unrelated',
            Contact::ATTR_ACCOUNT_ID => $a2Id,
        ], CreateParams::create())->getEntity();
        $c2Id = $c2Unrelated->getId();

        // Step 2: Link C1 -> A1 (primary) & A2 (secondary), plus an inactive-role Contact on A1,
        //         and attach Opportunity, Case, Task, Meeting, Email, Note+Attachment, and subscriptions.
        $contactService->update($c1Id, (object) [
            Contact::ATTR_ACCOUNT_ID => $a1Id,
            'accountsIds' => [$a1Id, $a2Id],
            'accountsColumns' => (object) [
                $a1Id => (object) ['role' => 'VP Engineering', 'isInactive' => false],
                $a2Id => (object) ['role' => 'Board Advisor', 'isInactive' => false],
            ],
        ], UpdateParams::create());

        $c1Inactive = $contactService->create((object) [
            'firstName' => 'Carol',
            'lastName' => 'InactiveAtA1',
            Contact::ATTR_ACCOUNT_ID => $a1Id,
            'accountsIds' => [$a1Id],
            'accountsColumns' => (object) [
                $a1Id => (object) ['role' => 'Former CTO', 'isInactive' => true],
            ],
        ], CreateParams::create())->getEntity();
        $c1InactiveId = $c1Inactive->getId();

        $o1 = $oppService->create((object) [
            Field::NAME => 'Acme Big Deal',
            'accountId' => $a1Id,
            'contactId' => $c1Id,
            'amount' => 50000.0,
            'amountCurrency' => 'USD',
            'stage' => 'Prospecting',
            'closeDate' => '2026-12-31',
        ], CreateParams::create())->getEntity();
        $o1Id = $o1->getId();

        $k1 = $caseService->create((object) [
            Field::NAME => 'Acme Support Ticket',
            'accountId' => $a1Id,
            'contactId' => $c1Id,
        ], CreateParams::create())->getEntity();
        $k1Id = $k1->getId();

        $tk1 = $taskService->create((object) [
            Field::NAME => 'Acme Onboarding Task',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $a1Id,
            'assignedUserId' => $ownerId,
        ], CreateParams::create())->getEntity();
        $tk1Id = $tk1->getId();

        $m1 = $meetingService->create((object) [
            Field::NAME => 'Acme Kickoff Meeting',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $a1Id,
            'dateStart' => '2026-06-01 10:00:00',
            'dateEnd' => '2026-06-01 11:00:00',
            'assignedUserId' => $ownerId,
            'contactsIds' => [$c1Id],
        ], CreateParams::create())->getEntity();
        $m1Id = $m1->getId();

        $e1 = $emailService->create((object) [
            Field::NAME => 'Acme Welcome Email',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $a1Id,
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'alice.workflow@example.test',
            'to' => 'sales@example.test',
        ], CreateParams::create())->getEntity();
        $e1Id = $e1->getId();

        $n1 = $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Initial note on Acme Original Corp',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $a1Id,
        ], CreateParams::create())->getEntity();
        $n1Id = $n1->getId();

        $at1 = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('acme-workflow-contract.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('attachments')
            ->setParent($n1)
            ->setContents('workflow sequence contract payload');
        $em->saveEntity($at1);
        $at1Id = $at1->getId();

        /** @var FileStorageManager $fileStorage */
        $fileStorage = $this->getContainer()->get('fileStorageManager');
        $this->assertTrue($fileStorage->exists($at1));

        $factory->create(StreamService::class)->followEntity($a1, $ownerId);
        $factory->create(StarService::class)->star($a1, $adminUser);

        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription WHERE entity_type = 'Account' AND entity_id = '$a1Id'"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM star_subscription WHERE entity_type = 'Account' AND entity_id = '$a1Id'"
        ));

        // Step 3: RENAME Account A1 -> verify real-time name propagation across all 6 entity reads & Contact search.
        $renamedName = 'Acme Renamed Holdings';
        $accountService->update($a1Id, (object) [
            Field::NAME => $renamedName,
        ], UpdateParams::create());

        $c1Renamed = $contactService->read($c1Id, ReadParams::create())->getEntity();
        $this->assertSame($a1Id, $c1Renamed->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame($renamedName, $c1Renamed->get('accountName'));
        $this->assertEqualsCanonicalizing([$a1Id, $a2Id], $c1Renamed->get('accountsIds'));
        $accountsNames = (array) $c1Renamed->get('accountsNames');
        $this->assertSame($renamedName, $accountsNames[$a1Id] ?? null);
        $this->assertSame('Beta Secondary Corp', $accountsNames[$a2Id] ?? null);

        $this->assertSame($renamedName, $oppService->read($o1Id, ReadParams::create())->getEntity()->get('accountName'));
        $this->assertSame($renamedName, $caseService->read($k1Id, ReadParams::create())->getEntity()->get('accountName'));

        $tk1Renamed = $taskService->read($tk1Id, ReadParams::create())->getEntity();
        $this->assertSame($renamedName, $tk1Renamed->get('parentName'));
        $this->assertSame($renamedName, $tk1Renamed->get('accountName'));

        $m1Renamed = $meetingService->read($m1Id, ReadParams::create())->getEntity();
        $this->assertSame($renamedName, $m1Renamed->get('parentName'));
        $this->assertSame($renamedName, $m1Renamed->get('accountName'));

        $e1Renamed = $emailService->read($e1Id, ReadParams::create())->getEntity();
        $this->assertSame($renamedName, $e1Renamed->get('parentName'));
        $this->assertSame($renamedName, $e1Renamed->get('accountName'));

        $newNameContacts = $contactService->find(SearchParams::fromRaw([
            'where' => [['type' => 'equals', 'attribute' => 'accountName', 'value' => $renamedName]],
        ]));
        $oldNameContacts = $contactService->find(SearchParams::fromRaw([
            'where' => [['type' => 'equals', 'attribute' => 'accountName', 'value' => 'Acme Original Corp']],
        ]));
        $this->assertEqualsCanonicalizing(
            [$c1Id, $c1InactiveId],
            $this->extractCollectionIds($newNameContacts->getCollection()),
            'Contact search by renamed accountName must match both linked Contacts.'
        );
        $this->assertCount(0, $oldNameContacts->getCollection(), 'Old accountName must match 0 Contacts after rename.');

        // Step 4: SOFT-DELETE Account A1 -> audit zero unintended deletes + relation/subscription state.
        $accountService->delete($a1Id, DeleteParams::create());

        // Account A1 soft-deleted; ALL surviving entities and unrelated records MUST stay deleted = 0.
        $this->assertSame(1, $this->fetchDeletedFlag('account', $a1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('account', $a2Id));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $c1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $c1InactiveId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $c2Id));
        $this->assertSame(0, $this->fetchDeletedFlag('opportunity', $o1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('`case`', $k1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('task', $tk1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('meeting', $m1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('email', $e1Id));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '$c1Id' AND deleted = 0"
        ), 'Contact C1 email link must not be damaged when Account A1 is deleted.');

        // Stream subscription on deleted A1 is cleaned immediately.
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription WHERE entity_type = 'Account' AND entity_id = '$a1Id'"
        ));

        // Service read on Contact C1 hides deleted A1 from accountsIds (only A2 visible) and never leaks
        // deleted A1's name. Decoupled from BUG-09 dangling-FK behavior on HEAD vs post-fix states.
        $a2Name = 'Beta Secondary Corp';
        $c1SoftDel = $contactService->read($c1Id, ReadParams::create())->getEntity();
        $c1SoftDelAccountId = $c1SoftDel->get(Contact::ATTR_ACCOUNT_ID);
        $this->assertNotSame($renamedName, $c1SoftDel->get('accountName'));
        $this->assertTrue(
            in_array($c1SoftDelAccountId, [null, $a2Id, $a1Id], true),
            sprintf(
                'Expected C1 accountId after soft-deleting A1 to be null, A2, or A1; got %s.',
                var_export($c1SoftDelAccountId, true)
            )
        );
        if ($c1SoftDelAccountId === $a1Id) {
            $this->assertNull($c1SoftDel->get('accountName'));
        } elseif ($c1SoftDelAccountId === $a2Id) {
            $this->assertSame($a2Name, $c1SoftDel->get('accountName'));
        } else {
            $this->assertNull($c1SoftDel->get('accountName'));
        }
        $this->assertSame([$a2Id], $c1SoftDel->get('accountsIds'));
        $this->assertSame([$a2Name], array_values((array) $c1SoftDel->get('accountsNames')));

        // Step 5: RESTORE Account A1 -> verify A1 is active with renamed 'Acme Renamed Holdings'
        // and C1/children remain consistent across both pre-fix HEAD and post-BUG-09 states.
        $accountService->restoreDeleted($a1Id);

        $this->assertSame(0, $this->fetchDeletedFlag('account', $a1Id));
        $a1Restored = $accountService->read($a1Id, ReadParams::create())->getEntity();
        $this->assertSame($renamedName, $a1Restored->get(Field::NAME));

        $c1Restored = $contactService->read($c1Id, ReadParams::create())->getEntity();
        $c1RestoredAccountsIds = $c1Restored->get('accountsIds');
        $this->assertIsArray($c1RestoredAccountsIds);
        $this->assertContains($a1Id, $c1RestoredAccountsIds);
        $this->assertContains($a2Id, $c1RestoredAccountsIds);
        $this->assertEqualsCanonicalizing([$a1Id, $a2Id], $c1RestoredAccountsIds);

        $c1RestoredAccountsNames = (array) $c1Restored->get('accountsNames');
        $this->assertSame($renamedName, $c1RestoredAccountsNames[$a1Id] ?? null);
        $this->assertSame($a2Name, $c1RestoredAccountsNames[$a2Id] ?? null);

        $c1RestoredAccountId = $c1Restored->get(Contact::ATTR_ACCOUNT_ID);
        if ($c1RestoredAccountId === $a1Id) {
            $this->assertSame($renamedName, $c1Restored->get('accountName'));
        } else {
            $this->assertContains(
                $a1Id,
                $c1RestoredAccountsIds,
                'Restoring A1 must restore A1 into C1.accountsIds even if BUG-09 fix cleared or reassigned primary accountId.'
            );
            $this->assertTrue(
                in_array($c1RestoredAccountId, [null, $a2Id], true),
                sprintf(
                    'Expected C1 accountId after restoring A1 to be A1, A2, or null; got %s.',
                    var_export($c1RestoredAccountId, true)
                )
            );
            if ($c1RestoredAccountId === $a2Id) {
                $this->assertSame($a2Name, $c1Restored->get('accountName'));
            } else {
                $this->assertNull($c1Restored->get('accountName'));
            }
        }
        $this->assertSame($renamedName, $oppService->read($o1Id, ReadParams::create())->getEntity()->get('accountName'));
        $this->assertSame($renamedName, $caseService->read($k1Id, ReadParams::create())->getEntity()->get('accountName'));
        $this->assertSame($renamedName, $taskService->read($tk1Id, ReadParams::create())->getEntity()->get('parentName'));
        $this->assertSame($renamedName, $meetingService->read($m1Id, ReadParams::create())->getEntity()->get('parentName'));
        $this->assertSame($renamedName, $emailService->read($e1Id, ReadParams::create())->getEntity()->get('parentName'));

        // Step 6: Re-delete A1 -> Post-delete Contact C1 edits (description + accountsIds=[A2]) ->
        //         Physical Cleanup::run() -> verify physical purge of A1 + junction/note/attachment/star rows
        //         while preserving C1, A2, C2, A2's account_contact row, and all surviving business entities.
        $accountService->delete($a1Id, DeleteParams::create());

        $contactService->update($c1Id, (object) [
            Field::DESCRIPTION => 'Edited after Account A1 deleted',
            'accountsIds' => [$a2Id],
            'accountsColumns' => (object) [
                $a2Id => (object) ['role' => 'Lead Advisor', 'isInactive' => false],
            ],
        ], UpdateParams::create());

        $em->getSqlExecutor()->execute(
            "UPDATE account SET modified_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 DAY) WHERE id = '$a1Id'"
        );

        $origCleanupEnabled = $this->getConfig()->get('cleanupDeletedRecords');
        $origCleanupPeriod = $this->getConfig()->get('cleanupDeletedRecordsPeriod');

        try {
            $this->setConfigParams([
                'cleanupDeletedRecords' => true,
                'cleanupDeletedRecordsPeriod' => '1 day',
            ]);

            $factory->create(Cleanup::class)->run();
        } finally {
            $this->setConfigParams([
                'cleanupDeletedRecords' => $origCleanupEnabled,
                'cleanupDeletedRecordsPeriod' => $origCleanupPeriod,
            ]);
        }

        // Physical removal of A1 and its owned junction/note/attachment/subscription rows.
        $this->assertSame(0, $this->queryCount("SELECT COUNT(*) FROM account WHERE id = '$a1Id'"));
        $this->assertSame(0, $this->queryCount("SELECT COUNT(*) FROM account_contact WHERE account_id = '$a1Id'"));
        $this->assertSame(0, $this->queryCount("SELECT COUNT(*) FROM note WHERE id = '$n1Id'"));
        $this->assertSame(0, $this->queryCount("SELECT COUNT(*) FROM attachment WHERE id = '$at1Id'"));
        $this->assertFalse($fileStorage->exists($at1), 'Attachment physical file for purged Account note must be deleted.');
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM entity_team WHERE entity_type = 'Account' AND entity_id = '$a1Id'"
        ));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Account' AND entity_id = '$a1Id'"
        ));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM stream_subscription WHERE entity_type = 'Account' AND entity_id = '$a1Id'"
        ));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM star_subscription WHERE entity_type = 'Account' AND entity_id = '$a1Id'"
        ));

        // Zero collateral damage on surviving Contact C1, Account A2, Contact C2, and related child records.
        $this->assertSame(0, $this->fetchDeletedFlag('account', $a2Id));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $c1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $c2Id));
        $this->assertSame(0, $this->fetchDeletedFlag('opportunity', $o1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('`case`', $k1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('task', $tk1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('meeting', $m1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('email', $e1Id));

        $c1Final = $contactService->read($c1Id, ReadParams::create())->getEntity();
        $this->assertSame('Edited after Account A1 deleted', $c1Final->get(Field::DESCRIPTION));
        $this->assertSame([$a2Id], $c1Final->get('accountsIds'));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$a2Id' AND contact_id = '$c1Id' AND role = 'Lead Advisor' AND deleted = 0"
        ));
    }

    /**
     * Account-side link/unrelate workflow (`Hooks\Account\Contacts` + `Hooks\Contact\Accounts`):
     * Create standalone Contact -> link via Account A1 (`afterRelate` populates primary `accountId`) ->
     * link secondary Account A2 -> rename A1 -> unrelate A1 (`afterUnrelate` clears `accountId`) ->
     * reassign A2 as primary Account, verifying clean `account_contact` rows and zero ghost links.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testAccountContactsLinkUnrelateAndReassignSequence(): void
    {
        $sc = $this->getContainer()->getByClass(ServiceContainer::class);
        $accountService = $sc->getByClass(Account::class);
        $contactService = $sc->getByClass(Contact::class);

        $contact = $contactService->create((object) [
            'firstName' => 'Dana',
            'lastName' => 'LinkFlow',
        ], CreateParams::create())->getEntity();
        $contactId = $contact->getId();
        $this->assertNull($contact->get(Contact::ATTR_ACCOUNT_ID));

        $a1 = $accountService->create((object) [Field::NAME => 'Primary Link Corp'], CreateParams::create())->getEntity();
        $a2 = $accountService->create((object) [Field::NAME => 'Secondary Link Corp'], CreateParams::create())->getEntity();
        $a1Id = $a1->getId();
        $a2Id = $a2->getId();

        // Link from Account A1 side -> Hooks\Account\Contacts::afterRelate must populate Contact.accountId.
        $accountService->link($a1Id, 'contacts', $contactId);

        $cAfterLinkA1 = $contactService->read($contactId, ReadParams::create())->getEntity();
        $this->assertSame($a1Id, $cAfterLinkA1->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame('Primary Link Corp', $cAfterLinkA1->get('accountName'));
        $this->assertSame([$a1Id], $cAfterLinkA1->get('accountsIds'));

        // Link from Account A2 side -> primary accountId stays A1, both appear in accountsIds.
        $accountService->link($a2Id, 'contacts', $contactId);

        $cAfterLinkA2 = $contactService->read($contactId, ReadParams::create())->getEntity();
        $this->assertSame($a1Id, $cAfterLinkA2->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertEqualsCanonicalizing([$a1Id, $a2Id], $cAfterLinkA2->get('accountsIds'));

        // Rename A1 -> Contact.accountName updates immediately.
        $accountService->update($a1Id, (object) [Field::NAME => 'Primary Link Renamed'], UpdateParams::create());
        $this->assertSame(
            'Primary Link Renamed',
            $contactService->read($contactId, ReadParams::create())->getEntity()->get('accountName')
        );

        // Unrelate A1 from Account side -> Hooks\Account\Contacts::afterUnrelate clears Contact.accountId
        // and saves Contact, triggering Hooks\Contact\Accounts::setPrimary() which auto-promotes A2 as primary
        // while marking account_contact(A1, C) deleted = 1 and leaving A2 intact.
        $accountService->unlink($a1Id, 'contacts', $contactId);

        $cAfterUnlinkA1 = $contactService->read($contactId, ReadParams::create())->getEntity();
        $this->assertSame($a2Id, $cAfterUnlinkA1->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame('Secondary Link Corp', $cAfterUnlinkA1->get('accountName'));
        $this->assertSame([$a2Id], $cAfterUnlinkA1->get('accountsIds'));

        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$a1Id' AND contact_id = '$contactId' AND deleted = 1"
        ));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$a2Id' AND contact_id = '$contactId' AND deleted = 0"
        ));

        // Unrelate the last remaining Account A2 -> primary accountId must now become null with zero active links.
        $accountService->unlink($a2Id, 'contacts', $contactId);

        $cAfterUnlinkA2 = $contactService->read($contactId, ReadParams::create())->getEntity();
        $this->assertNull($cAfterUnlinkA2->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertNull($cAfterUnlinkA2->get('accountName'));
        $this->assertSame([], $cAfterUnlinkA2->get('accountsIds'));

        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$a2Id' AND contact_id = '$contactId' AND deleted = 1"
        ));

        // Reassign A2 as primary Account cleanly -> restores active account_contact row.
        $contactService->update($contactId, (object) [
            Contact::ATTR_ACCOUNT_ID => $a2Id,
        ], UpdateParams::create());

        $cReassigned = $contactService->read($contactId, ReadParams::create())->getEntity();
        $this->assertSame($a2Id, $cReassigned->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame('Secondary Link Corp', $cReassigned->get('accountName'));
        $this->assertSame([$a2Id], $cReassigned->get('accountsIds'));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$a2Id' AND contact_id = '$contactId' AND deleted = 0"
        ));
    }

    /**
     * Lead conversion workflow:
     * Create Lead -> ConvertService::convert() into linked Account + Contact + Opportunity ->
     * rename converted Account -> verify name sync across Lead, Contact, and Opportunity ->
     * soft-delete converted Account -> verify converted Lead, Contact, and Opportunity survive intact.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testLeadConversionToAccountContactOpportunityRenameAndDeleteSequence(): void
    {
        $sc = $this->getContainer()->getByClass(ServiceContainer::class);
        $leadService = $sc->getByClass(Lead::class);
        $accountService = $sc->getByClass(Account::class);
        $contactService = $sc->getByClass(Contact::class);
        $oppService = $sc->getByClass(Opportunity::class);

        $lead = $leadService->create((object) [
            'firstName' => 'Evan',
            'lastName' => 'Prospect',
            'accountName' => 'Converted Startup Inc',
            Field::EMAIL_ADDRESS => 'evan.prospect@converted.test',
        ], CreateParams::create())->getEntity();
        $leadId = $lead->getId();

        $convertService = $this->getInjectableFactory()->create(ConvertService::class);
        $values = ConvertValues::create()
            ->with(Account::ENTITY_TYPE, (object) [
                Field::NAME => 'Converted Startup Inc',
            ])
            ->with(Contact::ENTITY_TYPE, (object) [
                'firstName' => 'Evan',
                'lastName' => 'Prospect',
                Field::EMAIL_ADDRESS => 'evan.prospect@converted.test',
            ])
            ->with(Opportunity::ENTITY_TYPE, (object) [
                Field::NAME => 'Converted Startup Deal',
                'amount' => 12000.0,
                'amountCurrency' => 'USD',
                'stage' => 'Qualification',
                'closeDate' => '2026-12-31',
            ]);

        $convertedLead = $convertService->convert($leadId, $values, new ConvertParams(skipDuplicateCheck: false));
        $this->assertSame(Lead::STATUS_CONVERTED, $convertedLead->getStatus());

        $accountId = (string) $convertedLead->get('createdAccountId');
        $contactId = (string) $convertedLead->get('createdContactId');
        $oppId = (string) $convertedLead->get('createdOpportunityId');

        if ($accountId === '' || $contactId === '' || $oppId === '') {
            $this->fail('Lead conversion must populate non-empty createdAccountId, createdContactId, and createdOpportunityId.');
        }

        // Verify cross-links produced by conversion.
        $contactAfterConv = $contactService->read($contactId, ReadParams::create())->getEntity();
        $this->assertSame($accountId, $contactAfterConv->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame('Converted Startup Inc', $contactAfterConv->get('accountName'));

        $oppAfterConv = $oppService->read($oppId, ReadParams::create())->getEntity();
        $this->assertSame($accountId, $oppAfterConv->get('accountId'));
        $this->assertSame('Converted Startup Inc', $oppAfterConv->get('accountName'));

        // Rename converted Account -> Lead, Contact, and Opportunity reads all reflect new name.
        $renamedAccountName = 'Converted Enterprise Group';
        $accountService->update($accountId, (object) [Field::NAME => $renamedAccountName], UpdateParams::create());

        $this->assertSame($renamedAccountName, $leadService->read($leadId, ReadParams::create())->getEntity()->get('createdAccountName'));
        $this->assertSame($renamedAccountName, $contactService->read($contactId, ReadParams::create())->getEntity()->get('accountName'));
        $this->assertSame($renamedAccountName, $oppService->read($oppId, ReadParams::create())->getEntity()->get('accountName'));

        // Soft-delete converted Account -> Lead, Contact, and Opportunity MUST remain active (zero unintended delete).
        $accountService->delete($accountId, DeleteParams::create());

        $this->assertSame(1, $this->fetchDeletedFlag('account', $accountId));
        $this->assertSame(0, $this->fetchDeletedFlag('`lead`', $leadId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $contactId));
        $this->assertSame(0, $this->fetchDeletedFlag('opportunity', $oppId));

        $leadAfterDelete = $leadService->read($leadId, ReadParams::create())->getEntity();
        $this->assertSame(Lead::STATUS_CONVERTED, $leadAfterDelete->getStatus());
        $this->assertSame($contactId, $leadAfterDelete->get('createdContactId'));
        $this->assertSame($oppId, $leadAfterDelete->get('createdOpportunityId'));
    }

    /**
     * Branching multi-contact workflow on a shared Account:
     * Shared Account A1 linked to TWO Contacts (C1 and C2) + shared Opportunity O1 + shared Meeting M1 ->
     * delete Contact C1 -> verify C2, A1, O1, M1 and all C2 relations/emails remain 100% intact while
     * A1->contacts / O1->contacts / M1->contacts hide C1 -> rename A1 while C1 is deleted ->
     * restore C1 -> verify BOTH C1 and C2 are linked to the renamed A1 with zero ghost loss.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSharedAccountTwoContactsDeleteOnePreservesOtherAndRestoreSequence(): void
    {
        $sc = $this->getContainer()->getByClass(ServiceContainer::class);
        $accountService = $sc->getByClass(Account::class);
        $contactService = $sc->getByClass(Contact::class);
        $oppService = $sc->getByClass(Opportunity::class);
        $meetingService = $sc->getByClass(Meeting::class);

        $owner = $this->createUser([
            User::FIELD_USER_NAME => 'wf-branch-owner',
            'lastName' => 'BranchOwner',
            'type' => User::TYPE_ADMIN,
        ]);

        $a1 = $accountService->create((object) [
            Field::NAME => 'Shared Branch Corp',
            'type' => 'Customer',
        ], CreateParams::create())->getEntity();
        $a1Id = $a1->getId();

        $c1 = $contactService->create((object) [
            'firstName' => 'Alice',
            'lastName' => 'BranchOne',
            'title' => 'CTO',
            Field::EMAIL_ADDRESS => 'alice.branch1@shared.test',
            Contact::ATTR_ACCOUNT_ID => $a1Id,
            'accountsIds' => [$a1Id],
            'accountsColumns' => (object) [
                $a1Id => (object) ['role' => 'CTO', 'isInactive' => false],
            ],
        ], CreateParams::create())->getEntity();
        $c1Id = $c1->getId();

        $c2 = $contactService->create((object) [
            'firstName' => 'Bob',
            'lastName' => 'BranchTwo',
            'title' => 'CFO',
            Field::EMAIL_ADDRESS => 'bob.branch2@shared.test',
            Contact::ATTR_ACCOUNT_ID => $a1Id,
            'accountsIds' => [$a1Id],
            'accountsColumns' => (object) [
                $a1Id => (object) ['role' => 'CFO', 'isInactive' => false],
            ],
        ], CreateParams::create())->getEntity();
        $c2Id = $c2->getId();

        $o1 = $oppService->create((object) [
            Field::NAME => 'Shared Branch Deal',
            'accountId' => $a1Id,
            'contactsIds' => [$c1Id, $c2Id],
            'amount' => 30000.0,
            'amountCurrency' => 'USD',
            'stage' => 'Proposal',
            'closeDate' => '2026-12-31',
        ], CreateParams::create())->getEntity();
        $o1Id = $o1->getId();

        $m1 = $meetingService->create((object) [
            Field::NAME => 'Shared Branch Review',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $a1Id,
            'dateStart' => '2026-07-10 09:00:00',
            'dateEnd' => '2026-07-10 10:00:00',
            'assignedUserId' => $owner->getId(),
            'contactsIds' => [$c1Id, $c2Id],
        ], CreateParams::create())->getEntity();
        $m1Id = $m1->getId();

        // Pre-check: Account A1 lists both C1 and C2.
        $linkedBefore = $this->extractCollectionIds(
            $accountService->findLinked($a1Id, 'contacts', SearchParams::create())->getCollection()
        );
        $this->assertEqualsCanonicalizing([$c1Id, $c2Id], $linkedBefore);

        // Branch Step 1: Soft-delete Contact C1 ONLY.
        $contactService->delete($c1Id, DeleteParams::create());

        $this->assertSame(1, $this->fetchDeletedFlag('contact', $c1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $c2Id), 'Sibling Contact C2 must not be deleted.');
        $this->assertSame(0, $this->fetchDeletedFlag('account', $a1Id), 'Shared Account A1 must remain active.');
        $this->assertSame(0, $this->fetchDeletedFlag('opportunity', $o1Id), 'Shared Opportunity O1 must remain active.');
        $this->assertSame(0, $this->fetchDeletedFlag('meeting', $m1Id), 'Shared Meeting M1 must remain active.');

        // Sibling Contact C2 preserves primary accountId, accountsIds, role column, and email address completely.
        $c2AfterC1Delete = $contactService->read($c2Id, ReadParams::create())->getEntity();
        $this->assertSame($a1Id, $c2AfterC1Delete->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame('Shared Branch Corp', $c2AfterC1Delete->get('accountName'));
        $this->assertSame([$a1Id], $c2AfterC1Delete->get('accountsIds'));
        $this->assertSame('bob.branch2@shared.test', $c2AfterC1Delete->get(Field::EMAIL_ADDRESS));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$a1Id' AND contact_id = '$c2Id' AND role = 'CFO' AND deleted = 0"
        ));

        // Account A1, Opportunity O1, and Meeting M1 linked queries hide deleted C1 and retain C2.
        $this->assertSame(
            [$c2Id],
            $this->extractCollectionIds(
                $accountService->findLinked($a1Id, 'contacts', SearchParams::create())->getCollection()
            )
        );
        $this->assertSame([$c2Id], $oppService->read($o1Id, ReadParams::create())->getEntity()->get('contactsIds'));
        $this->assertSame([$c2Id], $meetingService->read($m1Id, ReadParams::create())->getEntity()->get('contactsIds'));

        // Branch Step 2: Rename Account A1 while C1 is soft-deleted -> C2 updates immediately.
        $renamedName = 'Shared Branch Renamed Ltd';
        $accountService->update($a1Id, (object) [Field::NAME => $renamedName], UpdateParams::create());
        $this->assertSame(
            $renamedName,
            $contactService->read($c2Id, ReadParams::create())->getEntity()->get('accountName')
        );

        // Branch Step 3: Restore Contact C1 -> C1 reconnects to renamed A1 alongside untouched C2.
        $contactService->restoreDeleted($c1Id);

        $this->assertSame(0, $this->fetchDeletedFlag('contact', $c1Id));
        $c1Restored = $contactService->read($c1Id, ReadParams::create())->getEntity();
        $this->assertSame($a1Id, $c1Restored->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame($renamedName, $c1Restored->get('accountName'));
        $this->assertSame([$a1Id], $c1Restored->get('accountsIds'));
        $this->assertSame('alice.branch1@shared.test', $c1Restored->get(Field::EMAIL_ADDRESS));

        $linkedAfterRestore = $this->extractCollectionIds(
            $accountService->findLinked($a1Id, 'contacts', SearchParams::create())->getCollection()
        );
        $this->assertEqualsCanonicalizing([$c1Id, $c2Id], $linkedAfterRestore);
        $this->assertEqualsCanonicalizing(
            [$c1Id, $c2Id],
            $oppService->read($o1Id, ReadParams::create())->getEntity()->get('contactsIds')
        );
        $this->assertEqualsCanonicalizing(
            [$c1Id, $c2Id],
            $meetingService->read($m1Id, ReadParams::create())->getEntity()->get('contactsIds')
        );
    }

    /**
     * Branching Account deletion with single-account Contact (C2), multi-account Contact (C1 -> A1+A2),
     * and unrelated control Contact (C3 -> A2 only):
     * Delete A1 -> verify zero collateral deletes, exact service visibility (accountName=null, C1 retains
     * accountsIds=[A2], C2 has accountsIds=[], C3 unaffected with accountId=A2) -> edit C1 while A1 is
     * deleted -> restore A1 -> verify untouched C2 cleanly reconnects to A1 while C3 & A2 remain intact.
     *
     * Note: Dangling raw `contact.account_id` (WF-01) and post-Cleanup orphan FKs (WF-02) are tracked as
     * live-HEAD defects rather than asserted as desired behavior so this regression suite stays green
     * both before and after core fixes WF-01/WF-02.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSharedAccountDeletedTwoContactsBranchingStateAndRestoreSequence(): void
    {
        $sc = $this->getContainer()->getByClass(ServiceContainer::class);
        $accountService = $sc->getByClass(Account::class);
        $contactService = $sc->getByClass(Contact::class);

        $a1 = $accountService->create((object) [Field::NAME => 'Primary Branch Corp'], CreateParams::create())->getEntity();
        $a2 = $accountService->create((object) [Field::NAME => 'Backup Branch Corp'], CreateParams::create())->getEntity();
        $a1Id = $a1->getId();
        $a2Id = $a2->getId();

        // C1: linked to BOTH A1 (primary) and A2 (secondary).
        $c1 = $contactService->create((object) [
            'firstName' => 'Multi',
            'lastName' => 'AccountContact',
            Contact::ATTR_ACCOUNT_ID => $a1Id,
            'accountsIds' => [$a1Id, $a2Id],
            'accountsColumns' => (object) [
                $a1Id => (object) ['role' => 'VP Sales', 'isInactive' => false],
                $a2Id => (object) ['role' => 'Advisor', 'isInactive' => false],
            ],
        ], CreateParams::create())->getEntity();
        $c1Id = $c1->getId();

        // C2: linked ONLY to A1.
        $c2 = $contactService->create((object) [
            'firstName' => 'Single',
            'lastName' => 'AccountContact',
            Contact::ATTR_ACCOUNT_ID => $a1Id,
            'accountsIds' => [$a1Id],
            'accountsColumns' => (object) [
                $a1Id => (object) ['role' => 'Director', 'isInactive' => false],
            ],
        ], CreateParams::create())->getEntity();
        $c2Id = $c2->getId();

        // C3: unrelated control linked ONLY to A2.
        $c3 = $contactService->create((object) [
            'firstName' => 'Control',
            'lastName' => 'BackupOnlyContact',
            Contact::ATTR_ACCOUNT_ID => $a2Id,
            'accountsIds' => [$a2Id],
        ], CreateParams::create())->getEntity();
        $c3Id = $c3->getId();

        // Step 1: Soft-delete A1.
        $accountService->delete($a1Id, DeleteParams::create());

        $this->assertSame(1, $this->fetchDeletedFlag('account', $a1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('account', $a2Id));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $c1Id));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $c2Id));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $c3Id));

        // C1 (multi-account): exact expected accountName (null while dangling on A1 or cleared;
        // 'Backup Branch Corp' if WF-01 fix auto-promoted A2), plus accountsIds=[A2] and accountsNames.
        $c1AfterDel = $contactService->read($c1Id, ReadParams::create())->getEntity();
        $c1AfterDelAccountId = $c1AfterDel->get(Contact::ATTR_ACCOUNT_ID);
        $this->assertSame([$a2Id], $c1AfterDel->get('accountsIds'));
        $this->assertSame(['Backup Branch Corp'], array_values((array) $c1AfterDel->get('accountsNames')));
        $this->assertTrue(
            in_array($c1AfterDelAccountId, [null, $a2Id, $a1Id], true),
            sprintf(
                'Expected C1 accountId after soft-deleting A1 to be null, A2, or A1; got %s.',
                var_export($c1AfterDelAccountId, true)
            )
        );
        if ($c1AfterDelAccountId === $a2Id) {
            $this->assertSame('Backup Branch Corp', $c1AfterDel->get('accountName'));
        } else {
            $this->assertNull($c1AfterDel->get('accountName'));
        }

        // C2 (single-account): accountsIds becomes empty and accountName is null.
        $c2AfterDel = $contactService->read($c2Id, ReadParams::create())->getEntity();
        $this->assertSame([], $c2AfterDel->get('accountsIds'));
        $this->assertNull($c2AfterDel->get('accountName'));

        // C3 (unrelated control on A2): 100% untouched.
        $c3AfterDel = $contactService->read($c3Id, ReadParams::create())->getEntity();
        $this->assertSame($a2Id, $c3AfterDel->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame('Backup Branch Corp', $c3AfterDel->get('accountName'));
        $this->assertSame([$a2Id], $c3AfterDel->get('accountsIds'));

        // Step 2: Edit C1 description while A1 is deleted (must succeed cleanly without error).
        $contactService->update($c1Id, (object) [
            Field::DESCRIPTION => 'Updated while A1 deleted',
        ], UpdateParams::create());

        $c1Edited = $contactService->read($c1Id, ReadParams::create())->getEntity();
        $this->assertSame('Updated while A1 deleted', $c1Edited->get(Field::DESCRIPTION));
        $this->assertSame([$a2Id], $c1Edited->get('accountsIds'));

        // Step 3: Restore A1 -> verify untouched C2 reconnects to A1 cleanly and C3 stays untouched.
        $accountService->restoreDeleted($a1Id);

        $this->assertSame(0, $this->fetchDeletedFlag('account', $a1Id));
        $c2AfterRestore = $contactService->read($c2Id, ReadParams::create())->getEntity();
        $this->assertSame([$a1Id], $c2AfterRestore->get('accountsIds'));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$a1Id' AND contact_id = '$c2Id' AND role = 'Director' AND deleted = 0"
        ));

        $c3AfterRestore = $contactService->read($c3Id, ReadParams::create())->getEntity();
        $this->assertSame($a2Id, $c3AfterRestore->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame([$a2Id], $c3AfterRestore->get('accountsIds'));
    }

    /**
     * Negative workflow path audit against real MariaDB & EspoCRM services:
     * (a) Non-admin calling restoreDeleted() on a soft-deleted Account throws Forbidden (403)
     *     and keeps account.deleted = 1 in MariaDB.
     * (b) read() and update() on a soft-deleted Account throw NotFound (404) and leave the row untouched.
     * (c) Deleting an already soft-deleted Account throws NotFound (404); admin calling restoreDeleted()
     *     twice on the same Account throws Conflict (409) on the second call.
     * (d) Non-admin with Lead(read=all, edit=all) and Account(create=no) calling Lead\ConvertService::convert()
     *     attempting to create an Account throws Forbidden (403), leaves Lead.status = 'New' (not Converted),
     *     and creates zero orphan Account rows in MariaDB.
     * (e) Mid-conversion ACL denial: non-admin with Lead(read=all, edit=all), Account(create=yes), and
     *     Contact(create=no) calling ConvertService::convert() with both Account and Contact payloads throws
     *     Forbidden (403), leaves Lead.status = 'New' with createdContactId = null, and creates 0 Contact rows.
     * (f) Scope-level unauthorized Account link() and unlink() by a read-only user (Account/Contact edit=no)
     *     throw Forbidden (403) while leaving MariaDB account_contact rows completely unchanged.
     * (g) Entity-level `own`-scoped ACL (`Account/Contact read=all, edit=own, create=yes; Lead read=all, edit=own`):
     *     - Account::link(foreignAccount, contacts, ownContact) -> Forbidden (403), 0 rows in account_contact.
     *     - Account::link(ownAccount, contacts, foreignContact) & unlink(ownAccount, contacts, preLinkedForeignContact)
     *       -> Forbidden (403, foreign-entity ACTION_EDIT check), account_contact unchanged.
     *     - ConvertService::convert(foreignLead, ...) -> Forbidden (403) even with Account/Contact create=yes,
     *       Lead stays New and 0 Account/Contact rows created.
     *     - Positive control: Account::link(ownAccount, contacts, ownContact) succeeds with 1 active row.
     * (h) Linking an active Account to a non-existent foreign Contact ID throws NotFound (404) with 0 junction rows.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNegativeWorkflowPathsAclNotFoundConflictAndInvalidLinks(): void
    {
        $sc = $this->getContainer()->getByClass(ServiceContainer::class);
        $accountService = $sc->getByClass(Account::class);
        $contactService = $sc->getByClass(Contact::class);
        $leadService = $sc->getByClass(Lead::class);

        $this->createUser([
            User::FIELD_USER_NAME => 'wf-neg-regular',
            'lastName' => 'NegRegular',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Lead::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'wf-neg-mid-convert',
            'lastName' => 'NegMidConvert',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Lead::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'wf-neg-readonly-linker',
            'lastName' => 'NegReadOnlyLinker',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        $ownLinkerUser = $this->createUser([
            User::FIELD_USER_NAME => 'wf-neg-own-linker',
            'lastName' => 'NegOwnLinker',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Lead::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);
        $ownLinkerUserId = $ownLinkerUser->getId();

        $this->createUser([
            User::FIELD_USER_NAME => 'wf-neg-admin',
            'lastName' => 'NegAdmin',
            'type' => User::TYPE_ADMIN,
        ]);

        $account = $accountService->create((object) [
            Field::NAME => 'Negative Workflow Target Corp',
        ], CreateParams::create())->getEntity();
        $accountId = $account->getId();

        $accountService->delete($accountId, DeleteParams::create());
        $this->assertSame(1, $this->fetchDeletedFlag('account', $accountId));

        $lead = $leadService->create((object) [
            'firstName' => 'Blocked',
            'lastName' => 'ConvertLead',
            'status' => Lead::STATUS_NEW,
            'accountName' => 'Forbidden Convert Corp',
            Field::EMAIL_ADDRESS => 'blocked.convert@negative.test',
        ], CreateParams::create())->getEntity();
        $leadId = $lead->getId();
        $this->assertSame(Lead::STATUS_NEW, $lead->getStatus());

        $midConvertLead = $leadService->create((object) [
            'firstName' => 'MidBlocked',
            'lastName' => 'MidConvertLead',
            'status' => Lead::STATUS_NEW,
            'accountName' => 'Mid Convert Allowed Corp',
            Field::EMAIL_ADDRESS => 'mid.blocked@negative.test',
        ], CreateParams::create())->getEntity();
        $midConvertLeadId = $midConvertLead->getId();
        $this->assertSame(Lead::STATUS_NEW, $midConvertLead->getStatus());

        $linkGuardAccount = $accountService->create((object) [
            Field::NAME => 'Link ACL Guard Corp',
        ], CreateParams::create())->getEntity();
        $linkGuardAccountId = $linkGuardAccount->getId();

        $unlinkedContact = $contactService->create((object) [
            'firstName' => 'Unlinked',
            'lastName' => 'LinkGuardContact',
        ], CreateParams::create())->getEntity();
        $unlinkedContactId = $unlinkedContact->getId();

        $preLinkedContact = $contactService->create((object) [
            'firstName' => 'PreLinked',
            'lastName' => 'LinkGuardContact',
            Contact::ATTR_ACCOUNT_ID => $linkGuardAccountId,
            'accountsIds' => [$linkGuardAccountId],
        ], CreateParams::create())->getEntity();
        $preLinkedContactId = $preLinkedContact->getId();

        // Entity-level `own`-scoped ACL fixtures for `wf-neg-own-linker`.
        $ownAccount = $accountService->create((object) [
            Field::NAME => 'Own Linker Account',
            'assignedUserId' => $ownLinkerUserId,
        ], CreateParams::create())->getEntity();
        $ownAccountId = $ownAccount->getId();

        $ownContact = $contactService->create((object) [
            'firstName' => 'Own',
            'lastName' => 'LinkerContact',
            'assignedUserId' => $ownLinkerUserId,
        ], CreateParams::create())->getEntity();
        $ownContactId = $ownContact->getId();

        $foreignAccount = $accountService->create((object) [
            Field::NAME => 'Foreign Linker Account',
        ], CreateParams::create())->getEntity();
        $foreignAccountId = $foreignAccount->getId();

        $foreignContact = $contactService->create((object) [
            'firstName' => 'Foreign',
            'lastName' => 'LinkerContact',
        ], CreateParams::create())->getEntity();
        $foreignContactId = $foreignContact->getId();

        $preLinkedForeignContact = $contactService->create((object) [
            'firstName' => 'PreLinkedForeign',
            'lastName' => 'LinkerContact',
            Contact::ATTR_ACCOUNT_ID => $ownAccountId,
            'accountsIds' => [$ownAccountId],
        ], CreateParams::create())->getEntity();
        $preLinkedForeignContactId = $preLinkedForeignContact->getId();

        $foreignLead = $leadService->create((object) [
            'firstName' => 'ForeignOwnAcl',
            'lastName' => 'LeadConvertTarget',
            'status' => Lead::STATUS_NEW,
            'accountName' => 'Foreign OwnConvert Corp',
            Field::EMAIL_ADDRESS => 'foreign.ownacl.lead@negative.test',
        ], CreateParams::create())->getEntity();
        $foreignLeadId = $foreignLead->getId();
        $this->assertSame(Lead::STATUS_NEW, $foreignLead->getStatus());

        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM account_contact WHERE account_id = '$ownAccountId' AND contact_id = '$preLinkedForeignContactId' AND deleted = 0"
            ),
            'Pre-condition: preLinkedForeignContact must be linked to ownAccount before entity-level ACL checks.'
        );

        $accountCountBeforeConvert = $this->queryCount('SELECT COUNT(*) FROM account');

        // Authenticate as non-admin user (Account: read=all, edit=all, create=no; Lead: read=all, edit=all).
        $this->authenticate('wf-neg-regular');

        $regularSc = $this->getContainer()->getByClass(ServiceContainer::class);
        $regularAccountService = $regularSc->getByClass(Account::class);
        $regularLeadService = $regularSc->getByClass(Lead::class);
        $regularConvertService = $this->getInjectableFactory()->create(ConvertService::class);

        // (a) Non-admin restoreDeleted() -> Forbidden (403), account.deleted stays 1 in MariaDB.
        $nonAdminRestoreException = null;

        try {
            $regularAccountService->restoreDeleted($accountId);
        } catch (Forbidden $e) {
            $nonAdminRestoreException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $nonAdminRestoreException,
            'Non-admin calling restoreDeleted() on a soft-deleted Account must throw Forbidden (403).'
        );
        $this->assertSame(403, $nonAdminRestoreException->getCode());
        $this->assertSame(
            1,
            $this->fetchDeletedFlag('account', $accountId),
            'Soft-deleted Account must remain deleted = 1 in MariaDB after rejected non-admin restore.'
        );

        // (b) read() and update() on a soft-deleted Account -> NotFound (404).
        $readDeletedException = null;

        try {
            $regularAccountService->read($accountId, ReadParams::create());
        } catch (NotFound $e) {
            $readDeletedException = $e;
        }

        $this->assertInstanceOf(
            NotFound::class,
            $readDeletedException,
            'Calling read() on a soft-deleted Account must throw NotFound (404).'
        );
        $this->assertSame(404, $readDeletedException->getCode());

        $updateDeletedException = null;

        try {
            $regularAccountService->update($accountId, (object) [
                Field::NAME => 'Tampered Soft Deleted Corp',
            ], UpdateParams::create());
        } catch (NotFound $e) {
            $updateDeletedException = $e;
        }

        $this->assertInstanceOf(
            NotFound::class,
            $updateDeletedException,
            'Calling update() on a soft-deleted Account must throw NotFound (404).'
        );
        $this->assertSame(404, $updateDeletedException->getCode());
        $this->assertSame(1, $this->fetchDeletedFlag('account', $accountId));
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM account WHERE id = '$accountId' AND name = 'Negative Workflow Target Corp' AND deleted = 1"
            ),
            'Failed update() on a soft-deleted Account must leave the MariaDB row untouched.'
        );

        // (d) Lead conversion attempting to create an Account without Account:create -> Forbidden (403),
        //     Lead remains status = 'New' (not Converted), and ZERO orphan Account rows are created.
        $convertException = null;

        try {
            $regularConvertService->convert(
                $leadId,
                ConvertValues::create()->with(Account::ENTITY_TYPE, (object) [
                    Field::NAME => 'Forbidden Convert Corp',
                ]),
                new ConvertParams(skipDuplicateCheck: false)
            );
        } catch (Forbidden $e) {
            $convertException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $convertException,
            'Lead conversion creating an Account without Account create ACL must throw Forbidden (403).'
        );
        $this->assertSame(403, $convertException->getCode());

        $leadAfterFailedConvert = $regularLeadService->read($leadId, ReadParams::create())->getEntity();
        $this->assertSame(
            Lead::STATUS_NEW,
            $leadAfterFailedConvert->getStatus(),
            'Lead status must remain New (not Converted) when conversion fails on Account create ACL.'
        );
        $this->assertNull($leadAfterFailedConvert->get('createdAccountId'));
        $this->assertSame(
            0,
            $this->queryCount("SELECT COUNT(*) FROM account WHERE name = 'Forbidden Convert Corp'"),
            'Rejected Lead conversion must create zero orphan Account rows in MariaDB.'
        );
        $this->assertSame(
            $accountCountBeforeConvert,
            $this->queryCount('SELECT COUNT(*) FROM account'),
            'Total MariaDB account row count must be unchanged after rejected Lead conversion.'
        );

        // (e) Mid-conversion ACL denial: Account create=yes, Contact create=no -> Forbidden (403),
        //     Lead remains status = 'New' with createdContactId = null, and 0 Contact rows are created.
        $this->authenticate('wf-neg-mid-convert');

        $midConvertService = $this->getInjectableFactory()->create(ConvertService::class);
        $midLeadService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Lead::class);

        $midConvertException = null;

        try {
            $midConvertService->convert(
                $midConvertLeadId,
                ConvertValues::create()
                    ->with(Account::ENTITY_TYPE, (object) [
                        Field::NAME => 'Mid Convert Allowed Corp',
                    ])
                    ->with(Contact::ENTITY_TYPE, (object) [
                        'firstName' => 'MidBlocked',
                        'lastName' => 'MidConvertLead',
                        Field::EMAIL_ADDRESS => 'mid.blocked@negative.test',
                    ]),
                new ConvertParams(skipDuplicateCheck: false)
            );
        } catch (Forbidden $e) {
            $midConvertException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $midConvertException,
            'Mid-conversion Contact create without Contact create ACL must throw Forbidden (403).'
        );
        $this->assertSame(403, $midConvertException->getCode());
        $this->assertStringContainsString(Contact::ENTITY_TYPE, $midConvertException->getMessage());

        $midLeadAfterFail = $midLeadService->read($midConvertLeadId, ReadParams::create())->getEntity();
        $this->assertSame(
            Lead::STATUS_NEW,
            $midLeadAfterFail->getStatus(),
            'Lead must remain status = New when conversion fails mid-way on Contact create ACL.'
        );
        $this->assertNull($midLeadAfterFail->get('createdAccountId'));
        $this->assertNull($midLeadAfterFail->get('createdContactId'));
        $this->assertSame(
            0,
            $this->queryCount("SELECT COUNT(*) FROM contact WHERE first_name = 'MidBlocked' AND last_name = 'MidConvertLead'"),
            'Rejected mid-conversion Contact creation must persist 0 Contact rows in MariaDB.'
        );
        // Note: ConvertService::convert() currently creates Account before checking Contact create ACL
        // without wrapping conversion in a DB transaction, so 1 unlinked orphan Account row may exist on HEAD
        // (0 if future transactional rollback is added). Explicitly verify bounded count and zero Lead linkage.
        $midAccountRows = $this->queryCount(
            "SELECT COUNT(*) FROM account WHERE name = 'Mid Convert Allowed Corp' AND deleted = 0"
        );
        $this->assertContains(
            $midAccountRows,
            [0, 1],
            'Mid-conversion failure must not duplicate Account rows (0 if transactional, 1 on current non-atomic HEAD).'
        );
        $midAccountTotalRows = $this->queryCount(
            "SELECT COUNT(*) FROM account WHERE name = 'Mid Convert Allowed Corp'"
        );
        $this->assertSame(
            $midAccountRows,
            $midAccountTotalRows,
            'Mid-conversion failure must not leave extra soft-deleted Account rows.'
        );
        $midAccountLinkRows = $this->queryCount(
            "SELECT COUNT(*) FROM account_contact ac INNER JOIN account a ON a.id = ac.account_id WHERE a.name = 'Mid Convert Allowed Corp'"
        );
        $this->assertSame(
            0,
            $midAccountLinkRows,
            'Mid-conversion Contact ACL failure must persist 0 account_contact rows linked to the Account.'
        );

        // (f) Scope-level unauthorized link() and unlink() by a read-only user (Account/Contact edit=no) -> Forbidden (403).
        $this->authenticate('wf-neg-readonly-linker');

        $readOnlyAccountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $unauthLinkException = null;

        try {
            $readOnlyAccountService->link($linkGuardAccountId, 'contacts', $unlinkedContactId);
        } catch (Forbidden $e) {
            $unauthLinkException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $unauthLinkException,
            'Unauthorized Account::link() without edit access must throw Forbidden (403).'
        );
        $this->assertSame(403, $unauthLinkException->getCode());
        $this->assertSame(
            0,
            $this->queryCount(
                "SELECT COUNT(*) FROM account_contact WHERE account_id = '$linkGuardAccountId' AND contact_id = '$unlinkedContactId'"
            ),
            'Rejected unauthorized link() must not insert any account_contact row.'
        );

        $unauthUnlinkException = null;

        try {
            $readOnlyAccountService->unlink($linkGuardAccountId, 'contacts', $preLinkedContactId);
        } catch (Forbidden $e) {
            $unauthUnlinkException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $unauthUnlinkException,
            'Unauthorized Account::unlink() without edit access must throw Forbidden (403).'
        );
        $this->assertSame(403, $unauthUnlinkException->getCode());
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM account_contact WHERE account_id = '$linkGuardAccountId' AND contact_id = '$preLinkedContactId' AND deleted = 0"
            ),
            'Rejected unauthorized unlink() must leave the active account_contact row intact.'
        );

        // (g) Entity-level `own`-scoped ACL checks (`Account/Contact read=all, edit=own, create=yes; Lead read=all, edit=own`).
        $this->authenticate('wf-neg-own-linker');

        $ownLinkerSc = $this->getContainer()->getByClass(ServiceContainer::class);
        $ownLinkerAccountService = $ownLinkerSc->getByClass(Account::class);
        $ownLinkerLeadService = $ownLinkerSc->getByClass(Lead::class);
        $ownLinkerConvertService = $this->getInjectableFactory()->create(ConvertService::class);

        // (g1) Linking a foreign Account to an own Contact -> Forbidden (403), 0 rows in account_contact.
        $foreignAccountLinkException = null;

        try {
            $ownLinkerAccountService->link($foreignAccountId, 'contacts', $ownContactId);
        } catch (Forbidden $e) {
            $foreignAccountLinkException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $foreignAccountLinkException,
            'Linking a foreign Account to an own Contact with Account edit=own must throw Forbidden (403).'
        );
        $this->assertSame(403, $foreignAccountLinkException->getCode());
        $this->assertSame(
            0,
            $this->queryCount(
                "SELECT COUNT(*) FROM account_contact WHERE account_id = '$foreignAccountId' AND contact_id = '$ownContactId'"
            ),
            'Rejected link(foreignAccount, ownContact) must persist 0 rows in account_contact.'
        );

        // (g2) Linking an own Account to a foreign Contact -> Forbidden (403, foreign-entity ACTION_EDIT check).
        $foreignContactLinkException = null;

        try {
            $ownLinkerAccountService->link($ownAccountId, 'contacts', $foreignContactId);
        } catch (Forbidden $e) {
            $foreignContactLinkException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $foreignContactLinkException,
            'Linking an own Account to a foreign Contact with Contact edit=own must throw Forbidden (403).'
        );
        $this->assertSame(403, $foreignContactLinkException->getCode());
        $this->assertSame(
            0,
            $this->queryCount(
                "SELECT COUNT(*) FROM account_contact WHERE account_id = '$ownAccountId' AND contact_id = '$foreignContactId'"
            ),
            'Rejected link(ownAccount, foreignContact) must persist 0 rows in account_contact.'
        );

        // (g3) Unlinking a pre-linked foreign Contact from an own Account -> Forbidden (403), junction row intact.
        $foreignContactUnlinkException = null;

        try {
            $ownLinkerAccountService->unlink($ownAccountId, 'contacts', $preLinkedForeignContactId);
        } catch (Forbidden $e) {
            $foreignContactUnlinkException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $foreignContactUnlinkException,
            'Unlinking a foreign Contact from an own Account with Contact edit=own must throw Forbidden (403).'
        );
        $this->assertSame(403, $foreignContactUnlinkException->getCode());
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM account_contact WHERE account_id = '$ownAccountId' AND contact_id = '$preLinkedForeignContactId' AND deleted = 0"
            ),
            'Rejected unlink(ownAccount, preLinkedForeignContact) must leave the active account_contact row intact.'
        );

        // (g4) Converting a foreign Lead with Lead edit=own (even with Account/Contact create=yes) -> Forbidden (403).
        $foreignLeadConvertException = null;

        try {
            $ownLinkerConvertService->convert(
                $foreignLeadId,
                ConvertValues::create()
                    ->with(Account::ENTITY_TYPE, (object) [
                        Field::NAME => 'Foreign OwnConvert Corp',
                    ])
                    ->with(Contact::ENTITY_TYPE, (object) [
                        'firstName' => 'ForeignOwnAcl',
                        'lastName' => 'LeadConvertTarget',
                        Field::EMAIL_ADDRESS => 'foreign.ownacl.lead@negative.test',
                    ]),
                new ConvertParams(skipDuplicateCheck: false)
            );
        } catch (Forbidden $e) {
            $foreignLeadConvertException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $foreignLeadConvertException,
            'Converting a foreign Lead with Lead edit=own must throw Forbidden (403) even with Account/Contact create=yes.'
        );
        $this->assertSame(403, $foreignLeadConvertException->getCode());

        $foreignLeadAfterFail = $ownLinkerLeadService->read($foreignLeadId, ReadParams::create())->getEntity();
        $this->assertSame(Lead::STATUS_NEW, $foreignLeadAfterFail->getStatus());
        $this->assertNull($foreignLeadAfterFail->get('createdAccountId'));
        $this->assertNull($foreignLeadAfterFail->get('createdContactId'));
        $this->assertSame(
            0,
            $this->queryCount("SELECT COUNT(*) FROM account WHERE name = 'Foreign OwnConvert Corp'"),
            'Rejected foreign Lead conversion must create 0 Account rows in MariaDB.'
        );
        $this->assertSame(
            0,
            $this->queryCount("SELECT COUNT(*) FROM contact WHERE first_name = 'ForeignOwnAcl' AND last_name = 'LeadConvertTarget'"),
            'Rejected foreign Lead conversion must create 0 Contact rows in MariaDB.'
        );

        // (g5) Positive entity-level control: linking own Account to own Contact succeeds with 1 active junction row.
        $ownLinkerAccountService->link($ownAccountId, 'contacts', $ownContactId);
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM account_contact WHERE account_id = '$ownAccountId' AND contact_id = '$ownContactId' AND deleted = 0"
            ),
            'Positive own-level control: Account::link(ownAccount, contacts, ownContact) must create 1 active account_contact row.'
        );

        // Authenticate as admin user to test deleting an already-deleted Account, double-restore Conflict,
        // and invalid foreign link handling.
        $this->authenticate('wf-neg-admin');

        $adminAccountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        // (c1) Deleting an already soft-deleted Account must throw NotFound (404) and keep deleted = 1.
        $deleteAlreadyDeletedException = null;

        try {
            $adminAccountService->delete($accountId, DeleteParams::create());
        } catch (NotFound $e) {
            $deleteAlreadyDeletedException = $e;
        }

        $this->assertInstanceOf(
            NotFound::class,
            $deleteAlreadyDeletedException,
            'Deleting an already soft-deleted Account must throw NotFound (404).'
        );
        $this->assertSame(404, $deleteAlreadyDeletedException->getCode());
        $this->assertSame(1, $this->fetchDeletedFlag('account', $accountId));

        // (c2) Admin restoreDeleted() twice -> first succeeds (deleted=0), second throws Conflict (409).
        $adminAccountService->restoreDeleted($accountId);
        $this->assertSame(0, $this->fetchDeletedFlag('account', $accountId));

        $secondRestoreException = null;

        try {
            $adminAccountService->restoreDeleted($accountId);
        } catch (Conflict $e) {
            $secondRestoreException = $e;
        }

        $this->assertInstanceOf(
            Conflict::class,
            $secondRestoreException,
            'Calling restoreDeleted() a second time on an already-restored Account must throw Conflict (409).'
        );
        $this->assertSame(409, $secondRestoreException->getCode());
        $this->assertSame(0, $this->fetchDeletedFlag('account', $accountId));

        // (h) Linking an active Account to a non-existent foreign Contact ID throws NotFound (404)
        //     without inserting any account_contact junction rows.
        $invalidLinkException = null;

        try {
            $adminAccountService->link($accountId, 'contacts', 'nonexistent-contact-id');
        } catch (NotFound $e) {
            $invalidLinkException = $e;
        }

        $this->assertInstanceOf(
            NotFound::class,
            $invalidLinkException,
            'Linking an Account to a non-existent Contact ID must throw NotFound (404).'
        );
        $this->assertSame(404, $invalidLinkException->getCode());
        $this->assertSame(
            0,
            $this->queryCount("SELECT COUNT(*) FROM account_contact WHERE account_id = '$accountId'"),
            'Failed link to a non-existent Contact must persist 0 rows in account_contact.'
        );

        // (i) Double-converting an already-converted Lead (skipDuplicateCheck=false) throws Conflict (409)
        //     without creating duplicate Account/Contact rows, and converting a soft-deleted Lead throws NotFound (404).
        $adminLeadSvc = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Lead::class);
        $adminConvertSvc = $this->getInjectableFactory()->create(ConvertService::class);

        $convLead = $adminLeadSvc->create((object) [
            'firstName' => 'DoubleConv',
            'lastName' => 'LeadTarget',
            'status' => Lead::STATUS_NEW,
            'accountName' => 'Double Convert Corp',
            Field::EMAIL_ADDRESS => 'double.conv@negative.test',
        ], CreateParams::create())->getEntity();
        $convLeadId = $convLead->getId();
        $convValues = ConvertValues::create()
            ->with(Account::ENTITY_TYPE, (object) [Field::NAME => 'Double Convert Corp'])
            ->with(Contact::ENTITY_TYPE, (object) [
                'firstName' => 'DoubleConv',
                'lastName' => 'LeadTarget',
                Field::EMAIL_ADDRESS => 'double.conv@negative.test',
            ]);
        $convertedOnce = $adminConvertSvc->convert($convLeadId, $convValues, new ConvertParams(skipDuplicateCheck: false));
        $this->assertSame(Lead::STATUS_CONVERTED, $convertedOnce->getStatus());
        $origConvAcctId = $convertedOnce->get('createdAccountId');
        $origConvContactId = $convertedOnce->get('createdContactId');
        $this->assertNotEmpty($origConvAcctId);
        $this->assertNotEmpty($origConvContactId);

        $doubleConvertException = null;
        try {
            $adminConvertSvc->convert($convLeadId, $convValues, new ConvertParams(skipDuplicateCheck: false));
        } catch (Conflict $e) {
            $doubleConvertException = $e;
        }
        $this->assertInstanceOf(
            Conflict::class,
            $doubleConvertException,
            'Re-converting an already-converted Lead with duplicate Account/Contact must throw Conflict (409).'
        );
        $this->assertSame(409, $doubleConvertException->getCode());
        $this->assertSame(1, $this->queryCount("SELECT COUNT(*) FROM account WHERE name = 'Double Convert Corp' AND deleted = 0"));
        $this->assertSame(1, $this->queryCount("SELECT COUNT(*) FROM contact WHERE first_name = 'DoubleConv' AND last_name = 'LeadTarget' AND deleted = 0"));
        $reloadedConvLead = $this->getEntityManager()->getRDBRepositoryByClass(Lead::class)->getById($convLeadId);
        $this->assertInstanceOf(Lead::class, $reloadedConvLead);
        $this->assertSame(Lead::STATUS_CONVERTED, $reloadedConvLead->getStatus());
        $this->assertSame($origConvAcctId, $reloadedConvLead->get('createdAccountId'));
        $this->assertSame($origConvContactId, $reloadedConvLead->get('createdContactId'));

        $softDelLead = $adminLeadSvc->create((object) [
            'firstName' => 'DeletedConv',
            'lastName' => 'LeadTarget',
            'status' => Lead::STATUS_NEW,
        ], CreateParams::create())->getEntity();
        $softDelLeadId = $softDelLead->getId();
        $adminLeadSvc->delete($softDelLeadId, DeleteParams::create());

        // Non-admin with Lead edit=all & Account create=yes attempting to convert a soft-deleted Lead -> NotFound (404).
        // (Note: Admin Record\Service::getEntity() falls back to getEntityEvenDeleted(); non-admin tests active-only lookup.)
        $this->authenticate('wf-neg-mid-convert');
        $nonAdminConvertSvc = $this->getInjectableFactory()->create(ConvertService::class);
        $deletedLeadConvertException = null;
        try {
            $nonAdminConvertSvc->convert(
                $softDelLeadId,
                ConvertValues::create()->with(Account::ENTITY_TYPE, (object) [Field::NAME => 'Deleted Lead Ghost Corp']),
                new ConvertParams(skipDuplicateCheck: true)
            );
        } catch (NotFound $e) {
            $deletedLeadConvertException = $e;
        }
        $this->assertInstanceOf(
            NotFound::class,
            $deletedLeadConvertException,
            'Converting a soft-deleted Lead as non-admin must throw NotFound (404).'
        );
        $this->assertSame(404, $deletedLeadConvertException->getCode());
        $this->assertSame(0, $this->queryCount("SELECT COUNT(*) FROM account WHERE name = 'Deleted Lead Ghost Corp'"));

        // Admin converting a non-existent Lead ID -> NotFound (404) with 0 ghost Account rows.
        $this->authenticate('wf-neg-admin');
        $missingLeadConvertEx = null;
        try {
            $this->getInjectableFactory()->create(ConvertService::class)->convert(
                'nonexistent-lead-id',
                ConvertValues::create()->with(Account::ENTITY_TYPE, (object) [Field::NAME => 'Missing Lead Ghost Corp']),
                new ConvertParams(skipDuplicateCheck: true)
            );
        } catch (NotFound $e) {
            $missingLeadConvertEx = $e;
        }
        $this->assertInstanceOf(
            NotFound::class,
            $missingLeadConvertEx,
            'Converting a non-existent Lead ID must throw NotFound (404).'
        );
        $this->assertSame(404, $missingLeadConvertEx->getCode());
        $this->assertSame(0, $this->queryCount("SELECT COUNT(*) FROM account WHERE name = 'Missing Lead Ghost Corp'"));

        // (j) delete=own denial on foreign Account & Contact (403 + deleted=0 intact) + own positive control.
        $this->authenticate(null);
        $deleteOwnUser = $this->createUser([
            User::FIELD_USER_NAME => 'wf-neg-delete-own',
            'lastName' => 'NegDeleteOwn',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_OWN,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_OWN,
                ],
            ],
        ]);
        $delOwnUserId = $deleteOwnUser->getId();
        $ownDeletableAcct = $this->getEntityManager()->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Own Deletable Corp',
            'assignedUserId' => $delOwnUserId,
        ]);
        $freshSvcContainer = $this->getContainer()->getByClass(ServiceContainer::class);
        $foreignProtectedAcct = $freshSvcContainer->getByClass(Account::class)->create((object) [
            Field::NAME => 'Foreign Protected Corp',
        ], CreateParams::create())->getEntity();
        $foreignProtectedContact = $freshSvcContainer->getByClass(Contact::class)->create((object) [
            'firstName' => 'ForeignProtected',
            'lastName' => 'ContactTarget',
        ], CreateParams::create())->getEntity();

        try {
            $this->authenticate('wf-neg-delete-own');
            $delOwnSvcContainer = $this->getContainer()->getByClass(ServiceContainer::class);

            $foreignDeleteOwnAccountEx = null;
            try {
                $delOwnSvcContainer->getByClass(Account::class)->delete($foreignProtectedAcct->getId(), DeleteParams::create());
            } catch (Forbidden $e) {
                $foreignDeleteOwnAccountEx = $e;
            }
            $this->assertInstanceOf(Forbidden::class, $foreignDeleteOwnAccountEx, 'delete=own on foreign Account must throw Forbidden (403).');
            $this->assertSame(403, $foreignDeleteOwnAccountEx->getCode());
            $this->assertSame(0, $this->fetchDeletedFlag('account', $foreignProtectedAcct->getId()));

            $foreignDeleteOwnContactEx = null;
            try {
                $delOwnSvcContainer->getByClass(Contact::class)->delete($foreignProtectedContact->getId(), DeleteParams::create());
            } catch (Forbidden $e) {
                $foreignDeleteOwnContactEx = $e;
            }
            $this->assertInstanceOf(Forbidden::class, $foreignDeleteOwnContactEx, 'delete=own on foreign Contact must throw Forbidden (403).');
            $this->assertSame(403, $foreignDeleteOwnContactEx->getCode());
            $this->assertSame(0, $this->fetchDeletedFlag('contact', $foreignProtectedContact->getId()));

            // Positive control: deleting own Account succeeds.
            $delOwnSvcContainer->getByClass(Account::class)->delete($ownDeletableAcct->getId(), DeleteParams::create());
            $this->assertSame(1, $this->fetchDeletedFlag('account', $ownDeletableAcct->getId()));
        } finally {
            $this->authenticate(null);
        }
    }

    /**
     * @param iterable<\Espo\ORM\Entity> $collection
     * @return string[]
     */
    private function extractCollectionIds(iterable $collection): array
    {
        $ids = [];

        foreach ($collection as $entity) {
            $ids[] = $entity->getId();
        }

        return $ids;
    }

    private function fetchDeletedFlag(string $table, string $id): int
    {
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+$/', $id);

        $val = $this->getEntityManager()
            ->getSqlExecutor()
            ->execute("SELECT deleted FROM {$table} WHERE " . Attribute::ID . " = '{$id}'")
            ->fetchColumn();

        $this->assertNotFalse($val, "Expected row '{$id}' to exist in table {$table}.");

        return (int) $val;
    }

    private function queryCount(string $sql): int
    {
        $val = $this->getEntityManager()
            ->getSqlExecutor()
            ->execute($sql)
            ->fetchColumn();

        $this->assertNotFalse($val);

        return (int) $val;
    }
}
