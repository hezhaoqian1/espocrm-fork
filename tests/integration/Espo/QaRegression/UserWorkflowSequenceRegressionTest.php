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

        // Service read on Contact C1 hides deleted A1 from accountsIds (only A2 visible) and yields null accountName.
        $c1SoftDel = $contactService->read($c1Id, ReadParams::create())->getEntity();
        $this->assertNull($c1SoftDel->get('accountName'));
        $this->assertSame([$a2Id], $c1SoftDel->get('accountsIds'));
        $this->assertSame(['Beta Secondary Corp'], array_values((array) $c1SoftDel->get('accountsNames')));

        // Step 5: RESTORE Account A1 -> verify full reconnection with renamed 'Acme Renamed Holdings'.
        $accountService->restoreDeleted($a1Id);

        $this->assertSame(0, $this->fetchDeletedFlag('account', $a1Id));
        $c1Restored = $contactService->read($c1Id, ReadParams::create())->getEntity();
        $this->assertSame($a1Id, $c1Restored->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame($renamedName, $c1Restored->get('accountName'));
        $this->assertEqualsCanonicalizing([$a1Id, $a2Id], $c1Restored->get('accountsIds'));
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
            "UPDATE account SET modified_at = DATE_SUB(NOW(), INTERVAL 3 DAY) WHERE id = '$a1Id'"
        );

        $origCleanupEnabled = $this->getConfig()->get('cleanupDeletedRecords');
        $origCleanupPeriod = $this->getConfig()->get('cleanupDeletedRecordsPeriod');

        $this->setConfigParams([
            'cleanupDeletedRecords' => true,
            'cleanupDeletedRecordsPeriod' => '1 day',
        ]);

        try {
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
