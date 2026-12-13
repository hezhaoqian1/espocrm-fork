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

namespace tests\integration\Espo\Account;

use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Entities\PortalRole;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\ORM\Name\Attribute;
use tests\integration\Core\BaseTestCase;

/**
 * Real-MariaDB ORM regression tests for Wave #204:
 * - Contact\Accounts real-ORM accountName=null soft-deleted accountId handling (QA [23:46] HIGH-1 & MEDIUM-4)
 * - PortalRole\BeforeDelete blocking deletion of PortalRole assigned directly to portal Users (QA [23:46] HIGH-2)
 */
class ContactPrimaryAccountHardeningTest extends BaseTestCase
{
    public function testContactPrimaryAccountHandlesNullAccountNameAndPreservesOriginalPrimaryInRealOrm(): void
    {
        $em = $this->getEntityManager();
        $contactService = $this->getContainer()->getByClass(ServiceContainer::class)->get(Contact::ENTITY_TYPE);

        $acc1 = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Wave204 Primary A1']);
        $acc2 = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Wave204 Primary A2']);
        $accDel = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Wave204 Soft Deleted']);
        $em->removeEntity($accDel);

        // Contact linked to [acc1, acc2] with primary acc2.
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Wave204 Contact',
            'accountsIds' => [$acc1->getId(), $acc2->getId()],
            Contact::ATTR_ACCOUNT_ID => $acc2->getId(),
        ]);

        // 1a. API PUT {"accountId": "<softDeleted>", "accountName": null} is rejected with Forbidden by LinkCheck.
        $forbiddenThrown = false;
        try {
            $contactService->update(
                $contact->getId(),
                (object) [
                    Contact::ATTR_ACCOUNT_ID => $accDel->getId(),
                    'accountName' => null,
                ],
                UpdateParams::create()
            );
        } catch (Forbidden) {
            $forbiddenThrown = true;
        }
        $this->assertTrue($forbiddenThrown, 'API PUT with soft-deleted accountId must be rejected by LinkCheck.');

        // 1b. Direct ORM saveEntity with {"accountId": "<softDeleted>", "accountName": null} WITHOUT changing
        //     accountsIds exercises Contact\Accounts::setPrimary() & afterSave() directly against real RDBRelations:
        //     must reject accDel, keep original primary acc2 (NOT acc1), and keep acc2 related.
        $loadedContact = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertNotNull($loadedContact);
        $loadedContact->set(Contact::ATTR_ACCOUNT_ID, $accDel->getId());
        $loadedContact->set('accountName', null);
        $em->saveEntity($loadedContact);

        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertNotNull($reloaded);
        $this->assertSame(
            $acc2->getId(),
            $reloaded->get(Contact::ATTR_ACCOUNT_ID),
            'Real ORM: passing soft-deleted accountId with accountName=null must preserve original active primary A2.'
        );

        $relCountA2 = $em->getRDBRepository(Contact::RELATIONSHIP_ACCOUNT_CONTACT)
            ->where([
                'contactId' => $contact->getId(),
                'accountId' => $acc2->getId(),
                Attribute::DELETED => false,
            ])
            ->count();
        $this->assertSame(1, $relCountA2, 'Real ORM: original active primary A2 account_contact row must remain intact.');

        // 2. Contact linked to an Account BEFORE that Account is soft-deleted (leaving account_contact.deleted=0),
        //    with stale soft-deleted account_id in DB (LEFT JOIN produces accountName === null),
        //    updated with {"accountsIds": []} must clear account_id to null while preserving account_contact.
        $accToDelete = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Wave204 Stale Account']);
        $staleContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Wave204 Stale Contact',
            Contact::ATTR_ACCOUNT_ID => $accToDelete->getId(),
            'accountsIds' => [$accToDelete->getId()],
        ]);
        $em->removeEntity($accToDelete);

        $updateSql = $em->getQueryBuilder()
            ->update()
            ->in(Contact::ENTITY_TYPE)
            ->set([Contact::ATTR_ACCOUNT_ID => $accToDelete->getId()])
            ->where([Attribute::ID => $staleContact->getId()])
            ->build();
        $em->getQueryExecutor()->execute($updateSql);

        $fetchedStale = $em->getEntityById(Contact::ENTITY_TYPE, $staleContact->getId());
        $this->assertNotNull($fetchedStale);
        $this->assertSame($accToDelete->getId(), $fetchedStale->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertNull($fetchedStale->get('accountName'), 'Precondition: LEFT JOIN deleted=0 yields accountName === null.');

        $contactService->update(
            $staleContact->getId(),
            (object) ['accountsIds' => []],
            UpdateParams::create()
        );

        $reloadedStale = $em->getEntityById(Contact::ENTITY_TYPE, $staleContact->getId());
        $this->assertNotNull($reloadedStale);
        $this->assertNull(
            $reloadedStale->get(Contact::ATTR_ACCOUNT_ID),
            'Real ORM: PUT {"accountsIds": []} must clear stale soft-deleted account_id even when accountName === null.'
        );

        $relCountDel = $em->getRDBRepository(Contact::RELATIONSHIP_ACCOUNT_CONTACT)
            ->where([
                'contactId' => $staleContact->getId(),
                'accountId' => $accToDelete->getId(),
                Attribute::DELETED => false,
            ])
            ->count();
        $this->assertSame(
            1,
            $relCountDel,
            'Real ORM: clearing stale soft-deleted account_id must preserve account_contact row for future Account restore.'
        );
    }

    public function testPortalRoleBeforeDeleteBlocksRemovalWhenAssignedToPortalUser(): void
    {
        $em = $this->getEntityManager();
        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [Field::NAME => 'Wave204 Direct User PortalRole']);
        $portalUser = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => 'wave204-portal-user',
            'lastName' => 'PortalUser',
            User::FIELD_TYPE => User::TYPE_PORTAL,
            'isActive' => true,
        ], [SaveOption::SILENT => true]);
        $em->getRelation($portalRole, 'users')->relate($portalUser);

        $service = $this->getContainer()->getByClass(ServiceContainer::class)->get(PortalRole::ENTITY_TYPE);

        $this->expectException(Conflict::class);
        $service->delete($portalRole->getId(), DeleteParams::create());
    }

    public function testUnrelatePrimaryAccountOnHydratedContactClearsAndPromotesWithoutResurrecting(): void
    {
        $em = $this->getEntityManager();

        $acc1 = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Wave206 Hydrated Acc 1']);
        $acc2 = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Wave206 Hydrated Acc 2']);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Wave206HydratedContact',
            Contact::ATTR_ACCOUNT_ID => $acc1->getId(),
        ]);
        $em->getRelation($contact, Contact::FIELD_ACCOUNTS)->relate($acc2);

        // Reload and hydrate accountsIds in memory (matches Record\Service::getEntity()).
        $hydrated = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertInstanceOf(Contact::class, $hydrated);
        $hydrated->loadLinkMultipleField(Contact::FIELD_ACCOUNTS);
        $this->assertContains($acc1->getId(), $hydrated->get('accountsIds'));
        $this->assertContains($acc2->getId(), $hydrated->get('accountsIds'));

        // Unrelating primary acc1 from Contact side must promote acc2 AND prune acc1 from in-memory accountsIds.
        $em->getRelation($hydrated, Contact::FIELD_ACCOUNTS)->unrelate($acc1);
        $this->assertSame($acc2->getId(), $hydrated->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertNotContains($acc1->getId(), $hydrated->get('accountsIds'));

        $reloadedMid = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertNotNull($reloadedMid);
        $this->assertSame($acc2->getId(), $reloadedMid->get(Contact::ATTR_ACCOUNT_ID));

        // Unrelating remaining primary acc2 on the SAME hydrated instance must clear to null (never resurrect acc1 or acc2!).
        $em->getRelation($acc2, 'contacts')->unrelate($hydrated);
        $this->assertNull($hydrated->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame([], $hydrated->get('accountsIds'));

        $reloadedEnd = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertNotNull($reloadedEnd);
        $this->assertNull(
            $reloadedEnd->get(Contact::ATTR_ACCOUNT_ID),
            'Wave #206 R2 Blocker: Unrelating last primary Account on hydrated Contact must persist account_id = NULL in DB.'
        );
    }

    public function testRollbackAfterPrimaryAccountUnrelatePreservesContactInMemoryAndDbState(): void
    {
        $em = $this->getEntityManager();

        $acc1 = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Wave208 Rollback Acc 1']);
        $acc2 = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Wave208 Rollback Acc 2']);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'Wave208RollbackContact',
            Contact::ATTR_ACCOUNT_ID => $acc1->getId(),
        ]);
        $em->getRelation($contact, Contact::FIELD_ACCOUNTS)->relate($acc2);

        $hydrated = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertInstanceOf(Contact::class, $hydrated);
        $hydrated->loadLinkMultipleField(Contact::FIELD_ACCOUNTS);
        $this->assertSame($acc1->getId(), $hydrated->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertContains($acc1->getId(), $hydrated->get('accountsIds'));

        // Unrelate primary acc1 inside a transaction that rolls back!
        $rolledBack = false;
        try {
            $em->getTransactionManager()->run(static function () use ($em, $hydrated, $acc1): void {
                $em->getRelation($hydrated, Contact::FIELD_ACCOUNTS)->unrelate($acc1);
                throw new \RuntimeException('Simulated outer transaction rollback');
            });
        } catch (\RuntimeException) {
            $rolledBack = true;
        }
        $this->assertTrue($rolledBack);

        // QA #206 MEDIUM-1/MEDIUM-2: After rollback, in-memory $hydrated must be restored intact,
        // so a subsequent unrelated save (e.g. changing firstName) MUST NOT wipe account_id or unrelate acc1 in DB!
        $this->assertSame($acc1->getId(), $hydrated->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame($acc1->getId(), $hydrated->getFetched(Contact::ATTR_ACCOUNT_ID));
        $this->assertContains($acc1->getId(), $hydrated->get('accountsIds'));
        $this->assertContains($acc1->getId(), $hydrated->getFetched('accountsIds'));

        $hydrated->set('firstName', 'UpdatedAfterRollback');
        $em->saveEntity($hydrated);

        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertNotNull($reloaded);
        $this->assertSame(
            $acc1->getId(),
            $reloaded->get(Contact::ATTR_ACCOUNT_ID),
            'Wave #208: Unrelated save after rolled-back unrelate must NOT silently clear account_id in DB.'
        );
        $this->assertSame('UpdatedAfterRollback', $reloaded->get('firstName'));

        $relCountA1 = $em->getRDBRepository(Contact::RELATIONSHIP_ACCOUNT_CONTACT)
            ->where([
                'contactId' => $contact->getId(),
                'accountId' => $acc1->getId(),
                Attribute::DELETED => false,
            ])
            ->count();
        $this->assertSame(
            1,
            $relCountA1,
            'Wave #208: Unrelated save after rolled-back unrelate must NOT silently delete account_contact row for A1.'
        );
    }
}
