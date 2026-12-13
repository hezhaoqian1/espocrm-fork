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

use Espo\Core\Acl\Table;
use Espo\Core\Action\Actions\Merge as MergeAction;
use Espo\Core\Action\Actions\Merge\Merger;
use Espo\Core\Action\Data as ActionData;
use Espo\Core\Action\Params as ActionParams;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\ConflictSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Entities\EmailAddress;
use Espo\Entities\Note;
use Espo\Entities\PhoneNumber;
use Espo\Entities\PortalRole;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\ORM\Query\Part\Order;
use integration\Core\NoTransaction;
use PDO;
use tests\integration\Core\BaseTestCase;

class DuplicateMergeRegressionTest extends BaseTestCase
{
    /**
     * Regression test for commit 627f737636: Merge preserves primary email & phone ordering
     * via @relation.primary DESC in RDBRelationSelectBuilder.
     *
     * Sets up a target Contact whose secondary email/phone were inserted earlier (lower DB row
     * IDs and lexicographically earlier values) than the primary email/phone, then verifies:
     * 1. Direct ORM relation query using ->order('@relation.primary', Order::DESC) succeeds in
     *    MariaDB and returns the primary entry first.
     * 2. Merger::process() retains the target's primary email and phone as primary while keeping
     *    all secondary and source entries linked.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMergePreservesPrimaryEmailAndPhoneOrderingViaRelationOrder(): void
    {
        $em = $this->getEntityManager();

        // First insert the entries that will become secondary so they receive earlier DB IDs.
        $target = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'MergeTarget',
            Field::EMAIL_ADDRESS => 'aaa-secondary@example.com',
            Field::PHONE_NUMBER => '+15550000001',
        ]);

        // Demote the earlier entries to secondary and add later entries as primary.
        $target->setMultiple([
            'emailAddressData' => [
                (object) [
                    'emailAddress' => 'aaa-secondary@example.com',
                    'primary' => false,
                ],
                (object) [
                    'emailAddress' => 'zzz-primary@example.com',
                    'primary' => true,
                ],
            ],
            'phoneNumberData' => [
                (object) [
                    'phoneNumber' => '+15550000001',
                    'primary' => false,
                ],
                (object) [
                    'phoneNumber' => '+15559999999',
                    'primary' => true,
                ],
            ],
        ]);
        $em->saveEntity($target);

        // 1. Direct ORM relation query using '@relation.primary' DESC must return primary first.
        /** @var iterable<EmailAddress> $orderedEmails */
        $orderedEmails = $em->getRDBRepositoryByClass(Contact::class)
            ->getRelation($target, Link::EMAIL_ADDRESSES)
            ->order('@relation.primary', Order::DESC)
            ->find();

        $emailOrder = [];

        foreach ($orderedEmails as $emailEntity) {
            $emailOrder[] = $emailEntity->getAddress();
        }

        $this->assertSame(['zzz-primary@example.com', 'aaa-secondary@example.com'], $emailOrder);

        /** @var iterable<PhoneNumber> $orderedPhones */
        $orderedPhones = $em->getRDBRepositoryByClass(Contact::class)
            ->getRelation($target, Link::PHONE_NUMBERS)
            ->order('@relation.primary', Order::DESC)
            ->find();

        $phoneOrder = [];

        foreach ($orderedPhones as $phoneEntity) {
            $phoneOrder[] = $phoneEntity->getNumber();
        }

        $this->assertSame(['+15559999999', '+15550000001'], $phoneOrder);

        // 2. Real Merger::process() merging a source Contact into target must preserve primaries.
        $source = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'MergeSource',
            Field::EMAIL_ADDRESS => 'source-extra@example.com',
            Field::PHONE_NUMBER => '+15557777777',
        ]);

        $merger = $this->getInjectableFactory()->create(Merger::class);

        $merger->process(
            params: new ActionParams(Contact::ENTITY_TYPE, $target->getId()),
            sourceIdList: [$source->getId()],
            data: (object) [],
        );

        $this->assertNull($em->getEntityById(Contact::ENTITY_TYPE, $source->getId()));

        $contactService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class);

        $merged = $contactService->getEntity($target->getId());

        $this->assertNotNull($merged);
        $this->assertSame('zzz-primary@example.com', $merged->get(Field::EMAIL_ADDRESS));
        $this->assertSame('+15559999999', $merged->get(Field::PHONE_NUMBER));

        $mergedEmails = [];

        /** @var EmailAddress $emailEntity */
        foreach ($em->getRDBRepositoryByClass(Contact::class)->getRelation($merged, Link::EMAIL_ADDRESSES)->find() as $emailEntity) {
            $mergedEmails[] = $emailEntity->getAddress();
        }

        $this->assertEqualsCanonicalizing(
            ['zzz-primary@example.com', 'aaa-secondary@example.com', 'source-extra@example.com'],
            $mergedEmails
        );

        $mergedPhones = [];

        /** @var PhoneNumber $phoneEntity */
        foreach ($em->getRDBRepositoryByClass(Contact::class)->getRelation($merged, Link::PHONE_NUMBERS)->find() as $phoneEntity) {
            $mergedPhones[] = $phoneEntity->getNumber();
        }

        $this->assertEqualsCanonicalizing(
            ['+15559999999', '+15550000001', '+15557777777'],
            $mergedPhones
        );
        $this->assertSingleActivePrimaryAddressRows(Contact::ENTITY_TYPE, $target->getId(), true, true);
    }

    /**
     * Upfront ACL pre-write validation, NotFound guards, and own-level positive control for Merger::process():
     * 1. Non-admin without edit access on target gets Forbidden (403) before any DB writes occur.
     * 2. Non-admin owning target + one source but lacking edit/delete on another source gets Forbidden (403)
     *    during upfront source validation (`Merger::fetchSourceEntityList()`), leaving all rows untouched.
     * 3. Non-admin with `Contact: read=all, edit=all, delete=no` gets Forbidden (403) with zero DB changes,
     *    proving `Merger.php` requires BOTH edit AND delete access on source records.
     * 4. Nonexistent target or source ID throws NotFound (404) with zero DB changes.
     * 5. Positive control: `merge-limited` (`edit=own, delete=own`) successfully merges an own source into
     *    an own target.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMergeRejectsUnauthorizedUserAndRollsBack(): void
    {
        $em = $this->getEntityManager();

        $limitedUser = $this->createUser('merge-limited', [
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $this->createUser('merge-edit-no-delete', [
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        $adminTarget = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'AdminMergeTarget',
            Field::DESCRIPTION => 'Target Untouched',
            Field::EMAIL_ADDRESS => 'admin-target@example.com',
        ]);

        $adminSource = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'AdminMergeSource',
            Field::EMAIL_ADDRESS => 'admin-source@example.com',
        ]);

        $ownTarget = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'OwnMergeTarget',
            Field::DESCRIPTION => 'Own Target Untouched',
            Field::EMAIL_ADDRESS => 'own-target@example.com',
            'assignedUserId' => $limitedUser->getId(),
        ]);

        $ownSource = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'OwnMergeSource',
            Field::EMAIL_ADDRESS => 'own-source@example.com',
            'assignedUserId' => $limitedUser->getId(),
        ]);

        $adminTargetId = $adminTarget->getId();
        $adminSourceId = $adminSource->getId();
        $ownTargetId = $ownTarget->getId();
        $ownSourceId = $ownSource->getId();

        $this->authenticate('merge-limited');

        $merger = $this->getInjectableFactory()->create(Merger::class);

        // 1. Upfront target ACL check: unauthorized target edit throws Forbidden (403) before any writes.
        $targetForbidden = null;

        try {
            $merger->process(
                params: new ActionParams(Contact::ENTITY_TYPE, $adminTargetId),
                sourceIdList: [$adminSourceId],
                data: (object) [Field::DESCRIPTION => 'Tampered Admin Target'],
            );
        } catch (Forbidden $e) {
            $targetForbidden = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $targetForbidden,
            'Expected Forbidden when non-admin merges into an uneditable target.'
        );
        $this->assertSame(403, $targetForbidden->getCode());

        // 2. Upfront source ACL check: editable own target + mixed [ownSource, adminSource] fails before writes.
        $sourceForbidden = null;

        try {
            $merger->process(
                params: new ActionParams(Contact::ENTITY_TYPE, $ownTargetId),
                sourceIdList: [$ownSourceId, $adminSourceId],
                data: (object) [Field::DESCRIPTION => 'Should Fail Upfront'],
            );
        } catch (Forbidden $e) {
            $sourceForbidden = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $sourceForbidden,
            'Expected Forbidden when any source record lacks edit/delete access.'
        );
        $this->assertSame(403, $sourceForbidden->getCode());

        // Verify zero side effects persisted via raw MariaDB SQL and ORM after both upfront ACL rejections.
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $adminTargetId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $adminSourceId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $ownTargetId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $ownSourceId));

        $em = $this->getEntityManager();
        $reloadedAdminTarget = $em->getRDBRepositoryByClass(Contact::class)->getById($adminTargetId);
        $reloadedAdminSource = $em->getRDBRepositoryByClass(Contact::class)->getById($adminSourceId);
        $reloadedOwnTarget = $em->getRDBRepositoryByClass(Contact::class)->getById($ownTargetId);
        $reloadedOwnSource = $em->getRDBRepositoryByClass(Contact::class)->getById($ownSourceId);

        $this->assertNotNull($reloadedAdminTarget);
        $this->assertNotNull($reloadedAdminSource, 'Admin source must remain active after denied merge.');
        $this->assertSame('Target Untouched', $reloadedAdminTarget->get(Field::DESCRIPTION));
        $this->assertSame('admin-target@example.com', $reloadedAdminTarget->get(Field::EMAIL_ADDRESS));

        $this->assertNotNull($reloadedOwnTarget);
        $this->assertNotNull($reloadedOwnSource, 'Own source must remain active when batch merge fails on another source.');
        $this->assertSame('Own Target Untouched', $reloadedOwnTarget->get(Field::DESCRIPTION));
        $this->assertSame('own-target@example.com', $reloadedOwnTarget->get(Field::EMAIL_ADDRESS));

        $ownTargetEmails = [];
        /** @var EmailAddress $ea */
        foreach ($em->getRDBRepositoryByClass(Contact::class)->getRelation($reloadedOwnTarget, Link::EMAIL_ADDRESSES)->find() as $ea) {
            $ownTargetEmails[] = $ea->getAddress();
        }
        $this->assertSame(['own-target@example.com'], $ownTargetEmails);

        // 3. Granular ACL: edit=all without delete (delete=no) must be rejected with Forbidden (403)
        //    proving Merger::fetchSourceEntityList() requires BOTH edit and delete on source records.
        $this->authenticate('merge-edit-no-delete');
        $noDeleteMerger = $this->getInjectableFactory()->create(Merger::class);

        $noDeleteForbidden = null;

        try {
            $noDeleteMerger->process(
                params: new ActionParams(Contact::ENTITY_TYPE, $adminTargetId),
                sourceIdList: [$adminSourceId],
                data: (object) [Field::DESCRIPTION => 'Tampered Without Delete Access'],
            );
        } catch (Forbidden $e) {
            $noDeleteForbidden = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $noDeleteForbidden,
            'Expected Forbidden when user has Contact edit=all but delete=no.'
        );
        $this->assertSame(403, $noDeleteForbidden->getCode());
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $adminTargetId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $adminSourceId));

        $adminTargetRow = $this->fetchRow("SELECT description, deleted FROM contact WHERE id = '$adminTargetId'");
        $this->assertSame('Target Untouched', $adminTargetRow['description']);
        $this->assertSame(0, (int) $adminTargetRow['deleted']);
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '$adminTargetId' AND deleted = 0"
        ));

        // 4. Nonexistent target or source ID must throw NotFound (404) with zero DB changes.
        $this->authenticate('merge-limited');
        $limitedMerger = $this->getInjectableFactory()->create(Merger::class);

        $missingTargetNotFound = null;

        try {
            $limitedMerger->process(
                params: new ActionParams(Contact::ENTITY_TYPE, 'nonexistent-merge-target-qa'),
                sourceIdList: [$ownSourceId],
                data: (object) [],
            );
        } catch (NotFound $e) {
            $missingTargetNotFound = $e;
        }

        $this->assertInstanceOf(NotFound::class, $missingTargetNotFound, 'Expected NotFound for nonexistent target ID.');
        $this->assertSame(404, $missingTargetNotFound->getCode());
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $ownSourceId));

        $missingSourceNotFound = null;

        try {
            $limitedMerger->process(
                params: new ActionParams(Contact::ENTITY_TYPE, $ownTargetId),
                sourceIdList: ['nonexistent-merge-source-qa'],
                data: (object) [Field::DESCRIPTION => 'Should Not Apply On Missing Source'],
            );
        } catch (NotFound $e) {
            $missingSourceNotFound = $e;
        }

        $this->assertInstanceOf(NotFound::class, $missingSourceNotFound, 'Expected NotFound for nonexistent source ID.');
        $this->assertSame(404, $missingSourceNotFound->getCode());
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $ownTargetId));
        $this->assertSame(
            'Own Target Untouched',
            $this->fetchRow("SELECT description FROM contact WHERE id = '$ownTargetId'")['description']
        );

        // 5. Positive control: merge-limited (edit=own, delete=own) successfully merges own source into own target.
        $limitedMerger->process(
            params: new ActionParams(Contact::ENTITY_TYPE, $ownTargetId),
            sourceIdList: [$ownSourceId],
            data: (object) [Field::DESCRIPTION => 'Own Merge Succeeded'],
        );

        $this->assertSame(1, $this->fetchDeletedFlag('contact', $ownSourceId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $ownTargetId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $adminTargetId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $adminSourceId));

        $em = $this->getEntityManager();
        $this->assertNull($em->getRDBRepositoryByClass(Contact::class)->getById($ownSourceId));

        $mergedOwnTarget = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class)
            ->getEntity($ownTargetId);
        $this->assertNotNull($mergedOwnTarget);
        $this->assertSame('Own Merge Succeeded', $mergedOwnTarget->get(Field::DESCRIPTION));
        $this->assertSame('own-target@example.com', $mergedOwnTarget->get(Field::EMAIL_ADDRESS));

        $mergedOwnEmails = [];
        /** @var EmailAddress $ea */
        foreach ($em->getRDBRepositoryByClass(Contact::class)->getRelation($mergedOwnTarget, Link::EMAIL_ADDRESSES)->find() as $ea) {
            $mergedOwnEmails[] = $ea->getAddress();
        }
        $this->assertEqualsCanonicalizing(['own-target@example.com', 'own-source@example.com'], $mergedOwnEmails);
    }

    /**
     * Genuine mid-transaction rollback test for Merger::process():
     * Passing a target update payload with `firstName` exceeding `Contact.json` `maxLength: 100`
     * passes all upfront ACL/source checks, executes real MariaDB writes in `updateNotes()`,
     * `mergeLinks()`, and `$service->delete($source)`, then fails validation in `$service->update()`
     * (`BadRequest`, HTTP 400), triggering `TransactionManager::run()` rollback so every prior write
     * (Note re-parenting, `account_contact` link creation, source soft-deletion, and target update)
     * is completely reverted in MariaDB.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMergeMidTransactionValidationFailureRollsBackPriorWrites(): void
    {
        $em = $this->getEntityManager();

        $linkedAccount = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'MidTx Rollback Linked Account',
        ]);

        $targetContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'OriginalTarget',
            'lastName' => 'MidTxTarget',
            Field::DESCRIPTION => 'Target Before Failed Merge',
            Field::EMAIL_ADDRESS => 'midtx-target@example.com',
        ]);

        $sourceContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'OriginalSource',
            'lastName' => 'MidTxSource',
            Field::EMAIL_ADDRESS => 'midtx-source-primary@example.com',
            'accountsIds' => [$linkedAccount->getId()],
        ]);
        $sourceContact->setMultiple([
            'emailAddressData' => [
                (object) [
                    'emailAddress' => 'midtx-source-primary@example.com',
                    'primary' => true,
                ],
                (object) [
                    'emailAddress' => 'midtx-source-secondary@example.com',
                    'primary' => false,
                ],
            ],
        ]);
        $em->saveEntity($sourceContact);

        $sourceNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Contact::ENTITY_TYPE,
            'parentId' => $sourceContact->getId(),
            'post' => 'Source post note that must remain on source after rollback',
        ]);

        $accountId = $linkedAccount->getId();
        $targetId = $targetContact->getId();
        $sourceId = $sourceContact->getId();
        $noteId = $sourceNote->getId();

        $this->assertSafeId($accountId);
        $this->assertSafeId($targetId);
        $this->assertSafeId($sourceId);
        $this->assertSafeId($noteId);

        // Non-vacuous MariaDB pre-conditions before mid-transaction failure.
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $sourceId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $targetId));
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE account_id = '$accountId' AND contact_id = '$sourceId' AND deleted = 0"
        ));
        $this->assertSame(0, $this->queryCount(
            "SELECT COUNT(*) FROM account_contact WHERE contact_id = '$targetId'"
        ));
        $this->assertSame(
            $sourceId,
            $this->fetchRow("SELECT parent_id FROM note WHERE id = '$noteId'")['parent_id']
        );
        $this->assertSame(1, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '$targetId' AND deleted = 0"
        ));
        $this->assertSame(2, $this->queryCount(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '$sourceId' AND deleted = 0"
        ));

        $merger = $this->getInjectableFactory()->create(Merger::class);

        $validationException = null;

        try {
            $merger->process(
                params: new ActionParams(Contact::ENTITY_TYPE, $targetId),
                sourceIdList: [$sourceId],
                data: (object) [
                    'firstName' => str_repeat('a', 150),
                    Field::DESCRIPTION => 'Mutated Target Must Roll Back',
                ],
            );
        } catch (BadRequest $e) {
            $validationException = $e;
        }

        $this->assertInstanceOf(
            BadRequest::class,
            $validationException,
            'Expected BadRequest (400) when target firstName exceeds maxLength: 100 during Merger::process().'
        );
        $this->assertSame(400, $validationException->getCode());

        // Raw MariaDB SQL assertions proving all mid-transaction writes rolled back cleanly.
        $sourceRow = $this->fetchRow(
            "SELECT first_name, last_name, deleted FROM contact WHERE id = '$sourceId'"
        );
        $this->assertSame(0, (int) $sourceRow['deleted'], 'Source Contact soft-delete must be rolled back (deleted = 0).');
        $this->assertSame('OriginalSource', $sourceRow['first_name']);
        $this->assertSame('MidTxSource', $sourceRow['last_name']);

        $noteRow = $this->fetchRow(
            "SELECT parent_type, parent_id, deleted FROM note WHERE id = '$noteId'"
        );
        $this->assertSame(Contact::ENTITY_TYPE, $noteRow['parent_type']);
        $this->assertSame(
            $sourceId,
            $noteRow['parent_id'],
            'Note re-parenting in Merger::updateNotes() must be rolled back to source Contact.'
        );
        $this->assertSame(0, (int) $noteRow['deleted']);

        $this->assertSame(
            0,
            $this->queryCount("SELECT COUNT(*) FROM account_contact WHERE contact_id = '$targetId'"),
            'account_contact row created by Merger::mergeLinks() for target Contact must be rolled back.'
        );
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM account_contact WHERE account_id = '$accountId' AND contact_id = '$sourceId' AND deleted = 0"
            ),
            'Source Contact account_contact link must remain intact after rollback.'
        );

        $targetRow = $this->fetchRow(
            "SELECT first_name, last_name, description, account_id, deleted FROM contact WHERE id = '$targetId'"
        );
        $this->assertSame(0, (int) $targetRow['deleted']);
        $this->assertSame('OriginalTarget', $targetRow['first_name']);
        $this->assertSame('MidTxTarget', $targetRow['last_name']);
        $this->assertSame('Target Before Failed Merge', $targetRow['description']);
        $this->assertNull($targetRow['account_id'], 'Target Contact account_id must remain null after rollback.');

        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '$targetId' AND deleted = 0"
            ),
            'Target Contact must keep only its original EmailAddress after rollback.'
        );

        $reloadedTarget = $em->getRDBRepositoryByClass(Contact::class)->getById($targetId);
        $this->assertNotNull($reloadedTarget);
        $targetEmails = [];
        /** @var EmailAddress $ea */
        foreach ($em->getRDBRepositoryByClass(Contact::class)->getRelation($reloadedTarget, Link::EMAIL_ADDRESSES)->find() as $ea) {
            $targetEmails[] = $ea->getAddress();
        }
        $this->assertSame(['midtx-target@example.com'], $targetEmails);

        $reloadedSource = $em->getRDBRepositoryByClass(Contact::class)->getById($sourceId);
        $this->assertNotNull($reloadedSource);
        $sourceEmails = [];
        /** @var EmailAddress $ea */
        foreach ($em->getRDBRepositoryByClass(Contact::class)->getRelation($reloadedSource, Link::EMAIL_ADDRESSES)->find() as $ea) {
            $sourceEmails[] = $ea->getAddress();
        }
        $this->assertEqualsCanonicalizing(
            ['midtx-source-primary@example.com', 'midtx-source-secondary@example.com'],
            $sourceEmails
        );
    }

    /**
     * Boundary test: merging a multi-email/phone source (whose secondary entries were inserted
     * earlier than its primary entries) into a target with no email/phone must promote the
     * source's primary email & phone rather than the earlier-inserted secondary entries.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMergePromotesSourcePrimaryEmailAndPhoneWhenTargetEmpty(): void
    {
        $em = $this->getEntityManager();

        $emptyTarget = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'EmptyEmailTarget',
        ]);

        $richSource = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'RichPrimarySource',
            Field::EMAIL_ADDRESS => 'aaa-src-secondary@example.com',
            Field::PHONE_NUMBER => '+15550000011',
        ]);
        $richSource->setMultiple([
            'emailAddressData' => [
                (object) [
                    'emailAddress' => 'aaa-src-secondary@example.com',
                    'primary' => false,
                ],
                (object) [
                    'emailAddress' => 'zzz-src-primary@example.com',
                    'primary' => true,
                ],
            ],
            'phoneNumberData' => [
                (object) [
                    'phoneNumber' => '+15550000011',
                    'primary' => false,
                ],
                (object) [
                    'phoneNumber' => '+15559999911',
                    'primary' => true,
                ],
            ],
        ]);
        $em->saveEntity($richSource);

        $adminMerger = $this->getInjectableFactory()->create(Merger::class);
        $adminMerger->process(
            params: new ActionParams(Contact::ENTITY_TYPE, $emptyTarget->getId()),
            sourceIdList: [$richSource->getId()],
            data: (object) [],
        );

        $this->assertNull($em->getEntityById(Contact::ENTITY_TYPE, $richSource->getId()));

        $contactService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class);
        $promoted = $contactService->getEntity($emptyTarget->getId());

        $this->assertNotNull($promoted);
        $this->assertSame('zzz-src-primary@example.com', $promoted->get(Field::EMAIL_ADDRESS));
        $this->assertSame('+15559999911', $promoted->get(Field::PHONE_NUMBER));

        $promotedEmails = [];
        /** @var EmailAddress $ea */
        foreach ($em->getRDBRepositoryByClass(Contact::class)->getRelation($promoted, Link::EMAIL_ADDRESSES)->find() as $ea) {
            $promotedEmails[] = $ea->getAddress();
        }
        $this->assertEqualsCanonicalizing(
            ['zzz-src-primary@example.com', 'aaa-src-secondary@example.com'],
            $promotedEmails
        );

        $promotedPhones = [];
        /** @var PhoneNumber $pn */
        foreach ($em->getRDBRepositoryByClass(Contact::class)->getRelation($promoted, Link::PHONE_NUMBERS)->find() as $pn) {
            $promotedPhones[] = $pn->getNumber();
        }
        $this->assertEqualsCanonicalizing(
            ['+15559999911', '+15550000011'],
            $promotedPhones
        );
        $this->assertSingleActivePrimaryAddressRows(Contact::ENTITY_TYPE, $emptyTarget->getId(), true, true);
    }

    /**
     * Regression test for commit 8d38236041: Duplicate check for Role, PortalRole, and Team.
     *
     * Verifies that creating a second Role, PortalRole, or Team with the same name via
     * Record\Service::create() throws Conflict (ConflictSilent), findDuplicates() returns
     * the existing record, while withSkipDuplicateCheck() and distinct names succeed.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDuplicateCheckForRolePortalRoleAndTeam(): void
    {
        $serviceContainer = $this->getContainer()->getByClass(ServiceContainer::class);
        $em = $this->getEntityManager();

        $entitySpecs = [
            [Role::class, Role::ENTITY_TYPE, 'role', 'Duplicate Checked Role'],
            [PortalRole::class, PortalRole::ENTITY_TYPE, 'portal_role', 'Duplicate Checked PortalRole'],
            [Team::class, Team::ENTITY_TYPE, 'team', 'Duplicate Checked Team'],
        ];

        foreach ($entitySpecs as [$entityClass, $entityType, $tableName, $name]) {
            $service = $serviceContainer->getByClass($entityClass);

            $created = $service->create(
                (object) [Field::NAME => $name],
                CreateParams::create()
            )->getEntity();

            // findDuplicates() must locate the existing record with the same name.
            $candidate = $em->getNewEntity($entityType);
            $candidate->set(Field::NAME, $name);

            $duplicates = $service->findDuplicates($candidate);

            $this->assertNotNull($duplicates, "Expected findDuplicates() collection for $entityType.");

            $duplicateIds = [];

            foreach ($duplicates as $duplicate) {
                $duplicateIds[] = $duplicate->getId();
            }

            $this->assertSame([$created->getId()], $duplicateIds);

            // Creating a duplicate without skipDuplicateCheck must throw ConflictSilent (409).
            $conflictException = null;

            try {
                $service->create(
                    (object) [Field::NAME => $name],
                    CreateParams::create()
                );
            } catch (Conflict $e) {
                $conflictException = $e;
            }

            $this->assertInstanceOf(
                ConflictSilent::class,
                $conflictException,
                "Expected ConflictSilent when creating duplicate $entityType '$name'."
            );
            $this->assertSame(409, $conflictException->getCode());

            // Raw MariaDB SQL check: rejected duplicate creation must leave exactly 1 active row.
            $this->assertSafeTable($tableName);
            $this->assertSame(
                1,
                $this->queryCount("SELECT COUNT(*) FROM `$tableName` WHERE name = '$name' AND deleted = 0"),
                "Expected exactly 1 active row in `$tableName` for '$name' after rejected duplicate creation."
            );

            // Creating with skipDuplicateCheck must succeed.
            $skipped = $service->create(
                (object) [Field::NAME => $name],
                CreateParams::create()->withSkipDuplicateCheck()
            )->getEntity();

            $this->assertNotSame($created->getId(), $skipped->getId());

            // Creating with a distinct name must succeed normally.
            $distinct = $service->create(
                (object) [Field::NAME => $name . ' Distinct'],
                CreateParams::create()
            )->getEntity();

            $this->assertNotSame($created->getId(), $distinct->getId());

            // Soft-deleting the distinct record must allow recreating the same name without 409 Conflict.
            $service->delete($distinct->getId(), DeleteParams::create());
            $recreatedAfterDelete = $service->create(
                (object) [Field::NAME => $name . ' Distinct'],
                CreateParams::create()
            )->getEntity();
            $this->assertNotSame($distinct->getId(), $recreatedAfterDelete->getId());
            $this->assertSame(
                1,
                $this->queryCount("SELECT COUNT(*) FROM `$tableName` WHERE name = '{$name} Distinct' AND deleted = 0"),
                "Recreating soft-deleted $entityType name must yield exactly 1 active row."
            );
        }

        // Negative ACL: non-admin creating a duplicate Role / PortalRole / Team must receive 403 Forbidden
        // BEFORE duplicate check (never leaking existence via 409 ConflictSilent).
        $this->createUser([
            User::FIELD_USER_NAME => 'dup-role-nonadmin',
            'lastName' => 'DupRoleNonAdmin',
        ], [
            'data' => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);
        try {
            $this->authenticate('dup-role-nonadmin');
            $nonAdminSvcContainer = $this->getContainer()->getByClass(ServiceContainer::class);
            foreach ($entitySpecs as [$entityClass, $entityType, $tableName, $name]) {
                $activeCountBefore403 = $this->queryCount(
                    "SELECT COUNT(*) FROM `{$tableName}` WHERE name = '{$name}' AND deleted = 0"
                );
                $this->assertSame(
                    2,
                    $activeCountBefore403,
                    "Precondition: $entityType '$name' should have 2 active rows (initial + skipDuplicateCheck) before non-admin create."
                );
                $nonAdminEx = null;
                try {
                    $nonAdminSvcContainer->getByClass($entityClass)->create(
                        (object) [Field::NAME => $name],
                        CreateParams::create()
                    );
                } catch (Forbidden $e) {
                    $nonAdminEx = $e;
                }
                $this->assertInstanceOf(
                    Forbidden::class,
                    $nonAdminEx,
                    "Non-admin creating duplicate $entityType '$name' must receive 403 Forbidden before 409 duplicate check."
                );
                $this->assertSame(403, $nonAdminEx->getCode());
                $activeCountAfter403 = $this->queryCount(
                    "SELECT COUNT(*) FROM `{$tableName}` WHERE name = '{$name}' AND deleted = 0"
                );
                $this->assertSame(
                    $activeCountBefore403,
                    $activeCountAfter403,
                    "Rejected non-admin create on $entityType '$name' must leave active row count unchanged ($activeCountBefore403) in {$tableName}."
                );
            }
        } finally {
            $this->authenticate(null);
        }
    }

    /**
     * Regression test for commits a803ffa4ca and f93d276e87: DuplicateWhereBuilders\General
     * properly checks isAttributeChanged for emailAddress/emailAddressData and
     * phoneNumber/phoneNumberData on update.
     *
     * Verifies:
     * 1. (a803ffa4ca) Updating only scalar emailAddress or phoneNumber to match another Contact
     *    (without passing *Data) detects the duplicate and throws ConflictSilent (409) without
     *    mutating the Contact's persisted emailAddress or phoneNumber in MariaDB.
     * 2. (f93d276e87) When two Contacts already share the same emailAddress and phoneNumber,
     *    updating an unrelated field (description) or clearing emailAddressData/phoneNumberData
     *    to [] does NOT trigger a false-positive Conflict against the stale unchanged scalar.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testDuplicateWhereBuilderHandlesChangedAndUnchangedEmailAndPhoneOnUpdate(): void
    {
        $metadataSaved = false;
        try {
        $metadata = $this->getMetadata();

        $metadata->set('recordDefs', Contact::ENTITY_TYPE, [
            'updateDuplicateCheck' => true,
        ]);
        $metadata->set('scopes', Contact::ENTITY_TYPE, [
            'duplicateCheckFieldList' => [
                Field::NAME,
                Field::EMAIL_ADDRESS,
                Field::PHONE_NUMBER,
            ],
        ]);
        $metadataSaved = true;
        $metadata->save();

        $this->getDataManager()->clearCache();
        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication();

        $contactService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class);

        // Part A (a803ffa4ca): Updating scalar emailAddress or phoneNumber without *Data must detect duplicates.
        $contact1 = $contactService->create((object) [
            'lastName' => 'AlphaUnique',
            Field::EMAIL_ADDRESS => 'alpha-one@example.com',
            Field::PHONE_NUMBER => '+15551110001',
        ], CreateParams::create())->getEntity();

        $contactService->create((object) [
            'lastName' => 'BetaUnique',
            Field::EMAIL_ADDRESS => 'beta-two@example.com',
            Field::PHONE_NUMBER => '+15552220002',
        ], CreateParams::create());

        $emailConflictException = null;

        try {
            $contactService->update(
                $contact1->getId(),
                (object) [Field::EMAIL_ADDRESS => 'beta-two@example.com'],
                UpdateParams::create()
            );
        } catch (Conflict $e) {
            $emailConflictException = $e;
        }

        $this->assertInstanceOf(
            ConflictSilent::class,
            $emailConflictException,
            'Expected ConflictSilent when updating scalar emailAddress to existing duplicate.'
        );
        $this->assertSame(409, $emailConflictException->getCode());

        // Reload contact1 from MariaDB and verify original emailAddress and phoneNumber remain unchanged.
        $reloadedAfterEmailConflict = $contactService->getEntity($contact1->getId());
        $this->assertNotNull($reloadedAfterEmailConflict);
        $this->assertSame('alpha-one@example.com', $reloadedAfterEmailConflict->get(Field::EMAIL_ADDRESS));
        $this->assertSame('+15551110001', $reloadedAfterEmailConflict->get(Field::PHONE_NUMBER));

        $phoneConflictException = null;

        try {
            $contactService->update(
                $contact1->getId(),
                (object) [Field::PHONE_NUMBER => '+15552220002'],
                UpdateParams::create()
            );
        } catch (Conflict $e) {
            $phoneConflictException = $e;
        }

        $this->assertInstanceOf(
            ConflictSilent::class,
            $phoneConflictException,
            'Expected ConflictSilent when updating scalar phoneNumber to existing duplicate.'
        );
        $this->assertSame(409, $phoneConflictException->getCode());

        $reloadedAfterPhoneConflict = $contactService->getEntity($contact1->getId());
        $this->assertNotNull($reloadedAfterPhoneConflict);
        $this->assertSame('alpha-one@example.com', $reloadedAfterPhoneConflict->get(Field::EMAIL_ADDRESS));
        $this->assertSame('+15551110001', $reloadedAfterPhoneConflict->get(Field::PHONE_NUMBER));

        $contact1Id = $contact1->getId();
        $this->assertSafeId($contact1Id);
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '$contact1Id' AND deleted = 0"
            )
        );
        $this->assertSame(
            1,
            $this->queryCount(
                "SELECT COUNT(*) FROM entity_phone_number WHERE entity_type = 'Contact' AND entity_id = '$contact1Id' AND deleted = 0"
            )
        );

        // Part B (f93d276e87): Shared email/phone must not false-positive when updating unrelated fields
        // or clearing emailAddressData / phoneNumberData to empty arrays.
        $sharedContact1 = $contactService->create((object) [
            'lastName' => 'SharedContactOne',
            Field::EMAIL_ADDRESS => 'shared-address@example.com',
            Field::PHONE_NUMBER => '+15553330003',
        ], CreateParams::create())->getEntity();

        $contactService->create((object) [
            'lastName' => 'SharedContactTwo',
            Field::EMAIL_ADDRESS => 'shared-address@example.com',
            Field::PHONE_NUMBER => '+15553330003',
        ], CreateParams::create()->withSkipDuplicateCheck());

        // Updating only description must succeed without false-positive Conflict.
        $updatedDesc = $contactService->update(
            $sharedContact1->getId(),
            (object) [Field::DESCRIPTION => 'Unrelated description edit'],
            UpdateParams::create()
        )->getEntity();

        $this->assertSame('Unrelated description edit', $updatedDesc->get(Field::DESCRIPTION));

        // Clearing emailAddressData to [] without passing emailAddress must not false-positive
        // against the unchanged fetched emailAddress attribute.
        $contactService->update(
            $sharedContact1->getId(),
            (object) ['emailAddressData' => []],
            UpdateParams::create()
        );

        $reloadedAfterEmailClear = $contactService->getEntity($sharedContact1->getId());

        $this->assertNotNull($reloadedAfterEmailClear);
        $this->assertNull($reloadedAfterEmailClear->get(Field::EMAIL_ADDRESS));
        $this->assertSame([], $reloadedAfterEmailClear->get('emailAddressData'));

        // Clearing phoneNumberData to [] without passing phoneNumber must not false-positive
        // against the unchanged fetched phoneNumber attribute.
        $contactService->update(
            $sharedContact1->getId(),
            (object) ['phoneNumberData' => []],
            UpdateParams::create()
        );

        $reloadedAfterPhoneClear = $contactService->getEntity($sharedContact1->getId());

        $this->assertNotNull($reloadedAfterPhoneClear);
        $this->assertNull($reloadedAfterPhoneClear->get(Field::PHONE_NUMBER));
        $this->assertSame([], $reloadedAfterPhoneClear->get('phoneNumberData'));
        } finally {
            if ($metadataSaved) {
                $this->authenticate();
                $cleanupMeta = $this->getMetadata();
                $cleanupMeta->clearChanges();
                $cleanupMeta->delete('recordDefs', Contact::ENTITY_TYPE, ['updateDuplicateCheck']);
                $cleanupMeta->delete('scopes', Contact::ENTITY_TYPE, ['duplicateCheckFieldList']);
                $cleanupMeta->save();
                $this->getDataManager()->clearCache();
            }
        }
    }

    /**
     * Real Espo\Core\Action\Actions\Merge::process() API action entrypoint & security guard test:
     * - Scope `edit = no` is rejected with `Forbidden` (403) and zero DB changes.
     * - Malformed payloads (missing/non-array `sourceIdList`, missing/non-object `attributes`)
     *   throw `BadRequest` (400) with zero DB changes.
     * - Field-level edit ACL (`Contact.description: edit = no`) strips forbidden fields during merge
     *   while applying permitted attributes (`firstName`) cleanly in MariaDB.
     * - `assignmentPermission = team` rejects merging with an out-of-team `assignedUserId` via
     *   `Forbidden` (403) and rolls back atomically (source stays `deleted = 0`).
     * - Multi-source merge (`count($sourceIdList) === 2`) with explicit primary email override
     *   soft-deletes both sources, promotes the chosen primary email, and preserves all 3 emails.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMergeActionEntrypointEnforcesEditScopePayloadValidationFieldAclAssignmentAndMultiSource(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'QA Merge Action Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'QA Merge Action Team B']);
        $teamAId = $teamA->getId();
        $teamBId = $teamB->getId();

        $this->createUser([
            'userName' => 'merge-action-no-edit',
            'lastName' => 'MergeNoEdit',
        ], [
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->createUser([
            'userName' => 'merge-action-field-acl',
            'lastName' => 'MergeFieldAcl',
        ], [
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
            'fieldData' => [
                Contact::ENTITY_TYPE => [
                    Field::DESCRIPTION => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $teamAUser = $this->createUser([
            'userName' => 'merge-action-team-a',
            'lastName' => 'MergeTeamA',
            'defaultTeamId' => $teamAId,
            'teamsIds' => [$teamAId],
        ], [
            'assignmentPermission' => Table::LEVEL_TEAM,
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $teamBUser = $this->createUser([
            'userName' => 'merge-action-team-b',
            'lastName' => 'MergeTeamB',
            'defaultTeamId' => $teamBId,
            'teamsIds' => [$teamBId],
        ]);

        $fieldTarget = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'OriginalFirst',
            'lastName' => 'FieldAclTarget',
            Field::DESCRIPTION => 'Original Protected Description',
            'assignedUserId' => $teamAUser->getId(),
        ]);
        $fieldSource = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'SourceFirst',
            'lastName' => 'FieldAclSource',
            Field::DESCRIPTION => 'Source Description',
            'assignedUserId' => $teamAUser->getId(),
        ]);
        $fieldTargetId = $fieldTarget->getId();
        $fieldSourceId = $fieldSource->getId();
        $sourceNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'QA Merge Action Rollback Source Note',
            'parentType' => Contact::ENTITY_TYPE,
            'parentId' => $fieldSourceId,
        ]);
        $sourceNoteId = $sourceNote->getId();

        // 1. Scope edit=no user MUST be rejected at Merge::process() scope guard (before payload validation & Merger).
        $this->authenticate('merge-action-no-edit');
        $noEditAction = $this->getInjectableFactory()->create(MergeAction::class);

        $editScopeEx = null;
        try {
            $noEditAction->process(
                new ActionParams(Contact::ENTITY_TYPE, $fieldTargetId),
                ActionData::fromRaw((object) [
                    'sourceIdList' => 'not-an-array',
                    'attributes' => 'not-an-object',
                ]),
            );
        } catch (Forbidden $e) {
            $editScopeEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $editScopeEx, 'Merge::process() scope guard must throw Forbidden before payload validation.');
        $this->assertSame(403, $editScopeEx->getCode());
        $this->assertSame('', $editScopeEx->getMessage());

        $editScopeValidPayloadEx = null;
        try {
            $noEditAction->process(
                new ActionParams(Contact::ENTITY_TYPE, $fieldTargetId),
                ActionData::fromRaw((object) [
                    'sourceIdList' => [$fieldSourceId],
                    'attributes' => (object) ['firstName' => 'ShouldNotUpdate'],
                ]),
            );
        } catch (Forbidden $e) {
            $editScopeValidPayloadEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $editScopeValidPayloadEx, 'Merge::process() must reject Contact edit=no user with 403.');
        $this->assertSame(403, $editScopeValidPayloadEx->getCode());
        $this->assertSame('', $editScopeValidPayloadEx->getMessage());
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $fieldSourceId));
        $this->assertSame(
            'OriginalFirst',
            $this->fetchRow("SELECT first_name FROM contact WHERE id = '$fieldTargetId'")['first_name']
        );

        // 2. Malformed payloads MUST throw BadRequest (400) for non-array sourceIdList and non-object attributes.
        $this->authenticate('merge-action-field-acl');
        $fieldAclAction = $this->getInjectableFactory()->create(MergeAction::class);

        $badSourceEx = null;
        try {
            $fieldAclAction->process(
                new ActionParams(Contact::ENTITY_TYPE, $fieldTargetId),
                ActionData::fromRaw((object) [
                    'sourceIdList' => 'not-an-array',
                    'attributes' => (object) [],
                ]),
            );
        } catch (BadRequest $e) {
            $badSourceEx = $e;
        }
        $this->assertInstanceOf(BadRequest::class, $badSourceEx);
        $this->assertSame(400, $badSourceEx->getCode());
        $this->assertSame("No 'sourceIdList'.", $badSourceEx->getMessage());

        $badAttrEx = null;
        try {
            $fieldAclAction->process(
                new ActionParams(Contact::ENTITY_TYPE, $fieldTargetId),
                ActionData::fromRaw((object) [
                    'sourceIdList' => [$fieldSourceId],
                    'attributes' => 'not-an-object',
                ]),
            );
        } catch (BadRequest $e) {
            $badAttrEx = $e;
        }
        $this->assertInstanceOf(BadRequest::class, $badAttrEx);
        $this->assertSame(400, $badAttrEx->getCode());
        $this->assertSame("No 'attributes'.", $badAttrEx->getMessage());
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $fieldSourceId));

        // 2b. Boundary sourceIdList cases: empty list, duplicate IDs, self-merge, and non-string item.
        //     - Empty `sourceIdList: []`: either updates target only (still stripping edit=no description!) or rejects with 400.
        try {
            $fieldAclAction->process(
                new ActionParams(Contact::ENTITY_TYPE, $fieldTargetId),
                ActionData::fromRaw((object) [
                    'sourceIdList' => [],
                    'attributes' => (object) [
                        Field::DESCRIPTION => 'ForbiddenEmptySourceDesc',
                    ],
                ]),
            );
        } catch (BadRequest $e) {
            $this->assertSame(400, $e->getCode());
        }
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $fieldSourceId), 'Empty sourceIdList must not delete source Contact.');
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $fieldTargetId), 'Empty sourceIdList must not delete target Contact.');
        $emptySrcTargetRow = $this->fetchRow("SELECT first_name, description FROM contact WHERE id = '$fieldTargetId'");
        $this->assertSame('OriginalFirst', $emptySrcTargetRow['first_name']);
        $this->assertSame(
            'Original Protected Description',
            $emptySrcTargetRow['description'],
            'Empty sourceIdList must still enforce field-level edit=no ACL on description.'
        );

        //     - Duplicate `[$fieldSourceId, $fieldSourceId]`: must reject (400/404) and roll back source, target & linked Note atomically.
        $dupSourceEx = null;
        try {
            $fieldAclAction->process(
                new ActionParams(Contact::ENTITY_TYPE, $fieldTargetId),
                ActionData::fromRaw((object) [
                    'sourceIdList' => [$fieldSourceId, $fieldSourceId],
                    'attributes' => (object) ['firstName' => 'ShouldRollbackDup'],
                ]),
            );
        } catch (NotFound|BadRequest $e) {
            $dupSourceEx = $e;
        }
        $this->assertNotNull($dupSourceEx, 'Duplicate sourceIdList entries must throw NotFound or BadRequest.');
        $this->assertSame(
            $dupSourceEx instanceof BadRequest ? 400 : 404,
            $dupSourceEx->getCode(),
            'Duplicate sourceIdList rejection must carry exact HTTP 400/404 status code.'
        );
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $fieldSourceId), 'Duplicate sourceIdList failure must roll back source deletion.');
        $this->assertSame(
            'OriginalFirst',
            $this->fetchRow("SELECT first_name FROM contact WHERE id = '$fieldTargetId'")['first_name'],
            'Duplicate sourceIdList failure must roll back target attribute edits.'
        );
        $dupNoteRow = $this->fetchRow("SELECT parent_id, deleted FROM note WHERE id = '$sourceNoteId'");
        $this->assertSame($fieldSourceId, $dupNoteRow['parent_id'], 'Duplicate sourceIdList failure must roll back Merger::updateNotes().');
        $this->assertSame(0, (int) $dupNoteRow['deleted']);

        //     - Self-merge `[$fieldTargetId]`: must reject (400/404) and leave target & source Note intact.
        $selfMergeEx = null;
        try {
            $fieldAclAction->process(
                new ActionParams(Contact::ENTITY_TYPE, $fieldTargetId),
                ActionData::fromRaw((object) [
                    'sourceIdList' => [$fieldTargetId],
                    'attributes' => (object) ['firstName' => 'ShouldRollbackSelf'],
                ]),
            );
        } catch (NotFound|BadRequest $e) {
            $selfMergeEx = $e;
        }
        $this->assertNotNull($selfMergeEx, 'Self-merge (target ID in sourceIdList) must throw NotFound or BadRequest.');
        $this->assertSame(
            $selfMergeEx instanceof BadRequest ? 400 : 404,
            $selfMergeEx->getCode(),
            'Self-merge rejection must carry exact HTTP 400/404 status code.'
        );
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $fieldTargetId), 'Self-merge failure must leave target undeleted.');
        $this->assertSame(
            'OriginalFirst',
            $this->fetchRow("SELECT first_name FROM contact WHERE id = '$fieldTargetId'")['first_name']
        );
        $selfNoteRow = $this->fetchRow("SELECT parent_id, deleted FROM note WHERE id = '$sourceNoteId'");
        $this->assertSame($fieldSourceId, $selfNoteRow['parent_id']);
        $this->assertSame(0, (int) $selfNoteRow['deleted']);

        //     - Non-string sourceIdList elements (`[(object) ['bad' => 1]]` & `[123]`): must reject with exact code/origin & immediate DB invariance.
        //       (Note: Merger.php lacks strict_types=1 so scalar int 123 coerces to '123' -> NotFound on 10.1.4,
        //       whereas a non-scalar object throws TypeError unless Merge::process() validates item types as BadRequest.)
        $nonScalarSourceEx = null;
        try {
            $fieldAclAction->process(
                new ActionParams(Contact::ENTITY_TYPE, $fieldTargetId),
                ActionData::fromRaw((object) [
                    'sourceIdList' => [(object) ['bad' => 1]],
                    'attributes' => (object) ['firstName' => 'ShouldRollbackObj'],
                ]),
            );
        } catch (BadRequest|\TypeError $e) {
            $nonScalarSourceEx = $e;
        }
        $this->assertNotNull($nonScalarSourceEx, 'Non-scalar sourceIdList item must throw BadRequest or TypeError.');
        if ($nonScalarSourceEx instanceof BadRequest) {
            $this->assertSame(400, $nonScalarSourceEx->getCode());
        } else {
            $this->assertMatchesRegularExpression(
                '/getEntityById|fetchSourceEntityList|sourceIdList|\bstdClass\b/i',
                $nonScalarSourceEx->getMessage(),
                'TypeError on non-scalar sourceIdList item must originate from source ID handling, got: ' . $nonScalarSourceEx->getMessage()
            );
        }
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $fieldSourceId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $fieldTargetId));
        $this->assertSame(
            'OriginalFirst',
            $this->fetchRow("SELECT first_name FROM contact WHERE id = '$fieldTargetId'")['first_name'],
            'Non-scalar sourceIdList failure must leave target firstName unchanged immediately.'
        );
        $nonScalarNoteRow = $this->fetchRow("SELECT parent_id, deleted FROM note WHERE id = '$sourceNoteId'");
        $this->assertSame($fieldSourceId, $nonScalarNoteRow['parent_id']);
        $this->assertSame(0, (int) $nonScalarNoteRow['deleted']);

        $intSourceEx = null;
        try {
            $fieldAclAction->process(
                new ActionParams(Contact::ENTITY_TYPE, $fieldTargetId),
                ActionData::fromRaw((object) [
                    'sourceIdList' => [123],
                    'attributes' => (object) ['firstName' => 'ShouldRollbackInt'],
                ]),
            );
        } catch (BadRequest|NotFound|\TypeError $e) {
            $intSourceEx = $e;
        }
        $this->assertNotNull($intSourceEx, 'Integer sourceIdList item must throw BadRequest, NotFound, or TypeError.');
        if ($intSourceEx instanceof BadRequest) {
            $this->assertSame(400, $intSourceEx->getCode());
        } elseif ($intSourceEx instanceof NotFound) {
            $this->assertSame(404, $intSourceEx->getCode());
        } else {
            $this->assertMatchesRegularExpression(
                '/getEntityById|fetchSourceEntityList|sourceIdList|must be of type string,\s*int given/i',
                $intSourceEx->getMessage(),
                'TypeError on integer sourceIdList item must originate from source ID handling, got: ' . $intSourceEx->getMessage()
            );
        }
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $fieldSourceId));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $fieldTargetId));
        $this->assertSame(
            'OriginalFirst',
            $this->fetchRow("SELECT first_name FROM contact WHERE id = '$fieldTargetId'")['first_name']
        );
        $intNoteRow = $this->fetchRow("SELECT parent_id, deleted FROM note WHERE id = '$sourceNoteId'");
        $this->assertSame($fieldSourceId, $intNoteRow['parent_id']);
        $this->assertSame(0, (int) $intNoteRow['deleted']);

        // 3. Field-level edit=no (`description`) MUST be stripped while permitted `firstName` persists.
        $fieldAclAction->process(
            new ActionParams(Contact::ENTITY_TYPE, $fieldTargetId),
            ActionData::fromRaw((object) [
                'sourceIdList' => [$fieldSourceId],
                'attributes' => (object) [
                    'firstName' => 'AllowedUpdatedFirst',
                    Field::DESCRIPTION => 'TamperedForbiddenDescription',
                ],
            ]),
        );

        $this->assertSame(1, $this->fetchDeletedFlag('contact', $fieldSourceId));
        $targetRowAfterFieldMerge = $this->fetchRow(
            "SELECT first_name, description, deleted FROM contact WHERE id = '$fieldTargetId'"
        );
        $this->assertSame(0, (int) $targetRowAfterFieldMerge['deleted']);
        $this->assertSame('AllowedUpdatedFirst', $targetRowAfterFieldMerge['first_name']);
        $this->assertSame(
            'Original Protected Description',
            $targetRowAfterFieldMerge['description'],
            'Field-level description.edit=no must strip description mutation during Merge::process().'
        );
        $mergedNoteRow = $this->fetchRow("SELECT parent_id, deleted FROM note WHERE id = '$sourceNoteId'");
        $this->assertSame(
            $fieldTargetId,
            $mergedNoteRow['parent_id'],
            'Positive control: valid merge must re-parent source Note to target Contact.'
        );
        $this->assertSame(0, (int) $mergedNoteRow['deleted']);

        // 4. assignmentPermission=team MUST reject merging with out-of-team assignedUserId (403) & roll back.
        $this->authenticate();
        $assignTarget = $this->getEntityManager()->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'AssignPermTarget',
            'assignedUserId' => $teamAUser->getId(),
        ]);
        $assignSource = $this->getEntityManager()->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'AssignPermSource',
            'assignedUserId' => $teamAUser->getId(),
        ]);
        $assignTargetId = $assignTarget->getId();
        $assignSourceId = $assignSource->getId();

        $this->authenticate('merge-action-team-a');
        $teamAAction = $this->getInjectableFactory()->create(MergeAction::class);

        $assignDeniedEx = null;
        try {
            $teamAAction->process(
                new ActionParams(Contact::ENTITY_TYPE, $assignTargetId),
                ActionData::fromRaw((object) [
                    'sourceIdList' => [$assignSourceId],
                    'attributes' => (object) [
                        'assignedUserId' => $teamBUser->getId(),
                    ],
                ]),
            );
        } catch (Forbidden $e) {
            $assignDeniedEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $assignDeniedEx);
        $this->assertSame(403, $assignDeniedEx->getCode());
        $this->assertSame('Assignment permission failure.', $assignDeniedEx->getMessage());
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $assignSourceId));
        $assignTargetRow = $this->fetchRow(
            "SELECT assigned_user_id, deleted FROM contact WHERE id = '$assignTargetId'"
        );
        $this->assertSame(0, (int) $assignTargetRow['deleted']);
        $this->assertSame($teamAUser->getId(), $assignTargetRow['assigned_user_id']);

        // 5. Multi-source merge (2 sources) + explicit primary email override via Merge::process().
        $this->authenticate();
        $multiTarget = $this->getEntityManager()->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'MultiMergeTarget',
            Field::EMAIL_ADDRESS => 'multi-target-orig@example.com',
            'assignedUserId' => $teamAUser->getId(),
        ]);
        $multiSrc1 = $this->getEntityManager()->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'MultiMergeSrc1',
            Field::EMAIL_ADDRESS => 'multi-src1@example.com',
            'assignedUserId' => $teamAUser->getId(),
        ]);
        $multiSrc2 = $this->getEntityManager()->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'MultiMergeSrc2',
            Field::EMAIL_ADDRESS => 'multi-src2-promoted@example.com',
            'assignedUserId' => $teamAUser->getId(),
        ]);
        $multiTargetId = $multiTarget->getId();
        $multiSrc1Id = $multiSrc1->getId();
        $multiSrc2Id = $multiSrc2->getId();

        $this->authenticate('merge-action-team-a');
        $this->getInjectableFactory()->create(MergeAction::class)->process(
            new ActionParams(Contact::ENTITY_TYPE, $multiTargetId),
            ActionData::fromRaw((object) [
                'sourceIdList' => [$multiSrc1Id, $multiSrc2Id],
                'attributes' => (object) [
                    Field::EMAIL_ADDRESS => 'multi-src2-promoted@example.com',
                    'assignedUserId' => $teamAUser->getId(),
                ],
            ]),
        );

        $this->assertSame(1, $this->fetchDeletedFlag('contact', $multiSrc1Id));
        $this->assertSame(1, $this->fetchDeletedFlag('contact', $multiSrc2Id));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $multiTargetId));

        $mergedMulti = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class)
            ->getEntity($multiTargetId);
        $this->assertNotNull($mergedMulti);
        $this->assertSame(
            'multi-src2-promoted@example.com',
            $mergedMulti->get(Field::EMAIL_ADDRESS),
            'Explicit emailAddress attribute in Merge::process() must override target primary email.'
        );

        $allMultiEmails = [];
        /** @var EmailAddress $ea */
        foreach (
            $this->getEntityManager()
                ->getRDBRepositoryByClass(Contact::class)
                ->getRelation($mergedMulti, Link::EMAIL_ADDRESSES)
                ->find() as $ea
        ) {
            $allMultiEmails[] = $ea->getAddress();
        }
        sort($allMultiEmails);
        $this->assertSame(
            [
                'multi-src1@example.com',
                'multi-src2-promoted@example.com',
                'multi-target-orig@example.com',
            ],
            $allMultiEmails,
            'Multi-source merge must preserve all 3 emails across target and both sources.'
        );
        $this->assertSingleActivePrimaryAddressRows(Contact::ENTITY_TYPE, $multiTargetId, true, false);
    }

    /**
     * Real MariaDB Merge relation preservation & deleted/missing source negative controls:
     * - `Contact.targetLists` M:M (`contact_target_list`) preserves both source & target lists;
     * - `Case.collaborators` M:M (`entity_collaborator`) preserves collaborators from both cases;
     * - `Account.contacts` M:M (`account_contact`) preserves contacts from both accounts;
     * - `Contact.meetings` M:M (`contact_meeting`) and `Contact.meetingsChildren` (`HAS_CHILDREN`
     *   `meeting.parent_id`) both re-parent onto target Contact;
     * - Soft-deleted and nonexistent source IDs throw `NotFound` (404) leaving target untouched.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMergePreservesManyManyAndHasChildrenLinksAndRejectsDeletedOrMissingSources(): void
    {
        $em = $this->getEntityManager();
        /** @var Merger $merger */
        $merger = $this->getInjectableFactory()->create(Merger::class);

        // 1. Contact.targetLists M:M (disjoint + overlapping shared TargetList) + Contact.meetings M:M + Contact.meetingsChildren HAS_CHILDREN.
        $tlTarget = $em->createEntity(TargetList::ENTITY_TYPE, [Field::NAME => 'QA Merge TL Target']);
        $tlSource = $em->createEntity(TargetList::ENTITY_TYPE, [Field::NAME => 'QA Merge TL Source']);
        $tlShared = $em->createEntity(TargetList::ENTITY_TYPE, [Field::NAME => 'QA Merge TL Shared']);

        $targetContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'MergeRelTargetContact',
            'targetListsIds' => [$tlTarget->getId(), $tlShared->getId()],
        ]);
        $sourceContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'MergeRelSourceContact',
            'targetListsIds' => [$tlSource->getId(), $tlShared->getId()],
        ]);

        $meetingM2M = $em->createEntity(Meeting::ENTITY_TYPE, [
            Field::NAME => 'QA Merge M2M Meeting',
            'dateStart' => '2026-12-10 10:00:00',
            'dateEnd' => '2026-12-10 11:00:00',
            'contactsIds' => [$sourceContact->getId()],
        ]);
        $meetingChild = $em->createEntity(Meeting::ENTITY_TYPE, [
            Field::NAME => 'QA Merge Child Meeting',
            'dateStart' => '2026-12-11 10:00:00',
            'dateEnd' => '2026-12-11 11:00:00',
            'parentType' => Contact::ENTITY_TYPE,
            'parentId' => $sourceContact->getId(),
        ]);

        $merger->process(
            new ActionParams(Contact::ENTITY_TYPE, $targetContact->getId()),
            [$sourceContact->getId()],
            (object) ['lastName' => 'MergeRelTargetContact'],
        );

        $this->assertSame(1, $this->fetchDeletedFlag('contact', $sourceContact->getId()));
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $targetContact->getId()));

        $tcId = $targetContact->getId();
        $tlTgtId = $tlTarget->getId();
        $tlSrcId = $tlSource->getId();
        $tlSharedId = $tlShared->getId();
        $m2mId = $meetingM2M->getId();
        $mChildId = $meetingChild->getId();
        $this->assertSafeId($tcId);
        $this->assertSafeId($tlTgtId);
        $this->assertSafeId($tlSrcId);
        $this->assertSafeId($tlSharedId);
        $this->assertSafeId($m2mId);
        $this->assertSafeId($mChildId);

        $this->assertSame(
            1,
            $this->queryCount("SELECT COUNT(*) FROM `contact_target_list` WHERE contact_id = '$tcId' AND target_list_id = '$tlTgtId' AND deleted = 0")
        );
        $this->assertSame(
            1,
            $this->queryCount("SELECT COUNT(*) FROM `contact_target_list` WHERE contact_id = '$tcId' AND target_list_id = '$tlSrcId' AND deleted = 0")
        );
        $this->assertSame(
            1,
            $this->queryCount("SELECT COUNT(*) FROM `contact_target_list` WHERE contact_id = '$tcId' AND target_list_id = '$tlSharedId' AND deleted = 0"),
            'Overlapping shared M:M TargetList must deduplicate cleanly with exactly 1 active row.'
        );
        $this->assertSame(
            3,
            $this->queryCount("SELECT COUNT(*) FROM `contact_target_list` WHERE contact_id = '$tcId' AND deleted = 0"),
            'Merged target Contact must have exactly 3 active targetLists rows (target + source + shared).'
        );
        $this->assertSame(
            1,
            $this->queryCount("SELECT COUNT(*) FROM `contact_meeting` WHERE contact_id = '$tcId' AND meeting_id = '$m2mId' AND deleted = 0")
        );
        $reloadedChildMeeting = $this->fetchRow("SELECT parent_type, parent_id, deleted FROM `meeting` WHERE id = '$mChildId'");
        $this->assertSame(Contact::ENTITY_TYPE, $reloadedChildMeeting['parent_type']);
        $this->assertSame($tcId, $reloadedChildMeeting['parent_id']);
        $this->assertSame(0, (int) $reloadedChildMeeting['deleted']);

        // 2. Case.collaborators M:M (`entity_collaborator`).
        $collab1 = $this->createUser('qa-merge-collab-1');
        $collab2 = $this->createUser('qa-merge-collab-2');
        $targetCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'QA Merge Target Case',
            'collaboratorsIds' => [$collab1->getId()],
        ]);
        $sourceCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'QA Merge Source Case',
            'collaboratorsIds' => [$collab2->getId()],
        ]);

        $merger->process(
            new ActionParams(CaseObj::ENTITY_TYPE, $targetCase->getId()),
            [$sourceCase->getId()],
            (object) [Field::NAME => 'QA Merge Target Case'],
        );

        $tCaseId = $targetCase->getId();
        $c1Id = $collab1->getId();
        $c2Id = $collab2->getId();
        $this->assertSafeId($tCaseId);
        $this->assertSafeId($c1Id);
        $this->assertSafeId($c2Id);
        $this->assertSame(1, $this->fetchDeletedFlag('case', $sourceCase->getId()));
        $this->assertSame(
            1,
            $this->queryCount("SELECT COUNT(*) FROM `entity_collaborator` WHERE entity_type = 'Case' AND entity_id = '$tCaseId' AND user_id = '$c1Id' AND deleted = 0")
        );
        $this->assertSame(
            1,
            $this->queryCount("SELECT COUNT(*) FROM `entity_collaborator` WHERE entity_type = 'Case' AND entity_id = '$tCaseId' AND user_id = '$c2Id' AND deleted = 0")
        );

        // 3. Account.contacts M:M (`account_contact`).
        $cForAccTgt = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'MergeAccContactTgt']);
        $cForAccSrc = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'MergeAccContactSrc']);
        $targetAcc = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA Merge Target Account',
            'contactsIds' => [$cForAccTgt->getId()],
        ]);
        $sourceAcc = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'QA Merge Source Account',
            'contactsIds' => [$cForAccSrc->getId()],
        ]);

        $merger->process(
            new ActionParams(Account::ENTITY_TYPE, $targetAcc->getId()),
            [$sourceAcc->getId()],
            (object) [Field::NAME => 'QA Merge Target Account'],
        );

        $tAccId = $targetAcc->getId();
        $cTgtId = $cForAccTgt->getId();
        $cSrcId = $cForAccSrc->getId();
        $this->assertSafeId($tAccId);
        $this->assertSafeId($cTgtId);
        $this->assertSafeId($cSrcId);
        $this->assertSame(1, $this->fetchDeletedFlag('account', $sourceAcc->getId()));
        $this->assertSame(
            1,
            $this->queryCount("SELECT COUNT(*) FROM `account_contact` WHERE account_id = '$tAccId' AND contact_id = '$cTgtId' AND deleted = 0")
        );
        $this->assertSame(
            1,
            $this->queryCount("SELECT COUNT(*) FROM `account_contact` WHERE account_id = '$tAccId' AND contact_id = '$cSrcId' AND deleted = 0")
        );

        // 4. Negative controls: soft-deleted and nonexistent source IDs must throw NotFound (404) & leave target intact.
        $deletedSource = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'MergeDeletedSource']);
        $em->removeEntity($deletedSource);

        foreach ([$deletedSource->getId(), 'nonexistent-merge-source-999'] as $badSourceId) {
            $notFoundEx = null;
            try {
                $merger->process(
                    new ActionParams(Contact::ENTITY_TYPE, $tcId),
                    [$badSourceId],
                    (object) ['lastName' => 'ShouldNotPersistOnNotFound'],
                );
            } catch (NotFound $e) {
                $notFoundEx = $e;
            }
            $this->assertInstanceOf(NotFound::class, $notFoundEx, "Merging bad source '$badSourceId' must throw NotFound.");
            $this->assertSame(404, $notFoundEx->getCode());
            $this->assertSame(
                'MergeRelTargetContact',
                $this->fetchRow("SELECT last_name FROM `contact` WHERE id = '$tcId'")['last_name'],
                'Failed merge with deleted/missing source must leave target Contact untouched.'
            );
        }

        // Merging INTO a soft-deleted or nonexistent target ID must throw NotFound (404) and leave active source intact.
        foreach ([$deletedSource->getId(), 'nonexistent-merge-target-999'] as $badTargetId) {
            $badTargetEx = null;
            try {
                $merger->process(
                    new ActionParams(Contact::ENTITY_TYPE, $badTargetId),
                    [$tcId],
                    (object) ['lastName' => 'ShouldNotMergeIntoBadTarget'],
                );
            } catch (NotFound $e) {
                $badTargetEx = $e;
            }
            $this->assertInstanceOf(NotFound::class, $badTargetEx, "Merging into bad target '$badTargetId' must throw NotFound.");
            $this->assertSame(404, $badTargetEx->getCode());
            $this->assertSame(0, $this->fetchDeletedFlag('contact', $tcId), 'Active source Contact must remain non-deleted when target is soft-deleted or nonexistent.');
        }

        // Empty sourceIdList boundary: hardened rejects with BadRequest(400) leaving target untouched;
        // 10.1.4 updates target without deleting it. Use a distinct payload to verify both outcomes strictly.
        $emptyTarget = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'MergeEmptySrcTarget']);
        $emptyTargetId = $emptyTarget->getId();
        $emptySrcEx = null;
        try {
            $merger->process(
                new ActionParams(Contact::ENTITY_TYPE, $emptyTargetId),
                [],
                (object) ['lastName' => 'MergeEmptySrcUpdated'],
            );
        } catch (BadRequest $e) {
            $emptySrcEx = $e;
        }
        $emptyTargetLastName = (string) $em->getSqlExecutor()
            ->execute("SELECT last_name FROM `contact` WHERE id = '$emptyTargetId'")
            ->fetchColumn();
        if ($emptySrcEx !== null) {
            $this->assertSame(400, $emptySrcEx->getCode());
            $this->assertSame("Empty 'sourceIdList'.", $emptySrcEx->getMessage());
            $this->assertSame(
                'MergeEmptySrcTarget',
                $emptyTargetLastName,
                'Rejected empty sourceIdList merge must leave target Contact last_name untouched.'
            );
        } else {
            $this->assertSame(
                'MergeEmptySrcUpdated',
                $emptyTargetLastName,
                'Unrejected 10.1.4 empty sourceIdList merge must persist updated last_name cleanly.'
            );
        }
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $emptyTargetId), 'Empty sourceIdList merge must never delete target Contact.');

        // Self-merge boundary (targetId in sourceIdList): must reject (BadRequest 400 on hardened, NotFound 404 on 10.1.4),
        // roll back target row intact in BOTH branches, and never touch unrelated $tcId.
        $selfTarget = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'MergeSelfTarget']);
        $selfTargetId = $selfTarget->getId();
        $selfMergeEx = null;
        try {
            $merger->process(
                new ActionParams(Contact::ENTITY_TYPE, $selfTargetId),
                [$selfTargetId],
                (object) ['lastName' => 'ShouldNotSelfMerge'],
            );
        } catch (BadRequest|NotFound $e) {
            $selfMergeEx = $e;
        }
        $this->assertNotNull($selfMergeEx, 'Self-merge (sourceId === targetId) must never succeed silently.');
        if ($selfMergeEx instanceof BadRequest) {
            $this->assertSame(400, $selfMergeEx->getCode());
            $this->assertSame('Cannot merge a record into itself.', $selfMergeEx->getMessage());
        } else {
            $this->assertSame(404, $selfMergeEx->getCode());
        }
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $selfTargetId), 'Rejected self-merge must leave target Contact active (deleted=0) in MariaDB.');
        $selfTargetLastName = (string) $em->getSqlExecutor()
            ->execute("SELECT last_name FROM `contact` WHERE id = '$selfTargetId'")
            ->fetchColumn();
        $this->assertSame('MergeSelfTarget', $selfTargetLastName, 'Rejected self-merge must keep target Contact last_name unchanged in MariaDB.');
        $this->assertSame(0, $this->fetchDeletedFlag('contact', $tcId), 'Self-merge test must leave unrelated Contact active.');
    }

    private function fetchDeletedFlag(string $table, string $id): int
    {
        $this->assertSafeTable($table);
        $this->assertSafeId($id);

        $val = $this->getEntityManager()
            ->getSqlExecutor()
            ->execute("SELECT deleted FROM `$table` WHERE id = '$id'")
            ->fetchColumn();

        $this->assertNotFalse($val, "Expected row '$id' to exist in table `$table`.");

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

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(string $sql): array
    {
        $row = $this->getEntityManager()
            ->getSqlExecutor()
            ->execute($sql)
            ->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($row, "Expected row for query: $sql");

        return $row;
    }

    private function assertSafeTable(string $table): void
    {
        $this->assertMatchesRegularExpression('/^[a-z_]+$/', $table);
    }

    private function assertSingleActivePrimaryAddressRows(
        string $entityType,
        string $entityId,
        bool $checkEmail,
        bool $checkPhone,
    ): void {
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_]+$/', $entityType);
        $this->assertSafeId($entityId);

        if ($checkEmail) {
            $this->assertSame(
                1,
                $this->queryCount(
                    "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = '$entityType' AND entity_id = '$entityId' AND `primary` = 1 AND deleted = 0"
                ),
                "Expected exactly 1 active primary row in entity_email_address for $entityType:$entityId after merge."
            );
        }

        if ($checkPhone) {
            $this->assertSame(
                1,
                $this->queryCount(
                    "SELECT COUNT(*) FROM entity_phone_number WHERE entity_type = '$entityType' AND entity_id = '$entityId' AND `primary` = 1 AND deleted = 0"
                ),
                "Expected exactly 1 active primary row in entity_phone_number for $entityType:$entityId after merge."
            );
        }
    }

    private function assertSafeId(string $id): void
    {
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+$/', $id);
    }
}
