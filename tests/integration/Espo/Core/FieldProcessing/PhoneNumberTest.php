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

use Espo\Core\Acl\Table;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Field\PhoneNumber;
use Espo\Core\Field\PhoneNumberGroup;
use Espo\Core\Record\CreateParams;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\PhoneNumber as PhoneNumberEntity;
use Espo\Entities\Role;
use Espo\Entities\User;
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

    public function testScalarPrimaryChangePreservesExistingOptOutAndInvalidFlags(): void
    {
        $em = $this->getEntityManager();
        $contactService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Contact::class);

        $contactB = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'PhoneOptedOutOwner',
            'phoneNumberData' => [
                (object) [
                    'phoneNumber' => '+15550001111',
                    'primary' => true,
                    'optOut' => true,
                    'invalid' => true,
                ],
            ],
        ]);

        $contactA = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'PhoneScalarUpdater',
            'phoneNumber' => '+15550002222',
        ]);

        // Scalar PUT changing ONLY phoneNumber must NOT reset optOut/invalid on +15550001111.
        /** @noinspection PhpUnhandledExceptionInspection */
        $updatedA = $contactService->update($contactA->getId(), (object) [
            'phoneNumber' => '+15550001111',
        ], UpdateParams::create())->getEntity();

        $pnRow = $em->getRDBRepositoryByClass(PhoneNumberEntity::class)
            ->where(['name' => '+15550001111'])
            ->findOne();
        $this->assertNotNull($pnRow);
        $this->assertTrue($pnRow->isOptedOut(), 'Scalar phoneNumber switch must not wipe existing optOut=1.');
        $this->assertTrue($pnRow->isInvalid(), 'Scalar phoneNumber switch must not wipe existing invalid=1.');
        $this->assertTrue((bool) $updatedA->get('phoneNumberIsOptedOut'));
        $this->assertTrue((bool) $updatedA->get('phoneNumberIsInvalid'));

        // Switching Contact B (old phone optOut=1, invalid=1) to a brand-new phone without flags
        // must NOT inherit stale flags.
        /** @noinspection PhpUnhandledExceptionInspection */
        $contactService->update($contactB->getId(), (object) [
            'phoneNumber' => '+15550003333',
        ], UpdateParams::create());

        $freshRow = $em->getRDBRepositoryByClass(PhoneNumberEntity::class)
            ->where(['name' => '+15550003333'])
            ->findOne();
        $this->assertNotNull($freshRow);
        $this->assertFalse($freshRow->isOptedOut());
        $this->assertFalse($freshRow->isInvalid());

        // Positive control: Admin explicitly updating ONLY phoneNumberIsOptedOut=false clears optOut while preserving invalid.
        /** @noinspection PhpUnhandledExceptionInspection */
        $contactService->update($contactA->getId(), (object) [
            'phoneNumber' => '+15550001111',
            'phoneNumberIsOptedOut' => false,
        ], UpdateParams::create());

        $em->refreshEntity($pnRow);
        $this->assertFalse($pnRow->isOptedOut());
        $this->assertTrue($pnRow->isInvalid());
    }

    public function testSharedPhoneNumberAclEnforcedOnScalarAndBackgroundSave(): void
    {
        $em = $this->getEntityManager();

        $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'CeoPhoneContact',
            'phoneNumber' => '+15559990001',
        ]);

        $lowUser = $this->createUser('phone_acl_low', [
            Role::FIELD_DATA => [
                Lead::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->authenticate('phone_acl_low');
        $leadService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Lead::class);

        // 1. Scalar create attempt on shared CEO phone.
        /** @noinspection PhpUnhandledExceptionInspection */
        $lead = $leadService->create((object) [
            'lastName' => 'PhoneAttackerLead',
            'phoneNumber' => '+15559990001',
            'phoneNumberIsOptedOut' => true,
            'phoneNumberIsInvalid' => true,
        ], CreateParams::create())->getEntity();

        $ceoPhone = $em->getRDBRepositoryByClass(PhoneNumberEntity::class)
            ->where(['name' => '+15559990001'])
            ->findOne();
        $this->assertNotNull($ceoPhone);
        $this->assertFalse($ceoPhone->isOptedOut(), 'Low-priv scalar create must not flip shared phone optOut.');
        $this->assertFalse($ceoPhone->isInvalid(), 'Low-priv scalar create must not flip shared phone invalid.');
        $this->assertFalse((bool) $lead->get('phoneNumberIsOptedOut'));
        $this->assertFalse((bool) $lead->get('phoneNumberIsInvalid'));

        // 2. Unchanged primary scalar update attempt.
        /** @noinspection PhpUnhandledExceptionInspection */
        $leadUpdated = $leadService->update($lead->getId(), (object) [
            'phoneNumber' => '+15559990001',
            'phoneNumberIsOptedOut' => true,
            'phoneNumberIsInvalid' => true,
        ], UpdateParams::create())->getEntity();

        $em->refreshEntity($ceoPhone);
        $this->assertFalse($ceoPhone->isOptedOut(), 'Low-priv unchanged scalar update must not flip shared phone optOut.');
        $this->assertFalse($ceoPhone->isInvalid(), 'Low-priv unchanged scalar update must not flip shared phone invalid.');
        $this->assertFalse((bool) $leadUpdated->get('phoneNumberIsOptedOut'));

        // 3. phoneNumberData with leading/trailing whitespace must block DB mutation AND revert in-memory row.
        /** @noinspection PhpUnhandledExceptionInspection */
        $leadPadded = $leadService->update($lead->getId(), (object) [
            'phoneNumberData' => [
                (object) [
                    'phoneNumber' => ' +15559990001 ',
                    'primary' => true,
                    'optOut' => true,
                    'invalid' => true,
                ],
            ],
        ], UpdateParams::create())->getEntity();

        $em->refreshEntity($ceoPhone);
        $this->assertFalse($ceoPhone->isOptedOut());
        $this->assertFalse($ceoPhone->isInvalid());
        $paddedData = $leadPadded->get('phoneNumberData');
        $this->assertIsArray($paddedData);
        $this->assertFalse((bool) $paddedData[0]->optOut, 'Trimmed revertData must revert in-memory optOut.');
        $this->assertFalse((bool) $paddedData[0]->invalid, 'Trimmed revertData must revert in-memory invalid.');

        // 4. Background 'system' context with SaveOption::MODIFIED_BY_ID => lowUser must still block flip.
        $this->authenticate(null);
        $this->assertSame('system', $this->getContainer()->getByClass(User::class)->getId());
        $emSys = $this->getEntityManager();

        $bgLead = $emSys->getEntityById(Lead::ENTITY_TYPE, $lead->getId());
        $this->assertNotNull($bgLead);
        $bgLead->set([
            'phoneNumber' => '+15559990001',
            'phoneNumberIsOptedOut' => true,
            'phoneNumberIsInvalid' => true,
        ]);
        $emSys->saveEntity($bgLead, [SaveOption::MODIFIED_BY_ID => $lowUser->getId()]);

        $emSys->refreshEntity($ceoPhone);
        $this->assertFalse($ceoPhone->isOptedOut(), 'System-context save with low-priv MODIFIED_BY_ID must block phone optOut flip.');
        $this->assertFalse($ceoPhone->isInvalid(), 'System-context save with low-priv MODIFIED_BY_ID must block phone invalid flip.');

        // Explicit SystemUser::NAME actor must resolve cleanly and allow system-level update.
        $bgLead->set([
            'phoneNumber' => '+15559990001',
            'phoneNumberIsOptedOut' => true,
        ]);
        $emSys->saveEntity($bgLead, [SaveOption::MODIFIED_BY_ID => SystemUser::NAME]);
        $emSys->refreshEntity($ceoPhone);
        $this->assertTrue($ceoPhone->isOptedOut());
    }
}
