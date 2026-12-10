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

namespace tests\integration\Espo\Core\FieldProcessing;

use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Field\PhoneNumber;
use Espo\Core\Field\PhoneNumberGroup;
use Espo\Entities\PhoneNumber as PhoneNumberEntity;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Modules\Crm\Entities\Contact;

use tests\integration\Core\BaseTestCase;

class PhoneNumberTest extends BaseTestCase
{
    public function testPhoneNumber1(): void
    {
        $entityManager = $this->getContainer()->getByClass(EntityManager::class);

        $contact = $entityManager->getNewEntity(Contact::ENTITY_TYPE);
        $contact->set('phoneNumber', '+1');
        $entityManager->saveEntity($contact);

        $this->assertEquals('+1', $contact->get('phoneNumber'));

        $contact = $entityManager->getEntityById('Contact', $contact->getId());

        /* @var $group1 PhoneNumberGroup */
        $group1 = $contact->getPhoneNumberGroup();

        $this->assertEquals(1, $group1->getCount());

        $this->assertEquals('+1', $group1->getPrimary()->getNumber());

        $group2 = PhoneNumberGroup
            ::create()
            ->withAdded(
                PhoneNumber::create('+2')->invalid()
            )
            ->withAdded(
                PhoneNumber::create('+1')->optedOut()
            );

        $contact->setValueObject('phoneNumber', $group2);

        $entityManager->saveEntity($contact);

        $contact = $entityManager->getEntityById('Contact', $contact->getId());

        /* @var $group3 PhoneNumberGroup */
        $group3 = $contact->getPhoneNumberGroup();

        $this->assertEquals(2, $group3->getCount());
        $this->assertEquals('+2', $group3->getPrimary()->getNumber());
        $this->assertTrue($group3->getPrimary()->isInvalid());
        $this->assertTrue($group3->getList()[1]->isOptedOut());

        $group4 = PhoneNumberGroup
            ::create()
            ->withAdded(
                PhoneNumber::create('+2')->invalid()
            );

        $contact->setValueObject('phoneNumber', $group4);

        $entityManager->saveEntity($contact);

        $contact = $entityManager->getEntityById('Contact', $contact->getId());

        /* @var $group5 PhoneNumberGroup */
        $group5 = $contact->getPhoneNumberGroup();

        $this->assertEquals(1, $group5->getCount());
    }

    public function testPrimaryFirst(): void
    {
        $em = $this->getEntityManager();

        $lead = $em->getRDBRepositoryByClass(Lead::class)
            ->getNew();

        $lead->set('phoneNumberData', [
            (object) ['phoneNumber' => '+0000000001'],
            (object) ['phoneNumber' => '+0000000002'],
            (object) ['phoneNumber' => '+0000000003'],
            (object) ['phoneNumber' => '+0000000004'],
        ]);

        $em->saveEntity($lead);
        $em->refreshEntity($lead);

        $this->assertEquals('+0000000001', $lead->getPhoneNumber());
    }

    public function testPhoneNumber2(): void
    {
        $service = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Contact::class);
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE);

        /** @noinspection PhpUnhandledExceptionInspection */
        $service->update($contact->getId(), (object) [
            'phoneNumber' => '+11111111111',
        ], UpdateParams::create());

        $em->refreshEntity($contact);

        $this->assertEquals('+11111111111', $contact->getPhoneNumber());
    }

    public function testCreateWithPrimaryAndFlagsPopulatesData(): void
    {
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'phoneNumber' => '+15550001',
            'phoneNumberIsOptedOut' => true,
            'phoneNumberIsInvalid' => true,
        ]);

        $data = $contact->get('phoneNumberData');

        $this->assertIsArray($data);
        $this->assertCount(1, $data);
        $this->assertSame('+15550001', $data[0]->phoneNumber);
        $this->assertSame('Mobile', $data[0]->type);
        $this->assertTrue($data[0]->primary);
        $this->assertTrue($data[0]->optOut);
        $this->assertTrue($data[0]->invalid);

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $group = $reloaded->getPhoneNumberGroup();

        $this->assertSame(1, $group->getCount());
        $this->assertSame('+15550001', $group->getPrimary()?->getNumber());
        $this->assertTrue($group->getPrimary()?->isOptedOut());
        $this->assertTrue($group->getPrimary()?->isInvalid());
    }

    public function testCreateWithExistingNumberUpdatesFlagsAndUnchangedUpdatePreservesData(): void
    {
        $em = $this->getEntityManager();
        $service = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Contact::class);

        $em->createEntity(Lead::ENTITY_TYPE, [
            'phoneNumber' => '+15550002',
            'phoneNumberIsOptedOut' => false,
            'phoneNumberIsInvalid' => false,
        ]);

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'phoneNumber' => '+15550002',
            'phoneNumberIsOptedOut' => true,
            'phoneNumberIsInvalid' => true,
        ]);

        /** @noinspection PhpUnhandledExceptionInspection */
        $service->update($contact->getId(), (object) [
            'firstName' => 'Updated',
        ], UpdateParams::create());

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $group = $reloaded->getPhoneNumberGroup();

        $this->assertSame(1, $group->getCount());
        $this->assertSame('+15550002', $group->getPrimary()?->getNumber());
        $this->assertTrue($group->getPrimary()?->isOptedOut());
        $this->assertTrue($group->getPrimary()?->isInvalid());
    }

    public function testPromoteSecondaryAndReplacePrimaryViaData(): void
    {
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->getNewEntity(Contact::ENTITY_TYPE);
        $contact->set('phoneNumberData', [
            (object) ['phoneNumber' => '+15550010', 'primary' => true],
            (object) ['phoneNumber' => '+15550011', 'primary' => false],
        ]);
        $em->saveEntity($contact);

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('+15550010', $reloaded->getPhoneNumberGroup()->getPrimary()?->getNumber());
        $this->assertSame(2, $reloaded->getPhoneNumberGroup()->getCount());

        // Promote existing secondary to primary.
        $reloaded->set('phoneNumberData', [
            (object) ['phoneNumber' => '+15550011', 'primary' => true],
            (object) ['phoneNumber' => '+15550010', 'primary' => false],
        ]);
        $em->saveEntity($reloaded);

        /** @var Contact $reloaded2 */
        $reloaded2 = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('+15550011', $reloaded2->getPhoneNumberGroup()->getPrimary()?->getNumber());
        $this->assertSame(2, $reloaded2->getPhoneNumberGroup()->getCount());

        // Add new primary while demoting previous primary.
        $reloaded2->set('phoneNumberData', [
            (object) ['phoneNumber' => '+15550012', 'primary' => true],
            (object) ['phoneNumber' => '+15550011', 'primary' => false],
        ]);
        $em->saveEntity($reloaded2);

        /** @var Contact $reloaded3 */
        $reloaded3 = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $group3 = $reloaded3->getPhoneNumberGroup();
        $this->assertSame('+15550012', $group3->getPrimary()?->getNumber());
        $this->assertSame(2, $group3->getCount());
    }

    public function testReplaceAndClearPrimaryViaStringAttribute(): void
    {
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'phoneNumber' => '+15550020',
        ]);

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $reloaded->set('phoneNumber', '+15550021');
        $em->saveEntity($reloaded);

        /** @var Contact $reloaded2 */
        $reloaded2 = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('+15550021', $reloaded2->getPhoneNumber());
        $this->assertSame(1, $reloaded2->getPhoneNumberGroup()->getCount());

        $reloaded2->set('phoneNumber', null);
        $em->saveEntity($reloaded2);

        /** @var Contact $reloaded3 */
        $reloaded3 = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertNull($reloaded3->getPhoneNumber());
        $this->assertSame(0, $reloaded3->getPhoneNumberGroup()->getCount());
    }

    public function testUpdateExistingContactToOptedOutSharedPhonePreservesSharedFlags(): void
    {
        $em = $this->getEntityManager();

        $lead = $em->createEntity(Lead::ENTITY_TYPE, [
            'phoneNumber' => '+15551001',
            'phoneNumberIsOptedOut' => true,
            'phoneNumberIsInvalid' => true,
        ]);

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'phoneNumber' => '+15551002',
            'phoneNumberIsOptedOut' => false,
            'phoneNumberIsInvalid' => false,
        ]);

        /** @var Contact $loaded */
        $loaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $loaded->set('phoneNumber', '+15551001');
        $em->saveEntity($loaded);

        /** @var Lead $reloadedLead */
        $reloadedLead = $em->getEntityById(Lead::ENTITY_TYPE, $lead->getId());
        $leadPrimary = $reloadedLead->getPhoneNumberGroup()->getPrimary();

        $this->assertNotNull($leadPrimary);
        $this->assertTrue($leadPrimary->isOptedOut());
        $this->assertTrue($leadPrimary->isInvalid());
    }

    public function testUpdateExistingContactWithFlagsToCleanSharedPhoneDoesNotPoisonSharedFlags(): void
    {
        $em = $this->getEntityManager();

        $lead = $em->createEntity(Lead::ENTITY_TYPE, [
            'phoneNumber' => '+15551003',
            'phoneNumberIsOptedOut' => false,
            'phoneNumberIsInvalid' => false,
        ]);

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'phoneNumber' => '+15551004',
            'phoneNumberIsOptedOut' => true,
            'phoneNumberIsInvalid' => true,
        ]);

        /** @var Contact $loaded */
        $loaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $loaded->set('phoneNumber', '+15551003');
        $em->saveEntity($loaded);

        /** @var Lead $reloadedLead */
        $reloadedLead = $em->getEntityById(Lead::ENTITY_TYPE, $lead->getId());
        $leadPrimary = $reloadedLead->getPhoneNumberGroup()->getPrimary();

        $this->assertNotNull($leadPrimary);
        $this->assertFalse($leadPrimary->isOptedOut());
        $this->assertFalse($leadPrimary->isInvalid());
    }

    public function testUpdateExistingContactNumberAndExplicitFlagsUpdatesSharedFlags(): void
    {
        $em = $this->getEntityManager();

        $lead = $em->createEntity(Lead::ENTITY_TYPE, [
            'phoneNumber' => '+15551005',
            'phoneNumberIsOptedOut' => false,
            'phoneNumberIsInvalid' => false,
        ]);

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'phoneNumber' => '+15551006',
            'phoneNumberIsOptedOut' => false,
            'phoneNumberIsInvalid' => false,
        ]);

        /** @var Contact $loaded */
        $loaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $loaded->set('phoneNumber', '+15551005');
        $loaded->set('phoneNumberIsOptedOut', true);
        $loaded->set('phoneNumberIsInvalid', true);
        $em->saveEntity($loaded);

        /** @var Lead $reloadedLead */
        $reloadedLead = $em->getEntityById(Lead::ENTITY_TYPE, $lead->getId());
        $leadPrimary = $reloadedLead->getPhoneNumberGroup()->getPrimary();

        $this->assertNotNull($leadPrimary);
        $this->assertTrue($leadPrimary->isOptedOut());
        $this->assertTrue($leadPrimary->isInvalid());
    }

    public function testKeepNewSaveChangingPrimaryLeavesSinglePrimaryRow(): void
    {
        $em = $this->getEntityManager();

        // Case 1: phoneNumberData -> phoneNumberData with SaveOption::KEEP_NEW.
        /** @var Contact $contact1 */
        $contact1 = $em->getNewEntity(Contact::ENTITY_TYPE);
        $contact1->set('phoneNumberData', [
            (object) ['phoneNumber' => '+15552001', 'primary' => true],
        ]);
        $em->saveEntity($contact1, [SaveOption::KEEP_NEW => true]);
        $this->assertTrue($contact1->isNew());

        $contact1->set('phoneNumberData', [
            (object) ['phoneNumber' => '+15552002', 'primary' => true],
        ]);
        $em->saveEntity($contact1);

        $this->assertSame(1, $this->countPrimaryRows($em, Contact::ENTITY_TYPE, $contact1->getId()));
        /** @var Contact $reloaded1 */
        $reloaded1 = $em->getEntityById(Contact::ENTITY_TYPE, $contact1->getId());
        $this->assertSame('+15552002', $reloaded1->getPhoneNumberGroup()->getPrimary()?->getNumber());

        // Case 2: scalar phoneNumber -> phoneNumberData with SaveOption::KEEP_NEW.
        /** @var Contact $contact2 */
        $contact2 = $em->getNewEntity(Contact::ENTITY_TYPE);
        $contact2->set('phoneNumber', '+15552003');
        $em->saveEntity($contact2, [SaveOption::KEEP_NEW => true]);
        $this->assertTrue($contact2->isNew());

        $contact2->set('phoneNumberData', [
            (object) ['phoneNumber' => '+15552004', 'primary' => true],
        ]);
        $em->saveEntity($contact2);

        $this->assertSame(1, $this->countPrimaryRows($em, Contact::ENTITY_TYPE, $contact2->getId()));
        /** @var Contact $reloaded2 */
        $reloaded2 = $em->getEntityById(Contact::ENTITY_TYPE, $contact2->getId());
        $this->assertSame('+15552004', $reloaded2->getPhoneNumberGroup()->getPrimary()?->getNumber());

        // Case 3: scalar phoneNumber -> scalar phoneNumber with SaveOption::KEEP_NEW.
        /** @var Contact $contact3 */
        $contact3 = $em->getNewEntity(Contact::ENTITY_TYPE);
        $contact3->set('phoneNumber', '+15552005');
        $em->saveEntity($contact3, [SaveOption::KEEP_NEW => true]);
        $this->assertTrue($contact3->isNew());

        $contact3->clear('phoneNumberData');
        $contact3->set('phoneNumber', '+15552006');
        $em->saveEntity($contact3);

        $this->assertSame(1, $this->countPrimaryRows($em, Contact::ENTITY_TYPE, $contact3->getId()));
        /** @var Contact $reloaded3 */
        $reloaded3 = $em->getEntityById(Contact::ENTITY_TYPE, $contact3->getId());
        $this->assertSame('+15552006', $reloaded3->getPhoneNumberGroup()->getPrimary()?->getNumber());
    }

    public function testUpdateExistingContactWithFlagsToBrandNewPhoneDoesNotPoisonFlags(): void
    {
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'phoneNumber' => '+15553001',
            'phoneNumberIsOptedOut' => true,
            'phoneNumberIsInvalid' => true,
        ]);

        /** @var Contact $loaded */
        $loaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $loaded->set('phoneNumber', '+15553002');
        $em->saveEntity($loaded);

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $primary = $reloaded->getPhoneNumberGroup()->getPrimary();

        $this->assertNotNull($primary);
        $this->assertSame('+15553002', $primary->getNumber());
        $this->assertFalse($primary->isOptedOut());
        $this->assertFalse($primary->isInvalid());
    }

    public function testUpdatePartiallySelectedContactScalarPhoneLeavesSinglePrimaryRow(): void
    {
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice',
            'phoneNumber' => '+15553011',
        ]);

        /** @var Contact $partial */
        $partial = $em->getRDBRepositoryByClass(Contact::class)
            ->select(['id', 'firstName'])
            ->where(['id' => $contact->getId()])
            ->findOne();

        $partial->set('phoneNumber', '+15553012');
        $em->saveEntity($partial);

        $this->assertSame(1, $this->countPrimaryRows($em, Contact::ENTITY_TYPE, $contact->getId()));

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('+15553012', $reloaded->getPhoneNumberGroup()->getPrimary()?->getNumber());
    }

    private function countPrimaryRows(EntityManager $em, string $entityType, string $entityId): int
    {
        $query = $em->getQueryBuilder()
            ->select(['id'])
            ->from(PhoneNumberEntity::RELATION_ENTITY_PHONE_NUMBER)
            ->where([
                'entityId' => $entityId,
                'entityType' => $entityType,
                'primary' => true,
                'deleted' => false,
            ])
            ->build();

        return count($em->getQueryExecutor()->execute($query)->fetchAll());
    }
}
