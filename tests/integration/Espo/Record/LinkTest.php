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

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Date;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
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

    public function testAuditFixesColumnsAssignmentPortalNotePreferencesTaskBeforeCreateAndTypes(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Audit Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Audit Team B']);

        $teamAUser = $this->createUser([
            'userName' => 'audit_link_team_a',
            'teamsIds' => [$teamA->getId()],
        ], [
            'assignmentPermission' => 'team',
            'userPermission' => 'all',
            'data' => [
                'Meeting' => [
                    'create' => 'yes',
                    'read' => 'all',
                    'edit' => 'all',
                    'delete' => 'no',
                ],
                'User' => [
                    'read' => 'all',
                ],
                'Task' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
                'Email' => false,
                'Note' => [
                    'create' => 'yes',
                    'read' => 'all',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
            ],
        ]);

        $teamBUser = $this->createUser([
            'userName' => 'audit_link_team_b',
            'teamsIds' => [$teamB->getId()],
        ], []);

        $teamAMate = $this->createUser([
            'userName' => 'audit_link_team_a_mate',
            'teamsIds' => [$teamA->getId()],
        ], [
            'assignmentPermission' => 'team',
            'messagePermission' => 'all',
            'data' => [
                'Task' => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
                'Email' => [
                    'create' => 'no',
                    'read' => 'own',
                    'edit' => 'no',
                    'delete' => 'no',
                ],
                'Account' => [
                    'read' => 'all',
                    'stream' => 'all',
                ],
                'Note' => [
                    'create' => 'yes',
                    'read' => 'all',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
            ],
        ]);

        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->insert()
                ->into(Account::ENTITY_TYPE)
                ->columns(['id', 'name', 'deleted'])
                ->values([
                    'id' => '0',
                    'name' => 'Zero ID Account',
                    'deleted' => false,
                ])
                ->build()
        );

        $secretAdminEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Secret Admin Email For Task Probe',
            'status' => Email::STATUS_ARCHIVED,
        ]);

        $existingNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Existing Note Target',
        ]);

        $zeroRelatedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Zero ID Related Note',
            'targetType' => Note::TARGET_ALL,
            'relatedType' => Account::ENTITY_TYPE,
            'relatedId' => '0',
        ]);

        // Portal fixtures for Finding 2 (Case read=account, stream=no).
        $portalAccount = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Portal Audit Account']);
        $portalContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'PortalAuditContact',
            'accountId' => $portalAccount->getId(),
        ]);
        $portalCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Portal No-Stream Case',
            'accountId' => $portalAccount->getId(),
        ]);
        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            'name' => 'Portal Case Read Only No Stream',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => (object) [
                    'read' => 'account',
                    'stream' => 'no',
                ],
            ],
        ]);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Audit Link Portal',
            'isActive' => true,
            'portalRolesIds' => [$portalRole->getId()],
        ]);
        $portalZeroRelatedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Portal Zero ID Related Note',
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portal->getId()],
            'relatedType' => Account::ENTITY_TYPE,
            'relatedId' => '0',
        ]);
        $this->createUser([
            'userName' => 'audit_link_portal_user',
            'type' => User::TYPE_PORTAL,
            'lastName' => 'PortalLinkAudit',
            'isActive' => true,
            'contactId' => $portalContact->getId(),
            'accountsIds' => [$portalAccount->getId()],
            'portalsIds' => [$portal->getId()],
        ], []);

        // Finding 3 (Admin): Note with non-RDB parentType='Preferences' must fail with Forbidden BEFORE DB insert (no post-commit 500).
        $adminNoteService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(Note::class);
        $prefOutcome = 'no-exception';
        try {
            $adminNoteService->create((object) [
                'type' => Note::TYPE_POST,
                'post' => 'Preferences parent probe',
                'parentType' => 'Preferences',
                'parentId' => '1',
            ], CreateParams::create());
        } catch (Forbidden) {
            $prefOutcome = 'forbidden';
        } catch (\Throwable $e) {
            $prefOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'forbidden',
            $prefOutcome,
            'Finding 3: Relating Note.parent to non-RDB Preferences must throw Forbidden before save (not post-commit RuntimeException).'
        );
        $prefNoteCount = $this->getEntityManager()
            ->getRDBRepositoryByClass(Note::class)
            ->where(['parentType' => 'Preferences'])
            ->count();
        $this->assertSame(
            0,
            $prefNoteCount,
            'Finding 3: No Note row with parentType=Preferences may be committed to DB.'
        );

        // Finding 1a: Meeting.usersColumns-only create with outside-team user must be blocked by Meeting\AssignmentChecker.
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter->set('eventAssignedUserIsAttendeeDisabled', true);
        $configWriter->save();
        $this->reCreateApplication();

        $this->authenticate('audit_link_team_a');
        $serviceContainer = $this->getContainer()->getByClass(ServiceContainer::class);
        $meetingService = $serviceContainer->getByClass(Meeting::class);
        $taskService = $serviceContainer->getByClass(Task::class);
        $noteService = $serviceContainer->getByClass(Note::class);

        $meetingAssignOutcome = 'no-exception';
        try {
            $meetingService->create((object) [
                'name' => 'Outside Team Columns Bypass Meeting',
                'dateStart' => '2026-12-01 10:00:00',
                'dateEnd' => '2026-12-01 11:00:00',
                'assignedUserId' => $teamAUser->getId(),
                'teamsIds' => [$teamA->getId()],
                'usersColumns' => (object) [
                    $teamBUser->getId() => (object) ['status' => 'Accepted'],
                ],
            ], CreateParams::create());
        } catch (Forbidden) {
            $meetingAssignOutcome = 'forbidden';
        } catch (\Throwable $e) {
            $meetingAssignOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'forbidden',
            $meetingAssignOutcome,
            'Finding 1: Meeting.usersColumns-only payload must not bypass Meeting\AssignmentChecker for outside-team user.'
        );

        // Finding 1b: Default config (eventAssignedUserIsAttendeeDisabled=false) must NOT silently drop usersColumns attendee.
        $this->authenticate('admin');
        $configWriter2 = $this->getInjectableFactory()->create(ConfigWriter::class);
        $configWriter2->set('eventAssignedUserIsAttendeeDisabled', false);
        $configWriter2->save();
        $this->reCreateApplication();

        $this->authenticate('audit_link_team_a');
        $serviceContainer = $this->getContainer()->getByClass(ServiceContainer::class);
        $meetingService = $serviceContainer->getByClass(Meeting::class);
        $taskService = $serviceContainer->getByClass(Task::class);
        $noteService = $serviceContainer->getByClass(Note::class);

        $preservedMeeting = $meetingService->create((object) [
            'name' => 'Preserve UsersColumns With AssignedUser',
            'dateStart' => '2026-12-01 12:00:00',
            'dateEnd' => '2026-12-01 13:00:00',
            'assignedUserId' => $teamAUser->getId(),
            'teamsIds' => [$teamA->getId()],
            'usersColumns' => (object) [
                $teamAMate->getId() => (object) ['status' => 'Accepted'],
            ],
        ], CreateParams::create())->getEntity();
        $attendeeIds = array_map(
            static fn ($u): string => $u->getId(),
            iterator_to_array(
                $this->getEntityManager()
                    ->getRDBRepository(Meeting::ENTITY_TYPE)
                    ->getRelation($preservedMeeting, 'users')
                    ->find()
            )
        );
        $this->assertContains(
            $teamAMate->getId(),
            $attendeeIds,
            'Finding 1: Meeting\\Hooks\\Users must not silently drop usersColumns attendees when adding assignedUserId.'
        );
        $this->assertContains($teamAUser->getId(), $attendeeIds);

        // Non-new Meeting usersColumns-only ORM update must preserve new attendee & column edit (not overwrite with stale DB columns).
        $emReload = $this->getEntityManager();
        $reloadedMeeting = $emReload->getEntityById(Meeting::ENTITY_TYPE, $preservedMeeting->getId());
        $this->assertNotNull($reloadedMeeting);
        $reloadedMeeting->set('usersColumns', (object) [
            $teamAMate->getId() => (object) ['status' => 'Declined'],
            $teamBUser->getId() => (object) ['status' => 'Tentative'],
        ]);
        $emReload->saveEntity($reloadedMeeting);
        $updatedAttendees = iterator_to_array(
            $emReload->getRDBRepository(Meeting::ENTITY_TYPE)
                ->getRelation($reloadedMeeting, 'users')
                ->select(['id', 'acceptanceStatus'])
                ->find()
        );
        $updatedStatusById = [];
        foreach ($updatedAttendees as $att) {
            $updatedStatusById[$att->getId()] = $att->get('acceptanceStatus');
        }
        $this->assertSame('Declined', $updatedStatusById[$teamAMate->getId()] ?? null, 'Non-new Meeting usersColumns-only update must persist column edits.');
        $this->assertSame('Tentative', $updatedStatusById[$teamBUser->getId()] ?? null, 'Non-new Meeting usersColumns-only update must persist newly appended attendees.');
        $this->assertArrayHasKey($teamAUser->getId(), $updatedStatusById, 'Non-new Meeting usersColumns-only update must preserve existing attendees.');

        // Finding 4: Note with non-streamable parentType='Note' must return Forbidden (not unhandled NotImplemented 500).
        $nonStreamOutcome = 'no-exception';
        try {
            $noteService->create((object) [
                'type' => Note::TYPE_POST,
                'post' => 'Non-streamable parent probe',
                'parentType' => Note::ENTITY_TYPE,
                'parentId' => $existingNote->getId(),
            ], CreateParams::create());
        } catch (Forbidden) {
            $nonStreamOutcome = 'forbidden';
        } catch (\Throwable $e) {
            $nonStreamOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'forbidden',
            $nonStreamOutcome,
            'Finding 4: Posting Note onto non-streamable parentType=Note must throw Forbidden (not NotImplemented 500).'
        );

        // Finding 5: Task\BeforeCreate must check read ACL on $email (not $entity) for originalEmailId.
        $origEmailOutcome = 'no-exception';
        try {
            $taskService->create((object) [
                'name' => 'Original Email ACL Bypass Task',
                'assignedUserId' => $teamAUser->getId(),
                'teamsIds' => [$teamA->getId()],
                'originalEmailId' => $secretAdminEmail->getId(),
            ], CreateParams::create());
        } catch (Forbidden) {
            $origEmailOutcome = 'forbidden';
        } catch (\Throwable $e) {
            $origEmailOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'forbidden',
            $origEmailOutcome,
            'Finding 5: Task\\BeforeCreate must deny originalEmailId when user lacks Email read scope.'
        );

        // Finding 5b: User WITH Email read=own (passes checkScope, exercises checkEntityRead($email) line 70) must still be denied on secretAdminEmail.
        $this->authenticate('audit_link_team_a_mate');
        $mateContainer = $this->getContainer()->getByClass(ServiceContainer::class);
        $mateTaskService = $mateContainer->getByClass(Task::class);
        $mateNoteService = $mateContainer->getByClass(Note::class);

        $origEmailEntityAclOutcome = 'no-exception';
        try {
            $mateTaskService->create((object) [
                'name' => 'Original Email Entity Read ACL Bypass Task',
                'assignedUserId' => $teamAMate->getId(),
                'teamsIds' => [$teamA->getId()],
                'originalEmailId' => $secretAdminEmail->getId(),
            ], CreateParams::create());
        } catch (Forbidden) {
            $origEmailEntityAclOutcome = 'forbidden';
        } catch (\Throwable $e) {
            $origEmailEntityAclOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'forbidden',
            $origEmailEntityAclOutcome,
            'Finding 5: Task\\BeforeCreate must deny originalEmailId via checkEntityRead($email) when user has Email read=own.'
        );

        // Finding 4b: Note with parentId="0" and targetType="all" must be rejected with BadRequest (strict empty check in Note\BeforeCreate).
        $zeroParentTargetOutcome = 'no-exception';
        try {
            $mateNoteService->create((object) [
                'type' => Note::TYPE_POST,
                'post' => 'Zero ID parent + targetType=all probe',
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => '0',
                'targetType' => Note::TARGET_ALL,
            ], CreateParams::create());
        } catch (BadRequest) {
            $zeroParentTargetOutcome = 'bad-request';
        } catch (\Throwable $e) {
            $zeroParentTargetOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'bad-request',
            $zeroParentTargetOutcome,
            'Finding 4: Note\\BeforeCreate must treat parentId="0" as non-empty and reject targetType with BadRequest.'
        );

        // Positive control for parentId="0": valid Note loads parentName cleanly and passes Note::checkEntityRead().
        $zeroParentNote = $mateNoteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Valid post on zero-ID parent',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => '0',
        ], CreateParams::create())->getEntity();
        $zeroParentNote->loadAdditionalFields();
        $this->assertSame(
            'Zero ID Account',
            $zeroParentNote->get('parentName'),
            'Finding 4: Note::loadAdditionalFields() must load parentName when parentId="0".'
        );

        $readZeroParentNote = $mateNoteService->read($zeroParentNote->getId());
        $this->assertSame(
            'Zero ID Account',
            $readZeroParentNote->get('parentName'),
            'Note AccessChecker::checkEntityRead() must allow reading Note with parentId="0" when user has parent stream access.'
        );

        // Switch back to audit_link_team_a (no Account permission) for subsequent checks.
        $this->authenticate('audit_link_team_a');
        $serviceContainer = $this->getContainer()->getByClass(ServiceContainer::class);
        $taskService = $serviceContainer->getByClass(Task::class);
        $noteService = $serviceContainer->getByClass(Note::class);

        $zeroRelatedReadOutcome = 'no-exception';
        try {
            $noteService->read($zeroRelatedNote->getId());
        } catch (Forbidden) {
            $zeroRelatedReadOutcome = 'forbidden';
        } catch (\Throwable $e) {
            $zeroRelatedReadOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'forbidden',
            $zeroRelatedReadOutcome,
            'Note AccessChecker::checkEntityRead() must enforce related ACL when relatedId="0".'
        );

        // Finding 6: Empty string "" on link without field (Note.superParentId, Task.emailId) must throw Forbidden.
        $emptySuperParentOutcome = 'no-exception';
        try {
            $noteService->create((object) [
                'type' => Note::TYPE_POST,
                'post' => 'Empty superParent probe',
                'superParentId' => '',
                'superParentType' => '',
            ], CreateParams::create());
        } catch (Forbidden) {
            $emptySuperParentOutcome = 'forbidden';
        } catch (\Throwable $e) {
            $emptySuperParentOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'forbidden',
            $emptySuperParentOutcome,
            'Finding 6: Empty string superParentId/superParentType on Note must be rejected by processCheckLinkWithoutField.'
        );

        // Finding 7: Non-string parentType (true / array) & parentId (array) must throw BadRequest (not save "1" or crash TypeError).
        $boolParentTypeOutcome = 'no-exception';
        try {
            $taskService->create((object) [
                'name' => 'Bool ParentType Task',
                'assignedUserId' => $teamAUser->getId(),
                'teamsIds' => [$teamA->getId()],
                'parentType' => true,
                'parentId' => null,
            ], CreateParams::create());
        } catch (BadRequest) {
            $boolParentTypeOutcome = 'bad-request';
        } catch (\Throwable $e) {
            $boolParentTypeOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'bad-request',
            $boolParentTypeOutcome,
            'Finding 7: Boolean parentType=true must be rejected with BadRequest (strict in_array + is_string).'
        );

        $arrayParentTypeOutcome = 'no-exception';
        try {
            $noteService->create((object) [
                'type' => Note::TYPE_POST,
                'post' => 'Array ParentType probe',
                'parentType' => ['Account'],
                'parentId' => null,
            ], CreateParams::create());
        } catch (BadRequest) {
            $arrayParentTypeOutcome = 'bad-request';
        } catch (\Throwable $e) {
            $arrayParentTypeOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'bad-request',
            $arrayParentTypeOutcome,
            'Finding 7: Array parentType must be rejected with BadRequest instead of TypeError.'
        );

        $arrayParentIdOutcome = 'no-exception';
        try {
            $taskService->create((object) [
                'name' => 'Array ParentId Task',
                'assignedUserId' => $teamAUser->getId(),
                'teamsIds' => [$teamA->getId()],
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => ['x'],
            ], CreateParams::create());
        } catch (BadRequest) {
            $arrayParentIdOutcome = 'bad-request';
        } catch (\Throwable $e) {
            $arrayParentIdOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'bad-request',
            $arrayParentIdOutcome,
            'Finding 7: Array parentId must be rejected with BadRequest instead of TypeError.'
        );

        // Finding 2: Portal user with Case read=account, stream=no must NOT create Note on Case, and Settings parent must throw Forbidden.
        $this->auth('audit_link_portal_user', null, $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId());
        $portalNoteService = $portalApp->getContainer()->getByClass(ServiceContainer::class)->getByClass(Note::class);

        $portalStreamOutcome = 'no-exception';
        try {
            $portalNoteService->create((object) [
                'type' => Note::TYPE_POST,
                'post' => 'Portal stream bypass probe',
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => $portalCase->getId(),
            ], CreateParams::create());
        } catch (Forbidden) {
            $portalStreamOutcome = 'forbidden';
        } catch (\Throwable $e) {
            $portalStreamOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'forbidden',
            $portalStreamOutcome,
            'Finding 2: Portal user with Case stream=no must not be able to create Note on Case.'
        );

        $portalSettingsOutcome = 'no-exception';
        try {
            $portalNoteService->create((object) [
                'type' => Note::TYPE_POST,
                'post' => 'Portal settings 500 probe',
                'parentType' => 'Settings',
                'parentId' => '1',
            ], CreateParams::create());
        } catch (Forbidden) {
            $portalSettingsOutcome = 'forbidden';
        } catch (\Throwable $e) {
            $portalSettingsOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'forbidden',
            $portalSettingsOutcome,
            'Finding 2: Portal Note with parentType=Settings must throw Forbidden instead of RuntimeException 500.'
        );

        $portalZeroRelatedReadOutcome = 'no-exception';
        try {
            $portalNoteService->read($portalZeroRelatedNote->getId());
        } catch (Forbidden) {
            $portalZeroRelatedReadOutcome = 'forbidden';
        } catch (\Throwable $e) {
            $portalZeroRelatedReadOutcome = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(
            'forbidden',
            $portalZeroRelatedReadOutcome,
            'Portal Note AccessChecker::checkEntityRead() must enforce related ACL when relatedId="0".'
        );
    }
}
