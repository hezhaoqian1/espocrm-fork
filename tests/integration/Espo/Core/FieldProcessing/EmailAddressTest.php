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
use Espo\Core\Record\CreateParams;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\EmailAddress as EmailAddressEntity;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Core\Field\EmailAddress;
use Espo\Core\Field\EmailAddressGroup;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Modules\Crm\Entities\Contact;

use tests\integration\Core\BaseTestCase;

class EmailAddressTest extends BaseTestCase
{
    public function testEmailAddress1(): void
    {
        /* @var $entityManager EntityManager */
        $entityManager = $this->getContainer()->get('entityManager');

        $contact = $entityManager->createEntity('Contact', [
            'emailAddress' => 'test@test.com',
        ]);

        $contact = $entityManager->getEntityById('Contact', $contact->getId());

        /* @var $group1 EmailAddressGroup */
        $group1 = $contact->getEmailAddressGroup();

        $this->assertEquals(1, $group1->getCount());

        $this->assertEquals('test@test.com', $group1->getPrimary()->getAddress());

        $group2 = EmailAddressGroup::create()
            ->withAdded(
                EmailAddress::create('test-a@test.com')->invalid()
            )
            ->withAdded(
                EmailAddress::create('test@test.com')->optedOut()
            );

        $contact->setValueObject('emailAddress', $group2);

        $entityManager->saveEntity($contact);

        $contact = $entityManager->getEntityById('Contact', $contact->getId());

        /* @var $group3 EmailAddressGroup */
        $group3 = $contact->getEmailAddressGroup();

        $this->assertEquals(2, $group3->getCount());
        $this->assertEquals('test-a@test.com', $group3->getPrimary()->getAddress());
        $this->assertTrue($group3->getPrimary()->isInvalid());
        $this->assertTrue($group3->getList()[1]->isOptedOut());

        $group4 = EmailAddressGroup::create()
            ->withAdded(
                EmailAddress::create('test-a@test.com')->invalid()
            );

        $contact->setValueObject('emailAddress', $group4);

        $entityManager->saveEntity($contact);

        $contact = $entityManager->getEntityById('Contact', $contact->getId());

        /* @var $group5 EmailAddressGroup */
        $group5 = $contact->getEmailAddressGroup();

        $this->assertEquals(1, $group5->getCount());
    }

    public function testEmailAddress2(): void
    {
        /* @var $entityManager EntityManager */
        $entityManager = $this->getContainer()->get('entityManager');

        $lead = $entityManager->createEntity('Lead', [
            'emailAddress' => 'test@test.com',
        ]);

        $contact = $entityManager->createEntity('Contact', [
            'emailAddress' => 'test@test.com',
        ]);

        $contactFetched = $entityManager->getEntityById('Contact', $contact->getId());

        /* @var $group EmailAddressGroup */
        $group = $contactFetched->getEmailAddressGroup();

        $this->assertEquals(1, $group->getCount());

        $this->assertEquals('test@test.com', $group->getPrimary()->getAddress());
    }

    public function testPrimaryFirst(): void
    {
        $em = $this->getEntityManager();

        $lead = $em->getRDBRepositoryByClass(Lead::class)
            ->getNew();

        $lead->set('emailAddressData', [
            (object) ['emailAddress' => 'test-1@test.com'],
            (object) ['emailAddress' => 'test-2@test.com'],
            (object) ['emailAddress' => 'test-3@test.com'],
            (object) ['emailAddress' => 'test-4@test.com'],
        ]);

        $em->saveEntity($lead);
        $em->refreshEntity($lead);

        $this->assertEquals('test-1@test.com', $lead->getEmailAddress());
    }

    public function testEmailAddress3(): void
    {
        $service = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Contact::class);
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE);

        /** @noinspection PhpUnhandledExceptionInspection */
        $service->update($contact->getId(), (object) [
            'emailAddress' => 'test@test.com',
        ], UpdateParams::create());

        $em->refreshEntity($contact);

        $this->assertEquals('test@test.com', $contact->getEmailAddress());
    }

    public function testScalarPrimaryChangePreservesExistingOptOutAndInvalidFlags(): void
    {
        $em = $this->getEntityManager();
        $contactService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Contact::class);

        $contactB = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'OptedOutOwner',
            'emailAddressData' => [
                (object) [
                    'emailAddress' => 'shared-gdpr@example.test',
                    'primary' => true,
                    'optOut' => true,
                    'invalid' => true,
                ],
            ],
        ]);

        $contactA = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'ScalarUpdater',
            'emailAddress' => 'old-a@example.test',
        ]);

        // Scalar PUT changing ONLY emailAddress must NOT reset optOut/invalid on shared-gdpr@example.test.
        /** @noinspection PhpUnhandledExceptionInspection */
        $updatedA = $contactService->update($contactA->getId(), (object) [
            'emailAddress' => 'shared-gdpr@example.test',
        ], UpdateParams::create())->getEntity();

        $eaRow = $em->getRDBRepositoryByClass(EmailAddressEntity::class)
            ->where(['lower' => 'shared-gdpr@example.test'])
            ->findOne();
        $this->assertNotNull($eaRow);
        $this->assertTrue($eaRow->isOptedOut(), 'Scalar emailAddress switch must not wipe existing optOut=1.');
        $this->assertTrue($eaRow->isInvalid(), 'Scalar emailAddress switch must not wipe existing invalid=1.');
        $this->assertTrue((bool) $updatedA->get('emailAddressIsOptedOut'));
        $this->assertTrue((bool) $updatedA->get('emailAddressIsInvalid'));

        // Switching Contact B (whose old email had optOut=1, invalid=1) to a brand-new address without flags
        // must NOT poison the brand-new address with old stale flags.
        /** @noinspection PhpUnhandledExceptionInspection */
        $contactService->update($contactB->getId(), (object) [
            'emailAddress' => 'fresh-clean@example.test',
        ], UpdateParams::create());

        $freshRow = $em->getRDBRepositoryByClass(EmailAddressEntity::class)
            ->where(['lower' => 'fresh-clean@example.test'])
            ->findOne();
        $this->assertNotNull($freshRow);
        $this->assertFalse($freshRow->isOptedOut());
        $this->assertFalse($freshRow->isInvalid());

        // Positive control: Admin explicitly updating ONLY emailAddressIsOptedOut=false clears optOut while preserving invalid.
        /** @noinspection PhpUnhandledExceptionInspection */
        $contactService->update($contactA->getId(), (object) [
            'emailAddress' => 'shared-gdpr@example.test',
            'emailAddressIsOptedOut' => false,
        ], UpdateParams::create());

        $em->refreshEntity($eaRow);
        $this->assertFalse($eaRow->isOptedOut());
        $this->assertTrue($eaRow->isInvalid());
    }

    public function testSharedEmailAddressAclEnforcedOnScalarAndBackgroundSaveAndPortalOwnContact(): void
    {
        $em = $this->getEntityManager();

        $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'CeoContact',
            'emailAddress' => 'ceo-shared@example.test',
        ]);
        $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'MixedCaseContact',
            'emailAddress' => 'Shared.Case@Example.Test',
        ]);

        $lowUser = $this->createUser('email_acl_low', [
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

        $contactEditor = $this->createUser('email_acl_contact_editor', [
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                ],
            ],
        ]);

        // Contact + its own Portal User sharing portal-own@example.test.
        $portalContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'PortalOwnContact',
            'emailAddress' => 'portal-own@example.test',
        ]);
        $this->createUser([
            'userName' => 'portal_own_contact_user',
            'type' => User::TYPE_PORTAL,
            'contactId' => $portalContact->getId(),
            'emailAddress' => 'portal-own@example.test',
        ]);

        // 1. Low-priv user tries scalar create + unchanged update + mixed-case emailAddressData flip.
        $this->authenticate('email_acl_low');
        $leadService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Lead::class);

        /** @noinspection PhpUnhandledExceptionInspection */
        $lead = $leadService->create((object) [
            'lastName' => 'AttackerLead',
            'emailAddress' => 'ceo-shared@example.test',
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
        ], CreateParams::create())->getEntity();

        $ceoEmail = $em->getRDBRepositoryByClass(EmailAddressEntity::class)
            ->where(['lower' => 'ceo-shared@example.test'])
            ->findOne();
        $this->assertNotNull($ceoEmail);
        $this->assertFalse($ceoEmail->isOptedOut(), 'Low-priv scalar create must not flip shared email optOut.');
        $this->assertFalse($ceoEmail->isInvalid(), 'Low-priv scalar create must not flip shared email invalid.');
        $this->assertFalse((bool) $lead->get('emailAddressIsOptedOut'));
        $this->assertFalse((bool) $lead->get('emailAddressIsInvalid'));

        // Unchanged primary scalar update attempt.
        /** @noinspection PhpUnhandledExceptionInspection */
        $leadUpdated = $leadService->update($lead->getId(), (object) [
            'emailAddress' => 'ceo-shared@example.test',
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
        ], UpdateParams::create())->getEntity();

        $em->refreshEntity($ceoEmail);
        $this->assertFalse($ceoEmail->isOptedOut(), 'Low-priv unchanged scalar update must not flip shared optOut.');
        $this->assertFalse($ceoEmail->isInvalid(), 'Low-priv unchanged scalar update must not flip shared invalid.');
        $this->assertFalse((bool) $leadUpdated->get('emailAddressIsOptedOut'));

        // Mixed-case emailAddressData update must block DB change AND revert in-memory row.
        /** @noinspection PhpUnhandledExceptionInspection */
        $leadMixed = $leadService->update($lead->getId(), (object) [
            'emailAddressData' => [
                (object) [
                    'emailAddress' => 'Shared.Case@Example.Test',
                    'primary' => true,
                    'optOut' => true,
                    'invalid' => true,
                ],
            ],
        ], UpdateParams::create())->getEntity();

        $mixedEmail = $em->getRDBRepositoryByClass(EmailAddressEntity::class)
            ->where(['lower' => 'shared.case@example.test'])
            ->findOne();
        $this->assertNotNull($mixedEmail);
        $this->assertFalse($mixedEmail->isOptedOut());
        $this->assertFalse($mixedEmail->isInvalid());
        $mixedData = $leadMixed->get('emailAddressData');
        $this->assertIsArray($mixedData);
        $this->assertFalse((bool) $mixedData[0]->optOut, 'Mixed-case revertData must revert in-memory optOut.');
        $this->assertFalse((bool) $mixedData[0]->invalid, 'Mixed-case revertData must revert in-memory invalid.');

        // 2. Background 'system' context with SaveOption::MODIFIED_BY_ID => lowUser must still block flip.
        $this->authenticate(null);
        $this->assertSame('system', $this->getContainer()->getByClass(User::class)->getId());
        $emSys = $this->getEntityManager();

        $bgLead = $emSys->getEntityById(Lead::ENTITY_TYPE, $lead->getId());
        $this->assertNotNull($bgLead);
        $bgLead->set([
            'emailAddress' => 'ceo-shared@example.test',
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
        ]);
        $emSys->saveEntity($bgLead, [SaveOption::MODIFIED_BY_ID => $lowUser->getId()]);

        $emSys->refreshEntity($ceoEmail);
        $this->assertFalse($ceoEmail->isOptedOut(), 'System-context save with low-priv MODIFIED_BY_ID must block optOut flip.');
        $this->assertFalse($ceoEmail->isInvalid(), 'System-context save with low-priv MODIFIED_BY_ID must block invalid flip.');

        // Explicit SystemUser::NAME actor must resolve cleanly and allow system-level update.
        $bgLead->set([
            'emailAddress' => 'ceo-shared@example.test',
            'emailAddressIsOptedOut' => true,
        ]);
        $emSys->saveEntity($bgLead, [SaveOption::MODIFIED_BY_ID => SystemUser::NAME]);
        $emSys->refreshEntity($ceoEmail);
        $this->assertTrue($ceoEmail->isOptedOut());
        $bgLead->set([
            'emailAddress' => 'ceo-shared@example.test',
            'emailAddressIsOptedOut' => false,
        ]);
        $emSys->saveEntity($bgLead, [SaveOption::MODIFIED_BY_ID => SystemUser::NAME]);

        // 3. AccessChecker portal own-contact fix: Contact editor (no User edit) CAN toggle optOut on Contact's own Portal User email.
        $this->authenticate('email_acl_contact_editor');
        $contactService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Contact::class);
        /** @noinspection PhpUnhandledExceptionInspection */
        $contactService->update($portalContact->getId(), (object) [
            'emailAddress' => 'portal-own@example.test',
            'emailAddressIsOptedOut' => true,
        ], UpdateParams::create());

        $portalEmail = $this->getEntityManager()
            ->getRDBRepositoryByClass(EmailAddressEntity::class)
            ->where(['lower' => 'portal-own@example.test'])
            ->findOne();
        $this->assertNotNull($portalEmail);
        $this->assertTrue(
            $portalEmail->isOptedOut(),
            'AccessChecker must allow editing Contact email shared only with that Contact\'s own Portal User.'
        );
    }
}
