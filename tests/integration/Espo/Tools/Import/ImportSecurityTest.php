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

namespace integration\Espo\Tools\Import;

use Espo\Core\Acl\Table;
use Espo\Core\Api\RequestWrapper;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportError;
use Espo\Entities\Job;
use Espo\Entities\Note;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Import\Api\Post as ApiPost;
use Espo\Tools\Import\Api\PostUnmarkDuplicates;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Jobs\RunIdle;
use Espo\Tools\Import\Params;
use Espo\Tools\Import\Service as ImportService;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use tests\integration\Core\BaseTestCase;

class ImportSecurityTest extends BaseTestCase
{
    public function testUserPasswordStrippedInCsvAndDefaultValues(): void
    {
        $em = $this->getEntityManager();
        $attachment = $this->createCsvAttachment(
            "userName,lastName,password\n" .
            "imported_user_1,One,CsvPlainPassword1!\n"
        );

        $import = $this->getInjectableFactory()->create(Import::class);
        $result = $import
            ->setEntityType(User::ENTITY_TYPE)
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['userName', 'lastName', 'password'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withDefaultValues([
                        'password' => 'DefaultPlainPassword1!',
                        'apiKey' => 'forged-api-key',
                    ])
            )
            ->run();

        $this->assertEquals(1, $result->getCountCreated());

        /** @var ?User $created */
        $created = $em->getRDBRepositoryByClass(User::class)
            ->where(['userName' => 'imported_user_1'])
            ->findOne();

        $this->assertNotNull($created);
        $this->assertNotEquals('CsvPlainPassword1!', $created->get('password'));
        $this->assertNotEquals('DefaultPlainPassword1!', $created->get('password'));
        $this->assertNull($created->get('password'));
        $this->assertNull($created->get('apiKey'));
    }

    public function testUserSuperAdminAndSystemTypeRejectedAndErrorIndexIncremented(): void
    {
        $em = $this->getEntityManager();
        $attachment = $this->createCsvAttachment(
            "userName,lastName,type\n" .
            "evil_super,Super,super-admin\n" .
            "evil_sys,Sys,system\n"
        );

        $import = $this->getInjectableFactory()->create(Import::class);
        $result = $import
            ->setEntityType(User::ENTITY_TYPE)
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['userName', 'lastName', 'type'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
            )
            ->run();

        $this->assertEquals(0, $result->getCountCreated());
        $this->assertEquals(2, $result->getCountError());

        $this->assertNull(
            $em->getRDBRepositoryByClass(User::class)->where(['userName' => 'evil_super'])->findOne()
        );
        $this->assertNull(
            $em->getRDBRepositoryByClass(User::class)->where(['userName' => 'evil_sys'])->findOne()
        );

        $errors = $em->getRDBRepositoryByClass(ImportError::class)
            ->where(['importId' => $result->getId()])
            ->order('rowIndex')
            ->find();

        $this->assertCount(2, $errors);
        $exportIndexes = [];
        foreach ($errors as $err) {
            $this->assertEquals(ImportError::TYPE_NO_ACCESS, $err->get('type'));
            $exportIndexes[] = $err->get('exportRowIndex');
        }
        $this->assertEquals([1, 2], $exportIndexes);
    }

    public function testNonAdminCannotImportNonImportableScopeAttachment(): void
    {
        $this->createUser('importer', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('importer');
        $em = $this->getEntityManager();
        $attachment = $this->createCsvAttachment(
            "name,type,role,storageFilePath,global\n" .
            "stolen.php,text/plain,Attachment,../config.php,1\n"
        );

        $import = $this->getInjectableFactory()->create(Import::class);

        $caught = false;
        try {
            $import
                ->setEntityType(Attachment::ENTITY_TYPE)
                ->setAttachmentId($attachment->getId())
                ->setAttributeList(['name', 'type', 'role', 'storageFilePath', 'global'])
                ->setParams(Params::create()->withHeaderRow())
                ->run();
        } catch (Forbidden) {
            $caught = true;
        }

        $this->assertTrue($caught, 'Non-admin must be forbidden from importing Attachment.');
        $this->assertNull(
            $em->getRDBRepositoryByClass(Attachment::class)->where(['name' => 'stolen.php'])->findOne()
        );

        // Also test a non-importable scope NOT in the hardcoded forbidden list (Note)
        $noteAtt = $this->createCsvAttachment("post\nUnauthorizedNote\n");
        $caughtNote = false;
        try {
            $this->getInjectableFactory()->create(Import::class)
                ->setEntityType(Note::ENTITY_TYPE)
                ->setAttachmentId($noteAtt->getId())
                ->setAttributeList(['post'])
                ->setParams(Params::create()->withHeaderRow())
                ->run();
        } catch (Forbidden) {
            $caughtNote = true;
        }
        $this->assertTrue($caughtNote, 'Non-admin must be forbidden from importing non-importable Note scope.');
    }

    public function testImportScopeAndEditScopeEnforced(): void
    {
        // User without Import scope calling Import::run() directly
        $this->createUser('noimport', [
            Role::FIELD_DATA => [
                'Import' => false,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('noimport');
        $attNoImport = $this->createCsvAttachment("name\nShouldFail\n");

        $caughtNoImport = false;
        try {
            $this->getInjectableFactory()->create(Import::class)
                ->setEntityType(Account::ENTITY_TYPE)
                ->setAttachmentId($attNoImport->getId())
                ->setAttributeList(['name'])
                ->setParams(Params::create()->withHeaderRow())
                ->run();
        } catch (Forbidden) {
            $caughtNoImport = true;
        }
        $this->assertTrue($caughtNoImport, 'Import::run() must enforce Import scope.');

        // User with create=yes, edit=no trying ACTION_UPDATE and ACTION_CREATE_AND_UPDATE
        $this->createUser('createonly', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->authenticate('createonly');
        $attEdit = $this->createCsvAttachment("name,description\nAcme,Updated\n");

        foreach ([Params::ACTION_UPDATE, Params::ACTION_CREATE_AND_UPDATE] as $action) {
            $caught = false;
            try {
                $this->getInjectableFactory()->create(Import::class)
                    ->setEntityType(Account::ENTITY_TYPE)
                    ->setAttachmentId($attEdit->getId())
                    ->setAttributeList(['name', 'description'])
                    ->setParams(
                        Params::create()
                            ->withHeaderRow()
                            ->withAction($action)
                            ->withUpdateBy([0])
                    )
                    ->run();
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue($caught, "Action '$action' must require edit access.");
        }
    }

    public function testSparseAttributeListPreservesColumnMappingOnManualResume(): void
    {
        $this->createUser('sparse_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'type' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->authenticate('sparse_user');
        $em = $this->getEntityManager();
        $attachment = $this->createCsvAttachment(
            "type,name,description\n" .
            "Partner,Sparse Corp,Correct Description\n"
        );

        $service = $this->getInjectableFactory()->create(ImportService::class);
        $manualResult = $service->import(
            Account::ENTITY_TYPE,
            ['type', 'name', 'description'],
            $attachment->getId(),
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withManualMode()
        );

        $importId = $manualResult->getId();
        $this->assertNotNull($importId);

        /** @var ?ImportEntity $importRecord */
        $importRecord = $em->getEntityById(ImportEntity::ENTITY_TYPE, $importId);
        $this->assertNotNull($importRecord);
        $storedAttrs = $importRecord->getTargetAttributeList();
        $this->assertIsArray($storedAttrs);
        $this->assertEquals(['', 'name', 'description'], $storedAttrs);

        // Now resume via importById
        $resumeResult = $service->importById($importId);
        $this->assertEquals(1, $resumeResult->getCountCreated());

        $account = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'Sparse Corp'])
            ->findOne();
        $this->assertNotNull($account);
        $this->assertNull($account->getType());
        $this->assertEquals('Correct Description', $account->getDescription());
    }

    public function testEmailMultiAndPhoneMultiRespectEditFieldAcl(): void
    {
        $this->createUser('field_restricted', [
            Role::FIELD_DATA => [
                'Import' => true,
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    'emailAddress' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                    'phoneNumber' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->authenticate('field_restricted');
        $em = $this->getEntityManager();
        $attachment = $this->createCsvAttachment(
            "lastName,emailAddress2,phoneNumberMobile\n" .
            "BypassTarget,hacked@example.com,+15551234567\n"
        );

        $result = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['lastName', 'emailAddress2', 'phoneNumberMobile'])
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertEquals(1, $result->getCountCreated());

        $contact = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'BypassTarget'])
            ->findOne();
        $this->assertNotNull($contact);
        $this->assertNull($contact->get('emailAddress'));
        $this->assertNull($contact->get('phoneNumber'));
    }

    public function testSystemAttributesReadOnlyAfterCreateAndImportDisabledBlocked(): void
    {
        $metadata = $this->getMetadata();
        $metadata->set('entityDefs', Account::ENTITY_TYPE, [
            'fields' => [
                'cImmutableCode' => [
                    'type' => FieldType::VARCHAR,
                    'readOnlyAfterCreate' => true,
                ],
            ],
        ]);
        $metadata->save();
        $this->getDataManager()->rebuild();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $victim = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $victim->set('name', 'Victim Account');
        $victim->set('description', 'Original Victim');
        $em->saveEntity($victim);

        $targetList = $em->getRDBRepositoryByClass(TargetList::class)->getNew();
        $targetList->set('name', 'Secret List');
        $em->saveEntity($targetList);

        $user = $this->createUser('updater', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                TargetList::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $own = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $own->set('name', 'Own Account');
        $own->set('cImmutableCode', 'IMMUTABLE-001');
        $own->set('assignedUserId', $user->getId());
        $em->saveEntity($own);

        $this->authenticate('updater');
        $em = $this->getEntityManager();

        // Attempt: defaultValues.id = victim.id (IDOR), deleted = true, cImmutableCode overwrite, importDisabled targetListsIds
        $attachment = $this->createCsvAttachment(
            "name,cImmutableCode,deleted,description,targetListsIds\n" .
            "Own Account,MUTATED-999,1,Updated Own,{$targetList->getId()}\n"
        );

        $result = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['name', 'cImmutableCode', 'deleted', 'description', 'targetListsIds'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
                    ->withDefaultValues([
                        'id' => $victim->getId(),
                        'deleted' => true,
                        'cImmutableCode' => 'DEFAULT-MUTATED',
                    ])
            )
            ->run();

        $this->assertEquals(1, $result->getCountUpdated());

        $this->authenticate(null);
        $em = $this->getEntityManager();

        $victimReloaded = $this->findAccountEvenDeleted($victim->getId());
        $this->assertNotNull($victimReloaded);
        $this->assertFalse((bool) $victimReloaded->get('deleted'), 'Victim account must NOT be soft-deleted via IDOR.');
        $this->assertEquals('Original Victim', $victimReloaded->getDescription());

        $ownReloaded = $this->findAccountEvenDeleted($own->getId());
        $this->assertNotNull($ownReloaded);
        $this->assertFalse((bool) $ownReloaded->get('deleted'), 'Import update must not allow setting deleted=true.');
        $this->assertEquals('IMMUTABLE-001', $ownReloaded->get('cImmutableCode'), 'readOnlyAfterCreate must not be modified on update.');
        $this->assertEquals('Updated Own', $ownReloaded->getDescription());
        $this->assertEquals(
            0,
            $em->getRDBRepositoryByClass(Account::class)->getRelation($ownReloaded, 'targetLists')->count(),
            'importDisabled targetListsIds must not be applied.'
        );
    }

    public function testAssignmentPermissionAndLinkCheckEnforced(): void
    {
        $admin = $this->createUser(['userName' => 'admin_owner', 'lastName' => 'AdminOwner', 'type' => User::TYPE_ADMIN], []);
        $teammate = $this->createUser(['userName' => 'readable_colleague', 'lastName' => 'Colleague', 'type' => User::TYPE_REGULAR], []);
        $em = $this->getEntityManager();

        $secretAccount = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $secretAccount->set('name', 'Admin Secret Account');
        $secretAccount->set('assignedUserId', $admin->getId());
        $em->saveEntity($secretAccount);

        $this->createUser('restricted_assign', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
            'assignmentPermission' => Table::LEVEL_NO,
        ]);

        $this->authenticate('restricted_assign');
        $em = $this->getEntityManager();

        // Confirm restricted_assign CAN read $teammate (so LinkCheck passes and assignmentPermission=no is what rejects)
        $acl = $this->getContainer()->getByClass(\Espo\Core\Acl::class);
        $teammateFetched = $em->getEntityById(User::ENTITY_TYPE, $teammate->getId());
        $this->assertNotNull($teammateFetched);
        $this->assertTrue($acl->checkEntityRead($teammateFetched), 'restricted_assign must be able to read colleague so assignmentPermission is genuinely tested.');

        // 1. Try assigning Account to readable colleague when assignmentPermission = no
        $att1 = $this->createCsvAttachment("name,assignedUserId\nBadAssign,{$teammate->getId()}\n");
        $res1 = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att1->getId())
            ->setAttributeList(['name', 'assignedUserId'])
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertEquals(0, $res1->getCountCreated());
        $this->assertEquals(1, $res1->getCountError());
        $err1 = $em->getRDBRepositoryByClass(ImportError::class)->where(['importId' => $res1->getId()])->findOne();
        $this->assertNotNull($err1);
        $this->assertEquals(ImportError::TYPE_NO_ACCESS, $err1->get('type'));
        $this->assertNull($em->getRDBRepositoryByClass(Account::class)->where(['name' => 'BadAssign'])->findOne());

        // 2. Try linking Contact to inaccessible Account via accountId
        $att2 = $this->createCsvAttachment("lastName,accountId\nBadLink,{$secretAccount->getId()}\n");
        $res2 = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($att2->getId())
            ->setAttributeList(['lastName', 'accountId'])
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertEquals(0, $res2->getCountCreated());
        $this->assertEquals(1, $res2->getCountError());
        $err2 = $em->getRDBRepositoryByClass(ImportError::class)->where(['importId' => $res2->getId()])->findOne();
        $this->assertNotNull($err2);
        $this->assertEquals(ImportError::TYPE_NO_ACCESS, $err2->get('type'));
        $this->assertNull($em->getRDBRepositoryByClass(Contact::class)->where(['lastName' => 'BadLink'])->findOne());
    }

    public function testForeignLookupRespectsReadAclAndLinkFieldEditAcl(): void
    {
        $metadata = $this->getMetadata();
        $metadata->set('entityDefs', Contact::ENTITY_TYPE, [
            'fields' => [
                'accountType' => [
                    'relateOnImport' => true,
                ],
            ],
        ]);
        $metadata->save();

        $admin = $this->createUser(['userName' => 'admin_owner', 'lastName' => 'AdminOwner', 'type' => User::TYPE_ADMIN], []);
        $em = $this->getEntityManager();

        $secretAccount = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $secretAccount->set('name', 'Top Secret Corp');
        $secretAccount->set('type', Account::TYPE_PARTNER);
        $secretAccount->set('assignedUserId', $admin->getId());
        $em->saveEntity($secretAccount);

        $this->createUser('foreign_probe', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $this->authenticate('foreign_probe');
        $em = $this->getEntityManager();

        $att = $this->createCsvAttachment("lastName,accountName\nProbeContact,Top Secret Corp\n");
        $res = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['lastName', 'accountName'])
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertEquals(1, $res->getCountCreated());

        $contact = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'ProbeContact'])
            ->findOne();
        $this->assertNotNull($contact);
        $this->assertNull($contact->get('accountId'), 'Must not link Contact to unreadable Account via accountName.');

        // Also test relateOnImport bypass when Contact.account is edit-forbidden
        $this->authenticate(null);
        $this->createUser('account_readonly_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    'account' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->authenticate('account_readonly_user');
        $em = $this->getEntityManager();

        $att2 = $this->createCsvAttachment("lastName,accountType\nRelateBypass,Partner\n");
        $res2 = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($att2->getId())
            ->setAttributeList(['lastName', 'accountType'])
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertEquals(1, $res2->getCountCreated());
        $contact2 = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'RelateBypass'])
            ->findOne();
        $this->assertNotNull($contact2);
        $this->assertNull($contact2->get('accountId'), 'relateOnImport must not bypass edit-forbidden account link.');
    }

    public function testUpdateByNoExistenceOracleAndNoWhereKeyInjection(): void
    {
        $admin = $this->createUser(['userName' => 'admin_owner', 'lastName' => 'AdminOwner', 'type' => User::TYPE_ADMIN], []);
        $em = $this->getEntityManager();

        $secretAccount = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $secretAccount->set('name', 'Confidential Merger');
        $secretAccount->set('sicCode', 'SECRET-999');
        $secretAccount->set('assignedUserId', $admin->getId());
        $em->saveEntity($secretAccount);

        $this->createUser('oracle_attacker', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'sicCode' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_YES,
                    ],
                ],
            ],
        ]);

        $this->authenticate('oracle_attacker');
        $em = $this->getEntityManager();

        // 1. Existence oracle test: unreadable record must return NOT_FOUND, not NO_ACCESS
        $att = $this->createCsvAttachment("name,description\nConfidential Merger,Probe\n");
        $res = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['name', 'description'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            )
            ->run();

        $this->assertEquals(0, $res->getCountUpdated());
        $this->assertEquals(1, $res->getCountError());

        $error = $em->getRDBRepositoryByClass(ImportError::class)
            ->where(['importId' => $res->getId()])
            ->findOne();
        $this->assertNotNull($error);
        $this->assertEquals(
            ImportError::TYPE_NOT_FOUND,
            $error->get('type'),
            'Unreadable record must report notFound instead of leaking existence via noAccess.'
        );

        // 2. ORM where-key injection in attributeList + updateBy
        $att2 = $this->createCsvAttachment("expr,description\nNonExistent,Injected\n");
        $caughtInjection = false;
        try {
            $this->getInjectableFactory()->create(Import::class)
                ->setEntityType(Account::ENTITY_TYPE)
                ->setAttachmentId($att2->getId())
                ->setAttributeList(['name!=', 'description'])
                ->setParams(
                    Params::create()
                        ->withHeaderRow()
                        ->withAction(Params::ACTION_UPDATE)
                        ->withUpdateBy([0])
                )
                ->run();
        } catch (Forbidden) {
            $caughtInjection = true;
        }
        $this->assertTrue($caughtInjection, 'Invalid/injected updateBy attribute must throw Forbidden.');

        // 3. Read-forbidden field in updateBy must throw Forbidden
        $att3 = $this->createCsvAttachment("sicCode,description\nSECRET-999,Oracle\n");
        $caughtReadForbidden = false;
        try {
            $this->getInjectableFactory()->create(Import::class)
                ->setEntityType(Account::ENTITY_TYPE)
                ->setAttachmentId($att3->getId())
                ->setAttributeList(['sicCode', 'description'])
                ->setParams(
                    Params::create()
                        ->withHeaderRow()
                        ->withAction(Params::ACTION_UPDATE)
                        ->withUpdateBy([0])
                )
                ->run();
        } catch (Forbidden) {
            $caughtReadForbidden = true;
        }
        $this->assertTrue($caughtReadForbidden, 'Read-forbidden attribute in updateBy must throw Forbidden.');
    }

    public function testNonAdminCannotPurgeOrHijackSoftDeletedId(): void
    {
        $em = $this->getEntityManager();
        $adminAccount = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $adminAccount->set('name', 'Deleted Secret');
        $em->saveEntity($adminAccount);
        $deletedId = $adminAccount->getId();

        $em->removeEntity($adminAccount);

        // Confirm it is soft-deleted
        $softDeleted = $this->findAccountEvenDeleted($deletedId);
        $this->assertNotNull($softDeleted);
        $this->assertTrue((bool) $softDeleted->get('deleted'));

        $this->createUser('id_hijacker', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $this->authenticate('id_hijacker');
        $em = $this->getEntityManager();

        $att = $this->createCsvAttachment("id,name\n{$deletedId},Hijacked Account\n");
        $res = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['id', 'name'])
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertEquals(1, $res->getCountCreated());

        $this->authenticate(null);
        $em = $this->getEntityManager();

        // Soft-deleted record must remain untouched and NOT hard-deleted/overwritten
        $originalRow = $this->findAccountEvenDeleted($deletedId);
        $this->assertNotNull($originalRow, 'Soft-deleted record must NOT be purged by non-admin import.');
        $this->assertTrue((bool) $originalRow->get('deleted'));
        $this->assertEquals('Deleted Secret', $originalRow->getName());

        $hijacked = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'Hijacked Account'])
            ->findOne();
        $this->assertNotNull($hijacked);
        $this->assertNotEquals($deletedId, $hijacked->getId(), 'Non-admin must not hijack soft-deleted ID.');
    }

    public function testRevertRemoveDuplicatesAndServiceAclEnforcement(): void
    {
        $admin = $this->createUser(['userName' => 'admin_owner', 'lastName' => 'AdminOwner', 'type' => User::TYPE_ADMIN], []);
        $em = $this->getEntityManager();

        // 1. User with delete = no must NOT be able to revert or removeDuplicates
        $this->createUser('no_delete_importer', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->authenticate('no_delete_importer');
        $em = $this->getEntityManager();
        $service = $this->getInjectableFactory()->create(ImportService::class);

        $fileId = $service->uploadFile("name\nProtected Acc\nProtected Acc\n");
        $res = $service->import(
            Account::ENTITY_TYPE,
            ['name'],
            $fileId,
            Params::create()->withHeaderRow()
        );
        $importId1 = $res->getId();
        $this->assertNotNull($importId1);
        $this->assertEquals(2, $res->getCountCreated());

        $caughtRevert = false;
        try {
            $service->revert($importId1);
        } catch (Forbidden) {
            $caughtRevert = true;
        }
        $this->assertTrue($caughtRevert, 'Revert must require delete access on target entity.');

        $caughtRemoveDup = false;
        try {
            $service->removeDuplicates($importId1);
        } catch (Forbidden) {
            $caughtRemoveDup = true;
        }
        $this->assertTrue($caughtRemoveDup, 'removeDuplicates must require delete access on target entity.');

        $this->assertEquals(
            2,
            $em->getRDBRepositoryByClass(Account::class)->where(['name' => 'Protected Acc'])->count()
        );

        // 2. User with delete = own: reassigned record must NOT be deleted by revert, own record only soft-deleted
        $this->authenticate(null);
        $this->createUser('own_delete_importer', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $this->authenticate('own_delete_importer');
        $service2 = $this->getInjectableFactory()->create(ImportService::class);
        $fileId2 = $service2->uploadFile("name\nOwn Keep Deletable\nReassigned To Admin\n");
        $res2 = $service2->import(
            Account::ENTITY_TYPE,
            ['name'],
            $fileId2,
            Params::create()->withHeaderRow()->withSkipDuplicateChecking()
        );
        $importId2 = $res2->getId();
        $this->assertNotNull($importId2);

        // Admin reassigns the second account to admin
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $reassignedAcc = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'Reassigned To Admin'])
            ->findOne();
        $ownAcc = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'Own Keep Deletable'])
            ->findOne();
        $this->assertNotNull($reassignedAcc);
        $this->assertNotNull($ownAcc);

        $reassignedAcc->set('assignedUserId', $admin->getId());
        $reassignedAcc->set('createdById', $admin->getId());
        $em->saveEntity($reassignedAcc);

        $ownAccId = $ownAcc->getId();
        $reassignedAccId = $reassignedAcc->getId();

        // own_delete_importer reverts
        $this->authenticate('own_delete_importer');
        $service2 = $this->getInjectableFactory()->create(ImportService::class);
        $service2->revert($importId2);

        $this->authenticate(null);
        $em = $this->getEntityManager();

        // Reassigned account MUST survive completely untouched, and Import record survives since $hasSkipped=true
        $reassignedCheck = $em->getRDBRepositoryByClass(Account::class)->getById($reassignedAccId);
        $this->assertNotNull($reassignedCheck, 'Reassigned record must NOT be deleted by revert.');
        $this->assertFalse((bool) $reassignedCheck->get('deleted'));
        $this->assertNotNull($em->getEntityById(ImportEntity::ENTITY_TYPE, $importId2), 'Import record must survive when rows were skipped.');

        // Own account deleted (and soft-deleted for non-admin, not purged from DB)
        $this->assertNull($em->getRDBRepositoryByClass(Account::class)->getById($ownAccId));
        $ownSoftDeleted = $this->findAccountEvenDeleted($ownAccId);
        $this->assertNotNull($ownSoftDeleted, 'Non-admin revert should soft-delete rather than permanently purge.');

        // 3. Cross-user access checks on unmarkAsDuplicate, importContentsWithParamsId, importById, exportErrors
        $this->authenticate('no_delete_importer');
        $serviceOther = $this->getInjectableFactory()->create(ImportService::class);

        $caughtUnmark = false;
        try {
            $serviceOther->unmarkAsDuplicate($importId2, Account::ENTITY_TYPE, 'non_existent_entity_id');
        } catch (Forbidden) {
            $caughtUnmark = true;
        }
        $this->assertTrue($caughtUnmark, 'unmarkAsDuplicate must check import ACL before existence (no oracle).');

        $caughtParamsReuse = false;
        try {
            $serviceOther->importContentsWithParamsId("name\nStolenParams\n", $importId2);
        } catch (Forbidden) {
            $caughtParamsReuse = true;
        }
        $this->assertTrue($caughtParamsReuse, 'importContentsWithParamsId must check read ACL on source import.');

        $caughtImportById = false;
        try {
            $serviceOther->importById($importId2);
        } catch (Forbidden) {
            $caughtImportById = true;
        }
        $this->assertTrue($caughtImportById, 'importById must check read ACL on import record.');

        $caughtExportErrors = false;
        try {
            $serviceOther->exportErrors($importId2);
        } catch (Forbidden) {
            $caughtExportErrors = true;
        }
        $this->assertTrue($caughtExportErrors, 'exportErrors must check read ACL on import record.');
    }

    public function testManualModeImportByIdEnforcesCreatorAclNotSystemPrivilege(): void
    {
        $admin = $this->createUser(['userName' => 'admin_owner_m', 'lastName' => 'AdminOwnerM', 'type' => User::TYPE_ADMIN], []);
        $em = $this->getEntityManager();

        $adminAcc = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $adminAcc->set('name', 'Admin Protected Account');
        $adminAcc->set('description', 'Untouched');
        $adminAcc->set('assignedUserId', $admin->getId());
        $em->saveEntity($adminAcc);

        $softDeletedAcc = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $softDeletedAcc->set('name', 'Soft Deleted Victim');
        $em->saveEntity($softDeletedAcc);
        $softDeletedId = $softDeletedAcc->getId();
        $em->removeEntity($softDeletedAcc);

        $lowUser = $this->createUser('manual_low', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'type' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
            'assignmentPermission' => Table::LEVEL_NO,
        ]);

        $this->authenticate('manual_low');
        $em = $this->getEntityManager();
        $service = $this->getInjectableFactory()->create(ImportService::class);

        $fileId = $service->uploadFile(
            "id,name,description\n" .
            "{$adminAcc->getId()},Admin Protected Account,PwnedByManual\n" .
            "{$softDeletedId},HijackedSoftDeleted,PwnedSoft\n"
        );

        $manualRes = $service->import(
            Account::ENTITY_TYPE,
            ['id', 'name', 'description'],
            $fileId,
            Params::create()
                ->withHeaderRow()
                ->withAction(Params::ACTION_CREATE_AND_UPDATE)
                ->withUpdateBy([0])
                ->withManualMode()
                ->withSkipDuplicateChecking()
                ->withDefaultValues([
                    'type' => Account::TYPE_PARTNER,
                    'assignedUserId' => $admin->getId(),
                ])
        );
        $importId = $manualRes->getId();
        $this->assertNotNull($importId);

        // Stored params must already have forbidden defaultValues stripped
        /** @var ?ImportEntity $storedImport */
        $storedImport = $em->getEntityById(ImportEntity::ENTITY_TYPE, $importId);
        $this->assertNotNull($storedImport);
        $storedDefaults = $storedImport->getParams()->getDefaultValues();
        $this->assertFalse(property_exists($storedDefaults, 'type'), 'Forbidden defaultValue type must not be persisted.');

        // Now simulate CLI / admin executing importById() as admin/system
        $this->authenticate(null);
        $adminService = $this->getInjectableFactory()->create(ImportService::class);
        $res = $adminService->importById($importId);

        // Both rows try assignedUserId = admin which violates manual_low's assignmentPermission=no
        $this->assertEquals(0, $res->getCountUpdated(), 'Admin account must NOT be updated via manualMode escalation.');
        $this->assertEquals(0, $res->getCountCreated(), 'Rows violating creator assignmentPermission must fail.');
        $this->assertEquals(2, $res->getCountError());

        $em = $this->getEntityManager();
        $adminAccReloaded = $em->getEntityById(Account::ENTITY_TYPE, $adminAcc->getId());
        $this->assertNotNull($adminAccReloaded);
        $this->assertEquals('Untouched', $adminAccReloaded->get('description'));

        $softDeletedCheck = $this->findAccountEvenDeleted($softDeletedId);
        $this->assertNotNull($softDeletedCheck, 'Soft-deleted record must NOT be purged via manualMode importById.');
        $this->assertTrue((bool) $softDeletedCheck->get('deleted'));
        $this->assertEquals('Soft Deleted Victim', $softDeletedCheck->getName());
    }

    public function testLinkMultipleColumnsCannotBypassLinkCheck(): void
    {
        $admin = $this->createUser(['userName' => 'admin_cols', 'lastName' => 'AdminCols', 'type' => User::TYPE_ADMIN], []);
        $em = $this->getEntityManager();

        $secretAccount = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $secretAccount->set('name', 'Secret Columns Corp');
        $secretAccount->set('assignedUserId', $admin->getId());
        $em->saveEntity($secretAccount);

        $this->createUser('cols_attacker', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $this->authenticate('cols_attacker');
        $em = $this->getEntityManager();

        // 1. Via defaultValues.accountsColumns without accountsIds
        $att = $this->createCsvAttachment("lastName\nColsBypassDefault\n");
        $res = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['lastName'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withDefaultValues([
                        'accountsColumns' => (object) [
                            $secretAccount->getId() => (object) ['role' => 'CEO'],
                        ],
                    ])
            )
            ->run();

        $this->assertEquals(0, $res->getCountCreated());
        $this->assertEquals(1, $res->getCountError());
        $err = $em->getRDBRepositoryByClass(ImportError::class)->where(['importId' => $res->getId()])->findOne();
        $this->assertNotNull($err);
        $this->assertEquals(ImportError::TYPE_NO_ACCESS, $err->get('type'));
        $this->assertNull($em->getRDBRepositoryByClass(Contact::class)->where(['lastName' => 'ColsBypassDefault'])->findOne());

        // 2. Via CSV column accountsColumns
        $jsonCols = str_replace('"', '""', json_encode([$secretAccount->getId() => ['role' => 'CEO']]) ?: '{}');
        $att2 = $this->createCsvAttachment("lastName,accountsColumns\nColsBypassCsv,\"{$jsonCols}\"\n");
        $res2 = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($att2->getId())
            ->setAttributeList(['lastName', 'accountsColumns'])
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertEquals(0, $res2->getCountCreated());
        $this->assertEquals(1, $res2->getCountError());
        $this->assertNull($em->getRDBRepositoryByClass(Contact::class)->where(['lastName' => 'ColsBypassCsv'])->findOne());
    }

    public function testTargetListVirtualLinkEnforcesTargetListAcl(): void
    {
        $em = $this->getEntityManager();
        $targetList = $em->getRDBRepositoryByClass(TargetList::class)->getNew();
        $targetList->set('name', 'Protected TargetList');
        $em->saveEntity($targetList);

        // User with NO access to TargetList
        $this->createUser('no_tl_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                TargetList::ENTITY_TYPE => false,
            ],
        ]);

        $this->authenticate('no_tl_user');
        $em = $this->getEntityManager();

        $att = $this->createCsvAttachment("name,targetListId\nSneaky Corp,{$targetList->getId()}\n");
        $res = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['name', 'targetListId'])
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertEquals(0, $res->getCountCreated(), 'User without TargetList ACL must not link via targetListId.');
        $this->assertEquals(1, $res->getCountError());
        $err = $em->getRDBRepositoryByClass(ImportError::class)->where(['importId' => $res->getId()])->findOne();
        $this->assertNotNull($err);
        $this->assertEquals(ImportError::TYPE_NO_ACCESS, $err->get('type'));

        // Positive counterpart: user WITH TargetList read+edit access CAN import with targetListId
        $this->authenticate(null);
        $this->createUser('with_tl_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                TargetList::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('with_tl_user');
        $em = $this->getEntityManager();
        $attOk = $this->createCsvAttachment("name,targetListId\nAllowed Corp,{$targetList->getId()}\n");
        $resOk = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attOk->getId())
            ->setAttributeList(['name', 'targetListId'])
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertEquals(1, $resOk->getCountCreated());
        $allowedAcc = $em->getRDBRepositoryByClass(Account::class)->where(['name' => 'Allowed Corp'])->findOne();
        $this->assertNotNull($allowedAcc);
        $this->assertEquals(
            1,
            $em->getRDBRepositoryByClass(Account::class)->getRelation($allowedAcc, 'targetLists')->count()
        );
    }

    public function testUpdateByReadOnlyAndAutoincrementFieldsAllowed(): void
    {
        $em = $this->getEntityManager();
        $acc = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $acc->set('name', 'Immutable Name Corp');
        $acc->set('description', 'Before');
        $em->saveEntity($acc);

        // 1. Non-admin with Account.name read=yes, edit=no updating description by matching name
        $this->createUser('ro_updateby', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'name' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->authenticate('ro_updateby');
        $em = $this->getEntityManager();

        $att = $this->createCsvAttachment("name,description\nImmutable Name Corp,After\n");
        $res = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['name', 'description'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            )
            ->run();

        $this->assertEquals(1, $res->getCountUpdated(), 'ACTION_UPDATE matching on read-only (read=yes, edit=no) field must succeed.');
        $accReloaded = $em->getEntityById(Account::ENTITY_TYPE, $acc->getId());
        $this->assertNotNull($accReloaded);
        $this->assertEquals('After', $accReloaded->get('description'));
        $this->assertEquals('Immutable Name Corp', $accReloaded->get('name'));

        // 2. Same user in ACTION_CREATE_AND_UPDATE must NOT write edit-forbidden name on new row
        $attCreate = $this->createCsvAttachment("name,description\nShouldNotBeWritten,CreatedDesc\n");
        $resCreate = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attCreate->getId())
            ->setAttributeList(['name', 'description'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_CREATE_AND_UPDATE)
                    ->withUpdateBy([0])
                    ->withSkipDuplicateChecking()
            )
            ->run();

        // Account.name is required, so without writing edit-forbidden name it must fail validation (0 created)
        $this->assertEquals(0, $resCreate->getCountCreated(), 'Edit-forbidden updateBy field must not be written on create.');
        $this->assertNull($em->getRDBRepositoryByClass(Account::class)->where(['name' => 'ShouldNotBeWritten'])->findOne());

        // 3. Admin updating Case by autoincrement readOnly `number` field must succeed
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $case = $em->getRDBRepositoryByClass(CaseObj::class)->getNew();
        $case->set('name', 'Support Ticket');
        $case->set('status', 'New');
        $em->saveEntity($case);
        $em->refreshEntity($case);
        $caseNumber = (string) $case->get('number');
        $this->assertNotEmpty($caseNumber);

        $attCase = $this->createCsvAttachment("number,status\n{$caseNumber},Assigned\n");
        $resCase = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(CaseObj::ENTITY_TYPE)
            ->setAttachmentId($attCase->getId())
            ->setAttributeList(['number', 'status'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            )
            ->run();

        $this->assertEquals(1, $resCase->getCountUpdated(), 'Admin ACTION_UPDATE matching on Case.number must succeed.');
        $caseReloaded = $em->getEntityById(CaseObj::ENTITY_TYPE, $case->getId());
        $this->assertNotNull($caseReloaded);
        $this->assertEquals('Assigned', $caseReloaded->get('status'));
    }

    public function testRunIdlePreservesUserAttributionAndBlocksSharedEmailTampering(): void
    {
        $admin = $this->createUser(['userName' => 'admin_email_owner', 'lastName' => 'AdminEmailOwner', 'type' => User::TYPE_ADMIN], []);
        $em = $this->getEntityManager();

        $adminContact = $em->getRDBRepositoryByClass(Contact::class)->getNew();
        $adminContact->set('lastName', 'CEO');
        $adminContact->set('emailAddress', 'ceo@example.com');
        $adminContact->set('assignedUserId', $admin->getId());
        $em->saveEntity($adminContact);

        $idleUser = $this->createUser('idle_importer', [
            Role::FIELD_DATA => [
                'Import' => true,
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $this->authenticate('idle_importer');
        $service = $this->getInjectableFactory()->create(ImportService::class);
        $fileId = $service->uploadFile("lastName\nIdleCreatedContact\n");
        $idleRes = $service->import(
            Contact::ENTITY_TYPE,
            ['lastName'],
            $fileId,
            Params::create()
                ->withHeaderRow()
                ->withSkipDuplicateChecking()
                ->withIdleMode()
                ->withDefaultValues([
                    'emailAddressData' => [
                        (object) [
                            'emailAddress' => 'ceo@example.com',
                            'primary' => true,
                            'optOut' => true,
                            'invalid' => true,
                        ],
                    ],
                ])
        );
        $importId = $idleRes->getId();
        $this->assertNotNull($importId);

        // Execute scheduled RunIdle job under system/admin ApplicationState (simulating cron)
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $job = $em->getRDBRepositoryByClass(Job::class)
            ->where(['className' => RunIdle::class])
            ->order('createdAt', 'DESC')
            ->findOne();
        $this->assertNotNull($job);

        $runIdle = $this->getInjectableFactory()->create(RunIdle::class);
        $runIdle->run(JobData::create($job->get('data')));

        $created = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'IdleCreatedContact'])
            ->findOne();
        $this->assertNotNull($created);
        $this->assertEquals(
            $idleUser->getId(),
            $created->get('createdById'),
            'RunIdle must attribute createdById to the importing user, not system/admin.'
        );

        /** @var ?EmailAddress $ceoEmail */
        $ceoEmail = $em->getRDBRepositoryByClass(EmailAddress::class)
            ->where(['lower' => 'ceo@example.com'])
            ->findOne();
        $this->assertNotNull($ceoEmail);
        $this->assertFalse((bool) $ceoEmail->get('optOut'), 'RunIdle must not allow non-admin to tamper shared EmailAddress optOut.');
        $this->assertFalse((bool) $ceoEmail->get('invalid'), 'RunIdle must not allow non-admin to tamper shared EmailAddress invalid.');
    }

    public function testTeamAssignmentPermissionPopulatesDefaultTeam(): void
    {
        $em = $this->getEntityManager();
        $teamA = $em->getRDBRepositoryByClass(Team::class)->getNew();
        $teamA->set('name', 'Team Alpha');
        $em->saveEntity($teamA);

        $teamB = $em->getRDBRepositoryByClass(Team::class)->getNew();
        $teamB->set('name', 'Team Beta');
        $em->saveEntity($teamB);

        $this->createUser([
            'userName' => 'team_importer',
            'defaultTeamId' => $teamA->getId(),
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                    Table::ACTION_EDIT => Table::LEVEL_TEAM,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_TEAM,
        ]);

        $this->authenticate('team_importer');
        $em = $this->getEntityManager();

        // Import without explicit teams/assignedUser columns must succeed by populating default team
        $att = $this->createCsvAttachment("name,website\nTeam Default Corp,https://example.com\n");
        $res = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['name', 'website'])
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertEquals(1, $res->getCountCreated(), 'assignmentPermission=team import without explicit teams column must succeed.');
        $this->assertEquals(0, $res->getCountError());

        $acc = $em->getRDBRepositoryByClass(Account::class)->where(['name' => 'Team Default Corp'])->findOne();
        $this->assertNotNull($acc);
        $acc->loadLinkMultipleField('teams');
        $this->assertContains($teamA->getId(), $acc->getLinkMultipleIdList('teams'));

        // Assigning to outside TeamBeta must still be rejected
        $attBad = $this->createCsvAttachment("name\nForbidden Team Corp\n");
        $resBad = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attBad->getId())
            ->setAttributeList(['name'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withDefaultValues(['teamsIds' => [$teamB->getId()]])
            )
            ->run();

        $this->assertEquals(0, $resBad->getCountCreated());
        $this->assertEquals(1, $resBad->getCountError());
    }

    public function testUserImportEnforcesUserLimitAndClearsAclCache(): void
    {
        $em = $this->getEntityManager();
        $roleNoAcc = $em->getRDBRepositoryByClass(Role::class)->getNew();
        $roleNoAcc->set('name', 'NoAccountRole');
        $roleNoAcc->set('data', (object) [Account::ENTITY_TYPE => false]);
        $em->saveEntity($roleNoAcc);

        $regularAdmin = $this->createUser([
            'userName' => 'regular_admin',
            'lastName' => 'RegularAdmin',
            'type' => User::TYPE_ADMIN,
        ], []);

        $victimUser = $this->createUser('acl_cache_user', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        // Enable cache so ACL cache clearing is genuinely exercised
        $configWriter = $this->getInjectableFactory()->create(\Espo\Core\Utils\Config\ConfigWriter::class);
        $configWriter->set('useCache', true);
        $configWriter->save();
        $this->reCreateApplication();
        $this->authenticate(null);

        $em = $this->getEntityManager();
        $victimFetched = $em->getEntityById(User::ENTITY_TYPE, $victimUser->getId());
        $this->assertNotNull($victimFetched);

        // Prime victimUser's ACL cache BEFORE updating their roles via Import
        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);
        $this->assertTrue(
            $aclManager->check($victimFetched, Account::ENTITY_TYPE, Table::ACTION_READ),
            'Victim user should initially have Account read access.'
        );

        // Admin updates victimUser's roles via Import -> must clear victimUser's ACL cache
        $attRoleUpdate = $this->createCsvAttachment("userName,rolesIds\nacl_cache_user,{$roleNoAcc->getId()}\n");
        $resRoleUpdate = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(User::ENTITY_TYPE)
            ->setAttachmentId($attRoleUpdate->getId())
            ->setAttributeList(['userName', 'rolesIds'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            )
            ->run();

        $this->assertEquals(1, $resRoleUpdate->getCountUpdated());
        $this->reCreateApplication();
        $victimReloaded = $this->getEntityManager()->getEntityById(User::ENTITY_TYPE, $victimUser->getId());
        $this->assertNotNull($victimReloaded);
        $aclManagerFresh = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);
        $this->assertFalse(
            $aclManagerFresh->check($victimReloaded, Account::ENTITY_TYPE, Table::ACTION_READ),
            'User update via Import must clear user ACL cache so revoked permissions take effect immediately.'
        );

        // Set userLimit to current internal user count so regular admin cannot create more via Import
        $configWriter2 = $this->getInjectableFactory()->create(\Espo\Core\Utils\Config\ConfigWriter::class);
        $configWriter2->set('userLimit', 1);
        $configWriter2->save();
        $this->reCreateApplication();

        $this->authenticate('regular_admin');
        $em = $this->getEntityManager();
        $attLimit = $this->createCsvAttachment("userName,lastName,type\nover_limit_u,Limit,regular\n");
        $resLimit = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(User::ENTITY_TYPE)
            ->setAttachmentId($attLimit->getId())
            ->setAttributeList(['userName', 'lastName', 'type'])
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertEquals(0, $resLimit->getCountCreated(), 'User import must enforce config.userLimit for non-super-admin.');
        $this->assertEquals(1, $resLimit->getCountError());
        $this->assertNull($em->getRDBRepositoryByClass(User::class)->where(['userName' => 'over_limit_u'])->findOne());
    }

    public function testMalformedInputsDoNotCrashWithTypeErrorOrStrandImport(): void
    {
        $this->authenticate(null);
        $em = $this->getEntityManager();

        // 1. Api\Post rejects malformed types cleanly with BadRequest (not TypeError)
        $apiPost = $this->getInjectableFactory()->create(ApiPost::class);
        $badPayloads = [
            ['entityType' => 'Account', 'attachmentId' => 'x', 'attributeList' => ['name'], 'defaultValues' => 'not-an-object'],
            ['entityType' => 'Account', 'attachmentId' => 'x', 'attributeList' => ['name'], 'headerRow' => 'true'],
            ['entityType' => 'Account', 'attachmentId' => 'x', 'attributeList' => ['name'], 'decimalMark' => ''],
        ];

        foreach ($badPayloads as $idx => $payload) {
            $psrRequest = (new ServerRequestFactory())
                ->createServerRequest('POST', '/Import')
                ->withHeader('Content-Type', 'application/json');
            $psrRequest->getBody()->write(json_encode($payload, \JSON_THROW_ON_ERROR));
            $psrRequest->getBody()->rewind();
            $caught = false;
            try {
                $apiPost->process(new RequestWrapper($psrRequest));
            } catch (BadRequest $e) {
                $this->assertNotEquals('No `attributeList`.', $e->getMessage());
                $caught = true;
            }
            $this->assertTrue($caught, "Bad payload #$idx must throw BadRequest instead of TypeError.");
        }

        // 2. PostUnmarkDuplicates rejects non-string entityType/entityId with BadRequest
        $apiUnmark = $this->getInjectableFactory()->create(PostUnmarkDuplicates::class);
        $psrUnmark = (new ServerRequestFactory())
            ->createServerRequest('POST', '/Import/abc/unmarkAsDuplicate')
            ->withHeader('Content-Type', 'application/json');
        $psrUnmark->getBody()->write(json_encode(['entityType' => ['bad'], 'entityId' => 123], \JSON_THROW_ON_ERROR));
        $psrUnmark->getBody()->rewind();
        $caughtUnmarkBad = false;
        try {
            $apiUnmark->process(new RequestWrapper($psrUnmark, '', ['id' => 'abc']));
        } catch (BadRequest) {
            $caughtUnmarkBad = true;
        }
        $this->assertTrue($caughtUnmarkBad, 'PostUnmarkDuplicates must reject non-string entityType/entityId with BadRequest.');

        // 3. Malformed defaultValues types + empty decimalMark must not throw uncaught TypeError/ValueError or leave Import stuck In Process
        $att = $this->createCsvAttachment("name,sicCode\nSafeAfterMalformed,123\n");
        $res = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['name', 'sicCode'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withDecimalMark('')
                    ->withDefaultValues([
                        'teamsIds' => 'not-an-array',
                        'assignedUserId' => ['not-a-string'],
                    ])
            )
            ->run();

        $this->assertEquals(1, $res->getCountCreated());
        $importRec = $em->getEntityById(ImportEntity::ENTITY_TYPE, (string) $res->getId());
        $this->assertNotNull($importRec);
        $this->assertEquals(ImportEntity::STATUS_COMPLETE, $importRec->get('status'));
    }

    public function testLinkCheckRejectsNonStringIdsCleanlyAndPreservesUnchangedLinks(): void
    {
        $this->authenticate(null);
        $em = $this->getEntityManager();

        $acc = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $acc->set('name', 'Existing Linked Corp');
        $em->saveEntity($acc);

        $contact = $em->getRDBRepositoryByClass(Contact::class)->getNew();
        $contact->set('lastName', 'LinkCheckTarget');
        $contact->set('accountsIds', [$acc->getId()]);
        $em->saveEntity($contact);

        $linkCheck = $this->getInjectableFactory()->create(\Espo\Core\Record\Access\LinkCheck::class);

        // 1. Passing non-string stdClass inside accountsIds must throw Forbidden (not uncaught Error)
        $badContact = $em->getRDBRepositoryByClass(Contact::class)->getNew();
        $badContact->set('lastName', 'MalformedIds');
        $badContact->set('accountsIds', [(object) ['bad' => 1]]);
        $caughtForbidden = false;
        try {
            $linkCheck->processFields($badContact);
        } catch (Forbidden) {
            $caughtForbidden = true;
        }
        $this->assertTrue($caughtForbidden, 'Non-string object in linkMultiple IDs must throw Forbidden, not uncaught Error.');

        // 2. Updating existing Contact with unchanged accountsIds must not spuriously treat existing IDs as removed or wipe names
        $reloaded = $em->getRDBRepositoryByClass(Contact::class)->getById($contact->getId());
        $this->assertNotNull($reloaded);
        $reloaded->loadLinkMultipleField('accounts');
        $reloaded->setFetched('accountsIds', [$acc->getId()]);
        $reloaded->setFetched('accountsNames', (object) [$acc->getId() => 'Existing Linked Corp']);
        $reloaded->set('accountsIds', [$acc->getId()]);
        $reloaded->set('accountsNames', (object) ['sentinel' => 'untouched']);

        $linkCheck->processFields($reloaded);
        $this->assertEquals(
            (object) ['sentinel' => 'untouched'],
            $reloaded->get('accountsNames'),
            'LinkCheck must early-return when neither added nor removed IDs changed.'
        );
    }

    public function testEmailSaverPreservesScopesAndRevertsMixedCaseInMemory(): void
    {
        $superAdmin = $this->createUser(['userName' => 'super_email_owner', 'lastName' => 'Super', 'type' => User::TYPE_SUPER_ADMIN], []);
        $em = $this->getEntityManager();

        $ceoContact = $em->getRDBRepositoryByClass(Contact::class)->getNew();
        $ceoContact->set('lastName', 'MixedCaseCEO');
        $ceoContact->set('emailAddress', 'ceo-mixed@example.com');
        $ceoContact->set('assignedUserId', $superAdmin->getId());
        $em->saveEntity($ceoContact);

        // 1. Mixed-case CEO-Mixed@Example.com must revert in-memory emailAddressData as well as DB
        $lowUser = $this->createUser('mixed_case_low', [
            Role::FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        ]);
        $this->authenticate('mixed_case_low');
        $em = $this->getEntityManager();

        $newContact = $em->getRDBRepositoryByClass(Contact::class)->getNew();
        $newContact->set('lastName', 'AttackerMixed');
        $newContact->set('emailAddressData', [
            (object) [
                'emailAddress' => 'CEO-Mixed@Example.com',
                'primary' => true,
                'optOut' => true,
                'invalid' => true,
            ],
        ]);
        $em->saveEntity($newContact);

        $inMemoryData = $newContact->get('emailAddressData');
        $this->assertIsArray($inMemoryData);
        $this->assertCount(1, $inMemoryData);
        $this->assertFalse((bool) $inMemoryData[0]->optOut, 'Mixed-case emailAddressData optOut must be reverted in memory.');
        $this->assertFalse((bool) $inMemoryData[0]->invalid, 'Mixed-case emailAddressData invalid must be reverted in memory.');

        // 2. Scope-restricted admin (scopes without Admin/Contact edit on others) running RunIdle must NOT tamper shared EmailAddress
        $this->authenticate(null);
        $scopedAdminCreated = $this->createUser(['userName' => 'scoped_admin_email', 'lastName' => 'ScopedAdmin', 'type' => User::TYPE_ADMIN], []);
        $scopedAdmin = $this->getEntityManager()->getEntityById(User::ENTITY_TYPE, $scopedAdminCreated->getId());
        $this->assertNotNull($scopedAdmin);
        $scopedAdmin->setScopes(['Import', Account::ENTITY_TYPE]);

        $att = $this->createCsvAttachment("name\nScopedAdminAcc\n", $scopedAdmin->getId());
        $res = $this->getInjectableFactory()->create(Import::class)
            ->setUser($scopedAdmin)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['name'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withIdleMode()
                    ->withDefaultValues([
                        'emailAddressData' => [
                            (object) [
                                'emailAddress' => 'ceo-mixed@example.com',
                                'primary' => true,
                                'optOut' => true,
                                'invalid' => true,
                            ],
                        ],
                    ])
            )
            ->run();

        $this->assertNotNull($res->getId());
        $em = $this->getEntityManager();
        $job = $em->getRDBRepositoryByClass(Job::class)
            ->where(['className' => RunIdle::class])
            ->order('createdAt', 'DESC')
            ->findOne();
        $this->assertNotNull($job);

        $runIdle = $this->getInjectableFactory()->create(RunIdle::class);
        $runIdle->run(JobData::create($job->get('data')));

        /** @var ?EmailAddress $emailEntity */
        $emailEntity = $em->getRDBRepositoryByClass(EmailAddress::class)
            ->where(['lower' => 'ceo-mixed@example.com'])
            ->findOne();
        $this->assertNotNull($emailEntity);
        $this->assertFalse((bool) $emailEntity->get('optOut'), 'Scope-restricted admin in RunIdle must not tamper shared EmailAddress linked to out-of-scope Contact.');
        $this->assertFalse((bool) $emailEntity->get('invalid'), 'Scope-restricted admin in RunIdle must not tamper shared EmailAddress invalid flag.');
    }

    public function testDefaultValuesAcceptsDecimalCurrencyNumericStringsAndAssocJsonObject(): void
    {
        $metadata = $this->getMetadata();
        $metadata->set('entityDefs', Account::ENTITY_TYPE, [
            'fields' => [
                'cBudget' => [
                    'type' => FieldType::CURRENCY,
                    'decimal' => true,
                ],
                'cScore' => [
                    'type' => FieldType::INT,
                ],
                'cRatio' => [
                    'type' => FieldType::FLOAT,
                ],
            ],
        ]);
        $metadata->save();
        $this->getDataManager()->rebuild();
        $this->reCreateApplication();
        $this->authenticate(null);

        $em = $this->getEntityManager();
        $accTarget = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $accTarget->set('name', 'Target Link Corp');
        $em->saveEntity($accTarget);

        $att = $this->createCsvAttachment("name\nNumericDefaultsCorp\n");
        $res = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['name'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withDefaultValues([
                        'cBudget' => 125.5,
                        'cBudgetCurrency' => 'USD',
                        'cScore' => '42',
                        'cRatio' => '3.25',
                    ])
            )
            ->run();

        $this->assertEquals(1, $res->getCountCreated());
        $created = $em->getRDBRepositoryByClass(Account::class)->where(['name' => 'NumericDefaultsCorp'])->findOne();
        $this->assertNotNull($created);
        $this->assertEquals(125.5, (float) $created->get('cBudget'), 'Decimal currency float default must be preserved.');
        $this->assertEquals(42, $created->get('cScore'), 'Numeric string INT default must be preserved.');
        $this->assertEquals(3.25, $created->get('cRatio'), 'Numeric string FLOAT default must be preserved.');

        // Associative array for JSON_OBJECT linkMultiple columns must also be converted cleanly
        $attContact = $this->createCsvAttachment("lastName\nAssocColumnsContact\n");
        $resContact = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($attContact->getId())
            ->setAttributeList(['lastName'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withDefaultValues([
                        'accountsIds' => [$accTarget->getId()],
                        'accountsColumns' => [$accTarget->getId() => ['role' => 'Advisor']],
                    ])
            )
            ->run();

        $this->assertEquals(1, $resContact->getCountCreated());
        $contact = $em->getRDBRepositoryByClass(Contact::class)->where(['lastName' => 'AssocColumnsContact'])->findOne();
        $this->assertNotNull($contact);
        $contact->loadLinkMultipleField('accounts');
        $cols = $contact->get('accountsColumns');
        $this->assertIsObject($cols);
        $accId = $accTarget->getId();
        $this->assertEquals('Advisor', $cols->$accId->role ?? null, 'Associative array JSON_OBJECT default must be converted and saved.');
    }

    public function testSuperAdminImpersonationAndManualModeScopesHardened(): void
    {
        $superAdmin = $this->createUser(['userName' => 'super_manual', 'lastName' => 'SuperManual', 'type' => User::TYPE_SUPER_ADMIN], []);
        $this->createUser(['userName' => 'reg_admin_impersonator', 'lastName' => 'RegAdmin', 'type' => User::TYPE_ADMIN], []);

        // 1. Super-admin creates a standby manualMode import creating a new User
        $this->authenticate('super_manual');
        $superService = $this->getInjectableFactory()->create(ImportService::class);
        $fileId = $superService->uploadFile("userName,lastName,type\nsuper_created_u,SuperCreated,regular\n");
        $manualRes = $superService->import(
            User::ENTITY_TYPE,
            ['userName', 'lastName', 'type'],
            $fileId,
            Params::create()->withHeaderRow()->withSkipDuplicateChecking()->withManualMode()
        );
        $superImportId = $manualRes->getId();
        $this->assertNotNull($superImportId);

        // Regular admin must NOT be allowed to execute super-admin's standby import via importById
        $this->authenticate('reg_admin_impersonator');
        $regAdminService = $this->getInjectableFactory()->create(ImportService::class);
        $caughtImpersonation = false;
        try {
            $regAdminService->importById($superImportId);
        } catch (Forbidden) {
            $caughtImpersonation = true;
        }
        $this->assertTrue($caughtImpersonation, 'Regular admin must not execute super-admin standby import.');

        // 2. Scope-restricted admin creating manualMode import must keep scopes when CLI/system runs importById
        $this->authenticate(null);
        $scopedAdminCreated = $this->createUser(['userName' => 'scoped_manual_admin', 'lastName' => 'ScopedManual', 'type' => User::TYPE_ADMIN], []);
        $em = $this->getEntityManager();
        $scopedAdmin = $em->getEntityById(User::ENTITY_TYPE, $scopedAdminCreated->getId());
        $this->assertNotNull($scopedAdmin);
        $secretContact = $em->getRDBRepositoryByClass(Contact::class)->getNew();
        $secretContact->set('lastName', 'OutOfScopeEmailOwner');
        $secretContact->set('emailAddress', 'scoped-manual@example.com');
        $secretContact->set('assignedUserId', $superAdmin->getId());
        $em->saveEntity($secretContact);

        $scopedAdmin->setScopes(['Import', Account::ENTITY_TYPE]);
        $att = $this->createCsvAttachment("name\nScopedManualAcc\n", $scopedAdmin->getId());
        $scopedManualRes = $this->getInjectableFactory()->create(Import::class)
            ->setUser($scopedAdmin)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['name'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withManualMode()
                    ->withDefaultValues([
                        'emailAddressData' => [
                            (object) [
                                'emailAddress' => 'scoped-manual@example.com',
                                'primary' => true,
                                'optOut' => true,
                            ],
                        ],
                    ])
            )
            ->run();

        $scopedImportId = $scopedManualRes->getId();
        $this->assertNotNull($scopedImportId);

        // System executes importById -> must restore userScopes and block shared EmailAddress tampering
        $this->authenticate(null);
        $sysService = $this->getInjectableFactory()->create(ImportService::class);
        $sysService->importById($scopedImportId);

        /** @var ?EmailAddress $scopedEmail */
        $scopedEmail = $this->getEntityManager()->getRDBRepositoryByClass(EmailAddress::class)
            ->where(['lower' => 'scoped-manual@example.com'])
            ->findOne();
        $this->assertNotNull($scopedEmail);
        $this->assertFalse((bool) $scopedEmail->get('optOut'), 'manualMode importById must preserve creator userScopes.');
    }

    public function testUpdateByBlocksNonStorableAndEnforcesForeignEntityReadAcl(): void
    {
        $admin = $this->createUser(['userName' => 'admin_updateby', 'lastName' => 'AdminUB', 'type' => User::TYPE_ADMIN], []);
        $em = $this->getEntityManager();

        $secretAccount = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $secretAccount->set('name', 'Hidden Parent Corp');
        $secretAccount->set('assignedUserId', $admin->getId());
        $em->saveEntity($secretAccount);

        $contact = $em->getRDBRepositoryByClass(Contact::class)->getNew();
        $contact->set('lastName', 'LinkedToSecretAccount');
        $contact->set('description', 'Original');
        $contact->set('accountId', $secretAccount->getId());
        $contact->set('emailAddress', 'updateby-email@example.com');
        $em->saveEntity($contact);

        $this->createUser('foreign_oracle_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('foreign_oracle_user');
        $em = $this->getEntityManager();

        // 1. updateBy on non-storable teamsIds / targetListId must be rejected upfront with Forbidden
        foreach (['teamsIds', 'targetListId'] as $badAttr) {
            $attBad = $this->createCsvAttachment("{$badAttr},description\nfoo,Bar\n");
            $caught = false;
            try {
                $this->getInjectableFactory()->create(Import::class)
                    ->setEntityType(Contact::ENTITY_TYPE)
                    ->setAttachmentId($attBad->getId())
                    ->setAttributeList([$badAttr, 'description'])
                    ->setParams(
                        Params::create()
                            ->withHeaderRow()
                            ->withAction(Params::ACTION_UPDATE)
                            ->withUpdateBy([0])
                    )
                    ->run();
            } catch (Forbidden) {
                $caught = true;
            }
            $this->assertTrue($caught, "updateBy on non-storable attribute '$badAttr' must throw Forbidden.");
        }

        // 2. updateBy on foreign accountName must NOT match Contact via unreadable Account (no foreign read-ACL oracle)
        $attOracle = $this->createCsvAttachment("accountName,description\nHidden Parent Corp,Leaked\n");
        $resOracle = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($attOracle->getId())
            ->setAttributeList(['accountName', 'description'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            )
            ->run();

        $this->assertEquals(0, $resOracle->getCountUpdated(), 'updateBy on foreign attribute must not match unreadable foreign Account.');
        $this->assertEquals(1, $resOracle->getCountError());
        $err = $em->getRDBRepositoryByClass(ImportError::class)->where(['importId' => $resOracle->getId()])->findOne();
        $this->assertNotNull($err);
        $this->assertEquals(ImportError::TYPE_NOT_FOUND, $err->get('type'));

        // 3. Positive counterpart: updateBy on emailAddress (virtual field with ORM where handler) must STILL work
        $attEmail = $this->createCsvAttachment("emailAddress,description\nupdateby-email@example.com,UpdatedByEmail\n");
        $resEmail = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($attEmail->getId())
            ->setAttributeList(['emailAddress', 'description'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            )
            ->run();

        $this->assertEquals(1, $resEmail->getCountUpdated(), 'updateBy on emailAddress must continue to work.');
        $contactReloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertNotNull($contactReloaded);
        $this->assertEquals('UpdatedByEmail', $contactReloaded->get('description'));
    }

    public function testRunIdleMarksFailedOnErrorAndImportContentsAvoidsOrphanAttachment(): void
    {
        $em = $this->getEntityManager();

        $idleUser = $this->createUser('deactivated_idle_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('deactivated_idle_user');
        $service = $this->getInjectableFactory()->create(ImportService::class);
        $fileId = $service->uploadFile("name\nWillFailIdle\n");
        $idleRes = $service->import(
            Account::ENTITY_TYPE,
            ['name'],
            $fileId,
            Params::create()->withHeaderRow()->withIdleMode()
        );
        $idleImportId = $idleRes->getId();
        $this->assertNotNull($idleImportId);

        // Deactivate user before RunIdle runs
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $userRec = $em->getEntityById(User::ENTITY_TYPE, $idleUser->getId());
        $this->assertNotNull($userRec);
        $userRec->set('isActive', false);
        $em->saveEntity($userRec);

        $job = $em->getRDBRepositoryByClass(Job::class)
            ->where(['className' => RunIdle::class])
            ->order('createdAt', 'DESC')
            ->findOne();
        $this->assertNotNull($job);

        $caughtRuntime = false;
        try {
            $this->getInjectableFactory()->create(RunIdle::class)->run(JobData::create($job->get('data')));
        } catch (\RuntimeException) {
            $caughtRuntime = true;
        }
        $this->assertTrue($caughtRuntime);

        $importAfter = $em->getEntityById(ImportEntity::ENTITY_TYPE, $idleImportId);
        $this->assertNotNull($importAfter);
        $this->assertEquals(
            ImportEntity::STATUS_FAILED,
            $importAfter->get('status'),
            'RunIdle failure must mark Import status as Failed instead of stranding in Pending.'
        );

        // 2. Forbidden importContentsWithParamsId must NOT leave an orphaned CSV Attachment
        $this->createUser('orphan_check_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->authenticate('orphan_check_user');
        $em = $this->getEntityManager();
        $userService = $this->getInjectableFactory()->create(ImportService::class);
        $seedFile = $userService->uploadFile("name\nSeedAcc\n");
        $seedRes = $userService->import(
            Account::ENTITY_TYPE,
            ['name'],
            $seedFile,
            Params::create()->withHeaderRow()
        );
        $seedImportId = $seedRes->getId();
        $this->assertNotNull($seedImportId);

        // Mutate seed import to ACTION_UPDATE (user has edit=no) as admin
        $this->authenticate(null);
        $em = $this->getEntityManager();
        /** @var ?ImportEntity $seedImport */
        $seedImport = $em->getEntityById(ImportEntity::ENTITY_TYPE, $seedImportId);
        $this->assertNotNull($seedImport);
        $seedImport->set('params', $seedImport->getParams()->withAction(Params::ACTION_UPDATE)->withUpdateBy([0])->getRaw());
        $em->saveEntity($seedImport);

        $this->authenticate('orphan_check_user');
        $em = $this->getEntityManager();
        $beforeCount = $em->getRDBRepositoryByClass(Attachment::class)->where(['role' => Import::FILE_ROLE])->count();

        $caughtForbidden = false;
        try {
            $this->getInjectableFactory()->create(ImportService::class)
                ->importContentsWithParamsId("name\nOrphanAttempt\n", $seedImportId);
        } catch (Forbidden) {
            $caughtForbidden = true;
        }
        $this->assertTrue($caughtForbidden);

        $afterCount = $em->getRDBRepositoryByClass(Attachment::class)->where(['role' => Import::FILE_ROLE])->count();
        $this->assertEquals($beforeCount, $afterCount, 'Forbidden importContentsWithParamsId must not leak orphaned CSV Attachment.');
    }

    public function testScopeRestrictedUserResumingOwnManualImportDoesNotCrashOrMutateUser(): void
    {
        $this->createUser('scoped_resumer', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_ALL,
        ]);

        // 1. Scope-restricted user creates a manualMode import and resumes it themselves in the same scoped session.
        $this->authenticate('scoped_resumer');
        /** @var User $scopedUser */
        $scopedUser = $this->getApplication()->getContainer()->getByClass(User::class);
        $scopedUser->setScopes(['Import', Account::ENTITY_TYPE]);

        $att1 = $this->createCsvAttachment("name\nScoped Self Resume Corp\n");
        $manualResult = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att1->getId())
            ->setAttributeList(['name'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withManualMode()
            )
            ->run();

        $importId1 = $manualResult->getId();
        $this->assertNotNull($importId1);

        // Must NOT throw LogicException("Scopes are already set.")!
        $resumedResult = $this->getInjectableFactory()->create(ImportService::class)
            ->importById($importId1);

        $errors1 = $this->getEntityManager()->getRDBRepositoryByClass(ImportError::class)
            ->where(['importId' => $importId1])
            ->find();
        $errSummary1 = implode('; ', array_map(static fn ($e): string => (string) $e->get('type') . ':' . json_encode($e->get('validationFailures')), iterator_to_array($errors1)));
        $this->assertEquals(1, $resumedResult->getCountCreated(), "Scoped self-resume errors: $errSummary1");

        // 2. Unrestricted session resuming a scope-restricted manualMode import must enforce stored scopes
        //    WITHOUT mutating the container's shared User singleton in-place.
        $this->authenticate('scoped_resumer');
        /** @var User $restrictedOnlyImportUser */
        $restrictedOnlyImportUser = $this->getApplication()->getContainer()->getByClass(User::class);
        $restrictedOnlyImportUser->setScopes(['Import', Account::ENTITY_TYPE]);

        $att2 = $this->createCsvAttachment("name\nScoped Narrowed Corp\n");
        $manualResult2 = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att2->getId())
            ->setAttributeList(['name'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withManualMode()
            )
            ->run();

        $importId2 = $manualResult2->getId();
        $this->assertNotNull($importId2);

        // Fresh unrestricted session of the same user (scopes === null)
        $this->authenticate('scoped_resumer');
        /** @var User $unrestrictedUser */
        $unrestrictedUser = $this->getApplication()->getContainer()->getByClass(User::class);
        $this->assertNull($unrestrictedUser->getScopes());

        $resumedResult2 = $this->getInjectableFactory()->create(ImportService::class)
            ->importById($importId2);

        $this->assertEquals(1, $resumedResult2->getCountCreated());
        $this->assertNull(
            $unrestrictedUser->getScopes(),
            'Service::importById() must not mutate the DI container User singleton scopes in-place.'
        );

        // 3. Negative enforcement: narrowed scope intersection (['Import', 'Contact'] ∩ ['Import', 'Account'] = ['Import'])
        //    must deny Account import with Forbidden, without mutating container User scopes.
        $this->authenticate('scoped_resumer');
        /** @var User $scopedCreate */
        $scopedCreate = $this->getApplication()->getContainer()->getByClass(User::class);
        $scopedCreate->setScopes(['Import', Account::ENTITY_TYPE]);

        $att3 = $this->createCsvAttachment("name\nScoped Disjoint Denied\n");
        $manualResult3 = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att3->getId())
            ->setAttributeList(['name'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withManualMode()
            )
            ->run();

        $importId3 = $manualResult3->getId();
        $this->assertNotNull($importId3);

        $this->authenticate('scoped_resumer');
        /** @var User $contactOnlySession */
        $contactOnlySession = $this->getApplication()->getContainer()->getByClass(User::class);
        $contactOnlySession->setScopes(['Import', Contact::ENTITY_TYPE]);

        $caughtDisjoint = false;
        try {
            $this->getInjectableFactory()->create(ImportService::class)
                ->importById($importId3);
        } catch (Forbidden) {
            $caughtDisjoint = true;
        }

        $this->assertTrue($caughtDisjoint, 'Disjoint scope intersection must throw Forbidden on importById().');
        $this->assertEquals(
            ['Import', Contact::ENTITY_TYPE],
            $contactOnlySession->getScopes(),
            'Container User scopes must remain unchanged after failed scoped importById().'
        );

        // 4. Negative enforcement: unrestricted session (scopes === null) resuming a Contact-only manualMode import
        //    with defaultValues.targetListId must enforce stored scopes (AclManager cache must not serve stale unrestricted table!).
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $tl = $em->getRDBRepositoryByClass(TargetList::class)->getNew();
        $tl->set('name', 'Scoped TL');
        $em->saveEntity($tl);

        $this->createUser('scoped_tl_resumer', [
            Role::FIELD_DATA => [
                'Import' => true,
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                TargetList::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_ALL,
        ]);

        $this->authenticate('scoped_tl_resumer');
        /** @var User $scopedTlCreator */
        $scopedTlCreator = $this->getApplication()->getContainer()->getByClass(User::class);
        $scopedTlCreator->setScopes(['Import', Contact::ENTITY_TYPE]);

        $att4 = $this->createCsvAttachment("lastName\nScopedNoTargetList\n");
        $manualResult4 = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($att4->getId())
            ->setAttributeList(['lastName'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withManualMode()
                    ->withDefaultValues(['targetListId' => $tl->getId()])
            )
            ->run();

        $importId4 = $manualResult4->getId();
        $this->assertNotNull($importId4);

        // Resume in a fresh UNRESTRICTED session of scoped_tl_resumer: TargetList is NOT in storedScopes!
        $this->authenticate('scoped_tl_resumer');
        /** @var User $unrestrictedTlUser */
        $unrestrictedTlUser = $this->getApplication()->getContainer()->getByClass(User::class);
        $this->assertNull($unrestrictedTlUser->getScopes());

        $resumedResult4 = $this->getInjectableFactory()->create(ImportService::class)
            ->importById($importId4);

        $this->assertEquals(
            0,
            $resumedResult4->getCountCreated(),
            'Unrestricted session resuming Contact-only scoped import must still deny TargetList linking.'
        );
        $this->assertNull(
            $unrestrictedTlUser->getScopes(),
            'Unrestricted container User scopes must remain null after enforcing storedScopes.'
        );
    }

    public function testAdminCanImportCreatedAtAndCreatedByOnCreateNotUpdateWhileNonAdminCannot(): void
    {
        $historicalAuthor = $this->createUser('hist_author', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $migrationAdmin = $this->createUser([
            'userName' => 'migration_admin',
            'lastName' => 'MigAdmin',
            'type' => User::TYPE_ADMIN,
        ]);
        $regularUser = $this->createUser('regular_created_test', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        // 1. Admin create: createdAt and createdById must be preserved on new records
        $this->authenticate('migration_admin');
        $attAdminCreate = $this->createCsvAttachment(
            "name,createdAt,createdById\n" .
            "Migrated Account,2020-05-15 10:20:30,{$historicalAuthor->getId()}\n"
        );

        $createResult = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attAdminCreate->getId())
            ->setAttributeList(['name', 'createdAt', 'createdById'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withDateFormat('YYYY-MM-DD')
                    ->withTimeFormat('HH:mm:ss')
                    ->withSkipDuplicateChecking()
            )
            ->run();

        $this->assertEquals(1, $createResult->getCountCreated());

        $em = $this->getEntityManager();
        /** @var ?Account $migrated */
        $migrated = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'Migrated Account'])
            ->findOne();
        $this->assertNotNull($migrated);
        $this->assertEquals('2020-05-15 10:20:30', $migrated->get('createdAt'), 'Admin import must preserve createdAt on create.');
        $this->assertEquals($historicalAuthor->getId(), $migrated->get('createdById'), 'Admin import must preserve createdById on create.');

        // 2. Admin update: createdAt and createdById must remain immutable on existing records
        $attAdminUpdate = $this->createCsvAttachment(
            "name,createdAt,createdById,description\n" .
            "Migrated Account,2019-01-01 00:00:00,{$migrationAdmin->getId()},Updated Desc\n"
        );

        $updateResult = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attAdminUpdate->getId())
            ->setAttributeList(['name', 'createdAt', 'createdById', 'description'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withDateFormat('YYYY-MM-DD')
                    ->withTimeFormat('HH:mm:ss')
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            )
            ->run();

        $this->assertEquals(1, $updateResult->getCountUpdated());

        /** @var ?Account $migratedAfterUpdate */
        $migratedAfterUpdate = $em->getEntityById(Account::ENTITY_TYPE, $migrated->getId());
        $this->assertNotNull($migratedAfterUpdate);
        $this->assertEquals('Updated Desc', $migratedAfterUpdate->getDescription());
        $this->assertEquals('2020-05-15 10:20:30', $migratedAfterUpdate->get('createdAt'), 'Admin update must not overwrite createdAt.');
        $this->assertEquals($historicalAuthor->getId(), $migratedAfterUpdate->get('createdById'), 'Admin update must not overwrite createdById.');

        // 3. Non-admin create: createdAt and createdById must still be stripped and stamped with actual creator
        $this->authenticate('regular_created_test');
        $attNonAdmin = $this->createCsvAttachment(
            "name,createdAt,createdById\n" .
            "NonAdmin Spoof Account,2018-03-04 05:06:07,{$historicalAuthor->getId()}\n"
        );

        $nonAdminResult = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attNonAdmin->getId())
            ->setAttributeList(['name', 'createdAt', 'createdById'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withDateFormat('YYYY-MM-DD')
                    ->withTimeFormat('HH:mm:ss')
                    ->withSkipDuplicateChecking()
            )
            ->run();

        $this->assertEquals(1, $nonAdminResult->getCountCreated());

        $this->authenticate(null);
        /** @var ?Account $nonAdminAccount */
        $nonAdminAccount = $this->getEntityManager()->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'NonAdmin Spoof Account'])
            ->findOne();
        $this->assertNotNull($nonAdminAccount);
        $this->assertNotEquals('2018-03-04 05:06:07', $nonAdminAccount->get('createdAt'));
        $this->assertEquals($regularUser->getId(), $nonAdminAccount->get('createdById'));

        // 4. Scoped admin (lacking 'admin' scope) must NOT be able to spoof createdAt/createdById
        $this->authenticate('migration_admin');
        /** @var User $scopedAdmin */
        $scopedAdmin = $this->getApplication()->getContainer()->getByClass(User::class);
        $scopedAdmin->setScopes(['Import', Account::ENTITY_TYPE]);

        $attScopedAdmin = $this->createCsvAttachment(
            "name,createdAt,createdById\n" .
            "ScopedAdmin Spoof Account,2017-01-02 03:04:05,{$historicalAuthor->getId()}\n"
        );

        $scopedAdminResult = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attScopedAdmin->getId())
            ->setAttributeList(['name', 'createdAt', 'createdById'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withDateFormat('YYYY-MM-DD')
                    ->withTimeFormat('HH:mm:ss')
                    ->withSkipDuplicateChecking()
            )
            ->run();

        $this->assertEquals(1, $scopedAdminResult->getCountCreated());

        $this->authenticate(null);
        /** @var ?Account $scopedAdminAccount */
        $scopedAdminAccount = $this->getEntityManager()->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'ScopedAdmin Spoof Account'])
            ->findOne();
        $this->assertNotNull($scopedAdminAccount);
        $this->assertNotEquals(
            '2017-01-02 03:04:05',
            $scopedAdminAccount->get('createdAt'),
            'Scoped admin without admin scope must not spoof createdAt.'
        );
        $this->assertEquals(
            $migrationAdmin->getId(),
            $scopedAdminAccount->get('createdById'),
            'Scoped admin without admin scope must not spoof createdById.'
        );
    }

    public function testNoOpUpdateImportDoesNotDirtyModifiedAtOrModifiedBy(): void
    {
        $syncUser = $this->createUser('sync_noop_user', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $em = $this->getEntityManager();
        $account = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $account->set('name', 'Unchanged Sync Corp');
        $account->set('description', 'Identical Description');
        $em->saveEntity($account);

        // Backdate modified_at and modified_by_id directly in SQL for deterministic verification.
        $updateQuery = $em->getQueryBuilder()
            ->update()
            ->in(Account::ENTITY_TYPE)
            ->set([
                'modifiedAt' => '2021-02-03 04:05:06',
                'modifiedById' => 'system',
            ])
            ->where([Attribute::ID => $account->getId()])
            ->build();
        $em->getQueryExecutor()->execute($updateQuery);

        // 1. No-op update (identical description) must NOT dirty modifiedAt or modifiedById
        $this->authenticate('sync_noop_user');
        $attNoOp = $this->createCsvAttachment("name,description\nUnchanged Sync Corp,Identical Description\n");
        $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attNoOp->getId())
            ->setAttributeList(['name', 'description'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            )
            ->run();

        $reloadedNoOp = $this->getEntityManager()->getEntityById(Account::ENTITY_TYPE, $account->getId());
        $this->assertNotNull($reloadedNoOp);
        $this->assertEquals(
            '2021-02-03 04:05:06',
            $reloadedNoOp->get('modifiedAt'),
            'No-op ACTION_UPDATE must not bump modifiedAt on unchanged records.'
        );
        $this->assertEquals(
            'system',
            $reloadedNoOp->get('modifiedById'),
            'No-op ACTION_UPDATE must not overwrite modifiedById on unchanged records.'
        );

        // 2. Real modification MUST update modifiedAt and modifiedById to syncUser
        $attChanged = $this->createCsvAttachment("name,description\nUnchanged Sync Corp,Changed Description\n");
        $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attChanged->getId())
            ->setAttributeList(['name', 'description'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
            )
            ->run();

        $reloadedChanged = $this->getEntityManager()->getEntityById(Account::ENTITY_TYPE, $account->getId());
        $this->assertNotNull($reloadedChanged);
        $this->assertEquals('Changed Description', $reloadedChanged->getDescription());
        $this->assertNotEquals('2021-02-03 04:05:06', $reloadedChanged->get('modifiedAt'));
        $this->assertEquals($syncUser->getId(), $reloadedChanged->get('modifiedById'));
    }

    public function testApiUserWithTeamAssignmentPermissionPopulatesDefaultTeamOnCreate(): void
    {
        $em = $this->getEntityManager();
        $teamA = $em->getRDBRepositoryByClass(Team::class)->getNew();
        $teamA->set('name', 'API Import Team A');
        $em->saveEntity($teamA);

        $apiUser = $this->createUser(
            [
                'userName' => 'api_team_importer',
                'lastName' => 'ApiImporter',
                'type' => User::TYPE_API,
                'defaultTeamId' => $teamA->getId(),
                'teamsIds' => [$teamA->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    'Import' => true,
                    User::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                    ],
                    Account::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_YES,
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                        Table::ACTION_EDIT => Table::LEVEL_TEAM,
                    ],
                ],
                'assignmentPermission' => Table::LEVEL_TEAM,
                'userPermission' => Table::LEVEL_TEAM,
            ]
        );

        /** @var User $reloadedApiUser */
        $reloadedApiUser = $em->getEntityById(User::ENTITY_TYPE, $apiUser->getId());
        $this->assertNotNull($reloadedApiUser);
        $this->assertTrue($reloadedApiUser->isApi());

        $att = $this->createCsvAttachment("name\nAPI Team Default Account\n", $reloadedApiUser->getId());

        $result = $this->getInjectableFactory()->create(Import::class)
            ->setUser($reloadedApiUser)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($att->getId())
            ->setAttributeList(['name'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
            )
            ->run();

        $this->assertEquals(1, $result->getCountCreated(), 'API user with assignmentPermission=team must populate defaultTeamId on create.');

        /** @var ?Account $created */
        $created = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'API Team Default Account'])
            ->findOne();
        $this->assertNotNull($created);
        $created->loadLinkMultipleField('teams');
        $this->assertContains($teamA->getId(), $created->getLinkMultipleIdList('teams'));
        $this->assertNull($created->get('assignedUserId'), 'API user must not be auto-assigned as assignedUser.');

        // 2. API user with NO defaultTeamId belonging to [TeamA, TeamB]:
        //    - When no assignee is set -> falls back to first team (TeamA) with assignedUserId=null
        //    - When assignedUserId is set to a rep in TeamB -> must NOT leak TeamA onto the record!
        $teamB = $em->getRDBRepositoryByClass(Team::class)->getNew();
        $teamB->set('name', 'API Import Team B');
        $em->saveEntity($teamB);

        $repTeamB = $this->createUser([
            'userName' => 'rep_team_b',
            'lastName' => 'RepB',
            'defaultTeamId' => $teamB->getId(),
            'teamsIds' => [$teamB->getId()],
        ]);

        $apiNoDefault = $this->createUser(
            [
                'userName' => 'api_no_default_team',
                'lastName' => 'ApiNoDef',
                'type' => User::TYPE_API,
                'teamsIds' => [$teamA->getId(), $teamB->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    'Import' => true,
                    User::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                    ],
                    Account::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_YES,
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                        Table::ACTION_EDIT => Table::LEVEL_TEAM,
                    ],
                ],
                'assignmentPermission' => Table::LEVEL_TEAM,
                'userPermission' => Table::LEVEL_TEAM,
            ]
        );

        /** @var User $reloadedApiNoDefault */
        $reloadedApiNoDefault = $em->getEntityById(User::ENTITY_TYPE, $apiNoDefault->getId());
        $this->assertNotNull($reloadedApiNoDefault);

        $attNoDef = $this->createCsvAttachment(
            "name,assignedUserId\n" .
            "API Fallback First Team,\n" .
            "API Explicit TeamB Rep,{$repTeamB->getId()}\n",
            $reloadedApiNoDefault->getId()
        );

        $resNoDef = $this->getInjectableFactory()->create(Import::class)
            ->setUser($reloadedApiNoDefault)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attNoDef->getId())
            ->setAttributeList(['name', 'assignedUserId'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
            )
            ->run();

        $errorsNoDef = $em->getRDBRepositoryByClass(ImportError::class)
            ->where(['importId' => $resNoDef->getId()])
            ->find();
        $errSummaryNoDef = implode('; ', array_map(static fn ($e): string => (string) $e->get('type') . ':' . json_encode($e->get('validationFailures')), iterator_to_array($errorsNoDef)));
        $this->assertEquals(2, $resNoDef->getCountCreated(), "API no-default errors: $errSummaryNoDef");

        /** @var ?Account $fallbackAcc */
        $fallbackAcc = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'API Fallback First Team'])
            ->findOne();
        $this->assertNotNull($fallbackAcc);
        $fallbackAcc->loadLinkMultipleField('teams');
        $this->assertNotEmpty($fallbackAcc->getLinkMultipleIdList('teams'));
        $this->assertNull($fallbackAcc->get('assignedUserId'));

        /** @var ?Account $explicitRepAcc */
        $explicitRepAcc = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'API Explicit TeamB Rep'])
            ->findOne();
        $this->assertNotNull($explicitRepAcc);
        $explicitRepAcc->loadLinkMultipleField('teams');
        $this->assertEquals($repTeamB->getId(), $explicitRepAcc->get('assignedUserId'));
        $this->assertSame(
            [],
            $explicitRepAcc->getLinkMultipleIdList('teams'),
            'API user fallback must NOT attach any team onto a record already assigned to a TeamB user.'
        );

        // 3. API user WITH defaultTeamId=TeamA belonging to [TeamA, TeamB] importing a record explicitly
        //    assigned to repTeamB must NOT leak defaultTeamId (TeamA) onto TeamB's record!
        $apiWithDefault = $this->createUser(
            [
                'userName' => 'api_with_default_team_multi',
                'lastName' => 'ApiWithDef',
                'type' => User::TYPE_API,
                'defaultTeamId' => $teamA->getId(),
                'teamsIds' => [$teamA->getId(), $teamB->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    'Import' => true,
                    User::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                    ],
                    Account::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_YES,
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                        Table::ACTION_EDIT => Table::LEVEL_TEAM,
                    ],
                ],
                'assignmentPermission' => Table::LEVEL_TEAM,
                'userPermission' => Table::LEVEL_TEAM,
            ]
        );

        /** @var User $reloadedApiWithDefault */
        $reloadedApiWithDefault = $em->getEntityById(User::ENTITY_TYPE, $apiWithDefault->getId());
        $this->assertNotNull($reloadedApiWithDefault);

        $attWithDef = $this->createCsvAttachment(
            "name,assignedUserId\n" .
            "API DefaultTeam Explicit TeamB Rep,{$repTeamB->getId()}\n",
            $reloadedApiWithDefault->getId()
        );

        $resWithDef = $this->getInjectableFactory()->create(Import::class)
            ->setUser($reloadedApiWithDefault)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attWithDef->getId())
            ->setAttributeList(['name', 'assignedUserId'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
            )
            ->run();

        $this->assertEquals(1, $resWithDef->getCountCreated());

        /** @var ?Account $withDefExplicitAcc */
        $withDefExplicitAcc = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'API DefaultTeam Explicit TeamB Rep'])
            ->findOne();
        $this->assertNotNull($withDefExplicitAcc);
        $withDefExplicitAcc->loadLinkMultipleField('teams');
        $this->assertEquals($repTeamB->getId(), $withDefExplicitAcc->get('assignedUserId'));
        $this->assertSame(
            [],
            $withDefExplicitAcc->getLinkMultipleIdList('teams'),
            'API user defaultTeamId must NOT leak TeamA onto a record explicitly assigned to a TeamB user.'
        );
    }

    public function testRepeatedTargetListAndForeignUpdateByCachePreservesPerEntityAcl(): void
    {
        $em = $this->getEntityManager();
        $teamAllowed = $em->getRDBRepositoryByClass(Team::class)->getNew();
        $teamAllowed->set('name', 'Cache Team Allowed');
        $em->saveEntity($teamAllowed);

        $teamDenied = $em->getRDBRepositoryByClass(Team::class)->getNew();
        $teamDenied->set('name', 'Cache Team Denied');
        $em->saveEntity($teamDenied);

        $allowedAccount = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $allowedAccount->set(['name' => 'Cache Allowed Acc', 'teamsIds' => [$teamAllowed->getId()]]);
        $em->saveEntity($allowedAccount);

        $deniedAccount = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $deniedAccount->set(['name' => 'Cache Denied Acc', 'teamsIds' => [$teamDenied->getId()]]);
        $em->saveEntity($deniedAccount);

        $allowedTargetList = $em->getRDBRepositoryByClass(TargetList::class)->getNew();
        $allowedTargetList->set(['name' => 'Cache Allowed TL', 'teamsIds' => [$teamAllowed->getId()]]);
        $em->saveEntity($allowedTargetList);

        foreach (['C1', 'C2'] as $ln) {
            $c = $em->getRDBRepositoryByClass(Contact::class)->getNew();
            $c->set([
                'lastName' => $ln,
                'accountId' => $allowedAccount->getId(),
                'teamsIds' => [$teamAllowed->getId()],
            ]);
            $em->saveEntity($c);
        }

        $deniedContact = $em->getRDBRepositoryByClass(Contact::class)->getNew();
        $deniedContact->set([
            'lastName' => 'CDenied',
            'accountId' => $deniedAccount->getId(),
            'teamsIds' => [$teamAllowed->getId()],
        ]);
        $em->saveEntity($deniedContact);

        $this->createUser(
            [
                'userName' => 'cache_acl_user',
                'lastName' => 'CacheAcl',
                'defaultTeamId' => $teamAllowed->getId(),
                'teamsIds' => [$teamAllowed->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    'Import' => true,
                    Account::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                    ],
                    TargetList::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                        Table::ACTION_EDIT => Table::LEVEL_TEAM,
                    ],
                    Contact::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_YES,
                        Table::ACTION_READ => Table::LEVEL_TEAM,
                        Table::ACTION_EDIT => Table::LEVEL_TEAM,
                    ],
                ],
            ]
        );

        $this->authenticate('cache_acl_user');

        // 1. Multi-row create with shared defaultValues.targetListId succeeds for all rows
        $attCreate = $this->createCsvAttachment("lastName\nTLRow1\nTLRow2\nTLRow3\n");
        $resCreate = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($attCreate->getId())
            ->setAttributeList(['lastName'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withDefaultValues(['targetListId' => $allowedTargetList->getId()])
            )
            ->run();
        $this->assertEquals(3, $resCreate->getCountCreated());

        // 2. Multi-row updateBy accountName + lastName updates readable rows and rejects denied foreign account
        $attUpdate = $this->createCsvAttachment(
            "accountName,lastName,description\n" .
            "Cache Allowed Acc,C1,Updated1\n" .
            "Cache Allowed Acc,C2,Updated2\n" .
            "Cache Denied Acc,CDenied,MustNotUpdate\n"
        );
        $resUpdate = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setAttachmentId($attUpdate->getId())
            ->setAttributeList(['accountName', 'lastName', 'description'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0, 1])
            )
            ->run();

        $this->assertEquals(2, $resUpdate->getCountUpdated());

        $this->authenticate(null);
        $reloadedDenied = $this->getEntityManager()->getEntityById(Contact::ENTITY_TYPE, $deniedContact->getId());
        $this->assertNotNull($reloadedDenied);
        $this->assertNull($reloadedDenied->get('description'));
    }

    public function testAdminCanImportCreatedByNameOnCreateAndKeepImmutableOnUpdate(): void
    {
        $this->authenticate(null);

        $historicalOwner = $this->createUser([
            'userName' => 'hist_owner_name_import',
            'firstName' => 'Historical',
            'lastName' => 'Owner',
        ], []);

        $otherOwner = $this->createUser([
            'userName' => 'other_owner_name_import',
            'firstName' => 'Other',
            'lastName' => 'Owner',
        ], []);

        $attCreate = $this->createCsvAttachment(
            "name,createdByName\nCreatedByNameCorp,Historical Owner\n"
        );
        $resCreate = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attCreate->getId())
            ->setAttributeList(['name', 'createdByName'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withPersonNameFormat('f l')
            )
            ->run();

        $this->assertEquals(1, $resCreate->getCountCreated());

        $em = $this->getEntityManager();
        $created = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => 'CreatedByNameCorp'])
            ->findOne();
        $this->assertNotNull($created);
        $this->assertSame(
            $historicalOwner->getId(),
            $created->get('createdById'),
            'Admin importing createdByName on ACTION_CREATE must resolve to Historical Owner.'
        );

        $attUpdate = $this->createCsvAttachment(
            "name,createdByName,description\nCreatedByNameCorp,Other Owner,Updated Desc\n"
        );
        $resUpdate = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attUpdate->getId())
            ->setAttributeList(['name', 'createdByName', 'description'])
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
                    ->withPersonNameFormat('f l')
            )
            ->run();

        $this->assertEquals(1, $resUpdate->getCountUpdated());

        $reloaded = $em->getEntityById(Account::ENTITY_TYPE, $created->getId());
        $this->assertNotNull($reloaded);
        $this->assertSame('Updated Desc', $reloaded->get('description'));
        $this->assertSame(
            $historicalOwner->getId(),
            $reloaded->get('createdById'),
            'createdById must remain immutable on ACTION_UPDATE even when admin passes createdByName.'
        );
        $this->assertNotSame($otherOwner->getId(), $reloaded->get('createdById'));
    }

    private function createCsvAttachment(string $contents, ?string $createdById = null): Attachment
    {
        $em = $this->getEntityManager();
        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('test.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents($contents);
        $options = $createdById !== null
            ? [\Espo\Core\ORM\Repository\Option\SaveOption::CREATED_BY_ID => $createdById]
            : [];
        $em->saveEntity($attachment, $options);

        return $attachment;
    }

    private function findAccountEvenDeleted(string $id): ?Account
    {
        $em = $this->getEntityManager();
        $query = $em->getQueryBuilder()
            ->select()
            ->from(Account::ENTITY_TYPE)
            ->where([Attribute::ID => $id])
            ->withDeleted()
            ->build();

        return $em->getRDBRepositoryByClass(Account::class)
            ->clone($query)
            ->findOne();
    }
}
