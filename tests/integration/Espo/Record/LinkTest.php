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

namespace tests\integration\Espo\Record;

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Date;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\EntityManager;
use Espo\ORM\Type\RelationType;
use tests\integration\Core\BaseTestCase;

class LinkTest extends BaseTestCase
{
    public function testUnlinkRequired1(): void
    {
        $metadata = $this->getContainer()->getByClass(Metadata::class);

        $metadata->set('entityDefs', CaseObj::ENTITY_TYPE, [
            'fields' => [
                'account' => ['required' => true]
            ]
        ]);
        $metadata->save();

        $this->reCreateApplication(reuse: true);

        $em = $this->getContainer()->getByClass(EntityManager::class);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Test',
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Test',
            'accountId' => $account->getId(),
        ]);

        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $this->expectException(Forbidden::class);

        /** @noinspection PhpUnhandledExceptionInspection */
        $accountService->unlink($account->getId(), 'cases', $case->getId());
    }

    public function testLinkCheck1(): void
    {
        $user = $this->createUser('test', [
            'data' => [
                'Account' => [
                    'create' => 'no',
                    'read' => 'own',
                    'edit' => 'no',
                    'delete' => 'no',
                ],
                'Opportunity' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
                'Task' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
            ]
        ]);

        $em = $this->getContainer()->getByClass(EntityManager::class);

        $account1 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => '1',
            'assignedUserId' => $user->getId(),
        ]);

        $account2 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => '2',
        ]);

        $this->authenticate('test');

        $oppService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Opportunity::class);

        /** @noinspection PhpUnhandledExceptionInspection */
        $oppService->create((object) [
            'name' => '1',
            'accountId' => $account1->getId(),
            'assignedUserId' => $user->getId(),
            'amount' => 1.0,
            'amountCurrency' => 'USD',
            'probability' => 10,
            'closeDate' => Date::createToday()->toString(),
        ], CreateParams::create());

        $isThrown = false;

        try {
            /** @noinspection PhpUnhandledExceptionInspection */
            $oppService->create((object) [
                'name' => '2',
                'accountId' => $account2->getId(),
                'assignedUserId' => $user->getId(),
                'amount' => 1.0,
                'amountCurrency' => 'USD',
                'probability' => 10,
                'closeDate' => Date::createToday()->toString(),
            ], CreateParams::create());
        }
        catch (Forbidden) {
            $isThrown = true;
        }

        $this->assertTrue($isThrown);

        //

        $taskService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Task::class);

        /** @noinspection PhpUnhandledExceptionInspection */
        $task1 = $taskService->create((object) [
            'name' => '1',
            'accountId' => $account1->getId(),
            'parentType' => $account1->getEntityType(),
            'assignedUserId' => $user->getId(),
        ], CreateParams::create())->getEntity();

        $isThrown = false;

        try {
            /** @noinspection PhpUnhandledExceptionInspection */
            $taskService->create((object) [
                'name' => '2',
                'parentId' => $account2->getId(),
                'parentType' => $account2->getEntityType(),
                'assignedUserId' => $user->getId(),
            ], CreateParams::create());
        }
        catch (Forbidden) {
            $isThrown = true;
        }

        $this->assertTrue($isThrown);

        //

        $isThrown = false;

        try {
            /** @noinspection PhpUnhandledExceptionInspection */
            $taskService->update($task1->getId(), (object) [
                'parentId' => $account2->getId(),
                'parentType' => $account2->getEntityType(),
            ], UpdateParams::create())->getEntity();
        }
        catch (Forbidden) {
            $isThrown = true;
        }

        $this->assertTrue($isThrown);

        //

        $metadata = $this->getContainer()->getByClass(Metadata::class);

        $metadata->set('entityDefs', Opportunity::ENTITY_TYPE, [
            'fields' => [
                'account' => [
                    'defaultAttributes' => [
                        'accountId' => $account2->getId(),
                    ]
                ]
            ]
        ]);

        $metadata->save();

        $this->reCreateApplication();

        $oppService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Opportunity::class);

        /** @noinspection PhpUnhandledExceptionInspection */
        $oppService->create((object) [
            'name' => '2',
            'accountId' => $account2->getId(),
            'assignedUserId' => $user->getId(),
            'amount' => 1.0,
            'amountCurrency' => 'USD',
            'probability' => 10,
            'closeDate' => Date::createToday()->toString(),
        ], CreateParams::create());
    }

    public function testLinkCheckEmailToCase(): void
    {
        $user = $this->createUser('test', [
            'data' => [
                'Account' => [
                    'create' => 'no',
                    'read' => 'own',
                    'edit' => 'no',
                    'delete' => 'no',
                ],
                'Case' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
                'Contact' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
                'Lead' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
                'Email' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
            ],
        ]);

        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['assignedUserId' => $user->getId()]);
        $lead = $em->createEntity(Lead::ENTITY_TYPE);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'contact']);
        $email = $em->createEntity(Email::ENTITY_TYPE, [
            'assignedUserId' => $user->getId(),
            'parentId' => $lead->getId(),
            'parentType' => Lead::ENTITY_TYPE,
        ]);

        $this->authenticate('test');

        $caseService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(CaseObj::class);

        // Should not create if no access to the Lead.

        $isThrown = false;

        try {
            /** @noinspection PhpUnhandledExceptionInspection */
            $caseService->create((object) [
                'name' => '1',
                'assignedUserId' => $user->getId(),
                'leadId' => $lead->getId(),
                'accountId' => $account->getId(),
            ], CreateParams::create());
        }
        catch (Forbidden) {
            $isThrown = true;
        }

        $this->assertTrue($isThrown);

        // Should create if an email with a Lead parent is passed.

        /** @noinspection PhpUnhandledExceptionInspection */
        $caseService->create((object) [
            'name' => '1',
            'assignedUserId' => $user->getId(),
            'leadId' => $lead->getId(),
            'accountId' => $account->getId(),
            'originalEmailId' => $email->getId(),
        ], CreateParams::create());

        //

        $account = $em->createEntity(Account::ENTITY_TYPE);
        $email = $em->createEntity(Email::ENTITY_TYPE, [
            'assignedUserId' => $user->getId(),
            'parentId' => $account->getId(),
            'parentType' => Account::ENTITY_TYPE,
        ]);

        // Should not create if no access to the Account.

        $isThrown = false;

        try {
            /** @noinspection PhpUnhandledExceptionInspection */
            $caseService->create((object) [
                'name' => '1',
                'assignedUserId' => $user->getId(),
                'accountId' => $account->getId(),
            ], CreateParams::create());
        }
        catch (Forbidden) {
            $isThrown = true;
        }

        $this->assertTrue($isThrown);

        // Should create if an email with an Account parent is passed.

        /** @noinspection PhpUnhandledExceptionInspection */
        $caseService->create((object) [
            'name' => '1',
            'assignedUserId' => $user->getId(),
            'accountId' => $account->getId(),
            'originalEmailId' => $email->getId(),
        ], CreateParams::create());

        //

        $account = $em->createEntity(Account::ENTITY_TYPE, ['assignedUserId' => $user->getId()]);

        $email = $em->createEntity(Email::ENTITY_TYPE, [
            'assignedUserId' => $user->getId(),
            'parentId' => $contact->getId(),
            'parentType' => Contact::ENTITY_TYPE,
        ]);

        // Should not create if no access to the Contact.

        $isThrown = false;

        try {
            /** @noinspection PhpUnhandledExceptionInspection */
            $caseService->create((object) [
                'name' => '1',
                'assignedUserId' => $user->getId(),
                'accountId' => $account->getId(),
                'contactId' => $contact->getId(),
                'contactsIds' => [$contact->getId()],
            ], CreateParams::create());
        }
        catch (Forbidden) {
            $isThrown = true;
        }

        $this->assertTrue($isThrown);

        // Should create if an email with a Contact parent is passed.

        /** @noinspection PhpUnhandledExceptionInspection */
        $caseService->create((object) [
            'name' => '1',
            'assignedUserId' => $user->getId(),
            'accountId' => $account->getId(),
            'contactId' => $contact->getId(),
            'contactsIds' => [$contact->getId()],
            'originalEmailId' => $email->getId(),
        ], CreateParams::create());

        // Should not allow more than 1 ID.

        $contactAnother = $this->getEntityManager()->createEntity(Contact::ENTITY_TYPE);

        $isThrown = false;

        try {
            /** @noinspection PhpUnhandledExceptionInspection */
            $caseService->create((object) [
                'name' => '1',
                'assignedUserId' => $user->getId(),
                'contactId' => $contact->getId(),
                'contactsIds' => [$contact->getId(), $contactAnother->getId()],
                'originalEmailId' => $email->getId(),
            ], CreateParams::create());
        }
        catch (Forbidden) {
            $isThrown = true;
        }

        $this->assertTrue($isThrown);
    }

    public function testLoadNames(): void
    {
        $caseService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(CaseObj::class);

        $em = $this->getEntityManager();

        $contact = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'contact']);
        $contact1 = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'contact1']);

        /** @noinspection PhpUnhandledExceptionInspection */
        $case = $caseService->create((object) [
            'name' => '1',
            'contactId' => $contact->getId(),
            'contactsIds' => [$contact->getId()],
        ], CreateParams::create())->getEntity();

        $this->assertEquals(
            (object) [
                $contact->getId() => $contact->get('lastName'),
            ],
            $case->get('contactsNames')
        );

        /** @noinspection PhpUnhandledExceptionInspection */
        $case = $caseService->update($case->getId(), (object) [
            'contactsIds' => [$contact->getId(), $contact1->getId()],
        ], UpdateParams::create())->getEntity();

        $this->assertEquals(
            (object) [
                $contact->getId() => $contact->get('lastName'),
                $contact1->getId() => $contact1->get('lastName'),
            ],
            $case->get('contactsNames')
        );
    }

    public function testOneToOne(): void
    {
        $metadata = $this->getContainer()->getByClass(Metadata::class);

        $metadata->set('entityDefs', CaseObj::ENTITY_TYPE, [
            'links' => [
                'task' => [
                    'foreign' => 'case',
                    'type' => RelationType::BELONGS_TO,
                    'entity' => Task::ENTITY_TYPE,
                ],
            ]
        ]);

        $metadata->set('entityDefs', Task::ENTITY_TYPE, [
            'fields' => [
                'case' => [
                    'type' => FieldType::LINK_ONE,
                ],
            ],
            'links' => [
                'case' => [
                    'foreign' => 'task',
                    'type' => RelationType::HAS_ONE,
                    'entity' => CaseObj::ENTITY_TYPE,
                ],
            ]
        ]);

        $metadata->save();

        /** @noinspection PhpUnhandledExceptionInspection */
        $this->getDataManager()->rebuild();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $task = $em->getRDBRepositoryByClass(Task::class)->getNew();
        $task->setMultiple(['name' => 'Task']);
        $em->saveEntity($task);

        $case = $em->getRDBRepositoryByClass(CaseObj::class)->getNew();
        $case->setMultiple(['name' => 'Case']);
        $em->saveEntity($case);

        $service = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Task::class);

        /** @noinspection PhpUnhandledExceptionInspection */
        $service->update($task->getId(), (object) [
            'caseId' => $case->getId(),
        ], UpdateParams::create());

        $this->assertTrue(
            $em->getRDBRepositoryByClass(Task::class)
                ->getRelation($task, 'case')
                ->isRelatedById($case->getId())
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testAttachmentsOne(): void
    {
        $em = $this->getEntityManager();

        $attachment1 = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $em->saveEntity($attachment1);

        $attachment2 = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $em->saveEntity($attachment2);

        $service = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Document::class);

        $document1 = $service->create((object) [
            Field::NAME => 'Good',
            Document::FIELD_FILE . 'Id' => $attachment1->getId(),
            Document::FIELD_PUBLISH_DATE => Date::createToday()->toString(),
        ])->getEntity();

        //

        $throw = false;

        try {
            $service->create((object) [
                Field::NAME => 'Bad',
                Document::FIELD_FILE . 'Id' => $attachment1->getId(),
                Document::FIELD_PUBLISH_DATE => Date::createToday()->toString(),
            ]);
        } catch (Forbidden) {
            $throw = true;
        }

        $this->assertTrue($throw, 'Should not allow to link already linked attachments.');

        //

        $service->create((object) [
            Field::NAME => 'Good 2',
            Document::FIELD_FILE . 'Id' => $attachment2->getId(),
            Document::FIELD_PUBLISH_DATE => Date::createToday()->toString(),
        ]);

        //

        $throw = false;

        try {
            $service->update($document1->getId(), (object) [
                Document::FIELD_FILE . 'Id' => $attachment2->getId(),
            ]);
        } catch (Forbidden) {
            $throw = true;
        }

        $this->assertTrue($throw, 'Should not allow to link already linked attachments.');
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testAttachmentsMany(): void
    {
        $em = $this->getEntityManager();

        $attachment1 = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $em->saveEntity($attachment1);

        $attachment2 = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $em->saveEntity($attachment2);

        $attachment3 = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $em->saveEntity($attachment3);

        $service = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(CaseObj::class);

        $case1 = $service->create((object) [
            Field::NAME => 'Good',
            CaseObj::FIELD_ATTACHMENTS . 'Ids' => [$attachment1->getId()],
        ])->getEntity();

        //

        $throw = false;

        try {
            $service->create((object) [
                Field::NAME => 'Bad',
                CaseObj::FIELD_ATTACHMENTS . 'Ids' => [$attachment1->getId()],
            ]);
        } catch (Forbidden) {
            $throw = true;
        }

        $this->assertTrue($throw, 'Should not allow to link already linked attachments.');

        //

        $case2 = $service->create((object) [
            Field::NAME => 'Good 2',
            CaseObj::FIELD_ATTACHMENTS . 'Ids' => [$attachment3->getId()],
        ])->getEntity();

        //

        $service->update($case1->getId(), (object) [
            CaseObj::FIELD_ATTACHMENTS . 'Ids' => [$attachment1->getId(), $attachment2->getId()],
        ]);

        //

        $throw = false;

        try {
            $service->update($case2->getId(), (object) [
                CaseObj::FIELD_ATTACHMENTS . 'Ids' => [$attachment2->getId()],
            ]);
        } catch (Forbidden) {
            $throw = true;
        }

        $this->assertTrue($throw, 'Should not allow to link already linked attachments.');
    }

    public function testLinkCheckParentTypeOnlyUpdateCannotBypassForeignAcl(): void
    {
        $user = $this->createUser('link_parent_type_user', [
            'data' => [
                'Opportunity' => [
                    'create' => 'no',
                    'read' => 'own',
                    'edit' => 'no',
                    'delete' => 'no',
                ],
                'Task' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
            ],
        ]);

        $em = $this->getEntityManager();

        $ownOpp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'OWN_READABLE_OPP',
            'assignedUserId' => $user->getId(),
            'amount' => 100.0,
            'amountCurrency' => 'USD',
            'probability' => 50,
            'closeDate' => Date::createToday()->toString(),
        ]);

        $secretAdminOpp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'SECRET_ADMIN_OPPORTUNITY_NAME',
            'amount' => 99999.0,
            'amountCurrency' => 'USD',
            'probability' => 90,
            'closeDate' => Date::createToday()->toString(),
        ]);

        $this->authenticate('link_parent_type_user');

        $taskService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Task::class);

        // Step 1 (BUG-18 repro): Create Task with parentId set to secret Admin Opportunity ID and parentType=null.
        $task = $taskService->create((object) [
            'name' => 'Two-Step ParentType Probe',
            'parentId' => $secretAdminOpp->getId(),
            'parentType' => null,
            'assignedUserId' => $user->getId(),
        ], CreateParams::create())->getEntity();

        // Step 2 (BUG-18 repro): Update ONLY parentType='Opportunity' (parentId unchanged!).
        // Must throw Forbidden and must NOT leak SECRET_ADMIN_OPPORTUNITY_NAME.
        $threwForbidden = false;
        try {
            $taskService->update($task->getId(), (object) [
                'parentType' => Opportunity::ENTITY_TYPE,
            ], UpdateParams::create());
        } catch (Forbidden) {
            $threwForbidden = true;
        }
        $this->assertTrue(
            $threwForbidden,
            'BUG-18: Updating only parentType on a Task with pre-set parentId must enforce foreign read ACL.'
        );

        $reloadedTask = $this->getEntityManager()->getEntityById(Task::ENTITY_TYPE, $task->getId());
        $this->assertNotNull($reloadedTask);
        $this->assertNull($reloadedTask->get('parentType'));

        // Positive control: Same 2-step parentType-only update pointing to user's OWN readable Opportunity succeeds.
        $ownTask = $taskService->create((object) [
            'name' => 'Own Two-Step Task',
            'parentId' => $ownOpp->getId(),
            'parentType' => null,
            'assignedUserId' => $user->getId(),
        ], CreateParams::create())->getEntity();

        $updatedOwn = $taskService->update($ownTask->getId(), (object) [
            'parentType' => Opportunity::ENTITY_TYPE,
        ], UpdateParams::create())->getEntity();
        $this->assertSame(Opportunity::ENTITY_TYPE, $updatedOwn->get('parentType'));
        $this->assertSame('OWN_READABLE_OPP', $updatedOwn->get('parentName'));

        // Clearing parentType back to null must remain allowed AND clear stale/spoofed parentName (BLOCKER-2).
        $cleared = $taskService->update($ownTask->getId(), (object) [
            'parentType' => null,
            'parentName' => 'SPOOFED_NAME',
        ], UpdateParams::create())->getEntity();
        $this->assertNull($cleared->get('parentType'));
        $this->assertNull(
            $cleared->get('parentName'),
            'BLOCKER-2: Clearing parentType to null must clear stale/spoofed parentName.'
        );
    }

    public function testLinkCheckColumnsBypassLinksWithoutFieldInvalidTypesAndNonStringIds(): void
    {
        $user = $this->createUser([
            'userName' => 'link_hardening_user',
            'emailAddress' => 'sender@example.test',
        ], [
            'data' => [
                'Account' => [
                    'create' => 'no',
                    'read' => 'own',
                    'edit' => 'no',
                    'delete' => 'no',
                ],
                'Contact' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
                'Email' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
                'Task' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
                'Note' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
            ],
        ]);

        $em = $this->getEntityManager();

        $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'SECRET_ADMIN_ACCOUNT_COLUMNS',
        ]);
        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'OWN_ACCOUNT_COLUMNS',
            'assignedUserId' => $user->getId(),
        ]);
        $secretTask = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'SECRET_ADMIN_TASK_COLUMNS',
        ]);
        $linkedEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Linked Email For Task',
            'status' => Email::STATUS_ARCHIVED,
            'assignedUserId' => $user->getId(),
        ]);
        $ownTaskWithEmail = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Task With System Email Link',
            'assignedUserId' => $user->getId(),
            'emailId' => $linkedEmail->getId(),
        ]);

        $this->authenticate('link_hardening_user');

        $serviceContainer = $this->getContainer()->getByClass(ServiceContainer::class);
        $contactService = $serviceContainer->getByClass(Contact::class);
        $emailService = $serviceContainer->getByClass(Email::class);
        $taskService = $serviceContainer->getByClass(Task::class);
        $noteService = $serviceContainer->getByClass(Note::class);

        // BLOCKER-1a: Contact.accountsColumns without accountsIds MUST enforce foreign Account read ACL.
        $threwColumns = false;
        try {
            $contactService->create((object) [
                'lastName' => 'ColumnsProbe',
                'assignedUserId' => $user->getId(),
                'accountsColumns' => (object) [
                    $secretAccount->getId() => (object) [],
                ],
            ], CreateParams::create());
        } catch (Forbidden) {
            $threwColumns = true;
        }
        $this->assertTrue(
            $threwColumns,
            'BLOCKER-1: Contact.accountsColumns-only create must not bypass LinkCheck ACL.'
        );

        // Positive control: accountsColumns pointing to OWN readable Account succeeds.
        $ownContact = $contactService->create((object) [
            'lastName' => 'ColumnsOwn',
            'assignedUserId' => $user->getId(),
            'accountsColumns' => (object) [
                $ownAccount->getId() => (object) [],
            ],
        ], CreateParams::create())->getEntity();
        $this->assertContains($ownAccount->getId(), $ownContact->getLinkMultipleIdList('accounts'));

        // BLOCKER-1b: Read-only Email.tasks must strip tasksColumns via FieldUtil/GlobalRestriction (must not hijack secretTask.emailId).
        $createdEmail = $emailService->create((object) [
            'name' => 'Email Tasks Columns Probe',
            'status' => Email::STATUS_DRAFT,
            'from' => 'sender@example.test',
            'to' => 'recipient@example.test',
            'assignedUserId' => $user->getId(),
            'tasksColumns' => (object) [
                $secretTask->getId() => (object) [],
            ],
        ], CreateParams::create())->getEntity();
        $this->assertNotNull($createdEmail->getId());
        $reloadedSecretTask = $this->getEntityManager()->getEntityById(Task::ENTITY_TYPE, $secretTask->getId());
        $this->assertNotNull($reloadedSecretTask);
        $this->assertNull(
            $reloadedSecretTask->get('emailId'),
            'BLOCKER-1: Read-only Email.tasks must not allow hijacking Task.emailId via tasksColumns.'
        );

        // BLOCKER-3a: Setting superParentType on Note (link without field) with superParentId=null must throw Forbidden.
        $threwSuperParent = false;
        try {
            $noteService->create((object) [
                'type' => Note::TYPE_POST,
                'post' => 'SuperParentType probe',
                'superParentType' => CaseObj::ENTITY_TYPE,
            ], CreateParams::create());
        } catch (Forbidden) {
            $threwSuperParent = true;
        }
        $this->assertTrue(
            $threwSuperParent,
            'BLOCKER-3: Setting superParentType on Note (no link field) must throw Forbidden even when superParentId is null.'
        );

        // BLOCKER-3b: Clearing Task.emailId (link without field) to null on update must throw Forbidden.
        $threwClearEmail = false;
        try {
            $taskService->update($ownTaskWithEmail->getId(), (object) [
                'emailId' => null,
            ], UpdateParams::create());
        } catch (Forbidden) {
            $threwClearEmail = true;
        }
        $this->assertTrue(
            $threwClearEmail,
            'BLOCKER-3: Clearing Task.emailId (no link field) to null must throw Forbidden.'
        );

        // Secondary #2: Linking Note.parent to non-RDB repository 'Settings' must throw Forbidden (not HTTP 500 RuntimeException).
        $threwSettings = false;
        try {
            $noteService->create((object) [
                'type' => Note::TYPE_POST,
                'post' => 'Settings parent probe',
                'parentType' => 'Settings',
                'parentId' => '1',
            ], CreateParams::create());
        } catch (Forbidden) {
            $threwSettings = true;
        }
        $this->assertTrue(
            $threwSettings,
            'Secondary #2: Relating to non-RDB repository Settings must throw Forbidden instead of RuntimeException.'
        );

        // BLOCKER-4 & Secondary #2: Direct LinkCheck guards against non-RDB 'Settings', falsy parentType ('0'), non-string parentId, and malformed *Ids array.
        $linkCheck = $this->getInjectableFactory()->create(LinkCheck::class);

        $settingsNote = $this->getEntityManager()->getNewEntity(Note::ENTITY_TYPE);
        $settingsNote->set(['parentType' => 'Settings', 'parentId' => '1']);
        $threwSettingsDirect = false;
        try {
            $linkCheck->processFields($settingsNote);
        } catch (Forbidden) {
            $threwSettingsDirect = true;
        }
        $this->assertTrue($threwSettingsDirect, 'Secondary #2: LinkCheck::processFields() must reject non-RDB Settings with Forbidden.');

        $badTypeTask = $this->getEntityManager()->getNewEntity(Task::ENTITY_TYPE);
        $badTypeTask->set(['parentType' => '0', 'parentId' => '1']);
        $threwFalsyType = false;
        try {
            $linkCheck->processFields($badTypeTask);
        } catch (Forbidden) {
            $threwFalsyType = true;
        }
        $this->assertTrue($threwFalsyType, 'BLOCKER-4: Falsy non-empty parentType "0" must throw Forbidden.');

        $badIdTask = $this->getEntityManager()->getNewEntity(Task::ENTITY_TYPE);
        $badIdTask->set(['parentType' => Account::ENTITY_TYPE, 'parentId' => 123]);
        $threwNonStringId = false;
        try {
            $linkCheck->processFields($badIdTask);
        } catch (Forbidden) {
            $threwNonStringId = true;
        }
        $this->assertTrue($threwNonStringId, 'BLOCKER-4: Non-string parentId must throw Forbidden (not TypeError).');

        $badIdsContact = $this->getEntityManager()->getNewEntity(Contact::ENTITY_TYPE);
        $badIdsContact->set('accountsIds', [['nested']]);
        $threwMalformedIds = false;
        try {
            $linkCheck->processFields($badIdsContact);
        } catch (Forbidden) {
            $threwMalformedIds = true;
        }
        $this->assertTrue($threwMalformedIds, 'BLOCKER-4: Non-string elements in *Ids must throw Forbidden (not warning/TypeError).');
    }
}
