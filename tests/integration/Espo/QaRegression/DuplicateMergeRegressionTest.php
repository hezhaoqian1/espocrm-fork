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
use Espo\Core\Action\Actions\Merge\Merger;
use Espo\Core\Action\Params as ActionParams;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\ConflictSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Entities\EmailAddress;
use Espo\Entities\PhoneNumber;
use Espo\Entities\PortalRole;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Modules\Crm\Entities\Contact;
use Espo\ORM\Query\Part\Order;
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
    }

    /**
     * Negative ACL & transaction rollback tests for Merger::process():
     * 1. Non-admin without edit access on target gets Forbidden; both source and target remain intact.
     * 2. Non-admin owning target + one source but lacking delete/edit on another source gets Forbidden;
     *    the transaction rolls back so neither source is deleted and target fields/emails stay untouched.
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

        $this->authenticate('merge-limited');

        $merger = $this->getInjectableFactory()->create(Merger::class);

        // 1. Unauthorized target edit must throw Forbidden and leave DB intact.
        $targetDenied = false;

        try {
            $merger->process(
                params: new ActionParams(Contact::ENTITY_TYPE, $adminTarget->getId()),
                sourceIdList: [$adminSource->getId()],
                data: (object) [Field::DESCRIPTION => 'Tampered Admin Target'],
            );
        } catch (Forbidden) {
            $targetDenied = true;
        }

        $this->assertTrue($targetDenied, 'Expected Forbidden when non-admin merges into an uneditable target.');

        // 2. Editable own target + mixed [ownSource, uneditable adminSource] must fail atomically.
        $sourceDenied = false;

        try {
            $merger->process(
                params: new ActionParams(Contact::ENTITY_TYPE, $ownTarget->getId()),
                sourceIdList: [$ownSource->getId(), $adminSource->getId()],
                data: (object) [Field::DESCRIPTION => 'Should Roll Back'],
            );
        } catch (Forbidden) {
            $sourceDenied = true;
        }

        $this->assertTrue($sourceDenied, 'Expected Forbidden when any source record lacks edit/delete access.');

        // Verify zero side effects persisted after both rejected merges.
        $em = $this->getEntityManager();
        $reloadedAdminTarget = $em->getRDBRepositoryByClass(Contact::class)->getById($adminTarget->getId());
        $reloadedAdminSource = $em->getRDBRepositoryByClass(Contact::class)->getById($adminSource->getId());
        $reloadedOwnTarget = $em->getRDBRepositoryByClass(Contact::class)->getById($ownTarget->getId());
        $reloadedOwnSource = $em->getRDBRepositoryByClass(Contact::class)->getById($ownSource->getId());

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
            [Role::class, Role::ENTITY_TYPE, 'Duplicate Checked Role'],
            [PortalRole::class, PortalRole::ENTITY_TYPE, 'Duplicate Checked PortalRole'],
            [Team::class, Team::ENTITY_TYPE, 'Duplicate Checked Team'],
        ];

        foreach ($entitySpecs as [$entityClass, $entityType, $name]) {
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

            // Creating a duplicate without skipDuplicateCheck must throw Conflict.
            $conflictThrown = false;

            try {
                $service->create(
                    (object) [Field::NAME => $name],
                    CreateParams::create()
                );
            } catch (Conflict $e) {
                $this->assertInstanceOf(ConflictSilent::class, $e);
                $conflictThrown = true;
            }

            $this->assertTrue($conflictThrown, "Expected Conflict when creating duplicate $entityType '$name'.");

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
        }
    }

    /**
     * Regression test for commits a803ffa4ca and f93d276e87: DuplicateWhereBuilders\General
     * properly checks isAttributeChanged for emailAddress/emailAddressData and
     * phoneNumber/phoneNumberData on update.
     *
     * Verifies:
     * 1. (a803ffa4ca) Updating only scalar emailAddress or phoneNumber to match another Contact
     *    (without passing *Data) detects the duplicate and throws Conflict.
     * 2. (f93d276e87) When two Contacts already share the same emailAddress and phoneNumber,
     *    updating an unrelated field (description) or clearing emailAddressData/phoneNumberData
     *    to [] does NOT trigger a false-positive Conflict against the stale unchanged scalar.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDuplicateWhereBuilderHandlesChangedAndUnchangedEmailAndPhoneOnUpdate(): void
    {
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

        $emailConflict = false;

        try {
            $contactService->update(
                $contact1->getId(),
                (object) [Field::EMAIL_ADDRESS => 'beta-two@example.com'],
                UpdateParams::create()
            );
        } catch (Conflict $e) {
            $this->assertInstanceOf(ConflictSilent::class, $e);
            $emailConflict = true;
        }

        $this->assertTrue($emailConflict, 'Expected Conflict when updating scalar emailAddress to existing duplicate.');

        $phoneConflict = false;

        try {
            $contactService->update(
                $contact1->getId(),
                (object) [Field::PHONE_NUMBER => '+15552220002'],
                UpdateParams::create()
            );
        } catch (Conflict $e) {
            $this->assertInstanceOf(ConflictSilent::class, $e);
            $phoneConflict = true;
        }

        $this->assertTrue($phoneConflict, 'Expected Conflict when updating scalar phoneNumber to existing duplicate.');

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
    }
}
