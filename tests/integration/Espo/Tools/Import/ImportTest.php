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
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Entities\Attachment;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportEntity as ImportEntityEntity;
use Espo\Entities\ImportError;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\DocumentFolder;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params;
use Espo\Tools\Import\Result;
use Espo\Tools\Import\Service as ImportService;
use tests\integration\Core\BaseTestCase;

class ImportTest extends BaseTestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRelateOnImport(): void
    {
        $metadata = $this->getMetadata();

        $metadata->set('entityDefs', Contact::ENTITY_TYPE, [
            'fields' => [
                'accountType' => [
                    'relateOnImport' => true,
                ]
            ],
        ]);

        $metadata->save();

        //

        $this->createUser('test', [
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
        ]);

        $this->authenticate('test');

        $em = $this->getEntityManager();

        //

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('test.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents(
                <<<'EOT'
                lastName,accountType
                Test,Partner
                ```
                EOT
            );
        $em->saveEntity($attachment);

        $account = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $account->setType(Account::TYPE_PARTNER);
        $em->saveEntity($account);

        $import = $this->getInjectableFactory()->create(Import::class);

        $import
            ->setUser($this->getContainer()->getByClass(User::class))
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(
                Params::create()
            )
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['lastName', 'accountType']);

        $import->run();

        $contact = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'Test'])
            ->findOne();

        $this->assertNotNull($contact);
        $this->assertEquals($account->getId(), $contact->getAccount()?->getId());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRelateByForeignName(): void
    {
        $this->createUser('test', [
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
        ]);

        $this->authenticate('test');

        $em = $this->getEntityManager();

        //

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('test.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents(
                <<<'EOT'
                lastName,accountName
                Test,Hello
                ```
                EOT
            );
        $em->saveEntity($attachment);

        $account = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $account->setName('Hello');
        $em->saveEntity($account);

        $import = $this->getInjectableFactory()->create(Import::class);

        $import
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(
                Params::create()
            )
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['lastName', 'accountName']);

        $import->run();

        $contact = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => 'Test'])
            ->findOne();

        $this->assertNotNull($contact);
        $this->assertEquals($account->getId(), $contact->getAccount()?->getId());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDefaultValues(): void
    {
        $this->createUser('test', [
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
                ]
            ]
        ]);

        $this->authenticate('test');

        $em = $this->getEntityManager();

        //

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('test.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents(
                <<<'EOT'
                name
                Test
                ```
                EOT
            );
        $em->saveEntity($attachment);

        $account = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $account->setType(Account::TYPE_PARTNER);
        $em->saveEntity($account);

        $import = $this->getInjectableFactory()->create(Import::class);

        $import
            ->setEntityType(Account::ENTITY_TYPE)
            ->setParams(
                Params::create()->withDefaultValues([
                    'type' => Account::TYPE_PARTNER,
                    'description' => 'Test.',
                ])
            )
            ->setAttachmentId($attachment->getId())
            ->setAttributeList([Field::NAME]);

        $import->run();

        //

        $account = $em->getRDBRepositoryByClass(Account::class)
            ->where([Field::NAME => 'Test'])
            ->findOne();

        $this->assertNotNull($account);
        $this->assertNull($account->getType());
        $this->assertEquals('Test.', $account->getDescription());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testUrlNonAscii(): void
    {
        $this->createImportUser();

        $result = $this->runAccountImport(
            <<<'EOT'
            name,website
            Test Umlaut,https://de.wikipedia.org/wiki/Straße
            Test Host,müller-bäckerei.de
            Test Cyrillic,https://ru.wikipedia.org/wiki/Москва
            Test Ascii,https://www.example.com
            Test Invalid,not a url
            EOT,
            ['name', 'website']
        );

        $this->assertEquals(4, $result->getCountCreated());
        $this->assertEquals(1, $result->getCountError());

        $this->assertEquals(
            'https://de.wikipedia.org/wiki/Stra%C3%9Fe',
            $this->findAccount('Test Umlaut')?->get('website')
        );

        $this->assertEquals(
            'm%C3%BCller-b%C3%A4ckerei.de',
            $this->findAccount('Test Host')?->get('website')
        );

        $this->assertEquals(
            'https://ru.wikipedia.org/wiki/%D0%9C%D0%BE%D1%81%D0%BA%D0%B2%D0%B0',
            $this->findAccount('Test Cyrillic')?->get('website')
        );

        $this->assertEquals(
            'https://www.example.com',
            $this->findAccount('Test Ascii')?->get('website')
        );

        $this->assertNull($this->findAccount('Test Invalid'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testUrlMultipleNonAscii(): void
    {
        $metadata = $this->getMetadata();

        $metadata->set('entityDefs', Account::ENTITY_TYPE, [
            'fields' => [
                'cWebsites' => [
                    'type' => FieldType::URL_MULTIPLE,
                ],
            ],
        ]);

        $metadata->save();

        $this->getDataManager()->rebuild();
        $this->reCreateApplication();

        $this->createImportUser();

        $result = $this->runAccountImport(
            <<<'EOT'
            name,cWebsites
            Test Umlaut,https://de.wikipedia.org/wiki/Straße
            Test Multiple,"müller-bäckerei.de, https://ru.wikipedia.org/wiki/Москва"
            Test Json,"[""https://el.wikipedia.org/wiki/Αθήνα""]"
            Test Ascii,https://www.example.com
            Test Invalid,not a url
            EOT,
            ['name', 'cWebsites']
        );

        $this->assertEquals(4, $result->getCountCreated());
        $this->assertEquals(1, $result->getCountError());

        $this->assertEquals(
            ['https://de.wikipedia.org/wiki/Stra%C3%9Fe'],
            $this->findAccount('Test Umlaut')?->get('cWebsites')
        );

        $this->assertEquals(
            [
                'm%C3%BCller-b%C3%A4ckerei.de',
                'https://ru.wikipedia.org/wiki/%D0%9C%D0%BE%D1%81%D0%BA%D0%B2%D0%B0',
            ],
            $this->findAccount('Test Multiple')?->get('cWebsites')
        );

        $this->assertEquals(
            ['https://el.wikipedia.org/wiki/%CE%91%CE%B8%CE%AE%CE%BD%CE%B1'],
            $this->findAccount('Test Json')?->get('cWebsites')
        );

        $this->assertEquals(
            ['https://www.example.com'],
            $this->findAccount('Test Ascii')?->get('cWebsites')
        );

        $this->assertNull($this->findAccount('Test Invalid'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMultiChunkImportMassInsertAndRevert(): void
    {
        $em = $this->getEntityManager();

        $rows = ['name'];
        for ($i = 1; $i <= 125; $i++) {
            $rows[] = 'ChunkAcct-' . $i;
        }
        $csv = implode("\n", $rows) . "\n";

        $result = $this->runAccountImport($csv, ['name']);

        $this->assertSame(125, $result->getCountCreated());
        $this->assertSame(0, $result->getCountError());

        $importId = $result->getId();
        $this->assertNotNull($importId);

        /** @var ImportEntity $importRecord */
        $importRecord = $em->getEntityById(ImportEntity::ENTITY_TYPE, $importId);
        $this->assertSame(ImportEntity::STATUS_COMPLETE, $importRecord->get('status'));
        $this->assertSame(125, (int) $importRecord->get('lastIndex'));

        $importEntityCount = $em->getRDBRepository(ImportEntityEntity::ENTITY_TYPE)
            ->where([
                'importId' => $importId,
                'isImported' => true,
            ])
            ->count();
        $this->assertSame(125, $importEntityCount);

        $createdCount = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name*' => 'ChunkAcct-%'])
            ->count();
        $this->assertSame(125, $createdCount);

        // Real Revert uses ImportEntity massInsert rows — verify all 125 accounts are removed.
        $this->getInjectableFactory()->create(ImportService::class)->revert($importId);

        $remainingCount = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name*' => 'ChunkAcct-%'])
            ->count();
        $this->assertSame(0, $remainingCount);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPerRowSavepointIsolatesIntegrityViolationMidChunk(): void
    {
        $em = $this->getEntityManager();

        $existing = $em->getRDBRepositoryByClass(Contact::class)->getNew();
        $existing->set(Attribute::ID, 'live-conflict-01');
        $existing->set('lastName', 'OriginalLive');
        $em->saveEntity($existing);

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('savepoint.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents(
                "id,lastName\n" .
                "sp-good-01,GoodOne\n" .
                "sp-good-02,GoodTwo\n" .
                "live-conflict-01,ConflictingRow\n" .
                "sp-good-03,GoodThree\n"
            );
        $em->saveEntity($attachment);

        $import = $this->getInjectableFactory()->create(Import::class);
        $result = $import
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['id', 'lastName'])
            ->run();

        $this->assertSame(3, $result->getCountCreated());
        $this->assertSame(1, $result->getCountError());

        // Sibling rows before and after the failing row committed cleanly.
        $this->assertNotNull($em->getEntityById(Contact::ENTITY_TYPE, 'sp-good-01'));
        $this->assertNotNull($em->getEntityById(Contact::ENTITY_TYPE, 'sp-good-02'));
        $this->assertNotNull($em->getEntityById(Contact::ENTITY_TYPE, 'sp-good-03'));

        // Live conflicting record was NOT overwritten or deleted.
        $reloadedLive = $em->getEntityById(Contact::ENTITY_TYPE, 'live-conflict-01');
        $this->assertNotNull($reloadedLive);
        $this->assertSame('OriginalLive', $reloadedLive->get('lastName'));

        // Exact ImportError metadata recorded.
        $errors = $em->getRDBRepository(ImportError::ENTITY_TYPE)
            ->where(['importId' => $result->getId()])
            ->find();
        $this->assertCount(1, $errors);
        $this->assertSame(ImportError::TYPE_INTEGRITY_CONSTRAINT_VIOLATION, $errors[0]->get('type'));
        $this->assertSame(3, (int) $errors[0]->get('rowIndex'));
        $this->assertSame(1, (int) $errors[0]->get('exportRowIndex'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRecycledSoftDeletedIdCleansStaleEmailAndPhoneWhileActionUpdatePreservesLive(): void
    {
        $em = $this->getEntityManager();

        /** @var Contact $softDeleted */
        $softDeleted = $em->getRDBRepositoryByClass(Contact::class)->getNew();
        $softDeleted->set(Attribute::ID, 'recycled-id-01');
        $softDeleted->set('lastName', 'OldDeleted');
        $softDeleted->set('emailAddress', 'stale-old@test.com');
        $softDeleted->set('phoneNumber', '+15559001');
        $em->saveEntity($softDeleted);
        $em->removeEntity($softDeleted);

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('recycled.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents(
                "id,lastName,emailAddress,phoneNumber\n" .
                "recycled-id-01,RebornContact,fresh-new@test.com,+15559002\n"
            );
        $em->saveEntity($attachment);

        $result = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['id', 'lastName', 'emailAddress', 'phoneNumber'])
            ->run();

        $this->assertSame(1, $result->getCountCreated());
        $this->assertSame(0, $result->getCountError());

        /** @var Contact $reborn */
        $reborn = $em->getEntityById(Contact::ENTITY_TYPE, 'recycled-id-01');
        $this->assertNotNull($reborn);
        $this->assertSame('RebornContact', $reborn->get('lastName'));
        $this->assertSame(1, $reborn->getEmailAddressGroup()->getCount());
        $this->assertSame('fresh-new@test.com', $reborn->getEmailAddressGroup()->getPrimary()?->getAddress());
        $this->assertSame(1, $reborn->getPhoneNumberGroup()->getCount());
        $this->assertSame('+15559002', $reborn->getPhoneNumberGroup()->getPrimary()?->getNumber());

        // Now ACTION_UPDATE on the live record must update in place without deleting.
        $updateAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $updateAttachment
            ->setName('update.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents(
                "id,lastName\n" .
                "recycled-id-01,UpdatedLive\n"
            );
        $em->saveEntity($updateAttachment);

        $updateResult = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
                    ->withSkipDuplicateChecking()
            )
            ->setAttachmentId($updateAttachment->getId())
            ->setAttributeList(['id', 'lastName'])
            ->run();

        $this->assertSame(1, $updateResult->getCountUpdated());
        $this->assertSame(0, $updateResult->getCountError());

        /** @var Contact $afterUpdate */
        $afterUpdate = $em->getEntityById(Contact::ENTITY_TYPE, 'recycled-id-01');
        $this->assertSame('UpdatedLive', $afterUpdate->get('lastName'));
        $this->assertSame('fresh-new@test.com', $afterUpdate->getEmailAddressGroup()->getPrimary()?->getAddress());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testForeignResolutionDefaultValuesPersonNameAndSelfReferentialAccountParent(): void
    {
        $em = $this->getEntityManager();

        $account = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $account->setName('DefaultAcme');
        $em->saveEntity($account);

        $assignedUser = $em->getRDBRepositoryByClass(User::class)->getNew();
        $assignedUser->setMultiple([
            'userName' => 'importowner1',
            'firstName' => 'Jane',
            'lastName' => 'Owner',
        ]);
        $em->saveEntity($assignedUser);

        // 1. Contact import: accountName ONLY in defaultValues + PERSON_NAME assignedUserName repeated across rows.
        $contactAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $contactAttachment
            ->setName('foreign_defaults.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents(
                "lastName,assignedUserName\n" .
                "DefContact1,Jane Owner\n" .
                "DefContact2,Jane Owner\n"
            );
        $em->saveEntity($contactAttachment);

        $contactResult = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withPersonNameFormat('f l')
                    ->withDefaultValues(['accountName' => 'DefaultAcme'])
            )
            ->setAttachmentId($contactAttachment->getId())
            ->setAttributeList(['lastName', 'assignedUserName'])
            ->run();

        $this->assertSame(2, $contactResult->getCountCreated());

        foreach (['DefContact1', 'DefContact2'] as $ln) {
            /** @var ?Contact $c */
            $c = $em->getRDBRepositoryByClass(Contact::class)->where(['lastName' => $ln])->findOne();
            $this->assertNotNull($c);
            $this->assertSame($account->getId(), $c->getAccount()?->getId());
            $this->assertSame($assignedUser->getId(), $c->get('assignedUserId'));
        }

        // 2. Self-referential DocumentFolder import: row 1 creates ParentFolder, row 2 in the SAME chunk references parentName=ParentFolder.
        $folderAttachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $folderAttachment
            ->setName('folders.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents(
                "name,parentName\n" .
                "ParentFolder,\n" .
                "ChildFolder,ParentFolder\n"
            );
        $em->saveEntity($folderAttachment);

        $folderResult = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(DocumentFolder::ENTITY_TYPE)
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->setAttachmentId($folderAttachment->getId())
            ->setAttributeList(['name', 'parentName'])
            ->run();

        $this->assertSame(2, $folderResult->getCountCreated());
        $parent = $em->getRDBRepository(DocumentFolder::ENTITY_TYPE)->where([Field::NAME => 'ParentFolder'])->findOne();
        $child = $em->getRDBRepository(DocumentFolder::ENTITY_TYPE)->where([Field::NAME => 'ChildFolder'])->findOne();
        $this->assertNotNull($parent);
        $this->assertNotNull($child);
        $this->assertSame($parent->getId(), $child->get('parentId'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testStartFromLastIndexResumesWithoutDuplicates(): void
    {
        $em = $this->getEntityManager();

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('resume.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents(
                "name\n" .
                "ResumeAcct1\n" .
                "ResumeAcct2\n" .
                "ResumeAcct3\n" .
                "ResumeAcct4\n"
            );
        $em->saveEntity($attachment);

        // Pre-seed an Import record simulating crash after row index 2 (ResumeAcct1 & ResumeAcct2 already imported).
        $importRecord = $em->getNewEntity(ImportEntity::ENTITY_TYPE);
        $importRecord->setMultiple([
            'entityType' => Account::ENTITY_TYPE,
            'fileId' => $attachment->getId(),
            'status' => ImportEntity::STATUS_FAILED,
            'lastIndex' => 2,
            'attributeList' => ['name'],
            'params' => Params::create()->withHeaderRow()->withSkipDuplicateChecking()->getRaw(),
        ]);
        $em->saveEntity($importRecord);

        $resumeResult = $this->getInjectableFactory()->create(Import::class)
            ->setEntityType(Account::ENTITY_TYPE)
            ->setAttachmentId($attachment->getId())
            ->setAttributeList(['name'])
            ->setId($importRecord->getId())
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withStartFromLastIndex()
            )
            ->run();

        $this->assertSame(2, $resumeResult->getCountCreated());
        $this->assertNull($this->findAccount('ResumeAcct1'));
        $this->assertNull($this->findAccount('ResumeAcct2'));
        $this->assertNotNull($this->findAccount('ResumeAcct3'));
        $this->assertNotNull($this->findAccount('ResumeAcct4'));

        /** @var ImportEntity $reloadedImport */
        $reloadedImport = $em->getEntityById(ImportEntity::ENTITY_TYPE, $importRecord->getId());
        $this->assertSame(ImportEntity::STATUS_COMPLETE, $reloadedImport->get('status'));
        $this->assertSame(4, (int) $reloadedImport->get('lastIndex'));
    }

    private function createImportUser(): void
    {
        $this->createUser('test', [
            Role::FIELD_DATA => [
                'Import' => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('test');
    }

    /**
     * @param string[] $attributeList
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function runAccountImport(string $contents, array $attributeList): Result
    {
        $em = $this->getEntityManager();

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
        $attachment
            ->setName('test.csv')
            ->setType('text/csv')
            ->setRole(Import::FILE_ROLE)
            ->setContents($contents);
        $em->saveEntity($attachment);

        $import = $this->getInjectableFactory()->create(Import::class);

        return $import
            ->setEntityType(Account::ENTITY_TYPE)
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
            )
            ->setAttachmentId($attachment->getId())
            ->setAttributeList($attributeList)
            ->run();
    }

    private function findAccount(string $name): ?Account
    {
        return $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->where([Field::NAME => $name])
            ->findOne();
    }
}
