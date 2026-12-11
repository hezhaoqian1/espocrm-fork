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

    public function testCreateWithPrimaryAndFlagsPopulatesData(): void
    {
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'emailAddress' => 'OptOut@Test.com',
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
        ]);

        $data = $contact->get('emailAddressData');

        $this->assertIsArray($data);
        $this->assertCount(1, $data);
        $this->assertSame('OptOut@Test.com', $data[0]->emailAddress);
        $this->assertSame('optout@test.com', $data[0]->lower);
        $this->assertTrue($data[0]->primary);
        $this->assertTrue($data[0]->optOut);
        $this->assertTrue($data[0]->invalid);

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $group = $reloaded->getEmailAddressGroup();

        $this->assertSame(1, $group->getCount());
        $this->assertSame('OptOut@Test.com', $group->getPrimary()?->getAddress());
        $this->assertTrue($group->getPrimary()?->isOptedOut());
        $this->assertTrue($group->getPrimary()?->isInvalid());
    }

    public function testCreateWithExistingAddressUpdatesFlagsAndUnchangedUpdatePreservesData(): void
    {
        $em = $this->getEntityManager();
        $service = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Contact::class);

        $em->createEntity(Lead::ENTITY_TYPE, [
            'emailAddress' => 'shared-flags@test.com',
            'emailAddressIsOptedOut' => false,
            'emailAddressIsInvalid' => false,
        ]);

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'emailAddress' => 'shared-flags@test.com',
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
        ]);

        /** @noinspection PhpUnhandledExceptionInspection */
        $service->update($contact->getId(), (object) [
            'firstName' => 'Updated',
        ], UpdateParams::create());

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $group = $reloaded->getEmailAddressGroup();

        $this->assertSame(1, $group->getCount());
        $this->assertSame('shared-flags@test.com', $group->getPrimary()?->getAddress());
        $this->assertTrue($group->getPrimary()?->isOptedOut());
        $this->assertTrue($group->getPrimary()?->isInvalid());
    }

    public function testPromoteSecondaryAndReplacePrimaryViaData(): void
    {
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->getNewEntity(Contact::ENTITY_TYPE);
        $contact->set('emailAddressData', [
            (object) ['emailAddress' => 'first@test.com', 'primary' => true],
            (object) ['emailAddress' => 'second@test.com', 'primary' => false],
        ]);
        $em->saveEntity($contact);

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('first@test.com', $reloaded->getEmailAddressGroup()->getPrimary()?->getAddress());
        $this->assertSame(2, $reloaded->getEmailAddressGroup()->getCount());

        // Promote existing secondary to primary.
        $reloaded->set('emailAddressData', [
            (object) ['emailAddress' => 'second@test.com', 'primary' => true],
            (object) ['emailAddress' => 'first@test.com', 'primary' => false],
        ]);
        $em->saveEntity($reloaded);

        /** @var Contact $reloaded2 */
        $reloaded2 = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('second@test.com', $reloaded2->getEmailAddressGroup()->getPrimary()?->getAddress());
        $this->assertSame(2, $reloaded2->getEmailAddressGroup()->getCount());

        // Add new primary while demoting previous primary.
        $reloaded2->set('emailAddressData', [
            (object) ['emailAddress' => 'third@test.com', 'primary' => true],
            (object) ['emailAddress' => 'second@test.com', 'primary' => false],
        ]);
        $em->saveEntity($reloaded2);

        /** @var Contact $reloaded3 */
        $reloaded3 = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $group3 = $reloaded3->getEmailAddressGroup();
        $this->assertSame('third@test.com', $group3->getPrimary()?->getAddress());
        $this->assertSame(2, $group3->getCount());
    }

    public function testReplaceAndClearPrimaryViaStringAttribute(): void
    {
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'emailAddress' => 'replace-a@test.com',
        ]);

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $reloaded->set('emailAddress', 'replace-b@test.com');
        $em->saveEntity($reloaded);

        /** @var Contact $reloaded2 */
        $reloaded2 = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('replace-b@test.com', $reloaded2->getEmailAddress());
        $this->assertSame(1, $reloaded2->getEmailAddressGroup()->getCount());

        $reloaded2->set('emailAddress', null);
        $em->saveEntity($reloaded2);

        /** @var Contact $reloaded3 */
        $reloaded3 = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertNull($reloaded3->getEmailAddress());
        $this->assertSame(0, $reloaded3->getEmailAddressGroup()->getCount());
    }

    public function testUpdateExistingContactToOptedOutSharedEmailPreservesSharedFlags(): void
    {
        $em = $this->getEntityManager();

        $lead = $em->createEntity(Lead::ENTITY_TYPE, [
            'emailAddress' => 'shared-optedout@test.com',
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
        ]);

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'emailAddress' => 'initial-clean@test.com',
            'emailAddressIsOptedOut' => false,
            'emailAddressIsInvalid' => false,
        ]);

        /** @var Contact $loaded */
        $loaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $loaded->set('emailAddress', 'shared-optedout@test.com');
        $em->saveEntity($loaded);

        /** @var Lead $reloadedLead */
        $reloadedLead = $em->getEntityById(Lead::ENTITY_TYPE, $lead->getId());
        $leadPrimary = $reloadedLead->getEmailAddressGroup()->getPrimary();

        $this->assertNotNull($leadPrimary);
        $this->assertTrue($leadPrimary->isOptedOut());
        $this->assertTrue($leadPrimary->isInvalid());
    }

    public function testUpdateExistingContactWithFlagsToCleanSharedEmailDoesNotPoisonSharedFlags(): void
    {
        $em = $this->getEntityManager();

        $lead = $em->createEntity(Lead::ENTITY_TYPE, [
            'emailAddress' => 'shared-clean@test.com',
            'emailAddressIsOptedOut' => false,
            'emailAddressIsInvalid' => false,
        ]);

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'emailAddress' => 'initial-bad@test.com',
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
        ]);

        /** @var Contact $loaded */
        $loaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $loaded->set('emailAddress', 'shared-clean@test.com');
        $em->saveEntity($loaded);

        /** @var Lead $reloadedLead */
        $reloadedLead = $em->getEntityById(Lead::ENTITY_TYPE, $lead->getId());
        $leadPrimary = $reloadedLead->getEmailAddressGroup()->getPrimary();

        $this->assertNotNull($leadPrimary);
        $this->assertFalse($leadPrimary->isOptedOut());
        $this->assertFalse($leadPrimary->isInvalid());
    }

    public function testUpdateExistingContactAddressAndExplicitFlagsUpdatesSharedFlags(): void
    {
        $em = $this->getEntityManager();

        $lead = $em->createEntity(Lead::ENTITY_TYPE, [
            'emailAddress' => 'shared-explicit@test.com',
            'emailAddressIsOptedOut' => false,
            'emailAddressIsInvalid' => false,
        ]);

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'emailAddress' => 'initial-explicit@test.com',
            'emailAddressIsOptedOut' => false,
            'emailAddressIsInvalid' => false,
        ]);

        /** @var Contact $loaded */
        $loaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $loaded->set('emailAddress', 'shared-explicit@test.com');
        $loaded->set('emailAddressIsOptedOut', true);
        $loaded->set('emailAddressIsInvalid', true);
        $em->saveEntity($loaded);

        /** @var Lead $reloadedLead */
        $reloadedLead = $em->getEntityById(Lead::ENTITY_TYPE, $lead->getId());
        $leadPrimary = $reloadedLead->getEmailAddressGroup()->getPrimary();

        $this->assertNotNull($leadPrimary);
        $this->assertTrue($leadPrimary->isOptedOut());
        $this->assertTrue($leadPrimary->isInvalid());
    }

    public function testKeepNewSaveChangingPrimaryLeavesSinglePrimaryRow(): void
    {
        $em = $this->getEntityManager();

        // Case 1: emailAddressData -> emailAddressData with SaveOption::KEEP_NEW.
        /** @var Contact $contact1 */
        $contact1 = $em->getNewEntity(Contact::ENTITY_TYPE);
        $contact1->set('emailAddressData', [
            (object) ['emailAddress' => 'keepnew-data-1@test.com', 'primary' => true],
        ]);
        $em->saveEntity($contact1, [SaveOption::KEEP_NEW => true]);
        $this->assertTrue($contact1->isNew());

        $contact1->set('emailAddressData', [
            (object) ['emailAddress' => 'keepnew-data-2@test.com', 'primary' => true],
        ]);
        $em->saveEntity($contact1);

        $this->assertSame(1, $this->countPrimaryRows($em, Contact::ENTITY_TYPE, $contact1->getId()));
        /** @var Contact $reloaded1 */
        $reloaded1 = $em->getEntityById(Contact::ENTITY_TYPE, $contact1->getId());
        $this->assertSame('keepnew-data-2@test.com', $reloaded1->getEmailAddressGroup()->getPrimary()?->getAddress());

        // Case 2: scalar emailAddress -> emailAddressData with SaveOption::KEEP_NEW.
        /** @var Contact $contact2 */
        $contact2 = $em->getNewEntity(Contact::ENTITY_TYPE);
        $contact2->set('emailAddress', 'keepnew-scalar-1@test.com');
        $em->saveEntity($contact2, [SaveOption::KEEP_NEW => true]);
        $this->assertTrue($contact2->isNew());

        $contact2->set('emailAddressData', [
            (object) ['emailAddress' => 'keepnew-scalar-2@test.com', 'primary' => true],
        ]);
        $em->saveEntity($contact2);

        $this->assertSame(1, $this->countPrimaryRows($em, Contact::ENTITY_TYPE, $contact2->getId()));
        /** @var Contact $reloaded2 */
        $reloaded2 = $em->getEntityById(Contact::ENTITY_TYPE, $contact2->getId());
        $this->assertSame('keepnew-scalar-2@test.com', $reloaded2->getEmailAddressGroup()->getPrimary()?->getAddress());

        // Case 3: scalar emailAddress -> scalar emailAddress with SaveOption::KEEP_NEW.
        /** @var Contact $contact3 */
        $contact3 = $em->getNewEntity(Contact::ENTITY_TYPE);
        $contact3->set('emailAddress', 'keepnew-s2s-1@test.com');
        $em->saveEntity($contact3, [SaveOption::KEEP_NEW => true]);
        $this->assertTrue($contact3->isNew());

        $contact3->clear('emailAddressData');
        $contact3->set('emailAddress', 'keepnew-s2s-2@test.com');
        $em->saveEntity($contact3);

        $this->assertSame(1, $this->countPrimaryRows($em, Contact::ENTITY_TYPE, $contact3->getId()));
        /** @var Contact $reloaded3 */
        $reloaded3 = $em->getEntityById(Contact::ENTITY_TYPE, $contact3->getId());
        $this->assertSame('keepnew-s2s-2@test.com', $reloaded3->getEmailAddressGroup()->getPrimary()?->getAddress());
    }

    public function testUpdateExistingContactWithFlagsToBrandNewEmailDoesNotPoisonFlags(): void
    {
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'emailAddress' => 'bounced-old-brandnew@test.com',
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
        ]);

        /** @var Contact $loaded */
        $loaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $loaded->set('emailAddress', 'fresh-brandnew@test.com');
        $em->saveEntity($loaded);

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $primary = $reloaded->getEmailAddressGroup()->getPrimary();

        $this->assertNotNull($primary);
        $this->assertSame('fresh-brandnew@test.com', $primary->getAddress());
        $this->assertFalse($primary->isOptedOut());
        $this->assertFalse($primary->isInvalid());
    }

    public function testUpdatePartiallySelectedContactScalarEmailLeavesSinglePrimaryRow(): void
    {
        $em = $this->getEntityManager();

        /** @var Contact $contact */
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice',
            'emailAddress' => 'partial-first@test.com',
        ]);

        /** @var Contact $partial */
        $partial = $em->getRDBRepositoryByClass(Contact::class)
            ->select(['id', 'firstName'])
            ->where(['id' => $contact->getId()])
            ->findOne();

        $partial->set('emailAddress', 'partial-second@test.com');
        $em->saveEntity($partial);

        $this->assertSame(1, $this->countPrimaryRows($em, Contact::ENTITY_TYPE, $contact->getId()));

        /** @var Contact $reloaded */
        $reloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertSame('partial-second@test.com', $reloaded->getEmailAddressGroup()->getPrimary()?->getAddress());
    }

    private function countPrimaryRows(EntityManager $em, string $entityType, string $entityId): int
    {
        $query = $em->getQueryBuilder()
            ->select(['id'])
            ->from(EmailAddressEntity::RELATION_ENTITY_EMAIL_ADDRESS)
            ->where([
                'entityId' => $entityId,
                'entityType' => $entityType,
                'primary' => true,
                'deleted' => false,
            ])
            ->build();

        return count($em->getQueryExecutor()->execute($query)->fetchAll());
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
